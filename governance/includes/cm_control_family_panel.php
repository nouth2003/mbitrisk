<?php
/**
 * MBIT-GOV-CM-UI-REALIGNMENT-R1 — TAB 1: Control Family Management Panel
 * Embedded in /governance/index.php (#controls-family-view).
 *
 * Hierarchy: Control Family (L1) -> Legacy Security Control (L2, framework_controls) -> Control Measure (L3, read-only summary).
 *
 * Strict Architectural Rules:
 * - Manages Control Families and Legacy Security Control memberships (cm_control_family_framework_map) ONLY.
 * - Add Security Control queries framework_controls (deleted=0, excl. cm_bridge #10488..#10491) with source framework & original ID.
 * - Never imports Control Measures directly into a Family.
 * - Never modifies framework_controls source records or creates/modifies Enterprise Controls.
 * - Remove Association removes membership link ONLY; Delete Control Family requires 0 active dependencies.
 */
$cf_csrf_token = function_exists('generate_csrf_token') ? (string) generate_csrf_token() : (string) ($_SESSION['csrf_token'] ?? '');
$cf_can_manage = function_exists('rbac_can') && rbac_can($gov_uid, 'cm.catalog.manage');
?>
<style>
#gov-cf-detail-table,
#gov-cf-detail-table th,
#gov-cf-detail-table td,
#gov-cf-detail-table strong,
#gov-cf-detail-table small,
#gov-cf-detail-table span,
#gov-cf-detail-table .badge,
#gov-cf-detail-table .text-muted,
#gov-cf-detail-table .btn {
    color: #212529 !important;
}
#gov-cf-detail-table .badge.bg-primary,
#gov-cf-detail-table .badge.bg-secondary {
    background-color: #f8f9fa !important;
    border: 1px solid #dee2e6 !important;
}
</style>
<div class="card-body border">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
        <div class="flex-grow-1">
            <h5 class="mb-0">Control Family</h5>
            <small class="text-muted">Organize <strong>Control Families</strong> and their associated <strong>Legacy Security Controls</strong> (<code>framework_controls</code>). Source Legacy records and Enterprise Controls are never modified here.</small>
        </div>
        <?php if ($cf_can_manage): ?>
            <div class="d-flex flex-wrap justify-content-end gap-2 ms-auto">
                <button type="button" class="btn btn-primary btn-sm" id="gov-cf-open-create-btn">
                    <i class="fa fa-plus"></i> Create Control Family
                </button>
            </div>
        <?php endif; ?>
    </div>

    <div id="gov-cf-alert-area"></div>

    <div class="row g-2 mb-3">
        <div class="col-md-4">
            <input type="search" id="gov-cf-search" class="form-control form-control-sm" placeholder="Search family code, name, description...">
        </div>
        <div class="col-md-3">
            <select id="gov-cf-status-filter" class="form-select form-select-sm">
                <option value="">All Lifecycle Statuses</option>
                <option value="active">Active</option>
                <option value="inactive">Inactive</option>
                <option value="archived">Archived</option>
            </select>
        </div>
        <div class="col-md-3">
            <select id="gov-cf-sort" class="form-select form-select-sm">
                <option value="family_code:ASC">Sort: Code (A–Z)</option>
                <option value="family_name:ASC">Sort: Name (A–Z)</option>
                <option value="member_cnt:DESC">Sort: Security Controls (High–Low)</option>
                <option value="updated_at:DESC">Sort: Recently Updated</option>
            </select>
        </div>
        <div class="col-md-2">
            <button type="button" id="gov-cf-refresh-btn" class="btn btn-secondary btn-sm w-100">
                <i class="fa fa-sync"></i> Refresh
            </button>
        </div>
    </div>

    <div class="table-responsive">
        <table id="gov-cf-table" class="table table-striped table-bordered table-sm align-middle" style="width:100%">
            <thead class="table-light">
                <tr>
                    <th>Family Code</th>
                    <th>Family Name</th>
                    <th>Description</th>
                    <th>Security Controls</th>
                    <th class="text-center">Status</th>
                    <th>Owner Team</th>
                    <th>Last Updated</th>
                    <th class="text-nowrap">Actions</th>
                </tr>
            </thead>
            <tbody id="gov-cf-tbody">
                <tr><td colspan="8" class="text-center text-muted py-3">Loading Control Families...</td></tr>
            </tbody>
        </table>
    </div>

    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mt-2">
        <small class="text-muted" id="gov-cf-pagination-info"></small>
        <div class="btn-group btn-group-sm">
            <button type="button" class="btn btn-outline-secondary" id="gov-cf-prev-btn" disabled>&laquo; Prev</button>
            <button type="button" class="btn btn-outline-secondary" id="gov-cf-next-btn" disabled>Next &raquo;</button>
        </div>
    </div>
</div>

<!-- Control Family Detail Modal (L1 -> L2 Legacy Security Controls -> L3 Measures summary) -->
<div class="modal fade" id="gov-cf-detail-modal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-scrollable modal-dialog-centered" style="--bs-modal-width: min(1710px, 95vw); max-width: min(1710px, 95vw); width: 95vw;">
        <div class="modal-content">
            <div class="modal-header bg-light align-items-start gap-2">
                <div class="flex-grow-1">
                    <nav aria-label="breadcrumb" class="mb-1">
                        <ol class="breadcrumb mb-0 small">
                            <li class="breadcrumb-item"><a href="javascript:void(0)" id="gov-cf-breadcrumb-root">Control Families</a></li>
                            <li class="breadcrumb-item active" id="gov-cf-breadcrumb-current">Family</li>
                        </ol>
                    </nav>
                    <h5 class="modal-title text-dark mb-0" id="gov-cf-detail-heading" style="color: #212529 !important;">Control Family Details</h5>
                    <small class="text-muted" id="gov-cf-detail-meta"></small>
                </div>
                <div class="d-flex flex-wrap align-items-center gap-2">
                    <?php if ($cf_can_manage): ?>
                        <button type="button" class="btn btn-outline-danger btn-sm d-none" id="gov-cf-detail-delete-btn">
                            <i class="fa fa-trash"></i> Delete Control Family
                        </button>
                        <button type="button" class="btn btn-success btn-sm" id="gov-cf-detail-add-btn">
                            <i class="fa fa-plus"></i> Add Security Control
                        </button>
                        <button type="button" class="btn btn-outline-secondary btn-sm" id="gov-cf-detail-edit-btn">
                            <i class="fa fa-edit"></i> Edit Family
                        </button>
                    <?php endif; ?>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
            </div>
            <div class="modal-body">
                <div id="gov-cf-detail-alert-area"></div>
                <p class="mb-3 text-muted small" id="gov-cf-detail-desc"></p>
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
                    <h6 class="mb-0">Security Controls (<span id="gov-cf-detail-ctrl-count">0</span>)</h6>
                    <input type="search" id="gov-cf-detail-search" class="form-control form-control-sm" style="max-width: 20rem;" placeholder="Filter security controls by ID, code, or name...">
                </div>
                <div class="table-responsive">
                    <table id="gov-cf-detail-table" class="table table-sm table-bordered table-hover align-middle mb-0" style="width: 100%;">
                        <thead class="table-light">
                            <tr>
                                <th class="text-nowrap" style="width: 1%;">ID Security Control</th>
                                <th>Security Control Name</th>
                                <th class="text-nowrap" style="width: 1%;">Source Framework</th>
                                <th class="text-center text-nowrap" style="width: 1%;">Control Measures</th>
                                <th class="text-center text-nowrap" style="width: 1%;">Status</th>
                                <th class="text-nowrap" style="width: 1%;">Actions</th>
                            </tr>
                        </thead>
                        <tbody id="gov-cf-detail-tbody">
                            <tr><td colspan="6" class="text-center text-muted py-3">Select a Control Family to view its Security Controls.</td></tr>
                        </tbody>
                    </table>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary btn-sm" id="gov-cf-detail-close-btn" data-bs-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>

<?php if ($cf_can_manage): ?>
<!-- Create / Edit Control Family Modal -->
<div class="modal fade" id="gov-cf-form-modal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="gov-cf-form-title">Create Control Family</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <form id="gov-cf-form">
                <input type="hidden" name="id" id="gov-cf-field-id" value="">
                <input type="hidden" name="row_version" id="gov-cf-field-rv" value="">
                <div class="modal-body">
                    <div id="gov-cf-form-error" class="alert alert-danger d-none py-2 small"></div>
                    <div class="row g-3">
                        <div class="col-md-4 d-none" id="gov-cf-field-code-wrap">
                            <label class="form-label">Family Code</label>
                            <input type="text" name="family_code" id="gov-cf-field-code" class="form-control" maxlength="64" readonly>
                            <div class="form-text">Immutable once created.</div>
                        </div>
                        <div class="col-md-12" id="gov-cf-field-name-wrap">
                            <label class="form-label">Family Name <span class="text-danger">*</span></label>
                            <input type="text" name="family_name" id="gov-cf-field-name" class="form-control" maxlength="255" required>
                        </div>
                        <div class="col-12">
                            <label class="form-label">Description</label>
                            <textarea name="description" id="gov-cf-field-desc" class="form-control" rows="3"></textarea>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">Owner Team (Optional)</label>
                            <select name="owner_team_id" id="gov-cf-field-team" class="form-select">
                                <option value="">-- None --</option>
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">Lifecycle Status</label>
                            <select name="lifecycle_status" id="gov-cf-field-status" class="form-select">
                                <option value="active">Active</option>
                                <option value="inactive">Inactive</option>
                                <option value="archived">Archived</option>
                            </select>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary btn-sm" id="gov-cf-form-submit">Create Control Family</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Add Security Control Modal (Legacy Control Selector ONLY) -->
<div class="modal fade" id="gov-cf-add-ctrl-modal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-scrollable modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="gov-cf-add-title">Add Security Control to Control Family</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="alert alert-info py-2 small mb-3" id="gov-cf-add-track-banner">
                    <strong>Track-Separated Association:</strong> Select <strong>Enterprise Security Controls</strong> (<code>ce_control_library</code>) or <strong>Eligible Legacy Security Controls</strong> (<code>framework_controls</code>) to associate with this Control Family. Enterprise and Legacy records remain strictly separated; only Family membership links are created.
                </div>
                <div id="gov-cf-add-error" class="alert alert-danger d-none py-2 small"></div>
                <div class="row g-2 mb-3">
                    <div class="col-md-5">
                        <label class="form-label small mb-1">Target Control Family (Active Only)</label>
                        <select id="gov-cf-add-family-select" class="form-select form-select-sm"></select>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label small mb-1">Membership Filter</label>
                        <select id="gov-cf-add-mfilter" class="form-select form-select-sm">
                            <option value="not_in_family">Not in this Family</option>
                            <option value="unassigned">Unassigned to any Family</option>
                            <option value="all">All Eligible Security Controls</option>
                        </select>
                    </div>
                    <div class="col-md-3 d-flex align-items-end">
                        <span class="badge bg-primary-subtle text-primary border border-primary-subtle w-100 py-2">
                            Entity Scope: Security Controls Only (R1/R2)
                        </span>
                    </div>
                </div>
                <div class="row g-2 mb-3">
                    <div class="col-12">
                        <input type="search" id="gov-cf-add-search" class="form-control form-control-sm" placeholder="Search by original ID, control code, title, or description...">
                    </div>
                </div>
                <div class="table-responsive">
                    <table class="table table-sm table-bordered table-hover align-middle mb-0">
                        <thead class="table-light">
                            <tr>
                                <th style="width:36px" class="text-center"><input type="checkbox" id="gov-cf-add-select-all" class="form-check-input"></th>
                                <th>Original ID / Code</th>
                                <th>Security Control Name</th>
                                <th>Source Framework</th>
                                <th>Existing Families</th>
                                <th class="text-center">Status</th>
                            </tr>
                        </thead>
                        <tbody id="gov-cf-add-tbody">
                            <tr><td colspan="6" class="text-center text-muted py-3">Select a Control Family to load Legacy Security Controls...</td></tr>
                        </tbody>
                    </table>
                </div>
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mt-2">
                    <small class="text-muted" id="gov-cf-add-page-info"></small>
                    <div class="btn-group btn-group-sm">
                        <button type="button" class="btn btn-outline-secondary" id="gov-cf-add-prev-btn" disabled>&laquo; Prev</button>
                        <button type="button" class="btn btn-outline-secondary" id="gov-cf-add-next-btn" disabled>Next &raquo;</button>
                    </div>
                </div>
            </div>
            <div class="modal-footer justify-content-between">
                <div class="small text-muted" id="gov-cf-add-summary">0 security control(s) selected</div>
                <div>
                    <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                    <button type="button" class="btn btn-success btn-sm" id="gov-cf-add-confirm-btn" disabled>Add Selected Security Control(s)</button>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Remove Security Control Association Confirmation Modal -->
<div class="modal fade" id="gov-cf-remove-modal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title">Remove Association</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div id="gov-cf-remove-error" class="alert alert-danger d-none py-2 small"></div>
                <p class="mb-2"><strong>Control Family:</strong> <span id="gov-cf-remove-family-label"></span></p>
                <p class="mb-3"><strong>Security Control:</strong> <span id="gov-cf-remove-control-label"></span></p>
                <div class="alert alert-warning py-2 small">
                    <strong>Association Removal Only:</strong> This removes the membership link between the Security Control and this Control Family. The original Legacy Security Control record (<code>framework_controls</code>) and its Control Measures are <strong>never</strong> deleted.
                </div>
                <div class="mb-2">
                    <label class="form-label small">Reason (Optional — logged to Audit Trail)</label>
                    <input type="text" id="gov-cf-remove-reason" class="form-control form-control-sm" maxlength="500" placeholder="Optional governance rationale...">
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-danger btn-sm" id="gov-cf-remove-confirm-btn">Remove Association</button>
            </div>
        </div>
    </div>
</div>

<!-- Delete Control Family Confirmation Modal -->
<div class="modal fade" id="gov-cf-delete-family-modal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title">Delete Control Family</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div id="gov-cf-del-fam-error" class="alert alert-danger d-none py-2 small"></div>
                <p class="mb-2">Are you sure you want to delete Control Family <strong id="gov-cf-del-fam-label"></strong>?</p>
                <div class="alert alert-warning py-2 small mb-2">
                    Deletion is permitted <strong>only when no active Security Controls remain attached</strong>. Original Security Controls and Measures are never deleted.
                </div>
                <div class="mb-2">
                    <label class="form-label small">Reason (Optional)</label>
                    <input type="text" id="gov-cf-del-fam-reason" class="form-control form-control-sm" maxlength="500">
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-danger btn-sm" id="gov-cf-del-fam-confirm-btn">Delete Control Family</button>
            </div>
        </div>
    </div>
</div>
<?php endif; ?>

<script>
(function () {
    var CF_CSRF = <?= json_encode($cf_csrf_token) ?>;
    var API_URL = '../control-management/api/index.php';
    var state = {
        limit: 25,
        offset: 0,
        total: 0,
        canManage: <?= $cf_can_manage ? 'true' : 'false' ?>,
        teamsLoaded: false,
        families: [],
        activeFamilyId: null,
        activeFamily: null,
        reopenDetailAfterChildModal: false,
        refreshDetailOnReopen: false,
        addFamilyId: null,
        addSelected: {},
        addLimit: 50,
        addOffset: 0,
        addTotal: 0,
        removeTarget: null,
        deleteFamilyTarget: null
    };

    function esc(s) {
        return String(s == null ? '' : s)
            .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
    }

    function showBanner(type, msg) {
        var area = document.getElementById('gov-cf-alert-area');
        if (!area) return;
        area.innerHTML = '<div class="alert alert-' + esc(type) + ' alert-dismissible fade show py-2 small" role="alert">'
            + esc(msg) + '<button type="button" class="btn-close" data-bs-dismiss="alert"></button></div>';
    }

    function showDetailBanner(type, msg) {
        var area = document.getElementById('gov-cf-detail-alert-area');
        if (!area) return;
        area.innerHTML = '<div class="alert alert-' + esc(type) + ' alert-dismissible fade show py-2 small" role="alert">'
            + esc(msg) + '<button type="button" class="btn-close" data-bs-dismiss="alert"></button></div>';
    }

    function openChildModalFromDetail(openFn) {
        var detailEl = document.getElementById('gov-cf-detail-modal');
        if (detailEl && detailEl.classList.contains('show')) {
            state.reopenDetailAfterChildModal = true;
            detailEl.addEventListener('hidden.bs.modal', function () {
                openFn();
            }, { once: true });
            bootstrap.Modal.getOrCreateInstance(detailEl).hide();
        } else {
            openFn();
        }
    }

    function statusBadge(st) {
        if (st === 'active') return '<span class="badge bg-success">active</span>';
        if (st === 'inactive') return '<span class="badge bg-warning text-dark">inactive</span>';
        return '<span class="badge bg-secondary">' + esc(st || 'unknown') + '</span>';
    }

    function formatFrameworks(fws) {
        if (!Array.isArray(fws) || !fws.length) return '<span class="text-muted small">Legacy / Unmapped</span>';
        return fws.map(function (fw) {
            return '<span class="badge bg-light text-dark border me-1">' + esc(fw.framework_name)
                + (fw.reference_name ? (' · ' + esc(fw.reference_name)) : '') + '</span>';
        }).join('');
    }

    function populateTeamDropdown(teams) {
        if (state.teamsLoaded || !Array.isArray(teams)) return;
        var sel = document.getElementById('gov-cf-field-team');
        if (!sel) return;
        teams.forEach(function (t) {
            var opt = document.createElement('option');
            opt.value = t.id;
            opt.textContent = t.name;
            sel.appendChild(opt);
        });
        state.teamsLoaded = true;
    }

    function loadFamilies() {
        var q = (document.getElementById('gov-cf-search') || {}).value || '';
        var st = (document.getElementById('gov-cf-status-filter') || {}).value || '';
        var sortRaw = ((document.getElementById('gov-cf-sort') || {}).value || 'family_code:ASC').split(':');
        var url = API_URL + '?resource=control_families'
            + '&q=' + encodeURIComponent(q)
            + '&lifecycle_status=' + encodeURIComponent(st)
            + '&sort=' + encodeURIComponent(sortRaw[0] || 'family_code')
            + '&dir=' + encodeURIComponent(sortRaw[1] || 'ASC')
            + '&limit=' + state.limit + '&offset=' + state.offset;

        var tbody = document.getElementById('gov-cf-tbody');
        if (!tbody) return;
        if (typeof bootstrap !== 'undefined' && typeof bootstrap.Tooltip === 'function') {
            tbody.querySelectorAll('.gov-cf-sc-tip').forEach(function (el) {
                var tip = bootstrap.Tooltip.getInstance(el);
                if (tip) tip.dispose();
            });
        }
        tbody.innerHTML = '<tr><td colspan="8" class="text-center text-muted py-3">Loading Control Families...</td></tr>';

        fetch(url, { credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (res) {
                if (!res || !res.ok) {
                    tbody.innerHTML = '<tr><td colspan="8" class="text-danger text-center py-3">' + esc((res && res.error) || 'Failed to load Control Families.') + '</td></tr>';
                    return;
                }
                state.total = Number(res.total || 0);
                state.canManage = !!res.can_manage;
                populateTeamDropdown(res.teams || []);

                var cntBadge = document.getElementById('gov_control_families_count');
                if (cntBadge && !q && !st) cntBadge.textContent = state.total;

                var rows = res.data || [];
                state.families = rows;
                if (!rows.length) {
                    tbody.innerHTML = '<tr><td colspan="8" class="text-center text-muted py-3">No Control Families found matching the current filter.</td></tr>';
                } else {
                    tbody.innerHTML = rows.map(function (f) {
                        var descShort = f.description ? (f.description.length > 90 ? f.description.slice(0, 90) + '…' : f.description) : '—';
                        var updated = f.updated_at || f.created_at || '—';
                        var scList = Array.isArray(f.security_controls) ? f.security_controls : [];
                        var scBadges = scList.length
                            ? scList.map(function (sc) {
                                return '<span class="badge bg-light text-dark border gov-cf-sc-tip" style="cursor: pointer;" data-bs-toggle="tooltip" data-bs-placement="top" data-bs-title="' + esc(sc.title || sc.control_id) + '">' + esc(sc.control_id) + '</span>';
                            }).join('')
                            : '<span class="text-muted small">—</span>';
                        var scHtml = '<div class="d-flex align-items-start gap-2">'
                            + '<span class="fw-semibold text-dark text-nowrap" style="min-width: 2.25rem;">(' + scList.length + ')</span>'
                            + '<div class="d-flex flex-wrap gap-1">' + scBadges + '</div>'
                            + '</div>';
                        var actions = '<button type="button" class="btn btn-xs btn-info text-white gov-cf-view-btn" data-id="' + f.id + '">View</button>';
                        return '<tr class="' + (Number(state.activeFamilyId) === Number(f.id) ? 'table-primary' : '') + '">'
                            + '<td><strong>' + esc(f.family_code) + '</strong></td>'
                            + '<td>' + esc(f.family_name) + '</td>'
                            + '<td title="' + esc(f.description || '') + '"><small>' + esc(descShort) + '</small></td>'
                            + '<td>' + scHtml + '</td>'
                            + '<td class="text-center">' + statusBadge(f.lifecycle_status) + '</td>'
                            + '<td>' + esc(f.owner_team_name || '—') + '</td>'
                            + '<td><small>' + esc(updated) + '</small></td>'
                            + '<td class="text-nowrap">' + actions + '</td>'
                            + '</tr>';
                    }).join('');
                    if (typeof bootstrap !== 'undefined' && typeof bootstrap.Tooltip === 'function') {
                        tbody.querySelectorAll('.gov-cf-sc-tip').forEach(function (el) {
                            bootstrap.Tooltip.getOrCreateInstance(el);
                        });
                    }
                }

                var start = state.total ? (state.offset + 1) : 0;
                var end = Math.min(state.offset + rows.length, state.total);
                var infoEl = document.getElementById('gov-cf-pagination-info');
                if (infoEl) infoEl.textContent = 'Showing ' + start + '–' + end + ' of ' + state.total + ' Control Families';
                var prevBtn = document.getElementById('gov-cf-prev-btn');
                var nextBtn = document.getElementById('gov-cf-next-btn');
                if (prevBtn) prevBtn.disabled = state.offset <= 0;
                if (nextBtn) nextBtn.disabled = (state.offset + state.limit) >= state.total;
            })
            .catch(function () {
                tbody.innerHTML = '<tr><td colspan="8" class="text-danger text-center py-3">Network error loading Control Families.</td></tr>';
            });
    }

    function openFamilyDetail(familyId) {
        var nextId = Number(familyId);
        var isDifferentFamily = state.activeFamilyId !== nextId;
        state.activeFamilyId = nextId;
        var modalEl = document.getElementById('gov-cf-detail-modal');
        var tbody = document.getElementById('gov-cf-detail-tbody');
        if (!modalEl || !tbody) return;
        if (isDifferentFamily) {
            var detSearchEl = document.getElementById('gov-cf-detail-search');
            if (detSearchEl) detSearchEl.value = '';
            var detAlertEl = document.getElementById('gov-cf-detail-alert-area');
            if (detAlertEl) detAlertEl.innerHTML = '';
            var detDelInit = document.getElementById('gov-cf-detail-delete-btn');
            if (detDelInit) detDelInit.classList.add('d-none');
        }
        if (!modalEl.classList.contains('show')) {
            bootstrap.Modal.getOrCreateInstance(modalEl).show();
        }
        tbody.innerHTML = '<tr><td colspan="6" class="text-center text-muted py-3">Loading Security Controls...</td></tr>';

        var q = (document.getElementById('gov-cf-detail-search') || {}).value || '';
        fetch(API_URL + '?resource=family_hierarchy&family_id=' + encodeURIComponent(familyId) + '&q=' + encodeURIComponent(q), { credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (res) {
                if (!res || !res.ok) {
                    tbody.innerHTML = '<tr><td colspan="6" class="text-danger text-center py-3">' + esc((res && res.error) || 'Failed to load family details.') + '</td></tr>';
                    return;
                }
                var f = res.family;
                var stdList = res.standardized_controls || [];
                var legList = res.legacy_controls || [];
                var totalCtrl = stdList.length + legList.length;
                var distinctMeasures = (res.summary && res.summary.distinct_measures != null)
                    ? Number(res.summary.distinct_measures)
                    : 0;
                state.activeFamily = f;
                document.getElementById('gov-cf-breadcrumb-current').textContent = f.family_code + ' — ' + f.family_name;
                document.getElementById('gov-cf-detail-heading').innerHTML =
                    '<strong>' + esc(f.family_code) + '</strong> — ' + esc(f.family_name) + ' ' + statusBadge(f.lifecycle_status);
                document.getElementById('gov-cf-detail-meta').textContent =
                    'Owner Team: ' + (f.owner_team_name || 'Unassigned')
                    + ' | Security Controls: ' + totalCtrl
                    + ' (' + stdList.length + ' Standardized, ' + legList.length + ' Legacy)'
                    + ' | Control Measures: ' + distinctMeasures;
                document.getElementById('gov-cf-detail-desc').textContent = f.description || 'No description provided.';
                document.getElementById('gov-cf-detail-ctrl-count').textContent = totalCtrl;

                var addBtn = document.getElementById('gov-cf-detail-add-btn');
                if (addBtn) addBtn.disabled = (f.lifecycle_status === 'archived');
                var detDelBtn = document.getElementById('gov-cf-detail-delete-btn');
                if (detDelBtn) {
                    var canDeleteFam = state.canManage && q === '' && totalCtrl === 0 && f.lifecycle_status !== 'archived';
                    detDelBtn.classList.toggle('d-none', !canDeleteFam);
                }

                if (!totalCtrl) {
                    tbody.innerHTML = '<tr><td colspan="6" class="text-center text-muted py-3">No Security Controls associated with this Control Family yet. Click <strong>Add Security Control</strong> to associate Security Controls.</td></tr>';
                    return;
                }

                var stdRowsHtml = stdList.map(function (c) {
                    var rowId = 'cf-std-msr-' + c.enterprise_control_id;
                    var msrs = c.measures || [];
                    var msrListHtml = msrs.length
                        ? '<ul class="list-group list-group-flush small my-1">' + msrs.map(function (m) {
                            return '<li class="list-group-item py-1 px-2 d-flex justify-content-between align-items-center">'
                                + '<span><strong>' + esc(m.measure_code) + '</strong> — ' + esc(m.measure_name) + '</span>'
                                + '<span class="badge bg-secondary">' + esc(m.criticality || 'normal') + '</span>'
                                + '</li>';
                        }).join('') + '</ul>'
                        : '<div class="text-muted small py-1">No Control Measures mapped to this Security Control yet.</div>';

                    var msrBtn = '<button type="button" class="btn btn-xs btn-outline-info" onclick="var el=document.getElementById(\'' + rowId + '\'); if(el) el.classList.toggle(\'d-none\');">'
                        + esc(c.measure_count != null ? c.measure_count : msrs.length) + ' Measures</button>';

                    var fwLabel = c.framework
                        ? '<span class="badge bg-light text-dark border">' + esc(c.framework) + (c.domain ? (' · ' + esc(c.domain)) : '') + '</span>'
                        : '<span class="text-muted small">Enterprise Library</span>';

                    var actions = '';
                    if (state.canManage) {
                        actions += '<button type="button" class="btn btn-xs btn-outline-danger gov-cf-remove-btn" data-track="enterprise" data-fid="' + f.id + '" data-fcode="' + esc(f.family_code) + '" data-fname="' + esc(f.family_name) + '" data-cid="' + c.enterprise_control_id + '" data-clabel="' + esc(c.control_id + ' — ' + c.title) + '">Remove Association</button>';
                    }
                    return '<tr>'
                        + '<td class="text-nowrap" style="width: 1%;"><strong>' + esc(c.control_id) + '</strong><div><span class="badge bg-primary" style="font-size: 0.7em;">Standardized</span></div></td>'
                        + '<td>' + esc(c.title) + '</td>'
                        + '<td class="text-nowrap" style="width: 1%;">' + fwLabel + '</td>'
                        + '<td class="text-center text-nowrap" style="width: 1%;">' + msrBtn + '</td>'
                        + '<td class="text-center text-nowrap" style="width: 1%;"><span class="badge bg-info text-dark">' + esc(c.membership_status) + '</span></td>'
                        + '<td class="text-nowrap" style="width: 1%;">' + actions + '</td>'
                        + '</tr>'
                        + '<tr id="' + rowId + '" class="d-none bg-light"><td colspan="6" class="p-2"><strong>Control Measures for Security Control ' + esc(c.control_id) + ':</strong>' + msrListHtml + '</td></tr>';
                }).join('');

                var legRowsHtml = legList.map(function (c) {
                    var rowId = 'cf-leg-msr-' + c.framework_control_id;
                    var directMsrs = (c.measures || []).filter(function (m) { return m.mapping_source === 'DIRECT_LEGACY'; });
                    var msrListHtml = directMsrs.length
                        ? '<ul class="list-group list-group-flush small my-1">' + directMsrs.map(function (m) {
                            return '<li class="list-group-item py-1 px-2 d-flex justify-content-between align-items-center">'
                                + '<span><strong>' + esc(m.measure_code) + '</strong> — ' + esc(m.measure_name) + '</span>'
                                + '<span class="badge bg-secondary">' + esc(m.criticality || 'normal') + '</span>'
                                + '</li>';
                        }).join('') + '</ul>'
                        : '<div class="text-muted small py-1">No Control Measures mapped to this Security Control yet. Use <strong>Manage Measures</strong> to import measures.</div>';

                    var msrBtn = '<button type="button" class="btn btn-xs btn-outline-info" onclick="var el=document.getElementById(\'' + rowId + '\'); if(el) el.classList.toggle(\'d-none\');">'
                        + esc(c.direct_measure_count || directMsrs.length) + ' Measures</button>';

                    var actions = '<button type="button" class="btn btn-xs btn-outline-primary gov-cf-jump-manage-btn" data-fid="' + f.id + '" data-fcid="' + c.framework_control_id + '">Manage Measures</button>';
                    if (state.canManage) {
                        actions += ' <button type="button" class="btn btn-xs btn-outline-danger gov-cf-remove-btn" data-track="legacy" data-fid="' + f.id + '" data-fcode="' + esc(f.family_code) + '" data-fname="' + esc(f.family_name) + '" data-cid="' + c.framework_control_id + '" data-clabel="' + esc('#' + c.framework_control_id + ' — ' + c.short_name) + '">Remove Association</button>';
                    }
                    return '<tr>'
                        + '<td class="text-nowrap" style="width: 1%;"><strong>#' + esc(c.framework_control_id) + '</strong><div><span class="badge bg-secondary" style="font-size: 0.7em;">Legacy</span></div>' + (c.control_number ? ('<div><small class="text-muted">' + esc(c.control_number) + '</small></div>') : '') + '</td>'
                        + '<td>' + esc(c.short_name) + '</td>'
                        + '<td class="text-nowrap" style="width: 1%;">' + formatFrameworks(c.source_frameworks) + '</td>'
                        + '<td class="text-center text-nowrap" style="width: 1%;">' + msrBtn + '</td>'
                        + '<td class="text-center text-nowrap" style="width: 1%;"><span class="badge bg-info text-dark">' + esc(c.membership_status) + '</span></td>'
                        + '<td class="text-nowrap" style="width: 1%;">' + actions + '</td>'
                        + '</tr>'
                        + '<tr id="' + rowId + '" class="d-none bg-light"><td colspan="6" class="p-2"><strong>Control Measures for Security Control #' + esc(c.framework_control_id) + ':</strong>' + msrListHtml + '</td></tr>';
                }).join('');

                tbody.innerHTML = stdRowsHtml + legRowsHtml;
            })
            .catch(function () {
                tbody.innerHTML = '<tr><td colspan="6" class="text-danger text-center py-3">Network error loading family details.</td></tr>';
            });
    }

    function openCreateModal() {
        document.getElementById('gov-cf-form-title').textContent = 'Create Control Family';
        document.getElementById('gov-cf-form-submit').textContent = 'Create Control Family';
        document.getElementById('gov-cf-field-id').value = '';
        document.getElementById('gov-cf-field-rv').value = '';
        document.getElementById('gov-cf-field-code-wrap').classList.add('d-none');
        var nw = document.getElementById('gov-cf-field-name-wrap');
        nw.classList.remove('col-md-8'); nw.classList.add('col-md-12');
        document.getElementById('gov-cf-field-code').value = '';
        document.getElementById('gov-cf-field-name').value = '';
        document.getElementById('gov-cf-field-desc').value = '';
        document.getElementById('gov-cf-field-team').value = '';
        document.getElementById('gov-cf-field-status').value = 'active';
        var err = document.getElementById('gov-cf-form-error');
        if (err) { err.classList.add('d-none'); err.textContent = ''; }
        bootstrap.Modal.getOrCreateInstance(document.getElementById('gov-cf-form-modal')).show();
    }

    function openEditModal(f) {
        document.getElementById('gov-cf-form-title').textContent = 'Edit Control Family — ' + f.family_code;
        document.getElementById('gov-cf-form-submit').textContent = 'Save Changes';
        document.getElementById('gov-cf-field-id').value = f.id;
        document.getElementById('gov-cf-field-rv').value = f.row_version || 1;
        document.getElementById('gov-cf-field-code-wrap').classList.remove('d-none');
        var nw = document.getElementById('gov-cf-field-name-wrap');
        nw.classList.remove('col-md-12'); nw.classList.add('col-md-8');
        document.getElementById('gov-cf-field-code').value = f.family_code || '';
        document.getElementById('gov-cf-field-name').value = f.family_name || '';
        document.getElementById('gov-cf-field-desc').value = f.description || '';
        document.getElementById('gov-cf-field-team').value = f.owner_team_id || '';
        document.getElementById('gov-cf-field-status').value = f.lifecycle_status || 'active';
        var err = document.getElementById('gov-cf-form-error');
        if (err) { err.classList.add('d-none'); err.textContent = ''; }
        bootstrap.Modal.getOrCreateInstance(document.getElementById('gov-cf-form-modal')).show();
    }

    function populateFamilySelect(selectEl, selectedId) {
        if (!selectEl) return null;
        var activeFams = (state.families || []).filter(function (f) { return f.lifecycle_status === 'active'; });
        selectEl.innerHTML = '';
        if (!activeFams.length) {
            selectEl.innerHTML = '<option value="">-- No active Control Families --</option>';
            return null;
        }
        var chosen = null;
        activeFams.forEach(function (f) {
            var opt = document.createElement('option');
            opt.value = String(f.id);
            opt.textContent = f.family_code + ' — ' + f.family_name;
            if (selectedId && Number(f.id) === Number(selectedId)) {
                opt.selected = true;
                chosen = Number(f.id);
            }
            selectEl.appendChild(opt);
        });
        if (!chosen) {
            chosen = Number(activeFams[0].id);
            selectEl.value = String(chosen);
        }
        return chosen;
    }

    function updateAddSummary() {
        var cnt = Object.keys(state.addSelected).length;
        var el = document.getElementById('gov-cf-add-summary');
        var btn = document.getElementById('gov-cf-add-confirm-btn');
        if (el) el.textContent = cnt + ' security control(s) selected';
        if (btn) btn.disabled = (cnt === 0 || !state.addFamilyId);
    }

    function loadAddCandidates() {
        var tbody = document.getElementById('gov-cf-add-tbody');
        if (!state.addFamilyId) {
            if (tbody) tbody.innerHTML = '<tr><td colspan="6" class="text-center text-muted py-3">Select an active Control Family to load eligible Security Controls.</td></tr>';
            return;
        }
        var q = (document.getElementById('gov-cf-add-search') || {}).value || '';
        var mf = (document.getElementById('gov-cf-add-mfilter') || {}).value || 'not_in_family';
        tbody.innerHTML = '<tr><td colspan="6" class="text-center text-muted py-3">Loading eligible Security Controls...</td></tr>';

        fetch(API_URL + '?resource=control_family_import_candidates&track=security&family_id=' + state.addFamilyId
            + '&q=' + encodeURIComponent(q)
            + '&membership_filter=' + encodeURIComponent(mf)
            + '&limit=' + state.addLimit + '&offset=' + state.addOffset, { credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (res) {
                if (!res || !res.ok) {
                    tbody.innerHTML = '<tr><td colspan="6" class="text-danger text-center py-3">' + esc((res && res.error) || 'Failed to load candidates.') + '</td></tr>';
                    return;
                }
                state.addTotal = Number(res.total || 0);
                var rows = res.data || [];
                var pStart = state.addTotal ? (state.addOffset + 1) : 0;
                var pEnd = Math.min(state.addOffset + rows.length, state.addTotal);
                document.getElementById('gov-cf-add-page-info').textContent = 'Showing ' + pStart + '–' + pEnd + ' of ' + state.addTotal + ' eligible Security Controls';
                document.getElementById('gov-cf-add-prev-btn').disabled = state.addOffset <= 0;
                document.getElementById('gov-cf-add-next-btn').disabled = (state.addOffset + state.addLimit) >= state.addTotal;
                document.getElementById('gov-cf-add-select-all').checked = false;

                if (!rows.length) {
                    tbody.innerHTML = '<tr><td colspan="6" class="text-center text-muted py-3">No matching Security Controls found.</td></tr>';
                    return;
                }
                tbody.innerHTML = rows.map(function (r) {
                    var disabled = r.in_target_family ? 'disabled' : '';
                    var checked = (!r.in_target_family && state.addSelected[r.id]) ? 'checked' : '';
                    var fams = (r.existing_families || []).map(function (ef) {
                        return '<span class="badge bg-light text-dark border me-1">' + esc(ef.family_code) + '</span>';
                    }).join('') || '<span class="text-muted small">Unassigned</span>';
                    var already = r.in_target_family ? ' <span class="badge bg-secondary">Already in Family</span>' : '';
                    return '<tr class="' + (r.in_target_family ? 'table-light text-muted' : '') + '">'
                        + '<td class="text-center"><input type="checkbox" class="form-check-input gov-cf-add-chk" value="' + r.id + '" ' + disabled + ' ' + checked + '></td>'
                        + '<td><span class="badge bg-primary me-1">SC</span><strong>' + esc(r.control_id || ('#' + r.id)) + '</strong></td>'
                        + '<td>' + esc(r.title || r.short_name) + '</td>'
                        + '<td>' + esc(r.framework || 'Security Control') + (r.domain ? ('<div><small class="text-muted">' + esc(r.domain) + '</small></div>') : '') + '</td>'
                        + '<td>' + fams + already + '</td>'
                        + '<td class="text-center"><span class="badge bg-success">' + esc(r.approval_status || r.status || 'active') + '</span></td>'
                        + '</tr>';
                }).join('');
            })
            .catch(function () {
                tbody.innerHTML = '<tr><td colspan="6" class="text-danger text-center py-3">Network error loading candidates.</td></tr>';
            });
    }

    function openAddControlModal(familyId) {
        state.addSelected = {};
        state.addOffset = 0;
        var sel = document.getElementById('gov-cf-add-family-select');
        state.addFamilyId = populateFamilySelect(sel, familyId || state.activeFamilyId);
        updateAddSummary();
        var err = document.getElementById('gov-cf-add-error');
        if (err) { err.classList.add('d-none'); err.textContent = ''; }
        bootstrap.Modal.getOrCreateInstance(document.getElementById('gov-cf-add-ctrl-modal')).show();
        loadAddCandidates();
    }

    document.addEventListener('click', function (e) {
        var viewBtn = e.target.closest('.gov-cf-view-btn');
        if (viewBtn) { openFamilyDetail(viewBtn.getAttribute('data-id')); return; }

        var editBtn = e.target.closest('.gov-cf-edit-btn');
        if (editBtn) {
            try { openEditModal(JSON.parse(editBtn.getAttribute('data-family'))); } catch (err) {}
            return;
        }

        var delFamBtn = e.target.closest('.gov-cf-del-fam-btn');
        if (delFamBtn) {
            state.deleteFamilyTarget = {
                id: Number(delFamBtn.getAttribute('data-id')),
                label: delFamBtn.getAttribute('data-code') + ' — ' + delFamBtn.getAttribute('data-name')
            };
            document.getElementById('gov-cf-del-fam-label').textContent = state.deleteFamilyTarget.label;
            document.getElementById('gov-cf-del-fam-reason').value = '';
            var derr = document.getElementById('gov-cf-del-fam-error');
            if (derr) { derr.classList.add('d-none'); derr.textContent = ''; }
            bootstrap.Modal.getOrCreateInstance(document.getElementById('gov-cf-delete-family-modal')).show();
            return;
        }

        var remBtn = e.target.closest('.gov-cf-remove-btn');
        if (remBtn) {
            state.removeTarget = {
                track: remBtn.getAttribute('data-track') || 'legacy',
                family_id: Number(remBtn.getAttribute('data-fid')),
                control_id: Number(remBtn.getAttribute('data-cid'))
            };
            document.getElementById('gov-cf-remove-family-label').textContent = remBtn.getAttribute('data-fcode') + ' — ' + remBtn.getAttribute('data-fname');
            document.getElementById('gov-cf-remove-control-label').textContent = remBtn.getAttribute('data-clabel') || ('#' + remBtn.getAttribute('data-cid'));
            document.getElementById('gov-cf-remove-reason').value = '';
            var rErr = document.getElementById('gov-cf-remove-error');
            if (rErr) { rErr.classList.add('d-none'); rErr.textContent = ''; }
            openChildModalFromDetail(function () {
                bootstrap.Modal.getOrCreateInstance(document.getElementById('gov-cf-remove-modal')).show();
            });
            return;
        }

        var jumpBtn = e.target.closest('.gov-cf-jump-manage-btn');
        if (jumpBtn && typeof window.govOpenLegacyManageTab === 'function') {
            var targetFid = Number(jumpBtn.getAttribute('data-fid'));
            var targetFcid = Number(jumpBtn.getAttribute('data-fcid'));
            state.reopenDetailAfterChildModal = false;
            var detailEl = document.getElementById('gov-cf-detail-modal');
            if (detailEl && detailEl.classList.contains('show')) {
                detailEl.addEventListener('hidden.bs.modal', function () {
                    window.govOpenLegacyManageTab(targetFid, targetFcid);
                }, { once: true });
                bootstrap.Modal.getOrCreateInstance(detailEl).hide();
            } else {
                window.govOpenLegacyManageTab(targetFid, targetFcid);
            }
        }
    });

    var detailModalEl = document.getElementById('gov-cf-detail-modal');
    if (detailModalEl) {
        detailModalEl.addEventListener('hidden.bs.modal', function () {
            if (!state.reopenDetailAfterChildModal) {
                state.activeFamilyId = null;
                state.activeFamily = null;
            }
        });
    }

    ['gov-cf-form-modal', 'gov-cf-add-ctrl-modal', 'gov-cf-remove-modal', 'gov-cf-delete-family-modal'].forEach(function (mid) {
        var childEl = document.getElementById(mid);
        if (!childEl) return;
        childEl.addEventListener('hidden.bs.modal', function () {
            if (state.reopenDetailAfterChildModal && state.activeFamilyId) {
                state.reopenDetailAfterChildModal = false;
                var shouldRefresh = !!state.refreshDetailOnReopen;
                state.refreshDetailOnReopen = false;
                if (shouldRefresh) {
                    openFamilyDetail(state.activeFamilyId);
                } else if (detailModalEl) {
                    bootstrap.Modal.getOrCreateInstance(detailModalEl).show();
                }
            }
        });
    });

    var bcRoot = document.getElementById('gov-cf-breadcrumb-root');
    if (bcRoot) bcRoot.addEventListener('click', function () {
        state.reopenDetailAfterChildModal = false;
        if (detailModalEl) bootstrap.Modal.getOrCreateInstance(detailModalEl).hide();
    });

    var createBtn = document.getElementById('gov-cf-open-create-btn');
    if (createBtn) createBtn.addEventListener('click', openCreateModal);

    var detDelBtn = document.getElementById('gov-cf-detail-delete-btn');
    if (detDelBtn) detDelBtn.addEventListener('click', function () {
        if (!state.activeFamily) return;
        var famCopy = state.activeFamily;
        state.deleteFamilyTarget = {
            id: Number(famCopy.id),
            label: famCopy.family_code + ' — ' + famCopy.family_name
        };
        document.getElementById('gov-cf-del-fam-label').textContent = state.deleteFamilyTarget.label;
        document.getElementById('gov-cf-del-fam-reason').value = '';
        var derr = document.getElementById('gov-cf-del-fam-error');
        if (derr) { derr.classList.add('d-none'); derr.textContent = ''; }
        openChildModalFromDetail(function () {
            bootstrap.Modal.getOrCreateInstance(document.getElementById('gov-cf-delete-family-modal')).show();
        });
    });

    var detAddBtn = document.getElementById('gov-cf-detail-add-btn');
    if (detAddBtn) detAddBtn.addEventListener('click', function () {
        if (state.activeFamily) {
            var famId = state.activeFamily.id;
            openChildModalFromDetail(function () { openAddControlModal(famId); });
        }
    });

    var detEditBtn = document.getElementById('gov-cf-detail-edit-btn');
    if (detEditBtn) detEditBtn.addEventListener('click', function () {
        if (state.activeFamily) {
            var famCopy = state.activeFamily;
            openChildModalFromDetail(function () { openEditModal(famCopy); });
        }
    });

    var cfForm = document.getElementById('gov-cf-form');
    if (cfForm) {
        cfForm.addEventListener('submit', function (e) {
            e.preventDefault();
            var idVal = document.getElementById('gov-cf-field-id').value;
            var fd = new FormData(cfForm);
            fd.append('csrf_token', CF_CSRF);
            fd.append('action', idVal ? 'update_control_family' : 'create_control_family');
            fetch(API_URL, { method: 'POST', body: fd, credentials: 'same-origin' })
                .then(function (r) { return r.json(); })
                .then(function (res) {
                    if (res && res.ok) {
                        var msg = idVal ? 'Control Family updated.' : 'Control Family created.';
                        showBanner('success', msg);
                        if (state.reopenDetailAfterChildModal && state.activeFamilyId) {
                            state.refreshDetailOnReopen = true;
                            showDetailBanner('success', msg);
                        }
                        bootstrap.Modal.getOrCreateInstance(document.getElementById('gov-cf-form-modal')).hide();
                        loadFamilies();
                    } else {
                        var err = document.getElementById('gov-cf-form-error');
                        err.textContent = (res && res.error) || 'Failed to save Control Family.';
                        err.classList.remove('d-none');
                    }
                });
        });
    }

    document.addEventListener('change', function (e) {
        if (e.target && e.target.classList.contains('gov-cf-add-chk')) {
            if (e.target.checked) state.addSelected[e.target.value] = true;
            else delete state.addSelected[e.target.value];
            updateAddSummary();
        }
        if (e.target && e.target.id === 'gov-cf-add-select-all') {
            var ch = e.target.checked;
            document.querySelectorAll('.gov-cf-add-chk:not(:disabled)').forEach(function (chk) {
                chk.checked = ch;
                if (ch) state.addSelected[chk.value] = true;
                else delete state.addSelected[chk.value];
            });
            updateAddSummary();
        }
    });

    var addConfirmBtn = document.getElementById('gov-cf-add-confirm-btn');
    if (addConfirmBtn) {
        addConfirmBtn.addEventListener('click', function () {
            var ids = Object.keys(state.addSelected);
            if (!ids.length || !state.addFamilyId) return;
            var fd = new FormData();
            fd.append('csrf_token', CF_CSRF);
            fd.append('action', 'import_controls_to_family');
            fd.append('family_id', String(state.addFamilyId));
            fd.append('track', 'security');
            ids.forEach(function (id) { fd.append('security_control_ids[]', id); });
            fetch(API_URL, { method: 'POST', body: fd, credentials: 'same-origin' })
                .then(function (r) { return r.json(); })
                .then(function (res) {
                    if (res && res.ok) {
                        var addedCnt = (res.data && res.data.added) ? res.data.added.length : 0;
                        var skipCnt = (res.data && res.data.already_present) ? res.data.already_present.length : 0;
                        var msg = 'Added ' + addedCnt + ' Security Control(s) to Control Family' + (skipCnt ? (' (' + skipCnt + ' already associated).') : '.');
                        showBanner('success', msg);
                        showDetailBanner('success', msg);
                        state.activeFamilyId = Number(state.addFamilyId);
                        state.reopenDetailAfterChildModal = true;
                        state.refreshDetailOnReopen = true;
                        bootstrap.Modal.getOrCreateInstance(document.getElementById('gov-cf-add-ctrl-modal')).hide();
                        loadFamilies();
                    } else {
                        var err = document.getElementById('gov-cf-add-error');
                        err.textContent = (res && res.error) || 'Failed to add Security Control(s).';
                        err.classList.remove('d-none');
                    }
                });
        });
    }

    var remConfirmBtn = document.getElementById('gov-cf-remove-confirm-btn');
    if (remConfirmBtn) {
        remConfirmBtn.addEventListener('click', function () {
            if (!state.removeTarget) return;
            var fd = new FormData();
            fd.append('csrf_token', CF_CSRF);
            var remTrack = state.removeTarget.track || 'legacy';
            fd.append('action', 'remove_control_from_family');
            fd.append('family_id', String(state.removeTarget.family_id));
            fd.append('track', remTrack);
            if (remTrack === 'enterprise') {
                fd.append('enterprise_control_id', String(state.removeTarget.control_id));
            } else {
                fd.append('framework_control_id', String(state.removeTarget.control_id));
            }
            fd.append('removal_reason', (document.getElementById('gov-cf-remove-reason') || {}).value || '');
            fetch(API_URL, { method: 'POST', body: fd, credentials: 'same-origin' })
                .then(function (r) { return r.json(); })
                .then(function (res) {
                    if (res && res.ok) {
                        var msg = 'Security Control association removed from Control Family (source Legacy record preserved).';
                        showBanner('success', msg);
                        showDetailBanner('success', msg);
                        state.refreshDetailOnReopen = true;
                        bootstrap.Modal.getOrCreateInstance(document.getElementById('gov-cf-remove-modal')).hide();
                        loadFamilies();
                    } else {
                        var err = document.getElementById('gov-cf-remove-error');
                        err.textContent = (res && res.error) || 'Failed to remove association.';
                        err.classList.remove('d-none');
                    }
                });
        });
    }

    var delFamConfirmBtn = document.getElementById('gov-cf-del-fam-confirm-btn');
    if (delFamConfirmBtn) {
        delFamConfirmBtn.addEventListener('click', function () {
            if (!state.deleteFamilyTarget) return;
            var fd = new FormData();
            fd.append('csrf_token', CF_CSRF);
            fd.append('action', 'delete_control_family');
            fd.append('id', String(state.deleteFamilyTarget.id));
            fd.append('reason', (document.getElementById('gov-cf-del-fam-reason') || {}).value || '');
            fetch(API_URL, { method: 'POST', body: fd, credentials: 'same-origin' })
                .then(function (r) { return r.json(); })
                .then(function (res) {
                    if (res && res.ok) {
                        var deletedTarget = state.deleteFamilyTarget;
                        if (deletedTarget && Number(state.activeFamilyId) === Number(deletedTarget.id)) {
                            state.reopenDetailAfterChildModal = false;
                            state.activeFamilyId = null;
                            state.activeFamily = null;
                        }
                        bootstrap.Modal.getOrCreateInstance(document.getElementById('gov-cf-delete-family-modal')).hide();
                        showBanner('success', 'Control Family ' + deletedTarget.label + ' deleted.');
                        if (detailModalEl && detailModalEl.classList.contains('show')) {
                            bootstrap.Modal.getOrCreateInstance(detailModalEl).hide();
                        }
                        loadFamilies();
                    } else {
                        var err = document.getElementById('gov-cf-del-fam-error');
                        err.textContent = (res && res.error) || 'Cannot delete Control Family.';
                        err.classList.remove('d-none');
                    }
                });
        });
    }

    var tSearch = null;
    var searchEl = document.getElementById('gov-cf-search');
    if (searchEl) searchEl.addEventListener('input', function () { clearTimeout(tSearch); tSearch = setTimeout(function () { state.offset = 0; loadFamilies(); }, 300); });
    var stEl = document.getElementById('gov-cf-status-filter');
    if (stEl) stEl.addEventListener('change', function () { state.offset = 0; loadFamilies(); });
    var sortEl = document.getElementById('gov-cf-sort');
    if (sortEl) sortEl.addEventListener('change', function () { state.offset = 0; loadFamilies(); });
    var refBtn = document.getElementById('gov-cf-refresh-btn');
    if (refBtn) refBtn.addEventListener('click', loadFamilies);
    var prevBtn = document.getElementById('gov-cf-prev-btn');
    if (prevBtn) prevBtn.addEventListener('click', function () { state.offset = Math.max(0, state.offset - state.limit); loadFamilies(); });
    var nextBtn = document.getElementById('gov-cf-next-btn');
    if (nextBtn) nextBtn.addEventListener('click', function () { state.offset += state.limit; loadFamilies(); });

    var tDet = null;
    var detSearch = document.getElementById('gov-cf-detail-search');
    if (detSearch) detSearch.addEventListener('input', function () { clearTimeout(tDet); tDet = setTimeout(function () { if (state.activeFamilyId) openFamilyDetail(state.activeFamilyId); }, 300); });

    var addFamSel = document.getElementById('gov-cf-add-family-select');
    if (addFamSel) addFamSel.addEventListener('change', function () {
        state.addFamilyId = Number(addFamSel.value) || null;
        state.addSelected = {};
        state.addOffset = 0;
        updateAddSummary();
        loadAddCandidates();
    });
    var tAdd = null;
    var addSearch = document.getElementById('gov-cf-add-search');
    if (addSearch) addSearch.addEventListener('input', function () { clearTimeout(tAdd); tAdd = setTimeout(function () { state.addOffset = 0; loadAddCandidates(); }, 300); });
    var addFw = document.getElementById('gov-cf-add-fw-filter');
    if (addFw) addFw.addEventListener('change', function () { state.addOffset = 0; loadAddCandidates(); });
    var addCls = document.getElementById('gov-cf-add-class');
    if (addCls) addCls.addEventListener('change', function () { state.addOffset = 0; loadAddCandidates(); });
    var addMf = document.getElementById('gov-cf-add-mfilter');
    if (addMf) addMf.addEventListener('change', function () { state.addOffset = 0; loadAddCandidates(); });
    var addPrev = document.getElementById('gov-cf-add-prev-btn');
    if (addPrev) addPrev.addEventListener('click', function () { state.addOffset = Math.max(0, state.addOffset - state.addLimit); loadAddCandidates(); });
    var addNext = document.getElementById('gov-cf-add-next-btn');
    if (addNext) addNext.addEventListener('click', function () { state.addOffset += state.addLimit; loadAddCandidates(); });

    window.govOpenControlFamilyTab = function (familyId) {
        var tabLink = document.querySelector('a[data-bs-target="#controls-family-view"]');
        if (tabLink) bootstrap.Tab.getOrCreateInstance(tabLink).show();
        loadFamilies();
        if (familyId) openFamilyDetail(familyId);
    };

    var cfTabLink = document.querySelector('a[data-bs-target="#controls-family-view"]');
    if (cfTabLink) {
        cfTabLink.addEventListener('shown.bs.tab', function () { loadFamilies(); });
    }
    var cfPane = document.getElementById('controls-family-view');
    if (cfPane && cfPane.classList.contains('active')) {
        loadFamilies();
    }
})();
</script>
