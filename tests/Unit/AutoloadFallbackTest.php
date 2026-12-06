<?php
declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Production's vendor/ was built elsewhere with an authoritative class map, so every class added
 * after that build was "not found" while its file sat in src/ (6 Dec 2026: LoveExchange\Network,
 * a 500 on every Love Exchange page). config/autoload-fallback.php answers for those. These hold
 * that it does, and that every door into the application loads it.
 */
final class AutoloadFallbackTest extends TestCase
{
    private static function root(): string { return dirname(__DIR__, 2); }

    public function test_a_class_missing_from_an_authoritative_map_is_still_found(): void
    {
        $script = <<<'PHP'
$root = getenv('ROOT');
require $root . '/vendor/composer/ClassLoader.php';
$l = new Composer\Autoload\ClassLoader();
$l->addPsr4('AfricaGates\\', $root . '/src');
$l->setClassMapAuthoritative(true);
$l->register(true);
echo class_exists('AfricaGates\\Support\\Slug') ? 'Y' : 'N';
require $root . '/config/autoload-fallback.php';
echo class_exists('AfricaGates\\Support\\Slug') ? 'Y' : 'N';
echo class_exists('AfricaGates\\No\\SuchClass') ? 'Y' : 'N';
PHP;
        $out = shell_exec('ROOT=' . escapeshellarg(self::root()) . ' ' . escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($script));
        $this->assertSame('NYN', $out, 'not found before the fallback (the production fault), found after it, and nothing invented');
    }

    public function test_every_entry_point_that_loads_vendor_loads_the_fallback(): void
    {
        $bad = [];
        foreach (['public/index.php', 'bin/console', 'database/bootstrap.php', 'cron/maintenance.php', 'cron/recalculate-cpi.php', 'cron/aggregate-dashboard.php'] as $rel) {
            $php = (string) file_get_contents(self::root() . '/' . $rel);
            if (!str_contains($php, "config/autoload-fallback.php")) $bad[] = $rel;
        }
        $this->assertSame([], $bad);
    }
}
