<?php

/**
 * Enterprise RBAC governance — model freeze, audit retention, append-only audit tables.
 */

declare(strict_types=1);

if (!defined('RBAC_MODEL_FROZEN')) {
    $v = getenv('RBAC_MODEL_FROZEN');
    define(
        'RBAC_MODEL_FROZEN',
        $v !== false && $v !== '' && filter_var($v, FILTER_VALIDATE_BOOLEAN)
    );
}

if (!defined('RBAC_AUDIT_RETENTION_DAYS')) {
    $v = getenv('RBAC_AUDIT_RETENTION_DAYS');
    define(
        'RBAC_AUDIT_RETENTION_DAYS',
        $v !== false && $v !== '' ? max(90, (int) $v) : 90
    );
}

/**
 * CLI migration / remediation scripts may mutate role_permissions when model is frozen.
 */
function rbac_governance_migration_context_active(): bool
{
    if (getenv('RBAC_GOVERNANCE_MIGRATION') === '1') {
        return true;
    }
    global $argv;

    return is_array($argv ?? null) && in_array('--governance-migration', $argv, true);
}

/**
 * @return never
 */
function rbac_governance_deny_script_mutation(string $script): void
{
    fwrite(
        STDERR,
        "[RBAC_GOVERNANCE] Model is frozen. Run with --governance-migration or RBAC_GOVERNANCE_MIGRATION=1\n"
        . "Script: {$script}\n"
    );
    exit(2);
}

/**
 * Block ad-hoc CLI scripts from mutating RBAC tables when frozen (admin UI still allowed).
 */
function rbac_governance_assert_script_may_mutate(string $script): void
{
    if (!RBAC_MODEL_FROZEN || rbac_governance_migration_context_active()) {
        return;
    }
    rbac_governance_deny_script_mutation($script);
}

/**
 * Block direct catalog changes to `permissions` when frozen (admin role editor uses role_permissions).
 */
function rbac_governance_assert_permissions_catalog_mutation(string $context): void
{
    if (!RBAC_MODEL_FROZEN || rbac_governance_migration_context_active()) {
        return;
    }

    throw new RuntimeException(
        'RBAC permission catalog is frozen. Use Admin → Roles or an approved migration script (--governance-migration). Context: '
        . $context
    );
}

/**
 * Install append-only triggers on audit tables (purge job sets @rbac_audit_purge=1).
 */
function rbac_governance_install_audit_protection(PDO $db): array
{
    $tables = ['permission_log', 'rbac_menu_access_log'];
    $installed = [];

    foreach ($tables as $table) {
        $exists = $db->query(
            "SELECT COUNT(*) FROM information_schema.tables
             WHERE table_schema = DATABASE() AND table_name = " . $db->quote($table)
        )->fetchColumn();
        if (!(int) $exists) {
            continue;
        }

        $db->exec('DROP TRIGGER IF EXISTS `' . $table . '_deny_update`');
        $db->exec('DROP TRIGGER IF EXISTS `' . $table . '_deny_delete`');

        $db->exec("
            CREATE TRIGGER `{$table}_deny_update`
            BEFORE UPDATE ON `{$table}`
            FOR EACH ROW
            BEGIN
                IF @rbac_audit_purge IS NULL OR @rbac_audit_purge <> 1 THEN
                    SIGNAL SQLSTATE '45000'
                    SET MESSAGE_TEXT = '{$table} is append-only (RBAC audit retention)';
                END IF;
            END
        ");

        $db->exec("
            CREATE TRIGGER `{$table}_deny_delete`
            BEFORE DELETE ON `{$table}`
            FOR EACH ROW
            BEGIN
                IF @rbac_audit_purge IS NULL OR @rbac_audit_purge <> 1 THEN
                    SIGNAL SQLSTATE '45000'
                    SET MESSAGE_TEXT = '{$table} is append-only (RBAC audit retention)';
                END IF;
            END
        ");

        $installed[] = $table;
    }

    return $installed;
}

function rbac_governance_audit_protection_installed(PDO $db): bool
{
    $stmt = $db->query(
        "SELECT COUNT(*) FROM information_schema.triggers
         WHERE trigger_schema = DATABASE()
           AND trigger_name = 'permission_log_deny_update'"
    );

    return (int) $stmt->fetchColumn() > 0;
}

/**
 * Purge audit rows older than retention window (keeps >= RBAC_AUDIT_RETENTION_DAYS).
 *
 * @return array{permission_log:int,rbac_menu_access_log:int}
 */
function rbac_governance_purge_expired_audit_logs(?PDO $db = null): array
{
    $close = false;
    if ($db === null) {
        require_once realpath(__DIR__ . '/functions.php');
        $db = db_open();
        $close = true;
    }

    $days = RBAC_AUDIT_RETENTION_DAYS;
    $counts = ['permission_log' => 0, 'rbac_menu_access_log' => 0];

    $db->exec('SET @rbac_audit_purge = 1');

    foreach (array_keys($counts) as $table) {
        $exists = $db->query(
            "SELECT COUNT(*) FROM information_schema.tables
             WHERE table_schema = DATABASE() AND table_name = " . $db->quote($table)
        )->fetchColumn();
        if (!(int) $exists) {
            continue;
        }

        $col = $table === 'permission_log' ? 'timestamp' : 'created_at';
        $chk = $db->query(
            "SELECT COUNT(*) FROM information_schema.columns
             WHERE table_schema = DATABASE() AND table_name = "
            . $db->quote($table) . " AND column_name = " . $db->quote($col)
        )->fetchColumn();
        if (!(int) $chk) {
            $col = 'timestamp';
        }

        $stmt = $db->prepare(
            "DELETE FROM `{$table}` WHERE `{$col}` < DATE_SUB(NOW(), INTERVAL :days DAY)"
        );
        $stmt->execute([':days' => $days]);
        $counts[$table] = $stmt->rowCount();
    }

    $db->exec('SET @rbac_audit_purge = NULL');

    if ($close) {
        db_close($db);
    }

    return $counts;
}
