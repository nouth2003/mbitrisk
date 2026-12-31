<?php
/**
 * GOV-CM-07 / GOV-DEC-03: Enterprise Controls Panel embedded in /governance/index.php
 * Strictly governed by Unified RBAC cm.* + role_scopes via /control-management/api/index.php.
 */
$cm_csrf_token = function_exists('generate_csrf_token') ? (string) generate_csrf_token() : (string) ($_SESSION['csrf_token'] ?? '');
$cm_can_manage = function_exists('rbac_can') && rbac_can($gov_uid, 'cm.catalog.manage');
$cm_can_approve = function_exists('rbac_can') && rbac_can($gov_uid, 'cm.catalog.approve');
?>
<div class="card-body border">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
        <div>
            <h5 class="mb-0">Enterprise Control Catalog (Control Management)</h5>
            <small class="text-muted">Single Source of Truth: <code>ce_control_library</code> + <code>cm_*</code> (Measures, Option C Teams, Evidence, OCE &amp; Critical Gate, Risk–Control Mapping)</small>
        </div>
        <div class="d-flex flex-wrap gap-2">
            <?php if ($cm_can_manage): ?>
                <button type="button" class="btn btn-primary btn-sm" data-bs-toggle="modal" data-bs-target="#gov-cm-create-modal">
                    <i class="fa fa-plus"></i> New Enterprise Control (Draft)
                </button>
            <?php endif; ?>
            <a href="../control-management/index.php" class="btn btn-outline-primary btn-sm"><i class="fa fa-external-link-alt"></i> Open Control Management Workspace</a>
        </div>
    </div>

    <div class="row g-2 mb-3">
        <div class="col-md-3">
            <input type="search" id="gov-cm-search" class="form-control form-control-sm" placeholder="Search Control ID, Title, Domain...">
        </div>
        <div class="col-md-3">
            <select id="gov-cm-family-filter" class="form-select form-select-sm">
                <option value="">All Control Families</option>
                <option value="unassigned">Unassigned (No Family)</option>
            </select>
        </div>
        <div class="col-md-2">
            <select id="gov-cm-ownership-filter" class="form-select form-select-sm">
                <option value="">All Ownership</option>
                <option value="OWNERSHIP_ACTIVE">Ownership Active</option>
                <option value="OWNERSHIP_PENDING">Ownership Pending</option>
            </select>
        </div>
        <div class="col-md-2">
            <select id="gov-cm-approval-filter" class="form-select form-select-sm">
                <option value="">All Approvals</option>
                <option value="approved">Approved</option>
                <option value="draft">Draft (Pending Checker)</option>
                <option value="deprecated">Deprecated</option>
            </select>
        </div>
        <div class="col-md-2">
            <button type="button" id="gov-cm-refresh-btn" class="btn btn-secondary btn-sm w-100"><i class="fa fa-sync"></i> Refresh</button>
        </div>
    </div>

    <div class="table-responsive">
        <table id="gov-cm-enterprise-table" class="table table-striped table-bordered table-sm align-middle" style="width:100%">
            <thead class="table-light">
                <tr>
                    <th>Control ID</th>
                    <th>Security Control Title</th>
                    <th>Team Ownership</th>
                    <th>Control Family (L1)</th>
                    <th>Framework / Domain</th>
                    <th class="text-center">Version &amp; Approval</th>
                    <th class="text-center">Measures</th>
                    <th class="text-center">Impls</th>
                    <th class="text-center">Risks</th>
                    <th class="text-center">OCE (L / I) &amp; Gate</th>
                    <th class="text-nowrap">Actions</th>
                </tr>
            </thead>
            <tbody id="gov-cm-enterprise-tbody">
                <tr><td colspan="11" class="text-center text-muted py-3">Loading Enterprise Controls...</td></tr>
            </tbody>
        </table>
    </div>
</div>

<!-- Detail Modal -->
<div class="modal fade" id="gov-cm-detail-modal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-scrollable modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="gov-cm-detail-title">Enterprise Control Detail</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body" id="gov-cm-detail-body">
                <div class="text-center text-muted py-4">Loading...</div>
            </div>
            <div class="modal-footer" id="gov-cm-detail-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>

<?php if ($cm_can_manage): ?>
<!-- Create Enterprise Control Modal -->
<div class="modal fade" id="gov-cm-create-modal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title">New Enterprise Control (Draft — Maker-Checker)</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <form id="gov-cm-create-form">
                <div class="modal-body">
                    <div class="row g-2">
                        <div class="col-md-4">
                            <label class="form-label">Control ID <small class="text-muted">(auto SC-XXXXXX)</small></label>
                            <input type="text" name="control_id" class="form-control" placeholder="Leave blank for SC-XXXXXX">
                        </div>
                        <div class="col-md-8">
                            <label class="form-label">Title <span class="text-danger">*</span></label>
                            <input type="text" name="title" class="form-control" required>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">Primary Team Owner <span class="text-danger">*</span></label>
                            <select name="primary_team_id" id="gov-cm-create-primary-team" class="form-select" required>
                                <option value="">-- Select Primary Team --</option>
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">Supporting Team Owners <small class="text-muted">(optional)</small></label>
                            <select name="supporting_team_ids[]" id="gov-cm-create-supporting-teams" class="form-select" multiple size="3"></select>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">Framework</label>
                            <input type="text" name="framework" class="form-control" value="ISO/IEC 27001:2022">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">Domain</label>
                            <input type="text" name="domain" class="form-control" value="KS tổ chức/vận hành">
                        </div>
                        <div class="col-12">
                            <label class="form-label">Control Objective</label>
                            <textarea name="control_objective" class="form-control" rows="2"></textarea>
                        </div>
                        <div class="col-12">
                            <label class="form-label">Description</label>
                            <textarea name="description" class="form-control" rows="3"></textarea>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary">Create Draft</button>
                </div>
            </form>
        </div>
    </div>
</div>
<?php endif; ?>

<script>
(function () {
    var CM_CSRF = <?= json_encode($cm_csrf_token) ?>;
    var API_URL = '../control-management/api/index.php';

    function esc(s) {
        return String(s == null ? '' : s)
            .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
    }

    var familiesPopulated = false;
    var teamsPopulated = false;
    function populateFamilyFilter(families) {
        if (familiesPopulated || !Array.isArray(families)) return;
        var sel = document.getElementById('gov-cm-family-filter');
        if (!sel) return;
        families.forEach(function (f) {
            var opt = document.createElement('option');
            opt.value = f.id;
            opt.textContent = f.family_code + ' — ' + f.family_name;
            sel.appendChild(opt);
        });
        familiesPopulated = true;
    }

    function populateTeamSelects(teams) {
        if (teamsPopulated || !Array.isArray(teams)) return;
        var pSel = document.getElementById('gov-cm-create-primary-team');
        var sSel = document.getElementById('gov-cm-create-supporting-teams');
        teams.forEach(function (t) {
            if (pSel) {
                var o1 = document.createElement('option');
                o1.value = t.id;
                o1.textContent = t.name;
                pSel.appendChild(o1);
            }
            if (sSel) {
                var o2 = document.createElement('option');
                o2.value = t.id;
                o2.textContent = t.name;
                sSel.appendChild(o2);
            }
        });
        teamsPopulated = true;
    }

    function loadEnterpriseControls() {
        var q = document.getElementById('gov-cm-search') ? document.getElementById('gov-cm-search').value : '';
        var st = document.getElementById('gov-cm-approval-filter') ? document.getElementById('gov-cm-approval-filter').value : '';
        var fid = document.getElementById('gov-cm-family-filter') ? document.getElementById('gov-cm-family-filter').value : '';
        var owf = document.getElementById('gov-cm-ownership-filter') ? document.getElementById('gov-cm-ownership-filter').value : '';
        var url = API_URL + '?resource=catalog_summary&entity_type=ENTERPRISE_CONTROL&q=' + encodeURIComponent(q) + '&approval_status=' + encodeURIComponent(st) + '&family_id=' + encodeURIComponent(fid) + '&ownership_status=' + encodeURIComponent(owf);
        var tbody = document.getElementById('gov-cm-enterprise-tbody');
        if (!tbody) return;
        tbody.innerHTML = '<tr><td colspan="11" class="text-center text-muted py-3">Loading...</td></tr>';

        fetch(url, { credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (res) {
                if (!res || !res.ok) {
                    tbody.innerHTML = '<tr><td colspan="11" class="text-danger text-center">' + esc((res && res.error) || 'Failed to load Enterprise Controls') + '</td></tr>';
                    return;
                }
                populateFamilyFilter(res.available_families || []);
                populateTeamSelects(res.available_teams || []);
                var rows = res.data || [];
                var cntEl = document.getElementById('gov_enterprise_controls_count');
                if (cntEl) cntEl.textContent = rows.length;
                if (!rows.length) {
                    tbody.innerHTML = '<tr><td colspan="11" class="text-center text-muted py-3">No Enterprise Controls match the current filter.</td></tr>';
                    return;
                }
                var html = rows.map(function (c) {
                    var appBadge = c.approval_status === 'approved'
                        ? '<span class="badge bg-success">approved</span>'
                        : (c.approval_status === 'deprecated'
                            ? '<span class="badge bg-secondary">deprecated</span>'
                            : '<span class="badge bg-warning text-dark">' + esc(c.approval_status) + '</span>');
                    var ownerHtml = (c.ownership_status === 'OWNERSHIP_ACTIVE' && c.primary_team)
                        ? '<span class="badge bg-success me-1">PRIMARY</span><strong>' + esc(c.primary_team.team_name) + '</strong>'
                          + ((Array.isArray(c.supporting_teams) && c.supporting_teams.length)
                              ? '<div><small class="text-muted">+' + c.supporting_teams.length + ' supporting</small></div>' : '')
                        : '<span class="badge bg-warning text-dark">OWNERSHIP_PENDING</span>';
                    var famBadges = (Array.isArray(c.families) && c.families.length)
                        ? c.families.map(function (f) { return '<span class="badge bg-primary me-1 mb-1" title="' + esc(f.family_name) + '">' + esc(f.family_code) + '</span>'; }).join('')
                        : '<span class="badge bg-light text-muted border">Unassigned</span>';
                    var oceHtml = (c.latest_oce_l !== null && c.latest_oce_i !== null)
                        ? '<strong>' + esc(c.latest_oce_l) + ' / ' + esc(c.latest_oce_i) + '</strong>' + (Number(c.gate_triggered) ? ' <span class="badge bg-danger">GATE</span>' : '')
                        : '<span class="text-muted">Not assessed</span>';
                    var approveBtn = '';
                    if (c.approval_status === 'draft' && res.can_approve && Number(c.created_by) !== Number(res.current_uid)) {
                        approveBtn = ' <button type="button" class="btn btn-xs btn-success gov-cm-approve-btn" data-id="' + c.id + '" data-rv="' + c.row_version + '">Approve</button>';
                    } else if (c.approval_status === 'deprecated' && res.can_approve) {
                        approveBtn = ' <button type="button" class="btn btn-xs btn-outline-success gov-cm-reactivate-btn" data-id="' + c.id + '" data-rv="' + c.row_version + '">Reactivate</button>';
                    }
                    return '<tr>'
                        + '<td><strong>' + esc(c.control_id) + '</strong></td>'
                        + '<td>' + esc(c.title) + '</td>'
                        + '<td>' + ownerHtml + '</td>'
                        + '<td>' + famBadges + '</td>'
                        + '<td><div>' + esc(c.framework) + '</div><small class="text-muted">' + esc(c.domain) + '</small></td>'
                        + '<td class="text-center">v' + esc(c.version || 1) + ' ' + appBadge + '</td>'
                        + '<td class="text-center">' + esc(c.measure_cnt) + '</td>'
                        + '<td class="text-center">' + esc(c.impl_cnt) + '</td>'
                        + '<td class="text-center">' + esc(c.risk_cnt) + '</td>'
                        + '<td class="text-center">' + oceHtml + '</td>'
                        + '<td class="text-nowrap">'
                        + '<button type="button" class="btn btn-xs btn-info gov-cm-detail-btn" data-id="' + c.id + '">Details</button>'
                        + approveBtn
                        + ' <a class="btn btn-xs btn-outline-secondary" href="../control-management/implementations.php?library_control_id=' + c.id + '" title="Implementations &amp; Teams">Impls</a>'
                        + ' <a class="btn btn-xs btn-outline-secondary" href="../control-management/risk_mappings.php?library_control_id=' + c.id + '" title="Risk-Control Mappings">Risks</a>'
                        + '</td></tr>';
                }).join('');
                tbody.innerHTML = html;
            })
            .catch(function () {
                tbody.innerHTML = '<tr><td colspan="10" class="text-danger text-center">Network error loading Enterprise Controls.</td></tr>';
            });
    }

    function openControlDetail(id) {
        var modalEl = document.getElementById('gov-cm-detail-modal');
        var bodyEl = document.getElementById('gov-cm-detail-body');
        var titleEl = document.getElementById('gov-cm-detail-title');
        var footerEl = document.getElementById('gov-cm-detail-footer');
        if (!modalEl || !bodyEl) return;
        bodyEl.innerHTML = '<div class="text-center text-muted py-4">Loading control details...</div>';
        bootstrap.Modal.getOrCreateInstance(modalEl).show();

        fetch(API_URL + '?resource=control_detail&id=' + encodeURIComponent(id), { credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (res) {
                if (!res || !res.ok) {
                    bodyEl.innerHTML = '<div class="alert alert-danger">' + esc((res && res.error) || 'Failed to load detail') + '</div>';
                    return;
                }
                var c = res.control;
                titleEl.textContent = c.control_id + ' — ' + c.title + ' (v' + (c.version || 1) + ')';
                var mRows = (res.measures || []).map(function (m) {
                    return '<tr><td>' + esc(m.measure_code) + '</td><td>' + esc(m.measure_name) + '</td><td>' + esc(m.criticality) + '</td><td>' + esc(m.weight_l) + ' / ' + esc(m.weight_i) + '</td></tr>';
                }).join('') || '<tr><td colspan="4" class="text-muted text-center">No measures mapped yet.</td></tr>';
                var iRows = (res.implementations || []).map(function (i) {
                    var oce = (i.final_oce_l !== null) ? (esc(i.final_oce_l) + ' / ' + esc(i.final_oce_i)) : 'Not assessed';
                    return '<tr><td>#' + i.id + '</td><td>' + esc(i.scope_type) + ' #' + esc(i.scope_id) + '</td><td>' + esc(i.primary_team_name || ('Team #' + i.primary_team_id)) + '</td><td>' + (i.framework_control_id ? '#' + i.framework_control_id : 'None') + '</td><td>' + oce + '</td></tr>';
                }).join('') || '<tr><td colspan="5" class="text-muted text-center">No implementations in your scope.</td></tr>';
                var rRows = (res.risks || []).map(function (r) {
                    return '<tr><td>#' + r.risk_id + ' ' + esc(r.risk_code || '') + '</td><td>' + esc(r.subject) + '</td><td>' + esc(r.stage) + '</td><td>' + esc(r.coverage_l) + ' / ' + esc(r.coverage_i) + '</td></tr>';
                }).join('') || '<tr><td colspan="4" class="text-muted text-center">No linked risks in your scope.</td></tr>';

                var famHtml = (res.families || []).length
                    ? (res.families || []).map(function (f) { return '<span class="badge bg-primary me-1">' + esc(f.family_code) + ' — ' + esc(f.family_name) + '</span>'; }).join('')
                    : '<span class="badge bg-light text-muted border">Unassigned</span>';
                var llRows = (res.legacy_lineage || []).map(function (l) {
                    return '<tr><td><strong>#' + esc(l.framework_control_id) + '</strong></td><td>' + esc(l.short_name) + '</td><td><span class="badge bg-info text-dark">' + esc(l.mapping_type) + '</span> <span class="badge bg-success">' + esc(l.mapping_status) + '</span></td><td><small>' + esc(l.maker_name || '—') + ' / ' + esc(l.checker_name || '—') + '</small></td></tr>';
                }).join('') || '<tr><td colspan="4" class="text-muted text-center">No Legacy Control lineage mapped.</td></tr>';

                var ow = res.ownership || { ownership_status: 'OWNERSHIP_PENDING', primary_team: null, supporting_teams: [] };
                var owBadge = ow.ownership_status === 'OWNERSHIP_ACTIVE' && ow.primary_team
                    ? '<span class="badge bg-success me-1">PRIMARY</span> <strong>' + esc(ow.primary_team.team_name) + '</strong>'
                    : '<span class="badge bg-warning text-dark">OWNERSHIP_PENDING</span>';
                var supHtml = (ow.supporting_teams || []).length
                    ? ow.supporting_teams.map(function (s) {
                        var endBtn = res.can_manage ? ' <button type="button" class="btn btn-link btn-sm text-danger p-0 ms-1 gov-cm-end-sup-btn" data-cid="' + c.id + '" data-tid="' + s.team_id + '">&times;</button>' : '';
                        return '<span class="badge bg-secondary me-1">' + esc(s.team_name) + endBtn + '</span>';
                    }).join('')
                    : '<span class="text-muted">None</span>';
                var histRows = (res.ownership_history || []).map(function (h) {
                    return '<tr><td>' + esc(h.team_name || ('Team #' + h.team_id)) + '</td><td>' + esc(h.ownership_type) + '</td><td>' + esc(h.status) + '</td><td>' + esc(h.effective_from) + ' → ' + esc(h.effective_to || 'Active') + '</td><td><small>' + esc(h.assignment_reason || '—') + '</small></td></tr>';
                }).join('') || '<tr><td colspan="5" class="text-muted text-center">No ownership history yet.</td></tr>';
                var teamOpts = (res.available_teams || []).map(function (t) {
                    return '<option value="' + t.id + '">' + esc(t.name) + '</option>';
                }).join('');
                var owManageHtml = res.can_manage
                    ? '<div class="row g-2 mb-3 p-2 bg-light border rounded">'
                      + '<div class="col-md-6"><div class="input-group input-group-sm">'
                      + '<select id="gov-cm-reassign-primary-sel" class="form-select">' + teamOpts + '</select>'
                      + '<input type="text" id="gov-cm-reassign-primary-reason" class="form-control" placeholder="Reason (required)">'
                      + '<button type="button" class="btn btn-primary gov-cm-reassign-primary-btn" data-cid="' + c.id + '" data-active="' + (ow.primary_team ? '1' : '0') + '">' + (ow.primary_team ? 'Reassign Primary' : 'Assign Primary') + '</button>'
                      + '</div></div>'
                      + '<div class="col-md-6"><div class="input-group input-group-sm">'
                      + '<select id="gov-cm-add-sup-sel" class="form-select">' + teamOpts + '</select>'
                      + '<button type="button" class="btn btn-outline-secondary gov-cm-add-sup-btn" data-cid="' + c.id + '">+ Add Supporting</button>'
                      + '</div></div></div>'
                    : '';

                bodyEl.innerHTML = ''
                    + '<div class="mb-2"><strong>Control Code (Immutable):</strong> <code>' + esc(c.control_id) + '</code> | <strong>Control Family (L1):</strong> ' + famHtml + '</div>'
                    + '<div class="mb-2"><strong>Team Ownership (DEC-02A):</strong> ' + owBadge + ' | <strong>Supporting:</strong> ' + supHtml + '</div>'
                    + owManageHtml
                    + '<div class="mb-3"><strong>Framework:</strong> ' + esc(c.framework) + ' | <strong>Domain:</strong> ' + esc(c.domain) + ' | <strong>Status:</strong> ' + esc(c.approval_status) + '</div>'
                    + '<div class="mb-3"><strong>Objective:</strong> ' + esc(c.control_objective || '—') + '</div>'
                    + '<div class="mb-3"><strong>Description:</strong> ' + esc(c.description || '—') + '</div>'
                    + '<h6>Ownership Assignment History (' + (res.ownership_history || []).length + ')</h6>'
                    + '<table class="table table-sm table-bordered mb-3"><thead><tr><th>Team</th><th>Type</th><th>Status</th><th>Effective Window</th><th>Reason</th></tr></thead><tbody>' + histRows + '</tbody></table>'
                    + '<h6>Mapped Control Measures — L3 (' + (res.measures || []).length + ')</h6>'
                    + '<table class="table table-sm table-bordered mb-3"><thead><tr><th>Code</th><th>Name</th><th>Criticality</th><th>Weight (L / I)</th></tr></thead><tbody>' + mRows + '</tbody></table>'
                    + '<h6>Legacy Source Lineage (' + (res.legacy_lineage || []).length + ')</h6>'
                    + '<table class="table table-sm table-bordered mb-3"><thead><tr><th>Legacy ID</th><th>Legacy Control Name</th><th>Mapping</th><th>Maker / Checker</th></tr></thead><tbody>' + llRows + '</tbody></table>'
                    + '<h6>Scoped Implementations &amp; Option C Teams (' + (res.implementations || []).length + ')</h6>'
                    + '<table class="table table-sm table-bordered mb-3"><thead><tr><th>ID</th><th>Scope</th><th>Primary Team</th><th>FW Bridge</th><th>Latest OCE</th></tr></thead><tbody>' + iRows + '</tbody></table>'
                    + '<h6>Scoped Risk–Control Mappings (' + (res.risks || []).length + ')</h6>'
                    + '<table class="table table-sm table-bordered"><thead><tr><th>Risk</th><th>Subject</th><th>Stage</th><th>Coverage (L / I)</th></tr></thead><tbody>' + rRows + '</tbody></table>';

                footerEl.innerHTML = ''
                    + '<a class="btn btn-sm btn-primary" href="../control-management/index.php?q=' + encodeURIComponent(c.control_id) + '">Manage Measures</a>'
                    + '<a class="btn btn-sm btn-primary" href="../control-management/implementations.php?library_control_id=' + c.id + '">Implementations &amp; Teams</a>'
                    + '<a class="btn btn-sm btn-primary" href="../control-management/assessments.php?library_control_id=' + c.id + '">OCE &amp; Evidence</a>'
                    + '<a class="btn btn-sm btn-primary" href="../control-management/risk_mappings.php?library_control_id=' + c.id + '">Risk Mappings</a>'
                    + '<a class="btn btn-sm btn-info text-white" href="../control-management/audit.php?object_type=CONTROL_CATALOG&amp;object_id=' + c.id + '">Audit Log</a>'
                    + '<button type="button" class="btn btn-sm btn-secondary" data-bs-dismiss="modal">Close</button>';
            });
    }

    document.addEventListener('click', function (e) {
        var detailBtn = e.target.closest('.gov-cm-detail-btn');
        if (detailBtn) {
            openControlDetail(detailBtn.getAttribute('data-id'));
            return;
        }
        var reactivateBtn = e.target.closest('.gov-cm-reactivate-btn');
        if (reactivateBtn) {
            var rcid = reactivateBtn.getAttribute('data-id');
            var rrv = reactivateBtn.getAttribute('data-rv');
            var rReason = prompt('Reason for reactivating this Enterprise Control:');
            if (rReason === null) return;
            var rfd = new FormData();
            rfd.append('csrf_token', CM_CSRF);
            rfd.append('action', 'reactivate_control');
            rfd.append('id', rcid);
            rfd.append('row_version', rrv);
            rfd.append('reason', rReason.trim());
            fetch(API_URL, { method: 'POST', body: rfd, credentials: 'same-origin' })
                .then(function (r) { return r.json(); })
                .then(function (res) {
                    if (res && res.ok) { loadEnterpriseControls(); }
                    else { alert((res && res.error) || 'Reactivation failed'); }
                });
            return;
        }
        var reassignBtn = e.target.closest('.gov-cm-reassign-primary-btn');
        if (reassignBtn) {
            var cid = reassignBtn.getAttribute('data-cid');
            var hasActive = reassignBtn.getAttribute('data-active') === '1';
            var tid = document.getElementById('gov-cm-reassign-primary-sel').value;
            var reason = document.getElementById('gov-cm-reassign-primary-reason').value.trim();
            if (!reason) { alert('Reason is required.'); return; }
            var fd = new FormData();
            fd.append('csrf_token', CM_CSRF);
            fd.append('action', hasActive ? 'reassign_control_primary' : 'assign_control_owners');
            fd.append('control_id', cid);
            fd.append(hasActive ? 'new_primary_team_id' : 'primary_team_id', tid);
            fd.append('reason', reason);
            fetch(API_URL, { method: 'POST', body: fd, credentials: 'same-origin' })
                .then(function (r) { return r.json(); })
                .then(function (res) {
                    if (res && res.ok) { openControlDetail(cid); loadEnterpriseControls(); }
                    else { alert((res && res.error) || 'Ownership update failed'); }
                });
            return;
        }
        var addSupBtn = e.target.closest('.gov-cm-add-sup-btn');
        if (addSupBtn) {
            var cid2 = addSupBtn.getAttribute('data-cid');
            var tid2 = document.getElementById('gov-cm-add-sup-sel').value;
            var fd2 = new FormData();
            fd2.append('csrf_token', CM_CSRF);
            fd2.append('action', 'add_control_supporting_team');
            fd2.append('control_id', cid2);
            fd2.append('team_id', tid2);
            fetch(API_URL, { method: 'POST', body: fd2, credentials: 'same-origin' })
                .then(function (r) { return r.json(); })
                .then(function (res) {
                    if (res && res.ok) { openControlDetail(cid2); loadEnterpriseControls(); }
                    else { alert((res && res.error) || 'Add supporting team failed'); }
                });
            return;
        }
        var endSupBtn = e.target.closest('.gov-cm-end-sup-btn');
        if (endSupBtn) {
            var cid3 = endSupBtn.getAttribute('data-cid');
            var tid3 = endSupBtn.getAttribute('data-tid');
            var r3 = prompt('Reason for ending Supporting Team assignment:');
            if (!r3 || !r3.trim()) return;
            var fd3 = new FormData();
            fd3.append('csrf_token', CM_CSRF);
            fd3.append('action', 'end_control_supporting_team');
            fd3.append('control_id', cid3);
            fd3.append('team_id', tid3);
            fd3.append('reason', r3.trim());
            fetch(API_URL, { method: 'POST', body: fd3, credentials: 'same-origin' })
                .then(function (r) { return r.json(); })
                .then(function (res) {
                    if (res && res.ok) { openControlDetail(cid3); loadEnterpriseControls(); }
                    else { alert((res && res.error) || 'End supporting team failed'); }
                });
            return;
        }
        var approveBtn = e.target.closest('.gov-cm-approve-btn');
        if (approveBtn) {
            var fd = new FormData();
            fd.append('csrf_token', CM_CSRF);
            fd.append('action', 'approve_control');
            fd.append('id', approveBtn.getAttribute('data-id'));
            fd.append('row_version', approveBtn.getAttribute('data-rv'));
            fetch(API_URL, { method: 'POST', body: fd, credentials: 'same-origin' })
                .then(function (r) { return r.json(); })
                .then(function (res) {
                    if (res && res.ok) { loadEnterpriseControls(); }
                    else { alert((res && res.error) || 'Approval failed'); }
                });
        }
    });

    var createForm = document.getElementById('gov-cm-create-form');
    if (createForm) {
        createForm.addEventListener('submit', function (e) {
            e.preventDefault();
            var fd = new FormData(createForm);
            fd.append('csrf_token', CM_CSRF);
            fd.append('action', 'create_control');
            fetch(API_URL, { method: 'POST', body: fd, credentials: 'same-origin' })
                .then(function (r) { return r.json(); })
                .then(function (res) {
                    if (res && res.ok) {
                        createForm.reset();
                        bootstrap.Modal.getOrCreateInstance(document.getElementById('gov-cm-create-modal')).hide();
                        loadEnterpriseControls();
                    } else {
                        alert((res && res.error) || 'Create failed');
                    }
                });
        });
    }

    var searchEl = document.getElementById('gov-cm-search');
    var familyEl = document.getElementById('gov-cm-family-filter');
    var ownerEl = document.getElementById('gov-cm-ownership-filter');
    var statusEl = document.getElementById('gov-cm-approval-filter');
    var refreshBtn = document.getElementById('gov-cm-refresh-btn');
    var timer = null;
    if (searchEl) searchEl.addEventListener('input', function () { clearTimeout(timer); timer = setTimeout(loadEnterpriseControls, 300); });
    if (familyEl) familyEl.addEventListener('change', loadEnterpriseControls);
    if (ownerEl) ownerEl.addEventListener('change', loadEnterpriseControls);
    if (statusEl) statusEl.addEventListener('change', loadEnterpriseControls);
    if (refreshBtn) refreshBtn.addEventListener('click', loadEnterpriseControls);

    document.addEventListener('DOMContentLoaded', function () {
        loadEnterpriseControls();
    });
})();
</script>
