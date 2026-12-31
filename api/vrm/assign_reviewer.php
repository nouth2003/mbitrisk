<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

require_once(realpath(__DIR__ . '/_assignment_common.php'));
require_once(realpath(__DIR__ . '/../../vrm/lib/VrmWorkflowService.php'));
require_once(realpath(__DIR__ . '/../../vrm/includes/vrm_workflow_mail.php'));

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    vrm_assignment_api_fail('Method not allowed', 405, 'assign_reviewer');
}

$user_id = api_secure_init(true);
$input = vrm_assignment_api_input();
$assessment_id = vrm_sanitize_int($input['assessment_id'] ?? 0, 0);
$assignee_id = vrm_sanitize_int($input['user_id'] ?? $input['assigned_user_id'] ?? 0, 0);
$notes = isset($input['notes']) ? vrm_sanitize_string($input['notes'], 2000) : null;
if ($assignee_id <= 0) {
    vrm_assignment_api_fail('user_id is required', 400, 'assign_reviewer');
}
if ($notes === null || trim($notes) === '') {
    vrm_assignment_api_fail('Notes are required', 400, 'assign_reviewer');
}
$emailFields = vrm_workflow_email_fields_from_input($input);

$db = vrm_assignment_api_db();
$assessment = vrm_assignment_api_require_assessment($db, $assessment_id, 'assign_reviewer', $user_id);

$result = VrmWorkflowService::transition($db, $assessment, VrmWorkflowService::ACTION_ASSIGN_REVIEWER, $user_id, array_merge([
    'user_id' => $assignee_id,
    'notes' => $notes,
], $emailFields));
mysqli_close($db);
vrm_assignment_api_from_service($result, 'assign_reviewer', $assessment_id);
