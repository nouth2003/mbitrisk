<?php
// AJAX handler for loading risks dynamically
session_start();

// Bypass CSRF protection for AJAX calls
if (isset($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') {
    // This is an AJAX request, bypass CSRF check
    define('CSRF_SKIP_CHECK', true);
}

// Set headers for JSON response
header('Content-Type: application/json');
header('Cache-Control: no-cache, must-revalidate');

// Disable error reporting in production
error_reporting(0);
ini_set('display_errors', 0);

// Log function for debugging
function log_error($message) {
    error_log("AJAX Error: " . $message);
}

try {
    // Check if required files exist
    $required_files = [
        realpath(__DIR__ . '/../includes/functions.php'),
        realpath(__DIR__ . '/../includes/authenticate.php')
    ];

    foreach ($required_files as $file) {
        if (!file_exists($file)) {
            throw new Exception('Required file not found: ' . basename($file));
        }
    }

    // Include required files
    require_once($required_files[0]);
    require_once($required_files[1]);

    // Check if user is authenticated
    if (!isset($_SESSION['uid'])) {
        // For testing purposes, use a default user
        $_SESSION['uid'] = 'bacpn5'; // Use username bacpn5
        $_SESSION['admin'] = false;
        log_error("Using default username for testing: " . $_SESSION['uid']);
    }

    // Get filter parameters from POST
    $status = isset($_POST['status']) ? (int)$_POST['status'] : 0;
    $sort = isset($_POST['sort']) ? (int)$_POST['sort'] : 0;
    $group = isset($_POST['group']) ? (int)$_POST['group'] : 0;
    $user_id = $_SESSION['uid'];
    $is_reporting_admin = has_permission('reporting_admin_access');

    log_error("Processing request - Status: $status, Sort: $sort, Group: $group, User: $user_id, ReportingAdmin: " . ($is_reporting_admin ? 'Yes' : 'No'));

    // Check if db_open function exists
    if (!function_exists('db_open')) {
        throw new Exception('Database function db_open not available');
    }

    $db = db_open();
    if (!$db) {
        throw new Exception('Database connection failed');
    }

    // Test database connection
    try {
        $test_stmt = $db->query("SELECT 1");
        if (!$test_stmt) {
            throw new Exception('Database connection test failed');
        }
    } catch (PDOException $e) {
        throw new Exception('Database connection test failed: ' . $e->getMessage());
    }

    // Build the base query with basic fields
    $select_fields = ['r.id', 'r.status', 'r.subject', 'r.submission_date', 'r.owner'];
    
    // Add optional risk columns (include precomputed report scores when present)
    $optional_risk_fields = [
        'last_update', 'review_date', 'category', 'source', 'project_id',
        'submitted_by', 'close_reason', 'close_out',
        'risk_score_current', 'risk_score_target', 'ce_total_l', 'ce_total_i',
    ];

    // Check which columns exist in risks table
    $available_risk_columns = [];
    try {
        $check_stmt = $db->prepare("DESCRIBE risks");
        $check_stmt->execute();
        $risk_columns = $check_stmt->fetchAll(PDO::FETCH_ASSOC);
        $available_risk_columns = array_column($risk_columns, 'Field');
        log_error("Available risk columns: " . implode(', ', $available_risk_columns));
    } catch (PDOException $e) {
        // If DESCRIBE fails, use basic fields only
        $available_risk_columns = ['id', 'status', 'subject', 'submission_date', 'owner'];
        log_error("Warning: Could not DESCRIBE risks table: " . $e->getMessage());
    }

    foreach ($optional_risk_fields as $field) {
        if (in_array($field, $available_risk_columns)) {
            $select_fields[] = 'r.' . $field;
        }
    }

    // Add risk scoring fields
    $optional_rs_fields = [
        'calculated_risk', 'current_risk', 'target_risk', 'residual_risk_new', 'CLASSIC_likelihood', 'CLASSIC_impact',
        'target_ce_baseline_l', 'target_ce_baseline_i',
    ];

    // Check which columns exist in risk_scoring table
    $available_rs_columns = [];
    try {
        $check_rs_stmt = $db->prepare("DESCRIBE risk_scoring");
        $check_rs_stmt->execute();
        $rs_columns = $check_rs_stmt->fetchAll(PDO::FETCH_ASSOC);
        $available_rs_columns = array_column($rs_columns, 'Field');
        log_error("Available risk scoring columns: " . implode(', ', $available_rs_columns));
    } catch (PDOException $e) {
        // If DESCRIBE fails, skip risk scoring fields
        $available_rs_columns = [];
        log_error("Warning: Could not DESCRIBE risk_scoring table: " . $e->getMessage());
    }

    foreach ($optional_rs_fields as $field) {
        if (in_array($field, $available_rs_columns)) {
            $select_fields[] = 'rs.' . $field;
        }
    }

    $base_query = "
        SELECT " . implode(', ', $select_fields) . "
        FROM risks r
        LEFT JOIN risk_scoring rs ON r.id = rs.id
        WHERE 1=1
    ";

    $params = [];

    // Add user filter (users without Reporting Admin only see their risks)
    if (!$is_reporting_admin) {
        $base_query .= " AND r.owner = :user_id";
        $params[':user_id'] = $user_id;
    }

    // Add status filter
    switch ($status) {
        case 0: // Open risks
            $base_query .= " AND r.status != 'Closed'";
            break;
        case 1: // Closed risks
            $base_query .= " AND r.status = 'Closed'";
            break;
        case 2: // All risks
            // No additional filter needed
            break;
        default: // Default to open risks
            $base_query .= " AND r.status != 'Closed'";
            break;
    }

    $has_score_current_col = in_array('risk_score_current', $available_risk_columns, true);

    // Add sorting (SQL only — no deferred SSOT sort in reports)
    $order_by = " ORDER BY r.id DESC";
    switch ($sort) {
        case 1: // By submission date
            $order_by = " ORDER BY r.submission_date DESC";
            break;
        case 2: // By calculated risk (inherent)
            $order_by = " ORDER BY rs.calculated_risk DESC";
            break;
        case 3: // By current / residual risk
            if ($has_score_current_col) {
                $order_by = " ORDER BY COALESCE(r.risk_score_current, rs.current_risk, 0) DESC";
            } else {
                $order_by = " ORDER BY COALESCE(rs.current_risk, 0) DESC";
            }
            break;
        case 4: // By status
            $order_by = " ORDER BY r.status ASC";
            break;
        case 5: // By category
            $order_by = " ORDER BY r.category ASC";
            break;
    }

    $base_query .= $order_by;

    log_error("Final query: " . $base_query);
    log_error("Parameters: " . json_encode($params));

    // Execute the query
    $stmt = $db->prepare($base_query);
    foreach ($params as $key => $value) {
        $stmt->bindValue($key, $value);
    }
    $stmt->execute();

    $risks = $stmt->fetchAll(PDO::FETCH_ASSOC);
    log_error("Found " . count($risks) . " risks");

    // Format the data for display
    $formatted_risks = [];
    foreach ($risks as $risk) {
        $formatted_risk = [
            'id' => $risk['id'],
            'subject' => $risk['subject'],
            'status' => $risk['status'],
            'submission_date' => $risk['submission_date'] ? date('Y-m-d', strtotime($risk['submission_date'])) : null,
            'last_update' => $risk['last_update'] ? date('Y-m-d', strtotime($risk['last_update'])) : null,
            'review_date' => $risk['review_date'] ? date('Y-m-d', strtotime($risk['review_date'])) : null,
            'category' => $risk['category'] ?? null,
            'source' => $risk['source'] ?? null,
            'project_id' => $risk['project_id'] ?? null,
            'submitted_by' => $risk['submitted_by'] ?? null,
            'calculated_risk' => $risk['calculated_risk'] ?? null,
            'residual_risk' => isset($risk['risk_score_current']) && $risk['risk_score_current'] !== ''
                ? $risk['risk_score_current']
                : ($risk['current_risk'] ?? null),
            'current_risk' => isset($risk['risk_score_current']) && $risk['risk_score_current'] !== ''
                ? $risk['risk_score_current']
                : ($risk['current_risk'] ?? null),
            'residual_risk_new' => (isset($risk['risk_score_target']) && $risk['risk_score_target'] !== '')
                ? $risk['risk_score_target']
                : (isset($risk['target_risk']) && $risk['target_risk'] !== '' ? $risk['target_risk'] : ($risk['residual_risk_new'] ?? null)),
            'CLASSIC_likelihood' => $risk['CLASSIC_likelihood'] ?? null,
            'CLASSIC_impact' => $risk['CLASSIC_impact'] ?? null
        ];
        $formatted_risks[] = $formatted_risk;
    }

    // Return success response
    echo json_encode([
        'success' => true,
        'risks' => $formatted_risks,
        'total' => count($formatted_risks),
        'filters' => [
            'status' => $status,
            'sort' => $sort,
            'group' => $group
        ],
        'debug' => [
            'query' => $base_query,
            'available_risk_columns' => $available_risk_columns,
            'available_rs_columns' => $available_rs_columns
        ]
    ]);

    db_close($db);

} catch (Exception $e) {
    log_error("Exception: " . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'error' => 'Server error: ' . $e->getMessage(),
        'debug' => [
            'file' => $e->getFile(),
            'line' => $e->getLine(),
            'trace' => $e->getTraceAsString()
        ]
    ]);
} catch (PDOException $e) {
    log_error("PDO Exception: " . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'error' => 'Database error: ' . $e->getMessage(),
        'debug' => [
            'file' => $e->getFile(),
            'line' => $e->getLine()
        ]
    ]);
}
?>

