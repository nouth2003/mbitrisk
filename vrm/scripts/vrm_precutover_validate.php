#!/usr/bin/env php
<?php

/**
 * Pre-cutover validation for VRM RBAC-only mode.
 *
 * Usage:
 *   php vrm/scripts/vrm_precutover_validate.php
 *   php vrm/scripts/vrm_precutover_validate.php --json
 *
 * Exit codes: 0 = GO (VRM compat may be disabled), 1 = NO-GO
 */

declare(strict_types=1);

$root = realpath(__DIR__ . '/../../');
if ($root === false) {
    fwrite(STDERR, "Cannot resolve project root\n");
    exit(1);
}

$_SERVER['DOCUMENT_ROOT'] = dirname($root);
chdir($root);

require_once($root . '/includes/config.php');
require_once($root . '/includes/functions.php');
require_once($root . '/includes/permissions.php');
require_once($root . '/includes/rbac_scope.php');
require_once($root . '/vrm/includes/vrm_compat.php');

$jsonOut = in_array('--json', $argv ?? [], true);

$legacy = vrm_detect_legacy_users_without_rbac();
$legacyCount = count($legacy);
$manualGlobal = 0;
$autoMigratable = 0;
foreach ($legacy as $u) {
    $s = $u['suggested_assignment'] ?? null;
    if ($s && ($s['scope_type'] ?? '') === 'GLOBAL') {
        $manualGlobal++;
    } elseif ($s && ($s['scope_type'] ?? '') === 'TEAM') {
        $autoMigratable++;
    }
}

$vrmPermUsersNoRbac = $legacyCount;

$activeVrmUsersNoRbac = 0;
$activeUsersNoRbacAny = 0;
if (table_exists('rbac_assignments') && table_exists('user')) {
    $db = db_open();
    $stmt = $db->query("SELECT `value` AS id FROM `user` WHERE `enabled` = 1");
    $ids = $stmt ? $stmt->fetchAll(PDO::FETCH_COLUMN) : [];
    db_close($db);
    foreach ($ids as $id) {
        $uid = (int) $id;
        if ($uid <= 0) {
            continue;
        }
        if (!empty(get_user_assignments($uid))) {
            continue;
        }
        $activeUsersNoRbacAny++;
        $perms = get_permissions_of_user($uid);
        $keys = array_column($perms, 'key');
        $vrmKeys = [
            'vrm_assessment_view', 'vrm_assessment_create', 'vrm_assessment_edit',
            'vrm_assessment_submit', 'vrm_assessment_approve_level1', 'vrm_assessment_approve_level2',
            'vrm_assessment_reject',
        ];
        if (!empty(array_intersect($vrmKeys, $keys))) {
            $activeVrmUsersNoRbac++;
        }
    }
}

$compatEnabled = vrm_compat_mode_enabled();
$rbacCompat = defined('RBAC_COMPAT_MODE') ? (bool) RBAC_COMPAT_MODE : null;

$checks = [
    'legacy_vrm_users_without_rbac' => [
        'pass' => $legacyCount === 0,
        'value' => $legacyCount,
        'detail' => 'Users with VRM session permissions and zero rbac_assignments',
    ],
    'manual_global_suggestions' => [
        'pass' => $manualGlobal === 0,
        'value' => $manualGlobal,
        'detail' => 'Legacy users needing manual GLOBAL_ADMIN assignment',
    ],
    'vrm_compat_mode' => [
        'pass' => true,
        'value' => $compatEnabled ? 'enabled' : 'disabled',
        'detail' => 'Current VRM_COMPAT_MODE (pre-cutover should be enabled)',
    ],
];

$go = $legacyCount === 0 && $manualGlobal === 0;

$report = [
    'timestamp' => gmdate('c'),
    'decision' => $go ? 'GO' : 'NO-GO',
    'vrm_compat_mode' => $compatEnabled,
    'rbac_compat_mode' => $rbacCompat,
    'legacy_users' => $legacy,
    'counts' => [
        'legacy_vrm_no_rbac' => $legacyCount,
        'auto_migratable_team' => $autoMigratable,
        'manual_global' => $manualGlobal,
        'active_enabled_users_no_rbac_any' => $activeUsersNoRbacAny,
        'active_vrm_perm_users_no_rbac' => $activeVrmUsersNoRbac,
    ],
    'checks' => $checks,
    'recommendations' => [],
];

if ($legacyCount > 0) {
    $report['recommendations'][] = 'Run: php vrm/scripts/migrate_legacy_vrm_users.php --apply';
    $report['recommendations'][] = 'For GLOBAL suggestions, insert rbac_assignments manually then re-run this script.';
}
if ($compatEnabled) {
    $report['recommendations'][] = 'Scan app error_log for [VRM COMPAT] — should be near zero for 7+ days before cutover.';
    $report['recommendations'][] = 'Dry run: VRM_COMPAT_MODE=false on staging; re-run role matrix tests.';
}
$report['recommendations'][] = 'Prefer VRM_COMPAT_MODE=false first; keep RBAC_COMPAT_MODE=true until Review Cycle legacy approvers are migrated.';

if ($jsonOut) {
    echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n";
} else {
    echo "=== VRM Pre-Cutover Validation ===\n";
    echo 'Decision: ' . $report['decision'] . "\n\n";
    echo "Legacy VRM users without rbac_assignments: {$legacyCount}\n";
    echo "  Auto-migratable (TEAM): {$autoMigratable}\n";
    echo "  Manual GLOBAL required: {$manualGlobal}\n";
    echo "Active users with any VRM session perm, no RBAC: {$activeVrmUsersNoRbac}\n";
    echo 'VRM_COMPAT_MODE: ' . ($compatEnabled ? 'true' : 'false') . "\n";
    echo 'RBAC_COMPAT_MODE: ' . ($rbacCompat === null ? 'n/a' : ($rbacCompat ? 'true' : 'false')) . "\n\n";

    if ($legacyCount > 0) {
        echo "Affected users:\n";
        foreach ($legacy as $u) {
            $s = $u['suggested_assignment'] ?? [];
            echo sprintf(
                "  - %d %s (%s) perms=%s → %s %s\n",
                (int) $u['user_id'],
                $u['name'] ?? '',
                $u['username'] ?? '',
                implode(',', $u['session_permissions'] ?? []),
                $s['role'] ?? '?',
                $s['scope_type'] ?? ''
            );
        }
        echo "\n";
    }

    foreach ($report['recommendations'] as $r) {
        echo "→ {$r}\n";
    }
}

exit($go ? 0 : 1);
