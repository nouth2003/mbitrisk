<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
* License, v. 2.0. If a copy of the MPL was not distributed with this
* file, You can obtain one at http://mozilla.org/MPL/2.0/. */

require_once(realpath(__DIR__ . '/_require_admin_api.php'));
require_once(realpath(__DIR__ . '/../includes/rbac_unified_store.php'));

api_require_admin_actor(false);

$scope_type = trim((string) ($_GET['scope_type'] ?? ''));
$center_id = !empty($_GET['center_id']) ? (int) $_GET['center_id'] : null;
$team_id = !empty($_GET['team_id']) ? (int) $_GET['team_id'] : null;
$role = trim((string) ($_GET['role'] ?? ''));

if ($scope_type === '') {
    echo json_encode(['success' => false, 'message' => 'Scope type is required']);
    exit;
}

try {
    if (rbac_store_role_scopes_enabled()) {
        $assignments = rbac_store_list_scopes(
            $scope_type,
            $center_id,
            $team_id,
            $role !== '' ? $role : null
        );
    } else {
        $db = db_open();
        $where_conditions = ['a.scope_type = :scope_type'];
        $params = [':scope_type' => $scope_type];

        if ($center_id) {
            $where_conditions[] = 'a.center_id = :center_id';
            $params[':center_id'] = $center_id;
        }
        if ($team_id) {
            $where_conditions[] = 'a.team_id = :team_id';
            $params[':team_id'] = $team_id;
        }
        if ($role !== '') {
            $where_conditions[] = 'a.role = :role';
            $params[':role'] = $role;
        }

        $where_clause = implode(' AND ', $where_conditions);
        $stmt = $db->prepare(
            "SELECT a.id, a.user_id, a.role, a.scope_type, a.center_id, a.team_id,
                    u.name AS user_name, u.email
             FROM rbac_assignments a
             LEFT JOIN user u ON a.user_id = u.value
             WHERE {$where_clause}
             ORDER BY a.created_at DESC"
        );
        foreach ($params as $key => $value) {
            $stmt->bindValue($key, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $stmt->execute();
        $assignments = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        db_close($db);
    }

    if (function_exists('rbac_unified_normalize_assignments_list')) {
        $assignments = rbac_unified_normalize_assignments_list($assignments);
    }

    echo json_encode([
        'success' => true,
        'assignments' => $assignments,
    ]);
} catch (Exception $e) {
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
}
