#!/usr/bin/env php
<?php

/**
 * Apply migration 117 — RISK_TEAM third-party read capabilities.
 *
 * Usage: php scripts/apply_migration_117.php [--dry-run]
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
$sqlFile = $root . '/database/migrations/117_vrm_thirdparty_read_capabilities.sql';

if (!is_readable($sqlFile)) {
    fwrite(STDERR, "Missing migration file: {$sqlFile}\n");
    exit(1);
}

$db = db_open();
$roleId = (int) $db->query("SELECT id FROM roles WHERE UPPER(slug) = 'RISK_TEAM' LIMIT 1")->fetchColumn();
if ($roleId <= 0) {
    fwrite(STDERR, "RISK_TEAM role not found\n");
    db_close($db);
    exit(1);
}

$expected = [
    'thirdparty.template.view',
    'thirdparty.templateset.view',
    'thirdparty.report.view',
    'thirdparty.audit.view',
];
$missing = [];
foreach ($expected as $key) {
    $permId = (int) $db->query("SELECT id FROM permissions WHERE `key` = " . $db->quote($key) . ' LIMIT 1')->fetchColumn();
    if ($permId <= 0) {
        continue;
    }
    $has = (int) $db->query(
        "SELECT COUNT(*) FROM role_permissions WHERE role_id = {$roleId} AND permission_id = {$permId}"
    )->fetchColumn();
    if ($has === 0) {
        $missing[] = $key;
    }
}

if ($missing === [] && count($expected) === 4) {
    $permCount = (int) $db->query(
        "SELECT COUNT(*) FROM permissions WHERE `key` IN ('thirdparty.template.view','thirdparty.templateset.view','thirdparty.report.view','thirdparty.audit.view')"
    )->fetchColumn();
    if ($permCount === 4) {
        echo "Migration 117: already applied (RISK_TEAM has all thirdparty read capabilities)\n";
        db_close($db);
        exit(0);
    }
}

if ($dryRun) {
    echo "Migration 117 dry-run: would grant thirdparty read capabilities to RISK_TEAM (role_id={$roleId})\n";
    if ($missing !== []) {
        echo '  Missing grants: ' . implode(', ', $missing) . "\n";
    }
    db_close($db);
    exit(0);
}

$sql = file_get_contents($sqlFile);
$db->beginTransaction();
try {
    $db->exec($sql);
    $db->commit();
    echo "Migration 117 applied: thirdparty read capabilities → RISK_TEAM\n";
} catch (Throwable $e) {
    $db->rollBack();
    fwrite(STDERR, 'Migration 117 failed: ' . $e->getMessage() . "\n");
    db_close($db);
    exit(1);
}

db_close($db);
exit(0);
