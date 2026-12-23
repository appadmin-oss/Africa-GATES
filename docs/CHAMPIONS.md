# Champions: runbook

Version 1.0, 23 December 2026. Owner: **not yet named** (the executive sponsor names one before launch).

## 1. What it does

The person who gives the most counted votes in a day, a week and a whole edition is announced
automatically: days and weeks the next morning at 09:00 West Africa Time, the award the morning
after voting closes. It is a ranking, never a draw. A gift is given once per person for each title
in an edition, and claimed with a signed code.

## 2. Change what is said

1. Open `/admin/programmes`, choose the award, go to **Campaign**. This needs the Configuration role.
2. Fill in the prizes, one per line, and **How a champion claims their gift**.
3. Under **Champions: titles, messages and email**, change any box. Blank means the standard wording.
4. In the thank-you and the email you can use `{name}`, `{title}`, `{award}`, `{votes}`, `{period}`.
5. Save, then open the three email previews and the offer page. The share card (`Services\ChampionCard`) draws the titles
   by itself: a long title takes a second line, and somebody with no photo or no name shown gets their initials or a star.

Changed wording also appears on past announcements. Emails already sent do not change.

## 3. Turn the email off

Tick **Do not email champions** and save. The announcement still happens. Contact people yourself
from `/admin/champions`, which has their address, phone and claim code. If you turn it back on, a
champion who was not told may then be emailed: the overall champion until the edition is archived,
the others for a few days.

## 4. Hand over a gift

1. Ask for the claim code and open `/champions/` followed by the code.
2. Hand over only if it says the claim is genuine and carries the gift.
3. Keep your own record of the hand-over: **the site does not record that a gift was collected.**

## 5. When something is wrong

| What you see | What to do |
|---|---|
| "cannot be filled in" on saving | A placeholder is misspelled. Your text is still in the form; correct it and save |
| No champion announced | Scheduled work has stopped, or the edition has no voting close date |
| A champion was not emailed | They may have voted free (no address is kept), left the Spotlight, or mail is failing: `/admin/settings/mail` |

Rollback: put back the previous files. The saved wording is ignored by them.

## 6. The unassisted run

By a person who did not build this, on a test award: section 2, then the three previews.

| Date | Person | Award used | Result | Evidence |
|---|---|---|---|---|
| | | | | |
