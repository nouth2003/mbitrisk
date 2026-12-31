<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

require_once(realpath(__DIR__ . '/_assignment_common.php'));

/**
 * Team Leader submits assessment into existing approval workflow (Draft → Submitted).
 */

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    vrm_assignment_api_fail('Method not allowed', 405, 'send_for_approval');
}

$user_id = api_secure_init(true);
$input = vrm_assignment_api_input();
$assessment_id = vrm_sanitize_int($input['assessment_id'] ?? 0, 0);
$notes = isset($input['notes']) ? vrm_sanitize_string($input['notes'], 2000) : null;

$db = vrm_assignment_api_db();
$assessment = vrm_assignment_api_require_assessment($db, $assessment_id, 'send_for_approval', $user_id);

// Phase 11.7 — block Phase 11 lifecycle statuses (use dedicated endpoints).
$status = (string) ($assessment['status'] ?? '');
$phase11Blocked = [
    'ASSIGNED_TO_TEAM_LEADER',
    'IN_REVIEW',
    'PENDING_TEAM_LEADER_APPROVAL',
    'FINAL_APPROVED',
];
if (in_array($status, $phase11Blocked, true)) {
    mysqli_close($db);
    vrm_audit_security_denied($user_id, 'send_for_approval', $assessment_id, [
        'reason' => 'phase11_use_dedicated_flow',
        'status' => $status,
        'http_code' => 400,
    ]);
    vrm_assignment_api_fail(
        'Use Send To Team Leader / Approve Review for this assessment status',
        400,
        'send_for_approval',
        $assessment_id,
        false
    );
}
if ($status !== 'Review_Completed') {
    mysqli_close($db);
    vrm_assignment_api_fail(
        'Assessment cannot be sent for approval from status ' . $status,
        400,
        'send_for_approval',
        $assessment_id
    );
}

if (!rbac_can_submit_vrm_assessment_review($user_id, $assessment)) {
    mysqli_close($db);
    vrm_assignment_api_fail('Forbidden', 403, 'send_for_approval', $assessment_id);
}

$result = vrm_submit_for_approval($db, $assessment_id, $user_id, $notes);
mysqli_close($db);
vrm_assignment_api_from_service($result, 'send_for_approval', $assessment_id);
