<?php
// API endpoint for my dynamic risks with user filtering
header('Content-Type: application/json');

// Unified API security middleware
require_once(realpath(__DIR__ . '/../includes/api_secure_full.php'));
$user_id = api_secure_init(false); // GET request, skip CSRF

// Include required files first
require_once('../includes/config.php');
require_once('../includes/functions.php');
require_once('../includes/risk_calculation.php');
require_once('../includes/permissions.php');
require_once('../includes/sidebar_visibility.php');
require_once('../includes/api_rbac.php');
require_once('../includes/renderutils.php');

// Start session if not already started
if (session_status() == PHP_SESSION_NONE) {
    session_start();
}

// Check if user is logged in
if (!isset($_SESSION['uid'])) {
    header('Content-Type: application/json');
    echo json_encode(['error' => 'User not logged in', 'session_status' => session_status()]);
    exit;
}

$current_user_id = (int)$_SESSION['uid'];

if (!api_rbac_can('viewrisks')) {
    header('Content-Type: application/json');
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'Forbidden']);
    exit;
}

// Get parameters
$status = isset($_GET['status']) ? (int)$_GET['status'] : 0;
$sort = isset($_GET['sort']) ? (int)$_GET['sort'] : 0;
$group = isset($_GET['group']) ? (int)$_GET['group'] : 0;

try {
    // Open database connection
    $db = db_open();
    
    if (!$db) {
        throw new Exception('Database connection failed');
    }
    
    // RBAC scope on risks (alias `b` in query below)
    $scope_sql = str_replace('risks.', 'b.', get_risk_scope_filter($current_user_id));
    $where_clause = "WHERE ({$scope_sql})";
    
    // Add status filter
    if ($status == 1) {
        $where_clause .= " AND b.status = 'Closed'";
    } elseif ($status == 2) {
        // All risks - no additional filter
    } else {
        // Default: Open risks (not closed)
        $where_clause .= " AND b.status != 'Closed'";
    }
    
    // Build ORDER BY clause
    $order_clause = "ORDER BY b.id DESC";
    $defer_inherent_sort = false;
    switch ($sort) {
        case 1:
            $order_clause = "ORDER BY b.id ASC";
            break;
        case 2:
            $order_clause = "ORDER BY b.subject ASC";
            break;
        case 3:
            $order_clause = "ORDER BY a.calculated_risk DESC";
            if (risk_calculation_should_defer_score_sort_to_php()) {
                $defer_inherent_sort = true;
                $order_clause = 'ORDER BY b.id ASC';
            }
            break;
        default:
            $order_clause = "ORDER BY a.calculated_risk DESC";
            if (risk_calculation_should_defer_score_sort_to_php()) {
                $defer_inherent_sort = true;
                $order_clause = 'ORDER BY b.id ASC';
            }
            break;
    }
    
    // Build the main query
    $sql = "
        SELECT
            a.calculated_risk,
            a.current_risk as residual_risk,
            a.current_risk as current_risk,
            a.target_risk as residual_risk_new,
            b.*, 
            o.closure_date, j.name AS regulation, b.regulation regulation_id, b.assessment AS risk_assessment, b.notes AS additional_notes,
            v.name AS source, 
            d.name AS category,
            g.name AS owner,
            i.name AS submitted_by,
            k.name AS project,
            p.id AS mitigation_planned
        FROM
            risk_scoring a
            LEFT JOIN risks b ON a.id = b.id
            LEFT JOIN mitigations p ON b.id = p.risk_id
            LEFT JOIN closures o ON b.close_id = o.id
            LEFT JOIN frameworks j ON b.regulation = j.value
            LEFT JOIN source v ON b.source = v.value
            LEFT JOIN category d ON b.category = d.value
            LEFT JOIN user g ON b.owner = g.value
            LEFT JOIN user i ON b.submitted_by = i.value
            LEFT JOIN projects k ON b.project_id = k.value
        {$where_clause}
        GROUP BY b.id
        {$order_clause}
    ";
    
    $stmt = $db->prepare($sql);
    $stmt->execute();
    
    $risks = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    // Close database connection
    db_close($db);

    risk_calculation_apply_ssot_to_risk_rows($risks);
    if ($defer_inherent_sort) {
        risk_calculation_sort_rows_by_ssot($risks, 'inherent', 'DESC');
    }
    
    // Set header and return results
    header('Content-Type: application/json');
    echo json_encode([
        'success' => true,
        'user_id' => $current_user_id,
        'count' => count($risks),
        'risks' => $risks
    ]);
    
} catch (Exception $e) {
    header('Content-Type: application/json');
    echo json_encode([
        'error' => $e->getMessage(),
        'user_id' => $current_user_id ?? 'unknown'
    ]);
}
?>
