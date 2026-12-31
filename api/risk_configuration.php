<?php

declare(strict_types=1);

require_once realpath(__DIR__ . '/_require_admin_api.php');
require_once realpath(__DIR__ . '/../includes/risk_configuration_ui.php');

api_require_admin_actor(false);

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'GET only.']);
    exit;
}

if (isset($_GET['heatmap'])) {
    $method = isset($_GET['method']) ? (string) $_GET['method'] : null;
    ob_start();
    display_risk_configuration_heatmap($method !== '' ? $method : null);
    $html = ob_get_clean();
    echo json_encode([
        'success' => true,
        'html' => $html,
        'grid' => risk_configuration_heatmap_payload($method !== '' ? $method : null),
    ]);
    exit;
}

if (!isset($_GET['preview'])) {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'GET preview or heatmap only.']);
    exit;
}

$likelihood = isset($_GET['likelihood']) ? (int) $_GET['likelihood'] : 0;
$impact = isset($_GET['impact']) ? (int) $_GET['impact'] : 0;
$score = isset($_GET['score']) && $_GET['score'] !== '' ? $_GET['score'] : null;

echo json_encode(risk_configuration_live_preview($impact, $likelihood, $score));
