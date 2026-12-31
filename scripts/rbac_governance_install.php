#!/usr/bin/env php
<?php

/**
 * Install append-only triggers for RBAC audit tables.
 *
 * Usage:
 *   php scripts/rbac_governance_install.php
 *   php scripts/rbac_governance_install.php --apply
 */

declare(strict_types=1);

$root = realpath(__DIR__ . '/..');
chdir($root);
$_SERVER['DOCUMENT_ROOT'] = $root;

require_once $root . '/includes/config.php';
require_once $root . '/includes/functions.php';
require_once $root . '/includes/rbac_governance.php';

$apply = in_array('--apply', $argv ?? [], true);

$db = db_open();
if (rbac_governance_audit_protection_installed($db)) {
    echo "Audit protection triggers: already installed\n";
    db_close($db);
    exit(0);
}

if (!$apply) {
    echo "Dry-run: would install append-only triggers on permission_log, rbac_menu_access_log\n";
    echo "Run with --apply\n";
    db_close($db);
    exit(0);
}

$installed = rbac_governance_install_audit_protection($db);
db_close($db);

echo "Installed triggers on: " . implode(', ', $installed) . "\n";
