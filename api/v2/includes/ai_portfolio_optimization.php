<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

require_once(realpath(__DIR__ . '/../includes/api.php'));
require_once(realpath(__DIR__ . '/../../../includes/functions.php'));
require_once(realpath(__DIR__ . '/../../../includes/api_rbac.php'));
require_once(realpath(__DIR__ . '/../../../includes/artificial_intelligence.php'));
require_once(realpath(__DIR__ . '/ai_optimization.php'));
require_once(realpath(__DIR__ . '/ai_control_analysis.php'));

/**
 * POST /ai/optimization/portfolio
 */
function api_v2_ai_optimization_portfolio(): void
{
    if (strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        api_v2_json_result(405, 'METHOD_NOT_ALLOWED', ['status' => 'error', 'message' => 'Method not allowed']);
        exit;
    }

    if (!ce_ai_portfolio_optimization_enabled()) {
        api_v2_json_result(503, 'PORTFOLIO_OPTIMIZATION_DISABLED', [
            'status' => 'disabled',
            'message' => 'Portfolio optimization is not enabled',
        ]);
        exit;
    }

    ce_ai_control_intelligence_api_require_permission();

    $payload = json_decode(file_get_contents('php://input') ?: '', true);
    if (!is_array($payload)) {
        api_v2_json_result(400, 'INVALID_JSON', ['status' => 'error', 'message' => 'Invalid JSON body']);
        exit;
    }

    $riskIds = array_values(array_unique(array_filter(array_map('intval', (array) ($payload['risk_ids'] ?? [])))));
    if ($riskIds === []) {
        api_v2_json_result(400, 'RISK_IDS_REQUIRED', [
            'status' => 'error',
            'message' => 'risk_ids is required',
        ]);
        exit;
    }

    $userId = api_rbac_user_id();
    foreach ($riskIds as $riskId) {
        if (!ce_ai_user_can_access_risk($userId, $riskId)) {
            api_v2_json_result(403, 'FORBIDDEN: risk not in user scope.', [
                'status' => 'error',
                'message' => 'Forbidden',
            ]);
            exit;
        }
    }

    $budget = (float) ($payload['budget'] ?? 0);
    if ($budget < 0) {
        api_v2_json_result(400, 'INVALID_BUDGET', [
            'status' => 'error',
            'message' => 'budget must be zero or greater',
        ]);
        exit;
    }

    $candidates = PortfolioOptimizationService::getPortfolioCandidates($riskIds);
    $result = PortfolioOptimizationService::optimize($riskIds, $budget);

    $audit = filter_var($payload['audit'] ?? $_GET['audit'] ?? false, FILTER_VALIDATE_BOOLEAN);
    if ($audit && ce_ai_decision_logging_enabled()) {
        DecisionLogService::logControlPortfolioOptimizationGenerated(
            $riskIds,
            count($candidates['controls']),
            count($result->selectedControls),
            $budget
        );
    }

    api_v2_json_result(200, 'SUCCESS', PortfolioOptimizationService::formatApiResponse(
        $result,
        $candidates['coverage_map']
    ));
}

/**
 * @return array<string, mixed>
 */
function ce_ai_build_portfolio_api_response(array $riskIds, float $budget): array
{
    $candidates = PortfolioOptimizationService::getPortfolioCandidates($riskIds);
    $result = PortfolioOptimizationService::optimize($riskIds, $budget);

    return PortfolioOptimizationService::formatApiResponse($result, $candidates['coverage_map']);
}
