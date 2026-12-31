<?php
    /* This Source Code Form is subject to the terms of the Mozilla Public
    * License, v. 2.0. If a copy of the MPL was not distributed with this
    * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

    // Render the header and sidebar
    require_once(realpath(__DIR__ . '/../includes/renderutils.php'));
    render_header_and_sidebar(['blockUI', 'selectize', 'datatables', 'datetimerangepicker', 'WYSIWYG', 'multiselect', 'easyui:treegrid', 'easyui:dnd', 'tabs:logic', 'CUSTOM:pages/governance.js', 'CUSTOM:common.js'], ['check_governance' => true]);

    // Include required functions file
    require_once(realpath(__DIR__ . '/../includes/permissions.php'));
    require_once(realpath(__DIR__ . '/../includes/governance.php'));
    require_once(realpath(__DIR__ . '/../includes/rbac_unified.php'));

    // GOV-CM-07 / GOV-DEC-03: Feature-flagged Unified Enterprise Control Management UI (<1s rollback via gov_cm_unified_ui_enabled=0)
    $gov_uid = (int) ($_SESSION['uid'] ?? 0);
    $gov_cm_flag = (string) get_setting('gov_cm_unified_ui_enabled', '1');
    $gov_cm_unified_enabled = in_array(strtolower(trim($gov_cm_flag)), ['1', 'true', 'yes', 'on'], true)
        && $gov_uid > 0
        && rbac_can($gov_uid, 'cm.catalog.view');
    $gov_legacy_ro_flag = (string) get_setting('gov_legacy_readonly_enabled', '0');
    $gov_legacy_readonly = in_array(strtolower(trim($gov_legacy_ro_flag)), ['1', 'true', 'yes', 'on'], true);
    $gov_cf_flag = (string) get_setting('gov_control_family_ui_enabled', '1');
    $gov_control_family_enabled = $gov_cm_unified_enabled
        && in_array(strtolower(trim($gov_cf_flag)), ['1', 'true', 'yes', 'on'], true);
    $gov_enterprise_count = 0;
    $gov_security_controls_count = 0;
    $gov_control_family_count = 0;
    if ($gov_cm_unified_enabled && table_exists('ce_control_library')) {
        $cmCntDb = db_open();
        $hasEt = (int) $cmCntDb->query(
            "SELECT COUNT(*) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ce_control_library' AND COLUMN_NAME = 'control_entity_type'"
        )->fetchColumn() === 1;
        if ($hasEt) {
            $hasHist = (int) $cmCntDb->query(
                "SELECT COUNT(*) FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ce_control_library' AND COLUMN_NAME = 'is_historical'"
            )->fetchColumn() === 1;
            $scWhere = ($hasHist ? "control_entity_type = 'SECURITY_CONTROL' AND COALESCE(is_historical, 0) = 0" : "control_entity_type = 'SECURITY_CONTROL'")
                . " AND COALESCE(approval_status, 'approved') <> 'deprecated' AND COALESCE(status, 'active') <> 'inactive'";
            $gov_security_controls_count = (int) $cmCntDb->query("SELECT COUNT(*) FROM ce_control_library WHERE {$scWhere}")->fetchColumn();
            $gov_enterprise_count = (int) $cmCntDb->query("SELECT COUNT(*) FROM ce_control_library WHERE control_entity_type = 'ENTERPRISE_CONTROL'")->fetchColumn();
        } else {
            $gov_enterprise_count = (int) $cmCntDb->query('SELECT COUNT(*) FROM ce_control_library')->fetchColumn();
            $gov_security_controls_count = $gov_enterprise_count;
        }
        if ($gov_control_family_enabled && table_exists('cm_control_families')) {
            $gov_control_family_count = (int) $cmCntDb->query("SELECT COUNT(*) FROM cm_control_families WHERE lifecycle_status <> 'archived'")->fetchColumn();
        }
        db_close($cmCntDb);
    }

    // Check if a new framework was submitted
    if (isset($_POST['add_framework'])) {
        $name         = get_param("POST", "framework_name", "");
        $descripiton  = get_param("POST", "framework_description", "");
        $parent       = get_param("POST", "parent", "");

        // Check if the framework name is null/empty/trimmed empty
        if (isset($name) && !trim($name)) {

            // Display an alert
            set_alert(true, "bad", $lang["FrameworkNameCantBeEmpty"]);

        // Otherwise
        } else {

            $name = trim($name);

            if (empty($_SESSION['add_new_frameworks'])) {

                // Display an alert
                set_alert(true, "bad", $lang['NoAddFrameworkPermission']);

            // Insert a new framework up to 100 chars
            } elseif (add_framework($name, $descripiton, $parent)) {

                // Display an alert
                set_alert(true, "good", $lang['FrameworkAdded']);

            } else {

                // Display an alert
                set_alert(true, "bad", $lang['FrameworkNameExist']);

            }

        }

        refresh();
        
    }

    // Check if a framework was updated
    if (isset($_POST['update_framework'])) {
        $framework_id = get_param("POST", "framework_id", "");
        $name         = get_param("POST", "framework_name", "");
        $descripiton  = get_param("POST", "framework_description", "");
        $parent       = get_param("POST", "parent", "");

        // Check if user has a permission to modify framework
        if(has_permission('modify_frameworks')) {
            if (update_framework($framework_id, $name, $descripiton, $parent)) {
                set_alert(true, "good", $lang['FrameworkUpdated']);
            }
        } else {
            set_alert(true, "bad", $lang['NoModifyFrameworkPermission']);
        }

        refresh();
    }

    // Delete if a new framework was submitted
    if (isset($_POST['delete_framework'])) {
        $value = (int)$_POST['framework_id'];

        // Verify value is an integer
        if (is_int($value)) {
            
            // If user has no permission for modify frameworks
            if (empty($_SESSION['delete_frameworks'])) {
            
                set_alert(true, "bad", $lang['NoDeleteFrameworkPermission']);
            
            // If the framework ID is 0 (ie. Unassigned Risks)
            } elseif ($value == 0) {

                // Display an alert
                set_alert(true, "bad", $lang['CantDeleteUnassignedFramework']);

            } elseif ((complianceforge_scf_extra() ? (int)get_setting('complianceforge_scf_framework_id', 0) : 0) === $value) {

                set_alert(true, "bad", $lang['CantDeleteComplianceForgeSCFFramework']);

            } else {

                // If the ucf extra is enabled
                if (ucf_extra()) {

                    // Include the ucf extra
                    require_once(realpath(__DIR__ . '/../extras/ucf/index.php'));

                    // Disable the UCF framework
                    disable_ucf_framework($value);

                }

                // If the complianceforge_scf extra is enabled
                if (complianceforge_scf_extra()) {
                    
                    // Include the ucf extra
                    require_once(realpath(__DIR__ . '/../extras/complianceforgescf/index.php'));

                    // Disable the UCF framework
                    disable_scf_frameworks($value);

                }

                // Delete the framework
                delete_frameworks($value);

                // Display an alert
                set_alert(true, "good", "An existing framework was deleted successfully.");

            }
            
        // We should never get here as we bound the variable as an int
        } else {

            // Display an alert
            set_alert(true, "bad", "The framework ID was not a valid value.  Please try again.");
            
        }

        refresh();
    }

    // Delete if a delete control was submitted
    if (isset($_POST['delete_control'])) {
        $value = (int)$_POST['control_id'];

        // If user has no permission for delete controls
        if (empty($_SESSION['delete_controls'])) {

            // Display an alert
            set_alert(true, "bad", $lang['NoDeleteControlPermission']);

        // Verify value is an integer
        } elseif (is_int($value)) {
        
            // Delete the control (GOV-CM-04: returns false when blocked by active references)
            if (delete_framework_control($value)) {
                set_alert(true, "good", "An existing control was deleted successfully.");
            }

        // We should never get here as we bound the variable as an int
        } else {

            // Display an alert
            set_alert(true, "bad", "The control ID was not a valid value.  Please try again.");

        }

        // Refresh current page
        refresh();

    }

    // If delete controls were submitted
    if (isset($_POST['delete_controls'])) {
        $control_ids = $_POST['control_ids'];

        // If user has no permission for delete controls
        if (empty($_SESSION['delete_controls'])) {

            // Display an alert
            set_alert(true, "bad", $escaper->escapeHtml($lang['NoDeleteControlPermission']));

        // Verify control ids for deleting was submitted
        } elseif (is_array($control_ids)) {

            $deleted_any = false;
            foreach ($control_ids as $control_id) {
                
                // Delete the control
                if (delete_framework_control($control_id)) {
                    $deleted_any = true;
                }

            }

            if ($deleted_any) {
                // Display an alert
                set_alert(true, "good", $escaper->escapeHtml($lang['TheSelectedControlsWereDeletedSuccessfully']));
            }
            
        // We should never get here as we bound the variable as an int
        } else {

            // Display an alert
            set_alert(true, "bad", $escaper->escapeHtml($lang['NothingControlsForDeletingWereSelected']));

        }

        // Refresh current page
        refresh();

    }

    $active_framework_count = get_frameworks_count(1);
    $inactive_framework_count = get_frameworks_count(2);
    $framework_count = $active_framework_count + $inactive_framework_count;

    $db = db_open();
    $scope_filter = get_risk_scope_filter($_SESSION['uid']);
    $stmt = $db->prepare("SELECT COUNT(id) FROM risks WHERE " . $scope_filter);
    $stmt->execute();
    $risk_count = (int)$stmt->fetchColumn();
    db_close($db);

?>
<script>
    
    // Set current mouse position
    var mouseX, mouseY;
    $(document).mousemove(function(e) {mouseX = e.pageX;mouseY = e.pageY;}).mouseover();

    $(document).ready(function() {

    <?php 
        if (customization_extra()) {
    ?>
        $('.datepicker').initAsDatePicker();
        $("select[id^='custom_field'].multiselect").multiselect({buttonWidth: '300px', enableFiltering: true, enableCaseInsensitiveFiltering: true});
    <?php 
        }
    ?>
        $('#controls-tab-content select[multiple]:not(.gov-cm-team-selectize)').multiselect({
            allSelectedText: '<?= $escaper->escapeHtml($lang['ALL']); ?>',
            enableFiltering: true,
            maxHeight: 250,
            buttonWidth: '100%',
            includeSelectAllOption: true,
            enableCaseInsensitiveFiltering: true,
            onChange: function () {
            	// mark the dropdown value 'changed' so on dropdown hide it can redraw the datatable
                this.$select.data('changed', true);
            },
            onSelectAll: function() {
            	// mark the dropdown value 'changed' so on dropdown hide it can redraw the datatable
                this.$select.data('changed', true);
            },
            onDeselectAll: function() {
            	// mark the dropdown value 'changed' so on dropdown hide it can redraw the datatable
                this.$select.data('changed', true);
            },
            onDropdownHide: function() {
            	// If the data didn't change, we have nothing to do here
            	if (!(this.$select.data('changed'))) {
            		return;
            	}

            	// reset the 'changed' flag on the select
            	this.$select.data('changed', false);

                if (this.$select.attr('id') == 'filter_by_control_framework') {
                    rebuild_filters();
                } else {
                    controlDatatable.draw();
                    if (typeof clearControlListSelection === 'function' && controlListDatatable) {
                        clearControlListSelection();
                        controlListDatatable.draw();
                    }
                }
            }
        });

        $('#risks-tab-content select[multiple]').multiselect({
            allSelectedText: '<?= $escaper->escapeHtml($lang['ALL']); ?>',
            enableFiltering: true,
            maxHeight: 250,
            buttonWidth: '100%',
            includeSelectAllOption: true,
            enableCaseInsensitiveFiltering: true,
            onChange: function () {
                this.$select.data('changed', true);
            },
            onSelectAll: function() {
                this.$select.data('changed', true);
            },
            onDeselectAll: function() {
                this.$select.data('changed', true);
            },
            onDropdownHide: function() {
                if (!(this.$select.data('changed'))) {
                    return;
                }

                this.$select.data('changed', false);
                this.$select.trigger('change');
            }
        });

        $("select[name='control_type[]']").multiselect({
        	allSelectedText: '<?= $escaper->escapeHtml($lang['ALL']); ?>',
            enableFiltering: true,
            maxHeight: 250,
            buttonWidth: '100%',
            includeSelectAllOption: true,
            enableCaseInsensitiveFiltering: true,
        });

        $("#framework--add [name=framework_description]").attr("id", "add_framework_description");
        init_minimun_editor('#add_framework_description');
        $("#framework--update [name=framework_description]").attr("id", "update_framework_description");
        init_minimun_editor('#update_framework_description');

        // Add tinymce editor to control modal
        $("#control--add [name=description]").attr("id", "add_control_description");
        init_minimun_editor('#add_control_description');
        $("#control--add [name=supplemental_guidance]").attr("id", "add_supplemental_guidance");
        init_minimun_editor('#add_supplemental_guidance');
        $("#control--update [name=description]").attr("id", "update_control_description");
        init_minimun_editor('#update_control_description');
        $("#control--update [name=supplemental_guidance]").attr("id", "update_supplemental_guidance");
        init_minimun_editor('#update_supplemental_guidance');
    });

	$(document).on('show.bs.modal', '#framework--add', function(e) {
		$.ajax({
            url: BASE_URL + '/api/governance/parent_frameworks_dropdown?status=1',
            type: 'GET',
            async: false,
            success : function (res){
                $("#framework--add .parent_frameworks_container").html(res.data.html)
            }
        });
	});

	// When yes is selected in the delete confirmation window, submit the form
    var controlsDeleteFormId = 'controls-form';
    $("body").on("click", "#delete-controls-btn", function() {
        controlsDeleteFormId = 'controls-form';
    });
    $("body").on("click", "#delete-controls-list-btn", function() {
        controlsDeleteFormId = 'controls-list-form';
    });
    $("body").on("click", "#confirm_delete_controls", function() {
    	document.getElementById(controlsDeleteFormId).submit();
    });
        
    $("body").on("click", ".framework-block--edit", function() {
    	resetForm('#framework--update form');
        var framework_id = $(this).data("id");
        $.ajax({
            url: BASE_URL + '/api/governance/framework?framework_id=' + framework_id,
            type: 'GET',
            success : function (res){
                var data = res.data;
                $.ajax({
                    url: BASE_URL + '/api/governance/selected_parent_frameworks_dropdown?child_id=' + framework_id,
                    type: 'GET',
                    success : function (res){
                        $("#framework--update .parent_frameworks_container").html(res.data.html)
                    }
                });
                $("#framework--update [name=framework_id]").val(framework_id);
                $("#framework--update [name=framework_name]").val(data.framework.name);
                $("#framework--update [name=framework_description]").val(data.framework.description);
                tinyMCE.get("update_framework_description").setContent(data.framework.description);
                if(data.framework.custom_values){
                  	var custom_values = data.framework.custom_values;
                  	for (var i=0; i<custom_values.length; i++) {
                    	var field_value = custom_values[i].value;
                    	var element = $("#framework--update [name^='custom_field[" + custom_values[i].field_id + "]']");
                        if (field_value && custom_values[i].field_type == 'multidropdown' || custom_values[i].field_type == 'user_multidropdown') {
                            element.multiselect('select', field_value);
                        } else {
                            element.val(field_value ? field_value : '');
                        }
                  	}

                }
            	$("#framework--update").modal("show");
        	}
        });
    });

    $("body").on("click", "#active-controls .checkbox-in-div input[type=checkbox]", function(){
    	// enable/disable the delete controls button based on whether there's any controls selected
		$('#delete-controls-btn').attr('disabled', $('#active-controls .checkbox-in-div input[type=checkbox]:checked').length == 0);
    });
	// Not initializing the treegrid in a static call, but rather initializing it when its tab is activated
	// because it's not initialized properly while it's in the background
    $(document).on('shown.bs.tab', 'nav a[data-bs-toggle="tab"][data-status]', function (e) {
        let status = $(this).data('status');
        $('.framework-table-'+ status).initAsFrameworkTreegrid(status, <?= has_permission('modify_frameworks') ? 'true' : 'false' ?>);
    });
</script>
<div class="row">
    <div class="col-12 mt-2">
        <div>
            <nav class="nav nav-tabs">
                <a class="nav-link active" data-bs-target="#frameworks-tab-content" data-bs-toggle="tab"><?= $escaper->escapeHtml($lang['Frameworks']); ?>(<span id="frameworks-count"><?= $framework_count ?></span>)</a>
                <a class="nav-link" data-bs-target="#controls-tab-content" data-bs-toggle="tab"><?= $escaper->escapeHtml($lang['Controls']); ?>(<span id="controls_count"><?= get_framework_controls_count() ?></span>)</a>
              <!--  <a class="nav-link" data-bs-target="#risks-tab-content" data-bs-toggle="tab"><?= $escaper->escapeHtml($lang['Risks'] ?? 'Risks'); ?>(<span id="risks_count"><?= $risk_count ?></span>)</a> -->
            </nav>
        </div>
    </div>
    <div class="col-12 tab-content my-2">
        <!--  Frameworks container Begin -->
        <div id="frameworks-tab-content" class="active tab-pane">
            <div>
                <nav class="nav nav-tabs">
                    <a class="btn btn-primary" data-bs-target="#framework--add" data-bs-toggle="modal"><i class="fa fa-plus"></i></a>
                    <a class="nav-link easyui-droppable targetarea active" data-bs-target="#active-frameworks" data-bs-toggle="tab" data-status="1" data-options = "
                            accept: '.datagrid-row.droppable.2',
                            onDragEnter:function(e,source){
                                $(this).toggleClass('highlight');
                                $('span.tree-dnd-icon').removeClass('tree-dnd-no').addClass('tree-dnd-yes');
                            },
                            onDragLeave: function(e,source){
                                $(this).toggleClass('highlight');
                                $('span.tree-dnd-icon').removeClass('tree-dnd-yes').addClass('tree-dnd-no');
                            }
                        "><?= $escaper->escapeHtml($lang['ActiveFrameworks']); ?>(<span id="active-frameworks-count"><?= $active_framework_count ?></span>)</a>
                    <a class="nav-link easyui-droppable targetarea" data-bs-target="#inactive-frameworks" data-bs-toggle="tab" data-status="2" data-options = "
                            accept: '.datagrid-row.droppable.1',
                            onDragEnter:function(e,source){
                                $(this).toggleClass('highlight');
                                $('span.tree-dnd-icon').removeClass('tree-dnd-no').addClass('tree-dnd-yes');  
                            },
                            onDragLeave: function(e,source){
                                $(this).toggleClass('highlight');
                                $('span.tree-dnd-icon').removeClass('tree-dnd-yes').addClass('tree-dnd-no');
                            }
                        "><?= $escaper->escapeHtml($lang['InactiveFrameworks']); ?>(<span id="inactive-frameworks-count"><?= $inactive_framework_count ?></span>)</a>
                </nav>
            </div>
            <div class="tab-content mt-2 card-body border">
                <div id="active-frameworks" class="active tab-pane custom-treegrid-container">
    <?php 
                    get_framework_tabs(1) 
    ?>
                </div>
                <div id="inactive-frameworks" class="tab-pane custom-treegrid-container">
    <?php 
                    get_framework_tabs(2) 
    ?>
                </div>    
            </div>
    <?php
        // If there are no frameworks
        if ($framework_count == 0) {

            // URL for the frameworks
            $url = "https://raw.githubusercontent.com/simplerisk/import-content/master/Control%20Frameworks/frameworks.xml";
        
            // Configure the proxy server if one exists
            $method = "GET";
            $header = "content-type: application/xml";
            $context = set_proxy_stream_context($method, $header);
        
            $frameworks = @file_get_contents($url, false, $context);
            $frameworks_xml = simplexml_load_string($frameworks);
    ?>
           <!-- <div class="card-body border my-2">
                <h3>No frameworks?  No problem.</h3>
                <h4>Try one of the following ways to load frameworks into SimpleRisk:</h4>
                <ol>
                    <li>Click the plus (+) icon above to manually create a new framework.</li>
                    <li><a href="../admin/register.php">Register</a> your SimpleRisk instance to download the free Secure Controls Framework (SCF) Extra and <a href="../admin/complianceforge_scf.php">select from over 200 different frameworks</a> that have been expertly mapped against over 1000 security and privacy controls.</li>
                    <li>Use the licensed <a href="../admin/content.php">Import-Export Extra</a> to instantly install any of the following frameworks or import your own:
                        <ol style="list-style-type: disc;">
        
    <?php
            // For each framework returned from GitHub
            foreach ($frameworks_xml as $framework_xml) {
    ?>
                            <li><?= $escaper->escapeHtml($framework_xml->{'name'}) ?></li>
    <?php
            }
    ?>
                        </ol>
                    </li>
                </ol>
            </div>
        --> 
    <?php
        }
    ?>
        </div>
        <!-- Frameworks container Ends -->

        <!--  Controls container Begin -->
        <div id="controls-tab-content" class="tab-pane">
            <input type="hidden" id="unassigned_label" value="<?= $escaper->escapeHtml($lang['Unassigned']);?>">
            <input type="hidden" id="existing_mappings" value="<?= $escaper->escapeHtml($lang["ExistingMappings"]);?>">
            <div class="row">
                <div class="accordion">
                    <div class="accordion-item">
                        <h2 class="accordion-header">
                            <button type="button" class="accordion-button collapsed" data-bs-toggle="collapse" data-bs-target="#filters" aria-expanded="false" aria-controls="filters">Filters</button>
                        </h2>
                        <div id="filters" class="accordion-collapse collapse">
                            <div class="accordion-body card-body">
                                <div class="row">
                                    <div class="col-4 form-group">
                                        <label><?= $escaper->escapeHtml($lang['ControlClass']); ?>:</label>
    <?php 
                                        create_multiple_dropdown("filter_by_control_class", "all", null, getAvailableControlClassList(), true, $escaper->escapeHtml($lang['Unassigned']), "-1"); 
    ?>
                                    </div>
                                    <div class="col-4 form-group">
                                        <label><?= $escaper->escapeHtml($lang['ControlPhase']); ?>:</label>
    <?php 
                                        create_multiple_dropdown("filter_by_control_phase", "all", null, getAvailableControlPhaseList(), true, $escaper->escapeHtml($lang['Unassigned']), "-1"); 
    ?>
                                    </div>
                                    <div class="col-4 form-group">
                                        <label><?= $escaper->escapeHtml($lang['ControlFamily']); ?>:</label>
    <?php 
                                        create_multiple_dropdown("filter_by_control_family", "all", null, getAvailableControlFamilyList(), true, $escaper->escapeHtml($lang['Unassigned']), "-1"); 
    ?>
                                    </div>
                                </div>
                                <div class="row">
                                    <div class="col-4 form-group">
                                        <label><?= $escaper->escapeHtml($lang['ControlOwner']); ?>:</label>
    <?php 
                                        create_multiple_dropdown("filter_by_control_owner", "all", null, getAvailableControlOwnerList(), true, $escaper->escapeHtml($lang['Unassigned']), "-1"); 
    ?>
                                    </div>
                                    <div class="col-4 form-group">
                                        <label><?= $escaper->escapeHtml($lang['ControlFramework']); ?>:</label>
    <?php 
                                        create_multiple_dropdown("filter_by_control_framework", "all", null, getAvailableControlFrameworkList(true), true, $escaper->escapeHtml($lang['Unassigned']), "-1"); 
    ?>
                                    </div>
                                    <div class="col-4 form-group">
                                        <label><?= $escaper->escapeHtml($lang['ControlPriority']); ?>:</label>
    <?php 
                                        create_multiple_dropdown("filter_by_control_priority", "all", null, getAvailableControlPriorityList(), true, $escaper->escapeHtml($lang['Unassigned']), "-1"); 
    ?>
                                    </div>
                                </div>
                                <div class="row">
                                    <div class="col-4">
                                        <label><?= $escaper->escapeHtml($lang['ControlType']); ?>:</label>
    <?php 
                                        create_multiple_dropdown("filter_by_control_type", "all", null, get_options_from_table("control_type"), true, $escaper->escapeHtml($lang['Unassigned']), "-1"); 
    ?>
                                    </div>
                                    <div class="col-4">
                                        <label><?= $escaper->escapeHtml($lang['ControlStatus']); ?>:</label>
                                        <select id="filter_by_control_status" multiple="multiple">
                                            <option selected value="1"><?= $escaper->escapeHtml($lang['Pass']);?></option>
                                            <option selected value="0"><?= $escaper->escapeHtml($lang['Fail']);?></option>
                                        </select>
                                    </div>
                                    <div class="col-4">
                                        <label><?= $escaper->escapeHtml($lang['FilterByText']); ?>:</label>
                                        <input type="text" class="form-control" id="filter_by_control_text">
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
            <div>
                <nav class="nav nav-tabs">
                    <?php if ($gov_cm_unified_enabled): ?>
                    <?php if ($gov_control_family_enabled): ?>
                    <a class="nav-link active" data-bs-target="#controls-family-view" data-bs-toggle="tab">
                        Control Family (<span id="gov_control_families_count"><?= $gov_control_family_count ?></span>)
                    </a>
                    <?php endif; ?>
                    <a class="nav-link <?= $gov_control_family_enabled ? '' : 'active' ?>" data-bs-target="#controls-security-view" data-bs-toggle="tab">
                        Security Controls (<span id="gov_security_controls_count"><?= $gov_security_controls_count ?></span>)
                    </a>
                    <a class="nav-link" data-bs-target="#controls-list-view" data-bs-toggle="tab"><?= $escaper->escapeHtml($gov_cm_unified_enabled ? 'Measures Controls' : ($lang['ManageControls'] ?? 'Manage Controls')); ?>
                        (<span id="gov_legacy_manage_count"><?= (int) get_framework_controls_count(false, $gov_uid > 0 ? $gov_uid : null) ?></span>)
                    </a>
                    <a class="nav-link" data-bs-target="#controls-enterprise-view" data-bs-toggle="tab">
                        Standard Controls (<span id="gov_enterprise_controls_count"><?= $gov_enterprise_count ?></span>)
                    </a>
                    <?php endif; ?>
                    <a class="nav-link <?= $gov_cm_unified_enabled ? '' : 'active' ?>" data-bs-target="#controls-detail-view" data-bs-toggle="tab"><?= $escaper->escapeHtml($gov_cm_unified_enabled ? 'Measures Controls (Details)' : ($lang['ControlDetailsView'] ?? 'Details')); ?></a>
                    
                    <a class="nav-link" data-bs-target="#controls-pending-approval-view" data-bs-toggle="tab">
                        <?= $escaper->escapeHtml($lang['ControlPendingApproval'] ?? 'Controls Approval'); ?>
                        (<span id="controls_pending_count"><?php
                            if (!function_exists('control_lifecycle_pending_approvals_count')) {
                                require_once realpath(__DIR__ . '/../includes/control_lifecycle.php');
                            }
                            echo (int) (function_exists('control_lifecycle_pending_approvals_count')
                                ? control_lifecycle_pending_approvals_count()
                                : 0);
                        ?></span>)
                    </a>
                </nav>
            </div>
            <div class="tab-content mt-2">
                <?php if ($gov_cm_unified_enabled): ?>
                <?php if ($gov_control_family_enabled): ?>
                <div id="controls-family-view" class="active tab-pane">
                    <?php include __DIR__ . '/includes/cm_control_family_panel.php'; ?>
                </div>
                <?php endif; ?>
                <div id="controls-security-view" class="<?= $gov_control_family_enabled ? '' : 'active ' ?>tab-pane">
                    <?php include __DIR__ . '/includes/cm_security_controls_panel.php'; ?>
                </div>
                <div id="controls-enterprise-view" class="tab-pane">
                    <?php include __DIR__ . '/includes/cm_enterprise_controls_panel.php'; ?>
                </div>
                <?php endif; ?>
                <div id="controls-detail-view" class="<?= $gov_cm_unified_enabled ? '' : 'active ' ?>tab-pane">
            <div class="card-body border">
                <!-- h4 class="mt-4 mb-4"><?= $escaper->escapeHtml($lang['Controls']); ?> <span id="controls_count"></span></h4-->
                <form action="" name="controls_form" method="POST" id="controls-form" style="margin-top: -0.5rem">
                    <input type="hidden" name="delete_controls" value="1">
            
                    <div data-sr-role="dt-settings" data-sr-target="active-controls" class="text-end" >
    <?php if ($gov_legacy_readonly) { ?>
                        <div class="alert alert-info text-start py-2 px-3 mb-2 small">
                            <strong>Read-Only Mode (LEG-DEC-03):</strong> Legacy / Imported Controls are locked for historical reference. Create or manage operational controls in the <strong>Enterprise Controls</strong> tab.
                        </div>
    <?php } else { ?>
                    <!--    <a href="import_controls.php" class="btn btn-success" title="<?= $escaper->escapeHtml($lang['ImportControls'] ?? 'Import Controls from Excel'); ?>">
                            <i class="fa fa-file-excel-o"></i> <?= $escaper->escapeHtml($lang['ImportControls'] ?? 'Import Controls'); ?>
                        </a> -->
    <?php if (!empty($_SESSION['delete_controls'])) { ?>
                        <button type="button" id="delete-controls-btn" class="btn btn-secondary" disabled data-bs-toggle="modal" data-bs-target="#controls--delete"><?= $escaper->escapeHtml($lang['DeleteSelectedControls']) ?></button>
    <?php } ?>
                        <a href="#control--add" role="button" data-bs-toggle="modal" data-bs-target="#control--add" class="btn btn-primary control--add"><?= $escaper->escapeHtml($lang['CreateControl']) ?></i></a>
    <?php } ?>
                    </div> <!-- status-tabs -->
                    <table id="active-controls" style="width:100%">
                        <thead style='display:none;'>
                            <tr>
                                <th>&nbsp;</th>
                            </tr>
                        </thead>
                        <tbody>
                        </tbody>
                    </table>
                </form>
            </div>
                </div>
                <div id="controls-list-view" class="tab-pane">
            <div class="card-body border">
                <div id="gov-lm-alert-area"></div>
                <form action="" name="controls_list_form" method="POST" id="controls-list-form">
                    <input type="hidden" name="delete_controls" value="1">
                    <div id="controls-list-selected-ids"></div>
                    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
                        <div class="flex-grow-1">
                            <h5 class="mb-0">Measures Controls (Manage)</h5>
                            <small class="text-muted">Search, filter, create, edit, and manage Legacy &amp; Imported Control Measures.</small>
                        </div>
                        <div data-sr-role="dt-settings" data-sr-target="controls-list-table" class="d-flex flex-wrap justify-content-end gap-2 ms-auto">
    <?php if ($gov_cm_unified_enabled && function_exists('rbac_can') && rbac_can($gov_uid, 'cm.catalog.manage')) { ?>
                            <a href="import_controls.php" class="btn btn-success" title="<?= $escaper->escapeHtml($lang['ImportControls'] ?? 'Import Controls from Excel'); ?>">
                            <i class="fa fa-file-excel-o"></i> <?= $escaper->escapeHtml($lang['ImportControls'] ?? 'Import Controls'); ?>
                        </a>
    <?php } ?>
    <?php if ($gov_legacy_readonly) { ?>
                            <span class="badge bg-secondary align-self-center">Read-Only Historical View</span>
    <?php } else { ?>
    <?php if (!empty($_SESSION['delete_controls'])) { ?>
                            <button type="button" id="delete-controls-list-btn" class="btn btn-secondary btn-sm" disabled data-bs-toggle="modal" data-bs-target="#controls--delete"><?= $escaper->escapeHtml($lang['DeleteSelectedControls']) ?></button>
    <?php } ?>
                            <a href="#control--add" role="button" data-bs-toggle="modal" data-bs-target="#control--add" class="btn btn-primary btn-sm control--add"><?= $escaper->escapeHtml($lang['CreateControl']) ?></a>
    <?php } ?>
                        </div>
                    </div>

                    <div class="row g-2 mb-3">
                        <div class="col-md-4">
                            <input type="search" class="form-control form-control-sm" id="filter_by_control_name"
                                placeholder="<?= $escaper->escapeHtml($lang['SearchByControlName'] ?? 'Search by ID, code, or control name…'); ?>"
                                title="<?= $escaper->escapeHtml($lang['SearchByControlName'] ?? 'Search by ID, code, or control name'); ?>"
                                autocomplete="off">
                        </div>
                        <div class="col-md-2">
                            <select id="legacy_manage_filter_owner" class="form-select form-select-sm">
                                <option value="">All Owners</option>
                                <option value="-1"><?= $escaper->escapeHtml($lang['Unassigned'] ?? 'Unassigned'); ?></option>
                                <?php
                                    $lmOwnerList = function_exists('getAvailableControlOwnerList') ? getAvailableControlOwnerList() : [];
                                    foreach ($lmOwnerList as $lmOwn) {
                                        $oid = (int) ($lmOwn['value'] ?? 0);
                                        $oname = (string) ($lmOwn['name'] ?? '');
                                        if ($oid > 0 && $oname !== '') {
                                            echo '<option value="' . $oid . '">' . $escaper->escapeHtml($oname) . '</option>';
                                        }
                                    }
                                ?>
                            </select>
                        </div>
                        <div class="col-md-2">
                            <select id="legacy_manage_filter_status" class="form-select form-select-sm">
                                <option value="">All Statuses</option>
                                <option value="1"><?= $escaper->escapeHtml($lang['Pass'] ?? 'Pass'); ?></option>
                                <option value="0"><?= $escaper->escapeHtml($lang['Fail'] ?? 'Fail'); ?></option>
                            </select>
                        </div>
                        <div class="col-md-2">
                            <select id="legacy_manage_filter_origin" class="form-select form-select-sm">
                                <option value="">All Sources</option>
                                <option value="cm_import_v2">Imported (CM V2)</option>
                                <option value="legacy">Legacy / Manual</option>
                            </select>
                        </div>
                        <div class="col-md-2">
                            <button type="button" id="legacy_manage_refresh_btn" class="btn btn-secondary btn-sm w-100">
                                <i class="fa fa-sync"></i> Refresh
                            </button>
                        </div>
                    </div>

                    <div class="table-responsive">
                    <table id="controls-list-table" class="table table-striped table-bordered table-sm align-middle" style="width:100%">
                        <thead class="table-light">
                            <tr>
    <?php if (!$gov_legacy_readonly && !empty($_SESSION['delete_controls'])) { ?>
                                <th style="width:1%;white-space:nowrap;"><input type="checkbox" class="form-check-input controls-list-select-all" title="<?= $escaper->escapeHtml($lang['CheckAll'] ?? 'Check all'); ?>"></th>
    <?php } else { ?>
                                <th style="width:1%;white-space:nowrap;">&nbsp;</th>
    <?php } ?>
                                <th class="text-nowrap" style="width:1%;white-space:nowrap;">ID / Code</th>
                                <th><?= $escaper->escapeHtml($lang['ControlName'] ?? 'Control Name'); ?></th>
                                <th class="text-center text-nowrap" style="width:1%;white-space:nowrap;"><?= $escaper->escapeHtml($lang['CEDesignDE'] ?? 'DE'); ?></th>
                                <th class="text-nowrap" style="width:1%;white-space:nowrap;"><?= $escaper->escapeHtml($lang['ControlOwner'] ?? 'Control Owner'); ?></th>
                                <th class="text-center text-nowrap" style="width:1%;white-space:nowrap;"><?= $escaper->escapeHtml($lang['ControlStatus'] ?? 'Status'); ?></th>
                                <th class="text-nowrap" style="width:1%;white-space:nowrap;"><?= $escaper->escapeHtml($lang['Actions'] ?? 'Actions'); ?></th>
                            </tr>
                        </thead>
                        <tbody></tbody>
                    </table>
                    </div>
                </form>
            </div>
            <?php if ($gov_cm_unified_enabled): ?>
                <?php include __DIR__ . '/includes/cm_legacy_manage_panel.php'; ?>
            <?php endif; ?>
                </div>
                <div id="controls-pending-approval-view" class="tab-pane">
            <div class="card-body border">
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
                    <div>
                        <div class="fw-semibold"><?= $escaper->escapeHtml($lang['ControlPendingApproval'] ?? 'Control Pending Approval'); ?></div>
                        <div class="text-muted small"><?= $escaper->escapeHtml($lang['ControlPendingApprovalHelp'] ?? 'Review and approve controls created via Quick Create from Mitigation or Target Risk.'); ?></div>
                    </div>
                    <div class="input-group" style="max-width: 22rem;">
                        <span class="input-group-text"><i class="fa fa-search" aria-hidden="true"></i></span>
                        <input type="search" class="form-control" id="filter_by_pending_control_name"
                            placeholder="<?= $escaper->escapeHtml($lang['SearchByControlName'] ?? 'Search by control name…'); ?>"
                            autocomplete="off">
                    </div>
                </div>
                <div class="table-responsive">
                    <table id="controls-pending-approval-table" class="table table-striped" style="width:100%">
                        <thead>
                            <tr>
                                <th><?= $escaper->escapeHtml($lang['ControlName'] ?? 'Control Name'); ?></th>
                                <th><?= $escaper->escapeHtml($lang['CEDesignDE'] ?? 'DE'); ?></th>
                                <th><?= $escaper->escapeHtml($lang['ControlOwner'] ?? 'Control Owner'); ?></th>
                                <th><?= $escaper->escapeHtml($lang['ControlClass'] ?? 'Control Class'); ?></th>
                                <th><?= $escaper->escapeHtml($lang['Source'] ?? 'Source'); ?></th>
                                <th><?= $escaper->escapeHtml($lang['ControlLifecycleCompleteness'] ?? 'Completeness'); ?></th>
                                <th><?= $escaper->escapeHtml($lang['Description'] ?? 'Description'); ?></th>
                                <th><?= $escaper->escapeHtml($lang['Approver'] ?? 'Approver'); ?></th>
                                <th><?= $escaper->escapeHtml($lang['Actions'] ?? 'Actions'); ?></th>
                            </tr>
                        </thead>
                        <tbody></tbody>
                    </table>
                </div>
            </div>
                </div>
            </div>
        </div>
        <!-- Controls container Ends -->

        <!-- Risks container Begin 
        <div id="risks-tab-content" class="tab-pane">
            <div class="row">
                <div class="accordion">
                    <div class="accordion-item">
                        <h2 class="accordion-header">
                            <button class="accordion-button" data-bs-toggle="collapse" data-bs-target="#risk-filters">Filters</button>
                        </h2>
                        <div id="risk-filters" class="accordion-collapse collapse show">
                            <div class="accordion-body card-body">
                                <div class="row">
                                    <div class="col-4 form-group">
                                        <label><?= $escaper->escapeHtml($lang['Status'] ?? 'Status'); ?>:</label>
<?php
                                        create_multiple_dropdown("filter_by_risk_status", null, null, get_governance_risk_status_options(), false);
?>
                                    </div>
                                    <div class="col-4 form-group">
                                        <label><?= $escaper->escapeHtml($lang['Team'] ?? 'Team'); ?>:</label>
<?php
                                        create_multiple_dropdown("filter_by_risk_team", null, null, get_governance_team_options(), false);
?>
                                    </div>
                                    <div class="col-4 form-group">
                                        <label><?= $escaper->escapeHtml($lang['Owner'] ?? 'Owner'); ?>:</label>
<?php
                                        create_multiple_dropdown("filter_by_risk_owner", null, null, get_governance_owner_options(), false);
?>
                                    </div>
                                </div>
                                <div class="row">
                                    <div class="col-4 form-group">
                                        <label><?= $escaper->escapeHtml($lang['CurrentRisk'] ?? 'Current Risk'); ?> (min):</label>
                                        <input type="number" step="0.01" class="form-control" id="filter_by_current_score_min">
                                    </div>
                                    <div class="col-4 form-group">
                                        <label><?= $escaper->escapeHtml($lang['CurrentRisk'] ?? 'Current Risk'); ?> (max):</label>
                                        <input type="number" step="0.01" class="form-control" id="filter_by_current_score_max">
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
            <div class="card-body border mt-2">
                <div data-sr-role="dt-settings" data-sr-target="governance-risks" class="text-end">
                    <a href="import_risks.php" class="btn btn-success" title="<?= $escaper->escapeHtml($lang['ImportRisks'] ?? 'Import Risks from Excel'); ?>">
                        <i class="fa fa-file-excel-o"></i> <?= $escaper->escapeHtml($lang['ImportRisks'] ?? 'Import Risks'); ?>
                    </a>
                </div>

                <table id="governance-risks" class="table table-striped" style="width:100%">
                    <thead>
                        <tr>
                            <th><?= $escaper->escapeHtml($lang['ID'] ?? 'ID'); ?></th>
                            <th><?= $escaper->escapeHtml($lang['Subject'] ?? 'Subject'); ?></th>
                            <th><?= $escaper->escapeHtml($lang['Status'] ?? 'Status'); ?></th>
                            <th><?= $escaper->escapeHtml($lang['Team'] ?? 'Team'); ?></th>
                            <th><?= $escaper->escapeHtml($lang['Owner'] ?? 'Owner'); ?></th>
                            <th><?= $escaper->escapeHtml($lang['InherentRisk'] ?? 'Inherent Risk'); ?></th>
                            <th><?= $escaper->escapeHtml($lang['CurrentRisk'] ?? 'Current Risk'); ?></th>
                            <th><?= $escaper->escapeHtml($lang['TargetRisk'] ?? 'Target Risk'); ?></th>
                            <th><?= $escaper->escapeHtml($lang['SubmissionDate'] ?? 'Submission Date'); ?></th>
                        </tr>
                    </thead>
                    <tbody></tbody>
                </table>
            </div>
        </div>
        Risks container Ends -->
    </div>
</div>

<!-- MODEL WINDOW FOR ADDING FRAMEWORK -->
<div class="modal fade" id="framework--add" tabindex="-1" aria-labelledby="framework--add" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-scrollable modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title"><?= $escaper->escapeHtml($lang['NewFramework']); ?></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <form id="framework-create-form" action="#" method="post" autocomplete="off">
    <?php 
                    display_add_framework();
    ?>
                </form>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal"><?= $escaper->escapeHtml($lang['Cancel']); ?></button>
                <button type="submit" form="framework-create-form" name="add_framework" class="btn btn-submit"><?= $escaper->escapeHtml($lang['Add']); ?></button>
            </div>
        </div>
    </div>    
</div>

<!-- MODEL WINDOW FOR EDITING FRAMEWORK -->
<div class="modal fade" id="framework--update" tabindex="-1" aria-labelledby="framework--update" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-scrollable modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h4 class="modal-title"><?= $escaper->escapeHtml($lang['EditFramework']); ?></h4>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <form id="framework-update-form" action="#" method="post" autocomplete="off">
                    <input type="hidden" class="framework_id" name="framework_id" value="" /> 
    <?php 
                    display_add_framework();
    ?>
                </form>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal"><?= $escaper->escapeHtml($lang['Cancel']); ?></button>
                <button type="submit" form="framework-update-form" name="update_framework" class="btn btn-submit"><?= $escaper->escapeHtml($lang['Update']); ?></button>
            </div>
        </div>
    </div>
</div>

<!-- MODEL WINDOW FOR FRAMEWORK DELETE CONFIRM -->
<div class="modal fade" id="framework--delete" tabindex="-1" aria-labelledby="framework--delete" aria-hidden="true">
    <div class="modal-dialog modal-md modal-dialog-centered modal-dark">
        <div class="modal-content">
            <form class="" id="framework-delete-form" action="" method="post">
                <input type="hidden" class="delete-id" name="framework_id" value="" />
                <div class="modal-body">
                    <div class="form-group text-center message-container">
                        <label class="message"><?= $escaper->escapeHtml($lang['AreYouSureYouWantToDeleteThisFramework']); ?></label>
                    </div>
                    <div class="form-group text-center project-delete-actions">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal" aria-hidden="true"><?= $escaper->escapeHtml($lang['Cancel']); ?></button>
                        <button type="submit" name="delete_framework" class="delete_project btn btn-submit"><?= $escaper->escapeHtml($lang['Yes']); ?></button>
                    </div>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- MODEL WINDOW FOR CONTROL DELETE CONFIRM -->
<div class="modal fade" id="control--delete" tabindex="-1" aria-labelledby="control--delete" aria-hidden="true">
    <div class="modal-dialog modal-md modal-dialog-centered modal-dark">
        <div class="modal-content">
            <form class="" id="control--delete-form" action="" method="post">
                <input type="hidden" class="delete-id" name="control_id" value="" />
                <div class="modal-body">
                    <div class="form-group text-center">
                        <label for=""><?= $escaper->escapeHtml($lang['AreYouSureYouWantToDeleteThisControl']); ?></label>
                    </div>
                    <div class="form-group text-center control-delete-actions">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal" aria-hidden="true"><?= $escaper->escapeHtml($lang['Cancel']); ?></button>
                        <button type="submit" name="delete_control" form="control--delete-form" class="delete_control btn btn-submit"><?= $escaper->escapeHtml($lang['Yes']); ?></button>
                    </div>
                </div>
            </form>
        </div>
    </div>
</div>

<div class="modal fade" id="controls--delete" tabindex="-1" aria-labelledby="controls--delete" aria-hidden="true">
    <div class="modal-dialog modal-md modal-dialog-centered modal-dark">
        <div class="modal-content">
            <div class="modal-body">
                <div class="form-group text-center">
                    <label for=""><?= $escaper->escapeHtml($lang['AreYouSureYouWantToDeleteTheSelectedControls']); ?></label>
                </div>
                <div class="form-group text-center control-delete-actions">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal" aria-hidden="true"><?= $escaper->escapeHtml($lang['Cancel']); ?></button>
                    <button type="button" id="confirm_delete_controls" class="delete_control btn btn-submit"><?= $escaper->escapeHtml($lang['Yes']); ?></button>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- MODEL WINDOW FOR ADDING CONTROL -->
<div class="modal fade" id="control--add" tabindex="-1" aria-labelledby="control--add" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-scrollable modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title"><?= $escaper->escapeHtml($lang['NewControl']); ?></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <form class="control-edit" id="add-control-form" action="#controls-tab" method="post" autocomplete="off" novalidate>
                <div class="modal-body">
    <?php 
                    display_add_control('add');
    ?>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal" aria-hidden="true"><?= $escaper->escapeHtml($lang['Cancel']); ?></button>
                    <button type="submit" id="add_control" class="btn btn-submit"><?= $escaper->escapeHtml($lang['Add']); ?></button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- MODEL WINDOW FOR UPDATING CONTROL -->
<div class="modal fade" id="control--update" tabindex="-1" aria-labelledby="control--update" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-scrollable modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h4 class="modal-title"><?= $escaper->escapeHtml($lang['EditControl']); ?></h4>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <form class="control-edit" id="update-control-form" action="#controls-tab" method="post" autocomplete="off" novalidate>
                <div class="modal-body">
                    <div id="control-update-feedback" class="alert d-none mb-3 py-2" role="alert"></div>
                    <input type="hidden" class="control_id" name="control_id" value="">
                    <input type="hidden" name="force_overwrite" id="force_overwrite_update" value="0" />
                    <div class="control-edit-status-row d-flex flex-nowrap align-items-center gap-2 border rounded px-2 py-1 mb-3 bg-light small" style="min-height:2rem;">
                        <div id="de_impact_warning" class="d-none text-truncate flex-grow-1 mb-0" style="min-width:0;"></div>
                        <div id="control-lifecycle-governance-badge" class="control-lifecycle-governance-mount text-nowrap flex-shrink-0 ms-auto"></div>
                    </div>
    <?php 
                    display_add_control('update');
    ?>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal" aria-hidden="true"><?= $escaper->escapeHtml($lang['Cancel']); ?></button>
                    <button type="button" id="approve_control" class="btn btn-primary d-none"><?= $escaper->escapeHtml($lang['Approve'] ?? 'Approve'); ?></button>
                    <button type="button" id="update_control" class="btn btn-submit"><?= $escaper->escapeHtml($lang['Update']); ?></button>
                </div>
            </form>
        </div>
    </div>
</div>

<div id="add_mapping_row" class="hide">
    <table>
        <tr>
            <td>
    <?php 
                create_dropdown("frameworks", NULL,"map_framework_id[]", true, false, false, "required title='{$escaper->escapeHtml($lang['Framework'])}'"); 
    ?>
            </td>
            <td>
                <input type="text" name="reference_name[]" value="" class="form-control" maxlength="100" required title="<?= $escaper->escapeHtml($lang["Control"]);?>">
            </td>
            <td class="text-center">
                <a href="javascript:void(0);" class="control-block--delete-mapping" title="<?= $escaper->escapeHtml($lang["Delete"]);?>"><i class="fa fa-trash"></i></a>
            </td>
        </tr>
    </table>
</div>
<div id="add_asset_row" class="hide">
    <table>
        <tr>
            <td>
    <?php 
                create_dropdown("control_maturity", "", "asset_maturity[]", true, false, false, "required title='{$escaper->escapeHtml($lang['CurrentMaturity'])}'"); 
    ?>
            </td>
            <td>
                <select class="assets-asset-groups-select" name="assets_asset_groups[]" multiple placeholder="<?= htmlspecialchars($lang['AffectedAssetsWidgetPlaceholder'] ?? '', ENT_QUOTES, 'UTF-8');?>" required title="<?= htmlspecialchars($lang["Asset"] ?? '', ENT_QUOTES, 'UTF-8');?>"></select>
            </td>
            <td class="text-center">
                <a href="javascript:void(0);" class="control-block--delete-asset" title="<?= $escaper->escapeHtml($lang["Delete"]);?>"><i class="fa fa-trash"></i></a>
            </td>
        </tr>
    </table>
</div>
<script>
    <?php prevent_form_double_submit_script(['framework-delete-form', 'control--delete-form']); ?>
</script>
<script>
  // P3.1/P3.2 — DE UI i18n strings
  window.GOV_DE_LANG = {
    deRequired: <?= json_encode($lang['DesignEffectivenessRequired'] ?? 'Design Effectiveness (DE) is required.', JSON_UNESCAPED_UNICODE) ?>,
    deQualVeryWeak: <?= json_encode($lang['DEVeryWeakDesign'] ?? 'Very Weak Design', JSON_UNESCAPED_UNICODE) ?>,
    deQualWeak: <?= json_encode($lang['DEWeakDesign'] ?? 'Weak Design', JSON_UNESCAPED_UNICODE) ?>,
    deQualModerate: <?= json_encode($lang['DEModerateDesign'] ?? 'Moderate Design', JSON_UNESCAPED_UNICODE) ?>,
    deQualStrong: <?= json_encode($lang['DEStrongDesign'] ?? 'Strong Design', JSON_UNESCAPED_UNICODE) ?>,
    deQualVeryStrong: <?= json_encode($lang['DEVeryStrongDesign'] ?? 'Very Strong Design', JSON_UNESCAPED_UNICODE) ?>,
    deReuseWarn: <?= json_encode($lang['DEReuseWarningFormat'] ?? 'This control is used in %d risks. Updating Design Effectiveness (DE) will affect all associated risks.', JSON_UNESCAPED_UNICODE) ?>,
    deReuseHighImpact: <?= json_encode($lang['DEReuseHighImpactFormat'] ?? '⚠ High Impact Change: This control is used in %d risks. Updating Design Effectiveness (DE) will affect all of them.', JSON_UNESCAPED_UNICODE) ?>,
    deConfirmFormat: <?= json_encode($lang['DEHighImpactConfirmFormat'] ?? 'This change will affect %d risks. Continue?', JSON_UNESCAPED_UNICODE) ?>,
    controlDescriptionRequired: <?= json_encode($lang['ControlDescriptionRequired'] ?? 'Control Description is required.', JSON_UNESCAPED_UNICODE) ?>,
    controlOwnerRequired: <?= json_encode($lang['ControlOwnerRequired'] ?? 'Control Owner is required.', JSON_UNESCAPED_UNICODE) ?>,
  };
</script>
<?php
    // Render the footer of the page. Please don't put code after this part.
    render_footer();
?>