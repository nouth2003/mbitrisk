<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

require_once(realpath(__DIR__ . '/../../includes/authenticate.php'));
require_once(realpath(__DIR__ . '/../includes/vrm_rbac.php'));
require_once(realpath(__DIR__ . '/../includes/vrm_api_security.php'));
require_once(realpath(__DIR__ . '/../includes/vrm_assessment_approval.php'));

header('Content-Type: application/json; charset=UTF-8');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Method not allowed']);
    exit;
}

add_session_check([]);

$user_id = (int) ($_SESSION['uid'] ?? 0);
if ($user_id <= 0) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Not authenticated']);
    exit;
}

if (!rbac_can_admin_vrm($user_id)) {
    if (function_exists('vrm_log_unauthorized_access')) {
        vrm_log_unauthorized_access('delete_assessment', (int) ($_POST['id'] ?? 0));
    }
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
    exit;
}

vrm_verify_csrf();

$assessment_id = (int) ($_POST['id'] ?? $_POST['assessment_id'] ?? 0);

$db = @mysqli_connect(DB_HOSTNAME, DB_USERNAME, DB_PASSWORD, DB_DATABASE, (int) DB_PORT);
if ($db === false) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Database connection failed']);
    exit;
}

$result = vrm_delete_assessment($db, $assessment_id, $user_id);
mysqli_close($db);

if (!$result['success']) {
    $code = ($result['message'] ?? '') === 'Assessment not found' ? 404 : 400;
    http_response_code($code);
}

echo json_encode([
    'success' => (bool) $result['success'],
    'operation' => 'delete',
    'message' => $result['message'] ?? ($result['success'] ? 'Assessment deleted successfully' : 'Delete failed'),
]);
