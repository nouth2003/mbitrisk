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
 * GET /ai/control-analysis-history?control_id=123
 */
function api_v2_ai_control_analysis_history(): void
{
    if (strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
        api_v2_json_result(405, 'METHOD_NOT_ALLOWED', ['status' => 'error', 'message' => 'Method not allowed']);
        exit;
    }

    ce_ai_control_intelligence_api_require_permission();

    $controlId = (int) ($_GET['control_id'] ?? 0);
    if ($controlId <= 0) {
        api_v2_json_result(400, 'CONTROL_ID_REQUIRED', ['status' => 'error', 'message' => 'control_id is required']);
        exit;
    }

    if (!rbac_can_access_control(api_rbac_user_id(), $controlId)) {
        api_v2_json_result(403, 'FORBIDDEN: control not in user scope.', [
            'status' => 'error',
            'message' => 'Forbidden',
        ]);
        exit;
    }

    $limit = (int) ($_GET['limit'] ?? 20);
    $history = ControlAnalysisHistoryService::getForControl($controlId, $limit);

    $items = [];
    foreach ($history as $entry) {
        $items[] = [
            'id' => $entry->id,
            'provider' => $entry->provider,
            'model' => $entry->model,
            'analysis_version' => $entry->analysisVersion,
            'prompt_version' => $entry->promptVersion,
            'input_hash' => $entry->inputHash,
            'ce_score' => $entry->ceScore,
            'risk_reduction' => $entry->riskReduction,
            'confidence_score' => $entry->confidenceScore,
            'analysis_status' => $entry->analysisStatus,
            'correction_applied' => $entry->correctionApplied,
            'processing_time_ms' => $entry->processingTimeMs,
            'created_at' => $entry->createdAt,
        ];
    }

    api_v2_json_result(200, 'SUCCESS', [
        'status' => 'ok',
        'control_id' => $controlId,
        'history' => $items,
    ]);
}

/**
 * GET /ai/control-analysis-history/compare?control_id=&history_a=&history_b=
 */
function api_v2_ai_control_analysis_history_compare(): void
{
    if (strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
        api_v2_json_result(405, 'METHOD_NOT_ALLOWED', ['status' => 'error', 'message' => 'Method not allowed']);
        exit;
    }

    ce_ai_control_intelligence_api_require_permission();

    $controlId = (int) ($_GET['control_id'] ?? 0);
    $historyA = (int) ($_GET['history_a'] ?? 0);
    $historyB = (int) ($_GET['history_b'] ?? 0);

    if ($controlId <= 0 || $historyA <= 0 || $historyB <= 0) {
        api_v2_json_result(400, 'PARAMETERS_REQUIRED', [
            'status' => 'error',
            'message' => 'control_id, history_a, and history_b are required',
        ]);
        exit;
    }

    if (!rbac_can_access_control(api_rbac_user_id(), $controlId)) {
        api_v2_json_result(403, 'FORBIDDEN: control not in user scope.', [
            'status' => 'error',
            'message' => 'Forbidden',
        ]);
        exit;
    }

    try {
        $comparison = ControlAnalysisHistoryService::compare($controlId, $historyA, $historyB);
        api_v2_json_result(200, 'SUCCESS', array_merge(['status' => 'ok', 'control_id' => $controlId], $comparison));
    } catch (Throwable $e) {
        api_v2_json_result(404, 'HISTORY_NOT_FOUND', [
            'status' => 'error',
            'message' => ce_ai_sanitize_log_error($e->getMessage()),
        ]);
    }
}
