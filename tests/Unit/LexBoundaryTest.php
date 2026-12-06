<?php
declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Love Exchange must be able to leave (plan §1B: a new domain first, a separate deployment as an
 * option). That is only true while three things stay true, and each is a sweep here:
 *
 *   1. The module reaches the host only through its ports. Outside `Host/` — the one place the
 *      Africa GATES adapters live — no file names an `AfricaGates\` class that is not the
 *      module's own, except a short allowlist of host-neutral helpers, each with its reason.
 *   2. No table name is typed outside `Tables`, inside the module; and no `lx_` table is named
 *      anywhere in the host's code. A query spelled by hand is a query an export forgets.
 *   3. The module renders only its own templates.
 *
 * Each sweep was broken on purpose before it was trusted (an `AfricaGates\Services\Notifier`
 * use in Needs.php, a `DB::table('lx_needs')` in Launch.php, a `'pages/home.twig'` render in
 * PublicController, and an `lx_needs` query in a host service) and named the break each time.
 */
final class LexBoundaryTest extends TestCase
{
    /**
     * Host classes the module may use, and why. A helper belongs here only if it carries no
     * Africa GATES data and would be copied as-is into another deployment.
     */
    private const ALLOWED = [
        'AfricaGates\\Support\\SchemaHas'   => 'asks the database whether a table or column exists; no host data',
        'AfricaGates\\Support\\Slug'        => 'turns a name into a URL-safe slug; pure string work, no host data',
        'AfricaGates\\Support\\SchemaIndex' => 'creates an index portably; used by migrations only',
        'AfricaGates\\Support\\ClientIp'    => 'reads the caller\'s address off the request; no host data',
        'AfricaGates\\Support\\SiteUrl'     => 'the base URL of whatever site is serving the page',
        'AfricaGates\\Support\\DisplayTime' => 'the display time zone and formats; a setting, not host data',
        'AfricaGates\\Support\\Ics'         => 'builds a calendar file from the fields given to it',
        'AfricaGates\\Support\\Csv'         => 'writes a CSV row with formula cells neutralised; no host data',
    ];

    private static function root(): string
    {
        return dirname(__DIR__, 2);
    }

    /** @return array<string,string> path relative to the repo => contents, every PHP file in the module */
    private static function moduleFiles(bool $withHost): array
    {
        $out = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::root() . '/src/LoveExchange', \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if ($f->getExtension() !== 'php') continue;
            $rel = substr($f->getPathname(), strlen(self::root()) + 1);
            if (!$withHost && str_starts_with($rel, 'src/LoveExchange/Host/')) continue;
            $out[$rel] = (string) file_get_contents($f->getPathname());
        }
        ksort($out);
        return $out;
    }

    /** The file with its comments removed: prose may name a host class or a table, and is not a use of either. */
    private static function code(string $php): string
    {
        $code = '';
        foreach (token_get_all($php) as $t) {
            if (is_array($t) && in_array($t[0], [T_COMMENT, T_DOC_COMMENT], true)) continue;
            $code .= is_array($t) ? $t[1] : $t;
        }
        return $code;
    }

    /** @return list<string> every host class a file names, through `use` or fully qualified */
    public static function hostClassesIn(string $php): array
    {
        $code = self::code($php);
        preg_match_all('/\\\\?(AfricaGates(?:\\\\[A-Za-z_][A-Za-z0-9_]*)+)/', $code, $m);
        $found = [];
        foreach ($m[1] as $cls) {
            if (str_starts_with($cls, 'AfricaGates\\LoveExchange')) continue;
            $found[$cls] = true;
        }
        return array_keys($found);
    }

    public function test_the_module_reaches_the_host_only_through_its_ports(): void
    {
        $bad = [];
        foreach (self::moduleFiles(false) as $rel => $php) {
            foreach (self::hostClassesIn($php) as $cls) {
                if (!isset(self::ALLOWED[$cls])) $bad[] = "$rel names $cls";
            }
        }
        $this->assertSame([], $bad, "Outside Host/, Love Exchange may use only its own classes and the allowlisted helpers.\n"
            . "Add a port (src/LoveExchange/Port) and a Gates adapter (Host/) instead of reaching into the host.");
    }

    public function test_the_detector_names_a_reach_and_ignores_prose(): void
    {
        $this->assertSame(['AfricaGates\\Services\\Notifier'], self::hostClassesIn("<?php\nuse AfricaGates\\Services\\Notifier;\n"));
        $this->assertSame(['AfricaGates\\Services\\OtpService'], self::hostClassesIn("<?php\n\$x = new \\AfricaGates\\Services\\OtpService();\n"));
        $this->assertSame([], self::hostClassesIn("<?php\n/** Replaces AfricaGates\\Services\\Notifier. */\nfinal class X {}\n"));
        $this->assertSame([], self::hostClassesIn("<?php\nuse AfricaGates\\LoveExchange\\Needs;\n"));
    }

    public function test_no_table_is_named_outside_Tables_inside_the_module(): void
    {
        $bad = [];
        foreach (self::moduleFiles(false) as $rel => $php) {
            if ($rel === 'src/LoveExchange/Tables.php') continue;
            $php = self::code($php);
            if (preg_match_all('/DB::table\(\s*[\'"]([^\'"]+)[\'"]/', $php, $m)) {
                foreach ($m[1] as $t) $bad[] = "$rel: DB::table('$t')";
            }
            // A table name in a query's TABLE position (a join, raw SQL). Not any string: the
            // throttle's action keys are spelled `lx_waitlist` too, and they are not tables.
            if (preg_match_all('/(?:->(?:join|leftJoin|from|table)\(\s*|\b(?:FROM|JOIN|INTO|UPDATE)\s+)[\'"]?((?:gates_)?lx_(?:programmes|regions|stations|receivers|needs|offers|waitlist|roles|sequences|events|outbox|verifications|approvals|reports|place_centres))\b/i', $php, $m)) {
                foreach ($m[1] as $t) $bad[] = "$rel: '$t'";
            }
        }
        $this->assertSame([], $bad, 'Name a Love Exchange table through LoveExchange\\Tables, so an export cannot miss it.');
    }

    public function test_the_host_never_queries_a_Love_Exchange_table(): void
    {
        $bad = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::root() . '/src', \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if ($f->getExtension() !== 'php') continue;
            $rel = substr($f->getPathname(), strlen(self::root()) + 1);
            if (str_starts_with($rel, 'src/LoveExchange/')) continue;
            $php = self::code((string) file_get_contents($f->getPathname()));
            if (preg_match('/[\'"](?:gates_)?lx_(?:programmes|regions|stations|receivers|needs|offers|waitlist|roles|sequences|events|outbox|verifications|approvals|reports|place_centres)\b/', $php, $m)) {
                $bad[] = "$rel: {$m[0]}";
            }
        }
        $this->assertSame([], $bad, 'The host hears about Love Exchange through its outbox (LoveExchange\\Events::undelivered), never by joining its tables.');
    }

    public function test_the_module_renders_only_its_own_templates(): void
    {
        $bad = [];
        foreach (self::moduleFiles(true) as $rel => $php) {
            if (!preg_match_all('/[\'"]([A-Za-z0-9_\/.-]+\.twig)[\'"]/', $php, $m)) continue;
            foreach ($m[1] as $tpl) {
                if (!str_starts_with($tpl, 'love-exchange/') && $tpl !== 'admin/love-exchange.twig') $bad[] = "$rel renders $tpl";
            }
        }
        $this->assertSame([], $bad, 'Love Exchange renders templates/love-exchange/* and admin/love-exchange.twig only.');
    }

    public function test_every_allowlisted_helper_exists_and_has_a_reason(): void
    {
        foreach (self::ALLOWED as $cls => $why) {
            $this->assertTrue(class_exists($cls), "$cls is allowlisted but does not exist; remove it from the list.");
            $this->assertGreaterThan(10, strlen($why));
        }
    }
}
