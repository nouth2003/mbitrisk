#!/usr/bin/env php
<?php

/**
 * Guarded Risk orphan cleanup (V-04).
 *
 * Dry-run is the default. Nothing is deleted unless BOTH flags are present:
 *   --apply --backup-confirmed
 *
 * Only tables classified as `delete` in risk_delete_dependency_policy() are
 * accepted. Historical/audit (`retain`) and cascade-owned history are never
 * touched.
 *
 * Usage:
 *   php scripts/cleanup_risk_orphans.php --live
 *   php scripts/cleanup_risk_orphans.php --derived
 *   php scripts/cleanup_risk_orphans.php --tables=risk_controls,risk_ce_state_cache
 *   php scripts/cleanup_risk_orphans.php --live --apply --backup-confirmed
 *
 * Inside Docker:
 *   docker exec mbrisk-web php /var/www/simplerisk/scripts/cleanup_risk_orphans.php --live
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
require_once $root . '/includes/risk_delete_integrity.php';

$args = $argv ?? [];
$apply = in_array('--apply', $args, true);
$backupConfirmed = in_array('--backup-confirmed', $args, true);
$includeLive = in_array('--live', $args, true);
$includeDerived = in_array('--derived', $args, true);

$explicitTables = [];
foreach ($args as $arg) {
    if (str_starts_with($arg, '--tables=')) {
        $explicitTables = array_values(array_filter(array_map('trim', explode(',', substr($arg, 9)))));
    }
}

$liveTables = [
    'risk_controls',
    'risk_control_effectiveness',
    'ce_risk_controls',
    'project_risks',
    'project_assessment_to_risks',
    'framework_control_test_results_to_risks',
    'control_actions',
    'control_risk_coverage',
    'control_proposal_risk_map',
    'mitigation_accept_users',
    'review_cycle_risks',
    'review_cycle_risk_approvals',
    'ai_classification_risk_links',
    'jira_issues',
];
$derivedTables = [
    'risk_ce_state_cache',
    'risk_implicit_control_map',
    'risk_synthetic_target_map',
];

$targets = [];
if (!empty($explicitTables)) {
    $targets = $explicitTables;
} else {
    if ($includeLive) {
        $targets = array_merge($targets, $liveTables);
    }
    if ($includeDerived) {
        $targets = array_merge($targets, $derivedTables);
    }
}
$targets = array_values(array_unique(array_filter($targets)));

if (empty($targets)) {
    fwrite(STDERR, "No target class selected. Use --live, --derived, or --tables=...\n");
    exit(1);
}

if ($apply && !$backupConfirmed) {
    fwrite(STDERR, "Refusing --apply without --backup-confirmed. Take an approved DB backup first.\n");
    exit(1);
}

$policy = risk_delete_dependency_policy();
$deletable = array_fill_keys($policy['delete'], true);
$invalid = array_values(array_filter($targets, static fn($table) => !isset($deletable[$table])));
if (!empty($invalid)) {
    fwrite(STDERR, "Refusing cleanup: table(s) are not classified as delete: " . implode(', ', $invalid) . "\n");
    exit(1);
}

$db = db_open();

try {
    $riskCount = (int) $db->query('SELECT COUNT(*) FROM risks')->fetchColumn();
    if ($riskCount === 0) {
        fwrite(STDERR, "Refusing cleanup: the risks table is empty. This usually means a wrong database.\n");
        db_close($db);
        exit(1);
    }

    $plan = [];
    foreach ($targets as $table) {
        $exists = (bool) $db->query("SHOW TABLES LIKE " . $db->quote($table))->fetchColumn();
        if (!$exists) {
            echo "SKIP missing table {$table}\n";
            continue;
        }
        $orphans = (int) $db->query("SELECT COUNT(*) FROM `{$table}` x LEFT JOIN `risks` r ON r.id = x.risk_id WHERE r.id IS NULL")->fetchColumn();
        $total = (int) $db->query("SELECT COUNT(*) FROM `{$table}`")->fetchColumn();
        $plan[$table] = $orphans;
        printf("%-46s orphans=%d total=%d\n", $table, $orphans, $total);
    }

    if (!$apply) {
        echo "\nDRY-RUN: no rows deleted. Re-run with --apply --backup-confirmed after an approved backup.\n";
        db_close($db);
        exit(0);
    }

    $db->beginTransaction();
    $deleted = [];
    foreach ($plan as $table => $orphans) {
        if ($orphans <= 0) {
            continue;
        }
        $stmt = $db->exec("DELETE FROM `{$table}` WHERE risk_id NOT IN (SELECT id FROM risks)");
        $deleted[$table] = (int) $stmt;
    }
    $db->commit();

    echo "\nDeleted orphan rows:\n";
    $sum = 0;
    foreach ($deleted as $table => $count) {
        printf("  %-46s %d\n", $table, $count);
        $sum += $count;
    }
    printf("  %-46s %d\n", 'TOTAL', $sum);
} catch (Throwable $e) {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    fwrite(STDERR, 'Cleanup failed: ' . $e->getMessage() . "\n");
    db_close($db);
    exit(1);
}

db_close($db);
exit(0);
