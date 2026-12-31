<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

require_once(realpath(__DIR__ . '/../includes/api.php'));
require_once(realpath(__DIR__ . '/../../../includes/functions.php'));
require_once(realpath(__DIR__ . '/../../../includes/api_rbac.php'));
require_once(realpath(__DIR__ . '/../../../includes/artificial_intelligence.php'));

/**
 * POST /ai/control-analysis — AI control decomposition (structured JSON only).
 */
function api_v2_ai_control_analysis()
{
    if (strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        api_v2_json_result(405, 'METHOD_NOT_ALLOWED', ['status' => 'error', 'message' => 'Method not allowed']);
        exit;
    }

    ce_ai_control_intelligence_api_require_permission();

    $payload = json_decode(file_get_contents('php://input') ?: '', true);
    if (!is_array($payload)) {
        api_v2_json_result(400, 'INVALID_JSON', ['status' => 'error', 'message' => 'Invalid JSON body']);
        exit;
    }

    $controlId = (int) ($payload['control_id'] ?? 0);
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

    $control = ControlIntelligenceService::getControl($controlId);
    if ($control === null) {
        api_v2_json_result(404, 'CONTROL_NOT_FOUND', ['status' => 'error', 'message' => 'Control not found']);
        exit;
    }

    if (!AIConfigRepository::hasApiKey()) {
        api_v2_json_result(503, 'AI_NOT_CONFIGURED', ['status' => 'error', 'message' => 'AI provider is not configured']);
        exit;
    }

    try {
        $analysis = ControlAnalysisService::analyze($control);
        api_v2_json_result(200, 'SUCCESS', [
            'status' => 'ok',
            'analysis' => $analysis,
        ]);
    } catch (Throwable $e) {
        api_v2_json_result(500, 'ANALYSIS_FAILED', [
            'status' => 'error',
            'message' => ce_ai_sanitize_log_error($e->getMessage()),
        ]);
    }
}

function ce_ai_control_intelligence_api_require_permission(): void
{
    if (api_rbac_user_id() <= 0) {
        api_v2_json_result(401, 'UNAUTHENTICATED: Authentication required.', [
            'status' => 'error',
            'message' => 'Authentication required',
        ]);
        exit;
    }

    if (!ce_ai_control_intelligence_user_can_manage(api_rbac_user_id())) {
        api_v2_json_result(403, 'FORBIDDEN: control_intelligence_manage permission required.', [
            'status' => 'error',
            'message' => 'Forbidden',
        ]);
        exit;
    }
}

function ce_ai_control_intelligence_user_can_manage(int $userId): bool
{
    if ($userId <= 0) {
        return false;
    }

    require_once realpath(__DIR__ . '/../../../includes/rbac_unified.php');

    return rbac_can($userId, 'control_intelligence_manage') || rbac_can($userId, 'ai_decision_manage');
}
