<?php
/**
 * Phase 0 test-database bootstrap and safety guard.
 *
 * Mutation-heavy tests MUST run with:
 *   DB_DATABASE=mbrisk_test123
 *
 * The guard refuses to run against any other database.
 */

require_once realpath(__DIR__ . '/../includes/functions.php');

const TEST_DB_NAME = 'mbrisk_test123';

if (!function_exists('test_db_guard')) {
    function test_db_guard(): void
    {
        if (DB_DATABASE !== TEST_DB_NAME) {
            fwrite(STDERR, "TEST SAFETY FAILURE: mutation test attempted against '" . DB_DATABASE . "'. "
                . "Set DB_DATABASE=" . TEST_DB_NAME . " and use the isolated test database.\n");
            exit(1);
        }
    }
}

if (!function_exists('test_db_reset')) {
    /**
     * Reset the isolated test database to schema-only + minimal synthetic
     * reference data. This function must never be used against mbriskdata.
     */
    function test_db_reset(): void
    {
        test_db_guard();
        $db = db_open();

        try {
            $db->exec('SET FOREIGN_KEY_CHECKS=0');

            $tables = $db->query("
                SELECT TABLE_NAME
                FROM information_schema.TABLES
                WHERE TABLE_SCHEMA = DATABASE()
                  AND TABLE_TYPE = 'BASE TABLE'
                ORDER BY TABLE_NAME
            ")->fetchAll(PDO::FETCH_COLUMN) ?: [];

            foreach ($tables as $table) {
                if (!preg_match('/^[A-Za-z0-9_]+$/', $table)) {
                    continue;
                }
                $db->exec("TRUNCATE TABLE `{$table}`");
            }

            $db->exec('SET FOREIGN_KEY_CHECKS=1');
        } finally {
            db_close($db);
        }

        test_db_seed_reference();
    }
}

if (!function_exists('test_db_seed_reference')) {
    function test_db_seed_reference(): void
    {
        test_db_guard();
        $db = db_open();

        try {
            $roles = [
                ['GLOBAL_ADMIN', 'GLOBAL_ADMIN', 1],
                ['RISK_TEAM', 'RISK_TEAM', 0],
                ['TEAM_LEAD', 'TEAM_LEAD', 0],
                ['CENTER_DIRECTOR', 'CENTER_DIRECTOR', 0],
                ['AUDITOR', 'AUDITOR', 0],
                ['risk_approver_l2', 'risk_approver_l2', 0],
            ];
            $stmt = $db->prepare("
                INSERT INTO roles (name, slug, type, is_system_admin, is_default, is_active, is_assignable)
                VALUES (:name, :slug, 'business_role', :system_admin, 0, 1, 1)
                ON DUPLICATE KEY UPDATE name = VALUES(name)
            ");
            foreach ($roles as [$name, $slug, $systemAdmin]) {
                $stmt->execute([
                    ':name' => $name,
                    ':slug' => $slug,
                    ':system_admin' => $systemAdmin,
                ]);
            }

            // Synthetic test actor used by fixtures. Never a real business user.
            $stmt = $db->prepare("
                INSERT INTO `user`
                    (`value`, `enabled`, `lockout`, `type`, `username`, `name`, `email`,
                     `salt`, `password`, `role_id`, `admin`, `multi_factor`, `change_password`)
                VALUES
                    (9, 1, 0, 'simplerisk', 'phase0_test_admin', 'Phase 0 Test Admin', 'phase0-test@example.invalid',
                     NULL, REPEAT('x', 60), 1, 1, 0, 0)
                ON DUPLICATE KEY UPDATE `name` = VALUES(`name`)
            ");
            $stmt->execute();
        } finally {
            db_close($db);
        }
    }
}

if (!function_exists('test_db_insert_block')) {
    function test_db_insert_block(int $id, string $name = 'PHASE0 TEST BLOCK', string $prefix = 'P0BLK'): int
    {
        test_db_guard();
        $db = db_open();
        try {
            $stmt = $db->prepare("
                INSERT INTO centers (id, name, unit_type, parent_center_id, prefix)
                VALUES (:id, :name, 'BLOCK', NULL, :prefix)
            ");
            $stmt->execute([':id' => $id, ':name' => $name, ':prefix' => $prefix]);
            return $id;
        } finally {
            db_close($db);
        }
    }
}

if (!function_exists('test_db_insert_center')) {
    function test_db_insert_center(int $id, int $parentId, string $name = 'PHASE0 TEST CENTER', string $prefix = 'P0CTR'): int
    {
        test_db_guard();
        $db = db_open();
        try {
            $stmt = $db->prepare("
                INSERT INTO centers (id, name, unit_type, parent_center_id, prefix)
                VALUES (:id, :name, 'CENTER', :parent_id, :prefix)
            ");
            $stmt->execute([':id' => $id, ':name' => $name, ':parent_id' => $parentId, ':prefix' => $prefix]);
            return $id;
        } finally {
            db_close($db);
        }
    }
}

if (!function_exists('test_db_insert_team')) {
    function test_db_insert_team(int $id, int $centerId, string $name = 'PHASE0 TEST TEAM'): int
    {
        test_db_guard();
        $db = db_open();
        try {
            $stmt = $db->prepare("INSERT INTO team (value, name, center_id) VALUES (:id, :name, :center_id)");
            $stmt->execute([':id' => $id, ':name' => $name, ':center_id' => $centerId]);
            return $id;
        } finally {
            db_close($db);
        }
    }
}

if (!function_exists('test_db_insert_risk')) {
    function test_db_insert_risk(int $teamId, int $centerId, string $subject, int $ownerId = 9): int
    {
        test_db_guard();
        $db = db_open();
        try {
            $stmt = $db->prepare("
                INSERT INTO risks
                    (status, subject, source, category, owner, assessment, notes,
                     team_id, center_id, calculation_method, submitted_by,
                     submission_date, last_update, risk_catalog_mapping, threat_catalog_mapping)
                VALUES
                    ('New', :subject, 1, 1, :owner, '', '',
                     :team_id, :center_id, 'LI_BASED', :owner,
                     NOW(), NOW(), '', '')
            ");
            $stmt->execute([
                ':subject' => $subject,
                ':owner' => $ownerId,
                ':team_id' => $teamId,
                ':center_id' => $centerId,
            ]);
            return (int) $db->lastInsertId();
        } finally {
            db_close($db);
        }
    }
}

if (!function_exists('test_db_insert_cycle')) {
    function test_db_insert_cycle(int $id, int $centerId, string $centerName = 'PHASE0 TEST CENTER'): int
    {
        test_db_guard();
        $db = db_open();
        try {
            $stmt = $db->prepare("
                INSERT INTO risk_review_cycles
                    (id, cycle_name, year, center_id, center_name, status, created_by_user_id, created_by_username)
                VALUES
                    (:id, :name, 2026, :center_id, :center_name, 'Draft', 9, 'phase0_test_admin')
            ");
            $stmt->execute([
                ':id' => $id,
                ':name' => 'PHASE0 TEST CYCLE',
                ':center_id' => $centerId,
                ':center_name' => $centerName,
            ]);
            return $id;
        } finally {
            db_close($db);
        }
    }
}

if (!function_exists('test_db_cleanup_synthetic')) {
    function test_db_cleanup_synthetic(): void
    {
        test_db_guard();
        $db = db_open();
        try {
            $db->exec('SET FOREIGN_KEY_CHECKS=0');
            $syntheticDeletes = [
                'risks' => 'id >= 900000',
                'team' => 'value >= 900000',
                'centers' => 'id >= 900000',
                'risk_review_cycles' => 'id >= 900000',
                'risk_deletion_jobs' => "operation_id LIKE 'PHASE0-%'",
                'audit_log' => "operation_id LIKE 'PHASE0-%'",
            ];
            foreach ($syntheticDeletes as $table => $where) {
                if (table_exists($table)) {
                    $db->exec("DELETE FROM `{$table}` WHERE {$where}");
                }
            }
            $db->exec('SET FOREIGN_KEY_CHECKS=1');
        } finally {
            db_close($db);
        }
    }
}

if (PHP_SAPI === 'cli' && isset($argv[0]) && realpath($argv[0]) === realpath(__FILE__)) {
    test_db_reset();
    echo "Test database reset: " . DB_DATABASE . " (synthetic roles/user only)\n";
}
