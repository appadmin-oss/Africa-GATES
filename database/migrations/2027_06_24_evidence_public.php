<?php
/**
 * A NOMINEE'S DOCUMENTED IMPACT, ON THEIR PUBLIC PAGE (Services\PublicImpact; owner,
 * 14 Dec 2026: "profiles should be created and their impact well-documented and
 * accessible … a smart doc of their impact").
 *
 * Until now every line of a dossier stayed with the panel, and the ballot said only how
 * many items had been reviewed — "its contents stay with the panel". That was right while
 * nothing said a row MAY be published: titles and links can be private, and a nominee's
 * interview is their own recorded words. So publication is a separate, explicit decision
 * per row, made by a person, and never inferred from `verified`.
 *
 * ── WHY ITS OWN TABLE, NOT A COLUMN ON THE EVIDENCE ────────────────────────────
 *
 * Reviewed evidence is LOCKED (Phase 6; RecordsPagesTest): no route and no writer may
 * change or remove a row a judge has scored against. A `shown_publicly` column would make
 * every publish and un-publish an UPDATE of exactly those rows. So the decision lives here,
 * beside the evidence and never inside it — the same reason EvidenceAnalysis keeps its
 * readings in a table of their own. Taking an item off the page deletes a row HERE; the
 * evidence it pointed at is untouched.
 *
 * One row per evidence item (UNIQUE), so a double press cannot publish twice.
 *
 * Additive, idempotent, driver-aware; indexes through SchemaIndex. NEVER exit/die.
 */
require __DIR__ . '/../bootstrap.php';

use AfricaGates\Support\SchemaIndex;
use Illuminate\Database\Capsule\Manager as DB;

$sqlite = DB::connection()->getDriverName() === 'sqlite';

if (!DB::schema()->hasTable('gates_evidence_publication')) {
    DB::statement($sqlite ? "
        CREATE TABLE gates_evidence_publication (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            evidence_id INTEGER NOT NULL,
            nominee_id INTEGER NOT NULL,
            shown_by INTEGER NULL,
            shown_at TEXT NULL
        )" : "
        CREATE TABLE gates_evidence_publication (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            evidence_id BIGINT UNSIGNED NOT NULL,
            nominee_id BIGINT UNSIGNED NOT NULL,
            shown_by BIGINT UNSIGNED NULL,
            shown_at TIMESTAMP NULL DEFAULT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    echo "  + gates_evidence_publication created\n";
} else {
    echo "  = gates_evidence_publication already present\n";
}
echo SchemaIndex::ensure('gates_evidence_publication', 'uq_evidence_publication', ['evidence_id'], true) . "\n";
echo SchemaIndex::ensure('gates_evidence_publication', 'idx_evidence_publication_nominee', ['nominee_id']) . "\n";
echo "evidence publication OK\n";
