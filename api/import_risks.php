<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * API Endpoint: Import Risks
 * 
 * HTTP POST endpoint for importing risks via API
 * Supports both preview and actual import modes
 * 
 * Request Method: POST
 * Content-Type: multipart/form-data (for file upload)
 * 
 * Parameters:
 *   - action: 'preview' or 'import'
 *   - file: CSV/XLSX file to import
 *   - mapping: JSON string of field mapping (optional)
 *   - strict_validation: 'true' or 'false' (optional, default: false)
 *   - risk_status: Risk status for import (optional, default: 'New')
 *   - prefix_id: Risk prefix ID (optional, default: 0)
 *   - project_id: Project ID (optional, default: 0)
 * 
 * Response: JSON
 * 
 * Authentication: Required (via session or API token)
 */

// Define security constant BEFORE requiring files
define('IN_SIMPLERISK', true);
define('ROOT', realpath(__DIR__ . '/..'));

// Disable error reporting in production
ini_set('display_errors', 0);
error_reporting(0);

// Include required files
require_once(ROOT . '/includes/functions.php');
require_once(ROOT . '/includes/import/ImportService.php');
require_once(ROOT . '/includes/audit_log.php');
require_once(ROOT . '/includes/anomaly_detector.php');
require_once(ROOT . '/includes/api_secure_full.php');
require_once(ROOT . '/includes/api_rbac_guards.php');

// Set JSON content type
header('Content-Type: application/json');

// Initialize response
$response = [
    'success' => false,
    'status' => 'error',
    'message' => '',
    'data' => null
];

try {
    // Check authentication
    if (!isset($_SESSION['uid']) || empty($_SESSION['uid'])) {
        // Check for API token authentication (if implemented)
        $api_token = $_SERVER['HTTP_X_API_TOKEN'] ?? $_POST['api_token'] ?? null;
        
        if ($api_token) {
            // Validate API token (implement if needed)
            $user_id = validateApiToken($api_token);
            if (!$user_id) {
                throw new Exception("Invalid API token");
            }
            $_SESSION['uid'] = $user_id;
        } else {
            throw new Exception("Authentication required");
        }
    }
    
    $user_id = (int) $_SESSION['uid'];

    api_guard_permission('riskmanagement');

    if (!ImportService::userHasRole($user_id, 'GLOBAL_ADMIN')
        && !ImportService::userHasRole($user_id, 'CENTER_DIRECTOR')
        && !ImportService::userHasRole($user_id, 'TEAM_LEAD')
        && !ImportService::userHasRole($user_id, 'COORDINATOR')) {
        throw new Exception('Permission denied: RBAC assignment required for import');
    }
    
} catch (Exception $e) {
    http_response_code(401);
    $response['message'] = $e->getMessage();
    echo json_encode($response);
    exit;
}

// Check request method
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    $response['message'] = "Method not allowed. Use POST.";
    echo json_encode($response);
    exit;
}

// Get action parameter
$action = $_POST['action'] ?? 'preview';

// Validate action
if (!in_array($action, ['preview', 'import'])) {
    http_response_code(400);
    $response['message'] = "Invalid action. Use 'preview' or 'import'.";
    echo json_encode($response);
    exit;
}

try {
    // Handle preview action
    if ($action === 'preview') {
        // Check file upload
        if (!isset($_FILES['file']) || $_FILES['file']['error'] !== UPLOAD_ERR_OK) {
            throw new Exception("File upload required");
        }
        
        $uploaded_file = $_FILES['file']['tmp_name'];
        $file_name = $_FILES['file']['name'];
        
        // Validate file type
        if (!ImportService::isFileTypeSupported($file_name)) {
            throw new Exception("Unsupported file type. Supported: CSV, XLSX, XLS");
        }
        
        // Parse mapping if provided
        $mapping = ImportService::getDefaultMapping();
        if (isset($_POST['mapping'])) {
            $custom_mapping = json_decode($_POST['mapping'], true);
            if ($custom_mapping && is_array($custom_mapping)) {
                $mapping = array_merge($mapping, $custom_mapping);
            }
        }
        
        // Build configuration
        $config = [
            'mapping' => $mapping,
            'preview_mode' => true,
            'preview_limit' => 20,
            'strict_validation' => ($_POST['strict_validation'] ?? 'false') === 'true',
            'skip_empty_rows' => true
        ];
        
        // Process preview
        $result = ImportService::processImport($uploaded_file, $config);
        
        // Build response
        $response['success'] = ($result['status'] !== ImportService::STATUS_FAILED);
        $response['status'] = $result['status'];
        $response['message'] = "Preview completed. Valid: {$result['valid_rows']}, Invalid: {$result['invalid_rows']}";
        $response['data'] = [
            'total_rows' => $result['total_rows'],
            'valid_rows' => $result['valid_rows'],
            'invalid_rows' => $result['invalid_rows'],
            'success_rate' => $result['summary']['success_rate'] ?? 0,
            'ready_for_import' => $result['summary']['ready_for_import'] ?? false,
            'preview_data' => $result['preview_data'] ?? [],
            'warnings' => $result['warnings'] ?? [],
            'errors' => array_slice($result['errors'] ?? [], 0, 20) // Limit errors
        ];
        
        http_response_code(200);
    }
    
    // Handle import action
    if ($action === 'import') {
        // Check if preview was run first (security check)
        $preview_data = ImportService::getPreviewData();
        if (!$preview_data) {
            throw new Exception("Preview required before import. Run preview first.");
        }
        
        // Build import options
        $options = [
            'status' => $_POST['risk_status'] ?? 'New',
            'prefix_id' => (int)($_POST['prefix_id'] ?? 0),
            'project_id' => (int)($_POST['project_id'] ?? 0),
            'skip_invalid' => true
        ];
        
        // Execute import
        $result = ImportService::executeImport($options);
        
        // Log audit event on successful import
        if ($result['success'] && $result['imported'] > 0) {
            $file_name = $_FILES['file']['name'] ?? 'unknown';
            log_risk_import($user_id, $result['imported'], $file_name);
            
            // Check for import anomaly
            check_import_anomaly($user_id, $result['imported']);
        }
        
        // Build response
        $response['success'] = $result['success'];
        $response['status'] = $result['success'] ? 'success' : 'partial';
        $response['message'] = "Import completed. Imported: {$result['imported']}, Failed: {$result['failed']}";
        $response['data'] = [
            'imported' => $result['imported'],
            'failed' => $result['failed'],
            'risk_ids' => $result['risk_ids'] ?? [],
            'details' => $result['details'] ?? []
        ];
        
        if (!$result['success'] && !empty($result['errors'])) {
            $response['errors'] = $result['errors'];
        }
        
        http_response_code($result['success'] ? 200 : 207); // 207 = Multi-Status for partial success
    }
    
} catch (Exception $e) {
    http_response_code(400);
    $response['message'] = $e->getMessage();
    $response['status'] = 'error';
}

// Output JSON response
echo json_encode($response, JSON_PRETTY_PRINT);

/**
 * Validate API token (placeholder for future implementation)
 * 
 * @param string $token API token
 * @return int|null User ID or null if invalid
 */
function validateApiToken($token) {
    // TODO: Implement API token validation
    // This would check against an api_tokens table
    return null;
}
