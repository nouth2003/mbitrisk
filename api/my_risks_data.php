<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

header('Content-Type: application/json');

require_once(realpath(__DIR__ . '/../includes/api_secure_full.php'));
require_once(realpath(__DIR__ . '/../includes/functions.php'));
require_once(realpath(__DIR__ . '/../includes/risk_calculation.php'));

$actor_id = api_secure_init(false);
api_guard_my_risk_views();

$status = isset($_GET['status']) ? (int) $_GET['status'] : 0;

$scope = get_risk_scope_query_fragment($actor_id, 'r');
$where_parts = ['1=1'];
if ($scope['condition'] !== '1=1') {
    $where_parts[] = $scope['condition'];
}

if ($status === 1) {
    $where_parts[] = "r.status = 'Closed'";
} elseif ($status !== 2) {
    $where_parts[] = "r.status != 'Closed'";
}

$where_clause = 'WHERE ' . implode(' AND ', $where_parts);

try {
    $db = db_open();
    $sql = "
        SELECT
            r.id,
            r.status,
            r.subject,
            r.submission_date,
            r.last_update,
            r.review_date,
            r.category,
            r.source,
            r.project_id,
            r.submitted_by,
            r.owner,
            rs.calculated_risk,
            rs.current_risk,
            rs.target_risk AS residual_risk_new,
            rs.CLASSIC_likelihood,
            rs.CLASSIC_impact,
            c.name AS category_name,
            s.name AS source_name,
            p.name AS project_name,
            u1.name AS owner_name,
            u2.name AS submitted_by_name
        FROM risks r
        LEFT JOIN risk_scoring rs ON r.id = rs.id
        LEFT JOIN category c ON r.category = c.value
        LEFT JOIN source s ON r.source = s.value
        LEFT JOIN projects p ON r.project_id = p.value
        LEFT JOIN user u1 ON r.owner = u1.value
        LEFT JOIN user u2 ON r.submitted_by = u2.value
        {$where_clause}
        ORDER BY r.id DESC
    ";
    $stmt = $db->query($sql);
    $risks = $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
    db_close($db);

    risk_calculation_apply_ssot_to_risk_rows($risks);

    echo json_encode([
        'success' => true,
        'user_id' => $actor_id,
        'count' => count($risks),
        'risks' => $risks,
    ]);
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => $e->getMessage(),
    ]);
}
