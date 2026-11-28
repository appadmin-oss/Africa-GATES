<?php
declare(strict_types=1);

namespace AfricaGates\Controllers;

use AfricaGates\Services\ExchangeLaunch;
use AfricaGates\Services\LoveExchange;
use AfricaGates\Services\Notifier;
use AfricaGates\Services\OtpService;
use AfricaGates\Services\RateLimitService;
use AfricaGates\Services\UserAccountService;
use AfricaGates\Support\ClientIp;
use AfricaGates\Support\SiteUrl;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\Twig;

/**
 * The Love Exchange flows behind /love-exchange: see what is needed and offer to give, ask
 * for help privately, follow and close your own request, and ask to hear when exchanges open.
 * Every rule is {@see LoveExchange}'s; this file is forms, throttles and messages.
 *
 * Every form posts and then REDIRECTS (303), so a refresh never sends a request or an offer
 * twice. The one-time private link travels through the session to the page that shows it,
 * never in a query string a browser history or a referrer would keep.
 */
final class LoveExchangeController
{
    public function __construct(
        private readonly Twig $view,
        private readonly RateLimitService $rateLimit,
        private readonly ?OtpService $mailer = null,
        private readonly ?UserAccountService $accounts = null,
    ) {}

    // ── I give ───────────────────────────────────────────────────────────────────────

    public function needs(Request $req, Response $res): Response
    {
        $q = $req->getQueryParams();
        $station = is_scalar($q['station'] ?? null) ? (string) $q['station'] : '';
        $kind = is_scalar($q['kind'] ?? null) ? (string) $q['kind'] : '';
        return $this->render($res, 'pages/love-exchange/needs.twig', [
            'page_title' => 'What is needed — Love Exchange',
            'meta_description' => 'Needs checked in person by a Love Station near the person. Offer what you have.',
            'needs' => LoveExchange::openNeeds($station, $kind),
            'stations' => LoveExchange::stations(),
            'kinds' => LoveExchange::KINDS,
            'station' => $station,
            'kind' => isset(LoveExchange::KINDS[$kind]) ? $kind : '',
        ]);
    }

    /** @param array<string,string> $args */
    public function need(Request $req, Response $res, array $args): Response
    {
        $need = LoveExchange::publicNeed((string) ($args['ref'] ?? ''));
        if (!$need) return $this->gone($res);
        return $this->needPage($res, $need, [], [], $this->take('lx_offered'));
    }

    /** @param array<string,string> $args */
    public function offer(Request $req, Response $res, array $args): Response
    {
        $ref = (string) ($args['ref'] ?? '');
        $need = LoveExchange::publicNeed($ref);
        if (!$need) return $this->gone($res);
        $b = (array) $req->getParsedBody();
        $ip = hash('sha256', ClientIp::from($req));
        // As ask(): only an offer that would be stored counts against the limit.
        $invalid = LoveExchange::validateOffer($b);
        if ($invalid !== []) return $this->needPage($res->withStatus(422), $need, $invalid, $b, null);
        if (!$this->rateLimit->check($ip, 'lx_offer', 10, 3600)) {
            return $this->needPage($res->withStatus(429), $need, ['need' => 'Too many offers from this connection in the last hour. Try again later.'], $b, null);
        }
        $r = LoveExchange::offer($ref, $b, $ip);
        if (!$r['ok']) return $this->needPage($res->withStatus(422), $need, $r['errors'], $b, null);

        $_SESSION['lx_offered'] = $r['ref'];
        Notifier::adminAlert($this->mailer, 'Love Exchange: a neighbour offered to give',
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

    public function ask(Request $req, Response $res): Response
    {
        $b = (array) $req->getParsedBody();
        $ip = hash('sha256', ClientIp::from($req));
        // Validate FIRST, and count only a request that would be sent: a person correcting a
        // missing field five times must not be locked out of asking for help. A refused form
        // writes nothing, so it costs nothing to let it through uncounted.
        $r = LoveExchange::validateAsk($b);
        if ($r !== []) return $this->askPage($res->withStatus(422), $r, $b);
        if (!$this->rateLimit->check($ip, 'lx_ask', 5, 3600)) {
            return $this->askPage($res->withStatus(429), ['form' => 'Too many requests from this connection in the last hour. Try again later, or go to your Love Station.'], $b);
        }
        $r = LoveExchange::ask($b, $ip);
        if (!$r['ok']) return $this->askPage($res->withStatus(422), $r['errors'], $b);

        $site = SiteUrl::base($req);
        $link = $site . '/love-exchange/mine/' . $r['token'];
        $mailed = false;
        $email = strtolower(trim((string) ($b['email'] ?? '')));
        if ($email !== '' && $this->mailer) {
            try {
                $plain = "You asked for help through Love Exchange (reference {$r['ref']}).\n\n"
                    . "Your Love Station will call you to meet and check your need in person. Follow it, and say thank you "
                    . "when help arrives, at your private link:\n{$link}\n\nKeep this link to yourself: it is how only you can close your request.";
                $res2 = $this->mailer->sendBranded($email, 'Your Love Exchange request ' . $r['ref'],
                    nl2br(htmlspecialchars($plain, ENT_QUOTES)), $plain, 'Love Exchange');
                $mailed = (bool) ($res2['success'] ?? false);
            } catch (\Throwable) {
            }
        }
        Notifier::adminAlert($this->mailer, 'Love Exchange: a new request to check',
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
        return $this->render($res, 'pages/love-exchange/asked.twig', [
            'page_title' => 'Request sent — Love Exchange',
            'ref' => (string) $a['ref'], 'link' => (string) $a['link'], 'path' => (string) $a['path'], 'mailed' => (bool) $a['mailed'],
        ])->withHeader('X-Robots-Tag', 'noindex, nofollow')->withHeader('Referrer-Policy', 'no-referrer');
    }

    // ── the private link ─────────────────────────────────────────────────────────────

    /** @param array<string,string> $args */
    public function mine(Request $req, Response $res, array $args): Response
    {
        $n = LoveExchange::mine((string) ($args['token'] ?? ''));
        if (!$n) return $this->gone($res);
        $station = '';
        foreach (LoveExchange::stations() as $s) if ((int) $s->id === (int) $n->station_id) $station = (string) $s->name;
        return $this->render($res, 'pages/love-exchange/mine.twig', [
            'page_title' => 'Your request — Love Exchange',
            'need' => $n, 'station' => $station, 'token' => (string) $args['token'],
            'status_words' => LoveExchange::STATUS_WORDS[$n->status] ?? $n->status,
            // How far along the four beats it is: 0 asked … 5 closed; -1 for declined or withdrawn.
            'step' => ($i = array_search($n->status, ['submitted', 'first_checked', 'checked', 'matched', 'handed_over', 'closed'], true)) === false ? -1 : (int) $i,
            'kind_label' => LoveExchange::KINDS[$n->kind] ?? $n->kind,
            'can_thank' => in_array($n->status, [LoveExchange::ST_MATCHED, LoveExchange::ST_HANDED], true),
            'can_withdraw' => in_array($n->status, [LoveExchange::ST_SUBMITTED, LoveExchange::ST_FIRST, LoveExchange::ST_CHECKED], true),
            'flash' => $this->take('lx_mine_said'),
        ])->withHeader('X-Robots-Tag', 'noindex, nofollow')->withHeader('Referrer-Policy', 'no-referrer');
    }

    /** @param array<string,string> $args */
    public function thank(Request $req, Response $res, array $args): Response
    {
        $token = (string) ($args['token'] ?? '');
        [$ok, $msg] = LoveExchange::thank($token, (string) (((array) $req->getParsedBody())['note'] ?? ''));
        $_SESSION['lx_mine_said'] = ['ok' => $ok, 'msg' => $msg];
        return $res->withHeader('Location', '/love-exchange/mine/' . rawurlencode($token))->withStatus(303);
    }

    /** @param array<string,string> $args */
    public function withdraw(Request $req, Response $res, array $args): Response
    {
        $token = (string) ($args['token'] ?? '');
        [$ok, $msg] = LoveExchange::withdraw($token);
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
            $r = ExchangeLaunch::wantVerified($member['email'], $ip);
            $_SESSION['lx_wait_said'] = $r['message'];
            return $res->withHeader('Location', '/love-exchange/exchange?sent=1')->withStatus(303);
        }
        $email = strtolower(trim((string) (((array) $req->getParsedBody())['email'] ?? $member['email'] ?? '')));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return $this->exchangePage($res->withStatus(422), null, 'Enter your email address, like name@example.com.', $email);
        }
        if (!$this->rateLimit->check($ip, 'lx_waitlist', 10, 3600)) {
            return $this->exchangePage($res->withStatus(429), null, 'Too many from this connection in the last hour. Try again later.', $email);
        }
        $mailer = $this->mailer;
        $send = $mailer === null ? null : static fn (string $to, string $subject, string $html, string $plain) =>
            $mailer->sendBranded($to, $subject, $html, $plain, 'Love Exchange');
        $r = ExchangeLaunch::want($email, $ip, SiteUrl::base($req), $send);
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
        $row = ExchangeLaunch::find($token);
        $done = false;
        if ($row && $req->getMethod() === 'POST') {
            $row = $action === 'stop' ? ExchangeLaunch::stop($token) : ExchangeLaunch::confirm($token);
            $done = true;
        }
        return $this->render($res->withStatus($row ? 200 : 404), 'pages/love-exchange/exchange-answer.twig', [
            'page_title' => 'Exchange waiting list — Love Exchange', 'meta_robots' => 'noindex, nofollow',
            'answer' => $row ? ['token' => $token, 'action' => $action, 'confirmed' => $row->confirmed_at !== null,
                                'stopped' => $row->cancelled_at !== null] : null,
            'done' => $done, 'opening' => ExchangeLaunch::countdown(),
        ])->withHeader('X-Robots-Tag', 'noindex, nofollow');
    }

    /** The opening as a calendar entry; 404 while no date is set. */
    public function exchangeIcs(Request $req, Response $res): Response
    {
        $ics = ExchangeLaunch::ics(SiteUrl::base($req));
        if ($ics === null) return $this->gone($res);
        $res->getBody()->write($ics);
        return $res->withHeader('Content-Type', 'text/calendar; charset=utf-8')
            ->withHeader('Content-Disposition', 'attachment; filename="love-exchange-opens.ics"');
    }

    // ── pages ────────────────────────────────────────────────────────────────────────

    /** @param array<string,string> $errors @param array<string,mixed> $old */
    private function needPage(Response $res, object $need, array $errors, array $old, mixed $offered): Response
    {
        return $this->render($res, 'pages/love-exchange/need.twig', [
            'page_title' => $need->summary . ' — Love Exchange',
            'meta_description' => 'A need checked in person by the ' . $need->station . ' Love Station.',
            'need' => $need, 'kind_label' => LoveExchange::KINDS[$need->kind] ?? $need->kind,
            'errors' => $errors, 'old' => $old, 'offered' => is_string($offered) ? $offered : null,
        ]);
    }

    /** @param array<string,string> $errors @param array<string,mixed> $old */
    private function askPage(Response $res, array $errors, array $old): Response
    {
        return $this->render($res, 'pages/love-exchange/ask.twig', [
            'page_title' => 'Ask for help — Love Exchange',
            'meta_description' => 'Ask privately. A coordinator who lives near you meets you and checks it in person.',
            'stations' => LoveExchange::stations(), 'kinds' => LoveExchange::KINDS,
            'errors' => $errors, 'old' => $old,
        ]);
    }

    private function exchangePage(Response $res, mixed $said, ?string $error, string $old): Response
    {
        $c = ExchangeLaunch::countdown();
        $member = $this->member();
        if ($member !== null) {
            $row = ExchangeLaunch::forEmail($member['email']);
            $member['on_list'] = $row !== null && $row->confirmed_at !== null && $row->cancelled_at === null;
            $member['stop'] = $member['on_list'] ? '/love-exchange/exchange/' . $row->token . '/stop' : null;
        }
        return $this->render($res, 'pages/love-exchange/exchange.twig', [
            'member' => $member,
            'page_title' => 'Exchange — Love Exchange',
            'meta_description' => $c['state'] === 'soon' ? 'Exchanges open ' . $c['phrase'] . ' on Love Exchange. Join the waiting list.'
                : 'Trade what you have for what you need, through your Love Station.',
            'said' => is_string($said) ? $said : null, 'email_error' => $error, 'old' => $old,
            'opening' => $c, 'now_iso' => gmdate('Y-m-d\\TH:i:s\\Z'),
        ]);
    }

    /** @return array{email:string, verified:bool}|null the signed-in member, or null for a guest */
    private function member(): ?array
    {
        $u = $this->accounts?->current();
        if ($u === null || !filter_var((string) ($u->email ?? ''), FILTER_VALIDATE_EMAIL)) return null;
        return ['email' => strtolower((string) $u->email), 'verified' => $this->accounts->isVerified($u)];
    }

    private function gone(Response $res): Response
    {
        return $this->render($res->withStatus(404), 'pages/love-exchange/gone.twig', [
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
