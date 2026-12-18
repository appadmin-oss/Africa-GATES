# Certificates — runbook

| | |
|---|---|
| **Owner** | Africa GATES platform superadmin (named person to be confirmed by the Convener) |
| **Version** | 1.0 — 18 December 2026 |
| **Code** | `src/Services/CertificateService.php` (rules), `src/Services/CertificateRenderer.php` + `templates/certificates/certificate.twig` (PDF), `src/Admin/Controllers/CertificatesController.php` (admin), `src/Controllers/CertificateController.php` (public) |
| **Tests** | `tests/Unit/CertificateServiceTest.php` |

## 1. Who gets what

| Nominee status | Certificate | Wording on the certificate |
|---|---|---|
| `winner` | Certificate **of Award** (gold) | "is the Winner of the …" |
| `runner_up` | Certificate **of Distinction** (silver) | "is the Runner-up for the …" |
| `approved` (shortlisted) | Certificate **of Nomination** (green) | "was shortlisted as an Official Nominee for the …" |
| Nomination not shortlisted (`rejected` / `pending`) | Certificate **of Participation** (pale) | "was nominated by the community …" — never the word "Nominee" |

- Each recipient has **one active certificate per cycle**. When a result changes, the old certificate is **revoked, never deleted**, and a new one is issued. Anyone checking an old printed code is told it was superseded.
- Participation certificates are **opt-in**. A superadmin issues them with one button. The same name nominated several times gets one certificate. Anyone already shortlisted is skipped.

## 2. When it happens

| Stage of the cycle | What admins can do | What recipients and the public see |
|---|---|---|
| Before judging starts | Download **samples** only | Nothing |
| **Judging has started** (cycle status `judging` or later, or any judge score recorded) | Issue, view and download real certificates, singly (Nominees → *Certificate*) or as a ZIP. Use this to print for the ceremony. | **Nothing.** Emails stay queued. The verification page only says the code "is on record". The recipient PDF link returns 404. |
| **Results released** (status `results` / `archived`) | Everything above, plus resend, fix emails, revoke and restore | Every shortlisted nominee is issued automatically and emailed a download link. The verification page shows full details. |

Early certificates use each nominee's **current** status. Mark winners and runners-up before printing. If you change a result afterwards, the certificate is re-issued automatically, and the code printed earlier then verifies as superseded.

Automatic issuing at release happens in two places:
- `bin/console cycles:advance`, which runs hourly, issues certificates for every cycle in `results` and sends up to 50 queued emails per run;
- saving a cycle with status `results` in *Awards & Cycles*.

> **Prerequisite:** the hourly cron `php bin/console cycles:advance` must be installed (see `docs/CRON_SETUP.md`). Without it, emails queue up until someone presses *Send pending emails*.

## 3. Procedure — from judging to ceremony

1. Wait until judging has started, then confirm winners and runners-up on **Nominees**.
2. **Certificates → Signatories.** Check the name and title, and upload signature images if you have them (PNG with a transparent background is best).
   - With no image, the name is drawn in script: "Babatunde Adeola" → *B. Adeola*. Titles such as Dr or Prof, and post-nominals such as ", PhD", are left out.
   - The default signatory is **Babatunde Adeola, Convener, Africa GATES**.
   - With one signatory the date of issue sits opposite the signature. With two, both signatures are shown and the date moves to the footer.
3. **Certificates → (cycle) → Issue shortlisted certificates now.** Then **Download all as ZIP** for printing, or open any row's *View* to check it.
4. Optional: **Issue participation certificates** for the nominations that were not shortlisted.
5. Release results: set the cycle to `results`, or let the date window do it. Certificates are emailed automatically. Watch the *Email* counts on the Certificates page.
6. Fix failures. Rows marked **failed** or **no address** take a corrected email (*Save*); it is queued and sent at once. *Send pending emails* pushes the next batch of 25.

### Revoking

**Revoke** (superadmin) marks a certificate invalid with a reason. Its verification page then says so, and any PDF an admin downloads carries a red REVOKED flag. **Restore** undoes it, unless the person already holds another active certificate for the cycle.

## 4. Verification

- Every certificate carries a code `AG-YYYY-XXXX-XXXX`: 8 random characters from an alphabet with no 0/O/1/I/L. It also carries a QR code to `/certificate/{code}`.
- The public page shows only what is printed on the certificate, never the email address. Lookups are rate-limited to 60 per IP per 10 minutes, and the page is `noindex`.
- For LinkedIn (*Licenses & certifications*): Issuing organisation "Africa GATES", Credential ID = the code, Credential URL = the verification link. The email tells recipients this.

## 5. Design

- A4 landscape (297 × 210 mm). A white centre column holds all the text, framed by two panels of geometric tiles: two close shades per tier, plus an accent colour that matches the seal.
- All text stays at least 30 mm inside the side edges, so a 3 mm print bleed never cuts anything.
- Fonts are embedded from `resources/fonts` (OFL; see `OFL-NOTE.txt`): DM Sans, JetBrains Mono, and Mrs Saint Delafield for script signatures. Names with Yoruba/Igbo dot-below letters render correctly.
- Design canvas used for sign-off: "Africa GATES certificates — design exploration" (artifact), direction D.

## 6. Troubleshooting

| Symptom | Check |
|---|---|
| "No certificate for this nominee" | The nominee must be approved, runner-up or winner, and judging must have started for their cycle. |
| Emails stay "queued" | SMTP is not configured (*Settings*), or the cron isn't running. Certificates are never marked sent unless the mail server accepted them. |
| Emails say "held until results" | Correct behaviour before release. They go out when the cycle reaches `results`. |
| An uploaded signature doesn't appear | Only files under `public/uploads/` are read. Re-upload it on the Certificates page. |
| PDF fonts look wrong after a deploy | Delete `var/cache/dompdf/*` (font metric cache; rebuilt automatically). |

## 7. Database

The table is `gates_certificates`. It is in `database/schema.sql` and `database/sqlite-schema.sql`, and also in the standalone migration `database/migrations/2026_12_18_certificates.php`, which is idempotent. Signatories are stored in `gates_settings` as `certificate_sig{1,2}_{name,title,image}`.

## 8. Review

Review this runbook and process every 12 months, and whenever the award tiers or the results process change (organisation standard, section 1). Before the next live release, someone other than its author should run section 3 end to end on staging and record it here.
