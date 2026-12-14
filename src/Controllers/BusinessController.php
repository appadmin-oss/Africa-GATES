<?php
declare(strict_types=1);

namespace AfricaGates\Controllers;

use AfricaGates\Services\Business\Directory;
use AfricaGates\Services\Business\Enquiries;
use AfricaGates\Services\Business\PressKit;
use AfricaGates\Services\Business\Showcase;
use AfricaGates\Services\OtpService;
use AfricaGates\Services\RateLimitService;
use AfricaGates\Support\Assets;
use AfricaGates\Support\ClientIp;
use AfricaGates\Support\NomineeUrl;
use AfricaGates\Support\SiteUrl;
use Illuminate\Database\Capsule\Manager as DB;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\Twig;

/**
 * The public side of a nominee's business (Services\Business):
 *
 *   POST /vote/{program}/{id-name}/enquire   "work with me", to a nominee
 *   POST /registry/{slug}/enquire            the same, to a registry profile
 *   GET  /vote/{program}/{id-name}/badge.svg the embeddable badge (sealed standing only)
 *   GET  /vote/{program}/{id-name}/press     the press kit: facts, photo, badge, a release
 *   GET  /businesses                         the directory, by sector and country
 *
 * Every lookup by id is contained (PressKit::nominee, Enquiries::target): an inactive
 * programme — the sandbox's — has no badge, no press page, no enquiries and no listing.
 */
final class BusinessController
{
    /** The session key an enquiry's outcome waits under for the page it came from. */
    public const STATE = 'enquiry_state';

    public function __construct(private readonly Twig $view, private readonly RateLimitService $limits) {}

    public function enquireNominee(Request $req, Response $res, array $args): Response
    {
        $id = (int) (string) ($args['slug'] ?? '0');
        $n = PressKit::nominee($id);
        if ($n === null) throw new \Slim\Exception\HttpNotFoundException($req);
        return $this->enquire($req, $res, 'nominee', $id, NomineeUrl::of((string) $n->programme_slug, $id, (string) $n->name));
    }

    public function enquireProfile(Request $req, Response $res, array $args): Response
    {
        $row = DB::table('gates_profiles')->where('slug', (string) ($args['slug'] ?? ''))->where('status', 'approved')->first(['id', 'slug']);
        if (!$row) throw new \Slim\Exception\HttpNotFoundException($req);
        // Back to the profile, at its handle, on the tab the form is on.
        $h = \AfricaGates\Services\Social\Handles::forProfile((int) $row->id);
        return $this->enquire($req, $res, 'profile', (int) $row->id, $h !== null ? '/@' . $h . '?tab=business' : '/registry/' . rawurlencode((string) $row->slug));
    }

    private function enquire(Request $req, Response $res, string $type, int $id, string $back): Response
    {
        $in = (array) $req->getParsedBody();
        $r = Enquiries::submit($type, $id, $in, ClientIp::from($req), $this->limits, $this->mailer());
        // The outcome travels in the session, never the URL: a `?sent=1` survives a refresh and
        // a forward, and would thank the next person who opens the link.
        $_SESSION[self::STATE][$type . ':' . $id] = $r['ok']
            ? ['ok' => true]
            : ['ok' => false, 'error' => (string) $r['error'], 'field' => (string) ($r['field'] ?? ''),
               'old' => array_intersect_key(array_map(static fn ($v) => is_string($v) ? mb_substr($v, 0, Enquiries::MAX_MESSAGE) : '', $in),
                                            array_flip(['name', 'email', 'phone', 'message']))];
        return $res->withHeader('Location', $back . '#enquire')->withStatus(303);
    }

    /** Where a refused showcase save keeps what was typed, for the editor to hand back once. */
    public const REPLAY = 'business_replay';

    /** The editor's values: what was just typed after a refusal (read once), else what is saved. */
    public static function businessForm(?array $biz): array
    {
        $replay = $_SESSION[self::REPLAY] ?? null;
        unset($_SESSION[self::REPLAY]);
        return is_array($replay) ? Showcase::formValuesFromInput($replay) : Showcase::formValues($biz);
    }

    /** The outcome of this browser's last enquiry to one page, read once. */
    public static function takeState(string $type, int $id): ?array
    {
        $k = $type . ':' . $id;
        $v = $_SESSION[self::STATE][$k] ?? null;
        if ($v !== null) unset($_SESSION[self::STATE][$k]);
        return is_array($v) ? $v : null;
    }

    public function badge(Request $req, Response $res, array $args): Response
    {
        $n = PressKit::nominee((int) (string) ($args['slug'] ?? '0'));
        if ($n === null) throw new \Slim\Exception\HttpNotFoundException($req);
        $res->getBody()->write(PressKit::badgeSvg($n));
        return $res
            ->withHeader('Content-Type', 'image/svg+xml; charset=utf-8')
            // An hour, a day once the award is announced: the only thing that moves after that
            // is a withdrawal, and a badge on somebody's website should not hammer the host.
            ->withHeader('Cache-Control', 'public, max-age=' . (PressKit::released($n) ? 86400 : 3600))
            // An SVG is a document. Opened directly, it gets FlierController's hard sandbox.
            ->withHeader('Content-Security-Policy', "default-src 'none'; style-src 'unsafe-inline'; sandbox")
            ->withHeader('X-Content-Type-Options', 'nosniff');
    }

    /** GET /vote/{program}/{id-name}/moment/{kind}-{value}-{format}.png — a moment's card (Business\Moments). */
    public function momentCard(Request $req, Response $res, array $args): Response
    {
        $png = \AfricaGates\Services\Business\Moments::png((int) (string) ($args['slug'] ?? '0'), (string) ($args['kind'] ?? ''),
                                                            (int) ($args['value'] ?? 0), (string) ($args['format'] ?? ''));
        if ($png === null || $png === '') throw new \Slim\Exception\HttpNotFoundException($req);
        $res->getBody()->write($png);
        return $res->withHeader('Content-Type', 'image/png')->withHeader('Content-Length', (string) strlen($png))
            // Short: a race moment stops being drawable the moment it stops being true.
            ->withHeader('Cache-Control', 'public, max-age=600')->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader('Content-Disposition', 'inline; filename="' . ($args['kind'] ?? 'moment') . '-' . ($args['format'] ?? '') . '.png"');
    }

    /** GET /winners/businesses — the winners' marketplace (Business\Marketplace). */
    public function marketplace(Request $req, Response $res): Response
    {
        $q = $req->getQueryParams();
        $s = static fn (string $k): string => is_string($q[$k] ?? null) ? (string) $q[$k] : '';
        $d = \AfricaGates\Services\Business\Marketplace::page($s('programme'), (int) $s('year'), $s('sector'), $s('country'), max(1, (int) $s('page')));
        $f = ['programme' => isset($d['programmes'][$s('programme')]) ? $s('programme') : '', 'year' => in_array((int) $s('year'), $d['years'], true) ? (int) $s('year') : 0,
              'sector' => isset($d['sectors'][$s('sector')]) ? $s('sector') : '', 'country' => isset($d['countries'][strtoupper($s('country'))]) ? strtoupper($s('country')) : ''];
        $filtered = array_filter($f) !== [] || $d['page'] > 1;
        return $this->view->render($res, 'pages/winners-businesses.twig', [
            'page_title'       => 'Winners’ marketplace — Africa GATES',
            'meta_description' => 'Work with the winners and finalists of the Africa GATES Awards: their businesses, by award, year, sector and country.',
            'gates_page'       => 'winners',
            'meta_robots'      => !$d['any'] || $filtered ? 'noindex, follow' : 'index, follow',
            'canonical_path'   => '/winners/businesses',
            'd'                => $d,
            'f'                => $f,
        ]);
    }

    public function press(Request $req, Response $res, array $args): Response
    {
        $id = (int) (string) ($args['slug'] ?? '0');
        $n = PressKit::nominee($id);
        if ($n === null) throw new \Slim\Exception\HttpNotFoundException($req);
        $canonical = PressKit::pressPath($n);
        if ('/vote/' . ($args['program'] ?? '') . '/' . ($args['slug'] ?? '') . '/press' !== $canonical) {
            return $res->withHeader('Location', $canonical)->withStatus(301);
        }
        $site = SiteUrl::base($req);
        $biz = Showcase::forNominee($id);
        $facts = PressKit::facts($n, $biz, $site);
        $vote = NomineeUrl::of((string) $n->programme_slug, $id, (string) $n->name);
        $photo = (string) (\AfricaGates\Services\NomineePortrait::gallery($id, (string) ($n->photo_path ?? ''), 1)[0] ?? '');
        return $this->view->render($res, 'pages/vote-press.twig', [
            'page_title'       => $n->name . ' — press kit — Africa GATES',
            'meta_description' => 'Facts, photograph, badge and a ready-to-use press release for ' . $n->name . ', ' . $n->category . ', ' . PressKit::edition($n) . '.',
            'gates_page'       => 'awards',
            'canonical_path'   => $canonical,
            'n'                => $n,
            'standing'         => PressKit::standing($id),
            'facts'            => $facts,
            // The nominee's AI-written version when one is stored and still passes against
            // today's facts, else the template — never a model call from a public page.
            'writer'           => ($w = \AfricaGates\Services\Business\PressWriter::view($n, $biz, $facts)),
            'release'          => $w['release'],
            'badge_url'        => PressKit::badgePath($n),
            'embed'            => PressKit::embedHtml($n, $site),
            'photo'            => $photo,
            'vote_url'         => $vote,
            'breadcrumbs'      => [
                ['label' => 'Vote', 'url' => '/vote'],
                ['label' => (string) $n->programme, 'url' => '/vote/' . rawurlencode((string) $n->programme_slug)],
                ['label' => (string) $n->name, 'url' => $vote],
                ['label' => 'Press kit', 'url' => null],
            ],
        ] + array_filter(['og_image' => Assets::absoluteOg($photo)], static fn ($v) => $v !== null));
    }

    public function directory(Request $req, Response $res): Response
    {
        $q = $req->getQueryParams();
        $sector = is_string($q['sector'] ?? null) ? (string) $q['sector'] : '';
        $country = is_string($q['country'] ?? null) ? (string) $q['country'] : '';
        $page = max(1, (int) ($q['page'] ?? 1));
        $d = Directory::page($sector, $country, $page);
        $sector = isset(Showcase::SECTORS[$sector]) ? $sector : '';
        $country = Showcase::knownCountry(strtoupper($country)) ? strtoupper($country) : '';
        $filtered = $sector !== '' || $country !== '' || $d['page'] > 1;
        return $this->view->render($res, 'pages/businesses.twig', [
            'page_title'       => 'Nominee businesses — Africa GATES',
            'meta_description' => 'The businesses behind Africa GATES nominees, by sector and country. Find them, and work with them.',
            'gates_page'       => 'businesses',
            // Indexed once there is something to index, and only the plain list: a filtered
            // or later page is a view of it, not another page for a search engine to rank.
            'meta_robots'      => !$d['any'] || $filtered ? 'noindex, follow' : 'index, follow',
            'canonical_path'   => '/businesses',
            'd'                => $d,
            'sector'           => $sector,
            'country'          => $country,
        ]);
    }

    private function mailer(): ?OtpService
    {
        try {
            return OtpService::boot();
        } catch (\Throwable) {
            return null;
        }
    }
}
