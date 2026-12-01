<?php
/**
 * Love Exchange reports (plan §3.10): weekly per station, monthly for the programme, quarterly for
 * the board and the public transparency page.
 *
 * lx_reports — one row per GENERATED report, SEALED: the figures are frozen in payload_json with
 * the SHA-256 of that JSON, so the report a Station Manager was sent on Monday reads the same next
 * month whatever happens to the rows behind it (the CLAUDE.md lesson: a published result is the
 * one that was announced, not the one today's rules give). Generating a period again writes a new
 * VERSION and keeps the old one; nothing here is ever updated except the moment it was sent and
 * the moment a quarterly report was published.
 *
 *   kind          weekly | monthly | quarterly
 *   scope_type    station | programme, scope_id the row in lx_stations / lx_programmes
 *   period_start  UTC, inclusive; period_end UTC, exclusive (the period is read in the display zone)
 *   sent_at       CLAIMED before the mail goes, so two maintenance ticks never send twice
 *   published_at  a quarterly report the Programme Director put on the public transparency page
 *
 * UNIQUE (kind, scope_type, scope_id, period_start, version): two ticks generating the same
 * period race on the key, and the loser reads the winner's row.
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
$int  = $sqlite ? 'INTEGER' : 'BIGINT UNSIGNED';
// MEDIUMTEXT on MySQL: TEXT is 65,535 BYTES there, and a programme report with every station and
// every breakdown in it should never be the row that strict mode refuses (or a lax host truncates
// into JSON that no longer parses).
$long = $sqlite ? 'TEXT' : 'MEDIUMTEXT';
$tail = $sqlite ? '' : ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

if (!$schema->hasTable('lx_reports')) {
    DB::statement("CREATE TABLE lx_reports (id $id, kind VARCHAR(12) NOT NULL, scope_type VARCHAR(12) NOT NULL,
        scope_id $int NOT NULL, period_start DATETIME NOT NULL, period_end DATETIME NOT NULL, version INT NOT NULL DEFAULT 1,
        generated_at DATETIME NOT NULL, generated_by VARCHAR(64) NOT NULL, payload_json $long NOT NULL, sha256 CHAR(64) NOT NULL,
        sent_at DATETIME NULL, recipients INT NULL, published_at DATETIME NULL, published_by VARCHAR(64) NULL)$tail");
    echo "  + lx_reports\n";
}
echo SchemaIndex::ensure('lx_reports', 'uq_lx_report_version', ['kind', 'scope_type', 'scope_id', 'period_start', 'version'], true) . "\n";
echo SchemaIndex::ensure('lx_reports', 'idx_lx_report_published', ['published_at']) . "\n";
echo "love exchange reports OK\n";
