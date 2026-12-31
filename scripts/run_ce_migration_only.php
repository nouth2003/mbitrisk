<?php

declare(strict_types=1);

/**
 * Apply CE migration steps only (when full upgrade chain is blocked).
 * Usage: php scripts/run_ce_migration_only.php
 */

if (php_sapi_name() !== 'cli') {
    exit(1);
}

chdir(dirname(__DIR__));
require_once realpath(__DIR__ . '/../includes/functions.php');
require_once realpath(__DIR__ . '/../includes/ce_risk_scoring.php');

$db = db_open();

echo "CE migration (direct)\n";

if (!table_exists('risk_control_effectiveness')) {
    echo "Creating risk_control_effectiveness...\n";
    $db->exec("
        CREATE TABLE `risk_control_effectiveness` (
          `id` INT NOT NULL AUTO_INCREMENT,
          `risk_id` INT NOT NULL,
          `control_id` INT NULL,
          `effectiveness_likelihood` DECIMAL(5,4) NOT NULL DEFAULT 0.0000,
          `effectiveness_impact` DECIMAL(5,4) NOT NULL DEFAULT 0.0000,
          `status` ENUM('current','planned') NOT NULL DEFAULT 'current',
          `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
          `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
          PRIMARY KEY (`id`),
          KEY `idx_rce_risk_status` (`risk_id`, `status`),
          UNIQUE KEY `uq_rce_risk_control_status` (`risk_id`, `control_id`, `status`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
}

if (!field_exists_in_table('target_risk', 'risk_scoring') && field_exists_in_table('residual_risk_new', 'risk_scoring')) {
    echo "Renaming residual_risk_new -> target_risk...\n";
    $db->exec("ALTER TABLE `risk_scoring` CHANGE `residual_risk_new` `target_risk` DOUBLE NOT NULL DEFAULT 0");
}

if (!field_exists_in_table('manual_override_current', 'risk_scoring')) {
    $db->exec("ALTER TABLE `risk_scoring` ADD `manual_override_current` TINYINT(1) NOT NULL DEFAULT 0");
}
if (!field_exists_in_table('manual_override_target', 'risk_scoring')) {
    $db->exec("ALTER TABLE `risk_scoring` ADD `manual_override_target` TINYINT(1) NOT NULL DEFAULT 0");
}

if (field_exists_in_table('mitigation_percent', 'mitigations')) {
    echo "Dropping mitigations.mitigation_percent...\n";
    $db->exec("ALTER TABLE `mitigations` DROP COLUMN `mitigation_percent`");
}
if (field_exists_in_table('planned_mitigation_percent', 'mitigations')) {
    echo "Dropping mitigations.planned_mitigation_percent...\n";
    $db->exec("ALTER TABLE `mitigations` DROP COLUMN `planned_mitigation_percent`");
}

$stmt = $db->prepare("INSERT IGNORE INTO `settings` (`name`, `value`) VALUES ('risk_scoring_engine', 'control_effectiveness')");
$stmt->execute();

echo "Recalculating scores...\n";
$ids = $db->query("SELECT id FROM risk_scoring ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
$n = 0;
foreach ($ids as $internal_id) {
    persist_risk_scores_from_ce(get_display_risk_id((int) $internal_id));
    $n++;
}
echo "Recalculated {$n} risks.\n";

db_close($db);
echo "Done.\n";
