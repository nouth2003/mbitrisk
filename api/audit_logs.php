<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * Audit Logs API
 * 
 * Provides JSON API for accessing audit logs
 * Supports filtering by user_id, action, and date range
 */

header('Content-Type: application/json');

// Unified API security middleware
require_once(realpath(__DIR__ . '/../includes/api_secure_full.php'));
require_once(realpath(__DIR__ . '/../includes/audit_log.php'));

// Initialize security (GET request, skip CSRF)
$user_id = api_secure_init(false);

// Check RBAC - GLOBAL_ADMIN or CENTER_DIRECTOR required
$db = db_open();
$stmt = $db->prepare("
    SELECT role FROM rbac_assignments 
    WHERE user_id = :user_id 
    AND role IN ('GLOBAL_ADMIN', 'CENTER_DIRECTOR') 
    LIMIT 1
");
$stmt->bindParam(':user_id', $user_id, PDO::PARAM_INT);
$stmt->execute();
$has_access = $stmt->fetch() !== false;
db_close($db);

if (!$has_access) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Forbidden: GLOBAL_ADMIN or CENTER_DIRECTOR role required']);
    exit;
}

// Get query parameters
$filter_user_id = isset($_GET['user_id']) ? (int)$_GET['user_id'] : null;
$filter_action = isset($_GET['action']) ? trim($_GET['action']) : null;
$date_from = isset($_GET['date_from']) ? trim($_GET['date_from']) : null;
$date_to = isset($_GET['date_to']) ? trim($_GET['date_to']) : null;
$limit = isset($_GET['limit']) ? min(1000, max(1, (int)$_GET['limit'])) : 100;
$offset = isset($_GET['offset']) ? max(0, (int)$_GET['offset']) : 0;

try {
    $db = db_open();
    
    // Build WHERE clause
    $where_conditions = [];
    $params = [];
    
    if ($filter_user_id) {
        $where_conditions[] = "al.user_id = :user_id";
        $params[':user_id'] = $filter_user_id;
    }
    
    if ($filter_action) {
        $where_conditions[] = "al.log_type LIKE :action";
        $params[':action'] = "%{$filter_action}%";
    }
    
    if ($date_from) {
        $where_conditions[] = "al.timestamp >= :date_from";
        $params[':date_from'] = $date_from;
    }
    
    if ($date_to) {
        $where_conditions[] = "al.timestamp <= :date_to";
        $params[':date_to'] = $date_to;
    }
    
    $where_clause = !empty($where_conditions) ? 'WHERE ' . implode(' AND ', $where_conditions) : '';
    
    // Get total count
    $count_sql = "SELECT COUNT(*) as count FROM audit_log al {$where_clause}";
    $stmt = $db->prepare($count_sql);
    foreach ($params as $key => $value) {
        $stmt->bindValue($key, $value);
    }
    $stmt->execute();
    $total_count = $stmt->fetch(PDO::FETCH_ASSOC)['count'];
    
    // Get logs
    $sql = "
        SELECT al.*, u.name as user_name
        FROM audit_log al
        LEFT JOIN user u ON al.user_id = u.value
        {$where_clause}
        ORDER BY al.timestamp DESC
        LIMIT :limit OFFSET :offset
    ";
    $stmt = $db->prepare($sql);
    foreach ($params as $key => $value) {
        $stmt->bindValue($key, $value);
    }
    $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
    $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    $stmt->execute();
    $logs = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    db_close($db);
    
    echo json_encode([
        'success' => true,
        'data' => $logs,
        'pagination' => [
            'total' => (int)$total_count,
            'limit' => $limit,
            'offset' => $offset,
            'has_more' => ($offset + $limit) < $total_count
        ]
    ], JSON_PRETTY_PRINT);
    
} catch (Exception $e) {
    if (isset($db)) {
        db_close($db);
    }
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Error: ' . $e->getMessage()]);
}
