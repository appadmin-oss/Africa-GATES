<?php
declare(strict_types=1);

namespace Tests\Unit;

use AfricaGates\LoveExchange\Needs;
use AfricaGates\LoveExchange\Roles;
use AfricaGates\LoveExchange\Rules;
use AfricaGates\LoveExchange\Tables;
use DI\ContainerBuilder;
use Illuminate\Database\Capsule\Manager as DB;
use Psr\Http\Message\ResponseInterface;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Tests\TestCase;

/**
 * Phase 1's "done means" (plan §7), through the real router: a Station Manager can register,
 * verify and approve a need of ₦10,000 or less for THEIR station only, and somebody from another
 * station cannot see it. Plus what makes that true rather than lucky: the gate's order (signed
 * in, verified, a role, a second step for privileged roles), the ceilings, separation of duties
 * between members, consent before a nomination is checked, and the read-only auditor.
 */
final class LexStationsTest extends TestCase
{
    private const PROGRAMME = 'programme';

    protected function setUp(): void
    {
        parent::setUp();
        $_SESSION = [];
    }

    private function station(string $slug): int
    {
        return (int) DB::table(Tables::STATIONS)->where('slug', $slug)->value('id');
    }

    /** A verified member holding $role at $slug's station (or programme-wide for the director). Returns their user id. */
    private function staff(string $email, ?string $role = null, string $slug = 'ayobo', bool $verified = true): int
    {
        $id = (int) DB::table('gates_users')->insertGetId(['name' => 'Staff ' . $email, 'email' => $email, 'password_hash' => 'x',
            'status' => 'active', 'email_verified' => $verified ? 1 : 0, 'created_at' => date('Y-m-d H:i:s')]);
        if ($role !== null) {
            $scope = $role === Roles::DIRECTOR || $role === Roles::AUDITOR ? ['programme', (int) DB::table(Tables::PROGRAMMES)->value('id')] : ['station', $this->station($slug)];
            [$ok, $msg] = Roles::grant($email, $role, $scope[0], $scope[1], 'gates:admin:1');
            $this->assertTrue($ok, $msg);
        }
        return $id;
    }

    /** Sign in as this member; `$strong` is a sign-in proved by an emailed code or a passkey. */
    private function as(int $userId, bool $strong = true): void
    {
        $_SESSION = ['user_id' => $userId] + ($strong ? ['acct_proof' => 'email'] : ['acct_proof' => 'password']);
    }

    private function app(): \Slim\App
    {
        $b = new ContainerBuilder();
        $b->addDefinitions(dirname(__DIR__, 2) . '/config/container.php');
        AppFactory::setContainer($b->build());
        $app = AppFactory::create();
        (require dirname(__DIR__, 2) . '/src/routes.php')($app);
        $app->addRoutingMiddleware();
        $app->addErrorMiddleware(false, false, false);
        return $app;
    }

    private function get(string $path): ResponseInterface
    {
        $uri = (new ServerRequestFactory())->createServerRequest('GET', $path);
        parse_str((string) parse_url($path, PHP_URL_QUERY), $q);
        return $this->app()->handle($uri->withQueryParams($q));
    }

    /** @param array<string,string> $body */
    private function post(string $path, array $body): ResponseInterface
    {
        return $this->app()->handle((new ServerRequestFactory())->createServerRequest('POST', $path)->withParsedBody($body));
    }

    /** A request the person made themselves, at Ayobo. */
    private function asked(string $slug = 'ayobo'): int
    {
        $r = Needs::ask(['station_id' => $this->station($slug), 'item' => 'uniform', 'summary' => 'School uniform for a 9-year-old',
            'name' => 'Adaeze Okafor', 'phone' => '0803 123 4567', 'agree' => '1']);
        $this->assertTrue($r['ok']);
        return (int) DB::table(Tables::NEEDS)->where('ref', $r['ref'])->value('id');
    }

    private function statusOf(int $id): string
    {
        return (string) DB::table(Tables::NEEDS)->where('id', $id)->value('status');
    }

    private function said(): string
    {
        return (string) ($_SESSION['lx_st_error'] ?? $_SESSION['lx_st_ok'] ?? '');
    }

    /** @return array<string,string> the 5-test form, every test passed (or one failed with a note) */
    private function tests(?string $fail = null): array
    {
        $b = [];
        foreach (array_keys(Rules::TESTS) as $k) {
            $b["t[$k][result]"] = $k === $fail ? 'fail' : 'pass';
            $b["t[$k][note]"] = $k === $fail ? 'Already met by the church last week' : '';
        }
        // The router's parsed body is an array; turn the bracketed names into nesting as PHP would.
        parse_str(http_build_query($b), $out);
        return $out;
    }

    private function verify(string $code, int $id, ?string $fail = null): void
    {
        $this->post("/stations/$code", ['do' => 'verify', 'id' => (string) $id] + $this->tests($fail));
    }

    private function categorise(string $code, int $id, int $naira, bool $risk = false): void
    {
        $this->post("/stations/$code", ['do' => 'categorise', 'id' => (string) $id, 'category' => 'developmental', 'urgency' => 'urgent',
            'value_naira' => (string) $naira] + ($risk ? ['high_risk' => '1'] : []));
    }

    // ── the done-means ──────────────────────────────────────────────────────────────

    public function test_a_small_need_is_verified_by_one_person_and_approved_by_another_at_their_station(): void
    {
        $mgr = $this->staff('mgr@ayobo.example', Roles::MANAGER);
        $asst = $this->staff('asst@ayobo.example', Roles::ASSISTANT);
        $id = $this->asked();
        $this->as($mgr);

        $home = $this->get('/stations');
        $this->assertSame(303, $home->getStatusCode(), 'one station: straight in');
        $this->assertSame('/stations/ayb', $home->getHeaderLine('Location'));
        $page = (string) $this->get('/stations/ayb')->getBody();
        $this->assertStringContainsString('School uniform for a 9-year-old', $page);
        $this->assertStringContainsString('Adaeze Okafor', $page, 'the station sees who asked');
        $this->assertStringContainsString(' h left to verify', $page, 'the 48-hour clock is on the queue');

        $this->categorise('ayb', $id, 8500);
        $this->assertSame(850000, (int) DB::table(Tables::NEEDS)->where('id', $id)->value('value_minor'));
        $this->verify('ayb', $id);
        $this->assertSame(Needs::ST_FIRST, $this->statusOf($id), $this->said());
        $this->assertSame('pass', DB::table(Tables::VERIFICATIONS)->where('need_id', $id)->value('outcome'));

        $this->post('/stations/ayb', ['do' => 'approve', 'id' => (string) $id]);
        $this->assertStringContainsString('You verified this request', $this->said(), 'the verifier never approves');

        $this->as($asst);
        $this->post('/stations/ayb', ['do' => 'approve', 'id' => (string) $id]);
        $this->assertSame(Needs::ST_CHECKED, $this->statusOf($id), $this->said());
        $this->assertSame(['assistant' => 'gates:user:' . $asst], Rules::approved($id));
        $this->assertNotNull(DB::table(Tables::NEEDS)->where('id', $id)->value('public_ref'));
    }

    public function test_a_need_the_manager_registered_is_approved_by_somebody_else(): void
    {
        $mgr = $this->staff('mgr@ayobo.example', Roles::MANAGER);
        $ver = $this->staff('ver@ayobo.example', Roles::VERIFIER);
        $asst = $this->staff('asst@ayobo.example', Roles::ASSISTANT);
        $this->as($mgr);
        $this->post('/stations/ayb', ['do' => 'register', 'channel' => 'assisted', 'item' => 'groceries', 'summary' => 'Food for a family of five this week',
            'name' => 'Bisi Ade', 'phone' => '0805 222 3333', 'consent_words' => 'Yes, the station may call me about food.']);
        $made = $_SESSION['lx_st_made'] ?? null;
        $this->assertIsArray($made, $this->said());
        $this->assertMatchesRegularExpression('~^/love-exchange/mine/[a-f0-9]{48}$~', $made['path'], 'the person\'s private link, shown once');
        $n = DB::table(Tables::NEEDS)->where('lex_id', $made['lex_id'])->first();
        $this->assertSame('assisted', $n->channel);
        $this->assertSame('gates:user:' . $mgr, $n->registered_by);
        $this->assertNotNull($n->consent_at);
        $this->categorise('ayb', (int) $n->id, 5000);

        $this->as($ver, false);
        $this->verify('ayb', (int) $n->id);
        $this->as($mgr);
        $this->post('/stations/ayb', ['do' => 'approve', 'id' => (string) $n->id]);
        $this->assertStringContainsString('You registered this request', $this->said());
        $this->as($asst);
        $this->post('/stations/ayb', ['do' => 'approve', 'id' => (string) $n->id]);
        $this->assertSame(Needs::ST_CHECKED, $this->statusOf((int) $n->id), $this->said());
    }

    public function test_another_station_cannot_see_or_touch_it(): void
    {
        $this->staff('mgr@ayobo.example', Roles::MANAGER);
        $other = $this->staff('mgr@egbeda.example', Roles::MANAGER, 'egbeda');
        $id = $this->asked();
        $this->as($other);

        $this->assertSame('/stations/egb', $this->get('/stations')->getHeaderLine('Location'));
        $this->assertSame(404, $this->get('/stations/ayb')->getStatusCode(), 'a station you hold no role at is not there');
        $this->assertSame(404, $this->post('/stations/ayb', ['do' => 'verify', 'id' => (string) $id] + $this->tests())->getStatusCode());
        $this->assertStringNotContainsString('School uniform', (string) $this->get('/stations/egb')->getBody());
        // Through their OWN station's address, naming Ayobo's need by id.
        $this->verify('egb', $id);
        $this->assertSame('That request is not at this station.', $this->said());
        $this->assertSame(Needs::ST_SUBMITTED, $this->statusOf($id));
    }

    // ── the threshold resolver ──────────────────────────────────────────────────────

    public function test_the_steps_follow_the_value_and_the_risk(): void
    {
        $n = static fn (int $naira, int $risk = 0, string $item = 'uniform') => (object) ['value_minor' => $naira * 100, 'high_risk' => $risk, 'item' => $item];
        $this->assertSame(['assistant'], Rules::stepsFor($n(10000)));
        $this->assertSame(['manager'], Rules::stepsFor($n(10001)));
        $this->assertSame(['manager'], Rules::stepsFor($n(100000)));
        $this->assertSame(['manager', 'director', 'finance'], Rules::stepsFor($n(100001)));
        $this->assertSame(['assistant', 'safeguarding'], Rules::stepsFor($n(500, 1)));
        $this->assertSame(['assistant', 'safeguarding'], Rules::stepsFor($n(500, 0, 'school_fees')), 'every need met by paying a provider takes the Safeguarding step');
    }

    public function test_a_large_high_risk_need_takes_every_step_by_different_people_in_order(): void
    {
        $ver = $this->staff('ver@ayobo.example', Roles::VERIFIER);
        $asst = $this->staff('asst@ayobo.example', Roles::ASSISTANT);
        $mgr = $this->staff('mgr@ayobo.example', Roles::MANAGER);
        $dir = $this->staff('dir@example.org', Roles::DIRECTOR);
        $fin = $this->staff('fin@example.org');
        Roles::grant('fin@example.org', Roles::FINANCE, 'region', (int) DB::table(Tables::REGIONS)->value('id'), 'gates:admin:1');
        $safe = $this->staff('safe@example.org');
        Roles::grant('safe@example.org', Roles::SAFEGUARDING, 'region', (int) DB::table(Tables::REGIONS)->value('id'), 'gates:admin:1');
        $id = $this->asked();
        $this->as($ver, false);
        $this->categorise('ayb', $id, 150000, true);
        $this->verify('ayb', $id);
        $this->assertSame(Needs::ST_FIRST, $this->statusOf($id), $this->said());

        $this->as($asst);
        $this->post('/stations/ayb', ['do' => 'approve', 'id' => (string) $id]);
        $this->assertStringContainsString('Station Manager approves', $this->said(), 'an assistant cannot take the manager\'s step');
        $this->as($dir);
        // The director could take the manager step, but then not their own as well.
        $this->as($mgr);
        $this->post('/stations/ayb', ['do' => 'approve', 'id' => (string) $id]);
        $this->as($mgr);
        $this->post('/stations/ayb', ['do' => 'approve', 'id' => (string) $id]);
        $this->assertStringContainsString('Your role here does not take it', $this->said(), 'next is the director\'s');
        $this->as($dir);
        $this->post('/stations/ayb', ['do' => 'approve', 'id' => (string) $id]);
        $this->as($fin);
        $this->post('/stations/ayb', ['do' => 'approve', 'id' => (string) $id]);
        $this->assertSame(Needs::ST_FIRST, $this->statusOf($id), 'safeguarding has not approved yet');
        $this->as($safe);
        $this->post('/stations/ayb', ['do' => 'approve', 'id' => (string) $id]);
        $this->assertSame(Needs::ST_CHECKED, $this->statusOf($id), $this->said());
        $this->assertSame(['manager', 'director', 'finance', 'safeguarding'], array_keys(Rules::approved($id)));

        // Raising the estimate after approvals started would leave it approved below its threshold.
        $this->as($mgr);
        $this->categorise('ayb', $id, 900000);
        $this->assertStringContainsString('the estimate and the risk are fixed', $this->said());

        // The Programme Director never fulfils what they approved.
        DB::table('gates_settings')->updateOrInsert(['key_name' => \AfricaGates\LoveExchange\Operations::SETTING], ['value' => '1']);
        $o = Needs::offer((string) DB::table(Tables::NEEDS)->where('id', $id)->value('ref'), ['name' => 'Tunde', 'phone' => '0802 000 1111', 'what' => 'Rent paid to the landlord', 'agree' => '1']);
        $this->assertTrue($o['ok']);
        $this->post('/stations/ayb', ['do' => 'accept', 'id' => (string) $id, 'offer' => (string) DB::table(Tables::OFFERS)->value('id')]);
        $this->as($dir);
        $this->post('/stations/ayb', ['do' => 'handover', 'id' => (string) $id]);
        $this->assertStringContainsString('approved this as Programme Director', $this->said());
        $this->as($mgr);
        $this->post('/stations/ayb', ['do' => 'handover', 'id' => (string) $id]);
        $this->assertSame(Needs::ST_HANDED, $this->statusOf($id), $this->said());
    }

    public function test_one_person_never_takes_two_steps_of_the_same_need(): void
    {
        $ver = $this->staff('ver@ayobo.example', Roles::VERIFIER);
        $dir = $this->staff('dir@example.org', Roles::DIRECTOR);
        $id = $this->asked();
        $this->as($ver, false);
        $this->categorise('ayb', $id, 150000);
        $this->verify('ayb', $id);
        $this->as($dir);
        $this->post('/stations/ayb', ['do' => 'approve', 'id' => (string) $id]);   // the manager step
        $this->post('/stations/ayb', ['do' => 'approve', 'id' => (string) $id]);   // the director step
        $this->assertStringContainsString('You already approved a step', $this->said());
        $this->assertSame(['manager'], array_keys(Rules::approved($id)));
    }

    public function test_approval_waits_for_categorisation(): void
    {
        $ver = $this->staff('ver@ayobo.example', Roles::VERIFIER);
        $asst = $this->staff('asst@ayobo.example', Roles::ASSISTANT);
        $id = $this->asked();
        $this->as($ver, false);
        $this->verify('ayb', $id);
        $this->as($asst);
        $this->post('/stations/ayb', ['do' => 'approve', 'id' => (string) $id]);
        $this->assertStringContainsString('Categorise it first', $this->said());
    }

    public function test_a_failed_test_declines_it_with_the_note_as_the_reason(): void
    {
        $ver = $this->staff('ver@ayobo.example', Roles::VERIFIER);
        $id = $this->asked();
        $this->as($ver, false);
        $this->post('/stations/ayb', ['do' => 'verify', 'id' => (string) $id] + $this->tests('not_met') );
        $this->assertSame(Needs::ST_DECLINED, $this->statusOf($id), $this->said());
        $this->assertStringContainsString('Already met by the church last week', (string) DB::table(Tables::NEEDS)->where('id', $id)->value('decline_reason'));
        $this->assertSame('fail', DB::table(Tables::VERIFICATIONS)->where('need_id', $id)->value('outcome'));

        $id2 = $this->asked();
        $partial = $this->tests();
        unset($partial['t']['area']);
        $this->post('/stations/ayb', ['do' => 'verify', 'id' => (string) $id2] + $partial);
        $this->assertStringContainsString('Answer every test', $this->said());
        $fail = $this->tests('genuine');
        $fail['t']['genuine']['note'] = '';
        $this->post('/stations/ayb', ['do' => 'verify', 'id' => (string) $id2] + $fail);
        $this->assertStringContainsString('Say why it failed', $this->said());
        $this->assertSame(Needs::ST_SUBMITTED, $this->statusOf($id2));
    }

    public function test_the_clock_counts_down_and_overdue_goes_first(): void
    {
        $this->staff('mgr@ayobo.example', Roles::MANAGER);
        $fresh = $this->asked();
        $old = $this->asked();
        // A request the person made themselves agreed at the moment it was made, so both move back.
        $then = date('Y-m-d H:i:s', time() - 60 * 3600);
        DB::table(Tables::NEEDS)->where('id', $old)->update(['created_at' => $then, 'consent_at' => $then, 'summary' => 'An old request from three days ago']);
        $this->assertSame(-12, Rules::hoursLeft(DB::table(Tables::NEEDS)->where('id', $old)->first()));
        $this->as((int) DB::table('gates_users')->where('email', 'mgr@ayobo.example')->value('id'));
        $page = (string) $this->get('/stations/ayb')->getBody();
        $this->assertStringContainsString('Verification overdue by 12 h<', $page, 'in the unit the 48-hour promise is made in');
        $this->assertLessThan(strpos($page, 'School uniform'), strpos($page, 'An old request'), 'overdue first');
        $this->assertNull(Rules::hoursLeft((object) ['status' => Needs::ST_FIRST, 'created_at' => date('Y-m-d H:i:s')]), 'the clock stops at the decision');
        unset($fresh);
    }

    public function test_admin_seven_and_member_seven_are_different_people(): void
    {
        // The number is the same; the person is not. Subjects keep them apart.
        $id = $this->asked();
        DB::table(Tables::NEEDS)->where('id', $id)->update(['larger' => 1]);
        Needs::check($id, 7);   // admin 7, from the admin console
        [$ok] = Needs::check($id, 'gates:user:7');
        $this->assertTrue($ok);
        $this->assertSame(Needs::ST_CHECKED, $this->statusOf($id));
    }

    // ── offers, station details, merging ────────────────────────────────────────────

    public function test_the_station_accepts_and_releases_an_offer_for_its_own_need(): void
    {
        DB::table('gates_settings')->updateOrInsert(['key_name' => \AfricaGates\LoveExchange\Operations::SETTING], ['value' => '1']);
        $ver = $this->staff('ver@ayobo.example', Roles::VERIFIER);
        $asst = $this->staff('asst@ayobo.example', Roles::ASSISTANT);
        $id = $this->asked();
        $this->as($ver, false);
        $this->categorise('ayb', $id, 6000);
        $this->verify('ayb', $id);
        $this->as($asst);
        $this->post('/stations/ayb', ['do' => 'approve', 'id' => (string) $id]);
        $ref = (string) DB::table(Tables::NEEDS)->where('id', $id)->value('ref');
        $o = Needs::offer($ref, ['name' => 'Tunde', 'phone' => '0802 000 1111', 'what' => 'Two uniforms', 'agree' => '1']);
        $this->assertTrue($o['ok']);
        $offer = (int) DB::table(Tables::OFFERS)->value('id');

        $this->post('/stations/ayb', ['do' => 'accept', 'id' => (string) $id, 'offer' => '999999']);
        $this->assertSame('That offer is not for this request.', $this->said());
        $this->post('/stations/ayb', ['do' => 'accept', 'id' => (string) $id, 'offer' => (string) $offer]);
        $this->assertSame(Needs::ST_MATCHED, $this->statusOf($id), $this->said());
        $this->assertSame('gates:user:' . $asst, DB::table(Tables::OFFERS)->where('id', $offer)->value('decided_subject'));
        $this->post('/stations/ayb', ['do' => 'release', 'id' => (string) $id, 'offer' => (string) $offer]);
        $this->assertSame(Needs::ST_CHECKED, $this->statusOf($id), $this->said());
    }

    public function test_the_manager_sets_the_hours_and_the_person_sees_them_but_not_the_staff_point(): void
    {
        $mgr = $this->staff('mgr@ayobo.example', Roles::MANAGER);
        $ver = $this->staff('ver@ayobo.example', Roles::VERIFIER);
        $this->as($ver, false);
        $this->post('/stations/ayb', ['do' => 'settings', 'opening_hours' => 'Every day']);
        $this->assertSame('Your role at this station does not allow that.', $this->said());
        $this->as($mgr);
        $this->post('/stations/ayb', ['do' => 'settings', 'opening_hours' => 'Saturdays 10:00–14:00',
            'collection_point' => 'Back room, key with Mrs A', 'collection_message' => 'Bring your reference and come to the front desk.']);
        $st = DB::table(Tables::STATIONS)->where('slug', 'ayobo')->first();
        $this->assertSame('Saturdays 10:00–14:00', $st->opening_hours);

        $r = Needs::ask(['station_id' => (int) $st->id, 'item' => 'uniform', 'summary' => 'School uniform for a 9-year-old',
            'name' => 'Adaeze Okafor', 'phone' => '0803 123 4567', 'agree' => '1']);
        $_SESSION = [];
        $mine = (string) $this->get('/love-exchange/mine/' . $r['token'])->getBody();
        $this->assertStringContainsString('Saturdays 10:00–14:00', $mine);
        $this->assertStringContainsString('Bring your reference and come to the front desk.', $mine);
        $this->assertStringNotContainsString('Back room', $mine, 'the collection point is for staff');
    }

    public function test_duplicates_are_merged_by_staff_and_never_silently(): void
    {
        $mgr = $this->staff('mgr@ayobo.example', Roles::MANAGER);
        $station = $this->station('ayobo');
        $a = \AfricaGates\LoveExchange\Receivers::findOrCreate($station, 'Adaeze Okafor', '0803 123 4567', '', 'self', null);
        $b = \AfricaGates\LoveExchange\Receivers::findOrCreate($station, 'okafor,  adaeze', '0809 999 8888', 'ada@example.org', 'self', null);
        $this->assertNotSame($a, $b, 'a different phone is a different record until staff say otherwise');
        DB::table(Tables::NEEDS)->insert(['ref' => 'LX-MERGE2', 'station_id' => $station, 'kind' => 'education', 'summary' => 'Shoes for school please',
            'name' => 'Adaeze', 'phone' => '0809 999 8888', 'larger' => 0, 'status' => 'submitted', 'receiver_id' => $b,
            'owner_token_hash' => hash('sha256', 'x'), 'created_at' => date('Y-m-d H:i:s')]);

        $this->as($mgr);
        $this->assertStringContainsString('Possibly the same person', (string) $this->get('/stations/ayb?tab=station')->getBody());
        $this->post('/stations/ayb', ['do' => 'merge', 'keep' => (string) $a, 'drop' => (string) $b]);
        $this->assertStringContainsString('merged into', $this->said());
        $this->assertSame($a, (int) DB::table(Tables::NEEDS)->where('ref', 'LX-MERGE2')->value('receiver_id'));
        $this->assertSame($a, (int) DB::table(Tables::RECEIVERS)->where('id', $b)->value('merged_into'), 'the merged record is kept');
        $this->assertSame('ada@example.org', DB::table(Tables::RECEIVERS)->where('id', $a)->value('email'));
        $this->assertSame($a, \AfricaGates\LoveExchange\Receivers::findOrCreate($station, 'A', '0809 999 8888', '', 'self', null),
            'the merged phone now finds the kept record');
        $this->assertSame([], \AfricaGates\LoveExchange\Receivers::duplicates($station));
    }

    // ── consent, read-only, the gate ────────────────────────────────────────────────

    public function test_a_nomination_waits_for_the_persons_own_consent(): void
    {
        $asst = $this->staff('asst@ayobo.example', Roles::ASSISTANT);
        $mgr = $this->staff('mgr@ayobo.example', Roles::MANAGER);
        $this->as($asst);
        $this->post('/stations/ayb', ['do' => 'register', 'channel' => 'nominated', 'item' => 'companionship', 'summary' => 'A visit for an elderly neighbour',
            'name' => 'Mama Tunde', 'phone' => '0803 444 5555', 'nominated_by' => 'Kemi, 0802 111 2222']);
        $n = DB::table(Tables::NEEDS)->where('lex_id', $_SESSION['lx_st_made']['lex_id'] ?? '')->first();
        $this->assertNotNull($n, $this->said());
        $this->assertNull($n->consent_at);
        $this->assertSame('Kemi, 0802 111 2222', DB::table(Tables::RECEIVERS)->where('id', (int) $n->receiver_id)->value('nominated_by'));

        $this->as($mgr);
        $this->verify('ayb', (int) $n->id);
        $this->assertStringContainsString('has not agreed to it yet', $this->said());
        $this->post('/stations/ayb', ['do' => 'consent', 'id' => (string) $n->id, 'words' => 'Yes, please visit me on Saturdays.']);
        $this->verify('ayb', (int) $n->id);
        $this->assertSame(Needs::ST_FIRST, $this->statusOf((int) $n->id), $this->said());
    }

    public function test_the_auditor_reads_everything_and_writes_nothing(): void
    {
        $aud = $this->staff('auditor@example.org', Roles::AUDITOR);
        $id = $this->asked('egbeda');
        $this->as($aud);
        $this->assertStringContainsString('School uniform', (string) $this->get('/stations/egb')->getBody());
        $this->verify('egb', $id);
        $this->assertSame('Your role at this station does not allow that.', $this->said());
        $this->assertSame(Needs::ST_SUBMITTED, $this->statusOf($id));
    }

    public function test_an_auditor_who_also_manages_a_station_still_writes_nothing(): void
    {
        // READ_ONLY wins "whatever else they hold": the person auditing the record must not also
        // be able to change it, or the audit is of their own work.
        $both = $this->staff('both@example.org', Roles::MANAGER);
        Roles::grant('both@example.org', Roles::AUDITOR, 'programme', (int) DB::table(Tables::PROGRAMMES)->value('id'), 'gates:admin:1');
        $id = $this->asked();
        $this->as($both);
        $this->verify('ayb', $id);
        $this->assertSame('Your role at this station does not allow that.', $this->said());
        $this->assertSame(Needs::ST_SUBMITTED, $this->statusOf($id));
    }

    public function test_the_gate_in_order(): void
    {
        $this->assertStringStartsWith('/account/login?next=', $this->get('/stations/ayb')->getHeaderLine('Location'), 'signed out');

        $this->as($this->staff('nobody@example.org'));
        $r = $this->get('/stations');
        $this->assertSame(403, $r->getStatusCode());
        $this->assertStringContainsString('does not hold a station role', (string) $r->getBody());

        $this->as($this->staff('unverified@example.org', Roles::VERIFIER, 'ayobo', false));
        $this->assertSame(403, $this->get('/stations')->getStatusCode(), 'a role on an address nobody proved is not held');

        // A privileged role on a password-only sign-in is sent for the second step.
        $this->as($this->staff('mgr@ayobo.example', Roles::MANAGER), false);
        $r = $this->get('/stations/ayb');
        $this->assertSame('/account/confirm?for=stations&next=%2Fstations%2Fayb', $r->getHeaderLine('Location'));
        $this->assertArrayHasKey('lx_stepup_sent_at', $_SESSION, 'a code was sent');
        $first = $_SESSION['lx_stepup_sent_at'];
        $this->get('/stations/ayb');
        $this->assertSame($first, $_SESSION['lx_stepup_sent_at'], 'not one code per page load');
    }
}
