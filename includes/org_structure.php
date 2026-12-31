<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * Organizational structure data layer.
 *
 * Canonical source: teams, user, role_scopes (managed via admin/access_control_management.php).
 * Approval rules must not duplicate this data — read through these helpers only.
 */

/**
 * Team lead user ids from RBAC role_scopes (supports multiple co-leaders).
 *
 * @return int[]
 */
function org_structure_team_leader_user_ids_from_rbac(int $team_id): array
{
    if ($team_id <= 0 || !function_exists('table_exists') || !table_exists('role_scopes') || !table_exists('roles')) {
        return [];
    }

    if (!function_exists('rbac_scope_team_lead_slug_sql_in')) {
        require_once realpath(__DIR__ . '/rbac_scope.php');
    }
    $team_lead_slugs = rbac_scope_team_lead_slug_sql_in();

    $db = db_open();
    $stmt = $db->prepare("
        SELECT DISTINCT rs.user_id
        FROM role_scopes rs
        INNER JOIN roles r ON r.id = rs.role_id
        INNER JOIN user u ON u.value = rs.user_id AND u.enabled = 1
        WHERE rs.team_id = :team_id
          AND rs.scope_type = 'TEAM'
          AND r.slug IN ({$team_lead_slugs})
        ORDER BY rs.id ASC
    ");
    $stmt->bindParam(':team_id', $team_id, PDO::PARAM_INT);
    $stmt->execute();
    $user_ids = array_values(array_unique(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: [])));
    db_close($db);

    return $user_ids;
}

/**
 * Legacy team.team_leader_user_id when RBAC has no TEAM_LEAD holder.
 */
function org_structure_team_leader_user_ids_from_team_column(int $team_id): array
{
    if ($team_id <= 0
        || !function_exists('field_exists_in_table')
        || !field_exists_in_table('team_leader_user_id', 'team')) {
        return [];
    }

    $db = db_open();
    $stmt = $db->prepare(
        'SELECT team_leader_user_id FROM team WHERE value = :team_id AND team_leader_user_id IS NOT NULL LIMIT 1'
    );
    $stmt->bindParam(':team_id', $team_id, PDO::PARAM_INT);
    $stmt->execute();
    $leader_id = (int)($stmt->fetchColumn() ?: 0);
    db_close($db);

    return $leader_id > 0 ? [$leader_id] : [];
}

/**
 * All team leader user ids for a team (RBAC first, legacy column fallback).
 *
 * @return int[]
 */
function org_structure_team_leader_user_ids(int $team_id): array
{
    if ($team_id <= 0) {
        return [];
    }

    static $cache = [];
    if (isset($cache[$team_id])) {
        return $cache[$team_id];
    }

    $user_ids = org_structure_team_leader_user_ids_from_rbac($team_id);
    if (empty($user_ids)) {
        $user_ids = org_structure_team_leader_user_ids_from_team_column($team_id);
    }

    $cache[$team_id] = array_values(array_unique(array_filter($user_ids)));

    return $cache[$team_id];
}

/**
 * Primary team leader (first configured TEAM_LEAD scope holder).
 */
function org_structure_team_leader_user_id(int $team_id): int
{
    $leaders = org_structure_team_leader_user_ids($team_id);

    return $leaders[0] ?? 0;
}

/**
 * Whether a user is TEAM_LEAD for the given team.
 */
function org_structure_user_is_team_leader(int $user_id, int $team_id): bool
{
    if ($user_id <= 0 || $team_id <= 0) {
        return false;
    }

    return in_array($user_id, org_structure_team_leader_user_ids($team_id), true);
}

/**
 * Center id for a team (centers / team tables).
 */
function org_structure_team_center_id(int $team_id): int
{
    if ($team_id <= 0) {
        return 0;
    }

    if (function_exists('get_center_id_for_team')) {
        return (int)get_center_id_for_team($team_id);
    }

    $db = db_open();
    $stmt = $db->prepare('SELECT center_id FROM team WHERE value = :team_id LIMIT 1');
    $stmt->bindParam(':team_id', $team_id, PDO::PARAM_INT);
    $stmt->execute();
    $center_id = (int)($stmt->fetchColumn() ?: 0);
    db_close($db);

    return $center_id;
}

/**
 * CENTER_DIRECTOR user id from role_scopes.
 */
function org_structure_center_director_user_id(int $center_id): int
{
    if ($center_id <= 0) {
        return 0;
    }

    if (function_exists('get_center_director_user_id')) {
        require_once realpath(__DIR__ . '/review_cycles.php');

        return (int)get_center_director_user_id($center_id);
    }

    if (!function_exists('table_exists') || !table_exists('role_scopes') || !table_exists('roles')) {
        return 0;
    }

    $db = db_open();
    $stmt = $db->prepare("
        SELECT rs.user_id
        FROM role_scopes rs
        INNER JOIN roles r ON r.id = rs.role_id
        INNER JOIN user u ON u.value = rs.user_id AND u.enabled = 1
        WHERE rs.center_id = :center_id
          AND rs.scope_type = 'CENTER'
          AND rs.team_id IS NULL
          AND r.slug = 'CENTER_DIRECTOR'
        ORDER BY rs.id ASC
        LIMIT 1
    ");
    $stmt->bindParam(':center_id', $center_id, PDO::PARAM_INT);
    $stmt->execute();
    $user_id = (int)($stmt->fetchColumn() ?: 0);
    db_close($db);

    return $user_id;
}

/**
 * User's primary team (user.team, else first risk_to_team / role_scopes TEAM membership).
 */
function org_structure_user_primary_team_id(int $user_id): int
{
    if ($user_id <= 0) {
        return 0;
    }

    $db = db_open();
    $stmt = $db->prepare('SELECT team FROM user WHERE value = :user_id LIMIT 1');
    $stmt->bindParam(':user_id', $user_id, PDO::PARAM_INT);
    $stmt->execute();
    $team_id = (int)($stmt->fetchColumn() ?: 0);
    db_close($db);

    if ($team_id > 0) {
        return $team_id;
    }

    if (function_exists('table_exists') && table_exists('role_scopes')) {
        $db = db_open();
        $stmt = $db->prepare("
            SELECT rs.team_id
            FROM role_scopes rs
            WHERE rs.user_id = :user_id
              AND rs.scope_type = 'TEAM'
              AND rs.team_id IS NOT NULL AND rs.team_id > 0
            ORDER BY rs.id ASC
            LIMIT 1
        ");
        $stmt->bindParam(':user_id', $user_id, PDO::PARAM_INT);
        $stmt->execute();
        $team_id = (int)($stmt->fetchColumn() ?: 0);
        db_close($db);
    }

    return $team_id;
}

/**
 * Teams where user holds TEAM_LEAD scope.
 *
 * @return int[]
 */
function org_structure_user_team_lead_team_ids(int $user_id): array
{
    if ($user_id <= 0) {
        return [];
    }

    if (function_exists('get_user_team_lead_team_ids')) {
        require_once realpath(__DIR__ . '/review_cycles.php');

        return array_values(array_map('intval', get_user_team_lead_team_ids($user_id)));
    }

    if (!function_exists('table_exists') || !table_exists('role_scopes') || !table_exists('roles')) {
        return [];
    }

    if (!function_exists('rbac_scope_team_lead_slug_sql_in')) {
        require_once realpath(__DIR__ . '/rbac_scope.php');
    }
    $team_lead_slugs = rbac_scope_team_lead_slug_sql_in();

    $db = db_open();
    $stmt = $db->prepare("
        SELECT DISTINCT rs.team_id
        FROM role_scopes rs
        INNER JOIN roles r ON r.id = rs.role_id
        WHERE rs.user_id = :user_id
          AND rs.scope_type = 'TEAM'
          AND r.slug IN ({$team_lead_slugs})
          AND rs.team_id IS NOT NULL
    ");
    $stmt->bindParam(':user_id', $user_id, PDO::PARAM_INT);
    $stmt->execute();
    $team_ids = array_values(array_unique(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: [])));
    db_close($db);

    return $team_ids;
}

/**
 * Manager for escalation: team lead for members; center director for team leads.
 */
function getManager(int $user_id): int
{
    if ($user_id <= 0) {
        return 0;
    }

    $lead_team_ids = org_structure_user_team_lead_team_ids($user_id);
    if (!empty($lead_team_ids)) {
        $center_id = org_structure_team_center_id((int)$lead_team_ids[0]);
        $director_id = org_structure_center_director_user_id($center_id);
        if ($director_id > 0 && $director_id !== $user_id) {
            return $director_id;
        }
    }

    $team_id = org_structure_user_primary_team_id($user_id);
    if ($team_id > 0) {
        $leader_id = org_structure_team_leader_user_id($team_id);
        if ($leader_id > 0 && $leader_id !== $user_id) {
            return $leader_id;
        }
    }

    return 0;
}

/**
 * List team → leader rows for admin read-only views.
 *
 * @return array<int, array{team_id:int, team_name:string, user_id:int, user_name:string}>
 */
function org_structure_list_team_leader_assignments(): array
{
    if (!function_exists('table_exists') || !table_exists('team')) {
        return [];
    }

    if (!function_exists('rbac_scope_team_lead_slug_sql_in')) {
        require_once realpath(__DIR__ . '/rbac_scope.php');
    }
    $team_lead_slugs = rbac_scope_team_lead_slug_sql_in();

    $rows = [];
    $db = db_open();

    if (table_exists('role_scopes') && table_exists('roles')) {
        $stmt = $db->query("
            SELECT t.value AS team_id, t.name AS team_name,
                   rs.user_id, u.name AS user_name
            FROM team t
            INNER JOIN role_scopes rs ON rs.team_id = t.value
                AND rs.scope_type = 'TEAM'
            INNER JOIN roles r ON r.id = rs.role_id AND r.slug IN ({$team_lead_slugs})
            LEFT JOIN user u ON u.value = rs.user_id
            ORDER BY t.name ASC, u.name ASC
        ");
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $user_name = (string)($row['user_name'] ?? '');
            if ($user_name !== '' && function_exists('try_decrypt')) {
                $user_name = try_decrypt($user_name);
            }
            $team_name = (string)($row['team_name'] ?? '');
            if ($team_name !== '' && function_exists('try_decrypt')) {
                $team_name = try_decrypt($team_name);
            }
            $rows[] = [
                'team_id' => (int)($row['team_id'] ?? 0),
                'team_name' => $team_name,
                'user_id' => (int)($row['user_id'] ?? 0),
                'user_name' => $user_name,
                'source' => 'rbac',
            ];
        }
    }

    if (empty($rows)
        && function_exists('field_exists_in_table')
        && field_exists_in_table('team_leader_user_id', 'team')) {
        $stmt = $db->query(
            'SELECT t.value AS team_id, t.name AS team_name, t.team_leader_user_id AS user_id, u.name AS user_name
             FROM team t
             LEFT JOIN user u ON u.value = t.team_leader_user_id
             WHERE t.team_leader_user_id IS NOT NULL AND t.team_leader_user_id > 0
             ORDER BY t.name ASC'
        );
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $user_name = (string)($row['user_name'] ?? '');
            if ($user_name !== '' && function_exists('try_decrypt')) {
                $user_name = try_decrypt($user_name);
            }
            $team_name = (string)($row['team_name'] ?? '');
            if ($team_name !== '' && function_exists('try_decrypt')) {
                $team_name = try_decrypt($team_name);
            }
            $rows[] = [
                'team_id' => (int)($row['team_id'] ?? 0),
                'team_name' => $team_name,
                'user_id' => (int)($row['user_id'] ?? 0),
                'user_name' => $user_name,
                'source' => 'team_column',
            ];
        }
    }

    db_close($db);

    return $rows;
}

/**
 * Teams with no TEAM_LEAD in organizational structure.
 *
 * @return array<int, array{team_id:int, team_name:string}>
 */
function org_structure_teams_missing_leaders(): array
{
    if (!function_exists('table_exists') || !table_exists('team')) {
        return [];
    }

    $db = db_open();
    $stmt = $db->query('SELECT value AS team_id, name AS team_name FROM team ORDER BY name ASC');
    $teams = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    db_close($db);

    $missing = [];
    foreach ($teams as $team) {
        $team_id = (int)($team['team_id'] ?? 0);
        if ($team_id <= 0 || !empty(org_structure_team_leader_user_ids($team_id))) {
            continue;
        }
        $team_name = (string)($team['team_name'] ?? '');
        if ($team_name !== '' && function_exists('try_decrypt')) {
            $team_name = try_decrypt($team_name);
        }
        $missing[] = ['team_id' => $team_id, 'team_name' => $team_name];
    }

    return $missing;
}
