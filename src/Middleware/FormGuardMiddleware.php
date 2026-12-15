<?php
declare(strict_types=1);

namespace AfricaGates\Middleware;

use AfricaGates\Services\RateLimitService;
use AfricaGates\Support\ClientIp;
use AfricaGates\Support\Env;
use AfricaGates\Support\FormReplay;
use AfricaGates\Support\SpamSignals;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface as Handler;
use Slim\Psr7\Factory\StreamFactory;

/**
 * One guard against form spam for every public form (owner, Dec 2026: "improve form security
 * against spamming, include best smart practices").
 *
 * ── WHY ONE GUARD AND NOT A CHECK PER FORM ───────────────────────────────────
 *
 * The site had good defences in single places: the enquiry form's honeypot, the vote
 * code's Turnstile challenge, per-controller rate limits, SpamService on three features.
 * Every other form — a comment, a nomination, the newsletter, a support ticket, a message —
 * had only the CSRF token, and a token proves the request came from our page, not that a
 * person filled it in. A bot that loads the page first has the token. Protection that has
 * to be remembered per form is missing from the form somebody adds next.
 *
 * Every form already carries the same line, `<input type="hidden" name="_token" …>`
 * (540 of them). This middleware adds two fields beside it on the way OUT and reads them
 * on the way IN, so every form is covered, today's and tomorrow's, with no template edit.
 *
 * ── THE LAYERS, CHEAPEST FIRST, AND WHAT EACH COSTS A PERSON ─────────────────
 *
 *   1. A decoy field (`HONEYPOT`) in a `hidden` block, labelled "leave this empty". A person
 *      never sees it, and browsers never autofill a hidden field, so a value there is a
 *      script filling in every input it finds. The answer is the one the form would give on
 *      success — a 303 back — with nothing done and nothing said: a bot told it was caught
 *      learns which field to skip.
 *   2. A signed render time (`STAMP`). A form sent back sooner than `MIN_SECONDS` after its
 *      page was made was not read. That person (or script) gets the form BACK with what they
 *      typed (FormReplay) and one sentence: pressing send again works. Never a silent drop,
 *      because a fast human exists — autofill and a quick tap — and losing their text to
 *      a spam rule is the failure people do report. A missing or forged stamp is NOT a
 *      refusal: a form built by a script, a page cached before this shipped, or a client
 *      with no stamp would otherwise be locked out, so the stamp only ever makes a
 *      request MORE suspect, never required.
 *   3. Repeat offenders: an address that fills the decoy `TRIPS_MAX` times in an hour is
 *      refused every public form for the rest of it. One trip is noise (a browser
 *      extension can misbehave); three is a script.
 *   4. A per-address budget on public form posts (`BUDGET` per ten minutes) — generous for
 *      a household on one connection, a wall for a script posting in a loop.
 *   5. What was typed: spam WORDS and spam ACTS, scored by SpamSignals (which says why it
 *      is a score and not a banned-word list). Every text field is scored on its own; a
 *      visitor is refused at SpamSignals::VISITOR, a signed-in member — whose account is
 *      accountability already — only at SpamSignals::MEMBER. Sent back with the text,
 *      like layer 2, because the person can fix it.
 *   6. The same words posted again and again: `REPEATS` identical submissions of one
 *      form from one address in ten minutes, and the next is answered like the decoy —
 *      as though it worked — because a person resending the identical text that many
 *      times has already been told it arrived.
 * The staff consoles (/admin, /judge) are untouched both ways: their people are
 * authenticated, and their pages are not public.
 *
 * Not here, deliberately: a visible CAPTCHA on every form. It is the one measure that
 * costs every honest person something on every submission, and it is the hardest for
 * people on slow phones and with screen readers. Turnstile stays where it already is (the
 * vote code), where a free action is worth enough to farm.
 */
final class FormGuardMiddleware implements MiddlewareInterface
{
    public const HONEYPOT = 'ag_contact_url';
    public const STAMP = 'ag_form_t';
    public const MIN_SECONDS = 2;
    public const TRIPS_MAX = 3;
    public const BUDGET = 60;
    public const REPEATS = 3;

    public const TOO_FAST = 'That was sent faster than a person usually can, so nothing was sent yet. Check it and press send again.';
    public const SPAMMY = 'Part of that reads like advertising or spam (certain phrases, hidden or shortened links, or many links in one box), so nothing was sent. Change it and send again — signed-in members are given more room.';
    public const BLOCKED = 'This connection has sent too many forms in a short time. Wait a few minutes and try again.';

    /** Paths this guard leaves alone: staff consoles, machine endpoints. */
    private const SKIP = '~^/(admin|judge|api|hooks|__)(/|$)~';

    private static ?string $key = null;
    private ?RateLimitService $limiter;

    public function __construct(?RateLimitService $limiter = null)
    {
        $this->limiter = $limiter;
    }

    /** Test hook: a fixed signing key, or null to resolve it again. */
    public static function useKey(?string $key): void { self::$key = $key; }

    public function process(Request $req, Handler $h): Response
    {
        $path = $req->getUri()->getPath();
        if (preg_match(self::SKIP, $path) === 1) return $h->handle($req);

        if ($req->getMethod() === 'POST') {
            $stop = $this->inspect($req);
            if ($stop !== null) return $stop;
        }
        return $this->decorate($h->handle($req));
    }

    // ── in ─────────────────────────────────────────────────────────────────────

    private function inspect(Request $req): ?Response
    {
        $body = $req->getParsedBody();
        // Only an HTML form carries the token as a FIELD; a script sends it as a header
        // and is answered by its own endpoint's limits.
        if (!is_array($body) || !array_key_exists('_token', $body)) return null;

        $ip = ClientIp::from($req);
        $who = $ip !== '' ? ClientIp::fingerprint($ip, 'formguard') : '';
        $limiter = $who !== '' ? $this->limiter() : null;

        if ($limiter !== null && $limiter->hits($who, 'formguard_trip', 3600) >= self::TRIPS_MAX) {
            return $this->back($req, $body, self::BLOCKED, false);
        }
        if (trim((string) ($body[self::HONEYPOT] ?? '')) !== '') {
            if ($limiter !== null) $limiter->check($who, 'formguard_trip', 1000, 3600);
            self::log('decoy', $req);
            return $this->back($req, $body, null, false);
        }
        if ($limiter !== null && !$limiter->check($who, 'formguard_post', self::BUDGET, 600)) {
            self::log('budget', $req);
            return $this->back($req, $body, self::BLOCKED, true);
        }
        $age = self::age((string) ($body[self::STAMP] ?? ''));
        if ($age !== null && $age < self::MIN_SECONDS) {
            self::log('fast', $req);
            return $this->back($req, $body, self::TOO_FAST, true);
        }
        if (self::spammy($body, !empty($_SESSION['user_id']))) {
            self::log('content', $req);
            return $this->back($req, $body, self::SPAMMY, true);
        }
        $text = self::typed($body);
        if ($limiter !== null && $text !== '') {
            $same = ClientIp::fingerprint($ip . '|' . $req->getUri()->getPath() . '|' . hash('sha256', $text), 'formguard_same');
            if (!$limiter->check($same, 'formguard_same', self::REPEATS, 600)) {
                self::log('repeat', $req);
                return $this->back($req, $body, null, false);
            }
        }
        return null;
    }

    /** Field names whose value is never prose: never scored (a password is not spam). */
    private static function skipped(string $k): bool
    {
        return in_array($k, ['_token', self::STAMP, self::HONEYPOT], true)
            || preg_match('~pass|token|otp|code|^cf-|captcha|^email$~i', $k) === 1;
    }

    /** Every prose field, in order, joined — what "the same submission" means. */
    private static function typed(array $body): string
    {
        $out = [];
        array_walk_recursive($body, function ($v, $k) use (&$out) {
            if (is_string($v) && !self::skipped((string) $k) && trim($v) !== '') $out[] = trim($v);
        });
        return implode("\n", $out);
    }

    /** True when any one prose field scores past the sender's threshold. */
    public static function spammy(array $body, bool $member): bool
    {
        $hit = false;
        array_walk_recursive($body, function ($v, $k) use (&$hit, $member) {
            if (!$hit && is_string($v) && !self::skipped((string) $k) && SpamSignals::refuse($v, $member)) $hit = true;
        });
        return $hit;
    }

    /**
     * Back to the page the form was on. With `$replay`, what was typed comes back with it
     * and the sentence is shown; a caught decoy gets the bare redirect, exactly as success.
     */
    private function back(Request $req, array $body, ?string $say, bool $replay): Response
    {
        if ($say !== null) {
            $_SESSION['flash_error'] = \AfricaGates\Support\Translator::t($say);
        }
        if ($replay) {
            unset($body[self::STAMP], $body[self::HONEYPOT]);
            FormReplay::keep($req->getUri()->getPath(), $body);
        }
        return (new \Slim\Psr7\Response(303))
            ->withHeader('Location', CsrfMiddleware::backTo($req))
            ->withHeader('Cache-Control', 'no-store');
    }

    private function limiter(): ?RateLimitService
    {
        try {
            return $this->limiter ??= new RateLimitService();
        } catch (\Throwable) {
            return null;
        }
    }

    private static function log(string $why, Request $req): void
    {
        error_log('[formguard] ' . $why . ' ' . $req->getUri()->getPath());
    }

    // ── out ────────────────────────────────────────────────────────────────────

    /** Adds the decoy and the stamp beside every form token on an HTML page. */
    private function decorate(Response $res): Response
    {
        // A rendered page often reaches here before anything has set its type (Slim adds it
        // on emit), so an UNSET type counts as a page; any stated non-HTML type does not.
        $type = strtolower($res->getHeaderLine('Content-Type'));
        if ($type !== '' && !str_contains($type, 'text/html')) return $res;
        $html = (string) $res->getBody();
        if (!str_contains($html, 'name="_token"')) return $res;
        $out = self::inject($html, time());
        if ($out === $html) return $res;
        return $res->withBody((new StreamFactory())->createStream($out))->withoutHeader('Content-Length');
    }

    public static function inject(string $html, int $now): string
    {
        $extra = '<div class="ag-hp" hidden aria-hidden="true"><label>Leave this empty'
            . ' <input type="text" name="' . self::HONEYPOT . '" value="" tabindex="-1" autocomplete="off"></label></div>'
            . '<input type="hidden" name="' . self::STAMP . '" value="' . self::stamp($now) . '">';
        return (string) preg_replace('~(<input type="hidden" name="_token" value="[^"]*">)~', '$1' . $extra, $html);
    }

    // ── the stamp ──────────────────────────────────────────────────────────────

    public static function stamp(int $at): string
    {
        return $at . '.' . substr(hash_hmac('sha256', 'form:' . $at, self::key()), 0, 20);
    }

    /** Seconds since a genuine stamp was made, or null for none, a forgery or one from the future. */
    public static function age(string $stamp, ?int $now = null): ?int
    {
        if (!preg_match('~^(\d{9,11})\.([0-9a-f]{20})$~', $stamp, $m)) return null;
        if (!hash_equals(substr(hash_hmac('sha256', 'form:' . $m[1], self::key()), 0, 20), $m[2])) return null;
        $age = ($now ?? time()) - (int) $m[1];
        return $age < -5 ? null : max(0, $age);
    }

    private static function key(): string
    {
        if (self::$key !== null) return self::$key;
        $app = (string) (Env::get('APP_KEY') ?? '');
        if ($app !== '') return self::$key = hash_hkdf('sha256', $app, 32, 'africa-gates/form-guard/v1');
        $dir = dirname(__DIR__, 2) . '/var/data';
        $file = $dir . '/.form-key';
        $raw = is_file($file) ? (string) @file_get_contents($file) : '';
        if (strlen($raw) !== 32) {
            $raw = random_bytes(32);
            if (!is_dir($dir)) @mkdir($dir, 0775, true);
            $fh = @fopen($file, 'x');
            if ($fh !== false) { fwrite($fh, $raw); fclose($fh); @chmod($file, 0600); }
            else { $again = (string) @file_get_contents($file); if (strlen($again) === 32) $raw = $again; }
        }
        return self::$key = $raw;
    }
}
