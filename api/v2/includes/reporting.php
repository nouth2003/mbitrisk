<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

// Include required functions file
require_once(realpath(__DIR__ . '/api.php'));
require_once(realpath( __DIR__ . '/../../../includes/reporting.php'));
require_once(realpath(__DIR__ . '/../../../includes/functions.php'));

require_once(language_file());

/*****************************************
 * FUNCTION: API V2 REPORTS RISK AVERAGE *
 * ***************************************/
function api_v2_reports_risk_average()
{
    // Check that this user has the ability to view risks
    api_v2_check_permission("viewrisks");

    // Get the risk id, type and timeframe
    $risk_id = get_param("GET", "risk_id", null);
    $type = get_param("GET", "type", "inherent");
    $timeframe = get_param("GET", "timeframe", "day");

    $data = get_reports_risk_average_chart_data($type, $timeframe, $risk_id);

    if (empty($data['dates'])) {
        api_v2_json_result(204, "NO CONTENT: Unable to find the requested data.", null);
        return;
    }

    api_v2_json_result(200, "SUCCESS", $data);
}

/********************************************
 * FUNCTION: API V2 REPORTS RISK OPEN COUNT *
 * ******************************************/
function api_v2_reports_risk_open_count()
{
    // Check that this user has the ability to view risks
    api_v2_check_permission("viewrisks");

    // Get the timeframe
    $timeframe = get_param("GET", "timeframe", "day");

    $data = get_reports_risk_open_count_chart_data($timeframe);

    if (empty($data['dates'])) {
        api_v2_json_result(204, "NO CONTENT: Unable to find the requested data.", null);
        return;
    }

    api_v2_json_result(200, "SUCCESS", $data);
}

?>
