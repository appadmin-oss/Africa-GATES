# Africa GATES — Codebase Index

> **Continental Cultural Recognition Platform · An Afrovanguard Initiative**
> Navigational map of the codebase. Originally generated 2026-06-24; refreshed 2026-07-23
> to cover the Batch 3 wave (contact channels, share links, webhooks, member area, community v2,
> AI-everywhere) and the follow-on admin-AI features (assistant, triage, dedup/merge, galleries);
> **refreshed again 2026-08-22** for the interview-bot subsystem — see **§14**, which §1–§13
> predate entirely.
> Pair it with `README.md` (deployment), the Batch 3 design at
> `docs/superpowers/specs/2026-07-04-batch3-design.md`, and the redesign plan at
> `docs/superpowers/specs/2026-06-20-sitewide-redesign-plan.md`.

---

## 1. What this is

A server-rendered PHP web application for running continental cultural-recognition awards:
public **profiles/registry**, **nominations → voting → expert judging → winners** per award
cycle, a **Continental Power Index (CPI)** leaderboard, **payments** (paid votes, event
tickets, donations, a small shop), a **community/Pulse** layer (threads, comments, cheers),
**content** (blog, events, opportunities, a legacy vault), an **admin back-office**, and a
**judge portal**.

### Stack
- **PHP ≥ 8.4** (per `composer.json`; note README says 8.1+ — see Findings)
- **Slim 4** (routing/PSR-7) · **slim/twig-view** (Twig 3 templates)
- **Eloquent / Illuminate\Database (Capsule)** used as a **query builder** (no `Models/` dir; tables are addressed directly with the `gates_` prefix)
- **PHP-DI 7** container · **Monolog** logging · **PHPMailer** (Brevo SMTP)
- **Intervention/Image** (uploads) · **Respect/Validation** · **Symfony Console** (CLI) · **Ramsey/UUID** · **League/CSV** · **Guzzle**
- **MySQL 8** in production, **SQLite** zero-config fallback for local dev
- Frontend: vanilla JS + Alpine.js + Lottie; CSS mid-migration to a modular system

---

## 2. How to run

```bash
# Local dev (SQLite, zero-config)
composer install
cp .env.example .env          # set DB_DRIVER=sqlite and APP_ENV=development
php database/setup-sqlite.php # seeds 20 profiles, 40 nominees, 2,400+ votes, etc.
cd public && php -S 127.0.0.1:8000

# Tests
composer run test             # = phpunit, config in phpunit.xml.dist (strict: failOnWarning/failOnRisky)
scripts/mysql-parity.sh       # the same suite against REAL MySQL — installs and starts one

# Production (MySQL) — see README.md §Quick Start
php bin/console db:migrate --with-seed-admin --with-seed-rubric
```

Document root must point at `public/`. CLI entry for jobs is `bin/console` (Symfony Console).

**The parity run is not optional reading.** The default suite is in-memory SQLite, and
production is MySQL 8 — real `ENUM`s, integer widths, strict mode, `ONLY_FULL_GROUP_BY`.
Every trap in `CLAUDE.md`'s opening list is invisible without it, and it had never been run
in a container because the documentation gave a command and no way to get a server.
`scripts/mysql-parity.sh` is both halves; budget forty minutes and read the count rather
than the exit code.

---

## 3. Request lifecycle & entry points

```
Apache .htaccess (rewrite → index.php; deny .env/uploads exec)
  └─ public/index.php          load env, boot Capsule (setAsGlobal), build DI container, start session, mint CSRF
       └─ middleware stack (outer → inner):
            RoutingMiddleware → TwigMiddleware → SecurityHeadersMiddleware
            → CsrfMiddleware → BodyParsingMiddleware → ErrorMiddleware
       └─ src/routes.php        the route table (the single most important file to read)
            └─ Controllers       constructor-injected via DI closures in config/container.php
```

- **Front controller:** `public/index.php` — env parsing (with malformed-file fallback), Capsule bootstrap, container init, secure session cookies (HttpOnly, SameSite=Lax, Secure on HTTPS, 7-day), CSRF token mint, `APP_BASE_PATH` subpath support.
- **Routing spine:** `src/routes.php` — all routes; route groups carry middleware.
- **DI wiring:** `config/container.php` — ~40 services + every controller registered as factory closures; Twig globals (CSRF token, session flags, flash, announcement, asset version); Monolog → `var/logs/app.log`.
- **DB config:** `config/database.php` — switches MySQL/SQLite on `DB_DRIVER`; auto-creates the SQLite file.
- **Errors:** `src/Handlers/ErrorHandler.php` — JSON vs HTML negotiation; stack traces sealed off in production (triple-gated via `Support/Environment`).

---

## 4. Directory map

```
africa-gates/
├─ public/                 web root
│  ├─ index.php            front controller          router.php  (php -S dev router)
│  ├─ .htaccess            rewrite + security        uploads/.htaccess (3-layer exec block)
│  └─ assets/              css/ (legacy + modular), js/, img/, lottie/
├─ src/
│  ├─ routes.php           ★ the route table
│  ├─ Controllers/         public controllers (Home, Vote, Nomination, Awards, Registry,
│  │                        Leaderboard, Legacy, Opportunity, Blog, Events, Guide, Partner,
│  │                        Pulse, Community, Shop, ShopCheckout, Payment, Donation, Api)
│  ├─ Services/            domain logic (see §6)
│  ├─ Admin/               back-office module: Controllers/ Middleware/ Services/
│  ├─ Judge/               judge portal: Controllers/ Services/ Middleware/
│  ├─ Middleware/          CsrfMiddleware, SecurityHeadersMiddleware
│  ├─ Handlers/            ErrorHandler
│  ├─ Console/             Commands/ (CLI) + CronLog
│  └─ Support/             Session, Html, Environment, Assets, CronGuard, Assets
├─ templates/              Twig: layout/, pages/, admin/, judge/, partials/
├─ database/              *.sql schema (MySQL + sqlite-*), migrations/*.php, setup/seed scripts
├─ config/                container.php, database.php, AfricaGATES_AppScript.gs
├─ deploy/cloudflare/    the Cron Trigger Worker that drives /__cron/run (see §16)
├─ tests/Unit/            PHPUnit (in-memory SQLite harness)
├─ docs/                  this file, redesign spec (redesign-ref/ deleted 8 Oct 2026, owner Q15 — in git history)
└─ bin/console            Symfony Console entry
```

---

## 5. Route table (grouped)

Defined in `src/routes.php`. **~250 route registrations** across the groups below (up from ~115 at
the last index — the Batch 3 wave added share-link, member-account, community-write, gated-form,
forms-builder, and agent-bridge surfaces). Groups and their middleware:

| Group | Middleware | Contents |
|-------|-----------|----------|
| **Public** | (global only) | Home, `/awards`, `/leaderboard`, `/registry`, `/register`, `/legacy`, `/opportunities`, `/events`, `/blog`, `/pulse`, `/nominate` (incl. `?share={token}` prefill), `/vote`, `/partner`, `/community/*`, `/account/*` (member dashboard, sign-in/verify), `/form/{token}` (single-use gated forms), `/f/{key}` (admin-built public forms), legal pages, `/ping`, `robots.txt`, `sitemap.xml` |
| **`/api`** | CSRF (with explicit exemptions) | registry/awards/nominees/leaderboard/dashboard/legacy/opportunities/map-pins (reads); `otp/request`, `vote`, `register`, `nominations`, `nominations/share-link`, `community/{comment,cheer,activity,poll,report}`, `newsletter/subscribe`, `funnel`, `guide`, `agent/gee` (writes) |
| **`/pay`** | CSRF (webhook exempt) | `init`, `callback`, `success`, `webhook` (votes & tickets) |
| **`/shop`** | CSRF | browse, `{slug}`, `checkout`, `callback`, `success` |
| **`/donate`** | CSRF | page, start, `callback`, `success` |
| **`/judge`** | `JudgeAuthMiddleware` | login/OTP, dashboard, `ballot`, `ballot/{programmeId}`, `score/{nomineeId}`, `conflict/{programmeId}` |
| **`/admin`** | `AdminAuthMiddleware` (+ `RoleMiddleware('superadmin')` on judges/admins/settings/cycle/categories/webhooks/legal) | login + magic-link (unauthed), dashboard, `assistant` (AI copilot), `moderation` queue, `data` explorer, `forms` builder, `registrations`, `webhooks`, `legal`, `users`, and CRUD for profiles, nominations, programmes/cycles, nominees (+ galleries/merge), opportunities, partners, events, posts, legacy, products, media, settings |

CSRF exemptions are explicit and justified: `/api/otp/request`, `/api/vote`, `/pay/webhook`,
`/api/agent/gee` (bearer-authenticated inbound agent bridge). Other `/api` writes fail-closed on
same-origin. Community write endpoints (comment/thread/poll-vote/cheer/report) additionally require a
signed-in member — guests get a 401→login redirect.

---

## 6. Module index

### Public controllers (`src/Controllers/`)
Thin HTTP layer; delegate to services. Home aggregates stats/leaderboard/featured/legacy/events/posts (heavily cached). `ApiController` is the JSON surface.

### Services (`src/Services/`) — the domain core
| Service | Responsibility |
|---------|----------------|
| `VoteService` | Cast/validate/record a vote; OTP-bound, idempotent, transactional |
| `BonusVoteService` | Redeem paid bonus votes from confirmed donations; capped vs organic |
| `AwardService` / `NomineeScoringService` | Award programmes/cycles/categories; per-category scoring |
| `CpiService` | Pure-math Continental Power Index (no I/O) |
| `RuleEngine` | Layered rule resolution (global → programme → cycle): weights, quorum, caps |
| `FraudService` | Per-vote fraud signal scoring (pre-cast) |
| `CollusionService` | Cluster-level fraud rings (shared device/IP, timing burst) — advisory |
| `SnapshotService` | Tamper-evident hash-chained standings snapshots |
| `MilestoneService` | Vote-milestone notifications |
| `PaymentService` | Paystack + Flutterwave init/verify/webhook-signature facade |
| `CommunityService` | Threads, comments, cheers, activity feed |
| `SpamService` / `TurnstileService` | Heuristic + AI moderation; Cloudflare bot check |
| `OtpService` | Email OTP issue/verify (PHPMailer/Brevo, loud-fail in prod) |
| `Notifier` | Channel router — picks email/SMS/WhatsApp per available contact; branded mail |
| `SmsService` | Outbound SMS (Twilio) + WhatsApp (Meta WA Cloud / Twilio); off by default, `gates_messages` audit |
| `RateLimitService` | Per-IP/action sliding-window throttle (atomic, TOCTOU-safe); backs the invisible AI budget |
| `QueueService` | Durable `gates_jobs` queue for slow side-effects (SMS/WA retry, AI triage, sheet sync) |
| `WebhookService` | Outbound event webhooks (full catalog, HMAC-signed, `gates_webhooks`/`gates_webhook_deliveries`) |
| `GoogleSheetsService` | Best-effort sync to the Apps Script endpoint |
| **AI —** `AiService` | Pluggable provider gateway, JSON mode, graceful degrade; the ROUTE comes from `AiCapability`, and this key order is only the tail once a route is spent |
| `AiCapability` | The registry: every AI feature declared as data — tier, pinned `provider:model`, fallback ladder, budgets, advisory. The lead provider is `ai_primary` in Settings (Gemini by default); `door.name_pronounce` names OpenAI for itself and `evidence.analyse` names Gemini |
| `AiHelper` | Small typed helpers over `AiService` (classify/summarize/suggest) |
| `AiFilterService` | Plain-English → whitelisted admin list filters (nominations desk) |
| `GuideService` | "Gee" the site guide — `AiService` chain + cached `siteState()` snapshot + optional Make agent bridge; scripted fallback |
| `NominationTriageService` | Advisory review-at-scale triage (quality score + summary) → `gates_nomination_insights` |
| `NominationFeedbackService` | Closes the nominator feedback loop (every nomination gets a response) |
| `MergeSuggestionService` / `MergeService` | Detect probable-duplicate nominees; merge them (fixes vote-splitting) |
| `SpamService` / `TurnstileService` | Heuristic + AI moderation (admin-tunable thresholds); Cloudflare bot check |
| **Members / commerce —** `UserAccountService` | Public member accounts (`gates_users`): register/verify/login, distinct from admins/judges |
| `MemberActivityService` | Read-only member-dashboard aggregation (my votes/nominations/links/activity) |
| `NominationLinkService` | Shareable prefill nomination links (`gates_nomination_links`, tokened, expiring) |
| `PointsService` | Signed-delta points ledger (`gates_points_ledger`) |
| `PaidVoteService` | Paid voting business model (admin-toggleable, off by default) |
| `CurrencyService` / `ShopPricing` | NGN base prices; display conversion + regional shop tiers |
| `FormService` / `GatedFormService` | Admin form-builder engine; single-use gated forms for nominees/judges |
| `LegalService` | Editable legal/policy documents (`gates_legal_docs`) |
| `MigrationRunner` | Applies all schema files + dated PHP migrations (used by `db:migrate`) |
| `ProfileService`, `LegacyService`, `OpportunityService`, `EventService`, `StatsService`, `CacheService` | Feature/data services |

### Admin module (`src/Admin/`)
- **Middleware:** `AdminAuthMiddleware` (session gate, fail-closed), `RoleMiddleware` (superadmin gate).
- **Services:** `AuthService` (login + per-IP/per-account lockout + magic links + session rotation), `AuditService` (`gates_audit_log`), `SettingsService` (`gates_settings` key/value), `LogService`, `UploadService` (finfo magic-byte validation + re-encode), `Validator` (Respect wrapper).
- **Controllers (25):** CRUD/back-office — Dashboard, Profiles, Nominations, Nominees (+ galleries,
  merge, AI dedup scan, plain-English filter), Programmes, Judges, Opportunities, Partners, Events,
  Posts, Legacy, Products, Media, AwardsPage, Admins, Users (member points), Registrations, Settings,
  Auth — plus the Batch 3 additions: **`AssistantController`** (`/admin/assistant` AI copilot grounded
  with live read-only stats), **`AiAssistController`** (shared drafting/prose helpers used across the
  console), **`ModerationController`** (community moderation queue + AI re-check), **`WebhooksController`**
  (outbound endpoints), **`FormsController`** (form builder + submissions), **`DataController`** (read-only
  data explorer), **`LegalController`** (policy-doc editor). Every mutating action is audit-logged.

### Judge portal (`src/Judge/`)
Email/OTP login → session. `JudgeService::canScore()` gates scoring on: judge active, assigned to programme, nominee on ballot, cycle in `judging` phase, no declared conflict-of-interest. Scores are per (judge, nominee, criterion), clamped 0–10; only complete scorecards count toward quorum.

### Console (`src/Console/Commands/`)
`MigrateCommand` (db:migrate), `CycleAdvanceCommand` (hourly phase advance + winner promotion),
`CpiRecomputeCommand`, `CollusionScanCommand`, `AdminCreateCommand`, `CacheClearCommand`,
`PaymentReconcileCommand` (`payments:reconcile` — re-verify stale `pending` orders/donations),
`PrivacyPurgeCommand` (`privacy:purge` — PII retention purge, gated on `RETAIN_*`),
`PrivacyEraseUserCommand` (`privacy:erase` — right-to-erasure for a single member).

### Support (`src/Support/`)
`Session::rotate()` (fixation defense), `Html::sanitize()` (allowlist DOM-walk for admin rich text),
`Environment` (production error-detail sealing), `CronGuard` (flock single-instance),
`Assets` (cache-bust token — **now implemented + wired**, see §12), `Paginator` (shared count/fetch +
numbered pagination), `Filters` (list-filter parse/validate), `Phone` (E.164 normalize/validate for
SMS/WhatsApp), `Reference` (enterprise `AGN-YYYY-XXXXXX-C` nomination references), `Regions`
(structured country → state/region data).

---

## 7. Data model (`gates_*` tables)

No ORM models — the schema lives in `database/*.sql` (base `schema.sql` + `admin-schema.sql` +
`community-schema.sql`, with `sqlite-schema.sql` parity for the test harness) and is evolved by
`database/migrations/*.php` (tracked in `gates_migrations`, idempotent, driver-aware MySQL/SQLite).
**~65 `gates_*` tables.**

- **Identity / admin / members:** `gates_profiles`, `gates_users` (public member accounts),
  `gates_admins`, `gates_magic_links`, `gates_audit_log`, `gates_admin_settings`, `gates_settings`,
  `gates_uploads`, `gates_points_ledger`
- **Awards / voting:** `gates_award_programmes`, `gates_award_cycles`, `gates_award_categories`,
  `gates_nominees`, `gates_votes`, `gates_nominations`, `gates_nomination_drafts`,
  `gates_nomination_links` (share prefill), `gates_nomination_insights` (AI triage), `gates_otp_tokens`
- **Judging:** `gates_judges`, `gates_judge_criteria`, `gates_judge_criteria_scores`,
  `gates_judge_coi`, `gates_judge_notes`
- **Integrity / jobs:** `gates_vote_snapshots` (hash-chained), `gates_cycle_transitions`,
  `gates_jobs`, `gates_rule_sets`, `gates_collusion_findings`, `gates_fraud_scores`,
  `gates_vote_milestones`, `gates_cron_log`
- **Messaging / webhooks:** `gates_messages` (SMS/WA delivery audit), `gates_mail_log`,
  `gates_webhooks`, `gates_webhook_deliveries`, `gates_newsletter`
- **Payments / commerce:** `gates_donations` (votes/tickets/donations). Shop `gates_products` /
  `gates_orders` are defined in the shop migration (not the base schema; the test harness creates
  them in `setUp`).
- **Community:** `gates_threads`, `gates_comments`, `gates_cheers`, `gates_activity`, `gates_polls`,
  `gates_poll_votes`, `gates_reports`, `gates_reposts`, `gates_follows`, `gates_bookmarks`,
  `gates_moderation_log`
- **Content / forms:** `gates_posts`, `gates_site_events`, `gates_event_registrations`,
  `gates_legacy_events`, `gates_opportunities`, `gates_partner_enquiries`, `gates_legal_docs`,
  `gates_forms`, `gates_form_submissions`, `gates_form_tokens`
- **Infra / analytics:** `gates_cache`, `gates_rate_limits`, `gates_cpi_history`,
  `gates_funnel_events`, `gates_migrations`

---

## 8. Domain deep-dives

### Cycle lifecycle
`upcoming → nominations → voting → judging → results → archived`. Nominations and voting are
**mutually exclusive**. `CycleAdvanceCommand` advances **one step per run** (so a missed cron
can't skip voting), is forward-only, logs to `gates_cycle_transitions`, and on entry to
`results` promotes winners/runners-up by **CPI rank** (subject to judge quorum).

### CPI scoring
`CpiService` is pure math (unit-tested). Category/nominee score = **45% community + 55% judges**,
scaled 0–1000. Community component normalizes over **organic votes only** (`organic_vote_count`)
— **purchased bonus votes never move rank**; they only bump the public `vote_count`. Judge side
counts **complete scorecards only**; nominees below `min_judges_per_nominee` (default 2) are
ineligible for promotion. Weights/quorum/caps come from `RuleEngine` (global → programme → cycle).
*(Profile-level leaderboard CPI and the README's "6-factor" table may have drifted from the code —
see Findings.)*

### Voting integrity
`VoteService::castVote()` runs in a transaction with a row-locked OTP token: OTP is bound to a
specific (nominee, award); idempotency keys are **scoped per voter**; one vote per (email,
category) is enforced by a UNIQUE constraint *and* a code check; the OTP is consumed **only on
success**. `FraudService` pre-scores each attempt; `CollusionService` finds rings post-hoc
(advisory, never auto-voids). `SnapshotService` hash-chains standings so any later tampering breaks
the chain — a `UNIQUE (prev_hash)` makes a link extendable exactly once, so two concurrent captures
cannot fork the chain into something that reports itself as tampered with forever. The chain is
**read**: `bin/console standings:verify` walks it (chunked, non-zero exit on a break), and the
06:00 maintenance task `chain` runs the same walk and fails the cron run when it does not hold.

**Recovering votes the platform dropped.** When a vote code fails to send, the token records it
(`gates_otp_tokens.delivery_state = 'failed'`) — the platform's own admission that it let that person
down. `VoteRecoveryService` derives candidates from those records ONLY; no operator can name a person.
While voting is open it refuses and tells you to re-send instead. After the close a batch needs a
second admin's approval, passes a fraud/IP-cluster screen and a cap (25% of a nominee's verified
votes), lands as ordinary organic votes carrying `recovery_batch_id` + `otp_token_id`, is disclosed
publicly per nominee, and can be voided. The delivery failure rate — the number this feature exists
to serve, and the one that should be falling — leads `/admin/vote-recovery`, above the repair.

> **It was all true except the two parts that make it happen.** Until 2026-08-31 the only route in
> was `bin/console votes:recover`, on a deployment with no SSH — and the command cannot approve
> (its own docblock defers that to "the admin panel", which did not exist), while `apply()` refuses
> anything not `approved`. No batch could reach the tally by any route. Separately, `disclosureFor()`
> — the "disclosed publicly per nominee" above — was called by nothing, so opening a route in without
> it would have been strictly worse than the mechanism staying dead. §20.

Winner promotion breaks a CPI tie on **`organic_vote_count`**, never `vote_count` — the tiebreak is
the last place money could otherwise decide an award, and a true dead heat is logged for a human
rather than settled quietly by row id (`CycleMaterialiser::promoteWinners`).

### Payments (server-authoritative)
Three flows share an idempotent confirm pattern (`WHERE status='pending'` single-row UPDATE,
amount re-verified server-to-server before crediting):
- **`/pay`** — paid votes & tickets. Prices come from a **hardcoded `PaymentController::PRICES`**
  const. Has both browser **callback** and signed **webhook** (Paystack HMAC-SHA512 / Flutterwave hash over the raw body).
- **`/shop`** — `ShopCheckoutController::priceCart()` recomputes every line from `gates_products`
  (client cart amounts are ignored); stock decremented on fulfilment. **Callback only (no webhook).**
- **`/donate`** — donor-chosen amount, **clamped server-side** (₦200–₦5M). **Callback only (no webhook).**

### Integrations
`GoogleSheetsService` + `config/AfricaGATES_AppScript.gs` mirror registrations/nominations/votes/
enquiries to Google Sheets (best-effort, 4s timeout, enqueued off the hot path). Email via
PHPMailer/Brevo with a branded wrapper; falls back to a local log file when SMTP is unset.

---

## 9. Frontend state (mid-redesign)

An approved from-scratch modular CSS rebuild is in progress (see the redesign spec). **Both layers
ship today** and are linked in `templates/layout/gates.twig`:

- **Legacy (still live):** `main.css`, `ui-overhaul.css`, `professional.css`, `redesign-2026.css`, `aurora.css` (judge theme). Retained intentionally until Home/Methodology migrate — **do not delete yet**.
- **New modular:** `base/{tokens,reset,typography}.css`, `components/{nav,footer,loader,auth,gee}.css`, `tokens.motion.css`.
- **JS:** `main.js` (legacy core; some nav code now inert), `admin.js`, `gee.js` (live features), `afg-features.js` (Alpine state + cart).

Per the plan, auth/legal/error/status/help/support/nav/footer/loader are done; Awards/Shop/
Registry/Nominate/Vote/Judges are hybrid-done; **Home, Methodology, and Pulse remain**.

---

## 10. Testing

Harness: `tests/TestCase.php` boots an **in-memory SQLite** DB and loads the three schema files
per test (FK off, UNIQUE enforced); no fixtures, inline seeds. Run with `composer run test`
(strict `failOnWarning`/`failOnRisky`).

**Current status (2026-07-23): `Tests: 437, Assertions: 2306, Failures: 0` — green** (verified this
session with `composer run test`). The suite grew from 171 across the Batch 3 wave. Beyond the
original critical domain (vote, CPI, bonus/paid separation, fraud, collusion, judge scoring/quorum,
cycle transitions/winners, snapshots, nominations, auth, CSRF, rate-limit, queue, cache, milestones,
environment, stats, Twig escaping, HTML sanitization, newsletter, payment reconciliation), the new
tests cover: `Phone` E.164 normalization, `Reference` enterprise nomination refs, `Notifier` channel
routing, `SmsService` config gating, `NominationLinkService` (tokened prefill), `WebhookService`
catalog/signing, `AiFilterService` whitelist sanitization, member erasure, and several controller paths.

**Coverage gaps:** most Twig-rendering controllers, parts of the community layer, shop CRUD, and
some admin operations are still exercised only indirectly.

---

## 11. Audit findings (2026-06-24)

> **Historical snapshot.** These are the 2026-06-24 findings; §12 records their resolution and §13
> the subsequent feature wave. As of 2026-07-23 the suite is green (437 tests) and the High/Medium
> items below are all fixed — read this section for context, not as an open backlog.

Security was separately audited 2026-06-23 (posture **strong**: 0 critical/high; server-authoritative
payments, global CSRF, fail-closed authz, hashed PII, tamper-evident snapshots). The items below are
**architecture / quality / correctness**, not security.

### High
1. **Test suite is red — 8 failing tests, all `AssetsTest`.** `src/Support/Assets.php`'s three
   methods (`collect`, `latestMtime`, `version`) are `return [] / 0 / ''` **stubs** marked
   "implemented next", while `tests/Unit/AssetsTest.php` fully specifies the intended dev/prod
   cache-busting behavior. This is **abandoned test-first work**: the suite is red and
   `composer run test` exits non-zero. The class is also **not wired into `config/container.php`**
   (the `asset_version` Twig global is computed inline), so finishing it needs both implementation
   *and* wiring — or the test+class+intent should be removed. The failing tests are an exact spec
   for the fix. **Evidence:** phpunit output above.

### Medium
2. **No webhook reconciliation for shop orders or donations.** Only `/pay` (votes/tickets) has a
   signed webhook backstop; `/shop` and `/donate` confirm via browser callback only. A dropped
   callback (closed tab, flaky network) leaves the row stuck `pending` with no server-side recovery.
   Consider webhook handlers (reuse the existing pattern) or a reconciliation cron that re-verifies
   stale `pending` rows.
3. **CPI documentation drift (verify against code).** `README.md` documents a 6-factor profile CPI
   (Vote 25% / Verification 20% / Completeness 15% / Activity 15% / Legacy 15% / Reach 10%), but the
   implemented profile rollup appears to be the mean of linked nominees' 45/55 scores with a
   different baseline fallback (50/30/20). Reconcile the README with `CpiService` /
   `NomineeScoringService` so the public methodology matches the math.
4. **PHP version mismatch, docs vs manifest.** `composer.json` requires `php >=8.4`; `README.md`
   and the cPanel guide say "PHP 8.1+". A host on 8.1–8.3 will fail `composer install`. Align the
   docs (or relax the constraint to what's actually supported).

### Low / housekeeping
5. **Duplicated payment-confirmation logic** across `PaymentController`, `ShopCheckoutController`,
   `DonationController` (same idempotent confirm three times). Safe, but a candidate for a shared
   `PaymentReconciler`.
6. **`AdminsController` re-checks `role !== 'superadmin'` inline in 4 methods** instead of using the
   `RoleMiddleware` group pattern that `/admin/judges` already uses. DRY/consistency.
7. **No base admin controller** — ~17 CRUD controllers repeat index/form/save/delete + audit +
   flash boilerplate. Optional extraction.
8. **`ApiController::legacy()` / `opportunities()` instantiate services inline** rather than via DI,
   breaking the otherwise-consistent injection pattern.
9. **Stale `.gitignore` entries.** Lines 12–14 ignore a duplicate snapshot dir/zip that **no longer
   exist** in the tree (verified). Harmless; the lines can be removed.
10. **Legacy CSS cleanup is a *future* task, not now.** `ui-overhaul.css` / `professional.css` /
    `redesign-2026.css` are still linked in `gates.twig` and intentionally retained until the
    redesign reaches Home/Methodology. Revisit (with a visual check) only after those pages migrate.

### Strengths
Clean layered architecture; comprehensive DI; strong, well-tested integrity model (idempotent
voting, organic/paid separation, judge quorum, hash-chained snapshots); server-authoritative
payments; idempotent, driver-aware migrations; consistent audit logging; sealed production errors.

---

## 12. Resolution log (2026-06-24)

The findings above were addressed in the same session they were found:

- **#1 Assets / red suite — FIXED.** Implemented `Support/Assets.php` (`collect`/`latestMtime`/`version`) against its existing tests and wired it into `config/container.php` (dev now cache-busts off the newest mtime across *all* css/js, not one sentinel). Suite is green: **171 tests, 0 failures**.
- **#2 Shop webhook gap — FIXED (reconcile cron).** New additive `payments:reconcile` command (`src/Console/Commands/PaymentReconcileCommand.php`, registered in `bin/console`) re-verifies stale `pending` orders + donations server-to-server and confirms the paid ones, with the same amount-parity + idempotent `WHERE status='pending'` guarantees. It does **not** touch the audited controllers. Covered by `tests/Unit/PaymentReconcileTest.php` (7 tests). Schedule every ~10 min. *Discovery during the fix:* donations were already backstopped by `/pay/webhook` (same `gates_donations` table); only shop orders (`gates_orders`) were exposed.
- **#3 CPI doc drift — FIXED.** README's "6-factor" table replaced with the real 45% community / 55% judge model + 50/30/20 baseline + tier ladder.
- **#4 PHP version — FIXED.** README aligned to 8.4+ (matches `composer.json`).
- **#6 Admin role checks — FIXED.** Removed 4 redundant inline checks in `AdminsController` (the `/admins` route group already enforces superadmin); documented why in the class.
- **#8 ApiController DI — FIXED.** `LegacyService`/`OpportunityService` now constructor-injected.
- **#9 Stale `.gitignore` — FIXED.** Removed the dead snapshot-dir lines.
- **#5 / #7 / #10 — DEFERRED (deliberately).** #5 (centralizing payment-confirm logic) rewrites audited-secure code for cosmetics; #7 (base-controller refactor) is high-churn across ~17 untested controllers; #10 (legacy CSS deletion) would break the live site — those files are still linked in `gates.twig` and must stay until the redesign reaches Home/Methodology. Each is safe to leave and is better done as its own focused change.

**Test-harness note:** `gates_orders`/`gates_products` exist only in the shop migration, not the base `sqlite-*.sql` the harness loads, so `PaymentReconcileTest` creates them in `setUp`. Folding them into `sqlite-schema.sql` would let future shop tests use them without that step (small, optional follow-up).

---

## 13. Feature wave since the last index (Batch 3 + admin-AI · to 2026-07-23)

The design at `docs/superpowers/specs/2026-07-04-batch3-design.md` was executed in priority order,
followed by a wave of admin-AI enhancements. Standing constraints held throughout: MySQL canonical
(every table lands in `schema.sql` + `sqlite-schema.sql` parity + a dated migration), audited
vote/payment paths additive-only, integrations off-by-default and superadmin-configurable with a
graceful local fallback, no hardcoded demo values, and secrets write-only in the admin UI.

**Shipped:**
1. **Contact channels** — nominee contact is now email **or** phone; phones normalized to E.164
   (`Support\Phone`); `Notifier` routes email/SMS/WhatsApp per available contact; `SmsService`
   (Twilio SMS + Meta/Twilio WhatsApp) is off by default with a `gates_messages` delivery audit and
   `QueueService`-backed retry. Never blocks a nomination.
2. **Enterprise references** — `Support\Reference` mints `AGN-YYYY-XXXXXX-C` (Crockford base32 +
   mod-37 check char); legacy `NOM-{id}` still resolves in admin search.
3. **Shareable prefill links** — `NominationLinkService` + `gates_nomination_links` (tokened,
   expiring); `POST /api/v1/nominations/share-link`, `GET /nominate?share={token}`.
4. **Webhook catalog** — `WebhookService` dispatches the full event set post-commit (nomination/
   vote/member/donation/community/moderation/cycle/winner/share-link/partner), ids + masked labels
   only; managed under `/admin/webhooks`.
5. **Member profile autofill** — `templates/partials/member-autofill.twig` one-click fill (reversible,
   editable) across nominate/vote/RSVP forms; server passes fresh session `member{name,email,phone}`.
6. **Member area** — `/account` dashboard: my votes/nominations/share-links/activity, completeness
   meter, onboarding checklist, quick actions (`MemberActivityService`, read-only aggregation).
7. **Community v2** — guests view-only, members post/vote/cheer (401→login for guests); v3-design
   thread/comment templates; report → moderation queue; polls, follows, reposts, bookmarks; AI
   "summarize thread" + composer assist with silent fallback.
8. **AI everywhere** — every feature routes through `AiCapability`'s declared pin and ladder;
   the lead provider is an admin setting (`ai_primary`, Gemini by default) and `AiService`'s own
   key order is only what remains once a route is spent. Gee uses it
   plus a cached `siteState()` snapshot and an optional bidirectional Make-agent bridge
   (`/api/agent/gee`, bearer-auth); `/admin/assistant` copilot grounded with live read-only stats;
   per-IP + global daily AI budget via `RateLimitService` degrades silently to the scripted tier.
9. **AI moderation** — admin-tunable `mod_threshold_quarantine`/`mod_threshold_reject`, member
   reports feed the queue, `/admin/moderation` "AI re-check".
10. **Agentic nominations** — advisory triage job (`NominationTriageService` → `gates_nomination_insights`:
    quality score, summary, duplicate detection) surfaced on the review page; never auto-decides.

**Follow-on admin-AI wave:** AI natural-language nomination filtering (`AiFilterService`,
whitelist-validated), AI-assisted duplicate scan + nominee merge (`MergeSuggestionService` /
`MergeService`, counters vote-splitting), multi-photo nominee galleries, AI profile slugs, and the
ambient admin console copilot (strict-CSP-safe vendored deps).

**Task 11 audit/index pass (2026-07-23):** full suite green (437/2306); new tables carry appropriate
indexes (`gates_messages` on created_at/status, `gates_nomination_links` unique token + expires,
`gates_nomination_insights` PK on nomination_id); this index refreshed to match. Deferred items #5/#7/#10
from §12 remain deliberately open for the reasons stated there.

---

## 14. The interview bot — a participant that is not a person (index pass 2026-08-22)

The largest subsystem to land since §13, and the one §1–§13 above do not mention at all.
It is what closed the gap `InterviewLive` had been honest about for months: *"the AI has no
voice in the room. Occupying a participant seat and putting audio into a Meet call needs a
persistent media process; an extension has neither, and this host has neither."*

The second half of that is still true. This is PHP-FPM on cPanel and it will never hold a
WebRTC session. What changed is that **the media process no longer lives here**.
[Attendee](https://github.com/attendee-labs/attendee) — an open-source bot that joins a
Meet, Zoom or Teams call, records it, transcribes it, and plays audio back into it — runs
on its own host, and this platform talks to it exactly the way it talks to Paystack: an API
key and a URL.

### Files

| File | What it owns |
|---|---|
| `src/Services/AttendeeBot.php` | **Transport only.** HTTP to the Attendee API, request-body construction, state normalisation. No policy. |
| `src/Services/InterviewBot.php` | **The sitting.** `dispatch` / `sweep` / `poll` / `ingestFor` / `turn` / `remove`. |
| `src/Services/InterviewVoice.php` | **The mouth.** ElevenLabs or OpenAI TTS, the clip cache, and the rules for using it. Deliberately *not* `VoiceService`. |
| `src/Services/InterviewGuard.php` | **What the bot may say**, checked before it says it — invention, drift, and harm are three different failures. Every refusal logged. |
| `src/Controllers/InterviewBotController.php` | Attendee's callback. Optional by construction — see below. |
| `database/migrations/2026_09_27_interview_bot.php` | Bot columns on `gates_interviews`. |
| `database/migrations/2026_09_28_interview_guard_log.php` | The refusal log. |
| `database/migrations/2026_09_29_interview_speak_lock.php` | One utterance at a time. |
| `tests/Unit/InterviewBotTest.php`, `tests/Unit/AttendeeBotRequestTest.php`, `tests/Unit/InterviewGuardTest.php` | 69 tests across the bot surface. |

Runbooks: **`docs/INTERVIEW-BOT.md`** (the subsystem), **`docs/ATTENDEE-ON-GOOGLE-CLOUD.md`**
(the default host — single VM, Postgres container), **`docs/ATTENDEE-GOOGLE-CLOUD.md`** (the
Cloud SQL / private-VPC variant), **`docs/INTERVIEW-BOT-HANDOFF.md`** (open items).

### Polling is the primary path; the webhook is only an accelerant

`InterviewBot::sweep()` runs off `Support/Maintenance.php:155` on the cron tick that already
exists, and recovers **everything** by asking Attendee. The callback at
`POST /api/v1/interview/bot/webhook` only makes `auto` mode fast.

That was designed for a cPanel host that cannot be relied on to receive a webhook, and it
is the reason a real bug survived unnoticed for the life of the integration: `createBot()`
had been sending **`webhook_url`**, a field Attendee does not have (it takes `webhooks`, a
list of `{url, triggers}`), and DRF drops unrecognised keys silently. Every call succeeded,
no callback was ever registered, and `auto` mode ran on the polling path the whole time.
Fixed in the merge of 2026-08-22; `AttendeeBot::buildCreateBody()` exists as a separate
public method precisely so a test can read the request body without a network.

The controller **never trusts the payload's contents.** The body names a bot; that is used
to look up a sitting and for nothing else. Everything is then re-fetched from Attendee over
an authenticated connection by the same code the cron calls. A forged body with the right
secret can cause an early poll of a real bot, and nothing else. Authentication takes either
Attendee's own HMAC signature (`X-Webhook-Signature`, preferred) or a shared secret injected
by a reverse proxy (`X-Attendee-Secret`); with neither configured the route answers **404**,
not 401, so a scanner learns nothing. A 120/min cap sits after the secret and before the
work, keyed on the endpoint rather than the caller IP — there is exactly one legitimate
caller, so a per-IP key would just invite address rotation.

### `voice_mode` is three values, not a boolean

`'off'` records and transcribes, never speaks (the default, and what an operator gets by not
thinking about the field). `'assisted'` puts a human click behind every utterance. `'auto'`
lets the bot ask and follow up on its own. An award interview feeds **55% of a nominee's CPI**
through expert judgement, so these carry genuinely different risk — which is why it is
per-sitting. `interview_voice_max` in `gates_settings` caps the whole platform underneath it;
`interview_bot_enabled` is the master switch, and turning it off withdraws live bots on the
next sweep.

**Consent is not re-invented here.** `consent_at` already gates capture via
`InterviewLive::mayCapture()`, and the bot obeys the same gate — never dispatched to a
sitting without consent, and nothing it hears is stored if consent is absent. What *is* new
is `bot_disclosed_at`, stamped by the invitation rather than by an admin ticking a box,
because a bot in the room is a materially different thing to consent to than a human taking
notes.

### Configuration

`ATTENDEE_API_KEY` · `ATTENDEE_BASE_URL` · `ATTENDEE_BOT_NAME` · `ATTENDEE_BOT_IMAGE` (checked
by its actual bytes — SVG is unsupported) · `ATTENDEE_JOIN_NOTICE` (`none` to say nothing;
blank reads as *unset* and gets the default) · `ATTENDEE_STT_MODEL` ·
`ATTENDEE_WEBHOOK_SIGNING_SECRET` · `ATTENDEE_WEBHOOK_SECRET` · `INTERVIEW_TTS_ENGINE` ·
`INTERVIEW_TTS_MODEL` · `INTERVIEW_TTS_VOICE` · `INTERVIEW_ELEVEN_MODEL` ·
`INTERVIEW_ELEVEN_VOICE_ID`. All off by default; `.env.example` carries the reasoning.

### Admin surface

`/admin/interviews/{id}/bot/{send,remove,voice,say}` — gated in the controller on
superadmin/admin/**moderator**, not superadmin-only like `/admin/judges`, on the same
reasoning as the rest of `/admin/interviews`: appointing a judge is a governance act, while
running an interview is programme work a moderator does.

### Real-time conversation is possible here — the docs used to say otherwise

`InterviewBot`'s docblock, `docs/INTERVIEW-BOT.md` and several commit messages stated that
duplex conversational interviewing is impossible on this host. **It is not**, and the claim
is corrected in the first two (the third is commit history and cannot be rewritten — this
entry stands in for it).

Attendee's **`voice_agent_settings.url`** loads a page you supply *inside an
Attendee-managed container*, streams its audio into the meeting and feeds meeting audio
back as its microphone — *"No backend worker required"*, per `docs/voice_agents.md` at
`77e990ed`, and `url_is_allowed_for_voice_agent()` in `bots/serializers.py` confirms the
API accepts it. The cPanel host would never carry an audio packet. (The *other* real-time
path, `websocket_settings.audio`, does need a backend worker — that is the one the old
text was really describing.)

**It stays off for a different reason**: that path bypasses `InterviewGuard` entirely, and
trading every grounding and protected-characteristic check for latency in the feature that
decides 55% of a nominee's score is a blocker, not a footnote. Note also that
`VOICE_AGENT_URL_PREFIX_ALLOWLIST` **defaults to allowing every URL** when unset.

### The transcript cursor is an offset, not a position

`bot_cursor` holds the highest `timestamp_ms` ingested, and line ids are
`att-{ms}-{speaker}`. It used to be an ordinal into the response array, which was unsafe
because `/transcript` reorders: it is built as
`filter(transcription__isnull=False).order_by("timestamp_ms")`, so an utterance transcribed
late inserts mid-list and shifts everything after it. That skipped a line *and* re-pointed
every id under `append()`'s dedupe. The watermark is read back with `OVERLAP_MS` of slack
because a late insert lands behind it. `AttendeeBot::parseTranscript()` is the pure half,
so fixtures can drive it without a network.

### The recording link is minted per click

`/recording` returns a presigned URL valid for **thirty minutes**. Nothing stores it: a
sitting records that a recording exists (`bot_recording_at`) and
`GET /admin/interviews/{id}/bot/recording` redirects to a fresh one. The `bot_recording_url`
column survives from the original migration and is deliberately unread — a test fails if
anything reads it again.

### Two traps that are not guessable from Attendee's docs

- **`LAUNCH_BOT_METHOD` must be left unset** on a single-VM deployment. Unset means bots run
  as Celery tasks in the worker. `kubernetes` or `docker-compose-multi-host` dispatch them to
  infrastructure that does not exist, and they *silently never launch*.
- **There is no published Docker image** (upstream CI builds with `push: false`), and the
  image is **amd64-only** — `zoom-meeting-sdk` is an x86 wheel, so an Arm machine type will
  not run it.


---

## 15. Nominee campaigns (2026-08-22)

`HANDOFF.md` §3.6/§6. The campaign copy moved out of `templates/emails/final-hours.twig`
and into `gates_email_campaigns`, so changing a comma no longer needs a deploy — the
operator has no SSH, and `/__setup/broadcast` sits beside the database migrator.

| File | What it owns |
|---|---|
| `src/Services/EmailCampaign.php` | The block vocabulary, validation, placeholder substitution, HTML and plain-text rendering. |
| `src/Services/EmailInboxGuard.php` | The inbox rules an *edit* can break, checked on rendered output. Refuses the save. |
| `src/Admin/Controllers/CampaignsController.php` | The screens. Holds the send gate. |
| `templates/emails/campaign.twig` | The skeleton — built from `final-hours.twig` so the proven structure is unchanged. |
| `database/migrations/2026_08_22_email_campaigns.php` | `gates_email_campaigns` + `_versions`. |

On 19 Oct 2026 the fixed message itself moved into the house shell with the email handoff:
`final-hours.twig` is gone, the fallback is `emails/final.html.twig` (via `Mail\Emails`,
wrapped by `OtpService::brandWrap()`), and the starter blocks carry its words —
`EmailCampaignTest` holds that the starter says every sentence the fixed message says.
The twelve inbox properties are `EmailInboxCompatCase` (abstract), run per skeleton by
`CampaignInboxCompatTest`, `InviteInboxCompatTest`, `NewsletterInboxCompatTest` and
`FinalHoursInboxCompatTest`.

**Structured blocks, not a document.** A rich-text editor emits `<div>`s and inline styles
Outlook drops on the floor, and `EmailInboxCompatCase` holds twelve properties a WYSIWYG
would break in an afternoon. So the skeleton is fixed and the editor edits *fields*; every
text value is `strip_tags`'d on the way in and there is no block type that emits raw markup.
`CampaignInboxCompatTest` extends the original test so those twelve properties apply to the
new skeleton by inheritance rather than being copied.

**Link destinations are chosen from a whitelist, never typed** — `vote_url` differs per
recipient so it could not be typed anyway, and free-text URLs in a template a non-developer
edits is an open redirect with a mailing list attached.

**One definition of who gets mail.** `NomineeBroadcast` still resolves recipients, applies
`EmailOptOut` and writes `gates_broadcast_log` under its `UNIQUE(campaign, email_hash)`. A
campaign changes only three things: the log key (its slug — fixed on create, because
renaming one mid-send would re-mail everybody already done), the subject, and the body.

**The plain-text part is generated from the blocks**, not hand-written — a hand-written
alternative would keep sending the old copy after an edit.

**The order of the screens is the safety mechanism**: edit → preview → test-send → approve
→ read the plan → send, and `send` refuses unless the campaign is `approved`. Any edit
clears the approval, because an approval is of specific words. Sends in batches of 25 with
the same auto-continue the setup endpoint uses.

## 16. Scheduled work has no shell — how it is actually driven (2026-08-24)

**Read this before touching `Maintenance`, `CronHealth`, `/__cron/run`, or anything on
`/status`.** The constraint below is not incidental to this platform; several of its
oddest-looking decisions are downstream of it.

### The constraint

Production is **cPanel with no SSH**, and cPanel's own cron has not been dependable on this
account. So there are two front doors into the same orchestrator
(`src/Support/Maintenance.php`) and neither one can be assumed present:

| Door | Driven by | Notes |
|---|---|---|
| `cron/maintenance.php` | system cron | needs a shell the operator may not have |
| `GET/POST /__cron/run` | any HTTP scheduler | token-gated, `X-Cron-Token` or `?token=` |

`Support\CronGuard::acquire('maintenance', …)` is an flock single-instance lock, so both
may be scheduled at once — whichever arrives second exits cleanly with
`{"ok":true,"skipped":"another run in progress"}`. Two schedulers is the recommended
configuration, not a misconfiguration.

### The trap: 200 does not mean success

`/__cron/run` answers **`200` with `ok:false`** when the orchestrator finished but
individual tasks threw. This is deliberate and was a bug fix, not an oversight:

> An earlier version answered `500` on a partial failure. Webcron services responded the
> way they are built to — they backed off and disabled the job — so one broken task
> stopped every task that was still working. Tasks are isolated in `Maintenance::task()`
> now, the run always completes, and the status describes *what happened* rather than
> *whether anything went wrong*.

The cost of that choice: **any monitor that only reads status codes reports green through
exactly the failure it was hired to catch.** Anything you write against this endpoint must
parse the body. Likewise `Maintenance::TASK_FAILED` is `-1`, not `0` — `0` means "ran, no
work", which is the overwhelmingly common case and must not be able to hide a crash.

### The shipped driver

`deploy/cloudflare/status-worker.js` + `wrangler.toml`, documented click-by-click in
`docs/CLOUDFLARE-CRON-WORKER.md`. A Cloudflare Worker on a Cron Trigger, every 15 minutes.
It is preferred over a webcron service for three reasons, in ascending order of importance:
the token rides in a header instead of a URL that lands in access logs; it emails on a run
of consecutive failures; and **it parses the body**, per the trap above.

It does not require the domain to be proxied through Cloudflare — a Worker can fetch any
public URL.

### Why the cadence is 15 minutes

`CronHealth::STALE_HOURS` is `6`, and the refund retry ladder is 1h → 6h → 24h against a
two-hour payment in-flight window. The tick has to land well inside an hour for the ladder
to keep its shape; 15 minutes leaves room for several missed runs before `/status` calls
scheduled work stale. Changing one of those numbers without the other is how the ladder
silently stops being a ladder.

### And why `/status` history has holes rather than green

`SystemStatus::record()` is called from the maintenance tick, never from a request —
a row per visitor would make the table a traffic log and let anyone grow it by holding
down refresh. The consequence worth knowing: **a gap in `gates_status_log` is the evidence
that scheduled work stopped**, which is the one outage no self-report can cover, because
the thing that would report it is the thing that stopped. `templates/pages/status.twig`
therefore renders a missing day as a DASHED square, not a blank one and not a green one.

---

## 17. The AI time budget, and the pattern behind it (2026-08-25)

`/status` read `AI assistance · Slower than usual · 0% answering` for weeks. The cause was
that **`AiCapability::$timeout` was read by nothing.** Every capability declares one — 4s
for the classifier on the nomination submit, 20s for a thread summary, 30s for a judge's
dossier map, 120s for the document reader — and `AiGateway` never put it on the wire, so
every call ran on `AiService`'s 6s constructor default. The fourteen capabilities declaring
more than six seconds were cut off mid-generation on every request; the chain then paid six
more seconds a hop for two more hops.

Read the docblocks on `AiService::withTimeout()`, `AiService::httpPost()` and
`ProviderBreaker::isUnreachable()` before touching any of them. In brief:

- The budget is a **per-call override, consumed and restored**, not a `complete()`
  parameter: the gateway's own test double overrides `complete()` by signature, and a
  subclass with fewer parameters than its parent is a PHP fatal error. `boot()` results are
  reused inside a request, so a 120s budget left set would be inherited by a classifier on a
  form POST.
- **`HTTP 0` and `TIMEOUT after Ns` are different faults.** cURL reports code 0 for both a
  read timeout and a connection that never opened, and `ProviderBreaker` sidelines a
  provider for five minutes on that text. `CURLINFO_CONNECT_TIME` is the discriminator:
  non-zero means the handshake completed, which proves the network path. `HTTP 0` is the
  fault this host actually has (egress); a timeout means the job needs longer or a shorter
  answer.
- `CURLOPT_CONNECTTIMEOUT` is bounded **separately and tightly** (`CONNECT_TIMEOUT`).
  Without it, a capability that legitimately needs 120s to answer would also wait 120s to
  discover a blocked outbound port.

### The pattern, which is the part worth generalising

Six instances of the same shape are now known in this codebase, and every one of them
reached production:

| Declared | Reader |
|---|---|
| `AiCapability::$model` | read into the audit log only, until `route()` was passed |
| `AiCapability::$timeout` | **none** |
| `TicketLinkService::prune()` | **no caller** — every dead link was permanent |
| `gates_ai_calls.error` | **none** — the admin console rendered a count and no cause |
| `gates_judge_orientation.status = 'failed'` | **none** — a broken dossier was retried for ever |
| `gates_status_log.components_json` | **none** — the page could say "something broke on the 14th" and not which thing |
| `gates_interviews.bot_disclosed_at` | **none** — see §19.1 |
| `gates_nominee_submissions.skipped_json` | **none** — see §19.2 |
| `gates_nominee_submissions.reminded_at` | **none** — see §19.3 |

Each was written carefully, documented honestly, and inert. On a deployment with no shell
this is the most expensive class of bug available, because the symptom always looks like
something else: a status page reporting flaky providers, a link that expired early, a
feature that "randomly" costs money. **When you add a field to a declaration here, grep for
a reader before you believe it.** `AiModelDelegationTest` exists because the first row of
that table shipped twice.

---

## 18. Three things that were configured correctly and did nothing (2026-08-25)

§17's pattern is "a declared field with no reader". This section is its sibling: **a
mechanism with no route in.** Each of these was complete, documented, and unreachable — and
each reported itself accurately while being unreachable, which is what made all three
survive.

### 18.1 The Google secret could only be set in a file nobody can open

`GoogleMeetService::boot()` read `GAS_URL` and `GAS_SECRET` from `.env` and nowhere else.
There is no SSH on production (§16), so the only way to configure the calendar was to edit
a file the operator cannot reach — and every screen said so *correctly*: the judging
schedule said the calendar could not be checked, the interview screen offered a paste box,
and Settings said "set `GAS_SECRET` in `.env`". All true, all unactionable. The integration
read as a deliberate manual workflow rather than a dead one.

Both values now resolve **`gates_settings` first, `.env` as the fallback** — the pattern
`AiService::boot()` already used — via `GoogleMeetService::gasUrl()` / `::gasSecret()`.
`GoogleSheetsService::boot()` uses the same resolver: Sheets and Calendar are two actions on
**one** Apps Script deployment, and two resolvers for one value is how the two halves come
to disagree about whether it is configured. `/admin/settings` has a field for each; the URL
is echoed (a stale `/exec` address is the commonest way this half-works and is invisible if
the field is blanked), the secret is write-only. A malformed URL is **refused and reported**
rather than stored, because a bad `/exec` fails silently: curl returns nothing and every
action says "the Apps Script did not answer".

`GoogleSettingsSourceTest` covers the precedence, the blank-row fall-through, and that the
on-screen advice names a place the operator can reach.

### 18.2 `<form>` inside `<form>` — three buttons posting to the wrong route

The HTML parser holds a *form element pointer*. A `<form>` start tag arriving while that
pointer is set is **ignored** — not nested, not errored: dropped. Its children survive and
are adopted by the outer form. So the markup renders, the button is styled and enabled and
in the right place, and it posts to the **outer** form's action. No console warning, no
validator in the pipeline, and the server sees a well-formed request to a route that exists.

Three shipped:

| Screen | Button | Where it actually posted |
|---|---|---|
| Settings | "Check the sync" | `/admin/settings` — saved the page, returned no probe rows, which is indistinguishable from a Google integration that cannot be reached |
| Programme cycle | a category's "Delete" | the category **update** route — pressing Delete saved the category, after the confirm said yes |
| Questionnaire | "Copy them in so I can edit them" | the outcomes **save** route, with none of the derived rows in the body |

All three now use `formaction` on the submit button. `NestedFormTest` scans every template.

**And the JS half:** `form.submit()` ignores the submitter, so a `data-confirm` button
carrying a `formaction` would confirm and then post to the form's own action anyway — the
same bug wearing a dialog. Both confirm handlers in `public/assets/js/admin.js` use
`requestSubmit(submitter)`; the submitter is captured before the dialog opens, because the
event is long finished by the time it is answered.

### 18.3 The extension could not be obtained, and would not have worked if it had been

Two independent blockers, either sufficient on its own.

**No route served it.** The interview screen said "Load unpacked → the `extension/` folder
from the upload". Nothing served that folder: it sits outside the web root — correctly, a
browsable directory of extension source under `public/` is one anybody can enumerate — and
there is no SSH. `GET /admin/interviews/extension.zip` now builds it
(`InterviewExtension`), and the screen has a download button.

**The host was hardcoded in four files.** `manifest.json`'s `host_permissions`, and
`DEFAULT_BASE` in `worker.js`, `popup.js` and `popup.html`'s placeholder. The manifest one
is the dangerous one: `host_permissions` is what makes the service worker's fetch a
*privileged extension request*. Pointed at the wrong host, every call is an ordinary
cross-origin fetch blocked outright — and **typing the right address into the popup does not
help**, because the popup sets `DEFAULT_BASE`, not the permission. The panel then reports
"Could not reach the platform" from inside a live interview and nothing in Chrome names the
manifest. The host is injected at download time from the request's own URI, anchored to the
`SOURCE_HOST` literal rather than a URL pattern so a file that stops containing it is
reported rather than silently shipped. `README.md` is deliberately **not** rewritten: it
names the committed host while warning what happens if you load the repo folder directly.

**And the content script gave up before it started.** `content.js` opened with
`if (!CODE) return;` — where `CODE` came from the URL. A content script is injected once per
document load and Meet is a single-page app: the ordinary way into a call is to open
`meet.google.com`, find the meeting in the list and click it, which is a history navigation.
The script had already run, at a moment when the path was `/`, and it returned permanently.
The panel never appeared in exactly the tab it was needed in. Pasting the key again did
nothing; reinstalling did nothing; only opening the call URL in a fresh tab worked, and no
screen said so.

It now reads the URL on a 1s interval — polling rather than a history hook, because patching
`History.prototype` from a content script reaches only the isolated world's copy and
`popstate` misses `pushState` entirely — mounts the panel when the tab is in a call, and
reconnects when the tab moves to a different one. That made `connect()` re-entrant, which
broke three things written on the assumption it ran once: `hunt()` self-schedules (guarded),
`observe()` never disconnected the previous `MutationObserver` (every caption line queued
twice), and the pending buffer would carry one call's captions into another interview's
transcript (cleared).

### 18.3a The tier colour picker — the same pattern, third instance

`EventTierPalette` shipped six named slots, a redmean separation pass so no two swatches read
as the same colour on any accent, and a per-swatch `edge` guaranteed to clear 3:1 against
white. `2026_09_17_tier_colour.php` created the column. The printed ticket read it.
`TicketTierColourTest` asserted that changing an event's accent moves the tier's colour with
it — the whole point of storing a slot.

**Nothing in the admin could write it.** No field on the event form, and `saveTiers()` did not
read one. So `gates_event_tiers.colour` was NULL for every tier on the platform, `forTier()`
returned null everywhere, and every surface fell back to a default — which is what made the
registration card's selection light sweep the platform green for everybody, matching a colour
nobody could set.

The event editor has the picker now (a select per tier row plus a resolved swatch strip, a
delegated `data-ag-do="tier-colour"` listener for the live dot, `OptionalColumn`-guarded
because the column is on its own dated migration and writing an absent column inside
`saveTiers()`' try/catch loses the whole tier silently).

**And `EventTierTone::hues()` returns two values, not one.** `hue` is `fill`: the identity —
the picker's swatch, the ticket's dot, the light. `edge` is the darker variant and belongs
only to what owes 3:1 (WCAG 1.4.11) — a border, the radio's ring, the rim that holds after
the arc has gone. The light was `edge` at first, which was the right instinct applied to the
wrong element: it is `aria-hidden` and decorative, owes nothing, and painting it with a
darkened derivative showed the organiser a colour they had not chosen.

### 18.4 The interview screen, grouped by phase

`templates/admin/interviews/show.twig` was eleven sections, all open, six screens of
scroll, ordered by the life of a sitting — so whichever moment you opened it in, most of it
addressed a different one. Someone pasting a transcript scrolled past the panel picker, the
invitation, the guest list, the question pack, the extension key and the recording bot;
someone opening it an hour before the call scrolled past the transcript box and
**"Close the sitting"**, which is not reversible and was last on the page.

Three `<details>` groups now — before / during / after — and the one matching the sitting's
state starts open. `<details>` and not a tab strip: the admin CSP has no `'unsafe-inline'`,
a tab strip is unopenable without script, and it breaks find-in-page. A transcript beats a
`live` status, because someone catching up after the call belongs in the last group. Each
group's heading carries a fact about *this interview* ("no joining link yet", "3 caption
lines captured", "in the judges' dossier") rather than a count of the sections inside it,
which would be a fact about the template. `InterviewScreenPhaseTest` renders all three
states, because `phase` is set at template scope and a Twig `set` that fell inside a block
would render as `null` in all three tags with a clean 200.

---

## 19. The column sweep (2026-08-30)

§17 says to grep for a reader before believing a declaration. This was that grep, run over
the whole schema rather than one file: the fully-migrated database dumped (140 tables, 1745
columns) and every column name searched across `src`, `templates`, `cron` and
`public/assets/js`.

Eight columns had no reader. One, `gates_interviews.bot_recording_url`, is a **deliberate**
vestige — Attendee's download URL expires in thirty minutes, so it is minted on demand and
a test enforces that nothing reads the stored one. Four are unbuilt features and are listed
at the end. Three were the real thing: a behaviour this index describes, with no code.

The distinguishing question, worth carrying into the next sweep: **is there prose somewhere
promising what this column does?** A column nothing has claimed for is a vestige. A column
the documentation, a migration comment, or a screen has already promised is a lie with a
schema behind it.

### 19.1 `gates_interviews.bot_disclosed_at` — the consent record that did not exist

§14 of this file says the disclosure is "stamped by the invitation rather than by an admin
ticking a box, because a bot in the room is a materially different thing to consent to than
a human taking notes."

It was not stamped by anything. The literal string appeared in no file under `src`,
`templates`, `cron` or `public`.

The invitation *did* say the sitting "may be recorded and written down" — that is the
consent that gates capture, and it worked. What it never said is that a **participant would
join to do the recording**. Somebody who opens a Meet link and finds an unnamed stranger
already in the list has been surprised in a conversation about their own work.

`InterviewService::botDisclosure()` now writes the sentence, gated on the recorder being
both switched on and configured — a paragraph about a participant who never arrives is its
own small dishonesty — and `invite()` stamps the column only when the sentence really went,
never overwriting it, because a stamp with no sentence behind it is a consent record that
lies and the fact worth keeping is when the person was **first** told. The operator screen
renders both states, gated on `iv.bot.available`, which is the one resolver for "a bot will
attend".

### 19.2 `gates_nominee_submissions.skipped_json` — the decline that rolled off the log

Its migration named its own harm: kept "so an operator reading it later can tell 'not
asked' from 'asked and skipped' — two very different silences, and a dossier that conflated
them would let a panel read an absence as a refusal."

A decline lived only in `chat_json`, and `QuestionnaireChat::store()` keeps the last **120**
turns. So it had two live consequences:

- **The conversation forgot.** A question declined early in a long conversation slid off the
  front of the window, and `nextQuestion()` offered it again — pressing somebody about the
  one thing they had said they would rather not discuss.
- **The panel could not tell.** The dossier printed "not answered" whether the nominee
  declined outright or simply ran out of evening. Nothing on that page is weighed harder
  than a refusal to answer.

The turns are a **transcript** and truncate like any log; the decline is a **decision** and
has to keep. `QuestionnaireChat::declined()` is the single reader that merges the two, so
nothing else has to know the fact lives in two places.

### 19.3 `gates_nominee_submissions.reminded_at` — nobody warned, and then removed

The sharpest of the three, because the missing reader was not a dormant column: it was the
reason a whole warning did not exist.

`QuestionnairePolicy::enforce()` **removes a nominee from an award** for not answering. It
runs unattended out of the 06:00 maintenance pass, on a host with no shell. The only message
that nominee had ever had was the invitation — one email, months earlier, to an address the
**nominator** typed, which can be wrong, spam-filed, or sent to a job they have since left.

The invitations screen already carried the diagnosis in a hint: *"Try sending to them again
first — most of these are people who never saw the email."* It had the sentence and no
mechanism.

`QuestionnaireReminders::sweep()` warns at 14, 5 and 1 days before the deadline plus its
grace — one message per mark, capped per tick, never to somebody not yet invited or already
answered — and stamps the column. `enforce()` now **holds back** any row with no stamp.
Held, not forgiven: the next sweep warns them, a later run takes them.

Three details worth keeping:

- **The sweep runs before the rule, in the same pass.** Ordering, not tidiness: warn second
  and every first warning costs a day. `QuestionnaireRemindersTest` asserts the order.
- The guard is wrapped in `OptionalColumn::on()`, so a database that has not run the
  migration behaves as it did rather than refusing to enforce anything at all.
- The screen no longer hides its whole card when nobody can be taken yet. An empty screen
  reads as "the rule found nobody", which is the opposite of what is true.

### The five that are vestiges, not faults

Listed so the next sweep does not re-derive them. Each is a column for a feature that was
never built, and none of them makes a false statement today:

| Column | What it was for |
|---|---|
| `gates_programme_sponsors.logo_path` | declared in both driver branches of `2027_01_21_programme_sponsors.php`; `ProgrammeSponsor::save()` does not write it, nothing selects it, no template renders it. A sponsor logo for a surface nobody built — the sponsor list is names, tiers and blurbs. Found by the 2026-09-16 sweep |
| `gates_legacy_events.video_url` | no legacy-event video surface exists |
| `gates_nominations.show_nominator` | an attribution opt-in for a public nominator credit that does not exist — the nominator appears only on admin screens and in mail to themselves, so nobody is named without consent |
| `gates_nominee_claims.revoked_reason` | there is no claim-revoke path at all; `revoked_at` is unused beside it |
| `gates_nominee_evidence.verified_by` / `verified_at` | the inverse shape — `verified` **is** read (it drives the judge's "nothing independently checked" coverage line) but nothing sets it, so that line is permanently true. Honest by default, and the screen's own doctrine says verification means somebody outside this platform checked it |

---

## 20. The mechanism nobody could reach, and the disclosure nobody could read (2026-08-31)

§19 swept the columns. This is the same sweep run over **public methods**: 2360 of them, each
searched for a call site across `src`, `templates`, `cron`, `config`, `database`, `public` and
`bin`. Three had none anywhere, thirty-three were called only from their own tests. Most of the
thirty-three are harmless — a convenience wrapper, a test seam, a PSR-15 `process()` that is
invoked by dispatch and never by name.

One was `VoteRecoveryService::disclosureFor()`, and pulling on it found three faults stacked.

### 20.1 The whole feature was unreachable

`VoteRecoveryService` mints votes for people whose vote code **this platform failed to deliver** —
derived from our own delivery log, never from a list anybody types. It is careful and thoroughly
proven: `VoteRecoveryTest` holds its derivation, its cap, its two-person rule and its reversal
twenty-three ways.

Its only route in was `bin/console votes:recover`. **There is no SSH on this deployment.**

That is the fault `VoteDeliveryController` was written to fix, and its docblock says so in as many
words: shipping an incident repair as a shell-only tool "repeated a mistake this project had already
made and already fixed once". `votes:proof` and `votes:remint` were brought into the browser.
`votes:recover` was left behind.

### 20.2 And it could not have worked from a shell either

The command's own docblock: "`approve` happens in the admin panel where the approver is an
authenticated person, because identity on a shell is not evidence." There was no admin panel.
`apply()` refuses any batch not `approved`. So the mechanism was not merely awkward to reach —
**no batch could reach the tally by any route at all**, and the two-person rule was enforced against
a door that did not exist.

### 20.3 The control the doctrine calls the strongest one was a method nothing called

The service lists six controls and says none is ceremony. Five were enforced in code. The sixth —
"public disclosure of every applied batch" — was `disclosureFor()`, with no caller. The batch
reference column's own migration comment says it is "**printed on the public disclosure** so a
reader can name the thing that put these votes on the tally and ask about it", and §on the CPI
above stated as settled fact that a batch "is disclosed publicly per nominee".

This is why the fix could not be the admin panel alone. **Opening a route in without publishing its
use would have been strictly worse than leaving the mechanism dead**: a way to add votes to a public
tally, quietly. `/admin/vote-recovery` and the disclosure on the nominee's own ballot page shipped
in the same change, and `VoteRecoveryReachableTest` holds both halves in one file for that reason.

Three details worth keeping:

- **Every step is its own POST.** A single form with a mode would invite one person to walk the
  workflow end to end and discover only at the last press that the approver must be somebody else.
- **The screen explains the refusal rather than hiding the button.** A control that simply vanishes
  teaches nobody that a second person is required; the operator concludes the page is broken.
- **The disclosure is omitted at zero, not zeroed.** A permanent "0 recovered votes" would be noise
  on every nominee page on the site in order to be honest about none of them.

### 20.4 The rest of the sweep, so nobody re-runs it

Thirty-five other methods had no production caller. Most claim only what they compute —
a helper waiting for a caller is not a lie — and several are correctly labelled test seams
(`CronGuard::releaseAll()`, `DisposableEmail::flushCache()`, `SpamService::resetThresholdCache()`)
or PSR-15 `process()` methods invoked by dispatch and never by name. Two more were real:

**`GatewayEventLog::everReceived()`** called itself "the single most useful diagnostic on this
platform" and named its own harm: an empty table after a week of live payments means the webhook
URL or the signing secret is wrong, "which presents to a buyer as *I paid and nothing happened* and
to an operator as nothing at all." Nothing called it. It now leads `/admin/payments/ledger` through
`health()`, which is a strictly better reading than the bare question: **"never" is the loud
failure, and the quiet one is a feed that worked for months and stopped** because a signing secret
was rotated — that site has received deliveries, so the bare question answers *yes* and everything
looks well. The card also says plainly that a site with no sales looks identical to a broken
webhook, because a diagnostic that alarms on every fresh install is one operators learn to scroll
past. `health()` calls `everReceived()` rather than re-deriving it: two readers of one fact is how
the halves of a diagnostic come to disagree, and this one is a diagnostic about disagreement.

**`PaidVoteService::votesPer1000()`** was a trap rather than a gap. Deprecated, and its docblock
said it "survives only so `2026_07_31_vote_tiers_from_bundle.php` can read what a live site had
configured" — but that migration reads the setting **raw**, deliberately, and routing it through the
getter would have been a bug: the getter substitutes `DEFAULT_PER_1000` when the setting is absent,
so a site that never configured a bundle would have been migrated to a translation of a bundle
nobody set. The method and its constant are gone and the migration now says why it must stay raw.

The lesson generalises past this one: **a docblock naming a caller is a claim to verify, not a
reason to keep the code.** This one named a caller that did not exist, and had anybody made the
claim true the pricing would have broken.

### The question this sweep turns on

§19's was "is there prose somewhere promising what this column does?". The method sweep's is
narrower and sharper: **what does this method's own docblock claim about the world?**
`disclosureFor()` said "Published, because the strongest control on a mechanism like this is not any
of the approvals — it is that using it cannot be quiet." A method whose docblock describes a
property of the running system, with no caller, is that property being false.

---

## 21. The MySQL/SQLite sweeps (2026-08-31)

`CLAUDE.md` opens by calling the dev/production driver split "the single most productive
source of bugs in this codebase". §19 and §20 swept for things with no reader; this sweeps
for things SQLite forgives.

**Two came back clean, and the null results are worth recording so nobody re-derives them.**

- **`ONLY_FULL_GROUP_BY`** (MySQL's default since 5.7, and no such rule in SQLite). All 48
  `groupBy()` sites select only grouped columns plus aggregates. Grouping by a select alias
  — `groupBy('d')` against `substr(created_at,1,10) AS d` — is a MySQL extension and is
  fine.
- **Driver-specific SQL in raw expressions.** 475 raw-SQL strings scanned for `strftime`,
  `julianday`, `DATE_FORMAT`, `CONCAT`, `NOW()`, `RAND()`, `REGEXP` and the rest: none. The
  codebase disciplines its raw SQL to the intersection of both dialects, and
  `AnalyticsService::dayExpr()` is where that discipline is written down.

### 21.1 The third came back positive: integer widths

**SQLite ignores integer widths entirely.** A column declared `SMALLINT UNSIGNED` stores
100000 without complaint; MySQL in strict mode rejects the statement with *Out of range
value for column*. So a form field that is lower-bounded and not upper-bounded is green
here, green in review, and broken in production alone — for whoever typed the long number,
with an error naming a column rather than a field. `CLAUDE.md` records that this already
cost a `sort_order` once.

The schema declares 44 non-boolean narrow integer columns. Every admin-settable one is
clamped — `max_len` at 8000, `max_turns` at 200, `grace_days` at 365, `guest_quota` at 500,
`failed_attempts` reset to 0 at five — **except two**, which were `max(1, (int) $input)`:
`gates_shop_codes.max_per_email` and `gates_event_codes.max_per_email`, both
`SMALLINT UNSIGNED`. Their `max_uses` neighbours had the same shape against `INT UNSIGNED`.

`Support\ColumnRange` now holds the MySQL maxima and both writers clamp through it.
Two decisions in it are deliberate:

- **It clamps to the column, never to a product limit.** "Nobody needs a code usable 65,535
  times by one address" is true and is not the schema's business; an invented ceiling is a
  second opinion that drifts the day somebody widens the column.
- **`fits()` exists beside `clamp()`** because clamping is only right where a value past the
  ceiling means the same thing as the ceiling. For a price or an ordered quantity the
  magnitude carries meaning and the path should refuse.

`ColumnWidthTest` reads the declared type **out of the migration** rather than asserting
≤ 65535: the invariant is that the clamp and the column agree, so widening a column fails
the test and says the clamp beside it is now wrong, instead of leaving a ceiling nobody can
find a reason for.

One detail from writing it, because the next schema reader will hit it. A dated migration
holds **both** branches in one file, sqlite first — so a parser that stops at the first
`CREATE TABLE <name>` reads the branch whose widths are fiction, and `INT` without a `\b`
matches the leading three letters of the sqlite branch's `INTEGER`. The first version of
this test did both, reported `max_per_email` as `INT`, and would have blessed a clamp four
orders of magnitude too generous. **A schema reader that reads the wrong branch is worse
than none.**

---

## 22. The whole-schema column sweep (2026-09-01)

§17 and §19 were run against a handful of tables somebody already suspected. This is the
same question asked of **every** column: 141 tables, 1,759 columns, is anything written
here ever read back?

**76 came back.** Two were fixed the same day and are §22.1; the rest are listed below so
nobody re-derives them, and so the next person picks the one that matters rather than the
one they happened to open.

### The detector, and the way it lies if you let it

A column is a candidate when it appears as `'col' =>` somewhere in `src/` and **never** as
a read: a `where`/`value`/`orderBy`/`pluck`/`groupBy` naming it, a `$row->col`, a
`$row['col']`, a mention inside `DB::raw`/`selectRaw`/`whereRaw`, or any occurrence at all
in a template.

The first version of that read pattern included `->select(` in the alternation. `select(`
appears in nearly every query, so every column matched something and the sweep reported a
confident **zero**. It was caught by re-running it with a known reader removed from the
haystack and checking the column came back — which is the only way to trust a detector
that reports good news. **Validate the sweep before you believe the sweep.**

It is also too slow to run per-column against the corpus. Tokenise once into two counters
and look each column up; the naive form takes minutes and times out.

### 22.1 The two that sat under a control

`gates_otp_tokens.delivery_error` and `gates_vote_recovery_rows.reject_reason`. The
two-person recovery review could see that 412 codes failed and never **what** failed —
and a full mailbox, an address the provider rejected, and a four-minute outage of ours are
three different decisions about whether to recover a vote. Both now render on the batch
review, grouped and counted rather than listed. See §20 for why that review is the control
this platform leans on hardest.

### 22.2 The other 74, ranked by what a person is owed

Nobody is *harmed* by these today. They are recorded facts that reach no screen, so the
question each one answers is unanswerable:

- **Who did this?** — `updated_by` on `gates_settings`, `gates_legal_docs`,
  `gates_email_campaigns`, `gates_questionnaire_policy`, `gates_shortlist_rules`,
  `gates_stand_presets`; `decided_by` on stand applications; `vetted_by` / `vetted_at` on
  partner orgs; `published_by` / `withdrawn_by` / `withdrawn_at` on shortlists;
  `voided_by` / `voided_at` on recovery batches; `uploader_id` on uploads and support
  attachments. An audit trail that exists and is shown to nobody is not an audit trail.
- **Why did this not arrive?** — `gates_otp_tokens.delivery_at`,
  `gates_messages.to_hash`, `gates_webhooks.last_event_at`.
- **What was said about it?** — `review_note` on submissions and org campaigns,
  `outcome_note` on interviews, `dispute_note` on claims, `refund_note` on orders,
  `consent_note` on nominee interviews.
- **Vestiges** — `gates_media_migrations.target_table` / `target_column`,
  `gates_phase_drift.phase_allows` / `would_allow`, `gates_events.actor_type`,
  `gates_form_submissions.form_id`. Nothing has ever claimed for these.

`gates_sms_optout.phone_masked` is on the list and is a special case: its own docblock
promises a support desk can use it to answer "am I still getting these", and there is no
opt-out screen at all. That is §19's question answered yes — prose promising behaviour
with nothing behind it — and it is the next one worth doing.

### The question this sweep turns on

The same one §19 named, and it held for all 76: **is there prose somewhere promising what
this column does?** A column nothing has claimed for is a vestige and costs nothing to
leave. One a docblock, a migration comment or a screen has already promised is a lie with
a schema behind it.

---

## 23. The record everything writes and nothing could ask (2026-09-02)

§17 is a column nothing writes to. §22 asked it of all 1,759 columns. This is the same
question's mirror image, and the sweeps could not see it because every counter said the
data was fine: **a table 124 places write, that nothing could ask a question of.**

### What was actually there

`gates_audit_log` is written from 124 call sites across every admin controller — around a
hundred distinct actions, each carrying the admin, the target type and id, a JSON `meta`
naming what changed, a hashed IP and the user agent. As a *record* it is close to
complete. Nothing in it was missing.

It had two readers:

1. **`AuditService::recent(12)`** on the dashboard. Twelve rows. On a busy morning that is
   under a minute of activity, and there was no way to see the thirteenth.
2. **`/admin/data/audit-log`**, the generic table browser. It dumps the raw columns: the
   admin is `7`, the target is `412`, and the free-text search covers the `action` string
   alone. `meta` — the column holding *what changed* — is not in its list. And `ip_hash`
   ends in `_hash`, so `DataRegistry::isHidden()` strips it from the detail page **and the
   CSV export**: it has never been rendered anywhere, in any form, since the table shipped.

So on a host with no shell, every question anybody actually brings to an audit log was
unanswerable. What has this admin been doing. Everything that ever happened to this
nominee. Who changed the payment settings last month. Was that run from the same machine
as the rest of their session. Each fact was on disk. None of them could be reached.

### The sharper question this adds

§17 asks *is anything reading this column*. §22 asks *is there prose promising what it
does*. Both would clear `gates_audit_log` — 124 writers, two readers, a docblock that
describes precisely what it stores and stores it.

The question that catches it is about **shape**, not existence:

> **Can the only reader answer the question the data was collected for?**

Twelve unfiltered rows is a reader. It is not a reader of a log. A generic table dump is a
reader. It is not a reader of a *relational* record, because the columns that carry the
meaning — who, what, on which thing — are foreign keys, and a dump renders them as
integers. Both readers pass a grep. Neither closes the loop.

### What was built

- `Admin\Support\AuditTargets` — 50 target types across ~40 tables resolved to names, in
  **one batched query per type present on the page**, never one per row. Every lookup
  degrades to the bare `type #id` the log already had: a target deleted two years ago is
  the audit trail working, not failing.
- `AuditService::search()` — the one query builder. Filters on admin (including the
  unattributed rows, which had no way to be selected), area, action, target, date range
  and free text; pages; counts before the limit so the screen can say *3 of 41,220*.
- `AuditService::facets()` — the filter lists built from the log itself. A hardcoded list
  would go stale the first time somebody added a controller, and a filter that silently
  omits an action is how you conclude something never happened.
- `AuditService::actorSummary()` — volume, span, and **distinct networks**, which is the
  thing `ip_hash` was recorded for and had never been counted.
- `/admin/audit`, `/admin/audit/actor/{id}`, `/admin/audit/on/{type}/{id}`. Same roles as
  the raw dump it replaces, so this adds a reader and changes nobody's access. Read-only,
  and deliberately **not** audited itself: a log that records being read fills with rows
  about itself and buries what somebody opened it to find.
- The dashboard strip now calls `search()`. It would have been less work to leave its own
  query alone, and that is exactly how two readers of one table come to disagree — the
  strip would keep printing `nominee #412` while the screen resolved it, and nobody would
  know which was right.

### Two defects only a reader could find

- **One subject filed under two names.** `gates_site_events` is written as `'site_event'`
  by `EventsController` and `'event'` by `StandsController`; `gates_settings` as both
  `'settings'` and `'setting'`. So one event's history sits in two buckets, and anybody
  filtering for it sees roughly half depending on which word they picked — a *complete
  looking* answer that is wrong, which is worse than none. Reconciled in
  `AuditTargets::ALIASES` rather than by rewriting the rows: the log is the record, and a
  record edited to look tidier is not a record.
- **The dashboard printed stored UTC raw.** Same fault as the tickets screen: an operator
  in Lagos was shown a time an hour out with nothing on the page naming a zone. It is
  `|when` now.

### And the reader found a shipped bug in the writer

Building the per-admin view meant asking what an "unattributed" row is, and the answer was
that on production **there are none, because they were all refused.**

`gates_audit_log.admin_id` carries `fk_audit_admin` to `gates_admins(id)` — in the base
schema, both drivers, since the table shipped. There is no admin with id 0. And **71 call
sites** pass `(int) ($_SESSION['admin_id'] ?? 0)`, so every action taken without a live
session inserts a `0`:

```
mysql> INSERT INTO gates_audit_log (admin_id, action) VALUES (0, 'votes.deliver');
ERROR 1452 (23000): Cannot add or update a child row: a foreign key constraint fails
```

`AuditService::record()` wraps the insert in a catch whose comment reads *"Audit failures
must never break the app"*, which is correct and is also why nobody found out. So the
audit log has been failing at precisely the moment it matters most: **the action nobody
was logged in for** — scheduled work, the console, a session that expired between the page
and the post.

It was doubly invisible. The harness runs `PRAGMA foreign_keys = OFF` (`TestCase`), so the
suite has always been green; and an audit write is deliberately forbidden from surfacing
an error, so production could not report it either. Neither the §17 sweep nor the §22 one
could see it: the column has 124 writers and a reader, and every counter said it was fine.

**Fixed in `record()`, not at 71 call sites.** 0 was never an admin id — it is the "no
session" sentinel `?? 0` leaks, and NULL is what the column already means by it. Pinned by
asserting the **stored value**, so it holds on SQLite too, where the constraint is off and
the wrong value sails straight in.

**No repair migration, and nothing to repair.** The FK has been on the table from the
start on MySQL, so no `admin_id = 0` row was ever written there. The rows that should have
existed do not, and nothing here can invent them — stated plainly rather than papered
over, the same as `2026_12_01_sms_optout_mask_widen.php`.

### The LIKE escape, which is a MySQL/SQLite trap pointing the wrong way

Filtering by area needs `action LIKE 'stand_call.%'`, and several areas contain an
underscore — `stand_call`, `vendor_policy`, `stand_type`. Escaping it the obvious way
gives `LIKE 'stand\_call.%'`, and **MySQL's default LIKE escape is a backslash while
SQLite has none at all**. Measured on both engines here:

| form | MySQL | SQLite |
|---|---|---|
| `LIKE 'stand\_call.%'` | 1 | **0** |
| `LIKE 'stand!_call.%' ESCAPE '!'` | 1 | 1 |

So the naive form works on production and silently returns nothing in dev and in the
suite. That is §21's divergence running backwards, and it is the more dangerous direction:
the failure looks like the feature simply not working, so somebody "fixes" a filter that
was never broken where it runs.

Spelling the clause out is the fix, but **not with a backslash**: `ESCAPE '\\'` is one
character to MySQL and two to SQLite, which does not process escapes inside string
literals, and `ESCAPE '\'` is an unterminated literal to MySQL. `!` needs no escaping in
either dialect and is a wildcard in neither. See `AuditService::like()`.

### Tests

`tests/Unit/AuditLogReaderTest.php` (23) and `tests/Unit/AuditScreenRenderTest.php` (19).
**Eleven mutations were run against them and all eleven were caught**: the naive LIKE
escape (0 rows on SQLite), `aliasesOf()` returning only what was asked for, `recent()`
growing its own query, the bare end-date bound not extended to end of day, a wrong table
name in the target map, `record()` no longer normalising the sentinel, the summary growing
its own admin predicate, the hidden action field dropped from the form, the area's actions
not rendered, the inert admin control left on the per-admin view, and the target index
removed from both the schema and the migration. The render test compiles the real template against a stubbed layout with
`strict_variables` on — a route test proves a screen is *reachable*, which is a different
claim from the screen *working*, and everything that 500s an admin page happens at render.

---

## 24. The policy that described a different platform (2026-09-12)

`/cookies` is a published legal page with two sentences in bold, and both were false.

> **"We set one cookie."**  There were three. `ag_region` and `ag_currency` are written by
> `document.cookie` from the shop's region and currency selects and last a **year**. They
> arrived long after the policy was written and nothing connected the two events.
>
> **"We run no analytics."**  `VisitTracker` records every arrival's source, campaign,
> landing page, device and country, **on by default**, into `gates_visits` — which feeds
> `AnalyticsService::arrivals()` and a report an operator reads every week.

Neither was ever a lie somebody told. Both were true the day they were typed and outlived
the code by a release, which is §19's shape on a document people are asked to rely on.

### Three things made it durable, and each is worth naming separately

**The evidence it cited was the wrong evidence.** `LegalSeeder::cookies()`'s own docblock
said "everything in here is checkable against the code: see `session_set_cookie_params()`
in public/index.php". Checking the named place *confirmed the false answer*, because the
second writer is a line of JavaScript in a template, reached through a `data-cookie`
attribute and one delegated listener. A sweep that only understood `document.cookie =
'name='` would have found nothing either.

**A test asserted the false claim by name.** `LegalCoverageTest::test_the_cookie_policy_does_not_claim_trackers_we_do_not_run`
required the string `no analytics` to be **present**. So the claim was not merely
unnoticed — it was enforced, exactly as `SecurityHeadersTest` pinned `camera=()` while the
door's scanner was dead. A second test in the same class forbade the bare string
`google analytics`, which reads as a check and is not one: the sentence worth having on
that page is "there is **no** Google Analytics here", and forbidding the product name
forbids saying so. A sweep that cannot tell a denial from an admission pushes a page
towards saying nothing, which is how it got vague enough to be wrong.

**The opt-out could not be exercised by most visitors.** It was `DNT` and `Sec-GPC` and
nothing else. Chrome removed the Do Not Track setting and Safari removed it before that, so
for the majority of this platform's audience — Chrome on an Android phone — there was **no
way to say no**, while the same page promised "you will be asked before it runs". The
mechanism was honest and could only hear the people whose browsers already spoke for them.

### What replaced it

**The facts are generated, not written.** `Support\CookieRegistry` declares every cookie and
every browser-storage prefix, *derived* where it can be — the session cookie's name and
lifetime come from `session_name()` and `session_get_cookie_params()`, the two shop cookies
from the constants their services already expose. `LegalDocument::cookiesHtml()` renders it
into the page on every draw, the same way the AI disclosure is built from `AiPrivacy`, and
for the same reason: it is in `LegalDocument` rather than in the template so `/cookies.txt`
and `/cookies.md` carry it too.

**`CookieRegistryTest` is the part that survives forgetting.** It sweeps `templates/`,
`public/assets/js/` and `src/` for `document.cookie`, `data-cookie="…"`, `setcookie(` and
`(local|session)Storage.setItem`, and fails by name on anything not declared. Storage keys
are declared as PREFIXES because several are per-item (`afg_voted_prog_12`,
`ag-celebrated:nominee-88`), and `vendor/` is excluded by path — a library's own key inside
a player the page never instantiates is not something a visitor is owed a policy entry for.
**Both halves were proved by breaking the code**: renaming a `data-cookie` value and a
`sessionStorage` key each produced the finding, by name.

**`Services\CookiePrefs` is the one resolver for "may we count this person".** The rule is
one sentence — *if anything said no, the answer is no* — so a `DNT`/`Sec-GPC` header beats
a stored yes. That is **stricter than the Global Privacy Control specification requires**,
which permits a site-specific opt-in to override the general signal, and the cost is real:
somebody browsing with GPC on who deliberately presses "count my visits" is still not
counted, and the page says so rather than silently disagreeing with its own button. The
only thing at stake on our side is a row in a report about which flier worked.

`VisitTracker` lost its private `optedOut()` and asks `CookiePrefs`. Two resolvers for one
decision is how a page comes to show somebody a consent question it has already counted
them without.

**The posture is a setting, because it is a legal position rather than a fact.**
`visits_consent_mode` = `exempt` (the default: count unless refused, no banner) or
`consent` (count nobody until they agree). `exempt` is defensible because the counting
**stores nothing new on the device** — it reuses the session cookie, so ePrivacy Art.5(3),
which governs storage and access rather than measurement, is not engaged, and the CNIL
exempted-audience-measurement conditions hold on every limb: first party, no cross-site
anything, no third-party recipient, aggregate reporting, no identifier surviving the day
(the IP hash is re-salted daily), bounded retention. The generated section states **which
posture is running**, so a page describing the wrong one is the fault it exists to end.

**A `consent` mode with nowhere to consent is a switch that counts nobody for ever** —
never asked, so never a yes, so the report goes quiet and the screen says "nobody came".
The mode and the notice shipped together. The notice is drawn from the layout, gated on a
memo `VisitTrackingMiddleware` primes from the real request, because Twig has no Request
and a template helper reading `$_COOKIE` itself would be the second resolver again.

### The control, and the specifics that make it one

`partials/cookie-choice.twig` on `/cookies`, `partials/cookie-notice.twig` from the layout.
Both are **plain forms that post** — a privacy control that needs JavaScript is missing for
exactly the people most likely to have switched it off. Neither may become a nested
`<form>`: the notice sits at the very end of `<body>`, and inside a page form its buttons
would post the page the visitor was reading to `/cookies/choice`, styled correctly, with no
console warning.

The notice's two answers carry an **identical class string**, asserted mechanically, because
"accept is a button and decline is grey text" is the design the consent rules exist to
stop. Nothing is pre-selected, the page stays readable (no modal, no overlay, no `inert`),
and **dismissing without answering is deliberately not offered** — a close button that
leaves the question open means the notice returns on the next page, which trains people to
press whichever button makes it go away.

`ag_privacy` holds one character and is `HttpOnly`: handing every page's scripts a privacy
preference to read would add a fingerprinting surface to save a round trip nobody is
making. The `return` field is re-validated server-side by `CookiePrefs::safeReturn()` —
"begins with a slash" is not the check, because `//evil.example` is a protocol-relative URL
a browser follows off-site.

### The repair, and why the prose needed one

`LegalSeeder::install()` never overwrites an existing document, so rewriting the seeder
fixes a deployment that has never installed it and fixes **nothing** on production, which
installed it long ago. `2027_01_23_cookie_policy_repair.php` updates the stored body **only
where `updated_by IS NULL`** — the stamp `LegalService::save()` writes on every edit, so a
NULL is the platform's own contemporaneous record that no person has claimed those words.
It creates nothing (a missing policy heals itself on first request) and stamps no admin id
(the next repair would read it as somebody's edit). Where an operator *has* edited, their
words stand and the generated section still carries the facts under its own heading: **the
prose is the promise, the generated section is the fact.**

That migration runs against an empty table in the harness, so it would have shipped
completely untested — the `gates_event_invites.audience` shape exactly. `CookiePolicyRepairTest`
plants rows that look like production's and exercises both branches.

### Rebuilt for four categories (3 Oct 2026, GAPS Q11)

The single switch above is history; what it argued is kept. Consent is the redesign's four
categories — Essential, always on, plus Preferences, Analytics and Marketing — in one cookie,
`ag_consent` (versioned JSON, `HttpOnly`), resolved by the rebuilt `CookiePrefs::allows()`
with the same one-sentence rule: if anything said no, the answer is no (GPC/DNT beats a
stored yes for every optional category). `visits_consent_mode` now decides the Analytics
default only; Preferences is off until allowed (refused, `ag_lang` is a session cookie and
`ag-a11y` lives in `sessionStorage`); Marketing is drawn as "Not used" with no switch,
because nothing here does it. `ag_privacy` is read once — a stored no stays a no — carried
into `ag_consent` by `CookiePrefs::carryOver()` and expired. The notice, the preferences sheet
and the "saved" line are `partials/cookie-consent.twig` on the shell; every answer is still a
plain form that posts, and the notice's three answers share one class string.
`CookieRegistryTest` now holds the registry to the code in BOTH directions and resolves keys
held in variables (an unresolvable key fails). Full account: `docs/handoff/PHASE-2.md`,
"Cookie consent". `2027_02_27_cookie_consent_policy_repair.php` carries the rewritten prose to
production, again only where `updated_by IS NULL`.

### Also removed

`templates/pages/privacy.twig` — unrouted, rendered by nothing, and carrying a **third**
account of the cookies ("a remembered-locale cookie if you choose one, and a fingerprint
hash used only for rate-limiting"), none of which matched either of the other two.

### Tests

`CookieRegistryTest` (6), `CookiePrefsTest` (12), `CookieChoiceScreenTest` (11),
`CookiePolicyRepairTest` (5), `tests/Feature/CookieConsentRouteTest` (7, end-to-end through
the real router and middleware stack), plus the rewritten cookie group in
`LegalCoverageTest`. **Five mutations were run and all five were caught**: an undeclared
cookie, an undeclared storage key, the precedence inverted so a stored yes beat a header,
the notice's two buttons given different classes, and the migration's `updated_by` guard
removed.

`CsrfFieldNameTest` caught this feature's first draft shipping both forms with
`name="csrf_token"` — the name of the Twig **global**, not of the field `CsrfMiddleware`
reads, which is `_token`. A correct token in a box nothing opens: every press would have
been rejected as a forgery, and the button would have looked broken rather than refused.

---

## 25. The site had one accent colour and it was invisible (2026-09-12)

The house style names one gold accent, `#f3b416`. Against the house paper `#f0f2f2` it is
**1.65:1** — below the 3:1 a border owes (WCAG 1.4.11) and far below the 4.5:1 a word owes
(1.4.3). It was being used as a hairline and as a mono micro-label: the two places where
1.65:1 is nothing at all.

That is the whole explanation for a palette that feels absent. Not too little colour —
**colour used as a LINE when it is only ever visible as a FIELD.**

| token | on paper | verdict |
|---|---|---|
| `#f3b416` house gold | **1.65** | fails both floors |
| `--ag-gold` `#c9a24b` | **2.13** | a SECOND gold the house style never mentions |
| `--ag-green-light` `#7fc87c` | **1.79** | fails the non-text floor |
| `--ag-pulse` `#e0245e` | **4.08** | passes for a border, fails for a word |
| `--ag-green` `#237b22` | 4.76 | correct, untouched |

And underneath: **642 distinct hex values across the templates**, among them four golds
(`#f3b416`, `#fbc329`, `#c9a24b`, `#7a5600`) and a gold wash `#fff8df` used forty times.
Nobody was inventing colours carelessly — they were hand-deriving the ramp below,
separately, because there was nowhere to put it.

### `Support\Accent` — four roles, four values each

The same `fill`/`edge` split `EventTierTone::hues()` already draws, extended by the two the
rest of the site needs. **Do not invent a fifth name.**

- `fill` — the identity. A chip, a swatch, a filled surface. **Owes nothing**, because it is
  neither a boundary nor a letter.
- `edge` — the same hue at ≥3:1 on paper. Borders, rings, rules, icon strokes. *This is the
  one that did not exist*, so every accent border on the site was under 1.4.11.
- `ink` — the same hue at ≥4.5:1 on paper. Words.
- `wash` — a tint holding house ink above 12:1. Where an accent is **allowed to be loud**.

`honour.ink` is `#7a5600` — already in thirty-five files, hand-derived by somebody who got
it right, so adopting it makes those correct rather than legacy. Where a role's identity
already clears 4.5:1 (`action`, `caution`) the three values coincide; three names for one
colour is the answer to three different questions that happen to agree.

**A fill deliberately owes no floor**, and that is the load-bearing decision: demanding 3:1
of it would force the house gold to a mustard nobody chose, which is how a palette gets
fixed into blandness by an accessibility pass. The rule held instead is that a fill is never
the only carrier of meaning.

`AccentTest` re-derives every floor against the real ground rather than trusting the
constants, holds each lifted value within **18° of its identity** (lift a gold far enough and
it is a brown, and the page has complied its way out of having an accent), and enforces a
**ceiling of two roles per public template** — restraint is the setup and colour is the
payoff, so the payoff has to be rare, and rarity is not something a palette can hope for.
The palette reaches the page from `Accent::css()` through one nonced style block, so the
values a browser receives and the values the test measures cannot drift apart.

### `Support\Contrast` — there were four copies of relative luminance

`Swatch`, `EventTierPalette`, `OrgBrand`, `EventTicketDesign`. Three linearise at `0.03928`
(WCAG 2.x's wording), `OrgBrand` at `0.04045` (sRGB's). Those are 10.01/255 and 10.31/255,
**no integer channel falls between them**, and the two were verified to agree on all 256
inputs and every ratio in the palette — so this was a maintenance fault and not a shipped
one, and it was worth proving before claiming either way. Each delegate keeps its own
validation and its own threshold: `Swatch`'s 0.45 tick cut and `EventTicketDesign`'s 0.36 ink
cut travelled unchanged, because a printed ticket's contrast decision must not move
underneath a consolidation.

### Three of WCAG 2.2's four newest criteria were unmet

- **2.4.11 Focus Not Obscured.** `.ag-nav` sticky at the top, `.ag-mobnav` fixed at the
  bottom — a keyboard user tabbing down had each newly-focused control scrolled to the
  viewport edge and covered. The guidance names sticky headers and cookie banners as the
  usual culprits and this site has both. `scroll-padding` on the scroll container is the
  whole fix, read from `--ag-nav-h` / `--ag-mobile-nav-h`.
- **2.5.7 Dragging Movements.** The globe rotated by drag and nothing else. The same
  component also failed **2.4.7**: a marker on the far side is drawn at `opacity:0` and stays
  a `<button>` in the tab order, so tabbing walked a keyboard user through nations they could
  not see with the focus ring at zero opacity. **Both are one fix** — focusing a marker turns
  the globe to it, through the easing loop that already exists.
- **2.5.8 Target Size.** 44px under `pointer: coarse` was the *only* floor; the AA minimum of
  24×24 is not conditional on the pointer. 24 and not 44 site-wide, deliberately: 44
  everywhere would inflate every inline control on a dense admin table.

### The colour sweep took four attempts to stop lying

The first cut reported **36 findings and essentially all were correct code**. Four distinct
mechanisms defeat a general version, each proved rather than assumed:

- **BEM naming does not encode containment.** `.vn-ballot__k` and `.vn-ballot__top` are both
  elements of `.vn-ballot`; the second contains the first and is `#10292C`. Inferring
  ancestry from the name reported a light-green label as a failure on a white card.
- **A selector can be declared twice with different grounds.** `.jg-chip` is a translucent
  chip on a dark hero and a white filter chip five lines later; keyed by selector the second
  overwrote the first. A selector that disagrees with itself is now unresolvable — the
  `OneResolverPerSettingTest` shape.
- **A CSS comment above a rule became part of its selector**, and the guard then skipped the
  rule. Caught by mutation: a sweep that goes quiet in exactly the files somebody has
  documented is worse than one that never ran.
- **The ground decides the verdict, not the hex.** `#e0245e` is 4.58:1 on white, 4.42:1 on
  `#fbfbfa`, 4.08:1 on paper. A *candidate* fails on either house ground; a *finding* is
  measured against the ground proved for that rule.

What survives asks only what CSS itself states: the block declares its own background, or a
descendant selector names an ancestor that declares one. One genuine failure was fixed
(`.pl-eyebrow`, 4.42:1); two `#e0245e` words on white cards passed by eight hundredths and
are **not claimed as failures**.

### `/winners` — the hall of fame

A ledger organised by edition answers "what happened in 2026"; somebody typing `/winners` is
asking "who is in here". It was a redirect to `/results`.

**It adds no query of its own.** `WHERE gates_nominees.status = 'winner'` would print an index
nobody was ever given — `PublicResults::category()` lays a cycle's sealed standing back over
the live computation, and a released nominee has already moved 693 → 885 across a week of
scoring changes. `HallOfFame` regroups what `/results` already drew.

**Identity is `gates_nominees.profile_id`, resolved in one query for the whole wall.** A
nominee row belongs to one category, so somebody entered twice is two rows. **Never by name**:
two people share a name, and a hall that merged them would attribute somebody's award to a
stranger and print it under their face. With no profile the rows stay separate — the same
person listed twice is a thinner claim than the wrong person honoured once.

This is the page the gold exists for: one washed band, an `edge` ring at 3:1 on a repeat
winner, the `ink` on the index, the `fill` on the chip. All four slots of **one** role. The
ring is never the only signal — a repeat winner carries a worded chip.

### Both downloads of the cookie policy were mush

`DocText::BLOCKS` carried `tr` and not `td`/`th`, so cells concatenated:
`PHPSESSIDIdentifies your session…Until you close your browser, or sign outEssential`. The
policy has carried a table since the legal pages shipped, so **both downloadable editions of
a published legal document have been illegible that whole time** — invisibly, because the
HTML renders perfectly and nobody reads their own `.txt`.

`.txt` renders a table as labelled records (column alignment in plain text needs a width the
reader's terminal may not have, and one wrapped cell destroys it); `.md` renders a real
markdown table with a pipe inside a cell escaped rather than stripped. Two traps on the way,
both found by the output being wrong: an **opening** tag flushes the enclosing block, so an
empty `tr` flush produced a boundary before every cell; and `if ($text === '') continue;`
threw every table away, because a row boundary is deliberately empty. The boundary is emitted
on the **closing** tag, the shape `ul`/`ol` already use.

On the page the table stacks into records below 640px via `data-label` — four columns with a
paragraph in one of them is a horizontal scrollbar inside a document at 380px.

### Tests

`AccentTest` (7), `AccessibilityFloorTest` (8), `HallOfFameTest` (11), plus four table tests
in `LegalDocumentTest`. **Eight mutations were run and all eight caught**: the raw gold in the
ink slot, a grey lifted into the edge slot, an undeclared accent as a word on a white card,
`scroll-padding` removed, the 24px floor pushed back inside the media query, the globe's
arrow keys removed, the seal overlay removed from the hall, the hall's identity key dropped
back to the nominee row, and `DocText::BLOCKS` reverted to the shipped list.

---

## 26. The colour system, four sweeps, and three surfaces rebuilt (2026-09-13)

§25 measured the fault: one accent at 1.65:1 on paper, three of five tokens failing, 642
literal hexes. This is what replaced the flat "two roles per screen" ceiling it shipped
with — which, as the design handoff put it, was too loose for a legal page and too tight
for a printed ticket.

### The four sweeps

| Test | Question it asks |
|---|---|
| `NoLiteralHexTest` | is a value reaching a page as a literal rather than through the palette? |
| `SlotFloorTest` | does each ink clear its floor against **each ground** it may sit on? |
| `ColourBudgetTest` | is this page spending more colour than its kind of page may? |
| `ColourIsNeverAloneTest` | does anything coloured carry its meaning without a word? |

**The tiers.** 0 silent (a policy, asking nothing) · 1 declarative (a result, a hall) · 2
transactional (a ballot, a checkout) · 3 physical (a printed ticket, read in bad light).
Admin is exempt by name, not by omission: a triage queue legitimately needs a status on
every row.

**Chrome is charged once, site-wide.** The nav's Register pill is the one event every page
inherits. Without that rule a tier-0 page is impossible on a site that has a navigation bar,
and the whole table collapses.

### Three exemptions, all declared and all counted

An exemption nobody counts is a rule with a hole in it, and this file records four separate
occasions where a hole was what shipped. So each of these is written into the template, and
the number of templates holding it is asserted:

- **`colour_band`** — the band privilege. Only a hall of fame and a decided edition may cash
  their single tile in for a full-bleed honour field. It raises that page's ceiling by one,
  and the declarations are asserted to be exactly those two pages.
- **`colour_alt`** — one role a page draws only in a state that excludes its other events.
  A budget is a statement about one SCREEN and the sweep reads a FILE, so it cannot see that
  a nominee's ballot shows either a winner's laurel or a vote button and never both (a
  decided award has closed its voting). Declared rather than inferred, because a sweep that
  guesses at exclusivity is wrong quietly.
- **`data-ag-paid`** — where money is asked for. See below; this one is not a relaxation.

### `data-ag-paid`, which is the rule the budget could not express

A colour event is a bounded coloured AREA and a role is counted once per page however many
times it appears. That is correct, and it means **filling the vote packs with the same green
as the free vote costs a page nothing**. Verified by doing it: the packs went from an
outlined ink pill to a filled green one and every ceiling passed.

That is the exact change this platform must never make. It sells vote packs and claims a
ranking cannot be bought; the free vote and the purchase wearing one colour says the
opposite of that claim in the only language a reader takes in at a glance, on the one screen
where the choice between them is made.

And the sweep found it live: **the "Contribute ₦N" button carried `.vn-go` — literally the
same class as the free vote**, so the same filled `action` green with the same lip. It is
ink and an outline now. Not smaller, not hidden, 44px and full width like everything else on
that card; it simply does not wear the role reserved for the thing we are actually asking
for.

The marker is REQUIRED, because deleting it made the money sweep pass in silence. Any
template handed `pay_providers` must carry one — a kind, not a list, so a second checkout
built next year inherits the rule by being handed the same variable.

**Not yet covered, and said here rather than left to be discovered:** the shop cart, the
donation prompt and an organisation's own gift page also ask for money and carry no marker.
They are not converted to the palette, so marking them would assert a rule against templates
full of literal colours and fail for a reason that is not about money.

### Two ceilings, not one, and why the focus ring is in neither

`AccentTest`'s flat ceiling counted TOKENS, and on that reading `/results` wears three:
`live` on the counting chip, `caution` on the OUTLINE of a withheld award, `action` on the
focus ring. Two of those three are not colour a reader can point at, and forbidding them
pushes a page toward one of two bad answers — FILLING the withheld chip, which makes the
absence of one result the loudest thing on a page of good news, or dropping the focus ring,
which trades a WCAG 2.4.7 failure for a palette rule.

So there are two: at most **two roles as FIELDS** (fill or wash), and at most **three roles
named at all**. Focus rules are stripped before either counts.

### What the sweeps found in shipped code

- **The navigation was spending honour gold on a Shop link, on every page.** Twenty-four
  38px tiles in the drop-down menus, each an emoji on a hand-derived pale ground — 48
  literal colours, seven of them `#fff8df` on `#7a5600` behind Leaderboard, Legacy Vault,
  Create-an-account and Shop. On this platform gold means an award has been decided for a
  named person. `AccentTest::test_the_chrome_spends_no_role_but_the_one_call_to_action` is
  the rule: chrome is on every page, so a role spent there is spent on the privacy policy.
- **An emoji is colour nothing here can control** — it renders in the vendor's palette, at
  full saturation, on every device, whatever rule this codebase writes.
- **The active nav item was drawn exactly like the hover state** — a pale grey pill for
  both. On a touch screen, where there is no hover, the only signal for the current page was
  a 2.1:1 difference in text colour. It is a 2px ink underline now.
- **Three buttons on the ballot shipped as blank coloured pills.** Their entire label came
  from Alpine's `x-text`, so before hydration — and for ever where scripts are blocked — a
  screen reader announced "button" and a sighted reader saw a shape. The labels are written
  out as well as bound.
- **A countdown variant named for the ground it assumed.** `variant: 'dark'` inverted the
  palette for the ballot's near-black header. When that header became a `live` wash on
  paper, every inverted value went invisible on it — including the deadline, the one fact on
  that panel that decides whether somebody bothers to vote. It is `variant: 'bare'` now,
  named for what it removes, and it sets no colours at all.

### The surfaces

`/results` answers **where each award stands** rather than listing the ones that finished —
counting, with the panel, decided, withheld, ordered by status. `/results/{edition}` leads
with an honour band carrying 2nd–4th in the edition, a fact that existed nowhere else on the
site, and lists every award including the ones still being checked. `/winners` draws an
edition winner and a category winner apart, which is the only ranking this platform makes
and which a wall of eleven identical cards had thrown away.

All four are converted: zero literal hexes on `/results`, `/results/{edition}`, `/winners`,
the nominee ballot and `layout/nav.twig`. The literal baseline fell from 94 files to 89.

### AN OPEN PRODUCT QUESTION, RECORDED RATHER THAN DECIDED

`ResultStatus::publishes_standing` enforces one rule on the results pages: **no leader is
published for an award while its voting is open**, because a running order published during
an open window is a bandwagon, and on a platform that sells vote packs it is a sales page.

**The nominee's ballot contradicts it, and deliberately.** It prints `#1 of 2 in category`,
`Leading by 1260 votes`, a progress bar and `Every vote widens the lead` — directly above the
vote-pack purchase. So does `/leaderboard`, which is in the top navigation and publishes live
rankings by design.

This was raised and the decision was to **change the colour and not the claim**: the ballot's
rebuild is palette and layout only, and every figure and sentence on it is exactly what it
was. Three surfaces would move together if it is ever revisited — the ballot, `/leaderboard`
and the category race page — and the middle option considered was to keep the rank and the
count while dropping the lead bar and "every vote widens the lead", which are the parts that
read as an appeal to buy rather than as a fact.

### THE TWO BLIND SPOTS, BOTH NOW CLOSED

**The legacy aliases were a back door.** `--ag-green` IS action.fill, `--ag-pulse` IS
live.fill, `--ag-gold` is a second honour nothing documents. They are still emitted so the
~60 unconverted templates keep working, and while the sweep did not recognise them a
declared page could spend any amount of role colour through them and pass. They count as
their role now, but only for a page that has DECLARED a tier: an undeclared template has not
opted in, and charging it would demand tiers from sixty screens in one pass, which is
guessing at most of them.

**And it read TEMPLATES while colour arrived from a stylesheet.** `/cookies` was the proof:
the page and its article partial hold no literal and no role token, and
`components/article.css` painted the eyebrow chip, the download button, the contents rail
and the inline code in green — so a tier-0 legal document was reported as spending nothing.

The sweep resolves a page's own `<link rel="stylesheet">` now. Three things it had to learn:

- **`import` and `from` are includes too.** `legal.twig` pulls its whole article chrome in
  through `{% import "partials/article.twig" as art %}`, and a resolver that followed only
  `include` read that page as having no chrome at all.
- **Global sheets are not charged.** `AssetBundle::STYLESHEETS` is what every page loads;
  charging those to each page is charging the chrome to the chrome, which makes a tier-0
  page impossible. A sheet a page links FOR ITSELF is that page's colour.
- **One level of indirection, because the fault used two.** `article.css` names no role: it
  declares `--ar-accent: var(--ag-green)` and paints with `--ar-accent`. Local properties
  are substituted once. A third hop would not be caught, and chasing arbitrary variable
  chains is a CSS resolver rather than a sweep.

**And the fault it found is fixed.** `--ar-accent` is ink. Every document built on that
sheet — privacy, terms, refunds, the cookie policy, the philosophy, the methodology — is
now what Surface D asks for: ink on paper, zero events, links underlined rather than
coloured. `integrity.twig` and `philosophy.twig` declare `colour_tier = '0'` so the rule
bites rather than relying on `legal.twig` alone; the only colour left on `/cookies` is the
consent button, which is the one thing that page asks the reader to decide.

### THE MOBILE FAULT, AND THE FIRST DIAGNOSIS OF IT WAS WRONG

It was first reported here as "every page scrolls horizontally at 430px", from screenshots
taken with `chrome --headless --window-size=430`. **That was an artefact of the screenshot,
not the site** — headless renders at a wider layout viewport and crops, so untouched pages
appeared broken too. Measured properly, inside a real 430px iframe, `scrollWidth` equals the
viewport on every page.

What WAS real, and what the measurement found:

- **A class that does not exist.** `class="ag-sr-only"` on two search labels — the real
  utility is `.sr-only`. A misspelt utility class fails in total silence, and this one had
  two costs at once: the label rendered as visible text, and it ate eighty pixels of a
  430px row and pushed the Search button off the edge. `SrOnlyClassTest` reads the shipped
  CSS and refuses any hiding-class that resolves to no rule.
- **`padding: 12px 0` on an element that carries the page gutter.** The wrapper declares
  `padding: 0 var(--ag-gutter)`; the sticky bar puts a second class on that same element for
  vertical room and the shorthand zeroes all four sides. The bar then ran flush to both
  screen edges while every other line sat inside a 17px margin. `GutterShorthandTest` is the
  rule — narrow on purpose, firing only where the element also carries a gutter class — and
  it reads right AND left, because a four-value shorthand sets them separately and an
  earlier version of it missed `padding: 12px 0 12px 8px` by reading the fourth value alone.
- **A flex item with `overflow-x: auto` and no `min-width: 0`.** Its min-width defaults to
  MIN-CONTENT — the whole nowrap chip row — so the overflow could never fire: the box had
  already grown to fit.

`html` and `body` carry `overflow-x: clip`, which is why none of this ever produced a
scrollbar. **Clipped is worse than scrolled**: there is no swipe and no way for a reader to
tell anything is missing.

### Tests

`ColourBudgetTest` (9), `ColourIsNeverAloneTest` (6), `NoLiteralHexTest` (4), `AccentTest`
(10), `ResultStandingsTest` (10), `VoteCountdownTest` (12), `SrOnlyClassTest` (3),
`GutterShorthandTest` (2), plus additions to `HallOfFameTest`, `EditionPageTest` and
`PublicResultsTest`.

**Every sweep was watched naming a real break before it was trusted**, and three assertions
were found VACUOUS that way and rewritten:

- "the name is printed before the index" compared the winner's name against `630</b>` —
  rewriting the band to put `/1000` inside that same `<b>` failed a test about reading order
  for a reason unrelated to reading order.
- "the caveat sits below the winner" compared the caveat against the winner's NAME, which is
  in the `<title>`, the meta description and the JSON-LD — so its first occurrence is always
  in the head. Moving the caveat to the very top of the body passed.
- Anchoring that on `.ed-band` / `.ed-caveat` instead was no better: both are declared in the
  page's own `<style>` block, in that order, so the comparison measured the order of two CSS
  rules.

**Anything asserting the ORDER of two things a reader sees has to read the body alone.**

Two more that passed over their own subject until the fixture was fixed: a hall test that set
`count = 2` on the payload AFTER the service returned it (the day the service began deriving
the overall/category split from that field, the edit stopped reaching the page while the test
went on claiming to exercise it), and a progress-bar test asserting only `pct < 100`, which
passes on a `ceil` implementation — verified by writing one. The rounding DIRECTION is the
guard, so the test pins 33.

---

## 27. Two front doors to one job, and the tenant with none (2026-09-15)

A UX pass over the public site, taken as a product question rather than a visual one. The
strategy half is `docs/PRODUCT-STRATEGY.md`; this section is what changed in the code and
the three faults behind it.

### 27.1 `/help` and `/support` were two routers, each routing to the other

`/help` opened with **"What has gone wrong?"** over a search field. `/support` opened with
"We're here to help" over four cards, the **first** of which was "Search the Help Centre →
Browse the answers" — which lands on `/help`. So a stuck person hit a router whose top
answer was another router, and neither page contained a link that said the other one
existed for any purpose except starting over.

This is the shape the reference (Google's support masthead) resolves with one device: an
identity line, one search field, and a **persistent row of tabs** carrying the three things
a person can actually do. They are one surface now — `templates/partials/help-nav.twig`,
included by all six help surfaces — with `Answers` / `Ask the assistant` / `Contact us`
always all three and always in the same place, ordered by what costs the reader least (an
answer is instant, the assistant can fix a payment without waiting for anyone, a person
takes until the next working day).

Three smaller things went with it, each of which had a reason:

- **The masthead is full-bleed and the search is inside it**, so the field is on every tab.
  Somebody reading an answer that turns out to be the wrong answer should not have to go
  back to the index to search again.
- **The heading is "How can we help?" and not "What has gone wrong?"** The old one assumes
  a fault. Most arrivals are a question.
- **`aria-current` is a 2px ink underline, never a tinted pill.** "Where I am" and "where my
  pointer is" must not be drawn with one device, and on a touch screen there is no hover at
  all. `components/help-nav.css` spends **no colour** — it is chrome for a surface whose job
  is answering a worried person.

### 27.2 The help centre did not know who was asking

A supporter, a nominee, a judge and a partner organisation arrive with almost disjoint
problems, and the shelf was one undifferentiated list written for the first two. There was
**not one article addressed to a judge or to an organisation.**

`HelpCentre::AUDIENCES` is the scope, and it is a **LABEL and a FILTER, never a partition**:
`search()` ignores it outright, so a nominee who searches for something written for
organisations still finds it. The chip row is on the index; the chosen audience rides in the
search form as a hidden field so it survives a query; the identity line says which shelf you
are on.

Seven articles were written to make a scoped chip mean something — a chip that opens an
empty shelf is worse than no chip. **Supporter 25 · nominee 22 · judge 8 · organisation 10**,
forty articles in total, counted from `audienceCounts()` rather than typed here.

Two existing tests caught this work and both were right: `HelpCentreTest`'s "no article
hardcodes a price" found a literal ₦1,000 payout floor I had typed (now `{min_payout}`,
resolved from `OrgPayout::MIN_NAIRA`), and `SupportTicketNamingTest` found "a ticket is a
promise to reply" — a *ticket* on this platform is a thing you buy for an event.

### 27.3 The paying tenant had no front door

`gates_partner_orgs` is a vetted financial tenant: CAC and SCUML numbers, a Paystack
subaccount, `platform_fee_bps`, payouts, suspension. The organisation console at `/org` was
routed, permissioned and built — and linked from exactly four templates, **every one of them
a page a partner lands on in the minute after an action they just took**: the application
they had just submitted, a stand offer, a stand application, their member dashboard. Close
the tab, come back on Monday, and the way back in was an old email.

It is linked from the footer and from `/partner` now. **Not** by putting organisation
sign-in on the member sign-in page: `account/login.twig` refuses that deliberately, and the
reason stands — separate trust domains on separate routes are what stop one of them becoming
a target. A findable public *destination* is a different thing from a shared login form.

### 27.4 Nothing checked that a public page was reachable

`AdminIaTest` asks "is every admin page findable without knowing its URL?" and has for
months. There was no public equivalent, which is why §27.3 lasted. `tests/Unit/PublicIaTest.php`
is it, and it reuses `AdminIaTest`'s discipline: the exclusions are **KINDS with reasons** —
aliases (parsed from `$aliases`, as `AliasRedirectTest` does), gateway callbacks, outcome
pages, auth steps, legacy giving prefixes, machine formats, parameterised routes, the
separate consoles, data endpoints (detected from the `fetch(` calls that reach them) and
view-state routes (detected by a shared callable with a shorter path) — never a list of
pages nobody linked, which would make the list the answer rather than a record of
exceptions.

**Four things it had to learn, and two of them had it lying.**

- **`/pulse/reels` is not an orphan**, it is a view of `/pulse` — same callable, longer path.
  Resolved by comparing callables rather than by an exception.
- **A Twig comment reaches no reader**, so a URL named in one is not a link. Known, and
  handled from the start.
- **A CSS comment reaches no reader either, and that one passed.** The partner-page
  assertion was a bare `str_contains($body, '/org')`, and the comment I wrote above the new
  link — *"It points at /org"* — satisfied it with the link itself deleted. Proved by
  deleting the link and watching the test stay green. There is now one `visible()` helper
  that strips both comment syntaxes, and the assertion asks for an `href`.
- **"Is it linked anywhere" was never the question.** `/org` was already linked from four
  templates before this test existed, so that assertion was true throughout the years the
  console was unreachable in practice. The test names the **two places** that make it a
  front door — the footer, which is on every page, and `/partner`, which is where an
  organisation is sent before it is anything — and requires both: the footer alone is a link
  nobody reads on the one page written for this reader, and `/partner` alone is unreachable
  from the rest of the site.

Four mutations were run and each named its own break: unlink `/org` from `/partner`; unlink
it from the footer; orphan a real page (`/status`); and satisfy the partner assertion with a
comment alone.

### 27.5 The colour budget was blind to a shared stylesheet

Carried over from the previous pass and recorded here because it belongs with the rest: the
budget read a template's own `<style>` block and its inline attributes, and not the sheets
the template `<link>`s. `/cookies` was spending green through `components/article.css`,
which every legal and methodology document loads. Those documents are ink-on-paper now
(`--ar-accent` → `--ag-ink`, `--ar-wash` → `--ag-surface-2`), zero events, which is the
right register for a page somebody is asked to rely on.

And **my first diagnosis of the mobile fault was simply wrong.** I reported a site-wide
horizontal scroll at 430px from `chrome --headless --window-size=430` screenshots.
`--window-size` **crops** rather than setting the layout viewport. Measured properly, inside
a real 430px iframe, `scrollWidth == viewport` on every page. Two real faults were found by
the correct measurement and neither was site-wide: a `class="ag-sr-only"` that does not
exist (the class is `.sr-only`), which left a visible label eating 80px and pushed the
Search button off the screen, and a `padding: 12px 0` shorthand zeroing the page gutter on
an element that also carried the wrapper class. `SrOnlyClassTest` and `GutterShorthandTest`
hold both. **A screenshot is not a measurement**, and the helper that renders inside a true
viewport exists so the next person does not repeat it.

---

## 28. A search box that announced awards nobody had announced (2026-09-15)

A design handoff — one band, "Who are you looking for?", a pill search field and two lines
of caption — turned into a live integrity fault, a second sweep that passed over the thing
it was written for, and a strategy correction. The band itself was the smallest part of it.

### 28.1 The finding: `results()` had no gate

`PublicResults` opens by stating the rule in as many words — *"a judged-but-unreleased
category is a decided award nobody has announced, and serving it publicly is announcing
it"* — and enforces it on every query it owns. `ActivityFeedService::results()` was not one
of them. It selected nominees on `n.status IN ('winner','runner_up')` and checked nothing
about the cycle at all.

That column is written by an ordinary admin action. `POST /admin/nominees/{id}/winner`
updates the row from any screen at any phase, and crowning the winners of a category you
are still judging is the natural way to use that screen. So the public search returned the
person's **name**, the word **"Winner"**, and their **category** — the announcement, made
by a search box, for an award nobody had announced.

**The destination being correct is what made it invisible.** The item linked to
`/results/{id}`, and that page *is* gated: following the link behaved properly and showed
nothing. Only the listing leaked. Nobody auditing "is the results page gated?" would ever
have found it, because the results page was never the thing that was wrong. The
generalisable question is not *is this page gated* but **what gate does this surface
inherit** — and "none, but the page it links to has one" is precisely this bug.

The join is now `PublicResults::RELEASED`, and INNER rather than LEFT. A LEFT join plus
`whereIn('cy.status', …)` would have excluded the orphan rows too — NULL is in no list —
but by accident, and the next person widening a join would have quietly reopened it.

`UnannouncedResultTest` holds all three halves: the verdict is withheld before the
announcement, it appears for every status in `RELEASED`, and **the nominee stays findable
throughout** — the gate belongs on the outcome, never on the person. Dropping nominees from
search would break the one lookup a supporter actually performs.

### 28.2 Two lists, one of which could never be selected

`ActivityFeedService::KINDS` named seven kinds. `collect()` ran **nine** sources. `award`
(programmes and categories) and `page` (the site's own destinations) were added later, with
a comment saying they exist "so this searches the SITE, not only its activity", and neither
was added to the whitelist.

Since an interpreted `kinds` narrows which sources run, and a kind absent from the
whitelist is dropped before it can appear there, **those two sources could never be asked
for.** Any query specific enough for the model to narrow switched off the two sources that
answer "choral" and "how does voting work". Nothing failed. The search quietly stopped
covering the site for exactly the queries most worth interpreting.

The prose carried the fingerprint: `MIN_QUERY` said "seven table scans", `collect()` said
"two tables instead of seven", and a test asserted `9` with a comment explaining which
nine — three lines from a constant naming seven. The file contained the evidence of its own
drift and went on passing.

`SOURCES` is the one list now. Five things read it: the whitelist (`kinds()`), the prompt
that tells the model what each kind means (`hints()`), the sentence the band prints
(`nouns()`), the recency sort's notion of a timeless destination (`dated`), and the source
map in `collect()`.

**And the test written to catch this exact direction passed over it.**
`test_every_item_kind_a_source_emits_is_in_the_whitelist` seeded a nominee and a post,
called `search('')` and checked every returned kind. `search('')` is shorter than
`MIN_QUERY`, so it returns `latest()` and never reaches `collect()`; neither offending
source ran. It asked a **fixture** a question it could only answer about the fixture's own
rows. That is `SchemaIndexTest` excusing three 1064s, again. `SearchSourcesTest` asks the
declarations statically in **both** directions, where no fixture can make it vacuous, plus
one behavioural test that seeds a term into every source at once.

### 28.3 The vetted partner was not in the index

`gates_partner_orgs` is the most heavily vetted table here — a CAC number checked against
the registry, a SCUML number, documents with expiries, a named approver, a settlement
subaccount. An organisation does all of that to be here, and **could not be found by typing
its own name into the site's search**, because no source read the table.

That is §27.3 one level down: the console had no front door, and the organisation itself
had no entry in the index. Gated on `PartnerOrg::receivableStatuses()` rather than a status
string spelled locally — a search result naming an organisation is this platform vouching
for them, so a suspension has to take effect everywhere at once. Matched on `name` and
`description` only: not the contact fields, which are the compliance contact given to verify
a registration, and not the CAC or SCUML numbers, because a box that confirms a guessed
registration number is a lookup service nobody asked this platform to run.

### 28.4 The band, and why it is not a page

The obvious build was `/search` with its own service. That would have been the fault §27.1
had just finished fixing — two front doors to one job — repeated one commit later by the
person who wrote it down.

So `partials/find-band.twig` is a **door, not a second room**: it submits to the same GET
endpoint the search page's own form submits to. It sits on the homepage directly under the
globe band (which answers "where is this platform live"; the next question from somebody
watching their own country light up is "then find me the person I came here about"), and it
**replaced** the activity page's own field, so one search box has one set of copy instead of
two that drift. `/search` and `/find` are aliases, because the search is called `/activity`
and nobody looking for a principal types the word activity.

**The caption is generated.** A sentence naming what a box searches is the `/cookies` shape
exactly — *"We set one cookie"* was true the day it was typed — so the nouns come from
`SOURCES` via a `search_covers()` Twig function, and `FindBandTest` asserts the nouns are
**absent** from the template as well as present in the output. Sources with no public noun
are covered by a closing clause rather than dropped from the promise.

Three things that fail silently, all now pinned:

- **The combobox hooks.** The activity page's script upgrades the form into an ARIA
  combobox and bails out quietly when it cannot find `data-act-form` / `data-act-input`
  (`if (!form || !input) return`). Moving the field into the partial without carrying them
  would have cost the as-you-type search with nothing failing and nothing in the console.
  They are opt-in per include, so the homepage does not carry a hook to a script that is
  not there.
- **The label.** `ActivityPageAccessibilityTest` pinned the literal id `actQ`, which
  belonged to a form this page no longer owns. Rewritten to read the search input's own id
  out of the markup and require a `<label for>` bound to it — the rule, not the instance —
  plus a second test that something *visible* labels the field, which is what allows the
  bound label to be `.sr-only`.
- **My own comment tripped my own sweep.** `FindBandTest` briefly asserted the band does
  not contain `ag-sr-only`; the comment beside the label names that class in order to warn
  about it. The assertion is gone — `SrOnlyClassTest` already sweeps every template and
  strips comments first — and the reason is recorded where the duplicate used to be.

### 28.5 One `LIKE` escape, not three

`AuditService` and `ActivityFeedService` each carried the escape dance and each carried its
own long comment explaining the same trap. `Support\Like` is the one implementation; both
delegate.

Worth restating because it is the rule that runs **backwards** from every other divergence
here: MySQL's default `LIKE` escape is a backslash and **SQLite has none at all**, so the
naive form works on production and returns zero rows in dev and in the suite. The failure
appears on the machine where somebody is trying to fix it, and the natural response is to
loosen a filter that was never broken where it runs. `ESCAPE '!'` is identical on both.

### 28.6 The strategy said "sell", and this is a non-profit

`docs/PRODUCT-STRATEGY.md` §3 had Africa GATES *selling* recognition infrastructure and §4
priced it in three tiers. `PlatformTip`'s docblock states the opposite two lines above the
rule that makes its funding model defensible: *"Africa GATES is a project of a Nigerian
non-profit and it has to fund itself."*

A strategy document contradicting a fact the code states is §19 one level up. The analysis
survives with the right noun — the unit of partnership is still the **cycle and not the
seat**, and that was never a commercial argument: metering per account would make a partner
ration judge accounts, which degrades `min_judges_per_nominee`, which is load-bearing in the
integrity apparatus. An arrangement that gives a partner a reason to appoint fewer judges
attacks the thing being offered.

§4.3 now states the three mechanisms that exist and the fact that there is no fourth:
`platform_fee_bps` (out of the gift, disclosed, **defaults to 0**), `PlatformTip` (added
never taken, `DEFAULT_PCT = 0`, never pre-ticked), and the shop, tickets and stands. No
licence fee, no seat charge, no subscription — and the three levels in §4.2 are drawn on
operational load, which is a real constraint for a non-profit, rather than on price.

## Volunteer academy and the contact report (31 Oct 2026)

Volunteers asked "how do I send my report". Their report is the record of each contact with a
nominee (`Volunteer\Outreach::log` / `email`, table `gates_vol_outreach`), not the hours log.
`Workspace::REPORT` names it once: Today's first button **Log a contact with a nominee** (only
for holders of `vol.nominee_outreach`), the nominee page's **Log a contact** form and **Log this
contact** button, the **Follow up** tab, and Find answers "report". Hours by hand stay separate
(`Workspace::HOURS_LOG`); a sent log now lands on Hours › In review and a refused one keeps what
was typed. **No reader yet** for a volunteer's own list of contacts, a lead's per-volunteer view,
or a staff view per award — the rows exist.

`/volunteer/academy` (`VolunteerController::academy`, `templates/volunteer/academy.twig`,
`console/academy.css`) is the guide, open signed out, linked from the rail ("Volunteer
academy"), Today ("How to use this portal") and `/volunteer/apply` ("How it works").
Screenshots: `node scripts/academy-shots.mjs` (seeds a throwaway SQLite via
`scripts/academy-seed.php`, serves via `scripts/academy-router.php`, 1366×768, cropped,
control outlined in `--cn-green`) → `public/assets/img/academy/*.webp`, stems in
`VolunteerController::SHOTS`. `VolunteerAcademyTest` holds the shots on disk, every button the
guide names to the workspace's sources, and no bare-verb control label in the workspace.

## Nominee businesses: showcase, "work with me", reach, badge and directory (26 Nov 2026)

Owner: "make its nominees popular and viral along with whatever they do". `Services\Business\*`,
`BusinessController`, migration `2027_06_10_nominee_business.php`, `NomineeBusinessTest`.

- **Showcase** (`Showcase`): one JSON document — `business_json` on `gates_profiles` (the person)
  or on `gates_nominees` (a nominee standing as no approved profile; most of them). `holder()` is
  the one answer for reader and writer; a linked nominee's earlier nominee-row document is still
  read while the profile has none. `business_sector`/`business_country` are written beside it by
  the same `save()` so the directory filters and pages in SQL. Validated in AND out (`clean()`):
  https only, host parsed and compared exactly, handles reduced from pasted addresses, WhatsApp
  as wa.me digits via `Support\Phone`, ≤6 products, `MAX_JSON_BYTES` under MySQL TEXT (the test
  fills every cap with four-byte characters). Shown on the vote page and the registry profile;
  JSON-LD through `Schema::business()` + `Schema::graph()`. Edited at `/account/nomination/{id}`
  (`do=business`) and by a profile owner at `POST /registry/{slug}/business`.
- **Enquiries** (`Enquiries`, `gates_nominee_enquiries`): stored first, mailed second
  (`mailed_at` only on success) to the nominee's private address — never printed. Honeypot
  `company_site`; limits per connection/hour and per nominee/day in `/admin/settings` →
  Nominee enquiries, read only by `Enquiries::limits()` (floored on the read). `scope()` is the
  one "whose enquiries" clause (nominee row + linked profile).
- **Reach** (`Insights`): grouped SQL over `gates_visits` by LANDING path — a visit that started
  on the vote page, its sub-pages or the profile. Nothing new is tracked; CookiePrefs already
  decides who is counted, and the screen says so. Tagged share links carry
  `utm_medium=nominee-share`. Index `idx_visits_landing`.
- **Badge + press kit** (`PressKit`): `/vote/{p}/{id}/badge.svg` and `/press`. "Winner",
  "Runner-up", "Finalist" only from `Recognitions` (sealed, released, withdrawable); never
  `gates_nominees.status`. The release is a template over `facts()`; no vote count;
  `numbersNotInFacts()` is the gate any model-written variant would have to pass (none exists).
- **Directory** `/businesses` (`Directory`): alphabetical by person, never by votes or money
  (D15/D32); noindex while empty and on filtered/later pages; sandbox excluded by the active
  programme join; a person with a profile listed once.

### Phase 2: moments, AI press, winners' marketplace, mobilisers (26 Nov 2026)

`NomineeGrowthTest`, migration `2027_06_11_nominee_press_drafts.php`.

- **Moments** (`Business\Moments`, `Business\MomentCard`): a nominee's supporter thresholds
  (`NomineeMilestones::PEOPLE`, VoterReach people), `top3`/`lead` only while voting is open AND
  `StandingsService` says it is still true, a published shortlist, and winner/runner-up/finalist
  from `Recognitions` only. Cards at `/vote/{p}/{id}/moment/{kind}-{value}-{status|square}.png`
  (1080×1920, 1080×1080, FlierRaster). Shown at `/account/nomination/{id}#nm-moments` with a
  caption and share intents; the maintenance task `nominee-moments` emails one per nominee per
  tick, claimed in `gates_broadcast_log` (`moment:{id}:{kind}-{value}`) before sending, never a
  `quiet` first-look record.
- **AI press** (`Business\PressWriter`, capability `nominee.press_writer`): asked only from the
  nominee's page, `press_ai_per_day` times a day (/admin/settings → Nominee enquiries). Every text
  passes `PressKit::unsupported()` (numbers + award claims the standing does not support; claim
  words inside a recorded name are names) or the whole answer is refused. Stored in
  `gates_nominee_press` with a facts hash, re-checked on every read; the public press page never
  calls a model. With no provider: the template, said plainly.
- **Winners' marketplace** `/winners/businesses` (`Business\Marketplace`): released, public,
  unwithdrawn recognitions with a business, contained, filtered and paged in SQL; linked from
  `/winners` and `/businesses`; enquiry via the nominee's own page.
- **Mobilisers** (`MobiliserHonours`, `/vote/{p}/mobilisers`): VoteRecruit credits counted only
  while the board (`SupporterSpotlight::backers`) still counts that person for that nominee; named
  by the board's consent rule; honours only once voting closes (top 3 per nominee, top 10 per
  award, at least 3 people), carried on the existing certificate (`SupporterRecord::qualifies`)
  and as the `top_mobiliser` badge. Recognition only, said on the page.

### Phase 3: announcements that feel good — one pop-up, chosen (27 Nov 2026)

Built ON the existing pop-up (`SiteNotice::popup`, `partials/site-notice.twig`, the Spark art
set), never beside it. `SiteNotice::forPage()` now asks `Announcements\Picker::pick()` what the one
card says: a personal moment (`Announcements\PersonalMoments`, signed-in, generated from the
record — a nominee's own moment, a backed nominee announced (released Recognitions only), people
brought, a supporter threshold the public count passed, a HolidayTheme greeting on the dates typed
at /admin/campaigns/greetings, welcome back by name and Lagos time) > a staff card aimed at this
visitor (`gates_announcements`, `/admin/announcements`, Content, `content` gate) > a staff card for
everyone > the settings pop-up it began as. One a visit (30 idle minutes, VisitTracker's figure),
never on `Picker::NEVER` paths or a flow page, nothing spent by a prefetch; memory on the account
(`gates_announcement_seen`) or in the session; `drawn` is the overall cap, spent atomically.
The card is a `role="dialog" aria-modal` layer drawn `hidden` and revealed by `announce.js` (shell
script; ag:load/ag:unload; delay, longer on a first visit; waits while a form is being filled;
focus trap, Escape, focus restored; `ag-annc-closed` in CookieRegistry). Counts per card per day
in `gates_announcement_stats` via `POST /notice/event`, only for a card drawn to that session,
once each, and only where CookiePrefs allows Analytics. Staff preview is the public card
(`partials/announce-card.twig`) in a frame. `AnnouncementsTest`.

Note: the test connection has no query event dispatcher, so `DB::connection()->listen()` counts
nothing; count queries with `enableQueryLog()` (NomineeBusinessTest's insights check was vacuous
until this pass).

## Love Exchange is a module, and it must be able to leave (1 Dec 2026)

Plan: `docs/handoff/PLAN-LOVE-EXCHANGE-OPERATIONS.md` (v1.2, §0, §1A, §1B, §7). The owner's
decision: built with Africa GATES, but modular, with a new domain (same legal entity) as the
first detachment target.

**Where it lives.** `src/LoveExchange/`, namespace `AfricaGates\LoveExchange`; templates in
`templates/love-exchange/` plus `templates/admin/love-exchange.twig` (kept under `admin/` so the
console's type and colour guards read it). Tables are `lx_*`, renamed from `gates_lx_*` by
`2027_06_16_lx_module.php`, and named once in `Tables` (export order in `Tables::ALL`).

| Class | Job |
|---|---|
| `Needs` | ask → check (a larger need needs a second, different checker) → offer → accept → hand over → the asker's thank-you closes it; `categorise()` |
| `Receivers` | the person behind requests, found by `phoneKey()` (last ten digits, hashed) — the migration's backfill calls the same function |
| `Ids` | LEX ids (`LEX-ND-2026-00001`, `LEX-RCV-00001`, public `LEX-2026-AYB-001`), claimed from `lx_sequences` |
| `Operations` | Phase 0: full operations OFF by default; switching on is the owner's written exception |
| `Events` | append-only `lx_events`; selected events also go on `lx_outbox`, the only way the host hears about the module |
| `Roles` | roles given to an address, scoped station / region / programme (not yet wired to access) |
| `Export` | every table and `lx_` setting as one checksummed bundle; import into an empty module only |
| `Launch` | the "I exchange" opening date (a setting) and its confirmed waiting list |
| `Routes` | every route; `src/routes.php` mounts each group with one line |

**The boundary is ports.** Outside `Host/`, the module names no `AfricaGates\` class but a
short allowlist of host-neutral helpers. Mail, settings, who is signed in, audit and throttle
are interfaces in `Port/`, given their Africa GATES adapters (`Host/Gates*`) in
`config/container.php`. Static domain classes find the mailer and settings through `Module`.
`LexBoundaryTest` holds it (host classes, table literals inside the module, `lx_` tables queried
from the host, foreign templates) and each sweep was seen to fail on a planted break.

**Phase 0, closed.** While `lx_operations_open` is not `1`: requests are received, checked and
categorised; nothing is listed or shown publicly (the pages say `Operations::CLOSED_WORDS`, never
an empty list or a 404); offers and accepts are refused; money is not offered on the form and
refused by validation. `LexOperationsTest` is the "done means".

**The /stations console (Phase 1, 1 Dec 2026).** Station staff are MEMBERS holding a role given to
their verified address (`Roles`, granted and revoked on `/admin/love-exchange`), so the console is in
the public group, gated in `Http\StationsController::gate()` in this order: signed in → address
verified → any role → for `Roles::PRIVILEGED`, a sign-in proved by a passkey or an emailed code
(`Port\Identity::strong()`, else `stepUp()` sends one code per ten minutes and returns
`/account/confirm?for=stations`). Per station and action, `Stations::may()`; a station a person holds
no role at answers 404, like one that does not exist. Approval ceilings: Assistant ₦10,000, Manager
₦100,000, Director unlimited, Verifier none (`Stations::ceiling()`). Checks are recorded by SUBJECT
(`first_check_subject`, `2027_06_17_lx_station_console.php`) because admin 7 and member 7 are different
people; the person who registered a need never approves it alone. Staff register ASSISTED requests
(consent in the person's words) and NOMINATIONS (the nominator recorded, `consent_at` NULL, no check
until `Needs::consent()`). `LexStationsTest` is the done-means; each rule was broken and named.

**Rules and verification (Phase 2, 1 Dec 2026).** `Rules` is the one resolver. `stepsFor()`: up to ₦10,000,
an Assistant Station Manager; up to ₦100,000, a Station Manager; above that, Manager → Director → Finance; and a
Safeguarding step for anything high-risk or any money. `verify()` records the 5-test form in `lx_verifications`;
any fail declines the need, with the note as the reason. `approve()` writes one `lx_approvals` row per step, with
UNIQUE (need, step), and the last step publishes the need (`Needs::publishApproved`). Duties are checked in
`mayApprove()`: a person never approves what they registered or verified, and never two steps of one need.
Approval waits for categorisation. The estimate and the risk are fixed once any step is approved. The Director
never hands over what they approved. `hoursLeft()` is the 48-hour clock, and overdue needs list first. Offers are
accepted and released from /stations, recorded as `decided_subject`. Stations have hours, a staff-only
collection point, and a collection message the receiver reads on their link. Duplicate receivers (same name,
different phone) are merged by a manager: the merged record is kept and its phone finds the kept one. The
admin console's `check` is the host's own path and does not go through `Rules`. Migration
`2027_06_18_lx_rules.php`.

**Oversight: the dashboard and the Auditor's view (1 Dec 2026).** `/stations/dashboard` is for every station role,
scoped to that person's stations (`Stations::of`). `/stations/records`, `/stations/records/{ref}` and
`/stations/events` are for PROGRAMME-scope readers only, the Independent Auditor and the Programme Director
(`Stations::readsEverything`); anybody else gets the 404 every /stations page gives for what it hides. All of
these pass the one gate in `Http\StationPages`, shared with the queue so a new page cannot have a weaker door.
- `Metrics` writes every definition once and is pinned BY NUMBER in `LexMetricsTest`, on a fixed clock with a
  fixture of every edge case.
  - The 48-hour clock starts at `Rules::clockStart()`: registration, or consent for a nomination. The queue,
    the backlog and the dashboard all use it.
  - A request is "decided" by a verification, an admin console check, or a decline (dated only in the event log).
  - Not counted for the clock: one still inside its 48 hours, one withdrawn, a nomination waiting for consent.
  - Periods are COHORTS (needs registered in them); the backlog is now.
  - Givers are counted from offers, as distinct phones, and the page says so.
  - Targets are settings (`lx_target_*`), set by the Director.
  - What can't be measured yet shows a dash, with the phase that brings it, never a 0.
- `Records` covers the register, one record, the duties findings and the event-log search.
  - The register and its CSV carry no personal fields at all (pinned on the rows themselves).
  - Opening one record logs `record.viewed` to that record's own history (plan §6). Reading the log is not
    logged (§23).
  - The duties findings are read from the record: approvals, the role HISTORY as it stood at each approval
    (`heldAt`), the registrar, the verifier, the hand-over event. So they catch a rule broken on a path that
    skipped the rules, such as the admin console's one-press publish.
  - People are named through `Port\Identity::people()`, one query per kind of person; someone no longer on
    record shows as "Member #41 (no longer on record)".
  - Filter lists are built from the log. Every action has words in `Events::WORDS`, and a sweep fails when one
    is missing.
  - Exports go through `Support\Csv` (formula-safe), start with when, who and the source query in words, and are
    themselves logged.
- Staff screens use `Needs::STAGE_WORDS`. `STATUS_WORDS` is the person's own voice and only their link uses it.
- Design: one hue (ink on the tint track; 12:1 light, 11:1 dark), every bar beside its figure in words, a table
  view of every chart, and register tables that stack into labelled cards below 720px. Rendered and checked at
  1280 and 390 wide.

**Reports and the transparency page (1 Dec 2026).** `Reports`, migration `2027_06_19_lx_reports.php`.
- **Three kinds:** weekly per station (sent to its Manager and Assistant), monthly for the programme (Director,
  Finance), and quarterly (Director, Finance, Auditor).
- **Periods** are read in the display zone, and only a FINISHED one is reported. The unfinished one is the
  dashboard's.
- **A report is SEALED** in `lx_reports.payload_json` with its SHA-256.
  - It never recomputes. A stored payload that no longer matches its seal shows nothing and says so.
  - Generating a period again writes version 2 beside version 1.
- **What a report holds:**
  - the period's COHORT, by `Metrics`' own definitions
  - the ACTIVITY in it (event-log steps inside the window, for requests registered at any time)
  - the backlog at generation
  - what isn't measured yet
  - a separate PUBLIC section (`publicPart()`), the only thing the public ever sees
- **The schedule:** `Reports::sweep()`, every maintenance tick.
  - The last complete week, month and quarter each get their report once.
  - Each is sent once, CLAIMED before any mail goes; `LexReportsTest` replays two ticks holding the same unsent
    row.
  - Nothing is reported before the programme existed.
  - With no transport, reports are made but left unclaimed.
- **Report mail** carries counts and a link, never a name.
- **`/stations/reports`:** reads follow `Reports::mayRead`. The Director generates a finished period again and
  publishes a finished quarter, never a running one.
- **`/love-exchange/transparency`** shows counts since the start, plus the published quarterly reports as sealed.
  - "Checked in person" counts `first_check_at` by ANY path, so admin-console checks aren't missing from it.
  - Money is "not measured yet", never 0.
  - No declines by station and no amounts per request.

**Rehearsed moves.** `LexExportRoundTripTest` exports, empties, imports and compares every
table's SHA-256. `LexModuleMigrationTest` runs the migration over the old `gates_lx_*` names with
rows in them, which the harness (an empty database) otherwise never does. The ref-width repair
and the `insertOrIgnore` sequences prove themselves only on MySQL: run
`scripts/mysql-parity.sh --filter 'Lex|LoveExchange'`.

**The screens, and the rules they are drawn to (1 Dec 2026).** Emil Kowalski's design-engineering
rules for motion and press, and Impeccable's craft floor in its *Operate* mode for everything else
(precision and restraint, the tool disappears into the task). What that decided, so nobody re-derives
it:

- **One request per card, ONE next step drawn as the primary.** The station queue drew the five-check
  verification open on every card: three requests were fifteen fieldsets, and the overdue one could
  not be found in them. The checks now fold (`<details>`, no script) and only the first card, the
  most urgent, opens. Categorise and Decline fold under it. A fold opens WITHOUT animation (it is
  opened tens of times a shift); only its chevron turns, 160ms on the strong ease-out.
- **Pass / Fail / Not applicable is a segmented control of three real radios**, so the post and the
  arrow keys are unchanged. The note opens under a row once it is answered Fail, by `:has()`; without
  `:has()` it is always shown, which is the safe direction.
- **Durations are in the unit a person reads them in** (`stations/_dur.twig`): "75 days", not
  "1,821 hours". Under two days the hours stay, because that is the unit the 48-hour promise is in.
- **Section tabs are an underline; filters are chips; the period is a segmented control.** The first
  build drew all three as identical pills, three rows of them before the dashboard's first figure.
- **No kicker above a heading** (Impeccable bans it outright): the app bar already says where you are.
  A state that matters sits under the heading as a fact (`.lxf__state`).
- **Figures are one panel divided by hairlines**, not a grid of equal cards; four lead, the rest are
  quieter. Each cell draws its own rule as a 1px shadow, so a short last row ends in white.
- **No glyph stands in for an icon**: the step markers are drawn rings joined by a rule (they were
  `○`/`●`, at the fallback font's size and baseline). Chevrons are drawn borders.
- **Every pressable answers the press** (`scale(.97)`, `.985` for a whole row) on the strong ease-out;
  hover is only under `(hover:hover) and (pointer:fine)`; `prefers-reduced-motion` removes the
  movement and keeps nothing that moves.
- **The visually-hidden class on the public shell is `.ag-sr`.** `.sr-only` lives only in the judge
  console's `a11y.css`, so on these pages it hid nothing: the queue's "Note" labels had been showing.

**The public pages are white, sleek and styled, modelled on Nomba's APP (owner, 1 Dec 2026).** What is
needed, a need, Ask, Request sent, Your request, Exchange, Transparency and the not-found page sit in
`.lxp`.
- A compact, left-aligned title and one grey line of context. The app bar already names the page, so a
  centred poster headline repeating it was noise.
- The needs list is ONE hairline panel of rows, like an app's activity list: kind badge, the person's own
  words (two lines, never an ellipsis), "station · kind", then at the end the freshness ("2d") or
  "2 offered".
- The station filter is a `<details>` menu; the kinds are one row of chips. Two scrolling rows of chips
  read as clutter.
- "Checked in person" is said ONCE, as a pill on the need page. It was on every card, eleven times, about
  a list where every item is checked by definition.
- Soft panels use the near-white `ground`, never the beige `tint`. Cards are a hairline with no lift.
  There is one green action per screen, full width on a phone.
- Style comes from what carries meaning: the coloured kind badges, the type and the figures.
- Two earlier passes were rejected and removed: the landing's colour bands with turning shapes, then a
  centred white poster over a grid of picture cards.

**Smarter, on the model of a giving page (owner, 1 Dec 2026: "like GoFundMe").** Research behind it:
- people in a hard moment stop where they can't see what happens next;
- standardised, scannable requests are what a mutual-aid list needs;
- impact numbers need saying in words, and candour about limits.

What was built:
- **Need cards** (`/love-exchange/needs`). The kind is drawn as the landing draws a gift (`_marks.twig`
  `lxm.kind()`), in place of a photograph of anybody. Each card shows where the need is, when it was
  checked ("Checked in person · 2d"), and how many neighbours have offered. The band leads with the count:
  "11 needs waiting · across 5 Love Stations".
- **The offer count** comes from `Needs::OFFER_LIVE` through `offerCount()`. It is a COUNT, never who, and a
  released offer is not counted. `LexPublicNeedTest` was seen to fail when released offers were counted.
- **A need's page is a campaign page:** the story on the left (kind, "checked in person by the X Love Station",
  the offers, how giving works in four steps, share by WhatsApp or email), and on the right a sticky panel with
  the form and **the Love Exchange promise**, this product's version of a giving guarantee. On a phone, a
  button in the band jumps to the form.
- **Ask** shows what happens after you press send *before* the form asks for anything.
- **Your request** says "What happens next" for every open stage, and says whether anything is on you.
- **Transparency** reads its row of figures once in a sentence, using only figures already on the row.

The landing's icon set moved from a `set` inside `landing.twig` into `_marks.twig` (`lxm.icon(name)`),
so there is one copy of each path.

**The seven categories of need, and classification (owner, 1 Dec 2026).**
- A person asks for a SPECIFIC need (`Needs::ITEMS`, e.g. "School fees") from one list grouped by the seven
  categories (`Needs::KINDS`: food, clothing, education, health, shelter, livelihood, services).
  - The category follows from the need (`kindOf()`), so the two cannot disagree.
  - `lx_needs.kind` holds the category and `lx_needs.item` the need.
- **There is no money or cash category.** A need met by paying somebody (`PAID_ITEMS`: fees, scholarships,
  medical bills, medication, rent, utilities, transport) is paid directly to the provider.
  - Each is a larger need (two checks) and takes the Safeguarding step.
  - None is offered while full operations are off (`Needs::items()`).
- **Classification** (stored in `category`): Survival, Essential, Developmental, Transformational,
  Desirable. Set by station staff, with each one's purpose beside the choice (`CLASS_PURPOSE`).
- **Emergency is an urgency** (Emergency, Urgent, Normal), never a category, because an emergency can
  happen in any of the seven.
- `2027_06_20_lx_places.php` maps old values once:
  - kind: time, skill, visit, word and money → services; item → clothing.
  - category: livelihood → transformational; learning → developmental.
  - urgency: critical → emergency; high → urgent.

**Where a person is, and which station serves them (`LoveExchange\Places`).** The Ask form asks Country,
State and Local Government (a typed field with suggestions that follow the state).
- Stations in the person's own Local Government come first. They choose theirs, or it is chosen for them
  when there is only one.
- When their Local Government has none, the NEAREST station is chosen, said with a rounded distance, and
  can be changed. Nobody asking for help is sent off to open a station (owner's decision).
- "Nearest" is measured between approximate place centres: Lagos's twenty Local Governments, otherwise
  the state capital.
- ONE matcher: the page asks it through `/love-exchange/ask/match` (`love-exchange-ask.js`) and the
  server asks it again on submit, so a browser without script gets the same station.
- `LexPlacesTest` was seen to fail when the matcher guessed among several local stations.

**Applying to open a station (`/love-exchange/open-a-station`, `LoveExchange\StationApplications`).**
- What it takes (`REQUIREMENTS`, one list read by the page and agreed to by the tick) comes BEFORE the
  form: a public venue, a weekly time, two coordinators from different households, a community
  reference, the rules, and training.
- The application is a record to call back on (`lx_station_applications`). It never opens a station or
  gives a role.
- It is read in the admin console's "Station applications" tab. The event log carries where and what
  kind of venue, never who.
- It is linked from the landing's stations section and the needs page.

**Forms follow GOV.UK's question pattern on one page**: titled groups (fieldset and legend), a line saying
why each group is asked, "(optional)" in words, and an error summary at the top that links every problem
to its field (and takes focus). Native controls only; a short set of answers is shown as choices rather
than a dropdown.

**`.sr-only` in an admin template, `.ag-sr` on a public page**: each surface loads only its own.
`VisuallyHiddenClassTest` checks both directions. The admin direction was found when an earlier public
fix swept `admin/love-exchange.twig` along with it and made its labels visible.

## Nominee profiles at `/@handle`, documented impact, and the shop link (14 Dec 2026)

Version date: 14 Dec 2026. Owner: **to be named by the product owner** (the org standard
requires one; nobody has been assigned yet).

**What it is.** Every public nominee and every approved registry profile has one address,
`/@handle`, drawn like a social profile: cover, avatar, follow, counts, and tabs. The tabs
depend on the profile's kind (`Social\ProfileKind`, about 25 kinds in three families:
person, organisation, business). The kind is read from the category, organisation, tagline
and award, and staff correct it on the nominee edit page ("Public profile" card). The
correction stays within the family the nomination gave.

- `Social\Handles` mints and resolves handles (`gates_handles`, migration
  `2027_06_25_handles.php`). A handle is never re-issued. A nominee row with a linked profile
  answers to the profile's handle, and the old address 301s there. `/registry/{slug}` 301s to
  `/@handle`; only the owner's `?edit=1` screen stays.
- `Social\SocialProfile` builds the page; `HandleController` serves it with one canonical
  per person and `Schema::socialProfile()` as the JSON-LD (ProfilePage, the kind's schema.org
  type, awards, `sameAs`, `subjectOf` press, `makesOffer` shop products).
- **Documented impact** (`PublicImpact`, migration `2027_06_24_evidence_public.php`): staff
  check a nominee's evidence at `/admin/nominees/{id}/impact` and choose what is public. Only
  checked items appear on the Impact tab and the vote page.
- **Search engines.** The sitemap lists `/@handle`. Google reads it and the JSON-LD. Bing,
  Yandex, Seznam and Naver are also told through IndexNow (`Seo\IndexNow`, hourly in
  `Maintenance`, the key served at `/indexnow/{key}.txt`). The switch is in Settings beside the
  visitor counting. It only ever sends public profile addresses, and only from an https host
  that is not a test or reserved name.
- **The shop link** (`Social\ShopMakers`, migration `2027_06_26_shop_makers.php`). A product
  can name its maker: in the product editor, set "Made by" to the @handle (a pasted
  profile address works too). The product then shows on that profile's Business tab, and its
  shop page links back with "Made by …". It stores the holder, not the handle text. A typo
  is refused and the previous maker is kept. A maker who stops being public is simply not
  named, and the product keeps selling.

**Procedure — putting a nominee's product in the shop:** create the product as usual under
Shop → Products, type the nominee's @handle in "Made by", save, and open `/@handle?tab=business`
to check it appears.

Held by `HandleProfileTest`, `PublicImpactTest` and `IndexNowTest`.

**Known limit:** an unregistered person nominated in two categories has two nominee rows, so
two handles, until staff link them to one profile or merge them.

## Printed award certificates (23 Dec 2026)

`/admin/certificates` prints them, `/certificate/{code}` checks them, and the release issues them.
Runbook: `docs/CERTIFICATES.md`. Not to be confused with `/certificates/{digits}`, a supporter's
community recognition.

- **The placing is the sealed standing** (`ReleasedStanding` + `Recognitions::standingOf()`), so a
  certificate and a public recognition cannot name different people. An edition in `results` with
  no seal prints nothing: there is no announcement to print.
- **`active_key` is UNIQUE and null once revoked**, so the database refuses a second standing
  certificate while keeping every old number answering.
- **`sendPending()` claims a row before it sends.** It runs in the 15-minute maintenance list.
  Held is not failed: a deferred message waits and costs no attempt.
- **Before the release the public page confirms nothing**, because confirming a winner's
  certificate would announce the winner.
- **`AGText-Bold` has an EMPTY glyph for the combining grave**, so "Adébáyọ̀" lost a tone mark with
  no error. `CertificateRenderer::undot()` sets the accented letter from DM Sans and draws the
  dot. Tickets and letters still have the fault.

Held by `CertificateServiceTest`.

## The champions' own words (23 Dec 2026)

Each award's Campaign form edits its champions' titles, prize introduction, thank-you, collection
instructions and email, and can switch the email off. Runbook: `docs/CHAMPIONS.md`.

- **`AwardCampaign::CHAMPIONS` is the one list**; the form, `of()`, `save()` and `typed()` loop it.
  Blank means the standard wording. `championName()` is the one answer to what a title is called.
- **The rule for winning is not editable**: those sentences describe `DailyChampion`.
- **A mistyped `{placeholder}` is refused at save**, and `fill()` is one pass, so a supporter's
  name cannot fill anything in.
- **Off claims nothing.** Switched back on, a champion whose period is still due is then told; the
  overall champion is due until the edition is archived.

Held by `OfferAndChampionTest`.
