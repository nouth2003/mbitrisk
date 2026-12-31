<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

require_once(realpath(__DIR__ . '/permissions.php'));
require_once(realpath(__DIR__ . '/rbac_scope.php'));
require_once(realpath(__DIR__ . '/sidebar_visibility.php'));
require_once(realpath(__DIR__ . '/rbac_unified_store.php'));

/**
 * Actor may manage rbac_assignments (create/delete/list).
 */
function rbac_api_actor_can_manage_assignments(int $actor_id): bool
{
    if ($actor_id <= 0) {
        return false;
    }

    if (rbac_sidebar_is_system_admin($actor_id)) {
        return true;
    }

    $assignments = get_user_assignments($actor_id);
    foreach ($assignments as $a) {
        if (($a['role'] ?? '') === 'GLOBAL_ADMIN' && ($a['scope_type'] ?? '') === 'GLOBAL') {
            return true;
        }
    }

    return false;
}

/**
 * @return never
 */
function rbac_api_require_manage_assignments(int $actor_id): void
{
    if (rbac_api_actor_can_manage_assignments($actor_id)) {
        return;
    }

    if (function_exists('write_log')) {
        write_log($actor_id + 1000, $actor_id, 'RBAC assignment API denied for user ' . $actor_id, 'user');
    }

    http_response_code(403);
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode([
        'success' => false,
        'error' => 'Forbidden',
        'message' => 'Admin or GLOBAL_ADMIN role required to manage RBAC assignments',
    ]);
    exit;
}

/**
 * GLOBAL_ADMIN rows may only be granted by system admin or existing GLOBAL_ADMIN.
 */
function rbac_api_actor_can_grant_role_scope(int $actor_id, string $role, string $scope_type, ?int $center_id, ?int $team_id): bool
{
    if (!rbac_api_actor_can_manage_assignments($actor_id)) {
        return false;
    }

    if (rbac_sidebar_is_system_admin($actor_id)) {
        return true;
    }

    if ($role === 'GLOBAL_ADMIN' || $scope_type === 'GLOBAL') {
        return false;
    }

    $assignments = get_user_assignments($actor_id);
    foreach ($assignments as $a) {
        if (($a['role'] ?? '') === 'GLOBAL_ADMIN' && ($a['scope_type'] ?? '') === 'GLOBAL') {
            return true;
        }
        if (($a['role'] ?? '') === 'CENTER_DIRECTOR' && ($a['scope_type'] ?? '') === 'CENTER'
            && $scope_type === 'CENTER' && (int) ($a['center_id'] ?? 0) === (int) $center_id) {
            return true;
        }
        if (($a['role'] ?? '') === 'CENTER_DIRECTOR' && ($a['scope_type'] ?? '') === 'CENTER'
            && $scope_type === 'TEAM' && $team_id > 0) {
            $db = db_open();
            $stmt = $db->prepare('SELECT center_id FROM team WHERE `value` = :tid LIMIT 1');
            $stmt->execute([':tid' => $team_id]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            db_close($db);
            if ($row && (int) ($row['center_id'] ?? 0) === (int) ($a['center_id'] ?? 0)) {
                return true;
            }
        }
        if (rbac_scope_is_team_lead_assignment($a)
            && $scope_type === 'TEAM' && (int) ($a['team_id'] ?? 0) === (int) $team_id) {
            return true;
        }
    }

    return false;
}

/**
 * Whether the actor may assign a scope role (TEAM_LEAD, CENTER_DIRECTOR, etc.).
 * Wraps rbac_api_actor_can_grant_role_scope with debug logging.
 */
function rbac_can_assign_role(
    int $actor_id,
    string $role,
    string $scope_type,
    ?int $center_id = null,
    ?int $team_id = null
): bool {
    if (function_exists('rbac_unified_resolve_role_slug')) {
        $role = rbac_unified_resolve_role_slug($role);
    }

    $role_id = function_exists('rbac_store_resolve_role_id_by_slug')
        ? rbac_store_resolve_role_id_by_slug($role)
        : null;
    if ($role_id === null) {
        error_log(sprintf(
            '[RBAC] can_assign_role DENY actor=%d role=%s — role not in catalog',
            $actor_id,
            $role
        ));

        return false;
    }

    $allowed = rbac_api_actor_can_grant_role_scope($actor_id, $role, $scope_type, $center_id, $team_id);
    error_log(sprintf(
        '[RBAC] can_assign_role actor=%d role=%s scope=%s center=%s team=%s => %s',
        $actor_id,
        $role,
        $scope_type,
        $center_id === null ? '-' : (string) $center_id,
        $team_id === null ? '-' : (string) $team_id,
        $allowed ? 'allow' : 'deny'
    ));

    return $allowed;
}

/**
 * Filter assignment list for non–system-admin GLOBAL_ADMIN actors (future center-scoped UI).
 *
 * @param array<int, array<string, mixed>> $rows
 * @return array<int, array<string, mixed>>
 */
function rbac_api_filter_assignments_for_actor(int $actor_id, array $rows): array
{
    if (rbac_sidebar_is_system_admin($actor_id)) {
        return $rows;
    }

    return $rows;
}

/**
 * System admin API gate (legacy user.admin or GLOBAL_ADMIN RBAC).
 *
 * @return never
 */
function rbac_api_require_system_admin(int $actor_id): void
{
    if (rbac_sidebar_is_system_admin($actor_id)) {
        return;
    }

    if (function_exists('write_log')) {
        write_log($actor_id + 1000, $actor_id, 'API denied: system admin required for user ' . $actor_id, 'user');
    }

    http_response_code(403);
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode([
        'success' => false,
        'error' => 'Forbidden',
        'message' => 'System administrator access required',
    ]);
    exit;
}
