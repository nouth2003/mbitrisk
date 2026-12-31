<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

require_once(realpath(__DIR__ . '/../includes/api.php'));
require_once(realpath(__DIR__ . '/../../../includes/functions.php'));
require_once(realpath(__DIR__ . '/../../../includes/api_rbac.php'));
require_once(realpath(__DIR__ . '/../../../includes/artificial_intelligence.php'));
require_once(realpath(__DIR__ . '/ai_risk_treatment.php'));
require_once(realpath(__DIR__ . '/ai_risk_treatment_simulation.php'));

/**
 * POST /api/v2/ai/risk/treatment/dashboard
 *
 * Body (optional JSON):
 * {
 *   "risk_id": 123,
 *   "risk": { ... },
 *   "recommendation": { ... },
 *   "simulation": { ... }
 * }
 *
 * When only risk_id is provided, orchestrates 3D + 3E (requires both feature flags).
 */
function api_v2_ai_risk_treatment_dashboard(): void
{
    if (strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        api_v2_json_result(405, 'METHOD_NOT_ALLOWED', ['status' => 'error', 'message' => 'Method not allowed']);
        exit;
    }

    if (!ce_ai_risk_treatment_dashboard_enabled()) {
        api_v2_json_result(503, 'RISK_TREATMENT_DASHBOARD_DISABLED', [
            'status' => 'disabled',
            'message' => 'Risk treatment decision dashboard is not enabled',
        ]);
        exit;
    }

    ce_ai_risk_treatment_api_require_view_permission();

    $payload = ce_ai_risk_treatment_simulation_read_json_body();
    $riskId = (int) ($payload['risk_id'] ?? $_GET['risk_id'] ?? 0);

    if ($riskId <= 0 && isset($payload['risk']['risk_id'])) {
        $riskId = (int) $payload['risk']['risk_id'];
    }

    if ($riskId <= 0 && !isset($payload['simulation'])) {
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
        $fallbackUsed = false;

        if (isset($payload['simulation']) && isset($payload['recommendation']) && isset($payload['risk'])) {
            $dashboard = RiskTreatmentDashboardService::build($payload);
            $fallbackUsed = ($dashboard['summary'] === null);
        } elseif ($riskId > 0) {
            if (!ce_ai_risk_treatment_simulation_enabled()) {
                api_v2_json_result(503, 'RISK_TREATMENT_SIMULATION_DISABLED', [
                    'status' => 'disabled',
                    'message' => 'Risk treatment simulation is required for dashboard orchestration',
                ]);
                exit;
            }

            if (!ce_ai_risk_treatment_enabled() || !AIConfigRepository::hasApiKey()) {
                api_v2_json_result(503, 'RISK_TREATMENT_DISABLED', [
                    'status' => 'disabled',
                    'message' => 'AI risk treatment advisor is required for dashboard orchestration',
                ]);
                exit;
            }

            $dashboard = RiskTreatmentDashboardService::buildForRisk($riskId);
            $fallbackUsed = ($dashboard['summary'] === null);
        } else {
            $dashboard = RiskTreatmentDashboardService::fallbackPayload($riskId);
            $fallbackUsed = true;
        }

        if ($riskId > 0) {
            RiskTreatmentDashboardService::logDashboard($riskId, $dashboard, $fallbackUsed);
        }

        api_v2_json_result(200, 'SUCCESS', ce_ai_format_risk_treatment_dashboard_response($dashboard, $fallbackUsed));
    } catch (Throwable $e) {
        api_v2_json_result(500, 'DASHBOARD_FAILED', [
            'status' => 'error',
            'message' => ce_ai_sanitize_log_error($e->getMessage()),
        ]);
    }
}

/**
 * @return array<string, mixed>
 */
function ce_ai_format_risk_treatment_dashboard_response(array $dashboard, bool $fallbackUsed = false): array
{
    return array_merge([
        'status' => $fallbackUsed ? 'incomplete' : 'ok',
    ], $dashboard);
}
