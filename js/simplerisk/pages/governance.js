$.fn.extend({
	initAsFrameworkTreegrid: function(status, editable) {
		// Can't initialize it twice
		if (this.data('initialized')) {
			return;
		}

		let tabs = this.parents('.tab-pane');
		let activeTabs = this.parents('.tab-pane.active');

		// Can't initialize if not all of the parent tabs(if there's any) active
		// because the treegrid doesn't properly initialize in the background
		if (tabs.length != activeTabs.length) {
			return;
		}

        this.treegrid({
            dropAccept:status == 2 ? 'nope' : '',
            animate: true,
            collapsible: false,
            fitColumns: true,
            url: BASE_URL + '/api/v2/governance/frameworks/treegrid?status=' + status,
            method: 'get',
            async: false,
            idField: 'value',
            treeField: 'name',
            scrollbarSize: 0,
            onLoadSuccess: function(row, data){
				if (editable) {
                	$(this).treegrid('enableDnd', row?row.value:null);
                }
    			if (status==1) {
                    $('#active-frameworks-count').html(data.totalCount);
                    // $('#frameworks-count').html(data.totalCount + parseInt($('#inactive-frameworks-count').html()));
                    // Add the status as a class so the tab headers can decide whether to accept the drop or not
                    // it's to be able to only accept drops that 'make sense' meaning no drops with the status the
                    // framework already has
                    $('#active-frameworks .datagrid-row.droppable').addClass(''+status);
			    } else {
                    $('#inactive-frameworks-count').html(data.totalCount);
                    // $('#frameworks-count').html(data.totalCount + parseInt($('#active-frameworks-count').html()));
                    // Add the status as a class so the tab headers can decide whether to accept the drop or not
                    // it's to be able to only accept drops that 'make sense' meaning no drops with the status the
                    // framework already has
                    $('#inactive-frameworks .datagrid-row.droppable').addClass(''+status);
		    	}
		    	
                //fixTreeGridCollapsableColumn();
            },
            onStopDrag: function(row){
                var tag = document.elementFromPoint(mouseX - window.pageXOffset, mouseY - window.pageYOffset);
                
                if($(tag).hasClass('nav-link')){
                    var data_status = $(tag).data('status');
                    if (data_status == status) { // Don't accept dropping a framework on its current status' tab
                        return;
                    }

                    var framework_id = row.value;
                    $.ajax({
                        url: BASE_URL + '/api/governance/update_framework_status',
                        type: 'POST',
                        data: {framework_id : framework_id, status:data_status},
                        success : function (data){
                            setTimeout(function(){
                                location.reload();
                            }, 100)
                        },
                        error: function(xhr,status,error){
                            if(!retryCSRF(xhr, this))
                            {
                            }
                        }
                    });
                }
            },
            onBeforeDrop: function(targetRow, sourceRow,point){
                // Don't let it drop 'between' the rows as it's confusing
                return point=='append';
            },
            onDrop: function(targetRow, sourceRow){
                var parent = targetRow ? targetRow.value : 0;
                var framework_id = sourceRow.value;
                  $.ajax({
                    url: BASE_URL + '/api/governance/update_framework_parent',
                    type: 'POST',
                    data: {parent : parent, framework_id:framework_id},
                    success: function(data){
                        if(data.status_message){
                            showAlertsFromArray(data.status_message);
                        }
                        $('.framework-table-' + status).treegrid('reload');
                    },
                    error: function(xhr,status,error) {
                        if(!retryCSRF(xhr, this)) {
                            if(xhr.responseJSON && xhr.responseJSON.status_message){
                                showAlertsFromArray(xhr.responseJSON.status_message);
                                setTimeout(function(){
                                    location.reload();
                                }, 100);
                            }
                        }
                    }
                });
            }
        });
        $(this).data('initialized', true);
	},

    initAsDocumentProgramTreegrid: function(type=false) {

        // Can't initialize it twice
        if (this.data('initialized')) {
            this.treegrid("resize");
            return;
        }

        let tabs = this.parents('.tab-pane');
        let activeTabs = this.parents('.tab-pane.active');

        // Can't initialize if not all of the parent tabs(if there's any) active
        // because the treegrid doesn't properly initialize in the background
        if (tabs.length != activeTabs.length) {
            return;
        }

        let _this = this;
        
        this.treegrid({
            iconCls: 'icon-ok',
            animate: true,
            collapsible: false,
            fitColumns: true,
            url: BASE_URL + (type === 'document-hierarchy' ? '/api/governance/documents?type=' : `/api/governance/tabular_documents?type=${type}`),
            method: 'get',
            idField: 'id',
            treeField: 'document_name',
            remoteFilter: true,
            scrollbarSize: 0,
            onResize: function() {
                // After rendering the datagrid filter head row, reduce the editable filter inputs' width by 30px
                // so that could make the datagrid table filter head row have the same width as the datagrid table body
                $('.datagrid-htable .datagrid-filter-row .datagrid-filter', this).each((i, e) => {
                    $(e).css('width', (parseInt($(e).css('width'))-30) + 'px');
                });
            },
            onLoadSuccess: function(){
                // Run the resize logic when the data is loaded
                $(_this).treegrid('resize');
            },
            onCollapse: function() {
                // Run the resize logic when the data is loaded
                $(_this).treegrid('resize');
            },
            onExpand: function() {
                // Run the resize logic when the data is loaded
                $(_this).treegrid('resize');
            },
        }).treegrid('enableFilter', [{
            field:'actions',
            type:'label'
        }]);

        $(this).data('initialized', true);
    },
    
    initAsExceptionTreegrid: function(type=false) {
        // Can't initialize it twice
        if (this.data('initialized')) {
            this.treegrid("resize");
            return;
        }

        let tabs = this.parents('.tab-pane');
        let activeTabs = this.parents('.tab-pane.active');

        // Can't initialize if not all of the parent tabs(if there's any) active
        // because the treegrid doesn't properly initialize in the background
        if (tabs.length != activeTabs.length) {
            return;
        }

        this.treegrid({
            iconCls: 'icon-ok',
            animate: false,
            fitColumns: true,
            nowrap: true,
            url: BASE_URL + `/api/exceptions/tree?type=${type}`,
            method: 'get',
            idField: 'value',
            treeField: 'name',
            scrollbarSize: 0,
            loadFilter: function(data, parentId) {
                return data.data;
            },
            onLoadSuccess: function(row, data){
                fixTreeGridCollapsableColumn();
                // Refresh exception counts in the tabs
                var totalCount = 0;
                if((data && data.length))
                {
                    for(var i = 0; i < data.length; i++)
                    {
                        var parent = data[i];
                        if((parent.children && parent.children.length))
                        {
                            totalCount += parent.children.length;
                        }
                    }
                }
                
                $(`#${type}-exceptions-count`).text(totalCount);

                if (typeof wireActionButtons === 'function') {
                    wireActionButtons(type);
                }
            }
        });

        $(this).data('initialized', true);
    },
});



var controlDatatable;
var controlDatatableInitialized = false;
var controlListDatatable;
var controlListDatatableInitialized = false;
var controlPendingDatatableInitialized = false;
var controlListSelectAllLoading = false;
var controlPendingDatatable;
var controlPendingDatatableInitialized = false;

function getControlListFilterPayload(d) {
    d.control_class = $("#filter_by_control_class").val();
    d.control_phase = $("#filter_by_control_phase").val();
    d.control_family = $("#filter_by_control_family").val();
    var inlineOwner = $("#legacy_manage_filter_owner").val();
    d.control_owner = (inlineOwner !== undefined && inlineOwner !== '') ? [inlineOwner] : $("#filter_by_control_owner").val();
    d.control_framework = $("#filter_by_control_framework").val();
    d.control_priority = $("#filter_by_control_priority").val();
    d.control_type = $("#filter_by_control_type").val();
    var inlineStatus = $("#legacy_manage_filter_status").val();
    d.control_status = (inlineStatus !== undefined && inlineStatus !== '') ? [inlineStatus] : $("#filter_by_control_status").val();
    d.control_text = $("#filter_by_control_text").val();
    d.control_name = $("#filter_by_control_name").val();
    d.control_origin = $("#legacy_manage_filter_origin").val() || '';
    return d;
}

function setControlListSelectedId(controlId, selected) {
    var id = String(controlId);
    var $container = $('#controls-list-selected-ids');
    var $existing = $container.find('input[data-control-id="' + id + '"]');
    if (selected) {
        if (!$existing.length) {
            $container.append(
                $('<input>', {
                    type: 'hidden',
                    name: 'control_ids[]',
                    value: id,
                    'data-control-id': id
                })
            );
        }
    } else {
        $existing.remove();
    }
}

function clearControlListSelection() {
    $('#controls-list-selected-ids').empty();
    $('#controls-list-table tbody .control-list-checkbox').prop('checked', false);
    $('#controls-list-table thead .controls-list-select-all').prop({ checked: false, indeterminate: false });
    syncControlsListDeleteButton();
}

function syncControlsListDeleteButton() {
    var selectedCount = $('#controls-list-selected-ids input').length;
    if ($('#delete-controls-list-btn').length) {
        $('#delete-controls-list-btn').prop('disabled', selectedCount === 0);
    }

    if (!controlListDatatable) {
        return;
    }

    var pageInfo;
    try {
        pageInfo = controlListDatatable.page.info();
    } catch (e) {
        return;
    }

    var totalFiltered = pageInfo.recordsDisplay || 0;
    var allSelected = totalFiltered > 0 && selectedCount === totalFiltered;
    var someSelected = selectedCount > 0 && selectedCount < totalFiltered;
    $('#controls-list-table thead .controls-list-select-all').each(function () {
        $(this).prop('checked', allSelected);
        this.indeterminate = someSelected;
    });
}

function restoreControlListRowChecks() {
    $('#controls-list-table tbody .control-list-checkbox').each(function () {
        var id = String($(this).val());
        $(this).prop('checked', $('#controls-list-selected-ids input[data-control-id="' + id + '"]').length > 0);
    });
    syncControlsListDeleteButton();
}

function bindControlListSelectionEvents() {
    if ($('#controls-list-table').data('selection-bound')) {
        return;
    }

    $('#controls-list-table').on('change', 'thead .controls-list-select-all', function () {
        var $header = $(this);
        var checked = $header.prop('checked');

        if (!checked) {
            clearControlListSelection();
            return;
        }

        $('#controls-list-table tbody .control-list-checkbox').each(function () {
            $(this).prop('checked', true);
            setControlListSelectedId($(this).val(), true);
        });
        syncControlsListDeleteButton();

        if (!controlListDatatable || controlListSelectAllLoading) {
            return;
        }

        var pageInfo = controlListDatatable.page.info();
        if (pageInfo.recordsDisplay <= $('#controls-list-table tbody .control-list-checkbox').length) {
            return;
        }

        controlListSelectAllLoading = true;
        var selectAllPayload = getControlListFilterPayload({
            draw: 1,
            start: 0,
            length: -1,
            columns: [],
            order: [],
            search: { value: '', regex: false }
        });

        $.ajax({
            url: BASE_URL + '/api/datatable/framework_controls_list',
            type: 'POST',
            data: selectAllPayload,
            success: function (res) {
                if (!$('#controls-list-table thead .controls-list-select-all').first().prop('checked')) {
                    return;
                }
                $('#controls-list-selected-ids').empty();
                if (res && res.data) {
                    res.data.forEach(function (row) {
                        if (row[0]) {
                            setControlListSelectedId(row[0], true);
                        }
                    });
                }
                restoreControlListRowChecks();
            },
            complete: function () {
                controlListSelectAllLoading = false;
            },
            error: function (xhr) {
                retryCSRF(xhr, this);
                clearControlListSelection();
            }
        });
    });

    $('#controls-list-table').on('change', 'tbody .control-list-checkbox', function () {
        setControlListSelectedId($(this).val(), $(this).prop('checked'));
        syncControlsListDeleteButton();
    });

    $('#controls-list-table').data('selection-bound', true);
}
jQuery(document).ready(function($){

    var controlObject = {


        init : function(){
            this.bindEvents();
        },

        bindEvents : function(){

          var self = this;

          $(document).on('click', '.document--delete', function(event) {
            event.preventDefault();
            var document_id = $(this).data('id');
            var version = $(this).data('version');
            var document_type = $(this).data('type');
            var modal = $('#document-delete-modal');
            $('.document_id', modal).val(document_id);
            $('.version', modal).val(version);
            $('.document_type', modal).val(document_type);
            $(modal).modal('show');
          });

          $(document).on('click', '.framework-block--delete', function(event) {
            event.preventDefault();
            //$(this).parents('.framework-block').fadeOut('400').delay('500').remove();
            var framework_id = $(this).attr('data-id');
            var modal = $('#framework--delete');
            $('.delete-id', modal).val(framework_id);
            $(modal).modal('show');
          });

          $(document).on('click', '.control-block--delete', function(event) {
            event.preventDefault();
            var control_id = $(this).attr('data-id');
            var modal = $('#control--delete');
            $('.delete-id', modal).val(control_id);
            $(modal).modal('show');
          });

          $(document).on('click', '.control-block--edit', function(event) {

            event.preventDefault();
            resetForm('#control--update form');
            var control_id  = $(this).attr('data-id');
            var pendingApproval = $(this).attr('data-pending-approval') === '1';
            var modal = $('#control--update');
            modal.data('pending-approval', pendingApproval ? 1 : 0);
            $.ajax({
                url: BASE_URL + '/api/governance/control?control_id=' + control_id,
                type: 'GET',
                dataType: 'json',
                success : function (res){
                    try {
                        if (!res || !res.data || !res.data.control) {
                            throw new Error('Invalid control response.');
                        }
                        populateControlEditForm(modal, control_id, res.data);
                    } catch (err) {
                        console.error('control edit populate failed', err);
                        showAlertsFromArray([{type: 'bad', message: err.message || 'Failed to load control.'}]);
                    }
                    resetControlFormTabs(modal);
                    modal.modal('show');
                },
                error: function (xhr) {
                    retryCSRF(xhr, this);
                    if (xhr.responseJSON && xhr.responseJSON.status_message) {
                        showAlertsFromArray(xhr.responseJSON.status_message);
                    }
                }
            });
          });
          
          $(document).on('click', '.control-block--clone', function(event) {
            event.preventDefault();
			resetForm('#control--add form');
            var control_id  = $(this).attr('data-id');
            var modal = $('#control--add');
            $.ajax({
                url: BASE_URL + '/api/governance/control?control_id=' + control_id,
                type: 'GET',
                dataType: 'json',
                success : function (res){
                    var data = res.data;
                    var control = data.control;

                    $('[name=short_name]', modal).val(control.short_name);
                    $('[name=long_name]', modal).val(control.long_name);
                    $('[name=description]', modal).val(control.description);
                    $('[name=supplemental_guidance]', modal).val(control.supplemental_guidance);
                    $('[name=control_class]', modal).val(Number(control.control_class) ? control.control_class : "");
                    $('[name=control_phase]', modal).val(Number(control.control_phase) ? control.control_phase : "");
                    $('[name=control_owner]', modal).val(Number(control.control_owner) ? control.control_owner : "");
                    $('[name=control_number]', modal).val(control.control_number);
                    $('[name=control_current_maturity]', modal).val(Number(control.control_maturity) ? control.control_maturity : "");
                    setCeDesignPercentOnForm($(modal), control);
                    setCeControlGroupOnForm($(modal), control);
                    $('[name=control_desired_maturity]', modal).val(Number(control.desired_maturity) ? control.desired_maturity : "");
                    $('[name=control_priority]', modal).val(Number(control.control_priority) ? control.control_priority : "");
                    setControlTypeMultiselect(modal, control.control_type_ids);
                    $('[name=control_status]', modal).val(Number(control.control_status) ? control.control_status : 0);
                    $('[name=family]', modal).val(Number(control.family) ? control.family : "");
                    $('[name=mitigation_percent]', modal).val(Number(control.mitigation_percent) ? control.mitigation_percent : "");

                    $('[name*="custom_field"]', modal).val("");
                    if(control.custom_values){
                      var custom_values = control.custom_values;
                      for (var i=0; i<custom_values.length; i++) {
                        var field_value = custom_values[i].value;
                    	var element = $("[name^='custom_field[" + custom_values[i].field_id + "]']", modal);
                        if (field_value && custom_values[i].field_type == 'multidropdown' || custom_values[i].field_type == 'user_multidropdown') {
                            if (element.data('multiselect')) {
                                element.multiselect('select', field_value);
                            } else {
                                element.val(field_value);
                            }
                        } else {
                            element.val(field_value ? field_value : '');
                        }
                      }
                    }

                    var addDescEditor = tinyMCE.get("add_control_description");
                    if (addDescEditor) {
                        addDescEditor.setContent(control.description || '');
                    }
                    var addGuidanceEditor = tinyMCE.get("add_supplemental_guidance");
                    if (addGuidanceEditor) {
                        addGuidanceEditor.setContent(control.supplemental_guidance || '');
                    }

                    resetControlFormTabs(modal);
                    modal.modal('show');
                    $(".mapping_framework_table tbody", modal).html(data.mapped_frameworks);
                    $(".mapping_asset_table tbody", modal).html(data.mapped_assets);
                    $('.mapping_asset_table select.assets-asset-groups-select', modal).each(function(index, element){
                        $(element).attr('name', 'assets_asset_groups[' + index + '][]');
                        var mappedMaturity = control.mapped_maturity && control.mapped_maturity[index] != null
                            ? control.mapped_maturity[index]
                            : null;
                        setupAssetsAssetGroupsWidget($(element), control_id, mappedMaturity);
                    });
                },
                error: function (xhr) {
                    retryCSRF(xhr, this);
                    if (xhr.responseJSON && xhr.responseJSON.status_message) {
                        showAlertsFromArray(xhr.responseJSON.status_message);
                    }
                }
            });
          });
          $(document).on('click', '.control-block--add-mapping', function(event) {

            event.preventDefault();

            var form = $(this).closest('form');
            // To get the html of the <tr> tag
            $(".mapping_framework_table tbody", form).append($("#add_mapping_row table tr:first-child").parent().html());

            // Show the mandatory fields when there are mapping frameworks
            $(".mapping_framework_table thead .mapping-framework-required-mark", form).removeClass('d-none');

          });
          $(document).on('click', '.control-block--delete-mapping', function(event) {

            event.preventDefault();

            $(this).closest("tr").remove();

            let mapping_framework_count = $(".mapping_framework_table tbody tr").length;

            // Hide the mandatory fields when there are no mapping frameworks
            if (!mapping_framework_count) {
              $(".mapping_framework_table thead .mapping-framework-required-mark").addClass('d-none');
            }

          });
          $('#control--add').on('shown.bs.modal', function () {
              $(".mapping_framework_table tbody", this).html("");
              $(".mapping_asset_table tbody", this).html("");
              $('[name="control_type[]"]').multiselect('refresh');
              resetControlFormTabs($(this));

              // P3.1: DE required for new control definitions (default 0.5)
              var $form = $('#add-control-form');
              var $de = $form.find('[name=design_effectiveness]');
              if ($de.length) {
                if ($de.val() === '' || $de.val() === null) {
                  $de.val('0.50');
                }
                syncDEInForm($form, $de.val());
              }
              toggleDeAdvancedSection($form, false);
          });
          $('#control--add').on('hidden.bs.modal', function () {
                $("#filter_by_control_framework").multiselect("rebuild");
                $("#add-control-form")[0].reset();
                $('#add-control-form [name="control_type[]"]').multiselect('deselectAll', false);
                $('#add-control-form [name="control_type[]"]').multiselect('select', [1]);
                $('#add-control-form [name="control_type[]"]').multiselect('refresh');
                $('#add-control-form [name*="custom_field"]').val("");
                $('#add-control-form [name*="custom_field"].multiselect').multiselect('refresh');
          });
          $(document).on('change', '[name*=map_framework_id]', function(event) {
              var cur_select = this;
              if(!$(cur_select).val()) return true;
              var existing_mappings = $("#existing_mappings").val();
              $("[name*=map_framework_id]").each(function(index){
                if(this != cur_select && $(this).val() == $(cur_select).val()){
                    $(cur_select).find("option:eq(0)").prop('selected', true);
                    showAlertFromMessage(existing_mappings, false);
                    return false;
                }
              });
          });
          $('#control--add, #control--update').on('hidden.bs.modal', function () {
              $("[name*=map_framework_id]").each(function(index){
                  $(this).find("option:eq(0)").prop('selected', true);
              });
          })
          $(document).on('click', '.control-block--add-asset', function(event) {

            event.preventDefault();

            var form = $(this).closest('form');
            var appended_row = $($("#add_asset_row table tr:first-child").parent().html()).appendTo($(".mapping_asset_table tbody", form));

            $('.mapping_asset_table select.assets-asset-groups-select', form).each(function(index, element){
                $(element).attr('name', 'assets_asset_groups[' + index + '][]');
            });
            // var appended_row = $(".mapping_asset_table tbody", form).append($("#add_asset_row table tr:first-child").parent().html());
            setupAssetsAssetGroupsWidget($("select.assets-asset-groups-select", appended_row));

            // Show the mandatory fields when there are mapping assets
            $(".mapping_asset_table thead .mapping-asset-required-mark", form).removeClass('d-none');

          });
          $(document).on('click', '.control-block--delete-asset', function(event) {

            event.preventDefault();

            var form = $(this).closest('form');
            $(this).closest("tr").remove();
            $('.mapping_asset_table select.assets-asset-groups-select', form).each(function(index, element){
                $(element).attr('name', 'assets_asset_groups[' + index + '][]');
            });

            let mapping_asset_count = $(".mapping_asset_table tbody tr").length;

            // Hide the mandatory fields when there are no mapping assets
            if (!mapping_asset_count) {
              $(".mapping_asset_table thead .mapping-asset-required-mark").addClass('d-none');
            }
            
          });
          $(document).on('change', '[name*=asset_maturity]', function(event) {
              var cur_select = this;
              if(!$(cur_select).val()) return true;
              var form = $(this).closest('form');
              var existing_mappings = $("#existing_mappings").val();
              $("[name*=asset_maturity]", form).each(function(index){
                if(this != cur_select && $(this).val() == $(cur_select).val()){
                    $(cur_select).find("option:eq(0)").prop('selected', true);
                    showAlertFromMessage(existing_mappings, false);
                    return false;
                }
              });
          });
        }
    };

    controlObject.init();
  
    // OPT-02: Lazy-initialize Details, Manage, and Pending Approval DataTables only when their tab becomes visible
    var pageLength = 10;
    function initControlDetailDatatable() {
        if (!$.fn.DataTable || !$("#active-controls").length || controlDatatableInitialized) {
            return;
        }
        controlDatatable = $("#active-controls").DataTable({
            scrollX: true,
            bSort: true,
            pageLength: 10,
            lengthMenu: [[10, 25, 50, 100], [10, 25, 50, 100]],
            ajax: {
                url: BASE_URL + '/api/datatable/framework_controls',
                type: "POST",
                data: function (d) {
                    d.control_class = $("#filter_by_control_class").val();
                    d.control_phase = $("#filter_by_control_phase").val();
                    d.control_family = $("#filter_by_control_family").val();
                    d.control_owner = $("#filter_by_control_owner").val();
                    d.control_framework = $("#filter_by_control_framework").val();
                    d.control_priority = $("#filter_by_control_priority").val();
                    d.control_type = $("#filter_by_control_type").val();
                    d.control_status = $("#filter_by_control_status").val();
                    d.control_text = $("#filter_by_control_text").val();
                },
                error: function (xhr, status, error) {
                    retryCSRF(xhr, this);
                },
                complete: function (response) {
                    if (response.status == 200 && response.responseJSON) {
                        $("#controls_count").html(parseInt(response.responseJSON.recordsFiltered, 10));
                        // OPT-05: Only rebuild filter dropdowns when explicitly returned by server
                        if (Array.isArray(response.responseJSON.classList)) {
                            rebuild_filter($("#filter_by_control_class"), response.responseJSON.classList);
                        }
                        if (Array.isArray(response.responseJSON.phaseList)) {
                            rebuild_filter($("#filter_by_control_phase"), response.responseJSON.phaseList);
                        }
                        if (Array.isArray(response.responseJSON.familyList)) {
                            rebuild_filter($("#filter_by_control_family"), response.responseJSON.familyList);
                        }
                        if (Array.isArray(response.responseJSON.ownerList)) {
                            rebuild_filter($("#filter_by_control_owner"), response.responseJSON.ownerList);
                        }
                        if (Array.isArray(response.responseJSON.priorityList)) {
                            rebuild_filter($("#filter_by_control_priority"), response.responseJSON.priorityList);
                        }
                    }
                }
            }
        });

        controlDatatable.on('draw', function (e, settings) {
            if ($('#delete-controls-btn').length) {
                $('#delete-controls-btn').attr('disabled', true);
            }
            // P6: Auto-hydrate inline Control Family -> Security Control -> Control Measures hierarchy in 1 batched request
            if (typeof window.p6HydrateInlineLegacyTraceability === 'function') {
                window.p6HydrateInlineLegacyTraceability();
            }
        });

        controlDatatableInitialized = true;
    }

    if ($("#controls-detail-view").hasClass("active") && $("#controls-tab-content").hasClass("active")) {
        initControlDetailDatatable();
    }

    function initControlListDatatable() {
        if (!$.fn.DataTable || !$("#controls-list-table").length || controlListDatatableInitialized) {
            return;
        }

        var canDeleteControls = $('#delete-controls-list-btn').length > 0;
        bindControlListSelectionEvents();

        $('#controls-list-table').on('preXhr.dt', function (e, settings, data) {
            if (data.columns) {
                $.each(data.columns, function (index, column) {
                    delete column.data;
                    delete column.name;
                    delete column.searchable;
                    delete column.orderable;
                    delete column.search;
                });
            }
        });

        controlListDatatable = $("#controls-list-table").DataTable({
            bSort: true,
            pageLength: 25,
            lengthMenu: [[10, 25, 50, 100], [10, 25, 50, 100]],
            columns: [
                {
                    data: 0,
                    orderable: false,
                    searchable: false,
                    className: 'text-center',
                    render: function (data, type) {
                        if (!canDeleteControls || !data) {
                            return '';
                        }
                        if (type === 'display') {
                            return '<input type="checkbox" class="form-check-input control-list-checkbox" value="' + data + '">';
                        }
                        return data;
                    }
                },
                { data: 1, width: '1%', className: 'text-nowrap' },
                { data: 2 },
                { data: 3, width: '1%', className: 'text-center text-nowrap' },
                { data: 4, width: '1%', className: 'text-nowrap' },
                { data: 5, width: '1%', className: 'text-center text-nowrap' },
                { data: 6, width: '1%', orderable: false, searchable: false, className: 'text-nowrap' }
            ],
            ajax: {
                url: BASE_URL + '/api/datatable/framework_controls_list',
                type: "POST",
                data: function (d) {
                    return getControlListFilterPayload(d);
                },
                error: function (xhr, status, error) {
                    retryCSRF(xhr, this);
                },
                complete: function (response) {
                    if (response.status == 200 && response.responseJSON) {
                        $("#controls_count").html(parseInt(response.responseJSON.recordsFiltered, 10));
                        if (response.responseJSON.recordsTotal !== undefined) {
                            $("#gov_legacy_manage_count").text(parseInt(response.responseJSON.recordsTotal, 10));
                        }
                        // OPT-05: Only rebuild filter dropdowns when explicitly returned by server
                        if (Array.isArray(response.responseJSON.classList)) {
                            rebuild_filter($("#filter_by_control_class"), response.responseJSON.classList);
                        }
                        if (Array.isArray(response.responseJSON.phaseList)) {
                            rebuild_filter($("#filter_by_control_phase"), response.responseJSON.phaseList);
                        }
                        if (Array.isArray(response.responseJSON.familyList)) {
                            rebuild_filter($("#filter_by_control_family"), response.responseJSON.familyList);
                        }
                        if (Array.isArray(response.responseJSON.ownerList)) {
                            rebuild_filter($("#filter_by_control_owner"), response.responseJSON.ownerList);
                        }
                        if (Array.isArray(response.responseJSON.priorityList)) {
                            rebuild_filter($("#filter_by_control_priority"), response.responseJSON.priorityList);
                        }
                    }
                }
            }
        });

        controlListDatatable.on('draw', function () {
            restoreControlListRowChecks();
        });

        $('#legacy_manage_filter_owner, #legacy_manage_filter_status, #legacy_manage_filter_origin').on('change', function () {
            if (controlListDatatable) {
                controlListDatatable.ajax.reload();
            }
        });
        $('#legacy_manage_refresh_btn').on('click', function () {
            if (controlListDatatable) {
                controlListDatatable.ajax.reload(null, false);
            }
        });

        controlListDatatableInitialized = true;
    }

    if ($("#controls-list-view").hasClass("active") && $("#controls-tab-content").hasClass("active")) {
        initControlListDatatable();
    }

    function initControlPendingDatatable() {
        if (!$.fn.DataTable || !$("#controls-pending-approval-table").length || controlPendingDatatableInitialized) {
            return;
        }

        $('#controls-pending-approval-table').on('preXhr.dt', function (e, settings, data) {
            if (data.columns) {
                $.each(data.columns, function (index, column) {
                    delete column.data;
                    delete column.name;
                    delete column.searchable;
                    delete column.orderable;
                    delete column.search;
                });
            }
        });

        controlPendingDatatable = $("#controls-pending-approval-table").DataTable({
            bSort: true,
            pageLength: 25,
            columns: [
                { data: 0 },
                { data: 1, className: 'text-center' },
                { data: 2 },
                { data: 3 },
                { data: 4 },
                { data: 5, className: 'text-center' },
                { data: 6 },
                { data: 7 },
                { data: 8, orderable: false, searchable: false, className: 'text-nowrap' }
            ],
            ajax: {
                url: BASE_URL + '/api/datatable/framework_controls_pending_approval',
                type: 'POST',
                data: function (d) {
                    d.control_name = $('#filter_by_pending_control_name').val();
                    return d;
                },
                error: function (xhr) {
                    retryCSRF(xhr, this);
                },
                complete: function (response) {
                    if (response.status == 200 && response.responseJSON) {
                        var count = typeof response.responseJSON.pending_count !== 'undefined'
                            ? parseInt(response.responseJSON.pending_count, 10)
                            : parseInt(response.responseJSON.recordsTotal, 10);
                        if (!isNaN(count)) {
                            $('#controls_pending_count').text(count);
                        }
                    }
                }
            }
        });

        controlPendingDatatableInitialized = true;
    }

    if ($("#controls-pending-approval-view").hasClass("active") && $("#controls-tab-content").hasClass("active")) {
        initControlPendingDatatable();
    }

    $(document).on('shown.bs.tab', 'a[data-bs-target="#controls-tab-content"]', function () {
        if ($("#controls-detail-view").hasClass("active")) {
            initControlDetailDatatable();
            if (controlDatatable) {
                controlDatatable.columns.adjust();
            }
        } else if ($("#controls-list-view").hasClass("active")) {
            initControlListDatatable();
            if (controlListDatatable) {
                controlListDatatable.columns.adjust();
            }
        } else if ($("#controls-pending-approval-view").hasClass("active")) {
            initControlPendingDatatable();
            if (controlPendingDatatable) {
                controlPendingDatatable.columns.adjust();
            }
        }
    });

    $(document).on('shown.bs.tab', 'a[data-bs-target="#controls-detail-view"]', function () {
        initControlDetailDatatable();
        if (controlDatatable) {
            controlDatatable.columns.adjust();
        }
    });

    $(document).on('shown.bs.tab', 'a[data-bs-target="#controls-list-view"]', function () {
        initControlListDatatable();
        if (controlListDatatable) {
            controlListDatatable.columns.adjust();
        }
    });

    $(document).on('shown.bs.tab', 'a[data-bs-target="#controls-pending-approval-view"]', function () {
        var wasInit = controlPendingDatatableInitialized;
        initControlPendingDatatable();
        if (controlPendingDatatable) {
            controlPendingDatatable.columns.adjust();
            if (wasInit) {
                controlPendingDatatable.ajax.reload(null, false);
            }
        }
    });

    // Initiate Datatable of governance risks
    if ($.fn.DataTable && $("#governance-risks").length) {
        var governanceRisksDatatable = $("#governance-risks").DataTable({
            scrollX: true,
            bSort: true,
            pageLength: pageLength,
            ajax: {
                url: BASE_URL + '/api/datatable/governance_risks',
                type: 'POST',
                data: function (d) {
                    d.risk_status = $("#filter_by_risk_status").val();
                    d.risk_team = $("#filter_by_risk_team").val();
                    d.risk_owner = $("#filter_by_risk_owner").val();
                    d.current_score_min = $("#filter_by_current_score_min").val();
                    d.current_score_max = $("#filter_by_current_score_max").val();
                },
                error: function (xhr, status, error) {
                    retryCSRF(xhr, this);
                },
                complete: function (response) {
                    if (response.status == 200 && response.responseJSON) {
                        if (typeof response.responseJSON.recordsFiltered !== 'undefined') {
                            $("#risks_count").html(parseInt(response.responseJSON.recordsFiltered));
                        }
                    }
                }
            }
        });

        // Redraw on dropdown changes
        $("#filter_by_risk_status, #filter_by_risk_team, #filter_by_risk_owner").change(function () {
            governanceRisksDatatable.draw();
        });

        // Redraw on text/number inputs with debounce
        var riskFilterTimer = null;
        $("#filter_by_current_score_min, #filter_by_current_score_max").on('input', function () {
            if (riskFilterTimer) {
                clearTimeout(riskFilterTimer);
            }
            riskFilterTimer = setTimeout(function () {
                governanceRisksDatatable.draw();
            }, 350);
        });
    }

    /**************** Start get AI document create **********/

    $('body').on('click', '.ai-document--create', function(e){
        e.preventDefault();
        var document_type  = $(this).attr('data-type');
        var document_name  = $(this).attr('data-name');

        var createButton = $(this); // Reference to the clicked button
        var deleteButton = $('input.ai-document--delete[data-type="' + document_type + '"][data-name="' + document_name + '"]');

        // Show spinner before API call
        $.blockUI({
            message:'<i class="fa fa-spinner fa-spin" style="font-size:24px"></i>',
            baseZ:'10001'
        });

        $.ajax({
            url: BASE_URL + '/api/v2/ai/document/create?document_type=' + document_type + '&document_name=' + document_name,
            type: 'GET',
            dataType: 'json',
            success : function (res){
                // If there are any status messages, show them
                if(res && res.status_message){
                    showAlertsFromArray(res.status_message, true);
                }

                // Get the document id that was created
                var data = res.data;
                document_id = data.document_id;

                // Hide the create button and disable it
                createButton.hide().prop('disabled', true);

                // Show the delete button and enable it
                deleteButton.show().prop('disabled', false).attr('data-id', document_id);
            },
            complete: function(){
                $.unblockUI();
            },
            error: function(res) {
                // If there are any status messages, show them
                if(res && res.status_message){
                    showAlertsFromArray(res.status_message);
                }
            }
        });
    });

    /**************** End get AI document create **********/

    /**************** Start get AI document delete **********/

    $('body').on('click', '.ai-document--delete', function(e){
        e.preventDefault();
        var document_id  = $(this).attr('data-id');
        var document_type = $(this).attr('data-type');
        var document_name  = $(this).attr('data-name');

        var deleteButton = $(this); // Reference to the clicked button
        var createButton = $('input.ai-document--create[data-type="' + document_type + '"][data-name="' + document_name + '"]');

        // Show spinner before API call
        $.blockUI({
            message:'<i class="fa fa-spinner fa-spin" style="font-size:24px"></i>',
            baseZ:'10001'
        });

        $.ajax({
            type: "DELETE",
            url: BASE_URL + "/api/v2/governance/documents?document_id=" + document_id,
            dataType: 'json',
            success : function (res){
                // If there are any status messages, show them
                if(res && res.status_message){
                    showAlertsFromArray(res.status_message, true);
                }

                // Hide the delete button and disable it
                deleteButton.hide().prop('disabled', true);

                // Show the create button and enable it
                createButton.show().prop('disabled', false);
            },
            complete: function(){
                $.unblockUI();
            },
            error: function(res) {
                // If there are any status messages, show them
                if(res && res.status_message){
                    showAlertsFromArray(res.status_message);
                }
            }
        });
    });

    /**************** End get AI document delete **********/
});

function rebuild_filters()
{
    $.ajax({
        type: "GET",
        url: BASE_URL + "/api/governance/rebuild_control_filters?control_framework=" + $("#filter_by_control_framework").val(),
        success: function(result){
            var data = result.data;
            rebuild_filter($("#filter_by_control_class"),data.classList);
            rebuild_filter($("#filter_by_control_phase"),data.phaseList);
            rebuild_filter($("#filter_by_control_family"),data.familyList);
            rebuild_filter($("#filter_by_control_owner"),data.ownerList);
            rebuild_filter($("#filter_by_control_priority"),data.priorityList);
            if (controlDatatable) {
                controlDatatable.draw();
            }
            if (controlListDatatable) {
                clearControlListSelection();
                controlListDatatable.draw();
            }
        }
    });
}

function rebuild_filter(obj,new_options){
    var unselected_classes = [];
    $(obj).find('option').not(':selected').each(function(k, v){
        unselected_classes.push(parseInt(v.value));
    });
    
//    var selected_classes = $(obj).val();
    var unassigned_label = $("#unassigned_label").val();
    $(obj).find("option").remove();
    if(unselected_classes.indexOf(-1) >= 0){
        var $option = $("<option/>", {
            value: "-1",
            text: unassigned_label,
        });
    } else {
        var $option = $("<option/>", {
            value: "-1",
            text: unassigned_label,
            selected: true,
        });
    }
    $(obj).append($option);
    $.each(new_options, function(key, item) {
        if(unselected_classes.indexOf(item.value) >= 0){
            var $option = $("<option/>", {
                value: item.value,
                text: item.name,
            });
        } else {
            var $option = $("<option/>", {
                value: item.value,
                text: item.name,
                selected: true,
            });
        }
        $(obj).append($option);
    });
    $(obj).multiselect('rebuild');
    return true;
}

// Redraw Framework Controls table
function redrawFrameworkControl() {
    if ($("#active-controls").length && $.fn.DataTable.isDataTable("#active-controls")) {
        $("#active-controls").DataTable().draw();
    }
    if (controlListDatatable) {
        clearControlListSelection();
        controlListDatatable.draw();
    }
}    

/**
 * Map control_maturity level (0–5) to Design CE % (matches normalize_control_maturity).
 */
function ceDesignPercentFromMaturity(maturity) {
    var m = parseInt(maturity, 10);
    if (isNaN(m) || m < 0) {
        return '0';
    }
    if (m > 5) {
        m = 5;
    }
    return String(m * 20);
}

function setCeControlGroupOnForm($container, control) {
    var $group = $container.find('[name=control_group]');
    var $weight = $container.find('[name=control_group_weight]');
    if (!$group.length) {
        return;
    }
    $group.val(control.control_group || '');
    if (control.control_group_weight != null && control.control_group_weight !== '') {
        $weight.val((parseFloat(control.control_group_weight) * 100).toFixed(1));
    } else {
        $weight.val('');
    }
}

function designPercentDisplayValue(val) {
    if (val == null || val === '') {
        return null;
    }
    var v = parseFloat(val);
    if (isNaN(v)) {
        return null;
    }
    return (v <= 1 ? v * 100 : v).toFixed(1);
}

function clamp01(v) {
    if (v === null || v === '' || typeof v === 'undefined') return null;
    var f = parseFloat(v);
    if (isNaN(f)) return null;
    if (f < 0) f = 0;
    if (f > 1) f = 1;
    return Math.round(f * 100) / 100;
}

function deQualLabel(v) {
    var DE_LANG = window.GOV_DE_LANG || {};
    if (v < 0.2) return DE_LANG.deQualVeryWeak || 'Very Weak Design';
    if (v < 0.4) return DE_LANG.deQualWeak || 'Weak Design';
    if (v < 0.6) return DE_LANG.deQualModerate || 'Moderate Design';
    if (v < 0.8) return DE_LANG.deQualStrong || 'Strong Design';
    return DE_LANG.deQualVeryStrong || 'Very Strong Design';
}

function deColor(v) {
    var r1 = {r:220,g:53,b:69};
    var r2 = {r:255,g:193,b:7};
    var r3 = {r:25,g:135,b:84};
    var a, b, t;
    if (v <= 0.5) {
        a = r1; b = r2; t = v / 0.5;
    } else {
        a = r2; b = r3; t = (v - 0.5) / 0.5;
    }
    var rr = Math.round(a.r + (b.r - a.r) * t);
    var gg = Math.round(a.g + (b.g - a.g) * t);
    var bb = Math.round(a.b + (b.b - a.b) * t);
    return 'rgb(' + rr + ',' + gg + ',' + bb + ')';
}

function syncDEInForm($formOrContainer, raw) {
    var v = clamp01(raw);
    if (v === null) return;

    var $scope = $formOrContainer.is('.de-hybrid')
        ? $formOrContainer
        : $formOrContainer.find('.de-hybrid').first();
    if (!$scope.length) return;

    var ctx = $scope.data('de-context') || 'add';
    var $slider = $('#de_slider_' + ctx, $scope.length ? $scope : $formOrContainer);
    var $input = $scope.find('[name=design_effectiveness]');
    var $pct = $('#de_percent_' + ctx, $scope);
    var $label = $('#de_label_' + ctx, $scope);
    var $warn = $('#de_low_warn_' + ctx, $scope);

    if ($slider.length) $slider.val(v.toFixed(2));
    if ($input.length) $input.val(v.toFixed(2));
    if ($pct.length) $pct.text(Math.round(v * 100) + '%');
    if ($label.length) $label.text(deQualLabel(v));

    if ($warn.length) {
        if (v < 0.2) $warn.removeClass('d-none'); else $warn.addClass('d-none');
    }

    if ($slider.length) {
        $slider.css('accent-color', deColor(v));
    }
}

function setCeDesignPercentOnForm($container, control) {
    var $form = $container.is('form') ? $container : $container.find('form').first();

    var $deHybrid = $container.find('[name=design_effectiveness]');
    if ($deHybrid.length) {
        var raw = control.ce_design_percent;
        if (raw == null || raw === '') {
            raw = control.design_effectiveness;
        }
        if (raw != null && raw !== '') {
            var v = parseFloat(raw);
            if (!isNaN(v)) {
                if (v > 1) {
                    v = v / 100;
                }
                syncDEInForm($form.length ? $form : $container, v);
            }
        }
        setDeAdvancedOnForm($container, control);
        return;
    }

    var $deL = $container.find('[name=de_l]');
    var $deI = $container.find('[name=de_i]');
    if ($deL.length && $deI.length && !$container.find('.de-advanced-wrap').length) {
        var fromL = designPercentDisplayValue(control.de_l);
        var fromI = designPercentDisplayValue(control.de_i);
        var legacy = designPercentDisplayValue(control.ce_design_percent);
        if (fromL == null && legacy != null) {
            fromL = legacy;
        }
        if (fromI == null && legacy != null) {
            fromI = legacy;
        }
        if (fromL == null && control.control_maturity != null && control.control_maturity !== '') {
            fromL = ceDesignPercentFromMaturity(control.control_maturity);
            $deL.data('auto', 1);
        } else {
            $deL.data('auto', 0);
        }
        if (fromI == null && control.control_maturity != null && control.control_maturity !== '') {
            fromI = ceDesignPercentFromMaturity(control.control_maturity);
            $deI.data('auto', 1);
        } else {
            $deI.data('auto', 0);
        }
        $deL.val(fromL != null ? fromL : '');
        $deI.val(fromI != null ? fromI : '');
        return;
    }

    var $field = $container.find('[name=ce_design_percent]');
    if ($field.length) {
        if (control.ce_design_percent != null && control.ce_design_percent !== '') {
            $field.val(designPercentDisplayValue(control.ce_design_percent)).data('auto', 0);
        } else if (control.control_maturity != null && control.control_maturity !== '') {
            $field.val(ceDesignPercentFromMaturity(control.control_maturity)).data('auto', 1);
        } else {
            $field.val('').data('auto', 0);
        }
    }
}

function controlDeHasAdvancedSplit(control) {
    var l = designPercentDisplayValue(control.de_l);
    var i = designPercentDisplayValue(control.de_i);
    if (l == null && i == null) {
        return false;
    }
    var scalar = designPercentDisplayValue(control.ce_design_percent);
    if (l != null && i != null && Math.abs(parseFloat(l) - parseFloat(i)) > 0.05) {
        return true;
    }
    if (scalar != null) {
        if (l != null && Math.abs(parseFloat(l) - parseFloat(scalar)) > 0.05) {
            return true;
        }
        if (i != null && Math.abs(parseFloat(i) - parseFloat(scalar)) > 0.05) {
            return true;
        }
    }
    return false;
}

function toggleDeAdvancedSection($form, enabled) {
    var ctx = $form.find('.de-hybrid').data('de-context') || 'add';
    var $wrap = $('#de_advanced_wrap_' + ctx, $form);
    if (!$wrap.length) {
        return;
    }
    var $fields = $('#de_advanced_fields_' + ctx, $form);
    var $toggle = $('#de_advanced_toggle_' + ctx, $form);
    $toggle.prop('checked', !!enabled);
    if (enabled) {
        $fields.removeClass('d-none');
        $fields.find('.de-axis-input').prop('disabled', false);
    } else {
        $fields.addClass('d-none');
        $fields.find('.de-axis-input').prop('disabled', true).val('');
    }
}

function setDeAdvancedOnForm($container, control) {
    var $form = $container.is('form') ? $container : $container.find('form').first();
    var advanced = controlDeHasAdvancedSplit(control);
    toggleDeAdvancedSection($form, advanced);
    if (advanced) {
        var fromL = designPercentDisplayValue(control.de_l);
        var fromI = designPercentDisplayValue(control.de_i);
        $form.find('[name=de_l]').val(fromL != null ? fromL : '');
        $form.find('[name=de_i]').val(fromI != null ? fromI : '');
    }
}

function resetControlFormTabs($modal) {
    $('.control-form-layers', $modal).each(function () {
        var ctx = $(this).data('form-context') || 'add';
        var $tabs = $(this).find('.control-layer-tabs');
        var $panes = $(this).find('.control-layer-tab-content .tab-pane');
        $tabs.find('.nav-link').removeClass('active').attr('aria-selected', 'false');
        $panes.removeClass('show active');
        $('#control-tab-effectiveness-' + ctx, $(this)).addClass('active').attr('aria-selected', 'true');
        $('#control-pane-effectiveness-' + ctx, $(this)).addClass('show active');
    });
}

function renderDEImpactWarning(n) {
    var $el = $('#de_impact_warning');
    if (!$el.length) return;
    var DE_LANG = window.GOV_DE_LANG || {};

    if (!n || n <= 0) {
        $el.addClass('d-none').removeClass('text-danger text-warning fw-semibold');
        $el.text('');
        return;
    }

    if (n >= 10) {
        $el.removeClass('d-none text-warning').addClass('text-danger fw-semibold');
        var fmtHi = DE_LANG.deReuseHighImpact || '⚠ High Impact Change: This control is used in %d risks. Updating Design Effectiveness (DE) will affect all of them.';
        $el.text(fmtHi.replace('%d', n));
    } else {
        $el.removeClass('d-none text-danger').addClass('text-warning fw-semibold');
        var fmt = DE_LANG.deReuseWarn || 'This control is used in %d risks. Updating Design Effectiveness (DE) will affect all associated risks.';
        $el.text(fmt.replace('%d', n));
    }
}

function loadDEReuseCount(controlId) {
    if (!controlId) return;
    $.ajax({
        url: BASE_URL + '/api/v2/control-definitions/' + controlId + '/reuse-count',
        type: 'GET',
        dataType: 'json',
        success: function (res) {
            var data = res && res.data ? res.data : res;
            var n = 0;
            if (data && typeof data.reuse_count !== 'undefined') {
                n = parseInt(data.reuse_count, 10) || 0;
            }
            window.__deReuseCount = n;
            renderDEImpactWarning(n);
        },
        error: function () {
            window.__deReuseCount = 0;
            renderDEImpactWarning(0);
        }
    });
}

function setControlTypeMultiselect($modal, controlTypeIds) {
    var ids = (controlTypeIds != null && controlTypeIds !== '') ? String(controlTypeIds) : '';
    var $controlType = $('[name="control_type[]"]', $modal);
    if (!$controlType.length || !$.fn.multiselect) {
        return;
    }
    if (!$controlType.data('multiselect')) {
        $controlType.multiselect({
            allSelectedText: 'ALL',
            enableFiltering: true,
            maxHeight: 250,
            buttonWidth: '100%',
            includeSelectAllOption: true,
            enableCaseInsensitiveFiltering: true
        });
    }
    $controlType.multiselect('deselectAll', false);
    if (ids) {
        $controlType.multiselect('select', ids.split(','));
    }
    $controlType.multiselect('refresh');
}

function populateControlEditForm(modal, control_id, data) {
    var control = data.control;

    $('.control_id', modal).val(control_id);
    $('[name=short_name]', modal).val(control.short_name);
    $('[name=long_name]', modal).val(control.long_name);
    $('[name=description]', modal).val(control.description);
    $('[name=supplemental_guidance]', modal).val(control.supplemental_guidance);

    $('[name=control_class]', modal).val(Number(control.control_class) ? control.control_class : "");
    $('[name=control_phase]', modal).val(Number(control.control_phase) ? control.control_phase : "");
    $('[name=control_owner]', modal).val(Number(control.control_owner) ? control.control_owner : "");
    $('[name=control_number]', modal).val(control.control_number);
    $('[name=control_current_maturity]', modal).val(Number(control.control_maturity) ? control.control_maturity : 0);
    setCeDesignPercentOnForm($(modal), control);
    setCeControlGroupOnForm($(modal), control);
    $('[name=control_desired_maturity]', modal).val(Number(control.desired_maturity) ? control.desired_maturity : 0);
    $('[name=control_priority]', modal).val(Number(control.control_priority) ? control.control_priority : "");
    setControlTypeMultiselect(modal, control.control_type_ids);
    $('[name=control_status]', modal).val(Number(control.control_status) ? control.control_status : 0);
    $('[name=family]', modal).val(Number(control.family) ? control.family : "");
    $('[name=mitigation_percent]', modal).val(Number(control.mitigation_percent) ? control.mitigation_percent : "");
    $(".mapping_framework_table tbody", modal).html(data.mapped_frameworks);

    if ($(".mapping_framework_table tbody tr", modal).length) {
        $(".mapping_framework_table thead .mapping-framework-required-mark", modal).removeClass('d-none');
    } else {
        $(".mapping_framework_table thead .mapping-framework-required-mark", modal).addClass('d-none');
    }

    $(".mapping_asset_table tbody", modal).html(data.mapped_assets);
    $('.mapping_asset_table select.assets-asset-groups-select', modal).each(function(index, element){
        $(element).attr('name', 'assets_asset_groups[' + index + '][]');
        var mappedMaturity = control.mapped_maturity && control.mapped_maturity[index] != null
            ? control.mapped_maturity[index]
            : null;
        setupAssetsAssetGroupsWidget($(element), control_id, mappedMaturity);
    });

    if ($(".mapping_asset_table tbody tr", modal).length) {
        $(".mapping_asset_table thead .mapping-asset-required-mark", modal).removeClass('d-none');
    } else {
        $(".mapping_asset_table thead .mapping-asset-required-mark", modal).addClass('d-none');
    }

    $('[name*="custom_field"]', modal).val("");
    if (control.custom_values) {
        var custom_values = control.custom_values;
        for (var i = 0; i < custom_values.length; i++) {
            var field_value = custom_values[i].value;
            var element = $("[name^='custom_field[" + custom_values[i].field_id + "]']", modal);
            if (field_value && custom_values[i].field_type == 'multidropdown' || custom_values[i].field_type == 'user_multidropdown') {
                if (element.data('multiselect')) {
                    element.multiselect('select', field_value);
                } else {
                    element.val(field_value);
                }
            } else {
                element.val(field_value ? field_value : '');
            }
        }
    }

    var updateDescEditor = tinyMCE.get("update_control_description");
    if (updateDescEditor) {
        updateDescEditor.setContent(control.description || '');
    }
    var updateGuidanceEditor = tinyMCE.get("update_supplemental_guidance");
    if (updateGuidanceEditor) {
        updateGuidanceEditor.setContent(control.supplemental_guidance || '');
    }

    window.__deReuseCount = 0;
    $('#force_overwrite_update', modal).val('0');
    loadDEReuseCount(control_id);
    var lifecycle = data.control && data.control.lifecycle ? data.control.lifecycle : null;
    renderControlLifecycleBadge(modal, lifecycle);
    setControlApproveButtonVisibility(modal, lifecycle);
}

function showControlFormMessage(message, success) {
    var text = String(message || '');
    var $box = $('#control-update-feedback');
    if ($box.length && text && $('#control--update').hasClass('show')) {
        $box
            .removeClass('d-none alert-success alert-danger')
            .addClass(success ? 'alert-success' : 'alert-danger')
            .text(text);
    }
    if (typeof showAlertFromMessage === 'function') {
        showAlertFromMessage(text, !!success);
    } else if (typeof toastr !== 'undefined') {
        if (success) {
            toastr.success(text);
        } else {
            toastr.error(text);
        }
    }
}

function clearControlFormMessage() {
    $('#control-update-feedback').addClass('d-none').removeClass('alert-success alert-danger').text('');
}

function setControlApproveButtonVisibility(modal, lifecycle) {
    var $btn = $('#approve_control', modal);
    if (!$btn.length) {
        return;
    }
    var status = lifecycle && lifecycle.lifecycle_status ? String(lifecycle.lifecycle_status) : '';
    var pendingFlag = !!$(modal).data('pending-approval');
    var show = pendingFlag || status === 'draft';
    $btn.toggleClass('d-none', !show);
}

function refreshControlPendingViews(pendingCount) {
    if (typeof pendingCount === 'number' && !isNaN(pendingCount)) {
        $('#controls_pending_count').text(pendingCount);
    }
    if (controlPendingDatatable) {
        controlPendingDatatable.ajax.reload(null, false);
    }
    if (controlListDatatable) {
        controlListDatatable.ajax.reload(null, false);
    }
    if (controlDatatable) {
        controlDatatable.ajax.reload(null, false);
    }
}

function approveFrameworkControl(controlId, extraPayload, onDone) {
    var payload = $.extend({ control_id: controlId }, extraPayload || {});
    // Form-encoded so csrf-magic can inject __csrf_magic safely (not treated as control fields).
    $.ajax({
        url: BASE_URL + '/api/controls/approve',
        type: 'POST',
        dataType: 'json',
        data: payload,
        success: function (result) {
            if (result && result.message) {
                showControlFormMessage(result.message, true);
            }
            refreshControlPendingViews(
                result && typeof result.pending_count !== 'undefined'
                    ? parseInt(result.pending_count, 10)
                    : undefined
            );
            if (typeof onDone === 'function') {
                onDone(null, result);
            }
        },
        error: function (xhr) {
            if (!retryCSRF(xhr, this)) {
                var errCode = xhr.responseJSON && xhr.responseJSON.error;
                if (errCode === 'not_pending') {
                    refreshControlPendingViews();
                    if (typeof onDone === 'function') {
                        onDone(xhr, xhr.responseJSON);
                    }
                    return;
                }
                var message = (xhr.responseJSON && xhr.responseJSON.message)
                    || 'Could not approve control.';
                if (xhr.responseJSON && xhr.responseJSON.status_message) {
                    showAlertsFromArray(xhr.responseJSON.status_message);
                } else {
                    showControlFormMessage(message, false);
                }
                if (typeof onDone === 'function') {
                    onDone(xhr);
                }
            } else if (typeof onDone === 'function') {
                // CSRF will retry; unlock UI so user can re-click if retry stalls.
                onDone(xhr);
            }
        }
    });
}

function renderControlLifecycleBadge(modal, lifecycle) {
    var $mount = $('#control-lifecycle-governance-badge');
    if (!$mount.length) {
        return;
    }
    if (!lifecycle) {
        $mount.empty();
        return;
    }
    var score = parseInt(lifecycle.completeness_score, 10) || 0;
    var ready = !!lifecycle.governance_ready;
    var status = lifecycle.lifecycle_status || 'draft';
    var readyLabel = ready ? 'Governance Ready' : 'Not Ready';
    var readyClass = ready ? 'bg-success' : 'bg-secondary';
    $mount.html(
        "<span class='text-muted'>Completeness</span> <strong>" + score + "%</strong>"
        + " <span class='badge " + readyClass + "'>" + readyLabel + "</span>"
        + " <span class='text-muted'>Lifecycle</span> " + $('<div>').text(status).html()
    );
}

$(function(){

    // the variable which is used for preventing the form from double submitting
    var loading = false;

    $(document).on('change', '#control--add [name=control_current_maturity], #control--update [name=control_current_maturity]', function () {
        var $form = $(this).closest('form');
        var mat = ceDesignPercentFromMaturity($(this).val());
        var $deL = $form.find('[name=de_l]');
        var $deI = $form.find('[name=de_i]');
        if ($deL.length && $deI.length) {
            if ($deL.val() === '' || $deL.data('auto') === 1) {
                $deL.val(mat).data('auto', 1);
            }
            if ($deI.val() === '' || $deI.data('auto') === 1) {
                $deI.val(mat).data('auto', 1);
            }
            return;
        }
        var $design = $form.find('[name=ce_design_percent]');
        if (!$design.length) {
            return;
        }
        if ($design.val() === '' || $design.data('auto') === 1) {
            $design.val(mat).data('auto', 1);
        }
    });

    $(document).on('input', '[name=ce_design_percent], [name=de_l], [name=de_i]', function () {
        $(this).data('auto', 0);
    });

    function syncControlFormEditors($form) {
        if (typeof tinyMCE === 'undefined') {
            return;
        }
        var formId = $form.attr('id');
        if (formId === 'add-control-form') {
            var edAdd = tinyMCE.get('add_control_description');
            if (edAdd) {
                edAdd.save();
            }
            var edAddGuide = tinyMCE.get('add_supplemental_guidance');
            if (edAddGuide) {
                edAddGuide.save();
            }
        } else if (formId === 'update-control-form') {
            var edUpd = tinyMCE.get('update_control_description');
            if (edUpd) {
                edUpd.save();
            }
            var edUpdGuide = tinyMCE.get('update_supplemental_guidance');
            if (edUpdGuide) {
                edUpdGuide.save();
            }
        }
    }

    function controlDescriptionHasText(html) {
        var text = $('<div/>').html(html || '').text().replace(/\u00a0/g, ' ').trim();
        return text.length > 0;
    }

    function validateControlFormRequired($form) {
        var LANG = window.GOV_DE_LANG || {};
        $form.find('.error').removeClass('error');

        syncControlFormEditors($form);

        var $description = $form.find('[name=description]');
        if (!controlDescriptionHasText($description.val())) {
            showControlFormMessage(LANG.controlDescriptionRequired || 'Control Description is required.', false);
            $description.addClass('error');
            if (typeof tinyMCE !== 'undefined') {
                var formId = $form.attr('id');
                var editorId = formId === 'update-control-form' ? 'update_control_description' : 'add_control_description';
                var ed = tinyMCE.get(editorId);
                if (ed) {
                    ed.focus();
                }
            }
            return false;
        }

        var owner = parseInt($form.find('[name=control_owner]').val(), 10) || 0;
        if (owner <= 0) {
            showControlFormMessage(LANG.controlOwnerRequired || 'Control Owner is required.', false);
            $form.find('[name=control_owner]').addClass('error').focus();
            return false;
        }

        return true;
    }

    function postUpdateControlForm(thenApprove) {
        var $form = $('#update-control-form');
        var modal = $('#control--update');
        var controlId = parseInt($('.control_id', modal).val(), 10) || 0;

        clearControlFormMessage();

        if (!controlId) {
            showControlFormMessage('Control ID is missing.', false);
            return;
        }

        if (!validateControlFormRequired($form)) {
            return;
        }

        confirmBeforeDESaveIfNeeded().then(function (ok) {
            if (!ok) {
                return;
            }

            loading = true;
            var form = new FormData($form[0]);

            $.ajax({
                type: 'POST',
                url: BASE_URL + '/api/governance/update_control',
                data: form,
                async: true,
                cache: false,
                contentType: false,
                processData: false,
                success: function (result) {
                    if (result && result.status_message) {
                        showAlertsFromArray(result.status_message);
                    }

                    if (!thenApprove) {
                        modal.modal('hide');
                        if (controlDatatable) {
                            controlDatatable.ajax.reload(null, false);
                        }
                        if (controlListDatatable) {
                            clearControlListSelection();
                            controlListDatatable.ajax.reload(null, false);
                        }
                        if (controlPendingDatatable) {
                            controlPendingDatatable.ajax.reload(null, false);
                        }
                        loading = false;
                        return;
                    }

                    approveFrameworkControl(controlId, {}, function (err) {
                        if (!err || (err.responseJSON && err.responseJSON.error === 'not_pending')) {
                            modal.modal('hide');
                            refreshControlPendingViews();
                        }
                        loading = false;
                    });
                }
            }).fail(function (xhr) {
                loading = false;
                if (!retryCSRF(xhr, this)) {
                    if (xhr.responseJSON && xhr.responseJSON.status_message) {
                        showAlertsFromArray(xhr.responseJSON.status_message);
                    } else {
                        showControlFormMessage(
                            (xhr.responseJSON && xhr.responseJSON.message) || 'Could not update control.',
                            false
                        );
                    }
                }
            });
        });
    }

    // Add control form event
    $(document).on('submit', '#add-control-form', function(event) {
		event.preventDefault();

        // if not received ajax response, don't submit again
        if (loading) {
            return
        }
        // Check empty/trimmed empty valiation for the required fields 
        if (!checkAndSetValidation(this)) {
            return;
        }

        if (!validateControlFormRequired($('#add-control-form'))) {
            return;
        }
        
        var form = new FormData($("#add-control-form")[0]);

        // P3.1: UI-side guard; backend is authoritative.
        if (!form.get('design_effectiveness')) {
            var DE_LANG = window.GOV_DE_LANG || {};
            showControlFormMessage(DE_LANG.deRequired || 'Design Effectiveness (DE) is required.', false);
            return false;
        }

        // the ajax request is sent
        loading = true;

        $.ajax({
            type: "POST",
            url: BASE_URL + "/api/governance/add_control",
            data: form,
            async: true,
            cache: false,
            contentType: false,
            processData: false,
            success: function(result){
                if(result.status_message){
                    showAlertsFromArray(result.status_message);
                }
                var control_frameworks = $("#filter_by_control_framework").val();
                $("#add-control-form [name*=map_framework_id]").each(function(index){
                    var framework_id = $(this).val();
                    if(control_frameworks.indexOf(framework_id) === -1){
                        var framework_name = $(this).find("option:selected").text();
                        $('#filter_by_control_framework').append($('<option>').val(framework_id).text(framework_name).attr("selected",true));
                    }
                });
                $("#filter_by_control_framework").multiselect("rebuild");
                $("#add-control-form")[0].reset();
                $('#add-control-form [name="control_type[]"]').multiselect('deselectAll', false);
                $('#add-control-form [name="control_type[]"]').multiselect('select', [1]);
                $('#add-control-form [name="control_type[]"]').multiselect('refresh');
                $('#control--add').modal('hide');
                $('#add-control-form [name*="custom_field"]').val("");
                $('#add-control-form [name*="custom_field"].multiselect').multiselect('refresh');
                if (controlDatatable) {
                    controlDatatable.ajax.reload(null, false);
                }
                if (controlListDatatable) {
                    clearControlListSelection();
                    controlListDatatable.ajax.reload(null, false);
                }
                if (controlPendingDatatable) {
                    controlPendingDatatable.ajax.reload(null, false);
                }

                // the response is received
                loading = false;
            }
        })
        .fail(function(xhr, textStatus){
            if(!retryCSRF(xhr, this))
            {
                if(xhr.responseJSON && xhr.responseJSON.status_message){
                    showAlertsFromArray(xhr.responseJSON.status_message);
                }
            }

            // the response is received
            loading = false;
        });
        return false;
    });

    // P3.1: slider + numeric hybrid sync (add + update forms)
    $(document).on('input', '.de-slider-input', function () {
        syncDEInForm($(this).closest('form'), $(this).val());
    });
    $(document).on('input', '.de-numeric-input[name=design_effectiveness]', function () {
        syncDEInForm($(this).closest('form'), $(this).val());
    });

    $(document).on('change', '.de-advanced-toggle', function () {
        toggleDeAdvancedSection($(this).closest('form'), $(this).is(':checked'));
    });

    async function confirmBeforeDESaveIfNeeded() {
        var n = window.__deReuseCount || 0;
        if (n >= 10) {
            var DE_LANG = window.GOV_DE_LANG || {};
            var fmt = DE_LANG.deConfirmFormat || 'This change will affect %d risks. Continue?';
            var ok = confirm(fmt.replace('%d', n));
            if (ok) {
                $('#force_overwrite_update').val('1');
            }
            return ok;
        }
        return true;
    }

    // Prevent native submit; Update is handled by button click.
    $(document).on('submit', '#update-control-form', function (event) {
        event.preventDefault();
        if (!loading) {
            postUpdateControlForm(false);
        }
        return false;
    });

    $(document).on('click', '#update_control', function (event) {
        event.preventDefault();
        if (loading) {
            return false;
        }
        postUpdateControlForm(false);
        return false;
    });

    $(document).on('click', '.control-pending-approve', function (event) {
        event.preventDefault();
        var controlId = parseInt($(this).attr('data-id'), 10);
        if (!controlId || loading) {
            return false;
        }
        loading = true;
        approveFrameworkControl(controlId, {}, function () {
            loading = false;
        });
        return false;
    });

    $(document).on('click', '#approve_control', function (event) {
        event.preventDefault();
        if (loading) {
            return false;
        }
        postUpdateControlForm(true);
        return false;
    });

    $(document).on('show.bs.modal', '#control--update', function () {
        loading = false;
        clearControlFormMessage();
    });

    // Add framework form event
    $(document).on('submit', '#framework-create-form', function(event) {

		event.preventDefault();

        // Check empty/trimmed empty valiation for the required fields 
        if (!checkAndSetValidation(this)) {
            return;
        }

        // Add the submit button's name and value as a hidden field 
        // since the name and value of the submit button aren't included in the form data when triggering the submit event programmatically
        const hiddenInput = $('<input>')
            .attr('type', 'hidden')
            .attr('name', 'add_framework') // The submit button's name
            .attr('value', 'true'); // The submit button's value

        $(this).append(hiddenInput);

        // Submit the form using the native Javascript submit method not using jQuery submit method 
        // to prevent the form from submitting infinitely
        this.submit();
    });

    // Add framework form event
    $(document).on('submit', '#framework-update-form', function(event) {

		event.preventDefault();

        // Check empty/trimmed empty valiation for the required fields 
        if (!checkAndSetValidation(this)) {
            return;
        }

        // Add the submit button's name and value as a hidden field 
        // since the name and value of the submit button aren't included in the form data when triggering the submit event programmatically
        const hiddenInput = $('<input>')
            .attr('type', 'hidden')
            .attr('name', 'update_framework') // The submit button's name
            .attr('value', 'true'); // The submit button's value

        $(this).append(hiddenInput);

        // Submit the form using the native Javascript submit method not using jQuery submit method 
        // to prevent the form from submitting infinitely
        this.submit();
    });

    // timer identifier
    var typingTimer;                
    // time in ms (5 seconds)
    var doneTypingInterval = 1000;  

    // Search filter event
    $('#filter_by_control_text').keyup(function(){
        clearTimeout(typingTimer);
        typingTimer = setTimeout(redrawFrameworkControl, doneTypingInterval);
    });

    $('#filter_by_control_name').on('input', function () {
        clearTimeout(typingTimer);
        typingTimer = setTimeout(function () {
            if (controlListDatatable) {
                clearControlListSelection();
                controlListDatatable.draw();
            }
        }, doneTypingInterval);
    });

    $('#filter_by_pending_control_name').on('input', function () {
        clearTimeout(typingTimer);
        typingTimer = setTimeout(function () {
            if (controlPendingDatatable) {
                controlPendingDatatable.draw();
            }
        }, doneTypingInterval);
    });

    try {
        var openControlId = sessionStorage.getItem('ce_open_control_id');
        if (openControlId) {
            sessionStorage.removeItem('ce_open_control_id');
            setTimeout(function () {
                var $edit = $('.control-block--edit[data-id="' + openControlId + '"]');
                if ($edit.length) {
                    $edit.first().trigger('click');
                }
            }, 800);
        }
    } catch (e) { /* ignore */ }

});
//Function to give some margin to the text-spans in the collapsable column to
//force a reflow in case a text is overflowing
function fixTreeGridCollapsableColumn() {
    $(".datagrid .datagrid-row>td:first-child>div").each(function() {
        if ($(this)[0].scrollWidth >  $(this).innerWidth()) {
            var indentCount = $(this).find('.tree-indent, .tree-hit').length;
            $(this).find('.tree-title').css('margin-right', (indentCount * 7) + 'px');
        };
    });
}

function setupAssetsAssetGroupsWidget(select_tag, control_id, control_maturity) {

    if (!select_tag.length)
        return;
    
    var select = select_tag.selectize({
        sortField: 'text',
        plugins: ['optgroup_columns', 'remove_button', 'restore_on_backspace'],
        delimiter: ',',
        create: function (input){
            return { id:'new_asset_' + input, name:input };
        },
        persist: false,
        valueField: 'id',
        labelField: 'name',
        searchField: 'name',
        sortField: 'name',
        optgroups: [
            {class: 'asset', name: 'Standard Assets'},
            {class: 'group', name: 'Asset Groups'}
        ],
        optgroupField: 'class',
        optgroupLabelField: 'name',
        optgroupValueField: 'class',
        preload: true,
        render: {
            item: function(item, escape) {
                return '<div class="' + item.class + '">' + escape(item.name) + '</div>';
            }
        },
        onInitialize: function() {
            select_tag.parent().find('.selectize-control div').block({message:'<i class="fa fa-spinner fa-spin" style="font-size:24px"></i>'});
        },
        load: function(query, callback) {
            if (query.length) return callback();
            $.ajax({
                url: BASE_URL + '/api/asset-group/options_by_control' ,
                data: { 
                        "control_id": control_id, 
                        "control_maturity": control_maturity, 
                    },
                type: 'GET',
                dataType: 'json',
                error: function() {
                    callback();
                },
                success: function(res) {
                    var data = res.data;
                    var control = select[0].selectize;
                    var selected_ids = [];
                    // Have to do it this way, because addition with simple addOption() will
                    // bug out when we deselect an option(it wouldn't be added back to the
                    // list of selectable items)
                    len = data.length;
                    for (var i = 0; i < len; i++) {
                        var item = data[i];
                        item.id += '_' + item.class;
                        control.registerOption(item);
                        if (item.selected == '1') {
                            selected_ids.push(item.id);
                        }
                    }
                    if (selected_ids.length)
                        control.setValue(selected_ids);
                },
                complete: function() {
                    select_tag.parent().find('.selectize-control div').unblock({message:null});
                }
            });
        }
    });
}

// R7-W9: Legacy Control Family & Measure Traceability lazy renderer in Legacy / Imported Controls (Details)
(function () {
    function r7Esc(s) {
        return String(s == null ? '' : s)
            .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
    }

    function r7MappingBadge(status) {
        if (status === 'APPROVED') return '<span class="badge bg-success">APPROVED</span>';
        if (status === 'PROPOSED') return '<span class="badge bg-warning text-dark">PROPOSED (Pending Approval)</span>';
        if (status === 'REJECTED') return '<span class="badge bg-danger">REJECTED</span>';
        if (status === 'REVOKED') return '<span class="badge bg-secondary">REVOKED</span>';
        return '<span class="badge bg-secondary">' + r7Esc(status || 'UNKNOWN') + '</span>';
    }

    function r7ImplStatusBadge(st) {
        if (st === 'IMPLEMENTED') return '<span class="badge bg-success">IMPLEMENTED</span>';
        if (st === 'IN_PROGRESS') return '<span class="badge bg-info text-dark">IN_PROGRESS</span>';
        if (st === 'NOT_APPLICABLE') return '<span class="badge bg-light text-dark border">NOT_APPLICABLE</span>';
        return '<span class="badge bg-secondary">' + r7Esc(st || 'NOT_IMPLEMENTED') + '</span>';
    }

    function r7AssessBadge(a) {
        if (!a || !a.has_assessment) {
            return '<span class="badge bg-light text-muted border">Not assessed</span>';
        }
        var cls = a.assessment_state === 'VALIDATED' ? 'bg-success'
            : (a.assessment_state === 'FAILED' ? 'bg-danger'
            : (a.assessment_state === 'APPROVED_EXCEPTION' ? 'bg-warning text-dark' : 'bg-secondary'));
        var period = a.assessment_period ? (' (' + r7Esc(a.assessment_period) + ')') : '';
        return '<span class="badge ' + cls + '">' + r7Esc(a.assessment_state) + period + '</span>';
    }

    function r7ApprovalBadge(a) {
        if (!a || !a.has_assessment || !a.workflow_status) {
            return '<span class="text-muted small">—</span>';
        }
        var cls = a.workflow_status === 'approved' ? 'bg-success'
            : (a.workflow_status === 'submitted' ? 'bg-warning text-dark'
            : (a.workflow_status === 'rejected' ? 'bg-danger' : 'bg-secondary'));
        return '<span class="badge ' + cls + '">' + r7Esc(a.workflow_status) + '</span>';
    }

    function r7EvidenceBadge(ev) {
        if (!ev || !ev.has_evidence || !ev.total_count) {
            return '<span class="text-muted small">No evidence</span>';
        }
        var parts = [];
        if (ev.verified_count) parts.push('<span class="badge bg-success">' + ev.verified_count + ' verified</span>');
        if (ev.unverified_count) parts.push('<span class="badge bg-warning text-dark">' + ev.unverified_count + ' unverified</span>');
        if (ev.rejected_count) parts.push('<span class="badge bg-danger">' + ev.rejected_count + ' rejected</span>');
        return parts.join(' ');
    }

    function r7RenderTraceability(data) {
        var lc = data.legacy_control || {};
        var sum = data.summary || {};
        var mappings = data.enterprise_mappings || [];

        var directFams = Array.isArray(lc.direct_families) ? lc.direct_families : [];
        var directFamsHtml = directFams.length
            ? directFams.map(function (f) {
                return '<span class="badge bg-primary me-1">' + r7Esc(f.family_code) + ' — ' + r7Esc(f.family_name) + '</span>'
                    + '<a href="javascript:void(0);" class="small me-2 r7-jump-family-link" data-family-id="' + f.id + '">Open in Control Family</a>';
            }).join('')
            : '<span class="text-muted fst-italic">No direct Control Family assigned</span>';

        var html = '<div class="small mb-3 p-2 bg-light border rounded">'
            + '<strong>Level 1 — Control Measure #' + r7Esc(lc.framework_control_id) + ':</strong> '
            + r7Esc(lc.short_name)
            + ' <span class="text-muted">| Registry #' + r7Esc(lc.registry_id)
            + ' | Source: ' + r7Esc(lc.source_type || '—')
            + ' | Classification: ' + r7Esc(lc.classification || '—')
            + ' | Lifecycle: ' + r7Esc(lc.lifecycle_status || '—')
            + ' | Governance: ' + r7Esc(lc.governance_status || '—') + '</span>'
            + '<div class="mt-1"><strong>Assigned Control Families:</strong> ' + directFamsHtml + '</div>'
            + '<div class="mt-1 text-muted">'
            + 'Approved Mappings: <strong>' + r7Esc(sum.approved_mappings || 0) + '</strong>'
            + ' | Non-Approved: <strong>' + r7Esc(sum.non_approved_mappings || 0) + '</strong>'
            + ' | Control Families: <strong>' + r7Esc(sum.distinct_families || 0) + '</strong>'
            + ' | Scoped Implementations: <strong>' + r7Esc(sum.scoped_implementations || 0) + '</strong>'
            + ' | Dependent Measures: <strong>' + r7Esc(sum.distinct_measures || 0) + '</strong>'
            + '</div></div>';

        if (!mappings.length) {
            html += '<div class="alert alert-secondary py-2 small mb-0">No Enterprise Control mappings exist for this Legacy Control.</div>';
            return html;
        }

        html += '<div class="d-flex flex-column gap-3">';
        mappings.forEach(function (m) {
            var confTxt = (m.mapping_confidence !== null && m.mapping_confidence !== undefined)
                ? (' (' + Math.round(Number(m.mapping_confidence) * 100) + '%)')
                : '';
            var borderCls = m.is_approved ? 'border-success' : 'border-warning';

            // Level 3: Control Families
            var famsHtml = '';
            if (Array.isArray(m.families) && m.families.length) {
                famsHtml = m.families.map(function (f) {
                    return '<span class="badge bg-primary me-1 mb-1">'
                        + r7Esc(f.family_code) + ' — ' + r7Esc(f.family_name)
                        + ' <span class="opacity-75">(' + r7Esc(f.lifecycle_status) + ')</span>'
                        + '</span>'
                        + ' <a href="javascript:void(0);" class="small me-2 r7-jump-family-link" data-family-id="' + f.id + '">Open in Control Family</a>';
                }).join('');
            } else {
                famsHtml = '<span class="text-muted small fst-italic">No Control Family assigned</span>';
            }

            // Level 4 & 5: Implementations & Dependent Control Measures
            var implsHtml = '';
            if (Array.isArray(m.implementations) && m.implementations.length) {
                implsHtml = m.implementations.map(function (imp) {
                    var suppTxt = (Array.isArray(imp.supporting_teams) && imp.supporting_teams.length)
                        ? imp.supporting_teams.map(function (st) { return r7Esc(st.team_name); }).join(', ')
                        : 'None';
                    var measuresHtml = '';
                    if (Array.isArray(imp.measures) && imp.measures.length) {
                        var mRows = imp.measures.map(function (ms) {
                            var wtTxt = (ms.weight_l !== null && ms.weight_i !== null)
                                ? (r7Esc(ms.weight_l) + ' / ' + r7Esc(ms.weight_i))
                                : '—';
                            var mandBadge = ms.is_mandatory
                                ? '<span class="badge bg-dark">Mandatory</span>'
                                : '<span class="badge bg-light text-dark border">Optional</span>';
                            var critCls = ms.criticality === 'critical' ? 'bg-danger' : (ms.criticality === 'high' ? 'bg-warning text-dark' : 'bg-secondary');
                            return '<tr>'
                                + '<td><strong>' + r7Esc(ms.measure_code) + '</strong></td>'
                                + '<td><div>' + r7Esc(ms.measure_name) + '</div>'
                                + (ms.description ? '<small class="text-muted">' + r7Esc(ms.description) + '</small>' : '') + '</td>'
                                + '<td class="text-nowrap">' + mandBadge + ' <span class="badge ' + critCls + '">' + r7Esc(ms.criticality) + '</span></td>'
                                + '<td class="text-center text-nowrap">' + wtTxt + '</td>'
                                + '<td class="text-center"><span class="badge bg-light text-dark border">' + r7Esc(ms.definition_status) + '</span></td>'
                                + '<td class="text-center">' + r7ImplStatusBadge(ms.implementation_status) + '</td>'
                                + '<td class="text-center">' + r7AssessBadge(ms.assessment) + '</td>'
                                + '<td class="text-center">' + r7ApprovalBadge(ms.assessment) + '</td>'
                                + '<td class="text-center">' + r7EvidenceBadge(ms.evidence) + '</td>'
                                + '</tr>';
                        }).join('');
                        measuresHtml = '<div class="mt-2">'
                            + '<div class="d-flex justify-content-between align-items-center mb-1">'
                            + '<span class="fw-semibold small">Level 5 — Control Measures (' + imp.measures.length + ')</span>'
                            + '<a class="btn btn-xs btn-outline-primary" href="../control-management/assessments.php?library_control_id=' + m.enterprise_control_id + '">Open Assessments</a>'
                            + '</div>'
                            + '<div class="table-responsive"><table class="table table-sm table-bordered mb-0 small">'
                            + '<thead class="table-light"><tr>'
                            + '<th>Code</th><th>Measure</th><th>Mandatory / Crit</th><th>Weight (L/I)</th>'
                            + '<th>Defined</th><th>Implemented</th><th>Assessed</th><th>Approved</th><th>Evidence</th>'
                            + '</tr></thead><tbody>' + mRows + '</tbody></table></div></div>';
                    } else {
                        measuresHtml = '<div class="mt-2 text-muted small fst-italic">No Control Measures configured for this Implementation.</div>';
                    }

                    return '<div class="border rounded p-2 mt-2 bg-white">'
                        + '<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 small">'
                        + '<div><strong>Level 4 — Implementation #' + r7Esc(imp.implementation_id) + '</strong> '
                        + '<span class="badge bg-' + (imp.status === 'active' ? 'success' : 'secondary') + '">' + r7Esc(imp.status) + '</span> '
                        + '<span class="text-muted">Scope: ' + r7Esc(imp.scope_type) + ' #' + r7Esc(imp.scope_id) + ' | Cycle: ' + r7Esc(imp.assessment_cycle) + '</span></div>'
                        + '<a class="btn btn-xs btn-outline-secondary" href="../control-management/implementations.php?library_control_id=' + m.enterprise_control_id + '">Open Implementation</a>'
                        + '</div>'
                        + '<div class="small text-muted mt-1">'
                        + 'Primary Team: <strong>' + r7Esc(imp.primary_team_name) + '</strong>'
                        + ' | Supporting Teams: ' + suppTxt
                        + ' | Control Owner: <strong>' + r7Esc(imp.owner_name || 'Unassigned') + '</strong>'
                        + '</div>'
                        + measuresHtml
                        + '</div>';
                }).join('');
            } else {
                implsHtml = '<div class="text-muted small fst-italic mt-1">No Implementations in your scope for this Enterprise Control.</div>';
            }

            html += '<div class="border rounded p-3 ' + borderCls + '">'
                + '<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">'
                + '<div>'
                + r7MappingBadge(m.mapping_status) + ' '
                + '<span class="badge bg-info text-dark">' + r7Esc(m.mapping_type) + confTxt + '</span> '
                + '<strong>#' + r7Esc(m.enterprise_control_id) + ' ' + r7Esc(m.enterprise_code) + '</strong> — ' + r7Esc(m.enterprise_title)
                + '</div>'
                + '<small class="text-muted">' + r7Esc(m.framework) + (m.approved_at ? (' | Approved: ' + r7Esc(m.approved_at)) : '') + '</small>'
                + '</div>'
                + '<div class="mb-2"><span class="fw-semibold small me-2">Level 3 — Control Families:</span>' + famsHtml + '</div>'
                + '<div><span class="fw-semibold small">Level 4 — Implementations (' + (m.implementations ? m.implementations.length : 0) + '):</span>' + implsHtml + '</div>'
                + '</div>';
        });
        html += '</div>';
        return html;
    }

    function r7FetchTraceability(controlId, bodyEl) {
        bodyEl.innerHTML = '<div class="text-muted small"><i class="fa fa-spinner fa-spin me-1"></i>Loading Control Family &amp; Measure Traceability...</div>';
        fetch('../control-management/api/index.php?resource=legacy_traceability&framework_control_id=' + encodeURIComponent(controlId), { credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (res) {
                if (!res || !res.ok || !res.data) {
                    bodyEl.setAttribute('data-loaded', '0');
                    bodyEl.innerHTML = '<div class="alert alert-danger py-2 small mb-0">'
                        + '<strong>Unable to load traceability:</strong> ' + r7Esc((res && res.error) || 'Unexpected API error.')
                        + ' <button type="button" class="btn btn-xs btn-outline-danger ms-2 r7-trace-retry-btn" data-control-id="' + r7Esc(controlId) + '">Retry</button></div>';
                    return;
                }
                bodyEl.setAttribute('data-loaded', '1');
                bodyEl.innerHTML = r7RenderTraceability(res.data);
            })
            .catch(function () {
                bodyEl.setAttribute('data-loaded', '0');
                bodyEl.innerHTML = '<div class="alert alert-danger py-2 small mb-0">'
                    + '<strong>Network error:</strong> Unable to load Control Family &amp; Measure Traceability.'
                    + ' <button type="button" class="btn btn-xs btn-outline-danger ms-2 r7-trace-retry-btn" data-control-id="' + r7Esc(controlId) + '">Retry</button></div>';
            });
    }

    document.addEventListener('click', function (e) {
        var toggleBtn = e.target.closest('.r7-trace-toggle-btn');
        if (toggleBtn) {
            var cid = toggleBtn.getAttribute('data-control-id');
            var card = toggleBtn.closest('.r7-legacy-traceability-card');
            var bodyEl = card ? card.querySelector('.r7-trace-body') : null;
            if (!bodyEl) return;
            var isHidden = bodyEl.classList.contains('d-none');
            if (isHidden) {
                bodyEl.classList.remove('d-none');
                toggleBtn.setAttribute('aria-expanded', 'true');
                toggleBtn.innerHTML = '<i class="fa fa-chevron-up me-1"></i>Hide Traceability';
                if (bodyEl.getAttribute('data-loaded') !== '1') {
                    r7FetchTraceability(cid, bodyEl);
                }
            } else {
                bodyEl.classList.add('d-none');
                toggleBtn.setAttribute('aria-expanded', 'false');
                toggleBtn.innerHTML = '<i class="fa fa-chevron-down me-1"></i>Show Traceability';
            }
            return;
        }
        var retryBtn = e.target.closest('.r7-trace-retry-btn');
        if (retryBtn) {
            var rCid = retryBtn.getAttribute('data-control-id');
            var rCard = retryBtn.closest('.r7-legacy-traceability-card');
            var rBody = rCard ? rCard.querySelector('.r7-trace-body') : null;
            if (rBody) r7FetchTraceability(rCid, rBody);
            return;
        }
        var jumpLink = e.target.closest('.r7-jump-family-link');
        if (jumpLink && typeof window.govOpenControlFamilyTab === 'function') {
            window.govOpenControlFamilyTab(Number(jumpLink.getAttribute('data-family-id')));
            return;
        }
        var jumpManage = e.target.closest('.r7-jump-manage-link');
        if (jumpManage && typeof window.govOpenLegacyManageTab === 'function') {
            window.govOpenLegacyManageTab(
                Number(jumpManage.getAttribute('data-family-id') || 0),
                Number(jumpManage.getAttribute('data-fcid') || 0)
            );
        }
    });

    // R1 / P6: Render inline L1 Control Family -> L2 Legacy Security Control -> L3 Control Measures directly on Legacy Details
    function p6RenderInlineHierarchy(data) {
        var lc = data.legacy_control || {};
        var sum = data.summary || {};
        var directFams = lc.direct_families || [];
        var directMsrs = data.direct_measures || lc.direct_measures || [];
        var srcFws = lc.source_frameworks || [];
        var maps = data.enterprise_mappings || [];

        var famBadges = directFams.length
            ? directFams.map(function (f) {
                return '<a href="javascript:void(0)" class="badge bg-primary text-decoration-none me-1 r7-jump-family-link" data-family-id="' + r7Esc(f.id) + '">' + r7Esc(f.family_code) + ' — ' + r7Esc(f.family_name) + '</a>';
            }).join('')
            : '<span class="badge bg-light text-muted border">No Direct Family</span>';

        var fwBadges = srcFws.length
            ? srcFws.map(function (fw) {
                return '<span class="badge bg-light text-dark border me-1">' + r7Esc(fw.framework_name) + (fw.reference_name ? (' · ' + r7Esc(fw.reference_name)) : '') + '</span>';
            }).join('')
            : '<span class="badge bg-light text-muted border">Legacy Source</span>';

        var firstFamId = directFams.length ? directFams[0].id : 0;
        var manageLink = '<a href="javascript:void(0)" class="btn btn-xs btn-outline-primary ms-2 r7-jump-manage-link" data-family-id="' + r7Esc(firstFamId) + '" data-fcid="' + r7Esc(lc.framework_control_id) + '">Manage Measures</a>';

        var html = '<div class="small">';
        html += '<div class="mb-2"><strong>L1 — Control Family:</strong> ' + famBadges
            + ' <span class="ms-2 text-muted">| Source: ' + fwBadges + '</span>'
            + ' <span class="ms-2 text-muted">| Direct Measures (L3): <strong>' + r7Esc(directMsrs.length) + '</strong>'
            + ' | Enterprise Lineage: <strong>' + r7Esc(sum.total_mappings || 0) + '</strong></span>'
            + manageLink + '</div>';

        // Direct Legacy Security Control -> Control Measures (Migration 146)
        html += '<div class="border rounded p-2 bg-white mb-2">';
        html += '<div><strong>L2 — Legacy Security Control:</strong> <span class="badge bg-secondary me-1">Legacy</span><strong>#' + r7Esc(lc.framework_control_id) + '</strong>'
            + (lc.control_number ? (' <code>' + r7Esc(lc.control_number) + '</code>') : '')
            + ' — ' + r7Esc(lc.short_name || '') + '</div>';
        html += '<div class="mt-1"><strong>L3 — Direct Control Measures (' + directMsrs.length + '):</strong>';
        if (directMsrs.length) {
            html += '<ul class="list-unstyled mb-0 ps-3 mt-1">' + directMsrs.map(function (ms) {
                return '<li><i class="fa fa-check-circle text-success me-1"></i><strong>' + r7Esc(ms.measure_code) + '</strong> — ' + r7Esc(ms.measure_name)
                    + ' <span class="badge bg-light text-dark border">' + r7Esc(ms.measure_type || 'preventive') + '</span>'
                    + ' <span class="badge bg-secondary">' + r7Esc(ms.criticality || 'normal') + '</span></li>';
            }).join('') + '</ul>';
        } else {
            html += '<div class="text-muted ps-3 fst-italic">No direct Control Measures mapped to this Legacy Security Control yet.</div>';
        }
        html += '</div></div>';

        if (!maps.length) {
            html += '</div>';
            return html;
        }

        html += '<div class="d-flex flex-column gap-2">';
        maps.forEach(function (m) {
            var msrs = m.catalog_measures || [];
            var msrHtml = msrs.length
                ? '<ul class="list-unstyled mb-0 ps-3 mt-1">' + msrs.map(function (ms) {
                    return '<li><i class="fa fa-check-circle text-info me-1"></i><strong>' + r7Esc(ms.measure_code) + '</strong> — ' + r7Esc(ms.measure_name)
                        + ' <span class="badge bg-secondary">' + r7Esc(ms.criticality || 'normal') + '</span></li>';
                }).join('') + '</ul>'
                : '<div class="text-muted ps-3 fst-italic">No L3 Control Measures mapped to this Enterprise Control yet.</div>';
            var impls = m.implementations || [];
            var implTeams = impls.map(function (imp) {
                return '#' + r7Esc(imp.implementation_id) + ' (' + r7Esc(imp.primary_team_name || 'Unassigned') + ')';
            }).join(', ');
            html += '<div class="border rounded p-2 bg-light">'
                + '<div><strong>Enterprise Lineage (Read-Only):</strong> '
                + '<span class="badge bg-success me-1">' + r7Esc(m.mapping_status) + '</span>'
                + '<span class="badge bg-info text-dark me-1">' + r7Esc(m.mapping_type) + '</span>'
                + '<strong>' + r7Esc(m.enterprise_code) + '</strong> — ' + r7Esc(m.enterprise_title)
                + ' <span class="text-muted">(Impls in scope: ' + impls.length + (implTeams ? (': ' + implTeams) : '') + ')</span></div>'
                + '<div class="mt-1"><strong>Enterprise Catalog Measures (' + msrs.length + '):</strong>' + msrHtml + '</div>'
                + '</div>';
        });
        html += '</div></div>';
        return html;
    }

    window.p6HydrateInlineLegacyTraceability = function () {
        var cards = document.querySelectorAll('#active-controls .r7-legacy-traceability-card');
        if (!cards.length) return;
        var ids = [];
        var cardById = {};
        cards.forEach(function (card) {
            var btn = card.querySelector('.r7-trace-toggle-btn');
            var bodyEl = card.querySelector('.r7-trace-body');
            if (!btn || !bodyEl || bodyEl.getAttribute('data-loaded') === '1') return;
            var cid = Number(btn.getAttribute('data-control-id') || 0);
            if (cid > 0) {
                ids.push(cid);
                cardById[cid] = { btn: btn, body: bodyEl };
                bodyEl.classList.remove('d-none');
                btn.setAttribute('aria-expanded', 'true');
                btn.innerHTML = '<i class="fa fa-chevron-up me-1"></i>Hide Traceability';
                bodyEl.innerHTML = '<div class="text-muted small"><i class="fa fa-spinner fa-spin me-1"></i>Loading L1 → L2 → L3 Hierarchy...</div>';
            }
        });
        if (!ids.length) return;

        fetch('../control-management/api/index.php?resource=legacy_traceability&framework_control_ids=' + encodeURIComponent(ids.join(',')), { credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (res) {
                if (!res || !res.ok || !res.data) return;
                ids.forEach(function (cid) {
                    var item = cardById[cid];
                    if (!item) return;
                    if (res.data[cid]) {
                        item.body.setAttribute('data-loaded', '1');
                        item.body.innerHTML = p6RenderInlineHierarchy(res.data[cid]);
                    } else {
                        item.body.setAttribute('data-loaded', '1');
                        item.body.innerHTML = '<div class="text-muted small fst-italic">Grandfathered Legacy Control #' + r7Esc(cid) + ' — No standardized hierarchy mapping in scope.</div>';
                    }
                });
            })
            .catch(function () {
                ids.forEach(function (cid) {
                    var item = cardById[cid];
                    if (item) {
                        item.body.setAttribute('data-loaded', '0');
                        item.body.innerHTML = '<div class="text-danger small">Unable to auto-load hierarchy. Click Show Traceability to retry.</div>';
                    }
                });
            });
    };
})();







