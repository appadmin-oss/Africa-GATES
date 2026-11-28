<?php
/**
 * The announcement pop-up's memory for members (Services\PopupCard; owner, 27 Nov 2026:
 * "one card per visit").
 *
 *   gates_popup_seen   one row per member per card they have been SHOWN — a staff message,
 *                      a nominee's moment, a season's greeting, "welcome back". Keyed by the
 *                      card's own key (PopupCard::KEY), so a card is never shown to the same
 *                      member twice on any device. Welcome back is one row whose seen_at is
 *                      moved forward each time, because it may return after seven days.
 *
 * A visitor who is not signed in is remembered in their session instead (no new cookie, so
 * nothing for /cookies to declare).
 *
 * VARCHAR, never ENUM. Idempotent + driver-aware; indexes through SchemaIndex. NEVER exit/die.
 */
require __DIR__ . '/../bootstrap.php';
\AfricaGates\Support\Clock::boot();

use AfricaGates\Support\SchemaIndex;
use Illuminate\Database\Capsule\Manager as DB;

$sqlite = DB::connection()->getDriverName() === 'sqlite';
$id  = $sqlite ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY';
$int = $sqlite ? 'INTEGER' : 'BIGINT UNSIGNED';
$tail = $sqlite ? '' : ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

if (!DB::schema()->hasTable('gates_popup_seen')) {
    DB::statement("CREATE TABLE gates_popup_seen (id $id, user_id $int NOT NULL, card_key VARCHAR(40) NOT NULL,
        seen_at DATETIME NOT NULL)$tail");
    echo "  + gates_popup_seen\n";
} else {
    echo "  = gates_popup_seen already present\n";
}
echo SchemaIndex::ensure('gates_popup_seen', 'uq_popup_seen', ['user_id', 'card_key'], true) . "\n";
echo "popup seen OK\n";
