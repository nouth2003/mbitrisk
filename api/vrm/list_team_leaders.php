<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

require_once(realpath(__DIR__ . '/_assignment_common.php'));

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    vrm_assignment_api_fail('Method not allowed', 405, 'list_team_leaders');
}

$user_id = api_secure_init(false);
$input = vrm_assignment_api_input();
$assessment_id = vrm_sanitize_int($input['assessment_id'] ?? $input['id'] ?? 0, 0);

$db = vrm_assignment_api_db();
$assessment = vrm_assignment_api_require_assessment($db, $assessment_id, 'list_team_leaders', $user_id);

$can_list = rbac_can_view_vrm_assessment($user_id, $assessment)
    || rbac_can_assign_vrm_team_leader($user_id, $assessment);

if (!$can_list) {
    mysqli_close($db);
    vrm_audit_security_denied($user_id, 'list_team_leaders', $assessment_id, [
        'reason' => 'list_denied',
        'http_code' => 404,
    ]);
    vrm_assignment_api_fail('Assessment not found', 404, 'list_team_leaders', $assessment_id, false);
}

$team_ids = array_values(array_filter(array_map('intval', (array) ($assessment['team_ids'] ?? []))));
$users = vrm_list_assignable_team_leaders($db, $team_ids);

mysqli_close($db);
vrm_assignment_api_json([
    'success' => true,
    'users' => $users,
    'team_ids' => $team_ids,
]);
