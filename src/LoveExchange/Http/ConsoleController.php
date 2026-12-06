<?php
declare(strict_types=1);

namespace AfricaGates\LoveExchange\Http;

use AfricaGates\LoveExchange\Launch;
use AfricaGates\LoveExchange\Needs;
use AfricaGates\LoveExchange\Gazetteer;
use AfricaGates\LoveExchange\Network;
use AfricaGates\LoveExchange\Operations;
use AfricaGates\LoveExchange\Places;
use AfricaGates\LoveExchange\Port\Audit;
use AfricaGates\LoveExchange\Port\Identity;
use AfricaGates\LoveExchange\Roles;
use AfricaGates\Support\DisplayTime;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\Twig;

/**
 * /admin/love-exchange — the Love Stations' queue. Coordinators check each request in person,
 * publish it, accept one neighbour's offer, and record the hand-over at the station. They never
 * close a need: only the person who asked does, from their private link.
 *
 * ACCESS IS THE GUARD'S: the path maps to the `volunteers` section (superadmin and admin), for
 * the reason that section exists — this page holds people's names and phone numbers. Writes
 * need canWrite, and every write is audited once against the record it changed.
 *
 * The host is reached through two ports only — its audit log and who is signed in — so the
 * console moves with the module (plan §1B). The page's GATE stays the host's guard: access to
 * /admin is the host's decision until the /stations console with Love Exchange's own Roles
 * exists (plan §7).
 */
final class ConsoleController
{
    public const TABS = ['check' => 'To check', 'open' => 'Open and matched', 'handed' => 'Waiting for a thank-you', 'done' => 'Closed and declined',
                         'applications' => 'Station applications', 'network' => 'Locations and branches'];

    private const TAB_STATUSES = [
        'check'  => [Needs::ST_SUBMITTED, Needs::ST_FIRST],
        'open'   => [Needs::ST_CHECKED, Needs::ST_MATCHED],
        'handed' => [Needs::ST_HANDED],
        'done'   => [Needs::ST_CLOSED, Needs::ST_DECLINED, Needs::ST_WITHDRAWN],
    ];

    public function __construct(private readonly Twig $view, private readonly Audit $audit, private readonly Identity $identity) {}

    public function index(Request $req, Response $res): Response
    {
        $tab = (string) ($req->getQueryParams()['tab'] ?? 'check');
        if (!isset(self::TABS[$tab])) $tab = 'check';
        $ready = Needs::ready();
        $c = $ready ? Needs::counts() : [];
        $counts = [];
        foreach (self::TAB_STATUSES as $k => $sts) $counts[$k] = array_sum(array_map(static fn ($s) => $c[$s] ?? 0, $sts));
        $staff = $this->identity->staff();
        return $this->view->render($res, 'admin/love-exchange.twig', [
            'page_title' => 'Love Exchange — Admin', 'admin_page' => 'love-exchange', 'topbar_title' => 'Love Exchange',
            'tab' => $tab, 'tabs' => self::TABS, 'counts' => $counts, 'ready' => $ready,
            'rows' => $ready && isset(self::TAB_STATUSES[$tab]) ? Needs::queue(self::TAB_STATUSES[$tab]) : [],
            'applications' => $tab === 'applications' ? \AfricaGates\LoveExchange\StationApplications::recent() : [],
            'venues' => \AfricaGates\LoveExchange\StationApplications::VENUES,
            // Locations (regions) and their branches (stations), added here rather than by deploy.
            'network' => in_array($tab, ['network', 'applications'], true) ? Network::tree() : [],
            'states' => array_keys(Places::STATES), 'countries' => Places::COUNTRIES,
            // Where places are (Gazetteer): centres staff set, and branches still measured from a capital.
            'place_centres' => $tab === 'network' ? Gazetteer::staffCentres() : [],
            'place_gaps' => $tab === 'network' ? Gazetteer::gaps() : [],
            'me' => (int) ($staff['id'] ?? 0),
            // Phase 0's switch, and who may move it (the owner, in writing — Operations::set).
            'operations_open' => Operations::open(), 'is_owner' => !empty($staff['owner']),
            'closed_words' => Operations::CLOSED_WORDS,
            'categories' => Needs::CATEGORIES, 'class_purpose' => Needs::CLASS_PURPOSE, 'urgencies' => Needs::URGENCIES,
            // Who works the stations (/stations): roles given to an address, scoped to a place.
            'roles' => $ready ? Roles::live() : [], 'role_labels' => Roles::LABELS, 'places' => $ready ? Roles::places() : [],
            'waitlist' => Launch::tally(),
            'opening' => Launch::countdown(),
            'opens_input' => ($at = Launch::opensAt()) ? DisplayTime::forInput($at) : '',
            'zone_abbr' => DisplayTime::abbr(),
            'flash_ok' => $this->take('lx_admin_ok'), 'flash_error' => $this->take('lx_admin_error'),
        ]);
    }

    public function act(Request $req, Response $res): Response
    {
        $b = (array) $req->getParsedBody();
        $tab = (string) ($b['tab'] ?? 'check');
        if (!isset(self::TABS[$tab])) $tab = 'check';
        $staff = $this->identity->staff();
        if ($staff === null || !$staff['can_write']) {
            return $this->back($res, $tab, false, 'Your role can look here but not change anything.');
        }
        $adminId = (int) $staff['id'];
        $actor = (string) $staff['subject'];
        $do = (string) ($b['do'] ?? '');
        $id = (int) ($b['id'] ?? 0);
        $naira = trim((string) ($b['value_naira'] ?? ''));
        [$ok, $msg] = match ($do) {
            'check'      => Needs::check($id, $adminId, !empty($b['larger'])),
            'decline'    => Needs::decline($id, (string) ($b['reason'] ?? ''), $actor),
            'accept'     => Needs::accept($id, $adminId),
            'release'    => Needs::release($id, $adminId),
            'handover'   => Needs::handOver($id, $actor),
            'categorise' => ($kobo = self::kobo($naira)) === false
                ? [false, 'Enter the estimated cost in whole naira, like 15000, or leave it empty.']
                : Needs::categorise($id, (string) ($b['category'] ?? ''), (string) ($b['urgency'] ?? ''), $kobo, $actor),
            'operations' => Operations::set(($b['open'] ?? '') === '1', $staff, (string) ($b['reason'] ?? '')),
            'grant'      => Roles::grant((string) ($b['email'] ?? ''), (string) ($b['role'] ?? ''),
                                ...self::place((string) ($b['place'] ?? '')), by: $actor),
            'revoke'     => Roles::revoke($id, $actor, (string) ($b['reason'] ?? '')),
            'opens'      => Launch::setOpensAt((string) ($b['opens_at'] ?? ''), $adminId),
            'location_add' => Network::addLocation($b, $actor),
            'branch_add'   => Network::addBranch($b, $actor),
            'branch_save'  => Network::updateBranch($id, $b, $actor),
            'branch_on'    => Network::setActive($id, true, $actor),
            'branch_off'   => Network::setActive($id, false, $actor, (string) ($b['reason'] ?? '')),
            'app_approve'  => Network::fromApplication($id, (int) ($b['region_id'] ?? 0), (string) ($b['code'] ?? ''), $actor),
            'app_decline'  => Network::declineApplication($id, (string) ($b['reason'] ?? ''), $actor),
            'place_save'   => Gazetteer::save($b, $actor),
            default      => [false, 'That isn’t something this page can do.'],
        };
        if ($ok) {
            $target = match ($do) { 'accept', 'release' => 'lx_offer', 'opens', 'operations' => 'setting', 'grant', 'revoke' => 'lx_role',
                'location_add' => 'lx_region', 'place_save' => 'lx_place_centre', 'branch_add', 'branch_save', 'branch_on', 'branch_off' => 'lx_station',
                'app_approve', 'app_decline' => 'lx_station_application', default => 'lx_need' };
            $this->audit->record($adminId, 'love_exchange.' . $do, $target, $id,
                array_intersect_key($b, array_flip(['larger', 'reason', 'opens_at', 'open', 'category', 'urgency', 'value_naira', 'role', 'place', 'name', 'code', 'region_id', 'state', 'lga', 'lat', 'lng'])));
        }
        return $this->back($res, $tab, $ok, $msg);
    }

    /** "station:3" → ['station', 3]; anything else names no place, and Roles::grant refuses it. @return array{scopeType:string, scopeId:int} */
    private static function place(string $v): array
    {
        [$t, $i] = array_pad(explode(':', $v, 2), 2, '0');
        return ['scopeType' => $t, 'scopeId' => (int) $i];
    }

    /**
     * Whole naira typed by a coordinator, as kobo — an integer, never a float (Needs::categorise).
     * Commas and a leading ₦ are what people type, so they are allowed; anything else is refused
     * rather than guessed at. '' is "no estimate".
     */
    private static function kobo(string $typed): int|null|false
    {
        $t = str_replace([',', ' ', '₦'], '', $typed);
        if ($t === '') return null;
        if (!preg_match('/^\d{1,10}$/', $t)) return false;
        return (int) $t * 100;
    }

    private function back(Response $res, string $tab, bool $ok, string $msg): Response
    {
        $_SESSION[$ok ? 'lx_admin_ok' : 'lx_admin_error'] = $msg;
        return $res->withHeader('Location', '/admin/love-exchange?tab=' . $tab)->withStatus(303);
    }

    private function take(string $key): ?string
    {
        $v = $_SESSION[$key] ?? null;
        unset($_SESSION[$key]);
        return is_string($v) ? $v : null;
    }
}
