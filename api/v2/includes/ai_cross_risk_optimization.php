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
 * GET /ai/optimization/cross-risk?risk_ids=1,2,3&limit=20&audit=true
 */
function api_v2_ai_optimization_cross_risk(): void
{
    if (strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
        api_v2_json_result(405, 'METHOD_NOT_ALLOWED', ['status' => 'error', 'message' => 'Method not allowed']);
        exit;
    }

    if (!ce_ai_cross_risk_optimization_enabled()) {
        api_v2_json_result(503, 'CROSS_RISK_OPTIMIZATION_DISABLED', [
            'status' => 'disabled',
            'message' => 'Cross-risk optimization is not enabled',
        ]);
        exit;
    }

    ce_ai_cross_risk_api_require_view_permission();

    $userId = api_rbac_user_id();
    $riskIds = ce_ai_parse_risk_ids_param($_GET['risk_ids'] ?? null);
    $limit = (int) ($_GET['limit'] ?? 20);

    if ($riskIds !== null) {
        if ($riskIds === []) {
            api_v2_json_result(400, 'INVALID_RISK_IDS', [
                'status' => 'error',
                'message' => 'risk_ids must contain valid integers',
            ]);
            exit;
        }

        foreach ($riskIds as $riskId) {
            if (!ce_ai_user_can_access_risk($userId, $riskId)) {
                api_v2_json_result(403, 'FORBIDDEN: risk not in user scope.', [
                    'status' => 'error',
                    'message' => 'Forbidden',
                ]);
                exit;
            }
        }
    }

    $ranked = CrossRiskOptimizationService::getRankedControls($riskIds, $limit);
    $ranked = CrossRiskOptimizationService::filterControlsForUser($ranked, $userId);

    $audit = filter_var($_GET['audit'] ?? false, FILTER_VALIDATE_BOOLEAN);
    if ($audit && ce_ai_decision_logging_enabled()) {
        DecisionLogService::logControlCrossRiskOptimizationGenerated(
            count($ranked),
            $riskIds === null ? 0 : count($riskIds),
            $limit
        );
    }

    api_v2_json_result(200, 'SUCCESS', CrossRiskOptimizationService::formatApiResponse($ranked, $riskIds));
}

function ce_ai_cross_risk_api_require_view_permission(): void
{
    if (api_rbac_user_id() <= 0) {
        api_v2_json_result(401, 'UNAUTHENTICATED: Authentication required.', [
            'status' => 'error',
            'message' => 'Authentication required',
        ]);
        exit;
    }

    if (!ce_ai_control_intelligence_user_can_view(api_rbac_user_id())) {
        api_v2_json_result(403, 'FORBIDDEN: control_intelligence_view permission required.', [
            'status' => 'error',
            'message' => 'Forbidden',
        ]);
        exit;
    }
}

function ce_ai_control_intelligence_user_can_view(int $userId): bool
{
    if ($userId <= 0) {
        return false;
    }

    require_once realpath(__DIR__ . '/../../../includes/rbac_unified.php');

    if (ce_ai_control_intelligence_user_can_manage($userId)) {
        return true;
    }

    return rbac_can($userId, 'control_intelligence_view') || rbac_can($userId, 'ai_decision_view');
}

/**
 * @return int[]|null
 */
function ce_ai_parse_risk_ids_param($raw): ?array
{
    if ($raw === null || $raw === '') {
        return null;
    }

    if (is_array($raw)) {
        return array_values(array_unique(array_filter(array_map('intval', $raw))));
    }

    $parts = preg_split('/\s*,\s*/', (string) $raw) ?: [];

    return array_values(array_unique(array_filter(array_map('intval', $parts))));
}

/**
 * @return array<string, mixed>
 */
function ce_ai_build_cross_risk_api_response(?array $riskIds, int $limit = 20): array
{
    $ranked = CrossRiskOptimizationService::getRankedControls($riskIds, $limit);

    return CrossRiskOptimizationService::formatApiResponse($ranked, $riskIds);
}
