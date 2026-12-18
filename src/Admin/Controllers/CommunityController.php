<?php
declare(strict_types=1);

namespace AfricaGates\Admin\Controllers;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\Twig;
use Illuminate\Database\Capsule\Manager as DB;
use Illuminate\Support\Carbon;
use AfricaGates\Admin\Services\AuditService;
use AfricaGates\Services\CommunityService;

/**
 * Moderation queue for community threads and comments (on threads and registry profiles).
 * Posts the spam filter is unsure about are held as "quarantined" until an admin decides.
 */
class CommunityController
{
    private const STATUSES = ['quarantined', 'approved', 'rejected'];

    public function __construct(
        private readonly Twig $view,
        private readonly AuditService $audit,
        private readonly CommunityService $community,
    ) {}

    public function index(Request $req, Response $res): Response
    {
        $p = $req->getQueryParams();
        $status = in_array($p['status'] ?? '', self::STATUSES, true) ? (string)$p['status'] : 'quarantined';

        $threads = DB::table('gates_threads as t')
            ->leftJoin('gates_award_programmes as p', 'p.id', '=', 't.programme_id')
            ->where('t.status', $status)
            ->select(['t.id', 't.slug', 't.title', 't.body', 't.author_name', 't.ai_score', 't.created_at', 't.is_pinned', 'p.title as programme_title'])
            ->orderByDesc('t.id')->limit(100)->get()->map(fn($r) => (array)$r)->all();

        $comments = DB::table('gates_comments as c')
            ->leftJoin('gates_threads as t', function ($j) { $j->on('t.id', '=', 'c.target_id')->where('c.target_type', '=', 'thread'); })
            ->leftJoin('gates_profiles as pr', function ($j) { $j->on('pr.id', '=', 'c.target_id')->where('c.target_type', '=', 'profile'); })
            ->where('c.status', $status)
            ->select(['c.id', 'c.target_type', 'c.target_id', 'c.author_name', 'c.body', 'c.ai_score', 'c.ai_reason', 'c.created_at',
                      't.title as thread_title', 't.slug as thread_slug', 'pr.display_name as profile_name', 'pr.slug as profile_slug'])
            ->orderByDesc('c.id')->limit(150)->get()->map(fn($r) => (array)$r)->all();

        $count = fn(string $table, string $s) => (int)DB::table($table)->where('status', $s)->count();
        return $this->view->render($res, 'admin/community/index.twig', [
            'page_title' => 'Community — Admin',
            'admin_page' => 'community',
            'status'     => $status,
            'threads'    => $threads,
            'comments'   => $comments,
            'counts'     => array_combine(self::STATUSES, array_map(
                fn($s) => $count('gates_threads', $s) + $count('gates_comments', $s), self::STATUSES)),
        ]);
    }

    /** POST /admin/community/{kind:thread|comment}/{id}/{action:approve|reject|pin|unpin} */
    public function action(Request $req, Response $res, array $args): Response
    {
        $kind = (string)$args['kind'];
        $id = (int)$args['id'];
        $action = (string)$args['action'];
        $back = (string)(((array)$req->getParsedBody())['back'] ?? 'quarantined');
        $back = in_array($back, self::STATUSES, true) ? $back : 'quarantined';
        $table = $kind === 'thread' ? 'gates_threads' : 'gates_comments';
        $row = DB::table($table)->where('id', $id)->first();
        if (!$row) throw new \Slim\Exception\HttpNotFoundException($req);

        if (in_array($action, ['pin', 'unpin'], true)) {
            if ($kind !== 'thread') throw new \Slim\Exception\HttpNotFoundException($req);
            DB::table('gates_threads')->where('id', $id)->update(['is_pinned' => $action === 'pin' ? 1 : 0]);
        } else {
            $new = $action === 'approve' ? 'approved' : 'rejected';
            $was = (string)$row->status;
            if ($was !== $new) {
                DB::table($table)->where('id', $id)->update(['status' => $new]);
                if ($kind === 'comment' && $row->target_type === 'thread') {
                    // reply_count only counts visible replies
                    $delta = $new === 'approved' ? 1 : ($was === 'approved' ? -1 : 0);
                    if ($delta !== 0) {
                        $upd = ['reply_count' => DB::raw('MAX(reply_count + (' . $delta . '), 0)')];
                        if (DB::connection()->getDriverName() !== 'sqlite') $upd['reply_count'] = DB::raw('GREATEST(reply_count + (' . $delta . '), 0)');
                        if ($delta > 0) $upd['last_activity'] = Carbon::now()->toDateTimeString();
                        DB::table('gates_threads')->where('id', $row->target_id)->update($upd);
                    }
                }
                if ($new === 'approved') {
                    $kind === 'thread'
                        ? $this->community->recordActivity('comment', $row->author_name, 'thread', $id, $row->title)
                        : $this->community->recordActivity('comment', $row->author_name, $row->target_type, (int)$row->target_id, null);
                }
            }
        }
        $this->audit->record((int)($_SESSION['admin_id'] ?? 0), "community.$kind.$action", $kind, $id);
        $_SESSION['flash_ok'] = ucfirst($kind) . ' ' . ['approve' => 'approved', 'reject' => 'rejected', 'pin' => 'pinned', 'unpin' => 'unpinned'][$action] . '.';
        return $res->withHeader('Location', '/admin/community?status=' . $back)->withStatus(302);
    }
}
