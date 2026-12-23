<?php
declare(strict_types=1);

namespace AfricaGates\Admin\Controllers;

use AfricaGates\Admin\Services\AwardChampions;
use AfricaGates\Admin\Support\Permissions;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\Twig;

/**
 * /admin/champions — every award edition's champions and top supporters, past editions
 * included, with what each person gave and how to reach them (Admin\Services\AwardChampions).
 *
 * Held with the money (`finance`: superadmin and admin), for the reason Contacts is: it
 * puts each person's giving beside their address.
 */
final class ChampionsController
{
    public function __construct(private readonly Twig $view) {}

    public function index(Request $req, Response $res): Response
    {
        $editions = AwardChampions::editions();
        $want = (int) ($req->getQueryParams()['cycle'] ?? 0);
        $cycle = null;
        foreach ($editions as $e) if ($e['id'] === $want) $cycle = $e;
        // No choice made: the newest edition that has had voting, else the newest.
        if ($cycle === null) {
            foreach ($editions as $e) {
                if (in_array($e['status'], ['voting', 'judging', 'results', 'archived'], true)) { $cycle = $e; break; }
            }
            $cycle ??= $editions[0] ?? null;
        }
        $data = $cycle ? AwardChampions::forCycle($cycle['id']) : null;

        return $this->view->render($res, 'admin/champions.twig', [
            'page_title' => 'Champions',
            'admin_page' => 'champions',
            'editions'   => $editions,
            'cycle'      => $cycle,
            'data'       => $data,
            'shown'      => AwardChampions::SHOWN,
            // Offered only to a role the guard lets open it.
            'edit_url'   => $cycle && $cycle['programme_id'] > 0 && Permissions::canOpen((string) ($_SESSION['admin_role'] ?? ''), '/admin/programmes')
                ? '/admin/programmes/' . $cycle['programme_id'] . '#champions' : '',
        ]);
    }

    public function export(Request $req, Response $res, array $args): Response
    {
        $id = (int) ($args['id'] ?? 0);
        $res->getBody()->write(AwardChampions::csv($id));
        return $res->withHeader('Content-Type', 'text/csv; charset=utf-8')
            ->withHeader('Content-Disposition', 'attachment; filename="supporters-edition-' . $id . '.csv"')
            ->withHeader('Cache-Control', 'no-store');
    }
}
