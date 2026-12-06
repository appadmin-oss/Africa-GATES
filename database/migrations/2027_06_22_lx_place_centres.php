<?php
/**
 * Love Exchange place centres (owner, 6 Dec 2026: "make the location feature smarter and scalable").
 *
 * lx_place_centres — a Local Government's centre, set by staff on /admin/love-exchange?tab=network
 * (LoveExchange\Gazetteer::save). Until now a centre existed only for Lagos's twenty Local
 * Governments, typed into Places.php, and everywhere else was measured from its state capital; a
 * better answer needed a deploy, and there is no shell on production. A row here is the first
 * source Gazetteer::centre asks.
 *
 * lga_key is the comparison key (Gazetteer::key) — "Ifako Ijaiye" and "Ifako-Ijaiye" are one row —
 * and the UNIQUE (country, state, lga_key) is what makes a second save a move rather than a
 * second centre. DECIMAL, never FLOAT: a centre read back must equal the centre typed.
 *
 * Also an index on lx_stations (state, lga): the gazetteer and the matcher both read stations by
 * place, and the network is meant to grow past seven rows.
 *
 * VARCHAR, never ENUM; indexes through SchemaIndex. Idempotent. NEVER exit/die.
 */
require_once __DIR__ . '/../bootstrap.php';
\AfricaGates\Support\Clock::boot();

use AfricaGates\Support\SchemaIndex;
use Illuminate\Database\Capsule\Manager as DB;

$schema = DB::schema();
$sqlite = DB::connection()->getDriverName() === 'sqlite';
$id   = $sqlite ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY';
$tail = $sqlite ? '' : ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

if (!$schema->hasTable('lx_place_centres')) {
    DB::statement("CREATE TABLE lx_place_centres (id $id,
        country VARCHAR(2) NOT NULL, state VARCHAR(60) NOT NULL, lga VARCHAR(80) NOT NULL, lga_key VARCHAR(80) NOT NULL,
        lat DECIMAL(8,5) NOT NULL, lng DECIMAL(8,5) NOT NULL,
        updated_by VARCHAR(64) NULL, updated_at DATETIME NULL)$tail");
    echo "  + lx_place_centres\n";
}
echo SchemaIndex::ensure('lx_place_centres', 'uq_lx_place_centre', ['country', 'state', 'lga_key'], true) . "\n";
if ($schema->hasTable('lx_stations') && $schema->hasColumn('lx_stations', 'lga')) {
    echo SchemaIndex::ensure('lx_stations', 'idx_lx_stations_place', ['state', 'lga']) . "\n";
}

echo "love exchange place centres OK\n";
