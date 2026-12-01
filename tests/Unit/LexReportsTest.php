<?php
declare(strict_types=1);

namespace Tests\Unit;

use AfricaGates\LoveExchange\Needs;
use AfricaGates\LoveExchange\Port\Mailer;
use AfricaGates\LoveExchange\Reports;
use AfricaGates\LoveExchange\Roles;
use AfricaGates\LoveExchange\Tables;
use Carbon\Carbon;
use DI\ContainerBuilder;
use Illuminate\Database\Capsule\Manager as DB;
use Psr\Http\Message\ResponseInterface;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Tests\TestCase;

/**
 * The reports and the public transparency page (plan §3.10). What they owe:
 *   · periods are read in the display zone and only a FINISHED one is reported;
 *   · a report is SEALED — it reads the same after the rows behind it change, says so when its
 *     stored figures no longer match their seal, and a second generation is a new version;
 *   · the schedule makes each report once and sends it once, to its audience and nobody else;
 *   · each report is read only by the people it is for;
 *   · the public sees counts that name nobody, and a quarterly report only once the Director
 *     published it.
 *
 * Now is Thursday 10 Dec 2026, 12:00 UTC (13:00 in Lagos).
 */
final class LexReportsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-10 12:00:00', 'UTC'));
        $_SESSION = [];
        // The programme existed before every period these tests report on.
        DB::table(Tables::PROGRAMMES)->update(['created_at' => '2026-01-01 00:00:00']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function station(string $slug): int
    {
        return (int) DB::table(Tables::STATIONS)->where('slug', $slug)->value('id');
    }

    private function programme(): int
    {
        return (int) DB::table(Tables::PROGRAMMES)->value('id');
    }

    /** A request registered at a moment, by the person (UTC). */
    private function need(string $slug, string $at, string $summary = 'School uniform for a 9-year-old', string $name = 'Adaeze Okafor'): int
    {
        Carbon::setTestNow(Carbon::parse($at, 'UTC'));
        $r = Needs::ask(['station_id' => $this->station($slug), 'item' => 'uniform', 'summary' => $summary, 'name' => $name,
            'phone' => '0803 ' . random_int(100, 999) . ' 4567', 'agree' => '1']);
        Carbon::setTestNow(Carbon::parse('2026-12-10 12:00:00', 'UTC'));
        $this->assertTrue($r['ok']);
        return (int) DB::table(Tables::NEEDS)->where('ref', $r['ref'])->value('id');
    }

    private function mailer(): Mailer
    {
        return new class implements Mailer {
            /** @var list<array{to:string, subject:string, plain:string}> */
            public array $sent = [];
            public function send(string $to, string $subject, string $html, string $plain, string $unsubscribeUrl = ''): bool
            {
                $this->sent[] = compact('to', 'subject', 'plain');
                return true;
            }
            public function alertStaff(string $subject, string $body): void {}
            public function normalise(string $email): string { return strtolower(trim($email)); }
            public function addressHash(string $email): string { return hash('sha256', $email); }
            public function optOutUrl(string $site, string $email): string { return $site . '/stop'; }
        };
    }

    private function member(string $email, string $name = ''): int
    {
        return (int) DB::table('gates_users')->insertGetId(['name' => $name ?: 'Member ' . $email, 'email' => $email, 'password_hash' => 'x',
            'status' => 'active', 'email_verified' => 1, 'created_at' => date('Y-m-d H:i:s')]);
    }

    private function as(int $id): void
    {
        $_SESSION = ['user_id' => $id, 'acct_proof' => 'email'];
    }

    private function get(string $path): ResponseInterface
    {
        $b = new ContainerBuilder();
        $b->addDefinitions(dirname(__DIR__, 2) . '/config/container.php');
        AppFactory::setContainer($b->build());
        $app = AppFactory::create();
        (require dirname(__DIR__, 2) . '/src/routes.php')($app);
        $app->addRoutingMiddleware();
        $app->addErrorMiddleware(false, false, false);
        return $app->handle((new ServerRequestFactory())->createServerRequest('GET', $path));
    }

    private function post(string $path, array $body): ResponseInterface
    {
        $b = new ContainerBuilder();
        $b->addDefinitions(dirname(__DIR__, 2) . '/config/container.php');
        AppFactory::setContainer($b->build());
        $app = AppFactory::create();
        (require dirname(__DIR__, 2) . '/src/routes.php')($app);
        $app->addRoutingMiddleware();
        $app->addErrorMiddleware(false, false, false);
        return $app->handle((new ServerRequestFactory())->createServerRequest('POST', $path)->withParsedBody($body));
    }

    // ── periods ─────────────────────────────────────────────────────────────────────

    public function test_periods_are_read_in_lagos_and_only_a_finished_one_is_reported(): void
    {
        $now = Carbon::now();
        $this->assertSame(['start' => '2026-12-06 23:00:00', 'end' => '2026-12-13 23:00:00', 'label' => 'Week of 7 Dec – 13 Dec 2026'],
            Reports::periodAt('weekly', $now), 'Monday 00:00 in Lagos is Sunday 23:00 UTC');
        $this->assertSame(['start' => '2026-11-29 23:00:00', 'end' => '2026-12-06 23:00:00', 'label' => 'Week of 30 Nov – 6 Dec 2026'],
            Reports::lastComplete('weekly', $now));
        $this->assertSame(['start' => '2026-10-31 23:00:00', 'end' => '2026-11-30 23:00:00', 'label' => 'November 2026'],
            Reports::lastComplete('monthly', $now));
        $this->assertSame(['start' => '2026-06-30 23:00:00', 'end' => '2026-09-30 23:00:00', 'label' => 'Q3 2026 (Jul – Sep)'],
            Reports::lastComplete('quarterly', $now));
    }

    // ── what a report says, and the seal ────────────────────────────────────────────

    public function test_a_report_counts_the_period_and_stays_as_it_was_made(): void
    {
        $period = Reports::lastComplete('weekly');
        $in = $this->need('ayobo', '2026-12-01 09:00:00');
        $this->need('ayobo', '2026-12-08 09:00:00', 'Shoes for school this week');   // after the period
        $this->need('egbeda', '2026-12-02 09:00:00');                                // another station
        $r = Reports::generate('weekly', 'station', $this->station('ayobo'), $period, 'system');
        $p = Reports::payload($r);
        $this->assertSame(1, $p['cohort']['registered']);
        $this->assertSame(1, $p['activity']['need.registered'], 'the registration event is inside the week');
        $this->assertSame(hash('sha256', (string) $r->payload_json), $r->sha256);

        // The rows move on; the sealed report does not.
        DB::table(Tables::NEEDS)->where('id', $in)->update(['status' => 'declined']);
        $this->need('ayobo', '2026-12-03 09:00:00', 'A late registration into the same week');
        $again = Reports::generate('weekly', 'station', $this->station('ayobo'), $period, 'system');
        $this->assertSame((int) $r->id, (int) $again->id, 'asked for "the" report, the schedule gets the sealed one');
        $this->assertSame(1, Reports::payload($again)['cohort']['registered']);

        $v2 = Reports::generate('weekly', 'station', $this->station('ayobo'), $period, 'gates:user:1', true);
        $this->assertSame(2, (int) $v2->version);
        $this->assertSame(2, Reports::payload($v2)['cohort']['registered'], 'a new version sees the rows as they are now');
        $this->assertSame(2, DB::table(Tables::REPORTS)->count(), 'version 1 is kept');
    }

    public function test_activity_is_what_happened_in_the_period_whenever_the_request_was_made(): void
    {
        $old = $this->need('ayobo', '2026-11-10 09:00:00');
        $lex = (string) DB::table(Tables::NEEDS)->where('id', $old)->value('lex_id');
        foreach (['2026-12-02 10:00:00' => 'need.verified', '2026-12-03 10:00:00' => 'need.published', '2026-12-09 10:00:00' => 'need.handed_over'] as $at => $action) {
            DB::table(Tables::EVENTS)->insert(['entity' => 'need', 'ref' => $lex, 'action' => $action, 'actor' => 'gates:user:1', 'created_at' => $at]);
        }
        $p = Reports::payload(Reports::generate('weekly', 'station', $this->station('ayobo'), Reports::lastComplete('weekly'), 'system'));
        $this->assertSame(0, $p['cohort']['registered'], 'registered weeks before');
        $this->assertSame(1, $p['activity']['need.verified']);
        $this->assertSame(1, $p['activity']['need.published']);
        $this->assertSame(0, $p['activity']['need.handed_over'], 'the hand-over was the following week');
    }

    public function test_a_report_altered_after_sealing_shows_nothing_and_says_so(): void
    {
        $this->need('ayobo', '2026-12-01 09:00:00');
        $r = Reports::generate('monthly', 'programme', $this->programme(), Reports::lastComplete('monthly'), 'system');
        DB::table(Tables::REPORTS)->where('id', $r->id)->update(['payload_json' => str_replace('"registered":0', '"registered":99', (string) $r->payload_json)]);
        $this->assertNull(Reports::payload(DB::table(Tables::REPORTS)->where('id', $r->id)->first()));
        $aud = $this->member('aud@example.org');
        Roles::grant('aud@example.org', Roles::AUDITOR, 'programme', $this->programme(), 'gates:admin:1');
        $this->as($aud);
        $page = (string) $this->get('/stations/reports/' . $r->id)->getBody();
        $this->assertStringContainsString('does not match its seal', $page);
        $this->assertStringNotContainsString('>99<', $page);
    }

    // ── the schedule ────────────────────────────────────────────────────────────────

    public function test_the_schedule_makes_each_report_once_and_sends_it_once_to_its_audience(): void
    {
        $this->member('mgr@ayobo.example');
        Roles::grant('mgr@ayobo.example', Roles::MANAGER, 'station', $this->station('ayobo'), 'gates:admin:1');
        Roles::grant('ver@ayobo.example', Roles::VERIFIER, 'station', $this->station('ayobo'), 'gates:admin:1');
        Roles::grant('mgr@egbeda.example', Roles::MANAGER, 'station', $this->station('egbeda'), 'gates:admin:1');
        Roles::grant('dir@example.org', Roles::DIRECTOR, 'programme', $this->programme(), 'gates:admin:1');
        Roles::grant('fin@example.org', Roles::FINANCE, 'region', (int) DB::table(Tables::REGIONS)->value('id'), 'gates:admin:1');
        $this->need('ayobo', '2026-12-01 09:00:00');

        // No transport: every report is made, none is claimed — the first tick that can send does.
        $this->assertSame(0, Reports::sweep(null));
        $stations = DB::table(Tables::STATIONS)->where('active', 1)->count();
        $this->assertSame($stations + 2, DB::table(Tables::REPORTS)->count(), 'a weekly per station, the month, the quarter');
        $this->assertSame(0, DB::table(Tables::REPORTS)->whereNotNull('sent_at')->count());

        $m = $this->mailer();
        $sent = Reports::sweep($m, 'https://example.org');
        $this->assertSame($stations + 2, $sent);
        $this->assertSame(0, Reports::sweep($m, 'https://example.org'), 'a second tick sends nothing');

        $to = static fn (string $kind, ?string $scope = null) => array_values(array_unique(array_map(static fn ($s) => $s['to'],
            array_filter($m->sent, static fn ($s) => str_contains($s['subject'], $kind) && ($scope === null || str_contains($s['plain'], $scope))))));
        $this->assertSame(['mgr@ayobo.example'], $to('Weekly', 'Ayobo'), 'the station\'s manager — not its verifier, not another station');
        $this->assertSame(['dir@example.org', 'fin@example.org'], $to('Monthly'));
        $this->assertStringContainsString('/stations/reports/', implode(' ', array_column($m->sent, 'plain')));
        foreach ($m->sent as $mail) $this->assertStringNotContainsString('Adaeze', $mail['plain'], 'a report mail names nobody');
    }

    public function test_two_ticks_that_read_the_same_unsent_report_send_it_once(): void
    {
        // The race the claim exists for: both ticks loaded the row while it was unsent. The
        // sweep's own "sent_at === null" check cannot stop this; only the claim can.
        Roles::grant('dir@example.org', Roles::DIRECTOR, 'programme', $this->programme(), 'gates:admin:1');
        $stale = Reports::generate('monthly', 'programme', $this->programme(), Reports::lastComplete('monthly'), 'system');
        $m = $this->mailer();
        $this->assertTrue(Reports::send($stale, $m));
        $this->assertFalse(Reports::send($stale, $m), 'the second tick finds it claimed');
        $this->assertCount(1, $m->sent);
    }

    public function test_nothing_is_reported_for_a_period_before_love_exchange_existed(): void
    {
        DB::table(Tables::PROGRAMMES)->update(['created_at' => '2026-12-08 00:00:00']);
        Reports::sweep(null);
        $this->assertSame(0, DB::table(Tables::REPORTS)->count());
    }

    // ── who reads ───────────────────────────────────────────────────────────────────

    public function test_each_report_is_read_only_by_the_people_it_is_for(): void
    {
        $ayobo = Reports::generate('weekly', 'station', $this->station('ayobo'), Reports::lastComplete('weekly'), 'system');
        $egbeda = Reports::generate('weekly', 'station', $this->station('egbeda'), Reports::lastComplete('weekly'), 'system');
        $month = Reports::generate('monthly', 'programme', $this->programme(), Reports::lastComplete('monthly'), 'system');

        $mgr = $this->member('mgr@ayobo.example');
        Roles::grant('mgr@ayobo.example', Roles::MANAGER, 'station', $this->station('ayobo'), 'gates:admin:1');
        $this->as($mgr);
        $this->assertSame(200, $this->get('/stations/reports/' . $ayobo->id)->getStatusCode());
        $this->assertSame(404, $this->get('/stations/reports/' . $egbeda->id)->getStatusCode());
        $this->assertSame(404, $this->get('/stations/reports/' . $month->id)->getStatusCode());
        $list = (string) $this->get('/stations/reports')->getBody();
        $this->assertStringContainsString('/stations/reports/' . $ayobo->id, $list);
        $this->assertStringNotContainsString('/stations/reports/' . $month->id . '"', $list);

        $fin = $this->member('fin@example.org');
        Roles::grant('fin@example.org', Roles::FINANCE, 'region', (int) DB::table(Tables::REGIONS)->value('id'), 'gates:admin:1');
        $this->as($fin);
        $this->assertSame(200, $this->get('/stations/reports/' . $month->id)->getStatusCode());
    }

    public function test_the_csv_explains_itself_and_its_download_is_logged(): void
    {
        $this->need('ayobo', '2026-11-15 09:00:00');   // inside November in Lagos
        $r = Reports::generate('monthly', 'programme', $this->programme(), Reports::lastComplete('monthly'), 'system');
        $aud = $this->member('aud@example.org');
        Roles::grant('aud@example.org', Roles::AUDITOR, 'programme', $this->programme(), 'gates:admin:1');
        $this->as($aud);
        $csv = (string) $this->get('/stations/reports/' . $r->id . '.csv')->getBody();
        $this->assertStringContainsString('Monthly programme report', $csv);
        $this->assertStringContainsString((string) $r->sha256, $csv, 'the seal travels with the file');
        $this->assertStringContainsString('"Registered in the period",registered,1', $csv);
        $this->assertSame(1, DB::table(Tables::EVENTS)->where('action', 'export.report')->count());
    }

    // ── the Director's acts ─────────────────────────────────────────────────────────

    public function test_only_the_director_generates_and_publishes_and_only_a_finished_quarter(): void
    {
        $mgr = $this->member('mgr@ayobo.example');
        Roles::grant('mgr@ayobo.example', Roles::MANAGER, 'station', $this->station('ayobo'), 'gates:admin:1');
        $this->as($mgr);
        $this->assertSame(404, $this->post('/stations/reports', ['do' => 'generate', 'kind' => 'monthly', 'day' => '2026-11-15'])->getStatusCode());

        $dir = $this->member('dir@example.org', 'Ngozi Director');
        Roles::grant('dir@example.org', Roles::DIRECTOR, 'programme', $this->programme(), 'gates:admin:1');
        $this->as($dir);
        $this->post('/stations/reports', ['do' => 'generate', 'kind' => 'monthly', 'day' => '2026-12-05']);
        $this->assertStringContainsString('has not finished', (string) $_SESSION['lx_rep_error']);
        $this->post('/stations/reports', ['do' => 'generate', 'kind' => 'quarterly', 'day' => '2026-08-15']);
        $q = DB::table(Tables::REPORTS)->where('kind', 'quarterly')->first();
        $this->assertNotNull($q, (string) ($_SESSION['lx_rep_error'] ?? ''));
        $this->assertSame('gates:user:' . $dir, $q->generated_by);

        $month = Reports::generate('monthly', 'programme', $this->programme(), Reports::lastComplete('monthly'), 'system');
        [$ok] = Reports::publish((int) $month->id, 'gates:user:' . $dir);
        $this->assertFalse($ok, 'only a quarterly report goes public');
        $running = Reports::generate('quarterly', 'programme', $this->programme(), Reports::periodAt('quarterly', Carbon::now()), 'system');
        [$ok, $msg] = Reports::publish((int) $running->id, 'gates:user:' . $dir);
        $this->assertFalse($ok, 'a quarter still running never goes public');
        $this->assertStringContainsString('has not finished', $msg);
        $this->post('/stations/reports', ['do' => 'publish', 'id' => (string) $q->id]);
        $this->assertNotNull(DB::table(Tables::REPORTS)->where('id', $q->id)->value('published_at'));
    }

    // ── the public page ─────────────────────────────────────────────────────────────

    public function test_the_public_page_shows_counts_that_name_nobody(): void
    {
        $this->need('ayobo', '2026-12-01 09:00:00', 'Uniform for my daughter please', 'Adaeze Okafor');
        $this->need('egbeda', '2026-12-02 09:00:00', 'Food for a family of five', 'Bisi Ade');
        $page = (string) $this->get('/love-exchange/transparency')->getBody();
        $this->assertStringContainsString('How Love Exchange is doing', $page);
        $this->assertMatchesRegularExpression('/Requests received<\/dt><dd><span class="lxs-kpi__n">2</', $page);
        $this->assertStringContainsString('Not measured yet', $page, 'money is not a zero');
        // Checked from the admin console counts as checked in person: the public is never told fewer were seen than were.
        \AfricaGates\LoveExchange\Needs::check((int) DB::table(Tables::NEEDS)->value('id'), 7);
        $page = (string) $this->get('/love-exchange/transparency')->getBody();
        $this->assertMatchesRegularExpression('/Checked in person<\/dt><dd><span class="lxs-kpi__n">1</', $page);
        foreach (['Adaeze', 'Okafor', 'Bisi', '0803', 'Uniform for my daughter', 'Food for a family'] as $private) {
            $this->assertStringNotContainsString($private, $page, $private);
        }
    }

    public function test_a_quarterly_report_is_public_only_once_published_and_shows_its_sealed_figures(): void
    {
        $this->need('ayobo', '2026-08-10 09:00:00');
        $q = Reports::generate('quarterly', 'programme', $this->programme(), Reports::lastComplete('quarterly'), 'system');
        $this->assertSame(404, $this->get('/love-exchange/transparency/' . $q->id)->getStatusCode(), 'not before it is published');
        Reports::publish((int) $q->id, 'gates:user:1');
        $this->need('ayobo', '2026-08-11 09:00:00');   // after publication, into the same quarter
        $page = (string) $this->get('/love-exchange/transparency/' . $q->id)->getBody();
        $this->assertStringContainsString('Q3 2026', $page);
        $this->assertMatchesRegularExpression('/Requests received<\/dt><dd><span class="lxs-kpi__n">1</', $page, 'the sealed count, not today\'s');
        $this->assertStringContainsString('/love-exchange/transparency/' . $q->id, (string) $this->get('/love-exchange/transparency')->getBody());
    }
}
