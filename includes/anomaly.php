<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
* License, v. 2.0. If a copy of the MPL was not distributed with this
* file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/***********************************************
 * ANOMALY DETECTION ENGINE FOR RBAC SYSTEM *
 ***********************************************/

/**
 * Check if anomaly is a duplicate within time window
 *
 * @param int $user_id User ID
 * @param string $type Anomaly type
 * @param int $time_window_minutes Time window in minutes (default: 5)
 * @return bool True if duplicate exists, false otherwise
 */
function is_duplicate_anomaly($user_id, $type, $time_window_minutes = 5) {
    try {
        $db = db_open();
        $stmt = $db->prepare("
            SELECT COUNT(*) as count
            FROM anomaly_log
            WHERE user_id = :user_id
            AND anomaly_type = :type
            AND created_at >= DATE_SUB(NOW(), INTERVAL :minutes MINUTE)
        ");
        $stmt->bindParam(':user_id', $user_id, PDO::PARAM_INT);
        $stmt->bindParam(':type', $type, PDO::PARAM_STR);
        $stmt->bindParam(':minutes', $time_window_minutes, PDO::PARAM_INT);
        $stmt->execute();
        $result = $stmt->fetch(PDO::FETCH_ASSOC);
        db_close($db);

        return $result['count'] > 0;
    } catch (Exception $e) {
        error_log("Error checking duplicate anomaly: " . $e->getMessage());
        return false;
    }
}

/**
 * Log anomaly to database with deduplication
 *
 * @param int $user_id User ID
 * @param string $type Anomaly type (HIGH_FREQUENCY, MULTIPLE_DENIED, ROLE_CHANGE_ACCESS, CROSS_SCOPE, UNKNOWN_PATTERN)
 * @param string $severity Severity (LOW, MEDIUM, HIGH, CRITICAL)
 * @param string $description Description of the anomaly
 * @param array $metadata Additional metadata (counts, timestamps, risk_id, etc.)
 * @return bool True if logging succeeded, false otherwise
 */
function log_anomaly($user_id, $type, $severity, $description, $metadata = []) {
    // Check for duplicate within 5 minutes
    if (is_duplicate_anomaly($user_id, $type, 5)) {
        return false; // Skip duplicate
    }

    try {
        $db = db_open();

        $stmt = $db->prepare("
            INSERT INTO anomaly_log (user_id, anomaly_type, severity, description, metadata)
            VALUES (:user_id, :type, :severity, :description, :metadata)
        ");

        $stmt->bindParam(':user_id', $user_id, PDO::PARAM_INT);
        $stmt->bindParam(':type', $type, PDO::PARAM_STR);
        $stmt->bindParam(':severity', $severity, PDO::PARAM_STR);
        $stmt->bindParam(':description', $description, PDO::PARAM_STR);
        $stmt->bindValue(':metadata', json_encode($metadata), PDO::PARAM_STR);

        $result = $stmt->execute();
        db_close($db);

        // Update user risk state after logging anomaly
        if ($result) {
            update_user_risk_state($user_id);
            
            // Trigger alert for CRITICAL anomalies
            if ($severity === 'CRITICAL') {
                trigger_critical_alert($user_id, [
                    'type' => $type,
                    'severity' => $severity,
                    'description' => $description,
                    'metadata' => $metadata
                ]);
            }
        }

        return $result;
    } catch (Exception $e) {
        // Log error but don't break the application
        error_log("Failed to log anomaly: " . $e->getMessage());
        return false;
    }
}

/**
 * Detect anomalies for a user based on recent access patterns
 *
 * @param int $user_id User ID to check for anomalies
 * @return array Array of detected anomalies
 */
function detect_anomalies($user_id) {
    $anomalies = [];
    
    if ($user_id <= 0) {
        return $anomalies;
    }

    try {
        $db = db_open();

        // Rule 1: HIGH FREQUENCY ACCESS
        // If > 30 requests in 1 minute → HIGH
        $anomaly = check_high_frequency_access($db, $user_id);
        if ($anomaly) {
            $anomalies[] = $anomaly;
        }

        // Rule 2: MULTIPLE DENIED ACCESS
        // If > 10 denied in 5 minutes → MEDIUM
        $anomaly = check_multiple_denied_access($db, $user_id);
        if ($anomaly) {
            $anomalies[] = $anomaly;
        }

        // Rule 3: ACCESS SPIKE AFTER ROLE CHANGE
        // If access within 5 minutes after RBAC change → HIGH
        $anomaly = check_role_change_access($db, $user_id);
        if ($anomaly) {
            $anomalies[] = $anomaly;
        }

        // Rule 4: CROSS SCOPE ACCESS ATTEMPT
        // If denied due to scope mismatch → MEDIUM
        $anomaly = check_cross_scope_access($db, $user_id);
        if ($anomaly) {
            $anomalies[] = $anomaly;
        }

        // Rule 5: UNKNOWN PATTERN (baseline - per user)
        // If access count > avg * 3 → LOW
        $anomaly = check_unknown_pattern($db, $user_id);
        if ($anomaly) {
            $anomalies[] = $anomaly;
        }

        db_close($db);

        // Run correlation engine
        $correlated_anomalies = correlate_anomalies($anomalies);
        $anomalies = array_merge($anomalies, $correlated_anomalies);

        // Log all detected anomalies
        foreach ($anomalies as $anomaly) {
            log_anomaly(
                $user_id,
                $anomaly['type'],
                $anomaly['severity'],
                $anomaly['description'],
                $anomaly['metadata']
            );
        }

    } catch (Exception $e) {
        error_log("Error detecting anomalies: " . $e->getMessage());
    }

    return $anomalies;
}

/**
 * Rule 1: Check for high frequency access
 * > 30 requests in 1 minute → HIGH
 */
function check_high_frequency_access($db, $user_id) {
    $stmt = $db->prepare("
        SELECT COUNT(*) as count
        FROM risk_access_log
        WHERE user_id = :user_id
        AND created_at >= DATE_SUB(NOW(), INTERVAL 1 MINUTE)
    ");
    $stmt->bindParam(':user_id', $user_id, PDO::PARAM_INT);
    $stmt->execute();
    $result = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($result['count'] > 30) {
        return [
            'type' => 'HIGH_FREQUENCY',
            'severity' => 'HIGH',
            'description' => "High frequency access detected: {$result['count']} requests in 1 minute",
            'metadata' => [
                'request_count' => (int)$result['count'],
                'time_window' => '1 minute',
                'threshold' => 30
            ]
        ];
    }

    return null;
}

/**
 * Rule 2: Check for multiple denied access
 * > 10 denied in 5 minutes → MEDIUM
 */
function check_multiple_denied_access($db, $user_id) {
    $stmt = $db->prepare("
        SELECT COUNT(*) as count
        FROM risk_access_log
        WHERE user_id = :user_id
        AND granted = 0
        AND created_at >= DATE_SUB(NOW(), INTERVAL 5 MINUTE)
    ");
    $stmt->bindParam(':user_id', $user_id, PDO::PARAM_INT);
    $stmt->execute();
    $result = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($result['count'] > 10) {
        return [
            'type' => 'MULTIPLE_DENIED',
            'severity' => 'MEDIUM',
            'description' => "Multiple denied access detected: {$result['count']} denied requests in 5 minutes",
            'metadata' => [
                'denied_count' => (int)$result['count'],
                'time_window' => '5 minutes',
                'threshold' => 10
            ]
        ];
    }

    return null;
}

/**
 * Rule 3: Check for access spike after role change
 * Access within 5 minutes after RBAC change → HIGH
 */
function check_role_change_access($db, $user_id) {
    // Get most recent RBAC change for this user
    $stmt = $db->prepare("
        SELECT created_at
        FROM rbac_audit_log
        WHERE user_id = :user_id
        AND action IN ('role_add', 'role_remove', 'scope_change')
        ORDER BY created_at DESC
        LIMIT 1
    ");
    $stmt->bindParam(':user_id', $user_id, PDO::PARAM_INT);
    $stmt->execute();
    $rbac_change = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($rbac_change) {
        // Check if there's any access within 5 minutes after the RBAC change
        $stmt = $db->prepare("
            SELECT COUNT(*) as count
            FROM risk_access_log
            WHERE user_id = :user_id
            AND created_at >= :rbac_change_time
            AND created_at <= DATE_ADD(:rbac_change_time, INTERVAL 5 MINUTE)
        ");
        $stmt->bindParam(':user_id', $user_id, PDO::PARAM_INT);
        $stmt->bindValue(':rbac_change_time', $rbac_change['created_at'], PDO::PARAM_STR);
        $stmt->execute();
        $result = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($result['count'] > 0) {
            return [
                'type' => 'ROLE_CHANGE_ACCESS',
                'severity' => 'HIGH',
                'description' => "Access spike detected after RBAC change: {$result['count']} accesses within 5 minutes",
                'metadata' => [
                    'access_count' => (int)$result['count'],
                    'rbac_change_time' => $rbac_change['created_at'],
                    'time_window' => '5 minutes'
                ]
            ];
        }
    }

    return null;
}

/**
 * Rule 4: Check for cross scope access attempts
 * Denied due to scope mismatch → MEDIUM
 */
function check_cross_scope_access($db, $user_id) {
    $stmt = $db->prepare("
        SELECT COUNT(*) as count
        FROM risk_access_log
        WHERE user_id = :user_id
        AND granted = 0
        AND reason = 'scope_mismatch'
        AND created_at >= DATE_SUB(NOW(), INTERVAL 1 HOUR)
    ");
    $stmt->bindParam(':user_id', $user_id, PDO::PARAM_INT);
    $stmt->execute();
    $result = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($result['count'] > 0) {
        return [
            'type' => 'CROSS_SCOPE',
            'severity' => 'MEDIUM',
            'description' => "Cross scope access attempts detected: {$result['count']} scope mismatch denials in 1 hour",
            'metadata' => [
                'scope_mismatch_count' => (int)$result['count'],
                'time_window' => '1 hour'
            ]
        ];
    }

    return null;
}

/**
 * Rule 5: Check for unknown pattern (baseline - per user)
 * Access count > avg * 3 → LOW
 */
function check_unknown_pattern($db, $user_id) {
    // Get user's average hourly access over the last 7 days (per-user baseline)
    $stmt = $db->prepare("
        SELECT 
            COUNT(*) as total_count,
            COUNT(DISTINCT HOUR(created_at)) as hours_with_access
        FROM risk_access_log
        WHERE user_id = :user_id
        AND created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)
    ");
    $stmt->bindParam(':user_id', $user_id, PDO::PARAM_INT);
    $stmt->execute();
    $result = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($result['hours_with_access'] > 0) {
        $avg_per_hour = $result['total_count'] / (7 * 24); // 7 days * 24 hours

        // Get current hour access count
        $stmt = $db->prepare("
            SELECT COUNT(*) as current_hour_count
            FROM risk_access_log
            WHERE user_id = :user_id
            AND created_at >= DATE_SUB(NOW(), INTERVAL 1 HOUR)
        ");
        $stmt->bindParam(':user_id', $user_id, PDO::PARAM_INT);
        $stmt->execute();
        $current_result = $stmt->fetch(PDO::FETCH_ASSOC);

        // Only trigger if average is meaningful (> 0) and current is > 3x average
        if ($avg_per_hour > 0 && $current_result['current_hour_count'] > ($avg_per_hour * 3)) {
            return [
                'type' => 'UNKNOWN_PATTERN',
                'severity' => 'LOW',
                'description' => "Unusual access pattern detected: {$current_result['current_hour_count']} accesses in current hour vs 7-day average of " . number_format($avg_per_hour, 1),
                'metadata' => [
                    'current_hour_count' => (int)$current_result['current_hour_count'],
                    'avg_per_hour' => round($avg_per_hour, 2),
                    'multiplier' => round($current_result['current_hour_count'] / $avg_per_hour, 1),
                    'baseline_period' => '7 days'
                ]
            ];
        }
    }

    return null;
}

/**
 * Correlation engine - detect combined anomalies
 * ROLE_CHANGE_ACCESS + HIGH_FREQUENCY → CRITICAL
 */
function correlate_anomalies($anomalies) {
    $correlated = [];
    $types = array_column($anomalies, 'type');

    // Check for ROLE_CHANGE_ACCESS + HIGH_FREQUENCY combination
    if (in_array('ROLE_CHANGE_ACCESS', $types) && in_array('HIGH_FREQUENCY', $types)) {
        $correlated[] = [
            'type' => 'CORRELATED_CRITICAL',
            'severity' => 'CRITICAL',
            'description' => 'Critical correlation: Role change combined with high frequency access',
            'metadata' => [
                'combined_types' => ['ROLE_CHANGE_ACCESS', 'HIGH_FREQUENCY'],
                'correlation_type' => 'role_change_frequency'
            ]
        ];
    }

    // Check for MULTIPLE_DENIED + CROSS_SCOPE combination
    if (in_array('MULTIPLE_DENIED', $types) && in_array('CROSS_SCOPE', $types)) {
        $correlated[] = [
            'type' => 'CORRELATED_HIGH',
            'severity' => 'HIGH',
            'description' => 'High correlation: Multiple denied access combined with cross scope attempts',
            'metadata' => [
                'combined_types' => ['MULTIPLE_DENIED', 'CROSS_SCOPE'],
                'correlation_type' => 'denied_cross_scope'
            ]
        ];
    }

    return $correlated;
}

/**
 * Get user's current security state
 *
 * @param int $user_id User ID
 * @return array User security state
 */
function get_user_security_state($user_id) {
    try {
        $db = db_open();
        $stmt = $db->prepare("
            SELECT * FROM user_security_state WHERE user_id = :user_id
        ");
        $stmt->bindParam(':user_id', $user_id, PDO::PARAM_INT);
        $stmt->execute();
        $state = $stmt->fetch(PDO::FETCH_ASSOC);
        db_close($db);

        if (!$state) {
            // Initialize default state
            return [
                'user_id' => $user_id,
                'risk_level' => 'NORMAL',
                'anomaly_count' => 0,
                'last_anomaly_at' => null,
                'blocked_until' => null
            ];
        }

        return $state;
    } catch (Exception $e) {
        error_log("Error getting user security state: " . $e->getMessage());
        return ['risk_level' => 'NORMAL'];
    }
}

/**
 * Update user risk state based on anomaly frequency
 * Grace mode: Requires 2 CRITICAL anomalies within 2 minutes before blocking
 *
 * @param int $user_id User ID
 * @return bool True if updated successfully
 */
function update_user_risk_state($user_id) {
    try {
        $db = db_open();

        // Get anomaly count in last 24 hours
        $stmt = $db->prepare("
            SELECT 
                COUNT(*) as total,
                SUM(CASE WHEN severity = 'CRITICAL' THEN 1 ELSE 0 END) as critical_count,
                SUM(CASE WHEN severity = 'HIGH' THEN 1 ELSE 0 END) as high_count,
                SUM(CASE WHEN severity = 'MEDIUM' THEN 1 ELSE 0 END) as medium_count
            FROM anomaly_log
            WHERE user_id = :user_id
            AND created_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR)
        ");
        $stmt->bindParam(':user_id', $user_id, PDO::PARAM_INT);
        $stmt->execute();
        $stats = $stmt->fetch(PDO::FETCH_ASSOC);

        // Grace mode: Check if 2 CRITICAL anomalies occurred within 2 minutes
        $should_block = false;
        if ($stats['critical_count'] >= 2) {
            $stmt = $db->prepare("
                SELECT 
                    COUNT(*) as count,
                    MIN(created_at) as first_critical,
                    MAX(created_at) as last_critical
                FROM anomaly_log
                WHERE user_id = :user_id
                AND severity = 'CRITICAL'
                AND created_at >= DATE_SUB(NOW(), INTERVAL 2 MINUTE)
            ");
            $stmt->bindParam(':user_id', $user_id, PDO::PARAM_INT);
            $stmt->execute();
            $critical_stats = $stmt->fetch(PDO::FETCH_ASSOC);

            if ($critical_stats['count'] >= 2) {
                $should_block = true;
            }
        }

        // Determine risk level
        $risk_level = 'NORMAL';
        $blocked_until = null;

        if ($should_block) {
            $risk_level = 'BLOCKED';
            $blocked_until = date('Y-m-d H:i:s', strtotime('+1 hour'));
        } elseif ($stats['critical_count'] >= 1) {
            // First CRITICAL - set to HIGH but don't block (grace mode)
            $risk_level = 'HIGH';
        } elseif ($stats['high_count'] >= 3) {
            $risk_level = 'HIGH';
        } elseif ($stats['high_count'] >= 1 || $stats['medium_count'] >= 5) {
            $risk_level = 'ELEVATED';
        }

        // Check if user is currently blocked and if block has expired
        $current_state = get_user_security_state($user_id);
        if ($current_state['risk_level'] === 'BLOCKED' && $current_state['blocked_until']) {
            if (strtotime($current_state['blocked_until']) < time()) {
                // Block expired, reset to NORMAL
                $risk_level = 'NORMAL';
                $blocked_until = null;
            } else {
                // Still blocked, keep current state
                $risk_level = 'BLOCKED';
                $blocked_until = $current_state['blocked_until'];
            }
        }

        // Update or insert security state
        $stmt = $db->prepare("
            INSERT INTO user_security_state (user_id, risk_level, anomaly_count, last_anomaly_at, blocked_until)
            VALUES (:user_id, :risk_level, :anomaly_count, NOW(), :blocked_until)
            ON DUPLICATE KEY UPDATE
                risk_level = VALUES(risk_level),
                anomaly_count = VALUES(anomaly_count),
                last_anomaly_at = VALUES(last_anomaly_at),
                blocked_until = VALUES(blocked_until),
                updated_at = NOW()
        ");
        $stmt->bindParam(':user_id', $user_id, PDO::PARAM_INT);
        $stmt->bindParam(':risk_level', $risk_level, PDO::PARAM_STR);
        $stmt->bindParam(':anomaly_count', $stats['total'], PDO::PARAM_INT);
        $stmt->bindValue(':blocked_until', $blocked_until, PDO::PARAM_STR);
        $result = $stmt->execute();

        db_close($db);
        return $result;
    } catch (Exception $e) {
        error_log("Error updating user risk state: " . $e->getMessage());
        return false;
    }
}

/**
 * Check if user is currently blocked
 *
 * @param int $user_id User ID
 * @return bool True if blocked, false otherwise
 */
function is_user_blocked($user_id) {
    $state = get_user_security_state($user_id);
    
    if ($state['risk_level'] === 'BLOCKED') {
        // Check if block has expired
        if ($state['blocked_until'] && strtotime($state['blocked_until']) < time()) {
            // Block expired, update state
            update_user_risk_state($user_id);
            return false;
        }
        return true;
    }
    
    return false;
}

/**
 * Auto cleanup old anomalies (>90 days)
 *
 * @return int Number of deleted records
 */
function cleanup_old_anomalies($days = 90) {
    try {
        $db = db_open();
        $stmt = $db->prepare("
            DELETE FROM anomaly_log
            WHERE created_at < DATE_SUB(NOW(), INTERVAL :days DAY)
        ");
        $stmt->bindParam(':days', $days, PDO::PARAM_INT);
        $stmt->execute();
        $deleted = $stmt->rowCount();
        db_close($db);

        return $deleted;
    } catch (Exception $e) {
        error_log("Error cleaning up old anomalies: " . $e->getMessage());
        return 0;
    }
}

/**
 * Get access explanation for a user (WHY ACCESS ENGINE)
 * Returns risk level, reason, explanation, and evidence
 *
 * @param int $user_id User ID
 * @return array Access explanation
 */
function get_access_explanation($user_id) {
    try {
        $state = get_user_security_state($user_id);
        
        // Get latest anomalies
        $db = db_open();
        $stmt = $db->prepare("
            SELECT * FROM anomaly_log
            WHERE user_id = :user_id
            ORDER BY created_at DESC
            LIMIT 5
        ");
        $stmt->bindParam(':user_id', $user_id, PDO::PARAM_INT);
        $stmt->execute();
        $recent_anomalies = $stmt->fetchAll(PDO::FETCH_ASSOC);
        db_close($db);

        $explanation = [
            'user_id' => $user_id,
            'risk_level' => $state['risk_level'],
            'anomaly_count' => $state['anomaly_count'],
            'last_anomaly_at' => $state['last_anomaly_at'],
            'blocked_until' => $state['blocked_until'],
            'reason' => 'Normal access',
            'explanation' => 'User has normal access level with no recent security concerns.',
            'evidence' => []
        ];

        if ($state['risk_level'] === 'BLOCKED') {
            $latest_anomaly = $recent_anomalies[0] ?? null;
            $explanation['reason'] = $latest_anomaly['anomaly_type'] ?? 'Critical anomaly detected';
            $explanation['explanation'] = "User account has been temporarily blocked due to critical security anomalies. " .
                ($state['blocked_until'] ? "Block expires at: {$state['blocked_until']}" : "Contact administrator for assistance.");
        } elseif ($state['risk_level'] === 'HIGH') {
            $latest_anomaly = $recent_anomalies[0] ?? null;
            $explanation['reason'] = $latest_anomaly['anomaly_type'] ?? 'High severity anomalies';
            $explanation['explanation'] = "User has elevated risk level due to multiple high-severity security anomalies. " .
                "Monitor access patterns closely.";
        } elseif ($state['risk_level'] === 'ELEVATED') {
            $latest_anomaly = $recent_anomalies[0] ?? null;
            $explanation['reason'] = $latest_anomaly['anomaly_type'] ?? 'Medium severity anomalies';
            $explanation['explanation'] = "User has elevated risk level due to security anomalies. " .
                "Continue monitoring for escalation.";
        }

        // Add evidence
        foreach ($recent_anomalies as $anomaly) {
            $explanation['evidence'][] = [
                'anomaly_id' => $anomaly['id'],
                'type' => $anomaly['anomaly_type'],
                'severity' => $anomaly['severity'],
                'description' => $anomaly['description'],
                'timestamp' => $anomaly['created_at'],
                'metadata' => json_decode($anomaly['metadata'], true)
            ];
        }

        return $explanation;
    } catch (Exception $e) {
        error_log("Error getting access explanation: " . $e->getMessage());
        return [
            'risk_level' => 'UNKNOWN',
            'reason' => 'Error',
            'explanation' => 'Unable to determine access status due to system error.',
            'evidence' => []
        ];
    }
}

/**
 * Trigger alert for CRITICAL anomaly
 * Sends webhook or email notification (optional)
 *
 * @param int $user_id User ID
 * @param array $anomaly Anomaly details
 * @return bool True if alert sent successfully
 */
function trigger_critical_alert($user_id, $anomaly) {
    try {
        // Get webhook URL from config or environment
        $webhook_url = getenv('ANOMALY_WEBHOOK_URL');
        
        if ($webhook_url) {
            $payload = json_encode([
                'user_id' => $user_id,
                'anomaly_type' => $anomaly['type'],
                'severity' => $anomaly['severity'],
                'description' => $anomaly['description'],
                'metadata' => $anomaly['metadata'],
                'timestamp' => date('Y-m-d H:i:s')
            ]);

            $ch = curl_init($webhook_url);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
            curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
            curl_setopt($ch, CURLOPT_TIMEOUT, 5);
            $response = curl_exec($ch);
            curl_close($ch);

            return $response !== false;
        }

        // Log alert to system log if no webhook configured
        error_log("CRITICAL ANOMALY ALERT - User ID: {$user_id}, Type: {$anomaly['type']}, Description: {$anomaly['description']}");
        return true;
    } catch (Exception $e) {
        error_log("Error triggering critical alert: " . $e->getMessage());
        return false;
    }
}

/**
 * Get anomalies for a user with filters
 *
 * @param int $user_id User ID (0 for all users)
 * @param string $severity Filter by severity (empty for all)
 * @param string $type Filter by type (empty for all)
 * @param string $date_from Filter by date from (empty for all)
 * @param string $date_to Filter by date to (empty for all)
 * @param int $limit Limit results
 * @param int $offset Offset for pagination
 * @return array Array of anomalies
 */
function get_anomalies($user_id = 0, $severity = '', $type = '', $date_from = '', $date_to = '', $limit = 50, $offset = 0) {
    try {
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

        $query = "
            SELECT a.*, u.name as user_name, u.email as user_email
            FROM anomaly_log a
            LEFT JOIN user u ON a.user_id = u.value
            $where_clause
            ORDER BY a.created_at DESC
            LIMIT :limit OFFSET :offset
        ";

        $stmt = $db->prepare($query);
        foreach ($params as $key => $value) {
            $stmt->bindValue($key, $value);
        }
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();
        $anomalies = $stmt->fetchAll(PDO::FETCH_ASSOC);

        db_close($db);

        return $anomalies;
    } catch (Exception $e) {
        error_log("Error getting anomalies: " . $e->getMessage());
        return [];
    }
}

/**
 * Get anomaly statistics
 *
 * @return array Statistics about anomalies
 */
function get_anomaly_stats() {
    try {
        $db = db_open();

        $stats = [];

        // Total anomalies
        $stmt = $db->prepare("SELECT COUNT(*) as total FROM anomaly_log");
        $stmt->execute();
        $stats['total'] = $stmt->fetchColumn();

        // By severity
        $stmt = $db->prepare("
            SELECT severity, COUNT(*) as count
            FROM anomaly_log
            GROUP BY severity
        ");
        $stmt->execute();
        $stats['by_severity'] = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // By type
        $stmt = $db->prepare("
            SELECT anomaly_type, COUNT(*) as count
            FROM anomaly_log
            GROUP BY anomaly_type
        ");
        $stmt->execute();
        $stats['by_type'] = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // Recent (last 24 hours)
        $stmt = $db->prepare("
            SELECT COUNT(*) as count
            FROM anomaly_log
            WHERE created_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR)
        ");
        $stmt->execute();
        $stats['last_24h'] = $stmt->fetchColumn();

        db_close($db);

        return $stats;
    } catch (Exception $e) {
        error_log("Error getting anomaly stats: " . $e->getMessage());
        return [];
    }
}
?>
