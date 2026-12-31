#!/usr/bin/env php
<?php

/**
 * Apply migration 142 — Project Management MVP (isolated module).
 *
 * Usage: php scripts/apply_migration_142.php [--dry-run]
 * Inside Docker: docker exec mbrisk-web php /var/www/simplerisk/scripts/apply_migration_142.php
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
$sqlFile = $root . '/database/migrations/142_mvp_project_controls.sql';

if (!is_readable($sqlFile)) {
    fwrite(STDERR, "Missing migration file: {$sqlFile}\n");
    exit(1);
}

$db = db_open();

$hasTable = function_exists('table_exists') && table_exists('mvp_project_risk_controls');

if ($hasTable) {
    echo "Migration 142: already applied (mvp_project_risk_controls table present)\n";
    db_close($db);
    exit(0);
}

if ($dryRun) {
    echo "Migration 142 dry-run: would create 5 mvp_* tables\n";
    db_close($db);
    exit(0);
}

try {
    $db->exec(file_get_contents($sqlFile));
    $count = (int) $db->query(
        "SELECT COUNT(*) FROM information_schema.tables
         WHERE table_schema = DATABASE() AND table_name LIKE 'mvp%'"
    )->fetchColumn();
    echo "Migration 142 applied: {$count} mvp_* tables created\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'Migration 142 failed: ' . $e->getMessage() . "\n");
    db_close($db);
    exit(1);
}

db_close($db);
exit(0);
