# Love Exchange: implementation plan for the operational framework

**Owner:** Programme Director, Love Exchange (to be named in the console) · **Version:** 1.2 · **Version date:** 30 Nov 2026
**Changes in 1.1:** designed to grow one station at a time (§1A) and to leave Africa GATES without a rebuild (§1B, §10).
**Changes in 1.2:** the owner settled the detachment target on 30 Nov 2026: **a new domain, with the same legal entity**. §1B and §10 now describe that move, done in two steps. The separate-deployment path is kept as an option, not a plan.
**Source:** *LOVE EXCHANGE — Operational Framework, Accountability, Safety & Documentation* (owner, 30 Nov 2026)
**Applies the standard:** the organisation's Five Operating Tests. Each capability below names its evidence, and
nothing moves from "campaign" to "operations" on four out of five.

---

## 0. The decision this plan rests on

The framework separates two things, and the platform must too:

| | **Campaign launch: 1 Dec 2026** | **Full operations: when 12/12 controls are confirmed** |
|---|---|---|
| What the public can do | Read the page, sign up as a giver, ambassador or volunteer, join the waitlist, **register a need** | Everything: published needs, giving to a need, collection, closure |
| What happens to a need | It's recorded, given a LEX ID, categorised and queued for verification. **It isn't published.** | It's verified, approved, published anonymised, funded, fulfilled and confirmed |
| Money | **None is taken against a need.** At most, gifts go to the general love fund through the existing Paystack checkout, with a receipt | Restricted gifts, allocations, supplier payments, dual approval |
| Switch | `lx_operations_open = 0` (a setting) | It turns on only when the readiness register reads 12/12 confirmed, or the executive sponsor has granted a written exception |

**What runs in production today, and why that matters before tomorrow.** The current build (`LoveExchange`,
27 Nov) already lets the public do three things:

- **Offer to meet a checked need.** `POST /love-exchange/needs/{ref}` is open.
- **Ask for money.** `kind = money` is accepted.
- **Have a need checked twice and published.** No value threshold applies, nothing is ledgered, and there's no
  collection code.

Under the framework, every one of those is "full operations". **Phase 0 (tonight) gates them behind the
operations switch.** The page, the waitlist and need registration stay live.

---

## 1. What already exists, and what it becomes

| Exists (27 Nov build) | Keeps | Changes |
|---|---|---|
| `gates_lx_stations`: 7 rows, slug, name, area, `coordinator` text | The rows and slugs, which are published URLs and filters | A station `code` (`AYB`, `EGB`, `IKT`, `IJY`, `IGD`, `MSN`, `IDM`) and the LEX-ST ID. The display name becomes, for example, "Ayobo–CACENTRE". Station staff come from §2.2, never from free text. |
| `gates_lx_needs`: one row holding the person and the need together | The status machine, the owner token, "only their thank-you closes it", `identifies()` | The person moves into `gates_lx_receivers` (one receiver, many needs). A need gains category, urgency, estimated value in kobo, and a LEX-ND ID. |
| `first_check_by` / `second_check_by` | Those two columns, kept as history | They're replaced by `gates_lx_approvals` (one row per required step), driven by the threshold rules in §3.3 |
| `gates_lx_offers`: a neighbour's offer | The offer flow | It becomes the giver's pledge. A giver gets a person record (`gates_lx_givers`, LEX-GVR). Money never moves through an offer. |
| `ref` = `LX-7K3Q9M` (VARCHAR **16**) | Old refs resolve forever, because they're published URLs | **`LEX-ND-2026-00001` is 17 characters and `LEX-DON-2026-00001` is 18.** That fits SQLite and is truncated or refused on MySQL. This needs a repair migration that widens the column to 32, not a corrected `CREATE`. |
| `ExchangeLaunch`: waitlist and opening date | All of it | The "opens" moment becomes the operations switch rather than a date. A date is a promise, not a readiness check. |
| Admin `/admin/love-exchange`, gated to the `volunteers` section (admin and superadmin) | The page | It becomes the station console in §2.2, scoped per station |

---

## 1A. Growing progressively: from one station to many regions

The pilot is 7 stations in one Lagos local government area. The plan has to hold at 50 stations, then several
states, without a redesign. Three rules make that possible.

**1. The hierarchy goes in on day one, with one row at each level.**

```
programme (Love Exchange)  →  region (Alimosho, Lagos)  →  station (Ayobo–CACENTRE …)
```

- Tables: `lx_programmes`, `lx_regions` and `lx_stations`. Every station has a `region_id`, and every region has
  a `programme_id`.
- Role scope is `station | region | programme`, never a bare "all". A Programme Director's "all" is a scope on the
  programme row. That means a second programme, or a franchise partner running their own, needs no change to the
  permission code.
- Region-level things are columns on the region, not constants in the code:
  - currency (`NGN`)
  - approval thresholds (§3.3)
  - pilot targets
  - the complaint line
  - the data protection law that applies

  Amounts are stored in **minor units plus a currency code**, never as "kobo" in a column name.

**2. Each station graduates through levels, under its own readiness register.**

The single global switch is replaced. A station is at one level at a time:

| Level | The station may | It must have confirmed |
|---|---|---|
| 0 · Campaign | Register needs, givers and ambassadors | Named manager, a 2FA-enabled account, the complaint route |
| 1 · In kind | Publish verified needs and take goods, time and skills | Verification trained, custody log, collection codes, independent confirmation |
| 2 · Money | Restricted gifts, purchases, supplier payments | Finance controls, dual approvers, a reconciliation passed for one month at level 1 |
| 3 · Full | Higher thresholds, cash with the safeguarding step | One quarter clean at level 2: no open critical incident, 100% reconciled |

- The framework's 12 controls split across the levels. Programme-wide controls, such as the finance policy and
  the safeguarding officer, are confirmed once on the programme row, and every station inherits them.
- A new station opens at level 0 on the day it's created and climbs on evidence. **Adding station 8, or station
  80, is a form, a register and a promotion. It needs no deploy.**
- A station can be demoted, for example after a critical incident, and that's recorded with its reason.
  Demotion freezes new work at the higher level. Work already in flight finishes under the rules it started
  under.

**3. The design assumes 10× the pilot, and doesn't build for 1000×.**

- **Indexes:** every list is `(station_id, status, created_at)`, and every queue is paginated by keyset, never by
  `OFFSET`.
- **Dashboards:** they read a daily rollup, `lx_daily_stats (date, station_id, metric, value)`, written by the
  maintenance run. They never `COUNT(*)` the ledger, because a report that scans every row gets slower with
  every gift, and nothing on screen tells anyone why. The rollup is recomputable from the event log, so a bad
  day can be rebuilt rather than patched.
- **Mail, SMS and WhatsApp:** they go out from a queue claimed with `BroadcastLog::claim()`, never inline in a
  request. A station sending 200 collection codes on distribution day mustn't time out the page.
- **Files:** evidence photos, invoices and receipts go through one storage port (`LexFiles`). They live on local
  private disk today and can move to object storage with a setting.
- **IDs:** per-scope sequences (§3.4) mean no global hot row. The counter is per year, per type and, for public
  references, per station.

## 1B. Built to leave: detaching Love Exchange from Africa GATES

**Decided (owner, 30 Nov 2026): Love Exchange moves to its own domain, and the organisation stays the
same.** So the data controller under the NDPA doesn't change, receivers don't need to consent again, and sharing
data between Love Exchange and Africa GATES stays within one controller. Data still moves only as far as each
purpose needs, and the minimisation rules below still apply.

**The move happens in two steps. Each one stands on its own.**

| Step | What it is | What it costs then |
|---|---|---|
| **A · Own domain, same deployment** (the decided target) | The same application answers a second hostname. On that host, Love Exchange is mounted at `/` with its own layout and session cookie, and the old `/love-exchange/*` paths redirect permanently. | A DNS record, a TLS certificate, one host-routing rule, and a setting (`LexUrl` base). There's no data migration. |
| **B · Own deployment** (an option, not a plan) | Love Exchange runs as its own application and database | The §10 runbook. It's only possible because of the boundary below. |

**Why build the boundary when step A doesn't need it:** step A is cheap only if Love Exchange never assumed it
lived under `/love-exchange` on the awards site. Step B stays available only if the module never reached into
Africa GATES tables. Both cost little now and a lot later. The boundary is built in Phase 1 and held by a test.

**What step A needs that's easy to miss.**

- **Host routing.** One middleware maps the Love Exchange hostname to the module's routes, so the awards site's
  routes don't answer on it. `/admin` on the Love Exchange domain is a 404, not the awards console.
  `RouteTableIntegrityTest`'s sweep is extended to boot each host.
- **Cookies and sessions are per host.** A new domain is a new cookie jar:
  - Its own session cookie name, so the two sites' sessions never collide.
  - Its own CSRF token flow (`csrf-fresh.js` follows the host).
  - Its own entries in `CookieRegistry`, so the generated cookie notice on each domain is true for that domain.
    The `/cookies` lesson is that "we set one cookie" goes stale the day a second site shares the code.
- **Sign-in.** Same organisation, so the accounts stay the same accounts. They're shared through the Identity
  port as **one sign-in serving both domains**:
  - The person signs in on the awards domain, and the Love Exchange domain receives a one-time handoff code.
  - There are no cross-domain cookies.
  - This is permanent, not a transition window, since the legal entity is the same.
- **The legal pages.**
  - The privacy notice names the same controller and adds the Love Exchange domain and its purposes.
  - Receivers and givers get a plain "we have a new address" notice in the channel they registered through. No
    consent is needed, because nothing about who holds their data changed.
- **Security headers and the CSP** are per host, from the same `SecurityHeadersMiddleware`. The static fallback
  in `public/.htaccess` has to match for both hosts (`CspStaticFallbackTest`). The camera, microphone and
  autoplay sweep covers the new host's templates too, because stations will scan collection codes.
- **Search and links.** The canonical URL is the new domain from the day it goes live. Old URLs 301, and POSTs
  308. SMS slips and printed codes keep working forever, because the redirect block is never removed.
- **Mail and SMS** say "Love Exchange" and come from the new domain's sender, which needs SPF, DKIM and DMARC set
  **before** the switch. `MailHealth` probes the new sender like the old one.

**Code lives in one module and touches the host only through ports.**

```
src/LoveExchange/            Domain, Services, Controllers, Console (station console)
src/LoveExchange/Port/       Identity, Mailer, Messenger (SMS/WhatsApp), Payments, Files, Audit, Settings, Clock
src/LoveExchange/Host/       GatesIdentity, GatesMailer, GatesPayments …  ← the only files that know Africa GATES
templates/love-exchange/     its own templates, extending one layout file it owns
routes/love-exchange.php     its own route file, mounted by src/routes.php in one line
database/migrations/lx/      its own migrations, with their own ledger
```

- **The guard:** `LexBoundaryTest` sweeps `src/LoveExchange/` (excluding `Host/`) and fails on any reference to
  an `AfricaGates\` class outside the module, any table not prefixed `lx_`, or any template outside its folder.
  It is proven to fail before it's trusted (house rule).
- **What detaching does:** the module is moved, and `Host/` is rewritten against the new platform's services.
  Nothing else changes.

**Its data is its own.**

- **Tables:** they're prefixed `lx_`, not `gates_lx_`. The 27 Nov tables are renamed by a repair migration in
  Phase 1, while they hold a few days' data, rather than in a year when they hold everything. All table names
  come from one class, `LexTables`, so no query spells one by hand.
- **No foreign key or join leaves the module.** A person is referenced by an **opaque subject id** plus their
  email hash, issued by the Identity port, never by `gates_users.id`.
  - Today the Gates adapter issues the subject id from the account.
  - After detachment, the new platform's sign-in issues the same ids, migrated across in a mapping table.
  - Africa GATES can stay a sign-in provider (OIDC) for a transition period, so nobody has to re-register.
- **Settings** are namespaced `lx_*` and read through the Settings port, so they can be exported as a set.
- **Public references are the identity of a record outside the database.** LEX IDs are what receipts, reports,
  forms and the public see. Auto-increment ids never appear in a URL, an export key or a document, so a fresh
  database on the other side can renumber freely.

**Its money is its own from the first naira.**

- **Settlement:** restricted gifts settle to a **dedicated Love Exchange bank account**, through a Paystack
  subaccount or a separate merchant account, never the awards platform's balance.
  - The framework already requires restricted funds to be kept apart.
  - At detachment, a ledger with its own bank account is a handover. A ledger mixed into another platform's
    settlements is an audit.
- **Ledger tables:** donations, allocations and disbursements reference the gateway by its reference, not by
  Africa GATES payment rows.

**Its integrations are events, not calls.**

- **The outbox:** the append-only event log (§3.9) doubles as an outbox, `lx_outbox (event, payload, created_at,
  delivered_at)`.
- **How Africa GATES hears about Love Exchange:** anything the awards side needs (a volunteer's hours, an impact
  figure on the homepage, a points award) it gets by **reading the outbox**, never by Love Exchange calling into
  Gates code.
- **What detaching does to it:** the outbox becomes a signed webhook between two platforms, and both sides keep
  working.

**Its addresses and its brand are settings.**

- **URLs:** every link is built by `LexUrl::to()` from a base URL setting (`/love-exchange` today).
  - Moving to its own domain means changing the setting and adding one block of permanent redirects, **308** for
    POSTs (the `/giving/apply` lesson).
  - Old links in SMS, slips and receipts keep working.
- **Mail and SMS templates:** they carry the programme's name and sender from the region and programme rows,
  never "Africa GATES" typed into the text.
- **Styles:** Love Exchange CSS uses design tokens only, with no typed colour, so the new platform supplies its
  own token sheet and every page follows it. If its pages leaned on Africa GATES components, detachment would
  mean redrawing them all.

**Its staff console is its own surface.**

- **Where it lives:** station staff are volunteers and coordinators, not Africa GATES administrators, so the
  station console is `/stations` with its own layout, its own role system (§2.2) and its own navigation. It isn't
  a group in the admin rail.
- **What the admin console keeps:** a single read-only "Love Exchange" summary that reads the rollup.
- **Why this is also the access answer:** giving 30 volunteers accounts on the awards console would put them one
  permissions mistake away from votes and payouts.

**It can be exported whole, and the round trip is tested from Phase 1.**

- **The export:** `LexExport` produces one versioned bundle covering every `lx_` table, every file in the
  storage port, the settings set and the subject-id map. It's checksummed and encrypted to a key the Programme
  Director holds.
- **How it's run:** there's no shell on production, so it runs from the station console, Director only, behind
  a fresh 2FA, and every run is recorded.
- **The test:** `LexExportRoundTripTest` exports, imports into an empty database and compares every row and file
  hash. A detachment that has been rehearsed every week is a non-event. One attempted for the first time on the
  day is a project.

## 2. Organisation in the system

### 2.1 Stations
Seven rows. Each carries `code`, `display_name`, a manager and an assistant (both are role rows, §2.2), opening
hours, a collection point address (visible to staff, plus the receiver's own collection message), and `active`.
**Staff names are data entered in the console, never typed in code or docs.**

### 2.2 Roles, given to an email address (the house pattern, `Services\Account\Roles`)
A new table, `lx_roles (subject_id, email_hash, role, scope_type, scope_id, granted_by, granted_at,
revoked_at)`.
- **Scope:** `scope_type` is `station | region | programme` (§1A). "All" in the table below means the
  programme scope.
- **Who holds it:** the account that has verified that address, through the Identity port, and the role is read
  on every request.
- **The rules:** `LexRoles` is the only place that knows them. The station console never reads the admin
  console's `Permissions`.

| Role | Scope | Can | Can never |
|---|---|---|---|
| Programme Director | all | Approve above ₦100k, confirm readiness controls, read everything | Verify or fulfil a need they approved |
| Station Manager | 1 station | Approve ₦10,001–100k, authorise release, run the station queue | Approve a need they registered or verified |
| Assistant Station Manager | 1 station | Register, verify ≤₦10k, run collection | Release stock they received |
| Verifier (volunteer) | 1 station | Run the 5-test verification | Approve, or verify somebody they nominated or are related to (declared) |
| Finance Officer | all | Record donations, reconcile, pay suppliers (dual approval) | Approve the need being paid for |
| Inventory / Logistics | 1 or all | Intake items, move custody, count stock | Confirm a collection they handed over |
| Safeguarding Officer | all | Read all incidents and complaints, freeze a need, a giver or a staff role | Be routed a complaint about themselves (it goes to the Director) |
| Independent Auditor | all, **read-only** | Read every record, the audit log and exports | Write anything |

**Separation of duties is enforced in the service, not the screen.** Every approval, release, payment and
confirmation checks "is this person already on this record in a conflicting step?" The check reads
`gates_lx_approvals` and `gates_lx_events` (§3.9), so a second console or a future API can't step around it.
`LexDutiesTest` walks every conflicting pair in the table above.

Privileged roles (Director, Manager, Finance, Safeguarding, Auditor) must sign in with a passkey or an emailed
code. `AccountReconfirmMiddleware` already does this for Finance in the main console, so it's extended to the
`/admin/love-exchange/*` money and release routes.

---

## 3. The seven-stage mechanism

### 3.1 Registration (LEX-RCV, LEX-ND)
- **Channels:**
  - Self (the web form, as today)
  - **Assisted** by staff in person or on WhatsApp. `registered_by` and `channel` are recorded, and the receiver
    gives consent in their own words.
  - **Nomination** by a neighbour. The nominator is recorded, and the receiver must consent before anything
    beyond intake happens.
- **Receiver record:** name, phone, area, preferred language, consent flags, and `id_sighted` (type plus the
  last 4 characters only). **No NIN or BVN is stored.** The framework forbids collecting them indiscriminately,
  and "sighted, type, last four" proves the check without holding the number.
- **Duplicates:** a receiver is matched on normalised phone plus name, and staff merge the records rather than
  the system silently joining them.
- **Throttling:** per IP and per phone, the same shape as `/account/register`, because a public form that writes
  personal data has to be throttled.

### 3.2 Categorisation
- `category`: `survival | livelihood | learning`
- `urgency`: `critical | high | normal`, kept **separate** from the category, as the framework requires
- `kind`: what is given, as today: time, skill, item, food, visit, word, money

All three are VARCHAR, with the allowed words held as constants beside the code that writes them. That follows the
house ENUM rule.

### 3.3 Verification and approval thresholds
- **The verification form (5 tests):**
  1. identity
  2. lives in the station's area
  3. the need is genuine
  4. the need isn't already met or duplicated
  5. the evidence is proportionate

  Each test is pass / fail / not applicable, with a note. Evidence photos go to private storage, never the public
  disk.
- **48-hour clock:** it runs from registration to the verification decision, and appears on the dashboard
  (§3.10).
- **Required steps by value:** one resolver, `LexRules::stepsFor($need)`, and nothing else decides.

| Estimated value | Steps after verification |
|---|---|
| ≤ ₦10,000 | Verifier → Assistant Station Manager approves |
| ₦10,001 – ₦100,000 | Verifier → Station Manager approves |
| > ₦100,000 | Verifier → Station Manager → Programme Director, and Finance Officer confirms funds |
| **High-risk**, whatever the value: cash, rent, medical, a child, a pattern flag | Add a Safeguarding Officer step |

Every amount is stored as **integer kobo**, never a float. CLAUDE.md records the `TINYINT` float trap, and money
needs the same discipline.

### 3.4 Publication
- **Who may publish:** the system, and only once every required step is approved.
- **What the public sees:** `LEX-2026-AYB-001` (year, station, per-station sequence), the category, an
  anonymised summary and the estimated cost. One example: "sandals for a schoolchild, ₦6,500".
- **The privacy check:** the `identifies()` check that already exists (does the summary contain the name or
  phone?) stays, and is extended to the station's own street names list.
- **Sequences:** `gates_lx_sequences (scope, year, n)`, claimed with `UPDATE … SET n = n + 1` and read back.
  Using `MAX()+1` would race, the same fault `OtpAttempt::claim()` fixed for guesses.

### 3.5 Giving: five channels, one ledger
| Channel | Recorded as | Money moves through |
|---|---|---|
| Online card or transfer to a need | `gates_lx_donations` (LEX-DON), fund `restricted` | Paystack, to the **organisation's** account (existing `PaymentService`) |
| Bank transfer | Same, entered by the Finance Officer against the bank line | The organisation's account. Reconciled, never assumed. |
| General love fund | Fund `general`, allocated later by approval | As above |
| In-kind item at a station | `gates_lx_items` (LEX-ITM), not money | Custody (§3.6) |
| Time or skill | A pledge on the need | Nothing |

- **Donations and needs are many-to-many:** `gates_lx_allocations (donation_id, need_id, amount_kobo,
  allocated_by, approved_by)`. One donation can fund three needs and one need can take five donations. The sum
  allocated per donation can't exceed the donation, which is a service check plus a nightly reconciliation that
  opens an incident if it ever reads otherwise.
- **Three funds:** `restricted` (tied to a need), `general` (the love fund), `operations` (running costs). Moving
  money out of `restricted` needs dual approval and an audit reason, because a restricted gift spent elsewhere is
  the most serious failure in the framework.
- **No personal accounts, ever.** The schema has nowhere to type a personal account number for a payee who
  isn't a registered supplier.
- **Gateway dates:** the webhook path reuses `RecurringGiving::stamp()`. Paystack's
  `2026-…T09:00:00.000Z` is refused by MySQL otherwise, and the webhook swallows the error and returns 200.

### 3.6 Fulfilment
- **Purchases:** `gates_lx_disbursements` (supplier, invoice upload, amount, two approvers who aren't the
  requester). **Suppliers are paid directly.** Cash to a receiver is high-risk and needs the Safeguarding step.
- **Inventory:**
  - `gates_lx_items` records intake: condition, photo, station.
  - `gates_lx_custody` logs every movement: from, to, by, at.
  - The stock count is a form, and the count must match the log to close the month.
- **Release authorisation:** the Station Manager authorises, and the person who authorises can't hand over.
- **Collection code:** six digits, stored as a hash, single use, time-limited, sent to the receiver by SMS,
  WhatsApp or a printed slip. Guesses are capped through `OtpAttempt::claim()` (the one clause). The hand-over
  is recorded by staff entering the code.
- **Independent confirmation:** someone who wasn't the hand-over person confirms with the receiver, by call or
  visit, that the item arrived. This is required for 100% of needs, per the framework's metric.

### 3.7 Closure criteria
A need closes only when all of these hold:
- the receiver's thank-you, **or** a recorded independent confirmation where the receiver has no link (assisted
  registrations)
- every allocation against it reconciled
- any purchase receipt uploaded
- no open incident

Today's rule that "only their thank-you closes it" stays the default and gains this one audited alternative.

### 3.8 Giver–receiver relationship
- **Mode** is set per need: `anonymous` (the default), `consented_contact` (both sides consent on the record, by
  form, before any contact detail is shared, and only through the station), or `exchange` (two-way, the
  existing "I exchange" track).
- **Contact details** never pass automatically. A staff member shares them, and the record says who and when.

### 3.9 Safeguarding, complaints, incidents (LEX-INC)
- **Public complaint route:** a form and a WhatsApp number, linked from every Love Exchange page and every
  message the programme sends.
- **Routing:** a complaint goes **straight to the Safeguarding Officer**, not the station. A complaint about the
  Safeguarding Officer goes to the Programme Director.
- **Incidents:**
  - Each has a severity, an SLA (critical: same day), a freeze action (need, giver, role) and a resolution.
  - The Independent Auditor can read every one.
  - Reconciliation failures and duties violations open incidents automatically.
- **The event log:** `gates_lx_events` (append-only) records every state change, with who, when, from, to and
  why. It sits beside the platform's `AuditService`, not instead of it. This is the record the Auditor and the
  closure criteria read.

### 3.10 Dashboard, metrics, reporting
- **Pilot targets:** 140 needs, 70 givers and 70 ambassadors in total, meaning 20 / 10 / 10 per station. These are
  stored as **settings**, not typed into templates (§19 of the codebase index: prose outlives the number).
- **Metrics, all computed from the ledger and event log:**
  - verification within 48 hours (%)
  - inventory reconciled (target 100%)
  - money reconciled (target 100%)
  - independent confirmation (target 100%)
  - time from publication to fulfilment
  - complaints open and overdue
- **Reports:**
  - weekly, per station
  - monthly, programme, sent to the Director and Finance
  - quarterly, for the board and a public transparency page

  Each report is generated, and a printable or CSV export carries the generation time and its source query.
- **The public transparency page:** aggregates only. Needs met by category and station, money received and spent
  by fund. Nothing that identifies anyone.

---

## 4. Documentation: LEX-01 to LEX-27 as digital forms

Every paper form becomes a record with a **form code and version**: `gates_lx_forms (code, title, version,
owner_role, version_date, retired_at)`. Every submission stores the version it was filled on. This is the Five
Operating Tests' "written procedure with a named owner and a version date", held in the system that runs the
work.

The proposed mapping is below. **Confirm the numbering against the framework's own LEX list before build.** The
codes here are placeholders wherever the framework's numbering differs.

| Record | Form | Lives in |
|---|---|---|
| Receiver registration, assisted registration, nomination | LEX-01…03 | §3.1 |
| Consent (data, publication, contact) | LEX-04…05 | §3.1, §3.8 |
| Verification (5 tests), approval | LEX-06…07 | §3.3 |
| Giver registration, ambassador registration | LEX-08…09 | §3.5 |
| Donation receipt, allocation, fund transfer | LEX-10…12 | §3.5 |
| Item intake, custody movement, stock count | LEX-13…15 | §3.6 |
| Purchase request, supplier payment | LEX-16…17 | §3.6 |
| Release authorisation, collection, independent confirmation, closure | LEX-18…21 | §3.6, §3.7 |
| Complaint, incident, safeguarding referral | LEX-22…24 | §3.9 |
| Conflict-of-interest declaration, staff and volunteer code of conduct | LEX-25…26 | §2.2 |
| Monthly reconciliation sign-off | LEX-27 | §3.10 |

---

## 5. The readiness register and station levels

- **The register:** `lx_readiness` holds the framework's **12 launch controls** as rows: control, scope
  (programme or station), level it unlocks (§1A), owner role, evidence (upload or link), confirmed by, confirmed
  at. The framework reports 1 of 12 confirmed today.
- **The switch:** a station's level **refuses to rise** while any control for that level, its own or inherited
  from the programme, is unconfirmed. "Full operations" in §0 means a station at level 2 or above. Until the
  first station reaches level 1, the Phase 0 setting `lx_operations_open` is simply the programme-wide
  ceiling. The one way past is a recorded exception from the executive sponsor, with
  its reason, its scope and an expiry. The org standard allows exceptions only in writing, and a switch that
  can't be overridden would push people to work outside the system.
- **The ten non-negotiable laws** each become an invariant with a test that fails when the law is broken. Examples:
  - "No money to a personal account" → the schema has no field for it.
  - "No hand-over without a code" → `handOver()` refuses one.
  - "A restricted gift is spent only on its need" → the allocation check plus reconciliation.

  `LexLawsTest` names each law in its test method.

---

## 6. Data protection (NDPA 2023)
- **Personal fields at rest:** a receiver's name, phone, address and verification notes are encrypted with
  libsodium secretbox, and the key lives in `.env`. Open question for the owner: there's no shell on production,
  so the key has to be set at deploy. This setting is an exception to "everything settable from
  `/admin/settings`", because a key in the same database as the data protects nothing.
- **Access:** reads are role and station scoped, and every read of a receiver record by a privileged role is
  written to the event log.
- **Retention:** needs closed more than 24 months ago are anonymised by the maintenance run, which keeps the
  aggregates and drops identities. The period is a setting the owner confirms.
- **The legal page:** the privacy notice for Love Exchange is generated from the same field list, which is the
  `CookieRegistry` lesson. A page that states a fact will go stale unless the fact is generated.

---

## 7. Phases

| Phase | When | Ships | Done means |
|---|---|---|---|
| **0: Campaign guard** | **Tonight, before 1 Dec** | The `lx_operations_open` setting, defaulting to off. Offers, money-kind asks and publication are refused while it's off, and the page says "registrations are open, needs go live when the stations are ready". The waitlist and giver/ambassador sign-up stay live. | A test proves an offer and a money ask are refused with the switch off and accepted with it on |
| **1: Foundations** | Week 1 | **The module boundary and `LexBoundaryTest`, the ports with their Gates adapters, the `gates_lx_` → `lx_` rename, the programme, region and station hierarchy, the outbox, `LexExport` and its round-trip test**, then station codes and display names, the roles table with station scoping and 2FA, the LEX ID sequences plus the ref-widening repair migration, receivers split from needs, category and urgency, assisted and nominated registration, the event log | A Station Manager can register, verify and approve a ≤₦10k need for their station only. Someone from another station can't see it. |
| **2: Rules and verification** | Week 2 | The `/stations` console and its layout, the 5-test form, the threshold resolver, the approvals table, the duties checks, the 48-hour clock, anonymised publication | `LexDutiesTest` and the thresholds tests pass on SQLite **and** the MySQL parity run |
| **3: Money** | Weeks 3–4 | **The dedicated Love Exchange settlement account (Paystack subaccount)**, donations (5 channels), the three funds, many-to-many allocations, bank reconciliation, supplier disbursements with dual approval, the Paystack webhook with `stamp()` | A ₦150k need is funded by three donations, a supplier is paid, and reconciliation reads zero difference |
| **4: Goods and fulfilment** | Week 4 | Item intake, the custody log, stock count, release authorisation, collection codes, independent confirmation, closure criteria | A need goes from registration to closure with no manual database edit |
| **5: Safety and records** | Week 5 | Complaints, incidents, safeguarding referral and freezes, the forms registry (LEX-01…27), conflict declarations, retention | Every form in §4 has a screen, an owner and a version date |
| **6: Oversight** | Week 6 | The daily rollup, station levels and promotion, dashboard and targets, weekly, monthly and quarterly reports, the public transparency page, the Auditor's read-only view, the readiness register and switch | The register reads 12/12 with evidence, and the switch turns on |
| **Pilot operations** | After Phase 6 | Each station climbs levels 0 → 1 → 2 on its own evidence. No "all seven at once". | Each promotion is backed by its register and recorded |
| **Detachment** | When the owner decides | The §10 runbook | A rehearsed export imports clean, old links redirect, nobody re-registers |

---

## 8. Five Operating Tests: how each capability will be evidenced
1. **Repeatability:**
   - Each phase ships with a runbook in `docs/handoff/love-exchange/`, with an owner and a version date, plus
     the in-console handbook page.
   - A person who didn't build it runs the end-to-end path once, unassisted, before the phase is called done.
2. **Visibility:** the dashboard and the weekly station report. Nobody has to chase anybody for a number.
3. **Ownership:** every control in the readiness register and every form has an owner role.
4. **Proof:**
   - Tests for every law and every separation of duties.
   - The MySQL parity run before each phase merges, because the ref-width trap above only shows there.
5. **Scale:**
   - Stations, regions and programmes are rows. Roles are scoped rows. Thresholds, currency and targets are
     region settings.
   - An eighth station, or a second state, is data entry plus a promotion through the register, not a code
     change.
   - Reports read rollups, sends are queued, and IDs are per-scope sequences.
   - Separability is held by `LexBoundaryTest` and rehearsed weekly by the export round trip.

## 9. Open questions for the owner
1. **The LEX-01…27 list:** confirm the numbering and titles against the framework, as §4 is a proposed mapping.
2. **The 12 readiness controls:** send the exact wording, so the register uses the framework's words.
3. **Which station opens first** for pilot operations.
4. **The encryption key:** whether it can be set in `.env` at deploy (see §6).
5. **Collection codes:** whether they go by SMS (cost per message) or WhatsApp (needs a business number), or
   printed at registration.
6. **General love fund at the campaign launch:** whether it takes money on 1 Dec, or nothing until operations.
   This plan assumes **nothing** until Phase 3, which is the conservative reading of "separate launching the
   campaign from authorising full operations".
7. ~~The detachment target~~ **Settled 30 Nov 2026: a new domain, same legal entity** (§1B step A).
8. **Settlement account:** confirm a dedicated Love Exchange account and Paystack subaccount before Phase 3.
   - It's held by the same organisation, so it's an account designated for restricted funds, not a new company.
   - It's still worth doing: restricted gifts kept apart is a framework rule in its own right.
9. **The domain name**, and who controls its DNS, so the certificate, SPF, DKIM and DMARC can be set before the
   switch.

---

## 10. Moving to the new domain (step A, decided)

1. **Before the switch:** DNS, the TLS certificate, SPF, DKIM and DMARC for the new sender, the
   `CookieRegistry` entries, and the privacy notice amended to name the new domain.
2. **Host routing on in staging,** then the sweep: every Love Exchange route answers on the new host, no awards
   route does, and every old path redirects.
3. **Switch:** set `LexUrl`'s base to the new domain. Old paths redirect from that moment, and the new pages
   carry the new canonical URL.
4. **Tell people:** a "new address" notice in each person's own channel, plus a line on the old page for a
   month. Codes and slips already issued keep working through the redirects.
5. **Watch:** mail health for the new sender, the redirect hit count (falling over time, never removed), and
   sign-in handoff failures.

## 10B. Separate-deployment runbook (option, rehearsed, not improvised)

1. **Freeze writes**, one station at a time:
   - The station is put into read-only mode, which is a station level.
   - Open collections finish first. A receiver holding a code is never stranded by a migration.
2. **Export** with `LexExport`, from the console, Director plus a fresh 2FA. Verify the checksum.
3. **Import** into the new platform, then run the same round-trip comparison the weekly test runs.
4. **Identity:**
   - Import the subject-id map.
   - Africa GATES stays the sign-in provider over OIDC, so staff and givers keep the accounts they have. It's
     the same organisation, so this can be permanent.
5. **Money:**
   - Point the Paystack webhook of the Love Exchange subaccount at the new platform.
   - The bank account doesn't change, because it was never shared.
6. **Addresses:**
   - Set `LexUrl`'s base to the new domain on the Gates side.
   - The old base answers permanent redirects: 301 for GET, 308 for POST.
7. **Outbox to webhook:** Africa GATES stops reading `lx_outbox` locally and subscribes to the new platform's
   signed webhook for the same events.
8. **Unfreeze** station by station, then retire the Gates adapters and the module from the Gates codebase.
   Remove it from Gates only after a full reconciliation shows zero differences on the new side.
9. **Tell people:**
   - The controller is the same, so the privacy notice changes only to name where the data is now held.
   - Receivers are told in the channel they registered through.

