#!/usr/bin/env php
<?php

/**
 * Apply migration 119 — AI System Classification module.
 *
 * - Extends existing ai_classification_* / ai_* tables
 * - Adds ai_classification_evidence + AI Classification permissions
 * - Replaces the legacy orphaned seed with the spec-aligned rule/question set
 *
 * Usage: php scripts/apply_migration_119.php [--dry-run]
 * Inside Docker: docker exec mbrisk-web php /var/www/simplerisk/scripts/apply_migration_119.php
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
$sqlFile = $root . '/database/migrations/119_ai_classification.sql';

if (!is_readable($sqlFile)) {
    fwrite(STDERR, "Missing migration file: {$sqlFile}\n");
    exit(1);
}

$db = db_open();

// Guard: already applied when the spec-aligned marker rule + evidence table exist.
$marker = 0;
try {
    $stmt = $db->query("SELECT COUNT(*) FROM ai_classification_rules WHERE rule_code = 'HIGH_BANKING_TRANSACTION'");
    $marker = (int) $stmt->fetchColumn();
} catch (Throwable $e) {
    $marker = 0;
}
$evidenceExists = false;
try {
    $stmt = $db->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'ai_classification_evidence'");
    $evidenceExists = ((int) $stmt->fetchColumn()) > 0;
} catch (Throwable $e) {
    $evidenceExists = false;
}

if ($marker > 0 && $evidenceExists) {
    echo "Migration 119: already applied (spec-aligned rules + evidence table present)\n";
    db_close($db);
    exit(0);
}

if ($dryRun) {
    echo "Migration 119 dry-run: would extend ai_classification_* schema, add evidence table + permissions, re-seed rules/questions\n";
    db_close($db);
    exit(0);
}

// Extend the legacy CHECK constraints that block the spec-aligned seed:
//   - chk_ai_classification_questions_answer_type -> add YES_NO
//   - chk_ai_cond_groups_logic -> add NONE
// Both are dropped (if present) and re-created with the extended value set.
$constraintDdl = [
    [
        'table'  => 'ai_classification_questions',
        'name'   => 'chk_ai_classification_questions_answer_type',
        'def'    => "ALTER TABLE `ai_classification_questions` ADD CONSTRAINT `chk_ai_classification_questions_answer_type` CHECK (`answer_type` in ('SINGLE_SELECT','MULTI_SELECT','SELECT','TEXT','NUMBER','DATE','FILE','YES_NO'))",
        'drop'   => "ALTER TABLE `ai_classification_questions` DROP CONSTRAINT `chk_ai_classification_questions_answer_type`",
    ],
    [
        'table'  => 'ai_classification_condition_groups',
        'name'   => 'chk_ai_cond_groups_logic',
        'def'    => "ALTER TABLE `ai_classification_condition_groups` ADD CONSTRAINT `chk_ai_cond_groups_logic` CHECK (`group_logic` in ('ALL','ANY','NONE'))",
        'drop'   => "ALTER TABLE `ai_classification_condition_groups` DROP CONSTRAINT `chk_ai_cond_groups_logic`",
    ],
];

try {
    $db->exec('SET FOREIGN_KEY_CHECKS=0');

    foreach ($constraintDdl as $c) {
        // Drop if the legacy constraint exists (idempotent).
        $has = false;
        try {
            $stmt = $db->prepare("SELECT COUNT(*) FROM information_schema.CHECK_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND CONSTRAINT_NAME = ? AND TABLE_NAME = ?");
            $stmt->execute([$c['name'], $c['table']]);
            $has = ((int) $stmt->fetchColumn()) > 0;
        } catch (Throwable $e) {
            $has = false;
        }
        if ($has) {
            $db->exec($c['drop']);
            echo 'Dropped legacy constraint ' . $c['name'] . "\n";
        }

        // Re-create with extended value set (skip if already correct).
        $needAdd = true;
        try {
            $stmt = $db->prepare("SELECT CHECK_CLAUSE FROM information_schema.CHECK_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND CONSTRAINT_NAME = ? AND TABLE_NAME = ?");
            $stmt->execute([$c['name'], $c['table']]);
            $clause = (string) $stmt->fetchColumn();
            $needAdd = $clause === '';
        } catch (Throwable $e) {
            $needAdd = true;
        }
        if ($needAdd) {
            $db->exec($c['def']);
            echo 'Added extended constraint ' . $c['name'] . "\n";
        }
    }

    $sql = file_get_contents($sqlFile);
    $db->exec($sql);
    $db->exec('SET FOREIGN_KEY_CHECKS=1');
    echo "Migration 119 applied: AI System Classification module (rule set version 1.0.0, 12 questions, 4 rules, 5 permissions)\n";
} catch (Throwable $e) {
    try {
        $db->exec('SET FOREIGN_KEY_CHECKS=1');
    } catch (Throwable $ignore) {
    }
    fwrite(STDERR, 'Migration 119 failed: ' . $e->getMessage() . "\n");
    db_close($db);
    exit(1);
}

db_close($db);
exit(0);
