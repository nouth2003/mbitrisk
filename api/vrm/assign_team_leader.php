<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

require_once(realpath(__DIR__ . '/_assignment_common.php'));
require_once(realpath(__DIR__ . '/../../vrm/lib/VrmWorkflowService.php'));
require_once(realpath(__DIR__ . '/../../vrm/includes/vrm_workflow_mail.php'));

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    vrm_assignment_api_fail('Method not allowed', 405, 'assign_team_leader');
}

$user_id = api_secure_init(true);
$input = vrm_assignment_api_input();
$assessment_id = vrm_sanitize_int($input['assessment_id'] ?? 0, 0);
$assignee_id = vrm_sanitize_int($input['user_id'] ?? $input['assigned_user_id'] ?? 0, 0);
$notes = isset($input['notes']) ? vrm_sanitize_string($input['notes'], 2000) : null;
if ($assignee_id <= 0) {
    vrm_assignment_api_fail('user_id is required', 400, 'assign_team_leader');
}
if ($notes === null || trim($notes) === '') {
    vrm_assignment_api_fail('Notes are required', 400, 'assign_team_leader');
}
$also_send_raw = $input['also_send'] ?? $input['send'] ?? false;
$also_send = $also_send_raw === true
    || $also_send_raw === 1
    || $also_send_raw === '1'
    || $also_send_raw === 'true';
$emailFields = vrm_workflow_email_fields_from_input($input);

$db = vrm_assignment_api_db();
$assessment = vrm_assignment_api_require_assessment($db, $assessment_id, 'assign_team_leader', $user_id);

$result = VrmWorkflowService::transition($db, $assessment, VrmWorkflowService::ACTION_ASSIGN_TEAM_LEADER, $user_id, array_merge([
    'user_id' => $assignee_id,
    'notes' => $notes,
], $emailFields));

// Assign modal UX: Assign also performs Send → Team Leader (→ IN_REVIEW).
if (!empty($result['success']) && $also_send) {
    $fresh = vrm_assessment_load_context($db, $assessment_id);
    if ($fresh !== null) {
        $send = VrmWorkflowService::transition(
            $db,
            $fresh,
            VrmWorkflowService::ACTION_SEND_TO_TEAM_LEADER,
            $user_id,
            ['notes' => $notes, 'send_email' => false]
        );
        if (!empty($send['success'])) {
            $result['sent_to_team_leader'] = true;
            $result['action'] = 'assign_and_send_team_leader';
            $result['from_status'] = $result['from_status'] ?? null;
            $result['to_status'] = $send['to_status'] ?? 'IN_REVIEW';
            if (isset($send['team_leader_user_id'])) {
                $result['team_leader_user_id'] = $send['team_leader_user_id'];
            }
        } else {
            // Keep assign success; surface send failure for client retry/reload.
            $result['sent_to_team_leader'] = false;
            $result['send_error'] = (string) ($send['error'] ?? 'Send to Team Leader failed');
            $result['message'] = 'Team Leader assigned, but send failed: ' . $result['send_error'];
        }
    }
}

mysqli_close($db);

if (!empty($result['success']) && $also_send && empty($result['sent_to_team_leader'])) {
    // Partial success: HTTP 200 so UI can reload; include warning message.
    $payload = ['success' => true, 'partial' => true];
    foreach (['assignment', 'assignment_id', 'data', 'from_status', 'to_status', 'action', 'team_leader_user_id', 'sent_to_team_leader', 'send_error', 'message'] as $k) {
        if (array_key_exists($k, $result)) {
            $payload[$k] = $result[$k];
        }
    }
    vrm_assignment_api_json($payload, 200);
}

vrm_assignment_api_from_service($result, 'assign_team_leader', $assessment_id);
