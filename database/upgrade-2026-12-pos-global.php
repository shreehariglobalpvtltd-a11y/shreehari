<?php
/**
 * Global POS — database migration (1 Dec 2026).
 *
 * Three tables: pos_terminals (registered devices), pos_licences (activation
 * keys), pos_heartbeat_log (ping trail). All behind Settings pos_enabled=0.
 *
 * Run once:
 *   php database/upgrade-2026-12-pos-global.php
 */

declare(strict_types=1);

define('SHG_APP', true);
require_once dirname(__DIR__) . '/includes/bootstrap.php';

$pdo = Database::pdo();

$pdo->exec("
CREATE TABLE IF NOT EXISTS pos_terminals (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    terminal_code   VARCHAR(20)  NOT NULL UNIQUE COMMENT 'e.g. POS-KTM-01',
    terminal_name   VARCHAR(100) NOT NULL,
    location        VARCHAR(150) DEFAULT NULL COMMENT 'physical location / stop name',
    agent_id        INT UNSIGNED DEFAULT NULL COMMENT 'FK admins.id — agent operating this terminal',
    admin_id        INT UNSIGNED DEFAULT NULL COMMENT 'FK admins.id — staff who registered it',
    licence_id      INT UNSIGNED DEFAULT NULL COMMENT 'FK pos_licences.id — current active licence',
    last_heartbeat  DATETIME     DEFAULT NULL,
    heartbeat_ip    VARCHAR(45)  DEFAULT NULL,
    heartbeat_ua    VARCHAR(255) DEFAULT NULL,
    packaging_ok    TINYINT(1)   DEFAULT 0,
    packaging_checked_at DATETIME DEFAULT NULL,
    packaging_errors TEXT         DEFAULT NULL COMMENT 'JSON array of error strings',
    is_online       TINYINT(1)   DEFAULT 0,
    is_active       TINYINT(1)   DEFAULT 1,
    created_at      DATETIME     DEFAULT CURRENT_TIMESTAMP,
    updated_at      DATETIME     DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_agent     (agent_id),
    INDEX idx_online    (is_online, is_active),
    INDEX idx_heartbeat (last_heartbeat)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
");

$pdo->exec("
CREATE TABLE IF NOT EXISTS pos_licences (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    licence_key     VARCHAR(64)  NOT NULL UNIQUE,
    terminal_id     INT UNSIGNED DEFAULT NULL COMMENT 'FK pos_terminals.id — bound terminal',
    status          ENUM('available','active','expired','revoked') DEFAULT 'available',
    issued_by       INT UNSIGNED DEFAULT NULL COMMENT 'FK admins.id — who issued it',
    installed_at    DATETIME     DEFAULT NULL,
    expires_at      DATETIME     DEFAULT NULL,
    revoked_at      DATETIME     DEFAULT NULL,
    revoked_by      INT UNSIGNED DEFAULT NULL,
    note            VARCHAR(255) DEFAULT NULL,
    created_at      DATETIME     DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_terminal (terminal_id),
    INDEX idx_status   (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
");

$pdo->exec("
CREATE TABLE IF NOT EXISTS pos_heartbeat_log (
    id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    terminal_id     INT UNSIGNED NOT NULL,
    beat_at         DATETIME     NOT NULL,
    ip              VARCHAR(45)  DEFAULT NULL,
    status          ENUM('online','degraded','error') DEFAULT 'online',
    app_version     VARCHAR(30)  DEFAULT NULL,
    meta            TEXT         DEFAULT NULL COMMENT 'JSON — free-form device info',
    INDEX idx_terminal_time (terminal_id, beat_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
");

// Settings rows — all OFF by default.
$seeds = [
    ['pos_enabled',            '0',   'bool',   0, 'Master switch for Global POS'],
    ['pos_heartbeat_interval', '30',  'int',    0, 'Heartbeat ping interval (seconds)'],
    ['pos_heartbeat_timeout',  '120', 'int',    0, 'Seconds before a terminal is marked offline'],
    ['pos_licence_days',       '365', 'int',    0, 'Default licence validity in days'],
];

$ins = $pdo->prepare(
    "INSERT IGNORE INTO settings (skey, svalue, stype, is_public, description)
     VALUES (?, ?, ?, ?, ?)"
);
foreach ($seeds as $s) {
    $ins->execute($s);
}

echo "✅ Global POS tables created, settings seeded.\n";
