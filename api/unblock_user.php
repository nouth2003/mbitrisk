<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
* License, v. 2.0. If a copy of the MPL was not distributed with this
* file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * Admin Unblock User API
 * Resets user_security_state to NORMAL
 * Requires GLOBAL_ADMIN role
 */

header('Content-Type: application/json');

// Unified API security middleware
require_once(realpath(__DIR__ . '/../includes/api_secure_full.php'));
$user_id = api_secure_init(true); // POST request, validate CSRF

// Load required files
require_once(realpath(__DIR__ . '/../includes/functions.php'));
require_once(realpath(__DIR__ . '/../includes/anomaly.php'));
require_once(realpath(__DIR__ . '/../includes/api_rbac.php'));

// Check if user is logged in
if (!isset($_SESSION['uid'])) {
    echo json_encode([
        'success' => false,
        'error' => 'Not authenticated'
    ]);
    exit;
}

if (!api_rbac_is_system_admin()) {
    echo json_encode([
        'success' => false,
        'error' => 'Insufficient permissions. System administrator required.'
    ]);
    exit;
}

// Get request method
$method = $_SERVER['REQUEST_METHOD'];

$response = [
    'success' => false,
    'data' => null,
    'error' => null
];

if ($method === 'POST') {
    // Get user_id from POST body
    $input = json_decode(file_get_contents('php://input'), true);
    $user_id = isset($input['user_id']) ? (int)$input['user_id'] : 0;

    if ($user_id <= 0) {
        $response['error'] = 'user_id is required';
        echo json_encode($response);
        exit;
    }

    try {
        $db = db_open();

        // Reset user security state to NORMAL
        $stmt = $db->prepare("
            INSERT INTO user_security_state (user_id, risk_level, anomaly_count, last_anomaly_at, blocked_until)
            VALUES (:user_id, 'NORMAL', 0, NULL, NULL)
            ON DUPLICATE KEY UPDATE
                risk_level = 'NORMAL',
                anomaly_count = 0,
                last_anomaly_at = NULL,
                blocked_until = NULL,
                updated_at = NOW()
        ");
        $stmt->bindParam(':user_id', $user_id, PDO::PARAM_INT);
        $result = $stmt->execute();
        db_close($db);

        if ($result) {
            // Log the unblock action to rbac_audit_log
            require_once(realpath(__DIR__ . '/../includes/middleware.php'));
            log_rbac_action($current_user_id, 'user_unblock', 'success', [
                'target_user_id' => $user_id,
                'action' => 'reset_security_state'
            ]);

            $response['success'] = true;
            $response['data'] = [
                'user_id' => $user_id,
                'risk_level' => 'NORMAL',
                'message' => 'User security state has been reset to NORMAL'
            ];
        } else {
            $response['error'] = 'Failed to reset user security state';
        }
    } catch (Exception $e) {
        $response['error'] = $e->getMessage();
        error_log("Unblock user API error: " . $e->getMessage());
    }
} elseif ($method === 'GET') {
    // Get user_id from query parameter
    $user_id = isset($_GET['user_id']) ? (int)$_GET['user_id'] : 0;

    if ($user_id <= 0) {
        $response['error'] = 'user_id is required';
        echo json_encode($response);
        exit;
    }

    try {
        // Get current user security state
        $state = get_user_security_state($user_id);
        $response['success'] = true;
        $response['data'] = $state;
    } catch (Exception $e) {
        $response['error'] = $e->getMessage();
        error_log("Get user state error: " . $e->getMessage());
    }
} else {
    $response['error'] = 'Invalid method. Use POST to unblock, GET to check state';
}

// Output JSON response
echo json_encode($response, JSON_PRETTY_PRINT);
?>
