<?php
/**
 * The /stations console (plan §7, Phase 1): station staff are MEMBERS holding a Love Exchange
 * role, not Africa GATES administrators, so who checked a need can no longer be a host admin id.
 *
 *   1. lx_needs.first_check_subject / second_check_subject — the opaque subject of whoever
 *      checked (`gates:admin:7`, `gates:user:41`). first_check_by stays for the admin console's
 *      own rows; separation of duties compares SUBJECTS, because admin 7 and member 7 are
 *      different people with the same number.
 *   2. lx_needs.consent_at — when the person the need is for agreed to it. Set at once for a
 *      request they made themselves or made with staff beside them; NULL for a NOMINATION
 *      until they say yes, and nothing beyond intake happens before that (plan §3.1).
 *      Existing needs were all asked by the person, so they are backfilled from created_at.
 *
 * VARCHAR, never ENUM. Idempotent. NEVER exit/die.
 */
require_once __DIR__ . '/../bootstrap.php';
\AfricaGates\Support\Clock::boot();

use Illuminate\Database\Capsule\Manager as DB;

$schema = DB::schema();
if (!$schema->hasTable('lx_needs')) { echo "  ! lx_needs missing — run 2027_06_16_lx_module.php first\n"; return; }

$add = static function (string $table, string $col, string $def) use ($schema): void {
    if (!$schema->hasColumn($table, $col)) {
        DB::statement("ALTER TABLE $table ADD COLUMN $col $def");
        echo "  + $table.$col\n";
    }
};
$add('lx_needs', 'first_check_subject', 'VARCHAR(64) NULL');
$add('lx_needs', 'second_check_subject', 'VARCHAR(64) NULL');
$add('lx_needs', 'consent_at', 'DATETIME NULL');

// The admin console's checks, re-expressed as subjects, so one comparison covers both consoles.
// `||` joins strings on SQLite and means OR on MySQL (outside PIPES_AS_CONCAT), where it would
// write 0 or 1 into every row — so CONCAT there, by driver.
$sqlite = DB::connection()->getDriverName() === 'sqlite';
$join = static fn (string $col): string => $sqlite ? "'gates:admin:' || $col" : "CONCAT('gates:admin:', $col)";
DB::table('lx_needs')->whereNull('first_check_subject')->whereNotNull('first_check_by')
    ->update(['first_check_subject' => DB::raw($join('first_check_by'))]);
DB::table('lx_needs')->whereNull('second_check_subject')->whereNotNull('second_check_by')
    ->update(['second_check_subject' => DB::raw($join('second_check_by'))]);
DB::table('lx_needs')->whereNull('consent_at')->where('channel', 'self')->update(['consent_at' => DB::raw('created_at')]);
echo "station console columns OK\n";
