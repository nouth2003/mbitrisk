<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

require_once realpath(__DIR__ . '/../includes/api_secure_full.php');
require_once realpath(__DIR__ . '/../includes/rbac_sod.php');

header('Content-Type: application/json; charset=UTF-8');

$actor_id = api_secure_init(true);
require_once realpath(__DIR__ . '/../includes/rbac_api_security.php');
rbac_api_require_manage_assignments($actor_id);

$remediation_id = (int) ($_POST['remediation_id'] ?? $_POST['id'] ?? 0);
if ($remediation_id <= 0) {
    echo json_encode(['success' => false, 'message' => 'remediation_id is required']);
    exit;
}

$fields = [];
foreach (['status', 'owner_user_id', 'due_date', 'resolution_note'] as $key) {
    if (array_key_exists($key, $_POST)) {
        $fields[$key] = $_POST[$key];
    }
}

if ($fields === []) {
    echo json_encode(['success' => false, 'message' => 'No fields to update']);
    exit;
}

$result = rbac_sod_remediation_update($remediation_id, $fields, $actor_id);

if (!$result['success']) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => $result['error']]);
    exit;
}

echo json_encode([
    'success' => true,
    'remediation' => $result['remediation'],
]);
