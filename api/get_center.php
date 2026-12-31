<?php
require_once(realpath(__DIR__ . '/_require_admin_api.php'));
api_require_admin_actor(false);

require_once(realpath(__DIR__ . '/../includes/functions.php'));

$center_id = isset($_GET['center_id']) ? (int)$_GET['center_id'] : 0;

if ($center_id <= 0) {
    echo json_encode(['success' => false, 'message' => 'Invalid center ID']);
    exit;
}

$db = db_open();

try {
    $stmt = $db->prepare('SELECT * FROM centers WHERE id = ?');
    $stmt->execute([$center_id]);
    $center = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$center) {
        echo json_encode(['success' => false, 'message' => 'Center not found']);
        exit;
    }

    $stmt = $db->prepare('SELECT value FROM team WHERE center_id = ?');
    $stmt->execute([$center_id]);
    $team_ids = $stmt->fetchAll(PDO::FETCH_COLUMN);

    echo json_encode([
        'success' => true,
        'center' => [
            'id' => (int)$center['id'],
            'name' => $center['name'],
            'prefix' => $center['prefix'],
            'unit_type' => $center['unit_type'] ?? 'CENTER',
            'parent_center_id' => isset($center['parent_center_id']) ? (int)$center['parent_center_id'] : 0,
            'team_ids' => $team_ids,
        ],
    ]);
} catch (Exception $e) {
    echo json_encode(['success' => false, 'message' => 'Error loading center: ' . $e->getMessage()]);
}

db_close($db);
