<?php
declare(strict_types=1);

namespace Tests\Unit;

use AfricaGates\LoveExchange\Metrics;
use AfricaGates\LoveExchange\Tables;
use Carbon\Carbon;
use Illuminate\Database\Capsule\Manager as DB;
use Tests\TestCase;

/**
 * The dashboard's definitions, pinned BY NUMBER on a fixed clock (Metrics' docblock: the
 * daily rollup that replaces this read must reproduce them exactly). One fixture, every case a
 * definition has to decide, each answer worked out by hand in the comments.
 *
 * Now is 10 Dec 2026, 12:00 UTC. The 48-hour clock:
 *   A  Ayobo   registered 1 Dec 10:00, verified 2 Dec 08:00  → 22h, ON TIME
 *   B  Ayobo   registered 1 Dec 10:00, verified 4 Dec 10:00  → 72h, LATE
 *   C  Ayobo   registered 9 Dec 20:00, undecided             → 16h old, still has its chance: NOT COUNTED
 *   D  Ayobo   registered 5 Dec 10:00, undecided             → past 48h: a MISS, and overdue now
 *   E  Egbeda  registered 3 Dec 10:00, declined 3 Dec 20:00  → 10h, ON TIME (a decline is a decision)
 *   F  Ayobo   registered 2 Dec, withdrawn, undecided        → the person's choice: NOT COUNTED
 *   G  Ayobo   nominated 1 Dec, no consent yet               → the clock has not started: NOT COUNTED, awaiting consent
 *   H  Ayobo   nominated 1 Dec, consented 9 Dec 06:00        → clock from consent, 30h in: NOT COUNTED, not overdue
 *
 *   clock ended: A, B, D, E = 4 · on time: A, E = 2 · 50% · decided A, B, E · median of 22, 72, 10 = 22h
 */
final class LexMetricsTest extends TestCase
{
    private int $ayobo;
    private int $egbeda;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-10 12:00:00', 'UTC'));
        $this->ayobo = (int) DB::table(Tables::STATIONS)->where('slug', 'ayobo')->value('id');
        $this->egbeda = (int) DB::table(Tables::STATIONS)->where('slug', 'egbeda')->value('id');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @param array<string,mixed> $over */
    private function need(string $ref, int $station, string $created, array $over = []): int
    {
        return (int) DB::table(Tables::NEEDS)->insertGetId($over + [
            'ref' => $ref, 'lex_id' => 'LEX-ND-2026-' . substr(md5($ref), 0, 5), 'station_id' => $station, 'kind' => 'education',
            'summary' => 'A need for the dashboard', 'name' => 'P', 'phone' => '0800 000 0000', 'larger' => 0,
            'status' => 'submitted', 'owner_token_hash' => hash('sha256', $ref), 'channel' => 'self',
            'created_at' => $created, 'consent_at' => $created,
        ]);
    }

    private function verified(int $id, string $at, string $outcome = 'pass'): void
    {
        DB::table(Tables::VERIFICATIONS)->insert(['need_id' => $id, 'verifier' => 'gates:user:1', 'results_json' => '{}', 'outcome' => $outcome, 'created_at' => $at]);
    }

    private function fixture(): void
    {
        $a = $this->need('LX-AAAAAA', $this->ayobo, '2026-12-01 10:00:00', ['status' => 'handed_over', 'category' => 'developmental', 'urgency' => 'urgent',
            'published_at' => '2026-12-02 09:00:00', 'handed_over_at' => '2026-12-04 09:00:00', 'first_check_at' => '2026-12-02 08:00:00']);
        $this->verified($a, '2026-12-02 08:00:00');
        $b = $this->need('LX-BBBBBB', $this->ayobo, '2026-12-01 10:00:00', ['status' => 'first_checked', 'category' => 'survival', 'urgency' => 'emergency',
            'first_check_at' => '2026-12-04 10:00:00']);
        $this->verified($b, '2026-12-04 10:00:00');
        $this->need('LX-CCCCCC', $this->ayobo, '2026-12-09 20:00:00');
        $this->need('LX-DDDDDD', $this->ayobo, '2026-12-05 10:00:00');
        $e = $this->need('LX-EEEEEE', $this->egbeda, '2026-12-03 10:00:00', ['status' => 'declined', 'decline_reason' => 'Already met']);
        DB::table(Tables::EVENTS)->insert(['entity' => 'need', 'ref' => (string) DB::table(Tables::NEEDS)->where('id', $e)->value('lex_id'),
            'action' => 'need.declined', 'to_state' => 'declined', 'actor' => 'gates:user:2', 'created_at' => '2026-12-03 20:00:00']);
        $this->need('LX-FFFFFF', $this->ayobo, '2026-12-02 10:00:00', ['status' => 'withdrawn']);
        $this->need('LX-GGGGGG', $this->ayobo, '2026-12-01 10:00:00', ['channel' => 'nominated', 'consent_at' => null]);
        $this->need('LX-HHHHHH', $this->ayobo, '2026-12-01 10:00:00', ['channel' => 'nominated', 'consent_at' => '2026-12-09 06:00:00']);
        // Two offers on A from one person (the same number, typed two ways), one from another.
        foreach (['0803 111 2222', '+234 803 111 2222', '0805 000 0000'] as $i => $phone) {
            DB::table(Tables::OFFERS)->insert(['need_id' => $a, 'ref' => 'LX-OFFER' . $i, 'name' => 'G', 'phone' => $phone, 'what' => 'Help',
                'status' => 'offered', 'created_at' => '2026-12-02 12:00:00']);
        }
    }

    public function test_the_48_hour_clock_by_its_definition(): void
    {
        $this->fixture();
        $m = Metrics::compute([$this->ayobo, $this->egbeda]);
        $this->assertSame(8, $m['counts']['registered']);
        $this->assertSame(4, $m['counts']['clock_ended'], 'A, B, D and E: C has time left, F was withdrawn, G and H wait on consent');
        $this->assertSame(2, $m['counts']['verified_on_time'], 'A at 22h, E declined at 10h');
        $this->assertSame(50, $m['on_time_pct']);
        $this->assertSame(3, $m['counts']['decided']);
        $this->assertSame(22.0, $m['median_hours_to_verify']);
    }

    public function test_the_backlog_is_now_and_a_nomination_waits_for_its_person(): void
    {
        $this->fixture();
        $b = Metrics::compute([$this->ayobo, $this->egbeda])['backlog'];
        $this->assertSame(1, $b['overdue'], 'D only: H\'s clock started at consent, 30 hours ago');
        $this->assertSame(1, $b['awaiting_consent'], 'G');
        $this->assertSame(1, $b['awaiting_approval'], 'B');
        $this->assertSame(146, $b['oldest_approval_hours'], 'B verified 4 Dec 10:00, now 10 Dec 12:00');
        $this->assertSame([$this->ayobo => 1], $b['overdue_by_station']);
    }

    public function test_flow_figures_follow_the_cohort(): void
    {
        $this->fixture();
        $m = Metrics::compute([$this->ayobo, $this->egbeda]);
        $this->assertSame(1, $m['counts']['published']);
        $this->assertSame(1, $m['counts']['fulfilled']);
        $this->assertSame(2.0, $m['median_days_to_fulfil'], 'published 2 Dec 09:00, handed over 4 Dec 09:00');
        $this->assertSame(1, $m['by_category']['developmental']);
        $this->assertSame(1, $m['by_category']['survival']);
        $this->assertSame(6, $m['by_category'][''], 'the rest are not categorised yet, and say so');
        $this->assertSame(['self' => 6, 'assisted' => 0, 'nominated' => 2], $m['by_channel']);

        // From 3 Dec: only the needs REGISTERED since — C, D, E. Flow figures follow them.
        $p = Metrics::compute([$this->ayobo, $this->egbeda], '2026-12-03 00:00:00');
        $this->assertSame(3, $p['counts']['registered']);
        $this->assertSame(0, $p['counts']['published'], 'A was published in the period but registered before it');
        $this->assertSame(1, $p['backlog']['overdue'], 'the backlog is today\'s, whatever the period');
    }

    public function test_givers_are_people_not_offers(): void
    {
        $this->fixture();
        $m = Metrics::compute([$this->ayobo, $this->egbeda]);
        $this->assertSame(2, $m['givers'], 'three offers, two phones');
        $row = array_values(array_filter($m['per_station'], fn ($s) => $s['id'] === $this->ayobo))[0];
        $this->assertSame(2, $row['givers']);
        $this->assertSame(7, $row['registered']);
    }

    public function test_scope_is_the_viewers_stations_and_nothing_wider(): void
    {
        $this->fixture();
        $m = Metrics::compute([$this->ayobo]);
        $this->assertSame(7, $m['counts']['registered'], 'Egbeda\'s E is not counted');
        $this->assertSame(1, $m['counts']['verified_on_time']);
        $this->assertCount(1, $m['per_station']);
        $this->assertSame(0, Metrics::compute([])['counts']['registered'], 'no stations is nothing, never everything');
    }

    public function test_nothing_to_divide_by_is_not_measured_not_zero(): void
    {
        $m = Metrics::compute([$this->ayobo]);
        $this->assertNull($m['on_time_pct']);
        $this->assertNull($m['median_hours_to_verify']);
        $this->assertNull($m['median_days_to_fulfil']);
        $this->assertSame(0, $m['counts']['registered']);
    }

    public function test_targets_are_settings_and_only_whole_numbers(): void
    {
        $this->assertSame(['needs' => 20, 'givers' => 10, 'ambassadors' => 10], Metrics::targets());
        $this->assertSame(40, Metrics::compute([$this->ayobo, $this->egbeda])['target_needs']);
        [$ok] = Metrics::setTargets(['needs' => '2.5'], 'gates:user:9');
        $this->assertFalse($ok);
        [$ok] = Metrics::setTargets(['needs' => '25', 'givers' => ''], 'gates:user:9');
        $this->assertTrue($ok);
        $this->assertSame(25, Metrics::targets()['needs']);
        $this->assertSame(10, Metrics::targets()['givers'], 'an empty field changes nothing');
        $this->assertSame(1, DB::table(Tables::EVENTS)->where('action', 'targets.set')->where('actor', 'gates:user:9')->count());
    }
}
