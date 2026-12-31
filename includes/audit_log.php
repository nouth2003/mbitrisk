<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * Audit Logging Library
 * 
 * Provides audit logging for critical security actions
 * Compliant with ISO 27001 audit trail requirements
 */

/**
 * Get real client IP address (supports proxy headers)
 * 
 * @return string Client IP address
 */
function get_client_ip() {
    // Check for proxy headers first
    $headers = ['HTTP_X_FORWARDED_FOR', 'HTTP_CLIENT_IP', 'HTTP_X_REAL_IP'];
    
    foreach ($headers as $header) {
        if (!empty($_SERVER[$header])) {
            $ips = explode(',', $_SERVER[$header]);
            return trim($ips[0]); // Take first IP in chain
        }
    }
    
    // Fallback to REMOTE_ADDR
    return $_SERVER['REMOTE_ADDR'] ?? 'unknown';
}

/**
 * Get user agent string
 * 
 * @return string User agent
 */
function get_user_agent() {
    return $_SERVER['HTTP_USER_AGENT'] ?? 'unknown';
}

/**
 * Log audit event
 * 
 * @param int $user_id User ID performing the action
 * @param string $action Action performed (e.g., 'IMPORT_RISKS', 'DELETE_CENTER')
 * @param string $details Details of the action
 * @param int $risk_id Risk ID (optional, default 0)
 * @param string $ip_address IP address (optional, auto-detected)
 * @param string $user_agent User agent (optional, auto-detected)
 * @return bool True if logged successfully
 */
function log_audit($user_id, $action, $details, $risk_id = 0, $ip_address = null, $user_agent = null) {
    if ($ip_address === null) {
        $ip_address = get_client_ip();
    }
    
    if ($user_agent === null) {
        $user_agent = get_user_agent();
    }
    
    try {
        $db = db_open();
        
        // Match existing table structure: timestamp, risk_id, user_id, message, ip_address, user_agent, log_type
        $stmt = $db->prepare("
            INSERT INTO audit_log (risk_id, user_id, message, ip_address, user_agent, log_type)
            VALUES (:risk_id, :user_id, :message, :ip_address, :user_agent, :log_type)
        ");
        $stmt->bindParam(':risk_id', $risk_id, PDO::PARAM_INT);
        $stmt->bindParam(':user_id', $user_id, PDO::PARAM_INT);
        $stmt->bindParam(':message', $details, PDO::PARAM_STR);
        $stmt->bindParam(':ip_address', $ip_address, PDO::PARAM_STR);
        $stmt->bindParam(':user_agent', $user_agent, PDO::PARAM_STR);
        $stmt->bindParam(':log_type', $action, PDO::PARAM_STR);
        $result = $stmt->execute();
        db_close($db);
        
        return $result !== false;
    } catch (Exception $e) {
        error_log("Audit log failed: " . $e->getMessage());
        if (isset($db)) {
            db_close($db);
        }
        return false;
    }
}

/**
 * Log risk import
 * 
 * @param int $user_id User ID
 * @param int $count Number of risks imported
 * @param string $file_name File name
 * @return bool
 */
function log_risk_import($user_id, $count, $file_name) {
    $details = "Imported {$count} risk(s) from file: {$file_name}";
    return log_audit($user_id, 'IMPORT_RISKS', $details, 0);
}

/**
 * Log risk update
 * 
 * @param int $user_id User ID
 * @param int $risk_id Risk ID
 * @param string $changes Changes made
 * @return bool
 */
function log_risk_update($user_id, $risk_id, $changes) {
    $details = "Updated risk ID {$risk_id}: {$changes}";
    return log_audit($user_id, 'UPDATE_RISK', $details, $risk_id);
}

/**
 * Log risk deletion
 * 
 * @param int $user_id User ID
 * @param int $risk_id Risk ID
 * @param string $risk_name Risk name/subject
 * @return bool
 */
function log_risk_deletion($user_id, $risk_id, $risk_name) {
    $details = "Deleted risk ID {$risk_id}: {$risk_name}";
    return log_audit($user_id, 'DELETE_RISK', $details, $risk_id);
}

/**
 * Log RBAC assignment change
 * 
 * @param int $user_id User ID making the change
 * @param int $target_user_id Target user ID
 * @param string $role Role assigned/removed
 * @param string $scope_type Scope type
 * @param int $scope_id Scope ID
 * @return bool
 */
function log_rbac_change($user_id, $target_user_id, $role, $scope_type, $scope_id) {
    $details = "Changed RBAC for user {$target_user_id}: role={$role}, scope={$scope_type}:{$scope_id}";
    return log_audit($user_id, 'RBAC_CHANGE', $details);
}

/**
 * Log center management
 * 
 * @param int $user_id User ID
 * @param string $action Action (create/update/delete)
 * @param int $center_id Center ID
 * @param string $center_name Center name
 * @return bool
 */
function log_center_management($user_id, $action, $center_id, $center_name) {
    $details = "{$action} center ID {$center_id}: {$center_name}";
    return log_audit($user_id, 'CENTER_' . strtoupper($action), $details);
}

/**
 * Log authentication event
 * 
 * @param int $user_id User ID
 * @param string $event Event type (login, logout, failed_login)
 * @param string $details Additional details
 * @return bool
 */
function log_auth_event($user_id, $event, $details = '') {
    $details = $details ?: "User {$user_id} {$event}";
    return log_audit($user_id, 'AUTH_' . strtoupper($event), $details);
}
