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

echo json_encode(team_integrity_delete_team($team_id));
