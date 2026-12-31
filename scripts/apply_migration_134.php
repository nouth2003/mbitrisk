#!/usr/bin/env php
<?php

/**
 * Apply migration 134 — Project ↔ Risk relationship (P6).
 *
 * Usage: php scripts/apply_migration_134.php [--dry-run]
 * Inside Docker: docker exec mbrisk-web php /var/www/simplerisk/scripts/apply_migration_134.php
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
$sqlFile = $root . '/database/migrations/134_project_risks.sql';

if (!is_readable($sqlFile)) {
    fwrite(STDERR, "Missing migration file: {$sqlFile}\n");
    exit(1);
}

$db = db_open();

$hasTable = function_exists('table_exists') && table_exists('project_risks');

if ($hasTable) {
    echo "Migration 134: already applied (project_risks table present)\n";
    db_close($db);
    exit(0);
}

if ($dryRun) {
    echo "Migration 134 dry-run: would create project_risks junction + backfill\n";
    db_close($db);
    exit(0);
}

try {
    $sql = file_get_contents($sqlFile);
    $db->exec($sql);
    $count = (int) $db->query('SELECT COUNT(*) FROM project_risks')->fetchColumn();
    echo "Migration 134 applied: project_risks junction + backfilled {$count} existing links\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'Migration 134 failed: ' . $e->getMessage() . "\n");
    db_close($db);
    exit(1);
}

db_close($db);
exit(0);