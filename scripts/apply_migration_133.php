#!/usr/bin/env php
<?php

/**
 * Apply migration 133 — Post-Production Security Monitoring & Reassessment (Phase 8).
 *
 * Usage: php scripts/apply_migration_133.php [--dry-run]
 * Inside Docker: docker exec mbrisk-web php /var/www/simplerisk/scripts/apply_migration_133.php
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
$sqlFile = $root . '/database/migrations/133_security_monitoring.sql';

if (!is_readable($sqlFile)) {
    fwrite(STDERR, "Missing migration file: {$sqlFile}\n");
    exit(1);
}

$db = db_open();

$hasTable = function_exists('table_exists') && table_exists('security_monitoring');
$hasPerm = false;
try {
    $stmt = $db->query("SELECT COUNT(*) FROM permissions WHERE `key` = 'project.monitoring.view'");
    $hasPerm = ((int) $stmt->fetchColumn()) > 0;
} catch (Throwable $e) {
    $hasPerm = false;
}

if ($hasTable && $hasPerm) {
    echo "Migration 133: already applied (security monitoring tables + permissions present)\n";
    db_close($db);
    exit(0);
}

if ($dryRun) {
    echo "Migration 133 dry-run: would create security_monitoring* tables + project.monitoring.* permissions\n";
    db_close($db);
    exit(0);
}

try {
    $sql = file_get_contents($sqlFile);
    $db->exec($sql);
    echo "Migration 133 applied: security_monitoring_policies/triggers/monitoring/posture/reassessments + project.monitoring.* permissions\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'Migration 133 failed: ' . $e->getMessage() . "\n");
    db_close($db);
    exit(1);
}

db_close($db);
exit(0);