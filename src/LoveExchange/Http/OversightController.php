<?php
declare(strict_types=1);

namespace AfricaGates\LoveExchange\Http;

use AfricaGates\LoveExchange\Events;
use AfricaGates\LoveExchange\Metrics;
use AfricaGates\LoveExchange\Needs;
use AfricaGates\LoveExchange\Port\Identity;
use AfricaGates\LoveExchange\Records;
use AfricaGates\LoveExchange\Rules;
use AfricaGates\LoveExchange\Stations;
use AfricaGates\Support\Csv;
use AfricaGates\Support\DisplayTime;
use Carbon\Carbon;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\Twig;

/**
 * Oversight (plan §3.10, §2.2): the dashboard every station role can read for its own stations,
 * and the Independent Auditor's read-only view — the record register, one record with its
 * whole history and its duties findings, the event log, and their exports.
 *
 * Every page passes the one /stations gate (StationPages). Then:
 *   · the dashboard is scoped to Stations::of() — a Station Manager sees their station, a
 *     programme role sees every station;
 *   · records and the event log need a PROGRAMME-scope reader (Stations::readsEverything):
 *     anybody else gets the 404 a station they hold no role at gets.
 * Nothing here writes, except: opening one record (it shows a person's details — logged, plan
 * §6), downloading an export (logged), and the Director's targets form.
 */
final class OversightController
{
    use StationPages;

    /** Periods the dashboard offers, read in the display zone. */
    public const PERIODS = ['all' => 'Since the start', 'month' => 'This month', '30d' => 'Last 30 days', '7d' => 'Last 7 days'];

    public function __construct(private readonly Twig $view, private readonly Identity $identity) {}

    // ── the dashboard ────────────────────────────────────────────────────────────────

    public function dashboard(Request $req, Response $res): Response
    {
        [$m, $stop] = $this->gate($req, $res);
        if ($stop !== null) return $stop;
        $q = $req->getQueryParams();
        $mine = Stations::of($m['email']);
        $one = null;
        $code = strtolower(trim((string) ($q['station'] ?? '')));
        foreach ($mine as $s) if (strtolower((string) $s->code) === $code) $one = $s;
        $ids = $one !== null ? [(int) $one->id] : array_map(static fn ($s) => (int) $s->id, $mine);
        $period = isset(self::PERIODS[(string) ($q['period'] ?? '')]) ? (string) $q['period'] : 'all';
        [$from, $to] = self::period($period);
        $data = Metrics::compute($ids, $from, $to);
        return $this->page($res, 'love-exchange/stations/dashboard.twig', [
            'page_title' => 'Dashboard — Love Exchange',
            'm' => $data, 'period' => $period, 'periods' => self::PERIODS,
            'stations' => $mine, 'one' => $one,
            'not_yet' => Metrics::NOT_YET, 'clock_hours' => Rules::CLOCK_HOURS,
            'status_words' => Needs::STAGE_WORDS, 'categories' => Needs::CATEGORIES, 'urgencies' => Needs::URGENCIES, 'channels' => Needs::CHANNELS,
            'directs' => Stations::directs($m['email']), 'reads_everything' => Stations::readsEverything($m['email']),
            'target_labels' => array_map(static fn ($t) => $t['label'], Metrics::TARGETS),
            'flash_ok' => $this->take('lx_ov_ok'), 'flash_error' => $this->take('lx_ov_error'),
        ]);
    }

    /** POST /stations/dashboard — the Programme Director sets the per-station targets. */
    public function targets(Request $req, Response $res): Response
    {
        [$m, $stop] = $this->gate($req, $res);
        if ($stop !== null) return $stop;
        if (!Stations::directs($m['email'])) return $this->missing($res);
        [$ok, $msg] = Metrics::setTargets((array) $req->getParsedBody(), $m['subject']);
        $_SESSION[$ok ? 'lx_ov_ok' : 'lx_ov_error'] = $msg;
        return $this->to($res, '/stations/dashboard');
    }

    // ── the record register ──────────────────────────────────────────────────────────

    public function records(Request $req, Response $res): Response
    {
        [$m, $stop] = $this->reader($req, $res);
        if ($stop !== null) return $stop;
        [$ids, $names, $f, $days] = $this->recordFilters($req, $m);
        $page = max(1, (int) ($req->getQueryParams()['page'] ?? 1));
        $r = Records::register($ids, $f, $page);
        return $this->page($res, 'love-exchange/stations/records.twig', [
            'page_title' => 'Records — Love Exchange',
            'r' => $r, 'f' => $f, 'days' => $days, 'station_names' => $names,
            'status_words' => Needs::STAGE_WORDS, 'channels' => Needs::CHANNELS,
            'described' => Records::describe($f, $names), 'zone' => DisplayTime::abbr(),
            'query' => http_build_query(array_filter($req->getQueryParams(), static fn ($v, $k) => $k !== 'page' && is_scalar($v) && $v !== '', ARRAY_FILTER_USE_BOTH)),
        ]);
    }

    /** The register as CSV: the screen's own filters through the same query (Records::each). */
    public function recordsCsv(Request $req, Response $res): Response
    {
        [$m, $stop] = $this->reader($req, $res);
        if ($stop !== null) return $stop;
        [$ids, $names, $f] = $this->recordFilters($req, $m);
        $source = Records::describe($f, $names);
        $rows = [];
        $n = 0;
        foreach (Records::each($ids, $f) as $r) {
            $n++;
            $rows[] = [$r->lex_id, $r->public_ref, $r->ref, $r->station, $r->kind, $r->category, $r->urgency,
                $r->value_minor === null ? '' : intdiv((int) $r->value_minor, 100), $r->currency, (int) $r->high_risk, $r->channel,
                $r->status, $r->steps_done . '/' . $r->steps_needed, $r->created_at, $r->first_check_at, $r->published_at,
                $r->handed_over_at, $r->closed_at];
        }
        Events::record('programme', 'love-exchange', 'export.records', null, null, $m['subject'], '', ['rows' => $n, 'source' => mb_substr($source, 0, 200)]);
        return $this->csv($res, 'love-exchange-records', $m, $source . ' (Love Exchange record register; no personal details)',
            ['lex_id', 'public_ref', 'ref', 'station', 'kind', 'category', 'urgency', 'estimate_naira', 'currency', 'high_risk', 'channel',
             'status', 'approval_steps_done', 'registered_utc', 'verified_utc', 'published_utc', 'handed_over_utc', 'closed_utc'], $rows);
    }

    /** One record, whole: the person, the verification, the approvals, the history, the duties findings. */
    public function record(Request $req, Response $res, array $args): Response
    {
        [$m, $stop] = $this->reader($req, $res);
        if ($stop !== null) return $stop;
        $ids = array_map(static fn ($s) => (int) $s->id, Stations::of($m['email']));
        $n = Records::find($ids, (string) ($args['ref'] ?? ''));
        if ($n === null) return $this->missing($res);
        // Opening this page shows the person's name and phone: logged BEFORE it is drawn, so a
        // failure to log is a failure to show, never a quiet read (plan §6).
        Records::logView($n, $m['subject']);
        $d = Records::detail($n, $this->identity);
        return $this->page($res, 'love-exchange/stations/record.twig', $d + [
            'page_title' => ($n->lex_id ?: $n->ref) . ' — Love Exchange records',
            'step_labels' => array_map(static fn ($s) => $s['label'], Rules::STEPS),
            'tests' => Rules::TESTS, 'results' => Rules::RESULTS, 'zone' => DisplayTime::abbr(), 'words' => Events::WORDS,
        ])->withHeader('Referrer-Policy', 'no-referrer');
    }

    // ── the event log ────────────────────────────────────────────────────────────────

    public function events(Request $req, Response $res): Response
    {
        [$m, $stop] = $this->reader($req, $res);
        if ($stop !== null) return $stop;
        [$f, $days] = $this->eventFilters($req);
        $page = max(1, (int) ($req->getQueryParams()['page'] ?? 1));
        $r = Records::events($f, $page);
        $facets = Records::facets();
        $people = $this->identity->people(array_values(array_unique(array_merge(
            $facets['actors'], array_map(static fn ($e) => (string) $e->actor, $r['rows'])))));
        return $this->page($res, 'love-exchange/stations/events.twig', [
            'page_title' => 'Event log — Love Exchange',
            'r' => $r, 'f' => $f, 'days' => $days, 'facets' => $facets, 'people' => $people, 'zone' => DisplayTime::abbr(),
            'words' => Events::WORDS,
            'query' => http_build_query(array_filter($req->getQueryParams(), static fn ($v, $k) => $k !== 'page' && is_scalar($v) && $v !== '', ARRAY_FILTER_USE_BOTH)),
        ]);
    }

    public function eventsCsv(Request $req, Response $res): Response
    {
        [$m, $stop] = $this->reader($req, $res);
        if ($stop !== null) return $stop;
        [$f] = $this->eventFilters($req);
        $all = iterator_to_array(Records::eachEvent($f), false);
        $people = $this->identity->people(array_values(array_unique(array_map(static fn ($e) => (string) $e->actor, $all))));
        $rows = array_map(static fn ($e) => [$e->id, $e->created_at, $e->entity, $e->ref, $e->action, Events::WORDS[$e->action] ?? '', $e->from_state, $e->to_state,
            $e->actor, $people[(string) $e->actor]['name'] ?? (string) $e->actor, $e->reason, $e->data_json], $all);
        $source = self::describeEvents($f);
        Events::record('programme', 'love-exchange', 'export.events', null, null, $m['subject'], '', ['rows' => count($rows), 'source' => mb_substr($source, 0, 200)]);
        return $this->csv($res, 'love-exchange-events', $m, $source . ' (Love Exchange event log)',
            ['id', 'when_utc', 'entity', 'ref', 'action', 'action_words', 'from', 'to', 'actor', 'actor_name', 'reason', 'data'], $rows);
    }

    // ── helpers ──────────────────────────────────────────────────────────────────────

    /**
     * The gate, then a programme-wide reader. Anybody else gets the 404 every /stations page
     * gives for what it hides: the register's existence is not confirmed to a station role.
     *
     * @return array{0:?array{subject:string, email:string, verified:bool}, 1:?Response}
     */
    private function reader(Request $req, Response $res): array
    {
        [$m, $stop] = $this->gate($req, $res);
        if ($stop !== null) return [null, $stop];
        if (!Stations::readsEverything($m['email'])) return [null, $this->missing($res)];
        return [$m, null];
    }

    /** @return array{0:list<int>, 1:array<int,string>, 2:array<string,mixed>, 3:array{from:string,to:string}} */
    private function recordFilters(Request $req, array $m): array
    {
        $q = $req->getQueryParams();
        $mine = Stations::of($m['email']);
        $names = [];
        foreach ($mine as $s) $names[(int) $s->id] = (string) ($s->display_name ?: $s->name);
        $days = ['from' => self::day($q['from'] ?? null), 'to' => self::day($q['to'] ?? null)];
        [$from, $to] = Records::window($days['from'] ?: null, $days['to'] ?: null, DisplayTime::zone());
        $station = (int) ($q['station'] ?? 0);
        $f = ['station' => isset($names[$station]) ? $station : 0, 'status' => (string) ($q['status'] ?? ''),
              'channel' => (string) ($q['channel'] ?? ''), 'from' => $from, 'to' => $to, 'q' => mb_substr(trim((string) ($q['q'] ?? '')), 0, 40)];
        return [array_keys($names), $names, $f, $days];
    }

    /** @return array{0:array<string,mixed>, 1:array{from:string,to:string}} */
    private function eventFilters(Request $req): array
    {
        $q = $req->getQueryParams();
        $days = ['from' => self::day($q['from'] ?? null), 'to' => self::day($q['to'] ?? null)];
        [$from, $to] = Records::window($days['from'] ?: null, $days['to'] ?: null, DisplayTime::zone());
        $s = static fn (string $k, int $max) => mb_substr(trim((string) ($q[$k] ?? '')), 0, $max);
        return [['entity' => $s('entity', 20), 'action' => $s('action', 40), 'actor' => $s('actor', 64), 'ref' => $s('ref', 40),
                 'from' => $from, 'to' => $to], $days];
    }

    private static function describeEvents(array $f): string
    {
        $p = [];
        foreach (['entity' => 'about', 'action' => 'action', 'actor' => 'by', 'ref' => 'reference'] as $k => $w) if (($f[$k] ?? '') !== '') $p[] = "$w {$f[$k]}";
        if (!empty($f['from'])) $p[] = 'from ' . $f['from'] . ' UTC';
        if (!empty($f['to'])) $p[] = 'before ' . $f['to'] . ' UTC';
        return $p === [] ? 'every event' : implode(', ', $p);
    }

    private static function day(mixed $v): string
    {
        $v = is_scalar($v) ? trim((string) $v) : '';
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? $v : '';
    }

    /** @return array{0:?string,1:?string} the UTC bounds of a dashboard period */
    private static function period(string $p): array
    {
        $zone = DisplayTime::zone();
        $now = Carbon::now($zone);
        $from = match ($p) {
            '7d'    => $now->copy()->subDays(7),
            '30d'   => $now->copy()->subDays(30),
            'month' => $now->copy()->startOfMonth(),
            default => null,
        };
        return [$from?->setTimezone('UTC')->format('Y-m-d H:i:s'), null];
    }

    /**
     * An export that says what it is (plan §3.10): who made it, when, from which query — in its
     * first lines, so a file found on a laptop a year later still explains itself. Every cell
     * through Support\Csv, which neutralises one a spreadsheet would run as a formula: reasons
     * and names are typed by people.
     *
     * @param array{subject:string} $m
     * @param list<string> $head
     * @param list<list<mixed>> $rows
     */
    private function csv(Response $res, string $name, array $m, string $source, array $head, array $rows): Response
    {
        $who = $this->identity->people([$m['subject']])[$m['subject']]['name'] ?? $m['subject'];
        $now = Carbon::now('UTC');
        $out = fopen('php://temp', 'w+');
        Csv::put($out, ['Generated (UTC)', $now->format('Y-m-d H:i:s')]);
        Csv::put($out, ['Generated by', $who]);
        Csv::put($out, ['Source', $source]);
        Csv::put($out, ['Rows', count($rows)]);
        Csv::put($out, []);
        Csv::put($out, $head);
        foreach ($rows as $r) Csv::put($out, $r);
        rewind($out);
        $res->getBody()->write((string) stream_get_contents($out));
        return $res->withHeader('Content-Type', 'text/csv; charset=utf-8')
            ->withHeader('Content-Disposition', 'attachment; filename="' . $name . '-' . $now->format('Ymd-His') . '.csv"')
            ->withHeader('X-Robots-Tag', 'noindex, nofollow');
    }
}
