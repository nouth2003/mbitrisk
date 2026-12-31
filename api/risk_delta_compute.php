<?php

declare(strict_types=1);

/**
 * Standalone CE delta compute endpoint.
 * POST /api/risk_delta_compute.php  (JSON body: risk_id, changes, ce_status)
 */

require_once realpath(__DIR__ . '/../includes/api_secure_full.php');
require_once realpath(__DIR__ . '/../includes/functions.php');
require_once realpath(__DIR__ . '/../includes/api.php');
require_once realpath(__DIR__ . '/../includes/ce_incremental_compute.php');

api_secure_init(true);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => false, 'error' => 'method_not_allowed']);
    exit;
}

api_ce_delta_compute();
