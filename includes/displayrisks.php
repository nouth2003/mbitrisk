<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
* License, v. 2.0. If a copy of the MPL was not distributed with this
* file, You can obtain one at http://mozilla.org/MPL/2.0/. */
require_once(realpath(__DIR__ . '/../vendor/autoload.php'));

require_once(realpath(__DIR__ . '/functions.php'));

/**
 * Read-only field wrapper for Details (Inherent Risk) tab — matches mitigation tab #f8f9fa styling.
 */
function details_tab_view_value_wrap(string $value, bool $allow_empty_dash = true): string
{
    global $escaper;

    $trimmed = trim($value);
    if ($trimmed === '' && $allow_empty_dash) {
        $inner = "<span class='text-muted'>—</span>";
    } else {
        $inner = $escaper->escapeHtml($value);
    }

    return "<div class='details-tab-field-display bg-light border-0 rounded py-2 px-3 w-100'>" . $inner . "</div>";
}

/**
 * Read-only field wrapper that preserves sanitized HTML (assessment, notes, etc.).
 */
function details_tab_view_html_wrap(string $html, string $extra_classes = ''): string
{
    $class = trim('details-tab-field-display bg-light border-0 rounded py-2 px-3 w-100 ' . $extra_classes);

    return "<div class='" . $class . "'>" . $html . "</div>";
}

/*****************************************
* FUNCTION: DISPLAY SUBMISSION_DATE VIEW *
******************************************/
function display_submission_date_view($submission_date, $panel_name="")
{

    global $lang, $escaper;

    if($panel_name=="top" || $panel_name=="bottom") {
        $span1 = "col-2";
        $span2 = "col-10";
    } else {
        $span1 = "col-4";
        $span2 = "col-8";
    }
    echo "
        <div class='row mb-2'>
            <div class='{$span1} d-flex align-items-center justify-content-end'>
                <label>" . $escaper->escapeHtml($lang['SubmissionDate']) . ":</label>
            </div>
            <div class='{$span2}'>" .
                details_tab_view_value_wrap((string) $submission_date) . "
            </div>
        </div>
    ";
}

/**********************************
* FUNCTION: DISPLAY CATEGORY VIEW *
***********************************/
function display_category_view($category, $panel_name="")
{
    
    global $lang, $escaper;


    if($panel_name=="top" || $panel_name=="bottom") {
        $span1 = "col-2";
        $span2 = "col-10";
    } else {
        $span1 = "col-4";
        $span2 = "col-8";
    }

    echo "
        <div class='row mb-2'>
            <div class='{$span1} d-flex align-items-center justify-content-end'>
                <label>" . $escaper->escapeHtml($lang['Category']) . ": </label>
            </div>
            <div class='{$span2}'>" .
                details_tab_view_value_wrap(get_name_by_value("category", $category)) . "
            </div>
        </div>
    ";
}

/***************************************
* FUNCTION: DISPLAY SITE LOCATION VIEW *
****************************************/
function display_site_location_view($location, $panel_name="")
{

    global $lang, $escaper;


   if($panel_name=="top" || $panel_name=="bottom") {
        $span1 = "col-2";
        $span2 = "col-10";
    } else {
        $span1 = "col-4";
        $span2 = "col-8";
    }

    echo "
        <div class='row mb-2'>
            <div class='{$span1} d-flex align-items-center justify-content-end'>
                <label>" . $escaper->escapeHtml($lang['SiteLocation']) . ":</label> 
            </div>
            <div class='{$span2}'>" .
                details_tab_view_value_wrap(get_names_by_multi_values("location", $location, false, "; ")) . "
            </div>
        </div>
    ";
}

/***********************************************
* FUNCTION: DISPLAY EXTERNAL REFERENCE ID VIEW *
************************************************/
function display_external_reference_id_view($reference_id, $panel_name="")
{

    global $lang, $escaper;

    if($panel_name=="top" || $panel_name=="bottom") {
        $span1 = "col-2";
        $span2 = "col-10";
    } else {
        $span1 = "col-4";
        $span2 = "col-8";
    }

    echo "
        <div class='row mb-2'>
            <div class='wrap-text {$span1} d-flex align-items-center justify-content-end'>
                <label>" . $escaper->escapeHtml($lang['ExternalReferenceId']) . ":</label>
            </div>
            <div class='{$span2}'>" .
                details_tab_view_value_wrap((string) $reference_id) . "
            </div>
        </div>
    ";
}

/*****************************************
* FUNCTION: DISPLAY RISK CODE VIEW *
******************************************/
function display_risk_code_view($risk_code, $panel_name="")
{

    global $lang, $escaper;

    if($panel_name=="top" || $panel_name=="bottom") {
        $span1 = "col-2";
        $span2 = "col-10";
    } else {
        $span1 = "col-4";
        $span2 = "col-8";
    }

    echo "
        <div class='row mb-2'>
            <div class='wrap-text {$span1} d-flex align-items-center justify-content-end'>
                <label>" . $escaper->escapeHtml($lang['RiskCode'] ?? 'Risk Code') . ":</label>
            </div>
            <div class='{$span2}'>" .
                details_tab_view_value_wrap((string) $risk_code) . "
            </div>
        </div>
    ";
}

/********************************************
* FUNCTION: DISPLAY CONTROL REGULATION VIEW *
*********************************************/
function display_control_regulation_view($regulation, $panel_name="")
{

    global $lang, $escaper;


    if($panel_name=="top" || $panel_name=="bottom") {
        $span1 = "col-2";
        $span2 = "col-10";
    } else {
        $span1 = "col-4";
        $span2 = "col-8";
    }

    echo "
        <div class='row mb-2'>
            <div class='{$span1} d-flex align-items-center justify-content-end'>
                <label>" . $escaper->escapeHtml($lang['ControlRegulation']) . ": </label>
            </div>
            <div class='{$span2}'>" .
                details_tab_view_value_wrap(get_name_by_value("frameworks", $regulation)) . "
            </div>
        </div>
    ";
}

/****************************************
* FUNCTION: DISPLAY CONTROL NUMBER VIEW *
*****************************************/
function display_control_number_view($control_number, $panel_name="")
{
     
    global $lang, $escaper;

    if($panel_name=="top" || $panel_name=="bottom") {
        $span1 = "col-2";
        $span2 = "col-10";
    } else {
        $span1 = "col-4";
        $span2 = "col-8";
    }

    echo "
        <div class='row mb-2'>
            <div class='{$span1} d-flex align-items-center justify-content-end'>
                <label>" . $escaper->escapeHtml($lang['ControlNumber']) . ":</label>
            </div>
            <div class='{$span2}'>" .
                details_tab_view_value_wrap((string) $control_number) . "
            </div>
        </div>
    ";
}

/*****************************************
* FUNCTION: DISPLAY AFFECTED ASSETS VIEW *
******************************************/
function display_affected_assets_view($risk_id, $panel_name="")
{

    global $lang, $escaper;

    $data = get_assets_and_asset_groups_of_type($risk_id, 'risk', true);


    if($panel_name=="top" || $panel_name=="bottom") {
        $span1 = "col-2";
        $span2 = "col-10";
    } else {
        $span1 = "col-4";
        $span2 = "col-8";
    }

    echo "
        <div class='row mb-2'>
            <div class='{$span1} d-flex align-items-center justify-content-end'>
                <label>" . $escaper->escapeHtml($lang['AffectedAssets']) . ":</label>
            </div>
            <div class='{$span2}'>
                <div class='details-tab-field-display bg-light border-0 rounded py-2 px-3 w-100'>
    ";

    if ($data) {

        echo "
                <select class='assets-asset-groups-select-disabled' multiple >
        ";

        foreach($data as $item) {

            echo "
                    <option data-data='" . json_encode(array('class' => $item['class'])) . "' selected>" . $escaper->escapeHtml($item['name']) . "</option>
            ";

        }

        echo "
                </select>
        ";
    } else {
        echo "<span class='text-muted'>—</span>";
    }

    echo "
                </div>
            </div>
        </div>
    ";
}

/************************************
* FUNCTION: DISPLAY TECHNOLOGY VIEW *
*************************************/
function display_technology_view($technology, $panel_name="")
{

    global $lang, $escaper;

    if($panel_name=="top" || $panel_name=="bottom") {
        $span1 = "col-2";
        $span2 = "col-10";
    } else {
        $span1 = "col-4";
        $span2 = "col-8";
    }

    echo "
        <div class='row mb-2'>
            <div class='{$span1} d-flex align-items-center justify-content-end'>
                <label>" . $escaper->escapeHtml($lang['Technology']) . ": </label>
            </div>
            <div class='{$span2}'>" .
                details_tab_view_value_wrap(get_technology_names($technology)) . "
            </div>
        </div>
    ";
}
    
/******************************
* FUNCTION: DISPLAY TEAM VIEW *
*******************************/
function display_team_view($team, $panel_name="", $label = null)
{

    global $lang, $escaper;

    if ($label === null) {
        $label = $lang['Team'];
    }

    // Team is now single value (primary team ID)
    // Get team name directly from database
    $team_name = "";
    if (!empty($team)) {
        $db = db_open();
        $stmt = $db->prepare("SELECT name FROM team WHERE value = :team_id LIMIT 1");
        $stmt->bindParam(":team_id", $team, PDO::PARAM_INT);
        $stmt->execute();
        $result = $stmt->fetch(PDO::FETCH_ASSOC);
        db_close($db);
        if ($result) {
            $team_name = $result['name'];
        }
    }


    if($panel_name=="top" || $panel_name=="bottom") {
        $span1 = "col-2";
        $span2 = "col-10";
    } else {
        $span1 = "col-4";
        $span2 = "col-8";
    }

    echo "
        <div class='row mb-2'>
            <div class='{$span1} d-flex align-items-center justify-content-end'>
                <label>" . $escaper->escapeHtml($label) . ": </label>
            </div>
            <div class='{$span2}'>" .
                details_tab_view_value_wrap($team_name) . "
            </div>
        </div>
    ";
}    
    
/*************************************************
* FUNCTION: DISPLAY ADDITIONAL STAKEHOLDERS VIEW *
**************************************************/
function display_additional_stakeholders_view($additional_stakeholders, $panel_name="")
{

    global $lang, $escaper;


    if($panel_name=="top" || $panel_name=="bottom") {
        $span1 = "col-2";
        $span2 = "col-10";
    } else {
        $span1 = "col-4";
        $span2 = "col-8";
    }
    
    echo "
        <div class='row mb-2'>
            <div class='{$span1} d-flex align-items-center justify-content-end'>
                <label>" . $escaper->escapeHtml($lang['AdditionalStakeholders']) . ": </label>
            </div>
            <div class='{$span2}'>" .
                details_tab_view_value_wrap(get_stakeholder_usernames_and_names($additional_stakeholders)) . "
            </div>
        </div>
    ";
}
    
/*******************************
* FUNCTION: DISPLAY OWNER VIEW *
********************************/
function display_owner_view($owner, $panel_name="")
{

    global $lang, $escaper;


    if($panel_name=="top" || $panel_name=="bottom") {
        $span1 = "col-2";
        $span2 = "col-10";
    } else {
        $span1 = "col-4";
        $span2 = "col-8";
    }

    echo "
        <div class='row mb-2'>
            <div class='{$span1} d-flex align-items-center justify-content-end'>
                <label>" . $escaper->escapeHtml($lang['Owner']) . ": </label>
            </div>
            <div class='{$span2}'>" .
                details_tab_view_value_wrap(get_user_username_and_name($owner)) . "
            </div>
        </div>
    ";
}    
    
/**************************************
* FUNCTION: DISPLAY SUBMITTED BY VIEW *
***************************************/
function display_submitted_by_view($submitted_by, $panel_name="")
{

    global $lang, $escaper;


    if($panel_name=="top" || $panel_name=="bottom") {
        $span1 = "col-2";
        $span2 = "col-10";
    } else {
        $span1 = "col-4";
        $span2 = "col-8";
    }

    echo "
        <div class='row mb-2'>
            <div class='{$span1} d-flex align-items-center justify-content-end'>
                <label>" . $escaper->escapeHtml($lang['SubmittedBy']) . ": </label>
            </div>
            <div class='{$span2}'>" .
                details_tab_view_value_wrap(get_user_username_and_name($submitted_by)) . "
            </div>
        </div>
    ";
}

/*************************************
* FUNCTION: DISPLAY RISK SOURCE VIEW *
**************************************/
function display_risk_source_view($source, $panel_name="")
{

    global $lang, $escaper;


    if($panel_name=="top" || $panel_name=="bottom") {
        $span1 = "col-2";
        $span2 = "col-10";
    } else {
        $span1 = "col-4";
        $span2 = "col-8";
    }

    echo "
        <div class='row mb-2'>
            <div class='{$span1} d-flex align-items-center justify-content-end'>
                <label>" . $escaper->escapeHtml($lang['RiskSource']) . ": </label>
            </div>
            <div class='{$span2}'>" .
                details_tab_view_value_wrap(get_name_by_value("source", $source)) . "
            </div>
        </div>
    ";
}
    
/*********************************************
* FUNCTION: DISPLAY RISK SCORING METHOD VIEW *
**********************************************/
function display_risk_scoring_method_view($scoring_method, $CLASSIC_likelihood="", $CLASSIC_impact="", $panel_name="")
{
    
    global $lang, $escaper;

    $inherent_likelihood_label = isset($lang['InherentLikelihood']) ? $lang['InherentLikelihood'] : 'Inherent Likelihood';
    $inherent_impact_label = isset($lang['InherentImpact']) ? $lang['InherentImpact'] : 'Inherent Impact';


    if($panel_name=="top" || $panel_name=="bottom") {
        $span1 = "col-2";
        $span2 = "col-10";
    } else {
        $span1 = "col-4";
        $span2 = "col-8";
    }

    echo "
        <div class='row mb-2'>
            <div class='{$span1} d-flex align-items-center justify-content-end'>
                <label>" . $escaper->escapeHtml($lang['RiskScoringMethod']) . ": </label>
            </div>
            <div class='{$span2}'>" .
                details_tab_view_value_wrap(get_name_by_value("scoring_methods", $scoring_method)) . "
            </div>
        </div>
    ";
    
    if($scoring_method == "1") {

        echo "
        <div class='row mb-2'>
            <div class='{$span1} d-flex align-items-center justify-content-end'>
                <label>" . $escaper->escapeHtml($inherent_likelihood_label) . ": </label>
            </div>
            <div class='{$span2}'>" .
                details_tab_view_value_wrap(get_name_by_value("likelihood", $CLASSIC_likelihood)) . "
            </div>
        </div>
        <div class='row mb-2'>
            <div class='{$span1} d-flex align-items-center justify-content-end'>
                <label>" . $escaper->escapeHtml($inherent_impact_label) . ": </label>
            </div>
            <div class='{$span2}'>" .
                details_tab_view_value_wrap(get_name_by_value("impact", $CLASSIC_impact)) . "
            </div>
        </div>
        ";
    }
    
}

/*****************************************
* FUNCTION: DISPLAY RISK ASSESSMENT VIEW *
******************************************/
function display_risk_assessment_view($assessment , $panel_name="")
{

    global $lang, $escaper;


    if($panel_name=="top" || $panel_name=="bottom") {
        $span1 = "col-2";
        $span2 = "col-10";
    } else {
        $span1 = "col-4";
        $span2 = "col-8";
    }

    echo "
        <div class='row mb-2'>
            <div class='{$span1} d-flex align-items-center justify-content-end'>
                <label>" . $escaper->escapeHtml($lang['RiskAssessment']) . ": </label>
            </div>
            <div class='{$span2}'>" .
                details_tab_view_html_wrap($escaper->purifyHtml($assessment), 'rich-text-container risk-details-assessment') . "
            </div>
        </div>
    ";
}

/******************************************
* FUNCTION: DISPLAY ADDITIONAL NOTES VIEW *
*******************************************/
function display_additional_notes_view($notes, $panel_name="")
{

    global $lang, $escaper;


    if($panel_name=="top" || $panel_name=="bottom") {
        $span1 = "col-2";
        $span2 = "col-10";
    } else {
        $span1 = "col-4";
        $span2 = "col-8";
    }

    echo "
        <div class='row mb-2'>
            <div class='{$span1} d-flex align-items-center justify-content-end'>
                <label>" . $escaper->escapeHtml($lang['AdditionalNotes']) . ": </label>
            </div>
            <div class='{$span2}'>" .
                details_tab_view_html_wrap($escaper->purifyHtml($notes), 'rich-text-container risk-details-additional-notes') . "
            </div>
        </div>
    ";
}

/******************************************
* FUNCTION: DISPLAY ADDITIONAL NOTES VIEW *
*******************************************/
function display_jira_issue_key_view($jira_issue_key, $panel_name="")
{
    // We're not displaying anything if the extra isn't turned on
    if (!jira_extra()) {
        return;
    }

    global $lang, $escaper;

    if ($jira_issue_key) {
        preg_match('/^([A-Z][A-Z_0-9]+)-[0-9][0-9]*$/', $jira_issue_key, $matches);
        $project_key = $matches[1] ?? '';
    }


    if($panel_name=="top" || $panel_name=="bottom") {
        $span1 = "col-2";
        $span2 = "col-10";
    } else {
        $span1 = "col-4";
        $span2 = "col-8";
    }

    echo "
        <div class='row mb-2'>
            <div class='{$span1} d-flex align-items-center justify-content-end'>
                <label>" . $escaper->escapeHtml($lang['JiraIssueKey']) . ": </label>
            </div>
            <div class='{$span2}'>" .
                details_tab_view_html_wrap(
                    "<strong style='cursor: default;'>" . $escaper->escapeHtml($jira_issue_key) . "</strong>"
                    . ($jira_issue_key
                        ? " <a href='" . get_setting('JiraInstanceURL') . "projects/{$project_key}/issues/{$jira_issue_key}' target='_blank' class='btn btn-default btn-sm' style='margin-left: 10px;'>" . $escaper->escapeHtml($lang['Open']) . "</a>"
                        : '')
                ) . "
            </div>
        </div>
    ";
}

/**************************************************
* FUNCTION: DISPLAY SUPPORTING DOCUMENTATION VIEW *
***************************************************/
function display_supporting_documentation_view($risk_id, $view_type, $panel_name="")
{

    global $lang, $escaper;

    if($panel_name=="top" || $panel_name=="bottom") {
        $span1 = "col-2";
        $span2 = "col-10";
    } else {
        $span1 = "col-4";
        $span2 = "col-8";
    }

    echo "
        <div class='row mb-2'>
            <div class='{$span1} d-flex align-items-center justify-content-end'>
                <label>" . $escaper->escapeHtml($lang['SupportingDocumentation']) . ": </label>
            </div>
            <div class='{$span2}'>
                <div class='details-tab-field-display bg-light border-0 rounded py-2 px-3 w-100'>
    ";
                supporting_documentation($risk_id, "view", $view_type);
    echo "
                </div>
            </div>
        </div>
    ";
}
/**************************************
* FUNCTION: DISPLAY RISK MAPPING VIEW *
***************************************/
function display_risk_mapping_view($risk_catalog_mapping, $panel_name="") {

    global $lang, $escaper;


    if($panel_name=="top" || $panel_name=="bottom") {
        $span1 = "col-2";
        $span2 = "col-10";
    } else {
        $span1 = "col-4";
        $span2 = "col-8";
    }

    echo "
        <div class='row mb-2'>
            <div class='{$span1} d-flex align-items-center justify-content-end'>
                <label>" . $escaper->escapeHtml($lang['RiskMapping']) . ":</label>
            </div>
            <div class='{$span2}'>" .
                details_tab_view_value_wrap(get_names_by_multi_values("risk_catalog", $risk_catalog_mapping, false, ", ", true)) . "
            </div>
        </div>
    ";
}
/****************************************
* FUNCTION: DISPLAY THREAT MAPPING VIEW *
*****************************************/
function display_threat_mapping_view($threat_catalog_mapping, $panel_name="")
{

    global $lang, $escaper;


    if($panel_name=="top" || $panel_name=="bottom") {
        $span1 = "col-2";
        $span2 = "col-10";
    } else {
        $span1 = "col-4";
        $span2 = "col-8";
    }

    echo "
        <div class='row mb-2'>
            <div class='{$span1} d-flex align-items-center justify-content-end'>
                <label>" . $escaper->escapeHtml($lang['ThreatMapping']) . ":</label>
            </div>
            <div class='{$span2}'>" .
                details_tab_view_value_wrap(get_names_by_multi_values("threat_catalog", $threat_catalog_mapping, false, ", ", true)) . "
            </div>
        </div>
    ";
}

/*********************************************************
* FUNCTION: DISPLAY MAIN FIELDS BY PANEL IN DETAILS VIEW *
**********************************************************/
function display_main_detail_fields_by_panel_view($panel_name, $fields, $risk_id, $submission_date, $submitted_by, $subject, $reference_id, $risk_code, $regulation, $control_number, $location, $source, $category, $team, $additional_stakeholders, $technology, $owner, $assessment, $notes, $scoring_method, $CLASSIC_likelihood, $CLASSIC_impact, $tags, $jira_issue_key, $risk_catalog_mapping, $threat_catalog_mapping)
{

    foreach($fields as $field) {
        // Check if this field is main field and details in left panel
        if($field['panel_name'] == $panel_name && $field['tab_index'] == 1) {
            if($field['is_basic'] == 1) {
                if($field['active'] == 0) {
                    echo "<div style='display: none'>";
                    echo $field['name'];
                }
                
                switch($field['name']) {
                    case 'SubmissionDate':
                        display_submission_date_view($submission_date, $panel_name);
                        break;
                    
                    case 'Category':
                        display_category_view($category, $panel_name);
                        break;
                        
                    case 'SiteLocation':
                        display_site_location_view($location, $panel_name);
                        break;
                        
                    case 'ExternalReferenceId':
                        display_external_reference_id_view($reference_id, $panel_name);
                        break;
                        
                    case 'RiskCode':
                        display_risk_code_view($risk_code, $panel_name);
                        break;
                        
                    case 'ControlRegulation':
                        display_control_regulation_view($regulation, $panel_name);
                        break;
                        
                    case 'ControlNumber':
                        display_control_number_view($control_number, $panel_name);
                        break;
                        
                    case 'AffectedAssets':
                        display_affected_assets_view($risk_id, $panel_name);
                        break;
                        
                    case 'Technology':
                        display_technology_view($technology, $panel_name);
                        break;
                        
                    case 'Team':
                        display_team_view($team, $panel_name);
                        break;
                        
                    case 'AdditionalStakeholders':
                        display_additional_stakeholders_view($additional_stakeholders, $panel_name);
                        break;
                    
                    case 'Owner':
                        display_owner_view($owner, $panel_name);
                        break;
                    
                    case 'SubmittedBy':
                        display_submitted_by_view($submitted_by, $panel_name);
                        break;
                        
                    case 'RiskSource':
                        display_risk_source_view($source, $panel_name);
                        break;
                        
                    case 'RiskScoringMethod':
                        display_risk_scoring_method_view($scoring_method, $CLASSIC_likelihood, $CLASSIC_impact, $panel_name);
                        break;
                    
                    case 'RiskAssessment':
                        display_risk_assessment_view($assessment, $panel_name);
                        break;

                    case 'AdditionalNotes':
                        display_additional_notes_view($notes, $panel_name);
                        break;

                    case 'JiraIssueKey':
                        display_jira_issue_key_view($jira_issue_key, $panel_name);
                        break;

                    case 'SupportingDocumentation':
                        display_supporting_documentation_view($risk_id, 1, $panel_name);
                        break;

                    case 'Tags':
                        display_risk_tags_view($tags, $panel_name);
                        break;

                    case 'RiskMapping':
                        display_risk_mapping_view($risk_catalog_mapping, $panel_name);
                        break;

                    case 'ThreatMapping':
                        display_threat_mapping_view($threat_catalog_mapping, $panel_name);
                        break;
                }

                if($field['active'] == 0){
                    echo "</div>";
                }
            }
            // If custom field
            else
            {
                // If customization extra is enabled
                if(customization_extra())
                {
                    // Include the extra
                    require_once(realpath(__DIR__ . '/../extras/customization/index.php'));
                    
                    $custom_values = getCustomFieldValuesByRiskId($risk_id);
                    display_custom_field_risk_view($field, $custom_values, 0, $panel_name);
                }
            }
        }
    }
}

/*****************************************
* FUNCTION: DISPLAY SUBMISSION DATE EDIT *
******************************************/
function display_submission_date_edit($submission_date, $panel_name="")
{

    global $lang, $escaper;

    if($panel_name=="top" || $panel_name=="bottom") {
        $span1 = "col-2";
        $span2 = "col-10";
    } else {
        $span1 = "col-4";
        $span2 = "col-8";
    }

    echo "
        <div class='row mb-2'>
            <div class='{$span1} d-flex align-items-center justify-content-end'>
                <label>" . $escaper->escapeHtml($lang['SubmissionDate']) . ": </label>
            </div>
            <div class='{$span2}'>
                <input style='cursor: default;' type='text' name='submission_date'  size='50' value='" . $escaper->escapeHtml($submission_date) . "' title='" . $escaper->escapeHtml($submission_date) . "' class='datepicker form-control' />
            </div>
        </div>
    ";
}

/**********************************
* FUNCTION: DISPLAY CATEGORY EDIT *
***********************************/
function display_category_edit($category, $panel_name="")
{

    global $lang, $escaper;


    if($panel_name=="top" || $panel_name=="bottom") {
        $span1 = "col-2";
        $span2 = "col-10";
    } else {
        $span1 = "col-4";
        $span2 = "col-8";
    }

    echo "
        <div class='row mb-2'>
            <div class='{$span1} d-flex align-items-center justify-content-end'>
                <label>" . $escaper->escapeHtml($lang['Category']) . ": </label>
            </div>
            <div class='{$span2}'>
    ";
                create_dropdown("category", $category);
    echo "
            </div>
        </div>
    ";
}

/**********************************
* FUNCTION: DISPLAY LOCATION EDIT *
***********************************/
function display_location_edit($location, $panel_name="")
{

    global $lang, $escaper;


    if($panel_name=="top" || $panel_name=="bottom") {
        $span1 = "col-2";
        $span2 = "col-10";
    } else {
        $span1 = "col-4";
        $span2 = "col-8";
    }

    echo "
        <div class='row mb-2'>
            <div class='{$span1} d-flex align-items-center justify-content-end'>
                <label>" . $escaper->escapeHtml($lang['SiteLocation']) . ": </label>
            </div>
            <div class='{$span2}'>
    ";

    if($location) {
        $locations = explode(",", $location);
    } else {
        $locations = [];
    }
    
                create_multiple_dropdown("location", $locations, NULL, NULL, false, "", "", true, " class='multiselect' ");
    echo "
            </div>
        </div>
    ";
}

/***********************************************
* FUNCTION: DISPLAY EXTERNAL REFERENCE ID EDIT *
************************************************/
function display_external_reference_id_edit($reference_id, $panel_name="")
{

    global $lang, $escaper;

    if($panel_name=="top" || $panel_name=="bottom") {
        $span1 = "col-2";
        $span2 = "col-10";
    } else {
        $span1 = "col-4";
        $span2 = "col-8";
    }

    echo "
        <div class='row mb-2'>
            <div class='{$span1} d-flex align-items-center justify-content-end'>
                <label>" . $escaper->escapeHtml($lang['ExternalReferenceId']) . ": </label>
            </div>
            <div class='{$span2}'>
                <input type='text' name='reference_id' id='reference_id' class='form-control' size='20' value='" . $escaper->escapeHtml($reference_id) . "' maxlength='20'/>
            </div>
        </div>
    ";
}

/******************************************
* FUNCTION: DISPLAY RISK CODE EDIT *
*******************************************/
function display_risk_code_edit($risk_code, $panel_name="")
{

    global $lang, $escaper;

    if($panel_name=="top" || $panel_name=="bottom") {
        $span1 = "col-2";
        $span2 = "col-10";
    } else {
        $span1 = "col-4";
        $span2 = "col-8";
    }

    echo "
        <div class='row mb-2'>
            <div class='{$span1} d-flex align-items-center justify-content-end'>
                <label>" . $escaper->escapeHtml($lang['RiskCode'] ?? 'Risk Code') . ":</label>
            </div>
            <div class='{$span2}'>
                <input type='text' name='risk_code' id='risk_code' class='form-control' size='20' value='" . $escaper->escapeHtml($risk_code) . "' maxlength='50' readonly disabled title='Risk Code is system-generated and immutable'/>
            </div>
        </div>
    ";
}
    
/********************************************
* FUNCTION: DISPLAY CONTROL REGULATION EDIT *
*********************************************/
function display_control_regulation_edit($regulation, $panel_name="")
{

    global $lang, $escaper;


    if($panel_name=="top" || $panel_name=="bottom") {
        $span1 = "col-2";
        $span2 = "col-10";
    } else {
        $span1 = "col-4";
        $span2 = "col-8";
    }

    echo "
        <div class='row mb-2'>
            <div class='{$span1} d-flex align-items-center justify-content-end'>
                <label>" . $escaper->escapeHtml($lang['ControlRegulation']) . ": </label>
            </div>
            <div class='{$span2}'>
    ";
                create_dropdown("frameworks", $regulation, "regulation");
    echo "
            </div>
        </div>
    ";
}

/****************************************
* FUNCTION: DISPLAY CONTROL NUMBER EDIT *
*****************************************/
function display_control_number_edit($control_number, $panel_name="")
{

    global $lang, $escaper;

    if($panel_name=="top" || $panel_name=="bottom") {
        $span1 = "col-2";
        $span2 = "col-10";
    } else {
        $span1 = "col-4";
        $span2 = "col-8";
    }

    echo "
        <div class='row mb-2'>
            <div class='{$span1} d-flex align-items-center justify-content-end'>
                <label>" . $escaper->escapeHtml($lang['ControlNumber']) . ": </label>
            </div>
            <div class='{$span2}'>
                <input type='text' class='form-control' name='control_number' id='control_number' size='20' value='" . $escaper->escapeHtml($control_number) . "' maxlength='50'/>
            </div>
        </div>
    ";
}

/*****************************************
* FUNCTION: DISPLAY AFFECTED ASSETS EDIT *
******************************************/
function display_affected_assets_edit($risk_id, $panel_name="")
{

    global $lang, $escaper;


    if($panel_name=="top" || $panel_name=="bottom") {
        $span1 = "col-2";
        $span2 = "col-10";
    } else {
        $span1 = "col-4";
        $span2 = "col-8";
    }

    echo "
        <div class='row'>
            <div class='{$span1} d-flex align-items-center justify-content-end'>
                <label>" . $escaper->escapeHtml($lang['AffectedAssets']) . ": </label>
            </div>
            <div class='{$span2} affected-assets'>
                <select class='assets-asset-groups-select' name='assets_asset_groups[]' multiple placeholder='" . $escaper->escapeHtml($lang['AffectedAssetsWidgetPlaceholder']) . "'>
                </select>
            </div>
        </div>

    ";
}

/************************************
* FUNCTION: DISPLAY TECHNOLOGY EDIT *
*************************************/
function display_technology_edit($technology, $panel_name="")
{

    global $lang, $escaper;

    if($panel_name=="top" || $panel_name=="bottom") {
        $span1 = "col-2";
        $span2 = "col-10";
    } else {
        $span1 = "col-4";
        $span2 = "col-8";
    }

    echo "
        <div class='row mb-2'>
            <div class='{$span1} d-flex align-items-center justify-content-end'>
                <label>" . $escaper->escapeHtml($lang['Technology']) . ": </label>
            </div>
            <div class='{$span2}'>
    ";

    $technology_values = ":" . implode(":", explode(",", (string)$technology)) . ":";

                create_multiple_dropdown("technology", $technology_values, NULL, NULL, false, "", "", true, " class='multiselect' ");
    echo "
            </div>
        </div>
    ";
}

/*************************************************
 * FUNCTION: MITIGATION TEAM PRIMARY ID (single) *
 *************************************************/
function mitigation_team_primary_id($mitigation_team)
{
    if ($mitigation_team === null || $mitigation_team === '') {
        return '';
    }
    if (is_array($mitigation_team)) {
        return !empty($mitigation_team) ? (int) reset($mitigation_team) : '';
    }
    $parts = array_filter(array_map('trim', explode(',', (string) $mitigation_team)));

    return $parts ? (int) $parts[0] : '';
}

/**
 * Current Mitigation Owner + Team + Date row (view) — mirrors target tab meta layout.
 *
 * @param mixed $mitigation_owner
 * @param mixed $mitigation_team
 * @param mixed $mitigation_date
 */
function display_current_mitigation_owner_team_view(
    $mitigation_owner,
    $mitigation_team,
    $mitigation_date = null,
    bool $show_owner = true,
    bool $show_team = true,
    bool $show_date = true
): void {
    global $lang, $escaper;

    if (!$show_owner && !$show_team && !$show_date) {
        return;
    }

    $owner_label = $lang['CurrentMitigationOwner'] ?? 'Current Mitigation Owner';
    $team_label = $lang['CurrentMitigationTeam'] ?? 'Current Mitigation Team';
    $date_label = $lang['MitigationDate'] ?? 'Mitigation Date';
    $owner_value = ($mitigation_owner !== null && $mitigation_owner !== '')
        ? get_user_username_and_name($mitigation_owner)
        : '';
    $team_primary = mitigation_team_primary_id($mitigation_team);
    $team_value = ($team_primary !== '')
        ? get_name_by_value('team', $team_primary)
        : '';
    $date_value = $mitigation_date !== null ? (string) $mitigation_date : '';
    $visible_count = ($show_owner ? 1 : 0) + ($show_team ? 1 : 0) + ($show_date ? 1 : 0);
    $row_cols = max(1, $visible_count);

    echo "<div class='row row-cols-1 row-cols-md-{$row_cols} g-2 w-100 mitigation-current-owner-team-row'>";

    if ($show_owner) {
        echo "
            <div class='col'>
                <div class='d-flex align-items-center justify-content-start'>
                    <label class='mb-0 fw-semibold'>" . $escaper->escapeHtml($owner_label) . "</label>
                </div>
                <div class='mt-1 w-100'>
                    <div class='mitigation-current-solution-display bg-light border-0 rounded py-2 px-3 w-100'>"
            . ($owner_value !== '' ? $escaper->escapeHtml($owner_value) : "<span class='text-muted'>—</span>")
            . "</div>
                </div>
            </div>
        ";
    }

    if ($show_team) {
        echo "
            <div class='col'>
                <div class='d-flex align-items-center justify-content-start'>
                    <label class='mb-0 fw-semibold'>" . $escaper->escapeHtml($team_label) . "</label>
                </div>
                <div class='mt-1 w-100'>
                    <div class='mitigation-current-solution-display bg-light border-0 rounded py-2 px-3 w-100'>"
            . ($team_value !== '' ? $escaper->escapeHtml($team_value) : "<span class='text-muted'>—</span>")
            . "</div>
                </div>
            </div>
        ";
    }

    if ($show_date) {
        echo "
            <div class='col'>
                <div class='d-flex align-items-center justify-content-start'>
                    <label class='mb-0 fw-semibold'>" . $escaper->escapeHtml($date_label) . "</label>
                </div>
                <div class='mt-1 w-100'>
                    <div class='mitigation-current-solution-display bg-light border-0 rounded py-2 px-3 w-100'>"
            . ($date_value !== '' ? $escaper->escapeHtml($date_value) : "<span class='text-muted'>—</span>")
            . "</div>
                </div>
            </div>
        ";
    }

    echo '</div>';
}

/**
 * Current Mitigation Owner + Team + Date row (edit) — mirrors target tab meta dropdowns.
 *
 * @param mixed $mitigation_owner
 * @param mixed $mitigation_team
 * @param mixed $mitigation_date
 */
function display_current_mitigation_owner_team_edit(
    $mitigation_owner,
    $mitigation_team,
    $mitigation_date = null,
    bool $show_owner = true,
    bool $show_team = true,
    bool $show_date = true,
    bool $owner_required = false
): void {
    global $lang, $escaper;

    if (!$show_owner && !$show_team && !$show_date) {
        return;
    }

    $owner_label = $lang['CurrentMitigationOwner'] ?? 'Current Mitigation Owner';
    $team_label = $lang['CurrentMitigationTeam'] ?? 'Current Mitigation Team';
    $date_label = $lang['MitigationDate'] ?? 'Mitigation Date';
    $owner_attr = ($mitigation_owner !== null && $mitigation_owner !== '')
        ? " data-selected-owner='" . $escaper->escapeHtml((string) (int) $mitigation_owner) . "'"
        : '';
    if ($owner_required) {
        $owner_attr .= ' required';
    }
    $visible_count = ($show_owner ? 1 : 0) + ($show_team ? 1 : 0) + ($show_date ? 1 : 0);
    $row_cols = max(1, $visible_count);

    echo "<div class='row row-cols-1 row-cols-md-{$row_cols} g-2 w-100 mitigation-current-owner-team-row'>";

    if ($show_owner) {
        $owner_required_mark = $owner_required ? " <span class='text-danger'>*</span>" : '';
        echo "
            <div class='col'>
                <label class='mb-1 fw-semibold'>" . $escaper->escapeHtml($owner_label) . "{$owner_required_mark}</label>
                <div class='w-100'>"
            . create_dropdown(
                'enabled_users',
                $mitigation_owner,
                'current_mitigation_owner',
                true,
                false,
                true,
                "title='" . $escaper->escapeHtml($owner_label) . "'" . $owner_attr,
                "--",
                "",
                true,
                0,
                get_options_from_table('enabled_users_username_name')
            ) . "
                </div>
            </div>
        ";
    }

    if ($show_team) {
        echo "
            <div class='col'>
                <label class='mb-1 fw-semibold'>" . $escaper->escapeHtml($team_label) . "</label>
                <div class='w-100'>"
            . render_team_select_grouped_html(
                mitigation_team_primary_id($mitigation_team),
                'current_mitigation_team',
                'current_mitigation_team',
                "title='" . $escaper->escapeHtml($team_label) . "'"
            ) . "
                </div>
            </div>
        ";
    }

    if ($show_date) {
        echo "
            <div class='col'>
                <label class='mb-1 fw-semibold'>" . $escaper->escapeHtml($date_label) . "</label>
                <div class='w-100'>
                    <input class='form-control w-100' title='" . htmlspecialchars($date_label, ENT_QUOTES, 'UTF-8') . "' type='text' name='mitigation_date' id='mitigation_date' value='" . $escaper->escapeHtml((string) $mitigation_date) . "' disabled='disabled' />
                </div>
            </div>
        ";
    }

    echo '</div>';
}

/**
 * Group team rows by center for optgroup dropdowns (parity with management/view.php).
 *
 * @param array<int, array<string, mixed>> $teams
 * @return array<int|string, array{name: string, prefix: string, teams: array<int, array<string, mixed>>}>
 */
function group_teams_by_center_rows(array $teams): array
{
    $teams_by_center = [];
    foreach ($teams as $t) {
        $center_id = (int)($t['center_id'] ?? 0);
        if ($center_id === 0) {
            $center_name = 'No Center';
            $center_prefix = '';
        } else {
            $center_name = (string)($t['center_name'] ?? '');
            $center_prefix = (string)($t['center_prefix'] ?? '');
        }
        if (!isset($teams_by_center[$center_id])) {
            $teams_by_center[$center_id] = [
                'name' => $center_name,
                'prefix' => $center_prefix,
                'teams' => [],
            ];
        }
        $teams_by_center[$center_id]['teams'][] = $t;
    }

    return $teams_by_center;
}

/**
 * Multiselect team dropdown grouped by center (same optgroup labels as management/view.php).
 *
 * @param array<int|string> $selected
 * @param array<int, array<string, mixed>> $team_rows
 */
function render_team_multiselect_grouped_html(
    array $selected,
    string $field_name,
    string $field_id,
    array $team_rows,
    bool $include_unassigned = false,
    string $custom_attrs = ''
): string {
    global $escaper, $lang;

    $selected = array_map('intval', $selected);
    $teams_by_center = group_teams_by_center_rows($team_rows);

    $html = "<select class='form-select multiselect' {$custom_attrs} multiple='multiple' id='"
        . $escaper->escapeHtml($field_id) . "' name='" . $escaper->escapeHtml($field_name) . "[]'>";

    if ($include_unassigned) {
        $is_selected = in_array(0, $selected, true) ? 'selected' : '';
        $html .= "<option value='0' {$is_selected}>" . $escaper->escapeHtml($lang['Unassigned'] ?? 'Unassigned') . '</option>';
    }

    foreach ($teams_by_center as $center_data) {
        $center_label = $center_data['prefix']
            ? '[' . $center_data['prefix'] . '] ' . $center_data['name']
            : $center_data['name'];
        $html .= "<optgroup label='" . $escaper->escapeHtml($center_label) . "'>";
        foreach ($center_data['teams'] as $t) {
            $team_id = (int)$t['value'];
            $is_selected = in_array($team_id, $selected, true) ? 'selected' : '';
            $html .= "<option value='{$team_id}' {$is_selected}>" . $escaper->escapeHtml((string)$t['name']) . '</option>';
        }
        $html .= '</optgroup>';
    }

    $html .= '</select>';

    return $html;
}

/*******************************************************
 * FUNCTION: RENDER TEAM SELECT GROUPED BY CENTER HTML *
 *******************************************************/
function render_team_select_grouped_html($selected_team, $field_name, $field_id, $custom_attrs = ''): string
{
    global $escaper;

    $selected_team = $selected_team === '' || $selected_team === null ? '' : (int) $selected_team;

    $db = db_open();
    $stmt = $db->prepare("
        SELECT t.value, t.name, t.center_id, c.name as center_name, c.prefix as center_prefix
        FROM team t
        LEFT JOIN centers c ON t.center_id = c.id
        ORDER BY c.name, t.name
    ");
    $stmt->execute();
    $teams = $stmt->fetchAll(PDO::FETCH_ASSOC);
    db_close($db);

    $teams_by_center = group_teams_by_center_rows($teams);

    $selected_attr = $selected_team !== ''
        ? " data-selected-team='" . (int) $selected_team . "'"
        : '';
    $html = "<select id='" . $escaper->escapeHtml($field_id) . "' name='" . $escaper->escapeHtml($field_name) . "' class='form-select'{$selected_attr} {$custom_attrs}>";
    $html .= "<option value=''>-- Select Team --</option>";

    foreach ($teams_by_center as $center_data) {
        $center_label = $center_data['prefix'] ? "[{$center_data['prefix']}] {$center_data['name']}" : $center_data['name'];
        $html .= "<optgroup label='" . $escaper->escapeHtml($center_label) . "'>";
        foreach ($center_data['teams'] as $t) {
            $selected = ($selected_team !== '' && $selected_team === (int) $t['value']) ? 'selected' : '';
            $html .= "<option value='{$t['value']}' {$selected}>" . $escaper->escapeHtml($t['name']) . "</option>";
        }
        $html .= '</optgroup>';
    }

    $html .= '</select>';

    return $html;
}

/*******************************************************
 * FUNCTION: DISPLAY TEAM SELECT GROUPED BY CENTER     *
 *******************************************************/
function display_team_select_grouped_edit($selected_team, $field_name, $field_id, $label, $panel_name = '', $required = false)
{
    global $escaper;


    if ($panel_name == 'top' || $panel_name == 'bottom') {
        $span1 = 'col-2';
        $span2 = 'col-10';
    } else {
        $span1 = 'col-4';
        $span2 = 'col-8';
    }

    $required_mark = $required ? " <span style='color:red;'>*</span>" : '';

    echo "
        <div class='row mb-2'>
            <div class='{$span1} d-flex align-items-center justify-content-end'>
                <label>" . $escaper->escapeHtml($label) . "{$required_mark}: </label>
            </div>
            <div class='{$span2}'>
    ";
    echo render_team_select_grouped_html($selected_team, $field_name, $field_id);
    echo "
            </div>
        </div>
    ";
}

/*********************************************
* FUNCTION: DISPLAY TEAM EDIT GROUPED BY CENTER *
***********************************************/
function display_team_edit_grouped($team, $panel_name="")
{
    global $lang;

    display_team_select_grouped_edit($team, 'team', 'team', $lang['Team'], $panel_name, true);
}

/******************************
* FUNCTION: DISPLAY TEAM EDIT *
*******************************/
function display_team_edit($team, $panel_name="")
{
    display_team_edit_grouped($team, $panel_name);


    global $lang, $escaper;

    if($panel_name=="top" || $panel_name=="bottom") {
        $span1 = "col-2";
        $span2 = "col-10";
    } else {
        $span1 = "col-4";
        $span2 = "col-8";
    }

    // Team is now single value (primary team)
    // Related teams are handled separately via display_related_teams_edit
    $primary_team = $team;
    $related_teams_formatted = "";
}

/*************************************************
* FUNCTION: DISPLAY ADDITIONAL STAKEHOLDERS EDIT *
**************************************************/
function display_additional_stakeholders_edit($additional_stakeholders, $panel_name="")
{

    global $lang, $escaper;


    if($panel_name=="top" || $panel_name=="bottom") {
        $span1 = "col-2";
        $span2 = "col-10";
    } else {
        $span1 = "col-4";
        $span2 = "col-8";
    }

    echo "
        <div class='row mb-2'>
            <div class='{$span1} d-flex align-items-center justify-content-end'>
                <label>" . $escaper->escapeHtml($lang['AdditionalStakeholders']) . ": </label>
            </div>
            <div class='{$span2} multiselect-holder'>
    ";
                create_multiusers_dropdown("additional_stakeholders", $additional_stakeholders, "", false, NULL, "enabled_users_username_name");
    echo "
            </div>
        </div>
    ";
}

/*******************************
* FUNCTION: DISPLAY OWNER EDIT *
********************************/
function display_owner_edit($owner, $panel_name="")
{

    global $lang, $escaper;


    if($panel_name=="top" || $panel_name=="bottom") {
        $span1 = "col-2";
        $span2 = "col-10";
    } else {
        $span1 = "col-4";
        $span2 = "col-8";
    }

    echo "
        <div class='row mb-2'>
            <div class='{$span1} d-flex align-items-center justify-content-end'>
                <label>" . $escaper->escapeHtml($lang['Owner']) . " <span style='color:red;'>*</span>: </label>
            </div>
            <div class='{$span2}'>
    ";
                create_selectize_dropdown("enabled_users", $owner, ['name' => 'owner', 'option_type' => 'enabled_users_username_name']);
    echo "
            </div>
        </div>
    ";
}

/*************************************
* FUNCTION: DISPLAY RISK SOURCE EDIT *
**************************************/
function display_risk_source_edit($source, $panel_name="")
{

    global $lang, $escaper;


    if($panel_name=="top" || $panel_name=="bottom") {
        $span1 = "col-2";
        $span2 = "col-10";
    } else {
        $span1 = "col-4";
        $span2 = "col-8";
    }

    echo "
        <div class='row mb-2'> 
            <div class='{$span1} d-flex align-items-center justify-content-end'>
                <label>" . $escaper->escapeHtml($lang['RiskSource']) . ": </label>
            </div>
            <div class='{$span2}'>
    ";
                 create_dropdown("source", $source);
    echo "
            </div>
        </div>
    ";
}

/***********************************************
* FUNCTION: DISPLAY RISK ASSESSMENT TITLE EDIT *
************************************************/
function display_risk_assessment_title_edit($assessment, $panel_name="")
{

    global $lang, $escaper;


    if($panel_name=="top" || $panel_name=="bottom") {
        $span1 = "col-2";
        $span2 = "col-10";
    } else {
        $span1 = "col-4";
        $span2 = "col-8";
    }

    echo "
        <div class='row mb-2'>
            <div class='{$span1} d-flex align-items-center justify-content-end'>
                <label id='RiskAssessmentTitle'>" . $escaper->escapeHtml($lang['RiskAssessment']) . " <span style='color:red;'>*</span>: </label>
            </div>
            <div class='{$span2}'>
                <textarea class='form-control' name='assessment' cols='50' rows='5' id='assessment'>" . $escaper->escapeHtml($assessment) . "</textarea>
            </div>
        </div>
    ";
}

/******************************************
* FUNCTION: DISPLAY ADDITIONAL NOTES EDIT *
*******************************************/
function display_additional_notes_edit($notes, $panel_name="")
{

    global $lang, $escaper;


    if($panel_name=="top" || $panel_name=="bottom") {
        $span1 = "col-2";
        $span2 = "col-10";
    } else {
        $span1 = "col-4";
        $span2 = "col-8";
    }

    echo "
        <div class='row mb-2'>
            <div class='{$span1} d-flex align-items-center justify-content-end'>
                <label id='NotesTitle'>" . $escaper->escapeHtml($lang['AdditionalNotes']) . ": </label>
            </div>
            <div class='{$span2}'>
                <textarea name='notes' class='form-control' cols='50' rows='3' id='notes'>" . $escaper->escapeHtml($notes) . "</textarea>
            </div>
        </div>
    ";
}

/****************************************
* FUNCTION: DISPLAY JIRA ISSUE KEY EDIT *
*****************************************/
function display_jira_issue_key_edit($jira_issue_key, $panel_name="") {

    // We're not displaying anything if the extra isn't turned on
    if (!jira_extra()) {
        return;
    }
    
    global $lang, $escaper;


    if($panel_name=="top" || $panel_name=="bottom") {
        $span1 = "col-2";
        $span2 = "col-10";
    } else {
        $span1 = "col-4";
        $span2 = "col-8";
    }

    echo "
        <div class='row mb-2'>
            <div class='{$span1} d-flex align-items-center justify-content-end'>
                <label>" . $escaper->escapeHtml($lang['JiraIssueKey']) . ": </label>
            </div>
            <div class='{$span2}'>
                <input type='text' class='form-control' name='jira_issue_key' id='jira_issue_key' size='20' value='" . $escaper->escapeHtml($jira_issue_key) . "' />
            </div>
        </div>
    ";
}

/**************************************************
* FUNCTION: DISPLAY SUPPORTING DOCUMENTATION EDIT *
***************************************************/
function display_supporting_documentation_edit($risk_id, $view_type, $panel_name="")
{

    global $lang, $escaper;

    if($panel_name=="top" || $panel_name=="bottom") {
        $span1 = "col-2";
        $span2 = "col-10";
    } else {
        $span1 = "col-4";
        $span2 = "col-8";
    }

    echo "
        <div class='row mb-2'>
            <div class='{$span1} d-flex align-items-center justify-content-end'>
                <label>" . $escaper->escapeHtml($lang['SupportingDocumentation']) . ": </label>
            </div>
            <div class='{$span2}'>
    ";
                supporting_documentation($risk_id, "edit", $view_type);
    echo "
            </div>
        </div>
    ";
}

/**************************************
* FUNCTION: DISPLAY RISK MAPPING EDIT *
***************************************/
function display_risk_mapping_edit($risk_catalog_mapping=[], $panel_name="") {

    global $lang, $escaper;

    if ($risk_catalog_mapping) {
        if (!is_array($risk_catalog_mapping)) {
            $risk_catalog_mapping = explode(",", $risk_catalog_mapping);
        }
    } else {
        $risk_catalog_mapping = [];
    }

    
    if($panel_name=="top" || $panel_name=="bottom") {
        $span1 = "col-2";
        $span2 = "col-10";
    } else {
        $span1 = "col-4";
        $span2 = "col-8";
    }

    echo "
        <div class='row mb-2'>
            <div class='{$span1} d-flex align-items-center justify-content-end'>
                <label>" . $escaper->escapeHtml($lang['RiskMapping']) . ": </label>
            </div>
            <div class='{$span2}'>
    ";
                create_selectize_dropdown('risk_catalog', $risk_catalog_mapping);
    echo "
            </div>
        </div>
    ";
}

/**************************************
* FUNCTION: DISPLAY THREAT MAPPING EDIT *
***************************************/
function display_threat_mapping_edit($threat_catalog_mapping=[], $panel_name="") {

    global $lang, $escaper;

    if ($threat_catalog_mapping) {
        if (!is_array($threat_catalog_mapping)) {
            $threat_catalog_mapping = explode(",", $threat_catalog_mapping);
        }
    } else {
        $threat_catalog_mapping = [];
    }


    if($panel_name=="top" || $panel_name=="bottom") {
        $span1 = "col-2";
        $span2 = "col-10";
    } else {
        $span1 = "col-4";
        $span2 = "col-8";
    }

    echo "
        <div class='row mb-2'>
            <div class='{$span1} d-flex align-items-center justify-content-end'>
                <label>" . $escaper->escapeHtml($lang['ThreatMapping']) . ": </label>
            </div>
            <div class='{$span2}'>
    ";
                create_selectize_dropdown('threat_catalog', $threat_catalog_mapping);
    echo "
            </div>
        </div>
    ";
}

/*********************************************************
* FUNCTION: DISPLAY MAIN FIELDS BY PANEL IN DETAILS EDIT *
**********************************************************/
function display_main_detail_fields_by_panel_edit($panel_name, $fields, $risk_id, $submission_date,$submitted_by, $subject, $reference_id, $regulation, $control_number, $location, $source, $category, $team, $additional_stakeholders, $technology, $owner, $assessment, $notes, $scoring_method, $CLASSIC_likelihood, $CLASSIC_impact, $AccessVector, $AccessComplexity, $Authentication, $ConfImpact, $IntegImpact, $AvailImpact, $Exploitability, $RemediationLevel, $ReportConfidence, $CollateralDamagePotential, $TargetDistribution, $ConfidentialityRequirement, $IntegrityRequirement, $AvailabilityRequirement, $DREADDamagePotential, $DREADReproducibility, $DREADExploitability, $DREADAffectedUsers, $DREADDiscoverability, $OWASPSkillLevel, $OWASPMotive, $OWASPOpportunity, $OWASPSize, $OWASPEaseOfDiscovery, $OWASPEaseOfExploit, $OWASPAwareness, $OWASPIntrusionDetection, $OWASPLossOfConfidentiality, $OWASPLossOfIntegrity, $OWASPLossOfAvailability, $OWASPLossOfAccountability, $OWASPFinancialDamage, $OWASPReputationDamage, $OWASPNonCompliance, $OWASPPrivacyViolation, $custom, $ContributingLikelihood, $ContributingImpacts, $tags, $jira_issue_key, $risk_catalog_mapping = [], $threat_catalog_mapping = [])
{
    foreach($fields as $field) {
        // Check if this field is main field and details in left panel
        if($field['panel_name'] == $panel_name && $field['tab_index'] == 1) {
            if($field['is_basic'] == 1) {
                if($field['active'] == 0) {
                    echo "<div style='display: none'>";
                    echo $field['name'];
                }
                
                switch($field['name']) {
                    case 'SubmissionDate':
                        display_submission_date_edit($submission_date, $panel_name);
                        break;
            
                    case 'Category':
                        display_category_edit($category, $panel_name);
                        break;
                    
                    case 'SiteLocation':
                        display_location_edit($location, $panel_name);
                        break;

                    case 'ExternalReferenceId':
                        display_external_reference_id_edit($reference_id, $panel_name);
                        break;
                    
                    case 'RiskCode':
                        display_risk_code_edit($risk_code, $panel_name);
                        break;
                    
                    case 'ControlRegulation':
                        display_control_regulation_edit($regulation, $panel_name);
                        break;
                        
                    case 'ControlNumber':
                        display_control_number_edit($control_number);
                        break;
                        
                    case 'AffectedAssets':
                        display_affected_assets_edit($risk_id, $panel_name);
                        break;
                    
                    case 'Technology':
                        display_technology_edit($technology, $panel_name);
                        break;
                        
                    case 'Team':
                        display_team_edit($team, $panel_name);
                        break;
                        
                    case 'AdditionalStakeholders':
                        display_additional_stakeholders_edit($additional_stakeholders, $panel_name);
                        break;
                    
                    case 'Owner':
                        display_owner_edit($owner, $panel_name);
                        break;
                        
                    case 'RiskSource':
                        display_risk_source_edit($source, $panel_name);
                        break;
                
                    case 'RiskScoringMethod':
                        risk_score_method_html($panel_name, $scoring_method, $CLASSIC_likelihood, $CLASSIC_impact, $AccessVector, $AccessComplexity, $Authentication, $ConfImpact, $IntegImpact, $AvailImpact, $Exploitability, $RemediationLevel, $ReportConfidence, $CollateralDamagePotential, $TargetDistribution, $ConfidentialityRequirement, $IntegrityRequirement, $AvailabilityRequirement, $DREADDamagePotential, $DREADReproducibility, $DREADExploitability, $DREADAffectedUsers, $DREADDiscoverability, $OWASPSkillLevel, $OWASPMotive, $OWASPOpportunity, $OWASPSize, $OWASPEaseOfDiscovery, $OWASPEaseOfExploit, $OWASPAwareness, $OWASPIntrusionDetection, $OWASPLossOfConfidentiality, $OWASPLossOfIntegrity, $OWASPLossOfAvailability, $OWASPLossOfAccountability, $OWASPFinancialDamage, $OWASPReputationDamage, $OWASPNonCompliance, $OWASPPrivacyViolation, $custom, $ContributingLikelihood, $ContributingImpacts);
                        break;

                    case 'RiskAssessment':
                        display_risk_assessment_title_edit($assessment, $panel_name);
                        break;
                        
                    case 'AdditionalNotes':
                        display_additional_notes_edit($notes, $panel_name);
                        break;

                    case 'JiraIssueKey':
                        display_jira_issue_key_edit($jira_issue_key, $panel_name);
                        break;

                    case 'SupportingDocumentation':
                        display_supporting_documentation_edit($risk_id, 1, $panel_name);  
                        break;

                    case 'Tags':
                        display_risk_tags_edit($tags, $panel_name);
                        break;

                    case 'RiskMapping':
                        display_risk_mapping_edit($risk_catalog_mapping, $panel_name);
                        break;

                    case 'ThreatMapping':
                        display_threat_mapping_edit($threat_catalog_mapping, $panel_name);
                        break;
                }

                if($field['active'] == 0) {
                    echo "</div>";
                }
            } else {
                // If customization extra is enabled
                if(customization_extra()) {
                    // Include the extra
                    require_once(realpath(__DIR__ . '/../extras/customization/index.php'));

                    $custom_values = getCustomFieldValuesByRiskId($risk_id);
                    display_custom_field_edit($field, $custom_values, "div", false, $panel_name);
                }
            }
        }
    }
}

/****************************************************
* FUNCTION: DISPLAY MITIGATION SUBMISSION DATE VIEW *
*****************************************************/
function display_mitigation_submission_date_view($mitigation_date, $panel_name = "")
{

    global $lang, $escaper;

    if($panel_name=="top" || $panel_name=="bottom") {
        $span1 = "col-2";
        $span2 = "col-10";
    } else {
        $span1 = "col-4";
        $span2 = "col-8";
    }
    
    echo "
        <div class='row mb-2'>
            <div class='{$span1} d-flex align-items-center justify-content-end'>
                <label>" . $escaper->escapeHtml($lang['MitigationDate']) . ": </label>
            </div>
            <div class='{$span2}'>" . 
                $escaper->escapeHtml($mitigation_date) . "
            </div>
        </div>
    ";
}

/**************************************************
* FUNCTION: DISPLAY MITIGATION PLANNING DATE VIEW *
***************************************************/
function display_mitigation_planning_date_view($planning_date, $panel_name = "")
{

    global $lang, $escaper;

    if($panel_name=="top" || $panel_name=="bottom") {
        $span1 = "col-2";
        $span2 = "col-10";
    } else {
        $span1 = "col-4";
        $span2 = "col-8";
    }

    echo "
        <div class='row mb-2'>
            <div class='{$span1} d-flex align-items-center justify-content-end'>
                <label>" . $escaper->escapeHtml($lang['MitigationPlanning']) . ": </label>
            </div>
            <div class='{$span2}'>" . 
                $escaper->escapeHtml($planning_date) . "
            </div>
        </div>
    ";
}

/******************************************************
* FUNCTION: DISPLAY MITIGATION PLANNING STRATAGE VIEW *
*******************************************************/
function display_mitigation_planning_strategy_view($planning_strategy, $panel_name = "")
{

    global $lang, $escaper;

    if($panel_name=="top" || $panel_name=="bottom") {
        $span1 = "col-2";
        $span2 = "col-10";
    } else {
        $span1 = "col-4";
        $span2 = "col-8";
    }

    echo "
        <div class='row mb-2'>
            <div class='{$span1} d-flex align-items-center justify-content-end'>
                <label>" . $escaper->escapeHtml($lang['PlanningStrategy'])  .": </label>
            </div>
            <div class='{$span2}'>" . 
                $escaper->escapeHtml(get_name_by_value("planning_strategy", $planning_strategy)) . "
            </div>
        </div>
    ";
}

/**
 * Whether Mitigation Effort is enabled on the mitigation tab (customization).
 */
function mitigation_effort_field_is_active(array $fields): bool
{
    foreach ($fields as $field) {
        if (($field['name'] ?? '') === 'MitigationEffort' && (int) ($field['tab_index'] ?? 0) === 2) {
            return (int) ($field['active'] ?? 1) !== 0;
        }
    }

    return true;
}

/**
 * Mitigation Effort at the top of the mitigation tab (view).
 */
function display_mitigation_effort_top_view($mitigation_effort, array $fields = []): void
{
    if ($fields !== [] && !mitigation_effort_field_is_active($fields)) {
        return;
    }

    echo "<div class='mitigation-effort-top mb-3'>";
    display_mitigation_effort_view($mitigation_effort, 'mitigation-top');
    echo "</div>";
}

/*******************************************
* FUNCTION: DISPLAY MITIGATION EFFORT VIEW *
********************************************/
function display_mitigation_effort_view($mitigation_effort, $panel_name = "")
{

    global $lang, $escaper;

    if ($panel_name === 'mitigation-top') {
        echo "
        <div class='row mb-0 mitigation-effort-top-row'>
            <div class='col-12 d-flex flex-wrap align-items-center gap-2 text-start'>
                <label class='mb-0 text-start'>" . $escaper->escapeHtml($lang['MitigationEffort']) . ": </label>
                <span>" . $escaper->escapeHtml(get_name_by_value('mitigation_effort', $mitigation_effort)) . "</span>
            </div>
        </div>
        ";
        return;
    }

    if($panel_name=="top" || $panel_name=="bottom") {
        $span1 = "col-2";
        $span2 = "col-10";
    } else {
        $span1 = "col-4";
        $span2 = "col-8";
    }

    echo "
        <div class='row mb-2'>
            <div class='{$span1} d-flex align-items-center justify-content-end'>
                <label>" . $escaper->escapeHtml($lang['MitigationEffort']) . ": </label>
            </div>
            <div class='{$span2}'>" . 
                $escaper->escapeHtml(get_name_by_value("mitigation_effort", $mitigation_effort)) . "
            </div>
        </div>
    ";
}

/*****************************************
* FUNCTION: DISPLAY MITIGATION COST VIEW *
******************************************/
function display_mitigation_cost_view($mitigation_cost, $panel_name = "")
{

    global $lang, $escaper;

    if($panel_name=="top" || $panel_name=="bottom") {
        $span1 = "col-2";
        $span2 = "col-10";
    } else {
        $span1 = "col-4";
        $span2 = "col-8";
    }

    echo "
        <div class='row mb-2'>
            <div class='{$span1} d-flex align-items-center justify-content-end'>
                <label>" . $escaper->escapeHtml($lang['MitigationCost']) . ": </label>
            </div>
            <div class='{$span2}'>" . 
                $escaper->escapeHtml(get_asset_value_by_id($mitigation_cost)) . "
            </div>
        </div>
    ";
}

/******************************************
* FUNCTION: DISPLAY MITIGATION OWNER VIEW *
*******************************************/
function display_mitigation_owner_view($mitigation_owner, $panel_name = "")
{

    global $lang, $escaper;

    if($panel_name=="top" || $panel_name=="bottom") {
        $span1 = "col-2";
        $span2 = "col-10";
    } else {
        $span1 = "col-4";
        $span2 = "col-8";
    }

    echo "
        <div class='row mb-2'>
            <div class='{$span1} d-flex align-items-center justify-content-end'>
                <label>" . $escaper->escapeHtml($lang['CurrentMitigationOwner']) . ": </label>
            </div>
            <div class='{$span2}'>" . 
                $escaper->escapeHtml(get_name_by_value("user", $mitigation_owner)) . "
            </div>
        </div>
    ";
}

/*****************************************
* FUNCTION: DISPLAY MITIGATION TEAM VIEW *
******************************************/
function display_mitigation_team_view($mitigation_team, $panel_name = "")
{

    global $lang, $escaper;

    if($panel_name=="top" || $panel_name=="bottom") {
        $span1 = "col-2";
        $span2 = "col-10";
    } else {
        $span1 = "col-4";
        $span2 = "col-8";
    }

    echo "
        <div class='row mb-2'>
            <div class='{$span1} d-flex align-items-center justify-content-end'>
                <label>" . $escaper->escapeHtml($lang['CurrentMitigationTeam']) . ": </label>
            </div>
            <div class='{$span2}'>" . 
                $escaper->escapeHtml(get_names_by_multi_values("team", $mitigation_team)) . "
            </div>
        </div>
    ";
}

/**
 * Whether a mitigation tab field is active (customization).
 */
function mitigation_tab_field_is_active(array $fields, string $name): bool
{
    if ($fields === []) {
        return true;
    }

    foreach ($fields as $field) {
        if (($field['name'] ?? '') === $name && (int) ($field['tab_index'] ?? 0) === 2) {
            return (int) ($field['active'] ?? 1) !== 0;
        }
    }

    return false;
}

/**
 * Mitigation Owner + Team + Submission Date on one row (view).
 */
function display_mitigation_owner_team_date_view(
    $mitigation_owner,
    $mitigation_team,
    $mitigation_date,
    array $fields = [],
    ?bool $show_owner = null,
    ?bool $show_team = null,
    ?bool $show_date = null
): void {
    global $lang, $escaper;

    $show_owner = $show_owner ?? mitigation_tab_field_is_active($fields, 'MitigationOwner');
    $show_team = $show_team ?? mitigation_tab_field_is_active($fields, 'MitigationTeam');
    $show_date = $show_date ?? mitigation_tab_field_is_active($fields, 'MitigationDate');
    if (!$show_owner && !$show_team && !$show_date) {
        return;
    }

    display_current_mitigation_owner_team_view(
        $mitigation_owner,
        $mitigation_team,
        $mitigation_date,
        (bool) $show_owner,
        (bool) $show_team,
        (bool) $show_date
    );
}

/**
 * Mitigation Owner + Team + Submission Date on one row at top of mitigation tab (view).
 */
function display_mitigation_owner_team_date_top_view(
    $mitigation_owner,
    $mitigation_team,
    $mitigation_date,
    array $fields = []
): void {
    if (!mitigation_tab_field_is_active($fields, 'MitigationOwner')
        && !mitigation_tab_field_is_active($fields, 'MitigationTeam')
        && !mitigation_tab_field_is_active($fields, 'MitigationDate')) {
        return;
    }

    echo "<div class='mitigation-owner-team-date-top mb-3'>";
    display_mitigation_owner_team_date_view($mitigation_owner, $mitigation_team, $mitigation_date, $fields);
    echo '</div>';
}

/**
 * Mitigation Owner + Team + Submission Date on one row (edit).
 */
function display_mitigation_owner_team_date_edit(
    $mitigation_owner,
    $mitigation_team,
    $mitigation_date,
    array $fields = [],
    ?bool $show_owner = null,
    ?bool $show_team = null,
    ?bool $show_date = null
): void {
    global $lang, $escaper;

    $show_owner = $show_owner ?? mitigation_tab_field_is_active($fields, 'MitigationOwner');
    $show_team = $show_team ?? mitigation_tab_field_is_active($fields, 'MitigationTeam');
    $show_date = $show_date ?? mitigation_tab_field_is_active($fields, 'MitigationDate');
    if (!$show_owner && !$show_team && !$show_date) {
        return;
    }

    display_current_mitigation_owner_team_edit(
        $mitigation_owner,
        $mitigation_team,
        $mitigation_date,
        (bool) $show_owner,
        (bool) $show_team,
        (bool) $show_date
    );
}

/**
 * Mitigation Owner + Team + Submission Date on one row at top of mitigation tab (edit).
 */
function display_mitigation_owner_team_date_top_edit(
    $mitigation_owner,
    $mitigation_team,
    $mitigation_date,
    array $fields = []
): void {
    if (!mitigation_tab_field_is_active($fields, 'MitigationOwner')
        && !mitigation_tab_field_is_active($fields, 'MitigationTeam')
        && !mitigation_tab_field_is_active($fields, 'MitigationDate')) {
        return;
    }

    echo "<div class='mitigation-owner-team-date-top mb-3'>";
    display_mitigation_owner_team_date_edit($mitigation_owner, $mitigation_team, $mitigation_date, $fields);
    echo '</div>';
}

/********************************************
* FUNCTION: DISPLAY MITIGATION PERCENT VIEW *
*********************************************/
function display_mitigation_percent_view($mitigation_percent, $panel_name = "")
{

    global $lang, $escaper;

    if ($panel_name === 'mitigation-meta') {
        echo "
        <div class='d-flex align-items-center mitigation-lia-row'>
            <label class='mb-0 mitigation-lia-label'>" . $escaper->escapeHtml($lang['MitigationPercent']) . ": </label>
            <div class='mitigation-lia-field'>" . $escaper->escapeHtml($mitigation_percent) . "</div>
        </div>
        ";
        return;
    }

    if($panel_name=="top" || $panel_name=="bottom") {
        $span1 = "col-2";
        $span2 = "col-10";
    } else {
        $span1 = "col-4";
        $span2 = "col-8";
    }

    echo "
        <div class='row mb-2'>
            <div class='{$span1} d-flex align-items-center justify-content-end'>
                <label>" . $escaper->escapeHtml($lang['MitigationPercent']) . ": </label>
            </div>
            <div class='{$span2}'>" . 
                $escaper->escapeHtml($mitigation_percent) . "
            </div>
        </div>
    ";
}

/****************************************************
* FUNCTION: DISPLAY PLANNED MITIGATION PERCENT VIEW *
*****************************************************/
function display_planned_mitigation_percent_view($planned_mitigation_percent, $panel_name = "")
{

    global $lang, $escaper;

    if($panel_name=="top" || $panel_name=="bottom") {
        $span1 = "col-2";
        $span2 = "col-10";
    } else {
        $span1 = "col-4";
        $span2 = "col-8";
    }

    echo "
        <div class='row mb-2'>
            <div class='{$span1} d-flex align-items-center justify-content-end'>
                <label>" . $escaper->escapeHtml($lang['PlannedMitigationPercent']) . ": </label>
            </div>
            <div class='{$span2}'>" .
                $escaper->escapeHtml($planned_mitigation_percent) . "
            </div>
        </div>
    ";
}

/*******************************************
* FUNCTION: DISPLAY ACCEPT MITIGATION VIEW *
********************************************/
function display_accept_mitigation_view($risk_id, $panel_name = "")
{

    global $lang, $escaper;

    if($panel_name=="top" || $panel_name=="bottom") {
        $span1 = "col-2";
        $span2 = "col-10";
    } else {
        $span1 = "col-4";
        $span2 = "col-8";
    }

    $message = view_accepted_mitigations($risk_id);
    $beside = ($panel_name === 'beside_target_plan');

    if ($beside) {
        $has_accept_perm = !empty($_SESSION['accept_mitigation']);
        $accepted_mitigation = $has_accept_perm ? get_accpeted_mitigation($risk_id) : false;

        echo "
        <div class='target-accept-mitigation-beside'>
            <div class='d-flex align-items-center justify-content-end gap-2 flex-wrap target-accept-mitigation-row'>
                <div class='accept_mitigation_text-wrap flex-grow-1 " . (!$message ? 'hide' : '') . "'>
                    <div class='accept_mitigation_text small text-muted mb-0'>" .
                        $message . "
                    </div>
                </div>
        ";

        if ($has_accept_perm) {
            echo "
                <div class='accept-mitigation-container flex-shrink-0' style='" . ($accepted_mitigation ? 'display:none' : '') . "'>
                    <button type='button' class='btn btn-sm btn-submit accept_mitigation'>"
                    . $escaper->escapeHtml($lang['AcceptMitigation']) . "</button>
                </div>
                <div class='reject-mitigation-container flex-shrink-0' style='" . ($accepted_mitigation ? '' : 'display:none') . "'>
                    <button type='button' class='btn btn-sm btn-primary reject_mitigation'>"
                    . $escaper->escapeHtml($lang['RejectMitigation']) . "</button>
                </div>
            ";
        }

        echo "
            </div>
        </div>
        ";
    } else {
        echo "
        <div class='row mb-2 " . (!$message ? "hide" : "") . "' >
            <div class='col-12 accept_mitigation_text'>" . 
                $message . "
            </div>
        </div>
        ";

        // If user has able to accept mitigation permission
        if(!empty($_SESSION['accept_mitigation']))
        {
            // Get accepted mitigation by login user
            $accepted_mitigation = get_accpeted_mitigation($risk_id);

            echo "
        <div class='row accept-mitigation-container' style='margin-bottom: 12px; " . ($accepted_mitigation ? "display:none" : "") . "'>
            <div class='{$span1} text-end '>
                <button type='button' class='btn btn-submit accept_mitigation'>" . $escaper->escapeHtml($lang['AcceptMitigation']) . "</button>
            </div>
        </div>
        <div class='reject-mitigation-container' style='margin-bottom: 12px; " . ($accepted_mitigation ? "" : "display:none") . "'>
            <div class='row mb-2'>
                <div class='{$span1} text-end '>
                    <button type='button' class='btn btn-primary reject_mitigation'>" . $escaper->escapeHtml($lang['RejectMitigation']) . "</button>
                </div>
            </div>
        </div>
        ";
        }
    }
    
    echo "
        <script>
            if(typeof  called_accept_mitigation == 'undefined')
            {
                // Accept mitigation 
                $('body').on('click', '.accept_mitigation', function(e){
                    e.preventDefault();
                    var tabContainer = $(this).parents('.tab-data');
                    var risk_id = $('span.risk-id', tabContainer).text();
                    var self = $(this);
                    self.prop('disabled', true);
                    self.html($('#_lang_accepting').val());
                    
                    $.ajax({
                        type: 'POST',
                        data: {
                            accept: 1
                        },
                        url: BASE_URL + '/api/management/risk/accept_mitigation?id=' + risk_id,
                        success: function(data){
                            $('.accept-mitigation-container', tabContainer).hide();
                            $('.reject-mitigation-container', tabContainer).show();
                            if(data.data.accept_mitigation_text){
                                $('.accept_mitigation_text', tabContainer).parent().removeClass('hide').show();
                                $('.accept_mitigation_text', tabContainer).html(data.data.accept_mitigation_text);
                            }
                            else{
                                $('.accept_mitigation_text', tabContainer).parent().hide();
                            }

                            self.prop('disabled', false);
                            self.html($('#_lang_accept_mitigation').val());
                        },
                        error: function(xhr,status,error){
                            if(!retryCSRF(xhr, this))
                            {
                                if(xhr.responseJSON && xhr.responseJSON.status_message){
                                    showAlertsFromArray(xhr.responseJSON.status_message);
                                }
                                self.prop('disabled', false);
                                self.html($('#_lang_accept_mitigation').val());
                            }
                        }
                    })
                })
                
                // Reject mitigation 
                $('body').on('click', '.reject_mitigation', function(e){
                    e.preventDefault();
                    var tabContainer = $(this).parents('.tab-data');
                    var risk_id = $('.risk-id', tabContainer).html();
                    var self = $(this);
                    self.prop('disabled', true);
                    self.html($('#_lang_rejecting').val());
                    
                    $.ajax({
                        type: 'POST',
                        data: {
                            accept: 0
                        },
                        url: BASE_URL + '/api/management/risk/accept_mitigation?id=' + risk_id,
                        success: function(data){
                            $('.accept-mitigation-container', tabContainer).show();
                            $('.reject-mitigation-container', tabContainer).hide();
                            if(data.data.accept_mitigation_text){
                                $('.accept_mitigation_text', tabContainer).parent().removeClass('hide').show();
                                $('.accept_mitigation_text', tabContainer).html(data.data.accept_mitigation_text);
                            }
                            else{
                                $('.accept_mitigation_text', tabContainer).parent().hide();
                            }
                            self.prop('disabled', false);
                            self.html($('#_lang_reject_mitigation').val());
                        },
                        error: function(xhr,status,error){
                            if(!retryCSRF(xhr, this))
                            {
                                if(xhr.responseJSON && xhr.responseJSON.status_message){
                                    showAlertsFromArray(xhr.responseJSON.status_message);
                                }
                                self.prop('disabled', false);
                                self.html($('#_lang_reject_mitigation').val());
                            }
                        }
                    })
                })            
            }
            called_accept_mitigation = true;
        </script>
    ";
}

/*******************************************************
* FUNCTION: FORMAT MITIGATION TEXT FOR READ-ONLY VIEW *
********************************************************/
function format_mitigation_display_text($value)
{
    global $escaper;

    $value = trim((string) $value);

    return ($value === '') ? $escaper->escapeHtml('N/A') : $escaper->purifyHtml($value);
}

/******************************************
* FUNCTION: DISPLAY CURRENT SOLUTION VIEW *
*******************************************/
function display_current_solution_view($current_solution, $panel_name = "")
{

    global $lang, $escaper;

    $display_value = format_mitigation_display_text($current_solution);

    if ($panel_name === 'mitigation-meta') {
        $span1 = 'col-12';
        $span2 = 'col-12';
        $label_justify = 'justify-content-start';
    } elseif($panel_name=="top" || $panel_name=="bottom") {
        $span1 = "col-2";
        $span2 = "col-10";
        $label_justify = 'justify-content-end';
    } else {
        $span1 = "col-4";
        $span2 = "col-8";
        $label_justify = 'justify-content-end';
    }

    echo "
        <div class='row mb-2 align-items-center'>
            <div class='{$span1} d-flex align-items-center {$label_justify}' id='CurrentSolutionTitle'>
                <label class='mb-0'>" . $escaper->escapeHtml($lang['CurrentSolution']) . ": </label>
            </div>
            <div class='{$span2}'>" .
                ($panel_name === 'mitigation-meta'
                    ? "<div class='mitigation-current-solution-display mitigation-current-solution-display-view bg-light border-0 rounded py-2 px-3'>" . $display_value . "</div>"
                    : $display_value) . "
            </div>
        </div>
    ";
}

/***********************************************
* FUNCTION: DISPLAY SECURITY REQUIREMENTS VIEW *
************************************************/
function display_security_requirements_view($security_requirements, $panel_name = "")
{

    global $lang, $escaper;

    $display_value = format_mitigation_display_text($security_requirements);

    if($panel_name=="top" || $panel_name=="bottom") {
        $span1 = "col-2";
        $span2 = "col-10";
    } else {
        $span1 = "col-4";
        $span2 = "col-8";
    }

    echo "
        <div class='row mb-2 align-items-center'>
            <div class='{$span1} d-flex align-items-center justify-content-end' >
                <label>" . $escaper->escapeHtml($lang['SecurityRequirements']) . ": </label>
            </div>
            <div class='{$span2}'>" . 
                $display_value . "
            </div>
        </div>
    ";
}

/**************************************************
* FUNCTION: DISPLAY SECURITY RECOMMENDATIONS VIEW *
***************************************************/
function display_security_recommendations_view($security_recommendations, $panel_name = "")
{

    global $lang, $escaper;

    $display_value = format_mitigation_display_text($security_recommendations);

    if($panel_name=="top" || $panel_name=="bottom") {
        $span1 = "col-2";
        $span2 = "col-10";
    } else {
        $span1 = "col-4";
        $span2 = "col-8";
    }

    echo "
        <div class='row mb-2 align-items-center'>
            <div class='{$span1} d-flex align-items-center justify-content-end' >
                <label>" . $escaper->escapeHtml($lang['SecurityRecommendations']) . ": </label>
            </div>
            <div class='{$span2}'>" . 
                $display_value . "
            </div>
        </div>
    ";
}


/************************************************************
* FUNCTION: DISPLAY MAIN FIELDS BY PANEL IN MITIGATION VIEW *
*************************************************************/
function display_main_mitigation_fields_by_panel_view($panel_name, $fields, $risk_id, $mitigation_date, $planning_strategy, $mitigation_effort, $mitigation_cost, $mitigation_owner, $mitigation_team, $current_solution, $security_requirements, $security_recommendations, $planning_date, $mitigation_percent, $planned_mitigation_percent, $mitigation_controls, $mitigation_id)
{

    foreach($fields as $field) {
        // Check if this field is main field and details in left panel
        if($field['panel_name'] == $panel_name && $field['tab_index'] == 2) {
            // If main field
            if($field['is_basic'] == 1) {

                if($field['active'] == 0) {
                    echo "<div style='display: none'>";
                    echo $field['name'];
                }
                
                switch($field['name']) {
                    case 'MitigationDate':
                        display_mitigation_submission_date_view($mitigation_date, $panel_name);
                        break;
                    
                    case 'MitigationPlanning':
                        display_mitigation_planning_date_view($planning_date, $panel_name);    
                        break;
                        
                    case 'PlanningStrategy':
                        display_mitigation_planning_strategy_view($planning_strategy, $panel_name);
                        break;
                        
                    case 'MitigationEffort':
                        display_mitigation_effort_view($mitigation_effort, $panel_name);
                        break;
                        
                    case 'MitigationCost':
                        display_mitigation_cost_view($mitigation_cost, $panel_name);
                        break;
                        
                    case 'MitigationOwner':
                        display_mitigation_owner_view($mitigation_owner, $panel_name);
                        break;
                        
                    case 'MitigationTeam':
                        display_mitigation_team_view($mitigation_team, $panel_name);
                        break;
                        
                    case 'MitigationPercent':
                        display_mitigation_percent_view($mitigation_percent, $panel_name);
                        break;

                    case 'PlannedMitigationPercent':
                        display_planned_mitigation_percent_view($planned_mitigation_percent, $panel_name);
                        break;
                        
                    case 'AcceptMitigation':
                        display_accept_mitigation_view($risk_id, $panel_name);
                        break;
                        
                    case 'CurrentSolution':
                        display_current_solution_view($current_solution, $panel_name);
                        break;
                        
                    case 'SecurityRequirements':
                        display_security_requirements_view($security_requirements, $panel_name);
                        break;
                        
                    case 'SecurityRecommendations':
                        display_security_recommendations_view($security_recommendations, $panel_name);
                        break;
                        
                    case 'MitigationSupportingDocumentation':
                        display_supporting_documentation_view($risk_id, 2, $panel_name);
                        break;

                    case 'MitigationControlsList':
                        print_mitigation_controls_table($mitigation_controls, $mitigation_id, "view");
                        break;
                }

                if($field['active'] == 0) {
                    echo "</div>";
                }
            
            // If custom field
            } else {
                // If customization extra is enabled
                if(customization_extra()) {
                    // Include the extra
                    require_once(realpath(__DIR__ . '/../extras/customization/index.php'));

                    $custom_values = getCustomFieldValuesByRiskId($risk_id);
                    display_custom_field_risk_view($field, $custom_values, 0, $panel_name);
                }
            }
        }
    }
}

/***************************************
* FUNCTION: DISPLAY CUSTOM FIELD PRINT *
****************************************/
function display_custom_field_print($field, $custom_values, $review_id=0) {

    global $lang, $escaper;

    $value = "";
    
    // Get value of custom filed
    foreach($custom_values as $custom_value) {

        if($custom_value['field_id'] == $field['id'] && $custom_value['review_id'] == $review_id) {
            $value = $custom_value['value'];
            break;
        }
    }
    
    echo "
        <div class='d-flex align-items-center mb-2'>
            <label class='mb-0' style='width: 200px; min-width: 200px;'>" . $escaper->escapeHtml($field['name']) . ":</label>
            <p class='mb-0'>" . get_custom_field_name_by_value($field['id'], $field['type'], $field['encryption'], $value) . "</p>
        </div>
    ";
}

/****************************************************
* FUNCTION: DISPLAY MITIGATION SUBMISSION DATE EDIT *
*****************************************************/
function display_mitigation_submission_date_edit($mitigation_date, $panel_name="")
{
    global $lang, $escaper;

    if($panel_name=="top" || $panel_name=="bottom") {
        $span1 = "col-2";
        $span2 = "col-10";
    } else {
        $span1 = "col-4";
        $span2 = "col-8";
    }

    echo "
        <div class='row mb-2'>
            <div class='{$span1} d-flex align-items-center justify-content-end'>
                <label>" . $escaper->escapeHtml($lang['MitigationDate']) . ": </label>
            </div>
            <div class='{$span2}'>
                <input class='form-control' title='" . htmlspecialchars($lang['MitigationDate'] ?? '', ENT_QUOTES, 'UTF-8') . "' type='text' name='mitigation_date' id='mitigation_date' size='50' value='" . $escaper->escapeHtml($mitigation_date) . "' title='" . htmlspecialchars($mitigation_date, ENT_QUOTES, 'UTF-8') . "' disabled='disabled' />
            </div>
        </div>
    ";
}

/**************************************************
* FUNCTION: DISPLAY MITIGATION PLANNING DATE EDIT *
***************************************************/
function display_mitigation_planning_date_edit($planning_date, $panel_name = "")
{
    global $lang, $escaper;

    if($panel_name=="top" || $panel_name=="bottom") {
        $span1 = "col-2";
        $span2 = "col-10";
    } else {
        $span1 = "col-4";
        $span2 = "col-8";
    }
    
    // if planning_date is empty, current date is shown
    if (!$planning_date) {
        $planning_date = format_date(date('Y-m-d'));
    }

    echo "
        <div class='row mb-2'>
            <div class='{$span1} d-flex align-items-center justify-content-end'>
                <label>" . $escaper->escapeHtml($lang['MitigationPlanning']) . ": </label>
            </div>
            <div class='{$span2}'>
                <input title='" . $escaper->escapeHtml($lang['MitigationPlanning']) . "' type='text' name='planning_date'  size='50' value='" . $escaper->escapeHtml($planning_date) . "' class='datepicker form-control' />
            </div>
        </div>
    ";
}

/******************************************************
* FUNCTION: DISPLAY MITIGATION PLANNING STRATEGY EDIT *
*******************************************************/
function display_mitigation_planning_strategy_edit($planning_strategy, $panel_name = "")
{
    global $lang, $escaper;

    if($panel_name=="top" || $panel_name=="bottom") {
        $span1 = "col-2";
        $span2 = "col-10";
    } else {
        $span1 = "col-4";
        $span2 = "col-8";
    }

    echo "
        <div class='row mb-2'>
            <div class='{$span1} d-flex align-items-center justify-content-end'>
                <label>" . $escaper->escapeHtml($lang['PlanningStrategy']) . ": </label>
            </div>
            <div class='{$span2}'>" . 
                create_dropdown("planning_strategy", $planning_strategy, NULL, true, false, true, $customHtml="title='" . $escaper->escapeHtml($lang['PlanningStrategy']) . "'") . "
            </div>
        </div>
    ";
}

/**
 * Mitigation Effort at the top of the mitigation tab (edit).
 */
function display_mitigation_effort_top_edit($mitigation_effort, array $fields = []): void
{
    if ($fields !== [] && !mitigation_effort_field_is_active($fields)) {
        return;
    }

    echo "<div class='mitigation-effort-top mb-3'>";
    display_mitigation_effort_edit($mitigation_effort, 'mitigation-top');
    echo "</div>";
}

/*******************************************
* FUNCTION: DISPLAY MITIGATION EFFORT EDIT *
********************************************/
function display_mitigation_effort_edit($mitigation_effort, $panel_name = "")
{
    global $lang, $escaper;

    if ($panel_name === 'mitigation-top') {
        echo "
        <div class='row mb-0 mitigation-effort-top-row'>
            <div class='col-12 d-flex flex-wrap align-items-center gap-2 text-start'>
                <label class='mb-0 text-start'>" . $escaper->escapeHtml($lang['MitigationEffort']) . ":</label>
                <div class='mitigation-effort-top-field'>" .
                create_dropdown('mitigation_effort', $mitigation_effort, null, true, false, true, $customHtml = "title='" . $escaper->escapeHtml($lang['MitigationEffort']) . "'") . "
                </div>
            </div>
        </div>
        ";
        return;
    }

    if($panel_name=="top" || $panel_name=="bottom") {
        $span1 = "col-2";
        $span2 = "col-10";
    } else {
        $span1 = "col-4";
        $span2 = "col-8";
    }

    echo "
        <div class='row mb-2'>
            <div class='{$span1} d-flex align-items-center justify-content-end'>
                <label>" . $escaper->escapeHtml($lang['MitigationEffort']) . ":</label>
            </div>
            <div class='{$span2}'>" . 
                create_dropdown("mitigation_effort", $mitigation_effort, NULL, true, false, true, $customHtml="title='" . $escaper->escapeHtml($lang['MitigationEffort']) . "'") . "
            </div>
        </div>
    ";
}

/*****************************************
* FUNCTION: DISPLAY MITIGATION COST EDIT *
******************************************/
function display_mitigation_cost_edit($mitigation_cost, $panel_name = "")
{
    global $lang, $escaper;

    if($panel_name=="top" || $panel_name=="bottom") {
        $span1 = "col-2";
        $span2 = "col-10";
    } else {
        $span1 = "col-4";
        $span2 = "col-8";
    }

    echo "
        <div class='row mb-2'>
            <div class='{$span1} d-flex align-items-center justify-content-end'>
                <label>" . $escaper->escapeHtml($lang['MitigationCost']) . ":</label>
            </div>
            <div class='{$span2}'>
    ";
                create_asset_valuation_dropdown("mitigation_cost", $mitigation_cost, NULL, "title='" . $escaper->escapeHtml($lang['MitigationCost']) . "'");
    echo "
            </div>
        </div>
    ";
}

/******************************************
* FUNCTION: DISPLAY MITIGATION OWNER EDIT *
*******************************************/
function display_mitigation_owner_edit($mitigation_owner, $panel_name = "")
{
    global $lang, $escaper;

    if($panel_name=="top" || $panel_name=="bottom") {
        $span1 = "col-2";
        $span2 = "col-10";
    } else {
        $span1 = "col-4";
        $span2 = "col-8";
    }

    echo "
        <div class='row mb-2'>
            <div class='{$span1} d-flex align-items-center justify-content-end'>
                <label>" . $escaper->escapeHtml($lang['CurrentMitigationOwner']) . ": </label>
            </div>
            <div class='{$span2}'>" . 
                create_dropdown("enabled_users", $mitigation_owner, "current_mitigation_owner", true, $help = false, $returnHtml=true, $customHtml="title='" . $escaper->escapeHtml($lang['CurrentMitigationOwner']) . "'") . "
            </div>
        </div>
    ";
}

/*****************************************
* FUNCTION: DISPLAY MITIGATION TEAM EDIT *
******************************************/
function display_mitigation_team_edit($mitigation_team, $panel_name = "")
{
    global $lang, $escaper;

    if($panel_name=="top" || $panel_name=="bottom") {
        $span1 = "col-2";
        $span2 = "col-10";
    } else {
        $span1 = "col-4";
        $span2 = "col-8";
    }

    echo "
        <div class='row mb-2'>
            <div class='{$span1} d-flex align-items-center justify-content-end'>
                <label>" . $escaper->escapeHtml($lang['CurrentMitigationTeam']) . ": </label>
            </div>
            <div class='{$span2}'>
    ";
                echo render_team_select_grouped_html(
                    mitigation_team_primary_id($mitigation_team),
                    'current_mitigation_team',
                    'current_mitigation_team',
                    "title='" . $escaper->escapeHtml($lang['CurrentMitigationTeam']) . "'"
                );
    echo "
            </div>
        </div>
    ";
}

/*******************************************************
 * FUNCTION: DISPLAY MITIGATION TEAM EDIT (GROUPED)    *
 * Same center-grouped single select as Details Team   *
 *******************************************************/
function display_mitigation_team_edit_grouped($mitigation_team, $panel_name = '')
{
    global $lang;

    display_team_select_grouped_edit(
        mitigation_team_primary_id($mitigation_team),
        'mitigation_team',
        'mitigation_team',
        $lang['MitigationTeam'],
        $panel_name,
        false
    );
}

/********************************************
* FUNCTION: DISPLAY MITIGATION PERCENT EDIT *
*********************************************/
function display_mitigation_percent_edit($mitigation_percent, $panel_name = "")
{
    global $lang, $escaper;

    if ($panel_name === 'mitigation-meta') {
        echo "
        <div class='d-flex align-items-center mitigation-lia-row'>
            <label class='mb-0 mitigation-lia-label'>" . $escaper->escapeHtml($lang['MitigationPercent']) . ": </label>
            <div class='mitigation-lia-field'>
                <input type='number' min='0' max='100' name='mitigation_percent' title='" . $escaper->escapeHtml($lang['MitigationPercent']) . "' id='mitigation_percent' size='50' value='" . $escaper->escapeHtml($mitigation_percent) . "' class='percent form-control' />
            </div>
        </div>
        ";
        return;
    }

    if($panel_name=="top" || $panel_name=="bottom") {
        $span1 = "col-2";
        $span2 = "col-10";
    } else {
        $span1 = "col-4";
        $span2 = "col-8";
    }

    echo "
        <div class='row mb-2'>
            <div class='{$span1} d-flex align-items-center justify-content-end'>
                <label>" . $escaper->escapeHtml($lang['MitigationPercent']) . ": </label>
            </div>
            <div class='{$span2}'>
                <input type='number' min='0' max='100' name='mitigation_percent' title='" . $escaper->escapeHtml($lang['MitigationPercent']) . "' id='mitigation_percent' size='50' value='" . $escaper->escapeHtml($mitigation_percent) . "' class='percent form-control' />
            </div>
        </div>
    ";
}

/****************************************************
* FUNCTION: DISPLAY PLANNED MITIGATION PERCENT EDIT *
*****************************************************/
function display_planned_mitigation_percent_edit($planned_mitigation_percent, $panel_name = "")
{
    global $lang, $escaper;

    if($panel_name=="top" || $panel_name=="bottom") {
        $span1 = "col-2";
        $span2 = "col-10";
    } else {
        $span1 = "col-4";
        $span2 = "col-8";
    }

    echo "
        <div class='row mb-2'>
            <div class='{$span1} d-flex align-items-center justify-content-end'>
                <label>" . $escaper->escapeHtml($lang['PlannedMitigationPercent']) . ": </label>
            </div>
            <div class='{$span2}'>
                <input type='number' min='0' max='100' name='planned_mitigation_percent' title='" . $escaper->escapeHtml($lang['PlannedMitigationPercent']) . "' id='planned_mitigation_percent' size='50' value='" . $escaper->escapeHtml($planned_mitigation_percent) . "' class='percent form-control' />
            </div>
        </div>
    ";
}

/*********************************************
* FUNCTION: DISPLAY MITIGATION CONTROLS EDIT *
**********************************************/
function display_mitigation_controls_edit($mitigation_controls, $panel_name = "")
{
    
    global $lang, $escaper;

    if ($panel_name === 'mitigation-meta') {
        $span1 = 'mitigation-controls-label';
        $span2 = 'mitigation-controls-field';
        $label_justify = 'justify-content-start';
        $row_extra_class = ' mitigation-controls-inline-row';
    } elseif($panel_name=="top" || $panel_name=="bottom") {
        $span1 = "col-2";
        $span2 = "col-10";
        $label_justify = 'justify-content-end';
        $row_extra_class = '';
    } else {
        $span1 = "col-4";
        $span2 = "col-8";
        $label_justify = 'justify-content-end';
        $row_extra_class = '';
    }
    
    echo "
        <div class='row mb-2{$row_extra_class}'>
            <div class='{$span1} d-flex align-items-center {$label_justify}'>
                <label class='mb-0 text-nowrap'>" . $escaper->escapeHtml($lang['MitigationControls']) . ": </label>
            </div>
            <div class='{$span2}'>
                <div class='ce-mitigation-control-picker-row'>
                    <div class='ce-mitigation-control-picker'>";
                mitigation_controls_dropdown($mitigation_controls, "mitigation_controls[]", true, true);
                echo "</div>";
                require_once realpath(__DIR__ . '/control_quick_create.php');
                control_quick_create_render_inline_actions('current');
    echo "
                </div>
            </div>
         </div>
    ";
}

/*********************************************
* FUNCTION: DISPLAY TARGET CONTROLS EDIT *
**********************************************/
function display_target_controls_edit($target_controls, $panel_name = "", array $exclude_control_ids = [], array $preferred_order_ids = [])
{
    global $lang, $escaper;

    if ($panel_name === 'mitigation-meta') {
        $span1 = 'mitigation-controls-label';
        $span2 = 'mitigation-controls-field';
        $label_justify = 'justify-content-start';
        $row_extra_class = ' mitigation-controls-inline-row';
    } elseif ($panel_name === 'top' || $panel_name === 'bottom') {
        $span1 = 'col-2';
        $span2 = 'col-10';
        $label_justify = 'justify-content-end';
        $row_extra_class = '';
    } else {
        $span1 = 'col-4';
        $span2 = 'col-8';
        $label_justify = 'justify-content-end';
        $row_extra_class = '';
    }

    $label = $lang['AddTargetControl'] ?? 'Add Target Control';

    echo "
        <div class='row mb-2{$row_extra_class}'>
            <div class='{$span1} d-flex align-items-center {$label_justify}'>
                <label class='mb-0 text-nowrap'>" . $escaper->escapeHtml($label) . ": </label>
            </div>
            <div class='{$span2}'>
                <div class='ce-mitigation-control-picker-row'>
                    <div class='ce-mitigation-control-picker'>";
                $empty_msg = $lang['NoAdditionalTargetControlsAvailable']
                    ?? 'No additional controls available. Consider improving existing control effectiveness.';
                mitigation_controls_dropdown(
                    $target_controls,
                    'target_controls[]',
                    false,
                    true,
                    'target_controls',
                    $exclude_control_ids,
                    $empty_msg,
                    $preferred_order_ids
                );
                echo "</div>";
                require_once realpath(__DIR__ . '/control_quick_create.php');
                control_quick_create_render_inline_actions('planned');
    echo "
                </div>
            </div>
         </div>
    ";
}

/******************************************
* FUNCTION: DISPLAY CURRENT SOLUTION EDIT *
*******************************************/
function display_current_solution_edit($current_solution, $panel_name = "")
{
    global $lang, $escaper;

    if ($panel_name === 'mitigation-meta') {
        $span1 = 'col-12';
        $span2 = 'col-12';
        $label_justify = 'justify-content-start';
    } elseif($panel_name=="top" || $panel_name=="bottom") {
        $span1 = "col-2";
        $span2 = "col-10";
        $label_justify = 'justify-content-end';
    } else {
        $span1 = "col-4";
        $span2 = "col-8";
        $label_justify = 'justify-content-end';
    }
    
    echo "
        <div class='row mb-2'>
            <div class='{$span1} d-flex align-items-center {$label_justify}'>
                <label class='mb-1'>" . $escaper->escapeHtml($lang['CurrentSolution']) . ": </label>
            </div>
            <div class='{$span2}'>
                <textarea class='form-control" . ($panel_name === 'mitigation-meta' ? ' mitigation-current-solution-field bg-light border-0' : '') . "' title='" . $escaper->escapeHtml($lang['CurrentSolution']) . "' name='current_solution' cols='50' rows='" . ($panel_name === 'mitigation-meta' ? '3' : '3') . "' id='current_solution' tabindex='1'>" . $escaper->escapeHtml($current_solution) . "</textarea>
            </div>
        </div>
    ";
}

/***********************************************
* FUNCTION: DISPLAY SECURITY REQUIREMENTS EDIT *
************************************************/
function display_security_requirements_edit($security_requirements, $panel_name="")
{
    global $lang, $escaper;

    if($panel_name=="top" || $panel_name=="bottom") {
        $span1 = "col-2";
        $span2 = "col-10";
    } else {
        $span1 = "col-4";
        $span2 = "col-8";
    }

    echo "
        <div class='row mb-2'>
            <div class='{$span1} d-flex align-items-center justify-content-end'>
                <label>" . $escaper->escapeHtml($lang['SecurityRequirements']) . ": </label>
            </div>
            <div class='{$span2}'>
                <textarea class='form-control' title='" . $escaper->escapeHtml($lang['SecurityRequirements']) ."' name='security_requirements' cols='50' rows='3' id='security_requirements' tabindex='1'>" . $escaper->escapeHtml($security_requirements) . "</textarea>
            </div>
        </div>
    ";
}

/**************************************************
* FUNCTION: DISPLAY SECURITY RECOMMENDATIONS EDIT *
***************************************************/
function display_security_recommendations_edit($security_recommendations, $panel_name = "")
{
    global $lang, $escaper;

    if($panel_name=="top" || $panel_name=="bottom") {
        $span1 = "col-2";
        $span2 = "col-10";
    } else {
        $span1 = "col-4";
        $span2 = "col-8";
    }

    echo "
        <div class='row mb-2'>
            <div class='{$span1} d-flex align-items-center justify-content-end'>
                <label>" . $escaper->escapeHtml($lang['SecurityRecommendations']) . ": </label>
            </div>
            <div class='{$span2}'>
                <textarea class='form-control' title='" . $escaper->escapeHtml($lang['SecurityRecommendations']) . "' name='security_recommendations' cols='50' rows='3' id='security_recommendations' tabindex='1'>" . $escaper->escapeHtml($security_recommendations) . "</textarea>
            </div>
        </div>
    ";
}

/************************************************************
* FUNCTION: DISPLAY MAIN FIELDS BY PANEL IN MITIGATION EDIT *
*************************************************************/
function display_main_mitigation_fields_by_panel_edit($panel_name, $fields, $risk_id, $mitigation_date, $planning_strategy, $mitigation_effort, $mitigation_cost, $mitigation_owner, $mitigation_team,  $current_solution, $security_requirements, $security_recommendations, $planning_date, $mitigation_percent, $planned_mitigation_percent, $mitigation_controls, $mitigation_id)
{

    foreach($fields as $field) {
        
        // Check if this field is main field and details in left panel
        if($field['panel_name'] == $panel_name && $field['tab_index'] == 2) {
            if($field['is_basic'] == 1) {
                if($field['active'] == 0) {
                    echo "<div style='display: none'>";
                    echo $field['name'];
                }
                
                switch($field['name']) {
                    case 'MitigationDate':
                        display_mitigation_submission_date_edit($mitigation_date, $panel_name);
                        break;
                    
                    case 'MitigationPlanning':
                        display_mitigation_planning_date_edit($planning_date, $panel_name);    
                        break;
                        
                    case 'PlanningStrategy':
                        display_mitigation_planning_strategy_edit($planning_strategy, $panel_name);
                        break;
                        
                    case 'MitigationEffort':
                        display_mitigation_effort_edit($mitigation_effort, $panel_name);
                        break;
                        
                    case 'MitigationCost':
                        display_mitigation_cost_edit($mitigation_cost, $panel_name);
                        break;
                        
                    case 'MitigationOwner':
                        display_mitigation_owner_edit($mitigation_owner, $panel_name);
                        break;
                        
                    case 'MitigationTeam':
                        display_mitigation_team_edit($mitigation_team, $panel_name);
                        break;
                        
                    case 'MitigationPercent':
                        display_mitigation_percent_edit($mitigation_percent, $panel_name);
                        break;

                    case 'PlannedMitigationPercent':
                        display_planned_mitigation_percent_edit($planned_mitigation_percent, $panel_name);
                        break;
                        
                    case 'CurrentSolution':
                        display_current_solution_edit($current_solution, $panel_name);
                        break;
                        
                    case 'SecurityRequirements':
                        display_security_requirements_edit($security_requirements, $panel_name);
                        break;
                        
                    case 'SecurityRecommendations':
                        display_security_recommendations_edit($security_recommendations, $panel_name);
                        break;
                        
                    case 'MitigationSupportingDocumentation':
                        display_supporting_documentation_edit($risk_id, 2, $panel_name);
                        break;

                    case 'MitigationControls':
                        display_mitigation_controls_edit($mitigation_controls, $panel_name);
                        break;

                    case 'MitigationControlsList':
                        // Add controls table html
                        print_mitigation_controls_table($mitigation_controls, $mitigation_id, "edit");

                        // Add javascript code for mitigation controls
                        display_mitigation_controls_script();
                        break;
                }

                if($field['active'] == 0) {
                    echo "</div>";
                }
                
            } else {

                // If customization extra is enabled
                if(customization_extra()) {
                    // Include the extra
                    require_once(realpath(__DIR__ . '/../extras/customization/index.php'));

                    $custom_values = getCustomFieldValuesByRiskId($risk_id);
                    display_custom_field_edit($field, $custom_values, "div", false, $panel_name);
                }

            }
        }
    }
}

/*************************************
* FUNCTION: DISPLAY REVIEW DATE VIEW *
**************************************/
function display_review_date_view($review_date, $panel_name = "")
{

    global $lang, $escaper;

    if($panel_name=="top" || $panel_name=="bottom") {
        $span1 = "col-2";
        $span2 = "col-10";
    } else {
        $span1 = "col-4";
        $span2 = "col-8";
    }

    echo "
        <div class='row mb-2'>
            <div class='{$span1} d-flex align-items-center justify-content-end'>
                <label>" . $escaper->escapeHtml($lang['ReviewDate']) . ": </label>
            </div>
            <div class='{$span2}'>" . 
                $escaper->escapeHtml($review_date) . "
            </div>
        </div>
    ";
}

/**********************************
* FUNCTION: DISPLAY REVIEWER VIEW *
***********************************/
function display_reviewer_view($reviewer, $panel_name = "")
{
    global $lang, $escaper;

    if($panel_name=="top" || $panel_name=="bottom") {
        $span1 = "col-2";
        $span2 = "col-10";
    } else {
        $span1 = "col-4";
        $span2 = "col-8";
    }

    $reviewer_name = get_name_by_value("user", $reviewer);

    echo "
        <div class='row mb-2'>
            <div class='{$span1} d-flex align-items-center justify-content-end'>
                <label>" . $escaper->escapeHtml($lang['Reviewer']) . ": </label>
            </div>
            <div class='{$span2}'>" . 
                $escaper->escapeHtml($reviewer_name) . "
            </div>
        </div>
    ";
}

/********************************
* FUNCTION: DISPLAY REVIEW VIEW *
*********************************/
function display_review_view($review, $panel_name = "")
{

    global $lang, $escaper;

    if($panel_name=="top" || $panel_name=="bottom") {
        $span1 = "col-2";
        $span2 = "col-10";
    } else {
        $span1 = "col-4";
        $span2 = "col-8";
    }

    $review_value = get_name_by_value("review", $review);

    echo "
        <div class='row mb-2'>
            <div class='{$span1} d-flex align-items-center justify-content-end'>
                <label>" . $escaper->escapeHtml($lang['Review']) . ": </label>
            </div>
            <div class='{$span2}'>" . 
                $escaper->escapeHtml($review_value) . "
            </div>
        </div>
    ";
}

/***********************************
* FUNCTION: DISPLAY NEXT STEP VIEW *
************************************/
function display_next_step_view($next_step_value, $risk_id, $panel_name = "")
{

    global $lang, $escaper;

    if($panel_name=="top" || $panel_name=="bottom") {
        $span1 = "col-2";
        $span2 = "col-10";
    } else {
        $span1 = "col-4";
        $span2 = "col-8";
    }

    $next_step = get_name_by_value("next_step", $next_step_value);

    echo "
        <div class='row mb-2'>
            <div class='{$span1} d-flex align-items-center justify-content-end'>
                <label>" . $escaper->escapeHtml($lang['NextStep']) . ": </label>
            </div>
            <div class='{$span2}'>" . 
                $escaper->escapeHtml($next_step) . "
            </div>
        </div>
    ";

    if ($next_step_value == 2) {

        $project = get_project_by_risk_id($risk_id);
        $project_name = $project? $project['name'] : $lang['UnassignedRisks'];

        if ($project_name) {

            echo "
                <div class='row mb-2'>
                    <div class='{$span1} d-flex align-items-center justify-content-end'>
                        <label>" . $escaper->escapeHtml($lang['ProjectName']) . ": </label>
                    </div>
                    <div class='{$span2}'>" . 
                        $escaper->escapeHtml($project_name) . "
                    </div>
                </div>
            ";
        }
    }
}

/******************************************
* FUNCTION: DISPLAY NEXT REVIEW DATE VIEW *
*******************************************/
function display_next_review_date_view($next_review, $panel_name = "")
{

    global $lang, $escaper;
    
    if($panel_name=="top" || $panel_name=="bottom") {
        $span1 = "col-2";
        $span2 = "col-10";
    } else {
        $span1 = "col-4";
        $span2 = "col-8";
    }

    if(!$next_review){
        $next_review = "";
    }
    
    echo "
        <div class='row mb-2'>
            <div class='{$span1} d-flex align-items-center justify-content-end'>
                <label>" . $escaper->escapeHtml($lang['NextReviewDate']) . ": </label>
            </div>
            <div class='{$span2}'>" . 
                $escaper->escapeHtml($next_review) . "
            </div>
        </div>
    ";
}

/**********************************
* FUNCTION: DISPLAY COMMENTS VIEW *
***********************************/
function display_comments_view($comment, $panel_name = "")
{

    global $lang, $escaper;

    if($panel_name=="top" || $panel_name=="bottom") {
        $span1 = "col-2";
        $span2 = "col-10";
    } else {
        $span1 = "col-4";
        $span2 = "col-8";
    }

    echo "
        <div class='row mb-2'>
            <div class='{$span1} d-flex align-items-center justify-content-end'>
                <label>" . $escaper->escapeHtml($lang['Comment']) . ": </label>
            </div>
            <div class='{$span2} rich-text-container'>" . 
                $escaper->purifyHtml($comment) . "
            </div>
        </div>
    ";
}

/********************************************************
* FUNCTION: DISPLAY MAIN FIELDS BY PANEL IN REVIEW VIEW *
*********************************************************/
function display_main_review_fields_by_panel_view($panel_name, $fields, $risk_id, $review_id, $review_date, $reviewer, $review, $next_step, $next_review, $comment)
{

    foreach($fields as $field) {

        // Check if this field is main field and details in left panel
        if($field['panel_name'] == $panel_name && $field['tab_index'] == 3) {

            // If main field
            if($field['is_basic'] == 1) {

                if($field['active'] == 0) {
                    echo "<div style='display: none'>";
                    echo $field['name'];
                }
                
                switch($field['name']) {
                    case 'ReviewDate':
                        display_review_date_view($review_date, $panel_name);
                        break;
                    
                    case 'Reviewer':
                        display_reviewer_view($reviewer, $panel_name);
                        break;

                    case 'Review':
                        display_review_view($review, $panel_name);
                        break;
                        
                    case 'NextStep':
                        display_next_step_view($next_step, $risk_id, $panel_name);
                        break;
                        
                    case 'NextReviewDate':
                        display_next_review_date_view($next_review, $panel_name);
                        break;

                    case 'Comment':
                        display_comments_view($comment, $panel_name);
                        break;
                }

                if($field['active'] == 0) {
                    echo "</div>";
                }

            // If custom field
            } else {

                // If customization extra is enabled
                if(customization_extra()) {

                    // Include the extra
                    require_once(realpath(__DIR__ . '/../extras/customization/index.php'));

                    $custom_values = getCustomFieldValuesByRiskId($risk_id, false, $review_id);
                    display_custom_field_risk_view($field, $custom_values, $review_id, $panel_name);
                }
            }
        }
    }
}

/*************************************
* FUNCTION: DISPLAY REVIEW DATE EDIT *
**************************************/
function display_review_date_edit($panel_name = "")
{

    global $lang, $escaper;

    if($panel_name=="top" || $panel_name=="bottom") {
        $span1 = "col-2";
        $span2 = "col-10";
    } else {
        $span1 = "col-4";
        $span2 = "col-8";
    }

    echo "
        <div class='row mb-2'>
            <div class='{$span1} d-flex align-items-center justify-content-end'>
                <label>" . $escaper->escapeHtml($lang['ReviewDate']) . ":</label>
            </div>
            <div class='{$span2}'>
    ";
    echo        date(get_default_date_format());
    echo "
            </div>
        </div>
    ";
}

/*************************************
* FUNCTION: DISPLAY REVIEW NAME EDIT *
**************************************/
function display_reviewer_name_edit($panel_name = "")
{

    global $lang, $escaper;

    if($panel_name=="top" || $panel_name=="bottom") {
        $span1 = "col-2";
        $span2 = "col-10";
    } else {
        $span1 = "col-4";
        $span2 = "col-8";
    }

    echo "
        <div class='row mb-2'>
            <div class='{$span1} d-flex align-items-center justify-content-end'>
                <label>" . $escaper->escapeHtml($lang['Reviewer']) . ":</label>
            </div>
            <div class='{$span2}'>" . 
                $escaper->escapeHtml($_SESSION['name']) . "
            </div>
        </div>
    ";
}

/********************************
* FUNCTION: DISPLAY REVIEW EDIT *
*********************************/
function display_review_edit($review, $panel_name = "")
{

    global $lang, $escaper;

    if($panel_name=="top" || $panel_name=="bottom") {
        $span1 = "col-2";
        $span2 = "col-10";
    } else {
        $span1 = "col-4";
        $span2 = "col-8";
    }

    echo "
        <div class='row mb-2'>
            <div class='{$span1} d-flex align-items-center justify-content-end'>
                <label>" . $escaper->escapeHtml($lang['Review']) . ":</label>
            </div>
            <div class='{$span2}'>
    ";
                create_dropdown("review", $review, NULL, true);
    echo "
            </div>
        </div>
    ";
}

/********************************
* FUNCTION: DISPLAY REVIEW EDIT *
*********************************/
function display_next_step_edit($next_step, $panel_name = "")
{

    global $lang, $escaper;

    if($panel_name=="top" || $panel_name=="bottom") {
        $span1 = "col-2";
        $span2 = "col-10";
    } else {
        $span1 = "col-4";
        $span2 = "col-8";
    }

    echo "
        <div class='row mb-2'>
            <div class='{$span1} d-flex align-items-center justify-content-end'>
                <label>" . $escaper->escapeHtml($lang['NextStep']) . ":</label>
            </div>
            <div class='{$span2}'>
    ";
                create_dropdown("next_step", $next_step, NULL, true);
    echo "
            </div>
        </div>
    ";

    // Projects
    $project = get_project_by_risk_id($_GET['id']);
    $project_id = $project? $project['value'] : false;

    // If Next Step is Consider for Project (value=2), show project list
    if($next_step == 2) {
        echo "
        <div class='row mb-2 project-holder'>
        ";
    } else {
        echo "
        <div class='row mb-2 project-holder' style='display:none;'>
        ";
    }
    
    echo "
            <div class='{$span1} d-flex align-items-center justify-content-end'>
                <label>" . $escaper->escapeHtml($lang['ProjectName']) . ":</label>
            </div>
            <div class='{$span2}'>
    ";
                create_dropdown("projects", $project_id, "project", false);
    echo "
            </div>
            <div class='{$span1}'></div>
            <div class='{$span2}'>
                <div class='project-instructions'>
                    {$escaper->escapeHtml($lang['ReviewProjectSelectionInstructions'])}
                </div>
            </div>
        </div>
        
        <script>
            $(document).ready(function(){
                $('#project').selectize({
                    create: true,
                    //sortField: 'text',
                    addPrecedence: true,
                    placeholder: '{$escaper->escapeJS($lang['ReviewProjectSelectionPlaceholder'])}',
                    sortField: 'value',
                    create: function(input) {return { 'value': 'new-projval-prfx-' + input, 'text': input }; }
                });
    ";

    if ($project_id === false) {
        echo "
                $('#project')[0].selectize.clear();
        ";
    }

    echo "
            });
        </script>
        <style>
            .project-instructions {
                font-size: 0.8em;
                color: red;
                position:relative;
            }
        </style>
    ";
}

/********************************
* FUNCTION: DISPLAY REVIEW EDIT *
*********************************/
function display_comments_edit($comments, $panel_name = "")
{

    global $lang, $escaper;

    if($panel_name=="top" || $panel_name=="bottom") {
        $span1 = "col-2";
        $span2 = "col-10";
    } else {
        $span1 = "col-4";
        $span2 = "col-8";
    }

    echo "
        <div class='row mb-2'>
            <div class='{$span1} d-flex align-items-center justify-content-end'>
                <label>" . $escaper->escapeHtml($lang['Comments']) . ":</label>
            </div>
            <div class='{$span2}'>
                <textarea class='form-control' name='comments' cols='50' rows='3' id='review_comments'>" . $escaper->escapeHtml($comments) . "</textarea>
            </div>
        </div>
    ";
}

/**********************************************
* FUNCTION: DISPLAY SET NEXT REVIEW DATE EDIT *
***********************************************/
function display_set_next_review_date_edit($default_next_review, $panel_name = "")
{

    global $lang, $escaper;

    if($panel_name=="top" || $panel_name=="bottom") {
        $span1 = "col-2";
        $span2 = "col-10";
    } else {
        $span1 = "col-4";
        $span2 = "col-8";
    }

    echo "
        <div class='row mb-2'>
            <div class='{$span1}'>&nbsp;</div>
            <div class='{$span2}'>
                <strong class='small-text'>" . 
                    $escaper->escapeHtml($lang['BasedOnTheCurrentRiskScore']) . $escaper->escapeHtml($default_next_review) . "
                    <br />" . 
                    $escaper->escapeHtml($lang['WouldYouLikeToUseADifferentDate']) . "
                </strong>
                <div class='form-check'>
                    <div class='form-check-label'>
                        <input type='radio' name='custom_date' value='no' id='no' class='form-check-input hidden-radio' checked /> 
                        <label for='no'>" . $escaper->escapeHtml($lang['No']) . "</label>
                    </div>
                    <div class='form-check-label'>
                        <input type='radio' name='custom_date' value='yes' id='yes' class='form-check-input hidden-radio' />
                        <label for='yes'>" . $escaper->escapeHtml($lang['Yes']) . "</label>
                    </div>
                </div>
            </div>
        </div>
        
        <div id='nextreview' class='nextreview row mb-2' style='display:none;'>
            <div class='{$span1} d-flex align-items-center justify-content-end'>
                <label>" . $escaper->escapeHtml($lang['NextReviewDate']) . ":</label>
            </div>
            <div class='{$span2}'>
                <input type='text' class='datepicker form-control' name='next_review' id='nextreviewvalue' value='" . $escaper->escapeHtml($default_next_review) . "' />
            </div>
        </div>
    ";
}

/********************************************************
* FUNCTION: DISPLAY MAIN FIELDS BY PANEL IN REVIEW EDIT *
*********************************************************/
function display_main_review_fields_by_panel_edit($panel_name, $fields, $risk_id, $review_id, $review, $next_step, $next_review, $comment, $default_next_review)
{

    foreach($fields as $field) {

        // Check if this field is main field and details in left panel
        if($field['panel_name'] == $panel_name && $field['tab_index'] == 3) {

            if($field['is_basic'] == 1) {

                if($field['active'] == 0) {
                    echo "<div style='display: none'>";
                    echo $field['name'];
                }
                
                switch($field['name']) {
                    case 'ReviewDate':
                        display_review_date_edit($panel_name);
                        break;
                    
                    case 'Reviewer':
                        display_reviewer_name_edit($panel_name);
                        break;

                    case 'Review':
                        display_review_edit($review, $panel_name);
                        break;
                        
                    case 'NextStep':
                        display_next_step_edit($next_step, $panel_name);
                        break;
                        
                    case 'Comment':
                        display_comments_edit($comment, $panel_name);
                        break;
                    
                    case 'SetNextReviewDate':
                        display_set_next_review_date_edit($default_next_review, $panel_name);
                        break;
                }

                if($field['active'] == 0) {
                    echo "</div>";
                }
                
            } else {

                // If customization extra is enabled
                if(customization_extra()) {

                    // Include the extra
                    require_once(realpath(__DIR__ . '/../extras/customization/index.php'));

                    $custom_values = getCustomFieldValuesByRiskId($risk_id, false, $review_id);
                    display_custom_field_edit($field, $custom_values, "div", false, $panel_name);
                }
            }
        }
    }
}

/*************************************************
* FUNCTION: DISPLAY SUPPORTING DOCUMENTATION ADD *
**************************************************/
function display_supporting_documentation_add($panel_name="", $template_group_id="")
{

    global $lang, $escaper;

    if($panel_name=="top" || $panel_name=="bottom"){
        $span1 = "col-2";
        $span2 = "col-10";
    } else {
        $span1 = "col-4";
        $span2 = "col-8";
    }

    echo "
        <div class='row mb-2'>
            <div class='{$span1} d-flex justify-content-end'>
                <label>" . $escaper->escapeHtml($lang['SupportingDocumentation']) . ":</label>
            </div>
            <div class='{$span2}'>
                <div class='file-uploader'>
                
                    <script>
                        var max_upload_size = " . $escaper->escapeJs(get_setting('max_upload_size', 0)) . ";
                        var fileTooBigMessage = '" . $escaper->escapeJs($lang['FileIsTooBigToUpload']) . "'; 
                    </script>

                    <label for='file-upload-" . $template_group_id . "' class='btn btn-primary m-r-20'>" . $escaper->escapeHtml($lang['ChooseFile']) . "</label>
                    <span class='file-count-html'> <span class='file-count'>0</span> " . $escaper->escapeHtml($lang['FileAdded']) . "</span>
                    <p><font size='2'><strong>Max " . $escaper->escapeHtml(round(get_setting('max_upload_size')/1024/1024)) . " Mb</strong></font></p>
                    <ul class='file-list'>
                    </ul>
                    <input type='file' id='file-upload-" . $template_group_id . "' name='file[]' class='d-none hidden-file-upload active' />
                </div>
            </div>
        </div>
    ";
}


/************************************
 * FUNCTION: DISPLAY RISK TAGS EDIT *
 ************************************/
function display_risk_tags_edit($tags = "", $panel_name = "bottom")
{
    
    global $lang, $escaper;


    if($panel_name=="top" || $panel_name=="bottom") {
        $span1 = "col-2";
        $span2 = "col-10";
    } else {
        $span1 = "col-4";
        $span2 = "col-8";
    }

    $tags_placeholder = $escaper->escapeHtml($lang['TagsWidgetPlaceholder']);

    echo "
        <div class='row'>
            <div class='{$span1} d-flex align-items-center justify-content-end'>
                <strong>" . $escaper->escapeHtml($lang['Tags']) . ":</strong>
            </div>
            <div class='{$span2}'>
                <select readonly id='tags' class='tags' name='tags[]' multiple placeholder='{$tags_placeholder}'>
    ";

    if ($tags) {
        foreach(explode(",", $tags) as $tag) {
            $tag = $escaper->escapeHtml($tag);
            echo "
                    <option selected value='{$tag}'>{$tag}</option>
            ";
        }
    }

    echo "
                </select>
                
                <script>
                    $(function(){
                        $('select.tags').selectize({
                            plugins: ['remove_button', 'restore_on_backspace'],
                            delimiter: '|',
                            create: true,
                            valueField: 'label',
                            labelField: 'label',
                            searchField: 'label',
                            createFilter: function(input) { return input.length <= 255; },
                            preload: true,
                            load: function(query, callback) {
                                if (query.length) return callback();
                                $.ajax({
                                    url: BASE_URL + '/api/management/tag_options_of_type?type=risk',
                                    type: 'GET',
                                    dataType: 'json',
                                    error: function() {
                                        console.log('Error loading!');
                                        callback();
                                    },
                                    success: function(res) {
                                        callback(res.data);
                                    }
                                });
                            }
                        });
                    });
                </script>

            </div>
        </div>
        <div class='row mb-2'>
            <div class='{$span1}'></div>
            <div class='{$span2}'>
                <div class='tag-max-length-warning text-danger'>" . $escaper->escapeHtml($lang['MaxTagLengthWarning']) . "</div>
            </div>
        </div>
    ";
}

/************************************
 * FUNCTION: DISPLAY RISK TAGS VEIW *
 ************************************/
function display_risk_tags_view($tags, $panel_name = "bottom")
{
    global $lang, $escaper;


    if($panel_name=="top" || $panel_name=="bottom") {
        $span1 = "col-2";
        $span2 = "col-10";
    } else {
        $span1 = "col-4";
        $span2 = "col-8";
    }

    echo "
        <div class='row mb-2'>
            <div class='{$span1} d-flex align-items-center justify-content-end'>
                <label>" . $escaper->escapeHtml($lang['Tags']) . ":</label>
            </div>
            <div class='{$span2}'>
                <div class='details-tab-field-display bg-light border-0 rounded py-2 px-3 w-100'>
    ";
    //     <div class='row mb-2'>
    //         <div class='col-12 hero-unit'>
    //             <div class='row mb-2'>
    //                 <div class='wrap-text span1 text-left'><strong>".$escaper->escapeHtml($lang['Tags'])."</strong></div>
    //                 </div>
    //                 <div class='row mb-2'>
    //                 <div class='col-12'>
    // ";

    if ($tags) {

        foreach(explode(",", $tags) as $tag) {

            echo "
                <button class='btn btn-secondary btn-sm' style='pointer-events: none;margin:2px;padding: 4px 12px;' role='button' aria-disabled='true'>" . $escaper->escapeHtml($tag) . "</button>
            ";

        }

    } else {

        echo "<span class='text-muted'>" . $escaper->escapeHtml($lang['NoTagAssigned']) . "</span>";

    }

    echo "      </div>
            </div>
        </div>";
}


/********************************************************
* FUNCTION: DISPLAY MAIN FIELDS BY PANEL IN DETAILS ADD *
*********************************************************/
function display_main_detail_fields_by_panel_add($panel_name, $fields, $template_group_id="")
{
    foreach($fields as $field)
    {
        // Check if this field is main field and details in left panel
        if($field['panel_name'] == $panel_name && $field['tab_index'] == 1)
        {
            if($field['is_basic'] == 1)
            {
                if($field['active'] == 0){
                    echo "<div style='display: none'>";
                    echo $field['name'];
                }
                
                switch($field['name']){
                    case 'Category':
                        display_category_edit('', $panel_name);
                    break;
                    
                    case 'SiteLocation':
                        display_location_edit('', $panel_name);
                    break;

                    case 'ExternalReferenceId':
                        display_external_reference_id_edit('', $panel_name);
                    break;
                    
                    case 'RiskCode':
                        display_risk_code_edit('', $panel_name);
                    break;
                    
                    case 'ControlRegulation':
                        display_control_regulation_edit('', $panel_name);
                    break;
                        
                    case 'ControlNumber':
                        display_control_number_edit('', $panel_name);
                    break;
                        
                    case 'AffectedAssets':
                        display_affected_assets_edit('', $panel_name);
                    break;
                    
                    case 'Technology':
                        display_technology_edit('', $panel_name);
                    break;
                        
                    case 'Team':
                        display_team_edit('', $panel_name);
                    break;
                        
                    case 'AdditionalStakeholders':
                        display_additional_stakeholders_edit('', $panel_name);
                    break;
                    
                    case 'Owner':
                        display_owner_edit('', $panel_name);
                    break;

                    case 'RiskSource':
                        display_risk_source_edit('', $panel_name);
                    break;
                
                    case 'RiskScoringMethod':
                        risk_score_method_html($panel_name);
                    break;

                    case 'RiskAssessment':
                        display_risk_assessment_title_edit('', $panel_name);
                    break;
                        
                    case 'AdditionalNotes':
                        display_additional_notes_edit('', $panel_name);
                    break;

                    case 'JiraIssueKey':
                        display_jira_issue_key_edit('', $panel_name);
                    break;
                        
                    case 'SupportingDocumentation':
                        display_supporting_documentation_add($panel_name, $template_group_id);  
                    break;

                    case 'Tags':
                        display_risk_tags_edit('', $panel_name);
                    break;

                    case 'RiskMapping':
                        display_risk_mapping_edit([], $panel_name);
                    break;

                    case 'ThreatMapping':
                        display_threat_mapping_edit([], $panel_name);
                    break;
                }

                if($field['active'] == 0){
                    echo "</div>";
                }
            }
            else
            {
                // If customization extra is enabled
                if(customization_extra())
                {
                    // Include the extra
                    require_once(realpath(__DIR__ . '/../extras/customization/index.php'));

                    display_custom_field_edit($field, [], "div", false, $panel_name);
                }
            }
        }
    }
}


/**
 * Render the html for the whole section where the customer can select between risk templates(if customization is enabled)
 * and the templates themselves for adding a new risk. 
 */
function display_add_risk() {
    global $escaper;

    if(customization_extra()) {
        ?>
        <div class="mt-2">
            <nav class="nav nav-tabs">

<?php
            $tab_str = "";
            if(organizational_hierarchy_extra()) {
                require_once(realpath(__DIR__ . '/../extras/organizational_hierarchy/index.php'));
                $template_groups = get_assigned_template_group_by_user_id($_SESSION['uid'], "risk");
            } else {
                require_once(realpath(__DIR__ . '/../extras/customization/index.php'));
                $template_groups = get_custom_template_groups('risk');
            }
            foreach($template_groups as $index=>$template_group){
                $active = $index == 0 ? "active" : ""; 
                echo "
                <a class='nav-link {$active}' data-bs-target='#template_group_{$template_group['id']}' data-bs-toggle='tab'>{$escaper->escapeHtml($template_group['name'])}</a>
                ";
            }
?>
            </nav>
        </div>
<?php
        }
?>
        <div class="tab-content card-body my-2 border" id="tab-content-container">
<?php
        if(customization_extra()) {
            if(organizational_hierarchy_extra()) {
                require_once(realpath(__DIR__ . '/../extras/organizational_hierarchy/index.php'));
                $template_groups = get_assigned_template_group_by_user_id($_SESSION['uid'], "risk");
            } else {
                require_once(realpath(__DIR__ . '/../extras/customization/index.php'));
                $template_groups = get_custom_template_groups('risk');
            }
            foreach ($template_groups as $index=>$template_group) {
                $active = $index == 0 ? "show active" : ""; 
                $template_group_id = $template_group["id"];
                echo "
            <div class='tab-pane tab-data fade col-12 mt-2 {$active}' id='template_group_{$template_group_id}'>
                ";
                include(realpath(__DIR__ . '/../management/partials/add.php'));
                echo "
            </div>
                ";
            }
        } else {
            $template_group_id = "";
            echo "
            <div class='tab-data' id='tab-container'>
                ";
                include(realpath(__DIR__ . '/../management/partials/add.php'));
            echo "
            </div>
                ";
        }
?>
        </div>
<?php 
    
}



?>