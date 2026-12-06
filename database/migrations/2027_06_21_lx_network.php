<?php
/**
 * Love Exchange beyond Alimosho (owner, 5 Dec 2026): locations and branches staff add themselves.
 *
 * 1. lx_regions gains country / state / lga — the place a new location's branches default to.
 *    The pilot location is filled as Alimosho, Lagos, only where empty.
 * 2. lx_stations gains lat / lng — an optional map pin, so "nearest" is measured from the branch
 *    itself rather than from its Local Government's rough centre or the state capital
 *    (Places::point). DECIMAL, never FLOAT: a pin read back must equal the pin typed.
 * 3. lx_station_applications gains station_id / reviewed_by / reviewed_at — which branch an
 *    application became, and who decided (Network::fromApplication).
 * The growth announcement is NOT seeded: a row here would take id 1 on a fresh install, and a
 * pop-up every visitor sees is staff's to write at /admin/announcements (wording in
 * docs/handoff/PLAN-LOVE-EXCHANGE-EXPANSION.md).
 *
 * VARCHAR, never ENUM; indexes through SchemaIndex. Idempotent. NEVER exit/die.
 */
require_once __DIR__ . '/../bootstrap.php';
\AfricaGates\Support\Clock::boot();

use AfricaGates\Support\SchemaIndex;
use Illuminate\Database\Capsule\Manager as DB;

$schema = DB::schema();
$add = static function (string $table, string $col, string $def) use ($schema): void {
    if ($schema->hasTable($table) && !$schema->hasColumn($table, $col)) {
        DB::statement("ALTER TABLE $table ADD COLUMN $col $def");
        echo "  + $table.$col\n";
    }
};

$add('lx_regions', 'country', 'VARCHAR(2) NULL');
$add('lx_regions', 'state', 'VARCHAR(60) NULL');
$add('lx_regions', 'lga', 'VARCHAR(80) NULL');
if ($schema->hasTable('lx_regions')) {
    DB::table('lx_regions')->where('slug', 'alimosho')->whereNull('country')->update(['country' => 'NG']);
    DB::table('lx_regions')->where('slug', 'alimosho')->whereNull('state')->update(['state' => 'Lagos']);
    DB::table('lx_regions')->where('slug', 'alimosho')->whereNull('lga')->update(['lga' => 'Alimosho']);
}

$add('lx_stations', 'lat', 'DECIMAL(8,5) NULL');
$add('lx_stations', 'lng', 'DECIMAL(8,5) NULL');

$int = DB::connection()->getDriverName() === 'sqlite' ? 'INTEGER' : 'BIGINT UNSIGNED';
$add('lx_station_applications', 'station_id', "$int NULL");
$add('lx_station_applications', 'reviewed_by', 'VARCHAR(64) NULL');
$add('lx_station_applications', 'reviewed_at', 'DATETIME NULL');
echo SchemaIndex::ensure('lx_station_applications', 'idx_lx_station_app_status', ['status']) . "\n";

echo "love exchange network OK\n";
