<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

/**
 * Unified RBAC — single source: roles + role_permissions + role_scopes.
 *
 * Replaces:
 * - get_permissions_of_user_rbac() hardcoded role map
 * - check_permission() session / permission_to_user fallback (when RBAC_UNIFIED_STRICT=true)
 * - vrm_rbac parallel permission checks (use vrm.* permission keys)
 *
 * Env:
 * - RBAC_UNIFIED_ENABLED=true  — read role_scopes + role_permissions (default true after migration)
 * - RBAC_UNIFIED_STRICT=true   — no legacy user.admin, permission_to_user, rbac_assignments fallback
 */

if (!defined('RBAC_UNIFIED_ENABLED')) {
    $env = getenv('RBAC_UNIFIED_ENABLED');
    define('RBAC_UNIFIED_ENABLED', $env === false || $env === '' ? true : filter_var($env, FILTER_VALIDATE_BOOLEAN));
}

if (!defined('RBAC_STRICT_MODE')) {
    $env = getenv('RBAC_STRICT_MODE');
    if ($env === false || $env === '') {
        $env = getenv('RBAC_UNIFIED_STRICT');
    }
    define('RBAC_STRICT_MODE', $env === false || $env === '' ? true : filter_var($env, FILTER_VALIDATE_BOOLEAN));
}

if (!defined('RBAC_UNIFIED_STRICT')) {
    define('RBAC_UNIFIED_STRICT', RBAC_STRICT_MODE);
}

if (!defined('RBAC_DEBUG')) {
    $env = getenv('RBAC_DEBUG');
    define('RBAC_DEBUG', $env !== false && $env !== '' && filter_var($env, FILTER_VALIDATE_BOOLEAN));
}

if (!defined('RBAC_AUDIT_LOG')) {
    $env = getenv('RBAC_AUDIT_LOG');
    define('RBAC_AUDIT_LOG', $env !== false && $env !== '' && filter_var($env, FILTER_VALIDATE_BOOLEAN));
}

/**
 * Temporary diagnostics (enable with RBAC_DEBUG=true in .env).
 */
function rbac_debug_log(string $message, array $context = []): void
{
    if (!defined('RBAC_DEBUG') || !RBAC_DEBUG) {
        return;
    }
    $ctx = $context === [] ? '' : ' ' . json_encode($context, JSON_UNESCAPED_SLASHES);
    error_log('[RBAC_DEBUG] ' . $message . $ctx);
}

/** @var array<string, string> Legacy permission aliases (request key -> catalog key) */
const RBAC_UNIFIED_PERMISSION_ALIASES = [
    'assess_risks' => 'assessments',
    'viewrisks' => 'riskmanagement',
    'view_risk' => 'riskmanagement',
    'view' => 'riskmanagement',
    'modify' => 'modify_risks',
    'updaterisks' => 'modify_risks',
    'submit' => 'submit_risks',
    'admin' => 'system_admin',
    'access' => 'access',
    // Dotted business keys -> legacy catalog keys (006 migration)
    'risk.approve.level1' => 'approve_level1',
    'risk.approve.level2' => 'approve_level2',
    'review_cycle.view' => 'review_cycle_view',
    'review_cycle.create' => 'review_cycle_create',
    'review_cycle.update' => 'manage_review_cycle',
    'third_party_risk.view' => 'vrm.assessment.view',
    'third_party_risk.create' => 'vrm.assessment.create',
    'third_party_risk.update' => 'vrm.assessment.edit',
    'third_party_risk.delete' => 'vrm.assessment.edit',
    'third_party_risk.approve.l1' => 'vrm.assessment.approve_l1',
    'third_party_risk.approve.l2' => 'vrm.assessment.approve_l2',
    'thirdparty.template.view' => 'thirdparty.template.view',
    'thirdparty.templateset.view' => 'thirdparty.templateset.view',
    'thirdparty.report.view' => 'thirdparty.report.view',
    'thirdparty.audit.view' => 'thirdparty.audit.view',
    'tprm_audit_log_view' => 'thirdparty.audit.view',
    'thirdparty.audit_log' => 'thirdparty.audit.view',
    'asset.view' => 'asset',
    'asset.update' => 'asset',
    'system.admin' => 'system_admin',
    'risk.list' => 'view_all_risks',
    'risk.view_all' => 'view_all_risks',
    'view_all_risk' => 'view_all_risks',
    'risk.governance' => 'governance',
    'risk.execution' => 'risk_execution',
    'review_cycle.manage' => 'manage_review_cycle',
    'risk.dashboard' => 'risk_reporting',
    'review_cycle.monitor' => 'review_cycle_view',
    'reporting.view' => 'risk_reporting',
    // Notifications are always self-scoped by the API; any authenticated
    // user with application access may view their own inbox.
    'notifications.view' => 'access',
    'review_cycle.approve_level_1' => 'approve_level1',
    'review_cycle.approve_level_2' => 'approve_level2',
    // VRM legacy session keys -> dotted keys
    'vrm_assessment_create' => 'vrm.assessment.create',
    'vrm_assessment_view' => 'vrm.assessment.view',
    'vrm_assessment_edit' => 'vrm.assessment.edit',
    'vrm_assessment_submit' => 'vrm.assessment.submit',
    'vrm_assessment_approve_level1' => 'vrm.assessment.approve_l1',
    'vrm_assessment_approve_level2' => 'vrm.assessment.approve_l2',
    'vrm_assessment_reject' => 'vrm.assessment.reject',
    // VRM assignment workflow (Phase 3) — underscore aliases → dotted keys
    'vrm_assessment_assign_team_leader' => 'vrm.assessment.assign_team_leader',
    'vrm_assessment_assign_reviewer' => 'vrm.assessment.assign_reviewer',
    'vrm_assessment_review' => 'vrm.assessment.review',
    'vrm_assessment_submit_review' => 'vrm.assessment.submit_review',
];

/** Canonical team-lead RBAC slug (replaces DEPARTMENT_HEAD in application code). */
const RBAC_ROLE_TEAM_LEAD = 'TEAM_LEAD';

/** @var array<string, string> Legacy role slug -> canonical slug (006 migration) */
const RBAC_UNIFIED_ROLE_SLUG_ALIASES = [
    'DEPARTMENT_HEAD' => RBAC_ROLE_TEAM_LEAD,
    'COORDINATOR' => 'RISK_COORDINATOR',
    'BR_RISK_TEAM' => 'RISK_TEAM',
    'MANAGEMENT' => 'CENTER_DIRECTOR',
];

/**
 * Normalize permission key (no hardcoded role maps).
 */
function rbac_unified_resolve_permission(string $permission): string
{
    $permission = trim($permission);
    if ($permission === '') {
        return '';
    }

    return RBAC_UNIFIED_PERMISSION_ALIASES[$permission] ?? $permission;
}

/**
 * Canonical role slug for DB lookups (legacy UI/API slugs).
 */
function rbac_unified_resolve_role_slug(string $role_slug): string
{
    $role_slug = trim($role_slug);

    return RBAC_UNIFIED_ROLE_SLUG_ALIASES[$role_slug] ?? $role_slug;
}

/**
 * Slugs that satisfy a role check (canonical + legacy aliases).
 *
 * @return list<string>
 */
function rbac_unified_role_slug_variants(string $role_slug): array
{
    $canonical = rbac_unified_resolve_role_slug($role_slug);
    $variants = [$canonical, $role_slug];
    foreach (RBAC_UNIFIED_ROLE_SLUG_ALIASES as $legacy => $canon) {
        if ($canon === $canonical) {
            $variants[] = $legacy;
        }
    }

    return array_values(array_unique($variants));
}

/**
 * Canonical slug for API responses (never expose DEPARTMENT_HEAD).
 */
function rbac_unified_role_slug_for_api(string $role_slug): string
{
    return rbac_unified_resolve_role_slug($role_slug);
}

/**
 * Normalize incoming role from API/forms (accept legacy DEPARTMENT_HEAD).
 */
function rbac_unified_role_slug_from_request(string $role_slug): string
{
    return rbac_unified_resolve_role_slug($role_slug);
}

/**
 * @param array<string, mixed> $row
 * @return array<string, mixed>
 */
function rbac_unified_normalize_assignment_row(array $row): array
{
    if (isset($row['role'])) {
        $row['role'] = rbac_unified_role_slug_for_api((string) $row['role']);
    }

    return $row;
}

/**
 * @param list<array<string, mixed>> $rows
 * @return list<array<string, mixed>>
 */
function rbac_unified_normalize_assignments_list(array $rows): array
{
    return array_map('rbac_unified_normalize_assignment_row', $rows);
}

/**
 * Bust in-request caches after role_scopes / role_permissions change.
 */
function rbac_unified_clear_user_cache(int $user_id): void
{
    unset(
        $GLOBALS['__rbac_unified_scope_cache'][$user_id],
        $GLOBALS['__rbac_unified_perm_cache'][$user_id]
    );

    if (function_exists('clear_rbac_cache_for_user')) {
        clear_rbac_cache_for_user($user_id);
    }
}

function rbac_unified_table_exists(string $table): bool
{
    static $cache = [];
    if (isset($cache[$table])) {
        return $cache[$table];
    }
    if (!function_exists('db_open')) {
        require_once realpath(__DIR__ . '/functions.php');
    }
    $db = db_open();
    $stmt = $db->prepare(
        'SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = :t LIMIT 1'
    );
    $stmt->execute([':t' => $table]);
    $cache[$table] = (bool) $stmt->fetchColumn();
    db_close($db);

    return $cache[$table];
}

/**
 * @return list<array{role_id:int, slug:string, scope_type:string, center_id:?int, team_id:?int, is_system_admin:int}>
 */
function rbac_unified_load_user_scopes(int $user_id): array
{
    if (!isset($GLOBALS['__rbac_unified_scope_cache'])) {
        $GLOBALS['__rbac_unified_scope_cache'] = [];
    }
    $cache =& $GLOBALS['__rbac_unified_scope_cache'];
    if (isset($cache[$user_id])) {
        return $cache[$user_id];
    }
    if ($user_id <= 0 || !rbac_unified_table_exists('role_scopes')) {
        return $cache[$user_id] = [];
    }

    $db = db_open();
    $stmt = $db->prepare(
        'SELECT rs.role_id, r.slug, rs.scope_type, rs.center_id, rs.team_id, r.is_system_admin
         FROM role_scopes rs
         INNER JOIN roles r ON r.id = rs.role_id
         WHERE rs.user_id = :uid'
    );
    $stmt->execute([':uid' => $user_id]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    db_close($db);

    return $cache[$user_id] = $rows;
}

/**
 * @return array<string, true> permission_key => true
 */
function rbac_unified_permission_set(int $user_id): array
{
    if (!isset($GLOBALS['__rbac_unified_perm_cache'])) {
        $GLOBALS['__rbac_unified_perm_cache'] = [];
    }
    $cache =& $GLOBALS['__rbac_unified_perm_cache'];
    if (isset($cache[$user_id])) {
        return $cache[$user_id];
    }

    $set = [];

    if (RBAC_UNIFIED_ENABLED && rbac_unified_table_exists('role_permissions')) {
        $scopes = rbac_unified_load_user_scopes($user_id);
        $role_ids = [];
        foreach ($scopes as $s) {
            if (!empty($s['is_system_admin'])) {
                return $cache[$user_id] = rbac_unified_all_permission_keys();
            }
            $role_ids[(int) $s['role_id']] = true;
        }
        if ($role_ids !== []) {
            $db = db_open();
            $placeholders = implode(',', array_fill(0, count($role_ids), '?'));
            $stmt = $db->prepare(
                "SELECT DISTINCT p.`key` FROM role_permissions rp
                 INNER JOIN permissions p ON p.id = rp.permission_id
                 WHERE rp.role_id IN ($placeholders)"
            );
            $stmt->execute(array_keys($role_ids));
            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $key) {
                $set[(string) $key] = true;
            }
            db_close($db);
        }
    }

    if (!RBAC_UNIFIED_STRICT) {
        $set = array_merge($set, rbac_unified_legacy_permission_set($user_id));
    }

    return $cache[$user_id] = $set;
}

/**
 * @return array<string, true>
 */
function rbac_unified_all_permission_keys(): array
{
    static $all = null;
    if ($all !== null) {
        return $all;
    }
    if (!function_exists('get_possible_permissions')) {
        require_once realpath(__DIR__ . '/permissions.php');
    }
    $all = [];
    foreach (get_possible_permissions() as $key) {
        $all[(string) $key] = true;
    }

    return $all;
}

/**
 * Legacy fallbacks (disabled when RBAC_UNIFIED_STRICT=true).
 *
 * @return array<string, true>
 */
function rbac_unified_legacy_permission_set(int $user_id): array
{
    $set = [];

    if (function_exists('rbac_user_is_legacy_admin') && rbac_user_is_legacy_admin($user_id)) {
        return rbac_unified_all_permission_keys();
    }

    if (RBAC_UNIFIED_ENABLED && !rbac_unified_table_exists('role_scopes') && rbac_unified_table_exists('rbac_assignments')) {
        $set = array_merge($set, rbac_unified_permissions_from_legacy_assignments($user_id));
    }

    if (rbac_unified_table_exists('permission_to_user')) {
        $db = db_open();
        $stmt = $db->prepare(
            'SELECT p.`key` FROM permission_to_user p2u
             INNER JOIN permissions p ON p.id = p2u.permission_id
             WHERE p2u.user_id = :uid'
        );
        $stmt->execute([':uid' => $user_id]);
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $key) {
            $set[(string) $key] = true;
        }
        db_close($db);
    }

    return $set;
}

/**
 * Pre-migration fallback: read rbac_assignments only (no hardcoded map when role_permissions linked).
 *
 * @return array<string, true>
 */
function rbac_unified_permissions_from_legacy_assignments(int $user_id): array
{
    $set = ['access' => true];
    if (!function_exists('get_user_assignments')) {
        require_once realpath(__DIR__ . '/rbac_scope.php');
    }
    foreach (get_user_assignments($user_id) as $a) {
        $slug = (string) ($a['role'] ?? '');
        if ($slug === 'GLOBAL_ADMIN') {
            return rbac_unified_all_permission_keys();
        }
    }

    return $set;
}

/**
 * Non-terminating permission check (canonical RBAC API).
 */
function rbac_can(int $user_id, string $permission): bool
{
    if ($user_id <= 0) {
        rbac_debug_log('rbac_can denied: invalid user', ['permission' => $permission]);

        return false;
    }

    $key = rbac_unified_resolve_permission($permission);
    if ($key === '') {
        rbac_debug_log('rbac_can denied: empty key', ['user_id' => $user_id, 'permission' => $permission]);

        return false;
    }

    if ($key === 'access') {
        $allowed = rbac_unified_user_has_access($user_id);
        rbac_debug_log('rbac_can access', ['user_id' => $user_id, 'allowed' => $allowed]);

        return $allowed;
    }

    if ($key === 'system_admin' || $permission === 'admin') {
        $allowed = rbac_unified_is_system_admin($user_id);
        rbac_debug_log('rbac_can system_admin', ['user_id' => $user_id, 'allowed' => $allowed]);

        return $allowed;
    }

    $set = rbac_unified_permission_set($user_id);
    $allowed = isset($set[$key]);
    rbac_debug_log('rbac_can', [
        'user_id' => $user_id,
        'permission' => $permission,
        'resolved' => $key,
        'allowed' => $allowed,
    ]);

    return $allowed;
}

/**
 * Alias for rbac_can() — preferred name in RBAC audit/refactor docs.
 */
function rbac_has_permission(int $user_id, string $permission): bool
{
    return rbac_can($user_id, $permission);
}

function rbac_unified_user_has_access(int $user_id): bool
{
    if ($user_id <= 0) {
        return false;
    }
    if (rbac_unified_is_system_admin($user_id)) {
        return true;
    }
    if (!empty(rbac_unified_load_user_scopes($user_id))) {
        return true;
    }

    return isset(rbac_unified_permission_set($user_id)['access']);
}

function rbac_unified_is_system_admin(int $user_id): bool
{
    if ($user_id <= 0) {
        return false;
    }
    foreach (rbac_unified_load_user_scopes($user_id) as $s) {
        if (!empty($s['is_system_admin']) || ($s['slug'] ?? '') === 'GLOBAL_ADMIN') {
            return true;
        }
    }

    return isset(rbac_unified_permission_set($user_id)['system_admin']);
}

/**
 * Resource shape:
 *   type: risk|vrm_assessment|vendor|center|team
 *   id, center_id, team_id (optional hints)
 *
 * @param array<string, mixed>|null $resource
 */
function rbac_can_access_scope(int $user_id, ?array $resource = null): bool
{
    if ($user_id <= 0) {
        return false;
    }
    if ($resource === null || $resource === []) {
        return true;
    }
    if (rbac_unified_is_system_admin($user_id)) {
        return true;
    }

    $scopes = rbac_unified_load_user_scopes($user_id);
    $center_id = isset($resource['center_id']) ? (int) $resource['center_id'] : 0;
    $team_id = isset($resource['team_id']) ? (int) $resource['team_id'] : 0;

    foreach ($scopes as $s) {
        if (($s['scope_type'] ?? '') === 'GLOBAL') {
            return true;
        }
        if (($s['scope_type'] ?? '') === 'CENTER' && $center_id > 0
            && (int) ($s['center_id'] ?? 0) === $center_id) {
            return true;
        }
        if (($s['scope_type'] ?? '') === 'TEAM' && $team_id > 0
            && (int) ($s['team_id'] ?? 0) === $team_id) {
            return true;
        }
    }

    if (!RBAC_UNIFIED_STRICT && function_exists('user_can_access_risk_in_scope')) {
        require_once realpath(__DIR__ . '/rbac_scope.php');
        $risk_id = (int) ($resource['id'] ?? $resource['risk_id'] ?? 0);
        if ($risk_id > 0 && ($resource['type'] ?? '') === 'risk') {
            return user_can_access_risk_in_scope($user_id, $risk_id);
        }
    }

    return false;
}

/**
 * Terminating gate for pages/API. Throws nothing — exits with 401/403 JSON or redirect.
 *
 * @param array<string, mixed>|null $resource
 * @return int user_id when authorized
 */
/**
 * Structured RBAC access audit (ALLOW/DENY). Always logs DENY; ALLOW when RBAC_DEBUG or RBAC_AUDIT_LOG=true.
 */
function rbac_access_audit_log(
    int $user_id,
    string $permission,
    ?int $resource_id,
    bool $allowed,
    string $context = ''
): void {
    $logAllow = (defined('RBAC_DEBUG') && RBAC_DEBUG)
        || (defined('RBAC_AUDIT_LOG') && RBAC_AUDIT_LOG);
    if ($allowed && !$logAllow) {
        return;
    }

    $resourcePart = $resource_id !== null ? (string) $resource_id : '-';
    $elevated = rbac_unified_is_system_admin($user_id) ? ' elevated=1' : '';
    error_log(sprintf(
        '[RBAC_ACCESS] result=%s uid=%d permission=%s resource_id=%s context=%s%s',
        $allowed ? 'ALLOW' : 'DENY',
        $user_id,
        $permission,
        $resourcePart,
        substr($context, 0, 80),
        $elevated
    ));
}

function rbac_authorize(int $user_id, string $permission, ?array $resource = null, bool $json = true): int
{
    $resource_id = null;
    if (is_array($resource) && isset($resource['id'])) {
        $resource_id = (int) $resource['id'];
    }

    if ($user_id <= 0) {
        rbac_access_audit_log(0, $permission, $resource_id, false, 'unauthenticated');
        rbac_unified_deny(401, 'Authentication required', $json, $permission);
    }
    if (!rbac_can($user_id, $permission)) {
        rbac_access_audit_log($user_id, $permission, $resource_id, false, 'rbac_can');
        rbac_unified_deny(403, 'Forbidden', $json, $permission);
    }
    if ($resource !== null && !rbac_can_access_scope($user_id, $resource)) {
        rbac_access_audit_log($user_id, $permission, $resource_id, false, 'scope');
        rbac_unified_deny(403, 'Resource not in scope', $json, $permission);
    }

    rbac_access_audit_log($user_id, $permission, $resource_id, true, rbac_unified_is_system_admin($user_id) ? 'break_glass' : 'ok');

    return $user_id;
}

/**
 * API helper: current session actor.
 *
 * @param array<string, mixed>|null $resource
 */
function rbac_api_authorize(string $permission, ?array $resource = null): int
{
    $uid = (int) ($_SESSION['uid'] ?? 0);

    return rbac_authorize($uid, $permission, $resource, true);
}

/** Public API aliases (unified RBAC contract). */
function can(int $user_id, string $permission): bool
{
    return rbac_can($user_id, $permission);
}

function can_access_scope(int $user_id, ?array $resource = null): bool
{
    return rbac_can_access_scope($user_id, $resource);
}

function authorize(int $user_id, string $permission, ?array $resource = null, bool $json = true): int
{
    return rbac_authorize($user_id, $permission, $resource, $json);
}

/**
 * @return never
 */
function rbac_unified_deny(int $code, string $message, bool $json, ?string $permission = null): void
{
    $uid = (int) ($_SESSION['uid'] ?? 0);
    if ($permission !== null && $permission !== '') {
        rbac_access_audit_log($uid, $permission, null, false, 'deny:' . substr($message, 0, 40));
    }
    if (function_exists('log_rbac_access_denied')) {
        require_once realpath(__DIR__ . '/api_rbac.php');
        log_rbac_access_denied($message, $permission, 'rbac_unified');
    }

    http_response_code($code);
    if ($json) {
        if (!headers_sent()) {
            header('Content-Type: application/json; charset=UTF-8');
        }
        $err = $code === 401 ? 'unauthorized' : 'forbidden';
        echo json_encode([
            'success' => false,
            'error' => $err,
            'message' => $message,
        ]);
        exit;
    }

    if ($code === 401) {
        header('Location: ../index.php');
    } else {
        header('Location: ../index.php');
    }
    exit;
}
