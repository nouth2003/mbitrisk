#!/usr/bin/env php
<?php

/**
 * Apply migration 113 — RISK_OWNER permission hardening (transaction-protected).
 *
 * Usage: php scripts/apply_migration_113.php [--dry-run]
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

$dryRun = in_array('--dry-run', $argv ?? [], true);

function migration_113_risk_owner_keys(): array
{
    return [
        'risk.view',
        'view_risk',
        'riskmanagement',
        'risk.edit',
        'modify_risks',
        'edit_risk',
        'submit_risks',
        'plan_mitigations',
        'close_risks',
        'risk.list',
        'risk.dashboard',
        'comment_risk_management',
        'risk_execution_limited',
    ];
}

function migration_113_fetch_role_state($db, int $roleId): array
{
    $stmt = $db->prepare(
        'SELECT p.`key` FROM role_permissions rp
         INNER JOIN permissions p ON p.id = rp.permission_id
         WHERE rp.role_id = :rid ORDER BY p.`key`'
    );
    $stmt->execute([':rid' => $roleId]);
    $keys = $stmt->fetchAll(PDO::FETCH_COLUMN);

    return array_values(array_map('strval', $keys));
}

/** @param PDO|\CeProfilerPdoProxy $db */
function migration_113_validate_schema($db): void
{
    foreach (['roles', 'permissions', 'role_permissions', 'role_scopes'] as $table) {
        $exists = $db->query("SHOW TABLES LIKE " . $db->quote($table))->fetchColumn();
        if (!$exists) {
            throw new RuntimeException("Schema mismatch: missing table `{$table}`");
        }
    }

    $slugCol = null;
    $stmt = $db->query('DESCRIBE roles');
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        if (($row['Field'] ?? '') === 'slug') {
            $slugCol = 'slug';
            break;
        }
    }
    if ($slugCol === null) {
        throw new RuntimeException('Schema mismatch: roles.slug not found');
    }
}

/** @param PDO|\CeProfilerPdoProxy $db */
function migration_113_apply($db, bool $dryRun): array
{
    migration_113_validate_schema($db);

    $roleId = (int) $db->query("SELECT id FROM roles WHERE slug = 'RISK_OWNER' LIMIT 1")->fetchColumn();
    if ($roleId <= 0) {
        throw new RuntimeException('RISK_OWNER role not found — aborting');
    }

    $beforeKeys = migration_113_fetch_role_state($db, $roleId);
    $targetKeys = migration_113_risk_owner_keys();

    $missingCatalog = [];
    foreach ($targetKeys as $key) {
        $pid = $db->prepare('SELECT id FROM permissions WHERE `key` = :k LIMIT 1');
        $pid->execute([':k' => $key]);
        if (!(int) $pid->fetchColumn()) {
            $missingCatalog[] = $key;
        }
    }
    if ($missingCatalog !== []) {
        throw new RuntimeException(
            'Schema mismatch: permissions missing from catalog: ' . implode(', ', $missingCatalog)
        );
    }

    $globalScopeCount = (int) $db->query(
        "SELECT COUNT(*) FROM role_scopes rs
         INNER JOIN roles r ON r.id = rs.role_id
         WHERE r.slug = 'RISK_OWNER' AND rs.scope_type = 'GLOBAL'"
    )->fetchColumn();

    if ($dryRun) {
        return [
            'dry_run' => true,
            'role_id' => $roleId,
            'before_count' => count($beforeKeys),
            'before_keys' => $beforeKeys,
            'after_count' => count($targetKeys),
            'after_keys' => $targetKeys,
            'removed' => array_values(array_diff($beforeKeys, $targetKeys)),
            'added' => array_values(array_diff($targetKeys, $beforeKeys)),
            'global_scope_rows_removed' => $globalScopeCount,
        ];
    }

    $db->beginTransaction();

    try {
        $db->exec(
            "DELETE rp FROM role_permissions rp
             INNER JOIN permissions p ON p.id = rp.permission_id
             WHERE rp.role_id = {$roleId}
               AND p.`key` IN (
                 'view_all_risks','view_all_risk','delete_risk',
                 'admin.roles','system_admin','manage_roles'
               )"
        );

        $db->exec("DELETE FROM role_permissions WHERE role_id = {$roleId}");

        $insert = $db->prepare(
            'INSERT IGNORE INTO role_permissions (role_id, permission_id)
             SELECT :rid, p.id FROM permissions p WHERE p.`key` = :k LIMIT 1'
        );
        foreach ($targetKeys as $key) {
            $insert->execute([':rid' => $roleId, ':k' => $key]);
        }

        $scopeDel = $db->exec(
            "DELETE rs FROM role_scopes rs
             INNER JOIN roles r ON r.id = rs.role_id
             WHERE r.slug = 'RISK_OWNER' AND rs.scope_type = 'GLOBAL'"
        );

        $afterKeys = migration_113_fetch_role_state($db, $roleId);

        if (in_array('view_all_risks', $afterKeys, true)) {
            throw new RuntimeException('Post-check failed: view_all_risks still assigned to RISK_OWNER');
        }

        $db->commit();

        return [
            'dry_run' => false,
            'role_id' => $roleId,
            'before_count' => count($beforeKeys),
            'before_keys' => $beforeKeys,
            'after_count' => count($afterKeys),
            'after_keys' => $afterKeys,
            'removed' => array_values(array_diff($beforeKeys, $afterKeys)),
            'added' => array_values(array_diff($afterKeys, $beforeKeys)),
            'global_scope_rows_removed' => (int) $scopeDel,
            'status' => 'OK',
        ];
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }

        throw $e;
    }
}

$db = db_open();

echo "Migration impact analysis\n";
echo str_repeat('=', 60) . "\n\n";
echo "Role:\n  RISK_OWNER\n\n";

try {
    $roleId = (int) $db->query("SELECT id FROM roles WHERE slug = 'RISK_OWNER' LIMIT 1")->fetchColumn();
    $before = migration_113_fetch_role_state($db, $roleId);
    $target = migration_113_risk_owner_keys();

    echo 'Before: ' . count($before) . " permissions\n\n";
    echo 'After:  ' . count($target) . " permissions (least-privilege template)\n\n";
    echo "Removed:\n";
    foreach (array_diff($before, $target) as $k) {
        echo "  - {$k}\n";
    }
    echo "\nAdded:\n";
    foreach (array_diff($target, $before) as $k) {
        echo "  + {$k}\n";
    }
    echo "\nAlso removes invalid RISK_OWNER role_scopes rows with scope_type=GLOBAL\n\n";

    if ($dryRun) {
        echo "[DRY RUN] No changes applied.\n";
        $result = migration_113_apply($db, true);
    } else {
        echo "Applying migration 113...\n";
        $result = migration_113_apply($db, false);
        echo "Migration 113: {$result['status']}\n";
        echo 'Permission count: ' . $result['before_count'] . ' → ' . $result['after_count'] . "\n";
        echo 'GLOBAL scope rows removed: ' . $result['global_scope_rows_removed'] . "\n";
    }

    $logPath = $root . '/scripts/output/migration_113_execution.log';
    $logDir = dirname($logPath);
    if (!is_dir($logDir)) {
        mkdir($logDir, 0755, true);
    }
    file_put_contents(
        $logPath,
        json_encode(['executed_at' => date('c'), 'result' => $result], JSON_PRETTY_PRINT) . "\n"
    );
    echo "Log: {$logPath}\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'Migration FAILED: ' . $e->getMessage() . "\n");
    db_close($db);
    exit(1);
}

db_close($db);
exit(0);
