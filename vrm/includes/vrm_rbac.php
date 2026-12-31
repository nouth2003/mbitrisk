<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * VRM RBAC — unified permissions (vrm.*) + role_scopes for data access.
 *
 * Team scope uses the same IDs as risks.team_id (team.value).
 * VRM items store teams on vendor_risk_items.team_id / implementation_team_id.
 */

declare(strict_types=1);

require_once(realpath(__DIR__ . '/../../includes/config.php'));
require_once(realpath(__DIR__ . '/../../includes/rbac_helpers.php'));
require_once(realpath(__DIR__ . '/../../includes/rbac_unified.php'));

/** Unified VRM permission keys (permissions.key / rbac_can). */
const VRM_PERM_CREATE = 'vrm.assessment.create';
const VRM_PERM_VIEW = 'vrm.assessment.view';
const VRM_PERM_EDIT = 'vrm.assessment.edit';
const VRM_PERM_SUBMIT = 'vrm.assessment.submit';
const VRM_PERM_APPROVE_L1 = 'vrm.assessment.approve_l1';
const VRM_PERM_APPROVE_L2 = 'vrm.assessment.approve_l2';
const VRM_PERM_REJECT = 'vrm.assessment.reject';
const VRM_PERM_TEMPLATE_ADMIN = 'vrm.template.admin';
const VRM_PERM_VENDOR_EDIT = 'vrm.vendor.catalog_edit';
/** Assignment workflow (canonical dotted keys; underscore aliases in rbac_unified). */
    const VRM_PERM_ASSIGN_TEAM_LEADER = 'vrm.assessment.assign_team_leader';
    const VRM_PERM_ASSIGN_REVIEWER = 'vrm.assessment.assign_reviewer';
    const VRM_PERM_REVIEW = 'vrm.assessment.review';
    const VRM_PERM_SUBMIT_REVIEW = 'vrm.assessment.submit_review';
    /** Phase 11 — Owner sends assessment to Team Leader (wired in 11.3). */
    const VRM_PERM_SEND_TO_TEAM_LEADER = 'vrm.assessment.send_to_team_leader';
    /** Phase 11 — Team Leader final approve / return (wired in 11.5). */
    const VRM_PERM_REVIEW_APPROVAL = 'vrm.assessment.review_approval';
    const TPRM_PERM_ACCESS = 'tprm_access';
    const TPRM_PERM_AUDIT_LOG_VIEW = 'tprm_audit_log_view';

/**
 * Non-terminating VRM permission check via unified RBAC.
 */
function vrm_has_permission(int $user_id, string $permission): bool
{
    return $user_id > 0 && rbac_can($user_id, $permission);
}

/**
 * Grouped TPRM access permission (view/add/edit/templates/approval/reports).
 */
function tprm_has_access(int $user_id): bool
{
    return $user_id > 0 && rbac_can($user_id, TPRM_PERM_ACCESS);
}

/**
 * Terminating API gate (401/403 JSON).
 *
 * @param array<string, mixed>|null $resource
 */
function vrm_authorize(int $user_id, string $permission, ?array $resource = null): int
{
    return rbac_authorize($user_id, $permission, $resource, true);
}

function vrm_api_authorize(string $permission, ?array $resource = null): int
{
    return rbac_api_authorize($permission, $resource);
}

function vrm_rbac_bootstrap(): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    if (!function_exists('db_open')) {
        require_once(realpath(__DIR__ . '/../../includes/functions.php'));
    }
    if (!function_exists('get_user_assignments')) {
        require_once(realpath(__DIR__ . '/../../includes/rbac_scope.php'));
    }
    if (!function_exists('has_permission')) {
        require_once(realpath(__DIR__ . '/../../includes/permissions.php'));
    }
}

function vrm_table_exists(mysqli $db, string $table): bool
{
    static $cache = [];
    $t = preg_replace('/[^a-zA-Z0-9_]/', '', $table);
    if (array_key_exists($t, $cache)) {
        return $cache[$t];
    }
    $q = mysqli_query($db, "SHOW TABLES LIKE '{$t}'");
    $cache[$t] = ($q && mysqli_num_rows($q) > 0);

    return $cache[$t];
}

function vrm_table_has_column(mysqli $db, string $table, string $column): bool
{
    static $cache = [];
    $key = $table . '.' . $column;
    if (array_key_exists($key, $cache)) {
        return $cache[$key];
    }
    $t = preg_replace('/[^a-zA-Z0-9_]/', '', $table);
    if (!vrm_table_exists($db, $t)) {
        $cache[$key] = false;

        return false;
    }
    $c = mysqli_real_escape_string($db, $column);
    $q = mysqli_query($db, "SHOW COLUMNS FROM `{$t}` LIKE '{$c}'");
    $cache[$key] = ($q && mysqli_num_rows($q) > 0);

    return $cache[$key];
}

/**
 * Distinct team IDs for an assessment (risks.team_id / team.value semantics).
 *
 * @param array<string, mixed>|null $assessment_row vendor_risk_assessments row (for fallbacks when items lack team_id)
 * @return int[]
 */
function vrm_get_assessment_team_ids(mysqli $db, int $assessment_id, ?array $assessment_row = null): array
{
    $assessment_id = (int) $assessment_id;
    if ($assessment_id <= 0) {
        return [];
    }

    $team_ids = [];

    if (vrm_table_has_column($db, 'vendor_risk_items', 'implementation_team_id')) {
        $q = mysqli_query(
            $db,
            "SELECT DISTINCT implementation_team_id AS tid FROM vendor_risk_items
             WHERE assessment_id = {$assessment_id} AND implementation_team_id > 0"
        );
        if ($q) {
            while ($row = mysqli_fetch_assoc($q)) {
                $team_ids[] = (int) $row['tid'];
            }
        }
    }

    if (vrm_table_has_column($db, 'vendor_risk_items', 'team_id')) {
        $q = mysqli_query(
            $db,
            "SELECT DISTINCT team_id AS tid FROM vendor_risk_items
             WHERE assessment_id = {$assessment_id} AND team_id > 0"
        );
        if ($q) {
            while ($row = mysqli_fetch_assoc($q)) {
                $team_ids[] = (int) $row['tid'];
            }
        }
    }

    if (vrm_table_has_column($db, 'vendor_risk_items', 'linked_risk_id')) {
        $q = mysqli_query(
            $db,
            "SELECT DISTINCT r.team_id AS tid
             FROM vendor_risk_items ri
             INNER JOIN risks r ON r.id = ri.linked_risk_id
             WHERE ri.assessment_id = {$assessment_id} AND r.team_id > 0"
        );
        if ($q) {
            while ($row = mysqli_fetch_assoc($q)) {
                $team_ids[] = (int) $row['tid'];
            }
        }
    }

    if (vrm_table_has_column($db, 'vendor_risk_templates', 'implementation_team_id')
        && vrm_table_has_column($db, 'vendor_risk_items', 'template_risk_id')) {
        $q = mysqli_query(
            $db,
            "SELECT DISTINCT vt.implementation_team_id AS tid
             FROM vendor_risk_items ri
             INNER JOIN vendor_risk_templates vt ON vt.id = ri.template_risk_id
             WHERE ri.assessment_id = {$assessment_id} AND vt.implementation_team_id > 0"
        );
        if ($q) {
            while ($row = mysqli_fetch_assoc($q)) {
                $team_ids[] = (int) $row['tid'];
            }
        }
    }

    $team_ids = array_values(array_unique(array_filter($team_ids)));
    if ($team_ids !== []) {
        return $team_ids;
    }

    return vrm_get_assessment_team_ids_fallback($db, $assessment_id, $assessment_row);
}

/**
 * When risk items have no team_id column/data, infer teams for approval holder lookup.
 *
 * @param array<string, mixed>|null $assessment_row
 * @return int[]
 */
function vrm_get_assessment_team_ids_fallback(mysqli $db, int $assessment_id, ?array $assessment_row = null): array
{
    if ($assessment_row === null || empty($assessment_row['requested_by'])) {
        $submitterCol = vrm_table_has_column($db, 'vendor_risk_assessments', 'submitted_by')
            ? 'COALESCE(submitted_by, requested_by) AS requested_by'
            : 'requested_by';
        $stmt = mysqli_prepare($db, "SELECT {$submitterCol} FROM vendor_risk_assessments WHERE id = ? LIMIT 1");
        if ($stmt) {
            mysqli_stmt_bind_param($stmt, 'i', $assessment_id);
            mysqli_stmt_execute($stmt);
            $res = mysqli_stmt_get_result($stmt);
            $assessment_row = mysqli_fetch_assoc($res) ?: [];
            mysqli_stmt_close($stmt);
        }
    }

    $team_ids = [];
    $requested_by = (int) ($assessment_row['requested_by'] ?? 0);

    if (vrm_table_exists($db, 'role_scopes')) {
        foreach ([$requested_by] as $uid) {
            if ($uid <= 0) {
                continue;
            }

            if (vrm_table_has_column($db, 'team', 'center_id')) {
                $stmt = mysqli_prepare(
                    $db,
                    'SELECT DISTINCT t.value AS tid
                     FROM role_scopes rs
                     INNER JOIN team t ON t.center_id = rs.center_id
                     WHERE rs.user_id = ?
                       AND rs.scope_type = \'CENTER\'
                       AND rs.center_id > 0
                       AND t.value > 0'
                );
                if ($stmt) {
                    mysqli_stmt_bind_param($stmt, 'i', $uid);
                    mysqli_stmt_execute($stmt);
                    $res = mysqli_stmt_get_result($stmt);
                    while ($row = mysqli_fetch_assoc($res)) {
                        $team_ids[] = (int) $row['tid'];
                    }
                    mysqli_stmt_close($stmt);
                }
            }

            $stmt = mysqli_prepare(
                $db,
                'SELECT DISTINCT rs.team_id AS tid
                 FROM role_scopes rs
                 WHERE rs.user_id = ?
                   AND rs.scope_type = \'TEAM\'
                   AND rs.team_id > 0'
            );
            if ($stmt) {
                mysqli_stmt_bind_param($stmt, 'i', $uid);
                mysqli_stmt_execute($stmt);
                $res = mysqli_stmt_get_result($stmt);
                while ($row = mysqli_fetch_assoc($res)) {
                    $team_ids[] = (int) $row['tid'];
                }
                mysqli_stmt_close($stmt);
            }
        }
    }

    $team_ids = array_values(array_unique(array_filter($team_ids)));
    if ($team_ids !== []) {
        return $team_ids;
    }

    if ($requested_by > 0 && vrm_table_exists($db, 'user_to_team')) {
        $stmt = mysqli_prepare($db, 'SELECT DISTINCT team_id AS tid FROM user_to_team WHERE user_id = ? AND team_id > 0');
        if ($stmt) {
            mysqli_stmt_bind_param($stmt, 'i', $requested_by);
            mysqli_stmt_execute($stmt);
            $res = mysqli_stmt_get_result($stmt);
            while ($row = mysqli_fetch_assoc($res)) {
                $team_ids[] = (int) $row['tid'];
            }
            mysqli_stmt_close($stmt);
        }
    }

    return array_values(array_unique(array_filter($team_ids)));
}

/**
 * Load assessment row with team_ids, center_ids, max_residual for matrix.
 */
function vrm_assessment_load_context(mysqli $db, $assessment): ?array
{
    if (is_int($assessment) || is_string($assessment)) {
        $id = (int)$assessment;
        $stmt = mysqli_prepare($db, 'SELECT a.*, v.name AS vendor_name FROM vendor_risk_assessments a LEFT JOIN vendors v ON v.id = a.vendor_id WHERE a.id = ? LIMIT 1');
        if ($stmt === false) {
            return null;
        }
        mysqli_stmt_bind_param($stmt, 'i', $id);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        $assessment = mysqli_fetch_assoc($res) ?: null;
        mysqli_stmt_close($stmt);
    }

    if (!is_array($assessment) || empty($assessment['id'])) {
        return null;
    }

    $assessment_id = (int) $assessment['id'];
    $assessment['team_ids'] = vrm_get_assessment_team_ids($db, $assessment_id, $assessment);
    $assessment['center_ids'] = vrm_get_assessment_center_ids($db, $assessment_id, $assessment['team_ids'], $assessment);
    $assessment['max_residual_score'] = vrm_get_assessment_max_residual_score($db, $assessment_id);
    $assessment['risk_level_band'] = vrm_residual_to_risk_level_band((float)$assessment['max_residual_score']);

    return $assessment;
}

/**
 * Center IDs from teams (team.center_id) when column exists.
 *
 * @param int[] $team_ids
 * @return int[]
 */
function vrm_get_assessment_center_ids(mysqli $db, int $assessment_id, array $team_ids = [], ?array $assessment_row = null): array
{
    if (empty($team_ids)) {
        $team_ids = vrm_get_assessment_team_ids($db, $assessment_id, $assessment_row);
    }

    $center_ids = [];

    if (!empty($team_ids) && vrm_table_has_column($db, 'team', 'center_id')) {
        $ids = implode(',', array_map('intval', $team_ids));
        $q = mysqli_query($db, "SELECT DISTINCT center_id FROM team WHERE `value` IN ({$ids}) AND center_id > 0");
        if ($q) {
            while ($row = mysqli_fetch_assoc($q)) {
                $center_ids[] = (int) $row['center_id'];
            }
        }
    }

    if ($center_ids === [] && vrm_table_exists($db, 'role_scopes')) {
        $submitter = (int) ($assessment_row['submitted_by'] ?? $assessment_row['requested_by'] ?? 0);
        foreach ([$submitter] as $uid) {
            if ($uid <= 0) {
                continue;
            }
            $stmt = mysqli_prepare(
                $db,
                'SELECT DISTINCT center_id FROM role_scopes
                 WHERE user_id = ? AND scope_type = \'CENTER\' AND center_id > 0'
            );
            if ($stmt) {
                mysqli_stmt_bind_param($stmt, 'i', $uid);
                mysqli_stmt_execute($stmt);
                $res = mysqli_stmt_get_result($stmt);
                while ($row = mysqli_fetch_assoc($res)) {
                    $center_ids[] = (int) $row['center_id'];
                }
                mysqli_stmt_close($stmt);
            }
        }
    }

    return array_values(array_unique(array_filter($center_ids)));
}

function vrm_get_assessment_max_residual_score(mysqli $db, int $assessment_id): float
{
    if (!function_exists('vrm_sql_raw25_score_zero_if_null')) {
        require_once(realpath(__DIR__ . '/vrm_reporting_sql.php'));
    }

    $scoreSql = vrm_sql_raw25_score_zero_if_null('residual_impact', 'residual_likelihood');
    $stmt = mysqli_prepare(
        $db,
        "SELECT MAX({$scoreSql}) AS mx FROM vendor_risk_items WHERE assessment_id = ?"
    );
    if ($stmt === false) {
        return 0.0;
    }
    mysqli_stmt_bind_param($stmt, 'i', $assessment_id);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    $row = $res ? mysqli_fetch_assoc($res) : null;
    mysqli_stmt_close($stmt);

    return (float)($row['mx'] ?? 0);
}

function vrm_residual_to_risk_level_band(float $score): string
{
    if ($score >= 20) {
        return 'critical';
    }
    if ($score >= 12) {
        return 'high';
    }
    if ($score >= 6) {
        return 'medium';
    }
    if ($score > 0) {
        return 'low';
    }

    return 'low';
}

function vrm_user_is_admin(int $user_id): bool
{
    vrm_rbac_bootstrap();

    if ($user_id <= 0) {
        $user_id = (int) ($_SESSION['uid'] ?? 0);
    }

    return $user_id > 0 && rbac_can($user_id, 'system_admin');
}

/** @deprecated Use vrm_has_permission() — kept for callers migrating off session bits. */
function vrm_user_has_session_permission(string $permission_key): bool
{
    vrm_rbac_bootstrap();

    return vrm_has_permission((int) ($_SESSION['uid'] ?? 0), $permission_key);
}

function vrm_user_has_any_rbac_assignment(int $user_id): bool
{
    return !empty(vrm_get_user_rbac_assignments($user_id));
}

/**
 * Risk Team business/system role — full VRM menu and operational access.
 */
function vrm_user_is_risk_team_role(int $user_id): bool
{
    vrm_rbac_bootstrap();

    if ($user_id <= 0) {
        return false;
    }

    if (!function_exists('rbac_user_has_role_slug')) {
        require_once realpath(__DIR__ . '/../../includes/rbac_scope.php');
    }

    if (rbac_user_has_role_slug($user_id, 'RISK_TEAM')) {
        return true;
    }

    try {
        $db = db_open();
        $stmt = $db->prepare(
            'SELECT r.slug
             FROM user u
             INNER JOIN roles r ON r.legacy_business_role_value = u.role_id
             WHERE u.value = :uid
             LIMIT 1'
        );
        $stmt->execute([':uid' => $user_id]);
        $slug = (string) ($stmt->fetchColumn() ?: '');
        db_close($db);
    } catch (Throwable $e) {
        if (isset($db)) {
            db_close($db);
        }
        $slug = '';
    }

    if ($slug === '') {
        return false;
    }

    $variants = function_exists('rbac_unified_role_slug_variants')
        ? rbac_unified_role_slug_variants('RISK_TEAM')
        : ['RISK_TEAM', 'BR_RISK_TEAM'];

    return in_array($slug, $variants, true);
}

/**
 * Template sets, vendor catalog admin, matrix configuration.
 */
function rbac_can_admin_vrm(int $user_id): bool
{
    vrm_rbac_bootstrap();

    if ($user_id <= 0) {
        return false;
    }

    if (tprm_has_access($user_id)) {
        return true;
    }

    if (vrm_user_is_risk_team_role($user_id)) {
        return true;
    }

    if (rbac_unified_is_system_admin($user_id) || vrm_has_permission($user_id, VRM_PERM_TEMPLATE_ADMIN)) {
        return true;
    }

    foreach (rbac_unified_load_user_scopes($user_id) as $s) {
        if (in_array($s['slug'] ?? '', ['COORDINATOR', 'GLOBAL_ADMIN'], true)
            && ($s['scope_type'] ?? '') === 'GLOBAL') {
            return true;
        }
    }

    return false;
}

/**
 * @return array<int, array<string, mixed>>
 */
function vrm_get_user_rbac_assignments(int $user_id): array
{
    vrm_rbac_bootstrap();

    return get_user_assignments($user_id);
}

function vrm_user_has_role_on_teams(int $user_id, array $roles, array $team_ids): bool
{
    if (empty($team_ids)) {
        return false;
    }

    $expanded_roles = [];
    foreach ($roles as $role) {
        $expanded_roles = array_merge(
            $expanded_roles,
            function_exists('rbac_unified_role_slug_variants')
                ? rbac_unified_role_slug_variants((string) $role)
                : [(string) $role]
        );
    }
    $expanded_roles = array_values(array_unique($expanded_roles));

    $assignments = vrm_get_user_rbac_assignments($user_id);
    foreach ($assignments as $a) {
        if (rbac_can($user_id, 'system_admin')) {
            return true;
        }
        if (!in_array($a['role'] ?? '', $expanded_roles, true)) {
            continue;
        }
        if (($a['scope_type'] ?? '') === 'TEAM' && in_array((int)($a['team_id'] ?? 0), $team_ids, true)) {
            return true;
        }
    }

    return false;
}

function vrm_user_has_role_on_centers(int $user_id, array $roles, array $center_ids): bool
{
    if (empty($center_ids)) {
        return false;
    }

    $assignments = vrm_get_user_rbac_assignments($user_id);
    foreach ($assignments as $a) {
        if (rbac_can($user_id, 'system_admin')) {
            return true;
        }
        if (!in_array($a['role'] ?? '', $roles, true)) {
            continue;
        }
        if (($a['scope_type'] ?? '') === 'CENTER' && in_array((int)($a['center_id'] ?? 0), $center_ids, true)) {
            return true;
        }
    }

    return false;
}

function vrm_user_is_assessment_creator(int $user_id, array $assessment): bool
{
    return (int)($assessment['requested_by'] ?? 0) === $user_id;
}

/**
 * User has GLOBAL scope via rbac_assignments.
 */
function vrm_user_has_global_admin_assignment(int $user_id): bool
{
    return rbac_can($user_id, 'system_admin');
}

/**
 * User TEAM assignment overlaps assessment team_ids (risks.team_id / team.value).
 */
function vrm_user_shares_team_with_assessment(int $user_id, array $assessment): bool
{
    $assessment_teams = $assessment['team_ids'] ?? [];
    if (empty($assessment_teams)) {
        return false;
    }

    $user_teams = vrm_all_team_ids_from_assignments($user_id);
    if (empty($user_teams)) {
        return false;
    }

    return !empty(array_intersect($assessment_teams, $user_teams));
}

/**
 * User is in approval chain (creator, pending step, or past approver in history).
 */
function vrm_user_in_approval_chain(int $user_id, array $assessment): bool
{
    if (vrm_user_is_assessment_creator($user_id, $assessment)) {
        return true;
    }

    if (!function_exists('vrm_user_pending_approval_level')) {
        require_once(realpath(__DIR__ . '/vrm_approval_engine.php'));
    }

    if (vrm_user_pending_approval_level($user_id, $assessment) !== null) {
        return true;
    }

    $assessment_id = (int) ($assessment['id'] ?? 0);
    if ($assessment_id > 0 && function_exists('vrm_user_appears_in_approval_history')) {
        return vrm_user_appears_in_approval_history($user_id, $assessment_id);
    }

    return false;
}

function rbac_can_create_vrm_assessment(int $user_id): bool
{
    vrm_rbac_bootstrap();

    if (tprm_has_access($user_id)) {
        return true;
    }

    if ((rbac_can($user_id, 'system_admin') || rbac_can($user_id, 'vrm.template.admin'))) {
        return true;
    }

    if (vrm_has_permission($user_id, VRM_PERM_CREATE)) {
        return true;
    }

    if (vrm_user_has_role_on_teams($user_id, ['COORDINATOR', 'RISK_COORDINATOR', 'TEAM_LEAD', 'GLOBAL_ADMIN'], vrm_all_team_ids_from_assignments($user_id))) {
        return true;
    }

    if (vrm_user_is_risk_team_role($user_id)) {
        return true;
    }

    return false;
}

function rbac_can_view_vrm_assessment(int $user_id, $assessment): bool
{
    vrm_rbac_bootstrap();

    if (tprm_has_access($user_id)) {
        return true;
    }

    if (vrm_user_is_risk_team_role($user_id)) {
        return true;
    }

    if ((rbac_can($user_id, 'system_admin') || rbac_can($user_id, 'vrm.template.admin'))) {
        return true;
    }

    if (!is_array($assessment)) {
        return false;
    }

    if (rbac_can_admin_vrm($user_id)) {
        return true;
    }

    if (vrm_user_has_global_admin_assignment($user_id)) {
        return true;
    }

    if (vrm_user_is_assessment_creator($user_id, $assessment)) {
        return true;
    }

    $team_ids = $assessment['team_ids'] ?? [];
    $center_ids = $assessment['center_ids'] ?? [];

    if (vrm_user_shares_team_with_assessment($user_id, $assessment)) {
        return true;
    }

    if (vrm_user_has_role_on_teams($user_id, ['COORDINATOR', 'RISK_COORDINATOR', 'TEAM_LEAD'], $team_ids)) {
        return true;
    }

    if (vrm_user_has_role_on_centers($user_id, ['CENTER_DIRECTOR'], $center_ids)) {
        return true;
    }

    if (vrm_user_in_approval_chain($user_id, $assessment)) {
        return true;
    }

    // Assignment is an official authorization source: an active TEAM_LEADER or
    // REVIEWER assignment grants view regardless of owner / team / RBAC scope.
    if (vrm_user_can_view_assessment_by_assignment($user_id, $assessment)) {
        return true;
    }

    if (vrm_has_permission($user_id, VRM_PERM_VIEW)
        && vrm_user_has_role_on_teams($user_id, ['COORDINATOR', 'RISK_COORDINATOR', 'TEAM_LEAD', 'RISK_MANAGER'], $team_ids)) {
        return true;
    }

    return false;
}

/**
 * Open assessment detail / list risk items (view, edit on Draft, or submit on Draft).
 */
function rbac_can_access_vrm_assessment(int $user_id, $assessment): bool
{
    return rbac_can_view_vrm_assessment($user_id, $assessment)
        || rbac_can_edit_vrm_assessment($user_id, $assessment)
        || rbac_can_submit_vrm_assessment($user_id, $assessment);
}

function rbac_can_edit_vrm_assessment(int $user_id, $assessment): bool
{
    vrm_rbac_bootstrap();

    if ($user_id <= 0 || !is_array($assessment)) {
        return false;
    }

    if (!function_exists('vrm_assessment_status_allows_item_edit')) {
        require_once(realpath(__DIR__ . '/vrm_assessment_lifecycle.php'));
    }

    $status = (string) ($assessment['status'] ?? '');
    if (!vrm_assessment_status_allows_item_edit($status)) {
        return false;
    }

    if (tprm_has_access($user_id)) {
        return true;
    }

    if ((rbac_can($user_id, 'system_admin') || rbac_can($user_id, 'vrm.template.admin'))) {
        return true;
    }

    // Reviewer may edit risk/questionnaire items while the review is active:
    // Assigned / Under_Review / Phase 11 IN_REVIEW / ASSIGNED_TO_TEAM_LEADER and,
    // crucially, REVIEW_IN_PROGRESS (the phase the reviewer is actively working).
    // Gate is the active REVIEWER assignment (vrm_user_can_edit_assessment_by_assignment),
    // never mere ownership or team membership.
    if (in_array($status, [
        'Assigned',
        'Under_Review',
        'IN_REVIEW',
        'ASSIGNED_TO_TEAM_LEADER',
        'REVIEW_IN_PROGRESS',
    ], true)) {
        return vrm_user_can_edit_assessment_by_assignment($user_id, $assessment, 'REVIEWER')
            || rbac_can_review_vrm_assessment($user_id, $assessment);
    }

    // Draft: creator / coordinator / edit permission.
    if ($status !== 'Draft') {
        return false;
    }

    if (vrm_has_permission($user_id, VRM_PERM_EDIT)) {
        return true;
    }

    if (vrm_user_is_assessment_creator($user_id, $assessment)) {
        return true;
    }

    $team_ids = $assessment['team_ids'] ?? [];
    if (vrm_user_has_role_on_teams($user_id, ['COORDINATOR'], $team_ids)) {
        return true;
    }

    return false;
}

function rbac_can_submit_vrm_assessment(int $user_id, $assessment): bool
{
    vrm_rbac_bootstrap();

    if (tprm_has_access($user_id)) {
        return true;
    }

    if (!is_array($assessment) || ($assessment['status'] ?? '') !== 'Draft') {
        return false;
    }

    if ((rbac_can($user_id, 'system_admin') || rbac_can($user_id, 'vrm.template.admin'))) {
        return true;
    }

    if (vrm_has_permission($user_id, VRM_PERM_SUBMIT)) {
        return true;
    }

    if (vrm_user_is_assessment_creator($user_id, $assessment)) {
        return true;
    }

    if (vrm_user_has_role_on_teams($user_id, ['COORDINATOR'], $assessment['team_ids'] ?? [])) {
        return true;
    }

    return false;
}

/**
 * Approve at workflow level (1, 2, 3...) — uses approval_matrix when present.
 */
function rbac_can_approve_vrm(int $user_id, $assessment, int $level): bool
{
    vrm_rbac_bootstrap();

    if (tprm_has_access($user_id)) {
        return true;
    }

    if ((rbac_can($user_id, 'system_admin') || rbac_can($user_id, 'vrm.template.admin'))) {
        return true;
    }

    if (!is_array($assessment)) {
        return false;
    }

    $level = (int) $level;
    if ($level <= 0) {
        return false;
    }

    if (!function_exists('vrm_get_approval_chain')) {
        require_once(realpath(__DIR__ . '/vrm_approval_engine.php'));
    }
    if (!function_exists('vrm_user_can_approve_step')) {
        require_once(realpath(__DIR__ . '/vrm_approval_steps.php'));
    }

    $chain = vrm_get_approval_chain($assessment);
    $step = null;
    foreach ($chain as $s) {
        if ((int) ($s['level'] ?? 0) === $level) {
            $step = $s;
            break;
        }
    }

    if ($step === null) {
        return false;
    }

    // Only the current pending step is actionable (except admins already returned above).
    $st = strtolower((string) ($step['status'] ?? 'pending'));
    if ($st !== '' && $st !== 'pending') {
        return false;
    }

    return vrm_user_can_approve_step($user_id, $assessment, [
        'approver_role' => (string) ($step['role_required'] ?? ''),
        'approver_user_id' => $step['user_id'] ?? null,
        'user_id' => $step['user_id'] ?? null,
    ]);
}

function rbac_can_reject_vrm(int $user_id, $assessment, int $level): bool
{
    vrm_rbac_bootstrap();

    if (tprm_has_access($user_id)) {
        return true;
    }

    if (vrm_has_permission($user_id, VRM_PERM_REJECT)) {
        return true;
    }

    return rbac_can_approve_vrm($user_id, $assessment, $level);
}

/**
 * Assign Team Leader on an assessment.
 * ADMIN: global. Others: permission/coordinator/creator + team scope.
 *
 * @param array<string, mixed> $assessment
 */
function rbac_can_assign_vrm_team_leader(int $user_id, $assessment): bool
{
    vrm_rbac_bootstrap();

    if ($user_id <= 0 || !is_array($assessment)) {
        return false;
    }

    if (vrm_rbac_is_global_assignment_admin($user_id)) {
        return true;
    }

    $team_ids = $assessment['team_ids'] ?? [];
    $on_team = vrm_user_shares_team_with_assessment($user_id, $assessment)
        || vrm_user_has_role_on_teams($user_id, ['COORDINATOR', 'RISK_COORDINATOR', 'TEAM_LEAD'], $team_ids);

    if (!$on_team && !vrm_user_is_assessment_creator($user_id, $assessment)) {
        vrm_rbac_log_assignment_denial('assign_team_leader', $user_id, $assessment, 'no_team_scope');

        return false;
    }

    if (vrm_has_permission($user_id, VRM_PERM_ASSIGN_TEAM_LEADER)) {
        return true;
    }
    if (vrm_user_has_role_on_teams($user_id, ['COORDINATOR', 'RISK_COORDINATOR'], $team_ids)) {
        return true;
    }
    if (vrm_user_is_assessment_creator($user_id, $assessment)) {
        if (vrm_has_permission($user_id, VRM_PERM_SUBMIT) || vrm_has_permission($user_id, VRM_PERM_CREATE)) {
            return true;
        }
        if (!function_exists('vrm_user_can_access_vrm_module')) {
            require_once realpath(__DIR__ . '/vrm_ui_access.php');
        }
        if (vrm_user_can_access_vrm_module($user_id)) {
            return true;
        }
    }

    vrm_rbac_log_assignment_denial('assign_team_leader', $user_id, $assessment, 'forbidden');

    return false;
}

/**
 * Phase 11.3 — Owner (or authorized actor) may send assessment to Team Leader.
 * Does NOT grant assign-reviewer or approve.
 *
 * @param array<string, mixed> $assessment
 */
function rbac_can_send_to_vrm_team_leader(int $user_id, $assessment): bool
{
    vrm_rbac_bootstrap();

    if ($user_id <= 0 || !is_array($assessment)) {
        return false;
    }

    $assessment_id = (int) ($assessment['id'] ?? 0);
    if ($assessment_id <= 0) {
        return false;
    }

    if (vrm_rbac_is_global_assignment_admin($user_id) || rbac_can_admin_vrm($user_id)) {
        return true;
    }

    if (vrm_has_permission($user_id, VRM_PERM_SEND_TO_TEAM_LEADER)) {
        return true;
    }

    if (vrm_user_is_assessment_creator($user_id, $assessment)) {
        return true;
    }

    // Coordinators who can assign TL may also hand off to TL.
    if (rbac_can_assign_vrm_team_leader($user_id, $assessment)) {
        return true;
    }

    return false;
}

/**
 * Phase 11.5 — Team Leader final approve / return after reviewer submit.
 * Only the current active TEAM_LEADER (no admin/tprm bypass).
 *
 * @param array<string, mixed> $assessment
 */
function rbac_can_vrm_review_approval(int $user_id, $assessment): bool
{
    vrm_rbac_bootstrap();

    if ($user_id <= 0 || !is_array($assessment)) {
        return false;
    }

    $assessment_id = (int) ($assessment['id'] ?? 0);
    if ($assessment_id <= 0) {
        vrm_rbac_log_assignment_denial('review_approval', $user_id, $assessment, 'missing_assessment');

        return false;
    }

    if (!vrm_user_is_assigned($user_id, $assessment_id, 'TEAM_LEADER')) {
        vrm_rbac_log_assignment_denial('review_approval', $user_id, $assessment, 'not_active_team_leader');

        return false;
    }

    return true;
}

/**
 * Re-open FINAL_APPROVED → REVIEW_IN_PROGRESS: only the Team Leader of record.
 * Owner / admin / reviewer cannot reopen (no bypass).
 * After final approve the TL row is COMPLETED — match latest TEAM_LEADER assignee.
 *
 * @param array<string, mixed> $assessment
 */
function rbac_can_reopen_vrm_assessment(int $user_id, $assessment): bool
{
    vrm_rbac_bootstrap();

    if ($user_id <= 0 || !is_array($assessment)) {
        return false;
    }

    $status = (string) ($assessment['status'] ?? '');
    if ($status !== 'FINAL_APPROVED' && $status !== 'Approved') {
        vrm_rbac_log_assignment_denial('reopen', $user_id, $assessment, 'invalid_status');

        return false;
    }

    $assessment_id = (int) ($assessment['id'] ?? 0);
    if ($assessment_id <= 0) {
        return false;
    }

    $db = vrm_rbac_mysqli();
    if ($db === false) {
        vrm_rbac_log_assignment_denial('reopen', $user_id, $assessment, 'db_unavailable');

        return false;
    }
    if (!vrm_table_exists($db, 'vrm_assessment_assignments')) {
        mysqli_close($db);
        vrm_rbac_log_assignment_denial('reopen', $user_id, $assessment, 'no_assignments_table');

        return false;
    }

    $stmt = mysqli_prepare(
        $db,
        "SELECT assigned_user_id FROM vrm_assessment_assignments
         WHERE assessment_id = ? AND assigned_role = 'TEAM_LEADER'
         ORDER BY id DESC LIMIT 1"
    );
    $ok = false;
    if ($stmt) {
        mysqli_stmt_bind_param($stmt, 'i', $assessment_id);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        $row = $res ? mysqli_fetch_assoc($res) : null;
        mysqli_stmt_close($stmt);
        $ok = ((int) ($row['assigned_user_id'] ?? 0) === $user_id);
    }
    mysqli_close($db);

    if (!$ok) {
        vrm_rbac_log_assignment_denial('reopen', $user_id, $assessment, 'not_team_leader_of_record');
    }

    return $ok;
}

/**
 * Assign Reviewer — Phase 11.2: only the current active TEAM_LEADER.
 * Owner / admin / tprm alone is not sufficient (no global bypass).
 *
 * @param array<string, mixed> $assessment
 */
function rbac_can_assign_vrm_reviewer(int $user_id, $assessment): bool
{
    vrm_rbac_bootstrap();

    if ($user_id <= 0 || !is_array($assessment)) {
        return false;
    }

    $assessment_id = (int) ($assessment['id'] ?? 0);
    if ($assessment_id <= 0) {
        vrm_rbac_log_assignment_denial('assign_reviewer', $user_id, $assessment, 'missing_assessment');

        return false;
    }

    if (!vrm_user_is_assigned($user_id, $assessment_id, 'TEAM_LEADER')) {
        vrm_rbac_log_assignment_denial('assign_reviewer', $user_id, $assessment, 'not_active_team_leader');

        return false;
    }

    // Active TEAM_LEADER assignment is sufficient (workflow role).
    return true;
}

/**
 * Review assigned assessments only (unless ADMIN). No assignment ⇒ no access.
 *
 * @param array<string, mixed> $assessment
 */
function rbac_can_review_vrm_assessment(int $user_id, $assessment): bool
{
    vrm_rbac_bootstrap();

    if ($user_id <= 0 || !is_array($assessment)) {
        return false;
    }

    if (vrm_rbac_is_global_assignment_admin($user_id)) {
        return true;
    }

    $assessment_id = (int) ($assessment['id'] ?? 0);
    if ($assessment_id <= 0) {
        vrm_rbac_log_assignment_denial('review', $user_id, $assessment, 'missing_assessment');

        return false;
    }

    if (!vrm_user_is_assigned($user_id, $assessment_id, 'REVIEWER')) {
        vrm_rbac_log_assignment_denial('review', $user_id, $assessment, 'no_assignment');

        return false;
    }

    if (vrm_has_permission($user_id, VRM_PERM_REVIEW) || vrm_has_permission($user_id, VRM_PERM_EDIT)) {
        return true;
    }

    // Active REVIEWER assignment is sufficient.
    return true;
}

/**
 * Team Leader sends assessment for approval (assignment workflow).
 * Does NOT replace rbac_can_submit_vrm_assessment() (Draft creator/coordinator submit).
 *
 * @param array<string, mixed> $assessment
 */
function rbac_can_submit_vrm_assessment_review(int $user_id, $assessment): bool
{
    vrm_rbac_bootstrap();

    if ($user_id <= 0 || !is_array($assessment)) {
        return false;
    }

    if (vrm_rbac_is_global_assignment_admin($user_id)) {
        return true;
    }

    $assessment_id = (int) ($assessment['id'] ?? 0);
    if ($assessment_id <= 0) {
        vrm_rbac_log_assignment_denial('submit_review', $user_id, $assessment, 'missing_assessment');

        return false;
    }

    if (!vrm_user_shares_team_with_assessment($user_id, $assessment)
        && !vrm_user_is_assigned($user_id, $assessment_id, 'TEAM_LEADER')) {
        vrm_rbac_log_assignment_denial('submit_review', $user_id, $assessment, 'no_team_scope');

        return false;
    }

    if (!vrm_user_is_assigned($user_id, $assessment_id, 'TEAM_LEADER')) {
        vrm_rbac_log_assignment_denial('submit_review', $user_id, $assessment, 'no_assignment');

        return false;
    }

    if (vrm_has_permission($user_id, VRM_PERM_SUBMIT_REVIEW)
        || vrm_has_permission($user_id, VRM_PERM_SUBMIT)
        || vrm_has_permission($user_id, VRM_PERM_ASSIGN_REVIEWER)) {
        return true;
    }

    return true;
}

/**
 * Alias used by assignment service / Phase 2 hooks.
 *
 * @param array<string, mixed> $assessment
 */
function rbac_can_submit_vrm_assignment_for_approval(int $user_id, $assessment): bool
{
    return rbac_can_submit_vrm_assessment_review($user_id, $assessment);
}

function vrm_rbac_is_global_assignment_admin(int $user_id): bool
{
    if ($user_id <= 0) {
        return false;
    }

    if (tprm_has_access($user_id)) {
        return true;
    }
    if (rbac_can($user_id, 'system_admin') || rbac_can($user_id, 'vrm.template.admin')) {
        return true;
    }
    if (rbac_can_admin_vrm($user_id) || vrm_user_has_global_admin_assignment($user_id)) {
        return true;
    }

    return false;
}

/**
 * Lightweight active-assignment check (direct SQL; no dependency on workflow helpers).
 */
function vrm_rbac_user_has_active_assignment(int $user_id, int $assessment_id, string $role): bool
{
    if ($user_id <= 0 || $assessment_id <= 0) {
        return false;
    }

    if (!in_array($role, ['TEAM_LEADER', 'REVIEWER'], true)) {
        return false;
    }

    $db = vrm_rbac_mysqli();
    if ($db === false) {
        return false;
    }

    if (!vrm_table_exists($db, 'vrm_assessment_assignments')) {
        mysqli_close($db);

        return false;
    }

    $stmt = mysqli_prepare(
        $db,
        "SELECT 1 FROM vrm_assessment_assignments
         WHERE assessment_id = ?
           AND assigned_user_id = ?
           AND assigned_role = ?
           AND status IN ('ASSIGNED','ACCEPTED','IN_PROGRESS')
         LIMIT 1"
    );
    if ($stmt === false) {
        mysqli_close($db);

        return false;
    }
    mysqli_stmt_bind_param($stmt, 'iis', $assessment_id, $user_id, $role);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    $ok = $res && mysqli_fetch_row($res);
    mysqli_stmt_close($stmt);
    mysqli_close($db);

    return (bool) $ok;
}

/**
 * Workflow assignment roles that grant per-assessment capability.
 *
 * @return list<string>
 */
function vrm_assignment_workflow_roles(): array
{
    return ['TEAM_LEADER', 'REVIEWER'];
}

/**
 * CENTRAL AUTHORIZATION — active workflow assignment gate (SSOT).
 *
 * Assignment is an official authorization source: only assignments whose row is
 * currently active (ASSIGNED/ACCEPTED/IN_PROGRESS) grant capability. COMPLETED /
 * RETURNED assignments grant nothing on their own (remaining access falls back to
 * owner / RBAC / approval chain).
 */
function vrm_user_is_assigned(int $user_id, int $assessment_id, string $role): bool
{
    if ($user_id <= 0 || $assessment_id <= 0) {
        return false;
    }
    if (!in_array($role, vrm_assignment_workflow_roles(), true)) {
        return false;
    }

    return vrm_rbac_user_has_active_assignment($user_id, $assessment_id, $role);
}

/**
 * User has any active workflow assignment on the assessment (TL or Reviewer).
 */
function vrm_user_has_any_active_assignment(int $user_id, int $assessment_id): bool
{
    if ($user_id <= 0 || $assessment_id <= 0) {
        return false;
    }

    return vrm_user_is_assigned($user_id, $assessment_id, 'TEAM_LEADER')
        || vrm_user_is_assigned($user_id, $assessment_id, 'REVIEWER');
}

/**
 * View capability granted by an active assignment alone.
 * This is the assignment-specific branch of rbac_can_view_vrm_assessment().
 *
 * @param array<string, mixed>|int $assessment
 */
function vrm_user_can_view_assessment_by_assignment(int $user_id, $assessment, ?string $role = null): bool
{
    if ($user_id <= 0) {
        return false;
    }
    $assessment_id = is_array($assessment) ? (int) ($assessment['id'] ?? 0) : (int) $assessment;
    if ($assessment_id <= 0) {
        return false;
    }
    if ($role !== null) {
        return vrm_user_is_assigned($user_id, $assessment_id, $role);
    }

    return vrm_user_has_any_active_assignment($user_id, $assessment_id);
}

/**
 * Edit capability granted by an active assignment alone.
 * Only an active REVIEWER may edit the risk item / questionnaire content a review
 * is responsible for (the workflow keeps Team Leader edits on workflow actions,
 * not on risk-item fields).
 *
 * @param array<string, mixed>|int $assessment
 */
function vrm_user_can_edit_assessment_by_assignment(int $user_id, $assessment, string $role = 'REVIEWER'): bool
{
    if ($user_id <= 0) {
        return false;
    }
    $assessment_id = is_array($assessment) ? (int) ($assessment['id'] ?? 0) : (int) $assessment;
    if ($assessment_id <= 0) {
        return false;
    }

    return vrm_user_is_assigned($user_id, $assessment_id, $role);
}

/**
 * Alias — risk-item/questionnaire edit is the reviewer's assignment capability.
 *
 * @param array<string, mixed>|int $assessment
 */
function vrm_user_can_edit_risk_items_by_assignment(int $user_id, $assessment): bool
{
    return vrm_user_can_edit_assessment_by_assignment($user_id, $assessment, 'REVIEWER');
}

/**
 * @return mysqli|false
 */
function vrm_rbac_mysqli()
{
    $db = @mysqli_connect(DB_HOSTNAME, DB_USERNAME, DB_PASSWORD, DB_DATABASE, (int) DB_PORT);

    return $db === false ? false : $db;
}

/**
 * @param array<string, mixed> $assessment
 */
function vrm_rbac_log_assignment_denial(string $action, int $user_id, array $assessment, string $reason): void
{
    error_log('[VRM SECURITY] assignment_rbac_denied ' . json_encode([
        'action' => $action,
        'user_id' => $user_id,
        'assessment_id' => (int) ($assessment['id'] ?? 0),
        'reason' => $reason,
    ]));
}

/**
 * @return int[]
 */
function vrm_all_team_ids_from_assignments(int $user_id): array
{
    $ids = [];
    foreach (vrm_get_user_rbac_assignments($user_id) as $a) {
        if (($a['scope_type'] ?? '') === 'TEAM' && !empty($a['team_id'])) {
            $ids[] = (int)$a['team_id'];
        }
    }

    return array_values(array_unique($ids));
}

function vrm_rbac_deny_json(string $message = 'Access denied', int $http_code = 403): void
{
    if ($http_code >= 400) {
        error_log('[VRM SECURITY] api_access_denied ' . json_encode([
            'message' => $message,
            'http_code' => $http_code,
            'user_id' => (int)($_SESSION['uid'] ?? 0),
            'action' => $_POST['action'] ?? $_GET['action'] ?? '',
        ]));
    }

    http_response_code($http_code);
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode(['success' => false, 'message' => $message]);
    exit;
}

/**
 * Require capability for assessment; loads context when id passed.
 */
function vrm_require_assessment_access(mysqli $db, int $user_id, $assessment, string $capability): array
{
    $ctx = is_array($assessment)
        ? vrm_assessment_load_context($db, $assessment)
        : vrm_assessment_load_context($db, (int)$assessment);

    if ($ctx === null) {
        vrm_rbac_deny_json('Assessment not found');
    }

    $ok = false;
    switch ($capability) {
        case 'access':
            $ok = rbac_can_access_vrm_assessment($user_id, $ctx);
            break;
        case 'view':
            $ok = rbac_can_view_vrm_assessment($user_id, $ctx);
            break;
        case 'edit':
            $ok = rbac_can_edit_vrm_assessment($user_id, $ctx);
            break;
        case 'submit':
            $ok = rbac_can_submit_vrm_assessment($user_id, $ctx);
            break;
        case 'assign_team_leader':
            $ok = rbac_can_assign_vrm_team_leader($user_id, $ctx);
            break;
        case 'assign_reviewer':
            $ok = rbac_can_assign_vrm_reviewer($user_id, $ctx);
            break;
        case 'review':
            $ok = rbac_can_review_vrm_assessment($user_id, $ctx);
            break;
        case 'submit_review':
            $ok = rbac_can_submit_vrm_assessment_review($user_id, $ctx);
            break;
        case 'create':
            $ok = rbac_can_create_vrm_assessment($user_id);
            break;
        default:
            $ok = false;
    }

    if (!$ok) {
        $entity_id = (int)($ctx['id'] ?? 0);
        if (function_exists('vrm_log_unauthorized_access')) {
            require_once(realpath(__DIR__ . '/vrm_api_security.php'));
            vrm_log_unauthorized_access('vrm_require_assessment_' . $capability, $entity_id, [
                'entity_type' => 'vrm_assessment',
                'capability' => $capability,
            ]);
        }
        vrm_rbac_deny_json('You do not have permission for this VRM action.');
    }

    return $ctx;
}
