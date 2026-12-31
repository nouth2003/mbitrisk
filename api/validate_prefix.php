<?php
require_once(realpath(__DIR__ . '/_require_admin_api.php'));
api_require_admin_actor(false);

require_once(realpath(__DIR__ . '/../includes/functions.php'));

$prefix = isset($_GET['prefix']) ? trim($_GET['prefix']) : '';
$check_name = isset($_GET['check_name']) ? trim($_GET['check_name']) : '';
$center_id = isset($_GET['center_id']) ? (int)$_GET['center_id'] : 0;

$db = db_open();

try {
    if ($prefix !== '') {
        if (!preg_match('/^[A-Z0-9]+$/', $prefix)) {
            echo json_encode(['valid' => false, 'message' => 'Prefix must contain only uppercase letters and numbers']);
            exit;
        }

        if (strlen($prefix) > 10) {
            echo json_encode(['valid' => false, 'message' => 'Prefix must be 10 characters or less']);
            exit;
        }

        $stmt = $db->prepare('SELECT id FROM centers WHERE prefix = ? AND id != ?');
        $stmt->execute([$prefix, $center_id]);

        if ($stmt->fetch()) {
            echo json_encode(['valid' => false, 'message' => 'Prefix already exists']);
            exit;
        }

        echo json_encode(['valid' => true, 'message' => 'Prefix is valid']);
        exit;
    }

    if ($check_name !== '') {
        $stmt = $db->prepare('SELECT id FROM centers WHERE name = ? AND id != ?');
        $stmt->execute([$check_name, $center_id]);

        if ($stmt->fetch()) {
            echo json_encode(['valid' => false, 'message' => 'Center name already exists']);
            exit;
        }

        echo json_encode(['valid' => true, 'message' => 'Center name is valid']);
        exit;
    }

    echo json_encode(['valid' => false, 'message' => 'No validation parameters provided']);
} catch (Exception $e) {
    echo json_encode(['valid' => false, 'message' => 'Validation error: ' . $e->getMessage()]);
}

db_close($db);
