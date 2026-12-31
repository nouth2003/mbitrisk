<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
* License, v. 2.0. If a copy of the MPL was not distributed with this
* file, You can obtain one at http://mozilla.org/MPL/2.0/. */

require_once(realpath(__DIR__ . '/_require_admin_api.php'));
api_require_admin_actor(false);

$query = trim($_GET['q'] ?? '');
$page = intval($_GET['page'] ?? 1);
$per_page = intval($_GET['per_page'] ?? 20);

if (strlen($query) < 2) {
    echo json_encode([
        'success' => false,
        'message' => 'Query must be at least 2 characters'
    ]);
    exit;
}

if ($page < 1) $page = 1;
if ($per_page < 1 || $per_page > 100) $per_page = 20;

$offset = ($page - 1) * $per_page;

try {
    $db = db_open();
    
    // Get total count
    $stmt = $db->prepare("
        SELECT COUNT(*) as total
        FROM user u
        WHERE u.name LIKE :query 
           OR u.email LIKE :query
    ");
    $searchParam = '%' . $query . '%';
    $stmt->bindParam(':query', $searchParam, PDO::PARAM_STR);
    $stmt->execute();
    $total = $stmt->fetch(PDO::FETCH_ASSOC)['total'];
    
    // Get paginated users
    $stmt = $db->prepare("
        SELECT u.value as id, u.name, u.email, u.enabled
        FROM user u
        WHERE u.name LIKE :query 
           OR u.email LIKE :query
        ORDER BY u.name ASC
        LIMIT :per_page OFFSET :offset
    ");
    $stmt->bindParam(':query', $searchParam, PDO::PARAM_STR);
    $stmt->bindParam(':per_page', $per_page, PDO::PARAM_INT);
    $stmt->bindParam(':offset', $offset, PDO::PARAM_INT);
    $stmt->execute();
    $users = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    require_once realpath(__DIR__ . '/../includes/rbac_scope.php');
    foreach ($users as &$user) {
        $assignments = get_user_assignments((int) $user['id']);
        $user['roles'] = [];
        foreach ($assignments as $a) {
            $entry = [
                'role' => $a['role'] ?? '',
                'scope_type' => $a['scope_type'] ?? '',
                'center_name' => null,
                'team_name' => null,
            ];
            if (!empty($a['center_id'])) {
                $c = $db->prepare('SELECT name FROM centers WHERE id = :id LIMIT 1');
                $c->execute([':id' => (int) $a['center_id']]);
                $entry['center_name'] = $c->fetchColumn() ?: null;
            }
            if (!empty($a['team_id'])) {
                $t = $db->prepare('SELECT name FROM team WHERE value = :id LIMIT 1');
                $t->execute([':id' => (int) $a['team_id']]);
                $entry['team_name'] = $t->fetchColumn() ?: null;
            }
            $user['roles'][] = $entry;
        }
    }
    unset($user);
    
    db_close($db);
    
    echo json_encode([
        'success' => true,
        'users' => $users,
        'pagination' => [
            'page' => $page,
            'per_page' => $per_page,
            'total' => $total,
            'total_pages' => ceil($total / $per_page)
        ]
    ]);
    
} catch (Exception $e) {
    echo json_encode([
        'success' => false,
        'message' => $e->getMessage()
    ]);
}
