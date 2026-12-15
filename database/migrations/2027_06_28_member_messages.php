<?php
/**
 * MEMBERS CAN MESSAGE EACH OTHER, AND SHOW A WHATSAPP BUTTON (owner, Dec 2026: "you should
 * be able to message people. People should be able to add their whatsapp … they can set a
 * default contact message when someone clicks their whatsapp; the site has its default too").
 *
 * gates_users
 *   whatsapp           the number, E.164, private until…
 *   public_whatsapp    …the member ticks "show a WhatsApp button" (TINYINT(1), off).
 *   whatsapp_greeting  the message a visitor's WhatsApp opens with; blank means the site's
 *                      own (`whatsapp_default_greeting` in gates_settings, Social\WhatsApp).
 *   dm_open            whether strangers may start a conversation (on by default — a first
 *                      message lands in Requests, never in the inbox).
 *   dm_suspended       a moderator stopped this account sending messages.
 *
 * gates_threads.is_work  a post its author marked as their work (the Works tab).
 *
 * gates_dm_threads    one per pair, stored low id first so the pair is UNIQUE however it
 *                     was started. `accepted` = the recipient replied or accepted: until
 *                     then it is a REQUEST on their side (Instagram's shape).
 * gates_dm_messages   the words. `read_at` is the recipient's.
 * gates_dm_blocks     one row per (blocker, blocked).
 * gates_dm_reports    a member reporting a conversation; read in /admin/moderation.
 *
 * No ENUM anywhere (a widened ENUM needs a repair migration, CLAUDE.md), widths a sort or
 * a count cannot overflow, indexes through SchemaIndex. Additive, idempotent. NEVER exit/die.
 */
require __DIR__ . '/../bootstrap.php';

use AfricaGates\Support\SchemaIndex;
use Illuminate\Database\Capsule\Manager as DB;

$sqlite = DB::connection()->getDriverName() === 'sqlite';
$id     = $sqlite ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY';
$ref    = $sqlite ? 'INTEGER' : 'BIGINT UNSIGNED';
$ts     = $sqlite ? 'TEXT' : 'DATETIME';
$flag   = $sqlite ? 'INTEGER NOT NULL DEFAULT 0' : 'TINYINT(1) NOT NULL DEFAULT 0';
$on     = $sqlite ? 'INTEGER NOT NULL DEFAULT 1' : 'TINYINT(1) NOT NULL DEFAULT 1';
$tail   = $sqlite ? '' : ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

if (DB::schema()->hasTable('gates_users')) {
    foreach ([
        'whatsapp'          => $sqlite ? 'TEXT NULL' : 'VARCHAR(20) NULL DEFAULT NULL',
        'public_whatsapp'   => $flag,
        'whatsapp_greeting' => $sqlite ? 'TEXT NULL' : 'VARCHAR(300) NULL DEFAULT NULL',
        'dm_open'           => $on,
        'dm_suspended'      => $flag,
    ] as $c => $type) {
        if (!DB::schema()->hasColumn('gates_users', $c)) {
            DB::statement("ALTER TABLE gates_users ADD COLUMN {$c} {$type}");
            echo "  + gates_users.{$c}\n";
        }
    }
}

// A post its author marked "this is my work" (owner, Dec 2026: "people should be able to
// post more of their works, AI moderates"). A flag on the thread, not a second table: a work
// is a Pulse post — the same spam filter, media check, moderator queue, replies and cheers —
// that the profile's Works tab collects.
if (DB::schema()->hasTable('gates_threads') && !DB::schema()->hasColumn('gates_threads', 'is_work')) {
    DB::statement("ALTER TABLE gates_threads ADD COLUMN is_work {$flag}");
    echo "  + gates_threads.is_work\n";
}

if (!DB::schema()->hasTable('gates_dm_threads')) {
    DB::statement("CREATE TABLE gates_dm_threads (
        id {$id},
        user_lo {$ref} NOT NULL,
        user_hi {$ref} NOT NULL,
        started_by {$ref} NOT NULL,
        accepted {$flag},
        last_at {$ts} NULL,
        created_at {$ts} NULL
    ){$tail}");
    echo "  + gates_dm_threads\n";
}
if (!DB::schema()->hasTable('gates_dm_messages')) {
    DB::statement("CREATE TABLE gates_dm_messages (
        id {$id},
        thread_id {$ref} NOT NULL,
        sender_id {$ref} NOT NULL,
        body TEXT NOT NULL,
        read_at {$ts} NULL,
        created_at {$ts} NULL
    ){$tail}");
    echo "  + gates_dm_messages\n";
}
if (!DB::schema()->hasTable('gates_dm_blocks')) {
    DB::statement("CREATE TABLE gates_dm_blocks (
        id {$id},
        user_id {$ref} NOT NULL,
        blocked_id {$ref} NOT NULL,
        created_at {$ts} NULL
    ){$tail}");
    echo "  + gates_dm_blocks\n";
}
if (!DB::schema()->hasTable('gates_dm_reports')) {
    DB::statement("CREATE TABLE gates_dm_reports (
        id {$id},
        thread_id {$ref} NOT NULL,
        reporter_id {$ref} NOT NULL,
        reported_id {$ref} NOT NULL,
        reason " . ($sqlite ? 'TEXT NULL' : 'VARCHAR(300) NULL DEFAULT NULL') . ",
        resolved_at {$ts} NULL,
        created_at {$ts} NULL
    ){$tail}");
    echo "  + gates_dm_reports\n";
}

echo SchemaIndex::ensure('gates_dm_threads', 'uq_dm_pair', ['user_lo', 'user_hi'], true) . "\n";
echo SchemaIndex::ensure('gates_dm_threads', 'idx_dm_hi', ['user_hi', 'last_at']) . "\n";
echo SchemaIndex::ensure('gates_dm_messages', 'idx_dm_msg_thread', ['thread_id', 'id']) . "\n";
echo SchemaIndex::ensure('gates_dm_blocks', 'uq_dm_block', ['user_id', 'blocked_id'], true) . "\n";
echo SchemaIndex::ensure('gates_dm_reports', 'idx_dm_report_open', ['resolved_at', 'id']) . "\n";
echo "member messages OK\n";
