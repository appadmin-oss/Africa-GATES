<?php
declare(strict_types=1);

namespace Tests\Unit;

use AfricaGates\LoveExchange\Ids;
use AfricaGates\LoveExchange\Receivers;
use AfricaGates\Support\SchemaHas;
use Illuminate\Database\Capsule\Manager as DB;
use Tests\TestCase;

/**
 * 2027_06_16_lx_module.php on the database it was written for: production, holding days of
 * Love Exchange rows under the old gates_lx_ names. The harness migrates an EMPTY database, so
 * without this the rename and the backfill would only ever have run over nothing.
 *
 * The shape is rebuilt from the migrated schema: the lx_ tables are renamed back to their old
 * names, a need is left without a LEX id or receiver (as every need was before), and the
 * migration is run again — exactly what production will do on its next update.
 */
final class LexModuleMigrationTest extends TestCase
{
    private const OLD = ['stations', 'needs', 'offers', 'waitlist'];

    private function migrate(): string
    {
        SchemaHas::forget();
        ob_start();
        try {
            require dirname(__DIR__, 2) . '/database/migrations/2027_06_16_lx_module.php';
        } finally {
            $out = (string) ob_get_clean();
        }
        SchemaHas::forget();
        return $out;
    }

    public function test_the_old_tables_are_renamed_with_their_rows_and_every_need_is_given_its_ids(): void
    {
        $station = (int) DB::table('lx_stations')->where('slug', 'ayobo')->value('id');
        $now = date('Y-m-d H:i:s');
        // Two needs from the same person, written the way the 27 Nov build wrote them.
        foreach (['LX-AAAAAA' => 'checked', 'LX-BBBBBB' => 'submitted'] as $ref => $status) {
            DB::table('lx_needs')->insert(['ref' => $ref, 'station_id' => $station, 'kind' => 'item',
                'summary' => 'School uniform for a child', 'name' => 'Adaeze Okafor', 'phone' => '+234 803 123 4567',
                'larger' => 0, 'status' => $status, 'owner_token_hash' => hash('sha256', $ref), 'created_at' => '2026-11-28 10:00:00']);
        }
        foreach (self::OLD as $t) DB::statement("ALTER TABLE lx_$t RENAME TO gates_lx_$t");

        $out = $this->migrate();

        foreach (self::OLD as $t) {
            $this->assertFalse(DB::schema()->hasTable("gates_lx_$t"), "gates_lx_$t is gone");
            $this->assertTrue(DB::schema()->hasTable("lx_$t"), "lx_$t is there");
        }
        $this->assertStringContainsString('gates_lx_needs → lx_needs', $out);
        $this->assertSame(2, DB::table('lx_needs')->count(), 'the rows came with the rename');

        $a = DB::table('lx_needs')->where('ref', 'LX-AAAAAA')->first();
        $b = DB::table('lx_needs')->where('ref', 'LX-BBBBBB')->first();
        $this->assertSame('LEX-ND-2026-00001', $a->lex_id, 'numbered in the order people asked');
        $this->assertSame('LEX-ND-2026-00002', $b->lex_id);
        $this->assertSame('LEX-2026-AYB-001', $a->public_ref, 'a checked need gets its public reference');
        $this->assertNull($b->public_ref, 'one not yet checked does not');
        $this->assertSame((int) $a->receiver_id, (int) $b->receiver_id, 'one person, one receiver');

        // The series continues: the next need asked through the module does not collide.
        $this->assertSame('LEX-ND-2026-00003', Ids::next(Ids::NEED, 2026));
        // And the receiver the migration made is the one the module finds by phone.
        $this->assertSame((int) $a->receiver_id, Receivers::findOrCreate($station, 'A. Okafor', '0803 123 4567', '', 'self', null));
    }

    public function test_running_it_again_changes_nothing(): void
    {
        $this->migrate();
        $before = DB::table('lx_stations')->orderBy('id')->get()->map(static fn ($r) => (array) $r)->all();
        $out = $this->migrate();
        $this->assertSame($before, DB::table('lx_stations')->orderBy('id')->get()->map(static fn ($r) => (array) $r)->all());
        $this->assertStringContainsString('0 needs given LEX ids', $out);
        $this->assertSame(1, DB::table('lx_programmes')->count());
        $this->assertSame(1, DB::table('lx_regions')->count());
    }
}
