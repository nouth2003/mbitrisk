<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

require_once(realpath(__DIR__ . '/../includes/api.php'));
require_once(realpath(__DIR__ . '/../../../includes/functions.php'));
require_once(realpath(__DIR__ . '/../../../includes/api_rbac.php'));
require_once(realpath(__DIR__ . '/../../../includes/artificial_intelligence.php'));
require_once(realpath(__DIR__ . '/ai_cross_risk_optimization.php'));

/**
 * GET /api/v2/ai/risk/treatment?risk_id=123
 */
function api_v2_ai_risk_treatment(): void
{
    if (strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
        api_v2_json_result(405, 'METHOD_NOT_ALLOWED', ['status' => 'error', 'message' => 'Method not allowed']);
        exit;
    }

    if (!ce_ai_risk_treatment_enabled()) {
        api_v2_json_result(503, 'RISK_TREATMENT_DISABLED', [
            'status' => 'disabled',
            'message' => 'AI risk treatment advisor is not enabled',
        ]);
        exit;
    }

    ce_ai_risk_treatment_api_require_view_permission();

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

    if (!AIConfigRepository::hasApiKey()) {
        api_v2_json_result(503, 'AI_NOT_CONFIGURED', ['status' => 'error', 'message' => 'AI provider is not configured']);
        exit;
    }

    try {
        $recommendation = AIRiskTreatmentService::recommend($riskId);
        api_v2_json_result(200, 'SUCCESS', ce_ai_format_risk_treatment_response($recommendation));
    } catch (Throwable $e) {
        api_v2_json_result(500, 'TREATMENT_FAILED', [
            'status' => 'error',
            'message' => ce_ai_sanitize_log_error($e->getMessage()),
        ]);
    }
}

function ce_ai_risk_treatment_api_require_view_permission(): void
{
    if (api_rbac_user_id() <= 0) {
        api_v2_json_result(401, 'UNAUTHENTICATED: Authentication required.', [
            'status' => 'error',
            'message' => 'Authentication required',
        ]);
        exit;
    }

    if (!ce_ai_risk_treatment_user_can_view(api_rbac_user_id())) {
        api_v2_json_result(403, 'FORBIDDEN: ai_decision_view permission required.', [
            'status' => 'error',
            'message' => 'Forbidden',
        ]);
        exit;
    }
}

function ce_ai_risk_treatment_user_can_view(int $userId): bool
{
    if (!function_exists('ce_ai_decision_user_can_view')) {
        require_once realpath(__DIR__ . '/../../../includes/ce_ai/helpers.php');
    }

    return ce_ai_decision_user_can_view($userId);
}

/**
 * @return array<string, mixed>
 */
function ce_ai_format_risk_treatment_response(RiskTreatmentRecommendation $recommendation): array
{
    return [
        'status' => 'ok',
        'risk_id' => $recommendation->riskId,
        'recommendation' => [
            'recommended_action' => $recommendation->recommendedAction,
            'target_control_id' => $recommendation->targetControlId,
            'confidence' => $recommendation->confidence,
            'reasoning' => $recommendation->reasoning,
            'supporting_data' => $recommendation->supportingData,
        ],
        'metadata' => $recommendation->metadata,
    ];
}
