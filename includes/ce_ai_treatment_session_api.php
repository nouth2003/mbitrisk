<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

require_once realpath(__DIR__ . '/artificial_intelligence.php');
require_once realpath(__DIR__ . '/rbac_authorization.php');
require_once realpath(__DIR__ . '/../api/v2/includes/ai_risk_treatment.php');
require_once realpath(__DIR__ . '/../api/v2/includes/ai_risk_treatment_simulation.php');
require_once realpath(__DIR__ . '/../api/v2/includes/ai_risk_treatment_decision_feedback.php');

/**
 * @return array<string, mixed>
 */
function ce_ai_treatment_session_read_json_body(): array
{
    $raw = file_get_contents('php://input');
    if (!is_string($raw) || trim($raw) === '') {
        return [];
    }

    $decoded = json_decode($raw, true);

    return is_array($decoded) ? $decoded : [];
}

/**
 * @param array<string, mixed> $payload
 */
function ce_ai_treatment_session_json_success(array $payload, int $http = 200): void
{
    http_response_code($http);
    echo json_encode(array_merge(['success' => true], $payload), JSON_UNESCAPED_UNICODE);
}

/**
 * @param array<string, mixed> $extra
 */
function ce_ai_treatment_session_json_error(string $error, string $message, int $http = 400, array $extra = []): void
{
    http_response_code($http);
    echo json_encode(array_merge([
        'success' => false,
        'error' => $error,
        'message' => $message,
    ], $extra), JSON_UNESCAPED_UNICODE);
}

function ce_ai_treatment_session_user_id(): int
{
    return isset($_SESSION['uid']) ? (int) $_SESSION['uid'] : 0;
}

function ce_ai_treatment_session_require_view(): int
{
    $userId = ce_ai_treatment_session_user_id();
    if ($userId <= 0) {
        ce_ai_treatment_session_json_error('unauthorized', 'Authentication required', 401);
        exit;
    }

    if (!function_exists('ce_ai_decision_user_can_view')) {
        require_once realpath(__DIR__ . '/ce_ai/helpers.php');
    }

    if (!ce_ai_decision_user_can_view($userId)) {
        ce_ai_treatment_session_json_error('forbidden', 'AI decision view permission required', 403);
        exit;
    }

    return $userId;
}

function ce_ai_treatment_session_require_manage(): int
{
    $userId = ce_ai_treatment_session_user_id();
    if ($userId <= 0) {
        ce_ai_treatment_session_json_error('unauthorized', 'Authentication required', 401);
        exit;
    }

    require_once realpath(__DIR__ . '/rbac_unified.php');

    if (!rbac_can($userId, 'ai_decision_manage') && !rbac_can($userId, 'ai_access')) {
        ce_ai_treatment_session_json_error('forbidden', 'AI decision manage permission required', 403);
        exit;
    }

    return $userId;
}

function ce_ai_treatment_session_require_risk_access(int $riskId): int
{
    $userId = ce_ai_treatment_session_require_view();
    if ($riskId <= 0) {
        ce_ai_treatment_session_json_error('risk_id_required', 'risk_id is required', 400);
        exit;
    }

    if (!ce_ai_user_can_access_risk($userId, $riskId)) {
        ce_ai_treatment_session_json_error('forbidden', 'Risk not in user scope', 403);
        exit;
    }

    return $userId;
}

function ce_ai_treatment_session_handle_advisor(int $riskId): void
{
    if (!ce_ai_risk_treatment_enabled()) {
        ce_ai_treatment_session_json_error('disabled', 'AI risk treatment advisor is not enabled', 503);
        return;
    }

    ce_ai_treatment_session_require_risk_access($riskId);

    if (!AIConfigRepository::hasApiKey()) {
        ce_ai_treatment_session_json_error('ai_not_configured', 'AI provider is not configured', 503);
        return;
    }

    try {
        $recommendation = AIRiskTreatmentService::recommend($riskId);
        $formatted = ce_ai_format_risk_treatment_response($recommendation);

        $currentScore = null;
        $targetScore = null;
        if (function_exists('get_risk_scores')) {
            $displayId = function_exists('risk_normalize_to_display_id')
                ? risk_normalize_to_display_id($riskId)
                : $riskId;
            $scores = get_risk_scores($displayId);
            if (is_array($scores)) {
                $currentScore = (float) ($scores['current']['score_display'] ?? $scores['current']['score'] ?? 0);
                $targetScore = (float) ($scores['target']['score_display'] ?? $scores['target']['score'] ?? 0);
            }
        }

        $calibrationNote = null;
        if (ce_ai_risk_treatment_calibration_enabled()) {
            $calibrationNote = [
                'global_confidence_factor' => RiskTreatmentCalibrationService::getGlobalConfidenceFactor(),
                'risk_factor' => RiskTreatmentCalibrationService::getRiskFactor($riskId),
            ];
        }

        ce_ai_treatment_session_json_success([
            'data' => array_merge($formatted, [
                'risk_scores' => [
                    'current' => $currentScore,
                    'target' => $targetScore,
                ],
                'calibration' => $calibrationNote,
            ]),
        ]);
    } catch (Throwable $e) {
        ce_ai_treatment_session_json_error('advisor_failed', ce_ai_sanitize_log_error($e->getMessage()), 500);
    }
}

function ce_ai_treatment_session_handle_compare(int $riskId): void
{
    if (!ce_ai_risk_treatment_simulation_enabled()) {
        ce_ai_treatment_session_json_error('disabled', 'Risk treatment simulation is not enabled', 503);
        return;
    }

    ce_ai_treatment_session_require_risk_access($riskId);

    try {
        $comparison = RiskTreatmentSimulationService::compareScenariosForRisk($riskId);
        RiskTreatmentSimulationService::logComparison($comparison);
        ce_ai_treatment_session_json_success([
            'data' => ce_ai_format_risk_treatment_comparison_response($comparison),
        ]);
    } catch (Throwable $e) {
        ce_ai_treatment_session_json_error('simulation_failed', ce_ai_sanitize_log_error($e->getMessage()), 500);
    }
}

function ce_ai_treatment_session_handle_feedback_latest(int $riskId): void
{
    if (!ce_ai_risk_treatment_decision_feedback_enabled() && !ce_ai_risk_treatment_calibration_enabled()) {
        ce_ai_treatment_session_json_error('disabled', 'Decision feedback is not enabled', 503);
        return;
    }

    ce_ai_treatment_session_require_risk_access($riskId);

    DecisionFeedbackHistoryService::ensureSchema();
    $rows = DecisionFeedbackHistoryService::getRecent(1, $riskId);

    if ($rows === []) {
        ce_ai_treatment_session_json_success([
            'data' => [
                'status' => 'empty',
                'risk_id' => $riskId,
                'message' => 'No outcome data yet',
            ],
        ]);
        return;
    }

    $row = $rows[0];
    ce_ai_treatment_session_json_success([
        'data' => [
            'status' => $row->actualAfterScore === null ? 'awaiting_outcome' : 'ok',
            'risk_id' => $riskId,
            'decision' => [
                'selected_action' => $row->selectedAction,
                'target_control_id' => $row->targetControlId,
            ],
            'alignment' => [
                'matches_recommendation' => $row->matchesRecommendation,
                'matches_best_scenario' => $row->matchesBestScenario,
            ],
            'performance' => [
                'expected_after_risk_score' => $row->expectedAfterScore,
                'actual_after_risk_score' => $row->actualAfterScore,
                'delta_pct' => $row->deltaPct,
            ],
            'decision_quality' => [
                'score' => $row->decisionQualityScore,
            ],
            'flags' => $row->flags,
            'created_at' => $row->createdAt,
        ],
    ]);
}

function ce_ai_treatment_session_handle_insights(): void
{
    if (!ce_ai_risk_treatment_calibration_enabled()) {
        ce_ai_treatment_session_json_error('disabled', 'Risk treatment calibration is not enabled', 503);
        return;
    }

    ce_ai_treatment_session_require_view();

    try {
        $insights = RiskTreatmentCalibrationService::getInsightsPayload();
        $widgets = RiskTreatmentCalibrationService::buildDashboardWidgets();
        ce_ai_treatment_session_json_success([
            'data' => array_merge(['status' => 'ok'], $insights, [
                'calibration_widgets' => $widgets,
            ]),
        ]);
    } catch (Throwable $e) {
        ce_ai_treatment_session_json_error('insights_failed', ce_ai_sanitize_log_error($e->getMessage()), 500);
    }
}

function ce_ai_treatment_session_handle_dashboard(int $riskId): void
{
    if (!ce_ai_risk_treatment_dashboard_enabled()) {
        ce_ai_treatment_session_json_error('disabled', 'Risk treatment dashboard is not enabled', 503);
        return;
    }

    if ($riskId > 0) {
        ce_ai_treatment_session_require_risk_access($riskId);
    } else {
        ce_ai_treatment_session_require_view();
    }

    try {
        if ($riskId > 0) {
            $dashboard = RiskTreatmentDashboardService::buildForRisk($riskId);
            $fallbackUsed = ($dashboard['summary'] ?? null) === null;
            RiskTreatmentDashboardService::logDashboard($riskId, $dashboard, $fallbackUsed);
            ce_ai_treatment_session_json_success([
                'data' => ce_ai_format_risk_treatment_dashboard_response($dashboard, $fallbackUsed),
            ]);
            return;
        }

        ce_ai_treatment_session_handle_insights();
    } catch (Throwable $e) {
        ce_ai_treatment_session_json_error('dashboard_failed', ce_ai_sanitize_log_error($e->getMessage()), 500);
    }
}
