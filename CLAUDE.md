# Africa GATES — notes for anyone (or anything) working in this repo

Start with `docs/CODEBASE-INDEX.md`. This file is only the handful of facts that have each
caused a real, shipped bug — the ones worth knowing *before* you write the first line
rather than after the review.

**On 3 Oct 2026 the old public pages were destroyed** — every template on `layout/gates.twig`
(and that layout), their partials and page stylesheets; see `docs/handoff/DESTROYED.md`. Where
a section below names one of those files, it describes the rule the rebuild owes, not a file
you will find; each page's rules are in `docs/handoff/inventory/`.

## The stack, and the two shapes of it

PHP 8.4 · Slim 4 · Twig 3 · Eloquent's Capsule used as a **query builder only** (no models,
no ORM). Tables are `gates_*`.

**Production is MySQL; dev and the test harness are SQLite.** This divergence is the single
most productive source of bugs in this codebase, because SQLite forgives what MySQL
enforces:

- SQLite ignores integer widths and `ENUM`. A value that fits in dev fails in production —
  `TINYINT UNSIGNED` caps at **255**, which has bitten a `sort_order` already.
- **And `INSERT IGNORE` does not refuse an oversized id, it CLAMPS it.** Thirty test files
  seeded `gates_award_programmes` with ids like `9800`; on MySQL every one of them became
  **255**, so they all resolved to the same programme. A nominee's submission pointed at
  255 while their questionnaire config had been saved for 9800, nothing matched, and
  `styleFor()` quietly served the guided form to somebody the programme had configured for
  an interview. Twelve tests asserted an interview screen and got a questionnaire.
- **A value outside an `ENUM` is `Data truncated`, not an error you will notice.** Two
  shipped: `JudgeSchedule` filtered the schedule screen on a status `'scheduled'` that
  `gates_interviews.status` has never allowed — so it matched nothing on production, while
  `'draft'` ("created, nobody told yet") was missing from the same list and never appeared
  on the one screen whose job is listing sittings. Both lists claimed the same thing in the
  same words; only `InterviewService::PENDING` was right. One resolver, never two.
- **Correcting a constraint needs a repair migration, not a corrected definition.** A
  migration that rebuilds its table only when the table is *empty* leaves the old
  constraint on every database that has rows, permanently. `gates_event_invites.audience`
  shipped as `ENUM('principal','child','judge')` and was corrected to
  `ENUM('nominee','judge')` one commit later; production kept the first. `'judge'` is in
  both sets and `'nominee'` is in neither, so "Build the list" minted judges and only
  judges — while dev, whose table was built fresh from the corrected definition, was
  correct and green. See `2026_11_06_invite_audience_widen.php`.
- MySQL normalises a `T`-separated datetime when it lands in a `TIMESTAMP` column. SQLite
  stores the string verbatim, so `2026-01-01T09:00` compares wrong and a comparison that
  passes every test silently rejects real input.
- **And with milliseconds and a zone it is not normalised, it is REFUSED** — and that broke
  every recurring gift on production. Paystack sends `2026-10-04T09:00:00.000Z`; it went
  straight into `next_charge_at`, and into `confirmed_at`/`created_at`/`last_charge_at` on
  the donation row. Strict-mode MySQL answers `Incorrect datetime value`, the statement
  throws, and `PaymentController`'s webhook catches `Throwable` and still returns **200** —
  deliberately, so the gateway does not retry for three days. So `subscription.create`
  never activated anything (the row stayed `pending` and `email_token`, which is the
  donor's stop button, was never stored) and `charge.success` never minted the donation
  row: the second month's money arrived in the bank and nowhere else, which is the exact
  failure `RecurringGiving::chargeArrived()`'s own docblock says it exists to prevent. All
  of it green in the suite. One normaliser now — `RecurringGiving::stamp()` — and it
  returns **null** rather than throwing, because a date the gateway sent must never cost
  somebody the ability to stop giving us money.
- **A float written into a `TINYINT` is rounded on MySQL and stored verbatim on SQLite**,
  which makes a fixture assert on data the platform cannot hold. `gates_judge_criteria_scores.score`
  is `TINYINT`; `CommunityHalfDarkTest` wrote panel marks of `7.9` and `8.0`, so on SQLite
  two nominees were a tenth of a mark apart and on the production database they were
  IDENTICAL — while the test asserted the difference decided the award. A judge writes whole
  numbers, so with four equally weighted criteria the reachable averages are quarters. The
  helper now builds the mark from whole scorecards and fails loudly when asked for one they
  cannot produce.
- **SQLite does not enforce a foreign key here at all, and the harness turns them off.**
  `gates_audit_log.admin_id` has an FK to `gates_admins`, and 71 call sites write
  `(int) ($_SESSION['admin_id'] ?? 0)`. There is no admin 0, so MySQL refused every row
  written without a live session — cron, the console, an expired session — and
  `AuditService::record()`'s catch swallowed it. The audit log was failing at the one
  moment it matters most, green in the suite the whole time. Normalise a sentinel where it
  is written, not at 71 call sites, and pin it on the **stored value** so the assertion
  survives `PRAGMA foreign_keys = OFF`.
- **And one trap runs the other way, which is worse.** `LIKE` needs its wildcards escaped;
  MySQL's default escape is a backslash and **SQLite has none at all**. So
  `LIKE 'stand\_call.%'` matches on production and returns **zero** rows in dev and in the
  suite — the failure looks like the feature simply not working, and somebody "fixes" a
  filter that was never broken where it runs. Spell the clause out, and not with a
  backslash: `ESCAPE '\\'` is one character to MySQL and two to SQLite, `ESCAPE '\'` is an
  unterminated literal to MySQL. `!` is safe in both. See `AuditService::like()`.
- **And `CREATE INDEX IF NOT EXISTS` is SQLite syntax MySQL answers with a 1064** — a
  fault whose cost is nothing like one missing index. `MigrateCommand` aborts the run on a
  throw and does **not** record the file, so the migration re-runs on the next deploy, and
  by then the guard above the statement ("table already present", "column already added")
  is true: either the file is skipped for ever with its index never created, or — where
  nothing above it can become true — it throws again on every deploy and **every migration
  dated after it never applies**. Three shipped together, and each had already committed
  its `CREATE TABLE` before throwing: `gates_name_says` lost the UNIQUE key on `name_key`
  that is the whole point of the migration, `gates_donation_subscriptions` lost all five of
  its indexes including the UNIQUE on `manage_token` (the donor's stop button) and the
  webhook lookup on the hot path of every recurring charge, and
  `gates_vote_snapshots.idx_snap_cycle_kind` is read by a public result page on every view.
  `SchemaIndex::ensure()`/`drop()` exist for this; never write the raw form outside a
  branch only SQLite reaches.
  **The lesson is the guard, not the syntax.** `SchemaIndexTest` was already watching for
  exactly this and passed all three, because it asked *does this FILE mention the driver*
  (`str_contains($body, '$sqlite')`) rather than *is this STATEMENT in a driver branch* —
  and nearly every migration declares `$sqlite` to pick its column types, so the test
  excused the files most able to offend. It reads the tokens now, per statement, and knows
  the polarity: `if (!$sqlite) { CREATE INDEX IF NOT EXISTS … }` mentions the driver and is
  the offence in its purest form.
- Anything with a `NOT NULL` column and no default will pass in a test that omits it only
  if you got lucky; check the schema, not the fixture.
- **And one trap is the BUILDER rather than either driver, and it is silent on both.**
  `where($col, $value)` with two arguments means `where($col, '=', $value)`, so an array
  value is bound as a scalar and the driver reads its **first element** — no exception, no
  warning, a query that runs and under-selects. Verified: three rows, two of them named in
  the array, and the update touches one. It is the shape that costs most inside a
  destructive operation: the nominee merge scopes `gates_otp_tokens` to an allowlist of
  purposes, and three of the four reassign sites spelled the clause without a `whereIn`, so
  rows for every purpose after the first would have stayed pointed at a merged-away nominee
  while the journal — the record used to review and undo a merge — recorded only what
  moved, and `restore()` then reported a clean unmerge. `MergeJournal::applyScope()` is the
  one clause; never write a second.

Both schemas live in `database/`: `admin-schema.sql` / `community-schema.sql` and their
`sqlite-*` counterparts. **Migrations run in filename order, not date order.**

## Twig: the trap that shipped twice

A `{% set %}` inside a `{% block %}` is invisible to every other block, and renders as
`null` **silently** — no error, no warning, just an empty attribute or a dead nav.

This took out the whole account-page navigation once and a vote page's share link a second
time. Hoist anything used by more than one block to template scope.
`tests/Unit/TwigBlockScopeTest.php` scans every template for it now.

## The admin CSP has no `'unsafe-inline'`

So no `onclick=`, no inline `<script>` without a nonce. The convention is
`data-ag-do="..."` with a delegated listener in `public/assets/js/admin.js`; `data-confirm`
on a form routes it through `agConfirm` — since the console rebuild a confirm-with-reason
dialog: a POSTing form cannot be confirmed without a reason, which travels as `_reason` and
`AuditService::record()` attaches to the audit row (one place, not 124 call sites).

## The admin console swaps pages; a page script must say whether it may run twice

`public/assets/js/console-nav.js` (21 Oct 2026) fetches the next console page and swaps in
`#cnMain`'s contents, the rail's tree, the top bar and the tab bar — no reload, links fetched
ahead on hover. `#cnMain` itself is never replaced, so listeners on it survive; anything that
SCANS the page runs again on `cn:load` (admin.js, console-ux.js, richtext), and scripts can
clean up on `cn:unload`.

**A page's own `<script>` is the hazard.** Re-executed on every visit, a listener it put on
the document or window outlives its page — the review list's A key approves the open
nomination, and a stale one pressed on the next page would approve one from the last. So:
`data-nav="rerun"` lets it be swapped, and `ConsoleNavTest` only allows that while it binds
nothing outside its own elements directly — no document/window/`#cnMain` listener, no
uncleared `setInterval`, no top-level `const`/`let`. **Bind those through `cnPage`** (defined
inline in the layout head, so it exists before any page script): `cnPage.on(target, type, fn)`,
`cnPage.every(fn, ms)`, `cnPage.leave(fn)` — all undone at `cn:unload`. Since 21 Oct 2026
every console page takes part, and the test fails on an unmarked page script, because one
unmarked script means the whole console reloads every time that page is opened or left. Shell scripts say `data-nav="shell"` — one left
unmarked turns the swap off on EVERY page, silently. Navigation listens on `window`, so a
page script's document listener always gets a click first, whenever it was added.

A swapped page's nonce is not this document's: console-nav re-signs the fetched HTML BEFORE
parsing, because Chromium checks a `<style>` against the policy even in an inert parsed
document. A prefetch carries `X-Console-Prefetch: 1`, and `ConsoleShell::prefetch()` keeps it
out of Recent and Presence — a link hovered over is not a page viewed.

## The public site swaps pages too; a page script must say whether it may run again

`public/assets/js/site-nav.js` (2 Nov 2026) does for the public shell what console-nav does
for the console: a link or a GET form fetches the next page and swaps the inside of `<main>`,
the header, the app bar and the bottom bars, with prefetch on hover or touch. Every POST is a
full navigation, always (a vote, a payment). A page swaps only when each script of its own
says `data-nav="rerun"` (safe on every visit), `once` (a third party's loader, Turnstile) or
is the layout's (`shell`); `reload` or anything unmarked is a full load. A `rerun` script
binds no document, window or `<main>` listener and starts no interval except through
`agPage.on/every/leave` (layout/shell.twig head), which are undone on `ag:unload`.
`<main>` itself survives a swap, so a scroll listener on it piles up. Overlays that stay
carry `data-nav-keep`; a kept element's per-page attributes are listed in `data-nav-sync`.
Shell scripts re-scan on `ag:load`. `SiteNavTest` holds it, and fails on an unmarked script.

**A tab bar says so: `data-tabs="name"` on the element holding its links** (3 Nov 2026).
Both site-nav and console-nav then fetch that bar's links once the page is idle and keep them
a minute, so a tab swaps from memory (950ms → ~30ms on a 150ms link; the organisation
console was a 2.3s full reload per tab). `data-tabs-top` is for a section rail: the new
section opens at its top rather than holding the rail in place. `/org` is swapped but never
fetched ahead from outside it — a GET there opens the organisation's session. A page fetched
ahead neither shows nor spends a flash or a form replay (`$ahead` in `config/container.php`).
`TabSwitchTest` fails on a `?tab=` link marked current in a template with no `data-tabs`.

## A header can switch a feature off in a way nothing on the page can see

`Permissions-Policy: camera=()` denied the camera on **every page of the site**, so the
door's ticket scanner had never worked in production on any device since it shipped.
`getUserMedia` was rejected by the browser before a line of the page's own code ran, and
the page's catch wrote "Camera unavailable — type the code" — indistinguishable from a
refused prompt or a broken lens. Nothing anywhere pointed at a header.

Two things make this worth a section of its own. **A test asserted `camera=()` by name**, in
a list of things that ought to be denied, so the bug was not merely unnoticed — it was
enforced. And the header is set in **two** places: `SecurityHeadersMiddleware::SHARED` and
`public/.htaccess`, where Apache's `Header always set` REPLACES rather than conflicts, so a
divergence never shows up as an error. `SecurityHeadersTest` compares them.

**Then it happened twice more, off the same denied list, and one of those was pinned by name
too.** `autoplay=()` meant the door had never once greeted a guest aloud on any device — the
clips were rendered, the check returned the right key, `EventLifecycleTest` walked a guest
through and passed, and the browser refused `play()` before any of that reached a speaker.
`microphone=()` did the same to the two places a nominee may answer a question out loud
(`my-work.twig`, `my-work/interview.twig`), whose catch says "Your phone may be asking for
permission — allow it", sending that person to a prompt that was never going to appear.

Every one of these fails as a **rejected promise the page swallows on purpose**, and it is
right to swallow it: a door with no sound is a working door, and nothing about a greeting
may hold a queue. That is exactly why they last for months. No error, no console line, no
log, nothing to grep — the feature is simply not there, and the page's own fallback copy
describes some other cause.

So the question to ask of this header is never "is each denial correct?" but **"is any
capability this site's own code actually calls being denied?"** — and it is now asked on
every run, over the shipped templates and JS, by
`SecurityHeadersTest::test_no_capability_the_site_actually_uses_is_denied_by_the_header`.
A denial is only ever right for a capability nothing here reaches for. Note what that sweep
has to do that a naive one does not: `getUserMedia` is two features wearing one name, and
only the **constraint** says which — the door asks for `audio: false`, and a sweep reading
the call rather than the constraint has the door vouching for a header that mutes somebody
else. (`\s*` before a `(?!false)` backtracks to zero width and the lookahead then reads the
space, so the value is captured and compared, never excluded by a lookahead.)

`media-src` is the same shape of trap and had already caught the other half of the same
feature: it was `'self'` plus two video hosts with no `data:` and no `blob:`, so the
nominee's read-aloud — which plays its audio through `URL.createObjectURL` — was blocked a
second time, independently, by a policy line. `blob:` is allowed now; `data:` still is not.

**And a header is only ever half of an autoplay fault.** Both mobile browsers gate audible
playback on an element having been played inside a user gesture, and the door's greeting
fires from the scanner's decode loop, which is a timer. The player used to be built lazily
*inside* that callback, so the only element that ever existed had never seen a gesture and
never could. It is now built up front, unlocked muted on the steward's first touch of
anything, and a refusal that survives both reveals a one-tap control on the dock rather than
being dropped — because at a gate the person who can fix it is standing right there.
`DoorGreetingPlaysTest` holds all of it.

## A `<form>` inside a `<form>` is silently deleted

The HTML parser **ignores** a `<form>` start tag while a form is already open — not nested,
not errored: dropped. Its children survive and are adopted by the outer form, so the button
renders, is styled, is enabled, and posts to the **outer** action. No console warning, no
validator, and the server sees a valid request to a route that exists.

Three shipped: Settings' "Check the sync" saved the page instead of probing Google, a
category's "Delete" ran the update, and the questionnaire's "copy the outcomes in" posted an
empty list to the route that stores outcome lists. Use `formaction` on the submit button.
`tests/Unit/NestedFormTest.php` scans every template now.

The JS half matters too: `form.submit()` drops the pressed button's `formaction`, so a
confirmed delete sharing a form with a save would run the save. Both `data-confirm` handlers
use `requestSubmit(submitter)`.

## The admin console's shape, and the two directions a nav can be wrong

**Access is per PAGE, and the nav reads the guard rather than typing a gate** (admin
handoff rule 7; rebuilt 4 Oct 2026, superseding the old "seven sections is a floor" rule).
The rail is Home and Calendar plus eight groups named for the job — Awards, Engage, Audience,
Content, Shop, Money, Insights, System (regrouped 30 Nov 2026; `AdminNavTest` pins the tree) —
and a group carries NO gate. **A child's gate is never wider than its parent's**:
`forRole()` lifts a child into the rail when its role cannot open the parent, which is how
the rail filled with unrelated promoted pages; `test_no_role_can_open_a_child_whose_parent_it_cannot_open`
holds it (one excusal, Event registrations under Events). Each page's gate is `Permissions::sectionForPath()` of its own href, and
every surface (rail, `⌘K` palette, Home's shortcuts and "needs a person", the alert pill,
pins) asks `Permissions::canOpen()`, the guard's own function. So moving a page between
groups changes nobody's access, by construction. **An access change must still never ride
along inside a navigation change:** `AdminNavTest` diffs every page's gate against the
GUARD's mapping recorded before the rebuild (the old test pinned the RAIL's mapping, which
disagreed with the guard on fifteen pages — Handbook, Support tickets, Audit log, Integrity,
Payouts and others were offered to roles the guard then bounced) and only the owner-approved
`health` pages (Integrations, Email health, Alerts) may differ; it also runs
`SectionGuardMiddleware` over every href for every role. Every group renders in full
and starts open (owner, 20 Oct 2026); the current page's group is never folded.

**And a nav can be wrong in two directions.** `AdminNavTest`'s fourteen tests all read
NAV → ROUTES — every entry is a real route, no page twice, every item has a sprite icon.
Not one read ROUTES → NAV, which is the exact direction `AdminNav`'s own docblock says the
class was built to fix ("a new page could be built, routed and permissioned and still not
appear in the nav"). Moving the links into a class made the tree greppable; nothing checked
it was complete. So the fault it was built to prevent was still live, and had recurred:
`/admin/settings/providers` — "the page that asks every provider a real question" — was
routed, declared `admin_page: 'settings'` so the rail highlighted Settings while an
operator stood on it, and was linked from nowhere. Not the rail, not Settings, and so not
the palette either, which is generated from the rail.

`AdminIaTest` asks the other question: **is every admin page findable without knowing its
URL?** In the rail, or linked from a template. Its exclusions are KINDS with reasons —
authentication, `/new` create forms, downloads, fragments — never a list of pages nobody
linked. It also holds that the rail label and the page's own `topbar_title` AGREE (the rail
said "Revenue" over a page headed "Finance"), one casing convention (sentence case), and a
ceiling of twelve items per heading before a grouping becomes a list.

**A sub-page is linked from the page it belongs under, not added to the rail.**
`/admin/shop/codes` from shop orders, `/admin/nominees/duplicate-scan` from nominees. That
is what keeps the rail scannable, and it needs no new page key or sprite icon.

**Judging is spread across three gates and that is not a tidy-up.** `judges` and `rubric`
under `configuration`, `judging-audit` and `result-release` under `data`, `interviews` and
`questionnaires` under `moderation`. It reads as a fragmented workflow and it is
gate-driven: consolidating it moves pages between gates, which grants or removes access for
whole roles. Raise it as a product decision; never do it inside a navigation change.

### Admin documentation lives in the console, not in `docs/`

There is no SSH on production, so an administrator cannot open a Markdown file — `docs/` is
for whoever changes the code. The handbook is `/admin/handbook`, reached from the
account menu, and it is MEANT for every role — somebody whose permissions do not reach Money
still needs to know Money exists and why their rail is shorter than a colleague's. **It is
not yet:** `/admin/handbook` has no path mapping, so the guard fails it closed to superadmin,
and the old rail offering it to everyone was the bug. Mapping it to `overview` is an access
change awaiting the owner (`docs/handoff/PHASE-ADMIN.md`, open questions).

**Its structural facts are LOOPED FROM THE CODE, and that rule is the whole design.** Areas
from `AdminNav::groups()`, roles from `Permissions::MATRIX`, weights and quorum from
`RuleEngine`, verification words from `RegistryCheck::STATES`, the grace window from
`ANNOUNCE_GRACE_DAYS`. This repo has paid four times for prose outliving the rule it
describes, and a handbook is that hazard with people actively told to trust it — the
settings screen was found explaining the default scoring basis with a *different* basis's
arithmetic, 157 points out, on the screen where an operator picks it.
`HandbookTest::test_the_numbers_are_read_from_the_rules_and_not_typed_in` renders the page
twice against different rulesets and requires the figures to move. **Anything typed there
that could have been computed is a bug waiting to happen**, and a second admin-facing
document anywhere else is a second thing to keep true: add to the handbook.

## A legal page that states a fact is a fact that will go stale

`/cookies` said in bold **"We set one cookie"** — there were three; `ag_region` and
`ag_currency` are written by `document.cookie` from the shop's selects and last a year — and
in bold **"We run no analytics"**, while `VisitTracker` recorded every arrival's source,
campaign, landing page, device and country by default. Both sentences were true the day they
were typed. That is §19's shape on a document people are asked to rely on.

Three things made it last, and each is a rule:

- **The evidence it cited was the wrong evidence.** Its docblock said "checkable against the
  code: see `session_set_cookie_params()`", so checking the named place *confirmed the false
  answer* — the second writer is a `data-cookie` attribute and one delegated listener.
- **A test asserted the false claim by name**, requiring the string `no analytics` to be
  PRESENT — `SecurityHeadersTest` pinning `camera=()` again. And its sibling forbade the bare
  string `google analytics`, which forbids the page from *denying* it: **a sweep that cannot
  tell a denial from an admission pushes a page towards saying nothing.**
- **The opt-out was `DNT`/`Sec-GPC` and nothing else.** Chrome and Safari both removed Do Not
  Track, so most visitors had no way to say no while the page promised they would be asked.

So the facts are generated: `Support\CookieRegistry` (derived — the session cookie's name and
life come from `session_name()` and `session_get_cookie_params()`), rendered by
`LegalDocument::cookiesHtml()` in the same place as the AI disclosure so `/cookies.txt`
carries it. `CookieRegistryTest` sweeps the shipped templates and JS and fails by name on a
cookie or storage key nobody declared — storage keys as PREFIXES, since several are per-item.

`Services\CookiePrefs` is the one resolver for "may we count this person", and the rule is one
sentence: **if anything said no, the answer is no** — a header beats a stored yes, which is
stricter than the GPC specification requires and is deliberate. `VisitTracker` lost its own
`optedOut()`. The posture is a setting (`visits_consent_mode`), because whether first-party
audience measurement needs consent is a legal position rather than a fact, and the generated
section states which one is running. **`consent` mode with nowhere to consent counts nobody
for ever**, so the mode and the notice shipped together.

Both controls are plain forms that post — a privacy control needing JavaScript is missing for
exactly the people likeliest to block it — the notice's two answers carry an identical class
string (asserted, because "accept is a button, decline is grey text" is the pattern the rules
exist to stop), and dismissing without answering is not offered. The prose is the promise; the
generated section is the fact. `2027_01_23_cookie_policy_repair.php` corrects production's
stored copy **only where `updated_by IS NULL`** — an operator's edits are theirs.
`docs/CODEBASE-INDEX.md` §24.

## A bare hex is not a colour: one palette, typed in one file

**`Support\Accent` is the handoff's palette, exactly, and the only file a colour literal may
be typed in.** The redesign handoff (REFERENCE §6.1, `snippets/css/tokens.css`) names 32
colour tokens — `ink`, `ink-2`, `soft`, `mute`, `ground`, `surface`, `bar`, `line`/`-2`/`-3`,
`tint`, the `green`, `gold`, `live` and `info` families, `error`, `stock-low`/`-gone`,
`scrim`, `chevron`, `grabber` — and the owner decided (2 Oct 2026, GAPS §8 Q1–Q3) to ship
them **±0, under the handoff's names**, with `Accent` destroyed and rebuilt as that table
rather than `tokens.css` becoming a second source. `Accent::css()` emits them, plus the
handoff's shadows (`--ag-sh-*`, which are rgba of the house ink and so are colour), into one
nonced `<style>` that EVERY layout writes before its stylesheets — shell and the
admin/judge sign-in screens. `public/assets/css/tokens.css` holds sizes, radii, motion and
layers and **no colour at all**. Mail and GD cannot read `var()`; they ask `Accent::hex('soft')`
by name, and an unknown name throws rather than painting a button blank.
**The admin console has a second set in the same file** (owner, 4 Oct 2026): the admin
handoff's monochrome palette (README §10) as `Accent::console()`, emitted as `--cn-*` by
`ag_accents('console')` in the admin layout only — the two surfaces share no name. Its words
are measured by `ConsolePaletteTest`, and every one clears 4.5:1 on every ground it is drawn
on. The handoff drew `soft`, `faint`, `faint-2` and `slate` below that; they were REPORTED
and left alone until the owner ruled (31 Oct, confirmed 5 Nov 2026) that the console must
pass accessibility. They were re-valued to pass, `Accent::consoleReported()` is empty, and
`AdminContrastTest` keeps the old greys from returning. A new console colour is measured
like the rest: if it fails, darken it until it passes; do not add it to the reported list.

Why PHP and not a stylesheet: the values the page receives and the values the tests measure
must be the same values. A colour with two sources is decided by load order, which is how
four golds came to be in circulation under a house style naming one — and how, until this
rebuild, `--ag-line` was `#d6d4cc` from Accent and `#e8e5dd` from `tokens.css` at once.

**No compatibility aliases.** The old roles (`--ag-honour-*`, `--ag-action-*`, `--ag-caution-*`,
the inverted `fault`), `--ag-ink-soft`, `--ag-surface-2`, `--ag-card`, `--ag-line-strong` and
the twenty-two-name compatibility block were deleted, and every reader was rewritten to the
new name in the same change: honour → `gold`, action → `green`, caution and fault → `error`
(there is no inverted error block in the handoff; a refusal is `--ag-error` WORDS, and where it
needs a field it takes `live-wash`, as the handoff's own audit tile does). An alias is a patch:
it lets a dead name go on working, so nothing ever forces its reader to change. The full
old → new table is in the Phase 1 inventory and in `Accent`'s docblocks.

**What "ship exactly" costs is accepted, and written down as data.** The gold on the ground
is 1.61:1, the outlined chip and input border (`line-2` on white) 1.48:1, `mute` 2.75:1,
the hairlines and edges lower still. The previous house rule failed every one of them as a
line; the owner accepted them (Q2), so `Accent::ACCEPTED` lists each with the floor it is
under and `SlotFloorTest` holds that the list stays true — none may become a word, and none
may quietly be lifted. **What is not relaxed is every token drawn as a word**:
`Accent::words()` names each word token and every ground it is drawn on, measured at 4.5:1
every run (`soft` is 4.80 on the ground and 4.38 on `tint`, so `tint` is not in its row). If
one fails, the instruction is to REPORT it, not to edit the hex.

**A family is four slots of token names** (`fill`, `edge`, `ink`, `wash`), meanings resolve to
families (`Accent::for('withheld')` throws on a typo), and a tile or a programme spine is
painted with `var(--ag-…)` inline — never a hex. A programme's identity colour survives as a
feature, in the only two families no meaning has claimed on a results page: `info`, then
`ink`; a third programme wraps, and its printed name is what tells it apart.

**The guards had to learn the new names, and two of them had to learn to read CSS.** The old
ceilings recognised a field by its slot name (`--ag-honour-wash`), so a page painted entirely
in `--ag-green`/`--ag-gold` passed unchecked (GAPS C2) — and the handoff's names do not encode
field-versus-word: `--ag-green` is the primary button, the focus ring and a link. So a field
is now decided by PROPERTY (`Tests\Support\ColourFields`: a wash anywhere, a hue only in a
`background`/`fill`), shared by `AccentTest`'s two-family ceiling, `ColourBudgetTest`'s tiers
and money rule and `ColourIsNeverAloneTest`. Seeing the names surfaced 32 pages that spend
green with no declared tier and 18 coloured elements with no word; both are count-per-file
backlogs that may only shrink, owned by each page's rebuild. And `ColourLiteralTest` replaced
the template-only hex sweep: it counts hex, `rgb()`, `rgba()`, `hsl()` in templates AND
authored CSS (C8), holds `tokens.css`, `shell.css` and `components.css` at zero by name, and
ratchets the rest. A translucent palette colour is `color-mix(in srgb, var(--ag-ink) 8%,
transparent)`, never a typed rgba. `DeadTokenTest` counts Accent's emitted names as
declarations, or moving colour into PHP would have exempted every colour token from it.

**Shadows exist now.** This file used to say there were none and depth was "the lip". The
handoff's shadows were adopted (Q3); `components/lip.css` was destroyed with the old pages,
so the lip survives nowhere.

`Support\Contrast` is the one relative-luminance implementation; there were four, and the
fifth is where the wrong threshold lands. Each caller keeps its own threshold (`Swatch`'s
0.45, `EventTicketDesign`'s 0.36): a printed ticket's contrast decision must not move
underneath a consolidation.

**A colour sweep must know the GROUND, and four things stop it knowing.** Mine reported 36
findings on its first run and essentially all were correct code. BEM naming does not encode
containment (`.vn-ballot__k` is inside `.vn-ballot__top`, which is dark). A selector can be
declared twice with different grounds (`.jg-chip`). A CSS comment above a rule becomes part
of its selector and the guard then skips the rule — so a sweep goes quiet in exactly the
files somebody documented. And the hex alone decides nothing: `#e0245e` is 4.58 on white,
4.42 on `#fbfbfa`, 4.08 on paper. Ask only what CSS states: the block's own background, or a
descendant selector naming an ancestor that declares one.

**Three of WCAG 2.2's four newest criteria were unmet.** 2.4.11 (sticky nav and fixed tab bar
covering whatever the keyboard focused — `scroll-padding` on the scroll container, read from
the chrome's own tokens); 2.5.7 (the globe rotated by drag alone) together with 2.4.7 (a
far-side marker is `opacity:0` and still in the tab order, so focus landed on something
invisible — both fixed by focusing a marker turning the globe to it); 2.5.8 (44px under
`pointer: coarse` was the only floor, and the AA 24×24 is not conditional on the pointer).
`docs/CODEBASE-INDEX.md` §25.

## Type is the handoff's: a closed ladder, fixed display sizes, mono for codes, no capitals

The owner answered GAPS Q4 and Q5 on 3 Oct 2026: **apply REFERENCE §6.2 and §18.3–4 as
written** on the public site. Three rules, each held by a guard, and each the reverse of
something this file used to say — which is the reason to read the section before the first
`font:` you write, because the old prose is still in people's heads and in a great deal of
git history.

**Small text sits on a closed ladder: `11.5 · 12 · 12.5 · 13 · 13.5 · 14 · 14.5 · 15 ·
15.5 · 16 · 16.5 · 17`.** Micro 11.5–12.5, meta 13–13.5, secondary 14.5, buttons
14.5–15.5, body and inputs 16. **There is no 10 and no 11.** Those are px at the 16px root,
but **screen type is WRITTEN in rem** (owner, 3 Oct 2026): `var(--ag-fs-14-5)`, a
`tokens.css` step named by its px. Display & reading (100/125/150%) scales the root, and a
px size ignores the root — the first chrome build was all px, the setting's class landed on
`<html>` and not one letter grew. `TypeScaleTest` refuses a px size on a screen and an
`em`/`%` size anywhere but the root, and asserts the text-size classes move it. Mail is px
(no setting reaches an inbox) and still on the ladder; box sizes and targets stay px. `TypeScaleTest` used to carry
them as a `MIGRATING` allowance for the unconverted pages; those pages were destroyed, the
allowance went with them, and its test now fails if the constant comes back. An allowance
that outlives its reason is how a ladder grows a rung nobody chose. The ladder is closed
because an unguarded scale is a comment: the tree this repo inherited carried **1,579**
declarations off its own documented scale, 41% of every size on the site, set one screen at
a time with nothing asking.

**Display type is a FIXED size per breakpoint, never scaled by the viewport.** §6.2 gives a
phone and a desktop size for every display role (H1 32 → 44, celebration 34 → 48, app-bar
title 26) and §4.5 forbids `vw` type outright. This file used to say the opposite — "above
17px is the display range, set with `clamp()` against the viewport" — so fluid type here
was not a lapse, it was the convention. A `vw` size is a size nobody chose: it renders
every value between the two the designer drew, and it does not grow with the reader's text
setting (WCAG 1.4.4). `TypeScaleTest` refuses viewport units, container units and
`clamp()` in `font-size` and the `font` shorthand, including through a custom property — a
breakpoint is a QUERY, not a unit.

**Monospace is only for references and codes** — order refs, ticket codes, receipt codes,
times inside a ticket stub — **never labels, stats or kickers. No capitals**: no
`text-transform:uppercase`, no `capitalize`, no small-caps, and no typed all-caps
micro-labels; headings are sentence case. The one exception is the ticket stub's CONFIRMED
stamp, which is a graphic. The handoff contradicted itself on both (HANDOFF §2 "mono …
numbers", SKILL §24.3 "mono 17px value", fifteen uppercase declarations in its own DCs);
its README §0 puts §18 above all of those, and the owner confirmed it. This file's house
style used to read "mono micro-labels", and 214 declarations were written to it. Mono says
"copy me exactly": on a reference that is true and it is what tells `0` from `O`; on a
kicker it is a costume, and it spends the page's only signal for "this is a code".
`MonoAndCaseTest` holds it with a NAMING convention derived from §18.3's list — a rule may
set a monospace face only if its selector carries a class segment `ref`, `code` or `stub`
(or is `code`/`kbd`/`samp`/`pre`), and capitals only under a `stamp` segment. The name is
the claim, and a claim is reviewable: `.order-ref` in mono is plainly right, `.stat-ref` is
a lie somebody had to type. Mono is recognised by VALUE and resolved through aliases — the
door defines its own `--dr-mono`, and a sweep knowing only `--ag-font-mono` passes every
kicker on that page.

**Scope is the public surface, and the consoles are out by name.** The judge console is
held by the owner; the ADMIN console was rebuilt from its own handoff (4 Oct 2026) and has
its OWN ladder (README §10, plus 10.5 and 16), held by `ConsoleTypeTest` over
`Tests\Support\ConsoleSurface` (`public/assets/css/console/` and the rebuilt templates),
which also holds the two shared rules — no capitals, mono only for figures, references,
times and keycaps (by a class-segment naming rule: `n`, `num`, `badge`, `v`, `kbd`, `time`,
`ref`, `code`). Both public guards read `Tests\Support\PublicSurface`: every template but
`admin/` and `judge/`, every stylesheet but the console's directory, the five only the judge
console links (`judge.css`, `main.css`, `aurora.css`, `components/auth.css`, `a11y.css`)
and `vendor/`. **The door scanner is held
too** (owner, 3 Oct 2026: a staff tool outside the redesign) — `pages/events/door.twig` and
`components/door.css`, with a guard that only the door links its sheet. Everything else is in by default, so a
new sheet is covered the day it lands — and `TypeScaleTest` fails if a public page ever
links a held sheet, because an exclusion is honest only while nothing public reads what it
excludes. Mail is in for the scale and out for mono and case, which are rules for screens.
Neither guard reads JavaScript, and both say so.

Things a sweep over type has to know, each of which had one lying here:

- **Most of the type is in the `font:` SHORTHAND**, not in `font-size:` — the 214
  micro-labels were `font:600 11px/1 var(--ag-font-mono)`, invisible to a `font-size:`
  grep. Inside the shorthand the size is the FIRST length — or the first `var()` that
  resolves to one, now that sizes are tokens; the only other length in `font` is the
  line-height, after a `/`.
- **`font-size:1px` in an email is not type.** It is the collapse that keeps the hidden
  preheader from occupying a line in clients that ignore `display:none`; raising it puts a
  stray line of grey text at the top of production mail. Exempt by what it DOES — at most
  1px in a rule that also says `mso-hide:all` — never by naming the files that do it.
- **An exemption recognised by a side-effect excuses whatever else has the side-effect.**
  The old scale forgave a logotype by its `.26em` tracking; with the wordmark gone from the
  public surface, the only thing that clause still excused was the door's 10px mono
  kickers, which share the tracking and are labels. It was deleted, not narrowed.
- **A guard that spells a SIZE inside a regex about something else goes quiet the moment
  type moves.** `EventTierSelectionTest` found the ticket row's perk colour with
  `/\.ed-tier__perk\{ font-size:11\.5px; color:(#[0-9a-f]{6})/`; moving the row half a
  pixel stopped the match, and a contrast floor that cannot find its colour is not being
  checked. Anything under 18.66px owes 4.5:1 whatever its size. Find it by SELECTOR — the
  right rule pinned to the wrong token, as with `camera=()`.

Both guards run their detectors over planted text on every run (a shorthand, a media query,
an inline `style=`, a two-step alias, typed capitals) because a sweep is evidence only once
it has been seen to name a break.

## A declared token with no reader, and the three ways the sweep lies

§17 at the stylesheet layer. Fifty-six custom properties were declared and read nowhere —
seven greys of a `--kale-*` ramp, twelve `--s-*` spacing steps, two shadow sets declared
`none`, three border presets — all from palettes the house style replaced. The cost is not
the bytes: the next person reads `--shadow-lg: none`, takes it for the site's shadow
convention, writes `box-shadow: var(--shadow-lg)` and gets nothing, from a token that has
not been part of this design system for years. `DeadTokenTest` holds it.

Every one of these was observed reporting live code dead, not imagined:

- **BEM's modifier separator IS the custom-property sigil.** `.ag-share__btn--x:hover{`
  matches `--name:` exactly as a declaration does, so a text-level sweep reported thirty-odd
  live selectors — `--x`, `--wa`, `--fb`, `--yes`, `--no`, `--light` — as dead tokens, each
  one a selector somebody would then have deleted. **And brace depth alone does not fix it**:
  an at-rule opens a block, so inside `@media (…){ .hm-cal__c--mark::after{ … } }` the
  selector sits at depth 1 and reads as a declaration again. A declaration is the first
  thing in its `;`-separated segment of an INNERMOST block; a selector never is.
  **The obvious repair then fails the other way and is silent about it**: one `nested` flag
  for the file makes every declaration under a media query invisible, so the sweep reports
  a clean pass over the half it read. One frame per open block. The parser's own unit test
  caught that, and the corrected parser immediately found a fifty-sixth token the broken
  one had hidden — `--motion-glacial`, inside the reduced-motion block.
- **A reader can be a file you are not allowed to edit.** `--plyr-color-main` is Plyr's own
  theming API: declared in ours, consumed in `css/vendor/`. A sweep that skips vendored
  files to avoid EDITING them reports our declaration dead and takes the player's colour
  with it. Read declarations from authored source only; count READERS everywhere, the
  built bundle and vendored code included.
- **A script can name a property without ever writing `var()`.** stripe-gradient holds
  `['--gradient-color-1', … , '--gradient-color-4']` and reads the four off the canvas in a
  loop, so a sweep knowing only `var()` and `getPropertyValue('--x')` sees the first and
  calls the other three dead — three quarters of the homepage aurora's palette. Any quoted
  `--name` anywhere is a reader.

**And deleting a declaration can take a brace with it.** `--tkp-mute:#9fb3ad }` was the last
property of its rule and carried the rule's `}`; dropping the line left the stylesheet
unterminated, and everything after it inherited the wrong block with nothing to see but a
screen that renders. Compare the brace balance against `HEAD` for every file a bulk edit
touches — it is two lines and it caught this one.

## One door, and what falls off a form when you move it

`/account/register` is the one registration door. It was a chooser with a single branch
and a row that sent a non-profit somewhere else entirely — `/giving/apply`, its own route,
its own controller, its own 403-line template — while the chooser's own note calls a
mechanism with no findable way in this codebase's oldest fault. **Two doors to one thing is
that fault wearing the other face**: the two screens disagreed about what registering here
even is. The application is `?as=organisation` now and the old path is a permanent
redirect, 301 on the GET and **308 on the POST** — 301 and 302 are downgraded to GET by
every browser, which would empty a ten-field application and land somebody on a blank form
with no idea why.

**Moving a form is how a control gets left behind**, and each of these was one. The apply
page throttled per IP address (a script does not reuse an email); the member registration
beside it has no throttle at all, so folding them together without carrying it would have
opened partner creation to exactly the abuse the old page was rate-limiting, while reading
as a tidy-up. The already-signed-in refusal was the same, and it was better than it looked:
the old page enforced it on POST only, so the form still DREW for somebody who already had
an organisation and the refusal arrived after they had filled it in.

**And the branch has to travel in the BODY.** A submit does not carry a query string, so a
handler forking on `?as=` sends every organisation down the member path — where
`registerPartner` is never called, and the application quietly becomes a member account.

**One registered body, one record.** `registerPartner` refused a duplicate EMAIL from the
day it shipped, which is the weaker of the two checks: an applicant who tries again from a
second address sails past it, and what lands is two organisations for one CAC number, both
queuing their own registry check, both part-approvable, and each able to acquire its own
settlement account — at which point "which of these should the money reach" has no answer
on any screen. Compared on the **normalised** number, after `checkCacInput()`: `IT/1234567`,
`it 1234567` and `IT-1234567` are one registration, and a comparison on what was typed
refuses only somebody who typed it identically twice. The refusal never names the
organisation holding the number — a form that answers "which body is registered under this"
is a register lookup anybody can run against our database.

### Two branches of one form, and three ways a rule goes unsaid

**A shared session bag leaks across branches.** Both halves of `/account/register` kept
their rejected values under one key, `reg_old`, and `name` means different things on either
side — a person on one, an organisation on the other. So a failed application for "Bright
Futures Initiative" prefilled the Full name field of the individual form for anybody who
backed out and started again as themselves. Measured, not theorised. Nothing threw and
nothing looked wrong: a prefilled field IS the feature, and the value was one the same
person had typed a minute earlier. That is why it needs KEYING rather than patching — the
next field the two branches happen to name alike does it again, silently.

**A browser `pattern` and a server rule are two rules claiming the same thing**, which is
this codebase's most expensive shape. Stricter in the browser is worse than looser: a
pattern of `\s*\S+\s+\S+\s*` looks like "first and last name" and refuses
*Ngozi Chimamanda Adichie* in a tooltip the person cannot argue with, while the server would
have taken it. Looser is a round trip that reads as the site being broken. So the test
SAMPLES agreement across the shapes a name actually arrives in — three parts, a tab, a
trailing space, one letter — rather than pinning either regex, and only a disagreement
fails.

**A rule stated only in a `placeholder` is stated to nobody.** The eight-character password
minimum lived there and nowhere else: a placeholder vanishes the moment somebody types, so
the only person who ever saw it had not started, and the only one who needed it had. The
server had always enforced it. Put the rule in `minlength`, and the reason in a hint that
stays on screen.

And the same section's third gap: **member registration creates an account and SENDS AN
EMAIL on every call, and had no limit of any kind** while the organisation branch beside it
had one from the day it shipped. What that costs is not a table of junk rows — it is
outbound mail to addresses somebody else chose, against the sending reputation the whole
platform reaches people through. Ten an hour per address rather than the organisation
branch's five, deliberately: a shared connection is normal here, and a family or a classroom
signing up together happens, while five organisations applying from one address in an hour
does not. A limit that locks out real people fails in the direction nobody reports.

### Two sign-ins, each strong where the other was weak

(Historical since 29 Oct 2026: `/org/login` is retired and forwards to the one sign-in — see
"One login" below. The organisation's password survives as what a payout asks for, so the
throttle-and-lock reasoning here still governs it.)

`/account/login` and `/org/login` were separate trust domains on separate routes, and that
separation was deliberate — `account/login.twig` refused to offer organisation sign-in for
exactly that reason. What was not deliberate is the two arriving at different answers to
the same questions, with nothing anywhere comparing them.

**The organisation side throttles per IP AND locks the account; the member side had the IP
half only.** That stops one attacker from one address and does nothing about the case that
is cheapest to buy — many addresses grinding ONE account, which here holds voting points, a
purchase history and a phone number. The member side now throttles per email hash too, and
per email rather than a lock on the row: a lock is a denial of service an attacker triggers
at will, which is the reasoning `OrgAuth::attempt()` already spells out for putting its IP
check first. The mechanism and the precedent were both already in the same controller —
`otpRequest()` throttles `user_otp_email` at three an hour.

**A failure is an event, not a URL.** `/org/login?e=1` is not a flash: it survives a
refresh, so the page goes on accusing somebody who has attempted nothing; it lands in
history and in the referrer of anything the page links to; and it is shareable, which turns
"your sign-in is broken" into a link. It also carries nothing, so every retry started from
an empty address field while the member side had always handed the typed address back.
A dedicated session key, not `org_flash_error` — that one is aliased into the Twig global
`flash_error` when the container is built, which happens BEFORE the controller runs, so the
message would be in scope twice beside a password box.

**The one remedy a page offers is the one sentence that has to be actionable.** There is
deliberately no self-service reset for an organisation: that sign-in can request payouts,
and a reset link in an inbox is a payout for whoever holds it. Which makes "contact Africa
GATES" the only way out of a lockout — and it named no address and carried no link, for a
reader who is by definition already locked out and cannot reach their dashboard to find one.

**And a guard that compares two states must compare the two that differ.** The enumeration
test written for that new throttle compared a THROTTLED known address against a THROTTLED
unknown one, and passed with the account named in the message — the bucket is keyed on the
email whether or not an account exists, so both were throttled and both got the same wrong
sentence. It read as covering enumeration and covered nothing. The comparison that matters
is ACROSS the throttle boundary, not along it: all four states — wrong password on a real
account, wrong password on no account, and either of those once throttled — have to be told
one sentence.

### A reset has to end everything, and tell somebody

`/account/forgot` and `/account/reset` were the two screens that needed none of the
register-page work: they state their own rules — one link, one hour, eight characters, in
the lede AND in `minlength` — and the request path is enumeration-safe, throttled per
address and per account, with the mailer failure deliberately swallowed so a bounce cannot
be told apart from "no such account". Both gaps were in the flow behind them, and both are
about the situation a reset EXISTS for: somebody else is reading the inbox.

**It ended one credential, not all of them.** `issuePasswordReset()` invalidated prior
RESET tokens at issue time, and `consumePasswordReset()` burned the one it spent. A
one-time SIGN-IN code was in neither clause — because the two purposes were written on
different days — and it is the more dangerous of the two: it is a complete credential that
needs no password, and it lives fifteen minutes. So a code taken from the inbox before the
reset walked straight past the new password for a quarter of an hour after it. Every
purpose for the address is spent now, not a named list: a list is an enumeration of the
token kinds that existed when it was typed.

**The only mail it sent was the one ASKING** — and that one says "didn't ask for this?
ignore it, your password has not changed". So a message went out while nothing had happened
and none went out at the moment something did. An attacker reading the inbox deletes the
request, and there is then no point at all where this platform tells anybody their account
changed hands. The notice after the fact is the one an attacker cannot pre-empt, and it has
to say what to do INSTEAD of "reset it again" — another link is delivered to the inbox they
are already reading.

**And a test can be guarded by the wrong line.** A new case here claimed to hold the
ordering inside `consumePasswordReset()` — the token is burned BEFORE the password is
written, so a throw on the write cannot leave a presented link spendable. Deleting that
burn left the test green, because the clause added beside it marks the same row used on its
way past. It holds single use, which is worth holding; the ordering is held by nothing, and
the docblock says so rather than letting a passing suite read as permission to reorder them.

**AND CHECK `git status` BEFORE BELIEVING A NEW TEST FILE IS NEW.** `tests/Unit/PasswordResetTest.php`
already existed — ten tests, a thorough docblock — and writing "a new file" over it destroyed
every one. Nothing failed: the suite was green either way, because the replacement passed.
The tell was the COUNT, which went 6579 → 6574 after adding five tests, and a status line
reading `M` where `??` was expected. Read the test total after a run that adds tests, and
make it add up.

### One login, and a role is given to an address

Since 29 Oct 2026 there is ONE sign-in, `/account/login`. A staff, judging or organisation role
is **given by staff to an email address** — the address typed when the admin, judge or
organisation user was created — and the Africa GATES account that has **verified** that address
holds it (`Services\Account\Roles::held`, read from the role's own row on every request, so a
role switched off or given to another address is gone on the next one). Nobody joins, links
or adds anything; there is no roles page. A member cannot change their account's address, so
holding it is proving it — the proof the console's magic link and the panel's code always
asked for. The console, the panel and the organisation open **on the way in** from the account
(`Roles::derive`, called by `AdminAuthMiddleware`, `JudgeAuthMiddleware` and `OrgAuth::user`),
through each role's own session start. A session proved only by a code texted to a phone is
sent an email code first. Money and configuration ask again: an emailed code before a console
write in Finance or Configuration (`AccountReconfirmMiddleware`, keyed on
`Permissions::sectionForPath`), and an organisation's payout asks for **the organisation's own
password** — not retired, because an email must never move a charity's money. `/admin/login`,
`/admin/magic`, `/judge/login` and `/org/login` are forwarding addresses only (bookmarks, old
mail, every bounce written before), and signing out of any of them signs the person out.
`/__setup/admin` also leaves the superadmin's account able to sign in with its password,
because on a fresh install mail may not work yet. The product switcher at the top of the rail
moves between them (ElevenLabs' shape). `AccountRolesTest`, seven mutations each failing it.

### A link that signs you in is a sign-in, and there were three answers to one question

`findByEmail()` has always required `status = 'active'`, so `attemptLogin()` never finds a
member who is not — a password simply stops working. The two LINK paths resolve their
account with `findById()` instead, which has no status filter because it is also how a
profile is read, and both then call `startSession()`. So **a verification link and a
password-reset link each opened a door the password had already been refused at.** Measured
side by side: suspended member, password refused, both links allowed.

**Stated precisely, this is LATENT rather than live.** `gates_users.status` is a free
VARCHAR defaulting to `active` and no admin screen writes it, so nothing here can currently
produce a member who is not active. What makes it worth closing anyway is who would make it
live: somebody adding a suspend button is looking at a members table, not at two token
consumers in a service, and the account they suspend would keep a working way in that
nothing on their screen mentions. `UserAccountService::canSignIn()` is the one answer now,
and the test asks BOTH paths in one case so they cannot drift apart again.

**A presented link is spent even when it is refused.** Both consumers burn the token before
they resolve the account — otherwise the refusal is a retry loop, with the link still live
in the inbox for the rest of its window.

**And `verify_resend` was the only mail-sending endpoint counting one of the two limits.**
Four per address and nothing counting the connection, while every sibling counts both —
which is fine right up until one connection walks a list of ten thousand addresses, at which
point nothing is counting the thing doing it. Twenty an hour per connection against four per
address, so a household resending for several people never meets it and a list meets it on
the fifth.

**A window stated in the email and nowhere else is stated to nobody who needs it.** The
verification link's life was in the message only, so the one person who could not read it
was the one whose link had expired — they met the rule as "invalid or expired", with no sign
there had ever been a clock. The page says it now, and reads it from
`VERIFY_TTL_HOURS` rather than carrying its own copy; the test asserts against the constant,
so a number typed into the template fails the moment the two disagree.

### A cap fixed on one door and left standing on three

`gates_otp_tokens` is one table for every purpose, and five places spend a guess against
it. Each reads the live token first — it has to, to check the purpose and the expiry — and
then counts the attempt:

```php
DB::table('gates_otp_tokens')->where('id', $tok->id)->increment('attempts');
if (((int) $tok->attempts + 1) > self::MAX_ATTEMPTS) { … }
```

The comparison is against the value the SELECT returned, and **nothing serialises the gap**.
Fire the guesses together and every one holds a snapshot saying `attempts = 0`, so every one
concludes it is the first and every one reaches the hash comparison. The counter faithfully
records them all; the cap never consults it. **At any concurrency above one the cap is
decoration**, and the only remaining bound is a per-IP rate limit — which is exactly the
bound an attacker with many addresses does not meet.

That was found on the judges' sign-in, fixed there with a paragraph of comment, and held by
`JudgeOtpAttemptCapTest`. **The identical two lines were left standing in three other
places**, because that test proved the PRIMITIVE and pinned the judge controller's constant
and never asked *who else spends a guess*: the member sign-in (a complete credential needing
no password, and an attacker mints one for any address by posting it to the public form),
the code that hands somebody a nominee profile, and the code that opens a ticket. An
enumeration of past failures is never a fix for the next one. `Support\OtpAttempt::claim()`
is the one clause now — the predicate and the increment travel together, affected-rows 0
means the cap is spent — and `OtpAttemptCapTest` sweeps `src/` for a second copy.

**And the sweep has to know the one caller that is right for a different reason.**
`VoteService::verifyAndVote()` keeps the bare increment and is correct: it reads its token
`lockForUpdate()` inside a transaction, so the second caller blocks on the row and reads the
incremented value. Reporting it would be a false finding and rewriting it would be churn on
the one path that already had the guarantee — so the sweep accepts a lock **in the same
method**, never merely in the same file, which is the difference between clearing that
caller correctly and clearing it by accident. What it cannot see is raw SQL, and it says so.

**A private copy of the clause inside its own test is the same fault one level up.**
`JudgeOtpAttemptCapTest` spelled the guarded update out again in a helper, so the controller
could drift back to read-then-compare with every test still passing over a duplicate nobody
runs. It calls the real one now.

**And the clause rests on a driver difference, so it was measured rather than assumed.**
MySQL reports rows **CHANGED** by an `UPDATE`; SQLite reports rows **matched**. `attempts + 1`
always changes the value so the two agree, and MySQL 8 was measured allowing exactly five of
ten claims with the counter stopping at five. Write a future claim as
`update(['attempts' => $n])` with the value the row already holds and it reports 0 on
production and 1 in the suite — a cap that silently refuses every guess on the only database
that matters. Keep the increment relative.

### A screen where nothing can succeed, under a comment saying it was fixed

`/account/login?sent=1` rendered the complete one-time-code screen — lede, six boxes, Sign
in, "Send a new one" — for a browser whose session no longer held the address. Measured:
every control posted an **empty** address, so verifying answered "Invalid or expired code.
Request a new one." and resending answered "Please enter a valid email." Nothing on the page
could work, and there was no error anywhere to say why.

The template's own docblock was the evidence somebody had already looked: an earlier repair
made `otpVerify` take the address from the POST rather than the session, precisely so "a
session that has rolled over — a new browser, a code opened an hour later" would not verify
against an empty address. **It carried the address FORWARD, which is the wrong direction for
the case it named** — a session that has already rolled over has nothing to carry. §19's
shape, on a sign-in screen: the cited evidence confirmed the false answer.

It is not a contrived arrival. `?sent=1` sits in history, and the ordinary shape of this
flow is a code requested on a laptop and read on a phone. The code is live either way, so
the screen **asks for the one thing it is missing** rather than discarding a completed
request — and does not offer a resend it cannot perform.

**Two rules the same screen enforced without stating.** The fifteen-minute window was typed
into four places (the mint, both halves of the email, the page) with nothing making them
agree; it reads `UserAccountService::OTP_TTL_MINUTES` now, with **no `|default()`** — a
fallback is a fifth typed copy that takes over silently the day the controller stops passing
it. And the five-guess cap was stated nowhere at all until it fired, at which point the code
is already dead and the person has to go back to their inbox: **the rule arrived only as its
own punishment.** It counts down out loud. The number is no use to an attacker, who can
count their own guesses; it is the only thing that tells somebody mistyping a code off a
phone screen that they are near the end of it — and the budget running out is said plainly
and spends the code there, rather than leaving it alive-but-unusable until the next guess
trips the cap and the screen answers a question about the code when the answer is about the
budget. Same for "a new code cancels the last one", which was otherwise learned as "that
code is not right" about a code that had been correct.

**The countdown widens an oracle that already existed, and that is accepted rather than
answered.** A guess against an address with no account finds no token and is told "Invalid
or expired code"; a guess against a real one is told how many tries remain. The two already
differed in wording, and `otpRequest` states the platform's position in as many words:
member existence is discoverable through registration and is not defended here. If that
position changes, the countdown is one of the places that has to change with it.

**And the "too many attempts" branch reads as unreachable and is not.** The wrong-guess path
spends the code the moment the budget runs out, so a SEQUENTIAL sixth guess finds no live
token. What reaches that branch is a guess arriving while the budget is gone and the burn has
not landed — the concurrency the whole change is about. Do not delete it as dead code.

**And a message that branches on the account describes the account.** The send-failure
sentence added ", or sign in with your password" only when one was set. That branch is
reachable only for an address that HAS an account, so its comment's defence — existence is
already discoverable through registration — covers the wrong disclosure: it told an attacker
probing during a mail outage which accounts have **no** password, i.e. which are pointless
to grind and which are worth phishing a code for. "If you have one" helps the owner just as
well and says nothing about anybody else.

### A sweep that asks "does it redirect" cannot tell a retired path from a locked one

`PublicIaTest` asks whether every public page is reachable without typing a URL, and a path
kept as a redirect has nothing to link to. The obvious detector — boot the router and skip
anything answering 3xx — **quietly excused `/org`, `/community/new` and `/support/tickets`**,
three real pages that bounce to a sign-in because the test holds no session. One of them is
the partner console, which the test directly below it exists to keep reachable: the sweep
would have gone silent on its own headline finding, while passing.

The status codes already carry the distinction and it is not a heuristic. **301 says this
address is not the page and never will be again; 302 says not right now.** A login bounce is
the second. Only the first is out of scope.

Two detectors that also look right and are not: a closure handler (132 public GET routes are
closures, `/cookies` and `/about` among them), and the `$aliases` table (it is GET-only and
a hand-written redirect never appears in it). Verify what an exclusion actually excludes
before trusting it — print the list once, and read it.

## Anything operational must be settable from `/admin/settings`

There is no shell on production, so a credential read only from `.env` is a credential that
cannot be set. `GAS_URL` and `GAS_SECRET` were exactly that: the whole Google Calendar and
Meet integration was dead while every screen explained itself correctly and told the
operator to edit a file they cannot open.

The pattern is `gates_settings` first, `.env` as the fallback, resolved by one static per
service — `AiService::boot()`, `GoogleMeetService::gasUrl()`. One resolver per value, never
two: `GoogleSheetsService` shares the calendar's, because two readers of one setting is how
the halves of an integration come to disagree about whether it is configured.

Fifty-two hand-rolled reads across thirty-five files is fine — that IS one static per
service. **Two readers of one KEY is the fault, and the pair most likely to disagree is the
one that PUBLISHES the value and the one that ACTS on it.** `review_sla_hours` had three
readers: `config/container.php` cast it into a Twig global with no floor (printed on
`/nominate-success` as "usually within N hours" and on `/integrity` as "Acknowledge the
complaint within N hours"), `GuideService` cast it with no floor into the site-state block
the assistant may quote to the public, and `Maintenance` floored it at one before deciding
when the acknowledgement mail goes. The only reader that acted on the number was the only
one that guarded it. **A number a screen prints as a promise needs its floor at the read,
and the form must not offer the value that breaks the sentence** — this one was `min="0"`
with a `max(0, …)` writer, so nought was savable and reads like switching the promise off.
It switched nothing off; it promised two public pages' worth of instant review while the
mailer carried on at one. `NominationFeedbackService::slaHours()` is the resolver, and it
takes an already-loaded row so a caller holding the settings array queries nothing twice.
`OneResolverPerSettingTest` sweeps for the shape.

Two things that sweep had to learn, both of which had it lying. It must resolve a key
reached through a class **constant**, or it goes blind exactly when a fault is fixed — the
owner stops spelling the literal. And that constant map must be scoped **per file**: keyed
by bare name across the tree, the last `LAST_ERROR` parsed wins and `AzureVoice` is
reported as a second reader of ElevenLabs' key; `SETTING` does the same to `DoorVoice` and
`DisplayTime`. Two invented findings, both plausible enough to send somebody refactoring
correct code.

**And mail had both faults at once, plus a third nobody could see.** The sender and the
status probe each resolved the SMTP settings: a blank host meant Brevo to one and "not set"
to the other, so the page built to answer "is email working" answered about a configuration
nothing was using. The transport was STARTTLS whatever the port, so 465 — implicit TLS, the
port most providers hand out — timed out on every send as "SMTP connect() failed", which
reads as a firewall. And every alert the platform raised went out through `OtpService`, the
transport that had failed, so an email outage was the one fault it could never report.
`Services\Mail\MailConfig` is the resolver now (`MailHealthTest` sweeps `src/` for a second
reader, and found two on its first run); `MailHealth` opens an incident from the log or its
hourly probe, runs `MailDiagnosis` — the SMTP conversation step by step to `MAIL FROM`, then
`RSET`, never a message — and `MailAlert` reports it by webhook, by the host's own `mail()`
and on every console page, recording which channels actually reached somebody.
`/admin/settings/mail` is where every alert points.

**And mail that sends ITSELF claims before it sends.** The campaign screen logs a row
after each send and says so; a person watching the tally can see a repeat. The newsletter
and the voting reminder have nobody watching and a second way to repeat — two cron ticks
reading the same "not yet sent" list — so `Support\BroadcastLog::claim()` writes the row
FIRST and the UNIQUE (campaign, email_hash) decides who owns the address. The reminder had
none of it: it ignored the opt-out list, carried no List-Unsubscribe, mailed every address
anybody had typed into the signup form, and could fire three times in its fifteen-minute
06:00 window. `Newsletter\NewsletterAudience` is the one answer to "may we mail this
person" — confirmed, not unsubscribed, not opted out — and a stand-call "email me when it
opens" row in the same table is not a subscription. The signup form that existed was a
script bound to a `.subscribe-form` no template rendered; `/newsletter` is the way in now,
linked from the footer. `NewsletterTest`'s 28 mutations each fail it.

**And the rules about WHO may be mailed live at the transport, not in each sender.**
Seventy call sites send mail; some announcement senders filtered the opt-out list and some
did not, and none knew which addresses had bounced, because nothing recorded a bounce — the
same dead nominee address bounced in every broadcast. `Mail\SendPolicy::decide()` runs in
`OtpService::dispatch()`, the one road every message takes, before any connection: an
address at a reserved domain (`.invalid`, `.test`, `example.com` — the sandbox's own
`@demo.invalid`) is refused for ALL mail; an ANNOUNCEMENT — anything carrying an unsubscribe
link — is also refused to the opt-out list and to `Mail\Suppression` (permanent 5xx
recipient refusals at send time, and provider bounce/complaint reports through
`/hooks/mail-events/{token}`), and deferred past `mail_bulk_daily_cap` per address per 24
hours. A sign-in code is never held by an announcement rule. **Held is not failed:**
`refused` and `deferred` are `Mail\MailLog::HELD`, and every reader that makes a rate counts
only `ATTEMPTS`, or each correctly-refused dead address would edge the platform toward a mail
incident. The log's status was an `ENUM`/`CHECK` of three words, so the new two needed
`2027_02_20_mail_send_rules.php` to REPAIR it — a corrected definition would have fixed only
fresh databases, and the old column turns `deferred` into `Data truncated`, swallowed by the
log's own catch. And the branded footer said "We hash every email — plain text is never
stored" on every message for its whole life; three tables hold addresses in the clear.
`MailSendRulesTest`'s 28 mutations each fail it.

**And one probe, not one per service.** "Does this database have that column?" has to be
asked here — migrations are applied by an operator opening a URL and the admin layout
counts unapplied steps in the dozens. The four lines that ask it existed **four** times and
had drifted on the only thing with a cost: two memoised, `AnalyticsService` did not, and it
asks twenty-four per dashboard render, each fetching the table's whole column listing.
Twenty-four round trips per page, invisibly — the page draws and the figures are right.
`Support\SchemaHas` is it; it never memoises a `false` that came from a throw, because a
dropped connection recorded as "no such column" makes a merge skip a table, journal nothing
for it, and report success.

## Love Exchange is a module: reach the host through a port, never directly

`src/LoveExchange/` must be able to move to its own domain or deployment (owner, 30 Nov 2026;
`docs/handoff/PLAN-LOVE-EXCHANGE-OPERATIONS.md` §1B). So, outside `src/LoveExchange/Host/`, it
names no `AfricaGates\` class but the allowlist in `LexBoundaryTest` (with a reason each);
mail, settings, identity, audit and throttle are `Port/` interfaces with `Host/Gates*`
adapters wired in `config/container.php`. Its tables are `lx_*`, named only in
`LoveExchange\Tables`; the host never queries them and hears about the module through
`lx_outbox`. A new need here is a new port, not a `use` of a host service.
**Full operations are off until the owner switches them on in writing** (`Operations`): while
off, nothing is public, nobody can offer, and money cannot be asked for. Docs:
`docs/CODEBASE-INDEX.md`, the Love Exchange section.

## Minified twins: run `php scripts/build-min.php` after editing a script

`Assets::url()` serves `public/assets/min/<js|css>/<path>.<hash>.<ext>` in place of a source
when a twin exists for the source's CURRENT content hash (`Support\MinifiedAssets`). Edit a
script and its old twin stops matching, so the source is served as written: correct, and
43% heavier. CSS twins are rebuilt by the hourly maintenance run in PHP; JS twins need
esbuild, which the host does not have, so run the build where Node exists and commit
`public/assets/min`. Never edit a twin.

## Running the tests

```bash
./vendor/bin/phpunit
```

**Remove a local `.env` first, and clear `var/data/` of run state.** A dev `.env` carrying
`OPENAI_API_KEY` leaks into the suite and breaks ~14 questionnaire/interview tests that
assert the no-provider path. Running the dev server also leaves
`var/data/.gates-maintenance.lock` and `.maintenance_tick` behind, and those make
`MaintenanceTest` fail **in the full suite only** — it passes in isolation, so the failure
looks like whatever ran before it.

```bash
mv .env /tmp/env.bak; rm -f var/data/.gates-maintenance.lock var/data/.maintenance_tick
./vendor/bin/phpunit --no-coverage
```

Both traps name code you did not touch, which is what makes them expensive.

The harness builds an in-memory SQLite database from the three schema files and then runs
every dated migration, with `PRAGMA foreign_keys = OFF` so unit seeds can stay minimal.

### What a new test owes, and three ways one lies to you

**Prove a new sweep FAILS before you trust it passing.** Every sweep in this file exists
because something shipped, and several of them passed over the thing they were written for
— `SchemaIndexTest` excused all three 1064s, `SecurityHeadersTest` asserted `camera=()` by
name while the door's scanner was dead, `scale_is_out`'s own test kept passing because the
fixture has one category. A sweep is only evidence once you have broken the code and
watched it name the break. Do that before committing it, and say so.

**A memo can only be tested by counting queries.** It has no other observable behaviour —
same answers, fewer questions — so "it returns true" passes on the unmemoised version it
replaced. `SchemaHasTest` counts, and so does `EditionScaleTest` for the scorer's per-cycle
memo. Assert the first call reaches the database too, or a broken probe that answers from
nowhere also passes. And reset the memo in `setUp()`: it is per PROCESS and the suite is
one process, so the first test to run otherwise seeds every later one's answers and the
counting proves nothing.

**A FIXTURE THAT WRITES A COUNTER AND NO ROWS IS SCORING A DIFFERENT RULE.** `vote_count`
is denormalised and `gates_votes` is the ledger, so a fixture that sets the first and not
the second puts its whole edition into the unmeasured path — the people term, 70% of the
community half, is not paid at all. Five suites were doing it while their docblocks
described the measured arithmetic, and they passed for years because the all-or-nothing
fallback happened to pay the leader the same 450 either way. `OverallWholeFieldTest`'s
documented figures (890 / 794 / 460) turned out to be exactly right and exactly not what
its fixture produced. Write one ballot row per vote — chunked, 500 at a time — unless the
imported shape IS the subject, and say which you meant.

**An enumeration of past failures is never a fix for the next one.** `TestCase` used to
purge six named tables and that list only grew; a sweep for the literal figures of a
retired worked example would fail on the paragraph legitimately documenting the retirement.
Assert the RULE (is any capability the site calls being denied?) rather than the instances.

Three things that made a sweep of my own lie, all of them about reading `src/routes.php`:

- **`$a` is the route-group proxy variable for the API and `/account` groups as well as
  `/admin`.** A sweep for `$a->get(` therefore reports `/api/v1/registry` as an unreachable
  admin page — thirteen false findings. Locate the group's span; do not assume it.
- **A route's path can appear three ways**, because routes are declared relative to their
  group: `/admin/legal` is `'/legal'`, `/admin/shop/orders` is `'/orders'` inside a
  `/shop` group, and `/admin/questionnaires/invitations` is a perfectly real
  `$s->get('/invitations', …)`. `AdminNavTest` has the three-form matcher; reuse it rather
  than write a fourth almost-right version, because two tests disagreeing about what counts
  as a registered route is worse than either being loose.
- **Resolving a template by scanning for an `admin_page` declaration finds the wrong one.**
  Several templates legitimately declare the same key so the rail highlights the right
  section from a sub-page — `scorecard.twig` declares `result-release`. Follow the route's
  own handler instead.
- **And past a certain point, stop parsing and ASK SLIM.** Even with the group span
  located, the API routes are a **closure mounted twice** (`/api/v1` and `/api`), so a
  parser found 563 routes where the router has 755 verb-path pairs — a hundred and
  ninety-two invisible, every versioned endpoint among them, each appearing under a bare
  prefix where it could collide with a public page of the same name. Boot the container and
  the route file the way `public/index.php` does and read `getRouteCollector()->getRoutes()`:
  no prefix arithmetic, and no declaration shape it can fail to understand.
  `RouteTableIntegrityTest` does that, and holds the two silent faults — a verb-and-pattern
  registered twice (the second handler is dead code that reads as live, and **its middleware
  never runs**, which is how a route is permissioned in the source and open in production)
  and a literal registered after a placeholder that matches it (`/results/late` served by
  `/results/{id}` answers **200 with the wrong page**, so it reads as a bug in the handler).
- **A constrained placeholder is not `[^/]+`.** `{id:[0-9]+}` matches digits only, and
  treating it loosely condemns `/admin/shop/codes` and nearly every admin sub-page here.
  Honour the constraint, group it (`(?:…)`, or an alternation swallows the tail), and
  decline an optional segment (`[/{page}]`) rather than approximate it. **And the test for
  that optional segment must ignore brackets INSIDE a placeholder** — a plain
  `str_contains($path, '[')` also matches the constraint, which had the sweep skipping
  almost the whole table while reporting a clean pass.

And one about the harness: **`csrf_token` is a Twig GLOBAL** (`config/container.php`), not
something a controller passes. A render test that builds its own `Environment` under
`strict_variables` breaks the moment the screen gains a form, for a reason unrelated to the
screen — 16 tests at once. Mirror the app's globals in the test; do not default the token in
the template, which posts an empty one and has the write rejected in production.

**`|trans` is the same trap, louder.** An unknown FILTER is a compile error, not a blank,
so the first `|trans` added to a shared partial breaks every test that builds a bare
`Environment` over it — and every mailer that does, from a cron tick whose catch swallows
it. Wrap the construction in `Translator::register(new Environment(…))`;
`TranslatorTest` sweeps `src/` for one that is not. Never `is_safe` the filter, and never
add a catalogue entry nothing passes to `|trans` — that test fails on both.

### The MySQL parity run, which is the one that finds things

```bash
scripts/mysql-parity.sh              # installs, starts, creates, runs
scripts/mysql-parity.sh --filter X   # anything else is passed to phpunit
```

which is the documented invocation with a server behind it:

```bash
TEST_DB_DRIVER=mysql DB_HOST=127.0.0.1 DB_NAME=africa_gates_test \
  DB_USER=… DB_PASS=… ./vendor/bin/phpunit --no-coverage
```

Real ENUMs, real integer widths, strict mode, `ONLY_FULL_GROUP_BY`. Everything in the
MySQL/SQLite list at the top of this file is invisible without it.

**The script exists because the command did not have a server.** This section described the
one run that finds the faults at the top of this file, and getting to it from a fresh
container was an `apt` install and four setup steps — which in practice meant it was not
run, and every audit since has had to say "no parity run was possible" in its own findings.
Three of those steps are not guessable and each fails in a way that reads as something else:
Ubuntu's postinst starts the service through **systemd**, which a container does not have,
so the install aborts unless `policy-rc.d` refuses the start and the daemon is started by
hand; Ubuntu's `root` uses **`auth_socket`**, which always refuses the TCP connection the
harness makes, and the refusal reads as a wrong password, so the run needs its own user; and
the script **refuses MariaDB by name** rather than trusting whoever ran it to have read the
paragraph below. It reads the count and not the exit code, for the reason
given below.

**Budget forty minutes.** Against a real server the suite is roughly ten times the SQLite
run, and that is the price of the only thing that sees a `TINYINT` ceiling.

**It has to be MySQL. MariaDB is not a stand-in, and it is the easy one to reach for**
(`apt install mariadb-server`, `mysqld` on the path, the same client, the same connection
string). MariaDB has supported `CREATE INDEX IF NOT EXISTS` since 10.1.4, so a full green
parity run on MariaDB says nothing whatever about the three migrations that were throwing a
1064 on production — it creates the indexes and reports success. Where only MariaDB is
available, run it and say which engine it was: it still catches the ENUMs, the integer
widths, the datetime formats and `ONLY_FULL_GROUP_BY`, and it is blind by construction to
anything MariaDB accepts that MySQL rejects.

**Read the count, not the exit code.** Piping to `tail` or `grep` gives you the pipe's
status, not PHPUnit's, and a run with two hundred errors exits 0 through a pipe.

**And the first thing it found was a TEST that only ran on one database.**
`MergeScopeTest` asserted the literal string `"purpose" = ?`. Double quotes are SQLITE'S
identifier style — MySQL emits backticks — so on the driver production actually uses, the
assertion could never match, while the test read as though it covered both. It is the
mildest possible instance of the shape and worth knowing precisely for that: the test
guards `MergeJournal::applyScope()`, the one clause between a nominee merge and the silent
under-selection described at the top of this file, and half of that guard was dead on the
database it was guarding. **Never spell an identifier's quoting in an assertion**; strip it
(`` str_replace(['`', '"'], '', $sql) ``) and assert the part that is the claim — here the
operator, `=` for a scalar and `IN` for a list.

Three things used to make its output unreadable, and all three are fixed — but they are
worth knowing, because each turned ONE fault into hundreds and none of the hundreds was
about the test reporting it:

- **DDL implicitly COMMITs**, so a test that inserts and then issues DDL has already made
  its rows permanent when the rollback runs. `TestCase` plants a marker inside the
  transaction and purges when it survives. It used to count six named tables instead, and
  that list only ever grew — an enumeration of past failures is never a fix for the next
  one.
- **`information_schema` caches `AUTO_INCREMENT` for a day** (`information_schema_stats_expiry`).
  The narrow-counter rewind read it, saw a value from the start of the run, and skipped
  every time while the real counter stuck at 255. The session now sets the expiry to 0.
- **`ALTER TABLE … AUTO_INCREMENT = 1` is clamped UP to `max(id)+1` when rows exist**, so a
  reset on a non-empty table silently does nothing. Empty it first.

`tests/Feature` was outside the `testsuite` element and had never run — ninety-two tests
that read as coverage in a directory listing and were not. Both directories are in now.

## Scheduled work has no shell

There is **no SSH on production**. Maintenance runs through one orchestrator
(`src/Support/Maintenance.php`) behind two doors: `cron/maintenance.php` (needs a shell)
and the token-gated `/__cron/run` (does not). A Cloudflare Worker drives the latter —
`deploy/cloudflare/`, guide in `docs/CLOUDFLARE-CRON-WORKER.md`.

**`/__cron/run` returns `200` with `ok:false` on a partial run.** Deliberately: it used to
return 500, and webcron services reacted by disabling the job, which stopped the tasks that
were still working. Anything monitoring it must parse the body. `Maintenance::TASK_FAILED`
is `-1`; `0` means "ran, nothing to do".

Full account in `docs/CODEBASE-INDEX.md` §16.

## A session's cookie and its data must die together

The session cookie lived seven days and the data behind it about twenty-four minutes —
PHP's default `session.gc_maxlifetime`, in the host's shared directory, where other sites'
collection and the distro's cron delete files on their own schedule. So any form left open
that long posted a token the server had forgotten, and the refusal was a 403 and a line of
JSON to a browser that had submitted a form: "the site tells users csrf invalid and they get
stuck there". `Support\SessionStore` gives the data the cookie's lifetime in `var/sessions`;
`csrf-fresh.js` (every layout that draws a token includes `partials/csrf-fresh.twig`) keeps
an open page's token current from `/session/token.json`; and `CsrfMiddleware` sends a
same-origin browser form BACK with a 303, a sentence and its fields (`Support\FormReplay`,
never a secret), while a cross-site post and a JSON caller are still plainly refused.
**A script must read the token when it sends, never copy it at load** — the copy outlives
every refresh. `CsrfRecoveryTest` holds all of it, the script sweep included.

## Things that must stay true

- **A criterion, code, or record that has been used is retired, never deleted.** Ballots,
  receipts and published results point at rows by id; deleting one changes history that has
  already been published. See `src/Services/JudgeRubric.php` for the worked example.
- **Money buys the tally, never the reach.** The community half is 450 points and it is
  split: **70% (315) is how many verified PEOPLE backed a nominee**, 30% (135) is the total
  tally — bought, free and granted votes added together. Both are shares of the biggest
  figure in the whole **edition**, never of the nominee's own category — see the denominator
  bullet below, which is the half of this rule that decides the overall award. Two nominees
  on 2,000 votes each — 2,000 also being the edition's largest tally — one from a thousand
  supporters and one from two, score **293 and 135**.
  **That pair used to read "450 and 136" here and on the settings screen, and it was the
  wrong basis's answer.** 450/136 is what `reach` pays, where the 315 has its own
  denominator; under `ideal`, which is the rule, both terms divide by the largest tally, so
  a thousand supporters on the cycle's biggest tally take 293 of 450 and not the lot. The
  number was stale on the one screen an operator picks a basis from, under a paragraph
  calling it the default — §19's shape, on the arithmetic that decides an award. Recompute a
  worked example when a basis changes, or delete it; a wrong one is worse than none, because
  it is what somebody checks their understanding against.
  The 70% is counted by `VoterReach`, and the obvious implementation destroys it:
  `COUNT(DISTINCT voter_email_hash)` counts **rows**, and three of the five services that
  mint a vote write a *randomised synthetic* hash — `paidvote:<order>:<rand>`,
  `bonus:<order>:<rand>`, `points:<user>:<rand>`. Under a distinct count a supporter who
  splits ₦200,000 into a thousand ₦200 orders buys a thousand units of reach, which is the
  exact scheme the 70% exists to defeat. So a paid row resolves through `donation_id` to
  the buyer's own address, hashed with `VoteService::voterHash()` and **no prefix** so it
  collides with their organic vote; a grant is nobody; a fraud-flagged row is nobody.
  The 30% still counts every bought vote at full weight — this platform does not pretend
  otherwise, and the receipts would contradict it. `organic_vote_count` is still maintained
  and published beside the total; it decides nothing. It used to decide the whole half,
  which was structurally zero wherever `paid_voting_disable_free` is set, because
  `VoteService::castVote()` is the only path that increments it.
  **And where the ENUM has no room for a kind of vote, the HASH PREFIX is the only signal
  there is — so read it first.** `gates_votes.vote_type` is
  `ENUM('standard','bonus','paid')` with no `points` in it, so a member spending their own
  loyalty points is written as `bonus`, and only `points:<userId>:<rand>` distinguishes
  their choice from an operator's grant. `VoterReach::personKey()` tested
  `$type === 'bonus'` **before** the prefix, so its whole `points:` branch was unreachable
  for every row the platform has ever written and every redemption counted as nobody — 70%
  of the community half, denied to the one supporter who had paid for it out of a balance
  we credited them. Its own docblock said in as many words that a redemption is its member.
  The test that was meant to hold it wrote `vote_type = 'standard'` beside a `points:`
  hash: **a row no service here can produce**, which is the same shape of fixture as the
  7.9 panel mark, and it passes while the platform is wrong.
- **The community half is now `ideal`: BOTH counts against ONE yardstick.** The yardstick
  is the largest vote total any nominee in the *edition* reached, read as a number of
  people — in the perfect case those votes were one each from that many separate human
  beings. `315 × (unique voters ÷ ideal) + 135 × (total votes ÷ ideal)`. So a full 450
  means exactly one thing: as many separate supporters as the biggest total anybody
  managed, and nothing softer. `reach` divided the people term by the most PEOPLE anybody
  had, which **sags**: in an edition where nobody has broad support, the least narrow
  nominee still collected the whole 315 because the denominator fell to meet them.
  Where every vote in an edition IS one person one vote the two bases are arithmetically
  identical, so they differ exactly to the extent that votes are not.
  **The cost is a FIXED EXCHANGE RATE, and it is the whole of the cost.** One denominator
  cancels out of every comparison, so the half is proportional to `0.7 × people + 0.3 ×
  votes` — the ORDER never depends on the ideal, and one supporter is worth exactly
  `0.7/0.3 = 2.33` votes in every edition whatever the figures. On `reach` the same
  supporter is worth `(maxVotes ÷ maxPeople) × 2.33` — 23.8, then 233, then 4,667 as
  tallies grow — so buying past genuine support got *harder* there and does not here. On
  the suite's own fixture (A: 10 supporters/10 votes, B: 3 supporters) **twenty-five bought
  votes**, one donation, puts B above A. This was specified, and confirmed with these
  numbers in view; `PaidVoteCpiSeparationTest` asserts BOTH outcomes — the guarantee under
  `reach`, the inversion under `ideal` — so the trade-off is recorded rather than
  discovered later as a bug. The repair if it is ever seen on a real cycle is the highest
  ORGANIC tally as the ideal, which no purchase moves; that is a NEW basis, named and
  settable, never an edit to this one, because an announced standing must stay reproducible.
  **And the help centre had to change with it.** "What they cannot buy is the seventy per
  cent" was true while that seventy per cent divided by a count of people. The narrow claim
  survives (splitting one payment into a thousand buys nothing) and publishing only the
  narrow claim is the worse kind of true — a reader takes it to mean money cannot outrank
  supporters. `how-cpi-works` and `/integrity` state the rate now, and `EditionScaleTest`
  sweeps for the retired wording.
  **The measurement cliff is the surprising edge.** An edition with imported tallies and no
  ballot rows is in the all-or-nothing fallback and the tally takes the whole half. The
  FIRST countable row anywhere switches the people term on for every nominee at once,
  against a tally denominator — so a nominee on 80 of a 100-vote maximum goes from 360 to
  122 by gaining three counted supporters. `VoteRecoveryTest` found it by failing.  Not
  smoothed, because every smoothing available is a lie about a measurement; the rule stays
  "understate, and flag it", and the case nothing flags is the PARTIALLY measured one — three
  real rows behind an imported eighty-vote tally is scored as eighty votes from three people.
- **And where reach is unmeasurable, the 315 IS NOT PAID.** A cohort maximum of *zero*
  unique voters means the vote **rows** are missing while the tallies are not (an import
  from before this platform held rows, a fixture, a purged cycle). It used to mean the
  tally took the **whole** community half — so the leading tally collected 450 with any
  number of backers at all, including none. The argument was that a field capped at 135
  "still reads like one scored out of 450", which is an argument for SAYING SO, not for
  paying 315 points against a measurement nobody made. It also contradicts the rule as
  published: `315 × (unique ÷ highest total votes)` is zero when the unique voters are
  unknown, and there is no fallback clause. **It was one of the two mechanisms behind a
  live report of a nominee holding a full community half with fewer backers than the
  biggest tally in the edition.**
  The people term is simply unpaid now, which is what every other unmeasured quantity here
  does — an unfinished panel scores the judge half as absent rather than renormalising it
  away. The saying-so shipped with it: `cohort_max_unique == 0` is stated once per cycle on
  the release screen and on the public result page, and only once, because a caveat that
  reads as a finding about a person is an accusation.
  **And the measurement cliff went with it.** An edition with imported tallies and no rows
  used to sit on the fallback, so a nominee on 80 of a 100-vote maximum had 360 — and the
  FIRST countable row anywhere switched the people term on for everybody at once, dropping
  that nominee to 122 by gaining three supporters. `VoteRecoveryTest` found it by failing:
  a test asserting a recovered vote helps its nominee, failing because it did the opposite.
  It was documented as unsmoothable, and it was — as long as there was a cliff to fall off.
  The same three rows are now a rise (108 → 121.5). Nothing was smoothed; the
  discontinuity was an artefact of paying a term nothing had measured.
  `reach_unmeasured` is the *other* case and still fires only where the cycle maximum is
  above zero: it marks the nominee whose rows are missing while the REST of the edition has
  them, because that one silently loses 315 while every other figure on their line looks
  normal.
- **The judge half is the mark, and nothing else:** `550 × avg/10`. It was
  `((avg−5)/5)^1.5` — a floor at five and an exponent — which moved the number the judge
  wrote (8.0 paid 256 of 550, not 440), paid 5.0 and 4.0 identically, and could not be
  explained to a nominee who lost by it. The discrimination that curve was defending now
  happens in the community half, by counting people rather than by steepening a tally.
- **Both older forms survive as settings** (`community_basis` = `relative` | `absolute`,
  `judge_scale` = `curved`), per programme and per cycle through `RuleEngine`, so an
  announced standing stays reproducible to the digit. `CommunityBasisTest` pins that.
  **Reproducing one now takes three settings, not two** — the denominator's scope moved
  with them, and `community_scope` = `category` is what puts it back. Two of the three
  reproduce the *shape* of an announced cycle and not its numbers, which is the worst of
  the three outcomes: it looks like a reproduction. The scope applies to **every** basis
  that has a denominator, and it is not offered as an alternative rule — a per-category
  denominator is not a variant of the rule, it is the fault. `EditionScaleTest` holds it.
- **The CPI's denominator is the whole EDITION's field, and exactly one thing computes it.**
  `NomineeScoringService::editionScale()`, once per cycle, memoised. Both community terms —
  the 315 and the 135 — are shares of the largest figure held by any nominee in the *cycle*,
  not in the nominee's own category.
  **Per category it was cheating, and the word is the operator's.** Every category was
  normalised to its own leader, so *every* category's leader took the full 450: a 1,955-vote
  leader and an 89-vote leader, paid identically. Inside a category neither figure is wrong;
  `ResultRelease::overall()` then adds them into one column to rank the cycle, and the
  second is being paid for a field rather than for support.
  **The objection to the wider scale is real and is accepted, not answered.** A category
  with little public backing now contributes little community credit to anybody in it, so
  its nominees reach the overall standing on their 550 and not much else. The two rules
  cannot both hold; this is the one under which a share means the same thing wherever it is
  printed. `OverallWholeFieldTest` and `OverallWinnerTest` assert the numbers on both sides.
  **The scale is the cycle, never the programme's whole history** — a programme spans years,
  and a max across them would re-scale an announced standing whenever a later edition drew a
  bigger tally, and would rank two different electorates against each other.
  **And it is EVERY SCORED ENTRY IN THE EDITION — a shortlist does not narrow it.** This is
  the other half of the reported fault and the reverse of what shipped first. `cohortMax`
  was narrowed to each category's published shortlist, on the reasoning that a popular
  nominee left off a list should not decide what the finalists' votes were worth: three
  finalists on 500, 400 and 300 behind a 5,000-vote non-finalist came out four points apart
  on a thousand-point index, and the panel decided the final alone.
  **That reasoning was inherited from `relative`, and it inverts under an edition-wide
  `ideal`.** Narrowing to the shortlist reintroduces the exact fault the edition-wide scale
  exists to kill, one level down: every *shortlisted* leader collects a full 450 precisely
  as every *category* leader used to. A finalist on 500 votes from 500 supporters took the
  whole community half while a non-finalist in the same edition sat on 2,000 — every figure
  on the row internally consistent, and a full half beside a backer count plainly smaller
  than the biggest tally anybody could see. And it contradicted the rule as published,
  "Highest Total Votes in award programme edition", which is what a nominee is told their
  score means.
  The compression objection is real and is **accepted, not answered**: one denominator
  cancels out of every comparison under `ideal`, so the ORDER never depends on it — what
  changes is how much community credit an edition hands out in total, and an edition where
  one person holds most of the public support saying so is the honest answer.
  **Setting the scale is not being in the running.** Somebody off a shortlist still cannot
  win; that is decided separately. But the yardstick can now belong to a nominee who cannot
  win, which is settled (unlike the quorum case, where it can still MOVE) and invisible from
  any row — so `scale_not_in_running` says it, and is never merged with `scale_is_out`.
  The **quorum deliberately does not narrow it** either — below quorum is pending, not out,
  and dropping an unjudged nominee would move every published score the moment their panel
  finished, then hand it all back. A nominee who does not score at all sets nothing:
  `scoredIn()` is the one definition, so a withdrawn or merged-away entry contributes no
  maximum.
  **Resolve the cycle from the CATEGORY, not through a join.** `gates_award_cycles` is
  missing more often than it looks (an import, a fixture, a cycle deleted after release),
  and an inner join there silently collapses the scale back to the one category — the fault
  itself, reappearing with nothing on any screen to name it. `EditionScaleTest` pins it.
  **Drawing one category now reads a whole cycle**, so any loop over categories must share
  one `NomineeScoringService` — the memo lives on the instance, and a fresh one per row
  makes a public list quadratic in the size of its edition with nothing to see but a page
  that gets slower as the cycle grows. `PublicResults::index()`, `PulseFeedService` and
  `ResultRelease::forCycle()` all pass one through; `EditionScaleTest` counts the queries
  and sweeps `src/` for a loop that does not.
  **A screen's question about the scale-setter has to follow them.** `scale_is_out` warns
  that the denominator can still move because the nominee holding it is below quorum. It
  found them by scanning the drawn category's own rows — correct per category, and
  edition-wide a warning covering a strictly *smaller* set than the risk, which had just
  grown to the whole cycle. Its own test kept passing: the fixture has one category. The
  standing now travels on the setter, from `editionScale()`, and `null` (nobody asked —
  a programme may run with no quorum) is **not** `false`.
  **And the scale-setter is usually on another page.** Every screen that explained a
  community half used to find the denominator by scanning its own rows for whoever held it;
  edition-wide that scan finds nobody and reports the scale as unset beside percentages that
  plainly came from somewhere. `cohort_max_by` names them, with their category, from the one
  pass that computed the number. `ResultRelease` used to take its own `max()` for the same
  figure; the two agreed only while both meant "everybody who scored". `ResultReleaseTest`
  holds the identity rather than the value.
- **A retired rule outlives its code in the prose, and the help centre is where it hides.**
  Moving the denominator left four published promises of the *old* rule standing: an article
  titled "Why a small category is not a disadvantage" whose body said the half is
  "normalised inside each category" — linked from `/integrity`, quoted inside
  `how-cpi-works`, and what support pastes into a ticket; `how-cpi-works` itself asserting
  "Paid votes are excluded entirely" while `what-paid-votes-do`, in the same file, said they
  count exactly like a free vote; and the release screen's own lede describing "the largest
  **organic** vote count **in the category**" — wrong about both terms of the thing it was
  explaining, on the page an award is signed off from. **The slug is kept when the promise
  is retired** — it is a published URL somebody was sent — and the answer at the end of it is
  rewritten. `EditionScaleTest` sweeps every article for the retired phrasings, because the
  fault is not "this article is wrong", it is that prose outlives the rule it describes.
- **There is no category discount, and no screen may describe one.** `CpiService::depth()`
  once scaled a category's whole community weight by how deep that category's support was,
  and the release screen drew a "category discounted" label for it. It cannot be right under
  any basis now: the default never calls `depth()` (the full-credit mark decides nothing);
  `relative` passes the **edition's** maximum, so the factor is one constant applied
  identically to every category and changes no order anywhere; `absolute` passes the
  nominee's own tally. The category is not a scoring unit — the award is one, and categories
  are how it is organised. `EditionScaleTest` sweeps every template for the phrasing, and a
  comment explaining the removal must **describe** the old label rather than quote it, or it
  trips the sweep it is documenting.
- **A number that is now constant is not evidence any more.** The overall table printed
  `cohort_max` per row to show the comparison was uneven. Edition-wide it is the same figure
  down the page — the very fact that made it worth printing is what removed the need for it.
  Same shape as the caveat above it, which went on admitting a bias the change had removed.
- **A published result is the one that was ANNOUNCED, not the one today's rules give.**
  `PublicResults::category()` re-ran the whole calculation on every page view, so a released
  page showed current arithmetic under a nominee's name and `r.winner` named the RECOMPUTED
  top rather than the person crowned. One real released nominee went 693 → 885 across a week
  of scoring changes, with nothing edited and the hash chain intact — while the help centre
  promised "no quiet edit available", about an archive whose only readers were a console
  command and the maintenance sweep, on a host with no shell. `CycleMaterialiser` seals the
  drawn standing at promotion (`SnapshotService::captureRelease()`, idempotent per cycle) and
  `ReleasedStanding` lays it back over the page. It seals the **drawn result**, not the raw
  scorer: below quorum, off the shortlist and no support are all live facts that move after a
  release, so `in_running` and the rank are sealed too — otherwise a panel finishing a week
  late sweeps somebody into a published award. The new columns sit **outside the hash
  payload** (`cycleId|nomineeId|votes|cpi|at`), so every existing link still verifies; and it
  is `standing_rank`, never `rank`, which is a reserved word in MySQL 8 and bare-legal in
  SQLite. Where a cycle was released before sealing existed there is **no guess** — the page
  recomputes and says so. `ReleasedStandingTest` proves it by moving the rules between the
  seal and the read, which is the only way to tell a sealed figure from a recomputed one.
  **And the ORDER is part of the announcement, so it comes off the seal too.** `apply()`
  sealed `standing_rank`, read it out of the database, threw it away and re-sorted the
  sealed figures through `ResultRelease::order()` — reasoning that it is "the same
  comparator the award was decided with". It is, until somebody changes it, and a tiebreak
  is a rule exactly like the two the seal already protects: `order()` settles a dead heat
  on the tally and then on the nominee id, neither of which anybody announced. The column
  was written at every release and read by nothing, while its docblock claimed it was
  "carried for display and as the check that the two agree" — and it was neither. The
  sealed placings decide the list now; the comparator is the fallback for the case the old
  reasoning was actually about (a rank that failed to write), and the page then says
  "order reconstructed" rather than presenting it as the announcement. Same for
  `cohort_max_unique`: read out of the seal, never applied, so a sealed page asked
  **today's** rows whether to print a sealed number of supporters.
  **And the operator's screen has to hold BOTH figures, or the support call cannot be
  answered.** `/admin/result-release` draws live and must keep doing so — asking the
  promotion's own comparator is what makes it an audit of a release rather than a report
  about one — so once sealing shipped it stopped agreeing with the public page for a
  released cycle, with nothing anywhere to say why. Its own lede still promised "what is
  drawn here is what will be published", which is the §19 shape on the page an award is
  signed off from. So the person taking the call that begins *"my score has changed"* had
  the recomputed figure in front of them, the nominee had the sealed one, and no screen
  held the pair: the honest answer — the result has not changed, the method has, and yours
  is still the one you were given — was not available to the only person who needed it.
  `ReleasedStanding::divergence()` compares the drawn cycle against its seal and the screen
  states which it is showing. It compares the **index, the placing and whether they were in
  the running** and nothing else: a community half that reaches the same 693 by a different
  route has moved nothing anybody was told, and reporting it buries the rows that matter.
  A nominee entered after the announcement is counted apart and never called a discrepancy,
  or the panel shows a number beside "these have moved" on every cycle that has taken an
  entry since — which teaches an operator to stop reading it.
  **And a RESULTS DATE IS A PROMISE, NOT AN ANNOUNCEMENT.** `PublicResults` gated its pages
  on `status IN ('results','archived')` **or a `results_date` that has passed**, two lines
  under its own docblock saying "a judged-but-unreleased category is a decided award nobody
  has announced, and serving it publicly is announcing it". So a cycle still in `judging`
  three days past its date published a full standing with a named winner and an index — from
  a panel that was still open, with no seal, so the page also printed "Recomputed under
  current rules": the platform admitting on a result page that this was not the
  announcement. It named as winner somebody the promotion had not yet told. The gate is the
  status alone now, because that status is written by `CycleMaterialiser` in the same
  transaction that crowns and seals. The test asserting the old rule reasoned "the cron is
  moved by a scheduler on a host with no shell and it has been dead for weeks before" —
  right about the risk, wrong instrument, and answered since by the webcron tick, which
  engages itself when `CronHealth` shows the schedule has PROVABLY missed work. Publishing
  an unannounced result was a second fault covering for the first.
  **Gating alone then fails the other way, which is why the two shipped together.** The page
  a nominee's family refreshes on the results date would go from a wrong answer to NO
  answer, and this class already holds the rule ("silence is how a withheld award becomes a
  rumour"). `PublicResults::delayed()` states the delay: the date that was promised, that
  the award is not decided, and the operator's own note where one is written.
  **Derived, so it cannot be left up** — the condition is a past date plus a status that is
  not released, so it appears when a release slips and goes when the cycle is announced,
  which is the same moment the real result replaces it. A banner an operator has to remember
  to take down is a banner that is still up in March. And `/results/{id}` for a late award
  answers **200 with a holding page**, not 404: a result's URL is in front of people before
  the date (the congratulations mail, the Pulse, a forward), whoever follows one on the day
  is exactly the person owed the explanation, and a 404 there reads as the result having
  been taken down. `noindex`, because the real result takes that same URL.
  **No invented second date.** The last date this platform named is the one it did not keep.
  **AND A SEAL CLAIMS AN ANNOUNCEMENT, SO IT NEEDS ONE.** Entering `results` fired two side
  effects that never referred to each other: the staleness rule withheld every notification
  — correctly, a months-old result must not email congratulations now — and the seal
  recorded the standing "as announced" regardless. So a late cycle told nobody and froze its
  figures as the announcement in the same pass, with panels still unfinished. Nothing on any
  screen showed it: the published figures simply stopped moving while scoring carried on, so
  a judge completing a scorecard changed nothing anybody could see, and the symptom reported
  is "the score is not changing" — which names the scorer, the one part of it that was
  working. `captureRelease()` is gated on the announcement actually going out now, and
  `2027_01_12_unannounced_seal_repair.php` demotes the rows already written. It finds them
  from `gates_cycle_transitions.notify`, the platform's own contemporaneous record of
  whether it announced — evidence, not a heuristic — and DEMOTES rather than deletes,
  because `gates_vote_snapshots` is a hash chain and `capture_kind` is stored beside the
  hash rather than inside it. A cycle with no ledger row is left alone: absence of a record
  is not a record of absence.
  **Which made releasing an ACT rather than a date, because it had to.** The sweep never
  revisits a cycle — the ledger's UNIQUE (cycle_id, to_status) is its claim — so a
  withheld seal was a one-way door: honest, and permanent.
  `CycleMaterialiser::release()` is the way in, from `/admin/result-release`. It does NOT
  relax `CycleService::manualTransitionError()`, which still refuses a hand-set `results`:
  an operator never writes the status, they ask for a release, and the same quorum-checked
  promotion and the same seal run as on the scheduled path, on the same ledger, marked
  `notify = 1` because a person deliberately releasing IS the announcement. It refuses a
  cycle before judging (the phase is COMPUTED, not read off the status column — that column
  is a cache and this is an authorisation question), accepts one already in `results` (that
  is the repair), and seals once however many times it is pressed. It deliberately does not
  refuse an early release: a panel that finished early may publish, and making them wait for
  a date they set themselves enforces a promise nobody made to anybody.
- **The sandbox must never reach the public.** `DemoSeeder` creates real rows with real
  flags, because the sandbox exists to be walked through for real. Every public reader has
  to exclude them — `JudgeService::realJudges()` is the pattern.
  **The containment is the CATEGORY CHAIN, so a lookup BY ID has no containment at all.**
  The demo lives in a programme with `is_active = 0`, and every reader that walks
  nominee → category → cycle → programme is therefore safe without knowing the sandbox
  exists. A reader that starts at `gates_nominees` and filters on an id never goes near a
  programme, so it resolves any number a stranger types. That is how the ballot page
  shipped, and `/claim/{id}` shipped with it twice over — once in `ClaimController` and
  again in `NomineeClaimService`, each with its own copy of the same unfiltered lookup.
  `DemoSeeder::liveAwardOnly()` is the one clause; it excludes only what it can positively
  prove is not live (`whereNotExists` a chain reaching an INACTIVE programme), because the
  inverted test also deletes every uncategorised nominee — which `/registry` lists on
  purpose — while looking like a security fix.
  **And a page that refuses to DRAW is not a closed door.** The two POSTs behind that claim
  page were refused before the fix, and not by anything about the sandbox: the seeded
  nomination happens to carry no contact `canDeliver()` accepts, so `channels()` came back
  empty. A guard resting on a property of today's fixture is one seeder change away from
  letting a stranger put a verified claim and an audit trail on a row whose whole purpose is
  to be deleted — records `purge()` then destroys. Assert the REASON, not the refusal.
  **The sweep that finds the next one asks the rule, not the list.** Every named test in
  `PublicSurfaceSandboxTest` is a reader somebody already found leaking, which is an
  enumeration of past failures. `test_no_public_url_serves_anything_from_the_sandbox` boots
  the real router, seeds the real sandbox, walks every public GET route and fails on a body
  carrying the rehearsal. It found the claim page. It also says plainly what it cannot see —
  POSTs, and routes keyed on something the sandbox does not mint — because a sweep that
  narrows the surface without saying where it stopped reads as having cleared it.

- **`status` DOES NOT GO BACKWARDS, so `confirmed` alone counts refunded money.** A donation
  clawback stamps `refunded_at` and deliberately leaves the status where it was — the row is
  the record that the money once cleared, and rewriting it to 'refunded' destroys that fact.
  So `where('status','confirmed')` is not "money this organisation has", and five readers
  spelled exactly that by hand. Three were displays that all agreed with each other — the
  partner dashboard's headline, its 90-day line and its recent list — which is what made it
  invisible: nothing on the screen contradicts anything else on the screen, so there is no
  symptom for anybody to report. The fourth was not a display. `OrgPayout::available()` takes
  its figure straight from `PartnerOrg::totals()`, so **a refunded gift stayed inside the
  balance an organisation is allowed to request**: the donor had their money back and the
  withdrawable number never moved. The fifth is printed on the public page that asks people
  for money. `PartnerOrg::countableDonations()` is the one definition now, `null` meaning
  every organisation; `refunded_at` is optional on this table, so the clause is added through
  `SchemaHas` and its absence means no refund has been recorded rather than an error.
  `RefundedMoneyTest` refunds a real row and requires every figure to move, which is the only
  way to tell a scope that is APPLIED from one that is merely present in the source.
- **Anything a partner or nominee typed is untrusted in JSON-LD.** The public layout (it was
  `layout/gates.twig`, destroyed; the rebuild must keep this) renders it with `JSON_UNESCAPED_SLASHES`, so `</script>` in a campaign title closes the
  script element. Everything in `src/Support/Schema.php` goes through `text()`.
- **No secrets, no model identifiers, and no operator email addresses in commits.**
- **And its mirror image: a record everything writes that nothing can ask.** `gates_audit_log`
  has 124 writers and passed every sweep — §17's (is anything reading it?) and §19's (does
  prose promise it?) both. It still could not answer a single question anybody brings to an
  audit log, because its two readers were the dashboard's last **twelve** rows and a generic
  table dump rendering the admin as `7` and the target as `412`. `ip_hash` ends in `_hash`,
  so `DataRegistry::isHidden()` stripped it from the detail page and the CSV export alike —
  never rendered anywhere since the table shipped. The question that catches this shape is
  not *is anything reading it* but **can the only reader answer the question the data was
  collected for?** `docs/CODEBASE-INDEX.md` §23.
- **A STATUS FILTER OUTSIDE ITS OWN `ENUM` IS ZERO ROWS, NOT AN ERROR — AND ON A DASHBOARD
  THAT ZERO READS AS A MEASUREMENT.** `JudgeSchedule`'s `'scheduled'` was the first; the
  next two were found by sweeping every literal compared to an `ENUM` column **keyed by
  table**. `AnalyticsService`'s nomination funnel counted
  `gates_nominee_claims.status = 'approved'` — a word borrowed from `gates_nominations`,
  the table one stage ABOVE it in the same funnel, and one this column
  (`'pending','active','held','rejected','revoked'`) has never been able to hold. So the
  last stage read **"Profile claimed by the nominee — 0 — 0%"** on every deployment since
  it shipped, and the code around it goes out of its way to distinguish that 0 from the
  `null` meaning "this install has no claiming" — so the zero looked measured. It is the
  screen an operator uses to decide whether claiming works at all, reporting the opposite
  of the truth in a sentence that sounds like a finding about people. The same sweep found
  `gates_comments.status = 'pending'` (the column has `quarantined`), which made the
  analytics moderation warning — guarded on `> 0` — **unreachable**, while
  `/admin/moderation` read `quarantined` and showed the real backlog: one screen saying
  there is nothing to do, beside one working through it. Both words now live beside the
  code that writes them (`NomineeClaimService::ST_*` + `counts()`,
  `CommunityService::HELD` + `awaitingModeration()`), and every reader goes through those.
  **Key the sweep by TABLE, never by column name** — `status`, `kind`, `purpose`, `source`
  and `method` each exist on six or more tables, and a name-keyed sweep returns sixty
  findings of which two are real.
- **A TEMPLATE VARIABLE WITH NO READER IS §17 AT THE VIEW LAYER, AND TWIG CANNOT SEE IT.**
  `strict_variables` catches a template READING what a controller stopped passing; it has
  nothing whatever to say about a controller PASSING what no template reads — that renders
  perfectly, for ever. `tests/Unit/TemplateContextTest.php` asks the other direction and
  found **72**. Mostly weight (`has_hero` in 93 places in `src/` and zero templates;
  `current_section` in 29, superseded when the public nav moved to `_p`), sometimes
  queries: `LegacyController::event()` fetched comments and cheers UNCACHED on every
  legacy-event view — the event row beside them cached — and the template renders neither.
  **And once, the tell for a live fault**: `HandbookController` passed `basis_ideal` and
  `admin/handbook.twig` never mentioned it, because §5 stated the `ideal` basis, the
  edition scope and the linear judge scale as plain FACT while `RuleEngine` still resolves
  four bases, two scopes and two scales. Somebody meant to write that branch. An operator
  on `judge_scale = curved` read "No floor, no curve" on the one admin document every role
  can open and is told to trust — and `HandbookTest`'s own stale-figure guard stepped over
  the typed 293/135 worked example beside it, because it forbids the string `450 points`
  and the heading reads `450.`. **The right rule pinned to the wrong token is the commonest
  way a sweep here goes quiet.** Three things that sweep had to learn: top-level keys only
  (a nested `'schema' => ['mainEntity' => …]` otherwise reads as an unused page variable),
  the template's whole `extends`/`include` family in scope, and string-aware bracket
  matching — a naive depth count truncates the array at the first `$r['id']` and then
  reports a clean pass over the half it read.
- **A declared field with no reader is the most expensive bug available here.** Six have
  shipped: `AiCapability::$model` (read into the log, never onto the wire),
  `AiCapability::$timeout` (nothing at all — every summary ran on a 6s default and the
  status page read "0% answering" for weeks), `TicketLinkService::prune()` (no caller, so
  every dead link was permanent), `gates_ai_calls.error` and the `failed` rows in
  `gates_judge_orientation` (both written since day one, both unrendered), and
  `gates_status_log.components_json` (stored every 15 minutes for the life of the log, so the
  status page could say "something broke on the 14th" and not which thing). With no shell on
  production the symptom always looks like something else. **Grep for a reader before you
  believe a declaration.** Full account in `docs/CODEBASE-INDEX.md` §17.
  **And a column can be unread while a screen appears to be showing it**, which is the
  variant no sweep asked about. `gates_name_says.source` records whether a respelling came
  from a model, the offline rule, or a person. Three paths wrote it. `NameSays::all()` —
  the one method that selected it, whose docblock says "for the settings screen" — had no
  caller anywhere, and there was no delete-by-source path at all, so both halves of what
  its migration promised ("the admin screen can show where an answer came from", "a bad
  batch can be cleared without touching anything a person wrote") were false. Meanwhile
  the settings screen **did** show a source, and it was not this one:
  `DoorWelcome::nameSheet()` labelled every row it found in the table "worked out",
  derived from WHERE IT LOOKED rather than from what was stored — so a respelling a model
  invented and one derived from letters were presented as the same kind of answer, on the
  screen whose job is deciding which to trust. A column is read when the value a screen
  prints comes **out of it**, not when the screen prints something about the same subject.
  The clearing matters as much: a name is asked about **once, ever** (`remember()` keeps
  the first answer, because it may already have been read aloud), so a bad model run was
  permanent — forty names mispronounced at every door with no way to ask again. Forgetting
  is safe where editing would not be, since a name with no row is simply asked again and
  the offline rule answers until then; `hand` is refused, because nothing can ask a model
  to guess again at what somebody decided after hearing the clip.
- **A whole-schema sweep found three more, and they are the worst kind.** Each was a
  behaviour the documentation already *promised*: `gates_interviews.bot_disclosed_at` (the
  index described a consent stamp nothing wrote), `gates_nominee_submissions.skipped_json`
  (its own migration named the harm — a panel reading a decline as "not answered"), and
  `gates_nominee_submissions.reminded_at`, where the missing reader was the reason a warning
  did not exist at all: a nominee was **removed from an award** by an unattended 06:00 rule,
  having heard from us exactly once, months earlier. The distinguishing question for the
  next sweep: **is there prose somewhere promising what this column does?** A column nothing
  has claimed for is a vestige; one the docs, a migration comment or a screen has already
  promised is a lie with a schema behind it. §19 lists all three, plus the four that really
  are vestiges, so nobody re-derives them.
- **The same sweep over public methods found the worst instance of either.** `votes:recover` mints
  votes for people whose vote code this platform failed to deliver, and it was reachable only from a
  console command on a host with **no SSH** — while its own two-person rule required an admin panel
  nobody had written, so `apply()`, which refuses anything not `approved`, could never fire by any
  route. And `disclosureFor()`, the "public disclosure of every applied batch" its doctrine calls the
  strongest control, had no caller: so opening a route in without publishing its use would have been
  strictly worse than leaving the mechanism dead. Both halves shipped together, and must stay
  together. The method sweep's question is sharper than the column sweep's: **what does this method's
  own docblock claim about the running system?** One with no caller is that claim being false.
  `docs/CODEBASE-INDEX.md` §20.
- **And its sibling: a mechanism with no route in.** The Chrome extension's install note
  named a folder nothing served and no shell could fetch; the extension had also hardcoded
  one hostname into `host_permissions`, which no popup setting can override. Its content
  script returned on line one for anybody who reached a Meet call by clicking it rather than
  opening its URL. Each part was complete and correct in isolation. `docs/CODEBASE-INDEX.md`
  §18.
  **And it happened again, over money.** A donor's link for stopping a monthly gift was
  complete on every side: `RecurringGiving::start()` mints `manage_token` at checkout with
  a comment saying it is minted "so it can travel in the receipt", `byToken()` resolves it
  (including for an already-stopped gift, deliberately), `/donate/giving/{token}` renders
  the page and its button, and `DonationController::giving()` explains at length why the
  cancellation is a link in a receipt rather than a login — "a donor who cannot easily stop
  is not a supporter, they are a dispute waiting for a quiet month". And `manageUrl()`, the
  one function that builds the link, **had no caller**: no receipt, no template, no page
  ever contained the URL, so the stop button was reachable only by somebody who could read
  the database. The distinguishing question is not "does this work?" — every piece did —
  but **who is ever handed this?** `RecurringGivingTest` now asserts the receipt's own body
  calls `stopLink()`, because a link builder with a passing test and no caller is precisely
  the state this shipped in.

## An organisation's own donation page

`OrgBrand` is what a partner organisation controls on `/gift/{slug}`: an accent, a logo, a
tagline, a story, and nine blocks — impact figures, a gift ladder, video, quotes, an FAQ,
the team, a short history, partners, links out. It shipped **dead on both sides** and that
is the thing to keep in mind before extending it: there was a validated writer, a route, an
uploader and an accent refused for failing contrast against white — and `css()` had no
caller, `DonationController` never mentioned the service, and the organisation's own
dashboard template contained the word "brand" zero times. No form in, no page out, while
the migration's docblock described it as shipped. §17 and §18 in one feature.

**It is ONE JSON document, and that is deliberate** — everything in it is read once per
page for one organisation already loaded by id or slug, and nothing filters or sorts on an
accent. So a new block needs no migration. It also means the column is the constraint:
`brand_json` is TEXT, **65,535 bytes on MySQL**, and the per-block caps count CHARACTERS.
Filled with four-byte characters the same caps allow ~132KB — twice what the column holds —
so an organisation writing in a non-Latin script can overflow it while typing nothing the
form called too long. Left to the database that is a throw in strict mode or a TRUNCATION
on a host that overrides `sql_mode`, and a truncated JSON document does not parse, so
`of()` falls back to the house defaults and their whole page silently reverts to unbranded.
`save()` refuses above `MAX_JSON_BYTES` with the size instead.

**The two-field blocks are a TABLE, not seven loops.** `OrgBrand::BLOCKS` drives one reader,
one writer, and the editor's form field names — which are DERIVED, so a field the writer
does not read is impossible rather than unlikely. That failure would be silent: a field
named `impact_figures` posts happily, is never read, and the organisation saves with no
error and finds the block empty.

**Every value is re-validated on the way OUT, not only in.** A document survives the code
that wrote it — an import, a restore, a retired provider — so reading a URL out of storage
and putting it in an `href` because "it was checked when it was saved" is trusting a past
version of the file.

**Embeds are provider-allowlisted and CLICK-TO-LOAD, and the second half is a legal
requirement rather than a performance choice.** An iframe present in the markup sends the
visitor's IP to YouTube or Vimeo and lets them set storage on page view, before the visitor
has done anything; under the GDPR joint-controller line and Nigeria's NDPA 2023 that needs
a lawful basis, and "the page contained a video" is not one. `-nocookie` narrows the cookie
question and does not touch the transmission. So nothing is fetched until somebody presses
play, the button names the provider before they do, and there is a plain link out for a
browser that refuses the frame. `OrgPageTest` asserts **zero iframes in the shipped HTML**,
not an intention.

An organisation pastes a URL and only the video ID is kept; `embedUrl()` builds ours from a
fixed per-provider prefix. Nothing they typed reaches an `src`. The host is PARSED, never
substring-matched — `str_contains($u, 'youtube.com')` is true of
`youtube.com.attacker.example`, which is how an allowlist stops being one. Adding a provider
is three edits and all three are required: `VIDEO_PROVIDERS`, `Csp::FRAME_HOSTS`, and
`public/.htaccess`. **On this host the static policy in that file is the one a browser
receives**, so an origin added only in PHP works nowhere while looking correct in the
source; `CspStaticFallbackTest` fails if the two diverge.

**And `gates_partner_orgs.contact_email` is a compliance contact, not a press office.** It
is the address given to verify a CAC registration. The public page publishes only the
website they typed into a field labelled as public.

## Two things about the events page's tier list

**A tier's colour is a slot, never a hex.** `EventTierPalette` resolves it from the event's
own `ticket_accent` on every read, so changing the accent moves the whole ladder — including
the selection light on the registration card and the dot on the printed ticket, which read
the same value for that reason. Do not add a *hex* picker, and do not invent a palette for
a new surface: `EventTierTone::hues()` is the one resolver.

It returns **two** values and the distinction matters. `hue` is `fill` — the identity, the
swatch the organiser picked, what the light and the dot are painted with. `edge` is the
darker variant, and it is only for things that owe 3:1 against white (WCAG 1.4.11): a
border, a ring, a hairline that holds. Painting the light with `edge` shows the organiser a
colour they did not choose; drawing a border with a pale `fill` shows them nothing at all.

**The same split runs through `EventFlierTheme`, inverted.** The flier's whole palette is
derived from that one accent too — nothing stored, nothing picked, a style is a key — and it
publishes `accent` at 3:1 for the rule and the chip fill and `accent_text` at 4.5:1 for the
kicker and the invitation. One value for both made a gold event's flier come out olive.

And the reason to trust any of it: `EventFlierThemeTest` **samples the accent space** — the hue
wheel at two saturations and three lightnesses, plus the greys and the primaries — and asserts
the contrast floors rather than the colours. Every fault it has caught was on an accent nobody
would have written down: `bold` collapsing the name, the title and the date to one white on a
mid-lightness saturated hue, and pure `#0000ff` landing in the light band because HSL lightness
says 0.50 and the eye does not. Do not add a colour path here without extending that sweep.

**Tiers are ordered by `sort_order`, not by price.** So `loop.last` is whichever row the
organiser dragged to the bottom, and rank is a price question answered in `EventTierTone`.
A design handoff asked for `loop.index0` here; it would have made the cheapest tier sweep
hardest for any organiser who puts their premium row first, and nothing about that failure
is visible from the template.

## The homepage globe band, and three faults nothing on the page could show

The band arrived as a design handoff over **sixteen invented cities** — Lagos on 41,280
ballots "confirmed at the verification node nearest the voter, median 1.3 seconds",
Nairobi on 33,940, arcs drawn between them. This platform has no verification nodes and
records no per-ballot latency; there has never been a column for either. It is
`StatsService`'s original fault ("1,247 profiles", "24 categories", "seven editions") with
better typography, and worse, because those numbers arrived with an air of instrumentation.
`GlobeBand` drives it from the one geographic fact here — WHERE THE NOMINEES ARE — by the
same joins `NationsLive` uses, so the globe and the footer's "live in …" sentence cannot
disagree, and the sandbox is excluded by reaching only for active programmes rather than by
a filter somebody remembers. A marker's position is the **centroid of the country's own
polygon**, so nothing is typed and a marker cannot drift from its outline; the price is that
the join is by Natural Earth's own name (`CD` is "Dem. Rep. Congo" there), which matches or
silently does not, so `GlobeBandTest` pins every name against the shipped geometry file and
against the script's Africa set.

**`setPointerCapture` on a container EATS a child button's click.** The stage captured the
pointer on `pointerdown` to drive the drag-to-rotate, and the browser then dispatches the
following `click` to the **capturing element** — so every marker's own listener never ran.
Markers were unclickable with a mouse or a finger while `Enter` on a focused one opened its
card perfectly, which is the worst possible split: keyboard and screen-reader paths work, so
an accessibility pass says yes, and the interaction the design is built around is dead. No
throw, no console line — the card simply never appears, and the globe reads as decorative. A
press that starts on a marker starts no drag now; there is nothing to rotate by grabbing an
11px button.

**A HIGHLIGHT ALMOST EVERYTHING QUALIFIES FOR IS A BACKGROUND.** The reference design
carries four plain dots and two ringed markers, and the ring is what the eye lands on. The
first cut here re-mapped the ring onto "this nation has recorded any votes" — true of nearly
every nation the moment an award opens — so the band rendered five rings and one dot, the
hierarchy exactly inverted. Every marker was defensible and the picture was noise. The ring
means an award has been DECIDED there now, which is rare by nature, and `GlobeBandTest` pins
that rather than the look.

**And the handoff's PRODUCTION file is not always its design.** That script stroked all 54
African nations every frame (0.85px at 16% ink, 1.15px of green for any nation with
activity); the reference `Homepage.html` outlines exactly one country — the selected one,
while its card is open. The land dots ARE the drawing, and fifty-four outlines over them
turn a quiet map into a diagram competing with itself. The dots were identical to the
reference's all along (15,000 samples, `#8fa39b`, alpha 0.10–0.40 by longitude) and looked
sparse only because the outlines shouted. Render the reference beside the build before
trusting a "production-ready" folder.

**A z-index cannot climb out of a lower stacking context, and both rules read correctly
alone.** The country card sits inside `.reg__body` (`z-index:1`); the stat card is a sibling
at `z-index:3` that deliberately rises `-11vw` **into** the stage. So the two figures a
reader clicked a country *for* were underneath it: the card's header showed and its rows did
not. Nothing about that is visible from either declaration, and raising the card is not
available — the fix is where it is anchored (`bottom:max(7rem,12.5vw)`, clearing the rise at
every width the rule applies to).

**A prose sweep must read what a READER sees, not the file.** This repo already shipped the
lesson that a comment explaining a removal must *describe* the retired label rather than
quote it, or it trips the sweep documenting it — which is a rule about how to write comments,
enforced by making comments unwritable. `GlobeBandTest` strips `{# … #}` before sweeping
instead: a Twig comment reaches nobody, so it was never in scope, and the comment above the
change may now name exactly what it removed.

**And the band inherited a second "nations live".** `StatsService` counted distinct
`country_code` over approved **profiles**, while the footer, the meta description and the
JSON-LD all print `NationsLive::phrase()` — which counts nations with a nominee standing in a
live award and says in as many words why a registered profile is not the platform operating
in a country. The homepage could print "12 nations live" beside a footer reading "live in
Nigeria" on one page load, and the directory figure was both the larger one and the wrong
one. `StatsServiceTest` asserted the wrong definition by name.

## Generated images are GD, server-side, and share one set of hands

There is no headless browser on this host and there cannot be. Every generated graphic —
the nominee share card, the ticket, the event flier — is rasterised by GD from the faces in
`resources/fonts/`, and the primitives live in **one** place: `FlierRaster`. Text with
letter-spacing, wrapping measured against the real face, gradients, cover-crop, photo
loading. Do not write a second `cover()`: two renderers with their own crop maths is how one
graphic centres a face and another cuts the chin off, and neither looks wrong on its own.

Two GD traps that have each cost a render pass here: `imagefilledrectangle()` is **inclusive**
of both corners, so filling to `y + $h` draws one pixel more than the geometry you measured
with; and `imagettftext()` takes a **baseline** while every box you draw grows downward from
its origin, which is how a chip came to sit on top of a name.

## `Support\Qr` has two entry points and they are not interchangeable

`encode()` is for a **ticket code**: version 1, alphanumeric, 16 characters, and it folds
case because a code read off a screen may be typed either way. `encodeBytes()` is for a
**URL**: byte mode, versions 2–6, case preserved, 74 bytes. Uppercasing a URL path produces
a code that scans perfectly and goes nowhere.

`Qr::SIZE` is only true of version 1 — read `count($matrix)` for anything from
`encodeBytes()`. Vectors are verified by **decoding** (`tests/Support/qr-bytes-vectors.py`),
never by diffing another encoder: the pad region after the terminator is not uniquely
determined, so two correct encoders disagree byte-for-byte.

The 4-module quiet zone is **the specification**, and it is the reason to keep it. Do not
trim it for a tidier inset.

Do not try to justify it by simulating recompression either — that was tried here and the
harness cannot resolve it. `tests/Support/qr-recompression-check.py` decodes a rendered
symbol after downscale-and-JPEG, and shifting the plate by **one pixel** flips pass to fail,
with the 2-module zone sometimes surviving where the 4-module one does not. It measures
alignment artefacts of the resampler against OpenCV's detector, not robustness. It is a
smoke check that a symbol decodes at all; the threshold question needs a camera.

## House style

Comments explain *why*, and name the failure the code exists to prevent — this codebase is
maintained by people who were not in the room. Match the density of the file you are in.

Design system: the handoff's — ground `#f1efe9`, white cards, hairline rules, the shadows
of REFERENCE §6.5. **Colour comes from `Support\Accent` and nowhere else**: the handoff's
32 tokens under their own names, families of four slots (`fill`, `edge`, `ink`, `wash`),
meanings resolved by `Accent::for()`. Never invent a token the handoff does not name; never
type a hex, `rgb()` or `hsl()` outside `Accent`. See the section above for why.
**Type is REFERENCE §6.2, exactly** (owner, 3 Oct 2026): Playfair Display 700 for headlines,
DM Sans for everything else, sizes from the closed ladder and fixed per breakpoint — never
`vw` or `clamp()` — and JetBrains Mono only for references and codes, never a label, stat or
kicker. No capitals anywhere but the ticket stub's CONFIRMED stamp; headings sentence case.
`TypeScaleTest` and `MonoAndCaseTest` hold it; see "Type is the handoff's" above for why.
