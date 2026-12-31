<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

require_once(realpath(__DIR__ . '/../includes/api.php'));
require_once(realpath(__DIR__ . '/../../../includes/functions.php'));
require_once(realpath(__DIR__ . '/../../../includes/api_rbac.php'));
require_once(realpath(__DIR__ . '/../../../includes/artificial_intelligence.php'));
require_once(realpath(__DIR__ . '/ai_control_analysis.php'));

/**
 * GET /ai/optimization/pareto?risk_id=123&audit=true
 */
function api_v2_ai_optimization_pareto(): void
{
    if (strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
        api_v2_json_result(405, 'METHOD_NOT_ALLOWED', ['status' => 'error', 'message' => 'Method not allowed']);
        exit;
    }

    if (!ce_ai_pareto_optimization_enabled()) {
        api_v2_json_result(503, 'PARETO_DISABLED', [
            'status' => 'disabled',
            'message' => 'Pareto optimization is not enabled',
        ]);
        exit;
    }

    ce_ai_control_intelligence_api_require_permission();

    $riskId = (int) ($_GET['risk_id'] ?? 0);
    if ($riskId <= 0) {
        api_v2_json_result(400, 'RISK_ID_REQUIRED', [
            'status' => 'error',
            'message' => 'risk_id is required',
        ]);
        exit;
    }

    if (!ce_ai_user_can_access_risk(api_rbac_user_id(), $riskId)) {
        api_v2_json_result(403, 'FORBIDDEN: risk not in user scope.', [
            'status' => 'error',
            'message' => 'Forbidden',
        ]);
        exit;
    }

    $result = ControlOptimizationService::computeParetoForRisk($riskId);
    $audit = filter_var($_GET['audit'] ?? false, FILTER_VALIDATE_BOOLEAN);

    if ($audit && ce_ai_decision_logging_enabled()) {
        DecisionLogService::logControlParetoGenerated(
            $riskId,
            (int) ($result['candidate_count'] ?? 0),
            (int) ($result['pareto_count'] ?? 0)
        );
    }

    api_v2_json_result(200, 'SUCCESS', [
        'status' => 'ok',
        'risk_id' => $riskId,
        'count' => (int) ($result['pareto_count'] ?? 0),
        'candidate_count' => (int) ($result['candidate_count'] ?? 0),
        'pareto_controls' => $result['pareto_controls'] ?? [],
    ]);
}

function ce_ai_user_can_access_risk(int $userId, int $riskId): bool
{
    if ($userId <= 0 || $riskId <= 0) {
        return false;
    }

    if (!function_exists('user_can_access_risk_in_scope')) {
        require_once realpath(__DIR__ . '/../../../includes/permissions.php');
    }

    return user_can_access_risk_in_scope($userId, $riskId);
}

/**
 * @return array<string, mixed>
 */
function ce_ai_build_pareto_api_response(int $riskId, array $result): array
{
    return [
        'status' => 'ok',
        'risk_id' => $riskId,
        'count' => (int) ($result['pareto_count'] ?? 0),
        'candidate_count' => (int) ($result['candidate_count'] ?? 0),
        'pareto_controls' => $result['pareto_controls'] ?? [],
    ];
}
