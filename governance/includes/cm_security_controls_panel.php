<?php
/**
 * Dedicated Security Control Management Tab Panel embedded in /governance/index.php
 * right after Control Family.
 *
 * Strictly governed by Unified RBAC cm.catalog.view / cm.catalog.manage + CmScopeService
 * via /control-management/api/index.php.
 *
 * Option C1 Safety Invariants:
 * - Manages Standardized Security Controls (ce_control_library) and their L3 Control Measure
 *   memberships (cm_control_measure_map) without mutating CE/OCE formulas or Legacy records.
 * - Delete Security Control is fail-closed (blocks if active implementations/risk mappings exist;
 *   soft-deprecates otherwise, never physically deleting audit history).
 * - Import / Remove Control Measure manages mapping links only (never deletes cm_measure_catalog).
 */
$sc_csrf_token = function_exists('generate_csrf_token') ? (string) generate_csrf_token() : (string) ($_SESSION['csrf_token'] ?? '');
$sc_can_manage = function_exists('rbac_can') && rbac_can($gov_uid, 'cm.catalog.manage');
?>
<style>
.selectize-dropdown { z-index: 2060 !important; }
.selectize-control.gov-cm-team-selectize .selectize-input { min-height: 38px; padding: 6px 10px; }
#gov-sc-detail-modal .modal-dialog,
#gov-sc-import-measure-modal .modal-dialog {
    --bs-modal-width: min(96vw, 1710px);
    max-width: min(96vw, 1710px);
    width: 96vw;
}
.gov-sc-choose-file-btn {
    background-color: #51A315;
    color: #fff;
    border-color: #51A315;
    font-weight: 500;
    cursor: pointer;
}
.gov-sc-choose-file-btn:hover,
.gov-sc-choose-file-btn:focus {
    background-color: #438811;
    border-color: #3d7d10;
    color: #fff;
}
</style>
<div class="card-body border">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
        <div class="flex-grow-1">
            <h5 class="mb-0">Security Control Management</h5>
            <small class="text-muted">Create, import, and manage Standardized Security Controls (L2) and map dependent Control Measures (L3) under Control Families (L1).</small>
        </div>
        <?php if ($sc_can_manage): ?>
            <div class="d-flex flex-wrap justify-content-end gap-2 ms-auto" style="margin-left: auto;">
                <button type="button" class="btn btn-primary btn-sm" id="gov-sc-open-create-btn">
                    <i class="fa fa-plus"></i> Create Security Control
                </button>
                <button type="button" class="btn btn-success btn-sm" id="gov-sc-top-import-btn">
                    <i class="fa fa-download"></i> Import Security Control
                </button>
            </div>
        <?php endif; ?>
    </div>

    <div id="gov-sc-alert-area"></div>

    <div class="row g-2 mb-3">
        <div class="col-md-3">
            <input type="search" id="gov-sc-search" class="form-control form-control-sm" placeholder="Search control ID, title, framework, domain...">
        </div>
        <div class="col-md-3">
            <select id="gov-sc-family-filter" class="form-select form-select-sm">
                <option value="">All Control Families</option>
                <option value="unassigned">Unassigned (No Family)</option>
            </select>
        </div>
        <div class="col-md-2">
            <select id="gov-sc-ownership-filter" class="form-select form-select-sm">
                <option value="">All Ownership</option>
                <option value="OWNERSHIP_ACTIVE">Ownership Active</option>
                <option value="OWNERSHIP_PENDING">Ownership Pending</option>
            </select>
        </div>
        <div class="col-md-2">
            <select id="gov-sc-status-filter" class="form-select form-select-sm">
                <option value="">All Approvals</option>
                <option value="approved">Approved</option>
                <option value="draft">Draft</option>
                <option value="deprecated">Deprecated</option>
            </select>
        </div>
        <div class="col-md-2 d-flex align-items-center justify-content-between gap-2">
            <div class="form-check mb-0">
                <input class="form-check-input" type="checkbox" id="gov-sc-include-historical">
                <label class="form-check-label small" for="gov-sc-include-historical" title="Show read-only Option C historical records (#101-103)">Historical</label>
            </div>
            <button type="button" id="gov-sc-refresh-btn" class="btn btn-secondary btn-sm">
                <i class="fa fa-sync"></i> Refresh
            </button>
        </div>
    </div>

    <div class="table-responsive">
        <table id="gov-sc-table" class="table table-striped table-bordered table-sm align-middle" style="width:100%">
            <thead class="table-light">
                <tr>
                    <th>Control ID</th>
                    <th>Security Control Name</th>
                    <th>Team Ownership</th>
                    <th>Control Family (L1)</th>
                    <th>Framework / Domain</th>
                    <th class="text-center">Measures (L3)</th>
                    <th class="text-center">Status</th>
                    <th class="text-nowrap">Actions</th>
                </tr>
            </thead>
            <tbody id="gov-sc-tbody">
                <tr><td colspan="8" class="text-center text-muted py-3">Loading Security Controls...</td></tr>
            </tbody>
        </table>
    </div>

    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mt-2">
        <small class="text-muted" id="gov-sc-pagination-info"></small>
        <div class="btn-group btn-group-sm">
            <button type="button" class="btn btn-outline-secondary" id="gov-sc-prev-btn" disabled>&laquo; Prev</button>
            <button type="button" class="btn btn-outline-secondary" id="gov-sc-next-btn" disabled>Next &raquo;</button>
        </div>
    </div>
</div>

<!-- Security Control Detail & Ownership Modal -->
<div class="modal fade" id="gov-sc-detail-modal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-scrollable modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <div>
                    <h5 class="modal-title mb-0" id="gov-sc-detail-heading">Security Control Details</h5>
                    <small class="text-muted" id="gov-sc-detail-meta"></small>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div id="gov-sc-detail-alert-area"></div>
                <p class="mb-2 text-muted small" id="gov-sc-detail-desc"></p>
                <div class="mb-2" id="gov-sc-detail-families"></div>
                <div class="mb-3" id="gov-sc-detail-ownership"></div>
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
                    <h6 class="mb-0">Mapped Control Measures (L3) (<span id="gov-sc-detail-msr-count">0</span>)</h6>
                </div>
                <div class="table-responsive">
                    <table class="table table-sm table-bordered table-hover align-middle mb-0">
                        <thead class="table-light">
                            <tr>
                                <th class="text-center" style="width:55px">#</th>
                                <th>Measure Code</th>
                                <th>Control Measure Name</th>
                                <th>Type</th>
                                <th class="text-center">Criticality</th>
                                <th class="text-center">Weight (L / I)</th>
                                <th class="text-center">Mandatory</th>
                                <th class="text-nowrap">Actions</th>
                            </tr>
                        </thead>
                        <tbody id="gov-sc-detail-tbody">
                            <tr><td colspan="8" class="text-center text-muted py-3">Select a Security Control to view its Control Measures (L3).</td></tr>
                        </tbody>
                    </table>
                </div>
            </div>
            <div class="modal-footer">
                <?php if ($sc_can_manage): ?>
                    <button type="button" class="btn btn-outline-danger btn-sm d-none" id="gov-sc-detail-delete-btn">
                        <i class="fa fa-trash"></i> Delete Security Control
                    </button>
                    <button type="button" class="btn btn-info btn-sm text-white" id="gov-sc-detail-import-measure-btn">
                        <i class="fa fa-link"></i> Import Control Measure
                    </button>
                    <button type="button" class="btn btn-outline-secondary btn-sm" id="gov-sc-detail-edit-btn">
                        <i class="fa fa-edit"></i> Edit Control
                    </button>
                <?php endif; ?>
                <button type="button" class="btn btn-secondary btn-sm" id="gov-sc-detail-close-btn" data-bs-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>

<?php if ($sc_can_manage): ?>
<!-- Create / Edit Security Control Modal -->
<div class="modal fade" id="gov-sc-form-modal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="gov-sc-form-title">Create Security Control</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <form id="gov-sc-form">
                <input type="hidden" name="id" id="gov-sc-field-id" value="">
                <input type="hidden" name="row_version" id="gov-sc-field-rv" value="">
                <div class="modal-body">
                    <div id="gov-sc-form-error" class="alert alert-danger d-none py-2 small"></div>
                    <div class="row g-3">
                        <div class="col-md-4 d-none" id="gov-sc-field-code-wrap">
                            <label class="form-label">Control ID</label>
                            <input type="text" name="control_id" id="gov-sc-field-code" class="form-control" maxlength="64" readonly>
                            <div class="form-text">Auto-generated globally (SC-XXXXXX); immutable once created (GDR-07).</div>
                        </div>
                        <div class="col-md-12" id="gov-sc-field-title-wrap">
                            <label class="form-label">Security Control Name <span class="text-danger">*</span></label>
                            <input type="text" name="title" id="gov-sc-field-title" class="form-control" maxlength="255" required>
                        </div>
                        <div class="col-md-6" id="gov-sc-field-primary-team-wrap">
                            <label class="form-label">Primary Team Owner <span class="text-danger">*</span></label>
                            <select name="primary_team_id" id="gov-sc-field-primary-team" class="form-select gov-cm-team-selectize" placeholder="Search &amp; select Primary Team...">
                                <option value="">Search &amp; select Primary Team...</option>
                            </select>
                        </div>
                        <div class="col-md-6" id="gov-sc-field-supporting-teams-wrap">
                            <label class="form-label">Supporting Team Owners <small class="text-muted">(optional)</small></label>
                            <select name="supporting_team_ids[]" id="gov-sc-field-supporting-teams" class="form-select gov-cm-team-selectize" multiple placeholder="Search &amp; select Supporting Teams..."></select>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label">Framework</label>
                            <input type="text" name="framework" id="gov-sc-field-framework" class="form-control" maxlength="128" value="NIST/ISO Hybrid">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label">Domain</label>
                            <input type="text" name="domain" id="gov-sc-field-domain" class="form-control" maxlength="128" value="General">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label">Control Type</label>
                            <select name="control_type" id="gov-sc-field-type" class="form-select">
                                <option value="preventive">Preventive</option>
                                <option value="detective">Detective</option>
                                <option value="corrective">Corrective</option>
                            </select>
                        </div>
                        <div class="col-md-12" id="gov-sc-field-family-wrap">
                            <label class="form-label">Assign to Control Family (Optional)</label>
                            <select name="family_id" id="gov-sc-field-family" class="form-select">
                                <option value="">-- Unassigned --</option>
                            </select>
                        </div>
                        <div class="col-12">
                            <label class="form-label">Control Objective</label>
                            <textarea name="control_objective" id="gov-sc-field-objective" class="form-control" rows="2" placeholder="Operational security objective achieved by this control..."></textarea>
                        </div>
                        <div class="col-12">
                            <label class="form-label">Description</label>
                            <textarea name="description" id="gov-sc-field-desc" class="form-control" rows="3"></textarea>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary btn-sm" id="gov-sc-form-submit">Create Security Control</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Import Security Controls Modal (Excel / CSV / Paste) -->
<div class="modal fade" id="gov-sc-import-modal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title">Import Security Controls (Excel / CSV / Paste)</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="alert alert-info py-2 small mb-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
                    <div>
                        <strong>Bulk Import:</strong> Upload an Excel (<code>.xlsx</code>) / CSV file or paste rows using format:<br>
                        <code>control_id, Security Control, framework, Primary Team Owner, domain, control_type, control_objective, description</code><br>
                        Leave <code>control_id</code> blank to auto-generate (<code>SC-XXXXXX</code>). Existing <code>control_id</code>s are skipped safely (idempotent). New controls are created in <code>draft</code> status.
                    </div>
                    <a href="Security_Control_Import_Template.xlsx" download class="btn btn-outline-success btn-sm text-nowrap">
                        <i class="fa fa-file-excel-o"></i> Download Template
                    </a>
                </div>
                <div id="gov-sc-import-error" class="alert alert-danger d-none py-2 small"></div>
                <div class="mb-3">
                    <label for="gov-sc-import-file" class="form-label small mb-1 d-block text-end">Upload Excel / CSV File (Optional)</label>
                    <div class="input-group input-group-sm w-100">
                        <input type="text" id="gov-sc-import-file-name" class="form-control bg-white text-end" placeholder="No file chosen" readonly>
                        <label for="gov-sc-import-file" class="btn btn-sm gov-sc-choose-file-btn mb-0">Choose File</label>
                    </div>
                    <input type="file" id="gov-sc-import-file" accept=".xlsx,.xls,.csv,.txt" class="d-none">
                </div>
                <div class="accordion mb-2" id="gov-sc-import-rows-accordion">
                    <div class="accordion-item">
                        <h2 class="accordion-header">
                            <button type="button" class="accordion-button collapsed py-2 px-3 small" data-bs-toggle="collapse" data-bs-target="#gov-sc-import-rows-collapse" aria-expanded="false" aria-controls="gov-sc-import-rows-collapse">
                                Import Rows (CSV format, one Security Control per line)
                            </button>
                        </h2>
                        <div id="gov-sc-import-rows-collapse" class="accordion-collapse collapse">
                            <div class="accordion-body p-2">
                                <textarea id="gov-sc-import-text" class="form-control font-monospace small" rows="7" placeholder="control_id, Security Control, framework, Primary Team Owner, domain, control_type, control_objective, description&#10;SC-000101, Least Privilege Access Review, NIST/ISO Hybrid, , Access Control, detective, Ensure user privileges remain aligned with roles, Quarterly review of user access rights"></textarea>
                            </div>
                        </div>
                    </div>
                </div>
                <small class="text-muted" id="gov-sc-import-preview">0 valid row(s) ready to import</small>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-success btn-sm" id="gov-sc-import-confirm-btn" disabled>Confirm Import</button>
            </div>
        </div>
    </div>
</div>

<!-- Import Control Measures into Security Control Modal -->
<div class="modal fade" id="gov-sc-import-measure-modal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-scrollable modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="gov-sc-im-title">Import Control Measures into Security Control</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="alert alert-info py-2 small mb-3">
                    <strong>L2 → L3 Mapping Only:</strong> Select existing Control Measures (<code>cm_measure_catalog</code>) to attach to the target Security Control (<code>cm_control_measure_map</code>). Source catalog measures are never duplicated.
                </div>
                <div id="gov-sc-im-error" class="alert alert-danger d-none py-2 small"></div>
                <div class="row g-2 mb-3">
                    <div class="col-md-3">
                        <label class="form-label small mb-1">Control Family Scope</label>
                        <select id="gov-sc-im-family-filter" class="form-select form-select-sm">
                            <option value="">All Active Families</option>
                            <option value="unassigned">Unassigned to any Family</option>
                        </select>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label small mb-1">Target Security Control <span class="text-danger">*</span></label>
                        <select id="gov-sc-im-control-select" class="form-select form-select-sm"></select>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label small mb-1">Membership Filter</label>
                        <select id="gov-sc-im-mfilter" class="form-select form-select-sm">
                            <option value="not_in_control">Not in this Security Control</option>
                            <option value="unassigned">Unassigned (Orphan Measures)</option>
                            <option value="all">All Approved Measures</option>
                        </select>
                    </div>
                    <div class="col-md-2">
                        <label class="form-label small mb-1">Default Weight (L / I)</label>
                        <div class="input-group input-group-sm">
                            <input type="number" id="gov-sc-im-wl" class="form-control" step="0.01" min="0" max="1" value="0.10">
                            <input type="number" id="gov-sc-im-wi" class="form-control" step="0.01" min="0" max="1" value="0.10">
                        </div>
                    </div>
                </div>
                <div id="gov-sc-im-family-context" class="small text-muted mb-2"></div>
                <div id="gov-sc-im-optionb-counts" class="d-flex flex-wrap gap-2 small mb-2"></div>
                <div class="row g-2 mb-3">
                    <div class="col-md-5">
                        <input type="search" id="gov-sc-im-search" class="form-control form-control-sm" placeholder="Search measure code, legacy ID, name...">
                    </div>
                    <div class="col-md-2">
                        <select id="gov-sc-im-source-filter" class="form-select form-select-sm">
                            <option value="ALL">All Sources (Catalog + Legacy)</option>
                            <option value="CATALOG">Catalog Measures Only</option>
                            <option value="LEGACY_CONTROL">Legacy Sources (1,803)</option>
                        </select>
                    </div>
                    <div class="col-md-2">
                        <select id="gov-sc-im-elig-filter" class="form-select form-select-sm">
                            <option value="all">All Visibility</option>
                            <option value="eligible_only">Importable Only</option>
                            <option value="not_eligible">Reference / Non-Importable</option>
                        </select>
                    </div>
                    <div class="col-md-3 d-flex align-items-center">
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" id="gov-sc-im-mandatory" checked>
                            <label class="form-check-label small" for="gov-sc-im-mandatory">Mark as Mandatory</label>
                        </div>
                    </div>
                </div>
                <div class="table-responsive">
                    <table class="table table-sm table-bordered table-hover align-middle mb-0">
                        <thead class="table-light">
                            <tr>
                                <th style="width:36px" class="text-center"><input type="checkbox" id="gov-sc-im-select-all" class="form-check-input"></th>
                                <th>Measure Code</th>
                                <th>Control Measure Name</th>
                                <th>Type / Criticality</th>
                                <th>Parent Security Control(s)</th>
                                <th class="text-center">Status</th>
                            </tr>
                        </thead>
                        <tbody id="gov-sc-im-tbody">
                            <tr><td colspan="6" class="text-center text-muted py-3">Select a Security Control to load Control Measures...</td></tr>
                        </tbody>
                    </table>
                </div>
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mt-2">
                    <small class="text-muted" id="gov-sc-im-page-info"></small>
                    <div class="btn-group btn-group-sm">
                        <button type="button" class="btn btn-outline-secondary" id="gov-sc-im-prev-btn" disabled>&laquo; Prev</button>
                        <button type="button" class="btn btn-outline-secondary" id="gov-sc-im-next-btn" disabled>Next &raquo;</button>
                    </div>
                </div>
            </div>
            <div class="modal-footer justify-content-between">
                <div class="small text-muted" id="gov-sc-im-summary">0 measure(s) selected</div>
                <div>
                    <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                    <button type="button" class="btn btn-info btn-sm text-white" id="gov-sc-im-confirm-btn" disabled>Confirm Import Measure(s)</button>
                </div>
            </div>
        </div>
    </div>
</div>

<?php endif; ?>

<script>
(function () {
    var SC_CSRF = <?= json_encode($sc_csrf_token) ?>;
    var API_URL = '../control-management/api/index.php';
    var state = {
        limit: 25,
        offset: 0,
        total: 0,
        canManage: <?= $sc_can_manage ? 'true' : 'false' ?>,
        controls: [],
        families: [],
        activeControlId: null,
        activeControl: null,
        reopenDetailControlId: null,
        imControlId: null,
        imSelected: {},
        imLimit: 50,
        imOffset: 0,
        imTotal: 0
    };

    function esc(s) {
        return String(s == null ? '' : s)
            .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
    }

    function showBanner(type, msg) {
        var area = document.getElementById('gov-sc-alert-area');
        if (!area) return;
        area.innerHTML = '<div class="alert alert-' + esc(type) + ' alert-dismissible fade show py-2 small" role="alert">'
            + esc(msg) + '<button type="button" class="btn-close" data-bs-dismiss="alert"></button></div>';
    }

    function showDetailBanner(type, msg) {
        var area = document.getElementById('gov-sc-detail-alert-area');
        if (!area) {
            showBanner(type, msg);
            return;
        }
        area.innerHTML = '<div class="alert alert-' + esc(type) + ' alert-dismissible fade show py-2 small" role="alert">'
            + esc(msg) + '<button type="button" class="btn-close" data-bs-dismiss="alert"></button></div>';
    }

    function hideDetailModal() {
        var modalEl = document.getElementById('gov-sc-detail-modal');
        if (!modalEl) return;
        var inst = bootstrap.Modal.getInstance(modalEl);
        if (inst) inst.hide();
    }

    function confirmAction(message, onYes) {
        if (typeof window.confirm === 'function' && window.confirm.length >= 2) {
            window.confirm(message, onYes);
            return;
        }
        if (window.confirm(message)) {
            onYes();
        }
    }

    function statusBadge(st) {
        if (st === 'approved' || st === 'active') return '<span class="badge bg-success">' + esc(st) + '</span>';
        if (st === 'draft') return '<span class="badge bg-warning text-dark">draft</span>';
        return '<span class="badge bg-secondary">' + esc(st || 'unknown') + '</span>';
    }

    function populateFamilySelects(families) {
        if (!Array.isArray(families)) return;
        state.families = families;
        ['gov-sc-family-filter', 'gov-sc-im-family-filter', 'gov-sc-field-family', 'gov-sc-import-family'].forEach(function (elId) {
            var sel = document.getElementById(elId);
            if (!sel) return;
            var cur = sel.value;
            var keep = (elId === 'gov-sc-family-filter' || elId === 'gov-sc-im-family-filter') ? 2 : 1;
            while (sel.options.length > keep) sel.remove(keep);
            families.forEach(function (f) {
                var opt = document.createElement('option');
                opt.value = String(f.id);
                opt.textContent = f.family_code + ' — ' + f.family_name;
                sel.appendChild(opt);
            });
            if (cur) sel.value = cur;
        });
    }

    var scTeamsPopulated = false;
    function initTeamSelectize(el, isMulti) {
        if (!el || typeof window.jQuery === 'undefined' || typeof window.jQuery.fn.selectize !== 'function') return;
        var $el = window.jQuery(el);
        if (el.selectize) return;
        if (typeof $el.multiselect === 'function' && $el.data('multiselect')) {
            $el.multiselect('destroy');
        }
        $el.selectize({
            plugins: isMulti ? ['remove_button'] : [],
            maxItems: isMulti ? null : 1,
            allowEmptyOption: !isMulti,
            placeholder: isMulti ? 'Search & select Supporting Teams (optional)...' : 'Search & select Primary Team...',
            dropdownParent: 'body'
        });
    }

    function populateTeamSelects(teams) {
        if (scTeamsPopulated || !Array.isArray(teams)) return;
        var pSel = document.getElementById('gov-sc-field-primary-team');
        var sSel = document.getElementById('gov-sc-field-supporting-teams');
        var impPSel = document.getElementById('gov-sc-import-primary-team');
        teams.forEach(function (t) {
            if (pSel) {
                var o1 = document.createElement('option');
                o1.value = String(t.id);
                o1.textContent = t.name;
                pSel.appendChild(o1);
            }
            if (sSel) {
                var o2 = document.createElement('option');
                o2.value = String(t.id);
                o2.textContent = t.name;
                sSel.appendChild(o2);
            }
            if (impPSel) {
                var o3 = document.createElement('option');
                o3.value = String(t.id);
                o3.textContent = t.name;
                impPSel.appendChild(o3);
            }
        });
        initTeamSelectize(pSel, false);
        initTeamSelectize(sSel, true);
        scTeamsPopulated = true;
    }

    function loadControls() {
        var q = (document.getElementById('gov-sc-search') || {}).value || '';
        var fid = (document.getElementById('gov-sc-family-filter') || {}).value || '';
        var owf = (document.getElementById('gov-sc-ownership-filter') || {}).value || '';
        var st = (document.getElementById('gov-sc-status-filter') || {}).value || '';
        var incHist = (document.getElementById('gov-sc-include-historical') || {}).checked ? '1' : '0';
        var tbody = document.getElementById('gov-sc-tbody');
        if (!tbody) return;
        tbody.innerHTML = '<tr><td colspan="8" class="text-center text-muted py-3">Loading Security Controls...</td></tr>';

        var url = API_URL + '?resource=catalog_summary&entity_type=SECURITY_CONTROL'
            + '&include_historical=' + incHist
            + '&q=' + encodeURIComponent(q)
            + '&family_id=' + encodeURIComponent(fid)
            + '&ownership_status=' + encodeURIComponent(owf)
            + '&approval_status=' + encodeURIComponent(st)
            + '&limit=' + state.limit + '&offset=' + state.offset;

        fetch(url, { credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (res) {
                if (!res || !res.ok) {
                    tbody.innerHTML = '<tr><td colspan="8" class="text-danger text-center py-3">' + esc((res && res.error) || 'Failed to load Security Controls.') + '</td></tr>';
                    return;
                }
                state.controls = res.data || [];
                state.total = Number(res.total || state.controls.length || 0);
                state.canApprove = !!res.can_approve;
                state.currentUid = Number(res.current_uid || 0);
                populateFamilySelects(res.available_families || []);
                populateTeamSelects(res.available_teams || []);

                var cntBadge = document.getElementById('gov_security_controls_count');
                if (cntBadge && !q && !fid && !owf && !st && incHist === '0') cntBadge.textContent = state.total;

                if (!state.controls.length) {
                    tbody.innerHTML = '<tr><td colspan="8" class="text-center text-muted py-3">No active Security Controls onboarded yet. Click <strong>Create Security Control</strong> or <strong>Import Security Control</strong> to onboard operational controls.</td></tr>';
                } else {
                    tbody.innerHTML = state.controls.map(function (c) {
                        var ownerHtml = (c.ownership_status === 'OWNERSHIP_ACTIVE' && c.primary_team)
                            ? '<span class="badge bg-success me-1">PRIMARY</span><small><strong>' + esc(c.primary_team.team_name) + '</strong></small>'
                              + ((Array.isArray(c.supporting_teams) && c.supporting_teams.length) ? '<div><small class="text-muted">+' + c.supporting_teams.length + ' supporting</small></div>' : '')
                            : '<span class="badge bg-warning text-dark">OWNERSHIP_PENDING</span>';
                        var famHtml = (c.families || []).map(function (f) {
                            return '<span class="badge bg-light text-dark border me-1">' + esc(f.family_code) + '</span>';
                        }).join('') || '<span class="text-muted small">Unassigned</span>';
                        var isHist = Number(c.is_historical || 0) === 1;
                        var histBadge = isHist ? ' <span class="badge bg-secondary">Historical (Read-Only)</span>' : '';
                        var actions = '<button type="button" class="btn btn-xs btn-info text-white gov-sc-view-btn" data-id="' + c.id + '">Details &amp; Ownership</button>';
                        if (state.canApprove && !isHist && c.approval_status === 'draft' && Number(c.created_by || 0) !== state.currentUid) {
                            actions += ' <button type="button" class="btn btn-xs btn-success gov-sc-approve-btn" data-id="' + c.id + '" data-rv="' + (c.row_version || 1) + '" data-code="' + esc(c.control_id) + '">Approve</button>';
                        }
                        return '<tr class="' + (Number(state.activeControlId) === Number(c.id) ? 'table-primary' : (isHist ? 'table-light text-muted' : '')) + '">'
                            + '<td><strong>' + esc(c.control_id) + '</strong>' + histBadge + '</td>'
                            + '<td>' + esc(c.title) + '</td>'
                            + '<td>' + ownerHtml + '</td>'
                            + '<td>' + famHtml + '</td>'
                            + '<td><div><small>' + esc(c.framework || '—') + '</small></div><small class="text-muted">' + esc(c.domain || '—') + '</small></td>'
                            + '<td class="text-center"><span class="badge bg-info text-dark">' + esc(c.measure_cnt || 0) + '</span></td>'
                            + '<td class="text-center">' + statusBadge(c.approval_status || c.status) + '</td>'
                            + '<td class="text-nowrap">' + actions + '</td>'
                            + '</tr>';
                    }).join('');
                }

                var start = state.total ? (state.offset + 1) : 0;
                var end = Math.min(state.offset + state.controls.length, state.total);
                var infoEl = document.getElementById('gov-sc-pagination-info');
                if (infoEl) infoEl.textContent = 'Showing ' + start + '–' + end + ' of ' + state.total + ' Security Controls';
                var prevBtn = document.getElementById('gov-sc-prev-btn');
                var nextBtn = document.getElementById('gov-sc-next-btn');
                if (prevBtn) prevBtn.disabled = state.offset <= 0;
                if (nextBtn) nextBtn.disabled = (state.offset + state.limit) >= state.total;
            })
            .catch(function () {
                tbody.innerHTML = '<tr><td colspan="7" class="text-danger text-center py-3">Network error loading Security Controls.</td></tr>';
            });
    }

    function openControlDetail(controlId, preserveAlert) {
        state.activeControlId = Number(controlId);
        var modalEl = document.getElementById('gov-sc-detail-modal');
        var tbody = document.getElementById('gov-sc-detail-tbody');
        if (!modalEl || !tbody) return;
        if (!preserveAlert) {
            var detAlert = document.getElementById('gov-sc-detail-alert-area');
            if (detAlert) detAlert.innerHTML = '';
            document.getElementById('gov-sc-detail-heading').textContent = 'Security Control Details';
            document.getElementById('gov-sc-detail-meta').textContent = '';
            document.getElementById('gov-sc-detail-desc').textContent = '';
            var famDivInit = document.getElementById('gov-sc-detail-families');
            if (famDivInit) famDivInit.innerHTML = '';
            var owDivInit = document.getElementById('gov-sc-detail-ownership');
            if (owDivInit) owDivInit.innerHTML = '';
            var msrCntInit = document.getElementById('gov-sc-detail-msr-count');
            if (msrCntInit) msrCntInit.textContent = '0';
            var detDelInit = document.getElementById('gov-sc-detail-delete-btn');
            if (detDelInit) detDelInit.classList.add('d-none');
        }
        tbody.innerHTML = '<tr><td colspan="8" class="text-center text-muted py-3">Loading Security Control &amp; Measures...</td></tr>';
        bootstrap.Modal.getOrCreateInstance(modalEl).show();

        fetch(API_URL + '?resource=control_detail&id=' + encodeURIComponent(controlId), { credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (res) {
                if (!res || !res.ok || !res.control) {
                    tbody.innerHTML = '<tr><td colspan="8" class="text-danger text-center py-3">' + esc((res && res.error) || 'Failed to load control details.') + '</td></tr>';
                    return;
                }
                var c = res.control;
                state.activeControl = c;
                document.getElementById('gov-sc-detail-heading').innerHTML =
                    '<strong>' + esc(c.control_id) + '</strong> — ' + esc(c.title) + ' ' + statusBadge(c.approval_status || c.status);
                document.getElementById('gov-sc-detail-meta').textContent =
                    'Framework: ' + (c.framework || '—') + ' | Domain: ' + (c.domain || '—') + ' | Type: ' + (c.control_type || '—') + ' | v' + (c.version || 1);
                document.getElementById('gov-sc-detail-desc').textContent = c.description || 'No description provided.';
                var famDiv = document.getElementById('gov-sc-detail-families');
                if (famDiv) {
                    var fams = res.families || [];
                    famDiv.innerHTML = '<small class="text-muted me-1">Control Families:</small>' + (fams.length
                        ? fams.map(function (f) { return '<span class="badge bg-primary me-1">' + esc(f.family_code + ' — ' + f.family_name) + '</span>'; }).join('')
                        : '<span class="badge bg-light text-dark border">Unassigned</span>');
                }
                var owDiv = document.getElementById('gov-sc-detail-ownership');
                if (owDiv) {
                    var ow = res.ownership || { ownership_status: 'OWNERSHIP_PENDING', primary_team: null, supporting_teams: [] };
                    var pHtml = (ow.ownership_status === 'OWNERSHIP_ACTIVE' && ow.primary_team)
                        ? '<span class="badge bg-success me-1">PRIMARY</span> <strong>' + esc(ow.primary_team.team_name) + '</strong>'
                        : '<span class="badge bg-warning text-dark">OWNERSHIP_PENDING</span>';
                    var sHtml = (ow.supporting_teams || []).length
                        ? ow.supporting_teams.map(function (s) {
                            var endBtn = state.canManage ? ' <button type="button" class="btn btn-link btn-sm text-danger p-0 ms-1 gov-sc-end-sup-btn" data-cid="' + c.id + '" data-tid="' + s.team_id + '">&times;</button>' : '';
                            return '<span class="badge bg-secondary me-1">' + esc(s.team_name) + endBtn + '</span>';
                        }).join('')
                        : '<span class="text-muted">None</span>';
                    var teamOpts = (res.available_teams || []).map(function (t) { return '<option value="' + t.id + '">' + esc(t.name) + '</option>'; }).join('');
                    var mgmtHtml = state.canManage
                        ? '<div class="row g-2 mt-2">'
                          + '<div class="col-md-6"><div class="input-group input-group-sm">'
                          + '<select id="gov-sc-reassign-primary-sel" class="form-select">' + teamOpts + '</select>'
                          + '<input type="text" id="gov-sc-reassign-primary-reason" class="form-control" placeholder="Reason (required)">'
                          + '<button type="button" class="btn btn-primary gov-sc-reassign-primary-btn" data-cid="' + c.id + '" data-active="' + (ow.primary_team ? '1' : '0') + '">' + (ow.primary_team ? 'Reassign Primary' : 'Assign Primary') + '</button>'
                          + '</div></div>'
                          + '<div class="col-md-6"><div class="input-group input-group-sm">'
                          + '<select id="gov-sc-add-sup-sel" class="form-select">' + teamOpts + '</select>'
                          + '<button type="button" class="btn btn-outline-secondary gov-sc-add-sup-btn" data-cid="' + c.id + '">+ Add Supporting</button>'
                          + '</div></div></div>'
                        : '';
                    var histRows = (res.ownership_history || []).map(function (h) {
                        return '<tr><td>' + esc(h.team_name || ('Team #' + h.team_id)) + '</td><td>' + esc(h.ownership_type) + '</td><td>' + esc(h.status) + '</td><td><small>' + esc(h.effective_from) + ' → ' + esc(h.effective_to || 'Active') + '</small></td><td><small>' + esc(h.assignment_reason || '—') + '</small></td></tr>';
                    }).join('') || '<tr><td colspan="5" class="text-muted text-center">No ownership history yet.</td></tr>';
                    owDiv.innerHTML = '<div class="p-2 bg-light border rounded">'
                        + '<div><small class="text-muted me-1">Team Ownership (DEC-02A):</small> ' + pHtml + ' | <small class="text-muted">Supporting:</small> ' + sHtml + '</div>'
                        + mgmtHtml
                        + '<details class="mt-2"><summary class="small text-primary" style="cursor:pointer;">Ownership Assignment History (' + (res.ownership_history || []).length + ')</summary>'
                        + '<table class="table table-sm table-bordered bg-white mt-1 mb-0"><thead><tr><th>Team</th><th>Type</th><th>Status</th><th>Window</th><th>Reason</th></tr></thead><tbody>' + histRows + '</tbody></table></details>'
                        + '</div>';
                }

                var measures = res.measures || [];
                document.getElementById('gov-sc-detail-msr-count').textContent = measures.length;
                var detDelBtn = document.getElementById('gov-sc-detail-delete-btn');
                if (detDelBtn) {
                    var isDepCtrl = (c.approval_status === 'deprecated' || c.status === 'inactive');
                    var isHistCtrl = Number(c.is_historical || 0) === 1;
                    var canDeleteCtrl = state.canManage && measures.length === 0 && !isDepCtrl && !isHistCtrl;
                    detDelBtn.classList.toggle('d-none', !canDeleteCtrl);
                }
                if (!measures.length) {
                    tbody.innerHTML = '<tr><td colspan="8" class="text-center text-muted py-3">No Control Measures (L3) mapped yet. Click <strong>Import Control Measure</strong> to attach measures.</td></tr>';
                    return;
                }
                tbody.innerHTML = measures.map(function (m, idx) {
                    var remBtn = state.canManage
                        ? '<button type="button" class="btn btn-xs btn-outline-danger gov-sc-rem-msr-btn" data-cid="' + c.id + '" data-mid="' + m.measure_id + '" data-mcode="' + esc(m.measure_code) + '"><i class="fa fa-unlink"></i> Remove</button>'
                        : '';
                    return '<tr>'
                        + '<td class="text-center">' + (idx + 1) + '</td>'
                        + '<td><strong>' + esc(m.measure_code) + '</strong></td>'
                        + '<td>' + esc(m.measure_name) + '</td>'
                        + '<td><span class="badge bg-light text-dark border">' + esc(m.measure_type || 'preventive') + '</span></td>'
                        + '<td class="text-center"><span class="badge bg-' + (m.criticality === 'critical' ? 'danger' : (m.criticality === 'high' ? 'warning text-dark' : 'secondary')) + '">' + esc(m.criticality || 'normal') + '</span></td>'
                        + '<td class="text-center"><small>' + esc(m.weight_l) + ' / ' + esc(m.weight_i) + '</small></td>'
                        + '<td class="text-center">' + (Number(m.is_mandatory) ? '<span class="badge bg-primary">Yes</span>' : '<span class="badge bg-light text-dark border">No</span>') + '</td>'
                        + '<td class="text-nowrap">' + remBtn + '</td>'
                        + '</tr>';
                }).join('');
            })
            .catch(function () {
                tbody.innerHTML = '<tr><td colspan="8" class="text-danger text-center py-3">Network error loading control details.</td></tr>';
            });
    }

    function openCreateModal() {
        document.getElementById('gov-sc-form-title').textContent = 'Create Security Control';
        document.getElementById('gov-sc-form-submit').textContent = 'Create Security Control';
        document.getElementById('gov-sc-field-id').value = '';
        document.getElementById('gov-sc-field-rv').value = '';
        var codeWrap = document.getElementById('gov-sc-field-code-wrap');
        var titleWrap = document.getElementById('gov-sc-field-title-wrap');
        var codeEl = document.getElementById('gov-sc-field-code');
        if (codeWrap) codeWrap.classList.add('d-none');
        if (titleWrap) { titleWrap.classList.remove('col-md-8'); titleWrap.classList.add('col-md-12'); }
        codeEl.value = '';
        codeEl.readOnly = true;
        document.getElementById('gov-sc-field-title').value = '';
        document.getElementById('gov-sc-field-framework').value = 'NIST/ISO Hybrid';
        document.getElementById('gov-sc-field-domain').value = 'General';
        document.getElementById('gov-sc-field-type').value = 'preventive';
        document.getElementById('gov-sc-field-family').value = '';
        document.getElementById('gov-sc-field-desc').value = '';
        var famWrap = document.getElementById('gov-sc-field-family-wrap');
        if (famWrap) famWrap.style.display = '';
        var pWrap = document.getElementById('gov-sc-field-primary-team-wrap');
        var sWrap = document.getElementById('gov-sc-field-supporting-teams-wrap');
        var pSel = document.getElementById('gov-sc-field-primary-team');
        var sSel = document.getElementById('gov-sc-field-supporting-teams');
        if (pWrap) pWrap.style.display = '';
        if (sWrap) sWrap.style.display = '';
        if (pSel && pSel.selectize) { pSel.selectize.clear(true); } else if (pSel) { pSel.value = ''; }
        if (sSel && sSel.selectize) { sSel.selectize.clear(true); }
        var err = document.getElementById('gov-sc-form-error');
        if (err) { err.classList.add('d-none'); err.textContent = ''; }
        bootstrap.Modal.getOrCreateInstance(document.getElementById('gov-sc-form-modal')).show();
    }

    function openEditModal(c) {
        document.getElementById('gov-sc-form-title').textContent = 'Edit Security Control — ' + c.control_id;
        document.getElementById('gov-sc-form-submit').textContent = 'Save Changes';
        document.getElementById('gov-sc-field-id').value = c.id;
        document.getElementById('gov-sc-field-rv').value = c.row_version || 1;
        var codeWrap = document.getElementById('gov-sc-field-code-wrap');
        var titleWrap = document.getElementById('gov-sc-field-title-wrap');
        var codeEl = document.getElementById('gov-sc-field-code');
        if (codeWrap) codeWrap.classList.remove('d-none');
        if (titleWrap) { titleWrap.classList.remove('col-md-12'); titleWrap.classList.add('col-md-8'); }
        codeEl.value = c.control_id || '';
        codeEl.readOnly = true;
        document.getElementById('gov-sc-field-title').value = c.title || '';
        document.getElementById('gov-sc-field-framework').value = c.framework || '';
        document.getElementById('gov-sc-field-domain').value = c.domain || '';
        document.getElementById('gov-sc-field-type').value = c.control_type || 'preventive';
        document.getElementById('gov-sc-field-desc').value = c.description || '';
        var famWrap = document.getElementById('gov-sc-field-family-wrap');
        if (famWrap) famWrap.style.display = 'none';
        var pWrap = document.getElementById('gov-sc-field-primary-team-wrap');
        var sWrap = document.getElementById('gov-sc-field-supporting-teams-wrap');
        if (pWrap) pWrap.style.display = 'none';
        if (sWrap) sWrap.style.display = 'none';
        var err = document.getElementById('gov-sc-form-error');
        if (err) { err.classList.add('d-none'); err.textContent = ''; }
        bootstrap.Modal.getOrCreateInstance(document.getElementById('gov-sc-form-modal')).show();
    }

    function parseCsvLine(line) {
        var out = [];
        var cur = '';
        var inQ = false;
        for (var i = 0; i < line.length; i++) {
            var ch = line[i];
            if (inQ) {
                if (ch === '"') {
                    if (i + 1 < line.length && line[i + 1] === '"') {
                        cur += '"';
                        i++;
                    } else {
                        inQ = false;
                    }
                } else {
                    cur += ch;
                }
            } else if (ch === '"') {
                inQ = true;
            } else if (ch === ',') {
                out.push(cur.trim());
                cur = '';
            } else {
                cur += ch;
            }
        }
        out.push(cur.trim());
        return out;
    }

    function parseBulkCsv(raw) {
        var lines = String(raw || '').split(/\r?\n/);
        var items = [];
        var allowedTypes = { preventive: true, detective: true, corrective: true };
        var aliases = {
            control_id: 'control_id',
            code: 'control_id',
            control_code: 'control_id',
            title: 'title',
            security_control: 'title',
            security_control_name: 'title',
            control_name: 'title',
            name: 'title',
            framework: 'framework',
            primary_team_owner: 'primary_team_owner',
            primary_team: 'primary_team_owner',
            primary_team_id: 'primary_team_owner',
            team_owner: 'primary_team_owner',
            domain: 'domain',
            control_type: 'control_type',
            type: 'control_type',
            control_objective: 'control_objective',
            objective: 'control_objective',
            description: 'description',
            desc: 'description'
        };
        var colMap = {
            control_id: 0,
            title: 1,
            framework: 2,
            primary_team_owner: 3,
            domain: 4,
            control_type: 5,
            control_objective: 6,
            description: 7
        };
        var headerChecked = false;
        lines.forEach(function (ln) {
            var t = ln.trim();
            if (!t) return;
            var parts = parseCsvLine(t);
            if (!headerChecked) {
                headerChecked = true;
                var matched = {};
                parts.forEach(function (p, i) {
                    var norm = p.toLowerCase().replace(/\*+$/, '').trim().replace(/[\s\-]+/g, '_');
                    if (aliases[norm]) matched[aliases[norm]] = i;
                });
                if (matched.title !== undefined || matched.control_id !== undefined) {
                    colMap = matched;
                    return;
                }
            }
            function valOf(key) {
                return (colMap[key] !== undefined && parts[colMap[key]] !== undefined) ? parts[colMap[key]] : '';
            }
            var title = valOf('title');
            if (title) {
                var rawType = (valOf('control_type') || 'preventive').toLowerCase();
                items.push({
                    control_id: valOf('control_id'),
                    title: title,
                    framework: valOf('framework') || 'NIST/ISO Hybrid',
                    primary_team_owner: valOf('primary_team_owner'),
                    domain: valOf('domain') || 'General',
                    control_type: allowedTypes[rawType] ? rawType : 'preventive',
                    control_objective: valOf('control_objective'),
                    description: valOf('description')
                });
            }
        });
        return items;
    }

    function updateBulkPreview() {
        var txt = (document.getElementById('gov-sc-import-text') || {}).value || '';
        var items = parseBulkCsv(txt);
        var prev = document.getElementById('gov-sc-import-preview');
        var btn = document.getElementById('gov-sc-import-confirm-btn');
        if (prev) prev.textContent = items.length + ' valid Security Control row(s) ready to import';
        if (btn) btn.disabled = (items.length === 0);
    }

    function populateControlSelect(selectEl, preferredId, sourceControls) {
        if (!selectEl) return null;
        var list = Array.isArray(sourceControls) ? sourceControls : (state.controls || []);
        var active = list.filter(function (c) { return c.approval_status !== 'deprecated' && c.status !== 'inactive'; });
        selectEl.innerHTML = '';
        if (!active.length) {
            var opt = document.createElement('option');
            opt.value = '';
            opt.textContent = '-- No active Security Controls in selected Family --';
            selectEl.appendChild(opt);
            return null;
        }
        var chosen = null;
        active.forEach(function (c) {
            var opt = document.createElement('option');
            opt.value = String(c.id);
            var famSuffix = (Array.isArray(c.families) && c.families.length)
                ? (' [' + c.families.map(function (f) { return f.family_code; }).join(', ') + ']')
                : ' [Unassigned]';
            opt.textContent = c.control_id + ' — ' + c.title + famSuffix;
            if (preferredId && Number(c.id) === Number(preferredId)) {
                opt.selected = true;
                chosen = Number(c.id);
            }
            selectEl.appendChild(opt);
        });
        if (!chosen) {
            chosen = Number(active[0].id);
            selectEl.value = String(chosen);
        }
        return chosen;
    }

    function loadImportModalControls(preferredControlId) {
        var sel = document.getElementById('gov-sc-im-control-select');
        var famSel = document.getElementById('gov-sc-im-family-filter');
        var famVal = famSel ? (famSel.value || '') : '';
        if (sel) sel.innerHTML = '<option value="">Loading eligible Security Controls...</option>';

        fetch(API_URL + '?resource=catalog_summary&entity_type=SECURITY_CONTROL&family_id=' + encodeURIComponent(famVal) + '&limit=500&offset=0', { credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (res) {
                if (res && res.ok) {
                    if (Array.isArray(res.available_families)) populateFamilySelects(res.available_families);
                    state.imControlId = populateControlSelect(sel, preferredControlId, res.data || []);
                } else {
                    state.imControlId = populateControlSelect(sel, preferredControlId, state.controls || []);
                }
                updateImSummary();
                loadMeasureCandidates();
            })
            .catch(function () {
                state.imControlId = populateControlSelect(sel, preferredControlId, state.controls || []);
                updateImSummary();
                loadMeasureCandidates();
            });
    }

    function updateImSummary() {
        var cnt = Object.keys(state.imSelected).length;
        var el = document.getElementById('gov-sc-im-summary');
        var btn = document.getElementById('gov-sc-im-confirm-btn');
        if (el) el.textContent = cnt + ' measure(s) selected for import';
        if (btn) btn.disabled = (cnt === 0 || !state.imControlId);
    }

    function loadMeasureCandidates() {
        var tbody = document.getElementById('gov-sc-im-tbody');
        if (!state.imControlId) {
            if (tbody) tbody.innerHTML = '<tr><td colspan="6" class="text-center text-muted py-3">Select a Security Control to load Control Measures.</td></tr>';
            return;
        }
        var q = (document.getElementById('gov-sc-im-search') || {}).value || '';
        var mf = (document.getElementById('gov-sc-im-mfilter') || {}).value || 'not_in_control';
        var sf = (document.getElementById('gov-sc-im-source-filter') || {}).value || 'ALL';
        var ef = (document.getElementById('gov-sc-im-elig-filter') || {}).value || 'all';
        tbody.innerHTML = '<tr><td colspan="6" class="text-center text-muted py-3">Loading Control Measures...</td></tr>';

        fetch(API_URL + '?resource=security_control_measure_candidates&control_id=' + state.imControlId
            + '&q=' + encodeURIComponent(q)
            + '&source_origin=' + encodeURIComponent(sf)
            + '&eligibility_filter=' + encodeURIComponent(ef)
            + '&membership_filter=' + encodeURIComponent(mf)
            + '&limit=' + state.imLimit + '&offset=' + state.imOffset, { credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (res) {
                if (!res || !res.ok) {
                    tbody.innerHTML = '<tr><td colspan="6" class="text-danger text-center py-3">' + esc((res && res.error) || 'Failed to load measures.') + '</td></tr>';
                    return;
                }
                state.imTotal = Number(res.total || 0);
                var cntsEl = document.getElementById('gov-sc-im-optionb-counts');
                if (cntsEl && res.counts) {
                    cntsEl.innerHTML = '<span class="badge bg-light text-dark border">Visible Sources: <strong>' + Number(res.counts.visible_sources || 0) + '</strong> (' + Number(res.counts.visible_catalog || 0) + ' Catalog + ' + Number(res.counts.visible_legacy || 0) + ' Legacy)</span>'
                        + '<span class="badge bg-success-subtle text-success border">Eligible Sources: <strong>' + Number(res.counts.eligible_sources || 0) + '</strong></span>'
                        + '<span class="badge bg-primary-subtle text-primary border">Materialized Measures: <strong>' + Number(res.counts.materialized_measures || 0) + '</strong></span>'
                        + '<span class="badge bg-info-subtle text-dark border">Active Associations: <strong>' + Number(res.counts.active_associations || 0) + '</strong></span>';
                }
                var ctxEl = document.getElementById('gov-sc-im-family-context');
                if (ctxEl) {
                    var cfList = Array.isArray(res.control_families) ? res.control_families : [];
                    ctxEl.innerHTML = 'Target Security Control Active Families: ' + (cfList.length
                        ? cfList.map(function (f) { return '<span class="badge bg-primary me-1">' + esc(f.family_code + ' — ' + f.family_name) + '</span>'; }).join('')
                        : '<span class="badge bg-light text-dark border">Unassigned</span>');
                }
                var rows = res.data || [];
                var pStart = state.imTotal ? (state.imOffset + 1) : 0;
                var pEnd = Math.min(state.imOffset + rows.length, state.imTotal);
                var pInfo = document.getElementById('gov-sc-im-page-info');
                if (pInfo) pInfo.textContent = 'Showing ' + pStart + '–' + pEnd + ' of ' + state.imTotal + ' Control Measure source record(s)';
                var prevBtn = document.getElementById('gov-sc-im-prev-btn');
                var nextBtn = document.getElementById('gov-sc-im-next-btn');
                if (prevBtn) prevBtn.disabled = state.imOffset <= 0;
                if (nextBtn) nextBtn.disabled = (state.imOffset + state.imLimit) >= state.imTotal;

                var selAll = document.getElementById('gov-sc-im-select-all');
                if (selAll) selAll.checked = false;

                if (!rows.length) {
                    tbody.innerHTML = '<tr><td colspan="6" class="text-center text-muted py-3">No matching Control Measures found.</td></tr>';
                    return;
                }
                tbody.innerHTML = rows.map(function (m) {
                    var isLeg = (m.source_origin === 'LEGACY_CONTROL');
                    var selKey = m.measure_id ? ('M:' + m.measure_id) : ('L:' + m.source_framework_control_id);
                    var canImport = !!m.import_eligible && !m.in_target_control;
                    var disabled = canImport ? '' : 'disabled';
                    var checked = (canImport && state.imSelected[selKey]) ? 'checked' : '';
                    var srcBadge = isLeg
                        ? '<span class="badge bg-secondary me-1">LEGACY #' + esc(m.source_framework_control_id) + '</span>'
                        : '<span class="badge bg-primary me-1">CATALOG</span>';
                    var clsBadge = isLeg
                        ? ('<span class="badge bg-light text-dark border me-1">' + esc(m.classification || '') + '</span>'
                           + '<span class="badge bg-light text-dark border me-1">' + esc(m.lifecycle_status || '') + '</span>'
                           + '<span class="badge bg-light text-dark border">' + esc(m.governance_status || '') + '</span>')
                        : ('<span class="badge bg-light text-dark border">' + esc(m.measure_type || 'preventive') + '</span> <span class="badge bg-secondary">' + esc(m.default_criticality || 'normal') + '</span>');
                    var dupNote = m.is_duplicate_secondary ? (' <div><small class="text-warning">Alias of canonical #' + esc(m.canonical_framework_control_id) + '</small></div>') : '';
                    var parents = (m.parent_controls || []).map(function (p) {
                        return '<span class="badge bg-light text-dark border me-1">' + esc(p.control_id) + '</span>';
                    }).join('') || (m.is_materialized ? '<span class="badge bg-warning text-dark">Orphan (Unmapped)</span>' : '<span class="text-muted small">Not materialized</span>');
                    var already = m.in_target_control ? ' <span class="badge bg-secondary">Already Mapped</span>' : '';
                    var eligBadge = m.import_eligible
                        ? '<span class="badge bg-success">Eligible</span>'
                        : '<span class="badge bg-secondary" title="' + esc(m.ineligibility_reason || 'Not eligible') + '">Reference Only</span>';
                    return '<tr class="' + (!canImport ? 'table-light text-muted' : '') + '">'
                        + '<td class="text-center"><input type="checkbox" class="form-check-input gov-sc-im-chk" value="' + esc(selKey) + '" ' + disabled + ' ' + checked + ' title="' + esc(m.ineligibility_reason || '') + '"></td>'
                        + '<td>' + srcBadge + '<strong>' + esc(m.measure_code) + '</strong>' + dupNote + '</td>'
                        + '<td>' + esc(m.measure_name) + '</td>'
                        + '<td>' + clsBadge + '</td>'
                        + '<td>' + parents + already + '</td>'
                        + '<td class="text-center">' + eligBadge + '</td>'
                        + '</tr>';
                }).join('');
            })
            .catch(function () {
                tbody.innerHTML = '<tr><td colspan="6" class="text-danger text-center py-3">Network error loading measures.</td></tr>';
            });
    }

    function openImportMeasureModal(controlId) {
        state.imSelected = {};
        state.imOffset = 0;
        var famFilter = document.getElementById('gov-sc-im-family-filter');
        if (famFilter) famFilter.value = '';
        var err = document.getElementById('gov-sc-im-error');
        if (err) { err.classList.add('d-none'); err.textContent = ''; }
        bootstrap.Modal.getOrCreateInstance(document.getElementById('gov-sc-import-measure-modal')).show();
        loadImportModalControls(controlId || state.activeControlId);
    }

    // Event bindings
    document.addEventListener('click', function (e) {
        var viewBtn = e.target.closest('.gov-sc-view-btn');
        if (viewBtn) { openControlDetail(viewBtn.getAttribute('data-id')); return; }

        var imBtn = e.target.closest('.gov-sc-im-btn');
        if (imBtn) { openImportMeasureModal(imBtn.getAttribute('data-id')); return; }

        var editBtn = e.target.closest('.gov-sc-edit-btn');
        if (editBtn) {
            try { openEditModal(JSON.parse(editBtn.getAttribute('data-ctrl'))); } catch (err) {}
            return;
        }

        var remMsr = e.target.closest('.gov-sc-rem-msr-btn');
        if (remMsr) {
            var cid = remMsr.getAttribute('data-cid');
            var mid = remMsr.getAttribute('data-mid');
            var mcode = remMsr.getAttribute('data-mcode') || mid;
            confirmAction('Remove Control Measure ' + esc(mcode) + ' from this Security Control? (The measure catalog record is preserved.)', function () {
                var fd = new FormData();
                fd.append('csrf_token', SC_CSRF);
                fd.append('action', 'remove_measure_from_control');
                fd.append('control_id', cid);
                fd.append('measure_id', mid);
                fetch(API_URL, { method: 'POST', body: fd, credentials: 'same-origin' })
                    .then(function (r) { return r.json(); })
                    .then(function (res) {
                        if (res && res.ok) {
                            showDetailBanner('success', 'Control Measure ' + mcode + ' detached from Security Control.');
                            loadControls();
                            openControlDetail(cid, true);
                        } else {
                            showDetailBanner('danger', (res && res.error) || 'Failed to remove measure.');
                        }
                    })
                    .catch(function () {
                        showDetailBanner('danger', 'Network error while removing Control Measure.');
                    });
            });
            return;
        }
    });

    var createBtn = document.getElementById('gov-sc-open-create-btn');
    if (createBtn) createBtn.addEventListener('click', openCreateModal);

    var topImpBtn = document.getElementById('gov-sc-top-import-btn');
    if (topImpBtn) topImpBtn.addEventListener('click', function () {
        var err = document.getElementById('gov-sc-import-error');
        if (err) { err.classList.add('d-none'); err.textContent = ''; }
        var txt = document.getElementById('gov-sc-import-text');
        if (txt) txt.value = '';
        var fi = document.getElementById('gov-sc-import-file');
        if (fi) fi.value = '';
        var fn = document.getElementById('gov-sc-import-file-name');
        if (fn) fn.value = '';
        var rowsCol = document.getElementById('gov-sc-import-rows-collapse');
        if (rowsCol) {
            bootstrap.Collapse.getOrCreateInstance(rowsCol, { toggle: false }).hide();
        }
        updateBulkPreview();
        bootstrap.Modal.getOrCreateInstance(document.getElementById('gov-sc-import-modal')).show();
    });

    var topImBtn = document.getElementById('gov-sc-top-import-measure-btn');
    if (topImBtn) topImBtn.addEventListener('click', function () { openImportMeasureModal(state.activeControlId); });

    var detDelBtn = document.getElementById('gov-sc-detail-delete-btn');
    if (detDelBtn) detDelBtn.addEventListener('click', function () {
        var cid = state.activeControlId;
        var ctrl = state.activeControl;
        if (!cid) return;
        var label = ctrl
            ? (ctrl.control_id + (ctrl.title ? (' — ' + ctrl.title) : ''))
            : ('#' + cid);
        confirmAction(
            'Warning: Security Control ' + esc(label) + ' will be deleted (marked deprecated/inactive and detached from active Control Families). Do you want to continue?',
            function () {
                detDelBtn.disabled = true;
                var fd = new FormData();
                fd.append('csrf_token', SC_CSRF);
                fd.append('action', 'delete_security_controls');
                fd.append('control_ids[]', String(cid));
                fetch(API_URL, { method: 'POST', body: fd, credentials: 'same-origin' })
                    .then(function (r) { return r.json(); })
                    .then(function (res) {
                        if (res && res.ok) {
                            state.activeControlId = null;
                            state.activeControl = null;
                            hideDetailModal();
                            showBanner('success', 'Security Control ' + label + ' deleted safely.');
                            loadControls();
                        } else {
                            showDetailBanner('danger', (res && res.error) || 'Failed to delete Security Control.');
                        }
                    })
                    .catch(function () {
                        showDetailBanner('danger', 'Network error while deleting Security Control.');
                    })
                    .finally(function () {
                        detDelBtn.disabled = false;
                    });
            }
        );
    });

    var detImBtn = document.getElementById('gov-sc-detail-import-measure-btn');
    if (detImBtn) detImBtn.addEventListener('click', function () {
        var cid = state.activeControlId;
        if (!cid) return;
        hideDetailModal();
        openImportMeasureModal(cid);
    });

    var detEditBtn = document.getElementById('gov-sc-detail-edit-btn');
    if (detEditBtn) detEditBtn.addEventListener('click', function () {
        if (!state.activeControl) return;
        var ctrl = state.activeControl;
        state.reopenDetailControlId = state.activeControlId;
        hideDetailModal();
        openEditModal(ctrl);
    });

    var detModalEl = document.getElementById('gov-sc-detail-modal');
    if (detModalEl) {
        detModalEl.addEventListener('hidden.bs.modal', function () {
            state.activeControlId = null;
            state.activeControl = null;
        });
    }

    var formModalEl = document.getElementById('gov-sc-form-modal');
    if (formModalEl) {
        formModalEl.addEventListener('hidden.bs.modal', function () {
            state.reopenDetailControlId = null;
        });
    }

    var scForm = document.getElementById('gov-sc-form');
    if (scForm) {
        scForm.addEventListener('submit', function (e) {
            e.preventDefault();
            var idVal = document.getElementById('gov-sc-field-id').value;
            var pSel = document.getElementById('gov-sc-field-primary-team');
            var primaryVal = pSel ? (pSel.selectize ? pSel.selectize.getValue() : pSel.value) : '';
            if (!idVal && !primaryVal) {
                var errEl = document.getElementById('gov-sc-form-error');
                errEl.textContent = 'Primary Team Owner is required when creating a new Security Control.';
                errEl.classList.remove('d-none');
                return;
            }
            var fd = new FormData(scForm);
            fd.append('csrf_token', SC_CSRF);
            fd.append('action', idVal ? 'update_control_draft' : 'create_control');
            fetch(API_URL, { method: 'POST', body: fd, credentials: 'same-origin' })
                .then(function (r) { return r.json(); })
                .then(function (res) {
                    if (res && res.ok) {
                        var reopenId = state.reopenDetailControlId;
                        state.reopenDetailControlId = null;
                        bootstrap.Modal.getOrCreateInstance(document.getElementById('gov-sc-form-modal')).hide();
                        showBanner('success', idVal ? 'Security Control updated (draft).' : 'Security Control created (draft).');
                        loadControls();
                        if (reopenId) openControlDetail(reopenId);
                    } else {
                        var err = document.getElementById('gov-sc-form-error');
                        err.textContent = (res && res.error) || 'Failed to save Security Control.';
                        err.classList.remove('d-none');
                    }
                });
        });
    }

    var impFile = document.getElementById('gov-sc-import-file');
    var impFileName = document.getElementById('gov-sc-import-file-name');
    if (impFileName && impFile) {
        impFileName.addEventListener('click', function () { impFile.click(); });
    }
    if (impFile) {
        impFile.addEventListener('change', function () {
            if (!impFile.files || !impFile.files[0]) {
                if (impFileName) impFileName.value = '';
                return;
            }
            var file = impFile.files[0];
            if (impFileName) impFileName.value = file.name || '';
            var errEl = document.getElementById('gov-sc-import-error');
            if (errEl) { errEl.classList.add('d-none'); errEl.textContent = ''; }
            var lowerName = String(file.name || '').toLowerCase();
            if (lowerName.endsWith('.xlsx') || lowerName.endsWith('.xls')) {
                var prev = document.getElementById('gov-sc-import-preview');
                if (prev) prev.textContent = 'Reading Excel file...';
                var fd = new FormData();
                fd.append('csrf_token', SC_CSRF);
                fd.append('action', 'parse_security_control_import_file');
                fd.append('file', file);
                fetch(API_URL, { method: 'POST', body: fd, credentials: 'same-origin' })
                    .then(function (r) { return r.json(); })
                    .then(function (res) {
                        if (res && res.ok) {
                            var txt = document.getElementById('gov-sc-import-text');
                            if (txt) txt.value = String(res.csv_text || '');
                            updateBulkPreview();
                            if (Array.isArray(res.warnings) && res.warnings.length && errEl) {
                                errEl.textContent = res.warnings.join(' ');
                                errEl.classList.remove('d-none');
                            }
                        } else {
                            if (errEl) {
                                errEl.textContent = (res && res.error) || 'Failed to parse Excel file.';
                                errEl.classList.remove('d-none');
                            }
                            updateBulkPreview();
                        }
                    })
                    .catch(function () {
                        if (errEl) {
                            errEl.textContent = 'Failed to upload or parse Excel file.';
                            errEl.classList.remove('d-none');
                        }
                        updateBulkPreview();
                    });
            } else {
                var reader = new FileReader();
                reader.onload = function (ev) {
                    var txt = document.getElementById('gov-sc-import-text');
                    if (txt) txt.value = String(ev.target.result || '');
                    updateBulkPreview();
                };
                reader.readAsText(file);
            }
        });
    }
    var impTxt = document.getElementById('gov-sc-import-text');
    if (impTxt) impTxt.addEventListener('input', updateBulkPreview);

    var impConfirm = document.getElementById('gov-sc-import-confirm-btn');
    if (impConfirm) {
        impConfirm.addEventListener('click', function () {
            var items = parseBulkCsv((document.getElementById('gov-sc-import-text') || {}).value || '');
            if (!items.length) return;
            var missingTeam = items.some(function (it) { return !String(it.primary_team_owner || '').trim(); });
            if (missingTeam) {
                var errEl = document.getElementById('gov-sc-import-error');
                errEl.textContent = 'Primary Team Owner is required for every imported row (DEC-02A).';
                errEl.classList.remove('d-none');
                return;
            }
            var fd = new FormData();
            fd.append('csrf_token', SC_CSRF);
            fd.append('action', 'bulk_import_security_controls');
            fd.append('items_json', JSON.stringify(items));
            fd.append('primary_team_id', '0');
            fd.append('family_id', '0');
            fetch(API_URL, { method: 'POST', body: fd, credentials: 'same-origin' })
                .then(function (r) { return r.json(); })
                .then(function (res) {
                    if (res && res.ok) {
                        bootstrap.Modal.getOrCreateInstance(document.getElementById('gov-sc-import-modal')).hide();
                        var cCnt = (res.data && res.data.created) ? res.data.created.length : 0;
                        var sCnt = (res.data && res.data.skipped_existing) ? res.data.skipped_existing.length : 0;
                        showBanner('success', 'Imported ' + cCnt + ' Security Control(s)' + (sCnt ? (' (' + sCnt + ' existing skipped).') : '.'));
                        loadControls();
                    } else {
                        var err = document.getElementById('gov-sc-import-error');
                        err.textContent = (res && res.error) || 'Bulk import failed.';
                        err.classList.remove('d-none');
                    }
                });
        });
    }

    document.addEventListener('change', function (e) {
        if (e.target && e.target.classList.contains('gov-sc-im-chk')) {
            if (e.target.checked) state.imSelected[e.target.value] = true;
            else delete state.imSelected[e.target.value];
            updateImSummary();
        }
        if (e.target && e.target.id === 'gov-sc-im-select-all') {
            var ch = e.target.checked;
            document.querySelectorAll('.gov-sc-im-chk:not(:disabled)').forEach(function (chk) {
                chk.checked = ch;
                if (ch) state.imSelected[chk.value] = true;
                else delete state.imSelected[chk.value];
            });
            updateImSummary();
        }
    });

    var imConfirm = document.getElementById('gov-sc-im-confirm-btn');
    if (imConfirm) {
        imConfirm.addEventListener('click', function () {
            var ids = Object.keys(state.imSelected);
            if (!ids.length || !state.imControlId) return;
            var fd = new FormData();
            fd.append('csrf_token', SC_CSRF);
            fd.append('action', 'import_measures_to_control');
            fd.append('control_id', String(state.imControlId));
            var imFamVal = (document.getElementById('gov-sc-im-family-filter') || {}).value || '';
            if (/^\d+$/.test(imFamVal)) {
                fd.append('family_id', imFamVal);
            }
            fd.append('weight_l', (document.getElementById('gov-sc-im-wl') || {}).value || '0.10');
            fd.append('weight_i', (document.getElementById('gov-sc-im-wi') || {}).value || '0.10');
            fd.append('is_mandatory', (document.getElementById('gov-sc-im-mandatory') || {}).checked ? '1' : '0');
            ids.forEach(function (k) {
                if (String(k).indexOf('L:') === 0) {
                    fd.append('legacy_framework_control_ids[]', String(k).slice(2));
                } else if (String(k).indexOf('M:') === 0) {
                    fd.append('measure_ids[]', String(k).slice(2));
                } else {
                    fd.append('measure_ids[]', k);
                }
            });
            fetch(API_URL, { method: 'POST', body: fd, credentials: 'same-origin' })
                .then(function (r) { return r.json(); })
                .then(function (res) {
                    if (res && res.ok) {
                        bootstrap.Modal.getOrCreateInstance(document.getElementById('gov-sc-import-measure-modal')).hide();
                        var aCnt = (res.data && res.data.added) ? res.data.added.length : 0;
                        var sCnt = (res.data && res.data.already_present) ? res.data.already_present.length : 0;
                        showBanner('success', 'Imported ' + aCnt + ' Control Measure(s) into Security Control' + (sCnt ? (' (' + sCnt + ' already mapped).') : '.'));
                        loadControls();
                        openControlDetail(state.imControlId);
                    } else {
                        var err = document.getElementById('gov-sc-im-error');
                        err.textContent = (res && res.error) || 'Failed to import measures.';
                        err.classList.remove('d-none');
                    }
                });
        });
    }

    document.addEventListener('click', function (e) {
        var rBtn = e.target.closest('.gov-sc-reassign-primary-btn');
        if (rBtn) {
            var cid = rBtn.getAttribute('data-cid');
            var hasActive = rBtn.getAttribute('data-active') === '1';
            var tid = (document.getElementById('gov-sc-reassign-primary-sel') || {}).value || '';
            var reason = ((document.getElementById('gov-sc-reassign-primary-reason') || {}).value || '').trim();
            if (!reason) { showDetailBanner('danger', 'Reason is required for Primary Team assignment/reassignment.'); return; }
            var fd = new FormData();
            fd.append('csrf_token', SC_CSRF);
            fd.append('action', hasActive ? 'reassign_control_primary' : 'assign_control_owners');
            fd.append('control_id', cid);
            fd.append(hasActive ? 'new_primary_team_id' : 'primary_team_id', tid);
            fd.append('reason', reason);
            fetch(API_URL, { method: 'POST', body: fd, credentials: 'same-origin' })
                .then(function (r) { return r.json(); })
                .then(function (res) {
                    if (res && res.ok) { showDetailBanner('success', 'Security Control Primary Team Owner updated (control code unchanged).'); openControlDetail(cid, true); loadControls(); }
                    else { showDetailBanner('danger', (res && res.error) || 'Failed to update Primary Team Owner.'); }
                });
            return;
        }
        var aSup = e.target.closest('.gov-sc-add-sup-btn');
        if (aSup) {
            var cid2 = aSup.getAttribute('data-cid');
            var tid2 = (document.getElementById('gov-sc-add-sup-sel') || {}).value || '';
            var fd2 = new FormData();
            fd2.append('csrf_token', SC_CSRF);
            fd2.append('action', 'add_control_supporting_team');
            fd2.append('control_id', cid2);
            fd2.append('team_id', tid2);
            fetch(API_URL, { method: 'POST', body: fd2, credentials: 'same-origin' })
                .then(function (r) { return r.json(); })
                .then(function (res) {
                    if (res && res.ok) { showDetailBanner('success', 'Supporting Team Owner added.'); openControlDetail(cid2, true); loadControls(); }
                    else { showDetailBanner('danger', (res && res.error) || 'Failed to add Supporting Team.'); }
                });
            return;
        }
        var eSup = e.target.closest('.gov-sc-end-sup-btn');
        if (eSup) {
            var cid3 = eSup.getAttribute('data-cid');
            var tid3 = eSup.getAttribute('data-tid');
            var r3 = prompt('Reason for ending Supporting Team assignment:');
            if (!r3 || !r3.trim()) return;
            var fd3 = new FormData();
            fd3.append('csrf_token', SC_CSRF);
            fd3.append('action', 'end_control_supporting_team');
            fd3.append('control_id', cid3);
            fd3.append('team_id', tid3);
            fd3.append('reason', r3.trim());
            fetch(API_URL, { method: 'POST', body: fd3, credentials: 'same-origin' })
                .then(function (r) { return r.json(); })
                .then(function (res) {
                    if (res && res.ok) { showDetailBanner('success', 'Supporting Team assignment ended (history retained).'); openControlDetail(cid3, true); loadControls(); }
                    else { showDetailBanner('danger', (res && res.error) || 'Failed to end Supporting Team.'); }
                });
        }
    });

    var tSearch = null;
    var searchEl = document.getElementById('gov-sc-search');
    if (searchEl) searchEl.addEventListener('input', function () { clearTimeout(tSearch); tSearch = setTimeout(function () { state.offset = 0; loadControls(); }, 300); });
    var famEl = document.getElementById('gov-sc-family-filter');
    if (famEl) famEl.addEventListener('change', function () { state.offset = 0; loadControls(); });
    var owEl = document.getElementById('gov-sc-ownership-filter');
    if (owEl) owEl.addEventListener('change', function () { state.offset = 0; loadControls(); });
    var stEl = document.getElementById('gov-sc-status-filter');
    if (stEl) stEl.addEventListener('change', function () { state.offset = 0; loadControls(); });
    var refBtn = document.getElementById('gov-sc-refresh-btn');
    if (refBtn) refBtn.addEventListener('click', loadControls);
    var prevBtn = document.getElementById('gov-sc-prev-btn');
    if (prevBtn) prevBtn.addEventListener('click', function () { state.offset = Math.max(0, state.offset - state.limit); loadControls(); });
    var nextBtn = document.getElementById('gov-sc-next-btn');
    if (nextBtn) nextBtn.addEventListener('click', function () { state.offset += state.limit; loadControls(); });

    var imFamSel = document.getElementById('gov-sc-im-family-filter');
    if (imFamSel) imFamSel.addEventListener('change', function () {
        state.imSelected = {};
        state.imOffset = 0;
        loadImportModalControls(state.imControlId);
    });
    var imCtrlSel = document.getElementById('gov-sc-im-control-select');
    if (imCtrlSel) imCtrlSel.addEventListener('change', function () {
        state.imControlId = Number(imCtrlSel.value) || null;
        state.imSelected = {};
        state.imOffset = 0;
        updateImSummary();
        loadMeasureCandidates();
    });
    var tIm = null;
    var imSearch = document.getElementById('gov-sc-im-search');
    if (imSearch) imSearch.addEventListener('input', function () { clearTimeout(tIm); tIm = setTimeout(function () { state.imOffset = 0; loadMeasureCandidates(); }, 300); });
    var imMf = document.getElementById('gov-sc-im-mfilter');
    if (imMf) imMf.addEventListener('change', function () { state.imOffset = 0; loadMeasureCandidates(); });
    var imSf = document.getElementById('gov-sc-im-source-filter');
    if (imSf) imSf.addEventListener('change', function () { state.imOffset = 0; loadMeasureCandidates(); });
    var imEf = document.getElementById('gov-sc-im-elig-filter');
    if (imEf) imEf.addEventListener('change', function () { state.imOffset = 0; loadMeasureCandidates(); });
    var imPrev = document.getElementById('gov-sc-im-prev-btn');
    if (imPrev) imPrev.addEventListener('click', function () { state.imOffset = Math.max(0, state.imOffset - state.imLimit); loadMeasureCandidates(); });
    var imNext = document.getElementById('gov-sc-im-next-btn');
    if (imNext) imNext.addEventListener('click', function () { state.imOffset += state.imLimit; loadMeasureCandidates(); });

    var scHistChk = document.getElementById('gov-sc-include-historical');
    if (scHistChk) scHistChk.addEventListener('change', function () { state.offset = 0; loadControls(); });

    document.addEventListener('click', function (e) {
        var appBtn = e.target.closest('.gov-sc-approve-btn');
        if (!appBtn) return;
        var cid = appBtn.getAttribute('data-id');
        var rv = appBtn.getAttribute('data-rv') || '1';
        var code = appBtn.getAttribute('data-code') || ('#' + cid);
        confirmAction('Approve draft Security Control ' + esc(code) + ' (Maker-Checker)?', function () {
            var fd = new FormData();
            fd.append('csrf_token', SC_CSRF);
            fd.append('action', 'approve_control');
            fd.append('id', cid);
            fd.append('row_version', rv);
            fetch(API_URL, { method: 'POST', body: fd, credentials: 'same-origin' })
                .then(function (r) { return r.json(); })
                .then(function (res) {
                    if (res && res.ok) {
                        showBanner('success', 'Security Control ' + code + ' approved.');
                        loadControls();
                    } else {
                        showBanner('danger', (res && res.error) || 'Approval failed.');
                    }
                })
                .catch(function () {
                    showBanner('danger', 'Network error while approving Security Control.');
                });
        });
    });

    var scTabLink = document.querySelector('a[data-bs-target="#controls-security-view"]');
    if (scTabLink) {
        scTabLink.addEventListener('shown.bs.tab', function () {
            loadControls();
        });
    }
})();
</script>
