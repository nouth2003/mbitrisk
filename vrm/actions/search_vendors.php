<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

require_once(realpath(__DIR__ . '/../includes/vrm_api_bootstrap.php'));
require_once(realpath(__DIR__ . '/../includes/vrm_api_security.php'));

header('Content-Type: application/json; charset=UTF-8');

$ctx = vrm_api_json_bootstrap('view');
$db = $ctx['db'];
$user_id = (int) $ctx['user_id'];

vrm_require_vendor_catalog_view($user_id);

$id = vrm_sanitize_int($_GET['id'] ?? $_POST['id'] ?? 0, 0);
$q = vrm_sanitize_string($_GET['q'] ?? $_POST['q'] ?? '', 255);

$items = [];

if ($id > 0) {
    $stmt = mysqli_prepare(
        $db,
        "SELECT id, name, service_type, criticality
         FROM vendors
         WHERE id = ? AND status = 'Active'
         LIMIT 1"
    );
    if ($stmt !== false) {
        mysqli_stmt_bind_param($stmt, 'i', $id);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        if ($row = mysqli_fetch_assoc($res)) {
            $items[] = [
                'id' => (int) $row['id'],
                'text' => (string) $row['name'],
                'criticality' => (string) ($row['criticality'] ?? ''),
                'service_type' => (string) ($row['service_type'] ?? ''),
            ];
        }
        mysqli_stmt_close($stmt);
    }
} else {
    $like = '%' . $q . '%';
    $stmt = mysqli_prepare(
        $db,
        "SELECT id, name, service_type, criticality
         FROM vendors
         WHERE status = 'Active' AND name LIKE ?
         ORDER BY name
         LIMIT 20"
    );
    if ($stmt !== false) {
        mysqli_stmt_bind_param($stmt, 's', $like);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        while ($row = mysqli_fetch_assoc($res)) {
            $items[] = [
                'id' => (int) $row['id'],
                'text' => (string) $row['name'],
                'criticality' => (string) ($row['criticality'] ?? ''),
                'service_type' => (string) ($row['service_type'] ?? ''),
            ];
        }
        mysqli_stmt_close($stmt);
    }
}

mysqli_close($db);

echo json_encode(['items' => $items]);
