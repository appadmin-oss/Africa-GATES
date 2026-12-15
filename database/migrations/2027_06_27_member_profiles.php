<?php
/**
 * A MEMBER MAY HAVE A PUBLIC PROFILE — at `/@handle`, the same address shape a nominee has
 * (owner, Dec 2026: "normal users may also have profiles … yes, build opt-in").
 *
 * Two switches, both OFF by default, because a member account is private today and a vote
 * has always been private:
 *   public_profile   the page exists: name, picture, what they do, where they are based.
 *   public_backed    the page also lists the nominees they voted for. Separate, because
 *                    "people can find me" and "people can see who I voted for" are two
 *                    different things to agree to.
 *
 * TINYINT(1), not an ENUM or a width anybody could overflow. Additive, idempotent,
 * driver-aware. NEVER exit/die.
 */
require __DIR__ . '/../bootstrap.php';

use Illuminate\Database\Capsule\Manager as DB;

$sqlite = DB::connection()->getDriverName() === 'sqlite';

if (!DB::schema()->hasTable('gates_users')) {
    echo "  = gates_users missing; nothing to do\n";
    return;
}
foreach (['public_profile', 'public_backed'] as $c) {
    if (!DB::schema()->hasColumn('gates_users', $c)) {
        DB::statement("ALTER TABLE gates_users ADD COLUMN {$c} " . ($sqlite ? 'INTEGER NOT NULL DEFAULT 0' : 'TINYINT(1) NOT NULL DEFAULT 0'));
        echo "  + gates_users.{$c}\n";
    }
}
echo "member profiles OK\n";
