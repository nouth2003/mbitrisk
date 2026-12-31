<?php
 /* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

// MySQL Database Host Name
define('DB_HOSTNAME', getenv('DB_HOSTNAME') ?: (getenv('SIMPLERISK_DB_HOSTNAME') ?: 'mbrisk-db'));

// MySQL Database Port Number
define('DB_PORT', getenv('DB_PORT') ?: (getenv('SIMPLERISK_DB_PORT') ?: '3306'));

// MySQL Database User Name
define('DB_USERNAME', getenv('DB_USERNAME') ?: (getenv('SIMPLERISK_DB_USERNAME') ?: 'mbriskuser'));

// MySQL Database Password (strictly env-driven; fail closed if unset)
$__db_password = getenv('DB_PASSWORD');
if ($__db_password === false || $__db_password === '') {
    $__db_password = getenv('SIMPLERISK_DB_PASSWORD');
}
if ($__db_password === false || $__db_password === '') {
    error_log('MBIT config.php: DB_PASSWORD / SIMPLERISK_DB_PASSWORD environment variable is not set.');
    $__db_password = '';
}
define('DB_PASSWORD', $__db_password);
unset($__db_password);

// MySQL Database Name
define('DB_DATABASE', getenv('DB_DATABASE') ?: (getenv('SIMPLERISK_DB_DATABASE') ?: 'mbriskdata'));

// Use database for sessions
define('USE_DATABASE_FOR_SESSIONS', 'true');

// Path to the certificate to be used for SSL connections to the database
define('DB_SSL_CERTIFICATE_PATH', '');

// Enable SimpleRisk installer script
define('SIMPLERISK_INSTALLED', 'true');

// Unified RBAC (phase 4 default: strict, no legacy fallbacks)
if (!defined('RBAC_UNIFIED_ENABLED')) {
    $v = getenv('RBAC_UNIFIED_ENABLED');
    define('RBAC_UNIFIED_ENABLED', $v === false || $v === '' ? true : filter_var($v, FILTER_VALIDATE_BOOLEAN));
}
if (!defined('RBAC_UNIFIED_STRICT')) {
    $v = getenv('RBAC_UNIFIED_STRICT');
    define('RBAC_UNIFIED_STRICT', $v === false || $v === '' ? true : filter_var($v, FILTER_VALIDATE_BOOLEAN));
}
/** Role-permission storage hardening: no VIEW writes, strict resolve, cross-role guards */
if (!defined('RBAC_STRICT_MODE')) {
    $v = getenv('RBAC_STRICT_MODE');
    if ($v === false || $v === '') {
        define('RBAC_STRICT_MODE', RBAC_UNIFIED_STRICT);
    } else {
        define('RBAC_STRICT_MODE', filter_var($v, FILTER_VALIDATE_BOOLEAN));
    }
}

/** Role slug → allowed permission categories (ALL = unrestricted). Override via env JSON not supported; edit here. */
if (!defined('RBAC_ROLE_PERMISSION_POLICY')) {
    define('RBAC_ROLE_PERMISSION_POLICY', [
        'GLOBAL_ADMIN' => ['ALL'],
        'CENTER_DIRECTOR' => ['RISK', 'USER', 'AI_CLASSIFICATION'],
        'TEAM_LEAD' => ['RISK', 'USER', 'AI_CLASSIFICATION'],
        'RISK_SUPERVISOR' => ['RISK', 'AI_CLASSIFICATION'],
        'USER' => ['USER', 'AI_CLASSIFICATION'],
        'RISK_MANAGER' => ['RISK', 'USER', 'AI_CLASSIFICATION'],
        'RISK_COORDINATOR' => ['RISK', 'USER', 'AI_CLASSIFICATION'],
        'RISK_OWNER' => ['RISK', 'USER', 'AI_CLASSIFICATION'],
        'AUDITOR' => ['RISK', 'USER', 'AI_CLASSIFICATION'],
        'ASSET_OWNER' => ['USER', 'AI_CLASSIFICATION'],
        'RISK_TEAM' => ['RISK', 'USER', 'AI_CLASSIFICATION'],
        'BR_RISK_TEAM' => ['RISK', 'USER', 'AI_CLASSIFICATION'],
        'RISK_MGMT_VIEWER' => ['RISK', 'USER', 'AI_CLASSIFICATION'],
        'risk_reviewer_l1' => ['RISK'],
        'risk_approver_l2' => ['RISK'],
        'SYSTEM_ADMIN' => ['ALL'],
        // Slug not listed above (e.g. newly created role "Kế toán") — operational permissions
        'DEFAULT' => ['RISK', 'USER', 'AI_CLASSIFICATION'],
    ]);
}

if (!defined('RBAC_AUTO_FILTER_INVALID')) {
    $v = getenv('RBAC_AUTO_FILTER_INVALID');
    define('RBAC_AUTO_FILTER_INVALID', $v !== false && $v !== '' && filter_var($v, FILTER_VALIDATE_BOOLEAN));
}

/** Permission-level SoD within role templates (uses RBAC_SOD_MODE for block vs warn). */
if (!defined('RBAC_SOD_PERMISSION_ENABLED')) {
    $v = getenv('RBAC_SOD_PERMISSION_ENABLED');
    define('RBAC_SOD_PERMISSION_ENABLED', $v === false || $v === '' ? true : filter_var($v, FILTER_VALIDATE_BOOLEAN));
}
/** Skip permission SoD when saving with is_system_admin (explicit opt-in only). */
if (!defined('RBAC_SOD_PERMISSION_SKIP_ADMIN')) {
    $v = getenv('RBAC_SOD_PERMISSION_SKIP_ADMIN');
    define('RBAC_SOD_PERMISSION_SKIP_ADMIN', $v !== false && $v !== '' && filter_var($v, FILTER_VALIDATE_BOOLEAN));
}
/** Enforce permission SoD on GLOBAL_ADMIN / SYSTEM_ADMIN role templates. */
if (!defined('RBAC_SOD_PERMISSION_ENFORCE_GLOBAL_ADMIN')) {
    $v = getenv('RBAC_SOD_PERMISSION_ENFORCE_GLOBAL_ADMIN');
    define('RBAC_SOD_PERMISSION_ENFORCE_GLOBAL_ADMIN', $v !== false && $v !== '' && filter_var($v, FILTER_VALIDATE_BOOLEAN));
}

if (!defined('RBAC_SOD_MODE')) {
    $mode = getenv('RBAC_SOD_MODE');
    if ($mode === false || $mode === '') {
        $legacy = getenv('RBAC_SOD_ENFORCE');
        if ($legacy !== false && $legacy !== '' && filter_var($legacy, FILTER_VALIDATE_BOOLEAN)) {
            $mode = 'HARD';
        } else {
            $mode = 'SOFT';
        }
    }
    $mode = strtoupper(trim((string) $mode));
    if (!in_array($mode, ['OFF', 'SOFT', 'HARD', 'GRADUAL'], true)) {
        $mode = 'SOFT';
    }
    define('RBAC_SOD_MODE', $mode);
}

/** @deprecated Use RBAC_SOD_MODE */
if (!defined('RBAC_SOD_ENABLED')) {
    define('RBAC_SOD_ENABLED', RBAC_SOD_MODE !== 'OFF');
}

/** @deprecated Use RBAC_SOD_MODE === 'HARD' */
if (!defined('RBAC_SOD_ENFORCE')) {
    define('RBAC_SOD_ENFORCE', RBAC_SOD_MODE === 'HARD');
}

if (!defined('RBAC_SOD_SLA_DAYS_HIGH')) {
    $v = getenv('RBAC_SOD_SLA_DAYS_HIGH');
    define('RBAC_SOD_SLA_DAYS_HIGH', $v !== false && $v !== '' ? max(1, (int) $v) : 7);
}

if (!defined('RBAC_SOD_SLA_DAYS_LOW')) {
    $v = getenv('RBAC_SOD_SLA_DAYS_LOW');
    define('RBAC_SOD_SLA_DAYS_LOW', $v !== false && $v !== '' ? max(1, (int) $v) : 30);
}

// RBAC backward compatibility — deprecated; keep false after phase 4
if (!defined('RBAC_COMPAT_MODE')) {
    $rbac_compat_env = getenv('RBAC_COMPAT_MODE');
    if ($rbac_compat_env !== false && $rbac_compat_env !== '') {
        define('RBAC_COMPAT_MODE', filter_var($rbac_compat_env, FILTER_VALIDATE_BOOLEAN));
    } else {
        define('RBAC_COMPAT_MODE', false);
    }
}

if (!defined('VRM_COMPAT_MODE')) {
    $vrm_compat_env = getenv('VRM_COMPAT_MODE');
    if ($vrm_compat_env !== false && $vrm_compat_env !== '') {
        define('VRM_COMPAT_MODE', filter_var($vrm_compat_env, FILTER_VALIDATE_BOOLEAN));
    } else {
        define('VRM_COMPAT_MODE', false);
    }
}

// Enterprise governance — frozen catalog; audit retention >= 90 days (see docs/RBAC_GOVERNANCE.md)
if (!defined('RBAC_MODEL_FROZEN')) {
    $v = getenv('RBAC_MODEL_FROZEN');
    define(
        'RBAC_MODEL_FROZEN',
        $v !== false && $v !== '' ? filter_var($v, FILTER_VALIDATE_BOOLEAN) : true
    );
}
if (!defined('RBAC_AUDIT_RETENTION_DAYS')) {
    $v = getenv('RBAC_AUDIT_RETENTION_DAYS');
    define('RBAC_AUDIT_RETENTION_DAYS', $v !== false && $v !== '' ? max(90, (int) $v) : 90);
}

/**
 * Protected permissions — MUST NEVER be removed by business-role UI saves.
 * Re-applied after DELETE+INSERT (INSERT IGNORE). Use for critical extras (e.g. VRM admin).
 *
 * @var array<string, list<string>>
 */
if (!isset($GLOBALS['rbac_protected_permissions'])) {
    $GLOBALS['rbac_protected_permissions'] = [
        'CENTER_DIRECTOR' => [
            'vrm.template.admin',
        ],
    ];
}

/**
 * Baseline permissions — MUST ALWAYS exist for the role (minimum capability set).
 * Use exact permissions.key from DB (see rbac_store_permission_catalog_index).
 *
 * CENTER_DIRECTOR semantic → catalog mapping:
 *   risk.view_all      → view_all_risks
 *   risk.governance    → governance
 *   review_cycle.manage → manage_review_cycle
 *   risk.execution     → risk_execution
 *
 * @var array<string, list<string>>
 */
if (!isset($GLOBALS['rbac_role_baseline_permissions'])) {
    $GLOBALS['rbac_role_baseline_permissions'] = [
        'CENTER_DIRECTOR' => [
            'riskmanagement',
            'view_all_risks',
            'governance',
            'manage_review_cycle',
            'risk_execution',
            'risk_governance',
        ],
    ];
}

/**
 * Allowed permissions — maximum set per role when RBAC_STRICT_MODE is true.
 * Must use catalog keys; include all protected + baseline keys for the role.
 *
 * @var array<string, list<string>>
 */
if (!isset($GLOBALS['rbac_role_allowed_permissions'])) {
    $GLOBALS['rbac_role_allowed_permissions'] = [
        'CENTER_DIRECTOR' => [
            // Core / governance
            'riskmanagement',
            'view_all_risks',
            'governance',
            'governance.view',
            'risk_execution',
            'risk_governance',
            'risk_reporting',
            'reporting.view',
            'risk.list',
            'risk.dashboard',
            'risk.view',
            'review_risks',
            // Review cycle
            'manage_review_cycle',
            'review_cycle_view',
            'review_cycle.view',
            'review_cycle_create',
            'review_cycle.create',
            'review_cycle.update',
            'review_cycle_approve',
            // Risk operations (BR_MANAGEMENT day-to-day) — approval via risk_reviewer_l1 / risk_approver_l2
            'submit_risks',
            'modify_risks',
            'close_risks',
            'plan_mitigations',
            'accept_mitigation',
            'comment_risk_management',
            'add_projects',
            'delete_projects',
            'manage_projects',
            'review_insignificant',
            'review_low',
            'review_medium',
            'review_high',
            'review_veryhigh',
            // Exceptions / controls / docs / frameworks
            'approve_exception',
            'create_exception',
            'update_exception',
            'view_exception',
            'add_documentation',
            'modify_documentation',
            'delete_documentation',
            'add_new_controls',
            'modify_controls',
            'delete_controls',
            'add_new_frameworks',
            'modify_frameworks',
            'delete_frameworks',
            // Compliance / internal audit
            'compliance',
            'comment_compliance',
            'define_tests',
            'edit_tests',
            'delete_tests',
            'initiate_audits',
            'modify_audits',
            'reopen_audits',
            'delete_audits',
            // Extra modules (menu gates)
            'assessments',
            'asset',
            // VRM (assessment edit/delete risk items requires vrm.assessment.edit)
            'vrm.template.admin',
            'vrm.assessment.view',
            'vrm.assessment.create',
            'vrm.assessment.edit',
            'vrm.assessment.submit',
            'vrm.assessment.assign_team_leader',
            'vrm.assessment.assign_reviewer',
            'vrm.assessment.review',
            'vrm.assessment.submit_review',
            'vrm.assessment.approve_l1',
            'vrm.assessment.approve_l2',
            'vrm.assessment.reject',
        ],
        'risk_reviewer_l1' => [
            'riskmanagement',
            'view_all_risks',
            'view_risk',
            'risk.view',
            'risk.list',
            'review_risk',
            'review_risks',
            'risk.review',
            'approve_level1',
            'risk.approve.level1',
        ],
        'risk_approver_l2' => [
            'riskmanagement',
            'view_all_risks',
            'view_risk',
            'risk.view',
            'risk.list',
            'review_risk',
            'review_risks',
            'risk.review',
            'approve_level2',
            'risk.approve.level2',
        ],
        'AUDITOR' => [
            'risk.view',
            'view_risk',
            'view_all_risks',
            'risk.list',
            'risk.dashboard',
            'reporting.view',
            'risk_reporting',
            'governance.view',
            'governance.reports',
            'governance.audit',
            'compliance',
            'comment_compliance',
            'define_tests',
            'edit_tests',
            'initiate_audits',
            'modify_audits',
            'reopen_audits',
            'assessments',
            'asset',
            // VRM / Third-Party Risk
            'vrm.assessment.view',
            'vrm.assessment.create',
            'vrm.assessment.edit',
            'vrm.assessment.submit',
            'vrm.assessment.assign_team_leader',
            'vrm.assessment.assign_reviewer',
            'vrm.assessment.review',
            'vrm.assessment.submit_review',
            'vrm.assessment.approve_l1',
            'vrm.assessment.approve_l2',
            'vrm.assessment.reject',
            'vrm.template.admin',
            'vrm.vendor.catalog_edit',
            // Restricted third-party read capabilities + module access (canonical keys).
            'thirdparty.template.view',
            'thirdparty.templateset.view',
            'thirdparty.report.view',
            'thirdparty.audit.view',
            'tprm_access',
        ],
    ];
}

/** Active risk calculation engine version (Phase 1 = v1, LI-based only). */
if (!defined('RISK_CALCULATION_VERSION')) {
    define('RISK_CALCULATION_VERSION', 'v1');
}
if (!defined('RISK_CALCULATION_VERSION_V1')) {
    define('RISK_CALCULATION_VERSION_V1', 'v1');
}
if (!defined('RISK_CALCULATION_VERSION_V2')) {
    define('RISK_CALCULATION_VERSION_V2', 'v2');
}

?>
