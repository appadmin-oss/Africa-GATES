<?php
declare(strict_types=1);

namespace AfricaGates\Admin\Controllers;

use AfricaGates\Admin\Services\AuditService;
use AfricaGates\Admin\Support\Permissions;
use AfricaGates\Services\ExchangeLaunch;
use AfricaGates\Services\LoveExchange;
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
 */
final class LoveExchangeController
{
    public const TABS = ['check' => 'To check', 'open' => 'Open and matched', 'handed' => 'Waiting for a thank-you', 'done' => 'Closed and declined'];

    private const TAB_STATUSES = [
        'check'  => [LoveExchange::ST_SUBMITTED, LoveExchange::ST_FIRST],
        'open'   => [LoveExchange::ST_CHECKED, LoveExchange::ST_MATCHED],
        'handed' => [LoveExchange::ST_HANDED],
        'done'   => [LoveExchange::ST_CLOSED, LoveExchange::ST_DECLINED, LoveExchange::ST_WITHDRAWN],
    ];

    public function __construct(private readonly Twig $view, private readonly AuditService $audit) {}

    public function index(Request $req, Response $res): Response
    {
        $tab = (string) ($req->getQueryParams()['tab'] ?? 'check');
        if (!isset(self::TABS[$tab])) $tab = 'check';
        $ready = LoveExchange::ready();
        $c = $ready ? LoveExchange::counts() : [];
        $counts = [];
        foreach (self::TAB_STATUSES as $k => $sts) $counts[$k] = array_sum(array_map(static fn ($s) => $c[$s] ?? 0, $sts));
        return $this->view->render($res, 'admin/love-exchange.twig', [
            'page_title' => 'Love Exchange — Admin', 'admin_page' => 'love-exchange', 'topbar_title' => 'Love Exchange',
            'tab' => $tab, 'tabs' => self::TABS, 'counts' => $counts, 'ready' => $ready,
            'rows' => $ready ? LoveExchange::queue(self::TAB_STATUSES[$tab]) : [],
            'me' => (int) ($_SESSION['admin_id'] ?? 0),
            'waitlist' => ExchangeLaunch::tally(),
            'opening' => ExchangeLaunch::countdown(),
            'opens_input' => ($at = ExchangeLaunch::opensAt()) ? DisplayTime::forInput($at) : '',
            'zone_abbr' => DisplayTime::abbr(),
            'flash_ok' => $this->take('lx_admin_ok'), 'flash_error' => $this->take('lx_admin_error'),
        ]);
    }

    public function act(Request $req, Response $res): Response
    {
        $b = (array) $req->getParsedBody();
        $tab = (string) ($b['tab'] ?? 'check');
        if (!isset(self::TABS[$tab])) $tab = 'check';
        $adminId = (int) ($_SESSION['admin_id'] ?? 0);
        if (!Permissions::canWrite((string) ($_SESSION['admin_role'] ?? ''))) {
            return $this->back($res, $tab, false, 'Your role can look here but not change anything.');
        }
        $do = (string) ($b['do'] ?? '');
        $id = (int) ($b['id'] ?? 0);
        [$ok, $msg] = match ($do) {
            'check'    => LoveExchange::check($id, $adminId, !empty($b['larger'])),
            'decline'  => LoveExchange::decline($id, (string) ($b['reason'] ?? '')),
            'accept'   => LoveExchange::accept($id, $adminId),
            'release'  => LoveExchange::release($id, $adminId),
            'handover' => LoveExchange::handOver($id),
            'opens'    => ExchangeLaunch::setOpensAt((string) ($b['opens_at'] ?? ''), $adminId),
            default    => [false, 'That isn’t something this page can do.'],
        };
        if ($ok) {
            $target = match ($do) { 'accept', 'release' => 'lx_offer', 'opens' => 'setting', default => 'lx_need' };
            $this->audit->record($adminId, 'love_exchange.' . $do, $target, $id,
                array_intersect_key($b, array_flip(['larger', 'reason', 'opens_at'])));
        }
        return $this->back($res, $tab, $ok, $msg);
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
