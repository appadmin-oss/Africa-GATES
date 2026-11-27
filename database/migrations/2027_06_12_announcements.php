<?php
/**
 * Announcements that feel good (owner, 27 Nov 2026: "give announcements smartly, make people
 * visiting feel happy and good about themselves"). Built ON the one pop-up there already was
 * (Services\SiteNotice::popup, partials/site-notice.twig) — Services\Announcements\Picker now
 * chooses what that one card says.
 *
 *   gates_announcements        what staff write at /admin/announcements: art or a picture with
 *                              its alt text, a headline, a line, ONE action, an optional "Not
 *                              now", an audience, a window, a priority, how often, and a cap.
 *                              `drawn` is the cap's counter, incremented with the cap in the
 *                              WHERE clause (affected rows 0 = spent), never read-then-compared.
 *   gates_announcement_seen    a signed-in member's memory of a card: how often shown, the last
 *                              day, and whether they closed it. A visitor without an account is
 *                              remembered in their session and, where they allow it, their
 *                              browser — never here.
 *   gates_announcement_stats   counts per card per day: shown, action pressed, closed. No
 *                              person, no address, no session id: a number per day.
 *
 * VARCHAR, never ENUM. Idempotent + driver-aware; indexes through SchemaIndex. NEVER exit/die.
 */
require __DIR__ . '/../bootstrap.php';
\AfricaGates\Support\Clock::boot();

use AfricaGates\Support\SchemaIndex;
use Illuminate\Database\Capsule\Manager as DB;

$sqlite = DB::connection()->getDriverName() === 'sqlite';
$id   = $sqlite ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY';
$int  = $sqlite ? 'INTEGER' : 'BIGINT UNSIGNED';
$tail = $sqlite ? '' : ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

if (!DB::schema()->hasTable('gates_announcements')) {
    DB::statement("CREATE TABLE gates_announcements (id $id,
        title VARCHAR(90) NOT NULL, line VARCHAR(200) NOT NULL DEFAULT '',
        art VARCHAR(40) NULL, image VARCHAR(300) NULL, image_alt VARCHAR(200) NULL,
        action_label VARCHAR(40) NOT NULL DEFAULT '', action_url VARCHAR(300) NULL, later_label VARCHAR(30) NULL,
        audience VARCHAR(20) NOT NULL DEFAULT 'everyone', programme_id $int NULL,
        starts_at DATETIME NULL, ends_at DATETIME NULL,
        priority INT NOT NULL DEFAULT 0, frequency VARCHAR(10) NOT NULL DEFAULT 'once',
        person_cap INT NOT NULL DEFAULT 3, max_shows INT NULL, drawn INT NOT NULL DEFAULT 0,
        status VARCHAR(10) NOT NULL DEFAULT 'draft', created_by $int NULL,
        created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL)$tail");
    echo "  + gates_announcements\n";
}
echo SchemaIndex::ensure('gates_announcements', 'idx_annc_live', ['status', 'starts_at', 'ends_at']), "\n";

if (!DB::schema()->hasTable('gates_announcement_seen')) {
    DB::statement("CREATE TABLE gates_announcement_seen (id $id, user_id $int NOT NULL, ann_key VARCHAR(80) NOT NULL,
        shows INT NOT NULL DEFAULT 0, last_on DATE NULL, closed_at DATETIME NULL, created_at DATETIME NOT NULL)$tail");
    echo "  + gates_announcement_seen\n";
}
echo SchemaIndex::ensure('gates_announcement_seen', 'uq_annc_seen', ['user_id', 'ann_key'], true), "\n";

if (!DB::schema()->hasTable('gates_announcement_stats')) {
    DB::statement("CREATE TABLE gates_announcement_stats (id $id, ann_key VARCHAR(80) NOT NULL, day DATE NOT NULL,
        shown INT NOT NULL DEFAULT 0, pressed INT NOT NULL DEFAULT 0, closed INT NOT NULL DEFAULT 0)$tail");
    echo "  + gates_announcement_stats\n";
}
echo SchemaIndex::ensure('gates_announcement_stats', 'uq_annc_stats', ['ann_key', 'day'], true), "\n";
echo "announcements OK\n";
