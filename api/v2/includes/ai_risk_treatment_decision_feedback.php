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
 * POST /api/v2/ai/risk/treatment/decision/feedback
 *
 * Records and evaluates a human treatment decision against recommendation and simulation.
 */
function api_v2_ai_risk_treatment_decision_feedback(): void
{
    if (strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        api_v2_json_result(405, 'METHOD_NOT_ALLOWED', ['status' => 'error', 'message' => 'Method not allowed']);
        exit;
    }

    if (!ce_ai_risk_treatment_decision_feedback_enabled()) {
        api_v2_json_result(503, 'RISK_TREATMENT_DECISION_FEEDBACK_DISABLED', [
            'status' => 'disabled',
            'message' => 'Risk treatment decision feedback is not enabled',
        ]);
        exit;
    }

    ce_ai_risk_treatment_decision_feedback_require_manage_permission();

    $payload = ce_ai_risk_treatment_decision_feedback_read_json_body();
    $riskId = (int) ($payload['risk']['risk_id'] ?? $payload['risk_id'] ?? 0);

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

    if (!isset($payload['decision']) || !is_array($payload['decision'])) {
        api_v2_json_result(400, 'DECISION_REQUIRED', [
            'status' => 'error',
            'message' => 'decision is required',
        ]);
        exit;
    }

    try {
        $feedback = RiskTreatmentDecisionFeedbackService::evaluate($payload);
        RiskTreatmentDecisionFeedbackService::logFeedback(
            $riskId,
            $feedback,
            $feedback['decision_summary'] ?? []
        );

        if (ce_ai_risk_treatment_calibration_enabled()
            && empty($feedback['flags']['insufficient_data'])) {
            DecisionFeedbackHistoryService::record($riskId, $feedback, $payload);
        }

        api_v2_json_result(200, 'SUCCESS', ce_ai_format_risk_treatment_decision_feedback_response($feedback));
    } catch (Throwable $e) {
        api_v2_json_result(500, 'FEEDBACK_FAILED', [
            'status' => 'error',
            'message' => ce_ai_sanitize_log_error($e->getMessage()),
        ]);
    }
}

function ce_ai_risk_treatment_decision_feedback_require_manage_permission(): void
{
    if (api_rbac_user_id() <= 0) {
        api_v2_json_result(401, 'UNAUTHENTICATED: Authentication required.', [
            'status' => 'error',
            'message' => 'Authentication required',
        ]);
        exit;
    }

    require_once realpath(__DIR__ . '/../../../includes/rbac_unified.php');

    if (ce_ai_control_intelligence_user_can_manage(api_rbac_user_id())) {
        return;
    }

    if (!rbac_can(api_rbac_user_id(), 'ai_decision_manage')) {
        api_v2_json_result(403, 'FORBIDDEN: ai_decision_manage permission required.', [
            'status' => 'error',
            'message' => 'Forbidden',
        ]);
        exit;
    }
}

/**
 * @return array<string, mixed>
 */
function ce_ai_risk_treatment_decision_feedback_read_json_body(): array
{
    $raw = file_get_contents('php://input');
    if (!is_string($raw) || trim($raw) === '') {
        return [];
    }

    $decoded = json_decode($raw, true);

    return is_array($decoded) ? $decoded : [];
}

/**
 * @param array<string, mixed> $feedback
 * @return array<string, mixed>
 */
function ce_ai_format_risk_treatment_decision_feedback_response(array $feedback): array
{
    $incomplete = (bool) ($feedback['flags']['insufficient_data'] ?? false);

    return array_merge([
        'status' => $incomplete ? 'incomplete' : 'ok',
    ], $feedback);
}
