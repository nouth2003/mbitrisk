<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

require_once realpath(__DIR__ . '/rbac_core.php');
require_once realpath(__DIR__ . '/rbac_scope.php');

/**
 * Central RBAC middleware — permission + scope + resource (deny-by-default).
 */
final class RBACMiddleware
{
    /**
     * Non-terminating authorization check.
     *
     * @param array<string, mixed>|null $resource
     */
    public static function check(int $user_id, string $permission, ?array $resource = null): bool
    {
        return rbac_middleware_evaluate($user_id, $permission, $resource)['allowed'];
    }

    /**
     * Terminating gate — returns true on allow; JSON 403 (or false) on deny.
     *
     * @param array<string, mixed>|null $resource
     */
    public static function authorize(int $user_id, string $permission, ?array $resource = null, bool $json = true): bool
    {
        if ($user_id <= 0) {
            if ($json) {
                rbac_middleware_deny_json(401, 'Authentication required', $permission);
            }

            return false;
        }

        $result = rbac_middleware_evaluate($user_id, $permission, $resource);

        if (!$result['allowed']) {
            if ($json) {
                rbac_middleware_deny_json(403, $result['message'] ?? 'Forbidden', $permission);
            }

            return false;
        }

        return true;
    }
}

/**
 * @param array<string, mixed>|null $resource
 * @return array{allowed:bool,scope:string,reason:string,message:string}
 */
function rbac_middleware_evaluate(int $user_id, string $permission, ?array $resource = null): array
{
    $deny = static function (string $scope, string $reason, string $message = 'Forbidden'): array {
        return [
            'allowed' => false,
            'scope' => $scope,
            'reason' => $reason,
            'message' => $message,
        ];
    };

    if ($user_id <= 0) {
        return $deny('DENY', 'invalid_user', 'Authentication required');
    }

    if (rbac_can($user_id, 'system_admin')) {
        return ['allowed' => true, 'scope' => 'GLOBAL', 'reason' => 'system_admin', 'message' => ''];
    }

    $resolved = rbac_core_resolve_permission($permission);
    if ($resolved === '') {
        return $deny('DENY', 'unknown_permission', 'Unknown permission');
    }

    $action = rbac_middleware_action_from_permission($permission, $resolved);
    if ($action === 'view') {
        $moduleOk = rbac_core_can_risk_view($user_id);
    } else {
        $moduleOk = rbac_core_can($user_id, $permission)
            || rbac_core_can($user_id, $resolved);
    }

    if (!$moduleOk) {
        return $deny('DENY', 'missing_permission', 'Permission denied');
    }

    if ($resource === null || $resource === []) {
        if (rbac_middleware_requires_resource($action, $permission)) {
            return $deny('DENY', 'missing_resource', 'Resource required for this action');
        }

        return ['allowed' => true, 'scope' => rbac_scope_effective_level($user_id, $action), 'reason' => 'module_only', 'message' => ''];
    }

    if (!rbac_scope_resource_allowed($user_id, $action, $resource)) {
        return $deny(
            rbac_scope_effective_level($user_id, $action),
            'scope_mismatch',
            'Resource not in your scope'
        );
    }

    return [
        'allowed' => true,
        'scope' => rbac_scope_effective_level($user_id, $action),
        'reason' => 'scope_ok',
        'message' => '',
    ];
}

function rbac_middleware_action_from_permission(string $permission, string $resolved): string
{
    $p = strtolower($permission . ' ' . $resolved);
    if (str_contains($p, 'edit') || str_contains($p, 'modify') || str_contains($p, 'update')) {
        return 'edit';
    }
    if (str_contains($p, 'delete')) {
        return 'delete';
    }
    if (str_contains($p, 'submit') || str_contains($p, 'create')) {
        return 'create';
    }

    return 'view';
}

function rbac_middleware_requires_resource(string $action, string $permission): bool
{
    if ($action === 'edit' || $action === 'delete') {
        return true;
    }

    $p = strtolower($permission);
    if (str_contains($p, 'risk.edit') || str_contains($p, 'modify')) {
        return true;
    }

    return false;
}

/**
 * @return never
 */
function rbac_middleware_deny_json(int $code, string $message, ?string $permission = null): void
{
    if (function_exists('log_rbac_access_denied')) {
        require_once realpath(__DIR__ . '/api_rbac.php');
        log_rbac_access_denied($message, $permission, 'rbac_middleware');
    }

    http_response_code($code);
    if (!headers_sent()) {
        header('Content-Type: application/json; charset=UTF-8');
    }
    echo json_encode([
        'success' => false,
        'error' => $code === 401 ? 'unauthorized' : 'forbidden',
        'message' => $message,
    ]);
    exit;
}
