<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
* License, v. 2.0. If a copy of the MPL was not distributed with this
* file, You can obtain one at http://mozilla.org/MPL/2.0/. */

require_once(realpath(__DIR__ . '/_require_admin_api.php'));
api_require_admin_actor(false);

try {
    // Get all centers with their assignments
    $db = db_open();
    $stmt = $db->prepare("
        SELECT c.id, c.name, c.prefix, c.unit_type, c.parent_center_id
        FROM centers c
        ORDER BY c.name ASC
    ");
    $stmt->execute();
    $centers = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    // Get assignments for each center
    foreach ($centers as &$center) {
        // Get teams for this center
        $stmt = $db->prepare("
            SELECT t.value as id, t.name
            FROM team t
            WHERE t.center_id = :center_id
            ORDER BY t.name ASC
        ");
        $stmt->bindParam(':center_id', $center['id'], PDO::PARAM_INT);
        $stmt->execute();
        $center['teams'] = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // Child Centers for a Division/BLOCK.
        $center['child_centers'] = [];
        if (($center['unit_type'] ?? 'CENTER') === 'BLOCK') {
            $stmt = $db->prepare("
                SELECT id, name, prefix, unit_type, parent_center_id
                FROM centers
                WHERE parent_center_id = :center_id AND unit_type = 'CENTER'
                ORDER BY name ASC
            ");
            $stmt->bindParam(':center_id', $center['id'], PDO::PARAM_INT);
            $stmt->execute();
            $center['child_centers'] = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        }

        require_once realpath(__DIR__ . '/../includes/rbac_unified.php');
        if (rbac_unified_table_exists('role_scopes')) {
            $stmt = $db->prepare("
                SELECT r.slug AS role, rs.scope_type, u.name AS user_name, u.email
                FROM role_scopes rs
                INNER JOIN roles r ON r.id = rs.role_id
                JOIN user u ON rs.user_id = u.value
                WHERE rs.center_id = :center_id
                ORDER BY r.slug, u.name ASC
            ");
        } else {
            $stmt = $db->prepare("
                SELECT a.role, a.scope_type, u.name AS user_name, u.email
                FROM rbac_assignments a
                JOIN user u ON a.user_id = u.value
                WHERE a.center_id = :center_id
                ORDER BY a.role, u.name ASC
            ");
        }
        $stmt->bindParam(':center_id', $center['id'], PDO::PARAM_INT);
        $stmt->execute();
        $assignments = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (function_exists('rbac_unified_normalize_assignments_list')) {
            $assignments = rbac_unified_normalize_assignments_list($assignments);
        }
        $center['assignments'] = $assignments;
    }
    unset($center);
    
    db_close($db);

    $payload = json_encode([
        'success' => true,
        'centers' => $centers,
    ], JSON_INVALID_UTF8_SUBSTITUTE);
    if ($payload === false) {
        throw new RuntimeException('Failed to encode organization tree: ' . json_last_error_msg());
    }
    echo $payload;
    
} catch (Exception $e) {
    if (!headers_sent()) {
        header('Content-Type: application/json; charset=UTF-8');
    }
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'message' => $e->getMessage(),
    ]);
}
