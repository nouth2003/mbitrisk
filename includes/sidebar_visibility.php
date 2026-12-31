<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

/**
 * Sidebar menu visibility — mirrors backend module gates (RBAC + legacy admin).
 * Do not read $_SESSION permission flags directly in sidebar.php; use this file.
 */

require_once(realpath(__DIR__ . '/permissions.php'));
require_once(realpath(__DIR__ . '/rbac_scope.php'));

/**
 * Legacy user.admin column (accepts int 1 and string '1'; is_admin($id) only matches string).
 */
function rbac_user_is_legacy_admin(int $user_id): bool
{
    if ($user_id <= 0) {
        return false;
    }

    if (defined('RBAC_UNIFIED_STRICT') && RBAC_UNIFIED_STRICT) {
        return false;
    }

    $db = db_open();
    $stmt = $db->prepare('SELECT admin FROM user WHERE value = :user_id LIMIT 1');
    $stmt->bindParam(':user_id', $user_id, PDO::PARAM_INT);
    $stmt->execute();
    $admin = $stmt->fetchColumn();
    db_close($db);

    return $admin !== false && $admin !== null && ($admin == 1 || $admin === '1');
}

/**
 * Authenticated app access (reports index, etc.) — mirrors add_session_check enforce access.
 */
function rbac_user_has_access(int $user_id): bool
{
    if ($user_id <= 0) {
        return false;
    }

    if (!defined('RBAC_UNIFIED_STRICT') || !RBAC_UNIFIED_STRICT) {
        if (rbac_user_is_legacy_admin($user_id)) {
            return true;
        }
    }

    if (!empty(get_user_assignments($user_id))) {
        return true;
    }

    return user_has_permission($user_id, 'access');
}

/**
 * Module permission from RBAC role map, permission_to_user, or legacy admin.
 */
function rbac_user_has_module_permission(int $user_id, string $permission): bool
{
    require_once realpath(__DIR__ . '/rbac_unified.php');

    return rbac_can($user_id, $permission);
}

/**
 * System configure / reporting-admin menus (legacy user.admin or GLOBAL_ADMIN RBAC).
 */
function rbac_sidebar_is_system_admin(int $user_id): bool
{
    require_once realpath(__DIR__ . '/rbac_unified.php');

    return rbac_unified_is_system_admin($user_id);
}

/**
 * Central gate for sidebar.php menu keys.
 */
function can_show_sidebar_menu(string $key, int $user_id): bool
{
    switch ($key) {
        case 'control_management':
            if ($user_id <= 0) {
                return false;
            }
            require_once realpath(__DIR__ . '/rbac_unified.php');
            return rbac_can($user_id, 'cm.catalog.view');

        case 'governance':
        case 'governance_define_frameworks':
        case 'governance_document_program':
        case 'governance_document_exceptions':
        case 'review_cycle_management':
            require_once realpath(__DIR__ . '/rbac_scope.php');
            $riskSupervisor = function_exists('rbac_user_is_risk_supervisor') && rbac_user_is_risk_supervisor($user_id);
            $allowedGovernance = rbac_user_has_module_permission($user_id, 'governance');

            return $riskSupervisor ? false : $allowedGovernance;

        case 'review_cycles':
            require_once realpath(__DIR__ . '/rbac_scope.php');
            if (function_exists('rbac_user_can_monitor_review_cycles')
                && rbac_user_can_monitor_review_cycles($user_id)) {
                return true;
            }
            return rbac_user_has_module_permission($user_id, 'governance');

        case 'compliance':
        case 'compliance_define_tests':
        case 'compliance_initiate_audits':
        case 'compliance_active_audits':
        case 'compliance_past_audits':
        case 'compliance_assignments':
            require_once realpath(__DIR__ . '/rbac_scope.php');
            if (function_exists('rbac_user_is_risk_supervisor') && rbac_user_is_risk_supervisor($user_id)) {
                return false;
            }
            return rbac_user_has_module_permission($user_id, 'compliance');

        case 'risk_management':
            return rbac_user_has_module_permission($user_id, 'riskmanagement');

        case 'risk_submit':
            return rbac_user_has_module_permission($user_id, 'riskmanagement')
                && rbac_user_has_module_permission($user_id, 'submit_risks');

        case 'risk_plan_mitigations':
        case 'risk_review_risks':
        case 'risk_management_review':
            return rbac_user_has_module_permission($user_id, 'riskmanagement');

        case 'my_reporting':
        case 'my_reporting_overview':
        case 'my_reporting_dashboard':
        case 'my_reporting_dynamic':
        case 'my_reporting_high':
        case 'my_reporting_closed':
        case 'my_reporting_review_needed':
        case 'my_reporting_mitigations':
        case 'my_reporting_open_by_team':
            require_once realpath(__DIR__ . '/rbac_scope.php');
            if (function_exists('rbac_user_can_access_reporting_dashboard')
                && rbac_user_can_access_reporting_dashboard($user_id)) {
                return true;
            }
            return rbac_user_has_access($user_id);

        case 'project_management':
            require_once realpath(__DIR__ . '/rbac_unified.php');
            return rbac_can($user_id, 'project.view');

        case 'pending_approvals':
        case 'risk_approval_dashboard':
            require_once realpath(__DIR__ . '/risk_approval.php');
            return risk_approval_user_can_access_dashboard($user_id);

        case 'my_reporting_view_all_risks':
            if (rbac_user_has_module_permission($user_id, 'viewrisks')
                || rbac_user_has_module_permission($user_id, 'risk.list')
                || rbac_user_has_module_permission($user_id, 'view_all_risks')) {
                return true;
            }
            if (function_exists('is_risk_supervisor_role') && is_risk_supervisor_role($user_id)) {
                return true;
            }
            return function_exists('is_risk_mgmt_viewer_role') && is_risk_mgmt_viewer_role($user_id);

        case 'reporting_admin':
            return rbac_user_has_module_permission($user_id, 'reporting_admin_access');

        case 'reporting_admin_compliance':
            return rbac_user_has_module_permission($user_id, 'reporting_admin_access')
                && rbac_user_has_module_permission($user_id, 'compliance');

        case 'reporting_admin_governance':
            return rbac_user_has_module_permission($user_id, 'reporting_admin_access')
                && rbac_user_has_module_permission($user_id, 'governance');

        case 'configure':
        case 'configure_settings':
        case 'configure_risk_catalog':
        case 'configure_risk_formula':
        case 'configure_review_settings':
        case 'configure_add_remove_values':
        case 'configure_custom_names':
        case 'configure_team_leaders':
        case 'configure_centers':
        case 'configure_org_hierarchy':
        case 'configure_business_roles':
        case 'configure_user_management':
        case 'configure_user_scope':
        case 'configure_audit_dashboard':
        case 'configure_asset_valuation':
        case 'configure_delete_risks':
        case 'configure_import_risks':
        case 'configure_delete_review_cycles':
        case 'configure_audit_trail':
        case 'configure_import_export':
        case 'configure_active_assessments':
        case 'configure_health_check':
        case 'configure_about':
            return rbac_sidebar_is_system_admin($user_id);

        case 'configure_organization_controls':
            // Only system administrators may manage organization (CE) controls.
            return rbac_sidebar_is_system_admin($user_id);

        case 'vrm_module':
            require_once(realpath(__DIR__ . '/../vrm/includes/vrm_rbac.php'));
            require_once(realpath(__DIR__ . '/../vrm/includes/vrm_ui_access.php'));

            return vrm_user_can_access_vrm_module($user_id);

        case 'vrm_vendors':
            return can_show_sidebar_menu('vrm_module', $user_id);

        case 'vrm_dashboard':
            return can_show_sidebar_menu('vrm_module', $user_id);

        case 'vrm_templates':
            require_once(realpath(__DIR__ . '/../vrm/includes/vrm_ui_access.php'));

            return vrm_user_has_thirdparty_read_capability($user_id, VRM_CAP_THIRDPARTY_TEMPLATE_VIEW);

        case 'vrm_template_sets':
            require_once(realpath(__DIR__ . '/../vrm/includes/vrm_ui_access.php'));

            return vrm_user_has_thirdparty_read_capability($user_id, VRM_CAP_THIRDPARTY_TEMPLATESET_VIEW);

        case 'vrm_risk_assessments':
            require_once(realpath(__DIR__ . '/../vrm/includes/vrm_rbac.php'));

            return can_show_sidebar_menu('vrm_module', $user_id) && rbac_can_admin_vrm($user_id);

        case 'vrm_approval':
            require_once(realpath(__DIR__ . '/../vrm/includes/vrm_ui_access.php'));
            return vrm_user_can_access_vrm_approval_ui($user_id);

        case 'vrm_reports':
            require_once(realpath(__DIR__ . '/../vrm/includes/vrm_ui_access.php'));
            return vrm_user_can_access_vrm_reports($user_id);

        case 'vrm_audit':
            require_once(realpath(__DIR__ . '/../vrm/includes/vrm_ui_access.php'));

            return vrm_user_has_thirdparty_read_capability($user_id, VRM_CAP_THIRDPARTY_AUDIT_VIEW);

        case 'asset_management':
            return rbac_user_has_module_permission($user_id, 'asset');

        case 'ai_classification':
        case 'ai_classification_systems':
        case 'ai_classification_assess':
            require_once(realpath(__DIR__ . '/../ai_classification/includes/ai_classification_rbac.php'));

            return ai_classify_user_can_access_module($user_id);

        case 'ai_classification_questions':
            require_once(realpath(__DIR__ . '/../ai_classification/includes/ai_classification_rbac.php'));

            return ai_classify_has_permission($user_id, AI_CLASSIFY_PERM_ADMIN);

        default:
            return false;
    }
}

/**
 * Normalize role slug/name for login redirect checks (risk-team).
 */
function post_login_normalize_role_key(string $role): string
{
    $role = strtolower(trim($role));
    $role = str_replace('_', '-', $role);

    return preg_replace('/[^a-z0-9\-]+/', '-', $role) ?? '';
}

/**
 * True when the user has the risk-team role (RBAC slug, legacy business role, or alias).
 */
function user_has_risk_team_login_role(int $user_id): bool
{
    if ($user_id <= 0) {
        return false;
    }

    require_once realpath(__DIR__ . '/rbac_scope.php');

    if (function_exists('rbac_user_has_role_slug')) {
        foreach (['RISK_TEAM', 'risk-team', 'BR_RISK_TEAM'] as $role_slug) {
            if (rbac_user_has_role_slug($user_id, $role_slug)) {
                return true;
            }
        }
    }

    foreach (get_user_assignments($user_id) as $assignment) {
        if (post_login_normalize_role_key((string) ($assignment['role'] ?? '')) === 'risk-team') {
            return true;
        }
    }

    if (function_exists('get_user_roles')) {
        foreach ((array) get_user_roles($user_id) as $role) {
            if (post_login_normalize_role_key((string) $role) === 'risk-team') {
                return true;
            }
        }
    }

    try {
        $db = db_open();
        $stmt = $db->prepare(
            'SELECT ubr.name AS business_role_name, r.slug AS rbac_slug
             FROM user u
             LEFT JOIN user_business_roles ubr ON ubr.value = u.role_id
             LEFT JOIN roles r ON r.legacy_business_role_value = u.role_id
             WHERE u.value = :uid
             LIMIT 1'
        );
        $stmt->execute([':uid' => $user_id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
        db_close($db);

        if (post_login_normalize_role_key((string) ($row['business_role_name'] ?? '')) === 'risk-team') {
            return true;
        }

        $slug_key = post_login_normalize_role_key((string) ($row['rbac_slug'] ?? ''));
        if ($slug_key === 'risk-team' || $slug_key === 'br-risk-team') {
            return true;
        }
    } catch (Throwable $e) {
        if (isset($db)) {
            db_close($db);
        }
    }

    return false;
}

/**
 * Reject external/open redirects while allowing in-app relative paths.
 */
function post_login_redirect_path_is_safe(string $path): bool
{
    $path = trim($path);
    if ($path === '') {
        return false;
    }
    if (preg_match('#^(https?:)?//#i', $path)) {
        return false;
    }
    if (strpos($path, '..') !== false) {
        return false;
    }

    return (bool) preg_match('#^[a-zA-Z0-9_./?=&%-]+$#', $path);
}

/**
 * Role-based default landing page after login (no requested_url).
 */
function get_post_login_redirect_for_user(int $user_id): string
{
    if ($user_id <= 0) {
        return 'reports/index.php';
    }

    if (user_has_risk_team_login_role($user_id)) {
        if (can_show_sidebar_menu('reporting_admin', $user_id)) {
            return 'reports/admin_index.php';
        }

        return get_post_login_landing_url_without_reporting_default($user_id);
    }

    if (can_show_sidebar_menu('my_reporting_overview', $user_id)) {
        return 'reports/index.php';
    }

    return get_post_login_landing_url_without_reporting_default($user_id);
}

/**
 * Fallback destinations when the preferred reporting page is not accessible.
 */
function get_post_login_landing_url_without_reporting_default(int $user_id): string
{
    if (can_show_sidebar_menu('risk_submit', $user_id)) {
        return 'management/index.php';
    }
    if (can_show_sidebar_menu('risk_plan_mitigations', $user_id)) {
        return 'management/my_plan_mitigations.php';
    }
    if (can_show_sidebar_menu('governance', $user_id)) {
        return 'governance/index.php';
    }
    if (can_show_sidebar_menu('compliance', $user_id)) {
        return 'compliance/index.php';
    }
    if (can_show_sidebar_menu('vrm_module', $user_id)) {
        return 'vrm/index.php';
    }

    return 'account/profile.php';
}

/**
 * First page the user can open after login (avoids redirect loop to reports without access).
 */
function get_post_login_landing_url(): string
{
    if (isset($_SESSION['requested_url'])) {
        $requested_url = (string) $_SESSION['requested_url'];
        unset($_SESSION['requested_url']);

        if (post_login_redirect_path_is_safe($requested_url)) {
            return $requested_url;
        }
    }

    $uid = (int) ($_SESSION['uid'] ?? 0);
    if ($uid <= 0) {
        return 'index.php';
    }

    return get_post_login_redirect_for_user($uid);
}

/**
 * True when any VRM submenu entry would render (show parent even if only audit).
 */
function sidebar_vrm_section_visible(int $user_id): bool
{
    foreach (['vrm_dashboard', 'vrm_vendors', 'vrm_templates', 'vrm_template_sets', 'vrm_approval', 'vrm_reports', 'vrm_audit'] as $key) {
        if (can_show_sidebar_menu($key, $user_id)) {
            return true;
        }
    }

    return can_show_sidebar_menu('vrm_module', $user_id);
}
