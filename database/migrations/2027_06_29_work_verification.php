<?php
/**
 * Works need a PERSON to verify them (owner, Dec 2026: "when AI verifies a work, people still
 * have to do a final verification").
 *
 * gates_threads.work_state       NULL (not a work) · 'pending' · 'verified' · 'declined'.
 *                                Free VARCHAR, never ENUM (CLAUDE.md: a widened ENUM needs a
 *                                repair migration). Social\Works::STATES is the one list.
 * gates_threads.work_checked_by  the admin who decided; gates_threads.work_checked_at when.
 *
 * gates_threads.is_official      a post written by staff AS Africa GATES (owner, Dec 2026: "post
 *                                messages as Africa GATES to promote love exchanges and people's
 *                                asks"). A FLAG, never the author name: a member can type any name,
 *                                so "Africa GATES" in author_name proves nothing and must not draw
 *                                the house mark. Only an admin route writes it.
 * gates_threads.official_kind    'news' · 'love_exchange' · 'ask' — the label on the card.
 *                                Social\OfficialPost::KINDS is the one list.
 *
 * The AI step is the moderation classifier every Pulse post already passes; its verdict
 * (`status`, `ai_score`) is shown beside each work in the queue and never decides alone.
 * Additive, idempotent, indexes through SchemaIndex. NEVER exit/die.
 */
require __DIR__ . '/../bootstrap.php';

use AfricaGates\Support\SchemaIndex;
use Illuminate\Database\Capsule\Manager as DB;

$sqlite = DB::connection()->getDriverName() === 'sqlite';
if (DB::schema()->hasTable('gates_threads')) {
    foreach ([
        'work_state'      => $sqlite ? 'TEXT NULL' : 'VARCHAR(12) NULL DEFAULT NULL',
        'work_checked_by' => $sqlite ? 'INTEGER NULL' : 'BIGINT UNSIGNED NULL DEFAULT NULL',
        'work_checked_at' => $sqlite ? 'TEXT NULL' : 'DATETIME NULL DEFAULT NULL',
        'is_official'     => $sqlite ? 'INTEGER NOT NULL DEFAULT 0' : 'TINYINT(1) NOT NULL DEFAULT 0',
        'official_kind'   => $sqlite ? 'TEXT NULL' : 'VARCHAR(20) NULL DEFAULT NULL',
    ] as $c => $type) {
        if (!DB::schema()->hasColumn('gates_threads', $c)) {
            DB::statement("ALTER TABLE gates_threads ADD COLUMN {$c} {$type}");
            echo "  + gates_threads.{$c}\n";
        }
    }
    SchemaIndex::ensure('gates_threads', 'idx_thread_work', ['work_state', 'author_user_id']);
}
