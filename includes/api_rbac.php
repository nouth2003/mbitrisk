<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

require_once(realpath(__DIR__ . '/sidebar_visibility.php'));
require_once(realpath(__DIR__ . '/rbac_unified.php'));

/**
 * Safe audit log for RBAC denials (no passwords, tokens, or session dumps).
 */
function log_rbac_access_denied(string $reason, ?string $permission = null, string $source = 'rbac'): void
{
    $uid = (int) ($_SESSION['uid'] ?? 0);
    $uri = isset($_SERVER['REQUEST_URI']) ? substr(preg_replace('/\s+/', ' ', (string) $_SERVER['REQUEST_URI']), 0, 200) : '';
    error_log(sprintf(
        '[RBAC_DENIED] src=%s uid=%d perm=%s reason=%s uri=%s',
        $source,
        $uid,
        $permission ?? '-',
        substr($reason, 0, 120),
        $uri
    ));
}

/**
 * Map legacy SimpleRisk permission keys to RBAC module keys.
 */
function rbac_resolve_permission_key(string $permission): string
{
    static $aliases = [
        'assess_risks' => 'assessments',
        'view_risk' => 'riskmanagement',
        'view' => 'riskmanagement',
        'viewrisks' => 'riskmanagement',
        'modify' => 'updaterisks',
        'modify_risks' => 'updaterisks',
        'submit' => 'submit_risks',
    ];

    return $aliases[$permission] ?? $permission;
}

/**
 * Current API/session actor (0 if unauthenticated).
 */
function api_rbac_user_id(): int
{
    return (int) ($_SESSION['uid'] ?? 0);
}

/**
 * RBAC permission check for API handlers (includes/api.php and JSON endpoints).
 */
function api_rbac_can(string $permission): bool
{
    $uid = api_rbac_user_id();
    if ($uid <= 0) {
        return false;
    }

    return rbac_can($uid, $permission);
}

/**
 * @return never
 */
function api_rbac_forbidden(string $message = 'Forbidden', ?string $permission = null): void
{
    log_rbac_access_denied($message, $permission, 'api_rbac_forbidden');
    http_response_code(403);
    if (!headers_sent()) {
        header('Content-Type: application/json; charset=UTF-8');
    }
    echo json_encode([
        'success' => false,
        'error' => 'forbidden',
        'message' => $message,
    ]);
    exit;
}

/**
 * @return never
 */
function api_rbac_unauthorized(string $message = 'Authentication required.', ?string $detail = null): void
{
    log_rbac_access_denied($message, $detail, 'api_rbac_unauthorized');
    http_response_code(401);
    if (!headers_sent()) {
        header('Content-Type: application/json; charset=UTF-8');
    }
    $payload = [
        'success' => false,
        'error' => 'unauthorized',
        'message' => $message,
    ];
    if ($detail !== null && $detail !== '') {
        $payload['detail'] = $detail;
    }
    echo json_encode($payload);
    exit;
}

/**
 * Require module permission or return HTTP 403 JSON.
 */
function api_rbac_require(string $permission, string $message = 'Forbidden'): void
{
    $uid = api_rbac_user_id();
    rbac_authorize($uid, $permission, null, true);
}

/**
 * Require at least one of the listed module permissions (403 if none).
 *
 * @param list<string> $permissions
 * @return never
 */
function api_rbac_require_any(array $permissions, string $message = 'Forbidden'): void
{
    if (api_rbac_user_id() <= 0) {
        api_rbac_unauthorized('Authentication required.', implode(',', $permissions));
    }
    foreach ($permissions as $permission) {
        if (api_rbac_can($permission)) {
            return;
        }
    }
    api_rbac_forbidden($message, $permissions[0] ?? null);
}

function api_rbac_is_system_admin(): bool
{
    return rbac_sidebar_is_system_admin(api_rbac_user_id());
}

/**
 * Risk management access for "my" datatables and dynamic_my_risk_report API.
 * Must stay aligned with sidebar my_reporting (see can_show_sidebar_menu).
 */
function api_rbac_can_access_my_risk_views(): bool
{
    $uid = api_rbac_user_id();
    if ($uid <= 0) {
        return false;
    }

    if (api_rbac_can('reporting_admin_access')) {
        return true;
    }

    if (api_rbac_can('riskmanagement') || api_rbac_can('assessments')) {
        return true;
    }

    if (function_exists('is_risk_mgmt_viewer_role') && is_risk_mgmt_viewer_role($uid)) {
        return true;
    }

    if (function_exists('is_risk_supervisor_role') && is_risk_supervisor_role($uid)) {
        return true;
    }

    if (function_exists('can_show_sidebar_menu') && can_show_sidebar_menu('my_reporting', $uid)) {
        return true;
    }

    return false;
}

/**
 * Users who may only load dynamic risk data scoped to their own risks.
 */
function api_rbac_dynamic_risk_requires_self_scope(): bool
{
    if (api_rbac_is_system_admin()
        || api_rbac_can('reporting_admin_access')
        || api_rbac_can('riskmanagement')) {
        return false;
    }

    // GLOBAL viewers (AUDITOR / RISK_MANAGER / …) already constrained by get_risk_scope_filter.
    $uid = api_rbac_user_id();
    if ($uid > 0) {
        require_once realpath(__DIR__ . '/rbac_scope.php');
        if (function_exists('rbac_scope_user_may_view_all') && rbac_scope_user_may_view_all($uid)) {
            return false;
        }
    }

    return true;
}

/**
 * Reporting dashboards / overview (supervisor, center director, viewers).
 */
function api_rbac_can_access_reporting_dashboard(): bool
{
    $uid = api_rbac_user_id();
    if ($uid <= 0) {
        return false;
    }

    require_once realpath(__DIR__ . '/rbac_scope.php');

    return rbac_user_can_access_reporting_dashboard($uid);
}

/**
 * Read-only risk register (no modify/submit/approve).
 */
function api_rbac_is_risk_read_only_observer(): bool
{
    $uid = api_rbac_user_id();
    if ($uid <= 0) {
        return false;
    }

    require_once realpath(__DIR__ . '/rbac_scope.php');

    return rbac_user_is_risk_read_only_observer($uid);
}
