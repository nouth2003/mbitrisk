#!/usr/bin/env php
<?php

/**
 * Apply migration 139 — archive historical Risk Review snapshots before a
 * Risk delete cascades them away.
 *
 * Usage:
 *   php scripts/apply_migration_139.php --dry-run
 *   php scripts/apply_migration_139.php --apply
 *
 * Inside Docker:
 *   docker exec mbrisk-web php /var/www/simplerisk/scripts/apply_migration_139.php --dry-run
 *   docker exec -e DB_DATABASE=mbrisk_test123 mbrisk-web \
 *     php /var/www/simplerisk/scripts/apply_migration_139.php --apply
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

$apply = in_array('--apply', $argv ?? [], true);
$db = db_open();

$tableExists = static function (PDO $db, string $table): bool {
    $stmt = $db->prepare('SHOW TABLES LIKE :table');
    $stmt->execute([':table' => $table]);
    return (bool) $stmt->fetchColumn();
};
$triggerExists = static function (PDO $db, string $trigger): bool {
    $stmt = $db->prepare("
        SELECT COUNT(*)
        FROM information_schema.TRIGGERS
        WHERE TRIGGER_SCHEMA = DATABASE() AND TRIGGER_NAME = :trigger
    ");
    $stmt->execute([':trigger' => $trigger]);
    return (int) $stmt->fetchColumn() > 0;
};
$indexExists = static function (PDO $db, string $table, string $index): bool {
    $stmt = $db->prepare('SHOW INDEX FROM `' . $table . '` WHERE Key_name = :index');
    $stmt->execute([':index' => $index]);
    return (bool) $stmt->fetch(PDO::FETCH_ASSOC);
};

$triggerName = 'trg_risks_archive_review_snapshots';
$createTableSql = <<<SQL
CREATE TABLE risk_review_snapshot_archive (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    original_snapshot_id INT NOT NULL,
    review_cycle_id INT NOT NULL,
    original_risk_id INT NOT NULL,
    risk_code VARCHAR(50) NULL,
    prefix_code VARCHAR(20) NULL,
    risk_name VARCHAR(255) NOT NULL,
    risk_category VARCHAR(100) NULL,
    risk_assessment TEXT NULL,
    cia_confidentiality DECIMAL(5,2) NULL,
    cia_integrity DECIMAL(5,2) NULL,
    cia_availability DECIMAL(5,2) NULL,
    inherent_likelihood DECIMAL(5,2) NULL,
    inherent_impact DECIMAL(5,2) NULL,
    inherent_risk_score DECIMAL(10,2) NULL,
    current_likelihood DECIMAL(5,2) NULL,
    current_impact DECIMAL(5,2) NULL,
    current_risk_score DECIMAL(10,2) NULL,
    current_solution TEXT NULL,
    target_likelihood DECIMAL(5,2) NULL,
    target_impact DECIMAL(5,2) NULL,
    target_risk_score DECIMAL(10,2) NULL,
    security_requirements TEXT NULL,
    current_controls_summary TEXT NULL,
    target_strategy TEXT NULL,
    target_controls_summary TEXT NULL,
    snapshot_timestamp DATETIME NULL,
    created_at DATETIME NOT NULL,
    created_by_user_id INT NOT NULL,
    archived_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    archived_by INT NOT NULL DEFAULT 0,
    operation_id VARCHAR(64) NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uk_rrsa_original (original_snapshot_id),
    KEY idx_rrsa_risk (original_risk_id, archived_at),
    KEY idx_rrsa_cycle (review_cycle_id, archived_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
SQL;

$createTriggerSql = <<<SQL
CREATE TRIGGER {$triggerName}
BEFORE DELETE ON risks
FOR EACH ROW
INSERT INTO risk_review_snapshot_archive
    (original_snapshot_id, review_cycle_id, original_risk_id,
     risk_code, prefix_code, risk_name, risk_category, risk_assessment,
     cia_confidentiality, cia_integrity, cia_availability,
     inherent_likelihood, inherent_impact, inherent_risk_score,
     current_likelihood, current_impact, current_risk_score, current_solution,
     target_likelihood, target_impact, target_risk_score, security_requirements,
     current_controls_summary, target_strategy, target_controls_summary,
     snapshot_timestamp, created_at, created_by_user_id,
     archived_at, archived_by, operation_id)
SELECT s.id, s.review_cycle_id, OLD.id,
       s.risk_code, s.prefix_code, s.risk_name, s.risk_category, s.risk_assessment,
       s.cia_confidentiality, s.cia_integrity, s.cia_availability,
       s.inherent_likelihood, s.inherent_impact, s.inherent_risk_score,
       s.current_likelihood, s.current_impact, s.current_risk_score, s.current_solution,
       s.target_likelihood, s.target_impact, s.target_risk_score, s.security_requirements,
       s.current_controls_summary, s.target_strategy, s.target_controls_summary,
       s.snapshot_timestamp, s.created_at, s.created_by_user_id,
       NOW(), 0, 'trigger'
FROM risk_review_snapshots s
WHERE s.risk_id = OLD.id
ON DUPLICATE KEY UPDATE original_snapshot_id = original_snapshot_id
SQL;

try {
    if (!$tableExists($db, 'risks') || !$tableExists($db, 'risk_review_snapshots')) {
        fwrite(STDERR, "Migration 139 requires risks and risk_review_snapshots.\n");
        db_close($db);
        exit(1);
    }

    $hasTable = $tableExists($db, 'risk_review_snapshot_archive');
    $hasTrigger = $triggerExists($db, $triggerName);
    $hasOriginalKey = $hasTable && $indexExists($db, 'risk_review_snapshot_archive', 'uk_rrsa_original');

    $actions = [];
    if (!$hasTable) {
        $actions[] = 'create risk_review_snapshot_archive';
    } elseif (!$hasOriginalKey) {
        $actions[] = 'add risk_review_snapshot_archive unique original key';
    }
    if (!$hasTrigger) {
        $actions[] = 'create trigger ' . $triggerName;
    }

    if (empty($actions)) {
        echo "Migration 139: already applied\n";
        db_close($db);
        exit(0);
    }

    echo "Migration 139 planned actions:\n - " . implode("\n - ", $actions) . "\n";
    if (!$apply) {
        echo "DRY-RUN: no changes applied. Re-run with --apply.\n";
        db_close($db);
        exit(0);
    }

    if (!$hasTable) {
        $db->exec($createTableSql);
        echo "Created risk_review_snapshot_archive\n";
    } elseif (!$hasOriginalKey) {
        $db->exec('ALTER TABLE risk_review_snapshot_archive ADD UNIQUE KEY uk_rrsa_original (original_snapshot_id)');
        echo "Added risk_review_snapshot_archive unique original key\n";
    }

    if (!$hasTrigger) {
        // Drop a stale trigger before recreating it; the trigger name is fixed.
        $db->exec('DROP TRIGGER IF EXISTS ' . $triggerName);
        $db->exec($createTriggerSql);
        echo "Created trigger {$triggerName}\n";
    }

    $ok = $tableExists($db, 'risk_review_snapshot_archive')
        && $indexExists($db, 'risk_review_snapshot_archive', 'uk_rrsa_original')
        && $triggerExists($db, $triggerName);
    if (!$ok) {
        fwrite(STDERR, "Migration 139 verification failed after apply.\n");
        db_close($db);
        exit(1);
    }
} catch (Throwable $e) {
    fwrite(STDERR, 'Migration 139 failed: ' . $e->getMessage() . "\n");
    db_close($db);
    exit(1);
}

echo "Migration 139 complete\n";
db_close($db);
exit(0);
