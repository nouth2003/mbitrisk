#!/usr/bin/env php
<?php

/**
 * Read-only RBAC access audit for user cmc1 (expected AUDITOR).
 *
 * Usage (from code-mbrisk root):
 *   php scripts/cmc1_auditor_access_audit.php
 *
 * Writes: scripts/output/cmc1_auditor_access_audit.json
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
require_once $root . '/includes/permissions.php';
require_once $root . '/includes/rbac_unified.php';
require_once $root . '/includes/rbac_scope.php';
require_once $root . '/includes/rbac_core.php';
require_once $root . '/includes/rbac_middleware.php';
require_once $root . '/includes/api_rbac.php';
require_once $root . '/includes/sidebar_visibility.php';

$username = 'cmc1';
$outputPath = $root . '/scripts/output/cmc1_auditor_access_audit.json';

$expectedAllow = [
    'view_all_risks',
    'view_risks',
    'view_risk',
    'risk.view',
    'review_risk',
    'review_risks',
    'comment_risk_management',
    'risk_reporting',
    'reporting.view',
    'risk.list',
    'risk.dashboard',
];
$expectedDeny = [
    'modify_risks',
    'delete_risks',
    'approve_risk',
    'system_admin',
    'submit_risks',
];

$db = db_open();

// Phase 1 — user
$stmt = $db->prepare(
    'SELECT value AS id, username, name, email, enabled, lockout, admin
     FROM user WHERE username = :u LIMIT 1'
);
$stmt->execute([':u' => $username]);
$userRow = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$userRow) {
    db_close($db);
    fwrite(STDERR, "User {$username} not found\n");
    exit(1);
}

$userId = (int) $userRow['id'];
$active = ((int) ($userRow['enabled'] ?? 0) === 1 && (int) ($userRow['lockout'] ?? 0) !== 1);

// Phase 1 — role mapping (role_scopes; no user_roles table in this schema)
$roleStmt = $db->prepare(
    'SELECT u.username, r.id AS role_id, r.slug, r.name, rs.scope_type, rs.center_id, rs.team_id
     FROM user u
     INNER JOIN role_scopes rs ON rs.user_id = u.value
     INNER JOIN roles r ON r.id = rs.role_id
     WHERE u.username = :u
     ORDER BY r.slug, rs.scope_type'
);
$roleStmt->execute([':u' => $username]);
$roleMappings = $roleStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

// Phase 2 — permissions via role_scopes → role_permissions
$permStmt = $db->prepare(
    'SELECT DISTINCT r.slug, p.`key` AS permission_key
     FROM role_scopes rs
     INNER JOIN roles r ON r.id = rs.role_id
     INNER JOIN role_permissions rp ON rp.role_id = r.id
     INNER JOIN permissions p ON p.id = rp.permission_id
     WHERE rs.user_id = :uid
     ORDER BY p.`key`'
);
$permStmt->execute([':uid' => $userId]);
$permissionRows = $permStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
$userPermissions = array_values(array_unique(array_column($permissionRows, 'permission_key')));
sort($userPermissions);

$missingExpected = array_values(array_diff($expectedAllow, $userPermissions));
$forbiddenPresent = array_values(array_intersect($expectedDeny, $userPermissions));

// Phase 3 — capability policy (inline, same model as rbac_audit.php)
$RBAC_POLICY_CONFIG = require __DIR__ . '/rbac_policy.php';
$RBAC_PERMISSION_MAPPING = require __DIR__ . '/rbac_permission_mapping.php';

$auditorPolicy = $RBAC_POLICY_CONFIG['policies']['AUDITOR']['risk'] ?? null;
$permSet = array_fill_keys($userPermissions, true);

$capView = rbac_scope_effective_level($userId, 'view');
$capEdit = rbac_scope_effective_level($userId, 'edit');
$capComment = !empty($permSet['comment_risk_management']);

// Phase 4 — scopes already in roleMappings

// Phase 5 — list authorization path
$scopeFilter = get_risk_scope_filter($userId);
$listScopeLevel = ($scopeFilter === '1=1') ? 'GLOBAL' : (($scopeFilter === '0=1') ? 'DENY' : 'SCOPED');
$listMayViewAll = rbac_scope_user_may_view_all($userId);
$listPageGate = [
    'page' => '/reports/index.php',
    'session_check' => 'none (render_header_and_sidebar without check_riskmanagement)',
    'sidebar' => 'my_reporting → rbac_user_can_access_reporting_dashboard OR rbac_user_has_access',
    'datatable_api' => 'POST /api/reports/my_open_risk → api_guard_my_risk_views()',
    'sql_scope' => [
        'function' => 'get_risk_scope_filter → rbac_scope_build_risk_sql_filter(view)',
        'fragment' => $scopeFilter,
        'effective_level' => $listScopeLevel,
        'view_all_bypass' => $listMayViewAll,
    ],
    'permissions_checked' => [
        'view_all_risks' => rbac_can($userId, 'view_all_risks'),
        'riskmanagement' => rbac_can($userId, 'riskmanagement'),
        'risk.view' => rbac_can($userId, 'risk.view'),
        'api_rbac_can_access_my_risk_views' => api_rbac_can_access_my_risk_views(),
    ],
    'result' => ($listScopeLevel !== 'DENY' && can_show_sidebar_menu('my_reporting', $userId)) ? 'ALLOW' : 'DENY',
];

// Phase 6 — detail authorization path
$sampleRisk = $db->query(
    'SELECT id, owner, team_id, center_id, submitted_by, risk_code, status
     FROM risks WHERE status != "Closed" ORDER BY id DESC LIMIT 1'
)->fetch(PDO::FETCH_ASSOC);

$detailChecks = [];
if ($sampleRisk) {
    $riskId = (int) $sampleRisk['id'];
    $normalized = normalize_risk_for_rbac($sampleRisk);
    $detailChecks['sample_risk'] = $sampleRisk;
    $detailChecks['can_view_risk'] = can_view_risk($userId, $normalized, false);
    $detailChecks['explain_risk_access'] = explain_risk_access($userId, $normalized, false);
    $detailChecks['user_can_access_risk_in_scope'] = user_can_access_risk_in_scope($userId, $riskId);
    $detailChecks['rbac_middleware_risk_view'] = rbac_middleware_evaluate($userId, 'risk.view', [
        'type' => 'risk',
        'id' => $riskId,
        'owner' => (int) ($sampleRisk['owner'] ?? 0),
        'team_id' => (int) ($sampleRisk['team_id'] ?? 0),
        'center_id' => (int) ($sampleRisk['center_id'] ?? 0),
        'submitted_by' => (int) ($sampleRisk['submitted_by'] ?? 0),
    ]);
}

$pageGateRiskManagement = rbac_user_has_module_permission($userId, 'riskmanagement');
$detailPageGate = [
    'page' => '/management/view.php',
    'header_check' => 'check_riskmanagement → rbac_page_require_module(riskmanagement)',
    'page_gate_result' => $pageGateRiskManagement ? 'ALLOW' : 'DENY',
    'resource_check' => 'enforce_risk_access → can_view_risk (after page gate)',
    'resource_check_result' => $sampleRisk
        ? ($detailChecks['can_view_risk'] ? 'ALLOW' : 'DENY')
        : 'NO_SAMPLE_RISK',
    'effective_result' => (!$pageGateRiskManagement)
        ? 'DENY (blocked at page gate before resource check)'
        : ($detailChecks['can_view_risk'] ?? false ? 'ALLOW' : 'DENY (resource scope)'),
];

// Edit / delete simulation
$editMiddleware = $sampleRisk
    ? rbac_middleware_evaluate($userId, 'risk.edit', [
        'type' => 'risk',
        'id' => (int) $sampleRisk['id'],
        'owner' => (int) ($sampleRisk['owner'] ?? 0),
        'team_id' => (int) ($sampleRisk['team_id'] ?? 0),
        'center_id' => (int) ($sampleRisk['center_id'] ?? 0),
        'submitted_by' => (int) ($sampleRisk['submitted_by'] ?? 0),
    ])
    : null;

// Phase 7 — matrix
$comparisonMatrix = [
    [
        'layer' => 'Reports list (index.php)',
        'permission' => 'my_reporting / view_all_risks / scoped SQL',
        'scope' => $listScopeLevel,
        'result' => $listPageGate['result'],
    ],
    [
        'layer' => 'Detail page gate (view.php header)',
        'permission' => 'riskmanagement (module)',
        'scope' => 'N/A (module-only)',
        'result' => $pageGateRiskManagement ? 'PASS' : 'FAIL',
    ],
    [
        'layer' => 'Detail resource (can_view_risk)',
        'permission' => 'view_all_risks + AUDITOR whitelist OR scope match',
        'scope' => $capView,
        'result' => ($detailChecks['can_view_risk'] ?? false) ? 'PASS' : 'FAIL',
    ],
    [
        'layer' => 'Detail API path (RBACMiddleware risk.view)',
        'permission' => 'risk.view / riskmanagement',
        'scope' => $detailChecks['rbac_middleware_risk_view']['scope'] ?? 'N/A',
        'result' => ($detailChecks['rbac_middleware_risk_view']['allowed'] ?? false) ? 'PASS' : 'FAIL',
    ],
];

// Root cause analysis
$rootCause = [];
if (!$pageGateRiskManagement) {
    $rootCause[] = 'management/view.php requires check_riskmanagement (literal riskmanagement permission); AUDITOR has risk.view/view_all_risks but not riskmanagement module key.';
}
if ($sampleRisk && ($detailChecks['can_view_risk'] ?? false) && !($detailChecks['user_can_access_risk_in_scope'] ?? true)) {
    $rootCause[] = 'RBACMiddleware path resolves risk.view → viewrisks → riskmanagement (rbac_core_resolve_permission); user lacks riskmanagement catalog key so API/middleware denies despite holding risk.view and can_view_risk ALLOW.';
}
if (!$listMayViewAll && $listPageGate['result'] === 'ALLOW') {
    $rootCause[] = 'List access uses my_reporting / owner-team SQL scope, not org-wide view_all_risks bypass.';
}
if (($detailChecks['can_view_risk'] ?? true) === false && $listMayViewAll) {
    $rootCause[] = 'Unexpected: list SQL is GLOBAL but can_view_risk denies — investigate normalize_risk_for_rbac field mismatch.';
}
if (count($roleMappings) === 1 && ($roleMappings[0]['scope_type'] ?? '') === 'TEAM' && !$listMayViewAll) {
    $rootCause[] = 'AUDITOR assigned TEAM-only scope without view_all_risks bypass — detail limited to team risks only.';
}

$recommendedFix = [];
if (!$pageGateRiskManagement) {
    $recommendedFix[] = 'Replace check_riskmanagement on read-only risk detail with a view gate aligned to AUDITOR policy (e.g. rbac_page_require can_view_risk / risk.view capability) — diagnosis only; do not apply in this audit.';
}
if ($missingExpected !== []) {
    $recommendedFix[] = 'Verify AUDITOR role template includes expected read permissions: ' . implode(', ', $missingExpected);
}
if ($forbiddenPresent !== []) {
    $recommendedFix[] = 'Remove forbidden permissions from AUDITOR role: ' . implode(', ', $forbiddenPresent);
}

$report = [
    'generated_at' => date('c'),
    'audit_type' => 'read_only_rbac_access',
    'user' => $username,
    'role' => 'AUDITOR',
    'phase_1_user' => [
        'user_id' => $userId,
        'username' => (string) $userRow['username'],
        'email' => (string) ($userRow['email'] ?? ''),
        'active' => $active,
        'enabled' => (int) ($userRow['enabled'] ?? 0),
        'lockout' => (int) ($userRow['lockout'] ?? 0),
        'legacy_admin' => (int) ($userRow['admin'] ?? 0),
    ],
    'phase_1_role_mapping' => [
        'expected' => 'AUDITOR',
        'actual' => array_values(array_unique(array_column($roleMappings, 'slug'))),
        'assignments' => $roleMappings,
    ],
    'phase_2_permissions' => [
        'keys' => $userPermissions,
        'expected_allow_present' => array_values(array_intersect($expectedAllow, $userPermissions)),
        'expected_allow_missing' => $missingExpected,
        'forbidden_present' => $forbiddenPresent,
        'forbidden_absent_ok' => array_values(array_diff($expectedDeny, $userPermissions)),
    ],
    'phase_3_capability_policy' => [
        'expected' => $auditorPolicy,
        'actual' => [
            'risk.view' => $capView,
            'risk.edit' => $capEdit,
            'risk.comment' => $capComment ? 'ALLOW' : 'DENY',
        ],
        'policy_comment_expected' => ($auditorPolicy['comment'] ?? false) === true,
        'permission_alias_chain' => [
            'rbac_core_resolve risk.view' => rbac_core_resolve_permission('risk.view'),
            'rbac_can risk.view' => rbac_can($userId, 'risk.view'),
            'rbac_can riskmanagement' => rbac_can($userId, 'riskmanagement'),
            'rbac_core_can risk.view' => rbac_core_can($userId, 'risk.view'),
        ],
        'view_all_whitelist_match' => rbac_user_has_any_role($userId, rbac_core_view_all_whitelist_roles()),
        'rbac_scope_user_may_view_all' => $listMayViewAll,
    ],
    'phase_4_scopes' => $roleMappings,
    'phase_5_list_access' => $listPageGate,
    'phase_6_detail_access' => [
        'endpoint' => '/management/view.php',
        'page_gate' => $detailPageGate,
        'resource_checks' => $detailChecks,
    ],
    'phase_7_comparison_matrix' => $comparisonMatrix,
    'edit_access' => [
        'middleware_risk_edit' => $editMiddleware,
        'result' => ($editMiddleware['allowed'] ?? false) ? 'ALLOW' : 'DENY',
        'expected' => 'DENY',
    ],
    'delete_access' => [
        'rbac_can_delete' => rbac_can($userId, 'delete_risks'),
        'expected' => 'DENY',
    ],
    'list_access' => [
        'endpoint' => '/reports/index.php',
        'result' => $listPageGate['result'],
    ],
    'detail_access' => [
        'endpoint' => '/management/view.php',
        'result' => $detailPageGate['effective_result'],
    ],
    'root_cause' => implode(' ', $rootCause),
    'root_causes' => $rootCause,
    'recommended_fix' => implode(' ', $recommendedFix),
    'recommended_fixes' => $recommendedFix,
];

db_close($db);

$outputDir = dirname($outputPath);
if (!is_dir($outputDir)) {
    mkdir($outputDir, 0755, true);
}
file_put_contents(
    $outputPath,
    json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n"
);

echo "Wrote {$outputPath}\n";
echo "User {$username} (uid={$userId}) roles: " . implode(', ', $report['phase_1_role_mapping']['actual']) . "\n";
echo "List access: {$report['list_access']['result']}\n";
echo "Detail access: {$report['detail_access']['result']}\n";
echo "Root cause: {$report['root_cause']}\n";

exit(0);
