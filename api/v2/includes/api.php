<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

// Include required functions file
require_once(realpath(__DIR__ . '/../../../includes/functions.php'));
require_once(realpath(__DIR__ . '/../../../includes/api_rbac.php'));
require_once(realpath(__DIR__ . '/../../../includes/api_rbac_guards.php'));
require_once(realpath(__DIR__ . '/../../../includes/reporting_view_all_risks.php'));

/**
 * v2 root documentation redirect (optional route).
 */
function api_v2_documentation_redirect()
{
    api_rbac_require_any(['riskmanagement', 'access']);
    header('Location: /api/v2/documentation', true, 302);
    exit;
}

/********************************
 * FUNCTION: API V2 JSON RESULT *
 ********************************/
function api_v2_json_result($status_code, $status_message, $data)
{
    return json_response($status_code, $status_message, $data);
}

/********************************
 * FUNCTION: API V2 CHECK ADMIN *
 ********************************/
function api_v2_check_admin()
{
    if (!api_rbac_is_system_admin())
    {
        // The user is unauthorized
        $data = null;
        $status_code = 403;
        $status_message = "FORBIDDEN: The user does not have admin privileges.";

        // Return the result
        api_v2_json_result($status_code, $status_message, $data);

        // Do not process anything else
        exit;
    }
}

/*************************************
 * FUNCTION: API V2 CHECK PERMISSION *
 *************************************/
function api_v2_check_permission($permission)
{
    if (api_rbac_user_id() <= 0) {
        $data = null;
        api_v2_json_result(401, 'UNAUTHENTICATED: Authentication required.', $data);
        exit;
    }

    // RBAC-only (no session-bit fallback): same module keys as includes/api.php
    api_rbac_require($permission, 'FORBIDDEN: The user does not have the required permission to perform this action.');
}

/*************************************
 * FUNCTION: API V2 IS AUTHENTICATED *
 *************************************/
function api_v2_is_authenticated()
{
    // If the API Extra is activated
    if (api_extra())
    {
        // Required file
        $required_file = realpath(__DIR__ . '/../../../extras/api/includes/api.php');

        // If the file exists
        if (file_exists($required_file))
        {
            // Include the required file
            require_once($required_file);
        }
    }

    // If the API Extra is enabled and an X-API-KEY header is set
    if (api_extra() && authenticate_key() !== false)
    {
        // Return true
        return true;
    }
    // If we are not authenticated with a key but have an authenticated session
    else if (is_session_authenticated())
    {
        // Return true
        return true;
    }
    // If we are not authenticated with a key but have a system token
    else if (check_system_token())
    {
        // Return true
        return true;
    }
    else if(check_questionnaire_get_token()) {
        return false;
    }
    // Access was not authenticated
    else
    {
        unauthenticated_access();
    }
}


// The function to save the selections
function saveColumnSelectionSettingsAPI() {
    global $lang, $field_settings_views;

    api_v2_check_admin();

    $view = $_POST['display_settings_view'];
    if (!empty($view) && in_array($view, array_keys($field_settings_views))) {
        $settings = array_values(array_intersect(array_keys($_POST), display_settings_get_valid_field_keys($view)));
        
        display_settings_save_selection_single($view, $settings);
        
        set_alert(true, "good", $lang['SelectionSaveSuccessful']);
        
        // Not returning the alerts here because on success the page should be refreshed and we let the alerts render on the page load
        api_v2_json_result(200, null, null);
    }
    
    set_alert(true, "bad", $lang['SelectionSaveFailed']);
    api_v2_json_result(400, get_alert(true), null);
}

/**
 * Used for 'POST' API call '/ui/layout'
 */
function api_save_ui_layout() {
    global $lang, $ui_layout_config, $ui_layout_widget_config;

    $layout_name = $_POST['layout_name'];

    if (!empty($ui_layout_config[$layout_name]['required_permission'])) {
        api_rbac_require($ui_layout_config[$layout_name]['required_permission'], $lang['NoPermissionForThisAction']);
    }

    $layout = isset($_POST['layout']) ? $_POST['layout'] : '' ;
    $user_id = $_SESSION['uid'];

    if (!empty($layout)) {

        // Remove widget configuration that's not alowed on the layout (sanitizing widget name and type coming from client side)
        $layout = array_filter($layout, function($widget) use($ui_layout_config, $layout_name) {
            return in_array($widget['name'], $ui_layout_config[$layout_name]['available_widgets']);
        });

        if (!empty($layout)) {
            // Sanitizing data
            // Also adding back information that's not sent by the client(width(w) and height(h) information is not sent if it matches the minimum value)
            $layout = array_map(function($w) use($ui_layout_widget_config) {
                    $config = $ui_layout_widget_config[$w['name']];
                    $default = $config['defaults'];
                    return [
                        'name' => $w['name'],
                        'type' => $config['type'],
                        'x' => (int)$w['x'],
                        'y' => (int)$w['y'],
                        'w' => isset($w['w']) ? (int)$w['w'] : $default['minW'],
                        'h' => isset($w['h']) ? (int)$w['h'] : $default['minH'],
                        'minW' => $default['minW'],
                        'minH' => $default['minH'],
                        'layout' => $w['layout']
                    ];
                }
                , $layout
            );
        }
    }

    // Save the sanitized/empty layout data
    save_layout_for_user($user_id, $layout_name, json_encode($layout ?? ''));

    set_alert(true, "good", $lang['LayoutSaved']);
    api_v2_json_result(200, get_alert(true), null);
}

/**
 * Used for 'GET' API call '/ui/layout'
 */
function api_get_ui_layout() {
    global $lang, $ui_layout_config;

    $layout_name = $_GET['layout_name'];
    $type = $_GET['type'];

    if (!in_array($type, ['default', 'saved'], true)) {
        set_alert(true, "bad", $lang['NoPermissionForThisAction']);
        api_v2_json_result(400, get_alert(true), null);
    }

    if (!empty($ui_layout_config[$layout_name]['required_permission'])) {
        api_rbac_require($ui_layout_config[$layout_name]['required_permission'], $lang['NoPermissionForThisAction']);
    }

    // Get the requested layout
    switch ($type) {
        case 'saved':
            // Get the user's saved layout
            [$layout, $_, $_] = get_layout_for_user($layout_name);

            set_alert(true, "good", $lang['SavedLayoutRestored']);
            api_v2_json_result(200, get_alert(true), $layout);
        break;

        default:
            // Delete the user's custom layout as we're setting it to the default
            delete_layout_for_user($layout_name);

            set_alert(true, "good", $lang['DefaultLayoutRestored']);
            api_v2_json_result(200, get_alert(true), get_default_layout($layout_name));
        break;
    }
}

/**
 * Used for 'GET' API call '/ui/widget' 
 */
function api_get_ui_widget() {
    global $lang, $ui_layout_config, $ui_layout_widget_config;

    simplerisk_reload_language();

    $layout_name = $_GET['layout_name'];
    $widget_name = $_GET['widget_name'];

    if (empty($layout_name) || empty($widget_name) || !in_array($widget_name, $ui_layout_config[$layout_name]['available_widgets'])) {
        set_alert(true, "bad", $lang['InvalidWidgetName']);
        api_v2_json_result(400, get_alert(true), null);
    }

    // Check the user's permissions (RBAC-only; 403 via api_rbac_require)
    if (!empty($ui_layout_config[$layout_name]['required_permission'])) {
        api_rbac_require($ui_layout_config[$layout_name]['required_permission'], $lang['NoPermissionForThisAction']);
    }
    if (!empty($ui_layout_widget_config[$widget_name]['required_permission'])) {
        api_rbac_require($ui_layout_widget_config[$widget_name]['required_permission'], $lang['NoPermissionForThisAction']);
    }

    if ($layout_name == 'overview') {
        $widget_html = get_ui_widget_overview($widget_name);
    } else if ($layout_name == 'my_overview') {
        $widget_html = get_ui_widget_my_overview($widget_name);
    } else if ($layout_name == 'dashboard_open') {
        $widget_html = get_ui_widget_dashboard_open($widget_name);
    } else if ($layout_name == 'my_dashboard_open') {
        $widget_html = get_ui_widget_my_dashboard_open($widget_name);
    } else if ($layout_name == 'dashboard_view_all_risks') {
        $widget_html = get_ui_widget_dashboard_view_all_risks($widget_name);
    } else if ($layout_name == 'dashboard_close') {
        $widget_html = get_ui_widget_dashboard_close($widget_name);
    }
    
    api_v2_json_result(200, null, $widget_html);
}

/**
 * Used for 'GET' API call '/ui/default_layout'
 */
function api_update_default_status() {
    global $lang, $ui_layout_config;

    $layout_name = $_POST['layout_name'];

    if (!empty($ui_layout_config[$layout_name]['required_permission'])) {
        api_rbac_require($ui_layout_config[$layout_name]['required_permission'], $lang['NoPermissionForThisAction']);
    }

    $user_id = $_SESSION['uid'];
    $default_status = $_POST['default'];

    // Only do these checks if the user tries to set this layout as default(true)
    if ($default_status) {
        [$_, $is_custom, $_] = get_layout_for_user($layout_name, $user_id);

        // Can only save custom layouts as default
        if (!$is_custom) {
            set_alert(true, "bad", $lang['InvalidLayoutOnlyCustomAllowedAsDefault']);
            api_v2_json_result(400, get_alert(true), null);
        }
    }

    set_layout_default_status($user_id, $layout_name, $default_status);

    set_alert(true, "good", $lang['LayoutDefaultStatusUpdated']);
    api_v2_json_result(200, get_alert(true), null);
}

function set_dynamic_risk_report_chart_page(string $page): void
{
    if ($page === 'dynamic_risk_report.php' || $page === 'dynamic_my_risk_report.php') {
        $_GET['dynamic_risk_report_page'] = $page;
    }
}

function get_ui_widget_overview($widget_name) {

    global $lang;

    simplerisk_reload_language();
    set_dynamic_risk_report_chart_page('dynamic_risk_report.php');

    // false = no team filter (show all); [] only when client explicitly sends empty teams
    $teams = false;
    if (isset($_GET['teams'])) {
        $teams = array_filter(explode(',', $_GET['teams']), 'ctype_digit');
    }

    // It's setup this way so we can generate the widget's html on the server side
    // it means we're able to use the UI layout widget for every kind of content
    ob_start();

    switch ($widget_name) {
        case 'chart_open_vs_closed':
            open_closed_pie(js_string_escape($lang['OpenVsClosed']), null, $teams);
            break;
        case 'chart_mitigation_planned_vs_unplanned':
            open_mitigation_pie(js_string_escape($lang['MitigationPlannedVsUnplanned']), null, $teams);
            break;
        case 'chart_reviewed_vs_unreviewed':
            open_review_pie(js_string_escape($lang['ReviewedVsUnreviewed']), null, $teams);
            break;
        case 'chart_inherent_risk_level':
            open_risk_level_pie(
                js_string_escape($lang['InherentRisk']),
                'chart_inherent_risk_level_pie_overview',
                $teams,
                'inherent',
                null
            );
            break;
        case 'chart_current_risk_level':
            open_risk_level_pie(
                js_string_escape($lang['CurrentRisk']),
                'chart_current_risk_level_pie_overview',
                $teams,
                'current',
                null
            );
            break;
        case 'chart_target_risk_levels':
            target_risk_level_pie(js_string_escape($lang['TargetRiskLevels']), null, $teams);
            break;
        case 'chart_risk_lifecycle_distribution':
            risk_business_lifecycle_distribution_pie(
                js_string_escape($lang['RiskLifecycleDistribution'] ?? 'Risk Lifecycle Distribution'),
                $teams
            );
            break;
        case 'table_risks_by_month':
            risks_by_month_table();
            break;
    }

    $widget_html = ob_get_contents();
    ob_end_clean();

    return $widget_html;

}

function get_ui_widget_my_overview($widget_name) {

    global $lang;

    simplerisk_reload_language();

    $owner_id = isset($_SESSION['uid']) ? (int)$_SESSION['uid'] : 0;
    $scope_user_id = $owner_id;

    // false = no team filter (show all); [] only when client explicitly sends empty teams
    $teams = false;
    if (isset($_GET['teams'])) {
        $teams = array_filter(explode(',', $_GET['teams']), 'ctype_digit');
    }

    // Disable chart slice click navigation for "My Risks" overview widgets
    // (widget HTML is rendered via AJAX so query params set on the page URL are not available here).
    $_GET['disable_chart_slice_click'] = 1;
    set_dynamic_risk_report_chart_page('dynamic_my_risk_report.php');

    ob_start();

    switch ($widget_name) {
        case 'chart_open_vs_closed':
            open_closed_pie(js_string_escape($lang['OpenVsClosed']), null, $teams, $scope_user_id);
            break;
        case 'chart_mitigation_planned_vs_unplanned':
            open_mitigation_pie(js_string_escape($lang['MitigationPlannedVsUnplanned']), null, $teams, $scope_user_id);
            break;
        case 'chart_reviewed_vs_unreviewed':
            open_review_pie(js_string_escape($lang['ReviewedVsUnreviewed']), null, $teams, $scope_user_id);
            break;
        case 'chart_inherent_risk_level':
            open_risk_level_pie(
                js_string_escape($lang['InherentRisk']),
                'chart_inherent_risk_level_pie',
                $teams,
                'inherent',
                null,
                $scope_user_id
            );
            break;
        case 'chart_current_risk_level':
            open_risk_level_pie(
                js_string_escape($lang['CurrentRisk']),
                'chart_current_risk_level_pie',
                $teams,
                'current',
                null,
                $scope_user_id
            );
            break;
        case 'chart_target_risk_levels':
            target_risk_level_pie(js_string_escape($lang['TargetRiskLevels']), null, $teams, $scope_user_id);
            break;
        case 'chart_risk_lifecycle_distribution':
            risk_business_lifecycle_distribution_pie(
                js_string_escape($lang['RiskLifecycleDistribution'] ?? 'Risk Lifecycle Distribution'),
                $teams,
                $scope_user_id
            );
            break;
        case 'table_risks_by_month':
            risks_by_month_table(null, $scope_user_id);
            break;
    }

    $widget_html = ob_get_contents();
    ob_end_clean();

    return $widget_html;
}

function get_ui_widget_dashboard_open($widget_name) {

    global $lang;

    simplerisk_reload_language();
    
    $teamOptions = get_teams_by_login_user();
    array_unshift($teamOptions, array(
        'value' => "0",
        'name' => $lang['Unassigned'],
    ));

    $teams = [];
    // Get teams submitted by user
    if (isset($_GET['teams'])) {
        $teams = array_filter(explode(',', $_GET['teams']), 'ctype_digit');
    } elseif (is_array($teamOptions)) {
        foreach ($teamOptions as $teamOption) {
            $teams[] = (int)$teamOption['value'];
        }
    }

    $use_reporting_admin_scope = function_exists('rbac_can')
        && rbac_can((int)($_SESSION['uid'] ?? 0), 'reporting_admin_access');
    set_dynamic_risk_report_chart_page(
        $use_reporting_admin_scope ? 'dynamic_risk_report.php' : 'dynamic_my_risk_report.php'
    );
    $pie_loader = $use_reporting_admin_scope ? 'get_pie_array' : 'get_my_pie_array';

    // Get the risk pie array
    $pie_array = $pie_loader(null, $teams);

    // Get the risk location pie array
    $pie_location_array = $pie_loader("location", $teams);

    // Get the risk team pie array
    $pie_team_array = $pie_loader("team", $teams);

    // Get the risk technology pie array
    $pie_technology_array = $pie_loader("technology", $teams);

    // Get the risk regulation pie array
    $pie_regulation_array = $pie_loader("regulation", $teams);

    // It's setup this way so we can generate the widget's html on the server side
    // it means we're able to use the UI layout widget for every kind of content
    ob_start();

    switch ($widget_name) {
        case 'open_risk_level':
            $owner_id = $use_reporting_admin_scope ? null : (isset($_SESSION['uid']) ? (int)$_SESSION['uid'] : 0);
            open_risk_level_pie(js_string_escape($lang['RiskLevel']), "open_risk_level_pie", $teams, 'inherent', $owner_id); 
            break;
        case 'open_inherent_risk_level':
            $owner_id = $use_reporting_admin_scope ? null : (isset($_SESSION['uid']) ? (int)$_SESSION['uid'] : 0);
            open_risk_level_pie(
                js_string_escape($lang['InherentRisk']),
                'open_inherent_risk_level_pie',
                $teams,
                'inherent',
                $owner_id
            );
            break;
        case 'open_current_risk_level':
            $owner_id = $use_reporting_admin_scope ? null : (isset($_SESSION['uid']) ? (int)$_SESSION['uid'] : 0);
            open_risk_level_pie(
                js_string_escape($lang['CurrentRisk']),
                'open_current_risk_level_pie',
                $teams,
                'current',
                $owner_id
            );
            break;
        case 'open_target_risk_levels':
            $owner_id = $use_reporting_admin_scope ? null : (isset($_SESSION['uid']) ? (int)$_SESSION['uid'] : 0);
            target_risk_level_pie(js_string_escape($lang['TargetRiskLevels']), $owner_id, $teams);
            break;
        case 'open_status':
            open_risk_status_pie($pie_array, js_string_escape($lang['Status'])); 
            break;
        case 'open_site_location':
            open_risk_location_pie($pie_location_array, js_string_escape($lang['SiteLocation'])); 
            break;
        case 'open_risk_source':
            open_risk_source_pie($pie_array, js_string_escape($lang['RiskSource'])); 
            break;
        case 'open_category':
            open_risk_category_pie($pie_array, js_string_escape($lang['Category'])); 
            break;
        case 'open_regulation':
            open_risk_regulation_pie($pie_regulation_array, js_string_escape($lang['ControlRegulation']));
            break;
        case 'open_team':
            open_risk_team_pie($pie_team_array, js_string_escape($lang['Team'])); 
            break;
        case 'open_technology':
            open_risk_technology_pie($pie_technology_array, js_string_escape($lang['Technology'])); 
            break;
        case 'open_owner':
            open_risk_owner_pie($pie_array, js_string_escape($lang['Owner']));
            break;
        case 'open_risk_lifecycle_distribution':
            risk_business_lifecycle_distribution_pie(
                js_string_escape($lang['RiskLifecycleDistribution'] ?? 'Risk Lifecycle Distribution'),
                $teams
            );
            break;
    }

    $widget_html = ob_get_contents();
    ob_end_clean();
    
    return $widget_html;

}

function get_ui_widget_my_dashboard_open($widget_name) {

    global $lang;

    simplerisk_reload_language();

    $teamOptions = get_teams_by_login_user();
    array_unshift($teamOptions, array(
        'value' => "0",
        'name' => $lang['Unassigned'],
    ));

    $teams = [];
    if (isset($_GET['teams'])) {
        $teams = array_filter(explode(',', $_GET['teams']), 'ctype_digit');
    } elseif (is_array($teamOptions)) {
        foreach ($teamOptions as $teamOption) {
            $teams[] = (int)$teamOption['value'];
        }
    }

    $scope_user_id = isset($_SESSION['uid']) ? (int)$_SESSION['uid'] : 0;
    set_dynamic_risk_report_chart_page('dynamic_my_risk_report.php');

    $pie_array = get_my_pie_array(null, $teams);
    $pie_location_array = get_my_pie_array("location", $teams);
    $pie_team_array = get_my_pie_array("team", $teams);
    $pie_technology_array = get_my_pie_array("technology", $teams);

    ob_start();

    switch ($widget_name) {
        case 'open_risk_level':
            open_risk_level_pie(
                js_string_escape($lang['RiskLevel']),
                "open_risk_level_pie",
                $teams,
                'inherent',
                null,
                $scope_user_id
            );
            break;
        case 'open_status':
            open_risk_status_pie($pie_array, js_string_escape($lang['Status']));
            break;
        case 'open_site_location':
            open_risk_location_pie($pie_location_array, js_string_escape($lang['SiteLocation']));
            break;
        case 'open_risk_source':
            open_risk_source_pie($pie_array, js_string_escape($lang['RiskSource']));
            break;
        case 'open_category':
            open_risk_category_pie($pie_array, js_string_escape($lang['Category']));
            break;
        case 'open_team':
            open_risk_team_pie($pie_team_array, js_string_escape($lang['Team']));
            break;
        case 'open_technology':
            open_risk_technology_pie($pie_technology_array, js_string_escape($lang['Technology']));
            break;
        case 'open_owner':
            open_risk_owner_pie($pie_array, js_string_escape($lang['Owner']));
            break;
    }

    $widget_html = ob_get_contents();
    ob_end_clean();

    return $widget_html;

}

function get_ui_widget_dashboard_close($widget_name) {

    global $lang;

    simplerisk_reload_language();
    set_dynamic_risk_report_chart_page('dynamic_risk_report.php');
    
    $teamOptions = get_teams_by_login_user();
    array_unshift($teamOptions, array(
        'value' => "0",
        'name' => $lang['Unassigned'],
    ));

    $teams = [];
    // Get teams submitted by user
    if (isset($_GET['teams'])) {
        $teams = array_filter(explode(',', $_GET['teams']), 'ctype_digit');
    } elseif (is_array($teamOptions)) {
        foreach ($teamOptions as $teamOption) {
            $teams[] = (int)$teamOption['value'];
        }
    }

    // closed_risk_reason_pie queries directly; only team filter is used here.

    // It's setup this way so we can generate the widget's html on the server side
    // it means we're able to use UI layout widget for every kind of content
    ob_start();

    switch ($widget_name) {
        case 'close_reason':
            closed_risk_reason_pie(js_string_escape($lang['Reason']), $teams); 
            break;
    }

    $widget_html = ob_get_contents();
    ob_end_clean();
    
    return $widget_html;

}

function get_ui_widget_dashboard_view_all_risks($widget_name) {

    global $lang, $escaper;

    simplerisk_reload_language();

    // Get filter parameters from GET request (same as viewer table)
    $team_filter = isset($_GET['team']) ? intval($_GET['team']) : 0;
    $status_filter = isset($_GET['status']) ? $_GET['status'] : '';

    // Disable chart slice click navigation for view-all-risks widgets
    // (widget HTML is rendered via AJAX so query params set on the page URL are not available here).
    $_GET['disable_chart_slice_click'] = 1;

    ob_start();

    switch ($widget_name) {
        case 'open_risk_level':
            open_risk_level_pie_view_all_risks(js_string_escape($lang['RiskLevelall']), $team_filter, $status_filter);
            break;
        case 'open_status':
            open_risk_status_pie_view_all_risks(js_string_escape($lang['Status']), $team_filter, $status_filter);
            break;
        case 'open_team':
            open_team_pie_view_all_risks(js_string_escape($lang['Center']), $team_filter, $status_filter);
            break;
    }

    $widget_html = ob_get_contents();
    ob_end_clean();

    return $widget_html;

}
?>