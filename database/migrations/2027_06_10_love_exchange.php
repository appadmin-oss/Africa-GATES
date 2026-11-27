<?php
/**
 * Love Exchange (Services\LoveExchange): give what you have, receive what you need.
 *
 *   gates_lx_stations  the Love Stations a need is checked at and a gift handed over at.
 *                      Seeded with the Alimosho pilot's seven; `active` 0 hides one.
 *   gates_lx_needs     one row per request. The PUBLIC sees `summary`, the station and the
 *                      kind — never the name, phone, email or `detail`, which only the
 *                      station reads. `owner_token_hash` is the private link that lets the
 *                      person who asked follow it and close it: only their thank-you does.
 *   gates_lx_offers    a neighbour offering to meet a checked need.
 *   gates_lx_waitlist  "tell me when exchanges open" — confirmed by email, one notice on the
 *                      day, a stop link in both mails. Not a newsletter subscription. The launch
 *                      time itself is a SETTING (lx_exchange_opens_at), never a date in code.
 *
 * Status is VARCHAR, never ENUM (a value outside an ENUM is `Data truncated`, silently).
 * Idempotent + driver-aware; indexes through SchemaIndex. NEVER exit/die.
 */
require __DIR__ . '/../bootstrap.php';
\AfricaGates\Support\Clock::boot();

use AfricaGates\Support\SchemaIndex;
use Illuminate\Database\Capsule\Manager as DB;

$sqlite = DB::connection()->getDriverName() === 'sqlite';
$id   = $sqlite ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY';
$int  = $sqlite ? 'INTEGER' : 'BIGINT UNSIGNED';
$text = $sqlite ? 'TEXT' : 'TEXT';
$tail = $sqlite ? '' : ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

if (!DB::schema()->hasTable('gates_lx_stations')) {
    DB::statement("CREATE TABLE gates_lx_stations (id $id, slug VARCHAR(40) NOT NULL, name VARCHAR(80) NOT NULL,
        area VARCHAR(80) NOT NULL, sort_order INT NOT NULL DEFAULT 0, active SMALLINT NOT NULL DEFAULT 1,
        coordinator VARCHAR(120) NULL, created_at DATETIME NOT NULL)$tail");
    echo "  + gates_lx_stations\n";
} else {
    echo "  = gates_lx_stations already present\n";
}
echo SchemaIndex::ensure('gates_lx_stations', 'uq_lx_station_slug', ['slug'], true) . "\n";

// The pilot's seven, in the order the page lists them. Inserted only where missing, so a
// station an operator renamed or switched off is left as they set it.
$now = date('Y-m-d H:i:s');
foreach (['Ayobo', 'Ijaiye', 'Egbeda', 'Mosan', 'Idimu', 'Igando', 'Ikotun'] as $i => $name) {
    $slug = strtolower($name);
    if (!DB::table('gates_lx_stations')->where('slug', $slug)->exists()) {
        DB::table('gates_lx_stations')->insert(['slug' => $slug, 'name' => $name, 'area' => 'Alimosho, Lagos',
            'sort_order' => $i + 1, 'active' => 1, 'created_at' => $now]);
    }
}

if (!DB::schema()->hasTable('gates_lx_needs')) {
    DB::statement("CREATE TABLE gates_lx_needs (id $id, ref VARCHAR(16) NOT NULL, station_id $int NOT NULL,
        kind VARCHAR(20) NOT NULL, summary VARCHAR(160) NOT NULL, detail $text NULL,
        name VARCHAR(120) NOT NULL, phone VARCHAR(40) NOT NULL, email VARCHAR(190) NULL,
        larger SMALLINT NOT NULL DEFAULT 0, status VARCHAR(20) NOT NULL DEFAULT 'submitted',
        first_check_by $int NULL, first_check_at DATETIME NULL, second_check_by $int NULL, second_check_at DATETIME NULL,
        decline_reason VARCHAR(300) NULL, owner_token_hash CHAR(64) NOT NULL, thank_note VARCHAR(500) NULL,
        ip_hash CHAR(64) NULL, created_at DATETIME NOT NULL, updated_at DATETIME NULL, published_at DATETIME NULL,
        handed_over_at DATETIME NULL, closed_at DATETIME NULL)$tail");
    echo "  + gates_lx_needs\n";
} else {
    echo "  = gates_lx_needs already present\n";
}
echo SchemaIndex::ensure('gates_lx_needs', 'uq_lx_need_ref', ['ref'], true) . "\n";
echo SchemaIndex::ensure('gates_lx_needs', 'uq_lx_need_owner', ['owner_token_hash'], true) . "\n";
echo SchemaIndex::ensure('gates_lx_needs', 'idx_lx_need_status', ['status', 'station_id']) . "\n";

if (!DB::schema()->hasTable('gates_lx_offers')) {
    DB::statement("CREATE TABLE gates_lx_offers (id $id, need_id $int NOT NULL, ref VARCHAR(16) NOT NULL,
        name VARCHAR(120) NOT NULL, phone VARCHAR(40) NOT NULL, email VARCHAR(190) NULL, what VARCHAR(500) NOT NULL,
        status VARCHAR(20) NOT NULL DEFAULT 'offered', decided_by $int NULL, ip_hash CHAR(64) NULL,
        created_at DATETIME NOT NULL, accepted_at DATETIME NULL, handed_over_at DATETIME NULL)$tail");
    echo "  + gates_lx_offers\n";
} else {
    echo "  = gates_lx_offers already present\n";
}
echo SchemaIndex::ensure('gates_lx_offers', 'uq_lx_offer_ref', ['ref'], true) . "\n";
echo SchemaIndex::ensure('gates_lx_offers', 'idx_lx_offer_need', ['need_id', 'status']) . "\n";

// Double opt-in, as AwardAlert: nobody is told anything until they press the link in the
// confirmation mail, so a stranger cannot put somebody else's address on the list. `token` is
// the key in both mails (confirm, stop); `notified_at` is CLAIMED before the launch mail sends.
if (!DB::schema()->hasTable('gates_lx_waitlist')) {
    DB::statement("CREATE TABLE gates_lx_waitlist (id $id, email VARCHAR(190) NOT NULL, email_hash CHAR(64) NOT NULL,
        token CHAR(32) NOT NULL, ip_hash CHAR(64) NULL, created_at DATETIME NOT NULL, confirm_sent_at DATETIME NULL,
        confirmed_at DATETIME NULL, cancelled_at DATETIME NULL, notified_at DATETIME NULL)$tail");
    echo "  + gates_lx_waitlist\n";
} else {
    echo "  = gates_lx_waitlist already present\n";
}
echo SchemaIndex::ensure('gates_lx_waitlist', 'uq_lx_waitlist_email', ['email_hash'], true) . "\n";
echo SchemaIndex::ensure('gates_lx_waitlist', 'uq_lx_waitlist_token', ['token'], true) . "\n";
echo "love exchange OK\n";
