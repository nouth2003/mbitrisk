<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * RBAC User Scope Functions
 * 
 * This file contains functions for managing user scope in the RBAC system.
 * Scope types: GLOBAL, CENTER, TEAM
 */

/**
 * Get user scope information
 * Returns the highest priority scope for the user (GLOBAL > CENTER > TEAM)
 * 
 * @param int $user_id The user ID
 * @return array|false Returns scope info array or false if no scope found
 *                    Array contains: scope_type, center_id, team_id, role
 */
function get_user_scope($user_id) {
    global $escaper;

    if (!is_numeric($user_id) || $user_id <= 0) {
        return false;
    }

    try {
        $db = db_open();
        $order = "
            ORDER BY
                CASE scope_type
                    WHEN 'GLOBAL' THEN 1
                    WHEN 'CENTER' THEN 2
                    WHEN 'TEAM' THEN 3
                    ELSE 4
                END,
                id ASC
            LIMIT 1
        ";

        require_once realpath(__DIR__ . '/rbac_unified.php');
        if (rbac_unified_table_exists('role_scopes')) {
            $query = "
                SELECT rs.scope_type, rs.center_id, rs.team_id, r.slug AS role
                FROM role_scopes rs
                INNER JOIN roles r ON r.id = rs.role_id
                WHERE rs.user_id = ?
                {$order}
            ";
        } else {
            $query = "
                SELECT scope_type, center_id, team_id, role
                FROM rbac_assignments
                WHERE user_id = ?
                {$order}
            ";
        }

        $stmt = $db->prepare($query);
        $stmt->execute([$user_id]);
        $result = $stmt->fetch(PDO::FETCH_ASSOC);
        db_close($db);

        if ($result) {
            return [
                'scope_type' => $result['scope_type'],
                'center_id' => $result['center_id'],
                'team_id' => $result['team_id'],
                'role' => $result['role']
            ];
        }

        return false;

    } catch (Exception $e) {
        error_log("Error getting user scope: " . $e->getMessage());
        return false;
    }
}

/**
 * Validate scope data
 * 
 * @param string $scope_type The scope type (GLOBAL, CENTER, TEAM)
 * @param int|null $center_id The center ID (required for CENTER scope)
 * @param int|null $team_id The team ID (required for TEAM scope)
 * @return array Returns ['valid' => bool, 'error' => string|null]
 */
function validate_scope_data($scope_type, $center_id, $team_id) {
    $valid_types = ['GLOBAL', 'CENTER', 'TEAM'];
    
    if (!in_array($scope_type, $valid_types)) {
        return ['valid' => false, 'error' => 'Invalid scope type. Must be GLOBAL, CENTER, or TEAM.'];
    }
    
    switch ($scope_type) {
        case 'GLOBAL':
            if ($center_id !== null || $team_id !== null) {
                return ['valid' => false, 'error' => 'GLOBAL scope must have center_id and team_id as NULL.'];
            }
            break;
            
        case 'CENTER':
            if ($center_id === null || !is_numeric($center_id) || $center_id <= 0) {
                return ['valid' => false, 'error' => 'CENTER scope requires a valid center_id.'];
            }
            if ($team_id !== null) {
                return ['valid' => false, 'error' => 'CENTER scope must have team_id as NULL.'];
            }
            break;
            
        case 'TEAM':
            if ($team_id === null || !is_numeric($team_id) || $team_id <= 0) {
                return ['valid' => false, 'error' => 'TEAM scope requires a valid team_id.'];
            }
            if ($center_id !== null) {
                return ['valid' => false, 'error' => 'TEAM scope must have center_id as NULL.'];
            }
            break;
    }
    
    return ['valid' => true, 'error' => null];
}

/**
 * Set user scope (deprecated - use set_user_assignment instead)
 * This function is kept for backward compatibility
 * 
 * @param int $user_id The user ID
 * @param string $scope_type The scope type (GLOBAL, CENTER, TEAM)
 * @param int|null $center_id The center ID
 * @param int|null $team_id The team ID
 * @param int|null $assigned_by User ID who is assigning the scope
 * @return array Returns ['success' => bool, 'error' => string|null]
 */
function set_user_scope($user_id, $scope_type, $center_id, $team_id, $assigned_by = null) {
    // Validate scope data
    $validation = validate_scope_data($scope_type, $center_id, $team_id);
    if (!$validation['valid']) {
        return ['success' => false, 'error' => $validation['error']];
    }

    if (!is_numeric($user_id) || $user_id <= 0) {
        return ['success' => false, 'error' => 'Invalid user ID'];
    }

    $role = 'COORDINATOR';
    switch ($scope_type) {
        case 'GLOBAL':
            $role = 'GLOBAL_ADMIN';
            break;
        case 'CENTER':
            $role = 'CENTER_DIRECTOR';
            break;
        case 'TEAM':
            $role = 'TEAM_LEAD';
            break;
    }

    require_once realpath(__DIR__ . '/rbac_unified_store.php');

    try {
        if (rbac_store_role_scopes_enabled()) {
            $db = db_open();
            $db->prepare('DELETE FROM role_scopes WHERE user_id = ?')->execute([$user_id]);
            db_close($db);

            return rbac_store_save_scope($user_id, $role, $scope_type, $center_id, $team_id, $assigned_by);
        }

        $db = db_open();
        $stmt = $db->prepare('DELETE FROM rbac_assignments WHERE user_id = ?');
        $stmt->execute([$user_id]);
        $stmt = $db->prepare(
            'INSERT INTO rbac_assignments (user_id, role, scope_type, center_id, team_id, created_by)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([$user_id, $role, $scope_type, $center_id, $team_id, $assigned_by]);
        db_close($db);

        return ['success' => true, 'error' => null];
    } catch (Exception $e) {
        error_log("Error setting user scope: " . $e->getMessage());
        return ['success' => false, 'error' => 'Database error: ' . $e->getMessage()];
    }
}

/**
 * Set user assignment (new function for multi-assignment support)
 * 
 * @param int $user_id The user ID
 * @param string $role The role (GLOBAL_ADMIN, CENTER_DIRECTOR, TEAM_LEAD, RISK_COORDINATOR)
 * @param string $scope_type The scope type (GLOBAL, CENTER, TEAM)
 * @param int|null $center_id The center ID
 * @param int|null $team_id The team ID
 * @param int|null $assigned_by User ID who is assigning the scope
 * @return array Returns ['success' => bool, 'error' => string|null]
 */
function set_user_assignment($user_id, $role, $scope_type, $center_id, $team_id, $assigned_by = null) {
    // Validate scope data
    $validation = validate_scope_data($scope_type, $center_id, $team_id);
    if (!$validation['valid']) {
        return ['success' => false, 'error' => $validation['error']];
    }

    if (!is_numeric($user_id) || $user_id <= 0) {
        return ['success' => false, 'error' => 'Invalid user ID'];
    }

    require_once realpath(__DIR__ . '/rbac_unified_store.php');

    $result = rbac_store_save_scope($user_id, $role, $scope_type, $center_id, $team_id, $assigned_by);
    if ($result['success'] && function_exists('log_rbac_action')) {
        require_once realpath(__DIR__ . '/middleware.php');
        log_rbac_action($assigned_by, 'role_add', 'success', [
            'target_user_id' => $user_id,
            'role' => $role,
            'scope_type' => $scope_type,
            'center_id' => $center_id,
            'team_id' => $team_id,
        ]);
    }

    return [
        'success' => $result['success'],
        'error' => $result['error'],
    ];
}

/**
 * Assignment is Team Lead (TEAM scope); accepts legacy DEPARTMENT_HEAD slug.
 */
function rbac_scope_is_team_lead_assignment(array $assignment): bool
{
    if (($assignment['scope_type'] ?? '') !== 'TEAM') {
        return false;
    }
    if (!function_exists('rbac_unified_role_slug_variants')) {
        require_once realpath(__DIR__ . '/rbac_unified.php');
    }

    return in_array(
        (string) ($assignment['role'] ?? ''),
        rbac_unified_role_slug_variants('TEAM_LEAD'),
        true
    );
}

/**
 * Assignment is Risk Coordinator (TEAM scope); accepts legacy COORDINATOR slug.
 */
function rbac_scope_is_coordinator_assignment(array $assignment): bool
{
    if (($assignment['scope_type'] ?? '') !== 'TEAM') {
        return false;
    }
    if (!function_exists('rbac_unified_role_slug_variants')) {
        require_once realpath(__DIR__ . '/rbac_unified.php');
    }

    return in_array(
        (string) ($assignment['role'] ?? ''),
        rbac_unified_role_slug_variants('RISK_COORDINATOR'),
        true
    );
}

/**
 * Team-scoped operational roles (coordinator or team lead).
 */
function rbac_scope_is_team_operational_assignment(array $assignment): bool
{
    return rbac_scope_is_team_lead_assignment($assignment)
        || rbac_scope_is_coordinator_assignment($assignment);
}

/**
 * SQL IN list for team-lead role slugs (use with roles.slug).
 */
function rbac_scope_team_lead_slug_sql_in(): string
{
    if (!function_exists('rbac_unified_role_slug_variants')) {
        require_once realpath(__DIR__ . '/rbac_unified.php');
    }
    $slugs = rbac_unified_role_slug_variants('TEAM_LEAD');
    $quoted = array_map(static fn ($s) => "'" . str_replace("'", "''", $s) . "'", $slugs);

    return implode(', ', $quoted);
}

/**
 * Risk Supervisor — read-only global/center oversight (no approve / no admin).
 */
function rbac_user_is_risk_supervisor(int $user_id): bool
{
    return rbac_user_has_role_slug($user_id, 'RISK_SUPERVISOR');
}

/**
 * Read-only risk/reporting personas (supervisor, legacy viewer, auditor).
 */
function rbac_user_is_risk_read_only_observer(int $user_id): bool
{
    return rbac_user_is_risk_supervisor($user_id)
        || rbac_user_has_role_slug($user_id, 'RISK_MGMT_VIEWER')
        || rbac_user_has_role_slug($user_id, 'AUDITOR');
}

/**
 * Dashboard / reporting module access (supervisor, center director, viewer, admin).
 */
function rbac_user_can_access_reporting_dashboard(int $user_id): bool
{
    if ($user_id <= 0) {
        return false;
    }

    require_once realpath(__DIR__ . '/rbac_unified.php');

    if (rbac_unified_is_system_admin($user_id)) {
        return true;
    }

    if (rbac_user_is_risk_supervisor($user_id)) {
        return rbac_can($user_id, 'reporting.view')
            || rbac_can($user_id, 'risk.dashboard')
            || rbac_can($user_id, 'risk_reporting');
    }

    if (rbac_user_has_role_slug($user_id, 'CENTER_DIRECTOR')) {
        return rbac_can($user_id, 'riskmanagement') || rbac_can($user_id, 'risk_reporting');
    }

    if (function_exists('is_risk_mgmt_viewer_role') && is_risk_mgmt_viewer_role($user_id)) {
        return true;
    }

    return rbac_can($user_id, 'riskmanagement');
}

/**
 * Monitor review cycles (view status) without approve/create.
 */
function rbac_user_can_monitor_review_cycles(int $user_id): bool
{
    if ($user_id <= 0) {
        return false;
    }

    require_once realpath(__DIR__ . '/rbac_unified.php');

    if (rbac_unified_is_system_admin($user_id)) {
        return true;
    }

    if (rbac_user_is_risk_supervisor($user_id)) {
        return rbac_can($user_id, 'review_cycle.monitor')
            || rbac_can($user_id, 'review_cycle.view')
            || rbac_can($user_id, 'review_cycle_view');
    }

    return rbac_can($user_id, 'review_cycle_create')
        || rbac_can($user_id, 'review_cycle_approve')
        || rbac_can($user_id, 'manage_review_cycle');
}

/**
 * Check if user has a role slug (from role_scopes).
 */
function rbac_user_has_role_slug(int $user_id, string $role_slug): bool
{
    if (!function_exists('rbac_unified_role_slug_variants')) {
        require_once realpath(__DIR__ . '/rbac_unified.php');
    }
    $variants = rbac_unified_role_slug_variants($role_slug);

    foreach (get_user_assignments($user_id) as $a) {
        if (in_array((string) ($a['role'] ?? ''), $variants, true)) {
            return true;
        }
    }

    return false;
}

/**
 * Highest-priority scope row for a user (GLOBAL > CENTER > TEAM).
 *
 * @return array<string, mixed>|null
 */
function rbac_get_primary_assignment(int $user_id): ?array
{
    $assignments = get_user_assignments($user_id);
    if ($assignments === []) {
        return null;
    }

    $priority = ['GLOBAL' => 1, 'CENTER' => 2, 'TEAM' => 3];
    usort($assignments, static function ($a, $b) use ($priority) {
        $pa = $priority[$a['scope_type'] ?? ''] ?? 9;
        $pb = $priority[$b['scope_type'] ?? ''] ?? 9;

        return $pa <=> $pb;
    });

    return $assignments[0];
}

/**
 * Get all user assignments
 * 
 * @param int $user_id The user ID
 * @return array Returns array of assignments
 */
function get_user_assignments($user_id) {
    if (!is_numeric($user_id) || $user_id <= 0) {
        return [];
    }

    try {
        $db = db_open();
        require_once realpath(__DIR__ . '/rbac_unified.php');
        if (rbac_unified_table_exists('role_scopes')) {
            $query = "
                SELECT rs.id, r.slug AS role, rs.scope_type, rs.center_id, rs.team_id, rs.created_at
                FROM role_scopes rs
                INNER JOIN roles r ON r.id = rs.role_id
                WHERE rs.user_id = ?
                ORDER BY r.slug, rs.scope_type ASC
            ";
        } else {
            $query = "
                SELECT id, role, scope_type, center_id, team_id, created_at
                FROM rbac_assignments
                WHERE user_id = ?
                ORDER BY role, scope_type ASC
            ";
        }
        $stmt = $db->prepare($query);
        $stmt->execute([$user_id]);
        $result = $stmt->fetchAll(PDO::FETCH_ASSOC);
        db_close($db);

        if (function_exists('rbac_unified_normalize_assignments_list')) {
            return rbac_unified_normalize_assignments_list($result);
        }

        return $result;

    } catch (Exception $e) {
        error_log("Error getting user assignments: " . $e->getMessage());
        return [];
    }
}

/**
 * Delete user assignment
 * 
 * @param int $assignment_id The assignment ID
 * @return array Returns ['success' => bool, 'error' => string|null]
 */
function delete_user_assignment($assignment_id) {
    if (!is_numeric($assignment_id) || $assignment_id <= 0) {
        return ['success' => false, 'error' => 'Invalid assignment ID'];
    }

    require_once realpath(__DIR__ . '/rbac_unified_store.php');

    if (rbac_store_role_scopes_enabled()) {
        $result = rbac_store_delete_scope((int) $assignment_id);

        return ['success' => $result['success'], 'error' => $result['error']];
    }

    try {
        $db = db_open();
        $stmt = $db->prepare('DELETE FROM rbac_assignments WHERE id = ?');
        $stmt->execute([$assignment_id]);
        db_close($db);

        return ['success' => true, 'error' => null];
    } catch (Exception $e) {
        error_log('Error deleting user assignment: ' . $e->getMessage());

        return ['success' => false, 'error' => 'Database error: ' . $e->getMessage()];
    }
}

/**
 * Build SQL condition for user scope
 * Supports multi-assignment by building OR condition for all user's assignments
 * 
 * @param int $user_id The user ID
 * @return array Returns ['condition' => string, 'params' => array]
 *              GLOBAL: condition = "1=1", params = []
 *              CENTER: condition = "center_id IN (?)", params = [center_ids]
 *              TEAM: condition = "team_id IN (?)", params = [team_ids]
 *              Mixed: condition = "center_id IN (?) OR team_id IN (?)", params = [center_ids, team_ids]
 *              No scope: returns backward compatibility condition
 */
function build_scope_condition($user_id) {
    if (!function_exists('get_risk_scope_query_fragment')) {
        require_once(realpath(__DIR__ . '/permissions.php'));
    }

    return get_risk_scope_query_fragment((int) $user_id, 'r', false);
}

/**
 * Build legacy scope condition for backward compatibility
 * Uses old team logic when user has no RBAC scope
 *
 * @param int $user_id The user ID
 * @return array Returns ['condition' => string, 'params' => array]
 */
function build_legacy_scope_condition($user_id) {
    // Deprecated: deny-by-default when no rbac_assignments (no legacy team-wide leak).
    return ['condition' => '0=1', 'params' => []];
}

/**
 * Get all centers for dropdown
 *
 * @return array Returns array of centers with id and name
 */
function get_centers_for_dropdown() {
    try {
        $db = db_open();
        $query = "
            SELECT id, name
            FROM centers
            ORDER BY name ASC
        ";
        $stmt = $db->prepare($query);
        $stmt->execute();
        $result = $stmt->fetchAll(PDO::FETCH_ASSOC);
        db_close($db);

        $centers = [];
        foreach ($result as $row) {
            $centers[] = [
                'id' => $row['id'],
                'name' => $row['name']
            ];
        }

        return $centers;

    } catch (Exception $e) {
        error_log("Error getting centers: " . $e->getMessage());
        return [];
    }
}

/**
 * Get all teams for dropdown
 *
 * @return array Returns array of teams with id and name
 */
function get_teams_for_dropdown() {
    try {
        $db = db_open();
        $query = "
            SELECT value AS id, name
            FROM team
            ORDER BY name ASC
        ";
        $stmt = $db->prepare($query);
        $stmt->execute();
        $result = $stmt->fetchAll(PDO::FETCH_ASSOC);
        db_close($db);

        $teams = [];
        foreach ($result as $row) {
            $teams[] = [
                'id' => $row['id'],
                'name' => $row['name']
            ];
        }

        return $teams;

    } catch (Exception $e) {
        error_log("Error getting teams: " . $e->getMessage());
        return [];
    }
}

// =============================================================================
// Centralized scope resolver (policy layer) — GLOBAL | TEAM | OWNED | DENY
// =============================================================================

require_once realpath(__DIR__ . '/rbac_core.php');

/**
 * Effective scope level for list/module checks.
 *
 * @param string $action view|edit|create|delete
 */
function rbac_scope_effective_level(int $user_id, string $action = 'view'): string
{
    if ($user_id <= 0) {
        return 'DENY';
    }

    if (function_exists('rbac_unified_is_system_admin') && rbac_unified_is_system_admin($user_id)) {
        return 'GLOBAL';
    }

    $roles = rbac_get_roles($user_id);
    if ($roles === []) {
        return 'DENY';
    }

    $action = strtolower($action);
    if ($action === 'edit' || $action === 'delete') {
        if (rbac_user_has_any_role($user_id, ['RISK_OWNER'])) {
            return 'OWNED';
        }
        if (rbac_user_has_any_role($user_id, ['TEAM_LEAD', 'DEPARTMENT_HEAD', 'RISK_COORDINATOR'])) {
            return 'TEAM';
        }
        if (rbac_user_has_any_role($user_id, ['GLOBAL_ADMIN', 'SYSTEM_ADMIN', 'ADMIN', 'RISK_MANAGER'])) {
            return 'GLOBAL';
        }

        return 'DENY';
    }

    if (rbac_scope_user_may_view_all($user_id)) {
        return 'GLOBAL';
    }

    if (rbac_user_has_any_role($user_id, ['RISK_OWNER', 'RISK_COORDINATOR', 'TEAM_LEAD', 'DEPARTMENT_HEAD', 'RISK_ANALYST'])) {
        return 'TEAM';
    }

    if (rbac_user_has_any_role($user_id, ['CENTER_DIRECTOR'])) {
        return 'CENTER';
    }

    return 'DENY';
}

/**
 * view_all_risks is honored only for whitelisted roles — never bare permission on RISK_OWNER.
 */
function rbac_scope_user_may_view_all(int $user_id): bool
{
    if ($user_id <= 0 || !rbac_core_can($user_id, 'view_all_risks')) {
        return false;
    }

    if (rbac_user_has_any_role($user_id, rbac_core_view_all_whitelist_roles())) {
        return true;
    }

    if (function_exists('rbac_unified_is_system_admin') && rbac_unified_is_system_admin($user_id)) {
        return true;
    }

    return false;
}

/**
 * Resource-level scope check (deny-by-default).
 *
 * @param array<string, mixed> $resource
 */
function rbac_scope_resource_allowed(int $user_id, string $action, array $resource): bool
{
    if ($user_id <= 0) {
        return false;
    }

    if (function_exists('rbac_unified_is_system_admin') && rbac_unified_is_system_admin($user_id)) {
        return true;
    }

    $owner = isset($resource['owner']) ? (int) $resource['owner'] : 0;
    $teamId = isset($resource['team_id']) ? (int) $resource['team_id'] : 0;
    $centerId = isset($resource['center_id']) ? (int) $resource['center_id'] : 0;
    $submittedBy = isset($resource['submitted_by']) ? (int) $resource['submitted_by'] : 0;
    $action = strtolower($action);

    if ($action === 'edit' || $action === 'delete') {
        if (rbac_user_has_any_role($user_id, ['RISK_OWNER'])) {
            return $owner === $user_id;
        }
        foreach (get_user_assignments($user_id) as $a) {
            if (rbac_scope_is_team_lead_assignment($a) && (int) ($a['team_id'] ?? 0) === $teamId && $teamId > 0) {
                return true;
            }
            if (rbac_scope_is_coordinator_assignment($a) && (int) ($a['team_id'] ?? 0) === $teamId && $teamId > 0) {
                return true;
            }
        }
        if (rbac_scope_user_may_view_all($user_id)) {
            return true;
        }

        return $owner === $user_id;
    }

    if ($owner === $user_id || ($submittedBy > 0 && $submittedBy === $user_id)) {
        return true;
    }

    if (rbac_scope_user_may_view_all($user_id)) {
        return true;
    }

    foreach (get_user_assignments($user_id) as $assignment) {
        if (($assignment['scope_type'] ?? '') === 'GLOBAL') {
            return true;
        }
        if (($assignment['scope_type'] ?? '') === 'CENTER' && $centerId > 0
            && (int) ($assignment['center_id'] ?? 0) === $centerId) {
            return true;
        }
        if (($assignment['scope_type'] ?? '') === 'TEAM' && $teamId > 0
            && (int) ($assignment['team_id'] ?? 0) === $teamId) {
            return true;
        }
        if ($assignment['role'] === 'CENTER_DIRECTOR' && $centerId > 0
            && (int) ($assignment['center_id'] ?? 0) === $centerId) {
            return true;
        }
        if (rbac_scope_is_team_operational_assignment($assignment) && $teamId > 0
            && (int) ($assignment['team_id'] ?? 0) === $teamId) {
            return true;
        }
    }

    return false;
}

/**
 * Build SQL fragment for risk list queries (alias: risks.*).
 */
function rbac_scope_build_risk_sql_filter(int $user_id, string $action = 'view'): string
{
    $user_id = (int) $user_id;
    if ($user_id <= 0) {
        return '0=1';
    }

    if (function_exists('rbac_unified_is_system_admin') && rbac_unified_is_system_admin($user_id)) {
        return '1=1';
    }

    if ($action === 'view' && rbac_scope_user_may_view_all($user_id)) {
        return '1=1';
    }

    $parts = [];
    $teamIds = [];
    $centerIds = [];

    foreach (get_user_assignments($user_id) as $assignment) {
        if (($assignment['scope_type'] ?? '') === 'GLOBAL') {
            if (rbac_scope_user_may_view_all($user_id)) {
                return '1=1';
            }
        }
        if ($assignment['scope_type'] === 'CENTER' && !empty($assignment['center_id'])) {
            $centerIds[] = (int) $assignment['center_id'];
        }
        if ($assignment['scope_type'] === 'TEAM' && !empty($assignment['team_id'])) {
            $teamIds[] = (int) $assignment['team_id'];
        }
    }

    $teamIds = array_values(array_unique(array_filter($teamIds)));
    $centerIds = array_values(array_unique(array_filter($centerIds)));

    if (!empty($teamIds)) {
        $parts[] = '(risks.team_id IN (' . implode(',', $teamIds) . '))';
    }
    if (!empty($centerIds)) {
        $parts[] = '(risks.center_id IN (' . implode(',', $centerIds) . '))';
    }

    if (rbac_user_has_any_role($user_id, ['RISK_OWNER']) || $action === 'edit') {
        $parts[] = '(risks.owner = ' . $user_id . ')';
    } else {
        $parts[] = '(risks.owner = ' . $user_id . ')';
        $parts[] = '(risks.submitted_by = ' . $user_id . ')';
    }

    if (empty($parts)) {
        return '0=1';
    }

    return '(' . implode(' OR ', $parts) . ')';
}
