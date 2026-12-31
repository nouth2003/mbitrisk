#!/usr/bin/env php
<?php

/**
 * Apply migration 140 — structured RBAC scope audit.
 *
 * Usage:
 *   php scripts/apply_migration_140.php --dry-run
 *   php scripts/apply_migration_140.php --apply
 *
 * Inside Docker:
 *   docker exec mbrisk-web php /var/www/simplerisk/scripts/apply_migration_140.php --dry-run
 *   docker exec -e DB_DATABASE=mbrisk_test123 mbrisk-web \
 *     php /var/www/simplerisk/scripts/apply_migration_140.php --apply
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

$requiredColumns = [
    'assignment_id', 'target_user_id', 'actor_user_id', 'action',
    'role_id', 'role_slug', 'scope_type', 'center_id', 'team_id',
    'before_json', 'after_json', 'ip_address', 'user_agent',
    'operation_id', 'created_at',
];
$requiredIndexes = ['idx_rbac_audit_target', 'idx_rbac_audit_actor', 'idx_rbac_audit_assignment'];

try {
    $actions = [];
    if (!$tableExists($db, 'rbac_scope_audit')) {
        $actions[] = 'create rbac_scope_audit';
    } else {
        foreach ($requiredColumns as $column) {
            if (!$columnExists($db, 'rbac_scope_audit', $column)) {
                $actions[] = 'add rbac_scope_audit.' . $column;
            }
        }
        foreach ($requiredIndexes as $index) {
            if (!$indexExists($db, 'rbac_scope_audit', $index)) {
                $actions[] = 'add rbac_scope_audit index ' . $index;
            }
        }
    }

    if (empty($actions)) {
        echo "Migration 140: already applied\n";
        db_close($db);
        exit(0);
    }

    echo "Migration 140 planned actions:\n - " . implode("\n - ", $actions) . "\n";
    if (!$apply) {
        echo "DRY-RUN: no changes applied. Re-run with --apply.\n";
        db_close($db);
        exit(0);
    }

    if (!$tableExists($db, 'rbac_scope_audit')) {
        $db->exec("
            CREATE TABLE rbac_scope_audit (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                assignment_id INT NULL,
                target_user_id INT NOT NULL,
                actor_user_id INT NOT NULL DEFAULT 0,
                action ENUM('GRANT','UPDATE','REVOKE') NOT NULL,
                role_id INT NULL,
                role_slug VARCHAR(100) NULL,
                scope_type ENUM('GLOBAL','CENTER','TEAM') NULL,
                center_id INT NULL,
                team_id INT NULL,
                before_json LONGTEXT NULL,
                after_json LONGTEXT NULL,
                ip_address VARCHAR(45) NULL,
                user_agent TEXT NULL,
                operation_id VARCHAR(64) NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                KEY idx_rbac_audit_target (target_user_id, created_at),
                KEY idx_rbac_audit_actor (actor_user_id, created_at),
                KEY idx_rbac_audit_assignment (assignment_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
        ");
        echo "Created rbac_scope_audit\n";
    }

    $ok = $tableExists($db, 'rbac_scope_audit');
    foreach ($requiredColumns as $column) {
        $ok = $ok && $columnExists($db, 'rbac_scope_audit', $column);
    }
    foreach ($requiredIndexes as $index) {
        $ok = $ok && $indexExists($db, 'rbac_scope_audit', $index);
    }
    if (!$ok) {
        fwrite(STDERR, "Migration 140 verification failed after apply.\n");
        db_close($db);
        exit(1);
    }
} catch (Throwable $e) {
    fwrite(STDERR, 'Migration 140 failed: ' . $e->getMessage() . "\n");
    db_close($db);
    exit(1);
}

echo "Migration 140 complete\n";
db_close($db);
exit(0);
