<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');

require_once realpath(__DIR__ . '/../includes/api_secure_full.php');
require_once realpath(__DIR__ . '/../includes/functions.php');
require_once realpath(__DIR__ . '/../includes/ce_optimization_engine.php');
require_once realpath(__DIR__ . '/../includes/ce_optimization_ui.php');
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

$action = isset($body['action']) ? (string) $body['action'] : 'optimize';
$risk_display_id = 0;
if (array_key_exists('risk_id', $body) && $body['risk_id'] !== null && $body['risk_id'] !== '') {
    $risk_display_id = risk_api_require_risk_id($body['risk_id'], 'ce_optimize_controls');
}

if (!ce_ui_is_active()) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'ce_not_active']);
    exit;
}

$mode = strtolower((string) ($body['mode'] ?? 'budget'));
$params = [
    'mode' => $mode,
    'budget' => isset($body['budget']) ? (float) $body['budget'] : null,
    'target_ce' => isset($body['target_ce']) ? (float) $body['target_ce'] : null,
    'constraints' => is_array($body['constraints'] ?? null) ? $body['constraints'] : [],
    'allow_degrading' => !empty($body['allow_degrading']),
    'explain' => !empty($body['explain']),
    'metric' => (string) ($body['metric'] ?? 'combined'),
];

if ($action === 'benchmark') {
    $params['current_controls'] = is_array($body['current_controls'] ?? null) ? $body['current_controls'] : [];
    $params['candidate_controls'] = is_array($body['candidate_controls'] ?? null) ? $body['candidate_controls'] : [];
    $iterations = isset($body['iterations']) ? (int) $body['iterations'] : 50;
    $bench = ce_optimize_controls_incremental_benchmark($params, $iterations);
    echo json_encode(['success' => true, 'benchmark' => $bench]);
    exit;
}

if ($risk_display_id > 0) {
    if (!check_risk_access_permission($risk_display_id)) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'access_denied']);
        exit;
    }

    $mitigation = get_mitigation_by_id($risk_display_id);
    $mitigation_controls = is_array($mitigation) ? ($mitigation[0]['mitigation_controls'] ?? '') : '';
    $mitigation_id = 0;
    if (is_array($mitigation) && isset($mitigation[0])) {
        $mitigation_id = (int) ($mitigation[0]['mitigation_id'] ?? $mitigation[0]['id'] ?? 0);
    }

    $candidates = is_array($body['candidate_controls'] ?? null) && $body['candidate_controls'] !== []
        ? $body['candidate_controls']
        : ce_optimization_build_candidates($risk_display_id, $mitigation_controls, $mitigation_id);

    if ($candidates === []) {
        echo json_encode(['success' => false, 'error' => 'no_candidates']);
        exit;
    }

    $result = ce_optimize_controls_for_risk($risk_display_id, $candidates, $params);
} else {
    $params['current_controls'] = is_array($body['current_controls'] ?? null) ? $body['current_controls'] : [];
    $params['candidate_controls'] = is_array($body['candidate_controls'] ?? null) ? $body['candidate_controls'] : [];

    if ($params['candidate_controls'] === []) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'missing_candidates']);
        exit;
    }

    if ($mode === 'budget' && ($params['budget'] === null || $params['budget'] <= 0)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'invalid_budget']);
        exit;
    }

    $result = ce_optimize_controls_incremental($params);
}

if (isset($result['error'])) {
    echo json_encode(['success' => false, 'error' => $result['error']]);
    exit;
}

echo json_encode([
    'success' => true,
    'optimization' => $result,
]);
