<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

require_once(realpath(__DIR__ . '/_assignment_common.php'));

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    vrm_assignment_api_fail('Method not allowed', 405, 'list_team_users');
}

$user_id = api_secure_init(false);
$input = vrm_assignment_api_input();
$assessment_id = vrm_sanitize_int($input['assessment_id'] ?? $input['id'] ?? 0, 0);

$db = vrm_assignment_api_db();
$assessment = vrm_assignment_api_require_assessment($db, $assessment_id, 'list_team_users', $user_id);

$can_list = rbac_can_view_vrm_assessment($user_id, $assessment)
    || rbac_can_assign_vrm_team_leader($user_id, $assessment)
    || rbac_can_assign_vrm_reviewer($user_id, $assessment);

if (!$can_list) {
    mysqli_close($db);
    vrm_audit_security_denied($user_id, 'list_team_users', $assessment_id, [
        'reason' => 'list_denied',
        'http_code' => 404,
    ]);
    vrm_assignment_api_fail('Assessment not found', 404, 'list_team_users', $assessment_id, false);
}

$team_ids = array_values(array_filter(array_map('intval', (array) ($assessment['team_ids'] ?? []))));
$users = [];

if ($team_ids === []) {
    // No team scope — return empty list (admins can still assign via direct user id if needed).
    mysqli_close($db);
    vrm_assignment_api_json(['success' => true, 'users' => [], 'team_ids' => []]);
}

$in = implode(',', $team_ids);
$has_role_scopes = vrm_table_exists($db, 'role_scopes');
$has_user_to_team = vrm_table_exists($db, 'user_to_team');

if ($has_role_scopes && $has_user_to_team) {
    $sql = "SELECT DISTINCT u.value AS id, u.name
            FROM `user` u
            WHERE u.enabled = 1
              AND (
                EXISTS (
                    SELECT 1 FROM role_scopes rs
                    WHERE rs.user_id = u.value
                      AND rs.scope_type = 'TEAM'
                      AND rs.team_id IN ({$in})
                )
                OR EXISTS (
                    SELECT 1 FROM user_to_team ut
                    WHERE ut.user_id = u.value
                      AND ut.team_id IN ({$in})
                )
              )
            ORDER BY u.name";
} elseif ($has_role_scopes) {
    $sql = "SELECT DISTINCT u.value AS id, u.name
            FROM `user` u
            INNER JOIN role_scopes rs ON rs.user_id = u.value
             AND rs.scope_type = 'TEAM'
             AND rs.team_id IN ({$in})
            WHERE u.enabled = 1
            ORDER BY u.name";
} elseif ($has_user_to_team) {
    $sql = "SELECT DISTINCT u.value AS id, u.name
            FROM `user` u
            INNER JOIN user_to_team ut ON ut.user_id = u.value
             AND ut.team_id IN ({$in})
            WHERE u.enabled = 1
            ORDER BY u.name";
} else {
    mysqli_close($db);
    vrm_assignment_api_json(['success' => true, 'users' => [], 'team_ids' => $team_ids]);
}

$result = mysqli_query($db, $sql);
if ($result) {
    while ($row = mysqli_fetch_assoc($result)) {
        $users[] = [
            'id' => (int) ($row['id'] ?? 0),
            'name' => (string) ($row['name'] ?? ''),
        ];
    }
}

mysqli_close($db);
vrm_assignment_api_json([
    'success' => true,
    'users' => $users,
    'team_ids' => $team_ids,
]);
