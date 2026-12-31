<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
* License, v. 2.0. If a copy of the MPL was not distributed with this
* file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * Map Users to RBAC Roles
 * Auto-assign RBAC roles based on legacy permissions and existing data
 * Run this script to migrate users to the new RBAC system
 */

// Load environment variables
$env_file = realpath(__DIR__ . '/../.env');
if ($env_file && file_exists($env_file)) {
    $lines = file($env_file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    foreach ($lines as $line) {
        if (strpos(trim($line), '#') === 0) continue;
        list($name, $value) = explode('=', $line, 2);
        $_ENV[trim($name)] = trim($value);
    }
}

$host = $_ENV['MYSQL_HOST'] ?? 'mbrisk-db';
$port = $_ENV['MYSQL_PORT'] ?? '3306';
$dbname = $_ENV['MYSQL_DATABASE'] ?? 'mbriskdata';
$username = $_ENV['MYSQL_USER'] ?? 'mbriskuser';
$password = $_ENV['MYSQL_PASSWORD'] ?? '';

try {
    $pdo = new PDO("mysql:host=$host;port=$port;dbname=$dbname", $username, $password);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    
    echo "Connected to database successfully.\n\n";
    
    // Get role IDs
    $stmt = $pdo->query("SELECT id, name FROM rbac_roles");
    $roles = [];
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $roles[$row['name']] = $row['id'];
    }
    
    echo "Loaded roles:\n";
    foreach ($roles as $name => $id) {
        echo "  $name: ID $id\n";
    }
    echo "\n";
    
    // Get all users
    $stmt = $pdo->query("SELECT value, name, admin, enabled FROM user WHERE enabled = 1");
    $users = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    echo "Processing " . count($users) . " enabled users...\n\n";
    
    $mapping_count = 0;
    
    foreach ($users as $user) {
        $user_id = $user['value'];
        $user_name = $user['name'];
        $is_admin = $user['admin'] == 1;
        
        echo "Processing user: $user_name (ID: $user_id)\n";
        
        // Check if user already has an RBAC role
        $stmt_check = $pdo->prepare("SELECT COUNT(*) FROM rbac_user_roles WHERE user_id = ?");
        $stmt_check->execute([$user_id]);
        $has_role = $stmt_check->fetchColumn() > 0;
        
        if ($has_role) {
            echo "  - Already has RBAC role, skipping\n\n";
            continue;
        }
        
        // Determine role based on heuristics
        $assigned_role = null;
        $scope_type = 'GLOBAL';
        $center_id = null;
        $team_id = null;
        
        // Rule 1: Admin users
        if ($is_admin) {
            $assigned_role = 'ADMIN';
            $scope_type = 'GLOBAL';
            echo "  - Assigned: ADMIN (admin flag)\n";
        } else {
            // Get user permissions from legacy system
            $stmt_perms = $pdo->prepare("
                SELECT governance, riskmanagement, compliance, assessments, asset, 
                       review_veryhigh, accept_mitigation, review_high, review_medium,
                       review_low, review_insignificant, submit_risks, modify_risks,
                       plan_mitigations, close_risks
                FROM user WHERE value = ?
            ");
            $stmt_perms->execute([$user_id]);
            $permissions = $stmt_perms->fetch(PDO::FETCH_ASSOC);
            
            // Count risk-related permissions
            $risk_perm_count = 0;
            $risk_permissions = ['governance', 'riskmanagement', 'review_veryhigh', 'review_high', 
                               'review_medium', 'review_low', 'review_insignificant', 'submit_risks', 
                               'modify_risks', 'plan_mitigations', 'close_risks'];
            foreach ($risk_permissions as $perm) {
                if (isset($permissions[$perm]) && $permissions[$perm] == 1) {
                    $risk_perm_count++;
                }
            }
            
            // Check if user has review_cycle_approve permission (from permission_to_user table)
            $stmt_approve = $pdo->prepare("
                SELECT COUNT(*) 
                FROM permission_to_user pu
                JOIN permissions p ON pu.permission_id = p.id
                WHERE pu.user_id = ? AND p.key = 'review_cycle_approve'
            ");
            $stmt_approve->execute([$user_id]);
            $has_approve_permission = $stmt_approve->fetchColumn() > 0;
            
            // Check if user is center director
            $stmt_center = $pdo->prepare("
                SELECT value FROM review_cycle_centers WHERE center_director_user_id = ?
            ");
            $stmt_center->execute([$user_id]);
            $center = $stmt_center->fetch(PDO::FETCH_ASSOC);
            
            // Check if user is team leader
            $stmt_team = $pdo->prepare("
                SELECT value FROM team WHERE team_leader_user_id = ?
            ");
            $stmt_team->execute([$user_id]);
            $team = $stmt_team->fetch(PDO::FETCH_ASSOC);
            
            // Rule 2: Risk managers (users with many risk permissions)
            if ($risk_perm_count >= 5) {
                $assigned_role = 'RISK_MANAGER';
                $scope_type = 'GLOBAL';
                echo "  - Assigned: RISK_MANAGER (has $risk_perm_count risk permissions)\n";
            }
            // Rule 3: Center directors (assigned to center, not team)
            elseif ($center && !$team) {
                $assigned_role = 'CENTER_DIRECTOR';
                $scope_type = 'CENTER';
                $center_id = $center['value'];
                echo "  - Assigned: CENTER_DIRECTOR (center director)\n";
            }
            // Rule 4: Department heads (team leaders with approval)
            elseif ($team && $has_approve_permission) {
                $assigned_role = 'DEPARTMENT_HEAD';
                $scope_type = 'TEAM';
                $team_id = $team['value'];
                echo "  - Assigned: DEPARTMENT_HEAD (team leader with approval)\n";
            }
            // Rule 5: Risk coordinators (team leaders without approval)
            elseif ($team) {
                $assigned_role = 'RISK_COORDINATOR';
                $scope_type = 'TEAM';
                $team_id = $team['value'];
                echo "  - Assigned: RISK_COORDINATOR (team leader without approval)\n";
            }
            // Default: Risk coordinator for regular users
            else {
                $assigned_role = 'RISK_COORDINATOR';
                $scope_type = 'GLOBAL';
                echo "  - Assigned: RISK_COORDINATOR (default)\n";
            }
        }
        
        // Assign role
        if ($assigned_role && isset($roles[$assigned_role])) {
            $role_id = $roles[$assigned_role];
            
            $stmt_assign = $pdo->prepare("
                INSERT INTO rbac_user_roles (user_id, role_id, assigned_by) 
                VALUES (?, ?, 1)
            ");
            $stmt_assign->execute([$user_id, $role_id]);
            
            // Assign scope
            $stmt_scope = $pdo->prepare("
                INSERT INTO rbac_user_scope (user_id, scope_type, center_id, team_id) 
                VALUES (?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE 
                    scope_type = VALUES(scope_type),
                    center_id = VALUES(center_id),
                    team_id = VALUES(team_id)
            ");
            $stmt_scope->execute([$user_id, $scope_type, $center_id, $team_id]);
            
            $mapping_count++;
            echo "  - Role assigned successfully\n\n";
        } else {
            echo "  - ERROR: Could not assign role\n\n";
        }
    }
    
    echo "\n========================================\n";
    echo "Mapping completed successfully.\n";
    echo "Total users mapped: $mapping_count\n";
    echo "========================================\n";
    
} catch (PDOException $e) {
    die("Error: " . $e->getMessage() . "\n");
}
