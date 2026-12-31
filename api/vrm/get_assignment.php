<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

require_once(realpath(__DIR__ . '/_assignment_common.php'));

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    vrm_assignment_api_fail('Method not allowed', 405, 'get_assignment');
}

$user_id = api_secure_init(false);
$input = vrm_assignment_api_input();
$assessment_id = vrm_sanitize_int($input['assessment_id'] ?? $input['id'] ?? 0, 0);

$db = vrm_assignment_api_db();
$assessment = vrm_assignment_api_require_assessment($db, $assessment_id, 'get_assignment', $user_id);

if (!rbac_can_view_vrm_assessment($user_id, $assessment)) {
    mysqli_close($db);
    vrm_audit_security_denied($user_id, 'get_assignment', $assessment_id, [
        'reason' => 'view_denied',
        'http_code' => 404,
    ]);
    // Avoid leaking existence to unauthorized callers.
    vrm_assignment_api_fail('Assessment not found', 404, 'get_assignment', $assessment_id, false);
}

$state = vrm_get_assignment_workflow_state($db, $assessment_id);
mysqli_close($db);

vrm_assignment_api_json([
    'success' => true,
    'data' => $state,
]);
