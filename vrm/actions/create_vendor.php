<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

require_once(realpath(__DIR__ . '/../includes/vrm_api_bootstrap.php'));
require_once(realpath(__DIR__ . '/../includes/vrm_api_security.php'));
require_once(realpath(__DIR__ . '/../includes/vrm_audit.php'));

header('Content-Type: application/json; charset=UTF-8');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Method not allowed']);
    exit;
}

$ctx = vrm_api_json_bootstrap('view');
$db = $ctx['db'];
$user_id = (int) $ctx['user_id'];

vrm_verify_csrf();
vrm_require_vendor_catalog_edit($user_id);

if ($user_id <= 0) {
    echo json_encode(['success' => false, 'message' => 'Not authenticated']);
    mysqli_close($db);
    exit;
}

$name = vrm_sanitize_string(trim((string) ($_POST['name'] ?? '')), 255);
if ($name === '') {
    echo json_encode(['success' => false, 'message' => 'Vendor name is required']);
    mysqli_close($db);
    exit;
}

$existing = vrm_vendor_find_by_name($db, $name);
if ($existing !== null) {
    echo json_encode([
        'success' => true,
        'existing' => true,
        'message' => 'Vendor already exists',
        'vendor' => [
            'id' => (int) $existing['id'],
            'name' => (string) $existing['name'],
            'criticality' => (string) ($existing['criticality'] ?? 'Medium'),
            'service_type' => (string) ($existing['service_type'] ?? ''),
        ],
    ]);
    mysqli_close($db);
    exit;
}

$serviceType = '';
$criticality = 'Medium';
$owner = vrm_vendor_default_owner($db, $user_id);
$status = 'Active';

if ($owner === '') {
    echo json_encode(['success' => false, 'message' => 'Could not resolve vendor owner']);
    mysqli_close($db);
    exit;
}

if (vrm_table_has_column($db, 'vendors', 'created_by_user_id')) {
    $insert = mysqli_prepare(
        $db,
        "INSERT INTO vendors (name, service_type, criticality, owner, status, created_by_user_id)
         VALUES (?, ?, ?, ?, ?, ?)"
    );
    if ($insert === false) {
        echo json_encode(['success' => false, 'message' => 'Database error']);
        mysqli_close($db);
        exit;
    }
    mysqli_stmt_bind_param($insert, 'sssssi', $name, $serviceType, $criticality, $owner, $status, $user_id);
} else {
    $insert = mysqli_prepare(
        $db,
        "INSERT INTO vendors (name, service_type, criticality, owner, status)
         VALUES (?, ?, ?, ?, ?)"
    );
    if ($insert === false) {
        echo json_encode(['success' => false, 'message' => 'Database error']);
        mysqli_close($db);
        exit;
    }
    mysqli_stmt_bind_param($insert, 'sssss', $name, $serviceType, $criticality, $owner, $status);
}

if (!mysqli_stmt_execute($insert)) {
    echo json_encode(['success' => false, 'message' => 'Failed to create vendor']);
    mysqli_close($db);
    exit;
}

$new_id = (int) mysqli_insert_id($db);
mysqli_stmt_close($insert);

log_audit_event($user_id, 'vendor_create', 'vendor', $new_id, null, [
    'name' => $name,
    'status' => $status,
    'criticality' => $criticality,
    'owner' => $owner,
    'created_by_user_id' => $user_id,
    'source' => 'inline_assessment_select2',
]);

echo json_encode([
    'success' => true,
    'existing' => false,
    'message' => 'Vendor created successfully',
    'vendor' => [
        'id' => $new_id,
        'name' => $name,
        'criticality' => $criticality,
        'service_type' => $serviceType,
    ],
]);

mysqli_close($db);
