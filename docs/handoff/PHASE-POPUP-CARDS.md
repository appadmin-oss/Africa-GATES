> **How this was built (28 Nov 2026):** the DESIGN below (§4–§5: the card, launch and sheet styles, the
> 3D art, the motion) is what the site draws. Its CHOOSER (§2–§3: `PopupCard`, `gates_popup_seen`,
> `/popup/seen`) was **not** shipped: `Announcements\Picker` already chose the one card, with staff authoring,
> audiences and caps, and two choosers of one card is the fault CLAUDE.md names. The looks map onto the
> Picker's kinds in `Announcements\CardLook`; "target reached" is `PersonalMoments::target()`; "seen means
> shown" is the Picker's owed card (`Picker::shown()`); "never over the cookie notice" is in `Picker::pick()`.

# Phase: the announcement pop-up, one card per visit

**Owner:** Afrovanguard / Africa GATES · **Written:** 28 Nov 2026 · **Design source:** canvas "Africa GATES — Announcement pop-up", page **Pop-ups** (boards *Staff card*, *Nominee moment*, *Season greeting*, *Welcome back*, *Feature launch*, *Target reached*, *Anatomy & motion*).
**Status:** built and tested on a local branch. Nothing has been pushed.

---

## 0. The brief

Africa GATES already had **one** pop-up (17 Nov 2026): the operator's announcement drawn as a floating card in the corner, with no veil, shown once to each visitor. The 27 Nov design replaces it with a **family of five cards that share one shape**. A visitor gets **at most one card per visit**, picked in a fixed order:

| # | Kind | Who sees it | Picture | Words (example) | Button |
|---|---|---|---|---|---|
| 1 | **Staff** (`staff` or `launch`) | everyone, when staff switch the pop-up on in Settings | no image: the **megaphone**; with an image: the **launch** card, image as header | "Announcement" / "Come through the gates" | the banner's own link |
| 2 | **Target reached** (`target`) | a member whose nominee reached the vote target | the **target**, in a **bottom sheet** | "Vote target" / "Target reached, Adaeze!" plus the vote count running up and a filling bar | Share the news |
| 3 | **Nominee moment** (`moment`) | a member whose nominee reached a milestone in the last 14 days | the **trophy** | "Your nomination" / "Top three, Adaeze!" | Get my card |
| 4 | **Season's greeting** (`season`) | everyone during a holiday the operator has switched on | **Santa** at Christmas (other holidays: the hero alone) | "Season's greetings" / "Merry Christmas" | one tonal **Thank you**, which closes it |
| 5 | **Welcome back** (`welcome`) | a member, at most once every 7 days, on an account older than 7 days | the **thumbs-up** | "Welcome back" / "Good afternoon, Adaeze" | See what is open |

The card arrives **2.5 s** into a page, or **7 s** on the first page of a visit. It never shows on a ballot, a checkout, a sign-in screen or `/status`. It never shows over the cookie notice, on a page fetched ahead of a click, or on the page somebody landed on from a search engine.

---

## 1. Research, and what each finding changed

| Source | Finding | What we did |
|---|---|---|
| **Google Search Central: Avoid intrusive interstitials and dialogs** — <https://developers.google.com/search/docs/appearance/avoid-intrusive-interstitials> | Pop-ups that cover the main content, especially right after someone arrives from search, are a bad experience and can affect how the page ranks. A small, easily dismissed banner is the preferred alternative. | **No card on the first page of a visit that came from a search engine** (`PopupCard::fromSearch`). There's a **delay** (2.5 s, 7 s on the first page). The slim announcement banner stays as the always-available, non-intrusive version. |
| **W3C WAI-ARIA Authoring Practices: Dialog (Modal) pattern** — <https://www.w3.org/WAI/ARIA/apg/patterns/dialog-modal/> | A modal dialog has `role=dialog`, is modal, and is labelled. Focus moves into it and is trapped there. Esc closes it. Focus returns to where it was on close. A visible close button. Initial focus goes to a static element (`tabindex=-1`) when the content should be read before acting. | Native **`<dialog>` + `showModal()`**: the platform provides `aria-modal`, the inert page, the focus trap and Esc. `aria-labelledby` / `aria-describedby`. **Initial focus on the headline** (`tabindex="-1"`). Focus is restored on `close`. A 44 px close button on every card. |
| **Nielsen Norman Group: Popups: 10 Problematic Trends and Alternatives** — <https://www.nngroup.com/articles/popups/> | Don't show a pop-up before people get any value, or immediately on arrival or login. Never stack pop-ups. Use modals sparingly, and make them relevant and easy to dismiss. | **One card per visit**, with a **fixed priority order** so nothing competes. A delay. Never over the cookie notice or another dialog (the script waits). Every card can be dismissed in three ways (X, "Not now", Esc, plus a tap on the veil). |
| **Nielsen Norman Group: Bottom Sheets** — <https://www.nngroup.com/articles/bottom-sheet/> | Bottom sheets suit short content on mobile. Show a visible close control at the top and support Back. Don't stack them. A modal sheet needs a scrim. | **Target reached** is a sheet **on phones only** (a centred card from 600 px), with a grabber, an X in the top corner, a darker scrim, and nothing else stacked on it. |
| **Chrome for Developers: Light-dismiss a dialog** (`closedby`) — <https://developer.chrome.com/docs/modern-web-guidance/guides/ui-behaviors/light-dismiss-a-dialog> | `closedby="any"` lets a tap outside close a modal dialog. Feature-detect `'closedBy' in HTMLDialogElement.prototype` and fall back to a click-outside check using `getBoundingClientRect()`. Keep a close button anyway. Handle `cancel` and `close`. | `closedby="any"` is on the dialog. `popup-card.js` does the click-outside check only where `closedBy` is missing. `cancel` is intercepted so the exit animation plays. |

### ⚠️ One decision the owner should confirm

The 17 Nov card was deliberately **non-modal** ("no scrim and no trapped focus, so nothing on the page is taken away from anybody"). The 27 Nov design draws a **veil**, which is a modal. A veil without modal behaviour would be the worst of both: the page looks blocked but keyboard focus wanders behind it. So this build is a **true modal** (APG). If the owner prefers the old non-modal behaviour for some kinds, the simplest change is to call `dlg.show()` instead of `showModal()` for those kinds and drop the `::backdrop`. That is about ten lines; ask before doing it.

---

## 2. What to insert

### 2.1 New files

| Path | What it is |
|---|---|
| `src/Services/PopupCard.php` | **The single resolver.** `forPage($path, $flow, $referer)` returns the one card's view model or `null`. `markSeen($key)` records it. Also: the five kind builders, the refusal rules, the key format, the delays and the picture table. |
| `database/migrations/2027_06_03_popup_seen.php` | `gates_popup_seen (id, user_id, card_key VARCHAR(40), seen_at DATETIME)` with unique key `uq_popup_seen (user_id, card_key)` added through `SchemaIndex::ensure`. Driver-aware (MySQL/SQLite), idempotent, never `exit`/`die`, VARCHAR not ENUM. Runs after `2027_06_02_champion_kinds.php`. |
| `templates/partials/popup-card.twig` | The `<dialog>`. It links its **own** CSS and a `data-nav="rerun"` script (the celebration pattern). |
| `public/assets/css/components/popup-card.css` | Tokens only. Card / launch / sheet styles, every animation in the motion spec, and the reduced-motion version. |
| `public/assets/js/popup-card.js` | Opens after the delay, reports "seen", runs the exit animation, light dismiss, focus return and the count-up. `rerun`-safe: page-wide listeners go through `agPage`. |
| `public/assets/img/popup/megaphone.webp` (900×750), `trophy.webp` (593×600), `santa.webp` (759×512), `thumbs-up.webp` (637×640), `target.webp` (765×699), `gates.webp` (800×600, RGB) | The owner's 3D art, transparent where it stands behind the panel. `gates.webp` is the default launch picture for the canvas mock-up only; on the site the launch card uses the image staff choose. |
| `tests/Unit/PopupCardTest.php` | 8 tests (see §6). |
| `public/assets/min/css/components/popup-card.*.css`, `public/assets/min/js/popup-card.*.js` | Minified twins from `php scripts/build-min.php`. Regenerate rather than copying them. |

### 2.2 Changed files

| Path | Change |
|---|---|
| `src/Services/SiteNotice.php` | `forPage()` **no longer adds the `popup` kind** and no longer marks it hidden when drawn; it returns planned work and the slim banner only. New `wasHidden($id)`, so people who saw or closed the old card before the switch aren't shown the same message again. `popup()` is unchanged: PopupCard reads it. |
| `config/container.php` | Registers the Twig function `popup_card` → `PopupCard::forPage`. |
| `src/routes.php` | `POST /popup/seen` (next to `/notice/hide`). Body: `_token`, `key`. Returns JSON `{"ok":true}` (200) or `{"ok":false}` (422), with `Cache-Control: no-store`. |
| `templates/partials/site-notice.twig` | The old `<aside class="ag-annc">` block is gone. It now includes `partials/popup-card.twig` with `card: popup_card(request_path, false)`, but not on a flow page and not on a page that sets `own_announcement` (Love Exchange). The `_rows` filter no longer needs to skip `popup`. |
| `public/assets/css/components/notice.css` | The `.ag-annc` rules are removed (moved to `popup-card.css`). Rebuild the CSS bundle (`bin/console assets:build`). Until then the layout falls back to individual files, so nothing breaks. |
| `templates/admin/settings.twig` | The pop-up help text now describes the new behaviour: once per visitor, a few seconds in, wide card with an image or megaphone without, first in the order. |
| `tests/Unit/SiteNoticeTest.php` | The pop-up test now asserts the new behaviour: not a notice, drawn is not spent, `markSeen` spends it, never on a flow or a prefetch, and renders as `ag-popup ag-popup--launch` with `closedby="any"`, the escaped body, the image, the link and no banner row. |

### 2.3 Fastest path

```bash
git apply popup-cards.patch           # from the handoff zip
php database/migrations/2027_06_03_popup_seen.php
php scripts/build-min.php
bin/console assets:build              # or the token-gated URL on hosts without a shell
mv .env /tmp/env.bak; rm -f var/data/.gates-maintenance.lock var/data/.maintenance_tick
./vendor/bin/phpunit --no-coverage --filter 'PopupCard|SiteNotice|SiteNav|TypeScale|MonoAndCase|ColourBudget|Accent|TwigBlockScope'
mv /tmp/env.bak .env
```

---

### 2.4 Why the class prefix is `ag-popup`, not `ag-pop`

The site header already uses `.ag-pop`, `data-ag-pop` and `#ag-pop-aa` / `#ag-pop-lang` for its "Display and reading" and language popovers (`site-header.twig`, `header.js`, `chrome.css`). The canvas used `ag-pop`. Building with that name made the card pick up the header's popover styles, and the script picked up the header's button instead of the dialog. **Everything for this feature is prefixed `ag-popup`** (`.ag-popup`, `data-ag-popup`, `#ag-popup-h`, `@keyframes ag-popup-*`). Don't shorten it.

## 3. How the service decides

### 3.1 Order and keys

`PopupCard::ORDER = ['staff', 'target', 'moment', 'season', 'welcome']`. The first kind that produces a card **not already seen** wins.

| Kind | Key | Built from |
|---|---|---|
| staff / launch | `m` + 12 hex (SiteNotice's own id, which changes when the title, body, image or banner change) | `SiteNotice::popup()` |
| target | `t{nomineeId}-{cycleId}` | `NomineeDetails::forUser` → nominee's cycle via `gates_award_categories.cycle_id` (statuses approved, winner, runner_up) → `CommunityReturnPool::applies` + `progress()` row with `reached` |
| moment | `n{milestoneId}` | `NomineeMilestones::forNominee`: newest first, never `quiet = 1`, `reached_at` within 14 days. Kinds `shortlist`, `top3`, `lead`, `people` |
| season | `s{slug}{year}` | members: `HolidayTheme::forMember` (honours their greetings switch, their country, and "not this year"). Visitors: today's active row with no country. The ", friend" stand-in is removed for visitors |
| welcome | `welcome` (one row whose `seen_at` moves forward) | `gates_users.created_at` older than 7 days and the last `welcome` more than 7 days ago. Greeting by hour in `DisplayTime::zone()` |

`PopupCard::KEY` is the **only** format accepted by `markSeen()`:
`/^(m[a-f0-9]{12}|t\d{1,10}-\d{1,10}|n\d{1,12}|s[a-z-]{2,24}\d{4}|welcome)$/`

### 3.2 When it refuses (returns null)

1. `Speculative::is()`: a prefetch or prerender is not a visit, and it doesn't count as a page either.
2. A flow page (`$flow`), or any path in `NEVER`: `/status`, `/account/login|register|forgot|reset|verify`, `/checkout`, `/n/confirm`, `/vote/verify`, `/admin`, `/judge`, `/org/login`, and anything under them.
3. A card has already been **shown** this visit (`$_SESSION['ag_popup']['shown']`).
4. The cookie notice is asking (`CookiePrefs::current()['ask']`).
5. The **first** page of the visit came from a search engine (`Referer` host contains google., bing.com, duckduckgo.com, search.yahoo., yandex., baidu.com or ecosia.org).

### 3.3 Seen means shown

The card is drawn **closed**. `popup-card.js` opens it and **only then** posts `/popup/seen`. So:

- someone who leaves the page before the delay is still owed the card;
- a browser with no JavaScript is never charged for a card it never saw (it still has the slim banner);
- members: `gates_popup_seen` (every device). Visitors: `$_SESSION['ag_popup']['seen']` (last 20 keys). There's no new cookie, so nothing new for `/cookies` to declare.

### 3.4 View model (what the partial draws)

```php
['kind' => 'staff|launch|target|moment|season|welcome', 'key' => '…',
 'style' => 'card|launch|sheet', 'tone' => 'green|gold',
 'eyebrow' => 'Announcement', 'title' => '…', 'paras' => ['…'],
 'cta' => ['label' => '…', 'href' => '…'] | null, 'dismiss' => 'Not now' | 'Thank you',
 'art' => [src, width, height] | null, 'alt' => '…',
 'meter' => ['label' => 'Votes counted', 'value' => 1000, 'of' => 1000] | null,
 'theme' => 'christmas', 'delay' => 2500 | 7000]
```

Every string is translated in the service (`Translator::t`) and printed escaped. Operator text is never printed as HTML.

---

## 4. The partial (markup contract)

```html
<dialog class="ag-popup ag-popup--{style} ag-popup--{tone} ag-popup--k-{kind}" data-ag-popup
        data-delay="2500" closedby="any" aria-labelledby="ag-popup-h" aria-describedby="ag-popup-d">
  <div class="ag-popup__card">
    [sheet]  <span class="ag-popup__grab">
    [launch] <div class="ag-popup__head"><img class="ag-popup__photo" alt="{staff's alt}"><span class="ag-popup__sheen">
    [else]   <div class="ag-popup__hero" aria-hidden="true">  arches svg · glow · ring (moment/target) · lights (season) · <img class="ag-popup__art" alt=""> · shadow
    <div class="ag-popup__panel">
      <p class="ag-popup__eyebrow">  <h2 class="ag-popup__h" id="ag-popup-h" tabindex="-1">  <div id="ag-popup-d"><p>…
      [target] <div class="ag-popup__meter" data-ag-popup-meter data-to="1000" style="--p:100%">…
      <form method="dialog" class="ag-popup__acts"> CTA link + "Not now"  |  one "Thank you" button
  <form method="dialog" class="ag-popup__x"><button class="ag-popup__close" aria-label="Close">
  <form hidden data-ag-popup-seen method="post" action="/popup/seen"> _token · key
</dialog>
<script defer nonce src="/assets/js/popup-card.js" data-nav="rerun">
```

- **The 3D art is decorative** (`alt=""`, the hero is `aria-hidden`). The words carry the message. The launch photo uses the alt text staff type in.
- **"Santa treatment"** (owner): the picture stands **behind** the panel's top edge (`bottom:-24px`, the panel at `z-index:2` with `margin-top:-24px`). It's large and rises out of the card, not stuck on top of it.
- A greeting has **no fake link**: if the holiday theme has no link, it gets one tonal "Thank you" that closes it.

---

## 5. Visual and motion spec (from the "Anatomy & motion" board)

### 5.1 Sizes

| | Phone (<600) | Tablet | Desktop (≥1024) |
|---|---|---|---|
| Card width | 342 (390 minus gutters) | 342 | **372** |
| Card offset from centre | `margin-top:52px` | 52 | **76** |
| Card radius | 28 | 28 | 28 |
| Hero height | 176 | 176 | 176 |
| Panel | `margin-top:-24`, radius `24 24 27 27`, padding `22 22 18` | same | same |
| Launch width | full width minus gutters, header 200 | 480, header 272 | 480, header 272 |
| Sheet | full width, bottom, radius `32 32 0 0`, hero 204, grabber 40×5 | centred card | centred card |
| Close | 44 px ring **under** the card (card); inside the top-right corner (launch, sheet) | | |

**Picture widths (`--art-w`):** megaphone 272, trophy 198, thumbs-up 204, Santa 330, target 172.

### 5.2 Type (TypeScaleTest, MonoAndCaseTest)

| Element | Token | Weight | Notes |
|---|---|---|---|
| Eyebrow | `--ag-fs-12` | 700 | **Sentence case**. The canvas shows it in capitals at 11 px; the house rules forbid capitals and sizes below the ladder. Colour is the tone's ink (`green-deep` or `gold-ink`). |
| Headline | `--ag-fs-24` (launch `--ag-fs-28`; launch on a phone `--ag-fs-24`) | 700 | `--ag-font-display` (Playfair) |
| Body | `--ag-fs-15` | 400 | `ink-2`, line height 1.55 |
| Count (sheet) | `--ag-fs-20` on `--ag-fs-14` | 700 | tabular figures |
| Buttons | `--ag-fs-16` (CTA, 52 px pill) · `--ag-fs-15` ("Not now", 44 px) | 600–700 | |

No `clamp()`, `vw` or container units. No capitals. No monospace.

### 5.3 Colour (AccentTest, ColourBudgetTest)

Tokens only. **Two families at most per card:** the tone's wash in the hero (`green-wash` or `gold-wash`) plus the green primary button. `live` (red) is **not** used on the pop-ups. Shadows and veils use `color-mix()` on `--ag-ink` and `--ag-ground`, so dark and sepia modes work without extra rules.

| Part | Value |
|---|---|
| Veil (card, launch) | `color-mix(in srgb, var(--ag-ground) 62%, transparent)` + `backdrop-filter: blur(10px) saturate(1.2)` (the page behind is blurred; text in the card never is) |
| Veil (sheet) | `color-mix(in srgb, var(--ag-ink) 48%, transparent)` + `blur(4px)` |
| Hero | wash → half wash → surface, top to bottom; gate arches in the tone's ink at 22% |
| Glow | radial, the tone's glow (`green-light` or `gold`) at 38% |
| Card shadow | three layers of ink at 8%, 12% and 22% |

### 5.4 Motion

| Beat | Delay | Duration | Easing |
|---|---|---|---|
| Veil fades in | 0 | 280 | ease |
| Card rises (28 px, scale .94 → 1) | 60 | 560 | spring `cubic-bezier(.2,.9,.3,1)` |
| Picture rises (26 px, .86 → 1) | 200 | 700 | spring |
| Glow fades in, then breathes (scale 1 → 1.08) | 240 | 600, then 4 s loop | ease-in-out |
| Eyebrow / headline / body / actions rise 10 px | 320 / 370 / 420 / 480 | 420 each | spring |
| Close fades in | 600 | 300 | ease |
| **One beat per kind** | megaphone "shout" wiggle at 1000 (once) · trophy ring burst at 700 (once), then float · thumbs-up wave at 1000 (once) · Santa bob, the wire draws on, the bulbs come on in turn and twinkle · target drops in, **jolts on the hit at 980** with the gold ring burst | | |
| CTA arrow nudges | 1300 | 700 × 2 | ease-in-out |
| Sheet slides up (phones) | 0 | 620 | spring |
| Count-up 0 → target, bar fills green → leaf → gold, shine | 600 | 900 | ease-out cubic |
| **Exit** | | card to 96% and 8 px down in **180**, then the veil fades in **200** (JS closes at 360 ms) | ease-in |
| **Reduced motion** (`prefers-reduced-motion` or `html.ag-rm`) | | veil and card fade only, 200 ms. Nothing moves; the count shows the final figure | |

**Nothing on text is ever blurred**, following the owner's Love Exchange note. Text only rises and fades.

---

## 6. Tests

`tests/Unit/PopupCardTest.php`:

1. `a_visitor_gets_the_seasons_greeting_without_a_stand_in_name`: key `schristmas2026`, title "Merry Christmas", no CTA, "Thank you", Santa.
2. `one_card_a_visit_in_the_fixed_order_and_drawn_is_not_spent`: staff beats season. Drawn twice is fine; once seen, nothing else that visit; the next visit gets the season card.
3. `the_first_page_of_a_visit_waits_longer`: 7000, then 2500.
4. `never_over_a_task_a_prefetch_or_the_page_a_search_sent_you_to`: `/status`, sign-in, register, checkout, admin, a flow, a prefetch, a first page from Google (the second page is allowed). `fromSearch()` detects DuckDuckGo and not the site itself.
5. `welcome_back_every_seven_days_never_to_a_new_account_and_on_every_device`: "Good afternoon, Adaeze". Not again on another device within the week; back after 8 days; never for a 2-day-old account.
6. `a_members_season_card_is_remembered_across_sessions`: row in `gates_popup_seen`; not shown again in a new session.
7. `only_a_well_formed_key_is_believed`: rejects `''`, `welcome2`, SQL-ish input, long input, capitals, `../etc`; accepts every real format.
8. `the_card_is_a_real_dialog_closed_until_its_script_opens_it`: `<dialog … data-ag-popup>` without `open`, `aria-labelledby`, headline `tabindex="-1"`, escaped body, `method="dialog"`, `/popup/seen`, the script, and no leftover `ag-annc`.

`SiteNoticeTest::test_the_pop_up_card_is_drawn_once_and_never_for_a_page_fetched_ahead` has been rewritten to the new behaviour.

**Guard tests that apply:** `SiteNavTest` (the script is `rerun` with no page-wide listener, interval or top-level `const`/`let`), `TypeScaleTest`, `MonoAndCaseTest`, `AccentTest`, `ColourBudgetTest`, `TwigBlockScopeTest`.

**Local results:** see §9.

---

## 7. QA checklist (in a browser)

- [ ] Cookies chosen, signed out, in the Christmas window: Santa appears about 7 s after the first page and 2.5 s after later pages. It doesn't appear again after closing.
- [ ] Staff pop-up on, no image: megaphone card. Add an image and alt text: wide launch card with the image as header.
- [ ] Signed-in member, account more than 7 days old: "Good morning/afternoon/evening, {first name}". Not again within 7 days on another device.
- [ ] Nominee who has just been shortlisted: trophy and "Shortlisted, {first}!" leading to their nomination page.
- [ ] Nominee past the vote target: on a phone, a bottom sheet; the count runs to the target; the bar fills.
- [ ] Keyboard: Tab stays inside the card. Esc closes it with the animation. Focus returns to where it was.
- [ ] Screen reader (VoiceOver/TalkBack/NVDA): the headline is read first, then the body.
- [ ] Tap on the veil closes it (Chrome via `closedby`, Safari and Firefox via the fallback).
- [ ] Reduced motion: fade only. Dark mode: all colours follow the tokens.
- [ ] Not on `/vote/…` ballots, `/checkout`, sign-in, `/status`, Love Exchange, or over the cookie notice.
- [ ] Hover a link (prefetch): no card is spent.
- [ ] Arriving from a Google result: no card on that page.

---

## 8. Follow-ups, decided or to decide

1. **Owner:** confirm a true modal over the 17 Nov non-modal card (§1).
2. **Pictures for the other holidays:** only Christmas has 3D art (Santa). The others show the hero alone until art exists. Add an entry per slug in `PopupCard::season()` when it does.
3. **Target "Share the news"** links to the nominee's own page (`NomineeDetails::href`), where the share card already lives. A direct share sheet (`navigator.share`) could be added later.
4. **Welcome back's link** goes to `/discover`. Change it if the owner prefers Home or the open awards.
5. **Analytics:** no events are sent. If wanted, count `opened`, `cta` and `dismissed` per kind server-side from `/popup/seen` plus a `reason`.

---

## 9. Local verification

- `PopupCardTest` + `SiteNoticeTest` + the guard tests (`SiteNav`, `TypeScale`, `MonoAndCase`, `Accent`, `ColourBudget`, `TwigBlockScope`, `PublicIa`, `SiteHeader`): **all pass** (103–139 tests depending on the filter).
- **Full suite: 8,229 tests.** The only failures are the 8 `PasskeyTest` cases, which fail in this PHP 8.3 sandbox (production runs 8.4) and are unrelated. The full run also caught an order dependence in the two render tests: the layout's `request_path` comes from `$_SERVER['REQUEST_URI']`, which an earlier test had left on a sign-in path where the card rightly never shows. Both tests now set and clear `REQUEST_URI`. Fixed and re-run.
- **In the real app** (`php -S`, homepage, cookies chosen), each kind was rendered with the container's own Twig and opened by `popup-card.js`. Each card opened with focus on the headline (`#ag-popup-h`). Screenshots are in `shots/` (phone: staff, moment, season, welcome, target sheet, launch; desktop: welcome, launch, staff, target).
- The build is what found the **`ag-pop` name clash** with the header popovers (§2.4).

## 10. Apply order

This patch goes **on top of** the Love Exchange patch, because both touch `templates/partials/site-notice.twig` and `src/routes.php`:

```bash
git apply love-exchange.patch && git apply popup-cards.patch
```

Both were checked to apply cleanly in that order to the base branch (`204ad1e0`).
