<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
* License, v. 2.0. If a copy of the MPL was not distributed with this
* file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * Anomaly Detection API Endpoint
 * Provides JSON API for accessing anomaly data
 */

header('Content-Type: application/json; charset=utf-8');

// Load required files
require_once(realpath(__DIR__ . '/../includes/functions.php'));
require_once(realpath(__DIR__ . '/../includes/anomaly.php'));

// Unified API security middleware
require_once(realpath(__DIR__ . '/../includes/api_secure_full.php'));
$user_id = api_secure_init(false); // GET request, skip CSRF

// Get request parameters
$action = isset($_GET['action']) ? $_GET['action'] : 'list';

// Parse query parameters
$user_id = isset($_GET['user_id']) ? (int)$_GET['user_id'] : 0;
$severity = isset($_GET['severity']) ? $_GET['severity'] : '';
$type = isset($_GET['type']) ? $_GET['type'] : '';
$date_from = isset($_GET['date_from']) ? $_GET['date_from'] : '';
$date_to = isset($_GET['date_to']) ? $_GET['date_to'] : '';
$limit = isset($_GET['limit']) ? min(100, max(1, (int)$_GET['limit'])) : 50;
$offset = isset($_GET['offset']) ? max(0, (int)$_GET['offset']) : 0;

$response = [
    'success' => false,
    'data' => null,
    'error' => null
];

try {
    switch ($action) {
        case 'list':
            // List anomalies with filters
            $anomalies = get_anomalies($user_id, $severity, $type, $date_from, $date_to, $limit, $offset);
            
            // Get total count for pagination
            $db = db_open();
            $where_conditions = [];
            $params = [];
            
            if ($user_id > 0) {
                $where_conditions[] = "user_id = :user_id";
                $params[':user_id'] = $user_id;
            }
            if (!empty($severity)) {
                $where_conditions[] = "severity = :severity";
                $params[':severity'] = $severity;
            }
            if (!empty($type)) {
                $where_conditions[] = "anomaly_type = :type";
                $params[':type'] = $type;
            }
            if (!empty($date_from)) {
                $where_conditions[] = "created_at >= :date_from";
                $params[':date_from'] = $date_from . ' 00:00:00';
            }
            if (!empty($date_to)) {
                $where_conditions[] = "created_at <= :date_to";
                $params[':date_to'] = $date_to . ' 23:59:59';
            }
            
            $where_clause = !empty($where_conditions) ? 'WHERE ' . implode(' AND ', $where_conditions) : '';
            $count_query = "SELECT COUNT(*) FROM anomaly_log $where_clause";
            $stmt = $db->prepare($count_query);
            foreach ($params as $key => $value) {
                $stmt->bindValue($key, $value);
            }
            $stmt->execute();
            $total_count = $stmt->fetchColumn();
            db_close($db);
            
            $response['success'] = true;
            $response['data'] = [
                'anomalies' => $anomalies,
                'total' => (int)$total_count,
                'limit' => $limit,
                'offset' => $offset,
                'has_more' => ($offset + $limit) < $total_count
            ];
            break;
            
        case 'stats':
            // Get anomaly statistics
            $stats = get_anomaly_stats();
            $response['success'] = true;
            $response['data'] = $stats;
            break;
            
        case 'detect':
            // Manually trigger anomaly detection for a user
            if ($user_id <= 0) {
                $response['error'] = 'user_id is required for detect action';
            } else {
                $anomalies = detect_anomalies($user_id);
                $response['success'] = true;
                $response['data'] = [
                    'user_id' => $user_id,
                    'anomalies_detected' => count($anomalies),
                    'anomalies' => $anomalies
                ];
            }
            break;
            
        default:
            $response['error'] = 'Invalid action. Use: list, stats, or detect';
    }
} catch (Exception $e) {
    $response['error'] = $e->getMessage();
    error_log("Anomaly API error: " . $e->getMessage());
}

// Output JSON response
echo json_encode($response, JSON_PRETTY_PRINT);
?>
