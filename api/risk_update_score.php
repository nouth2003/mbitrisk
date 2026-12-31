<?php

declare(strict_types=1);

/**
 * Standalone CE incremental scoring endpoint.
 * POST /api/risk_update_score.php  (JSON body: risk_id, changes, ce_status, guard_hash)
 */

require_once realpath(__DIR__ . '/../includes/api_secure_full.php');
require_once realpath(__DIR__ . '/../includes/functions.php');
require_once realpath(__DIR__ . '/../includes/api.php');
require_once realpath(__DIR__ . '/../includes/ce_incremental_scoring.php');

api_secure_init(true);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => false, 'error' => 'method_not_allowed']);
    exit;
}

api_ce_update_score();
