# Love Exchange: implementation plan for the operational framework

**Owner:** Programme Director, Love Exchange (to be named in the console) · **Version:** 1.0 · **Version date:** 30 Nov 2026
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

## 2. Organisation in the system

### 2.1 Stations
Seven rows. Each carries `code`, `display_name`, a manager and an assistant (both are role rows, §2.2), opening
hours, a collection point address (visible to staff, plus the receiver's own collection message), and `active`.
**Staff names are data entered in the console, never typed in code or docs.**

### 2.2 Roles, given to an email address (the house pattern, `Services\Account\Roles`)
A new table, `gates_lx_roles (email_hash, role, station_id NULL, granted_by, granted_at, revoked_at)`. The account
that has verified that address holds the role, and the role is read on every request. A `station_id` of NULL
means the role covers every station.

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

## 5. The readiness register and the operations switch

- **The register:** `gates_lx_readiness` holds the framework's **12 launch controls** as rows: control, owner
  role, evidence (upload or link), confirmed by, confirmed at. The framework reports 1 of 12 confirmed today.
- **The switch:** the `/admin/love-exchange` home shows the register, and `lx_operations_open` **refuses to turn
  on** while any row is unconfirmed. The one way past is a recorded exception from the executive sponsor, with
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
| **1: Foundations** | Week 1 | Station codes and display names, the roles table with station scoping and 2FA, the LEX ID sequences plus the ref-widening repair migration, receivers split from needs, category and urgency, assisted and nominated registration, the event log | A Station Manager can register, verify and approve a ≤₦10k need for their station only. Someone from another station can't see it. |
| **2: Rules and verification** | Week 2 | The 5-test form, the threshold resolver, the approvals table, the duties checks, the 48-hour clock, anonymised publication | `LexDutiesTest` and the thresholds tests pass on SQLite **and** the MySQL parity run |
| **3: Money** | Weeks 3–4 | Donations (5 channels), the three funds, many-to-many allocations, bank reconciliation, supplier disbursements with dual approval, the Paystack webhook with `stamp()` | A ₦150k need is funded by three donations, a supplier is paid, and reconciliation reads zero difference |
| **4: Goods and fulfilment** | Week 4 | Item intake, the custody log, stock count, release authorisation, collection codes, independent confirmation, closure criteria | A need goes from registration to closure with no manual database edit |
| **5: Safety and records** | Week 5 | Complaints, incidents, safeguarding referral and freezes, the forms registry (LEX-01…27), conflict declarations, retention | Every form in §4 has a screen, an owner and a version date |
| **6: Oversight** | Week 6 | Dashboard and targets, weekly, monthly and quarterly reports, the public transparency page, the Auditor's read-only view, the readiness register and switch | The register reads 12/12 with evidence, and the switch turns on |
| **Pilot operations** | After Phase 6 | One station first (the owner chooses which), then all seven | Two weeks of one station's metrics meet the framework's targets before the rest open |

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
   - Stations are rows, roles are rows and thresholds are settings.
   - An eighth station is data entry, not a code change.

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
