<?php
declare(strict_types=1);

use AfricaGates\Support\SchemaIndex;
use Illuminate\Database\Capsule\Manager as DB;

/**
 * THE PRINTED CERTIFICATE: award, distinction, nomination and participation.
 *
 * One row per certificate ever printed. A row is never deleted: the paper outlives any change
 * of mind, so a superseded or withdrawn certificate is REVOKED and its number goes on
 * answering at /certificate/{code} — with the truth, which is that it no longer stands.
 *
 *   tier, email_status  VARCHAR, not ENUM (house rule for a new status-like column).
 *   active_key          UNIQUE while the certificate stands, NULL once revoked. It is what
 *                       stops the release hook and an administrator, pressing at the same
 *                       moment, from handing one person two valid certificates.
 *   community_pct       the community's share of the decision on the day, printed on the page.
 *                       Stored, because a rule changed next year must not rewrite this year's.
 *   revoked_kind        'superseded' | 'admin' | 'withdrawn' | 'deleted'. An administrator's
 *                       refusal has to be told apart, or the next refresh would undo it.
 *
 * Additive, idempotent. NEVER exit/die.
 */
require __DIR__ . '/../bootstrap.php';

$sqlite = DB::connection()->getDriverName() === 'sqlite';

if (!DB::schema()->hasTable('gates_certificates')) {
    DB::statement($sqlite ? "
        CREATE TABLE gates_certificates (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            code TEXT NOT NULL,
            active_key TEXT NULL,
            cycle_id INTEGER NOT NULL,
            nominee_id INTEGER NULL,
            nomination_id INTEGER NULL,
            tier TEXT NOT NULL,
            recipient_name TEXT NOT NULL,
            recipient_email TEXT NULL,
            category_title TEXT NULL,
            programme_title TEXT NOT NULL,
            edition TEXT NOT NULL,
            cycle_year INTEGER NOT NULL,
            community_pct INTEGER NULL,
            issued_by TEXT NOT NULL DEFAULT 'system',
            issued_at TEXT NOT NULL,
            email_status TEXT NOT NULL DEFAULT 'pending',
            email_attempts INTEGER NOT NULL DEFAULT 0,
            emailed_at TEXT NULL,
            last_error TEXT NULL,
            download_count INTEGER NOT NULL DEFAULT 0,
            revoked_at TEXT NULL,
            revoked_kind TEXT NULL,
            revoked_reason TEXT NULL
        )" : "
        CREATE TABLE gates_certificates (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            code VARCHAR(32) NOT NULL,
            active_key VARCHAR(80) NULL,
            cycle_id BIGINT UNSIGNED NOT NULL,
            nominee_id BIGINT UNSIGNED NULL,
            nomination_id BIGINT UNSIGNED NULL,
            tier VARCHAR(20) NOT NULL,
            recipient_name VARCHAR(255) NOT NULL,
            recipient_email VARCHAR(191) NULL,
            category_title VARCHAR(255) NULL,
            programme_title VARCHAR(255) NOT NULL,
            edition VARCHAR(255) NOT NULL,
            cycle_year SMALLINT UNSIGNED NOT NULL,
            community_pct TINYINT UNSIGNED NULL,
            issued_by VARCHAR(60) NOT NULL DEFAULT 'system',
            issued_at DATETIME NOT NULL,
            email_status VARCHAR(20) NOT NULL DEFAULT 'pending',
            email_attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
            emailed_at DATETIME NULL,
            last_error VARCHAR(500) NULL,
            download_count INT UNSIGNED NOT NULL DEFAULT 0,
            revoked_at DATETIME NULL,
            revoked_kind VARCHAR(20) NULL,
            revoked_reason VARCHAR(255) NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    echo "  + gates_certificates created\n";
} else {
    echo "  = gates_certificates already present\n";
}

foreach ([
    ['uq_cert_code', ['code'], true], ['uq_cert_active', ['active_key'], true],
    ['idx_cert_cycle', ['cycle_id'], false], ['idx_cert_nominee', ['nominee_id'], false],
    ['idx_cert_email', ['email_status'], false],
] as [$index, $columns, $unique]) {
    echo SchemaIndex::ensure('gates_certificates', $index, $columns, $unique) . "\n";
}

echo "certificates OK\n";
