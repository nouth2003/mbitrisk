#!/usr/bin/env php
<?php

/**
 * Apply migration 114 — RBAC role template normalization (transaction-protected).
 *
 * Usage: php scripts/apply_migration_114.php [--dry-run]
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
require_once __DIR__ . '/rbac_template_lib.php';

$dryRun = in_array('--dry-run', $argv ?? [], true);
$config = rbac_template_config();
$targets = $config['normalization_targets'];

/** @param PDO|\CeProfilerPdoProxy $db */
function migration_114_find_role_id($db, string $slug): int
{
    $stmt = $db->prepare('SELECT id FROM roles WHERE UPPER(slug) = :slug LIMIT 1');
    $stmt->execute([':slug' => rbac_template_normalize_slug($slug)]);

    return (int) $stmt->fetchColumn();
}

/** @param PDO|\CeProfilerPdoProxy $db */
function migration_114_validate($db, array $targets): void
{
    foreach (['roles', 'permissions', 'role_permissions'] as $table) {
        $exists = $db->query("SHOW TABLES LIKE " . $db->quote($table))->fetchColumn();
        if (!$exists) {
            throw new RuntimeException("Schema mismatch: missing {$table}");
        }
    }

    foreach ($targets as $slug) {
        if (migration_114_find_role_id($db, $slug) <= 0) {
            throw new RuntimeException("Target role missing: {$slug}");
        }
    }
}

/** @param PDO|\CeProfilerPdoProxy $db */
function migration_114_apply($db, array $targets, bool $dryRun): array
{
    migration_114_validate($db, $targets);
    $catalog = rbac_template_load_catalog($db);
    $before = rbac_template_build_diff_report($db);
    $results = [];

    if ($dryRun) {
        return [
            'dry_run' => true,
            'targets' => $targets,
            'before_summary' => $before['summary'],
        ];
    }

    $db->exec("
        CREATE TABLE IF NOT EXISTS `role_permissions_backup_114` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `migration_id` VARCHAR(64) NOT NULL DEFAULT '114',
            `role_id` INT NOT NULL,
            `role_slug` VARCHAR(64) NOT NULL,
            `permission_id` INT NOT NULL,
            `permission_key` VARCHAR(191) NOT NULL,
            `backed_up_at` DATETIME NOT NULL,
            INDEX (`role_id`),
            INDEX (`role_slug`),
            INDEX (`backed_up_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    $db->beginTransaction();
    try {
        $ts = date('Y-m-d H:i:s');
        $roleIds = [];
        foreach ($targets as $slug) {
            $roleIds[] = migration_114_find_role_id($db, $slug);
        }
        $in = implode(',', array_map('intval', $roleIds));

        $backupSql = "
            INSERT INTO role_permissions_backup_114
                (migration_id, role_id, role_slug, permission_id, permission_key, backed_up_at)
            SELECT '114_rbac_role_template_normalization', r.id, UPPER(r.slug), rp.permission_id, p.`key`, :ts
            FROM role_permissions rp
            INNER JOIN roles r ON r.id = rp.role_id
            INNER JOIN permissions p ON p.id = rp.permission_id
            WHERE rp.role_id IN ({$in})
        ";
        $stmt = $db->prepare($backupSql);
        $stmt->execute([':ts' => $ts]);
        $backedUp = $stmt->rowCount();

        $db->exec("DELETE FROM role_permissions WHERE role_id IN ({$in})");

        foreach ($targets as $slug) {
            $roleId = migration_114_find_role_id($db, $slug);
            $expected = rbac_template_expected_keys($slug, $catalog);
            if ($expected === null || $expected === []) {
                throw new RuntimeException("No canonical template for {$slug}");
            }

            $insert = $db->prepare(
                'INSERT IGNORE INTO role_permissions (role_id, permission_id)
                 SELECT :rid, p.id FROM permissions p WHERE p.`key` = :k LIMIT 1'
            );
            $inserted = 0;
            foreach ($expected as $key) {
                $insert->execute([':rid' => $roleId, ':k' => $key]);
                $inserted += $insert->rowCount();
            }

            $results[$slug] = [
                'role_id' => $roleId,
                'expected_count' => count($expected),
                'inserted' => $inserted,
            ];
        }

        $db->commit();

        $after = rbac_template_build_diff_report($db);

        return [
            'dry_run' => false,
            'status' => 'OK',
            'backed_up_rows' => $backedUp,
            'roles_updated' => count($targets),
            'roles' => $results,
            'before_summary' => $before['summary'],
            'after_summary' => $after['summary'],
        ];
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }

        throw $e;
    }
}

$db = db_open();

echo "Migration 114 — RBAC Template Normalization\n";
echo str_repeat('=', 60) . "\n\n";

try {
    if ($dryRun) {
        echo "[DRY RUN]\n";
    }
    $result = migration_114_apply($db, $targets, $dryRun);
    echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";

    $logPath = $root . '/scripts/output/migration_114_execution.log';
    file_put_contents($logPath, json_encode(['executed_at' => date('c'), 'result' => $result], JSON_PRETTY_PRINT) . "\n");
    echo "\nLog: {$logPath}\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'Migration FAILED: ' . $e->getMessage() . "\n");
    db_close($db);
    exit(1);
}

db_close($db);
exit(0);
