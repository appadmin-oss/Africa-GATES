<?php
declare(strict_types=1);

namespace Tests\Unit;

use AfricaGates\LoveExchange\Export;
use AfricaGates\LoveExchange\Ids;
use AfricaGates\LoveExchange\Needs;
use AfricaGates\LoveExchange\Operations;
use AfricaGates\LoveExchange\Roles;
use AfricaGates\LoveExchange\Tables;
use Illuminate\Database\Capsule\Manager as DB;
use Tests\TestCase;

/**
 * The move, rehearsed (plan §1B). Export every lx_ table and setting, empty them, import, and
 * every table must come back to the same checksum. A move first attempted on the day it is
 * needed is a project; one this test makes on every run is a non-event.
 */
final class LexExportRoundTripTest extends TestCase
{
    private function fill(): void
    {
        DB::table('gates_settings')->updateOrInsert(['key_name' => Operations::SETTING], ['value' => '1']);
        $station = (int) DB::table(Tables::STATIONS)->where('slug', 'ayobo')->value('id');
        foreach (['0803 123 4567', '0805 222 3333'] as $i => $phone) {
            $r = Needs::ask(['station_id' => $station, 'item' => 'uniform', 'summary' => 'School uniform for a child ' . ($i + 1),
                'name' => 'Person ' . ($i + 1), 'phone' => $phone, 'agree' => '1']);
            $this->assertTrue($r['ok']);
            Needs::check((int) DB::table(Tables::NEEDS)->where('ref', $r['ref'])->value('id'), 7);
        }
        Ids::next(Ids::NEED, 2025);   // a second year in the sequences, so (scope, year) ordering matters
        Roles::grant('v@example.org', Roles::VERIFIER, 'station', $station, 'gates:admin:1');
    }

    private function emptyAll(): void
    {
        foreach (array_reverse(Tables::ALL) as $t) DB::table($t)->delete();
        DB::table('gates_settings')->where('key_name', 'like', 'lx%')->delete();
    }

    public function test_export_then_import_into_an_empty_module_gives_back_every_table_exactly(): void
    {
        $this->fill();
        $before = Export::bundle();
        $this->assertGreaterThan(0, count($before['tables'][Tables::NEEDS]['rows']));
        $this->assertSame('1', $before['settings'][Operations::SETTING] ?? null);

        $this->emptyAll();
        [$ok, $msg] = Export::import(json_decode((string) json_encode($before), true));
        $this->assertTrue($ok, $msg);

        $after = Export::bundle();
        foreach ($before['tables'] as $t => $body) {
            $this->assertSame($body['sha256'], $after['tables'][$t]['sha256'], "$t came back different");
        }
        $this->assertSame($before['settings'], $after['settings']);
        $this->assertTrue(Operations::open());
    }

    /**
     * Honest about its reach: on SQLite the (scope, year) primary key returns these rows in key
     * order whatever the query asks, so ordering by `scope` alone ALSO passes here (checked by
     * reverting it). The order is held for MySQL, where it is not guaranteed — run the parity
     * suite (`scripts/mysql-parity.sh --filter Lex`) to exercise it.
     */
    public function test_the_checksum_does_not_depend_on_the_order_rows_come_back_in(): void
    {
        $this->fill();
        $seq = Export::bundle()['tables'][Tables::SEQUENCES];
        $this->assertSame($seq['sha256'], Export::digest($seq['rows']));
        // Ordered by (scope, year): the 2025 row comes before the 2026 one within ND.
        $nd = array_values(array_filter($seq['rows'], static fn ($r) => $r['scope'] === 'ND'));
        $this->assertSame([2025, 2026], array_map(static fn ($r) => (int) $r['year'], $nd));
    }

    public function test_an_import_refuses_a_full_module_and_a_damaged_bundle(): void
    {
        $this->fill();
        $bundle = Export::bundle();
        [$ok, $msg] = Export::import($bundle);
        $this->assertFalse($ok, 'never merged into a Love Exchange that already holds rows');
        $this->assertStringContainsString('already holds rows', $msg);

        $this->emptyAll();
        $bad = $bundle;
        $bad['tables'][Tables::NEEDS]['rows'][0]['summary'] = 'Changed in transit';
        [$ok, $msg] = Export::import($bad);
        $this->assertFalse($ok);
        $this->assertStringContainsString('checksum', $msg);
        $this->assertSame(0, DB::table(Tables::NEEDS)->count(), 'a refused import writes nothing');

        $alien = $bundle;
        $alien['tables']['gates_users'] = ['sha256' => Export::digest([]), 'rows' => []];
        [$ok] = Export::import($alien);
        $this->assertFalse($ok, 'a table Love Exchange does not own');
    }
}
