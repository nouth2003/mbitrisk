<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

// Include required configuration files
require_once(realpath(__DIR__ . '/functions.php'));
require_once(realpath(__DIR__ . '/../vendor/autoload.php'));

// Include Laminas Escaper for HTML Output Encoding
$escaper = new simpleriskEscaper();

/****************************************
 * FUNCTION: GET ALL RISKS VIEWER TABLE *
 ****************************************/
function get_all_risks_viewer_table() {
    global $lang, $escaper;

    // Get filter parameters from GET request
    $team_filter = isset($_GET['team']) ? intval($_GET['team']) : 0;
    $risk_level_filter = isset($_GET['risk_level']) ? $_GET['risk_level'] : '';
    $status_filter = isset($_GET['status']) ? $_GET['status'] : '';
    $subject_filter = isset($_GET['subject']) ? trim((string) $_GET['subject']) : '';
    $risk_code_filter = isset($_GET['risk_code']) ? trim((string) $_GET['risk_code']) : '';
    $filter_subject_in_php = ($subject_filter !== '' && function_exists('encryption_extra') && encryption_extra());

    // Pagination parameters
    $page = isset($_GET['page']) ? max(1, intval($_GET['page'])) : 1;
    $per_page = 25; // Number of records per page
    $offset = ($page - 1) * $per_page;
    
    // Start building query
    $query = "
        SELECT r.id, r.status, r.subject, r.risk_code, r.submission_date, r.mitigation_id,
               rs.calculated_risk, rs.current_risk, rs.target_risk AS residual_risk_new,
               u.name as owner_name, t.name as team_name,
               c.name as category_name
        FROM risks r
        LEFT JOIN user u ON r.owner = u.value
        LEFT JOIN team t ON r.team_id = t.value
        LEFT JOIN category c ON r.category = c.value
        LEFT JOIN risk_scoring rs ON r.id = rs.id
        WHERE 1=1
    ";

    $params = array();

    // Apply team filter (only for admin users)
    if ($team_filter > 0 && hasPermission(PERMISSION_ADMIN_MANAGE)) {
        $query .= " AND r.team_id = :team_filter";
        $params[':team_filter'] = $team_filter;
    }

    // Apply risk level filter (disabled since calculated_risk column doesn't exist)
    // TODO: Implement risk scoring calculation if needed

    // Apply status filter
    if (!empty($status_filter)) {
        switch($status_filter) {
            case 'open':
                $query .= " AND r.status = 'Open'";
                break;
            case 'mitigated':
                $query .= " AND r.status = 'Mitigated'";
                break;
            case 'closed':
                $query .= " AND r.status = 'Closed'";
                break;
        }
    }

    // Subject filter (plaintext DB); encrypted subjects filtered after fetch
    if ($subject_filter !== '' && !$filter_subject_in_php) {
        $query .= " AND r.subject LIKE :subject_filter";
        $params[':subject_filter'] = '%' . $subject_filter . '%';
    }

    // Risk code / numeric ID filter
    $risk_code_clause = '';
    if ($risk_code_filter !== '') {
        $risk_code_clause = build_delete_risk_id_filter_clause($risk_code_filter, $params);
        $query .= $risk_code_clause;
    }

    // RBAC scope (same rules as API — get_risk_scope_filter via build_scope_condition)
    if (!hasPermission(PERMISSION_ADMIN_MANAGE)) {
        require_once(realpath(__DIR__ . '/rbac_scope.php'));
        $scope_condition = build_scope_condition((int) ($_SESSION['uid'] ?? 0));
        if ($scope_condition['condition'] !== '1=1') {
            $query .= ' AND ' . $scope_condition['condition'];
            $params = array_merge($params, $scope_condition['params']);
        }
    }

    // Order by submission date (newest first)
    $query .= " ORDER BY r.submission_date DESC, r.id DESC";

    // Add pagination (skip when subject is filtered in PHP after decrypt)
    if (!$filter_subject_in_php) {
        $query .= " LIMIT {$per_page} OFFSET {$offset}";
    }

    // Create COUNT query for pagination
    $count_query = "
        SELECT COUNT(*) as total
        FROM risks r
        LEFT JOIN user u ON r.owner = u.value
        LEFT JOIN team t ON r.team_id = t.value
        LEFT JOIN category c ON r.category = c.value
        LEFT JOIN risk_scoring rs ON r.id = rs.id
        WHERE 1=1
    ";

    // Apply same filters to count query
    if ($team_filter > 0 && hasPermission(PERMISSION_ADMIN_MANAGE)) {
        $count_query .= " AND r.team_id = :team_filter";
    }
    if (!empty($status_filter)) {
        switch($status_filter) {
            case 'open':
                $count_query .= " AND r.status = 'Open'";
                break;
            case 'mitigated':
                $count_query .= " AND r.status = 'Mitigated'";
                break;
            case 'closed':
                $count_query .= " AND r.status = 'Closed'";
                break;
        }
    }
    if ($subject_filter !== '' && !$filter_subject_in_php) {
        $count_query .= " AND r.subject LIKE :subject_filter";
    }
    if ($risk_code_clause !== '') {
        $count_query .= $risk_code_clause;
    }
    if (!hasPermission(PERMISSION_ADMIN_MANAGE)) {
        require_once(realpath(__DIR__ . '/rbac_scope.php'));
        $scope_condition = build_scope_condition((int) ($_SESSION['uid'] ?? 0));
        if ($scope_condition['condition'] !== '1=1') {
            $count_query .= ' AND ' . $scope_condition['condition'];
        }
    }

    // Execute queries
    try {
        $db = db_open();
        
        // Execute main query
        $stmt = $db->prepare($query);
        foreach ($params as $key => $value) {
            $stmt->bindValue($key, $value);
        }
        $stmt->execute();
        $risks = $stmt->fetchAll(PDO::FETCH_ASSOC);

        if ($filter_subject_in_php) {
            $subject_needle = mb_strtolower($subject_filter);
            $risks = array_values(array_filter($risks, static function ($risk) use ($subject_needle) {
                $plain = try_decrypt($risk['subject'] ?? '');

                return mb_stripos($plain, $subject_needle) !== false;
            }));
            $total_records = count($risks);
            $risks = array_slice($risks, $offset, $per_page);
        } else {
            // Execute count query
            $count_stmt = $db->prepare($count_query);
            foreach ($params as $key => $value) {
                $count_stmt->bindValue($key, $value);
            }
            $count_stmt->execute();
            $total_records = (int) $count_stmt->fetchColumn();
        }

        db_close($db);
        
        // Calculate pagination info
        $total_pages = ceil($total_records / $per_page);
        
        // Debug: Log results
        error_log("Found " . count($risks) . " risks out of $total_records total");
    } catch (Exception $e) {
        error_log("Database error: " . $e->getMessage());
        $risks = array();
        $total_records = 0;
        $total_pages = 0;
    }

    // Start output buffering
    ob_start();

    // Display filter form
    echo "<div class='card mb-3'>";
    echo "<div class='card-header'>";
    echo "<h5 class='mb-0'><i class='fas fa-filter'></i> Filters</h5>";
    echo "</div>";
    echo "<div class='card-body'>";
    echo "<form method='GET' class='row g-2 align-items-end'>";

    // 1. Risk Code
    echo "<div class='col'>";
    echo "<label for='risk_code' class='form-label'>" . $escaper->escapeHtml($lang['RiskCode']) . "</label>";
    echo "<input type='text' name='risk_code' id='risk_code' class='form-control' value='" . $escaper->escapeHtml($risk_code_filter) . "' placeholder='" . $escaper->escapeHtml($lang['RiskCode']) . "'>";
    echo "</div>";

    // 2. Subject
    echo "<div class='col'>";
    echo "<label for='subject' class='form-label'>" . $escaper->escapeHtml($lang['RiskSubject']) . "</label>";
    echo "<input type='text' name='subject' id='subject' class='form-control' value='" . $escaper->escapeHtml($subject_filter) . "' placeholder='" . $escaper->escapeHtml($lang['RiskSubject']) . "'>";
    echo "</div>";

    // 3. Team / Đơn vị chức năng (admin only)
    if (hasPermission(PERMISSION_ADMIN_MANAGE)) {
        echo "<div class='col'>";
        echo "<label for='team' class='form-label'>" . $escaper->escapeHtml($lang['Team']) . "</label>";
        echo "<select name='team' id='team' class='form-select'>";
        echo "<option value=''>" . $escaper->escapeHtml($lang['AllTeams']) . "</option>";

        $db = db_open();
        $teams_stmt = $db->prepare("SELECT value, name FROM team ORDER BY name");
        $teams_stmt->execute();
        $teams = $teams_stmt->fetchAll(PDO::FETCH_ASSOC);
        db_close($db);

        foreach ($teams as $team) {
            $selected = ($team_filter == $team['value']) ? 'selected' : '';
            echo "<option value='" . $escaper->escapeHtml($team['value']) . "' " . $selected . ">" . $escaper->escapeHtml($team['name']) . "</option>";
        }
        echo "</select>";
        echo "</div>";
    }

    // 4. Risk level
    echo "<div class='col'>";
    echo "<label for='risk_level' class='form-label'>" . $escaper->escapeHtml($lang['RiskLevel']) . "</label>";
    echo "<select name='risk_level' id='risk_level' class='form-select'>";
    echo "<option value=''>All Levels</option>";
    $risk_levels = array('high' => 'High', 'medium' => 'Medium', 'low' => 'Low', 'very_low' => 'Very Low');
    foreach ($risk_levels as $value => $label) {
        $selected = ($risk_level_filter == $value) ? 'selected' : '';
        echo "<option value='" . $escaper->escapeHtml($value) . "' " . $selected . ">" . $escaper->escapeHtml($label) . "</option>";
    }
    echo "</select>";
    echo "</div>";

    // 5. Status / Tình trạng
    echo "<div class='col'>";
    echo "<label for='status' class='form-label'>" . $escaper->escapeHtml($lang['Status']) . "</label>";
    echo "<select name='status' id='status' class='form-select'>";
    echo "<option value=''>All Statuses</option>";
    $statuses = array('open' => 'Open', 'mitigated' => 'Mitigated', 'closed' => 'Closed');
    foreach ($statuses as $value => $label) {
        $selected = ($status_filter == $value) ? 'selected' : '';
        echo "<option value='" . $escaper->escapeHtml($value) . "' " . $selected . ">" . $escaper->escapeHtml($label) . "</option>";
    }
    echo "</select>";
    echo "</div>";

    echo "<div class='col-12 mt-2'>";
    echo "<button type='submit' class='btn btn-primary'><i class='fas fa-search'></i> Apply Filters</button>";
    echo "<a href='?' class='btn btn-secondary'><i class='fas fa-times'></i> Clear Filters</a>";
    echo "</div>";

    echo "</form>";
    echo "</div>";
    echo "</div>";

    // Pagination navigation (top)
    if ($total_pages > 1) {
        // Calculate records info
        $start_record = ($page - 1) * $per_page + 1;
        $end_record = min($page * $per_page, $total_records);
        
        echo "<div class='row mb-3 align-items-center'>";
        echo "<div class='col-md-6'>";
        echo "<div class='text-muted'>";
        echo "Showing {$start_record} to {$end_record} of {$total_records} entries";
        echo "</div>";
        echo "</div>";
        echo "<div class='col-md-6'>";
        echo "<nav aria-label='Page navigation'>";
        echo "<ul class='pagination justify-content-end mb-0'>";
        
        // Previous button
        $prev_page = max(1, $page - 1);
        echo "<li class='page-item " . ($page == 1 ? 'disabled' : '') . "'>";
        echo "<a class='page-link' href='?" . build_pagination_query($prev_page) . "' tabindex='-1'>" . $escaper->escapeHtml($lang['Previous']) . "</a>";
        echo "</li>";
        
        // Page numbers
        $start_page = max(1, $page - 2);
        $end_page = min($total_pages, $page + 2);
        
        if ($start_page > 1) {
            echo "<li class='page-item'><a class='page-link' href='?" . build_pagination_query(1) . "'>1</a></li>";
            if ($start_page > 2) {
                echo "<li class='page-item disabled'><span class='page-link'>...</span></li>";
            }
        }
        
        for ($i = $start_page; $i <= $end_page; $i++) {
            echo "<li class='page-item " . ($i == $page ? 'active' : '') . "'>";
            echo "<a class='page-link' href='?" . build_pagination_query($i) . "'>" . $i . "</a>";
            echo "</li>";
        }
        
        if ($end_page < $total_pages) {
            if ($end_page < $total_pages - 1) {
                echo "<li class='page-item disabled'><span class='page-link'>...</span></li>";
            }
            echo "<li class='page-item'><a class='page-link' href='?" . build_pagination_query($total_pages) . "'>" . $total_pages . "</a></li>";
        }
        
        // Next button
        $next_page = min($total_pages, $page + 1);
        echo "<li class='page-item " . ($page == $total_pages ? 'disabled' : '') . "'>";
        echo "<a class='page-link' href='?" . build_pagination_query($next_page) . "'>" . $escaper->escapeHtml($lang['Next']) . "</a>";
        echo "</li>";
        
        echo "</ul>";
        echo "</nav>";
        echo "</div>";
        echo "</div>";
    }

    // Display risks table with DataTable
    echo "<table id='viewer-risks-datatable' class='risk-datatable table table-bordered table-striped table-condensed'>
            <thead>
                <tr>
                    <th data-name='risk_code' align='left' width='100px' valign='top'>{$escaper->escapeHtml($lang['RiskCode'])}</th>
                    <th data-name='risk_status' align='left' width='60px' valign='top'>{$escaper->escapeHtml($lang['Status'])}</th>
                    <th data-name='subject' align='left' width='550px' valign='top'>{$escaper->escapeHtml($lang['Subject'])}</th>
                    <th data-name='inherent_risk' align='center' width='70px' valign='top'>{$escaper->escapeHtml($lang['InherentRisk'])}</th>
                    <th data-name='current_risk' align='center' width='70px' valign='top'>{$escaper->escapeHtml($lang['CurrentRisk'])}</th>
                    <th data-name='target_risk' align='center' width='70px' valign='top'>{$escaper->escapeHtml($lang['TargetRisk'])}</th>
                    <th data-name='owner_name' align='left' width='150px' valign='top'>{$escaper->escapeHtml($lang['Owner'])}</th>
                    <th data-name='team_name' align='left' width='150px' valign='top'>{$escaper->escapeHtml($lang['Team'])}</th>
                </tr>
            </thead>
            <tbody>";

    if (count($risks) > 0) {
        foreach ($risks as $risk) {
            echo "<tr>";
            echo "<td>" . render_risk_link($risk['id'], $risk, '&view_only=1', 'open-in-new-tab', true, false) . "</td>";
            echo "<td>" . $escaper->escapeHtml($risk['status']) . "</td>";
            echo "<td>" . $escaper->escapeHtml(try_decrypt($risk['subject'])) . "</td>";
            
            // Use actual risk scores from risk_scoring table
            $inherent_risk = $risk['calculated_risk'] ?: 0;
            $current_risk = $risk['current_risk'] ?: 0;
            $target_risk = $risk['residual_risk_new'] ?: 0;
            
            // Get risk colors and levels (respects risk_level_method)
            $inherent_color = get_risk_color_for_scoring($risk, 'inherent');
            $current_color = get_risk_color_for_scoring($risk, 'current');
            $target_color = get_risk_color_for_scoring($risk, 'residual');
            $inherent_level = get_risk_level_name_for_scoring($risk, 'inherent');
            $current_level = get_risk_level_name_for_scoring($risk, 'current');
            $target_level = get_risk_level_name_for_scoring($risk, 'residual');
            
            echo "<td align='center'><span style='background-color: {$inherent_color}; color: black; padding: 2px 8px; border: 1px solid black; border-radius: 3px; font-size: 12px;' title='{$inherent_level}'>" . $escaper->escapeHtml($inherent_risk) . "</span></td>";
            echo "<td align='center'><span style='background-color: {$current_color}; color: black; padding: 2px 8px; border: 1px solid black; border-radius: 3px; font-size: 12px;' title='{$current_level}'>" . $escaper->escapeHtml($current_risk) . "</span></td>";
            echo "<td align='center'><span style='background-color: {$target_color}; color: black; padding: 2px 8px; border: 1px solid black; border-radius: 3px; font-size: 12px;' title='{$target_level}'>" . $escaper->escapeHtml($target_risk) . "</span></td>";
            
            echo "<td>" . $escaper->escapeHtml($risk['owner_name']) . "</td>";
            echo "<td>" . $escaper->escapeHtml($risk['team_name']) . "</td>";
            echo "</tr>";
        }
    } else {
        echo "<tr>";
        echo "<td colspan='8' class='text-center'>" . $escaper->escapeHtml($lang['NoRisksFound']) . "</td>";
        echo "</tr>";
    }

    echo "</tbody>
        </table>";

    // Pagination navigation (top)
    if ($total_pages > 1) {
        // Calculate records info
        $start_record = ($page - 1) * $per_page + 1;
        $end_record = min($page * $per_page, $total_records);
        
        echo "<div class='row mb-3 align-items-center'>";
        echo "<div class='col-md-6'>";
        echo "<div class='text-muted'>";
        echo "Showing {$start_record} to {$end_record} of {$total_records} entries";
        echo "</div>";
        echo "</div>";
        echo "<div class='col-md-6'>";
        echo "<nav aria-label='Page navigation'>";
        echo "<ul class='pagination justify-content-end mb-0'>";
        
        // Previous button
        $prev_page = max(1, $page - 1);
        echo "<li class='page-item " . ($page == 1 ? 'disabled' : '') . "'>";
        echo "<a class='page-link' href='?" . build_pagination_query($prev_page) . "' tabindex='-1'>Previous</a>";
        echo "</li>";
        
        // Page numbers
        $start_page = max(1, $page - 2);
        $end_page = min($total_pages, $page + 2);
        
        if ($start_page > 1) {
            echo "<li class='page-item'><a class='page-link' href='?" . build_pagination_query(1) . "'>1</a></li>";
            if ($start_page > 2) {
                echo "<li class='page-item disabled'><span class='page-link'>...</span></li>";
            }
        }
        
        for ($i = $start_page; $i <= $end_page; $i++) {
            echo "<li class='page-item " . ($i == $page ? 'active' : '') . "'>";
            echo "<a class='page-link' href='?" . build_pagination_query($i) . "'>" . $i . "</a>";
            echo "</li>";
        }
        
        if ($end_page < $total_pages) {
            if ($end_page < $total_pages - 1) {
                echo "<li class='page-item disabled'><span class='page-link'>...</span></li>";
            }
            echo "<li class='page-item'><a class='page-link' href='?" . build_pagination_query($total_pages) . "'>" . $total_pages . "</a></li>";
        }
        
        // Next button
        $next_page = min($total_pages, $page + 1);
        echo "<li class='page-item " . ($page == $total_pages ? 'disabled' : '') . "'>";
        echo "<a class='page-link' href='?" . build_pagination_query($next_page) . "'>Next</a>";
        echo "</li>";
        
        echo "</ul>";
        echo "</nav>";
        echo "</div>";
        echo "</div>";
    }
    
    // Return the buffered content
    return ob_get_clean();
}

/********************************************
 * FUNCTION: BUILD PAGINATION QUERY *
 ********************************************/
function build_pagination_query($page) {
    $query_params = $_GET;
    $query_params['page'] = $page;
    
    // Remove empty parameters
    $query_params = array_filter($query_params, function($value) {
        return $value !== '' && $value !== null;
    });
    
    return http_build_query($query_params);
}


/***********************************
 * FUNCTION: HAS PERMISSION *
 ***********************************/
function hasPermission($permission) {
    // Check session-based permissions first
    if (isset($_SESSION[$permission]) && $_SESSION[$permission] === true) {
        return true;
    }

    // Check RBAC assignments for RISK_MGMT_VIEWER
    if ($permission === PERMISSION_VIEW_RISK && is_risk_mgmt_viewer_role()) {
        return true;
    }

    // Check admin permissions
    if ($permission === PERMISSION_ADMIN_MANAGE && rbac_can((int) ($_SESSION['uid'] ?? 0), 'admin_manage')) {
        return true;
    }

    return false;
}

?>
