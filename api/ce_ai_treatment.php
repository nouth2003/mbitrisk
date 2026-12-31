<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');

require_once realpath(__DIR__ . '/../includes/api_secure_full.php');
require_once realpath(__DIR__ . '/../includes/functions.php');
require_once realpath(__DIR__ . '/../includes/ce_ai_treatment_session_api.php');

$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
$action = (string) ($_GET['action'] ?? '');

if ($method === 'GET') {
    api_secure_init(false);

    $riskId = (int) ($_GET['risk_id'] ?? 0);

    switch ($action) {
        case 'advisor':
            ce_ai_treatment_session_handle_advisor($riskId);
            break;
        case 'feedback':
            ce_ai_treatment_session_handle_feedback_latest($riskId);
            break;
        case 'insights':
            ce_ai_treatment_session_handle_insights();
            break;
        default:
            ce_ai_treatment_session_json_error('invalid_action', 'Unknown action', 400);
    }
    exit;
}

if ($method === 'POST') {
    api_secure_init(true);

    $body = ce_ai_treatment_session_read_json_body();
    $riskId = (int) ($body['risk_id'] ?? $_GET['risk_id'] ?? 0);
    $action = $action !== '' ? $action : (string) ($body['action'] ?? '');

    switch ($action) {
        case 'compare':
            ce_ai_treatment_session_handle_compare($riskId);
            break;
        case 'dashboard':
            ce_ai_treatment_session_handle_dashboard($riskId);
            break;
        default:
            ce_ai_treatment_session_json_error('invalid_action', 'Unknown action', 400);
    }
    exit;
}

http_response_code(405);
echo json_encode(['success' => false, 'error' => 'method_not_allowed']);
