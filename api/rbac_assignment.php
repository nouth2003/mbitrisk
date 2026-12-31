<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
* License, v. 2.0. If a copy of the MPL was not distributed with this
* file, You can obtain one at http://mozilla.org/MPL/2.0/. */

require_once(realpath(__DIR__ . '/../includes/config.php'));
require_once(realpath(__DIR__ . '/../includes/functions.php'));
require_once(realpath(__DIR__ . '/../includes/api_secure_full.php'));
require_once(realpath(__DIR__ . '/../includes/rbac_api_security.php'));
require_once(realpath(__DIR__ . '/../includes/rbac_unified_store.php'));
require_once(realpath(__DIR__ . '/../includes/rbac_scope_audit.php'));

header('Content-Type: application/json');

$actor_id = api_secure_init(false);
rbac_api_require_manage_assignments($actor_id);

$response = ['success' => false, 'message' => ''];

try {
    $method = $_SERVER['REQUEST_METHOD'];

    if ($method === 'POST') {
        $target_user_id = isset($_POST['user_id']) ? (int) $_POST['user_id'] : 0;
        $role = isset($_POST['role'])
            ? (function_exists('rbac_unified_role_slug_from_request')
                ? rbac_unified_role_slug_from_request((string) $_POST['role'])
                : (string) $_POST['role'])
            : '';
        $scope_type = isset($_POST['scope_type']) ? (string) $_POST['scope_type'] : '';
        $scope_id = isset($_POST['scope_id']) ? (int) $_POST['scope_id'] : 0;

        if ($target_user_id <= 0 || $role === '' || $scope_type === '') {
            $response['message'] = 'Missing required fields';
            echo json_encode($response);
            exit;
        }

        $valid_roles = array_keys(rbac_store_get_assignable_roles());
        if ($valid_roles === []) {
            $valid_roles = [
                'GLOBAL_ADMIN', 'SYSTEM_ADMIN', 'CENTER_DIRECTOR', 'TEAM_LEAD',
                'COORDINATOR', 'RISK_COORDINATOR', 'RISK_MGMT_VIEWER', 'RISK_SUPERVISOR',
                'AUDITOR', 'RISK_MANAGER', 'RISK_OWNER', 'ASSET_OWNER', 'RISK_ANALYST',
            ];
        }
        if (!in_array($role, $valid_roles, true)) {
            error_log('[RBAC API] rbac_assignment rejected role=' . $role . ' valid=' . implode(',', $valid_roles));
            $response['message'] = 'Invalid role';
            echo json_encode($response);
            exit;
        }

        $valid_scope_types = ['GLOBAL', 'CENTER', 'TEAM'];
        if (!in_array($scope_type, $valid_scope_types, true)) {
            $response['message'] = 'Invalid scope type';
            echo json_encode($response);
            exit;
        }

        if ($scope_type !== 'GLOBAL' && $scope_id <= 0) {
            $response['message'] = 'Scope ID is required for this scope type';
            echo json_encode($response);
            exit;
        }

        $center_id = null;
        $team_id = null;
        if ($scope_type === 'CENTER') {
            $center_id = $scope_id;
        } elseif ($scope_type === 'TEAM') {
            $team_id = $scope_id;
        }

        if (!rbac_can_assign_role($actor_id, $role, $scope_type, $center_id, $team_id)) {
            http_response_code(403);
            $response['message'] = 'You cannot assign this role or scope';
            echo json_encode($response);
            exit;
        }

        $db = db_open();
        $db->beginTransaction();
        try {
            $role_id = rbac_store_resolve_role_id_by_slug($role);
            $before = $role_id !== null
                ? rbac_scope_audit_snapshot_by_values($db, $target_user_id, (int) $role_id, $scope_type, $center_id, $team_id)
                : null;

            $result = rbac_store_save_scope($target_user_id, $role, $scope_type, $center_id, $team_id, $actor_id);
            if (!$result['success']) {
                $db->rollBack();
                $response['message'] = $result['error'] ?? 'Save failed';
                if (!empty($result['sod_violations'])) {
                    $response['error_code'] = 'SOD_VIOLATION';
                    $response['sod_violations'] = $result['sod_violations'];
                }
                echo json_encode($response);
                exit;
            }

            $after = !empty($result['id'])
                ? rbac_scope_audit_snapshot($db, (int) $result['id'])
                : ($role_id !== null
                    ? rbac_scope_audit_snapshot_by_values($db, $target_user_id, (int) $role_id, $scope_type, $center_id, $team_id)
                    : null);
            rbac_scope_audit_write(
                $db,
                $before !== null ? 'UPDATE' : 'GRANT',
                $before,
                $after,
                $actor_id
            );
            $db->commit();
        } catch (Exception $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }

        if (!empty($result['sod_warning'])) {
            $response['sod_warning'] = $result['sod_warning'];
            $response['sod_violations'] = $result['sod_violations'] ?? [];
            $response['message'] = 'Assignment saved (SoD warning: ' . $result['sod_warning'] . ')';
        }

        if (function_exists('write_log')) {
            write_log(
                $actor_id + 1000,
                $actor_id,
                'RBAC assignment created for user ' . $target_user_id . ' role=' . $role . ' scope=' . $scope_type,
                'user'
            );
        }

        $response['success'] = true;
        $response['message'] = 'Assignment created successfully';
        $response['id'] = $result['id'];

    } elseif ($method === 'DELETE') {
        $id = isset($_GET['id']) ? (int) $_GET['id'] : 0;

        if ($id <= 0) {
            $response['message'] = 'Missing assignment ID';
            echo json_encode($response);
            exit;
        }

        if (rbac_store_role_scopes_enabled()) {
            $db = db_open();
            $stmt = $db->prepare(
                'SELECT rs.*, r.slug AS role FROM role_scopes rs
                 INNER JOIN roles r ON r.id = rs.role_id WHERE rs.id = :id LIMIT 1'
            );
            $stmt->execute([':id' => $id]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            db_close($db);
        } else {
            $db = db_open();
            $stmt = $db->prepare('SELECT * FROM rbac_assignments WHERE id = :id LIMIT 1');
            $stmt->execute([':id' => $id]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            db_close($db);
        }

        if (!$row) {
            $response['message'] = 'Assignment not found';
            echo json_encode($response);
            exit;
        }

        if (!rbac_api_actor_can_grant_role_scope(
            $actor_id,
            (string) ($row['role'] ?? ''),
            (string) ($row['scope_type'] ?? ''),
            isset($row['center_id']) ? (int) $row['center_id'] : null,
            isset($row['team_id']) ? (int) $row['team_id'] : null
        )) {
            http_response_code(403);
            $response['message'] = 'You cannot delete this assignment';
            echo json_encode($response);
            exit;
        }

        $db = db_open();
        $db->beginTransaction();
        try {
            $before = rbac_scope_audit_snapshot($db, $id);
            if ($before === null && !empty($row)) {
                $before = [
                    'id' => $id,
                    'user_id' => (int) ($row['user_id'] ?? 0),
                    'role_id' => isset($row['role_id']) ? (int) $row['role_id'] : null,
                    'role' => (string) ($row['role'] ?? ''),
                    'scope_type' => (string) ($row['scope_type'] ?? ''),
                    'center_id' => isset($row['center_id']) ? (int) $row['center_id'] : null,
                    'team_id' => isset($row['team_id']) ? (int) $row['team_id'] : null,
                ];
            }

            if (rbac_store_role_scopes_enabled()) {
                $del = rbac_store_delete_scope($id);
                if (!$del['success']) {
                    $db->rollBack();
                    $response['message'] = $del['error'] ?? 'Delete failed';
                    echo json_encode($response);
                    exit;
                }
            } else {
                $stmt = $db->prepare('DELETE FROM rbac_assignments WHERE id = :id');
                $stmt->execute([':id' => $id]);
                rbac_unified_clear_user_cache((int) ($row['user_id'] ?? 0));
            }

            rbac_scope_audit_write($db, 'REVOKE', $before, null, $actor_id);
            $db->commit();
        } catch (Exception $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }

        if (function_exists('write_log')) {
            write_log($actor_id + 1000, $actor_id, 'RBAC assignment deleted id=' . $id, 'user');
        }

        $response['success'] = true;
        $response['message'] = 'Assignment deleted successfully';

    } elseif ($method === 'GET') {
        if (rbac_store_role_scopes_enabled()) {
            $assignments = rbac_store_list_all_scopes_with_names();
        } else {
            $db = db_open();
            $stmt = $db->prepare(
                "SELECT ra.*, u.name AS user_name, c.name AS center_name, t.name AS team_name
                 FROM rbac_assignments ra
                 LEFT JOIN user u ON ra.user_id = u.value
                 LEFT JOIN centers c ON ra.center_id = c.id
                 LEFT JOIN team t ON ra.team_id = t.value
                 ORDER BY ra.role, c.name, t.name, u.name"
            );
            $stmt->execute();
            $assignments = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
            db_close($db);
        }

        $assignments = rbac_api_filter_assignments_for_actor($actor_id, $assignments);
        if (function_exists('rbac_unified_normalize_assignments_list')) {
            $assignments = rbac_unified_normalize_assignments_list($assignments);
        }
        $response['success'] = true;
        $response['assignments'] = $assignments;

    } else {
        $response['message'] = 'Invalid request method';
    }

} catch (Exception $e) {
    if (isset($db) && $db instanceof PDO && $db->inTransaction()) {
        $db->rollBack();
    }
    $response['message'] = 'Error: ' . $e->getMessage();
}

echo json_encode($response);
