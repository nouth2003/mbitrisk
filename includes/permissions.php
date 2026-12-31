<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

// Permission constants for the new RBAC system
define('PERMISSION_VIEW_RISK', 'view_risk');
define('PERMISSION_EDIT_RISK', 'edit_risk');
define('PERMISSION_DELETE_RISK', 'delete_risk');
define('PERMISSION_SUBMIT_RISK', 'submit_risk');
define('PERMISSION_REVIEW_RISK', 'review_risk');
define('PERMISSION_APPROVE_RISK', 'approve_risk');
define('PERMISSION_PLAN_MITIGATIONS', 'plan_mitigations');
define('PERMISSION_CLOSE_RISKS', 'close_risks');
define('PERMISSION_ADMIN_MANAGE', 'admin_manage');
define('PERMISSION_REVIEW_CYCLE_CREATE', 'review_cycle_create');
define('PERMISSION_REVIEW_CYCLE_APPROVE', 'review_cycle_approve');

define('PERMISSION_VRM_ASSESSMENT_CREATE', 'vrm.assessment.create');
define('PERMISSION_VRM_ASSESSMENT_VIEW', 'vrm.assessment.view');
define('PERMISSION_VRM_ASSESSMENT_EDIT', 'vrm.assessment.edit');
define('PERMISSION_VRM_ASSESSMENT_SUBMIT', 'vrm.assessment.submit');
define('PERMISSION_VRM_ASSESSMENT_APPROVE_L1', 'vrm.assessment.approve_l1');
define('PERMISSION_VRM_ASSESSMENT_APPROVE_L2', 'vrm.assessment.approve_l2');
define('PERMISSION_VRM_ASSESSMENT_REJECT', 'vrm.assessment.reject');
define('PERMISSION_VRM_ASSESSMENT_ASSIGN_TEAM_LEADER', 'vrm.assessment.assign_team_leader');
define('PERMISSION_VRM_ASSESSMENT_ASSIGN_REVIEWER', 'vrm.assessment.assign_reviewer');
define('PERMISSION_VRM_ASSESSMENT_REVIEW', 'vrm.assessment.review');
define('PERMISSION_VRM_ASSESSMENT_SUBMIT_REVIEW', 'vrm.assessment.submit_review');
define('PERMISSION_VRM_TEMPLATE_ADMIN', 'vrm.template.admin');
define('PERMISSION_VRM_VENDOR_EDIT', 'vrm.vendor.catalog_edit');

// Include required configuration files
require_once(realpath(__DIR__ . '/config.php'));
require_once(realpath(__DIR__ . '/rbac_helpers.php'));
require_once(realpath(__DIR__ . '/alerts.php'));

// Include the language file
// Ignoring detections related to language files
// @phan-suppress-next-line SecurityCheck-PathTraversal
require_once(language_file());
require_once(realpath(__DIR__ . '/../vendor/autoload.php'));

if (!function_exists('table_exists')) {
    function table_exists($table) {
        if (!function_exists('ce_schema_cache_enabled')) {
            require_once realpath(__DIR__ . '/ce_schema_cache.php');
        }
        if (ce_schema_cache_enabled()) {
            return table_exists_cached($table);
        }

        $db = db_open();
        $database = DB_DATABASE;
        $stmt = $db->prepare('SELECT table_name FROM information_schema.tables WHERE table_schema = :database AND table_name = :table;');
        $stmt->bindParam(':database', $database, PDO::PARAM_STR);
        $stmt->bindParam(':table', $table, PDO::PARAM_STR);
        $stmt->execute();
        $results = $stmt->fetchAll();
        db_close($db);

        return count($results) > 0;
    }
}

// The list of currently existing permissions.
// Leaving here for backwards compatibility
global $possible_permissions;
$possible_permissions = get_possible_permissions();

global $exception_permissions;
$exception_permissions = ['view' ,'create' ,'update' ,'delete' ,'approve'];

/******************************
 * FUNCTION: CHECK PERMISSION *
 * RBAC-only (assignments + module map). No $_SESSION permission-bit fallback.
 ******************************/
function check_permission($permission) {
    $uid = (int) ($_SESSION['uid'] ?? 0);
    if ($uid <= 0) {
        return false;
    }

    require_once realpath(__DIR__ . '/rbac_unified.php');
    require_once realpath(__DIR__ . '/rbac_legacy_bridge.php');

    return rbac_can($uid, $permission);
}	

/********************************
 * FUNCTION: ENFORCE PERMISSION *
 ********************************/
function enforce_permission($permission)
{
    $uid = (int) ($_SESSION['uid'] ?? 0);
    require_once realpath(__DIR__ . '/rbac_unified.php');

    $key = $permission === 'access' ? 'access' : $permission;
    rbac_authorize($uid, $key, null, false);
}

/*************************************
 * FUNCTION: CHECK PERMISSION ASSET *
 *************************************/
function check_permission_exception($function)
{
    global $exception_permissions;
    return in_array($function, $exception_permissions)
            && isset($_SESSION["{$function}_exception"])
            && $_SESSION["{$function}_exception"] == 1;
}

function enforce_permission_exception($function)
{
    // If exception is not authorized
    if (!check_permission_exception($function))
    {
        header("Location: ../index.php");
        exit(0);
    }
}

/********************************************************************************
 * FUNCTION: CHECK QUESTIONNAIRE GET TOKEN                                      *
 * Checks if the 'GET' parameter 'token' is a valid questionnaire token.        *
 * The function is built in a way to only check the database once per request   *
 * to reduce response time.                                                     *
 ********************************************************************************/
function check_questionnaire_get_token() {

    if (!isset($_GET['token']))
        return false;

    $global_var_name = 'is_valid_questionnaire_token_' . $_GET['token'];

    if (isset($GLOBALS[$global_var_name]))
        return $GLOBALS[$global_var_name];

    if (assessments_extra()) {
        require_once(realpath(__DIR__ . '/../extras/assessments/index.php'));

        $GLOBALS[$global_var_name] = is_valid_questionnaire_token($_GET['token']);
        return $GLOBALS[$global_var_name];
    }

    $GLOBALS[$global_var_name] = false;
    return false;
}

/****************************************
 * FUNCTION: HAS PERMISSION             *
 * Checks if the user has $permission.  *
 ****************************************/
function has_permission($permission) {
    if (!$permission) {
        return false;
    }
    return check_permission($permission);
}

/**************************************
 * FUNCTION: GET POSSIBLE PERMISSIONS *
 **************************************/
function get_possible_permissions() {

    // For backwards compatibility
    if (!table_exists('permissions')) {
        return [
            'access',
            'governance',
            'riskmanagement',
            'compliance',
            'assessments',
            'asset',
            'admin',
            'review_veryhigh',
            'accept_mitigation',
            'review_high',
            'review_medium',
            'review_low',
            'review_insignificant',
            'submit_risks',
            'modify_risks',
            'plan_mitigations',
            'close_risks',
            'add_new_frameworks',
            'modify_frameworks',
            'delete_frameworks',
            'add_new_controls',
            'modify_controls',
            'delete_controls',
            'add_documentation',
            'modify_documentation',
            'delete_documentation',
            'comment_risk_management',
            'comment_compliance',
            'view_exception',
            'create_exception',
            'update_exception',
            'delete_exception',
            'approve_exception',
            'add_projects',
            'delete_projects',
            'manage_projects',
            'define_tests',
            'edit_tests',
            'delete_tests',
            'initiate_audits',
            'modify_audits',
            'reopen_audits',
            'delete_audits'
        ];
    }
    
    // Open the database connection
    $db = db_open();
    
    $stmt = $db->prepare("SELECT `key` FROM `permissions`;");
    $stmt->execute();
    $perms = $stmt->fetchAll(PDO::FETCH_COLUMN);
    
    // Close the database connection
    db_close($db);
    
    return $perms;
}

function get_possible_permission_ids() {
    
    // Open the database connection
    $db = db_open();
    
    $stmt = $db->prepare("SELECT `id` FROM `permissions`;");
    $stmt->execute();
    $perms = $stmt->fetchAll(PDO::FETCH_COLUMN);
    
    // Close the database connection
    db_close($db);
    
    return $perms;
}

function set_default_role($role_id) {
    // Open the database connection
    $db = db_open();

    // To update in a single db call to prevent having no default or having two defaults at the same time
    $stmt = $db->prepare("UPDATE `user_business_roles` r SET `r`.`default` = CASE WHEN `r`.`value` = :role_id THEN 1 ELSE NULL END ORDER BY `r`.`default` DESC;");
    $stmt->bindParam(":role_id", $role_id, PDO::PARAM_INT);
    $stmt->execute();
    
    // Close the database connection
    db_close($db);
}

function get_default_role() {
    // Open the database connection
    $db = db_open();

    $stmt = $db->prepare("SELECT * FROM `user_business_roles` WHERE `default` IS NOT NULL;");
    $stmt->execute();
    $role = $stmt->fetch(PDO::FETCH_ASSOC);

    // Close the database connection
    db_close($db);

    return $role;
}

function get_default_role_id() {
    // Open the database connection
    $db = db_open();

    $stmt = $db->prepare("SELECT `value` FROM `user_business_roles` WHERE `default` IS NOT NULL;");
    $stmt->execute();
    $role = $stmt->fetchColumn();
    
    // Close the database connection
    db_close($db);
    
    return $role;
}

/*************************************
 * FUNCTION: GET PERMISSIONS OF USER *
 *************************************/
function get_grouped_permissions($user_id = false) {
    if (!function_exists('rbac_permission_categories_column_exists')) {
        require_once realpath(__DIR__ . '/rbac_permission_policy.php');
    }

    $selected_permission_ids = [];
    if ($user_id) {
        require_once realpath(__DIR__ . '/rbac_unified_store.php');
        if (rbac_store_role_permissions_enabled()) {
            $selected_permission_ids = rbac_store_get_permission_ids_for_user_edit((int) $user_id);
        } else {
            $selected_permission_ids = array_map('intval', get_permission_ids_of_user((int) $user_id));
        }
    }

    // Open the database connection
    $db = db_open();
    
    $stmt = $db->prepare("
        SELECT
        	`pg`.`name` as permission_group_name,
            `pg`.`id` as permission_group_id,
            `pg`.`description` as permission_group_description,
            `p`.`id` as permission_id,
          	`p`.`name` as permission_name,
            `p`.`description` as permission_description,
        	`p`.`key`" .
        (function_exists('rbac_permission_categories_column_exists') && rbac_permission_categories_column_exists()
            ? ", COALESCE(NULLIF(TRIM(p.category), ''), 'USER') AS permission_category"
            : ", 'USER' AS permission_category") .
        ($user_id ? ",(`p2u`.`user_id` IS NOT NULL) as selected" : "") . "
        FROM
        	`permission_groups` pg
        INNER JOIN 
                `permission_to_permission_group` p2pg 
            ON 
                `p2pg`.`permission_group_id` = `pg`.`id`
        INNER JOIN 
                `permissions` p 
            ON 
                `p2pg`.`permission_id` = `p`.`id` " .
        ($user_id ? "
        LEFT JOIN 
                `permission_to_user` p2u 
            ON 
                `p`.`id` = `p2u`.`permission_id` 
            AND 
                `p2u`.`user_id` = :user_id" : "") . "
        GROUP BY
        	`pg`.`id`, `p`.`id`
        ORDER BY
        	`pg`.`order`, `p`.`order`;
    ");
    if ($user_id) {
        $stmt->bindParam(":user_id", $user_id, PDO::PARAM_INT);
    }
    $stmt->execute();
    $perms = $stmt->fetchAll(PDO::FETCH_GROUP | PDO::FETCH_ASSOC);

    if ($user_id && $selected_permission_ids !== []) {
        $selected_set = array_flip($selected_permission_ids);
        foreach ($perms as $group_name => $group) {
            foreach ($group as $idx => $perm) {
                if (isset($selected_set[(int) $perm['permission_id']])) {
                    $perms[$group_name][$idx]['selected'] = 1;
                }
            }
        }
    }
    
    // Close the database connection
    db_close($db);
    
    return $perms;
}

/********************************
 * FUNCTION: UPDATE PERMISSIONS *
 ********************************/
function update_permissions($user_id, $permissions) {
    $current_permissions = get_permission_ids_of_user($user_id);
    
    if (save_junction_values('permission_to_user', 'user_id', $user_id, 'permission_id', $permissions)) {
        
        // Calculate what permissions are removed from the user and what permissions are added
        $permissions_to_remove = array_diff($current_permissions, $permissions);
        $permissions_to_add = array_diff($permissions, $current_permissions);
        
        // No audit logging is needed if nothing changed
        if ($permissions_to_add || $permissions_to_remove) {
            
            $permission_changes = [];
            if ($permissions_to_add) {
                $permission_changes[] = _lang('PermissionUpdateAuditLogAdded', array('permissions_added' => get_names_by_multi_values('permissions', $permissions_to_add, false, ', ', true)), false);
            }
            if ($permissions_to_remove) {
                $permission_changes[] = _lang('PermissionUpdateAuditLogRemoved', array('permissions_removed' => get_names_by_multi_values('permissions', $permissions_to_remove, false, ', ', true)), false);
            }
            
            $message = _lang('UserPermissionUpdateAuditLog',
                array(
                    'user' => isset($_SESSION['user']) ? $_SESSION['user'] : '', // because it can happen that this function is used by the custom authentication logic when there's no session yet
                    'username' => get_name_by_value("user", $user_id),
                    'permissions_from' => get_names_by_multi_values('permissions', $current_permissions, false, ', ', true),
                    'permissions_to' => get_names_by_multi_values('permissions', $permissions, false, ', ', true),
                    'permission_changes' => implode(", ", $permission_changes)
                ),
                false
                );
            
            write_log((int)$user_id + 1000, isset($_SESSION['uid']) ? $_SESSION['uid'] : 0, $message, 'user');
        }
    }
}

/*************************************
 * FUNCTION: GET PERMISSIONS OF USER *
 *************************************/
function get_permissions_of_user($user_id) {
    // Open the database connection
    $db = db_open();
    
    // For backwards compatibility
    if (!table_exists('permissions')) {
        global $possible_permissions;
        
        $permission_selects = [];
        foreach ($possible_permissions as $permission) {
            // We can only do this because it only happens when we get back permission keys we defined from code
            $permission_selects[] = "SELECT `value` as user_id, '$permission' AS name FROM `user` WHERE `$permission` = 1 OR `admin` = 1";
        }
        
        $permissions_from_part = implode(" UNION ALL ", $permission_selects);
        
        $stmt = $db->prepare("
            SELECT
                DISTINCT `perms`.`name`
            FROM
                `user` u
                LEFT JOIN ($permissions_from_part) perms ON `u`.`value` = `perms`.`user_id`
            WHERE
                `u`.`value` = :user_id;
        ");
    } else {
        $stmt = $db->prepare("
            SELECT
                `key`
            FROM
                `permissions` p
                INNER JOIN `permission_to_user` p2u ON `p`.`id` = `p2u`.`permission_id`
            WHERE
                `p2u`.`user_id` = :user_id;
        ");
    }
    $stmt->bindParam(":user_id", $user_id, PDO::PARAM_INT);
    $stmt->execute();
    $perms = $stmt->fetchAll(PDO::FETCH_COLUMN);
    
    // Close the database connection
    db_close($db);
    
    return $perms;
}

/*********************************************
 * FUNCTION: GET PERMISSIONS OF USER (RBAC) *
 *********************************************/
function get_permissions_of_user_rbac($user_id) {
    require_once realpath(__DIR__ . '/rbac_unified.php');
    $set = rbac_unified_permission_set((int) $user_id);

    return array_keys($set);
}

/****************************************
 * FUNCTION: GET PERMISSION IDS OF USER *
 ****************************************/
function get_permission_ids_of_user($user_id) {
    
    // Open the database connection
    $db = db_open();
    
    $stmt = $db->prepare("
        SELECT
            `p`.`id`
        FROM
            `permissions` p
            INNER JOIN `permission_to_user` p2u ON `p`.`id` = `p2u`.`permission_id`
        WHERE
            `p2u`.`user_id` = :user_id;
    ");
    $stmt->bindParam(":user_id", $user_id, PDO::PARAM_INT);
    $stmt->execute();
    $perms = $stmt->fetchAll(PDO::FETCH_COLUMN);
    
    // Close the database connection
    db_close($db);
    
    return $perms;
}

/*********************************
 * FUNCTION: USER HAS PERMISSION *
 *********************************/
function user_has_permission($user_id, $permission_key) {

    // Open the database connection
    $db = db_open();
    
    $stmt = $db->prepare("
        SELECT
            5
        FROM
            `permissions` p
            INNER JOIN `permission_to_user` p2u ON `p`.`id` = `p2u`.`permission_id`
        WHERE
            `p2u`.`user_id` = :user_id
            AND `p`.`key` = :permission_key;
    ");
    $stmt->bindParam(":user_id", $user_id, PDO::PARAM_INT);
    $stmt->bindParam(":permission_key", $permission_key, PDO::PARAM_STR);
    
    $stmt->execute();

    $result = $stmt->fetchColumn();

    // Close the database connection
    db_close($db);

    return isset($result) && (int)$result === 5;
    
}

/*********************************
 * FUNCTION: ADD NEW PERMISSIONS *
 *********************************/
function add_new_permissions($permission_groups_and_permissions)
{
	// Open the database connection
	$db = db_open();

	// Create an array for the new permissions
	$new_permissions = [];

	// For each of the permission groups provided
	foreach ($permission_groups_and_permissions as $_ => $group)
	{
		// Pull out the group information
		$group_name = $group['name'];
		$group_description = $group['description'];
		$group_order = $group['order'];
		$permissions = $group['permissions'];

		// Create the permission group
		$stmt = $db->prepare("INSERT IGNORE INTO `permission_groups` (`name`, `description`, `order`) VALUES (:name, :description, :order);");
		$stmt->bindParam(":name", $group_name, PDO::PARAM_STR);
		$stmt->bindParam(":description", $group_description, PDO::PARAM_STR);
		$stmt->bindParam(":order", $group_order, PDO::PARAM_INT);
		$stmt->execute();

        // Get the permission group id
        $stmt = $db->prepare("SELECT `id` FROM `permission_groups` WHERE `name` = :name;");
        $stmt->bindParam(":name", $group_name, PDO::PARAM_STR);
        $stmt->execute();
        $group = $stmt->fetch(PDO::FETCH_ASSOC);
        $group_id = $group['id'];

		// Write debug log
		write_debug_log("Added new permission group with the following values:");
		write_debug_log("GROUP ID: " . $group_id);
		write_debug_log("NAME: " . $group_name);
		write_debug_log("DESCRIPTION: " . $group_description);
		write_debug_log("ORDER: " . $group_order);

		// Write audit log
		$message = "A new permission group named \"" . $group_name . "\" was added to the system.";
		write_log(1000, $_SESSION['uid'], $message, "user");

		// For each of the permissions in this permission group
		foreach ($permissions as $key => $permission)
		{
			// Pull out the permission information
			$permission_name = $permission['name'];
			$permission_description = $permission['description'];
			$permission_order = $permission['order'];

            // If the permission is supported by system default, it is not add.
            $no_remove_permission = isset($permission['no_remove'])?$permission['no_remove']:0;
            if($no_remove_permission) continue;

			// Create the permission
			$stmt = $db->prepare("INSERT IGNORE INTO `permissions` (`key`, `name`, `description`, `order`) VALUES (:key, :name, :description, :order);");
			$stmt->bindParam(":key", $key, PDO::PARAM_STR);
			$stmt->bindParam(":name", $permission_name, PDO::PARAM_STR);
			$stmt->bindParam(":description", $permission_description, PDO::PARAM_STR);
			$stmt->bindParam(":order", $permission_order, PDO::PARAM_INT);
			$stmt->execute();

			// Get the permission id
			$stmt = $db->prepare("SELECT `id` FROM `permissions` WHERE `name` = :name;");
			$stmt->bindParam(":name", $permission_name, PDO::PARAM_STR);
			$stmt->execute();
			$permission_id = $stmt->fetch(PDO::FETCH_ASSOC);
			$permission_id = $permission_id['id'];

			// Add the new permission to the new permissions array
			$new_permissions[] = $permission_id;

			// Write debug log
			write_debug_log("Added new permission with the following values:");
			write_debug_log("PERMISSION ID: " . $permission_id);
			write_debug_log("KEY: " . $key);
			write_debug_log("NAME: " . $permission_name);
			write_debug_log("DESCRIPTION: " . $permission_description);
			write_debug_log("ORDER: " . $permission_order);

			// Write audit log
			$message = "A new permission named \"" . $permission_name . "\" was added to the system.";
			write_log(1000, $_SESSION['uid'], $message, "user");

			// Add the permission to the permission group
			$stmt = $db->prepare("INSERT IGNORE INTO `permission_to_permission_group` (`permission_id`, `permission_group_id`) VALUES (:permission_id, :permission_group_id);");
			$stmt->bindParam(":permission_id", $permission_id);
			$stmt->bindParam(":permission_group_id", $group_id);
			$stmt->execute();

			// Write debug log
			write_debug_log("Added permission id \"" . $permission_id . "\" to group id \"" . $group_id . "\".");

			// Write audit log
			$message = "The \"" . $permission_name . "\" permission was added to the \"" . $group_name . "\" permission group.";
			write_log(1000, $_SESSION['uid'], $message, "user");
		}
	}

	// For each admin user
	$admin_users = get_admin_users();
	foreach ($admin_users as $user)
	{
		// Get the user values
		$user_id = (int)$user['value'];
		$username = $user['username'];

		// Get the current permissions of this user
		$current_permissions = get_permission_ids_of_user($user_id);

		// Add the new permission to the current permissions
		$updated_permissions = array_merge($current_permissions, $new_permissions);

		// Add the updated permissions to the admin user
		update_permissions($user_id, $updated_permissions);

		// If the update affects the current logged in user
		if ($_SESSION['uid'] == $user_id)
		{
			// Update the current user's permissions
			set_user_permissions($username);
		}

		// Refresh the permissions in the active sessions of the user
		refresh_permissions_in_sessions_of_user($user_id);

		// Write debug log
		write_debug_log("The new permissions were added to the \"" . $username . "\" user.");
	}

	// Automatically grant all permissions to roles granted admin
	if (function_exists('rbac_unified_table_exists')
		&& rbac_unified_table_exists('role_permissions')
		&& rbac_unified_table_exists('roles')) {
		$stmt = $db->prepare("
            INSERT IGNORE INTO `role_permissions` (`role_id`, `permission_id`)
            SELECT ro.`id`, p.`id`
            FROM `user_business_roles` r
            CROSS JOIN `permissions` p
            INNER JOIN `roles` ro ON ro.`legacy_business_role_value` = r.`value`
                OR (r.`name` = 'ADMIN' AND ro.`slug` IN ('GLOBAL_ADMIN', 'ADMIN', 'SYSTEM_ADMIN'))
            WHERE r.`admin` = 1;
		");
		$stmt->execute();
	}

	// Close the database connection
	db_close($db);
}

/********************************
 * FUNCTION: REMOVE PERMISSIONS *
 ********************************/
function remove_permissions($permission_groups_and_permissions)
{
	// Open the database connection
	$db = db_open();

        // Create an array for the removed permissions
        $removed_permissions = [];

	// For each of the permission groups provided
	foreach ($permission_groups_and_permissions as $_ => $group)
	{
		// Pull out the group information
		$group_name = $group['name'];
		$permissions = $group['permissions'];
        $no_remove_group = isset($group['no_remove'])?$group['no_remove']:0;

		// For each of the permissions in this permission group
		foreach ($permissions as $key => $permission)
		{
			// Pull out the permission information
			$permission_name = $permission['name'];

            // If the permission is supported by system default, it is not remove.
            $no_remove_permission = isset($permission['no_remove'])?$permission['no_remove']:0;
            if($no_remove_permission) continue;

			write_debug_log("Deleting permission named \"" . $permission_name . "\".");

            // Get the permission id
            $stmt = $db->prepare("SELECT `id` FROM `permissions` WHERE `name` = :name;");
            $stmt->bindParam(":name", $permission_name, PDO::PARAM_STR);
            $stmt->execute();
            $permission_id = $stmt->fetch(PDO::FETCH_ASSOC);
            if($permission_id) {
                $permission_id = $permission_id['id'];

                // Add the new permission to the removed permissions array
                $removed_permissions[] = $permission_id;

                // Delete the permission from the permission group
                $stmt = $db->prepare("
                    DELETE FROM `permission_to_permission_group` WHERE `permission_id` = :permission_id;
                ");
                $stmt->bindParam(":permission_id", $permission_id, PDO::PARAM_INT);
                $stmt->execute();

                // Delete the permission
                $stmt = $db->prepare("
                    DELETE FROM `permissions` WHERE `name` = :name;
                ");
                $stmt->bindParam(":name", $permission_name, PDO::PARAM_STR);
                $stmt->execute();

                // Write audit log
                $message = "The \"" . $permission_name . "\" permission was removed from the system.";
                write_log(1000, $_SESSION['uid'], $message, "user");
            }
		}
        if(!$no_remove_group) {
            // After all permissions have been deleted, delete the permission group
            write_debug_log("Deleting permission group named \"" . $group_name . "\".");
            $stmt = $db->prepare("
                DELETE FROM `permission_groups`  WHERE `name` = :name;
            ");
            $stmt->bindParam(":name", $group_name, PDO::PARAM_STR);
            $stmt->execute();

            // Write audit log
            $message = "The \"" . $group_name . "\" permission group was removed from the system.";
            write_log(1000, $_SESSION['uid'], $message, "user");
        }

	}

	// Cleanup the permissions after the deletion
	cleanup_after_delete('permissions');
	cleanup_after_delete('permission_groups');

        // For each user
	$all_users = get_all_users();
        foreach ($all_users as $user)
        {
                // Get the user values
                $user_id = (int)$user['value'];
                $username = $user['username'];

                // Get the current permissions of this user
                //$current_permissions = get_permission_ids_of_user($user_id);

		// Remove the removed permissions from the current permissions
		//$updated_permissions = array_diff($current_permissions, $removed_permissions);

                // Remove the removed permissions from the user
                //update_permissions($user_id, $updated_permissions);

                // If the update affects the current logged in user
                if ($_SESSION['uid'] == $user_id)
                {
                        // Update the current user's permissions
                        set_user_permissions($username);
                }

                // Refresh the permissions in the active sessions of the user
                refresh_permissions_in_sessions_of_user($user_id);

                // Write debug log
                write_debug_log("The new permissions were added to the \"" . $username . "\" user.");
        }

	// Close the database connection
	db_close($db);
}

/*****************************
 * FUNCTION: GET ADMIN USERS *
 *****************************/
function get_admin_users()
{
	// Open the database connection
	$db = db_open();

	// Get all users with an admin role
	$stmt = $db->prepare("
		SELECT `value`, `username` FROM `user` WHERE admin = 1;
	");
	$stmt->execute();
	$admin_users = $stmt->fetchAll(PDO::FETCH_ASSOC);

	// Close the database connection
	db_close($db);

	// Return the list of admin users
	return $admin_users;
}

/************************************************
 * FUNCTION: CHECK REVIEW PERMISSION BY RISK ID *
 ************************************************/
function check_review_permission_by_risk_id($risk_id)
{
	// Get the calcualted risk for this risk id
	$calculated_risk = get_calculated_risk_by_id($risk_id);

	require_once realpath(__DIR__ . '/ce_risk_scoring.php');
	$scores = get_risk_scores((int) $risk_id);
	if ($scores !== false) {
		$level = get_risk_level_display_from_scores_package($scores, 'inherent')['level'];
	} else {
		$level = get_risk_level_name($calculated_risk);
	}

	// Get the risk level display names
	$very_high_display_name = get_risk_level_display_name('Very High');
	$high_display_name      = get_risk_level_display_name('High');
	$medium_display_name    = get_risk_level_display_name('Medium');
	$low_display_name       = get_risk_level_display_name('Low');
	$insignificant_display_name = get_risk_level_display_name('Insignificant');

	// If the user has permission to review the current level
	if (($level == $very_high_display_name && has_permission("review_veryhigh")) || ($level == $high_display_name && has_permission("review_high")) || ($level == $medium_display_name && has_permission("review_medium")) || ($level == $low_display_name && has_permission("review_low")) || ($level == $insignificant_display_name && has_permission("review_insignificant")))
	{
		// Review is approved
		$approved = true;
	}
	// Otherwise the review is not approved
	else $approved = false;

	// Return the approved status
	return $approved;
}

/**********************************************
 * CENTRALIZED RBAC-BASED PERMISSION FUNCTIONS *
 **********************************************/

/**
 * Audit trail for RBAC decisions
 * Logs permission decisions for security auditing
 *
 * @param int $user_id User ID
 * @param int $risk_id Risk ID
 * @param string $decision ALLOW or DENY
 * @param string $reason Reason for the decision
 * @param string $matched_rule Rule that matched (if any)
 * @return bool True if log was stored successfully
 */
function log_rbac_decision($user_id, $risk_id, $decision, $reason, $matched_rule = null) {
    $audit_log = [
        'user_id' => $user_id,
        'risk_id' => $risk_id,
        'decision' => $decision,
        'reason' => $reason,
        'matched_rule' => $matched_rule,
        'timestamp' => date('Y-m-d H:i:s'),
        'ip_address' => $_SERVER['REMOTE_ADDR'] ?? 'CLI',
        'user_agent' => $_SERVER['HTTP_USER_AGENT'] ?? 'CLI'
    ];
    
    // Log to error_log for now (can be extended to database later)
    error_log('RBAC_DECISION: ' . json_encode($audit_log));
    
    return true;
}

/**
 * RiskPolicy - Policy Engine Wrapper for RBAC
 * Provides a policy-based architecture around RBAC functions
 */
class RiskPolicy {
    /**
     * Check if user can view a specific risk
     * Wrapper around can_view_risk() for policy-based architecture
     *
     * @param int $user_id User ID
     * @param array $risk Risk data
     * @param bool $use_cache Whether to use cached assignments (default: true)
     * @return bool True if user can view the risk, false otherwise
     */
    public static function view($user_id, $risk, $use_cache = true) {
        $result = can_view_risk($user_id, $risk, $use_cache);
        
        // Log the decision for audit trail
        $risk_id = $risk['id'] ?? 0;
        $decision = $result ? 'ALLOW' : 'DENY';
        
        // Get explanation for logging
        $explanation = explain_risk_access($user_id, $risk, $use_cache);
        $reason = $explanation['reason'] ?? 'UNKNOWN';
        $matched_rule = $explanation['matched_rule'] ?? null;
        
        log_rbac_decision($user_id, $risk_id, $decision, $reason, $matched_rule);
        
        return $result;
    }

    /**
     * Generic policy check for any action on a risk
     * Currently wraps can_view_risk() but can be extended for other actions
     *
     * @param string $action Action to check (view, edit, delete, etc.)
     * @param int $user_id User ID
     * @param array $risk Risk data
     * @param bool $use_cache Whether to use cached assignments (default: true)
     * @return bool True if user can perform the action, false otherwise
     */
    public static function can($action, $user_id, $risk, $use_cache = true) {
        // For now, only 'view' action is supported
        // Future: implement edit, delete, etc.
        switch (strtolower($action)) {
            case 'view':
                $result = can_view_risk($user_id, $risk, $use_cache);
                
                // Log the decision for audit trail
                $risk_id = $risk['id'] ?? 0;
                $decision = $result ? 'ALLOW' : 'DENY';
                
                // Get explanation for logging
                $explanation = explain_risk_access($user_id, $risk, $use_cache);
                $reason = $explanation['reason'] ?? 'UNKNOWN';
                $matched_rule = $explanation['matched_rule'] ?? null;
                
                log_rbac_decision($user_id, $risk_id, $decision, $reason, $matched_rule);
                
                return $result;
            default:
                // For unsupported actions, default to view permission
                $result = can_view_risk($user_id, $risk, $use_cache);
                
                // Log the decision for audit trail
                $risk_id = $risk['id'] ?? 0;
                $decision = $result ? 'ALLOW' : 'DENY';
                
                // Get explanation for logging
                $explanation = explain_risk_access($user_id, $risk, $use_cache);
                $reason = $explanation['reason'] ?? 'UNKNOWN';
                $matched_rule = $explanation['matched_rule'] ?? null;
                
                log_rbac_decision($user_id, $risk_id, $decision, $reason, $matched_rule);
                
                return $result;
        }
    }

    /**
     * Check if user can access a risk with attribute-based rules
     * Extends RBAC with ABAC (Attribute-Based Access Control)
     *
     * @param int $user_id User ID
     * @param array $risk Risk data
     * @param array $attributes Optional attributes (risk_level, sensitivity, department_tag)
     * @param bool $use_cache Whether to use cached assignments (default: true)
     * @return array Result with 'allowed' boolean and 'reason' string
     */
    public static function canAccessWithAttributes($user_id, $risk, $attributes = [], $use_cache = true) {
        $result = [
            'allowed' => false,
            'reason' => 'UNKNOWN',
            'matched_rule' => null,
            'attribute_checks' => []
        ];

        // First check standard RBAC
        $rbac_allowed = can_view_risk($user_id, $risk, $use_cache);
        $result['attribute_checks'][] = [
            'check' => 'RBAC',
            'result' => $rbac_allowed ? 'PASS' : 'FAIL'
        ];

        // If RBAC denies, no need to check attributes
        if (!$rbac_allowed) {
            $result['reason'] = 'RBAC_DENY';
            $result['matched_rule'] = 'RBAC check failed';
            
            // Log the decision
            $risk_id = $risk['id'] ?? 0;
            log_rbac_decision($user_id, $risk_id, 'DENY', 'RBAC_DENY', 'RBAC check failed');
            
            return $result;
        }

        // ABAC Rules
        $sensitivity = $attributes['sensitivity'] ?? 'NORMAL';
        $risk_level = $attributes['risk_level'] ?? 'LOW';
        $department_tag = $attributes['department_tag'] ?? null;

        // Rule 1: HIGH sensitivity → only GLOBAL_ADMIN
        if (strtoupper($sensitivity) === 'HIGH') {
            $result['attribute_checks'][] = [
                'check' => 'SENSITIVITY_HIGH',
                'result' => 'CHECK'
            ];

            // Check if user is GLOBAL_ADMIN
            $assignments = $use_cache ? get_all_assignments_cached($user_id) : get_all_assignments($user_id);
            $is_global_admin = false;
            foreach ($assignments as $assignment) {
                if (rbac_can((int) $user_id, 'system_admin')) {
                    $is_global_admin = true;
                    break;
                }
            }

            if (!$is_global_admin) {
                $result['allowed'] = false;
                $result['reason'] = 'HIGH_SENSITIVITY_REQUIRES_GLOBAL_ADMIN';
                $result['matched_rule'] = 'sensitivity=HIGH requires GLOBAL_ADMIN';
                $result['attribute_checks'][] = [
                    'check' => 'SENSITIVITY_HIGH',
                    'result' => 'DENY'
                ];
                
                // Log the decision
                $risk_id = $risk['id'] ?? 0;
                log_rbac_decision($user_id, $risk_id, 'DENY', 'HIGH_SENSITIVITY_REQUIRES_GLOBAL_ADMIN', 'sensitivity=HIGH requires GLOBAL_ADMIN');
                
                return $result;
            }

            $result['attribute_checks'][] = [
                'check' => 'SENSITIVITY_HIGH',
                'result' => 'ALLOW'
            ];
        }

        // Rule 2: department mismatch → deny unless override role
        if ($department_tag !== null) {
            $result['attribute_checks'][] = [
                'check' => 'DEPARTMENT_TAG',
                'result' => 'CHECK'
            ];

            // Get user's department from assignments (if available)
            $assignments = $use_cache ? get_all_assignments_cached($user_id) : get_all_assignments($user_id);
            $user_department = null;
            foreach ($assignments as $assignment) {
                if (isset($assignment['department_tag'])) {
                    $user_department = $assignment['department_tag'];
                    break;
                }
            }

            // If user has a department and it doesn't match, check for override
            if ($user_department !== null && $user_department !== $department_tag) {
                // Check for override roles (GLOBAL_ADMIN, CENTER_DIRECTOR)
                $has_override = false;
                foreach ($assignments as $assignment) {
                    if (rbac_can((int) $user_id, 'system_admin')
                        || $assignment['role'] === 'CENTER_DIRECTOR') {
                        $has_override = true;
                        break;
                    }
                }

                if (!$has_override) {
                    $result['allowed'] = false;
                    $result['reason'] = 'DEPARTMENT_MISMATCH_NO_OVERRIDE';
                    $result['matched_rule'] = 'department mismatch requires override role';
                    $result['attribute_checks'][] = [
                        'check' => 'DEPARTMENT_TAG',
                        'result' => 'DENY'
                    ];
                    
                    // Log the decision
                    $risk_id = $risk['id'] ?? 0;
                    log_rbac_decision($user_id, $risk_id, 'DENY', 'DEPARTMENT_MISMATCH_NO_OVERRIDE', 'department mismatch requires override role');
                    
                    return $result;
                }
            }

            $result['attribute_checks'][] = [
                'check' => 'DEPARTMENT_TAG',
                'result' => 'ALLOW'
            ];
        }

        // All checks passed
        $result['allowed'] = true;
        $result['reason'] = 'RBAC_AND_ABAC_ALLOW';
        $result['matched_rule'] = 'All RBAC and ABAC checks passed';
        
        // Log the decision
        $risk_id = $risk['id'] ?? 0;
        log_rbac_decision($user_id, $risk_id, 'ALLOW', 'RBAC_AND_ABAC_ALLOW', 'All RBAC and ABAC checks passed');
        
        return $result;
    }

    /**
     * Just-In-Time Access Validation
     * 
     * Evaluates access on every request with no long-lived trust.
     * Re-checks RBAC + ABAC, includes context signals, and invalidates stale access.
     *
     * @param int $user_id User ID
     * @param array $risk Risk data
     * @param array $context Security context from get_request_security_context()
     * @param string $action Action to perform (view, edit, delete, etc.)
     * @return array Result with allowed, decision, reason, and checks
     */
    public static function evaluateJITAccess($user_id, $risk, $context, $action = 'view') {
        $result = [
            'allowed' => false,
            'decision' => 'DENY',
            'reason' => 'UNKNOWN',
            'checks' => [],
            'context_id' => $context['context_id'] ?? null
        ];

        // Step 1: Validate continuous authentication
        $auth_result = validate_continuous_auth($user_id, $context);
        $result['checks'][] = [
            'check' => 'CONTINUOUS_AUTH',
            'result' => $auth_result['decision'],
            'reason' => $auth_result['reason']
        ];

        // If auth check fails, deny immediately
        if ($auth_result['decision'] === 'DENY') {
            $result['decision'] = 'DENY';
            $result['reason'] = 'CONTINUOUS_AUTH_DENIED: ' . $auth_result['reason'];
            $result['allowed'] = false;
            return $result;
        }

        // If auth check is suspicious, note it but continue
        if ($auth_result['decision'] === 'SUSPICIOUS') {
            $result['decision'] = 'SUSPICIOUS';
            $result['reason'] = 'CONTINUOUS_AUTH_SUSPICIOUS: ' . $auth_result['reason'];
            // Continue with RBAC check but will return SUSPICIOUS if allowed
        }

        // Step 2: Invalidate cache for JIT access (force fresh RBAC check)
        $use_cache = false; // JIT access always uses fresh data

        // Step 3: Check RBAC + ABAC
        if ($action === 'view' && isset($context['sensitivity'])) {
            // Use ABAC for view with sensitivity
            $abac_result = self::canAccessWithAttributes($user_id, $risk, $context, $use_cache);
            $result['checks'][] = [
                'check' => 'RBAC_ABAC',
                'result' => $abac_result['allowed'] ? 'ALLOW' : 'DENY',
                'reason' => $abac_result['reason'],
                'matched_rule' => $abac_result['matched_rule'],
                'attribute_checks' => $abac_result['attribute_checks']
            ];
            
            $result['allowed'] = $abac_result['allowed'];
            if ($result['decision'] !== 'SUSPICIOUS') {
                $result['decision'] = $abac_result['allowed'] ? 'ALLOW' : 'DENY';
                $result['reason'] = $abac_result['reason'];
            }
        } else {
            // Use standard RBAC
            $rbac_result = self::can($action, $user_id, $risk, $use_cache);
            $result['checks'][] = [
                'check' => 'RBAC',
                'result' => $rbac_result ? 'ALLOW' : 'DENY'
            ];
            
            $result['allowed'] = $rbac_result;
            if ($result['decision'] !== 'SUSPICIOUS') {
                $result['decision'] = $rbac_result ? 'ALLOW' : 'DENY';
                $result['reason'] = $rbac_result ? 'RBAC_GRANTED' : 'RBAC_DENIED';
            }
        }

        // Step 4: Final decision logic
        if ($result['decision'] === 'SUSPICIOUS' && $result['allowed']) {
            // Suspicious auth but RBAC allows → SUSPICIOUS (allow but flag)
            $result['reason'] .= ' | RBAC_GRANTED';
        } elseif ($result['decision'] === 'SUSPICIOUS' && !$result['allowed']) {
            // Suspicious auth and RBAC denies → DENY
            $result['decision'] = 'DENY';
            $result['reason'] .= ' | RBAC_DENIED';
        }

        // Log JIT access decision for audit
        $risk_id = $risk['id'] ?? 0;
        log_rbac_decision($user_id, $risk_id, $result['decision'], $result['reason'], 'JIT_ACCESS');

        return $result;
    }
}

/**
 * Normalize risk data for RBAC permission checks
 * Handles field name mismatches between risk data and RBAC assignments
 *
 * @param array $risk Raw risk data from database
 * @return array Normalized risk data with consistent field names
 */
function normalize_risk_for_rbac(array $risk): array {
    $normalized = $risk;
    
    // Map team -> team_id (if team_id doesn't exist)
    if (!isset($normalized['team_id']) && isset($normalized['team'])) {
        $normalized['team_id'] = $normalized['team'];
    }
    
    // Map location -> center_id (if center_id doesn't exist)
    if (!isset($normalized['center_id']) && isset($normalized['location'])) {
        $normalized['center_id'] = $normalized['location'];
    }
    
    // Ensure owner field exists (try multiple possible field names)
    if (!isset($normalized['owner'])) {
        $normalized['owner'] = $normalized['owner_id'] 
            ?? $normalized['created_by'] 
            ?? $normalized['submitted_by'] 
            ?? 0;
    }
    
    // Ensure numeric types for comparison
    $normalized['team_id'] = isset($normalized['team_id']) ? (int)$normalized['team_id'] : 0;
    $normalized['center_id'] = isset($normalized['center_id']) ? (int)$normalized['center_id'] : 0;
    $normalized['owner'] = isset($normalized['owner']) ? (int)$normalized['owner'] : 0;
    
    return $normalized;
}

/**
 * Get all RBAC assignments for a user
 * Helper function to reuse DB logic
 *
 * @param int $user_id User ID
 * @return array Array of RBAC assignments ordered by scope priority
 */
function get_all_assignments($user_id) {
    require_once realpath(__DIR__ . '/rbac_scope.php');

    return get_user_assignments((int) $user_id);
}

/**
 * Get all RBAC assignments for a user with caching
 * Uses APCu cache if available, falls back to DB query
 *
 * @param int $user_id User ID
 * @param int $ttl Cache time-to-live in seconds (default: 300)
 * @return array Array of RBAC assignments ordered by scope priority
 */
function get_all_assignments_cached($user_id, $ttl = 300) {
    $cache_key = "rbac_assignments_{$user_id}";
    
    // Try to get from APCu cache
    if (function_exists('apcu_fetch') && apcu_enabled()) {
        $cached = apcu_fetch($cache_key, $success);
        if ($success) {
            // Cache hit
            if (defined('RBAC_CACHE_DEBUG') && RBAC_CACHE_DEBUG) {
                error_log("RBAC CACHE HIT: user_id={$user_id}");
            }
            return $cached;
        }
        // Cache miss
        if (defined('RBAC_CACHE_DEBUG') && RBAC_CACHE_DEBUG) {
            error_log("RBAC CACHE MISS: user_id={$user_id}");
        }
    }
    
    // Cache miss or APCu not available - fetch from DB
    $assignments = get_all_assignments($user_id);
    
    // Store in cache if available
    if (function_exists('apcu_store') && apcu_enabled()) {
        apcu_store($cache_key, $assignments, $ttl);
    }
    
    return $assignments;
}

/**
 * Check if user can view a specific risk
 * Uses RBAC assignments for scope-based access control
 * Pure function with no side effects
 *
 * @param int $user_id User ID
 * @param array $risk Risk data
 * @param bool $use_cache Whether to use cached assignments (default: true)
 * @return bool True if user can view the risk, false otherwise
 */
function can_view_risk($user_id, $risk, $use_cache = true) {
    // Handle null or invalid risk
    if ($risk === null || !is_array($risk)) {
        return false;
    }

    // Normalize risk data to handle field name mismatches
    $risk = normalize_risk_for_rbac($risk);

    require_once realpath(__DIR__ . '/rbac_scope.php');

    if (rbac_scope_user_may_view_all((int) $user_id)) {
        return true;
    }

    // OWNER check (normalized owner field)
    if ($risk['owner'] === (int)$user_id) {
        return true;
    }

    // SUBMITTED_BY check (user who submitted the risk)
    if (isset($risk['submitted_by']) && $risk['submitted_by'] === (int)$user_id) {
        return true;
    }

    // Get all RBAC assignments for the user (cached or uncached)
    if ($use_cache) {
        $assignments = get_all_assignments_cached($user_id);
    } else {
        $assignments = get_all_assignments($user_id);
    }

    if (empty($assignments)) {
        return false;
    }

    // ANY-MATCH logic: allow if ANY assignment grants access
    foreach ($assignments as $assignment) {
        if (rbac_can((int) $user_id, 'system_admin')) {
            return true;
        }

        // GLOBAL scope allows access to all risks
        if ($assignment['scope_type'] === 'GLOBAL') {
            return true;
        }

        // CENTER scope: allow if center_id matches
        if ($assignment['scope_type'] === 'CENTER') {
            if (!empty($assignment['center_id']) && 
                $risk['center_id'] === (int)$assignment['center_id']) {
                return true;
            }
        }

        // TEAM scope: allow if team_id matches
        if ($assignment['scope_type'] === 'TEAM') {
            if (!empty($assignment['team_id']) && 
                $risk['team_id'] === (int)$assignment['team_id']) {
                return true;
            }
        }

        // CENTER_DIRECTOR with center_id match
        if ($assignment['role'] === 'CENTER_DIRECTOR') {
            if (!empty($assignment['center_id']) && 
                $risk['center_id'] === (int)$assignment['center_id']) {
                return true;
            }
        }

        // TEAM ROLES (TEAM_LEAD, RISK_COORDINATOR) with team_id match
        if (rbac_scope_is_team_operational_assignment($assignment)) {
            if (!empty($assignment['team_id']) && 
                $risk['team_id'] === (int)$assignment['team_id']) {
                return true;
            }
        }
    }

    // No assignment matched - deny access
    return false;
}

/**
 * Explain why a user can or cannot view a risk
 * Returns structured information for debugging
 *
 * @param int $user_id User ID
 * @param array $risk Risk data
 * @param bool $use_cache Whether to use cached assignments (default: true)
 * @return array Structured explanation of access decision
 */
function explain_risk_access($user_id, $risk, $use_cache = true) {
    $explanation = [
        'decision' => 'DENY',
        'reason' => 'UNKNOWN',
        'matched_rule' => null,
        'failed_checks' => []
    ];

    // Handle null or invalid risk
    if ($risk === null || !is_array($risk)) {
        $explanation['reason'] = 'INVALID_RISK_DATA';
        $explanation['failed_checks'][] = 'Risk data is null or not an array';
        return $explanation;
    }

    // Normalize risk data
    $risk = normalize_risk_for_rbac($risk);
    $explanation['normalized_risk'] = $risk;

    require_once realpath(__DIR__ . '/rbac_scope.php');

    if (rbac_scope_user_may_view_all((int) $user_id)) {
        $explanation['decision'] = 'ALLOW';
        $explanation['reason'] = 'PERMISSION';
        $explanation['matched_rule'] = 'view_all_risks|system_admin';
        return $explanation;
    }
    $explanation['failed_checks'][] = 'No view_all_risks / system_admin permission';

    // OWNER check
    if ($risk['owner'] === (int)$user_id) {
        $explanation['decision'] = 'ALLOW';
        $explanation['reason'] = 'OWNER';
        $explanation['matched_rule'] = 'owner match';
        return $explanation;
    }
    $explanation['failed_checks'][] = 'Not the owner (owner=' . $risk['owner'] . ', user_id=' . $user_id . ')';

    // SUBMITTED_BY check
    if (isset($risk['submitted_by']) && $risk['submitted_by'] === (int)$user_id) {
        $explanation['decision'] = 'ALLOW';
        $explanation['reason'] = 'SUBMITTED_BY';
        $explanation['matched_rule'] = 'submitted_by match';
        return $explanation;
    }
    if (isset($risk['submitted_by'])) {
        $explanation['failed_checks'][] = 'Not the submitter (submitted_by=' . $risk['submitted_by'] . ', user_id=' . $user_id . ')';
    }

    // Get RBAC assignments (cached or uncached)
    if ($use_cache) {
        $assignments = get_all_assignments_cached($user_id);
    } else {
        $assignments = get_all_assignments($user_id);
    }
    $explanation['assignments'] = $assignments;

    if (empty($assignments)) {
        $explanation['reason'] = 'NO_ASSIGNMENTS';
        $explanation['failed_checks'][] = 'User has no RBAC assignments';
        return $explanation;
    }

    // Check each assignment
    foreach ($assignments as $assignment) {
        if (rbac_can((int) $user_id, 'system_admin')) {
            $explanation['decision'] = 'ALLOW';
            $explanation['reason'] = 'system_admin';
            $explanation['matched_rule'] = 'permission=system_admin';
            return $explanation;
        }

        // GLOBAL scope
        if ($assignment['scope_type'] === 'GLOBAL') {
            $explanation['decision'] = 'ALLOW';
            $explanation['reason'] = 'GLOBAL_SCOPE';
            $explanation['matched_rule'] = 'scope_type=GLOBAL';
            return $explanation;
        }

        // CENTER scope
        if ($assignment['scope_type'] === 'CENTER') {
            if (!empty($assignment['center_id']) && 
                $risk['center_id'] === (int)$assignment['center_id']) {
                $explanation['decision'] = 'ALLOW';
                $explanation['reason'] = 'CENTER_SCOPE_MATCH';
                $explanation['matched_rule'] = 'scope_type=CENTER, center_id=' . $assignment['center_id'];
                return $explanation;
            }
            $explanation['failed_checks'][] = 'CENTER scope mismatch (assignment center_id=' . $assignment['center_id'] . ', risk center_id=' . $risk['center_id'] . ')';
        }

        // TEAM scope
        if ($assignment['scope_type'] === 'TEAM') {
            if (!empty($assignment['team_id']) && 
                $risk['team_id'] === (int)$assignment['team_id']) {
                $explanation['decision'] = 'ALLOW';
                $explanation['reason'] = 'TEAM_SCOPE_MATCH';
                $explanation['matched_rule'] = 'scope_type=TEAM, team_id=' . $assignment['team_id'];
                return $explanation;
            }
            $explanation['failed_checks'][] = 'TEAM scope mismatch (assignment team_id=' . $assignment['team_id'] . ', risk team_id=' . $risk['team_id'] . ')';
        }

        // CENTER_DIRECTOR
        if ($assignment['role'] === 'CENTER_DIRECTOR') {
            if (!empty($assignment['center_id']) && 
                $risk['center_id'] === (int)$assignment['center_id']) {
                $explanation['decision'] = 'ALLOW';
                $explanation['reason'] = 'CENTER_DIRECTOR_MATCH';
                $explanation['matched_rule'] = 'role=CENTER_DIRECTOR, center_id=' . $assignment['center_id'];
                return $explanation;
            }
            $explanation['failed_checks'][] = 'CENTER_DIRECTOR center_id mismatch (assignment center_id=' . $assignment['center_id'] . ', risk center_id=' . $risk['center_id'] . ')';
        }

        // TEAM ROLES
        if (rbac_scope_is_team_operational_assignment($assignment)) {
            if (!empty($assignment['team_id']) && 
                $risk['team_id'] === (int)$assignment['team_id']) {
                $explanation['decision'] = 'ALLOW';
                $explanation['reason'] = 'TEAM_ROLE_MATCH';
                $explanation['matched_rule'] = 'role=' . $assignment['role'] . ', team_id=' . $assignment['team_id'];
                return $explanation;
            }
            $explanation['failed_checks'][] = $assignment['role'] . ' team_id mismatch (assignment team_id=' . $assignment['team_id'] . ', risk team_id=' . $risk['team_id'] . ')';
        }
    }

    $explanation['reason'] = 'NO_SCOPE_MATCH';
    return $explanation;
}

/**
 * Check if user can edit a specific risk
 */
function can_edit_risk($user_id, $risk) {
    if ($risk === null || !is_array($risk)) {
        log_permission_check($user_id, 'can_edit_risk', null, false, ['reason' => 'null_risk']);
        return false;
    }

    require_once realpath(__DIR__ . '/rbac_middleware.php');

    $risk = normalize_risk_for_rbac($risk);

    $allowed = RBACMiddleware::check((int) $user_id, 'risk.edit', [
        'type' => 'risk',
        'id' => $risk['id'] ?? null,
        'owner' => $risk['owner'] ?? null,
        'team_id' => $risk['team_id'] ?? null,
        'center_id' => $risk['center_id'] ?? null,
        'submitted_by' => $risk['submitted_by'] ?? null,
    ]);

    log_permission_check(
        $user_id,
        'can_edit_risk',
        $risk['id'] ?? null,
        $allowed,
        ['reason' => $allowed ? 'middleware' : 'middleware_deny']
    );

    return $allowed;
}

/**
 * Check if user can create a risk in a specific scope
 */
function can_create_risk($user_id, $center_id = null, $team_id = null) {
    if (rbac_can((int) $user_id, 'submit_risks')) {
        log_permission_check($user_id, 'can_create_risk', null, true, ['reason' => 'permission', 'center_id' => $center_id, 'team_id' => $team_id]);
        return true;
    }

    $assignment = rbac_get_primary_assignment($user_id);

    if (!$assignment) {
        return false;
    }

    if (rbac_can((int) $user_id, 'system_admin')) {
        log_permission_check($user_id, 'can_create_risk', null, true, ['permission' => 'system_admin', 'center_id' => $center_id, 'team_id' => $team_id]);
        return true;
    }

    // CENTER_DIRECTOR can create risks in their center
    if ($assignment['role'] === 'CENTER_DIRECTOR' && $assignment['scope_type'] === 'CENTER') {
        if (($center_id ?? null) == $assignment['center_id']) {
            log_permission_check($user_id, 'can_create_risk', null, true, ['role' => 'CENTER_DIRECTOR', 'scope' => 'CENTER', 'center_id' => $assignment['center_id']]);
            return true;
        }
    }

    // TEAM_LEAD can create risks in their team
    if (rbac_scope_is_team_lead_assignment($assignment)) {
        if (($team_id ?? null) == $assignment['team_id']) {
            log_permission_check($user_id, 'can_create_risk', null, true, ['role' => $assignment['role'], 'scope' => 'TEAM', 'team_id' => $assignment['team_id']]);
            return true;
        }
    }

    // RISK_COORDINATOR can create risks in their team
    if (rbac_scope_is_coordinator_assignment($assignment)) {
        if (($team_id ?? null) == $assignment['team_id']) {
            log_permission_check($user_id, 'can_create_risk', null, true, ['role' => $assignment['role'], 'scope' => 'TEAM', 'team_id' => $assignment['team_id']]);
            return true;
        }
    }

    log_permission_check($user_id, 'can_create_risk', null, false, ['role' => $assignment['role'], 'scope' => $assignment['scope_type'], 'center_id' => $center_id, 'team_id' => $team_id]);
    return false;
}

/**
 * Check if user can delete a specific risk
 */
function can_delete_risk($user_id, $risk) {
    // Handle null risk
    if ($risk === null || !is_array($risk)) {
        log_permission_check($user_id, 'can_delete_risk', null, false, ['reason' => 'null_risk']);
        return false;
    }

    $risk_id = isset($risk['id']) ? $risk['id'] : null;

    if (rbac_can((int) $user_id, 'delete_risk')) {
        log_permission_check($user_id, 'can_delete_risk', $risk_id, true, ['reason' => 'permission']);
        return true;
    }

    // Risk owner can always delete their own risk
    if (($risk['owner'] ?? null) == $user_id) {
        log_permission_check($user_id, 'can_delete_risk', $risk_id, true, ['reason' => 'owner']);
        return true;
    }

    $assignment = rbac_get_primary_assignment($user_id);

    if (!$assignment) {
        log_permission_check($user_id, 'can_delete_risk', $risk_id, false, ['reason' => 'no_assignment']);
        return false;
    }

    if (rbac_can((int) $user_id, 'system_admin')) {
        log_permission_check($user_id, 'can_delete_risk', $risk_id, true, ['permission' => 'system_admin']);
        return true;
    }

    // TEAM_LEAD can delete risks in their team
    if (rbac_scope_is_team_lead_assignment($assignment)) {
        if (($risk['team_id'] ?? null) == $assignment['team_id']) {
            log_permission_check($user_id, 'can_delete_risk', $risk_id, true, ['role' => $assignment['role'], 'scope' => 'TEAM', 'team_id' => $assignment['team_id']]);
            return true;
        }
    }

    log_permission_check($user_id, 'can_delete_risk', $risk_id, false, ['role' => $assignment['role'], 'scope' => $assignment['scope_type']]);
    return false;
}

/**
 * User cannot approve a risk they submitted (SoD self-approval).
 */
function rbac_risk_user_is_submitter(int $user_id, array $risk): bool
{
    $submitter = (int) ($risk['submitted_by'] ?? $risk['submitted_by_id'] ?? 0);

    return $submitter > 0 && $submitter === $user_id;
}

/**
 * Level-1 approver: TEAM_LEAD or RISK_MANAGER in matching TEAM scope.
 */
function rbac_scope_is_level1_approver_assignment(array $assignment): bool
{
    if (($assignment['scope_type'] ?? '') !== 'TEAM') {
        return false;
    }
    $role = (string) ($assignment['role'] ?? '');
    if (rbac_scope_is_team_lead_assignment($assignment)) {
        return true;
    }

    return in_array($role, ['RISK_MANAGER', 'RISK_TEAM', 'BR_RISK_TEAM'], true);
}

/**
 * Check if user can approve level 1 (Team Lead / Risk Manager)
 */
function can_approve_level_1($user_id, $risk) {
    // Handle null risk
    if ($risk === null || !is_array($risk)) {
        log_permission_check($user_id, 'can_approve_level_1', null, false, ['reason' => 'null_risk']);
        return false;
    }

    $risk_id = isset($risk['id']) ? $risk['id'] : null;

    if (rbac_risk_user_is_submitter((int) $user_id, $risk)) {
        log_permission_check($user_id, 'can_approve_level_1', $risk_id, false, ['reason' => 'self_submitted', 'result' => 'DENY']);
        if (function_exists('rbac_access_audit_log')) {
            rbac_access_audit_log((int) $user_id, 'approve_level1', $risk_id !== null ? (int) $risk_id : null, false, 'self_submitted');
        }
        return false;
    }

    if (rbac_can((int) $user_id, 'approve_level1')) {
        log_permission_check($user_id, 'can_approve_level_1', $risk_id, true, ['reason' => 'permission', 'result' => 'ALLOW']);
        if (function_exists('rbac_access_audit_log')) {
            rbac_access_audit_log((int) $user_id, 'approve_level1', $risk_id !== null ? (int) $risk_id : null, true, 'can_approve_level_1');
        }
        return true;
    }

    $assignments = get_all_assignments($user_id);

    if (empty($assignments)) {
        log_permission_check($user_id, 'can_approve_level_1', $risk_id, false, ['reason' => 'no_assignment']);
        return false;
    }

    // Check each assignment
    foreach ($assignments as $assignment) {
        if (rbac_can((int) $user_id, 'system_admin')) {
            log_permission_check($user_id, 'can_approve_level_1', $risk_id, true, ['permission' => 'system_admin']);
            return true;
        }

        if (rbac_scope_is_level1_approver_assignment($assignment)) {
            if (($risk['team_id'] ?? null) == $assignment['team_id']) {
                log_permission_check($user_id, 'can_approve_level_1', $risk_id, true, ['role' => $assignment['role'], 'scope' => 'TEAM', 'team_id' => $assignment['team_id']]);
                return true;
            }
        }
    }

    log_permission_check($user_id, 'can_approve_level_1', $risk_id, false, ['reason' => 'no_matching_scope']);
    return false;
}

/**
 * Check if user can approve level 2 (Center Director level)
 */
function can_approve_level_2($user_id, $risk) {
    // Handle null risk
    if ($risk === null || !is_array($risk)) {
        log_permission_check($user_id, 'can_approve_level_2', null, false, ['reason' => 'null_risk']);
        return false;
    }

    $risk_id = isset($risk['id']) ? $risk['id'] : null;

    if (rbac_risk_user_is_submitter((int) $user_id, $risk)) {
        log_permission_check($user_id, 'can_approve_level_2', $risk_id, false, ['reason' => 'self_submitted']);
        return false;
    }

    if (rbac_can((int) $user_id, 'approve_level2')) {
        log_permission_check($user_id, 'can_approve_level_2', $risk_id, true, ['reason' => 'permission']);
        return true;
    }

    $assignments = get_all_assignments($user_id);

    if (empty($assignments)) {
        log_permission_check($user_id, 'can_approve_level_2', $risk_id, false, ['reason' => 'no_assignment']);
        return false;
    }

    // Check each assignment
    foreach ($assignments as $assignment) {
        if (rbac_can((int) $user_id, 'system_admin')) {
            log_permission_check($user_id, 'can_approve_level_2', $risk_id, true, ['permission' => 'system_admin']);
            return true;
        }

        // CENTER_DIRECTOR can approve risks in their center
        if ($assignment['role'] === 'CENTER_DIRECTOR' && $assignment['scope_type'] === 'CENTER') {
            if (($risk['center_id'] ?? null) == $assignment['center_id']) {
                log_permission_check($user_id, 'can_approve_level_2', $risk_id, true, ['role' => 'CENTER_DIRECTOR', 'scope' => 'CENTER', 'center_id' => $assignment['center_id']]);
                return true;
            }
        }
    }

    log_permission_check($user_id, 'can_approve_level_2', $risk_id, false, ['reason' => 'no_matching_scope']);
    return false;
}

/**
 * Get RBAC scope filter for risk queries (SQL fragment, no leading WHERE).
 *
 * Primary scope: risks.team_id and risks.center_id from rbac_assignments.
 * When $include_legacy_owner is true, also allows risks.owner = user (migration only).
 *
 * @param int  $user_id
 * @param bool $include_legacy_owner Default false — set true only for explicit migration scripts
 * @return string SQL condition usable after AND (e.g. on alias `r` use risks.* prefix in fragment)
 */
function get_risk_scope_filter($user_id, $include_legacy_owner = false) {
    $user_id = (int) $user_id;

    require_once realpath(__DIR__ . '/rbac_scope.php');

    $filter = rbac_scope_build_risk_sql_filter($user_id, 'view');

    if ($include_legacy_owner === null) {
        $include_legacy_owner = defined('RBAC_COMPAT_MODE') && RBAC_COMPAT_MODE;
    }

    if ($include_legacy_owner && $filter !== '1=1' && strpos($filter, 'risks.owner') === false) {
        if ($filter === '0=1') {
            return '(risks.owner = ' . $user_id . ')';
        }

        return '(' . $filter . ' OR (risks.owner = ' . $user_id . '))';
    }

    return $filter;
}

/**
 * RBAC scope for reporting/API queries with a risks table alias (unifies with get_risk_scope_filter).
 *
 * @return array{condition:string,params:array<int,mixed>}
 */
function get_risk_scope_query_fragment(int $user_id, string $risks_alias = 'r', ?bool $include_legacy_owner = null): array
{
    if ($include_legacy_owner === null) {
        $include_legacy_owner = defined('RBAC_COMPAT_MODE') && RBAC_COMPAT_MODE;
    }

    $filter = get_risk_scope_filter($user_id, $include_legacy_owner);

    if ($filter === '1=1') {
        return ['condition' => '1=1', 'params' => []];
    }
    if ($filter === '0=1') {
        return ['condition' => '0=1', 'params' => []];
    }

    $alias = preg_replace('/[^a-zA-Z0-9_]/', '', $risks_alias) ?: 'r';
    $condition = str_replace('risks.', $alias . '.', $filter);

    return ['condition' => $condition, 'params' => []];
}

/**
 * Whether a user may access a risk under the current RBAC scope filter.
 */
function user_can_access_risk_in_scope($user_id, $risk_id) {
    $user_id = (int)$user_id;
    $risk_id = (int)$risk_id;

    if ($user_id <= 0 || $risk_id <= 0) {
        return false;
    }

    require_once realpath(__DIR__ . '/rbac_middleware.php');

    $db = db_open();
    $stmt = $db->prepare('SELECT id, owner, team_id, center_id, submitted_by FROM risks WHERE id = :risk_id LIMIT 1');
    $stmt->bindValue(':risk_id', $risk_id, PDO::PARAM_INT);
    $stmt->execute();
    $risk = $stmt->fetch(PDO::FETCH_ASSOC);
    db_close($db);

    if (!$risk) {
        return false;
    }

    return RBACMiddleware::check($user_id, 'risk.view', [
        'type' => 'risk',
        'id' => (int) $risk['id'],
        'owner' => (int) ($risk['owner'] ?? 0),
        'team_id' => (int) ($risk['team_id'] ?? 0),
        'center_id' => (int) ($risk['center_id'] ?? 0),
        'submitted_by' => (int) ($risk['submitted_by'] ?? 0),
    ]);
}

/**
 * Whether a user may modify a specific risk (scoped edit — not view_all bypass).
 */
function user_can_modify_risk_in_scope($user_id, $risk_id) {
    $user_id = (int) $user_id;
    $risk_id = (int) $risk_id;

    if ($user_id <= 0 || $risk_id <= 0) {
        return false;
    }

    require_once realpath(__DIR__ . '/rbac_middleware.php');

    $db = db_open();
    $stmt = $db->prepare('SELECT id, owner, team_id, center_id, submitted_by FROM risks WHERE id = :risk_id LIMIT 1');
    $stmt->bindValue(':risk_id', $risk_id, PDO::PARAM_INT);
    $stmt->execute();
    $risk = $stmt->fetch(PDO::FETCH_ASSOC);
    db_close($db);

    if (!$risk) {
        return false;
    }

    return RBACMiddleware::check($user_id, 'risk.edit', [
        'type' => 'risk',
        'id' => (int) $risk['id'],
        'owner' => (int) ($risk['owner'] ?? 0),
        'team_id' => (int) ($risk['team_id'] ?? 0),
        'center_id' => (int) ($risk['center_id'] ?? 0),
        'submitted_by' => (int) ($risk['submitted_by'] ?? 0),
    ]);
}

/***********************************************
 * FUNCTION: LOG PERMISSION CHECK             *
 * Logs permission check results for debugging
 ***********************************************/
function log_permission_check($user_id, $action, $risk_id, $result, $details = []) {
    $db = db_open();

    try {
        $stmt = $db->prepare("
            INSERT INTO permission_log (user_id, action, risk_id, result, details, timestamp)
            VALUES (:user_id, :action, :risk_id, :result, :details, NOW())
        ");
        $stmt->bindValue(':user_id', $user_id, PDO::PARAM_INT);
        $stmt->bindValue(':action', $action, PDO::PARAM_STR);
        $stmt->bindValue(':risk_id', $risk_id, PDO::PARAM_INT);
        $stmt->bindValue(':result', $result ? 1 : 0, PDO::PARAM_INT);
        $stmt->bindValue(':details', json_encode($details), PDO::PARAM_STR);
        $stmt->execute();
    } catch (Exception $e) {
        // If log table doesn't exist, create it
        try {
            $stmt = $db->prepare("
                CREATE TABLE IF NOT EXISTS permission_log (
                    id INT AUTO_INCREMENT PRIMARY KEY,
                    user_id INT NOT NULL,
                    action VARCHAR(50) NOT NULL,
                    risk_id INT,
                    result TINYINT(1) NOT NULL,
                    details TEXT,
                    timestamp DATETIME NOT NULL,
                    INDEX (user_id),
                    INDEX (action),
                    INDEX (timestamp)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8
            ");
            $stmt->execute();

            // Retry the insert
            $stmt = $db->prepare("
                INSERT INTO permission_log (user_id, action, risk_id, result, details, timestamp)
                VALUES (:user_id, :action, :risk_id, :result, :details, NOW())
            ");
            $stmt->bindValue(':user_id', $user_id, PDO::PARAM_INT);
            $stmt->bindValue(':action', $action, PDO::PARAM_STR);
            $stmt->bindValue(':risk_id', $risk_id, PDO::PARAM_INT);
            $stmt->bindValue(':result', $result ? 1 : 0, PDO::PARAM_INT);
            $stmt->bindValue(':details', json_encode($details), PDO::PARAM_STR);
            $stmt->execute();
        } catch (Exception $e2) {
            // Silently fail if logging fails
        }
    }

    db_close($db);
}

/***********************************************
 * FUNCTION: DEBUG USER PERMISSIONS             *
 * Returns detailed permission information for a user
 ***********************************************/
function debug_user_permissions($user_id) {
    $db = db_open();

    // Get user info
    $stmt = $db->prepare("SELECT value, name, email, admin FROM user WHERE value = :user_id");
    $stmt->bindParam(':user_id', $user_id, PDO::PARAM_INT);
    $stmt->execute();
    $user = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$user) {
        db_close($db);
        return ['error' => 'User not found'];
    }

    require_once realpath(__DIR__ . '/rbac_unified.php');
    if (rbac_unified_table_exists('role_scopes')) {
        $stmt = $db->prepare("
            SELECT rs.id, rs.user_id, r.slug AS role, rs.scope_type, rs.center_id, rs.team_id,
                   c.name AS center_name, t.name AS team_name
            FROM role_scopes rs
            INNER JOIN roles r ON r.id = rs.role_id
            LEFT JOIN centers c ON rs.center_id = c.id
            LEFT JOIN team t ON rs.team_id = t.value
            WHERE rs.user_id = :user_id
            ORDER BY r.slug, rs.scope_type
        ");
        $stmt->bindParam(':user_id', $user_id, PDO::PARAM_INT);
        $stmt->execute();
        $assignments = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } else {
        $assignments = get_all_assignments($user_id);
    }

    // Get user's business role
    $stmt = $db->prepare("
        SELECT ubr.value, ubr.name, ubr.admin, ubr.default
        FROM user_business_roles ubr
        INNER JOIN user u ON u.role_id = ubr.value
        WHERE u.value = :user_id
    ");
    $stmt->bindParam(':user_id', $user_id, PDO::PARAM_INT);
    $stmt->execute();
    $business_role = $stmt->fetch(PDO::FETCH_ASSOC);

    // Get risk scope filter
    $scope_filter = get_risk_scope_filter($user_id);

    // Get count of accessible risks
    $stmt = $db->prepare("SELECT COUNT(*) FROM risks WHERE " . $scope_filter);
    $stmt->execute();
    $accessible_risk_count = (int)$stmt->fetchColumn();

    db_close($db);

    return [
        'user' => [
            'id' => (int)$user['value'],
            'name' => $user['name'],
            'email' => $user['email'],
            'is_admin' => rbac_unified_is_system_admin((int) $user['value']),
        ],
        'role_scopes' => $assignments,
        'rbac_assignments' => $assignments,
        'business_role' => $business_role,
        'scope_filter' => $scope_filter,
        'accessible_risk_count' => $accessible_risk_count,
        'permissions_summary' => [
            'can_view_risk' => true, // Simplified check
            'can_edit_risk' => true, // Simplified check
            'can_create_risk' => true, // Simplified check
            'can_delete_risk' => true, // Simplified check
            'can_approve_level_1' => !empty(array_filter($assignments, 'rbac_scope_is_level1_approver_assignment')),
            'can_approve_level_2' => !empty(array_filter($assignments, fn($a) => $a['role'] === 'CENTER_DIRECTOR' && $a['scope_type'] === 'CENTER'))
        ]
    ];
}

?>