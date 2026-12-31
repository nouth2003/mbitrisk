<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

// Include required functions file
require_once(realpath(__DIR__ . '/functions.php'));
require_once(realpath(__DIR__ . '/display.php'));
require_once(realpath(__DIR__ . '/services.php'));
require_once(realpath(__DIR__ . '/reporting.php'));
require_once(realpath(__DIR__ . '/assets.php'));
require_once(realpath(__DIR__ . '/compliance.php'));
require_once(realpath(__DIR__ . '/governance.php'));
require_once(realpath(__DIR__ . '/permissions.php'));
require_once(realpath(__DIR__ . '/api_rbac.php'));
require_once(realpath(__DIR__ . '/api_rbac_guards.php'));
require_once(realpath(__DIR__ . '/risk_scoring.php'));
require_once(realpath(__DIR__ . '/datefix.php'));
require_once(realpath(__DIR__ . '/extras.php'));
require_once(realpath(__DIR__ . '/cloned_functions.php'));
require_once(realpath(__DIR__ . '/../vendor/autoload.php'));
require_once(realpath(__DIR__ . '/audit_log.php'));
require_once(realpath(__DIR__ . '/anomaly_detector.php'));

// Include the language file
// Ignoring detections related to language files
// @phan-suppress-next-line SecurityCheck-PathTraversal
require_once(language_file(true));

// Include Laminas Escaper for HTML Output Encoding
$escaper = new simpleriskEscaper();

/******************************
 * FUNCTION: IS AUTHENTICATED *
 ******************************/
function is_authenticated()
{
    // If encryption level is 'user'
    if (api_extra())
    {
        // Require the API Extra
        require_once(realpath(__DIR__ . '/../extras/api/index.php'));
        if(!check_encryption_level()){
            echo uncomfortable_encryption_level();
            return false;
        }
    }
    
    // If we are authenticated with a key
    if (is_key_authenticated() != false)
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
    else if(check_questionnaire_get_token()) {
        return false;
    }
    // Access was not authenticated
    else
    {
	    unauthenticated_access();
    }
}

/*************************************************
 * FUNCTION: GET DATA FOR GOVERNANCE RISKS TABLE  *
 *************************************************/
function getGovernanceRisksDatatable()
{
    global $lang;
    global $escaper;

    api_guard_governance();

        $draw = $escaper->escapeHtml($_POST['draw']);
        $risk_status = isset($_POST['risk_status']) ? $_POST['risk_status'] : [];
        $risk_team = isset($_POST['risk_team']) ? $_POST['risk_team'] : [];
        $risk_owner = isset($_POST['risk_owner']) ? $_POST['risk_owner'] : [];
        $current_score_min = isset($_POST['current_score_min']) ? $_POST['current_score_min'] : "";
        $current_score_max = isset($_POST['current_score_max']) ? $_POST['current_score_max'] : "";
        $risks = get_governance_risks_by_filter($risk_status, $risk_team, $risk_owner, $current_score_min, $current_score_max);

        $db = db_open();
        $scope_filter = get_risk_scope_filter(api_rbac_user_id());
        $stmt = $db->prepare("SELECT COUNT(id) FROM risks WHERE " . $scope_filter);
        $stmt->execute();
        $recordsTotal = (int)$stmt->fetchColumn();
        db_close($db);

        $recordsFiltered = count($risks);
        $data = array();

        if (!function_exists('risk_calculation_prefetch_ssot_bulk')) {
            require_once realpath(__DIR__ . '/risk_calculation.php');
        }
        $ssot_bulk = risk_calculation_prefetch_ssot_bulk($risks);

        foreach ($risks as $key => $risk) {
            if ($_POST['length'] != -1) {
                if ($key < $_POST['start']) {
                    continue;
                }
                if ($key >= ($_POST['start'] + $_POST['length'])) {
                    break;
                }
            }

            $risk_id = (int)$risk['id'];
            $risk_number = convert_id($risk_id);

            $subject = isset($risk['subject']) ? try_decrypt($risk['subject']) : "";
            $status = isset($risk['status']) ? $risk['status'] : "";
            $team_names = isset($risk['team_names']) ? $risk['team_names'] : "";
            $owner_name = isset($risk['owner_name']) ? try_decrypt($risk['owner_name']) : "";
            $submission_date = isset($risk['submission_date']) ? format_date($risk['submission_date'], "") : "";

            $ssot_scores = risk_calculation_datatable_score_values($risk, $ssot_bulk);
            $inherent_risk = $ssot_scores['inherent'] ?? ($risk['calculated_risk'] ?? null);
            $current_risk = $ssot_scores['current'];
            $target_risk = $ssot_scores['target'];

            if (function_exists('risk_calculation_maybe_log_consistency')) {
                risk_calculation_maybe_log_consistency($risk, $ssot_scores, 'api.datatable', true);
            }

            $risk_row = $risk;
            $risk_row['residual_risk_new'] = $target_risk;
            $risk_row['target_risk'] = $target_risk;

            $inherent_html = render_risk_score_badge_html($inherent_risk, get_risk_color_for_scoring($risk_row, 'inherent'));
            $current_html = render_risk_score_badge_html($current_risk, get_risk_color_for_scoring($risk_row, 'current'));
            $target_html = render_risk_score_badge_html($target_risk, get_risk_color_for_scoring($risk_row, 'residual'));

            $id_html = render_risk_link($risk_number, $risk, '', '', false, false);

            $data[] = [
                $id_html,
                $escaper->escapeHtml($subject),
                $escaper->escapeHtml($status),
                $escaper->escapeHtml($team_names),
                $escaper->escapeHtml($owner_name),
                $inherent_html,
                $current_html,
                $target_html,
                $escaper->escapeHtml($submission_date),
            ];
        }

        $result = array(
            'draw' => $draw,
            'data' => $data,
            'recordsTotal' => $recordsTotal,
            'recordsFiltered' => $recordsFiltered,
        );
        echo json_encode($result);
        exit;
}

/**************************************
 * FUNCTION: IS SESSION AUTHENTICATED *
 **************************************/
function is_session_authenticated()
{
    if (!isset($_SESSION))
    {
        // Session handler is database
        if (USE_DATABASE_FOR_SESSIONS == "true")
        {
            session_set_save_handler('sess_open', 'sess_close', 'sess_read', 'sess_write', 'sess_destroy', 'sess_gc');
        }

        // Start the session
        $parameters = [
            "lifetime" => 0,
            "path" => "/",
            "domain" => "",
            "secure" => isset($_SERVER["HTTPS"]),
            "httponly" => true,
            "samesite" => "Strict",
        ];
        session_set_cookie_params($parameters);

        session_name('SimpleRisk');
        session_start();
    }

    // Check for session timeout or renegotiation
    session_check();

    // If the session is authenticated
    if (isset($_SESSION["access"]) && ($_SESSION["access"] == "1" || $_SESSION["access"] == "granted"))
    {
	    // Load CSRF Magic
	    csrf_init();

	    // Return true
	    return true;
    }
    else return false;

    /*
    // If the session is not authenticated
    if (!isset($_SESSION["access"]) || ($_SESSION["access"] != "1" && $_SESSION["access"] != "granted"))
    {
        return false;
    }
    else 
    {
        // If internal request on browser, check csrf token
        if(!isset($_GET['key']))
        {
            // Load CSRF Magic
            csrf_init();
        }
        else
        {
            if (api_extra())
            {
                require_once(realpath(__DIR__ . '/../extras/api/index.php'));
                
                if(!is_valid_key_by_uid($_GET['key'], $_SESSION['uid']))
                {
                    // Load CSRF Magic
                    csrf_init();
                }
            }
            else
            {
                // Load CSRF Magic
                csrf_init();
            }
        }

        return true;
    }
     */
}

/**********************************
 * FUNCTION: IS KEY AUTHENTICATED *
 **********************************/
function is_key_authenticated()
{
    // Check if the API Extra is enabled
    if (api_extra())
    {
        // Require the API Extra
        require_once(realpath(__DIR__ . '/../extras/api/index.php'));

        // Return whether the key is authenticated or not
        return authenticate_key();
    }
    // Otherwise return false
    else return false;
}

/************************************
 * FUNCTION: UNAUTHENTICATED ACCESS *
 ************************************/
function uncomfortable_encryption_level()
{
    global $lang, $escaper;
    // Return a JSON response
    json_response(401, $escaper->escapeHtml($lang['APIInCompatibleWithEncryptionLevel']), NULL);
}

/************************************
 * FUNCTION: UNAUTHENTICATED ACCESS *
 ************************************/
function unauthenticated_access()
{
    global $lang, $escaper;
    // Return a JSON response
    json_response(401, $escaper->escapeHtml($lang['UnauthenticatedAccessInAPI']), NULL);
}

/*********************************
 * FUNCTION: UNAUTHORIZED ACCESS *
 *********************************/
function unauthorized_access() {

    // Return a JSON response
    json_response(401, $escaper->escapeHtml($lang['UnauthorizedAccessInAPI']), NULL);

}

/****************************
 * FUNCTION: SHOW ENDPOINTS *
 ****************************/
function show_endpoints()
{
    api_guard_authenticated();
    api_rbac_require_any(['riskmanagement', 'access']);

  // Show the main menu
  echo '<ul>
          <li><a href="">/</a> -> (home)</li>
          <li><a href="mock.php?option=get_version">/version</a> -> (print the version of the api)</li>
          <li><a href="mock.php?option=get_whoami">/whoami</a> -> (shows the currently authenticated user)</li>
        </ul>';

  // Show the management menu
  show_management();

  // Show the admin menu
  show_admin();

  // Show the reports menu
  show_reports();
  
  // Show audit log
  show_audit_log();
}

/*****************************
 * FUNCTION: SHOW MANAGEMENT *
 *****************************/
function show_management()
{
    api_rbac_require('riskmanagement');

  echo '<ul>
          <li><a href="mock.php?option=get_risk_view">/management/risk/view </a> -> (view a risk)</li>
          <li><a href="mock.php?option=add_risk">/management/risk/add</a> -> (add a risk)</li>
          <li><a href="mock.php?option=update_risk">/management/risk/update</a> -> (update a risk)</li>

          <li><a href="mock.php?option=get_mitigation_view">/management/mitigation/view </a> -> (view a mitigation)</li>
          <li><a href="mock.php?option=save_mitigation">/management/mitigation/add</a> -> (add a mitigation)</li>

          <li><a href="mock.php?option=get_review_view">/management/review/view </a> -> (view a review)</li>
          <li><a href="mock.php?option=save_review">/management/review/add</a> -> (add a review)</li>
          <li><a href="mock.php?option=get_scoring_history">/management/risk/scoring_history</a> -> (view scoring history)</li>
          <li><a href="mock.php?option=get_risk_levels">/risk_levels</a> -> (get risk levels)</li>
        </ul>';
}

/************************
 * FUNCTION: SHOW ADMIN *
 ************************/
function show_admin()
{
    api_guard_system_admin();

  echo '<ul>
          <li><a href="admin/users/all">/admin/users/all</a> -> (shows all users)</li>
          <li><a href="admin/users/enabled">/admin/users/enabled</a> -> (shows enabled users)</li>
          <li><a href="admin/users/disabled">/admin/users/disabled</a> -> (shows disabled users)</li>
          <li><a href="admin/tables/fullData">/admin/tables/fullData</a> -> (shows unfiltered table data)</li>
        </ul>';
}

/******************************
 * FUNCTION: REPORTS API LIST *
 ******************************/
function show_reports()
{
    api_guard_my_risk_views();

  echo '<ul>
          <li><a href="reports/dynamic">/reports/dynamic</a> -> (shows dynamic risk report)</li>
        </ul>';
}

/********************************
 * FUNCTION: AUDIT LOG API LIST *
 ********************************/
function show_audit_log()
{
    api_rbac_require('compliance');

  echo '<ul>
          <li><a href="mock.php?option=get_audit_logs">/audit_logs</a> -> (return audit logs)</li>
        </ul>';
}

/*************************
 * FUNCTION: API VERSION *
 *************************/
function api_version()
{
  return '1.1';
}

/********************
 * FUNCTION: WHOAMI *
 ********************/
function whoami()
{
    api_rbac_require('access');

    // Get the username and uid
    $user = $_SESSION['user'];
    $uid = $_SESSION['uid'];

    // Create the data array
    $data = array("username" => $user, "uid" => $uid);

    // Return a JSON response
    json_response(200, "whoami", $data);
}

/**
 * POST /api/risk/simulate_v2
 *
 * Read-only simulation for V2 SSOT scoring engine:
 * - always recompute (no cache read)
 * - never persist (no DB writes)
 * - returns risk_score_payload-compatible payload for Explain UI
 *
 * Body: { risk_id: int, mode?: "current"|"target", overrides?: {...} }
 */
function api_risk_simulate_v2()
{
    global $lang, $escaper;

    $body = json_decode(file_get_contents('php://input') ?: '{}', true);
    if (!is_array($body)) {
        $body = [];
    }

    $risk_id = (int) ($body['risk_id'] ?? (int) get_param('POST', 'risk_id', 0));
    if ($risk_id <= 0) {
        return json_response(400, $escaper->escapeHtml($lang['YouNeedToSpecifyAnIdParameter'] ?? 'risk_id required'), []);
    }

    // Permission + scope (also enforces authentication).
    api_guard_risk_view($risk_id);

    $mode = (string) ($body['mode'] ?? (string) get_param('POST', 'mode', 'both'));
    if ($mode !== 'current' && $mode !== 'target' && $mode !== 'both' && $mode !== '') {
        return json_response(400, 'Invalid mode (expected current|target).', []);
    }

    $trace_level = (string) ($body['trace_level'] ?? (string) get_param('POST', 'trace_level', 'full'));
    if ($trace_level !== 'minimal' && $trace_level !== 'full' && $trace_level !== '') {
        return json_response(400, 'Invalid trace_level (expected minimal|full).', []);
    }

    $overrides = (array) ($body['overrides'] ?? []);
    if ($overrides === []) {
        $raw = (string) get_param('POST', 'overrides', '');
        if ($raw !== '') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                $overrides = $decoded;
            }
        }
    }

    require_once(realpath(__DIR__ . '/ce_risk_scoring_v2.php'));

    $internal = get_internal_risk_id($risk_id);
    if ((int) $internal <= 0) {
        return json_response(404, 'Risk ID not found.', []);
    }

    $row = v2_load_scoring_inputs((int) $internal);
    if ($row === false || !is_array($row)) {
        return json_response(400, 'Unable to load V2 scoring inputs.', []);
    }
    $controls = v2_load_controls((int) $internal);

    try {
        $applied = v2_simulation_apply_overrides((array) $row, (array) $controls, $overrides, (int) $risk_id);
    } catch (InvalidArgumentException $e) {
        return json_response(400, 'Invalid overrides: ' . $e->getMessage(), []);
    }

    $row = (array) ($applied['row'] ?? $row);
    $controls = (array) ($applied['controls'] ?? $controls);
    $warnings = (array) ($applied['warnings'] ?? []);

    // Build exact SSOT V2 payload (no persist, no cache).
    $payload = v2_build_scores_package((int) $internal, (int) $risk_id, $row, $controls);

    // Required simulation meta.
    if (!isset($payload['meta']) || !is_array($payload['meta'])) {
        $payload['meta'] = [];
    }
    $payload['meta']['simulation'] = true;
    $payload['meta']['from_cache'] = false;
    $payload['meta']['mode'] = $mode === '' ? 'both' : $mode;
    $payload['meta']['trace_level'] = $trace_level === '' ? 'full' : $trace_level;
    $payload['meta']['warnings'] = $warnings;

    // Optional: include normalized controls snapshot used for scoring (enables per-control sensitivity UI).
    if (($trace_level === '' || $trace_level === 'full') && is_array($controls)) {
        $payload['meta']['controls_used'] = [
            'current' => is_array($controls['current'] ?? null) ? array_values($controls['current']) : [],
            'planned' => is_array($controls['planned'] ?? null) ? array_values($controls['planned']) : [],
        ];
    }

    // Optional: simulated input fingerprint for client-side memoization.
    if (function_exists('v2_build_input_fingerprint')) {
        $payload['meta']['simulated_input_hash'] = v2_build_input_fingerprint($payload);
    }

    // Ensure Explain UI cache badge doesn't light up.
    if (!isset($payload['policy']) || !is_array($payload['policy'])) {
        $payload['policy'] = [];
    }
    $payload['policy']['from_cache'] = false;

    return json_response(200, get_alert(true), ['success' => true, 'data' => $payload]);
}

/***********************
 * FUNCTION: ALL USERS *
 ***********************/
function allusers()
{
    api_guard_system_admin();

    // Get the list of users ordered by name
    $users = get_table_ordered_by_name("user");

        // Initialize the data array
        $data = array();

    // For each item in the users array
    foreach ($users as $user)
    {
	       // Get the user id for the user
        $uid = $user['value'];

        // Get the teams for this user
        $teams = get_user_teams($uid);

        // For each team
        foreach ($teams as $key => $value)
        {
            // Convert the number to a name
            $teams[$key] = get_name_by_value('team', $value);
        }

        // Get the user permissions
        $permissions = get_permissions_of_user($uid);

        // Get the role ID
        $role_id = $user['role_id'];

        // Get the role
        $role = get_role($role_id);
        $role_name = ($role) ? $role['name'] : "";


        // Create the new data array
        $data[] = array("uid" => $user['value'], "type" => $user['type'], "username" => $user['username'], "email" => $user['email'], "last_login" => $user['last_login'], "teams" => $teams, "role" => $role_name, "responsibilities" => $permissions);
    }

    // Return a JSON response
    json_response(200, "allusers", $data);
}

/***************************
 * FUNCTION: ENABLED USERS *
 ***************************/
function enabledusers()
{
    api_guard_system_admin();

    // Get the list of enabled users ordered by name
    $users = get_custom_table("enabled_users");

            // Initialize the data array
            $data = array();

    // For each item in the users array
    foreach ($users as $user)
    {
        // Get the user id for the user
        $uid = $user['value'];

        // Get the teams for this user
        $teams = get_user_teams($uid);

        // For each team
        foreach ($teams as $key => $value)
        {
                // Convert the number to a name
                $teams[$key] = get_name_by_value('team', $value);
        }

        // Get the user permissions
        $permissions = get_permissions_of_user($uid);

        // Get the role ID
        $role_id = $user['role_id'];

        // Get the role
        $role = get_role($role_id);
        $role_name = ($role) ? $role['name'] : "";

        // Create the new data array
        $data[] = array("uid" => $user['value'], "type" => $user['type'], "username" => $user['username'], "email" => $user['email'], "last_login" => $user['last_login'], "teams" => $teams, "role" => $role_name, "responsibilities" => $permissions);
    }

    // Return a JSON response
    json_response(200, "enabledusers", $data);
}

/****************************
 * FUNCTION: DISABLED USERS *
 ****************************/
function disabledusers()
{
    api_guard_system_admin();

    // Get the list of disabled users ordered by name
    $users = get_custom_table("disabled_users");

    // Initialize the data array
    $data = array();

    // For each item in the users array
    foreach ($users as $user)
    {
        // Get the user id for the user
        $uid = $user['value'];

        // Get the teams for this user
        $teams = get_user_teams($uid);

        // For each team
        foreach ($teams as $key => $value)
        {
                // Convert the number to a name
                $teams[$key] = get_name_by_value('team', $value);
        }

        // Get the user permissions
        $permissions = get_permissions_of_user($uid);

        // Get the role ID
        $role_id = $user['role_id'];

        // Get the role
        $role = get_role($role_id);
        $role_name = ($role) ? $role['name'] : "";

        // Create the new data array
        $data[] = array("uid" => $user['value'], "type" => $user['type'], "username" => $user['username'], "email" => $user['email'], "last_login" => $user['last_login'], "teams" => $teams, "role" => $role_name, "responsibilities" => $permissions);
    }

    // Return a JSON response
    json_response(200, "disabledusers", $data);
}

/*******************************************
 * FUNCTION: REPORTS - DYNAMIC RISK        *
 * This function is called through the API *
 *******************************************/
function dynamicrisk()
{
    global $escaper;

    api_guard_my_risk_views();

    // If the status, sort, and group are not sent
    if (!isset($_GET['status']) || !isset($_GET['sort']) || !isset($_GET['group']))
    {
        // Return a JSON response
        json_response(400, "You need to specify a status, sort, and group parameter.", NULL);
    }
    else
    {
        // Get the status, sort, and group
        $status = $_GET['status'];
        $sort = $_GET['sort'];
        $group = $_GET['group'];
        

        $start = (isset($_GET['start']) && $_GET['start']) ? $_GET['start'] : 0;
        $length = (isset($_GET['length']) && $_GET['length']) ? $_GET['length'] : 10;
        $rowCount = "";

        // Get column filters
        $column_filters = isset($_GET['column_filters']) ? $_GET['column_filters'] : [];

        $review_levels = get_review_levels();

        // Query the risks
        $data = risks_query($status, $sort, $group, $column_filters, $rowCount, $start, $length);
        $rows = array();
        foreach($data as $risk){
            $row = array(
                "id"                    => $escaper->escapeHtml(risk_get_display_id((int) $risk['id'])),
                "status"                => $escaper->escapeHtml($risk['status']),
                "subject"               => $escaper->escapeHtml($risk['subject']),
                "reference_id"          => $escaper->escapeHtml($risk['reference_id']),
                "regulation"            => $escaper->escapeHtml($risk['regulation']),
                "control_number"        => $escaper->escapeHtml($risk['control_number']),
                "location"              => $escaper->escapeHtml($risk['location']),
                "source"                => $escaper->escapeHtml($risk['source']),
                "category"              => $escaper->escapeHtml($risk['category']),
                "team"                  => $escaper->escapeHtml($risk['team']),
                "technology"            => $escaper->escapeHtml($risk['technology']),
                "owner"                 => $escaper->escapeHtml($risk['owner']),
                "submitted_by"          => $escaper->escapeHtml($risk['submitted_by']),
                "scoring_method"        => $escaper->escapeHtml($risk['scoring_method']),
                "calculated_risk"       => $escaper->escapeHtml($risk['calculated_risk']),
                "residual_risk"         => $escaper->escapeHtml($risk['residual_risk']),
                "color"                 => get_risk_color_for_scoring($risk, 'inherent'),
                "residual_color"        => get_risk_color_for_scoring($risk, 'residual'),
                "submission_date"       => $escaper->escapeHtml(date(get_default_datetime_format("H:i"), strtotime($risk['submission_date']))),
                "review_date"           => $escaper->escapeHtml($risk['review_date']),
                "project"               => $escaper->escapeHtml($risk['project']),
                "project_status"        => $escaper->escapeHtml($risk['project_status']),
                "mitigation_planned"    => getTextBetweenTags(planned_mitigation($risk['id'], $risk['mitigation_id']), "a") , // mitigation plan
                "management_review"     => getTextBetweenTags(management_review($risk['id'], $risk['mgmt_review'], $risk['next_review_date']), "a"), // management review
                "days_open"             => $escaper->escapeHtml($risk['days_open']),
                "next_review_date"      => $risk['next_review_date'],
                "next_step"             => $escaper->escapeHtml($risk['next_step']),
                "affected_assets"       => $risk['affected_assets'],
                "risk_assessment"       => $escaper->escapeHtml($risk['risk_assessment']),
                "additional_notes"      => $escaper->escapeHtml($risk['additional_notes']),
                "current_solution"      => $escaper->escapeHtml($risk['current_solution']),
                "security_recommendations" => $escaper->escapeHtml($risk['security_recommendations']),
                "security_requirements" => $escaper->escapeHtml($risk['security_requirements']),
                "planning_strategy"     => $escaper->escapeHtml($risk['planning_strategy']),
                "planning_date"         => $escaper->escapeHtml($risk['planning_date']),
                "mitigation_effort"     => $escaper->escapeHtml($risk['mitigation_effort']),
                "mitigation_cost"       => $escaper->escapeHtml($risk['mitigation_cost']),
                "mitigation_owner"      => $escaper->escapeHtml($risk['mitigation_owner']),
                "mitigation_team"       => $escaper->escapeHtml($risk['mitigation_team']),
                "mitigation_accepted"   => $escaper->escapeHtml($risk['mitigation_accepted']),
                "closure_date"          => $escaper->escapeHtml($risk['closure_date']),
                "mitigation_date"       => $escaper->escapeHtml($risk['mitigation_date']),
                "mitigation_control_names" => $escaper->escapeHtml($risk['mitigation_control_names']),
                "risk_tags"             => $escaper->escapeHtml($risk['risk_tags']),
            );
            $rows[] = $row;
        }

        // Return a JSON response
        json_response(200, "dynamicrisk", $rows);
    }
}

/************************************
 * FUNCTION: MANAGEMENT - VIEW RISK *
 ************************************/
function viewrisk() {
    global $lang, $escaper;

    // If the id is not sent
    if (!isset($_GET['id']))
    {
        set_alert(true, "bad", $escaper->escapeHtml($lang['YouNeedToSpecifyAnIdParameter']));

        // Return a JSON response
        json_response(400, get_alert(true), NULL);
    }
    else
    {
        // Get the id
        $id = (int)$_GET['id'];

        api_guard_risk_view($id);

        // Query the risk
        $risk = get_risk_by_id($id);

        // If the risk was found use the values for the risk
        if (count($risk) != 0)
        {
            $status = $risk[0]['status'];
            $subject = try_decrypt($risk[0]['subject']);
            $reference_id = $risk[0]['reference_id'];
            $regulation = get_name_by_value("frameworks", $risk[0]['regulation']);
            $control_number = $risk[0]['control_number'];
            $location = $risk[0]['location_names'];
            $source = get_name_by_value("source", $risk[0]['source']);
            $category = get_name_by_value("category", $risk[0]['category']);
            $team = $risk[0]['team_names'];
            $technology = $risk[0]['technology_names'];
            $additional_stakeholders = $risk[0]['additional_stakeholder_names'];
            $owner = get_name_by_value("user", $risk[0]['owner']);
            $assessment = try_decrypt($risk[0]['assessment']);
            $notes = try_decrypt($risk[0]['notes']);
            $assets = array_map(function($item) { return array('name'=>$item['name'], 'type'=>$item['class']); }, get_assets_and_asset_groups_of_type($id, 'risk', true));
            $tags = $risk[0]['risk_tags'];
            $submission_date = $risk[0]['submission_date'];
            $mitigation_id = $risk[0]['mitigation_id'];
            $mgmt_review = $risk[0]['mgmt_review'];
            $calculated_risk = $risk[0]['calculated_risk'];
            $next_review = $risk[0]['next_review'];
            $color = get_risk_color_for_scoring($risk[0], 'inherent');
            $scoring_method = get_scoring_method_name($risk[0]['scoring_method']);
            $CLASSIC_likelihood = get_name_by_value("likelihood", $risk[0]['CLASSIC_likelihood']);
            $CLASSIC_impact = get_name_by_value("impact", $risk[0]['CLASSIC_impact']);
            $CVSS_AccessVector = $risk[0]['CVSS_AccessVector'];
            $CVSS_AccessComplexity = $risk[0]['CVSS_AccessComplexity'];
            $CVSS_Authentication = $risk[0]['CVSS_Authentication'];
            $CVSS_ConfImpact = $risk[0]['CVSS_ConfImpact'];
            $CVSS_IntegImpact = $risk[0]['CVSS_IntegImpact'];
            $CVSS_AvailImpact = $risk[0]['CVSS_AvailImpact'];
            $CVSS_Exploitability = $risk[0]['CVSS_Exploitability'];
            $CVSS_RemediationLevel = $risk[0]['CVSS_RemediationLevel'];
            $CVSS_ReportConfidence = $risk[0]['CVSS_ReportConfidence'];
            $CVSS_CollateralDamagePotential = $risk[0]['CVSS_CollateralDamagePotential'];
            $CVSS_TargetDistribution = $risk[0]['CVSS_TargetDistribution'];
            $CVSS_ConfidentialityRequirement = $risk[0]['CVSS_ConfidentialityRequirement'];
            $CVSS_IntegrityRequirement = $risk[0]['CVSS_IntegrityRequirement'];
            $CVSS_AvailabilityRequirement = $risk[0]['CVSS_AvailabilityRequirement'];
            $DREAD_DamagePotential = $risk[0]['DREAD_DamagePotential'];
            $DREAD_Reproducibility = $risk[0]['DREAD_Reproducibility'];
            $DREAD_Exploitability = $risk[0]['DREAD_Exploitability'];
            $DREAD_AffectedUsers = $risk[0]['DREAD_AffectedUsers'];
            $DREAD_Discoverability = $risk[0]['DREAD_Discoverability'];
            $OWASP_SkillLevel = $risk[0]['OWASP_SkillLevel'];
            $OWASP_Motive = $risk[0]['OWASP_Motive'];
            $OWASP_Opportunity = $risk[0]['OWASP_Opportunity'];
            $OWASP_Size = $risk[0]['OWASP_Size'];
            $OWASP_EaseOfDiscovery = $risk[0]['OWASP_EaseOfDiscovery'];
            $OWASP_EaseOfExploit = $risk[0]['OWASP_EaseOfExploit'];
            $OWASP_Awareness = $risk[0]['OWASP_Awareness'];
            $OWASP_IntrusionDetection = $risk[0]['OWASP_IntrusionDetection'];
            $OWASP_LossOfConfidentiality = $risk[0]['OWASP_LossOfConfidentiality'];
            $OWASP_LossOfIntegrity = $risk[0]['OWASP_LossOfIntegrity'];
            $OWASP_LossOfAvailability = $risk[0]['OWASP_LossOfAvailability'];
            $OWASP_LossOfAccountability = $risk[0]['OWASP_LossOfAccountability'];
            $OWASP_FinancialDamage = $risk[0]['OWASP_FinancialDamage'];
            $OWASP_ReputationDamage = $risk[0]['OWASP_ReputationDamage'];
            $OWASP_NonCompliance = $risk[0]['OWASP_NonCompliance'];
            $OWASP_PrivacyViolation = $risk[0]['OWASP_PrivacyViolation'];
            $custom = $risk[0]['Custom'];
            $ContributingLikelihood = $risk[0]['Contributing_Likelihood'];
            $contributing_risks_impacts = $risk[0]['Contributing_Risks_Impacts'];
            if($contributing_risks_impacts){
                $ContributingImpacts = get_contributing_impacts_by_subjectimpact_values($contributing_risks_impacts);
            }else{
                $ContributingImpacts = [];
            }

            // Get closures
            $closures = get_close_by_id($id);
            if($closures)
                $closure_date = $closures[0]['closure_date'];
            else
                $closure_date = "";

            $risk = array(
                "id" => $id,
                "status" => $status,
                "subject" => $subject,
                "reference_id" => $reference_id,
                "regulation" => $regulation,
                "control_number" => $control_number,
                "location" => $location, "source" => $source,
                "category" => $category, 
                "team" => $team,
                "technology" => $technology,
                "additional_stakeholders" => $additional_stakeholders,
                "owner" => $owner,
                "assessment" => $assessment,
                "notes" => $notes,
                "affected_assets" => $assets,
                "submission_date" => $submission_date,
                "mitigation_id" => $mitigation_id,
                "mgmt_review" => $mgmt_review,
                "calculated_risk" => $calculated_risk,
                "next_review" => $next_review,
                "color" => $color,
                "scoring_method" => $scoring_method,
                "calculated_risk" => $calculated_risk,
                "tags" => $tags,
                "CLASSIC_likelihood" => $CLASSIC_likelihood,
                "CLASSIC_impact" => $CLASSIC_impact,
                "CVSS_AccessVector" => $CVSS_AccessVector,
                "CVSS_AccessComplexity" => $CVSS_AccessComplexity,
                "CVSS_Authentication" => $CVSS_Authentication,
                "CVSS_ConfImpact" => $CVSS_ConfImpact,
                "CVSS_IntegImpact" => $CVSS_IntegImpact,
                "CVSS_AvailImpact" => $CVSS_AvailImpact,
                "CVSS_Exploitability" => $CVSS_Exploitability,
                "CVSS_RemediationLevel" => $CVSS_RemediationLevel,
                "CVSS_ReportConfidence" => $CVSS_ReportConfidence,
                "CVSS_CollateralDamagePotential" => $CVSS_CollateralDamagePotential,
                "CVSS_TargetDistribution" => $CVSS_TargetDistribution,
                "CVSS_ConfidentialityRequirement" => $CVSS_ConfidentialityRequirement,
                "CVSS_IntegrityRequirement" => $CVSS_IntegrityRequirement,
                "CVSS_AvailabilityRequirement" => $CVSS_AvailabilityRequirement,
                "DREAD_DamagePotential" => $DREAD_DamagePotential,
                "DREAD_Reproducibility" => $DREAD_Reproducibility,
                "DREAD_Exploitability" => $DREAD_Exploitability,
                "DREAD_AffectedUsers" => $DREAD_AffectedUsers,
                "DREAD_Discoverability" => $DREAD_Discoverability,
                "OWASP_SkillLevel" => $OWASP_SkillLevel,
                "OWASP_Motive" => $OWASP_Motive,
                "OWASP_Opportunity" => $OWASP_Opportunity,
                "OWASP_Size" => $OWASP_Size,
                "OWASP_EaseOfDiscovery" => $OWASP_EaseOfDiscovery,
                "OWASP_EaseOfExploit" => $OWASP_EaseOfExploit,
                "OWASP_Awareness" => $OWASP_Awareness,
                "OWASP_IntrusionDetection" => $OWASP_IntrusionDetection,
                "OWASP_LossOfConfidentiality" => $OWASP_LossOfConfidentiality,
                "OWASP_LossOfIntegrity" => $OWASP_LossOfIntegrity,
                "OWASP_LossOfAvailability" => $OWASP_LossOfAvailability,
                "OWASP_LossOfAccountability" => $OWASP_LossOfAccountability,
                "OWASP_FinancialDamage" => $OWASP_FinancialDamage,
                "OWASP_ReputationDamage" => $OWASP_ReputationDamage,
                "OWASP_NonCompliance" => $OWASP_NonCompliance,
                "OWASP_PrivacyViolation" => $OWASP_PrivacyViolation,
                "Custom" => $custom,
                "ContributingLikelihood" => $ContributingLikelihood,
                "ContributingImpacts" => $ContributingImpacts,
                "closure_date" => $closure_date
            );

            // If customization extra is enabled
            if(customization_extra())
            {
                // Include the extra
                require_once(realpath(__DIR__ . '/../extras/customization/index.php'));

                // Save custom fields
                $risk["custom_values"] = getCustomFieldValuesByRiskId($id, 1);
            }

            $data[] = $risk;

            // Return a JSON response
            json_response(200, "viewrisk", $data);
        }
        else
        {
            // Return a JSON response
            json_response(404, "Risk ID not found.", NULL);
        }
    }
}

/********************************************
 * FUNCTION: MANAGEMENT - VIEW RISK BY CODE *
 ********************************************/
function viewriskByCode() {
    global $lang, $escaper;

    api_guard_permission('viewrisks');

    if (!isset($_GET['code']) || trim($_GET['code']) === '') {
        json_response(400, "You need to specify a code parameter.", NULL);
        return;
    }

    $code = trim($_GET['code']);

    if (!validate_risk_code_format($code)) {
        json_response(400, "Invalid risk code format.", NULL);
        return;
    }

    $risk_row = get_risk_by_code($code);
    if (!$risk_row) {
        json_response(404, "Risk code not found.", NULL);
        return;
    }

    // Delegate to viewrisk by setting the id parameter
    $_GET['id'] = convert_id((int)$risk_row['id']);
    api_guard_risk_view((int) $_GET['id']);
    viewrisk();
}

/******************************************
 * FUNCTION: MANAGEMENT - VIEW MITIGATION *
 ******************************************/
function viewmitigation() {
    
    global $escaper, $lang;

    api_guard_permission('viewrisks');

    // If the id is not sent
    if (!isset($_GET['id']))
    {
        // Return a JSON response
        json_response(400, $escaper->escapeHtml($lang['YouNeedToSpecifyAnIdParameter']), NULL);
    }
    $risk_id = $_GET['id'];
    api_guard_risk_view((int) $risk_id);
    $mitigation = get_mitigation_by_id($risk_id);

    if(!isset($mitigation[0])){
        // Return a JSON response
        json_response(400, $escaper->escapeHtml($lang['NoMitigation']), NULL);
    }

    $mitigation = $mitigation[0];
    $supporting_files = get_supporting_files($risk_id, 2);
    $mitigation['supporting_files'] = array();
    foreach($supporting_files as $supporting_file){
        $mitigation['supporting_files'][] = $_SESSION['base_url']."/management/download.php?id=" . $escaper->escapeHtml($supporting_file['unique_name']);
    }

    $data = array(
        "submission_date"=> $mitigation['submission_date'],
        "planning_date"=> $mitigation['planning_date'],
        "planning_strategy"=> $mitigation['planning_strategy'],
        "planning_strategy_name"=> $mitigation['planning_strategy_name'],
        "mitigation_effort"=> $mitigation['mitigation_effort'],
        "mitigation_effort_name"=> $mitigation['mitigation_effort_name'],
        "mitigation_cost"=> $mitigation['mitigation_cost'],
        "mitigation_min_cost"=> $mitigation['mitigation_min_cost'],
        "mitigation_max_cost"=> $mitigation['mitigation_max_cost'],
        "current_mitigation_owner"=> $mitigation['current_mitigation_owner'] ?? 0,
        "current_mitigation_owner_name"=> $mitigation['current_mitigation_owner_name'] ?? '',
        "target_mitigation_owner"=> $mitigation['target_mitigation_owner'] ?? 0,
        "target_mitigation_owner_name"=> $mitigation['target_mitigation_owner_name'] ?? '',
        "current_mitigation_team"=> $mitigation['current_mitigation_team'] ?? '',
        "current_mitigation_team_name"=> $mitigation['current_mitigation_team_name'] ?? '',
        "target_mitigation_team"=> $mitigation['target_mitigation_team'] ?? '',
        "target_mitigation_team_name"=> $mitigation['target_mitigation_team_name'] ?? '',
        "current_solution"=> $mitigation['current_solution'],
        "security_requirements"=> $mitigation['security_requirements'],
        "security_recommendations"=> $mitigation['security_recommendations'],
        "submitted_by"=> $mitigation['submitted_by'],
        "submitted_by_name"=> $mitigation['submitted_by_name'],
        "supporting_files"=> $mitigation['supporting_files']
    );

    // If customization extra is enabled
    if(customization_extra())
    {
        // Include the extra
        require_once(realpath(__DIR__ . '/../extras/customization/index.php'));

        // Save custom fields
        $data["custom_values"] = getCustomFieldValuesByRiskId($risk_id, 2);
    }

    json_response(200, "Mitigation View", $data);
}

/**************************************
 * FUNCTION: MANAGEMENT - VIEW REVIEW *
 **************************************/
function viewreview() {
    global $escaper, $lang;

    api_guard_permission('viewrisks');

    // If the id is not sent
    if (!isset($_GET['id']))
    {
        // Return a JSON response
        json_response(400, $escaper->escapeHtml($lang['YouNeedToSpecifyAnIdParameter']), NULL);
    }

    $risk_id = $_GET['id'];
    api_guard_risk_view((int) $risk_id);
    $review = get_review_by_id($risk_id);

    if(!isset($review[0])){
        // Return a JSON response
        json_response(400, $escaper->escapeHtml($lang['NoReview']), NULL);
    }
    $review = $review[0];
    $risk = get_risk_by_id($risk_id);
    $risk = $risk[0];
    $risk_level = get_risk_level_name_for_scoring($risk, 'inherent');
    $residual_risk_level = get_risk_level_name_for_scoring($risk, 'residual');

    // If next_review_date_uses setting is Residual Risk.
    if(get_setting('next_review_date_uses') == "ResidualRisk")
    {
        $next_review = next_review($residual_risk_level, risk_parse_input_id($risk_id), $risk['next_review'], false);
    }
    // If next_review_date_uses setting is Inherent Risk.
    else
    {
        $next_review = next_review($risk_level, risk_parse_input_id($risk_id), $risk['next_review'], false);
    }

    $data = array(
        "submission_date"=> $review['submission_date'],
        "reviewer"=> $review['reviewer'],
        "review"=> $review['review'],
        "next_step"=> $review['next_step'],
        "next_review"=> $next_review,
        "comments"=> $review['comments']
    );

    // If customization extra is enabled
    if(customization_extra())
    {
        // Include the extra
        require_once(realpath(__DIR__ . '/../extras/customization/index.php'));

        // Save custom fields
        $data["custom_values"] = getCustomFieldValuesByRiskId($risk_id, 3, $review['id']);
    }

    json_response(200, "Review View", $data);
}


/************************************
 * FUNCTION: REPORTS - DYNAMIC RISK *
 ************************************/
function dynamicriskForm()
{
    global $escaper;

    api_guard_my_risk_views();
    $dynamic_risk_self_scope_only = api_rbac_dynamic_risk_requires_self_scope();

    // Allow missing status/sort/group parameters. Some wrapper pages / JS contexts may not send them.
    // Defaulting to 0 preserves existing behavior while preventing hard failures.
    try {
            // Get the status, sort, and group
            $draw = isset($_POST['draw']) ? $escaper->escapeHtml((string)$_POST['draw']) : '';
            $status = (isset($_POST['status']) && is_numeric($_POST['status'])) ? (int)$_POST['status'] : 0;
            $sort = (isset($_POST['sort']) && is_numeric($_POST['sort'])) ? (int)$_POST['sort'] : 0;
            $group = (isset($_POST['group']) && is_numeric($_POST['group'])) ? (int)$_POST['group'] : 0;

            $start = (isset($_POST['start']) && is_numeric($_POST['start'])) ? (int)$_POST['start'] : 0;
            $length = (isset($_POST['length']) && is_numeric($_POST['length'])) ? (int)$_POST['length'] : 10;
            $group_value_from_db = isset($_POST['group_value']) ? (string)$_POST['group_value'] : "";
            $orderColumnIndex = isset($_POST['order'][0]['column']) ? $_POST['order'][0]['column'] : null;

            $orderColumnName = null;
            if ($orderColumnIndex !== null && isset($_POST['columns'][$orderColumnIndex]['name'])) {
                $candidate = (string)$_POST['columns'][$orderColumnIndex]['name'];
                $orderColumnName = (!empty($candidate) && preg_match('/^[a-zA-Z0-9_]+$/', $candidate)) ? $candidate : null;
            }

            $orderDir = (!empty($_POST['order'][0]['dir']) && strtolower((string)$_POST['order'][0]['dir']) === 'asc') ? 'asc' : 'desc';

        // Params in risks_by_teams page
        $risks_by_team = isset($_POST['risks_by_team']) ? true : false;
        $teams = isset($_POST['teams']) ? $_POST['teams'] : [];
        $owners = isset($_POST['owners']) ? $_POST['owners'] : [];
        $regulations = isset($_POST['regulations']) ? $_POST['regulations'] : [];
        $optional_filters = isset($_POST['optional_filters']) ? (bool) $_POST['optional_filters'] : false;
        
        // Open risks in view-only mode (read-only report)
        $view_only = (isset($_POST['view_only']) && (string) $_POST['view_only'] === '1') ? 1 : 0;
        
        // Get column filters
        $column_filters = isset($_POST['columnFilters']) ? $_POST['columnFilters'] : [];

        // Normalize column filters. Multi-select inputs send arrays, but downstream query code expects strings.
        if (is_array($column_filters)) {
            foreach ($column_filters as $filter_key => $filter_value) {
                if (is_array($filter_value)) {
                    $column_filters[$filter_key] = implode(',', $filter_value);
                } elseif ($filter_value === null) {
                    $column_filters[$filter_key] = '';
                }
            }
        } else {
            $column_filters = [];
        }

        $non_empty_column_filters = [];
        if (is_array($column_filters)) {
            foreach ($column_filters as $k => $v) {
                if ($v === null) {
                    continue;
                }
                $v = (string)$v;
                if (trim($v) === '') {
                    continue;
                }
                $non_empty_column_filters[$k] = (strlen($v) > 200) ? (substr($v, 0, 200) . '...') : $v;
            }
        }
        $table_columns = isset($_POST['table_columns']) ? $_POST['table_columns'] : [];
        
        // Always use default columns if empty or not array
        if (empty($table_columns) || !is_array($table_columns)) {
            $table_columns = ['id', 'subject', 'calculated_risk', 'residual_risk', 'submission_date', 'mitigation_planned', 'management_review'];
        }
        
        // Ensure table_columns is indexed array
        $table_columns = array_values($table_columns);
        

        $risk_levels = get_risk_levels();

        $rowCount = 0;
        
        // Check if user filter is requested
        $user_filter = isset($_POST['user_filter']) ? $_POST['user_filter'] : false;

        // Optional: force results to a specific owner (used by wrapper pages)
        $forced_owner_id = null;
        if (isset($_POST['forced_owner_id']) && is_numeric($_POST['forced_owner_id'])) {
            $forced_owner_id = (int)$_POST['forced_owner_id'];
            if ($forced_owner_id <= 0) {
                $forced_owner_id = null;
            }
        }
        
        // Debug: Log user filter
        // file_put_contents(__DIR__ . '/../custom_debug.log', date('Y-m-d H:i:s') . " - API: user_filter = " . ($user_filter ? 'true' : 'false') . "\n", FILE_APPEND);
        
        // Query the risks
        try {
            // Build an optional owner constraint.
            // - forced_owner_id: explicit owner filter (admin/riskmanagement only unless it's self)
            // - user_filter: filter to current session user
            $custom_query = "";
            $bind_params_for_user = [];
            $owner_to_filter = null;

            if ($forced_owner_id !== null) {
                $session_uid = isset($_SESSION['uid']) ? (int)$_SESSION['uid'] : 0;
                $can_view_other_users = !$dynamic_risk_self_scope_only;

                if ($forced_owner_id === $session_uid || $can_view_other_users) {
                    $owner_to_filter = $forced_owner_id;
                }
            } elseif ($user_filter) {
                $uid = $_SESSION['uid'] ?? null;
                if ($uid !== null && is_numeric($uid)) {
                    $owner_to_filter = (int)$uid;
                }
            }

            if ($dynamic_risk_self_scope_only) {
                $session_uid = isset($_SESSION['uid']) ? (int)$_SESSION['uid'] : 0;
                if ($session_uid > 0) {
                    $owner_to_filter = $session_uid;
                }
            }

            if ($owner_to_filter !== null && $owner_to_filter > 0) {
                // Use :param0 to match the binder in make_full_risks_sql
                $custom_query = " AND a.owner = :param0";
                $bind_params_for_user = ['param0' => (int)$owner_to_filter];
            }

            if ($custom_query !== "") {
                $risks = risks_query(
                    $status,
                    $sort,
                    $group,
                    $column_filters,
                    $rowCount,
                    $start,
                    $length,
                    $group_value_from_db,
                    $custom_query,
                    $bind_params_for_user,
                    $orderColumnName,
                    $orderDir,
                    $risks_by_team,
                    $teams,
                    $owners,
                    $regulations,
                    $optional_filters
                );
            } else {
                // Use original query
                // file_put_contents(__DIR__ . '/../custom_debug.log', date('Y-m-d H:i:s') . " - API: About to call risks_query\n", FILE_APPEND);
                $risks = risks_query($status, $sort, $group, $column_filters, $rowCount, $start, $length, $group_value_from_db, "", [], $orderColumnName, $orderDir, $risks_by_team, $teams, $owners, $regulations, $optional_filters);
                // file_put_contents(__DIR__ . '/../custom_debug.log', date('Y-m-d H:i:s') . " - API: risks_query returned " . count($risks) . " risks\n", FILE_APPEND);
            }

            $sample_ids = [];
            if (is_array($risks)) {
                foreach (array_slice($risks, 0, 5) as $r) {
                    if (is_array($r) && isset($r['id'])) {
                        $sample_ids[] = (int)$r['id'];
                    }
                }
            }
        } catch (Throwable $e) {
            error_log("dynamicriskForm risks query failed: " . $e->getMessage());
            // Re-throw so the caller gets the real error payload (incl. SQL if provided)
            throw $e;
        }

        $datas = array();
        if (!function_exists('risk_calculation_prefetch_ssot_bulk')) {
            require_once realpath(__DIR__ . '/risk_calculation.php');
        }
        $ssot_bulk = risk_calculation_prefetch_ssot_bulk($risks);
        $format_ce_percent = static function ($value) use ($escaper): string {
            if ($value === null || $value === '' || !is_numeric($value)) {
                return '';
            }

            $percent = rtrim(rtrim(number_format((float) $value * 100, 2, '.', ''), '0'), '.');
            return $escaper->escapeHtml($percent . '%');
        };
        foreach($risks as $row){
            $row['id'] = (int)risk_get_display_id((int) $row['id']);
            $ce_values = risk_calculation_datatable_ce_values($row, $ssot_bulk);

            $tags = "";
            if (isset($row['risk_tags']) && $row['risk_tags']) {
                foreach(str_getcsv($row['risk_tags'], '|') as $tag) {
                    $tags .= "<button class=\"btn btn-secondary btn-sm\" style=\"pointer-events: none;margin: 1px;padding: 4px 12px;\" role=\"button\" aria-disabled=\"true\">" . $escaper->escapeHtml($tag) . "</button>";
                }
            }
            $data_row = [];
            
            // Process all requested table columns
            foreach ($table_columns as $column_name) {
                if(stripos($column_name, "custom_field_") === false){
                    switch ($column_name) {
                        default:
                            if(array_key_exists($column_name, $row)) {
                                $data_row[$column_name] = $escaper->escapeHtml($row[$column_name]);
                            } else {
                                $data_row[$column_name] = "";
                            }
                            break;
                        case 'source':
                        case 'category':
                            $raw_val = isset($row[$column_name]) ? (string)$row[$column_name] : '';
                            $raw_val = trim($raw_val);
                            // If it's an ID, resolve to the dropdown name.
                            if ($raw_val !== '' && is_numeric($raw_val) && (int)$raw_val > 0 && function_exists('get_name_by_value')) {
                                $resolved = (string)get_name_by_value($column_name, (int)$raw_val, '');
                                $data_row[$column_name] = $escaper->escapeHtml($resolved !== '' ? $resolved : $raw_val);
                            } else {
                                $data_row[$column_name] = $escaper->escapeHtml($raw_val);
                            }
                            break;
                        case 'submitted_by':
                        case 'owner':
                            $raw_user = isset($row[$column_name]) ? (string)$row[$column_name] : '';
                            $raw_user = trim($raw_user);
                            if (strpos($raw_user, '|') !== false) {
                                $parts = explode('|', $raw_user);
                                $raw_user = trim((string)reset($parts));
                            }
                            $resolved_user = '';
                            // The `user` table uses the `value` column as the identifier and may not have an `id` column.
                            // Do not fall back to `use_id=true`, as that can trigger SQL errors on some installs.
                            if ($raw_user !== '' && is_numeric($raw_user) && (int)$raw_user > 0 && function_exists('get_name_by_value')) {
                                $resolved_user = trim((string)get_name_by_value('user', (int)$raw_user, '', false));
                            }
                            $data_row[$column_name] = $escaper->escapeHtml($resolved_user !== '' ? $resolved_user : $raw_user);
                            break;
                        case 'id':
                            $id_link_extra_params = $view_only ? '&view_only=1' : '';
                            $data_row[$column_name] = render_risk_link($row['id'], $row, $id_link_extra_params, 'open-in-new-tab', true, false);
                            break;
                        case 'risk_status':
                            $data_row[$column_name] = $escaper->escapeHtml($row['status']);
                            break;
                        case 'closure_date':
                            $data_row[$column_name] = isset($row['closure_date']) ? $escaper->escapeHtml(format_datetime($row['closure_date'], "", "H:i")) : '';
                            break;
                        case 'risk_tags':
                            $data_row[$column_name] = $tags;
                            break;
                        case 'submission_date':
                            $data_row[$column_name] = isset($row['submission_date']) ? $escaper->escapeHtml(format_datetime($row['submission_date'], "", "H:i")) : '';
                            break;
                        case 'affected_assets':
                            $affected_assets_html = '';
                            if (!empty($row['affected_assets']) || !empty($row['affected_asset_groups'])) {
                                if (function_exists('get_list_of_asset_and_asset_group_names')) {
                                    $affected_assets_html = implode('', get_list_of_asset_and_asset_group_names((int)$row['id'], true));
                                } else if (isset($row['affected_assets'])) {
                                    // Fallback to raw value if helper is unavailable
                                    $affected_assets_html = (string)$row['affected_assets'];
                                }
                            }
                            $data_row[$column_name] = $affected_assets_html !== '' ? "<div class='affected-asset-cell'>{$affected_assets_html}</div>" : '';
                            break;
                        case 'mitigation_planned':
                            $data_row[$column_name] = planned_mitigation($row['id'], $row['mitigation_id'] ?? null);
                            break;
                        case 'management_review':
                            $data_row[$column_name] = management_review($row['id'], $row['mgmt_review'] ?? 0, $row['review_date'] ?? '');
                            break;
                        case "calculated_risk":
                        case "calculated_risk_30":
                        case "calculated_risk_60":
                        case "calculated_risk_90":
                        case "residual_risk":
                        case "residual_risk_30":
                        case "residual_risk_60":
                        case "residual_risk_90":
                            if (isset($row[$column_name])) {
                                $score = $row[$column_name];
                                $which = (strpos((string) $column_name, 'residual') !== false) ? 'residual' : 'inherent';
                                $color = get_risk_color_from_levels_for_scoring($row, $risk_levels, $which, $score);
                                $inputs = resolve_risk_level_scoring_inputs($row, $which);
                                $data_row[$column_name] = render_risk_cell($score, $color, $inputs[0], $inputs[1]);
                            } else {
                                $data_row[$column_name] = '';
                            }
                            break;
                        case "current_risk":
                            $ssot_scores = risk_calculation_datatable_score_values($row, $ssot_bulk);
                            $value = $ssot_scores['current'];
                            if ($value !== '' && $value !== null) {
                                $color = get_risk_color_from_levels_for_scoring($row, $risk_levels, 'current', $value);
                                $inputs = resolve_risk_level_scoring_inputs($row, 'current');
                                $data_row[$column_name] = render_risk_cell($value, $color, $inputs[0], $inputs[1]);
                            } else {
                                $data_row[$column_name] = '';
                            }
                            break;
                        case "residual_risk_new":
                            $ssot_scores = $ssot_scores ?? risk_calculation_datatable_score_values($row, $ssot_bulk);
                            $value = $ssot_scores['target'];
                            if ($value !== '' && $value !== null) {
                                $color = get_risk_color_from_levels_for_scoring($row, $risk_levels, 'residual', $value);
                                $inputs = resolve_risk_level_scoring_inputs($row, 'residual');
                                $data_row[$column_name] = render_risk_cell($value, $color, $inputs[0], $inputs[1]);
                            } else {
                                $data_row[$column_name] = '';
                            }
                            break;
                        case "current_likelihood":
                            $val = isset($row['current_likelihood']) ? (int)$row['current_likelihood'] : 0;
                            $label = $val > 0 ? get_name_by_value('likelihood', $val) : '';
                            $lia_color = $val >= 1 && $val <= 5
                                ? get_likelihood_impact_scale_color($val)
                                : '';
                            $data_row[$column_name] = ($val > 0 && $label !== '' && $lia_color !== '')
                                ? ("<div class='risk-cell-holder'>" .
                                    "<span class=\"risk-color\" style=\"background-color:" . $escaper->escapeHtml($lia_color) . ";border: 1px solid #000;display:inline-block;width:40px;padding:0 4px;text-align:center;color:#000;\">" . $escaper->escapeHtml($val) . "</span>" .
                                    "</div> " . $escaper->escapeHtml($label))
                                : '';
                            break;
                        case "current_impact":
                            $val = isset($row['current_impact']) ? (int)$row['current_impact'] : 0;
                            $label = $val > 0 ? get_name_by_value('impact', $val) : '';
                            $lia_color = $val >= 1 && $val <= 5
                                ? get_likelihood_impact_scale_color($val)
                                : '';
                            $data_row[$column_name] = ($val > 0 && $label !== '' && $lia_color !== '')
                                ? ("<div class='risk-cell-holder'>" .
                                    "<span class=\"risk-color\" style=\"background-color:" . $escaper->escapeHtml($lia_color) . ";border: 1px solid #000;display:inline-block;width:40px;padding:0 4px;text-align:center;color:#000;\">" . $escaper->escapeHtml($val) . "</span>" .
                                    "</div> " . $escaper->escapeHtml($label))
                                : '';
                            break;
                        case "target_likelihood":
                            $val = isset($row['target_likelihood']) ? (int)$row['target_likelihood'] : 0;
                            $label = $val > 0 ? get_name_by_value('likelihood', $val) : '';
                            $lia_color = $val >= 1 && $val <= 5
                                ? get_likelihood_impact_scale_color($val)
                                : '';
                            $data_row[$column_name] = ($val > 0 && $label !== '' && $lia_color !== '')
                                ? ("<div class='risk-cell-holder'>" .
                                    "<span class=\"risk-color\" style=\"background-color:" . $escaper->escapeHtml($lia_color) . ";border: 1px solid #000;display:inline-block;width:40px;padding:0 4px;text-align:center;color:#000;\">" . $escaper->escapeHtml($val) . "</span>" .
                                    "</div> " . $escaper->escapeHtml($label))
                                : '';
                            break;
                        case "target_impact":
                            $val = isset($row['target_impact']) ? (int)$row['target_impact'] : 0;
                            $label = $val > 0 ? get_name_by_value('impact', $val) : '';
                            $lia_color = $val >= 1 && $val <= 5
                                ? get_likelihood_impact_scale_color($val)
                                : '';
                            $data_row[$column_name] = ($val > 0 && $label !== '' && $lia_color !== '')
                                ? ("<div class='risk-cell-holder'>" .
                                    "<span class=\"risk-color\" style=\"background-color:" . $escaper->escapeHtml($lia_color) . ";border: 1px solid #000;display:inline-block;width:40px;padding:0 4px;text-align:center;color:#000;\">" . $escaper->escapeHtml($val) . "</span>" .
                                    "</div> " . $escaper->escapeHtml($label))
                                : '';
                            break;
                        case "de":
                        case "ce_l":
                        case "ce_i":
                        case "total_ce":
                        case "target_ce_l":
                        case "target_ce_i":
                            $data_row[$column_name] = $format_ce_percent($ce_values[$column_name] ?? null);
                            break;
                        case "CLASSIC_likelihood":
                            $val = isset($row['CLASSIC_likelihood_value']) ? (int)$row['CLASSIC_likelihood_value'] : 0;
                            if ($val > 0) {
                                $label = get_name_by_value('likelihood', $val);
                                $lia_color = $val >= 1 && $val <= 5
                                    ? get_likelihood_impact_scale_color($val)
                                    : '';
                                $data_row[$column_name] = ($label !== '' && $lia_color !== '')
                                    ? ("<div class='risk-cell-holder'>" .
                                        "<span class=\"risk-color\" style=\"background-color:" . $escaper->escapeHtml($lia_color) . ";border: 1px solid #000;display:inline-block;width:40px;padding:0 4px;text-align:center;color:#000;\">" . $escaper->escapeHtml($val) . "</span>" .
                                        "</div> " . $escaper->escapeHtml($label))
                                    : ($lia_color !== ''
                                        ? ("<div class='risk-cell-holder'>" .
                                            "<span class=\"risk-color\" style=\"background-color:" . $escaper->escapeHtml($lia_color) . ";border: 1px solid #000;display:inline-block;width:40px;padding:0 4px;text-align:center;color:#000;\">" . $escaper->escapeHtml($val) . "</span>" .
                                            "</div>")
                                        : "");
                            } else {
                                // Some queries already return a formatted string like "[5] Very High"
                                $raw = isset($row['CLASSIC_likelihood']) ? (string)$row['CLASSIC_likelihood'] : '';
                                $data_row[$column_name] = $raw !== '' ? $escaper->escapeHtml($raw) : '';
                            }
                            break;
                        case "CLASSIC_impact":
                            $val = isset($row['CLASSIC_impact_value']) ? (int)$row['CLASSIC_impact_value'] : 0;
                            if ($val > 0) {
                                $label = get_name_by_value('impact', $val);
                                $lia_color = $val >= 1 && $val <= 5
                                    ? get_likelihood_impact_scale_color($val)
                                    : '';
                                $data_row[$column_name] = ($label !== '' && $lia_color !== '')
                                    ? ("<div class='risk-cell-holder'>" .
                                        "<span class=\"risk-color\" style=\"background-color:" . $escaper->escapeHtml($lia_color) . ";border: 1px solid #000;display:inline-block;width:40px;padding:0 4px;text-align:center;color:#000;\">" . $escaper->escapeHtml($val) . "</span>" .
                                        "</div> " . $escaper->escapeHtml($label))
                                    : ($lia_color !== ''
                                        ? ("<div class='risk-cell-holder'>" .
                                            "<span class=\"risk-color\" style=\"background-color:" . $escaper->escapeHtml($lia_color) . ";border: 1px solid #000;display:inline-block;width:40px;padding:0 4px;text-align:center;color:#000;\">" . $escaper->escapeHtml($val) . "</span>" .
                                            "</div>")
                                        : "");
                            } else {
                                // Some queries already return a formatted string like "[5] Very High"
                                $raw = isset($row['CLASSIC_impact']) ? (string)$row['CLASSIC_impact'] : '';
                                $data_row[$column_name] = $raw !== '' ? $escaper->escapeHtml($raw) : '';
                            }
                            break;
                        case 'comments':
                        case 'risk_assessment':
                        case 'additional_notes':
                        case 'current_solution':
                        case 'security_recommendations':
                        case 'security_requirements':
                            $data_row[$column_name] = isset($row[$column_name]) ? $escaper->purifyHtml($row[$column_name]) : '';
                            break;
                    }
                } else if(customization_extra()) {
                    // Include the extra
                    require_once(realpath(__DIR__ . '/../extras/customization/index.php'));
                    $field_id = str_replace("custom_field_", "", $column_name);
                    $custom_values = getCustomFieldValuesByRiskId($row['id']);
                    $custom_data_row = "";
                    foreach($custom_values as $custom_value)
                    {
                        // Check if this custom value is for the active field
                        if($custom_value['field_id'] == $field_id){
                            $custom_data_row = get_custom_field_name_by_value($field_id, $custom_value['field_type'], $custom_value['encryption'], $custom_value['value']);
                            break;
                        }
                    }
                    $data_row[$column_name] = $custom_data_row;
                    $row["custom_field_".$field_id] = strip_tags($custom_data_row);
                }
            }
            $data_row['risk'] = utf8ize($row);
            $datas[] = $data_row;
            
            
            
            
        }

        //passing null to the first parameter of type string in stripos() in late versions of PHP
        if(($pos = stripos($orderColumnName ?? '', "custom_field_")) !== false){
            // For identical custom fields we're sorting on the id, so the results' order is not changing
            usort($datas, function($a, $b) use ($orderDir, $orderColumnName){
                return $orderDir == "asc" ? [$a['risk'][$orderColumnName], (int)$a['risk']['id']] <=> [$b['risk'][$orderColumnName], (int)$b['risk']['id']] : [$b['risk'][$orderColumnName], (int)$b['risk']['id']] <=> [$a['risk'][$orderColumnName], (int)$a['risk']['id']];
            });
        }

        $results = array(
            "draw" => $draw,
            "recordsTotal" => $rowCount,
            "recordsFiltered" => $rowCount,
            "data" => $datas
        );

        // Return a JSON response
        try {
            echo json_encode($results);
        } catch (Throwable $e) {
            error_log("dynamicriskForm json_encode failed: " . $e->getMessage());
            echo json_encode(['status' => 'error', 'message' => $e->getMessage(), 'data' => []]);
        }

    } catch (Throwable $e) {
        error_log("dynamicriskForm failed: " . $e->getMessage());
        http_response_code(500);
        if (!headers_sent()) {
            header('Content-Type: application/json; charset=utf-8');
        }
        if (function_exists('ob_get_length') && ob_get_length()) {
            @ob_clean();
        }
        $last_error = error_get_last();
        $last_error_msg = (is_array($last_error) && isset($last_error['message'])) ? (string)$last_error['message'] : '';
        echo json_encode([
            'status' => 'error',
            'message' => $e->getMessage() !== '' ? $e->getMessage() : $last_error_msg,
            'trace' => $e->getTraceAsString(),
            'data' => []
        ]);
    }
}

/*******************************************************
 * FUNCTION: DYNAMIC RISK UNIQUE DATA FOR EACH COLUMNS *
 *******************************************************/
function dynamicriskUniqueColumnDataAPI()
{
    global $escaper, $lang;

    api_guard_my_risk_views();
    $dynamic_risk_self_scope_only = api_rbac_dynamic_risk_requires_self_scope();
    
    // Allow missing status/group parameters and default to 0.
    {
        // Get the status and group
        $status = isset($_POST['status']) ? $_POST['status'] : 0;
        $group  = isset($_POST['group']) ? $_POST['group'] : 0;
        
        $group_value_from_db = $_POST['group_value'] ? $_POST['group_value'] : "";
        
        // Params in risks_by_teams page
        $risks_by_team = isset($_POST['risks_by_team']) ? true : false;

        $teams = isset($_POST['teams']) ? $_POST['teams'] : [];
        $owners = isset($_POST['owners']) ? $_POST['owners'] : [];

        $custom_query = "";
        $bind_params = [];

        if (isset($_POST['user_filter']) && $_POST['user_filter']) {
            $uid = $_SESSION['uid'] ?? null;
            if ($uid && is_numeric($uid)) {
                $custom_query .= " AND a.owner = :param" . count($bind_params);
                $bind_params['param' . count($bind_params)] = (int)$uid;
            }
        } elseif ($dynamic_risk_self_scope_only) {
            $uid = $_SESSION['uid'] ?? null;
            if ($uid && is_numeric($uid)) {
                $custom_query .= " AND a.owner = :param" . count($bind_params);
                $bind_params['param' . count($bind_params)] = (int)$uid;
            }
        }

        // Query the risks
        $risks = get_dynamicrisk_unique_column_data($status, $group, $group_value_from_db, $custom_query, $bind_params, null, "asc", $risks_by_team, $teams, $owners);

        $datas = array();
        
        // If Customization Extra is true, include custom extra
        if(customization_extra())
        {
            // Include the extra
            require_once(realpath(__DIR__ . '/../extras/customization/index.php'));

            $custom_extra = true;
            $active_fields = get_all_fields();
        }
        else
        {
            $custom_extra = false;
        }
        
        $uniqueColumns = [];
        
        $risk_ids = [];
        foreach($risks as $row){
            $risk_ids[] = $row['id'];
            foreach($row as $key=>$value)
            {
                $key = strtolower($key);

                if(isset($uniqueColumns[$key]))
                {
                    $uniqueColumns[$key][] = $value;
                }
                else
                {
                    $uniqueColumns[$key] = [$value];
                }
            }
        }

        $uniqueColumns = array_map("array_values", array_map("array_unique", $uniqueColumns));

        $delimiter = "---";
        
        $decrypted_unique_names = [];

        $results = [];
        foreach($uniqueColumns as $key => $uniqueColumnArr)
        {
            $continue = false;
            
            switch($key)
            {
                case "regulation":
                case "project":
                    $uniqueColumnArr = get_name_value_array_from_text_array($uniqueColumnArr, ',', $delimiter, true);
                break;
                // columns split by ","
                case "mitigation_cost":
                    $uniqueColumnArr = get_name_value_array_from_text_array($uniqueColumnArr, ',', $delimiter);
                break;

                /*Move over fields here that can't have text separated by a comma(,).
				Don't forget to also update the query to use '|' as the separator instead of ','*/
                case "planning_strategy":
                case "close_reason":
                case "next_step":
                case "risk_status":
                case "source":
                case "category":

                case "closed_by":
                case "additional_stakeholders":
                case "owner":
                case "submitted_by":
                case "reviewer":
                case "mitigation_owner":

                case "mitigation_controls":
                case "mitigation_team":
                case "location":
                case "risk_tags":
                case "technology":
                case "team":
                case "threat_mapping":
                case "risk_mapping_risk_grouping":
                case "risk_mapping_risk":
                case "risk_mapping_function":
                case "risk_mapping":
                    $uniqueColumnArr = get_name_value_array_from_text_array($uniqueColumnArr, '|', $delimiter);
                break;

                case "affected_assets":
                    $affectedAssetsUniqueColumnArr = get_name_value_array_from_text_array($uniqueColumnArr, ',', $delimiter, true);
                    // Set asset data class
                    $affectedAssetsUniqueColumnArr = array_map(function($arr){
                        $arr['class'] = "asset";
                        $arr['value'] .= "-asset";
                        return $arr;
                    }, $affectedAssetsUniqueColumnArr);
                    
                    $affectedAssetGroupsUniqueColumnArr = get_name_value_array_from_text_array($uniqueColumns['affected_asset_groups'], ',', $delimiter);
                    // Set group data class
                    $affectedAssetGroupsUniqueColumnArr = array_map(function($arr){
                        $arr['class'] = "group";
                        $arr['value'] .= "-group";
                        return $arr;
                    }, $affectedAssetGroupsUniqueColumnArr);

                    $affectedAssetGroupsUniqueArr = [];
                    foreach($affectedAssetsUniqueColumnArr as $arr){
                        $asset_id = base64_decode(trim(str_replace("-asset", "", $arr["value"])));
                        $groups = get_asset_groups_from_asset($asset_id);
                        foreach($groups as $arr_group){
                            $affectedAssetGroupsUniqueArr[] = array(
                                "value" => base64_encode($arr_group["id"])."-group",
                                "text" => $escaper->escapeHtml($arr_group["name"]),
                                "class" => "group"
                            );
                        }
                    }
                    $affectedAssetGroupsUniqueColumnArr = array_merge($affectedAssetGroupsUniqueColumnArr,$affectedAssetGroupsUniqueArr);
                    $affectedAssetGroupsUniqueColumnArr = array_map("unserialize", array_unique(array_map("serialize", $affectedAssetGroupsUniqueColumnArr)));

                    $uniqueColumnArr = array_merge($affectedAssetsUniqueColumnArr, $affectedAssetGroupsUniqueColumnArr); 
                break;
                case "scoring_method":
                    $uniqueColumnArr = get_name_value_array_from_text_array($uniqueColumnArr, ',', $delimiter);
                    
                    $uniqueColumnArr = array_map(function($text_value_arr) use($escaper){
                        $text = $escaper->escapeHtml(get_scoring_method_name(base64_decode($text_value_arr['value'])));
                        $value = $text_value_arr['value'];
                        return ["text"=>$text, "value"=>$value];
                    }, $uniqueColumnArr);
                break;
                case "mitigation_effort":
                    $uniqueColumnArr = get_name_value_array_from_text_array($uniqueColumnArr, ',', $delimiter, false, true);
                break;
                default: 
                    $continue = true;
                break;
            }
            
            if(!empty($continue)) continue;
            
            $results[$key] = array_values($uniqueColumnArr);
        }

        $results["mitigation_planned"] = array(
                [
                    "value" => base64_encode(1),
                    "text" => $escaper->escapeHtml($lang['Yes']),
                ],
                [
                    "value" => base64_encode(2),
                    "text" => $escaper->escapeHtml($lang['No']),
                ],
            );

        $results["mitigation_accepted"] = array(
                [
                    "value" => base64_encode(1),
                    "text" => $escaper->escapeHtml($lang['Yes']),
                ],
                [
                    "value" => base64_encode(2),
                    "text" => $escaper->escapeHtml($lang['No']),
                ],
            );

        $results["management_review"] = array(
                [
                    "value" => base64_encode(1),
                    "text" => $escaper->escapeHtml($lang['Yes']),
                ],
                [
                    "value" => base64_encode(2),
                    "text" => $escaper->escapeHtml($lang['No']),
                ],
                [
                    "value" => base64_encode(3),
                    "text" => $escaper->escapeHtml($lang['PASTDUE']),
                ],
            );

        // If customization extra is enabled, add custom fields
        if($custom_extra)
        {
            foreach($active_fields as $active_field)
            {
                // If this is custom field and it is dropdown field, set unique column
                if($active_field['is_basic'] == 0)
                {
                    if(in_array($active_field['type'], ["dropdown", "multidropdown", "user_multidropdown"]))
                    {
                        $results['custom_field_'.$active_field['id']] = get_name_value_array_for_custom_field($active_field['id'], $active_field['type'], $risk_ids);
                    }
                    elseif($active_field['type'] == "date")
                    {
                        $results['custom_field_'.$active_field['id']] = ["field_type" => "date"];
                    }
                }
            }
        }

        // Return a JSON response
        echo json_encode($results);
    }
    
}

/**
* Get html of a single tab pane (partial refresh for edit mode).
*
* @param int $id risk ID
* @param string $pane details|mitigation|target_risk|review
*/
function getRiskTabPaneHtml(int $id, string $pane): string
{
    $allowed = ['details', 'mitigation', 'target_risk', 'review'];
    if (!in_array($pane, $allowed, true)) {
        return getTabHtml($id, 'details');
    }

    $previous = $GLOBALS['risk_view_single_pane'] ?? null;
    $GLOBALS['risk_view_single_pane'] = $pane;
    try {
        return getTabHtml($id, 'details');
    } finally {
        if ($previous === null) {
            unset($GLOBALS['risk_view_single_pane']);
        } else {
            $GLOBALS['risk_view_single_pane'] = $previous;
        }
    }
}

/**
* Get html of tab container
*
* @param mixed $id : risk ID
* @param mixed $template : template php name
*/
function getTabHtml($id, $template){
    global $lang, $escaper;

    $action_early = isset($_GET['action']) ? (string) $_GET['action'] : '';
    if (!function_exists('ce_hydration_maybe_enable_light_render')) {
        require_once realpath(__DIR__ . '/ce_hydration.php');
    }
    ce_hydration_maybe_enable_light_render((int) $id, (string) $template, $action_early);

    if (!function_exists('ce_settings_snapshot_preload_for_render')) {
        require_once realpath(__DIR__ . '/ce_settings_cache.php');
    }
    ce_settings_snapshot_preload_for_render();

    if (!function_exists('ce_control_graph_preload')) {
        require_once realpath(__DIR__ . '/ce_control_graph_cache.php');
    }
    if (!function_exists('ce_hydration_should_skip_preload') || !ce_hydration_should_skip_preload()) {
        ce_control_graph_preload();
    }
    $internal_risk_id = risk_parse_input_id($id);
    if ($internal_risk_id > 0 && !function_exists('ce_risk_batch_preload_for_risks')) {
        require_once realpath(__DIR__ . '/ce_risk_data_batch.php');
    }
    if ($internal_risk_id > 0
        && (!function_exists('ce_hydration_should_skip_preload') || !ce_hydration_should_skip_preload())) {
        ce_risk_batch_preload_for_risks([$internal_risk_id]);
    }

    // Check if user has permission to access this risk
    $access = check_risk_access_permission($id);

    // Get the details of the risk
    $risk = get_risk_by_id($id);

    // If the risk was found use the values for the risk
    if (count($risk) != 0)
    {
        $submitted_by = $risk[0]['submitted_by'];
        $status = $risk[0]['status'];
        $subject = $risk[0]['subject'];
        $reference_id = $risk[0]['reference_id'];
        $risk_code = isset($risk[0]['risk_code']) ? $risk[0]['risk_code'] : "";
        $regulation = $risk[0]['regulation'];
        $control_number = $risk[0]['control_number'];
        $location = $risk[0]['location'];
        $source = $risk[0]['source'];
        $category = $risk[0]['category'];
        $team = $risk[0]['team'];
        $additional_stakeholders = $risk[0]['additional_stakeholders'];
        $technology = $risk[0]['technology'];
        $owner = $risk[0]['owner'];
        $assessment = $risk[0]['assessment'];
        $notes = $risk[0]['notes'];
        $confidentiality_impact = isset($risk[0]['confidentiality_impact']) ? $risk[0]['confidentiality_impact'] : null;
        $integrity_impact = isset($risk[0]['integrity_impact']) ? $risk[0]['integrity_impact'] : null;
        $availability_impact = isset($risk[0]['availability_impact']) ? $risk[0]['availability_impact'] : null;
        $jira_issue_key = jira_extra() ? $risk[0]['jira_issue_key'] : "";
        $submission_date = $risk[0]['submission_date'];
        $risk_tags = $risk[0]['risk_tags'];
        $mitigation_id = $risk[0]['mitigation_id'];
        $mgmt_review = $risk[0]['mgmt_review'];
        $calculated_risk = $risk[0]['calculated_risk'];
        $residual_risk = $risk[0]['residual_risk'];
        $current_risk = isset($risk[0]['current_risk']) ? $risk[0]['current_risk'] : null;
        $residual_risk_new = isset($risk[0]['residual_risk_new']) ? $risk[0]['residual_risk_new'] : null;
        $next_review = $risk[0]['next_review'];
        $scoring_method = $risk[0]['scoring_method'];
        $CLASSIC_likelihood = $risk[0]['CLASSIC_likelihood'];
        $CLASSIC_impact = $risk[0]['CLASSIC_impact'];

        $current_likelihood = isset($risk[0]['current_likelihood']) ? $risk[0]['current_likelihood'] : null;
        $current_impact = isset($risk[0]['current_impact']) ? $risk[0]['current_impact'] : null;
        $target_likelihood = isset($risk[0]['target_likelihood']) ? $risk[0]['target_likelihood'] : null;
        $target_impact = isset($risk[0]['target_impact']) ? $risk[0]['target_impact'] : null;

        $color = get_risk_color_for_scoring($risk[0], 'inherent');
        $risk_level = get_risk_level_name_for_scoring($risk[0], 'inherent');
        $residual_risk_level = get_risk_level_name_for_scoring($risk[0], 'residual');

        $AccessVector = $risk[0]['CVSS_AccessVector'];
        $AccessComplexity = $risk[0]['CVSS_AccessComplexity'];
        $Authentication = $risk[0]['CVSS_Authentication'];
        $ConfImpact = $risk[0]['CVSS_ConfImpact'];
        $IntegImpact = $risk[0]['CVSS_IntegImpact'];
        $AvailImpact = $risk[0]['CVSS_AvailImpact'];
        $Exploitability = $risk[0]['CVSS_Exploitability'];
        $RemediationLevel = $risk[0]['CVSS_RemediationLevel'];
        $ReportConfidence = $risk[0]['CVSS_ReportConfidence'];
        $CollateralDamagePotential = $risk[0]['CVSS_CollateralDamagePotential'];
        $TargetDistribution = $risk[0]['CVSS_TargetDistribution'];
        $ConfidentialityRequirement = $risk[0]['CVSS_ConfidentialityRequirement'];
        $IntegrityRequirement = $risk[0]['CVSS_IntegrityRequirement'];
        $AvailabilityRequirement = $risk[0]['CVSS_AvailabilityRequirement'];
        $DREADDamagePotential = $risk[0]['DREAD_DamagePotential'];
        $DREADReproducibility = $risk[0]['DREAD_Reproducibility'];
        $DREADExploitability = $risk[0]['DREAD_Exploitability'];
        $DREADAffectedUsers = $risk[0]['DREAD_AffectedUsers'];
        $DREADDiscoverability = $risk[0]['DREAD_Discoverability'];
        $OWASPSkillLevel = $risk[0]['OWASP_SkillLevel'];
        $OWASPMotive = $risk[0]['OWASP_Motive'];
        $OWASPOpportunity = $risk[0]['OWASP_Opportunity'];
        $OWASPSize = $risk[0]['OWASP_Size'];
        $OWASPEaseOfDiscovery = $risk[0]['OWASP_EaseOfDiscovery'];
        $OWASPEaseOfExploit = $risk[0]['OWASP_EaseOfExploit'];
        $OWASPAwareness = $risk[0]['OWASP_Awareness'];
        $OWASPIntrusionDetection = $risk[0]['OWASP_IntrusionDetection'];
        $OWASPLossOfConfidentiality = $risk[0]['OWASP_LossOfConfidentiality'];
        $OWASPLossOfIntegrity = $risk[0]['OWASP_LossOfIntegrity'];
        $OWASPLossOfAvailability = $risk[0]['OWASP_LossOfAvailability'];
        $OWASPLossOfAccountability = $risk[0]['OWASP_LossOfAccountability'];
        $OWASPFinancialDamage = $risk[0]['OWASP_FinancialDamage'];
        $OWASPReputationDamage = $risk[0]['OWASP_ReputationDamage'];
        $OWASPNonCompliance = $risk[0]['OWASP_NonCompliance'];
        $OWASPPrivacyViolation = $risk[0]['OWASP_PrivacyViolation'];
        $custom = $risk[0]['Custom'];
        $risk_catalog_mapping = $risk[0]['risk_catalog_mapping'];
        $threat_catalog_mapping = $risk[0]['threat_catalog_mapping'];
        $template_group_id = $risk[0]['template_group_id'];
        
        $ContributingLikelihood = $risk[0]['Contributing_Likelihood'];
        $contributing_risks_impacts = $risk[0]['Contributing_Risks_Impacts'];
        if($contributing_risks_impacts){
            $ContributingImpacts = get_contributing_impacts_by_subjectimpact_values($contributing_risks_impacts);
        }else{
            $ContributingImpacts = [];
        }
        $display_risk = true;
        $risk_row = $risk[0];
        $approval_edit_locked = false;
        $risk_version_edit_creates_new = false;
        if (function_exists('risk_versions_schema_ready') && risk_versions_schema_ready()) {
            $risk_version_edit_creates_new = function_exists('risk_approval_show_version_edit_notice')
                && risk_approval_show_version_edit_notice(risk_parse_input_id($id));
        } elseif (function_exists('risk_approval_is_edit_locked')) {
            $approval_edit_locked = risk_approval_is_edit_locked($risk_row);
        }
    }
    // If the risk was not found use null values
    else
    {
        $submitted_by = "";
        // If Risk ID exists.
        if(check_risk_by_id($id)){
            $status = $lang["RiskDisplayPermission"];
        }
        // If Risk ID does not exist.
        else{
            $status = $lang["RiskIdDoesNotExist"];
        }
        $subject = "N/A";
        $reference_id = "N/A";
        $regulation = "";
        $control_number = "N/A";
        $location = "";
        $source = "";
        $category = "";
        $team = "";
        $additional_stakeholders = "";
        $technology = "";
        $owner = "";
        $assessment = "";
        $notes = "";
        $confidentiality_impact = null;
        $integrity_impact = null;
        $availability_impact = null;
        $jira_issue_key = "";
        $submission_date = "";
        $risk_tags = "";
        $mitigation_id = "";
        $mgmt_review = "";
        $calculated_risk = "0.0";
        $next_review = "";
        $color = "";
        $risk_level = "";

        $current_risk = null;
        $residual_risk_new = null;

        $scoring_method = "";
        $CLASSIC_likelihood = "";
        $CLASSIC_impact = "";

        $current_likelihood = null;
        $current_impact = null;
        $target_likelihood = null;
        $target_impact = null;

        $AccessVector = "";
        $AccessComplexity = "";
        $Authentication = "";
        $ConfImpact = "";
        $IntegImpact = "";
        $AvailImpact = "";
        $Exploitability = "";
        $RemediationLevel = "";
        $ReportConfidence = "";
        $CollateralDamagePotential = "";
        $TargetDistribution = "";
        $ConfidentialityRequirement = "";
        $IntegrityRequirement = "";
        $AvailabilityRequirement = "";
        $DREADDamagePotential = "";
        $DREADReproducibility = "";
        $DREADExploitability = "";
        $DREADAffectedUsers = "";
        $DREADDiscoverability = "";
        $OWASPSkillLevel = "";
        $OWASPMotive = "";
        $OWASPOpportunity = "";
        $OWASPSize = "";
        $OWASPEaseOfDiscovery = "";
        $OWASPEaseOfExploit = "";
        $OWASPAwareness = "";
        $OWASPIntrusionDetection = "";
        $OWASPLossOfConfidentiality = "";
        $OWASPLossOfIntegrity = "";
        $OWASPLossOfAvailability = "";
        $OWASPLossOfAccountability = "";
        $OWASPFinancialDamage = "";
        $OWASPReputationDamage = "";
        $OWASPNonCompliance = "";
        $OWASPPrivacyViolation = "";
        $custom = "";
        $risk_catalog_mapping = "";
        $threat_catalog_mapping = "";
        $template_group_id = "";
        
        $ContributingLikelihood = "";
        $ContributingImpacts = [];
        $display_risk = false;
        $risk_row = [];
        $approval_edit_locked = false;
    }

    // If the current scoring method was changed to Classic
    if (isset($_GET['scoring_method']) && $_GET['scoring_method'] == 1 && $access)
    {
        // Set the new scoring method
        $scoring_method = change_scoring_method($id, "1");

        // Update the classic score
        $calculated_risk = update_classic_score($id, $CLASSIC_likelihood, $CLASSIC_impact);

        // Display an alert
        set_alert(true, "good", "The scoring method has been successfully changed to Classic.");
    }
    // If the current scoring method was changed to CVSS
    else if (isset($_GET['scoring_method']) && $_GET['scoring_method'] == 2 && $access)
    {
        // Set the new scoring method
        $scoring_method = change_scoring_method($id, "2");

        // Update the cvss score
        $calculated_risk = update_cvss_score($id, $AccessVector, $AccessComplexity, $Authentication, $ConfImpact, $IntegImpact, $AvailImpact, $Exploitability, $RemediationLevel, $ReportConfidence, $CollateralDamagePotential, $TargetDistribution, $ConfidentialityRequirement, $IntegrityRequirement, $AvailabilityRequirement);

        // Display an alert
        set_alert(true, "good", "The scoring method has been successfully changed to CVSS.");
    }
    // If the current scoring method was changed to DREAD
    else if (isset($_GET['scoring_method']) && $_GET['scoring_method'] == 3 && $access)
    {
        // Set the new scoring method
        $scoring_method = change_scoring_method($id, "3");

        // Update the dread score
        $calculated_risk = update_dread_score($id, $DREADDamagePotential, $DREADReproducibility, $DREADExploitability, $DREADAffectedUsers, $DREADDiscoverability);

        // Display an alert
        set_alert(true, "good", "The scoring method has been successfully changed to DREAD.");
    }
    // If the current scoring method was changed to OWASP
    else if (isset($_GET['scoring_method']) && $_GET['scoring_method'] == 4 && $access)
    {
        // Set the new scoring method
        $scoring_method = change_scoring_method($id, "4");

        // Update the owasp score
        $calculated_risk = update_owasp_score($id, $OWASPSkillLevel, $OWASPMotive, $OWASPOpportunity, $OWASPSize, $OWASPEaseOfDiscovery, $OWASPEaseOfExploit, $OWASPAwareness, $OWASPIntrusionDetection, $OWASPLossOfConfidentiality, $OWASPLossOfIntegrity, $OWASPLossOfAvailability, $OWASPLossOfAccountability, $OWASPFinancialDamage, $OWASPReputationDamage, $OWASPNonCompliance, $OWASPPrivacyViolation);

        // Display an alert
        set_alert(true, "good", "The scoring method has been successfully changed to OWASP.");
    }
    // If the current scoring method was changed to Custom
    else if (isset($_GET['scoring_method']) && $_GET['scoring_method'] == 5 && $access)
    {
        // Set the new scoring method
        $scoring_method = change_scoring_method($id, "5");

        // Update the custom score
        $calculated_risk = update_custom_score($id, $custom);

        // Display an alert
        set_alert(true, "good", "The scoring method has been successfully changed to Custom.");
    }
    // If the current scoring method was changed to Contributing Risk
    else if (isset($_GET['scoring_method']) && $_GET['scoring_method'] == 6 && $access)
    {
        // Set the new scoring method
        $scoring_method = change_scoring_method($id, "6");

        // Update the custom score
        $calculated_risk = update_contributing_risk_score($id, $ContributingLikelihood, $ContributingImpacts);

        // Display an alert
        set_alert(true, "good", "The scoring method has been successfully changed to Contributing Risk.");
    }

    if ($submission_date == "")
    {
        $submission_date = "N/A";
    }
    else $submission_date = format_date($submission_date);

    // Get the mitigation for the risk
    $mitigation = get_mitigation_by_id($id);

    // If a mitigation exists for the risk and the user is allowed to access
    if ($mitigation == true && $access)
    {
        // Set the mitigation values
        $mitigation_date    = format_date($mitigation[0]['submission_date']);
        $planning_strategy  = $mitigation[0]['planning_strategy'];
        $mitigation_effort  = $mitigation[0]['mitigation_effort'];
        $mitigation_cost    = $mitigation[0]['mitigation_cost'];
        $mitigation_owner   = $mitigation[0]['current_mitigation_owner'] ?? 0;
        $mitigation_team    = $mitigation[0]['current_mitigation_team'] ?? '';
        $target_mitigation_owner = $mitigation[0]['target_mitigation_owner'] ?? 0;
        $target_mitigation_team = $mitigation[0]['target_mitigation_team'] ?? '';
        $current_solution   = $mitigation[0]['current_solution'];
        $security_requirements      = $mitigation[0]['security_requirements'];
        $security_recommendations   = $mitigation[0]['security_recommendations'];
        $planning_date      = format_date($mitigation[0]['planning_date']);
        $mitigation_percent = (isset($mitigation[0]['mitigation_percent']) && $mitigation[0]['mitigation_percent'] >= 0 && $mitigation[0]['mitigation_percent'] <= 100) ? $mitigation[0]['mitigation_percent'] : 0;
        $planned_mitigation_percent = (isset($mitigation[0]['planned_mitigation_percent']) && $mitigation[0]['planned_mitigation_percent'] >= 0 && $mitigation[0]['planned_mitigation_percent'] <= 100) ? $mitigation[0]['planned_mitigation_percent'] : 0;
        $mitigation_controls = isset($mitigation[0]['mitigation_controls']) ? $mitigation[0]['mitigation_controls'] : "";
    }
    // Otherwise
    else
    {
        // Set the values to empty
        $mitigation_date    = "";
        $planning_strategy  = "";
        $mitigation_effort  = "";
        $mitigation_cost    = 1;
        $mitigation_owner   = '';
        $mitigation_team    = '';
        $target_mitigation_owner = '';
        $target_mitigation_team = '';
        $current_solution   = "";
        $security_requirements      = "";
        $security_recommendations   = "";
        $planning_date      = "";
        $mitigation_percent = 0;
        $planned_mitigation_percent = 0;
        $mitigation_controls = "";
    }

    // Get the management reviews for the risk
    $mgmt_reviews = get_review_by_id($id);

    // If a mitigation exists for this risk and the user is allowed to access
    if ($mgmt_reviews && $access)
    {
        // Set the mitigation values
        $review_date = $mgmt_reviews[0]['submission_date'];
        $review_date = date(get_default_datetime_format("g:i A T"), strtotime($review_date));

        $review = $mgmt_reviews[0]['review'];
        $review_id = $mgmt_reviews[0]['id'];
        $next_step = $mgmt_reviews[0]['next_step'];

        // If next_review_date_uses setting is Residual Risk.
        if(get_setting('next_review_date_uses') == "ResidualRisk")
        {
            $next_review = next_review($residual_risk_level, risk_parse_input_id($id), $next_review, false, false);
        }
        // If next_review_date_uses setting is Inherent Risk.
        else
        {
            $next_review = next_review($risk_level, risk_parse_input_id($id), $next_review, false, false);
        }

        $reviewer = $mgmt_reviews[0]['reviewer'];
        $comments = $mgmt_reviews[0]['comments'];
    }else
    // Otherwise
    {
        // Set the values to empty
        $review_date = "N/A";
        $review_id = 0;
        $review = "";
        $next_step = "";
        $next_review = "";
        $reviewer = "";
        $comments = "";
    }
//    $default_next_review = get_next_review_default($risk_id);

    global $isAjax;
    $isAjax = true;

    $action = isset($_GET['action']) ? $_GET['action'] : "";
    if (!function_exists('ce_compute_deferral_bootstrap')) {
        require_once realpath(__DIR__ . '/ce_compute_deferral.php');
    }
    ce_compute_deferral_bootstrap((string) $action, (string) $template);
    if (!function_exists('ce_profiler_maybe_start_for_tab')) {
        require_once realpath(__DIR__ . '/ce_profiler.php');
    }
    ce_profiler_maybe_start_for_tab((int) $id, (string) $template, (string) $action);
    if (!function_exists('ce_risk_batch_preload_for_risks')) {
        require_once realpath(__DIR__ . '/ce_risk_data_batch.php');
    }
    $internal_risk_id = risk_parse_input_id($id);
    ob_start();

    include(realpath(__DIR__ . "/../management/partials/{$template}.php"));
    $viewhtml = ob_get_contents();
    ob_end_clean();

    $viewhtml = addCSRTToken($viewhtml);

    if (function_exists('ce_render_safe_reset_request_context')) {
        require_once realpath(__DIR__ . '/ce_render_safe.php');
        ce_render_safe_reset_request_context();
    }

    return $viewhtml;
}

function addCSRTToken($html){

    /****** create csrf token ******/
    $tokens = csrf_get_tokens();
    $name = $GLOBALS['csrf']['input-name'];
    $endslash = $GLOBALS['csrf']['xhtml'] ? ' /' : '';
    $input = "<input type='hidden' name='$name' value=\"$tokens\"$endslash>";

    // If the html already contains the csrf hidden input, do not inject another one.
    // Duplicate __csrf_magic values can cause csrf-magic to reject the request.
    $name_regex = '/name\s*=\s*["\']' . preg_quote($name, '/') . '["\']/i';
    if (preg_match($name_regex, $html)) {
        return $html;
    }
    $html = preg_replace('#(<form[^>]*method\s*=\s*["\']post["\'][^>]*>)#i', '$1' . $input, $html);
    /****** end csrf token ******/

    return $html;
}

/************************************
 * FUNCTION: MANAGEMENT - VIEW RISK HTML*
 ************************************/
function viewriskHtmlForm()
{
    global $lang, $escaper;
    // If the id is not sent
    if (!isset($_GET['id']))
    {
        set_alert(true, "bad", $escaper->escapeHtml($lang['YouNeedToSpecifyAnIdParameter']));

        // Return a JSON response
        json_response(400, get_alert(true), NULL);
    }

    // Test that the ID is a numeric value
    $id = (is_numeric($_GET['id']) ? (int)$_GET['id'] : 0);
    api_guard_risk_view($id);

    $viewhtml = getTabHtml($id, 'viewhtml');
    

    json_response(200, get_alert(true), $viewhtml);
}


/*************************************
 * FUNCTION: MANAGEMENT - REOPEN RISK *
 *************************************/
function reopenForm()
{
    global $lang, $escaper;
    // If the id is not sent
    if (!isset($_GET['id']))
    {
        set_alert(true, "bad", $escaper->escapeHtml($lang['YouNeedToSpecifyAnIdParameter']));

        // Return a JSON response
        json_response(400, get_alert(true), NULL);
    }
    $id = (int) $_GET['id'];
    api_guard_risk_modify($id);

    if (jira_extra()) {
        require_once(realpath(__DIR__ . '/../extras/jira/index.php'));

        $risk_id = risk_parse_input_id($id);
        $metadata = get_risk_issue_association_metadata($risk_id);
        
        if ($metadata && isset($metadata['issue_key'])) {
            $issue_key = $metadata['issue_key'];
            $synchronized_risk_field_values = get_synchronized_risk_field_values($risk_id);

        }
    }

    // Reopen the risk
    reopen_risk($id);

    if (jira_extra() && isset($issue_key) && $issue_key) {

        // check for changes in the risk and create the changelog entries
        jira_update_pending_risk_changes($risk_id, $synchronized_risk_field_values);

        // then synchronize
        jira_push_changes($issue_key, $risk_id);
    }

    $html = getTabHtml($id, 'overview');

    json_response(200, get_alert(true), $html);
}

/*************************************
 * FUNCTION: MANAGEMENT - REOPEN RISK *
 *************************************/
function overviewForm()
{
    global $lang, $escaper;
    // If the id is not sent
    if (!isset($_GET['id']))
    {
        set_alert(true, "bad", $escaper->escapeHtml($lang['YouNeedToSpecifyAnIdParameter']));

        // Return a JSON response
        json_response(400, get_alert(true), NULL);
    }
    $id = (int) $_GET['id'];
    api_guard_risk_view($id);

    $html = getTabHtml($id, 'overview');

    json_response(200, get_alert(true), $html);
}

/*************************************
 * FUNCTION: MANAGEMENT - GET CLOSE RISK HTML*
 *************************************/
function closeriskHtmlForm()
{
    global $lang, $escaper;
    // If the id is not sent
    if (!isset($_GET['id']))
    {
        set_alert(true, "bad", $escaper->escapeHtml($lang['YouNeedToSpecifyAnIdParameter']));

        // Return a JSON response
        json_response(400, get_alert(true), NULL);
    }
    $id = (int) $_GET['id'];
    api_guard_risk_view($id);

    ob_start();
    include(realpath(__DIR__ . '/../management/partials/close.php'));
    $html = ob_get_contents();
    ob_end_clean();

    // Add token to form tag
    $html = addCSRTToken($html);

    json_response(200, get_alert(true), $html);
}

/*************************************
 * FUNCTION: MANAGEMENT - Close RISK *
 *************************************/
function closeriskForm()
{
    global $lang, $escaper;
    // If the id is not sent
    if (!isset($_GET['id']))
    {
        set_alert(true, "bad", $escaper->escapeHtml($lang['YouNeedToSpecifyAnIdParameter']));

        // Return a JSON response
        json_response(400, get_alert(true), NULL);
    }
    $id = $_GET['id'];

    api_guard_risk_close_tab((int) $id);

        $status = "Closed";
        $close_reason = $_POST['close_reason'];
        $note = $_POST['note'];

        if (jira_extra()) {
            require_once(realpath(__DIR__ . '/../extras/jira/index.php'));

            $risk_id = risk_parse_input_id($id);
            $metadata = get_risk_issue_association_metadata($risk_id);
            
            if ($metadata && isset($metadata['issue_key'])) {
                $issue_key = $metadata['issue_key'];
                $synchronized_risk_field_values = get_synchronized_risk_field_values($risk_id);

            }
        }

        // Submit a review
        submit_management_review($id, $status, null, null, $_SESSION['uid'], $note, "0000-00-00", true);

        // Close the risk
        close_risk($id, $_SESSION['uid'], $status, $close_reason, $note);
        
        // Log audit event for risk close (DELETE_RISK equivalent)
        $user_id = $_SESSION['uid'] ?? 0;
        $risk = get_risk_by_id($id);
        $risk_name = $risk ? ($risk['subject'] ?? 'Unknown') : 'Unknown';
        log_risk_deletion($user_id, $id, $risk_name . " (Closed)");

        if (jira_extra() && isset($issue_key) && $issue_key) {

            // check for changes in the risk and create the changelog entries
            jira_update_pending_risk_changes($risk_id, $synchronized_risk_field_values);

            // then synchronize
            jira_push_changes($issue_key, $risk_id);
        }

        // Display an alert
        set_alert(true, "good", "Your risk has now been marked as closed.");

        $viewhtml = getTabHtml($id, 'viewhtml');

        json_response(200, get_alert(true), $viewhtml);

}

/*************************************
 * FUNCTION: MANAGEMENT - Add/Update Target Risk (separate action from Mitigation)
 *************************************/
function saveTargetRiskForm()
{
    if (!function_exists('log_deprecated_api_usage')) {
        require_once realpath(__DIR__ . '/risk_treatment_audit.php');
    }
    log_deprecated_api_usage('saveTargetRisk');

    global $lang, $escaper;
    set_alert(true, 'bad', $escaper->escapeHtml($lang['TreatmentApiRemoved'] ?? 'This endpoint was removed. Use /api/management/risk/treatment/saveStrategy, saveTarget, or saveControls.'));
    if (!headers_sent()) {
        header('X-Strategy-Driven: required');
    }
    json_response(410, get_alert(true), ['error' => 'Endpoint removed. Use treatment saveStrategy, saveTarget, saveControls.']);
}



/*************************************
 * FUNCTION: MANAGEMENT - Get Details *
 *************************************/
function editdetailsForm()
{
    global $lang, $escaper;

    // If the id is not sent
    if (!isset($_GET['id']))
    {
        set_alert(true, "bad", $escaper->escapeHtml($lang['YouNeedToSpecifyAnIdParameter']));

        // Return a JSON response
        json_response(400, get_alert(true), NULL);
    }
    $id = (int) $_GET['id'];
    api_guard_risk_view($id);

    $action = isset($_GET['action']) ? (string) $_GET['action'] : '';
    $pane_param = isset($_GET['pane']) ? (string) $_GET['pane'] : '';

    $edit_action_panes = [
        'editdetail' => 'details',
        'editmitigation' => 'mitigation',
        'edittargetrisk' => 'target_risk',
        'editreview' => 'review',
    ];

    if ($action !== '' && isset($edit_action_panes[$action])) {
        $pane = $edit_action_panes[$action];
        try {
            $html = getRiskTabPaneHtml($id, $pane);
        } catch (\Throwable $e) {
            error_log('[editdetailsForm] action=' . $action . ' risk id=' . $id . ': ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
            json_response(500, 'Internal error: ' . $e->getMessage(), null);
            return;
        }
        json_response(200, get_alert(true), [
            'partial' => true,
            'pane' => $pane,
            'html' => $html,
        ]);
        return;
    }

    $allowed_panes = ['details', 'mitigation', 'target_risk', 'review'];
    if ($pane_param !== '' && in_array($pane_param, $allowed_panes, true)) {
        $_GET['tab'] = $pane_param;
        try {
            $html = getRiskTabPaneHtml($id, $pane_param);
        } catch (\Throwable $e) {
            error_log('[editdetailsForm] pane=' . $pane_param . ' risk id=' . $id . ': ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
            json_response(500, 'Internal error: ' . $e->getMessage(), null);
            return;
        }
        json_response(200, get_alert(true), [
            'partial' => true,
            'pane' => $pane_param,
            'html' => $html,
        ]);
        return;
    }

    try {
        $html = getTabHtml($id, 'details');
    } catch (\Throwable $e) {
        error_log('[editdetailsForm] Uncaught error rendering risk id=' . $id . ': ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
        json_response(500, 'Internal error: ' . $e->getMessage(), null);
        return;
    }

    json_response(200, get_alert(true), $html);
}

/*************************************
 * FUNCTION: MANAGEMENT - Risk audit trail HTML (lazy tab load) *
 *************************************/
function riskViewAuditTrailForm()
{
    global $lang, $escaper;

    if (!isset($_GET['id'])) {
        set_alert(true, "bad", $escaper->escapeHtml($lang['YouNeedToSpecifyAnIdParameter']));
        json_response(400, get_alert(true), null);
    }

    $id = (int) $_GET['id'];
    api_guard_risk_view($id);

    ob_start();
    if (risk_is_valid_display_risk_id($id)) {
        get_audit_trail_html($id, 36500, ['risk', 'jira']);
    }
    $html = ob_get_clean();

    json_response(200, get_alert(true), $html);
}

/*************************************
 * FUNCTION: MANAGEMENT - Score over time HTML (lazy tab load) *
 *************************************/
function riskViewScoreOvertimeForm()
{
    global $lang, $escaper;

    if (!isset($_GET['id'])) {
        set_alert(true, "bad", $escaper->escapeHtml($lang['YouNeedToSpecifyAnIdParameter']));
        json_response(400, get_alert(true), null);
    }

    $id = (int) $_GET['id'];
    api_guard_risk_view($id);

    ob_start();
    include(realpath(__DIR__ . '/../management/partials/score-overtime.php'));
    $html = ob_get_clean();

    json_response(200, get_alert(true), $html);
}

/**********************************************
 * FUNCTION: MANAGEMENT - Get All Review HTML *
 **********************************************/
function viewAllReviewsForm()
{
    global $lang, $escaper;

    // If the id is not sent
    if (!isset($_GET['id']))
    {
        set_alert(true, "bad", $escaper->escapeHtml($lang['YouNeedToSpecifyAnIdParameter']));

        // Return a JSON response
        json_response(400, get_alert(true), NULL);
    }
    $id = (int) $_GET['id'];
    api_guard_risk_view($id);

    $html = getTabHtml($id, 'review');

    json_response(200, get_alert(true), $html);
}

/*************************************
 * FUNCTION: MANAGEMENT - Update Details *
 *************************************/
function saveDetailsForm()
{
    global $lang, $escaper;

    // If the id is not sent
    if (!isset($_GET['id']))
    {
        set_alert(true, "bad", $escaper->escapeHtml($lang['YouNeedToSpecifyAnIdParameter']));

        // Return a JSON response
        json_response(400, get_alert(true), NULL);
    }

    $id = (int) $_GET['id'];
    api_guard_risk_modify($id);

    if (!function_exists('risk_versions_schema_ready') || !risk_versions_schema_ready()) {
        $lock_message = risk_approval_guard_edit_or_fail($id);
        if ($lock_message !== null) {
            set_alert(true, 'bad', $escaper->escapeHtml($lock_message));
            json_response(403, get_alert(true), null);
        }
    }

        $risk_id = risk_parse_input_id($id);

        if (jira_extra()) {
            require_once(realpath(__DIR__ . '/../extras/jira/index.php'));
            $issue_key = isset($_POST['jira_issue_key'])?strtoupper(trim($_POST['jira_issue_key'])):"";
            if ($issue_key && !jira_validate_issue_key($issue_key, $risk_id)) {
                json_response(400, get_alert(true), NULL);
                return;
            }

            $synchronized_risk_field_values = get_synchronized_risk_field_values($risk_id);
        }

        $error = update_risk($id);

        // Save classic (inherent) scoring only when Details tab submits scoring_method=1
        // This keeps Save Details scoped (no CVSS/DREAD/OWASP/custom updates), while allowing
        // CLASSIC_likelihood / CLASSIC_impact to persist when edited in the Details tab.
        $scoring_method = get_param("post", "scoring_method", false);
        if ($scoring_method !== false && (int)$scoring_method === 1)
        {
            $CLASSIC_likelihood = (int)get_param("post", "likelihood", 0);
            $CLASSIC_impact = (int)get_param("post", "impact", 0);

            // Only attempt to save if both values are present and non-zero.
            // (Classic scoring tables are 1..N; treating 0 as missing)
            if ($CLASSIC_likelihood > 0 && $CLASSIC_impact > 0)
            {
                update_risk_scoring(
                    $id,
                    1,
                    $CLASSIC_likelihood,
                    $CLASSIC_impact,
                    // Defaults for unused params in classic branch
                    'N', 'L', 'N', 'C', 'C', 'C',
                    'ND', 'ND', 'ND', 'ND', 'ND',
                    'ND', 'ND', 'ND',
                    10, 10, 10, 10, 10,
                    10, 10, 10, 10,
                    10, 10, 10, 10,
                    10, 10, 10, 10,
                    10, 10, 10, 10,
                    10, 10, 10, 10,
                    (float)get_setting("default_risk_score"),
                    "",
                    []
                );
            }
        }

        if (function_exists('risk_version_submit_sync_from_live')) {
            $uid = isset($_SESSION['uid']) ? (int) $_SESSION['uid'] : 0;
            risk_version_submit_sync_from_live($risk_id, $uid, 'Details form saved');
        }

        $risk = get_risk_by_id($id);


        // If the jira extra is activated and after saving the issue_key
        // there's a jira issue associated to the risk
        if (jira_extra() && jira_update_risk_issue_connection($risk_id, $issue_key, false)) {

            // check for changes in the risk and create the changelog entries
            jira_update_pending_risk_changes($risk_id, $synchronized_risk_field_values);

            // then synchronize
            jira_push_changes($issue_key, $risk_id);
        }
        if ($error == 1)
        {
          // Display an alert
          set_alert(true, "good", "The risk has been successfully modified.");
        }
        else
        {
          // Display an alert
          set_alert(true, "bad", $error);
        }


        $html = getTabHtml($id, 'details');

        ob_start();
        view_score_html(
            $id,
            (isset($risk[0]['calculated_risk']) ? $risk[0]['calculated_risk'] : 0),
            0,
            (isset($risk[0]['current_risk']) ? $risk[0]['current_risk'] : null),
            (isset($risk[0]['residual_risk_new']) ? $risk[0]['residual_risk_new'] : null)
        );
        $score_wrapper_html = ob_get_contents();
        ob_end_clean();

        $data = [
            'score_wrapper_html' => $score_wrapper_html,
            'score_explain_html' => view_score_explain_html((int) $id),
            'html' => $html,
        ];

        json_response(200, get_alert(true), $data);

}

/*************************************
 * FUNCTION: MANAGEMENT - Add/Update Mitigation *
 *************************************/
function saveMitigationForm()
{
    global $lang, $escaper;

    // If the id is not sent
    if (!isset($_GET['id']))
    {
        set_alert(true, "bad", $escaper->escapeHtml($lang['YouNeedToSpecifyAnIdParameter']));

        // Return a JSON response
        json_response(400, get_alert(true), NULL);
        return;
    }

    $id = (int) $_GET['id'];
    api_guard_risk_mitigation_tab($id);

    $internal_risk_id = risk_parse_input_id($id);
    if (!function_exists('risk_calculation_method_is_ce_based')) {
        require_once realpath(__DIR__ . '/risk_import_mode.php');
    }
    $ce_based_scoring = $internal_risk_id > 0 && risk_calculation_method_is_ce_based($internal_risk_id);

    if (!function_exists('ce_ownership_validate_current_mitigation_save')) {
        require_once realpath(__DIR__ . '/ce_ownership_validation.php');
    }
    $ownership_check = ce_ownership_validate_current_mitigation_save($id, $_POST);
    if (!$ownership_check['valid']) {
        set_alert(true, 'bad', implode(' ', $ownership_check['errors']));
        json_response(400, get_alert(true), null);
        return;
    }

    // Enforce Mitigation-tab-only persistence: whitelist allowed fields
        // Mitigation Effort, Mitigation Cost, Mitigation Percent, Current Solution,
        // Mitigation Controls, CE (ce_current), Current Mitigation Owner/Team.
        // Current L/I are updated via reassessRisk (LI_BASED only).
        $mitigation_post = [];
        $allowed_keys = [
            'mitigation_effort',
            'mitigation_cost',
            'mitigation_percent',
            'current_solution',
            'mitigation_controls',
            'ce_current',
            'current_mitigation_owner',
            'current_mitigation_team',
        ];
        foreach ($allowed_keys as $k) {
            if (array_key_exists($k, $_POST)) {
                $mitigation_post[$k] = $_POST[$k];
            }
        }
        if (function_exists('ownership_apply_team_post_to_payload')) {
            require_once realpath(__DIR__ . '/ce_ownership.php');
            ownership_apply_team_post_to_payload($_POST, $mitigation_post, CE_OWNERSHIP_LIFECYCLE_CURRENT);
        }

        $ce_current_save = !empty($_POST['ce_current']) && is_array($_POST['ce_current']);

        if (!function_exists('resolve_mitigation_id_for_risk')) {
            require_once realpath(__DIR__ . '/functions.php');
        }
        $mitigation_id = resolve_mitigation_id_for_risk($id);

        // If we don't yet have a mitigation
        if (!$mitigation_id)
        {
            $status = "Mitigation Planned";
            // Submit mitigation and get the mitigation date back
            $error = submit_mitigation($id, $status, $mitigation_post, false, false);
        }
        else
        {
            // Update mitigation and get the mitigation date back
            $error = update_mitigation($id, $mitigation_post, false);
        }

        if (!function_exists('ce_mitigation_skip_legacy_assessment_writes')) {
            require_once realpath(__DIR__ . '/ce_mitigation_controls_ui.php');
        }
        if (!ce_mitigation_skip_legacy_assessment_writes()) {
            if ($ce_based_scoring && $ce_current_save && function_exists('recalculate_current_risk_and_residual_risk_new')) {
                recalculate_current_risk_and_residual_risk_new($id, false);
            }
        }

        if ($error == 1 && $internal_risk_id > 0) {
            if (!function_exists('risk_apply_reassessment_from_post')) {
                require_once realpath(__DIR__ . '/risk_reassessment.php');
            }
            $reassess_result = risk_apply_reassessment_from_post($internal_risk_id, $_POST);
            if ($reassess_result !== true) {
                set_alert(true, 'bad', $reassess_result);
                json_response(400, get_alert(true), null);
                return;
            }
        }

        if (function_exists('risk_version_submit_flush_queued_syncs')) {
            require_once realpath(__DIR__ . '/risk_version_submit.php');
            risk_version_submit_flush_queued_syncs();
        }

        $risk = get_risk_by_id($id);

        $html = getTabHtml($id, 'details');

        $mitigation_percent = isset($mitigation_post['mitigation_percent']) ? (int)$mitigation_post['mitigation_percent'] : 0;

        ob_start();
        view_score_html(
            $id,
            $risk[0]['calculated_risk'],
            $mitigation_percent,
            false,
            false,
            (isset($risk[0]['current_risk']) ? $risk[0]['current_risk'] : null),
            (isset($risk[0]['residual_risk_new']) ? $risk[0]['residual_risk_new'] : null)
        );
        $score_wrapper_html = ob_get_contents();
        ob_end_clean();

        // Calculate residual risk score
        $data = [
            'score_wrapper_html' => $score_wrapper_html,
            'score_explain_html' => view_score_explain_html((int) $id),
            'html' => $html,
        ];
        if ($error == 1)
        {
          // Display an alert
          set_alert(true, "good", "The Mitigation has been successfully modified.");
        }
        else
        {
          // Display an alert
          set_alert(true, "bad", $error);
        }

        json_response(200, get_alert(true), $data);
}

/*************************************
 * FUNCTION: REASSESS RISK (LI_BASED) *
 *************************************/
function reassessRiskForm()
{
    global $lang, $escaper;

    if (!isset($_GET['id'])) {
        set_alert(true, 'bad', $escaper->escapeHtml($lang['YouNeedToSpecifyAnIdParameter']));
        json_response(400, get_alert(true), null);
        return;
    }

    $id = (int) $_GET['id'];
    api_guard_risk_mitigation_tab($id);
    $internal_risk_id = risk_parse_input_id($id);

    if (!function_exists('risk_reassess')) {
        require_once realpath(__DIR__ . '/risk_reassessment.php');
    }

    $likelihood = isset($_POST['current_likelihood']) ? (int) $_POST['current_likelihood'] : 0;
    $impact = isset($_POST['current_impact']) ? (int) $_POST['current_impact'] : 0;
    $reason = isset($_POST['reassessment_reason']) ? trim((string) $_POST['reassessment_reason']) : '';

    $result = risk_apply_reassessment_from_post($internal_risk_id, [
        'current_likelihood' => $likelihood,
        'current_impact' => $impact,
        'reassessment_reason' => $reason,
    ]);
    if ($result !== true) {
        set_alert(true, 'bad', $result);
        json_response(400, get_alert(true), null);
        return;
    }

    $risk = get_risk_by_id($id);
    $html = getTabHtml($id, 'details');
    $mitigation_percent = isset($risk[0]['mitigation_percent']) ? (int) $risk[0]['mitigation_percent'] : 0;

    ob_start();
    view_score_html(
        $id,
        $risk[0]['calculated_risk'],
        $mitigation_percent,
        false,
        false,
        (isset($risk[0]['current_risk']) ? $risk[0]['current_risk'] : null),
        (isset($risk[0]['residual_risk_new']) ? $risk[0]['residual_risk_new'] : null)
    );
    $score_wrapper_html = ob_get_contents();
    ob_end_clean();

    set_alert(true, 'good', $lang['RiskReassessedSuccessfully'] ?? 'Risk reassessed successfully.');
    json_response(200, get_alert(true), [
        'score_wrapper_html' => $score_wrapper_html,
        'score_explain_html' => view_score_explain_html((int) $id),
        'html' => $html,
    ]);
}

/*************************************
 * FUNCTION: MANAGEMENT - Add/Update Review *
 *************************************/
function saveReviewForm()
{
    global $lang;

    // If the id is not sent
    if (!isset($_GET['id']))
    {
        set_alert(true, "bad", $lang['YouNeedToSpecifyAnIdParameter']);

        // Return a JSON response
        json_response(400, get_alert(true), NULL);
        return;
    }

    $id = (int) $_GET['id'];
    api_guard_risk_review_tab($id);

    // Get the risk by risk id
    $risk = get_risk_by_id($id);

    // If a risk was returned
    if (count($risk) != 0)
    {
	// Check that the user has permission to review this risk level
	$review = check_review_permission_by_risk_id($id);

	// If the user has permission to review
	if ($review)
	{
            $status = "Mgmt Reviewed";
            $review = (int)get_param("POST", 'review');
            $next_step = (int)get_param("POST", 'next_step');
            $reviewer = $_SESSION['uid'];
            $comments = get_param("POST", 'comments');
            $custom_date = get_param("POST", 'custom_date');

            if ($custom_date == "yes")
            {
                $custom_review = get_param("POST", 'next_review');

                // Check the date format
                if (!validate_date($custom_review, get_default_date_format()))
                {
                    $custom_review = "0000-00-00";
                }
                // Otherwise, set the proper format for submitting to the database
                else
                {
                    $custom_review = get_standard_date_from_default_format($custom_review);
                }
            }
            else {
                $risk_id = (int)$risk[0]['id'];

                // If next_review_date_uses setting is Residual Risk.
                if(get_setting('next_review_date_uses') == "ResidualRisk")
                {
                    $custom_review = next_review_by_score(
                        $risk[0]['residual_risk'],
                        $risk[0]['target_impact'] ?? $risk[0]['CLASSIC_impact'] ?? null,
                        $risk[0]['target_likelihood'] ?? $risk[0]['CLASSIC_likelihood'] ?? null
                    );
                }
                // If next_review_date_uses setting is Inherent Risk.
                else
                {
                    $custom_review = next_review_by_score(
                        $risk[0]['calculated_risk'],
                        $risk[0]['CLASSIC_impact'] ?? null,
                        $risk[0]['CLASSIC_likelihood'] ?? null
                    );
                }

                $custom_review = get_standard_date_from_default_format($custom_review);
            }

            submit_management_review($id, $status, $review, $next_step, $reviewer, $comments, $custom_review);
            set_alert(true, "good", $lang['SavedSuccess']);

            if ($next_step == 2) {
                $project = get_param("POST", 'project', 0);
                $prefix = 'new-projval-prfx-';
                if (startsWith($project, $prefix)) {//It's a new project's name
                    $name = substr($project, strlen($prefix));
                    if (rbac_api_can('add_projects')) {
                        $project = add_name("projects", try_encrypt($name));
                        set_alert(true, "good", $lang['SuccessCreateProject']);
                    } else {
                        set_alert(true, "bad", $lang['NoAddProjectPermission']);
                    }
                }

                if (ctype_digit((string)$project)) {
                    update_risk_project((int)$project, risk_parse_input_id($id));
                    set_alert(true, "good", $lang['SuccessSetProject']);
                } else if(strlen($project)){
                    set_alert(true, "bad", $lang['ThereWasAProblemWithAddingTheProject']);
                }
            }

	    $html = getTabHtml($id, 'details');

	    json_response(200, get_alert(true), $html);
        }
	else
	{
            // Display an alert
            set_alert(true, "bad", "You do not have permission to review risks at this risk level.  Any reviews that you attempt to submit will not be recorded.  Please contact an administrator if you feel that you have reached this message in error.");
	}
    }else{

        set_alert(true, "bad", $lang['RiskUpdatePermissionMessage']);

        // Return a JSON response
        json_response(400, get_alert(true), NULL);
    }


}

/*************************************
 * FUNCTION: MANAGEMENT - GET CHAGNE STATUS HTML*
 *************************************/
function changestatusForm()
{
    global $lang, $escaper;

    // If the id is not sent
    if (!isset($_GET['id']))
    {
        set_alert(true, "bad", $escaper->escapeHtml($lang['YouNeedToSpecifyAnIdParameter']));

        // Return a JSON response
        json_response(400, get_alert(true), NULL);
    }

    $id = (int) $_GET['id'];
    api_guard_risk_view($id);

    ob_start();
    include(realpath(__DIR__ . '/../management/partials/changestatus.php'));
    $html = ob_get_contents();
    ob_end_clean();

    // Add token to form tag
    $html = addCSRTToken($html);

    json_response(200, get_alert(true), $html);
}

/*************************************
 * FUNCTION: MANAGEMENT - UPDATE STATUS *
 *************************************/
function updateStatusForm()
{
    global $lang, $escaper;

    // If the id is not sent
    if (!isset($_GET['id']))
    {
        set_alert(true, "bad", $escaper->escapeHtml($lang['YouNeedToSpecifyAnIdParameter']));

        // Return a JSON response
        json_response(400, get_alert(true), NULL);
    }
    $id = (int) $_GET['id'];
    api_guard_risk_modify($id);

        $status_id = (int)$_POST['status'];

        // Get the name associated with the status
        $status = get_name_by_value("status", $status_id);

        // Check that the id is a numeric value
        if (is_numeric($id)) {
            if (jira_extra()) {
                require_once(realpath(__DIR__ . '/../extras/jira/index.php'));

                $risk_id = risk_parse_input_id($id);
                $metadata = get_risk_issue_association_metadata($risk_id);

                if ($metadata && isset($metadata['issue_key'])) {
                    $issue_key = $metadata['issue_key'];
                    $synchronized_risk_field_values = get_synchronized_risk_field_values($risk_id);
                }
            }

            // Update the status of the risk
            update_risk_status($id, $status);

            if (jira_extra() && isset($issue_key) && $issue_key) {

                // check for changes in the risk and create the changelog entries
                jira_update_pending_risk_changes($risk_id, $synchronized_risk_field_values);

                // then synchronize
                jira_push_changes($issue_key, $risk_id);
            }
        }

        $html = getTabHtml($id, 'viewhtml');

        json_response(200, get_alert(true), $html);

}

/********************************************************
 * FUNCTION: MANAGEMENT - GET MARK AS UNMITIGATION HTML *
 ********************************************************/
function markUnmitigationForm()
{

    global $lang, $escaper;

    // If the id is not sent
    if (!isset($_GET['id']))
    {
        set_alert(true, "bad", $escaper->escapeHtml($lang['YouNeedToSpecifyAnIdParameter']));

        // Return a JSON response
        json_response(400, get_alert(true), NULL);
    }

    $id = (int) $_GET['id'];
    api_guard_risk_view($id);

    ob_start();
    include(realpath(__DIR__ . '/../management/partials/unmitigation.php'));
    $html = ob_get_contents();
    ob_end_clean();

    // Add token to form tag
    $html = addCSRTToken($html);

    json_response(200, get_alert(true), $html);
}

/***************************************************
 * FUNCTION: MANAGEMENT - UPDATE UNMITIGATION RISK *
 ***************************************************/
function saveMarkUnmitigationForm()
{
    global $lang, $escaper;

    // If the id is not sent
    if (!isset($_GET['id']))
    {
        set_alert(true, "bad", $escaper->escapeHtml($lang['YouNeedToSpecifyAnIdParameter']));

        // Return a JSON response
        json_response(400, get_alert(true), NULL);
    }
    $id = (int) $_GET['id'];
    api_guard_risk_mitigation_tab($id);

        $risk = get_risk_by_id($id);
        if (count($risk) != 0){
            $mitigation_id = $risk[0]['mitigation_id'];
        }else{
            $mitigation_id = "";
        }

        if ($mitigation_id)
        {
            // Submit Unmitigation
            $error = submit_unmitigation($id);
        }
        else
        {
            $error = "There is no Mitigation."; 
        }
        if ($error == 1)
        {
          // Display an alert
          set_alert(true, "good", "The Mitigation has been successfully deleted.");
        }
        else
        {
          // Display an alert
          set_alert(true, "bad", $error);
        }

        $html = getTabHtml($id, 'viewhtml');

        json_response(200, get_alert(true), $html);

}

/****************************************************
 * FUNCTION: MANAGEMENT - GET MARK AS UNREVIEW HTML *
 ****************************************************/
function markUnreviewForm()
{

    global $lang, $escaper;

    // If the id is not sent
    if (!isset($_GET['id']))
    {
        set_alert(true, "bad", $escaper->escapeHtml($lang['YouNeedToSpecifyAnIdParameter']));

        // Return a JSON response
        json_response(400, get_alert(true), NULL);
    }

    $id = (int) $_GET['id'];
    api_guard_risk_view($id);

    ob_start();
    include(realpath(__DIR__ . '/../management/partials/unreview.php'));
    $html = ob_get_contents();
    ob_end_clean();

    // Add token to form tag
    $html = addCSRTToken($html);

    json_response(200, get_alert(true), $html);
}
/***********************************************
 * FUNCTION: MANAGEMENT - UPDATE UNREVIEW RISK *
 ***********************************************/
function saveMarkUnreviewForm()
{
    global $lang, $escaper;

    // If the id is not sent
    if (!isset($_GET['id']))
    {
        set_alert(true, "bad", $escaper->escapeHtml($lang['YouNeedToSpecifyAnIdParameter']));

        // Return a JSON response
        json_response(400, get_alert(true), NULL);
    }
    $id = (int) $_GET['id'];
    api_guard_risk_review_tab($id);
    $risk = get_risk_by_id($id);

    // If a risk was returned
    if (count($risk) != 0)
    {
        // Check that the user has permission to review this risk level
        $review = check_review_permission_by_risk_id($id);

        // If the user has permission to review
        if ($review)
        {
            submit_management_unreview($id);
            set_alert(true, "good", $lang['SavedSuccess']);

            $html = getTabHtml($id, 'viewhtml');

            json_response(200, get_alert(true), $html);
        }
        else
        {
                // Display an alert
                set_alert(true, "bad", "You do not have permission to review risks at this risk level.  Any reviews that you attempt to submit will not be recorded.  Please contact an administrator if you feel that you have reached this message in error.");
        }
    }else{

        set_alert(true, "bad", $lang['RiskUpdatePermissionMessage']);

        // Return a JSON response
        json_response(400, get_alert(true), NULL);
    }
}

/*****************************************
 * FUNCTION: MANAGEMENT - SCORING ACTION *
 ****************************************/
function scoreactionForm()
{
    global $lang, $escaper;

    // If the id is not sent
    if (!isset($_GET['id']))
    {
        set_alert(true, "bad", $escaper->escapeHtml($lang['YouNeedToSpecifyAnIdParameter']));

        // Return a JSON response
        json_response(400, get_alert(true), NULL);
    }
    $id = (int) $_GET['id'];
    api_guard_risk_view($id);

    $html = getTabHtml($id, 'score-overview');

    json_response(200, get_alert(true), $html);
}

/*****************************************
 * FUNCTION: MANAGEMENT - UPDATE SUBJECT*
 ****************************************/
function saveSubjectForm()
{
    global $lang, $escaper;

    // If the id is not sent
    if (!isset($_GET['id']))
    {
        set_alert(true, "bad", $escaper->escapeHtml($lang['YouNeedToSpecifyAnIdParameter']));

        // Return a JSON response
        json_response(400, get_alert(true), NULL);
    }
    $id = (int) $_GET['id'];
    api_guard_risk_modify($id);

        $new_subject = $_POST['subject'];
        if (trim($new_subject) != '')
        {
            if (jira_extra()) {
                require_once(realpath(__DIR__ . '/../extras/jira/index.php'));

                $risk_id = risk_parse_input_id($id);
                $metadata = get_risk_issue_association_metadata($risk_id);
                
                if ($metadata && isset($metadata['issue_key'])) {
                    $issue_key = $metadata['issue_key'];
                    $synchronized_risk_field_values = get_synchronized_risk_field_values($risk_id);

                }
            }

            // Limit the subject's length
            $maxlength = (int)get_setting('maximum_risk_subject_length', 300);
            if (strlen($new_subject) > $maxlength) {
                set_alert(true, "bad", _lang('RiskSubjectTruncated', ['limit' => $maxlength]));
                $new_subject = substr($new_subject, 0, $maxlength);
            }

            $subject = try_encrypt($new_subject);
            update_risk_subject($id, $subject);

            if (jira_extra() && isset($issue_key) && $issue_key) {

                // check for changes in the risk and create the changelog entries
                jira_update_pending_risk_changes($risk_id, $synchronized_risk_field_values);

                // then synchronize
                jira_push_changes($issue_key, $risk_id);
            }
            set_alert(true, "good", "The subject has been successfully modified.");
        } else {
            set_alert(true, "bad", "The subject of a risk cannot be empty.");
            json_response(400, get_alert(true), NULL);

        }

        $html = getTabHtml($id, 'overview');

        json_response(200, get_alert(true), $html);

}

/*****************************************
 * FUNCTION: MANAGEMENT - UPDATE COMMENT*
 ****************************************/
function saveCommentForm()
{
    global $escaper, $lang;
    
    // If the id is not sent
    if (!isset($_GET['id']))
    {
        set_alert(true, "bad", $escaper->escapeHtml($lang['YouNeedToSpecifyAnIdParameter']));

        // Return a JSON response
        json_response(400, get_alert(true), NULL);
    }
    $id = (int) $_GET['id'];
    api_guard_risk_comment_tab($id);

        $comment = $_POST['comment'];

        if($comment == null){
            set_alert(true, "bad", $escaper->escapeHtml($lang['CommentRiskRequired']));

            // Return a JSON response
            json_response(400, get_alert(true), NULL);

        }

        if($comment != null){
            // Add the comment
            add_comment($id, $_SESSION['uid'], $comment);
        }
    $html = getTabHtml($id, 'comments-list');

    json_response(200, get_alert(true), $html);
}

/********************************************
 * FUNCTION: MANAGEMENT - Accept Mitigation *
 ********************************************/
function acceptMitigationForm()
{
    global $lang, $escaper;

    if (!isset($_GET['id']))
    {
        set_alert(true, "bad", $escaper->escapeHtml($lang['YouNeedToSpecifyAnIdParameter']));

        json_response(400, get_alert(true), NULL);
        return;
    }

    $id = (int) $_GET['id'];
    api_guard_risk_accept_mitigation($id);

    $accept = (int) $_POST['accept'];

    accept_mitigation_by_risk_id($id, $accept);

    $message = view_accepted_mitigations($id);

    $data = array("accept_mitigation_text" => $message);

    json_response(200, get_alert(true), $data);
}

/*************************************
 * FUNCTION: MANAGEMENT - Save Scores*
 *************************************/
function saveScoreForm()
{
    global $lang, $escaper;
    
    // If the id is not sent
    if (!isset($_GET['id']))
    {
        set_alert(true, "bad", $escaper->escapeHtml($lang['YouNeedToSpecifyAnIdParameter']));

        // Return a JSON response
        json_response(400, get_alert(true), NULL);
    }

    $id = (int) $_GET['id'];
    api_guard_risk_modify($id);

    $action = isset($_GET['action']) ? $_GET['action'] : "";

    switch($action){
        case "update_custom":
            $custom = (float)$_POST['Custom'];
            update_custom_score($id, $custom);
        break;

        case "update_classic":
            $CLASSIC_likelihood = (int)$_POST['likelihood'];
            $CLASSIC_impact = (int)$_POST['impact'];

            // Update the inherent (classic) risk scoring only
            update_classic_score($id, $CLASSIC_likelihood, $CLASSIC_impact);
        break;

        case "update_cvss":
            $AccessVector = $_POST['AccessVector'];
            $AccessComplexity = $_POST['AccessComplexity'];
            $Authentication = $_POST['Authentication'];
            $ConfImpact = $_POST['ConfImpact'];
            $IntegImpact = $_POST['IntegImpact'];
            $AvailImpact = $_POST['AvailImpact'];
            $Exploitability = $_POST['Exploitability'];
            $RemediationLevel = $_POST['RemediationLevel'];
            $ReportConfidence = $_POST['ReportConfidence'];
            $CollateralDamagePotential = $_POST['CollateralDamagePotential'];
            $TargetDistribution = $_POST['TargetDistribution'];
            $ConfidentialityRequirement = $_POST['ConfidentialityRequirement'];
            $IntegrityRequirement = $_POST['IntegrityRequirement'];
            $AvailabilityRequirement = $_POST['AvailabilityRequirement'];

            // Update the risk scoring
            update_cvss_score($id, $AccessVector, $AccessComplexity, $Authentication, $ConfImpact, $IntegImpact, $AvailImpact, $Exploitability, $RemediationLevel, $ReportConfidence, $CollateralDamagePotential, $TargetDistribution, $ConfidentialityRequirement, $IntegrityRequirement, $AvailabilityRequirement);
        break;

        case "update_dread":
            $DREADDamagePotential = (int)$_POST['DamagePotential'];
            $DREADReproducibility = (int)$_POST['Reproducibility'];
            $DREADExploitability = (int)$_POST['Exploitability'];
            $DREADAffectedUsers = (int)$_POST['AffectedUsers'];
            $DREADDiscoverability = (int)$_POST['Discoverability'];

            // Update the risk scoring
            update_dread_score($id, $DREADDamagePotential, $DREADReproducibility, $DREADExploitability, $DREADAffectedUsers, $DREADDiscoverability);
        break;

        case "update_owasp":
            $OWASPSkillLevel = (int)$_POST['SkillLevel'];
            $OWASPMotive = (int)$_POST['Motive'];
            $OWASPOpportunity = (int)$_POST['Opportunity'];
            $OWASPSize = (int)$_POST['Size'];
            $OWASPEaseOfDiscovery = (int)$_POST['EaseOfDiscovery'];
            $OWASPEaseOfExploit = (int)$_POST['EaseOfExploit'];
            $OWASPAwareness = (int)$_POST['Awareness'];
            $OWASPIntrusionDetection = (int)$_POST['IntrusionDetection'];
            $OWASPLossOfConfidentiality = (int)$_POST['LossOfConfidentiality'];
            $OWASPLossOfIntegrity = (int)$_POST['LossOfIntegrity'];
            $OWASPLossOfAvailability = (int)$_POST['LossOfAvailability'];
            $OWASPLossOfAccountability = (int)$_POST['LossOfAccountability'];
            $OWASPFinancialDamage = (int)$_POST['FinancialDamage'];
            $OWASPReputationDamage = (int)$_POST['ReputationDamage'];
            $OWASPNonCompliance = (int)$_POST['NonCompliance'];
            $OWASPPrivacyViolation = (int)$_POST['PrivacyViolation'];

            // Update the risk scoring
            update_owasp_score($id, $OWASPSkillLevel, $OWASPMotive, $OWASPOpportunity, $OWASPSize, $OWASPEaseOfDiscovery, $OWASPEaseOfExploit, $OWASPAwareness, $OWASPIntrusionDetection, $OWASPLossOfConfidentiality, $OWASPLossOfIntegrity, $OWASPLossOfAvailability, $OWASPLossOfAccountability, $OWASPFinancialDamage, $OWASPReputationDamage, $OWASPNonCompliance, $OWASPPrivacyViolation);
        break;
        
        case "update_contributing_risk":
            $ContributingLikelihood = (int)$_POST['ContributingLikelihood'];
            $ContributingImpacts = $_POST['ContributingImpacts'];
            update_contributing_risk_score($id, $ContributingLikelihood, $ContributingImpacts);
        break;

    }

    if (function_exists('risk_version_submit_sync_from_live')) {
        $uid = isset($_SESSION['uid']) ? (int) $_SESSION['uid'] : 0;
        risk_version_submit_sync_from_live(risk_parse_input_id($id), $uid, 'Score form saved');
    }

    $html = getTabHtml($id, 'score-overview');

    json_response(200, get_alert(true), $html);
}

/**********************************************
 * FUNCTION: MANAGEMENT - Get Scoring History *
 **********************************************/
function scoringHistory()
{
    // If the risk id is sent
    if (isset($_GET['id']))
    {
        //sleep(3);
        $risk_id = (int) $_GET['id'];

        api_guard_risk_view($risk_id);

            $histories = get_scoring_histories($risk_id);
            $current_history = end($histories);
            $current_history['last_update'] = date('Y-m-d H:i:s');
            array_push($histories, $current_history);
            json_response(200, "scoring_history", $histories);
    }
    // If the risk id was not sent
    else
    {
        api_guard_system_admin();
        // Return history for all risks
        $histories = get_scoring_histories();
        json_response(200, get_alert(true), $histories);
    }
}

/*******************************************************
 * FUNCTION: MANAGEMENT - Get Residual Scoring History *
 *******************************************************/
function residualScoringHistory()
{
    // If the risk id is sent
    if (isset($_GET['id']))
    {
        //sleep(3);
        $risk_id= (int) $_GET['id'];

        api_guard_risk_view($risk_id);

            $residual_histories = get_residual_scoring_histories($risk_id);
            $current_history = end($residual_histories);
            $current_history['last_update'] = date('Y-m-d H:i:s');
            array_push($residual_histories, $current_history);
            json_response(200, "residual_scoring_history", $residual_histories);
    }
    // If the risk id was not sent
    else
    {
        api_guard_system_admin();
        // Return history for all risks
        $residual_histories = get_residual_scoring_histories();
        json_response(200, get_alert(true), $residual_histories);
    }
}

/**********************************************************
 * FUNCTION: UPDATERISK - UPDATE A RISK FROM EXTERNAL APP *
 **********************************************************/
function updateRisk(){
    global $lang, $escaper;

    // If the id is not sent
    if (get_param("POST", 'id', false) === false)
    {
        $status = "400";
        $status_message = $escaper->escapeHtml($lang['YouNeedToSpecifyAnIdParameter']);
        // Return a JSON response
        json_response($status, $status_message, NULL);
    }

    $id = (int) get_param("POST", 'id');

    api_guard_risk_modify($id);

    $risk = get_risk_by_id($id);

    if(!$risk){
        $status = "400";
        // If Risk ID exists.
        if(check_risk_by_id($id)){
            $status_message = $lang["RiskDisplayPermission"];
        }
        // If Risk ID does not exist.
        else{
            $status_message = $lang["RiskIdDoesNotExist"];
        }
        // Return a JSON response
        json_response($status, $status_message, NULL);
    }

    $new_subject = get_param("POST", 'subject', false);
    if(($new_subject !== false && $new_subject == "") || !trim($new_subject)){
        $status = "400";
        $status_message = $escaper->escapeHtml($lang['SubjectRiskCannotBeEmpty']);
        // Return a JSON response
        json_response($status, $status_message, NULL);
    }


    $access = check_access_for_risk($id, 'edit');
    if ($access) {

        if($new_subject !== false){
            // Limit the subject's length
            $new_subject = substr($new_subject, 0, (int)get_setting('maximum_risk_subject_length', 300));

            $subject = try_encrypt($new_subject);
            update_risk_subject($id, $subject);
        }

        $success = update_risk($id, true);

        if($success == 1){

            /************************** Save Risk Score Method *********************************************/
            // Risk scoring method
            // 1 = Classic
            // 2 = CVSS
            // 3 = DREAD
            // 4 = OWASP
            // 5 = Custom


            // Classic Risk Scoring Inputs
            $scoring_method = (int)get_param("POST", 'scoring_method');
            $CLASSIC_likelihood = (int)get_param("POST", 'likelihood');
            $CLASSIC_impact =(int)get_param("POST", 'impact');

            // CVSS Risk Scoring Inputs
            $AccessVector = get_param("POST", 'AccessVector');
            $AccessComplexity = get_param("POST", 'AccessComplexity');
            $Authentication = get_param("POST", 'Authentication');
            $ConfImpact = get_param("POST", 'ConfImpact');
            $IntegImpact = get_param("POST", 'IntegImpact');
            $AvailImpact = get_param("POST", 'AvailImpact');
            $Exploitability = get_param("POST", 'Exploitability');
            $RemediationLevel = get_param("POST", 'RemediationLevel');
            $ReportConfidence = get_param("POST", 'ReportConfidence');
            $CollateralDamagePotential = get_param("POST", 'CollateralDamagePotential');
            $TargetDistribution = get_param("POST", 'TargetDistribution');
            $ConfidentialityRequirement = get_param("POST", 'ConfidentialityRequirement');
            $IntegrityRequirement = get_param("POST", 'IntegrityRequirement');
            $AvailabilityRequirement = get_param("POST", 'AvailabilityRequirement');

            // DREAD Risk Scoring Inputs
            $DREADDamagePotential = (int)get_param("POST", 'DREADDamage');
            $DREADReproducibility = (int)get_param("POST", 'DREADReproducibility');
            $DREADExploitability = (int)get_param("POST", 'DREADExploitability');
            $DREADAffectedUsers = (int)get_param("POST", 'DREADAffectedUsers');
            $DREADDiscoverability = (int)get_param("POST", 'DREADDiscoverability');

            // OWASP Risk Scoring Inputs
            $OWASPSkillLevel = (int)get_param("POST", 'OWASPSkillLevel');
            $OWASPMotive = (int)get_param("POST", 'OWASPMotive');
            $OWASPOpportunity = (int)get_param("POST", 'OWASPOpportunity');
            $OWASPSize = (int)get_param("POST", 'OWASPSize');
            $OWASPEaseOfDiscovery = (int)get_param("POST", 'OWASPEaseOfDiscovery');
            $OWASPEaseOfExploit = (int)get_param("POST", 'OWASPEaseOfExploit');
            $OWASPAwareness = (int)get_param("POST", 'OWASPAwareness');
            $OWASPIntrusionDetection = (int)get_param("POST", 'OWASPIntrusionDetection');
            $OWASPLossOfConfidentiality = (int)get_param("POST", 'OWASPLossOfConfidentiality');
            $OWASPLossOfIntegrity = (int)get_param("POST", 'OWASPLossOfIntegrity');
            $OWASPLossOfAvailability = (int)get_param("POST", 'OWASPLossOfAvailability');
            $OWASPLossOfAccountability = (int)get_param("POST", 'OWASPLossOfAccountability');
            $OWASPFinancialDamage = (int)get_param("POST", 'OWASPFinancialDamage');
            $OWASPReputationDamage = (int)get_param("POST", 'OWASPReputationDamage');
            $OWASPNonCompliance = (int)get_param("POST", 'OWASPNonCompliance');
            $OWASPPrivacyViolation = (int)get_param("POST", 'OWASPPrivacyViolation');

            // Custom Risk Scoring
            $custom = (float)get_param("POST", 'Custom');

            // Contributing Risk Scoring
            $ContributingLikelihood = (int)get_param("POST", "ContributingLikelihood");
            $ContributingImpacts = (int)get_param("POST", "ContributingImpacts");
            
            update_risk_scoring($id, $scoring_method, $CLASSIC_likelihood, $CLASSIC_impact, $AccessVector, $AccessComplexity, $Authentication, $ConfImpact, $IntegImpact, $AvailImpact, $Exploitability, $RemediationLevel, $ReportConfidence, $CollateralDamagePotential, $TargetDistribution, $ConfidentialityRequirement, $IntegrityRequirement, $AvailabilityRequirement, $DREADDamagePotential, $DREADReproducibility, $DREADExploitability, $DREADAffectedUsers, $DREADDiscoverability, $OWASPSkillLevel, $OWASPMotive, $OWASPOpportunity, $OWASPSize, $OWASPEaseOfDiscovery, $OWASPEaseOfExploit, $OWASPAwareness, $OWASPIntrusionDetection, $OWASPLossOfConfidentiality, $OWASPLossOfIntegrity, $OWASPLossOfAvailability, $OWASPLossOfAccountability, $OWASPFinancialDamage, $OWASPReputationDamage, $OWASPNonCompliance, $OWASPPrivacyViolation, $custom, $ContributingLikelihood, $ContributingImpacts);
            
            // Log audit event for risk update
            $user_id = $_SESSION['uid'] ?? 0;
            $changes = "scoring_method={$scoring_method}";
            if ($new_subject !== false) {
                $changes .= ", subject_updated=true";
            }
            log_risk_update($user_id, $id, $changes);
            
            // Check for risk update anomaly
            check_risk_update_anomaly($user_id);

            if (function_exists('risk_version_submit_sync_from_live')) {
                risk_version_submit_sync_from_live(risk_parse_input_id($id), (int) $user_id, 'API risk update');
            }
            
            $status = 200;
            $status_message = "Risk ID " . $id . " updated successfully!";
        }else{
            $status = 400;
            // If there are any errors, $success has error messages
            $status_message = $success;
        }
    }else{
        $status = 400;
        $status_message = $lang["RiskUpdatePermissionMessage"];
    }
    // Return a JSON response
    json_response($status, $status_message, NULL);
}

/****************************************************
 * FUNCTION: ADDRISK - ADD A RISK FROM EXTERNAL APP *
 ****************************************************/
function addRisk(){
    global $lang, $escaper;

    api_guard_risk_submit();

    $subject = get_param("POST", 'subject');
    $tags = get_param("POST", 'tags', []);

    foreach($tags as $tag){
        if (strlen($tag) > 255) {
            set_alert(true, "bad", $lang['MaxTagLengthWarning']);
            json_response(400, get_alert(true), []);
        }
    }
    
    if (jira_extra()) {
        require_once(realpath(__DIR__ . '/../extras/jira/index.php'));
        $issue_key = strtoupper(trim(get_param("POST", 'jira_issue_key')));
        if ($issue_key && !jira_validate_issue_key($issue_key)) {
            json_response(400, get_alert(true), NULL);
        }
    }

    if (!trim($subject)) {
        $status = "400";
        $status_message = $escaper->escapeHtml($lang['SubjectRiskCannotBeEmpty']);
        $data = array();
    }else{

        $status = "New";
        $reference_id = get_param("POST", 'reference_id');
        $regulation = (int)get_param("POST", 'regulation');
        $control_number = get_param("POST", 'control_number');
        $location = get_param("POST", 'location', []);
        $location = implode(",", $location);
        $source = (int)get_param("POST", 'source');
        $category = (int)get_param("POST", 'category');
        if(is_array(get_param("POST", 'team'))){
            $team = get_param("POST", 'team');
        }else{
            $team = get_value_string_by_table('team');
        }
        
        if(is_array(get_param("POST", 'technology'))){
            $technology = get_param("POST", '$technology');
        }else{
            $technology = [];
        }
        $owner = (int)get_param("POST", 'owner');
        $assessment = get_param("POST", 'assessment');
        $notes = get_param("POST", 'notes');
        if(is_array(get_param("POST", 'additional_stakeholders'))){
            $additional_stakeholders = get_param("POST", 'additional_stakeholders');
        }else{
            $additional_stakeholders = [];
        }

        // Risk scoring method
        // 1 = Classic
        // 2 = CVSS
        // 3 = DREAD
        // 4 = OWASP
        // 5 = Custom
        $scoring_method = (int)get_param("POST", 'scoring_method');

        // Classic Risk Scoring Inputs
        $CLASSIClikelihood = (int)get_param("POST", 'likelihood');
        $CLASSICimpact =(int) get_param("POST", 'impact');

        // CVSS Risk Scoring Inputs
        $CVSSAccessVector = get_param("POST", 'AccessVector');
        $CVSSAccessComplexity = get_param("POST", 'AccessComplexity');
        $CVSSAuthentication = get_param("POST", 'Authentication');
        $CVSSConfImpact = get_param("POST", 'ConfImpact');
        $CVSSIntegImpact = get_param("POST", 'IntegImpact');
        $CVSSAvailImpact = get_param("POST", 'AvailImpact');
        $CVSSExploitability = get_param("POST", 'Exploitability');
        $CVSSRemediationLevel = get_param("POST", 'RemediationLevel');
        $CVSSReportConfidence = get_param("POST", 'ReportConfidence');
        $CVSSCollateralDamagePotential = get_param("POST", 'CollateralDamagePotential');
        $CVSSTargetDistribution = get_param("POST", 'TargetDistribution');
        $CVSSConfidentialityRequirement = get_param("POST", 'ConfidentialityRequirement');
        $CVSSIntegrityRequirement = get_param("POST", 'IntegrityRequirement');
        $CVSSAvailabilityRequirement = get_param("POST", 'AvailabilityRequirement');

        // DREAD Risk Scoring Inputs
        $DREADDamage = (int)get_param("POST", 'DREADDamage');
        $DREADReproducibility = (int)get_param("POST", 'DREADReproducibility');
        $DREADExploitability = (int)get_param("POST", 'DREADExploitability');
        $DREADAffectedUsers = (int)get_param("POST", 'DREADAffectedUsers');
        $DREADDiscoverability = (int)get_param("POST", 'DREADDiscoverability');

        // OWASP Risk Scoring Inputs
        $OWASPSkillLevel = (int)get_param("POST", 'OWASPSkillLevel');
        $OWASPMotive = (int)get_param("POST", 'OWASPMotive');
        $OWASPOpportunity = (int)get_param("POST", 'OWASPOpportunity');
        $OWASPSize = (int)get_param("POST", 'OWASPSize');
        $OWASPEaseOfDiscovery = (int)get_param("POST", 'OWASPEaseOfDiscovery');
        $OWASPEaseOfExploit = (int)get_param("POST", 'OWASPEaseOfExploit');
        $OWASPAwareness = (int)get_param("POST", 'OWASPAwareness');
        $OWASPIntrusionDetection = (int)get_param("POST", 'OWASPIntrusionDetection');
        $OWASPLossOfConfidentiality = (int)get_param("POST", 'OWASPLossOfConfidentiality');
        $OWASPLossOfIntegrity = (int)get_param("POST", 'OWASPLossOfIntegrity');
        $OWASPLossOfAvailability = (int)get_param("POST", 'OWASPLossOfAvailability');
        $OWASPLossOfAccountability = (int)get_param("POST", 'OWASPLossOfAccountability');
        $OWASPFinancialDamage = (int)get_param("POST", 'OWASPFinancialDamage');
        $OWASPReputationDamage = (int)get_param("POST", 'OWASPReputationDamage');
        $OWASPNonCompliance = (int)get_param("POST", 'OWASPNonCompliance');
        $OWASPPrivacyViolation = (int)get_param("POST", 'OWASPPrivacyViolation');

        // Custom Risk Scoring
        $custom = (float)get_param("POST", 'Custom');

        // Contributing Risk Scroing
        $ContributingLikelihood = (int)get_param("POST", "ContributingLikelihood", "");
        $ContributingImpacts = get_param("POST", "ContributingImpacts", []);
        
        // Submit risk and get back the id
        $last_insert_id = submit_risk($status, $subject, $reference_id, $regulation, $control_number, $location, $source, $category, $team, $technology, $owner, $assessment, $notes, 0, 0, false, $additional_stakeholders, [], [], "", true, [], 0);

        // If the encryption extra is enabled, updates order_by_subject
        if (encryption_extra())
        {
            // Load the extra
            require_once(realpath(__DIR__ . '/../extras/encryption/index.php'));

//            create_subject_order(isset($_SESSION['encrypted_pass']) && $_SESSION['encrypted_pass'] ? $_SESSION['encrypted_pass'] : fetch_key());
        }

        if($scoring_method){
            // Submit risk scoring
            submit_risk_scoring($last_insert_id, $scoring_method, $CLASSIClikelihood, $CLASSICimpact, $CVSSAccessVector, $CVSSAccessComplexity, $CVSSAuthentication, $CVSSConfImpact, $CVSSIntegImpact, $CVSSAvailImpact, $CVSSExploitability, $CVSSRemediationLevel, $CVSSReportConfidence, $CVSSCollateralDamagePotential, $CVSSTargetDistribution, $CVSSConfidentialityRequirement, $CVSSIntegrityRequirement, $CVSSAvailabilityRequirement, $DREADDamage, $DREADReproducibility, $DREADExploitability, $DREADAffectedUsers, $DREADDiscoverability, $OWASPSkillLevel, $OWASPMotive, $OWASPOpportunity, $OWASPSize, $OWASPEaseOfDiscovery, $OWASPEaseOfExploit, $OWASPAwareness, $OWASPIntrusionDetection, $OWASPLossOfConfidentiality, $OWASPLossOfIntegrity, $OWASPLossOfAvailability, $OWASPLossOfAccountability, $OWASPFinancialDamage, $OWASPReputationDamage, $OWASPNonCompliance, $OWASPPrivacyViolation, $custom, $ContributingLikelihood, $ContributingImpacts);
        }
        else{
            // Submit risk scoring
            submit_risk_scoring($last_insert_id);
        }

        if (function_exists('risk_version_submit_finalize_create')) {
            $uid = isset($_SESSION['uid']) ? (int) $_SESSION['uid'] : 0;
            risk_version_submit_finalize_create((int) $last_insert_id, $uid);
        }

        $affected_assets = get_param("POST", 'affected_assets');

        if ($affected_assets)
            import_assets_asset_groups_for_type($last_insert_id, $affected_assets, 'risk');

        //Add tags
        updateTagsOfType($last_insert_id, 'risk', $tags);

        // Create the connection between the risk and the jira issue
        if (jira_extra()) {
            if ($issue_key) {
                if (jira_update_risk_issue_connection($last_insert_id, $issue_key)) {
                    jira_push_changes($issue_key, $last_insert_id);
                }
            } else {
                CreateIssueForRisk($last_insert_id);
            }
        }

        // If the notification extra is enabled
        if (notification_extra())
        {
            // Include the team separation extra
            require_once(realpath(__DIR__ . '/../extras/notification/index.php'));

            // Send the notification
            notify_new_risk($last_insert_id);
        }

        // There is an alert message
        $risk_id = risk_get_display_id((int) $last_insert_id);

        $status = 200;
        $status_message = $escaper->escapeHtml("Risk ID " . $risk_id . " submitted successfully!");
        $data = array(
            'risk_id' => $risk_id
        );
    }

    // Return a JSON response
    json_response($status, $status_message, $data);
}

/*****************************************************************
 * FUNCTION: SAVEMITIGATION - SAVE A MITIGATION FROM EXTERNAL APP*
 * PARAM: id: display risk ID (see risk_parse_input_id())
 ****************************************************************/
function saveMitigation(){
    global $lang, $escaper;

    $data = array();
    $id = get_param("POST", "id", false);

    if (!$id)
    {
        $status = 400;
        $status_message = $escaper->escapeHtml($lang['YouNeedToSpecifyAnIdParameter']);
        return json_response($status, $status_message, $data);
    }


    $risk = get_risk_by_id($id);

    // If the risk doesn't exist, return;
    if(count($risk) == 0){
        $status = 400;
        $status_message = $escaper->escapeHtml($lang['InvalidRiskID']);
        return json_response($status, $status_message, $data);
    }

    api_guard_risk_mitigation_tab((int) $id);

        if (!function_exists('resolve_mitigation_id_for_risk')) {
            require_once realpath(__DIR__ . '/functions.php');
        }
        $mitigation_id = resolve_mitigation_id_for_risk((int) $id);
        // Submit mitigation and get the mitigation date back
        $post = array(
            'planning_strategy'         => get_param("POST", "planning_strategy", 0),
            'mitigation_effort'         => get_param("POST", "mitigation_effort", 0),
            'mitigation_cost'           => get_param("POST", "mitigation_cost", 0),
            'current_mitigation_owner'  => get_param("POST", "current_mitigation_owner", get_param("POST", "mitigation_owner", 0)),
            'current_mitigation_team'   => get_param("POST", "current_mitigation_team", get_param("POST", "mitigation_team", [])),
            'current_solution'          => get_param("POST", "current_solution"),
            'security_requirements'     => get_param("POST", "security_requirements"),
            'security_recommendations'  => get_param("POST", "security_recommendations"),
            'planning_date'             => get_param("POST", "planning_date"),
            'mitigation_percent'        => get_param("POST", "mitigation_percent"),
        );

        // If we don't yet have a mitigation
        if (!$mitigation_id)
        {
            $status = "Mitigation Planned";


            $mitigation_date = submit_mitigation($id, $status, $post);
        }
        else
        {
            // Update mitigation and get the mitigation date back
            $mitigation_date = update_mitigation($id, $post);
        }
        $status = 200;
        $status_message = $escaper->escapeHtml($lang['Success']);
        $data = array(
            'risk_id' => $id
        );
    return json_response($status, $status_message, $data);
}

/*****************************************************************
 * FUNCTION: SYNC CE FROM CONTROL MATURITY (Hybrid D autofill)     *
 * POST id: display risk ID (external format), optional overwrite=1         *
 ****************************************************************/
/*****************************************************************
 * FUNCTION: INLINE SAVE SINGLE CONTROL CE (unified mitigation UI) *
 * POST id, control_id, ce_percent (0-100), optional justification *
 ****************************************************************/

/**
 * Render the top-level score overview (Inherent / Current / Target boxes) for a risk.
 *
 * Used by CE save/sync responses so the client can refresh the score header without
 * a full page reload — target risk reflects current-control changes immediately.
 */
function ce_api_render_score_wrapper_html(int $display_risk_id): string
{
    if ($display_risk_id <= 0 || !function_exists('view_score_html')) {
        return '';
    }

    $risk = get_risk_by_id($display_risk_id);
    $r0 = is_array($risk) && isset($risk[0]) && is_array($risk[0]) ? $risk[0] : [];

    ob_start();
    view_score_html(
        $display_risk_id,
        (isset($r0['calculated_risk']) ? $r0['calculated_risk'] : 0),
        0,
        (isset($r0['current_risk']) ? $r0['current_risk'] : null),
        (isset($r0['residual_risk_new']) ? $r0['residual_risk_new'] : null)
    );
    $html = (string) ob_get_clean();

    return $html;
}
function saveMitigationControlCeApi()
{
    global $lang, $escaper;

    $display_risk_id = (int) get_param('POST', 'id', 0);
    if ($display_risk_id <= 0) {
        $display_risk_id = (int) get_param('GET', 'id', 0);
    }
    $control_id = (int) get_param('POST', 'control_id', 0);
    $ce_l_percent = get_param('POST', 'ce_l_percent', null);
    $ce_i_percent = get_param('POST', 'ce_i_percent', null);
    $legacy_ce = (float) get_param('POST', 'ce_percent', -1);
    $justification_l = trim((string) get_param('POST', 'justification_l', get_param('POST', 'justification', '')));
    $justification_i = trim((string) get_param('POST', 'justification_i', ''));

    if ($display_risk_id <= 0 || $control_id <= 0) {
        return json_response(400, $escaper->escapeHtml($lang['YouNeedToSpecifyAnIdParameter'] ?? 'Invalid parameters.'), []);
    }

    api_guard_risk_mitigation_tab($display_risk_id);

    if (!file_exists(realpath(__DIR__ . '/ce_mitigation_controls_ui.php'))) {
        return json_response(500, 'CE mitigation UI module is not available.', []);
    }
    require_once(realpath(__DIR__ . '/ce_mitigation_controls_ui.php'));

    require_once realpath(__DIR__ . '/ce_control_lifecycle.php');

    $ce_status = (string) get_param('POST', 'ce_status', 'current');
    $tab_context = (string) get_param('POST', 'tab_context', '');
    $sync_path = ce_control_lifecycle_resolve_sync_path($tab_context, $ce_status);
    $forbidden = ce_control_lifecycle_forbidden_message($sync_path);
    if ($forbidden !== null) {
        return json_response(403, $escaper->escapeHtml($forbidden), []);
    }

    $ctx = ce_control_lifecycle_normalize_context($tab_context, $ce_status);
    $ce_status = $ctx['status'];

    if (!function_exists('ce_enhancement_normalize_scope')) {
        require_once realpath(__DIR__ . '/ce_control_enhancement.php');
    }
    $enhancement_scope = ce_enhancement_normalize_scope((string) get_param('POST', 'enhancement_scope', CE_ENHANCEMENT_SCOPE_LOCAL));
    if ($enhancement_scope === CE_ENHANCEMENT_SCOPE_GLOBAL) {
        $ce_l_global = $ce_l_percent !== null && $ce_l_percent !== '' ? (float) $ce_l_percent : (float) get_param('POST', 'ce_percent', 0);
        $ce_i_global = $ce_i_percent !== null && $ce_i_percent !== '' ? (float) $ce_i_percent : $ce_l_global;
        $uid = (int) ($_SESSION['uid'] ?? 0);
        $internal = get_internal_risk_id($display_risk_id);
        $global_result = ce_enhancement_submit_global_request(
            $control_id,
            $ce_l_global,
            $ce_i_global,
            $uid,
            $internal
        );
        if (empty($global_result['ok'])) {
            $msg = (string) ($global_result['message'] ?? ($lang['SaveFailed'] ?? 'Save failed.'));
            set_alert(true, 'bad', $msg);

            return json_response(400, get_alert(true), $global_result);
        }
        set_alert(true, 'good', (string) ($global_result['message'] ?? ''));

        return json_response(200, get_alert(true), array_merge($global_result, [
            'enhancement_scope' => CE_ENHANCEMENT_SCOPE_GLOBAL,
            'pending_approval' => true,
        ]));
    }

    $ce_l = $ce_l_percent !== null && $ce_l_percent !== '' ? (float) $ce_l_percent : null;
    $ce_i = $ce_i_percent !== null && $ce_i_percent !== '' ? (float) $ce_i_percent : null;
    $legacy = $legacy_ce >= 0 ? $legacy_ce : null;
    $level_l = get_param('POST', 'ce_level_l', null);
    $level_i = get_param('POST', 'ce_level_i', null);
    $authority_l = trim((string) get_param('POST', 'authority_l', 'percent'));
    $authority_i = trim((string) get_param('POST', 'authority_i', 'percent'));
    $basis_l = get_param('POST', 'basis_l', null);
    $basis_i = get_param('POST', 'basis_i', null);
    $reason_id = (int) get_param('POST', 'reason_id', 0);
    $evidence_url = trim((string) get_param('POST', 'evidence_url', get_param('POST', 'evidence', '')));
    $basis_likelihood = trim((string) get_param('POST', 'basis_likelihood', ''));
    $basis_impact = trim((string) get_param('POST', 'basis_impact', ''));
    $de_l = get_param('POST', 'de_l_percent', get_param('POST', 'design_effectiveness_l', null));
    $de_i = get_param('POST', 'de_i_percent', get_param('POST', 'design_effectiveness_i', null));
    if ($de_l === null || $de_l === '') {
        $de_scalar = get_param('POST', 'de_percent', get_param('POST', 'design_effectiveness', null));
        if ($de_scalar !== null && $de_scalar !== '') {
            $de_l = $de_scalar;
            $de_i = $de_scalar;
        }
    }

    $result = ce_mitigation_save_control_ce(
        $display_risk_id,
        $control_id,
        $ce_l,
        $ce_i,
        $justification_l,
        $justification_i,
        $legacy,
        $level_l !== null && $level_l !== '' ? (int) $level_l : null,
        $level_i !== null && $level_i !== '' ? (int) $level_i : null,
        $authority_l !== '' ? $authority_l : 'percent',
        $authority_i !== '' ? $authority_i : 'percent',
        $basis_l !== null && $basis_l !== '' ? (string) $basis_l : null,
        $basis_i !== null && $basis_i !== '' ? (string) $basis_i : null,
        $ce_status,
        $reason_id > 0 ? $reason_id : null,
        $evidence_url !== '' ? $evidence_url : null,
        $basis_likelihood !== '' ? $basis_likelihood : null,
        $basis_impact !== '' ? $basis_impact : null,
        $de_l !== null && $de_l !== '' ? (float) $de_l : null,
        $de_i !== null && $de_i !== '' ? (float) $de_i : null
    );

    if (empty($result['ok'])) {
        $msg = $result['message'] ?? ($lang['SaveFailed'] ?? 'Save failed.');
        if (!empty($result['messages'])) {
            set_alert(true, 'bad', implode(' ', $result['messages']));
        } else {
            set_alert(true, 'bad', $msg);
        }
        if (($result['error'] ?? '') === 'permission_denied') {
            return json_response(403, $escaper->escapeHtml($msg), $result);
        }
        if (!empty($result['change_control_code'])) {
            return json_response(400, $escaper->escapeHtml($msg), $result);
        }
        return json_response(400, get_alert(true), $result);
    }

    if (!empty($result['warnings'])) {
        foreach ($result['warnings'] as $w) {
            set_alert(true, 'warning', $w);
        }
    } else {
        set_alert(true, 'good', $lang['SavedSuccess'] ?? 'Successfully saved.');
    }

    if (!empty($result['pending_approval'])) {
        set_alert(true, 'good', (string) ($result['message'] ?? ($lang['CEPendingApproval'] ?? 'CE change submitted for approval.')));

        return json_response(200, get_alert(true), $result);
    }

    $result['score_wrapper_html'] = ce_api_render_score_wrapper_html($display_risk_id);

    return json_response(200, get_alert(true), $result);
}

/**
 * GET — catalog of CE change reasons (Sprint E).
 */
function listCeChangeReasonsApi()
{
    if (!file_exists(realpath(__DIR__ . '/ce_governance.php'))) {
        return json_response(500, 'CE governance module is not available.', []);
    }
    require_once realpath(__DIR__ . '/ce_governance.php');

    return json_response(200, '', ['reasons' => ce_list_change_reasons()]);
}

/**
 * GET id (display risk id) — CE audit timeline for a risk.
 */
function getCeAuditTimelineApi()
{
    global $lang, $escaper;

    $display_risk_id = (int) get_param('GET', 'id', 0);
    if ($display_risk_id <= 0) {
        return json_response(400, $escaper->escapeHtml($lang['YouNeedToSpecifyAnIdParameter'] ?? 'Invalid parameters.'), []);
    }

    api_guard_risk_mitigation_tab($display_risk_id);

    if (!file_exists(realpath(__DIR__ . '/ce_governance.php'))) {
        return json_response(500, 'CE governance module is not available.', []);
    }
    require_once realpath(__DIR__ . '/ce_governance.php');

    $internal_id = get_internal_risk_id($display_risk_id);
    $limit = (int) get_param('GET', 'limit', 100);
    $entries = ce_audit_timeline_for_risk($internal_id, $limit);

    return json_response(200, '', ['entries' => $entries]);
}

/**
 * GET id (display risk id) — pending CE change requests for a risk.
 */
function listCeChangeRequestsApi()
{
    global $lang, $escaper;

    $display_risk_id = (int) get_param('GET', 'id', 0);
    if ($display_risk_id <= 0) {
        return json_response(400, $escaper->escapeHtml($lang['YouNeedToSpecifyAnIdParameter'] ?? 'Invalid parameters.'), []);
    }

    api_guard_risk_mitigation_tab($display_risk_id);

    if (!file_exists(realpath(__DIR__ . '/ce_lifecycle_control.php'))) {
        return json_response(500, 'CE lifecycle module is not available.', []);
    }
    require_once realpath(__DIR__ . '/ce_lifecycle_control.php');

    $internal_id = get_internal_risk_id($display_risk_id);
    $requests = ce_change_request_pending_for_risk($internal_id);

    return json_response(200, '', ['requests' => $requests]);
}

/**
 * POST request_id — approve a pending CE change request.
 */
function approveCeChangeRequestApi()
{
    global $lang, $escaper;

    if (!has_permission('plan_mitigations') || is_risk_mgmt_viewer_role()) {
        return json_response(403, $escaper->escapeHtml($lang['NoPermission'] ?? 'Permission denied.'), []);
    }

    $request_id = (int) get_param('POST', 'request_id', 0);
    if ($request_id <= 0) {
        return json_response(400, $escaper->escapeHtml($lang['YouNeedToSpecifyAnIdParameter'] ?? 'Invalid parameters.'), []);
    }

    if (!file_exists(realpath(__DIR__ . '/ce_lifecycle_control.php'))) {
        return json_response(500, 'CE lifecycle module is not available.', []);
    }
    require_once realpath(__DIR__ . '/ce_lifecycle_control.php');

    $result = ce_change_request_apply($request_id, (int) ($_SESSION['uid'] ?? 0));
    if (empty($result['ok'])) {
        $msg = (string) ($result['message'] ?? ($lang['SaveFailed'] ?? 'Save failed.'));
        set_alert(true, 'bad', $msg);

        return json_response(400, get_alert(true), $result);
    }

    set_alert(true, 'good', $lang['CEChangeRequestApproved'] ?? 'CE change approved and applied.');
    $result['message'] = $lang['CEChangeRequestApproved'] ?? 'CE change approved and applied.';

    return json_response(200, get_alert(true), $result);
}

/**
 * POST request_id, reason (optional) — reject a pending CE change request.
 */
function rejectCeChangeRequestApi()
{
    global $lang, $escaper;

    if (!has_permission('plan_mitigations') || is_risk_mgmt_viewer_role()) {
        return json_response(403, $escaper->escapeHtml($lang['NoPermission'] ?? 'Permission denied.'), []);
    }

    $request_id = (int) get_param('POST', 'request_id', 0);
    if ($request_id <= 0) {
        return json_response(400, $escaper->escapeHtml($lang['YouNeedToSpecifyAnIdParameter'] ?? 'Invalid parameters.'), []);
    }

    $reason = trim((string) get_param('POST', 'reason', ''));

    if (!file_exists(realpath(__DIR__ . '/ce_lifecycle_control.php'))) {
        return json_response(500, 'CE lifecycle module is not available.', []);
    }
    require_once realpath(__DIR__ . '/ce_lifecycle_control.php');

    $result = ce_change_request_reject($request_id, (int) ($_SESSION['uid'] ?? 0), $reason);
    if (empty($result['ok'])) {
        set_alert(true, 'bad', $lang['SaveFailed'] ?? 'Save failed.');

        return json_response(400, get_alert(true), $result);
    }

    set_alert(true, 'good', $lang['CEChangeRequestRejected'] ?? 'CE change request rejected.');
    $result['message'] = $lang['CEChangeRequestRejected'] ?? 'CE change request rejected.';

    return json_response(200, get_alert(true), $result);
}

/**
 * P6.8 — Create target CE change proposal (draft).
 */
function create_ce_proposal()
{
    global $lang, $escaper;

    if (!has_permission('plan_mitigations') || is_risk_mgmt_viewer_role()) {
        return json_response(403, $escaper->escapeHtml($lang['NoPermission'] ?? 'Permission denied.'), []);
    }

    require_once realpath(__DIR__ . '/ce_target_ce_proposal.php');

    $display_risk_id = (int) get_param('POST', 'id', get_param('POST', 'risk_id', 0));
    if ($display_risk_id <= 0) {
        return json_response(400, $escaper->escapeHtml($lang['YouNeedToSpecifyAnIdParameter'] ?? 'Invalid parameters.'), []);
    }
    api_guard_risk_mitigation_tab($display_risk_id);

    $result = ce_target_ce_proposal_create([
        'risk_id' => get_internal_risk_id($display_risk_id),
        'control_id' => (int) get_param('POST', 'control_id', 0),
        'field_name' => (string) get_param('POST', 'field_name', ''),
        'new_value' => (int) get_param('POST', 'new_value', -1),
        'reason' => (string) get_param('POST', 'reason', ''),
        'evidence' => (string) get_param('POST', 'evidence', ''),
    ], (int) ($_SESSION['uid'] ?? 0));

    if (empty($result['ok'])) {
        set_alert(true, 'bad', implode(' ', (array) ($result['errors'] ?? ['Create failed.'])));

        return json_response(400, get_alert(true), $result);
    }

    set_alert(true, 'good', $lang['CeTargetProposalCreated'] ?? 'CE change proposal created.');
    $result['message'] = $lang['CeTargetProposalCreated'] ?? 'CE change proposal created.';

    return json_response(200, get_alert(true), $result);
}

/**
 * P6.8 — Submit target CE proposal for approval.
 */
function submit_ce_proposal()
{
    global $lang, $escaper;

    $proposal_id = (int) get_param('POST', 'proposal_id', 0);
    if ($proposal_id <= 0) {
        return json_response(400, $escaper->escapeHtml($lang['YouNeedToSpecifyAnIdParameter'] ?? 'Invalid parameters.'), []);
    }

    require_once realpath(__DIR__ . '/ce_target_ce_proposal.php');
    $result = ce_target_ce_proposal_submit($proposal_id, (int) ($_SESSION['uid'] ?? 0));
    if (empty($result['ok'])) {
        set_alert(true, 'bad', implode(' ', (array) ($result['errors'] ?? ['Submit failed.'])));

        return json_response(400, get_alert(true), $result);
    }

    set_alert(true, 'good', $lang['CeTargetProposalSubmitted'] ?? 'CE change proposal submitted for approval.');
    $result['message'] = $lang['CeTargetProposalSubmitted'] ?? 'CE change proposal submitted for approval.';

    return json_response(200, get_alert(true), $result);
}

/**
 * P6.8 — Approve and apply target CE proposal.
 */
function approve_ce_proposal()
{
    global $lang, $escaper;

    require_once realpath(__DIR__ . '/ce_target_ce_proposal.php');
    if (!ce_target_ce_proposal_can_approve()) {
        return json_response(403, $escaper->escapeHtml($lang['NoPermission'] ?? 'Permission denied.'), []);
    }

    $proposal_id = (int) get_param('POST', 'proposal_id', 0);
    if ($proposal_id <= 0) {
        return json_response(400, $escaper->escapeHtml($lang['YouNeedToSpecifyAnIdParameter'] ?? 'Invalid parameters.'), []);
    }

    $result = ce_target_ce_proposal_approve($proposal_id, (int) ($_SESSION['uid'] ?? 0));
    if (empty($result['ok'])) {
        set_alert(true, 'bad', implode(' ', (array) ($result['errors'] ?? ['Approve failed.'])));

        return json_response(400, get_alert(true), $result);
    }

    set_alert(true, 'good', $lang['CeTargetProposalApproved'] ?? 'CE change proposal approved and applied.');
    $result['message'] = $lang['CeTargetProposalApproved'] ?? 'CE change proposal approved and applied.';

    return json_response(200, get_alert(true), $result);
}

/**
 * P6.8 — Reject target CE proposal.
 */
function reject_ce_proposal()
{
    global $lang, $escaper;

    require_once realpath(__DIR__ . '/ce_target_ce_proposal.php');
    if (!ce_target_ce_proposal_can_approve()) {
        return json_response(403, $escaper->escapeHtml($lang['NoPermission'] ?? 'Permission denied.'), []);
    }

    $proposal_id = (int) get_param('POST', 'proposal_id', 0);
    if ($proposal_id <= 0) {
        return json_response(400, $escaper->escapeHtml($lang['YouNeedToSpecifyAnIdParameter'] ?? 'Invalid parameters.'), []);
    }

    $result = ce_target_ce_proposal_reject($proposal_id, (int) ($_SESSION['uid'] ?? 0));
    if (empty($result['ok'])) {
        set_alert(true, 'bad', implode(' ', (array) ($result['errors'] ?? ['Reject failed.'])));

        return json_response(400, get_alert(true), $result);
    }

    set_alert(true, 'good', $lang['CeTargetProposalRejected'] ?? 'CE change proposal rejected.');
    $result['message'] = $lang['CeTargetProposalRejected'] ?? 'CE change proposal rejected.';

    return json_response(200, get_alert(true), $result);
}

/**
 * GET id (display risk id) — list target CE change proposals.
 */
function list_ce_proposals()
{
    global $lang, $escaper;

    $display_risk_id = (int) get_param('GET', 'id', 0);
    if ($display_risk_id <= 0) {
        return json_response(400, $escaper->escapeHtml($lang['YouNeedToSpecifyAnIdParameter'] ?? 'Invalid parameters.'), []);
    }

    api_guard_risk_mitigation_tab($display_risk_id);
    require_once realpath(__DIR__ . '/ce_target_ce_proposal.php');

    $internal_id = get_internal_risk_id($display_risk_id);
    $proposals = ce_target_ce_proposal_enrich_rows(ce_target_ce_proposal_list_for_risk($internal_id));

    return json_response(200, '', ['proposals' => $proposals]);
}

/**
 * POST id (display risk id), control_ids[] — sync linked mitigation controls + refresh CE table.
 */
function saveMitigationControlsSyncApi()
{
    global $lang, $escaper;

    $display_risk_id = (int) get_param('POST', 'id', 0);
    if ($display_risk_id <= 0) {
        $display_risk_id = (int) get_param('GET', 'id', 0);
    }

    if ($display_risk_id <= 0) {
        return json_response(400, $escaper->escapeHtml($lang['YouNeedToSpecifyAnIdParameter'] ?? 'Invalid parameters.'), []);
    }

    api_guard_risk_mitigation_tab($display_risk_id);

    if (!file_exists(realpath(__DIR__ . '/ce_mitigation_controls_ui.php'))) {
        return json_response(500, 'CE mitigation UI module is not available.', []);
    }
    require_once(realpath(__DIR__ . '/ce_mitigation_controls_ui.php'));

    require_once realpath(__DIR__ . '/ce_control_lifecycle.php');

    $control_ids = ce_mitigation_parse_sync_control_ids();
    if (!function_exists('ce_control_lifecycle_sync_payload_has_source')) {
        require_once realpath(__DIR__ . '/ce_control_lifecycle.php');
    }
    if (!ce_control_lifecycle_sync_payload_has_source()) {
        return json_response(400, $escaper->escapeHtml($lang['InvalidRequest'] ?? 'Missing control_ids in sync request.'), [
            'ok' => false,
            'error' => 'missing_control_ids',
        ]);
    }
    if (function_exists('ce_debug_save_enabled') && ce_debug_save_enabled()) {
        error_log('[CE sync-controls] risk=' . $display_risk_id . ' ids=' . json_encode($control_ids));
    }
    $ce_status = (string) get_param('POST', 'ce_status', 'current');
    $tab_context = (string) get_param('POST', 'tab_context', 'mitigation');
    $sync_path = ce_control_lifecycle_resolve_sync_path($tab_context, $ce_status);
    $forbidden = ce_control_lifecycle_forbidden_message($sync_path);
    if ($forbidden !== null) {
        return json_response(403, $escaper->escapeHtml($forbidden), []);
    }

    $ctx = ce_control_lifecycle_normalize_context($tab_context, $ce_status);
    $result = ce_mitigation_sync_linked_controls($display_risk_id, $control_ids, $ctx['status'], $ctx['tab_context']);

    if (empty($result['ok'])) {
        $msg = $result['message'] ?? ($lang['SaveFailed'] ?? 'Save failed.');
        if (($result['error'] ?? '') === 'duplicate_control') {
            $msg = !empty($result['message'])
                ? $result['message']
                : ($lang['TargetControlDuplicateBlocked']
                    ?? 'Control already exists in Current. Use effectiveness improvement instead.');
            set_alert(true, 'bad', $msg);

            return json_response(400, get_alert(true), $result);
        }
        if (($result['error'] ?? '') === 'permission_denied') {
            $msg = !empty($result['message'])
                ? $result['message']
                : ($lang['NoPermission'] ?? 'Permission denied.');
            if (($result['guard_block'] ?? false) || !empty($result['message'])) {
                return json_response(403, $escaper->escapeHtml($msg), $result);
            }
        } elseif (($result['error'] ?? '') === 'guard_block') {
            $msg = $result['message'] ?? ($lang['NoPermission'] ?? 'Save blocked by guard.');
            set_alert(true, 'bad', $msg);
            return json_response(403, $escaper->escapeHtml($msg), $result);
        } elseif (($result['error'] ?? '') === 'no_mitigation') {
            $msg = $lang['MitigationCeSyncNoMitigation'] ?? 'Could not create mitigation record for this risk.';
        } elseif (($result['error'] ?? '') === 'invalid_risk') {
            $msg = $lang['InvalidRiskID'] ?? 'Invalid risk ID.';
        }
        set_alert(true, 'bad', $msg);
        return json_response(400, get_alert(true), $result);
    }

    set_alert(true, 'good', $lang['SavedSuccess'] ?? 'Successfully saved.');

    $result['score_wrapper_html'] = ce_api_render_score_wrapper_html($display_risk_id);

    return json_response(200, get_alert(true), $result);
}

function syncCeFromMaturityApi()
{
    global $lang, $escaper;

    $display_risk_id = (int) get_param('POST', 'id', 0);
    if ($display_risk_id <= 0) {
        $display_risk_id = (int) get_param('GET', 'id', 0);
    }

    if ($display_risk_id <= 0) {
        return json_response(400, $escaper->escapeHtml($lang['YouNeedToSpecifyAnIdParameter'] ?? 'You need to specify an id parameter.'), []);
    }

    api_guard_risk_mitigation_tab($display_risk_id);

    $risk = get_risk_by_id($display_risk_id);
    if (count($risk) === 0) {
        return json_response(400, $escaper->escapeHtml($lang['InvalidRiskID'] ?? 'Invalid risk ID.'), []);
    }

    if (!file_exists(realpath(__DIR__ . '/ce_autofill.php'))) {
        return json_response(500, 'CE autofill module is not available.', []);
    }

    require_once(realpath(__DIR__ . '/ce_autofill.php'));

    $internal_risk_id = get_internal_risk_id($display_risk_id);
    $overwrite = (bool) get_param('POST', 'overwrite', false);
    if (!$overwrite) {
        $overwrite = (bool) get_param('GET', 'overwrite', false);
    }

    $result = sync_ce_from_maturity($internal_risk_id, $overwrite);

    $created = (int) ($result['created'] ?? 0);
    $updated = (int) ($result['updated'] ?? 0);
    $skipped = (int) ($result['skipped'] ?? 0);

    if ($created > 0 || $updated > 0) {
        $detail = sprintf(
            $lang['CESyncFromMaturitySuccessDetail'] ?? 'Imported %1$d new CE row(s), updated %2$d row(s). %3$d row(s) unchanged (manual values preserved).',
            $created,
            $updated,
            $skipped
        );
        set_alert(true, 'good', $detail);
    } elseif (($result['status'] ?? '') === 'no_controls') {
        set_alert(true, 'bad', $lang['CESyncFromMaturityNoControls'] ?? 'No mitigation controls are linked to this risk.');
    } else {
        set_alert(true, 'good', $lang['CESyncFromMaturityNothingToDo'] ?? 'All control effectiveness values already exist. Manual entries were not changed.');
    }

    $status = 200;
    $status_message = get_alert(true);
    $data = array_merge(['risk_id' => $display_risk_id], $result);

    return json_response($status, $status_message, $data);
}

/*****************************************************************
 * FUNCTION: CE MATURITY DRIFT REPORT (Phase 7)                  *
 * GET id: display risk ID (external format)                               *
 ****************************************************************/
function getCeDriftApi()
{
    global $lang, $escaper;

    $display_risk_id = (int) get_param('GET', 'id', 0);
    if ($display_risk_id <= 0) {
        $display_risk_id = (int) get_param('POST', 'id', 0);
    }

    if ($display_risk_id <= 0) {
        return json_response(400, $escaper->escapeHtml($lang['YouNeedToSpecifyAnIdParameter'] ?? 'You need to specify an id parameter.'), []);
    }

    api_guard_risk_mitigation_tab($display_risk_id);

    $risk = get_risk_by_id($display_risk_id);
    if (count($risk) === 0) {
        return json_response(400, $escaper->escapeHtml($lang['InvalidRiskID'] ?? 'Invalid risk ID.'), []);
    }

    if (!file_exists(realpath(__DIR__ . '/ce_drift.php'))) {
        return json_response(500, 'CE drift module is not available.', []);
    }

    require_once(realpath(__DIR__ . '/ce_drift.php'));

    $internal_risk_id = get_internal_risk_id($display_risk_id);
    $report = ce_detect_maturity_drift($internal_risk_id);
    $data = array_merge(['risk_id' => $display_risk_id], $report);
    $data['items'] = array_values($report['items']);

    return json_response(200, get_alert(true), $data);
}

/*****************************************************************
 * FUNCTION: APPLY TARGET CONTROLS (control lifecycle promotion)   *
 * POST id: display risk_id; optional control_id for one control   *
 ****************************************************************/
function applyTargetControlsApi()
{
    global $lang, $escaper;

    $display_risk_id = (int) get_param('POST', 'id', 0);
    if ($display_risk_id <= 0) {
        $display_risk_id = (int) get_param('GET', 'id', 0);
    }

    if ($display_risk_id <= 0) {
        return json_response(400, $escaper->escapeHtml($lang['YouNeedToSpecifyAnIdParameter'] ?? 'You need to specify an id parameter.'), []);
    }

    api_guard_risk_mitigation_tab($display_risk_id);

    $risk = get_risk_by_id($display_risk_id);
    if (count($risk) === 0) {
        return json_response(400, $escaper->escapeHtml($lang['InvalidRiskID'] ?? 'Invalid risk ID.'), []);
    }

    if (!file_exists(realpath(__DIR__ . '/ce_drift.php'))) {
        return json_response(500, 'CE drift module is not available.', []);
    }

    require_once(realpath(__DIR__ . '/ce_drift.php'));

    $internal_risk_id = get_internal_risk_id($display_risk_id);
    $control_id = (int) get_param('POST', 'control_id', 0);
    if ($control_id <= 0) {
        $control_id = (int) get_param('GET', 'control_id', 0);
    }

    $control_ids = [];
    $raw_ids = get_param('POST', 'control_ids', '');
    if ($raw_ids === '' || $raw_ids === null) {
        $raw_ids = get_param('GET', 'control_ids', '');
    }
    if (is_array($raw_ids)) {
        $control_ids = array_map('intval', $raw_ids);
    } elseif (is_string($raw_ids) && trim($raw_ids) !== '') {
        $control_ids = array_map('intval', explode(',', $raw_ids));
    }

    $result = ce_apply_target_controls(
        $internal_risk_id,
        $control_id > 0 ? $control_id : null,
        $control_ids !== [] ? $control_ids : null,
        (int) get_param('POST', 'owner_user_id', 0) ?: null,
        (string) get_param('POST', 'due_date', '') ?: null
    );

    $created = (int) ($result['created'] ?? $result['applied'] ?? 0);
    $skipped = (int) ($result['skipped'] ?? 0);
    $status_key = (string) ($result['status'] ?? 'ok');

    if ($created > 0) {
        $detail = sprintf(
            $lang['CreateImplementationPlanSuccessDetail'] ?? 'Created %1$d implementation action(s). %2$d skipped. Risk and CE are unchanged until actions are completed.',
            $created,
            $skipped
        );
        set_alert(true, 'good', $detail);
    } elseif ($status_key === 'table_missing') {
        set_alert(true, 'bad', $lang['ControlActionsTableMissing'] ?? 'Control actions table is not installed. Run database upgrade.');
    } elseif ($status_key === 'no_controls') {
        set_alert(true, 'bad', $lang['CESyncFromMaturityNoControls'] ?? 'No mitigation controls are linked to this risk.');
    } elseif ($status_key === 'control_not_linked') {
        set_alert(true, 'bad', $lang['ApplyTargetControlNotLinked'] ?? 'That control is not linked to this risk mitigation.');
    } elseif ($status_key === 'nothing_to_apply') {
        $primary = (string) ($result['primary_skip_reason'] ?? '');
        if ($primary === 'open_action_exists') {
            $detail = $lang['CreateImplementationPlanOpenExists'] ?? 'An open implementation action already exists for the selected control(s). Complete or cancel it before creating a new plan.';
        } elseif ($primary === 'already_at_target') {
            $detail = $lang['CreateImplementationPlanAlreadyAtTarget'] ?? 'Planned CE already matches current CE (or catalog maturity is at target). Update planned CE values or set desired maturity on controls to create new actions.';
        } elseif ($primary === 'no_target_maturity') {
            $detail = $lang['CreateImplementationPlanNoTarget'] ?? 'No target maturity or planned CE difference was found on the selected controls.';
        } elseif ($primary === 'manual_ce') {
            $detail = $lang['CreateImplementationPlanManualOnly'] ?? 'Controls use manual CE with no planned difference. Edit planned CE on the Mitigation tab first.';
        } else {
            $detail = sprintf(
                $lang['CreateImplementationPlanNothingToDoDetail'] ?? 'No new implementation actions could be created (%1$d control(s) skipped). Update planned CE or desired maturity, or complete existing open actions.',
                $skipped
            );
        }
        set_alert(true, 'bad', $detail);
    } else {
        set_alert(true, 'bad', $lang['CreateImplementationPlanNothingToDo'] ?? 'No new implementation actions could be created.');
    }

    $data = array_merge(['risk_id' => $display_risk_id], $result);
    $data['applied'] = $created;
    $data['promoted'] = $created;

    return json_response(200, get_alert(true), $data);
}

/** Alias for legacy apply-target-controls route */
function createImplementationPlanApi()
{
    return applyTargetControlsApi();
}

/*****************************************************************
 * FUNCTION: LIST CONTROL IMPLEMENTATION ACTIONS FOR RISK          *
 * GET id: display risk_id                                         *
 ****************************************************************/
function getControlActionsForRiskApi()
{
    global $lang, $escaper;

    $display_risk_id = (int) get_param('GET', 'id', 0);
    if ($display_risk_id <= 0) {
        $display_risk_id = (int) get_param('GET', 'risk_id', 0);
    }

    if ($display_risk_id <= 0) {
        return json_response(400, $escaper->escapeHtml($lang['YouNeedToSpecifyAnIdParameter'] ?? 'You need to specify an id parameter.'), []);
    }

    api_guard_risk_mitigation_tab($display_risk_id);

    require_once(realpath(__DIR__ . '/ce_control_actions.php'));

    $internal_risk_id = get_internal_risk_id($display_risk_id);
    $actions = ce_control_actions_list_for_risk($internal_risk_id);

    return json_response(200, get_alert(true), [
        'risk_id' => $display_risk_id,
        'actions' => $actions,
    ]);
}

/*****************************************************************
 * FUNCTION: COMPLETE CONTROL IMPLEMENTATION ACTION                *
 * POST id: control_actions.id                                     *
 ****************************************************************/
function completeControlActionApi()
{
    global $lang, $escaper;

    $action_id = (int) get_param('POST', 'id', 0);
    if ($action_id <= 0) {
        $action_id = (int) get_param('GET', 'id', 0);
    }

    if ($action_id <= 0) {
        return json_response(400, $escaper->escapeHtml($lang['YouNeedToSpecifyAnIdParameter'] ?? 'You need to specify an id parameter.'), []);
    }

    require_once(realpath(__DIR__ . '/ce_control_actions.php'));

    $action = ce_control_action_get($action_id);
    if ($action === false) {
        return json_response(404, $escaper->escapeHtml($lang['InvalidControlActionID'] ?? 'Invalid control action ID.'), []);
    }

    $display_risk_id = get_display_risk_id((int) ($action['risk_id'] ?? 0));
    api_guard_risk_mitigation_tab($display_risk_id);

    $result = ce_complete_control_action($action_id);
    if (empty($result['ok'])) {
        $reason = (string) ($result['reason'] ?? 'failed');
        set_alert(true, 'bad', $lang['CompleteImplementationFailed'] ?? 'Could not complete implementation action.');
        return json_response(400, get_alert(true), array_merge(['action_id' => $action_id], $result));
    }

    set_alert(true, 'good', $lang['CompleteImplementationSuccess'] ?? 'Implementation completed. Control maturity, CE, and risk scores were updated.');
    return json_response(200, get_alert(true), array_merge(['action_id' => $action_id], $result));
}

/*****************************************************************
 * FUNCTION: UPDATE CONTROL ACTION STATUS                          *
 * POST id, status=planned|in_progress|implemented|verified         *
 ****************************************************************/
function updateControlActionStatusApi()
{
    global $lang, $escaper;

    $action_id = (int) get_param('POST', 'id', 0);
    $status = (string) get_param('POST', 'status', '');

    if ($action_id <= 0 || $status === '') {
        return json_response(400, $escaper->escapeHtml($lang['YouNeedToSpecifyAnIdParameter'] ?? 'You need to specify an id parameter.'), []);
    }

    require_once(realpath(__DIR__ . '/ce_control_actions.php'));

    $action = ce_control_action_get($action_id);
    if ($action === false) {
        return json_response(404, $escaper->escapeHtml($lang['InvalidControlActionID'] ?? 'Invalid control action ID.'), []);
    }

    $display_risk_id = get_display_risk_id((int) ($action['risk_id'] ?? 0));
    api_guard_risk_mitigation_tab($display_risk_id);

    if (!ce_control_action_update_status($action_id, $status)) {
        return json_response(400, $escaper->escapeHtml($lang['InvalidStatus'] ?? 'Invalid status.'), []);
    }

    set_alert(true, 'good', $lang['ControlActionStatusUpdated'] ?? 'Action status updated.');
    return json_response(200, get_alert(true), ['action_id' => $action_id, 'status' => $status]);
}

/** @deprecated Use applyTargetControlsApi() */
function promoteCePlannedToCurrentApi()
{
    return applyTargetControlsApi();
}

/*****************************************************************
 * FUNCTION: CONTROL RECOMMENDATIONS (Decision Intelligence)       *
 * GET id: display risk_id; optional target_risk (display scale)   *
 ****************************************************************/
function getControlRecommendationsApi()
{
    global $lang, $escaper;

    $display_risk_id = (int) get_param('GET', 'id', 0);
    if ($display_risk_id <= 0) {
        $display_risk_id = (int) get_param('POST', 'id', 0);
    }
    if ($display_risk_id <= 0) {
        $display_risk_id = (int) get_param('GET', 'risk_id', 0);
    }

    if ($display_risk_id <= 0) {
        return json_response(400, $escaper->escapeHtml($lang['YouNeedToSpecifyAnIdParameter'] ?? 'You need to specify an id parameter.'), []);
    }

    api_guard_risk_mitigation_tab($display_risk_id);

    $risk = get_risk_by_id($display_risk_id);
    if (count($risk) === 0) {
        return json_response(400, $escaper->escapeHtml($lang['InvalidRiskID'] ?? 'Invalid risk ID.'), []);
    }

    if (!file_exists(realpath(__DIR__ . '/ce_control_recommendations.php'))) {
        return json_response(500, 'Control recommendations module is not available.', []);
    }

    require_once(realpath(__DIR__ . '/ce_control_recommendations.php'));
    require_once(realpath(__DIR__ . '/ce_control_library_db.php'));

    $target_risk_raw = get_param('GET', 'target_risk', null);
    if ($target_risk_raw === null || $target_risk_raw === '') {
        $target_risk_raw = get_param('POST', 'target_risk', null);
    }
    $target_risk = ($target_risk_raw !== null && $target_risk_raw !== '' && is_numeric($target_risk_raw))
        ? (float) $target_risk_raw
        : null;

    $data = ce_get_control_recommendations($display_risk_id, $target_risk);
    if ($data === false) {
        return json_response(400, $escaper->escapeHtml($lang['InvalidRiskID'] ?? 'Invalid risk ID.'), []);
    }

    $library = ce_get_control_library($display_risk_id, [
        'limit' => 12,
        'min_score' => 0.0,
    ]);
    $data['library_controls'] = $library;
    $data['ai_input'] = ce_control_library_ai_input_from_top($library);
    $data['recommendation_source'] = 'ce_control_library';

    return json_response(200, get_alert(true), $data);
}

/*****************************************************************
 * FUNCTION: GET CONTROL COVERAGE ANALYTICS (P2)                 *
 * GET id: framework_controls.id                                 *
 ****************************************************************/
function getControlCoverageApi()
{
    global $lang, $escaper;

    api_rbac_require('governance', $escaper->escapeHtml($lang['NoPermissionForGovernance'] ?? 'Governance permission required'));

    $control_id = (int) get_param('GET', 'id', 0);
    if ($control_id <= 0) {
        $control_id = (int) get_param('POST', 'id', 0);
    }

    if ($control_id <= 0) {
        return json_response(400, $escaper->escapeHtml($lang['YouNeedToSpecifyAnIdParameter'] ?? 'You need to specify an id parameter.'), []);
    }

    if (!file_exists(realpath(__DIR__ . '/ce_control_coverage.php'))) {
        return json_response(500, 'Control coverage module is not available.', []);
    }

    require_once(realpath(__DIR__ . '/ce_control_coverage.php'));

    $db = db_open();
    $stmt = $db->prepare('SELECT id FROM framework_controls WHERE id = :id AND deleted = 0 LIMIT 1');
    $stmt->bindValue(':id', $control_id, PDO::PARAM_INT);
    $stmt->execute();
    $exists = (bool) $stmt->fetchColumn();
    db_close($db);

    if (!$exists) {
        return json_response(404, $escaper->escapeHtml($lang['InvalidControlID'] ?? 'Invalid control ID.'), []);
    }

    $data = ce_get_control_coverage($control_id);

    return json_response(200, $escaper->escapeHtml($lang['Success'] ?? 'Success'), $data);
}

/*****************************************************************
 * FUNCTION: SAVEREVIEW - SAVE A REVIEW FROM EXTERNAL APP*
 * PARAM: id: display risk ID (see risk_parse_input_id())
 ****************************************************************/
function saveReview(){
    global $lang, $escaper;

    $id = get_param("POST", "id", false);
    $data = array();
    if (!$id)
    {
        $status = 400;
        $status_message = $escaper->escapeHtml($lang['YouNeedToSpecifyAnIdParameter']);
        return json_response($status, $status_message, $data);
    }


    $risk = get_risk_by_id($id);
    // If the risk doesn't exist, return;
    if(count($risk) == 0){
        $status = 400;
        $status_message = $escaper->escapeHtml($lang['InvalidRiskID']);
        return json_response($status, $status_message, $data);
    }

    api_guard_risk_review_tab((int) $id);

    $risk_level = get_risk_level_name_for_scoring($risk[0], 'inherent');

    // Check that the user has permission to review this risk level
    $approved = check_review_permission_by_risk_id($id);
    if (!$approved){
        $status = 400;
        $params = array(
            'risk_level' => $risk_level
        );
        $status_message = _lang('RiskReviewPermission', $params);
        return json_response($status, $status_message);
    }

    $status = "Mgmt Reviewed";
    $review = (int)get_param('POST', 'review');
    $next_step = (int)get_param('POST', 'next_step');
    $reviewer = $_SESSION['uid'];
    $comments = get_param('POST', 'comments');
    $custom_date = get_param('POST', 'custom_date');

    if ($custom_date == "yes")
    {
        $custom_review = get_param('POST', 'next_review');

        // Check the date format
        if (!validate_date($custom_review, get_default_date_format()))
        {
            $custom_review = "0000-00-00";
        }
        // Otherwise, set the proper format for submitting to the database
        else
        {
            $custom_review = get_standard_date_from_default_format($custom_review);
        }
    }
    else {
        $custom_review = "0000-00-00";
        $risk_level = get_risk_level_name_for_scoring($risk[0], 'inherent');
        $residual_risk_level = get_risk_level_name_for_scoring($risk[0], 'residual');
        $risk_id = (int)$risk[0]['id'];

        // If next_review_date_uses setting is Residual Risk.
        if(get_setting('next_review_date_uses') == "ResidualRisk")
        {
            $custom_review = next_review($residual_risk_level, $risk_id, $custom_review, false, false, date("Y-m-d"));
        }
        // If next_review_date_uses setting is Inherent Risk.
        else
        {
            $custom_review = next_review($risk_level, $risk_id, $custom_review, false, false, date("Y-m-d"));
        }
        $custom_review = get_standard_date_from_default_format($custom_review);
    }

    $data = array(
        'risk_id' => $id
    );

    submit_management_review($id, $status, $review, $next_step, $reviewer, $comments, $custom_review);
    
    if ($next_step == 2) {
        $project = get_param('POST', 'project', 0);
        $prefix = 'new-projval-prfx-';
        if (startsWith($project, $prefix)) {//It's a new project's name
            $name = substr($project, strlen($prefix));
            if (rbac_api_can('add_projects')) {
                $project = add_name("projects", try_encrypt($name));
                set_alert(true, "good", $lang['SuccessCreateProject']);
            } else {
                set_alert(true, "bad", $lang['NoAddProjectPermission']);
            }
        }

        if (ctype_digit((string)$project)) {
            update_risk_project((int)$project, risk_parse_input_id($id));
            set_alert(true, "good", $lang['SuccessSetProject']);
        } else {
            set_alert(true, "bad", $lang['ThereWasAProblemWithAddingTheProject']);
        }
    }

    $status = 200;
    $status_message = $lang['Success'];
    return json_response($status, $status_message, $data);
}

/*****************************
 * FUNCTION: GET RSIK LEVELS *
 *****************************/
function risk_levels(){
    global $lang;

    api_rbac_require('riskmanagement');

    $risk_levels = get_risk_levels();
    $results = array();
    foreach($risk_levels as $risk_level){
        $results[] = array(
            'value' => $risk_level['value'],
            'name' => $risk_level['display_name'],
            'color' => $risk_level['color'],
        );
    }

    $data = array(
        'risk_levels' => $results
    );
    $status = 200;
    $status_message = $lang['Success'];

    return json_response($status, $status_message, $data);
}

/*****************************************************************
 * FUNCTION: SET CUSTOM DISPLAY COLUMNS *
 ****************************************************************/
function setCustomDisplay(){
    api_guard_authenticated();
    $_SESSION['custom_display_settings'] = isset($_POST['columns']) ? $_POST['columns'] : array();
    save_custom_display_settings();
}
/*****************************************************************
 * FUNCTION: SET CUSTOM AUDITS COLUMNS *
 ****************************************************************/
function setCustomAuditsColumn(){
    api_rbac_require('compliance');
    $_SESSION['custom_audits_columns'] = isset($_POST['columns']) ? $_POST['columns'] : array();
}

/****************************
 * FUNCTION: DELETE MAPPING *
 ****************************/
function deleteMapping(){
    global $lang;

    api_guard_system_admin();

    // If the extra directory exists
    if (is_dir(realpath(__DIR__ . '/../extras/import-export')))
    {
        // But the extra is not activated
        if (!import_export_extra()){
            $status = 400;
            $status_message = $lang['ActivateTheImportExportExtra'];
            set_alert(true, "bad", $lang['ActivateTheImportExportExtra']);
        }
        // Once it has been activated
        else
        {
            // Include the Import-Export Extra
            require_once(realpath(__DIR__ . '/../extras/import-export/index.php'));

            $id = $_POST['id'];
            delete_mapping($id);

            $status = 200;
            $status_message = $lang['Success'];
            set_alert(true, "good", $lang['DeletedMappingSuccess']);
        }
    }


    return json_response($status, $status_message);
}

/*****************************************************
 * FUNCTION: UPDATE ALL QUESTIONS FOR ONE ASSESSMENT *
 *****************************************************/
function updateAssessment(){
    global $lang, $escaper;

    api_rbac_require('assessments');

    $rows = json_decode($_POST['assessments'], true);
    $assessment_id = (int)$_GET["assessment_id"];
    if(assessments_extra()){
        require_once(realpath(__DIR__ . '/../extras/assessments/index.php'));
    }
    foreach($rows as $row){
        $question_id = $row['question_id'];
        $question = $row['question'];
        $answer = [];
        $submit_risk = [];
        $answer_id = [];
        $risk_subject = [];
        $risk_score = [];
        $risk_owner = [];
        $assets_asset_groups = [];
        $assessment_scoring_ids = [];

        foreach($row['answers'] as $answerRow){
            $answer[]       = $answerRow['answer'];
            $submit_risk[]  = $answerRow['submit_risk'];
            $answer_id[]    = $answerRow['answer_id'];
            $risk_subject[] = $answerRow['risk_subject'];
//            $risk_score[]   = $answerRow['risk_score'];
            $risk_owner[]   = $answerRow['risk_owner'];
            $assets_asset_groups[$answerRow['answer_id']] = isset($answerRow['assets_asset_groups']) ? $answerRow['assets_asset_groups'] : [];

            $data = array(
                'scoring_method' => $answerRow['scoring_method'],

                // Classic Risk Scoring Inputs
                'CLASSIClikelihood' => $answerRow['likelihood'],
                'CLASSICimpact' =>  $answerRow['impact'],

                // CVSS Risk Scoring Inputs
                'CVSSAccessVector' => $answerRow['AccessVector'],
                'CVSSAccessComplexity' => $answerRow['AccessComplexity'],
                'CVSSAuthentication' => $answerRow['Authentication'],
                'CVSSConfImpact' => $answerRow['ConfImpact'],
                'CVSSIntegImpact' => $answerRow['IntegImpact'],
                'CVSSAvailImpact' => $answerRow['AvailImpact'],
                'CVSSExploitability' => $answerRow['Exploitability'],
                'CVSSRemediationLevel' => $answerRow['RemediationLevel'],
                'CVSSReportConfidence' => $answerRow['ReportConfidence'],
                'CVSSCollateralDamagePotential' => $answerRow['CollateralDamagePotential'],
                'CVSSTargetDistribution' => $answerRow['TargetDistribution'],
                'CVSSConfidentialityRequirement' => $answerRow['ConfidentialityRequirement'],
                'CVSSIntegrityRequirement' => $answerRow['IntegrityRequirement'],
                'CVSSAvailabilityRequirement' => $answerRow['AvailabilityRequirement'],
                // DREAD Risk Scoring Inputs
                'DREADDamage' => $answerRow['DREADDamage'],
                'DREADReproducibility' => $answerRow['DREADReproducibility'],
                'DREADExploitability' => $answerRow['DREADExploitability'],
                'DREADAffectedUsers' => $answerRow['DREADAffectedUsers'],
                'DREADDiscoverability' => $answerRow['DREADDiscoverability'],
                // OWASP Risk Scoring Inputs
                'OWASPSkillLevel' => $answerRow['OWASPSkillLevel'],
                'OWASPMotive' => $answerRow['OWASPMotive'],
                'OWASPOpportunity' => $answerRow['OWASPOpportunity'],
                'OWASPSize' => $answerRow['OWASPSize'],
                'OWASPEaseOfDiscovery' => $answerRow['OWASPEaseOfDiscovery'],
                'OWASPEaseOfExploit' => $answerRow['OWASPEaseOfExploit'],
                'OWASPAwareness' => $answerRow['OWASPAwareness'],
                'OWASPIntrusionDetection' => $answerRow['OWASPIntrusionDetection'],
                'OWASPLossOfConfidentiality' => $answerRow['OWASPLossOfConfidentiality'],
                'OWASPLossOfIntegrity' => $answerRow['OWASPLossOfIntegrity'],
                'OWASPLossOfAvailability' => $answerRow['OWASPLossOfAvailability'],
                'OWASPLossOfAccountability' => $answerRow['OWASPLossOfAccountability'],
                'OWASPFinancialDamage' => $answerRow['OWASPFinancialDamage'],
                'OWASPReputationDamage' => $answerRow['OWASPReputationDamage'],
                'OWASPNonCompliance' => $answerRow['OWASPNonCompliance'],
                'OWASPPrivacyViolation' => $answerRow['OWASPPrivacyViolation'],

                // Custom Risk Scoring
                'Custom' => $answerRow['Custom'],
            );
            if($answerRow['assessment_scoring_id']){
                $risk_score[] = update_assessment_scoring($answerRow['assessment_scoring_id'], $data);
                $assessment_scoring_ids[] = $answerRow['assessment_scoring_id'];
            }
            else{
                $assessment_scoring_ids[] = add_assessment_scoring($data);
            }
        }


        update_assessment_question($assessment_id, $question_id, $question, $answer, $submit_risk, $answer_id, $risk_subject, $risk_score, $risk_owner, $assets_asset_groups, $assessment_scoring_ids);
    }
    $status = 200;
    $status_message = $lang['SavedSuccess'];
    return json_response($status, $escaper->escapeHtml($status_message), NULL);
}

/****************************
 * FUNCTION: GET TABLE DATA *
 ****************************/
function getTableData()
{
    global $escaper;

    api_guard_system_admin();

    // If a table name was not sent
    if (!(isset($_GET['table'])))
        {
            $status = "400";
            $status_message = $escaper->escapeHtml("A table name was not sent.");
            $data = array();
            json_response($status, $status_message, $data);
        }
        else
        {
            // Get the table name
            $table = get_param("GET", 'table');

            // If the table name is valid
            if (is_simplerisk_db_table($table))
            {
                $data = get_full_table($table);
                $status = 200;
                $status_message = "Table retrieved successfully.";

                // Return a JSON response
                json_response($status, $status_message, $data);
            }
            // The table name is not valid
            else
            {
                $status = "400";
                $status_message = $escaper->escapeHtml("An invalid table name was provided.");
                $data = array();
                json_response($status, $status_message, $data);
            }
        }
}

/*******************************************************
 * FUNCTION: GET DATA FOR FRAMEWORK CONTROLS DATATABLE *
 *******************************************************/
function getFrameworkControlsDatatable() {

    global $lang;
    global $escaper;

    // If the customization extra is enabled, shows fields by asset customization
    if (customization_extra()) {
        // Load the extra
        require_once(realpath(__DIR__ . '/../extras/customization/index.php'));

        $active_fields = get_active_fields("control", "", 2);
    }

    api_rbac_require('governance', $escaper->escapeHtml($lang['NoPermissionForGovernance']));

    // REM-01 (AUD-F-001): Enforce Unified RBAC cm.catalog.view so legacy governance cannot bypass CM scope
    if (function_exists('table_exists') && table_exists('cm_legacy_control_registry')) {
        require_once realpath(__DIR__ . '/rbac_unified.php');
        $uid = (int) ($_SESSION['uid'] ?? 0);
        if ($uid <= 0 || !rbac_can($uid, 'cm.catalog.view')) {
            http_response_code(403);
            echo json_encode(['draw' => (int) ($_POST['draw'] ?? 1), 'data' => [], 'recordsTotal' => 0, 'recordsFiltered' => 0, 'error' => 'Permission denied (cm.catalog.view required).']);
            exit;
        }
    }

    // OPT-02: Capture required session flag before releasing session lock for concurrent read-only requests
    $uid = (int) ($_SESSION['uid'] ?? 0);
    $canAddNewControls = !empty($_SESSION['add_new_controls']);
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }

    if (file_exists(realpath(__DIR__ . '/ce_control_coverage.php'))) {
        require_once(realpath(__DIR__ . '/ce_control_coverage.php'));
    }

        $draw = isset($_POST['draw']) ? (int) $_POST['draw'] : 1;
        $start = isset($_POST['start']) ? max(0, (int) $_POST['start']) : 0;
        $length = isset($_POST['length']) ? (int) $_POST['length'] : 10;
        $control_class = isset($_POST['control_class']) ? $_POST['control_class'] : [];
        $control_phase = isset($_POST['control_phase']) ? $_POST['control_phase'] : [];
        $control_family = isset($_POST['control_family']) ? $_POST['control_family'] : [];
        $control_owner = isset($_POST['control_owner']) ? $_POST['control_owner'] : [];
        $control_framework = isset($_POST['control_framework']) ? $_POST['control_framework'] : [];
        $control_priority = isset($_POST['control_priority']) ? $_POST['control_priority'] : [];
        $control_type = isset($_POST['control_type']) ? $_POST['control_type'] : [];
        $control_status = isset($_POST['control_status']) ? $_POST['control_status'] : [];
        $control_text = $_POST['control_text'] ?? '';

        // OPT-03: Genuine server-side SQL pagination (bounded max 100 rows, no full 1,803-row load)
        $paged = get_framework_controls_paginated([
            'control_class' => $control_class,
            'control_phase' => $control_phase,
            'control_owner' => $control_owner,
            'control_family' => $control_family,
            'control_framework' => $control_framework,
            'control_priority' => $control_priority,
            'control_type' => $control_type,
            'control_status' => $control_status,
            'control_text' => $control_text,
        ], [
            'mode' => 'detail',
            'start' => $start,
            'length' => $length,
        ]);
        $controls = $paged['rows'];
        $recordsTotal = get_framework_controls_count();
        $recordsFiltered = $paged['recordsFiltered'];

        $data = array();
        $legacyReadOnly = in_array(strtolower(trim((string) get_setting('gov_legacy_readonly_enabled', '0'))), ['1', 'true', 'yes', 'on'], true);

        // OPT-04: Pre-fetch Details auxiliary data in bounded batch queries (eliminates 7*N N+1 queries)
        $pageControlIds = array_map(static fn(array $c): int => (int) ($c['id'] ?? 0), $controls);
        $traceabilityEnabled = in_array(strtolower(trim((string) get_setting('gov_control_family_ui_enabled', '1'))), ['1', 'true', 'yes', 'on'], true)
            && function_exists('table_exists') && table_exists('cm_legacy_control_registry');
        $mappingCountsByControl = [];
        if ($traceabilityEnabled && !empty($pageControlIds) && $uid > 0 && is_file(__DIR__ . '/cm/CmTraceabilityService.php')) {
            require_once __DIR__ . '/cm/CmTraceabilityService.php';
            $traceDb = db_open();
            try {
                $mappingCountsByControl = \Cm\CmTraceabilityService::getLegacyMappingCountsBatch($traceDb, $uid, $pageControlIds);
            } catch (\Throwable $e) {
                $mappingCountsByControl = [];
            } finally {
                db_close($traceDb);
            }
        }
        $batchContext = !empty($pageControlIds) ? [
            'frameworks_by_control' => get_mapping_control_frameworks_batch($pageControlIds),
            'assets_by_control' => get_control_to_assets_batch($pageControlIds),
            'control_type_map' => get_control_type_name_map(),
            'coverage_by_control' => function_exists('ce_get_controls_coverage_batch')
                ? ce_get_controls_coverage_batch($pageControlIds)
                : [],
            'traceability_enabled' => $traceabilityEnabled,
            'legacy_mapping_counts_by_control' => $mappingCountsByControl,
        ] : [];

        foreach ($controls as $control) {
            if ($legacyReadOnly) {
                $edit = "<span class='badge bg-secondary'>Read-Only</span>";
                $clone = "";
                $delete = "";
            } else {
                $edit = "<a href='#' class='btn btn-success ms-1 control-block--edit' title='{$escaper->escapeHtml($lang['Edit'])}' data-id='{$escaper->escapeHtml($control['id'])}'><i class='fa fa-edit'></i></a>";
                // Remove clone button if user has no permission for add new controls
                if(!$canAddNewControls) {
                    $clone = "";
                } else { // Add clone button if user has the permission
                    $clone = "<a href='#' class='btn btn-submit ms-1 control-block--clone' title='{$escaper->escapeHtml($lang['Clone'])}' data-id='{$escaper->escapeHtml($control['id'])}'><i class='fa fa-clone'></i></a>";
                }
                $delete = "<a href='' class='btn btn-primary control-block--delete' title='{$escaper->escapeHtml($lang['Delete'])}' data-id='{$escaper->escapeHtml($control['id'])}'><i class='fa fa-trash'></i></a>";
            }
            // OPT-06: Do not render inactive deletion checkboxes in Read-Only mode
            $deleteCheckboxHtml = $legacyReadOnly
                ? "<div class='col-sm-12 col-md-8'></div>"
                : "<div class='col-sm-12 col-md-8 checkbox-in-div'>
                                <input type='checkbox' name='control_ids[]' value='{$escaper->escapeHtml($control['id'])}' class='form-check-input'>
                                <span>This control is marked for deletion</span>
                            </div>";
            $html = "
                <div class='control-block item-block clearfix'>
                    <div class='control-block--header clearfix' data-project='' style='padding: 1.25rem;'>
                        <div class='row mb-2'>
                            {$deleteCheckboxHtml}
                            <div class='col-sm-12 col-md-4 text-end control-block--row'>
                                {$delete}{$clone}{$edit}
                            </div>
                        </div>
                        <div class='control-block--row control-content pb-0'>
                            <div class='row'>
                                <div class='col-12 control-detail-tabs-panel'>" .
                                    display_control_detail_tabs_view(
                                        $control,
                                        customization_extra() ? $active_fields : null,
                                        $batchContext
                                    ) . "
                                </div>
                            </div>
            ";
            $html .= "
                        </div>
                    </div>
                </div>
            ";
            $data[] = [$html];
        }
        // OPT-05: Only recompute the 5 filter dropdown lists when explicitly requested
        $refreshFilters = !empty($_POST['refresh_filters']);
        $result = array(
            'draw' => $draw,
            'data' => $data,
            'recordsTotal' => $recordsTotal,
            'recordsFiltered' => $recordsFiltered,
        );
        if ($refreshFilters) {
            $result['classList'] = getAvailableControlClassList($control_framework);
            $result['phaseList'] = getAvailableControlPhaseList($control_framework);
            $result['familyList'] = getAvailableControlFamilyList($control_framework);
            $result['ownerList'] = getAvailableControlOwnerList($control_framework);
            $result['priorityList'] = getAvailableControlPriorityList($control_framework);
        }
        echo json_encode($result);
        exit;
}

/*******************************************************
 * FUNCTION: GET TABULAR DATA FOR FRAMEWORK CONTROLS   *
 *******************************************************/
function getFrameworkControlsListDatatable() {

    global $lang;
    global $escaper;

    api_rbac_require('governance', $escaper->escapeHtml($lang['NoPermissionForGovernance']));

    // REM-01 (AUD-F-001): Enforce Unified RBAC cm.catalog.view so legacy governance cannot bypass CM scope
    if (function_exists('table_exists') && table_exists('cm_legacy_control_registry')) {
        require_once realpath(__DIR__ . '/rbac_unified.php');
        $uid = (int) ($_SESSION['uid'] ?? 0);
        if ($uid <= 0 || !rbac_can($uid, 'cm.catalog.view')) {
            http_response_code(403);
            echo json_encode(['draw' => (int) ($_POST['draw'] ?? 1), 'data' => [], 'recordsTotal' => 0, 'recordsFiltered' => 0, 'error' => 'Permission denied (cm.catalog.view required).']);
            exit;
        }
    }

    // OPT-02: Capture required session flag before releasing session lock for concurrent read-only requests
    $sessionDeleteControls = !empty($_SESSION['delete_controls']);
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }

    $draw = isset($_POST['draw']) ? (int) $_POST['draw'] : 1;
    $start = isset($_POST['start']) ? max(0, (int) $_POST['start']) : 0;
    $length = isset($_POST['length']) ? (int) $_POST['length'] : 25;
    $order_col = isset($_POST['order'][0]['column']) ? (int) $_POST['order'][0]['column'] : -1;
    $order_dir = isset($_POST['order'][0]['dir']) ? (string) $_POST['order'][0]['dir'] : 'asc';
    $control_class = isset($_POST['control_class']) ? $_POST['control_class'] : [];
    $control_phase = isset($_POST['control_phase']) ? $_POST['control_phase'] : [];
    $control_family = isset($_POST['control_family']) ? $_POST['control_family'] : [];
    $control_owner = isset($_POST['control_owner']) ? $_POST['control_owner'] : [];
    $control_framework = isset($_POST['control_framework']) ? $_POST['control_framework'] : [];
    $control_priority = isset($_POST['control_priority']) ? $_POST['control_priority'] : [];
    $control_type = isset($_POST['control_type']) ? $_POST['control_type'] : [];
    $control_status = isset($_POST['control_status']) ? $_POST['control_status'] : [];
    $control_text = $_POST['control_text'] ?? '';
    $control_name = trim((string) ($_POST['control_name'] ?? ''));
    $control_origin = trim((string) ($_POST['control_origin'] ?? ''));

    // OPT-03: Genuine server-side SQL pagination with column pruning & bounded max 100 rows
    $paged = get_framework_controls_paginated([
        'control_class' => $control_class,
        'control_phase' => $control_phase,
        'control_owner' => $control_owner,
        'control_family' => $control_family,
        'control_framework' => $control_framework,
        'control_priority' => $control_priority,
        'control_type' => $control_type,
        'control_status' => $control_status,
        'control_text' => $control_text,
        'control_name' => $control_name,
        'control_origin' => $control_origin,
    ], [
        'mode' => 'list',
        'start' => $start,
        'length' => $length,
        'order_col' => $order_col,
        'order_dir' => $order_dir,
    ]);
    $controls = $paged['rows'];
    $recordsTotal = get_framework_controls_count();
    $recordsFiltered = $paged['recordsFiltered'];
    $legacyReadOnly = in_array(strtolower(trim((string) get_setting('gov_legacy_readonly_enabled', '0'))), ['1', 'true', 'yes', 'on'], true);
    $can_delete = !$legacyReadOnly && $sessionDeleteControls;
    $data = array();

    if (!function_exists('ce_design_resolve_li_fractions')) {
        $design_lib = realpath(__DIR__ . '/ce_design_operating.php');
        if ($design_lib !== false) {
            require_once $design_lib;
        }
    }

    foreach ($controls as $control) {

        $control_id = (int) $control['id'];
        $select_value = $can_delete ? $control_id : '';

        $ctrl_num = trim((string) ($control['control_number'] ?? ''));
        $id_code_html = "<strong>#{$control_id}</strong>"
            . ($ctrl_num !== '' ? ("<div><small class='text-muted'>" . $escaper->escapeHtml($ctrl_num) . "</small></div>") : '');

        $short_name = $escaper->escapeHtml($control['short_name'] ?? '');
        $owner_name = $escaper->escapeHtml($control['control_owner_name'] ?? $lang['Unassigned']);
        $status_label = !empty($control['control_status']) ? $lang['Pass'] : $lang['Fail'];
        $status_html = $escaper->escapeHtml($status_label);

        $de_html = '—';
        if (function_exists('ce_design_resolve_li_fractions')) {
            $li = ce_design_resolve_li_fractions($control, $control_id);
            $de_frac = max((float) ($li['de_l'] ?? 0), (float) ($li['de_i'] ?? 0), (float) ($li['legacy'] ?? 0));
            if ($de_frac > 1e-6) {
                $de_pct = round($de_frac * 100.0, 1);
                $de_html = $escaper->escapeHtml(
                    rtrim(rtrim(number_format($de_pct, 1, '.', ''), '0'), '.') . '%'
                );
            }
        } elseif (isset($control['ce_design_percent']) && $control['ce_design_percent'] !== '' && $control['ce_design_percent'] !== null) {
            $raw = (float) $control['ce_design_percent'];
            $de_pct = $raw <= 1.0 + 1e-9 ? $raw * 100.0 : $raw;
            if ($de_pct > 1e-6) {
                $de_html = $escaper->escapeHtml(
                    rtrim(rtrim(number_format($de_pct, 1, '.', ''), '0'), '.') . '%'
                );
            }
        }

        if ($legacyReadOnly) {
            $actions = "<span class='badge bg-secondary'>Read-Only</span>";
        } else {
            $edit = "<a href='#' class='btn btn-success btn-sm control-block--edit' title='{$escaper->escapeHtml($lang['Edit'])}' data-id='{$escaper->escapeHtml($control_id)}'><i class='fa fa-edit'></i></a>";
            $delete = $can_delete
                ? " <a href='#' class='btn btn-primary btn-sm control-block--delete' title='{$escaper->escapeHtml($lang['Delete'])}' data-id='{$escaper->escapeHtml($control_id)}'><i class='fa fa-trash'></i></a>"
                : '';
            $actions = $edit . $delete;
        }

        $data[] = [
            $select_value,
            $id_code_html,
            $short_name,
            $de_html,
            $owner_name,
            $status_html,
            $actions,
        ];
    }

    // OPT-05: Only recompute the 5 filter dropdown lists when explicitly requested
    $refreshFilters = !empty($_POST['refresh_filters']);
    $result = array(
        'draw' => $draw,
        'data' => $data,
        'recordsTotal' => $recordsTotal,
        'recordsFiltered' => $recordsFiltered,
    );
    if ($refreshFilters) {
        $result['classList'] = getAvailableControlClassList($control_framework);
        $result['phaseList'] = getAvailableControlPhaseList($control_framework);
        $result['familyList'] = getAvailableControlFamilyList($control_framework);
        $result['ownerList'] = getAvailableControlOwnerList($control_framework);
        $result['priorityList'] = getAvailableControlPriorityList($control_framework);
    }
    echo json_encode($result);
    exit;
}

/**************************************************************
 * FUNCTION: GET PENDING APPROVAL CONTROLS DATATABLE *
 **************************************************************/
function getFrameworkControlsPendingApprovalDatatable()
{
    global $lang, $escaper;

    api_rbac_require('governance', $escaper->escapeHtml($lang['NoPermissionForGovernance']));

    if (!function_exists('control_lifecycle_list_pending_approvals')) {
        require_once realpath(__DIR__ . '/control_lifecycle.php');
    }

    $draw = isset($_POST['draw']) ? (int) $_POST['draw'] : 1;
    $start = isset($_POST['start']) ? (int) $_POST['start'] : 0;
    $length = isset($_POST['length']) ? (int) $_POST['length'] : 25;
    $name_filter = trim((string) ($_POST['control_name'] ?? ''));

    $controls = control_lifecycle_list_pending_approvals($name_filter);
    $recordsFiltered = count($controls);
    $recordsTotal = control_lifecycle_pending_approvals_count();

    if (!function_exists('ce_design_resolve_li_fractions')) {
        $design_lib = realpath(__DIR__ . '/ce_design_operating.php');
        if ($design_lib !== false) {
            require_once $design_lib;
        }
    }

    $data = [];
    foreach ($controls as $key => $control) {
        if ($length !== -1) {
            if ($key < $start) {
                continue;
            }
            if ($key >= ($start + $length)) {
                break;
            }
        }

        $control_id = (int) ($control['id'] ?? 0);
        $short_name = $escaper->escapeHtml($control['short_name'] ?? '');
        $owner_name = $escaper->escapeHtml($control['control_owner_name'] ?? ($lang['Unassigned'] ?? 'Unassigned'));
        $class_name = $escaper->escapeHtml($control['control_class_name'] ?? ($lang['Unassigned'] ?? 'Unassigned'));
        $source = (string) ($control['definition_source'] ?? 'quick_create');
        $source_label = $lang['ControlDefinitionSource_' . $source]
            ?? ($source === 'quick_create'
                ? ($lang['ControlQuickCreateTitle'] ?? 'Quick Create')
                : ucfirst($source));
        $source_html = $escaper->escapeHtml($source_label);
        $score = (int) ($control['completeness_score'] ?? 0);
        $score_html = $escaper->escapeHtml((string) $score) . '%';

        $de_html = '—';
        if (function_exists('ce_design_resolve_li_fractions')) {
            $li = ce_design_resolve_li_fractions($control, $control_id);
            $de_frac = max((float) ($li['de_l'] ?? 0), (float) ($li['de_i'] ?? 0), (float) ($li['legacy'] ?? 0));
            if ($de_frac > 1e-6) {
                $de_pct = round($de_frac * 100.0, 1);
                $de_html = $escaper->escapeHtml(
                    rtrim(rtrim(number_format($de_pct, 1, '.', ''), '0'), '.') . '%'
                );
            }
        }

        $desc = trim(strip_tags((string) ($control['description'] ?? '')));
        if (function_exists('mb_strlen') && mb_strlen($desc) > 120) {
            $desc = mb_substr($desc, 0, 117) . '…';
        } elseif (strlen($desc) > 120) {
            $desc = substr($desc, 0, 117) . '…';
        }
        $desc_html = $desc !== '' ? $escaper->escapeHtml($desc) : '<span class="text-muted">—</span>';

        $approver_label = trim((string) ($control['pending_approver_label'] ?? ''));
        if ($approver_label === '' && function_exists('control_lifecycle_pending_approver_label')) {
            $approver_label = control_lifecycle_pending_approver_label($control);
        }
        $approver_html = $approver_label !== ''
            ? $escaper->escapeHtml($approver_label)
            : '<span class="text-muted">—</span>';

        $can_edit = control_lifecycle_rbac_can('control_edit');
        $can_approve = control_lifecycle_user_can_approve_control($control);
        $review = $can_edit
            ? "<a href='#' class='btn btn-success btn-sm control-block--edit' title='"
                . $escaper->escapeHtml($lang['Review'] ?? 'Review')
                . "' data-id='" . $escaper->escapeHtml((string) $control_id) . "' data-pending-approval='1'>"
                . "<i class='fa fa-edit'></i></a>"
            : '';
        $approve = $can_approve
            ? " <a href='#' class='btn btn-primary btn-sm control-pending-approve' title='"
                . $escaper->escapeHtml($lang['Approve'] ?? 'Approve')
                . "' data-id='" . $escaper->escapeHtml((string) $control_id) . "'>"
                . "<i class='fa fa-check'></i></a>"
            : '';
        $actions = $review . $approve;
        if ($actions === '') {
            $actions = '<span class="text-muted">'
                . $escaper->escapeHtml($lang['ControlPendingAwaitingApproval'] ?? 'Awaiting approval')
                . '</span>';
        }

        $data[] = [
            $short_name,
            $de_html,
            $owner_name,
            $class_name,
            $source_html,
            $score_html,
            $desc_html,
            $approver_html,
            $actions,
        ];
    }

    echo json_encode([
        'draw' => $draw,
        'data' => $data,
        'recordsTotal' => $recordsTotal,
        'recordsFiltered' => $recordsFiltered,
        'pending_count' => $recordsTotal,
    ]);
    exit;
}

/********************************************************
 * FUNCTION: GET CENTER DATA API *
 ********************************************************/
function getCenterAPI() {
    global $lang, $escaper;

    api_guard_system_admin();

    error_log("DEBUG getCenterAPI: Function called - center_id=" . (isset($_GET['center_id']) ? $_GET['center_id'] : 'not set'));

    $center_id = isset($_GET['center_id']) ? (int)$_GET['center_id'] : 0;

    if ($center_id <= 0) {
        echo json_encode(['success' => false, 'message' => 'Invalid center ID']);
        exit;
    }

    try {
        $db = db_open();

        // Get center details
        $stmt = $db->prepare("SELECT * FROM centers WHERE id = :id");
        $stmt->bindParam(':id', $center_id, PDO::PARAM_INT);
        $stmt->execute();
        $center = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$center) {
            db_close($db);
            echo json_encode(['success' => false, 'message' => 'Center not found']);
            exit;
        }

        // Get team IDs assigned to this center
        $stmt = $db->prepare("SELECT value FROM team WHERE center_id = :id");
        $stmt->bindParam(':id', $center_id, PDO::PARAM_INT);
        $stmt->execute();
        $team_ids = $stmt->fetchAll(PDO::FETCH_COLUMN);

        db_close($db);

        $response = [
            'success' => true,
            'center' => [
                'id' => (int)$center['id'],
                'name' => $center['name'],
                'prefix' => $center['prefix'],
                'team_ids' => $team_ids
            ]
        ];

        echo json_encode($response);

    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => 'Error loading center: ' . $e->getMessage()]);
    }
}

/********************************************************
 * FUNCTION: GET DATA FOR Mitigation CONTROLS DATATABLE *
 ********************************************************/
function getMitigationControlsDatatable(){

    global $lang;
    global $escaper;

    // DataTables server-side expects these fields.
    $draw = isset($_POST['draw']) ? (int)$_POST['draw'] : 0;
    $flag = isset($_POST['flag']) ? (string)$_POST['flag'] : 'view';
    $mitigation_id = isset($_POST['mitigation_id']) ? (int)$_POST['mitigation_id'] : 0;
    $control_ids = isset($_POST['control_ids']) ? (string)$_POST['control_ids'] : '';

    error_log("DEBUG getMitigationControlsDatatable: draw=$draw, flag=$flag, mitigation_id=$mitigation_id, control_ids=$control_ids");

    // Allow users with riskmanagement permission OR users who can view the risk
    $has_permission = api_rbac_can("riskmanagement");
    if (!$has_permission && $mitigation_id > 0) {
        // Check if user has access to view the mitigation/risk
        $db = db_open();
        $stmt = $db->prepare("SELECT risk_id FROM mitigations WHERE id = :mitigation_id");
        $stmt->bindParam(':mitigation_id', $mitigation_id, PDO::PARAM_INT);
        $stmt->execute();
        $mitigation = $stmt->fetch(PDO::FETCH_ASSOC);
        db_close($db);

        if ($mitigation && isset($mitigation['risk_id'])) {
            // Convert to display risk ID via risk_get_display_id()
            $risk_display_id = risk_get_display_id((int) $mitigation['risk_id']);
            $has_permission = check_access_for_risk($risk_display_id);
        }
    }

    if (!$has_permission) {
        api_rbac_forbidden($escaper->escapeHtml($lang['NoAccessRiskPermission']));
    }

        if (trim($control_ids) === '') {
            $result = array(
                'draw' => $draw,
                'data' => array(),
                'recordsTotal' => 0,
                'recordsFiltered' => 0,
            );
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode($result);
            exit;
        }

        try {
            $controls = get_framework_controls($control_ids);
            $recordsTotal = is_array($controls) ? count($controls) : 0;
            error_log("DEBUG getMitigationControlsDatatable: controls count=$recordsTotal");
        } catch (Exception $e) {
            error_log("ERROR getMitigationControlsDatatable: " . $e->getMessage());
            $result = array(
                'draw' => $draw,
                'data' => array(),
                'recordsTotal' => 0,
                'recordsFiltered' => 0,
                'error' => 'Failed to load controls: ' . $e->getMessage()
            );
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode($result);
            exit;
        }

        $data = array();

        foreach ($controls as $key=>$control) {

            // If it is not requested to view all.
            if($_POST['length'] != -1) {
                if($key < $_POST['start']) {
                    continue;
                }
                if($key >= ($_POST['start'] + $_POST['length'])) {
                    break;
                }
            }
            $details_html = render_mitigation_control_details_table_html($control);

            $validation = get_mitigation_to_controls($mitigation_id,$control['id']);
            $control_status_names = get_names_by_multi_values("control_type", $control['control_type_ids']);
            $files = get_validation_files($mitigation_id, $control['id']);

            $validation_details = isset($validation["validation_details"]) ? $validation["validation_details"] : "";
            $validation_owner = isset($validation["validation_owner"]) ? $validation["validation_owner"] : 0;
            $validation_mitigation_percent = (isset($validation["validation_details"]) && $validation["validation_mitigation_percent"] >= 0 && $validation["validation_mitigation_percent"] <= 100) ? $validation["validation_mitigation_percent"] : 0;
            
            if($flag == "edit") {
                if($validation_mitigation_percent && $validation_details != "") {
                    $arrow_class = "fa-caret-down";
                    $panel_css ="";
                } else {
                    $arrow_class = "fa-caret-right";
                    $panel_css ="display: none;";
                }

                $details_html .= "
                            <div class='well accordion'>
                                <div class='accordion-item'>
                                    <h2 class='accordion-header'>
                                        <button type='button' class='accordion-button collapsed' data-bs-toggle='collapse' data-bs-target='#control-validation-accordion-body-" . $escaper->escapeHtml((string) $control['id']) . "'>" . $escaper->escapeHtml($lang['ControlValidation']) . "</button>
                                    </h2>
                                    <div id='control-validation-accordion-body-" . $escaper->escapeHtml((string) $control['id']) . "' class='accordion-collapse collapse'>
                                        <div class='accordion-body'>
                                            <div class='row mb-2'>
                                                <div class='span4'>
                                                    <label>" . $escaper->escapeHtml($lang['Details']) . ":</label>
                                                    <textarea class='form-control active-textfield' title='" . $escaper->escapeHtml($lang['Details']) . "' name='validation_details_" . $control['id'] . "' style='width:100%;' rows='3'>" . $escaper->escapeHtml($validation_details) . "</textarea>
                                                </div>
                                            </div>
                                            <div class='row mb-2'>
                                                <div class='span4'>
                                                    <label>" . $escaper->escapeHtml($lang['Owner']) . ":</label>" . 
                                                    create_dropdown("enabled_users", $validation_owner, "validation_owner_".$control['id'], true, false, true) . "
                                                </div>
                                            </div>
                                            <div class='row mb-2'>
                                                <div class='span4'>
                                                    <label>" . $escaper->escapeHtml($lang['MitigationPercent']) . ":</label>
                                                    <input type='number' min='0' max='100' name='validation_mitigation_percent_" . $control['id'] . "' value='" . $escaper->escapeHtml($validation_mitigation_percent) . "' size='50' class='form-control percent active-textfield' />
                                                </div>
                                            </div>
                                            <div class='row mb-2'>
                ";

                $exist_files = "";
                foreach ($files as $file) {
                    $exist_files .= "
                        <li>
                            <div class='file-name'>
                                <a href='download.php?id=" . $escaper->escapeHtml($file['id']) . "&file_type=validation_file' target='_blank' />" . $escaper->escapeHtml($file['name']) . "</a>
                            </div>
                            <a href='#' class='remove-file' ><i class='fa fa-times'></i></a>
                            <input type='hidden' name='file_ids_" . $control['id'] . "[]' value='" . $escaper->escapeHtml($file['id']) . "'>
                        </li>
                    ";
                }
                $details_html .= "
                                                <div class='span4'>
                                                    <label>" . $escaper->escapeHtml($lang['UploadArtifact']) . ":</label>
                                                    <div class='file-uploader'>
                                                        <div class='file_name' data-file='artifact-file-" . $control['id'] . "'></div>
                                                        <script>
                                                            var max_upload_size = " . $escaper->escapeJs(get_setting('max_upload_size', 0)) . ";
                                                            var fileTooBigMessage = '" . $escaper->escapeJs($lang['FileIsTooBigToUpload']) . "';
                                                        </script>
                                                        <label for='artifact-file-upload-" . $control['id'] . "' class='btn btn-primary active-textfield'>" . $escaper->escapeHtml($lang['ChooseFile']) . "</label> 
                                                        <span class='file-count-html'><span class='file-count'>" . count($files) . "</span> " . $escaper->escapeHtml($lang['FileAdded']) . "</span>
                                                        <p><font size='2'><strong>Max " . $escaper->escapeHtml(round(get_setting('max_upload_size')/1024/1024)) . " Mb</strong></font></p>
                                                        <ul class='exist-files'>" . $exist_files . "</ul>
                                                        <ul class='file-list'></ul>
                                                        <input type='file' name='artifact-file-" . $control['id'] . "[]' id='artifact-file-upload-" . $control['id'] . "' class='hidden-file-upload active d-none' />
                                                    </div>
                                                </div>
                                            </div>
                                            <div class='row mb-2'>
                                                <div class='span4'>
                                                    <label class='m-r-20'>" . $escaper->escapeHtml($lang['ControlType']) . ": </label>" . 
                                                    $escaper->escapeHtml($control_status_names) . "
                                                </div>
                                            </div>
                ";

                if(strpos($control_status_names, "Enterprise") !== false) {
                    $control_status = array("1" => $escaper->escapeHtml($lang["Pass"]), "0" => $escaper->escapeHtml($lang["Fail"]));
                    
                    $details_html .= "
                                            <div class='row mb-2'>
                                                <div class='span4'>" . 
                                                    $escaper->escapeHtml($lang['ControlStatus']) . ": " . $control_status[$control['control_status']] . "
                                                </div>
                                            </div>
                    ";
                }

                $details_html .= "
                                        </div>
                                    </div>
                                </div>
                            </div>
                ";
            }

            if($flag == "view" && ($validation_details || $validation_details || $validation_mitigation_percent)) {
                
                $details_html .= "
                            <div class='well'>
                                <h5><span>" . $escaper->escapeHtml($lang['ControlValidation']) . "</span></h5>
                                <div class='row mb-2'>
                                    <div class='span4'>
                                        <label class='m-r-20'>" . $escaper->escapeHtml($lang['Details']) . ":</label>&nbsp;" . 
                                        nl2br($escaper->escapeHtml($validation_details)) . "
                                    </div>
                                </div>
                                <div class='row mb-2'>
                                    <div class='span4'>
                                        <label class='m-r-20'>" . $escaper->escapeHtml($lang['Owner']) . ":</label>&nbsp;" . 
                                        $escaper->escapeHtml(get_name_by_value("user", $validation_details)) . "
                                    </div>
                                </div>
                                <div class='row mb-2'>
                                    <div class='span4'>
                                        <label class='m-r-20'>" . $escaper->escapeHtml($lang['MitigationPercent']) . ":</label>&nbsp;" . 
                                        $escaper->escapeHtml($validation_mitigation_percent) . " %
                                    </div>
                                </div>
                                <div class='row mb-2'>
                                    <div class='span4'>
                                        <label class='m-r-20'>" . $escaper->escapeHtml($lang['UploadArtifact']) . ":</label>&nbsp;
                ";

                foreach ($files as $file)
                {
                    $details_html .= "
                                        <div class ='doc-link edit-mode'>
                                            <a href='download.php?id=" . $escaper->escapeHtml($file['id']) . "&file_type=validation_file' >" . $escaper->escapeHtml($file['name']) . "</a>
                                        </div>
                    ";
                }
    
                $details_html .= "
                                    </div>
                                </div>
                                <div class='row mb-2'>
                                    <div class='span4'>
                                        <label class='m-r-20'>" . $escaper->escapeHtml($lang['ControlType']) . ": </label>" . 
                                        $escaper->escapeHtml(get_names_by_multi_values("control_type", $control['control_type_ids'])) . "
                                    </div>
                                </div>
                ";
              
                if(strpos($control_status_names, "Enterprise") !== false) {
                    $control_status = array("1" => $escaper->escapeHtml($lang["Pass"]), "0" => $escaper->escapeHtml($lang["Fail"]));
                
                    $details_html .= "
                                <div class='row mb-2'>
                                    <div class='span4'>
                                        <label class='m-r-20'>" . $escaper->escapeHtml($lang['ControlStatus']) . ": </label>" . 
                                        $control_status[$control['control_status']] . "
                                    </div>
                                </div>
                    ";
                }

                $details_html .= "
                            </div>
                ";
            }

            $html = render_mitigation_control_collapsible_html(
                (int) $control['id'],
                render_mitigation_control_summary_html($control),
                $details_html
            );

            $data[] = [$html];
        }

        $result = array(
            'draw' => $draw,
            'data' => $data,
            'recordsTotal' => $recordsTotal,
            'recordsFiltered' => $recordsTotal,
        );

        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($result);
        exit;
}

/**********************************************
 * FUNCTION: GET DATA FOR FRAMEWORK DATATABLE *
 **********************************************/
function getFrameworksResponse()
{
    global $lang, $escaper;

    api_rbac_require('governance', $escaper->escapeHtml($lang['NoPermissionForGovernance']));
        $status = (int)$_GET['status'];
        $result = get_frameworks_as_treegrid($status);
        echo json_encode($result);
        exit;
}

/*************************************
 * FUNCTION: UPDATE FRAMEWORK STATUS *
 *************************************/
function updateFrameworkStatusResponse()
{
    global $lang, $escaper;

    api_rbac_require('modify_frameworks');

    $status_id  = (int)$_POST['status'];
    $framework_id = (int)$_POST['framework_id'];

    // If user has no permission for modify frameworks
    if(empty($_SESSION['modify_frameworks']))
    {
        $status_message = $escaper->escapeHtml($lang['NoModifyFrameworkPermission']);
        // Display an alert
        set_alert(true, "bad", $status_message);
    }
    // If user has permission for modify frameworks
    else
    {
        update_framework_status($status_id, $framework_id);

        $status_message = $escaper->escapeHtml($lang['FrameworkStatusSuccessUpdate']);

        // Display an alert
        set_alert(true, "good", $status_message);
    }

    json_response(200, $status_message, []);
}

/****************************
 * FUNCTION: ADD CONTROL *
 ****************************/
function addControlResponse()
{
    global $lang, $escaper;

    api_rbac_require('add_new_controls');

    // LEG-P2-02: Backend Read-Only Guard
    require_once realpath(__DIR__ . '/cm/CmLegacyControlReadOnlyGuard.php');
    $guardDb = db_open();
    try {
        \Cm\CmLegacyControlReadOnlyGuard::assertLegacyMutable($guardDb, null, (int) ($_SESSION['uid'] ?? 0), 'POST /api/governance/add_control', 'LEGACY_UI');
    } catch (\Cm\CmAuthorizationException $e) {
        db_close($guardDb);
        set_alert(true, "bad", $escaper->escapeHtml($e->getMessage()));
        json_response(403, get_alert(true), null);
        return;
    }
    db_close($guardDb);

    // P3.1: Design Effectiveness required for NEW controls (0–1 fraction).
    $de_raw = get_param('POST', 'design_effectiveness', null);
    $de = null;
    if ($de_raw === null || $de_raw === '') {
        set_alert(true, "bad", $escaper->escapeHtml($lang['DesignEffectivenessRequired'] ?? 'Design Effectiveness is required.'));
        json_response(400, get_alert(true), null);
        return;
    }
    if (!is_numeric($de_raw)) {
        set_alert(true, "bad", $escaper->escapeHtml($lang['DesignEffectivenessInvalid'] ?? 'Design Effectiveness must be between 0 and 1.'));
        json_response(400, get_alert(true), null);
        return;
    }
    $de = (float) $de_raw;
    if ($de < 0.0 || $de > 1.0) {
        set_alert(true, "bad", $escaper->escapeHtml($lang['DesignEffectivenessInvalid'] ?? 'Design Effectiveness must be between 0 and 1.'));
        json_response(400, get_alert(true), null);
        return;
    }

    $control = array(
        'short_name' => isset($_POST['short_name']) ? trim($_POST['short_name']) : "",
        'long_name' => isset($_POST['long_name']) ? $_POST['long_name'] : "",
        'description' => isset($_POST['description']) ? $_POST['description'] : "",
        'supplemental_guidance' => isset($_POST['supplemental_guidance']) ? $_POST['supplemental_guidance'] : "",
        'control_owner' => isset($_POST['control_owner']) ? (int)$_POST['control_owner'] : 0,
        'control_class' => isset($_POST['control_class']) ? (int)$_POST['control_class'] : 0,
        'control_phase' => isset($_POST['control_phase']) ? (int)$_POST['control_phase'] : 0,
        'control_number' => isset($_POST['control_number']) ? $_POST['control_number'] : "",
        'control_current_maturity' => isset($_POST['control_current_maturity']) ? $_POST['control_current_maturity'] : 0,
        'control_desired_maturity' => isset($_POST['control_desired_maturity']) ? $_POST['control_desired_maturity'] : 0,
        'control_priority' => isset($_POST['control_priority']) ? (int)$_POST['control_priority'] : 0,
        'control_type' => isset($_POST['control_type']) ? $_POST['control_type'] : [],
        'control_status' => isset($_POST['control_status']) ? (int)$_POST['control_status'] : 1,
        'family' => isset($_POST['family']) ? (int)$_POST['family'] : 0,
        'mitigation_percent' => (isset($_POST['mitigation_percent']) && $_POST['mitigation_percent'] >= 0 && $_POST['mitigation_percent'] <= 100) ? (int)$_POST['mitigation_percent'] : 0,
        'design_effectiveness' => $de,
        'ce_design_percent' => $de,
        'de_l' => isset($_POST['de_l']) ? $_POST['de_l'] : null,
        'de_i' => isset($_POST['de_i']) ? $_POST['de_i'] : null,
        'de_advanced' => get_param('POST', 'de_advanced', '0'),
        'control_group' => isset($_POST['control_group']) ? $_POST['control_group'] : null,
        'control_group_weight' => isset($_POST['control_group_weight']) ? $_POST['control_group_weight'] : null,
    );
    if (!function_exists('ce_de_normalize_control_save')) {
        require_once realpath(__DIR__ . '/ce_de_model.php');
    }
    $control = ce_de_normalize_control_save($control);
    $map_framework_ids = isset($_POST['map_framework_id'])?$_POST['map_framework_id']:array();
    $reference_names = isset($_POST['reference_name'])?$_POST['reference_name']:array();
    $map_frameworks = array();
    foreach($map_framework_ids as $index=>$frameworks){
        $reference_name = isset($reference_names[$index])?$reference_names[$index]:"";
        $map_frameworks[] = array($frameworks,$reference_name);
    }
    $control["map_frameworks"] = $map_frameworks;
    $asset_maturity  = isset($_POST['asset_maturity']) ? $_POST['asset_maturity'] : [];
    $assets_asset_groups = isset($_POST['assets_asset_groups']) ? $_POST['assets_asset_groups'] : [];
    $mapped_assets = array();
    foreach($asset_maturity as $index=>$maturity){
        if($assets_asset_groups[$index]) $mapped_assets[] = array($maturity, $assets_asset_groups[$index]);
    }
    $control["mapped_assets"] = $mapped_assets;
    $control_id = "";

    $required_error = governance_validate_control_catalog_required($control);
    if ($required_error !== null) {
        set_alert(true, "bad", $escaper->escapeHtml($required_error));
        json_response(400, get_alert(true), null);
        return;
    }

    // Check if the control name is null
    if (!$control['short_name'])
    {
        // Display an alert
        set_alert(true, "bad", $escaper->escapeHtml($lang['TheControlNameCannotBeEmpty']));
        json_response(400, get_alert(true), null);
        return;
    }

    // If user has no permission for add new controls
    if(empty($_SESSION['add_new_controls']))
    {
        // Display an alert
        set_alert(true, "bad", $escaper->escapeHtml($lang['NoAddControlPermission']));
        json_response(400, get_alert(true), null);
        return;
    }

    // Insert a new control up to 100 chars
    if($control_id = add_framework_control($control))
    {
        // Display an alert
        set_alert(true, "good", $escaper->escapeHtml($lang['ANewControlWasAddedSuccessfully']));
        json_response(200, get_alert(true), array("control_id"=>$control_id));
    }
    else
    {
        // Display an alert
        json_response(400, get_alert(true), null);
    }

}
/****************************
 * FUNCTION: UPDATE CONTROL *
 ****************************/
function updateControlResponse()
{
    global $lang, $escaper;

    api_rbac_require('modify_controls');

    $control_id = (int)$_POST['control_id'];

    // LEG-P2-02: Unconditional cm_bridge protection + Legacy Read-Only Guard
    require_once realpath(__DIR__ . '/cm/CmLegacyControlReadOnlyGuard.php');
    $guardDb = db_open();
    try {
        \Cm\CmLegacyControlReadOnlyGuard::assertLegacyMutable($guardDb, $control_id, (int) ($_SESSION['uid'] ?? 0), 'POST /api/governance/update_control', 'LEGACY_UI');
    } catch (\Cm\CmAuthorizationException $e) {
        db_close($guardDb);
        set_alert(true, "bad", $escaper->escapeHtml($e->getMessage()));
        json_response(403, get_alert(true), null);
        return;
    }
    db_close($guardDb);

    $force = get_param('POST', 'force_overwrite', '0');
    $force_overwrite = ($force === '1' || $force === 1 || $force === true || $force === 'true');

    // If user has no permission to modify controls
    if(empty($_SESSION['modify_controls']))
    {
        // Display an alert
        set_alert(true, "bad", $escaper->escapeHtml($lang['NoModifyControlPermission']));
    }
    // Verify value is an integer
    elseif (is_int($control_id))
    {
        // P3.2: High impact confirmation gate (governance layer only).
        // If control is reused across many risks, require explicit force_overwrite.
        // This does not change scoring logic; only adds safety to DE updates.
        if (function_exists('table_exists') && table_exists('risk_control_effectiveness')) {
            $db = db_open();
            $stmt = $db->prepare('SELECT COUNT(DISTINCT rce.risk_id) AS reuse_count FROM risk_control_effectiveness rce INNER JOIN risks r ON r.id = rce.risk_id WHERE rce.control_id = :id');
            $stmt->bindValue(':id', $control_id, PDO::PARAM_INT);
            $stmt->execute();
            $reuse_count = (int) ($stmt->fetchColumn() ?: 0);
            db_close($db);

            if ($reuse_count >= 10 && !$force_overwrite) {
                set_alert(true, "bad", $escaper->escapeHtml(
                    $lang['DesignEffectivenessHighImpactConfirm']
                        ?? ("High impact change: this control is used in {$reuse_count} risks. Confirmation required.")
                ));
                json_response(400, get_alert(true), ['reuse_count' => $reuse_count, 'requires_confirmation' => true]);
                return;
            }
        }

        $control = array(
            'short_name' => isset($_POST['short_name']) ? trim($_POST['short_name']) : "",
            'long_name' => isset($_POST['long_name']) ? $_POST['long_name'] : "",
            'description' => isset($_POST['description']) ? $_POST['description'] : "",
            'supplemental_guidance' => isset($_POST['supplemental_guidance']) ? $_POST['supplemental_guidance'] : "",
            'control_owner' => isset($_POST['control_owner']) ? (int)$_POST['control_owner'] : 0,
            'control_class' => isset($_POST['control_class']) ? (int)$_POST['control_class'] : 0,
            'control_phase' => isset($_POST['control_phase']) ? (int)$_POST['control_phase'] : 0,
            'control_number' => isset($_POST['control_number']) ? $_POST['control_number'] : "",
            'control_current_maturity' => isset($_POST['control_current_maturity']) ? (int)$_POST['control_current_maturity'] : 0,
            'control_desired_maturity' => isset($_POST['control_desired_maturity']) ? (int)$_POST['control_desired_maturity'] : 0,
            'control_priority' => isset($_POST['control_priority']) ? (int)$_POST['control_priority'] : 0,
            'control_type' => isset($_POST['control_type']) ? $_POST['control_type'] : [],
            'control_status' => isset($_POST['control_status']) ? (int)$_POST['control_status'] : 1,
            'family' => isset($_POST['family']) ? (int)$_POST['family'] : 0,
            'mitigation_percent' => (isset($_POST['mitigation_percent']) && $_POST['mitigation_percent'] >= 0 && $_POST['mitigation_percent'] <= 100) ? (int)$_POST['mitigation_percent'] : 0,
            'design_effectiveness' => get_param('POST', 'design_effectiveness', get_param('POST', 'ce_design_percent', null)),
            'ce_design_percent' => isset($_POST['ce_design_percent']) ? $_POST['ce_design_percent'] : get_param('POST', 'design_effectiveness', null),
            'de_l' => isset($_POST['de_l']) ? $_POST['de_l'] : null,
            'de_i' => isset($_POST['de_i']) ? $_POST['de_i'] : null,
            'de_advanced' => get_param('POST', 'de_advanced', '0'),
            'control_group' => isset($_POST['control_group']) ? $_POST['control_group'] : null,
            'control_group_weight' => isset($_POST['control_group_weight']) ? $_POST['control_group_weight'] : null,
        );
        if (!function_exists('ce_de_normalize_control_save')) {
            require_once realpath(__DIR__ . '/ce_de_model.php');
        }
        $control = ce_de_normalize_control_save($control);
        $map_framework_ids = isset($_POST['map_framework_id'])?$_POST['map_framework_id']:array();
        $reference_names = isset($_POST['reference_name'])?$_POST['reference_name']:array();
        $map_frameworks = array();
        foreach($map_framework_ids as $index=>$frameworks){
            $reference_name = isset($reference_names[$index])?$reference_names[$index]:"";
            $map_frameworks[] = array($frameworks,$reference_name);
        }
        $control["map_frameworks"] = $map_frameworks;
        $asset_maturity  = isset($_POST['asset_maturity']) ? $_POST['asset_maturity'] : [];
        $assets_asset_groups = isset($_POST['assets_asset_groups']) ? $_POST['assets_asset_groups'] : [];
        $mapped_assets = array();
        foreach($asset_maturity as $index=>$maturity){
            if($assets_asset_groups[$index]) $mapped_assets[] = array($maturity, $assets_asset_groups[$index]);
        }
        $control["mapped_assets"] = $mapped_assets;

        $required_error = governance_validate_control_catalog_required($control);
        if ($required_error !== null) {
            set_alert(true, "bad", $escaper->escapeHtml($required_error));
            json_response(400, get_alert(true), []);
            return;
        }

        // Check if the control name is null
        if (!$control['short_name'])
        {
            // Display an alert
            set_alert(true, "bad", "The control name cannot be empty.");
            json_response(400, get_alert(true), []);

        } else {

            // Update the control
            if (!update_framework_control($control_id, $control)) {
                json_response(400, get_alert(true), []);
                return;
            }
    
            // Display an alert
            set_alert(true, "good", "An existing control was updated successfully.");
    
            json_response(200, get_alert(true), array("control_id"=>$control_id));

        }
    }
    // We should never get here as we bound the variable as an int
    else
    {
        // Display an alert
        set_alert(true, "bad", "The control ID was not a valid value.  Please try again.");
        json_response(400, get_alert(true), []);
    }
}


/*************************************
 * FUNCTION: UPDATE FRAMEWORK PARENT *
 *************************************/
function updateFrameworkParentResponse() {

    global $lang;

    api_rbac_require('modify_frameworks', $lang['NoModifyFrameworkPermission']);

        $parent  = (int)$_POST['parent'];
        $framework_id = (int)$_POST['framework_id'];

        // Check if the user is going to setup a circular reference
        if ($parent && $framework_id && detect_circular_parent_reference($framework_id, $parent)) {
            set_alert(true, "bad", $lang['FrameworkCantBeItsOwnParent']); //No you don't! Circular reference detected...
            json_response(400, get_alert(true), []);
        } else {
            update_framework_parent($parent, $framework_id);

            set_alert(true, "good", $lang['FrameworkParentUpdated']);
            json_response(200, get_alert(true), []);
        }

}

/*******************************************************************
 * FUNCTION: GET PARENT FRAMEWORKS DROPDOWN WITH NO SELECTED VALUE *
 *******************************************************************/
function getParentFrameworksDropdownResponse()
{
    global $lang, $escaper;
    
    $status = (int)$_GET['status'];

    api_rbac_require('governance', $escaper->escapeHtml($lang['NoPermissionForGovernance']));
        $frameworks = get_frameworks($status);

        $html = "<select name='parent' class='form-select' title='{$escaper->escapeHtml($lang['ParentFramework'])}'>\n";
        $html .= "<option value='0'>--</option>";
        make_tree_options_html($frameworks, 0, $html);
        $html .= "</select>\n";
        json_response(200, "Get parent framework dropdown html", ["html" => $html]);
}

/******************************************************************
 * FUNCTION: GET PARENT DOCUMENTS DROPDOWN WITH NO SELECTED VALUE *
 ******************************************************************/
function getParentDocumentsDropdownResponse()
{
    global $lang, $escaper;

    api_rbac_require('governance', $escaper->escapeHtml($lang['NoPermissionForGovernance']));
        $type = $_GET['type'];

//        $documents = get_documents($type);
        $documents = get_documents();
        $options = [];
        foreach($documents as $document)
        {
            $options[] = array(
                'name' => $document['document_name'],
                'value' => $document['id'],
                'parent' => $document['parent'],
            );
        }

        $html = "
            <select name='parent' class='form-select'>
                <option value='0'>--</option>";
                make_tree_options_html($options, 0, $html);
        $html .= "
            </select>";
        json_response(200, "Get parent documents dropdown html", ["html" => $html]);
}

/****************************************************************
 * FUNCTION: GET PARENT FRAMEWORKS DROPDOWN WITH SELECTED VALUE *
 ****************************************************************/
function getSelectedParentFrameworksDropdownResponse()
{
    global $lang, $escaper;

    api_rbac_require('governance', $escaper->escapeHtml($lang['NoPermissionForGovernance']));
        $child_id = (int)$_GET['child_id'];

        // Get child framework
        $framework = get_framework($child_id);
        $status = $framework['status'];

        // Parent framework ID
        $selected = $framework['parent'];

        $frameworks = get_frameworks($status);

        // Frameworks removed child framework
        $new_frameworks = [];
        foreach($frameworks as $framework){
            if($framework['value'] != $child_id){
                $new_frameworks[] = $framework;
            }
        }

        $html = "<select name='parent' class='form-select'>\n";
        $html .= "<option value='0'>--</option>";
        make_tree_options_html($new_frameworks, 0, $html, "", $selected);
        $html .= "</select>\n";
        json_response(200, "Get parent framework dropdown html", ["html" => $html]);
}

/***************************************************************
 * FUNCTION: GET PARENT DOCUMENTS DROPDOWN WITH SELECTED VALUE *
 ***************************************************************/
function getSelectedParentDocumentsDropdownResponse()
{
    global $lang, $escaper;
    
    api_rbac_require('governance', $escaper->escapeHtml($lang['NoPermissionForGovernance']));
        $child_id = (int)$_GET['child_id'];
        $type = $_GET['type'];

        // Get child document
        $child_document = get_document_by_id($child_id);

        // Parent document ID
        $selected = $child_document['parent'];

//        $documents = get_documents($type);
        $documents = get_documents();

        // Documents removed child document
        $new_documents = [];
        foreach($documents as $document){
            if($document['id'] != $child_id){
                $document['value'] = $document['id'];
                $document['name'] = $escaper->escapeHtml($document['document_name']);
                $new_documents[] = $document;
            }
        }

        $html = "
            <select name='parent' class='form-select'>
                <option value='0'>--</option>";
                make_tree_options_html($new_documents, 0, $html, "", $selected);
        $html .= "
            </select>";
        json_response(200, "Get parent documents dropdown html", ["html" => $html]);
}

/**************************************************
 * FUNCTION: GET CONTROL FILTERS BY FRAMEWORK IDS *
 **************************************************/
function getControlFiltersByFrameworksResponse()
{
    global $lang, $escaper;
    
    api_rbac_require('governance', $escaper->escapeHtml($lang['NoPermissionForGovernance']));
        $control_framework = isset($_GET['control_framework']) ? $_GET['control_framework'] : [];

        $classList  = getAvailableControlClassList($control_framework);
        $phaseList  = getAvailableControlPhaseList($control_framework);
        $familyList  = getAvailableControlFamilyList($control_framework);
        $ownerList  = getAvailableControlOwnerList($control_framework);
        $priorityList  = getAvailableControlPriorityList($control_framework);

        $result = array(
            'classList' => $classList ,
            'phaseList' => $phaseList ,
            'familyList' => $familyList ,
            'ownerList' => $ownerList ,
            'priorityList' => $priorityList ,
        );
        
        json_response(200, "Get framework control IDs by framework ids", $result);
}

/***************************************************
 * FUNCTION: GET RELATED CONTROLS BY FRAMEWORK IDS *
 ***************************************************/
function getRelatedControlsByFrameworkIdsResponse()
{
    global $lang, $escaper;
    
    api_rbac_require('governance', $escaper->escapeHtml($lang['NoPermissionForGovernance']));
        $fids = get_param("get", "fids", "");
        if($fids)
        {
            $fids_arr = str_getcsv($fids);
            $controls = get_framework_controls_by_filter("all", "all", "all", "all", $fids_arr);
            
            $control_ids = array_map(function($control) use ($escaper){
                return array(
                    'value' => $control['id'],
                    'name' => $escaper->escapeHtml($control['short_name']),
                );
                
            }, $controls);
        }
        // If fids is empty, returns empty
        else
        {
            $control_ids = [];
        }
        
        json_response(200, "Get framework control IDs by framework ids", ["control_ids" => $control_ids]);
}

/***************************************************************
 * FUNCTION: Initiate FRAMEWORK CONTROL TESTS AND GET RESPONSE *
 ***************************************************************/
function initiateFrameworkControlTestsResponse()
{
    global $lang, $escaper;

    api_rbac_require('compliance', $escaper->escapeHtml($lang['NoPermissionForCompliance']));
    api_rbac_require('initiate_audits', $escaper->escapeHtml($lang['NoPermissionForCompliance']));

        $id     = (int)$_POST['id'];
        $type   = $_POST['type'];
        $tags   = empty($_POST['tags']) ? [] : $_POST['tags'];

        if($name = initiate_framework_control_tests($type, $id, $tags))
        {
            if($type == 'framework'){
                set_alert(true, "good", $escaper->escapeHtml(_lang('InitiatedAllTestsUnderFramework', ['framework' => $name])));
            }elseif($type == 'control'){
                set_alert(true, "good", $escaper->escapeHtml(_lang('InitiatedAllTestsUnderControl', ['control' => $name])));
            }elseif($type == 'test'){
                set_alert(true, "good", $escaper->escapeHtml(_lang('InitiatedTest', ['test' => $name])));
            }
            json_response(200, get_alert(true), []);
        }
        else
        {
            set_alert(true, "bad", $escaper->escapeHtml($lang['FailedInitiate']));
            json_response(400, get_alert(true), NULL);
        }

}

/***************************************************************
 * FUNCTION: AUDIT TIMELINE RESPONSE *
 ***************************************************************/
function auditTimelineResponse()
{
    global $lang, $escaper;

    api_rbac_require('compliance', $escaper->escapeHtml($lang['NoPermissionForCompliance']));

        $draw = $escaper->escapeHtml($_GET['draw']);

        $orderColumn = isset($_GET['order'][0]['column']) ? $_GET['order'][0]['column'] : "";
        $orderColumnName = isset($_GET['columns'][$orderColumn]['name']) ? $_GET['columns'][$orderColumn]['name'] : null;
        $orderDir = !empty($_GET['order'][0]['dir']) && strtolower($_GET['order'][0]['dir']) === 'asc'? 'asc' : 'desc';

        // Get risks requiring mitigations
        $audit_tests = get_audit_tests($orderColumnName, $orderDir);
        $recordsTotal = count($audit_tests);
        $data = array();

        foreach ($audit_tests as $key=>$audit_test)
        {
            // If it is not requested to view all
            if($_GET['length'] != -1){
                if($key < $_GET['start']){
                    continue;
                }
                if($key >= ($_GET['start'] + $_GET['length'])){
                    break;
                }
            }
            
            $active_audits_url = $_SESSION['base_url'].'/compliance/active_audits.php?test_id='.$audit_test['id'];
            $past_audits_url = $_SESSION['base_url'].'/compliance/past_audits.php?test_id='.$audit_test['id'];
            $buttons = '<button class="btn btn-primary btn-initiate-audit" style="width:100%" id="'.$audit_test['id'].'">'.$escaper->escapeHtml($lang['InitiateAudit']).'</button>
                        <a class="btn btn-secondary my-1" style="width:100%" type="button" href="'.$active_audits_url.'" target="_blank"><i class="mdi mdi-open-in-new mx-2"></i>'.$escaper->escapeHtml($lang['ViewActiveAudits']).'</a>
                        <a class="btn btn-secondary" style="width:100%" type="button"href="'.$past_audits_url.'" target="_blank"><i class="mdi mdi-open-in-new mx-2"></i>'.$escaper->escapeHtml($lang['ViewPastAudits']).'</a>';

            $data[] = [
                $buttons,
                $escaper->escapeHtml($audit_test['name']),
                $escaper->escapeHtml($audit_test['framework_names']),
                $audit_test['last_date'],
                $audit_test['last_test_result'],
                $audit_test['next_date'],
            ];
        }

    $result = array(
        'draw' => $draw,
        'data' => $data,
        'recordsTotal' => $recordsTotal,
        'recordsFiltered' => $recordsTotal,
    );
    echo json_encode($result);
    exit;
    
}

/*******************************
 * FUNCTION: GET CONTROL BY ID *
 *******************************/
function getControlResponse()
{
    global $lang, $escaper;

    api_rbac_require('governance', $escaper->escapeHtml($lang['NoPermissionForGovernance']));
        $id = (int) ($_GET['control_id'] ?? 0);

        // LEG-P2-03: Fail-closed IDOR scope check when Legacy Registry is deployed
        if ($id > 0 && function_exists('table_exists') && table_exists('cm_legacy_control_registry')) {
            require_once realpath(__DIR__ . '/cm/CmScopeService.php');
            $scDb = db_open();
            $allowed = \Cm\CmScopeService::canAccessLegacyControl($scDb, (int) ($_SESSION['uid'] ?? 0), $id);
            db_close($scDb);
            if (!$allowed) {
                json_response(403, 'Access denied: control is outside your assigned scope or is protected.', null);
                return;
            }
        }

        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        $control = get_framework_control($id);
        $control['description'] = utf8ize($control['description']);

        if (!function_exists('control_lifecycle_enabled')) {
            require_once realpath(__DIR__ . '/control_lifecycle.php');
        }
        if (control_lifecycle_enabled() && control_lifecycle_schema_ready()) {
            $def = control_lifecycle_load_definition((int) $id);
            if (is_array($def)) {
                // LEG-P2-04: Pure read-only computation (eliminates DB UPDATE side-effect on GET)
                $meta = control_lifecycle_compute_completeness($def);
                $control['lifecycle'] = [
                    'completeness_score' => (int) ($meta['completeness_score'] ?? 0),
                    'governance_ready' => !empty($meta['governance_ready']),
                    'lifecycle_status' => (string) ($def['lifecycle_status'] ?? CL_LIFECYCLE_ACTIVE),
                ];
            }
        }

        if (!empty($control['custom_values'])) {
            foreach ($control['custom_values'] as &$custom_value) {
                switch ($custom_value['field_type']) {
                    case 'date':
                        $custom_value['value'] = $custom_value['value'] ? format_date($custom_value['value']) : '';
                        break;
                    case 'multidropdown':
                    case 'user_multidropdown':
                        $custom_value['value'] = $custom_value['value'] ? explode(',', $custom_value['value']) : '';
                        break;
                }
            }
        }
        $mapped_frameworks = get_mapping_control_frameworks($id);
        $frameworks_html = "";
        foreach ($mapped_frameworks as $framework){
            $frameworks_html .= "<tr>\n";
                $frameworks_html .= "<td>".create_dropdown('frameworks', $framework['framework'],'map_framework_id[]', true, false, true, 'required')."</td>\n";
                $frameworks_html .= "<td><input type='text' name='reference_name[]' value='".$escaper->escapeHtml($framework['reference_name'])."' class='form-control' maxlength='100' required></td>\n";
                $frameworks_html .= "<td class='text-center'><a href='javascript:void(0);' class='control-block--delete-mapping' title='".$escaper->escapeHtml($lang["Delete"])."'><i class='fa fa-trash'></i></a></td>\n";
            $frameworks_html .= "</tr>\n";
        }
        $mapped_assets = get_control_to_assets($id);
        $assets_html = "";
        foreach ($mapped_assets as $assets){
            $assets_html .= "<tr>\n";
                $assets_html .= "<td>".create_dropdown("control_maturity", $assets['control_maturity'], "asset_maturity[]", false, false, true, "required")."</td>\n";
                $assets_html .= "<td><select class='assets-asset-groups-select' name='assets_asset_groups[]' multiple placeholder='".$escaper->escapeHtml($lang['AffectedAssetsWidgetPlaceholder'])."'' required></select></td>\n";
                $assets_html .= "<td class='text-center'><a href='javascript:void(0);' class='control-block--delete-asset' title='".$escaper->escapeHtml($lang["Delete"])."'><i class='fa fa-trash'></i></a></td>\n";
            $assets_html .= "</tr>\n";
            $control['mapped_maturity'][] = $assets['control_maturity'];
        }
        json_response(200, "Get framework control by ID", ["control" => $control, "mapped_frameworks" => $frameworks_html, "mapped_assets" => $assets_html]);
}

/*********************************
 * FUNCTION: GET FRAMEWORK BY ID *
 *********************************/
function getFrameworkResponse()
{
    global $lang, $escaper;

    api_rbac_require('governance', $escaper->escapeHtml($lang['NoPermissionForGovernance']));
        $id = $_GET['framework_id'];
        $framework = get_framework($id);

        if (!empty($framework['custom_values'])) {
            foreach ($framework['custom_values'] as &$custom_value) {
                switch ($custom_value['field_type']) {
                    case 'date':
                        $custom_value['value'] = $custom_value['value'] ? format_date($custom_value['value']) : '';
                        break;
                    case 'multidropdown':
                    case 'user_multidropdown':
                        $custom_value['value'] = $custom_value['value'] ? explode(',', $custom_value['value']) : '';
                        break;
                }
            }
        }

        json_response(200, "Get framework by ID", ["framework" => $framework]);
}

/***********************************************************************
 * FUNCTION: RETURN JSON DATA FOR DEFINE TESTS DATATABLE IN COMPLIANCE *
 ***********************************************************************/
function getDefineTestsResponse()
{
    global $lang;
    global $escaper;

    api_rbac_require('compliance', $escaper->escapeHtml($lang['NoPermissionForCompliance']));
        $draw = $escaper->escapeHtml($_POST['draw']);
        $control_framework = empty($_POST['control_framework']) ? [] : $_POST['control_framework'];
        $control_family = isset($_POST['control_family']) ? $_POST['control_family'] : [];
        $control_name = isset($_POST['control_name']) ? $_POST['control_name'] : "";

        $controls = get_framework_controls_by_filter("all", "all", "all", $control_family, $control_framework, "all", "all", "all", $control_name);

         // If team separation is enabled
        if (team_separation_extra()) {
            //Include the team separation extra
            require_once(realpath(__DIR__ . '/../extras/separation/index.php'));

            // It means that either the user is an admin
            // or everyone has access to the tests/audits.
            // It means we can treat Team Separation like it is disabled        
            $separation_enabled = !should_skip_test_and_audit_permission_check();
        } else {
            $separation_enabled = false;
        }

        // Remove those controls from the results that have no frameworks mapped
        $controls = array_filter($controls, fn($c) => !empty($c['framework_ids'])); 

        // Reindex the array after filtering
        $controls = array_values($controls);

        $recordsTotal = count($controls);

        $data = array();
        foreach ($controls as $key=>$control)
        {
            // If it is not requested to view all
            if($_POST['length'] != -1){
                if($key < $_POST['start']){
                    continue;
                }
                if($key >= ($_POST['start'] + $_POST['length'])){
                    break;
                }
            }

            $tests = get_framework_control_tests_by_control_id($control['id']);
            $html = "<div class='control-block item-block clearfix'>\n";
                $html .= "<div class='control-block--header clearfix' data-project=''>\n";
                    $html .= "<br>\n";
                    $html .= "<div class='control-block--row'>\n";
                        $html .= "<table class='table table-borderless'>\n";
                            $html .= "<tr>\n";
                                $html .= "<td width='20%' align='right'><strong>".$escaper->escapeHtml($lang['ControlLongName'])."</strong>: </td>\n";
                                $html .= "<td width='80%'>".$escaper->escapeHtml($control['long_name'])."</td>\n";
                            $html .= "</tr>\n";
                            $html .= "<tr>\n";
                                $html .= "<td align='right'><strong>".$escaper->escapeHtml($lang['ControlOwner'])."</strong>: </td>\n";
                                $html .= "<td>".$escaper->escapeHtml($control['control_owner_name'])."</td>\n";
                            $html .= "</tr>\n";
                            $html .= "<tr>\n";
                                $html .= "<td align='right'><strong>". $escaper->escapeHtml($lang['Description']) ."</strong>: </td>\n";
                                $html .= "<td>". $escaper->purifyHtml($control['description']) ."</td>\n";
                            $html .= "</tr>\n";
                            $mapped_frameworks = get_mapping_control_frameworks($control['id']);
                            if(count($mapped_frameworks) > 0){
                                $html .= "<tr><td colspan='2'>\n";
                                    $html .= "<div class='container-fluid'>\n";
                                        $html .= "<div class='well'>";
                                            $html .= "<h5><span>".$escaper->escapeHtml($lang['MappedControlFrameworks'])."</span></h5>";
                                            $html .= "<table width='100%' class='table table-bordered'>\n";
                                                $html .= "<tr>\n";
                                                    $html .= "<th width='50%'>".$escaper->escapeHtml($lang['Framework'])."</th>\n";
                                                    $html .= "<th width='35%'>".$escaper->escapeHtml($lang['Control'])."</th>\n";
                                                $html .= "</tr>\n";
                                                foreach ($mapped_frameworks as $framework){
                                                    $html .= "<tr>\n";
                                                        $html .= "<td>".$escaper->escapeHtml($framework['framework_name'])."</td>\n";
                                                        $html .= "<td>".$escaper->escapeHtml($framework['reference_name'])."</td>\n";
                                                    $html .= "</tr>\n";
                                                }
                                            $html .= "</table>\n";
                                        $html .= "</div>\n";
                                    $html .= "</div>\n";
                                $html .= "</td></tr>\n";
                            }
                        $html .= "</table>\n";
                    $html .= "</div>\n";

                    if(isset($_SESSION["define_tests"]) && $_SESSION["define_tests"] == 1){
                        $html .= "<div class='float-end mb-2'>\n";
                            $html .= "<button type='button' data-control-id='". $control['id'] ."' class='btn btn-dark add-test'>".$escaper->escapeHtml($lang['AddTest'])."</button>";
                        $html .= "</div>\n";
                    }
                    $html .= "<div class='framework-control-test-list'>\n";
                        $html .= "<table width='100%' class='table table-bordered table-striped table-condensed sortable'>\n";
                            $html .= "
                                <thead class='table-active'>
                                    <tr>
                                        <th style='width: 100px; min-width: 100px'>".$escaper->escapeHtml($lang['ID'])."</th>
                                        <th style='width: 150px; min-width: 150px'>".$escaper->escapeHtml($lang['TestName'])."</th>
                                        <th style='width: 100px; min-width: 100px'>".$escaper->escapeHtml($lang['Tester'])."</th>
                                        <th style='width: 100px; min-width: 100px'>".$escaper->escapeHtml($lang['AdditionalStakeholders'])."</th>
                                        <th style='width: 150px; min-width: 150px'>".$escaper->escapeHtml($lang['Tags'])."</th>
                                        <th style='width: 110px; min-width: 110px'>".$escaper->escapeHtml($lang['TestFrequency'])."</th>
                                        <th style='width: 110px; min-width: 110px'>".$escaper->escapeHtml($lang['LastTestDate'])."</th>
                                        <th style='width: 110px; min-width: 110px'>".$escaper->escapeHtml($lang['NextTestDate'])."</th>
                                        <th style='width: 130px; min-width: 130px'>".$escaper->escapeHtml($lang['ApproximateTime'])."</th>
                                        <th class='text-center' style='width: 50px; min-width: 50px'>".$escaper->escapeHtml($lang['Actions'])."</th>
                                    </tr>
                                </thead>
                            ";
                            $html .= "<tbody>";
                                foreach($tests as $test){
                                    if ($separation_enabled) {
                                        if (!is_user_allowed_to_access($_SESSION['uid'], $test['id'], 'test')) {
                                            continue;
                                        }
                                    }
                                    // SEC-3 minimum safe containment: hide tests that carry
                                    // resolvable team scope data outside the user's scope.
                                    if (!$separation_enabled && !compliance_object_in_user_scope((int)($_SESSION['uid'] ?? 0), 'test', (int)$test['id'])) {
                                        continue;
                                    }
                                    $tags_view = "";
                                    if ($test['tags']) {
                                        foreach(str_getcsv($test['tags']) as $tag) {
                                            $tags_view .= "<button class=\"btn btn-secondary btn-sm\" style=\"pointer-events: none;margin-right:2px;padding: 4px 12px;\" role=\"button\" aria-disabled=\"true\">" . $escaper->escapeHtml($tag) . "</button>";
                                        }
                                    } else {
                                        $tags_view .= "";
                                    }
                                    
                                    $last_date = format_date($test['last_date']);
                                    $next_date = format_date($test['next_date']);
                                    if(isset($_SESSION["edit_tests"]) && $_SESSION["edit_tests"] == 1){
                                        $edit_row = "<a class='edit-test mx-1' data-id=\"{$escaper->escapeHtml($test['id'])}\" role='button'><i class=\"fa fa-edit\"></i></a>";
                                    } else $edit_row = "";
                                    if(isset($_SESSION["delete_tests"]) && $_SESSION["delete_tests"] == 1){
                                        $delete_row = "<a class='delete-row mx-1' data-toggle=\"modal\" data-id=\"{$escaper->escapeHtml($test['id'])}\" role='button'><i class=\"fa fa-trash\"></i></a>";
                                    } else $delete_row = "";

                                    
                                    $html .= "
                                        <tr>
                                            <td>".$escaper->escapeHtml($test['id'])."</td>
                                            <td>".$escaper->escapeHtml($test['name'])."</td>
                                            <td>".$escaper->escapeHtml($test['tester_name'])."</td>
                                            <td>".$escaper->escapeHtml(get_stakeholder_names($test['additional_stakeholders'], 3))."</td>
                                            <td>".$tags_view."</td>
                                            <td class='text-center'>".(int)$test['test_frequency']. " " .$escaper->escapeHtml($test['test_frequency'] > 1 ? $escaper->escapeHtml($lang['days']) : $escaper->escapeHtml($lang['Day']))."</td>
                                            <td class='text-center'>".$escaper->escapeHtml($last_date)."</td>
                                            <td class='text-center'>".$escaper->escapeHtml($next_date)."</td>
                                            <td class='text-center'>".(int)$test['approximate_time']. " " .$escaper->escapeHtml($test['approximate_time'] > 1 ? $escaper->escapeHtml($lang['minutes']) : $escaper->escapeHtml($lang['minute']))."</td>
                                            <td class='text-center'>{$edit_row}{$delete_row}
                                            </td>
                                        </tr>
                                    ";
                                }
                            $html .= "</tbody>";
                        $html .= "</table>\n";
                    $html .= "</div>\n";
                $html .= "</div>\n";
            $html .= "</div>\n";
            $data[] = [$html];
        }
        $result = array(
            'draw' => $draw,
            'data' => $data,
            'recordsTotal' => $recordsTotal,
            'recordsFiltered' => $recordsTotal,
        );
        echo json_encode($result);
    exit;
}

/***********************
 * FUNCTION: GET TESTS *
 ***********************/
function getTestResponse()
{
    global $lang, $escaper;
    
    $id = (int)$_GET['id'];

    api_rbac_require('compliance', $escaper->escapeHtml($lang['NoPermissionForCompliance']));
        // If team separation is enabled
        if (team_separation_extra()) {
            //Include the team separation extra
            require_once(realpath(__DIR__ . '/../extras/separation/index.php'));
            if (!is_user_allowed_to_access($_SESSION['uid'], $id, 'test')) {
                set_alert(true, "bad", $escaper->escapeHtml($lang['NoPermissionForThisTest']));
                json_response(400, get_alert(true), null);
                return;
            }
        }

        $test = get_framework_control_test_by_id($id);
        if($test){

            $test['last_date'] = format_date($test['last_date']);
            $test['next_date'] = format_date($test['next_date']);
            
            json_response(200, "success", $test);
        }else{
            json_response(400, "Ivalid test ID.", NULL);
        }

}

/*******************************************************
 * FUNCTION: RETURN JSON DATA FOR INITIATE AUDITS TREE *
 *******************************************************/
function getInitiateTestAuditsResponse() {

    global $lang;
    global $escaper;

    api_rbac_require('compliance', $escaper->escapeHtml($lang['NoPermissionForCompliance']));

        $filter_by_text         = $_GET["filter_by_text"];
        $filter_by_status       = empty($_GET["filter_by_status"]) ? [] : $_GET["filter_by_status"];
        $filter_by_frequency    = $_GET["filter_by_frequency"];
        $filter_by_framework    = empty($_GET["filter_by_framework"]) ? [] : $_GET["filter_by_framework"];
        $filter_by_control      = $_GET["filter_by_control"];

        $results = array();

        // If team separation is enabled
        if (team_separation_extra()) {

            //Include the team separation extra
            require_once(realpath(__DIR__ . '/../extras/separation/index.php'));

            // It means that either the user is an admin
            // or everyone has access to the tests/audits.
            // It means we can treat Team Separation like it is disabled
            if (should_skip_test_and_audit_permission_check()) {

                $separation_enabled = false;

            } else {

                $separation_enabled = true;
                $compliance_separation_access_info = get_compliance_separation_access_info();

            }

        } else {
            
            $separation_enabled = false;

        }

        // If framework was loaded
        if (empty($_GET['id'])) {

            // Get active frameworks
            $frameworks = get_initiate_frameworks_by_filter($filter_by_text, $filter_by_status, $filter_by_frequency, $filter_by_framework, $filter_by_control);
            
            foreach ($frameworks as $framework) {

                if ($separation_enabled && !in_array($framework['value'], $compliance_separation_access_info['frameworks'])) {

                    continue;

                }

                if (isset($_SESSION["initiate_audits"]) && $_SESSION["initiate_audits"] == 1) {

                    $action = "
                        <div class='text-center'>
                            <button data-id='{$framework['value']}' type='button' class='btn btn-dark initiate-framework-audit-btn' >{$escaper->escapeHtml($lang['InitiateFrameworkAudit'])}</button>
                        </div>
                    ";

                } else {

                    $action = "";

                }

                $results[] = array(
                    'id' => 'framework_'.$framework['value'],
                    'state' => 'closed',
                    'name' => "<span class='framework-name' data-id='{$framework['value']}' title='{$escaper->escapeHtml($lang['Framework'])}'>{$escaper->escapeHtml($framework['name'])}</span>",
                    'last_audit_date' => $escaper->escapeHtml(format_date($framework['last_audit_date'])),
                    'test_frequency' => $escaper->escapeHtml($framework['desired_frequency']),
                    'next_audit_date' => $escaper->escapeHtml(format_date($framework['next_audit_date'])),
                    'status' => $escaper->escapeHtml($framework['status'] == 1 ? $lang['Active'] : $lang['Inactive']),
                    'action' => $action
                );
            }
            
        // If a framework node was clicked
        } elseif (stripos($_GET['id'], "framework_") !== false) {

            $framework_value = (int)str_replace("framework_", "", $_GET['id']);
            $framework_controls = get_initiate_controls_by_filter($filter_by_text, $filter_by_status, $filter_by_frequency, $filter_by_framework, $filter_by_control, $framework_value);

            foreach ($framework_controls as $framework_control) {

                if ($separation_enabled && !in_array($framework_control['id'], $compliance_separation_access_info['framework_controls'])) {
                    
                    continue;

                }
                
                if (isset($_SESSION["initiate_audits"]) && $_SESSION["initiate_audits"] == 1) {
                    
                    $action = "
                        <div class='text-center'>
                            <button data-id='{$framework_control['id']}' type='button' class='btn btn-dark initiate-control-audit-btn' >{$escaper->escapeHtml($lang['InitiateControlAudit'])}</button>
                        </div>
                    ";

                } else {
                    
                    $action = "";

                }

                $results[] = array(
                    'id' => "control_".$framework_value."_".$framework_control['id'],
                    'state' => 'closed',
                    'name' => "<span class='control-name' data-id='{$framework_control['id']}' title='".$escaper->escapeHtml($lang['Control'])."'>".$escaper->escapeHtml($framework_control['short_name'])."</span>",
                    'last_audit_date' => $escaper->escapeHtml(format_date($framework_control['last_audit_date'])),
                    'test_frequency' => $escaper->escapeHtml($framework_control['desired_frequency']),
                    'next_audit_date' => $escaper->escapeHtml(format_date($framework_control['next_audit_date'])),
                    'status' => $escaper->escapeHtml($framework_control['status'] == 1 ? $lang['Active'] : $lang['Inactive']),
                    'action' => $action
                );

            }
            
        } elseif (stripos($_GET['id'], "control_") !== false) {

            $framework_and_control = str_replace("control_", "", $_GET['id']);
            $framework_id = (int)explode("_", $framework_and_control)[0];
            $control_id = (int)explode("_", $framework_and_control)[1];

            $framework_control_tests = get_initiate_tests_by_filter($filter_by_text, $filter_by_status, $filter_by_frequency, $filter_by_framework, $filter_by_control, $framework_id, $control_id);

            foreach ($framework_control_tests as $framework_control_test) {

                if ($separation_enabled && !in_array($framework_control_test['id'], $compliance_separation_access_info['framework_control_tests'])) {
                    
                    continue;

                }

                if (isset($_SESSION["initiate_audits"]) && $_SESSION["initiate_audits"] == 1) {

                    $action = "
                        <div class='text-center'>
                            <button data-id='{$framework_control_test['id']}' type='button' class='btn btn-dark initiate-test-btn' >{$escaper->escapeHtml($lang['InitiateTest'])}</button>
                        </div>
                    ";

                } else {

                    $action = "";

                }

                $results[] = array(
                    'id' => "test_".$framework_and_control."_".$framework_control_test['id'],
                    'state' => 'open',
                    'name' => "<a class='test-name' data-id='{$framework_control_test['id']}' href='".$_SESSION['base_url']."/' title='".$escaper->escapeHtml($lang['Test'])."'>".$escaper->escapeHtml($framework_control_test['name'])."</a>",
                    'test_frequency' => $escaper->escapeHtml($framework_control_test['test_frequency']),
                    'last_audit_date' => $escaper->escapeHtml(format_date($framework_control_test['last_date'])),
                    'next_audit_date' => $escaper->escapeHtml(format_date($framework_control_test['next_date'])),
                    'status' => $escaper->escapeHtml($framework_control_test['status'] == 1 ? $lang['Active'] : $lang['Inactive']),
                    'action' => $action
                );

            }
        }

        echo json_encode($results);

    exit;

}

/**********************************************************************
 * FUNCTION: RETURN JSON DATA FOR PAST AUDITS DATATABLE IN COMPLIANCE *
 **********************************************************************/
function getPastTestAuditsResponse()
{
    global $lang;
    global $escaper;

    api_rbac_require('compliance', $escaper->escapeHtml($lang['NoPermissionForCompliance']));
        $draw = $escaper->escapeHtml($_POST['draw']);

        // Filter params
        $filters = array(
            "filter_text"   => $escaper->escapeHtml($_POST['filter_text']),
            "filter_control"        => empty($_POST['filter_control']) ? [] : $_POST['filter_control'],
            "filter_test_result"    => empty($_POST['filter_test_result']) ? [] : $_POST['filter_test_result'],
            "filter_framework"      => empty($_POST['filter_framework']) ? [] : $_POST['filter_framework'],
            "filter_tags"           => empty($_POST['filter_tags']) ? [] : $_POST['filter_tags'],
            "filter_start_audit_date"   => $_POST['filter_start_audit_date'] ? get_standard_date_from_default_format($_POST['filter_start_audit_date']) : "",
            "filter_end_audit_date"     => $_POST['filter_end_audit_date'] ? get_standard_date_from_default_format($_POST['filter_end_audit_date']) : "",
            "filter_testname"   => empty($_POST['filter_testname']) ? '' : $_POST['filter_testname']
        );

        $columnNames = array(
            "test_name",
            "last_date",
            "control_name",
            "framework_name",
            "tags",
            "status",
            "test_result",
        );
        $orderColumn = isset($_POST['order'][0]['column']) ? (int)$_POST['order'][0]['column'] : -1;
        $columnName = isset($columnNames[$orderColumn]) ? $columnNames[$orderColumn] : false;
        $orderDir = isset($_POST['order'][0]['dir']) && strtolower($_POST['order'][0]['dir']) == "asc" ? "asc" : "desc";

        $column_filters = [];
        for ( $i=0 ; $i<count($_POST['columns']) ; $i++ ) {
            if ( isset($_POST['columns'][$i]) && $_POST['columns'][$i]['searchable'] == "true" && $_POST['columns'][$i]['search']['value'] != '' ) {
                $column_filters[$_POST['columns'][$i]['name']] = $_POST['columns'][$i]['search']['value'];
            }
        }

        // Get past tests
        $past_test_audits = get_framework_control_test_audits(false, $columnName, $orderDir, $filters, $column_filters);

        $recordsTotal = count($past_test_audits);

        $data = array();

        foreach ($past_test_audits as $key=>$test_audit)
        {
            // If it is not requested to view all
            if($_POST['length'] != -1){
                if($key < $_POST['start']){
                    continue;
                }
                if($key >= ($_POST['start'] + $_POST['length'])){
                    break;
                }
            }

            $background_class = $escaper->escapeHtml($test_audit['background_class']);

            $test_date = format_date($test_audit['test_date']);
            if(isset($_SESSION["modify_audits"]) && $_SESSION["modify_audits"] == 1){
                $reopen_button = "<button class='reopen btn btn-primary' data-id='{$test_audit['id']}'>".$escaper->escapeHtml($lang['Reopen'])."</button>";
            } else $reopen_button = "";

            $tags_view = "";
            if ($test_audit['tags']) {
                foreach(str_getcsv($test_audit['tags']) as $tag) {
                    $tags_view .= "<span class=\"badge bg-secondary me-2\" role=\"button\" aria-disabled=\"true\">" . $escaper->escapeHtml($tag) . "</span>";
                }
            } else {
                $tags_view .= "";
            } 

            $data[] = [
                "<div ><a href='".$_SESSION['base_url']."/compliance/view_test.php?id=".$test_audit['id']."' class='text-left'>".$escaper->escapeHtml($test_audit['name'])."</a><input type='hidden' class='background-class' data-background='{$background_class}'></div>",
                "<div>".$escaper->escapeHtml($test_date)."</div>",
                "<div >".$escaper->escapeHtml($test_audit['control_name'])."</div>",
                "<div >".$escaper->escapeHtml($test_audit['framework_name'])."</div>",
                "<div >".$tags_view."</div>",
                "<div >".$escaper->escapeHtml($test_audit['audit_status_name'])."</div>",
                "<div >".$escaper->escapeHtml($test_audit['test_result'] ? $test_audit['test_result'] : "--")."</div>",
                "<div class='text-center'>".$reopen_button."</div>",
            ];
        }
        $result = array(
            'draw' => $draw,
            'data' => $data,
            'recordsTotal' => $recordsTotal,
            'recordsFiltered' => $recordsTotal,
        );
        echo json_encode($result);
        exit;
}

/************************************************************************
 * FUNCTION: RETURN JSON DATA FOR ACTIVE AUDITS DATATABLE IN COMPLIANCE *
 ************************************************************************/
function getActiveTestAuditsResponse() {

    global $lang;
    global $escaper;

    api_rbac_require('compliance', $escaper->escapeHtml($lang['NoPermissionForCompliance']));

        $draw = $escaper->escapeHtml($_POST['draw']);

        // should check if sorting is enabled
        if (isset($_POST['order'])) {

            $orderColumn = (int)$_POST['order'][0]['column'];
            $orderDir = strtolower($_POST['order'][0]['dir']) == "asc" ? "asc" : "desc";

        // if not, we should set the default value
        } else {

            $orderColumn = 0;
            $orderDir = "asc";

        }

        // Filter params
        $filters = array(
            "filter_text"       => $escaper->escapeHtml($_POST['filter_text']),
            "filter_framework"  => empty($_POST['filter_framework']) ? [] : $_POST['filter_framework'],
            "filter_status"     => empty($_POST['filter_status']) ? [] : $_POST['filter_status'],
            "filter_tester"     => empty($_POST['filter_tester']) ? [] : $_POST['filter_tester'],
            "filter_testname"   => empty($_POST['filter_testname']) ? [] : $_POST['filter_testname'],
            "filter_tags"       => empty($_POST['filter_tags']) ? [] : $_POST['filter_tags'],
        );

        $columnNames = array(
            "test_name",
            "test_frequency",
            "tester",
            "additional_stakeholders",
            "objective",
            "control_name",
            "framework_name",
            "tags",
            "status",
            "test_date",
            "last_date",
            "next_date",
            "actions"
        );

        $column_filters = [];
        for ( $i=0 ; $i<count($_POST['columns']) ; $i++ ) {
            if ( isset($_POST['columns'][$i]) && $_POST['columns'][$i]['searchable'] == "true" && $_POST['columns'][$i]['search']['value'] != '' ) {
                $column_filters[$_POST['columns'][$i]['name']] = $_POST['columns'][$i]['search']['value'];
            }
        }

        // Get active tests
        $active_tests = get_framework_control_test_audits(true, $columnNames[$orderColumn], $orderDir, $filters, $column_filters);

        $recordsTotal = count($active_tests);

        $data = array();

        foreach ($active_tests as $key=>$test)
        {
            // If it is not requested to view all
            if($_POST['length'] != -1){
                if($key < $_POST['start']){
                    continue;
                }
                if($key >= ($_POST['start'] + $_POST['length'])){
                    break;
                }
            }

            if(date("Y-m-d") <= $test['next_date']){
                $next_date_background_class = "green-background";
            }else{
                $next_date_background_class = "red-background";
            }

            $test_date = format_date($test['test_date']);
            $last_date = format_date($test['last_date']);
            $next_date = format_date($test['next_date']);

            if(isset($_SESSION["delete_audits"]) && $_SESSION["delete_audits"] == 1) 
                $delete_button = "<button class='btn btn-primary delete-btn' data-id='{$test['id']}' >".$escaper->escapeHtml($lang['Delete'])."</button>";
            else $delete_button = "";

            $tags_view = "";
            if ($test['tags']) {
                foreach(str_getcsv($test['tags']) as $tag) {
                    $tags_view .= "<span class=\"badge bg-secondary me-2\">" . $escaper->escapeHtml($tag) . "</span>";
                }
            } else {
                $tags_view .= "";
            }

            $data[] = [
                "<div><a href='".$_SESSION['base_url']."/compliance/testing.php?id=".$test['id']."' class='text-left'>".$escaper->escapeHtml($test['name'])."</a><input type='hidden' class='background-class' data-background='{$next_date_background_class}'></div>",
                "<div>".(int)$test['test_frequency']. " " .$escaper->escapeHtml($test['test_frequency'] > 1 ? $lang['days'] : $lang['Day'])."</div>",
                "<div>".$escaper->escapeHtml($test['tester_name'])."</div>",
                "<div>".$escaper->escapeHtml(get_stakeholder_names($test['additional_stakeholders'], 2))."</div>",                
                "<div>".$escaper->purifyHtml($test['objective'])."</div>",
                "<div>".$escaper->escapeHtml($test['control_name'])."</div>",
                "<div>".$escaper->escapeHtml($test['framework_name'])."</div>",
                "<div>".$tags_view."</div>",
                "<div>".$escaper->escapeHtml($test['audit_status_name'])."</div>",
                "<div>".$escaper->escapeHtml($test_date)."</div>",
                "<div>".$escaper->escapeHtml($last_date)."</div>",
                "<div class='text-center '>".$escaper->escapeHtml($next_date)."</div>",
                "<div class='text-center'>".$delete_button."</div>"
            ];
        }
        $result = array(
            'draw' => $draw,
            'data' => $data,
            'recordsTotal' => $recordsTotal,
            'recordsFiltered' => $recordsTotal,
        );
        echo json_encode($result);
        exit;
}

/********************************
 * FUNCTION: SAVE AUDIT COMMENT *
 ********************************/
function saveTestAuditCommentResponse()
{
    global $lang, $escaper;

    api_rbac_require('compliance', $escaper->escapeHtml($lang['NoPermissionForCompliance']));
        $test_audit_id =  (int)$_POST['id'];

        // If team separation is enabled
        if (team_separation_extra()) {
            //Include the team separation extra
            require_once(realpath(__DIR__ . '/../extras/separation/index.php'));
            if (!is_user_allowed_to_access($_SESSION['uid'], $test_audit_id, 'audit')) {
                set_alert(true, "bad", $escaper->escapeHtml($lang['NoPermissionForThisAudit']));
                json_response(400, get_alert(true), null);
                return;
            }
        }

        $comment =  $_POST['comment'];

        // Save comment
        save_test_comment($test_audit_id, $comment);

        $commentList = get_testing_comment_list($test_audit_id);

        $test_audit = get_framework_control_test_audit_by_id($test_audit_id);

        $message = "Comment was added to audit test \"" . $escaper->escapeHtml($test_audit['name']) . "\" by username \"" . $_SESSION['user'] . "\".";
        write_log(compliance_audit_log_object_id((int)$test_audit_id), $_SESSION['uid'], $message, "test_audit");

        json_response(200, get_alert(true), $commentList);

}

/*******************************
 * FUNCTION: DELETE TEST AUDIT *
 *******************************/
function deleteTestAuditResponse()
{
    global $lang, $escaper;

    api_rbac_require('compliance', $escaper->escapeHtml($lang['NoPermissionForCompliance']));
    api_rbac_require('delete_audits', $escaper->escapeHtml($lang['NoPermissionForCompliance']));

        $audit_id = (int)$_POST['id'];

        // If team separation is enabled
        if (team_separation_extra()) {
            //Include the team separation extra
            require_once(realpath(__DIR__ . '/../extras/separation/index.php'));
            if (!is_user_allowed_to_access($_SESSION['uid'], $audit_id, 'audit')) {
                set_alert(true, "bad", $escaper->escapeHtml($lang['NoPermissionForThisAudit']));
                json_response(400, get_alert(true), null);
                return;
            }
        }

        if (!delete_test_audit($audit_id)) {
            set_alert(true, "bad", $escaper->escapeHtml($lang['NoPermissionForThisAction']));
            json_response(400, get_alert(true), null);
            return;
        }

        set_alert(true, "good", $escaper->escapeHtml($lang['TestAuditWasDeletedSuccessfully']));
        json_response(200, get_alert(true), null);

}

/*******************************
 * FUNCTION: REOPEN TEST AUDIT *
 *******************************/
function reopenTestAuditResponse()
{
    global $lang, $escaper;

    api_rbac_require('compliance', $escaper->escapeHtml($lang['NoPermissionForCompliance']));
    api_rbac_require('reopen_audits', $escaper->escapeHtml($lang['NoPermissionForCompliance']));

        $audit_id = $_POST['id'];

        // If team separation is enabled
        if (team_separation_extra()) {
            //Include the team separation extra
            require_once(realpath(__DIR__ . '/../extras/separation/index.php'));
            if (!is_user_allowed_to_access($_SESSION['uid'], $audit_id, 'audit')) {
                set_alert(true, "bad", $escaper->escapeHtml($lang['NoPermissionForThisAudit']));
                json_response(400, get_alert(true), null);
                return;
            }
        }

        if (!reopen_test_audit($audit_id)) {
            set_alert(true, "bad", $escaper->escapeHtml($lang['NoPermissionForThisAction']));
            json_response(400, get_alert(true), null);
            return;
        }

        $result = array(
            'status' => true
        );

        set_alert(true, "good", "Reopen Test Audit");
        json_response(200, get_alert(true), null);

}

/********************************************
 * FUNCTION: CUSTOMIZATION ADD CUSTOM FIELD *
 ********************************************/
function customization_addCustomField()
{
    api_guard_system_admin();

    // Check customization extra is enabled
    if (customization_extra())
    {
        // If the customization extra file exists
        if (file_exists(realpath(__DIR__ . '/../extras/customization/index.php')))
        {
            // Include the file
            require_once(realpath(__DIR__ . '/../extras/customization/index.php'));

            // Call the addCustomField function
            addCustomField();
        }
    }
}

/***********************************************
 * FUNCTION: CUSTOMIZATION DELETE CUSTOM FIELD *
 ***********************************************/
function customization_deleteCustomField()
{
    api_guard_system_admin();

    // Check customization extra is enabled
    if (customization_extra())
    {
        // If the customization extra file exists
        if (file_exists(realpath(__DIR__ . '/../extras/customization/index.php')))
        {
            // Include the file
            require_once(realpath(__DIR__ . '/../extras/customization/index.php'));

            // Call the deleteCustomField function
            deleteCustomField();
        }
    }
}

/********************************************
 * FUNCTION: CUSTOMIZATION GET CUSTOM FIELD *
 ********************************************/
function customization_getCustomField()
{
    api_guard_system_admin();

    // Check customization extra is enabled
    if (customization_extra())
    {
        // If the customization extra file exists
        if (file_exists(realpath(__DIR__ . '/../extras/customization/index.php')))
        {
            // Include the file
            require_once(realpath(__DIR__ . '/../extras/customization/index.php'));

            // Call the getCustomField function
            getCustomField();
        }
    }
}

/********************************************
 * FUNCTION: GET RESPONSIBILITES BY ROLE ID *
 ********************************************/
function getResponsibilitiesByRoleIdForm(){
    global $lang, $escaper;
    if (!is_session_authenticated()) {
        $message = $escaper->escapeHtml($lang["AdminPermissionRequired"]);
        json_response(400, $message);
        return;
    }

    if (!api_rbac_is_system_admin()) {
        api_rbac_require('admin.roles', $escaper->escapeHtml($lang["AdminPermissionRequired"]));
    }

    $role_id = (int) ($_GET['role_id'] ?? 0);
    if ($role_id <= 0) {
        json_response(400, 'Role is required');

        return;
    }

    $role = get_role($role_id);
    if (!$role) {
        json_response(404, 'Role not found', [
            'value' => $role_id,
            'responsibilities' => [],
            'admin' => 0,
            'default' => 0,
            'permission_policy' => ['invalid' => [], 'allowed_categories' => [], 'role_slug' => ''],
            'permission_sod' => ['by_permission' => [], 'conflicts' => []],
        ]);

        return;
    }

    json_response(200, 'Success', $role);
}

/**
 * Permission-level SoD preview for role editor (baseline vs new conflicts).
 */
function getPermissionSodByRoleIdForm(): void
{
    global $lang, $escaper;

    if (!is_session_authenticated()) {
        json_response(400, $escaper->escapeHtml($lang['AdminPermissionRequired']));

        return;
    }

    api_rbac_require('admin', $escaper->escapeHtml($lang['AdminPermissionRequired']));

    require_once realpath(__DIR__ . '/rbac_permission_sod.php');
    require_once realpath(__DIR__ . '/rbac_unified_store.php');

    $legacy_role_id = (int) ($_GET['role_id'] ?? 0);
    $permission_ids = [];
    if (!empty($_GET['permission_ids'])) {
        $permission_ids = array_map('intval', array_filter(explode(',', (string) $_GET['permission_ids']), 'is_numeric'));
    }

    $roles_id = rbac_store_resolve_role_id_from_legacy($legacy_role_id);
    if ($roles_id === null) {
        if ($permission_ids === []) {
            json_response(200, 'Success', rbac_permission_sod_format_for_api(0, []));

            return;
        }
        json_response(400, 'Unknown role');

        return;
    }

    if ($permission_ids === []) {
        $permission_ids = rbac_store_get_permission_ids_for_legacy_role($legacy_role_id);
    }

    json_response(200, 'Success', rbac_permission_sod_format_for_api($roles_id, $permission_ids));
}

/******************************
 * FUNCTION: ADD IMPACT VALUE *
 ******************************/
function add_impact_api(){
    global $lang, $escaper;

    api_guard_system_admin();

    // Create a new impact
    if(add_impact()){
            $status = "good";
            $message = $escaper->escapeHtml($lang["SuccessAddingImpact"]);
            $status_code = 200;
        }else{
            $status = "bad";
            $message = $escaper->escapeHtml($lang["FailAddingImpact"]);
            $status_code = 400;
        }

    set_alert(true, $status, $message);
    // Return a JSON response
    json_response($status_code, $message);
}

/**********************************
 * FUNCTION: ADD LIKELIHOOD VALUE *
 **********************************/
function add_likelihood_api(){
    global $lang, $escaper;

    api_guard_system_admin();

    // Create a new likelihood
    if(add_likelihood()){
        $status = "good";
        $message = $escaper->escapeHtml($lang["SuccessAddingLikelihood"]);
        $status_code = 200;
    }else{
        $status = "bad";
        $message = $escaper->escapeHtml($lang["FailAddingLikelihood"]);
        $status_code = 400;
    }

    set_alert(true, $status, $message);
    json_response($status_code, $message);
}

/*********************************
 * FUNCTION: DELETE IMPACT VALUE *
 *********************************/
function delete_impact_api(){
    global $lang, $escaper;

    api_guard_system_admin();

    if(delete_impact()){
        $status = "good";
        $message = $escaper->escapeHtml($lang["SuccessDeletingImpact"]);
        $status_code = 200;
    }else{
        $status = "bad";
        $message = $escaper->escapeHtml($lang["FailDeletingImpact"]);
        $status_code = 400;
    }

    set_alert(true, $status, $message);
    // Return a JSON response
    json_response($status_code, $message);
}

/*************************************
 * FUNCTION: DELETE LIKELIHOOD VALUE *
 *************************************/
function delete_likelihood_api(){
    global $lang, $escaper;

    api_guard_system_admin();

    if(delete_likelihood()){
        $status = "good";
        $message = $escaper->escapeHtml($lang["SuccessDeletingLikelihood"]);
        $status_code = 200;
    }else{
        $status = "bad";
        $message = $escaper->escapeHtml($lang["FailDeletingLikelihood"]);
        $status_code = 400;
    }

    set_alert(true, $status, $message);
    // Return a JSON response
    json_response($status_code, $message);
}

/**********************************************
 * FUNCTION: UPDATE IMPACT OR LIKELIHOOD NAME *
 **********************************************/
function update_impact_or_likelihood_name_api(){
    global $lang, $escaper;

    api_guard_system_admin();

    $value = (int)get_param("POST", "value");
    $name = get_param("POST", "name");
    $type = get_param("POST", "type");
    
    if (!in_array($type, ['impact', 'likelihood'])) {
        set_alert(true, "bad", $lang['YouNeedToSpecifyATypeParameter']);
        $status_code = 400;
    } elseif(strlen($name) > 50) {
        set_alert(true, "bad", _lang(ucfirst($type) . "HasMaxChars", ['length' => 50]));
        $status_code = 400;
    } else {
        if(update_table($type, $name, $value, 50)) {
            set_alert(true, "good", $lang["SuccessUpdating" . ucfirst($type) . "Name"]);
            json_response(200, get_alert(true), ['confirmed_data' => $escaper->escapeHtml($name)]);
            return;
        } else {
            set_alert(true, "bad", $lang["FailUpdating" . ucfirst($type) . "Name"]);
            $status_code = 400;
        }
    }

    // Return a JSON response
    json_response($status_code, get_alert(true), null);
}

/*********************************
 * FUNCTION: UPDATE CUSTOM SCORE *
 *********************************/
function update_custom_score_api(){
    global $lang, $escaper;

    api_guard_system_admin();

    $impact = (int)get_param("POST", "impact");
    $likelihood = (int)get_param("POST", "likelihood");
    $score = (float)get_param("POST", "score");

    if (is_valid_impact_and_likelihood($impact, $likelihood)) {
            if (0 <= $score && $score <= 25.0) {
                set_stored_risk_score($impact, $likelihood, $score, true);
                set_alert(true, "good", $lang["SuccessUpdatingCustomScore"]);
                $confirmed_score = round(get_stored_risk_score($impact, $likelihood), 1);
                $color = get_risk_color_by_method($impact, $likelihood, $confirmed_score);
                json_response(200, get_alert(true), [
                    'confirmed_data' => $escaper->escapeHtml($confirmed_score),
                    'color' => $escaper->escapeHtml($color)
                ]);
            } else {
                set_alert(true, "bad", $lang["RiskScoreIsOutOfRange"]);
                json_response(400, get_alert(true), null);
            }
        } else {
            set_alert(true, "bad", $lang["InvalidImpactOrLikelihood"]);
            json_response(400, get_alert(true), null);
        }
}


/**********************************************
 * FUNCTION: GET DATA FOR DOCUMENTS DATATABLE *
 **********************************************/
function getDocumentsResponse()
{
    global $lang, $escaper;

    api_rbac_require('governance', $escaper->escapeHtml($lang['NoPermissionForGovernance']));
        $type = $_GET['type'];
        $result = get_documents_as_treegrid($type);
        echo json_encode($result);
        exit;
}

/**************************************
 * FUNCTION: GET DOCUMENT BY ID PARAM *
 **************************************/
function getDocumentResponse()
{
    global $lang, $escaper;

    api_rbac_require('governance', $escaper->escapeHtml($lang['NoPermissionForGovernance']));
        $id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
        $document = get_document_by_id($id);

        $document['creation_date'] = format_date($document['creation_date']);
        $document['last_review_date'] = format_date($document['last_review_date']);
        $document['approval_date'] = format_date($document['approval_date']);
        $document['next_review_date'] = format_date($document['next_review_date']);
        $document['control_ids'] = explode(',', $document['control_ids']);
        $document['framework_ids'] = explode(',', $document['framework_ids']);
        $document['team_ids'] = explode(',', $document['team_ids']);
        $document['additional_stakeholders'] = explode(',', $document['additional_stakeholders']);

        json_response(200, "Success", $document);
}

/******************************************************
 * FUNCTION: GET DATA FOR TABULAR DOCUMENTS DATATABLE *
 ******************************************************/
function getTabularDocumentsResponse() {
     
    global $escaper, $lang;
    
    api_rbac_require('governance', $escaper->escapeHtml($lang['NoPermissionForGovernance']));

        $type = $_GET['type'];
        $document_id = isset($_GET['id']) ? (int)$_GET['id'] : 0;

        // If this is request to view all versions of selected document.
        if ($document_id) {

            // Get current document
            $current_document = get_document_by_id($document_id);
            $version = $current_document['file_version'];

            // Get documents with versions
            $documents = get_document_versions_by_id($document_id);
            
            foreach ($documents as $index => &$document) {

                $document['id'] = $document['id'] . "_" . $document['file_version'];
                $document['state'] = "open";
                $document['document_type'] = $escaper->escapeHtml($document['document_type']);
                $document['document_name'] = "<a class='text-info' href='{$_SESSION['base_url']}/governance/download.php?id={$document['unique_name']}' >{$escaper->escapeHtml($document['document_name'])} ({$document['file_version']})</a>";
                $document['status'] = $escaper->escapeHtml(get_name_by_value('document_status', $document['status']));
                
                // if the version is the original version, the creation_date should be the date that the document is created.
                if ($index == 0) {

                    $document['creation_date'] = format_date($document['creation_date']);

                // if the version is the late version, the creation_date should be the date that the file is uploaded.
                } else {

                    $document['creation_date'] = format_date($document['file_upload_time']);
                    
                }

                $document['approval_date'] = format_date($document['approval_date']);
                $document['actions'] = "
                    <div class='text-center nowrap'>
                ";

                if (!empty($_SESSION['delete_documentation']) && $version != $document['file_version']) {
                    $document['actions'] .= "
                        <a class='document--delete mx-1' data-version='{$document['file_version']}' data-id='" . ((int)$document['id']) . "' data-bs-toggle='modal' data-bs-target= '#document-delete-modal' id='document-delete-modal-btn' ><i class='fa fa-trash'></i></a>
                    ";
                }
                $document['actions'] .= "
                    </div>
                ";
            }
            
        // If this is request to view document list.
        } else {

            $filterRules = isset($_GET["filterRules"]) ? json_decode($_GET["filterRules"],true) : array();
            $filtered_documents = array();
            $documents = get_documents($type);
            foreach ($documents as &$document) {
                $frameworks = get_frameworks_by_ids($document["framework_ids"]);
                $framework_names = implode(", ", array_map(function($framework) {
                    return $framework['name'];
                }, $frameworks));

                $control_ids = explode(",", $document["control_ids"]);
                $controls = get_framework_controls_by_filter("all", "all", "all", "all", "all", "all", "all", "all", "", $control_ids);
                $control_names = implode(", ", array_map(function($control) {
                    return $control['short_name'];
                }, $controls));

                // document filtering
                if (count($filterRules)>0) {
                    foreach ($filterRules as $filter) {
                        $value = $filter['value'];
                        switch ($filter['field']) {
                            case "document_name":
                                if (stripos($document['document_name'], $value) === false) {
                                    continue 3;
                                }
                                break;
                            case "document_type":
                                if (stripos($document['document_type'], $value) === false) {
                                    continue 3;
                                }
                                break;
                            case "framework_names":
                                if (stripos($framework_names, $value) === false) {
                                    continue 3;
                                }
                                break;
                            case "control_names":
                                if (stripos($control_names, $value) === false) {
                                    continue 3;
                                }
                                break;
                            case "creation_date":
                                if(stripos(format_date($document['creation_date']), $value) === false) {
                                    continue 3;
                                }
                                break;
                            case "approval_date":
                                if (stripos(format_date($document['approval_date']), $value) === false) {
                                    continue 3;
                                }
                                break;
                            case "status":
                                if (stripos(get_name_by_value('document_status', $document['status']), $value) === false) {
                                    continue 3;
                                }
                                break;
                        }
                    }
                }

                $document['state'] = "closed";
                $document['document_type'] = $escaper->escapeHtml($document['document_type']);
                $document['document_name'] = "<a class='text-info' href='{$_SESSION['base_url']}/governance/download.php?id={$document['unique_name']}' >{$escaper->escapeHtml($document['document_name'])}</a>";
                $document['status'] = $escaper->escapeHtml(get_name_by_value('document_status', $document['status']));
                $document['framework_names'] = $escaper->escapeHtml($framework_names);
                $document['control_names'] = $escaper->escapeHtml($control_names);
                $document['creation_date'] = format_date($document['creation_date']);
                $document['approval_date'] = format_date($document['approval_date']);
                $document['actions'] = "
                    <div class='text-center nowrap'>
                ";
                if (!empty($_SESSION['modify_documentation'])) {
                    $document['actions'] .= "
                        <a class='document--edit mx-1' data-id='" . ((int)$document['id']) . "'><i class='fa fa-edit'></i></a>
                    ";
                }
                if (!empty($_SESSION['delete_documentation'])) {
                    $document['actions'] .= "
                        <a class='document--delete mx-1' data-id='" . ((int)$document['id']) . "' data-type='{$document['document_type']}'><i class='fa fa-trash'></i></a>
                    ";
                }
                $document['actions'] .= "
                    </div>
                ";
                $filtered_documents[] = $document;
            }
            $documents = $filtered_documents;
        }
        
        echo json_encode($documents);
        exit;
}

/*******************************************************
 * FUNCTION: GET DATA FOR MITIGATION CONTROL DATATABLE *
 *******************************************************/
 
function get_mitigation_control_info(){
    global $lang;
    global $escaper;

    api_rbac_require('governance');

    $control_id = $_GET['control_id'];
    $height     = $_GET['scroll_top'];
    
    $some_control = get_framework_controls( $control_id );
    $mapped_frameworks = get_mapping_control_frameworks($control_id);
    if(count($mapped_frameworks) > 0){
        $mapping_framework_table = "
            <table width='100%' class='table table-bordered'>
                <tr>
                    <th width='60%'>".$escaper->escapeHtml($lang['Framework'])."</th>
                    <th width='40%'>".$escaper->escapeHtml($lang['Control'])."</th>
                </tr>";
                foreach ($mapped_frameworks as $framework){
                    $mapping_framework_table .= "<tr>
                        <td>".$escaper->escapeHtml($framework['framework_name'])."</td>
                        <td>".$escaper->escapeHtml($framework['reference_name'])."</td>
                    </tr>";
                }
        $mapping_framework_table .= "</table>";
    } else $mapping_framework_table = "";

    $control_long_name  = $some_control[0]['long_name'];
    $control_short_name = $some_control[0]['short_name'];
    $control_owner      = $some_control[0]['control_owner_name'];
    $control_framework  = $some_control[0]['framework_names'];
    $control_class      = $some_control[0]['control_class_name'];
    $control_phase      = $some_control[0]['control_phase_name'];
    $control_number     = $some_control[0]['control_number'];
    $control_priority   = $some_control[0]['control_priority_name'];
    $control_family     = $some_control[0]['family_short_name'];
    $mitigation_percent = $some_control[0]['mitigation_percent'];
    $description        = $some_control[0]['description'];
    $supplemental_guidance = $some_control[0]['supplemental_guidance'];
    
    $control_info = '<table width="100%" class="table table-bordered">
        <tbody>
            <tr>
                <td width="13%" align="right"><strong>' . $escaper->escapeHtml($lang['ControlShortName']) . '</strong>: </td>
                <td width="57%" colspan="3">'. $escaper->escapeHtml($control_short_name) .'</td>
                <td width="13%" align="right"><strong>' . $escaper->escapeHtml($lang['ControlOwner']) . '</strong>: </td>
                <td width="17%">'. $escaper->escapeHtml($control_owner) .'</td>
            </tr>
            <tr>
                <td align="right"><strong>' . $escaper->escapeHtml($lang['ControlClass']) . '</strong>: </td>
                <td width="22%">'. $escaper->escapeHtml($control_class) .'</td>
                <td width="13%" align="right"><strong>' . $escaper->escapeHtml($lang['ControlPhase']) . '</strong>: </td>
                <td width="22%">'. $escaper->escapeHtml($control_phase) .'</td>
                <td align="right"><strong>' . $escaper->escapeHtml($lang['ControlNumber']) . '</strong>: </td>
                <td>' . $escaper->escapeHtml( $control_number ) . '</td>
            </tr>
            <tr>
                <td align="right"><strong>' . $escaper->escapeHtml($lang['ControlPriority']) . '</strong>: </td>
                <td>' . $escaper->escapeHtml( $control_priority ) . '</td>
                <td width="200px" align="right"><strong>' . $escaper->escapeHtml($lang['ControlFamily']) . '</strong>: </td>
                <td>' . $escaper->escapeHtml( $control_family ) . '</td>
                <td width="200px" align="right"><strong>' . $escaper->escapeHtml($lang['MitigationPercent']) . '</strong>: </td>
                <td>' . $escaper->escapeHtml( $mitigation_percent ) . '%</td>
            </tr>
            <tr>
            <td align="right"><strong>' . $escaper->escapeHtml($lang['Description']) . '</strong>: </td>
            <td colspan="5">' . $escaper->purifyHtml( $description ) . '</td>
            </tr>
            <tr>
            <td align="right"><strong>' . $escaper->escapeHtml($lang['SupplementalGuidance']) . '</strong>: </td>
            <td colspan="5">' . $escaper->purifyHtml( $supplemental_guidance ) . '</td>
            </tr>
            <tr>
            <td align="right"><strong>' . $escaper->escapeHtml($lang['MappedControlFrameworks']) . '</strong>: </td>
            <td colspan="5">' .$mapping_framework_table . '</td>
            </tr>
        </tbody>
    </table>';

    $data['control_info'] = $control_info;
    $data['scroll_top']   = $height;
    
    json_response(200, "Success", $data);
    exit;
}

/*************************************
 * GET TOOLTIP INFO OF THE HIGHCHART *
 *************************************/
function get_tooltip_api()
{
    global $lang;
    global $escaper;

    api_rbac_require('riskmanagement');

    // Get risk ids by comma
    $risk_ids = $_POST['risk_ids'];
    
    // Get risk ids in array
    $risk_ids = explode(",", $risk_ids);

    $tooltip_html ="";

    foreach($risk_ids as $risk_id){
        $risk = get_risk_by_id($risk_id);
        // If risk by risk ID no exist, go to next risk ID
        if(empty($risk[0])){
            continue;
        }
        $risk = $risk[0];

        $calculated_risk = $risk['calculated_risk'];
        $color = get_risk_color_for_scoring($risk, 'inherent');
        
        $rc = isset($risk['risk_code']) && $risk['risk_code'] ? $risk['risk_code'] : '';
        $tooltip_href = $rc ? $_SESSION['base_url'].'/management/view.php?code=' . $escaper->escapeHtml($rc) : $_SESSION['base_url'] . '/' . ltrim(get_risk_url_relative(convert_id($risk['id'])), '../');
        $tooltip_html .=  '<a href="'. $tooltip_href . '" style="" ><b>' . $escaper->escapeHtml(try_decrypt($risk['subject'])) . '</b></a><hr>';
    }

    json_response(200, "result", $tooltip_html);
    exit();
}

/*************************************************************
 * FUNCTION: RETURN JSON DATA FOR PLAN MITIGATIONS DATATABLE *
 *************************************************************/
function getPlanMitigationsDatatableResponse()
{

    global $lang;
    global $escaper;

    // If the user has risk management permissions
    api_rbac_require('riskmanagement', $escaper->escapeHtml($lang['NoPermissionForRiskManagement']));

        $user = get_user_by_id($_SESSION['uid']);
        $settings = json_decode($user["custom_plan_mitigation_display_settings"] ?? '', true);
        $risk_colums_setting = isset($settings["risk_colums"])?$settings["risk_colums"]:[];
        $mitigation_colums_setting = isset($settings["mitigation_colums"])?$settings["mitigation_colums"]:[];
        $review_colums_setting = isset($settings["review_colums"])?$settings["review_colums"]:[];
        $columns_setting = array_merge($risk_colums_setting, $mitigation_colums_setting, $review_colums_setting);
        $columns = [];

        foreach($columns_setting as $column) {
            if(stripos($column[0], "custom_field_") !== false) {
                if(customization_extra() && $column[1] == 1) $columns[] = $column[0];
            } else if($column[1] == 1) {
                $columns[] = $column[0];
            }
        }
        if(!count($columns)){
            $columns = array("id","risk_status","subject","calculated_risk","current_risk","residual_risk_new","submission_date","mitigation_planned","management_review");
        }

        $draw = $escaper->escapeHtml($_POST['draw']);

        $start  = $_POST['start'] ? (int)$_POST['start'] : 0;
        $length = $_POST['length'] ? (int)$_POST['length'] : 10;
        $orderColumn = isset($_POST['order'][0]['column']) ? $_POST['order'][0]['column'] : "";
        $orderColumnName = isset($_POST['columns'][$orderColumn]['name']) ? $_POST['columns'][$orderColumn]['name'] : null;;
        $orderDir = !empty($_POST['order'][0]['dir']) && strtolower($_POST['order'][0]['dir']) === 'asc'? 'asc' : 'desc';

        $column_filters = [];
        for ( $i=0 ; $i<count($_POST['columns']) ; $i++ ) {
            if ( isset($_POST['columns'][$i]) && $_POST['columns'][$i]['searchable'] == "true" && $_POST['columns'][$i]['search']['value'] != '' ) {
                $column_filters[$_POST['columns'][$i]['name']] = $_POST['columns'][$i]['search']['value'];
            }
        }

        // Get risks requiring mitigations
        $risks = get_risks(1, $orderColumnName, $orderDir);

        $encryption_columns = array("regulation", "project", "risk_assessment", "additional_notes", "current_solution", "security_recommendations", "security_requirements", "comments");

        if(encryption_extra()&&in_array($orderColumnName, $encryption_columns)){
            $decrypted_risks = array();
            foreach($risks as $risk)
            {
                $risk['encryption_order'] = try_decrypt($risk[$orderColumnName]);
                $decrypted_risks[] = $risk;
            }
            $risks = $decrypted_risks;
            usort($risks, function($a, $b) use ($orderDir) {
                if($orderDir == "asc") 
                    return strcasecmp($a['encryption_order'], $b['encryption_order']);
                else 
                    return strcasecmp($b['encryption_order'], $a['encryption_order']);
            });
        }

        $risk_levels = get_risk_levels();
        $review_levels = get_review_levels();

        // If we're ordering by the 'management_review' column
        if ($orderColumnName === 'management_review') {
            // Calculate the 'management_review' values
            foreach($risks as &$risk) {
                $risk_level = get_risk_level_name_for_scoring($risk, 'inherent');
                $residual_risk_level = get_risk_level_name_for_scoring($risk, 'residual');

                // If next_review_date_uses setting is Residual Risk.
                if(get_setting('next_review_date_uses') == "ResidualRisk")
                {
                    $next_review = next_review($residual_risk_level, $risk['id'], $risk['next_review'], false, $review_levels);
                }
                // If next_review_date_uses setting is Inherent Risk.
                else
                {
                    $next_review = next_review($risk_level, $risk['id'], $risk['next_review'], false, $review_levels);
                }

                $risk['management_review'] = management_review($risk['id'], $risk['mgmt_review'], $next_review);
                $risk['management_review_text'] = management_review_text_only($risk['mgmt_review'], $next_review);
            }
            unset($risk);

            // Sorting by the management review text as the normal 'management_review' field contains html
            usort($risks, function($a, $b) use ($orderDir){
                // For identical management reviews we're sorting on the id, so the results' order is not changing
                if ($a['management_review_text'] === $b['management_review_text']) {
                    return (int)$a['id'] - (int)$b['id'];
                }
                if($orderDir == "asc") {
                    return strcmp($a['management_review_text'], $b['management_review_text']);
                } else {
                    return strcmp($b['management_review_text'], $a['management_review_text']);
                }
            });
        }

        // If we're ordering by the 'Next Review Date' column
        if ($orderColumnName === 'next_review_date') {
            // Calculate the 'management_review' values
            foreach($risks as &$risk) {
                $risk_level = get_risk_level_name_for_scoring($risk, 'inherent');
                $residual_risk_level = get_risk_level_name_for_scoring($risk, 'residual');

                // If next_review_date_uses setting is Residual Risk.
                if(get_setting('next_review_date_uses') == "ResidualRisk")
                {
                    $next_review = next_review($residual_risk_level, $risk['id'], $risk['next_review'], false, $review_levels);
                }
                // If next_review_date_uses setting is Inherent Risk.
                else
                {
                    $next_review = next_review($risk_level, $risk['id'], $risk['next_review'], false, $review_levels);
                }

                $risk['next_review_text'] = $next_review;
            }

            // Sorting by the management review text as the normal 'management_review' field contains html
            usort($risks, function($a, $b) use ($orderDir){
                // For identical management reviews we're sorting on the id, so the results' order is not changing
                if ($a['next_review_text'] === $b['next_review_text']) {
                    return (int)$a['id'] - (int)$b['id'];
                }
                if($orderDir == "asc") {
                    return strcmp($a['next_review_text'], $b['next_review_text']);
                } else {
                    return strcmp($b['next_review_text'], $a['next_review_text']);
                }
            });
        }

        $review_levels = get_review_levels();
        
        if (!function_exists('risk_calculation_prefetch_ssot_bulk')) {
            require_once realpath(__DIR__ . '/risk_calculation.php');
        }
        $ssot_bulk = risk_calculation_prefetch_ssot_bulk($risks);

        $risks_data = [];
        foreach ($risks as $key=>$risk)
        {
            $color = get_risk_color_for_scoring($risk, 'inherent', $ssot_bulk);

            $risk_level = get_risk_level_name_for_scoring($risk, 'inherent', $ssot_bulk);
            $residual_risk_level = get_risk_level_name_for_scoring($risk, 'residual', $ssot_bulk);

            // If next_review_date_uses setting is Residual Risk.
            if(get_setting('next_review_date_uses') == "ResidualRisk")
            {
                $next_review = next_review($residual_risk_level, $risk['id'], $risk['next_review'], false, $review_levels, false);
            }
            // If next_review_date_uses setting is Inherent Risk.
            else
            {
                $next_review = next_review($risk_level, $risk['id'], $risk['next_review'], false, $review_levels, false);
            }
            $submission_date = date(get_default_datetime_format("g:i A T"), strtotime($risk['submission_date']));
            $mitigation_planned = planned_mitigation(convert_id($risk['id']), $risk['mitigation_id'], "PlanYourMitigations");
            $management_review = management_review(convert_id($risk['id']), $risk['mgmt_review'], $next_review, true, "PlanYourMitigations");
            $data_row = [];
            // Storing the data in a different format for filtering
            // no html - so filtering on 'div' won't return items with <div> in it
            // unencrypted - so don't have to unencrypt again for filtering
            // unescaped - so you can find the correct items searching for '&'
            $filter_data = [];
            foreach($render_columns as $column){
                switch ($column) {
                    default :
                        if(($pos = stripos($column, "custom_field_")) !== false){
                            if(customization_extra()){
                                $field_id = str_replace("custom_field_", "", $column);
                                $custom_values = getCustomFieldValuesByRiskId(convert_id($risk['id']));
                                $text = "";
                                // Get value of custom filed
                                foreach($custom_values as $custom_value)
                                {
                                    // Check if this custom value is for the active field
                                    if($custom_value['field_id'] == $field_id){
                                        $text = get_custom_field_name_by_value($field_id, $custom_value['field_type'], $custom_value['encryption'], $custom_value['value']);
                                        break;
                                    }
                                }
                                $data_row[] = $text;
                                $risk[$column] = strip_tags($text);
                                $filter_data[$column] = $risk[$column];
                            }
                        } else {
                            $data_row[] = $escaper->escapeHtml($risk[$column]);
                            $filter_data[$column] = $risk[$column];
                        }
                        break;
                    case "id":
                        $id = convert_id($risk['id']);
                        $data_row[] = render_risk_link($id, $risk, '&active=PerformManagementReviews#review');
                        $filter_data[$column] = isset($risk['risk_code']) && $risk['risk_code'] ? $risk['risk_code'] : $id;
                        break;
                    case "risk_status":
                        $data_row[] = $escaper->escapeHtml($risk['status']);
                        $filter_data[$column] = $risk['status'];
                        break;
                    case "calculated_risk":
                        $inherent_score = $risk['calculated_risk'];
                        $color = get_risk_color_for_scoring($risk, 'inherent');
                        $inherent_level = get_risk_level_name_for_scoring($risk, 'inherent');
                        $data_row[] = "<div class='".$escaper->escapeHtml($color)."'><div class='risk-cell-holder' style='position:relative;'>" . $escaper->escapeHtml("[{$inherent_score}] {$inherent_level}") . "<span class=\"risk-color\" style=\"background-color:" . $escaper->escapeHtml($color) . "\"></span></div></div>";
                        $filter_data[$column] = "[{$inherent_score}] {$inherent_level}";
                        break;
                    case "current_risk":
                        $ssot_scores = risk_calculation_datatable_score_values($risk, $ssot_bulk ?? null);
                        $current_risk_value = $ssot_scores['current'];
                        $current_risk_color = get_risk_color_for_scoring($risk, 'current');
                        $current_risk_level = get_risk_level_name_for_scoring($risk, 'current');
                        $data_row[] = "<div class='" . $escaper->escapeHtml($current_risk_color) . "'><div class='risk-cell-holder' style='position:relative;'>" . $escaper->escapeHtml("[{$current_risk_value}] {$current_risk_level}") . "<span class=\"risk-color\" style=\"background-color:" . $escaper->escapeHtml($current_risk_color) . "\"></span></div></div>";
                        $filter_data[$column] = "[{$current_risk_value}] {$current_risk_level}";
                        break;
                    case "residual_risk_new":
                        $ssot_scores = $ssot_scores ?? risk_calculation_datatable_score_values($risk, $ssot_bulk ?? null);
                        $target_risk_value = $ssot_scores['target'];
                        $target_risk_color = get_risk_color_for_scoring($risk, 'residual');
                        $target_risk_level = get_risk_level_name_for_scoring($risk, 'residual');
                        $data_row[] = "<div class='" . $escaper->escapeHtml($target_risk_color) . "'><div class='risk-cell-holder' style='position:relative;'>" . $escaper->escapeHtml("[{$target_risk_value}] {$target_risk_level}") . "<span class=\"risk-color\" style=\"background-color:" . $escaper->escapeHtml($target_risk_color) . "\"></span></div></div>";
                        $filter_data[$column] = "[{$target_risk_value}] {$target_risk_level}";
                        break;
                    case "current_likelihood":
                        $val = isset($risk['current_likelihood']) ? (int)$risk['current_likelihood'] : 0;
                        $label = $val > 0 ? get_name_by_value('likelihood', $val) : '';
                        $text = ($val > 0 && $label !== '') ? "[{$val}] {$label}" : '';
                        $data_row[] = $escaper->escapeHtml($text);
                        $filter_data[$column] = $text;
                        break;
                    case "current_impact":
                        $val = isset($risk['current_impact']) ? (int)$risk['current_impact'] : 0;
                        $label = $val > 0 ? get_name_by_value('impact', $val) : '';
                        $text = ($val > 0 && $label !== '') ? "[{$val}] {$label}" : '';
                        $data_row[] = $escaper->escapeHtml($text);
                        $filter_data[$column] = $text;
                        break;
                    case "target_likelihood":
                        $val = isset($risk['target_likelihood']) ? (int)$risk['target_likelihood'] : 0;
                        $label = $val > 0 ? get_name_by_value('likelihood', $val) : '';
                        $text = ($val > 0 && $label !== '') ? "[{$val}] {$label}" : '';
                        $data_row[] = $escaper->escapeHtml($text);
                        $filter_data[$column] = $text;
                        break;
                    case "target_impact":
                        $val = isset($risk['target_impact']) ? (int)$risk['target_impact'] : 0;
                        $label = $val > 0 ? get_name_by_value('impact', $val) : '';
                        $text = ($val > 0 && $label !== '') ? "[{$val}] {$label}" : '';
                        $data_row[] = $escaper->escapeHtml($text);
                        $filter_data[$column] = $text;
                        break;
                    case "submission_date":
                        $data_row[] = $escaper->escapeHtml($submission_date);
                        $filter_data[$column] = $submission_date;
                        break;
                    case "mitigation_planned":
                        $data_row[] = "<div data-id=". $escaper->escapeHtml(convert_id($risk['id'])) ." class=\"text-center open-mitigation mitigation active-cell\" >".$mitigation_planned."</div>";
                        $filter_data[$column] = $mitigation_planned;
                        break;
                    case "management_review":
                        $data_row[] = "<div data-id=". $escaper->escapeHtml(convert_id($risk['id'])) ." class=\"text-center open-review management active-cell\">".$management_review."</div>";
                        $filter_data[$column] = $management_review;
                        break;
                    case "closure_date":
                        $filter_data[$column] = format_datetime($risk['closure_date'], "", "H:i");
                        $data_row[] = $escaper->escapeHtml($filter_data[$column]);
                        break;
                    case "regulation":
                        $filter_data[$column] = try_decrypt($risk["regulation"]);
                        $data_row[] = $escaper->escapeHtml($filter_data[$column]);
                        break;
                    case "scoring_method":
                        $filter_data[$column] = get_scoring_method_name($risk["scoring_method"]);
                        $data_row[] = $escaper->escapeHtml($filter_data[$column]);
                        break;
                    case "project":
                        $filter_data[$column] = try_decrypt($risk["project"]);
                        $data_row[] = $escaper->escapeHtml($filter_data[$column]);
                        break;
                    case 'comments':
                    case 'risk_assessment':
                    case 'additional_notes':
                    case 'current_solution':
                    case 'security_recommendations':
                    case 'security_requirements':
                        $filter_data[$column] = try_decrypt($risk[$column]);
                        $data_row[] = $escaper->purifyHtml($filter_data[$column]);
                        break;
                    case "affected_assets":
                        // Do a lookup for the list of affected assets
                        $affected_assets = '';
                        $assets_array = [];

                        // If the affected assets or affected asset groups is not empty
                        if ($risk['affected_assets']) {
                            foreach (explode(', ', $risk['affected_assets']) as $asset) {
                                $asset = try_decrypt($asset);
                                $affected_assets .= "<span class='asset'>" . $escaper->escapeHtml($asset) . "</span>";
                                $assets_array []= $asset;
                            }
                        }

                        if ($risk['affected_asset_groups']) {
                            foreach (explode(', ', $risk['affected_asset_groups']) as $group) {
                                $affected_assets .= "<span class='group'>" . $escaper->escapeHtml($group) . "</span>";
                                $assets_array []= $group;
                            }
                        }

                        $data_row[] = $affected_assets ? "<div class='affected-asset-cell'>{$affected_assets}</div>" : '';
                        $filter_data[$column] = !empty($assets_array) ? implode(' ', $assets_array) : '';
                        break;
                    case "mitigation_cost":
                        $mitigation_min_cost = $risk['mitigation_min_cost'];
                        $mitigation_max_cost = $risk['mitigation_max_cost'];
                        // If the mitigation costs are empty
                        if (empty($mitigation_min_cost) && empty($mitigation_max_cost))
                        {
                                // Return no value
                                $mitigation_cost = "";
                        }
                        else 
                        {
                            $mitigation_cost = "$" . $mitigation_min_cost . " to $" . $mitigation_max_cost;
                            if (!empty($risk['valuation_level_name']))
                                $mitigation_cost .= " ({$risk['valuation_level_name']})";
                        }
                        $data_row[] = $escaper->escapeHtml($mitigation_cost);
                        $filter_data[$column] = $mitigation_cost;
                        break;
                    case "mitigation_accepted":
                        $mitigation_accepted = $risk['mitigation_accepted'] ? $lang['Yes'] : $lang['No'];
                        $data_row[] = $escaper->escapeHtml($mitigation_accepted);
                        $filter_data[$column] = $mitigation_accepted;
                        break;
                    case "mitigation_date":
                        $filter_data[$column] = format_datetime($risk['mitigation_date'], "", "H:i");
                        $data_row[] = $escaper->escapeHtml($filter_data[$column]);
                        break;
                    case "review_date":
                        $filter_data[$column] = format_datetime($risk['review_date'], "", "H:i");
                        $data_row[] = $escaper->escapeHtml($filter_data[$column]);
                        break;
                    case "planning_date":
                        $filter_data[$column] = format_datetime($risk['planning_date'], "", "");
                        $data_row[] = $escaper->escapeHtml($filter_data[$column]);
                        break;
                    case "next_review_date":
                        $data_row[] = $escaper->escapeHtml($next_review);
                        $filter_data[$column] = $next_review;
                        break;
                    case "risk_tags":
                        $tags = "";
                        $filter_data[$column] = '';
                        if ($risk['risk_tags']) {
                            $filter_data[$column] = str_getcsv($risk['risk_tags']);
                            foreach($filter_data[$column] as $tag) {
                                $tags .= "<button class=\"btn btn-secondary btn-sm\" style=\"pointer-events: none;margin: 1px;padding: 4px 12px;\" role=\"button\" aria-disabled=\"true\">" . $escaper->escapeHtml($tag) . "</button>";
                            }
                        }
                        $data_row[] = $tags;
                        break;
                    case "risk_mapping":
                        if (!empty($risk['risk_mapping'])) {
                            $filter_data[$column] = (string)$risk['risk_mapping'];
                            $data_row[] = $escaper->escapeHtml($filter_data[$column]);
                        } elseif (!empty($risk['risk_catalog_mapping'])) {
                            $filter_data[$column] = get_names_by_multi_values("risk_catalog", $risk['risk_catalog_mapping'], false, ", ", true);
                            $data_row[] = $escaper->escapeHtml($filter_data[$column]);
                        } else {
                            $data_row[] = '';
                            $filter_data[$column] = '';
                        }
                        break;
                    case "threat_mapping":
                        if (!empty($risk['threat_mapping'])) {
                            $filter_data[$column] = (string)$risk['threat_mapping'];
                            $data_row[] = $escaper->escapeHtml($filter_data[$column]);
                        } elseif (!empty($risk['threat_catalog_mapping'])) {
                            $filter_data[$column] = get_names_by_multi_values("threat_catalog", $risk['threat_catalog_mapping'], false, ", ", true);
                            $data_row[] = $escaper->escapeHtml($filter_data[$column]);
                        } else {
                            $data_row[] = '';
                            $filter_data[$column] = '';
                        }
                        break;
                }
            }

            // Safety: ensure row length matches DataTables-requested columns length
            $expected_cols = (isset($_POST["columns"]) && is_array($_POST["columns"]) && count($_POST["columns"]) > 0) ? count($_POST["columns"]) : count($render_columns);
            $actual_cols = count($data_row);
            if ($actual_cols < $expected_cols) {
                $data_row = array_pad($data_row, $expected_cols, "");
            } elseif ($actual_cols > $expected_cols) {
                $data_row = array_slice($data_row, 0, $expected_cols);
            }
            $risk["data_row"] = $data_row;
            $risk["filter_data"] = $filter_data;
            $risks_data[] = $risk;
        }

        if(($pos = stripos($orderColumnName, "custom_field_")) !== false){
            // Sorting by the custom field review text as the normal 'management_review' field contains html
            usort($risks_data, function($a, $b) use ($orderDir, $orderColumnName){
                // For identical custom fields we're sorting on the id, so the results' order is not changing
                if ($a[$orderColumnName] === $b[$orderColumnName]) {
                    return (int)$a['id'] - (int)$b['id'];
                }
                if($orderDir == "asc") {
                    return strcmp($a[$orderColumnName], $b[$orderColumnName]);
                } else {
                    return strcmp($b[$orderColumnName], $a[$orderColumnName]);
                }
            });
        }

        $data = array();
        foreach ($risks_data as $key=>$risk)
        {
            $filter_data = $risk["filter_data"];
            // column filter 
            $success = true;
            foreach($column_filters as $column_name => $val){
                switch ($column_name) {
                    default :
                        if(stripos($filter_data[$column_name], $val) === false){
                            $success = false;
                        }
                        break;
                    case "risk_tags":
                        if ($filter_data['risk_tags']) {
                            $tag_match = false;
                            foreach ($filter_data['risk_tags'] as $tag) {
                                $tag_match |= stripos($tag, $val) !== false;
                                if ($tag_match) {
                                    break;
                                }
                            }
                            if (!$tag_match) {
                                $success = false;
                            }
                        } else {
                            $success = false;
                        }
                        break;
                }
            }
            if($success == true) $data[] = $risk["data_row"];
        }
        $risks_by_page = [];

        if($length == -1)
        {
            $risks_by_page = $data;
        }
        else
        {
            for($i=$start; $i<count($data) && $i<$start + $length; $i++){
                $risks_by_page[] = $data[$i];
            }
        }
        $recordsTotal = count($data);
        $result = array(
            'draw' => $draw,
            'data' => $risks_by_page,
            'recordsTotal' => $recordsTotal,
            'recordsFiltered' => $recordsTotal,
        );
        echo json_encode($result);
        exit;
}

/**************************************************************
 * FUNCTION: RETURN JSON DATA FOR MANAGEMENT REVIEW DATATABLE *
 **************************************************************/
function getManagementReviewsDatatableResponse()
{

    global $lang;
    global $escaper;

    // If the user has risk management permissions
    api_rbac_require('riskmanagement', $escaper->escapeHtml($lang['NoPermissionForRiskManagement']));
        $user = get_user_by_id($_SESSION['uid']);
        $settings = json_decode($user["custom_perform_reviews_display_settings"] ?? '', true);
        $risk_colums_setting = isset($settings["risk_colums"])?$settings["risk_colums"]:[];
        $mitigation_colums_setting = isset($settings["mitigation_colums"])?$settings["mitigation_colums"]:[];
        $review_colums_setting = isset($settings["review_colums"])?$settings["review_colums"]:[];
        $columns_setting = array_merge($risk_colums_setting, $mitigation_colums_setting, $review_colums_setting);
        $columns = [];

        foreach($columns_setting as $column) {
            if(stripos($column[0], "custom_field_") !== false) {
                if(customization_extra() && $column[1] == 1) $columns[] = $column[0];
            } else if($column[1] == 1) {
                $columns[] = $column[0];
            }
        }
        if(!count($columns)){
            $columns = array("id","risk_status","subject","calculated_risk","current_risk","residual_risk_new","submission_date","mitigation_planned","management_review");
        }

        // Render columns in the exact order DataTables requested to avoid column/value shifting
        $render_columns = $columns;
        if (isset($_POST["columns"]) && is_array($_POST["columns"]) && count($_POST["columns"]) > 0) {
            $requested_columns = [];
            foreach ($_POST["columns"] as $req_col) {
                if (isset($req_col["name"]) && $req_col["name"] !== null && $req_col["name"] !== "") {
                    $requested_columns[] = $req_col["name"];
                }
            }
            if (count($requested_columns) === count($_POST["columns"])) {
                $render_columns = $requested_columns;
            }
        }

        $draw = $escaper->escapeHtml($_POST['draw']);

        $start  = $_POST['start'] ? (int)$_POST['start'] : 0;
        $length = $_POST['length'] ? (int)$_POST['length'] : 10;
        $orderColumn = isset($_POST['order'][0]['column']) ? $_POST['order'][0]['column'] : "";
        $orderColumnName = isset($_POST['columns'][$orderColumn]['name']) ? $_POST['columns'][$orderColumn]['name'] : null;
        $orderDir = !empty($_POST['order'][0]['dir']) && strtolower($_POST['order'][0]['dir']) === 'asc'? 'asc' : 'desc';

        $column_filters = [];
        for ( $i=0 ; $i<count($_POST['columns']) ; $i++ ) {
            if ( isset($_POST['columns'][$i]) && $_POST['columns'][$i]['searchable'] == "true" && $_POST['columns'][$i]['search']['value'] != '' ) {
                $column_filters[$_POST['columns'][$i]['name']] = $_POST['columns'][$i]['search']['value'];
            }
        }

        // Get risks requiring mitigations
        $risks = get_risks(2, $orderColumnName, $orderDir);

        $encryption_columns = array("regulation", "project", "risk_assessment", "additional_notes", "current_solution", "security_recommendations", "security_requirements", "comments");

        if(encryption_extra()&&in_array($orderColumnName, $encryption_columns)){
            $decrypted_risks = array();
            foreach($risks as $risk)
            {
                $risk['encryption_order'] = try_decrypt($risk[$orderColumnName]);
                $decrypted_risks[] = $risk;
            }
            $risks = $decrypted_risks;
            usort($risks, function($a, $b) use ($orderDir) {
                if($orderDir == "asc") 
                    return strcasecmp($a['encryption_order'], $b['encryption_order']);
                else 
                    return strcasecmp($b['encryption_order'], $a['encryption_order']);
            });
        }

        $risk_levels = get_risk_levels();
        $review_levels = get_review_levels();

        // If we're ordering by the 'management_review' column
        if ($orderColumnName === 'management_review') {
            // Calculate the 'management_review' values
            foreach($risks as &$risk) {
                $risk_level = get_risk_level_name_for_scoring($risk, 'inherent');
                $residual_risk_level = get_risk_level_name_for_scoring($risk, 'residual');

                // If next_review_date_uses setting is Residual Risk.
                if(get_setting('next_review_date_uses') == "ResidualRisk")
                {
                    $next_review = next_review($residual_risk_level, $risk['id'], $risk['next_review'], false, $review_levels);
                }
                // If next_review_date_uses setting is Inherent Risk.
                else
                {
                    $next_review = next_review($risk_level, $risk['id'], $risk['next_review'], false, $review_levels);
                }

                $risk['management_review'] = management_review($risk['id'], $risk['mgmt_review'], $next_review);
                $risk['management_review_text'] = management_review_text_only($risk['mgmt_review'], $next_review);
            }
            unset($risk);

            // Sorting by the management review text as the normal 'management_review' field contains html
            usort($risks, function($a, $b) use ($orderDir){
                // For identical management reviews we're sorting on the id, so the results' order is not changing
                if ($a['management_review_text'] === $b['management_review_text']) {
                    return (int)$a['id'] - (int)$b['id'];
                }
                if($orderDir == "asc") {
                    return strcmp($a['management_review_text'], $b['management_review_text']);
                } else {
                    return strcmp($b['management_review_text'], $a['management_review_text']);
                }
            });
        }

        // If we're ordering by the 'Next Review Date' column
        if ($orderColumnName === 'next_review_date') {
            // Calculate the 'management_review' values
            foreach($risks as &$risk) {
                $risk_level = get_risk_level_name_for_scoring($risk, 'inherent');
                $residual_risk_level = get_risk_level_name_for_scoring($risk, 'residual');

                // If next_review_date_uses setting is Residual Risk.
                if(get_setting('next_review_date_uses') == "ResidualRisk")
                {
                    $next_review = next_review($residual_risk_level, $risk['id'], $risk['next_review'], false, $review_levels);
                }
                // If next_review_date_uses setting is Inherent Risk.
                else
                {
                    $next_review = next_review($risk_level, $risk['id'], $risk['next_review'], false, $review_levels);
                }

                $risk['next_review_text'] = $next_review;
            }

            // Sorting by the management review text as the normal 'management_review' field contains html
            usort($risks, function($a, $b) use ($orderDir){
                // For identical management reviews we're sorting on the id, so the results' order is not changing
                if ($a['next_review_text'] === $b['next_review_text']) {
                    return (int)$a['id'] - (int)$b['id'];
                }
                if($orderDir == "asc") {
                    return strcmp($a['next_review_text'], $b['next_review_text']);
                } else {
                    return strcmp($b['next_review_text'], $a['next_review_text']);
                }
            });
        }

       
        $review_levels = get_review_levels();

        if (!function_exists('risk_calculation_prefetch_ssot_bulk')) {
            require_once realpath(__DIR__ . '/risk_calculation.php');
        }
        $ssot_bulk = risk_calculation_prefetch_ssot_bulk($risks);

        $risks_data = [];
        foreach ($risks as $key=>$risk)
        {
            $color = get_risk_color_for_scoring($risk, 'inherent', $ssot_bulk);

            $risk_level = get_risk_level_name_for_scoring($risk, 'inherent', $ssot_bulk);
            $residual_risk_level = get_risk_level_name_for_scoring($risk, 'residual', $ssot_bulk);

            // If next_review_date_uses setting is Residual Risk.
            if(get_setting('next_review_date_uses') == "ResidualRisk")
            {
                $next_review = next_review($residual_risk_level, $risk['id'], $risk['next_review'], false, $review_levels);
            }
            // If next_review_date_uses setting is Inherent Risk.
            else
            {
                $next_review = next_review($risk_level, $risk['id'], $risk['next_review'], false, $review_levels);
            }
            $submission_date = date(get_default_datetime_format("g:i A T"), strtotime($risk['submission_date']));
            $mitigation_planned = planned_mitigation(convert_id($risk['id']), $risk['mitigation_id'], "PerformManagementReviews");
            $management_review = management_review(convert_id($risk['id']), $risk['mgmt_review'], $next_review, true, "PerformManagementReviews");
            $data_row = [];
            // Storing the data in a different format for filtering
            // no html - so filtering on 'div' won't return items with <div> in it
            // unencrypted - so don't have to unencrypt again for filtering
            // unescaped - so you can find the correct items searching for '&'
            $filter_data = [];
            foreach($render_columns as $column){
                switch ($column) {
                    default :
                        if(($pos = stripos($column, "custom_field_")) !== false){
                            if(customization_extra()){
                                $field_id = str_replace("custom_field_", "", $column);
                                $custom_values = getCustomFieldValuesByRiskId(convert_id($risk['id']));
                                $text = "";
                                // Get value of custom filed
                                foreach($custom_values as $custom_value)
                                {
                                    // Check if this custom value is for the active field
                                    if($custom_value['field_id'] == $field_id) {
                                        $text = get_custom_field_name_by_value($field_id, $custom_value['field_type'], $custom_value['encryption'], $custom_value['value']);
                                        break;
                                    }
                                }
                                $data_row[] = $text;
                                $risk[$column] = strip_tags($text);
                                $filter_data[$column] = $risk[$column];
                            }
                        } else {
                            $data_row[] = $escaper->escapeHtml($risk[$column]);
                            $filter_data[$column] = $risk[$column];
                        }
                        break;
                    case "id":
                        $id = convert_id($risk['id']);
                        $data_row[] = render_risk_link($id, $risk, '&active=PerformManagementReviews#review');
                        $filter_data[$column] = isset($risk['risk_code']) && $risk['risk_code'] ? $risk['risk_code'] : $id;
                        break;
                    case "risk_status":
                        $data_row[] = $escaper->escapeHtml($risk['status']);
                        $filter_data[$column] = $risk['status'];
                        break;
                    case "calculated_risk":
                        $data_row[] = "<div class='" . $escaper->escapeHtml($color) . "'><div class='risk-cell-holder' style='position:relative;'>" . $escaper->escapeHtml($risk['calculated_risk']) . "<span class='risk-color' style='background-color:" . $escaper->escapeHtml($color) . "'></span></div></div>";
                        $filter_data[$column] = $risk['calculated_risk'];
                        break;
                    case "submission_date":
                        $data_row[] = $escaper->escapeHtml($submission_date);
                        $filter_data[$column] = $submission_date;
                        break;
                    case "mitigation_planned":
                        $data_row[] = "<div data-id=" . $escaper->escapeHtml(convert_id($risk['id'])) . " class='text-center open-mitigation mitigation active-cell' >" . $mitigation_planned . "</div>";
                        $filter_data[$column] = $mitigation_planned;
                        break;
                    case "management_review":
                        $data_row[] = "<div data-id=" . $escaper->escapeHtml(convert_id($risk['id'])) . " class='text-center open-review management active-cell'>" . $management_review . "</div>";
                        $filter_data[$column] = $management_review;
                        break;
                    case "closure_date":
                        $filter_data[$column] = format_datetime($risk['closure_date'], "", "H:i");
                        $data_row[] = $escaper->escapeHtml($filter_data[$column]);
                        break;
                    case "regulation":
                        $filter_data[$column] = try_decrypt($risk["regulation"]);
                        $data_row[] = $escaper->escapeHtml($filter_data[$column]);
                        break;
                    case "scoring_method":
                        $filter_data[$column] = get_scoring_method_name($risk["scoring_method"]);
                        $data_row[] = $escaper->escapeHtml($filter_data[$column]);
                        break;
                    case "project":
                        $filter_data[$column] = try_decrypt($risk["project"]);
                        $data_row[] = $escaper->escapeHtml($filter_data[$column]);
                        break;
                    case 'comments':
                    case 'risk_assessment':
                    case 'additional_notes':
                    case 'current_solution':
                    case 'security_recommendations':
                    case 'security_requirements':
                        $filter_data[$column] = try_decrypt($risk[$column]);
                        $data_row[] = $escaper->purifyHtml($filter_data[$column]);
                        break;
                    case "affected_assets":
                        // Do a lookup for the list of affected assets
                        $affected_assets = '';
                        $assets_array = [];

                        // If the affected assets or affected asset groups is not empty
                        if ($risk['affected_assets']) {
                            foreach (explode(', ', $risk['affected_assets']) as $asset) {
                                $asset = try_decrypt($asset);
                                $affected_assets .= "<span class='asset'>" . $escaper->escapeHtml($asset) . "</span>";
                                $assets_array []= $asset;
                            }
                        }

                        if ($risk['affected_asset_groups']) {
                            foreach (explode(', ', $risk['affected_asset_groups']) as $group) {
                                $affected_assets .= "<span class='group'>" . $escaper->escapeHtml($group) . "</span>";
                                $assets_array []= $group;
                            }
                        }

                        $data_row[] = $affected_assets ? "<div class='affected-asset-cell'>{$affected_assets}</div>" : '';
                        $filter_data[$column] = !empty($assets_array) ? implode(' ', $assets_array) : '';
                        break;
                    case "mitigation_cost":
                        $mitigation_min_cost = $risk['mitigation_min_cost'];
                        $mitigation_max_cost = $risk['mitigation_max_cost'];
                        // If the mitigation costs are empty
                        if (empty($mitigation_min_cost) && empty($mitigation_max_cost))
                        {
                            // Return no value
                            $mitigation_cost = "";
                        }
                        else
                        {
                            $mitigation_cost = "$" . $mitigation_min_cost . " to $" . $mitigation_max_cost;
                            if (!empty($risk['valuation_level_name']))
                                $mitigation_cost .= " ({$risk['valuation_level_name']})";
                        }
                        $data_row[] = $escaper->escapeHtml($mitigation_cost);
                        $filter_data[$column] = $mitigation_cost;
                        break;
                    case "mitigation_accepted":
                        $mitigation_accepted = $risk['mitigation_accepted'] ? $lang['Yes'] : $lang['No'];
                        $data_row[] = $escaper->escapeHtml($mitigation_accepted);
                        $filter_data[$column] = $mitigation_accepted;
                        break;
                    case "mitigation_date":
                        $filter_data[$column] = format_datetime($risk['mitigation_date'], "", "H:i");
                        $data_row[] = $escaper->escapeHtml($filter_data[$column]);
                        break;
                    case "review_date":
                        $filter_data[$column] = format_datetime($risk['review_date'], "", "H:i");
                        $data_row[] = $escaper->escapeHtml($filter_data[$column]);
                        break;
                    case "planning_date":
                        $filter_data[$column] = format_datetime($risk['planning_date'], "", "");
                        $data_row[] = $escaper->escapeHtml($filter_data[$column]);
                        break;
                    case "next_review_date":
                        $data_row[] = $escaper->escapeHtml($next_review);
                        $filter_data[$column] = $next_review;
                        break;
                    case "risk_tags":
                        $tags = "";
                        $filter_data[$column] = '';
                        if ($risk['risk_tags']) {
                            $filter_data[$column] = str_getcsv($risk['risk_tags'], '|');
                            foreach($filter_data[$column] as $tag) {
                                $tags .= "<button class='btn btn-secondary btn-sm' style='pointer-events: none;margin: 1px;padding: 4px 12px;' role='button' aria-disabled='true'>" . $escaper->escapeHtml($tag) . "</button>";
                            }
                        }
                        $data_row[] = $tags;
                        break;
                    case "risk_mapping":
                        if (!empty($risk['risk_catalog_mapping'])) {
                            $filter_data[$column] = get_names_by_multi_values("risk_catalog", $risk['risk_catalog_mapping'], false, ", ", true);
                            $data_row[] = $escaper->escapeHtml($filter_data[$column]);
                        } else {
                            $data_row[] = '';
                            $filter_data[$column] = '';
                        }
                        break;
                    case "threat_mapping":
                        if (!empty($risk['threat_catalog_mapping'])) {
                            $filter_data[$column] = get_names_by_multi_values("threat_catalog", $risk['threat_catalog_mapping'], false, ", ", true);
                            $data_row[] = $escaper->escapeHtml($filter_data[$column]);
                        } else {
                            $data_row[] = '';
                            $filter_data[$column] = '';
                        }
                        break;
                }
            }
            $risk["data_row"] = $data_row;
            $risk["filter_data"] = $filter_data;
            $risks_data[] = $risk;
        }

        if(($pos = stripos($orderColumnName, "custom_field_")) !== false){
            // Sorting by the custom field review text as the normal 'management_review' field contains html
            usort($risks_data, function($a, $b) use ($orderDir, $orderColumnName){
                // For identical custom fields we're sorting on the id, so the results' order is not changing
                if ($a[$orderColumnName] === $b[$orderColumnName]) {
                    return (int)$a['id'] - (int)$b['id'];
                }
                if($orderDir == "asc") {
                    return strcmp($a[$orderColumnName], $b[$orderColumnName]);
                } else {
                    return strcmp($b[$orderColumnName], $a[$orderColumnName]);
                }
            });
        }

        $data = array();
        foreach ($risks_data as $key=>$risk) {
            // column filter
            $filter_data = $risk["filter_data"];
            $success = true;
            foreach($column_filters as $column_name => $val){
                switch ($column_name) {
                    default :
                        if(stripos($filter_data[$column_name], $val) === false){
                            $success = false;
                        }
                        break;
                    case "risk_tags":
                        if ($filter_data['risk_tags']) {
                            $tag_match = false;
                            foreach ($filter_data['risk_tags'] as $tag) {
                                $tag_match |= stripos($tag, $val) !== false;
                                if ($tag_match) {
                                    break;
                                }
                            }
                            if (!$tag_match) {
                                $success = false;
                            }
                        } else {
                            $success = false;
                        }
                        break;
                }
            }
            if($success == true) $data[] = $risk["data_row"];
        }
        $risks_by_page = [];
        
        if($length == -1)
        {
            $risks_by_page = $data;
        }
        else
        {
            for($i=$start; $i<count($data) && $i<$start + $length; $i++){
                $risks_by_page[] = $data[$i];
            }
        }
        $recordsTotal = count($data);
        $result = array(
            'draw' => $draw,
            'data' => $risks_by_page,
            'recordsTotal' => $recordsTotal,
            'recordsFiltered' => $recordsTotal,
        );
        echo json_encode($result);
        exit;
}

function saveCustomMyManagementReviewDisplaySettingsAPI(){
    global $escaper, $lang;
    api_guard_permission('riskmanagement');
    if(isset($_POST["risk_colums"]) && isset($_POST["mitigation_colums"]) && isset($_POST["review_colums"])){
        $data = array(
            "risk_colums" => $_POST["risk_colums"],
            "mitigation_colums" => $_POST["mitigation_colums"],
            "review_colums" => $_POST["review_colums"],
        );
        save_custom_risk_display_settings("custom_my_management_review_display_settings", $data);
        set_alert(true, "good", $lang["SavedSuccess"]);
        json_response(200, get_alert(true), null);
    } else {
        set_alert(true, "bad", $lang["NoDataAvailable"]);
        json_response(400, get_alert(true), NULL);
    }
    return;
}

// Custom function to get risks requiring reviews for specific user
function get_my_risks_for_review($user_id, $order_field=false, $order_dir=false) {
    
    // Open the database connection
    $db = db_open();

    if (!function_exists('get_risk_scope_filter')) {
        require_once realpath(__DIR__ . '/permissions.php');
    }
    $user_id = (int)$user_id;
    $my_review_rbac = ' AND (' . str_replace('risks.', 'b.', get_risk_scope_filter($user_id)) . ') ';
    
    // If sort_field is defined, set sort query
    if($order_field) {
        $order_dir = $order_dir=="asc" ? "asc" : "desc";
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
            a.current_risk,
            a.target_risk AS residual_risk_new,
            a.current_likelihood,
            a.current_impact,
            a.target_likelihood,
            a.target_impact,
            a.scoring_method,
            a.CLASSIC_likelihood,
            a.CLASSIC_impact,
            b.*, c.next_review,
            CASE
                WHEN a.current_risk IS NOT NULL AND a.current_risk > 0 THEN a.current_risk
                WHEN a.target_risk IS NOT NULL AND a.target_risk > 0 THEN a.target_risk
                ELSE a.calculated_risk
            END AS residual_risk,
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
            b.status != 'Closed' AND b.owner = :user_id" . $my_review_rbac . "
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

/**************************************************************
 * FUNCTION: RETURN JSON DATA FOR MY MANAGEMENT REVIEW DATATABLE *
 **************************************************************/
function getMyManagementReviewsDatatableResponse()
{

    global $lang;
    global $escaper;

    if (!api_rbac_can_access_my_risk_views()) {
        api_rbac_forbidden($escaper->escapeHtml($lang['NoPermissionForRiskManagement']));
    }

        $current_user_id = api_rbac_user_id();
        if ($current_user_id <= 0) {
            api_rbac_forbidden('Authentication required');
        }

        $user = get_user_by_id($current_user_id);
        $settings = json_decode($user["custom_my_management_review_display_settings"] ?? "", true);
        $risk_colums_setting = isset($settings["risk_colums"])?$settings["risk_colums"]:[];
        $mitigation_colums_setting = isset($settings["mitigation_colums"])?$settings["mitigation_colums"]:[];
        $review_colums_setting = isset($settings["review_colums"])?$settings["review_colums"]:[];
        $columns_setting = array_merge($risk_colums_setting, $mitigation_colums_setting, $review_colums_setting);
        $columns = [];

        foreach($columns_setting as $column) {
            if(stripos($column[0], "custom_field_") !== false) {
                if(customization_extra() && $column[1] == 1) $columns[] = $column[0];
            } else if($column[1] == 1) {
                $columns[] = $column[0];
            }
        }
        if(!count($columns)){
            $columns = array("id","risk_status","subject","calculated_risk","current_risk","residual_risk_new","submission_date","mitigation_planned","management_review");
        }

        // Render columns in the exact order DataTables requested to avoid column/value shifting
        $render_columns = $columns;
        if (isset($_POST["columns"]) && is_array($_POST["columns"]) && count($_POST["columns"]) > 0) {
            $requested_columns = [];
            foreach ($_POST["columns"] as $req_col) {
                if (isset($req_col["name"]) && $req_col["name"] !== null && $req_col["name"] !== "") {
                    $requested_columns[] = $req_col["name"];
                }
            }
            if (count($requested_columns) === count($_POST["columns"])) {
                $render_columns = $requested_columns;
            }
        }

        $draw = $escaper->escapeHtml($_POST["draw"]);

        $start  = $_POST["start"] ? (int)$_POST["start"] : 0;
        $length = $_POST["length"] ? (int)$_POST["length"] : 10;
        $orderColumn = isset($_POST["order"][0]["column"]) ? $_POST["order"][0]["column"] : "";
        $orderColumnName = isset($_POST["columns"][$orderColumn]["name"]) ? $_POST["columns"][$orderColumn]["name"] : null;
        $orderDir = !empty($_POST["order"][0]["dir"]) && strtolower($_POST["order"][0]["dir"]) === "asc"? "asc" : "desc";

        $column_filters = [];
        for ( $i=0 ; $i<count($_POST["columns"]) ; $i++ ) {
            if ( isset($_POST["columns"][$i]) && $_POST["columns"][$i]["searchable"] == "true" && $_POST["columns"][$i]["search"]["value"] != "" ) {
                $column_filters[$_POST["columns"][$i]["name"]] = $_POST["columns"][$i]["search"]["value"];
            }
        }

        // Get risks requiring reviews for current user only
        $risks = get_my_risks_for_review($current_user_id, $orderColumnName, $orderDir);

        $encryption_columns = array("regulation", "project", "risk_assessment", "additional_notes", "current_solution", "security_recommendations", "security_requirements", "comments");

        if(encryption_extra()&&in_array($orderColumnName, $encryption_columns)){
            $decrypted_risks = array();
            foreach($risks as $risk)
            {
                $risk["encryption_order"] = try_decrypt($risk[$orderColumnName]);
                $decrypted_risks[] = $risk;
            }
            $risks = $decrypted_risks;
            usort($risks, function($a, $b) use ($orderDir) {
                if($orderDir == "asc") 
                    return strcasecmp($a["encryption_order"], $b["encryption_order"]);
                else 
                    return strcasecmp($b["encryption_order"], $a["encryption_order"]);
            });
        }

        $risk_levels = get_risk_levels();
        $review_levels = get_review_levels();

        // If we are ordering by the "management_review" column
        if ($orderColumnName === "management_review") {
            // Calculate the "management_review" values
            foreach($risks as &$risk) {
                $risk_level = get_risk_level_name_for_scoring($risk, 'inherent');
                $residual_risk_level = get_risk_level_name_for_scoring($risk, 'residual');

                // If next_review_date_uses setting is Residual Risk.
                if(get_setting("next_review_date_uses") == "ResidualRisk")
                {
                    $next_review = next_review($residual_risk_level, $risk["id"], $risk["next_review"], false, $review_levels);
                }
                // If next_review_date_uses setting is Inherent Risk.
                else
                {
                    $next_review = next_review($risk_level, $risk["id"], $risk["next_review"], false, $review_levels);
                }

                $risk["management_review"] = management_review($risk["id"], $risk["mgmt_review"], $next_review);
                $risk["management_review_text"] = management_review_text_only($risk["mgmt_review"], $next_review);
            }
            unset($risk);

            // Sorting by the management review text as the normal "management_review" field contains html
            usort($risks, function($a, $b) use ($orderDir){
                // For identical management reviews we are sorting on the id, so the results order is not changing
                if ($a["management_review_text"] === $b["management_review_text"]) {
                    return (int)$a["id"] - (int)$b["id"];
                }
                if($orderDir == "asc") {
                    return strcmp($a["management_review_text"], $b["management_review_text"]);
                } else {
                    return strcmp($b["management_review_text"], $a["management_review_text"]);
                }
            });
        }

        // If we are ordering by the "Next Review Date" column
        if ($orderColumnName === "next_review_date") {
            // Calculate the "management_review" values
            foreach($risks as &$risk) {
                $risk_level = get_risk_level_name_for_scoring($risk, 'inherent');
                $residual_risk_level = get_risk_level_name_for_scoring($risk, 'residual');

                // If next_review_date_uses setting is Residual Risk.
                if(get_setting("next_review_date_uses") == "ResidualRisk")
                {
                    $next_review = next_review($residual_risk_level, $risk["id"], $risk["next_review"], false, $review_levels);
                }
                // If next_review_date_uses setting is Inherent Risk.
                else
                {
                    $next_review = next_review($risk_level, $risk["id"], $risk["next_review"], false, $review_levels);
                }

                $risk["next_review_text"] = $next_review;
            }

            // Sorting by the management review text as the normal "management_review" field contains html
            usort($risks, function($a, $b) use ($orderDir){
                // For identical management reviews we are sorting on the id, so the results order is not changing
                if ($a["next_review_text"] === $b["next_review_text"]) {
                    return (int)$a["id"] - (int)$b["id"];
                }
                if($orderDir == "asc") {
                    return strcmp($a["next_review_text"], $b["next_review_text"]);
                } else {
                    return strcmp($b["next_review_text"], $a["next_review_text"]);
                }
            });
        }

       
        $review_levels = get_review_levels();

        if (!function_exists('risk_calculation_prefetch_ssot_bulk')) {
            require_once realpath(__DIR__ . '/risk_calculation.php');
        }
        $ssot_bulk = risk_calculation_prefetch_ssot_bulk($risks);

        $risks_data = [];
        foreach ($risks as $key=>$risk)
        {
            $color = get_risk_color_for_scoring($risk, 'inherent', $ssot_bulk);

            $risk_level = get_risk_level_name_for_scoring($risk, 'inherent', $ssot_bulk);
            $residual_risk_level = get_risk_level_name_for_scoring($risk, 'residual', $ssot_bulk);

            // If next_review_date_uses setting is Residual Risk.
            if(get_setting("next_review_date_uses") == "ResidualRisk")
            {
                $next_review = next_review($residual_risk_level, $risk["id"], $risk["next_review"], false, $review_levels);
            }
            // If next_review_date_uses setting is Inherent Risk.
            else
            {
                $next_review = next_review($risk_level, $risk["id"], $risk["next_review"], false, $review_levels);
            }
            $submission_date = date(get_default_datetime_format("g:i A T"), strtotime($risk["submission_date"]));
            $mitigation_planned = planned_mitigation(convert_id($risk["id"]), $risk["mitigation_id"], "PerformManagementReviews");
            $management_review = management_review(convert_id($risk["id"]), $risk["mgmt_review"], $next_review, true, "PerformManagementReviews");
            $data_row = [];
            // Storing the data in a different format for filtering
            // no html - so filtering on "div" won"t return items with <div> in it
            // unencrypted - so don"t have to unencrypt again for filtering
            // unescaped - so you can find the correct items searching for "&"
            $filter_data = [];
            $scoring = resolve_risk_datatable_scoring_row($risk, $ssot_bulk);
            foreach($render_columns as $column){
                switch ($column) {
                    default :
                        if(($pos = stripos($column, "custom_field_")) !== false){
                            if(customization_extra()){
                                $field_id = str_replace("custom_field_", "", $column);
                                $custom_values = getCustomFieldValuesByRiskId(convert_id($risk["id"]));
                                $text = "";
                                // Get value of custom filed
                                foreach($custom_values as $custom_value)
                                {
                                    // Check if this custom value is for the active field
                                    if($custom_value["field_id"] == $field_id) {
                                        $text = get_custom_field_name_by_value($field_id, $custom_value["field_type"], $custom_value["encryption"], $custom_value["value"]);
                                        break;
                                    }
                                }
                                $data_row[] = $text;
                                $risk[$column] = strip_tags($text);
                                $filter_data[$column] = $risk[$column];
                            }
                        } else {
                            $data_row[] = $escaper->escapeHtml($risk[$column]);
                            $filter_data[$column] = $risk[$column];
                        }
                        break;
                    case "id":
                        $id = convert_id($risk["id"]);
                        $data_row[] = render_risk_link($id, $risk, '&active=PerformManagementReviews#review');
                        $filter_data[$column] = isset($risk['risk_code']) && $risk['risk_code'] ? $risk['risk_code'] : $id;
                        break;
                    case "risk_status":
                        $data_row[] = $escaper->escapeHtml($risk["status"]);
                        $filter_data[$column] = $risk["status"];
                        break;
                    case "calculated_risk":
                        $data_row[] = render_risk_datatable_scoring_cell_html($risk, 'inherent', $scoring);
                        $filter_data[$column] = get_risk_datatable_scoring_filter_text($risk, 'inherent', $scoring);
                        break;
                    case "current_risk":
                        $data_row[] = render_risk_datatable_scoring_cell_html($risk, 'current', $scoring);
                        $filter_data[$column] = get_risk_datatable_scoring_filter_text($risk, 'current', $scoring);
                        break;
                    case "residual_risk_new":
                        $data_row[] = render_risk_datatable_scoring_cell_html($risk, 'target', $scoring);
                        $filter_data[$column] = get_risk_datatable_scoring_filter_text($risk, 'target', $scoring);
                        break;
                    case "current_likelihood":
                        $val = isset($risk['current_likelihood']) ? (int)$risk['current_likelihood'] : 0;
                        $label = $val > 0 ? get_name_by_value('likelihood', $val) : '';
                        $text = ($val > 0 && $label !== '') ? "[{$val}] {$label}" : '';
                        $data_row[] = $escaper->escapeHtml($text);
                        $filter_data[$column] = $text;
                        break;
                    case "current_impact":
                        $val = isset($risk['current_impact']) ? (int)$risk['current_impact'] : 0;
                        $label = $val > 0 ? get_name_by_value('impact', $val) : '';
                        $text = ($val > 0 && $label !== '') ? "[{$val}] {$label}" : '';
                        $data_row[] = $escaper->escapeHtml($text);
                        $filter_data[$column] = $text;
                        break;
                    case "target_likelihood":
                        $val = isset($risk['target_likelihood']) ? (int)$risk['target_likelihood'] : 0;
                        $label = $val > 0 ? get_name_by_value('likelihood', $val) : '';
                        $text = ($val > 0 && $label !== '') ? "[{$val}] {$label}" : '';
                        $data_row[] = $escaper->escapeHtml($text);
                        $filter_data[$column] = $text;
                        break;
                    case "target_impact":
                        $val = isset($risk['target_impact']) ? (int)$risk['target_impact'] : 0;
                        $label = $val > 0 ? get_name_by_value('impact', $val) : '';
                        $text = ($val > 0 && $label !== '') ? "[{$val}] {$label}" : '';
                        $data_row[] = $escaper->escapeHtml($text);
                        $filter_data[$column] = $text;
                        break;
                    case "submission_date":
                        $data_row[] = $escaper->escapeHtml($submission_date);
                        $filter_data[$column] = $submission_date;
                        break;
                    case "mitigation_planned":
                        $data_row[] = "<div data-id='" . $escaper->escapeHtml(convert_id($risk["id"])) . "' class='text-center open-mitigation mitigation active-cell' >" . $mitigation_planned . "</div>";
                        $filter_data[$column] = $mitigation_planned;
                        break;
                    case "management_review":
                        $data_row[] = "<div data-id='" . $escaper->escapeHtml(convert_id($risk["id"])) . "' class='text-center open-review management active-cell'>" . $management_review . "</div>";
                        $filter_data[$column] = $management_review;
                        break;
                }
            }

            // Safety: ensure row length matches DataTables-requested columns length to prevent "unknown parameter" warnings
            $expected_cols = (isset($_POST["columns"]) && is_array($_POST["columns"]) && count($_POST["columns"]) > 0) ? count($_POST["columns"]) : count($render_columns);
            $actual_cols = count($data_row);
            if ($actual_cols < $expected_cols) {
                $data_row = array_pad($data_row, $expected_cols, "");
            } elseif ($actual_cols > $expected_cols) {
                $data_row = array_slice($data_row, 0, $expected_cols);
            }
            $risk["data_row"] = $data_row;
            $risk["filter_data"] = $filter_data;
            $risks_data[] = $risk;
        }

        $data = [];
        foreach($risks_data as $risk){
            $filter_data = $risk["filter_data"];
            $success = true;
            foreach($column_filters as $column_name => $val) {
                if(stripos($filter_data[$column_name], $val) === false) {
                    $success = false;
                }
            }
            if($success == true) $data[] = $risk["data_row"];
        }
        $risks_by_page = [];
        
        if($length == -1)
        {
            $risks_by_page = $data;
        }
        else
        {
            for($i=$start; $i<count($data) && $i<$start + $length; $i++){
                $risks_by_page[] = $data[$i];
            }
        }
        $recordsTotal = count($data);
        $result = array(
            "draw" => $draw,
            "data" => $risks_by_page,
            "recordsTotal" => $recordsTotal,
            "recordsFiltered" => $recordsTotal,
        );
        echo json_encode($result);
        exit;
}

/*********************************************************
 * FUNCTION: RETURN JSON DATA FOR REVIEW RISKS DATATABLE *
 *********************************************************/
function getReviewRisksDatatableResponse()
{
    global $lang;
    global $escaper;

    // If the user has risk management permissions
    api_rbac_require('riskmanagement', $escaper->escapeHtml($lang["NoPermissionForRiskManagement"]));
        $user = get_user_by_id($_SESSION['uid']);
        $settings = json_decode($user["custom_reviewregularly_display_settings"] ?? '', true);
        $risk_colums_setting = isset($settings["risk_colums"])?$settings["risk_colums"]:[];
        $mitigation_colums_setting = isset($settings["mitigation_colums"])?$settings["mitigation_colums"]:[];
        $review_colums_setting = isset($settings["review_colums"])?$settings["review_colums"]:[];
        $columns_setting = array_merge($risk_colums_setting, $mitigation_colums_setting, $review_colums_setting);
        $columns = [];
        foreach($columns_setting as $column){
            if(stripos($column[0], "custom_field_") !== false){
                if(customization_extra() && $column[1] == 1) $columns[] = $column[0];
            } else if($column[1] == 1) $columns[] = $column[0];
        }
        if(!count($columns)){
            $columns = array("id","risk_status","subject","calculated_risk","current_risk","residual_risk_new","days_open","next_review_date");
        }

        // Render columns in the exact order DataTables requested to avoid column/value shifting
        $render_columns = $columns;
        if (isset($_POST["columns"]) && is_array($_POST["columns"]) && count($_POST["columns"]) > 0) {
            $requested_columns = [];
            foreach ($_POST["columns"] as $req_col) {
                if (isset($req_col["name"]) && $req_col["name"] !== null && $req_col["name"] !== "") {
                    $requested_columns[] = $req_col["name"];
                }
            }
            // Only use requested columns if it looks complete (same count as DataTables columns)
            if (count($requested_columns) === count($_POST["columns"])) {
                $render_columns = $requested_columns;
            }
        }

        $draw = $escaper->escapeHtml($_POST['draw']);

        $start  = $_POST['start'] ? (int)$_POST['start'] : 0;
        $length = $_POST['length'] ? (int)$_POST['length'] : 10;
        $orderColumn = isset($_POST['order'][0]['column']) ? $_POST['order'][0]['column'] : "";
        $orderColumnName = isset($_POST['columns'][$orderColumn]['name']) ? $_POST['columns'][$orderColumn]['name'] : null;
        $orderDir = !empty($_POST['order'][0]['dir']) && strtolower($_POST['order'][0]['dir']) === 'asc'? 'asc' : 'desc';

        $column_filters = [];
        for ( $i=0 ; $i<count($_POST['columns']) ; $i++ ) {
            if ( isset($_POST['columns'][$i]) && $_POST['columns'][$i]['searchable'] == "true" && $_POST['columns'][$i]['search']['value'] != '' ) {
                $column_filters[$_POST['columns'][$i]['name']] = $_POST['columns'][$i]['search']['value'];
            }
        }

        // Get the list of reviews
        $risks = get_risks(3, $orderColumnName, $orderDir);

        $encryption_columns = array("regulation", "project", "risk_assessment", "additional_notes", "current_solution", "security_recommendations", "security_requirements", "comments");

        if(encryption_extra()&&in_array($orderColumnName, $encryption_columns)){
            $decrypted_risks = array();
            foreach($risks as $risk)
            {
                $risk['encryption_order'] = try_decrypt($risk[$orderColumnName]);
                $decrypted_risks[] = $risk;
            }
            $risks = $decrypted_risks;
            usort($risks, function($a, $b) use ($orderDir) {
                if($orderDir == "asc") 
                    return strcasecmp($a['encryption_order'], $b['encryption_order']);
                else 
                    return strcasecmp($b['encryption_order'], $a['encryption_order']);
            });
        }

        // Initialize the arrays
        $sorted_reviews = array();
        $need_reviews = array();
        $need_next_review = array();
        $need_calculated_risk = array();
        $reviews = array();
        $date_next_review = array();
        $date_calculated_risk = array();

        $risk_levels = get_risk_levels();
        $next_review_date_uses = get_setting('next_review_date_uses');

        $review_levels = get_review_levels();

        // If we're ordering by the 'management_review' column
        if ($orderColumnName === 'management_review') {
            // Calculate the 'management_review' values
            foreach($risks as &$risk) {
                $risk_level = get_risk_level_name_for_scoring($risk, 'inherent');
                $residual_risk_level = get_risk_level_name_for_scoring($risk, 'residual');

                // If next_review_date_uses setting is Residual Risk.
                if(get_setting('next_review_date_uses') == "ResidualRisk")
                {
                    $next_review = next_review($residual_risk_level, $risk['id'], $risk['next_review'], false, $review_levels);
                }
                // If next_review_date_uses setting is Inherent Risk.
                else
                {
                    $next_review = next_review($risk_level, $risk['id'], $risk['next_review'], false, $review_levels);
                }

                $risk['management_review'] = management_review($risk['id'], $risk['mgmt_review'], $next_review);
                $risk['management_review_text'] = management_review_text_only($risk['mgmt_review'], $next_review);
            }
            unset($risk);

            // Sorting by the management review text as the normal 'management_review' field contains html
            usort($risks, function($a, $b) use ($orderDir){
                // For identical management reviews we're sorting on the id, so the results' order is not changing
                if ($a['management_review_text'] === $b['management_review_text']) {
                    return (int)$a['id'] - (int)$b['id'];
                }
                if($orderDir == "asc") {
                    return strcmp($a['management_review_text'], $b['management_review_text']);
                } else {
                    return strcmp($b['management_review_text'], $a['management_review_text']);
                }
            });
        }

        // Parse through each row in the array
        foreach ($risks as $key => $row)
        {
            // Create arrays for each value
            $risk_id[$key] = (int)$row['id'];
            $subject[$key] = $row['subject'];
            $status[$key] = $row['status'];
            $calculated_risk[$key] = $row['calculated_risk'];
            $color[$key] = get_risk_color_from_levels_for_scoring($row, $risk_levels, 'inherent');
            $risk_level = get_risk_level_name_from_levels_for_scoring($row, $risk_levels, 'inherent');
            $residual_risk_level = get_risk_level_name_from_levels_for_scoring($row, $risk_levels, 'residual');
//            $dayssince[$key] = dayssince($row['submission_date']);
            $dayssince[$key] = $row['days_open'];

            // If next_review_date_uses setting is Residual Risk.
            if($next_review_date_uses == "ResidualRisk")
            {
                $next_review[$key] = next_review($residual_risk_level, $risk_id[$key], $row['next_review'], false);
                $next_review_html[$key] = next_review($residual_risk_level, $row['id'], $row['next_review']);
            }
            // If next_review_date_uses setting is Inherent Risk.
            else
            {
                $next_review[$key] = next_review($risk_level, $risk_id[$key], $row['next_review'], false);
                $next_review_html[$key] = next_review($risk_level, $row['id'], $row['next_review']);
            }

            $sorted_reviews[] =  array('risk_id' => $risk_id[$key], 'subject' => $subject[$key], 'status' => $status[$key], 'calculated_risk' => $calculated_risk[$key], 'color' => $color[$key], 'dayssince' => $dayssince[$key], 'next_review' => $next_review[$key], 'next_review_html' => $next_review_html[$key], 'risk'=>$row);

            // If the next review is UNREVIEWED or PAST DUE
            if ($next_review[$key] == "UNREVIEWED" || $next_review[$key] == $lang['PASTDUE'])
            {
                // Create an array of the risks needing immediate review
                $need_reviews[] = array('risk_id' => $risk_id[$key], 'subject' => $subject[$key], 'status' => $status[$key], 'calculated_risk' => $calculated_risk[$key], 'color' => $color[$key], 'dayssince' => $dayssince[$key], 'next_review' => $next_review[$key], 'next_review_html' => $next_review_html[$key], 'risk'=>$row);
                $need_next_review[] = $next_review[$key];
                $need_calculated_risk[] = $calculated_risk[$key];
            }
            // Otherwise it is an actual review date
            else {
                // Create an array of the risks with future reviews
                $reviews[] = array('risk_id' => $risk_id[$key], 'subject' => $subject[$key], 'status' => $status[$key], 'calculated_risk' => $calculated_risk[$key], 'color' => $color[$key], 'dayssince' => $dayssince[$key], 'next_review' => $next_review[$key], 'next_review_html' => $next_review_html[$key], 'risk'=>$row);
                // Convert next review to standard date fromat for sort
                $standard_next_review = get_standard_date_from_default_format($next_review[$key]);
                $date_next_review[] = $standard_next_review;
                $date_calculated_risk[] = $calculated_risk[$key];
            }
        }
        
        if($orderColumnName == "next_review_date"){
            // Sort the need reviews array by next_review
            array_multisort($need_next_review, SORT_DESC, SORT_STRING, $need_calculated_risk, SORT_DESC, SORT_NUMERIC, $need_reviews);

            // Sort the reviews array by next_review
            array_multisort($date_next_review, SORT_ASC, SORT_STRING, $date_calculated_risk, SORT_DESC, SORT_NUMERIC, $reviews);

            // Merge the two arrays back together to a single reviews array
            $reviews = array_merge($need_reviews, $reviews);
            
            if($orderDir == "desc"){
                $reviews = array_reverse($reviews);
            }
        }else{
            $reviews = $sorted_reviews;
        }
        
        $reviews_data = [];
        foreach ($reviews as $key=>$review)
        {
            $risk = $review["risk"];
            $risk_id = $review['risk_id'];
            $subject = $review['subject'];
            $status = $review['status'];
            $calculated_risk = $review['calculated_risk'];
            $color = $review['color'];
            $dayssince = $review['dayssince'];
            $next_review = $review['next_review'];
            $next_review_html = $review['next_review_html'];
            $submission_date = date(get_default_datetime_format("g:i A T"), strtotime($risk['submission_date']));
            $mitigation_planned = planned_mitigation(convert_id($risk['id']), $risk['mitigation_id'],"ReviewRisksRegularly");
            $management_review = management_review(convert_id($risk['id']), $risk['mgmt_review'], $next_review, true, "ReviewRisksRegularly");
            $data_row = [];
            // Storing the data in a different format for filtering
            // no html - so filtering on 'div' won't return items with <div> in it
            // unencrypted - so don't have to unencrypt again for filtering
            // unescaped - so you can find the correct items searching for '&'
            $filter_data = [];
            foreach($columns as $column){
                switch ($column) {
                    default :
                        if(($pos = stripos($column, "custom_field_")) !== false){
                            if(customization_extra()){
                                $field_id = str_replace("custom_field_", "", $column);
                                $custom_values = getCustomFieldValuesByRiskId(convert_id($risk['id']));
                                $text = "";
                                // Get value of custom filed
                                foreach($custom_values as $custom_value)
                                {
                                    // Check if this custom value is for the active field
                                    if($custom_value['field_id'] == $field_id){
                                        $text = get_custom_field_name_by_value($field_id, $custom_value['field_type'], $custom_value['encryption'], $custom_value['value']);
                                        break;
                                    }
                                }
                                $data_row[] = $text;
                                $risk[$column] = strip_tags($text);
                                $filter_data[$column] = $risk[$column];
                            }
                        } else {
                            $data_row[] = $escaper->escapeHtml($risk[$column]);
                            $filter_data[$column] = $risk[$column];
                        }
                        break;
                    case "id":
                        $id = convert_id($risk_id);
                        $data_row[] = render_risk_link($id, $risk, '&active=ReviewRisksRegularly#review');
                        $filter_data[$column] = isset($risk['risk_code']) && $risk['risk_code'] ? $risk['risk_code'] : $id;
                        break;
                    case "risk_status":
                        $data_row[] = $escaper->escapeHtml($status);
                        $filter_data[$column] = $status;
                        break;
                    case "calculated_risk":
                        $data_row[] = "<div class='".$escaper->escapeHtml($color)."'><div class='risk-cell-holder' style='position:relative;'>" . $escaper->escapeHtml($calculated_risk) . "<span class=\"risk-color\" style=\"background-color:" . $escaper->escapeHtml($color) . "\"></span></div></div>";
                        $filter_data[$column] = $calculated_risk;
                        break;
                    case "days_open":
                        $data_row[] = $escaper->escapeHtml($dayssince);
                        $filter_data[$column] = $dayssince;
                        break;
                    case "submission_date":
                        $data_row[] = $escaper->escapeHtml($submission_date);
                        $filter_data[$column] = $submission_date;
                        break;
                    case "mitigation_planned":
                        $data_row[] = "<div data-id=". $escaper->escapeHtml(convert_id($risk['id'])) ." class=\"text-center open-mitigation mitigation active-cell\" >".$mitigation_planned."</div>";
                        $filter_data[$column] = $mitigation_planned;
                        break;
                    case "management_review":
                        $data_row[] = "<div data-id=". $escaper->escapeHtml(convert_id($risk['id'])) ." class=\"text-center open-review management active-cell\">".$management_review."</div>";
                        $filter_data[$column] = $management_review;
                        break;
                    case "closure_date":
                        $filter_data[$column] = format_datetime($risk['closure_date'], "", "H:i");
                        $data_row[] = $escaper->escapeHtml($filter_data[$column]);
                        break;
                    case "regulation":
                        $filter_data[$column] = try_decrypt($risk["regulation"]);
                        $data_row[] = $escaper->escapeHtml($filter_data[$column]);
                        break;
                    case "scoring_method":
                        $filter_data[$column] = get_scoring_method_name($risk["scoring_method"]);
                        $data_row[] = $escaper->escapeHtml($filter_data[$column]);
                        break;
                    case "project":
                        $filter_data[$column] = try_decrypt($risk["project"]);
                        $data_row[] = $escaper->escapeHtml($filter_data[$column]);
                        break;
                    case 'comments':
                    case 'risk_assessment':
                    case 'additional_notes':
                    case 'current_solution':
                    case 'security_recommendations':
                    case 'security_requirements':
                        $filter_data[$column] = try_decrypt($risk[$column]);
                        $data_row[] = $escaper->purifyHtml($filter_data[$column]);
                        break;
                    case "affected_assets":
                        // Do a lookup for the list of affected assets
                        $affected_assets = '';
                        $assets_array = [];

                        // If the affected assets or affected asset groups is not empty
                        if ($risk['affected_assets']) {
                            foreach (explode(', ', $risk['affected_assets']) as $asset) {
                                $asset = try_decrypt($asset);
                                $affected_assets .= "<span class='asset'>" . $escaper->escapeHtml($asset) . "</span>";
                                $assets_array []= $asset;
                            }
                        }

                        if ($risk['affected_asset_groups']) {
                            foreach (explode(', ', $risk['affected_asset_groups']) as $group) {
                                $affected_assets .= "<span class='group'>" . $escaper->escapeHtml($group) . "</span>";
                                $assets_array []= $group;
                            }
                        }

                        $data_row[] = $affected_assets ? "<div class='affected-asset-cell'>{$affected_assets}</div>" : '';
                        $filter_data[$column] = !empty($assets_array) ? implode(' ', $assets_array) : '';
                        break;
                    case "mitigation_cost":
                        $mitigation_min_cost = $risk['mitigation_min_cost'];
                        $mitigation_max_cost = $risk['mitigation_max_cost'];
                        // If the mitigation costs are empty
                        if (empty($mitigation_min_cost) && empty($mitigation_max_cost))
                        {
                                // Return no value
                                $mitigation_cost = "";
                        }
                        else 
                        {
                            $mitigation_cost = "$" . $mitigation_min_cost . " to $" . $mitigation_max_cost;
                            if (!empty($risk['valuation_level_name']))
                                $mitigation_cost .= " ({$risk['valuation_level_name']})";
                        }
                        $data_row[] = $escaper->escapeHtml($mitigation_cost);
                        $filter_data[$column] = $mitigation_cost;
                        break;
                    case "mitigation_accepted":
                        $mitigation_accepted = $risk['mitigation_accepted'] ? $lang['Yes'] : $lang['No'];
                        $data_row[] = $escaper->escapeHtml($mitigation_accepted);
                        $filter_data[$column] = $mitigation_accepted;
                        break;
                    case "mitigation_date":
                        $filter_data[$column] = format_datetime($risk['mitigation_date'], "", "H:i");
                        $data_row[] = $escaper->escapeHtml($filter_data[$column]);
                        break;
                    case "review_date":
                        $filter_data[$column] = format_datetime($risk['review_date'], "", "H:i");
                        $data_row[] = $escaper->escapeHtml($filter_data[$column]);
                        break;
                    case "planning_date":
                        $filter_data[$column] = format_datetime($risk['planning_date'], "", "");
                        $data_row[] = $escaper->escapeHtml($filter_data[$column]);
                        break;
                    case "next_review_date":
                        $data_row[] = "<div data-id=". $escaper->escapeHtml(convert_id($risk_id)) ." class=\"text-center open-review\" >".$next_review_html."</div>";
                        $filter_data[$column] = $next_review;
                        break;
                    case "risk_tags":
                        $tags = "";
                        $filter_data[$column] = '';
                        if ($risk['risk_tags']) {
                            $filter_data[$column] = str_getcsv($risk['risk_tags'], '|');
                            foreach($filter_data[$column] as $tag) {
                                $tags .= "<button class=\"btn btn-secondary btn-sm\" style=\"pointer-events: none;margin: 1px;padding: 4px 12px;\" role=\"button\" aria-disabled=\"true\">" . $escaper->escapeHtml($tag) . "</button>";
                            }
                        }
                        $data_row[] = $tags;
                        break;
                    case "risk_mapping":
                        if (!empty($risk['risk_catalog_mapping'])) {
                            $filter_data[$column] = get_names_by_multi_values("risk_catalog", $risk['risk_catalog_mapping'], false, ", ", true);
                            $data_row[] = $escaper->escapeHtml($filter_data[$column]);
                        } else {
                            $data_row[] = '';
                            $filter_data[$column] = '';
                        }
                        break;
                    case "threat_mapping":
                        if (!empty($risk['threat_catalog_mapping'])) {
                            $filter_data[$column] = get_names_by_multi_values("threat_catalog", $risk['threat_catalog_mapping'], false, ", ", true);
                            $data_row[] = $escaper->escapeHtml($filter_data[$column]);
                        } else {
                            $data_row[] = '';
                            $filter_data[$column] = '';
                        }
                        break;
                }
            }
            $review["data_row"] = $data_row;
            $review["filter_data"] = $filter_data;
            $review["risk"] = $risk;
            $reviews_data[] = $review;
        }

        if(($pos = stripos($orderColumnName, "custom_field_")) !== false){
            // Sorting by the custom field review text as the normal 'management_review' field contains html
            usort($reviews_data, function($a, $b) use ($orderDir, $orderColumnName){
                // For identical custom fields we're sorting on the id, so the results' order is not changing
                if ($a["risk"][$orderColumnName] === $b["risk"][$orderColumnName]) {
                    return (int)$a["risk"]['id'] - (int)$b["risk"]['id'];
                }
                if($orderDir == "asc") {
                    return strcmp($a["risk"][$orderColumnName], $b["risk"][$orderColumnName]);
                } else {
                    return strcmp($b["risk"][$orderColumnName], $a["risk"][$orderColumnName]);
                }
            });
        }

        $data = array();
        foreach ($reviews_data as $key=>$review)
        {
            $risk = $review["filter_data"];
            // column filter 
            $success = true;
            foreach($column_filters as $column_name => $val){
                switch ($column_name) {
                    default :
                        if(stripos($risk[$column_name], $val) === false){
                            $success = false;
                        }
                        break;
                    case "risk_tags":
                        if ($risk['risk_tags']) {
                            $tag_match = false;
                            foreach ($risk['risk_tags'] as $tag) {
                                $tag_match |= stripos($tag, $val) !== false;
                                if ($tag_match) {
                                    break;
                                }
                            }
                            if (!$tag_match) {
                                $success = false;
                            }
                        } else {
                            $success = false;
                        }
                        break;
                }
            }
            if($success == true) $data[] = $review["data_row"];
        }

        $risks_by_page = [];

        if($length == -1)
        {
            $risks_by_page = $data;
        }
        else
        {
            for($i=$start; $i<count($data) && $i<$start + $length; $i++){
                $risks_by_page[] = $data[$i];
            }
        }
        $recordsTotal = count($data);
        $result = array(
            'draw' => $draw,
            'data' => $risks_by_page,
            'recordsTotal' => $recordsTotal,
            'recordsFiltered' => $recordsTotal,
        );
        echo json_encode($result);
        exit;
}

function saveCustomMyReviewregularlyDisplaySettingsAPI(){
    global $escaper, $lang;
    api_guard_permission('riskmanagement');
    // Accept both legacy keys (risk_colums/...) and the JS keys used by the datatable settings UI (risk_columns/...)
    if (!isset($_POST["risk_colums"]) && isset($_POST["risk_columns"])) {
        $_POST["risk_colums"] = $_POST["risk_columns"];
    }
    if (!isset($_POST["mitigation_colums"]) && isset($_POST["mitigation_columns"])) {
        $_POST["mitigation_colums"] = $_POST["mitigation_columns"];
    }
    if (!isset($_POST["review_colums"]) && isset($_POST["review_columns"])) {
        $_POST["review_colums"] = $_POST["review_columns"];
    }

    if(isset($_POST["risk_colums"]) && isset($_POST["mitigation_colums"]) && isset($_POST["review_colums"])){
        $data = array(
            "risk_colums" => $_POST["risk_colums"],
            "mitigation_colums" => $_POST["mitigation_colums"],
            "review_colums" => $_POST["review_colums"],
        );
        // Persist into the existing user table field
        save_custom_risk_display_settings("custom_reviewregularly_display_settings", $data);
        set_alert(true, "good", $lang["SavedSuccess"]);
        json_response(200, get_alert(true), null);
    } else {
        set_alert(true, "bad", $lang["NoDataAvailable"]);
        json_response(400, get_alert(true), NULL);
    }
    return;
}


/*********************************************************
 * FUNCTION: RETURN JSON DATA FOR MY REVIEW RISKS DATATABLE *
 *********************************************************/
function getMyReviewRisksDatatableResponse()
{
    global $lang;
    global $escaper;

    if (!api_rbac_can_access_my_risk_views()) {
        api_rbac_forbidden($escaper->escapeHtml($lang['NoPermissionForRiskManagement']));
    }

        $current_user_id = api_rbac_user_id();
        if ($current_user_id <= 0) {
            api_rbac_forbidden('Authentication required');
        }

        $user = get_user_by_id($current_user_id);

        // IMPORTANT: The UI for "My Review Risks" uses the user's custom_my_reviewregularly_display_settings.
        // If the API uses a different settings field, the column order will not match and DataTables will shift values.
        $settings = json_decode($user["custom_my_reviewregularly_display_settings"] ?? "", true);
        $risk_colums_setting = isset($settings["risk_colums"]) ? $settings["risk_colums"] : [];
        $mitigation_colums_setting = isset($settings["mitigation_colums"]) ? $settings["mitigation_colums"] : [];
        $review_colums_setting = isset($settings["review_colums"]) ? $settings["review_colums"] : [];
        $columns_setting = array_merge($risk_colums_setting, $mitigation_colums_setting, $review_colums_setting);

        // Prefer the column order sent by DataTables to guarantee alignment between request and response.
        $columns = [];
        if (isset($_POST['columns']) && is_array($_POST['columns']) && count($_POST['columns']) > 0) {
            foreach ($_POST['columns'] as $col) {
                if (isset($col['name']) && preg_match('/^[A-Za-z0-9_]+$/', (string)$col['name'])) {
                    $columns[] = (string)$col['name'];
                }
            }
        }

        // Fallback to the user's saved settings if DataTables did not supply columns.
        if (!count($columns)) {
            foreach ($columns_setting as $column) {
                if (!is_array($column) || !isset($column[0]) || !isset($column[1])) {
                    continue;
                }

                if (stripos($column[0], "custom_field_") !== false) {
                    if (customization_extra() && $column[1] == 1) {
                        $columns[] = $column[0];
                    }
                } elseif ($column[1] == 1) {
                    $columns[] = $column[0];
                }
            }
        }

        if (!count($columns)) {
            $columns = array("id","risk_status","subject","calculated_risk","current_risk","residual_risk_new","days_open","next_review_date");
        }

        $draw = $escaper->escapeHtml($_POST["draw"]);

        $start  = $_POST["start"] ? (int)$_POST["start"] : 0;
        $length = $_POST["length"] ? (int)$_POST["length"] : 10;
        $orderColumn = isset($_POST["order"][0]["column"]) ? $_POST["order"][0]["column"] : "";
        $orderColumnName = isset($_POST["columns"][$orderColumn]["name"]) ? $_POST["columns"][$orderColumn]["name"] : null;
        $orderDir = !empty($_POST["order"][0]["dir"]) && strtolower($_POST["order"][0]["dir"]) === "asc"? "asc" : "desc";

        $column_filters = [];
        for ( $i=0 ; $i<count($_POST["columns"]) ; $i++ ) {
            if ( isset($_POST["columns"][$i]) && $_POST["columns"][$i]["searchable"] == "true" && $_POST["columns"][$i]["search"]["value"] != "" ) {
                $column_filters[$_POST["columns"][$i]["name"]] = $_POST["columns"][$i]["search"]["value"];
            }
        }

        // Get risks requiring reviews for current user only
        $risks = get_my_risks_for_review($current_user_id, $orderColumnName, $orderDir);

        $encryption_columns = array("regulation", "project", "risk_assessment", "additional_notes", "current_solution", "security_recommendations", "security_requirements", "comments");

        if(encryption_extra()&&in_array($orderColumnName, $encryption_columns)){
            $decrypted_risks = array();
            foreach($risks as $risk)
            {
                $risk["encryption_order"] = try_decrypt($risk[$orderColumnName]);
                $decrypted_risks[] = $risk;
            }
            $risks = $decrypted_risks;
            usort($risks, function($a, $b) use ($orderDir) {
                if($orderDir == "asc") 
                    return strcasecmp($a["encryption_order"], $b["encryption_order"]);
                else 
                    return strcasecmp($b["encryption_order"], $a["encryption_order"]);
            });
        }

        // Initialize the arrays
        $sorted_reviews = array();
        $need_reviews = array();
        $need_next_review = array();
        $need_calculated_risk = array();
        $reviews = array();
        $date_next_review = array();
        $date_calculated_risk = array();

        $risk_levels = get_risk_levels();
        $next_review_date_uses = get_setting("next_review_date_uses");

        $review_levels = get_review_levels();

        // If we are ordering by the "management_review" column
        if ($orderColumnName === "management_review") {
            // Calculate the "management_review" values
            foreach($risks as &$risk) {
                $risk_level = get_risk_level_name_for_scoring($risk, 'inherent');
                $residual_risk_level = get_risk_level_name_for_scoring($risk, 'residual');

                // If next_review_date_uses setting is Residual Risk.
                if(get_setting("next_review_date_uses") == "ResidualRisk")
                {
                    $next_review = next_review($residual_risk_level, $risk["id"], $risk["next_review"], false, $review_levels);
                }
                // If next_review_date_uses setting is Inherent Risk.
                else
                {
                    $next_review = next_review($risk_level, $risk["id"], $risk["next_review"], false, $review_levels);
                }

                $risk["management_review"] = management_review($risk["id"], $risk["mgmt_review"], $next_review);
                $risk["management_review_text"] = management_review_text_only($risk["mgmt_review"], $next_review);
            }
            unset($risk);

            // Sorting by the management review text as the normal "management_review" field contains html
            usort($risks, function($a, $b) use ($orderDir){
                // For identical management reviews we are sorting on the id, so the results order is not changing
                if ($a["management_review_text"] === $b["management_review_text"]) {
                    return (int)$a["id"] - (int)$b["id"];
                }
                if($orderDir == "asc") {
                    return strcmp($a["management_review_text"], $b["management_review_text"]);
                } else {
                    return strcmp($b["management_review_text"], $a["management_review_text"]);
                }
            });
        }

        // Parse through each row in the array
        foreach ($risks as $key => $row)
        {
            // Create arrays for each value
            $risk_id[$key] = (int)$row["id"];
            $subject[$key] = $row["subject"];
            $status[$key] = $row["status"];
            $calculated_risk[$key] = $row["calculated_risk"];
            $color[$key] = get_risk_color_from_levels_for_scoring($row, $risk_levels, 'inherent');
            $risk_level = get_risk_level_name_for_scoring($row, 'inherent');
            $residual_risk_level = get_risk_level_name_for_scoring($row, 'residual');
            // Calculate days open from submission date (date-only calculation)
            if (!empty($row["submission_date"])) {
                // Extract date part only (YYYY-MM-DD)
                $submission_date_only = substr($row["submission_date"], 0, 10);
                $current_date_only = date('Y-m-d');
                
                $date1 = new DateTime($submission_date_only);
                $date2 = new DateTime($current_date_only);
                $diff = $date1->diff($date2);
                $dayssince[$key] = $diff->format('%a');
            } else {
                $dayssince[$key] = 0;
            }

            // If next_review_date_uses setting is Residual Risk.
            if($next_review_date_uses == "ResidualRisk")
            {
                $next_review[$key] = next_review($residual_risk_level, $risk_id[$key], $row["next_review"], false);
                $next_review_html[$key] = next_review($residual_risk_level, $row["id"], $row["next_review"]);
            }
            // If next_review_date_uses setting is Inherent Risk.
            else
            {
                $next_review[$key] = next_review($risk_level, $risk_id[$key], $row["next_review"], false);
                $next_review_html[$key] = next_review($risk_level, $row["id"], $row["next_review"]);
            }

            $sorted_reviews[] =  array("risk_id" => $risk_id[$key], "subject" => $subject[$key], "status" => $status[$key], "calculated_risk" => $calculated_risk[$key], "color" => $color[$key], "dayssince" => $dayssince[$key], "next_review" => $next_review[$key], "next_review_html" => $next_review_html[$key], "risk"=>$row);

            // If the next review is UNREVIEWED or PAST DUE
            if ($next_review[$key] == "UNREVIEWED" || $next_review[$key] == $lang["PASTDUE"])
            {
                // Create an array of the risks needing immediate review
                $need_reviews[] = array("risk_id" => $risk_id[$key], "subject" => $subject[$key], "status" => $status[$key], "calculated_risk" => $calculated_risk[$key], "color" => $color[$key], "dayssince" => $dayssince[$key], "next_review" => $next_review[$key], "next_review_html" => $next_review_html[$key], "risk"=>$row);
                $need_next_review[] = $next_review[$key];
                $need_calculated_risk[] = $calculated_risk[$key];
            }
            // Otherwise it is an actual review date
            else {
                // Create an array of the risks with future reviews
                $reviews[] = array("risk_id" => $risk_id[$key], "subject" => $subject[$key], "status" => $status[$key], "calculated_risk" => $calculated_risk[$key], "color" => $color[$key], "dayssince" => $dayssince[$key], "next_review" => $next_review[$key], "next_review_html" => $next_review_html[$key], "risk"=>$row);
                // Convert next review to standard date fromat for sort
                $standard_next_review = get_standard_date_from_default_format($next_review[$key]);
                $date_next_review[] = $standard_next_review;
                $date_calculated_risk[] = $calculated_risk[$key];
            }
        }
        
        if($orderColumnName == "next_review_date"){
            // Sort the need reviews array by next_review
            array_multisort($need_next_review, SORT_DESC, SORT_STRING, $need_calculated_risk, SORT_DESC, SORT_NUMERIC, $need_reviews);

            // Sort the reviews array by next_review
            array_multisort($date_next_review, SORT_ASC, SORT_STRING, $date_calculated_risk, SORT_DESC, SORT_NUMERIC, $reviews);

            // Merge the two arrays back together to a single reviews array
            $reviews = array_merge($need_reviews, $reviews);
            
            if($orderDir == "desc"){
                $reviews = array_reverse($reviews);
            }
        }else{
            $reviews = $sorted_reviews;
        }

        if (!function_exists('risk_calculation_prefetch_ssot_bulk')) {
            require_once realpath(__DIR__ . '/risk_calculation.php');
        }
        $review_risk_rows = [];
        foreach ($reviews as $review_row) {
            if (!empty($review_row['risk']) && is_array($review_row['risk'])) {
                $review_risk_rows[] = $review_row['risk'];
            }
        }
        $ssot_bulk_reviews = risk_calculation_prefetch_ssot_bulk($review_risk_rows);
        
        $reviews_data = [];
        foreach ($reviews as $key=>$review)
        {
            $risk = $review["risk"];
            $risk_id = $review["risk_id"];
            $subject = $review["subject"];
            $status = $review["status"];
            $calculated_risk = $review["calculated_risk"];
            $color = $review["color"];
            $dayssince = $review["dayssince"];
            $next_review = $review["next_review"];
            $next_review_html = $review["next_review_html"];
            $submission_date = date(get_default_datetime_format("g:i A T"), strtotime($risk["submission_date"]));
            $mitigation_planned = planned_mitigation(convert_id($risk["id"]), $risk["mitigation_id"],"ReviewRisksRegularly");
            $management_review = management_review(convert_id($risk["id"]), $risk["mgmt_review"], $next_review, true, "ReviewRisksRegularly");
            $data_row = [];
            // Storing the data in a different format for filtering
            // no html - so filtering on "div" won"t return items with <div> in it
            // unencrypted - so don"t have to unencrypt again for filtering
            // unescaped - so you can find the correct items searching for "&"
            $filter_data = [];
            $scoring = resolve_risk_datatable_scoring_row($risk, $ssot_bulk_reviews);
            foreach($columns as $column){
                switch ($column) {
                    default :
                        if(($pos = stripos($column, "custom_field_")) !== false){
                            if(customization_extra()){
                                $field_id = str_replace("custom_field_", "", $column);
                                $custom_values = getCustomFieldValuesByRiskId(convert_id($risk["id"]));
                                $text = "";
                                // Get value of custom filed
                                foreach($custom_values as $custom_value)
                                {
                                    // Check if this custom value is for the active field
                                    if($custom_value["field_id"] == $field_id){
                                        $text = get_custom_field_name_by_value($field_id, $custom_value["field_type"], $custom_value["encryption"], $custom_value["value"]);
                                        break;
                                    }
                                }
                                $data_row[] = $text;
                                $risk[$column] = strip_tags($text);
                                $filter_data[$column] = $risk[$column];
                            }
                        } else {
                            $data_row[] = $escaper->escapeHtml($risk[$column]);
                            $filter_data[$column] = $risk[$column];
                        }
                        break;
                    case "id":
                        $id = convert_id($risk_id);
                        $data_row[] = render_risk_link($id, $risk, '&active=ReviewRisksRegularly#review');
                        $filter_data[$column] = isset($risk['risk_code']) && $risk['risk_code'] ? $risk['risk_code'] : $id;
                        break;
                    case "risk_status":
                        $data_row[] = $escaper->escapeHtml($status);
                        $filter_data[$column] = $status;
                        break;
                    case "calculated_risk":
                        $data_row[] = render_risk_datatable_scoring_cell_html($risk, 'inherent', $scoring);
                        $filter_data[$column] = get_risk_datatable_scoring_filter_text($risk, 'inherent', $scoring);
                        break;
                    case "current_risk":
                        $data_row[] = render_risk_datatable_scoring_cell_html($risk, 'current', $scoring);
                        $filter_data[$column] = get_risk_datatable_scoring_filter_text($risk, 'current', $scoring);
                        break;
                    case "residual_risk_new":
                        $data_row[] = render_risk_datatable_scoring_cell_html($risk, 'target', $scoring);
                        $filter_data[$column] = get_risk_datatable_scoring_filter_text($risk, 'target', $scoring);
                        break;
                    case "days_open":
                        $data_row[] = $escaper->escapeHtml($dayssince);
                        $filter_data[$column] = $dayssince;
                        break;
                    case "submission_date":
                        $data_row[] = $escaper->escapeHtml($submission_date);
                        $filter_data[$column] = $submission_date;
                        break;
                    case "mitigation_planned":
                        $data_row[] = "<div data-id='" . $escaper->escapeHtml(convert_id($risk["id"])) . "' class='text-center open-mitigation mitigation active-cell' >" . $mitigation_planned . "</div>";
                        $filter_data[$column] = $mitigation_planned;
                        break;
                    case "management_review":
                        $data_row[] = "<div data-id='" . $escaper->escapeHtml(convert_id($risk["id"])) . "' class='text-center open-review management active-cell'>" . $management_review . "</div>";
                        $filter_data[$column] = $management_review;
                        break;
                    case "next_review_date":
                        $data_row[] = $escaper->escapeHtml($next_review);
                        $filter_data[$column] = $next_review;
                        break;
                }
            }

            // Safety: ensure row length matches DataTables-requested columns length to prevent "unknown parameter" warnings
            $expected_cols = (isset($_POST["columns"]) && is_array($_POST["columns"]) && count($_POST["columns"]) > 0) ? count($_POST["columns"]) : count($columns);
            $actual_cols = count($data_row);
            if ($actual_cols < $expected_cols) {
                $data_row = array_pad($data_row, $expected_cols, "");
            } elseif ($actual_cols > $expected_cols) {
                $data_row = array_slice($data_row, 0, $expected_cols);
            }
            $review["data_row"] = $data_row;
            $review["filter_data"] = $filter_data;
            $review["risk"] = $risk;
            $reviews_data[] = $review;
        }

        if(($pos = stripos($orderColumnName, "custom_field_")) !== false){
            // Sorting by the custom field review text as the normal "management_review" field contains html
            usort($reviews_data, function($a, $b) use ($orderDir, $orderColumnName){
                // For identical custom fields we are sorting on the id, so the results order is not changing
                if ($a["risk"][$orderColumnName] === $b["risk"][$orderColumnName]) {
                    return (int)$a["risk"]["id"] - (int)$b["risk"]["id"];
                }
                if($orderDir == "asc") {
                    return strcmp($a["risk"][$orderColumnName], $b["risk"][$orderColumnName]);
                } else {
                    return strcmp($b["risk"][$orderColumnName], $a["risk"][$orderColumnName]);
                }
            });
        }

        $data = array();
        foreach ($reviews_data as $key=>$review)
        {
            $risk = $review["filter_data"];
            // column filter 
            $success = true;
            foreach($column_filters as $column_name => $val){
                switch ($column_name) {
                    default :
                        if(stripos($risk[$column_name], $val) === false) {
                            $success = false;
                        }
                        break;
                }
            }
            if($success == true) $data[] = $review["data_row"];
        }
        $risks_by_page = [];
        
        if($length == -1)
        {
            $risks_by_page = $data;
        }
        else
        {
            for($i=$start; $i<count($data) && $i<$start + $length; $i++){
                $risks_by_page[] = $data[$i];
            }
        }
        $recordsTotal = count($data);
        $result = array(
            "draw" => $draw,
            "data" => $risks_by_page,
            "recordsTotal" => $recordsTotal,
            "recordsFiltered" => $recordsTotal,
        );
        echo json_encode($result);
        exit;
}

/*********************************************************
 * FUNCTION: RETURN JSON DATA FOR REVIEWS WITH DATE ISSUES DATATABLE *
 *********************************************************/
function getReviewsWithDateIssuesDatatableResponse()
{
    global $lang;
    global $escaper;

    // If the user has risk management permissions
    api_rbac_require('riskmanagement', $escaper->escapeHtml($lang['NoPermissionForRiskManagement']));
        $draw = (int)$escaper->escapeHtml($_GET['draw']);

        $order_column = isset($_GET['order'][0]['column']) ? (int)$_GET['order'][0]['column'] : 0;
        $order_dir = $escaper->escapeHtml($_GET['order'][0]['dir']) == "asc" ? "asc" : "desc";
        $offset = (int)$_GET['start'];
        $page_size = (int)$_GET['length'];

        $response = getReviewsWithDateIssues($order_column, $order_dir, $offset, $page_size);
        $recordsTotal = $response[0];
        $reviews = $response[1];

        $data = array();

        foreach ($reviews as $key=>$review) {
            $risk_id = $review['risk_id'];
            $review_id = $review['review_id'];
            $subject = try_decrypt($review['subject']);
            $next_review = $review['next_review'];

            $select = "<select id=\"format_" . $escaper->escapeHtml($review['review_id']) . "\" style=\"width:auto;height:auto;padding:0px;margin:0px;\">\n";
            $select .= "<option value=\"\">" . $escaper->escapeHtml($lang['PleaseSelect']) . "</option>\n";
            $pf = possibleFormats($review['next_review']);

            foreach($pf as $format) {
                $select .= "<option value=\"" . $escaper->escapeHtml($format) . "\">" . $escaper->escapeHtml(convertDateFormatFromPHP($format)) . "</option>\n";
            }
            $select .= "</select>";

            $data[] = [
                render_risk_link(convert_id($risk_id), $risk),
                $escaper->escapeHtml($subject),
                "<div data-id=". $escaper->escapeHtml(convert_id($risk_id)) ." class=\"text-center\" >".$escaper->escapeHtml($next_review)."</div>",
                $select,
                $review_id = $escaper->escapeHtml($review['review_id']),
            ];
        }
        $result = array(
            'draw' => $draw,
            'data' => $data,
            'recordsTotal' => $recordsTotal,
            'recordsFiltered' => $recordsTotal,
        );
        echo json_encode($result);
        exit;
}

/************************************
 * FUNCTION: FIX REVIEW DATE FORMAT *
 ************************************/
function fixReviewDateFormat() {

    global $lang, $escaper;

    api_rbac_require('riskmanagement', $escaper->escapeHtml($lang['NoPermissionForRiskManagement']));

    // If the id is not sent
    if (!isset($_POST['review_id'])) {
        set_alert(true, "bad", $escaper->escapeHtml($lang['YouNeedToSpecifyAnIdParameter']));

        // Return a JSON response
        json_response(400, get_alert(true), NULL);
    } elseif (!isset($_POST['format'])) {
        set_alert(true, "bad", $escaper->escapeHtml($lang['YouNeedToSpecifyTheFormatParameter']));

        // Return a JSON response
        json_response(400, get_alert(true), NULL);
    } else {
            $id = (int)$_POST['review_id'];

            $format = convertDateFormatToPHP($_POST['format']);

            if (fixNextReviewDateFormat($id, $format)) {
                set_alert(true, "good", $escaper->escapeHtml($lang['NextReviewDateWasUpdatedSuccessfully']));
                json_response(200, get_alert(true), null);
            } else {
                set_alert(true, "bad", $escaper->escapeHtml($lang['NextReviewDateUpdateFailed']));
                json_response(400, get_alert(true), NULL);
            }
    }
}

/*************************************
 * FUNCTION: GET TAG OPTIONS OF TYPE *
 *************************************/
function getTagOptionsOfType() {

    global $lang, $escaper, $tag_types;

    // If the type is not sent or it's value is not one of the supported types
    if (!isset($_GET['type']) || !in_array($_GET['type'], $tag_types))
    {
        set_alert(true, "bad", $escaper->escapeHtml($lang['YouNeedToSpecifyATypeParameter']));

        // Return a JSON response
        json_response(400, get_alert(true), NULL);
        return;
    }

    $type = $_GET['type'];

    if ($type === 'risk') {
        api_rbac_require('riskmanagement', $escaper->escapeHtml($lang['NoPermissionForRiskManagement']));
    } elseif ($type === 'asset') {
        api_rbac_require('asset', $escaper->escapeHtml($lang['NoPermissionForAsset']));
    } elseif ($type === 'questionnaire_answer' || $type === 'questionnaire_pending_risk') {
        if (!assessments_extra()) {
            api_rbac_forbidden($escaper->escapeHtml($lang['NoPermissionForAssessments']), 'assessments');
        }
        api_rbac_require('assessments', $escaper->escapeHtml($lang['NoPermissionForAssessments']));
    } elseif ($type === 'incident_management_source' || $type === 'incident_management_destination') {
        if (!incident_management_extra()) {
            api_rbac_forbidden($escaper->escapeHtml($lang['NoPermissionForIncidentManagement']), 'im_submit_incidents');
        }
        api_rbac_require_any(['im_submit_incidents', 'im_edit_incidents'], $escaper->escapeHtml($lang['NoPermissionForIncidentManagement']));
    }

    $options = [];
    foreach(getTagsOfType($type) as $tag) {
        $options[] = array('label' => $tag['tag'], 'value' => (int)$tag['id']);
    }

    json_response(200, null, $options);
}

/*************************************
 * FUNCTION: GET TAG OPTIONS OF TYPES *
 *************************************/
function getTagOptionsOfTypes() {
    
    global $lang, $escaper, $tag_types;
    
    // Getting the types
    $types = isset($_GET['type']) ? explode(',', $_GET['type']) : [];
    
    // Making sure we only accept the types we can work with
    $types = array_intersect($types, $tag_types);
    
    // If there's no type left
    if (empty($types))
    {
        set_alert(true, "bad", $escaper->escapeHtml($lang['YouNeedToSpecifyATypeParameter']));
        
        // Return a JSON response
        json_response(400, get_alert(true), NULL);
        return;
    }

    if (in_array('risk', $types, true)) {
        api_rbac_require('riskmanagement', $escaper->escapeHtml($lang['NoPermissionForRiskManagement']));
    }
    if (in_array('asset', $types, true)) {
        api_rbac_require('asset', $escaper->escapeHtml($lang['NoPermissionForAsset']));
    }
    if (in_array('questionnaire_answer', $types, true) || in_array('questionnaire_pending_risk', $types, true)) {
        if (!assessments_extra()) {
            api_rbac_forbidden($escaper->escapeHtml($lang['NoPermissionForAssessments']), 'assessments');
        }
        api_rbac_require('assessments', $escaper->escapeHtml($lang['NoPermissionForAssessments']));
    }
    if (in_array('test', $types, true) || in_array('test_audit', $types, true)) {
        api_rbac_require('compliance', $escaper->escapeHtml($lang['NoPermissionForCompliance']));
    }
    if (in_array('incident_management_source', $types, true) || in_array('incident_management_destination', $types, true)) {
        if (!incident_management_extra()) {
            api_rbac_forbidden($escaper->escapeHtml($lang['NoPermissionForIncidentManagement']), 'im_submit_incidents');
        }
        api_rbac_require_any(['im_submit_incidents', 'im_edit_incidents'], $escaper->escapeHtml($lang['NoPermissionForIncidentManagement']));
    }

    $options = [];
    foreach(getTagsOfTypes($types) as $tag) {
        $options[] = array('label' => $tag['tag'], 'value' => (int)$tag['id']);
    }
    
    json_response(200, null, $options);
}

/***********************************
 * FUNCTION: UPDATE RISK LEVEL API *
 ***********************************/
function update_risk_level_API() {

    global $lang, $escaper;

    api_guard_system_admin();

    $level = (int)$_POST['level'];

        if ($level < 0 || $level > 3) {
            set_alert(true, "bad", $lang['RiskLevelInvalidLevelParameter']);

            // Return a JSON response
            json_response(400, get_alert(true), NULL);
            return;
        }

        $field = $_POST['field'];

        if (!in_array($field, ['value', 'color', 'display_name'])) {
            set_alert(true, "bad", $lang['RiskLevelInvalidFieldParameter']);

            // Return a JSON response
            json_response(400, get_alert(true), NULL);
            return;
        }

        $value = $_POST['value'];
        $risk_levels = get_risk_levels();
        $originalValue = $risk_levels[$level][$field];

        if ($field === 'value') {
            if (!is_numeric($value)) {
                set_alert(true, "bad", $lang['RiskLevelNonNumericValueParameter']);

                // Return a JSON response
                json_response(400, get_alert(true), $originalValue);
                return;
            } else {
                $value = (float)$value;
                if(($level == 3 && $risk_levels[2]['value'] < $value) || ($level == 0 && $risk_levels[1]['value'] > $value) || ($level != 3 && $level != 0 && $risk_levels[$level-1]['value'] < $value && $risk_levels[$level+1]['value'] > $value)) {
                    $risk_levels[$level][$field] = $value;
                } else {
                    // Otherwise, there was a problem with the order
                    set_alert(true, "bad", $lang['RiskLevelInvalidValueOrder']);
                    json_response(400, get_alert(true), $originalValue);
                    return;
                }
                //if (($risk_levels[0]['value'] > $risk_levels[1]['value']) && ($risk_levels[1]['value'] < $risk_levels[2]) && ($risk_levels[2]['value'] < $risk_levels[3]['value']))
            }
        } elseif(strlen($value) > 20) {
            set_alert(true, "bad", $lang['RiskLevelTooLongValueParameter']);

            // Return a JSON response
            json_response(400, get_alert(true), $originalValue);
            return;
        } elseif($field === 'color' && !preg_match("/^#(?:[a-f0-9]{3}){1,2}$/i", $value)) {
            set_alert(true, "bad", $lang['RiskLevelInvalidColorParameter']);

            // Return a JSON response
            json_response(400, get_alert(true), $originalValue);
            return;
        }

        $level_names_arr = array("Low", "Medium", "High", "Very High");
        $name = $level_names_arr[$level];

        if ($field === 'color') {
            if (!function_exists('risk_color_save_level')) {
                require_once realpath(__DIR__ . '/risk_color_helper.php');
            }
            $palette_key = risk_color_key_from_level_index($level);
            if ($palette_key === null || !risk_color_save_level($palette_key, $value)) {
                set_alert(true, "bad", $lang['RiskLevelInvalidColorParameter'] ?? 'Could not save risk color to configuration.');
                json_response(400, get_alert(true), $originalValue);
                return;
            }
            if (!function_exists('risk_color_sync_database')) {
                require_once realpath(__DIR__ . '/risk_color_config.php');
            }
            $db = db_open();
            risk_color_sync_database($db);
            db_close($db);
            $value = get_risk_color_by_level($palette_key);
        }

        update_risk_level($field, $value, $name);

        // Audit log
        write_log(1000, $_SESSION['uid'], _lang('RiskLevelAuditLog', array(
            'field' => $field == 'display_name'? 'display name' : $field,
            'name' => $name,
            'originalValue' => $originalValue,
            'value' => $value,
            'user' => $_SESSION['user']
        )));

        set_alert(true, "good", $lang['RiskLevelSuccessfullyUpdated']);
        json_response(200, get_alert(true), null);
        return;
}

/*****************************
 * FUNCTION: LIST EXCEPTIONS *
 *****************************/
function get_exceptions_as_treegrid_api()
{
    global $lang;

    api_rbac_require('governance', $lang['NoPermissionForGovernance']);
    api_rbac_require('view_exception', $lang['NoPermissionForExceptionCreate']);

    if (empty($_GET['type']) || !trim($_GET['type']) || !in_array($_GET['type'], ['policy', 'control', 'unapproved'])) {
        set_alert(true, "bad", $lang['YouNeedToSpecifyATypeParameter']);

        json_response(400, get_alert(true), NULL);
        return;
    }
    $type = $_GET['type'];
    $result = get_exceptions_as_treegrid($type);
    json_response(200, null, $result);
}

/********************************
 * FUNCTION: GET EXCEPTION DATA *
 ********************************/
function get_exception_api()
{
    global $lang, $escaper;

    api_rbac_require('governance', $lang['NoPermissionForGovernance']);
    api_rbac_require('view_exception', $lang['NoPermissionForExceptionCreate']);

    if (empty($_GET['id']) || !trim($_GET['id']) || !ctype_digit($_GET['id'])) {
        set_alert(true, "bad", $lang['YouNeedToSpecifyAnIdParameter']);

        json_response(400, get_alert(true), NULL);
        return;
    }

    $exception = get_exception((int)$_GET['id']);

    $exception['additional_stakeholders'] = $exception['additional_stakeholders'] ? explode(',', $exception['additional_stakeholders']) : [];
    $exception['associated_risks'] = $exception['associated_risks'] ? explode(',', $exception['associated_risks']) : [];
    $exception['creation_date'] = format_date($exception['creation_date']);
    $exception['next_review_date'] = format_date($exception['next_review_date']);
    $exception['approval_date'] = format_date($exception['approval_date']);
    $exception['approved'] = boolval($exception['approved']);

    json_response(200, null, $exception);

}

/***********************************************
 * FUNCTION: GET EXCEPTION DATA FOR DISPLAYING *
 ***********************************************/
function get_exception_for_display_api()
{
    global $lang, $escaper;

    api_rbac_require('governance', $lang['NoPermissionForGovernance']);
    api_rbac_require('view_exception', $lang['NoPermissionForExceptionCreate']);

    if (empty($_GET['id']) || !trim($_GET['id']) || !ctype_digit($_GET['id'])) {
        set_alert(true, "bad", $lang['YouNeedToSpecifyAnIdParameter']);

        json_response(400, get_alert(true), NULL);
        return;
    }elseif (empty($_GET['type']) || !trim($_GET['type']) || !in_array($_GET['type'], ['policy', 'control'])) {
        set_alert(true, "bad", $lang['YouNeedToSpecifyATypeParameter']);

        json_response(400, get_alert(true), NULL);
        return;
    }
    $type = $_GET['type'];
    $exception = get_exception_for_display((int)$_GET['id'], $type);

    $exception['name'] = $escaper->escapeHtml($exception['name']);
    $exception["{$type}_name"] = $escaper->escapeHtml($exception['parent_name']);
    $exception['framework_name'] = $escaper->escapeHtml(try_decrypt($exception['framework_name']));
    $exception["type"] = $type;
    $exception["type_text"] = $escaper->escapeHtml($lang[ucfirst($type)]);
    $exception['document_exceptions_status'] = $escaper->escapeHtml($exception['document_exceptions_status']);
    $exception['owner'] = $escaper->escapeHtml($exception['owner']);
    $exception['additional_stakeholders'] = get_stakeholder_names($exception['additional_stakeholders'], 4, true);
    $exception['associated_risks'] = get_risk_subjects_by_ids($exception['associated_risks'], 4, true);
    $exception['creation_date'] = format_date($exception['creation_date']);
    $exception['next_review_date'] = format_date($exception['next_review_date']);
    if ($type = $_GET['approval']) {
        $exception['approval_date'] = format_date($exception['approval_date']);
        $exception['approver'] = $escaper->escapeHtml($exception['approver']);
    } else {
        //If we need the info for approval
        //we'll show what the value of the approval date and approver will be
        $exception['approval_date'] = date(get_default_date_format());
        $exception['approver'] = $escaper->escapeHtml($_SESSION['name'] ? $_SESSION['name'] : $_SESSION['user']);
    }

    if($exception['unique_name'])
        $exception['file_download'] = "<a class='text-info' href=\"".$_SESSION['base_url']."/governance/download.php?id=".$exception['unique_name']."\" >".$escaper->escapeHtml($exception['file_name']). " (".$exception['file_version'].")" ."</a>";
    else $exception['file_download'] = "";

    foreach($exception as $key => $value) {
        if (!$value)
            $exception[$key] = "--";
    }

    json_response(200, null, $exception);
}
function create_document_api() {
    global $lang;
    api_rbac_require('governance', $lang['NoPermissionForGovernance']);
    api_rbac_require('add_documentation', $lang['NoAddDocumentationPermission']);
    $submitter = (int)$_SESSION['uid'];
    $document_type = $_POST['document_type'];
    $document_name = $_POST['document_name'];
    $framework_ids = empty($_POST['framework_ids']) ? [] : $_POST['framework_ids'];
    $control_ids   = empty($_POST['control_ids']) ? [] : $_POST['control_ids'];
    $parent        = $_POST['parent'] ?? 0;
    $status        = $_POST['status'];
    $creation_date = get_standard_date_from_default_format($_POST['creation_date']);
    $creation_date = ($creation_date && $creation_date!="0000-00-00") ? $creation_date : date("Y-m-d");
    $last_review_date   = get_standard_date_from_default_format($_POST['last_review_date']);
    $review_frequency = (int)$_POST['review_frequency'];
    $next_review_date   = get_standard_date_from_default_format($_POST['next_review_date']);
    $approval_date   = get_standard_date_from_default_format($_POST['approval_date']);
    $document_owner = (int)$_POST['document_owner'];
    $additional_stakeholders   = empty($_POST['additional_stakeholders']) ? [] : $_POST['additional_stakeholders'];
    $approver = (int)$_POST['approver'];
    $team_ids     = empty($_POST['team_ids']) ? [] : $_POST['team_ids'];

    // Check if the document name is null
    if (!$document_type || !$document_name)
    {
        // Display an alert
        set_alert(true, "bad", "The document type and name cannot be empty.");
        json_response(400, get_alert(true), NULL);
        return;
    }
    // Otherwise
    else
    {
        // Insert a new document
        $document_id = add_document($submitter, $document_type, $document_name, implode(',', $control_ids), implode(',', $framework_ids), $parent, $status, $creation_date, $last_review_date, $review_frequency, $next_review_date, $approval_date, $document_owner, implode(',', $additional_stakeholders), $approver, implode(',', $team_ids));
        if($document_id)
        {
            // Display an alert
            set_alert(true, "good", $lang['DocumentAdded']);
            json_response(200, get_alert(true), array('type' => $document_type));
            return;
        } else {
            // Display an alert
            json_response(400, get_alert(true), NULL);
            return;
        }
    }
}
function update_document_api() {
    global $lang;
    api_rbac_require('governance', $lang['NoPermissionForGovernance']);
    api_rbac_require('modify_documentation', $lang['NoModifyDocumentationPermission']);
    $id                         = $_POST['document_id'];
    $updater                    = (int)$_SESSION['uid'];
    $document_type              = $_POST['document_type'];
    $document_name              = $_POST['document_name'];
    $framework_ids              = empty($_POST['framework_ids']) ? [] : $_POST['framework_ids'];
    $control_ids                = empty($_POST['control_ids']) ? [] : $_POST['control_ids'];
    $parent                     = (int)$_POST['parent'];
    $status                     = $_POST['status'];
    $creation_date              = get_standard_date_from_default_format($_POST['creation_date']);
    $creation_date              = ($creation_date && $creation_date!="0000-00-00") ? $creation_date : date("Y-m-d");
    $last_review_date           = get_standard_date_from_default_format($_POST['last_review_date']);
    $review_frequency           = (int)$_POST['review_frequency'];
    $next_review_date           = get_standard_date_from_default_format($_POST['next_review_date']);
    $approval_date              = get_standard_date_from_default_format($_POST['approval_date']);
    $document_owner             = (int)$_POST['document_owner'];
    $additional_stakeholders    = empty($_POST['additional_stakeholders']) ? [] : $_POST['additional_stakeholders'];
    $approver                   = (int)$_POST['approver'];
    $team_ids                   = empty($_POST['team_ids']) ? [] : $_POST['team_ids'];

    // Check if the document name is null
    if (!$document_type || !$document_name)
    {
        // Display an alert
        set_alert(true, "bad", "The document name cannot be empty.");
        json_response(400, get_alert(true), NULL);
        return;
    }
    // Otherwise
    else
    {
        // Update document
        $result = update_document($id, $updater, $document_type, $document_name, implode(',', $control_ids), implode(',', $framework_ids), $parent, $status, $creation_date, $last_review_date, $review_frequency, $next_review_date, $approval_date, $document_owner, implode(',', $additional_stakeholders), $approver, implode(',', $team_ids));
        if($result)
        {
            // Display an alert
            set_alert(true, "good", $lang['DocumentUpdated']);
            json_response(200, get_alert(true), array('type' => $document_type));
            return;
        } else {
            set_alert(true, "bad", $lang['FailedToUpdateItem']);
            json_response(400, get_alert(true), NULL);
            return;

        }
    }
}
function delete_document_api() {
    global $lang;
    api_rbac_require('governance', $lang['NoPermissionForGovernance']);
    api_rbac_require('delete_documentation', $lang['NoDeleteDocumentationPermission']);
    $id             = $_POST['document_id'];
    $version        = $_POST['version'];
    $document_type  = $_POST['document_type'];
    if($result = delete_document($id, $version)){
        set_alert(true, "good", $lang['DocumentDeleted']);
        json_response(200, get_alert(true), array('type' => $document_type));
    } else {
        json_response(400, get_alert(true), NULL);
    }
    return;
}
function create_exception_api() {

    global $lang;

    api_rbac_require('governance', $lang['NoPermissionForGovernance']);
    api_rbac_require('create_exception', $lang['NoPermissionForExceptionCreate']);

    ##Checking required parameters##
    ################################
    if (empty($_POST['name']) || !trim($_POST['name'])) {
        set_alert(true, "bad", $lang['YouNeedToSpecifyANameParameter']);

        // Return a JSON response
        json_response(400, get_alert(true), NULL);
        return;
    } elseif (empty($_POST['owner']) || !ctype_digit($_POST['owner']) || !get_user_by_id((int)$_POST['owner'])) {
        set_alert(true, "bad", $lang['YouNeedToSpecifyTheOwnerParameter']);

        // Return a JSON response
        json_response(400, get_alert(true), NULL);
        return;
    }

    $policy = isset($_POST['policy']) && ctype_digit($_POST['policy']) ? (int)$_POST['policy'] : false;
    $framework = isset($_POST['framework']) && ctype_digit($_POST['framework']) ? (int)$_POST['framework'] : 0;
    $control = isset($_POST['control']) && ctype_digit($_POST['control']) ? (int)$_POST['control'] : false;

    //You have to choose a policy or a control, you can't choose both
    if (!($policy xor $control)) {
        set_alert(true, "bad", $lang['ChooseAPolicyOrControl']);

        // Return a JSON response
        json_response(400, get_alert(true), NULL);
        return;
    }

    $name = $_POST['name'];
    $status = (int)$_POST['document_exceptions_status'];
    $owner = (int)$_POST['owner'];
    $additional_stakeholders = empty($_POST['additional_stakeholders']) ? "" : implode(",", $_POST['additional_stakeholders']);
    $associated_risks = empty($_POST['associated_risks']) ? "" : implode(",", $_POST['associated_risks']);
    $review_frequency = !empty($_POST['review_frequency']) ? $_POST['review_frequency'] : 0;
    $description = purify_html($_POST['description']);
    $justification = purify_html($_POST['justification']);

    ##Checking if non-required parameters have valid values##
    #########################################################
    if ($review_frequency < 0) {
        set_alert(true, "bad", $lang['InvalidReviewFrequency']);

        json_response(400, get_alert(true), NULL);
        return;
    }

    $today_dt = strtotime(date('Ymd'));
    $creation_date = get_standard_date_from_default_format($_POST['creation_date']);

    if (!$creation_date || $creation_date === "0000-00-00")
        $creation_date = date('Y-m-d');
    else {
        if (strtotime($creation_date) > $today_dt) {
            set_alert(true, "bad", $lang['InvalidCreationDate']);

            json_response(400, get_alert(true), NULL);
            return;
        }
    }

    //calculate next review date
    $next_review_date = get_standard_date_from_default_format($_POST['next_review_date']);
    if (!$next_review_date || $next_review_date === "0000-00-00") {
        $next_review_date = strtotime($creation_date) + ($review_frequency * 24 * 3600);
        if ($next_review_date < $today_dt) {
            $next_review_date = $today_dt;
        }
        $next_review_date = date('Y-m-d', $next_review_date);
    } elseif (strtotime($next_review_date) < $today_dt) {
        set_alert(true, "bad", $lang['InvalidNextReviewDate']);

        json_response(400, get_alert(true), NULL);
        return;
    }

    $approval_date = get_standard_date_from_default_format($_POST['approval_date']);
    $approver = (ctype_digit($_POST['approver']) && get_user_by_id((int)$_POST['approver'])) ? (int)$_POST['approver'] : false;
    $approved = false;
    if ($approval_date && $approval_date !== "0000-00-00") {
        if (strtotime($approval_date) > $today_dt) {
            set_alert(true, "bad", $lang['InvalidApprovalDate']);

            json_response(400, get_alert(true), NULL);
            return;
        }
        //Can only be approved if the user has the approve_exception permission
        $approved = boolval($approver) && api_rbac_can('approve_exception');
    }

    // Approval Date can't be before the Creation Date
    if ($approval_date !== "0000-00-00" && strtotime($approval_date) < strtotime($creation_date)) {
        set_alert(true, "bad", $lang['InvalidApprovalDateCreationDateOrder']);
        json_response(400, get_alert(true), NULL);
        return;
    }

    try {
        $id = create_exception($name, $status, $policy, $framework, $control, $owner, $additional_stakeholders, $creation_date, $review_frequency, $next_review_date, $approval_date, $approver, $approved, $description, $justification, $associated_risks);
    } catch(Exception $e) {
        error_log($e);
        set_alert(true, "bad", $lang['ThereWasAProblemCreatingTheException']);
        json_response(400, get_alert(true), NULL);
        return;
    }
    // If success for create
    if($id){
        set_alert(true, "good", $lang['ExceptionWasCreatedSuccessfully']);

        //returning the created exception's type
        //the returned data is needed to know what tabs to refresh
        json_response(200, get_alert(true), array('approved' => $approved, 'type' => $policy ? "policy" : "control"));
    }
    // If failed for update
    else{
        set_alert(true, "bad", $lang['ThereWasAProblemCreatingTheException']);
        json_response(400, get_alert(true), NULL);
    }
}

function update_exception_api() {

    global $lang;

    api_rbac_require('governance', $lang['NoPermissionForGovernance']);
    api_rbac_require('update_exception', $lang['NoPermissionForExceptionUpdate']);

    ##Checking required parameters##
    ################################
    if (empty($_POST['exception_id']) || !ctype_digit($_POST['exception_id'])) {
        set_alert(true, "bad", $lang['YouNeedToSpecifyAnIdParameter']);

        // Return a JSON response
        json_response(400, get_alert(true), NULL);
        return;
    } elseif (empty($_POST['name']) || !trim($_POST['name'])) {
        set_alert(true, "bad", $lang['YouNeedToSpecifyANameParameter']);

        // Return a JSON response
        json_response(400, get_alert(true), NULL);
        return;
    } elseif (empty($_POST['owner']) || !ctype_digit($_POST['owner']) || !get_user_by_id((int)$_POST['owner'])) {
        set_alert(true, "bad", $lang['YouNeedToSpecifyTheOwnerParameter']);

        // Return a JSON response
        json_response(400, get_alert(true), NULL);
        return;
    }

    $policy = isset($_POST['policy']) && ctype_digit($_POST['policy']) ? (int)$_POST['policy'] : false;
    $framework = isset($_POST['framework']) && ctype_digit($_POST['framework']) ? (int)$_POST['framework'] : 0;
    $control = isset($_POST['control']) && ctype_digit($_POST['control']) ? (int)$_POST['control'] : false;

    //You have to choose a policy or a control, you can't choose both
    if (!($policy xor $control)) {
        set_alert(true, "bad", $lang['ChooseAPolicyOrControl']);

        // Return a JSON response
        json_response(400, get_alert(true), NULL);
        return;
    }

    $id = (int)$_POST['exception_id'];
    $name = $_POST['name'];
    $status = (int)$_POST['document_exceptions_status'];
    $owner = (int)$_POST['owner'];
    $additional_stakeholders = empty($_POST['additional_stakeholders']) ? "" : implode(",", $_POST['additional_stakeholders']);
    $associated_risks = empty($_POST['associated_risks']) ? "" : implode(",", $_POST['associated_risks']);
    $review_frequency = !empty($_POST['review_frequency']) ? $_POST['review_frequency'] : 0;
    $description = purify_html($_POST['description']);
    $justification = purify_html($_POST['justification']);

    ##Checking if non-required parameters have valid values##
    #########################################################
    if ($review_frequency < 0) {
        set_alert(true, "bad", $lang['InvalidReviewFrequency']);

        json_response(400, get_alert(true), NULL);
        return;
    }

    $today_dt = strtotime(date('Ymd'));
    $creation_date = get_standard_date_from_default_format($_POST['creation_date']);

    if (!$creation_date || $creation_date === "0000-00-00")
        $creation_date = date('Y-m-d');
    else {
        if (strtotime($creation_date) > $today_dt) {
            set_alert(true, "bad", $lang['InvalidCreationDate']);

            json_response(400, get_alert(true), NULL);
            return;
        }
    }

    //calculate next review date
    $next_review_date = get_standard_date_from_default_format($_POST['next_review_date']);
    if (!$next_review_date || $next_review_date === "0000-00-00") {
        $next_review_date = strtotime($creation_date) + ($review_frequency * 24 * 3600);
        if ($next_review_date < $today_dt) {
            $next_review_date = $today_dt;
        }
        $next_review_date = date('Y-m-d', $next_review_date);
    } elseif (strtotime($next_review_date) < $today_dt) {
        set_alert(true, "bad", $lang['InvalidNextReviewDate']);

        json_response(400, get_alert(true), NULL);
        return;
    }

    $approved_original = !empty($_POST['approved_original']);
    $approval_date = get_standard_date_from_default_format($_POST['approval_date']);
    $approver = (ctype_digit($_POST['approver']) && get_user_by_id((int)$_POST['approver'])) ? (int)$_POST['approver'] : false;
    $approved = false;
    if ($approval_date && $approval_date !== "0000-00-00") {
        if (strtotime($approval_date) > $today_dt) {
            set_alert(true, "bad", $lang['InvalidApprovalDate']);

            json_response(400, get_alert(true), NULL);
            return;
        }

        //Can only be approved if the user has the approve_exception permission
        $approved = boolval($approver) && api_rbac_can('approve_exception');
    }

    if ($approved && get_setting('exception_update_resets_approval')) {
        $approved = false;
    }

    // Approval Date can't be before the Creation Date
    if ($approval_date !== "0000-00-00" && strtotime($approval_date) < strtotime($creation_date)) {
        set_alert(true, "bad", $lang['InvalidApprovalDateCreationDateOrder']);
        json_response(400, get_alert(true), NULL);
        return;
    }

    try {
        $result = update_exception(
            $name,
            $status,
            $policy,
            $framework,
            $control,
            $owner,
            $additional_stakeholders,
            $creation_date,
            $review_frequency,
            $next_review_date,
            $approval_date,
            $approver,
            $approved,
            $description,
            $justification,
            $associated_risks,
            $id);

    } catch(Exception $e) {
        error_log($e);
        set_alert(true, "bad", $lang['ThereWasAProblemUpdatingTheException']);
        json_response(400, get_alert(true), NULL);
        return;
    }
    if($result){
        set_alert(true, "good", $lang['ExceptionWasUpdatedSuccessfully']);

        //returning the created exception's type
        //the returned data is needed to know what tabs to refresh
        json_response(200, get_alert(true), array('approved' => $approved_original, 'type' => $policy ? "policy" : "control"));
        return;
    }
    else{
        set_alert(true, "bad", $lang['ThereWasAProblemUpdatingTheException']);
        json_response(400, get_alert(true), NULL);
    }
}

function approve_exception_api() {

    global $lang;

    api_rbac_require('governance', $lang['NoPermissionForGovernance']);
    api_rbac_require('approve_exception', $lang['NoPermissionForExceptionApprove']);

    // If the id is not sent
    if (empty($_POST['exception_id']) || !ctype_digit($_POST['exception_id'])) {
        set_alert(true, "bad", $lang['YouNeedToSpecifyAnIdParameter']);

        // Return a JSON response
        json_response(400, get_alert(true), NULL);
        return;
    }else {
        $id = (int)$_POST['exception_id'];

        approve_exception($id);

        set_alert(true, "good", $lang['ExceptionWasApprovedSuccessfully']);
        json_response(200, get_alert(true), null);
    }
}

function delete_exception_api() {

    global $lang;

    api_rbac_require('governance', $lang['NoPermissionForGovernance']);
    api_rbac_require('delete_exception', $lang['NoPermissionForExceptionDelete']);

    // If the id is not sent
    if (empty($_POST['exception_id']) || !ctype_digit($_POST['exception_id'])) {
        set_alert(true, "bad", $lang['YouNeedToSpecifyAnIdParameter']);

        // Return a JSON response
        json_response(400, get_alert(true), NULL);
        return;
    }else {
        $id = (int)$_POST['exception_id'];

        delete_exception($id);

        set_alert(true, "good", $lang['ExceptionWasDeletedSuccessfully']);
        json_response(200, get_alert(true), null);
    }
}

function batch_delete_exception_api() {

    global $lang;

    api_rbac_require('governance', $lang['NoPermissionForGovernance']);
    api_rbac_require('delete_exception', $lang['NoPermissionForExceptionDelete']);

    // If the id is not sent
    if (empty($_POST['parent_id']) || !ctype_digit($_POST['parent_id'])) {
        set_alert(true, "bad", $lang['YouNeedToSpecifyAnIdParameter']);

        // Return a JSON response
        json_response(400, get_alert(true), NULL);
        return;
    }elseif (empty($_POST['type']) || !trim($_POST['type']) || !in_array($_POST['type'], ['policy', 'control'])) {
        set_alert(true, "bad", $lang['YouNeedToSpecifyATypeParameter']);

        json_response(400, get_alert(true), NULL);
        return;
    }else {

        $approved = !empty($_POST['approved']);
        $type = $_POST['type'];

        batch_delete_exception((int)$_POST['parent_id'], $type, $approved);

        set_alert(true, "good", $lang['ExceptionsWereDeletedSuccessfully_' . $type]);
        json_response(200, get_alert(true), null);
    }
}

/******************************************
 * FUNCTION: GET EXCEPTIONS AUDIT LOG API *
 ******************************************/
function get_exceptions_audit_log_api() 
{

    global $lang, $escaper;

    api_rbac_require('governance', $lang['NoPermissionForGovernance']);
    api_rbac_require('view_exception', $lang['NoPermissionForExceptionView']);

    $days = !empty($_GET['days']) && ctype_digit($_GET['days']) ? (int)$_GET['days'] : 7;

    if ($days < 0)
        $days = 7;

    json_response(200, null, array_map(function($log) use ($escaper) {
            return array(
                'timestamp' => date(get_default_datetime_format("g:i A T"), strtotime($log['timestamp'])),
                'message' => $escaper->purifyHtml(try_decrypt($log['message']))
            );
        }, get_exceptions_audit_log($days))
    );
}

/*******************************
 * FUNCTION: GET AUDIT LOG API *
 *******************************/
function get_audit_logs_api() 
{
    global $escaper, $lang;

    api_guard_system_admin();

    $days = get_param("get", "days", 7);
        $log_type = get_param("get", "log_type", NULL);
        
        // If log_type is string, try to make array by comman and trim all values
        if($log_type)
        {
            $log_type = str_getcsv($log_type);
        }
        else
        {
            $log_type = NULL;
        }

        json_response(200, null, array_map(function($log) {
                return array(
                    'timestamp' => date(get_default_datetime_format("g:i A T"), strtotime($log['timestamp'])),
                    'username' => $log['user_fullname'],
                    'message' => $log['message']
                );
            }, get_audit_trail(NULL, $days, $log_type))
        );

        return;
}

function get_asset_options() {

    global $lang;

    api_rbac_require('asset', $lang['NoPermissionForAsset']);

    $data = get_entered_assets(!isset($_GET['verified']) ? null : boolval($_GET['verified']));

    // To get the id and name from the assets
    $data = array_map(
        function($element){
            global $escaper;
            return array(
                'id' => $element['id'],
                'name' => $escaper->escapeHtml(try_decrypt($element['name']))
            );
        }, $data
    );
    json_response(200, null, $data);
}

function asset_group_tree() {

    global $lang, $escaper;

    api_rbac_require('asset', $lang['NoPermissionForAsset']);

    if (!isset($_GET['page']) || !isset($_GET['rows'])) {
        set_alert(true, "bad", $lang['TreegridMissingRequiredParameters']);
        json_response(400, get_alert(true), NULL);
        return;
    }

    $id = isset($_GET['id']) && !empty($_GET['id']) && ctype_digit($_GET['id']) ? (int)$_GET['id'] : false;

    $page = isset($_GET['page']) ? (int)$_GET['page'] : 1;
    $rows = isset($_GET['rows']) ? (int)$_GET['rows'] : 10;
    $offset = ($page-1)*$rows;

    // Parent items
    if ($id === false) {
        $data = get_asset_groups_for_treegrid($offset, $rows);
        json_response(200, get_alert(true), $data);
    } else { // The children
        $data = get_assets_of_asset_group_for_treegrid($id);
        json_response(200, get_alert(true), $data);
    }
}

function asset_group_info()
{
    global $lang, $escaper;

    api_rbac_require('asset', $lang['NoPermissionForAsset']);

    if (empty($_GET['id']) || !ctype_digit($_GET['id'])) {
        set_alert(true, "bad", $lang['YouNeedToSpecifyAnIdParameter']);
        json_response(400, get_alert(true), NULL);
        return;
    }
    
    try {
        $group = get_asset_group((int)$_GET['id']);
        $group['name'] = $group['name'];
        
        foreach ($group['selected_assets'] as &$selected_asset)
        {
            $selected_asset['name'] = $escaper->escapeHtml($selected_asset['name']);
        }

        foreach ($group['available_assets'] as &$available_asset)
        {
            $available_asset['name'] = $escaper->escapeHtml($available_asset['name']);
        }

        json_response(200, null, $group);
        return;
    } catch(Exception $e) {
        error_log($e);
        set_alert(true, "bad", $lang['ThereWasAProblemGettingTheAssetGroup']);
        json_response(400, get_alert(true), NULL);
        return;
    }
}

function asset_group_create()
{
    global $lang;

    api_rbac_require('asset', $lang['NoPermissionForAsset']);

    if (empty($_POST['name'])) {
        set_alert(true, "bad", $lang['YouNeedToSpecifyANameParameter']);
        json_response(400, get_alert(true), NULL);
        return;
    }

    $name = $_POST['name'];
    $selected_assets = empty($_POST['selected_assets']) ? [] : $_POST['selected_assets'];

    if (get_value_by_name('asset_groups', $name)) {
        set_alert(true, "bad", $lang['AssetGroupNameAlreadyInUse']);
        json_response(400, get_alert(true), NULL);
        return;
    }
    
    try {
        $id = create_asset_group($name, $selected_assets);
    } catch(Exception $e) {
        error_log($e);
        $id = false;
    }

    if ($id) {
        set_alert(true, "good", $lang['AssetGroupCreatedSuccessfully']);
        json_response(200, get_alert(true), null);
        return;
    } else {
        set_alert(true, "bad", $lang['ThereWasAProblemCreatingTheAssetGroup']);
        json_response(400, get_alert(true), NULL);
        return;
    }
}

function asset_group_update()
{
    global $lang;

    api_rbac_require('asset', $lang['NoPermissionForAsset']);

    if (empty($_POST['asset_group_id']) || !ctype_digit($_POST['asset_group_id'])) {
        set_alert(true, "bad", $lang['YouNeedToSpecifyAnIdParameter']);
        json_response(400, get_alert(true), NULL);
        return;
    } elseif (empty($_POST['name'])) {
        set_alert(true, "bad", $lang['YouNeedToSpecifyANameParameter']);
        json_response(400, get_alert(true), NULL);
        return;
    }

    $id = (int)$_POST['asset_group_id'];
    $name = $_POST['name'];
    $selected_assets = empty($_POST['selected_assets']) ? [] : $_POST['selected_assets'];

    $id_check = get_value_by_name('asset_groups', $name);
    if ($id_check != $id && $id_check !== null) {
        set_alert(true, "bad", $lang['AssetGroupNameAlreadyInUse']);
        json_response(400, get_alert(true), NULL);
        return;
    }
    
    try {
        update_asset_group($id, $name, $selected_assets);
    } catch(Exception $e) {
        error_log($e);
        set_alert(true, "bad", $lang['ThereWasAProblemUpdatingTheAssetGroup']);
        json_response(400, get_alert(true), NULL);
        return;
    }

    set_alert(true, "good", $lang['AssetGroupUpdatedSuccessfully']);
    json_response(200, get_alert(true), null);
}

function asset_group_delete()
{
    global $lang;

    api_rbac_require('asset', $lang['NoPermissionForAsset']);

    if (empty($_POST['asset_group_id']) || !ctype_digit($_POST['asset_group_id'])) {
        set_alert(true, "bad", $lang['YouNeedToSpecifyAnIdParameter']);
        json_response(400, get_alert(true), NULL);
        return;
    }

    try {
        $deleted = delete_asset_group((int)$_POST['asset_group_id']);
    } catch(Exception $e) {
        error_log($e);
        $deleted = false;
    }

    if (!$deleted) {
        set_alert(true, "bad", $lang['ThereWasAProblemDeletingTheAssetGroup']);
        json_response(400, get_alert(true), NULL);
        return;
    }
    
    set_alert(true, "good", $lang['AssetGroupDeletedSuccessfully']);
    json_response(200, get_alert(true), null);
}

function asset_group_remove_asset()
{
    global $lang;

    api_rbac_require('asset', $lang['NoPermissionForAsset']);

    if (empty($_POST['asset_group_id']) || !ctype_digit($_POST['asset_group_id'])
            || empty($_POST['asset_id']) || !ctype_digit($_POST['asset_id'])) {
        set_alert(true, "bad", $lang['YouNeedToSpecifyAnIdParameter']);
        json_response(400, get_alert(true), NULL);
        return;
    }

    try {
        $removed = remove_asset_from_asset_group((int)$_POST['asset_id'], (int)$_POST['asset_group_id']);
    } catch(Exception $e) {
        error_log($e);
        $removed = false;
    }

    if (!$removed) {
        set_alert(true, "bad", $lang['ThereWasAProblemRemovingTheAssetFromAssetGroup']);
        json_response(400, get_alert(true), NULL);
        return;
    }
    
    set_alert(true, "good", $lang['AssetRemovedFromAssetGroupSuccessfully']);
    json_response(200, get_alert(true), null);
}

function get_asset_group_options() {

    global $lang;

    api_rbac_require_any(
        ['asset', 'assessments', 'riskmanagement', 'im_incidents'],
        $lang['NoPermissionForAssetAssetGroupList']
    );

    $id = isset($_GET['id']) && ctype_digit($_GET['id']) ? (int)$_GET['id'] : null;
        $type = isset($_GET['type']) ? $_GET['type'] : null;
        $selected_only = isset($_GET['selected_only']) ? $_GET['selected_only'] : false;
        json_response(200, null, get_assets_and_asset_groups_of_type($id, $type, $selected_only));
}
function get_asset_group_options_by_control() {

    global $lang;

    api_rbac_require_any(
        ['asset', 'governance'],
        $lang['NoPermissionForAssetAssetGroupList']
    );

    $control_id = isset($_GET['control_id']) ? (int)$_GET['control_id'] : false;
        $control_maturity = isset($_GET['control_maturity']) ? (int)$_GET['control_maturity'] : false;
        json_response(200, null, get_assets_and_asset_groups_by_control_for_dropdown($control_id, $control_maturity));
}
function get_asset_group_options_noauth() {
    if (get_setting("ASSESSMENT_ASSET_SHOW_AVAILABLE") && check_questionnaire_get_token()) {
        json_response(200, null, get_assets_and_asset_groups_of_type());
        return;
    }

    api_rbac_require('asset');
    json_response(200, null, get_assets_and_asset_groups_of_type());
}

/*************************************
 * FUNCTION: SAVE DYNAMIC SELECTIONS *
 *************************************/
function saveDynamicSelectionsForm()
{
    global $lang, $escaper;

    api_guard_my_risk_views();

    $type = get_param("post", "type");
    $name = get_param("post", "name");

    // If the id is not sent
    if (!$type || !$name)
    {
        set_alert(true, "bad", $escaper->escapeHtml($lang['ThereAreRequiredFields']));

        // Return a JSON response
        json_response(400, get_alert(true), NULL);
    }
    
    // Check if this name already existing
    if(check_exisiting_dynamic_selection_name($_SESSION['uid'], $name))
    {
        set_alert(true, "bad", $lang['TheNameAlreadyExists']);
        json_response(400, get_alert(true), []);
    }
    else
    {
        $custom_display_settings = get_param("post", "columns");
        $custom_selection_settings = get_param("post", "selects");
        $custom_column_filters = get_param("post", "columnFilters");
        $id = save_dynamic_selections($type, $name, $custom_display_settings, $custom_selection_settings,$custom_column_filters);

        $saved_selection = get_dynamic_saved_selection($id);
        if ($saved_selection) {
            set_alert(true, "good", $lang['SavedSuccess']);
            json_response(200, get_alert(true), ['value' => $id, 'name' => $saved_selection['name'], 'type' => $saved_selection['type']]);
        }
    }
    set_alert(true, "bad", $lang['SelectionSaveFailed']);
    json_response(400, get_alert(true), []);
}

/**************************************
 * FUNCTION: DELETE DYNAMIC SELECTION *
 **************************************/
function deleteDynamicSelectionForm()
{
    global $lang, $escaper;

    api_guard_my_risk_views();

    $id = get_param("post", "id");

    // If the id is not sent
    if (!$id) {
        set_alert(true, "bad", $lang['ThereAreRequiredFields']);

        // Return a JSON response
        json_response(400, get_alert(true), NULL);
    }

    // Get the selection data so we can check if the user has the permission to delete the saved selection
    $selection = get_dynamic_saved_selection($id);

    if ((int) ($selection['user_id'] ?? 0) !== api_rbac_user_id()) {
        api_rbac_require('system_admin', 'Forbidden: cannot delete another user\'s saved selection');
    }

    delete_dynamic_selection($id);

        // Not returning the alert on purpose because the UI logic is refreshing the page and if we user get_alert() here
        // then it'll remove it from the session and won't be displayed after the reload
    set_alert(true, "good", $lang['DeletedSuccess']);
    json_response(200, null, null);
}

/****************************************
 * FUNCTION: REPORTS - RISK APPETITE    *
 ****************************************/
function appetite_report_api()
{
    global $lang, $escaper;

    api_guard_my_risk_views();

    // If the type are not sent
    if (!isset($_GET['type'])) {
        json_response(400, $lang['YouNeedToSpecifyATypeParameter'], NULL);
    } else {
        $type = $_GET['type'];

        if (!in_array($type, ['in', 'out', 'all'])) {
            json_response(400, $lang['YouNeedToSpecifyATypeParameter'], NULL);
        } else {
            $start = (isset($_GET['start']) && $_GET['start']) ? (int)$_GET['start'] : 0;
            $length = (isset($_GET['length']) && $_GET['length']) ? (int)$_GET['length'] : 10;

            $draw = isset($_GET['draw']) ? $escaper->escapeHtml($_GET['draw']) : 1;

            // DataTables "order" defaults to the UI default sort (Inherent risk, desc) when omitted.
            $orderColumn = isset($_GET['order'][0]['column']) ? (int)$_GET['order'][0]['column'] : 2;
            $orderDir = (isset($_GET['order'][0]['dir']) && strtolower($_GET['order'][0]['dir']) == "asc") ? "asc" : "desc";
            $column_filters = [];
            $columns = isset($_GET['columns']) && is_array($_GET['columns']) ? $_GET['columns'] : [];
            for ( $i=0 ; $i<count($columns) ; $i++ ) {
                if ( isset($columns[$i]) && isset($columns[$i]['searchable']) && $columns[$i]['searchable'] == "true" && isset($columns[$i]['search']['value']) && $columns[$i]['search']['value'] != '' ) {
                    $column_filters[$columns[$i]['name']] = $columns[$i]['search']['value'];
                }
            }

            // Query the risks
            $data = get_risks_by_appetite($type, $start, $length, $orderColumn, $orderDir, $column_filters);

            if (!function_exists('risk_calculation_prefetch_ssot_bulk')) {
                require_once realpath(__DIR__ . '/risk_calculation.php');
            }
            $ssot_bulk_appetite = risk_calculation_prefetch_ssot_bulk($data['data']);

            $rows = array();
            foreach($data['data'] as $risk){
                $scoring = resolve_risk_datatable_scoring_row($risk, $ssot_bulk_appetite);
                $scoring_row = $scoring['row'];
                $inherent_cell = render_risk_datatable_scoring_cell_html($scoring_row, 'inherent', $scoring);
                $current_cell = render_risk_datatable_scoring_cell_html($scoring_row, 'current', $scoring);
                $target_cell = render_risk_datatable_scoring_cell_html($scoring_row, 'target', $scoring);

                if ($type === 'all') {
                    $rows[] = array(
                        render_risk_link($risk['id'], $risk, '', 'open-in-new-tab', true, false),
                        $escaper->escapeHtml($risk['subject']),
                        $inherent_cell,
                        $current_cell,
                        $target_cell,
                        $escaper->escapeHtml(localize_dashboard_chart_label((string)($risk['risk_status'] ?? ''))),
                        $escaper->escapeHtml($risk['risk_owner'] ?? ''),
                        $escaper->escapeHtml($risk['risk_team'] ?? ''),
                        $escaper->escapeHtml((string)($risk['submission_date'] ?? ''))
                    );
                } else {
                    $rows[] = array(
                        render_risk_link($risk['id'], $risk, '', 'open-in-new-tab', true, false),
                        $escaper->escapeHtml($risk['subject']),
                        $inherent_cell,
                        $current_cell,
                        $target_cell
                    );
                }
            }

            $result = array(
                'draw' => $draw,
                'data' => $rows,
                'recordsTotal' => $data['recordsTotal'],
                'recordsFiltered' => $data['recordsTotal'],
            );

            echo json_encode($result);
            exit;
        }
    }
}

/****************************************
 * FUNCTION: REPORTS - TEAMS AND USERS  *
 ****************************************/
function user_management_reports_api() {
    
    global $lang, $escaper;
    
    api_guard_system_admin();

    if (!isset($_POST['type'])) {
        json_response(400, $lang['YouNeedToSpecifyATypeParameter'], NULL);
    } else {
        $type = $_POST['type'];
        
        if (!in_array($type, ['users_of_teams', 'teams_of_users', 'users_of_permissions', 'permissions_of_users', 'users_of_roles'])) {
            json_response(400, $lang['YouNeedToSpecifyATypeParameter'], NULL);
        } else {
            $start = (isset($_POST['start']) && $_POST['start']) ? (int)$_POST['start'] : 0;
            $length = (isset($_POST['length']) && $_POST['length']) ? (int)$_POST['length'] : 10;
            
            $draw = $escaper->escapeHtml($_POST['draw']);
            
            $orderColumn = (int)$_POST['order'][0]['column'];
            $orderDir = strtolower($_POST['order'][0]['dir']) == "asc" ? "asc" : "desc";

            // Sanitizing filter input data
            if (isset($_POST['columnFilters']) && $_POST['columnFilters'] && is_array($_POST['columnFilters'])) {
                
                $columnFilters = $_POST['columnFilters'];
                // $_POST['columnFilters'] is a multi-level associative array and have to sanitize the values in the inner array
                // So we're iterating through all the filters
                array_walk($columnFilters, function($filters, $key) {return array_map('intval', $filters);});
            } else {
                $columnFilters = [];
            }

            // These types require team separation to be activated
            if (in_array($type, ['users_of_teams', 'teams_of_users'])) {
                
                if (!team_separation_extra()) {
                    json_response(400, $lang['YouNeedTeamSeparationEnabled'], NULL);
                    return;
                }
                
                require_once(realpath(__DIR__ . '/../extras/separation/index.php'));
                
                $results = get_user_management_reports_report_data_separation($type, 'normal', $start, $length, $orderColumn, $orderDir, $columnFilters);
            } else {
                // In this case we're doing the sorting and the paging from the PHP code as the column we can sort by is not the same as in the database
                // so sorting and paging gives wrong results if done by the query
                if ($type === 'users_of_permissions') {
                    $results = get_user_management_reports_report_data($type, 'normal', 0, -1, $orderColumn, $orderDir, $columnFilters);
                } else {
                    $results = get_user_management_reports_report_data($type, 'normal', $start, $length, $orderColumn, $orderDir, $columnFilters);
                }
            }

            $rows = array();
            foreach($results['data'] as $data) {
                if ($type === 'users_of_teams') {
                    $rows[] = array(
                        $escaper->escapeHtml($data['name']),
                        $escaper->escapeHtml($data['users'])
                    );
                } elseif ($type === 'teams_of_users') {
                    $rows[] = array(
                        $escaper->escapeHtml($data['name']),
                        $escaper->escapeHtml($data['username']),
                        $escaper->escapeHtml($lang[$data['status'] ? 'Enabled' : 'Disabled']),
                        $escaper->escapeHtml($data['teams'])
                    );
                } elseif ($type === "users_of_permissions") {
                    $rows[] = array(
                        $data['name'] ? $escaper->escapeHtml($data['name']) : "",
                        $escaper->escapeHtml($data['users'])
                    );
                } elseif ($type === "permissions_of_users") {
                    $rows[] = array(
                        $escaper->escapeHtml($data['name']),
                        $escaper->escapeHtml($data['username']),
                        $escaper->escapeHtml($lang[$data['status'] ? 'Enabled' : 'Disabled']),
                        $escaper->escapeHtml($data['permissions'])
                    );
                } elseif ($type === "users_of_roles") {
                    $rows[] = array(
                        $escaper->escapeHtml($data['name']),
                        $escaper->escapeHtml($data['users'])
                    );
                }
            }
            
            if ($type === 'users_of_permissions') {
                // Sorting
                $orderDir = strtoupper($orderDir);
                usort($rows, function($a, $b) use ($orderDir) {
                    $cmp = strcmp($a[0], $b[0]);
                    return $orderDir === 'ASC' ? $cmp : $cmp * -1;
                });
                
                //Paging
                if ($length != -1) { // if not all result is requested
                    $rows = array_slice($rows, $start, $length);
                }
            }

            $result = array(
                'draw' => $draw,
                'data' => $rows,
                'recordsTotal' => $results['recordsTotal'],
                'recordsFiltered' => $results['recordsTotal'],
            );
            
            echo json_encode($result);
            exit;
        }
    }
}

/************************************************************
 * FUNCTION: USER MANAGEMENT REPORTS - UNIQUE COLUMN DATA   *
 * Function to get the data for the column filters.         *
 * Only getting the items that could produce valid results. *
 ************************************************************/
function user_management_reports_unique_column_data_api() {
    
    global $lang, $escaper;

    api_guard_system_admin();

    if (!isset($_GET['type'])) {
        json_response(400, $lang['YouNeedToSpecifyATypeParameter'], NULL);
    } else {
        $type = $_GET['type'];
        
        if (!in_array($type, ['users_of_teams', 'teams_of_users', 'users_of_permissions', 'permissions_of_users', 'users_of_roles'])) {
            json_response(400, $lang['YouNeedToSpecifyATypeParameter'], NULL);
        } else {
            
            // These types require team separation to be activated
            if (in_array($type, ['users_of_teams', 'teams_of_users'])) {
                
                if (!team_separation_extra()) {
                    json_response(400, $lang['YouNeedTeamSeparationEnabled'], NULL);
                    return;
                }
                
                require_once(realpath(__DIR__ . '/../extras/separation/index.php'));
                
                // get the report data in 'full' mode that's returning the ids of the items
                $results = get_user_management_reports_report_data_separation($type, 'full', 0, -1, 0, 'asc', []);
            } else {
                // get the report data in 'full' mode that's returning the ids of the items
                $results = get_user_management_reports_report_data($type, 'full', 0, -1, 0, 'asc', []);
            }
            
            $unique_data = [];
            
            if ($type === 'users_of_teams') {
                $unique_keys['teams'] = [];
                $unique_keys['users'] = [];
                
                $unique_data['teams'] = [];
                $unique_data['users'] = [];
                
                foreach($results as $data){
                    
                    if ($data['value'] && !in_array($data['value'], $unique_keys['teams'])) {
                        $unique_data['teams'][] = array('value' => $escaper->escapeHtml($data['value']), 'text' => $escaper->escapeHtml($data['name']));
                        $unique_keys['teams'][] = $data['value'];
                    }
                    
                    foreach(json_decode($data['users'], true) as $user) {
                        if (!in_array($user['value'], $unique_keys['users'])) {
                            $unique_data['users'][] = array('value' => $escaper->escapeHtml($user['value']), 'text' => $escaper->escapeHtml($user['name']));
                            $unique_keys['users'][] = $user['value'];
                        }
                    }
                }
            } elseif ($type === "teams_of_users") {
                $unique_keys['users'] = [];
                $unique_keys['statuses'] = [];
                $unique_keys['teams'] = [];
                
                $unique_data['users'] = [];
                $unique_data['usernames'] = [];
                $unique_data['statuses'] = [];
                $unique_data['teams'] = [];
                
                foreach($results as $data){
                    
                    if (!in_array($data['value'], $unique_keys['users'])) {
                        $unique_data['users'][] = array('value' => $escaper->escapeHtml($data['value']), 'text' => $escaper->escapeHtml($data['name']));
                        $unique_data['usernames'][] = array('value' => $escaper->escapeHtml($data['value']), 'text' => $escaper->escapeHtml($data['username']));
                        $unique_keys['users'][] = $data['value'];
                    }
                    
                    if (!in_array($data['status'], $unique_keys['statuses'])) {
                        $unique_data['statuses'][] = array('value' => $escaper->escapeHtml($data['status']), 'text' => $escaper->escapeHtml($lang[$data['status'] ? 'Enabled' : 'Disabled']));
                        $unique_keys['statuses'][] = $data['status'];
                    }
                    
                    foreach(json_decode($data['teams'], true) as $team) {
                        if (!in_array($team['value'], $unique_keys['teams'])) {
                            $unique_data['teams'][] = array('value' => $escaper->escapeHtml($team['value']), 'text' => $escaper->escapeHtml($team['name']));
                            $unique_keys['teams'][] = $team['value'];
                        }
                    }
                }
            } elseif ($type === "users_of_permissions") {

                $unique_keys['permissions'] = [];
                $unique_keys['users'] = [];
                
                $unique_data['permissions'] = [];
                $unique_data['users'] = [];
                
                foreach($results as $data){
                    
                    if ($data['name'] && !in_array($data['name'], $unique_keys['permissions'])) {
                        $unique_data['permissions'][] = array('value' => $escaper->escapeHtml($data['id']), 'text' => $escaper->escapeHtml($data['name']));
                        $unique_keys['permissions'][] = $data['name'];
                    }
                    
                    foreach(json_decode($data['users'], true) as $user) {
                        if (!in_array($user['value'], $unique_keys['users'])) {
                            $unique_data['users'][] = array('value' => $escaper->escapeHtml($user['value']), 'text' => $escaper->escapeHtml($user['name']));
                            $unique_keys['users'][] = $user['value'];
                        }
                    }
                }
                
            } elseif ($type === "permissions_of_users") {
                
                $unique_keys['users'] = [];
                $unique_keys['statuses'] = [];
                $unique_keys['permissions'] = [];
                
                $unique_data['users'] = [];
                $unique_data['usernames'] = [];
                $unique_data['statuses'] = [];
                $unique_data['permissions'] = [];
                
                foreach($results as $data){
                    if (!in_array($data['value'], $unique_keys['users'])) {
                        $unique_data['users'][] = array('value' => $escaper->escapeHtml($data['value']), 'text' => $escaper->escapeHtml($data['name']));
                        $unique_data['usernames'][] = array('value' => $escaper->escapeHtml($data['value']), 'text' => $escaper->escapeHtml($data['username']));
                        $unique_keys['users'][] = $data['value'];
                    }
                    
                    if (!in_array($data['status'], $unique_keys['statuses'])) {
                        $unique_data['statuses'][] = array('value' => $escaper->escapeHtml($data['status']), 'text' => $escaper->escapeHtml($lang[$data['status'] ? 'Enabled' : 'Disabled']));
                        $unique_keys['statuses'][] = $data['status'];
                    }

                    foreach(json_decode($data['permissions'], true) as $permission) {
                        if (!in_array($permission['value'], $unique_keys['permissions'])) {
                            $unique_data['permissions'][] = array('value' => $escaper->escapeHtml($permission['value']), 'text' => $escaper->escapeHtml($permission['name']));
                            $unique_keys['permissions'][] = $permission['value'];
                        }
                    }
                }
            } elseif ($type === "users_of_roles") {
                
                $unique_keys['roles'] = [];
                $unique_keys['users'] = [];
                
                $unique_data['roles'] = [];
                $unique_data['users'] = [];
                
                foreach($results as $data){
                    
                    if ($data['name'] && !in_array($data['name'], $unique_keys['roles'])) {
                        $unique_data['roles'][] = array('value' => $escaper->escapeHtml($data['value']), 'text' => $escaper->escapeHtml($data['name']));
                        $unique_keys['roles'][] = $data['name'];
                    }
                    
                    foreach(json_decode($data['users'], true) as $user) {
                        if (!in_array($user['value'], $unique_keys['users'])) {
                            $unique_data['users'][] = array('value' => $escaper->escapeHtml($user['value']), 'text' => $escaper->escapeHtml($user['name']));
                            $unique_keys['users'][] = $user['value'];
                        }
                    }
                }
                
            }
            
            
            echo json_encode($unique_data);
            exit;
        }
    }
}

function one_click_upgrade() {

    api_guard_system_admin();

    global $escaper, $lang;
    
    // If the upgrade extra exists
    if (file_exists(realpath(__DIR__ . '/../extras/upgrade/index.php'))) {
        // Require the upgrade extra file
        require_once(realpath(__DIR__ . '/../extras/upgrade/index.php'));

        // Checking if the Upgrade extra is already at a version that supports upgrade through its API
        $is_upgrade_mode_extra = function_exists('upgrade_download_extra');
        
        // To make sure the upgrade can finish on lower spec systems
        set_time_limit(600);
        
        header('Content-type: text/html; charset=utf-8');
        // Turn off output buffering
        ini_set('output_buffering', 'off');
        // Turn off PHP output compression
        ini_set('zlib.output_compression', false);
        // Implicitly flush the buffer(s)
        ini_set('implicit_flush', true);
        ob_implicit_flush(true);
        // Clear, and turn off output buffering
        while (ob_get_level() > 0) {
            // Get the curent level
            $level = ob_get_level();
            // End the buffering
            ob_end_clean();
            // If the current level has not changed, abort
            if (ob_get_level() == $level) break;
        }
        // Disable apache output buffering/compression
        if (function_exists('apache_setenv')) {
            apache_setenv('no-gzip', '1');
            apache_setenv('dont-vary', '1');
        }
        
        stream_write($lang['UpdateVersionCheck']);
        
        $current_app_version = current_version("app");
        $next_app_version = next_version($current_app_version);
        $db_version = current_version("db");
        
        $need_update_app = false;
        $need_update_db = false;
        $need_update_extras = false;

        // If the current version is not the latest
        if ($next_app_version != "") {
            stream_write(_lang('UpdateApplicationFilesOutOfDate',
                array(
                    'current' => $current_app_version,
                    'latest' => $next_app_version
                )
            ));
            $need_update_app = true;
        } else {
            stream_write($lang['UpdateApplicationFilesUpToDate']);
        }

        // If the app version is not the same as the database version
        if ($current_app_version != $db_version) {
            
            stream_write(_lang('UpdateDatabaseOutOfDate',
                array(
                    'app_version' => $current_app_version,
                    'db_version' => $db_version
                )
            ));
            $need_update_db = true;
        } elseif ($need_update_app && $next_app_version != $db_version) {
            // If the app is getting updated and not to the same version the db is on
            stream_write(_lang('UpdateDatabaseMustFollowAppVersion',
                array(
                    'app_version' => $next_app_version,
                    'db_version' => $db_version
                )
            ));
            $need_update_db = true;
        } else {
            stream_write($lang['UpdateDatabaseUpToDate']);
        }

        stream_write($lang['UpdateExtraVersionCheck']);
        $extra_upgrades = core_gather_extra_upgrades();

        if (count($extra_upgrades)) {
            stream_write(_lang('UpdateInstalledExtrasOutOfDate', array('extrasToUpdate' => implode(', ', $extra_upgrades))));
            $need_update_extras = true;
        } else {
            stream_write($lang['UpdateInstalledExtrasUpToDate']);
        }

        stream_write($lang['UpdateVersionCheckDone']);

        if (!($need_update_app || $need_update_db || $need_update_extras)) {
            stream_write($lang['UpdateNoUpdateRequired']);
            return;
        }

        stream_write($lang['BackupStart']);

        if ($is_upgrade_mode_extra) {
            
            // Do the app backup
            stream_write($lang['BackupStartApplication']);
            list($status, $result) = call_extra_api_functionality('upgrade', 'backup', 'app');
            
            // Check the results
            if ($status !== 200) {
                // Print the error message if the call failed for some reason and stop the upgrade
                stream_write_error($result['status_message']);
                stream_write_error($lang['BackupFailed']);
                return;
            }
            // Print the success message
            stream_write($result['status_message']);
            
            // Do the database backup
            stream_write($lang['BackupStartDatabase']);
            list($status, $result) = call_extra_api_functionality('upgrade', 'backup', 'db');
            
            // Check the results
            if ($status !== 200) {
                // Print the error message if the call failed for some reason and stop the upgrade
                stream_write_error($result['status_message']);
                stream_write_error($lang['BackupFailed']);
                return;
            }
            // Print the success message
            stream_write($result['status_message']);
        } else { // Using the core backup functionality
            if (!backup()) {
                stream_write_error($lang['BackupFailed']);
                return;
            }
        }
        
        stream_write($lang['UpdateStart']);
        
        if ($is_upgrade_mode_extra && $need_update_extras && in_array("upgrade", $extra_upgrades)) {
            
            stream_write(_lang('UpdateExtrasExtraUpdateStarted', array('extra' => 'upgrade')));
            // Do the `Upgrade` extra upgrade
            list($status, $result) = call_extra_api_functionality('upgrade', 'upgrade', 'app');
            
            // Check the results
            if ($status !== 200) {
                // Print the error message if the call failed for some reason and stop the upgrade
                stream_write_error($result['status_message']);
                return;
            }
            // Print the success message
            stream_write($result['status_message']);
        }

        if ($need_update_app) {
            if ($is_upgrade_mode_extra) {
                list($status, $result) = call_extra_api_functionality('upgrade', 'upgrade', 'core_app');
                
                // Check the results
                if ($status !== 200) {
                    // Print the error message if the call failed for some reason and stop the upgrade
                    stream_write_error($result['status_message']);
                    return;
                }
                // Print the success message
                stream_write($result['status_message']);
            } else {
                upgrade_application();
            }
        }

        if ($need_update_db) {
            if ($is_upgrade_mode_extra) {
                list($status, $result) = call_extra_api_functionality('upgrade', 'upgrade', 'core_db');

                // Check the results
                if ($status !== 200) {
                    // Print the error message if the call failed for some reason and stop the upgrade
                    // Parsing the database upgrade's message
                    if ($result && !empty($result['status_message'])) {
                        $messages = preg_split("/\s*<br\s*\/>\s*|\s*\\\\n\s*/", $result['status_message'], 0, PREG_SPLIT_NO_EMPTY);
                        $last = count($messages) - 1;
                        foreach($messages as $index => $message) {
                            if($index == $last) { // the last message is the actual error message
                                stream_write_error($message);
                            } else {
                                stream_write($message);
                            }
                        }
                    }
                    return;
                }

                // Parsing the database upgrade's message
                if ($result && !empty($result['status_message'])) {
                    $messages = preg_split("/\s*<br\s*\/>\s*|\s*\\\\n\s*/", $result['status_message'], 0, PREG_SPLIT_NO_EMPTY);
                    foreach($messages as $message) {
                        stream_write($message);
                    }
                }
            } else {
                require_once(realpath(__DIR__ . '/upgrade.php'));

                // Upgrade the database
                upgrade_database();

                // Convert tables to InnoDB
                convert_tables_to_innodb();

                // Convert tables to utf8mb4_general_ci
                convert_tables_to_utf8();
            }
        }

        if ($need_update_extras) {
            if ($is_upgrade_mode_extra) {
                stream_write($lang['UpdateExtrasStarted']);
                foreach($extra_upgrades as $extra) {
                    if ($extra === 'upgrade') {
                        // The upgrade extra is already updated
                        continue;
                    }

                    stream_write(_lang('UpdateExtrasExtraUpdateStarted', array('extra' => $extra)));
                    // Do the extra upgrade
                    list($status, $result) = call_extra_api_functionality($extra, 'upgrade', 'app');

                    // Check the results
                    if ($status !== 200) {
                        // Print the error message if the call failed for some reason and stop the upgrade
                        stream_write_error($result['status_message']);
                        stream_write_error(_lang('UpdateExtrasUpdateExtraFailed', array('extra' => $extra)));
                        return;
                    }
                    // Print the success message
                    stream_write($result['status_message']);
                }
                stream_write($lang['UpdateExtrasSuccessful']);
            } else {
                core_upgrade_extras($extra_upgrades);
            }
        }

        stream_write($lang['UpdateSuccessful']);
    }
}
/****************************************************
 * FUNCTION: REPORTS - HIGH RISK                    *
 * The High Risk Report datatable's API function    *
 ****************************************************/
function high_risk_report_datatable() {

    global $escaper;

    $ce_target_col = ce_target_risk_column();

    api_guard_my_risk_views();

    $draw   = $escaper->escapeHtml($_POST['draw']);
    $score_used = 'inherent';
    if (isset($_GET['score_used']) && $_GET['score_used'] === 'current') {
        $score_used = 'current';
    } elseif (isset($_GET['score_used']) && $_GET['score_used'] === 'residual') {
        $score_used = 'residual';
    } elseif (isset($_GET['score_used']) && $_GET['score_used'] === 'target') {
        $score_used = 'target';
    }

    $owner_filter = isset($_GET['owner_filter']) && $_GET['owner_filter'] === 'me';
    $owner_id = $_SESSION['uid'] ?? null;

    $start  = $_POST['start'] ? (int)$_POST['start'] : 0;
    $length = $_POST['length'] ? (int)$_POST['length'] : 10;
    $orderColumnIndex = isset($_POST['order'][0]['column']) ? $_POST['order'][0]['column'] : "";
    $orderColumnName = isset($_POST['columns'][$orderColumnIndex]['name']) ? $_POST['columns'][$orderColumnIndex]['name'] : null;
    $orderDir = isset($_POST['order'][0]['dir']) && strtoupper($_POST['order'][0]['dir']) === 'ASC'? "ASC" : 'DESC';
    $column_filters = [];
    for ( $i=0 ; $i<count($_POST['columns']) ; $i++ ) {
        if ( isset($_POST['columns'][$i]) && $_POST['columns'][$i]['searchable'] == "true" && $_POST['columns'][$i]['search']['value'] != '' ) {
            $column_filters[$_POST['columns'][$i]['name']] = $_POST['columns'][$i]['search']['value'];
        }
    }

    switch ($orderColumnName) {
        case "management_review":
            // Sorted in PHP code
            $sort = false;
            break;

        case "mitigation_planned":
            $sort = "ORDER BY `rsk`.`mitigation_id` != 0 {$orderDir}, `rsk`.`id` ASC";
            break;

        case "id":
            $sort = "ORDER BY `rsk`.`id` {$orderDir}";
            break;

        case "risk_status":
            $sort = "ORDER BY `rsk`.`status` {$orderDir}, `rsk`.`id` ASC";
            break;

        case "subject":
            // If the encryption extra is enabled, sort by order_by_subject field
            if (encryption_extra()) {
                $sort = "ORDER BY `rsk`.`order_by_subject` {$orderDir}, `rsk`.`id` ASC";
            } else {
                $sort = "ORDER BY `rsk`.`subject` {$orderDir}, `rsk`.`id` ASC";
            }
            break;

        case "submission_date":
            $sort = "ORDER BY `rsk`.`submission_date` {$orderDir}, `rsk`.`id` ASC";
            break;

        case "current_risk":
            $sort = "ORDER BY `scoring`.`current_risk` {$orderDir}, `rsk`.`id` ASC";
            break;

        case "residual_risk_new":
            $sort = "ORDER BY `scoring`.`residual_risk_new` {$orderDir}, `rsk`.`id` ASC";
            break;

        case "score":
        default:
            $sort = "ORDER BY `score` {$orderDir}, `rsk`.`id` ASC";
            break;
    }

    // Open the database connection
    $db = db_open();

    // Get the high risk level
    $stmt = $db->prepare("SELECT value FROM `risk_levels` WHERE name = 'High'");
    $stmt->execute();
    $array = $stmt->fetch();
    $high = $array['value'];

    // Build the query parts related to whether we have separation enabled or not
    $separation_query_where = "";
    $separation_query_from = "";
    if (team_separation_extra()) {
        // Include the team separation extra
        require_once(realpath(__DIR__ . '/../extras/separation/index.php'));
        $separation_query_where = " AND ". get_user_teams_query("rsk");
        $separation_query_from = "
            LEFT JOIN `risk_to_team` rtt ON `rsk`.`id` = `rtt`.`risk_id`
            LEFT JOIN `risk_to_additional_stakeholder` rtas ON `rsk`.`id` = `rtas`.`risk_id`
        ";
    }

    // My High report: only risks owned by the current user.
    if ($owner_filter) {
        if ($owner_id && is_numeric($owner_id) && (int)$owner_id > 0) {
            $separation_query_where .= ' AND rsk.owner = ' . (int) $owner_id . ' ';
        } else {
            // No logged-in user -> return no rows
            $separation_query_where .= " AND 0 ";
        }
    }

    // If we're sorting in PHP($sort = false) or all the data is requested($length=-1)
    // then we're requesting all the data

    $filtering_where = "";
    $filtering_having = "";
    $select_score = "";

    if ($score_used=='inherent') {
        $select_score = "`scores`.`inherent_score` as score";
        $filtering_where = "AND `scoring`.`calculated_risk` >= :high";
        $filtering_having = "";
    } elseif ($score_used=='current') {
        $select_score = "`scores`.`current_score` as score";
        $filtering_where = "AND IF(`scoring`.`current_risk` > 0, `scoring`.`current_risk`, `scoring`.`calculated_risk`) >= :high";
        $filtering_having = "";
    } elseif ($score_used=='target') {
        $select_score = "`scores`.`residual_risk_new` as score";
        $filtering_where = "AND `scoring`.`residual_risk_new` >= :high";
        $filtering_having = "";
    } else {
        $select_score = "`scores`.`residual_score` as score";
        $filtering_where = "";
        $filtering_having = "HAVING `residual_score` >= :high";
    }
    $bind_params = [];
    $manual_column_filters = [];
    $having_query = "";
    foreach($column_filters as $name => $column_filter){
        if($name == "risk_status"){
            $separation_query_where .= " AND rsk.status LIKE :risk_status ";
            $bind_params[$name] = "%{$column_filter}%";
        } elseif($name == "score"){
            $separation_query_where .= " AND scoring.calculated_risk LIKE :score ";
            $bind_params[$name] = "%{$column_filter}%";
        } elseif($name == "current_risk"){
            $separation_query_where .= " AND scoring.current_risk LIKE :current_risk ";
            $bind_params[$name] = "%{$column_filter}%";
        } elseif($name == "residual_risk_new"){
            $separation_query_where .= " AND scoring.target_risk LIKE :residual_risk_new ";
            $bind_params[$name] = "%{$column_filter}%";
        } else {
            $manual_column_filters[$name] = $column_filter;
        }
    }

    if (!function_exists('risk_calculation_defer_score_sort_plan')) {
        require_once realpath(__DIR__ . '/risk_calculation.php');
    }
    $defer_score_sort = risk_calculation_defer_score_sort_plan($orderColumnName, $score_used, 'rsk');
    if (!empty($defer_score_sort['defer'])) {
        $sort = $defer_score_sort['neutral_sort'];
    }

    $limit = empty($defer_score_sort['defer']) && $sort !== false && $length > 0 && !$manual_column_filters ? "LIMIT {$start}, {$length}" : "";

    // Assemble the final query
    $sql = "
        SELECT SQL_CALC_FOUND_ROWS
            {$select_score},
            `scores`.`inherent_score`,
            `scores`.`residual_score`,
            `scores`.`current_risk`,
            `scores`.`residual_risk_new`,
            `scores`.`scoring_method`,
            `scores`.`current_likelihood`,
            `scores`.`current_impact`,
            `scores`.`target_likelihood`,
            `scores`.`target_impact`,
            `scores`.`CLASSIC_impact_value`,
            `scores`.`CLASSIC_likelihood_value`,
            `latest_review`.`next_review`,
            `rsk`.*
        FROM (
                SELECT
                    `rsk`.`id` as risk_id,
                    `scoring`.`calculated_risk` as inherent_score,
                    IF(`scoring`.`current_risk` > 0, `scoring`.`current_risk`, `scoring`.`calculated_risk`) as current_score,
                    `scoring`.`current_risk` as current_risk,
                    `scoring`.`{$ce_target_col}` as residual_risk_new,
                    `scoring`.`scoring_method` as scoring_method,
                    `scoring`.`current_likelihood` as current_likelihood,
                    `scoring`.`current_impact` as current_impact,
                    `scoring`.`target_likelihood` as target_likelihood,
                    `scoring`.`target_impact` as target_impact,
                    `scoring`.`CLASSIC_impact` as CLASSIC_impact_value,
                    `scoring`.`CLASSIC_likelihood` as CLASSIC_likelihood_value,
                    `scoring`.`{$ce_target_col}` AS residual_score
                FROM `risk_scoring` scoring
                    JOIN `risks` rsk ON `scoring`.`id` = `rsk`.`id`
                    LEFT JOIN `mitigations` mtg ON `rsk`.`id` = `mtg`.`risk_id`
                    LEFT JOIN `mitigation_to_controls` mtc ON `mtg`.`id` = `mtc`.`mitigation_id`
                    LEFT JOIN `framework_controls` ctrl ON `mtc`.`control_id`=`ctrl`.`id` AND `ctrl`.`deleted`=0
                    {$separation_query_from}
                WHERE
                    `rsk`.`status` != 'Closed'
                    {$separation_query_where}
                    {$filtering_where}
                GROUP BY
                    `rsk`.`id`
                {$filtering_having}
            ) AS scores
            INNER JOIN `risks` rsk ON `scores`.`risk_id` = `rsk`.`id`
            LEFT JOIN (
                SELECT
                    c1.risk_id,
                    c1.next_review
                FROM
                    mgmt_reviews c1
                    RIGHT JOIN (
                        SELECT
                            risk_id,
                            MAX(submission_date) AS date
                        FROM
                            mgmt_reviews
                        GROUP BY
                            risk_id
                    ) AS c2 ON c1.risk_id = c2.risk_id AND c1.submission_date = c2.date
            ) latest_review ON `rsk`.`id` = latest_review.risk_id
        GROUP BY `rsk`.`id`
        {$sort}
        {$limit};
    ";

    $stmt = $db->prepare($sql);

    $stmt->bindParam(":high", $high, PDO::PARAM_STR);

    foreach($bind_params as $name => $bind_param){
        $stmt->bindParam(":{$name}", $bind_param);
    }
    $stmt->execute();

    // Store the results in the array
    $risks = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Get the result count
    $stmt = $db->prepare("SELECT FOUND_ROWS();");
    $stmt->execute();
    $rowCount = $stmt->fetchColumn();

    // Close the database connection
    db_close($db);

    $risk_levels = get_risk_levels();
    $review_levels = get_review_levels();

    $next_review_date_uses = get_setting('next_review_date_uses');

    // If we're ordering by the 'management_review' column
    if ($sort === false && $orderColumnName === 'management_review') {
        // Calculate the 'management_review' values
        foreach($risks as &$risk) {
            $risk_level = get_risk_level_name_from_levels($risk[$next_review_date_uses == "ResidualRisk" ? 'residual_score' : 'inherent_score'], $risk_levels);
            $next_review = next_review($risk_level, $risk['id'], $risk['next_review'], false, $review_levels);

            $risk['management_review'] = management_review($risk['id'], $risk['mgmt_review'], $next_review);
            $risk['management_review_text'] = management_review_text_only($risk['mgmt_review'], $next_review);
        }
        unset($risk);

        // Sorting by the management review text as the normal 'management_review' field contains html
        usort($risks, function($a, $b) use ($orderDir){
            // For identical management reviews we're sorting on the id, so the results' order is not changing
            if ($a['management_review_text'] === $b['management_review_text']) {
                return (int)$a['id'] - (int)$b['id'];
            }
            if($orderDir == "ASC") {
                return strcmp($a['management_review_text'], $b['management_review_text']);
            } else {
                return strcmp($b['management_review_text'], $a['management_review_text']);
            }
        });

        // // If not all the results are requested, cutting a piece of it
        // if($length > 0) {
        //     $risks = array_slice($risks, $start, $length);
        // }
    }

    if (!empty($defer_score_sort['defer'])) {
        $defer_result = risk_calculation_apply_deferred_score_sort_and_page(
            $risks,
            $defer_score_sort['leg'],
            $orderDir,
            $manual_column_filters ? 0 : $start,
            ($manual_column_filters || $length <= 0) ? 0 : $length
        );
        $risks = $defer_result['rows'];
        if (!$manual_column_filters) {
            $rowCount = $defer_result['total'];
        }
    }

    // Assembling the response
    $datas = array();
    if (!function_exists('risk_calculation_prefetch_ssot_bulk')) {
        require_once realpath(__DIR__ . '/risk_calculation.php');
    }
    $ssot_bulk = risk_calculation_prefetch_ssot_bulk($risks);
    foreach($risks as $risk){

        $risk['id'] = (int)risk_get_display_id((int) $risk['id']);

        $score_which = 'inherent';
        if ($score_used === 'current') {
            $score_which = 'current';
        } elseif ($score_used === 'residual' || $score_used === 'target') {
            $score_which = 'residual';
        }

        $color = get_risk_color_from_levels_for_scoring($risk, $risk_levels, $score_which, $risk['score'] ?? null);

        if (!isset($risk['management_review'])) {
            $review_which = ($next_review_date_uses == "ResidualRisk") ? 'residual' : 'inherent';
            $risk_level = get_risk_level_name_from_levels_for_scoring($risk, $risk_levels, $review_which);
            $next_review = next_review($risk_level, $risk['id'], $risk['next_review'], false, $review_levels);
            $risk['management_review'] = management_review($risk['id'], $risk['mgmt_review'], $next_review);
        }

        $subject = try_decrypt($risk['subject']);
        $submission_date = format_datetime($risk['submission_date'], "", "g:i A T");
        $mitigation_planned = planned_mitigation($risk['id'], $risk['mitigation_id']);
        $ssot_scores = risk_calculation_datatable_score_values($risk, $ssot_bulk ?? null);
        $current_risk_value = $ssot_scores['current'];
        $current_risk_color = get_risk_color_from_levels_for_scoring($risk, $risk_levels, 'current', $current_risk_value);

        $target_risk_value = $ssot_scores['target'];
        $target_risk_color = get_risk_color_from_levels_for_scoring($risk, $risk_levels, 'residual', $target_risk_value);

        $data = array(
            render_risk_link($risk['id'], $risk, '', 'open-in-new-tab', true, false),
            $escaper->escapeHtml($risk['status']),
            $escaper->escapeHtml($subject),
            render_risk_cell_for_scoring_leg($risk['score'], $color, $risk, $score_which),
            render_risk_cell_for_scoring_leg($current_risk_value, $current_risk_color, $risk, 'current'),
            render_risk_cell_for_scoring_leg($target_risk_value, $target_risk_color, $risk, 'residual'),
            $escaper->escapeHtml(date(get_default_datetime_format("g:i A T"), strtotime($risk['submission_date']))),
            $mitigation_planned,
            $risk['management_review']
        );
        $success = true;
        foreach($manual_column_filters as $column_name => $val){
            if($column_name == "id") {
                // Match the ID column by either the displayed risk_code
                // (e.g. TTDBCL-1334) or the internal numeric id.
                if( !risk_matches_id_filter($risk, $val) ){
                    $success = false;
                    break;
                }
            } else if($column_name == "subject") {
                if( stripos($subject, $val) === false ){
                    $success = false;
                    break;
                }
            } else if($column_name == "submission_date") {
                if( stripos($submission_date, $val) === false ){
                    $success = false;
                    break;
                }
            } else if($column_name == "mitigation_planned") {
                if( stripos(strip_tags($mitigation_planned), $val) === false ){
                    $success = false;
                    break;
                }
            } else if($column_name == "management_review") {
                if( stripos(strip_tags($risk['management_review']), $val) === false ){
                    $success = false;
                    break;
                }
            }
        }

        if($success) $datas[] = $data;
    }
    if($manual_column_filters){
        $datas_by_page = [];
        if($length > 0)
        {
            for($i=$start; $i<count($datas) && $i<$start + $length; $i++){
                $datas_by_page[] = $datas[$i];
            }
        }
        else
        {
            $datas_by_page = $datas;
        }
        $rowCount = count($datas);
    } else {
        $datas_by_page = $datas;
    }

    $results = array(
        "draw" => $draw,
        "recordsTotal" => $rowCount,
        "recordsFiltered" => $rowCount,
        "data" => $datas_by_page
    );

    // Return a JSON response
    echo json_encode($results);
}

/****************************************************
 * FUNCTION: REPORTS - MEDIUM RISK                  *
 * The Medium Risk Report datatable's API function  *
 ****************************************************/
function medium_risk_report_datatable() {

    global $escaper;

    api_guard_my_risk_views();

    $draw   = $escaper->escapeHtml($_POST['draw']);
    $score_used = 'inherent';
    if (isset($_GET['score_used']) && $_GET['score_used'] === 'current') {
        $score_used = 'current';
    } elseif (isset($_GET['score_used']) && $_GET['score_used'] === 'residual') {
        $score_used = 'residual';
    } elseif (isset($_GET['score_used']) && $_GET['score_used'] === 'target') {
        $score_used = 'target';
    }

    $owner_filter = isset($_GET['owner_filter']) && $_GET['owner_filter'] === 'me';
    $owner_id = $_SESSION['uid'] ?? null;

    $start  = $_POST['start'] ? (int)$_POST['start'] : 0;
    $length = $_POST['length'] ? (int)$_POST['length'] : 10;
    $orderColumnIndex = isset($_POST['order'][0]['column']) ? $_POST['order'][0]['column'] : "";
    $orderColumnName = isset($_POST['columns'][$orderColumnIndex]['name']) ? $_POST['columns'][$orderColumnIndex]['name'] : null;
    $orderDir = isset($_POST['order'][0]['dir']) && strtoupper($_POST['order'][0]['dir']) === 'ASC'? "ASC" : 'DESC';
    $column_filters = [];
    for ( $i=0 ; $i<count($_POST['columns']) ; $i++ ) {
        if ( isset($_POST['columns'][$i]) && $_POST['columns'][$i]['searchable'] == "true" && $_POST['columns'][$i]['search']['value'] != '' ) {
            $column_filters[$_POST['columns'][$i]['name']] = $_POST['columns'][$i]['search']['value'];
        }
    }

    switch ($orderColumnName) {
        case "management_review":
            // Sorted in PHP code
            $sort = false;
            break;

        case "mitigation_planned":
            $sort = "ORDER BY `rsk`.`mitigation_id` != 0 {$orderDir}, `rsk`.`id` ASC";
            break;

        case "id":
            $sort = "ORDER BY `rsk`.`id` {$orderDir}";
            break;

        case "risk_status":
            $sort = "ORDER BY `rsk`.`status` {$orderDir}, `rsk`.`id` ASC";
            break;

        case "subject":
            // If the encryption extra is enabled, sort by order_by_subject field
            if (encryption_extra()) {
                $sort = "ORDER BY `rsk`.`order_by_subject` {$orderDir}, `rsk`.`id` ASC";
            } else {
                $sort = "ORDER BY `rsk`.`subject` {$orderDir}, `rsk`.`id` ASC";
            }
            break;

        case "submission_date":
            $sort = "ORDER BY `rsk`.`submission_date` {$orderDir}, `rsk`.`id` ASC";
            break;

        case "current_risk":
            $sort = "ORDER BY `scoring`.`current_risk` {$orderDir}, `rsk`.`id` ASC";
            break;

        case "residual_risk_new":
            $sort = "ORDER BY `scoring`.`residual_risk_new` {$orderDir}, `rsk`.`id` ASC";
            break;

        case "score":
        default:
            $sort = "ORDER BY `score` {$orderDir}, `rsk`.`id` ASC";
            break;
    }

    // Open the database connection
    $db = db_open();

    // Get the medium risk level
    $stmt = $db->prepare("SELECT value FROM `risk_levels` WHERE name = 'Medium'");
    $stmt->execute();
    $array = $stmt->fetch();
    $medium = $array['value'];

    // Build the query parts related to whether we have separation enabled or not
    $separation_query_where = "";
    $separation_query_from = "";
    if (team_separation_extra()) {
        // Include the team separation extra
        require_once(realpath(__DIR__ . '/../extras/separation/index.php'));
        $separation_query_where = " AND ". get_user_teams_query("rsk");
        $separation_query_from = "
            LEFT JOIN `risk_to_team` rtt ON `rsk`.`id` = `rtt`.`risk_id`
            LEFT JOIN `risk_to_additional_stakeholder` rtas ON `rsk`.`id` = `rtas`.`risk_id`
        ";
    }

    // My Medium report: RBAC scope (same as my_open_risk), not hardcoded owner=
    if ($owner_filter) {
        if ($owner_id && is_numeric($owner_id) && (int)$owner_id > 0) {
            if (!function_exists('get_risk_scope_query_fragment')) {
                require_once realpath(__DIR__ . '/permissions.php');
            }
            $frag = get_risk_scope_query_fragment((int)$owner_id, 'rsk');
            $separation_query_where .= ' AND (' . $frag['condition'] . ') ';
        } else {
            // No logged-in user -> return no rows
            $separation_query_where .= " AND 0 ";
        }
    }

    $filtering_where = "";
    $filtering_having = "";
    $select_score = "";

    if ($score_used=='inherent') {
        $select_score = "`scores`.`inherent_score` as score";
        $filtering_where = "AND `scoring`.`calculated_risk` >= :medium";
        $filtering_having = "";
    } elseif ($score_used=='current') {
        $select_score = "`scores`.`current_score` as score";
        $filtering_where = "AND IF(`scoring`.`current_risk` > 0, `scoring`.`current_risk`, `scoring`.`calculated_risk`) >= :medium";
        $filtering_having = "";
    } elseif ($score_used=='target') {
        $select_score = "`scores`.`residual_risk_new` as score";
        $filtering_where = "AND `scoring`.`residual_risk_new` >= :medium";
        $filtering_having = "";
    } else {
        $select_score = "`scores`.`residual_score` as score";
        $filtering_where = "";
        $filtering_having = "HAVING `residual_score` >= :medium";
    }

    $bind_params = [];
    $manual_column_filters = [];
    foreach($column_filters as $name => $column_filter){
        if($name == "risk_status"){
            $separation_query_where .= " AND rsk.status LIKE :risk_status ";
            $bind_params[$name] = "%{$column_filter}%";
        } elseif($name == "score"){
            $separation_query_where .= " AND scoring.calculated_risk LIKE :score ";
            $bind_params[$name] = "%{$column_filter}%";
        } elseif($name == "current_risk"){
            $separation_query_where .= " AND scoring.current_risk LIKE :current_risk ";
            $bind_params[$name] = "%{$column_filter}%";
        } elseif($name == "residual_risk_new"){
            $separation_query_where .= " AND scoring.target_risk LIKE :residual_risk_new ";
            $bind_params[$name] = "%{$column_filter}%";
        } else {
            $manual_column_filters[$name] = $column_filter;
        }
    }
    if (!function_exists('risk_calculation_defer_score_sort_plan')) {
        require_once realpath(__DIR__ . '/risk_calculation.php');
    }
    $defer_score_sort = risk_calculation_defer_score_sort_plan($orderColumnName, $score_used, 'rsk');
    if (!empty($defer_score_sort['defer'])) {
        $sort = $defer_score_sort['neutral_sort'];
    }
    $limit = empty($defer_score_sort['defer']) && $sort !== false && $length > 0 && !$manual_column_filters ? "LIMIT {$start}, {$length}" : "";

    // Assemble the final query
    $sql = "
        SELECT SQL_CALC_FOUND_ROWS
            {$select_score},
            `scores`.`inherent_score`,
            `scores`.`residual_score`,
            `scores`.`current_risk`,
            `scores`.`residual_risk_new`,
            `scores`.`scoring_method`,
            `scores`.`current_likelihood`,
            `scores`.`current_impact`,
            `scores`.`target_likelihood`,
            `scores`.`target_impact`,
            `scores`.`CLASSIC_impact_value`,
            `scores`.`CLASSIC_likelihood_value`,
            `latest_review`.`next_review`,
            `rsk`.*
        FROM (
                SELECT
                    `rsk`.`id` as risk_id,
                    `scoring`.`calculated_risk` as inherent_score,
                    IF(`scoring`.`current_risk` > 0, `scoring`.`current_risk`, `scoring`.`calculated_risk`) as current_score,
                    `scoring`.`current_risk` as current_risk,
                    `scoring`.`{$ce_target_col}` as residual_risk_new,
                    `scoring`.`scoring_method` as scoring_method,
                    `scoring`.`current_likelihood` as current_likelihood,
                    `scoring`.`current_impact` as current_impact,
                    `scoring`.`target_likelihood` as target_likelihood,
                    `scoring`.`target_impact` as target_impact,
                    `scoring`.`CLASSIC_impact` as CLASSIC_impact_value,
                    `scoring`.`CLASSIC_likelihood` as CLASSIC_likelihood_value,
                    `scoring`.`{$ce_target_col}` AS residual_score
                FROM `risk_scoring` scoring
                    JOIN `risks` rsk ON `scoring`.`id` = `rsk`.`id`
                    LEFT JOIN `mitigations` mtg ON `rsk`.`id` = `mtg`.`risk_id`
                    LEFT JOIN `mitigation_to_controls` mtc ON `mtg`.`id` = `mtc`.`mitigation_id`
                    LEFT JOIN `framework_controls` ctrl ON `mtc`.`control_id`=`ctrl`.`id` AND `ctrl`.`deleted`=0
                    {$separation_query_from}
                WHERE
                    `rsk`.`status` != 'Closed'
                    {$separation_query_where}
                    {$filtering_where}
                GROUP BY
                    `rsk`.`id`
                {$filtering_having}
            ) AS scores
            INNER JOIN `risks` rsk ON `scores`.`risk_id` = `rsk`.`id`
            LEFT JOIN (
                SELECT
                    c1.risk_id,
                    c1.next_review
                FROM
                    mgmt_reviews c1
                    RIGHT JOIN (
                        SELECT
                            risk_id,
                            MAX(submission_date) AS date
                        FROM
                            mgmt_reviews
                        GROUP BY
                            risk_id
                    ) AS c2 ON c1.risk_id = c2.risk_id AND c1.submission_date = c2.date
            ) latest_review ON `rsk`.`id` = latest_review.risk_id
        GROUP BY `rsk`.`id`
        {$sort}
        {$limit};
    ";

    $stmt = $db->prepare($sql);

    $stmt->bindParam(":medium", $medium, PDO::PARAM_STR);

    foreach($bind_params as $name => $bind_param){
        $stmt->bindParam(":{$name}", $bind_param);
    }
    $stmt->execute();

    // Store the results in the array
    $risks = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Get the result count
    $stmt = $db->prepare("SELECT FOUND_ROWS();");
    $stmt->execute();
    $rowCount = $stmt->fetchColumn();

    // Close the database connection
    db_close($db);

    $risk_levels = get_risk_levels();
    $review_levels = get_review_levels();

    $next_review_date_uses = get_setting('next_review_date_uses');

    // If we're ordering by the 'management_review' column
    if ($sort === false && $orderColumnName === 'management_review') {
        // Calculate the 'management_review' values
        foreach($risks as &$risk) {
            $risk_level = get_risk_level_name_from_levels($risk[$next_review_date_uses == "ResidualRisk" ? 'residual_score' : 'inherent_score'], $risk_levels);
            $next_review = next_review($risk_level, $risk['id'], $risk['next_review'], false, $review_levels);

            $risk['management_review'] = management_review($risk['id'], $risk['mgmt_review'], $next_review);
            $risk['management_review_text'] = management_review_text_only($risk['mgmt_review'], $next_review);
        }
        unset($risk);

        // Sorting by the management review text as the normal 'management_review' field contains html
        usort($risks, function($a, $b) use ($orderDir){
            // For identical management reviews we're sorting on the id, so the results' order is not changing
            if ($a['management_review_text'] === $b['management_review_text']) {
                return (int)$a['id'] - (int)$b['id'];
            }
            if($orderDir == "ASC") {
                return strcmp($a['management_review_text'], $b['management_review_text']);
            } else {
                return strcmp($b['management_review_text'], $a['management_review_text']);
            }
        });
    }

    if (!empty($defer_score_sort['defer'])) {
        $defer_result = risk_calculation_apply_deferred_score_sort_and_page(
            $risks,
            $defer_score_sort['leg'],
            $orderDir,
            $manual_column_filters ? 0 : $start,
            ($manual_column_filters || $length <= 0) ? 0 : $length
        );
        $risks = $defer_result['rows'];
        if (!$manual_column_filters) {
            $rowCount = $defer_result['total'];
        }
    }

    // Assembling the response
    $datas = array();
    if (!function_exists('risk_calculation_prefetch_ssot_bulk')) {
        require_once realpath(__DIR__ . '/risk_calculation.php');
    }
    $ssot_bulk = risk_calculation_prefetch_ssot_bulk($risks);
    foreach($risks as $risk){

        $risk['id'] = (int)risk_get_display_id((int) $risk['id']);

        $score_which = 'inherent';
        if ($score_used === 'current') {
            $score_which = 'current';
        } elseif ($score_used === 'residual' || $score_used === 'target') {
            $score_which = 'residual';
        }

        $color = get_risk_color_from_levels_for_scoring($risk, $risk_levels, $score_which, $risk['score'] ?? null);

        if (!isset($risk['management_review'])) {
            $review_which = ($next_review_date_uses == "ResidualRisk") ? 'residual' : 'inherent';
            $risk_level = get_risk_level_name_from_levels_for_scoring($risk, $risk_levels, $review_which);
            $next_review = next_review($risk_level, $risk['id'], $risk['next_review'], false, $review_levels);
            $risk['management_review'] = management_review($risk['id'], $risk['mgmt_review'], $next_review);
        }

        $subject = try_decrypt($risk['subject']);
        $submission_date = format_datetime($risk['submission_date'], "", "g:i A T");
        $mitigation_planned = planned_mitigation($risk['id'], $risk['mitigation_id']);

        $ssot_scores = risk_calculation_datatable_score_values($risk, $ssot_bulk ?? null);
        $current_risk_value = $ssot_scores['current'];
        $current_risk_color = get_risk_color_from_levels_for_scoring($risk, $risk_levels, 'current', $current_risk_value);

        $target_risk_value = $ssot_scores['target'];
        $target_risk_color = get_risk_color_from_levels_for_scoring($risk, $risk_levels, 'residual', $target_risk_value);

        $data = array(
            render_risk_link($risk['id'], $risk, '', 'open-in-new-tab', true, false),
            $escaper->escapeHtml($risk['status']),
            $escaper->escapeHtml($subject),
            render_risk_cell_for_scoring_leg($risk['score'], $color, $risk, $score_which),
            render_risk_cell_for_scoring_leg($current_risk_value, $current_risk_color, $risk, 'current'),
            render_risk_cell_for_scoring_leg($target_risk_value, $target_risk_color, $risk, 'residual'),
            $escaper->escapeHtml($submission_date),
            $mitigation_planned,
            $risk['management_review']
        );

        $success = true;
        foreach($manual_column_filters as $column_name => $val){
            if($column_name == "id") {
                // Match the ID column by either the displayed risk_code
                // (e.g. TTDBCL-1334) or the internal numeric id.
                if( !risk_matches_id_filter($risk, $val) ){
                    $success = false;
                    break;
                }
            } else if($column_name == "subject") {
                if( stripos($subject, $val) === false ){
                    $success = false;
                    break;
                }
            } else if($column_name == "submission_date") {
                if( stripos($submission_date, $val) === false ){
                    $success = false;
                    break;
                }
            } else if($column_name == "mitigation_planned") {
                if( stripos(strip_tags($mitigation_planned), $val) === false ){
                    $success = false;
                    break;
                }
            } else if($column_name == "management_review") {
                if( stripos(strip_tags($risk['management_review']), $val) === false ){
                    $success = false;
                    break;
                }
            }
        }

        if($success) $datas[] = $data;
    }

    if($manual_column_filters){
        $datas_by_page = [];
        if($length > 0)
        {
            for($i=$start; $i<count($datas) && $i<$start + $length; $i++){
                $datas_by_page[] = $datas[$i];
            }
        }
        else
        {
            $datas_by_page = $datas;
        }
        $rowCount = count($datas);
    } else {
        $datas_by_page = $datas;
    }

    $results = array(
        "draw" => $draw,
        "recordsTotal" => $rowCount,
        "recordsFiltered" => $rowCount,
        "data" => $datas_by_page
    );

    // Return a JSON response
    echo json_encode($results);
}

/****************************************
 *       FUNCTION: ADD NEW PROJECT      *
 ****************************************/
function add_project_api(){
    global $lang, $escaper;

    api_rbac_require('add_projects');

    $name = isset($_POST['new_project']) ? trim($_POST['new_project']) : "";
        $exist = get_value_by_name("projects", $name);
        // Check if the project name is null
        if ($name == "")
        {
            $message = _lang('FieldRequired', array("field"=>"Project Name"));
            // Return a JSON response
            json_response(400, $escaper->escapeHtml($message), NULL);
        }
        // project name exist
        else if($exist)
        {
            // Return a JSON response
            json_response(400, $escaper->escapeHtml($lang['TheNameAlreadyExists']), NULL);
        }
        // Otherwise
        else
        {
            $due_date = isset($_POST['due_date']) ? $_POST['due_date'] : "";
            if (!validate_date($due_date, get_default_date_format()))
            {
                $due_date = "0000-00-00";
            }
            // Otherwise, set the proper format for submitting to the database
            else
            {
                $due_date = get_standard_date_from_default_format($due_date);
            }
            $project = array(
                'name' => $name,
                'due_date' => $due_date,
                'consultant' => isset($_POST['consultant']) ? (int)$_POST['consultant'] : 0,
                'business_owner' => isset($_POST['business_owner']) ? (int)$_POST['business_owner'] : 0,
                'data_classification' => isset($_POST['data_classification']) ? (int)$_POST['data_classification'] : 0,
            );
            // Insert a new project
            $new_project_id = add_project($project);
            // If customization extra is enabled
            if(customization_extra())
            {
                // Include the extra
                require_once(realpath(__DIR__ . '/../extras/customization/index.php'));

                // If there is error in saving custom project values, delete added project and return false
                if(!save_custom_field_values($new_project_id, "project"))
                {
                    // Delete just inserted project
                    delete_value("projects", $new_project_id);
                    set_alert(true, "bad", $escaper->escapeHtml($lang['InvalidParams']));
                }
            }

            set_alert(true, "good", $escaper->escapeHtml($lang['AddedSuccess']));
            json_response(200, get_alert(true), NULL);
        }
}
/****************************************
 *   FUNCTION: EDIT PROJECT NAME        *
 ****************************************/
function edit_project_api(){
    global $lang, $escaper;

    api_rbac_require('manage_projects');

    $value = (int)$_POST['project_id'];
    $name = isset($_POST['name']) ? trim($_POST['name']) : "";
        $exist = get_value_by_name("projects", $name);
        // Check if the project name is null
        if ($name == "")
        {
            $message = _lang('FieldRequired', array("field"=>"Project Name"));
            // Return a JSON response
            json_response(400, $escaper->escapeHtml($message), NULL);
        }
        // project name exist
        else if($exist && $value != $exist)
        {
            // Return a JSON response
            json_response(400, $escaper->escapeHtml($lang['TheNameAlreadyExists']), NULL);
        }
        // Otherwise
        else
        {
            $due_date = isset($_POST['due_date']) ? $_POST['due_date'] : "";
            if (!validate_date($due_date, get_default_date_format()))
            {
                $due_date = "0000-00-00";
            }
            // Otherwise, set the proper format for submitting to the database
            else
            {
                $due_date = get_standard_date_from_default_format($due_date);
            }
            $project = array(
                'name' => $name,
                'due_date' => $due_date,
                'consultant' => isset($_POST['consultant']) ? (int)$_POST['consultant'] : 0,
                'business_owner' => isset($_POST['business_owner']) ? (int)$_POST['business_owner'] : 0,
                'data_classification' => isset($_POST['data_classification']) ? (int)$_POST['data_classification'] : 0,
            );
            update_project($value, $project);
            // If customization extra is enabled
            if(customization_extra())
            {
                // Include the extra
                require_once(realpath(__DIR__ . '/../extras/customization/index.php'));

                save_custom_field_values($value, "project");
            }

            set_alert(true, "good", $escaper->escapeHtml($lang['UpdatedSuccess']));
            json_response(200, get_alert(true), NULL);
        }
}
/****************************************
 *   FUNCTION: DETAIL PROJECT NAME        *
 ****************************************/
function detail_project_api(){
    global $lang, $escaper;

    api_rbac_require('manage_projects');

    $value = (int)$_GET['project_id'];
    // check permission for project add 
    if (rbac_api_can('add_projects')){
        $result = get_project($value);
        $result['name'] = try_decrypt($result['name']);
        $result['due_date'] = format_date($result['due_date']);

        if (!empty($result['custom_values'])) {
            foreach ($result['custom_values'] as &$custom_value) {
                switch ($custom_value['field_type']) {
                    case 'date':
                        $custom_value['value'] = $custom_value['value'] ? format_date($custom_value['value']) : '';
                        break;
                    case 'multidropdown':
                    case 'user_multidropdown':
                        $custom_value['value'] = $custom_value['value'] ? explode(',', $custom_value['value']) : '';
                        break;
                }
            }
        }

        json_response(200, "Get project by ID", $result);
    } else {
        json_response(400, $escaper->escapeHtml($lang['NoPermissionForThisAction']), NULL);
    }
}
/****************************************
 *       FUNCTION: DELETE PROJECT       *
 ****************************************/
function delete_project_api(){
    global $lang, $escaper;

    api_rbac_require('delete_projects');

    $value = (int)$_POST['project_id'];

    // Verify value is an integer
    if (is_int($value))
        {
            // If the project ID is 0 (ie. Unassigned Risks)
            if ($value == 0)
            {
                // Display an alert
                //set_alert(true, "bad", "You cannot delete the Unassigned Risks project or we will have no place to put unassigned risks.  Sorry.");
                // Return a JSON response
                json_response(400, "You cannot delete the Unassigned Risks project or we will have no place to put unassigned risks.  Sorry.", NULL);
            }
            else
            {
                // Get the risks associated with the project
                $risks = get_project_risks($value);

                // For each associated risk
                foreach ($risks as $risk)
                {
                    // Set the project ID for the risk to unassigned (0)
                    update_risk_project(0, $risk['id']);
                }

                // Delete the project
                delete_value("projects", $value);

                // If customization extra is enabled
                if(customization_extra())
                {
                    // Include the extra
                    require_once(realpath(__DIR__ . '/../extras/customization/index.php'));
                    // delete custom project data
                    delete_custom_data_by_row_id($value, "project");
                }

                // Display an alert
                set_alert(true, "good", "An existing project was deleted successfully.");
                json_response(200, get_alert(true), NULL);
            }
        }
        // We should never get here as we bound the variable as an int
        else
        {
            // Display an alert
            //set_alert(true, "bad", "The project ID was not a valid value.  Please try again.");
            // Return a JSON response
            json_response(400, "The project ID was not a valid value.  Please try again.", NULL);
        }
}
/****************************************
 *       FUNCTION: UPDATE PROJECT       *
 ****************************************/
function update_project_api(){
    global $lang, $escaper;

    api_rbac_require('manage_projects');

    if (isset($_POST['risk_id']))
    {
        $risk_id = $_POST['risk_id'];
        $project_id = $_POST['project_id'];
        update_risk_project($project_id, $risk_id);
        set_alert(true, "good", "The risks were saved successfully to the projects.");
        json_response(200, get_alert(true), NULL);
    } else {
        $message = _lang('FieldRequired', array("field"=>"Risk ID"));
        json_response(400, $escaper->escapeHtml($message), NULL);
    }
}
/**********************************************
 *       FUNCTION: UPDATE PROJECT STATUS      *
 *********************************************/
function update_project_status_api(){
    global $lang, $escaper;

    api_rbac_require('manage_projects');

    if (isset($_POST['status'])&&isset($_POST['project_id']))
        {
            $status_id  = $_POST['status'];
            $project_id = $_POST['project_id'];
            update_project_status($status_id, $project_id);

            if ($status_id == 3)
            {
              // Close the risks associated with the project
              completed_project($project_id);
            }
            // Otherwise
            else
            {
              // Reopen the risks associated with the project
              incomplete_project($project_id);
            }
            // Display an alert
            set_alert(true, "good", "The project statuses were successfully updated.");
            json_response(200, get_alert(true), NULL);
        } else {
            $message = _lang('FieldRequired', array("field"=>"Project ID"));
            // Return a JSON response
            json_response(400, $escaper->escapeHtml($message), NULL);
        }
}

/**********************************************
 *       FUNCTION: UPDATE PROJECT ORDER       *
 *********************************************/
function update_project_order_api(){
    global $lang, $escaper;

    api_rbac_require('manage_projects');

    if (isset($_POST['project_ids']))
        {
            $ids = $_POST['project_ids'];
            update_project_priority($ids);

            // Display an alert
            set_alert(true, "good", "The project order was updated successfully.");
            json_response(200, get_alert(true), NULL);
        } else {
            $message = _lang('FieldRequired', array("field"=>"Project IDs"));
            // Return a JSON response
            json_response(400, $escaper->escapeHtml($message), NULL);
        }
}

/****************************************
 * FUNCTION: GET RISK CATALOG DATATABLE *
 ****************************************/
function getRiskCatalogDatatableAPI() {
    global $escaper;

    api_guard_system_admin();

    $risk_catalogs = get_risk_catalogs();
        $rows = array();
        foreach($risk_catalogs as $risk){
            $rows[] = array(
                "DT_RowId" => $risk['id'],
                "order" => $risk['order'],
                "group_id" => $risk['group_id'],
                "group_order" => $risk['group_order'],
                "group_name" => $escaper->escapeHtml($risk['group_name']),
                "number" => $escaper->escapeHtml($risk['number']),
                "name" => $escaper->escapeHtml($risk['name']),
                "description" => $escaper->escapeHtml($risk['description']),
                "function_name" => $escaper->escapeHtml($risk['function_name']),
                "actions" => "<a href='javascript:void();' class='edit_risk_catalog' data-id='".$risk['id']."' style='display:inline;'><i class='fa fa-edit'></i></a>&nbsp;&nbsp;&nbsp;<a href='javascript:void();' class='delete_risk_catalog' data-id='".$risk['id']."' style='display:inline;'><i class='fa fa-trash'></i></a>",
            );
        }
        $draw = $escaper->escapeHtml($_GET['draw']);
        $result = array(
            'draw' => $draw,
            'data' => $rows,
            'recordsTotal' => count($risk_catalogs),
            'recordsFiltered' => count($risk_catalogs),
        );
        echo json_encode($result);
        exit;
}

/******************************************
 * FUNCTION: GET THREAT CATALOG DATATABLE *
 ******************************************/
function getThreatCatalogDatatableAPI() {
    global $escaper;

    api_guard_system_admin();

    $threat_catalogs = get_threat_catalogs();
        $rows = array();
        foreach($threat_catalogs as $threat){
            $rows[] = array(
                "DT_RowId" => $threat['id'],
                "order" => $threat['order'],
                "group_id" => $threat['group_id'],
                "group_order" => $threat['group_order'],
                "group_name" => $escaper->escapeHtml($threat['group_name']),
                "number" => $escaper->escapeHtml($threat['number']),
                "name" => $escaper->escapeHtml($threat['name']),
                "description" => $escaper->escapeHtml($threat['description']),
                "actions" => "<a href='javascript:void();' class='edit_threat_catalog' data-id='".$threat['id']."' style='display:inline;'><i class='fa fa-edit'></i></a>&nbsp;&nbsp;&nbsp;<a href='javascript:void();' class='delete_threat_catalog' data-id='".$threat['id']."' style='display:inline;'><i class='fa fa-trash'></i></a>",
            );
        }
        $draw = $escaper->escapeHtml($_GET['draw']);
        $result = array(
            'draw' => $draw,
            'data' => $rows,
            'recordsTotal' => count($threat_catalogs),
            'recordsFiltered' => count($threat_catalogs),
        );
        echo json_encode($result);
        exit;
}
/****************************************************
 * FUNCTION: SWAP RISK/THREAT CATALOG GROUP ORDERS  *
 ****************************************************/
function swapGroupCatalogAPI() {
    global $lang, $escaper;

    api_guard_system_admin();

    $type = !empty($_POST['type']) && in_array($_POST['type'], ['risk', 'threat']) ? $_POST['type'] : false;
        if (!$type) {
            set_alert(true, "bad", $lang['YouNeedToSpecifyATypeParameter']);
            json_response(400, get_alert(true), NULL);
        }

        $group1_id = (int)$_POST['group1_id'];
        $group2_id = (int)$_POST['group2_id'];

        if (!$group1_id || !$group2_id || $group1_id === $group2_id) {
            set_alert(true, "bad", $lang['InvalidGroups']);
            json_response(400, get_alert(true), NULL);
        }

        $db = db_open();

        // Get the order values from group 1 and 2
        // I'd rather not use orders coming from the UI
        $stmt = $db->prepare("
            SELECT `order` FROM `{$type}_grouping` WHERE `value` = :group_id;
        ");
        $stmt->bindParam(":group_id", $group1_id, PDO::PARAM_INT);
        $stmt->execute();
        $group1_order = $stmt->fetchColumn();

        $stmt = $db->prepare("
            SELECT `order` FROM `{$type}_grouping` WHERE `value` = :group_id;
        ");
        $stmt->bindParam(":group_id", $group2_id, PDO::PARAM_INT);
        $stmt->execute();
        $group2_order = $stmt->fetchColumn();

        // Update the orders based on the orders got from the DB
        $stmt = $db->prepare("
            UPDATE
                `{$type}_grouping`
            SET `order` = CASE
                    WHEN (`order` = :group1) THEN :group2
                    WHEN (`order` = :group2) THEN :group1
                END
            WHERE
                `order` IN (:group1, :group2);
        ");
        $stmt->bindParam(":group1", $group1_order, PDO::PARAM_INT);
        $stmt->bindParam(":group2", $group2_order, PDO::PARAM_INT);
        $stmt->execute();

        db_close($db);

        set_alert(true, "good", $lang['OrderUpdatedSuccessfully']);
        json_response(200, get_alert(true), NULL);
}

/****************************************
 * FUNCTION: GET RISK CATALOG DETAIL    *
 ****************************************/
function getRiskCatalogAPI()
{
    global $lang, $escaper;

    api_guard_system_admin();

    if (isset($_GET['risk_id']))
    {
        $id = $_GET['risk_id'];
        $result = get_risk_catalog($id);
        // Display an alert
        json_response(200, "Get risk catalog by ID", ["risk" => $result]);
    }
}

/***************************************
 * FUNCTION: GET THREAT CATALOG DETAIL *
 ***************************************/
function getThreatCatalogAPI()
{
    global $lang, $escaper;

    api_guard_system_admin();

    if (isset($_GET['threat_id']))
    {
        $id = $_GET['threat_id'];
        $result = get_threat_catalog($id);
        // Display an alert
        json_response(200, "Get threat catalog by ID", ["threat" => $result]);
    }
}

/****************************************
 * FUNCTION: UPDATE RISK CATALOG ORDER  *
 ****************************************/
function updateRiskCatalogOrderAPI()
{
    global $lang, $escaper;

    api_guard_system_admin();

    if (isset($_POST['orders']))
    {
        $orders = $_POST['orders'];
        update_risk_catalog_order($orders);
        // Display an alert
        set_alert(true, "good", $lang['OrderUpdatedSuccessfully']);
        json_response(200, get_alert(true), NULL);
    }

    return true;
}

/******************************************
 * FUNCTION: UPDATE THREAT CATALOG ORDER  *
 ******************************************/
function updateThreatCatalogOrderAPI()
{
    global $lang, $escaper;

    api_guard_system_admin();

    if (isset($_POST['orders']))
    {
        $orders = $_POST['orders'];
        update_threat_catalog_order($orders);
        // Display an alert
        set_alert(true, "good", $lang['OrderUpdatedSuccessfully']);
        json_response(200, get_alert(true), NULL);
    }

    return true;
}

/******************************
 * FUNCTION: ADD RISK CATALOG *
 ******************************/
function addRiskCatalogAPI() {

    global $lang, $escaper;

    api_guard_system_admin();

        $data = array(
            "number" => !empty($_POST['number']) ? trim($_POST['number']) : "",
            "grouping" => isset($_POST['grouping']) ? $_POST['grouping'] : 0,
            "name" => !empty($_POST['name']) ? trim($_POST['name']) : "",
            "description" => isset($_POST['description']) ? $_POST['description'] : "",
            "function" => isset($_POST['function']) ? $_POST['function'] : 0,
        );

        if (!$data["number"]) {

            // Display an alert
            set_alert(true, "bad", _lang('FieldRequired', array("field"=>$lang['Risk'])));
            json_response(400, get_alert(true), NULL);

        } else if (!$data["name"]) {

            // Display an alert
            set_alert(true, "bad", _lang('FieldRequired', array("field"=>$lang['RiskEvent'])));
            json_response(400, get_alert(true), NULL);

        } else {

            // Add Risk Catalog
            add_risk_catalog($data);

            // Display an alert
            set_alert(true, "good", $escaper->escapeHtml($lang["ANewRiskCatalogItemWasAddedSuccessfully"]));
            json_response(200, get_alert(true), NULL);

        }

}

/********************************
 * FUNCTION: ADD THREAT CATALOG *
 ********************************/
function addThreatCatalogAPI() {

    global $lang, $escaper;

    api_guard_system_admin();
        
        $data = array(
            "number" => !empty($_POST['number']) ? trim($_POST['number']) : "",
            "grouping" => isset($_POST['grouping']) ? $_POST['grouping'] : 0,
            "name" => !empty($_POST['name']) ? trim($_POST['name']) : "",
            "description" => isset($_POST['description']) ? $_POST['description'] : "",
        );

        if (!$data["number"]) {

            // Display an alert
            set_alert(true, "bad", _lang('FieldRequired', array("field"=>$lang['Threat'])));
            json_response(400, get_alert(true), NULL);

        } elseif (!$data["name"]) {

            // Display an alert
            set_alert(true, "bad", _lang('FieldRequired', array("field"=>$lang['ThreatEvent'])));
            json_response(400, get_alert(true), NULL);

        } else {

            // Add Threat Catalog
            add_threat_catalog($data);

            // Display an alert
            set_alert(true, "good", $escaper->escapeHtml($lang["ANewThreatCatalogItemWasAddedSuccessfully"]));
            json_response(200, get_alert(true), NULL);

        }

}

/*********************************
 * FUNCTION: UPDATE RISK CATALOG *
 *********************************/
function updateRiskCatalogAPI() {

    global $lang, $escaper;

    api_guard_system_admin();

        $data = array(
            "id" => isset($_POST['id']) ? $_POST['id'] : "",
            "number" => !empty($_POST['number']) ? trim($_POST['number']) : "",
            "grouping" => isset($_POST['grouping']) ? $_POST['grouping'] : 0,
            "name" => !empty($_POST['name']) ? trim($_POST['name']) : "",
            "description" => isset($_POST['description']) ? $_POST['description'] : "",
            "function" => isset($_POST['function']) ? $_POST['function'] : 0,
        );

        if (!$data["id"]) {

            // Display an alert
            set_alert(true, "bad", $escaper->escapeHtml($lang["TheDataIDWasNotAValidValue"]));
            json_response(400, get_alert(true), NULL);

        } elseif (!$data["number"]) {

            // Display an alert
            set_alert(true, "bad", _lang('FieldRequired', array("field"=>$lang['Risk'])));
            json_response(400, get_alert(true), NULL);

        } elseif (!$data["name"]) {
            
            // Display an alert
            set_alert(true, "bad", _lang('FieldRequired', array("field"=>$lang['RiskEvent'])));
            json_response(400, get_alert(true), NULL);

        } else {

            // Update Risk Catalog
            update_risk_catalog($data);

            // Display an alert
            set_alert(true, "good", $escaper->escapeHtml($lang["AnExistingRiskCatalogItemWasUpdatedSuccessfully"]));
            json_response(200, get_alert(true), NULL);

        }

}

/***********************************
 * FUNCTION: UPDATE THREAT CATALOG *
 ***********************************/
function updateThreatCatalogAPI() {

    global $lang, $escaper;

    api_guard_system_admin();

        $data = array(
            "id" => isset($_POST['id']) ? $_POST['id'] : "",
            "number" => !empty($_POST['number']) ? trim($_POST['number']) : "",
            "grouping" => isset($_POST['grouping']) ? $_POST['grouping'] : 0,
            "name" => !empty($_POST['name']) ? trim($_POST['name']) : "",
            "description" => isset($_POST['description']) ? $_POST['description'] : "",
        );

        if (!$data["id"]) {

            // Display an alert
            set_alert(true, "bad", $escaper->escapeHtml($lang["TheDataIDWasNotAValidValue"]));
            json_response(400, get_alert(true), NULL);

        } elseif (!$data["number"]) {

            // Display an alert
            set_alert(true, "bad", _lang('FieldRequired', array("field"=>$lang['Threat'])));
            json_response(400, get_alert(true), NULL);

        } elseif (!$data["name"]) {

            // Display an alert
            set_alert(true, "bad", _lang('FieldRequired', array("field"=>$lang['ThreatEvent'])));
            json_response(400, get_alert(true), NULL);

        } else {

            // Update Threat Catalog
            update_threat_catalog($data);

            // Display an alert
            set_alert(true, "good", $escaper->escapeHtml($lang["AnExistingThreatCatalogItemWasUpdatedSuccessfully"]));
            json_response(200, get_alert(true), NULL);

        }

}

/*********************************
 * FUNCTION: DELETE RISK CATALOG *
 *********************************/
function deleteRiskCatalogAPI() {

    global $lang, $escaper;

    api_guard_system_admin();

        $id = isset($_POST['id']) ? $_POST['id'] : "";

        if (!$id) {

            // Display an alert
            set_alert(true, "bad", "The data ID was not a valid value.  Please try again.");

        } else {

            delete_risk_catalog($id);

            // Display an alert
            set_alert(true, "good", $escaper->escapeHtml($lang['AnExistingRiskCatalogItemWasDeletedSuccessfully']));

        }

        json_response(200, get_alert(true), NULL);
        return true;

}

/***********************************
 * FUNCTION: DELETE THREAT CATALOG *
 ***********************************/
function deleteThreatCatalogAPI() {

    global $lang, $escaper;

    api_guard_system_admin();

        $id = isset($_POST['id']) ? $_POST['id'] : "";
        
        if (!$id) {

            // Display an alert
            set_alert(true, "bad", "The data ID was not a valid value.  Please try again.");

        } else {

            delete_threat_catalog($id);
            
            // Display an alert
            set_alert(true, "good", $escaper->escapeHtml($lang['AnExistingThreatCatalogItemWasDeletedSuccessfully']));

        }

        json_response(200, get_alert(true), NULL);
        return true;

}

/**********************************************
 * FUNCTION: SAVE CUSTOM DISPLAY SETTINGS API *
 *********************************************/
function saveCustomPlanMitigationDisplaySettingsAPI(){
    global $escaper, $lang;
    api_guard_permission('riskmanagement');
    if(isset($_POST["risk_columns"]) && isset($_POST["mitigation_columns"]) && isset($_POST["review_columns"])){
        $data = array(
            "risk_colums" => $_POST["risk_columns"],
            "mitigation_colums" => $_POST["mitigation_columns"],
            "review_colums" => $_POST["review_columns"],
        );
        save_custom_risk_display_settings("custom_plan_mitigation_display_settings", $data);
        set_alert(true, "good", $lang['SavedSuccess']);
        json_response(200, get_alert(true), null);
    } else {
        set_alert(true, "bad", $lang['NoDataAvailable']);
        json_response(400, get_alert(true), NULL);
    }
    return;
}
function saveCustomPerformReviewsDisplaySettingsAPI(){
    global $escaper, $lang;
    api_guard_permission('riskmanagement');
    if(isset($_POST["risk_columns"]) && isset($_POST["mitigation_columns"]) && isset($_POST["review_columns"])){
        $data = array(
            "risk_colums" => $_POST["risk_columns"],
            "mitigation_colums" => $_POST["mitigation_columns"],
            "review_colums" => $_POST["review_columns"],
        );
        save_custom_risk_display_settings("custom_perform_reviews_display_settings", $data);
        set_alert(true, "good", $lang['SavedSuccess']);
        json_response(200, get_alert(true), null);
    } else {
        set_alert(true, "bad", $lang['NoDataAvailable']);
        json_response(400, get_alert(true), NULL);
    }
    return;
}
function saveCustomReviewregularlyDisplaySettingsAPI(){
    global $escaper, $lang;
    api_guard_permission('riskmanagement');
    if(isset($_POST["risk_columns"]) && isset($_POST["mitigation_columns"]) && isset($_POST["review_columns"])){
        $data = array(
            "risk_colums" => $_POST["risk_columns"],
            "mitigation_colums" => $_POST["mitigation_columns"],
            "review_colums" => $_POST["review_columns"],
        );
        save_custom_risk_display_settings("custom_reviewregularly_display_settings", $data);
        set_alert(true, "good", $lang['SavedSuccess']);
        json_response(200, get_alert(true), null);
    } else {
        set_alert(true, "bad", $lang['NoDataAvailable']);
        json_response(400, get_alert(true), NULL);
    }
    return;
}

/***********************************************************************************
 * NEXT SECTION CONTAINS FUNCTIONS DEDICATED TO FIXING FILE UPLOAD ENCODING ISSUES *
 ***********************************************************************************/
function getFilesWithEncodingIssuesDatatableResponse() {

    api_guard_system_admin();

        global $lang;
        global $escaper;
        
        $draw = (int)$_GET['draw'];
        
        $order_column = isset($_GET['order'][0]['column']) ? (int)$_GET['order'][0]['column'] : 0;
        $order_dir = $escaper->escapeHtml($_GET['order'][0]['dir']) == "asc" ? "asc" : "desc";
        $offset = (int)$_GET['start'];
        $page_size = (int)$_GET['length'];
        
        $type = isset($_GET['type']) && in_array($_GET['type'], ['risk', 'compliance', 'questionnaire']) ? $_GET['type'] : 'risk';

        list($recordsTotal, $fileList) = get_files_with_encoding_issues($type, $order_column, $order_dir, $offset, $page_size);
        
        $data = array();
        
        foreach ($fileList as $file) {
            $file_name = $file['file_name'];
            $unique_name = $file['unique_name'];
            
            $row = [];
            switch ($type) {
                case 'risk':
                    $row['id'] = render_risk_link(convert_id($file['risk_id']), $file);
                    $row['subject'] = $escaper->escapeHtml(try_decrypt($file['subject']));
                    $row['view_type'] = $escaper->escapeHtml($lang[(int)$file['view_type'] === 1 ? 'Risk' : 'Mitigation']);
                break;
                case 'compliance':
                    
                    if ($file['ref_type'] === 'test_audit') {
                        
                        $closed = ((int)$file['status'] === (int)get_setting("closed_audit_status"));

                        $row['name'] = "<a target='_blank' href='../compliance/" . ($closed ? 'view_test' : 'testing') . ".php?id=" . $escaper->escapeHtml($file['id']) . "'>" . $escaper->escapeHtml($file['name']) . "</a>";
                    } else {
                        $row['name'] = $escaper->escapeHtml($file['name']);
                    }
                    
                    
                    $row['ref_type'] = $escaper->escapeHtml($lang['ref_type_' . $file['ref_type']]);
                break;
                case 'questionnaire':

                    $row['name'] = "<a target='_blank' href='../assessments/questionnaire_results.php?action=full_view&token=" . $escaper->escapeHtml($file['token']) . "'>" . $escaper->escapeHtml($file['name']) . "</a>";

                    $row['type'] = $escaper->escapeHtml($lang[$file['type']]);
                break;
            }

            $uploader = "
                <div class='file-uploader'>
                    <input type='text' class='form-control readonly' style='width: 50%; margin-bottom: 0px; cursor: default; padding: 2px 10px; height: 90%;'/>
                    <label for='file-upload-{$unique_name}' class='btn' style='padding: 2px 15px;'>" . $escaper->escapeHtml($lang['ChooseFile']) . "</label>
                    <span class='file-size'>
                        <label for=''></label>
                    </span>
                    <input type='file' id='file-upload-{$unique_name}' name='file' class='hidden-file-upload active' />
                </div>";
            
            
            $row['file_name'] = $escaper->escapeHtml($file_name);
            $row['file_uploader'] = $uploader;
            $row['unique_name'] = $unique_name;
            
            $data[] = $row;
            
        }
        $result = array(
            'draw' => $draw,
            'data' => $data,
            'recordsTotal' => $recordsTotal,
            'recordsFiltered' => $recordsTotal,
        );
        echo json_encode($result);
        exit;
}

function uploadFileToFixFileEncodingIssue() {

    api_guard_system_admin();

    if (empty($_FILES) || count($_FILES) !== 1) {
        unauthorized_access();
        return;
    }

        global $lang, $escaper;

        if (!isset($_FILES['file'])) {
            set_alert(true, "bad", $lang['InvalidRequest']);
            json_response(400, get_alert(true), NULL);
        }

        $type = isset($_POST['type']) && in_array($_POST['type'], ['risk', 'compliance', 'questionnaire']) ? $_POST['type'] : false;

        if (!$type) {
            set_alert(true, "bad", $lang['YouNeedToSpecifyATypeParameter']);
            json_response(400, get_alert(true), NULL);
        }

        // If the user wants to upload a `questionnaire` type file, check if the assessment extra file exists
        if ($type === 'questionnaire') {
            if(file_exists(realpath(__DIR__ . '/../extras/assessments/index.php'))) {
                // Include the file
                require_once(realpath(__DIR__ . '/../extras/assessments/index.php'));
            } else {
                set_alert(true, "bad", $lang['NoPermissionForAssessments']);
                json_response(400, get_alert(true), NULL);
            }
        }

        $unique_name = $_POST['unique_name'];

        $file_info = get_encoding_issue_file_info($type, $unique_name);

        if (!$file_info) {
            set_alert(true, "bad", $lang['InvalidUniqueName']);
            json_response(400, get_alert(true), NULL);
        }

        switch($type) {
            case 'risk':
                $log_type = 'risk';
                $error = upload_file($file_info['risk_id'], $_FILES['file'], $file_info['view_type']);
                if ($error === 1) {
                    delete_db_file($unique_name);
                } else {
                    json_response(400, $escaper->escapeHtml($error), NULL);
                }
            break;
            case 'compliance':
                $log_type = 'test_audit';
                $files = array(
                    'name' => [$_FILES['file']['name']],
                    'type' => [$_FILES['file']['type']],
                    'tmp_name' => [$_FILES['file']['tmp_name']],
                    'size' => [$_FILES['file']['size']],
                    'error' => [$_FILES['file']['error']]
                );

                if ($file_info['ref_type'] === 'test_audit') {

                    list($status, $_, $errors) = upload_compliance_files($file_info['ref_id'], "test_audit", $files);

                    if($status){
                        delete_compliance_file($file_info['id']);
                    } else {
                        json_response(400, $escaper->escapeHtml($errors[0]), NULL);
                        return;
                    }
                } elseif ($file_info['ref_type'] === 'exceptions') {

                    list($status, $file_ids, $errors) = upload_compliance_files($file_info['ref_id'], "exceptions", $files);

                    if (!$status) {
                        json_response(400, $escaper->escapeHtml($errors[0]), NULL);
                        return;
                    } else {

                        $db = db_open();

                        $stmt = $db->prepare("UPDATE `document_exceptions` SET file_id=:file_id WHERE value=:id");
                        $stmt->bindParam(":file_id", $file_ids[0], PDO::PARAM_INT);
                        $stmt->bindParam(":id", $file_info['ref_id'], PDO::PARAM_INT);
                        $stmt->execute();

                        db_close($db);

                        delete_compliance_file($file_info['id']);
                    }
                } elseif ($file_info['ref_type'] === 'documents') {

                    list($status, $file_ids, $errors) = upload_compliance_files($file_info['ref_id'], "documents", $files, $file_info['version']);

                    if (!$status) {
                        json_response(400, $escaper->escapeHtml($errors[0]), NULL);
                        return;
                    } else {
                        // Open the database connection
                        $db = db_open();

                        $stmt = $db->prepare("UPDATE `documents` SET file_id=:file_id WHERE id=:id");
                        $stmt->bindParam(":file_id", $file_ids[0], PDO::PARAM_INT);
                        $stmt->bindParam(":id", $file_info['ref_id'], PDO::PARAM_INT);
                        $stmt->execute();

                        db_close($db);

                        delete_compliance_file($file_info['id']);
                    }
                }
            break;
            case 'questionnaire':
                $log_type = 'questionnaire';
                $files = array(
                    'name' => [$_FILES['file']['name']],
                    'type' => [$_FILES['file']['type']],
                    'tmp_name' => [$_FILES['file']['tmp_name']],
                    'size' => [$_FILES['file']['size']],
                    'error' => [$_FILES['file']['error']]
                );

                // It's ok to use the same logic for files attached to the answer or the questionnaire as in case of the file attached to the questionnaire
                // the files `template_id`, `question_id` and `parent_question_id` will be 0 anyway(this is the default what's used whe those parameters aren't present)
                $result = upload_questionnaire_files($file_info['tracking_id'], $files, $file_info['template_id'], $file_info['question_id'], $file_info['parent_question_id']);

                // Check if there was an error
                if($result['status'] !== true && is_array($result['data'])){
                    json_response(400, $escaper->escapeHtml($result['data'][0]), NULL);
                    return;
                } else { // Delete the original file if everything went well with the upload
                    delete_assessment_file($file_info['id']);
                }
            break;
        }
        $setting_name = "file_encoding_issues_count_{$type}";

        $old_count = (int)get_setting($setting_name);
        $count = $old_count - 1;

        // Refresh the numbers in the database
        if ($count > 0) {
            update_or_insert_setting($setting_name, $count);
            write_log(0, $_SESSION['uid'], _lang('EncodingIssueCountUpdated', ['type' => $type, 'old_count' => $old_count, 'count' => $count]), $log_type);
        } else {
            // If all files of this type are supposedly fixed check if they really are
            refresh_file_encoding_issue_counts($type);
        }
}

/***************************************************************************************
 * END OF SECTION CONTAINING FUNCTIONS DEDICATED TO FIXING FILE UPLOAD ENCODING ISSUES *
 ***************************************************************************************/



/*****************************************************
 * FUNCTION: REPORTS - All Open Risks Assigned to Me *
 * The My Open Risk Report datatable's API function  *
 *****************************************************/
function my_open_risk_datatable() {
    global $escaper;

    api_guard_my_risk_views();

    $draw   = $escaper->escapeHtml($_POST['draw']);

    $start  = $_POST['start'] ? (int)$_POST['start'] : 0;
    $length = $_POST['length'] ? (int)$_POST['length'] : 10;
    $orderColumnIndex = isset($_POST['order'][0]['column']) ? $_POST['order'][0]['column'] : "";
    $orderColumnName = isset($_POST['columns'][$orderColumnIndex]['name']) ? $_POST['columns'][$orderColumnIndex]['name'] : null;
    $orderDir = isset($_POST['order'][0]['dir']) && strtoupper($_POST['order'][0]['dir']) === 'ASC'? "ASC" : 'DESC';
    $column_filters = [];
    for ( $i=0 ; $i<count($_POST['columns']) ; $i++ ) {
        if ( isset($_POST['columns'][$i]) && $_POST['columns'][$i]['searchable'] == "true" && $_POST['columns'][$i]['search']['value'] != '' ) {
            $column_filters[$_POST['columns'][$i]['name']] = $_POST['columns'][$i]['search']['value'];
        }
    }

    switch ($orderColumnName) {
        case "owner":
            $sort = "ORDER BY owner_u.name {$orderDir}, b.`id` ASC";
            break;

        case "team":
            $sort = "ORDER BY MIN(t.name) {$orderDir}, b.`id` ASC";
            break;

        case "id":
            $sort = "ORDER BY b.`id` {$orderDir}";
            break;

        case "risk_code":
            $sort = "ORDER BY b.`risk_code` {$orderDir}, b.`id` ASC";
            break;

        case "risk_status":
            $sort = "ORDER BY b.`status` {$orderDir}, b.`id` ASC";
            break;

        case "subject":
            // If the encryption extra is enabled, sort by order_by_subject field
            if (encryption_extra()) {
                $sort = "ORDER BY b.`order_by_subject` {$orderDir}, b.`id` ASC";
            } else {
                $sort = "ORDER BY b.`subject` {$orderDir}, b.`id` ASC";
            }
            break;

        case "submission_date":
            $sort = "ORDER BY b.`submission_date` {$orderDir}, b.`id` ASC";
            break;

        case "current_risk":
            // ADDED: prefer denormalized risks.risk_score_current (no JOIN recompute)
            if (function_exists('field_exists_in_table') && field_exists_in_table('risk_score_current', 'risks')) {
                $sort = "ORDER BY b.`risk_score_current` {$orderDir}, b.`id` ASC";
            } else {
                $sort = "ORDER BY a.`current_risk` {$orderDir}, b.`id` ASC";
            }
            break;

        case "residual_risk_new":
            // ADDED: prefer denormalized risks.risk_score_target
            if (function_exists('field_exists_in_table') && field_exists_in_table('risk_score_target', 'risks')) {
                $sort = "ORDER BY b.`risk_score_target` {$orderDir}, b.`id` ASC";
            } else {
                $sort = "ORDER BY a.`residual_risk_new` {$orderDir}, b.`id` ASC";
            }
            break;

        case "score":
        default:
            $sort = "ORDER BY a.calculated_risk {$orderDir}, b.`id` ASC";
            break;
    }
    // Open the database connection
    $db = db_open();

    // If we're sorting in PHP($sort = false) or all the data is requested($length=-1)
    // then we're requesting all the data

    $filtering_where = "";
 
    $bind_params = [];
    $manual_column_filters = [];
    foreach($column_filters as $name => $column_filter){
        if($name == "risk_status"){
            $filtering_where .= " AND b.status LIKE :risk_status ";
            $bind_params[$name] = "%{$column_filter}%";
        } elseif($name == "score"){
            $filtering_where .= " AND a.calculated_risk LIKE :score ";
            $bind_params[$name] = "%{$column_filter}%";
        } elseif($name == "current_risk"){
            $filtering_where .= " AND a.current_risk LIKE :current_risk ";
            $bind_params[$name] = "%{$column_filter}%";
        } elseif($name == "residual_risk_new"){
            $filtering_where .= " AND a.target_risk LIKE :residual_risk_new ";
            $bind_params[$name] = "%{$column_filter}%";
        } else {
            $manual_column_filters[$name] = $column_filter;
        }
    }
    if (!function_exists('risk_calculation_defer_score_sort_plan')) {
        require_once realpath(__DIR__ . '/risk_calculation.php');
    }
    $defer_score_sort = risk_calculation_defer_score_sort_plan($orderColumnName, null, 'b');
    if (!empty($defer_score_sort['defer'])) {
        $sort = $defer_score_sort['neutral_sort'];
    }
    $limit = empty($defer_score_sort['defer']) && $sort !== false && $length > 0 && !$manual_column_filters ? "LIMIT {$start}, {$length}" : "";

    // The My Risks table has no approval-status control. Only apply the
    // filter when a caller explicitly asks for it; otherwise PENDING_APPROVAL
    // risks would silently disappear from their owner's list while the Excel
    // export (which is not approval-filtered) still contains them.
    $approval_sql = (isset($_GET['approval_status']) || isset($_POST['approval_status']))
        ? reporting_approval_filter_sql('b')
        : '';

    // My Risks (reports/index.php) shows only risks owned by the current user.
    $my_open_risk_rbac = ' AND b.owner = :owner_uid ';
    $bind_params['owner_uid'] = (int) $_SESSION['uid'];

    // If the team separation extra is not enabled
    if (!team_separation_extra())
    {
        // Query the database
        $sql = "
            SELECT SQL_CALC_FOUND_ROWS
                a.calculated_risk,
                a.current_risk,
                a.target_risk AS residual_risk_new,
                a.current_likelihood,
                a.current_impact,
                a.target_likelihood,
                a.target_impact,
                a.scoring_method,
                a.CLASSIC_likelihood,
                a.CLASSIC_impact,
                b.*,
                b.risk_code,
                MAX(owner_u.name) AS owner_name,
                GROUP_CONCAT(DISTINCT t.name SEPARATOR ', ') AS team_names
            FROM risk_scoring a
                LEFT JOIN risks b ON a.id = b.id
                LEFT JOIN risk_to_team rtt ON b.id = rtt.risk_id
                LEFT JOIN team t ON rtt.team_id = t.value
                LEFT JOIN user owner_u ON b.owner = owner_u.value
            WHERE
                b.status != \"Closed\"" . $my_open_risk_rbac . $filtering_where . $approval_sql . "
            GROUP BY b.id
            {$sort}
            {$limit};
        ";
    }
    else
    {
        // Include the team separation extra
        require_once(realpath(__DIR__ . '/../extras/separation/index.php'));

        // Get the separation query string
        $separation_query = get_user_teams_query("b", false, true);

        // Query the database
        $sql = "
            SELECT SQL_CALC_FOUND_ROWS
                a.calculated_risk,
                a.current_risk,
                a.target_risk AS residual_risk_new,
                a.current_likelihood,
                a.current_impact,
                a.target_likelihood,
                a.target_impact,
                a.scoring_method,
                a.CLASSIC_likelihood,
                a.CLASSIC_impact,
                b.*,
                b.risk_code,
                MAX(owner_u.name) AS owner_name,
                GROUP_CONCAT(DISTINCT t.name SEPARATOR ', ') AS team_names
            FROM risk_scoring a
                LEFT JOIN risks b ON a.id = b.id
                LEFT JOIN risk_to_team rtt ON b.id = rtt.risk_id
                LEFT JOIN team t ON rtt.team_id = t.value
                LEFT JOIN user owner_u ON b.owner = owner_u.value
                LEFT JOIN risk_to_additional_stakeholder rtas ON b.id = rtas.risk_id
            WHERE
                b.status != \"Closed\"" . $my_open_risk_rbac . $filtering_where . $separation_query . $approval_sql . "
            GROUP BY b.id
            {$sort}
            {$limit};
        ";
    }

    $stmt = $db->prepare($sql);

    foreach($bind_params as $name => $bind_param){
        $stmt->bindParam(":{$name}", $bind_param);
    }
    $stmt->execute();

    // Store the results in the array
    $risks = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    // Get the result count
    $stmt = $db->prepare("SELECT FOUND_ROWS();");
    $stmt->execute();
    $rowCount = $stmt->fetchColumn();

    // Close the database connection
    db_close($db);

    if (!empty($defer_score_sort['defer'])) {
        $defer_result = risk_calculation_apply_deferred_score_sort_and_page(
            $risks,
            $defer_score_sort['leg'],
            $orderDir,
            $manual_column_filters ? 0 : $start,
            ($manual_column_filters || $length <= 0) ? 0 : $length
        );
        $risks = $defer_result['rows'];
        if (!$manual_column_filters) {
            $rowCount = $defer_result['total'];
        }
    }

    $risk_levels = get_risk_levels();

    // Prefer denormalized risks.* scores (no CE recompute). SSOT bulk only when debug_recompute.
    $debug_recompute = !empty($GLOBALS['risk_score_debug_recompute'])
        || (isset($_REQUEST['debug_recompute']) && (string) $_REQUEST['debug_recompute'] === '1');
    $GLOBALS['risk_score_debug_recompute'] = $debug_recompute;

    $ssot_bulk = null;
    if ($debug_recompute) {
        if (!function_exists('risk_calculation_prefetch_ssot_bulk')) {
            require_once realpath(__DIR__ . '/risk_calculation.php');
        }
        $ssot_bulk = risk_calculation_prefetch_ssot_bulk($risks);
    } elseif (!function_exists('risk_calculation_datatable_score_values')) {
        require_once realpath(__DIR__ . '/risk_calculation.php');
    }

    // Assembling the response
    $datas = array();
    $debug_mismatches = [];
    foreach($risks as $risk){

        $risk['id'] = (int)risk_get_display_id((int) $risk['id']);

        $color = get_risk_color_from_levels_for_scoring($risk, $risk_levels, 'inherent', $risk['calculated_risk'] ?? null);

        $subject = try_decrypt($risk['subject']);
        $submission_date = format_datetime($risk['submission_date'], "", "g:i A T");
        $owner_name = isset($risk['owner_name']) ? try_decrypt($risk['owner_name']) : '';
        $team_names = (string)($risk['team_names'] ?? '');

        $ssot_scores = risk_calculation_datatable_score_values($risk, $ssot_bulk ?? null);
        $current_risk_value = $ssot_scores['current'];
        $current_risk_color = get_risk_color_from_levels_for_scoring($risk, $risk_levels, 'current', $current_risk_value);

        $target_risk_value = $ssot_scores['target'];
        $target_risk_color = get_risk_color_from_levels_for_scoring($risk, $risk_levels, 'residual', $target_risk_value);

        if ($debug_recompute) {
            $service = realpath(__DIR__ . '/services/RiskScoreService.php');
            if ($service && is_readable($service)) {
                require_once $service;
            }
            if (function_exists('risk_score_service_debug_compare')) {
                $cmp = risk_score_service_debug_compare($risk['id']);
                if (empty($cmp['ok'])) {
                    $debug_mismatches[] = $cmp;
                }
            }
        }

        $data = array(
            render_risk_link($risk['id'], $risk, '', 'open-in-new-tab', true, false),
            $escaper->escapeHtml($risk['status']),
            $escaper->escapeHtml($subject),
            render_risk_cell_for_scoring_leg($risk['calculated_risk'], $color, $risk, 'inherent'),
            render_risk_cell_for_scoring_leg($current_risk_value, $current_risk_color, $risk, 'current'),
            render_risk_cell_for_scoring_leg($target_risk_value, $target_risk_color, $risk, 'residual'),
            $escaper->escapeHtml(date(get_default_datetime_format("g:i A T"), strtotime($risk['submission_date']))),
            $escaper->escapeHtml($owner_name),
            $escaper->escapeHtml($team_names)
        );
        $success = true;
        foreach($manual_column_filters as $column_name => $val){
            if($column_name == "id") {
                // Match the ID column by either the displayed risk_code
                // (e.g. TTDBCL-1334) or the internal numeric id.
                if( !risk_matches_id_filter($risk, $val) ){
                    $success = false;
                    break;
                }
            } else if($column_name == "subject") {
                if( stripos($subject, $val) === false ){
                    $success = false;
                    break;
                }
            } else if($column_name == "submission_date") {
                if( stripos($submission_date, $val) === false ){
                    $success = false;
                    break;
                }
            } else if($column_name == "owner") {
                if( stripos($owner_name, $val) === false ){
                    $success = false;
                    break;
                }
            } else if($column_name == "team") {
                if( stripos($team_names, $val) === false ){
                    $success = false;
                    break;
                }
            }
        }

        if($success) $datas[] = $data;
    }
    if($manual_column_filters){
        $datas_by_page = [];
        if($length > 0)
        {
            for($i=$start; $i<count($datas) && $i<$start + $length; $i++){
                $datas_by_page[] = $datas[$i];
            }
        }
        else
        {
            $datas_by_page = $datas;
        }
        $rowCount = count($datas);
    } else {
        $datas_by_page = $datas;
    }

    $results = array(
        "draw" => $draw,
        "recordsTotal" => $rowCount,
        "recordsFiltered" => $rowCount,
        "data" => $datas_by_page
    );
    if (!empty($debug_recompute) && !empty($debug_mismatches)) {
        $results['debug_recompute_mismatches'] = $debug_mismatches;
        $results['debug_recompute'] = true;
    }

    // Return a JSON response
    echo json_encode($results);
}

/*****************************************************
 * FUNCTION: REPORTS - All Closed Risks Assigned to Me *
 * The My Closed Risk Report datatable's API function  *
 *****************************************************/
function my_closed_risk_datatable() {
    global $escaper;

    api_guard_my_risk_views();

    $draw   = $escaper->escapeHtml($_POST['draw']);

    $start  = $_POST['start'] ? (int)$_POST['start'] : 0;
    $length = $_POST['length'] ? (int)$_POST['length'] : 10;
    $orderColumnIndex = isset($_POST['order'][0]['column']) ? $_POST['order'][0]['column'] : "";
    $orderColumnName = isset($_POST['columns'][$orderColumnIndex]['name']) ? $_POST['columns'][$orderColumnIndex]['name'] : null;
    $orderDir = isset($_POST['order'][0]['dir']) && strtoupper($_POST['order'][0]['dir']) === 'ASC'? "ASC" : 'DESC';
    $column_filters = [];
    for ( $i=0 ; $i<count($_POST['columns']) ; $i++ ) {
        if ( isset($_POST['columns'][$i]) && $_POST['columns'][$i]['searchable'] == "true" && $_POST['columns'][$i]['search']['value'] != '' ) {
            $column_filters[$_POST['columns'][$i]['name']] = $_POST['columns'][$i]['search']['value'];
        }
    }

    switch ($orderColumnName) {
        case "id":
            $sort = "ORDER BY b.`id` {$orderDir}";
            break;

        case "risk_code":
            $sort = "ORDER BY b.`risk_code` {$orderDir}, b.`id` ASC";
            break;

        case "risk_status":
            $sort = "ORDER BY b.`status` {$orderDir}, b.`id` ASC";
            break;

        case "subject":
            // If the encryption extra is enabled, sort by order_by_subject field
            if (encryption_extra()) {
                $sort = "ORDER BY b.`order_by_subject` {$orderDir}, b.`id` ASC";
            } else {
                $sort = "ORDER BY b.`subject` {$orderDir}, b.`id` ASC";
            }
            break;

        case "closure_date":
            $sort = "ORDER BY b.`closure_date` {$orderDir}, b.`id` ASC";
            break;

        case "closed_by":
            $sort = "ORDER BY u.`name` {$orderDir}, b.`id` ASC";
            break;

        case "close_reason":
            $sort = "ORDER BY cr.`name` {$orderDir}, b.`id` ASC";
            break;

        case "current_risk":
            $sort = "ORDER BY a.`current_risk` {$orderDir}, b.`id` ASC";
            break;

        case "residual_risk_new":
            $sort = "ORDER BY a.`residual_risk_new` {$orderDir}, b.`id` ASC";
            break;

        case "score":
        default:
            $sort = "ORDER BY a.calculated_risk {$orderDir}, b.`id` ASC";
            break;
    }
    // Open the database connection
    $db = db_open();

    // If we're sorting in PHP($sort = false) or all the data is requested($length=-1)
    // then we're requesting all the data

    $filtering_where = "";
 
    $bind_params = [];
    $manual_column_filters = [];
    foreach($column_filters as $name => $column_filter){
        if($name == "risk_status"){
            $filtering_where .= " AND b.status LIKE :risk_status ";
            $bind_params[$name] = "%{$column_filter}%";
        } elseif($name == "score"){
            $filtering_where .= " AND a.calculated_risk LIKE :score ";
            $bind_params[$name] = "%{$column_filter}%";
        } elseif($name == "current_risk"){
            $filtering_where .= " AND a.current_risk LIKE :current_risk ";
            $bind_params[$name] = "%{$column_filter}%";
        } elseif($name == "residual_risk_new"){
            $filtering_where .= " AND a.target_risk LIKE :residual_risk_new ";
            $bind_params[$name] = "%{$column_filter}%";
        } else {
            $manual_column_filters[$name] = $column_filter;
        }
    }
    if (!function_exists('risk_calculation_defer_score_sort_plan')) {
        require_once realpath(__DIR__ . '/risk_calculation.php');
    }
    $defer_score_sort = risk_calculation_defer_score_sort_plan($orderColumnName, null, 'b');
    if (!empty($defer_score_sort['defer'])) {
        $sort = $defer_score_sort['neutral_sort'];
    }
    $limit = empty($defer_score_sort['defer']) && $sort !== false && $length > 0 && !$manual_column_filters ? "LIMIT {$start}, {$length}" : "";

    // My Closed Risks shows only risks owned by the current user.
    $my_closed_risk_rbac = ' AND b.owner = :owner_uid ';
    $bind_params['owner_uid'] = (int) $_SESSION['uid'];

    // If the team separation extra is not enabled
    if (!team_separation_extra())
    {
        // Query the database for closed risks in the user's RBAC scope
        $sql = "
            SELECT SQL_CALC_FOUND_ROWS
            a.calculated_risk,
            a.current_risk,
            a.target_risk AS residual_risk_new,
            a.current_likelihood,
            a.current_impact,
            a.target_likelihood,
            a.target_impact,
            a.scoring_method,
            a.CLASSIC_likelihood,
            a.CLASSIC_impact,
            b.*,
            c.next_review,
            u.name as closed_by_name,
            cr.name as close_reason_name,
            cl.closure_date,
            cl.user_id as closed_by_id
            FROM risk_scoring a
                LEFT JOIN risks b ON a.id = b.id
                LEFT JOIN (SELECT c1.risk_id, c1.next_review FROM mgmt_reviews c1 RIGHT JOIN (SELECT risk_id, MAX(submission_date) AS date FROM mgmt_reviews GROUP BY risk_id) AS c2 ON c1.risk_id = c2.risk_id AND c1.submission_date = c2.date) c ON a.id = c.risk_id
                LEFT JOIN closures cl ON b.id = cl.risk_id
                LEFT JOIN user u ON cl.user_id = u.value
                LEFT JOIN close_reason cr ON cl.close_reason = cr.value
            WHERE
                b.status = \"Closed\"" . $my_closed_risk_rbac . $filtering_where . "
            GROUP BY b.id
            {$sort}
            {$limit};
        ";
    }
    else
    {
        // Include the team separation extra
        require_once(realpath(__DIR__ . '/../extras/separation/index.php'));

        // Get the team separation where clause
        $team_separation_where = team_separation_where_clause($db, $_SESSION['uid'], "b");

        // Query the database for closed risks in RBAC scope with team separation
        $sql = "
            SELECT SQL_CALC_FOUND_ROWS
            a.calculated_risk,
            a.current_risk,
            a.target_risk AS residual_risk_new,
            a.current_likelihood,
            a.current_impact,
            a.target_likelihood,
            a.target_impact,
            a.scoring_method,
            a.CLASSIC_likelihood,
            a.CLASSIC_impact,
            b.*,
            c.next_review,
            u.name as closed_by_name,
            cr.name as close_reason_name,
            cl.closure_date,
            cl.user_id as closed_by_id
            FROM risk_scoring a
                LEFT JOIN risks b ON a.id = b.id
                LEFT JOIN (SELECT c1.risk_id, c1.next_review FROM mgmt_reviews c1 RIGHT JOIN (SELECT risk_id, MAX(submission_date) AS date FROM mgmt_reviews GROUP BY risk_id) AS c2 ON c1.risk_id = c2.risk_id AND c1.submission_date = c2.date) c ON a.id = c.risk_id
                LEFT JOIN closures cl ON b.id = cl.risk_id
                LEFT JOIN user u ON cl.user_id = u.value
                LEFT JOIN close_reason cr ON cl.close_reason = cr.value
            WHERE
                b.status = \"Closed\"" . $my_closed_risk_rbac . " AND {$team_separation_where} ". $filtering_where . "
            GROUP BY b.id
            {$sort}
            {$limit};
        ";
    }

    // Prepare the statement
    $stmt = $db->prepare($sql);

    // Bind additional parameters
    foreach($bind_params as $key => $value) {
        $stmt->bindParam(":{$key}", $value);
    }

    // Execute the statement
    $stmt->execute();

    // Fetch the risks
    $risks = $stmt->fetchAll();

    // Get the total number of records
    $stmt = $db->prepare("SELECT FOUND_ROWS()");
    $stmt->execute();
    $rowCount = $stmt->fetchColumn();

    if (!empty($defer_score_sort['defer'])) {
        if ($manual_column_filters) {
            risk_calculation_sort_rows_by_ssot($risks, $defer_score_sort['leg'], $orderDir);
        } else {
            $defer_result = risk_calculation_apply_deferred_score_sort_and_page(
                $risks,
                $defer_score_sort['leg'],
                $orderDir,
                $start,
                $length
            );
            $risks = $defer_result['rows'];
            $rowCount = $defer_result['total'];
        }
    }

    // Get risk levels for color coding
    $risk_levels = get_risk_levels();

    // If we have manual column filters, we need to filter the results in PHP
    if($manual_column_filters) {
        $filtered_risks = [];
        foreach($risks as $risk) {
            $include_risk = true;
            foreach($manual_column_filters as $column_name => $filter_value) {
                switch($column_name) {
                    case "subject":
                        if(stripos($risk['subject'], $filter_value) === false) {
                            $include_risk = false;
                            break;
                        }
                        break;
                    case "closure_date":
                        if(stripos($risk['closure_date'], $filter_value) === false) {
                            $include_risk = false;
                            break;
                        }
                        break;
                    case "closed_by":
                        if(stripos($risk['closed_by_name'], $filter_value) === false) {
                            $include_risk = false;
                            break;
                        }
                        break;
                    case "close_reason":
                        if(stripos($risk['close_reason_name'], $filter_value) === false) {
                            $include_risk = false;
                            break;
                        }
                        break;
                }
            }
            if($include_risk) {
                $filtered_risks[] = $risk;
            }
        }
        $risks = $filtered_risks;
        $rowCount = count($risks);

        // If not all the results are requested, cutting a piece of it
        if($length > 0) {
            $risks = array_slice($risks, $start, $length);
        }
    }

    // Assembling the response
    $datas = array();
    if (!function_exists('risk_calculation_prefetch_ssot_bulk')) {
        require_once realpath(__DIR__ . '/risk_calculation.php');
    }
    $ssot_bulk = risk_calculation_prefetch_ssot_bulk($risks);
    foreach($risks as $risk){

        $risk['id'] = (int)$risk['id'];

        $color = get_risk_color_from_levels_for_scoring($risk, $risk_levels, 'inherent');

        $ssot_scores = risk_calculation_datatable_score_values($risk, $ssot_bulk ?? null);
        $current_risk_value = $ssot_scores['current'];
        $current_risk_color = get_risk_color_from_levels_for_scoring($risk, $risk_levels, 'current', $current_risk_value);

        $target_risk_value = $ssot_scores['target'];
        $target_risk_color = get_risk_color_from_levels_for_scoring($risk, $risk_levels, 'residual', $target_risk_value);

        $inherent_inputs = resolve_risk_level_scoring_inputs($risk, 'inherent');
        $current_inputs = resolve_risk_level_scoring_inputs($risk, 'current');
        $residual_inputs = resolve_risk_level_scoring_inputs($risk, 'residual');

        $datas[] = array(
            "id" => render_risk_link(convert_id($risk['id']), $risk, '', 'open-in-new-tab', true, false),
            "risk_status" => $escaper->escapeHtml($risk['status']),
            "subject" => $escaper->escapeHtml($risk['subject']),
            "score" => render_risk_cell($risk['calculated_risk'], $color, $inherent_inputs[0], $inherent_inputs[1]),
            "current_risk" => render_risk_cell($current_risk_value, $current_risk_color, $current_inputs[0], $current_inputs[1]),
            "residual_risk_new" => render_risk_cell($target_risk_value, $target_risk_color, $residual_inputs[0], $residual_inputs[1]),
            "closure_date" => isset($risk['closure_date']) && $risk['closure_date'] ? $escaper->escapeHtml(date('Y-m-d', strtotime($risk['closure_date']))) : 'Unknown',
            "closed_by" => $escaper->escapeHtml($risk['closed_by_name'] ?: 'Unknown'),
            "close_reason" => $escaper->escapeHtml($risk['close_reason_name'] ?: 'Unknown')
        );
    }

    $datas_by_page = $datas;

    $results = array(
        "draw" => (int)$draw,
        "recordsTotal" => $rowCount,
        "recordsFiltered" => $rowCount,
        "data" => $datas_by_page
    );

    // Return a JSON response
    echo json_encode($results);
}

/**************************************************************
 * FUNCTION: REPORTS - All Recent Commented Risks             *
 * The Recent Commented Risk Report datatable's API function  *
 **************************************************************/
function recent_commented_risk_datatable() {
    global $escaper;

    api_guard_my_risk_views();

    $draw   = $escaper->escapeHtml($_POST['draw']);

    $start  = $_POST['start'] ? (int)$_POST['start'] : 0;
    $length = $_POST['length'] ? (int)$_POST['length'] : 10;
    $orderColumnIndex = isset($_POST['order'][0]['column']) ? $_POST['order'][0]['column'] : "";
    $orderColumnName = isset($_POST['columns'][$orderColumnIndex]['name']) ? $_POST['columns'][$orderColumnIndex]['name'] : null;
    $orderDir = isset($_POST['order'][0]['dir']) && strtoupper($_POST['order'][0]['dir']) === 'ASC'? "ASC" : 'DESC';
    $column_filters = [];
    for ( $i=0 ; $i<count($_POST['columns']) ; $i++ ) {
        if ( isset($_POST['columns'][$i]) && $_POST['columns'][$i]['searchable'] == "true" && $_POST['columns'][$i]['search']['value'] != '' ) {
            $column_filters[$_POST['columns'][$i]['name']] = $_POST['columns'][$i]['search']['value'];
        }
    }

    switch ($orderColumnName) {
        case "management_review":
            // Sorted in PHP code
            $sort = false;
            break;

        case "mitigation_planned":
            $sort = "ORDER BY b.`mitigation_id` != 0 {$orderDir}, b.`comment` DESC";
            break;

        case "id":
            $sort = "ORDER BY b.`id` {$orderDir}";
            break;

        case "risk_code":
            $sort = "ORDER BY b.`risk_code` {$orderDir}, b.`id` ASC";
            break;

        case "risk_status":
            $sort = "ORDER BY b.`status` {$orderDir}, b.`comment` DESC";
            break;

        case "subject":
            // If the encryption extra is enabled, sort by order_by_subject field
            if (encryption_extra()) {
                $sort = "ORDER BY b.`order_by_subject` {$orderDir}, b.`comment` DESC";
            } else {
                $sort = "ORDER BY b.`subject` {$orderDir}, b.`comment` DESC";
            }
            break;

        case "comment_date":
            $sort = "ORDER BY b.`comment_date` {$orderDir}, b.`comment` DESC";
            break;

        case "comment":
            $sort = "ORDER BY b.`comment` {$orderDir}, b.`comment` DESC";
            break;

        case "score":
        default:
            $sort = "ORDER BY a.calculated_risk {$orderDir}, b.`comment` DESC";
            break;
    }
    // Open the database connection
    $db = db_open();

    // If we're sorting in PHP($sort = false) or all the data is requested($length=-1)
    // then we're requesting all the data

    $filtering_where = "";
 
    $bind_params = [];
    $manual_column_filters = [];
    foreach($column_filters as $name => $column_filter){
        if($name == "risk_status"){
            $filtering_where .= " AND b.status LIKE :risk_status ";
            $bind_params[$name] = "%{$column_filter}%";
        } else if($name == "score"){
            $filtering_where .= " AND a.calculated_risk LIKE :score ";
            $bind_params[$name] = "%{$column_filter}%";
        } else if($name == "comment") {
            $filtering_where .= " AND `comment` LIKE :comment ";
            $bind_params[$name] = "%{$column_filter}%";
        } else {
            $manual_column_filters[$name] = $column_filter;
        }
    }
    if (!function_exists('risk_calculation_defer_score_sort_plan')) {
        require_once realpath(__DIR__ . '/risk_calculation.php');
    }
    $defer_score_sort = risk_calculation_defer_score_sort_plan($orderColumnName, null, 'b');
    if (!empty($defer_score_sort['defer'])) {
        $sort = $defer_score_sort['neutral_sort'];
    }
    $limit = empty($defer_score_sort['defer']) && $sort !== false && $length > 0 && !$manual_column_filters ? "LIMIT {$start}, {$length}" : "";

    // If the team separation extra is not enabled
    if (!team_separation_extra())
    {
        $separation_query = " AND 1";
    }
    else
    {
        // Include the team separation extra
        require_once(realpath(__DIR__ . '/../extras/separation/index.php'));

        // Get the separation query string
        $separation_query = get_user_teams_query("b", false, true);
    }

    $scope_filter = get_risk_scope_filter($_SESSION['uid']);

    // Query the database
    $sql = "
        SELECT SQL_CALC_FOUND_ROWS
            a.calculated_risk,
            a.current_risk,
            a.target_risk AS residual_risk_new,
            a.current_likelihood,
            a.current_impact,
            a.target_likelihood,
            a.target_impact,
            a.scoring_method,
            a.CLASSIC_likelihood,
            a.CLASSIC_impact,
            b.*,
            c.next_review
        FROM risk_scoring a
            LEFT JOIN (
                SELECT *,
                    (SELECT `comment` FROM `comments` c WHERE c.risk_id = r.id ORDER BY c.date DESC LIMIT 1) as `comment`,
                    (SELECT `date` FROM `comments` cd WHERE cd.risk_id = r.id ORDER BY cd.date DESC LIMIT 1) AS `comment_date` FROM risks r ) b ON a.id = b.id
            LEFT JOIN (SELECT c1.risk_id, c1.next_review FROM mgmt_reviews c1 RIGHT JOIN (SELECT risk_id, MAX(submission_date) AS date FROM mgmt_reviews GROUP BY risk_id) AS c2 ON c1.risk_id = c2.risk_id AND c1.submission_date = c2.date) c ON a.id = c.risk_id
            LEFT JOIN risk_to_additional_stakeholder rtas ON b.id=rtas.risk_id
            LEFT JOIN risk_to_team rtt on b.id = rtt.risk_id
        WHERE
            `comment` IS NOT NULL ". $filtering_where . $separation_query . " AND " . $scope_filter . "
        GROUP BY b.id
        {$sort}
        {$limit};
    ";


    $stmt = $db->prepare($sql);

    foreach($bind_params as $name => $bind_param){
        $stmt->bindParam(":{$name}", $bind_param);
    }
    $stmt->execute();

    // Store the results in the array
    $risks = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    // Get the result count
    $stmt = $db->prepare("SELECT FOUND_ROWS();");
    $stmt->execute();
    $rowCount = $stmt->fetchColumn();

    // Close the database connection
    db_close($db);

    $risk_levels = get_risk_levels();
    $review_levels = get_review_levels();

    $next_review_date_uses = get_setting('next_review_date_uses');

    // If we're ordering by the 'management_review' column
    if ($sort === false && $orderColumnName === 'management_review') {
        // Calculate the 'management_review' values
        foreach($risks as &$risk) {
            $risk_level = get_risk_level_name_for_scoring($risk, 'inherent');
            $next_review = next_review($risk_level, $risk['id'], $risk['next_review'], false, $review_levels);

            $risk['management_review'] = management_review($risk['id'], $risk['mgmt_review'], $next_review);
            $risk['management_review_text'] = management_review_text_only($risk['mgmt_review'], $next_review);
        }
        unset($risk);

        // Sorting by the management review text as the normal 'management_review' field contains html
        usort($risks, function($a, $b) use ($orderDir){
            // For identical management reviews we're sorting on the id, so the results' order is not changing
            if ($a['management_review_text'] === $b['management_review_text']) {
                return (int)$a['id'] - (int)$b['id'];
            }
            if($orderDir == "ASC") {
                return strcmp($a['management_review_text'], $b['management_review_text']);
            } else {
                return strcmp($b['management_review_text'], $a['management_review_text']);
            }
        });

        // If not all the results are requested, cutting a piece of it
        if($length > 0) {
            $risks = array_slice($risks, $start, $length);
        }
    }

    if (!empty($defer_score_sort['defer'])) {
        $defer_result = risk_calculation_apply_deferred_score_sort_and_page(
            $risks,
            $defer_score_sort['leg'],
            $orderDir,
            $manual_column_filters ? 0 : $start,
            ($manual_column_filters || $length <= 0 || ($sort === false && $orderColumnName === 'management_review')) ? 0 : $length
        );
        $risks = $defer_result['rows'];
        if (!$manual_column_filters && !($sort === false && $orderColumnName === 'management_review')) {
            $rowCount = $defer_result['total'];
        }
    }

    if (encryption_extra())
    {
        // Load the extra
        require_once(realpath(__DIR__ . '/../extras/encryption/index.php'));
    }

    // Assembling the response
    $datas = array();
    if (!function_exists('risk_calculation_prefetch_ssot_bulk')) {
        require_once realpath(__DIR__ . '/risk_calculation.php');
    }
    $ssot_bulk = risk_calculation_prefetch_ssot_bulk($risks);
    foreach($risks as $risk){

        $risk['id'] = (int)risk_get_display_id((int) $risk['id']);

        $color = get_risk_color_from_levels_for_scoring($risk, $risk_levels, 'inherent');
        $ssot_scores = risk_calculation_datatable_score_values($risk, $ssot_bulk ?? null);
        $current_risk_value = $ssot_scores['current'];
        $residual_color = get_risk_color_from_levels_for_scoring($risk, $risk_levels, 'current', $current_risk_value);

        $subject = try_decrypt($risk['subject']);
        $comment_date = format_datetime($risk['comment_date'], "", "g:i A T");

        $risk_level = get_risk_level_name_for_scoring($risk, 'inherent');
        $residual_risk_level = get_risk_level_name_for_scoring($risk, 'current');

        if (encryption_extra()) {
            $risk['comment'] = try_decrypt($risk['comment']);
        }
        

        $data = array(
            render_risk_link($risk['id'], $risk, '', 'open-in-new-tab', true, false),
            $escaper->escapeHtml($risk['status']),
            $escaper->escapeHtml($subject),
            "<div class='".$escaper->escapeHtml($color)."'><div class='risk-cell-holder'>" . $escaper->escapeHtml($risk['calculated_risk']) . "<span class=\"risk-color\" style=\"background-color:" . $escaper->escapeHtml($color) . "\"></span></div></div>",
            "<div class='".$escaper->escapeHtml($residual_color)."'><div class='risk-cell-holder'>" . $escaper->escapeHtml($current_risk_value) . "<span class=\"risk-color\" style=\"background-color:" . $escaper->escapeHtml($residual_color) . "\"></span></div></div>",
            $escaper->escapeHtml($comment_date),
            $escaper->escapeHtml($risk['comment']),
        );
        $success = true;
        foreach($manual_column_filters as $column_name => $val){
            if($column_name == "id") {
                // Match the ID column by either the displayed risk_code
                // (e.g. TTDBCL-1334) or the internal numeric id.
                if( !risk_matches_id_filter($risk, $val) ){
                    $success = false;
                    break;
                }
            } else if($column_name == "subject") {
                if( stripos($subject, $val) === false ){
                    $success = false;
                    break;
                }
            } else if($column_name == "comment_date") {
                if( stripos($comment_date, $val) === false ){
                    $success = false;
                    break;
                }
            }
        }

        if($success) $datas[] = $data;
    }
    if($manual_column_filters){
        $datas_by_page = [];
        if($length > 0)
        {
            for($i=$start; $i<count($datas) && $i<$start + $length; $i++){
                $datas_by_page[] = $datas[$i];
            }
        }
        else
        {
            $datas_by_page = $datas;
        }
        $rowCount = count($datas);
    } else {
        $datas_by_page = $datas;
    }

    $results = array(
        "draw" => $draw,
        "recordsTotal" => $rowCount,
        "recordsFiltered" => $rowCount,
        "data" => $datas_by_page
    );

    // Return a JSON response
    echo json_encode($results);
}
/***************************************************************************************
 * END OF SECTION CONTAINING FUNCTIONS DEDICATED TO FIXING FILE UPLOAD ENCODING ISSUES *
 ***************************************************************************************/

/*******************************************
 * FUNCTION: CONTROL GAP ANALYSIS RESPONSE *
 *******************************************/
function controlGapAnalysisResponse()
{
    global $lang, $escaper;

    api_rbac_require('governance', $escaper->escapeHtml($lang['NoPermissionForGovernance']));
    	$framework_id = $escaper->escapeHtml($_GET['framework_id']);
    	$maturity = $escaper->escapeHtml($_GET['maturity']);
        $draw = $escaper->escapeHtml($_GET['draw']);

        $orderColumn = isset($_GET['order'][0]['column']) ? $_GET['order'][0]['column'] : "";
        $orderColumnName = isset($_GET['columns'][$orderColumn]['name']) ? $_GET['columns'][$orderColumn]['name'] : null;
        $orderDir = !empty($_GET['order'][0]['dir']) && strtolower($_GET['order'][0]['dir']) === 'asc'? 'asc' : 'desc';

    	// Get controls with gaps
    	$control_gaps = get_control_gaps($framework_id, $maturity, $orderColumnName, $orderDir);
        $recordsTotal = count($control_gaps);
        $data = array();

        foreach ($control_gaps as $key=>$control_gap)
        {
            // If it is not requested to view all
            if($_GET['length'] != -1){
                if($key < $_GET['start']){
                    continue;
                }
                if($key >= ($_GET['start'] + $_GET['length'])){
                    break;
                }
            }

            $data[] = [
                $escaper->escapeHtml($control_gap['control_number']),
        		$escaper->escapeHtml($control_gap['short_name']),
        		$escaper->escapeHtml($control_gap['control_phase_name']),
        		$escaper->escapeHtml($control_gap['family_short_name']),
        		$escaper->escapeHtml($control_gap['control_maturity_name']),
        		$escaper->escapeHtml($control_gap['desired_maturity_name']),
            ];
        }

    $result = array(
        'draw' => $draw,
        'data' => $data,
        'recordsTotal' => $recordsTotal,
        'recordsFiltered' => $recordsTotal,
    );
    echo json_encode($result);
    exit;
}

/******************************************
 * FUNCTION: ADD CONTRIBUTING RISKS VALUE *
 ******************************************/
function add_contributing_risks_api(){
    global $lang, $escaper;
    api_guard_system_admin();
    $table = get_param("POST", "table", "likelihood");
    $name = get_param("POST", "name");
    $contributing_risks_id = get_param("POST", "contributing_risks_id", "");

    if(add_contributing_risks($table, $name, $contributing_risks_id)){
        $status = "good";
        if($table == "likelihood")
            $message = $escaper->escapeHtml($lang["SuccessAddingLikelihood"]);
        else 
            $message = $escaper->escapeHtml($lang["SuccessAddingImpact"]);
        $status_code = 200;
    }else{
        $status = "bad";
        if($table == "likelihood")
            $message = $escaper->escapeHtml($lang["FailAddingLikelihood"]);
        else 
            $message = $escaper->escapeHtml($lang["FailAddingImpact"]);
        $status_code = 400;
    }

    set_alert(true, $status, $message);
    // Return a JSON response
    json_response($status_code, get_alert(true), null);
}

/*******************************************************
 * FUNCTION: UPDATE CONTRIBUTING RISKS LIKELIHOOD NAME *
 *******************************************************/
function update_contributing_risks_likelihood_api(){
    global $lang, $escaper;
    api_guard_system_admin();
    $value = (int)get_param("POST", "value");
    $name = get_param("POST", "name");
   
    if(update_table("contributing_risks_likelihood", $name, $value, 50)){
        set_alert(true, "good", $lang["SuccessUpdatingLikelihoodName"]);
        $status_code = 200;
    } else {
        set_alert(true, "bad", $lang["FailUpdatingLikelihoodName"]);
        $status_code = 400;
    }

    // Return a JSON response
    json_response($status_code, get_alert(true), null);
}
/***************************************************
 * FUNCTION: UPDATE CONTRIBUTING RISKS IMPACT NAME *
 ***************************************************/
function update_contributing_risks_impact_api(){
    global $lang, $escaper;

    api_guard_system_admin();
    $id = (int)get_param("POST", "id");
    $name = get_param("POST", "name");
    
    if(update_table_by_id("contributing_risks_impact", $name, $id, 50)){
        set_alert(true, "good", $lang["SuccessUpdatingImpactName"]);
        $status_code = 200;
    } else {
        set_alert(true, "bad", $lang["FailUpdatingImpactName"]);
        $status_code = 400;
    }

    // Return a JSON response
    json_response($status_code, get_alert(true), null);
}
/**************************************************
 * FUNCTION: DELETE CONTRIBUTING LIKELIHOOD RISKS *
 **************************************************/
function delete_contributing_risks_likelihood_api(){
    global $lang, $escaper;

    api_guard_system_admin();
    $value = (int)get_param("POST", "value");
    $table_name = "contributing_risks_likelihood";
    if(count(get_table($table_name)) == 1) {
        $status = "bad";
        $message = $escaper->escapeHtml($lang["CannotDeleteLastItem"]);
        $status_code = 400; 
    } else if(delete_value($table_name, $value)){
        // Open the database connection
        $db = db_open();
        // Get the max value 
        $stmt = $db->prepare("SELECT MAX(`value`) max_value FROM {$table_name}");
        $stmt->execute();
        $array = $stmt->fetch();
        $max_value = $array['max_value'];
        for($i=$value+1;$i<=$max_value;$i++){
            $new_value = $i-1;
            $stmt = $db->prepare("UPDATE {$table_name} SET value=:new_value WHERE value=:value");
            $stmt->bindParam(":new_value", $new_value, PDO::PARAM_INT);
            $stmt->bindParam(":value", $i, PDO::PARAM_INT);
            $stmt->execute();
        }
        // Close the database connection
        db_close($db);
        $status = "good";
        $message = $escaper->escapeHtml($lang["SuccessDeletingLikelihood"]);
        $status_code = 200;
    }else{
        $status = "bad";
        $message = $escaper->escapeHtml($lang["FailDeletingLikelihood"]);
        $status_code = 400;
    }

    set_alert(true, $status, $message);
    // Return a JSON response
    json_response($status_code, get_alert(true), null);
}
/**********************************************
 * FUNCTION: DELETE CONTRIBUTING IMPACT RISKS *
 **********************************************/
function delete_contributing_risks_impact_api(){
    global $lang, $escaper;

    api_guard_system_admin();
    $id = (int)get_param("POST", "id");
    $value = (int)get_param("POST", "value");
    $contributing_risks_id = (int)get_param("POST", "contributing_risks_id");
    $table_name = "contributing_risks_impact";

    // Open the database connection
    $db = db_open();
    $stmt = $db->prepare("SELECT * FROM {$table_name} WHERE contributing_risks_id = :contributing_risks_id");
    $stmt->bindParam(":contributing_risks_id", $contributing_risks_id, PDO::PARAM_INT);
    $stmt->execute();
    $array = $stmt->fetchAll();
    if(count($array) == 1) {
        $status = "bad";
        $message = $escaper->escapeHtml($lang["CannotDeleteLastItem"]);
        $status_code = 400; 
    } else if(delete_value_by_id($table_name, $id)){
        // Get the max value 
        $stmt = $db->prepare("SELECT MAX(`value`) max_value FROM {$table_name} WHERE contributing_risks_id = :contributing_risks_id");
        $stmt->bindParam(":contributing_risks_id", $contributing_risks_id, PDO::PARAM_INT);
        $stmt->execute();
        $array = $stmt->fetch();
        $max_value = $array['max_value'];
        for($i=$value+1;$i<=$max_value;$i++){
            $new_value = $i-1;
            $stmt = $db->prepare("UPDATE {$table_name} SET value=:new_value WHERE value=:value AND contributing_risks_id = :contributing_risks_id");
            $stmt->bindParam(":new_value", $new_value, PDO::PARAM_INT);
            $stmt->bindParam(":value", $i, PDO::PARAM_INT);
            $stmt->bindParam(":contributing_risks_id", $contributing_risks_id, PDO::PARAM_INT);
            $stmt->execute();
        }
        $status = "good";
        $message = $escaper->escapeHtml($lang["SuccessDeletingImpact"]);
        $status_code = 200;
        // Close the database connection
    }else{
        $status = "bad";
        $message = $escaper->escapeHtml($lang["FailDeletingImpact"]);
        $status_code = 400;
    }
    db_close($db);

    set_alert(true, $status, $message);
    // Return a JSON response
    json_response($status_code, get_alert(true), null);
}
/**************************************
 * FUNCTION: LIST OF RISKS LIKELIHOOD *
 **************************************/
function contributing_risks_table_list_api(){
    api_guard_system_admin();
    $table = get_param("POST", "table", "likelihood");
    if($table == "likelihood")
        $table_list = display_contributing_risks_likelihood_table_list($table);
    else 
        $table_list = display_contributing_risks_impact_table_list($table);
    echo $table_list;exit;
}

/***************************************
 * FUNCTION: SAVE GRAPHICAL SELECTIONS *
 ***************************************/
function saveGraphicalSelectionsForm() {

    global $lang, $escaper;

    api_guard_permission('riskmanagement');
    
    $type = get_param("post", "selection_type");
    $name = get_param("post", "selection_name");

    // Check if the type isn't empty
    if (empty($type)) {

        set_alert(true, "bad", _lang('FieldRequired', array("field"=>$lang['Type'])));

        // Return a JSON response
        json_response(400, get_alert(true), NULL);

    }

    // Check if the name isn't empty or trimmed empty
    if (empty($name) || trim($name) == "") {

        set_alert(true, "bad", _lang('FieldRequired', array("field"=>$lang['Name'])));

        // Return a JSON response
        json_response(400, get_alert(true), NULL);

    }
    
    // Check if this name already existing
    if(check_exisiting_graphical_selection_name($_SESSION['uid'], $name)) {

        set_alert(true, "bad", $lang['TheNameAlreadyExists']);
        json_response(400, get_alert(true), []);

    } else {

        $graphic_form_data = $_POST;
        if (isset($graphic_form_data['__csrf_magic'])) {

            unset($graphic_form_data['__csrf_magic']);

        }

        $id = save_graphical_selections($type, $name, $graphic_form_data);

        $saved_selection = get_graphical_saved_selection($id);
        if ($saved_selection) {

            set_alert(true, "good", $lang['SavedSuccess']);
            json_response(200, get_alert(true), ['value' => $id, 'name' => $saved_selection['name'], 'type' => $saved_selection['type']]);

        }
    }

    set_alert(true, "bad", $lang['SelectionSaveFailed']);
    json_response(400, get_alert(true), []);

}

/****************************************
 * FUNCTION: DELETE GRAPHICAL SELECTION *
 ****************************************/
function deleteGraphicalSelectionForm()
{
    global $lang, $escaper;

    api_guard_my_risk_views();

    $id = get_param("post", "id");

    if (!$id) {
        set_alert(true, "bad", $lang['ThereAreRequiredFields']);
        json_response(400, get_alert(true), NULL);
    }

    $selection = get_graphical_saved_selection($id);

    if ((int) ($selection['user_id'] ?? 0) !== api_rbac_user_id()) {
        api_rbac_require('system_admin', 'Forbidden: cannot delete another user\'s saved selection');
    }

    delete_graphical_selection($id);

    // Not returning the alert on purpose because the UI logic is refreshing the page
    set_alert(true, "good", $lang['DeletedSuccess']);
    json_response(200, null, null);
}

/*******************************************
 * FUNCTION: API COMPLIANCEFORGESCF STATUS *
 *******************************************/
function api_complianceforgescf_status()
{
    api_guard_system_admin();

        // If the ComplianceForge SCF is loading
        if (get_setting("complianceforge_scf_loading") == true)
        {
            // Set the update status to loading
            $data["loading"] = true;
        }
        else $data["loading"] = false;

        // Return a 200 response
        return json_response(200, "ComplianceForgeSCF Update Status", $data);
}

/*******************************************
 * FUNCTION: API COMPLIANCEFORGESCF ENABLE *
 *******************************************/
function api_complianceforgescf_enable()
{
    api_guard_system_admin();

        // If the ComplianceForge SCF Extra is disabled
        if (!complianceforge_scf_extra())
        {
            // Allow this to run as long as necessary
            ini_set('max_execution_time', 0);

            // Set the status of loading to true
            update_or_insert_setting("complianceforge_scf_loading", true);

            // Required file
            $required_file = realpath(__DIR__ . '/../extras/complianceforgescf/index.php');

            // If the file exists
            if (file_exists($required_file)) {
                // Include the required file
                require_once($required_file);

                // If a PHP session is not active (ie. called through the API)
                if (session_status() !== PHP_SESSION_ACTIVE)
                {
                    // Enable the ComplianceForge SCF Extra but don't run the asynchronous updates
                    // We need to do this because there is no session when this is called through the API
                    enable_complianceforge_scf_extra(false);
                }
                // Otherwise a PHP session is active (ie. called by a user)
                else
                {
                    // Enable the ComplianceForge SCF Extra but don't run the asynchronous updates
                    // We need to do this because there is no session when this is called through the API
                    enable_complianceforge_scf_extra(true);
                }
            }

            // Delete the complianceforge_scf_loading setting
            delete_setting("complianceforge_scf_loading");

            // Return a 200 response
            return json_response(200, "ComplianceForgeSCF Loading Complete", null);
        }
        else return json_response(200, "ComplianceForgeSCF Was Already Enabled", null);
}

/********************************************
 * FUNCTION: API COMPLIANCEFORGESCF DISABLE *
 ********************************************/
function api_complianceforgescf_disable()
{
    api_guard_system_admin();

        // If the ComplianceForge SCF Extra is enabled
        if (complianceforge_scf_extra())
        {
            // Allow this to run as long as necessary
            ini_set('max_execution_time', 0);

            // Required file
            $required_file = realpath(__DIR__ . '/../extras/complianceforgescf/index.php');

            // If the file exists
            if (file_exists($required_file)) {
                // Include the required file
                require_once($required_file);

                // Enable the ComplianceForge SCF Extra
                disable_complianceforge_scf_extra();
            }

            // Return a 200 response
            return json_response(200, "ComplianceForgeSCF Disable Complete", null);
        }
        else return json_response(200, "ComplianceForgeSCF Was Already Disabled", null);
}

/**********************************************
 * FUNCTION: CREATE A ASSET FROM EXTERNAL APP *
 **********************************************/
function create_asset_api(){
    global $escaper, $lang;
    api_rbac_require('asset', $escaper->escapeHtml($lang['NoPermissionForAsset']));
        $name               = isset($_POST['asset_name']) ? $_POST['asset_name'] : NULL;
        $ip                 = isset($_POST['ip']) ? $_POST['ip'] : "";
        $value              = isset($_POST['value']) ? $_POST['value'] : "";
        $location           = empty($_POST['location']) ? [] : $_POST['location'];
        $teams              = empty($_POST['team']) ? [] : $_POST['team'];
        $details            = isset($_POST['details']) ? $_POST['details'] : "";
        $tags               = empty($_POST['tags']) ? [] : $_POST['tags'];
        $verified           = $_POST['verified'] ? boolval($_POST['verified']) : 0;
        $control_maturity   = empty($_POST['control_maturity']) ? [] : $_POST['control_maturity'];
        $control_id         = empty($_POST['control_id']) ? [] : $_POST['control_id'];
        $associated_risks   = empty($_POST['associated_risks']) ? [] : $_POST['associated_risks'];

        $mapped_controls = array();
        foreach($control_maturity as $index=>$maturity){
            if($control_id[$index]) $mapped_controls[] = array($maturity, $control_id[$index]);
        }

        foreach($tags as $tag){
            if (strlen($tag) > 255) {
                $message = $escaper->escapeHtml($lang['MaxTagLengthWarning']);
                return json_response(400, $message, NULL);
            }
        }

        if(!is_null($name) && $name != "")
        {
            // Add the asset
            $success = add_asset($ip, $name, $value, $location, $teams, $details, $tags, $verified, $mapped_controls, $associated_risks);

            // If the asset add was successful
            if ($success)
            {
                // Display an alert
                $message = $escaper->escapeHtml($lang['AssetWasAddedSuccessfully']);
                return json_response(200, $message, NULL);
            }
            else
            {
                $message = $escaper->escapeHtml($lang['ThereWasAProblemAddingTheAsset']);
                return json_response(400, $message, NULL);
            }
        }
        else
        {
            // Display an alert
            $message = $escaper->escapeHtml($lang['AssetNameIsRequired']);
            return json_response(400, $message, NULL);
        }
}
/**********************************************
 * FUNCTION: DELETE A ASSET FROM EXTERNAL APP *
 **********************************************/
function delete_asset_api(){
    global $escaper, $lang;
    api_rbac_require('asset', $escaper->escapeHtml($lang['NoPermissionForAsset']));
        $id = isset($_POST['id']) ? (int)$_POST['id'] : NULL;
        if(!is_null($id) && $id != "") {
            delete_asset($id);
            $message = $escaper->escapeHtml($lang['AssetWasDeletedSuccessfully']);
            return json_response(200, $message, NULL);
        } else {
            $message = $escaper->escapeHtml($lang['ThereWasAProblemDeletingTheAsset']);
            return json_response(400, $message, NULL);
        }
        return json_response(200, "deleteaseet", $message);
}

/*************************************************************
 * FUNCTION: ENABLE OR DISABLE INCIDENT MANAGEMENT EXTRA APP *
 *************************************************************/
function incidentManagementAPI() {
    global $lang;

    api_guard_system_admin();

    $status = null;
    $status_message = null;
    
    // If the extra directory exists
    if (is_dir(realpath(__DIR__ . '/../extras/incident_management'))) {

        // Include the Incident Management Extra
        require_once(realpath(__DIR__ . '/../extras/incident_management/index.php'));

        // If the user wants to activate the extra
        if (isset($_POST['activate'])) {

            // Enable the Incident Management Extra
            enable_incident_management_extra();
            
            $status = 200;
            $status_message = 'Activated The Incident Management Extra';
            set_alert(true, "good", $status_message);
        }

        // If the user wants to deactivate the extra
        if (isset($_POST['deactivate'])) {
            
            // Disable the Incident Management Extra
            disable_incident_management_extra();

            $status = 200;
            $status_message = 'Deactivated The Incident Management Extra';
            set_alert(true, "bad", $status_message);
        }
    }

    return json_response($status, $status_message);
}

/*******************************
 * FUNCTION: GET DATATABLE API *
 *******************************/
function getDatatableAPI() {

    global $field_settings, $field_settings_views;

    api_guard_system_admin();

    $view = !empty($_GET['view']) ? $_GET['view'] : false;
    
    if (!$view) {
        return ;
    }

    //check if the necessary permissions have already been set.
    // check_incident_management_permission_for_view($view);

    $type = $field_settings_views[$view]['view_type'];

    //don't need customization now, but keep it yet.
    $customization = customization_extra();
    
    $selected_fields = display_settings_get_display_settings_for_view($view);
    
    // Validating and defaulting for the paging data
    $start = !empty($_POST['start']) ? (int)$_POST['start'] : 0;
    $length = !empty($_POST['length']) ? (int)$_POST['length'] : 10;
    
    // In case there's no column selected that is orderable the order won't be sent from the client
    if (!empty($_POST['order'])) {
        
        $orderDir = strtoupper($_POST['order'][0]['dir']) == "ASC" ? "ASC" : "DESC";
        
        // Get and validate the order column
        $orderColumnIndex = isset($_POST['order'][0]['column']) ? $_POST['order'][0]['column'] : 0;
        $orderColumnName =
        !empty($_POST['columns'][$orderColumnIndex]['name'])
        && in_array($_POST['columns'][$orderColumnIndex]['name'], $selected_fields)
        && (
            (!empty($field_settings[$type][$_POST['columns'][$orderColumnIndex]['name']]) && $field_settings[$type][$_POST['columns'][$orderColumnIndex]['name']]['orderable'])
            || str_starts_with($_POST['columns'][$orderColumnIndex]['name'], 'custom_field_')
            )
            ? $_POST['columns'][$orderColumnIndex]['name']
            : 'id';
    } else {

        // so we're defaulting to ordering by the asset's id
        $orderColumnName = 'id';
        $orderDir = "ASC";

    }
    
    $column_filters = [];
    for ($i = 0; $i < count($_POST['columns']); $i++) {
        
        // Gathering filter data for only the fields that are either set as searchable in the field settings
        // or a custom field which is searchable by default
        // when unselect all in the multi select of the table header, $_POST['columns'][$i]['search']['value'] is not set but it is also one of the custom cases that we input filter value. So we should consider that case as column_filters too.
        if (
            !empty($_POST['columns'][$i]['name']) &&
            (!empty($_POST['columns'][$i]['search']['value']) || !isset($_POST['columns'][$i]['search']['value'])) &&
            in_array($_POST['columns'][$i]['name'], $selected_fields) &&
            (
                (!empty($field_settings[$type][$_POST['columns'][$i]['name']]['searchable']) && $field_settings[$type][$_POST['columns'][$i]['name']]['searchable'])
                ||
                ($customization && str_starts_with($_POST['columns'][$i]['name'], 'custom_field_'))
            )
        ) {
            if (isset($_POST['columns'][$i]['search']['value'])) {
                $column_filters[$_POST['columns'][$i]['name']] = $_POST['columns'][$i]['search']['value'];
            } else {
                $column_filters[$_POST['columns'][$i]['name']] = null;
            }
        }
    }
    
    // Get data for datatable
    $data = get_data_for_datatable($view, $selected_fields, $start, $length, $orderColumnName, $orderDir, $column_filters);

    $result = array(
        'draw' => (int)$_POST['draw'],
        'data' => $data['rows'],
        'recordsTotal' => $data['recordsTotal'],
        'recordsFiltered' => $data['recordsFiltered'],
    );
    
    echo json_encode($result);
    exit;

}

// Custom API for My Plan Mitigations - show only risks for current user
function getMyPlanMitigationsDatatableResponse()
{
    global $lang;
    global $escaper;

    $has_plan_mitigation_access = function_exists('has_permission') && has_permission('plan_mitigations');
    if (!api_rbac_can_access_my_risk_views() && !$has_plan_mitigation_access) {
        api_rbac_forbidden($escaper->escapeHtml($lang['NoPermissionForRiskManagement']));
    }

        $current_user_id = api_rbac_user_id();
        if ($current_user_id <= 0) {
            api_rbac_forbidden('Authentication required');
        }

        if (!isset($_POST['draw'])) {
            $_POST['draw'] = 1;
        }

        $user = get_user_by_id($current_user_id);
        $settings = json_decode($user["custom_my_plan_mitigation_display_settings"] ?? '', true);
        
        // Debug: Log settings
        error_log("My Plan Mitigations Debug - User settings: " . json_encode($settings));
        $risk_colums_setting = isset($settings["risk_colums"])?$settings["risk_colums"]:[];
        $mitigation_colums_setting = isset($settings["mitigation_colums"])?$settings["mitigation_colums"]:[];
        $review_colums_setting = isset($settings["review_colums"])?$settings["review_colums"]:[];
        $columns_setting = array_merge($risk_colums_setting, $mitigation_colums_setting, $review_colums_setting);
        $columns = [];

        foreach($columns_setting as $column) {
            if(stripos($column[0], "custom_field_") !== false) {
                if(customization_extra() && $column[1] == 1) $columns[] = $column[0];
            } else if($column[1] == 1) {
                $columns[] = $column[0];
            }
        }

        // Debug: Log final columns
        error_log("My Plan Mitigations Debug - Final columns: " . json_encode($columns));
        if(!count($columns)){
            $columns = array("id","risk_status","subject","calculated_risk","current_risk","residual_risk_new","submission_date","mitigation_planned","management_review");
        }

        $draw = $escaper->escapeHtml($_POST['draw']);

        $start  = $_POST['start'] ? (int)$_POST['start'] : 0;
        $length = $_POST['length'] ? (int)$_POST['length'] : 10;
        $orderColumn = isset($_POST['order'][0]['column']) ? $_POST['order'][0]['column'] : "";
        $orderColumnName = isset($_POST['columns'][$orderColumn]['name']) ? $_POST['columns'][$orderColumn]['name'] : null;;
        $orderDir = !empty($_POST['order'][0]['dir']) && strtolower($_POST['order'][0]['dir']) === 'asc'? 'asc' : 'desc';

        $column_filters = [];
        for ( $i=0 ; $i<count($_POST['columns']) ; $i++ ) {
            if ( isset($_POST['columns'][$i]) && $_POST['columns'][$i]['searchable'] == "true" && $_POST['columns'][$i]['search']['value'] != '' ) {
                $column_filters[$_POST['columns'][$i]['name']] = $_POST['columns'][$i]['search']['value'];
            }
        }

        // Get risks requiring mitigations for current user only
        $risks = get_my_risks_for_mitigation($current_user_id, $orderColumnName, $orderDir);
        
        // Debug log
        error_log("My Plan Mitigations Debug - User ID: " . $current_user_id . ", Risks found: " . count($risks));
        
        // Get review levels for next_review function
        $review_levels = get_review_levels();

        $encryption_columns = array("regulation", "project", "risk_assessment", "additional_notes", "current_solution", "security_recommendations", "security_requirements", "comments");

        if(encryption_extra()&&in_array($orderColumnName, $encryption_columns)){
            $decrypted_risks = array();
            foreach($risks as $risk){
                $decrypted_risk = decrypt_risk_data($risk);
                $decrypted_risks[] = $decrypted_risk;
            }
            $risks = $decrypted_risks;
        }

        // Skip encryption for now - use risks directly
        $encrypted_risks = $risks;

        // Process risks data similar to original function
        if (!function_exists('risk_calculation_prefetch_ssot_bulk')) {
            require_once realpath(__DIR__ . '/risk_calculation.php');
        }
        $ssot_bulk_plan = risk_calculation_prefetch_ssot_bulk($encrypted_risks);

        $risks_data = [];
        error_log("My Plan Mitigations Debug - Processing " . count($encrypted_risks) . " risks");
        
        foreach ($encrypted_risks as $key=>$risk) {
            error_log("My Plan Mitigations Debug - Processing risk ID: " . $risk['id']);
                // Generate mitigation_planned and management_review like original function
                $risk_level = get_risk_level_name_for_scoring($risk, 'inherent', $ssot_bulk_plan);
                $residual_risk_level = get_risk_level_name_for_scoring($risk, 'residual', $ssot_bulk_plan);
            
            // If next_review_date_uses setting is Residual Risk.
            if(get_setting('next_review_date_uses') == "ResidualRisk") {
                $next_review = next_review($residual_risk_level, $risk['id'], $risk['next_review'], false, $review_levels, false);
            }
            // If next_review_date_uses setting is Inherent Risk.
            else {
                $next_review = next_review($risk_level, $risk['id'], $risk['next_review'], false, $review_levels, false);
            }
            
            // Generate formatted content like original function
            $mitigation_planned = planned_mitigation(convert_id($risk['id']), $risk['mitigation_id'], "PlanYourMitigations");
            $management_review = management_review(convert_id($risk['id']), $risk['mgmt_review'], $next_review, true, "PlanYourMitigations");
            
            $data_row = [];
            $filter_data = [];
            $scoring = resolve_risk_datatable_scoring_row($risk, $ssot_bulk_plan);
            
            foreach($columns as $column) {
                switch ($column) {
                    case "id":
                        $risk_id = $risk['id'];
                        $display_id = convert_id($risk_id);
                        $data_row[] = render_risk_link($display_id, $risk, '&active=PlanYourMitigations#mitigation');
                        $filter_data[$column] = isset($risk['risk_code']) && $risk['risk_code'] ? $risk['risk_code'] : $display_id;
                        break;
                    case "risk_status":
                        $data_row[] = $escaper->escapeHtml($risk['status']);
                        $filter_data[$column] = $risk['status'];
                        break;
                    case "subject":
                        $data_row[] = $escaper->escapeHtml($risk['subject']);
                        $filter_data[$column] = $risk['subject'];
                        break;
                    case "calculated_risk":
                        $data_row[] = render_risk_datatable_scoring_cell_html($risk, 'inherent', $scoring);
                        $filter_data[$column] = get_risk_datatable_scoring_filter_text($risk, 'inherent', $scoring);
                        break;

                    case "current_risk":
                        $data_row[] = render_risk_datatable_scoring_cell_html($risk, 'current', $scoring);
                        $filter_data[$column] = get_risk_datatable_scoring_filter_text($risk, 'current', $scoring);
                        break;

                    case "residual_risk_new":
                        $data_row[] = render_risk_datatable_scoring_cell_html($risk, 'target', $scoring);
                        $filter_data[$column] = get_risk_datatable_scoring_filter_text($risk, 'target', $scoring);
                        break;
                    case "submission_date":
                        // Simplified date display
                        $submission_date = date("Y-m-d H:i:s", strtotime($risk['submission_date']));
                        $data_row[] = $escaper->escapeHtml($submission_date);
                        $filter_data[$column] = $submission_date;
                        break;
                    case "mitigation_planned":
                        // Display mitigation planned exactly like original function
                        $data_row[] = "<div data-id=". $escaper->escapeHtml(convert_id($risk['id'])) ." class=\"text-center open-mitigation mitigation active-cell\" >".$mitigation_planned."</div>";
                        $filter_data[$column] = $mitigation_planned;
                        break;
                    case "management_review":
                        // Display management review exactly like original function
                        $data_row[] = "<div data-id=". $escaper->escapeHtml(convert_id($risk['id'])) ." class=\"text-center open-review management active-cell\">".$management_review."</div>";
                        $filter_data[$column] = $management_review;
                        break;
                    default:
                        $value = $risk[$column] ?? '';
                        $data_row[] = $escaper->escapeHtml($value);
                        $filter_data[$column] = $value;
                        break;
                }
            }

            // Safety: ensure row length matches header length to prevent DataTables "unknown parameter" warnings
            $expected_cols = count($columns);
            $actual_cols = count($data_row);
            if ($actual_cols < $expected_cols) {
                $data_row = array_pad($data_row, $expected_cols, "");
            } elseif ($actual_cols > $expected_cols) {
                $data_row = array_slice($data_row, 0, $expected_cols);
            }
            
            $risk["data_row"] = $data_row;
            $risk["filter_data"] = $filter_data;
            $risks_data[] = $risk;
        }

        // Apply column filters
        $data = array();
        foreach ($risks_data as $key=>$risk) {
            $filter_data = $risk["filter_data"];
            $success = true;
            foreach($column_filters as $column_name => $val) {
                if(stripos($filter_data[$column_name], $val) === false) {
                    $success = false;
                }
            }
            if($success == true) $data[] = $risk["data_row"];
        }
        
        // Debug: Log data processing
        error_log("DEBUG: risks_data count: " . count($risks_data));
        error_log("DEBUG: column_filters count: " . count($column_filters));
        error_log("DEBUG: data count after filtering: " . count($data));

        // Apply pagination
        $risks_by_page = [];
        if($length == -1) {
            $risks_by_page = $data;
        } else {
            for($i=$start; $i<count($data) && $i<$start + $length; $i++) {
                $risks_by_page[] = $data[$i];
            }
        }
        
        $recordsTotal = count($data);
        $data = array(
            'draw' => $draw,
            'recordsTotal' => $recordsTotal,
            'recordsFiltered' => $recordsTotal,
            'data' => $risks_by_page
        );

    $result = array(
        'draw' => $data['draw'],
        'data' => $data['data'],
        'recordsTotal' => $data['recordsTotal'],
        'recordsFiltered' => $data['recordsFiltered'],
    );
    
    error_log("My Plan Mitigations Debug - Final result: " . json_encode($result));
    
    echo json_encode($result);
    exit;
}

// Custom function to get risks requiring mitigations for specific user
function get_my_risks_for_mitigation($user_id, $order_field=false, $order_dir=false) {
    
    // Open the database connection
    $db = db_open();
    
    // If sort_field is defined, set sort query
    if($order_field) {
        $order_dir = $order_dir=="asc" ? "asc" : "desc";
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
    
    // Query the database for risks requiring mitigations for specific user
    $stmt = $db->prepare("
        SELECT
            a.calculated_risk,
            a.current_risk,
            a.target_risk AS residual_risk_new,
            a.current_likelihood,
            a.current_impact,
            a.target_likelihood,
            a.target_impact,
            a.scoring_method,
            a.CLASSIC_likelihood,
            a.CLASSIC_impact,
            b.*, c.next_review,
            CASE
                WHEN a.current_risk IS NOT NULL AND a.current_risk > 0 THEN a.current_risk
                WHEN a.target_risk IS NOT NULL AND a.target_risk > 0 THEN a.target_risk
                ELSE a.calculated_risk
            END AS residual_risk,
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
            b.status != 'Closed' AND b.owner = :user_id
        GROUP BY b.id
        {$sort_query}
    ");
    
    $stmt->bindParam(':user_id', $user_id, PDO::PARAM_INT);
    $stmt->execute();
    
    // Store the list in the array
    $array = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    // Close the database connection
    db_close($db);
    
    return $array;
}

// Custom API for saving My Plan Mitigation Display Settings
function saveCustomMyPlanMitigationDisplaySettingsAPI(){
    global $escaper, $lang;
    api_guard_permission('riskmanagement');
    if(isset($_POST["risk_colums"]) && isset($_POST["mitigation_colums"]) && isset($_POST["review_colums"])){
        $data = array(
            "risk_colums" => $_POST["risk_colums"],
            "mitigation_colums" => $_POST["mitigation_colums"],
            "review_colums" => $_POST["review_colums"],
        );
        save_custom_risk_display_settings("custom_my_plan_mitigation_display_settings", $data);
        set_alert(true, "good", $lang['SavedSuccess']);
        json_response(200, get_alert(true), null);
    } else {
            set_alert(true, "bad", $lang['NoDataAvailable']);
        json_response(400, get_alert(true), NULL);
    }
    return;
}

?>