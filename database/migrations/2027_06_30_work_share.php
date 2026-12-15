<?php
/**
 * A work is a TAB, not a post (owner, Dec 2026: "the works is just a tab, but when it is
 * approved it may display as a post if the person wanted that").
 *
 * gates_threads.work_share  1 = the author asked for the work to ALSO appear on the Pulse
 *                           once a person verifies it. 0 = Works tab only. Read through
 *                           Social\Works::feedClause(), the one place the feed asks.
 * Additive, idempotent. NEVER exit/die.
 */
require __DIR__ . '/../bootstrap.php';

use Illuminate\Database\Capsule\Manager as DB;

$sqlite = DB::connection()->getDriverName() === 'sqlite';
if (DB::schema()->hasTable('gates_threads') && !DB::schema()->hasColumn('gates_threads', 'work_share')) {
    DB::statement('ALTER TABLE gates_threads ADD COLUMN work_share ' . ($sqlite ? 'INTEGER NOT NULL DEFAULT 0' : 'TINYINT(1) NOT NULL DEFAULT 0'));
    echo "  + gates_threads.work_share\n";
}
