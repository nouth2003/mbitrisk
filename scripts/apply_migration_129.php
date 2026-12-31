#!/usr/bin/env php
<?php

/**
 * Apply migration 129 — Phase 1-3 hardening + Phase 4 Findings & Remediation.
 *
 * Usage: php scripts/apply_migration_129.php [--dry-run]
 * Inside Docker: docker exec mbrisk-web php /var/www/simplerisk/scripts/apply_migration_129.php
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
$sqlFile = $root . '/database/migrations/129_findings_remediation.sql';

if (!is_readable($sqlFile)) {
    fwrite(STDERR, "Missing migration file: {$sqlFile}\n");
    exit(1);
}

$db = db_open();

$hasCalc = function_exists('field_exists_in_table') && field_exists_in_table('classification_calculated', 'projects');
$hasFindings = function_exists('table_exists') && table_exists('project_findings');
$hasPerm = false;
try {
    $stmt = $db->query("SELECT COUNT(*) FROM permissions WHERE `key` = 'project.finding.view'");
    $hasPerm = ((int) $stmt->fetchColumn()) > 0;
} catch (Throwable $e) {
    $hasPerm = false;
}

if ($hasCalc && $hasFindings && $hasPerm) {
    // Ensure the remediation duplicate-prevention index exists even when the
    // migration was applied before it was introduced.
    if (function_exists('index_exists_on_table') && !index_exists_on_table('uq_finding_rem', 'project_finding_remediations')) {
        $db->exec('ALTER TABLE `project_finding_remediations` ADD UNIQUE KEY `uq_finding_rem` (`finding_id`, `description`)');
        echo "Added uq_finding_rem unique index\n";
    }
    echo "Migration 129: already applied (classification_calculated + findings + permissions present)\n";
    db_close($db);
    exit(0);
}

if ($dryRun) {
    echo "Migration 129 dry-run: would add classification audit columns, tier CHECK, control_resolution, findings/remediation/retest tables + permissions\n";
    db_close($db);
    exit(0);
}

try {
    // ---- Phase 2 hardening: classification auditability ----
    foreach ([
        'classification_calculated' => "ALTER TABLE `projects` ADD `classification_calculated` VARCHAR(20) DEFAULT NULL AFTER `security_classification`",
        'classification_override_reason' => "ALTER TABLE `projects` ADD `classification_override_reason` VARCHAR(255) DEFAULT NULL AFTER `classification_override_at`",
        'classification_config_fingerprint' => "ALTER TABLE `projects` ADD `classification_config_fingerprint` VARCHAR(64) DEFAULT NULL AFTER `classification_rules`",
    ] as $col => $ddl) {
        if (!field_exists_in_table($col, 'projects')) {
            $db->exec($ddl);
            echo "Added projects.{$col}\n";
        }
    }
    // Backfill calculated classification from current effective value (safe no-op when empty).
    $db->exec("UPDATE projects SET classification_calculated = COALESCE(NULLIF(security_classification,''), 'low') WHERE classification_calculated IS NULL AND security_classification IS NOT NULL");
    echo "Backfilled projects.classification_calculated\n";

    // ---- Phase 3 hardening: control resolution explicitness ----
    if (!field_exists_in_table('control_resolution', 'project_assessment_to_risks')) {
        $db->exec("ALTER TABLE `project_assessment_to_risks` ADD `control_resolution` ENUM('resolved','unresolved','not_required') DEFAULT NULL AFTER `template_item_id`");
        echo "Added project_assessment_to_risks.control_resolution\n";
    }
    if (!field_exists_in_table('control_id', 'project_assessment_to_risks')) {
        $db->exec("ALTER TABLE `project_assessment_to_risks` ADD `control_id` INT(11) DEFAULT NULL AFTER `control_resolution`");
        echo "Added project_assessment_to_risks.control_id\n";
    }

    // ---- Phase 2 hardening: tier sanity CHECK (safe: seeded data satisfies it) ----
    $hasCheck = false;
    try {
        $stmt = $db->prepare("SELECT COUNT(*) FROM information_schema.CHECK_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND CONSTRAINT_NAME = 'chk_classification_tier_minmax'");
        $stmt->execute();
        $hasCheck = ((int) $stmt->fetchColumn()) > 0;
    } catch (Throwable $e) {
        $hasCheck = false;
    }
    if (!$hasCheck) {
        $db->exec('ALTER TABLE `security_classification_tiers` ADD CONSTRAINT `chk_classification_tier_minmax` CHECK (`min_points` <= `max_points`)');
        echo "Added tier min/max CHECK constraint\n";
    }

    // ---- Phase 4: findings tables + permissions ----
    $sql = file_get_contents($sqlFile);
    $db->exec($sql);
    echo "Migration 129 applied: classification audit columns, control_resolution, findings tables, project.finding.* permissions\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'Migration 129 failed: ' . $e->getMessage() . "\n");
    db_close($db);
    exit(1);
}

db_close($db);
exit(0);