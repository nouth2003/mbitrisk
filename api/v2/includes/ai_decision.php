<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

require_once(realpath(__DIR__ . '/../includes/api.php'));
require_once(realpath(__DIR__ . '/../../../includes/functions.php'));
require_once(realpath(__DIR__ . '/../../../includes/api_rbac.php'));
require_once(realpath(__DIR__ . '/../../../includes/artificial_intelligence.php'));

/**
 * POST /ai/decision — record accept / reject / modify lifecycle events.
 */
function api_v2_ai_decision()
{
    if (strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        api_v2_json_result(405, 'METHOD_NOT_ALLOWED', null);
        exit;
    }

    ce_ai_decision_api_require_manage_permission();

    $payload = json_decode(file_get_contents('php://input') ?: '', true);
    if (!is_array($payload)) {
        api_v2_json_result(400, 'INVALID_JSON', null);
        exit;
    }

    $action = strtolower(trim((string) ($payload['action'] ?? '')));
    $entityType = trim((string) ($payload['entity_type'] ?? ''));
    $entityId = isset($payload['entity_id']) ? (int) $payload['entity_id'] : 0;
    $recommendationId = isset($payload['recommendation_id']) ? (int) $payload['recommendation_id'] : 0;

    $allowedActions = ['accept', 'reject', 'modify'];
    if (!in_array($action, $allowedActions, true)) {
        api_v2_json_result(400, 'INVALID_ACTION', null);
        exit;
    }

    if ($entityType === '') {
        api_v2_json_result(400, 'ENTITY_TYPE_REQUIRED', null);
        exit;
    }

    if ($entityId <= 0) {
        api_v2_json_result(400, 'ENTITY_ID_REQUIRED', null);
        exit;
    }

    if ($entityType === 'risk') {
        api_rbac_require('riskmanagement', 'FORBIDDEN: risk decision requires riskmanagement permission.');
    }

    $mapping = ce_ai_decision_action_mapping($action);
    $userId = api_rbac_user_id();

    $event = new AIDecisionEvent();
    $event->entityType = $entityType;
    $event->entityId = $entityId;
    $event->decisionType = $mapping['decision_type'];
    $event->userAction = $mapping['user_action'];
    $event->userId = $userId > 0 ? $userId : null;
    $event->metadata = [
        'recommendation_id' => $recommendationId > 0 ? $recommendationId : null,
        'action' => $action,
    ];

    if ($recommendationId > 0) {
        $source = DecisionLogService::findById($recommendationId);
        if (is_array($source)) {
            $event->provider = $source['provider'] ?? null;
            $event->model = $source['model'] ?? null;
        }
    }

    $logId = DecisionLogService::log($event);
    if ($logId <= 0 && ce_ai_decision_logging_enabled()) {
        api_v2_json_result(500, 'DECISION_LOG_WRITE_FAILED', null);
        exit;
    }

    api_v2_json_result(200, 'SUCCESS', [
        'decision_log_id' => $logId,
        'decision_type' => $event->decisionType,
        'user_action' => $event->userAction,
        'entity_type' => $event->entityType,
        'entity_id' => $event->entityId,
    ]);
}

/**
 * @return array{decision_type: string, user_action: string}
 */
function ce_ai_decision_action_mapping(string $action): array
{
    switch ($action) {
        case 'accept':
            return [
                'decision_type' => 'ai_accept',
                'user_action' => 'accepted',
            ];
        case 'reject':
            return [
                'decision_type' => 'ai_reject',
                'user_action' => 'rejected',
            ];
        case 'modify':
        default:
            return [
                'decision_type' => 'ai_modify',
                'user_action' => 'edited',
            ];
    }
}

function ce_ai_decision_api_require_manage_permission(): void
{
    if (api_rbac_user_id() <= 0) {
        api_v2_json_result(401, 'UNAUTHENTICATED: Authentication required.', null);
        exit;
    }

    if (!api_rbac_can('ai_decision_manage') && !api_rbac_can('ai_access')) {
        api_v2_json_result(403, 'FORBIDDEN: ai_decision_manage permission required.', null);
        exit;
    }
}

/**
 * Test helper for RBAC checks without terminating the request.
 */
function ce_ai_decision_user_can_manage(int $userId): bool
{
    if ($userId <= 0) {
        return false;
    }

    require_once realpath(__DIR__ . '/../../../includes/rbac_unified.php');

    return rbac_can($userId, 'ai_decision_manage') || rbac_can($userId, 'ai_access');
}
