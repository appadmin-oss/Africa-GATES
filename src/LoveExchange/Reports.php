<?php
declare(strict_types=1);

namespace AfricaGates\LoveExchange;

use AfricaGates\Support\DisplayTime;
use Carbon\Carbon;
use Illuminate\Database\Capsule\Manager as DB;

/**
 * The reports (plan §3.10): WEEKLY per station, MONTHLY for the programme (to the Programme
 * Director and Finance), QUARTERLY for the board — and, once the Director publishes it, for the
 * public transparency page.
 *
 * ── A REPORT IS SEALED WHEN IT IS GENERATED ──────────────────────────────────
 * The figures are frozen in lx_reports.payload_json with the SHA-256 of that JSON. A report is a
 * thing somebody was SENT; if it recomputed on every view, the Monday report a manager acted on
 * would read differently by the next month with nothing on any screen saying why — the fault this
 * codebase already paid for on its published results (CLAUDE.md: a published result is the one
 * that was announced). Generating a period again writes VERSION 2 and keeps version 1.
 *
 * ── WHAT A REPORT SAYS ───────────────────────────────────────────────────────
 *   · REGISTERED IN THE PERIOD — the cohort, by Metrics' own definitions (one set of definitions,
 *     so the dashboard and the report cannot disagree about what "verified on time" means). Where
 *     each of those requests is is AS AT GENERATION, and the report says so.
 *   · DONE IN THE PERIOD — activity, from the event log: how many requests were verified,
 *     approved, published, matched, handed over, closed or declined DURING the period, whenever
 *     they were registered. A week's work is mostly older requests; a cohort alone would hide it.
 *   · WAITING AT GENERATION — the backlog the moment the report was made.
 *   · NOT MEASURED YET — Metrics::NOT_YET, so a missing figure is never a zero.
 *   · PUBLIC — a separate, smaller section of counts that name and describe nobody. Only this
 *     section ever reaches the transparency page, so what the public sees is decided here, once,
 *     not by a template choosing fields.
 *
 * Periods are read in the DISPLAY ZONE (DisplayTime): a Lagos week starts Monday 00:00 in Lagos.
 * Only a COMPLETE period is reported; the unfinished one is the dashboard's.
 */
final class Reports
{
    public const KINDS = [
        'weekly'    => ['label' => 'Weekly station report',    'scope' => 'station'],
        'monthly'   => ['label' => 'Monthly programme report', 'scope' => 'programme'],
        'quarterly' => ['label' => 'Quarterly board report',   'scope' => 'programme'],
    ];

    /** Who each kind is SENT to (and, with the Auditor, who may read it). */
    public const AUDIENCE = [
        'weekly'    => [Roles::MANAGER, Roles::ASSISTANT],
        'monthly'   => [Roles::DIRECTOR, Roles::FINANCE],
        'quarterly' => [Roles::DIRECTOR, Roles::FINANCE, Roles::AUDITOR],
    ];

    /** The activity a report counts, in the order of the work, with the words it prints. */
    public const ACTIVITY = [
        'need.registered'  => 'Registered',
        'need.verified'    => 'Verified (5 tests)',
        'need.approved'    => 'Approval steps taken',
        'need.published'   => 'Approved and published',
        'need.matched'     => 'Matched with a giver',
        'need.handed_over' => 'Handed over',
        'need.closed'      => 'Closed with a thank-you',
        'need.declined'    => 'Declined',
        'need.withdrawn'   => 'Withdrawn by the person',
    ];

    // ── periods ──────────────────────────────────────────────────────────────────────

    /**
     * The period of this kind that CONTAINS $at (display zone), as UTC bounds and a label.
     *
     * @return array{start:string, end:string, label:string}
     */
    public static function periodAt(string $kind, Carbon $at): array
    {
        $z = $at->copy()->setTimezone(DisplayTime::zone());
        [$start, $end] = match ($kind) {
            'weekly'    => [$z->copy()->startOfWeek(Carbon::MONDAY), $z->copy()->startOfWeek(Carbon::MONDAY)->addWeek()],
            'monthly'   => [$z->copy()->startOfMonth(), $z->copy()->startOfMonth()->addMonth()],
            'quarterly' => [$z->copy()->firstOfQuarter()->startOfDay(), $z->copy()->firstOfQuarter()->startOfDay()->addMonths(3)],
            default     => throw new \InvalidArgumentException("Unknown report kind $kind"),
        };
        $last = $end->copy()->subDay();
        $label = match ($kind) {
            'weekly'    => 'Week of ' . $start->format('j M') . ' – ' . $last->format('j M Y'),
            'monthly'   => $start->format('F Y'),
            'quarterly' => 'Q' . $start->quarter . ' ' . $start->format('Y') . ' (' . $start->format('M') . ' – ' . $last->format('M') . ')',
        };
        return ['start' => $start->copy()->setTimezone('UTC')->format('Y-m-d H:i:s'),
                'end' => $end->copy()->setTimezone('UTC')->format('Y-m-d H:i:s'), 'label' => $label];
    }

    /** The most recent COMPLETE period of this kind. @return array{start:string, end:string, label:string} */
    public static function lastComplete(string $kind, ?Carbon $now = null): array
    {
        $now ??= Carbon::now();
        $current = self::periodAt($kind, $now);
        return self::periodAt($kind, Carbon::parse($current['start'], 'UTC')->subSecond());
    }

    // ── building ─────────────────────────────────────────────────────────────────────

    /**
     * The figures for one report, computed now. The caller seals them (generate()).
     *
     * @param list<int> $stationIds the stations in scope
     * @return array<string,mixed>
     */
    public static function build(string $kind, array $stationIds, array $period, string $scopeName): array
    {
        $m = Metrics::compute($stationIds, $period['start'], $period['end']);
        $activity = self::activity($stationIds, $period['start'], $period['end']);
        $stationNames = [];
        foreach ($m['per_station'] as $s) $stationNames[$s['id']] = $s['name'];
        return [
            'format' => 1,
            'kind' => $kind, 'kind_label' => self::KINDS[$kind]['label'], 'scope_name' => $scopeName,
            'period' => $period, 'zone' => DisplayTime::abbr(),
            'cohort' => [
                'registered' => $m['counts']['registered'], 'target' => $m['target_needs'],
                'decided' => $m['counts']['decided'], 'clock_ended' => $m['counts']['clock_ended'],
                'verified_on_time' => $m['counts']['verified_on_time'], 'on_time_pct' => $m['on_time_pct'],
                'median_hours_to_verify' => $m['median_hours_to_verify'],
                'published' => $m['counts']['published'], 'fulfilled' => $m['counts']['fulfilled'], 'closed' => $m['counts']['closed'],
                'declined' => $m['counts']['declined'], 'withdrawn' => $m['counts']['withdrawn'],
                'median_days_to_fulfil' => $m['median_days_to_fulfil'],
                'by_status' => $m['by_status'], 'by_category' => $m['by_category'], 'by_urgency' => $m['by_urgency'], 'by_kind' => $m['by_kind'] ?? [], 'by_channel' => $m['by_channel'],
                'givers' => $m['givers'], 'target_givers' => $m['target_givers'],
            ],
            'activity' => $activity,
            'backlog' => array_intersect_key($m['backlog'], array_flip(['overdue', 'awaiting_consent', 'awaiting_approval', 'oldest_approval_hours'])),
            'per_station' => $m['per_station'],
            'not_measured' => Metrics::NOT_YET,
            'public' => self::publicPart($m, $activity, self::checked($stationIds, $period['start'], $period['end'])),
            'definitions' => [
                'Registered in the period: requests whose registration falls inside it. Where they are now is as at generation.',
                'Done in the period: steps recorded in the event log inside it, for requests registered at any time.',
                'Verified within ' . Rules::CLOCK_HOURS . ' hours: of the requests whose clock has run (registration, or consent for a nomination), the share decided in time.',
                'Givers are counted from offers (distinct phone numbers) until giver registration exists.',
            ],
            'computed_at' => $m['computed_at'],
        ];
    }

    /**
     * How many of each step happened IN the window at these stations, from the event log.
     *
     * @return array<string,int>
     */
    public static function activity(array $stationIds, string $from, string $to): array
    {
        $out = array_fill_keys(array_keys(self::ACTIVITY), 0);
        if ($stationIds === []) return $out;
        foreach (DB::table(Tables::EVENTS . ' as e')->join(Tables::NEEDS . ' as n', 'n.lex_id', '=', 'e.ref')
                     ->where('e.entity', 'need')->whereIn('n.station_id', $stationIds)
                     ->whereIn('e.action', array_keys(self::ACTIVITY))
                     ->where('e.created_at', '>=', $from)->where('e.created_at', '<', $to)
                     ->selectRaw('e.action AS action, COUNT(*) AS n')->groupBy('e.action')->get() as $r) {
            $out[(string) $r->action] = (int) $r->n;
        }
        return $out;
    }

    /**
     * Requests that PASSED a check in the window, by any path: the 5-test verification or the admin
     * console's check both stamp first_check_at, so it is the one honest count of "checked in
     * person". Counting the verification event alone would leave out every request the admin
     * console checked, and tell the public fewer people were seen than were.
     */
    public static function checked(array $stationIds, string $from, string $to): int
    {
        if ($stationIds === []) return 0;
        return DB::table(Tables::NEEDS)->whereIn('station_id', $stationIds)->whereNotNull('first_check_at')
            ->where('first_check_at', '>=', $from)->where('first_check_at', '<', $to)->count();
    }

    /**
     * The only part of a report that may reach the public: counts, by category and by station,
     * of requests and of help that arrived — nothing that names, describes or locates a person,
     * no declines by station (at pilot size "one declined at Ijaiye" is a person), no amounts
     * per request. Decided HERE, once, so a template cannot publish a field by choosing it.
     *
     * @param array<string,mixed> $m Metrics::compute() output
     * @param array<string,int>   $activity
     * @return array<string,mixed>
     */
    public static function publicPart(array $m, array $activity, int $checked): array
    {
        return [
            'registered' => $m['counts']['registered'],
            'verified' => $checked,
            'published' => $activity['need.published'],
            'fulfilled' => $activity['need.handed_over'],
            'closed' => $activity['need.closed'],
            'on_time_pct' => $m['on_time_pct'],
            'median_days_to_fulfil' => $m['median_days_to_fulfil'],
            'by_category' => array_diff_key($m['by_category'], ['' => true]),
            'by_kind' => $m['by_kind'] ?? [],
            'stations' => array_map(static fn ($s) => ['name' => $s['name'], 'registered' => $s['registered'], 'fulfilled' => $s['fulfilled']], $m['per_station']),
        ];
    }

    /**
     * Build and SEAL one report. With $again false, an existing report for this period is
     * returned as it is (the maintenance sweep asks for "the" report); with $again true a new
     * version is written beside it (a person asked for it to be generated again).
     */
    public static function generate(string $kind, string $scopeType, int $scopeId, array $period, string $actor, bool $again = false): object
    {
        $key = fn () => DB::table(Tables::REPORTS)->where('kind', $kind)->where('scope_type', $scopeType)->where('scope_id', $scopeId)
            ->where('period_start', $period['start']);
        $latest = $key()->orderByDesc('version')->first();
        if ($latest && !$again) return $latest;
        [$ids, $name] = self::scope($scopeType, $scopeId);
        $payload = self::build($kind, $ids, $period, $name);
        $json = (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $version = $latest ? (int) $latest->version + 1 : 1;
        try {
            $id = (int) DB::table(Tables::REPORTS)->insertGetId([
                'kind' => $kind, 'scope_type' => $scopeType, 'scope_id' => $scopeId, 'period_start' => $period['start'],
                'period_end' => $period['end'], 'version' => $version, 'generated_at' => Carbon::now()->toDateTimeString(),
                'generated_by' => $actor, 'payload_json' => $json, 'sha256' => hash('sha256', $json),
            ]);
        } catch (\Throwable) {
            // Another tick generated this version a moment ago (the UNIQUE key): theirs stands.
            return $key()->orderByDesc('version')->first();
        }
        Events::record('report', (string) $id, 'report.generated', null, $kind, $actor, '',
            ['scope' => "$scopeType:$scopeId", 'period' => $period['label'], 'version' => $version]);
        return DB::table(Tables::REPORTS)->where('id', $id)->first();
    }

    /** @return array{0:list<int>, 1:string} the stations a scope covers, and its name */
    public static function scope(string $type, int $id): array
    {
        if ($type === 'station') {
            $s = DB::table(Tables::STATIONS)->where('id', $id)->first();
            return [$s ? [(int) $s->id] : [], $s ? (string) ($s->display_name ?: $s->name) : 'A station'];
        }
        $p = DB::table(Tables::PROGRAMMES)->where('id', $id)->first();
        $ids = DB::table(Tables::STATIONS . ' as s')->join(Tables::REGIONS . ' as r', 'r.id', '=', 's.region_id')
            ->where('r.programme_id', $id)->pluck('s.id')->map(static fn ($v) => (int) $v)->all();
        return [$ids, $p ? (string) $p->name : 'The programme'];
    }

    /** The sealed figures, checked against their seal. Null when the row was altered after sealing. */
    public static function payload(object $report): ?array
    {
        if (!hash_equals((string) $report->sha256, hash('sha256', (string) $report->payload_json))) return null;
        $p = json_decode((string) $report->payload_json, true);
        return is_array($p) ? $p : null;
    }

    // ── who reads, who is sent ───────────────────────────────────────────────────────

    /** May this address read this report? */
    public static function mayRead(string $email, object $report): bool
    {
        if (Stations::readsEverything($email)) return true;
        if ($report->kind === 'weekly') return Stations::may($email, 'view', (int) $report->scope_id);
        foreach (Roles::held($email) as $r) if (in_array($r->role, self::AUDIENCE[$report->kind] ?? [], true)) return true;
        return false;
    }

    /** @return list<object> the reports this address may read, newest period first */
    public static function visibleTo(string $email, int $limit = 200): array
    {
        $out = [];
        foreach (DB::table(Tables::REPORTS)->orderByDesc('period_start')->orderBy('kind')->orderBy('scope_id')->orderByDesc('version')
                     ->limit(2000)->get(['id', 'kind', 'scope_type', 'scope_id', 'period_start', 'period_end', 'version', 'generated_at',
                                         'generated_by', 'sent_at', 'recipients', 'published_at']) as $r) {
            if (!self::mayRead($email, $r)) continue;
            $out[] = $r;
            if (count($out) >= $limit) break;
        }
        return $out;
    }

    /** @return list<string> the addresses a report is SENT to: the live holders of its audience roles over its scope */
    public static function recipients(object $report): array
    {
        $emails = [];
        foreach (DB::table(Tables::ROLES)->whereNull('revoked_at')->whereIn('role', self::AUDIENCE[$report->kind] ?? [])->get() as $r) {
            if ($report->scope_type === 'station' && !Roles::covers($r, (int) $report->scope_id)) continue;
            $emails[strtolower((string) $r->email)] = true;
        }
        $list = array_keys($emails);
        sort($list);
        return $list;
    }

    // ── the scheduled run ────────────────────────────────────────────────────────────

    /**
     * Every maintenance tick: for each kind, the last COMPLETE period gets its report (generated
     * once, sealed) and is SENT once — the row is CLAIMED (sent_at stamped where it is still null)
     * before any mail goes, so two ticks never send twice. Cheap when there is nothing to do: one
     * lookup per kind and scope.
     *
     * Nothing before the programme existed is reported, and nothing is sent without a transport:
     * with no mailer the report is still generated (it is readable on the page) but left unclaimed,
     * so the first tick that can send does.
     *
     * @return int reports sent
     */
    public static function sweep(?Port\Mailer $mailer, ?string $site = null, ?Carbon $now = null): int
    {
        if (!\AfricaGates\Support\SchemaHas::table(Tables::REPORTS)) return 0;
        $now ??= Carbon::now();
        $programme = DB::table(Tables::PROGRAMMES)->orderBy('id')->first();
        if (!$programme) return 0;
        $born = (string) $programme->created_at;
        $sent = 0;
        foreach (array_keys(self::KINDS) as $kind) {
            $period = self::lastComplete($kind, $now);
            if ($period['end'] <= $born) continue;   // a period that ended before Love Exchange existed
            $scopes = self::KINDS[$kind]['scope'] === 'station'
                ? DB::table(Tables::STATIONS)->where('active', 1)->whereNotNull('code')->pluck('id')->map(static fn ($v) => (int) $v)->all()
                : [(int) $programme->id];
            foreach ($scopes as $scopeId) {
                $r = self::generate($kind, self::KINDS[$kind]['scope'], $scopeId, $period, 'system');
                if ($mailer !== null && $r->sent_at === null && self::send($r, $mailer, $site)) $sent++;
            }
        }
        return $sent;
    }

    /** Claim, then send to the report's audience. False when another tick claimed it first. */
    public static function send(object $report, Port\Mailer $mailer, ?string $site = null): bool
    {
        $to = self::recipients($report);
        $claimed = DB::table(Tables::REPORTS)->where('id', (int) $report->id)->whereNull('sent_at')
            ->update(['sent_at' => Carbon::now()->toDateTimeString(), 'recipients' => count($to)]) === 1;
        if (!$claimed) return false;
        $p = self::payload($report) ?? [];
        $site = rtrim($site ?? \AfricaGates\Support\SiteUrl::base(), '/');
        $url = $site . '/stations/reports/' . (int) $report->id;
        $c = $p['cohort'] ?? [];
        $a = $p['activity'] ?? [];
        // Counts only: a report mail names nobody, so a forwarded mail leaks nothing. The person
        // signs in to read the rest.
        $plain = ($p['kind_label'] ?? 'Report') . ' — ' . ($p['scope_name'] ?? '') . ', ' . ($p['period']['label'] ?? '') . "\n\n"
            . 'Registered: ' . (int) ($c['registered'] ?? 0) . ' (target ' . (int) ($c['target'] ?? 0) . ")\n"
            . 'Verified within ' . Rules::CLOCK_HOURS . ' hours: ' . (($c['on_time_pct'] ?? null) === null ? 'not measured yet' : $c['on_time_pct'] . '%') . "\n"
            . 'Done in the period: ' . (int) ($a['need.verified'] ?? 0) . ' verified, ' . (int) ($a['need.published'] ?? 0) . ' published, '
            . (int) ($a['need.handed_over'] ?? 0) . ' handed over, ' . (int) ($a['need.closed'] ?? 0) . " closed with a thank-you\n"
            . 'Overdue when it was made: ' . (int) ($p['backlog']['overdue'] ?? 0) . "\n\n"
            . "The whole report, sealed as it was made:\n$url\n";
        $subject = 'Love Exchange: ' . ($p['kind_label'] ?? 'report') . ', ' . ($p['period']['label'] ?? '');
        $n = 0;
        foreach ($to as $email) {
            if ($mailer->send($email, $subject, nl2br(htmlspecialchars($plain, ENT_QUOTES)), $plain)) $n++;
        }
        Events::record('report', (string) $report->id, 'report.sent', null, null, 'system', '', ['recipients' => count($to), 'delivered' => $n]);
        return true;
    }

    // ── the public side ──────────────────────────────────────────────────────────────

    /**
     * Put a QUARTERLY report on the public transparency page — the Programme Director's act,
     * in writing, once. Its PUBLIC section only is shown there (publicPart()).
     *
     * @return array{0:bool,1:string}
     */
    public static function publish(int $id, string $actor): array
    {
        $r = DB::table(Tables::REPORTS)->where('id', $id)->first();
        if (!$r) return [false, 'That report does not exist.'];
        if ($r->kind !== 'quarterly') return [false, 'Only a quarterly report goes on the public page.'];
        // A quarter still running has figures that will move; the public page shows what is settled.
        if ((string) $r->period_end > Carbon::now('UTC')->format('Y-m-d H:i:s')) return [false, 'That quarter has not finished, so its report cannot go public yet.'];
        if (self::payload($r) === null) return [false, 'This report no longer matches its seal, so it cannot be published.'];
        if ($r->published_at !== null) return [true, 'Already on the public page.'];
        // One version per quarter in public: publishing a later version takes the earlier down.
        DB::transaction(static function () use ($r, $actor): void {
            DB::table(Tables::REPORTS)->where('kind', 'quarterly')->where('scope_type', $r->scope_type)->where('scope_id', $r->scope_id)
                ->where('period_start', $r->period_start)->update(['published_at' => null, 'published_by' => null]);
            DB::table(Tables::REPORTS)->where('id', (int) $r->id)->update(['published_at' => Carbon::now()->toDateTimeString(), 'published_by' => $actor]);
        });
        Events::record('report', (string) $r->id, 'report.published', null, 'public', $actor);
        return [true, 'Published on the transparency page.'];
    }

    /** @return list<object> the quarterly reports on the public page, newest first */
    public static function published(): array
    {
        if (!\AfricaGates\Support\SchemaHas::table(Tables::REPORTS)) return [];
        return DB::table(Tables::REPORTS)->whereNotNull('published_at')->orderByDesc('period_start')->get()->all();
    }

    /**
     * The transparency page's running totals since the start: the same publicPart() a sealed
     * report carries, computed now over every station of the programme.
     *
     * @return array<string,mixed>
     */
    public static function publicNow(): array
    {
        $programme = DB::table(Tables::PROGRAMMES)->orderBy('id')->first();
        [$ids] = $programme ? self::scope('programme', (int) $programme->id) : [[]];
        $m = Metrics::compute($ids);
        $end = Carbon::now()->addSecond()->toDateTimeString();
        return self::publicPart($m, self::activity($ids, '1970-01-01 00:00:00', $end), self::checked($ids, '1970-01-01 00:00:00', $end))
            + ['computed_at' => $m['computed_at']];
    }
}
