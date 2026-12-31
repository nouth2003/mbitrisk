<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

require_once(realpath(__DIR__ . '/_assignment_common.php'));
require_once(realpath(__DIR__ . '/../../vrm/includes/vrm_workflow_mail.php'));

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    vrm_assignment_api_fail('Method not allowed', 405, 'return_review');
}

$user_id = api_secure_init(true);
$input = vrm_assignment_api_input();
$assessment_id = vrm_sanitize_int($input['assessment_id'] ?? 0, 0);
$notes = isset($input['notes']) ? vrm_sanitize_string($input['notes'], 2000) : null;
$emailFields = vrm_workflow_email_fields_from_input($input);

$db = vrm_assignment_api_db();
$assessment = vrm_assignment_api_require_assessment($db, $assessment_id, 'return_review', $user_id);

// Phase 11.5 — from PENDING_TEAM_LEADER_APPROVAL only active TL may return.
$status = (string) ($assessment['status'] ?? '');
if ($status === 'PENDING_TEAM_LEADER_APPROVAL') {
    $allowed = rbac_can_vrm_review_approval($user_id, $assessment);
} else {
    $allowed = rbac_can_assign_vrm_reviewer($user_id, $assessment)
        || rbac_can_review_vrm_assessment($user_id, $assessment)
        || vrm_rbac_is_global_assignment_admin($user_id);
}

if (!$allowed) {
    mysqli_close($db);
    vrm_assignment_api_fail('Forbidden', 403, 'return_review', $assessment_id);
}

$result = vrm_return_review($db, $assessment_id, $user_id, $notes);

if (!empty($result['success']) && !empty($emailFields['send_email'])) {
    VrmWorkflowMailService::sendForAction(
        $db,
        VRM_MAIL_ACTION_RETURN_REVIEW,
        $assessment_id,
        $user_id,
        array_merge(['notes' => $notes], $emailFields),
        [
            'to_status' => (string) ($result['new_status'] ?? 'REVIEW_IN_PROGRESS'),
            'success' => true,
        ]
    );
}

mysqli_close($db);
vrm_assignment_api_from_service($result, 'return_review', $assessment_id);
