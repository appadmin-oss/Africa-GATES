# Love Exchange — mobile handoff (phone, under 600 px)

**Page:** `/love-exchange` · **Date:** 27 Nov 2026 · **Companion to:** `docs/handoff/PHASE-LOVE-EXCHANGE.md`
**Status:** built and rendered in the real app at 390 × 844 (2× density, touch). Every value below is measured from that render.

---

## 0. What to insert for mobile

**Nothing extra.** The page is written phone-first: the phone layout *is* the base stylesheet, and tablet (≥600) and desktop (≥1024) are `@media (min-width…)` layers on top. If `love-exchange.patch` from the main handoff is applied, the phone experience is already in. These are its files:

| Path | Phone role |
|---|---|
| `templates/pages/love-exchange.twig` | Same markup on every width. The only phone-only element is `<br class="lx-br">`, which breaks the headline into four lines on phones and is hidden from 600 px up. |
| `public/assets/css/components/love-exchange.css` | The rules before the first `@media (min-width:600px)` are the phone layout. The `@media (max-width:599px)` block is the announcement marquee. |
| `templates/partials/site-notice.twig` | Lets a page that carries its own announcement hide the operator's banner on itself (`own_announcement`). This is what keeps the phone's first screen to **one** announcement. |
| `src/routes.php`, `templates/partials/site-footer.twig`, `public/assets/img/love-exchange/rosebush.webp` | As in the main handoff. |

> **Do not port `.lx-phone`.** The design canvas has a phone board that forces phone chrome with a `.lx-phone` class, because the canvas can draw a 390 px board inside a desktop-width viewport. That class exists only in the canvas. In the app, the shell's own media queries do this job: `.ag-head` hides under 600 px, and `.ag-appbar` and `.ag-tabbar` show.

---

## 1. Phone chrome (all from the shell — set by the page, built by the platform)

| Element | What the phone shows | Where it comes from |
|---|---|---|
| Top bar | **Brand bar**: Africa GATES logo · search · avatar (Quick settings). **No large "Love Exchange" title row.** | `{% set app_bar = {variant:'root', title:'Love Exchange'|trans, brand:true} %}` → `partials/app-bar.twig` (same as Home) |
| Desktop header | Hidden | Shell CSS: `@media (max-width:599px){.ag-head{display:none}}` |
| Site announcements | **Not on this page.** The page sets `own_announcement = true`, and the operator's banner steps aside so there is **only ever one announcement** (owner). Planned-work notices still show. | `partials/site-notice.twig` (a two-line filter, see the main handoff §1) |
| Page announcement | **One line that scrolls as a marquee** (see §3.0) | This page |
| Bottom tab bar | Home · Discover · Nominate · Pulse · Menu, fixed to the bottom | `partials/tab-bar.twig` |
| Ask Gee | The round "G" button above the tab bar | `partials/gee.twig` |
| Footer | The collapsible phone footer, **flush against the last gold block (0 px gap)** | `partials/site-footer.twig` + `.ag-main:has(.lx) > .ag-foot{margin-top:0}` |

Measured: `.ag-head` `display:none` · `.ag-appbar` `block` · `.ag-tabbar` `grid` · `.ag-main` scroll width **390** (no sideways scroll).

---

## 2. Rhythm on a phone

- **Side gutter:** 20 px (`.lx-in`).
- **Colour blocks:** every section after the hero has a **36 px curved top** (`border-radius: 50% 50% 0 0 / 36px 36px 0 0`) and overlaps the block above by 36 px (`margin-top:-36px`). Padding is 76 px top and 96 px bottom.
- **Display type:** fixed sizes from the `--ag-fs-*` tokens. Small text sits on the ladder. There's no `clamp()`, no viewport units and no capitals.
- **Alignment:** **everything is left-aligned on a phone**: the hero, section heads, "Pass it on" and the close. Centring starts at 600 px.
- **Touch targets:** buttons are 56 px tall; cards, chips and links clear 44 px.

Measured section positions (390 px), as `top` / `height` in px inside the scroller:

| Section | Top | Height |
|---|---|---|
| Page announcement | 53 | 78 |
| Hero | 131 | 498 |
| Steps (four blocks) | 593 | 1212 |
| Most love was never money | 1769 | 936 |
| Love Stations | 2669 | 976 |
| Four ways in | 3609 | 1222 |
| Promises | 4795 | 820 |
| Pass it on | 5579 | 511 |
| Close | 6054 | 430 |

---

## 3. Section by section (phone values)

Screenshots referred to are in `screenshots/mobile/` in the handoff package.

### 3.0 Page announcement · `01-first-screen.png`
- It uses the site's own row (`ag-notice ag-notice--announce`): megaphone mark · sentence · **"Find a station →"** (anchor `#lx-stations`).
- **On a phone it never wraps**: `.lx-notice__row` is `flex-wrap:nowrap`.
- The sentence scrolls right to left on an **18 s linear loop**, and its edges fade through a 6 % mask.
- The text is doubled for a seamless loop (48 px between the copies); the second copy is `aria-hidden="true"`.
- The CTA never shrinks (`flex:none; white-space:nowrap`).
- Reduced motion: the sentence stays still and is clipped at the edge.

### 3.1 Hero · `01-first-screen.png`
- **Headline:** Playfair 700, **52 px** (`--ag-fs-52`), line-height 1, left-aligned, four lines:
  - **Love** [photo in a heart]
  - **is meant**
  - **to** [photo in a flower]
  - ***circulate.*** in `--ag-green`
- **Inline photos:**
  - The heart is 1.5 em × 1.1 em (78 × 57 px), `nurse-480.webp`.
  - The flower is 1.15 em square (60 px), `teacher-480.webp`.
  - Both pop in (0.35 s and 0.55 s delays) and zoom slowly (18 s).
- **Lead:** "Give what you have. Receive what you need." 17 px, `--ag-ink-2`, 22 px above.
- **Buttons:** side by side, **equal width** (`flex:1 1 0`), 56 px tall, 12 px gap. *I want to give* is green; *I need help* is an outline.
- **Decoration:** one gold flower, 64 px, cropped at the top-right edge. The clover and sparkles are hidden on phones (they appear from 600 px).
- 36 px top and 110 px bottom padding; the gold step block's curve rises into that bottom space.

### 3.2 The four steps · `02-steps.png`
- There are four full-width blocks, and **none of them has a number**:
  - **Ask.** on `gold`
  - **Check.** on `green-deep`, with the word in `gold`
  - **Give.** on `green-light`
  - **Thank.** on `gold-wash-2`, with the word in `live` and a beating heart
- **The word** is Playfair **96 px** (`--ag-fs-96`), line-height .86, no wrap. **The line** is 17 px, max 26 characters wide, sitting **under** the word.
- **They slide over each other:** each block is `position:sticky; top:-36px`. The 36 px curve tucks off the top while a block is stuck, so its corners never show the page behind. Each block is 76 px + content + 100 px tall.
- The words have **no entrance effect** (owner: they must be readable on arrival).

### 3.3 Most love was never money · `03-love-heart.png`
- **Head:** left-aligned, 40 px (`--ag-fs-40`), with a beating red heart; 17 px sub.
- **The heart photo** is **full column width**, aspect 1 : .94 (`teacher-960.webp`, cropped 50 % 35 %). Where the browser has view timelines, the heart mask opens from 22 % to 100 % and the photo settles from 1.5× to 1× as the section scrolls in (it may still be opening when the screenshot was taken).
- **The gift chips sit in a wrapping row under the heart**, not around it:
  - The six chips are An hour, A skill, A uniform, A visit, A word of courage and A shared pot.
  - Each is 40 px tall, 14 px text, with a 30 px shape-masked icon (alternating gold and green) and an 8 px gap.
  - The shapes, sparkles and chip bobbing are off on phones.
- **Money line** (16 px): "**Money can be a gift too**, when it is what someone needs…"

### 3.4 Love Stations · `04-stations.png`
- **Block:** `green-deep` with white text.
- **Head:** 40 px; the sub is 17 px in `green-edge`.
- **Facts:** three outlined pills that wrap (15 px with a 17 px bold title).
- **Photo:** the volunteer photo sits in a **flower mask** in a 1 : .9 box under the text.
- **Stations:** the seven station chips are 36 px tall with 13 px text. They're positioned around the flower and bob slowly. Ikotun's marker is a red heart.

### 3.5 Four ways in · `05-ways.png`
- The four cards **stack in one column** with a 16 px gap: min-height 210 px, radius 24 px, 24 px padding.
- **Title:** Playfair 30 px; the description is 16 px; the link is 15.5 px bold.
- **Cards in order:**
  - I give (`gold`, red heart icon)
  - I need help (`surface`)
  - I volunteer (`green-light`)
  - I exchange (`green`, "Coming soon" chip)
- Each card has a 64 px shape-masked icon tile and a spinning shape cropped at its bottom-right corner (40 % of the card width on phones).

### 3.6 Promises · `06-promises.png`
- **Block:** `green-light`; head 40 px.
- **Cards:** four white cards in one column, each a **44 px icon on the left** with the title and line to its right (`grid 44px / 1fr`). Padding is 18 px, radius 24 px; the title is 17 px and the line 15 px.

### 3.7 Pass it on · `07-pass-it-on.png`
- **Block:** `surface`; content is **left-aligned**.
- **Content:** a 56 px beating red heart, then "Pass it on." at 40 px, a 17 px line, then **Invite on WhatsApp** and **Copy your link**. The buttons wrap to two rows if they don't fit side by side.

### 3.8 Close · `08-close-and-footer.png`
- **Block:** `gold`, **left-aligned**, 110 px bottom padding.
- **"Transcend into love."**
  - Playfair **64 px** (`--ag-fs-64`), line-height .9, on two lines.
  - ***love.*** is filled with the rose bush (`background-clip:text`, image `assets/img/love-exchange/rosebush.webp`).
- **Below the headline:**
  - Sub, 17 px, `gold-ink`.
  - Buttons: green *I want to give* and white *I need help*.
- **Decoration:** sparkles only; the big flower and heart are hidden on phones.
- **The footer starts at the gold block's bottom edge** (measured gap: 0 px).

---

## 4. Motion on a phone

| Effect | Phone | Reduced motion |
|---|---|---|
| Headline rows rise, inline photos pop | Yes (time-based, once) | Off |
| Announcement marquee | Yes, 18 s loop | Off (static) |
| Steps slide over each other | Yes (`position:sticky`; no script) | **Stays**: stacking is layout, not animation |
| Curved tops flatten as blocks rise, content fades and slides up 40 px as it scrolls in (**no blur**, so text is never unreadable), shapes drift, heart opens, rose texture pans | Only where `animation-timeline: view()` exists (Chromium). Safari and Firefox show the finished state. | Off |
| Shapes spin, sparkles twinkle, hearts beat, station chips bob | Yes | Off |

Nothing on the page needs a script. On iOS, sticky works inside `.ag-main` because `.lx` uses `overflow-x:clip`, not `hidden`. Don't change that.

---

## 5. Device QA (do on real phones before launch)

1. **iPhone (Safari) and Android (Chrome), portrait 360–430 px:**
   - No sideways scroll.
   - Headline in four lines, the photos inside the words.
   - The buttons side by side and equal.
2. **Announcement:**
   - It's one line and scrolls.
   - "Find a station" jumps to the stations.
   - **It's the only announcement**: set an operator banner in `/admin/settings` and confirm it shows on Home but not here.
3. **Steps:** scroll slowly. Each block sticks and the next slides over it, with no cream showing in the top corners.
4. **Tab bar and Gee:**
   - The tab bar covers no buttons at the end of the page.
   - Gee sits above Menu.
   - The footer is reachable.
5. **Text sizes:** Display & reading at 125 % and 150%.
   - The headline still fits in four lines; "circulate." is about 210 px wide at 52 px.
   - The chips wrap.
6. **Rendering:**
   - Dark and sepia themes follow the tokens.
   - Check gold text on `green-deep` ("Check.").
7. **Reduce motion on:** nothing moves, and the marquee is static.
8. **Landscape phone (600–900 px wide):** the tablet layer takes over, with a centred hero and two-column cards. That's expected.

---

## 6. Copy that matters for phone line-breaks

- The headline breaks are fixed by `<br class="lx-br">`. In translations, keep the four short lines: *Love* · *is meant* · *to* · *circulate.*
- Step words must stay one word each at 96 px (`white-space:nowrap`). A longer translation needs a smaller size for that language. In English every step word fits inside the 350 px column.
- Announcement copy can be any length; the marquee handles it.
