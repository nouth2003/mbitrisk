<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

require_once(realpath(__DIR__ . '/../includes/vrm_assessment_approval.php'));
require_once(realpath(__DIR__ . '/../includes/vrm_workflow_logs.php'));
require_once(realpath(__DIR__ . '/../includes/vrm_api_bootstrap.php'));

$ctx = vrm_api_json_bootstrap('view');
$db = $ctx['db'];
$action = $ctx['action'];
$currentUserId = (int) $ctx['user_id'];

if (!rbac_can_admin_vrm($currentUserId)) {
    vrm_rbac_deny_json('Unauthorized', 403);
}

switch ($action) {
    case 'list':
        $assessments = vrm_get_assessments($db, $currentUserId, ['admin_all' => true]);
        echo json_encode(['success' => true, 'operation' => 'list', 'data' => $assessments]);
        break;

    default:
        echo json_encode(['success' => false, 'message' => 'Invalid action']);
        break;
}

mysqli_close($db);
