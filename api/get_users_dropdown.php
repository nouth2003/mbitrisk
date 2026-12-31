<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
* License, v. 2.0. If a copy of the MPL was not distributed with this
* file, You can obtain one at http://mozilla.org/MPL/2.0/. */

require_once(realpath(__DIR__ . '/_require_admin_api.php'));
api_require_admin_actor(false);

try {
    $db = db_open();
    $stmt = $db->prepare("
        SELECT u.value as id, u.name, u.email
        FROM user u
        WHERE u.enabled = 1
        ORDER BY u.name ASC
    ");
    $stmt->execute();
    $users = $stmt->fetchAll(PDO::FETCH_ASSOC);
    db_close($db);
    
    echo json_encode([
        'success' => true,
        'users' => $users
    ]);
    
} catch (Exception $e) {
    echo json_encode([
        'success' => false,
        'message' => $e->getMessage()
    ]);
}
