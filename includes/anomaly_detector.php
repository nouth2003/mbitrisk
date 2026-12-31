<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * Anomaly Detection Library
 * 
 * Lightweight anomaly detection for security monitoring
 * Detects abnormal behavior patterns using time-window analysis
 */

/**
 * Check for excessive imports anomaly
 * 
 * @param int $user_id User ID
 * @param int $import_count Number of risks imported in current operation
 * @param int $threshold Threshold for anomaly (default: 500)
 * @return bool True if anomaly detected
 */
function check_import_anomaly($user_id, $import_count, $threshold = 500) {
    if ($import_count > $threshold) {
        $details = "Excessive import: {$import_count} risks imported (threshold: {$threshold})";
        log_audit($user_id, 'ANOMALY_IMPORT', $details, 0);
        return true;
    }
    return false;
}

/**
 * Check for rapid risk updates anomaly
 * 
 * @param int $user_id User ID
 * @param int $time_window_minutes Time window in minutes (default: 1)
 * @param int $threshold Threshold for anomaly (default: 20)
 * @return bool True if anomaly detected
 */
function check_risk_update_anomaly($user_id, $time_window_minutes = 1, $threshold = 20) {
    $db = db_open();
    
    try {
        $stmt = $db->prepare("
            SELECT COUNT(*) as count
            FROM audit_log
            WHERE user_id = :user_id
            AND log_type = 'UPDATE_RISK'
            AND timestamp >= DATE_SUB(NOW(), INTERVAL :minutes MINUTE)
        ");
        $stmt->bindParam(':user_id', $user_id, PDO::PARAM_INT);
        $stmt->bindParam(':minutes', $time_window_minutes, PDO::PARAM_INT);
        $stmt->execute();
        $result = $stmt->fetch(PDO::FETCH_ASSOC);
        db_close($db);
        
        $count = (int)$result['count'];
        
        if ($count > $threshold) {
            $details = "Rapid risk updates: {$count} updates in {$time_window_minutes} minute(s) (threshold: {$threshold})";
            log_audit($user_id, 'ANOMALY_RISK_UPDATE', $details, 0);
            return true;
        }
        
        return false;
    } catch (Exception $e) {
        error_log("Anomaly detection failed: " . $e->getMessage());
        if (isset($db)) {
            db_close($db);
        }
        return false;
    }
}

/**
 * Check for RBAC abuse anomaly
 * 
 * @param int $user_id User ID
 * @param int $time_window_minutes Time window in minutes (default: 5)
 * @param int $threshold Threshold for anomaly (default: 5)
 * @return bool True if anomaly detected
 */
function check_rbac_anomaly($user_id, $time_window_minutes = 5, $threshold = 5) {
    $db = db_open();
    
    try {
        $stmt = $db->prepare("
            SELECT COUNT(*) as count
            FROM audit_log
            WHERE user_id = :user_id
            AND log_type = 'RBAC_CHANGE'
            AND timestamp >= DATE_SUB(NOW(), INTERVAL :minutes MINUTE)
        ");
        $stmt->bindParam(':user_id', $user_id, PDO::PARAM_INT);
        $stmt->bindParam(':minutes', $time_window_minutes, PDO::PARAM_INT);
        $stmt->execute();
        $result = $stmt->fetch(PDO::FETCH_ASSOC);
        db_close($db);
        
        $count = (int)$result['count'];
        
        if ($count > $threshold) {
            $details = "RBAC abuse: {$count} RBAC changes in {$time_window_minutes} minute(s) (threshold: {$threshold})";
            log_audit($user_id, 'ANOMALY_RBAC', $details, 0);
            return true;
        }
        
        return false;
    } catch (Exception $e) {
        error_log("Anomaly detection failed: " . $e->getMessage());
        if (isset($db)) {
            db_close($db);
        }
        return false;
    }
}

/**
 * Check for failed login anomaly
 * 
 * @param string $ip_address IP address
 * @param int $time_window_minutes Time window in minutes (default: 5)
 * @param int $threshold Threshold for anomaly (default: 10)
 * @return bool True if anomaly detected
 */
function check_failed_login_anomaly($ip_address, $time_window_minutes = 5, $threshold = 10) {
    $db = db_open();
    
    try {
        $stmt = $db->prepare("
            SELECT COUNT(*) as count
            FROM audit_log
            WHERE ip_address = :ip_address
            AND log_type = 'AUTH_FAILED_LOGIN'
            AND timestamp >= DATE_SUB(NOW(), INTERVAL :minutes MINUTE)
        ");
        $stmt->bindParam(':ip_address', $ip_address, PDO::PARAM_STR);
        $stmt->bindParam(':minutes', $time_window_minutes, PDO::PARAM_INT);
        $stmt->execute();
        $result = $stmt->fetch(PDO::FETCH_ASSOC);
        db_close($db);
        
        $count = (int)$result['count'];
        
        if ($count > $threshold) {
            $details = "Brute force detected: {$count} failed logins from {$ip_address} in {$time_window_minutes} minute(s)";
            log_audit(0, 'ANOMALY_BRUTE_FORCE', $details, 0, $ip_address);
            return true;
        }
        
        return false;
    } catch (Exception $e) {
        error_log("Anomaly detection failed: " . $e->getMessage());
        if (isset($db)) {
            db_close($db);
        }
        return false;
    }
}
