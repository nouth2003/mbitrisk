<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

require_once(realpath(__DIR__ . '/vrm_rbac.php'));

/** Third-party Risk Management — restricted read capabilities (policy: RISK_TEAM). */
const VRM_CAP_THIRDPARTY_TEMPLATE_VIEW = 'thirdparty.template.view';
const VRM_CAP_THIRDPARTY_TEMPLATESET_VIEW = 'thirdparty.templateset.view';
const VRM_CAP_THIRDPARTY_REPORT_VIEW = 'thirdparty.report.view';
const VRM_CAP_THIRDPARTY_AUDIT_VIEW = 'thirdparty.audit.view';

/**
 * @return list<string>
 */
function vrm_thirdparty_read_capability_keys(): array
{
    return [
        VRM_CAP_THIRDPARTY_TEMPLATE_VIEW,
        VRM_CAP_THIRDPARTY_TEMPLATESET_VIEW,
        VRM_CAP_THIRDPARTY_REPORT_VIEW,
        VRM_CAP_THIRDPARTY_AUDIT_VIEW,
    ];
}

/**
 * Capability check for restricted third-party read menus/pages (system admin override preserved).
 */
function vrm_user_has_thirdparty_read_capability(int $user_id, string $capability): bool
{
    if ($user_id <= 0 || trim($capability) === '') {
        return false;
    }

    if (function_exists('rbac_unified_is_system_admin') && rbac_unified_is_system_admin($user_id)) {
        return true;
    }

    return rbac_can($user_id, $capability);
}

/**
 * Terminating page gate for third-party read capabilities.
 */
function vrm_page_require_capability(string $capability, string $redirect = 'vendors.php'): void
{
    vrm_ensure_session_for_vrm();
    $uid = (int) ($_SESSION['uid'] ?? 0);
    if (!vrm_user_has_thirdparty_read_capability($uid, $capability)) {
        if (function_exists('set_alert')) {
            set_alert(true, 'bad', 'You do not have permission to access this page.');
        }
        header('Location: ' . $redirect);
        exit;
    }
}

/**
 * Terminating JSON API gate for third-party read capabilities.
 */
function vrm_api_require_thirdparty_capability(int $user_id, string $capability): void
{
    if (!vrm_user_has_thirdparty_read_capability($user_id, $capability)) {
        if (function_exists('vrm_log_unauthorized_access')) {
            vrm_log_unauthorized_access('thirdparty_capability_' . str_replace('.', '_', $capability), null);
        }
        if (function_exists('vrm_rbac_deny_json')) {
            vrm_rbac_deny_json('Access denied', 403);
        }
        header('Content-Type: application/json; charset=UTF-8');
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'forbidden', 'message' => 'Access denied']);
        exit;
    }
}

/**
 * Any authenticated user with VRM module access (assessment create/view workflows).
 */
function vrm_api_require_vrm_module_access(int $user_id): void
{
    if (!vrm_user_can_access_vrm_module($user_id)) {
        if (function_exists('vrm_log_unauthorized_access')) {
            vrm_log_unauthorized_access('vrm_module_access', null);
        }
        if (function_exists('vrm_rbac_deny_json')) {
            vrm_rbac_deny_json('No VRM access', 403);
        }
        header('Content-Type: application/json; charset=UTF-8');
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'forbidden', 'message' => 'No VRM access']);
        exit;
    }
}

/**
 * VRM page gates run before render_header_and_sidebar(); ensure session is loaded first.
 */
function vrm_ensure_session_for_vrm(): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    if (!function_exists('db_open')) {
        require_once(realpath(__DIR__ . '/../../includes/authenticate.php'));
    }

    if (session_status() === PHP_SESSION_NONE) {
        add_session_check([]);
    }
}

/**
 * User has any unified VRM module permission.
 */
function vrm_user_has_any_vrm_permission(int $user_id): bool
{
    if (tprm_has_access($user_id)) {
        return true;
    }

    foreach ([
        VRM_PERM_VIEW,
        VRM_PERM_CREATE,
        VRM_PERM_EDIT,
        VRM_PERM_SUBMIT,
        VRM_PERM_ASSIGN_TEAM_LEADER,
        VRM_PERM_ASSIGN_REVIEWER,
        VRM_PERM_REVIEW,
        VRM_PERM_SUBMIT_REVIEW,
        VRM_PERM_APPROVE_L1,
        VRM_PERM_APPROVE_L2,
        VRM_PERM_REJECT,
        VRM_PERM_TEMPLATE_ADMIN,
        VRM_PERM_VENDOR_EDIT,
    ] as $perm) {
        if (vrm_has_permission($user_id, $perm)) {
            return true;
        }
    }

    return false;
}

/**
 * User may see any VRM UI entry (not necessarily admin/template management).
 */
function vrm_user_can_access_vrm_module(int $user_id): bool
{
    if (tprm_has_access($user_id)) {
        return true;
    }

    if (vrm_user_is_risk_team_role($user_id)) {
        return true;
    }

    if ((rbac_can($user_id, 'system_admin') || rbac_can($user_id, 'vrm.template.admin'))) {
        return true;
    }
    if (vrm_user_has_global_admin_assignment($user_id)) {
        return true;
    }

    // RBAC-scoped assignments unlock the VRM module only for roles that can actually
    // operate on VRM assessments (coordinator / team lead / center director / global
    // admin). A bare scope — e.g. an AUDITOR assigned TEAM/GLOBAL read scopes — must
    // not surface the VRM menu/pages without a VRM permission or VRM-capable role.
    $vrm_module_roles = ['RISK_COORDINATOR', 'COORDINATOR', 'TEAM_LEAD', 'CENTER_DIRECTOR', 'GLOBAL_ADMIN'];
    foreach (vrm_get_user_rbac_assignments($user_id) as $vrm_assignment) {
        $vrm_assignment_role = strtoupper((string) ($vrm_assignment['role'] ?? ''));
        $vrm_assignment_scope = (string) ($vrm_assignment['scope_type'] ?? '');
        if (in_array($vrm_assignment_role, $vrm_module_roles, true)
            && in_array($vrm_assignment_scope, ['TEAM', 'CENTER', 'GLOBAL'], true)) {
            return true;
        }
    }

    return vrm_user_has_any_vrm_permission($user_id);
}

function vrm_user_can_access_vrm_reports(int $user_id): bool
{
    return vrm_user_has_thirdparty_read_capability($user_id, VRM_CAP_THIRDPARTY_REPORT_VIEW);
}

function vrm_user_can_access_vrm_approval_ui(int $user_id): bool
{
    if (tprm_has_access($user_id)) {
        return true;
    }

    if (vrm_user_is_risk_team_role($user_id)) {
        return true;
    }

    if ((rbac_can($user_id, 'system_admin') || rbac_can($user_id, 'vrm.template.admin'))) {
        return true;
    }
    if (vrm_has_permission($user_id, VRM_PERM_APPROVE_L1) || vrm_has_permission($user_id, VRM_PERM_APPROVE_L2)) {
        return true;
    }

    foreach (vrm_get_user_rbac_assignments($user_id) as $a) {
        if (in_array($a['role'] ?? '', ['COORDINATOR', 'RISK_COORDINATOR', 'TEAM_LEAD', 'CENTER_DIRECTOR', 'GLOBAL_ADMIN'], true)) {
            return true;
        }
    }

    return vrm_user_can_access_vrm_module($user_id);
}

/**
 * Redirect if user cannot access VRM module pages.
 */
function vrm_page_require_module_access(string $redirect = '../index.php'): void
{
    vrm_ensure_session_for_vrm();
    $uid = (int) ($_SESSION['uid'] ?? 0);
    if (!vrm_user_can_access_vrm_module($uid)) {
        if (function_exists('set_alert')) {
            set_alert(true, 'bad', 'You do not have permission to access Vendor Risk Management.');
        }
        header('Location: ' . $redirect);
        exit;
    }
}

function vrm_page_require_admin_vrm(string $redirect = 'vendors.php'): void
{
    vrm_page_require_module_access($redirect);
    $uid = (int) ($_SESSION['uid'] ?? 0);
    if (!rbac_can_admin_vrm($uid)) {
        if (function_exists('set_alert')) {
            set_alert(true, 'bad', 'You do not have permission to manage VRM templates and configuration.');
        }
        header('Location: ' . $redirect);
        exit;
    }
}
