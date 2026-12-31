<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

require_once(realpath(__DIR__ . '/../includes/vrm_api_bootstrap.php'));
require_once(realpath(__DIR__ . '/../includes/vrm_api_security.php'));
require_once(realpath(__DIR__ . '/../includes/vrm_reporting_sql.php'));
require_once(realpath(__DIR__ . '/../includes/vrm_risk_code.php'));
require_once(realpath(__DIR__ . '/../includes/vrm_ui_access.php'));

$ctx = vrm_api_json_bootstrap('view');
$db = $ctx['db'];
$req = $ctx['request'];
$action = $ctx['action'];
$currentUserId = (int)$ctx['user_id'];
vrm_api_require_thirdparty_capability($currentUserId, VRM_CAP_THIRDPARTY_REPORT_VIEW);
$filters = vrm_reporting_parse_filters($req);

$vrmVisSql = vrm_sql_assessment_visibility($db, $currentUserId, 'a');

/**
 * Run reporting query; on failure return JSON error instead of breaking DataTables Ajax.
 *
 * @return mysqli_result|false
 */
function vrm_reporting_mysqli_query(mysqli $db, string $query, string $context)
{
    $result = mysqli_query($db, $query);
    if ($result === false) {
        error_log('[VRM reporting] ' . $context . ': ' . mysqli_error($db));
        header('Content-Type: application/json; charset=UTF-8');
        http_response_code(500);
        echo json_encode([
            'success' => false,
            'message' => 'Report query failed',
            'data' => [],
        ]);
        mysqli_close($db);
        exit;
    }

    return $result;
}

switch ($action) {
    case 'executive_summary':
        $summary = [];

        $query = "SELECT COUNT(*) AS count FROM vendors WHERE status = 'Active'";
        $result = mysqli_query($db, $query);
        $summary['total_vendors'] = $result ? (int)mysqli_fetch_assoc($result)['count'] : 0;

        $approvedWhere = "status = 'Approved'";
        if ($vrmVisSql !== null) {
            $approvedWhere .= ' AND ' . $vrmVisSql;
        }
        $query = "SELECT COUNT(*) as count FROM vendor_risk_assessments a WHERE {$approvedWhere}";
        $result = mysqli_query($db, $query);
        $summary['approved_assessments'] = mysqli_fetch_assoc($result)['count'];

        $hrWhere = "v.criticality IN ('High', 'Critical') AND a.status = 'Approved'";
        if ($vrmVisSql !== null) {
            $hrWhere .= ' AND ' . $vrmVisSql;
        }
        $query = "SELECT COUNT(DISTINCT v.id) as count 
                 FROM vendors v 
                 INNER JOIN vendor_risk_assessments a ON v.id = a.vendor_id 
                 WHERE {$hrWhere}";
        $result = mysqli_query($db, $query);
        $summary['high_risk_vendors'] = mysqli_fetch_assoc($result)['count'];

        $openWhere = "a.status = 'Approved' AND ri.status IN ('Open', 'In Progress')";
        if ($vrmVisSql !== null) {
            $openWhere .= ' AND ' . $vrmVisSql;
        }
        $query = "SELECT COUNT(*) as count 
                 FROM vendor_risk_items ri 
                 INNER JOIN vendor_risk_assessments a ON ri.assessment_id = a.id 
                 WHERE {$openWhere}";
        $result = mysqli_query($db, $query);
        $summary['open_risks'] = mysqli_fetch_assoc($result)['count'];

        echo json_encode(['success' => true, 'summary' => $summary]);
        break;

    case 'top_risks':
        $topRisks = [];

        $whereClause = 'WHERE 1=1';
        if ($filters['status'] !== null) {
            $whereClause .= " AND a.status = '" . mysqli_real_escape_string($db, $filters['status']) . "'";
        } else {
            $whereClause .= " AND a.status = 'Approved'";
        }
        if ($filters['vendor_id'] !== null) {
            $whereClause .= ' AND a.vendor_id = ' . $filters['vendor_id'];
        }
        if ($filters['assessment_year'] !== null) {
            $whereClause .= ' AND a.assessment_year = ' . $filters['assessment_year'];
        }
        if ($filters['category'] !== null) {
            $catEsc = mysqli_real_escape_string($db, $filters['category']);
            $whereClause .= " AND COALESCE(rt.category, 'Custom') = '{$catEsc}'";
        }
        if ($vrmVisSql !== null) {
            $whereClause .= ' AND ' . $vrmVisSql;
        }

        $riskScoreSql = vrm_sql_raw25_score_zero_if_null('ri.residual_impact', 'ri.residual_likelihood');

        $riskCodeCol = vrm_vendor_risk_items_supports_risk_code($db) ? 'ri.risk_code,' : '';
        $query = "SELECT 
                     ri.id as risk_item_id,
                     {$riskCodeCol}
                     v.name as vendor_name,
                     ri.title as risk_title,
                     COALESCE(rt.category, 'Custom') as category,
                     ri.residual_impact,
                     ri.residual_likelihood,
                     ri.status,
                     ri.owner,
                     ri.description,
                     ri.control,
                     ri.mitigation,
                     {$riskScoreSql} as risk_score
                 FROM vendor_risk_items ri
                 INNER JOIN vendor_risk_assessments a ON ri.assessment_id = a.id
                 INNER JOIN vendors v ON a.vendor_id = v.id
                 LEFT JOIN vendor_risk_templates rt ON ri.template_risk_id = rt.id
                 $whereClause
                 ORDER BY risk_score DESC, ri.title
                 LIMIT 50";

        $result = mysqli_query($db, $query);
        $rank = 1;
        while ($row = mysqli_fetch_assoc($result)) {
            $row['rank'] = $rank++;
            $rid = isset($row['risk_item_id']) ? (int) $row['risk_item_id'] : (int) ($row['id'] ?? 0);
            $row['risk_id'] = vrm_risk_item_display_id($row);
            $row['risk_item_id'] = $rid;
            $topRisks[] = $row;
        }

        echo json_encode(['success' => true, 'data' => $topRisks]);
        break;

    case 'vendor_summary':
        $vendorSummaries = [];

        $whereClause = 'WHERE 1=1';
        if ($filters['vendor_id'] !== null) {
            $whereClause .= ' AND v.id = ' . $filters['vendor_id'];
        }
        if ($filters['assessment_year'] !== null) {
            $whereClause .= ' AND a.assessment_year = ' . $filters['assessment_year'];
        }
        if ($filters['status'] !== null) {
            $whereClause .= " AND a.status = '" . mysqli_real_escape_string($db, $filters['status']) . "'";
        }
        if ($vrmVisSql !== null) {
            $whereClause .= ' AND ' . $vrmVisSql;
        }

        $avgScoreExpr = 'AVG(' . vrm_sql_raw25_score_null_if_incomplete('ri.residual_impact', 'ri.residual_likelihood') . ')';

        $query = "SELECT 
                     v.id as vendor_id,
                     v.name as vendor_name,
                     v.service_type,
                     v.criticality,
                     COALESCE(a.status, 'No Assessment') as assessment_status,
                     COUNT(ri.id) as total_risks,
                     SUM(CASE 
                         WHEN ri.residual_impact IN ('High', 'Very High') OR ri.residual_likelihood IN ('High', 'Very High') 
                         THEN 1 ELSE 0 END) as high_risks,
                     SUM(CASE 
                         WHEN (ri.residual_impact = 'Medium' OR ri.residual_likelihood = 'Medium') 
                         AND ri.residual_impact NOT IN ('High', 'Very High') 
                         AND ri.residual_likelihood NOT IN ('High', 'Very High')
                         THEN 1 ELSE 0 END) as medium_risks,
                     SUM(CASE 
                         WHEN ri.residual_impact IN ('Very Low', 'Low') 
                         AND ri.residual_likelihood IN ('Very Low', 'Low')
                         THEN 1 ELSE 0 END) as low_risks,
                     {$avgScoreExpr} as avg_risk_score,
                     DATE_FORMAT(a.updated_at, '%Y-%m-%d') as last_updated
                 FROM vendors v
                 LEFT JOIN vendor_risk_assessments a ON v.id = a.vendor_id
                 LEFT JOIN vendor_risk_items ri ON a.id = ri.assessment_id
                 $whereClause
                 GROUP BY v.id, v.name, v.service_type, v.criticality, a.status, a.updated_at
                 ORDER BY v.name";

        $result = vrm_reporting_mysqli_query($db, $query, 'vendor_summary');
        while ($row = mysqli_fetch_assoc($result)) {
            $vendorSummaries[] = $row;
        }

        echo json_encode(['success' => true, 'data' => $vendorSummaries]);
        break;

    case 'template_comparison':
        $templateComparisons = [];

        $whereClause = 'WHERE rt.is_active = 1';
        if ($filters['vendor_id'] !== null) {
            $whereClause .= ' AND a.vendor_id = ' . $filters['vendor_id'];
        }
        if ($filters['assessment_year'] !== null) {
            $whereClause .= ' AND a.assessment_year = ' . $filters['assessment_year'];
        }
        if ($vrmVisSql !== null) {
            $whereClause .= ' AND ' . $vrmVisSql;
        }

        $avgInh = 'AVG(' . vrm_sql_raw25_score_null_if_incomplete('ri.inherent_impact', 'ri.inherent_likelihood') . ')';
        $avgCur = 'AVG(' . vrm_sql_raw25_score_null_if_incomplete('ri.current_impact', 'ri.current_likelihood') . ')';
        $avgRes = 'AVG(' . vrm_sql_raw25_score_null_if_incomplete('ri.residual_impact', 'ri.residual_likelihood') . ')';

        $query = "SELECT 
                     rt.id as template_id,
                     rt.title as template_title,
                     rt.category,
                     {$avgInh} as avg_inherent_score,
                     {$avgCur} as avg_current_score,
                     {$avgRes} as avg_residual_score,
                     COUNT(DISTINCT a.vendor_id) as vendors_affected,
                     (COUNT(CASE WHEN ri.control IS NOT NULL AND ri.control != '' THEN 1 END) * 100.0 / COUNT(*)) as mitigation_rate
                 FROM vendor_risk_templates rt
                 LEFT JOIN vendor_risk_items ri ON rt.id = ri.template_risk_id
                 LEFT JOIN vendor_risk_assessments a ON ri.assessment_id = a.id
                 $whereClause
                 GROUP BY rt.id, rt.title, rt.category
                 HAVING COUNT(ri.id) > 0
                 ORDER BY avg_residual_score DESC";

        $result = mysqli_query($db, $query);
        while ($row = mysqli_fetch_assoc($result)) {
            $templateComparisons[] = $row;
        }

        echo json_encode(['success' => true, 'data' => $templateComparisons]);
        break;

    case 'get_vendors':
        $vendors = [];
        $query = "SELECT id, name FROM vendors WHERE status = 'Active' ORDER BY name";
        $result = mysqli_query($db, $query);
        if ($result) {
            while ($row = mysqli_fetch_assoc($result)) {
                $vendors[] = $row;
            }
        }
        echo json_encode(['success' => true, 'vendors' => $vendors]);
        break;

    case 'get_years':
        $years = [];
        if ($vrmVisSql !== null) {
            $query = "SELECT DISTINCT a.assessment_year
                     FROM vendor_risk_assessments a
                     WHERE {$vrmVisSql}
                     ORDER BY a.assessment_year DESC";
        } else {
            $query = 'SELECT DISTINCT assessment_year FROM vendor_risk_assessments ORDER BY assessment_year DESC';
        }
        $result = mysqli_query($db, $query);
        if ($result) {
            while ($row = mysqli_fetch_assoc($result)) {
                $years[] = $row['assessment_year'];
            }
        }
        echo json_encode(['success' => true, 'years' => $years]);
        break;

    case 'risk_details':
        $riskItemId = (int) ($req['risk_item_id'] ?? 0);
        if ($riskItemId <= 0) {
            echo json_encode(['success' => false, 'message' => 'Invalid risk item id']);
            break;
        }
        vrm_require_risk_item_access($db, $currentUserId, $riskItemId, 'view');
        $riskScoreSql = vrm_sql_raw25_score_zero_if_null('ri.residual_impact', 'ri.residual_likelihood');
        $query = "SELECT 
                     ri.*,
                     v.name as vendor_name,
                     a.assessment_name,
                     rt.category,
                     {$riskScoreSql} as risk_score
                 FROM vendor_risk_items ri
                 INNER JOIN vendor_risk_assessments a ON ri.assessment_id = a.id
                 INNER JOIN vendors v ON a.vendor_id = v.id
                 LEFT JOIN vendor_risk_templates rt ON ri.template_risk_id = rt.id
                 WHERE ri.id = ?";

        $stmt = mysqli_prepare($db, $query);
        mysqli_stmt_bind_param($stmt, 'i', $riskItemId);
        mysqli_stmt_execute($stmt);
        $result = mysqli_stmt_get_result($stmt);

        if ($risk = mysqli_fetch_assoc($result)) {
            echo json_encode(['success' => true, 'risk' => $risk]);
        } else {
            echo json_encode(['success' => false, 'message' => 'Risk item not found']);
        }
        break;

    case 'export':
        $exportType = isset($req['export_type']) && is_string($req['export_type']) ? $req['export_type'] : 'summary';

        if ($exportType === 'summary') {
            header('Content-Type: text/csv');
            header('Content-Disposition: attachment; filename="vendor_risk_summary.csv"');

            $output = fopen('php://output', 'w');
            fputcsv($output, ['Vendor', 'Service Type', 'Criticality', 'Assessment Status', 'Total Risks', 'High Risks', 'Medium Risks', 'Low Risks', 'Avg Risk Score']);

            $avgScoreExpr = 'AVG(' . vrm_sql_raw25_score_null_if_incomplete('ri.residual_impact', 'ri.residual_likelihood') . ')';

            $query = "SELECT 
                         v.name as vendor_name,
                         v.service_type,
                         v.criticality,
                         COALESCE(a.status, 'No Assessment') as assessment_status,
                         COUNT(ri.id) as total_risks,
                         SUM(CASE 
                             WHEN ri.residual_impact IN ('High', 'Very High') OR ri.residual_likelihood IN ('High', 'Very High') 
                             THEN 1 ELSE 0 END) as high_risks,
                         SUM(CASE 
                             WHEN (ri.residual_impact = 'Medium' OR ri.residual_likelihood = 'Medium') 
                             AND ri.residual_impact NOT IN ('High', 'Very High') 
                             AND ri.residual_likelihood NOT IN ('High', 'Very High')
                             THEN 1 ELSE 0 END) as medium_risks,
                         SUM(CASE 
                             WHEN ri.residual_impact IN ('Very Low', 'Low') 
                             AND ri.residual_likelihood IN ('Very Low', 'Low')
                             THEN 1 ELSE 0 END) as low_risks,
                         {$avgScoreExpr} as avg_risk_score
                     FROM vendors v
                     LEFT JOIN vendor_risk_assessments a ON v.id = a.vendor_id
                     LEFT JOIN vendor_risk_items ri ON a.id = ri.assessment_id
                     WHERE 1=1" . ($vrmVisSql !== null ? ' AND ' . $vrmVisSql : '') . "
                     GROUP BY v.id, v.name, v.service_type, v.criticality, a.status
                     ORDER BY v.name";

            $result = mysqli_query($db, $query);
            while ($row = mysqli_fetch_assoc($result)) {
                fputcsv($output, [
                    $row['vendor_name'],
                    $row['service_type'],
                    $row['criticality'],
                    $row['assessment_status'],
                    $row['total_risks'],
                    $row['high_risks'],
                    $row['medium_risks'],
                    $row['low_risks'],
                    $row['avg_risk_score'] ? number_format((float) $row['avg_risk_score'], 1) : 'N/A',
                ]);
            }

            fclose($output);
            exit;
        }
        break;

    default:
        echo json_encode(['success' => false, 'message' => 'Invalid action']);
        break;
}

mysqli_close($db);
