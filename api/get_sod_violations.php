<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

require_once realpath(__DIR__ . '/../includes/api_secure_full.php');
require_once realpath(__DIR__ . '/../includes/rbac_sod.php');

header('Content-Type: application/json; charset=UTF-8');

$actor_id = api_secure_init(false);
require_once realpath(__DIR__ . '/../includes/rbac_api_security.php');
rbac_api_require_manage_assignments($actor_id);

$user_id = isset($_GET['user_id']) ? (int) $_GET['user_id'] : 0;
$proposed_role = isset($_GET['proposed_role']) ? trim((string) $_GET['proposed_role']) : '';
$exclude_scope_id = isset($_GET['exclude_scope_id']) ? (int) $_GET['exclude_scope_id'] : 0;

try {
    $mode = rbac_sod_get_mode();
    $violations = rbac_detect_sod_violations($user_id > 0 ? $user_id : null);

    $proposed_check = null;
    if ($user_id > 0 && $proposed_role !== '') {
        $proposed_check = rbac_sod_validate_assignment(
            $user_id,
            $proposed_role,
            $exclude_scope_id,
            'detect',
            $actor_id
        );
    }

    $users_with_conflicts = [];
    foreach ($violations as $v) {
        $uid = (int) $v['user_id'];
        if (!isset($users_with_conflicts[$uid])) {
            $users_with_conflicts[$uid] = [
                'user_id' => $uid,
                'conflicts' => [],
                'roles' => rbac_sod_get_user_role_slugs($uid),
            ];
        }
        $users_with_conflicts[$uid]['conflicts'][] = [
            'role_1' => $v['role_1'],
            'role_2' => $v['role_2'],
            'description' => $v['description'],
            'is_baseline' => (bool) ($v['is_baseline'] ?? false),
            'severity' => $v['severity'] ?? 'HIGH',
            'classification' => $v['classification'] ?? 'new',
        ];
    }

    $sod_result = null;
    if (is_array($proposed_check)) {
        $sod_result = rbac_sod_format_sod_result($proposed_check);
    }

    echo json_encode([
        'success' => true,
        'sod_mode' => $mode,
        'sod_enforced' => $mode === 'HARD',
        'sod_enabled' => $mode !== 'OFF',
        'baseline_captured' => rbac_sod_table_exists('rbac_sod_baseline'),
        'violation_count' => count($violations),
        'violations' => array_values($users_with_conflicts),
        'proposed_assignment' => $proposed_check,
        'sod_result' => $sod_result,
    ]);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
}
