<?php
/**
 * Love Exchange becomes a module (plan docs/handoff/PLAN-LOVE-EXCHANGE-OPERATIONS.md §1A, §1B).
 *
 *   1. RENAME gates_lx_* → lx_*. The module owns its tables under its own prefix so they can be
 *      exported whole and never joined from outside it. Done now, while the tables hold days of
 *      data. Guarded per table: renamed only where the old name exists and the new one does not.
 *   2. WIDEN `ref` 16 → 32 on needs and offers. LEX-ND-2026-00001 is 17 characters and
 *      LEX-DON-2026-00001 18; SQLite ignores the width, MySQL refuses or truncates. A REPAIR on
 *      the live column (MODIFY), never a corrected CREATE — the shape CLAUDE.md records for
 *      gates_event_invites.audience. SQLite needs nothing.
 *   3. The hierarchy, one row at each level: lx_programmes → lx_regions → lx_stations
 *      (region_id, code, display_name, level). A second region is a row, not a release.
 *   4. lx_receivers: the PERSON, apart from their requests (one receiver, many needs). The
 *      need keeps the name and phone as they gave them on that request; the receiver is who
 *      the station knows.
 *   5. LEX ids on needs (lex_id, public_ref), categorisation (category, urgency, separate as the
 *      framework requires), value in MINOR units with its currency, and how it came in
 *      (channel, registered_by).
 *   6. lx_sequences (claimed counters), lx_events (append-only history), lx_outbox (what the
 *      host may hear), lx_roles (roles given to an address, scoped station/region/programme).
 *   7. BACKFILL: every existing need gets its LEX-ND id and a receiver, numbered in the order
 *      people asked, through the same lx_sequences counters Ids::next() reads, so the next new
 *      need continues the series rather than colliding with it.
 *
 * Everything VARCHAR, never ENUM. Idempotent and driver-aware; indexes through SchemaIndex.
 * NEVER exit/die.
 */
require_once __DIR__ . '/../bootstrap.php';
\AfricaGates\Support\Clock::boot();

use AfricaGates\Support\SchemaIndex;
use Illuminate\Database\Capsule\Manager as DB;

$schema = DB::schema();
$sqlite = DB::connection()->getDriverName() === 'sqlite';
$id   = $sqlite ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY';
$int  = $sqlite ? 'INTEGER' : 'BIGINT UNSIGNED';
$big  = $sqlite ? 'INTEGER' : 'BIGINT';
$tail = $sqlite ? '' : ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
$now  = date('Y-m-d H:i:s');

// ── 1. rename ────────────────────────────────────────────────────────────────────────────
foreach (['stations', 'needs', 'offers', 'waitlist'] as $t) {
    if ($schema->hasTable("gates_lx_$t") && !$schema->hasTable("lx_$t")) {
        $schema->rename("gates_lx_$t", "lx_$t");
        echo "  ~ gates_lx_$t → lx_$t\n";
    } else {
        echo "  = lx_$t\n";
    }
}
if (!$schema->hasTable('lx_needs')) { echo "  ! lx_needs missing — run 2027_06_14_love_exchange.php first\n"; return; }

// ── 2. widen refs (MySQL only; guarded on the live width) ──────────────────────────────────
if (!$sqlite) {
    foreach (['lx_needs', 'lx_offers'] as $t) {
        $w = DB::selectOne('SELECT CHARACTER_MAXIMUM_LENGTH AS w FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?', [$t, 'ref']);
        if ($w !== null && (int) $w->w < 32) {
            DB::statement("ALTER TABLE $t MODIFY ref VARCHAR(32) NOT NULL");
            echo "  ~ $t.ref widened to 32\n";
        }
    }
}

$add = static function (string $table, string $col, string $def) use ($schema): void {
    if (!$schema->hasColumn($table, $col)) {
        DB::statement("ALTER TABLE $table ADD COLUMN $col $def");
        echo "  + $table.$col\n";
    }
};

// ── 3. the hierarchy ─────────────────────────────────────────────────────────────────────
if (!$schema->hasTable('lx_programmes')) {
    DB::statement("CREATE TABLE lx_programmes (id $id, slug VARCHAR(40) NOT NULL, name VARCHAR(120) NOT NULL,
        created_at DATETIME NOT NULL)$tail");
    echo "  + lx_programmes\n";
}
echo SchemaIndex::ensure('lx_programmes', 'uq_lx_programme_slug', ['slug'], true) . "\n";
if (!$schema->hasTable('lx_regions')) {
    DB::statement("CREATE TABLE lx_regions (id $id, programme_id $int NOT NULL, slug VARCHAR(40) NOT NULL,
        name VARCHAR(120) NOT NULL, currency CHAR(3) NOT NULL DEFAULT 'NGN', created_at DATETIME NOT NULL)$tail");
    echo "  + lx_regions\n";
}
echo SchemaIndex::ensure('lx_regions', 'uq_lx_region_slug', ['programme_id', 'slug'], true) . "\n";

if (!DB::table('lx_programmes')->where('slug', 'love-exchange')->exists()) {
    DB::table('lx_programmes')->insert(['slug' => 'love-exchange', 'name' => 'Love Exchange', 'created_at' => $now]);
}
$programmeId = (int) DB::table('lx_programmes')->where('slug', 'love-exchange')->value('id');
if (!DB::table('lx_regions')->where('programme_id', $programmeId)->where('slug', 'alimosho')->exists()) {
    DB::table('lx_regions')->insert(['programme_id' => $programmeId, 'slug' => 'alimosho', 'name' => 'Alimosho, Lagos',
        'currency' => 'NGN', 'created_at' => $now]);
}
$regionId = (int) DB::table('lx_regions')->where('programme_id', $programmeId)->where('slug', 'alimosho')->value('id');

$add('lx_stations', 'region_id', "$int NULL");
$add('lx_stations', 'code', 'VARCHAR(5) NULL');
$add('lx_stations', 'display_name', 'VARCHAR(120) NULL');
// 0 campaign · 1 in kind · 2 money · 3 full (plan §1A). Every station starts at 0.
$add('lx_stations', 'level', 'SMALLINT NOT NULL DEFAULT 0');
echo SchemaIndex::ensure('lx_stations', 'uq_lx_station_code', ['code'], true) . "\n";

// The framework's codes and names. Filled only where empty, so an operator's edit stands.
$codes = ['ayobo' => ['AYB', 'Ayobo–CACENTRE'], 'egbeda' => ['EGB', 'Egbeda–CACENTRE'], 'ikotun' => ['IKT', 'Ikotun'],
          'ijaiye' => ['IJY', 'Ijaiye'], 'igando' => ['IGD', 'Igando'], 'mosan' => ['MSN', 'Mosan'], 'idimu' => ['IDM', 'Idimu']];
foreach ($codes as $slug => [$code, $display]) {
    $s = DB::table('lx_stations')->where('slug', $slug)->first();
    if (!$s) continue;
    $set = [];
    if ($s->region_id === null) $set['region_id'] = $regionId;
    if ($s->code === null || $s->code === '') $set['code'] = $code;
    if ($s->display_name === null || $s->display_name === '') $set['display_name'] = $display;
    if ($set) DB::table('lx_stations')->where('id', (int) $s->id)->update($set);
}
DB::table('lx_stations')->whereNull('region_id')->update(['region_id' => $regionId]);

// ── 4. receivers ─────────────────────────────────────────────────────────────────────────
if (!$schema->hasTable('lx_receivers')) {
    DB::statement("CREATE TABLE lx_receivers (id $id, lex_id VARCHAR(32) NOT NULL, station_id $int NULL,
        name VARCHAR(120) NOT NULL, phone VARCHAR(40) NOT NULL, phone_key CHAR(64) NOT NULL, email VARCHAR(190) NULL,
        channel VARCHAR(20) NOT NULL DEFAULT 'self', registered_by VARCHAR(64) NULL, nominated_by VARCHAR(200) NULL,
        id_sighted_type VARCHAR(30) NULL, id_sighted_last4 VARCHAR(4) NULL, consent_contact_at DATETIME NULL,
        created_at DATETIME NOT NULL, updated_at DATETIME NULL)$tail");
    echo "  + lx_receivers\n";
}
echo SchemaIndex::ensure('lx_receivers', 'uq_lx_receiver_lex', ['lex_id'], true) . "\n";
echo SchemaIndex::ensure('lx_receivers', 'idx_lx_receiver_phone', ['phone_key']) . "\n";

// ── 5. needs ─────────────────────────────────────────────────────────────────────────────
$add('lx_needs', 'lex_id', 'VARCHAR(32) NULL');
$add('lx_needs', 'public_ref', 'VARCHAR(32) NULL');
$add('lx_needs', 'receiver_id', "$int NULL");
$add('lx_needs', 'category', 'VARCHAR(20) NULL');
$add('lx_needs', 'urgency', 'VARCHAR(10) NULL');
$add('lx_needs', 'value_minor', "$big NULL");
$add('lx_needs', 'currency', 'CHAR(3) NULL');
$add('lx_needs', 'channel', "VARCHAR(20) NOT NULL DEFAULT 'self'");
$add('lx_needs', 'registered_by', 'VARCHAR(64) NULL');
echo SchemaIndex::ensure('lx_needs', 'uq_lx_need_lex', ['lex_id'], true) . "\n";
echo SchemaIndex::ensure('lx_needs', 'uq_lx_need_public', ['public_ref'], true) . "\n";
echo SchemaIndex::ensure('lx_needs', 'idx_lx_need_receiver', ['receiver_id']) . "\n";
echo SchemaIndex::ensure('lx_needs', 'idx_lx_need_station_list', ['station_id', 'status', 'created_at']) . "\n";

// ── 6. counters, history, outbox, roles ──────────────────────────────────────────────────
if (!$schema->hasTable('lx_sequences')) {
    DB::statement("CREATE TABLE lx_sequences (scope VARCHAR(40) NOT NULL, year INT NOT NULL, n INT NOT NULL DEFAULT 0,
        PRIMARY KEY (scope, year))$tail");
    echo "  + lx_sequences\n";
}
if (!$schema->hasTable('lx_events')) {
    DB::statement("CREATE TABLE lx_events (id $id, entity VARCHAR(20) NOT NULL, ref VARCHAR(40) NOT NULL,
        action VARCHAR(40) NOT NULL, from_state VARCHAR(30) NULL, to_state VARCHAR(30) NULL, actor VARCHAR(64) NULL,
        reason VARCHAR(500) NULL, data_json TEXT NULL, created_at DATETIME NOT NULL)$tail");
    echo "  + lx_events\n";
}
echo SchemaIndex::ensure('lx_events', 'idx_lx_event_ref', ['entity', 'ref']) . "\n";
if (!$schema->hasTable('lx_outbox')) {
    DB::statement("CREATE TABLE lx_outbox (id $id, event VARCHAR(40) NOT NULL, payload_json TEXT NOT NULL,
        created_at DATETIME NOT NULL, delivered_at DATETIME NULL)$tail");
    echo "  + lx_outbox\n";
}
echo SchemaIndex::ensure('lx_outbox', 'idx_lx_outbox_pending', ['delivered_at', 'id']) . "\n";
if (!$schema->hasTable('lx_roles')) {
    DB::statement("CREATE TABLE lx_roles (id $id, email VARCHAR(190) NOT NULL, email_hash CHAR(64) NOT NULL,
        role VARCHAR(30) NOT NULL, scope_type VARCHAR(12) NOT NULL, scope_id $int NOT NULL, granted_by VARCHAR(64) NOT NULL,
        granted_at DATETIME NOT NULL, revoked_at DATETIME NULL, revoked_by VARCHAR(64) NULL)$tail");
    echo "  + lx_roles\n";
}
echo SchemaIndex::ensure('lx_roles', 'idx_lx_role_email', ['email_hash', 'revoked_at']) . "\n";

// ── 7. backfill ──────────────────────────────────────────────────────────────────────────
$claim = static function (string $scope, int $year): int {
    DB::table('lx_sequences')->insertOrIgnore(['scope' => $scope, 'year' => $year, 'n' => 0]);
    DB::table('lx_sequences')->where('scope', $scope)->where('year', $year)->update(['n' => DB::raw('n + 1')]);
    return (int) DB::table('lx_sequences')->where('scope', $scope)->where('year', $year)->value('n');
};
$filled = 0;
foreach (DB::table('lx_needs')->whereNull('lex_id')->orderBy('id')->get() as $n) {
    DB::transaction(static function () use ($n, $claim, $now, &$filled): void {
        // The module's one spelling of the key, not a copy of it: a need registered after this
        // migration must find the receiver made here (Receivers::findOrCreate reads the same).
        $key = \AfricaGates\LoveExchange\Receivers::phoneKey((string) $n->phone);
        $rid = DB::table('lx_receivers')->where('phone_key', $key)->value('id');
        if (!$rid) {
            $rid = DB::table('lx_receivers')->insertGetId(['lex_id' => sprintf('LEX-RCV-%05d', $claim('RCV', 0)),
                'station_id' => (int) $n->station_id, 'name' => (string) $n->name, 'phone' => (string) $n->phone,
                'phone_key' => $key, 'email' => $n->email, 'channel' => 'self',
                'created_at' => (string) ($n->created_at ?: $now)]);
        }
        $year = (int) substr((string) ($n->created_at ?: $now), 0, 4);
        $set = ['lex_id' => sprintf('LEX-ND-%d-%05d', $year, $claim('ND', $year)), 'receiver_id' => (int) $rid];
        if (in_array((string) $n->status, ['checked', 'matched', 'handed_over', 'closed'], true) && $n->public_ref === null) {
            $code = (string) DB::table('lx_stations')->where('id', (int) $n->station_id)->value('code');
            if ($code !== '') $set['public_ref'] = sprintf('LEX-%d-%s-%03d', $year, $code, $claim('PUB-' . $code, $year));
        }
        DB::table('lx_needs')->where('id', (int) $n->id)->update($set);
        $filled++;
    });
}
echo "  ~ $filled needs given LEX ids\n";
echo "love exchange module OK\n";
