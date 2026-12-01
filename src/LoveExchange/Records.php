<?php
declare(strict_types=1);

namespace AfricaGates\LoveExchange;

use Carbon\Carbon;
use Illuminate\Database\Capsule\Manager as DB;

/**
 * The Independent Auditor's reads (plan §2.2: "read every record, the audit log and exports;
 * write anything — never"). Everything here is a READ; the one write is the record of a read
 * of somebody's personal details ({@see logView()}), which the plan requires (§6).
 *
 * Built to answer the questions an auditor actually brings, which is the lesson of
 * CODEBASE-INDEX §23 (a log 124 places wrote and nothing could ask):
 *
 *   · Everything that happened to THIS request, by whom, in order        → {@see detail()}
 *   · Did the separation of duties hold on it, and if not, where         → {@see duties()}
 *   · Did each approver hold the role for that step WHEN they approved   → {@see duties()}
 *   · What has THIS person done                                         → {@see events()} by actor
 *   · Which requests are in this state, at this station, in this window  → {@see register()}
 *
 * DATA MINIMISATION: the register lists no names, phones or emails — references, stations,
 * states and amounts only. A person's details appear on one record's page, and opening that
 * page is written to the event log. Lists of the log itself are NOT logged: a log that records
 * being read fills with rows about itself and buries what somebody opened it to find (§23).
 */
final class Records
{
    public const PAGE = 50;

    /**
     * @param list<int> $stationIds
     * @param array{station?:int, status?:string, channel?:string, from?:?string, to?:?string, q?:string} $f
     * @return array{rows:list<object>, total:int, shown:int, page:int, pages:int}
     */
    public static function register(array $stationIds, array $f, int $page = 1): array
    {
        $q = self::filtered($stationIds, $f);
        $total = (clone $q)->count();
        $pages = max(1, (int) ceil($total / self::PAGE));
        $page = min(max(1, $page), $pages);
        $rows = $q->orderByDesc('n.created_at')->orderByDesc('n.id')->offset(($page - 1) * self::PAGE)->limit(self::PAGE)
            ->get(self::COLUMNS)->all();
        self::decorate($rows);
        return ['rows' => $rows, 'total' => $total, 'shown' => count($rows), 'page' => $page, 'pages' => $pages];
    }

    /** Every row the filters match, for the export, in pages so a large register is never held at once. @return \Generator<object> */
    public static function each(array $stationIds, array $f): \Generator
    {
        $q = self::filtered($stationIds, $f)->orderBy('n.id');
        $last = 0;
        do {
            $rows = (clone $q)->where('n.id', '>', $last)->limit(500)->get(self::COLUMNS)->all();
            self::decorate($rows);
            foreach ($rows as $r) { $last = (int) $r->id; yield $r; }
        } while (count($rows) === 500);
    }

    /** No personal fields: the register is references, places, states and amounts. */
    private const COLUMNS = ['n.id', 'n.ref', 'n.lex_id', 'n.public_ref', 'n.station_id', 'n.kind', 'n.item', 'n.category', 'n.urgency',
        'n.value_minor', 'n.currency', 'n.high_risk', 'n.channel', 'n.status', 'n.created_at', 'n.first_check_at',
        'n.published_at', 'n.handed_over_at', 'n.closed_at', 's.name as station', 's.code as station_code'];

    /** @param list<object> $rows */
    private static function decorate(array $rows): void
    {
        $steps = [];
        if ($rows !== []) {
            foreach (DB::table(Tables::APPROVALS)->whereIn('need_id', array_map(static fn ($r) => (int) $r->id, $rows))->get(['need_id', 'step']) as $a) {
                $steps[(int) $a->need_id][] = (string) $a->step;
            }
        }
        foreach ($rows as $r) {
            $r->status_words = Needs::STAGE_WORDS[$r->status] ?? $r->status;
            $r->kind_label = Needs::itemLabel($r->item ?? null, $r->kind);
            $r->channel_label = Needs::CHANNELS[$r->channel ?? 'self'] ?? (string) $r->channel;
            $r->steps_needed = count(Rules::stepsFor($r));
            $r->steps_done = count($steps[(int) $r->id] ?? []);
        }
    }

    private static function filtered(array $stationIds, array $f): \Illuminate\Database\Query\Builder
    {
        $q = DB::table(Tables::NEEDS . ' as n')->join(Tables::STATIONS . ' as s', 's.id', '=', 'n.station_id')
            ->whereIn('n.station_id', $stationIds === [] ? [0] : $stationIds);
        if (!empty($f['station'])) $q->where('n.station_id', (int) $f['station']);
        if (!empty($f['status']) && isset(Needs::STAGE_WORDS[$f['status']])) $q->where('n.status', $f['status']);
        if (!empty($f['channel']) && isset(Needs::CHANNELS[$f['channel']])) $q->where('n.channel', $f['channel']);
        if (!empty($f['from'])) $q->where('n.created_at', '>=', $f['from']);
        if (!empty($f['to'])) $q->where('n.created_at', '<', $f['to']);
        // A reference, exactly — any of the three a person might be holding. Not LIKE: an id is
        // matched or it is not, and LIKE's escape differs between the two databases (§23).
        $ref = strtoupper(trim((string) ($f['q'] ?? '')));
        if ($ref !== '') $q->where(static fn ($w) => $w->where('n.lex_id', $ref)->orWhere('n.public_ref', $ref)->orWhere('n.ref', $ref));
        return $q;
    }

    /** A sentence describing the filters, for the screen and the export's "source" line. */
    public static function describe(array $f, array $stationNames): string
    {
        $parts = [];
        if (!empty($f['station'])) $parts[] = 'station ' . ($stationNames[(int) $f['station']] ?? '#' . (int) $f['station']);
        if (!empty($f['status'])) $parts[] = 'status ' . (Needs::STAGE_WORDS[$f['status']] ?? $f['status']);
        if (!empty($f['channel'])) $parts[] = 'channel ' . (Needs::CHANNELS[$f['channel']] ?? $f['channel']);
        if (!empty($f['from'])) $parts[] = 'registered from ' . $f['from'] . ' UTC';
        if (!empty($f['to'])) $parts[] = 'registered before ' . $f['to'] . ' UTC';
        if (trim((string) ($f['q'] ?? '')) !== '') $parts[] = 'reference ' . strtoupper(trim((string) $f['q']));
        return $parts === [] ? 'every request at the stations you can see' : implode(', ', $parts);
    }

    // ── one record ───────────────────────────────────────────────────────────────────

    /** The need behind any of its references, within these stations. */
    public static function find(array $stationIds, string $ref): ?object
    {
        $ref = strtoupper(trim($ref));
        if ($ref === '' || $stationIds === []) return null;
        return DB::table(Tables::NEEDS . ' as n')->join(Tables::STATIONS . ' as s', 's.id', '=', 'n.station_id')
            ->whereIn('n.station_id', $stationIds)
            ->where(static fn ($w) => $w->where('n.lex_id', $ref)->orWhere('n.public_ref', $ref)->orWhere('n.ref', $ref))
            ->first(['n.*', 's.name as station', 's.code as station_code']) ?: null;
    }

    /**
     * Everything about one request: the person, how it came in, its verification, its approvals,
     * its offers and its whole history, plus the duties findings.
     *
     * @return array<string,mixed>
     */
    public static function detail(object $n, Port\Identity $who): array
    {
        $ref = (string) ($n->lex_id ?: $n->ref);
        $events = Events::of('need', $ref);
        $views = array_values(array_filter($events, static fn ($e) => $e->action === 'record.viewed'));
        $history = array_values(array_filter($events, static fn ($e) => $e->action !== 'record.viewed'));
        $approvals = DB::table(Tables::APPROVALS)->where('need_id', (int) $n->id)->orderBy('id')->get()->all();
        $verification = Rules::verification((int) $n->id);
        $subjects = array_merge(
            array_map(static fn ($e) => (string) $e->actor, $events),
            array_map(static fn ($a) => (string) $a->actor, $approvals),
            array_filter([(string) ($n->registered_by ?? ''), (string) ($n->first_check_subject ?? ''), (string) ($n->second_check_subject ?? ''),
                          (string) ($verification->verifier ?? '')]),
        );
        $people = $who->people(array_values(array_filter($subjects, static fn ($s) => $s !== '')));
        $receiver = ($n->receiver_id ?? null) !== null ? DB::table(Tables::RECEIVERS)->where('id', (int) $n->receiver_id)->first() : null;
        return [
            'need' => $n, 'receiver' => $receiver,
            'kind_label' => Needs::itemLabel($n->item ?? null, $n->kind), 'status_words' => Needs::STAGE_WORDS[$n->status] ?? $n->status,
            'channel_label' => Needs::CHANNELS[$n->channel ?? 'self'] ?? (string) $n->channel,
            'category_label' => Needs::CATEGORIES[$n->category ?? ''] ?? null, 'urgency_label' => Needs::URGENCIES[$n->urgency ?? ''] ?? null,
            'verification' => $verification, 'approvals' => $approvals, 'steps' => Rules::stepsFor($n),
            'offers' => DB::table(Tables::OFFERS)->where('need_id', (int) $n->id)->orderBy('id')->get()->all(),
            'history' => $history, 'views' => $views, 'people' => $people,
            'duties' => self::duties($n, $approvals, $events, $people),
        ];
    }

    /**
     * The separation-of-duties findings for one request, read from the RECORD (approvals, the
     * need row, the event log, the role history) — never from what the screen allowed, because
     * the question is whether the rules held, including on paths that did not go through them.
     *
     * Each finding: rule, state (held | broken | not_yet), and the detail an auditor needs.
     *
     * @param list<object> $approvals
     * @param list<object> $events
     * @param array<string,array{name:string,email:?string,kind:string}> $people
     * @return list<array{rule:string, state:string, detail:string}>
     */
    public static function duties(object $n, array $approvals, array $events, array $people): array
    {
        $name = static fn (?string $s): string => $s === null || $s === '' ? 'nobody recorded' : ($people[$s]['name'] ?? $s);
        $out = [];
        $by = [];
        foreach ($approvals as $a) $by[(string) $a->step] = (string) $a->actor;
        $steps = Rules::stepsFor($n);
        $published = ($n->published_at ?? null) !== null;

        // 1. Published only once every step was approved.
        $missing = array_values(array_diff($steps, array_keys($by)));
        if (!$published) {
            $out[] = ['rule' => 'Published only after every required step was approved', 'state' => 'not_yet', 'detail' => 'Not published.'];
        } elseif ($missing === []) {
            $out[] = ['rule' => 'Published only after every required step was approved', 'state' => 'held',
                      'detail' => count($steps) . ' of ' . count($steps) . ' steps approved before publication.'];
        } else {
            $how = str_starts_with((string) ($n->first_check_subject ?? ''), 'gates:admin:') || ($n->first_check_by ?? null) !== null
                ? ' It was published from the Africa GATES admin console, which does not take the approval steps.' : '';
            $out[] = ['rule' => 'Published only after every required step was approved', 'state' => 'broken',
                      'detail' => 'Published without: ' . implode(', ', array_map(static fn ($s) => Rules::STEPS[$s]['label'] ?? $s, $missing)) . '.' . $how];
        }

        // 2–4. Nobody approved what they registered or verified, or two steps of it.
        $registrar = (string) ($n->registered_by ?? '');
        $verifier = (string) ($n->first_check_subject ?? '');
        $clash = [];
        foreach ($by as $step => $actor) {
            if ($registrar !== '' && $actor === $registrar) $clash[] = $name($actor) . ' registered it and approved “' . (Rules::STEPS[$step]['label'] ?? $step) . '”';
            if ($verifier !== '' && $actor === $verifier) $clash[] = $name($actor) . ' verified it and approved “' . (Rules::STEPS[$step]['label'] ?? $step) . '”';
        }
        foreach (array_count_values(array_values($by)) as $actor => $times) {
            if ($times > 1) $clash[] = $name((string) $actor) . ' approved ' . $times . ' steps';
        }
        $out[] = $by === []
            ? ['rule' => 'Approvers were not the registrar, the verifier, or each other', 'state' => 'not_yet', 'detail' => 'No approvals yet.']
            : ['rule' => 'Approvers were not the registrar, the verifier, or each other', 'state' => $clash === [] ? 'held' : 'broken',
               'detail' => $clash === [] ? count($by) . ' approval(s), each by a different person from the registrar and the verifier.' : implode('; ', $clash) . '.'];

        // 5. Each approver held a role for that step, at that station, AT THE TIME.
        $off = [];
        foreach ($approvals as $a) {
            $email = $people[(string) $a->actor]['email'] ?? null;
            if (!self::heldAt($email, Rules::STEPS[(string) $a->step]['roles'] ?? [], (int) $n->station_id, (string) $a->created_at)) {
                $off[] = $name((string) $a->actor) . ' for “' . (Rules::STEPS[(string) $a->step]['label'] ?? $a->step) . '” on ' . (string) $a->created_at . ' UTC';
            }
        }
        $out[] = $approvals === []
            ? ['rule' => 'Every approver held the role for that step when they approved', 'state' => 'not_yet', 'detail' => 'No approvals yet.']
            : ['rule' => 'Every approver held the role for that step when they approved', 'state' => $off === [] ? 'held' : 'broken',
               'detail' => $off === [] ? 'Checked against the role history, including roles taken away since.' : 'No matching role at the time: ' . implode('; ', $off) . '.'];

        // 6. The Programme Director did not hand over what they approved.
        $handedBy = null;
        foreach ($events as $e) if ($e->action === 'need.handed_over') $handedBy = (string) $e->actor;
        if ($handedBy === null) {
            $out[] = ['rule' => 'The Programme Director did not hand over what they approved', 'state' => 'not_yet', 'detail' => 'Not handed over.'];
        } else {
            $dir = $by['director'] ?? null;
            $out[] = ['rule' => 'The Programme Director did not hand over what they approved',
                      'state' => $dir !== null && $dir === $handedBy ? 'broken' : 'held',
                      'detail' => 'Handed over by ' . $name($handedBy) . '.'];
        }

        // 7. A nomination was consented to before it was verified.
        if (($n->channel ?? 'self') === 'nominated') {
            $consented = ($n->consent_at ?? null) !== null;
            $verifiedAt = $n->first_check_at ?? null;
            $out[] = ['rule' => 'A nomination had the person’s consent before verification',
                      'state' => !$consented ? ($verifiedAt === null ? 'not_yet' : 'broken') : ($verifiedAt === null || (string) $n->consent_at <= (string) $verifiedAt ? 'held' : 'broken'),
                      'detail' => $consented ? 'Consent recorded ' . (string) $n->consent_at . ' UTC.' : 'No consent recorded yet.'];
        }
        return $out;
    }

    /** Did this address hold one of these roles over this station at this moment (granted before, not yet revoked)? */
    private static function heldAt(?string $email, array $roles, int $stationId, string $at): bool
    {
        if ($email === null || $email === '' || $roles === []) return false;
        foreach (DB::table(Tables::ROLES)->where('email_hash', Roles::key($email))->whereIn('role', $roles)->get() as $r) {
            if ((string) $r->granted_at > $at) continue;
            if ($r->revoked_at !== null && (string) $r->revoked_at <= $at) continue;
            if (Roles::covers($r, $stationId)) return true;
        }
        return false;
    }

    /**
     * Opening a record shows a person's name and phone: written to the event log (plan §6), on
     * the record's own history, so the person's record says who has seen it.
     */
    public static function logView(object $n, string $actor): void
    {
        Events::record('need', (string) ($n->lex_id ?: $n->ref), 'record.viewed', null, null, $actor);
    }

    // ── the event log ────────────────────────────────────────────────────────────────

    /**
     * The log, filtered. Programme-wide readers only (the controller decides who): an event
     * row names its record by reference, not by station.
     *
     * @param array{entity?:string, action?:string, actor?:string, ref?:string, from?:?string, to?:?string} $f
     * @return array{rows:list<object>, total:int, page:int, pages:int}
     */
    public static function events(array $f, int $page = 1): array
    {
        $q = self::eventQuery($f);
        $total = (clone $q)->count();
        $pages = max(1, (int) ceil($total / self::PAGE));
        $page = min(max(1, $page), $pages);
        return ['rows' => $q->orderByDesc('id')->offset(($page - 1) * self::PAGE)->limit(self::PAGE)->get()->all(),
                'total' => $total, 'page' => $page, 'pages' => $pages];
    }

    /** @return \Generator<object> */
    public static function eachEvent(array $f): \Generator
    {
        $q = self::eventQuery($f)->orderBy('id');
        $last = 0;
        do {
            $rows = (clone $q)->where('id', '>', $last)->limit(500)->get()->all();
            foreach ($rows as $r) { $last = (int) $r->id; yield $r; }
        } while (count($rows) === 500);
    }

    private static function eventQuery(array $f): \Illuminate\Database\Query\Builder
    {
        $q = DB::table(Tables::EVENTS);
        foreach (['entity', 'action', 'actor'] as $k) if (trim((string) ($f[$k] ?? '')) !== '') $q->where($k, trim((string) $f[$k]));
        if (trim((string) ($f['ref'] ?? '')) !== '') $q->where('ref', strtoupper(trim((string) $f['ref'])));
        if (!empty($f['from'])) $q->where('created_at', '>=', $f['from']);
        if (!empty($f['to'])) $q->where('created_at', '<', $f['to']);
        return $q;
    }

    /**
     * The filter lists, built from the log itself: a hardcoded list goes stale the first time
     * a new kind of event is written, and a filter that silently omits an action is how
     * somebody concludes it never happened (§23).
     *
     * @return array{entities:list<string>, actions:list<string>, actors:list<string>}
     */
    public static function facets(): array
    {
        $pluck = static fn (string $col) => DB::table(Tables::EVENTS)->whereNotNull($col)->distinct()->orderBy($col)->pluck($col)
            ->map(static fn ($v) => (string) $v)->all();
        return ['entities' => $pluck('entity'), 'actions' => $pluck('action'), 'actors' => $pluck('actor')];
    }

    /** The UTC bounds of a period typed as a date (Y-m-d) in the display zone. @return array{0:?string,1:?string} */
    public static function window(?string $fromDay, ?string $toDay, string $zone): array
    {
        $parse = static function (?string $d, bool $end) use ($zone): ?string {
            if ($d === null || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) return null;
            try {
                $c = Carbon::createFromFormat('Y-m-d H:i:s', $d . ' 00:00:00', $zone);
            } catch (\Throwable) {
                return null;
            }
            if ($c === null || $c->format('Y-m-d') !== $d) return null;
            if ($end) $c = $c->addDay();   // "to 3 Dec" includes the whole of 3 Dec
            return $c->setTimezone('UTC')->format('Y-m-d H:i:s');
        };
        return [$parse($fromDay, false), $parse($toDay, true)];
    }
}
