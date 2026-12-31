<?php
    /* This Source Code Form is subject to the terms of the Mozilla Public
    * License, v. 2.0. If a copy of the MPL was not distributed with this
    * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

    // Render the header and sidebar
    require_once(realpath(__DIR__ . '/../includes/renderutils.php'));
    $breadcrumb_title_key = (isset($_GET['forced_owner']) && $_GET['forced_owner'] === 'me') ? 'MyDynamicRiskReport' : 'DynamicRiskReport';
    render_header_and_sidebar(['multiselect', 'selectize', 'datatables', 'blockUI', 'CUSTOM:dynamic.js', 'CUSTOM:common.js'], active_sidebar_submenu: 'Reporting_RiskManagement', active_sidebar_menu: 'Reporting', breadcrumb_title_key: $breadcrumb_title_key);

    // Include required functions file
    require_once(realpath(__DIR__ . '/../includes/reporting.php'));
    require_once(realpath(__DIR__ . '/../includes/displayrisks.php'));

    // Set the status
    if (isset($_POST['status'])) {

        $status = (int)$_POST['status'];

    } else if (isset($_GET['status'])) {

        $status = (int)$_GET['status'];

    } else {

        $status = 0;

    }

    // Set the group
    if (isset($_POST['group'])) {

        $group = (int)$_POST['group'];

    } else if (isset($_GET['group'])) {

        $group = (int)$_GET['group'];

    } else {

        $group = 0;

    }

    // Set the sort
    if (isset($_POST['sort'])) {

        $sort = (int)$_POST['sort'];

    } else if (isset($_GET['sort'])) {

        $sort = (int)$_GET['sort'];

    } else {
        
        $sort = 0;

    }

    // Set the Tags
    $tags_filter = get_param("REQUEST", "tags_filter", []);
    if (!is_array($tags_filter)) {
        $tags_filter = [$tags_filter];
    }
    $tag_ids = array_map("base64_encode", $tags_filter);

    // Set the locations
    $locations_filter = get_param("REQUEST", "locations_filter", []);
    if (!is_array($locations_filter)) {
        $locations_filter = [$locations_filter];
    }
    $location_ids = array_map("base64_encode", $locations_filter);

    $custom_selection_settings = "";
    $custom_column_filters = "";
    if (!empty($_GET['selection'])) {

        $selection_id = (int)$_GET['selection'];
        $selection = get_dynamic_saved_selection($selection_id);
        
        // Admins can access all saved selections
        if ($selection['type'] == 'private' && $selection['user_id'] != $_SESSION['uid']
            && !rbac_can((int) ($_SESSION['uid'] ?? 0), 'system_admin')) {

            set_alert(true, "bad", $lang['NoPermissionForThisSelection']);
            refresh("dynamic_risk_report.php");

        } else {

            if ($selection['custom_display_settings']) {
                $custom_display_settings = json_decode($selection['custom_display_settings'] ?? '', true);
            } else {
                $custom_display_settings = "";
            }

            if ($selection['custom_selection_settings']) {
                $custom_selection_settings = json_decode($selection['custom_selection_settings'] ?? '', true);
            }

            if ($selection['custom_column_filters']) {
                $custom_column_filters = $selection['custom_column_filters'];
            }
        }

    } else {

        $custom_display_settings = $_SESSION['custom_display_settings'];

    }

    // Ensure a consistent default set of columns for this report, even if a user has
    // older saved selections / session display settings.
    $required_default_columns = [
        'id',
        'subject',
        'risk_assessment',
        'affected_assets',
        'risk_mapping_function',
        'confidentiality_impact',
        'integrity_impact',
        'availability_impact',
        'CLASSIC_likelihood',
        'CLASSIC_impact',
        'calculated_risk',
        'current_solution',
        'current_likelihood',
        'current_impact',
        'current_risk',
        'planning_strategy',
        'security_requirements',
        'security_recommendations',
        // Residual likelihood/impact: use Target fields.
        'target_likelihood',
        'target_impact',
        'residual_risk_new',
        'owner',
        'mitigation_owner',
        'mitigation_team',
        'additional_stakeholders',
        'category',
        'risk_mapping_risk_grouping',
        'threat_mapping',
        'source',
        'location',
        'additional_notes',
        'control_number',
        'reference_id',
    ];

    if (!is_array($custom_display_settings)) {
        $custom_display_settings = [];
    }

    // If no saved selection is explicitly chosen, enforce the default column set exactly.
    // This prevents older session/saved settings from causing extra columns to appear by default.
    if (empty($_GET['selection'])) {
        $custom_display_settings = $required_default_columns;
    } else {
        foreach ($required_default_columns as $col) {
            if (!in_array($col, $custom_display_settings, true)) {
                $custom_display_settings[] = $col;
            }
        }
    }

    // My Dynamic Risk Report shows only risks owned by the current user.
    $forced_owner_raw = isset($_GET['forced_owner']) ? (string)$_GET['forced_owner'] : 'me';
    $session_uid = isset($_SESSION['uid']) ? (int)$_SESSION['uid'] : 0;
    if ($forced_owner_raw === 'me') {
        $forced_owner_id = $session_uid;
    } else {
        $forced_owner_id = (int)$forced_owner_raw;
    }

    if ($forced_owner_id > 0) {
        $forced_owner_filter_value = base64_encode((string)$forced_owner_id);
        $filters = [];
        if ($custom_column_filters) {
            $decoded = json_decode($custom_column_filters, true);
            if (is_array($decoded)) {
                $filters = $decoded;
            }
        }

        $new_filters = [];
        $has_owner = false;
        foreach ($filters as $f) {
            if (!is_array($f) || count($f) < 2) {
                continue;
            }
            if ((string)$f[0] === 'owner') {
                $new_filters[] = ['owner', $forced_owner_filter_value];
                $has_owner = true;
            } else {
                $new_filters[] = $f;
            }
        }
        if (!$has_owner) {
            $new_filters[] = ['owner', $forced_owner_filter_value];
        }

        $custom_column_filters = json_encode($new_filters);
    }
        
    // If customization extra is enabled
    if (customization_extra()) {

        require_once(realpath(__DIR__ . '/../extras/customization/index.php'));

        $active_fields = get_all_fields();

        $risk_fields = array(
            'id',
            'risk_status',
            'closure_date',
            'subject',
            'submitted_by',
            'source',
            'submission_date',
            'category',
            'days_open',
            'location',
            'risk_mapping',
            'threat_mapping',
            'closed_by',
            'close_reason',
            'close_out',
        );

        // Names list of Mitigation columns
        $mitigation_fields = array(
            'mitigation_planned',
            'mitigation_date',
        );

        // Names list of Review columns
        $review_fields = array(
            'management_review',
        );

        $scoring_base_fields = "";
        $risk_custom_fields = [];
        $mitigation_custom_fields = [];
        $review_custom_fields = [];
        $unassigned_fields = [];
        $unassigned_custom_fileds = [];

        foreach ($active_fields as $active_field) {

            $field = get_dynamic_names_by_main_field_name($active_field['name']);

            switch ($active_field['tab_index']) {
                case 1:
                    if ($active_field['is_basic'] == 1 && $field) {
                        if ($active_field['name'] != "RiskScoringMethod") {
                            $risk_fields[] = $field['name'];
                        } else {
                            $scoring_base_fields = $field['name'];
                        } 
                    } else if ($active_field['is_basic'] == 0) {
                        $risk_custom_fields[] = "custom_field_" . $active_field['id'];
                    }
                    break;
                case 2:
                    if ($active_field['is_basic'] == 1 && $field) {
                        $mitigation_fields[] = $field['name'];
                    } else if ($active_field['is_basic'] == 0) {
                        $mitigation_custom_fields[] = "custom_field_" . $active_field['id'];
                    }
                    break;
                case 3:
                    if ($active_field['is_basic'] == 1 && $field) {
                        $review_fields[] = $field['name'];
                    } else if ($active_field['is_basic'] == 0) {
                        $review_fields[] = "custom_field_" . $active_field['id'];
                    }
                    break;
                case 0: // unassigned fields
                    if ($active_field['is_basic'] == 1 && $field) {
                        $unassigned_fields[] = $field['name'];
                    } else if ($active_field['is_basic'] == 0) {
                        $unassigned_custom_fileds[] = "custom_field_" . $active_field['id'];
                    }
                    break;
            }
        }

        $risk_fields = array_unique(array_merge($risk_fields, $risk_custom_fields));

        // CIA impacts are optional risk-level fields.
        foreach (['confidentiality_impact', 'integrity_impact', 'availability_impact'] as $cia_col) {
            if (!in_array($cia_col, $risk_fields, true)) {
                $risk_fields[] = $cia_col;
            }
        }

        // For the My Risks wrapper, ensure mapping columns are present even when customization is enabled.
        if (isset($_GET['forced_owner']) && $_GET['forced_owner'] === 'me') {
            foreach (['risk_mapping', 'threat_mapping'] as $mapping_col) {
                if (!in_array($mapping_col, $risk_fields, true)) {
                    $risk_fields[] = $mapping_col;
                }
            }
        }
        $risk_fields = array_values(array_diff($risk_fields, array('project', 'project_status', 'project_id')));
        $mitigation_fields = array_unique(array_merge($mitigation_fields, $mitigation_custom_fields));
        $review_fields = array_unique(array_merge($review_fields, $review_custom_fields));
        $unassigned_fields = array_unique(array_merge($unassigned_fields, $unassigned_custom_fileds));

    } else {

        // Names list of Risk columns
        $risk_fields = array(
            'id',
            'risk_status',
            'closure_date',
            'subject',
            'risk_mapping',
            'threat_mapping',
            'risk_tags',
            'submitted_by',
            'source',
            'submission_date',
            'category',
            'days_open',
            'location',
            'risk_assessment',
            'additional_notes',
            'reference_id',
            'regulation',
            'control_number',
            'affected_assets',
            'technology',
            'team',
            'additional_stakeholders',
            'owner',
            'confidentiality_impact',
            'integrity_impact',
            'availability_impact',
            'closed_by',
            'close_reason',
            'close_out',
        );

        // Names list of Mitigation columns
        $mitigation_fields = array(
            'mitigation_planned',
            'current_solution',
            'mitigation_date',
            'security_requirements',
            'planning_date',
            'security_recommendations',
            'mitigation_effort',
            'mitigation_cost',
            'mitigation_owner',
            'mitigation_accepted',
            'planning_strategy',
            'mitigation_team',
            'mitigation_controls',
            'mitigation_percent',
        );

        // Names list of Review columns
        $review_fields = array(
            'management_review',
            'reviewer',
            'review_date',
            'next_step',
            'next_review_date',
            'comments'
        );

        $scoring_base_fields = "scoring_method";
        $unassigned_fields = [];

    }

    // Names list of Risk Scoring columns
    $scoring_fields = array(
        'CLASSIC_impact',
        'CLASSIC_likelihood',
        'calculated_risk',
        'current_impact',
        'current_likelihood',
        'current_risk',
        'target_impact',
        'target_likelihood',
        'residual_risk_new',
        'residual_risk',
        'calculated_risk_30',
        'residual_risk_30',
        'calculated_risk_60',
        'residual_risk_60',
        'calculated_risk_90',
        'residual_risk_90',
        'CVSS_AccessVector',
        'CVSS_AccessComplexity',
        'CVSS_Authentication',
        'CVSS_ConfImpact',
        'CVSS_IntegImpact',
        'CVSS_AvailImpact',
        'CVSS_Exploitability',
        'CVSS_RemediationLevel',
        'CVSS_ReportConfidence',
        'CVSS_CollateralDamagePotential',
        'CVSS_TargetDistribution',
        'CVSS_ConfidentialityRequirement',
        'CVSS_IntegrityRequirement',
        'CVSS_AvailabilityRequirement',
        'DREAD_DamagePotential',
        'DREAD_Reproducibility',
        'DREAD_Exploitability',
        'DREAD_AffectedUsers',
        'DREAD_Discoverability',
        'OWASP_SkillLevel',
        'OWASP_Motive',
        'OWASP_Opportunity',
        'OWASP_Size',
        'OWASP_EaseOfDiscovery',
        'OWASP_EaseOfExploit',
        'OWASP_Awareness',
        'OWASP_IntrusionDetection',
        'OWASP_LossOfConfidentiality',
        'OWASP_LossOfIntegrity',
        'OWASP_LossOfAvailability',
        'OWASP_LossOfAccountability',
        'OWASP_FinancialDamage',
        'OWASP_ReputationDamage',
        'OWASP_NonCompliance',
        'OWASP_PrivacyViolation',
        'Contributing_Likelihood',
    );

    if ($scoring_base_fields) {
        array_unshift($scoring_fields, $scoring_base_fields);
    }

    $contributing_risks = get_contributing_risks();
    foreach ($contributing_risks as $contributing_risk) {
        $scoring_fields[] = "Contributing_Impact_".$contributing_risk['id'];
    }

    $risk_mapping_fields = array(
        'risk_mapping_risk_grouping',
        'risk_mapping_risk',
        'risk_mapping_description',
        'risk_mapping_function'
    );

    $risk_columns = [];
    $mitigation_columns = [];
    $review_columns = [];
    $scoring_columns = [];
    $unassigned_columns = [];
    $risk_mapping_columns = [];
     
    if (!is_array($custom_display_settings) || !count($custom_display_settings)) {
        $custom_display_settings = array(
            'id',
            'subject',
            'risk_assessment',
            'affected_assets',
            'risk_mapping_function',
            'confidentiality_impact',
            'integrity_impact',
            'availability_impact',
            'CLASSIC_likelihood',
            'CLASSIC_impact',
            'calculated_risk',
            'current_solution',
            'current_likelihood',
            'current_impact',
            'current_risk',
            'planning_strategy',
            'security_requirements',
            'security_recommendations',
            'target_likelihood',
            'target_impact',
            'residual_risk_new',
            'owner',
            'mitigation_owner',
            'mitigation_team',
            'additional_stakeholders',
            'category',
            'risk_mapping_risk_grouping',
            'threat_mapping',
            'source',
            'location',
            'additional_notes',
            'control_number',
            'reference_id',
        );
    }

    // Wrapper page: report_my_dynamic_risks.php
    // Show the import template columns by default.
    if (isset($_GET['return_page']) && $_GET['return_page'] === 'report_my_dynamic_risks.php') {
        $custom_display_settings = [
            'id',
            'risk_status',
            'subject',
            'risk_assessment',
            'affected_assets',
            'reference_id',
            'control_number',
            'additional_notes',
            'location',
            'source',
            'category',
            'risk_mapping',
            'threat_mapping',
            'team',
            'CLASSIC_likelihood',
            'CLASSIC_impact',
            'calculated_risk',
            'current_solution',
            'current_likelihood',
            'current_impact',
            'current_risk',
            'planning_strategy',
            'security_requirements',
            'security_recommendations',
            'target_likelihood',
            'target_impact',
            'residual_risk_new',
            'owner',
            'mitigation_owner',
            'mitigation_team',
            'additional_stakeholders',
            'confidentiality_impact',
            'integrity_impact',
            'availability_impact',
        ];
    }

    // For the My Risks wrapper, always show the mapping columns by default.
    if (isset($_GET['forced_owner']) && $_GET['forced_owner'] === 'me') {
        foreach (['risk_mapping', 'threat_mapping'] as $mapping_col) {
            if (in_array($mapping_col, $risk_fields, true) && !in_array($mapping_col, $custom_display_settings, true)) {
                $custom_display_settings[] = $mapping_col;
            }
        }
    }
    
    foreach ($risk_fields as $column) {
        $risk_columns[$column] = in_array($column, $custom_display_settings) ? true : false;
    }

    // Ensure mapping columns are visible on the My Risks wrapper page.
    if (isset($_GET['forced_owner']) && $_GET['forced_owner'] === 'me') {
        if (array_key_exists('risk_mapping', $risk_columns)) {
            $risk_columns['risk_mapping'] = true;
        }
        if (array_key_exists('threat_mapping', $risk_columns)) {
            $risk_columns['threat_mapping'] = true;
        }
    }

    foreach ($mitigation_fields as $column) {
        $mitigation_columns[$column] = in_array($column, $custom_display_settings) ? true : false;
    }

    foreach ($review_fields as $column) {
        $review_columns[$column] = in_array($column, $custom_display_settings) ? true : false;
    }

    foreach ($scoring_fields as $column) {
        $scoring_columns[$column] = in_array($column, $custom_display_settings) ? true : false;
    }

    foreach ($unassigned_fields as $column) {
        $unassigned_columns[$column] = in_array($column, $custom_display_settings) ? true : false;
    }

    foreach ($risk_mapping_fields as $column) {
        $risk_mapping_columns[$column] = in_array($column, $custom_display_settings) ? true : false;
    }

    $selected_columns = array_merge($risk_columns, $mitigation_columns, $review_columns, $scoring_columns, $unassigned_columns, $risk_mapping_columns);

    if (is_array($custom_selection_settings)) {
        foreach ($custom_selection_settings as $select=>$custom_selection_setting) {
            if (!isset($_POST[$select])) {
                ${$select} = $custom_selection_setting;
            }
        }
    }


    // Once it has been activated
    if (import_export_extra()) {

        // Include the Import-Export Extra
        require_once(realpath(__DIR__ . '/../extras/import-export/index.php'));
        
        // if download request, download all risks
        if (isset($_POST['status']) && isset($_GET['option']) && $_GET['option'] == "download") {

            $column_filters = isset($_GET["column_filters"])?$_GET["column_filters"]:[];
            $order_column = isset($_GET["order_column"])?$_GET["order_column"]:null;
            $order_dir = isset($_GET["order_dir"])?$_GET["order_dir"]:"asc";
            $option = $_GET['option'];

            download_risks_by_table($status, $group, $sort, NULL, $selected_columns, $column_filters, $order_column, $order_dir, $option);

        }

        // if group download request, download risks by the group
        if (isset($_GET['option']) && $_GET['option'] == "download-by-group") {

            $group_value = rawurldecode($_GET['group_value']);
            $column_filters = isset($_GET["column_filters"])?$_GET["column_filters"]:[];
            $order_column = isset($_GET["order_column"])?$_GET["order_column"]:null;
            $order_dir = isset($_GET["order_dir"])?$_GET["order_dir"]:"asc";
            $option = $_GET['option'];

            download_risks_by_table($status, $group, $sort, $group_value, $selected_columns, $column_filters, $order_column, $order_dir, $option);

        }
    }

    // Team / Owner / Control Regulation filters (optional — empty means no filter).
    $teams = get_param("REQUEST", "teams", []);
    if (!is_array($teams)) {
        $teams = $teams === '' ? [] : [$teams];
    }
    $owners = get_param("REQUEST", "owners", []);
    if (!is_array($owners)) {
        $owners = $owners === '' ? [] : [$owners];
    }
    $regulations = get_param("REQUEST", "regulations", []);
    if (!is_array($regulations)) {
        $regulations = $regulations === '' ? [] : [$regulations];
    }

    $filter_uid = $_SESSION['uid'] ?? null;
    // Team options grouped by center (matching the Team field on the risk form)
    $teamRows = get_teams_with_center_for_reporting_filter($filter_uid ? (int)$filter_uid : null);

    $ownerOptions = get_options_from_table("enabled_users");
    array_unshift($ownerOptions, ['value' => "0", 'name' => $lang['NoOwner']]);

    $regulationOptions = get_options_from_table("frameworks");
    array_unshift($regulationOptions, ['value' => "0", 'name' => $lang['Unassigned']]);

    // Build the filter panel HTML (rendered inside the Group and filtering selections accordion).
    ob_start();
?>
                        <div class="row mt-3">
                            <div class="col-4">
                                <label><?= $escaper->escapeHtml($lang['Teams']); ?> :</label>
    <?php echo render_team_multiselect_grouped_html($teams, 'teams', 'teams', $teamRows, true); ?>
                            </div>
                            <div class="col-4">
                                <label><?= $escaper->escapeHtml($lang['Owner']); ?> :</label>
    <?php create_multiple_dropdown("owners", $owners, NULL, $ownerOptions); ?>
                            </div>
                            <div class="col-4">
                                <label><?= $escaper->escapeHtml($lang['ControlRegulation'] ?? 'Control Regulation'); ?> :</label>
    <?php create_multiple_dropdown("regulations", $regulations, NULL, $regulationOptions); ?>
                            </div>
                        </div>
<?php
    $additional_filter_html = ob_get_clean();

?>
<div class="row bg-white my-2">
	<div class="col-12" id="selections">
		<div class="accordion">
    <?php 
			view_get_risks_by_selections($status, $group, $sort, $risk_columns, $mitigation_columns, $review_columns, $scoring_columns, $unassigned_columns, $risk_mapping_columns, $additional_filter_html); 

			//display_save_dynamic_risk_selections();
    ?>
		</div>
	</div>
</div>
<div class="row bg-white my-2">
	<div class="col-12">
		<div id="risk-table-container" class="card-body border">
    <?php 
            get_risks_by_table($status, $sort, $group, $selected_columns); 
    ?>
		</div>
	</div>
	<input type="hidden" id="hidden_location_filters" value="<?= implode(",", $location_ids); ?>">
	<input type="hidden" id="hidden_tag_filters" value="<?= implode(",", $tag_ids); ?>">
	<input type="hidden" id="unassigned_option" value="<?= $escaper->escapeHtml($lang["Unassigned"]);?>">
	<input type="hidden" id="date_format" value="<?= $escaper->escapeHtml(get_setting("default_date_format"));?>">
	<input type="hidden" id="custom_column_filters" value="<?= $escaper->escapeHtml($custom_column_filters);?>">
	<input type="hidden" id="dynamic_optional_filters" value="1">
	<?php
		// Emit forced owner / user_filter only when self-scoping (non-GLOBAL viewers).
		$forced_owner_id_for_js = $forced_owner_id;
		if ($forced_owner_id_for_js > 0) {
			echo "\n\t<input type=\"hidden\" id=\"forced_owner_id\" value=\"" . $escaper->escapeHtml($forced_owner_id_for_js) . "\">\n";
		}
	?>
	<?php if ($forced_owner_raw === 'me') { ?>
	<style>
		#risk-table-container table.risk-datatable thead tr.filter { display: none; }
		#risk-table-container div.dataTables_processing { display: none !important; }
	</style>
	<input type="hidden" id="user_filter" value="1">
	<?php } ?>
</div>

<div class="row bg-white mt-2">
	<div class="col-12">
		<div class="card-body border d-flex justify-content-end">
			<button type="button" class="btn btn-success ms-2" id="export-my-risks-custom">
				<i class="fa fa-download"></i> Download Custom Report
			</button>
		</div>
	</div>
</div>
<?php
	// Render the footer of the page. Please don't put code after this part.
?>
<style type="text/css">
    /* Keep teams visually nested under their Center in the Team(s) multiselect. */
    div.multiselect-container.dropdown-menu .multiselect-option.multiselect-group-option-indented {
        padding-left: 2rem;
    }
    /* Light gray background on each Center row so groups are easy to spot. */
    div.multiselect-container.dropdown-menu .multiselect-group {
        background-color: var(--bs-tertiary-bg);
        color: var(--bs-body-color);
    }
    /* Slightly darker gray when hovering a Center row. */
    div.multiselect-container.dropdown-menu .multiselect-group:hover {
        background-color: var(--bs-secondary-bg);
    }
</style>
<script type='text/javascript'>
    $(function(){
        function sync_filter_url(){
            var url = new URL(window.location.href);
            ['teams','owners','regulations'].forEach(function(name){
                url.searchParams.delete(name + '[]');
                var vals = $('#' + name).val() || [];
                if (!Array.isArray(vals)) {
                    vals = [vals];
                }
                vals.forEach(function(v){
                    url.searchParams.append(name + '[]', v);
                });
            });
            history.replaceState(null, '', window.location.pathname + url.search + window.location.hash);
        }

        function reload_risk_table(){
            try {
                sync_filter_url();
            } catch (e) {
                // URL sync is best-effort; always reload the table below.
            }
            $('.risk-datatable').each(function(){
                var table = $(this);
                if ($.fn.DataTable.isDataTable(table[0])) {
                    table.DataTable().ajax.reload(null, false);
                }
            });
        }

        var allTeamsText = '<?= $escaper->escapeJs($lang['AllTeams']); ?>';
        var allOwnersText = '<?= $escaper->escapeJs($lang['AllOwners']); ?>';
        var allRegulationsText = '<?= $escaper->escapeJs($lang['AllRegulations'] ?? 'All Control Regulations'); ?>';

        $('#teams').multiselect({
            allSelectedText: allTeamsText,
            includeSelectAllOption: true,
            // Render a checkbox on each Center (optgroup) header so selecting it
            // selects every team belonging to that Center at once.
            enableClickableOptGroups: true,
            // Indent the teams below their Center header to make the grouping clear.
            indentGroupOptions: true,
            onChange: reload_risk_table,
            onSelectAll: reload_risk_table,
            onDeselectAll: reload_risk_table,
            enableCaseInsensitiveFiltering: true,
            buttonWidth: '100%',
        });

        $('#owners').multiselect({
            allSelectedText: allOwnersText,
            includeSelectAllOption: true,
            onChange: reload_risk_table,
            onSelectAll: reload_risk_table,
            onDeselectAll: reload_risk_table,
            enableCaseInsensitiveFiltering: true,
            buttonWidth: '100%',
        });

        $('#regulations').multiselect({
            allSelectedText: allRegulationsText,
            includeSelectAllOption: true,
            onChange: reload_risk_table,
            onSelectAll: reload_risk_table,
            onDeselectAll: reload_risk_table,
            enableCaseInsensitiveFiltering: true,
            buttonWidth: '100%',
        });
    });
</script>
<?php
	render_footer();
?>