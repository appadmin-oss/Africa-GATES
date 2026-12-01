# Handoff: Love Exchange module build (work in progress)

**Date:** 30 Nov 2026 · **Branch:** `afv/loving-johnson-gu8b85` · **State (1 Dec 2026):** steps 1–10 below are
DONE and tested — see "Status, 1 Dec" at the end. Phase 1 (plan §7) is next. The original WIP notes follow
unchanged, for the reasoning.

Read first:
1. `docs/handoff/PLAN-LOVE-EXCHANGE-OPERATIONS.md` (v1.2). This is the plan being built. §0, §1A, §1B and §7
   matter most.
2. `CLAUDE.md`, especially the MySQL/SQLite traps, the ENUM rule and "prove a sweep fails".

## Owner decisions already made (don't re-ask)
- **Build Love Exchange together with Africa GATES, but modular.** It must be able to detach later.
- **Detachment target: a new domain, same legal entity** (plan §1B step A). A separate deployment is only an
  option.
- **Phase 0 guard first:** full operations stay OFF until switched on, and switching on is a written exception by
  the owner.
- Caveman-style short replies to the user ("caveman mode" is on until they say otherwise).

## Open questions still waiting on the owner
These are in the plan, §9:
- the real LEX-01…27 form list
- the wording of the 12 readiness controls
- which station opens first
- where the encryption key lives
- how collection codes are delivered (SMS, WhatsApp or printed)
- whether the general love fund takes money on 1 Dec
- the dedicated bank account and Paystack subaccount (explained to the user as: a second organisation account
  used only for Love Exchange)
- the domain name and who controls its DNS

**Urgent:** the Phase 0 guard has to reach production before the 1 Dec campaign launch. Until it's deployed,
production still lets the public offer on needs and ask for money.

---

## What is done in this WIP commit

**Code moved into the module**, using `git mv` so history follows. Namespace `AfricaGates\LoveExchange`:

| Was | Now |
|---|---|
| `src/Services/LoveExchange.php` | `src/LoveExchange/Needs.php` (class `Needs`) |
| `src/Services/ExchangeLaunch.php` | `src/LoveExchange/Launch.php` (class `Launch`) |
| `src/Controllers/LoveExchangeController.php` | `src/LoveExchange/Http/PublicController.php` |
| `src/Admin/Controllers/LoveExchangeController.php` | `src/LoveExchange/Http/ConsoleController.php` |
| `templates/pages/love-exchange.twig` | `templates/love-exchange/landing.twig` |
| `templates/pages/love-exchange/*.twig` | `templates/love-exchange/*.twig` |

The admin template stays at `templates/admin/love-exchange.twig`, because the console's type and colour guards
read `admin/`.

References were rewritten with perl in `src/routes.php`, `config/container.php`, `src/Support/Maintenance.php`,
the four LX tests and the template comments. **Check them**, as the rewrite was mechanical.

**New module files:**

| File | What it is |
|---|---|
| `Tables.php` | Every `lx_` table name once, plus `ALL` in export order |
| `Module.php` | Static registry: `settings()` and `mailer()`, defaulting to Gates adapters |
| `Port/` | `Mailer`, `Settings` (`get`, `set`, `all`), `Identity` (`staff()` with subject, id, email, can_write and owner; `member()`), `Audit`, `Throttle` |
| `Host/` | `GatesMailer` (wraps a nullable OtpService and EmailOptOut), `GatesSettings` (refuses non-`lx_` keys; `all()` uses `LIKE 'lx%'` plus a PHP prefix check, deliberately with no escaped LIKE), `GatesIdentity` (subjects `gates:admin:N` and `gates:user:N`), `GatesAudit`, `GatesThrottle` |
| `Operations.php` | Phase 0 switch, setting `lx_operations_open`, default off. `set()` is owner only, and turning it on needs a reason of at least 10 characters. Records `operations.opened` / `operations.closed` events. |
| `Ids.php` | LEX ids (`LEX-RCV-00001`, `LEX-ND-2026-00001`, …), public ref `LEX-2026-AYB-001` and station `LEX-ST-AYB`, all claimed from `lx_sequences` inside a transaction |
| `Events.php` | Append-only `lx_events`. Events listed in `Events::OUTBOX` are also written to `lx_outbox` with public data only. Has `undelivered()` and a claimed `delivered()`. |
| `Roles.php` | 8 roles, scoped station, region or programme, given to an email (hashed `lx-role\|email`). Has `grant`, `revoke` (reason required, the row is kept), `held`, `can`, `stationsFor` and `covers`. **Not yet wired to access control.** |
| `Export.php` | `bundle()` and `import()` into empty tables only, with a SHA-256 per table |

**Migration `database/migrations/2027_06_16_lx_module.php`:**
- renames `gates_lx_*` to `lx_*`
- MySQL only: widens `ref` to VARCHAR(32), as a repair guarded on the live width
- adds `lx_programmes` and `lx_regions`, seeding Love Exchange and Alimosho NGN
- adds station columns `region_id`, `code`, `display_name` and `level`, and seeds the codes AYB, EGB, IKT, IJY,
  IGD, MSN and IDM (display names Ayobo–CACENTRE and Egbeda–CACENTRE)
- adds `lx_receivers`
- adds need columns `lex_id`, `public_ref`, `receiver_id`, `category`, `urgency`, `value_minor`, `currency`,
  `channel` and `registered_by`
- adds `lx_sequences`, `lx_events`, `lx_outbox` and `lx_roles`
- backfills LEX ids and receivers for existing needs

**`Needs.php` changes:**
- table constants throughout
- `kinds()` hides money while operations are off, and `validateAsk` refuses money then
- `storeAsk` creates or links a receiver, assigns `lex_id` in one transaction and records `need.registered`
- `check()` assigns `public_ref` on publish and records an event
- `openNeeds()` and `publicNeed()` return nothing while operations are off
- `offer()` and `accept()` are refused while operations are off
- events on decline, accept, release, hand-over, thank and withdraw
- new `categorise()`, with category and urgency separate and value in minor units
- `queue()` adds the station code and the category and urgency labels

**`Launch.php` changes:** address normalising and hashing now go through `Module::mailer()`, and `sweep()` takes
a `Port\Mailer`.

## What is NOT done (the next agent's list, in order)

1. **Write `src/LoveExchange/Receivers.php`.** `Needs::storeAsk` calls
   `Receivers::findOrCreate(int $stationId, string $name, string $phone, string $email, string $channel,
   ?string $registeredBy): int`, and the class doesn't exist yet.
   - Its `phone_key` **must** equal the migration's: `hash('sha256', 'lx-phone|' . substr(<digits only>, -10))`.
     Keep one function and have the migration's formula documented against it.
   - New receivers get `Ids::next(Ids::RECEIVER)`.
2. **`Launch::opensAt()` and `setOpensAt()`** still read and write `gates_settings` directly. Move them to
   `Module::settings()`. Note that `setOpensAt` writes `updated_at`/`updated_by`, which `Port\Settings::set` doesn't
   carry.
3. **`Export::bundle()`:** `lx_sequences` has no `id`, so order it by `scope` then `year`. `order()` currently
   returns only `scope`.
4. **The controllers still reach into the host.**
   - `PublicController` uses `Notifier`, `OtpService`, `RateLimitService` and `UserAccountService`. Change its
     constructor to take `Port\Mailer`, `Port\Throttle` and `Port\Identity`.
   - `ConsoleController` uses `AuditService` and `Permissions`. It should take `Port\Audit` and `Port\Identity`.
   - Move the `/love-exchange` landing closure out of `routes.php` into `PublicController::landing()`.
   - Add a `src/LoveExchange/Routes.php` with `publicRoutes($g)` and `consoleRoutes($a)`, and replace the inline
     blocks in `src/routes.php` (around lines 2758–2786 and 5055–5057) with one line each.
   - Wire `config/container.php`: the factories for both controllers and for each port, plus
     `Module::useMailer(new GatesMailer($c->get(OtpService::class)))` when the container is built.
   - `Maintenance.php` line ~208 must pass `new \AfricaGates\LoveExchange\Host\GatesMailer($this->mailer())` to
     `Launch::sweep`.
5. **Console actions** in `ConsoleController::act`:
   - `operations`: `Operations::set`, with the staff from Identity and a reason
   - `categorise`: category, urgency and naira converted to kobo

   Then the admin template: a switch panel showing the state, plus the reason field, and a categorise form per
   need. Pass the actor subject to `decline` and `handOver`.
6. **Public templates.**
   - `ask.twig` must list `Needs::kinds()`, not `KINDS`.
   - `needs.twig` and `need.twig` must say `Operations::CLOSED_WORDS` while closed, not render an empty list or
     a 404.
   - Show `public_ref` where a reference is shown.
7. **Tests to fix.**
   - The four LX tests still query `gates_lx_*`: change them to `lx_*` or, better, `Tables::`.
   - `ExchangeLaunchTest`'s fake OtpService must be wrapped in `GatesMailer` before `sweep()`.
   - Tests that offer or accept must switch operations on in `setUp`, with `gates_settings` key
     `lx_operations_open` = `1`.
   - Add a test that money, offers and publication are refused while operations are off. That is Phase 0's
     "done means".
8. **New tests** (each one broken first, then restored, before it's trusted):
   - `LexBoundaryTest`: `src/LoveExchange/` excluding `Host/` must not reference `AfricaGates\` outside the
     module, except an allowlist with reasons (`Support\SchemaHas`, `SchemaIndex`, `ClientIp`, `SiteUrl`,
     `DisplayTime`, `Ics`). It must also allow no table literal outside `Tables`, and no template outside
     `love-exchange/` and `admin/love-exchange.twig`.
   - `LexIdsTest`: formats, per-year restart, per-station public refs, and the backfill continuing the same
     series.
   - `LexOperationsTest`: owner only, reason required, events written.
   - `LexRolesTest`: scope coverage station, region and programme; revoke keeps the row.
   - `LexExportRoundTripTest`: export, truncate, import, compare every table digest.
   - A migration test: the rename on a database that already has `gates_lx_*` rows.
9. **Run the suite** (`mv .env` away, clear `var/data` locks; see CLAUDE.md). Then run `php scripts/build-min.php`
   if any CSS or JS changed. Then `scripts/mysql-parity.sh --filter 'Lex|LoveExchange'`: the ref-width repair and
   `insertOrIgnore` sequences only prove themselves on MySQL.
10. **Update `docs/CODEBASE-INDEX.md`** and the CLAUDE.md sections that name `Services\LoveExchange`, then commit
    and push.

After that, Phase 1 continues as plan §7 describes:
- the `/stations` console with its own layout, using `Roles` for access and 2FA for `Roles::PRIVILEGED`
- assisted and nominated registration
- the 5-test verification form and the threshold resolver (Phase 2)

---

## Status, 1 Dec 2026: the WIP list is done

All ten steps are done. What each became:

1. `src/LoveExchange/Receivers.php`. `phoneKey()` is the one spelling; the migration's backfill now CALLS it
   instead of carrying a copy.
2. `Launch::opensAt()`/`setOpensAt()` go through `Module::settings()`. Who set the date is a `launch.scheduled`
   event in `lx_events`, not the host's `updated_by` (a host admin id); `GatesSettings::set` stamps `updated_at`.
3. `Export::order()` returns `['scope', 'year']` for `lx_sequences`.
4. `PublicController` takes `Port\Throttle`, `Port\Mailer` and `Port\Identity`; `ConsoleController` takes
   `Port\Audit` and `Port\Identity`. The landing closure is `PublicController::landing()`. Routes live in
   `src/LoveExchange/Routes.php` (one line each in `src/routes.php`). The container wires every port, and building
   the mailer registers it with `Module`. `Maintenance` passes `GatesMailer` to `Launch::sweep`, **or null when
   there is no transport**: `sweep` claims each row before it sends, so a port wrapping nothing would have marked
   the whole waiting list as told while telling nobody.
5. Console actions `operations` (owner only, reason) and `categorise` (naira in, kobo stored), with the switch
   panel and a categorise form per need. `decline` and `handOver` get the actor's subject.
6. `ask.twig` lists `Needs::kinds()`. The needs list and a need's page say `Operations::CLOSED_WORDS` while closed
   (the need page answers 200, not 404). `public_ref` is shown on the list, the need page and the console.
7. The four LX tests use `lx_*`, `ExchangeLaunchTest` wraps its fake in `GatesMailer`, and the flow tests switch
   operations on in `setUp`. `TestCase` resets `Module`'s registry per test.
8. New: `LexBoundaryTest`, `LexIdsTest`, `LexOperationsTest`, `LexRolesTest`, `LexExportRoundTripTest` and
   `LexModuleMigrationTest`. Each sweep was broken on purpose and named the break. One exception is recorded in
   its own docblock: the `(scope, year)` export order cannot be told apart from `scope` alone on SQLite.
   `Roles::stationsFor()` now orders by id (the test found it unordered).
9. Full SQLite suite (1 Dec): 8,499 tests. The only failures are ones that fail identically on `c0127aca`, before
   this work: CelebrateNigeriaSeed (13 + 1 error), Passkey (8), ChallengeFlier (2) and MoneyTargetDisplay (1).
   DiscoverPage failed in that run only because it crossed midnight into a new month, and it passes on its own.
   AliasRedirectTest was mine (it read only `src/routes.php` as text) and is fixed. **MySQL 8.0 parity**
   (`scripts/mysql-parity.sh --filter 'Lex|LoveExchange|ExchangeLaunch'`): 67 tests green, including the
   migration over the old names, the ref widening and the sequences.
10. `docs/CODEBASE-INDEX.md` has a Love Exchange section, and CLAUDE.md a short rule on the module boundary.

**Still urgent:** deploy, then apply `2027_06_16_lx_module.php` on production from the admin layout. Until then,
production still publishes needs and takes offers. `/lovex` 301s to `/love-exchange` (the alias table in
`src/routes.php`), and that stays. A deploy note listing the old files to delete went to the owner with the zip.

**Still waiting on the owner:** everything in "Open questions" above.

**Next:** Phase 1 as plan §7 says: `/stations` with its own layout, `Roles` for access, and 2FA for
`Roles::PRIVILEGED`; assisted and nominated registration (`Receivers::findOrCreate` already takes `channel` and
`registeredBy`).

---

## Phase 1, 1 Dec 2026: the /stations console

**Shipped:**
- `/stations`: `src/LoveExchange/Http/StationsController.php`, `Stations.php`, `Routes::stationRoutes()`, and
  templates in `templates/love-exchange/stations/`. It extends the public shell with the Love Exchange flow styles.
- Roles are given and taken away on `/admin/love-exchange` ("Station roles").
- A second step for privileged roles, through the identity port. `AccountSwitchController` accepts
  `for=stations`.
- Assisted and nominated registration, with consent before a nomination can be checked.
- Approval ceilings, and checks recorded by subject.
- Migration `2027_06_17_lx_station_console.php` (subjects, consent; MySQL uses `CONCAT`, because `||` there is OR).
- Tests: `LexStationsTest` (10). Every rule was broken on purpose and named its break; the read-only rule needed
  an auditor who also manages a station to be caught. Plus a roles case in `LoveExchangeAdminTest`.

**Phase 2, also 1 Dec 2026:**
- **Done:**
  - The 5-test verification form.
  - `Rules`: the threshold resolver and `lx_approvals`.
  - The 48-hour clock.
  - Accepting and releasing offers from /stations.
  - Station hours, the collection point and the collection message.
  - Merging duplicate receivers.
- **Tests:** `LexStationsTest` (17); each rule was broken and named its break.
- **Open:**
  - Verification evidence photos, which wait for a storage port.
  - The admin console's `check` still publishes without `Rules`. Decide whether to retire it once stations run.
  - The Auditor's whole-programme view.
  - The dashboard (§3.10).
  - Money (Phase 3).

---

## Oversight, 1 Dec 2026: the dashboard and the Auditor's view

**Shipped:**
- `/stations/dashboard` for every role, scoped to their stations, with the Director's targets form.
- `/stations/records`, `/stations/records/{ref}` and `/stations/events`, with CSV exports. These are for the
  Auditor and the Director at programme scope.
- Definitions are in `Metrics` and `Records`; see CODEBASE-INDEX, Love Exchange, "Oversight".
- Tests: `LexMetricsTest` (7) and `LexOversightTest` (13). Fifteen deliberate breaks were each named by a test.

**Decided here, worth the owner's eye:**
1. **The clock starts at consent for a nomination.** A station can't be late for what it wasn't allowed to do.
2. **Givers are "counted from offers"** until giver registration exists, and the page says so.
3. **The station QUEUE shows names to staff and isn't logged per view.** It is the station's own work. Opening a
   RECORD in the Auditor's view IS logged. Plan §6 says "every read of a receiver record by a privileged role";
   if the owner reads that as the queue too, the queue needs a log line per page view.
4. **The admin console's one-press publish is flagged "Broken"** in the duties findings, because it skips the
   approval steps. This is the open question from Phase 2: retire it once stations run.

**Reports and the transparency page: done 1 Dec 2026 (below).**
- The daily rollup. It isn't needed at pilot scale; `Metrics` is the definition it must reproduce.
- Money, inventory, independent confirmation and complaints figures, which arrive with Phases 3 to 5 (listed on
  the dashboard as "Not measured yet").

---

## Reports and the transparency page, 1 Dec 2026

**Shipped:**
- `Reports`, `Http\ReportsController`, migration `2027_06_19_lx_reports.php`, and a maintenance task
  (`love-exchange-reports`).
- `/stations/reports`, `/stations/reports/{id}` (printable) and `/stations/reports/{id}.csv`.
- `/love-exchange/transparency` and `/love-exchange/transparency/{id}`, linked from the landing page.
- Tests: `LexReportsTest` (12). Fourteen deliberate breaks were each named.

**Decided here, worth the owner's eye:**
1. **Recipients.** Weekly reports go to the station's Manager and Assistant, not its Verifiers. Monthly goes to
   the Director and Finance. Quarterly also goes to the Auditor.
2. **Sealing.** A report is sealed and never recomputes. A correction is a new version beside the old one.
3. **What the public sees:** counts by category and by station, requests checked, help handed over, and
   thank-yous. It never shows declines by station (at pilot size "one declined at Ijaiye" is a person) or amounts.
4. **Publishing is the Director's act,** quarter by quarter, and only once the quarter has finished.

**Next:** Phase 3 (money), which gives the transparency page its "received and spent by fund".
