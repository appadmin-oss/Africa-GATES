# Handoff for the next agent — 27 Nov 2026

Branch: `claude/eager-maxwell-o370th` (both repos). Push there only; no pull request unless the owner asks.
Read `CLAUDE.md` first. This file is the open state, not the history (that is git and `docs/CODEBASE-INDEX.md`).

## 1. RESOLVED 28 Nov 2026 — "the pop-up is not active, look at the styles"

Three causes, all fixed on `claude/ai-assistance-judges-features-1ka4oz`:

- **Hypothesis 1 was right, for a reason worth knowing.** `AssetBundle::url()` asked whether any source
  was NEWER than the bundle. This site deploys by extracting a zip in the host's file manager, which
  RESTORES each file's stored time — so a notice.css carrying the card's rules could arrive older than
  the bundle built since the last deploy, and the old bundle (no card rules) was served for ever. The
  manifest now records every source's exact time and size and any difference falls back
  (`AssetBundleTest::test_a_source_extracted_from_a_zip_with_an_OLDER_time_still_falls_back`).
- **The card opened OVER the cookie notice** on a first page, and was spent there. Picker draws nothing
  while `CookiePrefs::current()['ask']`.
- **Drawn was spent.** A card drawn on a page somebody left before its delay was gone for the visit.
  It is now OWED to the next page until the browser reports it shown (`Picker::shown()`).

The card is drawn with the 27 Nov design now (`Announcements\CardLook`, `partials/announce-card.twig`,
a real `<dialog>`); the design's separate chooser (`PopupCard`) was not shipped — one chooser.

The original notes follow, kept for the reasoning.

### (original) the owner's report: "the pop-up is not active, look at the styles"

The owner (27 Nov) says the announcement pop-up from `051f60ec` / `a69b82ab` does not appear on the live site, and
points at the styles. Nothing has been changed for this yet. What is known, and where to start:

**The pieces**
- Picker: `src/Services/Announcements/Picker.php` (which card, for whom, how often). Cards: `Announcements.php`;
  personal greetings: `PersonalMoments.php`; seasons: `src/Services/HolidayTheme.php`.
- Markup: `templates/partials/announce-card.twig`, root `.ag-annc-layer` › `.ag-annc` (BEM `ag-annc__*`).
  It is **only** rendered from `templates/partials/site-notice.twig:104` (`{% if _pop %}`), so if site-notice is not
  included on a page, or `_pop` is never set there, there is no card at all.
- Behaviour: `public/assets/js/announce.js`, loaded in `templates/layout/shell.twig:205` with `data-nav="shell"`
  (delays 2.5s, 7s on a first visit; dismiss posts with `fetch`, `keepalive`).
- Styles: `public/assets/css/components/notice.css` (from ~line 139: `ag-annc-in`, `ag-annc-float`, `.ag-annc-layer`).
- Admin: `/admin/announcements`, preview `templates/admin/announcements/preview.twig` (links notice.css itself, so
  **the preview can look right while the live site does not** — do not use it as evidence).

**Hypotheses, most likely first — check each against production, not just the test harness**
1. **Stale CSS bundle.** `shell.twig:109` serves ONE `site.<hash>.css` from `AssetBundle::current()` when a build
   exists; it is rebuilt by the hourly maintenance run, and the tests always take the un-bundled branch
   (`config/container.php:258` passes `null` under PHPUnit). If production's bundle predates the `.ag-annc` rules,
   the card renders unstyled (a stack of plain text at the end of `<main>`) or invisible — exactly "look at the styles".
   Check: does the live `site.*.css` contain `ag-annc`? Does `AssetBundle::current()` notice a source change
   (it hashes the file LIST at line 169 — confirm whether it also compares content/mtime), and has the cron run since
   the deploy (`/__cron/run`, `CronHealth`)? Also check the minified twin rule (`php scripts/build-min.php`; JS twins
   need esbuild — an outdated `public/assets/min/js/announce.*.js` is served only if its hash matches, but verify).
2. **Nothing is selected.** No published card, the window/frequency caps already spent for that visitor, or the page
   is on an excluded path (sign-in pages are excluded on purpose). Since `a69b82ab` the old settings pop-up is a
   **paused** card (migration `2027_06_13…`, `Announcements::adoptLegacyPopup()`): if the owner expected it to keep
   showing, it is paused by design and must be resumed in `/admin/announcements`. **Say this to the owner.**
3. **Migrations not applied on production** (there is no shell; an operator applies them from the admin layout) —
   the picker may be reading tables/columns that do not exist yet and catching the throw.
4. **JS not running:** CSP nonce, site-nav swap (`data-nav`), or `Permissions-Policy`/CSP blocking — see the header
   sections in `CLAUDE.md`. A swallowed rejection here is silent by design.

Verify in a real browser (Playwright, `chromium.launch()`), on a seeded card, at phone and desktop widths, with
the bundle BUILT (`bin/console assets:build`) — the harness's un-bundled path is exactly the one that hides #1.
Then add a guard test for whichever cause it was (e.g. "the built bundle contains every stylesheet the shell links").

## 2. Just shipped (unreviewed by a second reader)

- `051f60ec` Announcements: one pop-up, chosen per visitor (staff cards, personal moments, seasons).
- `a69b82ab` The owner's four decisions (27 Nov): delays unchanged; welcome-back **less often** (at most once per
  setting window, default 7 days, ranked below every staff card); old settings pop-up **retired** (adopted as a paused
  card); seasonal greetings **reach signed-out visitors** (no name, below cards aimed at them; country-scoped
  holidays stay member-only). Work was begun by a helper agent that hit a usage limit and finished here; one test
  expected the wrong order and was corrected. 152 announcement/settings tests pass; **the full suite was not run**
  after this commit — run it (`mv .env` aside, clear `var/data` locks, see CLAUDE.md). Known baseline: 8
  `PasskeyTest` failures in this container only (PHP 8.3 here vs 8.4 required).
- `98d95ff2`, `94bc56c4` Nominee growth phases 1–2 (showcase, enquiries, press kit, moments to post, AI press,
  winners' marketplace, mobilisers).

## 3. Waiting on the owner (do not decide these yourself)

- The six pre-launch adjustments proposed for nominee growth.
- Who vets sponsors for sponsor matching.
- Phase 2: AI tries per day; mobiliser numbers; marketplace for honourees with no business; whether "moment"
  emails respect the newsletter opt-out or are transactional.

## 4. Rules that bit this work

- No secrets, model identifiers or operator emails in commits. Commit trailer as in the system prompt.
- The test harness never exercises the CSS bundle or the minified twins — anything visual must be checked built.
