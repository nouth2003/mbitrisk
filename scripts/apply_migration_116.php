#!/usr/bin/env php
<?php

/**
 * Apply migration 116 — AUDITOR comment_risk_management (read-only policy alignment).
 *
 * Usage: php scripts/apply_migration_116.php [--dry-run]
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
$sqlFile = $root . '/database/migrations/116_auditor_comment_permission.sql';

if (!is_readable($sqlFile)) {
    fwrite(STDERR, "Missing migration file: {$sqlFile}\n");
    exit(1);
}

$db = db_open();

$roleId = (int) $db->query("SELECT id FROM roles WHERE UPPER(slug) = 'AUDITOR' LIMIT 1")->fetchColumn();
$permId = (int) $db->query("SELECT id FROM permissions WHERE `key` = 'comment_risk_management' LIMIT 1")->fetchColumn();

if ($roleId <= 0 || $permId <= 0) {
    fwrite(STDERR, "AUDITOR role or comment_risk_management permission not found\n");
    db_close($db);
    exit(1);
}

$exists = (int) $db->query(
    "SELECT COUNT(*) FROM role_permissions WHERE role_id = {$roleId} AND permission_id = {$permId}"
)->fetchColumn();

if ($exists > 0) {
    echo "Migration 116: already applied (AUDITOR has comment_risk_management)\n";
    db_close($db);
    exit(0);
}

if ($dryRun) {
    echo "Migration 116 dry-run: would grant comment_risk_management to AUDITOR (role_id={$roleId})\n";
    db_close($db);
    exit(0);
}

$sql = file_get_contents($sqlFile);
$db->beginTransaction();
try {
    $db->exec($sql);
    $db->commit();
    echo "Migration 116 applied: comment_risk_management → AUDITOR\n";
} catch (Throwable $e) {
    $db->rollBack();
    fwrite(STDERR, 'Migration 116 failed: ' . $e->getMessage() . "\n");
    db_close($db);
    exit(1);
}

db_close($db);
exit(0);
