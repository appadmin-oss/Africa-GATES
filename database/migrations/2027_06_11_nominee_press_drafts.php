<?php
/**
 * A nominee's AI-written press release and posts (Services\Business\PressWriter), phase 2:
 *
 *   gates_nominee_press  one row per nominee: the last answer that PASSED the fact check, and
 *                        the hash of the facts it was written from. A change of facts retires
 *                        it (the page falls back to the template), and it is checked again on
 *                        every read. A row, not the cache, because a cache eviction would take
 *                        away a draft the nominee spent one of the day's tries on.
 *
 * Moments (Business\Moments) and mobilisers' honours (MobiliserHonours) need no table: they read
 * gates_nominee_milestones, gates_recognitions and the VoteRecruit tables, and a moment's email
 * is claimed in gates_broadcast_log.
 *
 * Idempotent + driver-aware; indexes through SchemaIndex. NEVER exit/die.
 */
require __DIR__ . '/../bootstrap.php';
\AfricaGates\Support\Clock::boot();

use AfricaGates\Support\SchemaIndex;
use Illuminate\Database\Capsule\Manager as DB;

$sqlite = DB::connection()->getDriverName() === 'sqlite';
$id   = $sqlite ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY';
$int  = $sqlite ? 'INTEGER' : 'BIGINT UNSIGNED';
$tail = $sqlite ? '' : ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

if (!DB::schema()->hasTable('gates_nominee_press')) {
    DB::statement("CREATE TABLE gates_nominee_press (id $id, nominee_id $int NOT NULL, facts_hash CHAR(64) NOT NULL,
        body_json TEXT NOT NULL, created_at DATETIME NOT NULL)$tail");
    echo "  + gates_nominee_press\n";
} else {
    echo "  = gates_nominee_press already present\n";
}
echo SchemaIndex::ensure('gates_nominee_press', 'uq_nominee_press', ['nominee_id'], true), "\n";
echo "nominee press drafts OK\n";
