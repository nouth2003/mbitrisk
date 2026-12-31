<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * Legacy RBAC helpers — DEPRECATED (Phase 5, 2026-05).
 *
 * This file is NOT loaded by the Review Cycle or governance modules.
 * Do not require it in new code.
 *
 * Replacement map:
 *   rbac_get_user_role / rbac_get_user_scope → get_user_assignments() (rbac_scope.php)
 *   rbac_can_view_risk / rbac_can_edit_risk   → get_risk_scope_filter(), can_view_risk() (permissions.php)
 *   rbac_can_approve                          → rbac_can_approve_cycle() (review_cycles.php)
 *   rbac_get_filtered_risks                   → get_risk_scope_filter() (permissions.php)
 *   rbac_has_team_risks_in_cycle              → get_distinct_team_ids_for_cycle() (review_cycles.php)
 *   rbac_log_check                            → log_rbac_warning() (rbac_helpers.php)
 */

require_once(realpath(__DIR__ . '/config.php'));
require_once(realpath(__DIR__ . '/rbac_helpers.php'));

/**
 * Bootstrap DB and modern RBAC helpers when legacy functions are invoked.
 */
function _rbac_legacy_bootstrap() {
    static $bootstrapped = false;
    if ($bootstrapped) {
        return;
    }
    $bootstrapped = true;

    if (!function_exists('db_open')) {
        require_once(realpath(__DIR__ . '/functions.php'));
    }
    if (!function_exists('get_user_assignments')) {
        require_once(realpath(__DIR__ . '/rbac_scope.php'));
    }
}

/***********************************************
 * @deprecated Use get_user_assignments() in rbac_scope.php
 ***********************************************/
function rbac_get_user_role($user_id) {
    _rbac_legacy_bootstrap();
    log_rbac_warning('Deprecated function called', [
        'function' => 'rbac_get_user_role',
        'user_id' => (int)$user_id,
        'replacement' => 'get_user_assignments',
    ]);

    $assignments = get_user_assignments((int)$user_id);
    if (empty($assignments)) {
        return 'UNASSIGNED';
    }

    return $assignments[0]['role'] ?? 'UNASSIGNED';
}

/***********************************************
 * @deprecated Use get_user_assignments() in rbac_scope.php
 ***********************************************/
function rbac_get_user_scope($user_id) {
    _rbac_legacy_bootstrap();
    log_rbac_warning('Deprecated function called', [
        'function' => 'rbac_get_user_scope',
        'user_id' => (int)$user_id,
        'replacement' => 'get_user_assignments',
    ]);

    $assignments = get_user_assignments((int)$user_id);
    if (empty($assignments)) {
        return ['scope_type' => 'NONE', 'center_id' => null, 'team_id' => null];
    }

    $first = $assignments[0];
    return [
        'scope_type' => $first['scope_type'] ?? 'NONE',
        'center_id' => $first['center_id'] ?? null,
        'team_id' => $first['team_id'] ?? null,
    ];
}

/***********************************************
 * @deprecated Use get_risk_scope_filter() / can_view_risk() in permissions.php
 ***********************************************/
function rbac_can_view_risk($user_id, $risk) {
    _rbac_legacy_bootstrap();
    log_rbac_warning('Deprecated function called', [
        'function' => 'rbac_can_view_risk',
        'user_id' => (int)$user_id,
        'risk_id' => isset($risk['id']) ? (int)$risk['id'] : null,
        'replacement' => 'get_risk_scope_filter',
    ]);

    return _rbac_legacy_risk_allowed_by_assignments((int)$user_id, $risk);
}

/***********************************************
 * @deprecated Use permissions.php edit checks + get_risk_scope_filter()
 ***********************************************/
function rbac_can_edit_risk($user_id, $risk) {
    _rbac_legacy_bootstrap();
    log_rbac_warning('Deprecated function called', [
        'function' => 'rbac_can_edit_risk',
        'user_id' => (int)$user_id,
        'risk_id' => isset($risk['id']) ? (int)$risk['id'] : null,
        'replacement' => 'get_risk_scope_filter',
    ]);

    return _rbac_legacy_risk_allowed_by_assignments((int)$user_id, $risk);
}

/**
 * Shared scope check for deprecated view/edit helpers (rbac_assignments + risks.team_id).
 *
 * @internal
 */
function _rbac_legacy_risk_allowed_by_assignments($user_id, $risk) {
    if (rbac_can((int) $user_id, 'view_all_risks')) {
        return true;
    }

    if (!is_array($risk)) {
        return false;
    }

    $risk_id = isset($risk['id']) ? (int)$risk['id'] : 0;
    if ($risk_id > 0 && function_exists('user_can_access_risk_in_scope')) {
        return user_can_access_risk_in_scope($user_id, $risk_id);
    }

    $assignments = get_user_assignments($user_id);
    $risk_center_id = (int)($risk['center_id'] ?? 0);
    $risk_team_id = (int)($risk['team_id'] ?? 0);

    foreach ($assignments as $assignment) {
        if (rbac_can((int) $user_id, 'system_admin')) {
            return true;
        }
        if ($assignment['role'] === 'CENTER_DIRECTOR'
            && $assignment['scope_type'] === 'CENTER'
            && $risk_center_id > 0
            && (int)($assignment['center_id'] ?? 0) === $risk_center_id) {
            return true;
        }
        if (rbac_scope_is_team_operational_assignment($assignment)
            && $assignment['scope_type'] === 'TEAM'
            && $risk_team_id > 0
            && (int)($assignment['team_id'] ?? 0) === $risk_team_id) {
            return true;
        }
    }

    return false;
}

/***********************************************
 * @deprecated Use rbac_can_approve_cycle() in review_cycles.php
 ***********************************************/
function rbac_can_approve($user_id, $cycle, $level) {
    _rbac_legacy_bootstrap();
    log_rbac_warning('Deprecated function called', [
        'function' => 'rbac_can_approve',
        'user_id' => (int)$user_id,
        'cycle_id' => isset($cycle['id']) ? (int)$cycle['id'] : null,
        'level' => (int)$level,
        'replacement' => 'rbac_can_approve_cycle',
    ]);

    if (rbac_can((int) $user_id, 'approve_level1')
        || rbac_can((int) $user_id, 'approve_level2')) {
        return true;
    }

    $assignments = get_user_assignments((int)$user_id);
    if (empty($assignments)) {
        return false;
    }

    $level = (int)$level;
    $cycle_id = (int)($cycle['id'] ?? 0);
    $cycle_center_id = (int)($cycle['center_id'] ?? 0);

    foreach ($assignments as $assignment) {
        if (rbac_can((int) $user_id, 'system_admin')) {
            return true;
        }

        if ($assignment['role'] === 'CENTER_DIRECTOR'
            && $assignment['scope_type'] === 'CENTER'
            && $level === 2
            && $cycle_center_id > 0
            && (int)($assignment['center_id'] ?? 0) === $cycle_center_id) {
            return true;
        }

        if (rbac_scope_is_team_lead_assignment($assignment)
            && $level === 1
            && $cycle_id > 0) {
            $team_id = (int)($assignment['team_id'] ?? 0);
            if ($team_id > 0 && rbac_has_team_risks_in_cycle($user_id, $cycle_id, $team_id)) {
                return true;
            }
        }
    }

    return false;
}

/***********************************************
 * @deprecated Use get_distinct_team_ids_for_cycle() in review_cycles.php
 ***********************************************/
function rbac_has_team_risks_in_cycle($user_id, $cycle_id, $team_id) {
    _rbac_legacy_bootstrap();

    $db = db_open();

    $stmt = $db->prepare("
        SELECT COUNT(*)
        FROM review_cycle_risks rcr
        INNER JOIN risks r ON rcr.risk_id = r.id
        WHERE rcr.review_cycle_id = :cycle_id
          AND r.team_id = :team_id
          AND r.team_id > 0
    ");
    $stmt->execute([
        ':cycle_id' => (int)$cycle_id,
        ':team_id' => (int)$team_id,
    ]);
    $count = (int)$stmt->fetchColumn();

    db_close($db);

    return $count > 0;
}

/***********************************************
 * @deprecated Use get_risk_scope_filter() in permissions.php
 ***********************************************/
function rbac_get_filtered_risks($user_id, $additional_filters = []) {
    _rbac_legacy_bootstrap();
    log_rbac_warning('Deprecated function called', [
        'function' => 'rbac_get_filtered_risks',
        'user_id' => (int)$user_id,
        'replacement' => 'get_risk_scope_filter',
    ]);

    if (!function_exists('get_risk_scope_filter')) {
        require_once(realpath(__DIR__ . '/permissions.php'));
    }

    $scope_filter = get_risk_scope_filter((int)$user_id);
    if ($scope_filter === '0=1') {
        return [];
    }

    $db = db_open();
    $sql = "SELECT r.* FROM risks r WHERE ({$scope_filter})";
    $params = [];

    if (!empty($additional_filters) && is_array($additional_filters)) {
        foreach ($additional_filters as $field => $value) {
            $field = preg_replace('/[^a-z0-9_]/i', '', (string)$field);
            if ($field === '') {
                continue;
            }
            $param = ':filter_' . $field;
            $sql .= " AND r.{$field} = {$param}";
            $params[$param] = $value;
        }
    }

    $stmt = $db->prepare($sql);
    foreach ($params as $key => $value) {
        $stmt->bindValue($key, $value);
    }
    $stmt->execute();
    $risks = $stmt->fetchAll(PDO::FETCH_ASSOC);

    db_close($db);

    return $risks;
}

/***********************************************
 * @deprecated Use log_rbac_warning() in rbac_helpers.php
 ***********************************************/
function rbac_log_check($user_id, $resource_type, $resource_id, $permission, $result) {
    log_rbac_warning('Deprecated rbac_log_check called', [
        'function' => 'rbac_log_check',
        'user_id' => (int)$user_id,
        'resource_type' => $resource_type,
        'resource_id' => $resource_id,
        'permission' => $permission,
        'result' => $result ? 'ALLOW' : 'DENY',
        'replacement' => 'log_rbac_warning',
    ]);
}
