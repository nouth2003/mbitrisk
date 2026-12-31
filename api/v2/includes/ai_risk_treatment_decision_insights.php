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
 * GET /api/v2/ai/risk/treatment/decision/insights
 */
function api_v2_ai_risk_treatment_decision_insights(): void
{
    if (strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
        api_v2_json_result(405, 'METHOD_NOT_ALLOWED', ['status' => 'error', 'message' => 'Method not allowed']);
        exit;
    }

    if (!ce_ai_risk_treatment_calibration_enabled()) {
        api_v2_json_result(503, 'RISK_TREATMENT_CALIBRATION_DISABLED', [
            'status' => 'disabled',
            'message' => 'Risk treatment calibration is not enabled',
        ]);
        exit;
    }

    ce_ai_risk_treatment_api_require_view_permission();

    try {
        $insights = RiskTreatmentCalibrationService::getInsightsPayload();
        api_v2_json_result(200, 'SUCCESS', array_merge(['status' => 'ok'], $insights));
    } catch (Throwable $e) {
        api_v2_json_result(500, 'INSIGHTS_FAILED', [
            'status' => 'error',
            'message' => ce_ai_sanitize_log_error($e->getMessage()),
        ]);
    }
}
