<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');

require_once realpath(__DIR__ . '/../includes/api_secure_full.php');
require_once realpath(__DIR__ . '/../includes/functions.php');
require_once realpath(__DIR__ . '/../includes/ce_risk_scoring.php');
require_once realpath(__DIR__ . '/../includes/ce_optimization_ui.php');
require_once realpath(__DIR__ . '/../includes/ce_optimization_engine.php');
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
$risk_display_id = risk_api_require_risk_id($body['risk_id'] ?? null, 'optimize_controls');

if (!check_risk_access_permission($risk_display_id)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'access_denied']);
    exit;
}

if (!ce_ui_is_active()) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'ce_not_active']);
    exit;
}

$mitigation = get_mitigation_by_id($risk_display_id);
$mitigation_controls = is_array($mitigation) ? ($mitigation[0]['mitigation_controls'] ?? '') : '';
$mitigation_id = 0;
if (is_array($mitigation) && isset($mitigation[0])) {
    $mitigation_id = (int) ($mitigation[0]['mitigation_id'] ?? $mitigation[0]['id'] ?? 0);
}

if ($action === 'rank_contribution') {
    $ranked = ce_rank_control_contribution($risk_display_id);
    echo json_encode(['success' => true, 'contributions' => $ranked]);
    exit;
}

if ($action === 'simulate_preview') {
    $controls = $body['controls'] ?? [];
    if (!is_array($controls)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'invalid_controls']);
        exit;
    }

    $candidates = ce_optimization_build_candidates($risk_display_id, $mitigation_controls, $mitigation_id);
    $index = ce_optimization_index_candidates($candidates);
    $scenarios = [];
    foreach ($controls as $cid) {
        $cid = (int) $cid;
        if ($cid <= 0 || !isset($index[$cid])) {
            continue;
        }
        $c = $index[$cid];
        $scenarios[] = [
            'name' => 'add_control_' . $cid,
            'type' => 'add_control',
            'control' => [
                'control_id' => $cid,
                'effectiveness_likelihood' => (float) ($c['effectiveness_likelihood'] ?? 0),
                'effectiveness_impact' => (float) ($c['effectiveness_impact'] ?? 0),
                'status' => 'current',
            ],
        ];
    }

    if ($scenarios === []) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'no_valid_controls']);
        exit;
    }

    $sim = ce_simulate_scenarios($risk_display_id, $scenarios);
    echo json_encode(['success' => true, 'scenarios' => $sim]);
    exit;
}

$constraints_in = isset($body['constraints']) && is_array($body['constraints']) ? $body['constraints'] : [];

$budget_max = isset($constraints_in['budget_max']) ? (float) $constraints_in['budget_max'] : 0.0;
$max_controls = isset($constraints_in['max_controls']) ? (int) $constraints_in['max_controls'] : 0;
$time_max = isset($constraints_in['time_max']) ? (int) $constraints_in['time_max'] : 0;
$target_risk_score = isset($constraints_in['target_risk_score']) && $constraints_in['target_risk_score'] !== ''
    ? (float) $constraints_in['target_risk_score']
    : null;
$strategy = isset($constraints_in['strategy']) ? (string) $constraints_in['strategy'] : 'auto';

if (!empty($body['engine']) && (string) $body['engine'] === 'incremental') {
    $inc_mode = strtolower((string) ($constraints_in['mode'] ?? 'budget'));
    if (!in_array($inc_mode, ['budget', 'target', 'ranking'], true)) {
        $inc_mode = 'budget';
    }
    if ($inc_mode === 'budget' && $budget_max <= 0) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'invalid_budget']);
        exit;
    }
    if ($inc_mode === 'target' && !isset($constraints_in['target_ce'])) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'invalid_target_ce']);
        exit;
    }
    $inc_params = [
        'mode' => $inc_mode,
        'budget' => $budget_max > 0 ? $budget_max : null,
        'target_ce' => isset($constraints_in['target_ce']) ? (float) $constraints_in['target_ce'] : null,
        'constraints' => [
            'max_controls' => $max_controls > 0 ? $max_controls : PHP_INT_MAX,
            'required_categories' => $constraints_in['required_categories'] ?? [],
            'forbidden_controls' => $constraints_in['forbidden_controls'] ?? [],
        ],
        'explain' => !empty($constraints_in['explain']),
    ];
    $candidates_inc = ce_optimization_build_candidates($risk_display_id, $mitigation_controls, $mitigation_id);
    if ($candidates_inc === []) {
        echo json_encode(['success' => false, 'error' => 'no_candidates']);
        exit;
    }
    $inc_result = ce_optimize_controls_for_risk($risk_display_id, $candidates_inc, $inc_params);
    if (isset($inc_result['error'])) {
        echo json_encode(['success' => false, 'error' => $inc_result['error']]);
        exit;
    }
    echo json_encode(['success' => true, 'engine' => 'incremental', 'optimization' => $inc_result]);
    exit;
}

if ($budget_max <= 0 || $max_controls <= 0) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'invalid_constraints']);
    exit;
}

if ($time_max <= 0) {
    $time_max = 90;
}

$constraints = [
    'budget_max' => $budget_max,
    'max_controls' => $max_controls,
    'time_max' => $time_max,
    'strategy' => $strategy,
];
if ($target_risk_score !== null) {
    $constraints['target_risk_score'] = $target_risk_score;
}

$candidates = ce_optimization_build_candidates($risk_display_id, $mitigation_controls, $mitigation_id);
if ($candidates === []) {
    echo json_encode([
        'success' => false,
        'error' => 'no_candidates',
        'solutions' => [],
    ]);
    exit;
}

$result = ce_optimize_controls($risk_display_id, $candidates, $constraints);

if (isset($result['error'])) {
    echo json_encode(['success' => false, 'error' => $result['error'], 'solutions' => []]);
    exit;
}

$baseline = (float) ($result['baseline_score'] ?? 0);
$solutions = ce_optimization_format_solutions_for_api(
    $result['solutions'] ?? [],
    $candidates,
    $baseline
);

echo json_encode([
    'success' => true,
    'risk_id' => $risk_display_id,
    'baseline_score' => $baseline,
    'strategy' => $result['strategy'] ?? $strategy,
    'solutions' => $solutions,
]);
