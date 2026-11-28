<?php
declare(strict_types=1);

namespace AfricaGates\Admin\Controllers;

use AfricaGates\Admin\Services\AuditService;
use AfricaGates\Admin\Support\Permissions;
use AfricaGates\Services\Announcements\Announcements;
use AfricaGates\Services\AwardService;
use AfricaGates\Services\SiteNotice;
use AfricaGates\Support\DisplayTime;
use Illuminate\Database\Capsule\Manager as DB;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\Twig;

/**
 * /admin/announcements — the cards staff write for THE pop-up (Services\Announcements). Under
 * Content ("everything the public reads"), on the `content` gate the posts and the media
 * library already carry, so adding it grants or removes nobody's access. Writes need a role
 * that may write anywhere in the console (Permissions::canWrite).
 *
 * The preview is the public card itself (partials/announce-card.twig) on the public palette,
 * in a frame: what staff see is what a visitor sees. Results are counts per day.
 */
final class AnnouncementsAdminController
{
    private const BASE = '/admin/announcements';

    public function __construct(private readonly Twig $view, private readonly ?AuditService $audit = null) {}

    public function index(Request $req, Response $res): Response
    {
        $rows = Announcements::ready() ? DB::table('gates_announcements')->orderByRaw("CASE status WHEN 'live' THEN 0 WHEN 'draft' THEN 1 ELSE 2 END")
            ->orderByDesc('priority')->orderByDesc('id')->limit(200)->get()->all() : [];
        return $this->view->render($res, 'admin/announcements/index.twig', [
            'page_title' => 'Announcements — Admin', 'admin_page' => 'announcements',
            'ready' => Announcements::ready(), 'rows' => $rows, 'totals' => Announcements::totals(),
            'audiences' => Announcements::AUDIENCES, 'statuses' => Announcements::STATUSES,
            'personal' => ['p:moment' => 'A nominee’s own moment', 'p:result' => 'Somebody you backed was announced',
                           'p:brought' => 'You brought people to vote', 'p:helped' => 'Your vote helped them reach a milestone',
                           'p:season' => 'Seasonal greeting', 'p:welcome' => 'Welcome back'],
        ]);
    }

    public function form(Request $req, Response $res, array $args): Response
    {
        $id = (int) ($args['id'] ?? 0);
        $r = $id ? DB::table('gates_announcements')->where('id', $id)->first() : null;
        if ($id && !$r) throw new \Slim\Exception\HttpNotFoundException($req);
        $old = $_SESSION['annc_old'] ?? null;
        unset($_SESSION['annc_old']);
        $v = is_array($old) ? $old : ($r ? (array) $r + ['starts_at_in' => DisplayTime::forInput($r->starts_at), 'ends_at_in' => DisplayTime::forInput($r->ends_at)] : []);
        return $this->view->render($res, 'admin/announcements/form.twig', [
            'page_title' => ($r ? 'Edit announcement' : 'New announcement') . ' — Admin', 'admin_page' => 'announcements',
            'row' => $r, 'v' => $v, 'results' => $r ? Announcements::results(Announcements::key((int) $r->id)) : null,
            'audiences' => Announcements::AUDIENCES, 'frequencies' => Announcements::FREQUENCIES, 'statuses' => Announcements::STATUSES,
            'arts' => SiteNotice::artChoices(), 'zone' => DisplayTime::abbr(), 'can_write' => $this->canWrite(),
            'programmes' => array_map(static fn ($p) => ['id' => (int) $p['id'], 'title' => (string) $p['title']], (new AwardService())->getActiveProgrammesWithStatus()),
        ]);
    }

    /** The card exactly as a visitor sees it, for the frame on the edit page. */
    public function preview(Request $req, Response $res, array $args): Response
    {
        $r = DB::table('gates_announcements')->where('id', (int) ($args['id'] ?? 0))->first();
        if (!$r) throw new \Slim\Exception\HttpNotFoundException($req);
        return $this->view->render($res, 'admin/announcements/preview.twig', ['_pop' => \AfricaGates\Services\Announcements\CardLook::dress(Announcements::card($r))])
            ->withHeader('X-Robots-Tag', 'noindex');
    }

    public function save(Request $req, Response $res, array $args): Response
    {
        $id = isset($args['id']) ? (int) $args['id'] : null;
        if (!$this->canWrite()) return $this->refuse($res, $id);
        $in = (array) $req->getParsedBody();
        $r = Announcements::save($in, $id, (int) ($_SESSION['admin_id'] ?? 0));
        if (!$r['ok']) {
            $_SESSION['flash_error'] = (string) $r['error'];
            $_SESSION['annc_old'] = array_map(static fn ($x) => is_string($x) ? mb_substr($x, 0, 400) : '', $in);
            return $res->withHeader('Location', $id ? self::BASE . '/' . $id : self::BASE . '/new')->withStatus(303);
        }
        $this->audit?->record((int) ($_SESSION['admin_id'] ?? 0), $id ? 'announcement.update' : 'announcement.create', 'announcement', (int) $r['id'],
            ['title' => (string) ($in['title'] ?? '')]);
        $_SESSION['flash_ok'] = $id ? 'Saved.' : 'Saved as a draft. Preview it, then make it live.';
        return $res->withHeader('Location', self::BASE . '/' . (int) $r['id'])->withStatus(303);
    }

    public function status(Request $req, Response $res, array $args): Response
    {
        $id = (int) ($args['id'] ?? 0);
        if (!$this->canWrite()) return $this->refuse($res, $id);
        $s = (string) (((array) $req->getParsedBody())['status'] ?? '');
        if (Announcements::setStatus($id, $s)) {
            $this->audit?->record((int) ($_SESSION['admin_id'] ?? 0), 'announcement.status', 'announcement', $id, ['status' => $s]);
            $_SESSION['flash_ok'] = match ($s) { 'live' => 'Live. It is chosen for the people it is for, one card a visit.', 'paused' => 'Paused. Nobody sees it until you resume it.', default => 'Back to draft.' };
        }
        return $res->withHeader('Location', self::BASE . '/' . $id)->withStatus(303);
    }

    private function canWrite(): bool
    {
        return Permissions::canWrite((string) ($_SESSION['admin_role'] ?? ''));
    }

    private function refuse(Response $res, ?int $id): Response
    {
        $_SESSION['flash_error'] = 'Your role can read announcements but not change them.';
        return $res->withHeader('Location', $id ? self::BASE . '/' . $id : self::BASE)->withStatus(303);
    }
}
