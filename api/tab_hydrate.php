<?php

declare(strict_types=1);

/**
 * Standalone tab CE hydration endpoint.
 * GET /api/tab_hydrate.php?tab=mitigation&risk_id=2905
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

if (!isset($_GET['tab'], $_GET['risk_id'])) {
    $_GET['section'] = 'tab';
    $_GET['tab_context'] = $_GET['tab'] ?? '';
} else {
    $_GET['section'] = 'tab';
}

api_ce_hydrate_panel();
