#!/usr/bin/env php
<?php

/**
 * Apply migration 130 — Compliance Integration: Assignments (Phase 5).
 *
 * Usage: php scripts/apply_migration_130.php [--dry-run]
 * Inside Docker: docker exec mbrisk-web php /var/www/simplerisk/scripts/apply_migration_130.php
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
$sqlFile = $root . '/database/migrations/130_compliance_integration.sql';

if (!is_readable($sqlFile)) {
    fwrite(STDERR, "Missing migration file: {$sqlFile}\n");
    exit(1);
}

$db = db_open();

$hasAssignments = function_exists('table_exists') && table_exists('compliance_assignments');
$hasLink = function_exists('field_exists_in_table') && field_exists_in_table('assignment_id', 'framework_control_test_audits');
$hasPerm = false;
try {
    $stmt = $db->query("SELECT COUNT(*) FROM permissions WHERE `key` = 'compliance.view'");
    $hasPerm = ((int) $stmt->fetchColumn()) > 0;
} catch (Throwable $e) {
    $hasPerm = false;
}

if ($hasAssignments && $hasLink && $hasPerm) {
    echo "Migration 130: already applied (assignments + audit.assignment_id + permissions present)\n";
    db_close($db);
    exit(0);
}

if ($dryRun) {
    echo "Migration 130 dry-run: would create compliance_assignments, add audit.assignment_id, UNIQUE(result test_audit_id), compliance.* permissions\n";
    db_close($db);
    exit(0);
}

try {
    // ---- Precheck: duplicate result rows must not block UNIQUE(test_audit_id) ----
    $dups = (int) $db->query(
        'SELECT COUNT(*) FROM (SELECT test_audit_id FROM framework_control_test_results GROUP BY test_audit_id HAVING COUNT(*) > 1) d'
    )->fetchColumn();
    if ($dups > 0) {
        fwrite(STDERR, "Migration 130 BLOCKED: {$dups} duplicate test_audit_id rows exist in framework_control_test_results. Resolve before adding UNIQUE.\n");
        db_close($db);
        exit(1);
    }

    // ---- Execution linkage ----
    if (!$hasLink) {
        $db->exec('ALTER TABLE `framework_control_test_audits` ADD `assignment_id` INT(11) DEFAULT NULL AFTER `test_id`');
        echo "Added framework_control_test_audits.assignment_id\n";
    }
    if (function_exists('index_exists_on_table') && !index_exists_on_table('idx_audits_assignment', 'framework_control_test_audits')) {
        $db->exec('CREATE INDEX `idx_audits_assignment` ON `framework_control_test_audits` (`assignment_id`)');
        echo "Added idx_audits_assignment\n";
    }

    // ---- Single authoritative result per execution ----
    if (function_exists('index_exists_on_table') && !index_exists_on_table('uq_audit_result', 'framework_control_test_results')) {
        $db->exec('ALTER TABLE `framework_control_test_results` ADD UNIQUE KEY `uq_audit_result` (`test_audit_id`)');
        echo "Added UNIQUE uq_audit_result on results.test_audit_id\n";
    }

    // ---- Assignment table + permissions ----
    $sql = file_get_contents($sqlFile);
    $db->exec($sql);
    echo "Migration 130 applied: compliance_assignments, audit.assignment_id, UNIQUE result, compliance.* permissions\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'Migration 130 failed: ' . $e->getMessage() . "\n");
    db_close($db);
    exit(1);
}

db_close($db);
exit(0);