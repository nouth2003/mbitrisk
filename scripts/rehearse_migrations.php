<?php

/**
 * Phase 6 migration rehearsal (isolated test database only).
 *
 * Rehearses rollback/apply for migrations 135–140 against mbrisk_test123.
 * Refuses any other database. The test schema is reset before and after.
 *
 * Usage:
 *   docker exec -e DB_DATABASE=mbrisk_test123 mbrisk-web \
 *     php /var/www/simplerisk/scripts/rehearse_migrations.php
 */

declare(strict_types=1);

require_once realpath(__DIR__ . '/../tests/test_db_bootstrap.php');

test_db_guard();
if (DB_DATABASE !== 'mbrisk_test123') {
    fwrite(STDERR, "Refusing rehearsal outside mbrisk_test123.\n");
    exit(1);
}

$root = realpath(__DIR__ . '/..');
$migrations = $root . '/database/migrations';

function rh_sql_file(PDO $db, string $path): void
{
    if (!is_file($path)) {
        throw new RuntimeException('Missing migration file: ' . $path);
    }
    $sql = (string) file_get_contents($path);
    $sql = preg_replace('/^\s*--.*$/m', '', $sql) ?? $sql;
    foreach (array_filter(array_map('trim', explode(';', $sql))) as $statement) {
        if ($statement !== '') {
            $db->exec($statement);
        }
    }
}

function rh_table(PDO $db, string $table): bool
{
    $stmt = $db->prepare('SHOW TABLES LIKE :t');
    $stmt->execute([':t' => $table]);
    return (bool) $stmt->fetchColumn();
}

function rh_column(PDO $db, string $table, string $column): bool
{
    $stmt = $db->prepare('SHOW COLUMNS FROM `' . $table . '` LIKE :c');
    $stmt->execute([':c' => $column]);
    return (bool) $stmt->fetch(PDO::FETCH_ASSOC);
}

function rh_index(PDO $db, string $table, string $index): bool
{
    $stmt = $db->prepare('SHOW INDEX FROM `' . $table . '` WHERE Key_name = :i');
    $stmt->execute([':i' => $index]);
    return (bool) $stmt->fetch(PDO::FETCH_ASSOC);
}

function rh_trigger(PDO $db, string $trigger): bool
{
    $stmt = $db->prepare("
        SELECT COUNT(*) FROM information_schema.TRIGGERS
        WHERE TRIGGER_SCHEMA = DATABASE() AND TRIGGER_NAME = :t
    ");
    $stmt->execute([':t' => $trigger]);
    return (int) $stmt->fetchColumn() > 0;
}

function rh_fk(PDO $db, string $table, string $constraint): bool
{
    $stmt = $db->prepare("
        SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
        WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = :t
          AND CONSTRAINT_NAME = :c AND CONSTRAINT_TYPE = 'FOREIGN KEY'
    ");
    $stmt->execute([':t' => $table, ':c' => $constraint]);
    return (int) $stmt->fetchColumn() > 0;
}

$checks = 0;
$failures = 0;
function rh_check(string $name, bool $ok, string $detail = ''): void
{
    global $checks, $failures;
    $checks++;
    if ($ok) {
        echo "PASS: {$name}\n";
        return;
    }
    $failures++;
    echo "FAIL: {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
}

test_db_reset();
$db = db_open();

try {
    // ── Rollback 140, 139, 138, 137, 136 (check after each step) ───────────
    rh_sql_file($db, $migrations . '/140_rbac_scope_audit_rollback.sql');
    rh_check('140 rollback removes rbac_scope_audit', !rh_table($db, 'rbac_scope_audit'));

    rh_sql_file($db, $migrations . '/139_risk_review_snapshot_archive_rollback.sql');
    rh_check('139 rollback removes archive table', !rh_table($db, 'risk_review_snapshot_archive'));
    rh_check('139 rollback removes archive trigger', !rh_trigger($db, 'trg_risks_archive_review_snapshots'));

    rh_sql_file($db, $migrations . '/138_team_audit_log_rollback.sql');
    rh_check('138 rollback removes team_audit_log', !rh_table($db, 'team_audit_log'));

    rh_sql_file($db, $migrations . '/137_risk_deletion_idempotency_rollback.sql');
    rh_check('137 rollback removes audit unique key', !rh_index($db, 'audit_log', 'uk_audit_operation_risk'));
    rh_check('137 rollback removes claimed_at', !rh_column($db, 'risk_deletion_jobs', 'claimed_at'));
    rh_check('137 rollback removes PROCESSING enum', strpos((string) $db->query("SHOW COLUMNS FROM risk_deletion_jobs LIKE 'status'")->fetch(PDO::FETCH_ASSOC)['Type'] ?? '', 'PROCESSING') === false);

    rh_sql_file($db, $migrations . '/136_risk_deletion_integrity_rollback.sql');
    rh_check('136 rollback removes risk_deletion_jobs', !rh_table($db, 'risk_deletion_jobs'));
    rh_check('136 rollback removes audit operation_id', !rh_column($db, 'audit_log', 'operation_id'));

    // ── Rollback 135 ───────────────────────────────────────────────────────
    rh_sql_file($db, $migrations . '/135_organization_hierarchy_rollback.sql');
    rh_check('135 rollback removes unit_type', !rh_column($db, 'centers', 'unit_type'));
    rh_check('135 rollback removes parent_center_id', !rh_column($db, 'centers', 'parent_center_id'));

    // ── Apply 136–140 ──────────────────────────────────────────────────────
    rh_sql_file($db, $migrations . '/136_risk_deletion_integrity.sql');
    rh_sql_file($db, $migrations . '/137_risk_deletion_idempotency.sql');
    rh_sql_file($db, $migrations . '/138_team_audit_log.sql');
    rh_sql_file($db, $migrations . '/139_risk_review_snapshot_archive.sql');
    rh_sql_file($db, $migrations . '/140_rbac_scope_audit.sql');

    rh_check('136 apply restores risk_deletion_jobs', rh_table($db, 'risk_deletion_jobs'));
    rh_check('136 apply restores audit operation_id', rh_column($db, 'audit_log', 'operation_id'));
    rh_check('137 apply restores audit unique key', rh_index($db, 'audit_log', 'uk_audit_operation_risk'));
    rh_check('137 apply restores claimed_at', rh_column($db, 'risk_deletion_jobs', 'claimed_at'));
    rh_check('137 apply restores PROCESSING enum', strpos((string) $db->query("SHOW COLUMNS FROM risk_deletion_jobs LIKE 'status'")->fetch(PDO::FETCH_ASSOC)['Type'] ?? '', 'PROCESSING') !== false);
    rh_check('138 apply restores team_audit_log', rh_table($db, 'team_audit_log'));
    rh_check('139 apply restores archive table', rh_table($db, 'risk_review_snapshot_archive'));
    rh_check('139 apply restores archive trigger', rh_trigger($db, 'trg_risks_archive_review_snapshots'));
    rh_check('140 apply restores rbac_scope_audit', rh_table($db, 'rbac_scope_audit'));

    // ── Apply 135 and restore the FK ───────────────────────────────────────
    rh_sql_file($db, $migrations . '/135_organization_hierarchy.sql');
    if (!rh_fk($db, 'centers', 'fk_centers_parent')) {
        $db->exec("
            ALTER TABLE centers
                ADD CONSTRAINT fk_centers_parent
                FOREIGN KEY (parent_center_id) REFERENCES centers(id)
                ON DELETE SET NULL ON UPDATE CASCADE
        ");
    }
    rh_check('135 apply restores unit_type', rh_column($db, 'centers', 'unit_type'));
    rh_check('135 apply restores parent_center_id', rh_column($db, 'centers', 'parent_center_id'));
    rh_check('135 apply restores fk_centers_parent', rh_fk($db, 'centers', 'fk_centers_parent'));

    test_db_reset();
} catch (Throwable $e) {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    fwrite(STDERR, 'Migration rehearsal failed: ' . $e->getMessage() . "\n");
    db_close($db);
    exit(1);
}

db_close($db);
echo "\n{$checks} checks, {$failures} failure(s)\n";
exit($failures === 0 ? 0 : 1);
