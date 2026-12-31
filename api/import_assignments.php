<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
* License, v. 2.0. If a copy of the MPL was not distributed with this
* file, You can obtain one at http://mozilla.org/MPL/2.0/. */

require_once(realpath(__DIR__ . '/../includes/functions.php'));
require_once(realpath(__DIR__ . '/../includes/rbac_unified_store.php'));
require_once(realpath(__DIR__ . '/../includes/rbac_sod.php'));

header('Content-Type: application/json');

// Unified API security middleware
require_once(realpath(__DIR__ . '/../includes/api_secure_full.php'));

// Initialize security with CSRF validation (POST request)
$user_id = api_secure_init(true);

// Check RBAC - GLOBAL_ADMIN required
api_require_role('GLOBAL_ADMIN', $user_id);
$current_user_id = $user_id;

if (!isset($_FILES['csv_file']) || $_FILES['csv_file']['error'] !== UPLOAD_ERR_OK) {
    echo json_encode(['success' => false, 'message' => 'No file uploaded or upload error']);
    exit;
}

$file = $_FILES['csv_file']['tmp_name'];
$handle = fopen($file, 'r');

if ($handle === false) {
    echo json_encode(['success' => false, 'message' => 'Failed to open CSV file']);
    exit;
}

// Read header
$header = fgetcsv($handle);
if ($header === false) {
    fclose($handle);
    echo json_encode(['success' => false, 'message' => 'Failed to read CSV header']);
    exit;
}

// Normalize header keys
$header = array_map('strtolower', array_map('trim', $header));

// Find column indices
$email_col = array_search('user_email', $header);
$role_col = array_search('role', $header);
$center_col = array_search('center', $header);
$team_col = array_search('team', $header);

if ($email_col === false || $role_col === false) {
    fclose($handle);
    echo json_encode(['success' => false, 'message' => 'CSV must contain user_email and role columns']);
    exit;
}

$imported = 0;
$errors = [];
$sod_warnings = [];
$row_number = 1;

try {
    $db = db_open();
    
    while (($row = fgetcsv($handle)) !== false) {
        $row_number++;
        
        if (empty($row[$email_col])) {
            $errors[] = "Row $row_number: user_email is required";
            continue;
        }
        
        $email = trim($row[$email_col]);
        $role = function_exists('rbac_unified_role_slug_from_request')
            ? rbac_unified_role_slug_from_request(trim($row[$role_col]))
            : trim($row[$role_col]);
        $center_name = $center_col !== false ? trim($row[$center_col]) : '';
        $team_name = $team_col !== false ? trim($row[$team_col]) : '';
        
        // Validate role
        $valid_roles = ['GLOBAL_ADMIN', 'CENTER_DIRECTOR', 'TEAM_LEAD', 'COORDINATOR', 'RISK_COORDINATOR', 'RISK_SUPERVISOR', 'AUDITOR'];
        if (!in_array($role, $valid_roles, true)) {
            $errors[] = "Row $row_number: Invalid role '$role'. Valid roles: " . implode(', ', $valid_roles);
            continue;
        }
        
        // Get user ID from email
        $stmt = $db->prepare("SELECT value FROM user WHERE email = :email LIMIT 1");
        $stmt->bindParam(':email', $email, PDO::PARAM_STR);
        $stmt->execute();
        $user = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if (!$user) {
            $errors[] = "Row $row_number: User with email '$email' not found";
            continue;
        }
        
        $user_id = $user['value'];
        
        // Determine scope type and get center/team IDs
        $scope_type = 'GLOBAL';
        $center_id = null;
        $team_id = null;
        
        if ($role === 'CENTER_DIRECTOR') {
            $scope_type = 'CENTER';
            if (empty($center_name)) {
                $errors[] = "Row $row_number: CENTER_DIRECTOR requires center";
                continue;
            }
            
            $stmt = $db->prepare("SELECT id FROM centers WHERE name = :name LIMIT 1");
            $stmt->bindParam(':name', $center_name, PDO::PARAM_STR);
            $stmt->execute();
            $center = $stmt->fetch(PDO::FETCH_ASSOC);
            
            if (!$center) {
                $errors[] = "Row $row_number: Center '$center_name' not found";
                continue;
            }
            
            $center_id = $center['id'];
        } elseif ($role === 'TEAM_LEAD') {
            $scope_type = 'TEAM';
            if (empty($center_name) || empty($team_name)) {
                $errors[] = "Row $row_number: TEAM_LEAD requires both center and team";
                continue;
            }
            
            $stmt = $db->prepare("SELECT id FROM centers WHERE name = :name LIMIT 1");
            $stmt->bindParam(':name', $center_name, PDO::PARAM_STR);
            $stmt->execute();
            $center = $stmt->fetch(PDO::FETCH_ASSOC);
            
            if (!$center) {
                $errors[] = "Row $row_number: Center '$center_name' not found";
                continue;
            }
            
            $center_id = $center['id'];
            
            $stmt = $db->prepare("SELECT value FROM team WHERE name = :name AND center_id = :center_id LIMIT 1");
            $stmt->bindParam(':name', $team_name, PDO::PARAM_STR);
            $stmt->bindParam(':center_id', $center_id, PDO::PARAM_INT);
            $stmt->execute();
            $team = $stmt->fetch(PDO::FETCH_ASSOC);
            
            if (!$team) {
                $errors[] = "Row $row_number: Team '$team_name' not found in center '$center_name'";
                continue;
            }
            
            $team_id = $team['value'];
        }
        
        $created_by = (int) ($_SESSION['uid'] ?? 0) ?: null;
        $save = rbac_store_save_scope($user_id, $role, $scope_type, $center_id, $team_id, $created_by);
        if (!$save['success']) {
            if (($save['error'] ?? '') === 'This assignment already exists') {
                $errors[] = "Row $row_number: Duplicate assignment for user '$email' with role '$role'";
            } else {
                $errors[] = "Row $row_number: " . ($save['error'] ?? 'Save failed');
            }
            continue;
        }

        if (!empty($save['sod_warning'])) {
            $sod_warnings[] = "Row $row_number ({$email}): " . $save['sod_warning'];
        }

        $imported++;
    }
    
    fclose($handle);
    db_close($db);
    
    echo json_encode([
        'success' => true,
        'imported' => $imported,
        'errors' => $errors,
        'sod_warnings' => $sod_warnings,
        'sod_mode' => rbac_sod_get_mode(),
        'sod_enforced' => rbac_sod_get_mode() === 'HARD',
    ]);
    
} catch (Exception $e) {
    fclose($handle);
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
}
