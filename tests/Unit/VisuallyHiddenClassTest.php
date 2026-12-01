<?php
declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * `.sr-only` is defined in the judge console's a11y.css and the admin console's console.css, and
 * NOWHERE the public shell loads. On a public page it hides nothing: the Love Station queue drew a
 * "Note" label beside every one of its fields, the dashboard a stray "At a glance" and "Station",
 * and two organisation-console table captions printed above their tables — each read as a design
 * choice rather than a missing class, which is why it lasted. The public shell's class is `.ag-sr`.
 *
 * So a template outside the two consoles that says `sr-only` must also say `ag-sr` (a partial shared
 * with a console, like partials/viz.twig, carries both). And the reverse holds inside the admin
 * console, which loads console.css and never shell.css: there `ag-sr` hides nothing. Fixing the
 * public pages once swept the admin Love Exchange screen along with them and made its labels show.
 */
final class VisuallyHiddenClassTest extends TestCase
{
    public function test_no_public_template_relies_on_a_class_its_layout_does_not_load(): void
    {
        $this->assertSame([], self::offenders(dirname(__DIR__, 2) . '/templates'));
    }

    public function test_no_admin_template_relies_on_the_public_class(): void
    {
        $root = dirname(__DIR__, 2) . '/templates/admin';
        $bad = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if (!str_ends_with((string) $f, '.twig')) continue;
            preg_match_all('/class="([^"]*)"/', (string) file_get_contents((string) $f), $m);
            foreach ($m[1] as $cls) {
                $c = preg_split('/\s+/', trim($cls)) ?: [];
                if (in_array('ag-sr', $c, true) && !in_array('sr-only', $c, true)) { $bad[] = substr((string) $f, strlen($root) + 1); break; }
            }
        }
        sort($bad);
        $this->assertSame([], $bad, 'the admin console loads console.css, where only sr-only hides');
    }

    /** The detector, run over planted text: it must name the break and pass the repair. */
    public function test_the_sweep_names_a_break(): void
    {
        $this->assertSame(1, self::hits('<label class="sr-only" for="x">Note</label>'));
        $this->assertSame(1, self::hits('<h2 class="lxf__h2 sr-only">x</h2>'));
        $this->assertSame(0, self::hits('<caption class="ag-sr sr-only">x</caption>'));
        $this->assertSame(0, self::hits('<label class="ag-sr">x</label>'));
    }

    /** @return list<string> */
    private static function offenders(string $root): array
    {
        $out = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            $rel = substr((string) $f, strlen($root) + 1);
            if (!str_ends_with($rel, '.twig') || str_starts_with($rel, 'admin/') || str_starts_with($rel, 'judge/')) continue;
            if (self::hits((string) file_get_contents((string) $f)) > 0) $out[] = $rel;
        }
        sort($out);
        return $out;
    }

    private static function hits(string $html): int
    {
        preg_match_all('/class="([^"]*)"/', $html, $m);
        $n = 0;
        foreach ($m[1] as $cls) {
            $c = preg_split('/\s+/', trim($cls)) ?: [];
            if (in_array('sr-only', $c, true) && !in_array('ag-sr', $c, true)) $n++;
        }
        return $n;
    }
}
