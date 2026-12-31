<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');

require_once realpath(__DIR__ . '/../includes/api_secure_full.php');
require_once realpath(__DIR__ . '/../includes/functions.php');
require_once realpath(__DIR__ . '/../includes/ce_portfolio_optimization_api.php');
require_once realpath(__DIR__ . '/../includes/ce_profiler.php');

ce_profiler_start_request([
    'context' => 'portfolio',
    'request_id' => uniqid('ceprof_', true),
]);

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

$validated = ce_portfolio_api_validate_request($body);
if (empty($validated['ok'])) {
    $http = (int) ($validated['http'] ?? 400);
    http_response_code($http);
    $err = ['success' => false, 'error' => (string) ($validated['error'] ?? 'validation_failed')];
    if (isset($validated['risk_id'])) {
        $err['risk_id'] = (int) $validated['risk_id'];
    }
    if (isset($validated['index'])) {
        $err['index'] = (int) $validated['index'];
    }
    echo json_encode($err);
    exit;
}

$params = (array) $validated['params'];
$result = ce_portfolio_api_execute($params);

if (isset($result['error'])) {
    echo json_encode(['success' => false, 'error' => $result['error']]);
    exit;
}

$out = [
    'success' => true,
    'portfolio' => $result,
];

if (!empty($body['include_target_planning_hook'])) {
    $out['target_planning_hook'] = ce_portfolio_api_target_planning_hook($result);
}

$report = ce_profiler_flush();
if (is_array($report)) {
    $out['_ce_profiler'] = [
        'total_time_ms' => $report['total_time_ms'] ?? 0,
        'top_slowest' => $report['top_slowest'] ?? [],
        'db_hotspots' => $report['db_hotspots'] ?? [],
        'warnings' => $report['warnings'] ?? [],
        'top_repeaters' => $report['top_repeaters'] ?? [],
        'cascade_flags' => $report['cascade_flags'] ?? [],
        'call_counts' => $report['call_counts'] ?? [],
        'guard_mode' => $report['guard_mode'] ?? '',
        'schema_stats' => $report['schema_stats'] ?? [],
    ];
}

echo json_encode($out);
