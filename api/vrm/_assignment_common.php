<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

require_once(realpath(__DIR__ . '/../../includes/api_secure_full.php'));
require_once(realpath(__DIR__ . '/../../vrm/includes/vrm_rbac.php'));
require_once(realpath(__DIR__ . '/../../vrm/includes/vrm_api_security.php'));
require_once(realpath(__DIR__ . '/../../vrm/includes/vrm_audit.php'));
require_once(realpath(__DIR__ . '/../../vrm/includes/vrm_assignment_workflow.php'));

/**
 * @return never
 */
function vrm_assignment_api_json(array $payload, int $http_code = 200): void
{
    http_response_code($http_code);
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode($payload);
    exit;
}

/**
 * @return never
 */
function vrm_assignment_api_fail(
    string $message,
    int $http_code,
    string $action = '',
    $entity_id = null,
    bool $audit_security_denied = true
): void {
    $action_key = $action !== '' ? $action : 'assignment_api';
    $eid = $entity_id !== null ? (int) $entity_id : 0;

    if ($http_code === 403 || $http_code === 401) {
        vrm_log_unauthorized_access($action_key, $eid > 0 ? $eid : null, [
            'entity_type' => 'vrm_assessment',
            'message' => $message,
        ]);
        if ($audit_security_denied && function_exists('vrm_audit_security_denied')) {
            $actor = (int) ($_SESSION['uid'] ?? 0);
            vrm_audit_security_denied($actor, $action_key, $eid, [
                'http_code' => $http_code,
                'reason' => 'forbidden',
                'message' => $message,
            ]);
        }
    }

    vrm_assignment_api_json([
        'success' => false,
        'error' => $http_code === 403 ? 'Forbidden' : ($http_code === 404 ? 'Not Found' : 'Error'),
        'message' => $message,
    ], $http_code);
}

/**
 * @return array<string, mixed>
 */
function vrm_assignment_api_input(): array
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
function vrm_assignment_api_db()
{
    $db = @mysqli_connect(DB_HOSTNAME, DB_USERNAME, DB_PASSWORD, DB_DATABASE, (int) DB_PORT);
    if ($db === false) {
        vrm_assignment_api_fail('Database connection failed', 500);
    }

    return $db;
}

/**
 * Load assessment context for assignment APIs.
 *
 * When $user_id > 0, require view access (fail closed). Callers that need a
 * stronger capability (assign/review/reopen) must still check rbac_can_* after.
 *
 * @return array<string, mixed>
 */
function vrm_assignment_api_require_assessment(
    mysqli $db,
    int $assessment_id,
    string $action,
    int $user_id = 0
): array {
    if ($assessment_id <= 0) {
        vrm_assignment_api_fail('Invalid assessment_id', 400, $action, $assessment_id);
    }

    $ctx = vrm_assessment_load_context($db, $assessment_id);
    if ($ctx === null) {
        vrm_assignment_api_fail('Assessment not found', 404, $action, $assessment_id);
    }

    if ($user_id > 0 && !rbac_can_view_vrm_assessment($user_id, $ctx) && !rbac_can_admin_vrm($user_id)) {
        vrm_assignment_api_fail('Forbidden', 403, $action, $assessment_id);
    }

    return $ctx;
}

/**
 * Map service-layer result codes to HTTP JSON responses.
 *
 * @param array<string, mixed> $result
 * @return never
 */
function vrm_assignment_api_from_service(array $result, string $action, int $assessment_id): void
{
    if (!empty($result['success'])) {
        $payload = ['success' => true];
        foreach ([
            'assignment',
            'assignment_id',
            'data',
            'from_status',
            'to_status',
            'action',
            'team_leader_user_id',
            'sent_to_team_leader',
            'send_error',
            'message',
            'partial',
        ] as $k) {
            if (array_key_exists($k, $result)) {
                $payload[$k] = $result[$k];
            }
        }
        vrm_assignment_api_json($payload, 200);
    }

    $code = (int) ($result['code'] ?? 400);
    if ($code < 400) {
        $code = 400;
    }
    $message = (string) ($result['error'] ?? 'Request failed');
    vrm_assignment_api_fail($message, $code, $action, $assessment_id);
}

/**
 * Extract optional workflow email fields from API input.
 *
 * @return array{send_email: bool, email_subject: ?string, email_body: ?string, recipient_email: ?string}
 */
function vrm_workflow_email_fields_from_input(array $input): array
{
    return [
        'send_email' => isset($input['send_email']) && (int) $input['send_email'] === 1,
        'email_subject' => isset($input['email_subject'])
            ? vrm_sanitize_string((string) $input['email_subject'], 500)
            : null,
        'email_body' => isset($input['email_body'])
            ? vrm_sanitize_string((string) $input['email_body'], 12000)
            : null,
        'recipient_email' => isset($input['recipient_email'])
            ? vrm_sanitize_string((string) $input['recipient_email'], 320)
            : null,
    ];
}
