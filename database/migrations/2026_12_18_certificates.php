<?php
/** Add gates_certificates (participation / nomination / award certificates). Idempotent. */
require __DIR__ . '/../../vendor/autoload.php';
Dotenv\Dotenv::createImmutable(__DIR__ . '/../../')->safeLoad();
use Illuminate\Database\Capsule\Manager as DB;

$c = new DB();
$c->addConnection(require __DIR__ . '/../../config/database.php');
$c->setAsGlobal();
$c->bootEloquent();

$sqlite = DB::connection()->getDriverName() === 'sqlite';
$ddl = $sqlite ? <<<'SQL'
CREATE TABLE IF NOT EXISTS gates_certificates (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  code TEXT NOT NULL UNIQUE,
  cycle_id INTEGER NOT NULL,
  nominee_id INTEGER,
  nomination_id INTEGER,
  tier TEXT NOT NULL CHECK(tier IN ('winner','runner_up','shortlisted','participation')),
  recipient_name TEXT NOT NULL,
  recipient_email TEXT,
  category_title TEXT,
  programme_title TEXT NOT NULL,
  cycle_year INTEGER NOT NULL,
  edition_label TEXT,
  issued_by TEXT NOT NULL DEFAULT 'system',
  issued_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
  email_status TEXT NOT NULL DEFAULT 'pending' CHECK(email_status IN ('pending','sent','failed','no_email')),
  email_attempts INTEGER NOT NULL DEFAULT 0,
  emailed_at TEXT,
  last_error TEXT,
  download_count INTEGER NOT NULL DEFAULT 0,
  revoked_at TEXT,
  revoked_reason TEXT
);
CREATE INDEX IF NOT EXISTS idx_cert_cycle ON gates_certificates(cycle_id);
CREATE INDEX IF NOT EXISTS idx_cert_nominee ON gates_certificates(nominee_id);
CREATE INDEX IF NOT EXISTS idx_cert_nomination ON gates_certificates(nomination_id);
CREATE INDEX IF NOT EXISTS idx_cert_email ON gates_certificates(email_status);
SQL
: <<<'SQL'
CREATE TABLE IF NOT EXISTS gates_certificates (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  code VARCHAR(32) NOT NULL,
  cycle_id BIGINT UNSIGNED NOT NULL,
  nominee_id BIGINT UNSIGNED DEFAULT NULL,
  nomination_id BIGINT UNSIGNED DEFAULT NULL,
  tier ENUM('winner','runner_up','shortlisted','participation') NOT NULL,
  recipient_name VARCHAR(200) NOT NULL,
  recipient_email VARCHAR(191) DEFAULT NULL,
  category_title VARCHAR(200) DEFAULT NULL,
  programme_title VARCHAR(200) NOT NULL,
  cycle_year SMALLINT UNSIGNED NOT NULL,
  edition_label VARCHAR(120) DEFAULT NULL,
  issued_by VARCHAR(60) NOT NULL DEFAULT 'system',
  issued_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  email_status ENUM('pending','sent','failed','no_email') NOT NULL DEFAULT 'pending',
  email_attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
  emailed_at DATETIME DEFAULT NULL,
  last_error VARCHAR(500) DEFAULT NULL,
  download_count INT UNSIGNED NOT NULL DEFAULT 0,
  revoked_at DATETIME DEFAULT NULL,
  revoked_reason VARCHAR(200) DEFAULT NULL,
  PRIMARY KEY (id), UNIQUE KEY uq_cert_code (code),
  KEY idx_cert_cycle (cycle_id), KEY idx_cert_nominee (nominee_id),
  KEY idx_cert_nomination (nomination_id), KEY idx_cert_email (email_status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
SQL;

$pdo = DB::connection()->getPdo();
foreach (array_filter(array_map('trim', explode(';', $ddl))) as $stmt) {
    $pdo->exec($stmt);
}
echo DB::schema()->hasTable('gates_certificates') ? "gates_certificates OK\n" : "*** FAILED ***\n";
