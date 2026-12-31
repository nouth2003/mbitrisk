<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');

require_once realpath(__DIR__ . '/../includes/api_secure_full.php');
require_once realpath(__DIR__ . '/../includes/functions.php');
require_once realpath(__DIR__ . '/../includes/ce_risk_scoring_ui.php');
require_once realpath(__DIR__ . '/../includes/ce_control_promotion_engine.php');
require_once realpath(__DIR__ . '/../includes/risk_id_helper.php');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'method_not_allowed']);
    exit;
}

api_secure_init(true);

$raw = file_get_contents('php://input');
$body = json_decode($raw !== false ? $raw : '', true);
if (!is_array($body)) {
    $body = $_POST;
}

if (!function_exists('ce_ui_is_active') || !ce_ui_is_active()) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'ce_not_active']);
    exit;
}

$user_id = (int) ($body['user_id'] ?? ($_SESSION['uid'] ?? 0));
if ($user_id <= 0) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'invalid_user']);
    exit;
}

$body['user_id'] = $user_id;

$action = strtolower((string) ($body['action'] ?? 'approve'));
if ($action !== 'batch_promote') {
    $risk_id = risk_parse_api_risk_id($body['risk_id'] ?? null);
    if ($risk_id <= 0 && isset($body['risk_id'])) {
        risk_api_respond_invalid_risk_id($body['risk_id'], 'ce_promote_controls');
    }
    if ($risk_id > 0 && function_exists('check_risk_access_permission') && !check_risk_access_permission($risk_id)) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'access_denied', 'risk_id' => $risk_id]);
        exit;
    }
} elseif (is_array($body['items'] ?? null)) {
    foreach ($body['items'] as $item) {
        if (!is_array($item)) {
            continue;
        }
        $rid = risk_parse_api_risk_id($item['risk_id'] ?? null);
        if ($rid <= 0 && isset($item['risk_id'])) {
            risk_api_respond_invalid_risk_id($item['risk_id'], 'ce_promote_controls.batch');
        }
        if ($rid > 0 && function_exists('check_risk_access_permission') && !check_risk_access_permission($rid)) {
            http_response_code(403);
            echo json_encode(['success' => false, 'error' => 'access_denied', 'risk_id' => $rid]);
            exit;
        }
    }
}

$result = ce_promote_controls($body);

if (empty($result['ok']) && !empty($result['errors']) && empty($result['promoted_controls']) && empty($result['activated_controls'])) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'promotion_failed', 'result' => $result]);
    exit;
}

echo json_encode(['success' => !empty($result['ok']), 'result' => $result]);
