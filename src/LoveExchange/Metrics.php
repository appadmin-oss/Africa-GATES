<?php
declare(strict_types=1);

namespace AfricaGates\LoveExchange;

use Carbon\Carbon;
use Illuminate\Database\Capsule\Manager as DB;

/**
 * The dashboard's figures (plan §3.10), every one computed from the records — the needs, the
 * verifications, the approvals, the offers — and never typed. Each definition is written
 * here, once, because a figure on a dashboard is a claim and somebody will act on it.
 *
 * ── THREE RULES ──────────────────────────────────────────────────────────────
 *
 * 1. NOT MEASURED IS NOT ZERO. A rate with nothing to divide by is null and the screen draws a
 *    dash; a measure the platform cannot make yet (money and inventory reconciliation,
 *    independent confirmation, complaints — Phases 3 to 5) is listed as NOT MEASURED, with the
 *    phase that brings it. A "0%" there would read as a finding about people (CLAUDE.md: a
 *    zero on a dashboard reads as a measurement).
 *
 * 2. A COHORT IS THE NEEDS REGISTERED IN THE PERIOD. Every flow figure (verified, published,
 *    fulfilled) follows those needs wherever they went, so "of 40 registered this month, 31
 *    were verified" is one population, never two windows counted against each other.
 *    Backlog figures (overdue now, waiting for approval) are NOW, whatever the period, and say
 *    so.
 *
 * 3. SCOPE IS THE VIEWER'S STATIONS. The caller passes the station ids the viewer's roles
 *    cover (Stations::of); this class never widens them.
 *
 * Small numbers: at pilot scale (20 needs a station) a whole programme is a few hundred rows,
 * so the figures are computed per request from the rows. Medians are taken in PHP because
 * neither database has one. The plan's daily rollup (§7, Phase 6) replaces this read when the
 * row count makes it slow, and must reproduce these definitions exactly — LexMetricsTest pins
 * them by number.
 */
final class Metrics
{
    /** Pilot targets per station (plan §3.10), as settings: a number in a template outlives the decision. */
    public const TARGETS = [
        'needs'       => ['setting' => 'lx_target_needs_per_station',       'default' => 20, 'label' => 'Needs registered'],
        'givers'      => ['setting' => 'lx_target_givers_per_station',      'default' => 10, 'label' => 'Givers'],
        'ambassadors' => ['setting' => 'lx_target_ambassadors_per_station', 'default' => 10, 'label' => 'Ambassadors'],
    ];

    /** Measures the plan asks for that the platform cannot make yet, and what brings each. */
    public const NOT_YET = [
        'Money reconciled (target 100%)'              => 'Phase 3: donations, allocations and bank reconciliation',
        'Inventory reconciled (target 100%)'          => 'Phase 4: item intake, custody and stock counts',
        'Independent confirmation (target 100%)'      => 'Phase 4: confirmation by someone who did not hand it over',
        'Complaints open and overdue'                 => 'Phase 5: complaints and incidents',
        'Ambassadors'                                 => 'ambassador registration is not built yet',
    ];

    /** @return array<string,int> target per station, from settings */
    public static function targets(): array
    {
        $out = [];
        foreach (self::TARGETS as $k => $t) {
            $v = (int) Module::settings()->get($t['setting'], (string) $t['default']);
            $out[$k] = $v > 0 ? $v : $t['default'];
        }
        return $out;
    }

    /**
     * Set the per-station targets (the Programme Director, from the dashboard).
     *
     * @param array<string,mixed> $in
     * @return array{0:bool,1:string}
     */
    public static function setTargets(array $in, string $actor): array
    {
        $set = [];
        foreach (self::TARGETS as $k => $t) {
            if (!isset($in[$k]) || trim((string) $in[$k]) === '') continue;
            if (!preg_match('/^\d{1,4}$/', trim((string) $in[$k])) || (int) $in[$k] < 1) return [false, $t['label'] . ': a whole number of at least 1.'];
            $set[$t['setting']] = (string) (int) $in[$k];
        }
        if ($set === []) return [false, 'Nothing to change.'];
        foreach ($set as $key => $v) Module::settings()->set($key, $v);
        Events::record('programme', 'love-exchange', 'targets.set', null, null, $actor, '', $set);
        return [true, 'Targets saved.'];
    }

    /**
     * Everything the dashboard shows for these stations and this period.
     *
     * @param list<int> $stationIds  the viewer's stations; empty means nothing at all
     * @param ?string   $from        UTC 'Y-m-d H:i:s', inclusive; null for since the start
     * @param ?string   $to          UTC, exclusive; null for up to now
     * @return array<string,mixed>
     */
    public static function compute(array $stationIds, ?string $from = null, ?string $to = null): array
    {
        $now = Carbon::now();
        $rows = self::cohort($stationIds, $from, $to);
        $firstDecision = self::firstDecisions($rows);
        $clock = Rules::CLOCK_HOURS * 3600;

        $c = ['registered' => count($rows), 'verified_on_time' => 0, 'clock_ended' => 0, 'decided' => 0,
              'published' => 0, 'fulfilled' => 0, 'closed' => 0, 'declined' => 0, 'withdrawn' => 0];
        $hoursToVerify = [];
        $daysToFulfil = [];
        $byCategory = array_fill_keys(array_keys(Needs::CATEGORIES), 0) + ['' => 0];
        $byUrgency = array_fill_keys(array_keys(Needs::URGENCIES), 0) + ['' => 0];
        // The seven categories of need: what people asked FOR (the classification above is staff's reading of its nature).
        $byKind = array_fill_keys(array_keys(Needs::KINDS), 0);
        $byChannel = array_fill_keys(array_keys(Needs::CHANNELS), 0);
        $byStatus = array_fill_keys(array_keys(Needs::STAGE_WORDS), 0);
        $perStation = [];

        foreach ($rows as $n) {
            $sid = (int) $n->station_id;
            $perStation[$sid] ??= ['registered' => 0, 'on_time' => 0, 'clock_ended' => 0, 'published' => 0, 'fulfilled' => 0];
            $perStation[$sid]['registered']++;
            $byStatus[(string) $n->status] = ($byStatus[(string) $n->status] ?? 0) + 1;
            $byCategory[(string) ($n->category ?? '')] = ($byCategory[(string) ($n->category ?? '')] ?? 0) + 1;
            $byUrgency[(string) ($n->urgency ?? '')] = ($byUrgency[(string) ($n->urgency ?? '')] ?? 0) + 1;
            if (isset($byKind[(string) $n->kind])) $byKind[(string) $n->kind]++;
            $byChannel[(string) ($n->channel ?? 'self')] = ($byChannel[(string) ($n->channel ?? 'self')] ?? 0) + 1;

            // ── the 48-hour clock: Rules::clockStart() → the verification decision ────
            // Decided = a verification recorded (pass or fail), a check by the admin console,
            // or a decline. The clock has ENDED for a need that was decided, or that is past 48
            // hours without a decision (that one is a miss). Not counted either way: one still
            // inside its 48 hours (it has not had its chance), one withdrawn before any decision
            // (the person's choice), and a nomination still waiting for consent (the clock has
            // not started — Rules::clockStart).
            $start = Rules::clockStart($n);
            $reg = $start?->getTimestamp();
            $decided = $firstDecision[(int) $n->id] ?? null;
            if ($decided !== null) {
                $c['decided']++;
                $secs = max(0, $decided - ($reg ?? $decided));
                $hoursToVerify[] = $secs / 3600;
                $c['clock_ended']++;
                $perStation[$sid]['clock_ended']++;
                if ($secs <= $clock) { $c['verified_on_time']++; $perStation[$sid]['on_time']++; }
            } elseif ($reg !== null && $n->status !== Needs::ST_WITHDRAWN && $now->getTimestamp() - $reg > $clock) {
                $c['clock_ended']++;
                $perStation[$sid]['clock_ended']++;
            }

            if ($n->published_at !== null) { $c['published']++; $perStation[$sid]['published']++; }
            if ($n->handed_over_at !== null || $n->status === Needs::ST_CLOSED) {
                $c['fulfilled']++;
                $perStation[$sid]['fulfilled']++;
                if ($n->published_at !== null && $n->handed_over_at !== null) {
                    $daysToFulfil[] = max(0, Carbon::parse((string) $n->handed_over_at)->getTimestamp() - Carbon::parse((string) $n->published_at)->getTimestamp()) / 86400;
                }
            }
            if ($n->status === Needs::ST_CLOSED) $c['closed']++;
            if ($n->status === Needs::ST_DECLINED) $c['declined']++;
            if ($n->status === Needs::ST_WITHDRAWN) $c['withdrawn']++;
        }

        $targets = self::targets();
        $stations = $stationIds === [] ? [] : DB::table(Tables::STATIONS)->whereIn('id', $stationIds)->orderBy('sort_order')->orderBy('name')->get()->all();
        $backlog = self::backlog($stationIds, $now);
        $givers = self::givers($stationIds, $from, $to);

        $stationRows = [];
        foreach ($stations as $s) {
            $p = $perStation[(int) $s->id] ?? ['registered' => 0, 'on_time' => 0, 'clock_ended' => 0, 'published' => 0, 'fulfilled' => 0];
            $stationRows[] = [
                'id' => (int) $s->id, 'name' => (string) ($s->display_name ?: $s->name), 'code' => (string) $s->code,
                'registered' => $p['registered'], 'target' => $targets['needs'],
                'on_time_pct' => self::pct($p['on_time'], $p['clock_ended']),
                'published' => $p['published'], 'fulfilled' => $p['fulfilled'],
                'overdue' => $backlog['overdue_by_station'][(int) $s->id] ?? 0,
                'awaiting_approval' => $backlog['approval_by_station'][(int) $s->id] ?? 0,
                'givers' => $givers['by_station'][(int) $s->id] ?? 0, 'givers_target' => $targets['givers'],
            ];
        }

        return [
            'stations' => count($stations),
            'counts' => $c,
            'on_time_pct' => self::pct($c['verified_on_time'], $c['clock_ended']),
            'median_hours_to_verify' => self::median($hoursToVerify),
            'median_days_to_fulfil' => self::median($daysToFulfil),
            'target_needs' => $targets['needs'] * count($stations),
            'target_givers' => $targets['givers'] * count($stations),
            'givers' => $givers['total'],
            'backlog' => $backlog,
            'by_status' => $byStatus,
            'by_category' => $byCategory,
            'by_urgency' => $byUrgency, 'by_kind' => $byKind,
            'by_channel' => $byChannel,
            'per_station' => $stationRows,
            'targets' => $targets,
            'computed_at' => $now->toDateTimeString(),
        ];
    }

    /** @return list<object> the needs registered in the period at these stations */
    private static function cohort(array $stationIds, ?string $from, ?string $to): array
    {
        if ($stationIds === [] || !Needs::ready()) return [];
        $q = DB::table(Tables::NEEDS)->whereIn('station_id', $stationIds);
        if ($from !== null) $q->where('created_at', '>=', $from);
        if ($to !== null) $q->where('created_at', '<', $to);
        return $q->get(['id', 'ref', 'lex_id', 'station_id', 'status', 'kind', 'category', 'urgency', 'channel', 'created_at', 'first_check_at', 'consent_at',
            'published_at', 'handed_over_at', 'closed_at'])->all();
    }

    /**
     * When each need's verification was DECIDED, as a unix time — the earliest of: a recorded
     * verification (pass or fail), the admin console's first check, or a decline (a station may
     * decline outright without filling the form, and that is a decision too; its time is in
     * the event log, the only place a decline is dated).
     *
     * @param list<object> $rows
     * @return array<int,int>
     */
    private static function firstDecisions(array $rows): array
    {
        if ($rows === []) return [];
        $ids = array_map(static fn ($r) => (int) $r->id, $rows);
        $byRef = [];
        foreach ($rows as $r) $byRef[(string) ($r->lex_id ?: $r->ref)] = (int) $r->id;
        $out = [];
        $keep = static function (int $id, int $t) use (&$out): void { $out[$id] = isset($out[$id]) ? min($out[$id], $t) : $t; };
        foreach (array_chunk(array_keys($byRef), 500) as $refs) {
            foreach (DB::table(Tables::EVENTS)->where('entity', 'need')->where('action', 'need.declined')->whereIn('ref', $refs)
                         ->selectRaw('ref, MIN(created_at) AS at')->groupBy('ref')->get() as $e) {
                if (isset($byRef[(string) $e->ref])) $keep($byRef[(string) $e->ref], Carbon::parse((string) $e->at)->getTimestamp());
            }
        }
        foreach (array_chunk($ids, 500) as $chunk) {
            foreach (DB::table(Tables::VERIFICATIONS)->whereIn('need_id', $chunk)->selectRaw('need_id, MIN(created_at) AS at')->groupBy('need_id')->get() as $v) {
                $keep((int) $v->need_id, Carbon::parse((string) $v->at)->getTimestamp());
            }
            foreach (DB::table(Tables::NEEDS)->whereIn('id', $chunk)->whereNotNull('first_check_at')->get(['id', 'first_check_at']) as $n) {
                $keep((int) $n->id, Carbon::parse((string) $n->first_check_at)->getTimestamp());
            }
        }
        return $out;
    }

    /**
     * What is waiting NOW, whatever the period: overdue for verification, and verified needs
     * waiting for an approval, with the oldest wait.
     *
     * @return array{overdue:int, awaiting_consent:int, awaiting_approval:int, oldest_approval_hours:?int,
     *               overdue_by_station:array<int,int>, approval_by_station:array<int,int>}
     */
    private static function backlog(array $stationIds, Carbon $now): array
    {
        $out = ['overdue' => 0, 'awaiting_consent' => 0, 'awaiting_approval' => 0, 'oldest_approval_hours' => null,
                'overdue_by_station' => [], 'approval_by_station' => []];
        if ($stationIds === [] || !Needs::ready()) return $out;
        foreach (DB::table(Tables::NEEDS)->whereIn('station_id', $stationIds)->where('status', Needs::ST_SUBMITTED)->get(['station_id', 'created_at', 'consent_at']) as $n) {
            $start = Rules::clockStart($n);
            if ($start === null) { $out['awaiting_consent']++; continue; }   // waiting on the person, not the station
            if ($now->getTimestamp() - $start->getTimestamp() > Rules::CLOCK_HOURS * 3600) {
                $out['overdue']++;
                $out['overdue_by_station'][(int) $n->station_id] = ($out['overdue_by_station'][(int) $n->station_id] ?? 0) + 1;
            }
        }
        foreach (DB::table(Tables::NEEDS)->whereIn('station_id', $stationIds)->where('status', Needs::ST_FIRST)->get(['station_id', 'first_check_at']) as $n) {
            $out['awaiting_approval']++;
            $out['approval_by_station'][(int) $n->station_id] = ($out['approval_by_station'][(int) $n->station_id] ?? 0) + 1;
            if ($n->first_check_at !== null) {
                $h = intdiv(max(0, $now->getTimestamp() - Carbon::parse((string) $n->first_check_at)->getTimestamp()), 3600);
                $out['oldest_approval_hours'] = max($out['oldest_approval_hours'] ?? 0, $h);
            }
        }
        return $out;
    }

    /**
     * Givers, COUNTED FROM OFFERS until giver registration exists (Phase 3): distinct people,
     * by the last ten digits of their phone (Receivers::phoneKey), who offered on a need at
     * these stations in the period. Said on the screen in those words, because "givers" will
     * mean registered givers later and the two must not be mistaken for one another.
     *
     * @return array{total:int, by_station:array<int,int>}
     */
    private static function givers(array $stationIds, ?string $from, ?string $to): array
    {
        $out = ['total' => 0, 'by_station' => []];
        if ($stationIds === [] || !Needs::ready()) return $out;
        $q = DB::table(Tables::OFFERS . ' as o')->join(Tables::NEEDS . ' as n', 'n.id', '=', 'o.need_id')->whereIn('n.station_id', $stationIds);
        if ($from !== null) $q->where('o.created_at', '>=', $from);
        if ($to !== null) $q->where('o.created_at', '<', $to);
        $all = [];
        $per = [];
        foreach ($q->get(['o.phone', 'n.station_id']) as $o) {
            $k = Receivers::phoneKey((string) $o->phone);
            $all[$k] = true;
            $per[(int) $o->station_id][$k] = true;
        }
        $out['total'] = count($all);
        foreach ($per as $sid => $keys) $out['by_station'][$sid] = count($keys);
        return $out;
    }

    /** A whole-number percentage, or null when there is nothing to divide by. */
    public static function pct(int $part, int $whole): ?int
    {
        return $whole > 0 ? (int) round(100 * $part / $whole) : null;
    }

    /** @param list<float> $xs @return ?float the median to one decimal, or null with none */
    public static function median(array $xs): ?float
    {
        if ($xs === []) return null;
        sort($xs);
        $n = count($xs);
        $m = $n % 2 ? $xs[intdiv($n, 2)] : ($xs[$n / 2 - 1] + $xs[$n / 2]) / 2;
        return round($m, 1);
    }
}
