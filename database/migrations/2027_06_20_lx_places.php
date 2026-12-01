<?php
/**
 * Love Exchange places (owner, 1 Dec 2026).
 *
 * 1. Where a station is, and where a person asking is: country (ISO code), state, Local Government,
 *    on lx_stations and lx_needs. LoveExchange\Places matches a person to a station from these —
 *    their own Local Government's stations first, otherwise the nearest. The seven pilot stations
 *    are all in Alimosho, Lagos; filled only where empty, so an operator's correction stands.
 *
 * 2. The seven categories of need (owner, 1 Dec 2026): lx_needs.item holds the specific need, and
 *    `kind` the category it belongs to; `category` becomes the classification by nature (Survival,
 *    Essential, Developmental, Transformational, Desirable) and `urgency` gains Emergency. Rows
 *    written under the old words are mapped once — kind: food → food; time, skill, visit, word →
 *    services; item → clothing; money → services (a cash request is no category now, and a station
 *    re-files it). category: survival → survival, livelihood → transformational, learning →
 *    developmental. urgency: critical → emergency, high → urgent. Only old values are touched, so
 *    re-running changes nothing.
 *
 * 3. lx_station_applications — somebody asking for a Love Station to open where they live. A
 *    simple record for now: who, where, the venue, the second coordinator, the community reference,
 *    and the moment they agreed to the requirements. status starts 'received'.
 *
 * VARCHAR, never ENUM; indexes through SchemaIndex. Idempotent. NEVER exit/die.
 */
require_once __DIR__ . '/../bootstrap.php';
\AfricaGates\Support\Clock::boot();

use AfricaGates\Support\SchemaIndex;
use Illuminate\Database\Capsule\Manager as DB;

$schema = DB::schema();
$sqlite = DB::connection()->getDriverName() === 'sqlite';
$id   = $sqlite ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY';
$tail = $sqlite ? '' : ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
$add = static function (string $table, string $col, string $def) use ($schema): void {
    if ($schema->hasTable($table) && !$schema->hasColumn($table, $col)) {
        DB::statement("ALTER TABLE $table ADD COLUMN $col $def");
        echo "  + $table.$col\n";
    }
};

foreach (['lx_stations', 'lx_needs'] as $t) {
    $add($t, 'country', 'VARCHAR(2) NULL');
    $add($t, 'state', 'VARCHAR(60) NULL');
    $add($t, 'lga', 'VARCHAR(80) NULL');
}
if ($schema->hasTable('lx_stations')) {
    DB::table('lx_stations')->whereNull('country')->update(['country' => 'NG']);
    DB::table('lx_stations')->whereNull('state')->update(['state' => 'Lagos']);
    DB::table('lx_stations')->whereNull('lga')->update(['lga' => 'Alimosho']);
}

$add('lx_needs', 'item', 'VARCHAR(40) NULL');
if ($schema->hasTable('lx_needs')) {
    foreach (['time' => 'services', 'skill' => 'services', 'visit' => 'services', 'word' => 'services', 'item' => 'clothing', 'money' => 'services'] as $old => $new) {
        DB::table('lx_needs')->where('kind', $old)->update(['kind' => $new]);
    }
    foreach (['livelihood' => 'transformational', 'learning' => 'developmental'] as $old => $new) {
        DB::table('lx_needs')->where('category', $old)->update(['category' => $new]);
    }
    foreach (['critical' => 'emergency', 'high' => 'urgent'] as $old => $new) {
        DB::table('lx_needs')->where('urgency', $old)->update(['urgency' => $new]);
    }
}

if (!$schema->hasTable('lx_station_applications')) {
    DB::statement("CREATE TABLE lx_station_applications (id $id, ref VARCHAR(16) NOT NULL,
        name VARCHAR(120) NOT NULL, phone VARCHAR(40) NOT NULL, email VARCHAR(190) NULL,
        country VARCHAR(2) NOT NULL, state VARCHAR(60) NOT NULL, lga VARCHAR(80) NOT NULL, community VARCHAR(120) NOT NULL,
        venue_type VARCHAR(30) NOT NULL, venue_name VARCHAR(160) NOT NULL, venue_address VARCHAR(300) NOT NULL,
        venue_hours VARCHAR(200) NOT NULL, coordinator2_name VARCHAR(120) NOT NULL, coordinator2_phone VARCHAR(40) NOT NULL,
        reference_name VARCHAR(160) NOT NULL, reference_phone VARCHAR(40) NOT NULL, organisation VARCHAR(160) NULL,
        why TEXT NOT NULL, agreed_at DATETIME NOT NULL, status VARCHAR(20) NOT NULL DEFAULT 'received',
        ip_hash CHAR(64) NULL, created_at DATETIME NOT NULL)$tail");
    echo "  + lx_station_applications\n";
}
echo SchemaIndex::ensure('lx_station_applications', 'uq_lx_station_app_ref', ['ref'], true) . "\n";
echo SchemaIndex::ensure('lx_station_applications', 'idx_lx_station_app_place', ['country', 'state', 'lga']) . "\n";
echo "love exchange places OK\n";
