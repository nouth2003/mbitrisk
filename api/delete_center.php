<?php
require_once(realpath(__DIR__ . '/_require_admin_api.php'));
$current_user_id = api_require_admin_actor(true);

require_once(realpath(__DIR__ . '/../includes/functions.php'));

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['success' => false, 'message' => 'Invalid request method']);
    exit;
}

$center_id = isset($_POST['center_id']) ? (int)$_POST['center_id'] : 0;

if ($center_id <= 0) {
    echo json_encode(['success' => false, 'message' => 'Invalid center ID']);
    exit;
}

$db = db_open();

try {
    $stmt = $db->prepare('SELECT id, name FROM centers WHERE id = ?');
    $stmt->execute([$center_id]);
    $center = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$center) {
        echo json_encode(['success' => false, 'message' => 'Center not found']);
        exit;
    }

    // A Division/BLOCK cannot be deleted while child Centers reference it.
    $stmt = $db->prepare('SELECT COUNT(*) FROM centers WHERE parent_center_id = ?');
    $stmt->execute([$center_id]);
    $child_count = (int)$stmt->fetchColumn();

    if ($child_count > 0) {
        echo json_encode(['success' => false, 'message' => 'Cannot delete center: it has ' . $child_count . ' child Center(s). Please reassign or remove them first.']);
        exit;
    }

    $stmt = $db->prepare('SELECT COUNT(*) FROM team WHERE center_id = ?');
    $stmt->execute([$center_id]);
    $team_count = (int)$stmt->fetchColumn();

    if ($team_count > 0) {
        echo json_encode(['success' => false, 'message' => 'Cannot delete center: it has ' . $team_count . ' team(s) assigned. Please reassign or remove teams first.']);
        exit;
    }

    $stmt = $db->prepare('SELECT COUNT(*) FROM risks WHERE center_id = ?');
    $stmt->execute([$center_id]);
    $risk_count = (int)$stmt->fetchColumn();

    if ($risk_count > 0) {
        echo json_encode(['success' => false, 'message' => 'Cannot delete center: it has ' . $risk_count . ' risk(s) assigned. Please reassign or remove risks first.']);
        exit;
    }

    $stmt = $db->prepare('SELECT COUNT(*) FROM risk_review_cycles WHERE center_id = ?');
    $stmt->execute([$center_id]);
    $cycle_count = (int)$stmt->fetchColumn();

    if ($cycle_count > 0) {
        echo json_encode(['success' => false, 'message' => 'Cannot delete center: it is used in ' . $cycle_count . ' review cycle(s).']);
        exit;
    }

    $stmt = $db->prepare('DELETE FROM centers WHERE id = ?');
    $stmt->execute([$center_id]);

    if ($stmt->rowCount() > 0) {
        if (function_exists('log_center_management')) {
            log_center_management($current_user_id, 'delete', $center_id, $center['name']);
        }
        echo json_encode(['success' => true, 'message' => 'Center deleted successfully']);
    } else {
        echo json_encode(['success' => false, 'message' => 'Failed to delete center']);
    }
} catch (Exception $e) {
    echo json_encode(['success' => false, 'message' => 'Error deleting center: ' . $e->getMessage()]);
}

db_close($db);
