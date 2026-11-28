<?php
declare(strict_types=1);

namespace Tests\Unit;

use AfricaGates\Support\AssetBundle;
use Tests\TestCase;

/**
 * The CSS bundle: correctness first, bytes second.
 *
 * Bundling is a performance change that can only pay off if it is byte-for-byte
 * behaviourally identical to the fifteen stylesheets it replaces. Every test here exists
 * because getting one of these wrong produces a site that looks broken on production and
 * fine on any machine that has not run the build:
 *
 *   • MINIFIER CORRECTNESS. The first implementation dropped the space after `+`, which
 *     is harmless in a selector and INVALID inside `calc()` — it produced three
 *     occurrences of `calc(100% +0.5rem)` in the real bundle, each of which a browser
 *     discards, silently collapsing whatever it sized. Found by grepping the built file,
 *     not by reading the code.
 *   • CASCADE ORDER. Concatenating in a different order changes which rules apply.
 *     (`a11y.css` used to be held last so its WCAG corrections won; it left the public
 *     bundle with the legacy sheets on 3 Oct 2026 — see docs/handoff/DESTROYED.md.)
 *   • THE TEMPLATE FALLBACK. It must list the same files in the same order, or the
 *     bundled and unbundled renderings differ.
 *   • STALENESS. An edited source must fall back rather than serve the old bundle.
 */
class AssetBundleTest extends TestCase
{
    private string $root = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir() . '/afg-assets-' . bin2hex(random_bytes(5));
        foreach (AssetBundle::STYLESHEETS as $rel) {
            @mkdir($this->root . '/' . dirname($rel), 0775, true);
        }
    }

    protected function tearDown(): void
    {
        $this->rmrf($this->root);
        parent::tearDown();
    }

    private function rmrf(string $dir): void
    {
        if (!is_dir($dir)) return;
        foreach (scandir($dir) ?: [] as $e) {
            if ($e === '.' || $e === '..') continue;
            $p = $dir . '/' . $e;
            is_dir($p) ? $this->rmrf($p) : @unlink($p);
        }
        @rmdir($dir);
    }

    /** Write every declared source, each carrying a marker so order is observable. */
    private function seedSources(): void
    {
        foreach (AssetBundle::STYLESHEETS as $i => $rel) {
            file_put_contents(
                $this->root . '/' . $rel,
                "/* {$rel} */\n.marker-{$i} { content: \"{$i}\"; }\n"
            );
        }
    }

    private function built(): string
    {
        $url = AssetBundle::url($this->root);
        $this->assertNotNull($url, 'a bundle should be current right after a build');
        return (string) file_get_contents($this->root . '/' . ltrim($url, '/'));
    }

    // ── The minifier's one fatal mistake ────────────────────────────────────

    /**
     * `calc()` requires whitespace on BOTH sides of `+` and `-`. This is the regression
     * that shipped in the first draft and it is the reason this class's minifier is
     * described as conservative.
     */
    public function test_calc_expressions_keep_the_whitespace_the_spec_requires(): void
    {
        $cases = [
            'a{width:calc(100% + 0.5rem)}',
            'a{width:calc(100% - 2rem)}',
            'a{padding:calc(1.5rem + env(safe-area-inset-bottom, 0px))}',
            'a{width:calc(var(--x) + var(--y))}',
            'a{margin:calc(100vh - 2rem) calc(50% + 4px)}',
        ];
        foreach ($cases as $css) {
            $min = AssetBundle::minify($css);
            // Whitespace must survive on both sides of every + and - inside calc().
            $this->assertDoesNotMatchRegularExpression('~[0-9a-z%)] \+[0-9a-z.(]~i', $min,
                "lost the space AFTER + in: {$min}");
            $this->assertDoesNotMatchRegularExpression('~[0-9a-z%)]\+ [0-9a-z.(]~i', $min,
                "lost the space BEFORE + in: {$min}");
            $this->assertDoesNotMatchRegularExpression('~[0-9a-z%)] -[0-9a-z.(]~i', $min,
                "lost the space AFTER - in: {$min}");
        }
    }

    /** The real stylesheets, through the real minifier — the check that caught the bug. */
    public function test_the_projects_own_calc_expressions_survive_minification(): void
    {
        $root = dirname(__DIR__, 2) . '/public';
        $found = 0;
        foreach (AssetBundle::STYLESHEETS as $rel) {
            $path = $root . '/' . $rel;
            if (!is_file($path)) continue;
            $min = AssetBundle::minify((string) file_get_contents($path));
            $found += substr_count($min, 'calc(');
            $this->assertDoesNotMatchRegularExpression('~calc\([^)]*[0-9a-z%)] \+[0-9a-z.(]~i', $min,
                "{$rel}: minification produced an invalid calc()");
        }
        $this->assertGreaterThan(0, $found, 'the project does use calc() — this test must have something to check');
    }

    // ── Structural equivalence ──────────────────────────────────────────────

    /**
     * Minification must not change the STRUCTURE of the CSS, only its whitespace.
     * Brace balance is the cheapest total check: an unbalanced bundle silently discards
     * every rule after the break.
     */
    public function test_minification_preserves_structure_of_the_real_stylesheets(): void
    {
        $root = dirname(__DIR__, 2) . '/public';
        foreach (AssetBundle::STYLESHEETS as $rel) {
            $path = $root . '/' . $rel;
            if (!is_file($path)) continue;
            $raw = (string) preg_replace('~/\*.*?\*/~s', '', (string) file_get_contents($path));
            $min = AssetBundle::minify((string) file_get_contents($path));

            foreach (['{', '}', 'calc(', 'var(', '!important', 'url('] as $token) {
                $this->assertSame(substr_count($raw, $token), substr_count($min, $token),
                    "{$rel}: count of '{$token}' changed");
            }
            foreach (['@media', '@keyframes', '@supports', '@font-face'] as $at) {
                $this->assertSame(preg_match_all('~' . $at . '~', $raw), preg_match_all('~' . $at . '~', $min),
                    "{$rel}: count of '{$at}' changed");
            }
        }
    }

    public function test_a_comment_inside_a_string_is_not_treated_as_syntax(): void
    {
        // A `/*` inside a quoted value, and a `;` inside a data URI, are content — a
        // regex-based minifier eats both and truncates the declaration.
        $css = 'a{content:"/* not a comment */"}b{background:url("data:image/svg+xml;charset=utf8,<svg/>")}';
        $min = AssetBundle::minify($css);

        $this->assertStringContainsString('"/* not a comment */"', $min);
        $this->assertStringContainsString('data:image/svg+xml;charset=utf8', $min);
        $this->assertSame(2, substr_count($min, '{'));
    }

    public function test_comments_and_whitespace_are_actually_removed(): void
    {
        $min = AssetBundle::minify("/* a comment */\n.x {\n  color : red ;\n}\n\n\n.y { color: blue; }\n");

        $this->assertStringNotContainsString('a comment', $min);
        $this->assertStringNotContainsString("\n", $min);
        // The last semicolon in a block is optional.
        $this->assertStringNotContainsString(';}', $min);
    }

    public function test_a_bang_comment_is_kept_so_a_minified_stack_stays_navigable(): void
    {
        // The bundler writes `/*! assets/css/nav.css */` before each file. Losing those
        // makes 210 KiB of minified CSS unnavigable in devtools.
        $min = AssetBundle::minify("/*! keep me */\n/* drop me */\n.x{color:red}");

        $this->assertStringContainsString('/*! keep me */', $min);
        $this->assertStringNotContainsString('drop me', $min);
    }

    // ── Order, which is the cascade ─────────────────────────────────────────

    /**
     * The base before the components that specialise it. This block used to load last,
     * so components.css beat forms.css on every form on the site — at equal specificity a
     * page's sheet could never refine a shared component, and the rule that refined
     * `.ag-label` and `.ag-hint` read as shipped while nothing it said applied.
     *
     * It also had to load AFTER the legacy sheets it replaced (main.css, ui-overhaul.css,
     * professional.css, redesign-2026.css, aurora.css). Those left the bundle on 3 Oct
     * 2026 (docs/handoff/DESTROYED.md), so that half is gone; the order of the three
     * base sheets among themselves is what is left to hold, and it is the order
     * `layout/shell.twig` links them in.
     */
    public function test_the_base_layer_loads_before_every_component_sheet(): void
    {
        $list = AssetBundle::STYLESHEETS;
        $at   = static fn (string $rel): int => (int) array_search($rel, $list, true);

        foreach (['assets/css/tokens.css', 'assets/css/shell.css', 'assets/css/components.css'] as $base) {
            $this->assertContains($base, $list);
            foreach ($list as $i => $rel) {
                if (str_starts_with($rel, 'assets/css/components/')) {
                    $this->assertLessThan($i, $at($base), "{$base} loads after {$rel}, so it overrides it");
                }
            }
        }
        $this->assertLessThan($at('assets/css/shell.css'), $at('assets/css/tokens.css'),
            'the shell reads the size and motion tokens, so they must come first');
        $this->assertLessThan($at('assets/css/components.css'), $at('assets/css/shell.css'),
            'a component must be able to specialise the shell, so it comes after it');
    }

    public function test_sources_are_concatenated_in_the_declared_order(): void
    {
        $this->seedSources();
        $this->assertTrue(AssetBundle::build($this->root)['ok']);
        $bundle = $this->built();

        $previous = -1;
        foreach (AssetBundle::STYLESHEETS as $i => $rel) {
            $at = strpos($bundle, ".marker-{$i}");
            $this->assertIsInt($at, "{$rel} is missing from the bundle");
            $this->assertGreaterThan($previous, $at, "{$rel} is out of cascade order");
            $previous = $at;
        }
    }

    // ── Staleness: never serve CSS that does not match the source ───────────

    /**
     * A bundle built in another cascade ORDER is stale even though no stylesheet changed.
     * Moving the base layer ahead of the component sheets edited no CSS file, so the mtime
     * check passed and the old order would have kept being served. Simulated by the one
     * thing that differs: the order recorded at build time.
     */
    public function test_a_bundle_built_in_another_order_falls_back(): void
    {
        $this->seedSources();
        $this->assertTrue(AssetBundle::build($this->root)['ok']);
        $this->assertNotNull(AssetBundle::url($this->root));

        $path = $this->root . '/assets/dist/manifest.json';
        $m = json_decode((string) file_get_contents($path), true);
        $this->assertArrayHasKey('order', $m, 'the build does not record the order it was made in');

        $m['order'] = 'built-in-another-order';
        file_put_contents($path, json_encode($m));
        $this->assertNull(AssetBundle::url($this->root),
            'a reorder edits no source, and the bundle in the old order was still served');

        unset($m['order']);
        file_put_contents($path, json_encode($m));
        $this->assertNull(AssetBundle::url($this->root),
            'a manifest from before the order was recorded must fall back, not be trusted');
    }

    public function test_an_edited_source_falls_back_instead_of_serving_a_stale_bundle(): void
    {
        $this->seedSources();
        $this->assertTrue(AssetBundle::build($this->root)['ok']);
        $this->assertNotNull(AssetBundle::url($this->root));

        // Edit one source with a later mtime — the situation every developer creates.
        $edited = $this->root . '/assets/css/components.css';
        file_put_contents($edited, ".nav{color:hotpink}\n");
        touch($edited, time() + 30);
        clearstatcache();

        $this->assertNull(AssetBundle::url($this->root),
            'a source newer than the build must fall back — serving the old bundle is how '
            . 'a developer loses an hour to CSS that "does not apply"');
    }

    public function test_a_source_extracted_from_a_zip_with_an_OLDER_time_still_falls_back(): void
    {
        // How this site is deployed: a zip extracted in the host's file manager, which
        // restores each file's stored time. The new notice.css arrives OLDER than the bundle
        // built since the last deploy — and the pop-up's rules reached no visitor (27 Nov 2026).
        $this->seedSources();
        $this->assertTrue(AssetBundle::build($this->root)['ok']);
        $this->assertNotNull(AssetBundle::url($this->root));

        $edited = $this->root . '/assets/css/components.css';
        file_put_contents($edited, ".nav{color:hotpink}.ag-annc{display:grid}\n");
        touch($edited, time() - 86400 * 5);
        clearstatcache();
        $this->assertNull(AssetBundle::url($this->root), 'an older file with new rules must not be hidden by the old bundle');

        // And the same time to the second, with different content, is still a change.
        $this->assertTrue(AssetBundle::build($this->root)['ok']);
        $t = filemtime($edited);
        file_put_contents($edited, ".nav{color:hotpink}.ag-annc{display:grid;gap:8px}\n");
        touch($edited, $t);
        clearstatcache();
        $this->assertNull(AssetBundle::url($this->root), 'same second, different size');
    }

    public function test_a_manifest_without_a_signature_is_not_trusted(): void
    {
        $this->seedSources();
        $r = AssetBundle::build($this->root);
        $path = $this->root . '/assets/dist/manifest.json';
        $m = json_decode((string) file_get_contents($path), true);
        unset($m['sig']);
        file_put_contents($path, json_encode($m));
        $this->assertNull(AssetBundle::url($this->root), 'every bundle built before this fix is rebuilt once');
    }

    public function test_no_manifest_means_no_bundle(): void
    {
        $this->seedSources();
        $this->assertNull(AssetBundle::url($this->root), 'nothing built yet');
    }

    public function test_a_deleted_bundle_file_falls_back_even_with_a_manifest(): void
    {
        $this->seedSources();
        $r = AssetBundle::build($this->root);
        @unlink($this->root . '/' . ltrim((string) $r['file'], '/'));
        clearstatcache();

        $this->assertNull(AssetBundle::url($this->root));
    }

    // ── Rebuild behaviour ───────────────────────────────────────────────────

    public function test_an_unchanged_rebuild_keeps_the_same_url_so_caches_stay_valid(): void
    {
        $this->seedSources();
        $a = AssetBundle::build($this->root)['file'];
        $b = AssetBundle::build($this->root)['file'];

        $this->assertSame($a, $b,
            'the filename is a content hash — an unchanged rebuild must not invalidate '
            . 'every cached copy of a 210 KiB stylesheet');
    }

    public function test_changed_css_changes_the_url(): void
    {
        $this->seedSources();
        $a = AssetBundle::build($this->root)['file'];

        file_put_contents($this->root . '/assets/css/shell.css', ".shell{outline:3px solid red}\n");
        $b = AssetBundle::build($this->root)['file'];

        $this->assertNotSame($a, $b, 'changed CSS must produce a new URL, or nobody sees it');
    }

    public function test_superseded_bundles_are_pruned_but_not_from_under_a_page_already_drawn(): void
    {
        $this->seedSources();
        $first = AssetBundle::build($this->root)['file'];
        file_put_contents($this->root . '/assets/css/shell.css', ".x{color:red}\n");
        AssetBundle::build($this->root);

        // A page drawn a minute ago (a prefetched copy, the back button's, an open tab) still
        // names the old file; deleting it now draws that page with no styles at all.
        $this->assertFileExists($this->root . $first, 'the superseded bundle was deleted under pages that still name it');

        // A day on, it goes: assets/dist must not accumulate one file per build forever.
        touch($this->root . $first, time() - AssetBundle::KEEP_SUPERSEDED_SECONDS - 60);
        file_put_contents($this->root . '/assets/css/shell.css', ".y{color:red}\n");
        AssetBundle::build($this->root);
        $this->assertFileDoesNotExist($this->root . $first);
        $this->assertCount(2, glob($this->root . '/assets/dist/site.*.css') ?: [], 'the current one and the one it replaced today');
    }

    /** A deploy is not followed by an hour of separate stylesheets: the first page builds it. */
    public function test_the_first_page_after_a_change_builds_the_bundle_itself(): void
    {
        $this->seedSources();
        $this->assertNull(AssetBundle::url($this->root), 'nothing built yet');
        $url = AssetBundle::current($this->root);
        $this->assertNotNull($url, 'the page fell back instead of building');
        $this->assertSame($url, AssetBundle::url($this->root));

        // Edited since: the next page rebuilds rather than serving the old cascade — once the
        // attempt spacing has passed, so a failing build is not retried by every request.
        file_put_contents($this->root . '/assets/css/shell.css', ".z{color:red}\n");
        touch($this->root . '/assets/css/shell.css', time() + 5);
        @unlink($this->root . '/assets/dist/.build.lock');
        $again = AssetBundle::current($this->root);
        $this->assertNotNull($again);
        $this->assertNotSame($url, $again, 'a stale bundle was served after an edit');

        file_put_contents($this->root . '/assets/css/shell.css', ".w{color:red}\n");
        touch($this->root . '/assets/css/shell.css', time() + 10);
        $this->assertNull(AssetBundle::current($this->root), 'a build attempted on every request inside the minute');
    }

    public function test_a_missing_source_is_reported_but_does_not_fail_the_build(): void
    {
        $this->seedSources();
        @unlink($this->root . '/assets/css/components.css');

        $r = AssetBundle::build($this->root);

        $this->assertTrue($r['ok'], 'the remaining CSS is still worth bundling');
        $this->assertContains('assets/css/components.css', $r['missing'],
            'and the operator must be told, not left to notice');
    }

    // ── url() rebasing, so a future relative reference cannot break ─────────

    public function test_a_relative_url_is_rebased_to_survive_the_move_to_dist(): void
    {
        $this->seedSources();
        // A sheet referencing an image the way a future edit might.
        file_put_contents(
            $this->root . '/assets/css/components.css',
            ".n{background:url(../img/logo.svg)}\n"
        );
        AssetBundle::build($this->root);
        $bundle = $this->built();

        // assets/css + ../img/logo.svg  →  /assets/img/logo.svg
        $this->assertStringContainsString('url(/assets/img/logo.svg)', $bundle,
            'concatenation moves CSS to assets/dist/, so a relative url() must be rebased '
            . 'or it silently points at a file that is not there');
    }

    public function test_absolute_and_data_and_fragment_urls_are_left_alone(): void
    {
        $min = AssetBundle::minify('a{background:url("/assets/img/x.svg")}b{fill:url(#grad)}'
            . 'c{background:url(data:image/gif;base64,AA==)}d{background:url(https://cdn.test/x.png)}');

        foreach (['url("/assets/img/x.svg")', 'url(#grad)', 'data:image/gif;base64,AA==', 'https://cdn.test/x.png'] as $keep) {
            $this->assertStringContainsString($keep, $min);
        }
    }

    // ── It actually helps ───────────────────────────────────────────────────

    public function test_the_real_bundle_is_meaningfully_smaller_and_is_one_request(): void
    {
        $r = AssetBundle::build(dirname(__DIR__, 2) . '/public');

        $this->assertTrue($r['ok'], (string) $r['error']);
        $this->assertGreaterThan(1, $r['sources'], 'there must be several files to collapse');
        // Lighthouse estimated 13 KiB from minification alone; hand-written, generously
        // commented CSS gives far more than that. 15% is a floor, not a target.
        $this->assertGreaterThanOrEqual(15, $r['saved_pct'],
            'if minification is saving less than this, something has stopped working');
        $this->assertLessThan($r['raw'], $r['min']);
    }
}
