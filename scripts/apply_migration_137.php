#!/usr/bin/env php
<?php

/**
 * Apply migration 137 — DB-enforced Risk deletion audit idempotency and
 * atomic job claims.
 *
 * Usage:
 *   php scripts/apply_migration_137.php --dry-run
 *   php scripts/apply_migration_137.php --apply
 *
 * Inside Docker:
 *   docker exec mbrisk-web php /var/www/simplerisk/scripts/apply_migration_137.php --dry-run
 *   docker exec -e DB_DATABASE=mbrisk_test123 mbrisk-web \
 *     php /var/www/simplerisk/scripts/apply_migration_137.php --apply
 *
 * The script never deletes audit or job rows. If duplicate
 * (operation_id, risk_id) audit rows exist, it stops and reports them.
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
$columnInfo = static function (PDO $db, string $table, string $column): ?array {
    $stmt = $db->prepare('SHOW COLUMNS FROM `' . $table . '` LIKE :column');
    $stmt->execute([':column' => $column]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
};
$indexExists = static function (PDO $db, string $table, string $index): bool {
    $stmt = $db->prepare('SHOW INDEX FROM `' . $table . '` WHERE Key_name = :index');
    $stmt->execute([':index' => $index]);
    return (bool) $stmt->fetch(PDO::FETCH_ASSOC);
};

try {
    if (!$tableExists($db, 'risk_deletion_jobs') || !$tableExists($db, 'audit_log')) {
        fwrite(STDERR, "Migration 137 requires risk_deletion_jobs and audit_log. Run migration 136 first.\n");
        db_close($db);
        exit(1);
    }

    $statusColumn = $columnInfo($db, 'risk_deletion_jobs', 'status');
    $statusType = (string) ($statusColumn['Type'] ?? '');
    $hasProcessingStatus = strpos($statusType, "'PROCESSING'") !== false;

    $hasUniqueAuditKey = $indexExists($db, 'audit_log', 'uk_audit_operation_risk');
    $hasClaimedAt = $columnInfo($db, 'risk_deletion_jobs', 'claimed_at') !== null;
    $hasClaimedBy = $columnInfo($db, 'risk_deletion_jobs', 'claimed_by') !== null;
    $hasClaimIndex = $indexExists($db, 'risk_deletion_jobs', 'idx_risk_deletion_claim');

    if (!$hasUniqueAuditKey) {
        $duplicateGroups = (int) $db->query("
            SELECT COUNT(*) FROM (
                SELECT operation_id, risk_id
                FROM audit_log
                WHERE operation_id IS NOT NULL
                GROUP BY operation_id, risk_id
                HAVING COUNT(*) > 1
            ) duplicate_groups
        ")->fetchColumn();

        if ($duplicateGroups > 0) {
            fwrite(STDERR, "Migration 137 blocked: {$duplicateGroups} duplicate (operation_id, risk_id) audit group(s) exist.\n");
            $stmt = $db->query("
                SELECT operation_id, risk_id, COUNT(*) AS duplicate_count
                FROM audit_log
                WHERE operation_id IS NOT NULL
                GROUP BY operation_id, risk_id
                HAVING COUNT(*) > 1
                ORDER BY duplicate_count DESC, operation_id ASC
                LIMIT 20
            ");
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
                fwrite(STDERR, sprintf(
                    "  operation_id=%s risk_id=%d rows=%d\n",
                    (string) $row['operation_id'],
                    (int) $row['risk_id'],
                    (int) $row['duplicate_count']
                ));
            }
            fwrite(STDERR, "No changes applied. Deduplicate with an approved backup, then re-run.\n");
            db_close($db);
            exit(1);
        }
    }

    $actions = [];
    if (!$hasUniqueAuditKey) {
        $actions[] = 'add audit_log unique key uk_audit_operation_risk (operation_id, risk_id)';
    }
    if (!$hasProcessingStatus) {
        $actions[] = 'add PROCESSING to risk_deletion_jobs.status enum';
    }
    if (!$hasClaimedAt) {
        $actions[] = 'add risk_deletion_jobs.claimed_at';
    }
    if (!$hasClaimedBy) {
        $actions[] = 'add risk_deletion_jobs.claimed_by';
    }
    if (!$hasClaimIndex) {
        $actions[] = 'add risk_deletion_jobs claim index';
    }

    if (empty($actions)) {
        echo "Migration 137: already applied\n";
        db_close($db);
        exit(0);
    }

    echo "Migration 137 planned actions:\n - " . implode("\n - ", $actions) . "\n";
    if (!$apply) {
        echo "DRY-RUN: no changes applied. Re-run with --apply.\n";
        db_close($db);
        exit(0);
    }

    if (!$hasUniqueAuditKey) {
        $db->exec("ALTER TABLE audit_log ADD UNIQUE KEY uk_audit_operation_risk (operation_id, risk_id)");
        echo "Added audit_log unique key uk_audit_operation_risk\n";
    }

    if (!$hasProcessingStatus) {
        $db->exec("
            ALTER TABLE risk_deletion_jobs
            MODIFY COLUMN status ENUM(
                'PENDING',
                'PROCESSING',
                'DELETED',
                'DELETED_AUDIT_PENDING',
                'DELETED_CLEANUP_PENDING',
                'COMPLETED',
                'FAILED_ROLLED_BACK',
                'REJECTED_SCOPE',
                'BLOCKED_DEPENDENCIES'
            ) NOT NULL DEFAULT 'PENDING'
        ");
        echo "Added PROCESSING to risk_deletion_jobs.status\n";
    }

    if (!$hasClaimedAt) {
        $db->exec("ALTER TABLE risk_deletion_jobs ADD COLUMN claimed_at DATETIME NULL AFTER last_error");
        echo "Added risk_deletion_jobs.claimed_at\n";
    }

    if (!$hasClaimedBy) {
        $db->exec("ALTER TABLE risk_deletion_jobs ADD COLUMN claimed_by VARCHAR(64) NULL AFTER claimed_at");
        echo "Added risk_deletion_jobs.claimed_by\n";
    }

    if (!$hasClaimIndex) {
        $db->exec("ALTER TABLE risk_deletion_jobs ADD KEY idx_risk_deletion_claim (status, claimed_at)");
        echo "Added risk_deletion_jobs claim index\n";
    }

    // Verify the post-conditions so a partial apply is not reported as success.
    $statusAfter = $columnInfo($db, 'risk_deletion_jobs', 'status');
    $ok = $indexExists($db, 'audit_log', 'uk_audit_operation_risk')
        && strpos((string) ($statusAfter['Type'] ?? ''), "'PROCESSING'") !== false
        && $columnInfo($db, 'risk_deletion_jobs', 'claimed_at') !== null
        && $columnInfo($db, 'risk_deletion_jobs', 'claimed_by') !== null
        && $indexExists($db, 'risk_deletion_jobs', 'idx_risk_deletion_claim');

    if (!$ok) {
        fwrite(STDERR, "Migration 137 verification failed after apply.\n");
        db_close($db);
        exit(1);
    }
} catch (Throwable $e) {
    fwrite(STDERR, 'Migration 137 failed: ' . $e->getMessage() . "\n");
    db_close($db);
    exit(1);
}

echo "Migration 137 complete\n";
db_close($db);
exit(0);
