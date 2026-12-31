<?php
    /* This Source Code Form is subject to the terms of the Mozilla Public
    * License, v. 2.0. If a copy of the MPL was not distributed with this
    * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

    require_once(realpath(__DIR__ . '/../includes/vrm_api_bootstrap.php'));
    require_once(realpath(__DIR__ . '/../includes/vrm_api_security.php'));
    require_once(realpath(__DIR__ . '/../includes/vrm_audit.php'));

    $ctx = vrm_api_json_bootstrap('view');
    $db = $ctx['db'];
    $action = $ctx['action'];
    $user_id = (int)$ctx['user_id'];

    $mutating = in_array($action, ['create', 'update', 'delete'], true);
    if ($mutating) {
        vrm_verify_csrf();
        vrm_require_vendor_catalog_edit($user_id);
    } else {
        vrm_require_vendor_catalog_view($user_id);
    }

    switch ($action) {
        case 'list':
            $vendors = [];
            $query = "SELECT * FROM vendors WHERE status = 'Active' ORDER BY name";
            $result = mysqli_query($db, $query);
            if ($result === false) {
                echo json_encode(['success' => false, 'message' => 'Failed to load vendors', 'data' => []]);
                break;
            }
            while ($row = mysqli_fetch_assoc($result)) {
                $vendors[] = $row;
            }

            echo json_encode(['success' => true, 'data' => $vendors]);
            break;

        case 'list_active':
            $vendors = [];
            $query = "SELECT id, name, criticality, service_type
                     FROM vendors
                     WHERE status = 'Active'
                     ORDER BY name";
            $result = mysqli_query($db, $query);
            if ($result === false) {
                echo json_encode(['success' => false, 'message' => 'Failed to load vendors', 'vendors' => []]);
                break;
            }
            while ($row = mysqli_fetch_assoc($result)) {
                $vendors[] = $row;
            }

            echo json_encode(['success' => true, 'vendors' => $vendors]);
            break;

        case 'list_users':
            $users = [];
            $query = "SELECT `value` AS id, `name` FROM `user` WHERE `enabled` = 1 ORDER BY `name`";
            $result = mysqli_query($db, $query);
            if ($result === false) {
                echo json_encode(['success' => false, 'message' => mysqli_error($db), 'users' => []]);
                break;
            }
            while ($row = mysqli_fetch_assoc($result)) {
                $users[] = $row;
            }
            echo json_encode(['success' => true, 'users' => $users]);
            break;

        case 'get':
            $vendorId = vrm_sanitize_int($_POST['id'] ?? 0, 1);
            vrm_require_vendor_access($db, $user_id, $vendorId, 'get');
            $query = 'SELECT * FROM vendors WHERE id = ?';
            $stmt = mysqli_prepare($db, $query);
            mysqli_stmt_bind_param($stmt, 'i', $vendorId);
            mysqli_stmt_execute($stmt);
            $result = mysqli_stmt_get_result($stmt);

            if ($vendor = mysqli_fetch_assoc($result)) {
                echo json_encode(['success' => true, 'vendor' => $vendor]);
            } else {
                vrm_rbac_deny_json('Vendor not found', 404);
            }
            break;

        case 'create':
            $name = vrm_sanitize_string($_POST['name'] ?? '', 255);
            $serviceType = vrm_sanitize_string($_POST['service_type'] ?? '', 255);
            $criticality = vrm_sanitize_string($_POST['criticality'] ?? '', 64);
            $owner = vrm_vendor_default_owner($db, $user_id, $_POST['owner'] ?? '');
            $status = vrm_sanitize_string($_POST['status'] ?? '', 32);

            if ($name === '' || $criticality === '' || $status === '') {
                echo json_encode(['success' => false, 'message' => 'Required fields are missing']);
                break;
            }

            if ($user_id <= 0 || $owner === '') {
                echo json_encode(['success' => false, 'message' => 'Could not resolve vendor owner']);
                break;
            }

            $existing = vrm_vendor_find_by_name($db, $name);
            if ($existing !== null) {
                echo json_encode([
                    'success' => false,
                    'message' => 'A vendor with this name already exists',
                    'id' => (int) $existing['id'],
                ]);
                break;
            }

            if (vrm_table_has_column($db, 'vendors', 'created_by_user_id')) {
                $query = "INSERT INTO vendors (name, service_type, criticality, owner, status, created_by_user_id) 
                         VALUES (?, ?, ?, ?, ?, ?)";
                $stmt = mysqli_prepare($db, $query);
                mysqli_stmt_bind_param($stmt, "sssssi", $name, $serviceType, $criticality, $owner, $status, $user_id);
            } else {
                $query = "INSERT INTO vendors (name, service_type, criticality, owner, status) 
                         VALUES (?, ?, ?, ?, ?)";
                $stmt = mysqli_prepare($db, $query);
                mysqli_stmt_bind_param($stmt, "sssss", $name, $serviceType, $criticality, $owner, $status);
            }

            if (mysqli_stmt_execute($stmt)) {
                $new_id = (int)mysqli_insert_id($db);
                log_audit_event($user_id, 'vendor_create', 'vendor', $new_id, null, [
                    'name' => $name, 'status' => $status, 'criticality' => $criticality,
                    'owner' => $owner, 'created_by_user_id' => $user_id,
                ]);
                echo json_encode(['success' => true, 'message' => 'Vendor created successfully', 'id' => $new_id]);
            } else {
                echo json_encode(['success' => false, 'message' => 'Failed to create vendor']);
            }
            break;

        case 'update':
            $vendorId = vrm_sanitize_int($_POST['vendor_id'] ?? 0, 1);
            vrm_require_vendor_access($db, $user_id, $vendorId, 'update');
            $name = vrm_sanitize_string($_POST['name'] ?? '', 255);
            $serviceType = vrm_sanitize_string($_POST['service_type'] ?? '', 255);
            $criticality = vrm_sanitize_string($_POST['criticality'] ?? '', 64);
            $owner = vrm_sanitize_string($_POST['owner'] ?? '', 255);
            $status = vrm_sanitize_string($_POST['status'] ?? '', 32);

            if ($name === '' || $criticality === '' || $status === '') {
                echo json_encode(['success' => false, 'message' => 'Required fields are missing']);
                break;
            }

            $old_stmt = mysqli_prepare($db, 'SELECT * FROM vendors WHERE id = ?');
            mysqli_stmt_bind_param($old_stmt, 'i', $vendorId);
            mysqli_stmt_execute($old_stmt);
            $old = mysqli_fetch_assoc(mysqli_stmt_get_result($old_stmt));

            $query = "UPDATE vendors 
                     SET name = ?, service_type = ?, criticality = ?, owner = ?, status = ?
                     WHERE id = ?";
            $stmt = mysqli_prepare($db, $query);
            mysqli_stmt_bind_param($stmt, "sssssi", $name, $serviceType, $criticality, $owner, $status, $vendorId);

            if (mysqli_stmt_execute($stmt)) {
                log_audit_event($user_id, 'vendor_update', 'vendor', $vendorId, $old ?: null, [
                    'name' => $name, 'status' => $status, 'criticality' => $criticality,
                ]);
                echo json_encode(['success' => true, 'message' => 'Vendor updated successfully']);
            } else {
                echo json_encode(['success' => false, 'message' => 'Failed to update vendor']);
            }
            break;

        case 'delete':
            $vendorId = vrm_sanitize_int($_POST['id'] ?? 0, 1);
            vrm_require_vendor_access($db, $user_id, $vendorId, 'delete');
            $old_stmt = mysqli_prepare($db, 'SELECT * FROM vendors WHERE id = ?');
            mysqli_stmt_bind_param($old_stmt, 'i', $vendorId);
            mysqli_stmt_execute($old_stmt);
            $old = mysqli_fetch_assoc(mysqli_stmt_get_result($old_stmt));

            $query = "DELETE FROM vendors WHERE id = ?";
            $stmt = mysqli_prepare($db, $query);
            if ($stmt === false) {
                echo json_encode(['success' => false, 'message' => 'Database error: ' . mysqli_error($db)]);
                break;
            }
            mysqli_stmt_bind_param($stmt, "i", $vendorId);
            if (mysqli_stmt_execute($stmt)) {
                $deleted = mysqli_stmt_affected_rows($stmt);
                if ($deleted > 0) {
                    log_audit_event($user_id, 'vendor_delete', 'vendor', $vendorId, $old, null);
                }
                echo json_encode([
                    'success' => $deleted > 0,
                    'message' => $deleted > 0 ? 'Vendor deleted successfully' : 'Vendor not found or already removed',
                ]);
            } else {
                echo json_encode(['success' => false, 'message' => 'Failed to delete vendor: ' . mysqli_stmt_error($stmt)]);
            }
            break;

        default:
            echo json_encode(['success' => false, 'message' => 'Invalid action']);
            break;
    }

    mysqli_close($db);
