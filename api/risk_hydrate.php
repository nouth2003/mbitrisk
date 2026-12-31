<?php

declare(strict_types=1);

/**
 * Standalone CE risk scores hydration endpoint.
 * GET /api/risk_hydrate.php?risk_id=2905
 */

require_once realpath(__DIR__ . '/../includes/api_secure_full.php');
require_once realpath(__DIR__ . '/../includes/functions.php');
require_once realpath(__DIR__ . '/../includes/api.php');
require_once realpath(__DIR__ . '/../includes/ce_hydration.php');

api_secure_init(true);

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => false, 'error' => 'method_not_allowed']);
    exit;
}

api_ce_hydrate_risk_scores();
