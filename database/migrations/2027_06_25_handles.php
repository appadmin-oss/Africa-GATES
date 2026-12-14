<?php
/**
 * EVERY NOMINEE GETS AN ADDRESS OF THEIR OWN: africagates…/@handle (Services\Social\Handles;
 * owner, 14 Dec 2026: "a profile for nominees like X based on type … the initial plan for
 * Africa GATES to be a LinkedIn/X for impact and trustworthy people in the community").
 *
 * A handle belongs to ONE holder: a registry profile (a person who registered, and every
 * nominee row standing as them) or, for the many nominees who never registered, the nominee
 * row itself. UNIQUE on the handle, and UNIQUE on the holder, so a holder has exactly one.
 *
 * `archetype` is staff's correction of what kind of profile this is (Social\ProfileKind);
 * NULL means "read it from the category, the organisation and the tagline", which is
 * nearly always. VARCHAR, not ENUM: the list lives in ProfileKind::ALL and grows there.
 *
 * A handle is never re-issued to somebody else: it has been shared, printed on a flier and
 * typed into a bio. Nothing here deletes a row.
 *
 * Then a backfill, so the sitemap and the vote pages can name a handle for everybody who is
 * already public. A nominee row the backfill misses is minted the first time it is asked for.
 *
 * Additive, idempotent, driver-aware; indexes through SchemaIndex. NEVER exit/die.
 */
require __DIR__ . '/../bootstrap.php';

use AfricaGates\Services\Social\Handles;
use AfricaGates\Support\SchemaIndex;
use Illuminate\Database\Capsule\Manager as DB;

$sqlite = DB::connection()->getDriverName() === 'sqlite';

if (!DB::schema()->hasTable('gates_handles')) {
    DB::statement($sqlite ? "
        CREATE TABLE gates_handles (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            handle TEXT NOT NULL,
            owner_type TEXT NOT NULL,
            owner_id INTEGER NOT NULL,
            archetype TEXT NULL,
            created_at TEXT NULL
        )" : "
        CREATE TABLE gates_handles (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            handle VARCHAR(32) NOT NULL,
            owner_type VARCHAR(16) NOT NULL,
            owner_id BIGINT UNSIGNED NOT NULL,
            archetype VARCHAR(24) NULL,
            created_at TIMESTAMP NULL DEFAULT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    echo "  + gates_handles created\n";
} else {
    echo "  = gates_handles already present\n";
}
echo SchemaIndex::ensure('gates_handles', 'uq_handles_handle', ['handle'], true) . "\n";
echo SchemaIndex::ensure('gates_handles', 'uq_handles_owner', ['owner_type', 'owner_id'], true) . "\n";

// ── Backfill: everybody already public ────────────────────────────────────────
$made = 0;
try {
    if (DB::schema()->hasTable('gates_profiles')) {
        foreach (DB::table('gates_profiles')->where('status', 'approved')->whereNull('merged_into')->orderBy('id')->pluck('id') as $pid) {
            if (Handles::forProfile((int) $pid) !== null) $made++;
        }
    }
    if (DB::schema()->hasTable('gates_nominees')) {
        $ids = DB::table('gates_nominees')->whereNull('profile_id')
            ->whereIn('status', Handles::PUBLIC_STATUSES)->whereNull('merged_into')
            ->orderBy('id')->pluck('id');
        foreach ($ids as $nid) {
            if (Handles::forNominee((int) $nid) !== null) $made++;
        }
    }
} catch (\Throwable $e) {
    // A backfill that fails leaves lazy minting to do the work; it is not a reason to stop
    // every migration dated after this one.
    echo "  ! backfill stopped: " . $e->getMessage() . "\n";
}
echo "  = {$made} handles in place\n";
echo "handles OK\n";
