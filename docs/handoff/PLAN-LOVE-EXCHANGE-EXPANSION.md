# Love Exchange beyond Alimosho: locations, branches, the launch, and integrations

**Written:** 6 Dec 2026 · **Status:** Part 1 built and tested on `afv/nice-hawking-v188k3`.
Parts 2 and 3 are proposals waiting for the owner.

---

## 1. What shipped in this change

### 1.1 Locations and branches, added from the console

Until now the seven Alimosho stations, and the one "Alimosho, Lagos" region above them, were
seeded by migrations. Opening a station anywhere else needed a deploy, and this host has no
shell. The programme → region → station tree already existed (`lx_programmes` → `lx_regions` →
`lx_stations`), and roles could already be given per region. Nothing could add rows to it.

**`/admin/love-exchange?tab=network` ("Locations and branches")** — `LoveExchange\Network`:

| Action | What it does |
|---|---|
| Add a location | A new `lx_regions` row ("Ikorodu, Lagos", "Abuja (FCT)") with the country, state and main Local Government its branches default to. |
| Add a branch | A new `lx_stations` row under a location: name, public name, 3–5 letter code (the `/stations/{code}` console address), state, Local Government, an optional map pin, hours and collection point. **A branch starts switched OFF**, unless staff tick "open now". |
| Edit a branch | Rename, move, re-pin, re-order. |
| Switch off / on | Never deleted, because needs, receivers and records point at it. Switching off needs a reason, and the reason goes in the event log. |
| Approve an application | On the *Station applications* tab: an "open a station" application becomes a branch (switched off), with its community, place, venue and hours copied across. The application is marked `approved` with the branch it became. Coordinators' roles are still given by hand on the Roles section, because an address typed on a public form is not proof of who somebody is. |
| Decline an application | Needs a reason, which goes in the log. |

Every change writes to the module's own event log (`Events::WORDS` gained seven actions) and to
the host's audit log.

**Matching people to the new branches.** `Places::match()` already did "own Local Government
first, else nearest". Two gaps are now closed:

- A branch can carry its own **map pin** (`lx_stations.lat/lng`, `DECIMAL(8,5)`). Without one,
  a branch outside Lagos was measured from its *state capital*. That is fine for ranking, but a
  person in Kaduna could be sent to Alimosho while a pinned Abuja branch was 160 km away.
  `Places::stationPoint()` prefers the pin.
- `Places::stations()` now selects `code`, so the chosen station carries its console address.

**Migration:** `database/migrations/2027_06_21_lx_network.php`. It adds `lx_regions.country/state/lga`
(Alimosho is filled in only where empty), `lx_stations.lat/lng`,
`lx_station_applications.station_id/reviewed_by/reviewed_at`, and an index on application status.
It is idempotent, uses VARCHAR and DECIMAL (never ENUM or FLOAT), and adds indexes through
`SchemaIndex`.

### 1.2 Announcing it as new across the site

- **Menu:** the site header's *Explore* panel now lists **Love Exchange** with a green **New**
  tag (`.ag-mega__tag`, tokens only). Before this, the footer was the only link to it from
  anywhere else on the site.
- **Pop-up:** NOT seeded by the migration (a seeded row takes id 1 on a fresh install, and a
  pop-up every visitor sees is staff's decision, not a deploy's). Create it at
  `/admin/announcements` with:
  - Title: **New: Love Exchange is growing**
  - Line: **Give what you have, receive what you need — now opening Love Stations beyond
    Alimosho. Find one near you, or open one in your community.**
  - Art: gift · Button: **Explore Love Exchange** → `/love-exchange` · Later: **Not now**
  - Audience: everyone · Frequency: once · Priority: 10
- **Landing ribbon:** the marquee on `/love-exchange` is built from `Network::liveLocations()`
  (locations with at least one branch switched on). With one location it keeps the pilot
  wording. With two or more it reads "New · Love Exchange is growing · Love Stations now open in
  Alimosho, Lagos and Ikorodu, Lagos · Open one in your community". Nobody has to remember to
  update it.

### 1.3 What the owner still has to do

1. Deploy, and run the migration (the admin layout counts unapplied steps).
2. At `/admin/love-exchange?tab=network`, add the first new location and its branches.
3. At `/admin/announcements`, create the pop-up above and set it **Live** on launch day.
4. Full operations are still governed by the existing `Operations` switch. Nothing here turns
   them on.

### 1.4 Tests

`tests/Unit/LexNetworkTest.php` has six tests (plus one console test in `LoveExchangeAdminTest`):

- the pilot location knows its place;
- a location cannot be added twice;
- a branch starts off, inherits its location's place, and needs a unique code;
- switching a branch on sends people to it, and switching it off needs a reason;
- a map pin decides "nearest" (Kaduna goes to a pinned Abuja branch, not Alimosho);
- an application becomes a branch only once.

---

## 2. Integrations: research and recommendations

Ranked by how much each one removes friction for the people Love Exchange serves. A Love
Station's community is mostly phone-first, often on a basic phone, on prepaid data, and many
people have no email. **Each integration crosses the module boundary as a new `Port/`
interface with a `Host/Gates*` adapter (CLAUDE.md, "Love Exchange is a module"). None of them
may `use` a host service directly.**

### 2.1 WhatsApp and SMS updates to the person asking (highest value)

**Gap:** `Port\Mailer` is the module's only outbound channel. A person who asks for help with
a phone number and no email is never told "your need was checked", "someone offered",
"collect it Saturday at Ayobo". The `mine/{token}` page exists, but nothing ever sends them the
link.

**Already in the host:** `Services\SmsService` sends SMS through Twilio and WhatsApp through
Meta's Cloud API (Twilio is the alternative). It is off by default, retries with backoff, and
stores numbers hashed and masked.

**Proposal:** a `Port\Messenger` (`send(phone, templateKey, vars)`) with a `Host\GatesMessenger`
adapter over `SmsService`. Send WhatsApp first and fall back to SMS. Four utility templates:
received, published, matched, ready to collect. Each one carries the `mine/` link and the
station's hours.

**Cost:**
- Utility templates sent inside an open 24-hour customer-service window are free.
- Outside the window, third-party rate cards put Nigeria at roughly **$0.007–0.008 per message**
  ([ManyChat](https://help.manychat.com/hc/en-us/articles/14281380243740),
  [ChatMaxima](https://chatmaxima.com/whatsapp-api-pricing/nigeria/)).
- Check Meta's own rate card before budgeting
  ([Meta pricing](https://developers.facebook.com/docs/whatsapp/pricing)).

**Local SMS:** Termii is a Nigerian SMS and OTP provider with a DND route, which matters
because many Nigerian numbers are on Do-Not-Disturb and a generic route silently drops them.
The ~$0.01 per SMS figure for Nigeria is third-party and needs checking
([Termii](https://www.termii.com/), [developers](https://termii.com/developers),
[sent.dm](https://www.sent.dm/resources/sms-pricing/nigeria-sms-pricing)). Adding a Termii
driver to `SmsService` would help the whole platform, not only Love Exchange.

### 2.2 USSD: asking for help without a smartphone or data

A `*code#` menu (state → Local Government → category → short need) creates the same `lx_needs`
row the web form does. Help is then confirmed in person at the station, as it is now. This
reaches exactly the people a web form misses.

- **Aggregators:** Africa's Talking (sandbox, pay-as-you-go, covers Nigeria), plus Infobip,
  Clickatell and VAS2Nets
  ([Africa's Talking: getting a code in Nigeria](https://help.africastalking.com/en/articles/2298228-how-do-i-get-a-ussd-code-in-nigeria),
  [USSD Nigeria](https://help.africastalking.com/en/articles/8167106-ussd-nigeria),
  [HelloDuty](https://helloduty.com/blogs/countries-supported-by-africas-talking-ussd-api)).
- **Licensing:** shortcodes come under the NCC's 2023 guidelines and carry licence and renewal
  fees. Vendor blogs cite up to 8 weeks for allocation
  ([NCC](https://ncc.gov.ng/media/1456/view)).
- **Recommendation:** start on a **shared code with a sub-menu** from the aggregator. Apply for
  a dedicated code only if volume justifies it.

### 2.3 Maps: "find my nearest station" and pinning a branch

- **Today:** a branch's pin is typed as latitude and longitude. The ask form matches by Local
  Government.
- **Next:** a small Leaflet map (Leaflet is already in the stack) on the landing page's station
  list and in the branch editor, where staff click to drop a pin. On the ask form, an optional
  "use my location" can pre-pick the nearest station without the person needing to know their
  Local Government's name. The position is used once in the browser and never stored, which
  keeps it clean under the NDPA.
- **Geocoding** (typing an address and getting a pin):
  - The OSMF's public Nominatim server allows **at most 1 request per second per application**,
    needs attribution and a real User-Agent, and bans bulk use
    ([policy](https://operations.osmfoundation.org/policies/nominatim/),
    [wiki](https://wiki.openstreetmap.org/wiki/Nominatim)). That is fine for staff pinning a
    branch now and then, but not for every public request.
  - Google's Geocoding is an Essentials SKU with **10,000 free events a month**, then about
    $5 per 1,000
    ([Google pricing](https://developers.google.com/maps/billing/overview/),
    [FAQ](https://developers.google.com/maps/billing-and-pricing/faq)).
  - **Recommendation:** Nominatim for the staff pin tool; no geocoding on public pages.

### 2.4 Smarter triage with the host's AI gateway

**Already in the host:** `AiService` / `AiGateway`, with privacy filtering (`AiPrivacy`) and
decision logging (`AiDecisionLog`).

**Proposal:** a `Port\Assistant` that only *suggests*. A coordinator always decides.

- A category (of the seven) and an urgency from the person's own words. They often write "my
  son has no school shoes and exams start Monday".
- A likely duplicate: the same need from the same phone hash at another station.
- An estimated naira value range.

Redact names and phone numbers before the call. Show the suggestion beside the categorise form
as "suggested — check it". **Never auto-publish.** Every need is still checked in person, which
is the programme's core promise.

### 2.5 Identity checks for receivers and coordinators: later, and with care

The station console records an ID *sighted* (type and last four digits). A NIN lookup through
Smile ID, Dojah or Prembly would strengthen coordinator vetting
([Smile ID](https://usesmileid.com/countries/nigeria),
[Dojah](https://dojah.io/blog/kyc-pricing-nigeria)).

- Reported per-check prices run from about $0.06 to $0.20. These are vendor-published and
  unverified.
- The NDPA requires consent, and providers advise against storing raw NIN values.
- **Recommendation:** use it for **coordinators only**, when a station is approved. Never use
  it for people asking for help: asking a person in need for their NIN is a barrier, and it
  concentrates sensitive data the programme does not need.

### 2.6 Money: only after the owner switches operations on

Paystack is already the host's gateway. A per-station collection (a Paystack subaccount or
split per branch) would show givers "₦ to the Egbeda station". This stays parked until full
operations and money are switched on in writing (`Operations`), as the plan already says.

### 2.7 Suggested order

| # | Integration | Effort | Why first |
|---|---|---|---|
| 1 | WhatsApp/SMS status messages (`Port\Messenger`) | small: the host already has it | Closes the loop for people with no email |
| 2 | Leaflet station map, plus a pin picker for staff | small | Makes new branches visible, so the expansion is visible |
| 3 | AI triage suggestions (`Port\Assistant`) | medium | Coordinators' time, as stations multiply |
| 4 | USSD intake via an aggregator | medium, plus licensing time | Reaches people with basic phones |
| 5 | Coordinator NIN check | small, but a policy decision | Vetting at scale |
| 6 | Per-station money | after `Operations` | Gated by the owner |

---

## 3. Open questions for the owner

1. **Which locations come first?** The tab is ready. It needs names, branches and a code for
   each.
2. **Pop-up words:** are you happy with "New: Love Exchange is growing" and its line, or do you
   want different ones?
3. **Should the menu's New tag come off after a set date?** It is typed in the header today.
   Removing it is a one-line change.
4. **Which of §2 to build next?** The recommendation is #1 and #2 together.
