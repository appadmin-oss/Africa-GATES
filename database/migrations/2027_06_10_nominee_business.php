<?php
/**
 * A nominee's business, and the people who want to work with them (owner, 26 Nov 2026: "make
 * its nominees popular and viral along with whatever they do … a mad opportunity for people
 * to skyrocket their businesses"). Services\Business\*.
 *
 *   gates_nominees.business_json     the showcase, ONE JSON document (Business\Showcase), for a
 *   gates_profiles.business_json     nominee who stands as no registry profile and for a profile.
 *                                    A nominee linked to an approved profile keeps it on the
 *                                    PROFILE — the person outlives the edition — and the nominee
 *                                    column is read only as the fallback for a document written
 *                                    before the link (Showcase::holder()). TEXT, which is 65,535
 *                                    bytes on MySQL: Showcase::save() refuses above
 *                                    MAX_JSON_BYTES rather than let a non-strict host TRUNCATE
 *                                    the document into JSON that no longer parses.
 *   *.business_sector                the two facts the directory filters on, written by the
 *   *.business_country               same save() from the same validated document. Columns
 *                                    rather than a JSON path because neither engine here can
 *                                    index a JSON path portably, and a directory that filters
 *                                    in PHP after paging is the "filter applied to the drawn
 *                                    page" fault. NULL sector = no showcase.
 *   gates_nominee_enquiries          "Work with me": what a visitor sent a nominee or a profile
 *                                    (Business\Enquiries). Stored whether or not the mail went,
 *                                    so a failed send is never a lost lead.
 *   gates_visits idx_visits_landing  (landing_path, created_at): Business\Insights reads a
 *                                    nominee's own arrivals by path prefix over 30 days.
 *
 * VARCHAR, never ENUM. Idempotent + driver-aware; indexes through SchemaIndex (never
 * CREATE INDEX IF NOT EXISTS). NEVER exit/die.
 */
require __DIR__ . '/../bootstrap.php';
\AfricaGates\Support\Clock::boot();

use AfricaGates\Support\SchemaIndex;
use Illuminate\Database\Capsule\Manager as DB;

$schema = DB::schema();
$sqlite = DB::connection()->getDriverName() === 'sqlite';
$id   = $sqlite ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY';
$int  = $sqlite ? 'INTEGER' : 'BIGINT UNSIGNED';
$tail = $sqlite ? '' : ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

foreach (['gates_nominees', 'gates_profiles'] as $t) {
    if (!$schema->hasTable($t)) continue;
    foreach (['business_json' => 'TEXT NULL', 'business_sector' => 'VARCHAR(40) NULL', 'business_country' => 'CHAR(2) NULL'] as $col => $type) {
        if (!$schema->hasColumn($t, $col)) {
            DB::statement("ALTER TABLE $t ADD COLUMN $col $type");
            echo "  + $t.$col\n";
        }
    }
    echo SchemaIndex::ensure($t, $t === 'gates_nominees' ? 'idx_nominee_business' : 'idx_profile_business', ['business_sector', 'business_country']), "\n";
}

if (!$schema->hasTable('gates_nominee_enquiries')) {
    DB::statement("CREATE TABLE gates_nominee_enquiries (id $id,
        nominee_id $int NULL, profile_id $int NULL,
        name VARCHAR(120) NOT NULL, email VARCHAR(191) NULL, phone VARCHAR(40) NULL,
        message TEXT NOT NULL, ip_hash CHAR(64) NULL,
        mailed_at DATETIME NULL, read_at DATETIME NULL, created_at DATETIME NOT NULL)$tail");
    echo "  + gates_nominee_enquiries\n";
} else {
    echo "  = gates_nominee_enquiries already present\n";
}
echo SchemaIndex::ensure('gates_nominee_enquiries', 'idx_enquiry_nominee', ['nominee_id', 'created_at']), "\n";
echo SchemaIndex::ensure('gates_nominee_enquiries', 'idx_enquiry_profile', ['profile_id', 'created_at']), "\n";

if ($schema->hasTable('gates_visits')) {
    echo SchemaIndex::ensure('gates_visits', 'idx_visits_landing', ['landing_path', 'created_at']), "\n";
}

echo "nominee business OK\n";
