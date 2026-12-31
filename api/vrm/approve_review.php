<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

require_once(realpath(__DIR__ . '/_assignment_common.php'));
require_once(realpath(__DIR__ . '/../../vrm/lib/VrmWorkflowService.php'));
require_once(realpath(__DIR__ . '/../../vrm/includes/vrm_workflow_mail.php'));

/**
 * Compatibility wrapper — action alias "approve".
 */

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    vrm_assignment_api_fail('Method not allowed', 405, 'approve_review');
}

$user_id = api_secure_init(true);
$input = vrm_assignment_api_input();
$assessment_id = vrm_sanitize_int($input['assessment_id'] ?? 0, 0);
$comment = isset($input['comment'])
    ? vrm_sanitize_string($input['comment'], 2000)
    : (isset($input['notes']) ? vrm_sanitize_string($input['notes'], 2000) : null);
$emailFields = vrm_workflow_email_fields_from_input($input);

$db = vrm_assignment_api_db();
$assessment = vrm_assignment_api_require_assessment($db, $assessment_id, 'approve_review', $user_id);

$result = VrmWorkflowService::transition($db, $assessment, VrmWorkflowService::ACTION_APPROVE, $user_id, array_merge([
    'comment' => $comment,
    'notes' => $comment,
], $emailFields));
mysqli_close($db);
vrm_assignment_api_from_service($result, 'approve_review', $assessment_id);
