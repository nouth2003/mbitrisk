<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

require_once(realpath(__DIR__ . '/../includes/renderutils.php'));
require_once(realpath(__DIR__ . '/includes/vrm_ui_access.php'));
require_once(realpath(__DIR__ . '/includes/vrm_api_security.php'));
require_once(realpath(__DIR__ . '/includes/vrm_rbac.php'));

vrm_page_require_admin_vrm('vendors.php');

$vrm_csrf_token = vrm_csrf_token();
$vrm_is_admin = rbac_can_admin_vrm((int) ($_SESSION['uid'] ?? 0));

require_once(realpath(__DIR__ . '/includes/vrm_risk_templates_bootstrap.php'));

render_header_and_sidebar(
    ['tabs:logic', 'datatables', 'datatables:rowgroup', 'datatables:rowreorder', 'CUSTOM:common.js', 'CUSTOM:vrm_helpers.js'],
    [],
    '',
    'VendorRiskManagement',
    'VRMRiskAssessments'
);

require_once(realpath(__DIR__ . '/includes/vrm_lang.php'));

$vrm_assessment_status_labels = [];
if (function_exists('vrm_assessment_lifecycle_all_statuses')) {
    require_once(realpath(__DIR__ . '/includes/vrm_assessment_lifecycle.php'));
    require_once(realpath(__DIR__ . '/includes/vrm_workflow_logs.php'));
    foreach (vrm_assessment_lifecycle_all_statuses() as $vrm_st) {
        $vrm_assessment_status_labels[$vrm_st] = vrm_workflow_status_label($vrm_st);
    }
}

?>
<div class="row vrm_risk_assessments">
    <div class="col-12">
        <style>
        #ra_table thead tr.vrm-dt-filter-row th {
            padding: .35rem .25rem;
            vertical-align: middle;
            background: #f8f9fa;
        }
        #ra_table thead tr.vrm-dt-filter-row input,
        #ra_table thead tr.vrm-dt-filter-row select {
            width: 100%;
        }
        </style>
        <div class="mt-2">
            <h3><?= vrm_lang_esc('VrmRiskAssessmentsPageTitle', 'Risk Assessment Management') ?></h3>
            <p class="text-muted"><?= vrm_lang_esc('VrmRiskAssessmentsPageSubtitle', 'View and delete third-party risk assessments (admin only).') ?></p>
        </div>
        <div class="mt-2">
            <nav class="nav nav-tabs">
                <a class="nav-link active" id="risk-assessments-tab" data-bs-toggle="tab" data-bs-target="#risk-assessments" type="button" role="tab" aria-controls="risk-assessments" aria-selected="true"><?= vrm_lang_esc('VrmAssessmentsTab', 'Assessments') ?></a>
                <a class="nav-link" id="risk-templates-tab" data-bs-toggle="tab" data-bs-target="#risk-templates" type="button" role="tab" aria-controls="risk-templates" aria-selected="false"><?= vrm_lang_esc('VrmRiskTemplatesTab', 'Risk templates') ?></a>
            </nav>
        </div>
        <div class="tab-content cust-tab-content" id="risk-assessments-content">
            <div class="tab-pane active card-body my-2 border" id="risk-assessments" role="tabpanel" aria-labelledby="risk-assessments-tab">
                <table class="table table-bordered table-striped table-condensed" width="100%" id="ra_table">
                    <thead>
                        <tr>
                            <th width="7%" class="text-center" data-name="id"><?= vrm_lang_esc('VrmIdReport', 'ID') ?></th>
                            <th width="10%" data-name="document_id"><?= vrm_lang_esc('VrmDocumentId', 'Document ID') ?></th>
                            <th width="18%" data-name="assessment_name"><?= vrm_lang_esc('VrmAssessmentReportName', 'Assessment name') ?></th>
                            <th width="12%" data-name="vendor_name"><?= vrm_lang_esc('VrmFilterVendor', 'Vendor') ?></th>
                            <th width="11%" data-name="requested_by_name"><?= vrm_lang_esc('VrmRequestedBy', 'Requested by') ?></th>
                            <th width="12%" data-name="status_display"><?= vrm_lang_esc('VrmCurrentStatus', 'Current status') ?></th>
                            <th width="10%" data-name="created_at"><?= vrm_lang_esc('VrmCreated', 'Created at') ?></th>
                            <th width="10%" class="text-center" data-name="actions"><?= vrm_lang_esc('VrmActions', 'Actions') ?></th>
                        </tr>
                    </thead>
                    <tbody></tbody>
                </table>
            </div>
            <?php
                $vrm_risk_templates_tab_id = 'risk-templates';
                $vrm_risk_templates_tab_labelledby = 'risk-templates-tab';
                $vrm_risk_templates_tab_active = false;
                $vrm_risk_templates_hide_impact_likelihood = true;
                require_once realpath(__DIR__ . '/includes/vrm_risk_templates_panel.php');
            ?>
        </div>
    </div>
</div>

<?php require_once realpath(__DIR__ . '/includes/vrm_risk_templates_modals.php'); ?>

<script>
window.VRM_CSRF = <?= json_encode($vrm_csrf_token, JSON_THROW_ON_ERROR) ?>;
window.VRM_RISK_ASSESSMENTS_ADMIN = <?= $vrm_is_admin ? 'true' : 'false' ?>;
window.VRM_ASSESSMENT_STATUS_LABELS = <?= json_encode($vrm_assessment_status_labels, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) ?>;

function vrmPostData(payload) {
    var d = payload || {};
    if (window.VRM_CSRF) {
        d.csrf_token = window.VRM_CSRF;
    }
    return d;
}

$(document).ready(function() {
    var raStatusLabels = window.VRM_ASSESSMENT_STATUS_LABELS || {};

    function raWorkflowStatusLabel(rawStatus) {
        var raw = rawStatus != null ? String(rawStatus) : '';
        if (!raw) {
            return '—';
        }
        if (Object.prototype.hasOwnProperty.call(raStatusLabels, raw)) {
            return raStatusLabels[raw];
        }
        return raw;
    }

    function raStatusBadge(rawStatus, label) {
        var colors = {
            'Draft': 'secondary',
            'Assigned': 'secondary',
            'ASSIGNED_TO_TEAM_LEADER': 'info',
            'IN_REVIEW': 'info',
            'REVIEW_IN_PROGRESS': 'info',
            'Under_Review': 'info',
            'Review_Completed': 'info',
            'Submitted': 'info',
            'Pending_Approval': 'info',
            'PENDING_TEAM_LEADER_APPROVAL': 'warning',
            'Approved': 'success',
            'FINAL_APPROVED': 'success',
            'Signed': 'primary',
            'Rejected': 'danger'
        };
        var raw = rawStatus != null ? String(rawStatus) : '';
        var text = (label != null && String(label).trim() !== '') ? String(label) : raWorkflowStatusLabel(raw);
        if (!text || text === '—') {
            return '<span class="text-muted">—</span>';
        }
        return '<span class="badge text-dark bg-' + (colors[raw] || 'secondary') + '">' + $('<div/>').text(text).html() + '</span>';
    }

    function raDocumentIdCell(doc) {
        if (!doc) {
            return '<span class="text-muted">—</span>';
        }
        return '<code class="small">' + $('<div/>').text(String(doc)).html() + '</code>';
    }

    function raAttachHeadFilterRow($table, dtGetter) {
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
            var $ctl = $('<input type="text" class="form-control form-control-sm" />').attr('placeholder', label);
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

    var raTable;
    raAttachHeadFilterRow($('#ra_table'), function() { return raTable; });
    raTable = $('#ra_table').DataTable({
        ajax: {
            url: '../vrm/api/risk_assessments_api.php',
            type: 'POST',
            data: { action: 'list' },
            dataSrc: vrmDtAjaxDataSrc
        },
        processing: false,
        serverSide: false,
        order: [],
        orderCellsTop: true,
        scrollX: true,
        columns: [
            {
                data: 'id',
                className: 'text-center',
                render: function(data, type, row) {
                    var display = row.assessment_display_id || String(data || '');
                    if (type === 'filter' || type === 'sort' || type === 'type') {
                        return display;
                    }
                    return display;
                }
            },
            {
                data: 'document_id',
                render: function(data, type, row) {
                    var doc = row.document_id || '';
                    if (type === 'filter' || type === 'sort' || type === 'type') {
                        return doc;
                    }
                    return raDocumentIdCell(doc);
                }
            },
            { data: 'assessment_name' },
            { data: 'vendor_name' },
            { data: 'requested_by_name', defaultContent: '' },
            {
                data: function(row) {
                    var r = row || {};
                    if (r.status_display != null && String(r.status_display).trim() !== '') {
                        return String(r.status_display);
                    }
                    if (r.current_status != null && String(r.current_status).trim() !== '') {
                        return String(r.current_status);
                    }
                    return raWorkflowStatusLabel(r.status || '');
                },
                defaultContent: '—',
                render: function(data, type, row) {
                    var r = row || {};
                    var raw = r.status != null ? String(r.status) : '';
                    var label = (data != null && String(data).trim() !== '') ? String(data) : raWorkflowStatusLabel(raw);
                    if (type === 'filter' || type === 'sort' || type === 'type') {
                        return label || raw;
                    }
                    return raStatusBadge(raw, label);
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
                    if (rid === '' || !window.VRM_RISK_ASSESSMENTS_ADMIN) {
                        return '';
                    }
                    return '<button type="button" class="btn btn-sm btn-danger delete-assessment" data-id="' + rid + '">Delete</button>';
                }
            }
        ],
        pageLength: 25
    });

    $(document).on('click', '.delete-assessment', function() {
        var assessmentId = $(this).data('id');
        if (!assessmentId) {
            return;
        }
        confirm('Delete this assessment and all of its risk items? This cannot be undone.', function() {
            $.ajax({
                url: '../vrm/actions/delete_assessment.php',
                type: 'POST',
                data: vrmPostData({ id: assessmentId }),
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
                        raTable.ajax.reload();
                        alert(data.message || 'Assessment deleted successfully');
                    } else {
                        alert(data.message || 'Could not delete assessment');
                    }
                },
                error: function(xhr) {
                    alert('Delete failed (HTTP ' + (xhr.status || '?') + ').');
                }
            });
        });
    });

    if (window.location.hash === '#risk-templates') {
        var tabEl = document.querySelector('#risk-templates-tab');
        if (tabEl && typeof bootstrap !== 'undefined' && bootstrap.Tab) {
            bootstrap.Tab.getOrCreateInstance(tabEl).show();
            if (typeof window.vrmInitVendorRiskTemplatesTable === 'function') {
                window.vrmInitVendorRiskTemplatesTable();
            }
            if (typeof window.vrmAdjustVendorRiskTemplatesTable === 'function') {
                window.vrmAdjustVendorRiskTemplatesTable();
            }
        }
    }

    $('a[data-bs-target="#risk-templates"]').on('shown.bs.tab', function() {
        if (typeof window.vrmInitVendorRiskTemplatesTable === 'function') {
            window.vrmInitVendorRiskTemplatesTable();
        }
        if (typeof window.vrmAdjustVendorRiskTemplatesTable === 'function') {
            window.vrmAdjustVendorRiskTemplatesTable();
        }
    });
});
</script>

<?php require_once realpath(__DIR__ . '/includes/vrm_risk_templates_scripts.inc.php'); ?>

<?php
    render_footer();
?>
