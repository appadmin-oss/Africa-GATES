# Love Exchange — handoff for Claude Code

**Page:** `/love-exchange` · **Date:** 27 Nov 2026 · **Base:** `claude/ai-assistance-judges-features-1ka4oz` at `204ad1e0`
**Status:** built, rendered in the real app at 1440 px and 390 px, guard tests green. Not pushed. Apply it, run the suite, then commit.

---

## 0. The brief: what Love Exchange is

Love Exchange is a part of Africa GATES where neighbours **give what they have and receive what they need**. It's built on one idea, *love is meant to circulate*. It is **not a money page**: a gift can be an hour, a skill, a uniform, a visit, a word of courage or a shared pot. Money is one gift among many. When someone needs money, it always goes through a Love Station and is always receipted.

How it works is four beats, shown on the page as four giant words:

1. **Ask.** Someone says what they need, privately. Only their Love Station sees their name.
2. **Check.** A coordinator who lives nearby meets them and checks the need in person. Larger requests get a second check.
3. **Give.** A neighbour gives what fits. The hand-over happens at the station, never at anyone's door.
4. **Thank.** The person who asked says it arrived. Only their thank-you closes the need, and the next loop begins.

**Pilot:** Alimosho, Lagos, with seven Love Stations (Ayobo, Ijaiye, Egbeda, Mosan, Idimu, Igando, Ikotun). Coordinators are named when the pilot opens.

**Ways in:** I give · I need help · I volunteer · I exchange (coming soon). People are also invited to pass it on: invite one person and see every thank-you that follows.

**Promises shown on the page:**

- Names stay private. The public sees an area and a need, never a name or address.
- Every need is checked in person.
- Hand-overs are safe, at the station.
- Money, when given, is receipted.
- A need is closed only by the person who asked.

---

## 1. What to insert (six files plus the two handoff docs)

| Path | Status | What it is |
|---|---|---|
| `templates/pages/love-exchange.twig` | **new** | The page. It extends `layout/shell.twig`, so the header, brand app bar, site notices, footer, tab bar and Gee all come from the shell. |
| `public/assets/css/components/love-exchange.css` | **new** | The page's only stylesheet. CSS only, with no script. |
| `public/assets/img/love-exchange/rosebush.webp` | **new** (125 KB, 1600×1000) | The rose-bush texture that fills the word "love." in the closing section. It's an illustration drawn for this page, not a photo. |
| `public/assets/img/love-exchange/street-love.webp`, `street-banner.webp`, `street-team.webp` | **new** (85 KB, 36 KB, 95 KB; 4:5) | The #LoveInAlimosho street-campaign photos in section 6b, supplied by the owner on 28 Nov 2026. Resized to 900 px wide max, WebP at quality 80. |
| `src/routes.php` | **modified** (+11 lines) | `GET /love-exchange`, inserted in the public group just above `/legal`. |
| `templates/partials/site-notice.twig` | **modified** (+5 lines) | A page may set `{% set own_announcement = true %}`. The operator's announcement banner then steps aside on that page, so a reader never sees two announcements stacked (owner). Planned-work notices are unaffected. Love Exchange sets it, because its pilot row is the page's announcement. |
| `templates/partials/site-footer.twig` | **modified** (+1 line) | "Love Exchange" in the footer's **Initiative** column, after Volunteer. `PublicIaTest` requires every public page to be linked from a template. Initiative is used rather than Explore because Awards and Explore mirror the header's two panels page for page (`SiteHeaderTest`). |
| `docs/handoff/PHASE-LOVE-EXCHANGE.md` | **new** | This document. |

It also uses three existing images (no change needed): `assets/img/honour/nurse-480.webp`, `teacher-480.webp`/`teacher-960.webp` and `young-leader-960.webp`.

### Fastest path

```bash
git checkout -b love-exchange
git apply --whitespace=nowarn love-exchange.patch     # from the handoff package; binary-safe
mv .env /tmp/env.bak; rm -f var/data/.gates-maintenance.lock var/data/.maintenance_tick
./vendor/bin/phpunit --no-coverage
mv /tmp/env.bak .env
php -S 127.0.0.1:8000 -t public    # open /love-exchange at 390 and 1440
```

If you'd rather copy files than apply the patch, the package's `files/` folder mirrors repo paths 1:1. Then add the route block from §1.1 by hand.

### 1.1 The route (exact block)

Place it inside the same `$g` group as `/legal`, immediately before the `/legal` comment block:

```php
        // Love Exchange: give what you have, receive what you need. A need is checked at a
        // Love Station near the person and closed only by their thank-you. Pilot: Alimosho,
        // Lagos. The page is static content until the stations go live (no reads, no forms).
        $g->get('/love-exchange', function($req,$res) use ($tv){
            return $tv($req)->render($res, 'pages/love-exchange.twig', [
                'page_title' => 'Love Exchange — Africa GATES',
                'meta_description' => 'Give what you have. Receive what you need. Every need is checked by a Love Station near the person, starting in Alimosho, Lagos.',
                'gates_page' => 'love-exchange',
            ]);
        });
```

**Do not commit** the local-only changes from the machine that built this: `public/index.php` (a PHP-version guard lowered to run on 8.3) and `.env`. Neither is in the patch.

---

## 2. Page anatomy (top to bottom)

All copy goes through `|trans`. Class prefix: `lx-`.

| # | Section | Background (token) | What's in it | Motion |
|---|---|---|---|---|
| — | Shell chrome | — | Site header (desktop); **brand app bar** on phones (`app_bar: {variant:'root', brand:true}`), the same logo · search · avatar bar Home uses, with no large-title row; site notices from `Services\SiteNotice`; footer; tab bar; Gee | Shell's own |
| 0 | Pilot notice `.lx-notices` | `gold-wash-2` | The site's own `ag-notice ag-notice--announce` row: megaphone · "Love Exchange opens first in Alimosho, Lagos · Seven Love Stations, Ayobo to Idimu" · "Find a station →" (anchors to `#lx-stations`). **Not dismissible** (it's page content, not the operator's banner). **It's the only announcement on the page**: `own_announcement` hides the operator's banner here. | **Phones (<600): one line, the sentence runs as a marquee** (18 s loop, faded edges). The text is doubled for the loop, and the second copy is `aria-hidden`. Tablet and desktop: static. |
| 1 | Hero `.lx-hero` | `gold-wash-2` | `<h1>` "Love [photo in a **heart**] is meant / to [photo in a **flower**] *circulate.*" (circulate in green). Lead: "Give what you have. Receive what you need." Buttons: **I want to give** (green) · **I need help** (outline). Decorative flower + clover shapes and four sparks. | The rows rise in, the inline photos pop in and slowly zoom, the shapes spin, the sparks twinkle |
| 2 | Steps `.lx-steps` | Ask `gold` · Check `green-deep` (gold word) · Give `green-light` · Thank `gold-wash-2` (`live` word + beating heart) | Four giant words, each its own colour block with one line beside or under it. **No numbers** (owner). | **The blocks stick and the next slides up over it** (`position:sticky`, with `top` = minus the curve height, so a stuck block's curved top tucks off-screen and never shows the ground in its corners) |
| 3 | "Most love was never money." `.lx-sec--mint` | `green-wash` | An oversized **heart-masked photo** (teacher). Gift chips: An hour · A skill · A uniform · A visit · A word of courage · A shared pot. The line "Money can be a gift too…". | The heart mask opens and the photo zooms out on scroll; the chips bob (on phones the chips sit in a row under the heart instead) |
| 4 | Love Stations `#lx-stations` | `green-deep` | Heading, copy, three facts. A volunteer photo in a **flower** mask, ringed by the seven station chips (Ikotun's dot is a red heart). | The chips bob, the sunny shape drifts |
| 5 | Four ways in `#lx-ways` | `gold-wash-2` | Cards: I give (`gold`, red heart icon) · I need help (`surface`) · I volunteer (`green-light`) · I exchange (`green`, "Coming soon"). Each has a spinning Material-style shape in its corner. | Lift and tilt on hover |
| 6 | Promises `.lx-sec--leaf` | `green-light` | Four white cards: names private · checked · safe hand-overs · closed only by them | Come into focus on scroll |
| 6b | From the street `.lx-sec--mint` + `.lx-street` *(added 28 Nov 2026)* | `green-wash` | "It started on these streets." / "Before there was a page, there was #LoveInAlimosho." Three real photos of the #LoveInAlimosho street campaign (`street-love.webp`, `street-banner.webp`, `street-team.webp`, 4:5, rounded 24) with **subtle captions** (`fs-13`, `soft`). Plain photographs: no masks or shapes over faces. Every image has a full `alt`. | Phones and tablets: a swipe row with scroll-snap that peeks the next photo. Desktop: three across, the middle one 64 px lower. Each rises in on scroll. |
| 7 | Pass it on `.lx-sec--white` | `surface` | Beating red heart, "Pass it on.", one line, Invite on WhatsApp · Copy your link | — |
| 8 | Close `.lx-sec--end` | `gold` | "Transcend into **love.**" — the word *love.* is **filled with the rose-bush texture** (`background-clip:text`). Buttons: I want to give · I need help (white). Flower shape, big red heart, sparks. | The rose texture pans on scroll. The footer meets this block **with no gap** (`.ag-main:has(.lx) > .ag-foot{margin-top:0}`). |

**Every section after the hero** has a curved top (`border-radius:50% 50% 0 0 / R R 0 0`, with a negative top margin of R), so each colour rises over the one before. R is 36 px on phones, 100 px on tablets and 130 px on desktop. Where the browser has view timelines, the curve starts deeper and flattens as the block enters.

**Shapes.** Material-style flower, clover, cookie, sunny, burst and heart. They're used as CSS masks (`.lx-m-*`) on photos and icon tiles, and as inline SVG decorations (`lx-shape`, coloured by `color`). The paths are computed once (see §6) and stored as data, with no colour in them.

---

## 3. House rules this build already meets

- **Colour (CLAUDE.md "A bare hex is not a colour"):**
  - The stylesheet and template have **zero** colour literals. Everything is a `var(--ag-…)` token from `Support\Accent`, and translucency is `color-mix()`.
  - The page declares `{% set colour_tier = '2' %}` and paints exactly **two families as fields: green and gold** (`AccentTest` "no screen wears more than two families", `ColourBudgetTest` tier 2).
  - **Red (`--ag-live`) appears only as hearts and sparks, drawn with `color` / `fill="currentColor"`**. That's the token's documented use ("live dot, hearts"), and it's never a background or fill area. Keep it that way: making a heart a `background:var(--ag-live)` area turns it into a third family and fails the build.
- **Type (CLAUDE.md "Type is the handoff's"):**
  - Display sizes are fixed per breakpoint from the `--ag-fs-*` tokens: hero 52 → 72 → 128 px, step words 96 → 128 → 15rem, section heads 40 → 64 → 72, close 64 → 96 → 11rem.
  - Small text is on the ladder.
  - There's no `clamp()`, no `vw`/`vh`/`cq*` units, no capitals and no monospace.
- **No script.** The page is CSS only, so `SiteNavTest` has nothing to hold and site-nav can swap it freely.
- **Twig scope:** every `set` (shapes `SH`, icons `I`, `HEART24`, `SPARK`) is at template scope, not inside a block (`TwigBlockScopeTest`).
- **Accessibility:**
  - There's one `<h1>`, and each section is a `<section aria-labelledby>`.
  - Decorative shapes, sparks and inline photos in the headline are `aria-hidden`/`alt=""`; the content photos have real `alt` text.
  - Lists are `<ul role="list">`.
  - The doubled marquee copy is `aria-hidden`.
  - **All motion stops under `prefers-reduced-motion: reduce`**, and scroll-linked effects run only under `@supports (animation-timeline: view())`, so the page reads complete without them.
- **Sticky inside the shell:** the scroller is `.ag-main`. `.lx` uses `overflow-x:clip`, not `hidden`, so the steps can stick.

**Verified on the build machine:**

```text
phpunit --filter '(AccentTest|ColourBudgetTest|ColourLiteralTest|ColourIsNeverAloneTest|TypeScaleTest|
         MonoAndCaseTest|TwigBlockScopeTest|DeadTokenTest|SiteNavTest|LayoutSweepTest|ShellLayoutTest|
         PointerStatesTest|ScreenReaderFixesTest|SpeedAuditTest)'
OK (109 tests, 2863 assertions)
```

The guards were also **proven to see this file**: I planted a hex, a 10 px size, `uppercase` and an `info` field in the stylesheet, and `ColourLiteralTest`, `TypeScaleTest`, `MonoAndCaseTest` and `ColourBudgetTest` each named the break. The plant was then removed. Full suite, with this change applied: **8221 tests, 8 failures, all in `PasskeyTest`** (enrolment fixtures, "That device could not be registered"). They touch no file this change does. They showed up in the PHP 8.3 sandbox this was built in (the repo targets 8.4). I couldn't rerun them on a clean checkout there, so **confirm they pass on your PHP 8.4 environment**. `PublicIaTest` failed until the footer link was added; it's green now.

---

## 4. QA checklist (run after applying)

1. `/love-exchange` returns 200. The browser tab title is "Love Exchange — Africa GATES".
2. **Phone, 390 px:**
   - The brand bar shows logo · search · avatar, with no large "Love Exchange" title row.
   - The pilot notice is **one line** and its text scrolls as a marquee; "Find a station" and the arrow stay fixed beside it.
   - The hero is left-aligned in four lines, "Love ♥ / is meant / to ✿ / circulate.", with the buttons side by side.
   - Ask/Check/Give/Thank stack and slide over each other as you scroll.
   - The heart section shows its chips in a row under the heart.
   - The tab bar sits at the bottom and Gee sits above it.
3. **Desktop, 1440 px:**
   - The hero is centred on two lines with the heart and flower photos inside the words.
   - The giant step words sit left with their line on the right.
   - The gift chips float around the big heart.
   - Seven station chips ring the flower photo.
   - The four door cards are in one row.
4. There's no strip between the gold closing block and the footer.
5. With OS "reduce motion" on, nothing moves: no marquee, no spinning, no bobbing, no sliding.
6. Dark mode and the sepia theme: colours follow the tokens and nothing is typed. Check that the text on `green-deep` and `gold` stays legible in each theme.
7. Display & reading at 150%: the headline grows (rem) and nothing overlaps; the gift chips may wrap.
8. Keyboard: tab order is notice link → hero buttons → door cards → pass-it-on buttons → close buttons, with a visible focus ring on each (the shell's).

---

## 5. Placeholders and follow-ups (decide before launch)

| Item | Now | Needs |
|---|---|---|
| Door links (I give / I need help / I volunteer / I exchange) | `href="#"` | Real routes when the flows exist. "I exchange" stays "Coming soon". |
| "Invite on WhatsApp" / "Copy your link" | `href="#"` | `https://wa.me/?text=…` with the person's Love Chain link; Copy needs a small script (mark it `data-nav="rerun"` and bind through `agPage`). |
| Hero buttons | Anchor to `#lx-ways` | Fine as is, or point at the give and ask flows. |
| Photos | The honour illustration set | Real pilot photos, with consent, once stations open. |
| Station coordinators | "named when the pilot opens" | Names and photos per station. |
| Navigation | Linked from the footer's Initiative column only | If the owner wants it in the header's Explore panel, add it to `MenuShortcuts`' group and to all three surfaces (header, menu sheet, footer Explore) together. `SiteHeaderTest` holds them equal. |
| Marquee | Only this page's notice marquees on phones | **Optional site-wide:** to make every operator announcement marquee on phones too, port the `.lx-mq` rules into `components/notice.css` and wrap `n.text` in `partials/site-notice.twig` the same way (doubled text, second copy `aria-hidden`). That's a shared-chrome change, so get the owner's yes first. |
| Translations | English via `|trans` | Add the strings to `resources/lang/*.php` (the copy deck is in §7). |
| Colour tier | `colour_tier = '2'` | Confirm with the owner: the page asks for something (give or ask), so it's transactional. |

---

## 6. How the shapes were made (if one ever needs regenerating)

The masks and decorations are polar curves on a 100×100 box, centre (50, 50), R = 48, with 120 samples each:

- cookie: `r = R(1 + 0.06·cos 12θ)/1.06`
- flower: `r = R(0.70 + 0.30·|cos 4θ|^0.55)`
- clover: `r = R(0.58 + 0.42·|cos(2θ + π/2)|^0.75)`
- sunny: `r = R(0.91 + 0.09·cos 8θ)`
- burst: `r = R(0.87 + 0.13·cos 10θ)`
- heart: `M50 92C22 74 3 56 3 33C3 16 15 5 30 5C40 5 46.5 11 50 18C53.5 11 60 5 70 5C85 5 97 16 97 33C97 56 78 74 50 92Z`
- spark (24×24): `M12 0C13 7 17 11 24 12C17 13 13 17 12 24C11 17 7 13 0 12C7 11 11 7 12 0Z`

The generator script is in the package (`tools/gen-love-exchange.py`). It writes both files, so a change to a shape or a rule can be regenerated instead of hand-edited.

---

## 7. Copy deck (every string on the page)

| Where | English |
|---|---|
| Notice | Love Exchange opens first in Alimosho, Lagos · Seven Love Stations, Ayobo to Idimu — **Find a station** |
| H1 | Love · is meant · to · circulate. |
| Lead | Give what you have. Receive what you need. |
| Buttons | I want to give · I need help |
| Ask. | Say what you need, privately. Only your Love Station sees your name. |
| Check. | A coordinator who lives nearby meets you and checks it in person. |
| Give. | A neighbour gives what fits: time, a skill or something they have. |
| Thank. | You say it arrived. Your thank-you closes the loop, and the next one begins. |
| H2 | Most love was never money. |
| Sub | Here every gift counts the same. An hour of your time weighs as much as a bag of rice. |
| Chips | An hour · A skill · A uniform · A visit · A word of courage · A shared pot |
| Money line | **Money can be a gift too**, when it is what someone needs. It always goes through a Love Station and is always receipted. |
| H2 | Checked by people who live there. |
| Sub | Seven Love Stations across Alimosho. A coordinator at each one meets the person, checks the need and sees the help handed over. |
| Facts | Two people — check larger requests · Hand-overs — happen at the station · Coordinators — named when the pilot opens |
| Stations | Ayobo · Ijaiye · Egbeda · Mosan · Idimu · Igando · Ikotun |
| H2 | Give what you have. Receive what you need. |
| Doors | I give — Time, a skill or something you own, for a need already checked. — See what's needed → · I need help — Ask privately. We tell you what to bring before you start. — Start a request → · I volunteer — Check needs and see help handed over at a station near you. — Join a station → · I exchange (Coming soon) — Trade what you have for what you need. — Tell me when it opens → |
| H2 | Every gift lands. Every name stays private. |
| Promises | Names stay private — Others see an area and a need. Never a name, never an address. · Every need is checked — In person at a Love Station, with a second check for larger needs. · Safe hand-overs — Gifts change hands at the station, not at anyone's door. Money, when given, is receipted. · Closed only by them — A need is met when the person who asked says so, and nobody else. |
| H2 | Pass it on. — Invite one person. Every thank-you they lead to comes back to you. — Invite on WhatsApp · Copy your link |
| Close | Transcend into love. — Give what you have. Receive what you need. — I want to give · I need help |
| Alt text | A teacher helps two pupils with their schoolwork. · A smiling young volunteer holding a clipboard. |

---

**Added 28 Nov 2026, section 6b (From the street):** "It started on these streets." · "Before there was a page, there was #LoveInAlimosho." · Captions: "Provoke Someone To Love Today, by the roadside." · "#LoveInAlimosho, across the road." · "The first volunteers, Alimosho."

**Scroll fix, 28 Nov 2026.** Three scroll effects never played on the site: the hero shapes' parallax, the big heart's photo zoom, and (on phones) the street photos' reveal. The cause was `overflow:hidden` on `.lx-hero`, `.lx-bigheart__m` and `.lx-cloud__m`. A box with `overflow:hidden` is a scroll container, so a `view()` timeline inside it measured that box, which never scrolls, instead of `.ag-main`. Those boxes now use `overflow:clip`, which clips the same way but is not a scroll container. The street row, which scrolls sideways on phones, now reveals as one block. Checked with `document.getAnimations()`: every view timeline on the page now resolves to `.ag-main`. **Rule: never use `overflow:hidden` on a box that holds a scroll effect; use `clip`.**

## 8. Design decisions, and why (so nobody undoes them by accident)

- **The energy of colour blocks, the shapes of Africa GATES.** The owner wanted the life of full-bleed, rising colour blocks and big type, but *owned* by Africa GATES, not copied. So there are no outlined sticker pills, no borrowed flower and star badges, and no floating checkout card. The hero sets real moments **inside the words**, and the decoration is Material-style shapes in the house palette.
- **Not about money.** There are no amounts, no naira figure and no "every naira tracked". Gifts are time, skills, things and presence, and money is mentioned once, as receipted.
- **Steps have no numbers** and **stack over each other** (owner, twice).
- **The words are sharp on arrival.** An earlier blur-in made the steps blurry before they were legible (owner: "blurs without being visible first"), so the step words have no entrance effect.
- **"love." is filled with a rose bush** (owner). The current texture is an illustration; swap in a real rose-bush photo at the same path if one is supplied, at 1600×1000 or wider.
- **A little red, on hearts only.** This is the owner's ask, and it's also what keeps the colour guards green.
- **The phone bar is the brand bar** (owner disliked the large-title bar on this page).
- **The pilot notice marquees on phones** (owner: the announcement "does not wrap, it becomes a marquee").
- **No gap above the footer** (owner, twice).
