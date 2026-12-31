#!/usr/bin/env php
<?php

/**
 * Apply migration 138 — Team CRUD audit trail.
 *
 * Usage:
 *   php scripts/apply_migration_138.php --dry-run
 *   php scripts/apply_migration_138.php --apply
 *
 * Inside Docker:
 *   docker exec mbrisk-web php /var/www/simplerisk/scripts/apply_migration_138.php --dry-run
 *   docker exec -e DB_DATABASE=mbrisk_test123 mbrisk-web \
 *     php /var/www/simplerisk/scripts/apply_migration_138.php --apply
 *
 * The script only creates the team_audit_log table. It does not modify or
 * backfill historical Team data.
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

try {
    if (!$tableExists($db, 'team')) {
        fwrite(STDERR, "Migration 138 requires the team table.\n");
        db_close($db);
        exit(1);
    }

    $requiredColumns = [
        'team_id',
        'actor_user_id',
        'action',
        'before_json',
        'after_json',
        'details',
        'ip_address',
        'user_agent',
        'operation_id',
        'created_at',
    ];
    $requiredIndexes = [
        'idx_team_audit_team',
        'idx_team_audit_actor',
        'idx_team_audit_action',
    ];

    $actions = [];
    if (!$tableExists($db, 'team_audit_log')) {
        $actions[] = 'create team_audit_log';
    } else {
        foreach ($requiredColumns as $column) {
            if (!$columnExists($db, 'team_audit_log', $column)) {
                $actions[] = 'add team_audit_log.' . $column;
            }
        }
        foreach ($requiredIndexes as $index) {
            if (!$indexExists($db, 'team_audit_log', $index)) {
                $actions[] = 'add team_audit_log index ' . $index;
            }
        }
    }

    if (empty($actions)) {
        echo "Migration 138: already applied\n";
        db_close($db);
        exit(0);
    }

    echo "Migration 138 planned actions:\n - " . implode("\n - ", $actions) . "\n";
    if (!$apply) {
        echo "DRY-RUN: no changes applied. Re-run with --apply.\n";
        db_close($db);
        exit(0);
    }

    if (!$tableExists($db, 'team_audit_log')) {
        $db->exec("
            CREATE TABLE team_audit_log (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                team_id INT NOT NULL,
                actor_user_id INT NOT NULL DEFAULT 0,
                action ENUM(
                    'CREATE',
                    'UPDATE',
                    'MOVE',
                    'DELETE',
                    'CENTER_CHANGE',
                    'LEADER_CHANGE',
                    'RESTORE'
                ) NOT NULL,
                before_json LONGTEXT NULL,
                after_json LONGTEXT NULL,
                details LONGTEXT NULL,
                ip_address VARCHAR(45) NULL,
                user_agent TEXT NULL,
                operation_id VARCHAR(64) NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                KEY idx_team_audit_team (team_id, created_at),
                KEY idx_team_audit_actor (actor_user_id, created_at),
                KEY idx_team_audit_action (action, created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
        ");
        echo "Created team_audit_log\n";
    } else {
        if (!$columnExists($db, 'team_audit_log', 'details')) {
            $db->exec("ALTER TABLE team_audit_log ADD COLUMN details LONGTEXT NULL AFTER after_json");
            echo "Added team_audit_log.details\n";
        }
        if (!$columnExists($db, 'team_audit_log', 'ip_address')) {
            $db->exec("ALTER TABLE team_audit_log ADD COLUMN ip_address VARCHAR(45) NULL AFTER details");
            echo "Added team_audit_log.ip_address\n";
        }
        if (!$columnExists($db, 'team_audit_log', 'user_agent')) {
            $db->exec("ALTER TABLE team_audit_log ADD COLUMN user_agent TEXT NULL AFTER ip_address");
            echo "Added team_audit_log.user_agent\n";
        }
        if (!$columnExists($db, 'team_audit_log', 'operation_id')) {
            $db->exec("ALTER TABLE team_audit_log ADD COLUMN operation_id VARCHAR(64) NULL AFTER user_agent");
            echo "Added team_audit_log.operation_id\n";
        }
        foreach ($requiredIndexes as $index) {
            if (!$indexExists($db, 'team_audit_log', $index)) {
                $definition = match ($index) {
                    'idx_team_audit_team' => '(team_id, created_at)',
                    'idx_team_audit_actor' => '(actor_user_id, created_at)',
                    'idx_team_audit_action' => '(action, created_at)',
                    default => null,
                };
                if ($definition !== null) {
                    $db->exec("ALTER TABLE team_audit_log ADD KEY {$index} {$definition}");
                    echo "Added team_audit_log index {$index}\n";
                }
            }
        }
    }

    $ok = $tableExists($db, 'team_audit_log');
    foreach ($requiredColumns as $column) {
        $ok = $ok && $columnExists($db, 'team_audit_log', $column);
    }
    foreach ($requiredIndexes as $index) {
        $ok = $ok && $indexExists($db, 'team_audit_log', $index);
    }
    if (!$ok) {
        fwrite(STDERR, "Migration 138 verification failed after apply.\n");
        db_close($db);
        exit(1);
    }
} catch (Throwable $e) {
    fwrite(STDERR, 'Migration 138 failed: ' . $e->getMessage() . "\n");
    db_close($db);
    exit(1);
}

echo "Migration 138 complete\n";
db_close($db);
exit(0);
