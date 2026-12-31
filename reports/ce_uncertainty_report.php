<?php

declare(strict_types=1);

/**
 * Portfolio CE Uncertainty JSON report.
 *
 * URL: /reports/ce_uncertainty_report.php?format=json
 */

require_once realpath(__DIR__ . '/require_reporting_admin.php');
require_once realpath(__DIR__ . '/../modules/risk/components/ce_uncertainty_ui_helpers.php');
require_once realpath(__DIR__ . '/../modules/dashboard/ce_uncertainty_dashboard.php');

$filters = [
    'top_n' => max(1, min(50, (int) ($_GET['top_n'] ?? 15))),
    'limit' => max(0, (int) ($_GET['limit'] ?? CE_UNCERTAINTY_PORTFOLIO_DEFAULT_LIMIT)),
    'iterations' => max(10, min(5000, (int) ($_GET['iterations'] ?? CE_PORTFOLIO_UNCERTAINTY_DEFAULT_ITERATIONS))),
];

if (!isset($_GET['format']) || (string) $_GET['format'] !== 'json') {
    header('Location: portfolio_uncertainty.php');
    exit;
}

ce_uncertainty_rbac_require_portfolio(true);
header('Content-Type: application/json; charset=utf-8');
echo json_encode(ce_uncertainty_dashboard_json_payload($filters), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
