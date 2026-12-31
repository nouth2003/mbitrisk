<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

require_once(realpath(__DIR__ . '/../includes/api.php'));
require_once(realpath(__DIR__ . '/../../../includes/functions.php'));
require_once(realpath(__DIR__ . '/../../../includes/api_rbac.php'));
require_once(realpath(__DIR__ . '/../../../includes/artificial_intelligence.php'));
require_once(realpath(__DIR__ . '/ai_risk_treatment.php'));

/**
 * POST /api/v2/ai/risk/treatment/simulate
 *
 * Body (optional JSON):
 * {
 *   "risk_id": 123,
 *   "recommended_action": { "action": "enhance_control", "target_control_id": 100 },
 *   "context": { ... full simulation input ... }
 * }
 */
function api_v2_ai_risk_treatment_simulate(): void
{
    if (strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        api_v2_json_result(405, 'METHOD_NOT_ALLOWED', ['status' => 'error', 'message' => 'Method not allowed']);
        exit;
    }

    if (!ce_ai_risk_treatment_simulation_enabled()) {
        api_v2_json_result(503, 'RISK_TREATMENT_SIMULATION_DISABLED', [
            'status' => 'disabled',
            'message' => 'Risk treatment simulation is not enabled',
        ]);
        exit;
    }

    ce_ai_risk_treatment_api_require_view_permission();

    $payload = ce_ai_risk_treatment_simulation_read_json_body();
    $riskId = (int) ($payload['risk_id'] ?? $_GET['risk_id'] ?? 0);

    if ($riskId <= 0 && isset($payload['context']['risk']['risk_id'])) {
        $riskId = (int) $payload['context']['risk']['risk_id'];
    }

    if ($riskId <= 0 && !isset($payload['context'])) {
        api_v2_json_result(400, 'RISK_ID_REQUIRED', [
            'status' => 'error',
            'message' => 'risk_id is required',
        ]);
        exit;
    }

    if ($riskId > 0 && !ce_ai_user_can_access_risk(api_rbac_user_id(), $riskId)) {
        api_v2_json_result(403, 'FORBIDDEN: risk not in user scope.', [
            'status' => 'error',
            'message' => 'Forbidden',
        ]);
        exit;
    }

    try {
        if (isset($payload['context']) && is_array($payload['context'])) {
            $context = $payload['context'];
            if ($riskId > 0 && !isset($context['risk']['risk_id'])) {
                $context['risk']['risk_id'] = $riskId;
            }
            if (isset($payload['recommended_action']) && is_array($payload['recommended_action'])) {
                $context['recommended_action'] = $payload['recommended_action'];
            }
            $result = RiskTreatmentSimulationService::simulate($context);
            if ($riskId > 0) {
                $result->riskId = $riskId;
            }
        } else {
            $recommendedAction = isset($payload['recommended_action']) && is_array($payload['recommended_action'])
                ? $payload['recommended_action']
                : null;
            $result = RiskTreatmentSimulationService::simulateForRisk($riskId, $recommendedAction);
        }

        RiskTreatmentSimulationService::logSimulation($result);
        api_v2_json_result(200, 'SUCCESS', ce_ai_format_risk_treatment_simulation_response($result));
    } catch (Throwable $e) {
        api_v2_json_result(500, 'SIMULATION_FAILED', [
            'status' => 'error',
            'message' => ce_ai_sanitize_log_error($e->getMessage()),
        ]);
    }
}

/**
 * @return array<string, mixed>
 */
function ce_ai_risk_treatment_simulation_read_json_body(): array
{
    $raw = file_get_contents('php://input');
    if (!is_string($raw) || trim($raw) === '') {
        return [];
    }

    $decoded = json_decode($raw, true);

    return is_array($decoded) ? $decoded : [];
}

/**
 * @return array<string, mixed>
 */
function ce_ai_format_risk_treatment_simulation_response(RiskTreatmentSimulationResult $result): array
{
    $payload = $result->toSimulationPayload();

    return array_merge([
        'status' => 'ok',
        'risk_id' => $result->riskId,
    ], $payload);
}

/**
 * POST /api/v2/ai/risk/treatment/simulate/compare
 *
 * Body (optional JSON):
 * {
 *   "risk_id": 123,
 *   "context": { ... full comparison input without recommended_action ... }
 * }
 */
function api_v2_ai_risk_treatment_simulate_compare(): void
{
    if (strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        api_v2_json_result(405, 'METHOD_NOT_ALLOWED', ['status' => 'error', 'message' => 'Method not allowed']);
        exit;
    }

    if (!ce_ai_risk_treatment_simulation_enabled()) {
        api_v2_json_result(503, 'RISK_TREATMENT_SIMULATION_DISABLED', [
            'status' => 'disabled',
            'message' => 'Risk treatment simulation is not enabled',
        ]);
        exit;
    }

    ce_ai_risk_treatment_api_require_view_permission();

    $payload = ce_ai_risk_treatment_simulation_read_json_body();
    $riskId = (int) ($payload['risk_id'] ?? $_GET['risk_id'] ?? 0);

    if ($riskId <= 0 && isset($payload['context']['risk']['risk_id'])) {
        $riskId = (int) $payload['context']['risk']['risk_id'];
    }

    if ($riskId <= 0 && !isset($payload['context'])) {
        api_v2_json_result(400, 'RISK_ID_REQUIRED', [
            'status' => 'error',
            'message' => 'risk_id is required',
        ]);
        exit;
    }

    if ($riskId > 0 && !ce_ai_user_can_access_risk(api_rbac_user_id(), $riskId)) {
        api_v2_json_result(403, 'FORBIDDEN: risk not in user scope.', [
            'status' => 'error',
            'message' => 'Forbidden',
        ]);
        exit;
    }

    try {
        if (isset($payload['context']) && is_array($payload['context'])) {
            $context = $payload['context'];
            if ($riskId > 0 && !isset($context['risk']['risk_id'])) {
                $context['risk']['risk_id'] = $riskId;
            }
            $comparison = RiskTreatmentSimulationService::compareScenarios($context);
            if ($riskId > 0) {
                $comparison->riskId = $riskId;
            }
        } else {
            $comparison = RiskTreatmentSimulationService::compareScenariosForRisk($riskId);
        }

        RiskTreatmentSimulationService::logComparison($comparison);
        api_v2_json_result(200, 'SUCCESS', ce_ai_format_risk_treatment_comparison_response($comparison));
    } catch (Throwable $e) {
        api_v2_json_result(500, 'COMPARISON_FAILED', [
            'status' => 'error',
            'message' => ce_ai_sanitize_log_error($e->getMessage()),
        ]);
    }
}

/**
 * @return array<string, mixed>
 */
function ce_ai_format_risk_treatment_comparison_response(RiskTreatmentComparisonResult $comparison): array
{
    return array_merge([
        'status' => 'ok',
    ], $comparison->toPayload());
}
