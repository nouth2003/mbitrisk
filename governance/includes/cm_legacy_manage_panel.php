<?php
/**
 * MBIT-GOV-CM-UI-REALIGNMENT-R1 — TAB 4: Legacy / Imported Controls (Manage)
 * Embedded in /governance/index.php (#controls-list-view).
 *
 * Hierarchy: Control Family -> Legacy Security Control (framework_controls) -> Control Measure (cm_measure_catalog).
 *
 * Core Correction:
 * - Import Control Measure targets LEGACY SECURITY CONTROLS (cm_legacy_control_measure_map) ONLY.
 * - Enforces: Select Control Family -> Select Legacy Security Control (in that Family) ->
 *   View Existing Measures -> Select Approved Measures -> Preview -> Confirm Import.
 * - Never writes to ce_control_library, cm_control_measure_map, or framework_controls.
 */
$lm_csrf_token = function_exists('generate_csrf_token') ? (string) generate_csrf_token() : (string) ($_SESSION['csrf_token'] ?? '');
$lm_can_manage = function_exists('rbac_can') && rbac_can($gov_uid, 'cm.catalog.manage');
?>
<!-- Legacy Control Measures Detail Modal (triggered from unified #controls-list-table) -->
<div class="modal fade" id="gov-lm-detail-modal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-scrollable modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header bg-light d-flex flex-wrap justify-content-between align-items-center gap-2">
                <div>
                    <nav aria-label="breadcrumb" class="mb-1">
                        <ol class="breadcrumb mb-0 small" id="gov-lm-breadcrumb">
                            <li class="breadcrumb-item">Legacy Security Controls</li>
                            <li class="breadcrumb-item active" id="gov-lm-bc-current">Selected Control</li>
                        </ol>
                    </nav>
                    <h6 class="modal-title mb-0" id="gov-lm-detail-heading">Security Control Details</h6>
                    <small class="text-muted" id="gov-lm-detail-meta"></small>
                </div>
                <div class="d-flex flex-wrap align-items-center gap-2">
                    <?php if ($lm_can_manage): ?>
                        <button type="button" class="btn btn-primary btn-sm" id="gov-lm-detail-import-btn">
                            <i class="fa fa-link"></i> Import Control Measure
                        </button>
                    <?php endif; ?>
                    <button type="button" class="btn-close" id="gov-lm-detail-close-btn" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
            </div>
            <div class="modal-body">
                <div class="mb-2" id="gov-lm-detail-badges"></div>
                <p class="small text-muted mb-3" id="gov-lm-detail-desc"></p>
                <h6 class="mb-2">Associated Control Measures (<span id="gov-lm-detail-msr-count">0</span>)</h6>
                <div class="table-responsive">
                    <table class="table table-sm table-bordered table-hover align-middle mb-0">
                        <thead class="table-light">
                            <tr>
                                <th class="text-center" style="width:50px">#</th>
                                <th>Measure Code</th>
                                <th>Control Measure Name</th>
                                <th>Type</th>
                                <th class="text-center">Criticality</th>
                                <th class="text-center">Reused Across</th>
                                <th class="text-nowrap">Actions</th>
                            </tr>
                        </thead>
                        <tbody id="gov-lm-detail-tbody">
                            <tr><td colspan="7" class="text-center text-muted py-3">Select a Legacy Security Control to view its Control Measures.</td></tr>
                        </tbody>
                    </table>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>

<?php if ($lm_can_manage): ?>
<!-- Redesigned Import Control Measure Modal: Family -> Legacy Security Control -> Measures -> Preview -> Confirm -->
<div class="modal fade" id="gov-lm-import-modal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-scrollable modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title">Import Control Measure — Legacy Security Control</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="alert alert-info py-2 small mb-3">
                    <strong>Target: Legacy Security Control (<code>framework_controls</code>)</strong> via <code>cm_legacy_control_measure_map</code>. This workflow NEVER creates or modifies Enterprise Controls (<code>ce_control_library</code>), <code>cm_control_measure_map</code>, or original Legacy source records.
                </div>
                <div id="gov-lm-imp-error" class="alert alert-danger d-none py-2 small"></div>

                <!-- Step 1 & Step 2: Family -> Legacy Security Control -->
                <div class="row g-3 mb-3">
                    <div class="col-md-5">
                        <label class="form-label small fw-semibold mb-1">1. Select Control Family <span class="text-danger">*</span></label>
                        <select id="gov-lm-imp-family" class="form-select form-select-sm">
                            <option value="">-- Select Control Family --</option>
                        </select>
                    </div>
                    <div class="col-md-7">
                        <label class="form-label small fw-semibold mb-1">2. Select Legacy Security Control (in selected Family) <span class="text-danger">*</span></label>
                        <select id="gov-lm-imp-control" class="form-select form-select-sm" disabled>
                            <option value="">-- Select a Control Family first --</option>
                        </select>
                    </div>
                </div>

                <!-- Existing Measures already linked to the selected Legacy Control -->
                <div id="gov-lm-imp-existing-box" class="alert alert-light border py-2 px-3 small mb-3 d-none">
                    <strong>Currently Linked Measures (<span id="gov-lm-imp-existing-cnt">0</span>):</strong>
                    <div id="gov-lm-imp-existing-list" class="mt-1"></div>
                </div>

                <!-- Step 3: Select Approved Control Measures -->
                <div class="mb-2">
                    <label class="form-label small fw-semibold mb-1">3. Select Approved Control Measures (<code>cm_measure_catalog</code>)</label>
                    <div class="row g-2 mb-2">
                        <div class="col-md-7">
                            <input type="search" id="gov-lm-imp-search" class="form-control form-control-sm" placeholder="Search measure code, name, or description...">
                        </div>
                        <div class="col-md-5">
                            <select id="gov-lm-imp-mfilter" class="form-select form-select-sm">
                                <option value="not_in_control">Not yet linked to this Security Control</option>
                                <option value="unassigned">Unassigned to any Legacy Control</option>
                                <option value="all">All Approved Control Measures</option>
                            </select>
                        </div>
                    </div>
                    <div class="table-responsive">
                        <table class="table table-sm table-bordered table-hover align-middle mb-0">
                            <thead class="table-light">
                                <tr>
                                    <th style="width:36px" class="text-center"><input type="checkbox" id="gov-lm-imp-select-all" class="form-check-input"></th>
                                    <th>Measure Code</th>
                                    <th>Control Measure Name</th>
                                    <th>Type / Criticality</th>
                                    <th>Linked Legacy Security Controls</th>
                                    <th class="text-center">Status</th>
                                </tr>
                            </thead>
                            <tbody id="gov-lm-imp-tbody">
                                <tr><td colspan="6" class="text-center text-muted py-3">Select a Control Family and Legacy Security Control above.</td></tr>
                            </tbody>
                        </table>
                    </div>
                    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mt-2">
                        <small class="text-muted" id="gov-lm-imp-page-info"></small>
                        <div class="btn-group btn-group-sm">
                            <button type="button" class="btn btn-outline-secondary" id="gov-lm-imp-prev-btn" disabled>&laquo; Prev</button>
                            <button type="button" class="btn btn-outline-secondary" id="gov-lm-imp-next-btn" disabled>Next &raquo;</button>
                        </div>
                    </div>
                </div>

                <!-- Step 4: Preview before Confirmation -->
                <div id="gov-lm-imp-preview-box" class="card border-success mt-3 d-none">
                    <div class="card-header bg-light py-2">
                        <strong class="small">4. Import Preview (Review before Confirm)</strong>
                    </div>
                    <div class="card-body py-2 small" id="gov-lm-imp-preview-body"></div>
                </div>
            </div>
            <div class="modal-footer justify-content-between">
                <div class="small text-muted" id="gov-lm-imp-summary">0 control measure(s) selected</div>
                <div>
                    <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                    <button type="button" class="btn btn-outline-primary btn-sm" id="gov-lm-imp-preview-btn" disabled>Preview</button>
                    <button type="button" class="btn btn-success btn-sm" id="gov-lm-imp-confirm-btn" disabled>Confirm Legacy Measure Import</button>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Remove Measure Association Modal -->
<div class="modal fade" id="gov-lm-remove-msr-modal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title">Remove Legacy Control Measure Association</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div id="gov-lm-rem-error" class="alert alert-danger d-none py-2 small"></div>
                <p class="mb-2"><strong>Legacy Security Control:</strong> <span id="gov-lm-rem-ctrl-label"></span></p>
                <p class="mb-3"><strong>Control Measure:</strong> <span id="gov-lm-rem-msr-label"></span></p>
                <div class="alert alert-warning py-2 small">
                    <strong>Association Removal Only:</strong> Removes the mapping link between this Control Measure and the Legacy Security Control. The Control Measure catalog record (<code>cm_measure_catalog</code>) and the Legacy Security Control (<code>framework_controls</code>) are preserved.
                </div>
                <div class="mb-2">
                    <label class="form-label small">Reason (Optional)</label>
                    <input type="text" id="gov-lm-rem-reason" class="form-control form-control-sm" maxlength="500">
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-danger btn-sm" id="gov-lm-rem-confirm-btn">Remove Association</button>
            </div>
        </div>
    </div>
</div>
<?php endif; ?>

<script>
(function () {
    var LM_CSRF = <?= json_encode($lm_csrf_token) ?>;
    var API_URL = '../control-management/api/index.php';
    var state = {
        loaded: false,
        limit: 25,
        offset: 0,
        total: 0,
        canManage: <?= $lm_can_manage ? 'true' : 'false' ?>,
        families: [],
        frameworks: [],
        activeControlId: null,
        activeControl: null,
        impFamilyId: null,
        impControlId: null,
        impControlsInFamily: [],
        impSelected: {}, // measure_id -> { measure_code, measure_name }
        impLimit: 50,
        impOffset: 0,
        impTotal: 0,
        previewReady: false,
        removeTarget: null
    };

    function esc(s) {
        return String(s == null ? '' : s)
            .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
    }

    function showBanner(type, msg) {
        var area = document.getElementById('gov-lm-alert-area');
        if (!area) return;
        area.innerHTML = '<div class="alert alert-' + esc(type) + ' alert-dismissible fade show py-2 small" role="alert">'
            + esc(msg) + '<button type="button" class="btn-close" data-bs-dismiss="alert"></button></div>';
    }

    function formatFrameworks(fws) {
        if (!Array.isArray(fws) || !fws.length) return '<span class="text-muted small">Legacy / Unmapped</span>';
        return fws.map(function (fw) {
            return '<span class="badge bg-light text-dark border me-1">' + esc(fw.framework_name)
                + (fw.reference_name ? (' · ' + esc(fw.reference_name)) : '') + '</span>';
        }).join('');
    }

    function populateFilters(families, frameworks) {
        if (Array.isArray(families)) {
            state.families = families;
            var fSel = document.getElementById('gov-lm-family-filter');
            if (fSel) {
                var cur = fSel.value;
                while (fSel.options.length > 2) fSel.remove(2);
                families.forEach(function (f) {
                    var o = document.createElement('option');
                    o.value = String(f.id);
                    o.textContent = f.family_code + ' — ' + f.family_name;
                    fSel.appendChild(o);
                });
                if (cur) fSel.value = cur;
            }
            var impFam = document.getElementById('gov-lm-imp-family');
            if (impFam) {
                var icur = impFam.value;
                while (impFam.options.length > 1) impFam.remove(1);
                families.forEach(function (f) {
                    var o = document.createElement('option');
                    o.value = String(f.id);
                    o.textContent = f.family_code + ' — ' + f.family_name;
                    impFam.appendChild(o);
                });
                if (icur) impFam.value = icur;
            }
        }
        if (Array.isArray(frameworks)) {
            state.frameworks = frameworks;
            var fwSel = document.getElementById('gov-lm-framework-filter');
            if (fwSel && fwSel.options.length <= 1) {
                frameworks.forEach(function (fw) {
                    var o = document.createElement('option');
                    o.value = String(fw.id);
                    o.textContent = fw.name;
                    fwSel.appendChild(o);
                });
            }
        }
    }

    function closeControlMeasures() {
        state.activeControlId = null;
        state.activeControl = null;
        var modalEl = document.getElementById('gov-lm-detail-modal');
        if (modalEl) {
            var inst = bootstrap.Modal.getInstance(modalEl);
            if (inst) inst.hide();
        }
    }

    function ensureFamiliesLoaded(cb) {
        if (state.families && state.families.length) {
            if (typeof cb === 'function') cb();
            return;
        }
        fetch(API_URL + '?resource=control_families&limit=100&offset=0', { credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (res) {
                if (res && res.ok && Array.isArray(res.data)) {
                    populateFilters(res.data, null);
                }
                if (typeof cb === 'function') cb();
            })
            .catch(function () {
                if (typeof cb === 'function') cb();
            });
    }

    function loadLegacyControls() {
        state.loaded = true;
        if (window.jQuery && window.jQuery.fn && window.jQuery.fn.DataTable && window.jQuery.fn.DataTable.isDataTable('#controls-list-table')) {
            window.jQuery('#controls-list-table').DataTable().ajax.reload(null, false);
        }
    }

    function openControlMeasures(fcId) {
        var nextId = Number(fcId);
        var modalEl = document.getElementById('gov-lm-detail-modal');
        var tbody = document.getElementById('gov-lm-detail-tbody');
        if (!modalEl || !tbody) return;
        state.activeControlId = nextId;
        tbody.innerHTML = '<tr><td colspan="7" class="text-center text-muted py-3">Loading Control Measures...</td></tr>';
        bootstrap.Modal.getOrCreateInstance(modalEl).show();

        fetch(API_URL + '?resource=legacy_control_measures&framework_control_id=' + encodeURIComponent(fcId), { credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (res) {
                if (!res || !res.ok || !res.control) {
                    tbody.innerHTML = '<tr><td colspan="7" class="text-danger text-center py-3">' + esc((res && res.error) || 'Failed to load control measures.') + '</td></tr>';
                    return;
                }
                var c = res.control;
                state.activeControl = c;
                document.getElementById('gov-lm-bc-current').textContent = '#' + c.framework_control_id + (c.control_number ? (' (' + c.control_number + ')') : '');
                document.getElementById('gov-lm-detail-heading').innerHTML =
                    '<span class="badge bg-secondary me-1">Legacy Source — Read-Only</span> <strong>#' + esc(c.framework_control_id) + '</strong> — ' + esc(c.short_name);
                document.getElementById('gov-lm-detail-meta').textContent =
                    'Original Code: ' + (c.control_number || '—')
                    + ' | Classification: ' + (c.classification || 'LEGACY')
                    + ' | Lifecycle: ' + (c.registry_lifecycle_status || 'ACTIVE');

                var fams = (c.families || []).map(function (f) {
                    return '<a href="javascript:void(0)" class="badge bg-primary text-decoration-none me-1 gov-lm-jump-fam" data-fid="' + f.id + '">' + esc(f.family_code + ' — ' + f.family_name) + '</a>';
                }).join('') || '<span class="badge bg-warning text-dark">Unassigned to any Control Family</span>';
                document.getElementById('gov-lm-detail-badges').innerHTML =
                    '<small class="text-muted me-1">Control Family:</small> ' + fams
                    + ' <small class="text-muted ms-2 me-1">Source Framework:</small> ' + formatFrameworks(c.source_frameworks);
                document.getElementById('gov-lm-detail-desc').textContent = c.description ? String(c.description).replace(/<[^>]+>/g, '').slice(0, 400) : 'No description.';

                var msrs = res.measures || [];
                document.getElementById('gov-lm-detail-msr-count').textContent = msrs.length;
                if (!msrs.length) {
                    tbody.innerHTML = '<tr><td colspan="7" class="text-center text-muted py-3">No Control Measures mapped to this Legacy Security Control yet.</td></tr>';
                    return;
                }
                tbody.innerHTML = msrs.map(function (m, idx) {
                    var remBtn = state.canManage
                        ? '<button type="button" class="btn btn-xs btn-outline-danger gov-lm-rem-msr-btn" data-fcid="' + c.framework_control_id + '" data-clabel="' + esc('#' + c.framework_control_id + ' — ' + c.short_name) + '" data-mid="' + m.measure_id + '" data-mlabel="' + esc(m.measure_code + ' — ' + m.measure_name) + '">Remove Association</button>'
                        : '';
                    var reuseBadge = Number(m.reused_legacy_control_count || 1) > 1
                        ? '<span class="badge bg-info text-dark">' + esc(m.reused_legacy_control_count) + ' controls</span>'
                        : '<span class="text-muted small">1 control</span>';
                    return '<tr>'
                        + '<td class="text-center">' + esc(m.display_order || (idx + 1)) + '</td>'
                        + '<td><strong>' + esc(m.measure_code) + '</strong></td>'
                        + '<td>' + esc(m.measure_name) + '</td>'
                        + '<td><span class="badge bg-light text-dark border">' + esc(m.measure_type || 'preventive') + '</span></td>'
                        + '<td class="text-center"><span class="badge bg-' + (m.criticality === 'critical' ? 'danger' : (m.criticality === 'high' ? 'warning text-dark' : 'secondary')) + '">' + esc(m.criticality || 'normal') + '</span></td>'
                        + '<td class="text-center">' + reuseBadge + '</td>'
                        + '<td class="text-nowrap">' + remBtn + '</td>'
                        + '</tr>';
                }).join('');
            })
            .catch(function () {
                tbody.innerHTML = '<tr><td colspan="7" class="text-danger text-center py-3">Network error loading control measures.</td></tr>';
            });
    }

    function updateImpControlsState() {
        var ids = Object.keys(state.impSelected);
        document.getElementById('gov-lm-imp-summary').textContent = ids.length + ' control measure(s) selected';
        var canAct = (ids.length > 0 && !!state.impFamilyId && !!state.impControlId);
        document.getElementById('gov-lm-imp-preview-btn').disabled = !canAct;
        document.getElementById('gov-lm-imp-confirm-btn').disabled = !(canAct && state.previewReady);
    }

    function renderImportPreview() {
        var box = document.getElementById('gov-lm-imp-preview-box');
        var body = document.getElementById('gov-lm-imp-preview-body');
        var famSel = document.getElementById('gov-lm-imp-family');
        var ctrlSel = document.getElementById('gov-lm-imp-control');
        var famLabel = famSel && famSel.selectedIndex >= 0 ? famSel.options[famSel.selectedIndex].textContent : '';
        var ctrlLabel = ctrlSel && ctrlSel.selectedIndex >= 0 ? ctrlSel.options[ctrlSel.selectedIndex].textContent : '';
        var ids = Object.keys(state.impSelected);
        if (!ids.length || !state.impFamilyId || !state.impControlId) {
            box.classList.add('d-none');
            state.previewReady = false;
            updateImpControlsState();
            return;
        }
        var itemsHtml = ids.map(function (id) {
            var m = state.impSelected[id];
            return '<li><strong>' + esc(m.measure_code) + '</strong> — ' + esc(m.measure_name) + '</li>';
        }).join('');
        body.innerHTML = '<div><strong>Control Family:</strong> ' + esc(famLabel) + '</div>'
            + '<div><strong>Target Legacy Security Control:</strong> ' + esc(ctrlLabel) + '</div>'
            + '<div class="mt-2"><strong>Control Measures to Associate (' + ids.length + '):</strong><ul class="mb-1">' + itemsHtml + '</ul></div>'
            + '<div class="text-success"><i class="fa fa-shield-alt"></i> Writes to <code>cm_legacy_control_measure_map</code> ONLY. Enterprise Controls and Legacy source records will not be modified.</div>';
        box.classList.remove('d-none');
        state.previewReady = true;
        updateImpControlsState();
    }

    function loadControlsForImportFamily(familyId, preselectFcId) {
        var ctrlSel = document.getElementById('gov-lm-imp-control');
        var exBox = document.getElementById('gov-lm-imp-existing-box');
        state.impControlId = null;
        state.impSelected = {};
        state.previewReady = false;
        document.getElementById('gov-lm-imp-preview-box').classList.add('d-none');
        if (exBox) exBox.classList.add('d-none');
        updateImpControlsState();

        if (!familyId) {
            ctrlSel.innerHTML = '<option value="">-- Select a Control Family first --</option>';
            ctrlSel.disabled = true;
            document.getElementById('gov-lm-imp-tbody').innerHTML = '<tr><td colspan="6" class="text-center text-muted py-3">Select a Control Family and Legacy Security Control above.</td></tr>';
            return;
        }
        ctrlSel.disabled = true;
        ctrlSel.innerHTML = '<option value="">Loading Legacy Security Controls in Family...</option>';

        fetch(API_URL + '?resource=legacy_security_controls&family_id=' + encodeURIComponent(familyId) + '&limit=100&offset=0', { credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (res) {
                var rows = (res && res.ok && Array.isArray(res.data)) ? res.data : [];
                state.impControlsInFamily = rows;
                ctrlSel.innerHTML = '<option value="">-- Select Legacy Security Control (' + rows.length + ' available) --</option>';
                if (!rows.length) {
                    ctrlSel.innerHTML = '<option value="">-- No Legacy Security Controls in this Family (add one in Tab 1 first) --</option>';
                    ctrlSel.disabled = true;
                    return;
                }
                rows.forEach(function (c) {
                    var o = document.createElement('option');
                    o.value = String(c.framework_control_id);
                    o.textContent = '#' + c.framework_control_id + (c.control_number ? (' [' + c.control_number + ']') : '') + ' — ' + c.short_name;
                    if (preselectFcId && Number(c.framework_control_id) === Number(preselectFcId)) {
                        o.selected = true;
                        state.impControlId = Number(c.framework_control_id);
                    }
                    ctrlSel.appendChild(o);
                });
                ctrlSel.disabled = false;
                if (state.impControlId) {
                    loadExistingAndCandidatesForImport();
                }
            });
    }

    function loadExistingAndCandidatesForImport() {
        var exBox = document.getElementById('gov-lm-imp-existing-box');
        var exList = document.getElementById('gov-lm-imp-existing-list');
        var exCnt = document.getElementById('gov-lm-imp-existing-cnt');
        if (!state.impControlId || !state.impFamilyId) {
            if (exBox) exBox.classList.add('d-none');
            return;
        }
        // Load currently linked measures for this Legacy Control
        fetch(API_URL + '?resource=legacy_control_measures&framework_control_id=' + encodeURIComponent(state.impControlId), { credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (res) {
                if (res && res.ok) {
                    var msrs = res.measures || [];
                    exCnt.textContent = msrs.length;
                    exList.innerHTML = msrs.length
                        ? msrs.map(function (m) { return '<span class="badge bg-secondary me-1 mb-1">' + esc(m.measure_code) + ' — ' + esc(m.measure_name) + '</span>'; }).join('')
                        : '<span class="text-muted">None linked yet.</span>';
                    exBox.classList.remove('d-none');
                }
            });
        loadMeasureCandidatesForImport();
    }

    function loadMeasureCandidatesForImport() {
        var tbody = document.getElementById('gov-lm-imp-tbody');
        if (!state.impControlId || !state.impFamilyId) {
            tbody.innerHTML = '<tr><td colspan="6" class="text-center text-muted py-3">Select a Control Family and Legacy Security Control above.</td></tr>';
            return;
        }
        var q = (document.getElementById('gov-lm-imp-search') || {}).value || '';
        var mf = (document.getElementById('gov-lm-imp-mfilter') || {}).value || 'not_in_control';
        tbody.innerHTML = '<tr><td colspan="6" class="text-center text-muted py-3">Loading Approved Control Measures...</td></tr>';

        fetch(API_URL + '?resource=legacy_measure_candidates'
            + '&family_id=' + encodeURIComponent(state.impFamilyId)
            + '&framework_control_id=' + encodeURIComponent(state.impControlId)
            + '&q=' + encodeURIComponent(q)
            + '&membership_filter=' + encodeURIComponent(mf)
            + '&limit=' + state.impLimit + '&offset=' + state.impOffset, { credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (res) {
                if (!res || !res.ok) {
                    tbody.innerHTML = '<tr><td colspan="6" class="text-danger text-center py-3">' + esc((res && res.error) || 'Failed to load measure candidates.') + '</td></tr>';
                    return;
                }
                state.impTotal = Number(res.total || 0);
                var rows = res.data || [];
                var pStart = state.impTotal ? (state.impOffset + 1) : 0;
                var pEnd = Math.min(state.impOffset + rows.length, state.impTotal);
                document.getElementById('gov-lm-imp-page-info').textContent = 'Showing ' + pStart + '–' + pEnd + ' of ' + state.impTotal + ' approved Control Measures';
                document.getElementById('gov-lm-imp-prev-btn').disabled = state.impOffset <= 0;
                document.getElementById('gov-lm-imp-next-btn').disabled = (state.impOffset + state.impLimit) >= state.impTotal;
                document.getElementById('gov-lm-imp-select-all').checked = false;

                if (!rows.length) {
                    tbody.innerHTML = '<tr><td colspan="6" class="text-center text-muted py-3">No matching approved Control Measures found.</td></tr>';
                    return;
                }
                tbody.innerHTML = rows.map(function (m) {
                    var disabled = m.in_target_control ? 'disabled' : '';
                    var checked = (!m.in_target_control && state.impSelected[m.id]) ? 'checked' : '';
                    var linkedHtml = (m.linked_legacy_controls || []).map(function (lc) {
                        return '<span class="badge bg-light text-dark border me-1">#' + esc(lc.framework_control_id) + '</span>';
                    }).join('') || '<span class="text-muted small">None</span>';
                    var already = m.in_target_control ? ' <span class="badge bg-secondary">Already Linked</span>' : '';
                    return '<tr class="' + (m.in_target_control ? 'table-light text-muted' : '') + '">'
                        + '<td class="text-center"><input type="checkbox" class="form-check-input gov-lm-imp-chk" value="' + m.id + '" data-code="' + esc(m.measure_code) + '" data-name="' + esc(m.measure_name) + '" ' + disabled + ' ' + checked + '></td>'
                        + '<td><strong>' + esc(m.measure_code) + '</strong></td>'
                        + '<td>' + esc(m.measure_name) + '</td>'
                        + '<td><span class="badge bg-light text-dark border">' + esc(m.measure_type || 'preventive') + '</span> <span class="badge bg-secondary">' + esc(m.default_criticality || 'normal') + '</span></td>'
                        + '<td>' + linkedHtml + already + '</td>'
                        + '<td class="text-center"><span class="badge bg-success">' + esc(m.lifecycle_status) + '</span></td>'
                        + '</tr>';
                }).join('');
            })
            .catch(function () {
                tbody.innerHTML = '<tr><td colspan="6" class="text-danger text-center py-3">Network error loading measure candidates.</td></tr>';
            });
    }

    function openImportMeasureModal(preFamId, preFcId) {
        ensureFamiliesLoaded(function () {
            state.impSelected = {};
            state.impOffset = 0;
            state.previewReady = false;
            var err = document.getElementById('gov-lm-imp-error');
            if (err) { err.classList.add('d-none'); err.textContent = ''; }
            document.getElementById('gov-lm-imp-preview-box').classList.add('d-none');
            var famSel = document.getElementById('gov-lm-imp-family');
            if (famSel && preFamId) {
                famSel.value = String(preFamId);
                state.impFamilyId = Number(preFamId);
            } else if (famSel && famSel.value) {
                state.impFamilyId = Number(famSel.value);
            } else {
                state.impFamilyId = null;
            }
            bootstrap.Modal.getOrCreateInstance(document.getElementById('gov-lm-import-modal')).show();
            loadControlsForImportFamily(state.impFamilyId, preFcId || null);
        });
    }

    document.addEventListener('click', function (e) {
        var selBtn = e.target.closest('.gov-lm-select-btn');
        if (selBtn) { openControlMeasures(selBtn.getAttribute('data-fcid'), true); return; }

        var rowImp = e.target.closest('.gov-lm-row-import-btn');
        if (rowImp) {
            openImportMeasureModal(Number(rowImp.getAttribute('data-fid')), Number(rowImp.getAttribute('data-fcid')));
            return;
        }

        var remBtn = e.target.closest('.gov-lm-rem-msr-btn');
        if (remBtn) {
            state.removeTarget = {
                fcid: Number(remBtn.getAttribute('data-fcid')),
                mid: Number(remBtn.getAttribute('data-mid'))
            };
            document.getElementById('gov-lm-rem-ctrl-label').textContent = remBtn.getAttribute('data-clabel');
            document.getElementById('gov-lm-rem-msr-label').textContent = remBtn.getAttribute('data-mlabel');
            document.getElementById('gov-lm-rem-reason').value = '';
            var rErr = document.getElementById('gov-lm-rem-error');
            if (rErr) { rErr.classList.add('d-none'); rErr.textContent = ''; }
            bootstrap.Modal.getOrCreateInstance(document.getElementById('gov-lm-remove-msr-modal')).show();
            return;
        }

        var jumpFam = e.target.closest('.gov-lm-jump-fam');
        if (jumpFam && typeof window.govOpenControlFamilyTab === 'function') {
            window.govOpenControlFamilyTab(Number(jumpFam.getAttribute('data-fid')));
        }
    });

    var openImpBtn = document.getElementById('gov-lm-open-import-btn');
    if (openImpBtn) openImpBtn.addEventListener('click', function () {
        var preFam = (state.activeControl && state.activeControl.families && state.activeControl.families.length)
            ? state.activeControl.families[0].id : null;
        openImportMeasureModal(preFam, state.activeControlId);
    });

    var detImpBtn = document.getElementById('gov-lm-detail-import-btn');
    if (detImpBtn) detImpBtn.addEventListener('click', function () {
        var preFam = (state.activeControl && state.activeControl.families && state.activeControl.families.length)
            ? state.activeControl.families[0].id : null;
        openImportMeasureModal(preFam, state.activeControlId);
    });

    var detClose = document.getElementById('gov-lm-detail-close-btn');
    if (detClose) detClose.addEventListener('click', closeControlMeasures);

    var impFamSel = document.getElementById('gov-lm-imp-family');
    if (impFamSel) impFamSel.addEventListener('change', function () {
        state.impFamilyId = Number(impFamSel.value) || null;
        loadControlsForImportFamily(state.impFamilyId, null);
    });

    var impCtrlSel = document.getElementById('gov-lm-imp-control');
    if (impCtrlSel) impCtrlSel.addEventListener('change', function () {
        state.impControlId = Number(impCtrlSel.value) || null;
        state.impSelected = {};
        state.impOffset = 0;
        state.previewReady = false;
        document.getElementById('gov-lm-imp-preview-box').classList.add('d-none');
        updateImpControlsState();
        loadExistingAndCandidatesForImport();
    });

    document.addEventListener('change', function (e) {
        if (e.target && e.target.classList.contains('gov-lm-imp-chk')) {
            if (e.target.checked) {
                state.impSelected[e.target.value] = {
                    measure_code: e.target.getAttribute('data-code') || '',
                    measure_name: e.target.getAttribute('data-name') || ''
                };
            } else {
                delete state.impSelected[e.target.value];
            }
            state.previewReady = false;
            document.getElementById('gov-lm-imp-preview-box').classList.add('d-none');
            updateImpControlsState();
        }
        if (e.target && e.target.id === 'gov-lm-imp-select-all') {
            var ch = e.target.checked;
            document.querySelectorAll('.gov-lm-imp-chk:not(:disabled)').forEach(function (chk) {
                chk.checked = ch;
                if (ch) {
                    state.impSelected[chk.value] = {
                        measure_code: chk.getAttribute('data-code') || '',
                        measure_name: chk.getAttribute('data-name') || ''
                    };
                } else {
                    delete state.impSelected[chk.value];
                }
            });
            state.previewReady = false;
            document.getElementById('gov-lm-imp-preview-box').classList.add('d-none');
            updateImpControlsState();
        }
    });

    var previewBtn = document.getElementById('gov-lm-imp-preview-btn');
    if (previewBtn) previewBtn.addEventListener('click', renderImportPreview);

    var confirmBtn = document.getElementById('gov-lm-imp-confirm-btn');
    if (confirmBtn) {
        confirmBtn.addEventListener('click', function () {
            var ids = Object.keys(state.impSelected);
            if (!ids.length || !state.impFamilyId || !state.impControlId) return;
            var fd = new FormData();
            fd.append('csrf_token', LM_CSRF);
            fd.append('action', 'import_measures_to_legacy_control');
            fd.append('family_id', String(state.impFamilyId));
            fd.append('framework_control_id', String(state.impControlId));
            ids.forEach(function (id) { fd.append('measure_ids[]', id); });

            fetch(API_URL, { method: 'POST', body: fd, credentials: 'same-origin' })
                .then(function (r) { return r.json(); })
                .then(function (res) {
                    if (res && res.ok) {
                        bootstrap.Modal.getOrCreateInstance(document.getElementById('gov-lm-import-modal')).hide();
                        var aCnt = (res.data && res.data.added) ? res.data.added.length : 0;
                        var sCnt = (res.data && res.data.already_present) ? res.data.already_present.length : 0;
                        showBanner('success', 'Imported ' + aCnt + ' Control Measure(s) into Legacy Security Control #' + state.impControlId + (sCnt ? (' (' + sCnt + ' already mapped).') : '.'));
                        loadLegacyControls();
                        openControlMeasures(state.impControlId);
                    } else {
                        var err = document.getElementById('gov-lm-imp-error');
                        err.textContent = (res && res.error) || 'Import failed.';
                        err.classList.remove('d-none');
                    }
                });
        });
    }

    var remConfirm = document.getElementById('gov-lm-rem-confirm-btn');
    if (remConfirm) {
        remConfirm.addEventListener('click', function () {
            if (!state.removeTarget) return;
            var fd = new FormData();
            fd.append('csrf_token', LM_CSRF);
            fd.append('action', 'remove_measure_from_legacy_control');
            fd.append('framework_control_id', String(state.removeTarget.fcid));
            fd.append('measure_id', String(state.removeTarget.mid));
            fd.append('reason', (document.getElementById('gov-lm-rem-reason') || {}).value || '');
            fetch(API_URL, { method: 'POST', body: fd, credentials: 'same-origin' })
                .then(function (r) { return r.json(); })
                .then(function (res) {
                    if (res && res.ok) {
                        bootstrap.Modal.getOrCreateInstance(document.getElementById('gov-lm-remove-msr-modal')).hide();
                        showBanner('success', 'Control Measure association removed (measure catalog and legacy source preserved).');
                        loadLegacyControls();
                        openControlMeasures(state.removeTarget.fcid);
                    } else {
                        var err = document.getElementById('gov-lm-rem-error');
                        err.textContent = (res && res.error) || 'Failed to remove association.';
                        err.classList.remove('d-none');
                    }
                });
        });
    }

    var tSearch = null;
    var sEl = document.getElementById('gov-lm-search');
    if (sEl) sEl.addEventListener('input', function () { clearTimeout(tSearch); tSearch = setTimeout(function () { state.offset = 0; loadLegacyControls(); }, 300); });
    var fEl = document.getElementById('gov-lm-family-filter');
    if (fEl) fEl.addEventListener('change', function () { state.offset = 0; loadLegacyControls(); });
    var fwEl = document.getElementById('gov-lm-framework-filter');
    if (fwEl) fwEl.addEventListener('change', function () { state.offset = 0; loadLegacyControls(); });
    var rBtn = document.getElementById('gov-lm-refresh-btn');
    if (rBtn) rBtn.addEventListener('click', loadLegacyControls);
    var pBtn = document.getElementById('gov-lm-prev-btn');
    if (pBtn) pBtn.addEventListener('click', function () { state.offset = Math.max(0, state.offset - state.limit); loadLegacyControls(); });
    var nBtn = document.getElementById('gov-lm-next-btn');
    if (nBtn) nBtn.addEventListener('click', function () { state.offset += state.limit; loadLegacyControls(); });

    var tImp = null;
    var impS = document.getElementById('gov-lm-imp-search');
    if (impS) impS.addEventListener('input', function () { clearTimeout(tImp); tImp = setTimeout(function () { state.impOffset = 0; loadMeasureCandidatesForImport(); }, 300); });
    var impMf = document.getElementById('gov-lm-imp-mfilter');
    if (impMf) impMf.addEventListener('change', function () { state.impOffset = 0; loadMeasureCandidatesForImport(); });
    var impPrev = document.getElementById('gov-lm-imp-prev-btn');
    if (impPrev) impPrev.addEventListener('click', function () { state.impOffset = Math.max(0, state.impOffset - state.impLimit); loadMeasureCandidatesForImport(); });
    var impNext = document.getElementById('gov-lm-imp-next-btn');
    if (impNext) impNext.addEventListener('click', function () { state.impOffset += state.impLimit; loadMeasureCandidatesForImport(); });

    window.govOpenLegacyManageTab = function (familyId, fcId) {
        var tabLink = document.querySelector('a[data-bs-target="#controls-list-view"]');
        if (tabLink) bootstrap.Tab.getOrCreateInstance(tabLink).show();
        if (familyId) {
            var fSel = document.getElementById('gov-lm-family-filter');
            if (fSel) fSel.value = String(familyId);
        }
        loadLegacyControls();
        if (fcId) openControlMeasures(fcId);
    };

    var lmTabLink = document.querySelector('a[data-bs-target="#controls-list-view"]');
    if (lmTabLink) {
        lmTabLink.addEventListener('shown.bs.tab', function () {
            loadLegacyControls();
        });
    }
})();
</script>
