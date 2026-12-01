<?php
declare(strict_types=1);

namespace AfricaGates\LoveExchange\Http;

use AfricaGates\LoveExchange\Events;
use AfricaGates\LoveExchange\Needs;
use AfricaGates\LoveExchange\Port\Identity;
use AfricaGates\LoveExchange\Reports;
use AfricaGates\LoveExchange\Stations;
use AfricaGates\LoveExchange\Tables;
use AfricaGates\Support\Csv;
use AfricaGates\Support\DisplayTime;
use Carbon\Carbon;
use Illuminate\Database\Capsule\Manager as DB;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\Twig;

/**
 * /stations/reports — the sealed reports (LoveExchange\Reports). Behind the one /stations gate;
 * each report is readable by Reports::mayRead (its station's staff for a weekly report, the
 * Director, Finance and the Auditor for the programme's), and anybody else gets the 404 every
 * /stations page gives for what it hides.
 *
 * A report page shows the SEALED figures and says whether they still match their seal; it never
 * recomputes. The Programme Director may generate a completed period again (a new version beside
 * the old) and publish a quarterly report to the public transparency page.
 */
final class ReportsController
{
    use StationPages;

    public function __construct(private readonly Twig $view, private readonly Identity $identity) {}

    public function index(Request $req, Response $res): Response
    {
        [$m, $stop] = $this->gate($req, $res);
        if ($stop !== null) return $stop;
        $rows = Reports::visibleTo($m['email']);
        $names = $this->scopeNames();
        $people = $this->identity->people(array_values(array_unique(array_filter(array_map(static fn ($r) => (string) $r->generated_by, $rows),
            static fn ($s) => $s !== 'system'))));
        $directs = Stations::directs($m['email']);
        return $this->page($res, 'love-exchange/stations/reports.twig', [
            'page_title' => 'Reports — Love Exchange',
            'rows' => array_map(static fn (object $r) => (array) $r + [
                'label' => self::label($r),
                'scope_name' => $names[$r->scope_type][(int) $r->scope_id] ?? '?',
                'by' => $r->generated_by === 'system' ? 'Generated on schedule' : ($people[$r->generated_by]['name'] ?? $r->generated_by),
            ], $rows),
            'kinds' => array_map(static fn ($k) => $k['label'], Reports::KINDS),
            'directs' => $directs, 'reads_everything' => Stations::readsEverything($m['email']),
            'stations' => $directs ? DB::table(Tables::STATIONS)->where('active', 1)->whereNotNull('code')->orderBy('sort_order')->get(['id', 'name', 'display_name'])->all() : [],
            'last' => array_map(static fn ($k) => Reports::lastComplete($k), array_combine(array_keys(Reports::KINDS), array_keys(Reports::KINDS))),
            'flash_ok' => $this->take('lx_rep_ok'), 'flash_error' => $this->take('lx_rep_error'),
        ]);
    }

    public function show(Request $req, Response $res, array $args): Response
    {
        [$m, $r, $stop] = $this->readable($req, $res, (int) ($args['id'] ?? 0));
        if ($stop !== null) return $stop;
        $p = Reports::payload($r);
        $versions = DB::table(Tables::REPORTS)->where('kind', $r->kind)->where('scope_type', $r->scope_type)->where('scope_id', $r->scope_id)
            ->where('period_start', $r->period_start)->orderBy('version')->get(['id', 'version', 'generated_at', 'published_at'])->all();
        $by = $r->generated_by === 'system' ? 'the schedule' : ($this->identity->people([(string) $r->generated_by])[(string) $r->generated_by]['name'] ?? $r->generated_by);
        return $this->page($res, 'love-exchange/stations/report.twig', [
            'page_title' => ($p['kind_label'] ?? 'Report') . ' — Love Exchange',
            'r' => $r, 'p' => $p, 'by' => $by, 'versions' => $versions,
            'activity_words' => Reports::ACTIVITY, 'stage_words' => Needs::STAGE_WORDS,
            'categories' => Needs::CATEGORIES, 'urgencies' => Needs::URGENCIES, 'channels' => Needs::CHANNELS,
            'reads_everything' => Stations::readsEverything($m['email']),
        ])->withHeader('Referrer-Policy', 'no-referrer');
    }

    /**
     * The report as CSV: one row per figure (section, measure, value), led by what it is, when it
     * was made, by whom, from what, and its seal — so a file found on a laptop later explains itself
     * and can be checked against the page.
     */
    public function csv(Request $req, Response $res, array $args): Response
    {
        [$m, $r, $stop] = $this->readable($req, $res, (int) ($args['id'] ?? 0));
        if ($stop !== null) return $stop;
        $p = Reports::payload($r);
        if ($p === null) return $this->missing($res);
        $out = fopen('php://temp', 'w+');
        foreach ([['Report', $p['kind_label'] . ' — ' . $p['scope_name']], ['Period', $p['period']['label'] . ' (' . $p['period']['start'] . ' to ' . $p['period']['end'] . ' UTC)'],
                  ['Generated (UTC)', (string) $r->generated_at], ['Version', (int) $r->version], ['SHA-256 of the sealed figures', (string) $r->sha256],
                  ['Source', 'Love Exchange records at generation; definitions below'], []] as $line) {
            Csv::put($out, $line);
        }
        Csv::put($out, ['section', 'measure', 'value']);
        foreach (self::flatten($p) as [$section, $measure, $value]) Csv::put($out, [$section, $measure, $value]);
        rewind($out);
        Events::record('report', (string) $r->id, 'export.report', null, null, $m['subject']);
        $res->getBody()->write((string) stream_get_contents($out));
        return $res->withHeader('Content-Type', 'text/csv; charset=utf-8')
            ->withHeader('Content-Disposition', 'attachment; filename="love-exchange-' . $r->kind . '-' . substr((string) $r->period_start, 0, 10) . '-v' . (int) $r->version . '.csv"')
            ->withHeader('X-Robots-Tag', 'noindex, nofollow');
    }

    /** POST /stations/reports — the Programme Director: generate a completed period, or publish a quarterly report. */
    public function act(Request $req, Response $res): Response
    {
        [$m, $stop] = $this->gate($req, $res);
        if ($stop !== null) return $stop;
        if (!Stations::directs($m['email'])) return $this->missing($res);
        $b = (array) $req->getParsedBody();
        $do = (string) ($b['do'] ?? '');
        if ($do === 'publish') {
            [$ok, $msg] = Reports::publish((int) ($b['id'] ?? 0), $m['subject']);
            return $this->back($res, $ok, $msg);
        }
        if ($do !== 'generate') return $this->back($res, false, 'That isn’t something this page can do.');
        $kind = (string) ($b['kind'] ?? '');
        if (!isset(Reports::KINDS[$kind])) return $this->back($res, false, 'Choose which report.');
        $day = (string) ($b['day'] ?? '');
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $day)) return $this->back($res, false, 'Choose a day inside the period to report on.');
        $period = Reports::periodAt($kind, Carbon::parse($day . ' 12:00:00', DisplayTime::zone()));
        if ($period['end'] > Carbon::now('UTC')->format('Y-m-d H:i:s')) {
            return $this->back($res, false, 'That period has not finished. A report describes a finished period; the dashboard shows the one in progress.');
        }
        $scopeType = Reports::KINDS[$kind]['scope'];
        $scopeId = $scopeType === 'station' ? (int) ($b['station'] ?? 0) : (int) DB::table(Tables::PROGRAMMES)->orderBy('id')->value('id');
        if ($scopeType === 'station' && !DB::table(Tables::STATIONS)->where('id', $scopeId)->exists()) return $this->back($res, false, 'Choose the station.');
        $r = Reports::generate($kind, $scopeType, $scopeId, $period, $m['subject'], true);
        return $this->back($res, true, 'Generated and sealed: ' . $period['label'] . ', version ' . (int) $r->version . '.');
    }

    // ── helpers ──────────────────────────────────────────────────────────────────────

    /** @return array{0:?array, 1:?object, 2:?Response} */
    private function readable(Request $req, Response $res, int $id): array
    {
        [$m, $stop] = $this->gate($req, $res);
        if ($stop !== null) return [null, null, $stop];
        $r = DB::table(Tables::REPORTS)->where('id', $id)->first();
        if (!$r || !Reports::mayRead($m['email'], $r)) return [null, null, $this->missing($res)];
        return [$m, $r, null];
    }

    /** @return array<string,array<int,string>> */
    private function scopeNames(): array
    {
        $out = ['station' => [], 'programme' => []];
        foreach (DB::table(Tables::STATIONS)->get(['id', 'name', 'display_name']) as $s) $out['station'][(int) $s->id] = (string) ($s->display_name ?: $s->name);
        foreach (DB::table(Tables::PROGRAMMES)->get(['id', 'name']) as $p) $out['programme'][(int) $p->id] = (string) $p->name;
        return $out;
    }

    private static function label(object $r): string
    {
        return Reports::periodAt((string) $r->kind, Carbon::parse((string) $r->period_start, 'UTC')->addHour())['label'];
    }

    /** @return list<array{0:string,1:string,2:mixed}> */
    private static function flatten(array $p): array
    {
        $rows = [];
        foreach (['cohort' => 'Registered in the period', 'activity' => 'Done in the period', 'backlog' => 'Waiting when generated'] as $k => $section) {
            foreach ((array) ($p[$k] ?? []) as $measure => $v) {
                if (is_array($v)) { foreach ($v as $sub => $n) $rows[] = [$section, $measure . ': ' . ($sub === '' ? 'not categorised' : $sub), $n]; continue; }
                $rows[] = [$section, $k === 'activity' ? (Reports::ACTIVITY[$measure] ?? $measure) : $measure, $v ?? 'not measured'];
            }
        }
        foreach ((array) ($p['per_station'] ?? []) as $s) {
            foreach (['registered', 'target', 'on_time_pct', 'overdue', 'awaiting_approval', 'published', 'fulfilled', 'givers'] as $f) {
                $rows[] = ['Station: ' . $s['name'], $f, $s[$f] ?? 'not measured'];
            }
        }
        foreach ((array) ($p['not_measured'] ?? []) as $what => $why) $rows[] = ['Not measured yet', $what, $why];
        foreach ((array) ($p['definitions'] ?? []) as $i => $d) $rows[] = ['Definitions', (string) ($i + 1), $d];
        return $rows;
    }

    private function back(Response $res, bool $ok, string $msg): Response
    {
        $_SESSION[$ok ? 'lx_rep_ok' : 'lx_rep_error'] = $msg;
        return $this->to($res, '/stations/reports');
    }
}
