<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

require_once(realpath(__DIR__ . '/functions.php'));
require_once(realpath(__DIR__ . '/permissions.php'));

function reporting_view_all_risks_pie_color(int $index, string $context): string
{
    $color = '#36A2EB';
    $hasLegacy = function_exists('get_pie_color');
    if ($hasLegacy) {
        $maybe = get_pie_color($index);
        if (is_string($maybe) && $maybe !== '') {
            $color = $maybe;
        }
    } else {
        $palette = [
            '#36A2EB', '#FF6384', '#4BC0C0', '#FFCE56', '#9966FF',
            '#FF9F40', '#66BB6A', '#EF5350', '#AB47BC', '#26A69A',
        ];
        $color = $palette[$index % count($palette)];
    }

    return $color;
}

function reporting_view_all_risks_can_admin_manage(): bool
{
    $uid = (int) ($_SESSION['uid'] ?? 0);
    return rbac_can($uid, 'admin_manage');
}

/******************************
 * FUNCTION: OPEN RISK LEVEL PIE VIEW ALL RISKS *
 ******************************/
function open_risk_level_pie_view_all_risks($title = null, $team_filter = 0, $status_filter = '') {

    // Create an element id to use for this chart
    $element_id = "open_risk_level_pie";

    // Open the database connection
    $db = db_open();

    // Build query similar to reporting_viewer.php
    $query = "
        SELECT r.id, rs.calculated_risk, rs.current_risk, rs.target_risk AS residual_risk_new,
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
    if ($team_filter > 0 && reporting_view_all_risks_can_admin_manage()) {
        $query .= " AND r.team_id = :team_filter";
        $params[':team_filter'] = $team_filter;
    }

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

    // Add RBAC scope filtering for non-admin users
    if (!reporting_view_all_risks_can_admin_manage()) {
        require_once(realpath(__DIR__ . '/rbac_scope.php'));
        $scope_condition = build_scope_condition($_SESSION['uid']);
        if ($scope_condition['condition'] !== "1=1") {
            $query .= " AND " . $scope_condition['condition'];
            $params = array_merge($params, $scope_condition['params']);
        }
    }

    $query .= " ORDER BY r.submission_date DESC";

    $stmt = $db->prepare($query);
    $stmt->execute($params);

    // Store the list in the array
    $array = $stmt->fetchAll();

    // Close the database connection
    db_close($db);

    // Aggregate by level label (not by consecutive runs).
    $grouped_counts = [];

    foreach ($array as $row) {

        // Use only Target Risk (residual_risk_new) for view-all risk level pie.
        $risk_score = (float) ($row['residual_risk_new'] ?? 0);
        [$impact, $likelihood, $score] = resolve_risk_level_scoring_inputs($row, 'residual');
        $level_key = (string) get_risk_level($impact, $likelihood, $score);
        if (!isset($grouped_counts[$level_key])) {
            $grouped_counts[$level_key] = 0;
        }
        $grouped_counts[$level_key]++;
    }

    $grouped_array = [];
    foreach ($grouped_counts as $canonical => $count) {
        $grouped_array[] = [
            'canonical' => $canonical,
            'label' => resolve_risk_level_display_label($canonical),
            'data' => $count,
        ];
    }

    $array = $grouped_array;

    // For each row in the array
    foreach ($array as $index=>$row) {

        $canonical = (string) ($row['canonical'] ?? $row['label'] ?? '');
        $array[$index]['color'] = getRiskColor($canonical);
        $array[$index]['url'] = "dynamic_my_risk_report.php?status=0&group=1&sort=0";
        unset($array[$index]['canonical']);
    }

    // Create the Chart.js pie chart
    create_chartjs_pie_code($title, $element_id, $array, null, null, false);

}

/*****************************
 * FUNCTION: OPEN TEAM PIE VIEW ALL RISKS *
 *****************************/
function open_team_pie_view_all_risks($title = null, $team_filter = 0, $status_filter = '') {

    // Create an element id to use for this chart
    $element_id = "open_team_pie";

    // Open the database connection
    $db = db_open();

    // Build query and resolve center from team.center_id -> centers.id
    $query = "
        SELECT r.id, COALESCE(NULLIF(c.name, ''), 'Unassigned Center') AS center_name
        FROM risks r
        LEFT JOIN team t ON r.team_id = t.value
        LEFT JOIN centers c ON t.center_id = c.id
        WHERE 1=1
    ";

    $params = array();

    // Apply team filter (only for admin users)
    if ($team_filter > 0 && reporting_view_all_risks_can_admin_manage()) {
        $query .= " AND r.team_id = :team_filter";
        $params[':team_filter'] = $team_filter;
    }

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

    // Add RBAC scope filtering for non-admin users
    if (!reporting_view_all_risks_can_admin_manage()) {
        require_once(realpath(__DIR__ . '/rbac_scope.php'));
        $scope_condition = build_scope_condition($_SESSION['uid']);
        if ($scope_condition['condition'] !== "1=1") {
            $query .= " AND " . $scope_condition['condition'];
            $params = array_merge($params, $scope_condition['params']);
        }
    }

    $query .= " ORDER BY center_name";

    $stmt = $db->prepare($query);
    $stmt->execute($params);

    // Store the list in the array
    $array = $stmt->fetchAll();

    // Close the database connection
    db_close($db);

    // Aggregate by center label (avoid duplicate slices for same center)
    $grouped_counts = [];

    foreach ($array as $row) {
        $label = (string) ($row['center_name'] ?? 'Unassigned Center');
        if ($label === '') {
            $label = 'Unassigned Center';
        }
        if (!isset($grouped_counts[$label])) {
            $grouped_counts[$label] = 0;
        }
        $grouped_counts[$label]++;
    }

    $grouped_array = [];
    foreach ($grouped_counts as $label => $count) {
        $grouped_array[] = [
            'label' => $label,
            'data' => $count,
        ];
    }

    $array = $grouped_array;

    // For each row in the array
    foreach ($array as $index=>$row) {

        // Add the color and url to the labels
        $array[$index]['color'] = reporting_view_all_risks_pie_color($index, 'open_team_pie_view_all_risks');
        $array[$index]['url'] = "dynamic_my_risk_report.php?status=0&group=6&sort=0";

    }

    // Create the Chart.js pie chart
    create_chartjs_pie_code($title, $element_id, $array, null, null, false);

}

/*****************************
 * FUNCTION: OPEN OWNER PIE VIEW ALL RISKS *
 *****************************/
function open_owner_pie_view_all_risks($title = null, $team_filter = 0, $status_filter = '') {

    // Create an element id to use for this chart
    $element_id = "open_owner_pie";

    // Open the database connection
    $db = db_open();

    // Build query similar to reporting_viewer.php
    $query = "
        SELECT r.id, u.name as owner_name
        FROM risks r
        LEFT JOIN user u ON r.owner = u.value
        WHERE 1=1
    ";

    $params = array();

    // Apply team filter (only for admin users)
    if ($team_filter > 0 && reporting_view_all_risks_can_admin_manage()) {
        $query .= " AND r.team_id = :team_filter";
        $params[':team_filter'] = $team_filter;
    }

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

    // Add RBAC scope filtering for non-admin users
    if (!reporting_view_all_risks_can_admin_manage()) {
        require_once(realpath(__DIR__ . '/rbac_scope.php'));
        $scope_condition = build_scope_condition($_SESSION['uid']);
        if ($scope_condition['condition'] !== "1=1") {
            $query .= " AND " . $scope_condition['condition'];
            $params = array_merge($params, $scope_condition['params']);
        }
    }

    $query .= " ORDER BY u.name";

    $stmt = $db->prepare($query);
    $stmt->execute($params);

    // Store the list in the array
    $array = $stmt->fetchAll();

    // Close the database connection
    db_close($db);

    // Set the defaults
    $current_type = "";
    $grouped_array = array();
    $counter = -1;

    foreach ($array as $row) {

        // If the row name is not the current row
        if ($row['owner_name'] != $current_type) {

            // Increment the counter
            $counter = $counter + 1;

            // Add the value to the grouped array
            $grouped_array[$counter]['label'] = $row['owner_name'] ? $row['owner_name'] : "Unassigned";
            $grouped_array[$counter]['data'] = 1;

            // Set the current type
            $current_type = $row['owner_name'] ? $row['owner_name'] : "Unassigned";
            
        } else {

            if (!isset($grouped_array[$counter]['data'])) {
                $grouped_array[$counter]['data'] = 0;
            }

            // Add the value to the grouped array
            $grouped_array[$counter]['label'] = $row['owner_name'] ? $row['owner_name'] : "Unassigned";
            $grouped_array[$counter]['data'] = $grouped_array[$counter]['data'] + 1;

        }
    }

    $array = $grouped_array;

    // For each row in the array
    foreach ($array as $index=>$row) {

        // Add the color and url to the labels
        $array[$index]['color'] = reporting_view_all_risks_pie_color($index, 'open_owner_pie_view_all_risks');
        $array[$index]['url'] = "dynamic_my_risk_report.php?status=0&group=8&sort=0";

    }

    // Create the Chart.js pie chart
    create_chartjs_pie_code($title, $element_id, $array);

}

/******************************************************
 * FUNCTION: GET VIEW-ALL PIE ARRAY WITH FILTERS *
 ******************************************************/
function get_view_all_pie_array($team_filter = 0, $status_filter = '')
{
    // Open the database connection
    $db = db_open();
    $pie_field = risk_lifecycle_pie_group_field();
    $open_where = risk_lifecycle_open_where_sql('r');
    $closed_where = risk_lifecycle_closed_where_sql('r');

    $query = "
        SELECT r.id, r.{$pie_field},
               GROUP_CONCAT(DISTINCT l.name SEPARATOR '; ') AS location,
               s.name AS source,
               c.name AS category,
               GROUP_CONCAT(DISTINCT t.name SEPARATOR ', ') AS team,
               GROUP_CONCAT(DISTINCT tg.name SEPARATOR ', ') AS technology,
               u.name AS owner
        FROM risks r
        LEFT JOIN risk_to_team rtt ON r.id = rtt.risk_id
        LEFT JOIN team t ON rtt.team_id = t.value
        LEFT JOIN risk_to_location rtl ON r.id = rtl.risk_id
        LEFT JOIN location l ON rtl.location_id = l.value
        LEFT JOIN source s ON r.source = s.value
        LEFT JOIN category c ON r.category = c.value
        LEFT JOIN risk_to_technology rttg ON r.id = rttg.risk_id
        LEFT JOIN technology tg ON rttg.technology_id = tg.value
        LEFT JOIN user u ON r.owner = u.value
        WHERE 1=1
    ";

    $params = [];

    // Apply team filter (only for admin users)
    if ($team_filter > 0 && reporting_view_all_risks_can_admin_manage()) {
        $query .= " AND r.team_id = :team_filter";
        $params[':team_filter'] = $team_filter;
    }

    // Apply status filter
    if (!empty($status_filter)) {
        switch ($status_filter) {
            case 'open':
                $query .= " AND {$open_where}";
                break;
            case 'mitigated':
                if (risk_lifecycle_stage_column_ready()) {
                    $query .= " AND r.lifecycle_stage = 'treated'";
                } else {
                    $query .= " AND r.status = 'Treated'";
                }
                break;
            case 'closed':
                $query .= " AND {$closed_where}";
                break;
        }
    }

    // Add RBAC scope filtering for non-admin users
    if (!reporting_view_all_risks_can_admin_manage()) {
        require_once(realpath(__DIR__ . '/rbac_scope.php'));
        $scope_condition = build_scope_condition($_SESSION['uid']);
        if ($scope_condition['condition'] !== "1=1") {
            $query .= " AND " . $scope_condition['condition'];
            $params = array_merge($params, $scope_condition['params']);
        }
    }

    $query .= reporting_risk_report_filter_sql('r');

    $query .= " GROUP BY r.id";

    $stmt = $db->prepare($query);
    $stmt->execute($params);
    $array = $stmt->fetchAll(PDO::FETCH_ASSOC);

    db_close($db);

    return $array;
}

/**********************************************
 * FUNCTION: OPEN STATUS PIE VIEW ALL RISKS *
 **********************************************/
function open_risk_status_pie_view_all_risks($title = null, $team_filter = 0, $status_filter = '') {
    $array = get_view_all_pie_array($team_filter, $status_filter);
    $data = [];

    if (!empty($array)) {
        $sort = risk_lifecycle_pie_group_field();
        $array = sort_array($array, $sort);
        $data = count_array_values($array, $sort);
        $data = encode_data_before_display($data);
    }

    foreach ($data as $index => $row) {
        $data[$index]['label'] = localize_dashboard_chart_label((string)$row[0]);
        $data[$index]['data'] = $row[1];
        $data[$index]['url'] = 'dynamic_my_risk_report.php?status=0&group=2&sort=0';
    }

    create_chartjs_pie_code($title, "open_risk_status_pie_view_all_risks", $data, null, null, false);
}

/************************************************
 * FUNCTION: OPEN LOCATION PIE VIEW ALL RISKS *
 ************************************************/
function open_risk_location_pie_view_all_risks($title = null, $team_filter = 0, $status_filter = '') {
    $array = get_view_all_pie_array($team_filter, $status_filter);
    $data = [];

    if (!empty($array)) {
        $sort = "location";
        $array = sort_array($array, $sort);
        $data = count_array_values($array, $sort);
    }

    foreach ($data as $index => $row) {
        $data[$index]['label'] = $row[0];
        $data[$index]['data'] = $row[1];
        $data[$index]['url'] = 'dynamic_my_risk_report.php?status=0&sort=0';
    }

    create_chartjs_pie_code($title, "open_risk_location_pie_view_all_risks", $data);
}

/**********************************************
 * FUNCTION: OPEN SOURCE PIE VIEW ALL RISKS *
 **********************************************/
function open_risk_source_pie_view_all_risks($title = null, $team_filter = 0, $status_filter = '') {
    $array = get_view_all_pie_array($team_filter, $status_filter);
    $data = [];

    if (!empty($array)) {
        $sort = "source";
        $array = sort_array($array, $sort);
        $data = count_array_values($array, $sort);
        $data = encode_data_before_display($data);
    }

    foreach ($data as $index => $row) {
        $data[$index]['label'] = $row[0];
        $data[$index]['data'] = $row[1];
        $data[$index]['url'] = 'dynamic_my_risk_report.php?status=0&group=4&sort=0';
    }

    create_chartjs_pie_code($title, "open_risk_source_pie_view_all_risks", $data);
}

/************************************************
 * FUNCTION: OPEN CATEGORY PIE VIEW ALL RISKS *
 ************************************************/
function open_risk_category_pie_view_all_risks($title = null, $team_filter = 0, $status_filter = '') {
    $array = get_view_all_pie_array($team_filter, $status_filter);
    $data = [];

    if (!empty($array)) {
        $sort = "category";
        $array = sort_array($array, $sort);
        $data = count_array_values($array, $sort);
        $data = encode_data_before_display($data);
    }

    foreach ($data as $index => $row) {
        $data[$index]['label'] = $row[0];
        $data[$index]['data'] = $row[1];
        $data[$index]['url'] = 'dynamic_my_risk_report.php?status=0&group=5&sort=0';
    }

    create_chartjs_pie_code($title, "open_risk_category_pie_view_all_risks", $data);
}

/**************************************************
 * FUNCTION: OPEN TECHNOLOGY PIE VIEW ALL RISKS *
 **************************************************/
function open_risk_technology_pie_view_all_risks($title = null, $team_filter = 0, $status_filter = '') {
    $array = get_view_all_pie_array($team_filter, $status_filter);
    $data = [];

    if (!empty($array)) {
        $sort = "technology";
        $array = sort_array($array, $sort);
        $data = count_array_values($array, $sort);
        $data = encode_data_before_display($data);
    }

    foreach ($data as $index => $row) {
        $data[$index]['label'] = $row[0];
        $data[$index]['data'] = $row[1];
        $data[$index]['url'] = 'dynamic_my_risk_report.php?status=0&group=7&sort=0';
    }

    create_chartjs_pie_code($title, "open_risk_technology_pie_view_all_risks", $data);
}

?>
