<?php
declare(strict_types=1);

namespace AfricaGates\Admin\Support;

/**
 * Central admin RBAC matrix — the single source of truth for "who can see what".
 *
 * Five console roles, six sections. {@see canAccess()} drives both the
 * SectionGuardMiddleware (server-side enforcement) and the sidebar (UI), so the
 * two can never drift apart. Writes are additionally gated by the writer
 * allowlist in AdminAuthMiddleware, and a handful of trust-sensitive routes keep
 * their own RoleMiddleware('superadmin') — belt and suspenders.
 *
 * Judges are NOT a console role here: AdminAuthMiddleware blocks role='judge'
 * from /admin entirely (they evaluate in the /judge portal).
 */
final class Permissions
{
    /** Console roles, most → least privileged, with display labels + blurbs. */
    public const ROLES = [
        'superadmin' => ['label' => 'Superadmin', 'blurb' => 'Full access, including configuration and other admin accounts.'],
        'admin'      => ['label' => 'Admin',      'blurb' => 'Everything except configuration (admins, settings, webhooks, judges).'],
        'editor'     => ['label' => 'Editor',     'blurb' => 'Content & programmes — create and edit public-facing material.'],
        'moderator'  => ['label' => 'Moderator',  'blurb' => 'Moderation only — review profiles, nominations and community posts.'],
        'viewer'     => ['label' => 'Viewer',     'blurb' => 'Read-only across the console — no configuration, no changes.'],
    ];

    /** section => roles allowed to VIEW it. (Writing is further gated by the writer allowlist.) */
    public const MATRIX = [
        'overview'      => ['superadmin', 'admin', 'editor', 'moderator', 'viewer'],
        'moderation'    => ['superadmin', 'admin', 'moderator', 'viewer'],
        'programmes'    => ['superadmin', 'admin', 'editor', 'viewer'],
        'content'       => ['superadmin', 'admin', 'editor', 'viewer'],
        // All roles can reach the Data section; the DataRegistry then filters WHICH
        // datasets each role sees (superadmin/admin/viewer see all; editor + moderator
        // see the subset their role needs).
        'data'          => ['superadmin', 'admin', 'editor', 'moderator', 'viewer'],
        // Finance is its OWN section rather than part of `data`, and it is narrower than
        // `data` on purpose. The data explorer lets a viewer read gates_donations row by
        // row, which is an operational lookup; a page that totals every naira the
        // organisation has taken and ranks its largest donors is a different kind of
        // disclosure. Editors and moderators have no reason to see either.
        'finance'       => ['superadmin', 'admin'],
        // ── VOLUNTEERS: WHO COORDINATES THEM ────────────────────────────────
        //
        // Left superadmin-only when the workspace shipped (28 Oct 2026), "who else
        // coordinates volunteers is the owner's call". The owner made it on 31 Oct 2026:
        // admins could not make anybody a team lead, so a coordinator had nobody to read
        // the team's reports to. Its own section rather than `finance` (the same two roles)
        // so a role given here is not asked for an emailed code meant for moving money,
        // and rather than `moderation` because this page holds applicants' dates of
        // birth and referees' phone numbers, which a viewer has no reason to read.
        'volunteers'    => ['superadmin', 'admin'],
        // ── HEALTH: IS EVERYTHING THE PLATFORM DEPENDS ON WORKING? ───────────
        //
        // New on 4 Oct 2026, and an ACCESS WIDENING the owner approved by name (GAPS
        // §8d): the integrations check, email health and the alerts page were
        // superadmin-only because they sat under /admin/settings, and the person who
        // most needs "is email going out" during an event is rarely the superadmin.
        // A viewer may READ them; the writer allowlist still refuses every change, and
        // the configuration-changing actions on those pages keep their own
        // RoleMiddleware('superadmin') in routes.php — only reading and the read-only
        // diagnostics moved.
        'health'        => ['superadmin', 'admin', 'viewer'],
        'configuration' => ['superadmin'],
    ];

    /**
     * The roles that may make a state-changing request at all. The one list —
     * AdminAuthMiddleware refuses everybody else, and the console draws every write
     * control at 45% for them (handoff rule 8). Two lists here would be the sidebar-
     * versus-guard disagreement again, one level down.
     */
    public const WRITERS = ['superadmin', 'admin', 'editor', 'moderator'];

    /**
     * Two-segment paths whose section differs from their first segment's.
     *
     * Checked before {@see PATH_SECTIONS}. The integrations check and email health live
     * under /admin/settings — whose first segment is `configuration` — and moved to
     * `health` without moving their published URLs: every mail alert this platform has
     * ever sent links /admin/settings/mail.
     */
    private const SUBPATH_SECTIONS = [
        'settings/providers' => 'health',
        'settings/mail'      => 'health',
    ];

    /** First path segment under /admin → section. (Drives sectionForPath().) */
    private const PATH_SECTIONS = [
        // moderation
        'profiles' => 'moderation', 'nominations' => 'moderation', 'nominees' => 'moderation', 'moderation' => 'moderation',
        // Judging interviews are `moderation` rather than `configuration`, where /judges
        // sits. Appointing a judge is a governance act; running an interview is programme
        // work a moderator does. Mapping it also keeps the sidebar and the guard on one
        // answer — an unmapped path fails closed to superadmin while the sidebar would
        // still offer the link to an admin, which is the exact disagreement documented
        // against the finance paths below. A viewer holds this section and may READ the
        // schedule; InterviewsController separately refuses them every action that writes.
        'interviews' => 'moderation',
        // The nominee questionnaire, for the same reason: asking somebody about their own
        // work is programme work rather than governance.
        'questionnaires' => 'moderation',
        // programmes
        'programmes' => 'programmes', 'categories' => 'programmes', 'awards-page' => 'programmes',
        // Shortlisting is drawn from the categories and cycles this section already owns,
        // so it is mapped here rather than left to fail closed to superadmin — an
        // unmapped path would show the link to an editor and then bounce them.
        // Publishing a shortlist is narrower than reading one and carries its own
        // RoleMiddleware('superadmin','admin') in routes.php.
        'shortlists' => 'programmes',
        // content
        'events' => 'content', 'posts' => 'content', 'legacy' => 'content', 'opportunities' => 'content',
        // The pop-up's cards (owner, 27 Nov 2026): public words, so the posts' and media's gate.
        'announcements' => 'content',
        'partners' => 'content', 'media' => 'content', 'products' => 'content', 'forms' => 'content',
        // `shop` is running the shop — orders that get shipped, discount codes, delivery
        // charges — and it sits with `products` because the people who merchandise a catalogue
        // are the people who pack what sells from it. Mapped rather than left to fail closed:
        // an unmapped path is superadmin-only while the sidebar still offers it to an editor,
        // which is the exact sidebar-versus-guard disagreement documented on the finance paths
        // below. Nothing here moves money — a refund is still the Finance section's.
        'shop' => 'content',
        'legal' => 'content', 'ai' => 'content',
        // The priced stand catalogue sits with `events`, which is where stands are run
        // from. Mapped rather than left to fail closed: an unmapped path is superadmin
        // only while the sidebar still offers it to an editor — the sidebar-versus-guard
        // disagreement documented on the finance paths below.
        'stand-presets' => 'content',
        // data / reports (operational + financial datasets — surfaced in the admin overhaul)
        'data' => 'data', 'votes' => 'data', 'donations' => 'data', 'orders' => 'data', 'users' => 'data',
        'registrations' => 'data', 'points' => 'data', 'comments' => 'data', 'activity' => 'data', 'reports' => 'data',
        // Analytics is `data` and not `finance` on purpose: it carries no naira
        // figure at all. Gating the growth of the platform behind the revenue
        // section would hide it from the editors and moderators whose work it is
        // meant to direct. See the note on AnalyticsController.
        'analytics' => 'data',
        // finance (superadmin + admin)
        //
        // `refunds`, `vote-delivery` and `payments` were missing here, and the
        // consequence was not that they were open — unmapped fails CLOSED, to
        // superadmin — but that the SIDEBAR and the GUARD disagreed. The Finance
        // group renders for anyone holding the `finance` section, which includes
        // `admin`, so an admin was shown "Refunds" and "Vote Delivery", clicked
        // them, and was bounced to the dashboard told their role has no access to
        // a section their sidebar had just offered. Mapping them puts both sides
        // back on one answer: these are finance, and finance is superadmin+admin.
        //
        // `payments` covers the triage screen and the gateway ledger under it.
        // volunteers — see the section's note in MATRIX (owner, 31 Oct 2026)
        'volunteers' => 'volunteers',
        // Love Exchange's queue holds the names and phone numbers of people asking for help —
        // the reason `volunteers` is admin-and-up, and the Love Stations are run by volunteers.
        'love-exchange' => 'volunteers',
        'finance' => 'finance', 'refunds' => 'finance', 'vote-delivery' => 'finance',
        // Ads posted from the console (owner, 4 Nov 2026: "allow admin be able to post ads"):
        // a direct sale records income and the homepage is the platform speaking, so it sits
        // with the money — superadmin and admin.
        'ads' => 'finance',
        'payments' => 'finance',
        // configuration (superadmin)
        'admins' => 'configuration', 'settings' => 'configuration', 'webhooks' => 'configuration', 'judges' => 'configuration',
        // The judging rubric sits with `judges`, in configuration: authoring the criteria a
        // panel scores against is a governance act, not programme work. Mapped rather than
        // left to fail closed — an unmapped path is superadmin-only while the sidebar still
        // offers the link to an admin, which is the sidebar-versus-guard disagreement
        // documented on the finance paths below. RubricController separately requires
        // canManageIntegrity() for every write, so a viewer holding `configuration` can read
        // the rubric and change nothing.
        'rubric' => 'configuration',
        // The interview bot's setup screen holds a third-party API key, so it sits with
        // the other credential screens rather than with the interviews a moderator runs.
        'attendee' => 'configuration',
        // Building and destroying test data is a configuration act, not a moderation one.
        'sandbox' => 'configuration',
        // overview — the dashboard and the AI console copilot (every role may use
        // the assistant; the controller enforces the per-role usage budget).
        'dashboard' => 'overview', 'assistant' => 'overview',
        // The signed-in admin's own console preferences — pinned views and whether the
        // sidebar is open. Nothing on the platform changes, so every role may write here.
        'me' => 'overview',
        // The console's calendar (AdminConsole v2): every dated thing, each entry filtered
        // by the page it links to, so the page itself shows a role nothing it cannot open.
        'calendar' => 'overview',
        // Contacts (AdminConsole v2) totals each person's giving beside their address, which
        // no `data` page does in one place — so it is held with the money, superadmin and
        // admin. Widening it is the owner's call (docs/handoff/PHASE-ADMIN.md).
        'contacts' => 'finance',
        // Champions and top supporters: each person's giving beside their address, so held
        // with the money for the same reason as Contacts.
        'champions' => 'finance',
        // health — what the platform noticed on its own (Admin\Services\ConsoleAlerts).
        'alerts' => 'health',
        // Deciding requests (v7 §2.6): finance decides spend, an administrator decides the rest,
        // so the page is held with the money — superadmin and admin, the only roles that decide.
        'requests' => 'finance',
    ];

    /** Auth-exempt / utility admin paths that carry no section (login, logout, magic, admin-api). */
    public static function isUtilityPath(string $path): bool
    {
        $path = '/' . trim($path, '/');
        if (!str_starts_with($path, '/admin/')) return false;
        $seg = strtok(substr($path, strlen('/admin/')), '/') ?: '';
        return in_array($seg, ['login', 'logout', 'magic', 'api'], true);
    }

    /** Map a request path to its guarded section, or null when it carries none. */
    public static function sectionForPath(string $path): ?string
    {
        $path = '/' . trim($path, '/');
        if ($path === '/admin' || $path === '/') return 'overview';
        if (!str_starts_with($path, '/admin/')) return null;
        $seg = strtok(substr($path, strlen('/admin/')), '/') ?: '';
        // Auth-exempt + utility routes carry no section (they pass through the guard).
        if (in_array($seg, ['login', 'logout', 'magic', 'api', ''], true)) return null;
        $rest = substr($path, strlen('/admin/'));
        foreach (self::SUBPATH_SECTIONS as $prefix => $section) {
            if ($rest === $prefix || str_starts_with($rest, $prefix . '/')) return $section;
        }
        return self::PATH_SECTIONS[$seg] ?? null;
    }

    /**
     * May this role open this admin path? The guard's own answer, including its
     * fail-closed rule: an unmapped path is superadmin-only.
     *
     * The rail, the palette, Home's shortcuts and its "needs a person" list all ask THIS,
     * so none of them can offer a page {@see \AfricaGates\Admin\Middleware\SectionGuardMiddleware}
     * will bounce — which is the fault the old rail had on fifteen pages, because it
     * typed a gate per section while the guard read the path.
     */
    public static function canOpen(string $role, string $path): bool
    {
        $p = (string) (parse_url($path, PHP_URL_PATH) ?? $path);
        if ($p === '/admin/users' && !DataRegistry::canRole('users', $role)) return false;
        if (self::isUtilityPath($p)) return $role !== '';
        $section = self::sectionForPath($p);

        return $section !== null ? self::canAccess($role, $section) : $role === 'superadmin';
    }

    /** May this role make a state-changing request anywhere in the console? */
    public static function canWrite(string $role): bool
    {
        return in_array($role, self::WRITERS, true);
    }

    /** True when $role may view $section. */
    public static function canAccess(string $role, string $section): bool
    {
        return in_array($role, self::MATRIX[$section] ?? [], true);
    }

    /**
     * Integrity & award decisions — CPI score/tier, verification tier,
     * completeness, and setting winners/runner-ups — are reserved for admin and
     * superadmin. A moderator moderates (approve/reject/suspend) but must not
     * rewrite the numbers that decide rank or crown winners.
     */
    public static function canManageIntegrity(string $role): bool
    {
        return in_array($role, ['superadmin', 'admin'], true);
    }

    /** The sections $role may view — drives the sidebar. */
    public static function allowedSections(string $role): array
    {
        $out = [];
        foreach (self::MATRIX as $section => $roles) {
            if (in_array($role, $roles, true)) $out[] = $section;
        }
        return $out;
    }

    /** A human label for a role (falls back to the raw value). */
    public static function label(string $role): string
    {
        return self::ROLES[$role]['label'] ?? ucfirst($role);
    }

    public static function isRole(string $role): bool
    {
        return array_key_exists($role, self::ROLES);
    }
}
