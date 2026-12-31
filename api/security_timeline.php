<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
* License, v. 2.0. If a copy of the MPL was not distributed with this
* file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * Security Timeline API
 * Merges risk_access_log, rbac_audit_log, and anomaly_log into chronological events
 */

header('Content-Type: application/json; charset=utf-8');

// Load required files
require_once(realpath(__DIR__ . '/../includes/functions.php'));

// Unified API security middleware
require_once(realpath(__DIR__ . '/../includes/api_secure_full.php'));
$user_id = api_secure_init(false); // GET request, skip CSRF

// Get request parameters
$user_id = isset($_GET['user_id']) ? (int)$_GET['user_id'] : 0;
$limit = isset($_GET['limit']) ? min(100, max(1, (int)$_GET['limit'])) : 50;
$offset = isset($_GET['offset']) ? max(0, (int)$_GET['offset']) : 0;
$event_types = isset($_GET['event_types']) ? explode(',', $_GET['event_types']) : ['access', 'rbac', 'anomaly'];
$date_from = isset($_GET['date_from']) ? $_GET['date_from'] : '';
$date_to = isset($_GET['date_to']) ? $_GET['date_to'] : '';

$response = [
    'success' => false,
    'data' => null,
    'error' => null
];

try {
    $db = db_open();
    $events = [];

    // Get risk access events
    if (in_array('access', $event_types)) {
        $where_conditions = [];
        $params = [];
        
        if ($user_id > 0) {
            $where_conditions[] = "user_id = :user_id";
            $params[':user_id'] = $user_id;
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
        
        $query = "
            SELECT 
                id,
                'access' as event_type,
                user_id,
                risk_id,
                risk_code,
                action as event_action,
                granted,
                reason,
                metadata,
                created_at
            FROM risk_access_log
            $where_clause
            ORDER BY created_at DESC
            LIMIT :limit OFFSET :offset
        ";
        
        $stmt = $db->prepare($query);
        foreach ($params as $key => $value) {
            $stmt->bindValue($key, $value);
        }
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();
        $access_events = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
        foreach ($access_events as $event) {
            $events[] = [
                'id' => 'A-' . $event['id'],
                'event_type' => 'access',
                'user_id' => $event['user_id'],
                'risk_id' => $event['risk_id'],
                'risk_code' => $event['risk_code'],
                'action' => $event['event_action'],
                'granted' => (bool)$event['granted'],
                'reason' => $event['reason'],
                'metadata' => json_decode($event['metadata'], true),
                'timestamp' => $event['created_at']
            ];
        }
    }

    // Get RBAC audit events
    if (in_array('rbac', $event_types)) {
        $where_conditions = [];
        $params = [];
        
        if ($user_id > 0) {
            $where_conditions[] = "user_id = :user_id";
            $params[':user_id'] = $user_id;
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
        
        $query = "
            SELECT 
                id,
                'rbac' as event_type,
                user_id,
                action as event_action,
                result,
                metadata,
                created_at
            FROM rbac_audit_log
            $where_clause
            ORDER BY created_at DESC
            LIMIT :limit OFFSET :offset
        ";
        
        $stmt = $db->prepare($query);
        foreach ($params as $key => $value) {
            $stmt->bindValue($key, $value);
        }
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();
        $rbac_events = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
        foreach ($rbac_events as $event) {
            $events[] = [
                'id' => 'R-' . $event['id'],
                'event_type' => 'rbac',
                'user_id' => $event['user_id'],
                'action' => $event['event_action'],
                'result' => $event['result'],
                'metadata' => json_decode($event['metadata'], true),
                'timestamp' => $event['created_at']
            ];
        }
    }

    // Get anomaly events
    if (in_array('anomaly', $event_types)) {
        $where_conditions = [];
        $params = [];
        
        if ($user_id > 0) {
            $where_conditions[] = "user_id = :user_id";
            $params[':user_id'] = $user_id;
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
        
        $query = "
            SELECT 
                id,
                'anomaly' as event_type,
                user_id,
                anomaly_type,
                severity,
                description,
                metadata,
                created_at
            FROM anomaly_log
            $where_clause
            ORDER BY created_at DESC
            LIMIT :limit OFFSET :offset
        ";
        
        $stmt = $db->prepare($query);
        foreach ($params as $key => $value) {
            $stmt->bindValue($key, $value);
        }
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();
        $anomaly_events = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
        foreach ($anomaly_events as $event) {
            $events[] = [
                'id' => 'N-' . $event['id'],
                'event_type' => 'anomaly',
                'user_id' => $event['user_id'],
                'anomaly_type' => $event['anomaly_type'],
                'severity' => $event['severity'],
                'description' => $event['description'],
                'metadata' => json_decode($event['metadata'], true),
                'timestamp' => $event['created_at']
            ];
        }
    }

    db_close($db);

    // Sort all events by timestamp (most recent first)
    usort($events, function($a, $b) {
        return strtotime($b['timestamp']) - strtotime($a['timestamp']);
    });

    // Apply pagination to merged events
    $total_events = count($events);
    $events = array_slice($events, $offset, $limit);

    $response['success'] = true;
    $response['data'] = [
        'events' => $events,
        'total' => $total_events,
        'limit' => $limit,
        'offset' => $offset,
        'has_more' => ($offset + $limit) < $total_events
    ];

} catch (Exception $e) {
    $response['error'] = $e->getMessage();
    error_log("Security timeline API error: " . $e->getMessage());
}

// Output JSON response
echo json_encode($response, JSON_PRETTY_PRINT);
?>
