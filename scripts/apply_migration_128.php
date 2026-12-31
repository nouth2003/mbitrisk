#!/usr/bin/env php
<?php

/**
 * Apply migration 128 — Security Assessment templates/profiles/risk generation (Phase 3).
 *
 * Usage: php scripts/apply_migration_128.php [--dry-run]
 * Inside Docker: docker exec mbrisk-web php /var/www/simplerisk/scripts/apply_migration_128.php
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
$sqlFile = $root . '/database/migrations/128_security_assessment.sql';

if (!is_readable($sqlFile)) {
    fwrite(STDERR, "Missing migration file: {$sqlFile}\n");
    exit(1);
}

$db = db_open();

$hasProfiles = function_exists('table_exists') && table_exists('project_security_profiles');
$hasTemplates = function_exists('table_exists') && table_exists('project_assessment_templates');
$hasLink = function_exists('field_exists_in_table') && field_exists_in_table('template_id', 'project_security_assessments');

if ($hasProfiles && $hasTemplates && $hasLink) {
    echo "Migration 128: already applied (profiles + templates + assessment.template_id present)\n";
    db_close($db);
    exit(0);
}

if ($dryRun) {
    echo "Migration 128 dry-run: would add profiles, templates/items, generated-risks junction, assessment.template_id\n";
    db_close($db);
    exit(0);
}

try {
    if (!$hasLink && function_exists('field_exists_in_table') && field_exists_in_table('id', 'project_security_assessments')) {
        $db->exec('ALTER TABLE `project_security_assessments` ADD `template_id` INT(11) DEFAULT NULL AFTER `assessment_type`');
        echo "Added project_security_assessments.template_id\n";
    }

    $sql = file_get_contents($sqlFile);
    $db->exec($sql);
    echo "Migration 128 applied: profiles (" . $db->query("SELECT COUNT(*) FROM project_security_profiles")->fetchColumn() .
        "), templates (" . $db->query("SELECT COUNT(*) FROM project_assessment_templates")->fetchColumn() .
        "), items (" . $db->query("SELECT COUNT(*) FROM project_assessment_template_items")->fetchColumn() . ")\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'Migration 128 failed: ' . $e->getMessage() . "\n");
    db_close($db);
    exit(1);
}

db_close($db);
exit(0);