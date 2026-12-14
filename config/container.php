<?php
declare(strict_types=1);
use AfricaGates\Support\Env;
use Psr\Container\ContainerInterface;
use Slim\Views\Twig;
use AfricaGates\Services\{CacheService,ProfileService,AwardService,LegacyService,OpportunityService,OtpService,VoteService,BonusVoteService,RateLimitService,SpamService,AiService,CommunityService,GoogleSheetsService,TurnstileService,StatsService,FraudService,EventService,MilestoneService,PaymentService,GuideService,CurrencyService,UserAccountService};
use AfricaGates\Controllers\{HomeController,ApiController,RegistryController,AwardsController,LeaderboardController,ResultsController,LegacyController,OpportunityController,NominationController,PartnerController,VoteController,CommunityController,EventsController,BlogController,PaymentController,ShopController,ShopCheckoutController,GuideController,DonationController,PaidVoteController,PulseController,JudgesController,AccountController,GatedFormController,FormController,FlierController};
use AfricaGates\Judge\Services\JudgeService;
use AfricaGates\Judge\Controllers\{
    AuthController as JudgeAuthController,
    BallotController as JudgeBallotController
};
use AfricaGates\Admin\Services\{AuthService,AuditService,LogService,UploadService,SettingsService,Validator as AdminValidator};
use AfricaGates\Admin\Controllers\{
    AuthController as AdminAuthController,
    DashboardController as AdminDashboardController,
    ProfilesController as AdminProfilesController,
    NominationsController as AdminNominationsController,
    ModerationController as AdminModerationController,
    ProgrammesController as AdminProgrammesController,
    NomineesController as AdminNomineesController,
    LegacyController as AdminLegacyController,
    OpportunitiesController as AdminOpportunitiesController,
    EventsController as AdminEventsController,
    RegistrationsController as AdminRegistrationsController,
    DataController as AdminDataController,
    FormsController as AdminFormsController,
    PostsController as AdminPostsController,
    PartnersController as AdminPartnersController,
    JudgesController as AdminJudgesController,
    AdminsController as AdminAdminsController,
    SettingsController as AdminSettingsController,
    AwardsPageController as AdminAwardsPageController,
    MediaController as AdminMediaController,
    ProductsController as AdminProductsController,
    ShopController as AdminShopController,
    WebhooksController as AdminWebhooksController
};

return [
    Twig::class => function(ContainerInterface $c) {
        $isDev = Env::get('APP_ENV', 'production') !== 'production';
        // ── COMPILED TEMPLATES, ON UNLESS SOMEBODY SAID NO ──────────────────────
        // The cache was on only when `.env` said TWIG_CACHE=true, and production has no shell
        // to check that line with — without it every request compiles every template it
        // touches, 90–165ms of server time a page against 22–37ms (measured). So it is on in
        // production by default, `TWIG_CACHE=false` still turns it off, and it is used only
        // where the directory can be written: Twig answers every page with an error when it
        // cannot write its cache, which is a far worse failure than a slow page.
        // `auto_reload` alone does not keep it right across a deploy — a zip restores OLDER
        // file times — so Support\TemplateLoader keys each compiled template by its file's size
        // and time as well as its name (it says why). Off under the test harness.
        $twigCacheDir = __DIR__.'/../var/cache/twig';
        $twigCache = defined('PHPUNIT_COMPOSER_INSTALL') ? false
            : Env::bool('TWIG_CACHE', !$isDev);
        if ($twigCache && !((is_dir($twigCacheDir) || @mkdir($twigCacheDir, 0775, true)) && is_writable($twigCacheDir))) $twigCache = false;
        $twig = new Twig(new \AfricaGates\Support\TemplateLoader(__DIR__.'/../templates'), [
            'cache' => $twigCache ? $twigCacheDir : false,
            'auto_reload' => true,
            'debug' => $isDev,
        ]);
        // Where the content hasher looks, and what it falls back to when a path is
        // not a file under public/. Told explicitly so the CLI, the tests and a web
        // request cannot disagree about which public/ is being hashed.
        \AfricaGates\Support\Assets::configure(
            __DIR__ . '/../public',
            (string) Env::get('ASSET_VERSION', 'v1')
        );

        // Load runtime settings if available (overrides env defaults)
        $settings = [];
        try { $settings = $c->get(SettingsService::class)->all(); } catch (\Throwable $e) {}

        // Fetched ahead of a click (site-nav, console-nav, the browser's own prefetch): see
        // the flash globals below for why this matters.
        $ahead = \AfricaGates\Support\Speculative::is() || \AfricaGates\Admin\Support\ConsoleShell::prefetch();
        $globals = [
            // Flags for embedding data in <script> blocks: hex-escape < ' " &
            // (defense-in-depth over Twig's default slash-escaping).
            'JSON_SAFE'         => JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP,
            // Demo mode: gates clearly-labeled sample/illustrative content so it
            // is never shown as real data in production (APP_ENV=demo only).
            'is_demo'           => (Env::get('APP_ENV', 'production') === 'demo'),
            'app_url'           => rtrim(Env::get('APP_URL', ''), '/'),
            // In debug/dev, bust the browser cache from the NEWEST mtime across
            // every css/js file (so editing ANY asset forces a fresh fetch); in
            // prod use the pinned ASSET_VERSION (set at deploy) for far-future caching.
            // Still here, and still used for the handful of things that are not a
            // file under public/ (and as the fallback inside asset()). Prefer
            // `{{ asset('/path') }}`, which hashes the file itself — see the
            // addFunction call below and Support\Assets.
            'asset_version'     => \AfricaGates\Support\Assets::version(
                Env::bool('APP_DEBUG'),
                Env::get('ASSET_VERSION'),
                __DIR__ . '/../public/assets'
            ),
            'csrf_token'        => $_SESSION['csrf_token'] ?? '',
            'current_section'   => 'projects',
            'has_hero'          => false,
            // The announcement banner is Services\SiteNotice now (partials/site-notice.twig).
            // Three globals used to carry it — `announcement_text|url|cta` — read by no template
            // since the old layout was destroyed, and defaulting to a claim nobody typed
            // ("Nominations open — live in …"). The banner shows what an operator wrote, or
            // nothing.
            // Real, admin-configurable bonus-vote ratio (so methodology copy never hardcodes it).
            'donation_votes_per_1000' => (int)($settings['donation_votes_per_1000'] ?? 5),
            // Admin-configurable display constants — so copy across the site never hardcodes
            // these numbers. Settings override the defaults; templates read the globals.
            // The AMBITION — 54, an admin setting, and a different claim from
            // `nations_live()` below, which counts the ones that are actually running.
            'nations_count'       => (int)($settings['nations_count'] ?? 54),
            'cpi_recompute_hours' => (int)($settings['cpi_recompute_hours'] ?? 6),
            // The SLA is NOT cast here. It is the one value on this list with a second
            // reader that acts on it, and the two disagreed at nought: this global is
            // printed as a promise on /nominate-success and /integrity while
            // Maintenance floors it before deciding when the mail actually goes. One
            // normaliser, handed the row already loaded above so nothing is queried twice.
            'review_sla_hours'    => \AfricaGates\Services\NominationFeedbackService::slaHours(
                                         isset($settings['review_sla_hours'])
                                             ? (string) $settings['review_sla_hours'] : null),
            'nomination_seconds'  => (int)($settings['nomination_seconds'] ?? 90),
            'otp_expiry_minutes'  => (int)($settings['otp_expiry_minutes'] ?? 10),
            'processing_fee_pct'  => (string)($settings['processing_fee_pct'] ?? '1.5'),
            // Social card image (OG/Twitter) — admin-settable; defaults to a hosted,
            // on-brand asset (NEVER an external stock URL). Pages can override per-record.
            'og_image' => (function() use ($settings) {
                $v = trim((string)($settings['og_image'] ?? ''));
                if ($v !== '') return $v;
                // /gates-logo.png DID NOT EXIST — 404 on disk and over HTTP. So every page
                // that did not pass its own image advertised a broken og:image, and every
                // share of the home page, the leaderboard, the awards index or the help
                // centre rendered with an empty preview box. Silent, because a crawler
                // does not complain and nobody views-source on a share.
                //
                // og-default.png is 1200x630, which is the size every network crops to —
                // a square card gets centre-cropped, and on a logo the part that gets cut
                // is the wordmark.
                return rtrim(\AfricaGates\Support\SiteUrl::base(), '/') . '/assets/img/og-default.png';
            })(),
            // Admin-configurable social presence (footer links + rel=me). Empty = hidden.
            'social_links' => array_filter([
                'x'         => trim((string)($settings['social_x'] ?? '')),
                'facebook'  => trim((string)($settings['social_facebook'] ?? '')),
                'instagram' => trim((string)($settings['social_instagram'] ?? '')),
                'linkedin'  => trim((string)($settings['social_linkedin'] ?? '')),
                'youtube'   => trim((string)($settings['social_youtube'] ?? '')),
                'tiktok'    => trim((string)($settings['social_tiktok'] ?? '')),
            ]),
            // Ad monetization (Google AdSense). Off until a publisher client + slot are
            // configured — admin setting overrides env; empty means no ads render at all.
            'adsense_client' => trim((string)($settings['adsense_client'] ?? Env::get('ADSENSE_CLIENT', ''))),
            'adsense_slot'   => trim((string)($settings['adsense_slot']   ?? Env::get('ADSENSE_SLOT', ''))),
            'adsense_slot_2' => trim((string)($settings['adsense_slot_2'] ?? Env::get('ADSENSE_SLOT_2', ''))),
            // Canonical shop delivery regions — drives the checkout region selector.
            'shop_regions'   => \AfricaGates\Admin\Controllers\ProductsController::REGIONS,
            // The address printed on help, partner and support pages, quoted by
            // the assistant and used to deliver tickets. A global because it was
            // previously typed out in three templates, which is how a site ends
            // up advertising a mailbox nobody reads any more.
            'support_email'     => \AfricaGates\Services\Notifier::supportEmail(),
            // Pending DB migrations — the #1 cause of admin "action 500s" after a
            // deploy: writes touch new columns/tables that were never applied,
            // while reads keep working. Surface it LOUDLY (admins only, one cheap
            // ledger query) so the operator sees an instruction, not a mystery 500.
            'migrations_pending' => (function () {
                if (empty($_SESSION['admin_id'])) return [];
                try { return \AfricaGates\Services\MigrationRunner::status()['pending'] ?? []; }
                catch (\Throwable) { return []; }
            })(),
            'admin_name'        => $_SESSION['admin_name']  ?? null,
            'admin_role'        => $_SESSION['admin_role']  ?? null,
            'admin_email'       => $_SESSION['admin_email'] ?? null,
            // Sections this admin's role may view — drives the sidebar (mirrors
            // the server-side SectionGuardMiddleware so UI never offers a 403).
            'admin_sections'    => isset($_SESSION['admin_role'])
                ? \AfricaGates\Admin\Support\Permissions::allowedSections((string)$_SESSION['admin_role'])
                : [],
            // The nav tree, filtered to this role. One definition — see AdminNav for why
            // thirty-six hand-written links in the layout was the thing to remove.
            // Filtered per PAGE by the guard's own function (Permissions::canOpen) since the
            // console rebuild — see AdminNav. The shell itself reads console_shell() below.
            'admin_nav'         => \AfricaGates\Admin\Support\AdminNav::forRole((string) ($_SESSION['admin_role'] ?? '')),
            // Whether this admin may open the error log, so a fault reference shown to them in a
            // message becomes a link to its entry rather than a string to copy by hand.
            'can_read_errors'   => isset($_SESSION['admin_role'])
                && \AfricaGates\Admin\Support\Permissions::canOpen((string) $_SESSION['admin_role'], '/admin/errors'),
            'admin_role_label'  => isset($_SESSION['admin_role'])
                ? \AfricaGates\Admin\Support\Permissions::label((string)$_SESSION['admin_role'])
                : null,
            'judge_id'          => $_SESSION['judge_id']    ?? null,
            'judge_name'        => $_SESSION['judge_name']  ?? null,
            'judge_email'       => $_SESSION['judge_email'] ?? null,
            // Signed-in MEMBER (public account) — session-only, no DB read.
            // Drives members-only UI (community composer, Gee suppression there).
            'is_member'         => !empty($_SESSION['user_id']),
            'member_name'       => $_SESSION['user_name'] ?? null,
            'photo_upload_limit' => \AfricaGates\Support\UploadLimits::imageBytes(),
            'photo_upload_limit_label' => \AfricaGates\Support\UploadLimits::label(\AfricaGates\Support\UploadLimits::imageBytes()),
            'photo_post_limit' => \AfricaGates\Support\UploadLimits::bytes((string) ini_get('post_max_size')),
            'member_photo'      => \AfricaGates\Services\AccountPhotoService::currentPath(),
            // Per-request canonical/og:url inputs (were undefined → every page
            // self-reported as the homepage). site_url tracks APP_URL so canonical
            // + Open Graph use the real deployed host.
            'request_path'      => parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/',
            // The canonical path is NOT always request_path: `?page=4` is a distinct
            // page and must self-canonicalise, while `?ref=`, `?utm_*` and every facet
            // must not create one. `robots_auto` noindexes internal search results for
            // the same reason. See AfricaGates\Support\Canonical for both bugs.
            'canonical_path'    => \AfricaGates\Support\Canonical::path($_SERVER['REQUEST_URI'] ?? '/'),
            'robots_auto'       => \AfricaGates\Support\Canonical::robots($_SERVER['REQUEST_URI'] ?? '/'),
            'site_url'          => rtrim(Env::get('APP_URL', ''), '/') ?: 'https://afg.afrovanguard.org.ng',
            // ── `flash` IS AN ALIAS OF `flash_ok`, AND THAT IS A BUG FIX ─────
            //
            // Sixty-odd admin and account actions write their success message to
            // $_SESSION['flash'] — `$_SESSION[$r['ok'] ? 'flash' : 'flash_error']` is the
            // shape almost every controller on this platform uses. NOTHING read it. No
            // template renders `flash`, and the unset() below never cleared it, so every
            // one of those confirmations was invisible AND accumulated in the session for
            // the rest of the login.
            //
            // The symptom is not subtle and it is what got reported: you add a stand from
            // the catalogue, the page reloads, and there is no sign anything happened —
            // identical to a silent failure. Same for building the sandbox, sending
            // questionnaire invitations, saving a payout account.
            //
            // Aliased here rather than by editing sixty call sites, because the intent at
            // every one of them is unambiguous (it is the success branch of a
            // success/error ternary) and a rename touching sixty files is sixty chances to
            // miss one. `flash_ok` wins if both are somehow set. FlashKeyTest asserts no
            // controller writes a flash key this list does not read.
            // `org_flash_*` is the third alias, and it was silent for the same reason
            // `flash` was. The vendor-facing controllers write it and ONLY the org
            // dashboard read it, so a stand controller that set it and redirected to a
            // public page — "applications for this event are closed" — sent the vendor
            // somewhere that rendered nothing. Nor was it ever consumed, so the org
            // dashboard replayed the same message on every reload for the rest of the
            // session.
            // ── A PAGE FETCHED AHEAD SHOWS NO ONE-SHOT MESSAGE, AND SPENDS NONE ──
            //
            // Both navigation scripts fetch pages before anybody asks for them — a hovered
            // link, and every tab of a tab bar once the page is idle (owner, 3 Nov 2026). A
            // flash is spent by whichever page renders first, so a background fetch could be
            // the page that ate "Saved" or "Merged 3 duplicates", and the person never sees
            // it. Ahead, it is neither shown nor cleared: the next page somebody actually
            // looks at has it.
            'flash_ok'          => $ahead ? null : ($_SESSION['flash_ok'] ?? $_SESSION['flash'] ?? $_SESSION['org_flash_ok'] ?? null),
            // The per-request CSP nonce. Every inline <script> must carry it or the
            // browser refuses to run it — see AfricaGates\Support\Csp.
            'csp_nonce'         => \AfricaGates\Support\Csp::nonce(),
            'flash_error'       => $ahead ? null : ($_SESSION['flash_error'] ?? $_SESSION['org_flash_error'] ?? null),
            'flash_notice'      => $ahead ? null : ($_SESSION['flash_notice'] ?? null),
            // What a refused form had in it, for the page it is sent back to (FormReplay,
            // CsrfMiddleware). Consumed by reading, like the flash beside it.
            'form_replay'       => $ahead ? null : \AfricaGates\Support\FormReplay::take(),
            // The built CSS bundle, or null when the layout must fall back to the
            // fifteen individual stylesheets. Null on ANY doubt — no manifest, missing
            // file, or a source edited since the build — because stale CSS is a far
            // worse failure than nine extra requests. See Support\AssetBundle.
            // Never under the test harness: what a page links would then depend on whether some
            // earlier run left a current build in public/, and the suite would render one page
            // two ways. ShellLayoutTest renders the bundled head on purpose instead.
            'css_bundle'        => defined('PHPUNIT_COMPOSER_INSTALL') ? null : \AfricaGates\Support\AssetBundle::current(),
        ];
        foreach ($globals as $k => $v) $twig->getEnvironment()->addGlobal($k, $v);
        // ── THE CONSENT NOTICE, AS A FUNCTION AND NOT A GLOBAL ──────────────
        //
        // A global is computed here, when the view is built, and this block has no
        // Request — so it could only answer by reading $_COOKIE and $_SERVER itself,
        // which would be a SECOND answer to "may we count this person". The decision is
        // made once per request by VisitTrackingMiddleware, from the real request, on the
        // same tick the tracker acts on it; a function is evaluated at RENDER time, which
        // is after that, so it reads the answer rather than recomputing one.
        // The whole palette and the shadows (Support\Accent, the handoff's §6.1/§6.5), as
        // custom properties every layout writes before its stylesheets. A function rather
        // than a global only because it belongs beside the two below.
        $twig->getEnvironment()->addFunction(new \Twig\TwigFunction(
            'ag_accents',
            [\AfricaGates\Support\Accent::class, 'css'],
            ['is_safe' => ['html']]
        ));
        // The tile's four values, by MEANING. Throws on a meaning nobody defined, so a
        // typo in a template stops the build rather than rendering the wrong state.
        $twig->getEnvironment()->addFunction(new \Twig\TwigFunction(
            'tile_style',
            [\AfricaGates\Support\Accent::class, 'tileStyle']
        ));
        // Whether a season's gift shop is open right now (Services\GiftShop::featuredUrl), so
        // a page links /love-exchange/christmas only when that link lands on a shop rather
        // than bouncing straight back to the page it was clicked on.
        $twig->getEnvironment()->addFunction(new \Twig\TwigFunction(
            'gift_shop_open',
            static fn (): bool => \AfricaGates\Services\GiftShop::featuredUrl() !== null
        ));
        // A programme's identity colour, for a spine.
        $twig->getEnvironment()->addFunction(new \Twig\TwigFunction(
            'programme_style',
            [\AfricaGates\Support\Accent::class, 'programmeStyle']
        ));
        // A challenge's theme, per card and per page. Same shape as `programme_style`,
        // and the same reason: four blocks in a stylesheet charge every page that links
        // it for four colour events, and the flier — which cannot read CSS — would need
        // its own second copy of the table.
        $twig->getEnvironment()->addFunction(new \Twig\TwigFunction(
            'challenge_style',
            [\AfricaGates\Support\Accent::class, 'challengeStyle']
        ));
        // The account menu's "Switch to" list (Account\Roles::menu): what the signed-in
        // member's account is — itself, volunteering, and each staff, organisation or judging
        // sign-in joined to it. A FUNCTION, read only by the menus that draw it, so the four
        // hundred routes that draw no account menu ask nothing. Null when nobody is signed in
        // to an account, or when the account is only a member (a one-item list is no switch).
        $twig->getEnvironment()->addFunction(new \Twig\TwigFunction(
            'account_switch',
            static function (): ?array {
                $uid = (int) ($_SESSION['user_id'] ?? 0);
                if ($uid < 1) return null;
                try {
                    $u = \Illuminate\Database\Capsule\Manager::table('gates_users')->where('id', $uid)->first();
                    $m = $u ? \AfricaGates\Services\Account\Roles::menu($u) : [];
                } catch (\Throwable) {
                    return null;
                }
                foreach ($m as &$i) $i['ini'] = \AfricaGates\Services\Volunteer\Workspace::initials($i['label']);
                return count($m) > 1 ? $m : null;
            }
        ));
        // The help surface's audiences, for the masthead's scope line. A FUNCTION and
        // not a global: it is read by one partial on six surfaces, and a global is a
        // variable every one of four hundred routes carries in order to serve those six.
        $twig->getEnvironment()->addFunction(new \Twig\TwigFunction(
            'help_audiences',
            static fn (): array => \AfricaGates\Services\HelpCentre::AUDIENCES
        ));
        // What the site search actually covers, in the words the band prints. Generated
        // from ActivityFeedService::SOURCES so the sentence cannot outlive the list —
        // `/cookies` said "We set one cookie" when there were three, and a search box
        // promising what it searches is the same document making the same kind of claim.
        $twig->getEnvironment()->addFunction(new \Twig\TwigFunction(
            'search_covers',
            static fn (): array => \AfricaGates\Services\ActivityFeedService::nouns()
        ));
        // The signed-in member's points balance, for the Menu's profile card.
        //
        // A FUNCTION and not a global, and that is the whole reason the row can exist:
        // a global is computed for all four hundred routes in order to fill one row in
        // a sheet most visits never open, and it is a database read. This is evaluated
        // at render time, so a page that never draws the Menu never asks — and the memo
        // means the Menu and Quick settings, which are both mounted on a phone page,
        // ask once between them rather than twice.
        //
        // Null when signed out, so the template branches on "do we know" rather than
        // printing a confident nought at somebody who has points.
        $twig->getEnvironment()->addFunction(new \Twig\TwigFunction(
            'member_points',
            static function (): ?int {
                static $memo = null;
                if ($memo !== null) return $memo === false ? null : $memo;

                $id = (int) ($_SESSION['user_id'] ?? 0);
                if ($id <= 0) { $memo = false; return null; }

                return $memo = \AfricaGates\Services\PointsService::balance($id);
            }
        ));
        // ── THE SHARED CHROME'S THREE READS (Phase 2 of the redesign) ─────────────
        //
        // All three are FUNCTIONS for the reason member_points is: a global is computed
        // for four hundred routes when the view is built, before any request is known,
        // and these are read once per page by the chrome at render time.
        //
        // The signed-in member's saved Display & reading, written into the first-paint
        // script in <head> so a new device paints in their settings with nothing fetched
        // (DisplayReadingPrefs). Null when signed out or never saved — and the head
        // script then keeps what this browser had. Memoised: the layout reads it twice.
        $twig->getEnvironment()->addFunction(new \Twig\TwigFunction(
            'member_display',
            static function (): ?array {
                static $memo = null;
                if ($memo !== null) return $memo === false ? null : $memo;

                $id = (int) ($_SESSION['user_id'] ?? 0);
                $v  = $id > 0 ? \AfricaGates\Services\DisplayReadingPrefs::forUser($id) : null;
                $memo = $v ?? false;

                return $v;
            }
        ));
        // The phone Menu's destinations and its four most-used tiles (MenuShortcuts, owner
        // 4 Oct 2026). A function, like the reads above: one read of one column, for a
        // member, at render time — a page that never draws the Menu never asks. The tiles
        // are ranked here for a member; a guest's are ranked in their browser from the
        // `params` this hands over, so the script types no number of its own.
        $twig->getEnvironment()->addFunction(new \Twig\TwigFunction(
            'menu_shortcuts',
            static function (): array {
                $id = (int) ($_SESSION['user_id'] ?? 0);
                return \AfricaGates\Services\MenuShortcuts::menu($id > 0, $id);
            }
        ));
        // The Menu's Status row light — the last RECORDED overall state, or null when the
        // record is stale or missing (SystemStatus::light() says why it is not report()).
        $twig->getEnvironment()->addFunction(new \Twig\TwigFunction(
            'status_light',
            static function (): ?array {
                static $memo = null;
                if ($memo !== null) return $memo === false ? null : $memo;
                $v = \AfricaGates\Services\SystemStatus::light();
                $memo = $v ?? false;

                return $v;
            }
        ));
        // The search palette's scope chips: the KEYS of ActivityFeedService::SCOPES, in
        // order, so a chip cannot exist without a bucket or a bucket without a chip
        // (SearchScopeTest). Which source answers which chip stays on the server.
        $twig->getEnvironment()->addFunction(new \Twig\TwigFunction(
            'search_scopes',
            static fn (): array => array_keys(\AfricaGates\Services\ActivityFeedService::SCOPES)
        ));
        // Discover (Phase 4): the ONE builder of a Discover URL, so a tab, a chip, a
        // "remove filter" link and "Show older updates" cannot disagree about which
        // parameters survive a click — and the Live tab's kind chips, from the service.
        $twig->getEnvironment()->addFunction(new \Twig\TwigFunction(
            'discover_url',
            static fn (array $s, array $with = []): string => \AfricaGates\Services\Discover::url($s, $with)
        ));
        $twig->getEnvironment()->addFunction(new \Twig\TwigFunction(
            'discover_kinds',
            static fn (): array => \AfricaGates\Services\Discover::KINDS
        ));
        $twig->getEnvironment()->addFunction(new \Twig\TwigFunction(
            'discover_tabs',
            static fn (): array => \AfricaGates\Services\Discover::TABS
        ));
        // Is any capability that processes PUBLIC-SUBMITTED content actually running on
        // this deployment? Drives the point-of-collection notice beside the nomination
        // form. A function, so a page that never draws the notice never asks — and so
        // that the answer is the live one rather than a build-time snapshot.
        //
        // ── THE SAME BASIS THE PRIVACY PAGE USES, AND NOT A NARROWER ONE ────
        //
        // The obvious gate is `AiPrivacy::currentlyActive()` — "is a provider actually
        // configured right now" — and it is the wrong one. `AiPrivacy::disclosure()`,
        // which generates `/privacy#automated-processing`, does NOT gate on it: the
        // published page lists every declared public-content capability whatever the
        // key situation is on the day.
        //
        // Two documents about one fact have to agree. Gating this one differently would
        // mean the privacy page says a nominator's text may go to a third party while
        // the form beside the box says nothing — and it would flip, silently, on a
        // provider outage or a key rotation. It would also make the guarantee untestable
        // in CI, where no provider is ever configured.
        $twig->getEnvironment()->addFunction(new \Twig\TwigFunction(
            'ai_collection_notice',
            static function (): bool {
                foreach (\AfricaGates\Services\AiCapability::all() as $cap) {
                    if ($cap->publicContent) return true;
                }
                return false;
            }
        ));
        // ── LANGUAGE, AS FUNCTIONS FOR THE REASON THE CONSENT NOTICE IS ─────
        //
        // This block has no Request, so a global could only answer by reading $_GET
        // and $_COOKIE itself — a second resolver for a value LanguageMiddleware has
        // already settled from the real request. A function is evaluated at RENDER
        // time, which is after that, so it reads the answer rather than recomputing
        // one. See AfricaGates\Support\Languages::observe().
        $twig->getEnvironment()->addFunction(new \Twig\TwigFunction(
            'lang',
            [\AfricaGates\Support\Languages::class, 'current']
        ));
        $twig->getEnvironment()->addFunction(new \Twig\TwigFunction(
            'lang_dir',
            [\AfricaGates\Support\Languages::class, 'currentDir']
        ));
        // The name IN that language — "Français", never "French".
        $twig->getEnvironment()->addFunction(new \Twig\TwigFunction(
            'lang_name',
            static fn (?string $code = null): string => \AfricaGates\Support\Languages::name(
                $code ?? \AfricaGates\Support\Languages::current()
            )
        ));
        $twig->getEnvironment()->addFunction(new \Twig\TwigFunction(
            'languages',
            [\AfricaGates\Support\Languages::class, 'options']
        ));
        // Only the languages the first-visit prompt can be written in.
        $twig->getEnvironment()->addFunction(new \Twig\TwigFunction(
            'lang_prompts',
            [\AfricaGates\Support\Languages::class, 'prompts']
        ));
        // This URL with `lang` set — never a bare `?lang=xx`, which replaces the whole
        // query string and would drop the search somebody had just run.
        $twig->getEnvironment()->addFunction(new \Twig\TwigFunction(
            'lang_url',
            [\AfricaGates\Support\Languages::class, 'url']
        ));
        // Has this visitor answered the language question at all? The COOKIE half of
        // the prompt's condition; the browser answers the other half.
        // The rest of this request's query string, for the Display & reading form to
        // carry as hidden fields — a GET form submits only its own.
        $twig->getEnvironment()->addFunction(new \Twig\TwigFunction(
            'lang_carry',
            [\AfricaGates\Support\Languages::class, 'carry']
        ));
        $twig->getEnvironment()->addFunction(new \Twig\TwigFunction(
            'lang_ask',
            [\AfricaGates\Support\Languages::class, 'shouldAsk']
        ));
        // `{{ 'Back'|trans }}` — the words, in the language settled above. A filter
        // for the same reason those are functions: it reads Languages::current() at
        // render time. Registered through the one method every bare mail environment
        // also calls, so the two cannot come to mean different things by `trans`.
        \AfricaGates\Support\Translator::register($twig->getEnvironment());
        // The consent notice and preferences sheet (partials/cookie-consent.twig): this
        // request's state, decided once by CookiePrefs from the real request in
        // VisitTrackingMiddleware. Null where nothing primed it, which draws nothing.
        $twig->getEnvironment()->addFunction(new \Twig\TwigFunction(
            'consent',
            [\AfricaGates\Services\CookiePrefs::class, 'current']
        ));
        // The celebration's two questions (Phase 3): may this moment celebrate, and the
        // one play-once key. `partials/celebration.twig` asks both itself, so a page cannot
        // draw a burst on a held or delayed result by forgetting to ask.
        $twig->getEnvironment()->addFunction(new \Twig\TwigFunction(
            'celebration_allowed',
            [\AfricaGates\Services\Celebration::class, 'allowed']
        ));
        $twig->getEnvironment()->addFunction(new \Twig\TwigFunction(
            'celebration_seen_key',
            [\AfricaGates\Services\Celebration::class, 'seenKeyForRequest']
        ));
        $twig->getEnvironment()->addFunction(new \Twig\TwigFunction(
            'celebration_style',
            [\AfricaGates\Services\Celebration::class, 'style']
        ));
        // The default graphics (DEFAULT-GRAPHICS, handoff 5 Oct 2026): what an image slot with
        // no upload draws. `partials/cover.twig` and `partials/avatar.twig` ask these, so the
        // label, tone and pattern of a cover — and an avatar's initials and tone — come from
        // the one resolver the GD share images use too.
        $twig->getEnvironment()->addFunction(new \Twig\TwigFunction(
            'cover_kind', [\AfricaGates\Support\CoverKind::class, 'resolve']
        ));
        // The notices above every public page: planned work and the operator's announcement.
        $twig->getEnvironment()->addFunction(new \Twig\TwigFunction('site_notices', [\AfricaGates\Services\SiteNotice::class, 'forPage']));
        $twig->getEnvironment()->addFunction(new \Twig\TwigFunction('cover_variant', [\AfricaGates\Support\CoverVariant::class, 'forRecord']));
        // The member account's section titles and ledes (pages/account/_frame.twig): read
        // from the one list the rail is built from.
        $twig->getEnvironment()->addFunction(new \Twig\TwigFunction('account_title', [\AfricaGates\Services\AccountRail::class, 'title']));
        $twig->getEnvironment()->addFunction(new \Twig\TwigFunction('account_groups', [\AfricaGates\Services\AccountRail::class, 'groups']));
        // LOW-DATA-RULES' thresholds, read in a template the same way a service reads them:
        // one table (config/display_thresholds.php), never a number typed into a page.
        $twig->getEnvironment()->addFunction(new \Twig\TwigFunction('display_min', [\AfricaGates\Support\DisplayThreshold::class, 'min']));
        $twig->getEnvironment()->addFunction(new \Twig\TwigFunction('display_met', [\AfricaGates\Support\DisplayThreshold::class, 'met']));
        // Gee's empty-state starters, from the signed-in member's own state (GeePersonal).
        $twig->getEnvironment()->addFunction(new \Twig\TwigFunction('gee_starters',
            static fn (): array => \AfricaGates\Services\GeePersonal::starters(\AfricaGates\Services\GeePersonal::facts())));
        $twig->getEnvironment()->addFunction(new \Twig\TwigFunction('account_lead', [\AfricaGates\Services\AccountRail::class, 'lead']));
        // The organisation console's section titles and ledes (pages/org/_frame.twig), from
        // the one list its rail is built from — same arrangement as the member account's
        // two above, because it is the same frame.
        $twig->getEnvironment()->addFunction(new \Twig\TwigFunction('org_title', [\AfricaGates\Services\OrgRail::class, 'title']));
        $twig->getEnvironment()->addFunction(new \Twig\TwigFunction('org_lead', [\AfricaGates\Services\OrgRail::class, 'lead']));
        // The editor shows a saved video back as the address the organisation PASTED. Only
        // the provider and the id are stored (nothing they typed may reach an `src`), so
        // the watch address has to be rebuilt to put it back in the field — otherwise
        // saving the form a second time would blank every video, because the field it read
        // back was empty.
        $twig->getEnvironment()->addFunction(new \Twig\TwigFunction('org_watch_url', [\AfricaGates\Services\OrgBrand::class, 'watchUrl']));
        $twig->getEnvironment()->addFunction(new \Twig\TwigFunction(
            'cover_content', [\AfricaGates\Support\CoverKind::class, 'content']
        ));
        $twig->getEnvironment()->addFunction(new \Twig\TwigFunction(
            'cover_title_scale', [\AfricaGates\Support\CoverKind::class, 'graphicTitleScale']
        ));
        $twig->getEnvironment()->addFunction(new \Twig\TwigFunction(
            'avatar_mark', [\AfricaGates\Support\AvatarMark::class, 'of']
        ));
        // Allowlist-sanitise admin-authored rich text (blog/legacy bodies) at render
        // time — used instead of |raw so stored HTML can't inject script/handlers.
        $twig->getEnvironment()->addFilter(new \Twig\TwigFilter(
            'sanitize_html',
            [\AfricaGates\Support\Html::class, 'sanitize'],
            ['is_safe' => ['html']]
        ));
        // Stored image path → the URL to actually request. A filter rather than
        // forty hand-written transformation strings, so the crop rule that frames a
        // nominee's face lives in ONE place — see AfricaGates\Support\Media. Safe on a
        // local `/uploads/...` path, which it returns untouched, so templates can call
        // it unconditionally while a Cloudinary migration is only partly through.
        $twig->getEnvironment()->addFilter(new \Twig\TwigFilter(
            'media_url',
            [\AfricaGates\Support\Media::class, 'url']
        ));
        // A feed's "· 3h", and a member's text with its links made links (escaped first).
        $twig->getEnvironment()->addFilter(new \Twig\TwigFilter('ago', [\AfricaGates\Support\Ago::class, 'of']));
        // How a page names a nominee in a short phrase: a person's first name without a title,
        // an organisation's whole name ("Chief won." and "Vote for Glow" were both shipped).
        $twig->getEnvironment()->addFilter(new \Twig\TwigFilter('address_as', [\AfricaGates\Support\Name::class, 'addressAs']));
        $twig->getEnvironment()->addFilter(new \Twig\TwigFilter('linked', [\AfricaGates\Support\TextLinks::class, 'html'], ['is_safe' => ['html']]));
        // `{{ asset('/assets/js/gee.js') }}` → the path with a CONTENT-HASH cache
        // buster. Replaces `?v={{ asset_version }}`, which in production returned
        // the pinned ASSET_VERSION — shipped as "v1", bumped by a deploy step this
        // shell-less host does not have. Every asset was therefore `?v=v1` forever,
        // so a returning visitor kept last month's JS against this month's HTML.
        // See AfricaGates\Support\Assets::url().
        // Stored (UTC) datetime → the zone the operator configured, WAT by default.
        //
        // A filter rather than each controller pre-formatting, because storage is UTC by
        // this application's convention and EVERY date on every page therefore needs the
        // same conversion — and the one template that forgets is the one showing somebody
        // a deadline an hour out. `|when` reads as what it is at the call site.
        // See AfricaGates\Support\DisplayTime for why storage is not simply switched.
        $twig->getEnvironment()->addFilter(new \Twig\TwigFilter(
            'when',
            [\AfricaGates\Support\DisplayTime::class, 'show']
        ));
        // The same, with the zone appended — for anything a decision hangs on.
        $twig->getEnvironment()->addFilter(new \Twig\TwigFilter(
            'when_zoned',
            [\AfricaGates\Support\DisplayTime::class, 'showZoned']
        ));
        // A stored datetime as a `datetime-local` value, in the display zone, so an admin
        // form round-trips without shifting what it shows by the offset.
        $twig->getEnvironment()->addFilter(new \Twig\TwigFilter(
            'when_input',
            [\AfricaGates\Support\DisplayTime::class, 'forInput']
        ));
        // `{{ tz_abbr() }}` → 'WAT'. For labelling a time field so nobody has to guess.
        $twig->getEnvironment()->addFunction(new \Twig\TwigFunction(
            'tz_abbr',
            [\AfricaGates\Support\DisplayTime::class, 'abbr']
        ));
        // ── AN EVENT'S OWN CLOCK ─────────────────────────────────────────────
        //
        // `|when` and `|date` both render in the PLATFORM's zone, which is right for a
        // deadline and wrong for a room: a Nairobi gala's start time is 19:00 in Nairobi
        // whatever a settings screen in Lagos says. These three take the event and read
        // its own zone, falling back to the platform's — so every event saved before the
        // column existed reads exactly as it did.
        //
        // `event_when` returns the time WITH its zone letters, and that is the shape on
        // purpose: the event page used to print the time from one source and "WAT" typed
        // by hand beside it, which states a wrong hour with a confident label the moment
        // either assumption stops holding.
        foreach ([
            'event_when'  => 'zoned',      // the time and its zone, for anything a guest reads
            'event_at'    => 'at',         // the time alone, where the label is elsewhere on screen
            'event_input' => 'forInput',   // a datetime-local value in the event's zone
        ] as $name => $method) {
            $twig->getEnvironment()->addFunction(new \Twig\TwigFunction(
                $name,
                [\AfricaGates\Support\EventTime::class, $method]
            ));
        }
        $twig->getEnvironment()->addFunction(new \Twig\TwigFunction(
            'event_tz',
            [\AfricaGates\Support\EventTime::class, 'abbr']
        ));
        $twig->getEnvironment()->addFunction(new \Twig\TwigFunction(
            'asset',
            [\AfricaGates\Support\Assets::class, 'url']
        ));
        // Image profiles (Support\ImageProfiles): the attributes image-tool.js reads off a
        // file input, and the srcset of the sizes uploadProcessed() wrote beside an image.
        $twig->getEnvironment()->addFunction(new \Twig\TwigFunction(
            'image_profile_attrs',
            [\AfricaGates\Support\ImageProfiles::class, 'attrs'],
            ['is_safe' => ['html']]
        ));
        $twig->getEnvironment()->addFunction(new \Twig\TwigFunction(
            'image_srcset',
            static fn (?string $p): ?string => \AfricaGates\Support\ImageProfiles::srcset($p)
        ));
        // ── WHICH NATIONS GATES IS ACTUALLY LIVE IN ──────────────────────────
        //
        // `{{ nations_live() }}` → 'Nigeria' · 'Nigeria and Ghana' · '12 nations'.
        //
        // Counted from the awards rather than typed. "Live in Nigeria" was written into the
        // page description, the JSON-LD, the footer and the terms, and the day a second
        // nation had somebody standing in a live award every one of them was wrong —
        // nobody edits a meta description because a nomination came in.
        //
        // A FUNCTION and not a global, for the same reason `cron_health` below is one: it
        // is a four-table join, this container builds its globals for every request, and
        // most of them never render a footer. Nothing is queried until a template asks.
        foreach ([
            'nations_live'       => 'phrase',
            'nations_live_count' => 'count',
        ] as $name => $method) {
            $twig->getEnvironment()->addFunction(new \Twig\TwigFunction(
                $name,
                [\AfricaGates\Support\NationsLive::class, $method]
            ));
        }

        // ── EVERY DATE TWIG PRINTS IS IN THE DISPLAY ZONE ────────────────────
        //
        // Twig's `|date` filter falls back to PHP's default timezone, which is UTC here
        // because APP_TIMEZONE is unset. `when_zoned` converts to DisplayTime::zone(),
        // which is Africa/Lagos. So the platform printed the SAME stored timestamp as two
        // different dates depending on which filter a template happened to use:
        //
        //     /vote      closes  ...|when_zoned  →  "4 Sep 2026, 00:12"   (Lagos)
        //     /nominate  opens   ...|date        →  "3 Sep 2026"          (UTC)
        //
        // One hour a day, every day, on pages a visitor moves between. On a stand call it
        // is worse than confusing: a vendor reads "applications close 3 September" from
        // one page while the deadline the system enforces is the 4th in their own
        // timezone — or believes they have a day they do not.
        //
        // Fixed HERE rather than by converting seventy-eight `|date` call sites: this is
        // one decision about how the platform displays time, and spreading it across every
        // template guarantees the next one added forgets. `|date('c')` still emits a valid
        // ISO-8601 string — now with a +01:00 offset instead of Z, which is if anything
        // more useful to a machine — and `|date('U')` is a Unix timestamp and unaffected.
        $twig->getEnvironment()->getExtension(\Twig\Extension\CoreExtension::class)
             ->setTimezone(\AfricaGates\Support\DisplayTime::zone());
        // `{{ cron_health() }}` → is the schedule still running?
        //
        // A function rather than something each controller passes, because a stalled
        // schedule has to show on WHATEVER admin screen somebody happens to open, and
        // threading it through twenty render() calls guarantees the one that forgets
        // is the one they were on. Lazy — nothing is queried until the admin layout
        // asks, so public pages pay nothing for it.
        // See AfricaGates\Support\CronHealth: a stalled run cannot report itself.
        $twig->getEnvironment()->addFunction(new \Twig\TwigFunction(
            'cron_health',
            [\AfricaGates\Support\CronHealth::class, 'status']
        ));
        // `{{ mail_health() }}` → is email down right now? Same reasoning as cron_health:
        // it has to show on WHATEVER admin page is open, and it reads the log itself when
        // no incident is recorded, because the schedule that opens incidents may be the
        // other thing that is broken. Admin layout only; public pages never call it.
        $twig->getEnvironment()->addFunction(new \Twig\TwigFunction(
            'mail_health',
            [\AfricaGates\Services\Mail\MailHealth::class, 'banner']
        ));
        // `{{ console_shell(admin_page) }}` → everything the admin console's shell draws
        // around a page: the rail for this role, where the request is, pins, counts, the
        // alert pill. A function for the cron_health reason — only console pages ask.
        $twig->getEnvironment()->addFunction(new \Twig\TwigFunction(
            'console_shell',
            [\AfricaGates\Admin\Support\ConsoleShell::class, 'context']
        ));
        // Consume one-shot flash. `flash` included — it was leaking for the whole session.
        if (!$ahead) unset($_SESSION['flash_ok'], $_SESSION['flash'],
              $_SESSION['flash_error'], $_SESSION['flash_notice'],
              $_SESSION['org_flash_ok'], $_SESSION['org_flash_error']);
        return $twig;
    },

    // Shared application logger (Monolog → var/logs/app.log)
    \Psr\Log\LoggerInterface::class => function(){
        $logger = new \Monolog\Logger('app');
        $dir = dirname(__DIR__) . '/var/logs';
        if (!is_dir($dir)) @mkdir($dir, 0775, true);
        $logger->pushHandler(new \Monolog\Handler\StreamHandler($dir . '/app.log', \Monolog\Level::Info));
        return $logger;
    },

    // Public services
    CacheService::class         => fn()=>new CacheService(),
    \AfricaGates\Services\SitemapService::class
                                => fn(ContainerInterface $c)=>new \AfricaGates\Services\SitemapService($c->get(CacheService::class)),
    StatsService::class         => fn(ContainerInterface $c)=>new StatsService($c->get(CacheService::class)),
    ProfileService::class       => fn()=>new ProfileService(),
    AwardService::class         => fn(ContainerInterface $c)=>new AwardService($c->get(SpamService::class)),
    LegacyService::class        => fn()=>new LegacyService(),
    OpportunityService::class   => fn()=>new OpportunityService(),
    RateLimitService::class     => fn()=>new RateLimitService(),
    VoteService::class          => fn(ContainerInterface $c)=>new VoteService($c->get(\Psr\Log\LoggerInterface::class)),
    BonusVoteService::class     => fn(ContainerInterface $c)=>new BonusVoteService($c->get(\Psr\Log\LoggerInterface::class)),
    PaymentService::class       => fn(ContainerInterface $c)=>new PaymentService($c->get(\Psr\Log\LoggerInterface::class)),
    GuideService::class         => fn(ContainerInterface $c)=>new GuideService($c->get(\Psr\Log\LoggerInterface::class), $c->get(CacheService::class)),
    FraudService::class         => fn(ContainerInterface $c)=>new FraudService($c->get(\Psr\Log\LoggerInterface::class)),
    EventService::class         => fn()=>new EventService(),
    MilestoneService::class     => fn(ContainerInterface $c)=>new MilestoneService($c->get(OtpService::class), $c->get(EventService::class), $c->get(\Psr\Log\LoggerInterface::class)),
    // BOTH keys, not just the secret. The service has to know whether a widget can
    // even be rendered: a secret with no site key is unpassable by anyone and closes
    // the ballot, which is a different situation from "protection is on".
    TurnstileService::class     => fn(ContainerInterface $c)=>new TurnstileService(
        (string) Env::get('TURNSTILE_SECRET', ''),
        $c->get(\Psr\Log\LoggerInterface::class),
        null,
        (string) Env::get('TURNSTILE_SITE_KEY', '')
    ),
    // Pluggable AI gateway — resolves provider keys from admin settings (with
    // .env fallback); inert until a key is set, then auto-upgrades moderation
    // + powers auto-filter presets / AI integrations across the platform.
    AiService::class            => fn()=>AiService::boot(),
    // Moderation gets its OWN AiService (dedicated Groq key + best model, with
    // a free fallback to the general key) so safety decisions are isolated from
    // high-volume public AI traffic.
    SpamService::class          => fn(ContainerInterface $c)=>new SpamService(AiService::boot('moderation')),
    CommunityService::class     => fn(ContainerInterface $c)=>new CommunityService($c->get(SpamService::class)),
    JudgeService::class         => fn()=>new JudgeService(),
    // boot() rather than Env::get: the /exec URL is settable from admin Settings now, and
    // reading it here from .env only meant the sheet sync stayed off on a host where the
    // operator had just configured it. One resolver, in GoogleMeetService::gasUrl().
    GoogleSheetsService::class  => fn(ContainerInterface $c)=>GoogleSheetsService::boot(
        $c->has(\AfricaGates\Admin\Services\LogService::class) ? $c->get(\AfricaGates\Admin\Services\LogService::class) : null
    ),
    OtpService::class           => function(ContainerInterface $c) {
        // Every value — credentials included — resolves in OtpService::boot():
        // gates_settings first, .env as the fallback. This used to build the array
        // here and read the credentials from the environment only, which meant the
        // SMTP login could not be set on a host with no shell. See boot().
        $mailer = OtpService::boot($c->get(\Psr\Log\LoggerInterface::class));
        // Hand the same transport to CheckoutMailer, which sends receipts from
        // PaidVoteController and PaymentController — neither of which has a mailer to
        // inject. It can boot its own, but then it would not share this logger, so a
        // send failure on a payment path would be missing from app.log.
        \AfricaGates\Services\CheckoutMailer::using($mailer);
        return $mailer;
    },

    // Admin services
    LogService::class       => fn()=>new LogService(),
    AuditService::class     => fn()=>new AuditService(),
    SettingsService::class  => fn()=>new SettingsService(),
    UploadService::class    => fn()=>new UploadService(),
    \AfricaGates\Admin\Controllers\PartnerOrgsController::class => fn(ContainerInterface $c)=>new \AfricaGates\Admin\Controllers\PartnerOrgsController($c->get(Twig::class), $c->get(\AfricaGates\Admin\Services\AuditService::class), $c->get(PaymentService::class), $c->get(UploadService::class)),
    AdminValidator::class   => fn()=>new AdminValidator(),
    AuthService::class      => fn(ContainerInterface $c)=>new AuthService($c->get(AuditService::class)),

    // Public controllers
    HomeController::class        => fn(ContainerInterface $c)=>new HomeController($c->get(Twig::class), $c->get(CacheService::class)),
    ApiController::class         => fn(ContainerInterface $c)=>new ApiController($c->get(CacheService::class), $c->get(ProfileService::class), $c->get(AwardService::class), $c->get(VoteService::class), $c->get(OtpService::class), $c->get(RateLimitService::class), $c->get(GoogleSheetsService::class), $c->get(CommunityService::class), $c->get(TurnstileService::class), $c->get(FraudService::class), $c->get(EventService::class), $c->get(MilestoneService::class), $c->get(LegacyService::class), $c->get(OpportunityService::class)),
    \AfricaGates\Controllers\HandleController::class => fn(ContainerInterface $c)=>new \AfricaGates\Controllers\HandleController($c->get(Twig::class), $c->get(CommunityService::class)),
    RegistryController::class    => fn(ContainerInterface $c)=>new RegistryController($c->get(Twig::class), $c->get(CacheService::class), $c->get(ProfileService::class), $c->get(RateLimitService::class), $c->get(GoogleSheetsService::class), $c->get(CommunityService::class), $c->get(OtpService::class)),
    AwardsController::class      => fn(ContainerInterface $c)=>new AwardsController($c->get(Twig::class), $c->get(CacheService::class), $c->get(OtpService::class), $c->get(RateLimitService::class)),
    CurrencyService::class        => fn(ContainerInterface $c)=>new CurrencyService($c->get(CacheService::class)),
    ShopController::class         => fn(ContainerInterface $c)=>new ShopController($c->get(Twig::class), $c->get(PaymentService::class), $c->get(CurrencyService::class)),
    JudgesController::class       => fn(ContainerInterface $c)=>new JudgesController($c->get(Twig::class), $c->get(JudgeService::class)),
    UserAccountService::class     => fn()=>new UserAccountService(),
    \AfricaGates\Controllers\LeadController::class => fn(ContainerInterface $c)=>new \AfricaGates\Controllers\LeadController($c->get(Twig::class), $c->get(UserAccountService::class), $c->get(\AfricaGates\Admin\Services\AuditService::class)),
    // Explicit, not autowired: PHP-DI fills an optional `= null` parameter with its DEFAULT, so
    // an autowired Love Exchange controller had no mailer (no private link was ever emailed) and
    // no account reader (a signed-in member was a guest to the Exchange waiting list).
    // Love Exchange is a module (src/LoveExchange): its controllers see the host only through
    // its ports, and THIS is where the ports are given their Africa GATES adapters. On its own
    // domain or deployment, these entries are what change (plan §1B).
    \AfricaGates\LoveExchange\Port\Mailer::class => function (ContainerInterface $c) {
        $m = new \AfricaGates\LoveExchange\Host\GatesMailer($c->get(OtpService::class));
        // The module's static services (Launch, the waiting list) ask Module::mailer(); give
        // them the same transport the controllers have, once, when the mailer is first built.
        \AfricaGates\LoveExchange\Module::useMailer($m);
        return $m;
    },
    \AfricaGates\LoveExchange\Port\Throttle::class => fn(ContainerInterface $c) => new \AfricaGates\LoveExchange\Host\GatesThrottle($c->get(\AfricaGates\Services\RateLimitService::class)),
    \AfricaGates\LoveExchange\Port\Identity::class => fn(ContainerInterface $c) => new \AfricaGates\LoveExchange\Host\GatesIdentity($c->get(UserAccountService::class)),
    \AfricaGates\LoveExchange\Port\Audit::class => fn(ContainerInterface $c) => new \AfricaGates\LoveExchange\Host\GatesAudit($c->get(\AfricaGates\Admin\Services\AuditService::class)),
    \AfricaGates\LoveExchange\Http\PublicController::class => fn(ContainerInterface $c)=>new \AfricaGates\LoveExchange\Http\PublicController($c->get(Twig::class),
        $c->get(\AfricaGates\LoveExchange\Port\Throttle::class), $c->get(\AfricaGates\LoveExchange\Port\Mailer::class), $c->get(\AfricaGates\LoveExchange\Port\Identity::class)),
    \AfricaGates\LoveExchange\Http\ReportsController::class => fn(ContainerInterface $c)=>new \AfricaGates\LoveExchange\Http\ReportsController($c->get(Twig::class),
        $c->get(\AfricaGates\LoveExchange\Port\Identity::class)),
    \AfricaGates\LoveExchange\Http\OversightController::class => fn(ContainerInterface $c)=>new \AfricaGates\LoveExchange\Http\OversightController($c->get(Twig::class),
        $c->get(\AfricaGates\LoveExchange\Port\Identity::class)),
    \AfricaGates\LoveExchange\Http\StationsController::class => fn(ContainerInterface $c)=>new \AfricaGates\LoveExchange\Http\StationsController($c->get(Twig::class),
        $c->get(\AfricaGates\LoveExchange\Port\Identity::class)),
    \AfricaGates\LoveExchange\Http\ConsoleController::class => fn(ContainerInterface $c)=>new \AfricaGates\LoveExchange\Http\ConsoleController($c->get(Twig::class),
        $c->get(\AfricaGates\LoveExchange\Port\Audit::class), $c->get(\AfricaGates\LoveExchange\Port\Identity::class)),
    \AfricaGates\Controllers\VolunteerController::class => fn(ContainerInterface $c)=>new \AfricaGates\Controllers\VolunteerController($c->get(Twig::class), $c->get(UserAccountService::class), $c->get(OtpService::class)),
    \AfricaGates\Controllers\NomineeProfileController::class => fn(ContainerInterface $c)=>new \AfricaGates\Controllers\NomineeProfileController($c->get(Twig::class), $c->get(UserAccountService::class)),
    \AfricaGates\Controllers\AccountSwitchController::class => fn(ContainerInterface $c)=>new \AfricaGates\Controllers\AccountSwitchController($c->get(Twig::class), $c->get(UserAccountService::class), $c->get(RateLimitService::class)),
    AccountController::class      => fn(ContainerInterface $c)=>new AccountController($c->get(Twig::class), $c->get(UserAccountService::class), $c->get(OtpService::class), $c->get(RateLimitService::class), $c->get(CommunityService::class)),
    LeaderboardController::class => fn(ContainerInterface $c)=>new LeaderboardController($c->get(Twig::class)),
    ResultsController::class     => fn(ContainerInterface $c)=>new ResultsController($c->get(Twig::class), $c->get(CommunityService::class)),
    LegacyController::class      => fn(ContainerInterface $c)=>new LegacyController($c->get(Twig::class)),
    OpportunityController::class => fn(ContainerInterface $c)=>new OpportunityController($c->get(Twig::class), $c->get(CacheService::class), $c->get(OpportunityService::class)),
    EventsController::class      => fn(ContainerInterface $c)=>new EventsController($c->get(Twig::class), $c->get(CacheService::class), $c->get(OtpService::class), $c->get(PaymentService::class), $c->get(RateLimitService::class)),
    BlogController::class        => fn(ContainerInterface $c)=>new BlogController($c->get(Twig::class), $c->get(CacheService::class), $c->get(CommunityService::class)),
    GatedFormController::class   => fn(ContainerInterface $c)=>new GatedFormController($c->get(Twig::class)),
    FormController::class        => fn(ContainerInterface $c)=>new FormController($c->get(Twig::class), $c->get(RateLimitService::class)),
    NominationController::class  => fn(ContainerInterface $c)=>new NominationController($c->get(Twig::class), $c->get(CacheService::class), $c->get(AwardService::class), $c->get(RateLimitService::class), $c->get(GoogleSheetsService::class), $c->get(CommunityService::class), $c->get(OtpService::class)),
    PartnerController::class     => fn(ContainerInterface $c)=>new PartnerController($c->get(Twig::class), $c->get(RateLimitService::class), $c->get(GoogleSheetsService::class), $c->get(OtpService::class), $c->get(PaymentService::class), $c->get(StatsService::class)),
    PaymentController::class     => fn(ContainerInterface $c)=>new PaymentController($c->get(PaymentService::class), $c->get(Twig::class), $c->get(\Psr\Log\LoggerInterface::class), $c->get(RateLimitService::class)),
    ShopCheckoutController::class => fn(ContainerInterface $c)=>new ShopCheckoutController($c->get(PaymentService::class), $c->get(Twig::class), $c->get(OtpService::class), $c->get(\Psr\Log\LoggerInterface::class), $c->get(RateLimitService::class)),
    // Gee gets the SUPPORT agent too. Gee is on every page and the support desk is
    // on one, so the assistant a stuck person actually meets is nearly always Gee
    // — same agent, same tools, same session-scoped identity as /support. See the
    // GuideController class note for what is deliberately NOT relaxed.
    GuideController::class        => fn(ContainerInterface $c)=>new GuideController(
        $c->get(GuideService::class),
        $c->get(RateLimitService::class),
        $c->get(\Psr\Log\LoggerInterface::class),
        new \AfricaGates\Services\SupportAgentService(
            $c->get(\AfricaGates\Services\AiService::class),
            new \AfricaGates\Services\SupportTicketService($c->get(OtpService::class))
        )
    ),
    \AfricaGates\Controllers\OrgDashboardController::class => fn(ContainerInterface $c)=>new \AfricaGates\Controllers\OrgDashboardController($c->get(Twig::class), $c->get(PaymentService::class), $c->get(RateLimitService::class), $c->get(UploadService::class)),

    // A vendor's photographs of what they sell. UploadService because every byte goes
    // through the one sniff-and-re-encode path; rate limiter because the cost being limited
    // is disk and image decoding rather than requests.
    \AfricaGates\Controllers\StandPhotoController::class => fn(ContainerInterface $c)=>new \AfricaGates\Controllers\StandPhotoController($c->get(UploadService::class), $c->get(RateLimitService::class)),

    // Vendors applying for stands. Rate limiter injected because the form CREATES ACCOUNTS
    // for people who are not signed in, which is the one public endpoint here worth abusing.
    \AfricaGates\Controllers\StandApplyController::class => fn(ContainerInterface $c)=>new \AfricaGates\Controllers\StandApplyController($c->get(Twig::class), $c->get(RateLimitService::class)),

    // Organisations applying to raise gifts. Rate limited for the same reason as the vendor
    // form: the half worth abusing is the one that creates accounts.

    \AfricaGates\Admin\Controllers\StandsController::class => fn(ContainerInterface $c)=>new \AfricaGates\Admin\Controllers\StandsController($c->get(Twig::class), $c->get(\AfricaGates\Admin\Services\AuditService::class)),
    DonationController::class     => fn(ContainerInterface $c)=>new DonationController($c->get(PaymentService::class), $c->get(Twig::class), $c->get(RateLimitService::class), $c->get(OtpService::class), $c->get(\Psr\Log\LoggerInterface::class)),
    PaidVoteController::class     => fn(ContainerInterface $c)=>new PaidVoteController($c->get(PaymentService::class), $c->get(Twig::class), $c->get(RateLimitService::class), $c->get(\Psr\Log\LoggerInterface::class)),
    \AfricaGates\Admin\Controllers\AssistantController::class => fn(ContainerInterface $c)=>new \AfricaGates\Admin\Controllers\AssistantController($c->get(Twig::class), $c->get(RateLimitService::class), $c->get(\Psr\Log\LoggerInterface::class)),
    FlierController::class        => fn(ContainerInterface $c)=>new FlierController($c->get(Twig::class), new \AfricaGates\Services\FlierService()),
    \AfricaGates\Controllers\ShareVideoController::class => fn(ContainerInterface $c)=>new \AfricaGates\Controllers\ShareVideoController($c->get(Twig::class), new \AfricaGates\Services\FlierService()),
    // No dependencies: it reads the cycle straight from the DB and draws. Bound
    // explicitly anyway, because every other controller here is.
    \AfricaGates\Controllers\CountdownController::class => fn(ContainerInterface $c)=>new \AfricaGates\Controllers\CountdownController(),
    \AfricaGates\Controllers\HonourController::class  => fn(ContainerInterface $c)=>new \AfricaGates\Controllers\HonourController($c->get(Twig::class)),
    \AfricaGates\Admin\Controllers\InvitesController::class => fn(ContainerInterface $c)=>new \AfricaGates\Admin\Controllers\InvitesController($c->get(Twig::class)),
    \AfricaGates\Controllers\EmailPrefsController::class => fn(ContainerInterface $c)=>new \AfricaGates\Controllers\EmailPrefsController($c->get(Twig::class)),
    \AfricaGates\Controllers\DiscoverController::class => fn(ContainerInterface $c)=>new \AfricaGates\Controllers\DiscoverController($c->get(Twig::class)),
    \AfricaGates\Controllers\AdsController::class => fn(ContainerInterface $c)=>new \AfricaGates\Controllers\AdsController($c->get(Twig::class), $c->get(UserAccountService::class), $c->get(RateLimitService::class), $c->get(UploadService::class)),
    // Support assistant. The agent gets AiService (Groq + Gemini, whichever the
    // admin configured) and the ticket service; the ticket service gets the
    // mailer so an escalation can actually reach somebody.
    \AfricaGates\Controllers\SupportController::class => fn(ContainerInterface $c)=>new \AfricaGates\Controllers\SupportController(
        $c->get(Twig::class),
        new \AfricaGates\Services\SupportAgentService(
            $c->get(\AfricaGates\Services\AiService::class),
            new \AfricaGates\Services\SupportTicketService($c->get(OtpService::class))
        ),
        new \AfricaGates\Services\SupportTicketService($c->get(OtpService::class)),
        $c->get(RateLimitService::class),
        // The one gateway client, so the help desk's repair asks the same object every
        // other payment path does (SupportContext::withPayments).
        $c->get(PaymentService::class)
    ),
    // Refunds. Gets the mailer so the buyer is told, and the auditor because
    // money leaving needs a name against it.
    \AfricaGates\Admin\Controllers\RefundsController::class => fn(ContainerInterface $c)=>new \AfricaGates\Admin\Controllers\RefundsController(
        $c->get(Twig::class),
        $c->get(OtpService::class),
        $c->get(AuditService::class)
    ),
    // Vote delivery. Audited, because delivering writes to a public tally and
    // "who did this and when" has to be answerable months later.
    \AfricaGates\Admin\Controllers\VoteDeliveryController::class => fn(ContainerInterface $c)=>new \AfricaGates\Admin\Controllers\VoteDeliveryController(
        $c->get(Twig::class),
        $c->get(AuditService::class)
    ),
    // Vote recovery — same reason, one step further. This one mints votes on behalf
    // of people who never got their code, so the audit line is the record of who
    // prepared a batch and, separately, who agreed to it.
    // The door. Wired explicitly for the rate limiter: autowiring a nullable dependency
    // gives null, and a limiter that is silently absent is a limiter that is not there —
    // which on this endpoint means an unmetered name-lookup oracle behind a link that is
    // meant to be shared into a group chat.
    \AfricaGates\Controllers\DoorController::class => fn(ContainerInterface $c)=>new \AfricaGates\Controllers\DoorController(
        $c->get(Twig::class),
        $c->get(\AfricaGates\Services\RateLimitService::class)
    ),
    \AfricaGates\Admin\Controllers\VoteRecoveryController::class => fn(ContainerInterface $c)=>new \AfricaGates\Admin\Controllers\VoteRecoveryController(
        $c->get(Twig::class),
        $c->get(AuditService::class)
    ),
    // The support queue. Gets the ticket service so a staff reply travels the
    // same path as an automated one — mailed, and recorded on the member's thread.
    // Payment triage. Gets the audit service so a repair — which confirms orders and
    // moves money — is recorded against the admin who pressed the button.
    \AfricaGates\Admin\Controllers\PaymentsTriageController::class => fn(ContainerInterface $c)=>new \AfricaGates\Admin\Controllers\PaymentsTriageController(
        $c->get(Twig::class),
        $c->get(\AfricaGates\Admin\Services\AuditService::class)
    ),
    // Judging interviews. Takes the mailer and the SMS gateway because an invitation that
    // reaches nobody is the whole failure mode of an appointment — and the audit service,
    // because publishing a nominee's recorded words to the panel is a decision with a
    // person's name on it.
    \AfricaGates\Admin\Controllers\InterviewsController::class => fn(ContainerInterface $c)=>new \AfricaGates\Admin\Controllers\InterviewsController(
        $c->get(Twig::class),
        $c->get(\AfricaGates\Admin\Services\AuditService::class),
        $c->get(OtpService::class),
        \AfricaGates\Services\SmsService::boot()
    ),
    // Nominee campaigns. The mailer for test sends and the real thing; AuditService
    // because "who pressed send on the mail to eight hundred people" is a question that
    // gets asked afterwards.
    \AfricaGates\Judge\Controllers\EvidenceController::class => fn()=>new \AfricaGates\Judge\Controllers\EvidenceController(),
    \AfricaGates\Admin\Controllers\PayoutsController::class => fn(ContainerInterface $c)=>new \AfricaGates\Admin\Controllers\PayoutsController(
        $c->get(Twig::class),
        $c->get(\AfricaGates\Admin\Services\AuditService::class)
    ),
    \AfricaGates\Admin\Controllers\CommunityReturnController::class => fn(ContainerInterface $c)=>new \AfricaGates\Admin\Controllers\CommunityReturnController(
        $c->get(Twig::class),
        $c->get(\AfricaGates\Admin\Services\AuditService::class)
    ),
    \AfricaGates\Admin\Controllers\CampaignsController::class => fn(ContainerInterface $c)=>new \AfricaGates\Admin\Controllers\CampaignsController(
        $c->get(Twig::class),
        $c->get(\AfricaGates\Admin\Services\AuditService::class),
        $c->get(OtpService::class)
    ),
    \AfricaGates\Controllers\InterviewController::class => fn(ContainerInterface $c)=>new \AfricaGates\Controllers\InterviewController(
        $c->get(Twig::class)
    ),
    // The nominee questionnaire. Same shape as interviews: the mailer and SMS gateway,
    // because a questionnaire nobody is told about is a table nobody fills in.
    \AfricaGates\Admin\Controllers\QuestionnairesController::class => fn(ContainerInterface $c)=>new \AfricaGates\Admin\Controllers\QuestionnairesController(
        $c->get(Twig::class),
        $c->get(\AfricaGates\Admin\Services\AuditService::class),
        $c->get(OtpService::class),
        \AfricaGates\Services\SmsService::boot()
    ),
    \AfricaGates\Controllers\MyWorkController::class => fn(ContainerInterface $c)=>new \AfricaGates\Controllers\MyWorkController(
        $c->get(Twig::class)
    ),
    \AfricaGates\Admin\Controllers\SupportController::class => fn(ContainerInterface $c)=>new \AfricaGates\Admin\Controllers\SupportController(
        $c->get(Twig::class),
        new \AfricaGates\Services\SupportTicketService($c->get(OtpService::class))
    ),
    // Nominee page claiming. Gets the mailer AND the SMS gateway, because §5 of
    // docs/CLAIM-FAIRNESS-AND-FRAUD.md turns on reaching a channel the claimant could
    // not control — with email alone the fan-out cannot do the one job it exists for.
    // The ticket service so a HELD claim lands in front of a person rather than
    // stopping at a message on a page, and RateLimitService so a farmer cannot walk a
    // whole category (§4, attacker 5).
    \AfricaGates\Controllers\ClaimController::class => fn(ContainerInterface $c)=>new \AfricaGates\Controllers\ClaimController(
        $c->get(Twig::class),
        new \AfricaGates\Services\NomineeClaimService(
            $c->get(OtpService::class),
            \AfricaGates\Services\SmsService::boot(),
            new \AfricaGates\Services\SupportTicketService($c->get(OtpService::class)),
            $c->get(RateLimitService::class),
        )
    ),
    // The Help Centre reads a corpus of literals in HelpCentre, so it needs
    // nothing but a renderer — no cache, no database, no gateway. That is also
    // why /help keeps working on a database that is mid-migration, which is
    // exactly when somebody is most likely to be looking for help.
    \AfricaGates\Controllers\HelpController::class => fn(ContainerInterface $c)=>new \AfricaGates\Controllers\HelpController($c->get(Twig::class)),
    PulseController::class        => fn(ContainerInterface $c)=>new PulseController($c->get(Twig::class), $c->get(CacheService::class), $c->get(ProfileService::class), $c->get(CommunityService::class), $c->get(RateLimitService::class), $c->get(OtpService::class), new \AfricaGates\Services\PulseFeedService(), new \AfricaGates\Services\PulseMediaService($c->get(UploadService::class), new \AfricaGates\Services\R2Service(null, $c->get(\Psr\Log\LoggerInterface::class)), new \AfricaGates\Services\MediaModerationService())),
    VoteController::class        => fn(ContainerInterface $c)=>new VoteController($c->get(Twig::class), $c->get(CacheService::class), $c->get(AwardService::class), $c->get(PaymentService::class)),
    CommunityController::class   => fn(ContainerInterface $c)=>new CommunityController($c->get(Twig::class), $c->get(CommunityService::class), $c->get(CacheService::class), $c->get(OtpService::class), $c->get(RateLimitService::class)),
    JudgeAuthController::class   => fn(ContainerInterface $c)=>new JudgeAuthController($c->get(UserAccountService::class)),
    JudgeBallotController::class => fn(ContainerInterface $c)=>new JudgeBallotController($c->get(Twig::class), $c->get(JudgeService::class)),

    // Admin controllers
    AdminAuthController::class         => fn(ContainerInterface $c)=>new AdminAuthController($c->get(AuthService::class), $c->get(UserAccountService::class)),
    // The mailer is here for ONE thing: emailing a stalled schedule. A run that has
    // stopped cannot report its own stall, so the alert has to leave from a page load.
    AdminDashboardController::class    => fn(ContainerInterface $c)=>new AdminDashboardController($c->get(Twig::class), $c->get(AuditService::class), $c->get(OtpService::class)),
    AdminProfilesController::class     => fn(ContainerInterface $c)=>new AdminProfilesController($c->get(Twig::class), $c->get(AuditService::class)),
    AdminNominationsController::class  => fn(ContainerInterface $c)=>new AdminNominationsController($c->get(Twig::class), $c->get(AuditService::class), $c->get(OtpService::class), $c->get(AwardService::class)),
    AdminModerationController::class   => fn(ContainerInterface $c)=>new AdminModerationController($c->get(Twig::class), $c->get(AuditService::class), $c->get(OtpService::class)),
    AdminProgrammesController::class   => fn(ContainerInterface $c)=>new AdminProgrammesController($c->get(Twig::class), $c->get(AuditService::class), $c->get(CacheService::class)),
    AdminNomineesController::class     => fn(ContainerInterface $c)=>new AdminNomineesController($c->get(Twig::class), $c->get(AuditService::class), $c->get(UploadService::class)),
    \AfricaGates\Admin\Controllers\NomineeImpactController::class => fn(ContainerInterface $c)=>new \AfricaGates\Admin\Controllers\NomineeImpactController($c->get(AuditService::class)),
    AdminLegacyController::class       => fn(ContainerInterface $c)=>new AdminLegacyController($c->get(Twig::class), $c->get(AuditService::class), $c->get(UploadService::class)),
    AdminOpportunitiesController::class=> fn(ContainerInterface $c)=>new AdminOpportunitiesController($c->get(Twig::class), $c->get(AuditService::class)),
    // The mailer is the fourth argument and it is NOT optional in practice: without it, a
    // waiting-list promotion silently offers seats and tells nobody, so the organiser sees
    // four outstanding offers and four people who never heard from them.
    AdminEventsController::class       => fn(ContainerInterface $c)=>new AdminEventsController($c->get(Twig::class), $c->get(AuditService::class), $c->get(CacheService::class), $c->get(OtpService::class)),
    AdminRegistrationsController::class => fn(ContainerInterface $c)=>new AdminRegistrationsController($c->get(Twig::class)),
    AdminDataController::class          => fn(ContainerInterface $c)=>new AdminDataController($c->get(Twig::class)),
    AdminFormsController::class         => fn(ContainerInterface $c)=>new AdminFormsController($c->get(Twig::class), $c->get(AuditService::class)),
    AdminPostsController::class        => fn(ContainerInterface $c)=>new AdminPostsController($c->get(Twig::class), $c->get(AuditService::class), $c->get(CacheService::class), $c->get(CommunityService::class)),
    AdminPartnersController::class     => fn(ContainerInterface $c)=>new AdminPartnersController($c->get(Twig::class), $c->get(AuditService::class)),
    AdminJudgesController::class       => fn(ContainerInterface $c)=>new AdminJudgesController($c->get(Twig::class), $c->get(AuditService::class), $c->get(UploadService::class), $c->get(OtpService::class)),
    AdminWebhooksController::class     => fn(ContainerInterface $c)=>new AdminWebhooksController($c->get(Twig::class), $c->get(AuditService::class)),
    AdminAdminsController::class       => fn(ContainerInterface $c)=>new AdminAdminsController($c->get(Twig::class), $c->get(AuditService::class), $c->get(\AfricaGates\Admin\Services\StaffDirectoryService::class)),
    AdminSettingsController::class     => fn(ContainerInterface $c)=>new AdminSettingsController($c->get(Twig::class), $c->get(SettingsService::class), $c->get(AuditService::class), $c->get(OtpService::class)),
    AdminAwardsPageController::class   => fn(ContainerInterface $c)=>new AdminAwardsPageController($c->get(Twig::class), $c->get(SettingsService::class), $c->get(AuditService::class)),
    AdminMediaController::class        => fn(ContainerInterface $c)=>new AdminMediaController($c->get(Twig::class), $c->get(AuditService::class)),
    \AfricaGates\Admin\Controllers\LegalController::class    => fn(ContainerInterface $c)=>new \AfricaGates\Admin\Controllers\LegalController($c->get(Twig::class), $c->get(AuditService::class)),
    \AfricaGates\Admin\Controllers\ShortlistsController::class => fn(ContainerInterface $c)=>new \AfricaGates\Admin\Controllers\ShortlistsController($c->get(Twig::class), $c->get(AuditService::class)),
    \AfricaGates\Admin\Controllers\StandPresetsController::class => fn(ContainerInterface $c)=>new \AfricaGates\Admin\Controllers\StandPresetsController($c->get(Twig::class), $c->get(AuditService::class)),
    \AfricaGates\Admin\Controllers\AttendeeController::class => fn(ContainerInterface $c)=>new \AfricaGates\Admin\Controllers\AttendeeController($c->get(Twig::class), $c->get(\AfricaGates\Admin\Services\SettingsService::class), $c->get(AuditService::class)),
    \AfricaGates\Admin\Controllers\AiPromptsController::class => fn(ContainerInterface $c)=>new \AfricaGates\Admin\Controllers\AiPromptsController($c->get(Twig::class), $c->get(AuditService::class)),
    \AfricaGates\Admin\Controllers\IntegrityController::class => fn(ContainerInterface $c)=>new \AfricaGates\Admin\Controllers\IntegrityController($c->get(Twig::class)),
    \AfricaGates\Admin\Controllers\DocumentsController::class => fn(ContainerInterface $c)=>new \AfricaGates\Admin\Controllers\DocumentsController($c->get(AuditService::class)),
    \AfricaGates\Admin\Controllers\VendorPolicyController::class => fn(ContainerInterface $c)=>new \AfricaGates\Admin\Controllers\VendorPolicyController($c->get(Twig::class), $c->get(AuditService::class)),
    \AfricaGates\Admin\Controllers\SandboxController::class => fn(ContainerInterface $c)=>new \AfricaGates\Admin\Controllers\SandboxController($c->get(Twig::class), $c->get(AuditService::class)),
    \AfricaGates\Admin\Controllers\AiAssistController::class => fn(ContainerInterface $c)=>new \AfricaGates\Admin\Controllers\AiAssistController($c->get(RateLimitService::class)),
    // The mailer is the fourth argument: without it, restocking a sold-out size changes a
    // number and tells the people who asked to be told nothing.
    AdminProductsController::class     => fn(ContainerInterface $c)=>new AdminProductsController($c->get(Twig::class), $c->get(AuditService::class), $c->get(UploadService::class), $c->get(OtpService::class)),
    // The mailer is the third argument and NOT optional in practice: marking an order shipped
    // without it changes a status and tells the buyer nothing, which is the one state change
    // they are actually waiting on.
    \AfricaGates\Admin\Controllers\ShopStockController::class => fn(ContainerInterface $c)=>new \AfricaGates\Admin\Controllers\ShopStockController($c->get(Twig::class), $c->get(AuditService::class)),
    \AfricaGates\Admin\Controllers\ShopTillController::class => fn(ContainerInterface $c)=>new \AfricaGates\Admin\Controllers\ShopTillController($c->get(Twig::class), $c->get(AuditService::class)),
    \AfricaGates\Admin\Controllers\ShopReportsController::class => fn(ContainerInterface $c)=>new \AfricaGates\Admin\Controllers\ShopReportsController($c->get(Twig::class), $c->get(AuditService::class)),
    AdminShopController::class         => fn(ContainerInterface $c)=>new AdminShopController($c->get(Twig::class), $c->get(AuditService::class), $c->get(OtpService::class), $c->get(PaymentService::class)),
    \AfricaGates\Admin\Controllers\UsersController::class => fn(ContainerInterface $c)=>new \AfricaGates\Admin\Controllers\UsersController($c->get(AuditService::class), $c->get(Twig::class), $c->get(\AfricaGates\Admin\Services\MemberAccountsService::class)),
    \AfricaGates\Admin\Controllers\AuditController::class => fn(ContainerInterface $c)=>new \AfricaGates\Admin\Controllers\AuditController($c->get(Twig::class), $c->get(AuditService::class)),
];
