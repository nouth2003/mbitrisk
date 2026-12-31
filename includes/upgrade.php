<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

// Include required configuration files
require_once(realpath(__DIR__ . '/config.php'));
require_once(realpath(__DIR__ . '/functions.php'));
//require_once(realpath(__DIR__ . '/assessments.php'));
require_once(realpath(__DIR__ . '/reporting.php'));
require_once(realpath(__DIR__ . '/assets.php'));
require_once(realpath(__DIR__ . '/governance.php'));
require_once(realpath(__DIR__ . '/permissions.php'));

// Include the language file
// Ignoring detections related to language files
// @phan-suppress-next-line SecurityCheck-PathTraversal
require_once(language_file());
require_once(realpath(__DIR__ . '/../vendor/autoload.php'));

// These are here to make sure they're available when upgrading
if (!function_exists('index_exists_on_table')) {
    function index_exists_on_table($index_name, $table) {

        // Open the database connection
        $db = db_open();

        $stmt = $db->prepare("SHOW INDEX FROM `{$table}` WHERE `Key_name` = '{$index_name}';");
        $stmt->execute();

        // Fetch the results
        $results = $stmt->rowCount();

        // Close the database connection
        db_close($db);

        return $results;
    }

 }

/***************************************
 * FUNCTION: UPGRADE FROM 20250411-001 *
 ***************************************/
function upgrade_from_20250411001($db) {
    // Database version to upgrade
    $version_to_upgrade = '20250411-001';

    // Database version upgrading to
    $version_upgrading_to = '20250411-002';

    echo "Beginning SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";

    if (!field_exists_in_table('planned_mitigation_percent', 'mitigations')) {
        echo "Adding planned_mitigation_percent field to mitigations table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `mitigations` ADD `planned_mitigation_percent` INT NOT NULL DEFAULT 0 AFTER `mitigation_percent`;");
        $stmt->execute();
    }

    if (!field_exists_in_table('current_risk', 'risk_scoring')) {
        echo "Adding current_risk field to risk_scoring table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `risk_scoring` ADD `current_risk` DOUBLE NOT NULL DEFAULT 0 AFTER `calculated_risk`;");
        $stmt->execute();
    }

    if (!field_exists_in_table('residual_risk_new', 'risk_scoring')) {
        echo "Adding residual_risk_new field to risk_scoring table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `risk_scoring` ADD `residual_risk_new` DOUBLE NOT NULL DEFAULT 0 AFTER `current_risk`;");
        $stmt->execute();
    }

    echo "Backfilling current_risk and residual_risk_new values (batched).<br />\n";

    $stmt = $db->prepare("SELECT MAX(id) FROM risk_scoring");
    $stmt->execute();
    $max_id = (int)$stmt->fetchColumn();

    $batch_size = 500;
    $start_id = 1;

    $update_sql = "
        UPDATE
            risk_scoring rs
            LEFT JOIN (
                SELECT
                    mg.risk_id,
                    IF(
                        IFNULL(mg.mitigation_percent, 0) > 0,
                        mg.mitigation_percent,
                        IFNULL(MAX(IF(mtc.validation_mitigation_percent > 0, mtc.validation_mitigation_percent, fc.mitigation_percent)), 0)
                    ) AS current_mitigation_percent,
                    IFNULL(mg.planned_mitigation_percent, 0) AS planned_mitigation_percent
                FROM
                    mitigations mg
                    LEFT JOIN mitigation_to_controls mtc ON mg.id = mtc.mitigation_id
                    LEFT JOIN framework_controls fc ON mtc.control_id = fc.id AND fc.deleted = 0
                GROUP BY
                    mg.risk_id
            ) m ON rs.id = m.risk_id
        SET
            rs.current_risk = ROUND(rs.calculated_risk * (100 - IFNULL(m.current_mitigation_percent, 0)) / 100, 2),
            rs.residual_risk_new = ROUND((rs.calculated_risk * (100 - IFNULL(m.current_mitigation_percent, 0)) / 100) * (100 - IFNULL(m.planned_mitigation_percent, 0)) / 100, 2)
        WHERE
            rs.id BETWEEN :start_id AND :end_id;
    ";

    while ($start_id <= $max_id) {
        $end_id = $start_id + $batch_size - 1;
        if ($end_id > $max_id) {
            $end_id = $max_id;
        }

        $stmt = $db->prepare($update_sql);
        $stmt->bindParam(':start_id', $start_id, PDO::PARAM_INT);
        $stmt->bindParam(':end_id', $end_id, PDO::PARAM_INT);
        $stmt->execute();

        echo "Backfilled risk_scoring ids {$start_id}-{$end_id}<br />\n";
        if (function_exists('ob_flush')) @ob_flush();
        if (function_exists('flush')) @flush();

        $start_id = $end_id + 1;
    }

    $_SESSION['latest_version_app'] = latest_version('app');

    // Update the database version
    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";
}

/***************************************
 * FUNCTION: UPGRADE FROM 20250411-002 *
 ***************************************/
function upgrade_from_20250411002($db) {
    // Database version to upgrade
    $version_to_upgrade = '20250411-002';

    // Database version upgrading to
    $version_upgrading_to = '20250411-003';

    echo "Beginning SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";

    if (!field_exists_in_table('current_impact', 'risk_scoring')) {
        echo "Adding current_impact field to risk_scoring table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `risk_scoring` ADD `current_impact` INT NULL AFTER `CLASSIC_impact`;");
        $stmt->execute();
    }

    if (!field_exists_in_table('current_likelihood', 'risk_scoring')) {
        echo "Adding current_likelihood field to risk_scoring table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `risk_scoring` ADD `current_likelihood` INT NULL AFTER `current_impact`;");
        $stmt->execute();
    }

    if (!field_exists_in_table('target_impact', 'risk_scoring')) {
        echo "Adding target_impact field to risk_scoring table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `risk_scoring` ADD `target_impact` INT NULL AFTER `current_likelihood`;");
        $stmt->execute();
    }

    if (!field_exists_in_table('target_likelihood', 'risk_scoring')) {
        echo "Adding target_likelihood field to risk_scoring table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `risk_scoring` ADD `target_likelihood` INT NULL AFTER `target_impact`;");
        $stmt->execute();
    }

    if (!field_exists_in_table('current_assessed_by', 'risk_scoring')) {
        echo "Adding current_assessed_by field to risk_scoring table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `risk_scoring` ADD `current_assessed_by` INT NULL AFTER `target_likelihood`;");
        $stmt->execute();
    }

    if (!field_exists_in_table('current_assessed_at', 'risk_scoring')) {
        echo "Adding current_assessed_at field to risk_scoring table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `risk_scoring` ADD `current_assessed_at` TIMESTAMP NULL AFTER `current_assessed_by`;");
        $stmt->execute();
    }

    if (!field_exists_in_table('target_assessed_by', 'risk_scoring')) {
        echo "Adding target_assessed_by field to risk_scoring table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `risk_scoring` ADD `target_assessed_by` INT NULL AFTER `current_assessed_at`;");
        $stmt->execute();
    }

    if (!field_exists_in_table('target_assessed_at', 'risk_scoring')) {
        echo "Adding target_assessed_at field to risk_scoring table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `risk_scoring` ADD `target_assessed_at` TIMESTAMP NULL AFTER `target_assessed_by`;");
        $stmt->execute();
    }

    if (!field_exists_in_table('confidentiality_impact', 'risks')) {
        echo "Adding confidentiality_impact field to risks table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `risks` ADD `confidentiality_impact` INT NULL AFTER `notes`;");
        $stmt->execute();
    }

    if (!field_exists_in_table('integrity_impact', 'risks')) {
        echo "Adding integrity_impact field to risks table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `risks` ADD `integrity_impact` INT NULL AFTER `confidentiality_impact`;");
        $stmt->execute();
    }

    if (!field_exists_in_table('availability_impact', 'risks')) {
        echo "Adding availability_impact field to risks table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `risks` ADD `availability_impact` INT NULL AFTER `integrity_impact`;");
        $stmt->execute();
    }

    // To make sure page loads won't fail after the upgrade
    // as this session variable is not set by the previous version of the login logic
    $_SESSION['latest_version_app'] = latest_version('app');

    // Update the database version
    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";
}

/***************************************
 * FUNCTION: UPGRADE FROM 20250411-003 *
 ***************************************/
function upgrade_from_20250411003($db) {
    // Database version to upgrade
    $version_to_upgrade = '20250411-003';

    // Database version upgrading to (must not downgrade — avoids upgrade loop)
    $version_upgrading_to = '20260515-001';

    echo "Beginning SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";

    // Create risk_prefixes table if not exists
    echo "Creating risk_prefixes table if not exists.<br />\n";
    $stmt = $db->prepare("
        CREATE TABLE IF NOT EXISTS `risk_prefixes` (
            `id` INT NOT NULL AUTO_INCREMENT,
            `prefix_code` VARCHAR(20) NOT NULL,
            `prefix_name` VARCHAR(100) NOT NULL,
            `description` TEXT NULL,
            `active` TINYINT(1) NOT NULL DEFAULT 1,
            `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            `created_by` INT NOT NULL DEFAULT 1,
            PRIMARY KEY (`id`),
            UNIQUE KEY `uk_prefix_code` (`prefix_code`),
            KEY `idx_active` (`active`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
    ");
    $stmt->execute();

    // Insert default prefixes if table is empty
    $stmt = $db->prepare("SELECT COUNT(*) FROM risk_prefixes");
    $stmt->execute();
    if ((int)$stmt->fetchColumn() === 0) {
        echo "Inserting default risk prefixes.<br />\n";
        $db->exec("INSERT INTO `risk_prefixes` (`prefix_code`, `prefix_name`, `description`, `active`) VALUES
            ('SEC', 'Security', 'Security related risks', 1),
            ('INF', 'Infrastructure', 'Infrastructure and system risks', 1),
            ('DAT', 'Data', 'Data management and privacy risks', 1),
            ('COM', 'Compliance', 'Regulatory and compliance risks', 1),
            ('OPR', 'Operational', 'Operational process risks', 1),
            ('FIN', 'Financial', 'Financial and business risks', 1),
            ('UN', 'Unclassified', NULL, 1)
        ");
    }

    // Add prefix_id to risks if not exists
    if (!field_exists_in_table('prefix_id', 'risks')) {
        echo "Adding prefix_id field to risks table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `risks` ADD `prefix_id` INT NULL AFTER `reference_id`;");
        $stmt->execute();
    }

    // Add risk_code to risks if not exists
    if (!field_exists_in_table('risk_code', 'risks')) {
        echo "Adding risk_code field to risks table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `risks` ADD `risk_code` VARCHAR(50) NULL AFTER `prefix_id`;");
        $stmt->execute();
    }

    // Add FK index on prefix_id if not exists
    if (!index_exists_on_table('fk_risks_prefix_id', 'risks')) {
        echo "Adding index on prefix_id.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `risks` ADD INDEX `fk_risks_prefix_id` (`prefix_id`);");
        $stmt->execute();
    }

    // Add UNIQUE constraint on risk_code if not exists
    if (!index_exists_on_table('uk_risk_code', 'risks')) {
        echo "Adding UNIQUE constraint on risk_code.<br />\n";
        // First set NULL risk_codes for existing risks so unique constraint can be added
        $stmt = $db->prepare("UPDATE `risks` SET `risk_code` = NULL WHERE `risk_code` = '' OR `risk_code` IS NULL");
        $stmt->execute();
        $stmt = $db->prepare("ALTER TABLE `risks` ADD UNIQUE KEY `uk_risk_code` (`risk_code`);");
        $stmt->execute();
    }

    // Backfill: assign default prefix (UN=Unclassified) to risks without prefix_id
    echo "Backfilling prefix_id for existing risks.<br />\n";
    $stmt = $db->prepare("SELECT id FROM risk_prefixes WHERE prefix_code = 'UN' LIMIT 1");
    $stmt->execute();
    $un_prefix_id = (int)$stmt->fetchColumn();
    if ($un_prefix_id > 0) {
        $stmt = $db->prepare("UPDATE `risks` SET `prefix_id` = :prefix_id WHERE `prefix_id` IS NULL OR `prefix_id` = 0");
        $stmt->bindParam(':prefix_id', $un_prefix_id, PDO::PARAM_INT);
        $stmt->execute();
        echo "Assigned Unclassified prefix to " . $stmt->rowCount() . " risks.<br />\n";
    }

    // Backfill: generate risk_code for existing risks that don't have one
    echo "Backfilling risk_code for existing risks.<br />\n";
    $stmt = $db->prepare("
        UPDATE risks r
        JOIN risk_prefixes rp ON r.prefix_id = rp.id
        SET r.risk_code = CONCAT(rp.prefix_code, '-', r.id)
        WHERE r.risk_code IS NULL
    ");
    $stmt->execute();
    echo "Generated risk_code for " . $stmt->rowCount() . " risks.<br />\n";

    // Add risk_code and prefix_code columns to risk_review_snapshots if not exists
    if (!field_exists_in_table('risk_code', 'risk_review_snapshots')) {
        echo "Adding risk_code field to risk_review_snapshots table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `risk_review_snapshots` ADD `risk_code` VARCHAR(50) NULL AFTER `risk_id`;");
        $stmt->execute();
    }
    if (!field_exists_in_table('prefix_code', 'risk_review_snapshots')) {
        echo "Adding prefix_code field to risk_review_snapshots table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `risk_review_snapshots` ADD `prefix_code` VARCHAR(20) NULL AFTER `risk_code`;");
        $stmt->execute();
    }

    // Backfill risk_code in existing snapshots
    echo "Backfilling risk_code in risk_review_snapshots.<br />\n";
    $stmt = $db->prepare("
        UPDATE risk_review_snapshots s
        JOIN risks r ON s.risk_id = r.id
        LEFT JOIN risk_prefixes rp ON r.prefix_id = rp.id
        SET s.risk_code = r.risk_code, s.prefix_code = rp.prefix_code
        WHERE s.risk_code IS NULL
    ");
    $stmt->execute();
    echo "Backfilled " . $stmt->rowCount() . " snapshot rows.<br />\n";

    // Update the database version
    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";
}

/***************************************
 * FUNCTION: UPGRADE FROM 20250210-001 *
 * Review Cycle Approval Mechanism     *
 ***************************************/
function upgrade_from_20250210001($db) {
    $version_to_upgrade = '20250210-001';
    $version_upgrading_to = '20250212-001';

    echo "Beginning SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";

    // Add cycle_name to risk_review_cycles if not exists
    if (!field_exists_in_table('cycle_name', 'risk_review_cycles')) {
        echo "Adding cycle_name field to risk_review_cycles table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `risk_review_cycles` ADD `cycle_name` VARCHAR(255) NULL AFTER `id`;");
        $stmt->execute();
    }

    // Add submitted_at and submitted_by to risk_review_cycles if not exists
    if (!field_exists_in_table('submitted_at', 'risk_review_cycles')) {
        echo "Adding submitted_at field to risk_review_cycles table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `risk_review_cycles` ADD `submitted_at` DATETIME NULL AFTER `approved_at`;");
        $stmt->execute();
    }
    if (!field_exists_in_table('submitted_by', 'risk_review_cycles')) {
        echo "Adding submitted_by field to risk_review_cycles table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `risk_review_cycles` ADD `submitted_by` INT NULL AFTER `submitted_at`;");
        $stmt->execute();
    }

    // Modify status enum to include Submitted and Rejected
    echo "Updating status enum on risk_review_cycles.<br />\n";
    $stmt = $db->prepare("ALTER TABLE `risk_review_cycles` MODIFY COLUMN `status` ENUM('Draft','Submitted','In Review','Approved','Rejected') NOT NULL DEFAULT 'Draft';");
    $stmt->execute();

    // Create review_cycle_risks mapping table
    if (!table_exists('review_cycle_risks')) {
        echo "Creating review_cycle_risks table.<br />\n";
        $stmt = $db->prepare("
            CREATE TABLE `review_cycle_risks` (
                `id` INT NOT NULL AUTO_INCREMENT,
                `review_cycle_id` INT NOT NULL,
                `risk_id` INT NOT NULL,
                `added_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                `added_by` INT NOT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uk_cycle_risk` (`review_cycle_id`, `risk_id`),
                KEY `idx_review_cycle_id` (`review_cycle_id`),
                KEY `idx_risk_id` (`risk_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
        ");
        $stmt->execute();
    }

    // Add snapshot_timestamp to risk_review_snapshots if not exists
    if (!field_exists_in_table('snapshot_timestamp', 'risk_review_snapshots')) {
        echo "Adding snapshot_timestamp field to risk_review_snapshots table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `risk_review_snapshots` ADD `snapshot_timestamp` DATETIME NULL AFTER `target_controls_summary`;");
        $stmt->execute();
    }

    // Update the database version
    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";
}

/***************************************
 * FUNCTION: UPGRADE FROM 20250212-001 *
 * Center & Framework Lookup Tables    *
 ***************************************/
function upgrade_from_20250212001($db) {
    $version_to_upgrade = '20250212-001';
    $version_upgrading_to = '20250212-002';

    echo "Beginning SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";

    // Create review_cycle_centers lookup table
    if (!table_exists('review_cycle_centers')) {
        echo "Creating review_cycle_centers table.<br />\n";
        $stmt = $db->prepare("
            CREATE TABLE `review_cycle_centers` (
                `value` INT(11) NOT NULL AUTO_INCREMENT,
                `name` VARCHAR(255) NOT NULL,
                PRIMARY KEY (`value`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8;
        ");
        $stmt->execute();

        // Seed with existing center_name values
        echo "Seeding review_cycle_centers from existing data.<br />\n";
        $stmt = $db->prepare("
            INSERT IGNORE INTO `review_cycle_centers` (`name`)
            SELECT DISTINCT `center_name` FROM `risk_review_cycles`
            WHERE `center_name` != '' AND `center_name` IS NOT NULL
        ");
        $stmt->execute();
    }

    // Create review_cycle_frameworks lookup table
    if (!table_exists('review_cycle_frameworks')) {
        echo "Creating review_cycle_frameworks table.<br />\n";
        $stmt = $db->prepare("
            CREATE TABLE `review_cycle_frameworks` (
                `value` INT(11) NOT NULL AUTO_INCREMENT,
                `name` VARCHAR(255) NOT NULL,
                PRIMARY KEY (`value`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8;
        ");
        $stmt->execute();

        // Seed with common frameworks
        echo "Seeding review_cycle_frameworks with defaults.<br />\n";
        $stmt = $db->prepare("INSERT INTO `review_cycle_frameworks` (`name`) VALUES ('ISO/IEC 27001:2022'), ('SWIFT CSP'), ('NIST CSF'), ('PCI DSS')");
        $stmt->execute();
    }

    // Create review_cycle_to_framework junction table
    if (!table_exists('review_cycle_to_framework')) {
        echo "Creating review_cycle_to_framework table.<br />\n";
        $stmt = $db->prepare("
            CREATE TABLE `review_cycle_to_framework` (
                `review_cycle_id` INT(11) NOT NULL,
                `framework_id` INT(11) NOT NULL,
                PRIMARY KEY (`review_cycle_id`, `framework_id`),
                FOREIGN KEY (`review_cycle_id`) REFERENCES `risk_review_cycles`(`id`) ON DELETE CASCADE,
                FOREIGN KEY (`framework_id`) REFERENCES `review_cycle_frameworks`(`value`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8;
        ");
        $stmt->execute();
    }

    // Update the database version
    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";
}

/***************************************
 * FUNCTION: UPGRADE FROM 20250212-002 *
 * Snapshot extra columns              *
 ***************************************/
function upgrade_from_20250212002($db) {
    $version_to_upgrade = '20250212-002';
    $version_upgrading_to = '20250222-001';

    echo "Beginning SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";

    // Add risk_assessment column to risk_review_snapshots
    if (!field_exists_in_table('risk_assessment', 'risk_review_snapshots')) {
        echo "Adding risk_assessment field to risk_review_snapshots table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `risk_review_snapshots` ADD `risk_assessment` TEXT DEFAULT NULL AFTER `risk_category`;");
        $stmt->execute();
    }

    // Add current_solution column to risk_review_snapshots
    if (!field_exists_in_table('current_solution', 'risk_review_snapshots')) {
        echo "Adding current_solution field to risk_review_snapshots table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `risk_review_snapshots` ADD `current_solution` TEXT DEFAULT NULL AFTER `current_risk_score`;");
        $stmt->execute();
    }

    // Add security_requirements column to risk_review_snapshots
    if (!field_exists_in_table('security_requirements', 'risk_review_snapshots')) {
        echo "Adding security_requirements field to risk_review_snapshots table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `risk_review_snapshots` ADD `security_requirements` TEXT DEFAULT NULL AFTER `target_risk_score`;");
        $stmt->execute();
    }

    // Update the database version
    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";
}

/***************************************
 * FUNCTION: UPGRADE FROM 20250222-001 *
 * Review Cycle Approve Permission     *
 ***************************************/
function upgrade_from_20250222001($db) {
    $version_to_upgrade = '20250222-001';
    $version_upgrading_to = '20250223-001';

    echo "Beginning SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";

    // Add review_cycle_approve permission if not exists
    $stmt = $db->prepare("SELECT id FROM permissions WHERE `key` = 'review_cycle_approve'");
    $stmt->execute();
    if (!$stmt->fetch()) {
        echo "Adding review_cycle_approve permission.<br />\n";
        $stmt = $db->prepare("INSERT INTO permissions (`key`, `name`, `description`, `order`) VALUES ('review_cycle_approve', 'Able to Approve Review Cycles', 'Allow user to approve or reject review cycles', 16)");
        $stmt->execute();
        $perm_id = $db->lastInsertId();

        // Link to Governance group (id=1)
        $stmt = $db->prepare("INSERT INTO permission_to_permission_group (permission_id, permission_group_id) VALUES (:pid, 1)");
        $stmt->bindParam(':pid', $perm_id, PDO::PARAM_INT);
        $stmt->execute();
        echo "Linked review_cycle_approve to Governance permission group.<br />\n";
    }

    // Add review_cycle_create permission if not exists
    $stmt = $db->prepare("SELECT id FROM permissions WHERE `key` = 'review_cycle_create'");
    $stmt->execute();
    if (!$stmt->fetch()) {
        echo "Adding review_cycle_create permission.<br />\n";
        $stmt = $db->prepare("INSERT INTO permissions (`key`, `name`, `description`, `order`) VALUES ('review_cycle_create', 'Able to Create Review Cycles', 'Allow user to create new review cycles', 17)");
        $stmt->execute();
        $perm_id = $db->lastInsertId();

        // Link to Governance group (id=1)
        $stmt = $db->prepare("INSERT INTO permission_to_permission_group (permission_id, permission_group_id) VALUES (:pid, 1)");
        $stmt->bindParam(':pid', $perm_id, PDO::PARAM_INT);
        $stmt->execute();
        echo "Linked review_cycle_create to Governance permission group.<br />\n";
    }

    // Update the database version
    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";
}

/***************************************
 * FUNCTION: UPGRADE FROM 20250223-001 *
 * 2-Level Approval Workflow           *
 ***************************************/
function upgrade_from_20250223001($db) {
    $version_to_upgrade = '20250223-001';
    $version_upgrading_to = '20250224-001';

    echo "Beginning SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";

    // Create review_cycle_risk_approvals table
    echo "Creating review_cycle_risk_approvals table...<br />\n";
    $stmt = $db->prepare("
        CREATE TABLE IF NOT EXISTS `review_cycle_risk_approvals` (
            `id` INT(11) NOT NULL AUTO_INCREMENT,
            `review_cycle_id` INT(11) NOT NULL,
            `risk_id` INT(11) NOT NULL,
            `approval_level` INT(11) NOT NULL COMMENT '1=Department, 2=Director',
            `reviewer_id` INT(11) NOT NULL,
            `status` ENUM('Pending', 'Approved', 'Rejected') NOT NULL DEFAULT 'Pending',
            `comment` TEXT NULL,
            `reviewed_at` DATETIME NULL,
            `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            `created_by` INT(11) NOT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `unique_approval` (`review_cycle_id`, `risk_id`, `approval_level`, `reviewer_id`),
            KEY `idx_cycle` (`review_cycle_id`),
            KEY `idx_risk` (`risk_id`),
            KEY `idx_reviewer` (`reviewer_id`),
            KEY `idx_status` (`status`),
            KEY `idx_level` (`approval_level`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
    ");
    $stmt->execute();

    // Add current_approval_level to risk_review_cycles
    if (!field_exists_in_table('current_approval_level', 'risk_review_cycles')) {
        echo "Adding current_approval_level to risk_review_cycles...<br />\n";
        $stmt = $db->prepare("
            ALTER TABLE `risk_review_cycles`
            ADD COLUMN `current_approval_level` INT(11) NULL COMMENT '1=Level1, 2=Level2' AFTER `status`;
        ");
        $stmt->execute();
    }

    // Add approved_by_role to risk_review_cycles
    if (!field_exists_in_table('approved_by_role', 'risk_review_cycles')) {
        echo "Adding approved_by_role to risk_review_cycles...<br />\n";
        $stmt = $db->prepare("
            ALTER TABLE `risk_review_cycles`
            ADD COLUMN `approved_by_role` VARCHAR(100) NULL AFTER `approved_by`;
        ");
        $stmt->execute();
    }

    // Update status enum to include new statuses
    echo "Updating risk_review_cycles status enum...<br />\n";
    $stmt = $db->prepare("
        ALTER TABLE `risk_review_cycles`
        MODIFY COLUMN `status` ENUM('Draft', 'Submitted', 'Level1 Reviewing', 'Waiting Level2', 'Approved', 'Rejected') NOT NULL DEFAULT 'Draft';
    ");
    $stmt->execute();

    // Update the database version
    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";
}

/***************************************
 * FUNCTION: UPGRADE FROM 20250224-001 *
 * Team Leader & Center Director       *
 ***************************************/
function upgrade_from_20250224001($db) {
    $version_to_upgrade = '20250224-001';
    $version_upgrading_to = '20250224-002';

    echo "Beginning SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";

    // Add team_leader_user_id to team table
    if (!field_exists_in_table('team_leader_user_id', 'team')) {
        echo "Adding team_leader_user_id to team table...<br />\n";
        $stmt = $db->prepare("
            ALTER TABLE `team`
            ADD COLUMN `team_leader_user_id` INT(11) NULL DEFAULT NULL
                COMMENT 'User ID of the Team Leader responsible for Level 1 approval';
        ");
        $stmt->execute();
    }

    // Add center_director_user_id to review_cycle_centers table
    if (!field_exists_in_table('center_director_user_id', 'review_cycle_centers')) {
        echo "Adding center_director_user_id to review_cycle_centers table...<br />\n";
        $stmt = $db->prepare("
            ALTER TABLE `review_cycle_centers`
            ADD COLUMN `center_director_user_id` INT(11) NULL DEFAULT NULL
                COMMENT 'User ID of the Center Director responsible for Level 2 approval';
        ");
        $stmt->execute();
    }

    // Update the database version
    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";
}

/***************************************
 * FUNCTION: UPGRADE FROM 20250224-002 *
 * Bridge to 20250326-001 (releases chain) *
 ***************************************/
function upgrade_from_20250224002($db) {
    $version_to_upgrade = '20250224-002';
    $version_upgrading_to = '20250326-001';

    echo "Bridging database version " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";
    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished bridge upgrade.<br />\n";
}

/***************************************
 * FUNCTION: UPGRADE FROM 20260515-001  *
 * VRM RBAC permissions + audit tables *
 ***************************************/
function upgrade_from_20260515001($db) {
    $version_to_upgrade = '20260515-001';
    $version_upgrading_to = '20260515-002';

    echo "Beginning SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";

    $vrm_permissions = [
        ['vrm_assessment_create', 'Create VRM Assessments', 'Create vendor risk assessments', 80],
        ['vrm_assessment_view', 'View VRM Assessments', 'View vendor risk assessments', 81],
        ['vrm_assessment_edit', 'Edit VRM Assessments', 'Edit draft vendor risk assessments', 82],
        ['vrm_assessment_submit', 'Submit VRM Assessments', 'Submit assessments for approval', 83],
        ['vrm_assessment_approve_level1', 'VRM Approve Level 1', 'First-level VRM approval', 84],
        ['vrm_assessment_approve_level2', 'VRM Approve Level 2', 'Second-level VRM approval', 85],
        ['vrm_assessment_reject', 'VRM Reject Assessments', 'Reject VRM assessments at any level', 86],
    ];

    foreach ($vrm_permissions as $perm) {
        $stmt = $db->prepare("SELECT id FROM permissions WHERE `key` = ?");
        $stmt->execute([$perm[0]]);
        if (!$stmt->fetch()) {
            echo "Adding permission {$perm[0]}.<br />\n";
            $stmt = $db->prepare("INSERT INTO permissions (`key`, `name`, `description`, `order`) VALUES (?, ?, ?, ?)");
            $stmt->execute([$perm[0], $perm[1], $perm[2], $perm[3]]);
            $perm_id = $db->lastInsertId();
            $stmt = $db->prepare("INSERT INTO permission_to_permission_group (permission_id, permission_group_id) VALUES (?, 1)");
            $stmt->execute([$perm_id, 1]);
        }
    }

    $sql_file = realpath(__DIR__ . '/../../docs/vrm/migrations/001_vrm_rbac_audit_approval_matrix.sql');
    if ($sql_file && is_readable($sql_file)) {
        echo "Applying VRM migration SQL from docs/vrm/migrations/001_vrm_rbac_audit_approval_matrix.sql<br />\n";
        $sql = file_get_contents($sql_file);
        foreach (array_filter(array_map('trim', preg_split('/;\s*\n/', $sql))) as $statement) {
            if ($statement === '' || stripos($statement, 'INSERT INTO') === 0) {
                try {
                    $db->exec($statement);
                } catch (Exception $e) {
                    echo "Note: " . htmlspecialchars($e->getMessage()) . "<br />\n";
                }
            } else {
                try {
                    $db->exec($statement);
                } catch (Exception $e) {
                    echo "Note: " . htmlspecialchars($e->getMessage()) . "<br />\n";
                }
            }
        }
    }

    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";
}

/**
 * FUNCTION: UPGRADE FROM 20260515-002  *
 **************************************/
function upgrade_from_20260515002($db) {
    $version_to_upgrade = '20260515-002';
    $version_upgrading_to = '20260515-003';

    echo "Beginning SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";

    $sql_file = realpath(__DIR__ . '/../../docs/vrm/migrations/002_audit_log_indexes.sql');
    if ($sql_file && is_readable($sql_file)) {
        echo "Applying audit log indexes from docs/vrm/migrations/002_audit_log_indexes.sql<br />\n";
        $sql = file_get_contents($sql_file);
        foreach (array_filter(array_map('trim', preg_split('/;\s*\n/', $sql))) as $statement) {
            if ($statement === '') {
                continue;
            }
            try {
                $db->exec($statement);
            } catch (Exception $e) {
                echo "Note: " . htmlspecialchars($e->getMessage()) . "<br />\n";
            }
        }
    }

    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";
}

/**
 * CE risk scoring: risk_control_effectiveness table, target_risk rename, drop mitigation %.
 */
function upgrade_from_20260529001($db) {
    $version_to_upgrade = '20260529-001';
    $version_upgrading_to = '20260529-002';

    echo "Beginning CE risk scoring upgrade from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";

    if (!table_exists('risk_control_effectiveness')) {
        echo "Creating risk_control_effectiveness table.<br />\n";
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
        echo "Renaming risk_scoring.residual_risk_new to target_risk.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `risk_scoring` CHANGE `residual_risk_new` `target_risk` DOUBLE NOT NULL DEFAULT 0;");
        $stmt->execute();
    }

    if (!field_exists_in_table('manual_override_current', 'risk_scoring')) {
        echo "Adding manual_override_current to risk_scoring.<br />\n";
        $db->exec("ALTER TABLE `risk_scoring` ADD `manual_override_current` TINYINT(1) NOT NULL DEFAULT 0 AFTER `target_likelihood`;");
    }
    if (!field_exists_in_table('manual_override_target', 'risk_scoring')) {
        echo "Adding manual_override_target to risk_scoring.<br />\n";
        $db->exec("ALTER TABLE `risk_scoring` ADD `manual_override_target` TINYINT(1) NOT NULL DEFAULT 0 AFTER `manual_override_current`;");
    }

    if (field_exists_in_table('mitigation_percent', 'mitigations')) {
        echo "Dropping mitigations.mitigation_percent (legacy % scoring).<br />\n";
        $db->exec("ALTER TABLE `mitigations` DROP COLUMN `mitigation_percent`;");
    }
    if (field_exists_in_table('planned_mitigation_percent', 'mitigations')) {
        echo "Dropping mitigations.planned_mitigation_percent.<br />\n";
        $db->exec("ALTER TABLE `mitigations` DROP COLUMN `planned_mitigation_percent`;");
    }

    $stmt = $db->prepare("INSERT IGNORE INTO `settings` (`name`, `value`) VALUES ('risk_scoring_engine', 'control_effectiveness');");
    $stmt->execute();

    require_once(realpath(__DIR__ . '/ce_risk_scoring.php'));

    echo "Recalculating risk scores via CE engine (batched).<br />\n";
    $stmt = $db->prepare("SELECT id FROM risk_scoring ORDER BY id ASC");
    $stmt->execute();
    $ids = $stmt->fetchAll(PDO::FETCH_COLUMN);
    foreach ($ids as $internal_id) {
        if (function_exists('persist_risk_scores_from_ce')) {
            persist_risk_scores_from_ce(risk_get_display_id((int) $internal_id));
        }
    }

    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished CE risk scoring upgrade.<br />\n";
}

/**
 * CE maturity autofill: ce_source + inferred_from_maturity on risk_control_effectiveness.
 */
function upgrade_from_20260529002($db) {
    $version_to_upgrade = '20260529-002';
    $version_upgrading_to = '20260529-003';

    echo "Beginning CE maturity autofill upgrade from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";

    if (table_exists('risk_control_effectiveness')) {
        if (!field_exists_in_table('ce_source', 'risk_control_effectiveness')) {
            echo "Adding ce_source to risk_control_effectiveness.<br />\n";
            $db->exec("
                ALTER TABLE `risk_control_effectiveness`
                ADD COLUMN `ce_source` ENUM('manual','maturity','inferred') NOT NULL DEFAULT 'manual' AFTER `status`
            ");
        }
        if (!field_exists_in_table('inferred_from_maturity', 'risk_control_effectiveness')) {
            echo "Adding inferred_from_maturity to risk_control_effectiveness.<br />\n";
            $db->exec("
                ALTER TABLE `risk_control_effectiveness`
                ADD COLUMN `inferred_from_maturity` TINYINT(1) NOT NULL DEFAULT 0 AFTER `ce_source`
            ");
        }
    }

    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished CE maturity autofill upgrade.<br />\n";
}

/**
 * P2: ce_confidence on risk_control_effectiveness.
 */
function upgrade_from_20260529003($db) {
    $version_to_upgrade = '20260529-003';
    $version_upgrading_to = '20260529-004';

    echo "Beginning CE P2 confidence upgrade from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";

    if (table_exists('risk_control_effectiveness') && !field_exists_in_table('ce_confidence', 'risk_control_effectiveness')) {
        echo "Adding ce_confidence to risk_control_effectiveness.<br />\n";
        $db->exec("
            ALTER TABLE `risk_control_effectiveness`
            ADD COLUMN `ce_confidence` DECIMAL(3,2) NOT NULL DEFAULT 1.00 AFTER `inferred_from_maturity`
        ");
    }

    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished CE P2 confidence upgrade.<br />\n";
}

/**
 * Control implementation workflow: control_actions table.
 */
function upgrade_from_20260529004($db) {
    $version_to_upgrade = '20260529-004';
    $version_upgrading_to = '20260529-005';

    echo "Beginning control_actions upgrade from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";

    if (!table_exists('control_actions')) {
        $sql_file = realpath(__DIR__ . '/../docs/migrations/007_control_actions.sql');
        if ($sql_file && is_readable($sql_file)) {
            echo "Creating control_actions table from migration file.<br />\n";
            $db->exec(file_get_contents($sql_file));
        } else {
            echo "Creating control_actions table inline.<br />\n";
            $db->exec("
                CREATE TABLE IF NOT EXISTS `control_actions` (
                  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                  `control_id` INT UNSIGNED NULL DEFAULT NULL,
                  `risk_id` INT UNSIGNED NOT NULL,
                  `action_type` ENUM('upgrade','new_control') NOT NULL DEFAULT 'upgrade',
                  `current_maturity` TINYINT UNSIGNED NOT NULL DEFAULT 0,
                  `target_maturity` TINYINT UNSIGNED NOT NULL DEFAULT 0,
                  `status` ENUM('planned','in_progress','implemented','verified') NOT NULL DEFAULT 'planned',
                  `owner_user_id` INT UNSIGNED NULL DEFAULT NULL,
                  `due_date` DATE NULL DEFAULT NULL,
                  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                  PRIMARY KEY (`id`),
                  KEY `idx_control_actions_risk` (`risk_id`),
                  KEY `idx_control_actions_control` (`control_id`),
                  KEY `idx_control_actions_status` (`status`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
            ");
        }
    }

    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished control_actions upgrade.<br />\n";
}

/**
 * control_actions: apply_planned_ce action type for planned CE workflow.
 */
function upgrade_from_20260529005($db) {
    $version_to_upgrade = '20260529-005';
    $version_upgrading_to = '20260529-006';

    echo "Beginning control_actions planned_ce upgrade from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";

    if (table_exists('control_actions')) {
        $sql_file = realpath(__DIR__ . '/../docs/migrations/008_control_actions_planned_ce.sql');
        if ($sql_file && is_readable($sql_file)) {
            echo "Extending control_actions.action_type enum.<br />\n";
            $db->exec(file_get_contents($sql_file));
        } else {
            $db->exec("
                ALTER TABLE `control_actions`
                MODIFY COLUMN `action_type` ENUM('upgrade','new_control','apply_planned_ce') NOT NULL DEFAULT 'upgrade'
            ");
        }
    }

    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished control_actions planned_ce upgrade.<br />\n";
}

/**
 * Risk level determination method setting (score vs likelihood).
 */
function upgrade_from_20260529006($db) {
    $version_to_upgrade = '20260529-006';
    $version_upgrading_to = '20260601-001';

    echo "Beginning risk level method setting upgrade from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";

    $stmt = $db->prepare("INSERT IGNORE INTO `settings` (`name`, `value`) VALUES ('risk_level_method', 'score');");
    $stmt->execute();

    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished risk level method setting upgrade.<br />\n";
}

/**
 * Create risk_matrix table and seed default likelihood × score rules.
 */
function upgrade_from_20260601001($db) {
    $version_to_upgrade = '20260601-001';
    $version_upgrading_to = '20260602-001';

    echo "Beginning risk matrix table upgrade from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";

    if (!table_exists('risk_matrix')) {
        $db->exec("
            CREATE TABLE IF NOT EXISTS `risk_matrix` (
                `id` INT NOT NULL AUTO_INCREMENT,
                `likelihood` INT NOT NULL,
                `min_score` FLOAT NOT NULL,
                `risk_level` VARCHAR(50) NOT NULL,
                `sort_order` INT NOT NULL DEFAULT 0,
                `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uk_risk_matrix_likelihood_min_score` (`likelihood`, `min_score`),
                KEY `idx_risk_matrix_likelihood_sort` (`likelihood`, `sort_order`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8;
        ");
        echo "Created risk_matrix table.<br />\n";
    }

    require_once realpath(__DIR__ . '/risk_matrix.php');
    risk_matrix_seed_defaults($db);

    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished risk matrix table upgrade.<br />\n";
}

/**
 * Add dimension column; rename likelihood → value; seed impact rules.
 */
function upgrade_from_20260602001($db) {
    $version_to_upgrade = '20260602-001';
    $version_upgrading_to = '20260603-001';

    echo "Beginning risk matrix dimension upgrade from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";

    if (table_exists('risk_matrix') && !field_exists_in_table('dimension', 'risk_matrix')) {
        $db->exec("
            ALTER TABLE `risk_matrix`
            ADD COLUMN `dimension` ENUM('likelihood', 'impact') NOT NULL DEFAULT 'likelihood' AFTER `id`
        ");
        $db->exec("UPDATE `risk_matrix` SET `dimension` = 'likelihood' WHERE `dimension` IS NULL OR `dimension` = ''");
        echo "Added dimension column.<br />\n";
    }

    if (table_exists('risk_matrix') && field_exists_in_table('likelihood', 'risk_matrix') && !field_exists_in_table('value', 'risk_matrix')) {
        $db->exec("ALTER TABLE `risk_matrix` CHANGE COLUMN `likelihood` `value` INT NOT NULL");
        echo "Renamed likelihood column to value.<br />\n";
    }

    if (table_exists('risk_matrix')) {
        try {
            $db->exec("ALTER TABLE `risk_matrix` DROP INDEX `uk_risk_matrix_likelihood_min_score`");
        } catch (Exception $e) {
            // Index may already be replaced.
        }
        try {
            $db->exec("
                ALTER TABLE `risk_matrix`
                ADD UNIQUE KEY `uk_risk_matrix_dim_value_score` (`dimension`, `value`, `min_score`)
            ");
        } catch (Exception $e) {
            // Unique key may already exist.
        }
        try {
            $db->exec("
                ALTER TABLE `risk_matrix`
                ADD KEY `idx_risk_matrix_dimension_sort` (`dimension`, `value`, `sort_order`)
            ");
        } catch (Exception $e) {
            // Index may already exist.
        }
    }

    $stmt = $db->prepare("SELECT COUNT(*) FROM `risk_matrix` WHERE `dimension` = 'impact'");
    $stmt->execute();
    if ((int) $stmt->fetchColumn() === 0) {
        $db->exec("
            INSERT INTO `risk_matrix` (`dimension`, `value`, `min_score`, `risk_level`, `sort_order`)
            SELECT 'impact', `value`, `min_score`, `risk_level`, `sort_order`
            FROM `risk_matrix`
            WHERE `dimension` = 'likelihood'
        ");
        echo "Seeded impact dimension rules from likelihood.<br />\n";
    }

    $db->exec("
        UPDATE `settings`
        SET `value` = 'matrix_likelihood'
        WHERE `name` = 'risk_level_method' AND `value` = 'matrix'
    ");

    require_once realpath(__DIR__ . '/risk_matrix.php');
    risk_matrix_invalidate_cache();

    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished risk matrix dimension upgrade.<br />\n";
}

/**
 * CE qualitative levels: ce_level_l / ce_level_i + scale settings.
 */
function upgrade_from_20260603001($db) {
    $version_to_upgrade = '20260603-001';
    $version_upgrading_to = '20260603-002';

    echo "Beginning CE qualitative level upgrade from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";

    if (table_exists('risk_control_effectiveness')) {
        if (!field_exists_in_table('ce_level_l', 'risk_control_effectiveness')) {
            echo "Adding ce_level_l to risk_control_effectiveness.<br />\n";
            $db->exec("
                ALTER TABLE `risk_control_effectiveness`
                ADD COLUMN `ce_level_l` TINYINT UNSIGNED NULL DEFAULT NULL
                    COMMENT 'Qualitative CE level 1-5 (likelihood)' AFTER `effectiveness_impact`
            ");
        }
        if (!field_exists_in_table('ce_level_i', 'risk_control_effectiveness')) {
            echo "Adding ce_level_i to risk_control_effectiveness.<br />\n";
            $db->exec("
                ALTER TABLE `risk_control_effectiveness`
                ADD COLUMN `ce_level_i` TINYINT UNSIGNED NULL DEFAULT NULL
                    COMMENT 'Qualitative CE level 1-5 (impact)' AFTER `ce_level_l`
            ");
        }
    }

    $default_scale = json_encode([
        '5' => ['label' => 'Tốt', 'percent' => 0.9],
        '4' => ['label' => 'Khá', 'percent' => 0.7],
        '3' => ['label' => 'Trung bình', 'percent' => 0.5],
        '2' => ['label' => 'Yếu', 'percent' => 0.3],
        '1' => ['label' => 'Kém', 'percent' => 0.1],
    ], JSON_UNESCAPED_UNICODE);

    $stmt = $db->prepare("INSERT IGNORE INTO `settings` (`name`, `value`) VALUES ('ce_scale_json', :val)");
    $stmt->bindValue(':val', $default_scale, PDO::PARAM_STR);
    $stmt->execute();

    $stmt = $db->prepare("INSERT IGNORE INTO `settings` (`name`, `value`) VALUES ('ce_export_format', 'percent')");
    $stmt->execute();

    if (table_exists('risk_control_effectiveness')
        && field_exists_in_table('ce_level_l', 'risk_control_effectiveness')
        && field_exists_in_table('ce_level_i', 'risk_control_effectiveness')
    ) {
        require_once realpath(__DIR__ . '/ce_scale.php');
        $rows = $db->query('SELECT id, effectiveness_likelihood, effectiveness_impact, ce_level_l, ce_level_i FROM risk_control_effectiveness')->fetchAll(PDO::FETCH_ASSOC);
        $upd = $db->prepare('UPDATE risk_control_effectiveness SET ce_level_l = :ll, ce_level_i = :li WHERE id = :id');
        foreach ($rows as $row) {
            $ll = $row['ce_level_l'];
            $li = $row['ce_level_i'];
            if ($ll === null || $ll === '') {
                $ll = ce_scale_level_from_percent((float) ($row['effectiveness_likelihood'] ?? 0));
            }
            if ($li === null || $li === '') {
                $li = ce_scale_level_from_percent((float) ($row['effectiveness_impact'] ?? 0));
            }
            $upd->bindValue(':ll', (int) $ll, PDO::PARAM_INT);
            $upd->bindValue(':li', (int) $li, PDO::PARAM_INT);
            $upd->bindValue(':id', (int) $row['id'], PDO::PARAM_INT);
            $upd->execute();
        }
        echo "Backfilled ce_level_l / ce_level_i from existing fractions.<br />\n";
    }

    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished CE qualitative level upgrade.<br />\n";
}

/**
 * CE dual-input stabilization: extended ce_source, justification, input mode settings.
 */
function upgrade_from_20260603002($db) {
    $version_to_upgrade = '20260603-002';
    $version_upgrading_to = '20260603-003';

    echo "Beginning CE dual-input stabilization upgrade from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";

    if (table_exists('risk_control_effectiveness') && field_exists_in_table('ce_source', 'risk_control_effectiveness')) {
        echo "Extending ce_source ENUM.<br />\n";
        $db->exec("
            ALTER TABLE `risk_control_effectiveness`
            MODIFY COLUMN `ce_source` ENUM(
                'manual','maturity','inferred',
                'manual_percent','mapped_from_level','calculated'
            ) NOT NULL DEFAULT 'manual'
        ");
        $db->exec("
            UPDATE `risk_control_effectiveness`
            SET ce_source = 'manual_percent'
            WHERE ce_source = 'manual'
        ");
    }

    if (table_exists('risk_control_effectiveness')) {
        if (!field_exists_in_table('ce_source_l', 'risk_control_effectiveness')) {
            echo "Adding ce_source_l / ce_source_i.<br />\n";
            $db->exec("
                ALTER TABLE `risk_control_effectiveness`
                ADD COLUMN `ce_source_l` VARCHAR(32) NULL DEFAULT NULL AFTER `ce_level_i`,
                ADD COLUMN `ce_source_i` VARCHAR(32) NULL DEFAULT NULL AFTER `ce_source_l`
            ");
        }
        if (!field_exists_in_table('ce_justification_l', 'risk_control_effectiveness')) {
            echo "Adding ce_justification_l / ce_justification_i.<br />\n";
            $db->exec("
                ALTER TABLE `risk_control_effectiveness`
                ADD COLUMN `ce_justification_l` TEXT NULL DEFAULT NULL AFTER `ce_source_i`,
                ADD COLUMN `ce_justification_i` TEXT NULL DEFAULT NULL AFTER `ce_justification_l`
            ");
        }
    }

    $stmt = $db->prepare("INSERT IGNORE INTO `settings` (`name`, `value`) VALUES ('ce_input_mode', 'flexible')");
    $stmt->execute();
    $stmt = $db->prepare("INSERT IGNORE INTO `settings` (`name`, `value`) VALUES ('ce_justification_low', '0.1')");
    $stmt->execute();
    $stmt = $db->prepare("INSERT IGNORE INTO `settings` (`name`, `value`) VALUES ('ce_justification_high', '0.9')");
    $stmt->execute();

    if (table_exists('risk_control_effectiveness')
        && field_exists_in_table('ce_source_l', 'risk_control_effectiveness')
    ) {
        require_once realpath(__DIR__ . '/ce_scale.php');
        $rows = $db->query(
            'SELECT id, effectiveness_likelihood, effectiveness_impact, ce_level_l, ce_level_i, ce_source
             FROM risk_control_effectiveness'
        )->fetchAll(PDO::FETCH_ASSOC);
        $upd = $db->prepare(
            'UPDATE risk_control_effectiveness
             SET ce_source_l = :sl, ce_source_i = :si, ce_source = :s
             WHERE id = :id'
        );
        foreach ($rows as $row) {
            $el = (float) ($row['effectiveness_likelihood'] ?? 0);
            $ei = (float) ($row['effectiveness_impact'] ?? 0);
            $ll = (int) ($row['ce_level_l'] ?? ce_scale_level_from_percent($el));
            $li = (int) ($row['ce_level_i'] ?? ce_scale_level_from_percent($ei));
            $legacy = (string) ($row['ce_source'] ?? '');
            if ($legacy === 'maturity' || $legacy === 'inferred') {
                $sl = $legacy;
                $si = $legacy;
                $summary = $legacy;
            } else {
                $sl = ce_scale_is_deviant($el, $ll) ? CE_SOURCE_MANUAL_PERCENT : CE_SOURCE_MAPPED_FROM_LEVEL;
                $si = ce_scale_is_deviant($ei, $li) ? CE_SOURCE_MANUAL_PERCENT : CE_SOURCE_MAPPED_FROM_LEVEL;
                $summary = ce_scale_summarize_row_source($sl, $si);
            }
            $upd->bindValue(':sl', $sl);
            $upd->bindValue(':si', $si);
            $upd->bindValue(':s', $summary);
            $upd->bindValue(':id', (int) $row['id'], PDO::PARAM_INT);
            $upd->execute();
        }
        echo "Backfilled ce_source_l / ce_source_i.<br />\n";
    }

    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished CE dual-input stabilization upgrade.<br />\n";
}

/**
 * CE governance: level bands, deviation audit log, stored deviation columns.
 */
function upgrade_from_20260603003($db) {
    $version_to_upgrade = '20260603-003';
    $version_upgrading_to = '20260603-004';

    echo "Beginning CE governance upgrade from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";

    require_once realpath(__DIR__ . '/ce_governance.php');
    $ranges_json = json_encode(ce_governance_default_level_ranges(), JSON_UNESCAPED_UNICODE);
    $role_json = json_encode(ce_governance_role_deviation_limits(), JSON_UNESCAPED_UNICODE);

    $settings = [
        ['ce_governance_enabled', '1'],
        ['ce_deviation_ok', '0.05'],
        ['ce_deviation_warning', '0.15'],
        ['ce_governance_ranges_json', $ranges_json],
        ['ce_role_deviation_limits_json', $role_json],
    ];
    foreach ($settings as $pair) {
        $stmt = $db->prepare("INSERT IGNORE INTO `settings` (`name`, `value`) VALUES (?, ?)");
        $stmt->execute($pair);
    }

    if (!table_exists('ce_effectiveness_audit_log')) {
        echo "Creating ce_effectiveness_audit_log table.<br />\n";
        $db->exec("
            CREATE TABLE IF NOT EXISTS `ce_effectiveness_audit_log` (
                `id` INT(11) NOT NULL AUTO_INCREMENT,
                `risk_id` INT(11) NOT NULL,
                `control_id` INT(11) NOT NULL,
                `status` ENUM('current','planned') NOT NULL DEFAULT 'current',
                `dimension` ENUM('likelihood','impact') NOT NULL,
                `old_percent` DECIMAL(8,4) NULL DEFAULT NULL,
                `new_percent` DECIMAL(8,4) NOT NULL,
                `old_level` TINYINT NULL DEFAULT NULL,
                `new_level` TINYINT NULL DEFAULT NULL,
                `deviation` DECIMAL(8,4) NOT NULL DEFAULT 0,
                `severity` VARCHAR(32) NOT NULL DEFAULT 'ok',
                `user_id` INT(11) NOT NULL DEFAULT 0,
                `justification` TEXT NULL,
                `created_at` DATETIME NOT NULL,
                PRIMARY KEY (`id`),
                KEY `idx_ce_audit_risk` (`risk_id`, `control_id`, `created_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8
        ");
    }

    if (table_exists('risk_control_effectiveness')) {
        if (!field_exists_in_table('ce_deviation_l', 'risk_control_effectiveness')) {
            echo "Adding ce_deviation_l / ce_deviation_i.<br />\n";
            $db->exec("
                ALTER TABLE `risk_control_effectiveness`
                ADD COLUMN `ce_deviation_l` DECIMAL(8,4) NULL DEFAULT NULL AFTER `ce_justification_i`,
                ADD COLUMN `ce_deviation_i` DECIMAL(8,4) NULL DEFAULT NULL AFTER `ce_deviation_l`,
                ADD COLUMN `ce_governance_l` VARCHAR(32) NULL DEFAULT NULL AFTER `ce_deviation_i`,
                ADD COLUMN `ce_governance_i` VARCHAR(32) NULL DEFAULT NULL AFTER `ce_governance_l`
            ");
        }
    }

    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished CE governance upgrade.<br />\n";
}

/**
 * CE design (catalog) vs operating/target (per risk) model.
 */
function upgrade_from_20260603004($db) {
    $version_to_upgrade = '20260603-004';
    $version_upgrading_to = '20260603-005';

    echo "Beginning CE design/operating upgrade from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";

    if (table_exists('framework_controls') && !field_exists_in_table('ce_design_percent', 'framework_controls')) {
        echo "Adding framework_controls.ce_design_percent.<br />\n";
        $db->exec("
            ALTER TABLE `framework_controls`
            ADD COLUMN `ce_design_percent` DECIMAL(5,4) NULL DEFAULT NULL
            COMMENT 'Default design CE (0-1), reusable across risks'
            AFTER `control_maturity`
        ");
    }

    if (table_exists('risk_control_effectiveness')) {
        if (!field_exists_in_table('ce_operating_percent', 'risk_control_effectiveness')) {
            echo "Adding ce_operating_percent / ce_target_percent.<br />\n";
            $db->exec("
                ALTER TABLE `risk_control_effectiveness`
                ADD COLUMN `ce_operating_percent` DECIMAL(5,4) NULL DEFAULT NULL
                    COMMENT 'Current operating CE — used for risk scoring'
                    AFTER `effectiveness_impact`,
                ADD COLUMN `ce_target_percent` DECIMAL(5,4) NULL DEFAULT NULL
                    COMMENT 'Target CE (planned status rows)'
                    AFTER `ce_operating_percent`
            ");
        }
        if (field_exists_in_table('ce_source', 'risk_control_effectiveness')) {
            echo "Extending ce_source ENUM with inherited/manual.<br />\n";
            $db->exec("
                ALTER TABLE `risk_control_effectiveness`
                MODIFY COLUMN `ce_source` ENUM(
                    'manual','maturity','inferred',
                    'manual_percent','mapped_from_level','calculated',
                    'inherited'
                ) NOT NULL DEFAULT 'manual'
            ");
        }
    }

    $stmt = $db->prepare("INSERT IGNORE INTO `settings` (`name`, `value`) VALUES ('ce_design_operating_model', '1')");
    $stmt->execute();

    require_once realpath(__DIR__ . '/ce_design_operating.php');
    $n = ce_design_backfill_catalog();
    echo "Backfilled ce_design_percent on {$n} controls.<br />\n";

    if (table_exists('risk_control_effectiveness') && field_exists_in_table('ce_operating_percent', 'risk_control_effectiveness')) {
        echo "Syncing operating/target percent from stored EL/EI.<br />\n";
        $db->exec("
            UPDATE risk_control_effectiveness
            SET ce_operating_percent = GREATEST(effectiveness_likelihood, effectiveness_impact)
            WHERE status = 'current' AND (ce_operating_percent IS NULL OR ce_operating_percent = 0)
        ");
        $db->exec("
            UPDATE risk_control_effectiveness
            SET ce_target_percent = GREATEST(effectiveness_likelihood, effectiveness_impact)
            WHERE status = 'planned' AND (ce_target_percent IS NULL OR ce_target_percent = 0)
        ");
        if (field_exists_in_table('ce_source', 'risk_control_effectiveness')) {
            $db->exec("
                UPDATE risk_control_effectiveness
                SET ce_source = 'inherited'
                WHERE ce_source IN ('maturity', 'inferred') AND inferred_from_maturity = 1
            ");
        }
    }

    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished CE design/operating upgrade.<br />\n";
}

/**
 * CE control grouping for weighted aggregation (catalog control_group + weight).
 */
function upgrade_from_20260603005($db) {
    $version_to_upgrade = '20260603-005';
    $version_upgrading_to = '20260603-006';

    echo "Beginning CE control grouping upgrade from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";

    if (table_exists('framework_controls') && !field_exists_in_table('control_group', 'framework_controls')) {
        echo "Adding framework_controls.control_group / control_group_weight.<br />\n";
        $db->exec("
            ALTER TABLE `framework_controls`
            ADD COLUMN `control_group` VARCHAR(64) NULL DEFAULT NULL
                COMMENT 'CE aggregation group (function/domain)'
                AFTER `family`,
            ADD COLUMN `control_group_weight` DECIMAL(5,4) NULL DEFAULT NULL
                COMMENT 'Group weight 0-1 for CE_total = sum(CE_group * weight)'
                AFTER `control_group`
        ");
    }

    $stmt = $db->prepare("INSERT IGNORE INTO `settings` (`name`, `value`) VALUES ('ce_control_group_aggregation', '1')");
    $stmt->execute();

    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished CE control grouping upgrade.<br />\n";
}

/**
 * DE × CE relationship: settings + extended CE audit columns.
 */
function upgrade_from_20260603006($db) {
    $version_to_upgrade = '20260603-006';
    $version_upgrading_to = '20260603-007';

    echo "Beginning DE/CE relationship upgrade from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";

    $settings = [
        ['ce_de_ce_relationship', '1'],
        ['ce_de_ce_strict_mode', '0'],
        ['ce_de_ce_gap_warning_threshold', '0.15'],
        ['ce_de_ce_require_justification', '0'],
    ];
    foreach ($settings as $pair) {
        $stmt = $db->prepare('INSERT IGNORE INTO `settings` (`name`, `value`) VALUES (?, ?)');
        $stmt->execute($pair);
    }

    if (table_exists('ce_effectiveness_audit_log') && !field_exists_in_table('design_percent', 'ce_effectiveness_audit_log')) {
        echo "Extending ce_effectiveness_audit_log for DE/CE audit.<br />\n";
        $db->exec("
            ALTER TABLE `ce_effectiveness_audit_log`
            ADD COLUMN `design_percent` DECIMAL(8,4) NULL DEFAULT NULL AFTER `justification`,
            ADD COLUMN `operating_percent` DECIMAL(8,4) NULL DEFAULT NULL AFTER `design_percent`,
            ADD COLUMN `effective_percent` DECIMAL(8,4) NULL DEFAULT NULL AFTER `operating_percent`,
            ADD COLUMN `de_deviation` DECIMAL(8,4) NULL DEFAULT NULL AFTER `effective_percent`
        ");
    }

    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished DE/CE relationship upgrade.<br />\n";
}

/**
 * Split operating CE: ce_likelihood + ce_impact (mirrors effectiveness_likelihood / effectiveness_impact).
 */
function upgrade_from_20260603007($db) {
    $version_to_upgrade = '20260603-007';
    $version_upgrading_to = '20260603-008';

    echo "Beginning CE likelihood/impact split upgrade from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";

    if (table_exists('risk_control_effectiveness')) {
        if (!field_exists_in_table('ce_likelihood', 'risk_control_effectiveness')) {
            echo "Adding ce_likelihood / ce_impact to risk_control_effectiveness.<br />\n";
            $db->exec("
                ALTER TABLE `risk_control_effectiveness`
                ADD COLUMN `ce_likelihood` DECIMAL(5,4) NULL DEFAULT NULL
                    COMMENT 'Operating CE for likelihood (0-1)'
                    AFTER `effectiveness_impact`,
                ADD COLUMN `ce_impact` DECIMAL(5,4) NULL DEFAULT NULL
                    COMMENT 'Operating CE for impact (0-1)'
                    AFTER `ce_likelihood`
            ");
        }

        echo "Backfilling ce_likelihood / ce_impact from stored effectiveness.<br />\n";
        $db->exec("
            UPDATE `risk_control_effectiveness`
            SET
                ce_likelihood = COALESCE(ce_likelihood, effectiveness_likelihood),
                ce_impact = COALESCE(ce_impact, effectiveness_impact)
        ");
        if (field_exists_in_table('ce_operating_percent', 'risk_control_effectiveness')) {
            $db->exec("
                UPDATE `risk_control_effectiveness`
                SET
                    ce_likelihood = COALESCE(NULLIF(ce_likelihood, 0), ce_operating_percent, effectiveness_likelihood),
                    ce_impact = COALESCE(NULLIF(ce_impact, 0), ce_operating_percent, effectiveness_impact),
                    effectiveness_likelihood = COALESCE(NULLIF(effectiveness_likelihood, 0), ce_likelihood),
                    effectiveness_impact = COALESCE(NULLIF(effectiveness_impact, 0), ce_impact)
                WHERE (effectiveness_likelihood = 0 AND effectiveness_impact = 0 AND ce_operating_percent > 0)
                   OR (effectiveness_impact = 0 AND effectiveness_likelihood > 0)
                   OR (effectiveness_likelihood = 0 AND effectiveness_impact > 0)
            ");
        }
    }

    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished CE likelihood/impact split upgrade.<br />\n";
}

/**
 * Implicit (virtual) controls for risk import when no mitigation controls exist.
 */
function upgrade_from_20260603008($db) {
    $version_to_upgrade = '20260603-008';
    $version_upgrading_to = '20260603-009';

    echo "Beginning implicit import controls upgrade from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";

    if (table_exists('framework_controls') && !field_exists_in_table('is_implicit', 'framework_controls')) {
        echo "Adding framework_controls.is_implicit.<br />\n";
        $db->exec("
            ALTER TABLE `framework_controls`
            ADD COLUMN `is_implicit` TINYINT(1) NOT NULL DEFAULT 0
                COMMENT '1 = virtual placeholder control (e.g. import legacy mitigation)'
                AFTER `deleted`
        ");
    }

    if (table_exists('control_type')) {
        $stmt = $db->prepare("SELECT value FROM control_type WHERE name = 'Implicit' LIMIT 1");
        $stmt->execute();
        if (!$stmt->fetchColumn()) {
            echo "Adding control_type Implicit.<br />\n";
            $db->exec("INSERT INTO control_type (name) VALUES ('Implicit')");
        }
    }

    if (!table_exists('risk_implicit_control_map')) {
        echo "Creating risk_implicit_control_map.<br />\n";
        $db->exec("
            CREATE TABLE IF NOT EXISTS `risk_implicit_control_map` (
              `id` INT NOT NULL AUTO_INCREMENT,
              `risk_id` INT NOT NULL COMMENT 'FK risks.id (internal)',
              `control_id` INT NOT NULL COMMENT 'FK framework_controls.id',
              `source` VARCHAR(32) NOT NULL DEFAULT 'import',
              `ce_l_derived` DECIMAL(8,4) NULL DEFAULT NULL,
              `ce_i_derived` DECIMAL(8,4) NULL DEFAULT NULL,
              `derivation_method` VARCHAR(64) NULL DEFAULT NULL,
              `import_metadata` LONGTEXT NULL,
              `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
              `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
              PRIMARY KEY (`id`),
              UNIQUE KEY `uq_risk_implicit_control` (`risk_id`, `control_id`),
              KEY `idx_implicit_control_id` (`control_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
    }

    $stmt = $db->prepare("INSERT IGNORE INTO `settings` (`name`, `value`) VALUES ('ce_import_implicit_controls', '1')");
    $stmt->execute();

    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished implicit import controls upgrade.<br />\n";
}

/**
 * Split design effectiveness into DE_L and DE_I on framework_controls.
 */
function upgrade_from_20260603009($db) {
    $version_to_upgrade = '20260603-009';
    $version_upgrading_to = '20260603-010';

    echo "Beginning DE_L / DE_I split upgrade from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";

    if (table_exists('framework_controls') && !field_exists_in_table('de_l', 'framework_controls')) {
        echo "Adding framework_controls.de_l and de_i.<br />\n";
        $db->exec("
            ALTER TABLE `framework_controls`
            ADD COLUMN `de_l` DECIMAL(5,2) NOT NULL DEFAULT 0.0
                COMMENT 'Design Effectiveness - Likelihood (%)' AFTER `ce_design_percent`,
            ADD COLUMN `de_i` DECIMAL(5,2) NOT NULL DEFAULT 0.0
                COMMENT 'Design Effectiveness - Impact (%)' AFTER `de_l`
        ");
    }

    if (table_exists('framework_controls') && field_exists_in_table('de_l', 'framework_controls')) {
        echo "Backfilling de_l / de_i from ce_design_percent.<br />\n";
        $db->exec("
            UPDATE `framework_controls`
            SET
                `de_l` = CASE
                    WHEN `ce_design_percent` IS NULL OR `ce_design_percent` = 0 THEN 0
                    WHEN `ce_design_percent` <= 1 THEN ROUND(`ce_design_percent` * 100, 2)
                    ELSE ROUND(`ce_design_percent`, 2)
                END,
                `de_i` = CASE
                    WHEN `ce_design_percent` IS NULL OR `ce_design_percent` = 0 THEN 0
                    WHEN `ce_design_percent` <= 1 THEN ROUND(`ce_design_percent` * 100, 2)
                    ELSE ROUND(`ce_design_percent`, 2)
                END
            WHERE `deleted` = 0
        ");
    }

    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished DE_L / DE_I split upgrade.<br />\n";
}

/**
 * Default risk scoring to CE-only mode (DE optional, re-enable via settings).
 */
function upgrade_from_20260603010($db) {
    $version_to_upgrade = '20260603-010';
    $version_upgrading_to = '20260603-011';

    echo "Beginning CE-only risk mode default from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";

    $stmt = $db->prepare('INSERT IGNORE INTO `settings` (`name`, `value`) VALUES (?, ?)');
    $stmt->execute(['risk_calculation_mode', 'CE_ONLY']);

    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished CE-only risk mode default upgrade.<br />\n";
}

/**
 * Enable normalized 0–1 linear CE risk model (default on).
 */
function upgrade_from_20260603011($db) {
    $version_to_upgrade = '20260603-011';
    $version_upgrading_to = '20260603-012';

    echo "Beginning normalized linear CE model from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";

    $stmt = $db->prepare('INSERT IGNORE INTO `settings` (`name`, `value`) VALUES (?, ?)');
    $stmt->execute(['ce_normalized_linear_model', '1']);
    $stmt->execute(['ce_normalized_debug_log', '0']);

    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished normalized linear CE model upgrade.<br />\n";
}

/**
 * Disable normalized 0–1 scoring; default Layered 3D matrix snap + debug setting.
 */
function upgrade_from_20260603012($db) {
    $version_to_upgrade = '20260603-012';
    $version_upgrading_to = '20260603-013';

    echo "Beginning Layered 3D matrix CE from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";

    $stmt = $db->prepare('INSERT IGNORE INTO `settings` (`name`, `value`) VALUES (?, ?)');
    $stmt->execute(['ce_normalized_linear_model', '0']);
    $stmt->execute(['ce_layered_debug_log', '0']);
    $upd = $db->prepare('UPDATE `settings` SET `value` = ? WHERE `name` = ?');
    $upd->execute(['0', 'ce_normalized_linear_model']);

    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished Layered 3D matrix CE upgrade.<br />\n";
}

/**
 * P5 Risk Intelligence: control library, risk mapping, learning, overrides.
 */
function upgrade_from_20260609001($db) {
    $version_to_upgrade = '20260603-013';
    $version_upgrading_to = '20260609-001';

    echo "Beginning P5 Risk Intelligence upgrade from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";

    $sql_file = realpath(__DIR__ . '/migrations/ce_p5_risk_intelligence.sql');
    if ($sql_file && is_readable($sql_file)) {
        $sql = file_get_contents($sql_file);
        foreach (array_filter(array_map('trim', explode(';', $sql))) as $statement) {
            if ($statement === '' || stripos($statement, 'CREATE TABLE') === false) {
                continue;
            }
            try {
                $db->exec($statement);
            } catch (Throwable $e) {
                echo "P5 schema note: " . htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8') . "<br />\n";
            }
        }
    }

    if (!table_exists('ce_control_library')) {
        echo "Creating ce_control_library.<br />\n";
        $db->exec("
            CREATE TABLE IF NOT EXISTS ce_control_library (
                id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
                control_id VARCHAR(64) NOT NULL,
                title VARCHAR(255) NOT NULL,
                description TEXT NULL,
                framework VARCHAR(128) NOT NULL DEFAULT 'ISO 27001',
                domain VARCHAR(128) NOT NULL DEFAULT '',
                control_class VARCHAR(255) NULL,
                control_type ENUM('preventive','detective','corrective') NOT NULL DEFAULT 'preventive',
                csf_function ENUM('identify','protect','detect','respond','recover') NOT NULL DEFAULT 'protect',
                operational_capability ENUM('governance','asset_management','protection','defense','resilience') NOT NULL DEFAULT 'protection',
                security_domain ENUM('governance_ecosystem','protection','defense','resilience') NOT NULL DEFAULT 'protection',
                category VARCHAR(128) NULL,
                confidentiality_impact ENUM('low','medium','high') NOT NULL DEFAULT 'medium',
                integrity_impact ENUM('low','medium','high') NOT NULL DEFAULT 'medium',
                availability_impact ENUM('low','medium','high') NOT NULL DEFAULT 'medium',
                tags JSON NULL,
                threat_ids JSON NULL,
                threats JSON NULL,
                use_cases TEXT NULL,
                implementation_guidance TEXT NULL,
                ai_summary TEXT NULL,
                ai_context TEXT NULL,
                ai_keywords JSON NULL,
                status ENUM('active','inactive') NOT NULL DEFAULT 'active',
                is_custom TINYINT(1) NOT NULL DEFAULT 0,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uk_ce_lib_control_id (control_id),
                KEY idx_ce_lib_framework (framework),
                KEY idx_ce_lib_domain (domain),
                KEY idx_ce_lib_status (status)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
    }

    if (!table_exists('ce_risk_controls')) {
        echo "Creating ce_risk_controls.<br />\n";
        $db->exec("
            CREATE TABLE IF NOT EXISTS ce_risk_controls (
                id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
                risk_id INT NOT NULL,
                control_id VARCHAR(32) NOT NULL,
                phase ENUM('current','target') NOT NULL DEFAULT 'current',
                effectiveness_L DECIMAL(8,4) NOT NULL DEFAULT 0,
                effectiveness_I DECIMAL(8,4) NOT NULL DEFAULT 0,
                is_active TINYINT(1) NOT NULL DEFAULT 1,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uk_ce_risk_ctrl (risk_id, control_id, phase)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8
        ");
    }

    if (!table_exists('ce_control_learning')) {
        echo "Creating ce_control_learning.<br />\n";
        $db->exec("
            CREATE TABLE IF NOT EXISTS ce_control_learning (
                id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
                control_id VARCHAR(32) NOT NULL,
                risk_id INT NOT NULL,
                before_score DECIMAL(8,4) NOT NULL DEFAULT 0,
                after_score DECIMAL(8,4) NOT NULL DEFAULT 0,
                delta_score DECIMAL(8,4) NOT NULL DEFAULT 0,
                CE_L DECIMAL(8,4) NOT NULL DEFAULT 0,
                CE_I DECIMAL(8,4) NOT NULL DEFAULT 0,
                recorded_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                KEY idx_ce_learn_ctrl (control_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8
        ");
    }

    if (!table_exists('ce_control_overrides')) {
        echo "Creating ce_control_overrides.<br />\n";
        $db->exec("
            CREATE TABLE IF NOT EXISTS ce_control_overrides (
                id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
                control_id VARCHAR(32) NOT NULL,
                context VARCHAR(64) NOT NULL DEFAULT 'default',
                CE_L DECIMAL(8,4) NOT NULL DEFAULT 0,
                CE_I DECIMAL(8,4) NOT NULL DEFAULT 0,
                UNIQUE KEY uk_ce_override (control_id, context)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8
        ");
    }

    require_once realpath(__DIR__ . '/ce_control_library_db.php');
    $seeded = ce_control_library_seed_metadata();
    echo "Seeded {$seeded} metadata controls into ce_control_library.<br />\n";

    $settings = [
        ['ce_p5_risk_intelligence_enabled', '1'],
        ['ce_target_calculation_mode', 'independent'],
    ];
    foreach ($settings as $pair) {
        $stmt = $db->prepare('INSERT IGNORE INTO `settings` (`name`, `value`) VALUES (?, ?)');
        $stmt->execute($pair);
    }

    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished P5 Risk Intelligence upgrade.<br />\n";

    ce_upgrade_control_approval_snapshot_schema($db);
    update_database_version($db, '20260609-001', '20260610-001');
}

/**
 * Idempotent schema for control CE approval snapshots (20260610-001).
 */
function ce_upgrade_control_approval_snapshot_schema($db): void
{
    if (!field_exists_in_table('approval_version', 'risks')) {
        echo "Adding approval_version to risks table.<br />\n";
        $stmt = $db->prepare('ALTER TABLE `risks` ADD `approval_version` INT NOT NULL DEFAULT 0 AFTER `risk_code`;');
        $stmt->execute();
    }

    if (!table_exists('risk_control_snapshot')) {
        echo "Creating risk_control_snapshot table.<br />\n";
        $db->exec("
            CREATE TABLE IF NOT EXISTS `risk_control_snapshot` (
                `id` INT NOT NULL AUTO_INCREMENT,
                `risk_id` INT NOT NULL,
                `review_cycle_id` INT NULL,
                `snapshot_version` INT NOT NULL DEFAULT 1,
                `control_id` INT NOT NULL,
                `effectiveness_l` DECIMAL(8,4) NOT NULL DEFAULT 0,
                `effectiveness_i` DECIMAL(8,4) NOT NULL DEFAULT 0,
                `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                KEY `idx_rcs_risk_version` (`risk_id`, `snapshot_version`),
                KEY `idx_rcs_cycle` (`review_cycle_id`),
                KEY `idx_rcs_control` (`control_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
    }

    echo "Control approval snapshot schema ready (20260610-001).<br />\n";
}

/**
 * 20260609-001 → 20260610-001 (approval snapshots), then 20260610-001 → 20260611-001 (P6.4).
 */
function upgrade_from_20260610001($db) {
    $db_version = current_version('db');

    if ($db_version === '20260609-001') {
        $version_to_upgrade = '20260609-001';
        $version_upgrading_to = '20260610-001';

        echo "Beginning control approval snapshot upgrade from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";

        ce_upgrade_control_approval_snapshot_schema($db);

        update_database_version($db, $version_to_upgrade, $version_upgrading_to);
        echo "Finished control approval snapshot upgrade.<br />\n";
    }

    if (current_version('db') === '20260610-001') {
        $version_to_upgrade = '20260610-001';
        $version_upgrading_to = '20260611-001';

        echo "Beginning P6.4 control enhancement upgrade from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";

        ce_upgrade_p64_control_enhancement_schema($db);

        update_database_version($db, $version_to_upgrade, $version_upgrading_to);
        echo "Finished P6.4 control enhancement upgrade.<br />\n";
    }
}

/**
 * P6.4 — Global control effectiveness + upgrade request workflow.
 */
function ce_upgrade_p64_control_enhancement_schema($db): void
{
    if (!table_exists('control_global_effectiveness')) {
        echo "Creating control_global_effectiveness table.<br />\n";
        $db->exec("
            CREATE TABLE IF NOT EXISTS `control_global_effectiveness` (
                `control_id` INT NOT NULL,
                `ce_l` DECIMAL(8,4) NOT NULL DEFAULT 0,
                `ce_i` DECIMAL(8,4) NOT NULL DEFAULT 0,
                `version` INT NOT NULL DEFAULT 1,
                `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (`control_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
    }

    if (!table_exists('control_upgrade_requests')) {
        echo "Creating control_upgrade_requests table.<br />\n";
        $db->exec("
            CREATE TABLE IF NOT EXISTS `control_upgrade_requests` (
                `id` INT NOT NULL AUTO_INCREMENT,
                `control_id` INT NOT NULL,
                `source_risk_id` INT NULL COMMENT 'Internal risk id that initiated request',
                `old_ce_l` DECIMAL(8,4) NOT NULL DEFAULT 0,
                `old_ce_i` DECIMAL(8,4) NOT NULL DEFAULT 0,
                `new_ce_l` DECIMAL(8,4) NOT NULL DEFAULT 0,
                `new_ce_i` DECIMAL(8,4) NOT NULL DEFAULT 0,
                `status` ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending',
                `requested_by` INT NOT NULL DEFAULT 0,
                `approved_by` INT NULL DEFAULT NULL,
                `reject_reason` TEXT NULL,
                `affected_risk_count` INT NOT NULL DEFAULT 0,
                `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                `approved_at` DATETIME NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                KEY `idx_cur_control_status` (`control_id`, `status`),
                KEY `idx_cur_status` (`status`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
    }

    echo "P6.4 control enhancement schema ready.<br />\n";
}

/**
 * 20260611-001 → 20260612-001 (P6.5 control proposal & promotion engine).
 */
function upgrade_from_20260611001($db) {
    $version_to_upgrade = '20260611-001';
    $version_upgrading_to = '20260612-001';

    echo "Beginning P6.5 control proposal upgrade from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";

    ce_upgrade_p65_control_proposal_schema($db);

    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished P6.5 control proposal upgrade.<br />\n";
}

/**
 * P6.5 — Control proposals, risk map, promotion log, framework_controls.source_proposal_id.
 */
function ce_upgrade_p65_control_proposal_schema($db): void
{
    if (!table_exists('control_proposals')) {
        echo "Creating control_proposals table.<br />\n";
        $db->exec("
            CREATE TABLE IF NOT EXISTS `control_proposals` (
                `id` INT NOT NULL AUTO_INCREMENT,
                `title` VARCHAR(255) NOT NULL DEFAULT '',
                `description` TEXT NULL,
                `ce_likelihood` DECIMAL(5,4) NOT NULL DEFAULT 0,
                `ce_impact` DECIMAL(5,4) NOT NULL DEFAULT 0,
                `source` ENUM('manual','recommended','imported') NOT NULL DEFAULT 'manual',
                `status` ENUM('draft','proposed','under_review','approved','rejected','promoted') NOT NULL DEFAULT 'draft',
                `validated` TINYINT(1) NOT NULL DEFAULT 0,
                `reject_reason` TEXT NULL,
                `reviewed_by` INT NULL DEFAULT NULL,
                `promoted_control_id` INT NULL DEFAULT NULL,
                `created_by` INT NOT NULL DEFAULT 0,
                `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                KEY `idx_cp_status` (`status`),
                KEY `idx_cp_title` (`title`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
    }

    if (!table_exists('control_proposal_risk_map')) {
        echo "Creating control_proposal_risk_map table.<br />\n";
        $db->exec("
            CREATE TABLE IF NOT EXISTS `control_proposal_risk_map` (
                `id` INT NOT NULL AUTO_INCREMENT,
                `proposal_id` INT NOT NULL,
                `risk_id` INT NOT NULL COMMENT 'Internal risk id',
                `is_active` TINYINT(1) NOT NULL DEFAULT 1,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uniq_cprm_proposal_risk` (`proposal_id`, `risk_id`),
                KEY `idx_cprm_risk` (`risk_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
    }

    if (!table_exists('control_promotion_log')) {
        echo "Creating control_promotion_log table.<br />\n";
        $db->exec("
            CREATE TABLE IF NOT EXISTS `control_promotion_log` (
                `id` INT NOT NULL AUTO_INCREMENT,
                `proposal_id` INT NOT NULL,
                `control_id` INT NOT NULL,
                `promoted_by` INT NOT NULL DEFAULT 0,
                `promoted_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                KEY `idx_cpl_proposal` (`proposal_id`),
                KEY `idx_cpl_control` (`control_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
    }

    if (table_exists('framework_controls') && !field_exists_in_table('source_proposal_id', 'framework_controls')) {
        echo "Adding source_proposal_id to framework_controls.<br />\n";
        $db->exec("
            ALTER TABLE `framework_controls`
            ADD COLUMN `source_proposal_id` INT NULL DEFAULT NULL AFTER `deleted`
        ");
    }

    if (table_exists('settings')) {
        $stmt = $db->prepare(
            "UPDATE `settings` SET `value` = 'independent' WHERE `name` = 'ce_target_calculation_mode' AND `value` = 'union'"
        );
        $stmt->execute();
        if ($stmt->rowCount() > 0) {
            echo "Migrated ce_target_calculation_mode union → independent (P6.5).<br />\n";
        }
    }

    echo "P6.5 control proposal schema ready.<br />\n";
}

/**
 * 20260612-001 → 20260613-001 (P6.6 control reuse intelligence engine).
 */
function upgrade_from_20260612001($db) {
    $version_to_upgrade = '20260612-001';
    $version_upgrading_to = '20260613-001';

    echo "Beginning P6.6 control reuse upgrade from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";

    ce_upgrade_p66_control_reuse_schema($db);

    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished P6.6 control reuse upgrade.<br />\n";
}

/**
 * P6.6 — Normalized titles, tags, framework mapping cache, similarity cache.
 */
function ce_upgrade_p66_control_reuse_schema($db): void
{
    require_once realpath(__DIR__ . '/ce_control_reuse_engine.php');

    if (table_exists('framework_controls')) {
        if (!field_exists_in_table('normalized_title', 'framework_controls')) {
            echo "Adding normalized_title to framework_controls.<br />\n";
            $db->exec("ALTER TABLE `framework_controls` ADD COLUMN `normalized_title` TEXT NULL");
        }
        if (!field_exists_in_table('tags', 'framework_controls')) {
            echo "Adding tags to framework_controls.<br />\n";
            $db->exec("ALTER TABLE `framework_controls` ADD COLUMN `tags` JSON NULL");
        }
        if (!field_exists_in_table('framework_mapping', 'framework_controls')) {
            echo "Adding framework_mapping to framework_controls.<br />\n";
            $db->exec("ALTER TABLE `framework_controls` ADD COLUMN `framework_mapping` JSON NULL");
        }
    }

    if (table_exists('control_proposals')) {
        if (!field_exists_in_table('normalized_title', 'control_proposals')) {
            echo "Adding normalized_title to control_proposals.<br />\n";
            $db->exec("ALTER TABLE `control_proposals` ADD COLUMN `normalized_title` TEXT NULL");
        }
        if (!field_exists_in_table('tags', 'control_proposals')) {
            echo "Adding tags to control_proposals.<br />\n";
            $db->exec("ALTER TABLE `control_proposals` ADD COLUMN `tags` JSON NULL");
        }
    }

    if (!table_exists('control_similarity_cache')) {
        echo "Creating control_similarity_cache table.<br />\n";
        $db->exec("
            CREATE TABLE IF NOT EXISTS `control_similarity_cache` (
                `id` INT NOT NULL AUTO_INCREMENT,
                `source_hash` VARCHAR(64) NOT NULL,
                `target_id` INT NOT NULL,
                `target_type` ENUM('control','proposal') NOT NULL DEFAULT 'control',
                `score` DECIMAL(5,2) NOT NULL DEFAULT 0,
                `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                KEY `idx_csc_hash` (`source_hash`),
                KEY `idx_csc_target` (`target_id`, `target_type`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
    }

    ce_reuse_backfill_normalized_titles($db);

    echo "P6.6 control reuse schema ready.<br />\n";
}

/**
 * 20260629-001 → 20260630-001 (P6.4h panel visibility audit).
 */
function upgrade_from_20260629001($db) {
    $version_to_upgrade = '20260629-001';
    $version_upgrading_to = '20260630-001';

    echo "Beginning P6.4h panel audit upgrade from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";

    if (function_exists('get_setting') && function_exists('update_or_insert_setting')) {
        $flag = get_setting('ce_panel_audit_enabled', '__missing__');
        if ($flag === '__missing__' || $flag === false) {
            update_or_insert_setting('ce_panel_audit_enabled', '1');
        }
    }

    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished P6.4h panel audit upgrade.<br />\n";
}

/**
 * 20260630-001 → 20260701-001 (P6.6 control lifecycle sync).
 */
function upgrade_from_20260630001($db) {
    $version_to_upgrade = '20260630-001';
    $version_upgrading_to = '20260701-001';

    echo "Beginning P6.6 lifecycle sync upgrade from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";

    if (function_exists('get_setting') && function_exists('update_or_insert_setting')) {
        if (get_setting('ce_lifecycle_sync_enabled') === null) {
            update_or_insert_setting('ce_lifecycle_sync_enabled', '1');
        }
        if (get_setting('ce_target_calculation_mode') === 'union') {
            update_or_insert_setting('ce_target_calculation_mode', 'independent');
        }
    }

    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished P6.6 lifecycle sync upgrade.<br />\n";
}

/**
 * 20260701-001 → 20260702-001 (P6.6 Sprint B CE change control log).
 */
function upgrade_from_20260701001($db) {
    $version_to_upgrade = '20260701-001';
    $version_upgrading_to = '20260702-001';

    echo "Beginning CE change control log upgrade from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";

    if (!table_exists('ce_change_log')) {
        echo "Creating ce_change_log table.<br />\n";
        $db->exec("
            CREATE TABLE IF NOT EXISTS `ce_change_log` (
                `id` INT(11) NOT NULL AUTO_INCREMENT,
                `risk_id` INT(11) NOT NULL,
                `control_id` INT(11) NOT NULL,
                `old_ce_likelihood` DECIMAL(5,2) NULL DEFAULT NULL,
                `new_ce_likelihood` DECIMAL(5,2) NULL DEFAULT NULL,
                `old_ce_impact` DECIMAL(5,2) NULL DEFAULT NULL,
                `new_ce_impact` DECIMAL(5,2) NULL DEFAULT NULL,
                `status_context` ENUM('current','target') NOT NULL DEFAULT 'current',
                `changed_by` INT(11) NOT NULL DEFAULT 0,
                `changed_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                `justification` TEXT NULL,
                `evidence` TEXT NULL,
                `change_source` ENUM('ui','api','import','sync','system') NOT NULL DEFAULT 'system',
                PRIMARY KEY (`id`),
                KEY `idx_risk_control` (`risk_id`, `control_id`),
                KEY `idx_changed_at` (`changed_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8
        ");
    }

    if (function_exists('get_setting') && function_exists('update_or_insert_setting')) {
        if (get_setting('ce_change_log_enabled') === null) {
            update_or_insert_setting('ce_change_log_enabled', '1');
        }
        if (get_setting('ce_change_require_justification') === null) {
            update_or_insert_setting('ce_change_require_justification', '0');
        }
    }

    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished CE change control log upgrade.<br />\n";
}

/**
 * 20260702-001 → 20260703-001 (P6.6 Sprint C CE change enforcement).
 */
function upgrade_from_20260702001($db) {
    $version_to_upgrade = '20260702-001';
    $version_upgrading_to = '20260703-001';

    echo "Beginning CE change enforcement upgrade from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";

    if (function_exists('get_setting') && function_exists('update_or_insert_setting')) {
        if (get_setting('ce_change_require_justification') === null || get_setting('ce_change_require_justification') === '0') {
            update_or_insert_setting('ce_change_require_justification', '1');
        }
        if (get_setting('ce_change_enforce_mode') === null) {
            update_or_insert_setting('ce_change_enforce_mode', 'soft');
        }
    }

    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished CE change enforcement upgrade.<br />\n";
}

/**
 * 20260703-001 → 20260704-001 (P6.6 Sprint D CE lifecycle + approval).
 */
function upgrade_from_20260703001($db) {
    $version_to_upgrade = '20260703-001';
    $version_upgrading_to = '20260704-001';

    echo "Beginning CE lifecycle control upgrade from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";

    if (table_exists('risk_control_effectiveness') && !field_exists_in_table('lifecycle_status', 'risk_control_effectiveness')) {
        echo "Adding risk_control_effectiveness.lifecycle_status.<br />\n";
        $db->exec("
            ALTER TABLE `risk_control_effectiveness`
            ADD COLUMN `lifecycle_status` ENUM('draft','under_review','approved','finalized')
                NOT NULL DEFAULT 'draft' AFTER `status`
        ");
    }

    if (!table_exists('ce_change_requests')) {
        echo "Creating ce_change_requests table.<br />\n";
        $db->exec("
            CREATE TABLE IF NOT EXISTS `ce_change_requests` (
                `id` INT(11) NOT NULL AUTO_INCREMENT,
                `risk_id` INT(11) NOT NULL,
                `control_id` INT(11) NOT NULL,
                `rce_status` ENUM('current','planned') NOT NULL DEFAULT 'current',
                `old_l` DECIMAL(5,2) NULL DEFAULT NULL,
                `new_l` DECIMAL(5,2) NULL DEFAULT NULL,
                `old_i` DECIMAL(5,2) NULL DEFAULT NULL,
                `new_i` DECIMAL(5,2) NULL DEFAULT NULL,
                `justification` TEXT NULL,
                `status` ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending',
                `requested_by` INT(11) NOT NULL DEFAULT 0,
                `requested_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                `approved_by` INT(11) NULL DEFAULT NULL,
                `approved_at` DATETIME NULL DEFAULT NULL,
                `rejection_reason` TEXT NULL,
                PRIMARY KEY (`id`),
                KEY `idx_ce_req_risk` (`risk_id`, `status`),
                KEY `idx_ce_req_control` (`control_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8
        ");
    }

    if (!table_exists('ce_snapshot')) {
        echo "Creating ce_snapshot table.<br />\n";
        $db->exec("
            CREATE TABLE IF NOT EXISTS `ce_snapshot` (
                `id` INT(11) NOT NULL AUTO_INCREMENT,
                `risk_id` INT(11) NOT NULL,
                `control_id` INT(11) NOT NULL,
                `ce_l` DECIMAL(5,2) NULL DEFAULT NULL,
                `ce_i` DECIMAL(5,2) NULL DEFAULT NULL,
                `risk_score` INT(11) NULL DEFAULT NULL,
                `lifecycle_status` VARCHAR(32) NULL DEFAULT NULL,
                `snapshot_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                KEY `idx_ce_snapshot_risk` (`risk_id`, `snapshot_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8
        ");
    }

    if (function_exists('get_setting') && function_exists('update_or_insert_setting')) {
        if (get_setting('ce_lifecycle_control_enabled') === null) {
            update_or_insert_setting('ce_lifecycle_control_enabled', '1');
        }
    }

    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished CE lifecycle control upgrade.<br />\n";
}

/**
 * 20260704-001 → 20260705-001 (P6.6 Sprint E CE governance: reason + evidence + audit view).
 */
function upgrade_from_20260704001($db) {
    $version_to_upgrade = '20260704-001';
    $version_upgrading_to = '20260705-001';

    echo "Beginning CE governance upgrade from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";

    if (!table_exists('ce_change_reasons')) {
        echo "Creating ce_change_reasons table.<br />\n";
        $db->exec("
            CREATE TABLE IF NOT EXISTS `ce_change_reasons` (
                `id` INT(11) NOT NULL AUTO_INCREMENT,
                `code` VARCHAR(50) NOT NULL,
                `label` VARCHAR(255) NOT NULL,
                `requires_evidence` TINYINT(1) NOT NULL DEFAULT 0,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uk_ce_reason_code` (`code`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8
        ");

        $seeds = [
            ['CONTROL_IMPLEMENTED', 'Control fully implemented', 1],
            ['CONTROL_IMPROVED', 'Control effectiveness improved', 1],
            ['TEST_RESULT', 'Based on testing result', 1],
            ['RISK_REASSESSMENT', 'Risk reassessment', 0],
            ['DATA_CORRECTION', 'Correction of incorrect data', 0],
        ];
        $ins = $db->prepare(
            'INSERT INTO ce_change_reasons (code, label, requires_evidence) VALUES (:code, :label, :req)'
        );
        foreach ($seeds as $seed) {
            $ins->execute([':code' => $seed[0], ':label' => $seed[1], ':req' => $seed[2]]);
        }
    }

    if (table_exists('ce_change_log')) {
        if (!field_exists_in_table('reason_id', 'ce_change_log')) {
            echo "Adding ce_change_log.reason_id.<br />\n";
            $db->exec('ALTER TABLE `ce_change_log` ADD COLUMN `reason_id` INT(11) NULL DEFAULT NULL AFTER `justification`');
        }
        if (!field_exists_in_table('evidence_url', 'ce_change_log')) {
            echo "Adding ce_change_log.evidence_url.<br />\n";
            $db->exec('ALTER TABLE `ce_change_log` ADD COLUMN `evidence_url` TEXT NULL DEFAULT NULL AFTER `reason_id`');
        }
    }

    if (table_exists('ce_change_requests')) {
        if (!field_exists_in_table('reason_id', 'ce_change_requests')) {
            echo "Adding ce_change_requests.reason_id.<br />\n";
            $db->exec('ALTER TABLE `ce_change_requests` ADD COLUMN `reason_id` INT(11) NULL DEFAULT NULL AFTER `justification`');
        }
        if (!field_exists_in_table('evidence_url', 'ce_change_requests')) {
            echo "Adding ce_change_requests.evidence_url.<br />\n";
            $db->exec('ALTER TABLE `ce_change_requests` ADD COLUMN `evidence_url` TEXT NULL DEFAULT NULL AFTER `reason_id`');
        }
    }

    $db->exec('DROP VIEW IF EXISTS `ce_audit_view`');
    if (table_exists('ce_change_log')) {
        echo "Creating ce_audit_view.<br />\n";
        $db->exec("
            CREATE VIEW `ce_audit_view` AS
            SELECT
                l.id AS log_id,
                l.risk_id,
                l.control_id,
                l.old_ce_likelihood,
                l.new_ce_likelihood,
                l.old_ce_impact,
                l.new_ce_impact,
                l.justification,
                r.label AS reason,
                COALESCE(l.evidence_url, l.evidence) AS evidence_url,
                l.changed_by,
                l.changed_at,
                l.status_context,
                l.change_source,
                req.approved_by,
                req.approved_at,
                (
                    SELECT snap.risk_score FROM ce_snapshot snap
                    WHERE snap.risk_id = l.risk_id
                    ORDER BY snap.snapshot_at DESC
                    LIMIT 1
                ) AS risk_score
            FROM ce_change_log l
            LEFT JOIN ce_change_requests req
                ON req.risk_id = l.risk_id
                AND req.control_id = l.control_id
                AND req.status = 'approved'
            LEFT JOIN ce_change_reasons r
                ON r.id = l.reason_id
        ");
    }

    if (function_exists('get_setting') && function_exists('update_or_insert_setting')) {
        if (get_setting('ce_change_require_reason') === null) {
            update_or_insert_setting('ce_change_require_reason', '1');
        }
    }

    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished CE governance upgrade.<br />\n";
}

/**
 * 20260705-001 → 20260706-001 (P6.6 Sprint F.1 CE change basis + mandatory modal fields).
 */
function upgrade_from_20260705001($db) {
    $version_to_upgrade = '20260705-001';
    $version_upgrading_to = '20260706-001';

    echo "Beginning CE change basis upgrade from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";

    if (table_exists('ce_change_log')) {
        if (!field_exists_in_table('basis_likelihood', 'ce_change_log')) {
            echo "Adding ce_change_log.basis_likelihood.<br />\n";
            $db->exec('ALTER TABLE `ce_change_log` ADD COLUMN `basis_likelihood` TEXT NULL DEFAULT NULL AFTER `evidence_url`');
        }
        if (!field_exists_in_table('basis_impact', 'ce_change_log')) {
            echo "Adding ce_change_log.basis_impact.<br />\n";
            $db->exec('ALTER TABLE `ce_change_log` ADD COLUMN `basis_impact` TEXT NULL DEFAULT NULL AFTER `basis_likelihood`');
        }
    }

    if (table_exists('ce_change_reasons')) {
        if (!field_exists_in_table('requires_basis', 'ce_change_reasons')) {
            echo "Adding ce_change_reasons.requires_basis.<br />\n";
            $db->exec('ALTER TABLE `ce_change_reasons` ADD COLUMN `requires_basis` TINYINT(1) NOT NULL DEFAULT 1 AFTER `requires_evidence`');
        }
        $db->exec("
            UPDATE ce_change_reasons SET requires_basis = 1
            WHERE code IN ('CONTROL_IMPLEMENTED', 'CONTROL_IMPROVED', 'TEST_RESULT')
        ");
        $db->exec("
            UPDATE ce_change_reasons SET requires_basis = 0
            WHERE code IN ('RISK_REASSESSMENT', 'DATA_CORRECTION')
        ");
    }

    $db->exec('DROP VIEW IF EXISTS `ce_audit_view`');
    if (table_exists('ce_change_log')) {
        echo "Recreating ce_audit_view with basis columns.<br />\n";
        $db->exec("
            CREATE VIEW `ce_audit_view` AS
            SELECT
                l.id AS log_id,
                l.risk_id,
                l.control_id,
                l.old_ce_likelihood,
                l.new_ce_likelihood,
                l.old_ce_impact,
                l.new_ce_impact,
                l.justification,
                r.label AS reason,
                COALESCE(l.evidence_url, l.evidence) AS evidence_url,
                l.basis_likelihood,
                l.basis_impact,
                l.changed_by,
                l.changed_at,
                l.status_context,
                l.change_source,
                req.approved_by,
                req.approved_at,
                (
                    SELECT snap.risk_score FROM ce_snapshot snap
                    WHERE snap.risk_id = l.risk_id
                    ORDER BY snap.snapshot_at DESC
                    LIMIT 1
                ) AS risk_score
            FROM ce_change_log l
            LEFT JOIN ce_change_requests req
                ON req.risk_id = l.risk_id
                AND req.control_id = l.control_id
                AND req.status = 'approved'
            LEFT JOIN ce_change_reasons r
                ON r.id = l.reason_id
        ");
    }

    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished CE change basis upgrade.<br />\n";
}

/**
 * 20260706-001 → 20260707-001 (Ownership lifecycle separation: current vs target mitigation owners).
 */
function upgrade_from_20260706001($db) {
    $version_to_upgrade = '20260706-001';
    $version_upgrading_to = '20260707-001';

    echo "Beginning ownership lifecycle separation upgrade from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";

    if (table_exists('mitigations') && !field_exists_in_table('current_mitigation_owner', 'mitigations')) {
        echo "Adding current_mitigation_owner / target_mitigation_owner to mitigations.<br />\n";
        $db->exec("
            ALTER TABLE `mitigations`
            ADD COLUMN `current_mitigation_owner` INT(11) NULL DEFAULT NULL
                COMMENT 'Owner accountable for current/active mitigation'
                AFTER `mitigation_owner`,
            ADD COLUMN `target_mitigation_owner` INT(11) NULL DEFAULT NULL
                COMMENT 'Owner accountable for target/planned mitigation'
                AFTER `current_mitigation_owner`
        ");
    }

    if (table_exists('mitigations') && field_exists_in_table('current_mitigation_owner', 'mitigations')) {
        echo "Backfilling current_mitigation_owner from legacy mitigation_owner.<br />\n";
        $db->exec("
            UPDATE `mitigations`
            SET `current_mitigation_owner` = CASE
                  WHEN `mitigation_owner` > 0 THEN `mitigation_owner`
                  ELSE NULL
                END
            WHERE `current_mitigation_owner` IS NULL
        ");
    }

    if (table_exists('mitigation_to_team') && !field_exists_in_table('lifecycle_stage', 'mitigation_to_team')) {
        echo "Adding lifecycle_stage to mitigation_to_team.<br />\n";
        $db->exec("
            ALTER TABLE `mitigation_to_team`
            ADD COLUMN `lifecycle_stage` ENUM('current','target') NOT NULL DEFAULT 'current'
                COMMENT 'Separates current vs target mitigation team assignment'
                AFTER `team_id`
        ");
        $db->exec("UPDATE `mitigation_to_team` SET `lifecycle_stage` = 'current'");
        try {
            $db->exec("ALTER TABLE `mitigation_to_team` DROP PRIMARY KEY");
        } catch (Exception $e) {
            // PK may already include lifecycle_stage.
        }
        try {
            $db->exec("
                ALTER TABLE `mitigation_to_team`
                ADD PRIMARY KEY (`mitigation_id`, `team_id`, `lifecycle_stage`)
            ");
        } catch (Exception $e) {
            // PK may already exist.
        }
    }

    if (table_exists('mitigations') && field_exists_in_table('current_mitigation_owner', 'mitigations')) {
        if (!index_exists_on_table('idx_current_mitigation_owner', 'mitigations')) {
            echo "Adding idx_current_mitigation_owner.<br />\n";
            $db->exec("ALTER TABLE `mitigations` ADD KEY `idx_current_mitigation_owner` (`current_mitigation_owner`)");
        }
        if (!index_exists_on_table('idx_target_mitigation_owner', 'mitigations')) {
            echo "Adding idx_target_mitigation_owner.<br />\n";
            $db->exec("ALTER TABLE `mitigations` ADD KEY `idx_target_mitigation_owner` (`target_mitigation_owner`)");
        }
    }

    if (table_exists('audit_log') && !field_exists_in_table('field_name', 'audit_log')) {
        echo "Adding structured ownership columns to audit_log.<br />\n";
        $db->exec("
            ALTER TABLE `audit_log`
            ADD COLUMN `field_name` VARCHAR(64) NULL DEFAULT NULL AFTER `log_type`,
            ADD COLUMN `old_value` VARCHAR(255) NULL DEFAULT NULL AFTER `field_name`,
            ADD COLUMN `new_value` VARCHAR(255) NULL DEFAULT NULL AFTER `old_value`,
            ADD COLUMN `lifecycle_stage` ENUM('inherent','current','target','catalog') NULL DEFAULT NULL
                AFTER `new_value`
        ");
    }

    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished ownership lifecycle separation upgrade.<br />\n";
}

/**
 * 20260707-001 → 20260708-001 (P6.8 Target CE proposal workflow — ce_proposals table).
 */
function upgrade_from_20260707001($db) {
    $version_to_upgrade = '20260707-001';
    $version_upgrading_to = '20260708-001';

    echo "Beginning P6.8 Target CE proposal workflow upgrade from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";

    if (!table_exists('ce_proposals')) {
        echo "Creating ce_proposals table.<br />\n";
        $db->exec("
            CREATE TABLE IF NOT EXISTS `ce_proposals` (
                `id` INT(11) NOT NULL AUTO_INCREMENT,
                `risk_id` INT(11) NOT NULL,
                `control_id` INT(11) NOT NULL,
                `field_name` ENUM('ce_likelihood','ce_impact') NOT NULL,
                `old_value` INT(11) NOT NULL DEFAULT 0,
                `new_value` INT(11) NOT NULL DEFAULT 0,
                `lifecycle_stage` ENUM('target') NOT NULL DEFAULT 'target',
                `reason` TEXT NOT NULL,
                `evidence` TEXT NULL DEFAULT NULL,
                `created_by` INT(11) NOT NULL DEFAULT 0,
                `approved_by` INT(11) NULL DEFAULT NULL,
                `status` ENUM('draft','submitted','approved','rejected') NOT NULL DEFAULT 'draft',
                `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                `approved_at` DATETIME NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                KEY `idx_risk_id` (`risk_id`),
                KEY `idx_status` (`status`),
                KEY `idx_created_by` (`created_by`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8
        ");
    }

    if (function_exists('get_setting') && function_exists('update_or_insert_setting')) {
        if (get_setting('ce_target_ce_proposal_workflow_enabled') === null) {
            update_or_insert_setting('ce_target_ce_proposal_workflow_enabled', '1');
        }
    }

    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished P6.8 Target CE proposal workflow upgrade.<br />\n";
}

/**
 * 20260708-001 → 20260709-001 (Reporting Admin RBAC permission).
 */
function upgrade_from_20260708001($db) {
    $version_to_upgrade = '20260708-001';
    $version_upgrading_to = '20260709-001';

    echo "Beginning Reporting Admin RBAC upgrade from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";

    $perm_key = 'reporting_admin_access';
    $stmt = $db->prepare("SELECT id FROM permissions WHERE `key` = ? LIMIT 1");
    $stmt->execute([$perm_key]);
    $perm_id = $stmt->fetchColumn();

    if (!$perm_id) {
        echo "Adding {$perm_key} permission.<br />\n";
        $stmt = $db->prepare(
            "INSERT INTO permissions (`key`, `name`, `description`, `order`)
             VALUES (?, 'Allow access to Reporting Admin', 'Grants access to the Reporting Admin menu and all organization-wide reporting pages.', 90)"
        );
        $stmt->execute([$perm_key]);
        $perm_id = (int) $db->lastInsertId();

        $group_stmt = $db->prepare("SELECT id FROM permission_groups WHERE name = 'Risk Management' LIMIT 1");
        $group_stmt->execute();
        $group_id = (int) $group_stmt->fetchColumn();
        if ($group_id > 0) {
            $link = $db->prepare(
                'INSERT IGNORE INTO permission_to_permission_group (permission_id, permission_group_id) VALUES (?, ?)'
            );
            $link->execute([$perm_id, $group_id]);
            echo "Linked {$perm_key} to Risk Management permission group.<br />\n";
        }
    } else {
        $perm_id = (int) $perm_id;
    }

    if ($perm_id > 0 && table_exists('roles') && table_exists('role_permissions')) {
        $role_slugs = ['RISK_TEAM', 'BR_RISK_TEAM', 'GLOBAL_ADMIN'];
        $grant = $db->prepare(
            'INSERT IGNORE INTO role_permissions (role_id, permission_id)
             SELECT r.id, :pid FROM roles r WHERE r.slug = :slug LIMIT 1'
        );
        foreach ($role_slugs as $slug) {
            $grant->execute([':pid' => $perm_id, ':slug' => $slug]);
            if ($grant->rowCount() > 0) {
                echo "Granted {$perm_key} to role {$slug}.<br />\n";
            }
        }
    }

    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished Reporting Admin RBAC upgrade.<br />\n";
}

/**
 * 20260709-001 → 20260710-001 (P6.x centralized risk color palette).
 */
function upgrade_from_20260709001($db) {
    $version_to_upgrade = '20260709-001';
    $version_upgrading_to = '20260710-001';

    echo "Beginning P6.x risk color palette upgrade from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";

    require_once realpath(__DIR__ . '/risk_color_config.php');

    if (table_exists('risk_levels') && field_exists_in_table('color', 'risk_levels')) {
        echo "Syncing risk_levels colors from centralized palette.<br />\n";
        risk_color_sync_database($db);
    }

    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished P6.x risk color palette upgrade.<br />\n";
}

/**
 * 20260710-001 → 20260711-001 (risk lifecycle_stage business model).
 */
function upgrade_from_20260710001($db) {
    $version_to_upgrade = '20260710-001';
    $version_upgrading_to = '20260711-001';

    echo "Beginning risk lifecycle_stage upgrade from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";

    require_once realpath(__DIR__ . '/risk_lifecycle.php');

    if (table_exists('risks') && !field_exists_in_table('lifecycle_stage', 'risks')) {
        echo "Adding lifecycle_stage column to risks.<br />\n";
        $db->exec("ALTER TABLE `risks` ADD COLUMN `lifecycle_stage` VARCHAR(50) NULL DEFAULT NULL");
    }

    if (table_exists('risks')) {
        echo "Backfilling lifecycle_stage from status.<br />\n";
        $db->exec("
            UPDATE `risks` SET `lifecycle_stage` =
                CASE
                    WHEN `status` IN ('New','Imported') THEN 'draft'
                    WHEN `status` = 'Untreated' THEN 'draft'
                    WHEN `status` = 'Mgmt Reviewed' THEN 'approved'
                    WHEN `status` = 'Mitigation Planned' THEN 'active'
                    WHEN `status` = 'Treated' THEN 'treated'
                    WHEN `status` = 'Closed' THEN 'closed'
                    WHEN `status` = 'Reopened' THEN 'reopened'
                    ELSE 'draft'
                END
        ");
    }

    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished risk lifecycle_stage upgrade.<br />\n";
}

/**
 * 20260711-001 → 20260712-001 (risk approval workflow layer).
 */
function upgrade_from_20260711001($db) {
    $version_to_upgrade = '20260711-001';
    $version_upgrading_to = '20260712-001';

    echo "Beginning risk approval workflow upgrade from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";

    if (table_exists('risks') && !field_exists_in_table('approval_status', 'risks')) {
        echo "Adding approval columns to risks.<br />\n";
        $db->exec("ALTER TABLE `risks` ADD COLUMN `approval_status` VARCHAR(50) NULL DEFAULT 'draft'");
        $db->exec("ALTER TABLE `risks` ADD COLUMN `approval_level` TINYINT UNSIGNED NOT NULL DEFAULT 0");
        $db->exec("ALTER TABLE `risks` ADD COLUMN `approved_by` INT UNSIGNED NULL DEFAULT NULL");
        $db->exec("ALTER TABLE `risks` ADD COLUMN `approved_at` DATETIME NULL DEFAULT NULL");
    }

    if (!table_exists('risk_approval_history')) {
        echo "Creating risk_approval_history table.<br />\n";
        $db->exec("
            CREATE TABLE `risk_approval_history` (
                `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                `risk_id` INT UNSIGNED NOT NULL,
                `action` VARCHAR(50) NOT NULL,
                `approval_level` TINYINT UNSIGNED NOT NULL DEFAULT 0,
                `from_approval_status` VARCHAR(50) NULL,
                `to_approval_status` VARCHAR(50) NULL,
                `from_status` VARCHAR(50) NULL,
                `to_status` VARCHAR(50) NULL,
                `actor_user_id` INT UNSIGNED NOT NULL,
                `comments` TEXT NULL,
                `created_at` DATETIME NOT NULL,
                PRIMARY KEY (`id`),
                KEY `idx_risk_approval_history_risk_id` (`risk_id`),
                KEY `idx_risk_approval_history_created_at` (`created_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
    }

    if (table_exists('risks') && field_exists_in_table('approval_status', 'risks')) {
        echo "Initializing approval_status for existing risks.<br />\n";
        $db->exec("UPDATE `risks` SET `approval_status` = 'draft', `approval_level` = 0 WHERE `approval_status` IS NULL OR `approval_status` = ''");
    }

    require_once realpath(__DIR__ . '/risk_approval.php');
    if (function_exists('risk_approval_backfill_lifecycle')) {
        echo "Recomputing lifecycle_stage from approval + status.<br />\n";
        risk_approval_backfill_lifecycle($db);
    }

    if (function_exists('get_setting') && function_exists('update_or_insert_setting')) {
        $flag = get_setting('risk_approval_max_level', '__missing__');
        if ($flag === '__missing__') {
            update_or_insert_setting('risk_approval_max_level', '2');
        }
    }

    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished risk approval workflow upgrade.<br />\n";
}

/**
 * 20260712-001 → 20260713-001 (dynamic approval rule engine).
 */
function upgrade_from_20260712001($db) {
    $version_to_upgrade = '20260712-001';
    $version_upgrading_to = '20260713-001';

    echo "Beginning approval rule engine upgrade from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";

    if (!table_exists('approval_rules')) {
        echo "Creating approval_rules table.<br />\n";
        $db->exec("
            CREATE TABLE `approval_rules` (
                `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                `name` VARCHAR(255) NOT NULL,
                `min_risk_score` DECIMAL(10,2) NULL DEFAULT NULL,
                `max_risk_score` DECIMAL(10,2) NULL DEFAULT NULL,
                `risk_category` INT UNSIGNED NULL DEFAULT NULL,
                `team_id` INT UNSIGNED NULL DEFAULT NULL,
                `asset_id` INT UNSIGNED NULL DEFAULT NULL,
                `required_levels` TINYINT UNSIGNED NOT NULL DEFAULT 1,
                `approver_level_1_role` VARCHAR(100) NOT NULL,
                `approver_level_2_role` VARCHAR(100) NULL DEFAULT NULL,
                `approver_level_3_role` VARCHAR(100) NULL DEFAULT NULL,
                `priority` INT NOT NULL DEFAULT 0,
                `condition_json` TEXT NULL,
                `is_active` TINYINT(1) NOT NULL DEFAULT 1,
                `created_at` DATETIME NOT NULL,
                `updated_at` DATETIME NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                KEY `idx_approval_rules_active_priority` (`is_active`, `priority`),
                KEY `idx_approval_rules_team` (`team_id`),
                KEY `idx_approval_rules_category` (`risk_category`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
    }

    if (!table_exists('risk_approvals')) {
        echo "Creating risk_approvals table.<br />\n";
        $db->exec("
            CREATE TABLE `risk_approvals` (
                `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                `risk_id` INT UNSIGNED NOT NULL,
                `rule_id` INT UNSIGNED NULL DEFAULT NULL,
                `approver_id` INT UNSIGNED NOT NULL,
                `level` TINYINT UNSIGNED NOT NULL,
                `status` VARCHAR(20) NOT NULL DEFAULT 'waiting',
                `acted_at` DATETIME NULL DEFAULT NULL,
                `comments` TEXT NULL,
                `created_at` DATETIME NOT NULL,
                PRIMARY KEY (`id`),
                KEY `idx_risk_approvals_risk_level` (`risk_id`, `level`, `status`),
                KEY `idx_risk_approvals_approver` (`approver_id`, `status`),
                UNIQUE KEY `uq_risk_approvals_risk_level_approver` (`risk_id`, `level`, `approver_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
    }

    if (!table_exists('approval_rule_logs')) {
        echo "Creating approval_rule_logs table.<br />\n";
        $db->exec("
            CREATE TABLE `approval_rule_logs` (
                `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                `risk_id` INT UNSIGNED NOT NULL,
                `rule_id` INT UNSIGNED NULL DEFAULT NULL,
                `matched_conditions` TEXT NULL,
                `created_at` DATETIME NOT NULL,
                PRIMARY KEY (`id`),
                KEY `idx_approval_rule_logs_risk` (`risk_id`),
                KEY `idx_approval_rule_logs_created` (`created_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
    }

    require_once realpath(__DIR__ . '/approval_rule_engine.php');
    if (function_exists('approval_rule_seed_defaults')) {
        echo "Seeding sample approval rules.<br />\n";
        approval_rule_seed_defaults($db);
    }

    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished approval rule engine upgrade.<br />\n";
}

/**
 * 20260713-001 → 20260714-001 (approval rules → business roles).
 */
function upgrade_from_20260713001($db) {
    $version_to_upgrade = '20260713-001';
    $version_upgrading_to = '20260714-001';

    echo "Beginning approval rule business roles upgrade from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";

    if (!table_exists('approval_rule_levels')) {
        echo "Creating approval_rule_levels table.<br />\n";
        $db->exec("
            CREATE TABLE `approval_rule_levels` (
                `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                `rule_id` INT UNSIGNED NOT NULL,
                `level` TINYINT UNSIGNED NOT NULL,
                `business_role_id` INT UNSIGNED NOT NULL,
                `created_at` DATETIME NOT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uq_approval_rule_levels_rule_level` (`rule_id`, `level`),
                KEY `idx_approval_rule_levels_role` (`business_role_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
    }

    if (table_exists('risk_approvals') && !field_exists_in_table('business_role_id', 'risk_approvals')) {
        echo "Adding business_role_id to risk_approvals.<br />\n";
        $db->exec('ALTER TABLE `risk_approvals` ADD COLUMN `business_role_id` INT UNSIGNED NULL DEFAULT NULL AFTER `rule_id`');
    }

    require_once realpath(__DIR__ . '/approval_rule_engine.php');

    if (table_exists('approval_rules') && approval_rule_levels_table_ready()) {
        $legacy_columns = ['approver_level_1_role', 'approver_level_2_role', 'approver_level_3_role'];
        $existing_columns = $db->query('SHOW COLUMNS FROM `approval_rules`')->fetchAll(PDO::FETCH_COLUMN) ?: [];
        $has_legacy = (bool) array_intersect($legacy_columns, $existing_columns);
        if ($has_legacy) {
            echo "Migrating legacy approver role strings to approval_rule_levels.<br />\n";
            $rules = $db->query('SELECT * FROM approval_rules')->fetchAll(PDO::FETCH_ASSOC) ?: [];
            $now = date('Y-m-d H:i:s');
            $insert = $db->prepare(
                'INSERT IGNORE INTO approval_rule_levels (rule_id, level, business_role_id, created_at)
                 VALUES (:rule_id, :level, :business_role_id, :created_at)'
            );

            foreach ($rules as $rule) {
                $rule_id = (int)$rule['id'];
                for ($lvl = 1; $lvl <= 3; $lvl++) {
                    $col = 'approver_level_' . $lvl . '_role';
                    if (!isset($rule[$col]) || trim((string)$rule[$col]) === '') {
                        continue;
                    }
                    $role_id = approval_business_role_id_by_name((string)$rule[$col]);
                    if ($role_id <= 0) {
                        continue;
                    }
                    $insert->bindValue(':rule_id', $rule_id, PDO::PARAM_INT);
                    $insert->bindValue(':level', $lvl, PDO::PARAM_INT);
                    $insert->bindValue(':business_role_id', $role_id, PDO::PARAM_INT);
                    $insert->bindValue(':created_at', $now, PDO::PARAM_STR);
                    $insert->execute();
                }
            }

            foreach ($legacy_columns as $col) {
                if (in_array($col, $existing_columns, true)) {
                    echo "Dropping legacy column {$col}.<br />\n";
                    $db->exec("ALTER TABLE `approval_rules` DROP COLUMN `{$col}`");
                }
            }
        }
    }

    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished approval rule business roles upgrade.<br />\n";
}

/**
 * 20260714-001 → 20260715-001 (drop legacy approver_level_* columns missed by prior upgrade).
 */
function upgrade_from_20260714001($db) {
    $version_to_upgrade = '20260714-001';
    $version_upgrading_to = '20260715-001';

    echo "Beginning approval rules legacy column cleanup from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";

    if (table_exists('approval_rules')) {
        require_once realpath(__DIR__ . '/approval_rule_engine.php');

        $legacy_columns = ['approver_level_1_role', 'approver_level_2_role', 'approver_level_3_role'];
        $existing_columns = $db->query('SHOW COLUMNS FROM `approval_rules`')->fetchAll(PDO::FETCH_COLUMN) ?: [];
        $has_legacy = (bool) array_intersect($legacy_columns, $existing_columns);

        if ($has_legacy && approval_rule_levels_table_ready()) {
            echo "Migrating any remaining legacy approver role strings to approval_rule_levels.<br />\n";
            $rules = $db->query('SELECT * FROM approval_rules')->fetchAll(PDO::FETCH_ASSOC) ?: [];
            $now = date('Y-m-d H:i:s');
            $insert = $db->prepare(
                'INSERT IGNORE INTO approval_rule_levels (rule_id, level, business_role_id, created_at)
                 VALUES (:rule_id, :level, :business_role_id, :created_at)'
            );

            foreach ($rules as $rule) {
                $rule_id = (int)$rule['id'];
                for ($lvl = 1; $lvl <= 3; $lvl++) {
                    $col = 'approver_level_' . $lvl . '_role';
                    if (!isset($rule[$col]) || trim((string)$rule[$col]) === '') {
                        continue;
                    }
                    $role_id = approval_business_role_id_by_name((string)$rule[$col]);
                    if ($role_id <= 0) {
                        continue;
                    }
                    $insert->bindValue(':rule_id', $rule_id, PDO::PARAM_INT);
                    $insert->bindValue(':level', $lvl, PDO::PARAM_INT);
                    $insert->bindValue(':business_role_id', $role_id, PDO::PARAM_INT);
                    $insert->bindValue(':created_at', $now, PDO::PARAM_STR);
                    $insert->execute();
                }
            }
        }

        foreach ($legacy_columns as $col) {
            $existing_columns = $db->query('SHOW COLUMNS FROM `approval_rules`')->fetchAll(PDO::FETCH_COLUMN) ?: [];
            if (in_array($col, $existing_columns, true)) {
                echo "Dropping legacy column {$col}.<br />\n";
                $db->exec("ALTER TABLE `approval_rules` DROP COLUMN `{$col}`");
            }
        }
    }

    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished approval rules legacy column cleanup.<br />\n";
}

/**
 * 20260715-001 → 20260716-001 (team leader assignments for approval resolution).
 */
function upgrade_from_20260715001($db) {
    $version_to_upgrade = '20260715-001';
    $version_upgrading_to = '20260716-001';

    echo "Beginning approval team leader assignments upgrade from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";

    if (!table_exists('user_business_role_team_assignments')) {
        echo "Creating user_business_role_team_assignments table.<br />\n";
        $db->exec("
            CREATE TABLE `user_business_role_team_assignments` (
                `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                `user_id` INT UNSIGNED NOT NULL,
                `business_role_id` INT UNSIGNED NOT NULL,
                `team_id` INT UNSIGNED NOT NULL,
                `position` VARCHAR(20) NOT NULL DEFAULT 'member',
                `created_at` DATETIME NOT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uq_ubr_team_user_role` (`user_id`, `business_role_id`, `team_id`),
                KEY `idx_ubr_team_role_position` (`business_role_id`, `team_id`, `position`),
                KEY `idx_ubr_team_team` (`team_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
    }

    require_once realpath(__DIR__ . '/approval_rule_engine.php');

    $risk_team_role_id = approval_business_role_id_by_name('RISK_TEAM');
    if ($risk_team_role_id > 0 && table_exists('role_scopes') && table_exists('roles')) {
        if (!function_exists('rbac_scope_team_lead_slug_sql_in')) {
            require_once realpath(__DIR__ . '/rbac_scope.php');
        }
        $team_lead_slugs = rbac_scope_team_lead_slug_sql_in();
        echo "Seeding RISK_TEAM leaders from role_scopes TEAM_LEAD.<br />\n";
        $stmt = $db->query("
            SELECT DISTINCT rs.user_id, rs.team_id
            FROM role_scopes rs
            INNER JOIN roles r ON r.id = rs.role_id
            WHERE rs.scope_type = 'TEAM'
              AND rs.team_id IS NOT NULL
              AND rs.team_id > 0
              AND rs.user_id IS NOT NULL
              AND rs.user_id > 0
              AND r.slug IN ({$team_lead_slugs})
        ");
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $now = date('Y-m-d H:i:s');
        $insert = $db->prepare(
            'INSERT IGNORE INTO user_business_role_team_assignments
                (user_id, business_role_id, team_id, position, created_at)
             VALUES (:user_id, :business_role_id, :team_id, :position, :created_at)'
        );
        foreach ($rows as $row) {
            $insert->bindValue(':user_id', (int)$row['user_id'], PDO::PARAM_INT);
            $insert->bindValue(':business_role_id', $risk_team_role_id, PDO::PARAM_INT);
            $insert->bindValue(':team_id', (int)$row['team_id'], PDO::PARAM_INT);
            $insert->bindValue(':position', 'leader', PDO::PARAM_STR);
            $insert->bindValue(':created_at', $now, PDO::PARAM_STR);
            $insert->execute();
        }
    }

    if ($risk_team_role_id > 0 && field_exists_in_table('team_leader_user_id', 'team')) {
        echo "Seeding RISK_TEAM leaders from team.team_leader_user_id.<br />\n";
        $stmt = $db->query(
            'SELECT value AS team_id, team_leader_user_id AS user_id
             FROM team
             WHERE team_leader_user_id IS NOT NULL AND team_leader_user_id > 0'
        );
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $now = date('Y-m-d H:i:s');
        $insert = $db->prepare(
            'INSERT IGNORE INTO user_business_role_team_assignments
                (user_id, business_role_id, team_id, position, created_at)
             VALUES (:user_id, :business_role_id, :team_id, :position, :created_at)'
        );
        foreach ($rows as $row) {
            $insert->bindValue(':user_id', (int)$row['user_id'], PDO::PARAM_INT);
            $insert->bindValue(':business_role_id', $risk_team_role_id, PDO::PARAM_INT);
            $insert->bindValue(':team_id', (int)$row['team_id'], PDO::PARAM_INT);
            $insert->bindValue(':position', 'leader', PDO::PARAM_STR);
            $insert->bindValue(':created_at', $now, PDO::PARAM_STR);
            $insert->execute();
        }
    }

    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished approval team leader assignments upgrade.<br />\n";
}

/**
 * 20260716-001 → 20260717-001 (approval_status ENUM + pending-on-create).
 */
function upgrade_from_20260716001($db) {
    $version_to_upgrade = '20260716-001';
    $version_upgrading_to = '20260717-001';

    echo "Beginning approval_status ENUM upgrade from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";

    if (table_exists('risks')) {
        if (!field_exists_in_table('approval_status', 'risks')) {
            echo "Adding approval_status ENUM column.<br />\n";
            $db->exec(
                "ALTER TABLE `risks` ADD COLUMN `approval_status`
                    ENUM('PENDING','APPROVED','REJECTED') NOT NULL DEFAULT 'PENDING'"
            );
        } else {
            echo "Normalizing legacy approval_status values.<br />\n";
            $db->exec("UPDATE `risks` SET `approval_status` = 'PENDING' WHERE `approval_status` IS NULL OR TRIM(`approval_status`) = ''");
            $db->exec("UPDATE `risks` SET `approval_status` = 'PENDING' WHERE LOWER(TRIM(`approval_status`)) IN ('draft', 'pending')");
            $db->exec("UPDATE `risks` SET `approval_status` = 'APPROVED' WHERE LOWER(TRIM(`approval_status`)) = 'approved'");
            $db->exec("UPDATE `risks` SET `approval_status` = 'REJECTED' WHERE LOWER(TRIM(`approval_status`)) = 'rejected'");
            echo "Converting approval_status to ENUM('PENDING','APPROVED','REJECTED').<br />\n";
            $db->exec(
                "ALTER TABLE `risks` MODIFY COLUMN `approval_status`
                    ENUM('PENDING','APPROVED','REJECTED') NOT NULL DEFAULT 'PENDING'"
            );
        }

        if (!field_exists_in_table('approval_level', 'risks')) {
            $db->exec("ALTER TABLE `risks` ADD COLUMN `approval_level` TINYINT UNSIGNED NOT NULL DEFAULT 1");
        } else {
            $db->exec("UPDATE `risks` SET `approval_level` = 1 WHERE `approval_status` = 'PENDING' AND (`approval_level` IS NULL OR `approval_level` < 1)");
        }

        echo "Backfilling risk_to_team from risks.team_id.<br />\n";
        $db->exec(
            "INSERT IGNORE INTO risk_to_team (risk_id, team_id)
             SELECT r.id, r.team_id
             FROM risks r
             WHERE r.team_id IS NOT NULL AND r.team_id > 0
               AND NOT EXISTS (
                   SELECT 1 FROM risk_to_team rtt
                   WHERE rtt.risk_id = r.id AND rtt.team_id = r.team_id
               )"
        );

        echo "Setting lifecycle status=new for pending risks still at legacy New/Untreated.<br />\n";
        $db->exec(
            "UPDATE `risks` SET `status` = 'new'
             WHERE `approval_status` = 'PENDING'
               AND LOWER(TRIM(`status`)) IN ('new', 'untreated', 'imported')"
        );
    }

    require_once realpath(__DIR__ . '/risk_approval.php');
    if (function_exists('risk_approval_backfill_lifecycle')) {
        echo "Recomputing lifecycle_stage from approval_status + status.<br />\n";
        risk_approval_backfill_lifecycle($db);
    }

    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished approval_status ENUM upgrade.<br />\n";
}

/**
 * 20260717-001 → 20260718-001 (approval workflow engine: instances, steps, SLA, logs).
 */
function upgrade_from_20260717001($db) {
    $version_to_upgrade = '20260717-001';
    $version_upgrading_to = '20260718-001';

    echo "Beginning approval workflow engine upgrade from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";

    if (table_exists('risks')) {
        if (!field_exists_in_table('approval_required', 'risks')) {
            echo "Adding risks.approval_required.<br />\n";
            $db->exec("ALTER TABLE `risks` ADD COLUMN `approval_required` TINYINT(1) NOT NULL DEFAULT 1");
        }
        if (!field_exists_in_table('last_approval_at', 'risks')) {
            echo "Adding risks.last_approval_at.<br />\n";
            $db->exec("ALTER TABLE `risks` ADD COLUMN `last_approval_at` DATETIME NULL DEFAULT NULL");
        }
        echo "Expanding approval_status to VARCHAR(20) for ESCALATED support.<br />\n";
        $db->exec(
            "ALTER TABLE `risks` MODIFY COLUMN `approval_status`
                VARCHAR(20) NOT NULL DEFAULT 'PENDING'"
        );
    }

    if (!table_exists('approval_instances')) {
        echo "Creating approval_instances table.<br />\n";
        $db->exec(
            "CREATE TABLE `approval_instances` (
                `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                `risk_id` INT UNSIGNED NOT NULL,
                `version` INT UNSIGNED NOT NULL DEFAULT 1,
                `status` VARCHAR(20) NOT NULL DEFAULT 'PENDING',
                `created_at` DATETIME NOT NULL,
                `completed_at` DATETIME NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                KEY `idx_approval_instances_risk` (`risk_id`),
                KEY `idx_approval_instances_risk_status` (`risk_id`, `status`),
                KEY `idx_approval_instances_version` (`risk_id`, `version`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
        );
    }

    if (!table_exists('approval_steps')) {
        echo "Creating approval_steps table.<br />\n";
        $db->exec(
            "CREATE TABLE `approval_steps` (
                `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                `approval_instance_id` INT UNSIGNED NOT NULL,
                `approver_user_id` INT UNSIGNED NOT NULL,
                `step_order` TINYINT UNSIGNED NOT NULL DEFAULT 1,
                `status` VARCHAR(20) NOT NULL DEFAULT 'PENDING',
                `due_date` DATETIME NULL DEFAULT NULL,
                `approved_at` DATETIME NULL DEFAULT NULL,
                `escalated_to` INT UNSIGNED NULL DEFAULT NULL,
                `escalation_level` TINYINT UNSIGNED NOT NULL DEFAULT 0,
                `comments` TEXT NULL,
                `created_at` DATETIME NOT NULL,
                PRIMARY KEY (`id`),
                KEY `idx_approval_steps_instance` (`approval_instance_id`),
                KEY `idx_approval_steps_approver_status` (`approver_user_id`, `status`),
                KEY `idx_approval_steps_due` (`status`, `due_date`),
                CONSTRAINT `fk_approval_steps_instance`
                    FOREIGN KEY (`approval_instance_id`) REFERENCES `approval_instances` (`id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
        );
    }

    if (!table_exists('approval_logs')) {
        echo "Creating approval_logs table.<br />\n";
        $db->exec(
            "CREATE TABLE `approval_logs` (
                `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                `risk_id` INT UNSIGNED NOT NULL,
                `approval_instance_id` INT UNSIGNED NULL DEFAULT NULL,
                `approval_step_id` INT UNSIGNED NULL DEFAULT NULL,
                `action` VARCHAR(30) NOT NULL,
                `user_id` INT UNSIGNED NOT NULL,
                `comment` TEXT NULL,
                `created_at` DATETIME NOT NULL,
                PRIMARY KEY (`id`),
                KEY `idx_approval_logs_risk` (`risk_id`),
                KEY `idx_approval_logs_created` (`created_at`),
                KEY `idx_approval_logs_action` (`action`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
        );
    }

    if (function_exists('update_or_insert_setting')) {
        update_or_insert_setting('risk_approval_sla_days', '3');
        update_or_insert_setting('risk_approval_due_soon_hours', '24');
    }

    require_once realpath(__DIR__ . '/approval_workflow_engine.php');
    if (function_exists('approval_workflow_backfill_from_legacy')) {
        echo "Backfilling approval instances from legacy pending risks.<br />\n";
        approval_workflow_backfill_from_legacy($db);
    }

    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished approval workflow engine upgrade.<br />\n";
}

/**
 * 20260718-001 → 20260719-001 (RISK_TEAM leader-only approver resolution — strict).
 */
function upgrade_from_20260718001($db) {
    $version_to_upgrade = '20260718-001';
    $version_upgrading_to = '20260719-001';

    echo "Beginning RISK_TEAM leader-only approval upgrade from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";

    require_once realpath(__DIR__ . '/approval_rule_engine.php');

    if (!table_exists('user_business_role_team_assignments')) {
        echo "Creating user_business_role_team_assignments table.<br />\n";
        $db->exec("
            CREATE TABLE `user_business_role_team_assignments` (
                `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                `user_id` INT UNSIGNED NOT NULL,
                `business_role_id` INT UNSIGNED NOT NULL,
                `team_id` INT UNSIGNED NOT NULL,
                `position` VARCHAR(20) NOT NULL DEFAULT 'member',
                `created_at` DATETIME NOT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uq_ubr_team_user_role` (`user_id`, `business_role_id`, `team_id`),
                KEY `idx_ubr_team_role_position` (`business_role_id`, `team_id`, `position`),
                KEY `idx_ubr_team_team` (`team_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
    }

    echo "Re-seeding RISK_TEAM team leader assignments.<br />\n";
    approval_rule_reseed_risk_team_leaders($db);

    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished RISK_TEAM leader-only approval upgrade.<br />\n";
}

/**
 * 20260719-001 → 20260720-001 (per-risk imported calculation mode).
 */
function upgrade_from_20260719001($db) {
    $version_to_upgrade = '20260719-001';
    $version_upgrading_to = '20260720-001';

    echo "Beginning imported risk calculation mode upgrade from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";

    if (!field_exists_in_table('risk_calculation_mode', 'risks')) {
        echo "Adding risk import mode columns to risks.<br />\n";
        $db->exec("
            ALTER TABLE `risks`
            ADD COLUMN `risk_calculation_mode` ENUM('IMPORTED','CONTROL_BASED') NOT NULL DEFAULT 'CONTROL_BASED' AFTER `risk_code`,
            ADD COLUMN `ce_source` ENUM('MANUAL_IMPORT','CONTROL') NOT NULL DEFAULT 'CONTROL' AFTER `risk_calculation_mode`,
            ADD COLUMN `target_ce_source` ENUM('MANUAL_IMPORT','CONTROL') NOT NULL DEFAULT 'CONTROL' AFTER `ce_source`,
            ADD COLUMN `import_batch_id` VARCHAR(64) NULL DEFAULT NULL AFTER `target_ce_source`,
            ADD COLUMN `import_note` TEXT NULL DEFAULT NULL AFTER `import_batch_id`
        ");
        $db->exec("ALTER TABLE `risks` ADD INDEX `idx_risks_import_batch` (`import_batch_id`)");
        $db->exec("ALTER TABLE `risks` ADD INDEX `idx_risks_calc_mode` (`risk_calculation_mode`)");
    }

    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished imported risk calculation mode upgrade.<br />\n";
}

/**
 * 20260720-001 → 20260721-001 (dual risk mode schema: risk_mode, te_source, external_id).
 */
function upgrade_from_20260720001($db) {
    $version_to_upgrade = '20260720-001';
    $version_upgrading_to = '20260721-001';

    echo "Beginning dual risk mode schema upgrade from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";

    if (field_exists_in_table('risk_calculation_mode', 'risks') && !field_exists_in_table('risk_mode', 'risks')) {
        echo "Migrating risk_calculation_mode → risk_mode.<br />\n";
        $db->exec("
            ALTER TABLE `risks`
            ADD COLUMN `risk_mode` ENUM('CONTROL_BASED','RISK_BASED') NOT NULL DEFAULT 'CONTROL_BASED' AFTER `risk_code`
        ");
        $db->exec("
            UPDATE `risks`
            SET `risk_mode` = IF(`risk_calculation_mode` = 'IMPORTED', 'RISK_BASED', 'CONTROL_BASED')
        ");
        $db->exec("ALTER TABLE `risks` DROP COLUMN `risk_calculation_mode`");
        if (function_exists('index_exists_on_table') && index_exists_on_table('idx_risks_calc_mode', 'risks')) {
            $db->exec("ALTER TABLE `risks` DROP INDEX `idx_risks_calc_mode`");
        }
    } elseif (!field_exists_in_table('risk_mode', 'risks')) {
        echo "Adding risk_mode column.<br />\n";
        $db->exec("
            ALTER TABLE `risks`
            ADD COLUMN `risk_mode` ENUM('CONTROL_BASED','RISK_BASED') NOT NULL DEFAULT 'CONTROL_BASED' AFTER `risk_code`
        ");
    }

    if (!index_exists_on_table('idx_risks_risk_mode', 'risks')) {
        $db->exec("ALTER TABLE `risks` ADD INDEX `idx_risks_risk_mode` (`risk_mode`)");
    }

    if (field_exists_in_table('ce_source', 'risks')) {
        echo "Normalizing ce_source enum values.<br />\n";
        $db->exec("
            ALTER TABLE `risks`
            MODIFY COLUMN `ce_source` ENUM('MANUAL_IMPORT','CONTROL','IMPORTED') NOT NULL DEFAULT 'CONTROL'
        ");
        $db->exec("UPDATE `risks` SET `ce_source` = 'IMPORTED' WHERE `ce_source` = 'MANUAL_IMPORT'");
        $db->exec("
            ALTER TABLE `risks`
            MODIFY COLUMN `ce_source` ENUM('CONTROL','IMPORTED') NOT NULL DEFAULT 'CONTROL'
        ");
    } else {
        $db->exec("
            ALTER TABLE `risks`
            ADD COLUMN `ce_source` ENUM('CONTROL','IMPORTED') NOT NULL DEFAULT 'CONTROL' AFTER `risk_mode`
        ");
    }

    if (field_exists_in_table('target_ce_source', 'risks') && !field_exists_in_table('te_source', 'risks')) {
        echo "Migrating target_ce_source → te_source.<br />\n";
        $db->exec("
            ALTER TABLE `risks`
            MODIFY COLUMN `target_ce_source` ENUM('MANUAL_IMPORT','CONTROL','IMPORTED') NOT NULL DEFAULT 'CONTROL'
        ");
        $db->exec("UPDATE `risks` SET `target_ce_source` = 'IMPORTED' WHERE `target_ce_source` = 'MANUAL_IMPORT'");
        $db->exec("
            ALTER TABLE `risks`
            CHANGE COLUMN `target_ce_source` `te_source` ENUM('CONTROL','IMPORTED') NOT NULL DEFAULT 'CONTROL'
        ");
    } elseif (!field_exists_in_table('te_source', 'risks')) {
        $db->exec("
            ALTER TABLE `risks`
            ADD COLUMN `te_source` ENUM('CONTROL','IMPORTED') NOT NULL DEFAULT 'CONTROL' AFTER `ce_source`
        ");
    }

    if (!field_exists_in_table('import_batch_id', 'risks')) {
        $db->exec("ALTER TABLE `risks` ADD COLUMN `import_batch_id` VARCHAR(64) NULL DEFAULT NULL AFTER `te_source`");
    }
    if (!field_exists_in_table('import_note', 'risks')) {
        $db->exec("ALTER TABLE `risks` ADD COLUMN `import_note` TEXT NULL DEFAULT NULL AFTER `import_batch_id`");
    }
    if (!index_exists_on_table('idx_risks_import_batch', 'risks')) {
        $db->exec("ALTER TABLE `risks` ADD INDEX `idx_risks_import_batch` (`import_batch_id`)");
    }

    if (!field_exists_in_table('is_migrated', 'risks')) {
        echo "Adding is_migrated flag.<br />\n";
        $db->exec("ALTER TABLE `risks` ADD COLUMN `is_migrated` TINYINT(1) NOT NULL DEFAULT 0 AFTER `import_note`");
    }

    if (!field_exists_in_table('external_id', 'risks')) {
        echo "Adding external_id for re-import sync.<br />\n";
        $db->exec("ALTER TABLE `risks` ADD COLUMN `external_id` VARCHAR(100) NULL DEFAULT NULL AFTER `reference_id`");
        $db->exec("ALTER TABLE `risks` ADD INDEX `idx_risks_external_id` (`external_id`)");
        $db->exec("
            UPDATE `risks`
            SET `external_id` = NULLIF(TRIM(`reference_id`), '')
            WHERE `external_id` IS NULL AND `reference_id` IS NOT NULL AND TRIM(`reference_id`) != ''
        ");
    }

    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished dual risk mode schema upgrade.<br />\n";
}

/**
 * 20260721-001 → 20260722-001 (per-risk calculation_method: CE_BASED vs LI_BASED).
 */
function upgrade_from_20260721001($db) {
    $version_to_upgrade = '20260721-001';
    $version_upgrading_to = '20260722-001';

    echo "Beginning calculation_method upgrade from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";

    $added_calculation_method = false;
    if (!field_exists_in_table('calculation_method', 'risks')) {
        echo "Adding risks.calculation_method.<br />\n";
        // ENUM default is first value when not specified; keep CE_BASED as default.
        $db->exec("
            ALTER TABLE `risks`
            ADD COLUMN `calculation_method` ENUM('CE_BASED','LI_BASED') NOT NULL AFTER `risk_mode`
        ");
        $added_calculation_method = true;
    }

    if (($added_calculation_method || field_exists_in_table('calculation_method', 'risks'))
        && field_exists_in_table('risk_mode', 'risks')) {
        echo "Backfilling risks.calculation_method from risks.risk_mode.<br />\n";
        $db->exec("
            UPDATE `risks`
            SET `calculation_method` = CASE
                WHEN `risk_mode` = 'RISK_BASED' THEN 'LI_BASED'
                ELSE 'CE_BASED'
            END
        ");
        // Safety guard: never allow RISK_BASED + CE_BASED.
        $db->exec("
            UPDATE `risks`
            SET `calculation_method` = 'LI_BASED'
            WHERE `risk_mode` = 'RISK_BASED' AND `calculation_method` != 'LI_BASED'
        ");
    }

    if (!index_exists_on_table('idx_risks_calculation_method', 'risks')) {
        echo "Adding index idx_risks_calculation_method.<br />\n";
        $db->exec("ALTER TABLE `risks` ADD INDEX `idx_risks_calculation_method` (`calculation_method`)");
    }

    if (field_exists_in_table('calculation_method', 'risks')
        && field_exists_in_table('manual_override_current', 'risk_scoring')
        && field_exists_in_table('id', 'risk_scoring')) {
        echo "Migrating legacy manual_override risks to LI_BASED calculation_method.<br />\n";
        $db->exec("
            UPDATE `risks` r
            INNER JOIN `risk_scoring` rs ON rs.id = r.id
            SET r.calculation_method = 'LI_BASED'
            WHERE r.calculation_method = 'CE_BASED'
              AND rs.manual_override_current = 1
              AND rs.current_likelihood IS NOT NULL
              AND rs.current_impact IS NOT NULL
        ");
    }

    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished calculation_method upgrade.<br />\n";
}

/**
 * 20260722-001 → 20260723-001 (risk reassessment audit log for LI_BASED current L/I updates).
 */
function upgrade_from_20260722001($db) {
    $version_to_upgrade = '20260722-001';
    $version_upgrading_to = '20260723-001';

    echo "Beginning risk reassessment upgrade from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";

    if (!table_exists('risk_reassessments')) {
        echo "Creating risk_reassessments table.<br />\n";
        $db->exec("
            CREATE TABLE IF NOT EXISTS `risk_reassessments` (
                `id` INT NOT NULL AUTO_INCREMENT,
                `risk_id` INT NOT NULL,
                `old_likelihood` INT NULL,
                `old_impact` INT NULL,
                `new_likelihood` INT NULL,
                `new_impact` INT NULL,
                `reason` TEXT NOT NULL,
                `created_by` INT NULL,
                `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                KEY `idx_risk_reassessments_risk_id` (`risk_id`),
                KEY `idx_risk_reassessments_created_at` (`created_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8
        ");
    }

    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished risk reassessment upgrade.<br />\n";
}

/**
 * 20260723-001 → 20260724-001 (canonical approval_status: DRAFT | PENDING_APPROVAL | APPROVED | REJECTED).
 */
function upgrade_from_20260723001($db) {
    $version_to_upgrade = '20260723-001';
    $version_upgrading_to = '20260724-001';

    echo "Beginning canonical approval_status upgrade from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";

    if (table_exists('risks') && field_exists_in_table('approval_status', 'risks')) {
        echo "Normalizing legacy approval_status values.<br />\n";
        $db->exec("UPDATE `risks` SET `approval_status` = 'DRAFT' WHERE LOWER(TRIM(`approval_status`)) IN ('draft', '') OR `approval_status` IS NULL");
        $db->exec("UPDATE `risks` SET `approval_status` = 'PENDING_APPROVAL' WHERE UPPER(TRIM(`approval_status`)) IN ('PENDING', 'PENDING_APPROVAL', 'ESCALATED', 'WAITING')");
        $db->exec("UPDATE `risks` SET `approval_status` = 'APPROVED' WHERE LOWER(TRIM(`approval_status`)) IN ('approved', 'done')");
        $db->exec("UPDATE `risks` SET `approval_status` = 'REJECTED' WHERE LOWER(TRIM(`approval_status`)) IN ('rejected', 'denied')");

        echo "Converting approval_status to canonical ENUM.<br />\n";
        $db->exec(
            "ALTER TABLE `risks` MODIFY COLUMN `approval_status`
                ENUM('DRAFT','PENDING_APPROVAL','APPROVED','REJECTED') NOT NULL DEFAULT 'PENDING_APPROVAL'"
        );

        $db->exec("UPDATE `risks` SET `approval_level` = 1 WHERE `approval_status` = 'PENDING_APPROVAL' AND (`approval_level` IS NULL OR `approval_level` < 1)");
    }

    require_once realpath(__DIR__ . '/risk_approval.php');
    if (function_exists('risk_approval_backfill_lifecycle')) {
        echo "Recomputing lifecycle_stage from canonical approval_status.<br />\n";
        risk_approval_backfill_lifecycle($db);
    }

    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished canonical approval_status upgrade.<br />\n";
}

/**
 * 20260724-001 → 20260725-001 (target treatment strategy + target_risk_audit_log).
 */
function upgrade_from_20260724001($db) {
    $version_to_upgrade = '20260724-001';
    $version_upgrading_to = '20260725-001';

    echo "Beginning target treatment strategy upgrade from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";

    if (table_exists('mitigations') && !field_exists_in_table('treatment_strategy', 'mitigations')) {
        echo "Adding treatment workflow columns to mitigations.<br />\n";
        $db->exec("
            ALTER TABLE `mitigations`
            ADD COLUMN `treatment_strategy` ENUM('mitigate','avoid','transfer','accept') NOT NULL DEFAULT 'mitigate'
                AFTER `planning_strategy`,
            ADD COLUMN `treatment_justification` TEXT NULL AFTER `treatment_strategy`,
            ADD COLUMN `treatment_owner` INT NULL AFTER `treatment_justification`,
            ADD COLUMN `treatment_due_date` DATE NULL AFTER `treatment_owner`,
            ADD COLUMN `treatment_transfer_party` VARCHAR(255) NULL AFTER `treatment_due_date`
        ");
    }

    if (!table_exists('target_risk_audit_log')) {
        echo "Creating target_risk_audit_log table.<br />\n";
        $db->exec("
            CREATE TABLE IF NOT EXISTS `target_risk_audit_log` (
                `id` INT NOT NULL AUTO_INCREMENT,
                `risk_id` INT NOT NULL,
                `field_changed` VARCHAR(50) NOT NULL,
                `old_value` VARCHAR(50) NULL,
                `new_value` VARCHAR(50) NULL,
                `reason` TEXT NULL,
                `evidence` TEXT NULL,
                `changed_by` INT NULL,
                `changed_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                KEY `idx_target_risk_audit_risk_id` (`risk_id`),
                KEY `idx_target_risk_audit_changed_at` (`changed_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8
        ");
    }

    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished target treatment strategy upgrade.<br />\n";
}

/**
 * 20260725-001 → 20260726-001 (treatment lifecycle status on mitigations).
 */
function upgrade_from_20260725001($db) {
    $version_to_upgrade = '20260725-001';
    $version_upgrading_to = '20260726-001';

    echo "Beginning treatment status upgrade from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";

    if (table_exists('mitigations') && !field_exists_in_table('treatment_status', 'mitigations')) {
        echo "Adding treatment_status to mitigations.<br />\n";
        $db->exec("
            ALTER TABLE `mitigations`
            ADD COLUMN `treatment_status` ENUM('draft','planned','in_progress','completed','cancelled')
                NOT NULL DEFAULT 'draft' AFTER `treatment_transfer_party`
        ");

        if (table_exists('risk_scoring')) {
            $db->exec("
                UPDATE mitigations m
                LEFT JOIN risk_scoring rs ON rs.id = m.risk_id
                SET m.treatment_status = CASE
                    WHEN EXISTS (
                        SELECT 1 FROM mitigation_accept_users mau
                        WHERE mau.risk_id = m.risk_id LIMIT 1
                    ) THEN 'completed'
                    WHEN EXISTS (
                        SELECT 1 FROM risk_control_effectiveness rce
                        WHERE rce.risk_id = m.risk_id AND rce.status = 'planned' LIMIT 1
                    ) THEN 'planned'
                    WHEN rs.target_likelihood IS NOT NULL AND rs.target_impact IS NOT NULL THEN 'planned'
                    ELSE 'draft'
                END
            ");
        }
    }

    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished treatment status upgrade.<br />\n";
}

/**
 * 20260726-001 → 20260727-001 (strategy guard DB triggers + cleanup).
 */
function upgrade_from_20260726001($db) {
    $version_to_upgrade = '20260726-001';
    $version_upgrading_to = '20260727-001';

    echo "Beginning strategy guard hardening from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";

    if (!function_exists('strategy_guard_install_db_triggers')) {
        require_once realpath(__DIR__ . '/risk_strategy_guard.php');
    }
    strategy_guard_install_db_triggers($db);

    if (function_exists('update_or_insert_setting')) {
        update_or_insert_setting('treatment_strategy_guard_enabled', '1');
    }

    if (function_exists('cleanup_invalid_treatment_states')) {
        strategy_guard_set_bypass(true);
        $stats = cleanup_invalid_treatment_states(false);
        strategy_guard_set_bypass(false);
        echo "Cleanup: scanned " . (int) ($stats['risks_scanned'] ?? 0)
            . " risks; accept controls removed: " . (int) ($stats['accept_controls_removed'] ?? 0)
            . "; avoid targets fixed: " . (int) ($stats['avoid_target_fixed'] ?? 0) . ".<br />\n";
    }

    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished strategy guard hardening.<br />\n";
}

/**
 * 20260727-001 → 20260728-001 (treatment_version + strict governance settings).
 */
function upgrade_from_20260727001($db) {
    $version_to_upgrade = '20260727-001';
    $version_upgrading_to = '20260728-001';

    echo "Beginning treatment governance upgrade from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";

    if (table_exists('mitigations') && !field_exists_in_table('treatment_version', 'mitigations')) {
        echo "Adding treatment_version to mitigations.<br />\n";
        $db->exec('ALTER TABLE `mitigations` ADD COLUMN `treatment_version` INT NOT NULL DEFAULT 0 AFTER `treatment_status`');
    }

    if (function_exists('update_or_insert_setting')) {
        update_or_insert_setting('treatment_strategy_restricted_roles', '1');
        update_or_insert_setting('treatment_guard_strict_mode', '1');
        update_or_insert_setting('treatment_guard_bypass', '0');
    }

    if (function_exists('cleanup_invalid_treatment_states')) {
        require_once realpath(__DIR__ . '/risk_strategy_guard.php');
        strategy_guard_set_bypass(true);
        $stats = cleanup_invalid_treatment_states(false);
        strategy_guard_set_bypass(false);
        echo "Post-governance cleanup: invalid_states=" . (int) ($stats['accept_controls_removed'] ?? 0) . "+ avoid fixes.<br />\n";
    }

    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished treatment governance upgrade.<br />\n";
}

/**
 * 20260728-001 → 20260729-001 (versioned risk architecture).
 */
function upgrade_from_20260728001($db) {
    $version_to_upgrade = '20260728-001';
    $version_upgrading_to = '20260729-001';

    echo "Beginning risk versioned architecture upgrade from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";

    if (!table_exists('risk_versions')) {
        echo "Creating risk_versions table.<br />\n";
        $db->exec("
            CREATE TABLE `risk_versions` (
                `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                `risk_id` INT UNSIGNED NOT NULL,
                `version_no` INT UNSIGNED NOT NULL,
                `is_active` TINYINT(1) NOT NULL DEFAULT 0,
                `is_latest` TINYINT(1) NOT NULL DEFAULT 0,
                `description` TEXT NULL,
                `current_likelihood` TINYINT UNSIGNED NULL DEFAULT NULL,
                `current_impact` TINYINT UNSIGNED NULL DEFAULT NULL,
                `target_likelihood` TINYINT UNSIGNED NULL DEFAULT NULL,
                `target_impact` TINYINT UNSIGNED NULL DEFAULT NULL,
                `treatment_strategy` VARCHAR(50) NULL DEFAULT NULL,
                `risk_mode` VARCHAR(50) NULL DEFAULT NULL,
                `calculation_method` VARCHAR(50) NULL DEFAULT NULL,
                `approval_status` VARCHAR(50) NOT NULL DEFAULT 'DRAFT',
                `approved_by` INT UNSIGNED NULL DEFAULT NULL,
                `approved_at` DATETIME NULL DEFAULT NULL,
                `created_by` INT UNSIGNED NULL DEFAULT NULL,
                `created_at` DATETIME NOT NULL,
                `change_reason` TEXT NULL,
                `source` VARCHAR(50) NOT NULL DEFAULT 'USER_EDIT',
                PRIMARY KEY (`id`),
                UNIQUE KEY `uniq_risk_version_no` (`risk_id`, `version_no`),
                KEY `idx_risk_versions_risk_id` (`risk_id`),
                KEY `idx_risk_versions_active` (`risk_id`, `is_active`),
                KEY `idx_risk_versions_latest` (`risk_id`, `is_latest`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
    }

    if (table_exists('risks') && !field_exists_in_table('current_version_id', 'risks')) {
        echo "Adding current_version_id to risks.<br />\n";
        $db->exec('ALTER TABLE `risks` ADD COLUMN `current_version_id` INT UNSIGNED NULL DEFAULT NULL AFTER `id`');
    }

    if (table_exists('risks') && !field_exists_in_table('risk_key', 'risks')) {
        echo "Adding risk_key to risks.<br />\n";
        $db->exec('ALTER TABLE `risks` ADD COLUMN `risk_key` VARCHAR(100) NULL DEFAULT NULL AFTER `current_version_id`');
        if (field_exists_in_table('risk_code', 'risks')) {
            $db->exec("UPDATE `risks` SET `risk_key` = `risk_code` WHERE `risk_key` IS NULL AND `risk_code` IS NOT NULL AND `risk_code` != ''");
        }
        $db->exec("UPDATE `risks` SET `risk_key` = CONCAT('RISK-', id) WHERE `risk_key` IS NULL OR `risk_key` = ''");
    }

    require_once realpath(__DIR__ . '/risk_versions.php');
    if (function_exists('migrate_risks_to_versioned_model')) {
        echo "Migrating existing risks to versioned model.<br />\n";
        $stats = migrate_risks_to_versioned_model($db);
        echo "Migration: migrated=" . (int) ($stats['migrated'] ?? 0)
            . " skipped=" . (int) ($stats['skipped'] ?? 0)
            . " errors=" . (int) ($stats['errors'] ?? 0) . ".<br />\n";
    }

    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished risk versioned architecture upgrade.<br />\n";
}

/**
 * 20260729-001 → 20260730-001 (versioned scoring contract + import hardening).
 */
function upgrade_from_20260729001($db) {
    $version_to_upgrade = '20260729-001';
    $version_upgrading_to = '20260730-001';

    echo "Beginning versioned scoring hardening from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";

    if (table_exists('risk_versions') && !field_exists_in_table('scoring_mode', 'risk_versions')) {
        echo "Adding scoring_mode / scoring_source / import columns to risk_versions.<br />\n";
        $db->exec("ALTER TABLE `risk_versions` ADD COLUMN `scoring_mode` VARCHAR(50) NULL DEFAULT NULL AFTER `calculation_method`");
        $db->exec("ALTER TABLE `risk_versions` ADD COLUMN `scoring_source` VARCHAR(50) NULL DEFAULT 'SYSTEM' AFTER `scoring_mode`");
        $db->exec("ALTER TABLE `risk_versions` ADD COLUMN `requires_ce_rebuild` TINYINT(1) NOT NULL DEFAULT 0 AFTER `scoring_source`");
        $db->exec("ALTER TABLE `risk_versions` ADD COLUMN `initial_likelihood` TINYINT UNSIGNED NULL DEFAULT NULL AFTER `target_impact`");
        $db->exec("ALTER TABLE `risk_versions` ADD COLUMN `initial_impact` TINYINT UNSIGNED NULL DEFAULT NULL AFTER `initial_likelihood`");
        $db->exec("ALTER TABLE `risk_versions` ADD COLUMN `residual_likelihood` TINYINT UNSIGNED NULL DEFAULT NULL AFTER `initial_impact`");
        $db->exec("ALTER TABLE `risk_versions` ADD COLUMN `residual_impact` TINYINT UNSIGNED NULL DEFAULT NULL AFTER `residual_likelihood`");
    }

    if (table_exists('risk_versions') && field_exists_in_table('scoring_mode', 'risk_versions')) {
        echo "Backfilling scoring_mode on existing versions.<br />\n";
        $db->exec("
            UPDATE risk_versions SET
                scoring_mode = CASE
                    WHEN source = 'IMPORT' THEN 'HYBRID_IMPORT'
                    WHEN calculation_method = 'LI_BASED' OR risk_mode = 'RISK_BASED' THEN 'LI_BASED'
                    ELSE 'CE_BASED'
                END
            WHERE scoring_mode IS NULL OR scoring_mode = ''
        ");
        $db->exec("
            UPDATE risk_versions SET
                scoring_source = CASE
                    WHEN source = 'IMPORT' THEN 'IMPORT'
                    WHEN source = 'CONVERSION' THEN 'CONVERSION'
                    ELSE 'SYSTEM'
                END
            WHERE scoring_source IS NULL OR scoring_source = ''
        ");
        $db->exec("
            UPDATE risk_versions SET requires_ce_rebuild = 1
            WHERE source = 'IMPORT' AND requires_ce_rebuild = 0
        ");
    }

    if (function_exists('get_setting') && function_exists('update_or_insert_setting')) {
        $flag = get_setting('import_version_auto_approve', '__missing__');
        if ($flag === '__missing__') {
            update_or_insert_setting('import_version_auto_approve', '0');
        }
    }

    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished versioned scoring hardening.<br />\n";
}

/**
 * 20260730-001 → 20260731-001 (scoring_hash column for determinism checks).
 */
function upgrade_from_20260730001($db) {
    $version_to_upgrade = '20260730-001';
    $version_upgrading_to = '20260731-001';

    echo "Beginning orchestrator hardening from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";

    if (table_exists('risk_versions') && !field_exists_in_table('scoring_hash', 'risk_versions')) {
        echo "Adding scoring_hash to risk_versions.<br />\n";
        $db->exec("ALTER TABLE `risk_versions` ADD COLUMN `scoring_hash` CHAR(64) NULL DEFAULT NULL AFTER `residual_impact`");
    }

    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished orchestrator hardening upgrade.<br />\n";
}

/**
 * 20260731-001 → 20260732-001 (idempotency log + strict mode setting).
 */
function upgrade_from_20260731001($db) {
    $version_to_upgrade = '20260731-001';
    $version_upgrading_to = '20260732-001';

    echo "Beginning final hardening upgrade from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";

    if (!table_exists('risk_request_log')) {
        echo "Creating risk_request_log table.<br />\n";
        $db->exec(
            "CREATE TABLE IF NOT EXISTS `risk_request_log` (
                `request_id` VARCHAR(64) NOT NULL,
                `risk_id` INT(11) NOT NULL,
                `action_type` VARCHAR(64) NOT NULL,
                `result_json` MEDIUMTEXT NULL,
                `processed_at` DATETIME NOT NULL,
                PRIMARY KEY (`request_id`, `risk_id`, `action_type`),
                KEY `idx_risk_request_log_risk` (`risk_id`),
                KEY `idx_risk_request_log_processed` (`processed_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8"
        );
    }

    if (function_exists('get_setting') && function_exists('update_or_insert_setting')) {
        $flag = get_setting('risk_strict_mode', '__missing__');
        if ($flag === '__missing__') {
            update_or_insert_setting('risk_strict_mode', '0');
        }
    }

    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished final hardening upgrade.<br />\n";
}

/**
 * 20260732-001 → 20260733-001 (idempotency state, scoring engine version, auto-heal policy).
 */
function upgrade_from_20260732001($db) {
    $version_to_upgrade = '20260732-001';
    $version_upgrading_to = '20260733-001';

    echo "Beginning ultra hardening upgrade from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";

    if (table_exists('risk_request_log') && !field_exists_in_table('status', 'risk_request_log')) {
        echo "Adding execution state columns to risk_request_log.<br />\n";
        $db->exec(
            "ALTER TABLE `risk_request_log`
                ADD COLUMN `status` VARCHAR(16) NOT NULL DEFAULT 'COMPLETED' AFTER `action_type`,
                ADD COLUMN `result_hash` CHAR(64) NULL DEFAULT NULL AFTER `result_json`,
                ADD COLUMN `updated_at` DATETIME NULL DEFAULT NULL AFTER `processed_at`"
        );
        $db->exec(
            "UPDATE `risk_request_log` SET `status` = 'COMPLETED', `updated_at` = `processed_at`
             WHERE `result_json` IS NOT NULL AND `result_json` != ''"
        );
        $db->exec(
            "UPDATE `risk_request_log` SET `status` = 'FAILED', `updated_at` = `processed_at`
             WHERE `result_json` IS NULL OR `result_json` = ''"
        );
    }

    if (table_exists('risk_versions') && !field_exists_in_table('scoring_engine_version', 'risk_versions')) {
        echo "Adding scoring_engine_version to risk_versions.<br />\n";
        $db->exec(
            "ALTER TABLE `risk_versions`
                ADD COLUMN `scoring_engine_version` VARCHAR(32) NULL DEFAULT NULL AFTER `scoring_hash`"
        );
    }

    if (function_exists('get_setting') && function_exists('update_or_insert_setting')) {
        $policy = get_setting('risk_auto_heal_policy', '__missing__');
        if ($policy === '__missing__') {
            update_or_insert_setting('risk_auto_heal_policy', json_encode([
                'drift' => 'alert',
                'mismatch' => 'repair',
                'ce_dirty' => 'rescore',
                'ambiguity' => 'fail',
            ], JSON_UNESCAPED_UNICODE));
        }

        $webhook = get_setting('risk_alert_webhook_url', '__missing__');
        if ($webhook === '__missing__') {
            update_or_insert_setting('risk_alert_webhook_url', '');
        }
    }

    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished ultra hardening upgrade.<br />\n";
}

/**
 * 20260733-001 → 20260734-001 (score cache columns, calculation version, L/I audit log).
 */
function upgrade_from_20260733001($db) {
    $version_to_upgrade = '20260733-001';
    $version_upgrading_to = '20260734-001';

    echo "Beginning Phase 1+ hardening upgrade from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";

    if (table_exists('risks') && !field_exists_in_table('current_risk_cached', 'risks')) {
        echo "Adding non-authoritative score cache columns to risks.<br />\n";
        $db->exec(
            "ALTER TABLE `risks`
                ADD COLUMN `current_risk_cached` DOUBLE NULL DEFAULT NULL,
                ADD COLUMN `target_risk_cached` DOUBLE NULL DEFAULT NULL,
                ADD COLUMN `score_last_calculated_at` DATETIME NULL DEFAULT NULL"
        );
    }

    if (table_exists('risks') && !field_exists_in_table('risk_calculation_version', 'risks')) {
        echo "Adding risk_calculation_version to risks.<br />\n";
        $db->exec(
            "ALTER TABLE `risks`
                ADD COLUMN `risk_calculation_version` VARCHAR(10) NOT NULL DEFAULT 'v1' AFTER `score_last_calculated_at`"
        );
        $db->exec("UPDATE `risks` SET `risk_calculation_version` = 'v1' WHERE `risk_calculation_version` IS NULL OR `risk_calculation_version` = ''");
    }

    if (!table_exists('risk_li_audit_log')) {
        echo "Creating risk_li_audit_log table.<br />\n";
        $db->exec(
            "CREATE TABLE `risk_li_audit_log` (
                `id` INT NOT NULL AUTO_INCREMENT,
                `risk_id` INT NOT NULL,
                `old_likelihood` DOUBLE NULL DEFAULT NULL,
                `new_likelihood` DOUBLE NULL DEFAULT NULL,
                `old_impact` DOUBLE NULL DEFAULT NULL,
                `new_impact` DOUBLE NULL DEFAULT NULL,
                `changed_by` INT NULL DEFAULT NULL,
                `changed_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                KEY `idx_risk_li_audit_risk_id` (`risk_id`),
                KEY `idx_risk_li_audit_changed_at` (`changed_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
        );
    }

    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished Phase 1+ hardening upgrade.<br />\n";
}

/**
 * 20260734-001 → 20260735-001 (VRM signed document mapping).
 */
function upgrade_from_20260734001($db) {
    $version_to_upgrade = '20260734-001';
    $version_upgrading_to = '20260735-001';

    echo "Beginning VRM signed documents upgrade from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";

    if (!table_exists('vrm_signed_documents')) {
        $sql_file = realpath(__DIR__ . '/../database/migrations/036_vrm_signed_documents.sql');
        if ($sql_file && is_readable($sql_file)) {
            echo "Applying VRM signed documents migration from database/migrations/036_vrm_signed_documents.sql<br />\n";
            $sql = file_get_contents($sql_file);
            if ($sql !== false && trim($sql) !== '') {
                $db->exec($sql);
            }
        } else {
            echo "Creating vrm_signed_documents table.<br />\n";
            $db->exec(
                "CREATE TABLE IF NOT EXISTS vrm_signed_documents (
                    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                    assessment_id INT UNSIGNED NOT NULL,
                    document_id VARCHAR(255) NOT NULL,
                    signed_at DATETIME NOT NULL,
                    verification_url TEXT NOT NULL,
                    signed_by INT UNSIGNED NULL DEFAULT NULL,
                    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    PRIMARY KEY (id),
                    UNIQUE KEY uk_vrm_signed_documents_document_id (document_id),
                    UNIQUE KEY uk_vrm_signed_documents_assessment_id (assessment_id),
                    KEY idx_vrm_signed_documents_assessment_id (assessment_id)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
            );
        }
    }

    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished VRM signed documents upgrade.<br />\n";
}

/**
 * 20260735-001 → 20260736-001 (vendor_risk_assessments.status adds Signed).
 */
function upgrade_from_20260735001($db) {
    $version_to_upgrade = '20260735-001';
    $version_upgrading_to = '20260736-001';

    echo "Beginning VRM Signed status ENUM upgrade from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";

    if (table_exists('vendor_risk_assessments')) {
        $stmt = $db->query("SHOW COLUMNS FROM vendor_risk_assessments LIKE 'status'");
        $col = $stmt ? $stmt->fetch(PDO::FETCH_ASSOC) : false;
        $type = strtolower((string) ($col['Type'] ?? ''));
        if ($type !== '' && str_starts_with($type, 'enum') && !str_contains($type, 'signed')) {
            echo "Adding Signed to vendor_risk_assessments.status ENUM.<br />\n";
            $db->exec(
                "ALTER TABLE vendor_risk_assessments
                 MODIFY COLUMN status ENUM('Draft','Submitted','Approved','Rejected','Signed')
                 DEFAULT 'Draft'"
            );
        }
    }

    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished VRM Signed status ENUM upgrade.<br />\n";
}

/**
 * 20260736-001 → 20260737-001 (V2 risk scoring DE columns + settings).
 */
function upgrade_from_20260736001($db) {
    $version_to_upgrade = '20260736-001';
    $version_upgrading_to = '20260737-001';

    echo "Beginning V2 risk scoring DE upgrade from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";

    if (table_exists('risk_scoring') && !field_exists_in_table('de_current', 'risk_scoring')) {
        echo "Adding de_current / de_target to risk_scoring.<br />\n";
        $db->exec(
            "ALTER TABLE `risk_scoring`
                ADD COLUMN `de_current` DECIMAL(5,4) NOT NULL DEFAULT 0.0000
                    COMMENT 'V2 direct exposure current leg impact only (0-1)'
                    AFTER `CLASSIC_impact`,
                ADD COLUMN `de_target` DECIMAL(5,4) NOT NULL DEFAULT 0.0000
                    COMMENT 'V2 direct exposure target leg impact only (0-1)'
                    AFTER `de_current`"
        );
    }

    $stmt = $db->prepare("INSERT IGNORE INTO `settings` (`name`, `value`) VALUES ('risk_scoring_v2_enabled', '0')");
    $stmt->execute();
    $stmt = $db->prepare("INSERT IGNORE INTO `settings` (`name`, `value`) VALUES ('risk_scoring_v2_default_new', '0')");
    $stmt->execute();
    $stmt = $db->prepare("INSERT IGNORE INTO `settings` (`name`, `value`) VALUES ('risk_scoring_v2_ce_max_fraction', '0.90')");
    $stmt->execute();
    $stmt = $db->prepare("INSERT IGNORE INTO `settings` (`name`, `value`) VALUES ('risk_scoring_v2_pilot_risk_ids', '')");
    $stmt->execute();
    $stmt = $db->prepare("INSERT IGNORE INTO `settings` (`name`, `value`) VALUES ('risk_scoring_explain_enabled', '1')");
    $stmt->execute();

    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished V2 risk scoring DE upgrade.<br />\n";
}

/**
 * 20260737-001 → 20260738-001 (V2 score cache version tag + input hash).
 */
function upgrade_from_20260737001($db) {
    $version_to_upgrade = '20260737-001';
    $version_upgrading_to = '20260738-001';

    echo "Beginning V2 score cache SSOT upgrade from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";

    if (table_exists('risk_scoring') && !field_exists_in_table('risk_score_version_tag', 'risk_scoring')) {
        echo "Adding risk_score_version_tag / risk_input_hash to risk_scoring.<br />\n";
        $db->exec(
            "ALTER TABLE `risk_scoring`
                ADD COLUMN `risk_score_version_tag` VARCHAR(16) NULL DEFAULT NULL
                    COMMENT 'Engine tag when scores were last persisted (e.g. v2)'
                    AFTER `target_impact`,
                ADD COLUMN `risk_input_hash` CHAR(64) NULL DEFAULT NULL
                    COMMENT 'SHA-256 fingerprint of scoring inputs at last persist'
                    AFTER `risk_score_version_tag`"
        );
    }

    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished V2 score cache SSOT upgrade.<br />\n";
}

/**
 * 20260738-001 → 20260739-001 (V2 dual fingerprint: input + output hash).
 */
function upgrade_from_20260738001($db) {
    $version_to_upgrade = '20260738-001';
    $version_upgrading_to = '20260739-001';

    echo "Beginning V2 score cache dual fingerprint upgrade from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";

    if (table_exists('risk_scoring') && !field_exists_in_table('risk_output_hash', 'risk_scoring')) {
        echo "Adding risk_output_hash to risk_scoring.<br />\n";
        $db->exec(
            "ALTER TABLE `risk_scoring`
                ADD COLUMN `risk_output_hash` CHAR(64) NULL DEFAULT NULL
                    COMMENT 'SHA-256 fingerprint of score outputs at last persist'
                    AFTER `risk_input_hash`"
        );
    }

    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished V2 score cache dual fingerprint upgrade.<br />\n";
}

/**
 * 20260739-001 → 20260740-001 (V2 full payload JSON cache).
 */
function upgrade_from_20260739001($db) {
    $version_to_upgrade = '20260739-001';
    $version_upgrading_to = '20260740-001';

    echo "Beginning V2 score payload cache upgrade from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";

    if (table_exists('risk_scoring') && !field_exists_in_table('risk_score_payload', 'risk_scoring')) {
        echo "Adding risk_score_payload to risk_scoring.<br />\n";
        $db->exec(
            "ALTER TABLE `risk_scoring`
                ADD COLUMN `risk_score_payload` LONGTEXT NULL DEFAULT NULL
                    COMMENT 'JSON-encoded V2 SSOT payload (cache hit path)'
                    AFTER `risk_output_hash`"
        );
    }

    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished V2 score payload cache upgrade.<br />\n";
}

/**
 * 20260740-001 → 20260741-001 (P3 control library normalization — soft-compat views).
 */
function upgrade_from_20260740001($db) {
    $version_to_upgrade = '20260740-001';
    $version_upgrading_to = '20260741-001';

    echo "Beginning P3 control library normalization from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";

    if (!table_exists('control_definition_id_map')) {
        echo "Creating control_definition_id_map.<br />\n";
        $db->exec("
            CREATE TABLE IF NOT EXISTS `control_definition_id_map` (
              `old_control_id` INT NOT NULL COMMENT 'Legacy framework_controls.id',
              `control_definition_id` INT NOT NULL COMMENT 'Canonical definition id',
              `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
              PRIMARY KEY (`old_control_id`),
              KEY `idx_cdim_definition` (`control_definition_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
    }

    if (!table_exists('control_definition_de_conflicts')) {
        echo "Creating control_definition_de_conflicts.<br />\n";
        $db->exec("
            CREATE TABLE IF NOT EXISTS `control_definition_de_conflicts` (
              `id` INT NOT NULL AUTO_INCREMENT,
              `control_definition_id` INT NOT NULL,
              `existing_de` DECIMAL(8,4) NOT NULL,
              `incoming_de` DECIMAL(8,4) NOT NULL,
              `message` VARCHAR(512) NOT NULL DEFAULT '',
              `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
              PRIMARY KEY (`id`),
              KEY `idx_cddc_definition` (`control_definition_id`),
              KEY `idx_cddc_created` (`created_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
    }

    if (table_exists('framework_controls') && table_exists('control_definition_id_map')) {
        echo "Seeding identity map old_control_id → control_definition_id.<br />\n";
        $db->exec("
            INSERT IGNORE INTO `control_definition_id_map` (`old_control_id`, `control_definition_id`)
            SELECT `id`, `id` FROM `framework_controls` WHERE `deleted` = 0
        ");
    }

    // Semantic views — best-effort (requires MySQL privileges for CREATE VIEW).
    if (table_exists('framework_controls')) {
        try {
            echo "Creating/replacing view control_definitions.<br />\n";
            $db->exec("
                CREATE OR REPLACE VIEW `control_definitions` AS
                SELECT
                  fc.`id` AS `id`,
                  fc.`short_name` AS `name`,
                  fc.`description` AS `description`,
                  fc.`control_owner` AS `owner`,
                  fc.`ce_design_percent` AS `design_effectiveness`,
                  fc.`submission_date` AS `created_at`,
                  fc.`id` AS `framework_control_id`
                FROM `framework_controls` fc
                WHERE fc.`deleted` = 0
            ");
        } catch (Throwable $e) {
            echo "P3 view control_definitions note: " . htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8') . "<br />\n";
        }
    }

    if (table_exists('risk_control_effectiveness')) {
        try {
            echo "Creating/replacing view risk_control_instances.<br />\n";
            $db->exec("
                CREATE OR REPLACE VIEW `risk_control_instances` AS
                SELECT
                  rce.`id` AS `id`,
                  rce.`risk_id` AS `risk_id`,
                  rce.`control_id` AS `control_definition_id`,
                  rce.`status` AS `status`,
                  rce.`effectiveness_likelihood` AS `effectiveness_likelihood`,
                  rce.`effectiveness_impact` AS `effectiveness_impact`,
                  rce.`created_at` AS `created_at`,
                  rce.`updated_at` AS `updated_at`
                FROM `risk_control_effectiveness` rce
                WHERE rce.`control_id` IS NOT NULL AND rce.`control_id` > 0
            ");
        } catch (Throwable $e) {
            echo "P3 view risk_control_instances note: " . htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8') . "<br />\n";
        }
    }

    if (function_exists('update_or_insert_setting')) {
        $flag = get_setting('ce_p3_control_normalization_enabled', '__missing__');
        if ($flag === '__missing__' || $flag === false) {
            update_or_insert_setting('ce_p3_control_normalization_enabled', '1');
        }
    }

    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished P3 control library normalization upgrade.<br />\n";
}

/**
 * 20260741-001 → 20260742-001 (Restore scalar DE as primary; safe backfill from DE_L/I).
 */
function upgrade_from_20260741001($db) {
    $version_to_upgrade = '20260741-001';
    $version_upgrading_to = '20260742-001';

    echo "Beginning scalar DE restore from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";

    if (!function_exists('ce_de_migrate_backfill_scalar_from_split')) {
        require_once realpath(__DIR__ . '/ce_de_model.php');
    }

    $updated = ce_de_migrate_backfill_scalar_from_split($db);
    echo "Backfilled ce_design_percent on {$updated} control(s) from DE_L/DE_I (empty scalar only).<br />\n";

    if (function_exists('update_or_insert_setting')) {
        update_or_insert_setting('ce_de_scalar_primary', '1');
    }

    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished scalar DE restore upgrade.<br />\n";
}

/**
 * 20260742-001 → 20260743-001 (Control lifecycle: definition vs application separation).
 */
function upgrade_from_20260742001($db) {
    $version_to_upgrade = '20260742-001';
    $version_upgrading_to = '20260743-001';

    echo "Beginning control lifecycle upgrade from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";

    if (table_exists('framework_controls')) {
        if (!field_exists_in_table('lifecycle_status', 'framework_controls')) {
            echo "Adding framework_controls.lifecycle_status.<br />\n";
            $db->exec("
                ALTER TABLE `framework_controls`
                ADD COLUMN `lifecycle_status` ENUM('draft','active','deprecated') NOT NULL DEFAULT 'active'
                AFTER `control_status`
            ");
        }
        if (!field_exists_in_table('governance_ready', 'framework_controls')) {
            echo "Adding framework_controls.governance_ready.<br />\n";
            $db->exec("ALTER TABLE `framework_controls` ADD COLUMN `governance_ready` TINYINT(1) NOT NULL DEFAULT 0");
        }
        if (!field_exists_in_table('completeness_score', 'framework_controls')) {
            echo "Adding framework_controls.completeness_score.<br />\n";
            $db->exec("ALTER TABLE `framework_controls` ADD COLUMN `completeness_score` INT NOT NULL DEFAULT 0");
        }
        if (!field_exists_in_table('definition_source', 'framework_controls')) {
            echo "Adding framework_controls.definition_source.<br />\n";
            $db->exec("
                ALTER TABLE `framework_controls`
                ADD COLUMN `definition_source` ENUM('manual','quick_create','imported') NOT NULL DEFAULT 'manual'
            ");
        }
        if (!field_exists_in_table('evidence_required', 'framework_controls')) {
            echo "Adding framework_controls.evidence_required.<br />\n";
            $db->exec("ALTER TABLE `framework_controls` ADD COLUMN `evidence_required` TINYINT(1) NOT NULL DEFAULT 0");
        }
    }

    if (table_exists('risk_control_effectiveness')) {
        if (!field_exists_in_table('last_assessed_by', 'risk_control_effectiveness')) {
            echo "Adding risk_control_effectiveness.last_assessed_by.<br />\n";
            $db->exec("ALTER TABLE `risk_control_effectiveness` ADD COLUMN `last_assessed_by` INT NULL DEFAULT NULL");
        }
        if (!field_exists_in_table('last_assessed_at', 'risk_control_effectiveness')) {
            echo "Adding risk_control_effectiveness.last_assessed_at.<br />\n";
            $db->exec("ALTER TABLE `risk_control_effectiveness` ADD COLUMN `last_assessed_at` DATETIME NULL DEFAULT NULL");
        }
    }

    if (function_exists('update_or_insert_setting')) {
        update_or_insert_setting('control_lifecycle_enabled', '1');
    }

    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished control lifecycle upgrade.<br />\n";
}

/**
 * 20260743-001 → 20260744-001 (O(1) CE product aggregation on risk_scoring).
 */
function upgrade_from_20260743001($db) {
    $version_to_upgrade = '20260743-001';
    $version_upgrading_to = '20260744-001';

    echo "Beginning CE incremental product upgrade from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";

    if (table_exists('risk_scoring')) {
        if (!field_exists_in_table('product_l', 'risk_scoring')) {
            echo "Adding risk_scoring.product_l.<br />\n";
            $db->exec('ALTER TABLE `risk_scoring` ADD COLUMN `product_l` DOUBLE NOT NULL DEFAULT 1');
        }
        if (!field_exists_in_table('product_i', 'risk_scoring')) {
            echo "Adding risk_scoring.product_i.<br />\n";
            $db->exec('ALTER TABLE `risk_scoring` ADD COLUMN `product_i` DOUBLE NOT NULL DEFAULT 1');
        }
        if (!field_exists_in_table('control_count', 'risk_scoring')) {
            echo "Adding risk_scoring.control_count.<br />\n";
            $db->exec('ALTER TABLE `risk_scoring` ADD COLUMN `control_count` INT NOT NULL DEFAULT 0');
        }
    }

    if (function_exists('update_or_insert_setting')) {
        update_or_insert_setting('ce_incremental_product_enabled', '1');
    }

    if (table_exists('risk_scoring') && table_exists('risk_control_effectiveness')) {
        $ce_path = realpath(__DIR__ . '/ce_incremental.php');
        if ($ce_path !== false) {
            require_once $ce_path;
        }
        if (function_exists('ce_compute_full') && function_exists('ce_update_scoring_row')) {
            echo "Backfilling CE product columns from current control effectiveness rows.<br />\n";
            $ids = $db->query('SELECT id FROM risk_scoring')->fetchAll(PDO::FETCH_COLUMN);
            foreach ($ids as $rid) {
                $internal = (int) $rid;
                if ($internal <= 0) {
                    continue;
                }
                $full = ce_compute_full($internal);
                ce_update_scoring_row($internal, [
                    'product_l' => $full['product_l'],
                    'product_i' => $full['product_i'],
                    'control_count' => $full['control_count'],
                ]);
            }
        }
    }

    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished CE incremental product upgrade.<br />\n";
}

/**
 * 20260744-001 → 20260745-001 (L/I → CE migration flag on risk_scoring).
 */
function upgrade_from_20260744001($db) {
    $version_to_upgrade = '20260744-001';
    $version_upgrading_to = '20260745-001';

    echo "Beginning L/I to CE migration schema from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";

    if (table_exists('risk_scoring') && !field_exists_in_table('ce_migrated', 'risk_scoring')) {
        echo "Adding risk_scoring.ce_migrated.<br />\n";
        $db->exec('ALTER TABLE `risk_scoring` ADD COLUMN `ce_migrated` TINYINT(1) NOT NULL DEFAULT 0');
    }

    if (function_exists('update_or_insert_setting')) {
        update_or_insert_setting('ce_li_to_ce_migration_complete', '0');
    }

    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished L/I to CE migration schema upgrade.<br />\n";
    echo "Run: php scripts/run_li_to_ce_migration.php (after DB backup).<br />\n";
}

/**
 * 20260745-001 → 20260746-001 (AI multi-provider config migration).
 */
function upgrade_from_20260745001($db) {
    $version_to_upgrade = '20260745-001';
    $version_upgrading_to = '20260746-001';

    echo "Beginning AI provider config migration from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";

    if (function_exists('get_setting') && function_exists('update_or_insert_setting')) {
        $provider = get_setting('ai_provider', false, false);
        if ($provider === false || $provider === '') {
            update_or_insert_setting('ai_provider', 'anthropic');
            echo "Set ai_provider to anthropic.<br />\n";
        }

        $aiKey = get_setting('ai_api_key', false, false);
        $anthropicKey = get_setting('anthropic_api_key', false, false);
        if (($aiKey === false || $aiKey === '') && $anthropicKey !== false && $anthropicKey !== '') {
            if (function_exists('update_setting')) {
                update_setting('ai_api_key', $anthropicKey);
                echo "Migrated anthropic_api_key to ai_api_key.<br />\n";
            }
        }
    }

    if (class_exists('AIConfigRepository')) {
        AIConfigRepository::migrateFromLegacyIfNeeded();
    }

    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished AI provider config migration.<br />\n";
}

/**
 * 20260746-001 → 20260747-001 (AI decision intelligence foundation).
 */
function upgrade_from_20260746001($db) {
    $version_to_upgrade = '20260746-001';
    $version_upgrading_to = '20260747-001';

    echo "Beginning AI decision intelligence foundation from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";

    if (!table_exists('decision_log')) {
        echo "Creating decision_log table.<br />\n";
        $db->exec('
            CREATE TABLE IF NOT EXISTS decision_log (
                id INT AUTO_INCREMENT PRIMARY KEY,
                entity_type VARCHAR(50) NOT NULL,
                entity_id INT NULL,
                decision_type VARCHAR(50) NOT NULL,
                before_state JSON NULL,
                after_state JSON NULL,
                ai_recommendation TEXT NULL,
                user_action VARCHAR(50) NULL,
                user_id INT NULL,
                provider VARCHAR(50) NULL,
                model VARCHAR(100) NULL,
                metadata JSON NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_entity(entity_type, entity_id),
                INDEX idx_created(created_at),
                INDEX idx_decision_type(decision_type)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ');
    }

    if (function_exists('update_or_insert_setting')) {
        update_or_insert_setting('ai_decision_log_enabled', '0');
    }

    if (function_exists('add_new_permissions')) {
        $permission_groups_and_permissions = [
            'artificial_intelligence' => [
                'name' => 'Artificial Intelligence',
                'description' => 'Permissions for Artificial Intelligence',
                'order' => 7,
                'permissions' => [
                    'ai_decision_manage' => [
                        'name' => 'Manage AI Decision Lifecycle',
                        'description' => 'Allows recording accept, reject, and modify actions on AI recommendations.',
                        'order' => 2,
                    ],
                ],
            ],
        ];
        add_new_permissions($permission_groups_and_permissions);
    }

    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished AI decision intelligence foundation upgrade.<br />\n";
}

/**
 * 20260747-001 → 20260748-001 (Control intelligence foundation).
 */
function upgrade_from_20260747001($db) {
    $version_to_upgrade = '20260747-001';
    $version_upgrading_to = '20260748-001';

    echo "Beginning control intelligence foundation from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";

    if (!table_exists('control_optimization_metrics')) {
        echo "Creating control_optimization_metrics table.<br />\n";
        $db->exec('
            CREATE TABLE IF NOT EXISTS control_optimization_metrics (
                id INT AUTO_INCREMENT PRIMARY KEY,
                entity_type VARCHAR(50) NOT NULL,
                entity_id INT NOT NULL,
                cost DECIMAL(12,2) NULL,
                risk_reduction DECIMAL(5,2) NULL,
                ce_score DECIMAL(5,2) NULL,
                de_score DECIMAL(5,2) NULL,
                oce_score DECIMAL(5,2) NULL,
                source ENUM("manual","ai","imported") DEFAULT "manual",
                metadata JSON NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uniq_entity (entity_type, entity_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ');
    }

    if (!table_exists('control_risk_coverage')) {
        echo "Creating control_risk_coverage table.<br />\n";
        $db->exec('
            CREATE TABLE IF NOT EXISTS control_risk_coverage (
                id INT AUTO_INCREMENT PRIMARY KEY,
                control_id INT NOT NULL,
                risk_id INT NOT NULL,
                effectiveness DECIMAL(5,2) NULL,
                coverage_type ENUM("primary","secondary","compensating") DEFAULT "primary",
                source ENUM("manual","ai","inferred","imported") DEFAULT "manual",
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uniq_control_risk (control_id, risk_id),
                INDEX idx_risk (risk_id),
                INDEX idx_control (control_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ');
    }

    if (function_exists('add_new_permissions')) {
        $permission_groups_and_permissions = [
            'artificial_intelligence' => [
                'name' => 'Artificial Intelligence',
                'description' => 'Permissions for Artificial Intelligence',
                'order' => 7,
                'permissions' => [
                    'control_intelligence_manage' => [
                        'name' => 'Manage Control Intelligence',
                        'description' => 'Allows AI control analysis and control-risk intelligence mapping.',
                        'order' => 3,
                    ],
                ],
            ],
        ];
        add_new_permissions($permission_groups_and_permissions);
    }

    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished control intelligence foundation upgrade.<br />\n";
}

/**
 * 20260748-001 → 20260749-001 (Control intelligence quality hardening).
 */
function upgrade_from_20260748001($db) {
    $version_to_upgrade = '20260748-001';
    $version_upgrading_to = '20260749-001';

    echo "Beginning control intelligence quality hardening from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";

    if (table_exists('control_risk_coverage') && !field_exists_in_table('confidence_score', 'control_risk_coverage')) {
        echo "Adding control_risk_coverage.confidence_score.<br />\n";
        $db->exec('ALTER TABLE control_risk_coverage ADD COLUMN confidence_score DECIMAL(5,2) NULL');
    }

    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished control intelligence quality hardening upgrade.<br />\n";
}

/**
 * 20260749-001 → 20260750-001 (Control AI analysis history).
 */
function upgrade_from_20260749001($db) {
    $version_to_upgrade = '20260749-001';
    $version_upgrading_to = '20260750-001';

    echo "Beginning control AI analysis history upgrade from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";

    if (!table_exists('control_ai_analysis_history')) {
        echo "Creating control_ai_analysis_history table.<br />\n";
        $db->exec('
            CREATE TABLE IF NOT EXISTS control_ai_analysis_history (
                id INT AUTO_INCREMENT PRIMARY KEY,
                control_id INT NOT NULL,
                provider VARCHAR(50) NULL,
                model VARCHAR(100) NULL,
                analysis_version VARCHAR(50) NULL,
                prompt_version VARCHAR(100) NULL,
                input_hash VARCHAR(128) NULL,
                input_snapshot JSON NULL,
                analysis_result JSON NOT NULL,
                ce_score DECIMAL(5,4) NULL,
                risk_reduction DECIMAL(5,2) NULL,
                confidence_score DECIMAL(5,2) NULL,
                source VARCHAR(50) DEFAULT "ai",
                created_by INT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_control (control_id),
                INDEX idx_created (created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ');
    }

    if (function_exists('get_setting') && function_exists('update_or_insert_setting')) {
        $flag = get_setting('ai_control_analysis_history_enabled', '__missing__');
        if ($flag === '__missing__' || $flag === false) {
            update_or_insert_setting('ai_control_analysis_history_enabled', '0');
        }
    }

    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished control AI analysis history upgrade.<br />\n";
}

/**
 * 20260750-001 → 20260751-001 (AI analysis governance enhancement).
 */
function upgrade_from_20260750001($db) {
    $version_to_upgrade = '20260750-001';
    $version_upgrading_to = '20260751-001';

    echo "Beginning AI analysis governance enhancement from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";

    if (table_exists('control_ai_analysis_history')) {
        if (!field_exists_in_table('analysis_status', 'control_ai_analysis_history')) {
            echo "Adding control_ai_analysis_history.analysis_status.<br />\n";
            $db->exec('ALTER TABLE control_ai_analysis_history ADD COLUMN analysis_status VARCHAR(30) DEFAULT "success"');
        }
        if (!field_exists_in_table('raw_response', 'control_ai_analysis_history')) {
            echo "Adding control_ai_analysis_history.raw_response.<br />\n";
            $db->exec('ALTER TABLE control_ai_analysis_history ADD COLUMN raw_response LONGTEXT NULL');
        }
        if (!field_exists_in_table('error_message', 'control_ai_analysis_history')) {
            echo "Adding control_ai_analysis_history.error_message.<br />\n";
            $db->exec('ALTER TABLE control_ai_analysis_history ADD COLUMN error_message TEXT NULL');
        }
        if (!field_exists_in_table('correction_applied', 'control_ai_analysis_history')) {
            echo "Adding control_ai_analysis_history.correction_applied.<br />\n";
            $db->exec('ALTER TABLE control_ai_analysis_history ADD COLUMN correction_applied BOOLEAN DEFAULT FALSE');
        }
        if (!field_exists_in_table('coverage_snapshot', 'control_ai_analysis_history')) {
            echo "Adding control_ai_analysis_history.coverage_snapshot.<br />\n";
            $db->exec('ALTER TABLE control_ai_analysis_history ADD COLUMN coverage_snapshot JSON NULL');
        }
        if (!field_exists_in_table('processing_time_ms', 'control_ai_analysis_history')) {
            echo "Adding control_ai_analysis_history.processing_time_ms.<br />\n";
            $db->exec('ALTER TABLE control_ai_analysis_history ADD COLUMN processing_time_ms INT NULL');
        }
    }

    if (function_exists('get_setting') && function_exists('update_or_insert_setting')) {
        $rawFlag = get_setting('ai_raw_analysis_storage_enabled', '__missing__');
        if ($rawFlag === '__missing__' || $rawFlag === false) {
            update_or_insert_setting('ai_raw_analysis_storage_enabled', '1');
        }

        $diffFlag = get_setting('ai_analysis_diff_enabled', '__missing__');
        if ($diffFlag === '__missing__' || $diffFlag === false) {
            update_or_insert_setting('ai_analysis_diff_enabled', '1');
        }

        $retentionFlag = get_setting('ai_history_retention_enabled', '__missing__');
        if ($retentionFlag === '__missing__' || $retentionFlag === false) {
            update_or_insert_setting('ai_history_retention_enabled', '0');
        }

        $retentionDays = get_setting('ai_control_history_retention_days', '__missing__');
        if ($retentionDays === '__missing__' || $retentionDays === false) {
            update_or_insert_setting('ai_control_history_retention_days', '365');
        }
    }

    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished AI analysis governance enhancement upgrade.<br />\n";
}

/**
 * 20260751-001 → 20260752-001 (Pareto frontier optimization indexes).
 */
function upgrade_from_20260751001($db) {
    $version_to_upgrade = '20260751-001';
    $version_upgrading_to = '20260752-001';

    echo "Beginning Pareto frontier optimization upgrade from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";

    if (table_exists('control_risk_coverage') && function_exists('index_exists_on_table')) {
        if (!index_exists_on_table('idx_crc_control_risk', 'control_risk_coverage')) {
            echo "Adding control_risk_coverage.idx_crc_control_risk.<br />\n";
            $db->exec('ALTER TABLE control_risk_coverage ADD INDEX idx_crc_control_risk (control_id, risk_id)');
        }
    }

    if (table_exists('control_optimization_metrics') && function_exists('index_exists_on_table')) {
        if (!index_exists_on_table('idx_com_entity', 'control_optimization_metrics')) {
            echo "Adding control_optimization_metrics.idx_com_entity.<br />\n";
            $db->exec('ALTER TABLE control_optimization_metrics ADD INDEX idx_com_entity (entity_type, entity_id)');
        }
    }

    if (function_exists('get_setting') && function_exists('update_or_insert_setting')) {
        $paretoFlag = get_setting('ai_pareto_optimization_enabled', '__missing__');
        if ($paretoFlag === '__missing__' || $paretoFlag === false) {
            update_or_insert_setting('ai_pareto_optimization_enabled', '0');
        }
    }

    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished Pareto frontier optimization upgrade.<br />\n";
}

/**
 * 20260752-001 → 20260753-001 (Portfolio control optimization indexes).
 */
function upgrade_from_20260752001($db) {
    $version_to_upgrade = '20260752-001';
    $version_upgrading_to = '20260753-001';

    echo "Beginning portfolio control optimization upgrade from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";

    if (table_exists('control_risk_coverage') && function_exists('index_exists_on_table')) {
        if (!index_exists_on_table('idx_crc_risk_control', 'control_risk_coverage')) {
            echo "Adding control_risk_coverage.idx_crc_risk_control.<br />\n";
            $db->exec('ALTER TABLE control_risk_coverage ADD INDEX idx_crc_risk_control (risk_id, control_id)');
        }
    }

    if (table_exists('control_optimization_metrics') && function_exists('index_exists_on_table')) {
        if (!index_exists_on_table('idx_com_entity_id_type', 'control_optimization_metrics')) {
            echo "Adding control_optimization_metrics.idx_com_entity_id_type.<br />\n";
            $db->exec('ALTER TABLE control_optimization_metrics ADD INDEX idx_com_entity_id_type (entity_id, entity_type)');
        }
    }

    if (function_exists('get_setting') && function_exists('update_or_insert_setting')) {
        $portfolioFlag = get_setting('ai_portfolio_optimization_enabled', '__missing__');
        if ($portfolioFlag === '__missing__' || $portfolioFlag === false) {
            update_or_insert_setting('ai_portfolio_optimization_enabled', '0');
        }
    }

    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished portfolio control optimization upgrade.<br />\n";
}

/**
 * 20260753-001 → 20260754-001 (Cross-risk control optimization).
 */
function upgrade_from_20260753001($db) {
    $version_to_upgrade = '20260753-001';
    $version_upgrading_to = '20260754-001';

    echo "Beginning cross-risk control optimization upgrade from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";

    if (table_exists('control_risk_coverage') && function_exists('index_exists_on_table')) {
        if (!index_exists_on_table('idx_crc_control_risk', 'control_risk_coverage')) {
            echo "Adding control_risk_coverage.idx_crc_control_risk.<br />\n";
            $db->exec('ALTER TABLE control_risk_coverage ADD INDEX idx_crc_control_risk (control_id, risk_id)');
        }
    }

    if (function_exists('add_new_permissions')) {
        $permission_groups_and_permissions = [
            'artificial_intelligence' => [
                'name' => 'Artificial Intelligence',
                'description' => 'Permissions for Artificial Intelligence',
                'order' => 7,
                'permissions' => [
                    'control_intelligence_view' => [
                        'name' => 'View Control Intelligence',
                        'description' => 'Allows read-only access to control optimization and cross-risk intelligence.',
                        'order' => 4,
                    ],
                    'ai_decision_view' => [
                        'name' => 'View AI Decision Intelligence',
                        'description' => 'Allows read-only access to AI decision and optimization views.',
                        'order' => 5,
                    ],
                ],
            ],
        ];
        add_new_permissions($permission_groups_and_permissions);
    }

    if (function_exists('get_setting') && function_exists('update_or_insert_setting')) {
        $crossRiskFlag = get_setting('ai_cross_risk_optimization_enabled', '__missing__');
        if ($crossRiskFlag === '__missing__' || $crossRiskFlag === false) {
            update_or_insert_setting('ai_cross_risk_optimization_enabled', '0');
        }
    }

    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished cross-risk control optimization upgrade.<br />\n";
}

/**
 * 20260754-001 → 20260755-001 (AI risk treatment advisor).
 */
function upgrade_from_20260754001($db) {
    $version_to_upgrade = '20260754-001';
    $version_upgrading_to = '20260755-001';

    echo "Beginning AI risk treatment advisor upgrade from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";

    if (function_exists('get_setting') && function_exists('update_or_insert_setting')) {
        $treatmentFlag = get_setting('ai_risk_treatment_enabled', '__missing__');
        if ($treatmentFlag === '__missing__' || $treatmentFlag === false) {
            update_or_insert_setting('ai_risk_treatment_enabled', '0');
        }
    }

    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished AI risk treatment advisor upgrade.<br />\n";
}

/**
 * 20260755-001 → 20260756-001 (risk treatment simulation engine).
 */
function upgrade_from_20260755001($db) {
    $version_to_upgrade = '20260755-001';
    $version_upgrading_to = '20260756-001';

    echo "Beginning risk treatment simulation upgrade from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";

    if (function_exists('get_setting') && function_exists('update_or_insert_setting')) {
        $simulationFlag = get_setting('ai_risk_treatment_simulation_enabled', '__missing__');
        if ($simulationFlag === '__missing__' || $simulationFlag === false) {
            update_or_insert_setting('ai_risk_treatment_simulation_enabled', '0');
        }
    }

    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished risk treatment simulation upgrade.<br />\n";
}

/**
 * 20260756-001 → 20260757-001 (risk treatment decision dashboard).
 */
function upgrade_from_20260756001($db) {
    $version_to_upgrade = '20260756-001';
    $version_upgrading_to = '20260757-001';

    echo "Beginning risk treatment decision dashboard upgrade from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";

    if (function_exists('get_setting') && function_exists('update_or_insert_setting')) {
        $dashboardFlag = get_setting('ai_risk_treatment_dashboard_enabled', '__missing__');
        if ($dashboardFlag === '__missing__' || $dashboardFlag === false) {
            update_or_insert_setting('ai_risk_treatment_dashboard_enabled', '0');
        }
    }

    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished risk treatment decision dashboard upgrade.<br />\n";
}

/**
 * 20260757-001 → 20260758-001 (risk treatment decision feedback).
 */
function upgrade_from_20260757001($db) {
    $version_to_upgrade = '20260757-001';
    $version_upgrading_to = '20260758-001';

    echo "Beginning risk treatment decision feedback upgrade from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";

    if (function_exists('get_setting') && function_exists('update_or_insert_setting')) {
        $feedbackFlag = get_setting('ai_risk_treatment_decision_feedback_enabled', '__missing__');
        if ($feedbackFlag === '__missing__' || $feedbackFlag === false) {
            update_or_insert_setting('ai_risk_treatment_decision_feedback_enabled', '0');
        }
    }

    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished risk treatment decision feedback upgrade.<br />\n";
}

/**
 * 20260758-001 → 20260759-001 (risk treatment calibration layer).
 */
function upgrade_from_20260758001($db) {
    $version_to_upgrade = '20260758-001';
    $version_upgrading_to = '20260759-001';

    echo "Beginning risk treatment calibration upgrade from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";

    if (!table_exists('ai_decision_feedback_history')) {
        echo "Creating ai_decision_feedback_history table.<br />\n";
        $db->exec('
            CREATE TABLE IF NOT EXISTS ai_decision_feedback_history (
                id INT AUTO_INCREMENT PRIMARY KEY,
                risk_id INT NOT NULL,
                decision_id INT NULL,
                selected_action VARCHAR(50) NOT NULL,
                target_control_id INT NOT NULL DEFAULT 0,
                matches_recommendation TINYINT(1) NOT NULL DEFAULT 0,
                matches_best_scenario TINYINT(1) NOT NULL DEFAULT 0,
                expected_after_score DECIMAL(12,2) NULL,
                actual_after_score DECIMAL(12,2) NULL,
                delta_pct DECIMAL(8,2) NULL,
                decision_quality_score DECIMAL(5,2) NOT NULL DEFAULT 0,
                flags JSON NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_risk (risk_id),
                INDEX idx_created (created_at),
                INDEX idx_control (target_control_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ');
    }

    if (function_exists('get_setting') && function_exists('update_or_insert_setting')) {
        $calibrationFlag = get_setting('ai_risk_treatment_calibration_enabled', '__missing__');
        if ($calibrationFlag === '__missing__' || $calibrationFlag === false) {
            update_or_insert_setting('ai_risk_treatment_calibration_enabled', '0');
        }
    }

    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished risk treatment calibration upgrade.<br />\n";
}

/**
 * 20260759-001 → 20260760-001 (Manual Target L/I → Target CE storage columns).
 */
function upgrade_from_20260759001($db) {
    $version_to_upgrade = '20260759-001';
    $version_upgrading_to = '20260760-001';

    echo "Beginning manual Target → CE SSOT upgrade from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";

    if (!function_exists('ce_manual_target_to_ce_ensure_schema')) {
        require_once realpath(__DIR__ . '/ce_manual_target_to_ce.php');
    }
    ce_manual_target_to_ce_ensure_schema($db);

    if (function_exists('update_or_insert_setting')) {
        // Soft-disable new manual Target L/I writes (migration script still clears overrides).
        update_or_insert_setting('ce_manual_target_li_enabled', '0');
    }

    // Soft-deprecate: keep target_likelihood / target_impact for audit; do not drop yet.
    echo "Note: risk_scoring.target_likelihood / target_impact retained (deprecated) — drop in a later release after migration.<br />\n";

    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished manual Target → CE SSOT upgrade.<br />\n";
}

/**
 * 20260760-001 → 20260761-001 (VRM assessment assignment workflow table).
 */
function upgrade_from_20260760001($db) {
    $version_to_upgrade = '20260760-001';
    $version_upgrading_to = '20260761-001';

    echo "Beginning VRM assessment assignments upgrade from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";

    if (!table_exists('vrm_assessment_assignments')) {
        $sql_file = realpath(__DIR__ . '/../database/migrations/038_vrm_assessment_assignments.sql');
        if ($sql_file && is_readable($sql_file)) {
            echo "Applying VRM assessment assignments migration from database/migrations/038_vrm_assessment_assignments.sql<br />\n";
            $sql = file_get_contents($sql_file);
            if ($sql !== false && trim($sql) !== '') {
                $db->exec($sql);
            }
        } else {
            echo "Creating vrm_assessment_assignments table.<br />\n";
            $db->exec(
                "CREATE TABLE IF NOT EXISTS vrm_assessment_assignments (
                    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                    assessment_id INT NOT NULL,
                    assigned_role ENUM('TEAM_LEADER','REVIEWER') NOT NULL,
                    assigned_user_id INT NOT NULL,
                    assigned_by INT NOT NULL,
                    status ENUM('ASSIGNED','ACCEPTED','IN_PROGRESS','COMPLETED','RETURNED') NOT NULL DEFAULT 'ASSIGNED',
                    assigned_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    completed_at TIMESTAMP NULL DEFAULT NULL,
                    notes TEXT NULL,
                    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    active_role_key VARCHAR(64) AS (
                        CASE
                            WHEN `status` IN ('ASSIGNED','ACCEPTED','IN_PROGRESS')
                            THEN CONCAT(`assessment_id`, ':', `assigned_role`)
                            ELSE NULL
                        END
                    ) STORED,
                    PRIMARY KEY (id),
                    KEY idx_vrm_assessment_assignments_assessment_id (assessment_id),
                    KEY idx_vrm_assessment_assignments_assigned_user_id (assigned_user_id),
                    KEY idx_vrm_assessment_assignments_status (status),
                    UNIQUE KEY uk_vrm_assessment_assignments_active_role (active_role_key)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
            );
        }
    }

    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished VRM assessment assignments upgrade.<br />\n";
}

/**
 * 20260761-001 → 20260762-001 (VRM assignment workflow RBAC permissions).
 */
function upgrade_from_20260761001($db) {
    $version_to_upgrade = '20260761-001';
    $version_upgrading_to = '20260762-001';

    echo "Beginning VRM assignment RBAC upgrade from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";

    if (function_exists('add_new_permissions')) {
        $permission_groups_and_permissions = [
            'assessments' => [
                'name' => 'Assessments',
                'description' => 'Permissions for Assessments',
                'order' => 5,
                'permissions' => [
                    'vrm.assessment.assign_team_leader' => [
                        'name' => 'VRM Assign Team Leader',
                        'description' => 'Assign a Team Leader on a vendor risk assessment.',
                        'order' => 40,
                    ],
                    'vrm.assessment.assign_reviewer' => [
                        'name' => 'VRM Assign Reviewer',
                        'description' => 'Assign a Reviewer on a vendor risk assessment (Team Leader).',
                        'order' => 41,
                    ],
                    'vrm.assessment.review' => [
                        'name' => 'VRM Review Assessment',
                        'description' => 'Review an assigned vendor risk assessment.',
                        'order' => 42,
                    ],
                    'vrm.assessment.submit_review' => [
                        'name' => 'VRM Submit Review for Approval',
                        'description' => 'Team Leader sends a reviewed assessment into the approval workflow.',
                        'order' => 43,
                    ],
                    // Underscore aliases were removed by migration 122 — only the
                    // canonical dotted keys exist. Legacy keys resolve via
                    // RBAC_UNIFIED_PERMISSION_ALIASES (includes/rbac_unified.php).
                ],
            ],
        ];
        add_new_permissions($permission_groups_and_permissions);
        echo "Registered VRM assignment workflow permissions.<br />\n";
    }

    // Grant dotted keys to relevant unified roles (idempotent).
    if (table_exists('role_permissions') && table_exists('roles') && table_exists('permissions')) {
        $grants = [
            'GLOBAL_ADMIN' => [
                'vrm.assessment.assign_team_leader',
                'vrm.assessment.assign_reviewer',
                'vrm.assessment.review',
                'vrm.assessment.submit_review',
            ],
            'TEAM_LEAD' => [
                'vrm.assessment.assign_reviewer',
                'vrm.assessment.submit_review',
            ],
            'RISK_TEAM' => [
                'vrm.assessment.assign_team_leader',
                'vrm.assessment.review',
                'vrm.assessment.submit_review',
            ],
            'RISK_MANAGER' => [
                'vrm.assessment.assign_team_leader',
                'vrm.assessment.assign_reviewer',
                'vrm.assessment.submit_review',
            ],
        ];
        foreach ($grants as $slug => $keys) {
            foreach ($keys as $key) {
                $stmt = $db->prepare(
                    'INSERT IGNORE INTO role_permissions (role_id, permission_id)
                     SELECT r.id, p.id
                     FROM roles r
                     CROSS JOIN permissions p
                     WHERE r.slug = ? AND p.`key` = ?'
                );
                if ($stmt) {
                    $stmt->execute([$slug, $key]);
                }
            }
        }
        echo "Granted VRM assignment permissions to role baselines.<br />\n";
    }

    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished VRM assignment RBAC upgrade.<br />\n";
}

/**
 * 20260762-001 → 20260763-001 (VRM audit_logs table for assignment workflow visibility).
 */
function upgrade_from_20260762001($db) {
    $version_to_upgrade = '20260762-001';
    $version_upgrading_to = '20260763-001';

    echo "Beginning VRM audit_logs upgrade from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";

    if (!table_exists('audit_logs')) {
        $sql_file = realpath(__DIR__ . '/../database/migrations/039_vrm_audit_logs.sql');
        if ($sql_file && is_readable($sql_file)) {
            echo "Applying VRM audit_logs migration from database/migrations/039_vrm_audit_logs.sql<br />\n";
            $sql = file_get_contents($sql_file);
            if ($sql !== false && trim($sql) !== '') {
                $db->exec($sql);
            }
        } else {
            echo "Creating audit_logs table.<br />\n";
            $db->exec(
                "CREATE TABLE IF NOT EXISTS audit_logs (
                    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                    user_id INT NOT NULL,
                    action_type VARCHAR(64) NOT NULL,
                    entity_type VARCHAR(64) NOT NULL,
                    entity_id INT NOT NULL DEFAULT 0,
                    old_value LONGTEXT NULL,
                    new_value LONGTEXT NULL,
                    ip_address VARCHAR(45) NULL,
                    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    PRIMARY KEY (id),
                    KEY idx_audit_logs_entity (entity_type, entity_id),
                    KEY idx_audit_logs_action_type (action_type),
                    KEY idx_audit_logs_user_id (user_id),
                    KEY idx_audit_logs_created_at (created_at)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
            );
        }
    }

    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished VRM audit_logs upgrade.<br />\n";
}

/**
 * 20260763-001 → 20260764-001 (VRM assessment controlled status lifecycle).
 */
function upgrade_from_20260763001($db) {
    $version_to_upgrade = '20260763-001';
    $version_upgrading_to = '20260764-001';

    echo "Beginning VRM assessment lifecycle status upgrade from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";

    if (table_exists('vendor_risk_assessments')) {
        $sql_file = realpath(__DIR__ . '/../database/migrations/040_vrm_assessment_lifecycle_status.sql');
        if ($sql_file && is_readable($sql_file)) {
            echo "Applying lifecycle status ENUM from database/migrations/040_vrm_assessment_lifecycle_status.sql<br />\n";
            $sql = file_get_contents($sql_file);
            if ($sql !== false && trim($sql) !== '') {
                $db->exec($sql);
            }
        } else {
            echo "Expanding vendor_risk_assessments.status ENUM for lifecycle.<br />\n";
            $db->exec(
                "ALTER TABLE vendor_risk_assessments
                 MODIFY COLUMN status ENUM(
                    'Draft',
                    'Assigned',
                    'Under_Review',
                    'Review_Completed',
                    'Pending_Approval',
                    'Submitted',
                    'Approved',
                    'Rejected',
                    'Signed'
                 ) DEFAULT 'Draft'"
            );
        }
    }

    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished VRM assessment lifecycle status upgrade.<br />\n";
}

/**
 * 20260764-001 → 20260765-001 (VRM assessment versioning snapshots).
 */
function upgrade_from_20260764001($db) {
    $version_to_upgrade = '20260764-001';
    $version_upgrading_to = '20260765-001';

    echo "Beginning VRM assessment versioning upgrade from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";

    if (table_exists('vendor_risk_assessments')) {
        $stmt = $db->query("SHOW COLUMNS FROM vendor_risk_assessments LIKE 'current_version_no'");
        $col = $stmt ? $stmt->fetch(PDO::FETCH_ASSOC) : false;
        if (!$col) {
            echo "Adding vendor_risk_assessments.current_version_no.<br />\n";
            $db->exec(
                'ALTER TABLE vendor_risk_assessments
                 ADD COLUMN current_version_no INT UNSIGNED NOT NULL DEFAULT 1 AFTER status'
            );
        }
    }

    if (!table_exists('vrm_assessment_versions')) {
        $sql_file = realpath(__DIR__ . '/../database/migrations/041_vrm_assessment_versions.sql');
        if ($sql_file && is_readable($sql_file)) {
            echo "Applying VRM assessment versions migration.<br />\n";
            // Prefer explicit create (migration also has ALTERs that may already be applied).
        }
        echo "Creating vrm_assessment_versions table.<br />\n";
        $db->exec(
            "CREATE TABLE IF NOT EXISTS vrm_assessment_versions (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                assessment_id INT NOT NULL,
                version_no INT UNSIGNED NOT NULL,
                reason ENUM('INITIAL','REVIEWER_EDIT','REVIEW_COMPLETED','APPROVED','REOPEN','SIGNED') NOT NULL,
                status_at_snapshot VARCHAR(32) NOT NULL,
                is_immutable TINYINT(1) NOT NULL DEFAULT 0,
                snapshot_json LONGTEXT NOT NULL,
                created_by INT NOT NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                UNIQUE KEY uk_vrm_assessment_versions_assessment_version (assessment_id, version_no),
                KEY idx_vrm_assessment_versions_assessment_id (assessment_id),
                KEY idx_vrm_assessment_versions_reason (reason)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
        );
    }

    if (table_exists('vrm_signed_documents')) {
        $stmt = $db->query("SHOW COLUMNS FROM vrm_signed_documents LIKE 'assessment_version_id'");
        $col = $stmt ? $stmt->fetch(PDO::FETCH_ASSOC) : false;
        if (!$col) {
            echo "Adding version reference columns to vrm_signed_documents.<br />\n";
            $db->exec(
                'ALTER TABLE vrm_signed_documents
                 ADD COLUMN assessment_version_id INT UNSIGNED NULL DEFAULT NULL AFTER assessment_id,
                 ADD COLUMN assessment_version_no INT UNSIGNED NULL DEFAULT NULL AFTER assessment_version_id'
            );
        }
    }

    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished VRM assessment versioning upgrade.<br />\n";
}

/**
 * 20260765-001 → 20260766-001 (VRM assignment reassignment history).
 */
function upgrade_from_20260765001($db) {
    $version_to_upgrade = '20260765-001';
    $version_upgrading_to = '20260766-001';

    echo "Beginning VRM assignment history upgrade from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";

    if (!table_exists('vrm_assessment_assignment_history')) {
        $sql_file = realpath(__DIR__ . '/../database/migrations/042_vrm_assessment_assignment_history.sql');
        if ($sql_file && is_readable($sql_file)) {
            echo "Applying migration database/migrations/042_vrm_assessment_assignment_history.sql<br />\n";
            $sql = file_get_contents($sql_file);
            if ($sql !== false && trim($sql) !== '') {
                $db->exec($sql);
            }
        } else {
            echo "Creating vrm_assessment_assignment_history table.<br />\n";
            $db->exec(
                "CREATE TABLE IF NOT EXISTS vrm_assessment_assignment_history (
                    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                    assessment_id INT NOT NULL,
                    assignment_type ENUM('TEAM_LEADER','REVIEWER') NOT NULL,
                    old_user_id INT NULL DEFAULT NULL,
                    new_user_id INT NOT NULL,
                    changed_by INT NOT NULL,
                    reason TEXT NULL,
                    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    PRIMARY KEY (id),
                    KEY idx_vrm_aah_assessment_id (assessment_id),
                    KEY idx_vrm_aah_assignment_type (assignment_type),
                    KEY idx_vrm_aah_created_at (created_at)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
            );
        }
    }

    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished VRM assignment history upgrade.<br />\n";
}

/**
 * 20260766-001 → 20260767-001 (VRM dynamic approval steps).
 */
function upgrade_from_20260766001($db) {
    $version_to_upgrade = '20260766-001';
    $version_upgrading_to = '20260767-001';

    echo "Beginning VRM approval steps upgrade from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";

    if (!table_exists('vrm_approval_steps')) {
        $sql_file = realpath(__DIR__ . '/../database/migrations/043_vrm_approval_steps.sql');
        if ($sql_file && is_readable($sql_file)) {
            echo "Applying migration database/migrations/043_vrm_approval_steps.sql<br />\n";
            $sql = file_get_contents($sql_file);
            if ($sql !== false && trim($sql) !== '') {
                $db->exec($sql);
            }
        } else {
            echo "Creating vrm_approval_steps table.<br />\n";
            $db->exec(
                "CREATE TABLE IF NOT EXISTS vrm_approval_steps (
                    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                    assessment_id INT NOT NULL,
                    step_order INT UNSIGNED NOT NULL,
                    approver_role VARCHAR(64) NOT NULL,
                    approver_user_id INT NULL DEFAULT NULL,
                    status ENUM('PENDING','APPROVED','REJECTED','SKIPPED') NOT NULL DEFAULT 'PENDING',
                    approved_at TIMESTAMP NULL DEFAULT NULL,
                    comment TEXT NULL,
                    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
                    PRIMARY KEY (id),
                    UNIQUE KEY uk_vrm_approval_steps_assessment_order (assessment_id, step_order),
                    KEY idx_vrm_approval_steps_assessment_id (assessment_id),
                    KEY idx_vrm_approval_steps_status (status),
                    KEY idx_vrm_approval_steps_role (approver_role)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
            );
        }
    }

    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished VRM approval steps upgrade.<br />\n";
}

/**
 * 20260770-001 → 20260771-001 (VRM dashboard — no schema change).
 */
function upgrade_from_20260770001($db) {
    $version_to_upgrade = '20260770-001';
    $version_upgrading_to = '20260771-001';

    echo "Beginning VRM dashboard upgrade from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";
    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished VRM dashboard upgrade.<br />\n";
}

/**
 * 20260771-001 → 20260772-001 (VRM Phase 10.7 final RBAC/API security audit — no schema change).
 */
function upgrade_from_20260771001($db) {
    $version_to_upgrade = '20260771-001';
    $version_upgrading_to = '20260772-001';

    echo "Beginning VRM Phase 10.7 security audit upgrade from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";
    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished VRM Phase 10.7 security audit upgrade.<br />\n";
}

/**
 * 20260772-001 → 20260773-001 (VRM Phase 11.1 Owner→TL→Reviewer lifecycle statuses).
 */
function upgrade_from_20260772001($db) {
    $version_to_upgrade = '20260772-001';
    $version_upgrading_to = '20260773-001';

    echo "Beginning VRM Phase 11.1 lifecycle upgrade from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";

    if (table_exists('vendor_risk_assessments')) {
        $stmt = $db->query("SHOW COLUMNS FROM vendor_risk_assessments LIKE 'status'");
        $col = $stmt ? $stmt->fetch(PDO::FETCH_ASSOC) : false;
        $type = strtolower((string) ($col['Type'] ?? ''));
        $needs = [
            'assigned_to_team_leader',
            'in_review',
            'pending_team_leader_approval',
            'final_approved',
        ];
        $missing = false;
        foreach ($needs as $token) {
            if ($type === '' || !str_contains($type, $token)) {
                $missing = true;
                break;
            }
        }
        if ($missing) {
            $sql_file = realpath(__DIR__ . '/../database/migrations/047_vrm_owner_tl_reviewer_lifecycle.sql');
            if ($sql_file && is_readable($sql_file)) {
                echo "Applying migration database/migrations/047_vrm_owner_tl_reviewer_lifecycle.sql<br />\n";
                $sql = file_get_contents($sql_file);
                if ($sql !== false && trim($sql) !== '') {
                    $db->exec($sql);
                }
            } else {
                echo "Expanding vendor_risk_assessments.status ENUM for Phase 11.<br />\n";
                $db->exec(
                    "ALTER TABLE vendor_risk_assessments
                     MODIFY COLUMN status ENUM(
                        'Draft',
                        'Assigned',
                        'ASSIGNED_TO_TEAM_LEADER',
                        'Under_Review',
                        'IN_REVIEW',
                        'Review_Completed',
                        'Pending_Approval',
                        'PENDING_TEAM_LEADER_APPROVAL',
                        'Submitted',
                        'Approved',
                        'FINAL_APPROVED',
                        'Rejected',
                        'Signed'
                     ) DEFAULT 'Draft'"
                );
            }
        }
    }

    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished VRM Phase 11.1 lifecycle upgrade.<br />\n";
}

/**
 * 20260773-001 → 20260774-001 (VRM Phase 11.2 TL-only assign reviewer — no schema change).
 */
function upgrade_from_20260773001($db) {
    $version_to_upgrade = '20260773-001';
    $version_upgrading_to = '20260774-001';

    echo "Beginning VRM Phase 11.2 assign-reviewer ownership upgrade from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";
    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished VRM Phase 11.2 assign-reviewer ownership upgrade.<br />\n";
}

/**
 * 20260774-001 → 20260775-001 (VRM Phase 11.3 send_to_team_leader — no schema change).
 */
function upgrade_from_20260774001($db) {
    $version_to_upgrade = '20260774-001';
    $version_upgrading_to = '20260775-001';

    echo "Beginning VRM Phase 11.3 send-to-team-leader upgrade from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";
    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished VRM Phase 11.3 send-to-team-leader upgrade.<br />\n";
}

/**
 * 20260775-001 → 20260776-001 (VRM Phase 11.4 reviewer submit → TL approval — no schema change).
 */
function upgrade_from_20260775001($db) {
    $version_to_upgrade = '20260775-001';
    $version_upgrading_to = '20260776-001';

    echo "Beginning VRM Phase 11.4 reviewer-submit upgrade from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";
    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished VRM Phase 11.4 reviewer-submit upgrade.<br />\n";
}

/**
 * 20260776-001 → 20260777-001 (VRM Phase 11.5 TL final approve / return — no schema change).
 */
function upgrade_from_20260776001($db) {
    $version_to_upgrade = '20260776-001';
    $version_upgrading_to = '20260777-001';

    echo "Beginning VRM Phase 11.5 TL final-approve upgrade from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";
    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished VRM Phase 11.5 TL final-approve upgrade.<br />\n";
}

/**
 * 20260777-001 → 20260778-001 (VRM Phase 11.6 actor-staged UI — no schema change).
 */
function upgrade_from_20260777001($db) {
    $version_to_upgrade = '20260777-001';
    $version_upgrading_to = '20260778-001';

    echo "Beginning VRM Phase 11.6 actor-staged UI upgrade from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";
    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished VRM Phase 11.6 actor-staged UI upgrade.<br />\n";
}

/**
 * 20260778-001 → 20260779-001 (VRM Phase 11.7 API security hardening — no schema change).
 */
function upgrade_from_20260778001($db) {
    $version_to_upgrade = '20260778-001';
    $version_upgrading_to = '20260779-001';

    echo "Beginning VRM Phase 11.7 API security upgrade from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";
    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished VRM Phase 11.7 API security upgrade.<br />\n";
}

/**
 * 20260779-001 → 20260780-001 (VRM Phase 11.8 security matrix + final report — no schema change).
 */
function upgrade_from_20260779001($db) {
    $version_to_upgrade = '20260779-001';
    $version_upgrading_to = '20260780-001';

    echo "Beginning VRM Phase 11.8 final report upgrade from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";
    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished VRM Phase 11.8 final report upgrade.<br />\n";
}

/**
 * 20260780-001 → 20260781-001 (VRM TL/reviewer assignment notifications — no schema change).
 */
function upgrade_from_20260780001($db) {
    $version_to_upgrade = '20260780-001';
    $version_upgrading_to = '20260781-001';

    echo "Beginning VRM TL notification fix upgrade from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";
    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished VRM TL notification fix upgrade.<br />\n";
}

/**
 * 20260781-001 → 20260782-001 (VRM TL final-approval notification — no schema change).
 */
function upgrade_from_20260781001($db) {
    $version_to_upgrade = '20260781-001';
    $version_upgrading_to = '20260782-001';

    echo "Beginning VRM TL final-approval notification upgrade from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";
    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished VRM TL final-approval notification upgrade.<br />\n";
}

/**
 * 20260782-001 → 20260783-001 (VRM Pending Reviewer tab + notifications — no schema change).
 */
function upgrade_from_20260782001($db) {
    $version_to_upgrade = '20260782-001';
    $version_upgrading_to = '20260783-001';

    echo "Beginning VRM Pending Reviewer tab upgrade from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";
    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished VRM Pending Reviewer tab upgrade.<br />\n";
}

/**
 * 20260783-001 → 20260784-001 (VRM assignment API CSRF accept vrm_csrf_token — no schema change).
 */
function upgrade_from_20260783001($db) {
    $version_to_upgrade = '20260783-001';
    $version_upgrading_to = '20260784-001';

    echo "Beginning VRM assignment CSRF fix upgrade from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";
    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished VRM assignment CSRF fix upgrade.<br />\n";
}

/**
 * 20260784-001 → 20260785-001 (VRM reviewer Submit → TL final approval path — no schema change).
 */
function upgrade_from_20260784001($db) {
    $version_to_upgrade = '20260784-001';
    $version_upgrading_to = '20260785-001';

    echo "Beginning VRM Submit-to-TL-final path upgrade from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";
    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished VRM Submit-to-TL-final path upgrade.<br />\n";
}

/**
 * 20260785-001 → 20260786-001 (VRM approval workflow tabs reorder + Reviewed — no schema change).
 */
function upgrade_from_20260785001($db) {
    $version_to_upgrade = '20260785-001';
    $version_upgrading_to = '20260786-001';

    echo "Beginning VRM approval workflow tabs upgrade from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";
    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished VRM approval workflow tabs upgrade.<br />\n";
}

/**
 * 20260786-001 → 20260787-001 (VRM reopen restores assign-reviewer cycle — no schema change).
 */
function upgrade_from_20260786001($db) {
    $version_to_upgrade = '20260786-001';
    $version_upgrading_to = '20260787-001';

    echo "Beginning VRM reopen assign-reviewer cycle upgrade from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";
    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished VRM reopen assign-reviewer cycle upgrade.<br />\n";
}

/**
 * 20260787-001 → 20260788-001 (VRM REVIEW_IN_PROGRESS + enforced Phase 11 transitions).
 */
function upgrade_from_20260787001($db) {
    $version_to_upgrade = '20260787-001';
    $version_upgrading_to = '20260788-001';

    echo "Beginning VRM REVIEW_IN_PROGRESS workflow upgrade from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";

    $sql_file = realpath(__DIR__ . '/../database/migrations/041_vrm_review_in_progress_status.sql');
    if ($sql_file && is_readable($sql_file)) {
        $sql = file_get_contents($sql_file);
        if ($sql !== false && trim($sql) !== '') {
            if (!mysqli_query($db, $sql)) {
                echo "WARNING: REVIEW_IN_PROGRESS ENUM migration failed: " . mysqli_error($db) . "<br />\n";
            } else {
                echo "Applied 041_vrm_review_in_progress_status.sql<br />\n";
            }
        }
    }

    $lifecycle = realpath(__DIR__ . '/../vrm/includes/vrm_assessment_lifecycle.php');
    if ($lifecycle && is_readable($lifecycle)) {
        require_once($lifecycle);
        if (function_exists('vrm_ensure_assessment_lifecycle_status_enum')) {
            vrm_ensure_assessment_lifecycle_status_enum();
        }
    }

    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished VRM REVIEW_IN_PROGRESS workflow upgrade.<br />\n";
}

/**
 * 20260788-001 → 20260789-001 (Reports precomputed risk scores + chart cache).
 */
function upgrade_from_20260788001($db) {
    $version_to_upgrade = '20260788-001';
    $version_upgrading_to = '20260789-001';

    echo "Beginning reports precomputed risk score upgrade from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";

    $cols = [
        'risk_score_current' => 'DOUBLE NULL DEFAULT NULL COMMENT \'Cached current score from SSOT\'',
        'risk_score_residual' => 'DOUBLE NULL DEFAULT NULL COMMENT \'Cached residual score from SSOT\'',
        'risk_score_target' => 'DOUBLE NULL DEFAULT NULL COMMENT \'Cached target score from SSOT\'',
        'ce_total_l' => 'DOUBLE NULL DEFAULT NULL COMMENT \'Cached CE_total_L\'',
        'ce_total_i' => 'DOUBLE NULL DEFAULT NULL COMMENT \'Cached CE_total_I\'',
        'last_calculated_at' => 'DATETIME NULL DEFAULT NULL COMMENT \'When denormalized scores were last written\'',
    ];
    foreach ($cols as $col => $def) {
        if (!field_exists_in_table($col, 'risks')) {
            if (!mysqli_query($db, "ALTER TABLE `risks` ADD COLUMN `{$col}` {$def}")) {
                echo "WARNING: adding risks.{$col} failed: " . mysqli_error($db) . "<br />\n";
            } else {
                echo "Added risks.{$col}<br />\n";
            }
        }
    }

    if (field_exists_in_table('current_risk_cached', 'risks')
        && field_exists_in_table('risk_score_current', 'risks')
    ) {
        mysqli_query($db, "
            UPDATE `risks` SET
                `risk_score_current` = COALESCE(`risk_score_current`, `current_risk_cached`),
                `risk_score_residual` = COALESCE(`risk_score_residual`, `current_risk_cached`),
                `risk_score_target` = COALESCE(`risk_score_target`, `target_risk_cached`),
                `last_calculated_at` = COALESCE(`last_calculated_at`, `score_last_calculated_at`)
            WHERE `current_risk_cached` IS NOT NULL
               OR `target_risk_cached` IS NOT NULL
               OR `score_last_calculated_at` IS NOT NULL
        ");
        echo "Backfilled denormalized columns from Phase-1 cache<br />\n";
    }

    if (!table_exists('risk_report_cache')) {
        $sql = "
            CREATE TABLE `risk_report_cache` (
                `cache_key` VARCHAR(50) NOT NULL,
                `data_json` MEDIUMTEXT NOT NULL,
                `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (`cache_key`),
                KEY `idx_risk_report_cache_updated_at` (`updated_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ";
        if (!mysqli_query($db, $sql)) {
            echo "WARNING: risk_report_cache create failed: " . mysqli_error($db) . "<br />\n";
        } else {
            echo "Created risk_report_cache<br />\n";
        }
    }

    $indexes = [
        'idx_risk_score_current' => 'risk_score_current',
        'idx_risk_status' => 'status',
        'idx_risk_category' => 'category',
        'idx_risk_last_calculated_at' => 'last_calculated_at',
    ];
    foreach ($indexes as $name => $col) {
        $check = mysqli_query($db, "SHOW INDEX FROM `risks` WHERE Key_name = '" . mysqli_real_escape_string($db, $name) . "'");
        if ($check && mysqli_num_rows($check) === 0) {
            if (!mysqli_query($db, "CREATE INDEX `{$name}` ON `risks` (`{$col}`)")) {
                echo "WARNING: index {$name} failed: " . mysqli_error($db) . "<br />\n";
            } else {
                echo "Created index {$name}<br />\n";
            }
        }
        if ($check) {
            mysqli_free_result($check);
        }
    }

    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished reports precomputed risk score upgrade.<br />\n";
}

/**
 * 20260789-001 → 20260790-001 (Duplicate Risk traceability columns on risks).
 */
function upgrade_from_20260789001($db) {
    $version_to_upgrade = '20260789-001';
    $version_upgrading_to = '20260790-001';

    echo "Beginning Duplicate Risk traceability upgrade from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";

    // $db is a PDO connection (see db_open()); execute DDL through it.
    if (table_exists('risks')) {
        if (!field_exists_in_table('duplicated_from_risk_id', 'risks')) {
            echo "Adding risks.duplicated_from_risk_id.<br />\n";
            try {
                $db->exec("ALTER TABLE `risks` ADD COLUMN `duplicated_from_risk_id` INT(11) NULL DEFAULT NULL COMMENT 'Source risk (risks.id) this risk was duplicated from. NULL = not a duplicate'");
            } catch (Exception $e) {
                echo "WARNING: adding risks.duplicated_from_risk_id failed: " . $e->getMessage() . "<br />\n";
            }
        }
        if (!field_exists_in_table('duplicated_at', 'risks')) {
            echo "Adding risks.duplicated_at.<br />\n";
            try {
                $db->exec("ALTER TABLE `risks` ADD COLUMN `duplicated_at` DATETIME NULL DEFAULT NULL COMMENT 'When this risk was created via Duplicate Risk'");
            } catch (Exception $e) {
                echo "WARNING: adding risks.duplicated_at failed: " . $e->getMessage() . "<br />\n";
            }
        }
        $index_exists = false;
        try {
            $stmt = $db->prepare("SHOW INDEX FROM `risks` WHERE Key_name = 'idx_risks_duplicated_from'");
            $stmt->execute();
            $index_exists = (bool) $stmt->fetch();
        } catch (Exception $e) {
            $index_exists = false;
        }
        if (!$index_exists) {
            try {
                $db->exec("ALTER TABLE `risks` ADD INDEX `idx_risks_duplicated_from` (`duplicated_from_risk_id`)");
                echo "Created index idx_risks_duplicated_from<br />\n";
            } catch (Exception $e) {
                echo "WARNING: index idx_risks_duplicated_from failed: " . $e->getMessage() . "<br />\n";
            }
        }
    }

    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished Duplicate Risk traceability upgrade.<br />\n";
}

/**
 * 20260791-001 → 20260792-001 (VRM workflow timeline metadata + index).
 */
function upgrade_from_20260791001($db) {
    $version_to_upgrade = '20260791-001';
    $version_upgrading_to = '20260792-001';

    echo "Beginning VRM workflow timeline upgrade from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";

    $sql_file = realpath(__DIR__ . '/../database/migrations/049_vrm_workflow_logs_metadata.sql');
    if ($sql_file && is_readable($sql_file)) {
        $sql = file_get_contents($sql_file);
        if ($sql !== false && trim($sql) !== '') {
            foreach (array_filter(array_map('trim', explode(';', $sql))) as $stmtSql) {
                if ($stmtSql === '' || str_starts_with($stmtSql, '--')) {
                    continue;
                }
                if (!mysqli_query($db, $stmtSql)) {
                    echo "WARNING: workflow logs metadata statement failed: " . mysqli_error($db) . "<br />\n";
                }
            }
            echo "Applied 049_vrm_workflow_logs_metadata.sql<br />\n";
        }
    }

    $helper = realpath(__DIR__ . '/../vrm/includes/vrm_workflow_logs.php');
    if ($helper && is_readable($helper)) {
        require_once($helper);
        $mysqli = @mysqli_connect(DB_HOSTNAME, DB_USERNAME, DB_PASSWORD, DB_DATABASE, (int) DB_PORT);
        if ($mysqli) {
            vrm_workflow_logs_schema_ready($mysqli);
            mysqli_close($mysqli);
        }
    }

    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished VRM workflow timeline upgrade.<br />\n";
}

/**
 * 20260790-001 → 20260791-001 (VRM central workflow service + vrm_workflow_logs).
 */
function upgrade_from_20260790001($db) {
    $version_to_upgrade = '20260790-001';
    $version_upgrading_to = '20260791-001';

    echo "Beginning VRM workflow service upgrade from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";

    $sql_file = realpath(__DIR__ . '/../database/migrations/048_vrm_workflow_logs.sql');
    if ($sql_file && is_readable($sql_file)) {
        $sql = file_get_contents($sql_file);
        if ($sql !== false && trim($sql) !== '') {
            if (!mysqli_query($db, $sql)) {
                echo "WARNING: vrm_workflow_logs migration failed: " . mysqli_error($db) . "<br />\n";
            } else {
                echo "Applied 048_vrm_workflow_logs.sql<br />\n";
            }
        }
    }

    $svc = realpath(__DIR__ . '/../vrm/lib/VrmWorkflowService.php');
    if ($svc && is_readable($svc)) {
        require_once($svc);
        if (class_exists('VrmWorkflowService')) {
            // Ensure table even if mysqli_query path above used PDO $db.
            $mysqli = @mysqli_connect(DB_HOSTNAME, DB_USERNAME, DB_PASSWORD, DB_DATABASE, (int) DB_PORT);
            if ($mysqli) {
                VrmWorkflowService::ensureLogsTable($mysqli);
                mysqli_close($mysqli);
            }
        }
    }

    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished VRM workflow service upgrade.<br />\n";
}

/**
 * 20260769-001 → 20260770-001 (VRM assessment SLA).
 */
function upgrade_from_20260769001($db) {
    $version_to_upgrade = '20260769-001';
    $version_upgrading_to = '20260770-001';

    echo "Beginning VRM assessment SLA upgrade from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";

    if (!table_exists('vrm_assessment_sla')) {
        $sql_file = realpath(__DIR__ . '/../database/migrations/046_vrm_assessment_sla.sql');
        if ($sql_file && is_readable($sql_file)) {
            echo "Applying migration database/migrations/046_vrm_assessment_sla.sql<br />\n";
            $sql = file_get_contents($sql_file);
            if ($sql !== false && trim($sql) !== '') {
                $db->exec($sql);
            }
        } else {
            echo "Creating vrm_assessment_sla table.<br />\n";
            $db->exec(
                "CREATE TABLE IF NOT EXISTS vrm_assessment_sla (
                    assessment_id INT NOT NULL,
                    assignment_due_date DATETIME NULL DEFAULT NULL,
                    review_due_date DATETIME NULL DEFAULT NULL,
                    approval_due_date DATETIME NULL DEFAULT NULL,
                    completed_at DATETIME NULL DEFAULT NULL,
                    review_duration_seconds INT UNSIGNED NULL DEFAULT NULL,
                    approval_duration_seconds INT UNSIGNED NULL DEFAULT NULL,
                    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
                    PRIMARY KEY (assessment_id),
                    KEY idx_vrm_sla_review_due (review_due_date),
                    KEY idx_vrm_sla_approval_due (approval_due_date),
                    KEY idx_vrm_sla_completed (completed_at)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
            );
        }
    }

    if (function_exists('update_or_insert_setting')) {
        foreach ([
            'vrm_sla_assignment_days' => '5',
            'vrm_sla_review_days' => '7',
            'vrm_sla_approval_days' => '3',
        ] as $name => $val) {
            $cur = function_exists('get_setting') ? get_setting($name) : false;
            if ($cur === false || $cur === null || $cur === '') {
                update_or_insert_setting($name, $val);
            }
        }
    }

    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished VRM assessment SLA upgrade.<br />\n";
}

/**
 * 20260768-001 → 20260769-001 (VRM risk item change history).
 */
function upgrade_from_20260768001($db) {
    $version_to_upgrade = '20260768-001';
    $version_upgrading_to = '20260769-001';

    echo "Beginning VRM risk item change history upgrade from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";

    if (!table_exists('vrm_risk_item_changes')) {
        $sql_file = realpath(__DIR__ . '/../database/migrations/045_vrm_risk_item_changes.sql');
        if ($sql_file && is_readable($sql_file)) {
            echo "Applying migration database/migrations/045_vrm_risk_item_changes.sql<br />\n";
            $sql = file_get_contents($sql_file);
            if ($sql !== false && trim($sql) !== '') {
                $db->exec($sql);
            }
        } else {
            echo "Creating vrm_risk_item_changes table.<br />\n";
            $db->exec(
                "CREATE TABLE IF NOT EXISTS vrm_risk_item_changes (
                    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                    assessment_id INT NOT NULL,
                    risk_item_id INT NOT NULL,
                    field_name VARCHAR(64) NOT NULL,
                    old_value LONGTEXT NULL,
                    new_value LONGTEXT NULL,
                    changed_by INT NOT NULL,
                    change_reason TEXT NULL,
                    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    PRIMARY KEY (id),
                    KEY idx_vrm_ric_assessment_id (assessment_id),
                    KEY idx_vrm_ric_risk_item_id (risk_item_id),
                    KEY idx_vrm_ric_field_name (field_name),
                    KEY idx_vrm_ric_created_at (created_at)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
            );
        }
    }

    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished VRM risk item change history upgrade.<br />\n";
}

/**
 * 20260767-001 → 20260768-001 (VRM assessment version SHA-256 integrity).
 */
function upgrade_from_20260767001($db) {
    $version_to_upgrade = '20260767-001';
    $version_upgrading_to = '20260768-001';

    echo "Beginning VRM version integrity upgrade from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";

    if (table_exists('vrm_assessment_versions') && !field_exists_in_table('hash_value', 'vrm_assessment_versions')) {
        $sql_file = realpath(__DIR__ . '/../database/migrations/044_vrm_assessment_version_hash.sql');
        if ($sql_file && is_readable($sql_file)) {
            echo "Applying migration database/migrations/044_vrm_assessment_version_hash.sql<br />\n";
            $sql = file_get_contents($sql_file);
            if ($sql !== false && trim($sql) !== '') {
                foreach (array_filter(array_map('trim', explode(';', $sql))) as $stmtSql) {
                    if ($stmtSql === '' || str_starts_with($stmtSql, '--')) {
                        continue;
                    }
                    $lines = array_values(array_filter(array_map('trim', explode("\n", $stmtSql))));
                    $codeLines = array_filter($lines, static fn(string $l): bool => $l !== '' && !str_starts_with($l, '--'));
                    if ($codeLines === []) {
                        continue;
                    }
                    $db->exec(implode("\n", $codeLines));
                }
            }
        } else {
            echo "Adding hash_value column to vrm_assessment_versions.<br />\n";
            $db->exec(
                'ALTER TABLE vrm_assessment_versions
                 ADD COLUMN hash_value CHAR(64) NULL DEFAULT NULL AFTER snapshot_json'
            );
            $db->exec(
                "UPDATE vrm_assessment_versions
                 SET hash_value = SHA2(snapshot_json, 256)
                 WHERE hash_value IS NULL OR hash_value = ''"
            );
        }
    } elseif (table_exists('vrm_assessment_versions')) {
        $db->exec(
            "UPDATE vrm_assessment_versions
             SET hash_value = SHA2(snapshot_json, 256)
             WHERE hash_value IS NULL OR hash_value = ''"
        );
    }

    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished VRM version integrity upgrade.<br />\n";
}

/**
 * 20260628-001 → 20260629-001 (P6.5 incremental scoring engine).
 */
function upgrade_from_20260628001($db) {
    $version_to_upgrade = '20260628-001';
    $version_upgrading_to = '20260629-001';

    echo "Beginning P6.5 incremental scoring upgrade from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";

    if (function_exists('get_setting') && function_exists('update_or_insert_setting')) {
        $flag = get_setting('ce_incremental_scoring_enabled', '__missing__');
        if ($flag === '__missing__' || $flag === false) {
            update_or_insert_setting('ce_incremental_scoring_enabled', '1');
        }
    }

    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished P6.5 incremental scoring upgrade.<br />\n";
}

/**
 * 20260627-001 → 20260628-001 (P6.4f state reconciliation layer).
 */
function upgrade_from_20260627001($db) {
    $version_to_upgrade = '20260627-001';
    $version_upgrading_to = '20260628-001';

    echo "Beginning P6.4f state reconcile upgrade from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";

    if (function_exists('get_setting') && function_exists('update_or_insert_setting')) {
        $flag = get_setting('ce_state_reconcile_enabled', '__missing__');
        if ($flag === '__missing__' || $flag === false) {
            update_or_insert_setting('ce_state_reconcile_enabled', '1');
        }
    }

    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished P6.4f state reconcile upgrade.<br />\n";
}

/**
 * 20260626-001 → 20260627-001 (P6.4e guard snapshot for render-safe UI).
 */
function upgrade_from_20260626001($db) {
    $version_to_upgrade = '20260626-001';
    $version_upgrading_to = '20260627-001';

    echo "Beginning P6.4e guard snapshot upgrade from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";

    if (function_exists('get_setting') && function_exists('update_or_insert_setting')) {
        $flag = get_setting('ce_guard_snapshot_enabled', '__missing__');
        if ($flag === '__missing__' || $flag === false) {
            update_or_insert_setting('ce_guard_snapshot_enabled', '1');
        }
    }

    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished P6.4e guard snapshot upgrade.<br />\n";
}

/**
 * 20260625-001 → 20260626-001 (P6.5 incremental risk compute / delta engine).
 */
function upgrade_from_20260625001($db) {
    $version_to_upgrade = '20260625-001';
    $version_upgrading_to = '20260626-001';

    echo "Beginning P6.5 incremental compute upgrade from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";

    if (function_exists('get_setting') && function_exists('update_or_insert_setting')) {
        $flag = get_setting('ce_incremental_compute_enabled', '__missing__');
        if ($flag === '__missing__' || $flag === false) {
            update_or_insert_setting('ce_incremental_compute_enabled', '1');
        }
    }

    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished P6.5 incremental compute upgrade.<br />\n";
}

/**
 * 20260624-001 → 20260625-001 (P6.4d settings snapshot cache).
 */
function upgrade_from_20260624001($db) {
    $version_to_upgrade = '20260624-001';
    $version_upgrading_to = '20260625-001';

    echo "Beginning P6.4d settings cache upgrade from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";

    if (function_exists('get_setting') && function_exists('update_or_insert_setting')) {
        $settings_cache_flag = get_setting('ce_settings_cache_enabled', '__missing__');
        if ($settings_cache_flag === '__missing__' || $settings_cache_flag === false) {
            update_or_insert_setting('ce_settings_cache_enabled', '1');
        }
    }

    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished P6.4d settings cache upgrade.<br />\n";
}

/**
 * 20260623-001 → 20260624-001 (P6.4c zero-overhead render path).
 */
function upgrade_from_20260623001($db) {
    $version_to_upgrade = '20260623-001';
    $version_upgrading_to = '20260624-001';

    echo "Beginning P6.4c render-safe upgrade from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";

    if (function_exists('get_setting') && function_exists('update_or_insert_setting')) {
        if (get_setting('ce_render_safe_enabled') === null) {
            update_or_insert_setting('ce_render_safe_enabled', '1');
        }
    }

    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished P6.4c render-safe upgrade.<br />\n";
}

/**
 * 20260622-001 → 20260623-001 (P6.4b deferred AJAX hydration).
 */
function upgrade_from_20260622001($db) {
    $version_to_upgrade = '20260622-001';
    $version_upgrading_to = '20260623-001';

    echo "Beginning P6.4b hydration upgrade from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";

    if (function_exists('get_setting') && function_exists('update_or_insert_setting')) {
        if (get_setting('ce_hydration_enabled') === null) {
            update_or_insert_setting('ce_hydration_enabled', '1');
        }
    }

    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished P6.4b hydration upgrade.<br />\n";
}

/**
 * 20260621-001 → 20260622-001 (P6.4 UI-aware compute deferral).
 */
function upgrade_from_20260621001($db) {
    $version_to_upgrade = '20260621-001';
    $version_upgrading_to = '20260622-001';

    echo "Beginning P6.4 compute deferral upgrade from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";

    if (function_exists('get_setting') && function_exists('update_or_insert_setting')) {
        if (get_setting('ce_compute_deferral_enabled') === null) {
            update_or_insert_setting('ce_compute_deferral_enabled', '1');
        }
    }

    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished P6.4 compute deferral upgrade.<br />\n";
}

/**
 * 20260620-001 → 20260621-001 (P6.3.7 control graph batch loader).
 */
function upgrade_from_20260620001($db) {
    $version_to_upgrade = '20260620-001';
    $version_upgrading_to = '20260621-001';

    echo "Beginning P6.3.7 control graph cache upgrade from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";

    if (function_exists('get_setting') && function_exists('update_or_insert_setting')) {
        if (get_setting('ce_control_graph_cache_enabled') === null) {
            update_or_insert_setting('ce_control_graph_cache_enabled', '1');
        }
    }

    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished P6.3.7 control graph cache upgrade.<br />\n";
}

/**
 * 20260619-001 → 20260620-001 (P6.3.6 risk data batch loader).
 */
function upgrade_from_20260619001($db) {
    $version_to_upgrade = '20260619-001';
    $version_upgrading_to = '20260620-001';

    echo "Beginning P6.3.6 risk data batch loader upgrade from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";

    if (function_exists('get_setting') && function_exists('update_or_insert_setting')) {
        if (get_setting('ce_risk_batch_enabled') === null) {
            update_or_insert_setting('ce_risk_batch_enabled', '1');
        }
    }

    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished P6.3.6 risk data batch loader upgrade.<br />\n";
}

/**
 * 20260618-001 → 20260619-001 (P6.3.5 schema access optimizer).
 */
function upgrade_from_20260618001($db) {
    $version_to_upgrade = '20260618-001';
    $version_upgrading_to = '20260619-001';

    echo "Beginning P6.3.5 schema cache upgrade from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";

    if (function_exists('get_setting') && function_exists('update_or_insert_setting')) {
        if (get_setting('ce_schema_cache_enabled') === null) {
            update_or_insert_setting('ce_schema_cache_enabled', '1');
        }
    }

    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished P6.3.5 schema cache upgrade.<br />\n";
}

/**
 * 20260617-001 → 20260618-001 (P6.3.4 anti-cascade guard).
 */
function upgrade_from_20260617001($db) {
    $version_to_upgrade = '20260617-001';
    $version_upgrading_to = '20260618-001';

    echo "Beginning P6.3.4 CE anti-cascade guard upgrade from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";

    if (function_exists('get_setting') && function_exists('update_or_insert_setting')) {
        if (get_setting('ce_guard_enabled') === null) {
            update_or_insert_setting('ce_guard_enabled', '1');
        }
        if (get_setting('ce_guard_mode') === null) {
            update_or_insert_setting('ce_guard_mode', 'memoize');
        }
    }

    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished P6.3.4 CE anti-cascade guard upgrade.<br />\n";
}

/**
 * 20260616-001 → 20260617-001 (P6.3.3 CE request profiler).
 */
function upgrade_from_20260616001($db) {
    $version_to_upgrade = '20260616-001';
    $version_upgrading_to = '20260617-001';

    echo "Beginning P6.3.3 CE profiler upgrade from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";

    ce_upgrade_p633_profiler_schema($db);

    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished P6.3.3 CE profiler upgrade.<br />\n";
}

/**
 * P6.3.3 — optional slow-trace sink + profiler setting.
 */
function ce_upgrade_p633_profiler_schema($db): void
{
    if (!table_exists('ce_profiler_slow_traces')) {
        echo "Creating ce_profiler_slow_traces table.<br />\n";
        $db->exec("
            CREATE TABLE IF NOT EXISTS `ce_profiler_slow_traces` (
                `id` BIGINT NOT NULL AUTO_INCREMENT,
                `request_id` VARCHAR(64) NOT NULL,
                `context` VARCHAR(32) NOT NULL DEFAULT '',
                `context_hash` VARCHAR(32) NOT NULL DEFAULT '',
                `risk_id` INT NULL DEFAULT NULL,
                `control_count` INT NULL DEFAULT NULL,
                `total_time_ms` DECIMAL(12,3) NOT NULL DEFAULT 0,
                `report_json` LONGTEXT NOT NULL,
                `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                KEY `idx_ceprof_context` (`context`, `created_at`),
                KEY `idx_ceprof_hash` (`context_hash`),
                KEY `idx_ceprof_risk` (`risk_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
    }

    if (function_exists('get_setting') && function_exists('update_or_insert_setting')) {
        if (get_setting('ce_profiler_enabled') === null) {
            update_or_insert_setting('ce_profiler_enabled', '0');
        }
    }

    echo "P6.3.3 CE profiler schema ready.<br />\n";
}

/**
 * 20260615-001 → 20260616-001 (P6.3.2C event-driven CE pipeline).
 */
function upgrade_from_20260615001($db) {
    $version_to_upgrade = '20260615-001';
    $version_upgrading_to = '20260616-001';

    echo "Beginning P6.3.2C CE event pipeline upgrade from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";

    ce_upgrade_p632c_event_pipeline_schema($db);

    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished P6.3.2C CE event pipeline upgrade.<br />\n";
}

/**
 * P6.3.2C — risk CE state cache + optional event queue.
 */
function ce_upgrade_p632c_event_pipeline_schema($db): void
{
    if (!table_exists('risk_ce_state_cache')) {
        echo "Creating risk_ce_state_cache table.<br />\n";
        $db->exec("
            CREATE TABLE IF NOT EXISTS `risk_ce_state_cache` (
                `risk_id` INT NOT NULL COMMENT 'Display risk id',
                `ce_current_l` DECIMAL(8,6) NOT NULL DEFAULT 0,
                `ce_current_i` DECIMAL(8,6) NOT NULL DEFAULT 0,
                `ce_target_l` DECIMAL(8,6) NOT NULL DEFAULT 0,
                `ce_target_i` DECIMAL(8,6) NOT NULL DEFAULT 0,
                `ce_hash_controls` VARCHAR(64) NOT NULL DEFAULT '',
                `dirty_flag` TINYINT(1) NOT NULL DEFAULT 1,
                `last_updated` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (`risk_id`),
                KEY `idx_rce_cache_dirty` (`dirty_flag`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
    }

    if (!table_exists('ce_event_queue')) {
        echo "Creating ce_event_queue table.<br />\n";
        $db->exec("
            CREATE TABLE IF NOT EXISTS `ce_event_queue` (
                `id` BIGINT NOT NULL AUTO_INCREMENT,
                `event_type` VARCHAR(64) NOT NULL,
                `risk_id` INT NOT NULL DEFAULT 0,
                `payload_json` JSON NOT NULL,
                `status` ENUM('pending','done','failed') NOT NULL DEFAULT 'pending',
                `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                `processed_at` DATETIME NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                KEY `idx_ceq_status` (`status`, `id`),
                KEY `idx_ceq_risk` (`risk_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
    }

    if (function_exists('get_setting') && function_exists('update_or_insert_setting')) {
        if (get_setting('ce_event_pipeline_mode') === null) {
            update_or_insert_setting('ce_event_pipeline_mode', 'shadow');
        }
        if (get_setting('ce_event_queue_enabled') === null) {
            update_or_insert_setting('ce_event_queue_enabled', '0');
        }
    }

    echo "P6.3.2C event pipeline schema ready.<br />\n";
}

/**
 * 20260614-001 → 20260615-001 (P6.3 auto promotion lifecycle audit columns).
 */
function upgrade_from_20260614001($db) {
    $version_to_upgrade = '20260614-001';
    $version_upgrading_to = '20260615-001';

    echo "Beginning P6.3 control promotion upgrade from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";

    ce_upgrade_p63_control_promotion_schema($db);

    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished P6.3 control promotion upgrade.<br />\n";
}

/**
 * P6.3 — Extend control_promotion_log for lifecycle transitions (P7 → P6 → Current).
 */
function ce_upgrade_p63_control_promotion_schema($db): void
{
    if (!table_exists('control_promotion_log')) {
        return;
    }

    $columns = [
        'risk_id' => 'INT NULL DEFAULT NULL AFTER `promoted_at`',
        'control_ref' => 'VARCHAR(64) NULL DEFAULT NULL',
        'before_state' => "VARCHAR(32) NULL DEFAULT NULL",
        'after_state' => "VARCHAR(32) NULL DEFAULT NULL",
        'source_module' => "VARCHAR(32) NULL DEFAULT NULL",
        'action' => "VARCHAR(32) NULL DEFAULT NULL",
        'reason' => 'TEXT NULL',
        'meta_json' => 'JSON NULL',
    ];

    foreach ($columns as $col => $def) {
        if (!field_exists_in_table($col, 'control_promotion_log')) {
            echo "Adding {$col} to control_promotion_log.<br />\n";
            $db->exec("ALTER TABLE `control_promotion_log` ADD COLUMN `{$col}` {$def}");
        }
    }

    if (!index_exists_on_table('idx_cpl_risk_action', 'control_promotion_log')) {
        echo "Adding idx_cpl_risk_action to control_promotion_log.<br />\n";
        $db->exec('ALTER TABLE `control_promotion_log` ADD KEY `idx_cpl_risk_action` (`risk_id`, `action`)');
    }

    echo "P6.3 control promotion schema ready.<br />\n";
}

/**
 * 20260613-001 → 20260614-001 (P6.1b control lifecycle: proposal → approved → active on risk).
 */
function upgrade_from_20260613001($db) {
    $version_to_upgrade = '20260613-001';
    $version_upgrading_to = '20260614-001';

    echo "Beginning P6.1b control lifecycle upgrade from " . $version_to_upgrade . " to " . $version_upgrading_to . "<br />\n";

    ce_upgrade_p61b_control_lifecycle_schema($db);

    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished P6.1b control lifecycle upgrade.<br />\n";
}

/**
 * P6.1b — Risk-level activation tracking for control proposals.
 */
function ce_upgrade_p61b_control_lifecycle_schema($db): void
{
    if (table_exists('control_proposal_risk_map')) {
        if (!field_exists_in_table('activation_status', 'control_proposal_risk_map')) {
            echo "Adding activation_status to control_proposal_risk_map.<br />\n";
            $db->exec("
                ALTER TABLE `control_proposal_risk_map`
                ADD COLUMN `activation_status` ENUM('proposed','approved','active','rejected')
                    NOT NULL DEFAULT 'proposed' AFTER `is_active`
            ");
        }
        if (!field_exists_in_table('activated_control_id', 'control_proposal_risk_map')) {
            echo "Adding activated_control_id to control_proposal_risk_map.<br />\n";
            $db->exec("
                ALTER TABLE `control_proposal_risk_map`
                ADD COLUMN `activated_control_id` INT NULL DEFAULT NULL AFTER `activation_status`
            ");
        }
        if (!field_exists_in_table('activated_at', 'control_proposal_risk_map')) {
            echo "Adding activated_at to control_proposal_risk_map.<br />\n";
            $db->exec("
                ALTER TABLE `control_proposal_risk_map`
                ADD COLUMN `activated_at` DATETIME NULL DEFAULT NULL AFTER `activated_control_id`
            ");
        }
        if (!field_exists_in_table('activated_by', 'control_proposal_risk_map')) {
            echo "Adding activated_by to control_proposal_risk_map.<br />\n";
            $db->exec("
                ALTER TABLE `control_proposal_risk_map`
                ADD COLUMN `activated_by` INT NULL DEFAULT NULL AFTER `activated_at`
            ");
        }
        if (!field_exists_in_table('approval_note', 'control_proposal_risk_map')) {
            echo "Adding approval_note to control_proposal_risk_map.<br />\n";
            $db->exec("
                ALTER TABLE `control_proposal_risk_map`
                ADD COLUMN `approval_note` TEXT NULL AFTER `activated_by`
            ");
        }
    }

    if (table_exists('risk_control_effectiveness')
        && !field_exists_in_table('source_proposal_id', 'risk_control_effectiveness')
    ) {
        echo "Adding source_proposal_id to risk_control_effectiveness.<br />\n";
        $db->exec("
            ALTER TABLE `risk_control_effectiveness`
            ADD COLUMN `source_proposal_id` INT NULL DEFAULT NULL AFTER `status`
        ");
    }

    echo "P6.1b control lifecycle schema ready.<br />\n";
}

if (!function_exists('field_exists_in_table')) {
    function field_exists_in_table($field, $table) {

        // Open the database connection
        $db = db_open();

        // Query the field of the table
        $stmt = $db->prepare("
            SELECT
                1
            FROM
                information_schema.columns
            WHERE
                table_schema = :database
                AND table_name = :table
                AND column_name = :field;
        ");
        $database = DB_DATABASE; //Have to make a variable as bindParam can't take parameter by reference
        $stmt->bindParam(":database", $database, PDO::PARAM_STR);
        $stmt->bindParam(":table", $table, PDO::PARAM_STR);
        $stmt->bindParam(":field", $field, PDO::PARAM_STR);
        $stmt->execute();

        // Fetch the results
        $results = $stmt->rowCount();

        // Close the database connection
        db_close($db);

        return $results;
    }
}

if (!function_exists('table_exists')) {
    function table_exists($table) {

        // Open the database connection
        $db = db_open();

        // Query the schema for the table
        $database = DB_DATABASE; //Have to make a variable as bindParam can't take parameter by reference
        $stmt = $db->prepare("SELECT table_name FROM information_schema.tables WHERE table_schema = :database AND table_name = :table;");
        $stmt->bindParam(":database", $database, PDO::PARAM_STR);
        $stmt->bindParam(":table", $table, PDO::PARAM_STR);
        $stmt->execute();

        // Fetch the results
        $results = $stmt->fetchAll();

        // Close the database connection
        db_close($db);

        return count($results) > 0;
    }
}

global $releases;
$releases = [
    "20140728-001",
    "20141013-001",
    "20141129-001",
    "20141214-001",
    "20150202-001",
    "20150321-001",
    "20150531-001",
    "20150729-001",
    "20150920-001",
    "20150928-001",
    "20150930-001",
    "20151108-001",
    "20151219-001",
    "20160124-001",
    "20160331-001",
    "20160612-001",
    "20161023-001",
    "20161030-001",
    "20161122-001",
    "20170102-001",
    "20170108-001",
    "20170312-001",
    "20170416-001",
    "20170614-001",
    "20170723-001",
    "20170724-001",
    "20180104-001",
    "20180301-001",
    "20180527-001",
    "20180627-001",
    "20180812-001",
    "20180814-001",
    "20180830-001",
    "20180916-001",
    "20181103-001",
    "20190105-001",
    "20190210-001",
    "20190331-001",
    "20190630-001",
    "20190930-001",
    "20191130-001",
    "20200328-001",
    "20200401-001",
    "20200711-001",
    "20201005-001",
    "20201106-001",
    "20201123-001",
    "20210121-001",
    "20210305-001",
    "20210625-001",
    "20210630-001",
    "20210713-001",
    "20210802-001",
    "20210806-001",
    "20210930-001",
    "20211010-001",
    "20211027-001",
    "20211115-001",
    "20211230-001",
    "20220122-001",
    "20220306-001",
    "20220401-001",
    "20220527-001",
    "20220701-001",
    "20220823-001",
    "20220909-001",
    "20221013-001",
    "20230106-001",
    "20230331-001",
    "20231006-001",
    "20231103-001",
    "20240102-001",
    "20240205-001",
    "20240315-001",
    "20240318-001",
    "20240603-001",
    "20240726-001",
    "20240818-001",
    "20240819-001",
    "20240909-001",
    "20240923-001",
    "20240927-001",
    "20240930-001",
    "20241106-001",
    "20241113-001",
    "20241209-001",
    "20250326-001",
    "20250411-001",
    "20250411-002",
    "20250411-003",
    "20250210-001",
    "20250212-001",
    "20250212-002",
    "20250222-001",
    "20250223-001",
    "20250224-001",
    "20250224-002",
    "20250326-001",
    "20260515-001",
    "20260515-002",
    "20260515-003",
    "20260529-001",
    "20260529-002",
    "20260529-003",
    "20260529-004",
    "20260529-005",
    "20260529-006",
    "20260601-001",
    "20260602-001",
    "20260603-001",
    "20260603-002",
    "20260603-003",
    "20260603-004",
    "20260603-005",
    "20260603-006",
    "20260603-007",
    "20260603-008",
    "20260603-009",
    "20260603-010",
    "20260603-011",
    "20260603-012",
    "20260603-013",
    "20260609-001",
    "20260610-001",
    "20260611-001",
    "20260612-001",
    "20260613-001",
    "20260614-001",
    "20260615-001",
    "20260616-001",
    "20260617-001",
    "20260618-001",
    "20260619-001",
    "20260620-001",
    "20260621-001",
    "20260622-001",
    "20260623-001",
    "20260624-001",
    "20260625-001",
    "20260626-001",
    "20260627-001",
    "20260628-001",
    "20260629-001",
    "20260630-001",
    "20260701-001",
    "20260702-001",
    "20260703-001",
    "20260704-001",
    "20260705-001",
    "20260706-001",
    "20260707-001",
    "20260708-001",
    "20260709-001",
    "20260710-001",
    "20260711-001",
    "20260712-001",
    "20260713-001",
    "20260714-001",
    "20260715-001",
    "20260716-001",
    "20260717-001",
    "20260718-001",
    "20260719-001",
    "20260720-001",
    "20260721-001",
    "20260722-001",
    "20260723-001",
    "20260724-001",
    "20260725-001",
    "20260726-001",
    "20260727-001",
    "20260728-001",
    "20260729-001",
    "20260730-001",
    "20260731-001",
    "20260732-001",
    "20260733-001",
    "20260734-001",
    "20260735-001",
    "20260736-001",
    "20260737-001",
    "20260738-001",
    "20260739-001",
    "20260740-001",
    "20260741-001",
    "20260742-001",
    "20260743-001",
    "20260744-001",
    "20260745-001",
    "20260746-001",
    "20260747-001",
    "20260748-001",
    "20260749-001",
    "20260750-001",
    "20260751-001",
    "20260752-001",
    "20260753-001",
    "20260754-001",
    "20260755-001",
    "20260756-001",
    "20260757-001",
    "20260758-001",
    "20260759-001",
    "20260760-001",
    "20260761-001",
    "20260762-001",
    "20260763-001",
    "20260764-001",
    "20260765-001",
    "20260766-001",
    "20260767-001",
    "20260768-001",
    "20260769-001",
    "20260770-001",
    "20260771-001",
    "20260772-001",
    "20260773-001",
    "20260774-001",
    "20260775-001",
    "20260776-001",
    "20260777-001",
    "20260778-001",
    "20260779-001",
    "20260780-001",
    "20260781-001",
    "20260782-001",
    "20260783-001",
    "20260784-001",
    "20260785-001",
    "20260786-001",
    "20260787-001",
    "20260788-001",
    "20260789-001",
    "20260790-001",
];

/*************************
 * FUNCTION: GET API KEY *
 *************************/
function get_api_key()
{
    // Open the database connection
    $db = db_open();

    // Query the database
    $stmt = $db->prepare("SELECT value FROM `settings` WHERE `name`='api_key'");
    $stmt->execute();

    // Store the list in the array
    $array = $stmt->fetchAll();

    // Close the database connection
    db_close($db);

    // If the array is empty
    if (empty($array))
    {
        // Return false
        return false;
    }
    else return $array[0]['value'];
}

/*****************************
 * FUNCTION: CHECK VALID KEY *
 *****************************/
function check_valid_key($key) {
    
    $db_api_key = get_api_key();
    //If the key is set and correct
    if ($db_api_key && $key == $db_api_key) {
        return true;
    }
    
    return false;
}

/****************************
 * FUNCTION: UPGRADE LOGOUT *
 ****************************/
function upgrade_logout()
{
    // Deny access
    $_SESSION["access"] = "denied";

    // Reset the session data
    $_SESSION = array();


    // Send a Set-Cookie to invalidate the session cookie
    if (ini_get("session.use_cookies"))
    {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], $params['secure'], isset($params['httponly']));
    }

    // Destroy the session
    session_destroy();

    // Redirect to the upgrade login form
    header( 'Location: upgrade.php' );
}

/********************************
 * FUNCTION: DISPLAY LOGIN FORM *
 ********************************/
function display_login_form()
{
    global $lang;
    global $escaper;

    echo "
        <h3>Upgrade the SimpleRisk Database</h3>
        <div class='card'>
            <form class='loginForm' action='' method='post' name='authenticate'>
                <div class='card-body'>
                    <h4 class='card-title'>" . $escaper->escapeHtml($lang['LogInHere']) . ":</h4>
                    <div class='form-group'>
                        <label>" . $escaper->escapeHtml($lang['Username']) . "</label>
                        <input type='text' class='form-control user' id='user' name='user' required/>
                    </div>
                    <div class='form-group'>
                        <label>" . $escaper->escapeHtml($lang['Password']) . "</label>
                        <input type='password' class='form-control pass' id='pass' name='pass' required/>
                    </div>
                    <div class='form-group justify-content-end'>
                        <div>
                            <button type='reset' class='btn btn-dark'>" . $escaper->escapeHtml($lang['Reset']) . "</button>
                            <button type='submit' class='btn btn-submit' name='submit' value='submit'>" . $escaper->escapeHtml($lang['Login']) . "</button>
                        </div>
                    </div>
                </div>
            </form>
        </div>
    ";
}

/**********************************
 * FUNCTION: DISPLAY UPGRADE INFO *
 **********************************/
function display_upgrade_info()
{

    global $escaper;

    echo "
        <div class='card' style='margin-top: 43.8px;'>
            <div class='card-body'>
    ";

    // Get the current application version
    $app_version = current_version("app");

    echo "
                <p>The current application version is: " . $escaper->escapeHtml($app_version) . "</p>
    ";

    // Get the current database version
    $db_version = current_version("db");

    echo "
                <p>The current database version is: " . $escaper->escapeHtml($db_version) . "</p>
                <p>This script will ugprade your database to the next version of SimpleRisk.  Please make sure you have backed up your database before proceeding.  Click &quot;CONTINUE&quot; to begin.</p>
                <form name='upgrade_database' method='post' action=''>
                    <button type='submit' name='upgrade_database' class='btn btn-dark float-end'>CONTINUE</button>
                </form>
            </div>
        </div>
    ";
}

/**************************************
 * FUNCTION: CONVERT TABLES TO INNODB *
 **************************************/
function convert_tables_to_innodb()
{
    // Connect to the database
    $db = db_open();

    // Find tables that are not InnoDB
    $stmt = $db->prepare("SELECT `table_name` AS table_name FROM `information_schema`.`tables` WHERE `table_schema` = '" . DB_DATABASE . "' AND `ENGINE` != 'InnoDB';");
    $stmt->execute();

    // Store the list in the array
    $array = $stmt->fetchAll();

    // For each table that is not InnoDB
    foreach ($array as $value)
    {
        // Get the table name
        $table_name = $value['table_name'];

        // We cannot convert the session table due to id characters
        if ($table_name != "sessions")
        {
            // Change the table to InnoDB
            $stmt = $db->prepare("ALTER TABLE `" . $table_name . "` ENGINE=InnoDB;");
            $stmt->execute();
        }
    }

    // Disconnect from the database
    db_close($db);
}

/************************************
 * FUNCTION: CONVERT TABLES TO UTF8 *
 ************************************/
function convert_tables_to_utf8()
{
    // Connect to the database
    $db = db_open();

    // Find tables that are not InnoDB (utf8mb4)
    $stmt = $db->prepare("SELECT `table_name` as table_name FROM `information_schema`.`tables` WHERE `table_schema` = '" . DB_DATABASE . "' AND `TABLE_COLLATION` != 'utf8mb4_general_ci';");
    $stmt->execute();

    // Store the list in the array
    $array = $stmt->fetchAll();

    // For each table that is not InnoDB
    foreach ($array as $value)
    {
        // Get the table name
        $table_name = $value['table_name'];

        // Change the table to InnoDB
        $stmt = $db->prepare("ALTER TABLE `" . $table_name . "` CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci;");
        $stmt->execute();
    }

    // Disconnect from the database
    db_close($db);
}

/**************************
 * FUNCTION: CHECK GRANTS *
 **************************/
function check_grants($db)
{
    $stmt = $db->prepare("SHOW GRANTS FOR CURRENT_USER;");
    $stmt->execute();
    $array = $stmt->fetchAll();

    // Set the values to false
    $select = false;
    $insert = false;
    $update = false;
    $delete = false;
    $create = false;
    $drop = false;
    $alter = false;
    $references = false;
    $index = false;
    $all = false;

    // For each row of the array
    foreach ($array as $value)
    {
        $string = $value[0];

        // Match SELECT statement
        $regex_pattern = "/SELECT/";
        if (preg_match($regex_pattern, $string))
        {
            $select = true;
        }

        // Match INSERT statement
        $regex_pattern = "/INSERT/";
        if (preg_match($regex_pattern, $string))
        {
                $insert = true;
        }

        // Match UPDATE statement
        $regex_pattern = "/UPDATE/";
        if (preg_match($regex_pattern, $string))
        {
                $update = true;
        }

        // Match DELETE statement
        $regex_pattern = "/DELETE/";
        if (preg_match($regex_pattern, $string))
        {
                $delete = true;
        }

        // Match CREATE statement
        $regex_pattern = "/CREATE/";
        if (preg_match($regex_pattern, $string))
        {
                $create = true;
        }

        // Match DROP statement
        $regex_pattern = "/DROP/";
        if (preg_match($regex_pattern, $string))
        {
                $drop = true;
        }

        // Match ALTER statement
        $regex_pattern = "/ALTER/";
        if (preg_match($regex_pattern, $string))
        {
                $alter = true;
        }

        // Match REFERENCES statement
        $regex_pattern = "/REFERENCES/";
        if (preg_match($regex_pattern, $string))
        {
            $references = true;
        }

        // Match INDEX statement
        $regex_pattern = "/INDEX/";
        if (preg_match($regex_pattern, $string))
        {
            $index = true;
        }

        // Match ALL statement
        $regex_pattern = "/ALL/";
        if (preg_match($regex_pattern, $string))
        {
            $all = true;
        }
    }

    // If the grants include all values
    if ($select && $insert && $update && $delete && $create && $drop && $alter && $references && $index)
    {
        return true;
    }
    // If the grant includes the all value
    else if ($all)
    {
        return true;
    }
    else return false;
}

/*************************************
 * FUNCTION: UPDATE DATABASE VERSION *
 *************************************/
function update_database_version($db, $version_to_upgrade, $version_upgrading_to)
{
    // Update the database version information
    echo "Updating the database version information.<br />\n";

    // If the version upgrading to is in the proper YYYYMMDD-VVV format
    // This will prevent us from changing the version while still upgrading the database in test environments
    if (preg_match("/^\d{8}-\d{3}$/", $version_upgrading_to) !== false)
    {
        // Go ahead and update the db version
        $stmt = $db->prepare("UPDATE `settings` SET `value` = '" . $version_upgrading_to . "' WHERE `settings`.`name` = 'db_version' AND `settings`.`value` = '" . $version_to_upgrade . "' LIMIT 1 ;");
        $stmt->execute();
    }
}

/**************************************
 * FUNCTION: UPGRADE FROM 20140728001 *
 **************************************/
function upgrade_from_20140728001($db)
{
    // Database version to upgrade
    $version_to_upgrade = '20140728-001';

    // Database version upgrading to
    $version_upgrading_to = '20141013-001';

    echo "Beginning SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";

    // Creating a table to store supporting documentation files
    echo "Creating a table to store supporting documentation files.<br />\n";
    $stmt = $db->prepare("CREATE TABLE IF NOT EXISTS files(id INT NOT NULL AUTO_INCREMENT, risk_id INT NOT NULL, name VARCHAR(100) NOT NULL, unique_name VARCHAR(30) NOT NULL, type VARCHAR(30) NOT NULL, size INT NOT NULL, timestamp timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP, user INT NOT NULL, content BLOB NOT NULL, PRIMARY KEY(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8;");
    $stmt->execute();

    // Strip slashes from user table entries
    echo "Stripping slashes from the user table entries.<br />\n";
    $stmt = $db->prepare("SELECT value, name, email, username FROM user");
    $stmt->execute();
    $array = $stmt->fetchAll();
    foreach ($array as $value)
    {
        $stmt = $db->prepare("UPDATE user SET name=:name, email=:email, username=:username WHERE value=:value");
        $stmt->bindParam(":value", $value['value']);
        $stmt->bindParam(":name", stripslashes($value['name']));
        $stmt->bindParam(":email", stripslashes($value['email']));
        $stmt->bindParam(":username", stripslashes($value['username']));
        $stmt->execute();
    }

    // Strip slashes from closures table entries
    echo "Stripping slashes from the closures table entries.<br />\n";
    $stmt = $db->prepare("SELECT id, close_reason, note FROM closures");
    $stmt->execute();
    $array = $stmt->fetchAll();
    foreach ($array as $value){
        $stmt = $db->prepare("UPDATE closures SET close_reason=:close_reason, note=:note WHERE id=:id");
        $stmt->bindParam(":id", $value['id']);
        $stmt->bindParam(":close_reason", stripslashes($value['close_reason']));
        $stmt->bindParam(":note", stripslashes($value['note']));
        $stmt->execute();
    }

    // Strip slashes from risks table entries
    echo "Stripping slashes from the risks table entries.<br />\n";
    $stmt = $db->prepare("SELECT id, subject, reference_id, control_number, location, assessment, notes FROM risks");
    $stmt->execute();
    $array = $stmt->fetchAll();
    foreach ($array as $value)
    {
        $stmt = $db->prepare("UPDATE risks SET subject=:subject, reference_id=:reference_id, control_number=:control_number, location=:location, assessment=:assessment, notes=:notes WHERE id=:id");
        $stmt->bindParam(":id", $value['id']);
        $stmt->bindParam(":subject", stripslashes($value['subject']));
        $stmt->bindParam(":reference_id", stripslashes($value['reference_id']));
        $stmt->bindParam(":control_number", stripslashes($value['control_number']));
        $stmt->bindParam(":location", stripslashes($value['location']));
        $stmt->bindParam(":assessment", stripslashes($value['assessment']));
        $stmt->bindParam(":notes", stripslashes($value['notes']));
        $stmt->execute();
    }

    // Strip slashes from comments table entries
    echo "Stripping slashes from the comments table entries.<br />\n";
    $stmt = $db->prepare("SELECT id, comment FROM comments");
    $stmt->execute();
    $array = $stmt->fetchAll();
    foreach ($array as $value)
    {        
        $comments = stripslashes($value['comment']);

        $stmt = $db->prepare("UPDATE comments SET comment=:comment WHERE id=:id");
        $stmt->bindParam(":id", $value['id']);
        $stmt->bindParam(":comment", $comments);
        $stmt->execute();
    }

    // Strip slashes from mitigations table entries
    echo "Stripping slashes from the mitigations table entries.<br />\n";
    $stmt = $db->prepare("SELECT id, planning_strategy, mitigation_effort, current_solution, security_requirements, security_recommendations FROM mitigations");
    $stmt->execute();
    $array = $stmt->fetchAll();
    foreach ($array as $value)
    {
        $planning_strategy    = stripslashes($value['planning_strategy']);
        $mitigation_effort    = stripslashes($value['mitigation_effort']);
        $current_solution    = stripslashes($value['current_solution']);
        $security_requirements = stripslashes($value['security_requirements']);
        $security_recommendations = stripslashes($value['security_recommendations']);

        $stmt = $db->prepare("UPDATE mitigations SET planning_strategy=:planning_strategy, mitigation_effort=:mitigation_effort, current_solution=:current_solution, security_requirements=:security_requirements, security_recommendations=:security_recommendations WHERE id=:id");
        $stmt->bindParam(":id", $value['id']);
        $stmt->bindParam(":planning_strategy", $planning_strategy);
        $stmt->bindParam(":mitigation_effort", $mitigation_effort);
        $stmt->bindParam(":current_solution", $current_solution);
        $stmt->bindParam(":security_requirements", $security_requirements);
        $stmt->bindParam(":security_recommendations", $security_recommendations);
        $stmt->execute();
    }

    // Strip slashes from mgmt_reviews table entries
    echo "Stripping slashes from the mgmt_reviews table entries.<br />\n";
    $stmt = $db->prepare("SELECT id, review, next_step, comments FROM mgmt_reviews");
    $stmt->execute();
    $array = $stmt->fetchAll();
    foreach ($array as $value)
    {
        $review        = stripslashes($value['review']);
        $next_step    = stripslashes($value['next_step']);
        $comments    = stripslashes($value['comments']);

        $stmt = $db->prepare("UPDATE mgmt_reviews SET review=:review, next_step=:next_step, comments=:comments WHERE id=:id");
        $stmt->bindParam(":id", $value['id']);
        $stmt->bindParam(":review", $review);
        $stmt->bindParam(":next_step", $next_step);
        $stmt->bindParam(":comments", $comments);
        $stmt->execute();
    }   

    // Update the database version
    update_database_version($db, $version_to_upgrade, $version_upgrading_to);

    echo "Finished SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";
}

/**************************************
 * FUNCTION: UPGRADE FROM 20141013001 *
 **************************************/
function upgrade_from_20141013001($db)
{
        // Database version to upgrade
        $version_to_upgrade = '20141013-001';
        
        // Database version upgrading to
        $version_upgrading_to = '20141129-001';

    echo "Beginning SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";

    // Set the default value for the last_login field in the user table
    echo "Setting a default value for the last_login field in the user table.<br />\n";
    $stmt = $db->prepare("ALTER TABLE `user` MODIFY `last_login` datetime DEFAULT NULL;");
    $stmt->execute();

    // Set the default value for the mitigation_id field in the risks table
    echo "Setting a default value for the mitigation_id field in the risks table.<br />\n";
    $stmt = $db->prepare("ALTER TABLE `risks` MODIFY `mitigation_id` int(11) DEFAULT NULL;");
    $stmt->execute();

    // Make sure that the Unassigned Risks project is ID 0
    echo "Setting the \"Unassigned Risks\" project to ID 0.<br />\n";
    $stmt = $db->prepare("UPDATE `projects` SET value=0 WHERE name='Unassigned Risks'");
    $stmt->execute();

    // Add Transfer as a risk planning strategy
    echo "Adding \"Transfer\" as a risk planning strategy.<br />\n";
    if (defined('LANG_DEFAULT'))
    {
        if (LANG_DEFAULT == "en")
        {
            $stmt = $db->prepare("INSERT INTO planning_strategy (`name`) VALUES ('Transfer');");
        }
        else if (LANG_DEFAULT == "es")
        {
            $stmt = $db->prepare("INSERT INTO planning_strategy (`name`) VALUES ('Transferencia');");
        }
        else if (LANG_DEFAULT == "bp")
        {
            $stmt = $db->prepare("INSERT INTO planning_strategy (`name`) VALUES ('Transferência');");
        }
        else
        {
            $stmt = $db->prepare("INSERT INTO planning_strategy (`name`) VALUES ('Transfer');");
        }
    }
    else
    {
        $stmt = $db->prepare("INSERT INTO planning_strategy (`name`) VALUES ('Transfer');");
    }
    $stmt->execute();

        // Update the database version
        update_database_version($db, $version_to_upgrade, $version_upgrading_to);

    echo "Finished SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";
}

/**************************************
 * FUNCTION: UPGRADE FROM 20141129001 *
 **************************************/
function upgrade_from_20141129001($db)
{
        // Database version to upgrade
        $version_to_upgrade = '20141129-001';

        // Database version upgrading to
        $version_upgrading_to = '20141214-001';

    echo "Beginning SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";

        // Set the default value for the mitigation_id field in the risks table
        echo "Setting a default value for the mitigation_id field in the risks table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `risks` MODIFY `mitigation_id` int(11) DEFAULT 0;");
        $stmt->execute();

        // Correct any mitigation_id values of null
        echo "Correcting any mitigation_id values of NULL.<br />\n";
        $stmt = $db->prepare("UPDATE `risks` SET mitigation_id = 0 WHERE mitigation_id IS NULL;");
        $stmt->execute();

        // Update the database version
        update_database_version($db, $version_to_upgrade, $version_upgrading_to);

    echo "Finished SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";
}

/**************************************
 * FUNCTION: UPGRADE FROM 20141214001 *
 **************************************/
function upgrade_from_20141214001($db)
{
    // Database version to upgrade
    $version_to_upgrade = '20141214-001';
    
    // Database version upgrading to
    $version_upgrading_to = '20150202-001';

    echo "Beginning SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";

    // Add the field to track asset management permission
    if (!field_exists_in_table('asset', 'user')) {
        echo "Adding a field to track asset management permissions.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `user` ADD asset tinyint(1) DEFAULT 0 NOT NULL AFTER lang;");
        $stmt->execute();
    }

    // Give admin users asset management permissions
    echo "Giving admin users asset management permissions.<br />\n";
    $stmt = $db->prepare("UPDATE `user` SET asset='1' WHERE admin='1';");
    $stmt->execute();

    // Add the asset tracking table
    echo "Adding the table to track assets.<br />\n";
    $stmt = $db->prepare("CREATE TABLE IF NOT EXISTS `assets` (id int(11) AUTO_INCREMENT PRIMARY KEY, ip VARCHAR(15), name VARCHAR(200) NOT NULL UNIQUE, created TIMESTAMP DEFAULT NOW()) ENGINE=InnoDB DEFAULT CHARSET=utf8;");
    $stmt->execute();

    // Add table to track risk to asset tagging
    echo "Adding table to track risk to asset tagging.<br />\n";
    $stmt = $db->prepare("CREATE TABLE IF NOT EXISTS `risks_to_assets` (risk_id int(11), asset VARCHAR(200) NOT NULL, UNIQUE(risk_id,asset)) ENGINE=InnoDB DEFAULT CHARSET=utf8;");
    $stmt->execute();

    // Add a table for scoring methods
    echo "Adding a table for scoring methods.<br />\n";
    $stmt = $db->prepare("CREATE TABLE IF NOT EXISTS `scoring_methods` (value int(11) AUTO_INCREMENT PRIMARY KEY, name VARCHAR(20)) ENGINE=InnoDB DEFAULT CHARSET=utf8;");
    $stmt->execute();

    // Add scoring methods to table
    echo "Adding scoring methods to scoring methods table.<br />\n";
    $stmt = $db->prepare("INSERT INTO `scoring_methods` VALUES ('1', 'Classic'), ('2', 'CVSS'), ('3', 'DREAD'), ('4', 'OWASP'), ('5', 'Custom');");
    $stmt->execute();

        // Update the database version
        update_database_version($db, $version_to_upgrade, $version_upgrading_to);

    echo "Finished SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";
}

/**************************************
 * FUNCTION: UPGRADE FROM 20150202001 *
 **************************************/
function upgrade_from_20150202001($db)
{
    // Database version to upgrade
    $version_to_upgrade = '20150202-001';

    // Database version upgrading to
    $version_upgrading_to = '20150321-001';

    echo "Beginning SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";

    // Increase the size of the name column of the settings table
    echo "Increasing the size of the settings table name column to hold 50 characters.<br />\n";
    $stmt = $db->prepare("ALTER TABLE `settings` MODIFY `name` varchar(50) NOT NULL;");
    $stmt->execute();

    // Increase the size of the value column of the settings table
    echo "Increasing the size of the settings table value column to hold 200 characters.<br />\n";
    $stmt = $db->prepare("ALTER TABLE `settings` MODIFY `value` varchar(200) NOT NULL;");
        $stmt->execute();

        // Set the default value for the mitigation_id field in the risks table to 0 instead of null
        echo "Setting the default value for the mitigation_id field in the risks table to 0.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `risks` MODIFY `mitigation_id` int(11) DEFAULT 0;");
        $stmt->execute();

    // Update risks with mitigation_id of null to 0
    echo "Updating risks with a mitigation_id of null to 0.<br />\n";
    $stmt = $db->prepare("UPDATE `risks` SET `mitigation_id` = 0 WHERE mitigation_id is null;");
    $stmt->execute();

        // Update the database version
        update_database_version($db, $version_to_upgrade, $version_upgrading_to);

    echo "Finished SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";
}

/**************************************
 * FUNCTION: UPGRADE FROM 20150321001 *
 **************************************/
function upgrade_from_20150321001($db)
{
        // Database version to upgrade
        $version_to_upgrade = '20150321-001';

        // Database version upgrading to
        $version_upgrading_to = '20150531-001';

    echo "Beginning SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";

    // Get the value for the low review level
    $stmt = $db->prepare("SELECT value FROM review_levels WHERE name = 'Low'");
    $stmt->execute();
    $array = $stmt->fetchAll();
    $low_value = $array[0]['value'];

    // Add a new Insignificant review level
    echo "Adding a new Insignificant review level.<br />\n";
    $stmt = $db->prepare("INSERT INTO `review_levels` VALUE (:low_value, 'Insignificant');");
    $stmt->bindParam(":low_value", $low_value, PDO::PARAM_INT);
    $stmt->execute();

    // Get the value for the high review level
    $stmt = $db->prepare("SELECT value FROM review_levels WHERE name = 'High'");
    $stmt->execute();
        $array = $stmt->fetchAll();
        $high_value = $array[0]['value'];

    // Add a new Very High review level
    echo "Adding a new Very High review level.<br />\n";
    $stmt = $db->prepare("INSERT INTO `review_levels` VALUE (:high_value, 'Very High');");
    $stmt->bindParam(":high_value", $high_value, PDO::PARAM_INT);
        $stmt->execute();

    // Modify the risk levels table to allow for two places to the left of the decimal
    echo "Modifying the risk levels table to allow for two places to the left of the decimal.<br />\n";
    $stmt = $db->prepare("ALTER TABLE `risk_levels` MODIFY `value` decimal(3,1) NOT NULL;");
    $stmt->execute();

    // Add a new Very High risk level
    echo "Adding a new Very High risk level.<br />\n";
    $stmt = $db->prepare("INSERT INTO `risk_levels` VALUE (10.1, 'Very High');");
    $stmt->execute();

    // Add an id column to the review levels table
    if (!field_exists_in_table('id', 'review_levels')) {
        echo "Adding an id column to the review levels table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `review_levels` ADD id int(11) DEFAULT 0 NOT NULL FIRST;");
        $stmt->execute();
    }

    // Set default ids for the review levels table
    echo "Setting default ids for the review levels table.<br />\n";
    $stmt = $db->prepare("UPDATE `review_levels` SET id = 1 WHERE name = 'Very High';");
    $stmt->execute();
    $stmt = $db->prepare("UPDATE `review_levels` SET id = 2 WHERE name = 'High';");
        $stmt->execute();
    $stmt = $db->prepare("UPDATE `review_levels` SET id = 3 WHERE name = 'Medium';");
        $stmt->execute();
    $stmt = $db->prepare("UPDATE `review_levels` SET id = 4 WHERE name = 'Low';");
        $stmt->execute();
    $stmt = $db->prepare("UPDATE `review_levels` SET id = 5 WHERE name = 'Insignificant';");
        $stmt->execute();
    
    // Add a new Very High user responsibility
    if (!field_exists_in_table('review_veryhigh', 'user')) {
        echo "Adding a new Very High user responsibility.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `user` ADD review_veryhigh tinyint(1) NOT NULL DEFAULT '0' AFTER `admin`;");
        $stmt->execute();
    }

    // Give admin users ability to review Very High risks
    echo "Giving admin users the ability to review Very High risks.<br />\n";
    $stmt = $db->prepare("UPDATE `user` SET review_veryhigh='1' WHERE admin='1';");
    $stmt->execute();

    // Add a new Insignificant user responsibility
    if (!field_exists_in_table('review_insignificant', 'user')) {
        echo "Adding a new Insignificant user responsibility.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `user` ADD review_insignificant tinyint(1) NOT NULL DEFAULT '0' AFTER `review_low`;");
        $stmt->execute();
    }

    // Give admin users ability to review Insignificant risks
    echo "Giving admin users the ability to review Insignificant risks.<br />\n";
    $stmt = $db->prepare("UPDATE `user` SET review_insignificant='1' WHERE admin='1';");
    $stmt->execute();

    // Create a random id for this SimpleRisk instance
    echo "Creating a random instance identifier.<br />\n";
    $instance_id = generate_token(50);
    $stmt = $db->prepare("INSERT INTO `settings` VALUES ('instance_id', :instance_id)");
    $stmt->bindParam(":instance_id", $instance_id, PDO::PARAM_STR, 50);
    $stmt->execute();

    // Update the database version
    update_database_version($db, $version_to_upgrade, $version_upgrading_to);

    echo "Finished SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";
}

/**************************************
 * FUNCTION: UPGRADE FROM 20150531001 *
 **************************************/
function upgrade_from_20150531001($db)
{
    // Database version to upgrade
    $version_to_upgrade = '20150531-001';

    // Database version upgrading to
    $version_upgrading_to = '20150729-001';

    echo "Beginning SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";

    // Create a new file type table
    echo "Creating a new table to track upload file types.<br />\n";
    $stmt = $db->prepare("CREATE TABLE IF NOT EXISTS `file_types` (`value` int(11) NOT NULL AUTO_INCREMENT, `name` varchar(100) NOT NULL, PRIMARY KEY (`value`)) ENGINE=InnoDB DEFAULT CHARSET=utf8;");
    $stmt->execute();

    // Add default file types
    echo "Adding default upload file types.<br />\n";
    $stmt = $db->prepare("INSERT INTO `file_types` VALUES (1,'image/gif'),(2,'image/jpg'),(3,'image/png'),(4,'image/x-png'),(5,'image/jpeg'),(6,'application/x-pdf'),(7,'application/vnd.openxmlformats-officedocument.wordprocessingml.document'),(8,'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'),(9,'application/zip'),(10,'text/rtf'),(11,'application/octet-stream'),(12,'text/plain'),(13,'text/xml'),(14,'text/comma-separated-values'),(15,'application/vnd.ms-excel'),(16,'application/msword'),(17,'application/x-gzip'),(18,'application/force-download'),(19,'application/pdf');");
    $stmt->execute();

    // Set maximum upload file size
    echo "Setting maximum upload file size.<br />\n";
    $stmt = $db->prepare("INSERT INTO `settings` VALUE ('max_upload_size', '5120000');");
    $stmt->execute();

    // Change file content from blob to longblob
    echo "Changing file content type in database from BLOB to LONGBLOB.<br />\n";
    $stmt = $db->prepare("ALTER TABLE `files` MODIFY `content` longblob NOT NULL;");
    $stmt->execute();

    // Add a mitigation_team field to the mitigations table
    if (!field_exists_in_table('mitigation_team', 'mitigations')) {
        echo "Adding a mitigation_team field to the mitigations table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `mitigations` ADD mitigation_team int(11) NOT NULL AFTER mitigation_effort;");
        $stmt->execute();
    }

    // If the batch asset file exists
    if (file_exists(realpath(__DIR__ . '/../assets/batch.php')))
    {
        // Delete the batch asset file
        echo "Deleting the batch asset management file.<br />\n";
    $file = realpath(__DIR__ . '/../assets/batch.php');
    $success = delete_file($file);
        if (!$success)
        {
            echo "<font color=\"red\"><b>Could not delete the batch asset management file.  You can manually delete it here: " . realpath(__DIR__ . '/../assets/batch.php') . "</b></font><br />\n";
        }
    }

    // Add a value column to the assets table
    if (!field_exists_in_table('value', 'assets')) {
        echo "Adding a value column to the assets table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `assets` ADD value int(11) DEFAULT 5 AFTER name;");
        $stmt->execute();
    }

    // Add a setting to show not registered
    echo "Adding a setting to show SimpleRisk is not registered.<br />\n";
    $stmt = $db->prepare("INSERT INTO `settings` (name, value) VALUES ('registration_registered', 0)");
    $stmt->execute();

    // Update the database version
    update_database_version($db, $version_to_upgrade, $version_upgrading_to);

    echo "Finished SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";
}

/**************************************
 * FUNCTION: UPGRADE FROM 20150729001 *
 **************************************/
function upgrade_from_20150729001($db)
{
    // Database version to upgrade
    $version_to_upgrade = '20150729-001';

    // Database version upgrading to
    $version_upgrading_to = '20150920-001';

    echo "Beginning SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";

    // Create a setting for password policy
    echo "Enabling the new password policy.<br />\n";
    $stmt = $db->prepare("INSERT INTO `settings` (name, value) VALUES ('pass_policy_enabled', 1)");
    $stmt->execute();

    // Set the default number of characters required to 8
    echo "Setting the default number of characters required to 8.<br />\n";
    $stmt = $db->prepare("INSERT INTO `settings` (name, value) VALUES ('pass_policy_min_chars', 8)");
    $stmt->execute();

    // Set the alpha characters to required
    echo "Setting Alpha characters to required.<br />\n";
    $stmt = $db->prepare("INSERT INTO `settings` (name, value) VALUES ('pass_policy_alpha_required', 1)");
    $stmt->execute();

    // Set the upper case characters to required
    echo "Setting Upper Case characters to required.<br />\n";
    $stmt = $db->prepare("INSERT INTO `settings` (name, value) VALUES ('pass_policy_upper_required', 1)");
    $stmt->execute();

    // Set the lower case characters to required
    echo "Setting Lower Case characters to required.<br />\n";
    $stmt = $db->prepare("INSERT INTO `settings` (name, value) VALUES ('pass_policy_lower_required', 1)");
    $stmt->execute();

    // Set the digits to required
    echo "Setting Digits to required.<br />\n";
    $stmt = $db->prepare("INSERT INTO `settings` (name, value) VALUES ('pass_policy_digits_required', 1)");
    $stmt->execute();

    // Set the special characters to required
    echo "Setting Special Characters to required.<br />\n";
    $stmt = $db->prepare("INSERT INTO `settings` (name, value) VALUES ('pass_policy_special_required', 1)");
    $stmt->execute();

    // Set the mgmt_review field default value to null
    echo "Setting the mgmt_review field's default value to null.<br />\n";
    $stmt = $db->prepare("ALTER TABLE `risks` MODIFY `mgmt_review` int(11) DEFAULT NULL;");
    $stmt->execute();

    // Set the close_id field default value to null
    echo "Setting the close_id field's default value to null.<br />\n";
    $stmt = $db->prepare("ALTER TABLE `risks` MODIFY `close_id` int(11) DEFAULT NULL;");
    $stmt->execute();

    // Update the database version
    update_database_version($db, $version_to_upgrade, $version_upgrading_to);

    echo "Finished SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";
}

/**************************************
 * FUNCTION: UPGRADE FROM 20150920001 *
 **************************************/
function upgrade_from_20150920001($db)
{
        // Database version to upgrade
    $version_to_upgrade = '20150920-001';

        // Database version upgrading to
    $version_upgrading_to = '20150928-001';

    echo "Beginning SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";

        // Set the mgmt_review field default value to null
        echo "Setting the mgmt_review field's default value to null.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `risks` MODIFY `mgmt_review` int(11) DEFAULT 0;");
        $stmt->execute();

    // Correct for bug in setting of mgmt_review in previous release
    echo "Updating mgmt_review for risks submitted since previous release.<br />\n";
    $stmt = $db->prepare("UPDATE `risks` SET `mgmt_review`=0 WHERE `mgmt_review` IS NULL;");
    $stmt->execute();

    // Update the database version
    update_database_version($db, $version_to_upgrade, $version_upgrading_to);

    echo "Finished SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";
}

/**************************************
 * FUNCTION: UPGRADE FROM 20150928001 *
 **************************************/
function upgrade_from_20150928001($db)
{
        // Database version to upgrade
        $version_to_upgrade = '20150928-001';

        // Database version upgrading to
        $version_upgrading_to = '20150930-001';

        echo "Beginning SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";

        // Update the database version
        update_database_version($db, $version_to_upgrade, $version_upgrading_to);

        echo "Finished SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";
}

/**************************************
 * FUNCTION: UPGRADE FROM 20150930001 *
 **************************************/
function upgrade_from_20150930001($db)
{
    // Database version to upgrade
    $version_to_upgrade = '20150930-001';

    // Database version upgrading to
    $version_upgrading_to = '20151108-001';

    echo "Beginning SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";

    // Set the user_id field default value to 0
    echo "Setting the user_id field's default value to null.<br />\n";
    $stmt = $db->prepare("ALTER TABLE `audit_log` MODIFY `user_id` int(11) DEFAULT 0 NOT NULL;");
    $stmt->execute();

    // Increase the size of the subject field to 300
    echo "Increasing the size of the subject field to 300 characters.<br />\n";
    $stmt = $db->prepare("ALTER TABLE `risks` MODIFY `subject` varchar(300) NOT NULL;");
    $stmt->execute();

    // Add a location field for assets
    if (!field_exists_in_table('location', 'assets')) {
        echo "Adding a location field for assets.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `assets` ADD location int(11) NOT NULL AFTER value;");
        $stmt->execute();
    }

    // Add a team field for assets
    if (!field_exists_in_table('team', 'assets')) {
        echo "Adding a team field for assets.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `assets` ADD team int(11) NOT NULL AFTER location;");
        $stmt->execute();
    }

    // If the manage asset file exists
    if (file_exists(realpath(__DIR__ . '/../assets/manage.php')))
    {
        // Delete the manage asset file
        echo "Deleting the asset management file.<br />\n";
        $file = realpath(__DIR__ . '/../assets/manage.php');
        $success = delete_file($file);
        if (!$success)
        {
            echo "<font color=\"red\"><b>Could not delete the asset management file.  You can manually delete it here: " . realpath(__DIR__ . '/../assets/manage.php') . "</b></font><br />\n";
        }
    }

    // If the asset valuation file exists
    if (file_exists(realpath(__DIR__ . '/../assets/valuation.php')))
    {
        // Delete the asset valuation file
        echo "Deleting the asset valuation file.<br />\n";
        $file = realpath(__DIR__ . '/../assets/valuation.php');
        $success = delete_file($file);
        if (!$success)
        {
            echo "<font color=\"red\"><b>Could not delete the asset valuation file.  You can manually delete it here: " . realpath(__DIR__ . '/../assets/valuation.php') . "</b></font><br />\n";
        }
    }

    // Create the asset values table
    echo "Creating the asset values table.<br />\n";
    $stmt = $db->prepare("CREATE TABLE IF NOT EXISTS `asset_values` (`id` int(11) NOT NULL, `min_value` int(11) NOT NULL, `max_value` int(11) DEFAULT NULL, PRIMARY KEY (`id`)) ENGINE=InnoDB DEFAULT CHARSET=utf8;");
    $stmt->execute();

    // Add initial asset values
    echo "Adding initial asset values.<br />\n";
    $stmt = $db->prepare("INSERT INTO `asset_values` VALUES ('1','0','100000'),('2','100001','200000'),('3','200001','300000'),('4','300001','400000'),('5','400001','500000'),('6','500001','600000'),('7','600001','700000'),('8','700001','800000'),('9','800001','900000'),('10','900001','1000000');");
    $stmt->execute();

    // Set the default asset valuation
    echo "Setting the default asset valuation.<br />\n";
    $stmt = $db->prepare("INSERT INTO `settings` VALUES ('default_asset_valuation', '5');");
    $stmt->execute();

    // Add a mitigation_owner field to the mitigations table
    if (!field_exists_in_table('mitigation_owner', 'mitigations')) {
        echo "Adding a mitigation_owner field to the mitigations table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `mitigations` ADD mitigation_owner int(11) NOT NULL AFTER mitigation_effort;");
        $stmt->execute();
    }

    // Add a mitigation_cost field to the mitigations table
    if (!field_exists_in_table('mitigation_cost', 'mitigations')) {
        echo "Adding a mitigation_cost field to the mitigations table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `mitigations` ADD mitigation_cost int(11) NOT NULL DEFAULT 1 AFTER mitigation_effort;");
        $stmt->execute();
    }

    // Update the database version
    update_database_version($db, $version_to_upgrade, $version_upgrading_to);

    echo "Finished SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";
}

/**************************************
 * FUNCTION: UPGRADE FROM 20151108001 *
 **************************************/
function upgrade_from_20151108001($db)
{
    // Database version to upgrade
    $version_to_upgrade = '20151108-001';

    // Database version upgrading to
    $version_upgrading_to = '20151219-001';

    echo "Beginning SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";

    // Add an asset_id field to the risks_to_assets table
    if (!field_exists_in_table('asset_id', 'risks_to_assets')) {
        echo "Adding an asset_id field to the risks_to_assets table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `risks_to_assets` ADD COLUMN `asset_id` int(11) NOT NULL AFTER risk_id;");
        $stmt->execute();
    }

    // Delete orphaned entries in the assets table
    echo "Deleting orphaned entries in the assets table.<br />\n";
    $stmt = $db->prepare("DELETE FROM `risks_to_assets` WHERE asset NOT IN (SELECT a.name FROM assets a);");
    $stmt->execute();

    // Map the asset id for risks_to_assets
    echo "Mapping the asset_id value in the risks_to_assets table.<br />\n";
    $stmt = $db->prepare("UPDATE `risks_to_assets` INNER JOIN `assets` ON `assets`.name = `risks_to_assets`.asset SET `risks_to_assets`.asset_id = `assets`.id;");
    $stmt->execute();

    // Set the file table default risk_id to 0
    echo "Setting the file table default risk_id to 0.<br />\n";
    $stmt = $db->prepare("ALTER TABLE `files` MODIFY `risk_id` int(11) DEFAULT 0;");
    $stmt->execute();

    // Add a type field to the file table
    if (!field_exists_in_table('view_type', 'files')) {
        echo "Adding a type field to the file table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `files` ADD COLUMN `view_type` int(11) DEFAULT 1 AFTER `risk_id`;");
        $stmt->execute();
    }

    // Add a new status table
    echo "Adding a new status table.<br />\n";
    $stmt = $db->prepare("CREATE TABLE IF NOT EXISTS `status` (value int(11) AUTO_INCREMENT PRIMARY KEY, name VARCHAR(50)) ENGINE=InnoDB DEFAULT CHARSET=utf8;");
    $stmt->execute();

    // Add new custom statuses
    echo "Adding new custom statuses.<br />\n";
    if (defined('LANG_DEFAULT'))
        {
                if (LANG_DEFAULT == "en")
                {
                        $stmt = $db->prepare("INSERT INTO status (`name`) VALUES ('New'), ('Mitigation Planned'), ('Mgmt Reviewed'), ('Closed'), ('Reopened'), ('Untreated'), ('Treated');");
                }
                else if (LANG_DEFAULT == "es")
                {
                        $stmt = $db->prepare("INSERT INTO status (`name`) VALUES ('Nuevo'), ('Mitigación de Planificación'), ('Gestión Comentado'), ('Cerrado'), ('Reabierto'), ('Sin Tratar'), ('Tratada');");
                }
                else if (LANG_DEFAULT == "bp")
                {
                        $stmt = $db->prepare("INSERT INTO status (`name`) VALUES ('Novo'), ('Mitigação Planejado'), ('Gestão Avaliado'), ('Fechadas'), ('Reaberta'), ('Não Tratada'), ('Tratado');");
                }
        else
        {
            $stmt = $db->prepare("INSERT INTO status (`name`) VALUES ('New'), ('Mitigation Planned'), ('Mgmt Reviewed'), ('Closed'), ('Reopened'), ('Untreated'), ('Treated');");
        }
        }
        else
        {
                $stmt = $db->prepare("INSERT INTO status (`name`) VALUES ('New'), ('Mitigation Planned'), ('Mgmt Reviewed'), ('Closed'), ('Reopened'), ('Untreated'), ('Treated');");
        }
    $stmt->execute();

        // Update the database version
        update_database_version($db, $version_to_upgrade, $version_upgrading_to);

        echo "Finished SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";
}

/**************************************
 * FUNCTION: UPGRADE FROM 20151219001 *
 **************************************/
function upgrade_from_20151219001($db)
{
        // Database version to upgrade
        $version_to_upgrade = '20151219-001';

        // Database version upgrading to
        $version_upgrading_to = '20160124-001';

        echo "Beginning SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";

    // Add a new currency setting
    echo "Adding a new currency setting.<br />\n";
    add_setting("currency", "$");

    // Add a risk source table
    echo "Adding a new risk source table.<br />\n";
    $stmt = $db->prepare("CREATE TABLE IF NOT EXISTS `source` (value int(11) AUTO_INCREMENT PRIMARY KEY, name VARCHAR(50) NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8;");
        $stmt->execute();

        // Add new custom statuses
        echo "Adding new risk sources.<br />\n";
        if (defined('LANG_DEFAULT'))
        {
                if (LANG_DEFAULT == "en")
                {
                        $stmt = $db->prepare("INSERT INTO source (`name`) VALUES ('People'), ('Process'), ('System'), ('External');");
                }
                else if (LANG_DEFAULT == "es")
                {
                        $stmt = $db->prepare("INSERT INTO source (`name`) VALUES ('Gente'), ('Proceso'), ('Sistema'), ('Externo');");
                }
                else if (LANG_DEFAULT == "bp")
                {
                        $stmt = $db->prepare("INSERT INTO source (`name`) VALUES ('Pessoas'), ('Processo'), ('Sistema'), ('Externo');");
                }
        else
        {
            $stmt = $db->prepare("INSERT INTO source (`name`) VALUES ('People'), ('Process'), ('System'), ('External');");
        }
        }
        else
        {
                $stmt = $db->prepare("INSERT INTO source (`name`) VALUES ('People'), ('Process'), ('System'), ('External');");
        }
        $stmt->execute();

        // Add a source column to the risks table
        if (!field_exists_in_table('source', 'risks')) {
            echo "Adding a source column to the risks table.<br />\n";
            $stmt = $db->prepare("ALTER TABLE `risks` ADD source int(11) NOT NULL AFTER location;");
            $stmt->execute();
        }

        // Update the database version
        update_database_version($db, $version_to_upgrade, $version_upgrading_to);

        echo "Finished SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";
}

/**************************************
 * FUNCTION: UPGRADE FROM 20160124001 *
 **************************************/
function upgrade_from_20160124001($db)
{
    // Database version to upgrade
    $version_to_upgrade = '20160124-001';

    // Database version upgrading to
    $version_upgrading_to = '20160331-001';

    echo "Beginning SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";

    // Delete old extra versions from settings table
    echo "Deleting old extra versions from settings table.<br />\n";
    $stmt = $db->prepare("DELETE FROM `settings` WHERE name='custom_auth_version';");
    $stmt->execute();
    $stmt = $db->prepare("DELETE FROM `settings` WHERE name='notifications_version';");
    $stmt->execute();
    $stmt = $db->prepare("DELETE FROM `settings` WHERE name='team_separation_version';");
    $stmt->execute();
    $stmt = $db->prepare("DELETE FROM `settings` WHERE name='import_export_version';");
    $stmt->execute();

    // Add the field to track assessments permission
    if (!field_exists_in_table('assessments', 'user')) {
        echo "Adding a field to track assessments permissions.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `user` ADD assessments tinyint(1) DEFAULT 0 NOT NULL AFTER lang;");
        $stmt->execute();
    }

    // Give admin users assessments permissions
    echo "Giving admin users assessments permissions.<br />\n";
    $stmt = $db->prepare("UPDATE `user` SET assessments='1' WHERE admin='1';");
    $stmt->execute();

    // Add the assessment tracking table
    echo "Adding the table to track assessments.<br />\n";
    $stmt = $db->prepare("CREATE TABLE IF NOT EXISTS `assessments` (id int(11) AUTO_INCREMENT PRIMARY KEY, name VARCHAR(200) NOT NULL, created TIMESTAMP DEFAULT NOW()) ENGINE=InnoDB DEFAULT CHARSET=utf8;");
    $stmt->execute();

    // Add the assessment questions table
    echo "Adding the table to track assessment questions.<br />\n";
    $stmt = $db->prepare("CREATE TABLE IF NOT EXISTS `assessment_questions` (`id` int(11) AUTO_INCREMENT PRIMARY KEY, `assessment_id` int(11) NOT NULL, `question` VARCHAR(1000) NOT NULL, `order` int(11) NOT NULL DEFAULT '999999') ENGINE=InnoDB DEFAULT CHARSET=utf8;");
    $stmt->execute();

    // Add the assessment answers table
    echo "Adding the table to track assessment answers.<br />\n";
    $stmt = $db->prepare("CREATE TABLE IF NOT EXISTS `assessment_answers` (`id` int(11) AUTO_INCREMENT PRIMARY KEY, `assessment_id` int(11) NOT NULL, `question_id` int(11) NOT NULL, `answer` VARCHAR(200) NOT NULL, `submit_risk` tinyint(1) DEFAULT 0 NOT NULL, `risk_subject` VARCHAR(200) NOT NULL, `risk_score` int(11) NOT NULL, `risk_owner` int(11), `assets` VARCHAR(200), `order` int(11) NOT NULL DEFAULT '999999') ENGINE=InnoDB DEFAULT CHARSET=utf8;");
    $stmt->execute();

    // Add the pending risks table
    echo "Adding the table to track pending risks.<br />\n";
    $stmt = $db->prepare("CREATE TABLE IF NOT EXISTS `pending_risks` (`id` int(11) AUTO_INCREMENT PRIMARY KEY, `assessment_id` int(11) NOT NULL, `subject` varchar(300) NOT NULL, `score` int(11) NOT NULL, `owner` int(11), `asset` varchar(200), `submission_date` TIMESTAMP DEFAULT NOW()) ENGINE=InnoDB DEFAULT CHARSET=utf8;");
    $stmt->execute();

    // Add the Critical Security Controls assessment
    //require_once(realpath(__DIR__ . '/assessments.php'));
    critical_security_controls_assessment();

    // Add PHPMailer settings
    echo "Adding PHPMailer settings.<br />\n";
    $stmt = $db->prepare("INSERT INTO `settings` VALUES ('phpmailer_transport', 'sendmail');");
    $stmt->execute();
    $stmt = $db->prepare("INSERT INTO `settings` VALUES ('phpmailer_from_email', 'noreply@simplerisk.com');");
    $stmt->execute();
    $stmt = $db->prepare("INSERT INTO `settings` VALUES ('phpmailer_from_name', 'SimpleRisk');");
    $stmt->execute();
    $stmt = $db->prepare("INSERT INTO `settings` VALUES ('phpmailer_replyto_email', 'noreply@simplerisk.com');");
    $stmt->execute();
    $stmt = $db->prepare("INSERT INTO `settings` VALUES ('phpmailer_replyto_name', 'SimpleRisk');");
    $stmt->execute();
    $stmt = $db->prepare("INSERT INTO `settings` VALUES ('phpmailer_host', 'smtp1.example.com');");
    $stmt->execute();
    $stmt = $db->prepare("INSERT INTO `settings` VALUES ('phpmailer_smtpauth', 'false');");
    $stmt->execute();
    $stmt = $db->prepare("INSERT INTO `settings` VALUES ('phpmailer_username', 'user@example.com');");
    $stmt->execute();
    $stmt = $db->prepare("INSERT INTO `settings` VALUES ('phpmailer_password', 'secret');");
    $stmt->execute();
    $stmt = $db->prepare("INSERT INTO `settings` VALUES ('phpmailer_smtpsecure', 'none');");
    $stmt->execute();
    $stmt = $db->prepare("INSERT INTO `settings` VALUES ('phpmailer_port', '587');");
    $stmt->execute();

        // Update the database version
        update_database_version($db, $version_to_upgrade, $version_upgrading_to);

        echo "Finished SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";
}

/**************************************
 * FUNCTION: UPGRADE FROM 20160331001 *
 **************************************/
function upgrade_from_20160331001($db)
{
        // Database version to upgrade
        $version_to_upgrade = '20160331-001';

        // Database version upgrading to
        $version_upgrading_to = '20160612-001';

        echo "Beginning SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";


        // Update the assessment answers table to use a blob for the risk subject
        echo "Updating the assessment answers table to use a blob for the risk subject.<br />\n";
    $stmt = $db->prepare("ALTER TABLE `assessment_answers` MODIFY `risk_subject` blob NOT NULL;");
        $stmt->execute();

        // Update the pending risks table to use a blob for the subject
    echo "Updating the pending risks table to use a blob for the subject.<br />\n";
    $stmt = $db->prepare("ALTER TABLE `pending_risks` MODIFY `subject` blob NOT NULL;");
        $stmt->execute();

    // Update the user table to use a blob for the username
    echo "Updating the user table to use a blob for the username.<br />\n";
    $stmt = $db->prepare("ALTER TABLE `user` MODIFY `username` blob NOT NULL;");
    $stmt->execute();

    // Update the user table to use a blob for the email
    echo "Updating the user table to use a blob for the email.<br />\n";
    $stmt = $db->prepare("ALTER TABLE `user` MODIFY `email` blob NOT NULL;");
    $stmt->execute();

    // Update the language table to have 5 character names
    echo "Updating the language table to have 5 character names.<br />\n";
    $stmt = $db->prepare("ALTER TABLE `languages` MODIFY `name` varchar(5) NOT NULL;");
    $stmt->execute();

    // Add new language translations
    echo "Adding new language translations.<br />\n";
    $stmt = $db->prepare("INSERT INTO `languages` (name, full) VALUES ('ar','Arabic'), ('ca', 'Catalan'), ('cs', 'Czech'), ('da', 'Danish'), ('de', 'German'), ('el', 'Greek'), ('fi', 'Finnish'), ('fr', 'French'), ('he', 'Hebrew'), ('hi', 'Hindi'), ('hu', 'Hungarian'), ('it', 'Italian'), ('ja', 'Japanese'), ('ko', 'Korean'), ('nl', 'Dutch'), ('no', 'Norwegian'), ('pl', 'Polish'), ('pt', 'Portuguese'), ('ro', 'Romanian'), ('ru', 'Russian'), ('sr', 'Serbian'), ('sv', 'Swedish'), ('tr', 'Turkish'), ('uk', 'Ukranian'), ('vi', 'Vietnamese'), ('zh-CN', 'Chinese Simplified'), ('zh-TW', 'Chinese Traditional');");
    $stmt->execute();

        // Update the database version
        update_database_version($db, $version_to_upgrade, $version_upgrading_to);

        echo "Finished SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";
}

/**************************************
 * FUNCTION: UPGRADE FROM 20160612001 *
 **************************************/
function upgrade_from_20160612001($db)
{
    // Database version to upgrade
    $version_to_upgrade = '20160612-001';

    // Database version upgrading to
    $version_upgrading_to = '20161023-001';

    echo "Beginning SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";

    // Find all risks with a status of Closed and no closures entry
    echo "Searching for risks with a status of Closed and no closures entry.<br />\n";
    $stmt = $db->prepare("SELECT * FROM `risks` WHERE status=\"Closed\" AND close_id = 0;");
    $stmt->execute();
    $array = $stmt->fetchAll();

    // For each risk
    foreach ($array as $risk)
    {
        $id = $risk['id'];
        $risk_id = risk_get_display_id((int) $id);
        $status = "Closed";
        $close_reason = "";
        $note = "";
        
        // Close the risk
        close_risk($risk_id, $_SESSION['uid'], $status, $close_reason, $note);
        echo "Created a closures entry for risk ID " . $risk_id . ".<br />\n";
    }

    // Update the database version
    update_database_version($db, $version_to_upgrade, $version_upgrading_to);

    echo "Finished SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";
}

/**************************************
 * FUNCTION: UPGRADE FROM 20161023001 *
 **************************************/
function upgrade_from_20161023001($db)
{
    // Database version to upgrade
    $version_to_upgrade = '20161023-001';

    // Database version upgrading to
    $version_upgrading_to = '20161030-001';

    echo "Beginning SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";

    // Update the database version
    update_database_version($db, $version_to_upgrade, $version_upgrading_to);

    echo "Finished SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";
}

/**************************************
 * FUNCTION: UPGRADE FROM 20161030001 *
 **************************************/
function upgrade_from_20161030001($db)
{
    // Database version to upgrade
    $version_to_upgrade = '20161030-001';

    // Database version upgrading to
    $version_upgrading_to = '20161122-001';

    echo "Beginning SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";

    // Create a setting for strict user validation
    echo "Enabling the new strict user validation policy.<br />\n";
    $stmt = $db->prepare("INSERT IGNORE INTO `settings` (name, value) VALUES ('strict_user_validation', 1)");
    $stmt->execute();

    // Update the user table to allow for a 5 character lang value
    echo "Updating the user table to use a 5 character lang value.<br />\n";
    $stmt = $db->prepare("ALTER TABLE `user` MODIFY `lang` VARCHAR(5) DEFAULT null;");
    $stmt->execute();

    // Update the database version
    update_database_version($db, $version_to_upgrade, $version_upgrading_to);

    echo "Finished SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";
}

/***************************************
 * FUNCTION: UPGRADE FROM 20161122-001 *
 ***************************************/
function upgrade_from_20161122001($db)
{
    // Database version to upgrade
    $version_to_upgrade = '20161122-001';

    // Database version upgrading to
    $version_upgrading_to = '20170102-001';

    echo "Beginning SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";

    // Added a new field mitigate planning date to the mitigate table
    if (!field_exists_in_table('planning_date', 'mitigations')) {
        echo "Adding a new field mitigate planning date to the mitigate table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `mitigations` ADD `planning_date` DATE NOT NULL AFTER `submitted_by`;");
        $stmt->execute();
    }

    // Updated user to be able to allow for more teams
    echo "Updating the user to be able to allow for more teams.<br />\n";
    $stmt = $db->prepare("ALTER TABLE `user` MODIFY `teams` VARCHAR(4000) NOT NULL DEFAULT 'none'");
    $stmt->execute();

    // Added a new field, details to the asset table
    if (!field_exists_in_table('details', 'assets')) {
        echo "Adding a new field, details to the asset table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `assets` ADD  `details` LONGTEXT  AFTER `team`;");
        $stmt->execute();
    }

    // Added new rows, pass_policy_min_age, pass_policy_max_age, pass_policy_attempt_lockout, pass_policy_re_use_tracking to the settings table.
    echo "Adding new rows for pass_policy_min_age, pass_policy_max_age, pass_policy_attempt_lockout, pass_policy_re_use_tracking to the settings table. <br />\n";
    $stmt = $db->prepare("INSERT INTO `settings` (name, value) VALUES ('pass_policy_min_age', 0), ('pass_policy_max_age', 0), ('pass_policy_re_use_tracking', 0), ('pass_policy_attempt_lockout', 0), ('pass_policy_attempt_lockout_time', 10);");
    $stmt->execute();


    // Add a table to track password re-use
    echo "Adding the table to track password re-use.<br />\n";
    $stmt = $db->prepare("CREATE TABLE IF NOT EXISTS `user_pass_history` (`id` int(11) AUTO_INCREMENT PRIMARY KEY, `user_id` int(11) NOT NULL, `salt` varchar(20) NOT NULL, `password` binary(60) NOT NULL, `add_date` TIMESTAMP DEFAULT NOW()) ENGINE=InnoDB DEFAULT CHARSET=utf8;");
    $stmt->execute();

    // Add a table to track failed login attempts
    echo "Adding the table to track failed login attempts.<br />\n";
    $stmt = $db->prepare("CREATE TABLE IF NOT EXISTS `failed_login_attempts` (`id` int(11) AUTO_INCREMENT PRIMARY KEY, `expired` TINYINT DEFAULT 0, `user_id` int(11) NOT NULL, `ip` VARCHAR(15) DEFAULT '0.0.0.0', `date` TIMESTAMP DEFAULT NOW()) ENGINE=InnoDB DEFAULT CHARSET=utf8;");
    $stmt->execute();

    // Added last_password_change_date to user table:
    if (!field_exists_in_table('last_password_change_date', 'user')) {
        echo "Adding last_password_change_date to user table. <br />\n";
        $stmt = $db->prepare("ALTER TABLE `user` ADD `last_password_change_date` TIMESTAMP DEFAULT NOW() AFTER `last_login`;");
        $stmt->execute();
    }

    // Set last password change date to current date for all users
    echo "Setting the last password change date to now for all users.<br />\n";
    $stmt = $db->prepare("UPDATE `user` set last_password_change_date=NOW();");
    $stmt->execute();

    // Add lockout to user table
    if (!field_exists_in_table('lockout', 'user')) {
        echo "Adding lockout to user table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `user` ADD `lockout` TINYINT NOT NULL DEFAULT 0 AFTER `enabled`;");
        $stmt->execute();
    }

    // Update the database version
    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";
}

/***************************************
 * FUNCTION: UPGRADE FROM 20170102-001 *
 ***************************************/
function upgrade_from_20170102001($db){
    // Database version to upgrade
    $version_to_upgrade = '20170102-001';

    // Database version upgrading to
    $version_upgrading_to = '20170108-001';

    echo "Beginning SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";

    // Added a new table to track risk score.
    echo "Adding the table to track risk score.<br />\n";
    $stmt = $db->prepare("CREATE TABLE IF NOT EXISTS `risk_scoring_history` (
                          `id` int(11) NOT NULL,
                          `risk_id` int(11) NOT NULL,
                          `calculated_risk` float NOT NULL,
                          `last_update` datetime NOT NULL
                        ) ENGINE=InnoDB DEFAULT CHARSET=utf8;
    ");
    $stmt->execute();

    // Set a primary key to risk score table.
    if (!field_exists_in_table('id', 'risk_scoring_history')) {
        $stmt = $db->prepare("ALTER TABLE `risk_scoring_history` ADD PRIMARY KEY (`id`);");
        $stmt->execute();
    }

    // Set a primary key to auto increment.
    $stmt = $db->prepare("ALTER TABLE `risk_scoring_history` MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;");
    $stmt->execute();

    // Add current risks to the risk_scoring_history table
    echo "Adding current risks to the risk scoring history table.<br />\n";
    $stmt = $db->prepare("SELECT a.id, a.calculated_risk, b.submission_date FROM risk_scoring a JOIN risks b on a.id = b.id;");
    $stmt->execute();
    $array = $stmt->fetchAll();

    // For each item in the array
    foreach ($array as $row)
    {
        $stmt = $db->prepare("INSERT INTO `risk_scoring_history` (`risk_id`, `calculated_risk`, `last_update`) VALUES (:risk_id, :calculated_risk, :last_update);");
        $stmt->bindParam(":risk_id", $row['id'], PDO::PARAM_INT);
        $stmt->bindParam(":calculated_risk", $row['calculated_risk'], PDO::PARAM_STR);
        $stmt->bindParam(":last_update", $row['submission_date'], PDO::PARAM_STR);
        $stmt->execute();
    }

    // Update the database version
    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";
}

/***************************************
 * FUNCTION: UPGRADE FROM 20170108-001 *
 ***************************************/
function upgrade_from_20170108001($db){
    // Database version to upgrade
    $version_to_upgrade = '20170108-001';

    // Database version upgrading to
    $version_upgrading_to = '20170312-001';

    echo "Beginning SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";

    // Set the password reset table to 200 charcter username
    echo "Updating the password reset table to use a 200 character username.<br />\n";
    $stmt = $db->prepare("ALTER TABLE password_reset MODIFY COLUMN username VARCHAR(200);");
        $stmt->execute();

    // Get the list of all reviews with a next review of 0000-00-00 or PAST DUE
    echo "Fixing next_review bug from 20170106-01 release.<br />\n";
    $stmt = $db->prepare("UPDATE mgmt_reviews set next_review = '0000-00-00' WHERE next_review='PAST DUE';");
    $stmt->execute();

    // Updated settings table for value field from varchar(200) to have text type
    echo "Updated settings table for value field to have text type.<br />\n";
    $stmt = $db->prepare("ALTER TABLE `settings` CHANGE `value` `value` TEXT ;");
    $stmt->execute();
    
    // Removed the "on update CURRENT_TIMESTAMP" on mgmt_reviews
    echo "Removed the \"on update CURRENT_TIMESTAMP\" on mgmt_reviews.<br />\n";
    $stmt = $db->prepare("ALTER TABLE `mgmt_reviews` CHANGE `submission_date` `submission_date` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP;");
    $stmt->execute();
    
    // Added color field to risk_levels table.
    if (!field_exists_in_table('color', 'risk_levels')) {
        echo "Added a color field to risk_levels table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `risk_levels` ADD `color` VARCHAR(20) NOT NULL AFTER `name`; ");
        $stmt->execute();
    }

    $stmt = $db->prepare("UPDATE `risk_levels` SET `color` = 'red' WHERE `name` = 'Very High'; ");
    $stmt->execute();
    $stmt = $db->prepare("UPDATE `risk_levels` SET `color` = 'orangered' WHERE `name` = 'High'; ");
    $stmt->execute();
    $stmt = $db->prepare("UPDATE `risk_levels` SET `color` = 'orange' WHERE `name` = 'Medium'; ");
    $stmt->execute();
    $stmt = $db->prepare("UPDATE `risk_levels` SET `color` = 'yellow' WHERE `name` = 'Low'; ");
    $stmt->execute();

    // Update the database version
    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";
}

/***************************************
 * FUNCTION: UPGRADE FROM 20170312-001 *
 ***************************************/
function upgrade_from_20170312001($db){
    // Database version to upgrade
    $version_to_upgrade = '20170312-001';

    // Database version upgrading to
    $version_upgrading_to = '20170416-001';

    echo "Beginning SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";


    // Set the sessions table to use 255 charcter id
    echo "Updating the sessions table to use max 255 characters id.<br />\n";
    $stmt = $db->prepare("ALTER TABLE `sessions` CHANGE `id` `id` VARCHAR(255) NOT NULL;");
    $stmt->execute();

    // Set enable_popup to true by default
    echo "Set enable_popup to true by default.<br />\n";
    $stmt = $db->prepare("INSERT INTO `settings` (`name`, `value`) VALUES ('enable_popup', '1'); ");
    $stmt->execute();

    // Change a next_review field type to DATE
    echo "Change a next_review field type to DATE.<br />\n";
    $stmt = $db->prepare("ALTER TABLE `mgmt_reviews` CHANGE `next_review` `next_review` DATE NOT NULL DEFAULT '0000-00-00'; ");
    $stmt->execute();

    // Update the database version
    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
        echo "Finished SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";
}

/***************************************
 * FUNCTION: UPGRADE FROM 20170416-001 *
 ***************************************/
function upgrade_from_20170416001($db){
        // Database version to upgrade
        $version_to_upgrade = '20170416-001';

        // Database version upgrading to
        $version_upgrading_to = '20170614-001';

        echo "Beginning SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";

    // Set the sessions table to use 255 charcter id
    echo "Updating the sessions table to use max 255 characters id.<br />\n";
    $stmt = $db->prepare("ALTER TABLE `sessions` CHANGE `id` `id` VARCHAR(255) NOT NULL;");
    $stmt->execute();

    // Change the sessions data type to BLOB
    echo "Changing the data field type in the sessions table to BLOB.<br />\n";
    $stmt = $db->prepare("ALTER TABLE `sessions` MODIFY `data` BLOB;");
    $stmt->execute();

    // Add default remember password limit value
    echo "Add default remember password limit value.<br />\n";
    $stmt = $db->prepare("INSERT IGNORE INTO `settings` (`name`, `value`) VALUES ('pass_policy_reuse_limit', '0');");
    $stmt->execute();

    // Add a table to track password history reused
    echo "Adding a table to track password history reused.<br />\n";
    $stmt = $db->prepare("
        CREATE TABLE IF NOT EXISTS `user_pass_reuse_history` (
          `id` int(11) NOT NULL AUTO_INCREMENT,
          `user_id` int(11) NOT NULL,
          `password` binary(60) NOT NULL,
          `counts` int(11) NOT NULL DEFAULT '1', 
          PRIMARY KEY(id)

        ) ENGINE=InnoDB DEFAULT CHARSET=utf8;
    ");
    $stmt->execute();

    // Add new file types
    echo "Add new file types, text/csv, application/csv.<br />\n";
    $stmt = $db->prepare("INSERT INTO `file_types` (`value`, `name`) VALUES (NULL, 'text/csv'), (NULL, 'application/csv');");
    $stmt->execute();

    // Add a new field, `change_password` to user table
    if (!field_exists_in_table('change_password', 'user')) {
        echo "Add a new field, `change_password` to user table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `user` ADD `change_password` TINYINT NOT NULL DEFAULT '0';");
        $stmt->execute();
    }

    // Update the database version
    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";
}

/***************************************
 * FUNCTION: UPGRADE FROM 20170614-001 *
 ***************************************/
function upgrade_from_20170614001($db){
        // Database version to upgrade
        $version_to_upgrade = '20170614-001';

        // Database version upgrading to
        $version_upgrading_to = '20170723-001';

    echo "Beginning SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";

    // Add a new field, mitigation_percent to mitigations table
    if (!field_exists_in_table('mitigation_percent', 'mitigations')) {
        echo "Add a new field, `mitigation_percent` to `mitigations` table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `mitigations` ADD `mitigation_percent` INT NOT NULL;");
        $stmt->execute();
    }

    // Add a new field, custom_display_settings to manage dynamic columns
    if (!field_exists_in_table('custom_display_settings', 'user')) {
        echo "Add a new field, `custom_display_settings` to `user` table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `user` ADD `custom_display_settings` VARCHAR( 1000 ) NOT NULL;");
        $stmt->execute();
    }

    // Add a new setting, default risk score
    echo "Add a new setting, default risk score.<br />\n";
    $stmt = $db->prepare("INSERT IGNORE INTO `settings` (`name`, `value`) VALUES ('default_risk_score', '10');");
    $stmt->execute();

    // Add a new field to risks table
    if (!field_exists_in_table('additional_stakeholders', 'risks')) {
        echo "Add a new field, `additional_stakeholders` to risks table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `risks` ADD `additional_stakeholders` VARCHAR( 500 ) NOT NULL;");
        $stmt->execute();
    }

    // Set NOTIFY_ADDITIONAL_STAKEHOLDERS to true by default
    echo "Set NOTIFY_ADDITIONAL_STAKEHOLDERS to true by default.<br />\n";
    $stmt = $db->prepare("INSERT IGNORE INTO `settings` (`name` ,`value`) VALUES ('NOTIFY_ADDITIONAL_STAKEHOLDERS', 'true');");
    $stmt->execute();

        // Set default checked values for Dynamic Risk Report
        echo "Setting default checked values for Dynamic Risk Report.<br />\n";
        $stmt = $db->prepare("update user set custom_display_settings='[\"id\",\"subject\",\"calculated_risk\",\"submission_date\",\"mitigation_planned\",\"management_review\"]';");
        $stmt->execute();

    // Update the database version
    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";
}

/***************************************
 * FUNCTION: UPGRADE FROM 20170723-001 *
 ***************************************/
function upgrade_from_20170723001($db){
    // Database version to upgrade
    $version_to_upgrade = '20170723-001';

    // Database version upgrading to
    $version_upgrading_to = '20170724-001';

    echo "Beginning SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";

    // Set default checked values for Dynamic Risk Report
    echo "Setting default checked values for Dynamic Risk Report.<br />\n";
    $stmt = $db->prepare("update user set custom_display_settings='[\"id\",\"subject\",\"calculated_risk\",\"submission_date\",\"mitigation_planned\",\"management_review\"]';");
    $stmt->execute();

    // Update the database version
    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";
}

/***************************************
 * FUNCTION: UPGRADE FROM 20170724-001 *
 ***************************************/
function upgrade_from_20170724001($db){
    // Database version to upgrade
    $version_to_upgrade = '20170724-001';

    // Database version upgrading to
    $version_upgrading_to = '20180104-001';

    echo "Beginning SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";

    // Set default all permissions to true for Risks
    echo "Set default all permissions to true for Risks.<br />\n";
    $permissions = array(
        'allow_owner_to_risk'           => 1,
        'allow_ownermanager_to_risk'    => 1,
        'allow_submitter_to_risk'       => 1,
        'allow_team_member_to_risk'     => 1,
        'allow_stakeholder_to_risk'     => 1
    );
    foreach($permissions as $key => $value){
        // Add or Update the permission to risk.
        $stmt = $db->prepare("INSERT IGNORE INTO `settings` SET `name` = :name, `value` = :value ON DUPLICATE KEY UPDATE `value` = :value");
        $stmt->bindParam(":name", $key, PDO::PARAM_STR, 50);
        $stmt->bindParam(":value", $value, PDO::PARAM_INT);
        $stmt->execute();
    }
    
    // Add a field, comment to pending_risks table
    if (!field_exists_in_table('comment', 'pending_risks')) {
        echo "Add a comment field for pending risks.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `pending_risks` ADD `comment` VARCHAR( 500 ) NULL AFTER `asset`; ");
        $stmt->execute();
    }

    // Add a new field, `compliance` to user table
    if (!field_exists_in_table('compliance', 'user')) {
        echo "Adding a new `compliance` permission to the user table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `user` ADD `compliance` TINYINT NOT NULL DEFAULT '0' AFTER `lang`;");
        $stmt->execute();
    }

    // Add a new field, `riskmanagement` to user table
    if (!field_exists_in_table('riskmanagement', 'user')) {
        echo "Adding a new `riskmanagement` permission to the user table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `user` ADD `riskmanagement` TINYINT NOT NULL DEFAULT '1' AFTER `lang`;");
        $stmt->execute();
    }

    // Add a new field, `governance` to user table
    if (!field_exists_in_table('governance', 'user')) {
        echo "Adding a new `governance` permission to the user table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `user` ADD `governance` TINYINT NOT NULL DEFAULT '0' AFTER `lang`;");
        $stmt->execute();
    }

    // Give admin users governance permissions
    echo "Giving admin users governance permissions.<br />\n";
    $stmt = $db->prepare("UPDATE `user` SET governance='1' WHERE admin='1';");
    $stmt->execute();

    // Give admin users compliance permissions
    echo "Giving admin users compliance permissions.<br />\n";
    $stmt = $db->prepare("UPDATE `user` SET compliance='1' WHERE admin='1';");
    $stmt->execute();

    // Create the table to track control frameworks
    echo "Creating the new frameworks table.<br />\n";
    $stmt = $db->prepare("CREATE TABLE IF NOT EXISTS `frameworks` (`value` int(11) NOT NULL AUTO_INCREMENT, `name` blob NOT NULL, `description` blob NOT NULL, `status` int(11) NOT NULL DEFAULT 1, PRIMARY KEY(value))");
    $stmt->execute();

    // Add some common control frameworks
    $stmt = $db->prepare("INSERT INTO `frameworks` (name, description, status) VALUES ('Custom', '', 1), ('HIPAA', 'https://www.hhs.gov/hipaa/index.html', 2),('ISO 27001', 'https://www.iso.org', 2),('PCI DSS 3.2', 'https://www.pcisecuritystandards.org', 2),('Sarbanes-Oxley', 'https://www.sec.gov/about/laws/soa2002.pdf', 2)");
    $stmt->execute();

    // Add some common control frameworks
    if (!field_exists_in_table('order', 'frameworks')) {
        $stmt = $db->prepare("ALTER TABLE `frameworks` ADD `order` INT NOT NULL;");
        $stmt->execute();
    }

    // Update the assessment answers table to accept a float for risk score
    echo "Updating the assessment answers table to accept a float for risk score.<br />\n";
    $stmt = $db->prepare("ALTER TABLE `assessment_answers` MODIFY `risk_score` float NOT NULL;");
    $stmt->execute();

    // Update the pending risks table to accept a float for risk score
    echo "Updating the pending risks table to accept a float for risk score.<br />\n";
    $stmt = $db->prepare("ALTER TABLE `pending_risks` MODIFY `score` float NOT NULL;");
    $stmt->execute();

    // Add the NIST 800-171 Assessment Questionnaire
    echo "Adding the NIST 800-171 assessment questionnaire.<br />\n";
    nist_800_171_assessment();

    // Add the PCI DSS 3.2 Assessment Questionnaire
    echo "Adding the PCI DSS 3.2 assessment questionnaire.<br />\n";
    pci_dss_3_2_assessment();

    // Add the HIPAA (April 2016) Assessment Questionnaire
    echo "Adding the HIPAA (April 2016) assessment questionnaire.<br />\n";
    hipaa_april_2016_assessment();

    // Add the field tracking table
    echo "Adding a field tracking table.<br />\n";
    $stmt = $db->prepare("CREATE TABLE IF NOT EXISTS `fields` (id int(11) AUTO_INCREMENT PRIMARY KEY, name VARCHAR(100) NOT NULL UNIQUE, type VARCHAR(20) NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8;");
    $stmt->execute();

    // Add assessment_answer_id field to pending_risks table.
    if (!field_exists_in_table('assessment_answer_id', 'pending_risks')) {
        echo "Add assessment_answer_id field to pending_risks table.<br />\n";
        $stmt = $db->prepare("
            ALTER TABLE `pending_risks` ADD `assessment_answer_id` INT NOT NULL AFTER `assessment_id`;
        ");
        $stmt->execute();
    }
    
   // Creating a table to store framework controls.
    echo "Creating a table to store framework controls.<br />\n";
    $stmt = $db->prepare("
        CREATE TABLE IF NOT EXISTS `framework_controls` (
          `id` INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
          `short_name` VARCHAR(100) NOT NULL,
          `long_name` BLOB ,
          `description` BLOB ,
          `supplemental_guidance` BLOB,
          `framework_ids` VARCHAR(255) ,
          `control_owner` INT(11) ,
          `control_class` INT(11) ,
          `control_phase` INT(11) ,
          `control_number` VARCHAR(20) ,
          `control_priority` INT(11) ,
          `family` INT(11),
          `submission_date` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8;
    ");
    $stmt->execute();
    
    // Creating a table, control_class.
    echo "Creating a table, control_class.<br />\n";
    $stmt = $db->prepare("
        CREATE TABLE IF NOT EXISTS `control_class` (
          `value` INT PRIMARY KEY,
          `name` MEDIUMTEXT NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8;
    ");
    $stmt->execute();
    
    // Add control class to table
    echo "Adding control classes to control class table.<br />\n";
    $stmt = $db->prepare("
        INSERT INTO `control_class` (`value`, `name`) VALUES ('1', 'Technical'), ('2', 'Operational'), ('3', 'Management');
    ");
    $stmt->execute();
    
    // Creating a table, control_phase.
    echo "Creating a table, control_phase.<br />\n";
    $stmt = $db->prepare("
        CREATE TABLE IF NOT EXISTS `control_phase` (
          `value` INT AUTO_INCREMENT PRIMARY KEY,
          `name` MEDIUMTEXT NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8;
    ");
    $stmt->execute();
    
    // Add control class to table
    echo "Adding control phases to control phase table.<br />\n";
    $stmt = $db->prepare("
        INSERT INTO `control_phase` (`value`, `name`) VALUES ('1', 'Physical'), ('2', 'Procedural'), ('3', 'Technical'), ('4', 'Legal and Regulatory or Compliance');
    ");
    $stmt->execute();
    
    // Creating a table, control_priority.
    echo "Creating a table, control_priority.<br />\n";
    $stmt = $db->prepare("
        CREATE TABLE IF NOT EXISTS `control_priority` (
          `value` INT PRIMARY KEY,
          `name` MEDIUMTEXT NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8;
    ");
    $stmt->execute();
    
    // Add control priorities to table
    echo "Adding control priorities to control priority table.<br />\n";
    $stmt = $db->prepare("
        INSERT INTO `control_priority` (`value`, `name`) VALUES ('1', 'P0'), ('2', 'P1'), ('3', 'P2'), ('4', 'P3');
    ");
    $stmt->execute();
    
    // Creating a table, family.
    echo "Creating a table, family.<br />\n";
    $stmt = $db->prepare("
        CREATE TABLE IF NOT EXISTS `family` (
          `value` INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
          `short_name` MEDIUMTEXT NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8;
    ");
    $stmt->execute();
    
    // Add auto increment to control class table
    echo "Add auto increment to control class table.<br />\n";
    $stmt = $db->prepare("
        ALTER TABLE `control_class` CHANGE `value` `value` INT(11) NOT NULL AUTO_INCREMENT; 
    ");
    $stmt->execute();
    
    // Add auto increment to control priority table
    echo "Add auto increment to control priority table.<br />\n";
    $stmt = $db->prepare("
        ALTER TABLE `control_priority` CHANGE `value` `value` INT(11) NOT NULL AUTO_INCREMENT;
    ");
    $stmt->execute();
    
    // Add mitigation_controls field to `mitigations` table
    if (!field_exists_in_table('mitigation_controls', 'mitigations')) {
        echo "Add mitigation_controls field to `mitigations` table.<br />\n";
        $stmt = $db->prepare("
            ALTER TABLE `mitigations` ADD `mitigation_controls` MEDIUMTEXT;
        ");
        $stmt->execute();
    }

    // Add PHPMailer settings
    echo "Adding PHPMailer setting for SMTP Auto TLS.<br />\n";
    $stmt = $db->prepare("INSERT INTO `settings` VALUES ('phpmailer_smtpautotls', 'true');");
    $stmt->execute();
    
    // Create framework controls test table
    echo "Creating framework controls test table.<br />\n";
    $stmt = $db->prepare("
        CREATE TABLE IF NOT EXISTS `framework_control_tests` (
          `id` int(11) NOT NULL AUTO_INCREMENT,
          `tester` int(11) NOT NULL,
          `test_frequency` int(11) NOT NULL DEFAULT '0',
          `last_date` date NOT NULL,
          `next_date` date NOT NULL,
          `name` MEDIUMTEXT NOT NULL,
          `objective` MEDIUMTEXT NOT NULL,
          `test_steps` MEDIUMTEXT NOT NULL,
          `approximate_time` int(11) NOT NULL,
          `expected_results` MEDIUMTEXT NOT NULL,
          `framework_control_id` int(11) NOT NULL,
          `desired_frequency` int(11) DEFAULT NULL,
          `status` int(11) NOT NULL DEFAULT '1',
          `created_at` DATE NULL DEFAULT NULL,
          PRIMARY KEY (`id`),
          UNIQUE KEY `id` (`id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8 ;
    ");
    $stmt->execute();
    
    // Add parent field to frameworks
    if (!field_exists_in_table('parent', 'frameworks')) {
        echo "Adding parent field to frameworks.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `frameworks` ADD `parent` INT NOT NULL AFTER `value`;");
        $stmt->execute();
    }
    
    // Add last_audit_date, next_audit_date, desired_frequency field to frameworks
    if (!field_exists_in_table('last_audit_date', 'frameworks')) {
        echo "Adding last_audit_date field to frameworks.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `frameworks` ADD `last_audit_date` DATE;");
        $stmt->execute();
    }
    if (!field_exists_in_table('next_audit_date', 'frameworks')) {
        echo "Adding next_audit_date field to frameworks.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `frameworks` ADD `next_audit_date` DATE;");
        $stmt->execute();
    }
    if (!field_exists_in_table('desired_frequency', 'frameworks')) {
        echo "Adding desired_frequency field to frameworks.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `frameworks` ADD `desired_frequency` INT;");
        $stmt->execute();
    }    
    
    // Add last_audit_date, next_audit_date, desired_frequency field to framework_controls
    if (!field_exists_in_table('last_audit_date', 'framework_controls')) {
        echo "Adding last_audit_date field to framework_controls.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `framework_controls` ADD `last_audit_date` DATE;");
        $stmt->execute();
    }
    if (!field_exists_in_table('next_audit_date', 'framework_controls')) {
        echo "Adding next_audit_date field to framework_controls.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `framework_controls` ADD `next_audit_date` DATE;");
        $stmt->execute();
    }
    if (!field_exists_in_table('desired_frequency', 'framework_controls')) {
        echo "Adding desired_frequency field to framework_controls.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `framework_controls` ADD `desired_frequency` INT;");
        $stmt->execute();
    }
    if (!field_exists_in_table('status', 'framework_controls')) {
        echo "Adding status field to framework_controls.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `framework_controls` ADD `status` INT NOT NULL DEFAULT '1';");
        $stmt->execute();
    }

    // Create `framework_control_test_audits` table
    echo "Creating `framework_control_test_audits` table.<br />\n";
    $stmt = $db->prepare("
        CREATE TABLE IF NOT EXISTS `framework_control_test_audits` (
          `id` int(11) NOT NULL AUTO_INCREMENT PRIMARY KEY,
          `test_id` int(11) NOT NULL,
          `tester` int(11) NOT NULL,
          `test_frequency` int(11) NOT NULL DEFAULT '0',
          `last_date` date NOT NULL,
          `next_date` date NOT NULL,
          `name` mediumtext NOT NULL,
          `objective` mediumtext NOT NULL,
          `test_steps` mediumtext NOT NULL,
          `approximate_time` int(11) NOT NULL,
          `expected_results` mediumtext NOT NULL,
          `framework_control_id` int(11) NOT NULL,
          `desired_frequency` int(11) DEFAULT NULL,
          `status` int(11) NOT NULL DEFAULT '1',
          `created_at` datetime NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8;
    ;");
    $stmt->execute();
    
    // Create a framework_control_test_results table
    echo "Create a framework_control_test_results table.<br />\n";
    $stmt = $db->prepare("
        CREATE TABLE IF NOT EXISTS `framework_control_test_results` (
          `id` int(11) NOT NULL AUTO_INCREMENT PRIMARY KEY,
          `test_audit_id` int(11) NOT NULL,
          `test_result` varchar(50) NOT NULL,
          `summary` text NOT NULL,
          `test_date` date NOT NULL,
          `submitted_by` int(11) NOT NULL,
          `submission_date` datetime NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8;
    ");
    $stmt->execute();
    
    // Create a compliance files table
    echo "Create a compliance files table.<br />\n";
    $stmt = $db->prepare("
        CREATE TABLE IF NOT EXISTS `compliance_files` (
          `id` int(11) NOT NULL AUTO_INCREMENT PRIMARY KEY,
          `ref_id` int(11) DEFAULT '0',
          `ref_type` varchar(100) DEFAULT '',
          `name` varchar(100) NOT NULL,
          `unique_name` varchar(30) NOT NULL,
          `type` varchar(30) NOT NULL,
          `size` int(11) NOT NULL,
          `timestamp` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
          `user` int(11) NOT NULL,
          `content` longblob NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8;
    ");
    $stmt->execute();
    
    // Create a test comments table
    echo "Create a test comments table.<br />\n";
    $stmt = $db->prepare("
        CREATE TABLE IF NOT EXISTS `framework_control_test_comments` (
          `id` int(11) NOT NULL AUTO_INCREMENT PRIMARY KEY,
          `test_audit_id` int(11) NOT NULL,
          `date` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
          `user` int(11) NOT NULL,
          `comment` mediumtext NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8; 
    ");
    $stmt->execute();

    // Add a log_type field
    if (!field_exists_in_table('log_type', 'audit_log')) {
        echo "Adding a log_type field.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `audit_log` ADD `log_type` VARCHAR(100) NOT NULL ;");
        $stmt->execute();
    }

    // Set the timestamp not to update on update
    echo "Setting the timestamp for the audit_log not to update on update.<br />\n";
    $stmt = $db->prepare("ALTER TABLE `audit_log` CHANGE `timestamp` `timestamp` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP;");
    $stmt->execute();

    // Add values to log_type filed of current logs
    echo "Updating values to log_type filed of current logs.<br />\n";
    $stmt = $db->prepare("UPDATE `audit_log` SET `log_type`='risk';");
    $stmt->execute();

    // Create assessment_scoring table
    echo "Creating assessment_scoring table.<br />\n";
    $stmt = $db->prepare("
        CREATE TABLE IF NOT EXISTS `assessment_scoring` (
          `id` int(11) NOT NULL AUTO_INCREMENT,
          `scoring_method` int(11) NOT NULL,
          `calculated_risk` float NOT NULL,
          `CLASSIC_likelihood` float NOT NULL DEFAULT '5',
          `CLASSIC_impact` float NOT NULL DEFAULT '5',
          `CVSS_AccessVector` varchar(3) NOT NULL DEFAULT 'N',
          `CVSS_AccessComplexity` varchar(3) NOT NULL DEFAULT 'L',
          `CVSS_Authentication` varchar(3) NOT NULL DEFAULT 'N',
          `CVSS_ConfImpact` varchar(3) NOT NULL DEFAULT 'C',
          `CVSS_IntegImpact` varchar(3) NOT NULL DEFAULT 'C',
          `CVSS_AvailImpact` varchar(3) NOT NULL DEFAULT 'C',
          `CVSS_Exploitability` varchar(3) NOT NULL DEFAULT 'ND',
          `CVSS_RemediationLevel` varchar(3) NOT NULL DEFAULT 'ND',
          `CVSS_ReportConfidence` varchar(3) NOT NULL DEFAULT 'ND',
          `CVSS_CollateralDamagePotential` varchar(3) NOT NULL DEFAULT 'ND',
          `CVSS_TargetDistribution` varchar(3) NOT NULL DEFAULT 'ND',
          `CVSS_ConfidentialityRequirement` varchar(3) NOT NULL DEFAULT 'ND',
          `CVSS_IntegrityRequirement` varchar(3) NOT NULL DEFAULT 'ND',
          `CVSS_AvailabilityRequirement` varchar(3) NOT NULL DEFAULT 'ND',
          `DREAD_DamagePotential` int(11) DEFAULT '10',
          `DREAD_Reproducibility` int(11) DEFAULT '10',
          `DREAD_Exploitability` int(11) DEFAULT '10',
          `DREAD_AffectedUsers` int(11) DEFAULT '10',
          `DREAD_Discoverability` int(11) DEFAULT '10',
          `OWASP_SkillLevel` int(11) DEFAULT '10',
          `OWASP_Motive` int(11) DEFAULT '10',
          `OWASP_Opportunity` int(11) DEFAULT '10',
          `OWASP_Size` int(11) DEFAULT '10',
          `OWASP_EaseOfDiscovery` int(11) DEFAULT '10',
          `OWASP_EaseOfExploit` int(11) DEFAULT '10',
          `OWASP_Awareness` int(11) DEFAULT '10',
          `OWASP_IntrusionDetection` int(11) DEFAULT '10',
          `OWASP_LossOfConfidentiality` int(11) DEFAULT '10',
          `OWASP_LossOfIntegrity` int(11) DEFAULT '10',
          `OWASP_LossOfAvailability` int(11) DEFAULT '10',
          `OWASP_LossOfAccountability` int(11) DEFAULT '10',
          `OWASP_FinancialDamage` int(11) DEFAULT '10',
          `OWASP_ReputationDamage` int(11) DEFAULT '10',
          `OWASP_NonCompliance` int(11) DEFAULT '10',
          `OWASP_PrivacyViolation` int(11) DEFAULT '10',
          `Custom` float DEFAULT '10',
          PRIMARY KEY (`id`),
          UNIQUE KEY `id` (`id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8 AUTO_INCREMENT=1 ;
    ");
    $stmt->execute();

    // Add assessment_scoring_id field to assessment_answers table
    if (!field_exists_in_table('assessment_scoring_id', 'assessment_answers')) {
        echo "Adding assessment_scoring_id field to assessment_answers table. <br />\n";
        $stmt = $db->prepare("ALTER TABLE `assessment_answers` ADD `assessment_scoring_id` INT NOT NULL AFTER `risk_score` ");
        $stmt->execute();
    }
    
    // Add an entry in the assessment_scoring table for each current assessment answer
    echo "Adding an entry in the assessment scoring table for each assessment answer.<br />\n";
    $stmt = $db->prepare("SELECT * FROM `assessment_answers`;");
    $stmt->execute();
    $array = $stmt->fetchAll();

    // For each item in the array
    foreach ($array as $row)
    {
        $stmt = $db->prepare("INSERT INTO `assessment_scoring` (`scoring_method`, `calculated_risk`, `custom`) VALUES (5, :calculated_risk, :custom);");
        $stmt->bindParam(":calculated_risk", $row['risk_score']);
        $stmt->bindParam(":custom", $row['risk_score']);
        $stmt->execute();

        // Get the id of the assessment scoring
        $last_insert_id = $db->lastInsertId();

        // Update the assessment_scoring_id in the assessment_scoring table
        $stmt = $db->prepare("UPDATE `assessment_answers` SET assessment_scoring_id = :assessment_scoring_id WHERE id = :id;");
        $stmt->bindParam(":assessment_scoring_id", $last_insert_id, PDO::PARAM_INT);
        $stmt->bindParam(":id", $row['id'], PDO::PARAM_INT);
        $stmt->execute();
    }

    // Update the database version
    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";
}

/***************************************
 * FUNCTION: UPGRADE FROM 20180104-001 *
 ***************************************/
function upgrade_from_20180104001($db){
    // Database version to upgrade
    $version_to_upgrade = '20180104-001';

    // Database version upgrading to
    $version_upgrading_to = '20180301-001';

    echo "Beginning SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";

    // Set the timestamp not to update on update
    echo "Setting the timestamp for the audit_log not to update on update.<br />\n";
    $stmt = $db->prepare("ALTER TABLE `audit_log` CHANGE `timestamp` `timestamp` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP;");
    $stmt->execute();

    // Increase the control family to 50 characters
    echo "Increasing the control family from 20 to 100 characters and renaming field from short_name to name.<br />\n";
    $stmt = $db->prepare("ALTER TABLE `family` CHANGE short_name name varchar(100) NOT NULL;");
    $stmt->execute();

    // Add a mitigation_percent field to framework_controls table
    if (!field_exists_in_table('mitigation_percent', 'framework_controls')) {
        echo "Adding a mitigation_percent field to framework_controls table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `framework_controls` ADD `mitigation_percent` INT NOT NULL DEFAULT '0' AFTER `desired_frequency`;");
        $stmt->execute();
    }

    // Created a table, test_status.
    echo "Creating a table, test_status.<br />\n";
    $stmt = $db->prepare("
        CREATE TABLE IF NOT EXISTS `test_status` (
          `value` int(11) NOT NULL AUTO_INCREMENT,
          `name` varchar(100) NOT NULL, 
          PRIMARY KEY(value)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8;
    ");
    $stmt->execute();

    // Add audit statuses to the test status table
    echo "Adding audit statuses to the test status table.<br />\n";
    $stmt = $db->prepare("INSERT INTO `test_status` (`value`, `name`) VALUES (1, \"Pending Evidence from Control Owner\"), (2, \"Evidence Submitted / Pending Review\"), (3, \"Passed Internal QA\"), (4, \"Remediation Required\"), (5, \"Closed\"); ");
    $stmt->execute();

    // Set a closed audit status to settings table
    echo "Setting the default closed audit status in the settings table.<br />\n";
    update_setting("closed_audit_status", 5);

    // Set the session last activity timeout
    echo "Creating a database setting for the session last activity timeout.<br />\n";
    set_session_last_activity_timeout();

    // Set the content security policy
    echo "Creating a database setting for the content security policy.<br />\n";
    set_content_security_policy();

    // Set the debug logging
    echo "Creating a database setting for debug logging.<br />\n";
    set_debug_logging();

    // Set the default language
    echo "Creating a database setting for the default language.<br />\n";
    set_default_language();

    // Set the default timezone
    echo "Creating a database setting for the default timezone.<br />\n";
    set_default_timezone();

    // Add support for the Bulgarian language
    echo "Add support for the Bulgarian language.<br />\n";
    $stmt = $db->prepare("INSERT INTO languages (`name`, `full`) VALUES ('bg', 'Bulgarian');");
    $stmt->execute();

    // Add support for the Slovak language
    echo "Add support for the Slovak language.<br />\n";
    $stmt = $db->prepare("INSERT INTO languages (`name`, `full`) VALUES ('sk', 'Slovak');");
    $stmt->execute();

    // Add a new setting to show all risks in plan projects
    echo "Adding a new setting to show all risks in Plan Projects.<br />\n";
    add_setting("plan_projects_show_all", "0");

    // Convert all MyISAM tables to InnoDB
    convert_tables_to_innodb();

    // Update the database version
    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";
}

/***************************************
 * FUNCTION: UPGRADE FROM 20180301-001 *
 ***************************************/
function upgrade_from_20180301001($db){
    // Database version to upgrade
    $version_to_upgrade = '20180301-001';

    // Database version upgrading to
    $version_upgrading_to = '20180527-001';

    echo "Beginning SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";

    // Updating file types from 100 characters to 1000
    echo "Updating file types from 100 characters to 1000.<br />\n";
    $stmt = $db->prepare("ALTER TABLE `file_types` MODIFY `name` varchar(1000) NOT NULL;");
    $stmt->execute();

    // Creating a table to store residual risk score history
    echo "Creating a table to store residual risk score history.<br />\n";
    $stmt = $db->prepare("
        CREATE TABLE IF NOT EXISTS `residual_risk_scoring_history` (
          `id` int(11) NOT NULL AUTO_INCREMENT,
          `risk_id` int(11) NOT NULL,
          `residual_risk` float NOT NULL,
          `last_update` datetime NOT NULL, 
          PRIMARY KEY(id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8;"
    );
    $stmt->execute();

    // Add deleted field to framework_controls table
    if (!field_exists_in_table('deleted', 'framework_controls')) {
        echo "Adding deleted field to framework_controls table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `framework_controls` ADD `deleted` TINYINT NOT NULL DEFAULT '0';");
        $stmt->execute();
    }

    // Add display_name field to risk_levels table
    if (!field_exists_in_table('display_name', 'risk_levels')) {
        echo "Adding display_name field to risk_levels table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `risk_levels` ADD `display_name` VARCHAR(20) NOT NULL; ");
        $stmt->execute();
    }

    // Set display_name values
    echo "Setting display_name values.<br />\n";
    $stmt = $db->prepare("Update `risk_levels` set display_name = name; ");
    $stmt->execute();

    // Creating date_formats table
    echo "Creating date_formats table.<br />\n";
    $stmt = $db->prepare("
        CREATE TABLE IF NOT EXISTS `date_formats` (
          `value` varchar(20) NOT NULL PRIMARY KEY
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8;
    ");
    $stmt->execute();
    
    // Add values to date_formats table
    echo "Adding values to date_formats table.<br />\n";
    $stmt = $db->prepare("
        INSERT INTO `date_formats` (`value`) VALUES
        ('DD MM YYYY'),
        ('DD-MM-YYYY'),
        ('DD.MM.YYYY'),
        ('DD/MM/YYYY'),
        ('MM DD YYYY'),
        ('MM-DD-YYYY'),
        ('MM.DD.YYYY'),
        ('MM/DD/YYYY'),
        ('YYYY DD MM'),
        ('YYYY MM DD'),
        ('YYYY-DD-MM'),
        ('YYYY-MM-DD'),
        ('YYYY.DD.MM'),
        ('YYYY.MM.DD'),
        ('YYYY/DD/MM'),
        ('YYYY/MM/DD');
    ");
    $stmt->execute();

    // Add a new default date format setting
    echo "Adding a new default date format setting.<br />\n";
    add_setting("default_date_format", "MM/DD/YYYY");

    // Create user_business_roles table
    echo "Creating user_business_roles table.<br />\n";
    $stmt = $db->prepare("
        CREATE TABLE IF NOT EXISTS `user_business_roles` (
          `value` int(11) NOT NULL AUTO_INCREMENT PRIMARY KEY,
          `name` varchar(100) NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8;
    ");
    $stmt->execute();

    // Create role_responsibilities table
    echo "Creating role_responsibilities table.<br />\n";
    $stmt = $db->prepare("
        CREATE TABLE IF NOT EXISTS `role_responsibilities` (
          `role_id` int(11) NOT NULL,
          `responsibility_name` varchar(100) NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8;
    ");
    $stmt->execute();

    // Add Administrator role
    echo "Adding Administrator role.<br />\n";
    $stmt = $db->prepare("INSERT INTO `user_business_roles` (`value`, `name`) VALUES ('1', 'Administrator'); ");
    $stmt->execute();
    
    // Add a field, role_id to `user` table
    if (!field_exists_in_table('role_id', 'user')) {
        echo "Adding a field, role_id to `user` table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `user` ADD `role_id` INT NOT NULL AFTER `teams` ;");
        $stmt->execute();
    }

    // Add a field, accept_mitigation to `user` table
    if (!field_exists_in_table('accept_mitigation', 'user')) {
        echo "Adding a field, accept_mitigation to `user` table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `user` ADD `accept_mitigation` TINYINT(1) NOT NULL DEFAULT '0' AFTER `review_high`; ");
        $stmt->execute();
    }
    
    // Get all teams
    $stmt = $db->prepare("SELECT value FROM `team` ");
    $stmt->execute();
    $teamIds = $stmt->fetchAll(PDO::FETCH_COLUMN, 0);
    $teams = ":".implode("::", $teamIds).":";
    
    // Assign administrator role to all users with access to configure menu.
    $stmt = $db->prepare("UPDATE `user` SET governance=1, riskmanagement=1, compliance=1, assessments=1, asset=1, review_veryhigh=1, accept_mitigation=1, review_high=1, review_medium=1, review_low=1, review_insignificant=1, submit_risks=1, modify_risks=1, plan_mitigations=1, close_risks=1, role_id=1, teams='{$teams}' WHERE admin=1; ");
    $stmt->execute();
    
    // Create a mitigation_accept_users table
    echo "Creating a mitigation_accept_users table.<br />\n";
    $stmt = $db->prepare("
        CREATE TABLE IF NOT EXISTS `mitigation_accept_users` (
          `id` int(11) NOT NULL AUTO_INCREMENT,
          `risk_id` int(11) NOT NULL,
          `user_id` int(11) NOT NULL,
          `created_at` datetime NOT NULL,
          PRIMARY KEY(id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8;
    ");
    $stmt->execute();

    // Add new fields to user table
    if (!field_exists_in_table('add_new_frameworks', 'user')) {
        echo "Adding new field `add_new_frameworks` to `user` table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `user` ADD `add_new_frameworks` TINYINT NOT NULL DEFAULT '0';");
        $stmt->execute();
    }
    if (!field_exists_in_table('modify_frameworks', 'user')) {
        echo "Adding new field `modify_frameworks` to `user` table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `user` ADD `modify_frameworks` TINYINT NOT NULL DEFAULT '0';");
        $stmt->execute();
    }
    if (!field_exists_in_table('delete_frameworks', 'user')) {
        echo "Adding new field `delete_frameworks` to `user` table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `user` ADD `delete_frameworks` TINYINT NOT NULL DEFAULT '0';");
        $stmt->execute();
    }
    if (!field_exists_in_table('add_new_controls', 'user')) {
        echo "Adding new field `add_new_controls` to `user` table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `user` ADD `add_new_controls` TINYINT NOT NULL DEFAULT '0';");
        $stmt->execute();
    }
    if (!field_exists_in_table('modify_controls', 'user')) {
        echo "Adding new field `modify_controls` to `user` table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `user` ADD `modify_controls` TINYINT NOT NULL DEFAULT '0';");
        $stmt->execute();
    }
    if (!field_exists_in_table('delete_controls', 'user')) {
        echo "Adding new field `delete_controls` to `user` table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `user` ADD `delete_controls` TINYINT NOT NULL DEFAULT '0';");
        $stmt->execute();
    }

    // Assign new governance roles to the users who currently have the Allow access to Governance  menu field checked
    $stmt = $db->prepare("UPDATE `user` SET add_new_frameworks=1, modify_frameworks=1, delete_frameworks=1, add_new_controls=1, modify_controls=1, delete_controls=1 WHERE governance=1; ");
    $stmt->execute();
    
    // Update technology field from Int type to String
    echo "Updating technology field from Int type to String.<br />\n";
    $stmt = $db->prepare("
        ALTER TABLE `risks` CHANGE `technology` `technology` VARCHAR(500) NOT NULL ; 
    ");
    $stmt->execute();
    
    // Update the database version
    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";
}

/***************************************
 * FUNCTION: UPGRADE FROM 20180527-001 *
 ***************************************/
function upgrade_from_20180527001($db){
    // Database version to upgrade
    $version_to_upgrade = '20180527-001';

    // Database version upgrading to
    $version_upgrading_to = '20180627-001';

    echo "Beginning SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";

    // Update the database version
    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";
}

/***************************************
 * FUNCTION: UPGRADE FROM 20180627-001 *
 ***************************************/
function upgrade_from_20180627001($db){
    // Database version to upgrade
    $version_to_upgrade = '20180627-001';

    // Database version upgrading to
    $version_upgrading_to = '20180812-001';

    echo "Beginning SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";

    // Update team field from Int type to String
    echo "Updating team field from Int type to String.<br />\n";
    $stmt = $db->prepare("
        ALTER TABLE `risks` CHANGE `team` `team` VARCHAR(500) NOT NULL DEFAULT '0';
    ");
    $stmt->execute();
    
    // Add new fields, `add_documentation`, `modify_documentation`, `delete_documentation` to user table
    if (!field_exists_in_table('add_documentation', 'user')) {
        echo "Adding a new `add_documentation` permission to the user table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `user` ADD `add_documentation` TINYINT NOT NULL DEFAULT '0';");
        $stmt->execute();
    }
    if (!field_exists_in_table('modify_documentation', 'user')) {
        echo "Adding a new `modify_documentation` permission to the user table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `user` ADD `modify_documentation` TINYINT NOT NULL DEFAULT '0' AFTER `add_documentation`;");
        $stmt->execute();
    }
    if (!field_exists_in_table('delete_documentation', 'user')) {
        echo "Adding a new `delete_documentation` permission to the user table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `user` ADD `delete_documentation` TINYINT NOT NULL DEFAULT '0' AFTER `modify_documentation`;");
        $stmt->execute();
    }

    // Set add/modify/delete documentation responsibilities to users who currently have the Allow access to Governance menu field 
    echo "Setting add/modify/delete documentation responsibilities to users who currently have the Allow access to Governance menu field.<br />\n";
    $stmt = $db->prepare("UPDATE `user` SET add_documentation=1, modify_documentation=1, delete_documentation=1 WHERE governance=1; ");
    $stmt->execute();

    // If the file upload settings file exists
    if (file_exists(realpath(__DIR__ . '/../admin/uploads.php')))
    {
        // Delete the file
        echo "Deleting the /admin/uploads.php file as the configuration has been moved to the Settings page.<br />\n";
        unlink(realpath(__DIR__ . '/../admin/uploads.php'));
    }

    // If the mail settings file exists
    if (file_exists(realpath(__DIR__ . '/../admin/mail_settings.php')))
    {
        // Delete the file
        echo "Deleting the /admin/mail_settings.php file as the configuration has been moved to the Settings page.<br />\n";
        unlink(realpath(__DIR__ . '/../admin/mail_settings.php'));
    }

    // Update name field size of settings table
    echo "Updating name field size of settings table.<br />\n";
    $stmt = $db->prepare("
        ALTER TABLE `settings` CHANGE `name` `name` VARCHAR( 100 );
    ");
    $stmt->execute();

    // Create documents table
    echo "Creating documents table.<br />\n";
    $stmt = $db->prepare("
        CREATE TABLE IF NOT EXISTS `documents` (
          `id` int(11) NOT NULL AUTO_INCREMENT,
          `document_type` varchar(50) COLLATE utf8_bin NOT NULL,
          `document_name` text COLLATE utf8_bin NOT NULL,
          `parent` int(11) NOT NULL,
          `status` enum('Draft','InReview','Approved','') COLLATE utf8_bin NOT NULL,
          `file_id` int(11) NOT NULL,
          `creation_date` date NOT NULL,
          PRIMARY KEY(id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8;
    ");
    $stmt->execute();

    // Add version filed to compliance_files table
    if (!field_exists_in_table('version', 'compliance_files')) {
        echo "Adding version field to compliance_files table.<br />\n";
        $stmt = $db->prepare("
            ALTER TABLE `compliance_files` ADD `version` INT NULL DEFAULT NULL;
        ");
        $stmt->execute();
    }
    
    // Set default impact value for invalid impacts
    echo "Setting default impact value for invalid impacts.<br />\n";
    $impact_count = get_impacts_count();
    
    $stmt = $db->prepare("UPDATE `risk_scoring` SET `CLASSIC_impact` = :impact_count WHERE `CLASSIC_impact` > :impact_count ;");
    $stmt->bindParam(":impact_count", $impact_count, PDO::PARAM_INT);
    $stmt->execute();

    // Set default likelihood value for invalid likelihoods
    echo "Setting default likelihood value for invalid likelihood.<br />\n";
    $likelihood_count = get_likelihoods_count();
    
    $stmt = $db->prepare("UPDATE `risk_scoring` SET `CLASSIC_likelihood` = :likelihood_count WHERE `CLASSIC_likelihood` > :likelihood_count ;");
    $stmt->bindParam(":likelihood_count", $likelihood_count, PDO::PARAM_INT);
    $stmt->execute();

    // Update question 144 (disallow unauthorized outbound traffic) to have both Yes and No answers
    echo "Updating question 144 (disallow unauthorized outbound traffic) to have both Yes and No answers.<br />\n";
    $stmt = $db->prepare("SELECT id FROM assessment_questions WHERE question='(1.3.4) Do you disallow unauthorized outbound traffic from the cardholder data environment to the internet?';");
    $stmt->execute();
    
    // Store the ID for the question
    $array = $stmt->fetchAll();

    // Update the question answer to No
    $stmt = $db->prepare("UPDATE assessment_answers SET answer='No' WHERE question_id=:question_id AND submit_risk=1;");
    $stmt->bindParam(":question_id", $array[0]['id'], PDO::PARAM_INT);
    $stmt->execute();

    // Update question 433 (Does the covered entity use or disclose PHI...) to have both Yes and No answers
    echo "Updating question 433 (Does the covered entity use or disclose PHI for the purpose of research, conducts research, provides psychotherapy services, and uses compound authorizations?)<br />\n";
    $stmt = $db->prepare("SELECT id FROM assessment_questions WHERE question='§164.508(b) (3) Does the covered entity use or disclose PHI for the purpose of research, conducts research, provides psychotherapy services, and uses compound authorizations?';");
    $stmt->execute();

    // Store the ID for the question
    $array = $stmt->fetchAll();

    // Update the question answer to No
    $stmt = $db->prepare("UPDATE assessment_answers SET answer='No' WHERE question_id=:question_id AND submit_risk=1;");
    $stmt->bindParam(":question_id", $array[0]['id'], PDO::PARAM_INT);
    $stmt->execute();

    // Remove risks from scoring history that have been deleted
    echo "Removing risks from the risk scoring history that have been deleted.<br />\n";
    $stmt = $db->prepare("DELETE FROM `risk_scoring_history` WHERE risk_id NOT IN (SELECT id FROM `risks` WHERE id is NOT NULL);");
    $stmt->execute();
    echo "Removing risks from the residual risk scoring history that have been deleted.<br />\n";
    $stmt = $db->prepare("DELETE FROM `residual_risk_scoring_history` WHERE risk_id NOT IN (SELECT id FROM `risks` WHERE id is NOT NULL);");
    
    // Update `ASSESSMENT_ASSET_SHOW_AVAILABLE` setting value to 1
    echo "Update `ASSESSMENT_ASSET_SHOW_AVAILABLE` setting value to 1";
    $stmt = $db->prepare("UPDATE `settings` SET `value` = '1' WHERE `name` = 'ASSESSMENT_ASSET_SHOW_AVAILABLE';");
    $stmt->execute();
    
    // Adding comment permissions to user table
    if (!field_exists_in_table('comment_risk_management', 'user')) {
        echo "Adding new field `comment_risk_management` to `user` table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `user` ADD `comment_risk_management` TINYINT( 1 ) NOT NULL DEFAULT '0';");
        $stmt->execute();
    }
    if (!field_exists_in_table('comment_compliance', 'user')) {
        echo "Adding new field `comment_compliance` to `user` table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `user` ADD `comment_compliance` TINYINT( 1 ) NOT NULL DEFAULT '0';");
        $stmt->execute();
    }

    // Set existing user permissions to allow comments
    echo "Setting permissions for existing users with risk management access to comment.<br />\n";
    $stmt = $db->prepare("UPDATE `user` SET comment_risk_management=1 WHERE riskmanagement=1;");
    $stmt->execute();
    echo "Setting permissions for existing users with compliance access to comment.<br />\n";
    $stmt = $db->prepare("UPDATE `user` SET comment_compliance=1 WHERE compliance=1;");
    $stmt->execute();
    
    // Update the database version
    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";
}

/***************************************
 * FUNCTION: UPGRADE FROM 20180812-001 *
 ***************************************/
function upgrade_from_20180812001($db){
    // Database version to upgrade
    $version_to_upgrade = '20180812-001';

    // Database version upgrading to
    $version_upgrading_to = '20180814-001';

    echo "Beginning SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";

    // Update the database version
    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";
}

/***************************************
 * FUNCTION: UPGRADE FROM 20180814-001 *
 ***************************************/
function upgrade_from_20180814001($db){
    // Database version to upgrade
    $version_to_upgrade = '20180814-001';

    // Database version upgrading to
    $version_upgrading_to = '20180830-001';

    echo "Beginning SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";

    // Update the database version
    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";
}

/***************************************
 * FUNCTION: UPGRADE FROM 20180830-001 *
 ***************************************/
function upgrade_from_20180830001($db){
    // Database version to upgrade
    $version_to_upgrade = '20180830-001';

    // Database version upgrading to
    $version_upgrading_to = '20180916-001';

    echo "Beginning SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";

    // Set default date for governance document creation date
    echo "Setting default date for governance document creation date.<br />\n";
    $stmt = $db->prepare("UPDATE `documents` SET `creation_date`='".date("Y-m-d")."' WHERE `creation_date`='0000-00-00'; ");
    $stmt->execute();

    // Update the database version
    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";
}

/***************************************
 * FUNCTION: UPGRADE FROM 20180916-001 *
 ***************************************/
function upgrade_from_20180916001($db){
    // Database version to upgrade
    $version_to_upgrade = '20180916-001';

    // Database version upgrading to
    $version_upgrading_to = '20181103-001';

    echo "Beginning SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";

    // Set default value for custom_display_settings field in user table
    echo "Setting default value for custom_display_settings field in user table.<br />\n";
    $stmt = $db->prepare("ALTER TABLE `user` CHANGE `custom_display_settings` `custom_display_settings` VARCHAR(1000) NOT NULL DEFAULT ''; ");
    $stmt->execute();

    // Set the name column in the file_types table to be unique
    echo "Setting the name in the file_types table to be a unique value.<br />\n";
    $stmt = $db->prepare("ALTER TABLE `file_types` MODIFY `name` VARCHAR(250) NOT NULL UNIQUE;");
    $stmt->execute();

    // Add a new table to track file type extensions
    echo "Adding a new table to track the upload file type extensions.<br />\n";
    $stmt = $db->prepare("
        CREATE TABLE IF NOT EXISTS `file_type_extensions` (
          `value` int(11) NOT NULL AUTO_INCREMENT,
          `name` varchar(10) NOT NULL UNIQUE,
          PRIMARY KEY(value)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8;
    ");
    $stmt->execute();

    // Add acceptable file type extensions to table
    echo "Adding a file type extension for existing file types.<br />\n";
    $stmt = $db->prepare("INSERT INTO `file_type_extensions` (`name`) VALUES ('gif');");
    $stmt->execute();
    $stmt = $db->prepare("INSERT INTO `file_type_extensions` (`name`) VALUES ('jpg');");
    $stmt->execute();
    $stmt = $db->prepare("INSERT INTO `file_type_extensions` (`name`) VALUES ('png');");
    $stmt->execute();
    $stmt = $db->prepare("INSERT INTO `file_type_extensions` (`name`) VALUES ('jpeg');");
    $stmt->execute();
    $stmt = $db->prepare("INSERT INTO `file_type_extensions` (`name`) VALUES ('pdf');");
    $stmt->execute();
    $stmt = $db->prepare("INSERT INTO `file_type_extensions` (`name`) VALUES ('dotx');");
    $stmt->execute();
    $stmt = $db->prepare("INSERT INTO `file_type_extensions` (`name`) VALUES ('xlsx');");
    $stmt->execute();
    $stmt = $db->prepare("INSERT INTO `file_type_extensions` (`name`) VALUES ('zip');");
    $stmt->execute();
    $stmt = $db->prepare("INSERT INTO `file_type_extensions` (`name`) VALUES ('rtf');");
    $stmt->execute();
    $stmt = $db->prepare("INSERT INTO `file_type_extensions` (`name`) VALUES ('txt');");
    $stmt->execute();
    $stmt = $db->prepare("INSERT INTO `file_type_extensions` (`name`) VALUES ('xml');");
    $stmt->execute();
    $stmt = $db->prepare("INSERT INTO `file_type_extensions` (`name`) VALUES ('csv');");
    $stmt->execute();
    $stmt = $db->prepare("INSERT INTO `file_type_extensions` (`name`) VALUES ('xls');");
    $stmt->execute();
    $stmt = $db->prepare("INSERT INTO `file_type_extensions` (`name`) VALUES ('doc');");
    $stmt->execute();
    $stmt = $db->prepare("INSERT INTO `file_type_extensions` (`name`) VALUES ('gz');");
    $stmt->execute();
    $stmt = $db->prepare("INSERT INTO `file_type_extensions` (`name`) VALUES ('dot');");
    $stmt->execute();
    $stmt = $db->prepare("INSERT INTO `file_type_extensions` (`name`) VALUES ('xlt');");
    $stmt->execute();
    $stmt = $db->prepare("INSERT INTO `file_type_extensions` (`name`) VALUES ('xla');");
    $stmt->execute();

    // Update the database version
    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";
}

/***************************************
 * FUNCTION: UPGRADE FROM 20181103-001 *
 ***************************************/
function upgrade_from_20181103001($db){
    // Database version to upgrade
    $version_to_upgrade = '20181103-001';

    // Database version upgrading to
    $version_upgrading_to = '20190105-001';

    echo "Beginning SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";

    // Create contributing_risks table
    echo "Creating contributing_risks table.<br />\n";
    $stmt = $db->prepare("CREATE TABLE IF NOT EXISTS `contributing_risks`(id INT NOT NULL AUTO_INCREMENT, `subject` varchar(1000) NOT NULL, `weight` float NOT NULL, PRIMARY KEY(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8;");
    $stmt->execute();

    // Add default contributing risks
    echo "Adding default contributing risk.<br />\n";
    $stmt = $db->prepare("INSERT INTO contributing_risks(`subject`, weight) VALUES('Safety', 0.25), ('SLA', 0.25), ('Financial', 0.25), ('Reputation', 0.25);");
    $stmt->execute();

    // Add \"Contributing Risk\" value to scoring_methods table
    echo "Adding \"Contributing Risk\" value to scoring_methods table.<br />\n";
    $stmt = $db->prepare("INSERT INTO `scoring_methods` (`value`, `name`) VALUES ('6', 'Contributing Risk'); ");
    $stmt->execute();

    // Create risk_scoring_contributing_impacts table
    echo "Creating risk_scoring_contributing_impacts table.<br />\n";
    $stmt = $db->prepare("
        CREATE TABLE IF NOT EXISTS `risk_scoring_contributing_impacts` (
          `id` int(11) NOT NULL AUTO_INCREMENT,
          `risk_scoring_id` int(11) NOT NULL,
          `contributing_risk_id` int(11) NOT NULL,
          `impact` int(11) NOT NULL,
          PRIMARY KEY(id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8;
    ");
    $stmt->execute();
    
    // Add a field Contributing_Likelihood to risk_scoring table
    if (!field_exists_in_table('Contributing_Likelihood', 'risk_scoring')) {
        echo "Adding a field Contributing_Likelihood to risk_scoring table.<br />\n";
        $stmt = $db->prepare("
            ALTER TABLE `risk_scoring` ADD `Contributing_Likelihood` INT DEFAULT '0'; 
        ");
        $stmt->execute();
    }

    // Create assessment_scoring_contributing_impacts table
    echo "Creating assessment_scoring_contributing_impacts table.<br />\n";
    $stmt = $db->prepare("
        CREATE TABLE IF NOT EXISTS `assessment_scoring_contributing_impacts` (
          `id` int(11) NOT NULL AUTO_INCREMENT,
          `assessment_scoring_id` int(11) NOT NULL,
          `contributing_risk_id` int(11) NOT NULL,
          `impact` int(11) NOT NULL,
          PRIMARY KEY(id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8;
    ");
    $stmt->execute();

    // Add a field Contributing_Likelihood to assessment_scoring table
    if (!field_exists_in_table('Contributing_Likelihood', 'assessment_scoring')) {
        echo "Adding a field Contributing_Likelihood to assessment_scoring table.<br />\n";
        $stmt = $db->prepare("
            ALTER TABLE `assessment_scoring` ADD `Contributing_Likelihood` INT DEFAULT '0'; 
        ");
        $stmt->execute();
    }

    // Delete records for deleted risks from closures table
    echo "Deleting records for deleted risks from closures table.<br />\n";
    $stmt = $db->prepare("
        DELETE t1 FROM closures t1 LEFT JOIN risks t2 ON t1.risk_id=t2.id WHERE t2.id IS NULL; 
    ");
    $stmt->execute();

    // Create new records in closures table for risks to unmatched close_id
    echo "Creating new records in closures table for risks to unmatched close_id.<br />\n";
    $stmt = $db->prepare("
        INSERT INTO `closures` (`id`, `risk_id`, `user_id`, `closure_date`, `close_reason`, `note`)
        SELECT t1.close_id, t1.id, 1, CURRENT_TIMESTAMP, 2, '--'
        FROM risks t1 LEFT JOIN closures t2 ON t1.close_id=t2.id
        WHERE t1.status='Closed' AND t1.close_id>0 AND t2.id IS NULL
        ;
    ");
    $stmt->execute();

    // Create new records in closures table for risks close_id is null
    echo "Creating new records in closures table for risks to unmatched close_id.<br />\n";
    $stmt = $db->prepare("
        INSERT INTO `closures` (`risk_id`, `user_id`, `closure_date`, `close_reason`, `note`)
        SELECT t1.id, 1, CURRENT_TIMESTAMP, 2, '--'
        FROM risks t1 
        WHERE t1.status='Closed' AND (t1.close_id IS NULL OR t1.close_id=0) 
        ;
    ");
    $stmt->execute();

    // Update close_id in risks table for risks close_id is null
    echo "Updating close_id in risks table for risks close_id is null.<br />\n";
    $stmt = $db->prepare("
        UPDATE `risks` t1, `closures` t2, (SELECT risk_id, max(closure_date) closure_date FROM `closures` GROUP BY risk_id) t3 SET t1.close_id=t2.id WHERE t1.id=t2.risk_id and t2.risk_id=t3.risk_id and t2.closure_date=t3.closure_date;
    ");
    $stmt->execute();

    // Delete records for deleted risks from comments table
    echo "Deleting records for deleted risks from comments table.<br />\n";
    $stmt = $db->prepare("
        DELETE t1 FROM comments t1 LEFT JOIN risks t2 ON t1.risk_id=t2.id WHERE t2.id IS NULL; 
    ");
    $stmt->execute();

    // Delete records for deleted risks from files table
    echo "Deleting records for deleted risks from files table.<br />\n";
    $stmt = $db->prepare("
        DELETE t1 FROM files t1 LEFT JOIN risks t2 ON t1.risk_id=t2.id WHERE t2.id IS NULL; 
    ");
    $stmt->execute();

    // Delete records for deleted risks from mgmt_reviews table
    echo "Deleting records for deleted risks from mgmt_reviews table.<br />\n";
    $stmt = $db->prepare("
        DELETE t1 FROM mgmt_reviews t1 LEFT JOIN risks t2 ON t1.risk_id=t2.id WHERE t2.id IS NULL; 
    ");
    $stmt->execute();

    // Delete records for deleted risks from mitigations table
    echo "Deleting records for deleted risks from mitigations table.<br />\n";
    $stmt = $db->prepare("
        DELETE t1 FROM mitigations t1 LEFT JOIN risks t2 ON t1.risk_id=t2.id WHERE t2.id IS NULL; 
    ");
    $stmt->execute();

    // Delete records for deleted risks from risks_to_assets table
    echo "Deleting records for deleted risks from risks_to_assets table.<br />\n";
    $stmt = $db->prepare("
        DELETE t1 FROM risks_to_assets t1 LEFT JOIN risks t2 ON t1.risk_id=t2.id WHERE t2.id IS NULL; 
    ");
    $stmt->execute();

    // Delete records for deleted risks from risk_scoring table
    echo "Deleting records for deleted risks from risk_scoring table.<br />\n";
    $stmt = $db->prepare("
        DELETE t1 FROM risk_scoring t1 LEFT JOIN risks t2 ON t1.id=t2.id WHERE t2.id IS NULL; 
    ");
    $stmt->execute();

    // Delete records for deleted risks from risk scoring history table
    echo "Deleting records for deleted risks from risk scoring history table.<br />\n";
    $stmt = $db->prepare("
        DELETE t1 FROM risk_scoring_history t1 LEFT JOIN risks t2 ON t1.risk_id=t2.id WHERE t2.id IS NULL; 
    ");
    $stmt->execute();

    // Delete records for deleted risks from residual risk scoring history table
    echo "Deleting records for deleted risks from residual risk scoring history table.<br />\n";
    $stmt = $db->prepare("
        DELETE t1 FROM residual_risk_scoring_history t1 LEFT JOIN risks t2 ON t1.risk_id=t2.id WHERE t2.id IS NULL; 
    ");
    $stmt->execute();

    // Increase limit of characters for name of Impact table
    echo "Increasing limit of characters for name of Impact table.<br />\n";
    $stmt = $db->prepare("ALTER TABLE `impact` CHANGE `name` `name` VARCHAR(50); ");
    $stmt->execute();

    // Increase limit of characters for name of Likelihood table
    echo "Increasing limit of characters for name of Likelihood table.<br />\n";
    $stmt = $db->prepare("ALTER TABLE `likelihood` CHANGE `name` `name` VARCHAR(50); ");
    $stmt->execute();

    // Add a new field to framework_control_tests table
    if (!field_exists_in_table('additional_stakeholders', 'framework_control_tests')) {
        echo "Adding a new field, `additional_stakeholders` to framework_control_tests table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `framework_control_tests` ADD `additional_stakeholders` VARCHAR( 500 ) NOT NULL after `created_at`;");
        $stmt->execute();
    }

    // Adding `verified` field to the `assets` table
    if (!field_exists_in_table('verified', 'assets')) {
        echo "Adding `verified` field to the `assets` table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `assets` ADD `verified` TINYINT NOT NULL DEFAULT 0 AFTER `created`;");
        $stmt->execute();
    }

    // Set the existing assets' `verified` flag to true
    echo "Set the existing assets' `verified` flag to true.<br />\n";
    $stmt = $db->prepare("UPDATE `assets` SET `verified`=1;");
    $stmt->execute();

    // Create new setting for 'Automatically verify new assets' and set to false by default
    echo "Create new setting for 'Automatically verify new assets' and set to false by default.<br />\n";
    $stmt = $db->prepare("INSERT INTO `settings` (`name`, `value`) VALUES ('auto_verify_new_assets', '0');");
    $stmt->execute();

    // Get any assets in risks_to_assets that are not in assets
    $stmt = $db->prepare("SELECT * FROM risks_to_assets WHERE asset_id NOT IN (SELECT id FROM assets);");
    $stmt->execute();
    $assets = $stmt->fetchAll();

    // If there are assets in risks_to_assets that are not in assets
    if (count($assets) > 0)
    {
        // Add the assets as unverified assets
        echo "Moving assets to unverified.<br />\n";

        // Create an array for the risks_to_assets
        $risks_to_assets = array();

        // For each of the assets
        foreach ($assets as $asset)
        {
            // Get the asset values
            $name = $asset['asset'];
            $risk_id = $asset['risk_id'];
            $asset_id = $asset['asset_id'];

            // Delete the entry in the risks_to_assets table
            $stmt = $db->prepare("DELETE FROM `risks_to_assets` WHERE risk_id = :risk_id AND asset_id = :asset_id");
            $stmt->bindParam(":risk_id", $risk_id, PDO::PARAM_INT);
            $stmt->bindParam(":asset_id", $asset_id, PDO::PARAM_INT);
            $stmt->execute();

            // Add the asset as unverified
            $asset_id = add_asset("", $name);

            $risks_to_assets[] = array("risk_id" => $risk_id, "asset_id" => $asset_id);
        }

        // Updating unique key of `risks_to_assets` table to use both `risk_id` and `asset_id`
        echo "Updating unique key of `risks_to_assets` table to use both `risk_id` and `asset_id`.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `risks_to_assets` DROP INDEX `risk_id`, ADD UNIQUE KEY `risk_id` (`risk_id`,`asset_id`);");
        $stmt->execute();

        // For each risks_to_assets
        foreach ($risks_to_assets as $asset)
        {
            $risk_id = $asset['risk_id'];
            $asset_id = $asset['asset_id'];

            // Add a new entry in the risks_to_assets table
            $stmt = $db->prepare("INSERT INTO `risks_to_assets` (`risk_id`, `asset_id`) VALUES (:risk_id, :asset_id)");
            $stmt->bindParam(":risk_id", $risk_id, PDO::PARAM_INT);
            $stmt->bindParam(":asset_id", $asset_id, PDO::PARAM_INT);
            $stmt->execute();
        }
    }
    else
    {
        // Updating unique key of `risks_to_assets` table to use both `risk_id` and `asset_id`
        echo "Updating unique key of `risks_to_assets` table to use both `risk_id` and `asset_id`.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `risks_to_assets` DROP INDEX `risk_id`, ADD UNIQUE KEY `risk_id` (`risk_id`,`asset_id`);");
        $stmt->execute();
    }

    // Check if the asset column exists in the risks_to_assets table
    $stmt = $db->prepare("SHOW COLUMNS FROM `risks_to_assets` LIKE 'asset';");
    $stmt->execute();
    $result = $stmt->fetchAll();

    // If the asset column exists in the risks_to_assets table
    if (count($result) > 0)
    {
        // Drop the asset column in the risks_to_assets table
        echo "Dropping the asset column from the risks_to_assets table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `risks_to_assets` DROP COLUMN `asset`;");
        $stmt->execute();
    }

    // Update the database version
    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";
}

/***************************************
 * FUNCTION: UPGRADE FROM 20190105-001 *
 ***************************************/
function upgrade_from_20190105001($db){
    // Database version to upgrade
    $version_to_upgrade = '20190105-001';

    // Database version upgrading to
    $version_upgrading_to = '20190210-001';

    echo "Beginning SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";

    // Update mitigation_team field from Int to String
    echo "Updating mitigation_team field from Int to String.<br />\n";
    $stmt = $db->prepare("ALTER TABLE `mitigations` CHANGE `mitigation_team` `mitigation_team` VARCHAR(100) DEFAULT ''; ");
    $stmt->execute();

    // Add `review_date` field to the `documents` table
    if (!field_exists_in_table('review_date', 'documents')) {
        echo "Add `review_date` field to the `documents` table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `documents` ADD `review_date` date AFTER `creation_date`;");
        $stmt->execute();
    }

    // Remove the ON UPDATE CURRENT_TIMESTAMP from tables
    echo "Removing ON UPDATE CURRENT_TIMESTAMP from closures table.<br />\n";
    $stmt = $db->prepare("ALTER TABLE `closures` CHANGE `closure_date` `closure_date` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP;");
    $stmt->execute();
    echo "Removing ON UPDATE CURRENT_TIMESTAMP from comments table.<br />\n";
    $stmt = $db->prepare("ALTER TABLE `comments` CHANGE `date` `date` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP;");
    $stmt->execute();
    echo "Removing ON UPDATE CURRENT_TIMESTAMP from framework_control_test_comments table.<br />\n";
    $stmt = $db->prepare("ALTER TABLE `framework_control_test_comments` CHANGE `date` `date` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP;");
    $stmt->execute(); 

    /*Changes related to using frameworks instead of the regulations table for
      control regulations*/

    // Rename Regulation "PCI DSS" to "PCI DSS 3.2"
    update_table("regulation", "PCI DSS 3.2", get_value_by_name("regulation", "PCI DSS"));

    // Rename Framework "PCI DSS" to "PCI DSS 3.2"
    if(get_value_by_name("frameworks", "PCI DSS")){
        update_framework(get_value_by_name("frameworks", "PCI DSS"), "PCI DSS 3.2");
    }
    
    // Rename Framework from "Sarbanes-Oxley" to "Sarbanes-Oxley (SOX)"
    if(get_value_by_name("frameworks", "Sarbanes-Oxley")){
        update_framework(get_value_by_name("frameworks", "Sarbanes-Oxley"), "Sarbanes-Oxley (SOX)");
    }

    // Get the list of regulations
    $options = get_table("regulation");

    $mappings = array();

    // Create the regulation_id => framework_id mapping while adding the missing frameworks
    foreach ($options as $option) {
        $id = get_value_by_name("frameworks", $option['name']);
        if (!$id) {
            $id = add_framework($option['name'], "");
        }

        $mappings[$option['value']] = $id;
    }

    // Get the list of risks that have regulations setup
    $stmt = $db->prepare("select ri.id risk_id, ri.regulation from risks ri where ri.regulation is not null and ri.regulation > 0;");
    $stmt->execute();

    // Store the list in the array
    $risks = $stmt->fetchAll();

    // Update risks to point to the new framework ids
    foreach ($risks as $risk) {
        $stmt = $db->prepare("UPDATE risks SET regulation = :regulation WHERE id = :id;");
        $stmt->bindParam(":id", $risk['risk_id'], PDO::PARAM_INT);
        $stmt->bindParam(":regulation", $mappings[$risk['regulation']], PDO::PARAM_INT);
        $stmt->execute();
    }

    // Update framework_controls to be able to allow for more framework_ids
    echo "Updating the framework_controls to be able to allow for more framework_ids.<br />\n";
    $stmt = $db->prepare("ALTER TABLE `framework_controls` MODIFY `framework_ids` VARCHAR(4000);");
    $stmt->execute();

    // Update dates in the 'mgmt_reviews.next_review' column thats format isn't
    // 'Y-m-d'. If we successfully updated every date or there were none to start with
    // we update the column's type from 'varchar(10)' to 'date'
    require_once(realpath(__DIR__ . '/datefix.php'));
    if (getTypeOfColumn('mgmt_reviews', 'next_review') == 'varchar') {
        echo "Updating reviews where the `next_review` date is not in the proper format.<br />\n";
        $count = count($reviews = getAllReviewsWithDateIssues());

        if ($count) {
            foreach ($reviews as $review) {
                $date = $review['next_review'];
                $pf = possibleFormats($date);

                if (count($pf) == 0) { //Not a date
                    resetNextReviewDate($review['review_id']);
                    $count -= 1;
                } elseif (count($pf) == 1 && fixNextReviewDateFormat($review['review_id'], $pf[0])) { //save the date
                    $count -= 1;
                }
            }
        }

        // Only re-count if we have to, but do it to make sure
        if (!$count && !count(getAllReviewsWithDateIssues())) {
            // Change `next_review` column to date type
            if (changeNextReviewToDateType()) {
                echo "Successfully fixed all review date issues!<br />\n";
            }
        }
    }

    if (!get_setting('simplerisk_base_url') && isset($_SERVER) && array_key_exists('SERVER_NAME', $_SERVER)) {
        echo "Setting the default value for the SimpleRisk Base URL.<br />\n";

        $url = get_current_url();

        // Remove the admin path from the URL
        $url = preg_replace('/\/admin\/.*/', '', $url);

        add_setting('simplerisk_base_url', $url);
    }

    //Setting the default value for the alert timeout
    if (!get_setting("alert_timeout")) {
        echo "Setting the default value for the alert timeout.<br />\n";
        //Indicate that it should use the default settings
        add_setting('alert_timeout', '5');
    }

    // Update the database version
    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";
}

/***************************************
 * FUNCTION: UPGRADE FROM 20190210-001 *
 ***************************************/
function upgrade_from_20190210001($db){
    // Database version to upgrade
    $version_to_upgrade = '20190210-001';

    // Database version upgrading to
    $version_upgrading_to = '20190331-001';

    echo "Beginning SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";

    // Only create and add the values if the table doesn't exist yet
    // to make sure we only insert values once
    if (!table_exists('test_results')) {
        // Creating the test_results table.
        echo "Creating the test_results table.<br />\n";
        $stmt = $db->prepare("
            CREATE TABLE IF NOT EXISTS `test_results` (
              `value` INT(11) NOT NULL AUTO_INCREMENT,
              `name` VARCHAR(20) NOT NULL,
              `background_class` VARCHAR(100) NOT NULL,
              PRIMARY KEY(value),
              CONSTRAINT `name_unique` UNIQUE (`name`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8;
        ");
        $stmt->execute();

        echo "Adding possible test results to the test results table.<br />\n";
        $stmt = $db->prepare("INSERT INTO `test_results` (`name`, `background_class`) VALUES ('Pass', 'green-background'), ('Inconclusive', 'white-background'), ('Fail', 'red-background');");
        $stmt->execute();
    } else echo "The test_results table already exists.<br />\n";

    // Creating the tags table.
    echo "Creating the tags table.<br />\n";
    $stmt = $db->prepare("
        CREATE TABLE IF NOT EXISTS `tags` (
            `id` int(11) NOT NULL AUTO_INCREMENT,
            `tag` VARCHAR(50) NOT NULL,
            PRIMARY KEY(`id`),
            CONSTRAINT `tag_unique` UNIQUE (`tag`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8;
    ");
    $stmt->execute();

    // Creating the tags_taggees table.
    echo "Creating the tags_taggees table.<br />\n";
    $stmt = $db->prepare("
        CREATE TABLE IF NOT EXISTS `tags_taggees` (
            `tag_id` INT(11) NOT NULL,
            `taggee_id` INT(11) NOT NULL,
            `type` VARCHAR(20) NOT NULL,
            CONSTRAINT `tag_taggee_unique` UNIQUE (`tag_id`, `taggee_id`, `type`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8;
    ");
    $stmt->execute();

    // Change the `framework_controls`.`control_number` field's type to 'varchar'.
    echo "Change the `framework_controls`.`control_number` field's type to 'varchar'.<br />\n";
    $stmt = $db->prepare("ALTER TABLE `framework_controls` CHANGE `control_number` `control_number` varchar(100);");
    $stmt->execute();

    // Create a setting for email prepend
    echo "Setting the default email prepend.<br />\n";
    $stmt = $db->prepare("INSERT IGNORE INTO `settings` (name, value) VALUES ('phpmailer_prepend', '[SIMPLERISK]');");
    $stmt->execute();

    // Removing the unneeded `SIMPLERISK_URL` setting
    echo "Removing the unneeded `SIMPLERISK_URL` setting<br />\n";
    delete_setting('SIMPLERISK_URL');

    // Adding default setting for Risk Appetite if needed
    if (!get_setting('risk_appetite')) {
        echo "Adding default setting for Risk Appetite<br />\n";
        add_setting("risk_appetite", 0);
    }

    // Creating the document_exceptions table.
    echo "Creating the document_exceptions table.<br />\n";
    $stmt = $db->prepare("
        CREATE TABLE IF NOT EXISTS `document_exceptions` (
            `value` INT(11) NOT NULL AUTO_INCREMENT,
            `name` VARCHAR(100) NOT NULL,
            `policy_document_id` INT(11),
            `control_framework_id` INT(11),
            `owner` INT(11),
            `additional_stakeholders` VARCHAR(500) NOT NULL,
            `creation_date` DATE NOT NULL DEFAULT '0000-00-00',
            `review_frequency` int(11) NOT NULL DEFAULT '0',
            `next_review_date` DATE NOT NULL DEFAULT '0000-00-00',
            `approval_date` DATE NOT NULL DEFAULT '0000-00-00',
            `approver` INT(11),
            `approved` tinyint(1) NOT NULL DEFAULT '0',
            `description` blob NOT NULL,
            `justification` blob NOT NULL,
            PRIMARY KEY(value)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8;
    ");
    $stmt->execute();

    // Adding Document Exception management related permissions to `user` table
    echo "Adding Document Exception management related permissions to `user` table.<br />\n";
    if (!field_exists_in_table('view_exception', 'user')) {
        $stmt = $db->prepare("ALTER TABLE `user` ADD `view_exception` TINYINT(1) NOT NULL DEFAULT '0';");
        $stmt->execute();
    }

    if (!field_exists_in_table('create_exception', 'user')) {
        $stmt = $db->prepare("ALTER TABLE `user` ADD `create_exception` TINYINT(1) NOT NULL DEFAULT '0';");
        $stmt->execute();
    }

    if (!field_exists_in_table('update_exception', 'user')) {
        $stmt = $db->prepare("ALTER TABLE `user` ADD `update_exception` TINYINT(1) NOT NULL DEFAULT '0';");
        $stmt->execute();
    }

    if (!field_exists_in_table('delete_exception', 'user')) {
        $stmt = $db->prepare("ALTER TABLE `user` ADD `delete_exception` TINYINT(1) NOT NULL DEFAULT '0';");
        $stmt->execute();
    }

    if (!field_exists_in_table('approve_exception', 'user')) {
        $stmt = $db->prepare("ALTER TABLE `user` ADD `approve_exception` TINYINT(1) NOT NULL DEFAULT '0';");
        $stmt->execute();
    }

    // Assign administrator role to all users with access to configure menu.
    $stmt = $db->prepare("
        UPDATE `user`
        SET `view_exception` = 1,
            `create_exception` = 1,
            `update_exception` = 1,
            `delete_exception` = 1,
            `approve_exception` = 1
        WHERE admin=1;
    ");

    $stmt->execute();

    // Delete Unassinged Risks project
    echo "Deleting \"Unassinged Risks\" project.<br />\n";
    $unassigned_risks_project_name = "Unassigned Risks";
    $unassigned_risks_project_id = 0;
    $projects = get_projects();
    foreach($projects as $project){
        if($project['name'] == $unassigned_risks_project_name){
            $unassigned_risks_project_id = $project['value'];
            break;
        }
    }
    $stmt = $db->prepare("DELETE FROM `projects` WHERE value=:value; ");
    $stmt->bindParam(":value", $unassigned_risks_project_id);
    $stmt->execute();
    
    // Adding new field `control_ids` to `documents` table.
    if (!field_exists_in_table('control_ids', 'documents')) {
        echo "Adding new field `control_ids` to `documents` table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `documents` ADD `control_ids` VARCHAR(500) NOT NULL;");
        $stmt->execute();
    }

    // Adding new field `framework_ids` to `documents` table.
    if (!field_exists_in_table('framework_ids', 'documents')) {
        echo "Adding new field `framework_ids` to `documents` table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `documents` ADD `framework_ids` VARCHAR(500) NOT NULL;");
        $stmt->execute();
    }

    // Adding new field `valuation_level_name` to `asset_values` table
    if (!field_exists_in_table('valuation_level_name', 'asset_values')) {
        echo "Adding new field `valuation_level_name` to `asset_values` table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `asset_values` ADD `valuation_level_name` VARCHAR(100) NOT NULL;");
        $stmt->execute();
    }

    echo "Setting the default value for the SimpleRisk Base URL.<br />\n";
    $url = get_current_url();
    // Remove the admin path from the URL
    $url = preg_replace('/\/admin\/.*/', '', $url);
    add_setting('simplerisk_base_url', $url);

    // Update the database version
    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";
}

/***************************************
 * FUNCTION: UPGRADE FROM 20190331-001 *
 ***************************************/
function upgrade_from_20190331001($db){
    // Database version to upgrade
    $version_to_upgrade = '20190331-001';

    // Database version upgrading to
    $version_upgrading_to = '20190630-001';

    echo "Beginning SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";

    // Creating the asset_groups table.
    if (!table_exists('asset_groups')) {
        echo "Creating the asset_groups table.<br />\n";
        $stmt = $db->prepare("
            CREATE TABLE IF NOT EXISTS `asset_groups` (
                `id` INT(11) NOT NULL AUTO_INCREMENT,
                `name` VARCHAR(100) NOT NULL,
                PRIMARY KEY(id),
                CONSTRAINT `name_unique` UNIQUE (`name`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8;
        ");
        $stmt->execute();
    }

    // Creating the assets_asset_groups table.
    if (!table_exists('assets_asset_groups')) {
        echo "Creating the assets_asset_groups table.<br />\n";
        $stmt = $db->prepare("
            CREATE TABLE IF NOT EXISTS `assets_asset_groups` (
                `asset_id` INT(11) NOT NULL,
                `asset_group_id` INT(11) NOT NULL,
                CONSTRAINT `asset_asset_group_unique` UNIQUE (`asset_id`, `asset_group_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8;
        ");
        $stmt->execute();
    }

    if (!table_exists('risks_to_asset_groups')) {
        echo "Creating the risks_to_asset_groups table.<br />\n";
        $stmt = $db->prepare("
            CREATE TABLE IF NOT EXISTS `risks_to_asset_groups` (
                `risk_id` INT(11) NOT NULL,
                `asset_group_id` INT(11) NOT NULL,
                CONSTRAINT `risk_asset_group_unique` UNIQUE (`risk_id`, `asset_group_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8;
        ");
        $stmt->execute();
    }

    // Add support for the Mongolian language
    if (!get_value_by_name('languages', 'mn')) {
        echo "Add support for the Mongolian language.<br />\n";
        $stmt = $db->prepare("INSERT INTO languages (`name`, `full`) VALUES ('mn', 'Mongolian');");
        $stmt->execute();
    }

    if (!table_exists('assessment_answers_to_assets')) {
        echo "Creating the assessment_answers_to_assets table.<br />\n";
        $stmt = $db->prepare("
            CREATE TABLE IF NOT EXISTS `assessment_answers_to_assets` (
                `assessment_answer_id` INT(11) NOT NULL,
                `asset_id` INT(11) NOT NULL,
                CONSTRAINT `assessment_answer_asset_unique` UNIQUE (`assessment_answer_id`, `asset_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8;
        ");
        $stmt->execute();
    }

    if (!table_exists('assessment_answers_to_asset_groups')) {
        echo "Creating the assessment_answers_to_asset_groups table.<br />\n";
        $stmt = $db->prepare("
            CREATE TABLE IF NOT EXISTS `assessment_answers_to_asset_groups` (
                `assessment_answer_id` INT(11) NOT NULL,
                `asset_group_id` INT(11) NOT NULL,
                CONSTRAINT `assessment_answer_asset_group_unique` UNIQUE (`assessment_answer_id`, `asset_group_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8;
        ");
        $stmt->execute();
    }

    if (field_exists_in_table('team', 'assets')) {
        echo "Updating `team` field in `assets` table to string type.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `assets` CHANGE `team` `teams` VARCHAR(1000) NULL;  ");
        $stmt->execute();
    }
    
    if (field_exists_in_table('assets', 'assessment_answers')
        && table_exists('assessment_answers_to_asset_groups')
        && table_exists('assessment_answers_to_assets')) {

        // Get any answers that have assets setup        
        $stmt = $db->prepare("SELECT id, assets FROM assessment_answers WHERE TRIM(assets) != '' AND assets IS NOT NULL;");
        $stmt->execute();
        $answers = $stmt->fetchAll(PDO::FETCH_ASSOC);

        if ($answers) {
            echo "Migrating Assessment Answers to to the new database structure.<br />\n";

            // Iterate through the answers
            foreach($answers as $answer) {

                $answer_id = $answer['id'];
                $asset_names = explode(',', $answer['assets']);

                // Iterate through the asset names
                foreach($asset_names as $asset_name) {

                    if (!$asset_name)
                        continue;

                    // Get the asset id if it exists
                    $asset_id = asset_exists($asset_name);

                    // If it doesn't yet
                    if (!$asset_id)
                        // Then create it
                        $asset_id = add_asset_by_name_with_forced_verification($asset_name, true);

                    if (!$asset_id)
                        continue;

                    // Add the new asset for this assessment answer
                    $stmt = $db->prepare("INSERT INTO `assessment_answers_to_assets` (`assessment_answer_id`, `asset_id`) VALUES (:assessment_answer_id, :asset_id)");
                    $stmt->bindParam(":assessment_answer_id", $answer_id, PDO::PARAM_INT);
                    $stmt->bindParam(":asset_id", $asset_id, PDO::PARAM_INT);
                    $stmt->execute();
                }
            }
        }

        // Drop the assets column of the assessment_answers table
        echo "Dropping the assets column of the assessment_answers table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `assessment_answers` DROP COLUMN `assets`;");
        $stmt->execute();
    }

    // Updated `pending_risks` table's `asset` field to text type
    if (getTypeOfColumn('pending_risks', 'asset') == 'varchar') {
        echo "Updated `pending_risks` table's `asset` field to text type.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `pending_risks` CHANGE `asset` `affected_assets` TEXT;");
        $stmt->execute();
    }

    // Creating the items_to_teams table.
    if (!table_exists('items_to_teams')) {
        echo "Creating the `items_to_teams` table.<br />\n";
        $stmt = $db->prepare("
            CREATE TABLE IF NOT EXISTS `items_to_teams` (
                `item_id` INT(11) NOT NULL,
                `team_id` INT(11) NOT NULL,
                `type` VARCHAR(20) NOT NULL,
                CONSTRAINT `item_team_unique` UNIQUE (`item_id`, `team_id`, `type`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8;
        ");
        $stmt->execute();
    }

    // Add a new risk model to the `risk_models` table
    if (get_name_by_value('risk_models', 6, false) === false) {
        echo "Adding a new risk model (called 'Custom') to the `risk_models` table.<br />\n";
        $stmt = $db->prepare("INSERT INTO `risk_models` (`value`, `name`) VALUES (6, 'Custom');");
        $stmt->execute();
    }

    // Creating the custom_risk_model_values table.
    if (!table_exists('custom_risk_model_values')) {
        echo "Creating the `custom_risk_model_values` table.<br />\n";
        $stmt = $db->prepare("
            CREATE TABLE IF NOT EXISTS `custom_risk_model_values` (
                `impact` INT(11) NOT NULL,
                `likelihood` INT(11) NOT NULL,
                `value` DOUBLE(3,1) NOT NULL,
                CONSTRAINT `impact_likelihood_unique` UNIQUE (`impact`, `likelihood`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8;
        ");
        $stmt->execute();
        
        echo "Pre-populating the `custom_risk_model_values` table based on the currently selected 'Risk Model'.<br />\n";
        $GLOBALS['count_of_impacts']        = $count_of_impacts     = count(get_table("impact"));
        $GLOBALS['count_of_likelihoods']    = $count_of_likelihoods = count(get_table("likelihood"));

        foreach (range(1, $count_of_impacts) as $impact) {
            foreach (range(1, $count_of_likelihoods) as $likelihood) {
                set_stored_risk_score($impact, $likelihood, calculate_risk($impact, $likelihood));
            }
        }
    }

    // If the SimpleRisk instance is registered
    if (get_setting('registration_registered') != 0)
    {
        // Get the current registration values
        $name = get_setting('registration_name');
        $company = get_setting('registration_company');
        $title = get_setting('registration_title');
        $phone = get_setting('registration_phone');
        $email = get_setting('registration_email');

        // Split the name into two parts using the first space
        $array = explode(' ', $name, 2);
        $fname = (isset($array[0]) ? $array[0] : "");
        $lname = (isset($array[1]) ? $array[1] : "");

        // Add the new first and last name settings
        add_setting("registration_fname", $fname);
        add_setting("registration_lname", $lname);

        update_registration($name="", $company="", $title="", $phone="", $email="", $fname="", $lname="");
    }

    // Update the database version
    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";
}

/***************************************
 * FUNCTION: UPGRADE FROM 20190630-001 *
 ***************************************/
function upgrade_from_20190630001($db)
{
    // Database version to upgrade
    $version_to_upgrade = '20190630-001';

    // Database version upgrading to
    $version_upgrading_to = '20190930-001';

    echo "Beginning SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";

    echo "Creating dynamic_saved_selections table.<br />\n";
    $stmt = $db->prepare("
        CREATE TABLE IF NOT EXISTS `dynamic_saved_selections` (
          `value` int(11) NOT NULL AUTO_INCREMENT,
          `user_id` int(11) NOT NULL,
          `type` enum('private','public') NOT NULL,
          `name` varchar(100) NOT NULL,
          `custom_display_settings` varchar(1000) DEFAULT NULL,
          PRIMARY KEY(value)
        )  ENGINE=InnoDB DEFAULT CHARSET=utf8;
    ");
    $stmt->execute();

    echo "Updating location field type to string.<br />\n";
    $stmt = $db->prepare("ALTER TABLE `risks` CHANGE `location` `location` VARCHAR(500) NULL; ");
    $stmt->execute();

    echo "Updating unassigned values from 0 to empty string for location field.<br />\n";
    $stmt = $db->prepare("UPDATE `risks` SET location='' WHERE location='0' or location IS NULL; ");
    $stmt->execute();

    // Update the database version
    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";
}

/***************************************
 * FUNCTION: UPGRADE FROM 20190930-001 *
 ***************************************/
function upgrade_from_20190930001($db)
{
    // Database version to upgrade
    $version_to_upgrade = '20190930-001';

    // Database version upgrading to
    $version_upgrading_to = '20191130-001';

    echo "Beginning SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";

    if (field_exists_in_table('team', 'assets')) {
        echo "Updating `team` field in `assets` table to string type.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `assets` CHANGE `team` `teams` VARCHAR(1000) NULL;  ");
        $stmt->execute();
    }

    // Update the database version
    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";
}

/***************************************
 * FUNCTION: UPGRADE FROM 20191130-001 *
 ***************************************/
function upgrade_from_20191130001($db)
{
    // Database version to upgrade
    $version_to_upgrade = '20191130-001';

    // Database version upgrading to
    $version_upgrading_to = '20200328-001';

    echo "Beginning SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";

    // Creating junction table for mitigations <-> framework_controls and doing the migration
    if (field_exists_in_table('mitigation_controls', 'mitigations')) {
        if (!table_exists('mitigation_to_controls')) {
            echo "Creating mitigation_to_controls table.<br />\n";
            $stmt = $db->prepare("
                CREATE TABLE IF NOT EXISTS `mitigation_to_controls` (
                    `mitigation_id` int(11) NOT NULL,
                    `control_id` int(11) NOT NULL,
                    PRIMARY KEY(`mitigation_id`, `control_id`),
                    INDEX(`control_id`, `mitigation_id`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8;
            ");
            $stmt->execute();
        }

        echo "Migrating mitigation controls to new table.<br />\n";
        $stmt = $db->prepare("
            SELECT DISTINCT m.id mitigation_id, fc.id control_id FROM mitigations m, framework_controls fc WHERE FIND_IN_SET(fc.id, m.mitigation_controls);
        ");
        $stmt->execute();
        $array = $stmt->fetchAll(PDO::FETCH_GROUP|PDO::FETCH_ASSOC);

        foreach($array as $mitigation_id => $controls) {
            $sql = "INSERT INTO `mitigation_to_controls`(mitigation_id, control_id) values";
            foreach($controls as $control) {
                $sql .= "('{$mitigation_id}', '{$control['control_id']}'),";
            }
            $sql = trim($sql, ",");
            $stmt = $db->prepare($sql);
            $stmt->execute();
        }
        echo "Deleting `mitigation_controls` field from the `mitigations table`.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `mitigations` DROP `mitigation_controls`;");
        $stmt->execute();
    }

    // Creating junction table for framework_controls <-> frameworks associations and doing the migration
    if (field_exists_in_table('framework_ids', 'framework_controls')) {
        if (!table_exists('framework_control_to_framework')) {
            echo "Creating `framework_control_to_framework` table.<br />\n";
            $stmt = $db->prepare("
                CREATE TABLE IF NOT EXISTS `framework_control_to_framework` (
                    `control_id` int(11) NOT NULL,
                    `framework_id` int(11) NOT NULL,
                    PRIMARY KEY(`control_id`, `framework_id`),
                    INDEX(`framework_id`, `control_id`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8;
            ");
            $stmt->execute();
        }

        echo "Migrating framework_ids field in framework_controls table to new table.<br />\n";
        $stmt = $db->prepare("
            SELECT DISTINCT t1.id control_id, t2.value framework_id FROM `framework_controls` t1, frameworks t2 WHERE FIND_IN_SET(t2.value, t1.framework_ids);
        ");
        $stmt->execute();
        $array = $stmt->fetchAll(PDO::FETCH_GROUP|PDO::FETCH_ASSOC);

        foreach($array as $control_id => $frameworks) {
            $sql = "INSERT INTO `framework_control_to_framework`(control_id, framework_id) values";
            foreach($frameworks as $framework) {
                $sql .= "('{$control_id}', '{$framework['framework_id']}'),";
            }
            $sql = trim($sql, ",");
            $stmt = $db->prepare($sql);
            $stmt->execute();
        }
        echo "Deleting `framework_ids` field from the `framework_controls` table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `framework_controls` DROP `framework_ids`;");
        $stmt->execute();
    }

    // Creating junction table for risk <-> location associations and doing the migration
    if (field_exists_in_table('location', 'risks')) {
        if (!table_exists('risk_to_location')) {
            echo "Creating `risk_to_location` table.<br />\n";
            $stmt = $db->prepare("
                CREATE TABLE IF NOT EXISTS `risk_to_location` (
                    `risk_id` int(11) NOT NULL,
                    `location_id` int(11) NOT NULL,
                    PRIMARY KEY(`risk_id`, `location_id`),
                    INDEX(`location_id`, `risk_id`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8;
            ");
            $stmt->execute();
        }

        echo "Migrating location field in risks table to new table.<br />\n";
        $stmt = $db->prepare("
            SELECT DISTINCT t1.id risk_id, t2.value location_id FROM `risks` t1, `location` t2 WHERE FIND_IN_SET(t2.value, t1.location);
        ");
        $stmt->execute();
        $array = $stmt->fetchAll(PDO::FETCH_GROUP|PDO::FETCH_ASSOC);

        foreach($array as $risk_id => $locations) {
            $sql = "REPLACE INTO `risk_to_location`(risk_id, location_id) values";
            foreach($locations as $location) {
                $sql .= "('{$risk_id}', '{$location['location_id']}'),";
            }
            $sql = trim($sql, ",");
            $stmt = $db->prepare($sql);
            $stmt->execute();
        }

        echo "Deleting `location` field from the `risks` table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `risks` DROP `location`; ");
        $stmt->execute();
    }

    // Creating junction table for risk <-> team associations and doing the migration
    if (field_exists_in_table('team', 'risks')) {
        if (!table_exists('risk_to_team')) {
            echo "Creating `risk_to_team` table.<br />\n";
            $stmt = $db->prepare("
                CREATE TABLE IF NOT EXISTS `risk_to_team` (
                    `risk_id` int(11) NOT NULL,
                    `team_id` int(11) NOT NULL,
                    PRIMARY KEY(`risk_id`, `team_id`),
                    INDEX(`team_id`, `risk_id`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8;
            ");
            $stmt->execute();
        }

        echo "Migrating team field in risks table to new table.<br />\n";
        $stmt = $db->prepare("
            SELECT DISTINCT t1.id risk_id, t2.value team_id FROM `risks` t1, `team` t2 WHERE FIND_IN_SET(t2.value, t1.team);
        ");
        $stmt->execute();
        $array = $stmt->fetchAll(PDO::FETCH_GROUP|PDO::FETCH_ASSOC);

        foreach($array as $risk_id => $teams) {
            $sql = "INSERT INTO `risk_to_team`(risk_id, team_id) values";
            foreach($teams as $team) {
                $sql .= "('{$risk_id}', '{$team['team_id']}'),";
            }
            $sql = trim($sql, ",");
            $stmt = $db->prepare($sql);
            $stmt->execute();
        }

        echo "Deleting `team` field from the `risks` table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `risks` DROP `team`; ");
        $stmt->execute();
    }

    // Creating junction table for risk <-> technology associations and doing the migration
    if (field_exists_in_table('technology', 'risks')) {
        if (!table_exists('risk_to_technology')) {
            echo "Creating `risk_to_technology` table.<br />\n";
            $stmt = $db->prepare("
                CREATE TABLE IF NOT EXISTS `risk_to_technology` (
                    `risk_id` int(11) NOT NULL,
                    `technology_id` int(11) NOT NULL,
                    PRIMARY KEY(`risk_id`, `technology_id`),
                    INDEX(`technology_id`, `risk_id`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8;
            ");
            $stmt->execute();
        }

        echo "Migrating technology field in risks table to new table.<br />\n";
        $stmt = $db->prepare("
            SELECT DISTINCT t1.id risk_id, t2.value technology_id FROM `risks` t1, `technology` t2 WHERE FIND_IN_SET(t2.value, t1.technology);
        ");
        $stmt->execute();
        $array = $stmt->fetchAll(PDO::FETCH_GROUP|PDO::FETCH_ASSOC);

        foreach($array as $risk_id => $technologies) {
            $sql = "INSERT INTO `risk_to_technology`(risk_id, technology_id) values";
            foreach($technologies as $technology) {
                $sql .= "('{$risk_id}', '{$technology['technology_id']}'),";
            }
            $sql = trim($sql, ",");
            $stmt = $db->prepare($sql);
            $stmt->execute();
        }
        
        echo "Deleting `technology` field from the `risks` table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `risks` DROP `technology`; ");
        $stmt->execute();
    }

    // Creating junction table for risk <-> additional stakeholder(i.e. user) associations and doing the migration
    if (field_exists_in_table('additional_stakeholders', 'risks')) {
        if (!table_exists('risk_to_additional_stakeholder')) {
            echo "Creating `risk_to_additional_stakeholder` table.<br />\n";
            $stmt = $db->prepare("
                CREATE TABLE IF NOT EXISTS `risk_to_additional_stakeholder` (
                    `risk_id` int(11) NOT NULL,
                    `user_id` int(11) NOT NULL,
                    PRIMARY KEY(`risk_id`, `user_id`),
                    INDEX(`user_id`, `risk_id`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8;
            ");
            $stmt->execute();
        }

        echo "Migrating additional_stakeholders field in risks table to new table. <br />\n";
        $stmt = $db->prepare("
            SELECT DISTINCT t1.id risk_id, t2.value user_id FROM `risks` t1, `user` t2 WHERE FIND_IN_SET(t2.value, t1.additional_stakeholders);
        ");
        $stmt->execute();
        $array = $stmt->fetchAll(PDO::FETCH_GROUP|PDO::FETCH_ASSOC);

        foreach($array as $risk_id => $additional_stakeholders) {
            $sql = "INSERT INTO `risk_to_additional_stakeholder`(risk_id, user_id) values";
            foreach($additional_stakeholders as $additional_stakeholder) {
                $sql .= "('{$risk_id}', '{$additional_stakeholder['user_id']}'),";
            }
            $sql = trim($sql, ",");
            $stmt = $db->prepare($sql);
            $stmt->execute();
        }

        echo "Deleting `additional_stakeholders` field from the `risks` table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `risks` DROP `additional_stakeholders`; ");
        $stmt->execute();
    }

    // Creating junction table for mitigation <-> team associations and doing the migration
    if (field_exists_in_table('mitigation_team', 'mitigations')) {
        if (!table_exists('mitigation_to_team')) {
            echo "Creating `mitigation_to_team` table.<br />\n";
            $stmt = $db->prepare("
                CREATE TABLE IF NOT EXISTS `mitigation_to_team` (
                    `mitigation_id` int(11) NOT NULL,
                    `team_id` int(11) NOT NULL,
                    PRIMARY KEY(`mitigation_id`, `team_id`),
                    INDEX(`team_id`, `mitigation_id`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8;
            ");
            $stmt->execute();
        }

        echo "Migrating mitigation_team field in mitigations table to new table<br />\n";
        $stmt = $db->prepare("
            SELECT DISTINCT t1.id mitigation_id, t2.value team_id FROM `mitigations` t1, `team` t2 WHERE FIND_IN_SET(t2.value, t1.mitigation_team);
        ");
        $stmt->execute();
        $array = $stmt->fetchAll(PDO::FETCH_GROUP|PDO::FETCH_ASSOC);

        foreach($array as $mitigation_id => $teams) {
            $sql = "INSERT INTO `mitigation_to_team`(mitigation_id, team_id) values";
            foreach($teams as $team) {
                $sql .= "('{$mitigation_id}', '{$team['team_id']}'),";
            }
            $sql = trim($sql, ",");
            $stmt = $db->prepare($sql);
            $stmt->execute();
        }

        echo "Deleting `mitigation_team` field from the `mitigations` table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `mitigations` DROP `mitigation_team`; ");
        $stmt->execute();
    }
    
    // Creating junction table for user <-> team associations and doing the migration
    if (field_exists_in_table('teams', 'user')) {

        if (!table_exists('user_to_team')) {
            echo "Creating `user_to_team` table.<br />\n";
            $stmt = $db->prepare("
                CREATE TABLE IF NOT EXISTS `user_to_team` (
                    `user_id` int(11) NOT NULL,
                    `team_id` int(11) NOT NULL,
                    PRIMARY KEY(`user_id`, `team_id`),
                    INDEX(`team_id`, `user_id`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8;
            ");
            $stmt->execute();
        }

        echo "Migrating teams field in user table to a new table<br />\n";
        $stmt = $db->prepare("
            SELECT
                DISTINCT u.value as user_id, t.value as team_id
            FROM
                `user` u, `team` t
            WHERE
                FIND_IN_SET(t.value, replace(u.teams, ':', ',')) OR u.teams = 'all' or u.admin=1;
        ");
        $stmt->execute();
        $array = $stmt->fetchAll(PDO::FETCH_GROUP|PDO::FETCH_ASSOC);

        foreach($array as $user_id => $teams) {
            $sql = "REPLACE INTO `user_to_team`(user_id, team_id) values";
            foreach($teams as $team) {
                $sql .= "('{$user_id}', '{$team['team_id']}'),";
            }
            $sql = trim($sql, ",");
            $stmt = $db->prepare($sql);
            $stmt->execute();
        }

        echo "Deleting `teams` field from the `user` table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `user` DROP `teams`;");
        $stmt->execute();
    }

    if (!index_exists_on_table('taggee_type', 'tags_taggees')) {
        echo "Adding index 'taggee_type' to table 'tags_taggees'.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `tags_taggees` ADD INDEX `taggee_type` (`taggee_id`, `type`);");
        $stmt->execute();
    }

    if (!index_exists_on_table('risk_id', 'mitigations')) {
        echo "Adding index 'risk_id' to table 'mitigations'.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `mitigations` ADD INDEX `risk_id` (`risk_id`);");
        $stmt->execute();
    }

    if (!index_exists_on_table('calculated_risk', 'risk_scoring')) {
        echo "Adding index 'calculated_risk' to table 'risk_scoring'.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `risk_scoring` ADD INDEX `calculated_risk` (`calculated_risk`);");
        $stmt->execute();
    }

    if (!index_exists_on_table('risk_id', 'mitigation_accept_users')) {
        echo "Adding index 'risk_id' to table 'mitigation_accept_users'.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `mitigation_accept_users` ADD INDEX `risk_id` (`risk_id`);");
        $stmt->execute();
    }

    if (!index_exists_on_table('category', 'risks')) {
        echo "Adding index 'category' to table 'risks'.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `risks` ADD INDEX `category` (`category`);");
        $stmt->execute();
    }

    if (!index_exists_on_table('close_id', 'risks')) {
        echo "Adding index 'close_id' to table 'risks'.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `risks` ADD INDEX `close_id` (`close_id`);");
        $stmt->execute();
    }

    if (!index_exists_on_table('mgmt_review', 'risks')) {
        echo "Adding index 'mgmt_review' to table 'risks'.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `risks` ADD INDEX `mgmt_review` (`mgmt_review`);");
        $stmt->execute();
    }

    if (!index_exists_on_table('owner', 'risks')) {
        echo "Adding index 'owner' to table 'risks'.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `risks` ADD INDEX `owner` (`owner`);");
        $stmt->execute();
    }

    if (!index_exists_on_table('project_id', 'risks')) {
        echo "Adding index 'project_id' to table 'risks'.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `risks` ADD INDEX `project_id` (`project_id`);");
        $stmt->execute();
    }

    if (!index_exists_on_table('source', 'risks')) {
        echo "Adding index 'source' to table 'risks'.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `risks` ADD INDEX `source` (`source`);");
        $stmt->execute();
    }

    if (!index_exists_on_table('status', 'risks')) {
        echo "Adding index 'status' to table 'risks'.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `risks` ADD INDEX `status` (`status`);");
        $stmt->execute();
    }

    if (!index_exists_on_table('submitted_by', 'risks')) {
        echo "Adding index 'submitted_by' to table 'risks'.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `risks` ADD INDEX `submitted_by` (`submitted_by`);");
        $stmt->execute();
    }

    if (!index_exists_on_table('regulation', 'risks')) {
        echo "Adding index 'regulation' to table 'risks'.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `risks` ADD INDEX `regulation` (`regulation`);");
        $stmt->execute();
    }

    if (!index_exists_on_table('item_type', 'items_to_teams')) {
        echo "Adding index 'item_type' to table 'items_to_teams'.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `items_to_teams` ADD INDEX `item_type` (`item_id`, `type`);");
        $stmt->execute();
    }

    if (!index_exists_on_table('team_type', 'items_to_teams')) {
        echo "Adding index 'team_type' to table 'items_to_teams'.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `items_to_teams` ADD INDEX `team_type` (`team_id`, `type`);");
        $stmt->execute();
    }

    if (!index_exists_on_table('type', 'items_to_teams')) {
        echo "Adding index 'type' to table 'items_to_teams'.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `items_to_teams` ADD INDEX `type` (`type`);");
        $stmt->execute();
    }

    if (!index_exists_on_table('asset_id', 'risks_to_assets')) {
        echo "Adding index 'asset_id' to table 'risks_to_assets'.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `risks_to_assets` ADD INDEX `asset_id` (`asset_id`, `risk_id`);");
        $stmt->execute();
    }

    if (!index_exists_on_table('asset_group_id', 'risks_to_asset_groups')) {
        echo "Adding index 'asset_group_id' to table 'risks_to_asset_groups'.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `risks_to_asset_groups` ADD INDEX `asset_group_id` (`asset_group_id`, `risk_id`);");
        $stmt->execute();
    }

    if (!field_exists_in_table('custom_selection_settings', 'dynamic_saved_selections')) {
        echo "Add `custom_selection_settings` field to `dynamic_saved_selections` table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `dynamic_saved_selections` ADD `custom_selection_settings` VARCHAR(1000) NOT NULL AFTER `custom_display_settings`;");
        $stmt->execute();
    }

    // To make sure page loads won't fail after the upgrade
    // as this session variable is not set by the previous version of the login logic
    $_SESSION['latest_version_app'] = latest_version('app');

    // Update the database version
    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";
}

/***************************************
 * FUNCTION: UPGRADE FROM 20200328-001 *
 ***************************************/
function upgrade_from_20200328001($db)
{
    // Database version to upgrade
    $version_to_upgrade = '20200328-001';

    // Database version upgrading to
    $version_upgrading_to = '20200401-001';

    echo "Beginning SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";

    // To make sure page loads won't fail after the upgrade
    // as this session variable is not set by the previous version of the login logic
    $_SESSION['latest_version_app'] = latest_version('app');

    // Update the database version
    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";
}

/***************************************
 * FUNCTION: UPGRADE FROM 20200401-001 *
 ***************************************/
function upgrade_from_20200401001($db)
{
    // Database version to upgrade
    $version_to_upgrade = '20200401-001';

    // Database version upgrading to
    $version_upgrading_to = '20200711-001';

    echo "Beginning SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";

    // Add a document owner field to documents table
    if (!field_exists_in_table('document_owner', 'documents')) {
        echo "Adding a document owner field to documents table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `documents` ADD `document_owner` INT DEFAULT 0 NOT NULL AFTER `framework_ids`;");
        $stmt->execute();
    }
    // Add a additional stakeholders field to documents table
    if (!field_exists_in_table('additional_stakeholders', 'documents')) {
        echo "Adding a additional stakeholders field to documents table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `documents` ADD `additional_stakeholders` VARCHAR(500) NOT NULL AFTER `document_owner`;");
        $stmt->execute();
    }
    // Add a approver field to documents table
    if (!field_exists_in_table('approver', 'documents')) {
        echo "Adding a approver field to documents table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `documents` ADD `approver` INT DEFAULT 0 NOT NULL AFTER `additional_stakeholders`;");
        $stmt->execute();
    }
    // Change a review_date field to approval_date in documents table
    if (field_exists_in_table('review_date', 'documents')) {
        echo "Change a review_date field to approval_date in documents table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `documents` CHANGE `review_date` `approval_date` DATE NULL DEFAULT NULL;");
        $stmt->execute();
    }
    // Add a custom_column_filters field to dynamic_saved_selections table
    if (!field_exists_in_table('custom_column_filters', 'dynamic_saved_selections')) {
        echo "Adding a custom_column_filters field to dynamic_saved_selections table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `dynamic_saved_selections` ADD `custom_column_filters` TEXT NOT NULL AFTER `custom_selection_settings`;");
        $stmt->execute();
    }
    // Add new permission fields to user table
    if (!field_exists_in_table('add_projects', 'user')) {
        echo "Adding new field `add_projects` to `user` table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `user` ADD `add_projects` TINYINT(1) NOT NULL DEFAULT '0'");
        $stmt->execute();
    }
    if (!field_exists_in_table('delete_projects', 'user')) {
        echo "Adding new field `delete_projects` to `user` table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `user` ADD `delete_projects` TINYINT(1) NOT NULL DEFAULT '0'");
        $stmt->execute();
    }
    if (!field_exists_in_table('manage_projects', 'user')) {
        echo "Adding new field `manage_projects` to `user` table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `user` ADD `manage_projects` TINYINT(1) NOT NULL DEFAULT '0'");
        $stmt->execute();
    }
    // Add new permission for Compliance
    if (!field_exists_in_table('define_tests', 'user')) {
        echo "Adding new field `define_tests` to `user` table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `user` ADD `define_tests` TINYINT(1) NOT NULL DEFAULT '0'");
        $stmt->execute();
    }
    if (!field_exists_in_table('edit_tests', 'user')) {
        echo "Adding new field `edit_tests` to `user` table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `user` ADD `edit_tests` TINYINT(1) NOT NULL DEFAULT '0'");
        $stmt->execute();
    }
    if (!field_exists_in_table('delete_tests', 'user')) {
        echo "Adding new field `delete_tests` to `user` table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `user` ADD `delete_tests` TINYINT(1) NOT NULL DEFAULT '0'");
        $stmt->execute();
    }
    if (!field_exists_in_table('initiate_audits', 'user')) {
        echo "Adding new field `initiate_audits` to `user` table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `user` ADD `initiate_audits` TINYINT(1) NOT NULL DEFAULT '0'");
        $stmt->execute();
    }
    if (!field_exists_in_table('modify_audits', 'user')) {
        echo "Adding new field `modify_audits` to `user` table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `user` ADD `modify_audits` TINYINT(1) NOT NULL DEFAULT '0'");
        $stmt->execute();
    }
    if (!field_exists_in_table('reopen_audits', 'user')) {
        echo "Adding new field `reopen_audits` to `user` table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `user` ADD `reopen_audits` TINYINT(1) NOT NULL DEFAULT '0'");
        $stmt->execute();
    }
    if (!field_exists_in_table('delete_audits', 'user')) {
        echo "Adding new field `delete_audits` to `user` table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `user` ADD `delete_audits` TINYINT(1) NOT NULL DEFAULT '0'");
        $stmt->execute();
    }
    // Add a review_frequency field to documents table
    if (!field_exists_in_table('review_frequency', 'documents')) {
        echo "Adding a review frequency field to documents table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `documents` ADD `review_frequency` INT NOT NULL DEFAULT '0' AFTER `creation_date`;");
        $stmt->execute();
    }
    // Add a next_review_date field to documents table
    if (!field_exists_in_table('next_review_date', 'documents')) {
        echo "Adding a next review date field to documents table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `documents` ADD `next_review_date` DATE NOT NULL AFTER `review_frequency`;");
        $stmt->execute();
    }

    // Add the new risk management permissions to users who currently have the allow access to risk management menu
    echo "Add the new risk management permissions to users who can access risk management menu.<br />\n";
    $stmt = $db->prepare("UPDATE `user` SET `add_projects` = '1', `delete_projects` = '1', `manage_projects` = '1' WHERE `riskmanagement` = 1;");
    $stmt->execute();

    // Add the new compliance permissions to users who currently have the allow access to access compliance menu
    echo "Add the new compliance permissions to users who can access compliance menu.<br />\n";
    $stmt = $db->prepare("UPDATE `user` SET `define_tests` = '1', `edit_tests` = '1', `delete_tests` = '1', `initiate_audits` = '1', `modify_audits` = '1', `reopen_audits` = '1', `delete_audits` = '1' WHERE `compliance` = 1 ");
    $stmt->execute();

    // Add the new permissions to Administrator role
    echo "Add the new permissions to Administrator role.<br />\n";
    $new_permissions = array(
        "add_projects",
        "delete_projects",
        "manage_projects",
        "define_tests",
        "edit_tests",
        "delete_tests",
        "initiate_audits",
        "modify_audits",
        "reopen_audits",
        "delete_audits"
    );
    foreach ($new_permissions as $permission)
    {
        $stmt = $db->prepare("DELETE FROM `role_responsibilities` WHERE `role_id`=1 AND `responsibility_name` = :responsibility_name");
        $stmt->bindParam(":responsibility_name", $permission, PDO::PARAM_STR, 100);
        $stmt->execute();
        $stmt = $db->prepare("INSERT INTO `role_responsibilities`(`role_id`, `responsibility_name`) VALUES(1, :responsibility_name);");
        $stmt->bindParam(":responsibility_name", $permission, PDO::PARAM_STR, 100);
        $stmt->execute();
    }

    // Add a file id field to document exceptions table
    if (!field_exists_in_table('file_id', 'document_exceptions')) {
        echo "Add a file id field to document exceptions table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `document_exceptions` ADD `file_id` INT NOT NULL;");
        $stmt->execute();
    }

    // Add a validation_details field to mitigation_to_controls table
    if (!field_exists_in_table('validation_details', 'mitigation_to_controls')) {
        echo "Adding a validation details field to mitigation_to_controls table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `mitigation_to_controls` ADD `validation_details` MEDIUMTEXT NULL AFTER `control_id`;");
        $stmt->execute();
    }

    // Add a validation_owner field to mitigation_to_controls table
    if (!field_exists_in_table('validation_owner', 'mitigation_to_controls')) {
        echo "Adding a validation owner field to mitigation_to_controls table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `mitigation_to_controls` ADD `validation_owner` INT NULL DEFAULT '0' AFTER `validation_details`;");
        $stmt->execute();
    }

    // Add a validation_mitigation_percent field to mitigation_to_controls table
    if (!field_exists_in_table('validation_mitigation_percent', 'mitigation_to_controls')) {
        echo "Adding a validation mitigation percent field to mitigation_to_controls table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `mitigation_to_controls` ADD `validation_mitigation_percent` INT NULL DEFAULT '0' AFTER `validation_owner`;");
        $stmt->execute();
    }

    // Add a table for framework control mappings
    echo "Adding a table for framework control mappings.<br />\n";
    $stmt = $db->prepare("CREATE TABLE IF NOT EXISTS `framework_control_mappings` (`id` int(11) NOT NULL AUTO_INCREMENT,`control_id` int(11) NOT NULL,`framework` int(11) NOT NULL,`reference_name` varchar(200) NOT NULL, PRIMARY KEY (`id`)) ENGINE=InnoDB DEFAULT CHARSET=utf8;");
    $stmt->execute();

    // Migrate every framework and control into new mapping table
    echo "Migrate every framework and control into new mapping table.<br />\n";
    $stmt = $db->prepare("DELETE t1 FROM `framework_control_mappings` t1 LEFT JOIN framework_control_to_framework t2 ON t1.`control_id` = t2.`control_id` AND t1.`framework` = t2.framework_id WHERE t2.`control_id` IS NOT NULL");
    $stmt->execute();

    $stmt = $db->prepare("INSERT INTO `framework_control_mappings` (`control_id`, `framework`, `reference_name`) SELECT t1.`control_id`, t1.`framework_id`, t3.`control_number` FROM `framework_control_to_framework` t1 LEFT JOIN frameworks t2 ON t1.framework_id = t2.value LEFT JOIN framework_controls t3 ON t1.control_id = t3.id WHERE t2.status = 1");
    $stmt->execute();

    // Add a table for risk grouping
    echo "Adding a table for risk grouping.<br />\n";
    $stmt = $db->prepare("CREATE TABLE IF NOT EXISTS `risk_grouping` (`value` int(11) NOT NULL AUTO_INCREMENT, `name` varchar(50) NOT NULL, PRIMARY KEY (`value`)) ENGINE=InnoDB DEFAULT CHARSET=utf8;");
    $stmt->execute();

    // Add new group to risk grouping table
    echo "Add new group to risk grouping table.<br />\n";
    $stmt = $db->prepare("INSERT IGNORE INTO `risk_grouping` (`value`, `name`) VALUES
        (1, 'Access Control'),
        (2, 'Asset Management'),
        (3, 'Business Continuity'),
        (4, 'Exposure'),
        (5, 'Governance'),
        (6, 'Situational Awareness');");
    $stmt->execute();

    // Add a table for risk function
    echo "Adding a table for risk function.<br />\n";
    $stmt = $db->prepare("CREATE TABLE IF NOT EXISTS `risk_function` (`value` int(11) NOT NULL AUTO_INCREMENT, `name` varchar(50) NOT NULL, PRIMARY KEY (`value`)) ENGINE=InnoDB DEFAULT CHARSET=utf8;");
    $stmt->execute();

    // Add new rows to risk function table
    echo "Add new rows to risk function table.<br />\n";
    $stmt = $db->prepare("INSERT IGNORE INTO `risk_function` (`value`, `name`) VALUES
        (1, 'Identify'),
        (2, 'Protect'),
        (3, 'Detect'),
        (4, 'Respond'),
        (5, 'Recover');");
    $stmt->execute();

    // Add a table for risk catalog
    echo "Adding a table for risk catalog.<br />\n";
    $stmt = $db->prepare("CREATE TABLE IF NOT EXISTS `risk_catalog` ( `id` int(11) NOT NULL AUTO_INCREMENT, `number` varchar(20) NOT NULL, `grouping` int(11) NOT NULL, `name` varchar(1000) NOT NULL, `description` text NOT NULL, `function` int(11) NOT NULL, `order` int(11) NOT NULL, PRIMARY KEY (`id`)) ENGINE=InnoDB DEFAULT CHARSET=utf8;");
    $stmt->execute();

    // Add new rows to risk catalog table
    echo "Add new rows to risk catalog table.<br />\n";
    $stmt = $db->prepare("INSERT IGNORE INTO `risk_catalog` (`id`, `number`, `grouping`, `name`, `description`, `function`, `order`) VALUES
        (1, 'R-AC-1', 1, 'Inability to maintain individual accountability', 'There is a failure to maintain asset ownership and it is not possible to have non-repudiation of actions or inactions.', 2, 1),
        (2, 'R-AC-2', 1, 'Improper assignment of privileged functions', 'There is a failure to implement lease privileges.', 2, 2),
        (3, 'R-AC-3', 1, 'Privilege escalation', 'Access to privileged functions cannot be controlled.', 2, 3),
        (4, 'R-AC-4', 1, 'Unauthorized access', 'Access is granted to unauthorized individuals or services.', 2, 4),
        (5, 'R-AM-1', 2, 'Lost, damaged or stolen asset(s)', 'Asset(s) are lost, damaged or stolen.', 2, 5),
        (6, 'R-AM-2', 2, 'Loss of integrity through unauthorized changes ', 'Unauthorized changes damage the integrity of the system / application / service.', 2, 6),
        (7, 'R-BC-1', 3, 'Business interruption ', 'There is increased latency or a service outage.', 5, 7),
        (8, 'R-BC-2', 3, 'Data loss / corruption ', 'There is a failure to maintain the confidentiality of the data (compromise) or data is corrupted (loss).', 5, 8),
        (9, 'R-BC-3', 3, 'Improper response to incidents ', 'Response actions fail to act appropriately in a timely manner to properly address the incident.', 4, 9),
        (10, 'R-BC-4', 3, 'Inability to investigate / prosecute incidents', 'Response actions either corrupt evidence or impede the ability to prosecute incidents.', 4, 10),
        (11, 'R-BC-5', 3, 'Expense associated with managing a loss event', 'There are financial reprocussions from responding to an incident or loss.', 4, 11),
        (12, 'R-BC-6', 3, 'Reduction in productivity', 'Productivity is negatively affected by the incident.', 2, 12),
        (13, 'R-EX-1', 4, 'Loss of revenue ', 'A financial loss occures from either a loss of clients or inability to generate future revenue.', 5, 13),
        (14, 'R-EX-2', 4, 'Cancelled contract', 'A contract is cancelled due to a violation of a contract clause.', 5, 14),
        (15, 'R-EX-3', 4, 'Diminished competitive advantage', 'The competitive advantage of the organization is jeapordized.', 5, 15),
        (16, 'R-EX-4', 4, 'Diminished reputation ', 'Negative publicity tarnishes the organization\'s reputation.', 5, 16),
        (17, 'R-EX-5', 4, 'Fines and judgements', 'There are legal and/or financial damages resulting from statutory / regulatory / contractual non-compliance.', 5, 17),
        (18, 'R-EX-6', 4, 'Unmitigated vulnerabilities', 'Thre are unmitigated technical vulnerabilities that exist without compensating controls or other mitigation actions.', 2, 18),
        (19, 'R-EX-7', 4, 'System compromise', 'Malicious software infects the system(s) that affects its confidentiality, integrity and availability.', 2, 19),
        (20, 'R-EX-8', 4, 'Information loss / compromise due to technical attack', 'Users fall for phishing, or other technical attacks, that compromise data, systems, applications or services.', 2, 20),
        (21, 'R-EX-9', 4, 'Information loss / compromise due to non-technical attack', 'Users fall for a social engineering attack, that compromise data, systems, applications or services.', 2, 21),
        (22, 'R-GV-1', 5, 'Inability to support business processes / missions', 'Security /privacy are unable to support the organization\'s mission requirements for secure technologies & processes.', 2, 22),
        (23, 'R-GV-2', 5, 'Ineffective remediation actions', 'There is no oversight to ensure remediation actions are correct and/or effective.', 2, 23),
        (24, 'R-GV-3', 5, 'Improper internal security / privacy practices', 'Internal procedures do not exist or are improper. Procedures fail to meet \"reasonable practices\" expected by industry standards.', 2, 24),
        (25, 'R-GV-4', 5, 'Improper third-party security / privacy practices', 'Third-party procedures do not exist or are improper. Procedures fail to meet \"reasonable practices\" expected by industry standards.', 2, 25),
        (26, 'R-GV-5', 5, 'Lack of accountability for security / privacy roles & responsibilities', 'There is a failure to govern security / privacy roles & responsibilities.', 1, 26),
        (27, 'R-GV-6', 5, 'Gap or lapse in security / privacy controls coverage', 'There is improper scoping of control environment, which leads to a potential gap or lapse in security / privacy controls coverage.', 1, 27),
        (28, 'R-GV-7', 5, 'Abusive content or action', 'There is harmful speech / violence threats / illegal content that negatively affect business operations.', 1, 28),
        (29, 'R-SA-1', 6, 'Inability to maintain situational awareness', 'There is an inability to detect incidents.', 3, 29),
        (30, 'R-SA-2', 6, 'Lack of a security-minded workforce', 'The workforce lacks user-level understanding about security & privacy principles.', 2, 30),
        (31, 'R-SA-3', 6, 'Lack of oversight of internal security / privacy controls', 'There is a lack of due diligence / due care in overseeing the organization\'s internal security / privacy controls.', 1, 31),
        (32, 'R-SA-4', 6, 'Lack of oversight of third-party security / privacy controls ', 'There is a lack of due diligence / due care in overseeing security / privacy controls operated by third-party service providers.', 1, 32);
    ");
    $stmt->execute();

    // Add new setting for risk mapping required
    echo "Add new setting for risk mapping required.<br />\n";
    $stmt = $db->prepare("INSERT IGNORE INTO `settings` (`name`, `value`) VALUES ('risk_mapping_required',0);");
    $stmt->execute();

    // Add a risk_catalog_mapping field to risks table
    if (!field_exists_in_table('risk_catalog_mapping', 'risks')) {
        echo "Adding a risk catalog mapping field to risks table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `risks` ADD `risk_catalog_mapping` INT NULL DEFAULT NULL;");
        $stmt->execute();
    }

    // To make sure page loads won't fail after the upgrade
    // as this session variable is not set by the previous version of the login logic
    $_SESSION['latest_version_app'] = latest_version('app');

    // Update the database version
    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";

}

/***************************************
 * FUNCTION: UPGRADE FROM 20200711-001 *
 ***************************************/
function upgrade_from_20200711001($db)
{
    // Database version to upgrade
    $version_to_upgrade = '20200711-001';

    // Database version upgrading to
    $version_upgrading_to = '20201005-001';

    echo "Beginning SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";

    // Add a custom_plan_mitigation_display_settings field to user table
    if (!field_exists_in_table('custom_plan_mitigation_display_settings', 'user')) {
        echo "Adding a custom_plan_mitigation_display_settings field to user table.<br />\n";
        $stmt = $db->prepare('ALTER TABLE `user` ADD `custom_plan_mitigation_display_settings` VARCHAR(2000) NULL DEFAULT \'{"risk_colums":[["id","1"],["risk_status","1"],["subject","1"],["calculated_risk","1"],["submission_date","1"]],"mitigation_colums":[["mitigation_planned","1"]],"review_colums":[["management_review","1"]]}
\';');
        $stmt->execute();
    }

    // Add a custom_perform_reviews_display_settings field to user table
    if (!field_exists_in_table('custom_perform_reviews_display_settings', 'user')) {
        echo "Adding a custom_perform_reviews_display_settings field to user table.<br />\n";
        $stmt = $db->prepare('ALTER TABLE `user` ADD `custom_perform_reviews_display_settings` VARCHAR(2000) NULL DEFAULT \'{"risk_colums":[["id","1"],["risk_status","1"],["subject","1"],["calculated_risk","1"],["submission_date","1"]],"mitigation_colums":[["mitigation_planned","1"]],"review_colums":[["management_review","1"]]}
\';');
        $stmt->execute();
    }

    // Add a custom_reviewregularly_display_settings field to user table
    if (!field_exists_in_table('custom_reviewregularly_display_settings', 'user')) {
        echo "Adding a custom_reviewregularly_display_settings field to user table.<br />\n";
        $stmt = $db->prepare('ALTER TABLE `user` ADD `custom_reviewregularly_display_settings` VARCHAR(2000) NULL DEFAULT \'{"risk_colums":[["id","1"],["risk_status","1"],["subject","1"],["calculated_risk","1"],["days_open","1"]],"review_colums":[["management_review","0"],["review_date","0"],["next_step","0"],["next_review_date","1"],["comments","0"]]}\';');
        $stmt->execute();
    }

    // Add a control_id index to framework_control_mappings table
    if (!index_exists_on_table('control_id', 'framework_control_mappings')) {
        echo "Adding index 'control_id' to framework_control_mappings table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `framework_control_mappings` ADD INDEX `control_id`(`control_id`);");
        $stmt->execute();
    }

    // Add a framework index to framework_control_mappings table
    if (!index_exists_on_table('framework', 'framework_control_mappings')) {
        echo "Adding index 'framework' to framework_control_mappings table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `framework_control_mappings` ADD INDEX `framework`(`framework`);");
        $stmt->execute();
    }

    // Fix the `tag` field's length of the `tags` table 
    if (table_exists('tags')) {
        echo "Fix the `tag` field's length of the `tags` table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `tags` CHANGE `tag` `tag` VARCHAR(255) NOT NULL;");
        $stmt->execute();
    }

    $permission_groups_and_permissions = [
        'governance' => [
            'name' => 'Governance',
            'description' => '',
            'order' => 1,
            'permissions' => [
                'governance' => [
                    'name' => 'Allow Access to "Governance" Menu',
                    'description' => 'This permission grants a user access to the "Governance" menu in SimpleRisk.',
                    'order' => 1,
                ],
                'add_new_frameworks' => [
                    'name' => 'Able to Add New Frameworks',
                    'description' => 'This permission allows a user to create new Control Frameworks in the "Governance" menu at the top, followed by "Define Control Frameworks" menu on the left.',
                    'order' => 2
                ],
                'modify_frameworks' => [
                    'name' => 'Able to Modify Existing Frameworks',
                    'description' => 'This permission allows a user to modify existing Control Frameworks in the "Governance" menu at the top, followed by "Define Control Frameworks" menu on the left.',
                    'order' => 3
                ],
                'delete_frameworks' => [
                    'name' => 'Able to Delete Existing Frameworks',
                    'description' => 'This permission allows a user to delete existing Control Frameworks in the "Governance" menu at the top, followed by "Define Control Frameworks" menu on the left.',
                    'order' => 4
                ],
                'add_new_controls' => [
                    'name' => 'Able to Add New Controls',
                    'description' => 'This permission allows a user to add new Framework Controls in the "Governance" menu at the top, followed by "Define Control Frameworks" menu on the left then going to the controls tab.',
                    'order' => 5
                ],
                'modify_controls' => [
                    'name' => 'Able to Modify Existing Controls',
                    'description' => 'This permission allows a user to modify existing Framework Controls in the "Governance" menu at the top, followed by "Define Control Frameworks" menu on the left then going to the controls tab.',
                    'order' => 6
                ],
                'delete_controls' => [
                    'name' => 'Able to Delete Existing Controls',
                    'description' => 'This permission allows a user to delete existing Framework Controls in the "Governance" menu at the top, followed by "Define Control Frameworks" menu on the left then going to the controls tab.',
                    'order' => 7
                ],
                'add_documentation' => [
                    'name' => 'Able to Add Documentation',
                    'description' => 'This permission allows a user to upload Policies/Guidelines/Standards/Procedures in the "Governance" menu at the top, followed by "Document Program" on the left.',
                    'order' => 8
                ],
                'modify_documentation' => [
                    'name' => 'Able to Modify Documentation',
                    'description' => 'This permission allows a user to modify Policies/Guidelines/Standards/Procedures in the "Governance" menu at the top, followed by "Document Program" on the left.',
                    'order' => 9
                ],
                'delete_documentation' => [
                    'name' => 'Able to Delete Documentation',
                    'description' => 'This permission allows a user to delete Policies/Guidelines/Standards/Procedures in the "Governance" menu at the top, followed by "Document Program" on the left.',
                    'order' => 10
                ],
                'view_exception' => [
                    'name' => 'Able to View Exceptions',
                    'description' => 'This permission allows a user to view exceptions for Policies and Controls as well as Unapproved Exceptions in the "Governance" menu at the top, followed by "Define Exceptions" on the left.',
                    'order' => 11
                ],
                'create_exception' => [
                    'name' => 'Able to Create Exceptions',
                    'description' => 'This permission allows a user to create exceptions for Policies and Controls in the "Governance" menu at the top, followed by "Define Exceptions" on the left.',
                    'order' => 12
                ],
                'update_exception' => [
                    'name' => 'Able to Update Exceptions',
                    'description' => 'This permission allows a user to modify/update exceptions for Policies and Controls in the "Governance" menu at the top, followed by "Define Exceptions" on the left.',
                    'order' => 13
                ],
                'delete_exception' => [
                    'name' => 'Able to Delete Exceptions',
                    'description' => 'This permission allows a user to delete exceptions for Policies and Controls in the "Governance" menu at the top, followed by "Define Exceptions" on the left.',
                    'order' => 14
                ],
                'approve_exception' => [
                    'name' => 'Able to Approve Exceptions',
                    'description' => 'This permission allows a user to approve an exception moving it from the Unapproved Exceptions tab to its respecitve Policy or Control Exceptions tab in the "Governance" menu at the top, followed by "Define Exceptions" on the left.',
                    'order' => 15
                ]
            ]
        ],
        'risk_management' => [
            'name' => 'Risk Management',
            'description' => '',
            'order' => 2,
            'permissions' => [
                'riskmanagement' => [
                    'name' => 'Allow Access to "Risk Management" Menu',
                    'description' => 'This permission will allow a user to see the "Risk Management" menu in SimpleRisk and allow them to use any risk management responsibilities they have been assigned. If a user has been assigned this permission, but no others, they will only be able to see the details for risks, mitigations, and reviews, but will not be able to edit or submit anything. (Note: If team-based separation is in use, users will only see risks that are assigned to a team they are part of, otherwise, no risks will be displayed to that user.)',
                    'order' => 1
                ],
                'submit_risks' => [
                    'name' => 'Able to Submit New Risks',
                    'description' => 'This permission, as the name suggests, allows for the submission of new risks in the "Risk Management" menu. If a user has this permission, but does not have the "Able to Modify Risk" permission, they will not be able to edit risks, even if they are the original submitter.',
                    'order' => 2
                ],
                'modify_risks' => [
                    'name' => 'Able to Modify Existing Risks',
                    'description' => 'This permission allows users to save changes made to risks. No risk, mitigation, or review will be able to be modified with out it.',
                    'order' => 3
                ],
                'close_risks' => [
                    'name' => 'Able to Close Risks',
                    'description' => 'This permission grants a user the ability to close a risk.',
                    'order' => 4
                ],
                'plan_mitigations' => [
                    'name' => 'Able to Plan Mitigations',
                    'description' => 'This permission is neccessary along with the "Able to Modify Risks" permission, in order to give the user the ability to plan and save mitigations.',
                    'order' => 5
                ],
                'accept_mitigation' => [
                    'name' => 'Able to Accept Mitigations',
                    'description' => 'This permission allows a user to accept risk mitigations. This is separate from submitting mitigations as this only refers to the check box found in each risk mitigation to signify this particular mitigation has been accepted by management. This is not a core step in the risk management life cycle and serves as an additional feature for users needing to delegate responsibilities further.',
                    'order' => 6
                ],
                'review_insignificant' => [
                    'name' => 'Able to Review Insignificant Risks',
                    'description' => 'This permission, along with the "Able to Modify Risks" permission, will grant the user the ability to review risks that have a current score that would be labeled as "Insignificant" by the risk scoring system. You may change which risk scores are defined as "Insignificant" by selecting the "Configure" menu at the top, followed by "Configure Risk Formula" on the left.',
                    'order' => 7
                ],
                'review_low' => [
                    'name' => 'Able to Review Low Risks',
                    'description' => 'This permission, along with the "Able to Modify Risks" permission, will grant the user the ability to review risks that have a current score that would be labeled as "Low" by the risk scoring system. You may change which risk scores are defined as "Low" by selecting the "Configure" menu at the top, followed by "Configure Risk Formula” on the left.',
                    'order' => 8
                ],
                'review_medium' => [
                    'name' => 'Able to Review Medium Risks',
                    'description' => 'This permission, along with the "Able to Modify Risks” permission, will grant the user the ability to review risks that have a current score that would be labeled as "Medium" by the risk scoring system. You may change which risk scores are defined as "Medium" by selecting the "Configure” menu at the top, followed by "Configure Risk Formula” on the left.',
                    'order' => 9
                ],
                'review_high' => [
                    'name' => 'Able to Review High Risks',
                    'description' => 'This permission, along with the "Able to Modify Risks” permission, will grant the user the ability to review risks that have a current score that would be labeled as "High" by the risk scoring system. You may change which risk scores are defined as "High" by selecting the "Configure” menu at the top, followed by "Configure Risk Formula” on the left.',
                    'order' => 10
                ],
                'review_veryhigh' => [
                    'name' => 'Able to Review Very High Risks',
                    'description' => 'This permission, along with the "Able to Modify Risks” permission, will grant the user the ability to review risks that have a current score that would be labeled as "Very High" by the risk scoring system. You may change which risk scores are defined as "Very High" by selecting the "Configure” menu at the top, followed by "Configure Risk Formula” on the left.',
                    'order' => 11
                ],
                'comment_risk_management' => [
                    'name' => 'Able to Comment Risk Management',
                    'description' => 'This permission allows a user to add comments to risks they can otherwise already access.',
                    'order' => 12
                ],
                'add_projects' => [
                    'name' => 'Able to Add Projects',
                    'description' => 'This permission allows a user to create new Projects in the "Risk Management" menu at the top, followed by "Plan Projects" menu on the left.',
                    'order' => 13
                ],
                'delete_projects' => [
                    'name' => 'Able to Delete Projects',
                    'description' => 'This permission alows a user to delete existing projects from the "Risk Management" menu at the to, followed by "Plan Projects" menu on the left.',
                    'order' => 14
                ],
                'manage_projects' => [
                    'name' => 'Able to Manage Projects',
                    'description' => 'This permission alows a user to modfiy/manage existing projects from the "Risk Management" menu at the to, followed by "Plan Projects" menu on the left.',
                    'order' => 15
                ]
            ]
        ],
        'compliance' => [
            'name' => 'Compliance',
            'description' => '',
            'order' => 3,
            'permissions' => [
                'compliance' => [
                    'name' => 'Allow Access to "Compliance" Menu',
                    'description' => 'This permission will allow users to see and access the "Compliance" menu at the top.',
                    'order' => 1
                ],
                'comment_compliance' => [
                    'name' => 'Able to Comment Compliance',
                    'description' => 'This permission allows a user to add comments to control audits they can otherwise already access.',
                    'order' => 2
                ],
                'define_tests' => [
                    'name' => 'Able to Define Tests',
                    'description' => 'This permission allows a user to define/create tests in the "Compliance" menu at the top, followed by "Define Tests" on the left.',
                    'order' => 3
                ],
                'edit_tests' => [
                    'name' => 'Able to Edit Tests',
                    'description' => 'This permission allows a user to edit/modify tests in the "Compliance" menu at the top, followed by "Define Tests" on the left.',
                    'order' => 4
                ],
                'delete_tests' => [
                    'name' => 'Able to Delete Tests',
                    'description' => 'This permission allows a user to delete tests in the "Compliance" menu at the top, followed by "Define Tests" on the left.',
                    'order' => 5
                ],
                'initiate_audits' => [
                    'name' => 'Able to Initiate Audits',
                    'description' => 'This permission allows a user to iniate an audit of tests, controls, and/or frameworks in the "Compliance" menu at the top followed by "Initiate Audits" on the left.',
                    'order' => 6
                ],
                'modify_audits' => [
                    'name' => 'Able to Modify Audits',
                    'description' => 'This permission allows a user to modify audits of tests, controls, and/or frameworks in the "Compliance" menu at the top followed by "Active Audits" on the left.',
                    'order' => 7
                ],
                'reopen_audits' => [
                    'name' => 'Able to Reopen Audits',
                    'description' => 'This permission allows a user to reopen audits of tests, controls, and/or frameworks in the "Compliance" menu at the top followed by "Past Audits" on the left.',
                    'order' => 8
                ],
                'delete_audits' => [
                    'name' => 'Able to Delete Audits',
                    'description' => 'This permission allows a user to delete audits of tests, controls, and/or frameworks in the "Compliance" menu at the top followed by "Past Audits" on the left.',
                    'order' => 9
                ]
            ]
        ],
        'asset_management' => [
            'name' => 'Asset Management',
            'description' => '',
            'order' => 4,
            'permissions' => [
                'asset' => [
                    'name' => 'Allow Access to "Asset Management" Menu',
                    'description' => 'This permission allows a user to create, modify, and delete assets. This permission will grant the user full control in the Asset Management Menu.',
                    'order' => 1
                ]
            ]
        ],
        'assessments' => [
            'name' => 'Assessments',
            'description' => '',
            'order' => 5,
            'permissions' => [
                'assessments' => [
                    'name' => 'Allow Access to "Assessments" Menu',
                    'description' => 'This permission will allow the user access to the "Assessments" menu. If SimpleRisk has the "Risk Assessment Extra" enabled the user will gain access to this as well with all the permssions to make, change, and send assessments.',
                    'order' => 1
                ]
            ]
        ]
    ];

    $stmt = $db->prepare("DROP TABLE IF EXISTS `permissions`, `permission_to_user`, `permission_groups`, `permission_to_permission_group`;");
    $stmt->execute();

    if (!table_exists('permissions')) {
        echo "Creating `permissions` table.<br />\n";
        $stmt = $db->prepare("
            CREATE TABLE IF NOT EXISTS `permissions` (
                `id` int(11) NOT NULL AUTO_INCREMENT,
                `key` varchar(100) NOT NULL UNIQUE,
                `name` varchar(200) NOT NULL,
                `description` blob NOT NULL,
                `order` int NOT NULL,
                PRIMARY KEY(`id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8;
        ");
        $stmt->execute();
    }
    if (!table_exists('permission_to_user')) {
        echo "Creating `permission_to_user` table.<br />\n";
        $stmt = $db->prepare("
            CREATE TABLE IF NOT EXISTS `permission_to_user` (
                `permission_id` int(11) NOT NULL ,
                `user_id` int(11) NOT NULL,
                PRIMARY KEY(`permission_id`, `user_id`),
                INDEX(`user_id`, `permission_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8;
        ");
        $stmt->execute();
    }
    
    if (!table_exists('permission_groups')) {
        echo "Creating `permission_groups` table.<br />\n";
        $stmt = $db->prepare("
            CREATE TABLE IF NOT EXISTS `permission_groups` (
                `id` int(11) NOT NULL AUTO_INCREMENT,
                `name` varchar(200) NOT NULL UNIQUE,
                `description` blob NOT NULL,
                `order` int NOT NULL,
                PRIMARY KEY(`id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8;
        ");
        $stmt->execute();
    }
    
    if (!table_exists('permission_to_permission_group')) {
        echo "Creating `permission_to_permission_group` table.<br />\n";
        $stmt = $db->prepare("
            CREATE TABLE IF NOT EXISTS `permission_to_permission_group` (
                `permission_id` int(11) NOT NULL,
                `permission_group_id` int(11) NOT NULL,
                PRIMARY KEY(`permission_id`, `permission_group_id`),
                INDEX(`permission_group_id`, `permission_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8;
        ");
        $stmt->execute();
    }

    // Doing the user permission migration. Checking for the 'assessments' permission here, but could've chosen
    // any other as they're dropped in the same query
    if (field_exists_in_table('assessments', 'user')) {
        
        echo "Populating `permissions` and `permission_groups` tables.<br />\n";
        $possible_permissions = [];
        foreach ($permission_groups_and_permissions as $_ => $group) {
            $group_name = $group['name'];
            $group_description = $group['description'];
            $group_order = $group['order'];
            $permissions = $group['permissions'];
            
            // Creating the permission group
            $stmt = $db->prepare("INSERT IGNORE INTO `permission_groups` (`name`, `description`, `order`) VALUES (:name, :description, :order);");
            $stmt->bindParam(":name", $group_name, PDO::PARAM_STR);
            $stmt->bindParam(":description", $group_description, PDO::PARAM_STR);
            $stmt->bindParam(":order", $group_order, PDO::PARAM_INT);
            $stmt->execute();
            
            // Getting the permission group id
            $group_id = $db->lastInsertId();
            
            foreach ($permissions as $key => $permission) {
                $permission_name = $permission['name'];
                $permission_description = $permission['description'];
                $permission_order = $permission['order'];
                
                // Creating the permission
                $stmt = $db->prepare("INSERT IGNORE INTO `permissions` (`key`, `name`, `description`, `order`) VALUES (:key, :name, :description, :order);");
                $stmt->bindParam(":key", $key, PDO::PARAM_STR);
                $stmt->bindParam(":name", $permission_name, PDO::PARAM_STR);
                $stmt->bindParam(":description", $permission_description, PDO::PARAM_STR);
                $stmt->bindParam(":order", $permission_order, PDO::PARAM_INT);
                $stmt->execute();
                
                // Getting the permission id
                $permission_id = $db->lastInsertId();
                
                $possible_permissions[] = $key;
                
                // Adding the permission to the group
                $stmt = $db->prepare("INSERT IGNORE INTO `permission_to_permission_group` (`permission_id`, `permission_group_id`) VALUES (:permission_id, :permission_group_id);");
                $stmt->bindParam(":permission_id", $permission_id);
                $stmt->bindParam(":permission_group_id", $group_id);
                $stmt->execute();
            }
        }
        
        echo "Starting the migration of the user permissions.<br />\n";
        echo "Getting users' current permissions.<br />\n";
        $permission_selects = [];
        // Building the selects that'll return the users and their permissions in a 'joinable' way
        foreach ($possible_permissions as $permission) {
            $permission_selects[] = "SELECT value, '$permission' AS name FROM `user` WHERE `$permission` = 1 OR `admin` = 1";
        }
        $permissions_from_part = implode(" UNION ALL ", $permission_selects);

        // The query joins the above built union query's results with the `permissions` table, this way being able to
        // return not the permission keys(which we'd have to process later), but the actual permission ids from the `permissions` table
        $stmt = $db->prepare("
            SELECT
                `u`.`value` AS value,
                `p`.`id`
            FROM
                `user` u
                LEFT JOIN ($permissions_from_part) perms ON `u`.`value` = `perms`.`value`
                INNER JOIN `permissions` p on `p`.`key` = `perms`.`name`
        ");
        $stmt->execute();
        $permissions_of_users = $stmt->fetchAll(PDO::FETCH_COLUMN | PDO::FETCH_GROUP);

        echo "Populating `permission_to_user` table.<br />\n";
        foreach($permissions_of_users as $user_id => $permissions) {
            // We can safely do that as both the user id and the keys of the permissions are coming from a safe source
            // user id is an INT from the db and the permission keys are coming from the array structure of $permission_groups_and_permissions
            $stmt = $db->prepare("INSERT INTO `permission_to_user` (`permission_id`, `user_id`) SELECT `id`, {$user_id} FROM `permissions` WHERE `id` IN (" . implode(",", $permissions) . ");");
            $stmt->execute();
        }
        
        echo "Dropping permission columns of the `user` table.<br />\n";
        $column_drop_parts = [];
        foreach ($possible_permissions as $permission) {
            $column_drop_parts[] = "DROP `{$permission}`";
        }
        
        $stmt = $db->prepare("ALTER TABLE `user` " . implode(',', $column_drop_parts) . ";");
        $stmt->execute();
        echo "Finished the migration of the user permissions.<br />\n";
    }
    
    // If the `admin` column doesn't exist in the `user_business_roles` table yet.
    if (!field_exists_in_table('admin', 'user_business_roles')) {

        echo "Adding the `admin` column to the `user_business_roles` table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `user_business_roles` ADD `admin` tinyint(1) NOT NULL DEFAULT 0;");
        $stmt->execute();

        // Populate the `admin` column
        // It's admin if the id is 1 or it has the 'admin' responsibility associated in the `role_responsibilities` table
        echo "Populating the `admin` column of the `user_business_roles` table.<br />\n";
        $stmt = $db->prepare("
            UPDATE
                `user_business_roles` r
                INNER JOIN `role_responsibilities` rr ON `rr`.`role_id` = `r`.`value`
            SET
                `r`.`admin` = 1
            WHERE
                `rr`.`responsibility_name`='admin' OR `r`.`value` = 1;");
        $stmt->execute();
    }

    // If the `default` column doesn't exist in the `user_business_roles` table yet.
    if (!field_exists_in_table('default', 'user_business_roles')) {

        echo "Adding the `default` column to the `user_business_roles` table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `user_business_roles` ADD `default` tinyint(1) UNIQUE DEFAULT NULL;");
        $stmt->execute();
        
        $default_user_role = get_setting("default_user_role");
        
        if ($default_user_role) {
            echo "Setting the default role in the `user_business_roles` table.<br />\n";
            set_default_role($default_user_role);
            
            echo "Removing the 'default_user_role' setting from the `settings` table.<br />\n";
            $stmt = $db->prepare("DELETE FROM `settings` WHERE `name` = 'default_user_role';");
            $stmt->execute();
        } else {
            echo "There's no default role to set.<br />\n";
        }
    }
    
    // If the `responsibility_name` column exists in the `role_responsibilities` table then migrate the data
    if (field_exists_in_table('responsibility_name', 'role_responsibilities')) {
        
        echo "Starting migration of the roles.<br />\n";
        
        // Clean up every junction entries that aren't tied to a role
        echo "Cleaning up leftover entries from the `role_responsibilities` table.<br />\n";
        $stmt = $db->prepare("
            DELETE
                `junction`
            FROM
                `role_responsibilities` `junction`
                LEFT JOIN `business_roles` `tbl` ON `junction`.`role_id` = `tbl`.`value`
            WHERE
                `tbl`.`value` IS NULL;
        ");
        $stmt->execute();
        
        // Add the `permission_id` column
        echo "Adding the `permission_id` column to the `role_responsibilities` table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `role_responsibilities` ADD `permission_id` INT(11);");
        $stmt->execute();
        
        // Populate the `permission_id` column
        echo "Populating the `permission_id` column of the `role_responsibilities` table.<br />\n";
        $stmt = $db->prepare("
            UPDATE
                `role_responsibilities` rr
                INNER JOIN `permissions` p ON `rr`.`responsibility_name` = `p`.`key`
            SET
                `rr`.`permission_id` = `p`.`id`;");
        $stmt->execute();
        
        // Delete entries where no matching permission was found
        echo "Cleaning up entries from the `role_responsibilities` table where no matching permission was found.<br />\n";
        $stmt = $db->prepare("DELETE FROM `role_responsibilities` WHERE `permission_id` IS NULL;");
        $stmt->execute();
        
        // Modify the `permission_id` column to be mandatory
        echo "Modifying the `permission_id` column of the `role_responsibilities` table to be mandatory.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `role_responsibilities` MODIFY `permission_id` INT(11) NOT NULL;");
        $stmt->execute();
        
        // Drop the `responsibility_name` column as it's not needed anymore
        echo "Modifying the `permission_id` column of the `role_responsibilities` table to be mandatory.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `role_responsibilities` DROP COLUMN `responsibility_name`;");
        $stmt->execute();
        
        // Add the indexes that are required for a junction table
        if (!index_exists_on_table('role_id', 'role_responsibilities')) {
            echo "Adding index 'role_id' to table 'role_responsibilities'.<br />\n";
            $stmt = $db->prepare("ALTER TABLE `role_responsibilities` ADD PRIMARY KEY `role_id` (`role_id`, `permission_id`);");
            $stmt->execute();
        }
        
        if (!index_exists_on_table('permission_id', 'role_responsibilities')) {
            echo "Adding index 'permission_id' to table 'role_responsibilities'.<br />\n";
            $stmt = $db->prepare("ALTER TABLE `role_responsibilities` ADD INDEX `permission_id` (`permission_id`, `role_id`);");
            $stmt->execute();
        }
        
        // Grant all permissions to admin roles as they were handled differently before
        echo "Granting all permissions to admin roles.<br />\n";
        $stmt = $db->prepare("
            INSERT IGNORE INTO
                `role_responsibilities`(`role_id`, `permission_id`)
            SELECT
                `r`.`value`,
                `p`.`id`
            FROM
                `business_roles` r, `permissions` p
            WHERE
                `r`.`admin` = 1;");
        $stmt->execute();
        
        echo "Finished migration of the roles.<br />\n";
    }

    // Fix issues related to larger PHP session ids in SUSE (and possibly other OSes)
    echo "Increasing the maximum session ID size from 32 to 128 characters.<br />\n";
    $stmt = $db->prepare("ALTER TABLE sessions CHANGE id id varchar(128) NOT NULL;");
    $stmt->execute();
    
    // Add last_updated field to framework_control_test_results table
    if (!field_exists_in_table('last_updated', 'framework_control_test_results')) {
        echo "Adding last_updated field to framework_control_test_results table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `framework_control_test_results` ADD `last_updated` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP;");
        $stmt->execute();
    }

    // Delete the PCI DSS 3.2 framework if no controls are associated with it
    echo "Deleting the PCI DSS 3.2 framework if no controls are associated with it.<br />\n";
    $stmt = $db->prepare("DELETE FROM `frameworks` WHERE name='PCI DSS 3.2' AND value NOT IN (SELECT `framework` FROM framework_control_mappings);");
    $stmt->execute();

    // Delete the Sarbanes-Oxley (SOX) framework if no controls are associated with it
    echo "Deleting the Sarbanes-Oxley (SOX) framework if no controls are associated with it.<br />\n";
    $stmt = $db->prepare("DELETE FROM `frameworks` WHERE name='Sarbanes-Oxley (SOX)' AND value NOT IN (SELECT `framework` FROM framework_control_mappings);");
    $stmt->execute();

    // Delete the HIPAA framework if no controls are associated with it
    echo "Deleting the HIPAA framework if no controls are associated with it.<br />\n";
    $stmt = $db->prepare("DELETE FROM `frameworks` WHERE name='HIPAA' AND value NOT IN (SELECT `framework` FROM framework_control_mappings);");
    $stmt->execute();

    // Delete the ISO 27001 framework if no controls are associated with it
    echo "Deleting the ISO 27001 framework if no controls are associated with it.<br />\n";
    $stmt = $db->prepare("DELETE FROM `frameworks` WHERE name='ISO 27001' AND value NOT IN (SELECT `framework` FROM framework_control_mappings);");
    $stmt->execute();

    // Change the settings table to allow MEDIUMTEXT size values to accommodate larger SAML_METADATA_XML values
    echo "Changing the settings table from TEXT to MEDIUMTEXT to allow for larger value fields.<br />\n";
    $stmt = $db->prepare("ALTER TABLE settings MODIFY value mediumtext;");
    $stmt->execute();

    // Add new group to risk grouping table
    echo "Adding new Incident Response group to risk grouping table.<br />\n";
    $stmt = $db->prepare("INSERT IGNORE INTO `risk_grouping` (`name`) VALUES
	('Incident Response');");
    $stmt->execute();

    // Get the id of the Incident Response group
    $incident_response_group_id = $db->lastInsertId();

    // Add new rows to risk catalog table
    echo "Add new rows to risk catalog table.<br />\n";
    $stmt = $db->prepare("INSERT IGNORE INTO `risk_catalog` (`number`, `grouping`, `name`, `description`, `function`, `order`) VALUES
        ('R-IR-1', :incident_response_group_id, 'Inability to investigate / prosecute incidents', 'Response actions either corrupt evidence or impede the ability to prosecute incidents.', 4, 1),
	('R-IR-2', :incident_response_group_id, 'Improper response to incidents', 'Response actions fail to act appropriately in a timely manner to properly address the incident.', 4, 2),
	('R-IR-3', :incident_response_group_id, 'Ineffective remediation actions', 'There is no oversight to ensure remediation actions are correct and/or effective.', 2, 3),
	('R-IR-4', :incident_response_group_id, 'Expense associated with managing a loss event', 'There are financial repercussions from responding to an incident or loss.', 4, 4);
    ");
    $stmt->bindParam(":incident_response_group_id", $incident_response_group_id, PDO::PARAM_INT);
    $stmt->execute();

    // To make sure page loads won't fail after the upgrade
    // as this session variable is not set by the previous version of the login logic
    $_SESSION['latest_version_app'] = latest_version('app');

    // Update the database version
    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";
}

/***************************************
 * FUNCTION: UPGRADE FROM 20201005-001 *
 ***************************************/
function upgrade_from_20201005001($db)
{
    // Database version to upgrade
    $version_to_upgrade = '20201005-001';

    // Database version upgrading to
    $version_upgrading_to = '20201106-001';

    echo "Beginning SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";

    // To make sure page loads won't fail after the upgrade
    // as this session variable is not set by the previous version of the login logic
    $_SESSION['latest_version_app'] = latest_version('app');

    // Update the database version
    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";
}

/***************************************
 * FUNCTION: UPGRADE FROM 20201106-001 *
 ***************************************/
function upgrade_from_20201106001($db)
{
    // Database version to upgrade
    $version_to_upgrade = '20201106-001';

    // Database version upgrading to
    $version_upgrading_to = '20201123-001';

    echo "Beginning SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";

    // Removing the unneeded setting for Session Renegotiation Period
    echo "Removing the unneeded setting for Session Renegotiation Period<br />\n";
    delete_setting('session_renegotiation_period');

    // Adding default setting for Session Absolute Timeout
    if (!get_setting('session_absolute_timeout')) {
        echo "Adding default setting for Session Absolute Timeout<br />\n";
        add_setting("session_absolute_timeout", 28800);
    }

    if (table_exists('files')) {
        // Increase the file type field to 128 in files table.
        echo "Increase the file type field to 128 in files table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `files` CHANGE `type` `type` VARCHAR(128);");
        $stmt->execute();
    }

    if (table_exists('compliance_files')) {
        // Increase the file type field to 128 in compliance_files table.
        echo "Increase the file type field to 128 in compliance_files table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `compliance_files` CHANGE `type` `type` VARCHAR(128);");
        $stmt->execute();
    }

    // To make sure page loads won't fail after the upgrade
    // as this session variable is not set by the previous version of the login logic
    $_SESSION['latest_version_app'] = latest_version('app');

    // Update the database version
    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";
}

/***************************************
 * FUNCTION: UPGRADE FROM 20201123-001 *
 ***************************************/
function upgrade_from_20201123001($db)
{
    // Database version to upgrade
    $version_to_upgrade = '20201123-001';
    
    // Database version upgrading to
    $version_upgrading_to = '20210121-001';
    
    echo "Beginning SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";
    
    // Add new language translations
    echo "Adding new language translations.<br />\n";
    $stmt = $db->prepare("INSERT IGNORE INTO `languages` (name, full) VALUES ('si', 'Sinhala');");
    $stmt->execute();
    
    // Updating the length of the `tags` table's `type` column
    echo "Updating the length of the `tags` table's `type` column to 40 characters.<br />\n";
    $stmt = $db->prepare("ALTER TABLE `tags_taggees` CHANGE `type` `type` VARCHAR(40);");
    $stmt->execute();
    
    // To make sure page loads won't fail after the upgrade
    // as this session variable is not set by the previous version of the login logic
    $_SESSION['latest_version_app'] = latest_version('app');

    // Update the database version
    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";
}

/***************************************
 * FUNCTION: UPGRADE FROM 20210121-001 *
 ***************************************/
function upgrade_from_20210121001($db)
{
    // Database version to upgrade
    $version_to_upgrade = '20210121-001';
    
    // Database version upgrading to
    $version_upgrading_to = '20210305-001';
    
    echo "Beginning SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";
    
    // Add control_maturity field to framework_controls table
    if (!field_exists_in_table('control_maturity', 'framework_controls')) {
        echo "Adding control_maturity field to framework_controls table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `framework_controls` ADD `control_maturity` INT NOT NULL DEFAULT '0' AFTER `control_number`;");
        $stmt->execute();
    }

    // Add desired_maturity field to framework_controls table
    if (!field_exists_in_table('desired_maturity', 'framework_controls')) {
      echo "Adding desired_maturity field to framework_controls table.<br />\n";
      $stmt = $db->prepare("ALTER TABLE `framework_controls` ADD `desired_maturity` INT NOT NULL DEFAULT '0' AFTER `control_maturity`;");
      $stmt->execute();
    }

    // Creating a control_maturity table.
    echo "Creating a control_maturity table.<br />\n";
    $stmt = $db->prepare("
        CREATE TABLE IF NOT EXISTS `control_maturity` (
          `value` INT NOT NULL PRIMARY KEY,
          `name` MEDIUMTEXT NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8;
    ");
    $stmt->execute();

    // Add the control maturity level to control_maturity table
    echo "Adding the control maturity level to control_maturity table.<br />\n";
    $stmt = $db->prepare("INSERT IGNORE INTO `control_maturity` (`value`, `name`) VALUES (0, 'Not Performed'),(1, 'Performed'), (2, 'Documented'), (3, 'Managed'), (4, 'Reviewed'),(5, 'Optimizing');");
    $stmt->execute();

    // Update framework_controls to be able to allow for longer short_name
    echo "Updating the framework_controls to be able to allow for longer short_name.<br />\n";
    $stmt = $db->prepare("ALTER TABLE `framework_controls` MODIFY `short_name` VARCHAR(1000)");
    $stmt->execute();

    // Add a last review date field to documents table
    if (!field_exists_in_table('last_review_date', 'documents')) {
        echo "Add `last_review_date` field to the `documents` table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `documents` ADD `last_review_date` date AFTER `creation_date`;");
        $stmt->execute();
    }

    // Add a team_ids field to documents table.
    if (!field_exists_in_table('team_ids', 'documents')) {
        echo "Adding `team_ids` field to `documents` table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `documents` ADD `team_ids` VARCHAR(500) NOT NULL;");
        $stmt->execute();
    }

    // Update complianceforge risk catalog
    if (table_exists('risk_catalog'))
    {
        echo "Updating the risk catalog values to match with ComplianceForge.<br />\n";
        // R-BC-3 => R-IR-2
        $stmt = $db->prepare("UPDATE `risks` r LEFT JOIN `risk_catalog` rc ON r.risk_catalog_mapping = rc.id JOIN (SELECT id FROM `risk_catalog` WHERE number = 'R-IR-2') rcm SET r.risk_catalog_mapping = rcm.id WHERE rc.number = 'R-BC-3';");
        $stmt->execute();
        $stmt = $db->prepare("DELETE FROM `risk_catalog` WHERE number = 'R-BC-3';");
        $stmt->execute();
        // R-BC-4 => R-IR-1
        $stmt = $db->prepare("UPDATE `risks` r LEFT JOIN `risk_catalog` rc ON r.risk_catalog_mapping = rc.id JOIN (SELECT id FROM `risk_catalog` WHERE number = 'R-IR-1') rcm SET r.risk_catalog_mapping = rcm.id WHERE rc.number = 'R-BC-4';");
        $stmt->execute();
        $stmt = $db->prepare("DELETE FROM `risk_catalog` WHERE number = 'R-BC-4';");
        $stmt->execute();
        // R-BC-5 => R-IR-4
        $stmt = $db->prepare("UPDATE `risks` r LEFT JOIN `risk_catalog` rc ON r.risk_catalog_mapping = rc.id JOIN (SELECT id FROM `risk_catalog` WHERE number = 'R-IR-4') rcm SET r.risk_catalog_mapping = rcm.id WHERE rc.number = 'R-BC-5';");
        $stmt->execute();
        $stmt = $db->prepare("DELETE FROM `risk_catalog` WHERE number = 'R-BC-5';");
        $stmt->execute();
        // R-GV-2 => R-IR-3
        $stmt = $db->prepare("UPDATE `risks` r LEFT JOIN `risk_catalog` rc ON r.risk_catalog_mapping = rc.id JOIN (SELECT id FROM `risk_catalog` WHERE number = 'R-IR-3') rcm SET r.risk_catalog_mapping = rcm.id WHERE rc.number = 'R-GV-2';");
        $stmt->execute();
        $stmt = $db->prepare("DELETE FROM `risk_catalog` WHERE number = 'R-GV-2';");
        $stmt->execute();
        $stmt = $db->prepare("UPDATE `risk_catalog` SET description = 'There is a failure to implement least privileges.' WHERE number = 'R-AC-2';");
        $stmt->execute();
        $stmt = $db->prepare("UPDATE `risk_catalog` SET description = 'Access to privileged functions is inadequate or cannot be controlled.' WHERE number = 'R-AC-3';");
        $stmt->execute();
        $stmt = $db->prepare("UPDATE `risk_catalog` SET description = 'Access is granted to unauthorized individuals, groups or services.' WHERE number = 'R-AC-4';");
        $stmt->execute();
        $stmt = $db->prepare("UPDATE `risk_catalog` SET description = 'Asset(s) is/are lost, damaged or stolen.' WHERE number = 'R-AM-1';");
        $stmt->execute();
        $stmt = $db->prepare("UPDATE `risk_catalog` SET description = 'Unauthorized changes corrupt the integrity of the system / application / service.' WHERE number = 'R-AM-2';");
        $stmt->execute();
        $stmt = $db->prepare("UPDATE `risk_catalog` SET description = 'There is increased latency or a service outage that negatively impacts business operations.' WHERE number = 'R-BC-1';");
        $stmt->execute();
        $stmt = $db->prepare("UPDATE `risk_catalog` SET number = 'R-BC-3', description = 'User productivity is negatively affected by the incident.' WHERE number = 'R-BC-6';");
        $stmt->execute();
        $stmt = $db->prepare("UPDATE `risk_catalog` JOIN (SELECT value FROM `risk_grouping` WHERE name = 'Business Continuity') risk_grouping SET `grouping` = risk_grouping.value, number = 'R-BC-4', name = 'Information loss / corruption or system compromise due to technical attack', description = 'Malware, phishing, hacking or other technical attacks compromise data, systems, applications or services.' WHERE number = 'R-EX-8';");
        $stmt->execute();
        $stmt = $db->prepare("UPDATE `risk_catalog` JOIN (SELECT value FROM `risk_grouping` WHERE name = 'Business Continuity') risk_grouping SET `grouping` = risk_grouping.value, number = 'R-BC-5', name = 'Information loss / corruption or system compromise due to non‐technical attack ', description = 'Social engineering, sabotage or other non-technical attack compromises data, systems, applications or services.' WHERE number = 'R-EX-9';");
        $stmt->execute();
        $stmt = $db->prepare("UPDATE `risk_catalog` SET description = 'Legal and/or financial damages result from statutory / regulatory / contractual non-compliance.' WHERE number = 'R-EX-5';");
        $stmt->execute();
        $stmt = $db->prepare("UPDATE `risk_catalog` SET description = 'Umitigated technical vulnerabilities exist without compensating controls or other mitigation actions.' WHERE number = 'R-EX-6';");
        $stmt->execute();
        $stmt = $db->prepare("UPDATE `risk_catalog` SET description = 'System / application / service is compromised affects its confidentiality, integrity,  availability and/or safety.' WHERE number = 'R-EX-7';");
        $stmt->execute();
        $stmt = $db->prepare("UPDATE `risk_catalog` SET name = 'Inability to support business processes', description = 'Implemented security /privacy practices are insufficient to support the organization\'s secure technologies & processes requirements.', `order` = 1 WHERE number = 'R-GV-1';");
        $stmt->execute();
        $stmt = $db->prepare("UPDATE `risk_catalog` SET number = 'R-GV-2', name = 'Incorrect controls scoping', description = 'There is incorrect or inadequate controls scoping, which leads to a potential gap or lapse in security / privacy controls coverage.', `order` = 2 WHERE number = 'R-GV-6';");
        $stmt->execute();
        $stmt = $db->prepare("UPDATE `risk_catalog` SET number = 'TMP', name = 'Lack of roles & responsibilities', description = 'Documented security / privacy roles & responsibilities do not exist or are inadequate.' 
WHERE number = 'R-GV-5';");
        $stmt->execute();
        $stmt = $db->prepare("UPDATE `risk_catalog` SET number = 'R-GV-5', name = 'Inadequate third-party practices', description = 'Third-party practices do not exist or are inadequate. Procedures fail to meet \"reasonable practices\" expected by industry standards.', `order` = 5 WHERE number = 'R-GV-4';");
        $stmt->execute();
        $stmt = $db->prepare("UPDATE `risk_catalog` SET number = 'R-GV-4', name = 'Inadequate internal practices ', description = 'Internal practices do not exist or are inadequate. Procedures fail to meet \"reasonable practices\" expected by industry standards.', `order` = 4 WHERE number = 'R-GV-3';");
        $stmt->execute();
        $stmt = $db->prepare("UPDATE `risk_catalog` SET number = 'R-GV-3', `order` = 3 WHERE number = 'TMP';");
        $stmt->execute();
        $stmt = $db->prepare("UPDATE `risk_catalog` SET number = 'R-GV-8', name = 'Illegal content or abusive action', description = 'There is abusive content / harmful speech / threats of violence / illegal content that negatively affect business operations.', `order` = 8 WHERE number = 'R-GV-7';");
        $stmt->execute();
        $stmt = $db->prepare("UPDATE `risk_catalog` JOIN (SELECT value FROM `risk_grouping` WHERE name = 'Governance') risk_grouping SET `grouping` = risk_grouping.value, number = 'R-GV-6', name = 'Lack of oversight of internal controls', `order` = 6 WHERE number = 'R-SA-3';");
        $stmt->execute();
        $stmt = $db->prepare("UPDATE `risk_catalog` JOIN (SELECT value FROM `risk_grouping` WHERE name = 'Governance') risk_grouping SET `grouping` = risk_grouping.value, number = 'R-GV-7', name = 'Lack of oversight of third-party controls', `order` = 7 WHERE number = 'R-SA-4';");
        $stmt->execute();
    }

    // If the threat grouping table does not exist
    if (!table_exists('threat_grouping'))
    {
        // Add a table for threat grouping
        echo "Adding a table for threat grouping.<br />\n";
        $stmt = $db->prepare("CREATE TABLE IF NOT EXISTS `threat_grouping` (`value` int(11) NOT NULL AUTO_INCREMENT, `name` varchar(50) NOT NULL, PRIMARY KEY (`value`)) ENGINE=InnoDB DEFAULT CHARSET=utf8;");
        $stmt->execute();

        // Add new group to threat grouping table
        echo "Add new group to threat grouping table.<br />\n";
        $stmt = $db->prepare("INSERT IGNORE INTO `threat_grouping` (`value`, `name`) VALUES
            (1, 'Natural Threat'),
            (2, 'Man-Made Threat');");
        $stmt->execute();
    }

    // If the threat catalog table does not exist
    if (!table_exists('threat_catalog'))
    {
        // Add a table for threat catalog
        echo "Adding a table for threat catalog.<br />\n";
        $stmt = $db->prepare("CREATE TABLE IF NOT EXISTS `threat_catalog` ( `id` int(11) NOT NULL AUTO_INCREMENT, `number` varchar(20) NOT NULL, `grouping` int(11) NOT NULL, `name` varchar(1000) NOT NULL, `description` text NOT NULL, `order` int(11) NOT NULL, PRIMARY KEY (`id`)) ENGINE=InnoDB DEFAULT CHARSET=utf8;");
        $stmt->execute();

        // Add new rows to threat catalog table
        echo "Add new rows to threat catalog table.<br />\n";
        $stmt = $db->prepare("INSERT IGNORE INTO `threat_catalog` (`id`, `number`, `grouping`, `name`, `description`, `order`) VALUES
            (1, 'NT-1', 1, 'Drought & Water Shortage', 'Regardless of geographic location, periods of reduced rainfall are expected. For non-agricultural industries, drought may not be impactful to operations until it reaches the extent of water rationing.', 1),
            (2, 'NT-2', 1, 'Earthquakes', 'Earthquakes are sudden rolling or shaking events caused by movement under the earth’s surface. Although earthquakes usually last less than one minute, the scope of devastation can be widespread and have long-lasting impact.', 2),
            (3, 'NT-3', 1, 'Fire & Wildfires', 'Regardless of geographic location or even building material, fire is a concern for every business. When thinking of a fire in a building, envision a total loss to all technology hardware, including backup tapes, and all paper files being consumed in the fire.', 3),
            (4, 'NT-4', 1, 'Floods', 'Flooding is the most common of natural hazards and requires an understanding of the local environment, including floodplains and the frequency of flooding events. Location of critical technologies should be considered (e.g., server room is in the basement or first floor of the facility).', 4),
            (5, 'NT-5', 1, 'Hurricanes & Tropical Storms', 'Hurricanes and tropical storms are among the most powerful natural disasters because of their size and destructive potential. In addition to high winds, regional flooding and infrastructure damage should be considered when assessing hurricanes and tropical storms.', 5),
            (6, 'NT-6', 1, 'Landslides & Debris Flow', 'Landslides occur throughout the world and can be caused by a variety of factors including earthquakes, storms, volcanic eruptions, fire, and by human modification of land. Landslides can occur quickly, often with little notice. Location of critical technologies should be considered (e.g., server room is in the basement or first floor of the facility).', 6),
            (7, 'NT-7', 1, 'Pandemic (Disease) Outbreaks', 'Due to the wide variety of possible scenarios, consideration should be given both to the magnitude of what can reasonably happen during a pandemic outbreak (e.g., COVID-19, Influenza, SARS, Ebola, etc.) and what actions the business can be taken to help lessen the impact of a  pandemic on operations.', 7),
            (8, 'NT-8', 1, 'Severe Weather', 'Severe weather is a broad category of meteorological events that include events that range from damaging winds to hail.', 8),
            (9, 'NT-9', 1, 'Space Weather', 'Space weather includes natural events in space that can affect the near-earth environment and satellites. Most commonly, this is associated with solar flares from the Sun, so an understanding of how solar flares may impact the business is of critical importance in assessing this threat.', 9),
            (10, 'NT-10', 1, 'Thunderstorms & Lightning', 'Thunderstorms are most prevalent in the spring and summer months and generally occur during the afternoon and evening hours, but they can occur year-round and at all hours. Many hazardous weather events are associated with thunderstorms. Under the right conditions, rainfall from thunderstorms causes flash flooding and lightning is responsible for equipment damage, fires and fatalities.', 10),
            (11, 'NT-11', 1, 'Tornadoes', 'Tornadoes occur in many parts of the world, including the US, Australia, Europe, Africa, Asia, and South America. Tornadoes can happen at any time of year and occur at any time of day or night, but most tornadoes occur between 4–9 p.m. Tornadoes (with winds up to about 300 mph) can destroy all but the best-built man-made structures.', 11),
            (12, 'NT-12', 1, 'Tsunamis', 'All tsunamis are potentially dangerous, even though they may not damage every coastline they strike. A tsunami can strike anywhere along most of the US coastline. The most destructive tsunamis have occurred along the coasts of California, Oregon, Washington, Alaska and Hawaii.', 12),
            (13, 'NT-13', 1, 'Volcanoes', 'While volcanoes are geographically fixed objects, volcanic fallout can have significant downwind impacts for thousands of miles. Far outside of the blast zone, volcanoes can significantly damage or degrade transportation systems and also cause electrical grids to fail.', 13),
            (14, 'NT-14', 1, 'Winter Storms & Extreme Cold', 'Winter storms is a broad category of meteorological events that include events that range from ice storms, to heavy snowfall, to unseasonably (e.g., record breaking) cold temperatures. Winter storms can significantly impact business operations and transportation systems over a wide geographic region.', 14),
            (15, 'MT-1', 2, 'Civil or Political Unrest', 'Civil or political unrest can be singular or wide-spread events that can be unexpected and unpredictable. These events can occur anywhere, at any time.', 15),
            (16, 'MT-2', 2, 'Hacking & Other Cybersecurity Crimes', 'Unlike physical threats that prompt immediate action (e.g., \"stop, drop, and roll\" in the event of a fire), cyber incidents are often difficult to identify as the incident is occurring. Detection generally occurs after the incident has occurred, with the exception of \"denial of service\" attacks. The spectrum of cybersecurity risks is limitless and threats can have wide-ranging effects on the individual, organizational, geographic, and national levels.', 16),
            (17, 'MT-3', 2, 'Hazardous Materials Emergencies', 'Hazardous materials emergencies are focused on accidental disasters that occur in industrialized nations. These incidents can range from industrial chemical spills to groundwater contamination.', 17),
            (18, 'MT-4', 2, 'Nuclear, Biological and Chemical (NBC) Weapons', 'The use of NBC weapons are in the possible arsenals of international terrorists and it must be a consideration. Terrorist use of a “dirty bomb” — is considered far more likely than use of a traditional nuclear explosive device. This may be a combination a conventional explosive device with radioactive / chemical / biological material and be designed to scatter lethal and sub-lethal amounts of material over a wide area.', 18),
            (19, 'MT-5', 2, 'Physical Crime', 'Physical crime includes \"traditional\" crimes of opportunity. These incidents can range from theft, to vandalism, riots, looting, arson and other forms of criminal activities.', 19),
            (20, 'MT-6', 2, 'Terrorism & Armed Attacks', 'Armed attacks, regardless of the motivation of the attacker, can impact a businesses. Scenarios can range from single actors (e.g., \"disgruntled\" employee) all the way to a coordinated terrorist attack by multiple assailants. These incidents can range from the use of blade weapons (e.g., knives), blunt objects (e.g., clubs), to firearms and explosives.', 20),
            (21, 'MT-7', 2, 'Utility Service Disruption', 'Utility service disruptions are focused on the sustained loss of electricity, Internet, natural gas, water, and/or sanitation services. These incidents can have a variety of causes but  directly impact the fulfillment of utility services that your business needs to operate.', 21);
        ");
        $stmt->execute();
    }

    // Set default custom_display_settings value to user table.
    if (!field_exists_in_table('custom_display_settings', 'user')) {
        echo "Set default custom_display_settings value to user table.<br />\n";
        $custom_display_settings = json_encode(array(
            'id',
            'subject',
            'calculated_risk',
            'submission_date',
            'mitigation_planned',
            'management_review'
        ));
        $stmt = $db->prepare("UPDATE user SET custom_display_settings=:custom_display_settings WHERE custom_display_settings=''");
        $stmt->bindParam(":custom_display_settings", $custom_display_settings, PDO::PARAM_STR, 1000);
        $stmt->execute();
    }

    // To make sure page loads won't fail after the upgrade
    // as this session variable is not set by the previous version of the login logic
    $_SESSION['latest_version_app'] = latest_version('app');

    // Update the database version
    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";
}

/***************************************
 * FUNCTION: UPGRADE FROM 20210305-001 *
 ***************************************/
function upgrade_from_20210305001($db)
{
    // Database version to upgrade
    $version_to_upgrade = '20210305-001';

    // Database version upgrading to
    $version_upgrading_to = '20210625-001';

    echo "Beginning SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";

    // Add contributing_risks_likelihood table
    if (!table_exists('contributing_risks_likelihood')) {

        echo "Adding a table for contributing risks likelihood.<br />\n";
        $stmt = $db->prepare("CREATE TABLE IF NOT EXISTS `contributing_risks_likelihood` (`id` int(11) NOT NULL AUTO_INCREMENT, `value` int(11) NOT NULL, `name` varchar(100) NOT NULL, PRIMARY KEY (`id`)) ENGINE=InnoDB DEFAULT CHARSET=utf8;");
        $stmt->execute();

        echo "Adding current levels from the existing Classic Risk Likelihood to 'contributing_risks_likelihood'.<br />\n";
        $stmt = $db->prepare("SELECT * FROM `likelihood` ORDER BY `value`;");
        $stmt->execute();
        $array = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($array as $row)
        {
            $stmt = $db->prepare("INSERT INTO `contributing_risks_likelihood` (`value`, `name`) VALUES (:value, :name);");
            $stmt->bindParam(":value", $row['value']);
            $stmt->bindParam(":name", $row['name']);
            $stmt->execute();
        }
    }
    // Add contributing_risks_impact table
    if (!table_exists('contributing_risks_impact')) {

        echo "Adding a table for contributing risks impact.<br />\n";
        $stmt = $db->prepare("CREATE TABLE IF NOT EXISTS `contributing_risks_impact` (`id` int(11) NOT NULL AUTO_INCREMENT, `contributing_risks_id` int(11) NOT NULL, `value` int(11) NOT NULL, `name` varchar(100) NOT NULL, PRIMARY KEY (`id`)) ENGINE=InnoDB DEFAULT CHARSET=utf8;");
        $stmt->execute();

        echo "Adding current levels from the existing Classic Risk Impact to 'contributing_risks_impact'.<br />\n";
        $stmt = $db->prepare("SELECT * FROM `impact` ORDER BY `value`;");
        $stmt->execute();
        $impacts = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
        $stmt = $db->prepare("SELECT * FROM `contributing_risks` ORDER BY `id`;");
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($impacts as $impact)
        {
            foreach($rows as $row){
                $stmt = $db->prepare("INSERT INTO `contributing_risks_impact` (`contributing_risks_id`, `value`, `name`) VALUES (:contributing_risks_id, :value, :name);");
                $stmt->bindParam(":contributing_risks_id", $row['id']);
                $stmt->bindParam(":value", $impact['value']);
                $stmt->bindParam(":name", $impact['name']);
                $stmt->execute();
            }
        }
    }
    
    // Add default current maturity setting
    echo "Adding default current maturity setting.<br />\n";
    update_or_insert_setting("default_current_maturity", 0);

    // Add default desired maturity setting
    echo "Adding default desired maturity setting.<br />\n";
    update_or_insert_setting("default_desired_maturity", 3);

    // Add default highcharts delivery method setting
    echo "Adding default highcharts delivery method setting.<br />\n";
    update_or_insert_setting("highcharts_delivery_method", "cdn");

    // If the control_number field exists in the risks table.
    if (!field_exists_in_table('control_number', 'risks')) {
        echo "Expanding the control_number field from 20 characters to 50 characters.<br />\n";
	$stmt = $db->prepare("ALTER TABLE risks CHANGE control_number control_number varchar(50) DEFAULT NULL;");
	$stmt->execute();
    }

    // Change name for "Able to Modify Existing Risks"
    echo "Changing permission name from 'Able to Modify Existing Risks' to 'Able to Modify Existing Risk Details'.<br />\n";
    $stmt = $db->prepare("UPDATE permissions set name='Able to Modify Risk Details' WHERE `key`='modify_risks';");
    $stmt->execute();

    // Add the backups table
    if (!table_exists('backups')) {

        echo "Adding a table for tracking backups.<br />\n";
        $stmt = $db->prepare("CREATE TABLE IF NOT EXISTS `backups` (`id` int(11) NOT NULL AUTO_INCREMENT, `random_id` varchar(50) NOT NULL, `timestamp` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP, `app_zip_file_name` TEXT NOT NULL, `db_zip_file_name` TEXT NOT NULL, PRIMARY KEY (`id`)) ENGINE=InnoDB DEFAULT CHARSET=utf8;");
        $stmt->execute();
    }

    // Add a setting to track auto backup
    echo "Enabling new auto-backup feature.<br />\n";
    update_setting('backup_auto', 'true');
    $backup_path = realpath(__DIR__ . '/../../') . DIRECTORY_SEPARATOR . 'backup-simplerisk';
    update_setting('backup_path', $backup_path);
    update_setting('backup_schedule', 'daily');
    update_setting('backup_remove', '1');

    // Add template_group_id field to risk table
    if (!field_exists_in_table('template_group_id', 'risks')) {
        echo "Adding a field template_group_id to risk table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `risks` ADD `template_group_id` INT NOT NULL DEFAULT '1';");
        $stmt->execute();
    }

    // Set all teams to admistrator users
    echo "Updating all admin users to be assigned to every team.<br />\n";
    set_all_teams_to_administrators();

    // Remove unnecessary files
    echo "Removing unnecessary files.<br />\n";
    $remove_files = array(
            realpath(__DIR__ . '/../composer.json'),
            realpath(__DIR__ . '/../package.json'),
            realpath(__DIR__ . '/../config.rb'),
            realpath(__DIR__ . '/../Gemfile'),
	    realpath(__DIR__ . '/../management/plan-projects.php'),
	    realpath(__DIR__ . '/../js/min/plan-project-min.js'),
    );

    foreach ($remove_files as $file)
    {
        // If the file exists
        if (file_exists($file))
        {
            // Remove the file
            unlink($file);
        }
    }

    // To make sure page loads won't fail after the upgrade
    // as this session variable is not set by the previous version of the login logic
    $_SESSION['latest_version_app'] = latest_version('app');

    // Update the database version
    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";
}

/***************************************
 * FUNCTION: UPGRADE FROM 20210625-001 *
 ***************************************/
function upgrade_from_20210625001($db)
{
    // Database version to upgrade
    $version_to_upgrade = '20210625-001';

    // Database version upgrading to
    $version_upgrading_to = '20210630-001';

    echo "Beginning SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";

    // Remove unnecessary files
    echo "Removing unnecessary files.<br />\n";
    $remove_files = array(
	    realpath(__DIR__ . '/../includes/PHPMailer'),
    );

    foreach ($remove_files as $directory)
    {
        // If the file exists
        if (is_dir($directory))
        {
	    // Remove the directory
	    delete_dir($directory);
        }
    }

    // To make sure page loads won't fail after the upgrade
    // as this session variable is not set by the previous version of the login logic
    $_SESSION['latest_version_app'] = latest_version('app');

    // Update the database version
    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";
}

/***************************************
 * FUNCTION: UPGRADE FROM 20210630-001 *
 ***************************************/
function upgrade_from_20210630001($db)
{
    // Database version to upgrade
    $version_to_upgrade = '20210630-001';

    // Database version upgrading to
    $version_upgrading_to = '20210713-001';

    echo "Beginning SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";

    // To make sure page loads won't fail after the upgrade
    // as this session variable is not set by the previous version of the login logic
    $_SESSION['latest_version_app'] = latest_version('app');

    // Update the database version
    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";
}

/***************************************
 * FUNCTION: UPGRADE FROM 20210713-001 *
 ***************************************/
function upgrade_from_20210713001($db)
{
    // Database version to upgrade
    $version_to_upgrade = '20210713-001';

    // Database version upgrading to
    $version_upgrading_to = '20210802-001';

    echo "Beginning SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";

    // Add default jquery delivery method setting
    echo "Adding default jquery delivery method setting.<br />\n";
    update_or_insert_setting("jquery_delivery_method", "cdn");

    // Remove unnecessary files
    echo "Removing unnecessary files.<br />\n";
    $remove_files = array(
      realpath(__DIR__ . '/../js/jquery-3.3.1.min.js'),
	    realpath(__DIR__ . '/../js/jquery.min.js'),
	    realpath(__DIR__ . '/../js/jquery-ui.js'),
	    realpath(__DIR__ . '/../js/jquery-ui.min.js'),
    );

    foreach ($remove_files as $file)
    {
        // If the file exists
        if (file_exists($file))
        {
            // Remove the file
            unlink($file);
        }
    }

    // Add the document_status table
    if (!table_exists('document_status'))
    {
        echo "Adding a table for document status.<br />\n";
	      $stmt = $db->prepare("CREATE TABLE IF NOT EXISTS `document_status` (`value` int(11) NOT NULL AUTO_INCREMENT, `name` varchar(100) NOT NULL, PRIMARY KEY (`value`)) ENGINE=InnoDB DEFAULT CHARSET=utf8;");
	      $stmt->execute();

	      echo "Adding values to the document status table.<br />\n";
	      $stmt = $db->prepare("INSERT INTO `document_status` (`name`) VALUES ('Draft'), ('In Review'), ('Approved');");
	      $stmt->execute();
    }

    // Add the document_status field to the documents table
    if (!field_exists_in_table('document_status', 'documents'))
    {
        echo "Adding a document_status field to the documents table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `documents` ADD `document_status` int(11) DEFAULT 1 AFTER `status`;");
        $stmt->execute();

        echo "Copying values from status to document status.<br />\n";
        $stmt = $db->prepare("UPDATE `documents` SET document_status=2 WHERE status='InReview';");
        $stmt->execute();
        $stmt = $db->prepare("UPDATE `documents` SET document_status=3 WHERE status='Approved';");
        $stmt->execute();
    }

    // Remove the status field from the documents table
    if (field_exists_in_table('status', 'documents'))
    {
        echo "Removing the status field from the documents table<br />\n";
        $stmt = $db->prepare("ALTER TABLE `documents` DROP COLUMN `status`;");
        $stmt->execute();
    }

    // Add a associated risks field to document exceptions table
    if (!field_exists_in_table('associated_risks', 'document_exceptions')) {
        echo "Add a associated risks field to document exceptions table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `document_exceptions` ADD `associated_risks` TEXT NOT NULL;");
        $stmt->execute();
    }

    // Change a next_review field type to VARCHAR
    if (field_exists_in_table('risk_catalog_mapping', 'risks'))
    {
        echo "Change a risk_catalog_mapping field type to VARCHAR.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `risks` CHANGE `risk_catalog_mapping` `risk_catalog_mapping` VARCHAR(255) NOT NULL;");
        $stmt->execute();
    }

    // Add a threat_catalog_mapping field to risks table
    if (!field_exists_in_table('threat_catalog_mapping', 'risks')) {
        echo "Adding a threat catalog mapping field to risks table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `risks` ADD `threat_catalog_mapping` VARCHAR(255) NOT NULL AFTER `risk_catalog_mapping`;");
        $stmt->execute();
    }

    // To make sure page loads won't fail after the upgrade
    // as this session variable is not set by the previous version of the login logic
    $_SESSION['latest_version_app'] = latest_version('app');

    // Update the database version
    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";
}

/***************************************
 * FUNCTION: UPGRADE FROM 20210802-001 *
 ***************************************/
function upgrade_from_20210802001($db)
{
    // Database version to upgrade
    $version_to_upgrade = '20210802-001';

    // Database version upgrading to
    $version_upgrading_to = '20210806-001';

    echo "Beginning SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";

    // To make sure page loads won't fail after the upgrade
    // as this session variable is not set by the previous version of the login logic
    $_SESSION['latest_version_app'] = latest_version('app');

    // Update the database version
    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";
}

/***************************************
 * FUNCTION: UPGRADE FROM 20210806-001 *
 ***************************************/
function upgrade_from_20210806001($db)
{
    // Database version to upgrade
    $version_to_upgrade = '20210806-001';

    // Database version upgrading to
    $version_upgrading_to = '20210930-001';

    echo "Beginning SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";

    // Add a status field to the document_exceptions table
    if (!field_exists_in_table('status', 'document_exceptions')) {
        echo "Adding a status field to the document_exceptions table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `document_exceptions` ADD `status` INT(11) NOT NULL DEFAULT 1 AFTER `associated_risks`;");
        $stmt->execute();
    }

    // Add the document_exceptions_status table
    if (!table_exists('document_exceptions_status'))
    {
        echo "Adding a table for document exceptions status.<br />\n";
        $stmt = $db->prepare("CREATE TABLE IF NOT EXISTS `document_exceptions_status` (`value` int(11) NOT NULL AUTO_INCREMENT, `name` varchar(100) NOT NULL, PRIMARY KEY (`value`)) ENGINE=InnoDB DEFAULT CHARSET=utf8;");
        $stmt->execute();

        echo "Adding values to the document exceptions status table.<br />\n";
        $stmt = $db->prepare("INSERT INTO `document_exceptions_status` (`name`) VALUES ('Open'), ('Closed');");
        $stmt->execute();
    }

    // Add the validation_files table
    if (!table_exists('validation_files'))
    {
        echo "Adding a table for validation files.<br />\n";
        $stmt = $db->prepare("CREATE TABLE IF NOT EXISTS `validation_files` (
          `id` int(11) NOT NULL AUTO_INCREMENT,
          `mitigation_id` int(11) NOT NULL,
          `control_id` int(11) NOT NULL,
          `name` varchar(100) NOT NULL,
          `type` varchar(30) NOT NULL,
          `size` int(11) NOT NULL,
          `timestamp` timestamp NOT NULL DEFAULT current_timestamp(),
          `user` int(11) NOT NULL,
          `content` longblob NOT NULL,
          PRIMARY KEY(id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8;");
        $stmt->execute();
    }

    // Add the control_type table
    if (!table_exists('control_type')) {
        echo "Creating the control type table.<br />\n";
        $stmt = $db->prepare("CREATE TABLE IF NOT EXISTS `control_type` (
          `value` int(11) NOT NULL AUTO_INCREMENT,
          `name` mediumtext NOT NULL,
          PRIMARY KEY(value)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8;");
        $stmt->execute();

        $stmt = $db->prepare("INSERT INTO `control_type` (`value`, `name`) VALUES
            (1, 'Standalone'),
            (2, 'Project'),
            (3, 'Enterprise');");
        $stmt->execute();
    }

    // Add the framework_control_type_mappings table
    if (!table_exists('framework_control_type_mappings')) {
        echo "Creating the framework_control_type_mappings table.<br />\n";
        $stmt = $db->prepare("CREATE TABLE IF NOT EXISTS `framework_control_type_mappings` (
          `id` int(11) NOT NULL AUTO_INCREMENT,
          `control_id` int(11) NOT NULL,
          `control_type_id` int(11) NOT NULL,
          PRIMARY KEY(id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8;");
        $stmt->execute();
    }

    $stmt = $db->prepare("SELECT * FROM `framework_controls` WHERE deleted=0;");
    $stmt->execute();
    $array = $stmt->fetchAll();

    // For each item in the array
    foreach ($array as $row)
    {
        $stmt = $db->prepare("INSERT INTO `framework_control_type_mappings` (`control_id`, `control_type_id`) VALUES (:control_id, 1);");
        $stmt->bindParam(":control_id", $row['id']);
        $stmt->execute();
    }

    // Add control_status field to framework_controls table
    if (!field_exists_in_table('control_status', 'framework_controls')) {
        echo "Adding control_status field to framework_controls table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `framework_controls` ADD `control_status` tinyint(1) DEFAULT 1 AFTER `control_priority`;");
        $stmt->execute();
    }

    if (!table_exists('data_classification')) {
        echo "Creating the data_classification table.<br />\n";
        $stmt = $db->prepare("CREATE TABLE IF NOT EXISTS `data_classification` (
          `id` int(11) NOT NULL AUTO_INCREMENT,
          `name` MEDIUMTEXT NOT NULL,
          `order` int(11) NOT NULL,
          PRIMARY KEY(id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8;");
        $stmt->execute();

        $stmt = $db->prepare("INSERT INTO `data_classification` (`name`, `order`) VALUES
            ('Public', 1),
            ('Internal', 2),
            ('Confidential', 3),
            ('Restricted', 4);");
        $stmt->execute();
    }
    // Add a due_date field to the projects table
    if (!field_exists_in_table('due_date', 'projects')) {
        echo "Adding a due_date field to the projects table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `projects` ADD `due_date` TIMESTAMP NULL DEFAULT NULL AFTER `name`;");
        $stmt->execute();
    }
    // Add a consultant field to the projects table
    if (!field_exists_in_table('consultant', 'projects')) {
        echo "Adding a consultant field to the projects table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `projects` ADD `consultant` int(11) DEFAULT NULL AFTER `due_date`;");
        $stmt->execute();
    }
    // Add a business_owner field to the projects table
    if (!field_exists_in_table('business_owner', 'projects')) {
        echo "Adding a business_owner field to the projects table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `projects` ADD `business_owner` int(11) DEFAULT NULL AFTER `consultant`;");
        $stmt->execute();
    }
    // Add a data_classification field to the projects table
    if (!field_exists_in_table('data_classification', 'projects')) {
        echo "Adding a data_classification field to the projects table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `projects` ADD `data_classification` int(11) DEFAULT NULL AFTER `business_owner`;");
        $stmt->execute();
    }

    // Add default bootstrap delivery method setting
    echo "Adding default bootstrap delivery method setting.<br />\n";
    update_or_insert_setting("bootstrap_delivery_method", "cdn");

    // Remove unnecessary files
    echo "Removing unnecessary files.<br />\n";
    $remove_files = array(
	    realpath(__DIR__ . '/../.htaccess'),
	    realpath(__DIR__ . '/../js/bootstrap.min.js'),
    );

    foreach ($remove_files as $file)
    {
        // If the file exists
        if (file_exists($file))
        {
            // Remove the file
            unlink($file);
        }
    }

    echo "Adding the default value of 300 characters for the 'Maximum risk subject length' setting.<br />\n";
    update_or_insert_setting('maximum_risk_subject_length', 300);

    // Only have to change to LONGTEXT if it's a varchar
    if (!encryption_extra() && strtolower(getTypeOfColumn('risks', 'subject')) === 'varchar') {
        echo "Updated risks table's subject to be a LONGTEXT.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `risks` CHANGE `subject` `subject` LONGTEXT NOT NULL;");
        $stmt->execute();
    }

    // To make sure page loads won't fail after the upgrade
    // as this session variable is not set by the previous version of the login logic
    $_SESSION['latest_version_app'] = latest_version('app');

    // Update the database version
    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";
}

/***************************************
 * FUNCTION: UPGRADE FROM 20210930-001 *
 ***************************************/
function upgrade_from_20210930001($db)
{
    // Database version to upgrade
    $version_to_upgrade = '20210930-001';

    // Database version upgrading to
    $version_upgrading_to = '20211010-001';

    echo "Beginning SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";

    // To make sure page loads won't fail after the upgrade
    // as this session variable is not set by the previous version of the login logic
    $_SESSION['latest_version_app'] = latest_version('app');

    // Update the database version
    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";
}

/***************************************
 * FUNCTION: UPGRADE FROM 20211010-001 *
 ***************************************/
function upgrade_from_20211010001($db)
{
    // Database version to upgrade
    $version_to_upgrade = '20211010-001';

    // Database version upgrading to
    $version_upgrading_to = '20211027-001';

    echo "Beginning SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";

    if (!table_exists('framework_control_test_results_to_risks')) {
        //echo "Creating the framework_control_test_results_to_risks table.<br />\n";
        $stmt = $db->prepare("CREATE TABLE IF NOT EXISTS `framework_control_test_results_to_risks` (
          `id` int(11) NOT NULL AUTO_INCREMENT,
          `test_results_id` int(11) DEFAULT NULL,
          `risk_id` int(11) DEFAULT NULL,
          PRIMARY KEY(id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8;");
        $stmt->execute();
    }

    // To make sure page loads won't fail after the upgrade
    // as this session variable is not set by the previous version of the login logic
    $_SESSION['latest_version_app'] = latest_version('app');

    // Update the database version
    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";
}

/***************************************
 * FUNCTION: UPGRADE FROM 20211027-001 *
 ***************************************/
function upgrade_from_20211027001($db)
{
    // Database version to upgrade
    $version_to_upgrade = '20211027-001';

    // Database version upgrading to
    $version_upgrading_to = '20211115-001';

    echo "Beginning SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";

    // To make sure page loads won't fail after the upgrade
    // as this session variable is not set by the previous version of the login logic
    $_SESSION['latest_version_app'] = latest_version('app');

    // Update the database version
    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";
}

/***************************************
 * FUNCTION: UPGRADE FROM 20211115-001 *
 ***************************************/
function upgrade_from_20211115001($db)
{
    // Database version to upgrade
    $version_to_upgrade = '20211115-001';

    // Database version upgrading to
    $version_upgrading_to = '20211230-001';

    echo "Beginning SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";

    if (!index_exists_on_table('risk_id', 'risk_scoring_history')) {
        echo "Adding index 'risk_id' to table 'risk_scoring_history'.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `risk_scoring_history` ADD INDEX(`risk_id`);");
        $stmt->execute();
    }

    if (!index_exists_on_table('risk_id', 'residual_risk_scoring_history')) {
        echo "Adding index 'risk_id' to table 'residual_risk_scoring_history'.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `residual_risk_scoring_history` ADD INDEX(`risk_id`);");
        $stmt->execute();
    }

    if (!index_exists_on_table('contributing_risks_id', 'contributing_risks_impact')) {
        echo "Adding index 'contributing_risks_id' to table 'contributing_risks_impact'.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `contributing_risks_impact` ADD INDEX(`contributing_risks_id`);");
        $stmt->execute();
    }

    if (!index_exists_on_table('risk_scoring_id', 'risk_scoring_contributing_impacts')) {
        echo "Adding index 'risk_scoring_id' to table 'risk_scoring_contributing_impacts'.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `risk_scoring_contributing_impacts` ADD INDEX(`risk_scoring_id`);");
        $stmt->execute();
    }

    if (!index_exists_on_table('contributing_risk_id', 'risk_scoring_contributing_impacts')) {
        echo "Adding index 'contributing_risk_id' to table 'risk_scoring_contributing_impacts'.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `risk_scoring_contributing_impacts` ADD INDEX(`contributing_risk_id`);");
        $stmt->execute();
    }

    if (!field_exists_in_table('order', 'risk_grouping')) {

        // Add the column to mark the default group for risk catalog items that doesn't have an actual group assigned
        echo "Adding column to mark the default 'risk_grouping' for 'risk_catalog' items that doesn't have an actual group assigned.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `risk_grouping` ADD `default` TINYINT(1) DEFAULT 0 NOT NULL AFTER `name`;");
        $stmt->execute();

        // Get the risk groups for setting the order
        $stmt = $db->prepare("
            SELECT `value` FROM `risk_grouping` ORDER BY `name`;
        ");
        $stmt->execute();
        $data = $stmt->fetchAll(PDO::FETCH_COLUMN);

        // Add the field for storing the risk group order
        echo "Adding column for storing the order of 'risk_grouping' items.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `risk_grouping` ADD `order` INT(11) NOT NULL AFTER `default`;");
        $stmt->execute();

        // Add the default group
        echo "Adding the default 'risk_grouping'.<br />\n";
        $stmt = $db->prepare("INSERT INTO `risk_grouping`(`name`, `default`, `order`) VALUE ('Unassigned Items', 1, 0);");
        $stmt->execute();
        $default_group_id = $db->lastInsertId();

        // Set the order of the groups but let the default group be the first one
        echo "Setting the order of the 'risk_grouping' entries.<br />\n";
        foreach ($data as $order => $value) {
            $stmt = $db->prepare("UPDATE `risk_grouping` SET `order` = :order + 1 WHERE `value` = :value;");
            $stmt->bindParam(":order", $order, PDO::PARAM_INT);
            $stmt->bindParam(":value", $value, PDO::PARAM_INT);
            $stmt->execute();
        }

        // Find risk catalog items that have no group assigned
        $stmt = $db->prepare("
            SELECT
            	`id`
            FROM `risk_catalog` rc
            	LEFT JOIN `risk_grouping` rg ON `rg`.`value` = `rc`.`grouping`
            WHERE
            	`rg`.`value` IS NULL;
        ");
        $stmt->execute();
        $data = $stmt->fetchAll(PDO::FETCH_COLUMN);

        if ($data) {
            echo "Assigning groupless 'risk_catalog' entries to the default 'risk_grouping'.<br />\n";
            // Assign risk catalog items that have no group assigned to this new default group
            foreach ($data as $id) {
                $stmt = $db->prepare("UPDATE `risk_catalog` SET `grouping` = :group WHERE `id` = :id;");
                $stmt->bindParam(":group", $default_group_id, PDO::PARAM_INT);
                $stmt->bindParam(":id", $id, PDO::PARAM_INT);
                $stmt->execute();
            }
        }
    }

    if (!field_exists_in_table('order', 'threat_grouping')) {
        // Get the threat groups for setting the order
        $stmt = $db->prepare("
            SELECT `value` FROM `threat_grouping` ORDER BY `name`;
        ");
        $stmt->execute();
        $data = $stmt->fetchAll(PDO::FETCH_COLUMN);

        // Add the field for storing the threat group order
        echo "Adding column for storing the order of 'threat_grouping' items.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `threat_grouping` ADD `order` INT(11) NOT NULL AFTER `name`;");
        $stmt->execute();

        // Set the order of the groups
        echo "Setting the order of the 'threat_grouping' entries.<br />\n";
        foreach ($data as $order => $value) {
            $stmt = $db->prepare("UPDATE `threat_grouping` SET `order` = :order WHERE `value` = :value;");
            $stmt->bindParam(":order", $order, PDO::PARAM_INT);
            $stmt->bindParam(":value", $value, PDO::PARAM_INT);
            $stmt->execute();
        }
    }

    // To make sure page loads won't fail after the upgrade
    // as this session variable is not set by the previous version of the login logic
    $_SESSION['latest_version_app'] = latest_version('app');

    // Update the database version
    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";
}

/***************************************
 * FUNCTION: UPGRADE FROM 20211230-001 *
 ***************************************/
function upgrade_from_20211230001($db)
{
    // Database version to upgrade
    $version_to_upgrade = '20211230-001';

    // Database version upgrading to
    $version_upgrading_to = '20220122-001';

    echo "Beginning SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";

    // Update desired_frequency value to test_frequency
    echo "Updating desired_frequency value to test_frequency.<br />\n";
    $stmt = $db->prepare("UPDATE `framework_control_tests` SET `desired_frequency` = `test_frequency`;");
    $stmt->execute();

    // Set SSL Certfiicate check to enabled by default
    echo "Setting SSL certificate check to enabled by default.<br />\n";
    add_setting("ssl_certificate_check", "1");

    if (!field_exists_in_table('default', 'threat_grouping')) {
        // Get the threat groups for setting the order
        $stmt = $db->prepare("
            SELECT `value` FROM `threat_grouping` ORDER BY `name`;
        ");
        $stmt->execute();
        $data = $stmt->fetchAll(PDO::FETCH_COLUMN);

        // Add the column to mark the default group for threat catalog items that doesn't have an actual group assigned
        echo "Adding column to mark the default 'threat_grouping' for 'threat_catalog' items that doesn't have an actual group assigned.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `threat_grouping` ADD `default` TINYINT(1) DEFAULT 0 NOT NULL AFTER `name`;");
        $stmt->execute();

        // Add the default group
        echo "Adding the default 'threat_grouping'.<br />\n";
        $stmt = $db->prepare("INSERT INTO `threat_grouping`(`name`, `default`, `order`) VALUE ('Unassigned Items', 1, 0);");
        $stmt->execute();
        $default_group_id = $db->lastInsertId();

        // Set the order of the groups but let the default group be the first one
        echo "Setting the order of the 'threat_grouping' entries.<br />\n";
        foreach ($data as $order => $value) {
            $stmt = $db->prepare("UPDATE `threat_grouping` SET `order` = :order + 1 WHERE `value` = :value;");
            $stmt->bindParam(":order", $order, PDO::PARAM_INT);
            $stmt->bindParam(":value", $value, PDO::PARAM_INT);
            $stmt->execute();
        }

        // Find threat catalog items that have no group assigned
        $stmt = $db->prepare("
            SELECT
            	`id`
            FROM `threat_catalog` tc
            	LEFT JOIN `threat_grouping` tg ON `tg`.`value` = `tc`.`grouping`
            WHERE
            	`tg`.`value` IS NULL;
        ");
        $stmt->execute();
        $data = $stmt->fetchAll(PDO::FETCH_COLUMN);

        if ($data) {
            echo "Assigning groupless 'threat_catalog' entries to the default 'threat_grouping'.<br />\n";
            // Assign threat catalog items that have no group assigned to this new default group
            foreach ($data as $id) {
                $stmt = $db->prepare("UPDATE `threat_catalog` SET `grouping` = :group WHERE `id` = :id;");
                $stmt->bindParam(":group", $default_group_id, PDO::PARAM_INT);
                $stmt->bindParam(":id", $id, PDO::PARAM_INT);
                $stmt->execute();
            }
        }
    }

    // To make sure page loads won't fail after the upgrade
    // as this session variable is not set by the previous version of the login logic
    $_SESSION['latest_version_app'] = latest_version('app');

    // Update the database version
    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";
}

/***************************************
 * FUNCTION: UPGRADE FROM 20220122-001 *
 ***************************************/
function upgrade_from_20220122001($db)
{
    // Database version to upgrade
    $version_to_upgrade = '20220122-001';

    // Database version upgrading to
    $version_upgrading_to = '20220306-001';

    echo "Beginning SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";

    if (!table_exists('graphical_saved_selections')) {
        // Add the graphical_saved_selections table
        echo "Adding the table to graphical saved selections.<br />\n";
        $stmt = $db->prepare("
            CREATE TABLE `graphical_saved_selections` (
              `value` int(11) NOT NULL AUTO_INCREMENT,
              `user_id` int(11) NOT NULL,
              `type` enum('private','public') NOT NULL,
              `name` varchar(100) NOT NULL,
              `graphical_display_settings` varchar(1000) NOT NULL,
              PRIMARY KEY(value)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8;
        ");
        $stmt->execute();
    }

    if (!field_exists_in_table('submitted_by', 'documents')) {
        // Adding the submitted_by field to the documents table to be able to track who submitted the document
        echo "Adding the submitted_by field to the documents table to be able to track who submitted the document.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `documents` ADD `submitted_by` INT(11) DEFAULT 0 NOT NULL AFTER `id`;");
        $stmt->execute();
    }
    
    if (!field_exists_in_table('updated_by', 'documents')) {
        // Adding the updated_by field to the documents table to be able to track who updated the document
        echo "Adding the updated_by field to the documents table to be able to track who updated the document.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `documents` ADD `updated_by` INT(11) DEFAULT 0 NOT NULL AFTER `submitted_by`;");
        $stmt->execute();
    }

    // To make sure page loads won't fail after the upgrade
    // as this session variable is not set by the previous version of the login logic
    $_SESSION['latest_version_app'] = latest_version('app');

    // Update the database version
    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";
}


/***************************************
 * FUNCTION: UPGRADE FROM 20220306-001 *
 ***************************************/
function upgrade_from_20220306001($db)
{
    // Database version to upgrade
    $version_to_upgrade = '20220306-001';

    // Database version upgrading to
    $version_upgrading_to = '20220401-001';

    echo "Beginning SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";

    if (!index_exists_on_table('rsci_index', 'risk_scoring_contributing_impacts')) {
        echo "Adding index 'rsci_index' to table 'risk_scoring_contributing_impacts'.<br />\n";
        $stmt = $db->prepare("CREATE INDEX rsci_index ON `risk_scoring_contributing_impacts`(`risk_scoring_id`, `contributing_risk_id`);");
        $stmt->execute();
    }

    if (!index_exists_on_table('rsci_index2', 'risk_scoring_contributing_impacts')) {
        echo "Adding index 'rsci_index2' to table 'risk_scoring_contributing_impacts'.<br />\n";
        $stmt = $db->prepare("CREATE INDEX rsci_index2 ON `risk_scoring_contributing_impacts`(`contributing_risk_id`, `risk_scoring_id`);");
        $stmt->execute();
    }

    if (!index_exists_on_table('cri_index', 'contributing_risks_impact')) {
        echo "Adding index 'cri_index' to table 'contributing_risks_impact'.<br />\n";
        $stmt = $db->prepare("CREATE INDEX cri_index ON `contributing_risks_impact`(`contributing_risks_id`, `value`);");
        $stmt->execute();
    }

    if (!index_exists_on_table('cri_index2', 'contributing_risks_impact')) {
        echo "Adding index 'cri_index2' to table 'contributing_risks_impact'.<br />\n";
        $stmt = $db->prepare("CREATE INDEX cri_index2 ON `contributing_risks_impact`(`value`, `contributing_risks_id`);");
        $stmt->execute();
    }

    if (!index_exists_on_table('crl_index', 'contributing_risks_likelihood')) {
        echo "Adding index 'crl_index' to table 'contributing_risks_likelihood'.<br />\n";
        $stmt = $db->prepare("CREATE INDEX crl_index ON `contributing_risks_likelihood`(`value`);");
        $stmt->execute();
    }

    if (!index_exists_on_table('likelihood_index', 'likelihood')) {
        echo "Adding index 'likelihood_index' to table 'likelihood'.<br />\n";
        $stmt = $db->prepare("CREATE INDEX likelihood_index ON `likelihood`(`value`);");
        $stmt->execute();
    }

    if (!index_exists_on_table('impact_index', 'impact')) {
        echo "Adding index 'impact_index' to table 'impact'.<br />\n";
        $stmt = $db->prepare("CREATE INDEX impact_index ON `impact`(`value`);");
        $stmt->execute();
    }

    // To make sure page loads won't fail after the upgrade
    // as this session variable is not set by the previous version of the login logic
    $_SESSION['latest_version_app'] = latest_version('app');

    // Update the database version
    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";
}

/***************************************
 * FUNCTION: UPGRADE FROM 20220401-001 *
 ***************************************/
function upgrade_from_20220401001($db)
{
    // Database version to upgrade
    $version_to_upgrade = '20220401-001';

    // Database version upgrading to
    $version_upgrading_to = '20220527-001';

    echo "Beginning SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";

    // Add a custom_risks_and_issues_settings field to user table
    if (!field_exists_in_table('custom_risks_and_issues_settings', 'user')) {
        echo "Adding a custom_risks_and_issues_settings field to user table.<br />\n";
        $stmt = $db->prepare('ALTER TABLE `user` ADD `custom_risks_and_issues_settings` VARCHAR(2000) NULL DEFAULT NULL;');
        $stmt->execute();
    }

    /* Additional indexes on columns used in Dynamic Risk Report's query */
    if (!index_exists_on_table('rsh_last_update_idx', 'risk_scoring_history')) {
        echo "Adding index 'rsh_last_update_idx' to table 'risk_scoring_history'.<br />\n";
        $stmt = $db->prepare("CREATE INDEX rsh_last_update_idx ON `risk_scoring_history`(`last_update`);");
        $stmt->execute();
    }
    if (!index_exists_on_table('rrsh_last_update_idx', 'residual_risk_scoring_history')) {
        echo "Adding index 'rrsh_last_update_idx' to table 'residual_risk_scoring_history'.<br />\n";
        $stmt = $db->prepare("CREATE INDEX rrsh_last_update_idx ON `residual_risk_scoring_history`(`last_update`);");
        $stmt->execute();
    }
    
    if (!index_exists_on_table('risk2team_risk_id', 'risk_to_team')) {
        echo "Adding index 'risk2team_risk_id' to table 'risk_to_team'.<br />\n";
        $stmt = $db->prepare("CREATE INDEX risk2team_risk_id ON `risk_to_team`(`risk_id`);");
        $stmt->execute();
    }
    if (!index_exists_on_table('risk2team_team_id', 'risk_to_team')) {
        echo "Adding index 'risk2team_team_id' to table 'risk_to_team'.<br />\n";
        $stmt = $db->prepare("CREATE INDEX risk2team_team_id ON `risk_to_team`(`team_id`);");
        $stmt->execute();
    }
    
    if (!index_exists_on_table('mtg2team_mtg_id', 'mitigation_to_team')) {
        echo "Adding index 'mtg2team_mtg_id' to table 'mitigation_to_team'.<br />\n";
        $stmt = $db->prepare("CREATE INDEX mtg2team_mtg_id ON `mitigation_to_team`(`mitigation_id`);");
        $stmt->execute();
    }
    if (!index_exists_on_table('mtg2team_team_id', 'mitigation_to_team')) {
        echo "Adding index 'mtg2team_team_id' to table 'mitigation_to_team'.<br />\n";
        $stmt = $db->prepare("CREATE INDEX mtg2team_team_id ON `mitigation_to_team`(`team_id`);");
        $stmt->execute();
    }
    
    if (index_exists_on_table('risk_id', 'mitigation_accept_users')) {
        echo "Dropping index 'risk_id' to table 'mitigation_accept_users'.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `mitigation_accept_users` DROP INDEX `risk_id`;");
        $stmt->execute();
    }
    if (!index_exists_on_table('mau_risk_id_idx', 'mitigation_accept_users')) {
        echo "Adding index 'mau_risk_id_idx' to table 'mitigation_accept_users'.<br />\n";
        $stmt = $db->prepare("CREATE INDEX mau_risk_id_idx ON `mitigation_accept_users`(`risk_id`);");
        $stmt->execute();
    }
    if (!index_exists_on_table('mau_user_idx', 'mitigation_accept_users')) {
        echo "Adding index 'mau_user_idx' to table 'mitigation_accept_users'.<br />\n";
        $stmt = $db->prepare("CREATE INDEX mau_user_idx ON `mitigation_accept_users`(`user_id`);");
        $stmt->execute();
    }
    if (!index_exists_on_table('mau_user_risk_idx', 'mitigation_accept_users')) {
        echo "Adding index 'mau_user_risk_idx' to table 'mitigation_accept_users'.<br />\n";
        $stmt = $db->prepare("CREATE INDEX mau_user_risk_idx ON `mitigation_accept_users`(`user_id`, `risk_id`);");
        $stmt->execute();
    }
    if (!index_exists_on_table('mau_risk_user_idx', 'mitigation_accept_users')) {
        echo "Adding index 'mau_risk_user_idx' to table 'mitigation_accept_users'.<br />\n";
        $stmt = $db->prepare("CREATE INDEX mau_risk_user_idx ON `mitigation_accept_users`(`risk_id`, `user_id`);");
        $stmt->execute();
    }

    if (!index_exists_on_table('risk_levels_value_idx', 'risk_levels')) {
        echo "Adding index 'risk_levels_value_idx' to table 'risk_levels'.<br />\n";
        $stmt = $db->prepare("CREATE INDEX risk_levels_value_idx ON `risk_levels`(`value`);");
        $stmt->execute();
    }
    if (!index_exists_on_table('risk_levels_name_idx', 'risk_levels')) {
        echo "Adding index 'risk_levels_name_idx' to table 'risk_levels'.<br />\n";
        $stmt = $db->prepare("CREATE INDEX risk_levels_name_idx ON `risk_levels`(`name`);");
        $stmt->execute();
    }
    
    if (!index_exists_on_table('framework_controls_deleted_idx', 'framework_controls')) {
        echo "Adding index 'framework_controls_deleted_idx' to table 'framework_controls'.<br />\n";
        $stmt = $db->prepare("CREATE INDEX framework_controls_deleted_idx ON `framework_controls`(`deleted`);");
        $stmt->execute();
    }
    
    if (!index_exists_on_table('mtg2ctrl_mtg_idx', 'mitigation_to_controls')) {
        echo "Adding index 'mtg2ctrl_mtg_idx' to table 'mitigation_to_controls'.<br />\n";
        $stmt = $db->prepare("CREATE INDEX mtg2ctrl_mtg_idx ON `mitigation_to_controls`(`mitigation_id`);");
        $stmt->execute();
    }
    if (!index_exists_on_table('mtg2ctrl_control_idx', 'mitigation_to_controls')) {
        echo "Adding index 'mtg2ctrl_control_idx' to table 'mitigation_to_controls'.<br />\n";
        $stmt = $db->prepare("CREATE INDEX mtg2ctrl_control_idx ON `mitigation_to_controls`(`control_id`);");
        $stmt->execute();
    }
    
    if (!index_exists_on_table('rsci_impact_idx', 'risk_scoring_contributing_impacts')) {
        echo "Adding index 'rsci_impact_idx' to table 'risk_scoring_contributing_impacts'.<br />\n";
        $stmt = $db->prepare("CREATE INDEX rsci_impact_idx ON `risk_scoring_contributing_impacts`(`impact`);");
        $stmt->execute();
    }
    if (!index_exists_on_table('cri_value_idx', 'contributing_risks_impact')) {
        echo "Adding index 'cri_value_idx' to table 'contributing_risks_impact'.<br />\n";
        $stmt = $db->prepare("CREATE INDEX cri_value_idx ON `contributing_risks_impact`(`value`);");
        $stmt->execute();
    }
    
    if (!index_exists_on_table('closures_close_reason_idx', 'closures')) {
        echo "Adding index 'closures_close_reason_idx' to table 'closures'.<br />\n";
        $stmt = $db->prepare("CREATE INDEX closures_close_reason_idx ON `closures`(`close_reason`);");
        $stmt->execute();
    }
    if (!index_exists_on_table('closures_user_id_idx', 'closures')) {
        echo "Adding index 'closures_user_id_idx' to table 'closures'.<br />\n";
        $stmt = $db->prepare("CREATE INDEX closures_user_id_idx ON `closures`(`user_id`);");
        $stmt->execute();
    }
    /* End of additional indexes on columns used in Dynamic Risk Report's query */
    
    // To make sure page loads won't fail after the upgrade
    // as this session variable is not set by the previous version of the login logic
    $_SESSION['latest_version_app'] = latest_version('app');

    // Update the database version
    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";
}

/***************************************
 * FUNCTION: UPGRADE FROM 20220527-001 *
 ***************************************/
function upgrade_from_20220527001($db)
{
    // Database version to upgrade
    $version_to_upgrade = '20220527-001';

    // Database version upgrading to
    $version_upgrading_to = '20220701-001';

    echo "Beginning SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";

    // Change a location field to varchar in assets table
    echo "Changing a location field to varchar in assets table.<br />\n";
    $stmt = $db->prepare('ALTER TABLE `assets` CHANGE `location` `location` VARCHAR(1000) NOT NULL;');
    $stmt->execute();

    /* End of additional indexes on columns used in Dynamic Risk Report's query */
    
    // To make sure page loads won't fail after the upgrade
    // as this session variable is not set by the previous version of the login logic
    $_SESSION['latest_version_app'] = latest_version('app');

    // Update the database version
    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";
}

/***************************************
 * FUNCTION: UPGRADE FROM 20220701-001 *
 ***************************************/
function upgrade_from_20220701001($db)
{
    // Database version to upgrade
    $version_to_upgrade = '20220701-001';

    // Database version upgrading to
    $version_upgrading_to = '20220823-001';

    echo "Beginning SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";

    // Compile the list of unnecessary directories
    echo "Removing unnecessary directories.<br />\n";
    $remove_directories = array(
        realpath(__DIR__ . '/vendor/box'),
        realpath(__DIR__ . '/assessments/risks.php'),
    );

    // Remove the unnecessary directories
    foreach ($remove_directories as $directory)
    {
        // If the directory exists
        if (is_dir($directory))
        {
            // Remove the directory
            delete_dir($directory);
        }
    }

    // Altering the type of the comment column to be able to fit in longer comments
    if (getTypeOfColumn('pending_risks', 'comment') != 'text') {
        echo "Updating the type of the `comment` column of the `pending_risks` table to be able to fit in longer comments.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `pending_risks` MODIFY `comment` TEXT NOT NULL;");
        $stmt->execute();
    }

    // To make sure page loads won't fail after the upgrade
    // as this session variable is not set by the previous version of the login logic
    $_SESSION['latest_version_app'] = latest_version('app');

    // Update the database version
    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";
}

/***************************************
 * FUNCTION: UPGRADE FROM 20220823-001 *
 ***************************************/
function upgrade_from_20220823001($db)
{
    // Database version to upgrade
    $version_to_upgrade = '20220823-001';

    // Database version upgrading to
    $version_upgrading_to = '20220909-001';

    echo "Beginning SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";

        // To make sure page loads won't fail after the upgrade
    // as this session variable is not set by the previous version of the login logic
    $_SESSION['latest_version_app'] = latest_version('app');

    // Update the database version
    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";
}

/***************************************
 * FUNCTION: UPGRADE FROM 20220909-001 *
 ***************************************/
function upgrade_from_20220909001($db)
{
    // Database version to upgrade
    $version_to_upgrade = '20220909-001';

    // Database version upgrading to
    $version_upgrading_to = '20221013-001';

    echo "Beginning SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";

    // Compile the list of unnecessary files
    echo "Removing unnecessary files.<br />\n";
    $remove_files = array(
        realpath(__DIR__ . '/../assessments/risks.php'),
        realpath(__DIR__ . '/../js/selectize.min.js'),
        realpath(__DIR__ . '/../js/adapters/mootools-adapter.js'),
        realpath(__DIR__ . '/../js/adapters/mootools-adapter.src.js'),
        realpath(__DIR__ . '/../js/adapters/prototype-adapter.js'),
        realpath(__DIR__ . '/../js/adapters/prototype-adapter.src.js'),
        realpath(__DIR__ . '/../js/jquery.ba-throttle-debounce.min.js'),
        realpath(__DIR__ . '/../js/jquery.tablesorter.js'),
        realpath(__DIR__ . '/../js/jquery.tree.min.js'),
        realpath(__DIR__ . '/../css/jquery.tree.min.css'),
        realpath(__DIR__ . '/../js/angular/angular-resource.min.js'),
        realpath(__DIR__ . '/../js/angular/angular-ui-router.js'),
        realpath(__DIR__ . '/../js/angular/angular.min.js'),
        realpath(__DIR__ . '/../js/angular/appn.js'),
        realpath(__DIR__ . '/../js/angular/ng-file-upload-shim.min.js'),
        realpath(__DIR__ . '/../js/angular/ng-file-upload.min.js'),
        realpath(__DIR__ . '/../js/angular/resources.js'),
        realpath(__DIR__ . '/../js/angular/routes.js'),
        realpath(__DIR__ . '/../js/angular/ui-bootstrap-tpls-0.3.0.min.js'),
        realpath(__DIR__ . '/../js/angular/utils.js'),
        realpath(__DIR__ . '/../js/controller/mitigation_controller.js'),
        realpath(__DIR__ . '/../js/controller/risk_controller.js'),
        realpath(__DIR__ . '/../js/old/jquery-1.11.3.min.js'),
        realpath(__DIR__ . '/../js/old/jquery-2.1.3.min.js'),
        realpath(__DIR__ . '/../js/old/jquery-ui-1.11.2.min.js'),
        realpath(__DIR__ . '/../js/asset_valuation.js'),
        realpath(__DIR__ . '/../js/common.js'),
        realpath(__DIR__ . '/../js/contributingrisk_scoring.js'),
        realpath(__DIR__ . '/../js/cve_lookup.js'),
        realpath(__DIR__ . '/../js/cvss_scoring.js'),
        realpath(__DIR__ . '/../js/dread_scoring.js'),
        realpath(__DIR__ . '/../js/dynamic.js'),
        realpath(__DIR__ . '/../js/owasp_scoring.js'),
        realpath(__DIR__ . '/../js/plan-project.js'),
        realpath(__DIR__ . '/../js/pages/assessment.js'),
        realpath(__DIR__ . '/../js/pages/asset.js'),
        realpath(__DIR__ . '/../js/pages/compliance.js'),
        realpath(__DIR__ . '/../js/pages/governance.js'),
        realpath(__DIR__ . '/../js/pages/risk.js'),
    );

    foreach ($remove_files as $file)
    {
        // If the file exists
        if (file_exists($file))
        {
            // Remove the file
            unlink($file);
        }
    }

    // Compile the list of unnecessary directories
    echo "Removing unnecessary directories.<br />\n";
    $remove_directories = array(
        realpath(__DIR__ . '/../vendor/box'),
        realpath(__DIR__ . '/../js/adapters'),
        realpath(__DIR__ . '/../js/angular'),
        realpath(__DIR__ . '/../js/controller'),
        realpath(__DIR__ . '/../js/old'),
    );

    // Remove the unnecessary directories
    foreach ($remove_directories as $directory)
    {
        // If the directory exists
        if (is_dir($directory))
        {
            // Remove the directory
            delete_dir($directory);
        }
    }
    
    // Add a framework id field to document exceptions table
    if (!field_exists_in_table('framework_id', 'document_exceptions')) {
        echo "Add a framework id field to document exceptions table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `document_exceptions` ADD `framework_id` INT NOT NULL AFTER `policy_document_id`;");
        $stmt->execute();
    }


    // To make sure page loads won't fail after the upgrade
    // as this session variable is not set by the previous version of the login logic
    $_SESSION['latest_version_app'] = latest_version('app');

    // Update the database version
    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";
}

/***************************************
 * FUNCTION: UPGRADE FROM 20221013-001 *
 ***************************************/
function upgrade_from_20221013001($db)
{
    // Database version to upgrade
    $version_to_upgrade = '20221013-001';

    // Database version upgrading to
    $version_upgrading_to = '20230106-001';

    echo "Beginning SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";

    echo "Changing setting name from ssl_certificate_check to ssl_certificate_check_simplerisk.<br />\n";
    $stmt = $db->prepare("UPDATE `settings` SET `name` = 'ssl_certificate_check_simplerisk' WHERE `name` = 'ssl_certificate_check';");
    $stmt->execute();

    echo "Adding a new setting named ssl_certificate_check_external.<br />\n";
    update_or_insert_setting('ssl_certificate_check_external', 1);

    // If the user_mfa table does not exist
    if (!table_exists("user_mfa"))
    {
        echo "Creating a table for user MFA data.<br />\n";
        $stmt = $db->prepare("CREATE TABLE IF NOT EXISTS `user_mfa` (`uid` int(11) NOT NULL PRIMARY KEY, `verified` INT(1) DEFAULT 0, `secret` VARCHAR(16) DEFAULT null) ENGINE=InnoDB DEFAULT CHARSET=utf8;");
        $stmt->execute();
    }

    echo "Adding a new setting to force MFA for all users.<br />\n";
    update_or_insert_setting('mfa_required', 0);

    // Set the default value for multi_factor to 0
    $stmt = $db->prepare("ALTER TABLE `user` MODIFY `multi_factor` int NOT NULL DEFAULT '0';");

    echo "Setting MFA disabled value to 0.<br />\n";
    $stmt = $db->prepare("UPDATE `user` SET `multi_factor` = 0 WHERE `multi_factor` = 1;");
    $stmt->execute();

    echo "Setting the lang values null to 0 in user tables.<br />\n";
    $stmt = $db->prepare("Update `user` SET `lang` = '' WHERE ISNULL(`lang`) OR `lang` = 0;");
    $stmt->execute();

    // Update the assets table's location column to not be a required field
    echo "Updating the location column on the assets table.<br />\n";
    $stmt = $db->prepare("ALTER TABLE `assets` MODIFY `location` varchar(1000) DEFAULT NULL;");
    $stmt->execute();

    // If the saved_table_display_settings table does not exist
    if (!table_exists("saved_table_display_settings")) {
        echo "Creating a table for saved datatable display settings.<br />\n";
        $stmt = $db->prepare("
            CREATE TABLE `saved_table_display_settings` (
                `id` INT(11) NOT NULL AUTO_INCREMENT,
                `user_id` INT(11) NOT NULL COMMENT 'ID of the user who created the save',
                `view` VARCHAR(100) NOT NULL COMMENT 'Name of the view like plan_mitigation or asset_edit to be able to get it for the table where it is used',
                `visibility` ENUM('private','public') DEFAULT 'private' COMMENT 'Visibility of the save. Only used if there are multiple saves for the same view.',
                `name` VARCHAR(100) COMMENT 'Name of the save. Only used if there are multiple saves for the same view.',
                `display_settings` TEXT NOT NULL,
            PRIMARY KEY(id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8;
        ");
        $stmt->execute();
    }

    // If the questionnaire_pending_risks table exists and risk assessment is not enabled
    if (table_exists("questionnaire_pending_risks") && !assessments_extra())
    {
        // Remove the table that is not being used by the SimpleRisk Core
        $stmt = $db->prepare("DROP TABLE IF EXISTS `questionnaire_pending_risks`;");
        $stmt->execute();
    }

    // Increase the size of the reference_name field
    echo "Increasing the size of the reference name field for control mappings.<br />\n";
    $stmt = $db->prepare("ALTER TABLE `framework_control_mappings` MODIFY `reference_name` VARCHAR(1000) NOT NULL;");
    $stmt->execute();

    // To make sure page loads won't fail after the upgrade
    // as this session variable is not set by the previous version of the login logic
    $_SESSION['latest_version_app'] = latest_version('app');

    // Update the database version
    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";
}

/***************************************
 * FUNCTION: UPGRADE FROM 20230106-001 *
 ***************************************/
function upgrade_from_20230106001($db)
{
    // Database version to upgrade
    $version_to_upgrade = '20230106-001';

    // Database version upgrading to
    $version_upgrading_to = '20230331-001';

    echo "Beginning SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";

    // Add a table for control to asset mappings
    echo "Adding a table for control to asset mappings.<br />\n";
    $stmt = $db->prepare("CREATE TABLE IF NOT EXISTS `control_to_assets` (`id` int(11) NOT NULL AUTO_INCREMENT, `control_id` int(11) NOT NULL, `asset_id` int(11) NOT NULL, `control_maturity` int(11) NOT NULL, PRIMARY KEY (`id`)) ENGINE=InnoDB DEFAULT CHARSET=utf8;");
    $stmt->execute();

    // Add a table for control to asset group mappings
    echo "Adding a table for control to asset group mappings.<br />\n";
    $stmt = $db->prepare("CREATE TABLE IF NOT EXISTS `control_to_asset_groups` (`id` int(11) NOT NULL AUTO_INCREMENT, `control_id` int(11) NOT NULL, `asset_group_id` int(11) NOT NULL, `control_maturity` int(11) NOT NULL, PRIMARY KEY (`id`)) ENGINE=InnoDB DEFAULT CHARSET=utf8;");
    $stmt->execute();
    
    echo "Refreshing number of files that have an encoding issue.<br />\n";
    refresh_file_encoding_issue_counts();

    // To make sure page loads won't fail after the upgrade
    // as this session variable is not set by the previous version of the login logic
    $_SESSION['latest_version_app'] = latest_version('app');

    // Update the database version
    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";
}

/***************************************
 * FUNCTION: UPGRADE FROM 20230331-001 *
 ***************************************/
function upgrade_from_20230331001($db)
{
    // Database version to upgrade
    $version_to_upgrade = '20230331-001';

    // Database version upgrading to
    $version_upgrading_to = '20231006-001';
    
    echo "Beginning SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";

    // Compile the list of unnecessary files
    echo "Removing unnecessary files.<br />\n";
    $remove_files = array(
        realpath(__DIR__ . '/../css/jquery-ui.css'),
        realpath(__DIR__ . '/../css/jquery-ui.min.css'),
        realpath(__DIR__ . '/../css/jquery-ui.structure.min.css'),
        realpath(__DIR__ . '/../css/jquery-ui.theme.css'),
        realpath(__DIR__ . '/../css/jquery-ui.theme.min.css'),
    );

    foreach ($remove_files as $file)
    {
        // If the file exists
        if (file_exists($file))
        {
            // Remove the file
            unlink($file);
        }
    }

    if (!index_exists_on_table('risk_scoring_method_idx', 'risk_scoring')) {
        echo "Adding index 'risk_scoring_method_idx' to table 'risk_scoring'.<br />\n";
        $stmt = $db->prepare("CREATE INDEX `risk_scoring_method_idx` ON `risk_scoring` (`scoring_method`);");
        $stmt->execute();
    }
    if (!index_exists_on_table('risk_scoring_contr_likelihood_idx', 'risk_scoring')) {
        echo "Adding index 'risk_scoring_contr_likelihood_idx' to table 'risk_scoring'.<br />\n";
        $stmt = $db->prepare("CREATE INDEX `risk_scoring_contr_likelihood_idx` ON `risk_scoring` (`Contributing_Likelihood`);");
        $stmt->execute();
    }
    if (!index_exists_on_table('mgmt_reviews_review_idx', 'mgmt_reviews')) {
        echo "Adding index 'mgmt_reviews_review_idx' to table 'mgmt_reviews'.<br />\n";
        $stmt = $db->prepare("CREATE INDEX `mgmt_reviews_review_idx` ON `mgmt_reviews` (`review`);");
        $stmt->execute();
    }
    if (!index_exists_on_table('mgmt_reviews_reviewer_idx', 'mgmt_reviews')) {
        echo "Adding index 'mgmt_reviews_reviewer_idx' to table 'mgmt_reviews'.<br />\n";
        $stmt = $db->prepare("CREATE INDEX `mgmt_reviews_reviewer_idx` ON `mgmt_reviews` (`reviewer`);");
        $stmt->execute();
    }
    if (!index_exists_on_table('mgmt_reviews_next_step_idx', 'mgmt_reviews')) {
        echo "Adding index 'mgmt_reviews_next_step_idx' to table 'mgmt_reviews'.<br />\n";
        $stmt = $db->prepare("CREATE INDEX `mgmt_reviews_next_step_idx` ON `mgmt_reviews` (`next_step`);");
        $stmt->execute();
    }
    if (!index_exists_on_table('mgmt_reviews_risk_id_idx', 'mgmt_reviews')) {
        echo "Adding index 'mgmt_reviews_risk_id_idx' to table 'mgmt_reviews'.<br />\n";
        $stmt = $db->prepare("CREATE INDEX `mgmt_reviews_risk_id_idx` ON `mgmt_reviews` (`risk_id`);");
        $stmt->execute();
    }
    if (!index_exists_on_table('mgmt_reviews_submission_date_idx', 'mgmt_reviews')) {
        echo "Adding index 'mgmt_reviews_submission_date_idx' to table 'mgmt_reviews'.<br />\n";
        $stmt = $db->prepare("CREATE INDEX `mgmt_reviews_submission_date_idx` ON `mgmt_reviews` (`submission_date`);");
        $stmt->execute();
    }
    if (!index_exists_on_table('closures_risk_id_idx', 'closures')) {
        echo "Adding index 'closures_risk_id_idx' to table 'closures'.<br />\n";
        $stmt = $db->prepare("CREATE INDEX `closures_risk_id_idx` ON `closures` (`risk_id`);");
        $stmt->execute();
    }
    if (!index_exists_on_table('closures_closure_date_idx', 'closures')) {
        echo "Adding index 'closures_closure_date_idx' to table 'closures'.<br />\n";
        $stmt = $db->prepare("CREATE INDEX `closures_closure_date_idx` ON `closures` (`closure_date`);");
        $stmt->execute();
    }

    // Gathering the data that will be displayed unescaped and need to be sanitized
    $stmt = $db->prepare("SELECT `value`, `description` FROM `frameworks` WHERE `description` IS NOT NULL AND `description` <> '';");
    $stmt->execute();
    $data_to_sanitize = $stmt->fetchAll(PDO::FETCH_ASSOC);

    if (!empty($data_to_sanitize)) {

        echo "Sanitizing framework descriptions.<br />\n";
        foreach ($data_to_sanitize as $data) {

            $decrypted_data = try_decrypt($data['description']);

            // Sanitizing field data
            $purified = purify_html($decrypted_data);

            // If it's unchanged then it shouldn't be re-saved
            if ($purified == $decrypted_data) {
                continue;
            }

            // Log the data needed to be cleaned up
            error_log("[Simplerisk Upgrade] Data needed to be purified for framework(ID: {$data['value']}): " . json_encode($decrypted_data));

            // Save the sanitized data back to where it came from
            $stmt = $db->prepare("
                UPDATE
                    `frameworks`
                SET
                    `description` = :description
                WHERE
                    `value` = :value;
            ");

            $encrypted_purified_data = try_encrypt($purified);

            $stmt->bindParam(":description", $encrypted_purified_data, PDO::PARAM_STR);
            $stmt->bindParam(":value", $data['value'], PDO::PARAM_INT);
            $stmt->execute();
        }
        echo "Sanitizing framework descriptions is done!<br />\n";
    }

    // If the `default` column doesn't exist in the `business_roles` table yet. (should not be possible, but it's better be safe than sorry)
    if (!field_exists_in_table('default', 'business_roles')) {
        echo "Adding the `default` column to the `business_roles` table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `business_roles` ADD `default` tinyint(1) UNIQUE DEFAULT NULL;");
        $stmt->execute();
    }

    // It was already removed once, but the UI wasn't updated, so it was still possible to change, so now we're doing this along with the UI update
    $default_user_role = get_setting("default_user_role");
    if ($default_user_role) {
        echo "Setting the default role in the `business_roles` table.<br />\n";
        set_default_role($default_user_role);
        
        echo "Removing the 'default_user_role' setting from the `settings` table.<br />\n";
        $stmt = $db->prepare("DELETE FROM `settings` WHERE `name` = 'default_user_role';");
        $stmt->execute();
    }

    // Set last_update to the same value as submission_date if it is empty.
    echo "Set last_update to the same value as submission_date if it is empty.<br />\n";
    $stmt = $db->prepare("UPDATE `risks` SET `last_update` = `submission_date` WHERE `last_update` = '0000-00-00 00:00:00' OR `last_update` IS NULL");
    $stmt->execute();

    // To make sure page loads won't fail after the upgrade
    // as this session variable is not set by the previous version of the login logic
    $_SESSION['latest_version_app'] = latest_version('app');

    // Update the database version
    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";
}

/***************************************
 * FUNCTION: UPGRADE FROM 20231006-001 *
 ***************************************/
function upgrade_from_20231006001($db)
{
    // Database version to upgrade
    $version_to_upgrade = '20231006-001';

    // Database version upgrading to
    $version_upgrading_to = '20231103-001';

    echo "Beginning SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";

    // To make sure page loads won't fail after the upgrade
    // as this session variable is not set by the previous version of the login logic
    $_SESSION['latest_version_app'] = latest_version('app');

    // Update the database version
    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";
}

/***************************************
 * FUNCTION: UPGRADE FROM 20231103-001 *
 ***************************************/
function upgrade_from_20231103001($db)
{
    // Database version to upgrade
    $version_to_upgrade = '20231103-001';

    // Database version upgrading to
    $version_upgrading_to = '20240102-001';

    echo "Beginning SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";

    // To make sure page loads won't fail after the upgrade
    // as this session variable is not set by the previous version of the login logic
    $_SESSION['latest_version_app'] = latest_version('app');

    // Update the database version
    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";
}

/***************************************
 * FUNCTION: UPGRADE FROM 20240102-001 *
 ***************************************/
function upgrade_from_20240102001($db) {
    // Database version to upgrade
    $version_to_upgrade = '20240102-001';

    // Database version upgrading to
    $version_upgrading_to = '20240205-001';

    echo "Beginning SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";

    // Set last_update to the closure's date if the last_update is invalid or empty.
    echo "Fixing empty risk last update dates.<br />\n";
    $stmt = $db->prepare("
        UPDATE
            `risks` r
            LEFT JOIN `closures` c ON `c`.`id` = `r`.`close_id`
        SET
           `r`.`last_update` = `c`.`closure_date`
        WHERE
           `r`.`status`='Closed' AND (`r`.`last_update` = '0000-00-00 00:00:00' OR `r`.`last_update` IS NULL);
    ");
    $stmt->execute();

    // To make sure page loads won't fail after the upgrade
    // as this session variable is not set by the previous version of the login logic
    $_SESSION['latest_version_app'] = latest_version('app');

    // Update the database version
    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";
}

/***************************************
 * FUNCTION: UPGRADE FROM 20240205-001 *
 ***************************************/
function upgrade_from_20240205001($db) {
    // Database version to upgrade
    $version_to_upgrade = '20240205-001';

    // Database version upgrading to
    $version_upgrading_to = '20240315-001';

    echo "Beginning SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";

    // Add a timestamp and last_mfa_token field to the user_mfa table
    if (!field_exists_in_table("timestamp", "user_mfa"))
    {
        echo "Adding a field to track the MFA timestamp in the user_mfa table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `user_mfa` ADD timestamp int(11) DEFAULT NULL;");
        $stmt->execute();

        echo "Adding a field to track the last used MFA token in the user_mfa table.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `user_mfa` ADD `last_mfa_token` binary(60) DEFAULT NULL;");
        $stmt->execute();
    }

    // Create a table to track MFA attempts
    if (!table_exists("user_mfa_attempts"))
    {
        echo "Creating a table to track MFA attempts.<br />\n";
        $stmt = $db->prepare("
            CREATE TABLE IF NOT EXISTS `user_mfa_attempts` (
                `id` INT(11) NOT NULL AUTO_INCREMENT,
                `userid` INT(11) NOT NULL,
                `timestamp` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY(id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8;
        ");
        $stmt->execute();
    }

    // To make sure page loads won't fail after the upgrade
    // as this session variable is not set by the previous version of the login logic
    $_SESSION['latest_version_app'] = latest_version('app');

    // Update the database version
    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";
}

/***************************************
 * FUNCTION: UPGRADE FROM 20240315-001 *
 ***************************************/
function upgrade_from_20240315001($db)
{           
    // Database version to upgrade
    $version_to_upgrade = '20240315-001';
    
    // Database version upgrading to
    $version_upgrading_to = '20240318-001';
    
    echo "Beginning SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";

    // To make sure page loads won't fail after the upgrade
    // as this session variable is not set by the previous version of the login logic
    $_SESSION['latest_version_app'] = latest_version('app');
 
    // Update the database version
    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";
}

/***************************************
 * FUNCTION: UPGRADE FROM 20240318-001 *
 ***************************************/
function upgrade_from_20240318001($db)
{
    // Database version to upgrade
    $version_to_upgrade = '20240318-001';
    
    // Database version upgrading to
    $version_upgrading_to = '20240603-001';
    
    echo "Beginning SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";

    if (!index_exists_on_table('risk_scoring_CLASSIC_likelihood', 'risk_scoring')) {
        echo "Adding index 'risk_scoring_CLASSIC_likelihood' to table 'risk_scoring'.<br />\n";
        $stmt = $db->prepare("CREATE INDEX `risk_scoring_CLASSIC_likelihood` ON `risk_scoring`(`CLASSIC_likelihood`);");
        $stmt->execute();
    }
    if (!index_exists_on_table('risk_scoring_CLASSIC_impact', 'risk_scoring')) {
        echo "Adding index 'risk_scoring_CLASSIC_impact' to table 'risk_scoring'.<br />\n";
        $stmt = $db->prepare("CREATE INDEX `risk_scoring_CLASSIC_impact` ON `risk_scoring`(`CLASSIC_impact`);");
        $stmt->execute();
    }

    if (!index_exists_on_table('framework_controls_id_deleted', 'framework_controls')) {
        echo "Adding index 'framework_controls_id_deleted' to table 'framework_controls'.<br />\n";
        $stmt = $db->prepare("CREATE INDEX `framework_controls_id_deleted` ON `framework_controls`(`id`, `deleted`);");
        $stmt->execute();
    }
    if (!index_exists_on_table('framework_controls_deleted_id', 'framework_controls')) {
        echo "Adding index 'framework_controls_deleted_id' to table 'framework_controls'.<br />\n";
        $stmt = $db->prepare("CREATE INDEX `framework_controls_deleted_id` ON `framework_controls`(`deleted`, `id`);");
        $stmt->execute();
    }

    if (!index_exists_on_table('function', 'risk_catalog')) {
        echo "Adding index 'function' to table 'risk_catalog'.<br />\n";
        $stmt = $db->prepare("CREATE INDEX `function` ON `risk_catalog`(`function`);");
        $stmt->execute();
    }
    if (!index_exists_on_table('grouping', 'risk_catalog')) {
        echo "Adding index 'grouping' to table 'risk_catalog'.<br />\n";
        $stmt = $db->prepare("CREATE INDEX `grouping` ON `risk_catalog`(`grouping`);");
        $stmt->execute();
    }

    // Change the type of the 'risk_scoring' table's 'calculated_risk' column from float to double.
    change_float_column_to_double($db, 'risk_scoring', 'id', 'calculated_risk');

    // Change the type of the 'risk_scoring_history' table's 'calculated_risk' column from float to double.
    change_float_column_to_double($db, 'risk_scoring_history', 'id', 'calculated_risk');

    // Change the type of the 'residual_risk_scoring_history' table's 'residual_risk' column from float to double.
    change_float_column_to_double($db, 'residual_risk_scoring_history', 'id', 'residual_risk');

    // To make sure page loads won't fail after the upgrade
    // as this session variable is not set by the previous version of the login logic
    $_SESSION['latest_version_app'] = latest_version('app');
    
    // Update the database version
    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";
}

/***************************************
 * FUNCTION: UPGRADE FROM 20240603-001 *
 ***************************************/
function upgrade_from_20240603001($db)
{
    // Database version to upgrade
    $version_to_upgrade = '20240603-001';

    // Database version upgrading to
    $version_upgrading_to = '20240726-001';

    echo "Beginning SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";

    // Get the audit log entries
    echo "Adding new, closed and reopened risks to the risk scoring history table.<br />\n";
    $stmt = $db->prepare("SELECT timestamp, risk_id, message FROM audit_log;");
    $stmt->execute();
    $audit_logs = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Create the patterns to match for new, closed and reopened risks
    $new_pattern = "/^A new risk ID \"(?P<id>\d+)\" was submitted by username \"(?P<username>.*)\".*/";
    $closed_pattern = "/^Risk ID \"(?P<id>\d+)\" was marked as closed by username \"(?P<username>.*)\".*/";
    $reopened_pattern = "/^Risk ID \"(?P<id>\d+)\" was reopened by username \"(?P<username>.*)\".*/";

    // For each audit log entry
    foreach ($audit_logs as $log)
    {
        // Get the values
        $timestamp = $log['timestamp'];
        $risk_id = $log['risk_id'];
        $message = try_decrypt($log['message']);

        // Initialize the matches array
        $matches = [];

        // If the message is for opening a new risk
        if (preg_match($new_pattern, $message, $matches))
        {
            // Get the risk ID
            $risk_id = $matches['id'];
            $id = risk_parse_input_id($risk_id);

            // Update the risk scoring history with the new risk using the oldest score in the risk scoring history table
            $stmt = $db->prepare("INSERT INTO risk_scoring_history (`risk_id`, `calculated_risk`, `last_update`) SELECT rsh.risk_id, rsh.calculated_risk, :timestamp FROM risk_scoring_history rsh WHERE rsh.risk_id = :id ORDER BY rsh.last_update LIMIT 1;");
            $stmt->bindParam(":id", $id, PDO::PARAM_INT);
            $stmt->bindParam(":timestamp", $timestamp, PDO::PARAM_STR);
            $stmt->execute();

            // If no rows were inserted we didn't have any risk scoring history
            if ($stmt->rowCount() === 0)
            {
                // Update the risk scoring history for the reopened risk with the calculated risk instead
                $stmt = $db->prepare("INSERT INTO risk_scoring_history (`risk_id`, `calculated_risk`, `last_update`) SELECT r.id, rs.calculated_risk, :timestamp FROM risks r LEFT JOIN risk_scoring rs ON r.id = rs.id WHERE r.id=:id;");
                $stmt->bindParam(":id", $id, PDO::PARAM_INT);
                $stmt->bindParam(":timestamp", $timestamp, PDO::PARAM_STR);
                $stmt->execute();
            }
        }
        // If the message is for closing a risk
        else if (preg_match($closed_pattern, $message, $matches))
        {
            // Get the risk ID
            $risk_id = $matches['id'];
            $id = risk_parse_input_id($risk_id);

            // Update the risk scoring history with the closed risk using 0 as the score
            $stmt = $db->prepare("INSERT INTO risk_scoring_history (`risk_id`, `calculated_risk`, `last_update`) SELECT r.id, 0, :timestamp FROM risks r LEFT JOIN risk_scoring rs ON r.id = rs.id WHERE r.id = :id;");
            $stmt->bindParam(":id", $id, PDO::PARAM_INT);
            $stmt->bindParam(":timestamp", $timestamp, PDO::PARAM_STR);
            $stmt->execute();
        }
        // If the message is for reopening a risk
        else if (preg_match($reopened_pattern, $message, $matches))
        {
            // Get the risk ID
            $risk_id = $matches['id'];
            $id = risk_parse_input_id($risk_id);

            // Update the risk scoring history for the reopened risk
            $stmt = $db->prepare("INSERT INTO risk_scoring_history (`risk_id`, `calculated_risk`, `last_update`) SELECT r.id, rsh.calculated_risk, :timestamp FROM risks r LEFT JOIN risk_scoring_history rsh ON r.id=rsh.risk_id WHERE r.id=:id AND rsh.calculated_risk != 0 AND rsh.last_update < :timestamp ORDER BY rsh.last_update DESC LIMIT 1;");
            $stmt->bindParam(":id", $id, PDO::PARAM_INT);
            $stmt->bindParam(":timestamp", $timestamp, PDO::PARAM_STR);
            $stmt->execute();

            // If no rows were inserted we didn't have any risk scoring history
            if ($stmt->rowCount() === 0)
            {
                // Update the risk scoring history for the reopened risk with the calculated risk instead
                $stmt = $db->prepare("INSERT INTO risk_scoring_history (`risk_id`, `calculated_risk`, `last_update`) SELECT r.id, rs.calculated_risk, :timestamp FROM risks r LEFT JOIN risk_scoring rs ON r.id = rs.id WHERE r.id=:id;");
                $stmt->bindParam(":id", $id, PDO::PARAM_INT);
                $stmt->bindParam(":timestamp", $timestamp, PDO::PARAM_STR);
                $stmt->execute();
            }
        }
    }

    // Remove the highcharts delivery method from the settings table
    echo "Deleting the highcharts_delivery_method from the settings table.<br />\n";
    delete_setting("highcharts_delivery_method");

    // Remove the jquery delivery method from the settings table
    echo "Deleting the jquery_delivery_method from the settings table.<br />\n";
    delete_setting("jquery_delivery_method");

    // Remove the bootstrap delivery method from the settings table
    echo "Deleting the bootstrap_delivery_method from the settings table.<br />\n";
    delete_setting("bootstrap_delivery_method");

    // Remove unnecessary files
    echo "Removing unnecessary files.<br />\n";
    $remove_files = [
        realpath(__DIR__ . '/includes/highcharts.php'),
        realpath(__DIR__ . '/js/sorttable.js'),
        realpath(__DIR__ . '/js/jquery.blockUI.min.js'),
        realpath(__DIR__ . '/js/select2.min.js'),
        realpath(__DIR__ . '/css/select2.min.css'),
    ];

    foreach ($remove_files as $file)
    {
        // If the file exists
        if (file_exists($file))
        {
            // Remove the file
            unlink($file);
        }
    }

    // Compile the list of unnecessary directories
    echo "Removing unnecessary directories.<br />\n";
    $remove_directories = [
        realpath(__DIR__ . '/bootstrap'),
        realpath(__DIR__ . '/extras/authentication/toopher-php'),
        realpath(__DIR__ . '/vendor/duosecurity'),
        realpath(__DIR__ . '/vendor/eguilias'),
        realpath(__DIR__ . '/vendor/hellogerard'),
        realpath(__DIR__ . '/vendor/opis'),
        realpath(__DIR__ . '/vendor/raid-software'),
        realpath(__DIR__ . '/vendor/simplesamlphp/simplesamlphp/locales/no'),
        realpath(__DIR__ . '/vendor/simplesamlphp/simplesamlphp/modules/admin/locales/no'),
        realpath(__DIR__ . '/vendor/swiftmailer'),
        realpath(__DIR__ . '/vendor/tinymce'),
        realpath(__DIR__ . '/vendor/twbs'),
        realpath(__DIR__ . '/vendor/symfony/polyfill-iconv'),
        realpath(__DIR__ . '/vendor/symfony/polyfill-intl-idn'),
        realpath(__DIR__ . '/vendor/symfony/polyfill-php72'),
        realpath(__DIR__ . '/vendor/node_modules/highcharts'),
        realpath(__DIR__ . '/js/themes'),
    ];

    // Remove the unnecessary directories
    foreach ($remove_directories as $directory)
    {
        // If the directory exists
        if (is_dir($directory))
        {
            // Remove the directory
            delete_dir($directory);
        }
    }

    // Copy the nb files to the no directory
    recurse_copy(realpath(__DIR__ . '/vendor/simplesamlphp/simplesamlphp/locales/nb'), realpath(__DIR__ . '/vendor/simplesamlphp/simplesamlphp/locales/no'));
    recurse_copy(realpath(__DIR__ . '/vendor/simplesamlphp/simplesamlphp/modules/admin/locales/nb'), realpath(__DIR__ . '/vendor/simplesamlphp/simplesamlphp/modules/admin/locales/no'));

    // To make sure page loads won't fail after the upgrade
    // as this session variable is not set by the previous version of the login logic
    $_SESSION['latest_version_app'] = latest_version('app');

    // Update the database version
    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";
}

/***************************************
 * FUNCTION: UPGRADE FROM 20240726-001 *
 ***************************************/
function upgrade_from_20240726001($db)
{
    // Database version to upgrade
    $version_to_upgrade = '20240726-001';

    // Database version upgrading to
    $version_upgrading_to = '20240818-001';

    echo "Beginning SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";

    // To make sure page loads won't fail after the upgrade
    // as this session variable is not set by the previous version of the login logic
    $_SESSION['latest_version_app'] = latest_version('app');

    // Update the database version
    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";
}

/***************************************
 * FUNCTION: UPGRADE FROM 20240818-001 *
 ***************************************/
function upgrade_from_20240818001($db)
{
    // Database version to upgrade
    $version_to_upgrade = '20240818-001';

    // Database version upgrading to
    $version_upgrading_to = '20240819-001';

    echo "Beginning SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";

    // To make sure page loads won't fail after the upgrade
    // as this session variable is not set by the previous version of the login logic
    $_SESSION['latest_version_app'] = latest_version('app');

    // Update the database version
    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";
}

/***************************************
 * FUNCTION: UPGRADE FROM 20240819-001 *
 ***************************************/
function upgrade_from_20240819001($db)
{
    // Database version to upgrade
    $version_to_upgrade = '20240819-001';

    // Database version upgrading to
    $version_upgrading_to = '20240909-001';

    echo "Beginning SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";

    // Remove unnecessary files
    echo "Removing unnecessary files.<br />\n";
    $remove_files = [
        realpath(__DIR__ . '/js/colorpicker.js'),
    ];

    foreach ($remove_files as $file)
    {
        // If the file exists
        if (file_exists($file))
        {
            // Remove the file
            unlink($file);
        }
    }

    // Compile the list of unnecessary directories
    echo "Removing unnecessary directories.<br />\n";
    $remove_directories = [
        realpath(__DIR__ . '/vendor/components/underscore'),
        realpath(__DIR__ . '/vendor/composer/installers'),
        realpath(__DIR__ . '/vendor/moment'),
        realpath(__DIR__ . '/vendor/oomphinc'),
        realpath(__DIR__ . '/vendor/simplerisk/selectize.js'),
        realpath(__DIR__ . '/js/alerts'),
    ];

    // Remove the unnecessary directories
    foreach ($remove_directories as $directory)
    {
        // If the directory exists
        if (is_dir($directory))
        {
            // Remove the directory
            delete_dir($directory);
        }
    }

    // Delete the debug log file setting as we now send everything to the error log
    echo "Deleting the debug_log_file setting as it is no longer necessary.<br />\n";
    delete_setting("debug_log_file");

    // Create a new permission for Artificial Intelligence
    echo "Adding a new permission for Artificial Intelligence.<br />\n";
    $permission_groups_and_permissions = [
        'artificial_intelligence' => [
            'name' => 'Artificial Intelligence',
            'description' => 'Permissions for Artificial Intelligence',
            'order' => 7,
            'permissions' => [
                'ai_access' => [
                    'name' => 'Allow Access to "Artificial Intelligence" Menu',
                    'description' => 'This permission will allow the user to see the "Artificial Intelligence" menu in SimpleRisk.  Artificial Intelligence must be configured by an Administrator user under the "Configure" menu and actions taken under this menu must still have the appropriate permissions to do so.',
                    'order' => 1,
                ],
            ],
        ],
    ];
    add_new_permissions($permission_groups_and_permissions);

    // Create a debug_log table
    echo "Creating a debug_log table.<br />\n";
    $stmt = $db->prepare("
        CREATE TABLE IF NOT EXISTS `debug_log` (
            `id` INT(11) NOT NULL AUTO_INCREMENT,
            `message` TEXT,
            PRIMARY KEY (`id`),
            UNIQUE KEY `id` (`id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8 AUTO_INCREMENT=1;
    ");
    $stmt->execute();

    // Create a system token table
    echo "Creating a system_tokens table.<br />\n";
    $stmt = $db->prepare("
        CREATE TABLE IF NOT EXISTS `system_tokens` (
            `timestamp` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
            `token` varchar(100),
            PRIMARY KEY (`token`),
            UNIQUE KEY `id` (`token`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8;
    ");
    $stmt->execute();

    // To make sure page loads won't fail after the upgrade
    // as this session variable is not set by the previous version of the login logic
    $_SESSION['latest_version_app'] = latest_version('app');

    // Update the database version
    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";
}

/***************************************
 * FUNCTION: UPGRADE FROM 20240909-001 *
 ***************************************/
function upgrade_from_20240909001($db)
{
    // Database version to upgrade
    $version_to_upgrade = '20240909-001';

    // Database version upgrading to
    $version_upgrading_to = '20240923-001';

    echo "Beginning SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";

    // Create a temporary files table
    echo "Creating a temporary files table.<br />\n";
    $stmt = $db->prepare("
        CREATE TABLE IF NOT EXISTS `tmp_files` (
            `unique_name` VARCHAR(30) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NOT NULL,
            `name` VARCHAR(100) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NOT NULL,
            `type` varchar(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NOT NULL,
            `extension` varchar(10) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NOT NULL,
            `size` int NOT NULL,
            `timestamp` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
            `user` int NOT NULL,
            `content` longblob NOT NULL,
            `header_json` longblob DEFAULT NULL,
            `content_json` longblob DEFAULT NULL,
            PRIMARY KEY (`unique_name`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
    ");
    $stmt->execute();

    // Remove unnecessary files
    echo "Removing unnecessary files.<br />\n";
    $remove_files = [
        realpath(__DIR__ . '/management/print_view - Copy.php'),
        realpath(__DIR__ . '/management/close.php'),
        realpath(__DIR__ . '/assessments/questionnaire_audit.php'),
        realpath(__DIR__ . '/vendor/simplesamlphp/simplesamlphp/lib/_autoload.php'),
        realpath(__DIR__ . '/vendor/simplesamlphp/simplesamlphp/templates/status.twig')
    ];

    foreach ($remove_files as $file)
    {
        // If the file exists
        if (file_exists($file))
        {
            // Remove the file
            unlink($file);
        }
    }

    // Compile the list of unnecessary directories
    echo "Removing unnecessary directories.<br />\n";
    $remove_directories = [
        realpath(__DIR__ . '/js/easyui'),
    ];

    // Remove the unnecessary directories
    foreach ($remove_directories as $directory)
    {
        // If the directory exists
        if (is_dir($directory))
        {
            // Remove the directory
            delete_dir($directory);
        }
    }

    echo "Replacing symlinked simplesamlphp files.<br />\n";
    $from_file = realpath(__DIR__ . '/vendor/simplesamlphp/simplesamlphp/src/_autoload.php');
    $to_file = realpath(__DIR__ . '/vendor/simplesamlphp/simplesamlphp/lib/_autoload.php');
    if (file_exists($from_file) && !file_exists($to_file))
    {
        copy($from_file, $to_file);
    }
    $from_file = realpath(__DIR__ . '/vendor/simplesamlphp/simplesamlphp/templates/auth_status.twig');
    $to_file = realpath(__DIR__ . '/vendor/simplesamlphp/simplesamlphp/templates/status.twig');
    if (file_exists($from_file) && !file_exists($to_file))
    {
        copy($from_file, $to_file);
    }

    // Gathering the data that will be displayed unescaped and need to be sanitized
    $stmt = $db->prepare("SELECT `value`, `description`, `justification` FROM `document_exceptions` WHERE (`description` IS NOT NULL AND `description` <> '') OR (`justification` IS NOT NULL AND `justification` <> '');");
    $stmt->execute();
    $data_to_sanitize = $stmt->fetchAll(PDO::FETCH_ASSOC);

    if (!empty($data_to_sanitize)) {

        echo "Sanitizing document exception `description` and `justification` fields.<br />\n";
        foreach ($data_to_sanitize as $data) {

            $sql_parts = [];
            $values = [];

            if (!empty($data['description'])) {
                $purified_description = purify_html($data['description']);
                if ($purified_description !== $data['description']) {
                    $sql_parts []= "`description` = :description";
                    $values[':description'] = $purified_description;

                    // Log the data needed to be cleaned up
                    // Please note that it's removing unnecessary spaces and replaces certain entities with their UTF-8 counterparts
                    // so it's possible it's flagging strings that's not malicious
                    error_log("[Simplerisk Upgrade] Document exception description needs to be purified: " . json_encode($data['description']));
                }
            }

            if (!empty($data['justification'])) {
                $purified_justification = purify_html($data['justification']);
                if ($purified_justification !== $data['justification']) {
                    $sql_parts []= "`justification` = :justification";
                    $values[':justification'] = $purified_justification;

                    // Log the data needed to be cleaned up
                    // Please note that it's removing unnecessary spaces and replaces certain entities with their UTF-8 counterparts
                    // so it's possible it's flagging strings that's not malicious
                    error_log("[Simplerisk Upgrade] Document exception justification needs to be purified: " . json_encode($data['justification']));
                }
            }

            if (empty($sql_parts)) {
                continue;
            }

            // Save the sanitized data back to where it came from
            $stmt = $db->prepare("
                UPDATE
                    `document_exceptions`
                SET
                    " . implode(', ', $sql_parts) . "
                WHERE
                    `value` = :value;
            ");

            $values[":value"] = $data['value'];

            $stmt->execute($values);
        }
        echo "Sanitizing document exception data is done!<br />\n";
    }

    // To make sure page loads won't fail after the upgrade
    // as this session variable is not set by the previous version of the login logic
    $_SESSION['latest_version_app'] = latest_version('app');

    // Update the database version
    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";
}

/***************************************
 * FUNCTION: UPGRADE FROM 20240923-001 *
 ***************************************/
function upgrade_from_20240923001($db)
{
    // Database version to upgrade
    $version_to_upgrade = '20240923-001';

    // Database version upgrading to
    $version_upgrading_to = '20240927-001';

    echo "Beginning SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";

    // Compile the list of unnecessary directories
    echo "Removing unnecessary directories.<br />\n";
    $remove_directories = [
        realpath(__DIR__ . '/includes/Component_ZendEscaper'),
    ];

    // Remove the unnecessary directories
    foreach ($remove_directories as $directory)
    {
        // If the directory exists
        if (is_dir($directory))
        {
            // Remove the directory
            delete_dir($directory);
        }
    }

    // To make sure page loads won't fail after the upgrade
    // as this session variable is not set by the previous version of the login logic
    $_SESSION['latest_version_app'] = latest_version('app');

    // Update the database version
    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";
}

/***************************************
 * FUNCTION: UPGRADE FROM 20240927-001 *
 ***************************************/
function upgrade_from_20240927001($db)
{                       
    // Database version to upgrade
    $version_to_upgrade = '20240927-001'; 
                        
    // Database version upgrading to
    $version_upgrading_to = '20240930-001';
                
    echo "Beginning SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";
            
        
    // To make sure page loads won't fail after the upgrade
    // as this session variable is not set by the previous version of the login logic
    $_SESSION['latest_version_app'] = latest_version('app');
            
    // Update the database version
    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";
}

/***************************************
 * FUNCTION: UPGRADE FROM 20240930-001 *
 ***************************************/
function upgrade_from_20240930001($db)
{                       
    // Database version to upgrade
    $version_to_upgrade = '20240930-001'; 
                        
    // Database version upgrading to
    $version_upgrading_to = '20241106-001';
                
    echo "Beginning SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";
    
    // Change the custom_display_settings field in the user table to a TEXT type.
    if (field_exists_in_table('custom_display_settings', 'user')) {
        echo "Changing the custom_display_settings field in the user table to a TEXT type.<br />\n";
        $stmt = $db->prepare("
            ALTER TABLE 
                user 
            MODIFY 
                custom_display_settings TEXT;
        ");
        $stmt->execute();
    }

    // Change the custom_plan_mitigation_display_settings field in the user table to a TEXT type.
    if (field_exists_in_table('custom_plan_mitigation_display_settings', 'user')) {
        echo "Changing the custom_plan_mitigation_display_settings field in the user table to a TEXT type.<br />\n";
        $stmt = $db->prepare("
            ALTER TABLE 
                user 
            MODIFY 
                custom_plan_mitigation_display_settings TEXT;
        ");
        $stmt->execute();
    }

    // Change the custom_perform_reviews_display_settings field in the user table to a TEXT type.
    if (field_exists_in_table('custom_perform_reviews_display_settings', 'user')) {
        echo "Changing the custom_perform_reviews_display_settings field in the user table to a TEXT type.<br />\n";
        $stmt = $db->prepare("
            ALTER TABLE 
                user 
            MODIFY 
                custom_perform_reviews_display_settings TEXT;
        ");
        $stmt->execute();
    }

    // Change the custom_reviewregularly_display_settings field in the user table to a TEXT type.
    if (field_exists_in_table('custom_reviewregularly_display_settings', 'user')) {
        echo "Changing the custom_reviewregularly_display_settings field in the user table to a TEXT type.<br />\n";
        $stmt = $db->prepare("
            ALTER TABLE 
                user 
            MODIFY 
                custom_reviewregularly_display_settings TEXT;
        ");
        $stmt->execute();
    }

    // Change the custom_risks_and_issues_settings field in the user table to a TEXT type.
    if (field_exists_in_table('custom_risks_and_issues_settings', 'user')) {
        echo "Changing the custom_risks_and_issues_settings field in the user table to a TEXT type.<br />\n";
        $stmt = $db->prepare("
            ALTER TABLE 
                user 
            MODIFY 
                custom_risks_and_issues_settings TEXT;
        ");
        $stmt->execute();
    }

    // Change the custom_questionnaire_results_display_settings field in the user table to a TEXT type.
    if (field_exists_in_table('custom_questionnaire_results_display_settings', 'user')) {
        echo "Changing the custom_questionnaire_results_display_settings field in the user table to a TEXT type.<br />\n";
        $stmt = $db->prepare("
            ALTER TABLE 
                user 
            MODIFY 
                custom_questionnaire_results_display_settings TEXT;
        ");
        $stmt->execute();
    }

    // Change the graphical_display_settings field in the graphical_saved_selections table to a TEXT type.
    if (field_exists_in_table('graphical_display_settings', 'graphical_saved_selections')) {
        echo "Changing the graphical_display_settings field in the graphical_saved_selections table to a TEXT type.<br />\n";
        $stmt = $db->prepare("
            ALTER TABLE 
                graphical_saved_selections 
            MODIFY 
                graphical_display_settings TEXT;
        ");
        $stmt->execute();
    }
    
    // Remove unnecessary files
    echo "Removing unnecessary files.<br />\n";
    $remove_files = [
        realpath(__DIR__ . '/images/question-mark.png'),
    ];

    foreach ($remove_files as $file)
    {
        // If the file exists
        if (file_exists($file))
        {
            // Remove the file
            unlink($file);
        }
    }

    // To make sure page loads won't fail after the upgrade
    // as this session variable is not set by the previous version of the login logic
    $_SESSION['latest_version_app'] = latest_version('app');
            
    // Update the database version
    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";
}

/***************************************
 * FUNCTION: UPGRADE FROM 20241106-001 *
 ***************************************/
function upgrade_from_20241106001($db)
{
    // Database version to upgrade
    $version_to_upgrade = '20241106-001';

    // Database version upgrading to
    $version_upgrading_to = '20241113-001';

    echo "Beginning SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";

    // To make sure page loads won't fail after the upgrade
    // as this session variable is not set by the previous version of the login logic
    $_SESSION['latest_version_app'] = latest_version('app');

    // Update the database version
    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";
}

/***************************************
 * FUNCTION: UPGRADE FROM 20241113-001 *
 ***************************************/
function upgrade_from_20241113001($db) {
    // Database version to upgrade
    $version_to_upgrade = '20241113-001';

    // Database version upgrading to
    $version_upgrading_to = '20241209-001';

    echo "Beginning SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";

    if (!index_exists_on_table('risk_id_view_type', 'files')) {
        echo "Adding index 'risk_id_view_type' to table 'files'.<br />\n";
        $stmt = $db->prepare("ALTER TABLE `files` ADD INDEX `risk_id_view_type` (`risk_id`, `view_type`);");
        $stmt->execute();
    }

    // To make sure page loads won't fail after the upgrade
    // as this session variable is not set by the previous version of the login logic
    $_SESSION['latest_version_app'] = latest_version('app');

    // Update the database version
    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";
}

/***************************************
 * FUNCTION: UPGRADE FROM 20241209-001 *
 ***************************************/
function upgrade_from_20241209001($db) {
    // Database version to upgrade
    $version_to_upgrade = '20241209-001';

    // Database version upgrading to
    $version_upgrading_to = '20250326-001';

    echo "Beginning SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";

    if (!table_exists("layouts")) {
        // Create a table for the layouts
        echo "Creating the layouts table.<br />\n";
        $stmt = $db->prepare("
            CREATE TABLE IF NOT EXISTS `layouts` (
                `user_id` INT NOT NULL,
                `layout_name` VARCHAR(50) NOT NULL,
                `default` ENUM('1') DEFAULT NULL,
                `layout` TEXT NOT NULL,
                `created` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                `updated` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (`user_id`, `layout_name`),
                UNIQUE (`layout_name`, `default`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
        ");
        $stmt->execute();
    }         
    
    // Remove unnecessary files
    echo "Removing unnecessary files.<br />\n";
    $remove_files = [
        realpath(__DIR__ . '/scss/modules/_plan-projects.scss'),
    ];

    foreach ($remove_files as $file)
    {
        // If the file exists
        if (file_exists($file))
        {
            // Remove the file
            unlink($file);
        }
    }                                                                                                                                                                                                                                                                         

    // Update empty strings or null value to the default value for the custom_display_settings field in the user table
    if (field_exists_in_table('custom_display_settings', 'user')) {
        echo "Updating empty strings or null value to the default value for the custom_display_settings field in the user table.<br />\n";
        $stmt = $db->prepare('
            UPDATE
	            `user` u
            SET
	            `u`.`custom_display_settings` = \'["id","subject","calculated_risk","submission_date","mitigation_planned","management_review"]\'
            WHERE
                `u`.`custom_display_settings` IS NULL OR `u`.`custom_display_settings` = \'\';
        ');
        $stmt->execute();
    }

    // Update empty strings or null value to the default value for the custom_plan_mitigation_display_settings field in the user table
    if (field_exists_in_table('custom_plan_mitigation_display_settings', 'user')) {
        echo "Updating empty strings or null value to the default value for the custom_plan_mitigation_display_settings field in the user table.<br />\n";
        $stmt = $db->prepare('
            UPDATE
            	`user` u
            SET
	            `u`.`custom_plan_mitigation_display_settings` = \'{"risk_colums":[["id","1"],["risk_status","1"],["subject","1"],["calculated_risk","1"],["submission_date","1"],["closure_date","0"],["reference_id","0"],["regulation","0"],["control_number","0"],["location","0"],["source","0"],["category","0"],["team","0"],["additional_stakeholders","0"],["technology","0"],["owner","0"],["submitted_by","0"],["risk_tags","0"],["scoring_method","0"],["residual_risk","0"],["project","0"],["days_open","0"],["affected_assets","0"],["risk_assessment","0"],["additional_notes","0"],["risk_mapping","0"],["threat_mapping","0"]],"mitigation_colums":[["mitigation_planned","1"],["planning_strategy","0"],["planning_date","0"],["mitigation_effort","0"],["mitigation_cost","0"],["mitigation_owner","0"],["mitigation_team","0"],["mitigation_accepted","0"],["mitigation_date","0"],["mitigation_controls","0"],["current_solution","0"],["security_recommendations","0"],["security_requirements","0"]],"review_colums":[["management_review","1"],["review_date","0"],["next_review_date","0"],["next_step","0"],["comments","0"]]}\'
            WHERE
                `u`.`custom_plan_mitigation_display_settings` IS NULL OR `u`.`custom_plan_mitigation_display_settings` = \'\';
        ');
        $stmt->execute();
    }

    // Update empty strings or null value to the default value for the custom_perform_reviews_display_settings field in the user table
    if (field_exists_in_table('custom_perform_reviews_display_settings', 'user')) {
        echo "Updating empty strings or null value to the default value for the custom_perform_reviews_display_settings field in the user table.<br />\n";
        $stmt = $db->prepare('
            UPDATE
	            `user` u
            SET
	            `u`.`custom_perform_reviews_display_settings` = \'{"risk_colums":[["id","1"],["risk_status","1"],["subject","1"],["calculated_risk","1"],["submission_date","1"],["closure_date","0"],["reference_id","0"],["regulation","0"],["control_number","0"],["location","0"],["source","0"],["category","0"],["team","0"],["additional_stakeholders","0"],["technology","0"],["owner","0"],["submitted_by","0"],["risk_tags","0"],["scoring_method","0"],["residual_risk","0"],["project","0"],["days_open","0"],["affected_assets","0"],["risk_assessment","0"],["additional_notes","0"],["risk_mapping","0"],["threat_mapping","0"]],"mitigation_colums":[["mitigation_planned","1"],["planning_strategy","0"],["planning_date","0"],["mitigation_effort","0"],["mitigation_cost","0"],["mitigation_owner","0"],["mitigation_team","0"],["mitigation_accepted","0"],["mitigation_date","0"],["mitigation_controls","0"],["current_solution","0"],["security_recommendations","0"],["security_requirements","0"]],"review_colums":[["management_review","1"],["review_date","0"],["next_review_date","0"],["next_step","0"],["comments","0"]]}\'
            WHERE
                `u`.`custom_perform_reviews_display_settings` IS NULL OR `u`.`custom_perform_reviews_display_settings` = \'\';
        ');
        $stmt->execute();
    }

    // Update empty strings or null value to the default value for the custom_reviewregularly_display_settings field in the user table
    if (field_exists_in_table('custom_reviewregularly_display_settings', 'user')) {
        echo "Updating empty strings or null value to the default value for the custom_reviewregularly_display_settings field in the user table.<br />\n";
        $stmt = $db->prepare('
            UPDATE
	            `user` u
            SET
	            `u`.`custom_reviewregularly_display_settings` = \'{"risk_colums":[["id","1"],["risk_status","1"],["subject","1"],["calculated_risk","1"],["days_open","1"],["closure_date","0"],["reference_id","0"],["regulation","0"],["control_number","0"],["location","0"],["source","0"],["category","0"],["team","0"],["additional_stakeholders","0"],["technology","0"],["owner","0"],["submitted_by","0"],["risk_tags","0"],["scoring_method","0"],["residual_risk","0"],["submission_date","0"],["project","0"],["affected_assets","0"],["risk_assessment","0"],["additional_notes","0"],["risk_mapping","0"],["threat_mapping","0"]],"mitigation_colums":[["mitigation_planned","0"],["planning_strategy","0"],["planning_date","0"],["mitigation_effort","0"],["mitigation_cost","0"],["mitigation_owner","0"],["mitigation_team","0"],["mitigation_accepted","0"],["mitigation_date","0"],["mitigation_controls","0"],["current_solution","0"],["security_recommendations","0"],["security_requirements","0"]],"review_colums":[["management_review","0"],["review_date","0"],["next_step","0"],["next_review_date","1"],["comments","0"]]}\'
            WHERE
                `u`.`custom_reviewregularly_display_settings` IS NULL OR `u`.`custom_reviewregularly_display_settings` = \'\';
        ');
        $stmt->execute();
    }

    // Add a table to track user logins
    echo "Adding the table to track user logins.<br />\n";
    $stmt = $db->prepare("CREATE TABLE IF NOT EXISTS `user_login_history` (`id` int(11) AUTO_INCREMENT PRIMARY KEY, `user_id` int(11) NOT NULL, `timestamp` TIMESTAMP DEFAULT NOW(), `users` INT(11) NOT NULL, `risks` INT(11) NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8;");
    $stmt->execute();
    
    // To make sure page loads won't fail after the upgrade
    // as this session variable is not set by the previous version of the login logic
    $_SESSION['latest_version_app'] = latest_version('app');

    // Update the database version
    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";
}

/***************************************
 * FUNCTION: UPGRADE FROM 20250326-001 *
 ***************************************/
function upgrade_from_20250326001($db) {
    // Database version to upgrade
    $version_to_upgrade = '20250326-001';

    // Database version upgrading to
    $version_upgrading_to = '20250411-001';

    echo "Beginning SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";

    // To make sure page loads won't fail after the upgrade
    // as this session variable is not set by the previous version of the login logic
    $_SESSION['latest_version_app'] = latest_version('app');

    // Update the database version
    update_database_version($db, $version_to_upgrade, $version_upgrading_to);
    echo "Finished SimpleRisk database upgrade from version " . $version_to_upgrade . " to version " . $version_upgrading_to . "<br />\n";
}

/******************************
 * FUNCTION: UPGRADE DATABASE *
 ******************************/
function upgrade_database()
{
    global $escaper;

    // Connect to the database
    $db = db_open();

    // If the grant check for the database user is successful
    if (check_grants($db))
    {
        // Get the current application and database versions
        $app_version = current_version("app");
        $db_version = current_version("db");
        
        // If the application version is not the same as the database version
        if ($app_version != $db_version)
        {
            // Get the upgrade function to call for this release version
            $release_function_name = get_database_upgrade_function_for_release($db_version);

            // If a release function name was provided
            if ($release_function_name != false)
            {
                // If the release function exists
                if (function_exists($release_function_name))
                {
                    // Call the release function
                    call_user_func($release_function_name, $db);

                    // Recursively run the database upgrade for the next release
                    upgrade_database();

		            // If the composer.json file exists
                    $file = realpath(__DIR__ . '/../composer.json');
                    if (file_exists($file))
                    {
                        // If we successfully deleted the file
                        if (delete_file($file))
                        {
                            echo "Deleted the composer.json file.<br />\n";
                        }
                    }

                    // If the composer.lock file exists
                    $file = realpath(__DIR__ . '/../composer.lock');
                    if (file_exists($file))
                    {
                        // If we successfully deleted the file
                        if (delete_file($file))
                        {
                            echo "Deleted the composer.lock file.<br />\n";
                        }
                    }

		            // If the installed.json file exists
                    $file = realpath(__DIR__ . '/../vendor/composer/installed.json');
                    if (file_exists($file))
                    {
                        // If we successfully deleted the file
                        if (delete_file($file))
                        {
                            echo "Deleted the installed.json file.<br />\n";
                        }
                    }
                }
                else echo "The specified database upgrade function could not be found.<br />\n";
            }
            else echo "Unable to find an upgrade function for the current SimpleRisk database version.<br />\n";
        }
        // The application and database are updated to the same version
        else
        {
            echo "You are currently running the version of the SimpleRisk database that goes along with your application version.<br />\n";
        }
    }
    // If the grant check was not successful
    else
    {
        echo "A check of your database user privileges found that one or more of the necessary grants were missing.  Please ensure that you have granted SELECT, INSERT, UPDATE, DELETE, CREATE, DROP, ALTER, REFERENCES AND INDEX permissions to the '" . $escaper->escapeHtml(DB_USERNAME) . "' user.<br />\n";
    }

    // Disconnect from the database
    db_close($db);
}

/*****************************************
 * FUNCTION: DISPLAY CACHE CLEAR WARNING *
 *****************************************/
function display_cache_clear_warning()
{
	global $lang;
	global $escaper;

	echo "
        <image class='m-r-10' src='../images/exclamation_warning.png' width='30' height='30' />
        <span>" . $escaper->escapeHtml($lang['CacheClearWarning']) . "</span>
    ";
}

/*******************************************************
 * FUNCTION: GET DATABASE UPGRADE FUNCTION FOR RELEASE *
 *******************************************************/
function get_database_upgrade_function_for_release($release)
{
	global $releases;

	// If the release is in the releases array
	if (in_array($release, $releases))
	{
		// Remove the hyphen from the release
		$release = str_replace("-", "", $release);

		// Get the release function name
		$release_function_name = "upgrade_from_" . $release;

		// Return the release function name
		return $release_function_name;
	}
	// The release is not a valid release
	else return false;
}

?>
