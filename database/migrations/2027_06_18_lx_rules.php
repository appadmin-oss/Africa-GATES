<?php
/**
 * Love Exchange Phase 2: rules and verification (plan §3.1, §3.3, §3.6, §7).
 *
 *   1. lx_verifications — the 5-test form, one row per decision: who, when, each test's
 *      pass / fail / not applicable with its note (results_json), and the outcome.
 *   2. lx_approvals — one row per APPROVED step of Rules::stepsFor(): (need, step) is UNIQUE,
 *      so two people pressing at once cannot both approve the same step, and the row is the
 *      record the duties checks read ("was this person already on this need?").
 *   3. lx_needs.high_risk — cash, rent, medical, a child, a pattern flag: adds a Safeguarding
 *      step whatever the value. Set by staff at categorisation.
 *   4. lx_offers.decided_subject — who accepted or released an offer, as a subject (a station
 *      member is not a host admin id; decided_by stays for the admin console's rows).
 *   5. lx_stations.opening_hours, collection_point (staff only), collection_message (what the
 *      receiver is told about collecting) — set by the Station Manager.
 *   6. lx_receivers.merged_into / merged_at / merged_by — staff MERGE duplicate receivers; the
 *      system never joins two people silently (plan §3.1). The merged row is kept.
 *
 * VARCHAR, never ENUM; indexes through SchemaIndex. Idempotent. NEVER exit/die.
 */
require_once __DIR__ . '/../bootstrap.php';
\AfricaGates\Support\Clock::boot();

use AfricaGates\Support\SchemaIndex;
use Illuminate\Database\Capsule\Manager as DB;

$schema = DB::schema();
if (!$schema->hasTable('lx_needs')) { echo "  ! lx_needs missing — run 2027_06_16_lx_module.php first\n"; return; }
$sqlite = DB::connection()->getDriverName() === 'sqlite';
$id   = $sqlite ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY';
$int  = $sqlite ? 'INTEGER' : 'BIGINT UNSIGNED';
$tail = $sqlite ? '' : ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

$add = static function (string $table, string $col, string $def) use ($schema): void {
    if (!$schema->hasColumn($table, $col)) {
        DB::statement("ALTER TABLE $table ADD COLUMN $col $def");
        echo "  + $table.$col\n";
    }
};

if (!$schema->hasTable('lx_verifications')) {
    DB::statement("CREATE TABLE lx_verifications (id $id, need_id $int NOT NULL, verifier VARCHAR(64) NOT NULL,
        results_json TEXT NOT NULL, outcome VARCHAR(10) NOT NULL, created_at DATETIME NOT NULL)$tail");
    echo "  + lx_verifications\n";
}
echo SchemaIndex::ensure('lx_verifications', 'idx_lx_verif_need', ['need_id']) . "\n";

if (!$schema->hasTable('lx_approvals')) {
    DB::statement("CREATE TABLE lx_approvals (id $id, need_id $int NOT NULL, step VARCHAR(20) NOT NULL,
        actor VARCHAR(64) NOT NULL, created_at DATETIME NOT NULL)$tail");
    echo "  + lx_approvals\n";
}
echo SchemaIndex::ensure('lx_approvals', 'uq_lx_approval_step', ['need_id', 'step'], true) . "\n";

$add('lx_needs', 'high_risk', 'SMALLINT NOT NULL DEFAULT 0');
$add('lx_offers', 'decided_subject', 'VARCHAR(64) NULL');
$add('lx_stations', 'opening_hours', 'VARCHAR(200) NULL');
$add('lx_stations', 'collection_point', 'VARCHAR(300) NULL');
$add('lx_stations', 'collection_message', 'VARCHAR(300) NULL');
$add('lx_receivers', 'merged_into', "$int NULL");
$add('lx_receivers', 'merged_at', 'DATETIME NULL');
$add('lx_receivers', 'merged_by', 'VARCHAR(64) NULL');
echo "love exchange rules OK\n";
