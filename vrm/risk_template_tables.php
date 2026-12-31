<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

    require_once(realpath(__DIR__ . '/../includes/renderutils.php'));
    require_once(realpath(__DIR__ . '/includes/vrm_ui_access.php'));
    require_once(realpath(__DIR__ . '/includes/vrm_api_security.php'));
    vrm_page_require_capability(VRM_CAP_THIRDPARTY_TEMPLATESET_VIEW, 'vendors.php');
    render_header_and_sidebar(
        ['tabs:logic', 'easyui', 'datatables', 'datatables:rowgroup', 'datatables:rowreorder', 'CUSTOM:common.js', 'CUSTOM:vrm_helpers.js'],
        [],
        '',
        'VendorRiskManagement',
        'VRMTemplateSets'
    );
    $vrm_csrf_token = vrm_csrf_token();

    require_once(realpath(__DIR__ . '/includes/vrm_lang.php'));
    require_once(realpath(__DIR__ . '/includes/vrm_template_categories.php'));
    vrm_ensure_template_category_table();

    $rtt_picker_categories = [];
    foreach (vrm_risk_template_categories() as $rtt_cat) {
        $rtt_picker_categories[] = [
            'value' => $rtt_cat['value'],
            'label' => !empty($rtt_cat['label_key'])
                ? vrm_lang($rtt_cat['label_key'], $rtt_cat['value'])
                : $rtt_cat['value'],
        ];
    }

    $rtt_i18n = [
        'filterRiskName' => vrm_lang('VrmRiskTemplateName', 'Risk template name'),
        'filterRiskCategory' => vrm_lang('VrmFilterRiskCategory', 'Risk category'),
        'allCategories' => vrm_lang('VrmAllCategories', 'All categories'),
        'filterEmpty' => vrm_lang('VrmFilterEmpty', '—'),
        'preview' => vrm_lang('VrmPreview', 'Preview'),
        'edit' => vrm_lang('Edit', 'Edit'),
        'delete' => vrm_lang('Delete', 'Delete'),
        'statusActive' => vrm_lang('VrmStatusActive', 'active'),
        'statusInactive' => vrm_lang('VrmStatusInactive', 'inactive'),
        'selectTemplateAria' => vrm_lang('VrmSelectTemplateAria', 'Select template'),
        'loading' => vrm_lang('VrmLoading', 'Loading…'),
        'previewLoadFailed' => vrm_lang('VrmPreviewLoadFailed', 'Could not load preview.'),
        'previewNothing' => vrm_lang('VrmPreviewNothing', 'Nothing to show.'),
        'previewSubFormat' => vrm_lang('VrmPreviewSubFormat', '%s template(s) — same columns as picker; row order follows assessment clone sequence.'),
        'templatesInSet' => vrm_lang('VrmTemplatesInSet', 'Templates in set'),
        'addTemplateSetTitle' => vrm_lang('VrmAddTemplateSetTitle', 'Add template set'),
        'editTemplateSetTitle' => vrm_lang('VrmEditTemplateSetTitle', 'Edit template set'),
        'confirmDelete' => vrm_lang('VrmConfirmDeleteTemplateSet', 'Delete this template set? Existing assessments are not changed.'),
        'couldNotLoadSet' => vrm_lang('VrmCouldNotLoadSet', 'Could not load set'),
        'notFound' => vrm_lang('VrmNotFound', 'Not found'),
        'selectAtLeastOne' => vrm_lang('VrmSelectAtLeastOneRiskTemplate', 'Select at least one risk template.'),
        'invalidResponse' => vrm_lang('VrmInvalidServerResponse', 'Invalid server response'),
        'deleted' => vrm_lang('VrmDeleted', 'Deleted'),
        'error' => vrm_lang('VrmErrorGeneric', 'Error'),
        'saved' => vrm_lang('VrmSavedGeneric', 'Saved'),
        'requestFailed' => vrm_lang('VrmRequestFailed', 'Request failed'),
        'datatableAll' => vrm_lang('VrmDatatableAll', 'All'),
        'criticalityLevels' => [
            ['value' => 'Low', 'label' => vrm_lang('Low', 'Low')],
            ['value' => 'Medium', 'label' => vrm_lang('Medium', 'Medium')],
            ['value' => 'High', 'label' => vrm_lang('High', 'High')],
            ['value' => 'Critical', 'label' => vrm_lang('VrmCriticalityLevelCritical', 'Critical')],
        ],
    ];

?>
<div class="row vrm_template_tables">
    <div class="col-12">
        <style>
        #rtt_table thead tr.vrm-dt-filter-row th {
            padding: .35rem .25rem;
            vertical-align: middle;
            background: #f8f9fa;
        }
        #rtt_table thead tr.vrm-dt-filter-row input,
        #rtt_table thead tr.vrm-dt-filter-row select {
            width: 100%;
        }
        /* Risk templates picker/preview: clear zebra rows (theme + DataTables) */
        #rtt-dialog #rtt_picker_table.table-striped tbody > tr:nth-child(odd) > td,
        #rtt-dialog #rtt_picker_table.table-striped tbody > tr:nth-child(odd) > th,
        #rtt-preview-dialog #rtt_preview_table.table-striped tbody > tr:nth-child(odd) > td,
        #rtt-preview-dialog #rtt_preview_table.table-striped tbody > tr:nth-child(odd) > th {
            background-color: #fff !important;
        }
        #rtt-dialog #rtt_picker_table.table-striped tbody > tr:nth-child(even) > td,
        #rtt-dialog #rtt_picker_table.table-striped tbody > tr:nth-child(even) > th,
        #rtt-preview-dialog #rtt_preview_table.table-striped tbody > tr:nth-child(even) > td,
        #rtt-preview-dialog #rtt_preview_table.table-striped tbody > tr:nth-child(even) > th {
            background-color: #eef1f4 !important;
        }
        #rtt-dialog #rtt_picker_table.table.dataTable.table-striped > tbody > tr:nth-of-type(2n+1) > *,
        #rtt-preview-dialog #rtt_preview_table.table.dataTable.table-striped > tbody > tr:nth-of-type(2n+1) > * {
            box-shadow: none !important;
        }
        #rtt-dialog #rtt_picker_table tbody > tr.table-secondary > td,
        #rtt-dialog #rtt_picker_table tbody > tr.table-secondary > th,
        #rtt-preview-dialog #rtt_preview_table tbody > tr.table-secondary > td,
        #rtt-preview-dialog #rtt_preview_table tbody > tr.table-secondary > th {
            background-color: var(--bs-secondary-bg, #e9ecef) !important;
        }
        </style>
        <div class="mt-2">
            <h3><?= vrm_lang_esc('VrmTemplateSetsPageTitle', 'Third-Party Risk Management — risk template sets') ?></h3>
            <p class="text-muted"><?= vrm_lang_esc('VrmTemplateSetsPageSubtitle', 'Group third-party risk templates into reusable sets for new assessments.') ?></p>
        </div>
        <div class="text-end mb-1">
            <button type="button" class="btn btn-dark" id="rtt_add"><?= vrm_lang_esc('VrmAddRiskTemplateSet', 'Add risk template set') ?></button>
        </div>
        <table class="table table-bordered table-striped table-condensed" width="100%" id="rtt_table">
            <thead>
                <tr>
                    <th width="22%" data-name="name"><?= vrm_lang_esc('VrmTemplateSetName', 'Template set name') ?></th>
                    <th width="28%" data-name="description"><?= vrm_lang_esc('VrmTemplateSetDescription', 'Template set description') ?></th>
                    <th width="8%" data-name="status"><?= vrm_lang_esc('VrmStatus', 'Status') ?></th>
                    <th width="6%" class="text-center" data-name="version"><?= vrm_lang_esc('VrmTemplateSetVersionShort', 'Ver.') ?></th>
                    <th width="7%" class="text-center" data-name="template_count"><?= vrm_lang_esc('VrmTemplateSetRisksCount', 'Risks') ?></th>
                    <th width="10%" data-name="updated_at"><?= vrm_lang_esc('VrmUpdatedAt', 'Updated') ?></th>
                    <th width="19%" class="text-center" data-name="actions"><?= vrm_lang_esc('VrmActions', 'Actions') ?></th>
                </tr>
            </thead>
            <tbody></tbody>
        </table>
    </div>
</div>

<div id="rtt-dialog" class="modal fade" tabindex="-1" role="dialog">
    <div class="modal-dialog modal-xl" role="document">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title"><?= vrm_lang_esc('VrmTemplateSetModalTitle', 'Template set') ?></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="<?= vrm_lang_esc('Close', 'Close') ?>"></button>
            </div>
            <div class="modal-body">
                <form id="rtt-form">
                    <?= vrm_csrf_token_field() ?>
                    <input type="hidden" id="rtt_id" name="id" value="">
                    <div class="row mb-3">
                        <div class="col-md-8">
                            <label for="rtt_name" class="form-label"><?= vrm_lang_esc('VrmNameRequired', 'Name *') ?></label>
                            <input type="text" class="form-control" id="rtt_name" name="name" required>
                        </div>
                        <div class="col-md-4">
                            <label for="rtt_version" class="form-label"><?= vrm_lang_esc('VrmVersion', 'Version') ?></label>
                            <input type="number" class="form-control" id="rtt_version" name="version" min="1" value="1">
                        </div>
                    </div>
                    <div class="row mb-3">
                        <div class="col-12">
                            <label for="rtt_description" class="form-label"><?= vrm_lang_esc('Description', 'Description') ?></label>
                            <textarea class="form-control" id="rtt_description" name="description" rows="2"></textarea>
                        </div>
                    </div>
                    <div class="row mb-3">
                        <div class="col-md-4">
                            <label for="rtt_criticality" class="form-label"><?= vrm_lang_esc('VrmCriticalityHint', 'Criticality hint') ?></label>
                            <select class="form-select" id="rtt_criticality" name="criticality">
                                <option value=""><?= vrm_lang_esc('VrmCriticalityAny', '(any)') ?></option>
                                <option value="Low"><?= vrm_lang_esc('Low', 'Low') ?></option>
                                <option value="Medium"><?= vrm_lang_esc('Medium', 'Medium') ?></option>
                                <option value="High"><?= vrm_lang_esc('High', 'High') ?></option>
                                <option value="Critical"><?= vrm_lang_esc('VrmCriticalityLevelCritical', 'Critical') ?></option>
                            </select>
                            <div class="form-text"><?= vrm_lang_esc('VrmCriticalityHintHelp', 'Used to auto-suggest this set when vendor criticality matches.') ?></div>
                        </div>
                        <div class="col-md-4">
                            <label for="rtt_vendor_type" class="form-label"><?= vrm_lang_esc('VrmVendorType', 'Vendor type') ?></label>
                            <input type="text" class="form-control" id="rtt_vendor_type" name="vendor_type" placeholder="<?= vrm_lang_esc('VrmOptionalLabelPlaceholder', 'Optional label') ?>">
                        </div>
                        <div class="col-md-4">
                            <label for="rtt_status" class="form-label"><?= vrm_lang_esc('VrmStatus', 'Status') ?></label>
                            <select class="form-select" id="rtt_status" name="status">
                                <option value="active"><?= vrm_lang_esc('VrmStatusActive', 'active') ?></option>
                                <option value="inactive"><?= vrm_lang_esc('VrmStatusInactive', 'inactive') ?></option>
                            </select>
                        </div>
                    </div>
                    <div class="mb-3">
                        <label class="form-label"><?= vrm_lang_esc('VrmRiskTemplatesSection', 'Risk templates *') ?></label>
                        <p class="form-text small mb-2 mb-0"><?= vrm_lang_esc('VrmRiskTemplatesPickerHint', 'Data source: vendor_risk_templates.') ?></p>
                        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2 mt-2">
                            <span class="small text-muted"><?= vrm_lang_esc('VrmSelectedCount', 'Selected:') ?> <strong id="rtt_selected_count">0</strong></span>
                        </div>
                        <div class="row g-2 align-items-end mb-2" id="rtt_picker_filters">
                            <div class="col-md-6">
                                <label for="rtt_filter_name" class="form-label small mb-1"><?= $escaper->escapeHtml($rtt_i18n['filterRiskName']) ?></label>
                                <input type="text" class="form-control form-control-sm" id="rtt_filter_name" autocomplete="off" placeholder="<?= $escaper->escapeHtml($rtt_i18n['filterRiskName']) ?>">
                            </div>
                            <div class="col-md-6">
                                <label for="rtt_filter_category" class="form-label small mb-1"><?= $escaper->escapeHtml($rtt_i18n['filterRiskCategory']) ?></label>
                                <select class="form-select form-select-sm" id="rtt_filter_category">
                                    <option value=""><?= $escaper->escapeHtml($rtt_i18n['allCategories']) ?></option>
<?php foreach ($rtt_picker_categories as $rtt_cat_opt) { ?>
                                    <option value="<?= $escaper->escapeHtml($rtt_cat_opt['value']) ?>"><?= $escaper->escapeHtml($rtt_cat_opt['label']) ?></option>
<?php } ?>
                                </select>
                            </div>
                        </div>
                        <div class="d-flex justify-content-end gap-2 mb-2">
                            <button type="button" class="btn btn-sm btn-outline-primary" id="rtt_select_all"><?= vrm_lang_esc('VrmSelectAll', 'Select All') ?></button>
                            <button type="button" class="btn btn-sm btn-outline-secondary" id="rtt_clear_all"><?= vrm_lang_esc('VrmClearAll', 'Clear') ?></button>
                        </div>
                        <div id="rtt_picker_wrap" class="table-responsive">
                            <table id="rtt_picker_table" class="table table-striped table-bordered table-sm w-100">
                                <thead>
                                    <tr>
                                        <th><?= vrm_lang_esc('VrmIdRisk', 'Risk ID') ?></th>
                                        <th><?= vrm_lang_esc('VrmRiskTemplateName', 'Risk template name') ?></th>
                                        <th><?= vrm_lang_esc('VrmRiskDescription', 'Risk description') ?></th>
                                        <th class="text-center align-middle" title="<?= $escaper->escapeHtml(vrm_lang('VrmRiskScoreNorm10Title', 'Raw risk score (1-25 scale)')) ?>"><?= vrm_lang_esc('VrmInherentRiskShort', 'Inherent risk') ?></th>
                                        <th class="text-center align-middle" title="<?= $escaper->escapeHtml(vrm_lang('VrmRiskScoreNorm10Title', 'Raw risk score (1-25 scale)')) ?>"><?= vrm_lang_esc('VrmResidualRiskShort', 'Residual risk') ?></th>
                                        <th class="text-center" data-orderable="false"><?= vrm_lang_esc('VrmPickerSelect', 'Select') ?></th>
                                    </tr>
                                </thead>
                                <tbody></tbody>
                            </table>
                        </div>
                        <div class="form-text"><?= vrm_lang_esc('VrmPickerSelectionHelp', 'Check rows to include.') ?></div>
                    </div>
                </form>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal"><?= vrm_lang_esc('Cancel', 'Cancel') ?></button>
                <button type="button" class="btn btn-primary" id="rtt_save"><?= vrm_lang_esc('Save', 'Save') ?></button>
            </div>
        </div>
    </div>
</div>

<div id="rtt-preview-dialog" class="modal fade" tabindex="-1" role="dialog" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-scrollable" role="document">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="rtt_preview_title"><?= vrm_lang_esc('VrmTemplatesInSet', 'Templates in set') ?></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="<?= vrm_lang_esc('Close', 'Close') ?>"></button>
            </div>
            <div class="modal-body">
                <p class="text-muted small mb-2" id="rtt_preview_sub"></p>
                <div id="rtt_preview_wrap" class="table-responsive">
                            <table id="rtt_preview_table" class="table table-striped table-bordered table-sm w-100">
                                <thead>
                                    <tr>
                                        <!-- Must match DataTables hidden sort column `_ord`; keeps header/body columns aligned -->
                                        <th class="d-none" scope="col"><span class="visually-hidden"><?= vrm_lang_esc('VrmSetOrderHidden', 'Set order') ?></span></th>
                                        <th scope="col"><?= vrm_lang_esc('VrmIdRisk', 'Risk ID') ?></th>
                                        <th scope="col"><?= vrm_lang_esc('VrmRiskTemplateName', 'Risk template name') ?></th>
                                        <th scope="col"><?= vrm_lang_esc('VrmRiskDescription', 'Risk description') ?></th>
                                        <th scope="col" class="text-center align-middle" title="<?= $escaper->escapeHtml(vrm_lang('VrmRiskScoreNorm10Title', 'Raw risk score (1-25 scale)')) ?>"><?= vrm_lang_esc('VrmInherentRiskShort', 'Inherent risk') ?></th>
                                        <th scope="col" class="text-center align-middle" title="<?= $escaper->escapeHtml(vrm_lang('VrmRiskScoreNorm10Title', 'Raw risk score (1-25 scale)')) ?>"><?= vrm_lang_esc('VrmResidualRiskShort', 'Residual risk') ?></th>
                                    </tr>
                                </thead>
                        <tbody></tbody>
                    </table>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal"><?= vrm_lang_esc('Close', 'Close') ?></button>
            </div>
        </div>
    </div>
</div>

<script>
var RTT_I18N = <?= json_encode($rtt_i18n, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?>;
window.VRM_CSRF = <?= json_encode($vrm_csrf_token, JSON_THROW_ON_ERROR) ?>;
function vrmPostData(payload) {
    var d = payload || {};
    if (window.VRM_CSRF) {
        d.csrf_token = window.VRM_CSRF;
    }
    return d;
}
$(document).ready(function() {
    var RTT = window.RTT_I18N || {};

    function rttEsc(s) {
        return $('<div/>').text(s == null ? '' : String(s)).html();
    }

    function rttBuildStatusFilterOptions() {
        return '<option value="">' + rttEsc(RTT.filterEmpty || '—') + '</option>'
            + '<option value="active">' + rttEsc(RTT.statusActive || 'active') + '</option>'
            + '<option value="inactive">' + rttEsc(RTT.statusInactive || 'inactive') + '</option>';
    }

    $.ajaxSetup({
        beforeSend: function(xhr, settings) {
            if (settings.type && settings.type.toUpperCase() === 'POST'
                && settings.url && settings.url.indexOf('/vrm/api/') !== -1
                && window.VRM_CSRF) {
                xhr.setRequestHeader('X-CSRF-Token', window.VRM_CSRF);
            }
        }
    });
    /** Clone header filter row (orderCellsTop). dtGetter() returns DataTable API after init. */
    function rttAttachHeadFilterRow($table, dtGetter) {
        var $thead = $table.find('thead');
        $thead.find('tr:first').clone(true).appendTo($thead).addClass('vrm-dt-filter-row');
        var $hdr = $thead.find('tr:first th');
        $thead.find('tr.vrm-dt-filter-row th').each(function(i) {
            var $th = $(this);
            var name = $th.attr('data-name') || '';
            var label = $hdr.eq(i).text().trim();
            $th.empty();
            if (name === 'actions') {
                $th.html('<span class="text-muted small">' + rttEsc(RTT.filterEmpty || '—') + '</span>');
                return;
            }
            var $ctl;
            if (name === 'status') {
                $ctl = $('<select class="form-select form-select-sm"></select>').html(rttBuildStatusFilterOptions());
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

    /** Override global defaults ({@link ../header.php} sets serverSide: true for other tables); this endpoint returns plain arrays, not SSP. */
    var rttDataTable;
    rttAttachHeadFilterRow($('#rtt_table'), function() { return rttDataTable; });
    rttDataTable = $('#rtt_table').DataTable({
        processing: false,
        serverSide: false,
        orderCellsTop: true,
        scrollX: true,
        ajax: {
            url: '../vrm/api/risk_template_tables_api.php',
            type: 'POST',
            data: { action: 'list' },
            dataSrc: vrmDtAjaxDataSrc
        },
        columns: [
            { data: 'name' },
            { data: 'description' },
            {
                data: 'status',
                render: function(d) {
                    var activeLabel = rttEsc(RTT.statusActive || 'active');
                    var inactiveLabel = rttEsc(RTT.statusInactive || 'inactive');
                    return d === 'active'
                        ? '<span class="badge bg-success">' + activeLabel + '</span>'
                        : '<span class="badge bg-secondary">' + inactiveLabel + '</span>';
                }
            },
            { data: 'version', className: 'text-center' },
            {
                data: 'template_count',
                className: 'text-center',
                render: function(d, type, row) {
                    var n = row && row.template_count != null ? parseInt(row.template_count, 10) : 0;
                    return isNaN(n) ? '0' : String(n);
                }
            },
            { data: 'updated_at' },
            {
                data: null,
                orderable: false,
                searchable: false,
                className: 'text-center',
                render: function(data, type, row) {
                    var id = row && row.id != null ? row.id : '';
                    if (id === '') {
                        return '';
                    }
                    return '<div class="d-flex flex-wrap gap-1 justify-content-center">' +
                        '<button type="button" class="btn btn-sm rtt_preview" style="background-color:#51A351; color:#fff;" data-id="' + id + '">' + rttEsc(RTT.preview || 'Preview') + '</button>' +
                        '<button type="button" class="btn btn-sm btn-primary rtt_edit" data-id="' + id + '">' + rttEsc(RTT.edit || 'Edit') + '</button>' +
                        '<button type="button" class="btn btn-sm btn-danger rtt_delete" data-id="' + id + '">' + rttEsc(RTT.delete || 'Delete') + '</button>' +
                        '</div>';
                }
            }
        ],
        responsive: false,
        pageLength: 25
    });

    var rttPickerDT = null;
    var rttPickerOrder = [];
    var rttPreviewDT = null;
    var rttPickerFilterSearchIdx = null;

    function rttResetPickerFilters() {
        $('#rtt_filter_name').val('');
        $('#rtt_filter_category').val('');
    }

    function rttRemovePickerFilterSearch() {
        if (rttPickerFilterSearchIdx !== null) {
            $.fn.dataTable.ext.search.splice(rttPickerFilterSearchIdx, 1);
            rttPickerFilterSearchIdx = null;
        }
    }

    function rttInstallPickerFilterSearch() {
        rttRemovePickerFilterSearch();
        rttPickerFilterSearchIdx = $.fn.dataTable.ext.search.length;
        $.fn.dataTable.ext.search.push(function(settings, _searchData, dataIndex) {
            if (!settings || !settings.nTable || settings.nTable.id !== 'rtt_picker_table' || !rttPickerDT) {
                return true;
            }
            var row = rttPickerDT.row(dataIndex).data();
            if (!row) {
                return true;
            }
            var nameQ = ($('#rtt_filter_name').val() || '').trim().toLowerCase();
            var catQ = ($('#rtt_filter_category').val() || '').trim();
            if (nameQ !== '' && String(row.title || '').toLowerCase().indexOf(nameQ) === -1) {
                return false;
            }
            if (catQ !== '' && String(row.category || '') !== catQ) {
                return false;
            }
            return true;
        });
    }

    function rttRedrawPickerTable() {
        if (rttPickerDT) {
            rttPickerDT.draw();
        }
    }

    function escapeHtml(s) {
        if (s == null || s === '') {
            return '';
        }
        return $('<div/>').text(String(s)).html();
    }

    function escapeAttr(s) {
        return String(s == null ? '' : s)
            .replace(/&/g, '&amp;')
            .replace(/"/g, '&quot;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;');
    }

    function updateRttPickerSelectedCount() {
        $('#rtt_selected_count').text(String(rttPickerOrder.length));
    }

    /** Preserve order from argument; dedupe by first occurrence only. */
    function normalizeRttPickerOrder(sel) {
        var seen = {};
        var out = [];
        $.each(sel || [], function(_, v) {
            var id = parseInt(v, 10);
            if (isNaN(id) || id <= 0 || seen[id]) {
                return;
            }
            seen[id] = true;
            out.push(id);
        });
        return out;
    }

    function rttVrmLevelToNum(label) {
        var map = { 'Very Low': 1, 'Low': 2, 'Medium': 3, 'High': 4, 'Very High': 5 };
        if (label == null || label === '') {
            return 0;
        }
        return map[String(label)] || 0;
    }

    function rttVrmScoresFromImpactLikelihood(impact, likelihood) {
        var ni = rttVrmLevelToNum(impact);
        var nl = rttVrmLevelToNum(likelihood);
        var raw = (ni > 0 && nl > 0) ? ni * nl : 0;
        var norm = Math.round(raw * 100) / 100;
        return { inherent_score: norm, residual_score: norm };
    }

    /** Sort by set order; shape matches vendor_templates_picker rows (no checkbox). */
    function rttPreviewItemsToPickerShape(items) {
        var sorted = (items || []).slice().sort(function(a, b) {
            return (parseInt(a.order_index, 10) || 0) - (parseInt(b.order_index, 10) || 0);
        });
        var rows = [];
        $.each(sorted, function(ord, it) {
            var ni = rttVrmLevelToNum(it.default_impact);
            var nl = rttVrmLevelToNum(it.default_likelihood);
            var inherentRaw = (ni > 0 && nl > 0) ? ni * nl : 0;
            var inherentScore = Math.round(inherentRaw * 100) / 100;

            var ri = rttVrmLevelToNum(it.residual_impact || it.default_impact);
            var rl = rttVrmLevelToNum(it.residual_likelihood || it.default_likelihood);
            var residualRaw = (ri > 0 && rl > 0) ? ri * rl : 0;
            var residualScore = Math.round(residualRaw * 100) / 100;

            rows.push({
                _ord: ord,
                id: parseInt(it.risk_template_id, 10),
                title: it.title || '',
                description: it.description != null ? String(it.description) : '',
                inherent_score: inherentScore,
                residual_score: residualScore,
                is_active: parseInt(it.is_active, 10) ? 1 : 0
            });
        });
        return rows;
    }

    /** @param includeSelectColumn {boolean} @param opts {{ previewOrder?: boolean }} */
    function rttTemplatePickerColumnDefs(includeSelectColumn, opts) {
        opts = opts || {};
        var cols = [];
        if (opts.previewOrder) {
            cols.push({ data: '_ord', visible: false, searchable: false, type: 'num' });
        }
        cols.push(
            { data: 'id', className: 'text-center', searchable: false, type: 'num' },
            { data: 'title' },
            {
                data: 'description',
                render: function(d) {
                    var full = d != null ? String(d) : '';
                    var cut = full.length > 100 ? full.substring(0, 100) + '\u2026' : full;
                    return '<span title="' + escapeAttr(full) + '">' + escapeHtml(cut) + '</span>';
                }
            },
            {
                data: 'inherent_score',
                className: 'text-center align-middle',
                searchable: false,
                type: 'num',
                render: function(d, type) {
                    if (type === 'sort') {
                        return parseFloat(d) || 0;
                    }
                    return VrmRiskUi.riskBadgeNorm10(d);
                }
            },
            {
                data: 'residual_score',
                className: 'text-center align-middle',
                searchable: false,
                type: 'num',
                render: function(d, type) {
                    if (type === 'sort') {
                        return parseFloat(d) || 0;
                    }
                    return VrmRiskUi.riskBadgeNorm10(d);
                }
            }
        );
        if (includeSelectColumn) {
            cols.push({
                data: null,
                orderable: false,
                searchable: false,
                className: 'text-center',
                render: function(data_, type_, row) {
                    var id = parseInt(row.id, 10);
                    var checked = rttPickerOrder.indexOf(id) !== -1 ? ' checked' : '';
                    return '<input type="checkbox" class="form-check-input rtt-pick-cb" value="' + id +
                        '"' + checked + ' aria-label="' + escapeAttr(RTT.selectTemplateAria || 'Select template') + '">';
                }
            });
        }
        return cols;
    }

    function rttTemplatePickerRowCallback(row, rd) {
        $(row).removeClass('table-secondary');
        if (rd && !rd.is_active) {
            $(row).addClass('table-secondary');
        }
    }

    function loadVendorTemplatesIntoPicker(selectedIds, done) {
        rttPickerOrder = normalizeRttPickerOrder(selectedIds);
        $.ajax({
            url: '../vrm/api/risk_template_tables_api.php',
            type: 'POST',
            data: { action: 'vendor_templates_picker' },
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
                if (!data.success || !data.data) {
                    if (typeof done === 'function') {
                        done();
                    }
                    return;
                }
                if ($.fn.DataTable.isDataTable('#rtt_picker_table')) {
                    $('#rtt_picker_table').DataTable().clear().destroy();
                }
                $('#rtt_picker_table tbody').empty();
                rttInstallPickerFilterSearch();
                rttPickerDT = $('#rtt_picker_table').DataTable({
                    processing: false,
                    serverSide: false,
                    data: data.data,
                    columns: rttTemplatePickerColumnDefs(true),
                    pageLength: 10,
                    lengthMenu: [[10, 25, 50, -1], [10, 25, 50, RTT.datatableAll || 'All']],
                    order: [[0, 'asc']],
                    autoWidth: false,
                    responsive: false,
                    rowCallback: rttTemplatePickerRowCallback
                });
                rttResetPickerFilters();
                updateRttPickerSelectedCount();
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

    function getSelectedTemplateIdsInPickerOrder() {
        return rttPickerOrder.slice();
    }

    $('#rtt-dialog').on('change', '.rtt-pick-cb', function() {
        var id = parseInt($(this).val(), 10);
        if (isNaN(id)) {
            return;
        }
        if ($(this).prop('checked')) {
            rttPickerOrder = rttPickerOrder.filter(function(x) { return x !== id; });
            rttPickerOrder.push(id);
        } else {
            rttPickerOrder = rttPickerOrder.filter(function(x) { return x !== id; });
        }
        updateRttPickerSelectedCount();
    });

    $('#rtt_select_all').on('click', function() {
        if (!rttPickerDT) {
            return;
        }
        var ids = [];
        rttPickerDT.rows().every(function() {
            var id = parseInt(this.data().id, 10);
            if (!isNaN(id) && id > 0) {
                ids.push(id);
            }
        });
        rttPickerOrder = ids;
        rttPickerDT.$('.rtt-pick-cb').prop('checked', true);
        updateRttPickerSelectedCount();
    });

    $('#rtt_clear_all').on('click', function() {
        rttPickerOrder = [];
        if (rttPickerDT) {
            rttPickerDT.$('.rtt-pick-cb').prop('checked', false);
        }
        updateRttPickerSelectedCount();
    });

    $('#rtt_filter_name').on('input', function() {
        rttRedrawPickerTable();
    });
    $('#rtt_filter_category').on('change', function() {
        rttRedrawPickerTable();
    });

    $('#rtt-dialog').on('hidden.bs.modal', function() {
        rttRemovePickerFilterSearch();
        if ($.fn.DataTable.isDataTable('#rtt_picker_table')) {
            $('#rtt_picker_table').DataTable().clear().destroy();
        }
        $('#rtt_picker_table tbody').empty();
        rttPickerDT = null;
        rttPickerOrder = [];
        rttResetPickerFilters();
        $('#rtt_selected_count').text('0');
    });

    $('#rtt-preview-dialog').on('hidden.bs.modal', function() {
        if ($.fn.DataTable.isDataTable('#rtt_preview_table')) {
            $('#rtt_preview_table').DataTable().clear().destroy();
        }
        $('#rtt_preview_table tbody').empty();
        rttPreviewDT = null;
        $('#rtt_preview_sub').text('');
    });

    $(document).on('click', '.rtt_preview', function() {
        var id = $(this).data('id');
        if (!id) {
            return;
        }
        $('#rtt_preview_title').text(RTT.templatesInSet || 'Templates in set');
        $('#rtt_preview_sub').text(RTT.loading || 'Loading…');
        if ($.fn.DataTable.isDataTable('#rtt_preview_table')) {
            $('#rtt_preview_table').DataTable().clear().destroy();
        }
        $('#rtt_preview_table tbody').empty();
        $('#rtt-preview-dialog').modal('show');
        $.ajax({
            url: '../vrm/api/risk_template_tables_api.php',
            type: 'POST',
            data: { action: 'preview', table_id: id },
            dataType: 'text',
            success: function(response) {
                var data;
                try {
                    data = typeof response === 'string' ? JSON.parse(response) : response;
                } catch (e) {
                    $('#rtt_preview_sub').text(RTT.previewLoadFailed || 'Could not load preview.');
                    return;
                }
                if (!data.success || !data.items) {
                    $('#rtt_preview_sub').text(data.message || (RTT.previewNothing || 'Nothing to show.'));
                    return;
                }
                var rows = rttPreviewItemsToPickerShape(data.items);
                var subFmt = RTT.previewSubFormat || '%s template(s)';
                $('#rtt_preview_sub').text(subFmt.replace('%s', String(rows.length)));
                rttPreviewDT = $('#rtt_preview_table').DataTable({
                    processing: false,
                    serverSide: false,
                    data: rows,
                    columns: rttTemplatePickerColumnDefs(false, { previewOrder: true }),
                    pageLength: 10,
                    lengthMenu: [[10, 25, 50, -1], [10, 25, 50, RTT.datatableAll || 'All']],
                    order: [[0, 'asc']],
                    autoWidth: false,
                    responsive: false,
                    rowCallback: rttTemplatePickerRowCallback
                });
            },
            error: function() {
                $('#rtt_preview_sub').text(RTT.requestFailed || 'Request failed');
            }
        });
    });

    $('#rtt_add').on('click', function() {
        $('#rtt_id').val('');
        $('#rtt-form')[0].reset();
        $('#rtt_version').val('1');
        $('#rtt_status').val('active');
        loadVendorTemplatesIntoPicker([], function() {
            $('#rtt-dialog .modal-title').text(RTT.addTemplateSetTitle || 'Add template set');
            $('#rtt-dialog').modal('show');
        });
    });

    $(document).on('click', '.rtt_edit', function() {
        var id = $(this).data('id');
        $.ajax({
            url: '../vrm/api/risk_template_tables_api.php',
            type: 'POST',
            data: { action: 'get', id: id },
            dataType: 'text',
            success: function(response) {
                var data;
                try {
                    data = typeof response === 'string' ? JSON.parse(response) : response;
                } catch (e) {
                    alert(RTT.couldNotLoadSet || 'Could not load set');
                    return;
                }
                if (!data.success || !data.table) {
                    alert(data.message || (RTT.notFound || 'Not found'));
                    return;
                }
                var t = data.table;
                var selected = [];
                if (t.items) {
                    $.each(t.items, function(i, it) {
                        if (it.risk_template_id) {
                            selected.push(it.risk_template_id);
                        }
                    });
                }
                loadVendorTemplatesIntoPicker(selected, function() {
                    $('#rtt_id').val(t.id);
                    $('#rtt_name').val(t.name);
                    $('#rtt_description').val(t.description || '');
                    $('#rtt_criticality').val(t.criticality || '');
                    $('#rtt_vendor_type').val(t.vendor_type || '');
                    $('#rtt_status').val(t.status || 'active');
                    $('#rtt_version').val(t.version || 1);
                    $('#rtt-dialog .modal-title').text(RTT.editTemplateSetTitle || 'Edit template set');
                    $('#rtt-dialog').modal('show');
                });
            }
        });
    });

    $(document).on('click', '.rtt_delete', function() {
        var id = $(this).data('id');
        confirm(RTT.confirmDelete || 'Delete this template set?', function() {
            $.ajax({
                url: '../vrm/api/risk_template_tables_api.php',
                type: 'POST',
                data: vrmPostData({ action: 'delete', id: id }),
                dataType: 'text',
                success: function(response) {
                    var data;
                    try {
                        data = typeof response === 'string' ? JSON.parse(response) : response;
                    } catch (e) {
                        alert(RTT.invalidResponse || 'Invalid response');
                        return;
                    }
                    if (data.success) {
                        rttDataTable.ajax.reload();
                        alert(data.message || (RTT.deleted || 'Deleted'));
                    } else {
                        alert(data.message || (RTT.error || 'Error'));
                    }
                },
                error: function(xhr) {
                    var msg = (xhr.responseJSON && xhr.responseJSON.message) ? xhr.responseJSON.message : (RTT.requestFailed || 'Request failed');
                    alert((RTT.error || 'Error') + ': ' + msg);
                }
            });
        });
    });

    $('#rtt_save').on('click', function() {
        var ids = getSelectedTemplateIdsInPickerOrder();
        if (ids.length < 1) {
            alert(RTT.selectAtLeastOne || 'Select at least one risk template.');
            return;
        }
        var payload = {
            action: $('#rtt_id').val() ? 'update' : 'create',
            name: $('#rtt_name').val(),
            description: $('#rtt_description').val(),
            criticality: $('#rtt_criticality').val(),
            vendor_type: $('#rtt_vendor_type').val(),
            status: $('#rtt_status').val(),
            version: $('#rtt_version').val(),
            template_ids: ids.join(',')
        };
        if ($('#rtt_id').val()) {
            payload.id = $('#rtt_id').val();
        }
        $.ajax({
            url: '../vrm/api/risk_template_tables_api.php',
            type: 'POST',
            data: vrmPostData(payload),
            dataType: 'text',
            success: function(response) {
                var data;
                try {
                    data = typeof response === 'string' ? JSON.parse(response) : response;
                } catch (e) {
                    alert(RTT.invalidResponse || 'Invalid response');
                    return;
                }
                if (data.success) {
                    $('#rtt-dialog').modal('hide');
                    rttDataTable.ajax.reload();
                    alert(data.message || (RTT.saved || 'Saved'));
                } else {
                    alert(data.message || (RTT.error || 'Error'));
                }
            }
        });
    });
});
</script>

<?php
    render_footer();
