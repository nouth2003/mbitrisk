<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
* License, v. 2.0. If a copy of the MPL was not distributed with this
* file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/***********************************************
 * RBAC MIDDLEWARE FOR PERMISSION ENFORCEMENT *
 ***********************************************/

// Debug mode constant - set to true to enable detailed access logging
define('DEBUG_ACCESS', true);

/**
 * Debug log function for access control
 *
 * @param string $message Debug message
 * @param array $context Additional context
 */
function debug_access_log($message, $context = []) {
    if (DEBUG_ACCESS) {
        $context_str = !empty($context) ? ' - Context: ' . json_encode($context) : '';
        error_log("[DEBUG_ACCESS] {$message}{$context_str}");
    }
}

/**
 * Enforce risk access permission using RBAC middleware
 * This function checks if the current user has access to a specific risk
 * and logs the access attempt for audit purposes
 *
 * @param array $risk Risk data containing id, team_id, center_id, etc.
 * @param string $action Action being performed (view, edit, delete, etc.)
 * @return bool True if access is granted, false otherwise
 */
function enforce_risk_access($risk, $action = 'view') {
    // Get current user ID
    $user_id = isset($_SESSION['uid']) ? (int)$_SESSION['uid'] : 0;
    $risk_id = $risk['id'] ?? null;

    // Normalize risk data to handle field name mismatches
    require_once(realpath(__DIR__ . '/permissions.php'));
    $risk = normalize_risk_for_rbac($risk);

    // If no user is logged in, deny access
    if ($user_id === 0) {
        if (defined('DEBUG_ACCESS') && DEBUG_ACCESS) {
            echo "<pre>";
            print_r([
                'error' => 'ACCESS_DENIED',
                'reason' => 'NOT_LOGGED_IN',
                'user_id' => $user_id,
                'risk_id' => $risk_id,
                'risk' => $risk
            ]);
            echo "</pre>";
            exit;
        }
        header("Location: /management/my_review_risks.php?error=not_logged_in");
        exit;
    }

    // Check if user is blocked due to security anomalies
    require_once(realpath(__DIR__ . '/anomaly.php'));
    $is_blocked = is_user_blocked($user_id);
    if ($is_blocked) {
        $state = get_user_security_state($user_id);
        if (defined('DEBUG_ACCESS') && DEBUG_ACCESS) {
            echo "<pre>";
            print_r([
                'error' => 'ACCESS_DENIED',
                'reason' => 'USER_BLOCKED',
                'user_id' => $user_id,
                'risk_id' => $risk_id,
                'risk' => $risk,
                'blocked_until' => $state['blocked_until']
            ]);
            echo "</pre>";
            exit;
        }
        header("Location: /management/my_review_risks.php?error=user_blocked");
        exit;
    }

    // Use pure can_view_risk function
    $access = can_view_risk($user_id, $risk);

    if (!$access) {
        if (defined('DEBUG_ACCESS') && DEBUG_ACCESS) {
            // Get explanation for denial
            $explanation = explain_risk_access($user_id, $risk);
            
            echo "<pre>";
            print_r([
                'error' => 'ACCESS_DENIED',
                'reason' => $explanation['reason'],
                'user_id' => $user_id,
                'risk_id' => $risk_id,
                'risk' => $risk,
                'assignments' => get_all_assignments($user_id),
                'failed_checks' => $explanation['failed_checks']
            ]);
            echo "</pre>";
            exit;
        }
        // PRODUCTION BEHAVIOR
        header("Location: /management/my_review_risks.php?error=access_denied");
        exit;
    }

    return true;
}

/**
 * Enforce RBAC role-based access
 * Checks if the current user has a specific role
 *
 * @param string $role Role to check (e.g., 'GLOBAL_ADMIN', 'CENTER_DIRECTOR')
 * @return bool True if user has the role, false otherwise
 */
function enforce_rbac_role($role) {
    // Get current user ID
    $user_id = isset($_SESSION['uid']) ? (int)$_SESSION['uid'] : 0;

    // If no user is logged in, deny access
    if ($user_id === 0) {
        return false;
    }

    require_once realpath(__DIR__ . '/rbac_scope.php');
    $has_role = rbac_user_has_role_slug($user_id, (string) $role);

    // Log the role check
    log_rbac_action($user_id, 'role_check', $has_role ? 'granted' : 'denied', [
        'required_role' => $role
    ]);

    return $has_role;
}

/**
 * Enforce RBAC scope-based access
 * Checks if the current user has access to a specific scope (center/team)
 *
 * @param string $scope_type Scope type ('CENTER' or 'TEAM')
 * @param int $scope_id Center ID or Team ID
 * @return bool True if user has access to the scope, false otherwise
 */
function enforce_rbac_scope($scope_type, $scope_id) {
    // Get current user ID
    $user_id = isset($_SESSION['uid']) ? (int)$_SESSION['uid'] : 0;

    // If no user is logged in, deny access
    if ($user_id === 0) {
        return false;
    }

    require_once realpath(__DIR__ . '/rbac_scope.php');
    $assignments = get_user_assignments($user_id);

    $has_access = false;

    foreach ($assignments as $assignment) {
        // GLOBAL_ADMIN has access to everything
        if ($assignment['role'] === 'GLOBAL_ADMIN') {
            $has_access = true;
            break;
        }

        // Check scope match
        if ($assignment['scope_type'] === 'GLOBAL') {
            $has_access = true;
            break;
        } elseif ($assignment['scope_type'] === 'CENTER' && $scope_type === 'CENTER') {
            if ($assignment['center_id'] == $scope_id) {
                $has_access = true;
                break;
            }
        } elseif ($assignment['scope_type'] === 'TEAM' && $scope_type === 'TEAM') {
            if ($assignment['team_id'] == $scope_id) {
                $has_access = true;
                break;
            }
        }
    }

    // Log the scope check
    log_rbac_action($user_id, 'scope_check', $has_access ? 'granted' : 'denied', [
        'scope_type' => $scope_type,
        'scope_id' => $scope_id
    ]);

    return $has_access;
}

/**
 * Get user's RBAC assignments for debugging
 *
 * @param int $user_id User ID
 * @return array Array of RBAC assignments
 */
function get_user_rbac_assignments($user_id) {
    require_once realpath(__DIR__ . '/rbac_scope.php');
    $assignments = get_user_assignments((int) $user_id);

    return $assignments;
}

/**
 * Get user's RBAC permissions for debugging
 *
 * @param int $user_id User ID
 * @return array Array of permissions
 */
function get_user_rbac_permissions($user_id) {
    require_once(realpath(__DIR__ . '/permissions.php'));
    return get_permissions_of_user_rbac($user_id);
}

/***********************************************
 * RBAC AUDIT LOGGING FUNCTIONS *
 ***********************************************/

/**
 * Log risk access attempt for audit purposes
 *
 * @param int $user_id User ID
 * @param int $risk_id Risk ID
 * @param string $action Action being performed (view, edit, delete, etc.)
 * @param bool $granted Whether access was granted
 * @param array $metadata Additional metadata (reason, risk_code, team_id, center_id, etc.)
 * @return bool True if logging succeeded, false otherwise
 */
function log_risk_access($user_id, $risk_id, $action, $granted, $metadata = []) {
    try {
        $db = db_open();

        $stmt = $db->prepare("
            INSERT INTO risk_access_log (user_id, risk_id, risk_code, action, granted, reason, metadata, ip_address, user_agent)
            VALUES (:user_id, :risk_id, :risk_code, :action, :granted, :reason, :metadata, :ip_address, :user_agent)
        ");

        $stmt->bindParam(':user_id', $user_id, PDO::PARAM_INT);
        $stmt->bindParam(':risk_id', $risk_id, PDO::PARAM_INT);
        $stmt->bindValue(':risk_code', $metadata['risk_code'] ?? null, PDO::PARAM_STR);
        $stmt->bindParam(':action', $action, PDO::PARAM_STR);
        $stmt->bindParam(':granted', $granted, PDO::PARAM_BOOL);
        $stmt->bindValue(':reason', $metadata['reason'] ?? null, PDO::PARAM_STR);
        $stmt->bindValue(':metadata', json_encode($metadata), PDO::PARAM_STR);
        $stmt->bindValue(':ip_address', $_SERVER['REMOTE_ADDR'] ?? null, PDO::PARAM_STR);
        $stmt->bindValue(':user_agent', $_SERVER['HTTP_USER_AGENT'] ?? null, PDO::PARAM_STR);

        $result = $stmt->execute();
        db_close($db);

        // Run anomaly detection after logging
        if ($result && $user_id > 0) {
            require_once(realpath(__DIR__ . '/anomaly.php'));
            detect_anomalies($user_id);
        }

        return $result;
    } catch (Exception $e) {
        // Log error but don't break the application
        error_log("Failed to log risk access: " . $e->getMessage());
        return false;
    }
}

/**
 * Log RBAC action for audit purposes
 *
 * @param int $user_id User ID performing the action
 * @param string $action Action type (role_check, scope_check, role_add, role_remove, scope_change)
 * @param string $result Result of the action (granted, denied, success, failure)
 * @param array $metadata Additional metadata
 * @return bool True if logging succeeded, false otherwise
 */
function log_rbac_action($user_id, $action, $result, $metadata = []) {
    try {
        $db = db_open();

        $stmt = $db->prepare("
            INSERT INTO rbac_audit_log (user_id, action, result, metadata, ip_address, user_agent)
            VALUES (:user_id, :action, :result, :metadata, :ip_address, :user_agent)
        ");

        $stmt->bindParam(':user_id', $user_id, PDO::PARAM_INT);
        $stmt->bindParam(':action', $action, PDO::PARAM_STR);
        $stmt->bindParam(':result', $result, PDO::PARAM_STR);
        $stmt->bindValue(':metadata', json_encode($metadata), PDO::PARAM_STR);
        $stmt->bindValue(':ip_address', $_SERVER['REMOTE_ADDR'] ?? null, PDO::PARAM_STR);
        $stmt->bindValue(':user_agent', $_SERVER['HTTP_USER_AGENT'] ?? null, PDO::PARAM_STR);

        $log_result = $stmt->execute();
        db_close($db);

        return $log_result;
    } catch (Exception $e) {
        // Log error but don't break the application
        error_log("Failed to log RBAC action: " . $e->getMessage());
        return false;
    }
}
