<?php

require_once(realpath(__DIR__ . '/../includes/renderutils.php'));
require_once(realpath(__DIR__ . '/includes/vrm_lang.php'));
require_once(realpath(__DIR__ . '/includes/vrm_rbac.php'));
require_once(realpath(__DIR__ . '/includes/vrm_api_security.php'));
require_once(realpath(__DIR__ . '/includes/vrm_ui_access.php'));

vrm_ensure_session_for_vrm();
vrm_page_require_capability(VRM_CAP_THIRDPARTY_AUDIT_VIEW, 'vendors.php');

render_header_and_sidebar(
    ['datatables', 'CUSTOM:common.js', 'CUSTOM:vrm_helpers.js'],
    [],
    '',
    'VendorRiskManagement',
    'VRMAuditLog'
);
?>
<div class="row vrm_audit_log">
    <div class="col-12">
        <h3><?= vrm_lang_esc('VrmAuditLogTitle', 'VRM Audit Log') ?></h3>
        <p class="text-muted"><?= vrm_lang_esc('VrmAuditLogSubtitle', 'ISO 27001 aligned change history for vendor risk assessments') ?></p>

        <div class="card mb-3">
            <div class="card-body">
                <form id="audit-filters" class="row g-2">
                    <div class="col-md-2">
                        <label class="form-label"><?= vrm_lang_esc('VrmAuditEntityType', 'Entity type') ?></label>
                        <select class="form-select" name="entity_type" id="filter_entity_type">
                            <option value="">All</option>
                            <option value="vrm_assessment">vrm_assessment</option>
                            <option value="vendor_risk_item">vendor_risk_item</option>
                            <option value="vrm_approval">vrm_approval</option>
                            <option value="vendor">vendor</option>
                        </select>
                    </div>
                    <div class="col-md-2">
                        <label class="form-label"><?= vrm_lang_esc('VrmFilterVendor', 'Vendor') ?></label>
                        <select class="form-select" name="vendor_id" id="filter_vendor_id">
                            <option value="">All vendors</option>
                        </select>
                    </div>
                    <div class="col-md-2">
                        <label class="form-label"><?= vrm_lang_esc('VrmAssessmentId', 'Assessment ID') ?></label>
                        <input type="number" class="form-control" name="assessment_id" id="filter_assessment_id" min="0" placeholder="Optional">
                    </div>
                    <div class="col-md-2">
                        <label class="form-label"><?= vrm_lang_esc('VrmAuditUserId', 'User ID') ?></label>
                        <input type="number" class="form-control" name="user_id" id="filter_user_id" min="0">
                    </div>
                    <div class="col-md-2">
                        <label class="form-label"><?= vrm_lang_esc('VrmAuditAction', 'Action') ?></label>
                        <input type="text" class="form-control" name="action_type" id="filter_action_type" list="vrm_audit_action_types" placeholder="VRM_TEAM_LEADER_ASSIGNED">
                        <datalist id="vrm_audit_action_types">
                            <option value="VRM_TEAM_LEADER_ASSIGNED"></option>
                            <option value="VRM_REVIEWER_ASSIGNED"></option>
                            <option value="VRM_TEAM_LEADER_REASSIGNED"></option>
                            <option value="VRM_REVIEWER_REASSIGNED"></option>
                            <option value="VRM_ASSIGNMENT_REASSIGN_DENIED"></option>
                            <option value="VRM_REVIEW_STARTED"></option>
                            <option value="VRM_REVIEW_COMPLETED"></option>
                            <option value="VRM_REVIEW_RETURNED"></option>
                            <option value="VRM_SENT_FOR_APPROVAL"></option>
                            <option value="VRM_ASSESSMENT_VERSION_CREATED"></option>
                            <option value="VRM_VERSION_INTEGRITY_FAILURE"></option>
                            <option value="VRM_RISK_ITEM_CHANGED"></option>
                            <option value="VRM_ASSESSMENT_REOPENED"></option>
                            <option value="vrm_assessment_create"></option>
                            <option value="vrm_assessment_submit"></option>
                            <option value="vrm_assessment_edit"></option>
                        </datalist>
                    </div>
                    <div class="col-md-2">
                        <label class="form-label"><?= vrm_lang_esc('VrmAuditDateFrom', 'From') ?></label>
                        <input type="date" class="form-control" name="date_from" id="filter_date_from">
                    </div>
                    <div class="col-md-2">
                        <label class="form-label"><?= vrm_lang_esc('VrmAuditDateTo', 'To') ?></label>
                        <input type="date" class="form-control" name="date_to" id="filter_date_to">
                    </div>
                    <div class="col-md-2 d-flex align-items-end">
                        <button type="button" class="btn btn-primary w-100" id="audit-filter-btn"><?= vrm_lang_esc('VrmApplyFilters', 'Apply') ?></button>
                    </div>
                </form>
            </div>
        </div>

        <div class="d-flex justify-content-between align-items-center mb-2">
            <span id="audit-pagination-info" class="text-muted small"></span>
            <div class="btn-group btn-group-sm">
                <button type="button" class="btn btn-outline-secondary" id="audit-prev" disabled>Previous</button>
                <button type="button" class="btn btn-outline-secondary" id="audit-next" disabled>Next</button>
            </div>
        </div>

        <div class="table-responsive">
            <table class="table table-sm table-striped" id="audit-log-table">
                <thead>
                    <tr>
                        <th>When</th>
                        <th>User</th>
                        <th>Action</th>
                        <th>Entity</th>
                        <th>ID</th>
                        <th>Changes</th>
                        <th>IP</th>
                    </tr>
                </thead>
                <tbody></tbody>
            </table>
        </div>
    </div>
</div>

<script>
(function() {
    var page = 1;
    var perPage = 50;
    var totalPages = 1;

    function loadVendors() {
        fetch('api/audit_api.php?action=list_vendors', { credentials: 'same-origin' })
            .then(function(r) { return r.json(); })
            .then(function(res) {
                if (!res.success || !res.data) return;
                var sel = document.getElementById('filter_vendor_id');
                res.data.forEach(function(v) {
                    var opt = document.createElement('option');
                    opt.value = v.id;
                    opt.textContent = v.name;
                    sel.appendChild(opt);
                });
            });
    }

    function loadAudit() {
        var params = new URLSearchParams();
        params.set('action', 'list');
        params.set('page', String(page));
        params.set('per_page', String(perPage));
        ['entity_type','vendor_id','assessment_id','user_id','action_type','date_from','date_to'].forEach(function(k) {
            var el = document.getElementById('filter_' + k);
            if (el && el.value) params.set(k, el.value);
        });
        fetch('api/audit_api.php?' + params.toString(), { credentials: 'same-origin' })
            .then(function(r) { return r.json(); })
            .then(function(res) {
                var tbody = document.querySelector('#audit-log-table tbody');
                tbody.innerHTML = '';
                if (!res.success) return;
                var pag = res.pagination || {};
                totalPages = pag.total_pages || 1;
                document.getElementById('audit-pagination-info').textContent =
                    'Page ' + (pag.page || page) + ' of ' + totalPages + ' (' + (pag.total || 0) + ' entries)';
                document.getElementById('audit-prev').disabled = page <= 1;
                document.getElementById('audit-next').disabled = page >= totalPages;
                (res.data || []).forEach(function(row) {
                    var tr = document.createElement('tr');
                    var changes = '';
                    try {
                        var o = row.old_value ? JSON.parse(row.old_value) : null;
                        var n = row.new_value ? JSON.parse(row.new_value) : null;
                        changes = '<small><pre class="mb-0" style="max-width:320px;white-space:pre-wrap;font-size:11px;">' +
                            (o ? 'Old: ' + JSON.stringify(o, null, 1) + '\n' : '') +
                            (n ? 'New: ' + JSON.stringify(n, null, 1) : '') +
                            '</pre></small>';
                    } catch (e) {
                        changes = (row.new_value || row.old_value || '');
                    }
                    tr.innerHTML = '<td>' + (row.created_at || '') + '</td>' +
                        '<td>' + (row.user_name || row.user_id) + '</td>' +
                        '<td>' + (row.action_type || '') + '</td>' +
                        '<td>' + (row.entity_type || '') + '</td>' +
                        '<td>' + (row.entity_id || '') + '</td>' +
                        '<td>' + changes + '</td>' +
                        '<td>' + (row.ip_address || '') + '</td>';
                    tbody.appendChild(tr);
                });
            });
    }

    document.getElementById('audit-filter-btn').addEventListener('click', function() { page = 1; loadAudit(); });
    document.getElementById('audit-prev').addEventListener('click', function() { if (page > 1) { page--; loadAudit(); } });
    document.getElementById('audit-next').addEventListener('click', function() { if (page < totalPages) { page++; loadAudit(); } });
    loadVendors();
    loadAudit();
})();
</script>
<?php render_footer(); ?>
