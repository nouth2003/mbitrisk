<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

require_once(realpath(__DIR__ . '/../../includes/config.php'));

/**
 * Phase 3: compat disabled — VRM uses unified vrm.* permissions + role_scopes only.
 * Migration scripts may still include this file for vrm_detect_legacy_users_without_rbac().
 */
function vrm_compat_mode_enabled(): bool
{
    return false;
}

/**
 * Log when legacy compat path grants access (prepare safe removal).
 */
function vrm_compat_log_fallback(string $action, int $user_id, ?int $assessment_id = null, array $extra = []): void
{
    if (!vrm_compat_mode_enabled()) {
        return;
    }

    $payload = array_merge([
        'user_id' => $user_id,
        'action' => $action,
        'assessment_id' => $assessment_id,
    ], $extra);

    error_log('[VRM COMPAT] Fallback permission used: ' . json_encode($payload));
}

/**
 * Users with session VRM permissions but no rbac_assignments rows.
 *
 * @return array<int, array<string, mixed>>
 */
function vrm_detect_legacy_users_without_rbac(): array
{
    if (!function_exists('db_open')) {
        require_once(realpath(__DIR__ . '/../../includes/functions.php'));
    }
    if (!function_exists('get_permissions_of_user')) {
        require_once(realpath(__DIR__ . '/../../includes/permissions.php'));
    }

    if (!table_exists('rbac_assignments')) {
        return [];
    }

    $vrm_perm_keys = [
        'vrm_assessment_view',
        'vrm_assessment_create',
        'vrm_assessment_edit',
        'vrm_assessment_submit',
        'vrm_assessment_approve_level1',
        'vrm_assessment_approve_level2',
        'vrm_assessment_reject',
    ];

    $db = db_open();
    $stmt = $db->query("SELECT `value` AS id, `name`, `username` FROM `user` WHERE `enabled` = 1");
    $users = $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
    db_close($db);

    $out = [];
    foreach ($users as $u) {
        $uid = (int) ($u['id'] ?? 0);
        if ($uid <= 0) {
            continue;
        }

        $assignments = function_exists('get_user_assignments') ? get_user_assignments($uid) : [];
        if (!empty($assignments)) {
            continue;
        }

        $perms = get_permissions_of_user($uid);
        $perm_keys = array_column($perms, 'key');
        $has_vrm = !empty(array_intersect($vrm_perm_keys, $perm_keys));
        if (!$has_vrm) {
            continue;
        }

        $suggested = vrm_suggest_rbac_assignment_for_user($uid);
        $out[] = [
            'user_id' => $uid,
            'name' => $u['name'] ?? '',
            'username' => $u['username'] ?? '',
            'session_permissions' => array_values(array_intersect($vrm_perm_keys, $perm_keys)),
            'suggested_assignment' => $suggested,
        ];
    }

    return $out;
}

/**
 * Suggest TEAM COORDINATOR (viewer) or GLOBAL for migration.
 *
 * @return array<string, mixed>|null
 */
function vrm_suggest_rbac_assignment_for_user(int $user_id): ?array
{
    if (!function_exists('db_open')) {
        require_once(realpath(__DIR__ . '/../../includes/functions.php'));
    }

    $db = db_open();
    $team_id = 0;
    $center_id = null;

    if (table_exists('vendor_risk_assessments') && table_exists('vendor_risk_items')) {
        $q = $db->prepare("
            SELECT ri.team_id, ri.implementation_team_id, COUNT(*) AS c
            FROM vendor_risk_assessments a
            INNER JOIN vendor_risk_items ri ON ri.assessment_id = a.id
            WHERE a.requested_by = :uid
              AND (ri.team_id > 0 OR ri.implementation_team_id > 0)
            GROUP BY ri.team_id, ri.implementation_team_id
            ORDER BY c DESC
            LIMIT 1
        ");
        $q->execute([':uid' => $user_id]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        if ($row) {
            $team_id = (int) ($row['team_id'] > 0 ? $row['team_id'] : $row['implementation_team_id']);
        }
    }

    if ($team_id > 0 && table_exists('team')) {
        $tq = $db->prepare('SELECT center_id FROM team WHERE `value` = :tid LIMIT 1');
        $tq->execute([':tid' => $team_id]);
        $trow = $tq->fetch(PDO::FETCH_ASSOC);
        if ($trow && !empty($trow['center_id'])) {
            $center_id = (int) $trow['center_id'];
        }
    }
    db_close($db);

    if ($team_id > 0) {
        return [
            'role' => 'COORDINATOR',
            'scope_type' => 'TEAM',
            'team_id' => $team_id,
            'center_id' => $center_id,
            'note' => 'Maps session vrm_assessment_view to team-scoped COORDINATOR (viewer)',
        ];
    }

    return [
        'role' => 'GLOBAL_ADMIN',
        'scope_type' => 'GLOBAL',
        'team_id' => null,
        'center_id' => null,
        'note' => 'No team on assessments; manual review required before assigning GLOBAL',
    ];
}

/**
 * Insert suggested assignment if missing (migration helper).
 */
function vrm_migrate_user_to_rbac_assignment(int $user_id, array $assignment, ?int $created_by = null): bool
{
    if (!function_exists('db_open')) {
        require_once(realpath(__DIR__ . '/../../includes/functions.php'));
    }
    if (!table_exists('rbac_assignments')) {
        return false;
    }

    $role = (string) ($assignment['role'] ?? '');
    $scope = (string) ($assignment['scope_type'] ?? 'TEAM');
    $team_id = isset($assignment['team_id']) ? (int) $assignment['team_id'] : null;
    $center_id = isset($assignment['center_id']) ? (int) $assignment['center_id'] : null;

    if ($user_id <= 0 || $role === '') {
        return false;
    }

    $db = db_open();
    $chk = $db->prepare('SELECT id FROM rbac_assignments WHERE user_id = ? LIMIT 1');
    $chk->execute([$user_id]);
    if ($chk->fetch()) {
        db_close($db);

        return false;
    }

    $stmt = $db->prepare("
        INSERT INTO rbac_assignments (user_id, role, scope_type, center_id, team_id, created_by)
        VALUES (:user_id, :role, :scope_type, :center_id, :team_id, :created_by)
    ");
    $stmt->execute([
        ':user_id' => $user_id,
        ':role' => $role,
        ':scope_type' => $scope,
        ':center_id' => $scope === 'GLOBAL' ? null : $center_id,
        ':team_id' => $scope === 'TEAM' ? $team_id : null,
        ':created_by' => $created_by,
    ]);
    db_close($db);

    if (function_exists('clear_rbac_cache_for_user')) {
        clear_rbac_cache_for_user($user_id);
    }

    return true;
}
