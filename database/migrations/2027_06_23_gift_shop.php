<?php
/**
 * A gift shop on an appeal (Services\GiftShop; owner, 10 Dec 2026 — Love Exchange's Christmas).
 *
 * gates_org_campaigns.gift_shop_json — the appeal's catalogue: items, packages, cash gifts,
 *   places and the buying-and-delivery share. One document, read once per page, as OrgBrand.
 * gates_donations.gift_list_json — the basket as it was priced AT THE MOMENT OF GIVING, so a
 *   later price change cannot restate what somebody gave, and the station knows what to buy.
 *
 * TEXT on both: 65,535 bytes on MySQL, and GiftShop::MAX_JSON_BYTES refuses before that.
 * Idempotent; a column is added only where it is missing. NEVER exit/die.
 */
require_once __DIR__ . '/../bootstrap.php';
\AfricaGates\Support\Clock::boot();

use Illuminate\Database\Capsule\Manager as DB;

$schema = DB::schema();
foreach ([['gates_org_campaigns', 'gift_shop_json'], ['gates_donations', 'gift_list_json']] as [$t, $c]) {
    if ($schema->hasTable($t) && !$schema->hasColumn($t, $c)) {
        DB::statement("ALTER TABLE $t ADD COLUMN $c TEXT NULL");
        echo "  + $t.$c\n";
    }
}
echo "gift shop OK\n";
