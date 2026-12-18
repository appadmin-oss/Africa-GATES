# Community, registry discovery and moderation — runbook

- **Owner:** Africa GATES platform superadmin (named person to be confirmed by the Convener)
- **Version:** 1.0, 18 December 2026
- **Review:** every 12 months, or whenever this feature changes

## What it is

| Page | What people can do |
|---|---|
| `/registry` | Browse every approved member. Search by name, field, city or keyword; filter by country, type and CPI tier; sort; page through 24 at a time. Links like `/registry?q=Lagos` work. |
| `/registry/{slug}` | Read a member's profile, cheer them, and leave a message ("Messages for …"). |
| `/community` | Read threads, filter by channel (one per active award programme), search, and meet recent members. |
| `/community/{slug}` | Read a thread and reply. |
| `/community/new` | Start a thread in a channel or in General. |

Nobody needs an account. Each post asks for a name and email; the email is stored hashed and never shown.

## How posts are checked

Every thread, reply and profile message goes through `SpamService`:

- **Clean** → published straight away.
- **Obvious spam** → refused, and the person is asked to rephrase.
- **Unsure** → saved as *held* (`quarantined`) and hidden until an admin decides.

Moderators get an email for each new thread.

## Daily moderation (any admin)

1. Open **Admin → Community** (`/admin/community`). The **Held** tab is the queue.
2. For each thread or message, read it and press **Approve** (it appears on the site at once) or **Reject** (it stays hidden).
3. To feature a thread, open the **Approved** tab and press **Pin**. Pinned threads sit at the top of the list.
4. Every decision is written to the admin audit log.

Aim to clear the Held queue at least once a day during voting and results.

## Channels

Channels are the active award programmes. To add, rename or retire one, edit the programme in **Admin → Awards & Cycles**. Threads in a retired programme stay readable; new threads aimed at an unknown channel go to General.

## Troubleshooting

| Symptom | Check |
|---|---|
| Registry shows "just getting started" | No profile has status *approved*. Approve some in Admin → Profiles. |
| A new member doesn't appear | Registry pages are cached for 5 minutes; wait, or search for them (search is never cached). |
| A post never appeared | Look in Admin → Community → Held. |
| New styles don't show after a deploy | If `ASSET_VERSION` is set in `.env`, change it. If not, the stylesheet's own date is used and updates by itself. |

## Code

- Public: `src/Controllers/RegistryController.php`, `src/Controllers/CommunityController.php`, `src/Services/CommunityService.php`, `src/Services/ProfileService.php`
- Admin: `src/Admin/Controllers/CommunityController.php`, `templates/admin/community/index.twig`
- Pages: `templates/pages/registry/`, `templates/pages/community/`, `templates/partials/comments.twig`
- Tests: `tests/Unit/CommunityDiscoveryTest.php` (`vendor/bin/phpunit --filter CommunityDiscoveryTest`)
