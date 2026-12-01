<?php
declare(strict_types=1);

namespace AfricaGates\LoveExchange\Http;

use AfricaGates\LoveExchange\Needs;
use AfricaGates\LoveExchange\Operations;
use AfricaGates\LoveExchange\Port\Identity;
use AfricaGates\LoveExchange\Receivers;
use AfricaGates\LoveExchange\Roles;
use AfricaGates\LoveExchange\Rules;
use AfricaGates\LoveExchange\Stations;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\Twig;

/**
 * /stations — the Love Stations' own console (plan §7, Phase 1). Station staff are members of
 * the public holding a Love Exchange role given to their verified address (Roles), not Africa
 * GATES administrators, so this is not under /admin and never reads the admin Permissions.
 *
 * Every request asks, in order: signed in? address verified? any role at all? a privileged role
 * on a sign-in proved only by a password? (then a second step, plan §2.2) — and then, per
 * station and per action, {@see Stations::may()}. A station somebody holds no role over answers
 * 404 here, exactly as a station that does not exist: the console never confirms what it hides.
 *
 * Writes are POST then 303, as everywhere in the module. The rules live in Needs and Stations;
 * this file only routes a form to them and says what happened.
 */
final class StationsController
{
    public const TABS = ['check' => 'To check', 'open' => 'Open and matched', 'handed' => 'Waiting for a thank-you',
                         'done' => 'Closed and declined', 'register' => 'Register a request', 'station' => 'Station details'];

    private const TAB_STATUSES = [
        'check'  => [Needs::ST_SUBMITTED, Needs::ST_FIRST],
        'open'   => [Needs::ST_CHECKED, Needs::ST_MATCHED],
        'handed' => [Needs::ST_HANDED],
        'done'   => [Needs::ST_CLOSED, Needs::ST_DECLINED, Needs::ST_WITHDRAWN],
    ];

    public function __construct(private readonly Twig $view, private readonly Identity $identity) {}

    /** GET /stations — the stations this person holds a role over; straight in when there is one. */
    public function index(Request $req, Response $res): Response
    {
        [$m, $stop] = $this->gate($req, $res);
        if ($stop !== null) return $stop;
        $stations = Stations::of($m['email']);
        if (count($stations) === 1) return $this->to($res, '/stations/' . strtolower((string) $stations[0]->code));
        $counts = [];
        foreach ($stations as $s) {
            $c = Needs::counts([(int) $s->id]);
            $counts[(int) $s->id] = ($c[Needs::ST_SUBMITTED] ?? 0) + ($c[Needs::ST_FIRST] ?? 0);
        }
        return $this->page($res, 'love-exchange/stations/index.twig', [
            'page_title' => 'Love Stations — Love Exchange', 'state' => 'list',
            'stations' => $stations, 'waiting' => $counts,
        ]);
    }

    /** GET /stations/{code} — one station's queue. */
    public function station(Request $req, Response $res, array $args): Response
    {
        [$m, $stop] = $this->gate($req, $res);
        if ($stop !== null) return $stop;
        $st = $this->stationFor($m, (string) ($args['code'] ?? ''));
        if ($st === null) return $this->missing($res);
        $tab = (string) ($req->getQueryParams()['tab'] ?? 'check');
        if (!isset(self::TABS[$tab])) $tab = 'check';
        $sid = (int) $st->id;
        $c = Needs::counts([$sid]);
        $counts = [];
        foreach (self::TAB_STATUSES as $k => $sts) $counts[$k] = array_sum(array_map(static fn ($s) => $c[$s] ?? 0, $sts));
        $can = [];
        foreach (array_keys(Stations::ACTIONS) as $a) $can[$a] = Stations::may($m['email'], $a, $sid);
        $rows = isset(self::TAB_STATUSES[$tab]) ? Needs::queue(self::TAB_STATUSES[$tab], [$sid]) : [];
        foreach ($rows as $n) {
            // The 48-hour clock, the steps this need takes and who took them, and whether THIS
            // person may take the next one — all from Rules, so the buttons are the rules.
            $n->hours_left = Rules::hoursLeft($n);
            $done = Rules::approved((int) $n->id);
            $n->steps = array_map(static fn ($st) => ['label' => Rules::STEPS[$st]['label'], 'done' => isset($done[$st])], Rules::stepsFor($n));
            [$n->may_approve, $n->approve_why] = Rules::mayApprove($n, $m['subject'], $m['email']);
            $n->verification = $n->status === Needs::ST_SUBMITTED ? null : Rules::verification((int) $n->id);
        }
        if ($tab === 'check') {
            // Overdue first: the clock is the order a station works in.
            usort($rows, static fn ($a, $b) => ($a->hours_left ?? PHP_INT_MAX) <=> ($b->hours_left ?? PHP_INT_MAX));
        }
        $reg = $this->take('lx_st_reg');
        return $this->page($res, 'love-exchange/stations/station.twig', [
            'page_title' => $st->name . ' station — Love Exchange',
            'station' => $st, 'tab' => $tab, 'tabs' => self::TABS, 'counts' => $counts,
            'rows' => $rows,
            'can' => $can, 'me' => $m['subject'],
            'my_roles' => array_values(array_unique(array_map(static fn ($r) => Roles::LABELS[$r->role] ?? $r->role,
                array_filter(Roles::held($m['email']), static fn ($r) => Roles::covers($r, $sid))))),
            'tests' => Rules::TESTS, 'results' => Rules::RESULTS, 'clock_hours' => Rules::CLOCK_HOURS,
            'duplicates' => $tab === 'station' && $can['merge'] ? Receivers::duplicates($sid) : [],
            'operations_open' => Operations::open(),
            'kinds' => Needs::kinds(), 'categories' => Needs::CATEGORIES, 'urgencies' => Needs::URGENCIES,
            'reg_errors' => is_array($reg) ? (array) ($reg['errors'] ?? []) : [], 'reg_old' => is_array($reg) ? (array) ($reg['old'] ?? []) : [],
            'made' => $this->take('lx_st_made'),
            'flash_ok' => $this->take('lx_st_ok'), 'flash_error' => $this->take('lx_st_error'),
        ])->withHeader('X-Robots-Tag', 'noindex, nofollow')->withHeader('Referrer-Policy', 'no-referrer');
    }

    /** POST /stations/{code} — one action on this station's queue. */
    public function act(Request $req, Response $res, array $args): Response
    {
        [$m, $stop] = $this->gate($req, $res);
        if ($stop !== null) return $stop;
        $st = $this->stationFor($m, (string) ($args['code'] ?? ''));
        if ($st === null) return $this->missing($res);
        $sid = (int) $st->id;
        $b = (array) $req->getParsedBody();
        $tab = (string) ($b['tab'] ?? 'check');
        if (!isset(self::TABS[$tab])) $tab = 'check';
        $do = (string) ($b['do'] ?? '');
        $back = '/stations/' . strtolower((string) $st->code);
        if (!isset(Stations::ACTIONS[$do]) || !in_array($do, Stations::WRITES, true)) return $this->back($res, $back, $tab, false, 'That isn’t something this page can do.');
        if (!Stations::may($m['email'], $do, $sid)) return $this->back($res, $back, $tab, false, 'Your role at this station does not allow that.');

        if ($do === 'register') {
            $channel = (string) ($b['channel'] ?? '');
            $r = Needs::register(['station_id' => $sid] + $b, $channel, $m['subject']);
            if (!$r['ok']) {
                $_SESSION['lx_st_reg'] = ['errors' => $r['errors'], 'old' => array_intersect_key($b, array_flip(
                    ['channel', 'kind', 'summary', 'detail', 'name', 'phone', 'email', 'consent_words', 'nominated_by']))];
                return $this->back($res, $back, 'register', false, 'Some details need fixing — see below.');
            }
            // The person's private link, shown ONCE to the staff member registering it, to give to
            // them (read out, written down, or sent). Never kept beyond this page.
            $_SESSION['lx_st_made'] = ['lex_id' => (string) $r['lex_id'], 'path' => '/love-exchange/mine/' . $r['token'], 'channel' => $channel];
            return $this->back($res, $back, 'check', true, 'Registered as ' . $r['lex_id'] . '.');
        }

        if ($do === 'settings') {
            [$ok, $msg] = Stations::updateDetails($sid, (string) ($b['opening_hours'] ?? ''), (string) ($b['collection_point'] ?? ''),
                (string) ($b['collection_message'] ?? ''), $m['subject']);
            return $this->back($res, $back, 'station', $ok, $msg);
        }
        if ($do === 'merge') {
            [$ok, $msg] = Receivers::merge((int) ($b['keep'] ?? 0), (int) ($b['drop'] ?? 0), $sid, $m['subject']);
            return $this->back($res, $back, 'station', $ok, $msg);
        }

        // Every other action is on one need, and only a need AT THIS STATION.
        $need = null;
        foreach (Needs::queue(array_merge(...array_values(self::TAB_STATUSES)), [$sid]) as $n) {
            if ((int) $n->id === (int) ($b['id'] ?? 0)) { $need = $n; break; }
        }
        if ($need === null) return $this->back($res, $back, $tab, false, 'That request is not at this station.');
        $id = (int) $need->id;
        $offer = null;
        if (in_array($do, ['accept', 'release'], true)) {
            foreach ($need->offers as $o) if ((int) $o->id === (int) ($b['offer'] ?? 0)) $offer = $o;
            if ($offer === null) return $this->back($res, $back, $tab, false, 'That offer is not for this request.');
        }
        [$ok, $msg] = match ($do) {
            'consent'    => Needs::consent($id, (string) ($b['words'] ?? ''), $m['subject']),
            'categorise' => ($kobo = self::kobo((string) ($b['value_naira'] ?? ''))) === false
                ? [false, 'Enter the estimated cost in whole naira, like 15000, or leave it empty.']
                : Needs::categorise($id, (string) ($b['category'] ?? ''), (string) ($b['urgency'] ?? ''), $kobo, $m['subject'], !empty($b['high_risk'])),
            'verify'     => Rules::verify($id, $m['subject'], (array) ($b['t'] ?? [])),
            'approve'    => Rules::approve($id, $m['subject'], $m['email']),
            'decline'    => Needs::decline($id, (string) ($b['reason'] ?? ''), $m['subject']),
            'accept'     => Needs::accept((int) $offer->id, $m['subject']),
            'release'    => Needs::release((int) $offer->id, $m['subject']),
            // The Programme Director never fulfils a need they approved (plan §2.2).
            'handover'   => self::approvedAsDirector($id, $m) ? [false, 'You approved this as Programme Director, so somebody else hands it over.']
                : Needs::handOver($id, $m['subject']),
        };
        return $this->back($res, $back, $tab, $ok, $msg);
    }

    /** @param array{subject:string} $m */
    private static function approvedAsDirector(int $needId, array $m): bool
    {
        return (Rules::approved($needId)['director'] ?? null) === $m['subject'];
    }

    /**
     * The checks every /stations request passes, in order. Returns the member, or the response
     * that stops the request.
     *
     * @return array{0:array{subject:string, email:string, verified:bool}|null, 1:?Response}
     */
    private function gate(Request $req, Response $res): array
    {
        $path = $req->getUri()->getPath();
        $m = $this->identity->member();
        if ($m === null) return [null, $this->to($res, '/account/login?next=' . rawurlencode($path))];
        if (!$m['verified']) {
            return [null, $this->page($res->withStatus(403), 'love-exchange/stations/index.twig', [
                'page_title' => 'Love Stations — Love Exchange', 'state' => 'unverified', 'stations' => [], 'waiting' => []])];
        }
        if (Roles::held($m['email']) === []) {
            return [null, $this->page($res->withStatus(403), 'love-exchange/stations/index.twig', [
                'page_title' => 'Love Stations — Love Exchange', 'state' => 'no_role', 'stations' => [], 'waiting' => []])];
        }
        if (Stations::privileged($m['email']) && !$this->identity->strong()) {
            return [null, $this->to($res, $this->identity->stepUp($req->getMethod() === 'GET' ? $path : '/stations'))];
        }
        return [$m, null];
    }

    /** @param array{email:string} $m */
    private function stationFor(array $m, string $code): ?object
    {
        $st = Stations::byCode($code);
        return $st !== null && Stations::may($m['email'], 'view', (int) $st->id) ? $st : null;
    }

    private function missing(Response $res): Response
    {
        return $this->page($res->withStatus(404), 'love-exchange/stations/index.twig', [
            'page_title' => 'Love Stations — Love Exchange', 'state' => 'missing', 'stations' => [], 'waiting' => []]);
    }

    /** Whole naira as kobo (as the admin console): '' is no estimate, anything unreadable is refused. */
    private static function kobo(string $typed): int|null|false
    {
        $t = str_replace([',', ' ', '₦'], '', $typed);
        if ($t === '') return null;
        if (!preg_match('/^\d{1,10}$/', $t)) return false;
        return (int) $t * 100;
    }

    /** @param array<string,mixed> $data */
    private function page(Response $res, string $tpl, array $data): Response
    {
        return $this->view->render($res, $tpl, $data + ['gates_page' => 'love-exchange'])
            ->withHeader('X-Robots-Tag', 'noindex, nofollow');
    }

    private function back(Response $res, string $base, string $tab, bool $ok, string $msg): Response
    {
        $_SESSION[$ok ? 'lx_st_ok' : 'lx_st_error'] = $msg;
        return $this->to($res, $base . '?tab=' . $tab);
    }

    private function to(Response $res, string $url): Response
    {
        return $res->withHeader('Location', $url)->withStatus(303);
    }

    private function take(string $key): mixed
    {
        $v = $_SESSION[$key] ?? null;
        unset($_SESSION[$key]);
        return $v;
    }
}
