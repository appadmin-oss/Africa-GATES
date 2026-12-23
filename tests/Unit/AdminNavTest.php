<?php
declare(strict_types=1);

namespace Tests\Unit;

use AfricaGates\Admin\Middleware\SectionGuardMiddleware;
use AfricaGates\Admin\Services\ConsoleAlerts;
use AfricaGates\Admin\Services\HomeBoard;
use AfricaGates\Admin\Support\AdminNav;
use AfricaGates\Admin\Support\Permissions;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Tests\TestCase;

/**
 * THE CONSOLE'S NAVIGATION — rebuilt with the admin handoff on 4 Oct 2026.
 *
 * ══════════════════════════════════════════════════════════════════════════════
 * THE ONE THAT MATTERS: REGROUPING CHANGED NOBODY'S ACCESS
 * ══════════════════════════════════════════════════════════════════════════════
 *
 * Rule 7 of the handoff: access is per page, and moving a page in the sidebar must not
 * change who can open it. The old version of this file asserted the gate each SECTION
 * carried, against a snapshot read off the old rail — and the snapshot was the RAIL's
 * answer, not the guard's. Fifteen pages disagreed: the rail offered them to roles the
 * guard refused (an unmapped path fails closed to superadmin), and the test pinned the
 * rail's version of events.
 *
 * So the snapshot below is the GUARD's answer, taken from
 * `Permissions::sectionForPath()` on every page's href before this rebuild changed a
 * line of it (null = unmapped = superadmin only). Every page's gate today is diffed
 * against it, and exactly three may differ: Integrations and Email health moved to
 * `health`, and Alerts is new there — the owner-approved widening (GAPS §8d). Anything
 * else is an access change wearing a navigation change's clothes.
 *
 * ══════════════════════════════════════════════════════════════════════════════
 * AND A ROLE IS NEVER SHOWN A DOOR THE GUARD WILL CLOSE
 * ══════════════════════════════════════════════════════════════════════════════
 *
 * Asked of the rail, the palette, Home's shortcuts and "needs a person", for every role
 * — and asked of the GUARD ITSELF, by running SectionGuardMiddleware over every href, so
 * "the nav agrees with the guard" is measured rather than assumed.
 */
final class AdminNavTest extends TestCase
{
    /** href => the guard's gate BEFORE the rebuild (null: unmapped, superadmin only). */
    private const BEFORE = [
        '/admin/dashboard' => 'overview', '/admin/assistant' => 'overview', '/admin/handbook' => null,
        '/admin/profiles' => 'moderation', '/admin/nominations' => 'moderation',
        '/admin/nominations/review' => 'moderation', '/admin/nominations/desk' => 'moderation', '/admin/nominees' => 'moderation',
        '/admin/nominees/duplicates' => 'moderation',   // new 21 Oct 2026, under its parent's gate
        '/admin/moderation' => 'moderation', '/admin/interviews' => 'moderation',
        '/admin/questionnaires' => 'moderation', '/admin/questionnaires/invitations' => 'moderation',
        '/admin/campaigns' => null, '/admin/support' => null,
        '/admin/programmes' => 'programmes', '/admin/shortlists' => 'programmes', '/admin/challenges' => null,
        '/admin/awards-page' => 'programmes',
        '/admin/events' => 'content', '/admin/stand-presets' => 'content', '/admin/posts' => 'content',
        '/admin/events/leads' => 'content',   // new 3 Nov 2026, under its parent's gate
        '/admin/legacy' => 'content', '/admin/opportunities' => 'content', '/admin/media' => 'content',
        '/admin/products' => 'content', '/admin/shop/orders' => 'content', '/admin/forms' => 'content',
        '/admin/partners' => 'content', '/admin/legal' => 'content',
        '/admin/finance' => 'finance', '/admin/payouts' => null, '/admin/partner-orgs' => null,
        '/admin/vendor-policy' => null, '/admin/payments' => 'finance', '/admin/payments/ledger' => 'finance',
        '/admin/payments/disputes' => 'finance', '/admin/refunds' => 'finance', '/admin/vote-delivery' => 'finance',
        '/admin/vote-recovery' => null,
        '/admin/integrity' => null, '/admin/judging-audit' => null, '/admin/result-release' => null,
        '/admin/users' => 'data', '/admin/audit' => null, '/admin/data' => 'data', '/admin/analytics' => 'data', '/admin/registrations' => 'data',
        '/admin/admins' => 'configuration', '/admin/settings' => 'configuration', '/admin/webhooks' => 'configuration',
        '/admin/ai-prompts' => null, '/admin/attendee' => 'configuration', '/admin/sandbox' => 'configuration',
        '/admin/judges' => 'configuration', '/admin/rubric' => 'configuration',
        '/admin/settings/providers' => 'configuration', '/admin/settings/mail' => 'configuration',
        // Routed and gated before, and only NAMED in the tree on 20 Oct 2026 (NavCoverageTest),
        // so these are the guard's gates as they already stood — naming a page grants nothing.
        '/admin/judges/schedule' => 'configuration', '/admin/recognitions' => null,
        '/admin/campaigns/newsletter' => null, '/admin/campaigns/greetings' => null,
        '/admin/shop/codes' => 'content', '/admin/shop/shipping' => 'content',
        // Shop upgrade (18 Nov 2026): new pages under the shop's existing gate, no role gains or loses access.
        '/admin/shop/stock' => 'content', '/admin/shop/orders/print' => 'content',
        '/admin/shop/pickup' => 'content', '/admin/shop/till' => 'content',
        '/admin/shop/today' => 'content', '/admin/shop/reports' => 'content', '/admin/assistant/scripts' => 'overview',
    ];

    /** The owner-approved widening (GAPS §8d), and the one new page. */
    private const CHANGED = [
        // New (7 Dec 2026): each award's champions and top supporters with their contacts.
        // `finance`, like Contacts, because it puts each person's giving beside an address.
        '/admin/champions' => 'finance',
        '/admin/settings/providers' => 'health',
        '/admin/settings/mail'      => 'health',
        '/admin/alerts'             => 'health',
        // New with the two-stage community return (17 Oct 2026). Left UNMAPPED — superadmin
        // only — exactly like Payouts beside it: it confirms milestones that release money and
        // settles withdrawals, and widening that to `finance` is the owner's decision, not a
        // side effect of adding the page.
        '/admin/community-return'   => null,
        // New with AdminConsole v2 (20 Oct 2026). Home's own gate: every entry on it is
        // filtered by the page it links to, so the page shows a role nothing it cannot open.
        '/admin/calendar'           => 'overview',
        // New with AdminConsole v2 (26 Oct 2026). Held with the money: it totals giving per person.
        '/admin/contacts'           => 'finance',
        // New with the volunteer workspace (28 Oct 2026, consoles v7 §6). Left UNMAPPED —
        // superadmin only — like Payouts and Community return: it holds applicants' dates of
        // birth and referees' phones, and who else coordinates volunteers is the owner's call.
        // Mapped on 31 Oct 2026 to its own section, superadmin + admin — the owner's call,
        // made because admins could not give anybody a team lead role.
        '/admin/volunteers'         => 'volunteers',
        // /admin/lead left the console on 29 Oct 2026: a lead is a member account at /lead.
        // Deciding requests (§2.6) is held with the money: only superadmin and admin decide.
        '/admin/requests'           => 'finance',
        // New 4 Nov 2026: ads posted from the console. With the money (superadmin + admin),
        // as the owner asked that admins can post: a direct sale records income.
        '/admin/ads'                => 'finance',
        // New 11 Nov 2026: errors visitors saw, under Alerts. Left UNMAPPED — superadmin only —
        // because each entry carries file paths and stack frames; who else reads those is the
        // owner's call.
        '/admin/errors'             => null,
        // New 27 Nov 2026: the cards staff write for the one pop-up, under Content, on the
        // gate the posts and the media library already carry — nobody's access changes.
        '/admin/announcements'      => 'content',
        // New 27 Nov 2026: the Love Stations' queue (Love Exchange). On `volunteers` (superadmin +
        // admin) because it holds the names and phone numbers of people asking for help, which
        // is that section's reason; the stations are run by volunteers.
        '/admin/love-exchange'      => 'volunteers',
        // New 23 Dec 2026: printed certificates, under Result release. Left UNMAPPED —
        // superadmin only — like its two neighbours: before a release it names the winners.
        '/admin/certificates'       => null,
    ];

    private const ROLES = ['superadmin', 'admin', 'editor', 'moderator', 'viewer'];

    /**
     * Pages retired from the console, and where their address now forwards. "All
     * nominations" was a second list of the same nominations the review list already
     * shows by status (21 Oct 2026); its address answers 301 to the review list.
     */
    private const RETIRED = ['/admin/nominations' => '/admin/nominations/review'];

    public function test_no_page_moved_across_a_permission_boundary_but_the_three_health_pages(): void
    {
        $now = AdminNav::hrefs();
        $drift = [];
        foreach ($now as $page => $href) {
            $gate = AdminNav::gateOf($href);
            if (array_key_exists($href, self::CHANGED)) {
                if ($gate !== self::CHANGED[$href]) $drift[] = "$href should be on `" . self::CHANGED[$href] . "`, is " . var_export($gate, true);
                continue;
            }
            $this->assertArrayHasKey($href, self::BEFORE, "$page ($href) is new to the console and unaccounted for");
            if ($gate !== self::BEFORE[$href]) {
                $drift[] = sprintf('%s moved from %s to %s', $href, var_export(self::BEFORE[$href], true), var_export($gate, true));
            }
        }
        $this->assertSame([], $drift, "an access change rode along inside the navigation:\n  " . implode("\n  ", $drift));

        // And every page the old console had is still named somewhere — unless it was
        // retired on purpose, which is a forwarding address, never a silent disappearance.
        $missing = array_diff(array_keys(self::BEFORE), array_values($now), array_keys(self::RETIRED));
        foreach (self::RETIRED as $href => $to) {
            $this->assertNotContains($href, array_values($now), "$href is retired and is in the nav again");
        }
        $this->assertSame([], array_values($missing), 'pages vanished from the console');
    }

    public function test_the_health_gate_is_exactly_the_one_the_owner_approved(): void
    {
        $this->assertSame(['superadmin', 'admin', 'viewer'], Permissions::MATRIX['health']);
        // The configuration-changing actions on those pages did not move with them.
        foreach (['/admin/settings/mail/sending', '/admin/settings/mail/rules', '/admin/settings/providers/send-test'] as $p) {
            $this->assertSame('health', Permissions::sectionForPath($p), $p);
        }
        $routes = (string) file_get_contents(dirname(__DIR__, 2) . '/src/routes.php');
        $from = strpos($routes, '// ── HEALTH: READ BY superadmin, admin AND viewer');
        $this->assertNotFalse($from, 'the health route group is gone');
        $group = substr($routes, (int) $from, (int) strpos($routes, '});', (int) $from) - (int) $from);
        foreach (['/providers', '/providers/run', '/mail', '/mail/diagnose'] as $read) {
            $this->assertStringContainsString("'{$read}'", $group, "$read did not move to health");
        }
        foreach (['send-test', '/mail/sending', '/mail/rules', '/mail/use-env', 'rotate', '/lift'] as $write) {
            $this->assertStringNotContainsString($write, $group, "$write rode along into the health group");
        }
    }

    // ══ the shape §2.2 draws ══════════════════════════════════════════════════

    public function test_the_groups_are_the_handoffs_in_its_order_and_words(): void
    {
        $got = [];
        foreach (AdminNav::groups() as $g) $got[$g['label']] = array_column($g['items'], 'label');

        // AdminConsole v2's rail (README §10b), in its order and words. Its Workspace group
        // Inbox and Check-in are pages not built yet; each joins this list the day it is
        // routed (Calendar sits above the groups; Contacts joined 26 Oct 2026).
        // Regrouped 30 Nov 2026 (see AdminNav's note above GROUPS): an edition's lifecycle
        // first, Nominees back in the rail, the shop its own group, "Organisation" → System.
        $this->assertSame([
            'Awards'    => ['Programmes', 'Nominations', 'Nominees', 'Shortlists', 'Judges', 'Result release'],
            'Engage'    => ['Events', 'Challenges', 'Giving', 'Volunteers'],
            'Audience'  => ['Members', 'Contacts', 'Forms', 'Broadcasts'],
            'Content'   => ['Posts', 'Media', 'Announcements', 'Moderation'],
            'Shop'      => ['Shop orders', 'Products'],
            'Money'     => ['Payments', 'Refunds', 'Champions', 'Payouts', 'Finance', 'Ads'],
            'Insights'  => ['Analytics', 'All data'],
            'System'    => ['Alerts', 'Integrations', 'Audit log', 'Team', 'Settings', 'Handbook'],
        ], $got);
        $this->assertSame('Home', AdminNav::home()['label']);
    }

    public function test_no_page_appears_twice_and_every_href_is_an_admin_path(): void
    {
        $pages = AdminNav::pages();
        $this->assertSame(array_values(array_unique($pages)), $pages, 'a page is named twice');
        $hrefs = array_values(AdminNav::hrefs());
        $this->assertSame(array_values(array_unique($hrefs)), $hrefs, 'two entries open the same page');
        foreach (AdminNav::hrefs() as $page => $href) {
            $this->assertStringStartsWith('/admin/', $href, "$page points outside the admin");
        }
    }

    /** Every href is a route the router actually serves — asked of Slim, not parsed. */
    public function test_every_link_is_a_registered_route(): void
    {
        $b = new \DI\ContainerBuilder();
        $b->addDefinitions(require dirname(__DIR__, 2) . '/config/container.php');
        \Slim\Factory\AppFactory::setContainer($b->build());
        $app = \Slim\Factory\AppFactory::create();
        (require dirname(__DIR__, 2) . '/src/routes.php')($app);

        $gets = [];
        foreach ($app->getRouteCollector()->getRoutes() as $r) {
            if (in_array('GET', $r->getMethods(), true)) $gets[$r->getPattern()] = true;
        }
        foreach (AdminNav::hrefs() as $page => $href) {
            $this->assertArrayHasKey($href, $gets, "$page → $href is in the nav and not a GET route");
        }
        $this->assertArrayHasKey('/admin/alerts', $gets);
    }

    public function test_every_icon_the_nav_names_is_in_the_sprite(): void
    {
        $sprite = (string) file_get_contents(dirname(__DIR__, 2) . '/templates/admin/partials/nav-icons.twig');
        $icons = ['home', 'sidebar', 'search', 'assistant', 'list', 'spark', 'more', 'plus', 'bell'];   // the shell's own
        foreach (AdminNav::railItems() as $i) $icons[] = $i['icon'];
        foreach (AdminNav::elsewhere() as $e) $icons[] = $e['icon'];
        foreach (HomeBoard::shortcuts('superadmin') as $t) $icons[] = $t['icon'];
        foreach (array_unique($icons) as $icon) {
            $this->assertStringContainsString("id=\"ic-{$icon}\"", $sprite, "no icon for {$icon}");
        }
    }

    public function test_a_group_holds_no_more_than_a_dozen_and_none_is_empty(): void
    {
        foreach (AdminNav::groups() as $g) {
            $this->assertNotSame([], $g['items'], "{$g['label']} is empty");
            $this->assertLessThanOrEqual(12, count($g['items']), "{$g['label']} is a list, not a group");
        }
    }

    // ══ a role never sees a page it cannot open ══════════════════════════════

    /** Run the real guard over a path for a role: does it let the request through? */
    private function guardLets(string $role, string $href): bool
    {
        $_SESSION['admin_role'] = $role;
        $req = (new ServerRequestFactory())->createServerRequest('GET', $href);
        $passed = false;
        $handler = new class($passed) implements RequestHandlerInterface {
            public function __construct(private bool &$hit) {}
            public function handle(ServerRequestInterface $r): ResponseInterface { $this->hit = true; return new Response(200); }
        };
        (new SectionGuardMiddleware())($req, $handler);
        unset($_SESSION['flash_error']);
        return $passed;
    }

    public function test_can_open_is_the_guards_own_answer_for_every_page_and_role(): void
    {
        foreach (self::ROLES as $role) {
            foreach (array_merge(AdminNav::hrefs(), ['alerts' => '/admin/alerts']) as $href) {
                $this->assertSame($this->guardLets($role, $href), Permissions::canOpen($role, $href),
                    "the nav and the guard disagree about $role on $href");
            }
        }
    }

    public function test_no_surface_offers_a_role_a_page_it_cannot_open(): void
    {
        ConsoleAlerts::reset();
        HomeBoard::resetAll();
        foreach (self::ROLES as $role) {
            $offered = [];
            $nav = AdminNav::forRole($role);
            if ($nav['home']) $offered[] = $nav['home']['href'];
            foreach ($nav['groups'] as $g) foreach ($g['items'] as $i) {
                $offered[] = $i['href'];
                foreach ($i['children'] as $c) $offered[] = $c['href'];
            }
            foreach (AdminNav::destinations($role) as $d) $offered[] = $d['href'];
            foreach (AdminNav::sectionTabs($role, '/admin/events') as $r) $offered[] = $r['href'];
            foreach (HomeBoard::shortcuts($role) as $t) $offered[] = $t['href'];
            foreach (HomeBoard::board($role) as $b) $offered[] = $b['href'];
            if ($p = ConsoleAlerts::pill($role)) $offered[] = $p['href'];

            foreach (array_unique($offered) as $href) {
                $this->assertTrue($this->guardLets($role, (string) parse_url($href, PHP_URL_PATH)),
                    "$role was offered $href, which the guard refuses");
            }
        }
    }

    public function test_the_roles_see_different_rails_for_the_right_reasons(): void
    {
        $labels = static function (string $role): array {
            $out = [];
            foreach (AdminNav::forRole($role)['groups'] as $g) foreach ($g['items'] as $i) {
                $out[] = $i['label'];
                foreach ($i['children'] as $c) $out[] = $c['label'];
            }
            return $out;
        };
        $this->assertContains('Settings', $labels('superadmin'));
        $this->assertNotContains('Settings', $labels('admin'), 'an admin was offered configuration');
        $this->assertNotContains('Finance', $labels('moderator'), 'a moderator was offered money');
        $this->assertNotContains('Integrations', $labels('editor'), 'an editor was offered health');
        $this->assertContains('Integrations', $labels('viewer'), 'the viewer lost the owner-approved health pages');
        $this->assertContains('Email health', $labels('admin'));
        $this->assertNotContains('Settings', $labels('viewer'));
    }

    // ══ where a request is ═══════════════════════════════════════════════════

    public function test_a_request_finds_its_page_by_path_before_its_key(): void
    {
        $this->assertSame('review', AdminNav::current('/admin/nominations/review')['item']['page']);
        $n = AdminNav::current('/admin/nominations/42');
        $this->assertSame('review', $n['item']['page']);
        // A nomination's own page sits under the review list, now the only list of them.
        $this->assertSame('review', $n['page']['page']);
        // The integrations check passes `admin_page: settings`; the path wins.
        $this->assertSame('providers', AdminNav::current('/admin/settings/providers', 'settings')['item']['page']);
        $this->assertSame('mail-health', AdminNav::current('/admin/settings/mail/x')['page']['page']);
        // A child lights its parent in the rail and itself in the strip.
        $c = AdminNav::current('/admin/rubric');
        $this->assertSame('judges', $c['item']['page']);
        $this->assertSame('rubric', $c['page']['page']);
        $this->assertSame('dashboard', AdminNav::current('/admin')['item']['page']);
        $this->assertNull(AdminNav::current('/admin/nowhere')['item']);
    }

    public function test_the_section_tabs_are_the_item_and_its_children_and_never_one_tab(): void
    {
        $strip = AdminNav::sectionTabs('superadmin', '/admin/events');
        $this->assertSame(['events', 'event_leads', 'stand_presets', 'registrations'], array_column($strip, 'page'));
        $this->assertTrue($strip[0]['on']);
        // A tab drops its parent's word; the page keeps its full name everywhere else.
        $this->assertSame(['Events', 'Leads', 'Stand presets', 'Registrations'], array_column($strip, 'label'));
        $this->assertSame('Event registrations', $strip[3]['title']);
        $this->assertSame([], AdminNav::sectionTabs('superadmin', '/admin/challenges'), 'a lone page drew a strip');
        // A moderator on Interviews: the questionnaires are theirs.
        $this->assertContains('questionnaires', array_column(AdminNav::sectionTabs('moderator', '/admin/interviews'), 'page'));
    }

    /**
     * A tab is a word or two (NN/g, "Tabs, used right"): the bar sits on one line at a desktop
     * width only while every label is short, and a long one is usually the parent's name typed
     * again ("Shop till" under Shop orders). Three words is the ceiling; give a child a `tab`.
     */
    public function test_every_section_tab_label_is_three_words_at_most(): void
    {
        $long = [];
        foreach (AdminNav::groups() as $g) foreach ($g['items'] as $it) {
            foreach (array_merge([$it], $it['children'] ?? []) as $p) {
                $w = $p['tab'] ?? $p['label'];
                if (str_word_count($w) > 3) $long[] = $p['label'] . ' → "' . $w . '"';
            }
        }
        $this->assertSame([], $long);
    }

    /** The palette is generated from the same tree as the rail. */
    public function test_the_command_palette_is_generated_from_the_same_tree(): void
    {
        $layout = (string) file_get_contents(dirname(__DIR__, 2) . '/templates/admin/layout.twig');
        $pal = substr($layout, (int) strpos($layout, 'id="cnPalList"'));
        $pal = substr($pal, 0, (int) strpos($pal, '</ul>'));
        $this->assertStringContainsString('{% for d in shell.destinations %}', $pal,
            'the palette holds a hand-written list instead of looping the nav tree');
        $this->assertStringContainsString('{{ d.href }}', $pal);
    }

    /**
     * A child's gate is never wider than its parent's (30 Nov 2026). When a role can open a
     * child but not its parent, forRole() lifts the child into the rail on its own — which is
     * how an admin's rail came to carry eight unrelated items ("All data", "Legal",
     * "Operations scripts", Volunteers…) and an editor's Money group read "Shop orders" alone.
     * Asked of every role, so the next misplaced child fails here rather than in a rail.
     * Event registrations is the one accepted exception: it belongs with events by task, and a
     * moderator who checks people in should find it.
     */
    public function test_no_role_can_open_a_child_whose_parent_it_cannot_open(): void
    {
        $excused = ['registrations'];
        $bad = [];
        foreach (array_keys(\AfricaGates\Admin\Support\Permissions::ROLES) as $role) {
            foreach (AdminNav::groups() as $g) foreach ($g['items'] as $i) {
                if (\AfricaGates\Admin\Support\Permissions::canOpen($role, $i['href'])) continue;
                foreach ($i['children'] ?? [] as $c) {
                    if (in_array($c['page'], $excused, true)) continue;
                    if (\AfricaGates\Admin\Support\Permissions::canOpen($role, $c['href'])) $bad[] = "$role: {$c['label']} under {$i['label']}";
                }
            }
        }
        $this->assertSame([], $bad, 'these would be promoted into the rail on their own');
    }
}
