<?php
require_once(realpath(__DIR__ . '/_require_admin_api.php'));
api_require_admin_actor(true);

require_once(realpath(__DIR__ . '/../includes/functions.php'));
require_once(realpath(__DIR__ . '/../includes/team_integrity.php'));

// Only allow POST requests
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['success' => false, 'message' => 'Invalid request method']);
    exit;
}

$team_id = isset($_POST['team_id']) ? (int)$_POST['team_id'] : 0;
$team_name = isset($_POST['team_name']) ? trim((string)$_POST['team_name']) : '';
$center_id = isset($_POST['center_id']) ? (int)$_POST['center_id'] : 0;
$prefix_provided = array_key_exists('prefix', $_POST);
$prefix = $prefix_provided ? trim((string)$_POST['prefix']) : null;

$result = team_integrity_update_team($team_id, $team_name, $center_id, $prefix, $prefix_provided);
echo json_encode($result);
