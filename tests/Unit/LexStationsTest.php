<?php
declare(strict_types=1);

namespace Tests\Unit;

use AfricaGates\LoveExchange\Needs;
use AfricaGates\LoveExchange\Roles;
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
        $r = Needs::ask(['station_id' => $this->station($slug), 'kind' => 'item', 'summary' => 'School uniform for a 9-year-old',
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

    // ── the done-means ──────────────────────────────────────────────────────────────

    public function test_a_station_manager_verifies_and_approves_a_small_need_at_their_station_in_one_step(): void
    {
        $mgr = $this->staff('mgr@ayobo.example', Roles::MANAGER);
        $id = $this->asked();
        $this->as($mgr);

        $home = $this->get('/stations');
        $this->assertSame(303, $home->getStatusCode(), 'one station: straight in');
        $this->assertSame('/stations/ayb', $home->getHeaderLine('Location'));

        $page = (string) $this->get('/stations/ayb')->getBody();
        $this->assertStringContainsString('School uniform for a 9-year-old', $page);
        $this->assertStringContainsString('Adaeze Okafor', $page, 'the station sees who asked');

        $this->post('/stations/ayb', ['do' => 'categorise', 'id' => (string) $id, 'category' => 'learning', 'urgency' => 'high', 'value_naira' => '8,500']);
        $this->assertSame(850000, (int) DB::table(Tables::NEEDS)->where('id', $id)->value('value_minor'));
        $this->post('/stations/ayb', ['do' => 'check', 'id' => (string) $id]);
        $this->assertSame(Needs::ST_CHECKED, $this->statusOf($id), $this->said());
        $this->assertSame('gates:user:' . $mgr, DB::table(Tables::NEEDS)->where('id', $id)->value('first_check_subject'));
    }

    public function test_a_need_the_manager_registered_needs_somebody_else_to_approve_it(): void
    {
        $mgr = $this->staff('mgr@ayobo.example', Roles::MANAGER);
        $asst = $this->staff('asst@ayobo.example', Roles::ASSISTANT);
        $this->as($mgr);
        $this->post('/stations/ayb', ['do' => 'register', 'channel' => 'assisted', 'kind' => 'food', 'summary' => 'Food for a family of five this week',
            'name' => 'Bisi Ade', 'phone' => '0805 222 3333', 'consent_words' => 'Yes, the station may call me about food.']);
        $made = $_SESSION['lx_st_made'] ?? null;
        $this->assertIsArray($made, $this->said());
        $this->assertMatchesRegularExpression('~^/love-exchange/mine/[a-f0-9]{48}$~', $made['path'], 'the person\'s private link, shown once');
        $n = DB::table(Tables::NEEDS)->where('lex_id', $made['lex_id'])->first();
        $this->assertSame('assisted', $n->channel);
        $this->assertSame('gates:user:' . $mgr, $n->registered_by);
        $this->assertNotNull($n->consent_at);

        $this->post('/stations/ayb', ['do' => 'check', 'id' => (string) $n->id]);
        $this->assertSame(Needs::ST_FIRST, $this->statusOf((int) $n->id), 'registering and approving alone is one person twice');

        $this->as($asst);
        $this->post('/stations/ayb', ['do' => 'check', 'id' => (string) $n->id]);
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
        $this->assertSame(404, $this->post('/stations/ayb', ['do' => 'check', 'id' => (string) $id])->getStatusCode());
        $this->assertStringNotContainsString('School uniform', (string) $this->get('/stations/egb')->getBody());
        // Through their OWN station's address, naming Ayobo's need by id.
        $this->post('/stations/egb', ['do' => 'check', 'id' => (string) $id]);
        $this->assertSame('That request is not at this station.', $this->said());
        $this->assertSame(Needs::ST_SUBMITTED, $this->statusOf($id));
    }

    // ── ceilings and separation ─────────────────────────────────────────────────────

    public function test_a_verifier_verifies_and_never_approves_and_ceilings_hold(): void
    {
        $ver = $this->staff('ver@ayobo.example', Roles::VERIFIER);
        $asst = $this->staff('asst@ayobo.example', Roles::ASSISTANT);
        $mgr = $this->staff('mgr@ayobo.example', Roles::MANAGER);
        $id = $this->asked();
        $this->as($ver, false);   // not privileged: a password sign-in is enough
        $this->post('/stations/ayb', ['do' => 'categorise', 'id' => (string) $id, 'category' => 'survival', 'urgency' => 'critical', 'value_naira' => '50000']);
        $this->post('/stations/ayb', ['do' => 'check', 'id' => (string) $id]);
        $this->assertSame(Needs::ST_FIRST, $this->statusOf($id), 'a verifier\'s check always waits for approval');

        $this->as($asst);
        $this->post('/stations/ayb', ['do' => 'check', 'id' => (string) $id]);
        $this->assertStringContainsString('above what you can approve (₦10,000)', $this->said());
        $this->assertSame(Needs::ST_FIRST, $this->statusOf($id));

        $this->as($mgr);
        $this->post('/stations/ayb', ['do' => 'check', 'id' => (string) $id]);
        $this->assertSame(Needs::ST_CHECKED, $this->statusOf($id), $this->said());
    }

    public function test_the_same_member_cannot_check_twice(): void
    {
        $mgr = $this->staff('mgr@ayobo.example', Roles::MANAGER);
        $id = $this->asked();
        DB::table(Tables::NEEDS)->where('id', $id)->update(['larger' => 1]);
        $this->as($mgr);
        $this->post('/stations/ayb', ['do' => 'check', 'id' => (string) $id]);
        $this->assertSame(Needs::ST_FIRST, $this->statusOf($id));
        $this->post('/stations/ayb', ['do' => 'check', 'id' => (string) $id]);
        $this->assertStringContainsString('not the one who checked it first', $this->said());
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

    // ── consent, read-only, the gate ────────────────────────────────────────────────

    public function test_a_nomination_waits_for_the_persons_own_consent(): void
    {
        $asst = $this->staff('asst@ayobo.example', Roles::ASSISTANT);
        $mgr = $this->staff('mgr@ayobo.example', Roles::MANAGER);
        $this->as($asst);
        $this->post('/stations/ayb', ['do' => 'register', 'channel' => 'nominated', 'kind' => 'visit', 'summary' => 'A visit for an elderly neighbour',
            'name' => 'Mama Tunde', 'phone' => '0803 444 5555', 'nominated_by' => 'Kemi, 0802 111 2222']);
        $n = DB::table(Tables::NEEDS)->where('lex_id', $_SESSION['lx_st_made']['lex_id'] ?? '')->first();
        $this->assertNotNull($n, $this->said());
        $this->assertNull($n->consent_at);
        $this->assertSame('Kemi, 0802 111 2222', DB::table(Tables::RECEIVERS)->where('id', (int) $n->receiver_id)->value('nominated_by'));

        $this->as($mgr);
        $this->post('/stations/ayb', ['do' => 'check', 'id' => (string) $n->id]);
        $this->assertStringContainsString('has not agreed to it yet', $this->said());
        $this->post('/stations/ayb', ['do' => 'consent', 'id' => (string) $n->id, 'words' => 'Yes, please visit me on Saturdays.']);
        $this->post('/stations/ayb', ['do' => 'check', 'id' => (string) $n->id]);
        $this->assertSame(Needs::ST_CHECKED, $this->statusOf((int) $n->id), $this->said());
    }

    public function test_the_auditor_reads_everything_and_writes_nothing(): void
    {
        $aud = $this->staff('auditor@example.org', Roles::AUDITOR);
        $id = $this->asked('egbeda');
        $this->as($aud);
        $this->assertStringContainsString('School uniform', (string) $this->get('/stations/egb')->getBody());
        $this->post('/stations/egb', ['do' => 'check', 'id' => (string) $id]);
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
        $this->post('/stations/ayb', ['do' => 'check', 'id' => (string) $id]);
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
