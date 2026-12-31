<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
* License, v. 2.0. If a copy of the MPL was not distributed with this
* file, You can obtain one at http://mozilla.org/MPL/2.0/. */

require_once(realpath(__DIR__ . '/_require_admin_api.php'));
api_require_admin_actor(false);

$center_id = intval($_GET['center_id'] ?? 0);

if ($center_id <= 0) {
    echo json_encode([
        'success' => false,
        'message' => 'Invalid center ID'
    ]);
    exit;
}

try {
    $db = db_open();
    $stmt = $db->prepare("
        SELECT t.value as id, t.name
        FROM team t
        WHERE t.center_id = :center_id
        ORDER BY t.name ASC
    ");
    $stmt->bindParam(':center_id', $center_id, PDO::PARAM_INT);
    $stmt->execute();
    $teams = $stmt->fetchAll(PDO::FETCH_ASSOC);
    db_close($db);
    
    echo json_encode([
        'success' => true,
        'teams' => $teams
    ]);
    
} catch (Exception $e) {
    echo json_encode([
        'success' => false,
        'message' => $e->getMessage()
    ]);
}
