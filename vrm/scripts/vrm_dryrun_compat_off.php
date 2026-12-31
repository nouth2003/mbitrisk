#!/usr/bin/env php
<?php

/**
 * Dry-run: evaluate VRM access helpers with VRM_COMPAT_MODE forced off (in-process only).
 * Does not change server config or env for other requests.
 *
 * Usage: php vrm/scripts/vrm_dryrun_compat_off.php [--user-id=1]
 */

declare(strict_types=1);

$root = realpath(__DIR__ . '/../../');
$_SERVER['DOCUMENT_ROOT'] = dirname($root);
chdir($root);

putenv('VRM_COMPAT_MODE=false');
require_once($root . '/includes/config.php');

require_once($root . '/includes/functions.php');
require_once($root . '/includes/permissions.php');
require_once($root . '/includes/rbac_scope.php');
require_once($root . '/vrm/includes/vrm_rbac.php');
require_once($root . '/vrm/includes/vrm_ui_access.php');
require_once($root . '/vrm/includes/vrm_api_security.php');

$opts = getopt('', ['user-id:']);
$userId = isset($opts['user-id']) ? (int) $opts['user-id'] : 0;

$db = db_open();
if ($userId <= 0) {
    $stmt = $db->query("
        SELECT DISTINCT u.value
        FROM user u
        INNER JOIN rbac_assignments ra ON ra.user_id = u.value
        WHERE u.enabled = 1
        LIMIT 50
    ");
    $userIds = $stmt ? array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)) : [];
} else {
    $userIds = [$userId];
}
db_close($db);

echo "VRM_COMPAT_MODE (simulated): false\n\n";
foreach ($userIds as $uid) {
  $assignments = vrm_get_user_rbac_assignments($uid);
    $module = vrm_user_can_access_vrm_module($uid);
    $reports = vrm_user_can_access_vrm_reports($uid);
    $approval = vrm_user_can_access_vrm_approval_ui($uid);
    $adminVrm = rbac_can_admin_vrm($uid);
    $audit = rbac_can_view_audit_logs($uid);
    echo sprintf(
        "user %d: rbac_rows=%d module=%s reports=%s approval=%s admin_vrm=%s audit=%s\n",
        $uid,
        count($assignments),
        $module ? 'Y' : 'N',
        $reports ? 'Y' : 'N',
        $approval ? 'Y' : 'N',
        $adminVrm ? 'Y' : 'N',
        $audit ? 'Y' : 'N'
    );
}
