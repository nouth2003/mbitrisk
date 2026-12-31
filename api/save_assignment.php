<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
* License, v. 2.0. If a copy of the MPL was not distributed with this
* file, You can obtain one at http://mozilla.org/MPL/2.0/. */

require_once(realpath(__DIR__ . '/../includes/api_secure_full.php'));
require_once(realpath(__DIR__ . '/../includes/rbac_api_security.php'));
require_once(realpath(__DIR__ . '/../includes/rbac_unified_store.php'));

header('Content-Type: application/json; charset=UTF-8');

$current_user_id = api_secure_init(true);
rbac_api_require_manage_assignments($current_user_id);

$assignment_id = (int) ($_POST['assignment_id'] ?? 0);
$user_id = (int) ($_POST['user_id'] ?? 0);
$role = function_exists('rbac_unified_role_slug_from_request')
    ? rbac_unified_role_slug_from_request(trim((string) ($_POST['role'] ?? '')))
    : trim((string) ($_POST['role'] ?? ''));
$scope_type = trim((string) ($_POST['scope_type'] ?? ''));
$center_id = !empty($_POST['center_id']) ? (int) $_POST['center_id'] : null;
$team_id = !empty($_POST['team_id']) ? (int) $_POST['team_id'] : null;

$is_context_mode = isset($_POST['is_context_mode']) && $_POST['is_context_mode'] === 'true';
$context_center_id = !empty($_POST['context_center_id']) ? (int) $_POST['context_center_id'] : null;
$context_team_id = !empty($_POST['context_team_id']) ? (int) $_POST['context_team_id'] : null;

if ($user_id <= 0) {
    echo json_encode(['success' => false, 'message' => 'Invalid user ID']);
    exit;
}

if ($role === '') {
    echo json_encode(['success' => false, 'message' => 'Role is required']);
    exit;
}

if ($scope_type === '') {
    echo json_encode(['success' => false, 'message' => 'Scope type is required']);
    exit;
}

if ($role === 'CENTER_DIRECTOR' && $scope_type !== 'CENTER') {
    echo json_encode(['success' => false, 'message' => 'CENTER_DIRECTOR must have CENTER scope']);
    exit;
}

if ($role === 'TEAM_LEAD' && $scope_type !== 'TEAM') {
    echo json_encode(['success' => false, 'message' => 'Team Lead must have TEAM scope']);
    exit;
}

if ($role === 'RISK_SUPERVISOR' && !in_array($scope_type, ['GLOBAL', 'CENTER'], true)) {
    echo json_encode(['success' => false, 'message' => 'Risk Supervisor must have GLOBAL or CENTER scope']);
    exit;
}

if ($scope_type === 'CENTER' && !$center_id) {
    echo json_encode(['success' => false, 'message' => 'CENTER scope requires a center']);
    exit;
}

if ($scope_type === 'TEAM' && (!$center_id || !$team_id)) {
    echo json_encode(['success' => false, 'message' => 'TEAM scope requires both center and team']);
    exit;
}

if ($is_context_mode) {
    if ($context_team_id !== null && $team_id !== $context_team_id) {
        http_response_code(403);
        echo json_encode([
            'success' => false,
            'message' => 'Access denied: Scope tampering detected',
            'error_code' => 'RBAC_VIOLATION',
        ]);
        exit;
    }
    if ($context_center_id !== null && $center_id !== $context_center_id) {
        http_response_code(403);
        echo json_encode([
            'success' => false,
            'message' => 'Access denied: Scope tampering detected',
            'error_code' => 'RBAC_VIOLATION',
        ]);
        exit;
    }
}

$valid_roles = [
    'GLOBAL_ADMIN', 'SYSTEM_ADMIN', 'CENTER_DIRECTOR',
    'TEAM_LEAD', 'COORDINATOR', 'RISK_COORDINATOR',
    'RISK_SUPERVISOR', 'RISK_MGMT_VIEWER', 'AUDITOR',
    'RISK_MANAGER', 'RISK_OWNER', 'ASSET_OWNER', 'RISK_ANALYST',
];
if (!in_array($role, $valid_roles, true)) {
    echo json_encode(['success' => false, 'message' => 'Invalid role specified']);
    exit;
}

$valid_scopes = ['GLOBAL', 'CENTER', 'TEAM'];
if (!in_array($scope_type, $valid_scopes, true)) {
    echo json_encode(['success' => false, 'message' => 'Invalid scope type']);
    exit;
}

$restricted_roles = [
    'GLOBAL_ADMIN' => ['GLOBAL'],
    'SYSTEM_ADMIN' => ['GLOBAL'],
    'CENTER_DIRECTOR' => ['CENTER'],
    'TEAM_LEAD' => ['TEAM'],
    'COORDINATOR' => ['TEAM'],
    'RISK_COORDINATOR' => ['TEAM'],
    'RISK_SUPERVISOR' => ['GLOBAL', 'CENTER'],
    'ASSET_OWNER' => ['TEAM', 'CENTER'],
    'AUDITOR' => ['GLOBAL', 'CENTER', 'TEAM'],
];

foreach ($restricted_roles as $restricted_role => $allowed_scopes) {
    if ($role === $restricted_role && !in_array($scope_type, $allowed_scopes, true)) {
        echo json_encode(['success' => false, 'message' => "Role {$role} requires scope " . implode(' or ', $allowed_scopes)]);
        exit;
    }
}

if (!rbac_can_assign_role($current_user_id, $role, $scope_type, $center_id, $team_id)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'You cannot assign this role or scope']);
    exit;
}

$created_by = (int) ($_SESSION['uid'] ?? 0) ?: null;
$result = rbac_store_save_scope($user_id, $role, $scope_type, $center_id, $team_id, $created_by, $assignment_id);

if ($result['success']) {
    $payload = [
        'success' => true,
        'message' => 'Assignment saved successfully',
        'id' => $result['id'],
    ];
    if (!empty($result['sod_result'])) {
        $payload['sod_result'] = $result['sod_result'];
    }
    if (!empty($result['sod_warning'])) {
        $payload['sod_warning'] = $result['sod_warning'];
        $payload['sod_violations'] = $result['sod_violations'] ?? [];
        $payload['message'] .= ' (SoD warning: ' . $result['sod_warning'] . ')';
    }
    echo json_encode($payload);
} else {
    $payload = ['success' => false, 'message' => $result['error'] ?? 'Save failed'];
    if (!empty($result['sod_result'])) {
        $payload['sod_result'] = $result['sod_result'];
        $payload['error_code'] = $result['error_code'] ?? 'SOD_VIOLATION';
        $payload['sod_violations'] = $result['sod_violations'] ?? $result['sod_result']['violations'];
    }
    echo json_encode($payload);
}
