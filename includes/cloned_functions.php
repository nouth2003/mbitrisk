<?php

require_once(realpath(__DIR__ . '/risk_id_helper.php'));
/* This Source Code Form is subject to the terms of the Mozilla Public
* License, v. 2.0. If a copy of the MPL was not distributed with this
* file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * CLONED FUNCTIONS FOR RISK MANAGEMENT REVIEW FILTERING
 * These functions are cloned from the original codebase for reuse
 */

/**
 * FUNCTION: CHECK PERMISSION (CLONED)
 * Checks if the current user has the specified permission
 * 
 * @param string $permission The permission to check (e.g., 'riskmanagement', 'assess_risks')
 * @return bool True if user has permission, false otherwise
 */
function check_permission_cloned($permission) {
    // If we have a valid session
    if (isset($_SESSION['user']) && $_SESSION['user'] != "") {
        $message = "The currently authenticated session for username '{$_SESSION['user']}'";
    } else {
        $message = "The currently unauthenticated session";
    }

    // Check if the permission is authorized
    if (!isset($_SESSION[$permission]) || $_SESSION[$permission] != 1) {
        write_debug_log("{$message} does not have the '{$permission}' permission.");
        return false;
    } else {
        write_debug_log("{$message} has the '{$permission}' permission.");
        return true;
    }
}

/**
 * FUNCTION: CHECK RISK OWNER (CLONED)
 * Checks if the current user is the owner of a specific risk
 * 
 * @param int $risk_id The ID of the risk to check
 * @param int $user_id The ID of the user to check (optional, defaults to current session user)
 * @return bool True if user is the owner, false otherwise
 */
function is_risk_owner_cloned($risk_id, $user_id = null) {
    // If user_id is not provided, use current session user
    if ($user_id === null) {
        $user_id = isset($_SESSION['uid']) ? (int)$_SESSION['uid'] : 0;
    }
    
    // Open the database connection
    $db = db_open();
    
    // Query to check if user is the owner of the risk
    $stmt = $db->prepare("
        SELECT COUNT(*) as count 
        FROM risks 
        WHERE id = :risk_id AND owner = :user_id
    ");
    
    $stmt->bindParam(":risk_id", $risk_id, PDO::PARAM_INT);
    $stmt->bindParam(":user_id", $user_id, PDO::PARAM_INT);
    $stmt->execute();
    
    $result = $stmt->fetch(PDO::FETCH_ASSOC);
    
    // Close the database connection
    db_close($db);
    
    return ($result['count'] > 0);
}

/**
 * FUNCTION: CHECK RISK MANAGEMENT ACCESS (CLONED)
 * Checks if the current user has access to risk management features
 * This combines permission check and authentication check
 * 
 * @return bool True if user has access, false otherwise
 */
function check_risk_management_access_cloned() {
    // Check if user has risk management permissions or assess risks permissions or is authenticated
    return (check_permission_cloned("riskmanagement") || 
            check_permission_cloned("assess_risks") || 
            isset($_SESSION['uid']));
}

/**
 * FUNCTION: GET RISKS FOR USER REVIEW (CLONED)
 * Gets risks that require review for a specific user (owner only)
 * This is a simplified version of the original function
 * 
 * @param int $user_id The ID of the user
 * @param string $order_field The field to order by (optional)
 * @param string $order_dir The order direction (asc/desc, optional)
 * @return array Array of risks requiring review
 */
function get_risks_for_user_review_cloned($user_id, $order_field = false, $order_dir = false) {
    // Open the database connection
    $db = db_open();
    
    // If sort_field is defined, set sort query
    if($order_field) {
        $order_dir = $order_dir == "asc" ? "asc" : "desc";
        switch($order_field) {
            case "id":
                $sort_query = " ORDER BY b.id {$order_dir} ";
                break;
            case "risk_status":
                $sort_query = " ORDER BY b.status {$order_dir} ";
                break;
            case "subject":
                $sort_query = " ORDER BY b.subject {$order_dir} ";
                break;
            case "calculated_risk":
                $sort_query = " ORDER BY a.calculated_risk {$order_dir} ";
                break;
            default:
                $sort_query = " ORDER BY a.calculated_risk DESC ";
                break;
        }
    } else {
        $sort_query = " ORDER BY a.calculated_risk DESC ";
    }
    
    // Query the database for risks requiring reviews for specific user
    $stmt = $db->prepare("
        SELECT
            a.calculated_risk,
            IFNULL(a.current_risk, 0) as residual_risk,
            a.current_risk as current_risk,
            a.target_risk as residual_risk_new,
            b.*, c.next_review, 
            o.closure_date, j.name AS regulation, b.regulation regulation_id, b.assessment AS risk_assessment, b.notes AS additional_notes,
            (
                SELECT
                    GROUP_CONCAT(DISTINCT location.name SEPARATOR ',')
                FROM
                    location, risk_to_location rtl
                WHERE
                    rtl.risk_id=b.id AND rtl.location_id=location.value
            ) AS location,
            v.name AS source, 
            d.name AS category,
            g.name AS owner,
            i.name AS submitted_by,
            k.name AS project,
            p.id AS mitigation_planned,
            (
                SELECT
                    COUNT(*)
                FROM
                    mitigations
                WHERE
                    risk_id = b.id
            ) AS mitigation_effort,
            p.planning_date,
            (
                SELECT
                    COUNT(*)
                FROM
                    mgmt_reviews mgmt
                WHERE
                    mgmt.risk_id = b.id
            ) AS management_review,
            (
                SELECT
                    MAX(mgmt.submission_date)
                FROM
                    mgmt_reviews mgmt
                WHERE
                    mgmt.risk_id = b.id
            ) AS next_review_date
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
            LEFT JOIN (SELECT c1.risk_id, c1.next_review FROM mgmt_reviews c1 RIGHT JOIN (SELECT risk_id, MAX(submission_date) AS date FROM mgmt_reviews GROUP BY risk_id) AS c2 ON c1.risk_id = c2.risk_id AND c1.submission_date = c2.date) c ON a.id = c.risk_id
            LEFT JOIN user i FORCE INDEX(PRIMARY) ON b.submitted_by = i.value
            LEFT JOIN projects k FORCE INDEX(PRIMARY) ON b.project_id = k.value
        WHERE
            b.owner = :user_id
        GROUP BY b.id
        " . $sort_query . "
    ");
    
    $stmt->bindParam(":user_id", $user_id, PDO::PARAM_INT);
    $stmt->execute();
    
    // Store the list in the array
    $array = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    // Close the database connection
    db_close($db);
    
    return $array;
}

/**
 * FUNCTION: VALIDATE RISK REVIEW ACCESS (CLONED)
 * Validates if a user can access risk review functionality
 * This combines all the necessary checks
 * 
 * @param int $user_id The ID of the user (optional, defaults to current session user)
 * @return array Array with 'access' (bool) and 'message' (string) keys
 */
function validate_risk_review_access_cloned($user_id = null) {
    // If user_id is not provided, use current session user
    if ($user_id === null) {
        $user_id = isset($_SESSION['uid']) ? (int)$_SESSION['uid'] : 0;
    }
    
    // Check if user is authenticated
    if (!isset($_SESSION['uid']) || $_SESSION['uid'] == 0) {
        return [
            'access' => false,
            'message' => 'User is not authenticated'
        ];
    }
    
    // Check if user has risk management access
    if (!check_risk_management_access_cloned()) {
        return [
            'access' => false,
            'message' => 'User does not have risk management permissions'
        ];
    }
    
    return [
        'access' => true,
        'message' => 'User has access to risk review functionality'
    ];
}

/**
 * FUNCTION: FILTER RISKS BY OWNER (CLONED)
 * Filters an array of risks to only include those owned by the specified user
 * 
 * @param array $risks Array of risk data
 * @param int $user_id The ID of the user to filter by
 * @return array Filtered array of risks
 */
function filter_risks_by_owner_cloned($risks, $user_id) {
    return array_filter($risks, function($risk) use ($user_id) {
        return isset($risk['owner']) && $risk['owner'] == $user_id;
    });
}

/**
 * FUNCTION: FILTER RISKS BY STATUS (CLONED)
 * Filters an array of risks to exclude closed risks
 * 
 * @param array $risks Array of risk data
 * @return array Filtered array of risks (excluding closed ones)
 */
function filter_risks_by_status_cloned($risks) {
    return array_filter($risks, function($risk) {
        return !isset($risk['status']) || $risk['status'] != 'Closed';
    });
}

/**
 * FUNCTION: COMPREHENSIVE RISK FILTER (CLONED)
 * Applies all necessary filters to risk data
 * 
 * @param array $risks Array of risk data
 * @param int $user_id The ID of the user to filter by
 * @return array Filtered array of risks
 */
function comprehensive_risk_filter_cloned($risks, $user_id) {
    // First filter by status (exclude closed)
    $filtered_risks = filter_risks_by_status_cloned($risks);
    
    // Then filter by owner
    $filtered_risks = filter_risks_by_owner_cloned($filtered_risks, $user_id);
    
    return $filtered_risks;
}

/**
 * FUNCTION: GET MY RISKS FOR REVIEW (CLONED)
 * Gets risks that require review for a specific user (owner only)
 * This version includes filtering based on view_get_risks_by_selections parameters
 * 
 * @param int $user_id The ID of the user
 * @param int $status Status filter (0=Open, 1=Closed, 2=All)
 * @param int $sort Sort order (0=InherentRisk, 1=ID, 2=Subject, 3=ResidualRisk)
 * @param int $group Group by (0=None, 1=RiskLevel, 2=Status, etc.)
 * @param array $column_filters Additional column filters
 * @return array Array of risks requiring review
 */
function get_my_risks_for_review_cloned($user_id, $status = 0, $sort = 0, $group = 0, $column_filters = []) {
    // Open the database connection
    $db = db_open();
    
    // Build WHERE clause based on status filter
    $where_conditions = ["owner = :user_id"];
    
    // Apply status filter - Fixed mapping (frontend sends reversed values)
    // // file_put_contents(__DIR__ . '/../custom_debug.log', date('Y-m-d H:i:s') . " - Status filter: status=$status\n", FILE_APPEND);
    switch($status) {
        case 0: // Frontend sends 0 for "Open risks" - show open risks
            // // file_put_contents(__DIR__ . '/../custom_debug.log', date('Y-m-d H:i:s') . " - Case 0: Open risks (status != 'Closed')\n", FILE_APPEND);
            $where_conditions[] = "status != 'Closed'";
            break;
        case 1: // Frontend sends 1 for "Closed risks" - show closed risks  
            // file_put_contents(__DIR__ . '/../custom_debug.log', date('Y-m-d H:i:s') . " - Case 1: Closed risks (status = 'Closed')\n", FILE_APPEND);
            $where_conditions[] = "status = 'Closed'";
            break;
        case 2: // Frontend sends 2 for "All risks" - show all risks
            // file_put_contents(__DIR__ . '/../custom_debug.log', date('Y-m-d H:i:s') . " - Case 2: All risks (no filter)\n", FILE_APPEND);
            // No additional status filter - show all risks
            break;
        default:
            // file_put_contents(__DIR__ . '/../custom_debug.log', date('Y-m-d H:i:s') . " - Default case: All risks (no filter)\n", FILE_APPEND);
            // No additional status filter - show all risks
            break;
    }
    
    $where_clause = "WHERE " . implode(" AND ", $where_conditions);
    
    // Build ORDER BY clause based on sort parameter
    switch($sort) {
        case 0: // Inherent Risk (calculated_risk)
            $sort_query = " ORDER BY calculated_risk DESC ";
            break;
        case 1: // ID
            $sort_query = " ORDER BY id ASC ";
            break;
        case 2: // Subject
            $sort_query = " ORDER BY subject ASC ";
            break;
        case 3: // Residual Risk
            $sort_query = " ORDER BY current_risk DESC ";
            break;
        default:
            $sort_query = " ORDER BY calculated_risk DESC ";
            break;
    }
    
    // Query the database for risks requiring reviews for specific user
    $stmt = $db->prepare("
        SELECT
            a.calculated_risk,
            IFNULL(a.current_risk, 0) as residual_risk,
            a.current_risk as current_risk,
            a.target_risk as residual_risk_new,
            b.*, c.next_review, 
            o.closure_date, j.name AS regulation, b.regulation regulation_id, b.assessment AS risk_assessment, b.notes AS additional_notes,
            (
                SELECT
                    GROUP_CONCAT(DISTINCT location.name SEPARATOR ',')
                FROM
                    location, risk_to_location rtl
                WHERE
                    rtl.risk_id=b.id AND rtl.location_id=location.value
            ) AS location,
            v.name AS source, 
            d.name AS category,
            g.name AS owner,
            i.name AS submitted_by,
            k.name AS project,
            p.id AS mitigation_planned,
            (
                SELECT
                    COUNT(*)
                FROM
                    mitigations
                WHERE
                    risk_id = b.id
            ) AS mitigation_effort,
            p.planning_date,
            (
                SELECT
                    COUNT(*)
                FROM
                    mgmt_reviews mgmt
                WHERE
                    mgmt.risk_id = b.id
            ) AS management_review,
            (
                SELECT
                    MAX(mgmt.submission_date)
                FROM
                    mgmt_reviews mgmt
                WHERE
                    mgmt.risk_id = b.id
            ) AS next_review_date
        FROM
            risk_scoring a
            LEFT JOIN risks b ON a.id = b.id
            LEFT JOIN mitigations p ON b.id = p.risk_id
            LEFT JOIN (SELECT c1.risk_id, c1.next_review FROM mgmt_reviews c1 RIGHT JOIN (SELECT risk_id, MAX(submission_date) AS date FROM mgmt_reviews GROUP BY risk_id) AS c2 ON c1.risk_id = c2.risk_id AND c1.submission_date = c2.date) c ON a.id = c.risk_id
            LEFT JOIN closures o ON b.close_id = o.id
            LEFT JOIN frameworks j FORCE INDEX(PRIMARY) ON b.regulation = j.value
            LEFT JOIN source v FORCE INDEX(PRIMARY) ON b.source = v.value
            LEFT JOIN category d FORCE INDEX(PRIMARY) ON b.category = d.value
            LEFT JOIN user g FORCE INDEX(PRIMARY) ON b.owner = g.value
            LEFT JOIN user i FORCE INDEX(PRIMARY) ON b.submitted_by = i.value
            LEFT JOIN projects k FORCE INDEX(PRIMARY) ON b.project_id = k.value
        WHERE
            b.owner = :user_id
        GROUP BY b.id
        " . $sort_query . "
    ");
    
    $stmt->bindParam(":user_id", $user_id, PDO::PARAM_INT);
    $stmt->execute();
    
    // Store the list in the array
    $array = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    // Close the database connection
    db_close($db);
    
    return $array;
}

/**

/**
 * FUNCTION: GET MY RISKS BY TABLE (CLONED) - DATATABLE VERSION
 * Displays a DataTable of risks for the current user with filtering and column selections
 */
function get_my_risks_by_table_cloned($status, $sort=0, $group=0, $table_columns=[], $user_id = null) {
    global $lang, $escaper;
    
    // If user_id is not provided, use current session user
    if ($user_id === null) {
        $user_id = isset($_SESSION['uid']) ? (int)$_SESSION['uid'] : 0;
    }
    
    // Check if session exists
    if (!isset($_SESSION['uid'])) {
        echo "<div class='alert alert-danger'>Access denied. Please log in.</div>";
        return;
    }
    
    // Use all available columns if no specific selection
    if (empty($table_columns)) {
        // Get comprehensive risk fields that are actually available in the SQL query
        $all_risk_fields = [
            'id', 'subject', 'calculated_risk', 'residual_risk', 'submission_date', 
            'mitigation_planned', 'management_review', 'status',
            'source', 'category', 'owner', 'submitted_by', 'project_id',
            'risk_assessment', 'additional_notes', 'reference_id', 
            'control_number', 'days_open'
        ];
        
        // Set all columns to true by default
        $table_columns = [];
        foreach ($all_risk_fields as $field) {
            $table_columns[$field] = true;
        }
    }
    
    // Ensure calculated_risk and residual_risk are always included
    if (!isset($table_columns['calculated_risk'])) {
        $table_columns['calculated_risk'] = true;
    }
    if (!isset($table_columns['residual_risk'])) {
        $table_columns['residual_risk'] = true;
    }
    
    // Build table headers based on selected columns
    $headers = [];
    $header_html = "";
    
    // Map column names to match API data
    $column_mapping = [
        'risk_status' => 'status',
        'status' => 'status'
    ];
    
    foreach ($table_columns as $column => $selected) {
        if ($selected) {
            // Use mapped column name for API data
            $api_column = isset($column_mapping[$column]) ? $column_mapping[$column] : $column;
            $label = get_label_by_risk_field_name($column);
            $headers[] = $api_column;
            $header_html .= "<th data-name='" . $column . "' align='left'>" . htmlspecialchars($label) . "</th>";
        }
    }
    
    // Generate unique table ID to avoid conflicts
    $table_id = 'my-risks-table-' . uniqid();
    
    // Display DataTable with AJAX loading
    echo "
    <div id='table-container-{$table_id}'>
        <table id='{$table_id}' width='100%' class='my-risks-datatable table table-bordered table-striped table-condensed table-margin-top mb-0' style='width: 100%'>
            <thead>
                <tr class='main'>{$header_html}</tr>
                <tr class='filter'>{$header_html}</tr>
            </thead>
            <tbody>
            </tbody>
        </table>
    </div>
    ";
    
    // Add JavaScript to initialize DataTable with timeout
    echo "
    <script>
        $(document).ready(function() {
            var tableId = '{$table_id}';
            
            // Wait for any existing DataTables to finish initializing
            setTimeout(function() {
                // Destroy ALL existing DataTables first
                $('.my-risks-datatable').each(function() {
                    if ($.fn.DataTable.isDataTable(this)) {
                        try {
                            $(this).DataTable().destroy();
                        } catch(e) {
                            // Silent error handling
                        }
                    }
                });
                
                // Wait a bit more for cleanup
                setTimeout(function() {
                    var \$table = $('#' + tableId);
                    
                    if (!\$table.length) {
                        return;
                    }
                    
                    // Remove the existing table and create a completely new one
                    \$table.remove();
                    
                    // Create new table HTML with dynamic headers
                    var headerHtml = \"" . addslashes($header_html) . "\";
                    var newTableHtml = '<table id=\"' + tableId + '\" class=\"my-risks-datatable table table-bordered table-striped table-condensed\" style=\"width: 100%\">' +
                        '<thead>' +
                            '<tr>' + headerHtml + '</tr>' +
                        '</thead>' +
                        '<tbody></tbody>' +
                    '</table>';
                    
                    $('#table-container-' + tableId).html(newTableHtml);
                    \$table = $('#' + tableId);
                    
                    // Initialize DataTable with AJAX
                    window.myRisksTableInitialized = true;
                    
                    // Check if DataTable is already initialized
                    if ($.fn.DataTable.isDataTable(\$table[0])) {
                        \$table.DataTable().destroy();
                    }
                    var riskDatatable = \$table.DataTable({
                        scrollX: true,
                        bSort: true,
                        deferRender: false,
                        pagingType: 'simple_numbers',
                        pageLength: 10,
                        lengthMenu: [[10, 25, 50, 100], [10, 25, 50, 100]],
                        ajax: {
                            url: BASE_URL + '/api/reports/dynamic',
                            type: 'post',
                            data: function(d) {
                                d.status = $('#status').val() || 0;
                                d.group = $('#group').val() || 0;
                                d.sort = $('#sort').val() || 0;
                                d.group_value = '';
                                d.table_columns = " . json_encode($headers) . ";
                                d.user_filter = true; // Add flag to filter by current user
                            },
                            dataSrc: function(json) {
                                if (json && json.data && json.data.length > 0) {
                                    return json.data;
                                }
                                return [];
                            },
                            error: function(xhr, status, error) {
                                console.error('AJAX error:', {
                                    status: xhr.status,
                                    statusText: xhr.statusText,
                                    responseText: xhr.responseText,
                                    error: error
                                });
                            }
                        },
                        columns: " . json_encode(array_map(function($col) { return ['data' => $col]; }, $headers)) . ",
                        order: [[0, 'desc']]
                    });
                    
                }, 200);
                
            }, 500);
        });
    </script>
    ";
}

/**
 * FUNCTION: GET MY RISKS BY TABLE WITH AJAX (CLONED)
 * Creates a DataTable for risks owned by the current user with AJAX loading
 * 
 * @param string $table_id The ID of the table
 * @param array $columns The columns configuration
 * @param int $user_id The user ID to filter by (optional)
 * @return void
 */
function get_my_risks_by_table_ajax_cloned($table_id = "my-risks-table", $columns = [], $user_id = null) {
    global $lang, $escaper;
    
    // If user_id is not provided, use current session user
    if ($user_id === null) {
        $user_id = isset($_SESSION['uid']) ? (int)$_SESSION['uid'] : 0;
    }
    
    // Default columns if none provided
    if (empty($columns)) {
        $columns = array("id","risk_status","subject","calculated_risk","submission_date","mitigation_planned","management_review");
    }
    
    $tr = "";
    $index = 0;
    $order_index = 0;
    $order_dir = "asc";

    // If the Customization Extra exists
    $file = realpath(__DIR__ . '/../extras/customization/index.php');
    if (file_exists($file)) {
        // Load it
        require_once($file);
    }

    foreach($columns as $column) {
        if($column == "calculated_risk") {
            $order_index = $index;
            $order_dir = "desc";
        }
        if($column == "subject") {
            $style = "min-width:250px;";
        } else {
            $style = "min-width:100px;";
        }
        if(($pos = stripos($column, "custom_field_")) !== false) {
            if(customization_extra()){
                $field_id = str_replace("custom_field_", "", $column);
                $custom_field = get_field_by_id($field_id);
                $label = $escaper->escapeHtml($custom_field['name']);
                $tr .= "<th data-name='" . $column . "' align='left' style='" . $style . "'>" . $label . "</th>";
                $index++;
            }
        } else {
            $label = get_label_by_risk_field_name($column);
            $tr .= "<th data-name='" . $column . "' align='left' style='" . $style . "'>" . $label . "</th>";
            $index++;
        }
    }

    echo "
        <table id='{$table_id}' width='100%' class='my-risks-datatable table table-bordered table-striped table-condensed'>
            <thead >
                <tr>{$tr}</tr>
            </thead>
            <tbody>
            </tbody>
        </table>
        <script>
            $(function(){
                var form = $('#{$table_id}').parents('form');
                $('#{$table_id} thead tr').clone(true).appendTo( '#{$table_id} thead');
                $('#{$table_id} thead tr:eq(1) th').each( function (i) {
                    var title = $(this).text();
                    var data_name = $(this).attr('data-name');
                    if(data_name == 'mitigation_planned') {
                        $(this).html( '<select name=\"mitigation_planned\" class=\"form-control\"><option value=\"\">--</option><option value=\"".$escaper->escapeHtml($lang['Yes'])."\">".$escaper->escapeHtml($lang['Yes'])."</option><option value=\"".$escaper->escapeHtml($lang['No'])."\">".$escaper->escapeHtml($lang['No'])."</option></select>' );
                    } else if(data_name == 'management_review') {
                        $(this).html( '<select name=\"management_review\" class=\"form-control\"><option value=\"\">--</option><option value=\"".$escaper->escapeHtml($lang['Yes'])."\">".$escaper->escapeHtml($lang['Yes'])."</option><option value=\"".$escaper->escapeHtml($lang['No'])."\">".$escaper->escapeHtml($lang['No'])."</option><option value=\"".$escaper->escapeHtml($lang['PASTDUE'])."\">".$escaper->escapeHtml($lang['PASTDUE'])."</option></select>' );
                    } else {
                        $(this).html(''); // To clear the title out of the header cell
                        $('<input type=\"text\" class=\"form-control\">').attr('name', title).attr('placeholder', title).appendTo($(this));
                    }

                    $( 'input, select', this ).on( 'change', function () {
                        if ( datatableInstance.column(i).search() !== this.value ) {
                            datatableInstance.column(i).search( this.value ).draw();
                        }
                    });
                });
                var datatableInstance = $('#{$table_id}').DataTable({
                    bFilter: true,
                    bSort: true,
                    orderCellsTop: true,
                    scrollX: true,
                    pagingType: 'simple_numbers',
                    pageLength: 10,
                    lengthMenu: [[10, 25, 50, 100], [10, 25, 50, 100]],
                    createdRow: function(row, data, index){
                        var background = $('.background-class', $(row)).data('background');
                        $(row).find('td').addClass(background)
                    },
                    order: [[{$order_index}, '{$order_dir}']],
                    ajax: {
                        url: BASE_URL + '/api/reports/my_risks_dynamic?t=' + Date.now(),
                        type: 'post',
                        data: function(d){
                            d.user_id = {$user_id};
                        },
                        error: function(xhr, status, error) {
                            console.error('AJAX Error:', status, error);
                        },
                        success: function(data) {
                            // Success handler
                        },
                        complete: function(response){
                            // Complete handler
                        }
                    },
                });
            });
        </script>
    ";
}

/**
 * FUNCTION: GET MY RISKS BY TABLE
 * Similar to get_risks_by_table() but filtered for current user
 */
function get_my_risks_by_table($status, $sort=0, $group=0, $table_columns=[]) {
    global $lang;
    global $escaper;
    
    $rowCount = 0;
    
    // Get group name from $group
    list($group_name, $order_query) = get_group_name_for_dynamic_risk($group, "");
    
    echo "
        <style>
            #risk-table-container .multiselect-native-select {
                max-width: 600px;
                display: block;
            }
        </style>
    ";
    
    // If Group By is not selected or Import/Export extra is disabled, hide download button by group
    if ($group_name == "none" || !import_export_extra()) {
        echo "
        <style>
            .download-by-group {
                display: none;
            }
        </style>
        ";
    }

    // If Import/Export extra is disabled, hide print button by group
    if (!import_export_extra()) {
        echo "
        <style>
            .print-by-group {
                display: none;
            }
        </style>
        ";
    }
    
    // If the group name is none
    if ($group_name == "none") {
        // Display the table header
        echo "
        <table name='risks' id='risks' data-group='' class='table risk-datatable table-bordered table-striped table-condensed table-margin-top mb-0' style='width: 100%'>
            <thead>
                <tr class='main'>
        ";
                    // Header columns go here
                    get_header_columns(false, $table_columns);
        echo "
                </tr>
                <tr class='filter'>
        ";
                    // Header columns go here
                    get_header_columns(false, $table_columns);
        echo "
                </tr>
            </thead>
            <tbody>
            </tbody>
        </table>
        ";
    } else {
        // For grouped tables, we need to get risks filtered by current user
        $risks = get_my_risks_only_dynamic($need_total_count=false, $status, $sort, 0, [], $rowCount, 0, -1);
        $displayed_group_names = [];

        // For each risk in the risks array
        foreach ($risks as $risk) {
            // We only need these for grouping, it's a waste of time to calculate the rest.
            $status = $risk['status'];
            $scoring_method = get_scoring_method_name($risk['scoring_method']);
            $risk_level = get_risk_level_name_for_scoring($risk, 'inherent');
            $location = $risk['location'];
            $source = $risk['source'];
            $category = $risk['category'];
            $team = $risk['team'];
            $technology = $risk['technology'];
            $owner = $risk['owner'];
            $regulation = try_decrypt($risk['regulation']);
            $project = try_decrypt($risk['project']);
            $next_step = $risk['next_step'];    

            if (!$risk['submission_date'] || stripos($risk['submission_date'], "0000-00-00") !== false) {
                // Set the review date to empty
                $month_submitted = $lang['Unassigned'];
            } else {
                $month_submitted = date('Y F', strtotime($risk['submission_date']));
            }

            // If the group name is not none
            if ($group_name != "none") {
                $initial_group_value = trim(${$group_name} ?? '');
                
                // Check comma splitted group
                if ($group_name == "team" || $group_name == "technology") {
                    if ($initial_group_value) {
                        $group_values_including_empty = str_getcsv($initial_group_value);
                        $group_values = [];
                        foreach ($group_values_including_empty as $val) {
                            // Remove empty values from group_values
                            if ($val) {
                                $group_values[] = $val;
                            }
                        }
                        $group_value = implode(', ', $group_values);
                    } else {
                        $group_value = $lang['Unassigned'];
                    }
                } else {
                    $group_value = $initial_group_value ?: $lang['Unassigned'];
                }

                // If the group value is not in the displayed group names
                if (!in_array($group_value, $displayed_group_names)) {
                    // Add the group value to the displayed group names
                    $displayed_group_names[] = $group_value;
                    
                    // Display the table header
                    echo "
                    <table class='table risk-datatable table-bordered table-striped table-condensed table-margin-top mb-0' data-group='" . $escaper->escapeHtml($group_value) . "' style='width: 100%'>
                        <thead>
                            <tr class='main'>
                    ";
                                // Header columns go here
                                get_header_columns(false, $table_columns);
                    echo "
                            </tr>
                            <tr class='filter'>
                    ";
                                // Header columns go here
                                get_header_columns(false, $table_columns);
                    echo "
                            </tr>
                        </thead>
                        <tbody>
                        </tbody>
                    </table>
                    ";
                }
            }
        }
    }
}

/**
 * FUNCTION: GET MY RISKS ONLY DYNAMIC
 * Similar to get_risks_only_dynamic() but filtered for current user
 */
function get_my_risks_only_dynamic($need_total_count=false, $status, $sort, $group, $column_filters, &$rowCount, $start=0, $length=-1) {
    global $lang, $escaper;
    
    // Get current user ID
    $user_id = $_SESSION['uid'];
    
    // Build the query similar to get_risks_only_dynamic but with user filter
    $where_conditions = ["owner = :user_id"];
    $params = [':user_id' => $user_id];
    
    // Add status filter
    switch($status) {
        case 0: // Open risks
            $where_conditions[] = "status != 'Closed'";
            break;
        case 1: // Closed risks
            $where_conditions[] = "status = 'Closed'";
            break;
        case 2: // All risks
            // No additional status filter
            break;
    }
    
    $where_clause = "WHERE " . implode(" AND ", $where_conditions);
    
    // Get total count if needed
    if ($need_total_count) {
        $count_sql = "SELECT COUNT(*) as total FROM risks $where_clause";
        $stmt = $db->prepare($count_sql);
        foreach ($params as $key => $value) {
            $stmt->bindValue($key, $value);
        }
        $stmt->execute();
        $rowCount = $stmt->fetch(PDO::FETCH_ASSOC)['total'];
    }
    
    // Get risks data
    $sql = "SELECT * FROM risks $where_clause ORDER BY id DESC";
    if ($length > 0) {
        $sql .= " LIMIT $start, $length";
    }
    
    $stmt = $db->prepare($sql);
    foreach ($params as $key => $value) {
        $stmt->bindValue($key, $value);
    }
    $stmt->execute();
    
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Decode base64-encoded DataTable column-filter values (comma-joined), mirroring
 * the report table's decoding. Returns the decoded values and flags whether the
 * "_empty" (unassigned) sentinel was present.
 *
 * @param string $value
 * @param bool $has_empty
 * @return string[]
 */
function risk_cloned_decode_filter_values($value, &$has_empty = false)
{
    $has_empty = false;
    $decoded = [];
    foreach (explode(',', (string)$value) as $part) {
        $part = trim($part);
        if ($part === '') {
            continue;
        }
        if ($part === '_empty') {
            $has_empty = true;
            continue;
        }
        $d = base64_decode($part, true);
        if ($d !== false && $d !== '' && base64_encode($d) === $part) {
            $decoded[] = $d;
        } else {
            $decoded[] = $part;
        }
    }
    return $decoded;
}

/**
 * FUNCTION: GET RISKS WITH FILTERS CLONED (my | all scope)
 * Similar to risks_query(); my scope filters owner, all scope uses reporting visibility.
 */
function get_risks_with_filters_cloned($status, $sort, $group, $column_filters, &$rowCount, $start = 0, $length = -1, $scope = 'my', $group_value = "", $orderColumnName = null, $orderDir = "desc", $risks_by_team = 0, $teams = [], $owners = [], $regulations = [], $optional_filters = false)
{
    global $lang, $escaper;

    try {
        $where_conditions = [];
        $params = [];

        if ($scope === 'all') {
            if (team_separation_extra()) {
                require_once realpath(__DIR__ . '/../extras/separation/index.php');
                $team_query = get_user_teams_query('a');
                if ($team_query !== '') {
                    $where_conditions[] = $team_query;
                }
            }
        } elseif ($scope === 'by_team') {
            // "By team" report scope: no fixed owner filter; team/owner restriction
            // is applied below via the risks_by_team block (mirrors make_full_risks_sql).
            // Nothing extra to add here.
        } else {
            $user_id = isset($_SESSION['uid']) ? (int)$_SESSION['uid'] : 0;
            if ($user_id <= 0) {
                $rowCount = 0;
                return [];
            }
            $where_conditions[] = 'a.owner = :user_id';
            $params[':user_id'] = $user_id;
        }

        switch ($status) {
            case 0:
                $where_conditions[] = "a.status != 'Closed'";
                break;
            case 1:
                $where_conditions[] = "a.status = 'Closed'";
                break;
            case 2:
                break;
        }

        // Team/owner/regulation filtering.
        // - risks_by_team: "open risks by team" report — scope is narrowed to the
        //   user's membership when no team is selected.
        // - optional_filters: dynamic risk report — filters are optional and empty
        //   means "no filter" (no scope change).
        if ($risks_by_team || $optional_filters) {
            $user_id = isset($_SESSION['uid']) ? (int)$_SESSION['uid'] : 0;
            $may_view_all = false;
            if ($risks_by_team && $user_id > 0) {
                if (!function_exists('rbac_scope_user_may_view_all')) {
                    require_once realpath(__DIR__ . '/rbac_scope.php');
                }
                $may_view_all = rbac_scope_user_may_view_all($user_id);
            }

            $allowed_team_ids = [];
            $membership_team_ids = [];
            if ($risks_by_team && !$may_view_all && $user_id > 0) {
                if (function_exists('get_user_teams')) {
                    $membership_team_ids = sanitize_int_array(get_user_teams($user_id));
                    $allowed_team_ids = $membership_team_ids;
                }
                if (function_exists('get_user_assignments')) {
                    $center_scope_ids = [];
                    foreach (get_user_assignments($user_id) as $assignment) {
                        if (($assignment['scope_type'] ?? '') === 'TEAM' && !empty($assignment['team_id'])) {
                            $allowed_team_ids[] = (int) $assignment['team_id'];
                        } elseif (($assignment['scope_type'] ?? '') === 'CENTER' && !empty($assignment['center_id'])) {
                            $center_scope_ids[] = (int) $assignment['center_id'];
                        }
                    }
                    $center_scope_ids = array_values(array_unique(array_filter($center_scope_ids)));
                    if (!empty($center_scope_ids)) {
                        try {
                            $center_scope_in = implode(',', $center_scope_ids);
                            $db2 = db_open();
                            $qres = $db2->query("SELECT `value` FROM `team` WHERE `center_id` IN ({$center_scope_in})");
                            while ($qrow = $qres->fetch(PDO::FETCH_COLUMN)) {
                                $allowed_team_ids[] = (int) $qrow;
                            }
                            db_close($db2);
                        } catch (Throwable $e) {
                            error_log('[reporting] expand center scope teams: ' . $e->getMessage());
                        }
                    }
                    $allowed_team_ids = array_values(array_unique(array_filter($allowed_team_ids)));
                }
            }

            $teams = (array) $teams;
            $owners = (array) $owners;

            if ($risks_by_team && count($teams) === 0) {
                $teams = !empty($membership_team_ids) ? $membership_team_ids : $allowed_team_ids;
            }

            $team_querys = [];

            if (!empty($teams)) {
                $team_filter = [];

                if (($position = array_search(0, $teams)) !== false) {
                    unset($teams[$position]);
                    $team_filter[] = 'NOT EXISTS (SELECT 1 FROM risk_to_team rtt0 WHERE rtt0.risk_id = a.id)';
                }

                $teams = sanitize_int_array($teams);

                if ($risks_by_team && !empty($allowed_team_ids)) {
                    $teams = array_values(array_intersect($teams, $allowed_team_ids));
                }

                if (!empty($teams)) {
                    $team_filter[] = 'EXISTS (SELECT 1 FROM risk_to_team rtt1 WHERE rtt1.risk_id = a.id AND rtt1.team_id IN (' . implode(',', $teams) . '))';
                }

                if (!empty($team_filter)) {
                    $team_querys[] = '(' . implode(' OR ', $team_filter) . ')';
                }
            }

            if (!empty($owners)) {
                $owner_placeholders = [];
                foreach ($owners as $i => $owner) {
                    $ph = ':owner_bt' . $i;
                    $owner_placeholders[] = $ph;
                    $params[$ph] = (int) $owner;
                }
                $team_querys[] = '(a.owner IN (' . implode(',', $owner_placeholders) . '))';
            }

            $regulations = (array) $regulations;
            if (!empty($regulations)) {
                $reg_filter = [];
                $regulations = array_map('strval', $regulations);
                if (($position = array_search('0', $regulations, true)) !== false) {
                    unset($regulations[$position]);
                    $reg_filter[] = "(a.regulation IS NULL OR a.regulation = 0 OR a.regulation = '')";
                }
                $regulations = array_values(array_filter(array_map('intval', $regulations), static function ($v): bool {
                    return $v > 0;
                }));
                if (!empty($regulations)) {
                    $params[':reg_bt'] = implode(',', $regulations);
                    $reg_filter[] = 'FIND_IN_SET(a.regulation, :reg_bt)';
                }
                if (!empty($reg_filter)) {
                    $team_querys[] = '(' . implode(' OR ', $reg_filter) . ')';
                }
            }

            if (!empty($team_querys)) {
                $where_conditions[] = '(' . implode(' AND ', $team_querys) . ')';
            } elseif ($risks_by_team && !$may_view_all) {
                $where_conditions[] = '0';
            }
        }

        // Apply DataTable column filters so the export matches the risks currently
        // shown in the on-screen table. Filters arrive as an associative
        // {name: value} map; multi-select values are comma-joined and dropdown IDs
        // are base64-encoded (mirroring the report table's column filters).
        if (!empty($column_filters) && is_array($column_filters)) {
            foreach ($column_filters as $name => $value) {
                $name = trim((string)$name);
                if ($name === '' || strpos($name, '_operator') !== false) {
                    continue;
                }
                if (is_array($value)) {
                    $value = implode(',', array_map('strval', $value));
                }
                $value = trim((string)$value);
                if ($value === '') {
                    continue;
                }

                $bind = ':cf_' . md5($name);

                // Numeric score columns (operator-aware: >, >=, =, <=, <).
                $numeric_cols = [
                    'calculated_risk' => 'b.calculated_risk',
                    'current_risk' => 'b.current_risk',
                    'residual_risk_new' => 'b.target_risk',
                    'target_risk' => 'b.target_risk',
                    'CLASSIC_likelihood' => 'b.CLASSIC_likelihood',
                    'CLASSIC_impact' => 'b.CLASSIC_impact',
                    'current_likelihood' => 'b.current_likelihood',
                    'current_impact' => 'b.current_impact',
                    'target_likelihood' => 'b.target_likelihood',
                    'target_impact' => 'b.target_impact',
                ];
                if (isset($numeric_cols[$name])) {
                    $op_code = isset($column_filters[$name . '_operator']) ? (int)$column_filters[$name . '_operator'] : 2;
                    $operators = ['>', '>=', '=', '<=', '<'];
                    $operator = $operators[$op_code] ?? '=';
                    $where_conditions[] = "{$numeric_cols[$name]} {$operator} {$bind}";
                    $params[$bind] = $value;
                    continue;
                }

                // Text columns (case-insensitive substring match).
                $text_cols = [
                    'subject' => 'a.subject',
                    'reference_id' => 'a.reference_id',
                    'control_number' => 'a.control_number',
                    'risk_code' => 'a.risk_code',
                    'id' => 'a.risk_code',
                    'risk_assessment' => 'a.assessment',
                    'additional_notes' => 'a.notes',
                    'current_solution' => 'p.current_solution',
                    'security_requirements' => 'p.security_requirements',
                    'security_recommendations' => 'p.security_recommendations',
                ];
                if (isset($text_cols[$name])) {
                    $where_conditions[] = "{$text_cols[$name]} LIKE {$bind}";
                    $params[$bind] = "%{$value}%";
                    continue;
                }

                // Date columns (substring match).
                if (in_array($name, ['submission_date', 'review_date'], true)) {
                    $where_conditions[] = "a.{$name} LIKE {$bind}";
                    $params[$bind] = "%{$value}%";
                    continue;
                }
                if ($name === 'closure_date') {
                    $where_conditions[] = "cls.closure_date LIKE {$bind}";
                    $params[$bind] = "%{$value}%";
                    continue;
                }
                if ($name === 'planning_date') {
                    $where_conditions[] = "p.planning_date LIKE {$bind}";
                    $params[$bind] = "%{$value}%";
                    continue;
                }
                if ($name === 'mitigation_date') {
                    $where_conditions[] = "p.submission_date LIKE {$bind}";
                    $params[$bind] = "%{$value}%";
                    continue;
                }

                // Dropdown / ID columns (base64-encoded IDs, matched via FIND_IN_SET).
                $dropdown_cols = [
                    'risk_status' => 'a.status',
                    'status' => 'a.status',
                    'owner' => 'a.owner',
                    'submitted_by' => 'a.submitted_by',
                    'source' => 'a.source',
                    'category' => 'a.category',
                    'scoring_method' => 'b.scoring_method',
                    'regulation' => 'a.regulation',
                    'mitigation_owner' => 'p.mitigation_owner',
                    'mitigation_effort' => 'p.mitigation_effort',
                    'planning_strategy' => 'p.planning_strategy',
                ];
                if (isset($dropdown_cols[$name])) {
                    $has_empty = false;
                    $decoded = risk_cloned_decode_filter_values($value, $has_empty);
                    $col = $dropdown_cols[$name];
                    $where_conditions[] = $has_empty
                        ? "(FIND_IN_SET({$col}, {$bind}) OR {$col} IS NULL)"
                        : "FIND_IN_SET({$col}, {$bind})";
                    $params[$bind] = implode(',', $decoded);
                    continue;
                }

                // Relation columns that already have a JOIN in the export query
                // (matched directly on the joined table).
                $joined_relation_cols = [
                    'location' => 'rtl.location_id',
                    'risk_mapping' => 'rc.id',
                    'risk_mapping_risk' => 'rc.id',
                    'risk_mapping_risk_grouping' => 'rg.value',
                    'risk_mapping_function' => 'rf.value',
                    'threat_mapping' => 'tc.id',
                    'closed_by' => 'cls.user_id',
                    'close_reason' => 'cls.close_reason',
                ];
                if (isset($joined_relation_cols[$name])) {
                    $has_empty = false;
                    $decoded = risk_cloned_decode_filter_values($value, $has_empty);
                    $col = $joined_relation_cols[$name];
                    $where_conditions[] = $has_empty
                        ? "(FIND_IN_SET({$col}, {$bind}) OR {$col} IS NULL)"
                        : "FIND_IN_SET({$col}, {$bind})";
                    $params[$bind] = implode(',', $decoded);
                    continue;
                }

                // Text relation columns already joined (substring match).
                $joined_text_cols = [
                    'risk_mapping_description' => 'rc.description',
                    'close_out' => 'cls.note',
                ];
                if (isset($joined_text_cols[$name])) {
                    $where_conditions[] = "{$joined_text_cols[$name]} LIKE {$bind}";
                    $params[$bind] = "%{$value}%";
                    continue;
                }

                // Multi-valued relation columns without a JOIN in the export query.
                // Matched via EXISTS on the relationship table.
                $relation_cols = [
                    'team' => ['risk_to_team', 'risk_id', 'a.id', 'team_id', ''],
                    'technology' => ['risk_to_technology', 'risk_id', 'a.id', 'technology_id', ''],
                    'risk_tags' => ['tags_taggees', 'taggee_id', 'a.id', 'tag_id', "type = 'risk'"],
                    'additional_stakeholders' => ['risk_to_additional_stakeholder', 'risk_id', 'a.id', 'user_id', ''],
                    'affected_assets' => ['risks_to_assets', 'risk_id', 'a.id', 'asset_id', ''],
                    'mitigation_team' => ['mitigation_to_team', 'mitigation_id', 'p.id', 'team_id', ''],
                    'mitigation_controls' => ['mitigation_to_controls', 'mitigation_id', 'p.id', 'control_id', ''],
                    'reviewer' => ['mgmt_reviews', 'risk_id', 'a.id', 'reviewer', ''],
                    'next_step' => ['mgmt_reviews', 'risk_id', 'a.id', 'next_step', ''],
                ];
                if (isset($relation_cols[$name])) {
                    [$rel_table, $rel_fk, $rel_fk_expr, $rel_col, $rel_extra] = $relation_cols[$name];
                    $has_empty = false;
                    $decoded = risk_cloned_decode_filter_values($value, $has_empty);
                    $extra_e = $rel_extra !== '' ? " AND rf.{$rel_extra}" : '';
                    $extra_n = $rel_extra !== '' ? " AND rn.{$rel_extra}" : '';
                    $exists = "EXISTS (SELECT 1 FROM {$rel_table} rf WHERE rf.{$rel_fk} = {$rel_fk_expr}{$extra_e} AND FIND_IN_SET(rf.{$rel_col}, {$bind}))";
                    if ($has_empty) {
                        $not_exists = "NOT EXISTS (SELECT 1 FROM {$rel_table} rn WHERE rn.{$rel_fk} = {$rel_fk_expr}{$extra_n})";
                        $where_conditions[] = "({$exists} OR {$not_exists})";
                    } else {
                        $where_conditions[] = $exists;
                    }
                    $params[$bind] = implode(',', $decoded);
                    continue;
                }

                // mgmt_reviews comment (substring match on the latest reviews).
                if ($name === 'comments') {
                    $where_conditions[] = "EXISTS (SELECT 1 FROM mgmt_reviews rv WHERE rv.risk_id = a.id AND rv.comments LIKE {$bind})";
                    $params[$bind] = "%{$value}%";
                    continue;
                }

                // days_open is computed; match it with the operator.
                if ($name === 'days_open') {
                    $op_code = isset($column_filters[$name . '_operator']) ? (int)$column_filters[$name . '_operator'] : 2;
                    $operators = ['>', '>=', '=', '<=', '<'];
                    $operator = $operators[$op_code] ?? '=';
                    $where_conditions[] = "DATEDIFF(IF(a.status != 'Closed', NOW(), cls.closure_date), a.submission_date) {$operator} {$bind}";
                    $params[$bind] = $value;
                    continue;
                }

                // Unknown / unmapped column: leave unfiltered rather than erroring.
            }
        }

        $where_clause = count($where_conditions) ? ('WHERE ' . implode(' AND ', $where_conditions)) : '';

        $db = db_open();

        // The column-filter conditions may reference the risk_scoring (b),
        // mitigations (p), closures (cls), risk_to_location (rtl), and the
        // catalog aliases (tc/rc/rg/rf), so the count query must join those
        // tables too and deduplicate on the risk id.
        $count_sql = "SELECT COUNT(DISTINCT a.id) as total FROM risks a "
            . "LEFT JOIN risk_scoring b ON a.id = b.id "
            . "LEFT JOIN closures cls ON a.close_id = cls.id "
            . "LEFT JOIN mitigations p ON a.id = p.risk_id "
            . "LEFT JOIN risk_to_location rtl ON a.id = rtl.risk_id "
            . "LEFT JOIN threat_catalog tc ON FIND_IN_SET(tc.id, a.threat_catalog_mapping) > 0 "
            . "LEFT JOIN risk_catalog rc ON FIND_IN_SET(rc.id, a.risk_catalog_mapping) > 0 "
            . "LEFT JOIN risk_grouping rg ON rc.grouping = rg.value "
            . "LEFT JOIN risk_function rf ON rc.function = rf.value "
            . "$where_clause";
        $stmt = $db->prepare($count_sql);
        foreach ($params as $key => $value) {
            $stmt->bindValue($key, $value);
        }
        $stmt->execute();
        $rowCount = (int)($stmt->fetch(PDO::FETCH_ASSOC)['total'] ?? 0);

        $sql = "SELECT 
                a.*, 
                a.risk_code,
                a.assessment AS risk_assessment,
                a.notes AS additional_notes,
                GROUP_CONCAT(DISTINCT loc.name SEPARATOR ', ') AS location,
                DATEDIFF(IF(a.status != 'Closed', NOW(), cls.closure_date), a.submission_date) AS days_open,
                cls.closure_date,
                cu.name AS closed_by,
                cr.name AS close_reason,
                cls.note AS close_out,
                (
                    SELECT
                        GROUP_CONCAT(DISTINCT rta.asset_id SEPARATOR ',')
                    FROM
                        risks_to_assets rta
                    WHERE
                        rta.risk_id=a.id
                ) AS affected_assets,
                (
                    SELECT
                        GROUP_CONCAT(DISTINCT rtag.asset_group_id SEPARATOR ',')
                    FROM
                        risks_to_asset_groups rtag
                    WHERE
                        rtag.risk_id=a.id
                ) AS affected_asset_groups,
                b.calculated_risk,
                b.scoring_method,
                IFNULL(b.current_risk, 0) AS residual_risk,
                b.current_risk AS current_risk,
                b.target_risk AS residual_risk_new,
                b.current_likelihood,
                b.current_impact,
                b.target_likelihood,
                b.target_impact,
                b.CLASSIC_likelihood,
                b.CLASSIC_impact,
                p.id as mitigation_planned,
                q.name AS planning_strategy,
                t.name AS mitigation_owner,
                (
                    SELECT
                        GROUP_CONCAT(DISTINCT team.name SEPARATOR ',')
                    FROM
                        team, mitigation_to_team mtt
                    WHERE
                        mtt.mitigation_id=p.id AND mtt.team_id=team.value
                ) AS mitigation_team,
                GROUP_CONCAT(DISTINCT p.current_solution SEPARATOR ', ') AS current_solution,
                GROUP_CONCAT(DISTINCT p.security_requirements SEPARATOR ', ') AS security_requirements,
                GROUP_CONCAT(DISTINCT p.security_recommendations SEPARATOR ', ') AS security_recommendations,
                COALESCE(mr.mgmt_review, 0) as management_review,
                GROUP_CONCAT(DISTINCT rc.name SEPARATOR ', ') AS risk_mapping,
                GROUP_CONCAT(DISTINCT tc.name SEPARATOR ', ') AS threat_mapping,
                GROUP_CONCAT(DISTINCT rg.name SEPARATOR ', ') AS risk_mapping_risk_grouping,
                GROUP_CONCAT(DISTINCT rc.number SEPARATOR ', ') AS risk_mapping_risk,
                GROUP_CONCAT(DISTINCT rc.description SEPARATOR ', ') AS risk_mapping_description,
                GROUP_CONCAT(DISTINCT rf.name SEPARATOR ', ') AS risk_mapping_function,
                (
                    SELECT
                        GROUP_CONCAT(DISTINCT t.tag ORDER BY t.tag ASC SEPARATOR '|')
                    FROM
                        tags t, tags_taggees tt
                    WHERE
                        tt.tag_id = t.id AND tt.taggee_id=a.id AND tt.type='risk'
                ) AS risk_tags,
                (
                    SELECT
                        GROUP_CONCAT(DISTINCT team.name SEPARATOR ',')
                    FROM
                        team, risk_to_team rtt
                    WHERE
                        rtt.risk_id=a.id AND rtt.team_id=team.value
                ) AS team,
                (
                    SELECT
                        GROUP_CONCAT(DISTINCT u.name SEPARATOR ',')
                    FROM
                        user u, risk_to_additional_stakeholder rtas
                    WHERE
                        rtas.risk_id=a.id AND rtas.user_id=u.value
                ) AS additional_stakeholders,
                (
                    SELECT
                        GROUP_CONCAT(DISTINCT tech.name SEPARATOR ',')
                    FROM
                        technology tech, risk_to_technology rttg
                    WHERE
                        rttg.risk_id=a.id AND rttg.technology_id=tech.value
                ) AS technology
            FROM risks a
            LEFT JOIN risk_scoring b ON a.id = b.id
            LEFT JOIN closures cls ON a.close_id = cls.id
            LEFT JOIN user cu ON cls.user_id = cu.value
            LEFT JOIN close_reason cr ON cr.value = cls.close_reason
            LEFT JOIN risk_to_location rtl ON a.id = rtl.risk_id
            LEFT JOIN location loc ON rtl.location_id = loc.value
            LEFT JOIN mitigations p ON a.id = p.risk_id
            LEFT JOIN planning_strategy q ON p.planning_strategy = q.value
            LEFT JOIN user t ON p.mitigation_owner = t.value
            LEFT JOIN threat_catalog tc ON FIND_IN_SET(tc.id, a.threat_catalog_mapping) > 0
            LEFT JOIN risk_catalog rc ON FIND_IN_SET(rc.id, a.risk_catalog_mapping) > 0
            LEFT JOIN risk_grouping rg ON rc.grouping = rg.value
            LEFT JOIN risk_function rf ON rc.function = rf.value
            LEFT JOIN (
                SELECT risk_id, COUNT(*) as mgmt_review 
                FROM mgmt_reviews 
                GROUP BY risk_id
            ) mr ON a.id = mr.risk_id
            $where_clause
            GROUP BY a.id
            ORDER BY a.id DESC";

        if ($length > 0) {
            $sql .= " LIMIT $start, $length";
        }

        $stmt = $db->prepare($sql);
        foreach ($params as $key => $value) {
            $stmt->bindValue($key, $value);
        }
        $stmt->execute();

        $result = $stmt->fetchAll(PDO::FETCH_ASSOC);
        db_close($db);

        return $result;
    } catch (Exception $e) {
        return [];
    }
}

/**
 * FUNCTION: GET MY RISKS WITH FILTERS CLONED
 * Similar to risks_query() but filtered for current user
 */
function get_my_risks_with_filters_cloned($status, $sort, $group, $column_filters, &$rowCount, $start=0, $length=-1, $group_value="", $orderColumnName=null, $orderDir="desc", $teams=[], $owners=[], $regulations=[], $optional_filters=false) {
    return get_risks_with_filters_cloned($status, $sort, $group, $column_filters, $rowCount, $start, $length, 'my', $group_value, $orderColumnName, $orderDir, 0, $teams, $owners, $regulations, $optional_filters);
}

/**
 * FUNCTION: GET ALL RISKS WITH FILTERS CLONED
 * Same export fields as get_my_risks_with_filters_cloned() without owner filter.
 */
function get_all_risks_with_filters_cloned($status, $sort, $group, $column_filters, &$rowCount, $start=0, $length=-1, $group_value="", $orderColumnName=null, $orderDir="desc", $teams=[], $owners=[], $regulations=[], $optional_filters=false) {
    return get_risks_with_filters_cloned($status, $sort, $group, $column_filters, $rowCount, $start, $length, 'all', $group_value, $orderColumnName, $orderDir, 0, $teams, $owners, $regulations, $optional_filters);
}

/**
 * FUNCTION: GET RISKS BY TEAM WITH FILTERS CLONED
 * Mirrors the "open risks by team" report: team/owner multiselect filters plus
 * the current user's reporting visibility scope.
 */
function get_risks_by_team_with_filters_cloned($status, $sort, $group, $column_filters, &$rowCount, $start=0, $length=-1, $group_value="", $orderColumnName=null, $orderDir="desc", $teams=[], $owners=[], $regulations=[]) {
    return get_risks_with_filters_cloned($status, $sort, $group, $column_filters, $rowCount, $start, $length, 'by_team', $group_value, $orderColumnName, $orderDir, 1, $teams, $owners, $regulations);
}

/**
 * FUNCTION: MY RISKS DYNAMIC API FORM
 * API endpoint for DataTable AJAX requests for user's risks
 */
function myRisksDynamicForm()
{
    global $escaper;

    api_guard_my_risk_views();

    $user_id = api_rbac_user_id();
    // file_put_contents(__DIR__ . '/../custom_debug.log', date('Y-m-d H:i:s') . " - User logged in with UID: $user_id\n", FILE_APPEND);
    
    // Get the status, sort, and group
    $draw   = isset($_POST['draw']) ? $escaper->escapeHtml($_POST['draw']) : 1;
    $status = isset($_POST['status']) ? (int)$_POST['status'] : 0;
    $sort   = isset($_POST['sort']) ? (int)$_POST['sort'] : 0;
    $group  = isset($_POST['group']) ? (int)$_POST['group'] : 0;

    $start  = isset($_POST['start']) ? (int)$_POST['start'] : 0;
    $length = isset($_POST['length']) ? (int)$_POST['length'] : 10;
    
    // Get column filters
    $column_filters = isset($_POST['columnFilters']) ? $_POST['columnFilters'] : [];
    $table_columns = isset($_POST['table_columns']) ? $_POST['table_columns'] : [];
    
    // file_put_contents(__DIR__ . '/../custom_debug.log', date('Y-m-d H:i:s') . " - Parameters: draw=$draw, status=$status, sort=$sort, group=$group, start=$start, length=$length\n", FILE_APPEND);
    // file_put_contents(__DIR__ . '/../custom_debug.log', date('Y-m-d H:i:s') . " - POST status value: " . (isset($_POST['status']) ? $_POST['status'] : 'not set') . "\n", FILE_APPEND);
    
    // Get risks for the user
    try {
        // file_put_contents(__DIR__ . '/../custom_debug.log', date('Y-m-d H:i:s') . " - Getting risks for user_id=$user_id\n", FILE_APPEND);
        
        // Get real risks data
        $risks = get_my_risks_with_filters_cloned($status, $sort, $group, $column_filters, $rowCount);
        
        // file_put_contents(__DIR__ . '/../custom_debug.log', date('Y-m-d H:i:s') . " - Found " . count($risks) . " risks\n", FILE_APPEND);
        
        // Apply pagination
        $total_records = count($risks);
        $risks = array_slice($risks, $start, $length);
        
        // file_put_contents(__DIR__ . '/../custom_debug.log', date('Y-m-d H:i:s') . " - Applied pagination: total=$total_records, showing=" . count($risks) . "\n", FILE_APPEND);
        
        $datas = array();
        // file_put_contents(__DIR__ . '/../custom_debug.log', date('Y-m-d H:i:s') . " - Starting foreach loop with " . count($risks) . " risks\n", FILE_APPEND);
        
        foreach($risks as $index => $row){
            // file_put_contents(__DIR__ . '/../custom_debug.log', date('Y-m-d H:i:s') . " - Processing risk $index: " . json_encode($row) . "\n", FILE_APPEND);
            
            $original_id = (int)$row['id'];
            $display_id = risk_get_display_id((int) $original_id);
            
            // Debug log for ID
            // file_put_contents(__DIR__ . '/../custom_debug.log', date('Y-m-d H:i:s') . " - ID Debug: original_id=$original_id, display_id=$display_id\n", FILE_APPEND);
            
            // Process mitigation_planned and management_review fields
            // Check if $lang is available, if not use fallback
            $yes_text = (isset($lang['Yes']) && !empty($lang['Yes'])) ? $lang['Yes'] : 'Có';
            $no_text = (isset($lang['No']) && !empty($lang['No'])) ? $lang['No'] : 'Không';
            
            // Debug log for language
            // file_put_contents(__DIR__ . '/../custom_debug.log', date('Y-m-d H:i:s') . " - Language Debug: lang_yes=" . (isset($lang['Yes']) ? $lang['Yes'] : 'NOT_SET') . ", lang_no=" . (isset($lang['No']) ? $lang['No'] : 'NOT_SET') . ", using_yes=$yes_text, using_no=$no_text\n", FILE_APPEND);
            
            // Create link URL for risk detail - use display_id
            $base_url = 'https://mbrisk.27001.vn';
            $link_url = $base_url . '/' . ltrim(get_risk_url_relative($display_id), '../');
            
            // Debug log for link URL
            // file_put_contents(__DIR__ . '/../custom_debug.log', date('Y-m-d H:i:s') . " - Link URL Debug: original_id=$original_id, display_id=$display_id, link_url=$link_url\n", FILE_APPEND);
            
            // Test if the risk exists by checking if we can access it
            $test_url = $base_url . '/' . ltrim(get_risk_url_relative($original_id), '../');
            // file_put_contents(__DIR__ . '/../custom_debug.log', date('Y-m-d H:i:s') . " - Test URL: $test_url\n", FILE_APPEND);
            
            // mitigation_planned: p.id (0 = No, >0 = Yes) - use planned_mitigation function
            if (isset($row['mitigation_planned'])) {
                $mitigation_id = (int)$row['mitigation_planned'];
                if ($mitigation_id > 0) {
                    // Has mitigation - link to mitigation section
                    $mit_url = get_risk_url_relative($display_id) . "&type=1&active=ReviewRisksRegularly#mitigation";
                    $row['mitigation_planned'] = "<a href='{$mit_url}' target='_blank' class='mitigation yes open-in-new-tab' style='color: #27a9e3; text-decoration: none;'>{$yes_text}</a>";
                } else {
                    // No mitigation - link to create mitigation
                    $mit_url = get_risk_url_relative($display_id) . "&type=1&action=editmitigation&active=ReviewRisksRegularly#mitigation";
                    $row['mitigation_planned'] = "<a href='{$mit_url}' target='_blank' class='open-in-new-tab' style='color: #27a9e3; text-decoration: none;'>{$no_text}</a>";
                }
            } else {
                // No mitigation data - link to create mitigation
                $mit_url = get_risk_url_relative($display_id) . "&type=1&action=editmitigation&active=ReviewRisksRegularly#mitigation";
                $row['mitigation_planned'] = "<a href='{$mit_url}' target='_blank' class='open-in-new-tab' style='color: #27a9e3; text-decoration: none;'>{$no_text}</a>";
            }
            
            // management_review: count of mgmt_reviews (0 = No, >0 = Yes) - use management_review function
            if (isset($row['management_review'])) {
                $mgmt_review = (int)$row['management_review'];
                if ($mgmt_review > 0) {
                    // Has management review - link to review section
                    $rev_url = get_risk_url_relative($display_id) . "&type=2&action=editreview&active=ReviewRisksRegularly#review";
                    $row['management_review'] = "<a href='{$rev_url}' target='_blank' class='management yes open-in-new-tab' style='color: #27a9e3; text-decoration: none;'>{$yes_text}</a>";
                } else {
                    // No management review - link to create review
                    $rev_url = get_risk_url_relative($display_id) . "&type=2&action=editreview&active=ReviewRisksRegularly#review";
                    $row['management_review'] = "<a href='{$rev_url}' target='_blank' class='open-in-new-tab' style='color: #27a9e3; text-decoration: none;'>{$no_text}</a>";
                }
            } else {
                // No management review data - link to create review
                $rev_url = get_risk_url_relative($display_id) . "&type=2&action=editreview&active=ReviewRisksRegularly#review";
                $row['management_review'] = "<a href='{$rev_url}' target='_blank' class='open-in-new-tab' style='color: #27a9e3; text-decoration: none;'>{$no_text}</a>";
            }
            
            // Create link for ID column - use display_id for the link (like dynamic_risk_report.php)
            $row['id'] = render_risk_link($display_id, $row, '', 'text-info', true, false);
            
            // Format calculated_risk with color like dynamic_risk_report.php
            if (isset($row['calculated_risk'])) {
                // Get risk levels if not already available
                if (!isset($risk_levels) || !is_array($risk_levels)) {
                    $risk_levels = get_risk_levels();
                }
                // Check if $risk_levels is available and not null
                if (isset($risk_levels) && is_array($risk_levels)) {
                    $color = get_risk_color_from_levels($row['calculated_risk'], $risk_levels);
                    $row['calculated_risk'] = "<div class='".$escaper->escapeHtml($color)."'><div class='risk-cell-holder'>" . $escaper->escapeHtml($row['calculated_risk']) . "<span class=\"risk-color\" style=\"background-color:" . $escaper->escapeHtml($color) . "\"></span></div></div>";
                } else {
                    // Fallback if risk_levels is not available
                    $row['calculated_risk'] = $escaper->escapeHtml($row['calculated_risk']);
                }
            }
            
            // Debug log for link
            // file_put_contents(__DIR__ . '/../custom_debug.log', date('Y-m-d H:i:s') . " - Link Debug: link_url=$link_url\n", FILE_APPEND);
            
            $datas[] = $row;
            // file_put_contents(__DIR__ . '/../custom_debug.log', date('Y-m-d H:i:s') . " - Added risk $index to datas array\n", FILE_APPEND);
        }
        
        // file_put_contents(__DIR__ . '/../custom_debug.log', date('Y-m-d H:i:s') . " - Finished foreach loop, datas count: " . count($datas) . "\n", FILE_APPEND);

        $result = array(
            "draw" => $draw,
            "recordsTotal" => $total_records,
            "recordsFiltered" => $total_records,
            "data" => $datas
        );
        
        // file_put_contents(__DIR__ . '/../custom_debug.log', date('Y-m-d H:i:s') . " - Returning " . count($datas) . " records\n", FILE_APPEND);
        // file_put_contents(__DIR__ . '/../custom_debug.log', date('Y-m-d H:i:s') . " - Response: " . json_encode($result) . "\n", FILE_APPEND);
        
        // Return JSON response
        json_response(200, null, $result);
        
    } catch (Exception $e) {
        // file_put_contents(__DIR__ . '/../custom_debug.log', date('Y-m-d H:i:s') . " - ERROR: " . $e->getMessage() . "\n", FILE_APPEND);
        
        // Fallback to test data if real data fails
        $datas = array(
            array(
                'id' => 1001,
                'subject' => 'Test Risk 1',
                'status' => 'Open',
                'calculated_risk' => 5.5,
                'submission_date' => '2024-01-01',
                'mitigation_planned' => 'Yes',
                'management_review' => 'No'
            ),
            array(
                'id' => 1002,
                'subject' => 'Test Risk 2', 
                'status' => 'Closed',
                'calculated_risk' => 3.2,
                'submission_date' => '2024-01-02',
                'mitigation_planned' => 'No',
                'management_review' => 'Yes'
            )
        );

        $result = array(
            "draw" => $draw,
            "recordsTotal" => 2,
            "recordsFiltered" => 2,
            "data" => $datas,
            "error" => $e->getMessage()
        );
        
        json_response(200, null, $result);
    }
}

/**
 * FUNCTION: MY RISKS DYNAMIC UNIQUE COLUMN DATA API
 * API endpoint for getting unique column data for filters
 */
function myRisksDynamicUniqueColumnDataAPI()
{
    global $escaper;

    api_guard_my_risk_views();

    $user_id = api_rbac_user_id();
    $status = isset($_POST['status']) ? (int)$_POST['status'] : 0;
    $sort = isset($_POST['sort']) ? (int)$_POST['sort'] : 0;
    $group = isset($_POST['group']) ? (int)$_POST['group'] : 0;
    
    // Get risks for the user
    $risks = get_my_risks_with_filters_cloned($status, $sort, $group, [], $rowCount);
    
    // Get unique column data (simplified version)
    $unique_data = [];
    
    // For each risk, collect unique values for each column
    foreach ($risks as $risk) {
        foreach ($risk as $column => $value) {
            if (!isset($unique_data[$column])) {
                $unique_data[$column] = [];
            }
            if (!empty($value) && !in_array($value, $unique_data[$column])) {
                $unique_data[$column][] = $value;
            }
        }
    }
    
    // Return a JSON response
    json_response(200, null, $unique_data);
}

/**
 * FUNCTION: GET MY RISKS FOR USER API (CLONED)
 * API endpoint to get risks for a specific user with DataTable support
 * This function should be called via AJAX from DataTable
 * 
 * @return void (outputs JSON response)
 */
function get_my_risks_for_user_api_cloned() {
    global $lang, $escaper;

    api_guard_my_risk_views();

    // Check permissions
    if (!check_risk_management_access_cloned()) {
        http_response_code(403);
        echo json_encode(['error' => 'Access denied']);
        return;
    }
    
    $user_id = isset($_POST['user_id']) ? (int)$_POST['user_id'] : $_SESSION['uid'];

    // Validate user_id
    if (!$user_id || $user_id <= 0) {
        http_response_code(400);
        echo json_encode(['error' => 'Invalid user ID']);
        return;
    }

    // IDOR protection: Ensure user can only access their own data unless admin
    if ($user_id !== $_SESSION['uid'] && !rbac_can((int) ($_SESSION['uid'] ?? 0), 'system_admin')) {
        http_response_code(403);
        echo json_encode(['error' => 'Access denied']);
        return;
    }

    // Get DataTable parameters
    $draw = $escaper->escapeHtml($_POST["draw"]);
    $start = $_POST["start"] ? (int)$_POST["start"] : 0;
    $length = $_POST["length"] ? (int)$_POST["length"] : 10;
    $orderColumn = isset($_POST["order"][0]["column"]) ? $_POST["order"][0]["column"] : "";
    $orderColumnName = isset($_POST["columns"][$orderColumn]["name"]) ? $_POST["columns"][$orderColumn]["name"] : null;
    $orderDir = !empty($_POST["order"][0]["dir"]) && strtolower($_POST["order"][0]["dir"]) === "asc"? "asc" : "desc";
    
    // Get column filters
    $column_filters = [];
    for ($i = 0; $i < count($_POST["columns"]); $i++) {
        if (isset($_POST["columns"][$i]) && $_POST["columns"][$i]["searchable"] == "true" && $_POST["columns"][$i]["search"]["value"] != "") {
            $column_filters[$_POST["columns"][$i]["name"]] = $_POST["columns"][$i]["search"]["value"];
        }
    }
    
    // Get risks for the specific user
    $risks = get_my_risks_for_review_cloned($user_id, $orderColumnName, $orderDir);
    
    // Apply additional filters if needed
    $filtered_risks = comprehensive_risk_filter_cloned($risks, $user_id);
    
    // Apply column filters
    foreach ($column_filters as $column => $value) {
        $filtered_risks = array_filter($filtered_risks, function($risk) use ($column, $value) {
            if (!isset($risk[$column])) return false;
            return stripos($risk[$column], $value) !== false;
        });
    }
    
    // Pagination
    $total_records = count($filtered_risks);
    $filtered_data = array_slice($filtered_risks, $start, $length);
    
    // Prepare response
    $response = [
        "draw" => intval($draw),
        "recordsTotal" => $total_records,
        "recordsFiltered" => $total_records,
        "data" => $filtered_data
    ];
    
    // Set content type
    header('Content-Type: application/json');
    echo json_encode($response);
}

/****************************
 * FUNCTION: GET MY RISK TREND *
 ****************************/
function get_my_risk_trend($user_id, $title = null, $labels = [], $datasets = []) {
    global $lang, $escaper;

    // Get the opened risks array by day for current user
    $opened_risks = get_my_opened_risks_array($user_id, "day");

    $open_dates = empty($opened_risks[0]) ? [] : $opened_risks[0];
    $open_counts = empty($opened_risks[1]) ? [] : $opened_risks[1];

    // Get the closed risks array by day for current user
    $closed_risks = get_my_closed_risks_array($user_id, "day");

    $close_dates = empty($closed_risks[0]) ? [] : $closed_risks[0];
    $close_counts = empty($closed_risks[1]) ? [] : $closed_risks[1];

    // The following variables need to be initialized as an error occurs when they aren't.
    $open_risks_dataset = [];
    $closed_risks_dataset = [];
    $trend_dataset = [];

    // If the opened risks array is not empty
    if (!empty($opened_risks[0])) {

        // Setting a minimum date so we don't display data that's older
        // but we still use open/close numbers from those dates
        $min_date = strtotime("1970-01-01");

        // Set the initial values
        $date = strtotime($open_dates[0]);
        $current_time = time();

        $opened_sum = 0;
        $closed_sum = 0;

        // if the original start date of the report would be before 2000-01-01 then ignore those and search for the first valid date
        // but keep track of the opened/closed risks before so the numbers are properly accounted for
        // even if those dates aren't displayed on the chart
        if ($date < $min_date) {

            foreach ($open_dates as $position => $open_date) {

                $date = strtotime($open_date);

                if ($date < $min_date) {
                    $opened_sum += $open_counts[$position];
                } else {
                    break;
                }
            }

            foreach ($close_dates as $position => $close_date) {
                
                if (strtotime($close_date) < $date) {
                    $closed_sum += $close_counts[$position];
                } else {
                    break;
                }
            }
        }

        // For each date from the start date until today
        while ($date <= $current_time) {

            // Add the date to the labels array
            $labels[] = date(get_default_date_format(), $date);

            // Search the open risks array
            $opened_search = array_search(date("Y-m-d", $date), $open_dates);

            // If the current date is in the opened array
            if ($opened_search !== false) {

                $count = $open_counts[$opened_search];
                $opened_sum += $count;

            }

            // Search the closed array for the value
            $closed_search = array_search(date("Y-m-d", $date), $close_dates);

            // If the current date is in the closed array
            if ($closed_search !== false) {

                $count = $close_counts[$closed_search];
                $closed_sum += $count;

            }

            // Create the data arrays
            $opened_risk_data[] = $opened_sum;
            $closed_risk_data[] = $closed_sum;
            $trend_data[] = $opened_sum - $closed_sum;

            // Increment the date one day
            $date = strtotime("+1 day", $date);

        }

        // Create the open risks dataset
        $open_risks_dataset = [
            "label" => "Opened Risks",
            "data" => $opened_risk_data,
            "fill" => "false",
            "borderColor" => "red",
            "borderWidth" => "1",
            "tension" => "0.1"
        ];

        // Create the closed risks dataset
        $closed_risks_dataset = [
            "label" => "Closed Risks",
            "data" => $closed_risk_data,
            "fill" => "false",
            "borderColor" => "blue",
            "borderWidth" => "1",
            "tension" => "0.1"
        ];

        // Create the trend dataset
        $trend_dataset = [
            "label" => "Trend",
            "data" => $trend_data,
            "fill" => "false",
            "borderColor" => "#000000",
            "borderWidth" => "1",
            "tension" => "0.1"
        ];

    }

    // Create an array of the combined datasets
    $datasets = [
        $open_risks_dataset,
        $closed_risks_dataset,
        $trend_dataset
    ];

    // Create the Chart.js line chart
    $element_id = "my_risk_trend_chart";
    $x_axis_title = $escaper->escapeHtml($lang['Date']);
    $y_axis_title = $escaper->escapeHtml($lang['Count']);
    create_chartjs_line_code($title, $element_id, $labels, $datasets, "", $x_axis_title, $y_axis_title);
}

/************************************
 * FUNCTION: GET MY OPENED RISKS ARRAY *
 ************************************/
function get_my_opened_risks_array($user_id, $timeframe) {
    // Open the database connection
    $db = db_open();

    // Query the database for user-specific opened risks
    $stmt = $db->prepare("
        SELECT 
            id, submission_date 
        FROM 
            risks 
        WHERE 
            (owner = :user_id OR submitted_by = :user_id)
        ORDER BY 
            submission_date;
    ");

    $stmt->bindParam(":user_id", $user_id, PDO::PARAM_INT);
    $stmt->execute();

    // Store the list in the array
    $array = $stmt->fetchAll();

    // Close the database connection
    db_close($db);

    // Set the defaults
    $counter = -1;
    $current_date = "";
    $open_date = array();
    $open_count = array();

    // For each row
    foreach ($array as $key=>$row) {

        // If the timeframe is by day
        if ($timeframe === "day") {

            // Set the date to the day
            $date = date("Y-m-d", strtotime($row['submission_date']));

        // Otherwise the timeframe is by month
        } else {

            // Set the date to the month
            $date = date("Y-m", strtotime($row['submission_date']));

        }

        // If the current date is not the same as the previous date
        if ($current_date != $date) {

            // Increment the counter
            $counter++;

            // Set the current date
            $current_date = $date;

            // Add the date to the array
            $open_date[] = $date;

            // Add the count to the array
            $open_count[] = 1;

        // Otherwise the current date is the same as the previous date
        } else {

            // Increment the count for the current date
            $open_count[$counter]++;

        }

    }

    // Return the array
    return array($open_date, $open_count);
}

/************************************
 * FUNCTION: GET MY CLOSED RISKS ARRAY *
 ************************************/
function get_my_closed_risks_array($user_id, $timeframe) {
    // Open the database connection
    $db = db_open();

    // Query the database for user-specific closed risks
    $stmt = $db->prepare("
        SELECT 
            id, last_update 
        FROM 
            risks 
        WHERE 
            (owner = :user_id OR submitted_by = :user_id)
            AND status = 'Closed'
        ORDER BY 
            last_update;
    ");

    $stmt->bindParam(":user_id", $user_id, PDO::PARAM_INT);
    $stmt->execute();

    // Store the list in the array
    $array = $stmt->fetchAll();

    // Close the database connection
    db_close($db);

    // Set the defaults
    $counter = -1;
    $current_date = "";
    $close_date = array();
    $close_count = array();

    // For each row
    foreach ($array as $key=>$row) {

        // If the timeframe is by day
        if ($timeframe === "day") {

            // Set the date to the day
            $date = date("Y-m-d", strtotime($row['last_update']));

        // Otherwise the timeframe is by month
        } else {

            // Set the date to the month
            $date = date("Y-m", strtotime($row['last_update']));

        }

        // If the current date is not the same as the previous date
        if ($current_date != $date) {

            // Increment the counter
            $counter++;

            // Set the current date
            $current_date = $date;

            // Add the date to the array
            $close_date[] = $date;

            // Add the count to the array
            $close_count[] = 1;

        // Otherwise the current date is the same as the previous date
        } else {

            // Increment the count for the current date
            $close_count[$counter]++;

        }

    }

    // Return the array
    return array($close_date, $close_count);
}

?>
