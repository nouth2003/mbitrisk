#!/usr/bin/env php
<?php

/**
 * Enforce RBAC audit retention (delete rows older than RBAC_AUDIT_RETENTION_DAYS).
 * Schedule daily or weekly via cron. Requires governance install (--apply) first.
 *
 * Usage:
 *   php scripts/rbac_audit_retention.php --dry-run
 *   php scripts/rbac_audit_retention.php --apply
 */

declare(strict_types=1);

$root = realpath(__DIR__ . '/..');
chdir($root);
$_SERVER['DOCUMENT_ROOT'] = $root;

require_once $root . '/includes/config.php';
require_once $root . '/includes/functions.php';
require_once $root . '/includes/rbac_governance.php';

$apply = in_array('--apply', $argv ?? [], true);
$days = RBAC_AUDIT_RETENTION_DAYS;

$db = db_open();

if (!rbac_governance_audit_protection_installed($db)) {
    fwrite(STDERR, "WARN: audit triggers not installed. Run rbac_governance_install.php --apply\n");
}

foreach (['permission_log', 'rbac_menu_access_log'] as $table) {
    $col = $table === 'permission_log' ? 'timestamp' : 'created_at';
    $exists = $db->query(
        "SELECT COUNT(*) FROM information_schema.tables
         WHERE table_schema = DATABASE() AND table_name = " . $db->quote($table)
    )->fetchColumn();
    if (!(int) $exists) {
        echo "{$table}: not present\n";
        continue;
    }

    $stmt = $db->prepare(
        "SELECT COUNT(*) FROM `{$table}` WHERE `{$col}` < DATE_SUB(NOW(), INTERVAL :days DAY)"
    );
    $stmt->execute([':days' => $days]);
    $count = (int) $stmt->fetchColumn();
    echo "{$table}: {$count} row(s) older than {$days} days would be purged\n";
}

db_close($db);

if (!$apply) {
    echo "\nRun with --apply to purge.\n";
    exit(0);
}

$purged = rbac_governance_purge_expired_audit_logs();
echo "\nPurged:\n";
foreach ($purged as $t => $n) {
    echo "  {$t}: {$n}\n";
}
