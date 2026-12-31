<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
* License, v. 2.0. If a copy of the MPL was not distributed with this
* file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * RBAC Menu Functions
 * Role-based menu filtering and rendering
 */

require_once(realpath(__DIR__ . '/functions.php'));

/**
 * Get user role from rbac_assignments table
 *
 * @param int $user_id User ID
 * @return string|null Role name or null if no role assigned
 */
function get_user_rbac_role($user_id) {
    try {
        require_once realpath(__DIR__ . '/rbac_scope.php');
        $a = rbac_get_primary_assignment((int) $user_id);

        if (!$a) {
            return null;
        }
        $slug = (string) ($a['role'] ?? '');
        if ($slug !== '' && function_exists('rbac_unified_role_slug_for_api')) {
            return rbac_unified_role_slug_for_api($slug);
        }

        return $slug !== '' ? $slug : null;
    } catch (Exception $e) {
        return null;
    }
}

/**
 * Get user scope from rbac_assignments table
 *
 * @param int $user_id User ID
 * @return array|null Scope info (type, center_id, team_id) or null
 */
function get_user_rbac_scope($user_id) {
    try {
        require_once realpath(__DIR__ . '/rbac_scope.php');

        return get_user_scope((int) $user_id) ?: null;
    } catch (Exception $e) {
        return null;
    }
}

/**
 * Check if user has a specific role
 * 
 * @param int $user_id User ID
 * @param string $role Role name
 * @return bool True if user has the role
 */
function user_has_rbac_role($user_id, $role) {
    $user_role = get_user_rbac_role($user_id);
    return $user_role === $role;
}

/**
 * Filter menu item based on user role
 * 
 * @param array $item Menu item
 * @param string $user_role User role
 * @return bool True if item should be shown
 */
function menu_item_visible_for_role($item, $user_role) {
    // If no roles specified, show to all
    if (!isset($item['roles']) || empty($item['roles'])) {
        return true;
    }

    if (in_array($user_role, $item['roles'], true)) {
        return true;
    }

    // Legacy business/RBAC slug DEPARTMENT_HEAD ↔ TEAM_LEAD (menu_config uses TEAM_LEAD)
    if ($user_role === 'DEPARTMENT_HEAD' && in_array('TEAM_LEAD', $item['roles'], true)) {
        return true;
    }
    if ($user_role === 'RISK_SUPERVISOR' && in_array('RISK_SUPERVISOR', $item['roles'], true)) {
        return true;
    }

    return false;
}

/**
 * Filter menu item based on user scope
 * 
 * @param array $item Menu item
 * @param array $user_scope User scope
 * @return bool True if item should be shown
 */
function menu_item_visible_for_scope($item, $user_scope) {
    // If no scope restrictions, show to all
    if (!isset($item['scope'])) {
        return true;
    }
    
    $scope_type = $user_scope['scope_type'] ?? null;
    
    // Check scope restrictions
    if (isset($item['scope'])) {
        if ($scope_type === 'GLOBAL') {
            // GLOBAL users can see everything
            return true;
        } elseif ($scope_type === 'CENTER') {
            // CENTER users can only see center-related items
            return in_array('CENTER', $item['scope']);
        } elseif ($scope_type === 'TEAM') {
            // TEAM users can only see team-related items
            return in_array('TEAM', $item['scope']);
        }
    }
    
    return true;
}

/**
 * Filter menu item based on extra feature check
 * 
 * @param array $item Menu item
 * @return bool True if item should be shown
 */
function menu_item_visible_for_extra($item) {
    // If no extra check specified, show to all
    if (!isset($item['extra'])) {
        return true;
    }
    
    $extra_function = $item['extra'];
    
    // Check if the extra function exists and returns true
    if (function_exists($extra_function)) {
        return $extra_function();
    }
    
    return false;
}

/**
 * Recursively filter menu items based on user role and scope
 * 
 * @param array $items Menu items
 * @param string $user_role User role
 * @param array|null $user_scope User scope
 * @return array Filtered menu items
 */
function filter_menu_items($items, $user_role, $user_scope = null) {
    $filtered = [];
    
    foreach ($items as $item) {
        // Check role-based visibility
        if (!menu_item_visible_for_role($item, $user_role)) {
            continue;
        }
        
        // Check scope-based visibility
        if ($user_scope && !menu_item_visible_for_scope($item, $user_scope)) {
            continue;
        }
        
        // Check extra feature visibility
        if (!menu_item_visible_for_extra($item)) {
            continue;
        }
        
        // Recursively filter children
        if (isset($item['children']) && is_array($item['children'])) {
            $item['children'] = filter_menu_items($item['children'], $user_role, $user_scope);
            
            // Only show parent if it has visible children or no children required
            if (empty($item['children'])) {
                // If parent has no children after filtering, check if it should still be shown
                // For now, we'll hide parents with no children
                continue;
            }
        }
        
        $filtered[] = $item;
    }
    
    return $filtered;
}

/**
 * Get filtered menu for a user
 * 
 * @param int $user_id User ID
 * @return array Filtered menu items
 */
function get_menu_for_user($user_id) {
    try {
        // Load menu configuration
        $menu_config_path = realpath(__DIR__ . '/menu_config.php');
        if (!$menu_config_path || !file_exists($menu_config_path)) {
            return [];
        }
        $menu_config = require $menu_config_path;
        
        if (!is_array($menu_config) || empty($menu_config)) {
            return [];
        }
        
        // Get user role
        $user_role = get_user_rbac_role($user_id);
        
        // If no RBAC role, fallback to legacy system
        if (!$user_role) {
            $user_role = get_legacy_role_for_user($user_id);
        }
        
        // If still no role, default to RISK_COORDINATOR (most restricted)
        if (!$user_role) {
            $user_role = 'RISK_COORDINATOR';
        }
        
        // Get user scope
        $user_scope = get_user_rbac_scope($user_id);
        
        // Filter menu items
        $filtered_menu = filter_menu_items($menu_config, $user_role, $user_scope);
        
        // Log menu access
        log_menu_access($user_id, $user_role, $user_scope, $filtered_menu);
        
        return $filtered_menu;
    } catch (Exception $e) {
        // Return empty array on any error
        return [];
    }
}

/**
 * Get legacy role for user based on old permission system
 * 
 * @param int $user_id User ID
 * @return string|null Legacy role name
 */
function get_legacy_role_for_user($user_id) {
    require_once(realpath(__DIR__ . '/db.php'));
    $db = db_open();
    try {
        // Check if user is admin
        $stmt = $db->prepare("SELECT admin FROM user WHERE value = :user_id");
        $stmt->bindParam(':user_id', $user_id, PDO::PARAM_INT);
        $stmt->execute();
        $result = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($result && $result['admin'] == 1) {
            $db = null;
            return 'ADMIN';
        }

        // Check if user has riskmanagement permission
        $stmt = $db->prepare("SELECT riskmanagement FROM user WHERE value = :user_id");
        $stmt->bindParam(':user_id', $user_id, PDO::PARAM_INT);
        $stmt->execute();
        $result = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($result && $result['riskmanagement'] == 1) {
            $db = null;
            return 'RISK_MANAGER';
        }

        $db = null;
        return 'RISK_COORDINATOR'; // Default fallback
    } catch (PDOException $e) {
        $db = null;
        return 'RISK_COORDINATOR'; // Default fallback
    }
}

/**
 * Log menu access for audit trail
 * 
 * @param int $user_id User ID
 * @param string $user_role User role
 * @param array|null $user_scope User scope
 * @param array $filtered_menu Filtered menu items
 */
function log_menu_access($user_id, $user_role, $user_scope, $filtered_menu) {
    require_once(realpath(__DIR__ . '/db.php'));
    $db = db_open();
    try {
        // Get menu keys for logging
        $menu_keys = [];
        foreach ($filtered_menu as $item) {
            $menu_keys[] = $item['key'];
            if (isset($item['children'])) {
                foreach ($item['children'] as $child) {
                    $menu_keys[] = $child['key'];
                }
            }
        }

        $menu_keys_json = json_encode($menu_keys);
        $scope_json = json_encode($user_scope);

        $stmt = $db->prepare("
            INSERT INTO rbac_menu_access_log
            (user_id, role, scope, menu_keys, access_time)
            VALUES (:user_id, :role, :scope, :menu_keys, NOW())
        ");
        $stmt->bindParam(':user_id', $user_id, PDO::PARAM_INT);
        $stmt->bindParam(':role', $user_role, PDO::PARAM_STR);
        $stmt->bindParam(':scope', $scope_json, PDO::PARAM_STR);
        $stmt->bindParam(':menu_keys', $menu_keys_json, PDO::PARAM_STR);
        $stmt->execute();

        $db = null;
    } catch (PDOException $e) {
        // Log table might not exist yet, don't break the app
        $db = null;
    }
}

/**
 * Create menu access log table if it doesn't exist
 */
function ensure_menu_access_log_table() {
    require_once(realpath(__DIR__ . '/db.php'));
    $db = db_open();
    try {
        $stmt = $db->prepare("
            CREATE TABLE IF NOT EXISTS rbac_menu_access_log (
                id INT AUTO_INCREMENT PRIMARY KEY,
                user_id INT NOT NULL,
                role VARCHAR(50) NOT NULL,
                scope TEXT,
                menu_keys TEXT,
                access_time TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_user_id (user_id),
                INDEX idx_access_time (access_time)
            ) ENGINE=InnoDB
        ");
        $stmt->execute();
        $db = null;
    } catch (PDOException $e) {
        $db = null;
    }
}

// Ensure log table exists when this file is loaded
// ensure_menu_access_log_table();
