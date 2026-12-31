<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

require_once realpath(__DIR__ . '/../includes/ai_control_analysis_history.php');

if (!function_exists('api_v2_is_authenticated') || !api_v2_is_authenticated()) {
    http_response_code(401);
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode([
        'success' => false,
        'status' => 'error',
        'message' => 'Authentication required',
    ]);
    exit;
}

$uri = (string) ($_SERVER['REQUEST_URI'] ?? '');
if (strpos($uri, '/compare') !== false || isset($_GET['history_a'])) {
    api_v2_ai_control_analysis_history_compare();
    exit;
}

api_v2_ai_control_analysis_history();
