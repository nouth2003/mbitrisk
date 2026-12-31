#!/usr/bin/env php
<?php

/**
 * Apply migration 127 — Security Intake (Phase 2).
 *
 * - Adds project security-intake registration columns
 * - Creates security_classification_factors + security_classification_tiers
 * - Seeds deterministic default classification rules + tier mapping
 *
 * Usage: php scripts/apply_migration_127.php [--dry-run]
 * Inside Docker: docker exec mbrisk-web php /var/www/simplerisk/scripts/apply_migration_127.php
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
$sqlFile = $root . '/database/migrations/127_security_intake.sql';

if (!is_readable($sqlFile)) {
    fwrite(STDERR, "Missing migration file: {$sqlFile}\n");
    exit(1);
}

$db = db_open();

// Guard: already applied when the classification column + config tables exist.
$hasClass = function_exists('field_exists_in_table') && field_exists_in_table('security_classification', 'projects');
$hasFactors = function_exists('table_exists') && table_exists('security_classification_factors');
$hasTiers = function_exists('table_exists') && table_exists('security_classification_tiers');

if ($hasClass && $hasFactors && $hasTiers) {
    echo "Migration 127: already applied (intake columns + classification config present)\n";
    db_close($db);
    exit(0);
}

if ($dryRun) {
    echo "Migration 127 dry-run: would add project intake columns and seed classification factors/tiers\n";
    db_close($db);
    exit(0);
}

$intakeColumns = [
    'project_owner'           => "ALTER TABLE `projects` ADD `project_owner` INT(11) DEFAULT NULL AFTER `business_owner`",
    'technical_owner'         => "ALTER TABLE `projects` ADD `technical_owner` INT(11) DEFAULT NULL AFTER `project_owner`",
    'project_type'            => "ALTER TABLE `projects` ADD `project_type` VARCHAR(50) DEFAULT NULL AFTER `technical_owner`",
    'planned_go_live'         => "ALTER TABLE `projects` ADD `planned_go_live` DATE DEFAULT NULL AFTER `project_type`",
    'internet_exposure'       => "ALTER TABLE `projects` ADD `internet_exposure` VARCHAR(20) DEFAULT NULL AFTER `data_classification`",
    'criticality'             => "ALTER TABLE `projects` ADD `criticality` VARCHAR(20) DEFAULT NULL AFTER `internet_exposure`",
    'third_party'             => "ALTER TABLE `projects` ADD `third_party` VARCHAR(20) DEFAULT NULL AFTER `criticality`",
    'cloud'                   => "ALTER TABLE `projects` ADD `cloud` VARCHAR(20) DEFAULT NULL AFTER `third_party`",
    'ai_used'                 => "ALTER TABLE `projects` ADD `ai_used` VARCHAR(20) DEFAULT NULL AFTER `cloud`",
    'privileged_access'       => "ALTER TABLE `projects` ADD `privileged_access` VARCHAR(20) DEFAULT NULL AFTER `ai_used`",
    'security_classification' => "ALTER TABLE `projects` ADD `security_classification` VARCHAR(20) DEFAULT NULL AFTER `privileged_access`",
    'classification_points'   => "ALTER TABLE `projects` ADD `classification_points` INT(11) DEFAULT NULL AFTER `security_classification`",
    'classification_rules'    => "ALTER TABLE `projects` ADD `classification_rules` TEXT DEFAULT NULL AFTER `classification_points`",
    'classification_override' => "ALTER TABLE `projects` ADD `classification_override` VARCHAR(20) DEFAULT NULL AFTER `classification_rules`",
    'classification_override_by' => "ALTER TABLE `projects` ADD `classification_override_by` INT(11) DEFAULT NULL AFTER `classification_override`",
    'classification_override_at' => "ALTER TABLE `projects` ADD `classification_override_at` DATETIME DEFAULT NULL AFTER `classification_override_by`",
];

try {
    foreach ($intakeColumns as $column => $ddl) {
        if (!field_exists_in_table($column, 'projects')) {
            $db->exec($ddl);
            echo "Added projects.{$column}\n";
        }
    }

    $sql = file_get_contents($sqlFile);
    $db->exec($sql);
    echo "Migration 127 applied: project intake columns + classification factors (" .
        $db->query("SELECT COUNT(*) FROM `security_classification_factors`")->fetchColumn() .
        ") and tiers (" .
        $db->query("SELECT COUNT(*) FROM `security_classification_tiers`")->fetchColumn() .
        ")\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'Migration 127 failed: ' . $e->getMessage() . "\n");
    db_close($db);
    exit(1);
}

db_close($db);
exit(0);