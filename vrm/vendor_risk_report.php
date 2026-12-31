<?php
    /* This Source Code Form is subject to the terms of the Mozilla Public
    * License, v. 2.0. If a copy of the MPL was not distributed with this
    * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

    require_once(realpath(__DIR__ . '/../includes/renderutils.php'));
    require_once(realpath(__DIR__ . '/includes/vrm_lang.php'));
    require_once(realpath(__DIR__ . '/includes/vrm_ui_access.php'));
    require_once(realpath(__DIR__ . '/includes/vrm_reporting_sql.php'));

    vrm_ensure_session_for_vrm();
    vrm_page_require_capability(VRM_CAP_THIRDPARTY_REPORT_VIEW, 'vendors.php');
    render_header_and_sidebar(['tabs:logic', 'easyui', 'datatables', 'datatables:rowgroup', 'datatables:rowreorder', 'CUSTOM:common.js', 'CUSTOM:vrm_helpers.js'], []);

    $vrm_report_category_options = vrm_reporting_category_filter_options();
    $vrm_report_category_badge_styles = ['bg-primary', 'bg-success', 'bg-warning', 'bg-info', 'bg-secondary', 'bg-danger', 'bg-dark'];
    $vrm_report_category_badge_by_value = [];
    foreach ($vrm_report_category_options as $i => $cat) {
        $vrm_report_category_badge_by_value[$cat['value']] = $vrm_report_category_badge_styles[$i % count($vrm_report_category_badge_styles)];
    }
    $vrm_report_category_badge_by_value['Custom'] = 'light text-dark';

?>
<div class="row vrm_vendor_risk_report">
    <div class="col-12">
        <style>
        /* Column title row: distinct from filter row (#f8f9fa) and striped body — no table-dark */
        .vrm_vendor_risk_report #top-risks-table thead > tr:first-child th {
            background: #f1c2c6 !important;
            color: #4a1518 !important;
            border-color: #e5aeb3 !important;
            font-weight: 600;
            vertical-align: middle;
        }
        .vrm_vendor_risk_report #vendor-summary-table thead > tr:first-child th {
            background: #c5e8d0 !important;
            color: #0f3d1f !important;
            border-color: #aed9bc !important;
            font-weight: 600;
            vertical-align: middle;
        }
        .vrm_vendor_risk_report #template-comparison-table thead > tr:first-child th {
            background: #ffe9a8 !important;
            color: #5c4300 !important;
            border-color: #f5dc85 !important;
            font-weight: 600;
            vertical-align: middle;
        }
        .vrm_vendor_risk_report #top-risks-table thead tr.vrm-dt-filter-row th,
        .vrm_vendor_risk_report #vendor-summary-table thead tr.vrm-dt-filter-row th,
        .vrm_vendor_risk_report #template-comparison-table thead tr.vrm-dt-filter-row th {
            padding: .35rem .25rem;
            vertical-align: middle;
            background: #f8f9fa !important;
            color: #212529;
        }
        .vrm_vendor_risk_report #top-risks-table thead tr.vrm-dt-filter-row input,
        .vrm_vendor_risk_report #top-risks-table thead tr.vrm-dt-filter-row select,
        .vrm_vendor_risk_report #vendor-summary-table thead tr.vrm-dt-filter-row input,
        .vrm_vendor_risk_report #vendor-summary-table thead tr.vrm-dt-filter-row select,
        .vrm_vendor_risk_report #template-comparison-table thead tr.vrm-dt-filter-row input,
        .vrm_vendor_risk_report #template-comparison-table thead tr.vrm-dt-filter-row select {
            width: 100%;
        }
        </style>
        <div class="mt-2">
            <h3><?= vrm_lang_esc('VrmThirdPartyRiskReportTitle', 'Third-Party Risk Management - Risk Report') ?></h3>
            <p class="text-muted"><?= vrm_lang_esc('VrmThirdPartyRiskReportSubtitle', 'Comprehensive vendor risk analysis and reporting') ?></p>
        </div>
        
        <!-- Report Filters -->
        <div class="card mb-3">
            <div class="card-header bg-primary text-white">
                <h5 class="mb-0"><?= vrm_lang_esc('VrmReportFilters', 'Report Filters') ?></h5>
            </div>
            <div class="card-body">
                <form id="report-filters">
                    <div class="row">
                        <div class="col-md-3">
                            <label for="filter_vendor" class="form-label"><?= vrm_lang_esc('VrmFilterVendor', 'Vendor') ?></label>
                            <select class="form-select" id="filter_vendor" name="vendor_id">
                                <option value=""><?= vrm_lang_esc('VrmAllVendors', 'All vendors') ?></option>
                            </select>
                        </div>
                        <div class="col-md-3">
                            <label for="filter_year" class="form-label"><?= vrm_lang_esc('VrmFilterAssessmentYear', 'Assessment year') ?></label>
                            <select class="form-select" id="filter_year" name="assessment_year">
                                <option value=""><?= vrm_lang_esc('VrmAllYears', 'All years') ?></option>
                            </select>
                        </div>
                        <div class="col-md-3">
                            <label for="filter_status" class="form-label"><?= vrm_lang_esc('VrmFilterStatus', 'Status') ?></label>
                            <select class="form-select" id="filter_status" name="status">
                                <option value=""><?= vrm_lang_esc('VrmAllStatuses', 'All statuses') ?></option>
                                <option value="Approved">Approved</option>
                                <option value="Submitted">Submitted</option>
                                <option value="Draft">Draft</option>
                                <option value="Rejected">Rejected</option>
                            </select>
                        </div>
                        <div class="col-md-3">
                            <label for="filter_category" class="form-label"><?= vrm_lang_esc('VrmFilterRiskCategory', 'Risk category') ?></label>
                            <select class="form-select" id="filter_category" name="category">
                                <option value=""><?= vrm_lang_esc('VrmAllCategories', 'All categories') ?></option>
<?php foreach ($vrm_report_category_options as $vrm_report_cat) { ?>
                                <option value="<?= $escaper->escapeHtml($vrm_report_cat['value']) ?>"><?= $escaper->escapeHtml($vrm_report_cat['label']) ?></option>
<?php } ?>
                            </select>
                        </div>
                    </div>
                    <div class="row mt-3">
                        <div class="col-md-12 text-end">
                            <button type="button" class="btn btn-primary" id="apply-filters"><?= vrm_lang_esc('VrmApplyFilters', 'Apply Filters') ?></button>
                            <button type="button" class="btn btn-secondary" id="reset-filters"><?= vrm_lang_esc('VrmReset', 'Reset') ?></button>
                            <button type="button" class="btn btn-success" id="export-report"><?= vrm_lang_esc('VrmExportReport', 'Export Report') ?></button>
                        </div>
                    </div>
                </form>
            </div>
        </div>

        <!-- Executive Summary -->
        <div class="card mb-3">
            <div class="card-header bg-info text-white">
                <h5 class="mb-0"><?= vrm_lang_esc('VrmExecutiveSummary', 'Executive summary') ?></h5>
            </div>
            <div class="card-body">
                <div class="row" id="executive-summary">
                    <div class="col-md-3">
                        <div class="card text-center">
                            <div class="card-body">
                                <h4 class="text-primary" id="total-vendors">0</h4>
                                <p class="mb-0"><?= vrm_lang_esc('VrmTotalVendors', 'Total vendors') ?></p>
                            </div>
                        </div>
                    </div>
                    <div class="col-md-3">
                        <div class="card text-center">
                            <div class="card-body">
                                <h4 class="text-success" id="approved-assessments">0</h4>
                                <p class="mb-0"><?= vrm_lang_esc('VrmApprovedAssessments', 'Approved assessments') ?></p>
                            </div>
                        </div>
                    </div>
                    <div class="col-md-3">
                        <div class="card text-center">
                            <div class="card-body">
                                <h4 class="text-warning" id="high-risk-vendors">0</h4>
                                <p class="mb-0"><?= vrm_lang_esc('VrmHighRiskVendors', 'High risk vendors') ?></p>
                            </div>
                        </div>
                    </div>
                    <div class="col-md-3">
                        <div class="card text-center">
                            <div class="card-body">
                                <h4 class="text-danger" id="open-risks">0</h4>
                                <p class="mb-0"><?= vrm_lang_esc('VrmOpenRisks', 'Open risks') ?></p>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <div class="row mb-3">
            <div class="col-md-12">
                <p class="form-text mb-0"><?= vrm_lang_esc('VrmRiskScoreScaleHelp', 'Displayed risk scores use the raw 1–25 scale (impact × likelihood on 1–5 each).') ?></p>
            </div>
        </div>

        <!-- Vendor Summary Section -->
        <div class="card mb-3">
            <div class="card-header bg-success text-white">
                <h5 class="mb-0"><?= vrm_lang_esc('VrmVendorRiskSummary', 'Vendor risk summary') ?></h5>
            </div>
            <div class="card-body">
                <div class="table-responsive">
                    <table class="table table-bordered table-striped table-hover" width="100%" id="vendor-summary-table">
                        <thead>
                            <tr>
                                <th width="15%" data-name="vendor_name"><?= vrm_lang_esc('VrmVendorNameTh', 'Vendor name') ?></th>
                                <th width="10%" data-name="service_type"><?= vrm_lang_esc('VrmServiceType', 'Service type') ?></th>
                                <th width="10%" data-name="criticality"><?= vrm_lang_esc('VrmCriticality', 'Criticality') ?></th>
                                <th width="8%" data-name="assessment_status"><?= vrm_lang_esc('VrmAssessmentStatus', 'Assessment status') ?></th>
                                <th width="8%" data-name="total_risks"><?= vrm_lang_esc('VrmTotalRisks', 'Total risks') ?></th>
                                <th width="8%" data-name="high_risks"><?= vrm_lang_esc('VrmHighRisks', 'High risks') ?></th>
                                <th width="8%" data-name="medium_risks"><?= vrm_lang_esc('VrmMediumRisks', 'Medium risks') ?></th>
                                <th width="8%" data-name="low_risks"><?= vrm_lang_esc('VrmLowRisks', 'Low risks') ?></th>
                                <th width="8%" data-name="last_updated"><?= vrm_lang_esc('VrmLastUpdated', 'Last updated') ?></th>
                                <th width="8%" class="text-center" data-name="actions"><?= vrm_lang_esc('VrmActions', 'Actions') ?></th>
                            </tr>
                        </thead>
                        <tbody>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>  
        <!-- Top Risks Section -->
        <div class="card mb-3">
            <div class="card-header bg-danger text-white">
                <h5 class="mb-0"><?= vrm_lang_esc('VrmTopRisksByResidualScore', 'Top risks by residual score') ?></h5>
            </div>
            <div class="card-body">
                <div class="table-responsive">
                    <table class="table table-bordered table-striped table-hover" width="100%" id="top-risks-table">
                        <thead>
                            <tr>
                                <th width="5%" data-name="rank"><?= vrm_lang_esc('VrmRank', 'Rank') ?></th>
                                <th width="6%" data-name="risk_id"><?= vrm_lang_esc('RiskID', 'Risk ID') ?></th>
                                <th width="11%" data-name="vendor_name"><?= vrm_lang_esc('VrmFilterVendor', 'Vendor') ?></th>
                                <th width="14%" data-name="risk_title"><?= vrm_lang_esc('VrmRiskName', 'Risk name') ?></th>
                                <th width="7%" data-name="category"><?= vrm_lang_esc('Category', 'Category') ?></th>
                                <th width="11%" class="text-center align-middle" data-name="residual_impact"><?= vrm_lang_esc('VrmResidualImpactShort', 'Residual Impact') ?></th>
                                <th width="11%" class="text-center align-middle" data-name="residual_likelihood"><?= vrm_lang_esc('VrmResidualLikelihoodShort', 'Residual Likelihood') ?></th>
                                <th width="10%" class="text-center align-middle" data-name="risk_score" title="<?= vrm_lang_esc('VrmRiskScoreNorm10Title', 'Raw risk score (1-25 scale)') ?>"><?= vrm_lang_esc('VrmRiskScoreShort', 'Risk score') ?></th>
                                <th width="7%" data-name="status"><?= vrm_lang_esc('VrmFilterStatus', 'Status') ?></th>
                                <th width="9%" data-name="owner"><?= vrm_lang_esc('VrmOwner', 'Owner') ?></th>
                                <th width="7%" class="text-center" data-name="actions"><?= vrm_lang_esc('VrmActions', 'Actions') ?></th>
                            </tr>
                        </thead>
                        <tbody>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        
        <!--
         Template Comparison Section
        <div class="card mb-3">
            <div class="card-header bg-warning text-white">
                <h5 class="mb-0">Template-Based Risk Comparison</h5>
            </div>
            <div class="card-body">
                <div class="row mb-3">
                    <div class="col-md-12">
                        <p class="text-muted">Compare how vendors perform against standard risk templates</p>
                    </div>
                </div>
                <div class="table-responsive">
                    <table class="table table-bordered table-striped table-hover" width="100%" id="template-comparison-table">
                        <thead>
                            <tr>
                                <th width="20%" data-name="template_title">Risk Template</th>
                                <th width="10%" data-name="category">Category</th>
                                <th width="15%" class="text-center align-middle" data-name="avg_inherent_score" title="Raw risk score (1-25 scale)">Avg inherent (1–25)</th>
                                <th width="15%" class="text-center align-middle" data-name="avg_current_score" title="Raw risk score (1-25 scale)">Avg current (1–25)</th>
                                <th width="15%" class="text-center align-middle" data-name="avg_residual_score" title="Raw risk score (1-25 scale)">Avg residual (1–25)</th>
                                <th width="10%" data-name="vendors_affected">Vendors Affected</th>
                                <th width="10%" data-name="mitigation_rate">Mitigation Rate</th>
                                <th width="5%" class="text-center" data-name="actions">Details</th>
                            </tr>
                        </thead>
                        <tbody>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>  -->
    </div>
</div>

<?php
    $vrmReportJsI18n = [
        'view' => vrm_lang('VrmView', 'View'),
        'viewRisk' => vrm_lang('VrmViewRisk', 'View risk'),
        'na' => vrm_lang('VrmNaShort', 'N/A'),
        'details' => vrm_lang('VrmDetailsButton', 'Details'),
        'openRiskDetailTitle' => vrm_lang('VrmOpenRiskDetailTitle', 'Open risk detail (new tab)'),
        'filterEmpty' => vrm_lang('VrmFilterEmpty', '—'),
    ];
?>
<script>
var VRM_REPORT_JS_I18N = <?= json_encode($vrmReportJsI18n, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?>;
var VRM_REPORT_CATEGORIES = <?= json_encode($vrm_report_category_options, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?>;
var VRM_REPORT_CATEGORY_BADGES = <?= json_encode($vrm_report_category_badge_by_value, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?>;
$(document).ready(function() {
    var topRisksTable, vendorSummaryTable, templateComparisonTable;

    var VRR_ENUM_IMPACT_LIKELIHOOD = '<option value="">—</option>'
        + '<option value="Very Low">Very Low</option>'
        + '<option value="Low">Low</option>'
        + '<option value="Medium">Medium</option>'
        + '<option value="High">High</option>'
        + '<option value="Very High">Very High</option>';

    function vrrEscapeHtml(s) {
        return $('<div/>').text(s == null ? '' : String(s)).html();
    }

    function vrrBuildCategoryOptionsHtml() {
        var h = '<option value="">' + vrrEscapeHtml(VRM_REPORT_JS_I18N.filterEmpty || '—') + '</option>';
        $.each(VRM_REPORT_CATEGORIES || [], function(_, cat) {
            h += '<option value="' + vrrEscapeHtml(cat.value) + '">' + vrrEscapeHtml(cat.label) + '</option>';
        });
        return h;
    }

    var VRR_CATEGORY_OPTIONS = vrrBuildCategoryOptionsHtml();

    function vrrCategoryBadgeHtml(data) {
        var label = data == null ? '' : String(data);
        var badge = (VRM_REPORT_CATEGORY_BADGES && VRM_REPORT_CATEGORY_BADGES[label]) || 'bg-secondary';
        return '<span class="badge ' + badge + '">' + vrrEscapeHtml(label) + '</span>';
    }

    /** Clone header filter row (orderCellsTop). dtGetter() returns DataTable API after init. */
    function vrrAttachHeadFilterRow($table, dtGetter) {
        var tid = $table.attr('id') || '';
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
            if (name === 'category') {
                $ctl = $('<select class="form-select form-select-sm"></select>').html(VRR_CATEGORY_OPTIONS);
            } else if (name === 'criticality') {
                $ctl = $('<select class="form-select form-select-sm"></select>').html(
                    '<option value="">—</option>'
                    + '<option value="Low">Low</option>'
                    + '<option value="Medium">Medium</option>'
                    + '<option value="High">High</option>'
                    + '<option value="Critical">Critical</option>'
                );
            } else if (name === 'assessment_status') {
                $ctl = $('<select class="form-select form-select-sm"></select>').html(
                    '<option value="">—</option>'
                    + '<option value="Draft">Draft</option>'
                    + '<option value="Submitted">Submitted</option>'
                    + '<option value="Approved">Approved</option>'
                    + '<option value="Rejected">Rejected</option>'
                    + '<option value="No Assessment">No Assessment</option>'
                );
            } else if (name === 'status' && tid === 'top-risks-table') {
                $ctl = $('<select class="form-select form-select-sm"></select>').html(
                    '<option value="">—</option>'
                    + '<option value="Open">Open</option>'
                    + '<option value="In Progress">In Progress</option>'
                    + '<option value="Mitigated">Mitigated</option>'
                    + '<option value="Accepted">Accepted</option>'
                );
            } else if (name === 'residual_impact' || name === 'residual_likelihood') {
                $ctl = $('<select class="form-select form-select-sm"></select>').html(VRR_ENUM_IMPACT_LIKELIHOOD);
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
    
    // Initialize DataTables
    initializeDataTables();
    
    // Load filter options
    loadFilterOptions();
    
    // Load initial data
    loadReportData();
    
    function initializeDataTables() {
        vrrAttachHeadFilterRow($('#top-risks-table'), function() { return topRisksTable; });
        topRisksTable = $('#top-risks-table').DataTable({
            processing: false,
            serverSide: false,
            orderCellsTop: true,
            scrollX: true,
            ajax: {
                url: '../vrm/api/reporting_api.php',
                type: 'POST',
                data: { action: 'top_risks' },
                dataSrc: vrmDtAjaxDataSrc
            },
            columns: [
                { data: 'rank' },
                {
                    data: 'risk_id',
                    className: 'text-nowrap',
                    render: function(d, type, row) {
                        var label = d != null && d !== '' ? String(d) : '';
                        var internalId = row && row.risk_item_id != null ? String(row.risk_item_id) : '';
                        if (type !== 'display' || !label) {
                            return label || internalId;
                        }
                        if (!internalId) {
                            return label;
                        }
                        return '<a href="vendor_risk_detail.php?id=' + encodeURIComponent(internalId) + '" target="_blank" rel="noopener noreferrer" title="' + String(VRM_REPORT_JS_I18N.openRiskDetailTitle || '').replace(/"/g, '&quot;') + '">' + label + '</a>';
                    }
                },
                { data: 'vendor_name' },
                { data: 'risk_title' },
                {
                    data: 'category',
                    render: function(data) {
                        return vrrCategoryBadgeHtml(data);
                    }
                },
                {
                    data: 'residual_impact',
                    className: 'text-center align-middle',
                    render: function(d, type) {
                        var info = VrmRiskUi.levelInfo(d);
                        if (type === 'sort') {
                            return info ? info.num : 0;
                        }
                        return VrmRiskUi.levelCell(d);
                    }
                },
                {
                    data: 'residual_likelihood',
                    className: 'text-center align-middle',
                    render: function(d, type) {
                        var info = VrmRiskUi.levelInfo(d);
                        if (type === 'sort') {
                            return info ? info.num : 0;
                        }
                        return VrmRiskUi.levelCell(d);
                    }
                },
                {
                    data: 'risk_score',
                    className: 'text-center align-middle',
                    render: function(d, type) {
                        if (type === 'sort') {
                            return parseFloat(d) || 0;
                        }
                        return VrmRiskUi.riskBadgeNorm10(d);
                    }
                },
                {
                    data: 'status',
                    render: function(data) {
                        var colors = {
                            'Open': 'warning',
                            'In Progress': 'info',
                            'Mitigated': 'success',
                            'Accepted': 'secondary'
                        };
                        return '<span class="badge bg-' + colors[data] + '">' + data + '</span>';
                    }
                },
                { data: 'owner' },
                {
                    data: null,
                    orderable: false,
                    searchable: false,
                    render: function(data, type, row) {
                        var rid = row && row.risk_item_id != null ? String(row.risk_item_id) : '';
                        if (!rid) {
                            return '';
                        }
                        return '<a href="vendor_risk_detail.php?id=' + encodeURIComponent(rid) + '" class="btn btn-sm" style="background-color:#51A351; border-color:#51A351; color:#fff;" target="_blank" rel="noopener noreferrer">' + VRM_REPORT_JS_I18N.viewRisk + '</a>';
                    }
                }
            ],
            responsive: false,
            pageLength: 10,
            order: [[7, 'desc']]
        });

        vrrAttachHeadFilterRow($('#vendor-summary-table'), function() { return vendorSummaryTable; });
        vendorSummaryTable = $('#vendor-summary-table').DataTable({
            processing: false,
            serverSide: false,
            orderCellsTop: true,
            scrollX: true,
            ajax: {
                url: '../vrm/api/reporting_api.php',
                type: 'POST',
                data: { action: 'vendor_summary' },
                dataSrc: vrmDtAjaxDataSrc
            },
            columns: [
                { data: 'vendor_name' },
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
                {
                    data: 'assessment_status',
                    render: function(data) {
                        var colors = {
                            'Draft': 'secondary',
                            'Submitted': 'info',
                            'Approved': 'success',
                            'Rejected': 'danger'
                        };
                        if (data === 'No Assessment') {
                            return '<span class="badge bg-light text-dark">' + data + '</span>';
                        }
                        return '<span class="badge bg-' + (colors[data] || 'secondary') + '">' + data + '</span>';
                    }
                },
                { data: 'total_risks' },
                { data: 'high_risks' },
                { data: 'medium_risks' },
                { data: 'low_risks' },
                { data: 'last_updated' },
                {
                    data: null,
                    orderable: false,
                    searchable: false,
                    render: function(data, type, row) {
                        var vid = row && row.vendor_id != null ? row.vendor_id : '';
                        return '<button class="btn btn-sm view-vendor-details" style="background-color:#51A351; border-color:#51A351; color:#fff;" data-id="' + vid + '">' + VRM_REPORT_JS_I18N.view + '</button>';
                    }
                }
            ],
            responsive: false,
            pageLength: 25
        });

        if ($('#template-comparison-table').length) {
            vrrAttachHeadFilterRow($('#template-comparison-table'), function() { return templateComparisonTable; });
            templateComparisonTable = $('#template-comparison-table').DataTable({
                processing: false,
                serverSide: false,
                orderCellsTop: true,
                scrollX: true,
                ajax: {
                    url: '../vrm/api/reporting_api.php',
                    type: 'POST',
                    data: { action: 'template_comparison' },
                    dataSrc: vrmDtAjaxDataSrc
                },
                columns: [
                    { data: 'template_title' },
                    {
                        data: 'category',
                        render: function(data) {
                            return vrrCategoryBadgeHtml(data);
                        }
                    },
                    {
                        data: 'avg_inherent_score',
                        className: 'text-center align-middle',
                        render: function(d, type) {
                            var n = parseFloat(d);
                            if (type === 'sort' || type === 'type') {
                                return isNaN(n) ? -Infinity : n;
                            }
                            if (d == null || d === '' || isNaN(n)) {
                                return '<span class="text-muted">' + VRM_REPORT_JS_I18N.na + '</span>';
                            }
                            return VrmRiskUi.riskBadgeNorm10(d);
                        }
                    },
                    {
                        data: 'avg_current_score',
                        className: 'text-center align-middle',
                        render: function(d, type) {
                            var n = parseFloat(d);
                            if (type === 'sort' || type === 'type') {
                                return isNaN(n) ? -Infinity : n;
                            }
                            if (d == null || d === '' || isNaN(n)) {
                                return '<span class="text-muted">' + VRM_REPORT_JS_I18N.na + '</span>';
                            }
                            return VrmRiskUi.riskBadgeNorm10(d);
                        }
                    },
                    {
                        data: 'avg_residual_score',
                        className: 'text-center align-middle',
                        render: function(d, type) {
                            var n = parseFloat(d);
                            if (type === 'sort' || type === 'type') {
                                return isNaN(n) ? -Infinity : n;
                            }
                            if (d == null || d === '' || isNaN(n)) {
                                return '<span class="text-muted">' + VRM_REPORT_JS_I18N.na + '</span>';
                            }
                            return VrmRiskUi.riskBadgeNorm10(d);
                        }
                    },
                    { data: 'vendors_affected' },
                    {
                        data: 'mitigation_rate',
                        render: function(data, type) {
                            var n = parseFloat(data);
                            if (type === 'sort' || type === 'type') {
                                return isNaN(n) ? -Infinity : n;
                            }
                            if (data == null || data === '' || isNaN(n)) {
                                return '<span class="badge bg-secondary">' + VRM_REPORT_JS_I18N.na + '</span>';
                            }
                            var color = n >= 80 ? 'success' : (n >= 50 ? 'warning' : 'danger');
                            return '<span class="badge bg-' + color + '">' + n.toFixed(0) + '%</span>';
                        }
                    },
                    {
                        data: null,
                        orderable: false,
                        searchable: false,
                        render: function(data, type, row) {
                            var tid = row && row.template_id != null ? row.template_id : '';
                            return '<button class="btn btn-sm btn-info view-template-details" data-template-id="' + tid + '">' + VRM_REPORT_JS_I18N.details + '</button>';
                        }
                    }
                ],
                responsive: false,
                pageLength: 25
            });
        }
    }

    function loadFilterOptions() {
        // Load vendors
        $.ajax({
            url: '../vrm/api/reporting_api.php',
            type: 'POST',
            data: { action: 'get_vendors' },
            success: function(response) {
                var data = JSON.parse(response);
                if (data.success) {
                    var options = '<option value="">All Vendors</option>';
                    $.each(data.vendors, function(index, vendor) {
                        options += '<option value="' + vendor.id + '">' + vendor.name + '</option>';
                    });
                    $('#filter_vendor').html(options);
                }
            }
        });

        // Load years
        $.ajax({
            url: '../vrm/api/reporting_api.php',
            type: 'POST',
            data: { action: 'get_years' },
            success: function(response) {
                var data = JSON.parse(response);
                if (data.success) {
                    var options = '<option value="">All Years</option>';
                    $.each(data.years, function(index, year) {
                        options += '<option value="' + year + '">' + year + '</option>';
                    });
                    $('#filter_year').html(options);
                }
            }
        });
    }

    function loadReportData() {
        // Load executive summary
        $.ajax({
            url: '../vrm/api/reporting_api.php',
            type: 'POST',
            data: { action: 'executive_summary' },
            success: function(response) {
                var data = JSON.parse(response);
                if (data.success) {
                    $('#total-vendors').text(data.summary.total_vendors);
                    $('#approved-assessments').text(data.summary.approved_assessments);
                    $('#high-risk-vendors').text(data.summary.high_risk_vendors);
                    $('#open-risks').text(data.summary.open_risks);
                }
            }
        });
    }

    // Event handlers
    $('#apply-filters').click(function() {
        var filters = $('#report-filters').serialize();
        refreshTables(filters);
    });

    $('#reset-filters').click(function() {
        $('#report-filters')[0].reset();
        refreshTables('');
    });

    $('#export-report').click(function() {
        var filters = $('#report-filters').serialize();
        window.open('../vrm/api/reporting_api.php?action=export&' + filters, '_blank');
    });

    function refreshTables(filters) {
        // Refresh all tables with filters
        topRisksTable.ajax.url('../vrm/api/reporting_api.php?action=top_risks&' + filters).load();
        vendorSummaryTable.ajax.url('../vrm/api/reporting_api.php?action=vendor_summary&' + filters).load();
        if (typeof templateComparisonTable !== 'undefined' && templateComparisonTable) {
            templateComparisonTable.ajax.url('../vrm/api/reporting_api.php?action=template_comparison&' + filters).load();
        }
        
        // Refresh executive summary
        $.ajax({
            url: '../vrm/api/reporting_api.php',
            type: 'POST',
            data: 'action=executive_summary&' + filters,
            success: function(response) {
                var data = JSON.parse(response);
                if (data.success) {
                    $('#total-vendors').text(data.summary.total_vendors);
                    $('#approved-assessments').text(data.summary.approved_assessments);
                    $('#high-risk-vendors').text(data.summary.high_risk_vendors);
                    $('#open-risks').text(data.summary.open_risks);
                }
            }
        });
    }
});
</script>

<?php
    // Render the footer
    render_footer();
?>
