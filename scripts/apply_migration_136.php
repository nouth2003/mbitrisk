#!/usr/bin/env php
<?php

/**
 * Apply migration 136 — durable Risk deletion jobs + filter indexes.
 *
 * Usage: php scripts/apply_migration_136.php --dry-run|--apply
 * Inside Docker: docker exec mbrisk-web php /var/www/simplerisk/scripts/apply_migration_136.php --apply
 */

declare(strict_types=1);

$root = realpath(__DIR__ . '/..');
if ($root === false) {
    fwrite(STDERR, "Cannot resolve project root\n");
    exit(1);
}
chdir($root);
$_SERVER['DOCUMENT_ROOT'] = $root;

require_once $root . '/includes/config.php';
require_once $root . '/includes/functions.php';

$apply = in_array('--apply', $argv ?? [], true);
$db = db_open();

$tableExists = static function (PDO $db, string $table): bool {
    $stmt = $db->prepare('SHOW TABLES LIKE :table');
    $stmt->execute([':table' => $table]);
    return (bool) $stmt->fetchColumn();
};
$columnExists = static function (PDO $db, string $table, string $column): bool {
    $stmt = $db->prepare('SHOW COLUMNS FROM `' . $table . '` LIKE :column');
    $stmt->execute([':column' => $column]);
    return (bool) $stmt->fetch(PDO::FETCH_ASSOC);
};
$indexExists = static function (PDO $db, string $table, string $index): bool {
    $stmt = $db->prepare('SHOW INDEX FROM `' . $table . '` WHERE Key_name = :index');
    $stmt->execute([':index' => $index]);
    return (bool) $stmt->fetch(PDO::FETCH_ASSOC);
};

$actions = [];
if (!$tableExists($db, 'risk_deletion_jobs')) {
    $actions[] = 'create risk_deletion_jobs';
}
if (!$columnExists($db, 'audit_log', 'operation_id')) {
    $actions[] = 'add audit_log.operation_id';
}
if (!$indexExists($db, 'audit_log', 'idx_audit_log_operation_id')) {
    $actions[] = 'add audit_log operation index';
}
if (!$indexExists($db, 'risks', 'idx_risks_team_id_id')) {
    $actions[] = 'add risks(team_id,id) index';
}
if (!$indexExists($db, 'risks', 'idx_risks_center_id_id')) {
    $actions[] = 'add risks(center_id,id) index';
}

if (empty($actions)) {
    echo "Migration 136: already applied\n";
    db_close($db);
    exit(0);
}

echo "Migration 136 planned actions:\n - " . implode("\n - ", $actions) . "\n";
if (!$apply) {
    echo "DRY-RUN: no changes applied. Re-run with --apply.\n";
    db_close($db);
    exit(0);
}

try {
    if (!$tableExists($db, 'risk_deletion_jobs')) {
        $db->exec("
            CREATE TABLE risk_deletion_jobs (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                operation_id VARCHAR(64) NOT NULL,
                risk_ids LONGTEXT NOT NULL,
                actor_user_id INT NOT NULL,
                status ENUM(
                    'PENDING','DELETED','DELETED_AUDIT_PENDING','DELETED_CLEANUP_PENDING',
                    'COMPLETED','FAILED_ROLLED_BACK','REJECTED_SCOPE','BLOCKED_DEPENDENCIES'
                ) NOT NULL DEFAULT 'PENDING',
                audit_status ENUM('PENDING','DONE','FAILED') NOT NULL DEFAULT 'PENDING',
                cleanup_status ENUM('PENDING','DONE','FAILED') NOT NULL DEFAULT 'PENDING',
                attempts INT UNSIGNED NOT NULL DEFAULT 0,
                last_error TEXT NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                completed_at DATETIME NULL,
                PRIMARY KEY (id),
                UNIQUE KEY uk_risk_deletion_operation (operation_id),
                KEY idx_risk_deletion_status (status, created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
        ");
        echo "Created risk_deletion_jobs\n";
    }

    if (!$columnExists($db, 'audit_log', 'operation_id')) {
        $db->exec("ALTER TABLE audit_log ADD COLUMN operation_id VARCHAR(64) NULL AFTER log_type");
        echo "Added audit_log.operation_id\n";
    }
    if (!$indexExists($db, 'audit_log', 'idx_audit_log_operation_id')) {
        $db->exec("CREATE INDEX idx_audit_log_operation_id ON audit_log (operation_id)");
        echo "Added audit_log operation index\n";
    }
    if (!$indexExists($db, 'risks', 'idx_risks_team_id_id')) {
        $db->exec("CREATE INDEX idx_risks_team_id_id ON risks (team_id, id)");
        echo "Added risks(team_id,id) index\n";
    }
    if (!$indexExists($db, 'risks', 'idx_risks_center_id_id')) {
        $db->exec("CREATE INDEX idx_risks_center_id_id ON risks (center_id, id)");
        echo "Added risks(center_id,id) index\n";
    }
} catch (Throwable $e) {
    fwrite(STDERR, 'Migration 136 failed: ' . $e->getMessage() . "\n");
    db_close($db);
    exit(1);
}

echo "Migration 136 complete\n";
db_close($db);
exit(0);
