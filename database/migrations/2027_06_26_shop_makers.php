<?php
/**
 * A SHOP PRODUCT CAN NAME WHO MADE IT (Services\Social\ShopMakers; owner, 14 Dec 2026: the
 * profile's Business tab "gets linked to the shop").
 *
 * `maker_type` + `maker_id` point at the same holder a handle does — a registry profile or a
 * nominee row (gates_handles.owner_type / owner_id) — and NOT at the handle text, because a
 * handle moves (a nominee row's address gives way to their profile's when staff link them)
 * while the holder does not. Staff type the @handle; it is resolved once, at save.
 *
 * Both NULL is the ordinary case: an Africa GATES product nobody in particular made.
 * VARCHAR, not ENUM: ENUM is the trap at the top of CLAUDE.md, and the two words live in
 * ShopMakers::TYPES.
 *
 * Additive, idempotent, driver-aware; the index through SchemaIndex. NEVER exit/die.
 */
require __DIR__ . '/../bootstrap.php';

use AfricaGates\Support\SchemaIndex;
use Illuminate\Database\Capsule\Manager as DB;

$sqlite = DB::connection()->getDriverName() === 'sqlite';

if (!DB::schema()->hasTable('gates_products')) {
    echo "  = gates_products missing; nothing to do\n";
    return;
}
if (!DB::schema()->hasColumn('gates_products', 'maker_type')) {
    DB::statement('ALTER TABLE gates_products ADD COLUMN maker_type ' . ($sqlite ? 'TEXT NULL' : 'VARCHAR(16) NULL DEFAULT NULL'));
    echo "  + gates_products.maker_type\n";
}
if (!DB::schema()->hasColumn('gates_products', 'maker_id')) {
    DB::statement('ALTER TABLE gates_products ADD COLUMN maker_id ' . ($sqlite ? 'INTEGER NULL' : 'BIGINT UNSIGNED NULL DEFAULT NULL'));
    echo "  + gates_products.maker_id\n";
}
echo SchemaIndex::ensure('gates_products', 'idx_products_maker', ['maker_type', 'maker_id']) . "\n";
echo "shop makers OK\n";
