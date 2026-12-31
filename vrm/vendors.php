<?php
    /* This Source Code Form is subject to the terms of the Mozilla Public
    * License, v. 2.0. If a copy of the MPL was not distributed with this
    * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

    require_once(realpath(__DIR__ . '/../includes/renderutils.php'));
    require_once(realpath(__DIR__ . '/includes/vrm_ui_access.php'));
    require_once(realpath(__DIR__ . '/includes/vrm_api_security.php'));
    vrm_page_require_module_access('../index.php');
    $vrm_csrf_token = vrm_csrf_token();
    render_header_and_sidebar(
        ['tabs:logic', 'easyui', 'datatables', 'datatables:rowgroup', 'datatables:rowreorder', 'select2', 'CUSTOM:common.js', 'CUSTOM:vrm_helpers.js', 'CUSTOM:vrm.js'],
        [],
        '',
        'VendorRiskManagement',
        'VRMVendors'
    );

    require_once(realpath(__DIR__ . '/includes/vrm_lang.php'));

?>
<div class="row vrm_vendors">
    <div class="col-12">
        <style>
        #vendors_table thead tr.vrm-dt-filter-row th,
        #assessments_table thead tr.vrm-dt-filter-row th {
            padding: .35rem .25rem;
            vertical-align: middle;
            background: #f8f9fa;
        }
        #vendors_table thead tr.vrm-dt-filter-row input,
        #vendors_table thead tr.vrm-dt-filter-row select,
        #assessments_table thead tr.vrm-dt-filter-row input,
        #assessments_table thead tr.vrm-dt-filter-row select {
            width: 100%;
        }
        .vrm-assessment-vendor-picker .select2-container {
            width: 100% !important;
        }
        #assessment-dialog .select2-container--open .select2-dropdown {
            z-index: 1060;
        }
        </style>
        <div class="mt-2">
            <h3><?= vrm_lang_esc('VrmVendorsPageTitle', 'Third-Party Risk Management - Assessments & vendors') ?></h3>
            <p class="text-muted"><?= vrm_lang_esc('VrmVendorsPageSubtitle', 'Manage third parties and create risk assessment reports') ?></p>
        </div>
        <div class="mt-2">
            <nav class="nav nav-tabs">
                <a class="nav-link active" id="assessments-tab" data-bs-toggle="tab" data-bs-target="#assessments" type="button" role="tab" aria-controls="assessments" aria-selected="true"><?= vrm_lang_esc('VrmAssessmentsTab', 'Assessments') ?></a>
                <a class="nav-link" id="vendors-tab" data-bs-toggle="tab" data-bs-target="#vendors" type="button" role="tab" aria-controls="vendors" aria-selected="false"><?= vrm_lang_esc('VrmVendorsTab', 'Vendors') ?></a>
            </nav>
        </div>
        <div class="tab-content cust-tab-content" id="content" >
            <div class="tab-pane settings_tab card-body my-2 border" id="vendors" role="tabpanel" aria-labelledby="vendors-tab">
                <div class="text-end mb-1">
                    <button type="button" class="btn btn-dark add_vendor"><?= vrm_lang_esc('VrmAddVendor', 'Add vendor') ?></button>
                </div>
                <table class="table table-bordered table-striped table-condensed" width="100%" id="vendors_table" >
                    <thead>
                        <tr>
                            <th width="5%" class="text-center" data-name="id"><?= vrm_lang_esc('VrmVendorId', 'Vendor ID') ?></th>
                            <th width="16%" data-name="name"><?= vrm_lang_esc('VrmVendorNameTh', 'Vendor name') ?></th>
                            <th width="12%" data-name="service_type"><?= vrm_lang_esc('VrmServiceType', 'Service type') ?></th>
                            <th width="10%" data-name="criticality"><?= vrm_lang_esc('VrmCriticality', 'Criticality') ?></th>
                            <th width="12%" data-name="owner"><?= vrm_lang_esc('VrmOwner', 'Owner') ?></th>
                            <th width="8%" data-name="status"><?= vrm_lang_esc('VrmFilterStatus', 'Status') ?></th>
                            <th width="11%" data-name="created_at"><?= vrm_lang_esc('VrmCreated', 'Created') ?></th>
                            <th width="12%" class="text-center" data-name="actions"><?= vrm_lang_esc('VrmActions', 'Actions') ?></th>
                            <th width="14%" class="text-center" data-name="process"><?= vrm_lang_esc('VrmProcess', 'Process') ?></th>
                        </tr>
                    </thead>
                    <tbody>
                    </tbody>
                </table>
            </div>
            <div class="tab-pane active card-body my-2 border" id="assessments" role="tabpanel" aria-labelledby="assessments-tab">
                <div class="text-end mb-1">
                    <button type="button" class="btn btn-dark add_assessment"><?= vrm_lang_esc('VrmNewRiskAssessmentReport', 'New risk assessment report') ?></button>
                </div>
                <table class="table table-bordered table-striped table-condensed" width="100%" id="assessments_table" >
                    <thead>
                        <tr>
                            <th width="12%" data-name="assessment_display_id"><?= vrm_lang_esc('VrmAssessmentId', 'Assessment ID') ?></th>
                            <th width="14%" data-name="assessment_name"><?= vrm_lang_esc('VrmAssessmentReportName', 'Assessment report name') ?></th>
                            <th width="12%" data-name="vendor_name"><?= vrm_lang_esc('VrmFilterVendor', 'Vendor') ?></th>
                            <th width="6%" data-name="assessment_year"><?= vrm_lang_esc('VrmYear', 'Year') ?></th>
                            <th width="11%" data-name="status_display"><?= vrm_lang_esc('VrmStatus', 'Status') ?></th>
                            <th width="10%" data-name="requested_by_name"><?= vrm_lang_esc('VrmRequestedBy', 'Requested by') ?></th>
                            <th width="12%" data-name="additional_stakeholder_name">Additional Stakeholders</th>
                            <th width="9%" data-name="created_at"><?= vrm_lang_esc('VrmCreated', 'Created') ?></th>
                            <th width="14%" class="text-center" data-name="actions"><?= vrm_lang_esc('VrmActions', 'Actions') ?></th>
                        </tr>
                    </thead>
                    <tbody>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<!-- Add/Edit Vendor Dialog -->
<div id="vendor-dialog" class="modal fade" tabindex="-1" role="dialog">
    <div class="modal-dialog modal-lg" role="document">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title">Vendor Information</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <form id="vendor-form">
                    <input type="hidden" id="vendor_id" name="vendor_id">
                    <?= vrm_csrf_token_field() ?>
                    
                    <div class="row mb-3">
                        <div class="col-md-6">
                            <label for="vendor_name" class="form-label">Vendor Name *</label>
                            <input type="text" class="form-control" id="vendor_name" name="name" required>
                        </div>
                        <div class="col-md-6">
                            <label for="vendor_service_type" class="form-label">Service Type</label>
                            <input type="text" class="form-control" id="vendor_service_type" name="service_type" placeholder="e.g., Cloud Hosting, Software, Consulting">
                        </div>
                    </div>
                    
                    <div class="row mb-3">
                        <div class="col-md-6">
                            <label for="vendor_criticality" class="form-label">Criticality *</label>
                            <select class="form-select" id="vendor_criticality" name="criticality" required>
                                <option value="">Select Criticality</option>
                                <option value="Low">Low</option>
                                <option value="Medium" selected>Medium</option>
                                <option value="High">High</option>
                                <option value="Critical">Critical</option>
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label for="vendor_owner" class="form-label">Owner</label>
                            <select class="form-select" id="vendor_owner" name="owner">
                                <option value="">No owner assigned</option>
                            </select>
                            <div class="form-text">Choose a user from the system (enabled accounts).</div>
                        </div>
                    </div>
                    
                    <div class="row mb-3">
                        <div class="col-md-6">
                            <label for="vendor_status" class="form-label">Status *</label>
                            <select class="form-select" id="vendor_status" name="status" required>
                                <option value="">Select Status</option>
                                <option value="Active" selected>Active</option>
                                <option value="Inactive">Inactive</option>
                                <option value="Under Review">Under Review</option>
                            </select>
                        </div>
                    </div>
                </form>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-primary" id="save-vendor">Save Vendor</button>
            </div>
        </div>
    </div>
</div>

<!-- New Assessment Dialog -->
<div id="assessment-dialog" class="modal fade" tabindex="-1" role="dialog">
    <div class="modal-dialog modal-lg" role="document">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title">New Third-Party Risk Assessment</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <form id="assessment-form">
                    <input type="hidden" id="assessment_record_id" value="">
                    <?= vrm_csrf_token_field() ?>
                    <div class="row mb-3">
                        <div class="col-md-6">
                            <label for="vendorSelect" class="form-label">Select Vendor</label>
                            <div class="vrm-assessment-vendor-picker">
                                <select name="vendor_id" id="vendorSelect" class="form-control"></select>
                            </div>
                            <div class="form-text">Type to search vendors or create a new one inline.</div>
                        </div>
                        <div class="col-md-6">
                            <label for="assessment_year" class="form-label">Assessment Year *</label>
                            <input type="number" class="form-control" id="assessment_year" name="assessment_year" min="2020" max="2030" required>
                        </div>
                    </div>
                    
                    <div class="row mb-3">
                        <div class="col-md-12">
                            <label for="assessment_name" class="form-label">Assessment Name *</label>
                            <input type="text" class="form-control" id="assessment_name" name="assessment_name" placeholder="e.g., Annual Risk Assessment 2024">
                        </div>
                    </div>

                    <div class="row mb-3">
                        <div class="col-md-12">
                            <label for="assessment_additional_stakeholder_user_id" class="form-label">Additional Stakeholders *</label>
                            <select class="form-select" id="assessment_additional_stakeholder_user_id" name="additional_stakeholder_user_id" required>
                                <option value="">Select additional stakeholder</option>
                            </select>
                            <div class="form-text">Select one system user as an additional stakeholder for this assessment.</div>
                        </div>
                    </div>

                    <div class="row mb-3">
                        <div class="col-md-12">
                            <label for="assessment_implementation_team_id" class="form-label">Trách nhiệm thực hiện (team)</label>
                            <select class="form-select" id="assessment_implementation_team_id" name="implementation_team_id">
                                <option value="">Select Team</option>
                            </select>
                            <div class="form-text">Team chịu trách nhiệm thực hiện các biện pháp xử lý rủi ro của đánh giá này. Nếu chọn, team này sẽ được gán làm Trách nhiệm thực hiện cho các rủi ro được tạo từ template set.</div>
                        </div>
                    </div>

                    <div class="row mb-3" id="assessment_template_set_row">
                        <div class="col-md-12">
                            <label for="assessment_template_table_id" class="form-label">Risk Template Set</label>
                            <select class="form-select" id="assessment_template_table_id" name="template_table_id">
                                <option value="">— No template set —</option>
                            </select>
                            <div class="form-text">Choose a set from <a href="risk_template_tables.php" target="_blank" rel="noopener">Risk Template Sets</a> (opens in new tab). Leave blank to create an empty assessment without auto-added risks.</div>
                        </div>
                        <div class="col-md-12 mt-2">
                            <div class="border rounded p-2 bg-light small" id="assessment_template_preview" style="display:none;">
                                <strong>Templates in this set:</strong>
                                <ul class="mb-0 ps-3" id="assessment_template_preview_list"></ul>
                            </div>
                        </div>
                    </div>
                    
                    <div class="alert alert-info">
                        <i class="fas fa-info-circle"></i> 
                        <strong>Note:</strong> Risks are copied as independent snapshots (no live link to templates). Edit ratings on the risk assessment screen.
                    </div>
                </form>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-primary" id="create-assessment">Create Assessment Report</button>
            </div>
        </div>
    </div>
</div>

<!-- Assessment Template Required Notice -->
<div id="assessment-template-required-dialog" class="modal fade" tabindex="-1" role="dialog" aria-hidden="true">
    <div class="modal-dialog" role="document">
        <div class="modal-content">
            <div class="modal-header bg-danger text-white">
                <h5 class="modal-title">Thông báo</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <p class="mb-0">Bạn vừa tạo báo cáo đánh giá rủi ro mà không chọn bảng rủi ro mẫu</p>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-success" id="assessment-template-required-ok">OK</button>
                <button type="button" class="btn btn-secondary" id="assessment-template-required-cancel">Cancel</button>
                <button type="button" class="btn btn-primary" id="assessment-template-required-select">Chọn bảng rủi ro mẫu</button>
            </div>
        </div>
    </div>
</div>

<script>
window.VRM_CSRF = <?= json_encode($vrm_csrf_token, JSON_THROW_ON_ERROR) ?>;
function vrmPostData(payload) {
    var d = payload || {};
    if (window.VRM_CSRF) {
        d.csrf_token = window.VRM_CSRF;
    }
    return d;
}
$(document).ready(function() {
    /** Clone header filter row (orderCellsTop). dtGetter() returns DataTable API after init. */
    function vrmAttachHeadFilterRow($table, dtGetter) {
        var $thead = $table.find('thead');
        $thead.find('tr:first').clone(true).appendTo($thead).addClass('vrm-dt-filter-row');
        var $hdr = $thead.find('tr:first th');
        $thead.find('tr.vrm-dt-filter-row th').each(function(i) {
            var $th = $(this);
            var name = $th.attr('data-name') || '';
            var label = $hdr.eq(i).text().trim();
            $th.empty();
            if (name === 'actions') {
                $th.html('<span class="text-muted small">—</span>');
                return;
            }
            var $ctl;
            if (name === 'criticality') {
                $ctl = $('<select class="form-select form-select-sm"></select>').html(
                    '<option value="">—</option>'
                    + '<option value="Low">Low</option>'
                    + '<option value="Medium">Medium</option>'
                    + '<option value="High">High</option>'
                    + '<option value="Critical">Critical</option>'
                );
            } else if (name === 'status' && $table.attr('id') === 'vendors_table') {
                $ctl = $('<select class="form-select form-select-sm"></select>').html(
                    '<option value="">—</option>'
                    + '<option value="Active">Active</option>'
                    + '<option value="Inactive">Inactive</option>'
                    + '<option value="Under Review">Under Review</option>'
                );
            } else {
                $ctl = $('<input type="text" class="form-control form-control-sm" />').attr('placeholder', label);
            }
            $th.append($ctl);
            $ctl.on('input change', function() {
                var v = ($(this).val() || '').trim();
                var dt = dtGetter();
                if (dt) {
                    dt.column(i).search(v).draw();
                }
            });
        });
    }

    var vendorsTable;
    vrmAttachHeadFilterRow($('#vendors_table'), function() { return vendorsTable; });
    vendorsTable = $('#vendors_table').DataTable({
        ajax: {
            url: '../vrm/api/vendors_api.php',
            type: 'POST',
            data: { action: 'list' },
            dataSrc: vrmDtAjaxDataSrc
        },
        processing: false,
        serverSide: false,
        orderCellsTop: true,
        scrollX: true,
        columns: [
            { data: 'id', className: 'text-center' },
            { data: 'name' },
            { data: 'service_type' },
            {
                data: 'criticality',
                render: function(data) {
                    var colors = {
                        'Low': 'success',
                        'Medium': 'warning',
                        'High': 'danger',
                        'Critical': 'dark'
                    };
                    return '<span class="badge bg-' + colors[data] + '">' + data + '</span>';
                }
            },
            { data: 'owner' },
            {
                data: 'status',
                render: function(data) {
                    var colors = {
                        'Active': 'success',
                        'Inactive': 'secondary',
                        'Under Review': 'warning'
                    };
                    return '<span class="badge bg-' + colors[data] + '">' + data + '</span>';
                }
            },
            { data: 'created_at' },
            {
                data: null,
                orderable: false,
                searchable: false,
                className: 'text-center',
                render: function(data, type, row) {
                    var rid = row && row.id != null ? row.id : '';
                    if (rid === '') {
                        return '';
                    }
                    return '<div class="d-flex flex-wrap gap-1 justify-content-center align-items-center">' +
                        '<button type="button" class="btn btn-sm btn-primary edit-vendor" data-id="' + rid + '">Edit</button>' +
                        '<button type="button" class="btn btn-sm btn-danger delete-vendor" data-id="' + rid + '">Delete</button>' +
                        '</div>';
                }
            },
            {
                data: null,
                orderable: false,
                searchable: false,
                className: 'text-center',
                render: function(data, type, row) {
                    var rid = row && row.id != null ? row.id : '';
                    if (rid === '') {
                        return '';
                    }
                    return '<div class="d-flex flex-wrap gap-1 justify-content-center align-items-center">' +
                        '<button type="button" class="btn btn-sm btn-success create-assessment" data-id="' + rid + '">Create Assessment Report</button>' +
                        '</div>';
                }
            }
        ],
        responsive: false,
        pageLength: 25
    });

    var assessmentsTable;
    vrmAttachHeadFilterRow($('#assessments_table'), function() { return assessmentsTable; });
    assessmentsTable = $('#assessments_table').DataTable({
        ajax: {
            url: '../vrm/api/assessments_api.php',
            type: 'POST',
            data: { action: 'list' },
            dataSrc: vrmDtAjaxDataSrc
        },
        processing: false,
        serverSide: false,
        order: [[7, 'desc']],
        orderCellsTop: true,
        scrollX: true,
        columns: [
            { data: 'assessment_display_id' },
            { data: 'assessment_name' },
            { data: 'vendor_name' },
            { data: 'assessment_year', type: 'num' },
            {
                data: 'status_display',
                render: function (data, type, row) {
                    var label = (data && String(data).trim() !== '')
                        ? String(data)
                        : ((row && row.status) ? String(row.status) : '—');
                    if (type === 'sort' || type === 'filter' || type === 'type') {
                        return label;
                    }
                    var raw = row && row.status ? String(row.status) : '';
                    var badgeClass = 'bg-secondary';
                    if (raw === 'Draft') {
                        badgeClass = 'bg-light text-dark border';
                    } else if (raw === 'FINAL_APPROVED' || raw === 'Approved' || raw === 'Signed') {
                        badgeClass = 'bg-success';
                    } else if (raw === 'Rejected') {
                        badgeClass = 'bg-danger';
                    } else if (raw === 'PENDING_TEAM_LEADER_APPROVAL' || raw === 'Pending_Approval' || raw === 'Submitted') {
                        badgeClass = 'bg-warning text-dark';
                    } else if (raw === 'REVIEW_IN_PROGRESS' || raw === 'IN_REVIEW' || raw === 'Under_Review') {
                        badgeClass = 'bg-info text-dark';
                    } else if (raw === 'ASSIGNED_TO_TEAM_LEADER' || raw === 'Assigned') {
                        badgeClass = 'bg-primary';
                    }
                    return '<span class="badge ' + badgeClass + '">' + label + '</span>';
                }
            },
            { data: 'requested_by_name' },
            {
                data: 'additional_stakeholder_name',
                render: function(data, type, row) {
                    if (data && String(data).trim() !== '') {
                        return data;
                    }
                    if (row && row.additional_stakeholder_user_id) {
                        return 'User #' + row.additional_stakeholder_user_id;
                    }
                    return '';
                }
            },
            { data: 'created_at', type: 'date' },
            {
                data: null,
                orderable: false,
                searchable: false,
                className: 'text-center',
                render: function(data, type, row) {
                    var rid = row && row.id != null ? row.id : '';
                    if (rid === '') {
                        return '';
                    }
                    return '<div class="d-flex flex-wrap gap-1 justify-content-center align-items-center">' +
                        '<button type="button" class="btn btn-sm btn-primary edit-assessment" data-id="' + rid + '">Edit</button>' +
                        '<a href="risk_assessment.php?id=' + rid + '" class="btn btn-sm btn-info" style="color:#000">View/Edit Risk in Report</a>' +
                        '</div>';
                }
            }
        ],
        responsive: false,
        pageLength: 25
    });

    VrmVendorSelect.init({
        selectSelector: '#vendorSelect',
        modalSelector: '#assessment-dialog',
        searchUrl: '../vrm/actions/search_vendors.php',
        createUrl: '../vrm/actions/create_vendor.php',
        csrfToken: window.VRM_CSRF || '',
        placeholder: 'Select or type vendor...',
        onChange: function() {
            suggestTemplateSetForVendor();
        },
        onCreated: function() {
            vendorsTable.ajax.reload(null, false);
        }
    });

    if (window.location.hash === '#vendors') {
        var vendorsTabEl = document.getElementById('vendors-tab');
        if (vendorsTabEl && typeof bootstrap !== 'undefined' && bootstrap.Tab) {
            bootstrap.Tab.getOrCreateInstance(vendorsTabEl).show();
        }
    }

    function loadVendorOwners(done) {
        $.ajax({
            url: '../vrm/api/vendors_api.php',
            type: 'POST',
            data: { action: 'list_users' },
            dataType: 'text',
            success: function(response) {
                var data;
                try {
                    data = typeof response === 'string' ? JSON.parse(response) : response;
                } catch (e) {
                    if (typeof done === 'function') {
                        done();
                    }
                    return;
                }
                var $sel = $('#vendor_owner');
                $sel.empty().append($('<option/>', { value: '' }).text('No owner assigned'));
                if (data.success && data.users) {
                    $.each(data.users, function(i, u) {
                        if (!u || u.name == null || u.name === '') {
                            return;
                        }
                        $sel.append($('<option/>', { value: u.name }).text(u.name));
                    });
                }
                if (typeof done === 'function') {
                    done();
                }
            },
            error: function() {
                if (typeof done === 'function') {
                    done();
                }
            }
        });
    }

    function setVendorOwnerSelectValue(ownerVal) {
        var own = ownerVal || '';
        if (own) {
            var exists = false;
            $('#vendor_owner option').each(function() {
                if (($(this).attr('value') || '') === own) {
                    exists = true;
                    return false;
                }
            });
            if (!exists) {
                $('#vendor_owner').append($('<option/>').attr('value', own).text(own + ' (not in user list)'));
            }
        }
        $('#vendor_owner').val(own);
    }

    // Add vendor button
    $('.add_vendor').click(function() {
        $('#vendor_id').val('');
        $('#vendor-form')[0].reset();
        loadVendorOwners(function() {
            $('#vendor-dialog .modal-title').text('Add Vendor');
            $('#vendor-dialog').modal('show');
        });
    });

    // Edit vendor button
    $(document).on('click', '.edit-vendor', function() {
        var vendorId = $(this).data('id');
        $.ajax({
            url: '../vrm/api/vendors_api.php',
            type: 'POST',
            data: { action: 'get', id: vendorId },
            success: function(response) {
                var data = JSON.parse(response);
                if (data.success) {
                    var ownerCurrent = data.vendor.owner;
                    loadVendorOwners(function() {
                        $('#vendor_id').val(data.vendor.id);
                        $('#vendor_name').val(data.vendor.name);
                        $('#vendor_service_type').val(data.vendor.service_type);
                        $('#vendor_criticality').val(data.vendor.criticality);
                        setVendorOwnerSelectValue(ownerCurrent);
                        $('#vendor_status').val(data.vendor.status);
                        $('#vendor-dialog .modal-title').text('Edit Vendor');
                        $('#vendor-dialog').modal('show');
                    });
                }
            }
        });
    });

    // Delete vendor button (global confirm() is SimpleRisk's modal + callback, not a boolean)
    $(document).on('click', '.delete-vendor', function() {
        var vendorId = $(this).data('id');
        if (!vendorId) {
            return;
        }
        confirm('Are you sure you want to delete this vendor? This will also delete all associated assessments.', function() {
            $.ajax({
                url: '../vrm/api/vendors_api.php',
                type: 'POST',
                data: vrmPostData({ action: 'delete', id: vendorId }),
                dataType: 'text',
                success: function(response) {
                    var data;
                    try {
                        data = typeof response === 'string' ? JSON.parse(response) : response;
                    } catch (e) {
                        alert('Delete failed: invalid response from server');
                        return;
                    }
                    if (data.success) {
                        vendorsTable.ajax.reload();
                        assessmentsTable.ajax.reload();
                        alert('Vendor deleted successfully');
                    } else {
                        alert('Error: ' + (data.message || 'Unknown error'));
                    }
                },
                error: function(xhr) {
                    alert('Delete failed (HTTP ' + (xhr.status || '?') + '). See server / browser network details.');
                }
            });
        });
    });

    // Save vendor
    $('#save-vendor').click(function() {
        var formData = $('#vendor-form').serialize();
        formData += '&action=' + ($('#vendor_id').val() ? 'update' : 'create');
        
        $.ajax({
            url: '../vrm/api/vendors_api.php',
            type: 'POST',
            data: formData,
            success: function(response) {
                var data = JSON.parse(response);
                if (data.success) {
                    $('#vendor-dialog').modal('hide');
                    vendorsTable.ajax.reload();
                    alert('Vendor saved successfully');
                } else {
                    alert('Error: ' + data.message);
                }
            }
        });
    });

    var assessmentTemplateSetsCache = [];
    var assessmentStakeholderUsersCache = [];

    function initAssessmentTemplateSetSelect() {
        var $sel = $('#assessment_template_table_id');
        if (!$sel.length || !$.fn.select2) {
            return;
        }
        if ($sel.hasClass('select2-hidden-accessible')) {
            $sel.select2('destroy');
        }
        $sel.select2({
            dropdownParent: $('#assessment-dialog'),
            width: '100%',
            placeholder: '— No template set —',
            allowClear: true
        });
    }

    function loadAssessmentTemplateTables(done) {
        $.ajax({
            url: '../vrm/api/risk_template_tables_api.php',
            type: 'POST',
            data: { action: 'list_active' },
            dataType: 'text',
            success: function(response) {
                var data;
                try {
                    data = typeof response === 'string' ? JSON.parse(response) : response;
                } catch (e) {
                    if (typeof done === 'function') {
                        done();
                    }
                    return;
                }
                var $sel = $('#assessment_template_table_id');
                var prev = $sel.val();
                $sel.find('option:not(:first)').remove();
                assessmentTemplateSetsCache = [];
                if (data.success && data.data) {
                    assessmentTemplateSetsCache = data.data;
                    $.each(data.data, function(i, row) {
                        $('<option/>').val(row.id).text(row.name)
                            .attr('data-criticality', row.criticality || '')
                            .attr('data-vendor-type', row.vendor_type || '')
                            .attr('data-version', row.version != null ? row.version : 1)
                            .appendTo($sel);
                    });
                }
                if (prev && $sel.find('option[value="' + prev + '"]').length) {
                    $sel.val(prev);
                }
                initAssessmentTemplateSetSelect();
                refreshTemplateSetPreview();
                if (typeof done === 'function') {
                    done();
                }
            },
            error: function() {
                if (typeof done === 'function') {
                    done();
                }
            }
        });
    }

    function loadAssessmentStakeholderUsers(done) {
        $.ajax({
            url: '../vrm/api/vendors_api.php',
            type: 'POST',
            data: { action: 'list_users' },
            dataType: 'text',
            success: function(response) {
                var data;
                try {
                    data = typeof response === 'string' ? JSON.parse(response) : response;
                } catch (e) {
                    if (typeof done === 'function') {
                        done();
                    }
                    return;
                }
                var $sel = $('#assessment_additional_stakeholder_user_id');
                var prev = $sel.val();
                $sel.empty().append($('<option/>', { value: '' }).text('Select additional stakeholder'));
                assessmentStakeholderUsersCache = [];
                if (data.success && data.users) {
                    assessmentStakeholderUsersCache = data.users;
                    $.each(data.users, function(i, u) {
                        if (!u || !u.id) {
                            return;
                        }
                        var userName = (u.name || '').toString().trim();
                        if (userName === '') {
                            userName = 'User #' + u.id;
                        }
                        $sel.append($('<option/>', { value: String(u.id) }).text(userName));
                    });
                }
                if (prev && $sel.find('option[value="' + prev + '"]').length) {
                    $sel.val(prev);
                }
                if (typeof done === 'function') {
                    done();
                }
            },
            error: function() {
                if (typeof done === 'function') {
                    done();
                }
            }
        });
    }

    function loadAssessmentTeams(done, selectedTeamId) {
        $.ajax({
            url: '../vrm/api/vendor_risk_templates_api.php',
            type: 'POST',
            data: { action: 'teams' },
            dataType: 'text',
            success: function(response) {
                var data;
                try {
                    data = typeof response === 'string' ? JSON.parse(response) : response;
                } catch (e) {
                    if (typeof done === 'function') {
                        done();
                    }
                    return;
                }
                var $sel = $('#assessment_implementation_team_id');
                $sel.empty().append($('<option/>', { value: '' }).text('Select Team'));
                if (data.success && data.teams_by_center) {
                    $.each(data.teams_by_center, function(i, center) {
                        if (!center || !center.teams || !center.teams.length) {
                            return;
                        }
                        var label = center.prefix
                            ? '[' + center.prefix + '] ' + center.name
                            : center.name;
                        var $group = $('<optgroup/>', { label: label });
                        $.each(center.teams, function(j, t) {
                            if (!t || !t.id) {
                                return;
                            }
                            $group.append($('<option/>', { value: String(t.id) }).text(t.name || ('Team #' + t.id)));
                        });
                        $sel.append($group);
                    });
                }
                if (selectedTeamId && $sel.find('option[value="' + String(selectedTeamId) + '"]').length) {
                    $sel.val(String(selectedTeamId));
                }
                if (typeof done === 'function') {
                    done();
                }
            },
            error: function() {
                if (typeof done === 'function') {
                    done();
                }
            }
        });
    }

    function refreshTemplateSetPreview() {
        var tid = $('#assessment_template_table_id').val();
        var $box = $('#assessment_template_preview');
        var $ul = $('#assessment_template_preview_list').empty();
        if (!tid) {
            $box.hide();
            return;
        }
        $.ajax({
            url: '../vrm/api/risk_template_tables_api.php',
            type: 'POST',
            data: { action: 'preview', table_id: tid },
            dataType: 'text',
            success: function(response) {
                var data;
                try {
                    data = typeof response === 'string' ? JSON.parse(response) : response;
                } catch (e) {
                    $box.hide();
                    return;
                }
                if (!data.success || !data.items || !data.items.length) {
                    $box.hide();
                    return;
                }
                $.each(data.items, function(i, it) {
                    var note = it.is_active ? '' : ' (inactive — skipped when creating assessment)';
                    $ul.append($('<li/>').text((it.title || '') + note));
                });
                $box.show();
            },
            error: function() {
                $box.hide();
            }
        });
    }

    function normSuggestStr(s) {
        return (s || '').toString().trim().toLowerCase();
    }

    function suggestTemplateSetForVendor() {
        if ($('#assessment_record_id').val()) {
            return;
        }
        var vendorMeta = VrmVendorSelect.getSelectedMeta() || {};
        var crit = vendorMeta.criticality || '';
        var svc = normSuggestStr(vendorMeta.service_type);
        var $sel = $('#assessment_template_table_id');
        var bestVal = '';
        var bestScore = -1;
        var bestVer = -1;
        var bestId = 2147483647;
        $sel.find('option').each(function() {
            var val = $(this).val();
            if (!val) {
                return;
            }
            var oc = $(this).attr('data-criticality') || '';
            var ov = normSuggestStr($(this).attr('data-vendor-type'));
            var ver = parseInt($(this).attr('data-version'), 10);
            if (isNaN(ver)) {
                ver = 0;
            }
            var idNum = parseInt(val, 10);
            if (isNaN(idNum)) {
                idNum = 2147483647;
            }
            var score = 0;
            if (crit && oc === crit) {
                score += 2;
            }
            if (svc && ov) {
                if (svc === ov) {
                    score += 2;
                } else if (svc.indexOf(ov) !== -1 || ov.indexOf(svc) !== -1) {
                    score += 1;
                }
            }
            if (score <= 0) {
                return;
            }
            if (score > bestScore ||
                (score === bestScore && ver > bestVer) ||
                (score === bestScore && ver === bestVer && idNum < bestId)) {
                bestScore = score;
                bestVer = ver;
                bestId = idNum;
                bestVal = val;
            }
        });
        if (bestVal) {
            $sel.val(bestVal).trigger('change');
        }
    }

    $(document).on('change', '#assessment_template_table_id', function() {
        refreshTemplateSetPreview();
    });

    // Reset assessment modal when closed
    $('#assessment-dialog').on('hidden.bs.modal', function() {
        $('#assessment_record_id').val('');
        VrmVendorSelect.clear();
        VrmVendorSelect.setDisabled(false);
        $('#create-assessment').text('Create Assessment');
        $('#assessment-dialog .modal-title').text('New Vendor Risk Assessment');
        $('#assessment_template_set_row').removeClass('d-none');
        $('#assessment_template_preview').hide();
        $('#assessment_template_preview_list').empty();
        var $templateSel = $('#assessment_template_table_id');
        if ($templateSel.hasClass('select2-hidden-accessible')) {
            $templateSel.val('').trigger('change');
        } else {
            $templateSel.val('');
        }
        $('#assessment_additional_stakeholder_user_id').val('');
    });

    // Add / Assess: use delegated handlers — .create-assessment rows are injected by DataTables after ajax
    $(document).on('click', '.add_assessment, .create-assessment', function() {
        var vendorId = $(this).data('id');
        $('#assessment-form')[0].reset();
        $('#assessment_record_id').val('');
        VrmVendorSelect.clear();
        VrmVendorSelect.setDisabled(false);
        $('#create-assessment').text('Create Assessment');
        $('#assessment-dialog .modal-title').text('New Vendor Risk Assessment');
        $('#assessment_template_set_row').removeClass('d-none');
        $('#assessment_template_preview').hide();
        $('#assessment_template_preview_list').empty();
        $('#assessment_year').val(new Date().getFullYear());
        loadAssessmentTeams(function() {
            loadAssessmentStakeholderUsers(function() {
                loadAssessmentTemplateTables(function() {
                    if (vendorId) {
                        VrmVendorSelect.setVendorById(vendorId, function() {
                            suggestTemplateSetForVendor();
                        });
                    } else {
                        suggestTemplateSetForVendor();
                    }
                });
            });
        });
        $('#assessment-dialog').modal('show');
    });

    // Edit assessment metadata (name / year / vendor locked)
    $(document).on('click', '.edit-assessment', function() {
        var id = $(this).data('id');
        if (!id) {
            return;
        }
        $.ajax({
            url: '../vrm/api/assessments_api.php',
            type: 'POST',
            data: { action: 'get', id: id },
            dataType: 'text',
            success: function(response) {
                var data;
                try {
                    data = typeof response === 'string' ? JSON.parse(response) : response;
                } catch (e) {
                    alert('Could not load assessment');
                    return;
                }
                if (!data.success || !data.assessment) {
                    alert(data.message || 'Could not load assessment');
                    return;
                }
                var a = data.assessment;
                loadAssessmentTeams(function() {
                    loadAssessmentStakeholderUsers(function() {
                        VrmVendorSelect.setVendorById(a.vendor_id, function() {
                            $('#assessment_record_id').val(a.id);
                            VrmVendorSelect.setDisabled(true);
                            $('#assessment_year').val(a.assessment_year);
                            $('#assessment_name').val(a.assessment_name);
                            $('#assessment_additional_stakeholder_user_id').val(a.additional_stakeholder_user_id ? String(a.additional_stakeholder_user_id) : '');
                            $('#assessment_implementation_team_id').val(a.implementation_team_id ? String(a.implementation_team_id) : '');
                            $('#assessment_template_set_row').addClass('d-none');
                            $('#assessment-dialog .modal-title').text('Edit Vendor Risk Assessment');
                            $('#create-assessment').text('Save changes');
                            $('#assessment-dialog').modal('show');
                        });
                    });
                });
            },
            error: function(xhr) {
                alert('Load failed (HTTP ' + (xhr.status || '?') + ').');
            }
        });
    });

    function submitAssessmentForm(allowEmptyTemplateSet) {
        var formData = $('#assessment-form').serialize();
        var editId = $('#assessment_record_id').val();
        var selectedTemplateSetId = ($('#assessment_template_table_id').val() || '').toString().trim();
        var additionalStakeholderUserId = ($('#assessment_additional_stakeholder_user_id').val() || '').toString().trim();
        var creatingWithoutTemplateSet = !editId && selectedTemplateSetId === '';
        if (additionalStakeholderUserId === '') {
            alert('Please select Additional Stakeholders before creating/updating the assessment.');
            $('#assessment_additional_stakeholder_user_id').focus();
            return;
        }
        if (creatingWithoutTemplateSet && !allowEmptyTemplateSet) {
            $('#assessment-template-required-dialog').modal('show');
            return;
        }
        if (editId) {
            formData += '&action=update&assessment_id=' + encodeURIComponent(editId);
        } else {
            formData += '&action=create';
        }
        
        $.ajax({
            url: '../vrm/api/assessments_api.php',
            type: 'POST',
            data: vrmPostData(Object.fromEntries(new URLSearchParams(formData))),
            dataType: 'text',
            success: function(response) {
                var data;
                try {
                    data = typeof response === 'string' ? JSON.parse(response) : response;
                } catch (e) {
                    alert('Invalid response from server');
                    return;
                }
                if (data.success) {
                    $('#assessment-dialog').modal('hide');
                    if (!editId && data.operation === 'create') {
                        var newId = parseInt(data.assessment_id, 10) || 0;
                        if (newId > 0) {
                            window.location.href = 'risk_assessment.php?id=' + encodeURIComponent(String(newId));
                            return;
                        }
                    }
                    assessmentsTable.ajax.reload();
                    if (data.operation === 'update') {
                        alert(data.message || 'Assessment updated successfully');
                    } else if (data.operation === 'create') {
                        alert(data.message || ('Assessment created successfully with ' + (data.cloned_count || 0) + ' risk items cloned from templates'));
                    } else {
                        alert(editId ? (data.message || 'Assessment updated successfully') : (data.message || ('Assessment created successfully with ' + (data.cloned_count || 0) + ' risk items cloned from templates')));
                    }
                } else {
                    alert('Error: ' + (data.message || 'Unknown error'));
                }
            },
            error: function(xhr) {
                var msg = 'Save failed (HTTP ' + (xhr.status || '?') + ').';
                try {
                    var body = xhr.responseJSON || JSON.parse(xhr.responseText || '');
                    if (body && body.message) {
                        msg = body.message;
                    }
                } catch (ignore) {}
                alert(msg);
            }
        });
    }

    // Create assessment
    $('#create-assessment').click(function() {
        submitAssessmentForm(false);
    });

    $('#assessment-template-required-ok').on('click', function() {
        $('#assessment-template-required-dialog').modal('hide');
        submitAssessmentForm(true);
    });

    $('#assessment-template-required-cancel').on('click', function() {
        $('#assessment-template-required-dialog').modal('hide');
        $('#assessment-dialog').modal('hide');
    });

    $('#assessment-template-required-select').on('click', function() {
        $('#assessment-template-required-dialog').modal('hide');
        $('#assessment-dialog').modal('show');
        $('#assessment_template_table_id').focus();
    });

});
</script>

<?php
    render_footer();
?>
