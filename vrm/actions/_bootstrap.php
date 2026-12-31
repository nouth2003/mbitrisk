<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

/**
 * Shared bootstrap for vrm/actions/* workflow controllers.
 */

require_once(realpath(__DIR__ . '/../../includes/api_secure_full.php'));
require_once(realpath(__DIR__ . '/../includes/vrm_rbac.php'));
require_once(realpath(__DIR__ . '/../includes/vrm_api_security.php'));
require_once(realpath(__DIR__ . '/../includes/vrm_audit.php'));
require_once(realpath(__DIR__ . '/../lib/VrmWorkflowService.php'));

/**
 * @return never
 */
function vrm_action_json(array $payload, int $http_code = 200): void
{
    http_response_code($http_code);
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode($payload);
    exit;
}

/**
 * @return never
 */
function vrm_action_fail(string $message, int $http_code, string $action = '', int $entity_id = 0): void
{
    if ($http_code === 403 || $http_code === 401) {
        if (function_exists('vrm_log_unauthorized_access')) {
            vrm_log_unauthorized_access($action !== '' ? $action : 'vrm_workflow', $entity_id > 0 ? $entity_id : null, [
                'entity_type' => 'vrm_assessment',
                'message' => $message,
            ]);
        }
        if (function_exists('vrm_audit_security_denied')) {
            vrm_audit_security_denied((int) ($_SESSION['uid'] ?? 0), $action, $entity_id, [
                'http_code' => $http_code,
                'message' => $message,
            ]);
        }
    }

    vrm_action_json([
        'success' => false,
        'error' => $http_code === 403 ? 'Forbidden' : ($http_code === 404 ? 'Not Found' : 'Error'),
        'message' => $message,
    ], $http_code);
}

/**
 * @return array<string, mixed>
 */
function vrm_action_input(): array
{
    $input = array_merge($_GET, $_POST);
    $raw_body = file_get_contents('php://input');
    $content_type = (string) ($_SERVER['CONTENT_TYPE'] ?? '');
    if ($raw_body !== '' && stripos($content_type, 'application/json') !== false) {
        $decoded = json_decode($raw_body, true);
        if (is_array($decoded)) {
            $input = array_merge($input, $decoded);
        }
    }

    return $input;
}

/**
 * @return mysqli
 */
function vrm_action_db(): mysqli
{
    $db = @mysqli_connect(DB_HOSTNAME, DB_USERNAME, DB_PASSWORD, DB_DATABASE, (int) DB_PORT);
    if ($db === false) {
        vrm_action_fail('Database connection failed', 500);
    }

    return $db;
}

/**
 * @return array<string, mixed>
 */
function vrm_action_require_assessment(mysqli $db, int $assessment_id, string $action, int $user_id): array
{
    if ($assessment_id <= 0) {
        vrm_action_fail('Invalid assessment_id', 400, $action, $assessment_id);
    }
    $ctx = vrm_assessment_load_context($db, $assessment_id);
    if ($ctx === null) {
        vrm_action_fail('Assessment not found', 404, $action, $assessment_id);
    }
    if ($user_id > 0 && !rbac_can_view_vrm_assessment($user_id, $ctx) && !rbac_can_admin_vrm($user_id)) {
        vrm_action_fail('Forbidden', 403, $action, $assessment_id);
    }

    return $ctx;
}

/**
 * @param array<string, mixed> $result
 * @return never
 */
function vrm_action_from_service(array $result, string $action, int $assessment_id): void
{
    if (!empty($result['success'])) {
        $payload = [
            'success' => true,
            'action' => $result['action'] ?? $action,
            'from_status' => $result['from_status'] ?? null,
            'to_status' => $result['to_status'] ?? null,
        ];
        foreach (['assignment', 'assignment_id', 'team_leader_user_id', 'data'] as $k) {
            if (isset($result[$k])) {
                $payload[$k] = $result[$k];
            }
        }
        vrm_action_json($payload, 200);
    }

    $code = (int) ($result['code'] ?? 400);
    if ($code < 400) {
        $code = 400;
    }
    vrm_action_fail((string) ($result['error'] ?? 'Request failed'), $code, $action, $assessment_id);
}

/**
 * Run a workflow action endpoint (POST only).
 *
 * @param callable(array): array $payloadBuilder
 * @return never
 */
function vrm_action_run(string $action, callable $payloadBuilder): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        vrm_action_fail('Method not allowed', 405, $action);
    }

    $user_id = api_secure_init(true);
    $input = vrm_action_input();
    $assessment_id = function_exists('vrm_sanitize_int')
        ? vrm_sanitize_int($input['assessment_id'] ?? 0, 0)
        : (int) ($input['assessment_id'] ?? 0);

    $db = vrm_action_db();
    $assessment = vrm_action_require_assessment($db, $assessment_id, $action, $user_id);
    $payload = $payloadBuilder($input);
    $result = VrmWorkflowService::transition($db, $assessment, $action, $user_id, $payload);
    mysqli_close($db);
    vrm_action_from_service($result, $action, $assessment_id);
}

/**
 * @return array{send_email: bool, email_subject: ?string, email_body: ?string, recipient_email: ?string}
 */
function vrm_action_email_fields(array $input): array
{
    $sanitize = static function (?string $value, int $max): ?string {
        if ($value === null) {
            return null;
        }
        if (function_exists('vrm_sanitize_string')) {
            return vrm_sanitize_string($value, $max);
        }

        return mb_substr(trim($value), 0, $max);
    };

    return [
        'send_email' => isset($input['send_email']) && (int) $input['send_email'] === 1,
        'email_subject' => isset($input['email_subject'])
            ? $sanitize((string) $input['email_subject'], 500)
            : null,
        'email_body' => isset($input['email_body'])
            ? $sanitize((string) $input['email_body'], 12000)
            : null,
        'recipient_email' => isset($input['recipient_email'])
            ? $sanitize((string) $input['recipient_email'], 320)
            : null,
    ];
}
