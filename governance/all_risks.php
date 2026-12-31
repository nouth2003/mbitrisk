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
        $('#controls-tab-content select[multiple]').multiselect({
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
    $("body").on("click", "#confirm_delete_controls", function() {
    	document.controls_form.submit();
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

        <!-- Risks container Begin -->
        <div id="risks-tab-content" class="active tab-pane">
            <div class="row">
                <div class="accordion">
                    <div class="accordion-item">
                        <h2 class="accordion-header">
                            <button class="accordion-button" type="button"
                                    data-bs-toggle="collapse"
                                    data-bs-target="#risk-filters"
                                    aria-expanded="true"
                                    aria-controls="risk-filters">
                                    Filters (All risks: <span id="risks_count"><?= htmlspecialchars($risk_count, ENT_QUOTES, 'UTF-8') ?></span>)
                            </button>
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
                            </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
            <div class="card-body border mt-2">
                <div data-sr-role="dt-settings" data-sr-target="governance-risks" class="text-end">
                    <a href="import_risks_new.php" target="_top" class="btn btn-success" title="<?= $escaper->escapeHtml($lang['ImportRisks'] ?? 'Import Risks from Excel'); ?>">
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
        <!-- Risks container Ends -->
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
            <div class="modal-body">
                <form class="control-edit" id="add-control-form" action="#controls-tab" method="post" autocomplete="off">
    <?php 
                    display_add_control('add');
    ?>
                </form>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal" aria-hidden="true"><?= $escaper->escapeHtml($lang['Cancel']); ?></button>
                <button type="submit" id="add_control" form="add-control-form" class="btn btn-submit"><?= $escaper->escapeHtml($lang['Add']); ?></button>
            </div>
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
            <div class="modal-body">
                <form class="control-edit" id="update-control-form" action="#controls-tab" method="post" autocomplete="off">
                    <input type="hidden" class="control_id" name="control_id" value="">
                    <input type="hidden" name="force_overwrite" id="force_overwrite_update" value="0" />
                    <div class="control-edit-status-row d-flex flex-nowrap align-items-center gap-2 border rounded px-2 py-1 mb-3 bg-light small" style="min-height:2rem;">
                        <div id="de_impact_warning" class="d-none text-truncate flex-grow-1 mb-0" style="min-width:0;"></div>
                        <div id="control-lifecycle-governance-badge" class="control-lifecycle-governance-mount text-nowrap flex-shrink-0 ms-auto"></div>
                    </div>
    <?php 
                    display_add_control('update');
    ?>
                </form>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal" aria-hidden="true"><?= $escaper->escapeHtml($lang['Cancel']); ?></button>
                <button type="submit" id="update_control" form="update-control-form" class="btn btn-submit"><?= $escaper->escapeHtml($lang['Update']); ?></button>
            </div>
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