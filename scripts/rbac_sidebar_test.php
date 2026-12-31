#!/usr/bin/env php
<?php

/**
 * RBAC sidebar visibility matrix vs backend permission helpers.
 *
 * Usage:
 *   php scripts/rbac_sidebar_test.php
 *   php scripts/rbac_sidebar_test.php --user-id=35
 *   php scripts/rbac_sidebar_test.php --compare-backend
 *   php scripts/rbac_sidebar_test.php --strict-persona   # also compare UI to static role matrix
 *
 * Run inside Docker:
 *   docker exec mbrisk-web php /var/www/simplerisk/scripts/rbac_sidebar_test.php
 */

declare(strict_types=1);

$root = realpath(__DIR__ . '/..');
if ($root === false) {
    fwrite(STDERR, "Cannot resolve project root\n");
    exit(1);
}

chdir($root);
$_SERVER['DOCUMENT_ROOT'] = $root;

require_once($root . '/includes/config.php');
require_once($root . '/includes/functions.php');
require_once($root . '/includes/permissions.php');
require_once($root . '/includes/rbac_scope.php');
require_once($root . '/includes/sidebar_visibility.php');

$opts = getopt('', ['user-id:', 'compare-backend', 'strict-persona', 'json']);
$userIdArg = isset($opts['user-id']) ? (int) $opts['user-id'] : 0;
$compareBackend = isset($opts['compare-backend']);
$strictPersona = isset($opts['strict-persona']);
$jsonOut = isset($opts['json']);

/** Menu keys exercised in sidebar.php */
$menuKeys = [
    'governance',
    'compliance',
    'compliance_define_tests',
    'compliance_initiate_audits',
    'compliance_active_audits',
    'compliance_past_audits',
    'risk_management',
    'risk_submit',
    'risk_plan_mitigations',
    'review_cycle_management',
    'vrm_module',
    'vrm_vendors',
    'vrm_templates',
    'vrm_approval',
    'vrm_reports',
    'vrm_audit',
    'my_reporting',
    'my_reporting_view_all_risks',
    'reporting_admin',
    'configure',
];

/**
 * Backend page gates (documented enforcement; CLI simulates permission layer).
 */
function rbac_backend_page_allowed(int $userId, string $page): bool
{
    switch ($page) {
        case 'governance/index.php':
        case 'governance/review_cycles.php':
            return rbac_user_has_module_permission($userId, 'governance');

        case 'management/index.php':
            return rbac_user_has_module_permission($userId, 'riskmanagement')
                && rbac_user_has_module_permission($userId, 'submit_risks');

        case 'management/my_plan_mitigations.php':
            return rbac_user_has_module_permission($userId, 'riskmanagement');

        case 'vrm/vendors.php':
        case 'vrm/vendor_risk_report.php':
        case 'vrm/approval_workflow.php':
            require_once(realpath(__DIR__ . '/../vrm/includes/vrm_ui_access.php'));
            return vrm_user_can_access_vrm_module($userId);

        case 'vrm/vendor_risk_templates.php':
        case 'vrm/risk_template_tables.php':
            require_once(realpath(__DIR__ . '/../vrm/includes/vrm_rbac.php'));
            require_once(realpath(__DIR__ . '/../vrm/includes/vrm_ui_access.php'));
            return vrm_user_can_access_vrm_module($userId) && rbac_can_admin_vrm($userId);

        case 'vrm/audit_log.php':
            require_once(realpath(__DIR__ . '/../vrm/includes/vrm_api_security.php'));
            return rbac_can_view_audit_logs($userId);

        case 'reports/index.php':
            return rbac_user_has_access($userId);

        case 'reports/view-all-risks.php':
            return can_show_sidebar_menu('my_reporting_view_all_risks', $userId);

        case 'reports/admin_index.php':
        case 'reports/dashboard.php':
            return rbac_user_has_module_permission($userId, 'reporting_admin_access');

        case 'admin/index.php':
            return rbac_sidebar_is_system_admin($userId);

        default:
            return false;
    }
}

$pageMap = [
    'governance' => 'governance/index.php',
    'risk_submit' => 'management/index.php',
    'risk_plan_mitigations' => 'management/my_plan_mitigations.php',
    'review_cycle_management' => 'governance/review_cycles.php',
    'vrm_vendors' => 'vrm/vendors.php',
    'vrm_templates' => 'vrm/vendor_risk_templates.php',
    'vrm_approval' => 'vrm/approval_workflow.php',
    'vrm_reports' => 'vrm/vendor_risk_report.php',
    'vrm_audit' => 'vrm/audit_log.php',
    'my_reporting' => 'reports/index.php',
    'my_reporting_view_all_risks' => 'reports/view-all-risks.php',
    'reporting_admin' => 'reports/admin_index.php',
    'configure' => 'admin/index.php',
];

function user_label(int $userId): string
{
    $db = db_open();
    $stmt = $db->prepare('SELECT username, admin FROM user WHERE value = :id LIMIT 1');
    $stmt->execute([':id' => $userId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    db_close($db);

    if (!$row) {
        return "user #{$userId} (missing)";
    }

    $assignments = get_user_assignments($userId);
    $roles = [];
    foreach ($assignments as $a) {
        $roles[] = ($a['role'] ?? '?') . '/' . ($a['scope_type'] ?? '?');
    }
    $roleStr = $roles ? implode(', ', array_unique($roles)) : 'no rbac_assignments';

    return sprintf(
        '%s (#%d, admin=%s) [%s]',
        $row['username'] ?? '?',
        $userId,
        $row['admin'] ?? '0',
        $roleStr
    );
}

/**
 * Expected sidebar visibility for regression (adjust when role map changes).
 */
function expected_menu(string $persona, string $key): ?bool
{
    static $matrix = [
        'legacy_admin' => [
            'governance' => true, 'risk_management' => true, 'risk_submit' => true,
            'vrm_module' => true, 'vrm_templates' => true, 'configure' => true,
            'my_reporting' => true, 'my_reporting_view_all_risks' => true,
        ],
        'global_admin_rbac' => [
            'governance' => true, 'risk_management' => true, 'vrm_module' => true,
            'configure' => true, 'my_reporting' => true,
        ],
        'center_director' => [
            'governance' => true, 'risk_management' => true, 'risk_submit' => true,
            'my_reporting' => true, 'configure' => false,
        ],
        'team_lead' => [
            'governance' => true, 'risk_management' => true, 'my_reporting' => true,
            'vrm_approval' => true, 'configure' => false,
        ],
        'coordinator_team' => [
            'governance' => false, 'risk_management' => false,
            'vrm_module' => true, 'vrm_templates' => false, 'my_reporting' => true,
            'configure' => false,
        ],
        'risk_mgmt_viewer_only' => [
            'governance' => false, 'my_reporting' => true,
            'my_reporting_view_all_risks' => true, 'vrm_audit' => true,
        ],
        'no_rbac' => [
            'governance' => false, 'vrm_module' => false, 'my_reporting' => false,
            'configure' => false,
        ],
    ];

    if (!isset($matrix[$persona][$key])) {
        return null;
    }

    return $matrix[$persona][$key];
}

function classify_persona(int $userId): string
{
    $db = db_open();
    $stmt = $db->prepare('SELECT admin FROM user WHERE value = :id');
    $stmt->execute([':id' => $userId]);
    $admin = $stmt->fetchColumn();
    db_close($db);

    if ($admin == 1 || $admin === '1') {
        return 'legacy_admin';
    }

    $assignments = get_user_assignments($userId);
    if (empty($assignments)) {
        return rbac_user_has_module_permission($userId, 'governance') ? 'granted_only' : 'no_rbac';
    }

    $roles = array_unique(array_column($assignments, 'role'));

    if (in_array('GLOBAL_ADMIN', $roles, true)) {
        return 'global_admin_rbac';
    }
    if (in_array('CENTER_DIRECTOR', $roles, true)) {
        return 'center_director';
    }
    if (in_array('TEAM_LEAD', $roles, true)) {
        return 'team_lead';
    }
    if (in_array('COORDINATOR', $roles, true)) {
        return 'coordinator_team';
    }
    if (count($roles) === 1 && in_array('RISK_MGMT_VIEWER', $roles, true)) {
        return 'risk_mgmt_viewer_only';
    }

    return 'other';
}

function persona_notes(int $userId, string $persona): string
{
    $notes = ["persona={$persona}"];

    if (rbac_user_has_module_permission($userId, 'governance')
        && user_has_permission($userId, 'governance')) {
        $notes[] = 'governance via permission_to_user';
    }

    return implode(', ', $notes);
}

$db = db_open();
if ($userIdArg > 0) {
    $userIds = [$userIdArg];
} else {
    $stmt = $db->query("
        SELECT value FROM user WHERE enabled = 1 ORDER BY admin DESC, value ASC LIMIT 30
    ");
    $userIds = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []);
}
db_close($db);

$report = ['users' => [], 'mismatches' => []];
$exitCode = 0;

echo 'RBAC_COMPAT_MODE=' . (defined('RBAC_COMPAT_MODE') && RBAC_COMPAT_MODE ? 'true' : 'false') . "\n";
echo 'VRM_COMPAT_MODE=' . (defined('VRM_COMPAT_MODE') && VRM_COMPAT_MODE ? 'true' : 'false') . "\n\n";

foreach ($userIds as $uid) {
    $persona = classify_persona($uid);
    $row = ['user_id' => $uid, 'label' => user_label($uid), 'persona' => $persona, 'menus' => []];

    echo "User: {$row['label']}\n";
    echo persona_notes($uid, $persona) . "\n";
    echo str_repeat('-', 72) . "\n";
    printf("%-28s %-6s %-6s %-10s\n", 'Menu key', 'UI', 'EXPECT', 'BACKEND');

    foreach ($menuKeys as $key) {
        $ui = can_show_sidebar_menu($key, $uid);
        $exp = expected_menu($persona, $key);
        $backend = null;
        if ($compareBackend && isset($pageMap[$key])) {
            $backend = rbac_backend_page_allowed($uid, $pageMap[$key]);
        }

        $uiS = $ui ? 'YES' : 'NO';
        $expS = $exp === null ? '-' : ($exp ? 'YES' : 'NO');
        $beS = $backend === null ? '-' : ($backend ? 'YES' : 'NO');

        printf("%-28s %-6s %-6s %-10s\n", $key, $uiS, $expS, $beS);

        if ($strictPersona && $exp !== null && $ui !== $exp) {
            $report['mismatches'][] = [
                'user_id' => $uid,
                'key' => $key,
                'type' => 'strict_persona',
                'ui' => $ui,
                'expected' => $exp,
            ];
            $exitCode = 1;
        }

        if ($backend !== null && $ui !== $backend) {
            $report['mismatches'][] = [
                'user_id' => $uid,
                'key' => $key,
                'type' => 'ui_vs_backend_sim',
                'ui' => $ui,
                'backend' => $backend,
            ];
            $exitCode = 1;
        }

        $row['menus'][$key] = ['ui' => $ui, 'expected' => $exp, 'backend' => $backend];
    }

    echo "\n";
    $report['users'][] = $row;
}

if (!empty($report['mismatches'])) {
    echo "MISMATCHES (" . count($report['mismatches']) . "):\n";
    foreach ($report['mismatches'] as $m) {
        echo json_encode($m, JSON_UNESCAPED_SLASHES) . "\n";
    }
} else {
    echo "PASS: UI matches backend sim";
    if ($strictPersona) {
        echo " and strict persona matrix";
    }
    echo ".\n";
}

if ($jsonOut) {
    echo "\n" . json_encode($report, JSON_PRETTY_PRINT) . "\n";
}

exit($exitCode);
