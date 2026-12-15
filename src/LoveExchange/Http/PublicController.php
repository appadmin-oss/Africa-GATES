<?php
declare(strict_types=1);

namespace AfricaGates\LoveExchange\Http;

use AfricaGates\LoveExchange\Launch;
use AfricaGates\LoveExchange\Metrics;
use AfricaGates\LoveExchange\Needs;
use AfricaGates\LoveExchange\Reports;
use AfricaGates\LoveExchange\Rules;
use AfricaGates\LoveExchange\Operations;
use AfricaGates\LoveExchange\Places;
use AfricaGates\LoveExchange\StationApplications;
use AfricaGates\LoveExchange\Port\Identity;
use AfricaGates\LoveExchange\Port\Mailer;
use AfricaGates\LoveExchange\Port\Throttle;
use AfricaGates\Support\ClientIp;
use AfricaGates\Support\SiteUrl;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\Twig;

/**
 * The Love Exchange flows behind /love-exchange: see what is needed and offer to give, ask
 * for help privately, follow and close your own request, and ask to hear when exchanges open.
 * Every rule is {@see Needs}'s; this file is forms, throttles and messages.
 *
 * Every form posts and then REDIRECTS (303), so a refresh never sends a request or an offer
 * twice. The one-time private link travels through the session to the page that shows it,
 * never in a query string a browser history or a referrer would keep.
 *
 * It reaches the host only through its three ports — mail, throttle, who is signed in — so
 * the same controller runs on another domain or deployment with other adapters (plan §1B;
 * LexBoundaryTest holds it).
 */
final class PublicController
{
    public function __construct(
        private readonly Twig $view,
        private readonly Throttle $throttle,
        private readonly Mailer $mailer,
        private readonly Identity $identity,
    ) {}

    // ── the door ─────────────────────────────────────────────────────────────────────

    /** /love-exchange. The one read is the Exchange door's opening phrase (Launch, a setting). */
    public function landing(Request $req, Response $res): Response
    {
        return $this->render($res, 'love-exchange/landing.twig', [
            'page_title' => 'Love Exchange — Africa GATES',
            'meta_description' => 'Give what you have. Receive what you need. Every need is checked by a Love Station near the person — in Alimosho, Lagos and growing.',
            'exchange_opening' => Launch::countdown(),
            'live_locations' => \AfricaGates\LoveExchange\Network::liveLocations(),
        ]);
    }

    // ── I give ───────────────────────────────────────────────────────────────────────

    public function needs(Request $req, Response $res): Response
    {
        $q = $req->getQueryParams();
        $station = is_scalar($q['station'] ?? null) ? (string) $q['station'] : '';
        $kind = is_scalar($q['kind'] ?? null) ? (string) $q['kind'] : '';
        return $this->render($res, 'love-exchange/needs.twig', [
            'page_title' => 'What is needed — Love Exchange',
            'meta_description' => 'Needs checked in person by a Love Station near the person. Offer what you have.',
            'needs' => Needs::openNeeds($station, $kind),
            // Closed is said, never shown as an empty list: "no needs are waiting" would be
            // false while requests are being received and checked (Phase 0).
            'closed_words' => Operations::open() ? null : Operations::CLOSED_WORDS,
            'stations' => Needs::stations(),
            'kinds' => Needs::KINDS,
            'station' => $station,
            'kind' => isset(Needs::KINDS[$kind]) ? $kind : '',
        ]);
    }

    /**
     * The open needs as JSON, for partners who bring helpers to them (Afrovanguard's weekly
     * newsletter). Exactly what /love-exchange/needs shows, and no more: Needs::openNeeds() is
     * the only source, so its status rule (checked, open for help) and its column whitelist hold
     * here too; names, phones, details, values and offerers never leave the module. While
     * operations are closed the list is empty and says so. No query parameters: one cached shape.
     */
    public function needsJson(Request $req, Response $res): Response
    {
        $open = Operations::open();
        $needs = [];
        foreach ($open ? Needs::openNeeds() : [] as $n) {
            $needs[] = [
                'ref' => (string) $n->ref,
                'status' => Needs::ST_CHECKED,
                'kind' => (string) $n->kind,
                'item' => (string) ($n->item_label ?? ''),
                'summary' => (string) $n->summary,
                'station' => (string) $n->station,
                'area' => (string) ($n->area ?? ''),
                'offers' => (int) ($n->offers ?? 0),
                'published_at' => (string) ($n->published_at ?? ''),
            ];
        }
        $res->getBody()->write((string) json_encode(['open' => $open, 'needs' => $needs], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        return $res->withHeader('Content-Type', 'application/json; charset=utf-8')->withHeader('Cache-Control', 'public, max-age=900')
            ->withHeader('X-Robots-Tag', 'noindex');
    }

    /** @param array<string,string> $args */
    public function need(Request $req, Response $res, array $args): Response
    {
        if (!Operations::open()) return $this->closed($res);
        $need = Needs::publicNeed((string) ($args['ref'] ?? ''));
        if (!$need) return $this->gone($res);
        return $this->needPage($res, $need, [], [], $this->take('lx_offered'));
    }

    /** @param array<string,string> $args */
    public function offer(Request $req, Response $res, array $args): Response
    {
        if (!Operations::open()) return $this->closed($res);
        $ref = (string) ($args['ref'] ?? '');
        $need = Needs::publicNeed($ref);
        if (!$need) return $this->gone($res);
        $b = (array) $req->getParsedBody();
        $ip = hash('sha256', ClientIp::from($req));
        // As ask(): only an offer that would be stored counts against the limit.
        $invalid = Needs::validateOffer($b);
        if ($invalid !== []) return $this->needPage($res->withStatus(422), $need, $invalid, $b, null);
        if (!$this->throttle->allow($ip, 'lx_offer', 10, 3600)) {
            return $this->needPage($res->withStatus(429), $need, ['need' => 'Too many offers from this connection in the last hour. Try again later.'], $b, null);
        }
        $r = Needs::offer($ref, $b, $ip);
        if (!$r['ok']) return $this->needPage($res->withStatus(422), $need, $r['errors'], $b, null);

        $_SESSION['lx_offered'] = $r['ref'];
        $this->mailer->alertStaff('Love Exchange: a neighbour offered to give',
            "Offer {$r['ref']} for need {$ref} at the {$need->station} Love Station.\n"
            . "Accept it in the console: " . SiteUrl::base($req) . '/admin/love-exchange?tab=open');
        return $res->withHeader('Location', '/love-exchange/needs/' . rawurlencode($ref))->withStatus(303);
    }

    // ── I need help ──────────────────────────────────────────────────────────────────

    public function askForm(Request $req, Response $res): Response
    {
        // The landing of a sent request is the form's own address (`?sent=1`, as /newsletter):
        // one page, reachable from the door, rather than a confirmation URL nothing links to.
        if (($req->getQueryParams()['sent'] ?? '') === '1') return $this->asked($res);
        return $this->askPage($res, [], []);
    }

    /** GET /love-exchange/open-a-station — the requirements, then the application. */
    public function applyForm(Request $req, Response $res): Response
    {
        $sent = $this->take('lx_applied');
        return $this->applyPage($res, [], [], is_string($sent) ? $sent : null);
    }

    /** POST /love-exchange/open-a-station. Counted per connection only once it would be stored, as ask(). */
    public function apply(Request $req, Response $res): Response
    {
        $b = (array) $req->getParsedBody();
        $e = StationApplications::validate($b);
        if ($e !== []) return $this->applyPage($res->withStatus(422), $e, $b, null);
        $ip = hash('sha256', ClientIp::from($req));
        if (!$this->throttle->allow($ip, 'lx_station_apply', 3, 3600)) {
            return $this->applyPage($res->withStatus(429), ['form' => 'Too many applications from this connection in the last hour. Try again later.'], $b, null);
        }
        $r = StationApplications::submit($b, $ip);
        if (!$r['ok']) return $this->applyPage($res->withStatus(422), $r['errors'], $b, null);
        $this->mailer->alertStaff('Love Exchange: an application to open a Love Station',
            "Application {$r['ref']} for " . trim((string) ($b['community'] ?? '')) . ', ' . trim((string) ($b['lga'] ?? '')) . ', ' . trim((string) ($b['state'] ?? '')) . ".\n"
            . 'Read it: ' . SiteUrl::base($req) . '/admin/love-exchange?tab=applications');
        $_SESSION['lx_applied'] = $r['ref'];
        return $res->withHeader('Location', '/love-exchange/open-a-station')->withStatus(303);
    }

    /** @param array<string,string> $errors @param array<string,mixed> $old */
    private function applyPage(Response $res, array $errors, array $old, ?string $sent): Response
    {
        return $this->render($res, 'love-exchange/open-a-station.twig', [
            'page_title' => 'Open a Love Station — Love Exchange',
            'meta_description' => 'Apply to open a Love Station where you live: what it takes, and the form.',
            'requirements' => StationApplications::REQUIREMENTS, 'venues' => StationApplications::VENUES,
            'countries' => Places::COUNTRIES, 'states' => array_keys(Places::STATES), 'lgas' => Places::lgas((string) ($old['state'] ?? '')),
            'errors' => $errors, 'old' => $old, 'sent' => $sent,
        ]);
    }

    /**
     * GET /love-exchange/ask/match — which station serves a place (LoveExchange\Places::match), for
     * the ask form as its place fields change. The same matcher answers when the form arrives, so
     * the page and the server cannot name different stations. Public: it says which station serves
     * a Local Government, which the stations list already says.
     */
    public function askMatch(Request $req, Response $res): Response
    {
        $q = $req->getQueryParams();
        $country = is_scalar($q['country'] ?? null) ? (string) $q['country'] : '';
        $state = is_scalar($q['state'] ?? null) ? (string) $q['state'] : '';
        $lga = is_scalar($q['lga'] ?? null) ? mb_substr((string) $q['lga'], 0, 80) : '';
        $m = Places::match($country, $state, $lga);
        $res->getBody()->write((string) json_encode([
            'state' => $m['state'], 'why' => $m['why'], 'km' => $m['km'],
            'chosen' => $m['chosen'] ? (int) $m['chosen']->id : null,
            'local' => $m['state'] === 'local' ? array_map(static fn (object $s) => (int) $s->id, $m['stations']) : [],
            // The next-nearest stations by name, so the page can offer a real choice (Places::match).
            'nearby' => array_map(static fn (array $n) => ['id' => (int) $n['station']->id, 'name' => Places::name($n['station']),
                'lga' => (string) $n['station']->lga, 'km' => $n['km']], $m['nearby']),
            'rough' => $m['precision'] === \AfricaGates\LoveExchange\Gazetteer::P_STATE,
            'lgas' => Places::lgas($state),
        ], JSON_UNESCAPED_UNICODE));
        return $res->withHeader('Content-Type', 'application/json; charset=utf-8')->withHeader('Cache-Control', 'public, max-age=300');
    }

    /**
     * The station a request goes to. A station the person chose stands — they know their street.
     * Left to us, it comes from their place: their own Local Government's only station, or the
     * nearest when theirs has none; where several serve their Local Government, they are asked to
     * choose (we cannot know which street is theirs).
     *
     * @param array<string,mixed> $b @return array{0:array<string,mixed>, 1:array<string,string>}
     */
    private function resolveStation(array $b): array
    {
        $e = [];
        $b['country'] = (string) ($b['country'] ?? 'NG') ?: 'NG';
        $state = trim((string) ($b['state'] ?? ''));
        $lga = trim((string) ($b['lga'] ?? ''));
        if (!isset(Places::COUNTRIES[$b['country']])) $e['country'] = 'Love Exchange runs in Nigeria for now. Choose Nigeria.';
        if (!isset(Places::STATES[$state])) $e['state'] = 'Choose your state.';
        if (mb_strlen($lga) < 2) $e['lga'] = 'Enter your Local Government, like Alimosho.';
        if ((int) ($b['station_id'] ?? 0) > 0 || $e !== []) return [$b, $e];
        $m = Places::match($b['country'], $state, $lga);
        if ($m['chosen'] !== null) {
            $b['station_id'] = (int) $m['chosen']->id;
        } elseif ($m['state'] === 'local') {
            $e['station_id'] = sprintf('%d Love Stations serve %s. Choose the one nearest you.', count($m['stations']), $lga);
        }
        return [$b, $e];
    }

    public function ask(Request $req, Response $res): Response
    {
        $b = (array) $req->getParsedBody();
        $ip = hash('sha256', ClientIp::from($req));
        [$b, $placeErrors] = $this->resolveStation($b);
        // Validate FIRST, and count only a request that would be sent: a person correcting a
        // missing field five times must not be locked out of asking for help. A refused form
        // writes nothing, so it costs nothing to let it through uncounted.
        // A place error replaces the generic "choose a station": it says WHY no station was chosen.
        $r = array_merge(Needs::validateAsk($b), $placeErrors);
        if ($r !== []) return $this->askPage($res->withStatus(422), $r, $b);
        if (!$this->throttle->allow($ip, 'lx_ask', 5, 3600)) {
            return $this->askPage($res->withStatus(429), ['form' => 'Too many requests from this connection in the last hour. Try again later, or go to your Love Station.'], $b);
        }
        $r = Needs::ask($b, $ip);
        if (!$r['ok']) return $this->askPage($res->withStatus(422), $r['errors'], $b);

        $site = SiteUrl::base($req);
        $link = $site . '/love-exchange/mine/' . $r['token'];
        $mailed = false;
        $email = strtolower(trim((string) ($b['email'] ?? '')));
        if ($email !== '') {
            $plain = "You asked for help through Love Exchange (reference {$r['ref']}).\n\n"
                . "Your Love Station will call you to meet and check your need in person. Follow it, and say thank you "
                . "when help arrives, at your private link:\n{$link}\n\nKeep this link to yourself: it is how only you can close your request.";
            // send() never throws and answers false when nothing went: the page then shows the
            // link instead of claiming it was emailed.
            $mailed = $this->mailer->send($email, 'Your Love Exchange request ' . $r['ref'],
                nl2br(htmlspecialchars($plain, ENT_QUOTES)), $plain);
        }
        $this->mailer->alertStaff('Love Exchange: a new request to check',
            "Request {$r['ref']} is waiting for its Love Station to meet the person and check it.\n"
            . "Open the queue: {$site}/admin/love-exchange");
        $_SESSION['lx_asked'] = ['ref' => $r['ref'], 'link' => $link, 'path' => '/love-exchange/mine/' . $r['token'], 'mailed' => $mailed];
        return $res->withHeader('Location', '/love-exchange/ask?sent=1')->withStatus(303);
    }

    private function asked(Response $res): Response
    {
        // Shown ONCE: the link is the only key to this request, so it is not kept in the session.
        $a = $this->take('lx_asked');
        if (!is_array($a)) return $this->askPage($res, [], []);
        return $this->render($res, 'love-exchange/asked.twig', [
            'page_title' => 'Request sent — Love Exchange',
            'ref' => (string) $a['ref'], 'link' => (string) $a['link'], 'path' => (string) $a['path'], 'mailed' => (bool) $a['mailed'],
        ])->withHeader('X-Robots-Tag', 'noindex, nofollow')->withHeader('Referrer-Policy', 'no-referrer');
    }

    // ── the private link ─────────────────────────────────────────────────────────────

    /** @param array<string,string> $args */
    public function mine(Request $req, Response $res, array $args): Response
    {
        $n = Needs::mine((string) ($args['token'] ?? ''));
        if (!$n) return $this->gone($res);
        $station = '';
        $visit = null;
        foreach (Needs::stations() as $s) {
            if ((int) $s->id !== (int) $n->station_id) continue;
            $station = (string) $s->name;
            // What the Station Manager wrote for the people it serves (never the staff-only
            // collection point): when it is open, and how collecting works.
            $hours = trim((string) ($s->opening_hours ?? ''));
            $msg = trim((string) ($s->collection_message ?? ''));
            if ($hours !== '' || $msg !== '') $visit = ['hours' => $hours, 'message' => $msg];
        }
        return $this->render($res, 'love-exchange/mine.twig', [
            'page_title' => 'Your request — Love Exchange',
            'need' => $n, 'station' => $station, 'visit' => $visit, 'token' => (string) $args['token'],
            'status_words' => Needs::STATUS_WORDS[$n->status] ?? $n->status,
            // How far along the four beats it is: 0 asked … 5 closed; -1 for declined or withdrawn.
            'step' => ($i = array_search($n->status, ['submitted', 'first_checked', 'checked', 'matched', 'handed_over', 'closed'], true)) === false ? -1 : (int) $i,
            'kind_label' => Needs::itemLabel($n->item ?? null, $n->kind),
            'can_thank' => in_array($n->status, [Needs::ST_MATCHED, Needs::ST_HANDED], true),
            'can_withdraw' => in_array($n->status, [Needs::ST_SUBMITTED, Needs::ST_FIRST, Needs::ST_CHECKED], true),
            'flash' => $this->take('lx_mine_said'),
        ])->withHeader('X-Robots-Tag', 'noindex, nofollow')->withHeader('Referrer-Policy', 'no-referrer');
    }

    /** @param array<string,string> $args */
    public function thank(Request $req, Response $res, array $args): Response
    {
        $token = (string) ($args['token'] ?? '');
        [$ok, $msg] = Needs::thank($token, (string) (((array) $req->getParsedBody())['note'] ?? ''));
        $_SESSION['lx_mine_said'] = ['ok' => $ok, 'msg' => $msg];
        return $res->withHeader('Location', '/love-exchange/mine/' . rawurlencode($token))->withStatus(303);
    }

    /** @param array<string,string> $args */
    public function withdraw(Request $req, Response $res, array $args): Response
    {
        $token = (string) ($args['token'] ?? '');
        [$ok, $msg] = Needs::withdraw($token);
        $_SESSION['lx_mine_said'] = ['ok' => $ok, 'msg' => $msg];
        return $res->withHeader('Location', '/love-exchange/mine/' . rawurlencode($token))->withStatus(303);
    }

    // ── I exchange: a countdown and a waiting list ───────────────────────────────────

    public function exchange(Request $req, Response $res): Response
    {
        return $this->exchangePage($res, $this->take('lx_wait_said'), null, '');
    }

    public function exchangeJoin(Request $req, Response $res): Response
    {
        $ip = hash('sha256', ClientIp::from($req));
        // A signed-in member with a verified address: that address, already proven, in one press.
        // Whatever the form posted is ignored — the account is the evidence, not the field.
        if (($member = $this->member()) !== null && $member['verified']) {
            $r = Launch::wantVerified($member['email'], $ip);
            $_SESSION['lx_wait_said'] = $r['message'];
            return $res->withHeader('Location', '/love-exchange/exchange?sent=1')->withStatus(303);
        }
        $email = strtolower(trim((string) (((array) $req->getParsedBody())['email'] ?? $member['email'] ?? '')));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return $this->exchangePage($res->withStatus(422), null, 'Enter your email address, like name@example.com.', $email);
        }
        if (!$this->throttle->allow($ip, 'lx_waitlist', 10, 3600)) {
            return $this->exchangePage($res->withStatus(429), null, 'Too many from this connection in the last hour. Try again later.', $email);
        }
        $mailer = $this->mailer;
        $send = static fn (string $to, string $subject, string $html, string $plain) => $mailer->send($to, $subject, $html, $plain);
        $r = Launch::want($email, $ip, SiteUrl::base($req), $send);
        $_SESSION['lx_wait_said'] = $r['message'];
        return $res->withHeader('Location', '/love-exchange/exchange?sent=1')->withStatus(303);
    }

    /**
     * The links in both mails. GET shows a button and POST acts, because mail scanners fetch
     * every link in a message — a GET that confirmed would put addresses on the list nobody chose.
     */
    public function exchangeAnswer(Request $req, Response $res, array $args): Response
    {
        $token = (string) ($args['token'] ?? '');
        $action = (string) ($args['action'] ?? '');
        $row = Launch::find($token);
        $done = false;
        if ($row && $req->getMethod() === 'POST') {
            $row = $action === 'stop' ? Launch::stop($token) : Launch::confirm($token);
            $done = true;
        }
        return $this->render($res->withStatus($row ? 200 : 404), 'love-exchange/exchange-answer.twig', [
            'page_title' => 'Exchange waiting list — Love Exchange', 'meta_robots' => 'noindex, nofollow',
            'answer' => $row ? ['token' => $token, 'action' => $action, 'confirmed' => $row->confirmed_at !== null,
                                'stopped' => $row->cancelled_at !== null] : null,
            'done' => $done, 'opening' => Launch::countdown(),
        ])->withHeader('X-Robots-Tag', 'noindex, nofollow');
    }

    /** The opening as a calendar entry; 404 while no date is set. */
    public function exchangeIcs(Request $req, Response $res): Response
    {
        $ics = Launch::ics(SiteUrl::base($req));
        if ($ics === null) return $this->gone($res);
        $res->getBody()->write($ics);
        return $res->withHeader('Content-Type', 'text/calendar; charset=utf-8')
            ->withHeader('Content-Disposition', 'attachment; filename="love-exchange-opens.ics"');
    }

    // ── the transparency page ────────────────────────────────────────────────────────

    /**
     * /love-exchange/transparency — how Love Exchange is doing, for anybody: counts since the
     * start, worked out now, and the quarterly reports the Programme Director PUBLISHED, each as
     * it was sealed. Everything shown is Reports::publicPart(), decided once and naming nobody.
     * Money appears as "not measured yet" until donations exist (Phase 3): a 0 there would be
     * read as "nobody gave", which is a claim the platform cannot make.
     */
    public function transparency(Request $req, Response $res): Response
    {
        $published = [];
        foreach (Reports::published() as $r) {
            $p = Reports::payload($r);
            if ($p !== null) $published[] = ['id' => (int) $r->id, 'label' => (string) $p['period']['label'], 'published_at' => (string) $r->published_at];
        }
        return $this->render($res, 'love-exchange/transparency.twig', [
            'page_title' => 'How Love Exchange is doing — transparency',
            'meta_description' => 'Love Exchange in numbers: requests received, checked and met, by category and by Love Station. Counts only — nothing here names anybody.',
            'now' => Reports::publicNow(), 'published' => $published, 'report' => null,
            'categories' => Needs::CATEGORIES, 'not_measured' => Metrics::NOT_YET, 'clock_hours' => Rules::CLOCK_HOURS,
        ]);
    }

    /** /love-exchange/transparency/{id} — one PUBLISHED quarterly report's public section, as sealed. */
    public function transparencyReport(Request $req, Response $res, array $args): Response
    {
        $r = null;
        foreach (Reports::published() as $row) if ((int) $row->id === (int) ($args['id'] ?? 0)) $r = $row;
        $p = $r !== null ? Reports::payload($r) : null;
        if ($p === null) return $this->gone($res);
        return $this->render($res, 'love-exchange/transparency.twig', [
            'page_title' => $p['period']['label'] . ' — Love Exchange transparency',
            'meta_description' => 'Love Exchange, ' . $p['period']['label'] . ': requests received, checked and met. Counts only.',
            'now' => null, 'published' => [], 'report' => ['label' => $p['period']['label'], 'public' => $p['public'],
                'published_at' => (string) $r->published_at, 'sha256' => (string) $r->sha256],
            'categories' => Needs::CATEGORIES, 'not_measured' => Metrics::NOT_YET, 'clock_hours' => Rules::CLOCK_HOURS,
        ]);
    }

    // ── pages ────────────────────────────────────────────────────────────────────────

    /** @param array<string,string> $errors @param array<string,mixed> $old */
    private function needPage(Response $res, object $need, array $errors, array $old, mixed $offered): Response
    {
        return $this->render($res, 'love-exchange/need.twig', [
            'page_title' => $need->summary . ' — Love Exchange',
            'meta_description' => 'A need checked in person by the ' . $need->station . ' Love Station.',
            'need' => $need, 'kind_label' => Needs::itemLabel($need->item ?? null, $need->kind), 'category_label' => Needs::KINDS[$need->kind] ?? '', 'paid' => Needs::isPaid($need),
            'errors' => $errors, 'old' => $old, 'offered' => is_string($offered) ? $offered : null,
        ]);
    }

    /** @param array<string,string> $errors @param array<string,mixed> $old */
    private function askPage(Response $res, array $errors, array $old): Response
    {
        return $this->render($res, 'love-exchange/ask.twig', [
            'page_title' => 'Ask for help — Love Exchange',
            'meta_description' => 'Ask privately. A coordinator who lives near you meets you and checks it in person.',
            // kinds(), not KINDS: money is not offered while full operations are off, and a
            // choice the form shows but validateAsk refuses is a trap for somebody asking for help.
            'stations' => Places::stations(), 'items' => Needs::items(), 'categories' => Needs::KINDS,
            'countries' => Places::COUNTRIES, 'states' => array_keys(Places::STATES),
            'lgas' => Places::lgas((string) ($old['state'] ?? '')),
            'match' => ($old['state'] ?? '') !== '' ? Places::match((string) ($old['country'] ?? 'NG'), (string) $old['state'], (string) ($old['lga'] ?? '')) : null,
            'errors' => $errors, 'old' => $old,
        ]);
    }

    private function exchangePage(Response $res, mixed $said, ?string $error, string $old): Response
    {
        $c = Launch::countdown();
        $member = $this->member();
        if ($member !== null) {
            $row = Launch::forEmail($member['email']);
            $member['on_list'] = $row !== null && $row->confirmed_at !== null && $row->cancelled_at === null;
            $member['stop'] = $member['on_list'] ? '/love-exchange/exchange/' . $row->token . '/stop' : null;
        }
        return $this->render($res, 'love-exchange/exchange.twig', [
            'member' => $member,
            'page_title' => 'Exchange — Love Exchange',
            'meta_description' => $c['state'] === 'soon' ? 'Exchanges open ' . $c['phrase'] . ' on Love Exchange. Join the waiting list.'
                : 'Trade what you have for what you need, through your Love Station.',
            'said' => is_string($said) ? $said : null, 'email_error' => $error, 'old' => $old,
            'opening' => $c, 'now_iso' => gmdate('Y-m-d\\TH:i:s\\Z'),
        ]);
    }

    /** @return array{subject:string, email:string, verified:bool}|null the signed-in member, or null for a guest */
    private function member(): ?array
    {
        return $this->identity->member();
    }

    /**
     * A public need's address while full operations are off. Said, with a 200, rather than a
     * 404: the address may already be in somebody's message, and "we could not find that"
     * would read as the need having been taken down.
     */
    private function closed(Response $res): Response
    {
        return $this->render($res, 'love-exchange/gone.twig', [
            'page_title' => 'Not public yet — Love Exchange', 'closed_words' => Operations::CLOSED_WORDS,
        ])->withHeader('X-Robots-Tag', 'noindex, nofollow');
    }

    private function gone(Response $res): Response
    {
        return $this->render($res->withStatus(404), 'love-exchange/gone.twig', [
            'page_title' => 'Not found — Love Exchange',
        ])->withHeader('X-Robots-Tag', 'noindex, nofollow');
    }

    /** @param array<string,mixed> $data */
    private function render(Response $res, string $tpl, array $data): Response
    {
        return $this->view->render($res, $tpl, $data + ['gates_page' => 'love-exchange']);
    }

    private function take(string $key): mixed
    {
        $v = $_SESSION[$key] ?? null;
        unset($_SESSION[$key]);
        return $v;
    }
}
