<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

require_once(realpath(__DIR__ . '/_assignment_common.php'));
require_once(realpath(__DIR__ . '/../../vrm/lib/VrmWorkflowService.php'));

/**
 * Compatibility wrapper — action alias "reopen".
 */

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    vrm_assignment_api_fail('Method not allowed', 405, 'reopen_assessment');
}

$user_id = api_secure_init(true);
$input = vrm_assignment_api_input();
$assessment_id = vrm_sanitize_int($input['assessment_id'] ?? 0, 0);
$notes = isset($input['notes']) ? vrm_sanitize_string($input['notes'], 2000) : null;

$db = vrm_assignment_api_db();
$assessment = vrm_assignment_api_require_assessment($db, $assessment_id, 'reopen_assessment', $user_id);

$result = VrmWorkflowService::transition($db, $assessment, VrmWorkflowService::ACTION_REOPEN, $user_id, [
    'notes' => $notes,
]);
mysqli_close($db);
vrm_assignment_api_from_service($result, 'reopen_assessment', $assessment_id);
