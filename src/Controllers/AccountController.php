<?php
declare(strict_types=1);

namespace AfricaGates\Controllers;

use AfricaGates\Support\Env;
use AfricaGates\Support\OtpAttempt;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\Twig;
use Illuminate\Database\Capsule\Manager as DB;
use Illuminate\Support\Carbon;
use AfricaGates\Services\{UserAccountService, OtpService, RateLimitService, PointsService, CommunityService};

/**
 * Public member accounts. Members register to accumulate voting points (earned from
 * purchases) and redeem them for votes. Sign-in is password OR a one-time email code
 * (same transport as judges). The /account dashboard is gated by UserAuthMiddleware.
 */
class AccountController
{
    private const MAX_OTP_ATTEMPTS = 5;

    public function __construct(
        private readonly Twig $view,
        private readonly UserAccountService $accounts,
        private readonly ?OtpService $otp = null,
        private readonly ?RateLimitService $rateLimit = null,
        private readonly ?CommunityService $community = null,
    ) {}

    private function ip(Request $req): string { return (string) ($req->getServerParams()['REMOTE_ADDR'] ?? ''); }

    /**
     * Read a one-shot session value and clear it.
     *
     * ── WHY THE RETURN TYPE IS `mixed` AND NOT `?string` ─────────────────────
     *
     * It was `?string`, and it was a 500 on the registration page — recorded three times in
     * production before anybody could read the log that held it:
     *
     *     TypeError: AccountController::flash(): Return value must be of type ?string,
     *     array returned … ->flash('reg_old')
     *
     * Every OTHER key here does hold a string, which is how the annotation survived review:
     * `flash_error`, `flash_notice`, `flash_ok` are all sentences. `reg_old` is not — it is
     * the name/email/phone somebody just typed, kept so a failed registration hands their
     * details back rather than making them type them again. An array, by design, and the one
     * key of the four whose caller says `?? []` right there on the same line.
     *
     * So the declaration was a promise about one key made on behalf of all of them. Widening
     * it is the honest fix: this is a session-bag reader, and a session bag holds what it was
     * given. The callers already treat the result as what they put in — Twig receives it
     * either way — and the alternative, a second typed method per shape, buys nothing for a
     * four-key bag.
     *
     * The failure is worth naming precisely, because it is the nastiest shape a 500 comes in:
     * it fires only on the SECOND visit — the first submission stores `reg_old`, and the
     * redirect back to the form is what explodes. So the page works when you test it and
     * breaks for every person who mistypes something.
     */
    private function flash(string $key): mixed { $v = $_SESSION[$key] ?? null; unset($_SESSION[$key]); return $v; }

    /**
     * Where a branch's rejected values are kept, keyed BY BRANCH.
     *
     * ── BOTH BRANCHES SHARED ONE BAG, AND IT LEAKED ACROSS THEM ──────────────
     *
     * `reg_old` held whatever the last failed registration posted, and both forms read it.
     * `name` means different things on either side — a person on one, an organisation on
     * the other — so a failed application for "Bright Futures Initiative" put that string
     * into the Full name field of the individual form, for anybody who backed out and
     * started again as themselves. Measured, not theorised.
     *
     * Nothing threw and nothing looked wrong: a prefilled field IS the feature, and the
     * value was one the same person had typed a moment earlier. That is what makes it the
     * kind worth keying rather than patching — the next field the two branches happen to
     * name alike would do it again, silently.
     */
    private static function oldKey(string $branch): string
    {
        return $branch === 'organisation' ? 'reg_old_org' : 'reg_old';
    }

    /**
     * A safe local redirect target for post-login. Only same-site absolute paths
     * are allowed — never a scheme, host, or protocol-relative (`//evil.com`) URL,
     * which would turn login into an open redirect. Also refuses auth pages so we
     * don't bounce a freshly-signed-in user back to a login screen.
     *
     * Any control character or space is refused outright, not just CR/LF: the URL parser
     * every browser implements STRIPS tab and newline from anywhere in a URL before
     * resolving it, so `/\t/evil.example/` passes a "second character is not a slash"
     * check here and arrives at the browser as `//evil.example/` — protocol-relative, and
     * off-site. A real path never carries a raw one; it would be percent-encoded.
     */
    private function safeNext(?string $raw): ?string
    {
        $raw = trim((string) $raw);
        if ($raw === '' || preg_match('/[\x00-\x20\x7F]/', $raw)) return null;
        if ($raw[0] !== '/' || str_starts_with($raw, '//') || str_contains($raw, "\\")) return null;
        $path = parse_url($raw, PHP_URL_PATH) ?: '';
        if (str_starts_with($path, '/account/login') || str_starts_with($path, '/account/register') || str_starts_with($path, '/account/verify')) return null;
        return $raw;
    }

    /**
     * Consume the stored post-login destination. With none, the sign-in lands where this
     * account last worked (Account\Roles::landing) — never on a page asking which role; and a
     * destination inside a console the account holds opens that console on the way.
     */
    private function nextTarget(bool $open = true): string
    {
        $t = $this->safeNext($_SESSION['login_next'] ?? null);
        unset($_SESSION['login_next']);
        $u = $open ? $this->accounts->current() : null;
        return $u ? \AfricaGates\Services\Account\Roles::landing($u, $t) : ($t ?? '/account');
    }

    /**
     * Welcome email on FIRST verification: the account is now usable, so show
     * the member what they can actually do (vote, nominate, community, points)
     * instead of leaving them at a dead end. Best-effort, never blocks login.
     */
    /**
     * How an email greets somebody: their first name, a title not mistaken for one
     * (DoorWelcome::firstName — "Chief Bola Ige" is Bola, not Chief), or "there".
     */
    private static function firstName(string $name): string
    {
        $f = \AfricaGates\Services\DoorWelcome::firstName($name);
        return $f !== '' ? $f : 'there';
    }

    private function sendWelcome(Request $req, object $user): void
    {
        if (!$this->otp) return;
        $base = \AfricaGates\Support\SiteUrl::base($req);
        // What the account offers is stated by the rules that run (handoff email "Welcome",
        // corrected to the live site): one free vote per category where the edition has
        // free voting at all, and the contribution price where it does not.
        $free = !\AfricaGates\Services\PaidVoteService::freeVotingDisabled();
        $price = \AfricaGates\Services\PaidVoteService::enabled() ? \AfricaGates\Services\PaidVoteService::pricePerVote() : 0;
        try {
            \AfricaGates\Services\Mail\Emails::send($this->otp, (string) $user->email, 'welcome', [
                'first_name'  => self::firstName((string) $user->name),
                'account_url' => $base . '/account',
                'free_voting' => $free,
                'vote_price'  => $price > 0 ? '₦' . number_format($price) : '',
                'site_url'    => $base,
            ]);
        } catch (\Throwable) {}
    }

    // ── Register ────────────────────────────────────────────────────────────
    public function registerForm(Request $req, Response $res): Response
    {
        if (!empty($_SESSION['user_id'])) return $res->withHeader('Location', '/account')->withStatus(302);
        // Step one is a chooser, because four kinds of account exist here and until
        // now exactly one of them had a door on the public site: the organisation
        // application was linked from the ORGANISATION SIGN-IN, which you reach by
        // already having an account. `?as=individual` is the form itself.
        //
        // `?as=organisation` is the SECOND branch, and it is the whole of what used to be
        // `/giving/apply` — its own controller, its own 403-line template, its own page on
        // the site. That page had the fault this chooser was built to fix, one level up: a
        // body looking for a way in met a chooser that sent them somewhere else entirely,
        // and the two screens disagreed about what registering here even is. One door now,
        // and the application is a branch of it rather than a different address.
        $q  = (string) ($req->getQueryParams()['as'] ?? '');
        $as = in_array($q, ['individual', 'organisation'], true) ? $q : '';

        // ── THE INDIVIDUAL BRANCH IS STEP 3 OF "SIGN IN OR JOIN" ──────────────
        //
        // SignIn.dc.html makes an account the passwordless way: a code to the address or
        // the number, then "Tell us about you", then the interests. So `?as=individual` is
        // that third step, drawn for an identity a code has just PROVED — and with no proved
        // identity there is nothing to attach the account to yet, so it goes back to the
        // first step rather than drawing a form whose address nobody has checked.
        $join = $as === 'individual' ? $this->joinIdentity() : null;
        if ($as === 'individual' && $join === null) {
            return $res->withHeader('Location', '/account/login?via=email')->withStatus(302);
        }

        $title = match ($as) {
            'individual'   => 'Tell us about you — Africa GATES',
            'organisation' => 'Register your organisation — Africa GATES',
            default        => 'Join Africa GATES',
        };

        return $this->view->render($res, 'pages/account/register.twig', [
            'page_title' => $title,
            'gates_page' => 'account', 'hide_chrome' => true, 'as' => $as,
            'error' => $this->flash('flash_error'), 'old' => $this->flash(self::oldKey($as)) ?? [],
            // Per-field, keyed per BRANCH for the same reason `oldKey()` is: `name` is a
            // person on one side of this form and an organisation on the other, so one
            // shared bag puts an organisation's error on an individual's Full name box.
            'errors' => \AfricaGates\Support\FormErrors::take('register_' . ($as ?: 'individual'))['errors'],
            // Somebody already holding an organisation sign-in must not be handed a form
            // that mints a SECOND organisation against them — two half-complete records in
            // the review queue, with nothing to say which is real. The apply page guarded
            // this on POST only, so the form still drew for them.
            'org_signed_in' => \AfricaGates\Services\OrgAuth::user() !== null,
            'join'          => $join,
            // The browser half of the name rule, from the server's own constant — two
            // regexes claiming one rule is this codebase's most expensive shape.
            'name_pattern'  => UserAccountService::NAME_PATTERN,
            'auth_art'      => $this->art(),
        ]);
    }

    /**
     * How long a proved identity may wait on "Tell us about you". Long enough to look up
     * what to write; short enough that a shared computer left on step 3 is not an open door
     * into somebody else's new account for the rest of the day.
     */
    private const JOIN_WINDOW_SECONDS = 1800;

    /** The identity a join code proved, while it is fresh: ['via','value','at'] or null. */
    private function joinIdentity(): ?array
    {
        $j = $_SESSION['join_identity'] ?? null;
        if (!is_array($j) || !in_array($j['via'] ?? '', ['email', 'phone'], true) || (string) ($j['value'] ?? '') === '') return null;
        if (time() - (int) ($j['at'] ?? 0) > self::JOIN_WINDOW_SECONDS) { unset($_SESSION['join_identity']); return null; }
        return $j;
    }

    /**
     * The desktop half of every sign-in screen (SignIn.dc.html, `showArt`): a REAL decided
     * award — the newest published winner, through HomeFront::decided(), which publishes only
     * what PublicResults would (released, sealed, never held, never the sandbox). The DC's
     * quote and name are invented, and nothing here holds a quote from a winner, so the panel
     * names the winner and the award and says nothing in their voice. With nothing decided
     * there is no panel at all — an empty dark half is not a design, it is a gap.
     */
    /**
     * The desktop art panel's slides: the four newest DECIDED awards (SignIn.dc.html's
     * "rotating voices", owner's handoff 13 Oct 2026). Real people and real results only —
     * nobody here has given us words to put in their mouth, so a slide names the winner
     * and the award and quotes no one. An empty list draws no panel.
     *
     * @return list<array<string,mixed>>
     */
    private function art(): array
    {
        try { $d = \AfricaGates\Services\HomeFront::decided(); } catch (\Throwable) { return []; }
        return array_slice(array_values($d), 0, 4);
    }

    public function registerSubmit(Request $req, Response $res): Response
    {
        $b = (array) $req->getParsedBody();

        // The organisation branch is a different creation entirely — a partner record, an
        // owner sign-in and a queued registry check — so it forks before the member path
        // rather than sharing it. Forking on the POSTED value and not on the query string:
        // the form carries it, and a branch decided by a URL a submit does not go through
        // is a branch that silently becomes the wrong one.
        if ((string) ($b['as'] ?? '') === 'organisation') {
            return $this->registerOrganisation($req, $res, $b);
        }

        // ── THROTTLED, WHICH IT WAS NOT ──────────────────────────────────────
        //
        // This endpoint creates an account and SENDS AN EMAIL on every successful call, and
        // it had no limit of any kind — the organisation branch beside it has had one since
        // the day it shipped. The cost of leaving it open is not a table full of junk rows:
        // it is outbound mail to addresses somebody else chose, which is how a sending
        // domain's reputation goes, and the whole platform reaches people by email.
        //
        // Ten an hour per address rather than the organisation branch's five, and the
        // difference is deliberate. A shared connection here is normal — an office, a
        // campus, a phone network's NAT — and a family or a classroom signing up together
        // is a thing that actually happens, while five organisations applying from one
        // address in an hour is not. A limit that locks out real people fails silently, in
        // the direction nobody reports.
        $ip = $this->ip($req);
        if ($this->rateLimit && $ip !== ''
            && !$this->rateLimit->check(hash('sha256', $ip), 'member_register', 10, 3600)) {
            $_SESSION['flash_error'] = 'That is several accounts from this connection in a '
                . 'short time. Please wait an hour and try again — or if you already have an '
                . 'account, sign in instead.';
            $_SESSION[self::oldKey('individual')] =
                ['name' => $b['name'] ?? '', 'email' => $b['email'] ?? '', 'phone' => $b['phone'] ?? ''];
            // Deliberately NOT attributed to a field: a throttle is about the connection,
            // and reddening a box would send somebody to correct an address that is fine.
            return $res->withHeader('Location', '/account/register?as=individual')->withStatus(302);
        }

        // Step 3 of "Sign in or join": an account for an identity a code has just proved.
        $join = $this->joinIdentity();
        if ($join !== null) return $this->joinSubmit($req, $res, $b, $join);

        $r = $this->accounts->register((string) ($b['name'] ?? ''), (string) ($b['email'] ?? ''), (string) ($b['phone'] ?? ''), (string) ($b['password'] ?? '') ?: null);
        if (!$r['ok']) {
            $_SESSION['flash_error'] = $r['error'];
            $_SESSION[self::oldKey('individual')] =
                ['name' => $b['name'] ?? '', 'email' => $b['email'] ?? '', 'phone' => $b['phone'] ?? ''];

            // The field the refusal is actually about, so the box that reddens is the box
            // to fix. A refusal with no field degrades to the summary rather than guessing.
            if (!empty($r['field'])) {
                \AfricaGates\Support\FormErrors::for('register_individual')
                    ->add((string) $r['field'], (string) $r['error'])->flash();
            }
            // Back to the FORM. Step one would show four options and no sign of the
            // message explaining what was wrong with what they had just typed.
            return $res->withHeader('Location', '/account/register?as=individual')->withStatus(302);
        }
        // Email verification: do NOT auto-login. Send a confirmation link and park
        // the visitor on the "check your email" notice until they verify.
        $email = strtolower(trim((string) ($b['email'] ?? '')));
        $delivered = $this->sendVerification($req, (int) $r['id'], $email, (string) ($b['name'] ?? ''));
        $_SESSION['pending_verify_email'] = $email;
        $_SESSION['flash_notice'] = $delivered
            ? 'Almost there — check your inbox to confirm your email.'
            : 'Your account was created, but we could not send the confirmation email just now — use "Resend link" below in a minute, or contact support if it keeps failing.';
        \AfricaGates\Services\WebhookService::dispatch('member.registered', [
            'member_id'  => (int) $r['id'],
            'email_hash' => hash('sha256', $email),
        ]);
        return $res->withHeader('Location', '/account/verify')->withStatus(302);
    }

    /**
     * "Tell us about you" — the account is made here, for the identity the code proved.
     *
     * The address comes from the PROOF, never from the form, for an email joiner: the field
     * is not even drawn, so nothing posted can swap the inbox that was checked for another.
     * A phone joiner types an address (every member record is keyed on one — votes,
     * receipts, verification), and it is stored unverified with a link sent, exactly as a
     * registration's would be. The throttle above already counted this request.
     */
    private function joinSubmit(Request $req, Response $res, array $b, array $join): Response
    {
        $byPhone = $join['via'] === 'phone';
        $email   = $byPhone ? strtolower(trim((string) ($b['email'] ?? ''))) : (string) $join['value'];
        $r = $this->accounts->join([
            'name'           => (string) ($b['name'] ?? ''),
            'email'          => $email,
            'phone'          => $byPhone ? (string) $join['value'] : null,
            'phone_e164'     => $byPhone ? (string) $join['value'] : null,
            'headline'       => (string) ($b['headline'] ?? ''),
            'based_in'       => (string) ($b['based_in'] ?? ''),
            'email_verified' => !$byPhone,
        ]);
        if (!$r['ok']) {
            $_SESSION['flash_error'] = $r['error'];
            $_SESSION[self::oldKey('individual')] = [
                'name' => $b['name'] ?? '', 'email' => $byPhone ? $email : '',
                'headline' => $b['headline'] ?? '', 'based_in' => $b['based_in'] ?? '',
            ];
            if (!empty($r['field'])) {
                \AfricaGates\Support\FormErrors::for('register_individual')
                    ->add((string) $r['field'], (string) $r['error'])->flash();
            }
            return $res->withHeader('Location', '/account/register?as=individual')->withStatus(302);
        }

        unset($_SESSION['join_identity'], $_SESSION['user_login_email'], $_SESSION['user_login_phone'],
              $_SESSION['user_login_via'], $_SESSION['user_login_country']);
        $user = $this->accounts->findById((int) $r['id']);
        \AfricaGates\Services\WebhookService::dispatch('member.registered', [
            'member_id' => (int) $r['id'], 'email_hash' => hash('sha256', $email),
        ]);
        if ($user) {
            $this->accounts->startSession($user, $this->ip($req));
            \AfricaGates\Services\Account\Roles::proved($byPhone ? 'phone' : 'email');
            if ($byPhone) {
                $sent = $this->sendVerification($req, (int) $user->id, $email, (string) $user->name);
                $_SESSION['flash_notice'] = $sent
                    ? 'Your account is ready. We sent a link to confirm your email — open it when you can.'
                    : 'Your account is ready. We could not send the link to confirm your email just now; ask for another from your account.';
            } else {
                $this->sendWelcome($req, $user);
            }
        }
        // Step 4: the interests. A first visit, so the page draws the progress and "Skip".
        return $res->withHeader('Location', '/account/interests?first=1')->withStatus(302);
    }

    /**
     * An organisation applying to receive gifts, from the one registration door.
     *
     * ── WHAT MOVED, AND WHAT DID NOT ─────────────────────────────────────────
     *
     * This is `OrgApplyController::submit()`, carried over whole rather than rewritten:
     * the throttle, the already-signed-in refusal, the redirect into the dashboard and the
     * flash that tells an applicant the certificates are the next thing. A door being moved
     * is the commonest way a control gets left behind, and each of these is one.
     *
     * The throttle in particular. It was per IP address on the apply form because "a script
     * does not reuse an email", and the member registration beside it has none — so folding
     * the two together without carrying it would have opened partner creation to exactly the
     * abuse the old page was rate-limiting, while looking like a tidy-up.
     */
    /**
     * Back to the application with the message and everything they typed.
     *
     * A ten-field form emptied by one validation error is a form that does not get filled
     * in a second time — and this one asks for a CAC number somebody has to go and look up.
     */
    private function backToOrgForm(Response $res, array $b, string $message, string $field = ''): Response
    {
        $_SESSION['flash_error'] = $message;

        // Per-field where the refusal has a field. A throttle does not — it is about
        // the connection — and reddening a box for it sends somebody to correct a CAC
        // number they looked up correctly.
        if ($field !== '') {
            \AfricaGates\Support\FormErrors::for('register_organisation')
                ->add($field, $message)->flash();
        }
        // The password is deliberately not carried back: it is re-typed, never redisplayed,
        // and a session bag is not where one belongs even for a redirect.
        unset($b['password'], $b['_token']);
        $_SESSION[self::oldKey('organisation')] = $b;

        return $res->withHeader('Location', '/account/register?as=organisation')->withStatus(302);
    }

    private function registerOrganisation(Request $req, Response $res, array $b): Response
    {
        if (\AfricaGates\Services\OrgAuth::user() !== null) {
            $_SESSION['org_flash_error'] = 'You are already signed in. Continue from your dashboard.';
            return $res->withHeader('Location', '/org')->withStatus(302);
        }

        $ip = $this->ip($req);
        if ($this->rateLimit && $ip !== ''
            && !$this->rateLimit->check(hash('sha256', $ip), 'org_apply', 5, 3600)) {
            return $this->backToOrgForm($res, $b,
                'Too many applications have been started from this connection. Try again in an hour.');
        }

        $r = \AfricaGates\Services\PartnerOrg::registerPartner($b);
        if (!$r['ok']) return $this->backToOrgForm($res, $b, (string) $r['message'],
            (string) ($r['field'] ?? ''));

        $user = $r['user'];
        if (!$user) {
            return $this->backToOrgForm($res, $b,
                'The account was created but could not be signed in. Try signing in at /account/login.');
        }
        (new \AfricaGates\Services\OrgAuth($this->rateLimit))->signIn($user);

        // Straight to the dashboard, because what happens next is uploading certificates —
        // and an application without them cannot be reviewed at all.
        $_SESSION['org_flash_ok'] = 'Application received. Upload your CAC and SCUML certificates '
            . 'below — nothing can be reviewed until they are on file. We will be in touch either '
            . 'way, with a reason.';
        return $res->withHeader('Location', '/org')->withStatus(302);
    }

    // ── Email verification ────────────────────────────────────────────────────
    /** GET /account/verify — with ?token=… verifies + logs in; otherwise shows the notice. */
    public function verifyEmail(Request $req, Response $res): Response
    {
        $token = trim((string) ($req->getQueryParams()['token'] ?? ''));
        if ($token !== '') {
            $user = $this->accounts->verifyEmailToken($token);
            if ($user) {
                $this->accounts->startSession($user, $this->ip($req));
                \AfricaGates\Services\Account\Roles::proved('email');
                $_SESSION['flash_ok'] = 'Your email is verified — welcome to Africa GATES.';
                \AfricaGates\Services\WebhookService::dispatch('member.verified', [
                    'member_id'  => (int) $user->id,
                    'email_hash' => hash('sha256', strtolower((string) $user->email)),
                ]);
                $this->sendWelcome($req, $user);
                return $res->withHeader('Location', $this->nextTarget())->withStatus(302);
            }
            $_SESSION['flash_error'] = 'That verification link is invalid or has expired — request a fresh one below.';
        }
        return $this->view->render($res, 'pages/account/verify-notice.twig', [
            'auth_art' => $this->art(),
            'page_title' => 'Verify your email — Africa GATES', 'gates_page' => 'account', 'hide_chrome' => true,
            'email'  => $_SESSION['pending_verify_email'] ?? '',
            // Looped from the code, never typed onto the page: the link's life is decided
            // by `issueEmailVerification()`, and a second copy of it in prose is the shape
            // this repo has paid for repeatedly.
            'ttl_hours' => \AfricaGates\Services\UserAccountService::VERIFY_TTL_HOURS,
            'error'  => $this->flash('flash_error'), 'notice' => $this->flash('flash_notice'),
        ]);
    }

    /** POST /account/verify/resend — re-issue a verification link (rate-limited, no enumeration). */
    public function resendVerification(Request $req, Response $res): Response
    {
        $b = (array) $req->getParsedBody();
        $email = strtolower(trim((string) ($b['email'] ?? ($_SESSION['pending_verify_email'] ?? ''))));
        $ip    = $this->ip($req);

        // ── PER ADDRESS *AND* PER CONNECTION ─────────────────────────────────
        //
        // This was the only mail-sending endpoint in this controller counting one of the
        // two. Every sibling counts both — the reset request, the one-time code, and
        // registration since it gained a limit — and the half that was missing is the half
        // that matters for the abuse this endpoint actually offers: four messages per
        // address is a small number until one connection walks a list of ten thousand of
        // them, at which point nothing is counting the thing doing it.
        //
        // What that costs is not rows. It is outbound mail to addresses somebody else
        // chose, against the sending reputation the whole platform reaches people through.
        //
        // Twenty an hour per connection, against four per address: a household or an
        // office genuinely resending for several people must not meet this, and a list
        // being walked meets it on the fifth address. The refusal keeps the same
        // enumeration-safe sentence, because a limit that answers differently is a limit
        // that tells somebody which addresses are worth trying.
        if ($this->rateLimit && $ip !== ''
            && !$this->rateLimit->check(hash('sha256', $ip), 'verify_resend_ip', 20, 3600)) {
            $_SESSION['pending_verify_email'] = $email;
            $_SESSION['flash_notice'] = 'If that account still needs verifying, a new link is on the way.';
            return $res->withHeader('Location', '/account/verify')->withStatus(302);
        }

        if ($this->rateLimit && $email !== '' && !$this->rateLimit->check(hash('sha256', $email), 'verify_resend', 4, 3600)) {
            $_SESSION['flash_notice'] = 'If that account still needs verifying, a new link is on the way.';
            return $res->withHeader('Location', '/account/verify')->withStatus(302);
        }
        $user = $email !== '' ? $this->accounts->findByEmail($email) : null;
        $failed = false;
        if ($user && !$this->accounts->isVerified($user)) {
            $failed = !$this->sendVerification($req, (int) $user->id, $email, (string) $user->name);
        }
        $_SESSION['pending_verify_email'] = $email;
        // Keep the enumeration-safe phrasing, but never fake success when the
        // mailer itself reported a delivery failure.
        $_SESSION['flash_notice'] = $failed
            ? 'Our email service is having trouble right now — please try again in a few minutes.'
            : 'If that account still needs verifying, a new link is on the way.';
        return $res->withHeader('Location', '/account/verify')->withStatus(302);
    }

    /**
     * Send the email-verification link. Returns FALSE when delivery failed so
     * callers can tell the user the truth instead of "check your inbox" for a
     * message that never left the building.
     */
    private function sendVerification(Request $req, int $userId, string $email, string $name): bool
    {
        if (!$this->otp || !filter_var($email, FILTER_VALIDATE_EMAIL)) return false;
        $raw = $this->accounts->issueEmailVerification($userId, $email);
        if ($raw === null) return false;
        $base = \AfricaGates\Support\SiteUrl::base($req);
        $link = $base . '/account/verify?token=' . urlencode($raw);
        try {
            $r = \AfricaGates\Services\Mail\Emails::send($this->otp, $email, 'confirm', [
                'first_name'  => $name !== '' ? self::firstName($name) : 'there',
                'email'       => $email,
                'confirm_url' => $link,
                'hours'       => UserAccountService::VERIFY_TTL_HOURS,
                'site_url'    => $base,
            ]);
            return (bool) ($r['success'] ?? false);
        } catch (\Throwable $e) {
            return false;
        }
    }

    // ══════════════════════════════════════════════════════════════════════
    // FORGOTTEN PASSWORD
    //
    // The account already had a recovery route — the one-time code — and this does not
    // replace it. What it adds is the route somebody LOOKS for: a person who has
    // forgotten a password goes hunting for "forgot password", and being offered a
    // sign-in code instead reads as the site not having the thing they asked for.
    //
    // Every reply on this path is the same whether or not the address has an account.
    // Answering "no account uses that email" is a free membership check for anybody who
    // wants one, and this platform's members are named public figures.
    // ══════════════════════════════════════════════════════════════════════

    public function forgotForm(Request $req, Response $res): Response
    {
        if (!empty($_SESSION['user_id'])) return $res->withHeader('Location', '/account')->withStatus(302);
        $bag = \AfricaGates\Support\FormErrors::take('forgot');

        return $this->view->render($res, 'pages/account/forgot.twig', [
            'auth_art' => $this->art(),
            'errors' => $bag['errors'],
            'page_title' => 'Reset your password — Africa GATES', 'gates_page' => 'account',
            'hide_chrome' => true,
            'login_email' => (string) ($_SESSION['user_login_email'] ?? ''),
            // READ from the rule rather than typed into the page. A window stated on
            // the screen and separately in the code is two rules claiming to be one,
            // and the screen is the copy that goes stale silently.
            'otp_ttl_minutes' => UserAccountService::OTP_TTL_MINUTES,
            'error' => $this->flash('flash_error'), 'notice' => $this->flash('flash_notice'),
        ]);
    }

    public function forgotSubmit(Request $req, Response $res): Response
    {
        $b     = (array) $req->getParsedBody();
        $email = strtolower(trim((string) ($b['email'] ?? '')));
        // The same sentence for a bad address as for a good one: "that is not a valid
        // email" is fine, but it must not become the only case that differs.
        $sent  = 'If that email has an account, a reset link is on the way. It is valid once, for an hour.';

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $_SESSION['flash_error'] = 'Please enter a valid email.';
            \AfricaGates\Support\FormErrors::for('forgot')
                ->add('email', 'Please enter a valid email.')->flash();
            return $res->withHeader('Location', '/account/forgot')->withStatus(302);
        }
        $_SESSION['user_login_email'] = $email;

        $ip = $this->ip($req);
        if ($this->rateLimit && (!$this->rateLimit->check(hash('sha256', $ip), 'user_reset_ip', 6, 3600)
            || !$this->rateLimit->check(hash('sha256', $email), 'user_reset_email', 3, 3600))) {
            $_SESSION['flash_notice'] = $sent;
            return $res->withHeader('Location', '/account/forgot?sent=1')->withStatus(302);
        }

        $user = $this->accounts->findByEmail($email);
        if ($user && $this->otp) {
            $raw = $this->accounts->issuePasswordReset((int) $user->id, $email);
            if ($raw !== null) {
                $base = \AfricaGates\Support\SiteUrl::base($req);
                $link = $base . '/account/reset?token=' . urlencode($raw);
                $mins = UserAccountService::RESET_TTL_MINUTES;
                try {
                    \AfricaGates\Services\Mail\Emails::send($this->otp, (string) $user->email, 'reset', [
                        'reset_url' => $link,
                        // Said the way a person says it, from the constant that expires it.
                        'ttl'       => $mins % 60 === 0 ? ($mins === 60 ? 'an hour' : intdiv($mins, 60) . ' hours') : $mins . ' minutes',
                        'site_url'  => $base,
                    ]);
                } catch (\Throwable) {
                    // Deliberately swallowed: a mailer failure must not be reportable as a
                    // different outcome from "no such account", or the difference IS the
                    // enumeration oracle this whole path is shaped to avoid.
                }
            }
        }

        $_SESSION['flash_notice'] = $sent;
        return $res->withHeader('Location', '/account/forgot?sent=1')->withStatus(302);
    }

    /** GET /account/reset?token=… — the form, with the token still unspent. */
    public function resetForm(Request $req, Response $res): Response
    {
        $token = trim((string) ($req->getQueryParams()['token'] ?? ''));
        $user  = $token === '' ? null : $this->accounts->findByResetToken($token);

        $bag = \AfricaGates\Support\FormErrors::take('reset');

        return $this->view->render($res, 'pages/account/reset.twig', [
            'auth_art' => $this->art(),
            'errors' => $bag['errors'],
            'page_title' => 'Set a new password — Africa GATES', 'gates_page' => 'account',
            'hide_chrome' => true,
            // The token is only echoed back into the form when it is LIVE. A dead one is
            // answered with the "ask for another" screen rather than a password field that
            // cannot work — somebody typing into that field is being wasted.
            'token' => $user ? $token : '',
            'email' => $user ? (string) $user->email : '',
            'error' => $this->flash('flash_error'),
        ]);
    }

    public function resetSubmit(Request $req, Response $res): Response
    {
        $b     = (array) $req->getParsedBody();
        $token = trim((string) ($b['token'] ?? ''));
        $pw    = (string) ($b['password'] ?? '');

        if (strlen($pw) < 8) {
            $_SESSION['flash_error'] = 'Your new password must be at least 8 characters.';
            \AfricaGates\Support\FormErrors::for('reset')
                ->add('password', 'Your new password must be at least 8 characters.')->flash();
            return $res->withHeader('Location', '/account/reset?token=' . urlencode($token))->withStatus(302);
        }
        if ($this->rateLimit && !$this->rateLimit->check(hash('sha256', $this->ip($req)), 'user_reset_use', 10, 3600)) {
            $_SESSION['flash_error'] = 'Too many attempts. Please try again later.';
            return $res->withHeader('Location', '/account/forgot')->withStatus(302);
        }

        $user = $this->accounts->consumePasswordReset($token, $pw);
        if (!$user) {
            $_SESSION['flash_error'] = 'That link has expired or has already been used. Ask for a fresh one.';
            return $res->withHeader('Location', '/account/forgot')->withStatus(302);
        }

        // ── AND TELL THE OWNER IT HAPPENED ───────────────────────────────────
        //
        // The only email this flow used to send was the one ASKING, and it says "didn't ask
        // for this? ignore it — your password has not changed". So the message goes out
        // while nothing has happened, and nothing goes out at the moment something does.
        //
        // That is the wrong way round for the case this whole path exists to answer. If an
        // attacker is reading the inbox they can delete the request mail before the owner
        // sees it, and there is then no point at which the platform tells anybody their
        // account changed hands. A notice sent AFTER the change is the one message an
        // attacker cannot pre-empt by deleting the first, and for a victim who still has
        // their inbox it is the whole difference between noticing today and noticing when
        // something is missing.
        //
        // Sent before the redirect and swallowed on failure, exactly as the welcome mail
        // is: the password is already set and the person is already signed in, so a mailer
        // that is down must not turn a completed reset into an error about email.
        $this->notifyPasswordChanged($req, $user);

        // Signed in straight away. Making somebody who has just proved they own the inbox
        // AND chosen a password type it again is a step that protects nothing.
        $this->accounts->startSession($user, $this->ip($req));
        \AfricaGates\Services\Account\Roles::proved('email');
        $_SESSION['flash_ok'] = 'Your password is set. You are signed in.';
        return $res->withHeader('Location', $this->nextTarget())->withStatus(302);
    }

    /**
     * "Your password was changed" — the notice a takeover cannot delete in advance.
     *
     * Deliberately says what to DO rather than only what happened: a person reading "your
     * password changed" who did not change it needs the next step in the same breath, and
     * the next step is not another reset — the attacker would receive that link too. It is
     * to tell a human, so the address is the one on the page.
     *
     * It does not name the new password, the reset link, or anything that would make the
     * message itself worth intercepting, and it states the time so somebody can tell this
     * change from one they made last week.
     */
    private function notifyPasswordChanged(Request $req, object $user): void
    {
        if (!$this->otp) return;

        $esc     = static fn ($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        $base    = \AfricaGates\Support\SiteUrl::base($req);
        $support = \AfricaGates\Services\Notifier::supportEmail();
        $when    = Carbon::now()->format('j F Y \a\t H:i') . ' UTC';

        $html = '<p>Hello <strong>' . $esc($user->name) . '</strong>,</p>'
            . '<p>The password on your Africa GATES account was changed on <strong>'
            . $esc($when) . '</strong>, and any sign-in codes that were outstanding have '
            . 'been cancelled.</p>'
            . '<p>If that was you, there is nothing to do.</p>'
            . '<p><strong>If it was not</strong>, somebody else may have access to this '
            . 'inbox — so do not simply request another password link, because it would be '
            . 'sent here too. Write to <a href="mailto:' . $esc($support) . '">'
            . $esc($support) . '</a> and we will secure the account with you.</p>'
            . '<p style="font-size:13px;color:#92a6a7">Signed in at '
            . $esc($base) . '/account</p>';

        try {
            $this->otp->sendBranded(
                (string) $user->email,
                'Your Africa GATES password was changed',
                $html,
                "The password on your Africa GATES account was changed on {$when}, and any "
                . "outstanding sign-in codes have been cancelled.\n\nIf that was not you, "
                . "somebody else may be reading this inbox — do not request another password "
                . "link, it would come here too. Write to {$support} instead.",
                'Accounts'
            );
        } catch (\Throwable) {
            // The password is already set and they are already signed in. A mailer that is
            // down must not turn a completed reset into an error about email.
        }
    }

    // ══════════════════════════════════════════════════════════════════════
    // PASSKEYS
    //
    // JSON on both sides, because the browser half is a WebAuthn ceremony rather than a
    // form post. CSRF still applies — CsrfMiddleware reads `X-CSRF-Token` — and these
    // routes are POST for that reason: a GET options endpoint is one a mail scanner or a
    // prefetch can spend, and a spent challenge is a ceremony that fails for somebody who
    // did nothing wrong.
    // ══════════════════════════════════════════════════════════════════════

    /** @param array<string,mixed> $p */
    private function json(Response $res, array $p, int $code = 200): Response
    {
        $res->getBody()->write((string) json_encode($p));
        return $res->withHeader('Content-Type', 'application/json')
                   ->withHeader('Cache-Control', 'no-store')->withStatus($code);
    }

    /** POST /account/passkeys/options — options for enrolling this device. */
    public function passkeyCreateOptions(Request $req, Response $res): Response
    {
        if (!\AfricaGates\Services\Passkeys::available()) {
            return $this->json($res, ['error' => 'Passkeys are not available on this site yet.'], 503);
        }
        $user = $this->accounts->findById((int) ($_SESSION['user_id'] ?? 0));
        if (!$user) return $this->json($res, ['error' => 'Please sign in again.'], 401);

        return $this->json($res, ['options' => json_decode(
            \AfricaGates\Services\Passkeys::creationOptions($user), true)]);
    }

    /** POST /account/passkeys — store the credential the device just made. */
    public function passkeyRegister(Request $req, Response $res): Response
    {
        if (!\AfricaGates\Services\Passkeys::available()) {
            return $this->json($res, ['error' => 'Passkeys are not available on this site yet.'], 503);
        }
        $user = $this->accounts->findById((int) ($_SESSION['user_id'] ?? 0));
        if (!$user) return $this->json($res, ['error' => 'Please sign in again.'], 401);

        $b = (array) $req->getParsedBody();
        $r = \AfricaGates\Services\Passkeys::register(
            $user,
            (string) ($b['credential'] ?? ''),
            (string) ($b['label'] ?? ''));

        return ($r['ok'] ?? false)
            ? $this->json($res, ['ok' => true])
            : $this->json($res, ['error' => $r['error'] ?? 'That did not work.'], 400);
    }

    /** POST /account/passkeys/{id}/delete */
    public function passkeyForget(Request $req, Response $res, array $args = []): Response
    {
        $userId = (int) ($_SESSION['user_id'] ?? 0);
        // Scoped to the owner inside the service too — a row id in a form is a claim,
        // not a right — but say so here as well, because this is the call site somebody
        // reads when they add the next one.
        $gone = \AfricaGates\Services\Passkeys::forget($userId, (int) ($args['id'] ?? 0));
        $_SESSION[$gone ? 'flash_ok' : 'flash_error'] = $gone
            ? 'That passkey has been removed. The device can no longer sign in.'
            : 'That passkey is already gone.';
        return $res->withHeader('Location', '/account?tab=security#me-security')->withStatus(302);
    }

    /** POST /account/login/passkey/options — a sign-in ceremony, nothing typed. */
    public function passkeyLoginOptions(Request $req, Response $res): Response
    {
        if (!\AfricaGates\Services\Passkeys::available()) {
            return $this->json($res, ['error' => 'Passkeys are not available on this site yet.'], 503);
        }
        return $this->json($res, ['options' => json_decode(
            \AfricaGates\Services\Passkeys::requestOptions(), true)]);
    }

    /** POST /account/login/passkey — verify the assertion and start the session. */
    public function passkeyLogin(Request $req, Response $res): Response
    {
        if (!\AfricaGates\Services\Passkeys::available()) {
            return $this->json($res, ['error' => 'Passkeys are not available on this site yet.'], 503);
        }
        $ip = $this->ip($req);
        if ($this->rateLimit && $ip !== '' && !$this->rateLimit->check(hash('sha256', $ip), 'user_passkey_ip', 20, 3600)) {
            return $this->json($res, ['error' => 'Too many attempts. Please try again later.'], 429);
        }

        $b    = (array) $req->getParsedBody();
        $user = \AfricaGates\Services\Passkeys::verifyAssertion((string) ($b['credential'] ?? ''));
        if (!$user) {
            return $this->json($res, ['error' => 'That passkey was not recognised. Try your email instead.'], 401);
        }

        // A passkey proves possession of a device this account enrolled while signed in,
        // which is at least as strong as clicking a link in the inbox. So it satisfies
        // email verification for the same reason a one-time code does.
        if (!$this->accounts->isVerified($user)) $this->accounts->markVerified((int) $user->id);

        $this->accounts->startSession($user, $ip);
        \AfricaGates\Services\Account\Roles::proved('passkey');
        return $this->json($res, ['ok' => true, 'next' => $this->nextTarget()]);
    }

    // ── Login (password) ────────────────────────────────────────────────────
    public function loginForm(Request $req, Response $res): Response
    {
        // Already signed in: go where asked, but a GET never opens a console — that is the
        // account menu's POST (/account/switch), or the console's own "Continue as" button.
        if (!empty($_SESSION['user_id'])) {
            // An old console, panel or organisation sign-in link forwards here with `next`; the
            // page they were going to is where they go, and its own gate opens the role.
            $asked = $this->safeNext($req->getQueryParams()['next'] ?? null);
            return $res->withHeader('Location', $asked ?? $this->nextTarget(false))->withStatus(302);
        }
        // Remember where the visitor was headed (e.g. a gate redirected them here)
        // so every sign-in path — password, code, or email verify — can return them.
        $next = $this->safeNext($req->getQueryParams()['next'] ?? null);
        // Not on a prefetch: hovering another sign-in link must not change where this one returns.
        if ($next !== null && !\AfricaGates\Support\Speculative::is($req)) $_SESSION['login_next'] = $next;
        $q = $req->getQueryParams();
        $channels = $this->phoneChannels();
        $phoneOk  = $channels['sms'] || $channels['whatsapp'];
        // Which tab: what was asked for, else what the last request used, else the DC's own
        // default (Phone) — but never a phone tab with no wire behind it.
        $via = (string) ($q['via'] ?? ($_SESSION['user_login_via'] ?? ($phoneOk ? 'phone' : 'email')));
        if ($via !== 'phone' || !$phoneOk) $via = 'email';

        $sent = ($q['sent'] ?? null) !== null;
        $loginEmail = (string) ($_SESSION['user_login_email'] ?? '');
        $loginPhone = (string) ($_SESSION['user_login_phone'] ?? '');
        $codeVia    = (string) ($_SESSION['user_login_via'] ?? 'email') === 'phone' && $loginPhone !== '' ? 'phone' : 'email';
        $remembered = $codeVia === 'phone' ? $loginPhone : $loginEmail;
        $resendIn   = $remembered !== '' ? $this->resendIn($this->liveCode(UserAccountService::identityHash($codeVia, $remembered))) : 0;

        $bag = \AfricaGates\Support\FormErrors::take('login');
        return $this->view->render($res, 'pages/account/login.twig', [
            'page_title' => $sent ? 'Enter the code — Africa GATES' : 'Sign in or join — Africa GATES',
            'gates_page' => 'account', 'hide_chrome' => true,
            'sent'  => $sent,
            'via'   => $via,
            // The password door is kept — members made one before this flow existed, and a
            // passkey and a reset link hang off it — but it is a step away, not the screen:
            // the design is passwordless.
            'with_password' => ($q['with'] ?? '') === 'password',
            // READ, never flashed: {@see otpVerify} falls back to these keys, so consuming
            // them here would make the screen that shows the address the thing that stops
            // the address being usable.
            'login_email'   => $loginEmail,
            'login_phone'   => $loginPhone,
            'login_country' => (string) ($_SESSION['user_login_country'] ?? 'NG'),
            'code_via'      => $codeVia,
            'phone_channels'=> $channels,
            'countries'     => \AfricaGates\Support\Phone::dialCodes(),
            'resend_in'     => $resendIn,
            'errors'        => $bag['errors'],
            // READ from the rule rather than typed into the page. A window stated on
            // the screen and separately in the code is two rules claiming to be one,
            // and the screen is the copy that goes stale silently.
            'otp_ttl_minutes' => UserAccountService::OTP_TTL_MINUTES,
            'max_tries'       => self::MAX_OTP_ATTEMPTS,
            // The server half. The browser half is asked in the page, because a server
            // that can verify a ceremony no browser here can run is still nothing to offer.
            'passkeys_available' => \AfricaGates\Services\Passkeys::available(),
            'auth_art' => $this->art(),
            'error' => $this->flash('flash_error'), 'notice' => $this->flash('flash_notice'),
        ]);
    }

    public function loginSubmit(Request $req, Response $res): Response
    {
        $b = (array) $req->getParsedBody();
        $ip = $this->ip($req);
        if ($this->rateLimit && $ip !== '' && !$this->rateLimit->check(hash('sha256', $ip), 'user_login_ip', 12, 3600)) {
            $_SESSION['flash_error'] = 'Too many attempts. Please try again later.';
            return $res->withHeader('Location', '/account/login')->withStatus(302);
        }
        $email = strtolower(trim((string) ($b['email'] ?? '')));
        $pw    = (string) ($b['password'] ?? '');
        // Kept so the form comes back filled in. Whatever was typed, account or
        // not — this reveals nothing that was not typed into this browser.
        if ($email !== '') $_SESSION['user_login_email'] = $email;

        // ── AND PER ACCOUNT, WHICH THIS SIDE DID NOT HAVE ────────────────────
        //
        // The limit above is per IP. That stops one attacker from one address and does
        // nothing about the case it is easiest to buy: many addresses grinding ONE account.
        // The organisation sign-in has had both halves since it shipped — an IP throttle and
        // a per-account lockout — and these accounts hold voting points, a purchase history
        // and somebody's phone number.
        //
        // Per EMAIL and not a lock on the row, deliberately. A lock is a denial of service
        // an attacker can trigger at will, which is the reasoning `OrgAuth::attempt()`
        // already spells out for putting its IP check first; a throttle expires on its own.
        // The mechanism and the precedent are both already here — `otpRequest()` below
        // throttles `user_otp_email` at three an hour.
        //
        // Ten an hour, above the twelve per IP on purpose: somebody who genuinely cannot
        // remember which password they used should meet the per-IP wall, not this one. And
        // the one-time code is a separately throttled route, so even a grind that empties
        // this bucket does not leave the real owner locked out of their own account.
        //
        // The message is the SAME sentence a wrong password gets. Saying "too many attempts
        // for this account" would confirm the account exists, which is the oracle the single
        // message below exists to close.
        if ($this->rateLimit && $email !== ''
            && !$this->rateLimit->check(hash('sha256', $email), 'user_login_email', 10, 3600)) {
            $_SESSION['flash_error'] = 'That email and password do not match. Try again, or sign in with a one-time code instead.';
            return $res->withHeader('Location', '/account/login')->withStatus(302);
        }
        // The password field is deliberately not `required`, because the one-time
        // code beside it is a first-class route rather than a fallback. So an empty
        // password reaches here as a normal submission, and "that email and password
        // do not match" would be an answer to a question nobody asked — there was no
        // password to match. Say what happened and point at the button that works.
        if ($pw === '') {
            $_SESSION['flash_error'] = 'Enter your password, or use “Email me a one-time code” to sign in without one.';
            return $res->withHeader('Location', '/account/login')->withStatus(302);
        }
        $user = $this->accounts->attemptLogin($email, $pw);
        if (!$user) {
            // ONE message for a wrong password and for an address with no account.
            // Telling them apart is an account-enumeration oracle.
            $_SESSION['flash_error'] = 'That email and password do not match. Try again, or sign in with a one-time code instead.';
            return $res->withHeader('Location', '/account/login')->withStatus(302);
        }
        // Unverified accounts must confirm their email first. (A one-time sign-in
        // code — /account/login/otp — proves email ownership and verifies them.)
        if (!$this->accounts->isVerified($user)) {
            $delivered = $this->sendVerification($req, (int) $user->id, (string) $user->email, (string) $user->name);
            $_SESSION['pending_verify_email'] = (string) $user->email;
            $_SESSION['flash_notice'] = $delivered
                ? 'Please confirm your email first — we just sent you a fresh link.'
                : 'Please confirm your email first — but our email service is having trouble right now. Try "Resend link" in a minute.';
            return $res->withHeader('Location', '/account/verify')->withStatus(302);
        }
        $this->accounts->startSession($user, $ip);
        \AfricaGates\Services\Account\Roles::proved('password');
        return $res->withHeader('Location', $this->nextTarget())->withStatus(302);
    }

    // ══════════════════════════════════════════════════════════════════════
    // SIGN IN OR JOIN — ONE CODE, BY EMAIL OR BY PHONE (SignIn.dc.html, Phase 8)
    //
    // The design is passwordless: "Send me a code", then the six digits, then — for somebody
    // new — their name and their interests. So a code is minted for ANY address or number,
    // not only for one that has an account: a `user_login` code for an account that exists,
    // a `user_join` code for an identity nobody holds yet. That is also the better answer to
    // enumeration than the one it replaces — the request is told one sentence either way, and
    // which kind of code was sent is learned only by the person who received it.
    //
    // ── WHAT EACH CHANNEL IS SENT THROUGH, AND WHAT IS NOT OFFERED ────────────────
    //
    // Email through OtpService, as every member mail. A text through SmsService's SMS
    // gateways (Africa's Talking, Termii, Twilio — first configured wins) and WhatsApp
    // through its WhatsApp transport (Meta Cloud API, then Twilio). Each is offered on the
    // screen only while `SmsService::boot()` says it is configured, so a channel nobody has
    // set up is never a button that does nothing. "Call me with it" — a voice call reading
    // the code — has NO transport in this codebase (SmsService integrates no voice API), so
    // it is not drawn; docs/handoff/PHASE-8.md records it as blocked rather than faked.
    //
    // A phone code is sent with `deliver()` directly and never through the retry queue:
    // a queued retry stores the message body — the code — in clear in a jobs table, and a
    // code that arrives ten minutes late is a code for a screen the person has left.
    // ══════════════════════════════════════════════════════════════════════

    /** The channels a code can reach a phone by, right now. */
    private function phoneChannels(): array
    {
        try { $sms = \AfricaGates\Services\SmsService::boot(); }
        catch (\Throwable) { return ['sms' => false, 'whatsapp' => false]; }
        return ['sms' => $sms->smsConfigured(), 'whatsapp' => $sms->whatsappConfigured()];
    }

    /** The newest live code filed under an identity hash, of either purpose. */
    private function liveCode(string $hash): ?object
    {
        $row = DB::table('gates_otp_tokens')->where('email_hash', $hash)
            ->whereIn('purpose', [UserAccountService::LOGIN_PURPOSE, UserAccountService::JOIN_PURPOSE])
            ->where('is_used', 0)->where('expires_at', '>', Carbon::now()->toDateTimeString())
            ->orderByDesc('id')->first();
        return $row ?: null;
    }

    /** Seconds until the same channel may send again (0 = now). Read by the code screen. */
    private function resendIn(?object $tok): int
    {
        if (!$tok || empty($tok->created_at)) return 0;
        $age = Carbon::now()->getTimestamp() - Carbon::parse((string) $tok->created_at)->getTimestamp();
        return max(0, UserAccountService::RESEND_AFTER_SECONDS - $age);
    }

    /**
     * The identity a request is about: ['via' => 'email'|'phone', 'value' => …, 'country' => …]
     * or ['error' => …]. A phone is resolved to E.164 by Support\Phone against the chosen
     * country, the one normaliser every messaging path here uses.
     */
    private function identityFrom(array $b): array
    {
        if ((string) ($b['via'] ?? '') === 'phone') {
            $country = strtoupper(preg_replace('/[^A-Za-z]/', '', (string) ($b['country'] ?? 'NG')) ?: 'NG');
            $raw = (string) ($b['phone'] ?? '');
            $e164 = \AfricaGates\Support\Phone::normalize($raw, $country);
            if ($e164 === null) {
                return ['error' => 'Enter the number your phone uses, with its country.', 'field' => 'phone',
                        'via' => 'phone', 'country' => $country, 'raw' => $raw];
            }
            return ['via' => 'phone', 'value' => $e164, 'country' => $country];
        }
        $email = strtolower(trim((string) ($b['email'] ?? '')));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return ['error' => 'Please enter a valid email.', 'field' => 'email', 'via' => 'email', 'raw' => $email];
        }
        return ['via' => 'email', 'value' => $email];
    }

    /** Remember the identity the code screen is about, for the next GET. */
    private function remember(array $id): void
    {
        $_SESSION['user_login_via'] = $id['via'];
        if ($id['via'] === 'phone') {
            $_SESSION['user_login_phone']   = $id['value'];
            $_SESSION['user_login_country'] = $id['country'] ?? 'NG';
        } else {
            $_SESSION['user_login_email'] = $id['value'];
        }
    }

    public function otpRequest(Request $req, Response $res): Response
    {
        $b  = (array) $req->getParsedBody();
        $id = $this->identityFrom($b);
        if (isset($id['error'])) {
            $_SESSION['flash_error'] = $id['error'];
            \AfricaGates\Support\FormErrors::for('login')->add((string) $id['field'], $id['error'])->flash();
            return $res->withHeader('Location', '/account/login' . ($id['via'] === 'phone' ? '?via=phone' : '?via=email'))->withStatus(302);
        }
        $via   = $id['via'];
        $value = $id['value'];
        $hash  = UserAccountService::identityHash($via, $value);
        $this->remember($id);

        // Which wire. A phone asks for a text unless it asked for WhatsApp; a channel that is
        // not configured falls to the one that is, and neither is a refusal said plainly —
        // the tab that leads here is only drawn when one exists, so this is the stale-form case.
        $channel = 'email';
        if ($via === 'phone') {
            $ch = $this->phoneChannels();
            $want = (string) ($b['channel'] ?? 'sms') === 'whatsapp' ? 'whatsapp' : 'sms';
            $channel = $ch[$want] ? $want : ($ch['sms'] ? 'sms' : ($ch['whatsapp'] ? 'whatsapp' : ''));
            if ($channel === '') {
                $_SESSION['flash_error'] = 'Codes by phone are not available right now. Use your email instead.';
                return $res->withHeader('Location', '/account/login?via=email')->withStatus(302);
            }
        }

        $sentNotice = $via === 'phone'
            ? 'A 6-digit code is on the way to that number.'
            : 'A 6-digit code is on the way to that address.';

        // Both limits, per connection AND per identity, before anything is sent — what a
        // free code-sender costs is not rows, it is mail to addresses and texts to numbers
        // somebody else chose (and a text costs money per message: the shape SMS pumping
        // fraud lives on). The refusal is the same sentence as success, so a limit cannot be
        // used to learn which identities are worth trying.
        $ip = $this->ip($req);
        if ($this->rateLimit && (!$this->rateLimit->check(hash('sha256', $ip), 'user_otp_ip', 5, 3600)
            || !$this->rateLimit->check($hash, $via === 'phone' ? 'user_otp_phone' : 'user_otp_email', 3, 3600))) {
            $_SESSION['flash_notice'] = $sentNotice;
            return $res->withHeader('Location', '/account/login?sent=1')->withStatus(302);
        }

        // The resend clock. A second press inside it must not cancel the code that is on its
        // way — that is the commonest way somebody ends up typing a correct code into a
        // screen that refuses it. The WhatsApp fallback is exempt: it is offered beside the
        // countdown precisely because the first wire did not arrive (the per-number limit
        // above still bounds it).
        $live = $this->liveCode($hash);
        if ($channel !== 'whatsapp' && $this->resendIn($live) > 0) {
            $_SESSION['flash_notice'] = $sentNotice;
            return $res->withHeader('Location', '/account/login?sent=1')->withStatus(302);
        }

        if ($via === 'email') {
            $user = $this->accounts->findByEmail($value);
            if (!$user && \AfricaGates\Support\DisposableEmail::isDisposable($value)) {
                // Said at the request, not at the end of the profile step: a code sent to an
                // inbox the join will then refuse is a code nobody could use.
                $_SESSION['flash_error'] = 'Please use a permanent email address — disposable inboxes are not accepted.';
                \AfricaGates\Support\FormErrors::for('login')->add('email', (string) $_SESSION['flash_error'])->flash();
                return $res->withHeader('Location', '/account/login?via=email')->withStatus(302);
            }
            $shared = false;
        } else {
            $p = $this->accounts->byPhone($value);
            $user = $p['user'];
            $shared = $p['shared'];
        }

        // A sign-in code for an account; a join code for an identity nobody holds. A number on
        // two accounts is filed as a sign-in with no account, and the verifier says why once
        // the code is proved.
        $purpose = ($user || $shared) ? UserAccountService::LOGIN_PURPOSE : UserAccountService::JOIN_PURPOSE;
        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        DB::table('gates_otp_tokens')->where('email_hash', $hash)
            ->whereIn('purpose', [UserAccountService::LOGIN_PURPOSE, UserAccountService::JOIN_PURPOSE])
            ->where('is_used', 0)->update(['is_used' => 1]);
        DB::table('gates_otp_tokens')->insert([
            'email_hash' => $hash, 'token_hash' => hash('sha256', $code), 'purpose' => $purpose,
            'nominee_id' => $user ? (int) $user->id : 0, 'award_id' => 0, 'attempts' => 0, 'is_used' => 0,
            'expires_at' => Carbon::now()->addMinutes(UserAccountService::OTP_TTL_MINUTES)->toDateTimeString(),
            'created_at' => Carbon::now()->toDateTimeString(),
        ]);

        $ttl = UserAccountService::OTP_TTL_MINUTES;
        $sendFailed = false;
        if ($channel === 'email') {
            if ($this->otp) {
                try {
                    $r = \AfricaGates\Services\Mail\Emails::send($this->otp, $value, 'otp', [
                        'code'        => $code,
                        'minutes'     => $ttl,
                        'valid_until' => \AfricaGates\Support\DisplayTime::showZoned(Carbon::now()->addMinutes($ttl), 'H:i'),
                        'site_url'    => \AfricaGates\Support\SiteUrl::base($req),
                    ]);
                    $sendFailed = !($r['success'] ?? false);
                } catch (\Throwable) { $sendFailed = true; }
            } else {
                $sendFailed = true;
            }
        } else {
            $body = "Your Africa GATES code is {$code}. It expires in {$ttl} minutes. Do not share it with anybody.";
            try {
                // A login code is something this person asked for, so an opt-out from event
                // texts must not lock them out of their own account (SmsService::sendSms()).
                \AfricaGates\Services\SmsService::boot()->deliver($channel, $value, $body, 'member_login');
            } catch (\Throwable) { $sendFailed = true; }
        }

        if ($sendFailed) {
            // Not "a code is on the way" for a message that never left. The sentence does not
            // branch on the account (see OneTimeCodeScreenTest): "if you have one" helps the
            // owner and says nothing about anybody else.
            $_SESSION['flash_error'] = $channel === 'email'
                ? 'We could not send your sign-in code — our email service is having trouble. Try again in a few minutes, or sign in with your password if you have one.'
                : 'We could not send a code to that number just now. Try again in a few minutes, or use your email.';
            return $res->withHeader('Location', '/account/login' . ($via === 'phone' ? '?via=phone' : ''))->withStatus(302);
        }

        $_SESSION['flash_notice'] = $sentNotice;
        return $res->withHeader('Location', '/account/login?sent=1')->withStatus(302);
    }

    public function otpVerify(Request $req, Response $res): Response
    {
        $b = (array) $req->getParsedBody();
        // The identity travels WITH the code, from the form. A session that has rolled over
        // (a code requested on a laptop and read on a phone) still verifies, and a screen
        // with nothing remembered asks for the address rather than posting an empty one.
        if ((string) ($b['via'] ?? '') === 'phone') {
            $via = 'phone';
            $value = \AfricaGates\Support\Phone::normalize((string) ($b['phone'] ?? ($_SESSION['user_login_phone'] ?? '')),
                (string) ($b['country'] ?? ($_SESSION['user_login_country'] ?? 'NG'))) ?? '';
        } else {
            $via = 'email';
            $value = strtolower(trim((string) ($b['email'] ?? ($_SESSION['user_login_email'] ?? ''))));
        }
        $code  = trim((string) ($b['otp'] ?? ''));
        if (!preg_match('/^\d{6}$/', $code)) {
            $_SESSION['flash_error'] = 'Code must be 6 digits.';
            return $res->withHeader('Location', '/account/login?sent=1')->withStatus(302);
        }
        if ($this->rateLimit && !$this->rateLimit->check(hash('sha256', $this->ip($req)), 'user_otp_verify', 10, 3600)) {
            $_SESSION['flash_error'] = 'Too many attempts. Please try again later.';
            return $res->withHeader('Location', '/account/login?sent=1')->withStatus(302);
        }
        $tok = $value === '' ? null : $this->liveCode(UserAccountService::identityHash($via, $value));
        if (!$tok) {
            $_SESSION['flash_error'] = 'Invalid or expired code. Request a new one.';
            return $res->withHeader('Location', '/account/login?sent=1')->withStatus(302);
        }
        // COUNT THE GUESS AND CAP IT IN ONE STATEMENT (Support\OtpAttempt — CLAUDE.md, "A cap
        // fixed on one door and left standing on three"). Reading `attempts` and comparing the
        // value read lets concurrent guesses all believe they are the first.
        //
        // This branch reads as unreachable and is not: the wrong-guess path below spends the
        // code as soon as the budget runs out, so a SEQUENTIAL sixth guess finds no live token
        // at all. What reaches here is a guess that arrives while the budget is already gone
        // and the burn has not landed — the concurrency the clause exists for. Do not delete it.
        if (!OtpAttempt::claim((int) $tok->id, self::MAX_OTP_ATTEMPTS)) {
            DB::table('gates_otp_tokens')->where('id', $tok->id)->update(['is_used' => 1]);
            $_SESSION['flash_error'] = 'Too many attempts. Request a new code.';
            return $res->withHeader('Location', '/account/login?sent=1')->withStatus(302);
        }
        if (!hash_equals((string) $tok->token_hash, hash('sha256', $code))) {
            // COUNT DOWN OUT LOUD. The five-guess cap stated nowhere until it fired arrives
            // only as its own punishment. It widens an oracle that already existed and that
            // the platform accepts (member existence is discoverable through registration);
            // if that position changes, this countdown has to change with it.
            $left = max(0, self::MAX_OTP_ATTEMPTS - (int) DB::table('gates_otp_tokens')->where('id', $tok->id)->value('attempts'));
            if ($left === 0) {
                DB::table('gates_otp_tokens')->where('id', $tok->id)->update(['is_used' => 1]);
                $_SESSION['flash_error'] = 'That was the last try on that code. Ask for a new one.';
            } else {
                $_SESSION['flash_error'] = 'That code is not right. '
                    . ($left === 1 ? 'One try left' : $left . ' tries left') . ' before we cancel it.';
            }
            return $res->withHeader('Location', '/account/login?sent=1')->withStatus(302);
        }
        // Spent by a guarded update: two presses of the same code must not both go on.
        if (DB::table('gates_otp_tokens')->where('id', $tok->id)->where('is_used', 0)->update(['is_used' => 1]) !== 1) {
            $_SESSION['flash_error'] = 'Invalid or expired code. Request a new one.';
            return $res->withHeader('Location', '/account/login?sent=1')->withStatus(302);
        }

        // ── A CODE FOR SOMEBODY NEW: on to "Tell us about you" ──────────────────
        if ((string) $tok->purpose === UserAccountService::JOIN_PURPOSE) {
            // An account may have been made for this identity since the code was sent (the
            // same person in another tab). Then this is a sign-in after all.
            $existing = $via === 'email' ? $this->accounts->findByEmail($value) : $this->accounts->byPhone($value)['user'];
            if (!$existing) {
                $_SESSION['join_identity'] = ['via' => $via, 'value' => $value, 'at' => time()];
                return $res->withHeader('Location', '/account/register?as=individual')->withStatus(302);
            }
            $user = $existing;
        } elseif ($via === 'email') {
            $user = $this->accounts->findByEmail($value);
        } else {
            $user = (int) $tok->nominee_id > 0 ? $this->accounts->findById((int) $tok->nominee_id) : null;
            if (!$user) {
                // Proved the handset, and the handset is on more than one account. Said only
                // now, to the person holding the phone.
                $_SESSION['flash_error'] = 'That number is on more than one account. Sign in with your email instead.';
                return $res->withHeader('Location', '/account/login?via=email')->withStatus(302);
            }
        }

        if (!$user || !$this->accounts->canSignIn($user)) {
            $_SESSION['flash_error'] = 'No active account for that email. Create one first.';
            return $res->withHeader('Location', '/account/register')->withStatus(302);
        }
        // An emailed code proves the inbox, so it verifies the address. A texted one proves
        // the handset and says nothing about the inbox.
        if ($via === 'email' && !$this->accounts->isVerified($user)) {
            $this->accounts->markVerified((int) $user->id);
            \AfricaGates\Services\WebhookService::dispatch('member.verified', [
                'member_id'  => (int) $user->id,
                'email_hash' => hash('sha256', strtolower((string) $user->email)),
            ]);
            $this->sendWelcome($req, $user);
        }
        unset($_SESSION['user_login_email'], $_SESSION['user_login_phone'], $_SESSION['user_login_via'], $_SESSION['user_login_country']);
        $this->accounts->startSession($user, $this->ip($req));
        // How it was proved decides which consoles open without asking again (Account\Roles).
        \AfricaGates\Services\Account\Roles::proved($via === 'phone' ? 'phone' : 'email');
        // A code proves the inbox or the phone and nothing more, so an automatic withdrawal
        // to an account this member has never been paid at waits for a person after one
        // (WalletRisk::takeover()).
        \AfricaGates\Services\UserAccountService::markCodeSignIn((int) $user->id);
        return $res->withHeader('Location', $this->nextTarget())->withStatus(302);
    }

    // ── Dashboard ─────────────────────────────────────────────────────────────
    /**
     * POST /account/referral — mint this member's referral code.
     *
     * A deliberate action rather than something every account gets at signup: most members
     * will never refer anybody, and a table with a row per account is a table that says
     * nothing. Pressing the button is the signal.
     *
     * Idempotent — {@see ReferralService::codeFor} returns the existing code — so a
     * double-click or a refreshed POST cannot produce a second identity.
     */
    public function referral(Request $req, Response $res): Response
    {
        $id = (int) ($_SESSION['user_id'] ?? 0);
        if ($id < 1) {
            return $res->withHeader('Location', '/account/login')->withStatus(302);
        }

        \AfricaGates\Services\ReferralService::codeFor($id);

        // Back where it was asked from when that is an event page (its "Get my link"), else
        // the dashboard, anchored on the panel. Only an /events/ path: never an open redirect.
        $next = (string) (((array) $req->getParsedBody())['next'] ?? '');
        if (preg_match('~^/events/[A-Za-z0-9_-]+$~', $next)) {
            return $res->withHeader('Location', $next . '#h-earn')->withStatus(303);
        }
        return $res->withHeader('Location', '/account?tab=referral#me-referral')->withStatus(303);
    }

    /**
     * POST /account/payout — ask to be paid what the referrals earned.
     *
     * Before this the only route to somebody's own money was a support ticket: the panel
     * said "ask us to pay it out" and linked to /support.
     *
     * The bank details are captured here and stored ON THE REQUEST rather than on the
     * account, so every payment records where that money actually went — a single mutable
     * field on the profile would show only the latest details and silently misdescribe
     * every earlier transfer.
     *
     * Nothing is paid by this. It creates a request an admin settles against a real
     * transfer reference; see {@see \AfricaGates\Services\ReferralPayout}.
     */
    public function payout(Request $req, Response $res): Response
    {
        $id = (int) ($_SESSION['user_id'] ?? 0);
        if ($id < 1) {
            return $res->withHeader('Location', '/account/login')->withStatus(302);
        }

        // Retired: a referral withdrawal goes through the wallet (MemberWallet::withdraw), which
        // records the bank change, tells the member, keeps the bank code and runs the checks.
        // This posted straight to ReferralPayout::request() and did none of that. A page still
        // holding the old form is sent to the wallet, never to an unchecked request.
        return $res->withHeader('Location', '/account/wallet/withdraw?pocket=ref')->withStatus(303);
    }

    /**
     * POST /account/bank — save the member's payout bank details.
     *
     * A default for the withdraw form, not the record of a payment: each payout row keeps
     * its own snapshot, so changing these never restates where an earlier transfer went.
     */
    public function bank(Request $req, Response $res): Response
    {
        $id = (int) ($_SESSION['user_id'] ?? 0);
        if ($id < 1) {
            return $res->withHeader('Location', '/account/login')->withStatus(302);
        }

        $b = (array) $req->getParsedBody();
        $r = \AfricaGates\Services\ReferralPayout::saveBank(
            $id,
            (string) ($b['bank'] ?? ''),
            (string) ($b['account_name'] ?? ''),
            (string) ($b['account_number'] ?? '')
        );

        $_SESSION[$r['ok'] ? 'flash' : 'flash_error'] = $r['message'];

        return $res->withHeader('Location', '/account?tab=referral#me-referral')->withStatus(303);
    }

    public function dashboard(Request $req, Response $res): Response
    {
        $user = $this->accounts->current();
        if (!$user) return $res->withHeader('Location', '/account/login')->withStatus(302);
        // Activity aggregation (read-only): what this member has DONE on the
        // platform — votes, nominations, share links, community — plus the
        // onboarding checklist that always gives a fresh account a next step.
        $votes       = \AfricaGates\Services\MemberActivityService::votesFor((string) $user->email, 15);
        $nominations = \AfricaGates\Services\MemberActivityService::nominationsFor((string) $user->email, 15);
        $shareLinks  = \AfricaGates\Services\MemberActivityService::shareLinksFor((int) $user->id, 8);
        $communityC  = \AfricaGates\Services\MemberActivityService::communityCountsFor((string) $user->email);
        // Named rather than inlined, because the section rail counts them and the empty-state
        // check asks whether they are all empty — three call sites for one query each.
        $orders    = \AfricaGates\Services\MemberActivityService::ordersFor((string) $user->email, 10);
        $tickets   = \AfricaGates\Services\MemberActivityService::ticketsFor((string) $user->email, 10);
        $ledger    = PointsService::ledger((int) $user->id, 1);
        $bookmarks = $this->community ? $this->community->bookmarkedThreads((int) $user->id, 12) : [];

        $pa = \AfricaGates\Services\ReferralPayout::available((int) $user->id);
        $bal = PointsService::balance((int) $user->id);
        $alerts = (new \AfricaGates\Services\AlertService())->forMember((int) $user->id, (string) $user->email);

        // The community-return tab became a pocket of the Wallet; its address still lands.
        if (($req->getQueryParams()['tab'] ?? '') === 'return') {
            return $res->withHeader('Location', '/account/wallet')->withStatus(301);
        }
        $tab = \AfricaGates\Services\AccountRail::valid((string) ($req->getQueryParams()['tab'] ?? 'overview'));

        return $this->view->render($res, 'pages/account/dashboard.twig', $this->railFor($user, $tab) + [
            'page_title' => \AfricaGates\Services\AccountRail::title($tab) . ' — Africa GATES', 'gates_page' => 'account',
            'tab'            => $tab,
            'user'           => array_diff_key((array) $user, ['password_hash' => 1, 'last_login_ip' => 1]),
            'interests'      => \AfricaGates\Services\MemberInterests::of((int) $user->id),
            'interest_options' => \AfricaGates\Services\MemberInterests::options(),
            // Events this member leads (a member role since 29 Oct 2026): the way into /lead.
            // The profile and the roles this account holds, for the Profile tab and the overview
            // card (owner, 30 Oct 2026: "people need to be able to set up their profile").
            'profile_done'   => \AfricaGates\Services\MemberActivityService::completeness($user),
            'my_handle'      => \AfricaGates\Services\Social\Handles::forMember((int) $user->id),
            // The WhatsApp form's default and limit, from the one resolver (Social\WhatsApp).
            'wa_default'     => $tab === 'profile' ? \AfricaGates\Services\Social\WhatsApp::siteGreeting() : '',
            'wa_max'         => \AfricaGates\Services\Social\WhatsApp::MAX_GREETING,
            'my_stats'       => $tab === 'overview' ? \AfricaGates\Services\MemberActivityService::profileStats((string) $user->email) : null,
            'my_roles'       => $this->roles($user),
            'events_led'     => \AfricaGates\Services\EventPlan\Plan::ready() ? count(\AfricaGates\Services\EventPlan\Plan::leadEvents((int) $user->id)) : 0,
            'unread'         => count(array_filter($alerts, static fn ($x) => $x['unread'])),
            'points'         => $bal,
            'points_enabled' => PointsService::enabled(),
            'redeemable'     => PointsService::votesForPoints($bal),
            // The overview's balance card is the wallet's headline, from the same reader.
            'wallet'         => $tab === 'overview' ? \AfricaGates\Services\MemberWallet::summary((int) $user->id) : null,
            // Has this member ever done ANYTHING? It decides between the sections and a
            // first-run list of next steps — six empty panels is the worst possible welcome.
            'is_new'         => $ledger === [] && $orders === [] && $tickets === []
                             && $votes === [] && $nominations === [] && $shareLinks === [],
            'checklist'      => \AfricaGates\Services\MemberActivityService::checklist($user, $votes, $nominations, $communityC),
            // Nominees this member voted for who were promoted. Only ever non-empty for a
            // cycle CycleMaterialiser actually released, so it cannot congratulate anybody
            // on an award nobody has been told about.
            'backed_winners' => \AfricaGates\Services\MemberActivityService::backedWinners((string) $user->email),
            'my_votes'       => $votes,
            'my_nominations' => $nominations,
            'my_links'       => $shareLinks,
            // What they BOUGHT — so "has my order shipped" has an answer that is not a link
            // in an email.
            'my_orders'      => $orders,
            'my_tickets'     => $tickets,
            'my_challenges'  => \AfricaGates\Services\ChallengeService::minePublic((int) $user->id),
            'bookmarks'      => $bookmarks,
            // ── REFERRALS AND THE MONEY THEY EARNED (account-payout, MUST RESTORE) ──
            // `available()` answers both "can they" and "why not", so the page says the
            // reason instead of hiding the form with no explanation.
            'referral'       => \AfricaGates\Services\ReferralService::stats((int) $user->id),
            'referral_site'  => \AfricaGates\Support\SiteUrl::base($req),
            'payout_open'    => \AfricaGates\Services\ReferralPayout::openFor((int) $user->id),
            'payout_can'     => $pa['ok'],
            'payout_amount'  => $pa['amount'],
            'payout_fee'     => (int) ($pa['fee'] ?? 0),
            'payout_why'     => $pa['reason'],
            'payout_history' => \AfricaGates\Services\ReferralPayout::historyFor((int) $user->id, 8),
            'payout_bank'    => \AfricaGates\Services\ReferralPayout::bankFor((int) $user->id),
            // ── THE COMMUNITY RETURN (a nominee's wallet) ──
            // Read only on its own tab: it walks every claimed page's ledger and checks.
            // A stand vendor's stall, where a trader already looks (VendorAccount). Null for
            // everybody else, and the section is not drawn.
            'vendor'         => \AfricaGates\Services\VendorAccount::panel($user),
            // Security: both halves asked separately — the library on the server, the API in
            // the browser (asked in the page).
            'passkeys_available' => \AfricaGates\Services\Passkeys::available(),
            'passkeys'       => \AfricaGates\Services\Passkeys::listFor((int) $user->id),
            'verify_ttl_hours' => UserAccountService::VERIFY_TTL_HOURS,
            'name_pattern'   => UserAccountService::NAME_PATTERN,
            // The overview's invitation to advertise: only while the free trial is unused.
            'ad_trial'       => $tab === 'overview' && !\AfricaGates\Services\Ads\AdCampaigns::trialUsed((int) $user->id)
                ? ['views' => \AfricaGates\Services\Ads\AdRules::TRIAL_VIEWS, 'days' => \AfricaGates\Services\Ads\AdRules::TRIAL_DAYS] : null,
            // Whether a password is set, never the hash: the form asks for the current one
            // only when there is one to ask for.
            'has_password'   => !empty($user->password_hash),
        ]);
    }

    /**
     * POST /account/holiday/{slug}/dismiss — "not this year" for one greeting. A form that
     * posts and comes back without script; with it, holiday.js posts in the background and
     * asks for JSON, and the banner goes without a reload.
     */
    public function holidayDismiss(Request $req, Response $res, array $args): Response
    {
        $user = $this->accounts->current();
        if (!$user) return $res->withHeader('Location', '/account/login')->withStatus(302);
        $ok = \AfricaGates\Services\HolidayTheme::dismiss((int) $user->id, (string) ($args['slug'] ?? ''));
        if (str_contains($req->getHeaderLine('Accept'), 'application/json')) {
            $res->getBody()->write((string) json_encode(['ok' => $ok]));
            return $res->withHeader('Content-Type', 'application/json')->withStatus($ok ? 200 : 422);
        }
        $back = (string) parse_url($req->getHeaderLine('Referer'), PHP_URL_PATH);

        return $res->withHeader('Location', str_starts_with($back, '/account') ? $back : '/account')->withStatus(303);
    }

    /** POST /account/greetings — the member's own switch for every seasonal greeting. */
    public function greetingsSave(Request $req, Response $res): Response
    {
        $user = $this->accounts->current();
        if (!$user) return $res->withHeader('Location', '/account/login')->withStatus(302);
        $on = (string) (((array) $req->getParsedBody())['on'] ?? '0') === '1';
        $saved = \AfricaGates\Services\HolidayTheme::setGreetings((int) $user->id, $on);
        $_SESSION[$saved ? 'flash_ok' : 'flash_error'] = $saved
            ? ($on ? 'Seasonal greetings are on.' : 'Seasonal greetings are off. Nothing else changes.')
            : 'That could not be saved just now. Try again in a moment.';

        return $res->withHeader('Location', '/account?tab=settings#greetings')->withStatus(303);
    }

    /**
     * What the account frame needs on every account page: the sections with their numbers,
     * the one being drawn, and who is signed in (pages/account/_frame.twig).
     *
     * @return array<string,mixed>
     */
    /**
     * The roles this account holds or can ask for, each with where it stands and where it opens:
     * nominee (NomineeDetails), volunteer (Volunteers), event lead (EventPlan\Plan).
     *
     * @return list<array{key:string,label:string,state:string,tone:string,href:string,cta:string}>
     */
    private function roles(object $user): array
    {
        $out = [];
        foreach (\AfricaGates\Services\NomineeDetails::forUser((int) $user->id) as $d) {
            $left = count(array_filter(\AfricaGates\Services\NomineeDetails::checklist($d), static fn ($v) => !$v));
            $out[] = ['key' => 'nominee', 'd' => 'M6 4h12v4a6 6 0 0 1-12 0zM9 20h6M12 14v6M6 6H3v1a4 4 0 0 0 4 4M18 6h3v1a4 4 0 0 1-4 4', 'icon' => 'gold',
                      'pct' => (int) round(100 * (count(\AfricaGates\Services\NomineeDetails::STEPS) - $left) / count(\AfricaGates\Services\NomineeDetails::STEPS)),
                      'label' => 'Nominee' . ($d->category ? ': ' . $d->category : ''), 'state' => $left ? $left . ' ' . ($left === 1 ? 'step' : 'steps') . ' to finish' : 'Profile complete',
                      'tone' => $left ? 'warn' : 'ok', 'href' => \AfricaGates\Services\NomineeDetails::href($d), 'cta' => $left ? 'Finish' : 'Review'];
        }
        $v = \AfricaGates\Services\Volunteer\Volunteers::of((int) $user->id);
        $vs = $v ? (string) $v->status : '';
        $vol = match (true) {
            in_array($vs, ['active', 'paused'], true) => ['key' => 'volunteer', 'label' => 'Volunteer', 'state' => $vs === 'paused' ? 'On a break' : 'Active', 'tone' => 'ok', 'href' => '/volunteer', 'cta' => 'Open'],
            $vs === 'applicant' => ['key' => 'volunteer', 'label' => 'Volunteer', 'state' => 'Application being checked', 'tone' => 'info', 'href' => '/volunteer', 'cta' => 'See it'],
            default => ['key' => 'volunteer', 'label' => 'Volunteer', 'state' => 'Help on award nights and bring people to vote', 'tone' => 'mute', 'href' => '/volunteer/apply', 'cta' => 'Apply'],
        };
        $out[] = $vol + ['d' => 'M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2M9 11a4 4 0 1 0 0-8 4 4 0 0 0 0 8zM22 21v-2a4 4 0 0 0-3-3.9M16 3.1a4 4 0 0 1 0 7.8', 'icon' => 'green'];
        $led = \AfricaGates\Services\EventPlan\Plan::ready() ? count(\AfricaGates\Services\EventPlan\Plan::leadEvents((int) $user->id)) : 0;
        if ($led) $out[] = ['key' => 'lead', 'd' => 'M4 7h16v4a2 2 0 0 0 0 4v4H4v-4a2 2 0 0 0 0-4z', 'icon' => 'info', 'label' => 'Event lead', 'state' => $led . ' ' . ($led === 1 ? 'event' : 'events'), 'tone' => 'ok', 'href' => '/lead', 'cta' => 'Open'];
        return $out;
    }

    private function railFor(object $user, string $tab): array
    {
        $r = \AfricaGates\Services\AccountRail::countsFor($user, $this->community);

        return [
            'acc_tab'   => $tab,
            'rail'      => \AfricaGates\Services\AccountRail::tabs($tab, $r['counts'], $r['attention']),
            'rail_user' => ['id' => (int) $user->id, 'name' => (string) $user->name, 'email' => (string) $user->email],
            // Today's seasonal greeting, if any (HolidayTheme). The CDN's country is read
            // only when the member's phone does not already say where they are.
            'holiday'   => \AfricaGates\Services\HolidayTheme::forMember((int) $user->id, $_SERVER['HTTP_CF_IPCOUNTRY'] ?? null),
            'greetings_on' => \AfricaGates\Services\HolidayTheme::greetingsOn($user),
        ];
    }

    // ══════════════════════════════════════════════════════════════════════
    // THE ACCOUNT'S OWN PAGES (Phase 8) — each pushed from /account, each its own screen
    // ══════════════════════════════════════════════════════════════════════

    /**
     * GET /account/interests — "What do you care about?". With `?first=1` it is step 4 of
     * joining (SignIn.dc.html view=interests: the four bars, "Skip for now"); otherwise the
     * same choice reopened from the account page.
     */
    public function interests(Request $req, Response $res): Response
    {
        $user = $this->accounts->current();
        if (!$user) return $res->withHeader('Location', '/account/login')->withStatus(302);
        $first = ($req->getQueryParams()['first'] ?? '') === '1';

        return $this->view->render($res, 'pages/account/interests.twig', [
            'page_title' => 'What do you care about? — Africa GATES', 'gates_page' => 'account',
            'hide_chrome' => true, 'first' => $first,
            'options' => \AfricaGates\Services\MemberInterests::options(),
            'chosen'  => \AfricaGates\Services\MemberInterests::of((int) $user->id),
            'auth_art' => $this->art(),
        ]);
    }

    /** POST /account/interests — the choice, then on to wherever they were going. */
    public function interestsSave(Request $req, Response $res): Response
    {
        $user = $this->accounts->current();
        if (!$user) return $res->withHeader('Location', '/account/login')->withStatus(302);
        $b = (array) $req->getParsedBody();
        $ok = \AfricaGates\Services\MemberInterests::save((int) $user->id, (array) ($b['interests'] ?? []));
        $_SESSION[$ok ? 'flash_ok' : 'flash_error'] = $ok
            ? 'Saved. Awards in those areas come first on Nominate.'
            : 'That could not be saved just now. Try again in a moment.';
        // The end of joining goes where the visitor was headed before they signed in.
        return $res->withHeader('Location', !empty($b['first']) ? $this->nextTarget() : '/account')->withStatus(303);
    }

    /** GET /account/notifications — what happened to your things (AlertService, derived). */
    public function notifications(Request $req, Response $res): Response
    {
        $user = $this->accounts->current();
        if (!$user) return $res->withHeader('Location', '/account/login')->withStatus(302);
        $items = (new \AfricaGates\Services\AlertService())->forMember((int) $user->id, (string) $user->email);
        $unread = count(array_filter($items, static fn ($a) => $a['unread']));

        return $this->view->render($res, 'pages/account/notifications.twig', $this->railFor($user, 'activity') + [
            'page_title' => 'Activity — Africa GATES', 'gates_page' => 'account',
            'items' => $items, 'unread' => $unread,
            // What this member has DONE, beside what happened to it — the Phase 8 account
            // page's three lists, moved here with the Activity section (AccountPage.dc.html).
            'my_nominations' => \AfricaGates\Services\MemberActivityService::nominationsFor((string) $user->email, 15),
            'my_votes'       => \AfricaGates\Services\MemberActivityService::votesFor((string) $user->email, 15),
            'my_links'       => \AfricaGates\Services\MemberActivityService::shareLinksFor((int) $user->id, 8),
        ]);
    }

    /**
     * GET /account/supporting — "My support" (SupporterRecord): everybody this member has
     * backed, edition by edition, how each turned out, the "I backed" card for each, the
     * badges it earned, and a certificate where an edition earned one.
     */
    public function supporting(Request $req, Response $res): Response
    {
        $user = $this->accounts->current();
        if (!$user) return $res->withHeader('Location', '/account/login')->withStatus(302);
        $rec = \AfricaGates\Services\SupporterRecord::forMember((int) $user->id, (string) $user->email);

        return $this->view->render($res, 'pages/account/supporting.twig', $this->railFor($user, 'supporting') + [
            'page_title' => 'My support — Africa GATES', 'gates_page' => 'account', 'record' => $rec,
        ]);
    }

    /**
     * GET /account/supporting/certificate/{cycle} — the member's certificate of community
     * recognition for one edition, to print. Only where the edition earned one; anything else
     * goes back to the record rather than printing a certificate for nothing.
     */
    public function certificate(Request $req, Response $res, array $args): Response
    {
        $user = $this->accounts->current();
        if (!$user) return $res->withHeader('Location', '/account/login')->withStatus(302);
        $c = \AfricaGates\Services\SupporterRecord::certificateFor((int) $user->id, (int) ($args['cycle'] ?? 0));
        if ($c === null) return $res->withHeader('Location', '/account/supporting')->withStatus(302);
        $check = \AfricaGates\Support\SiteUrl::base($req) . '/certificates/' . $c['code'];

        return $this->view->render($res, 'pages/account/certificate.twig', [
            'page_title' => 'Certificate of community recognition — Africa GATES', 'c' => $c,
            'check' => $check, 'qr' => \AfricaGates\Support\Qr::svgBytes($check, 4),
        ])->withHeader('X-Robots-Tag', 'noindex');
    }

    /**
     * GET /certificates/{code} — anybody checking a certificate: genuine, and what it says, or
     * not one we issued. The code is a signature over the member and the edition, so it cannot
     * be guessed; and the answer is worked out again now, so a certificate whose edition was
     * withdrawn (or whose holder closed their account) stops checking out.
     */
    public function certificateCheck(Request $req, Response $res, array $args): Response
    {
        $ids = \AfricaGates\Services\SupporterRecord::verify((string) ($args['code'] ?? ''));
        $c = $ids ? \AfricaGates\Services\SupporterRecord::certificateFor($ids[0], $ids[1]) : null;

        return $this->view->render($res->withStatus($c ? 200 : 404), 'pages/certificate-check.twig', [
            'page_title' => 'Check a certificate — Africa GATES', 'c' => $c,
        ]);
    }

    /** POST /account/notifications/read — everything up to now, read. A form, no script. */
    public function notificationsRead(Request $req, Response $res): Response
    {
        $user = $this->accounts->current();
        if (!$user) return $res->withHeader('Location', '/account/login')->withStatus(302);
        (new \AfricaGates\Services\AlertService())->markRead((int) $user->id);
        return $res->withHeader('Location', '/account/notifications')->withStatus(303);
    }

    // ── PRIVATE MESSAGES (Social\Messages) ───────────────────────────────────
    //
    // Plain forms that post, no script: a message box that needs JavaScript is missing for
    // exactly the phones it most needs to work on. The service decides every rule; these
    // methods only find the member, count the sends, and say what happened.

    /** GET /account/messages[?box=requests] */
    public function messagesInbox(Request $req, Response $res): Response
    {
        $user = $this->accounts->current();
        if (!$user) return $res->withHeader('Location', '/account/login')->withStatus(302);
        $box = (($req->getQueryParams()['box'] ?? '') === 'requests') ? 'requests' : 'chats';
        $me = (int) $user->id;
        return $this->view->render($res, 'pages/account/messages.twig', $this->railFor($user, 'activity') + [
            'page_title' => 'Messages — Africa GATES', 'gates_page' => 'account',
            'box' => $box,
            'threads' => \AfricaGates\Services\Social\Messages::inbox($me, $box),
            'counts' => \AfricaGates\Services\Social\Messages::unread($me),
            'dm_ready' => \AfricaGates\Services\Social\Messages::ready(),
        ]);
    }

    /** GET /account/messages/{id} */
    public function messagesThread(Request $req, Response $res, array $args): Response
    {
        $user = $this->accounts->current();
        if (!$user) return $res->withHeader('Location', '/account/login')->withStatus(302);
        $M = \AfricaGates\Services\Social\Messages::class;
        $me = (int) $user->id;
        $t = $M::ready() ? $M::threadFor((int) ($args['id'] ?? 0), $me) : null;
        if ($t === null) return $res->withHeader('Location', '/account/messages')->withStatus(302);
        $other = $M::other($t, $me);
        $msgs = $M::messages($t, $me);
        $M::markRead($t, $me);
        return $this->view->render($res, 'pages/account/message-thread.twig', $this->railFor($user, 'activity') + [
            'page_title' => 'Messages — Africa GATES', 'gates_page' => 'account',
            'thread_id' => (int) $t->id,
            'with' => $M::person($other),
            'msgs' => $msgs,
            'is_request' => $M::isRequestFor($t, $me),
            'i_blocked' => $M::hasBlocked($me, $other),
            'refusal' => $M::refusal($me, $other, $t),
            'max_len' => $M::MAX_LEN,
        ]);
    }

    /** GET /account/messages/to/{handle} — the Message button on a profile. */
    public function messagesTo(Request $req, Response $res, array $args): Response
    {
        $user = $this->accounts->current();
        $handle = (string) ($args['handle'] ?? '');
        if (!$user) return $res->withHeader('Location', '/account/login?next=' . rawurlencode('/account/messages/to/' . $handle))->withStatus(302);
        $M = \AfricaGates\Services\Social\Messages::class;
        $me = (int) $user->id;
        $to = $M::ready() ? $M::recipientFor($handle) : 0;
        if ($to > 0 && ($t = $M::threadBetween($me, $to)) !== null) {
            return $res->withHeader('Location', '/account/messages/' . (int) $t->id)->withStatus(302);
        }
        return $this->view->render($res, 'pages/account/message-thread.twig', $this->railFor($user, 'activity') + [
            'page_title' => 'New message — Africa GATES', 'gates_page' => 'account',
            'thread_id' => 0, 'to_handle' => $handle,
            'with' => $to > 0 ? $M::person($to) : ['id' => 0, 'name' => '@' . $handle, 'avatar' => '', 'handle' => null],
            'msgs' => [], 'is_request' => false, 'i_blocked' => false,
            'refusal' => $M::refusal($me, $to),
            'max_len' => $M::MAX_LEN,
        ]);
    }

    /** POST /account/messages/to/{handle} and /account/messages/{id} */
    public function messagesSend(Request $req, Response $res, array $args): Response
    {
        $user = $this->accounts->current();
        if (!$user) return $res->withHeader('Location', '/account/login')->withStatus(302);
        $M = \AfricaGates\Services\Social\Messages::class;
        $me = (int) $user->id;
        $back = '/account/messages';
        if (isset($args['handle'])) {
            $to = $M::ready() ? $M::recipientFor((string) $args['handle']) : 0;
            $back = '/account/messages/to/' . rawurlencode((string) $args['handle']);
        } else {
            $t = $M::ready() ? $M::threadFor((int) ($args['id'] ?? 0), $me) : null;
            if ($t === null) return $res->withHeader('Location', $back)->withStatus(303);
            $to = $M::other($t, $me);
            $back = '/account/messages/' . (int) $t->id;
        }
        // Counted per ACCOUNT here, because the account is the thing that sends; the
        // service's per-day count of new conversations is the second limit.
        if ($this->rateLimit && !$this->rateLimit->check('dm:' . $me, 'dm_send', $M::PER_HOUR, 3600)) {
            $_SESSION['flash_error'] = 'You have sent a lot of messages in the last hour. Try again a little later.';
            return $res->withHeader('Location', $back)->withStatus(303);
        }
        $r = $M::send($me, $to, (string) (((array) $req->getParsedBody())['body'] ?? ''));
        if (!$r['ok']) {
            $_SESSION['flash_error'] = $r['message'];
            return $res->withHeader('Location', $back)->withStatus(303);
        }
        return $res->withHeader('Location', '/account/messages/' . (int) $r['thread_id'] . '#latest')->withStatus(303);
    }

    /** POST /account/messages/{id}/{action} — accept, block, unblock, report. */
    public function messagesAct(Request $req, Response $res, array $args): Response
    {
        $user = $this->accounts->current();
        if (!$user) return $res->withHeader('Location', '/account/login')->withStatus(302);
        $M = \AfricaGates\Services\Social\Messages::class;
        $me = (int) $user->id;
        $t = $M::ready() ? $M::threadFor((int) ($args['id'] ?? 0), $me) : null;
        if ($t === null) return $res->withHeader('Location', '/account/messages')->withStatus(303);
        $other = $M::other($t, $me);
        switch ((string) ($args['action'] ?? '')) {
            case 'accept':
                $M::accept($t, $me);
                $_SESSION['flash_notice'] = 'Accepted. It is in your chats now.';
                break;
            case 'block':
                $M::block($me, $other);
                $_SESSION['flash_notice'] = 'Blocked. They cannot message you, and this conversation is hidden.';
                return $res->withHeader('Location', '/account/messages')->withStatus(303);
            case 'unblock':
                $M::unblock($me, $other);
                $_SESSION['flash_notice'] = 'Unblocked.';
                break;
            case 'report':
                $reason = (string) (((array) $req->getParsedBody())['reason'] ?? '');
                $M::report($t, $me, $reason);
                if ($this->otp) {
                    try {
                        \AfricaGates\Services\Notifier::adminAlert($this->otp, 'Private message reported',
                            "A member reported a conversation. Review it at /admin/moderation#dm-reports\n\nReason: " . mb_substr(trim($reason), 0, 300));
                    } catch (\Throwable) {}
                }
                $_SESSION['flash_notice'] = 'Reported, and blocked. A moderator will read the conversation.';
                return $res->withHeader('Location', '/account/messages')->withStatus(303);
        }
        return $res->withHeader('Location', '/account/messages/' . (int) $t->id)->withStatus(303);
    }

    /** GET /account/points — the balance, how it is earned and spent, and its whole history. */
    public function points(Request $req, Response $res): Response
    {
        $user = $this->accounts->current();
        if (!$user) return $res->withHeader('Location', '/account/login')->withStatus(302);
        // A volunteer's verified hours land here even if they never opened the workspace since.
        try { if ($vol = \AfricaGates\Services\Volunteer\Volunteers::of((int) $user->id)) \AfricaGates\Services\Volunteer\Rewards::sync($vol); } catch (\Throwable) {}
        $bal = PointsService::balance((int) $user->id);

        return $this->view->render($res, 'pages/account/points.twig', $this->railFor($user, 'wallet') + [
            'app_bar' => ['variant' => 'child', 'title' => 'Voting points', 'back' => '/account/wallet', 'share' => false],
            'page_title' => 'Points — Africa GATES', 'gates_page' => 'account',
            'points'          => $bal,
            'points_enabled'  => PointsService::enabled(),
            'points_per_vote' => PointsService::pointsPerVote(),
            'redeemable'      => PointsService::votesForPoints($bal),
            'ledger'          => PointsService::ledger((int) $user->id, 200),
        ]);
    }

    // ══ THE WALLET — one balance across every pocket, OPay's shape ════════════════

    /**
     * GET /account/wallet — the balance, the pockets behind it, and every movement.
     *
     * For every member, not only nominees: referral commission is a pocket too, and a
     * member with nothing yet is shown how money arrives rather than a blank page.
     */
    public function wallet(Request $req, Response $res): Response
    {
        $user = $this->accounts->current();
        if (!$user) return $res->withHeader('Location', '/account/login')->withStatus(302);
        $id = (int) $user->id;
        $W  = \AfricaGates\Services\MemberWallet::class;

        // The old filter links now belong to the full history.
        $show = (string) ($req->getQueryParams()['show'] ?? '');
        if (in_array($show, ['in', 'out', 'pending'], true)) {
            return $res->withHeader('Location', '/account/wallet/history?month=all&f=' . $show)->withStatus(302);
        }
        $all = $W::transactions($id, 4);

        return $this->view->render($res, 'pages/account/wallet.twig', $this->railFor($user, 'wallet') + [
            'page_title' => 'Wallet — Africa GATES', 'gates_page' => 'account',
            'w'        => $W::summary($id),
            // The last four; the rest are on /account/wallet/history.
            'days'     => $this->walletDays($all),
            'fee_text' => \AfricaGates\Services\WalletFee::describe(),
            'points_on' => PointsService::enabled(),
            // A community return can also pay for votes (WalletVotes), wherever it is available.
            'votes_from_wallet' => \AfricaGates\Services\WalletVotes::sources($id) !== [],
            'has_code' => (\AfricaGates\Services\ReferralService::stats($id)['code'] ?? null) !== null,
            // The moment the page was drawn: wallet.js asks for anything newer than this.
            'since'    => \Illuminate\Support\Carbon::now()->toDateTimeString(),
        ]);
    }

    /**
     * GET /account/wallet/history — every movement, searchable, by month, type and chip.
     * GET /account/wallet/history.csv and .pdf — the same rows as a file, the member's own.
     *
     * All three read WalletHistory with the same query string, so a statement downloaded
     * from a filtered page is that page's rows. The member is the session's; there is no id.
     */
    public function walletHistory(Request $req, Response $res): Response
    {
        $user = $this->accounts->current();
        if (!$user) return $res->withHeader('Location', '/account/login')->withStatus(302);
        [$all, $p, $r] = $this->walletHistoryRows((int) $user->id, $req->getQueryParams());
        $H = \AfricaGates\Services\WalletHistory::class;
        return $this->view->render($res, 'pages/account/wallet-history.twig', $this->railFor($user, 'wallet') + [
            'page_title' => 'Transaction history — Africa GATES', 'gates_page' => 'account',
            'p' => $p, 'r' => $r, 'days' => $this->walletDays($r['rows']),
            'months' => $H::months($all, $p['month']), 'types' => $H::TYPES, 'chips' => $H::CHIPS,
            'month_label' => $H::monthLabel($p['month']),
            'has_any' => $all !== [],
            'file_qs' => $this->walletHistoryQs($p),
        ]);
    }

    public function walletHistoryCsv(Request $req, Response $res): Response
    {
        $user = $this->accounts->current();
        if (!$user) return $res->withHeader('Location', '/account/login')->withStatus(302);
        [, $p, $r] = $this->walletHistoryRows((int) $user->id, $req->getQueryParams());
        $res->getBody()->write(\AfricaGates\Services\WalletHistory::csv($r['all']));
        return $res->withHeader('Content-Type', 'text/csv; charset=utf-8')
            ->withHeader('Content-Disposition', 'attachment; filename="africa-gates-wallet-' . $p['month'] . '.csv"')
            ->withHeader('Cache-Control', 'private, no-store');
    }

    public function walletHistoryPdf(Request $req, Response $res): Response
    {
        $user = $this->accounts->current();
        if (!$user) return $res->withHeader('Location', '/account/login')->withStatus(302);
        [, $p, $r] = $this->walletHistoryRows((int) $user->id, $req->getQueryParams());
        $res->getBody()->write(\AfricaGates\Services\WalletStatementPdf::render((string) ($user->name ?? 'Member'),
            $r['all'], $p, $r['in_kobo'], $r['out_kobo']));
        return $res->withHeader('Content-Type', 'application/pdf')
            ->withHeader('Content-Disposition', 'attachment; filename="africa-gates-statement-' . $p['month'] . '.pdf"')
            ->withHeader('Cache-Control', 'private, no-store');
    }

    /** @return array{0:list<array<string,mixed>>, 1:array<string,mixed>, 2:array<string,mixed>} */
    private function walletHistoryRows(int $userId, array $query): array
    {
        $H = \AfricaGates\Services\WalletHistory::class;
        $all = \AfricaGates\Services\MemberWallet::transactions($userId, 2000);
        $p = $H::params($query, $all);
        return [$all, $p, $H::query($all, $p)];
    }

    /** The filter as a query string, for the file links and "Show more"; defaults left out. */
    private function walletHistoryQs(array $p): string
    {
        $q = [];
        foreach (['q' => '', 'month' => null, 'type' => 'all', 'f' => 'all'] as $k => $default) {
            if ($p[$k] !== $default) $q[$k] = $p[$k];
        }
        return http_build_query($q);
    }

    /**
     * GET /account/wallet.json — the live figures, and credits since a moment.
     *
     * Polled by an open wallet page so money that arrives while it is open says so. The
     * member is the session's; there is no id here to change.
     */
    public function walletJson(Request $req, Response $res): Response
    {
        $user = $this->accounts->current();
        $out = ['ok' => false];
        if ($user) {
            $id    = (int) $user->id;
            $since = (string) ($req->getQueryParams()['since'] ?? '');
            if (!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $since)) $since = \Illuminate\Support\Carbon::now()->toDateTimeString();
            $s = \AfricaGates\Services\MemberWallet::summary($id);
            $credits = array_map(static fn ($t) => ['title' => $t['title'], 'amount_kobo' => $t['amount_kobo'], 'unit' => $t['unit'] ?? 'naira',
                'status_label' => $t['status_label'], 'href' => '/account/wallet/tx/' . $t['key']],
                \AfricaGates\Services\MemberWallet::creditsSince($id, $since));
            $out = ['ok' => true, 'available_kobo' => $s['available_kobo'], 'coming_kobo' => $s['coming_kobo'],
                    'review_kobo' => $s['review_kobo'], 'points' => $s['points'], 'credits' => array_slice($credits, 0, 5),
                    'now' => \Illuminate\Support\Carbon::now()->toDateTimeString()];
        }
        $res->getBody()->write((string) json_encode($out));
        return $res->withHeader('Content-Type', 'application/json')->withHeader('Cache-Control', 'no-store')
                   ->withStatus($user ? 200 : 401);
    }

    /** GET /account/wallet/tx/{key} — one movement's receipt. Only ever this member's own. */
    public function walletTx(Request $req, Response $res, array $args): Response
    {
        $user = $this->accounts->current();
        if (!$user) return $res->withHeader('Location', '/account/login')->withStatus(302);
        $t = \AfricaGates\Services\MemberWallet::transaction((int) $user->id, (string) ($args['key'] ?? ''));
        if ($t === null) {
            $_SESSION['flash_error'] = 'That transaction is not in your wallet.';
            return $res->withHeader('Location', '/account/wallet')->withStatus(302);
        }
        return $this->view->render($res, 'pages/account/wallet-tx.twig', $this->railFor($user, 'wallet') + [
            'page_title' => 'Transaction — Africa GATES', 'gates_page' => 'account',
            'app_bar' => ['variant' => 'child', 'title' => 'Receipt', 'back' => '/account/wallet', 'share' => false],
            't' => $t, 'fresh' => ($req->getQueryParams()['new'] ?? '') === '1',
            // The page draws the same card as the file, from the same masked facts.
            'rc' => \AfricaGates\Services\WalletReceipt::facts($t, (string) ($user->name ?? '')),
            'issuable' => \AfricaGates\Services\WalletReceipt::issuable($t),
            'support_host' => (string) (parse_url(\AfricaGates\Support\SiteUrl::base(), PHP_URL_HOST) ?: ''),
        ]);
    }

    /**
     * GET /account/wallet/tx/{key}.png and .pdf — the receipt as a file (WalletReceipt).
     *
     * Owner only (the session's member, looked up by key inside their own history), and only
     * for money that has moved: anything still in progress has its page and no file.
     */
    public function walletTxFile(Request $req, Response $res, array $args): Response
    {
        $user = $this->accounts->current();
        if (!$user) return $res->withHeader('Location', '/account/login')->withStatus(302);
        $key = (string) ($args['key'] ?? '');
        $t = \AfricaGates\Services\MemberWallet::transaction((int) $user->id, $key);
        if ($t === null || !\AfricaGates\Services\WalletReceipt::issuable($t)) {
            $res->getBody()->write('No receipt file for this transaction.');
            return $res->withStatus(404)->withHeader('Content-Type', 'text/plain; charset=utf-8');
        }
        $R = new \AfricaGates\Services\WalletReceipt();
        $f = $R::facts($t, (string) ($user->name ?? ''));
        $host = (string) (parse_url(\AfricaGates\Support\SiteUrl::base(), PHP_URL_HOST) ?: '');
        $gen = date('j M Y, g:i a');
        $png = ($args['ext'] ?? '') === 'png';
        $res->getBody()->write($png ? $R->png($f, $host, $gen) : $R->pdf($f, $host, $gen));
        $name = 'Africa-GATES-receipt-' . strtoupper($key) . ($png ? '.png' : '.pdf');
        return $res->withHeader('Content-Type', $png ? 'image/png' : 'application/pdf')
            ->withHeader('Content-Disposition', ($png ? 'inline' : 'attachment') . '; filename="' . $name . '"')
            ->withHeader('Cache-Control', 'private, no-store')
            ->withHeader('X-Robots-Tag', 'noindex');
    }

    /**
     * GET /account/wallet/withdraw — step one: which pocket, how much, to which account.
     * POST /account/wallet/withdraw/review — step two: the figures, the fee, the rules.
     * POST /account/wallet/withdraw — the request, then its receipt.
     *
     * Three steps because a transfer is the one act in a wallet a person must see the whole
     * of before it happens — the amount, the fee taken from it and where it is going — and a
     * single form shows the fee only after it has been charged.
     */
    public function walletWithdraw(Request $req, Response $res): Response
    {
        $user = $this->accounts->current();
        if (!$user) return $res->withHeader('Location', '/account/login')->withStatus(302);
        $id = (int) $user->id;
        $W  = \AfricaGates\Services\MemberWallet::class;
        $pockets = $W::pockets($id);
        $key = (string) ($req->getQueryParams()['pocket'] ?? '');
        $pocket = $W::pocket($id, $key);
        // One pocket that can be withdrawn from is the obvious choice; skip the question.
        if ($pocket === null) {
            $ready = array_values(array_filter($pockets, static fn ($p) => $p['can']));
            if (count($ready) === 1) $pocket = $ready[0];
        }
        $old = $_SESSION['wallet_wd_old'] ?? null;
        unset($_SESSION['wallet_wd_old']);

        return $this->view->render($res, 'pages/account/wallet-withdraw.twig', $this->railFor($user, 'wallet') + [
            'page_title' => 'Withdraw — Africa GATES', 'gates_page' => 'account',
            'app_bar' => ['variant' => 'child', 'title' => 'Withdraw', 'back' => '/account/wallet', 'share' => false],
            'step' => 'form', 'pockets' => $pockets, 'pocket' => $pocket,
            // The saved payout account is offered as its own choice; the new-account
            // fields start empty, so a saved number is never edited by accident.
            'saved' => \AfricaGates\Services\ReferralPayout::bankFor($id),
            'bank' => is_array($old) ? $old + ['amount' => '', 'bank_code' => '', 'mode' => ''] : ['amount' => '', 'bank_code' => '', 'mode' => ''],
            // The bank is CHOSEN from Paystack's list where there is one: an automatic
            // transfer is built from the bank's code, never from a name somebody typed.
            'banks'     => \AfricaGates\Services\WalletAutoPay::banks(),
            'auto_on'   => \AfricaGates\Services\WalletAutoPay::enabled(),
            'fee_bands' => \AfricaGates\Services\WalletFee::bands(),
            'fee_text'  => \AfricaGates\Services\WalletFee::describe(),
            'terms'     => \AfricaGates\Services\CommunityReturnWithdrawals::terms(),
        ]);
    }

    public function walletWithdrawReview(Request $req, Response $res): Response
    {
        $user = $this->accounts->current();
        if (!$user) return $res->withHeader('Location', '/account/login')->withStatus(302);
        $id = (int) $user->id;
        $W  = \AfricaGates\Services\MemberWallet::class;
        $b  = (array) $req->getParsedBody();
        $key = (string) ($b['pocket'] ?? '');
        // "Saved" means the account on file, read here — not whatever the form carried
        // beside the radio, which a stale page or a hand-edited post could change.
        $mode = (string) ($b['acct'] ?? 'new');
        $saved = \AfricaGates\Services\ReferralPayout::bankFor($id);
        if ($mode === 'saved' && $saved['account_number'] !== '') {
            $b['bank'] = $saved['bank']; $b['bank_code'] = $saved['bank_code'];
            $b['account_name'] = $saved['account_name']; $b['account_number'] = $saved['account_number'];
        } else {
            $mode = 'new';
        }
        $code = preg_replace('/[^0-9A-Za-z]/', '', (string) ($b['bank_code'] ?? '')) ?? '';
        $bank = ['bank' => (string) ($b['bank'] ?? ''), 'account_name' => (string) ($b['account_name'] ?? ''),
                 'account_number' => (string) ($b['account_number'] ?? ''), 'bank_code' => $code];
        // A bank chosen from the list is named by the list, not by the form.
        if ($code !== '') {
            foreach (\AfricaGates\Services\WalletAutoPay::banks() as $bk) {
                if ($bk['code'] === $code) { $bank['bank'] = $bk['name']; break; }
            }
        }
        $typed = trim((string) ($b['amount'] ?? ''));
        $amount = $typed === '' ? null : $W::parseNaira($typed);
        $back = function (string $why) use ($res, $bank, $typed, $key, $mode): Response {
            $_SESSION['flash_error'] = $why;
            $_SESSION['wallet_wd_old'] = ($mode === 'new' ? $bank : []) + ['amount' => $typed, 'mode' => $mode];
            return $res->withHeader('Location', '/account/wallet/withdraw?pocket=' . rawurlencode($key))->withStatus(303);
        };

        // ── WHO THE BANK SAYS THIS IS, BEFORE ANYTHING IS CONFIRMED ──────────
        //
        // The step every Nigerian banking app has: the account name, from the bank, on the
        // confirm screen. A mistyped digit shows up as a stranger's name here rather than
        // as money sent to them. The automatic checks ask the bank again at send time; this
        // is for the person's eyes. Nobody to ask is not a reason to stop them.
        $resolved = '';
        $ps = new \AfricaGates\Services\PaymentService();
        // The same budget as the live lookup. This path asks the bank the same question
        // — number in, the holder's NAME out — and counted nothing, so a script posting
        // the confirm form turned the wallet into an unmetered register of who owns
        // which account. Over the budget it simply does not ask: the name is a courtesy,
        // and the send-time checks ask the bank again anyway.
        if ($code !== '' && $ps->isEnabled('paystack') && $this->mayResolve((int) $user->id, $req)) {
            $r = $ps->resolveAccount($bank['account_number'], $code);
            if (!$r['ok'] && $r['reachable']) {
                return $back('Your bank did not recognise that account number. Check it and try again.');
            }
            $resolved = $r['ok'] ? $r['name'] : '';
            // The bank's name fills an empty name field: the DC asks for the number and
            // shows the name, and the request still records a name either way.
            if ($resolved !== '' && trim($bank['account_name']) === '') $bank['account_name'] = $resolved;
        }

        $q = $typed !== '' && $amount === null
            ? ['ok' => false, 'reason' => 'Type the amount in naira, like 2500.']
            : $W::quote($id, $key, $amount, $bank);
        if (!$q['ok']) return $back($q['reason']);

        return $this->view->render($res, 'pages/account/wallet-withdraw.twig', $this->railFor($user, 'wallet') + [
            'page_title' => 'Check and confirm — Africa GATES', 'gates_page' => 'account',
            'app_bar' => ['variant' => 'child', 'title' => 'Check and confirm', 'back' => '/account/wallet/withdraw?pocket=' . rawurlencode($key), 'share' => false],
            'step' => 'review', 'pocket' => $W::pocket($id, $key), 'q' => $q + ['bank_code' => $code],
            'resolved' => $resolved,
            'auto_on' => \AfricaGates\Services\WalletAutoPay::enabled($ps) && $code !== '',
            'terms' => \AfricaGates\Services\CommunityReturnWithdrawals::terms(),
        ]);
    }

    public function walletWithdrawConfirm(Request $req, Response $res): Response
    {
        $user = $this->accounts->current();
        if (!$user) return $res->withHeader('Location', '/account/login')->withStatus(302);
        $W = \AfricaGates\Services\MemberWallet::class;
        $b = (array) $req->getParsedBody();
        $key = (string) ($b['pocket'] ?? '');
        $bank = ['bank' => (string) ($b['bank'] ?? ''), 'account_name' => (string) ($b['account_name'] ?? ''),
                 'account_number' => (string) ($b['account_number'] ?? ''), 'bank_code' => (string) ($b['bank_code'] ?? '')];
        $amount = ($b['amount_kobo'] ?? '') === '' ? null : max(0, (int) $b['amount_kobo']);
        // The bank code and its name come off a hidden field, so they are checked against
        // the bank list here rather than trusted: a reviewer reads the NAME, an automatic
        // transfer is built from the CODE, and a posted pair that disagrees would show one
        // bank to the person and pay another. A code not on the list is dropped — the request
        // then goes to a person, which is what a request without a code always did.
        if ($bank['bank_code'] !== '') {
            $listed = array_values(array_filter(\AfricaGates\Services\WalletAutoPay::banks(),
                static fn ($x) => (string) ($x['code'] ?? '') === $bank['bank_code']));
            if ($listed) $bank['bank'] = (string) $listed[0]['name'];
            else $bank['bank_code'] = '';
        }

        $r = $W::withdraw((int) $user->id, $key, $amount, $bank, ($b['accept'] ?? '') === '1');
        if (!$r['ok']) {
            $_SESSION['flash_error'] = $r['message'];
            $_SESSION['wallet_wd_old'] = $bank + ['amount' => $amount === null ? '' : (string) ($amount / 100)];
            return $res->withHeader('Location', '/account/wallet/withdraw?pocket=' . rawurlencode($key))->withStatus(303);
        }
        return $res->withHeader('Location', '/account/wallet/tx/' . $r['key'] . '?new=1')->withStatus(303);
    }

    /**
     * One budget for asking a bank whose account a number is, wherever it is asked from:
     * per member, and per connection so a farm of fresh accounts meets it too.
     */
    private function mayResolve(int $userId, Request $req): bool
    {
        if ($this->rateLimit === null) return true;
        $ip = (string) ($req->getServerParams()['REMOTE_ADDR'] ?? '');
        return $this->rateLimit->check('u:' . $userId, 'wallet_resolve', 20, 3600)
            && $this->rateLimit->check(hash('sha256', $ip), 'wallet_resolve_ip', 40, 3600);
    }

    /**
     * GET /account/wallet/resolve.json — the name a bank holds for an account number.
     *
     * For the withdraw form's "Name from your bank" line. Signed-in members only, and
     * counted per member and per connection: a resolver is a directory of who banks where,
     * and an open one would be a free lookup against Paystack on our key.
     */
    public function walletResolve(Request $req, Response $res): Response
    {
        $user = $this->accounts->current();
        $out = ['ok' => false, 'name' => ''];
        $status = 401;
        if ($user) {
            $status = 200;
            $q = $req->getQueryParams();
            $num = preg_replace('/\D+/', '', (string) ($q['account_number'] ?? '')) ?? '';
            $code = preg_replace('/[^0-9A-Za-z]/', '', (string) ($q['bank_code'] ?? '')) ?? '';
            if (!$this->mayResolve((int) $user->id, $req)) {
                $status = 429;
            } elseif (strlen($num) === 10 && $code !== '') {
                $ps = new \AfricaGates\Services\PaymentService();
                if ($ps->isEnabled('paystack')) {
                    $r = $ps->resolveAccount($num, $code);
                    if ($r['ok']) $out = ['ok' => true, 'name' => $r['name']];
                }
            }
        }
        $res->getBody()->write((string) json_encode($out));
        return $res->withHeader('Content-Type', 'application/json')->withHeader('Cache-Control', 'no-store')->withStatus($status);
    }

    /**
     * Transactions grouped under Today, Yesterday and dates, the way a banking app lists them.
     *
     * @param  list<array<string,mixed>> $tx
     * @return list<array{label:string, items:list<array<string,mixed>>}>
     */
    private function walletDays(array $tx): array
    {
        $today = date('Y-m-d');
        $yest  = date('Y-m-d', strtotime('-1 day'));
        $days = [];
        foreach ($tx as $t) {
            $d = substr((string) $t['at'], 0, 10);
            $label = $d === $today ? 'Today' : ($d === $yest ? 'Yesterday'
                : (($ts = strtotime($d)) ? date(date('Y', $ts) === date('Y') ? 'j M' : 'j M Y', $ts) : $d));
            $days[$label] ??= ['label' => $label, 'items' => []];
            $days[$label]['items'][] = $t;
        }
        return array_values($days);
    }

    /**
     * GET /account/display — Display & reading as a page (REFERENCE §7.5). The same controls
     * the Menu's sheet draws (`partials/display-reading.twig`), saved to the member by
     * a11y.js through POST /account/display — one store, two ways to reach it.
     */
    public function display(Request $req, Response $res): Response
    {
        $user = $this->accounts->current();
        if (!$user) return $res->withHeader('Location', '/account/login')->withStatus(302);
        return $this->view->render($res, 'pages/account/display.twig', $this->railFor($user, 'settings') + [
            'page_title' => 'Display & reading — Africa GATES', 'gates_page' => 'account',
        ]);
    }

    /**
     * GET /account/points.csv — the member's own points history, as a file.
     *
     * Their record of their own money-adjacent balance, in the format anyone can open. It is
     * not an export feature bolted on for completeness: the ledger is the evidence behind a
     * number this platform uses to hand out votes, and a member who disputes it needs
     * something they can keep, sort and send back.
     *
     * Reachable only by the signed-in owner and never by id — there is no user parameter here
     * to tamper with, which is the whole of the authorization story.
     */
    public function pointsCsv(Request $req, Response $res): Response
    {
        $user = $this->accounts->current();
        if (!$user) return $res->withHeader('Location', '/account/login')->withStatus(302);

        $rows = PointsService::ledger((int) $user->id, 2000);

        $out = fopen('php://temp', 'r+');
        // A leading BOM, because the overwhelming majority of these are opened in Excel and
        // without it a name like Ọlásùnkànmí arrives as mojibake — on the one document whose
        // job is to be trustworthy.
        fwrite($out, "\xEF\xBB\xBF");
        // `$escape` stated rather than left to the default: PHP 8.4 deprecates relying on
        // it, and the value it is changing to is `''` — the RFC-correct one. Passing it
        // explicitly means this file writes the same bytes before and after that change,
        // which matters on a document somebody keeps as evidence.
        $put = static fn (array $row) => \AfricaGates\Support\Csv::put($out, $row, ',', '"', '\\');
        $put(['Date', 'Reason', 'Note', 'Change', 'Balance after']);
        foreach ($rows as $r) {
            $put([
                (string) ($r['created_at'] ?? ''),
                (string) ($r['reason'] ?? ''),
                (string) ($r['note'] ?? ''),
                (int) ($r['delta'] ?? 0),
                (int) ($r['balance_after'] ?? 0),
            ]);
        }
        rewind($out);
        $csv = (string) stream_get_contents($out);
        fclose($out);

        $res->getBody()->write($csv);
        return $res
            ->withHeader('Content-Type', 'text/csv; charset=utf-8')
            ->withHeader('Content-Disposition', 'attachment; filename="africa-gates-points.csv"')
            ->withHeader('X-Robots-Tag', 'noindex, nofollow')
            // It is somebody's own record; nothing in front of it should keep a copy.
            ->withHeader('Cache-Control', 'no-store, private');
    }

    /** POST /account/profile — update name/phone + optional password change. */
    public function profileUpdate(Request $req, Response $res): Response
    {
        $user = $this->accounts->current();
        if (!$user) return $res->withHeader('Location', '/account/login')->withStatus(302);
        $b = (array) $req->getParsedBody();

        $r = $this->accounts->updateProfile((int) $user->id, (string) ($b['name'] ?? ''), (string) ($b['phone'] ?? ''));
        if (!$r['ok']) {
            $_SESSION['flash_error'] = $r['error'];
            return $res->withHeader('Location', '/account?tab=profile#profile')->withStatus(302);
        }
        // "What you do" and "Where you're based" — the profile basics joining asked for.
        if (array_key_exists('headline', $b) || array_key_exists('based_in', $b)) {
            $a = $this->accounts->saveAbout((int) $user->id, (string) ($b['headline'] ?? ''), (string) ($b['based_in'] ?? ''));
            if (!$a['ok']) {
                $_SESSION['flash_error'] = $a['error'];
                return $res->withHeader('Location', '/account?tab=profile#profile')->withStatus(302);
            }
        }

        // Optional password change — require the current password when one is already set.
        $newPw = (string) ($b['new_password'] ?? '');
        if ($newPw !== '') {
            $changed = $this->accounts->changePassword((int) $user->id, $newPw, (string) ($b['current_password'] ?? ''));
            if (!$changed['ok']) {
                $_SESSION['flash_error'] = $changed['error'];
                return $res->withHeader('Location', '/account?tab=profile#profile')->withStatus(302);
            }
        }

        $_SESSION['flash_ok'] = 'Your account was updated.';
        return $res->withHeader('Location', '/account?tab=profile#profile')->withStatus(302);
    }

    /**
     * POST /account/public-profile — the member's two switches for `/@handle`
     * (Social\MemberProfile). A checkbox posts nothing when unticked, so an absent field
     * means OFF; and "show who I back" cannot be on while the page itself is off.
     */
    public function publicProfileUpdate(Request $req, Response $res): Response
    {
        $user = $this->accounts->current();
        if (!$user) return $res->withHeader('Location', '/account/login')->withStatus(302);
        if (!\AfricaGates\Support\SchemaHas::column('gates_users', 'public_profile')) {
            $_SESSION['flash_error'] = 'Public profiles need the latest database update first.';
            return $res->withHeader('Location', '/account?tab=profile#public')->withStatus(303);
        }
        $b = (array) $req->getParsedBody();
        $on = !empty($b['public_profile']);
        $row = ['public_profile' => $on ? 1 : 0, 'public_backed' => $on && !empty($b['public_backed']) ? 1 : 0];

        // WhatsApp and messages (2027_06_28_member_messages). Guarded on the columns, so a
        // database a migration behind saves the two switches it has rather than 500ing.
        if (\AfricaGates\Support\SchemaHas::column('gates_users', 'whatsapp')) {
            $rawWa = trim(is_string($b['whatsapp'] ?? null) ? $b['whatsapp'] : '');
            $wa = $rawWa === '' ? null : \AfricaGates\Services\Social\WhatsApp::normalise($rawWa);
            if ($rawWa !== '' && $wa === null) {
                // Refused, not silently dropped: a number that vanished on save reads as saved.
                $_SESSION['flash_error'] = 'That WhatsApp number does not look right. Include the country code, like +234 803 123 4567.';
                return $res->withHeader('Location', '/account?tab=profile#public')->withStatus(303);
            }
            $greet = trim(is_string($b['whatsapp_greeting'] ?? null) ? $b['whatsapp_greeting'] : '');
            $row += [
                'whatsapp'          => $wa,
                'whatsapp_greeting' => $greet === '' ? null : mb_substr($greet, 0, \AfricaGates\Services\Social\WhatsApp::MAX_GREETING),
                // A button with no number behind it is a button that opens an error.
                'public_whatsapp'   => $wa !== null && !empty($b['public_whatsapp']) ? 1 : 0,
                'dm_open'           => !empty($b['dm_open']) ? 1 : 0,
            ];
        }
        \Illuminate\Database\Capsule\Manager::table('gates_users')->where('id', (int) $user->id)->update($row);
        $h = $on ? \AfricaGates\Services\Social\Handles::forMember((int) $user->id) : null;
        $_SESSION['flash_ok'] = $on
            ? ($h !== null ? 'Your public profile is on, at /@' . $h . '.' : 'Your public profile is on.')
            : 'Your public profile is off. Nobody can open it now.';
        return $res->withHeader('Location', '/account?tab=profile#public')->withStatus(303);
    }

    /** Security updates never rewrite profile fields from an older browser tab. */
    public function passwordUpdate(Request $req, Response $res): Response
    {
        $user = $this->accounts->current();
        if (!$user) return $res->withHeader('Location', '/account/login')->withStatus(302);
        $b = (array) $req->getParsedBody();
        $changed = $this->accounts->changePassword((int) $user->id, (string) ($b['new_password'] ?? ''), (string) ($b['current_password'] ?? ''));
        $_SESSION[$changed['ok'] ? 'flash_ok' : 'flash_error'] = $changed['ok'] ? 'Your password was updated.' : $changed['error'];
        return $res->withHeader('Location', '/account?tab=security#password')->withStatus(302);
    }

    public function logout(Request $req, Response $res): Response
    {
        $this->accounts->logout();
        return $res->withHeader('Location', '/')->withStatus(302);
    }

    /** POST /account/redeem — spend points for one vote on a nominee (JSON). */
    public function redeem(Request $req, Response $res): Response
    {
        $json = function (array $p, int $code = 200) use ($res): Response {
            $res->getBody()->write(json_encode($p));
            return $res->withHeader('Content-Type', 'application/json')->withStatus($code);
        };
        $user = $this->accounts->current();
        if (!$user) return $json(['ok' => false, 'message' => 'Please sign in to redeem points.'], 401);
        $b = (array) $req->getParsedBody();
        $r = PointsService::redeemForVote((int) $user->id, (int) ($b['nominee_id'] ?? 0));
        if ($r['ok'] ?? false) {
            \AfricaGates\Services\WebhookService::dispatch('points.redeemed', [
                'member_id'   => (int) $user->id,
                'nominee_id'  => (int) ($b['nominee_id'] ?? 0),
                'new_balance' => (int) ($r['new_balance'] ?? 0),
            ]);
        }
        return $json($r, $r['ok'] ? 200 : 422);
    }
}
