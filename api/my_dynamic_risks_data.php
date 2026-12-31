<?php
// Simple API endpoint for my dynamic risks data
header('Content-Type: application/json');

// Unified API security middleware
require_once(realpath(__DIR__ . '/../includes/api_secure_full.php'));
$user_id = api_secure_init(false); // GET request, skip CSRF

// Get user ID from GET parameter or default to 10
$user_id = isset($_GET['user_id']) ? (int)$_GET['user_id'] : 10;

// Mock data for testing (in real implementation, this would query the database)
$mock_risks_count = [
    10 => 5,  // User 10 has 5 risks
    1 => 3,   // User 1 has 3 risks
    2 => 7,   // User 2 has 7 risks
];

$count = $mock_risks_count[$user_id] ?? 0;

// Return results
echo json_encode([
    'success' => true,
    'user_id' => $user_id,
    'count' => $count,
    'message' => 'User filtering applied: owner or submitted_by (mock data)',
    'note' => 'This is mock data for testing. In production, this would query the actual database.'
]);
?>
