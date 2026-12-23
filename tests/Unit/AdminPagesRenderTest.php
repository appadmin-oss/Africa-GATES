<?php
declare(strict_types=1);

namespace Tests\Unit;

use AfricaGates\Services\DemoSeeder;
use DI\ContainerBuilder;
use Illuminate\Database\Capsule\Manager as DB;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Tests\TestCase;

/**
 * Every admin page a superadmin can open renders — none answers 500.
 *
 * Asked of the router, not of a list: every GET route under /admin, over the seeded sandbox
 * (real programmes, nominees, nominations, interviews), with a record page opened for the
 * first rows of the table its path names. A page that 500s only once it has data is the
 * shape this catches; a list of pages somebody remembered would not.
 *
 * What it cannot see, stated rather than implied: POSTs, pages keyed on something the
 * sandbox does not mint (those are counted, and the count may only fall), and anything that
 * fails only under MySQL — run it through scripts/mysql-parity.sh for that.
 *
 * Three things made the first draft of this lie, each worth knowing:
 *   · /admin/logout is a GET, and visiting it signs the test out — every page after it
 *     "passed" as a redirect to the login screen. Sign-in routes are skipped and the session
 *     is restored before every request.
 *   · `{id:[0-9]+}` contains a `[`, so a test for the optional-segment form must look for
 *     `[/`, not for `[` — or it skips every record page while reporting a clean pass.
 *   · A 302 is not a pass. The test asserts how many pages actually rendered.
 */
final class AdminPagesRenderTest extends TestCase
{
    /** Pages keyed on something the sandbox does not mint. May only fall. */
    private const UNREACHED_CEILING = 38;

    public function test_every_admin_page_renders_for_a_superadmin(): void
    {
        $id = (int) DB::table('gates_admins')->insertGetId(['email' => 'pages@render.test', 'name' => 'Render',
                                                           'role' => 'superadmin', 'is_active' => 1]);
        $signIn = static function () use ($id): void {
            $_SESSION['admin_id'] = $id; $_SESSION['admin_role'] = 'superadmin'; $_SESSION['admin_name'] = 'Render';
            $_SESSION['csrf_token'] = 'render';
        };
        $signIn();

        $b = new ContainerBuilder();
        $b->addDefinitions(require dirname(__DIR__, 2) . '/config/container.php');
        AppFactory::setContainer($b->build());
        $app = AppFactory::create();
        (require dirname(__DIR__, 2) . '/src/routes.php')($app);
        $app->addRoutingMiddleware();
        $app->addErrorMiddleware(false, false, false);

        DemoSeeder::seed($id);
        // The member support route has a real record to render, rather than raising the unreachable ceiling.
        DB::table('gates_users')->insert(['name' => 'Render Member', 'email' => 'render-member@example.test',
            'points' => 0, 'status' => 'active', 'email_verified' => 1, 'created_at' => date('Y-m-d H:i:s')]);
        // A site event, so the event pages under /admin/events/{id} have one to draw. (The lead
        // console is not here any more: a lead is a member account at /lead.)
        DB::table('gates_site_events')->insertGetId(['slug' => 'render-night', 'title' => 'Render night', 'status' => 'published',
                                                     'event_date' => date('Y-m-d 18:00:00', strtotime('+10 days')), 'created_at' => date('Y-m-d H:i:s')]);
        // An ad campaign posted by staff, so /admin/ads/{id} renders one rather than raising the ceiling.
        if (\AfricaGates\Services\Ads\AdStaff::ready()) {
            \AfricaGates\Services\Ads\AdStaff::post($id, ['source' => 'house', 'placements' => ['discover'], 'days' => '7',
                'headline' => 'Nominations are open', 'body' => 'Put forward somebody who deserves it.', 'cta' => 'learn_more',
                'url' => '/nominate'], '/uploads/ads/render.jpg');
        }
        // A paid shop order, so /admin/shop/orders/{id} (the order page, its refunds and history)
        // renders one rather than raising the ceiling.
        DB::table('gates_orders')->insert(['reference' => 'AFG-SHP-render1', 'email' => 'render-buyer@example.test',
            'name' => 'Render Buyer', 'address' => 'Lagos', 'subtotal_naira' => 9000, 'status' => 'paid',
            'provider' => 'paystack', 'created_at' => date('Y-m-d H:i:s'),
            'items_json' => json_encode([['slug' => 'render-tee', 'name' => 'Tee', 'qty' => 1, 'drawn' => 1, 'variant_id' => 0, 'line_total' => 9000]])]);
        // And a product, so its stock ledger (/admin/shop/products/{id}/stock) renders too.
        DB::table('gates_products')->insert(['slug' => 'render-tee', 'name' => 'Tee', 'price_naira' => 9000,
            'stock' => 4, 'is_active' => 1]);
        // A partner's appeal carrying a gift shop, so its price editor
        // (/admin/partner-orgs/appeal/{id}/shop) renders one rather than raising the ceiling.
        $po = DB::table('gates_partner_orgs')->insertGetId(['slug' => 'render-partner', 'name' => 'Render Partner',
            'status' => 'approved', 'platform_fee_bps' => 0]);
        DB::table('gates_org_campaigns')->insert(['org_id' => $po, 'slug' => 'christmas', 'title' => 'Render Christmas',
            'target_naira' => 100000, 'shortfall_policy' => 'same_purpose', 'status' => 'live', 'created_at' => date('Y-m-d H:i:s'),
            'gift_shop_json' => json_encode(\AfricaGates\Services\GiftShop::loveExchangeChristmas())]);
        // An announcement card, so /admin/announcements/{id} and its preview render one.
        if (\AfricaGates\Services\Announcements\Announcements::ready()) {
            \AfricaGates\Services\Announcements\Announcements::save(['title' => 'Voting closes on Friday', 'line' => 'Two days to back your people.',
                'action_label' => 'Vote now', 'action_url' => '/vote', 'audience' => 'everyone', 'frequency' => 'once'], null, $id);
        }
        // A same-named second nominee, so the duplicate tooling has something to show.
        $n = DB::table('gates_nominees')->orderBy('id')->first();
        if ($n) DB::table('gates_nominees')->insert(['category_id' => $n->category_id, 'name' => $n->name, 'status' => 'approved']);

        // One award certificate, so its PDF, its edition's ZIP and each sample design are drawn.
        $cy = DB::table('gates_award_cycles')->orderBy('id')->value('id');
        DB::table('gates_certificates')->insert(['code' => 'AG-2026-K7QM-R4XW', 'active_key' => 'render', 'cycle_id' => $cy, 'tier' => 'winner',
            'recipient_name' => 'Render Winner', 'category_title' => 'Teacher', 'programme_title' => 'Render Award', 'edition' => '1st Edition',
            'cycle_year' => 2026, 'community_pct' => 45, 'issued_by' => 'test', 'issued_at' => date('Y-m-d H:i:s'), 'email_status' => 'no_email']);

        $failed = []; $rendered = 0; $unreached = 0;
        foreach ($app->getRouteCollector()->getRoutes() as $r) {
            if (!in_array('GET', $r->getMethods(), true)) continue;
            $p = $r->getPattern();
            if (!str_starts_with($p, '/admin') || preg_match('~^/admin/(logout|login|magic)~', $p)) continue;

            $paths = [$p];
            if (str_contains($p, '{')) {
                if (preg_match_all('/\{[^}]+\}/', $p) !== 1 || preg_match('~\[/~', $p)
                    || !preg_match('~/([a-z_-]+)/\{(id|ref|tier)[^}]*\}~', $p, $seg)) { $unreached++; continue; }
                $vals = $this->rowsFor($seg[1], $seg[2] === 'ref' ? 'reference' : 'id');
                if ($vals === []) { $unreached++; continue; }
                $paths = array_map(static fn ($v) => (string) preg_replace('/\{[^}]+\}/', (string) $v, $p), $vals);
            } elseif (str_contains($p, '[')) {
                $unreached++;
                continue;
            }

            foreach ($paths as $path) {
                $signIn();
                try {
                    $code = $app->handle((new ServerRequestFactory())->createServerRequest('GET', $path))->getStatusCode();
                } catch (\Throwable $e) {
                    $failed[] = $path . ' threw ' . get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 200);
                    continue;
                }
                if ($code >= 500) $failed[] = $path . ' answered ' . $code;
                if ($code === 200) $rendered++;
            }
        }

        $this->assertSame([], $failed, "admin pages that fail:\n" . implode("\n", $failed));
        $this->assertGreaterThan(80, $rendered, 'pages actually rendered — a redirect to the login screen is not a pass');
        $this->assertLessThanOrEqual(self::UNREACHED_CEILING, $unreached, 'record pages the sandbox cannot reach may only fall');
    }

    /** @return list<int|string> the first rows of the table a path segment names */
    private function rowsFor(string $segment, string $column): array
    {
        if ($segment === 'profiles') return DB::table('gates_nominees')->orderBy('id')->limit(3)->pluck('id')->all();
        // The four certificate designs, and an edition's certificates (/admin/certificates/cycle/{id}.zip).
        if ($segment === 'sample') return \AfricaGates\Services\CertificateService::TIERS;
        if ($segment === 'cycle') return DB::table('gates_certificates')->limit(1)->pluck('cycle_id')->all();
        // An award programme's table carries its prefix; its edition pages hang off the id.
        if ($segment === 'programmes') return DB::table('gates_award_programmes')->orderBy('id')->limit(3)->pluck('id')->all();
        // A site event's pages (the public calendar's table): /admin/events/{id}/… hangs off it.
        if ($segment === 'event' || $segment === 'events') return DB::table('gates_site_events')->orderBy('id')->limit(3)->pluck('id')->all();
        // /admin/ads/{id} is a CAMPAIGN; gates_ads holds the ads inside one.
        if ($segment === 'ads') return DB::table('gates_ad_campaigns')->orderBy('id')->limit(3)->pluck('id')->all();
        // /admin/partner-orgs/appeal/{id}/… is a partner's appeal.
        if ($segment === 'appeal') return DB::table('gates_org_campaigns')->orderBy('id')->limit(3)->pluck('id')->all();
        $base = str_replace('-', '_', $segment);
        foreach (['gates_' . $base, 'gates_' . rtrim($base, 's'), 'gates_' . $base . 's'] as $t) {
            try {
                $v = DB::table($t)->orderBy('id')->limit(3)->pluck($column)->all();
                if ($v !== []) return $v;
            } catch (\Throwable) {}
        }
        return [];
    }
}
