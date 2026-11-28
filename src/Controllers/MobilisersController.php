<?php
declare(strict_types=1);

namespace AfricaGates\Controllers;

use AfricaGates\Services\MobiliserHonours;
use AfricaGates\Support\EditionName;
use AfricaGates\Support\NomineeUrl;
use Illuminate\Database\Capsule\Manager as DB;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\Twig;

/**
 * GET /vote/{program}/mobilisers — the people who brought others to vote, for the award's
 * current edition: the award's top mobilisers and each nominee's (MobiliserHonours). "So far"
 * while voting is open; honoured once it closes. Contained: an inactive programme is a 404.
 */
final class MobilisersController
{
    public function __construct(private readonly Twig $view) {}

    public function award(Request $req, Response $res, array $args): Response
    {
        $p = DB::table('gates_award_programmes')->where('slug', (string) ($args['program'] ?? ''))->where('is_active', 1)->first(['id', 'slug', 'title']);
        $cycle = $p ? DB::table('gates_award_cycles')->where('programme_id', (int) $p->id)->orderByDesc('year')->orderByDesc('id')->first() : null;
        if (!$p || !$cycle) throw new \Slim\Exception\HttpNotFoundException($req);
        $all = MobiliserHonours::forCycle((int) $cycle->id);
        $names = $all['nominees'] === [] ? [] : DB::table('gates_nominees')->whereIn('id', array_keys($all['nominees']))->pluck('name', 'id')->all();
        $nominees = [];
        foreach ($all['nominees'] as $nid => $list) {
            $nominees[] = ['name' => (string) ($names[$nid] ?? ''), 'url' => NomineeUrl::of((string) $p->slug, (int) $nid, (string) ($names[$nid] ?? '')),
                           'top' => array_slice($list, 0, MobiliserHonours::PER_NOMINEE)];
        }
        usort($nominees, static fn ($a, $b) => strcmp($a['name'], $b['name']));
        return $this->view->render($res, 'pages/vote-mobilisers.twig', [
            'page_title'       => 'Top mobilisers — ' . $p->title . ' — Africa GATES',
            'meta_description' => 'The supporters who brought the most people to vote in ' . $p->title . '. Recognition only: nothing here is bought or paid.',
            'gates_page'       => 'awards',
            'programme'        => $p,
            'edition'          => EditionName::full($cycle),
            'award'            => array_slice($all['award'], 0, MobiliserHonours::PER_AWARD),
            'nominees'         => $nominees,
            'closed'           => $all['closed'],
            'min_people'       => MobiliserHonours::MIN_PEOPLE,
            'per_award'        => MobiliserHonours::PER_AWARD,
            'per_nominee'      => MobiliserHonours::PER_NOMINEE,
        ]);
    }
}
