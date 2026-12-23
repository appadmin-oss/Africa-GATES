# Certificates — runbook

| | |
|---|---|
| **Owner** | **To be named by the Convener.** The operating standard requires a named person, and nobody has been assigned. |
| **Version** | 2.0 — 23 December 2026 |
| **Who can use it** | Superadmins only (`/admin/certificates` is unmapped in `Permissions`, so the guard refuses everybody else) |
| **Code** | `Services\CertificateService` (rules), `Services\CertificateRenderer` (the PDF), `Admin\Controllers\CertificatesController`, `Controllers\CertificateController` (public check), migration `2027_07_01_certificates.php` |
| **Tests** | `tests/Unit/CertificateServiceTest.php` |
| **Unassisted run** | **None recorded.** Section 6 is the run to do, by somebody who did not build it. Until it is filled in, this has not passed the standard's repeatability test. |

## 1. Who gets what

| In the announced standing | Certificate |
|---|---|
| First in the category | **Award** (gold), "is the Winner of the …" |
| Second | **Distinction** (silver), "is the Runner-up for the …" |
| On the category's published shortlist, not first or second | **Nomination** (green), "was shortlisted as an Official Nominee for the …" |
| Nominated, none of the above | **Participation** (pale). Never automatic. Issued with a button |

- The placing comes from the **sealed standing**, the same source as public recognitions. A
  nominee's status field alone never prints a certificate.
- No published shortlist means no Nomination certificates for that category.
- One standing certificate per person and category. The database enforces it.
- A certificate is **revoked, never deleted**. Its number keeps answering, saying it no longer stands.

## 2. When

| Edition | Staff | Recipients and the public |
|---|---|---|
| Before judging | Samples only | Nothing |
| With the judges | Can issue and print, from the standing as it is now | Nothing is emailed. A scanned number says only that the result is not out |
| Released on **Result release** | Issued automatically at that moment | Emailed by scheduled work, up to 50 every 15 minutes. The public page shows full details |
| Marked as results but never announced | Refused. Release it on Result release first | Nothing |

If the final standing differs from an early print, the early certificate stops standing and a
new one is issued. **Print again after the release if anything was replaced.**

## 3. Procedure: a ceremony

1. `/admin/certificates` → **Who signs**. Check names, roles and signature pictures. Open each sample.
2. Choose the edition. When it is with the judges, press **Issue certificates**.
3. Press **Download all (ZIP)**. Print A4 portrait, actual size, colour, 200 gsm or heavier.
4. Scan one printed QR code with a phone. Before the release it must say the result is not out.
5. Release the edition on **Result release**. Return and press **Refresh certificates**. "Replaced"
   or "withdrawn" in the message means those must be printed again.
6. After an hour, look at the Email line. Fix each *No address* and *Not delivered*: type the
   address and press Save, which sends it.

## 4. When something is wrong

| What you see | What to do |
|---|---|
| "One step left" on the screen | The database update has not run. Open the setup address in section 5 |
| Misspelled name | Correct the nominee, then Refresh. The old number then says it was replaced |
| Emails stay *Queued* | `/admin/settings/mail` for the mail fault. If mail is fine, scheduled work has stopped: Settings shows its last run |
| *Sending, or interrupted* that does not change | The server stopped mid-send, so it may or may not have arrived. Ask the person, then More → Send the email again |
| Awarded in error | Withdraw the recognition on `/admin/recognitions`. Its certificate is revoked with it |
| Only the paper is wrong | More → Revoke, with a reason. Restore undoes it |

Rollback: the feature only adds a table and pages. Putting back the previous files removes
the pages, and the table can stay.

## 5. Installing

1. Upload and extract the release zip over the site. No `vendor/` change is needed.
2. Run the pending database updates: `/__setup/migrate?token=<SETUP_TOKEN>`.
3. Open `/admin/certificates` as a superadmin.

**Editions released before this existed are not issued automatically.** *Issue certificates* on
one emails its winners that day. Decide first whether they should hear from you now.

## 6. The unassisted run

By a person who did not build this, on a test programme: steps 1 to 6 of section 3, then revoke
one certificate and scan it again.

| Date | Person | Edition used | Result | Evidence |
|---|---|---|---|---|
| | | | | |
