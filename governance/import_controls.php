<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

// Render the header and sidebar
require_once(realpath(__DIR__ . '/../includes/renderutils.php'));
render_header_and_sidebar(['blockUI', 'CUSTOM:common.js'], ['check_governance' => true]);

// Include required functions file
require_once(realpath(__DIR__ . '/../includes/permissions.php'));
require_once(realpath(__DIR__ . '/../includes/governance.php'));
require_once(realpath(__DIR__ . '/../includes/functions.php'));

// Check if user has permission to add controls
if (empty($_SESSION['add_new_controls'])) {
    set_alert(true, "bad", $lang['NoAddControlPermission']);
    refresh("index.php");
}

// Include Composer autoload for PhpSpreadsheet
$vendor_autoload = realpath(__DIR__ . '/../vendor/autoload.php');
if (file_exists($vendor_autoload)) {
    require_once($vendor_autoload);
}

use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date;

// Process file upload and import
if (isset($_POST['import_controls']) && isset($_FILES['excel_file'])) {
    // LEG-P2-04 (LEG-DEC-06): Lock legacy direct Excel import behind Read-Only Guard
    require_once(realpath(__DIR__ . '/../includes/cm/CmLegacyControlReadOnlyGuard.php'));
    $guardDb = db_open();
    try {
        \Cm\CmLegacyControlReadOnlyGuard::assertLegacyMutable(
            $guardDb,
            null,
            (int) ($_SESSION['uid'] ?? 0),
            'POST /governance/import_controls.php',
            'LEGACY_IMPORT'
        );
    } catch (\Cm\CmAuthorizationException $e) {
        db_close($guardDb);
        set_alert(true, "bad", $e->getMessage());
        refresh("index.php");
    }
    db_close($guardDb);
    
    $file = $_FILES['excel_file'];
    
    // Validate file upload
    if ($file['error'] !== UPLOAD_ERR_OK) {
        set_alert(true, "bad", "Error uploading file: " . $file['error']);
        refresh();
    }
    
    // Validate file extension
    $file_extension = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
    if (!in_array($file_extension, ['xlsx', 'xls', 'csv'])) {
        set_alert(true, "bad", "Invalid file format. Please upload .xlsx, .xls, or .csv file.");
        refresh();
    }
    
    try {
        // Load the Excel file
        $spreadsheet = IOFactory::load($file['tmp_name']);
        $worksheet = $spreadsheet->getActiveSheet();
        $rows = $worksheet->toArray();
        
        // Remove header row
        $header = array_shift($rows);
        
        // Remove description row if exists
        if (count($rows) > 0 && stripos($rows[0][0], 'tên ngắn') !== false) {
            array_shift($rows);
        }
        
        // Statistics
        $imported = 0;
        $skipped = 0;
        $errors = [];
        
        // Start transaction
        $db = db_open();
        $db->beginTransaction();
        
        foreach ($rows as $row_num => $row) {
            $row_number = $row_num + 3; // Actual row in Excel (header + description + 0-index)
            
            // Skip empty rows
            if (empty($row[0])) {
                continue;
            }
            
            // Map Excel columns to control array
            $control = [
                'short_name' => trim($row[0] ?? ''),
                'long_name' => trim($row[1] ?? ''),
                'description' => trim($row[2] ?? ''),
                'supplemental_guidance' => trim($row[3] ?? ''),
                'control_owner' => parseOwner($row[4] ?? '', $db),
                'control_class' => parseDropdownValue($row[5] ?? '', 'control_class', $db),
                'control_phase' => parseDropdownValue($row[6] ?? '', 'control_phase', $db),
                'control_number' => trim($row[7] ?? ''),
                'control_current_maturity' => parseMaturity($row[8] ?? ''),
                'control_desired_maturity' => parseMaturity($row[9] ?? ''),
                'control_priority' => parseDropdownValue($row[10] ?? '', 'control_priority', $db),
                'family' => parseDropdownValue($row[11] ?? '', 'family', $db),
                'control_type' => parseControlType($row[12] ?? ''),
                'control_status' => parseControlStatus($row[13] ?? ''),
                'mitigation_percent' => parsePercent($row[14] ?? ''),
            ];
            
            // Framework mappings
            $framework_mappings = parseFrameworkMappings($row[15] ?? '');
            
            // Asset mappings
            $asset_mappings = parseAssetMappings($row[16] ?? '');
            
            // Validate required fields
            if (empty($control['short_name'])) {
                $errors[] = "Row $row_number: short_name is required";
                $skipped++;
                continue;
            }
            
            // Check if control already exists
            $stmt = $db->prepare("SELECT id FROM framework_controls WHERE short_name = :short_name");
            $stmt->bindParam(':short_name', $control['short_name']);
            $stmt->execute();
            if ($stmt->fetch()) {
                $errors[] = "Row $row_number: Control '{$control['short_name']}' already exists";
                $skipped++;
                continue;
            }
            
            try {
                // Insert control
                $stmt = $db->prepare("
                    INSERT INTO framework_controls (
                        short_name, long_name, description, supplemental_guidance,
                        control_owner, control_class, control_phase, control_number,
                        control_maturity, desired_maturity, control_priority, family,
                        mitigation_percent, control_status
                    ) VALUES (
                        :short_name, :long_name, :description, :supplemental_guidance,
                        :control_owner, :control_class, :control_phase, :control_number,
                        :control_current_maturity, :control_desired_maturity, :control_priority, :family,
                        :mitigation_percent, :control_status
                    )
                ");
                
                $stmt->bindParam(':short_name', $control['short_name']);
                $stmt->bindParam(':long_name', $control['long_name']);
                $stmt->bindParam(':description', $control['description']);
                $stmt->bindParam(':supplemental_guidance', $control['supplemental_guidance']);
                $stmt->bindParam(':control_owner', $control['control_owner']);
                $stmt->bindParam(':control_class', $control['control_class']);
                $stmt->bindParam(':control_phase', $control['control_phase']);
                $stmt->bindParam(':control_number', $control['control_number']);
                $stmt->bindParam(':control_current_maturity', $control['control_current_maturity']);
                $stmt->bindParam(':control_desired_maturity', $control['control_desired_maturity']);
                $stmt->bindParam(':control_priority', $control['control_priority']);
                $stmt->bindParam(':family', $control['family']);
                $stmt->bindParam(':mitigation_percent', $control['mitigation_percent']);
                $stmt->bindParam(':control_status', $control['control_status']);
                
                $stmt->execute();
                $control_id = $db->lastInsertId();
                
                // Insert control types
                if (!empty($control['control_type'])) {
                    foreach ($control['control_type'] as $type_id) {
                        $stmt = $db->prepare("INSERT INTO framework_control_type_mappings (control_id, control_type_id) VALUES (:control_id, :type_id)");
                        $stmt->bindParam(':control_id', $control_id, PDO::PARAM_INT);
                        $stmt->bindParam(':type_id', $type_id, PDO::PARAM_INT);
                        $stmt->execute();
                    }
                }
                
                // Insert framework mappings
                if (!empty($framework_mappings)) {
                    foreach ($framework_mappings as $mapping) {
                        $stmt = $db->prepare("INSERT INTO framework_control_mappings (control_id, framework, reference_name) VALUES (:control_id, :framework_id, :reference_name)");
                        $stmt->bindParam(':control_id', $control_id, PDO::PARAM_INT);
                        $stmt->bindParam(':framework_id', $mapping['framework_id'], PDO::PARAM_INT);
                        $stmt->bindParam(':reference_name', $mapping['reference_name']);
                        $stmt->execute();
                    }
                }
                
                // Insert asset mappings
                if (!empty($asset_mappings)) {
                    foreach ($asset_mappings as $mapping) {
                        $stmt = $db->prepare("INSERT INTO framework_control_to_assets (control_id, asset_id, control_maturity) VALUES (:control_id, :asset_id, :maturity)");
                        $stmt->bindParam(':control_id', $control_id, PDO::PARAM_INT);
                        $stmt->bindParam(':asset_id', $mapping['asset_id'], PDO::PARAM_INT);
                        $stmt->bindParam(':maturity', $mapping['maturity'], PDO::PARAM_INT);
                        $stmt->execute();
                    }
                }
                
                $imported++;
                
            } catch (Exception $e) {
                $errors[] = "Row $row_number: " . $e->getMessage();
                $skipped++;
            }
        }
        
        // Commit transaction
        $db->commit();
        db_close($db);
        
        // Show results
        $message = "Import completed: $imported controls imported, $skipped skipped.";
        if (!empty($errors)) {
            $message .= "<br><br><strong>Errors:</strong><br>" . implode("<br>", array_slice($errors, 0, 10));
            if (count($errors) > 10) {
                $message .= "<br>... and " . (count($errors) - 10) . " more errors.";
            }
        }
        
        set_alert(true, $imported > 0 ? "good" : "bad", $message);
        refresh("index.php");
        
    } catch (Exception $e) {
        if (isset($db) && $db->inTransaction()) {
            $db->rollBack();
        }
        set_alert(true, "bad", "Error processing file: " . $e->getMessage());
        refresh();
    }
}

/**
 * Parse owner field (can be ID or username)
 */
function parseOwner($value, $db) {
    if (empty($value)) return 0;
    
    // If numeric, assume it's user ID
    if (is_numeric($value)) {
        return (int)$value;
    }
    
    // Otherwise, lookup by username
    $stmt = $db->prepare("SELECT value FROM user WHERE username = :username LIMIT 1");
    $stmt->bindParam(':username', $value);
    $stmt->execute();
    $result = $stmt->fetch(PDO::FETCH_ASSOC);
    
    return $result ? (int)$result['value'] : 0;
}

/**
 * Parse dropdown value (can be ID or name)
 */
function parseDropdownValue($value, $table, $db) {
    if (empty($value)) return 0;
    
    // If numeric, assume it's ID
    if (is_numeric($value)) {
        return (int)$value;
    }
    
    // Otherwise, lookup by name
    $stmt = $db->prepare("SELECT value FROM `$table` WHERE name = :name LIMIT 1");
    $stmt->bindParam(':name', $value);
    $stmt->execute();
    $result = $stmt->fetch(PDO::FETCH_ASSOC);
    
    return $result ? (int)$result['value'] : 0;
}

/**
 * Parse maturity value
 */
function parseMaturity($value) {
    if (empty($value)) return get_setting("default_current_maturity", 0);
    return (int)$value;
}

/**
 * Parse control type (can be single or multiple IDs separated by |)
 */
function parseControlType($value) {
    if (empty($value)) return [1];
    
    $types = explode('|', $value);
    $result = [];
    
    foreach ($types as $type) {
        $type = trim($type);
        if (is_numeric($type)) {
            $result[] = (int)$type;
        }
    }
    
    return empty($result) ? [1] : $result;
}

/**
 * Parse control status
 */
function parseControlStatus($value) {
    if ($value === '' || $value === null) return 1;
    return (int)$value;
}

/**
 * Parse percent value
 */
function parsePercent($value) {
    if (empty($value)) return 0;
    $percent = (int)$value;
    return max(0, min(100, $percent));
}

/**
 * Parse framework mappings (format: FrameworkID:ReferenceName|FrameworkID:ReferenceName)
 */
function parseFrameworkMappings($value) {
    if (empty($value)) return [];
    
    $mappings = [];
    $parts = explode('|', $value);
    
    foreach ($parts as $part) {
        $part = trim($part);
        if (strpos($part, ':') !== false) {
            list($framework_id, $reference_name) = explode(':', $part, 2);
            $framework_id = (int)trim($framework_id);
            $reference_name = trim($reference_name);
            
            if ($framework_id > 0 && !empty($reference_name)) {
                $mappings[] = [
                    'framework_id' => $framework_id,
                    'reference_name' => $reference_name
                ];
            }
        }
    }
    
    return $mappings;
}

/**
 * Parse asset mappings (format: MaturityID:AssetID|MaturityID:AssetID)
 */
function parseAssetMappings($value) {
    if (empty($value)) return [];
    
    $mappings = [];
    $parts = explode('|', $value);
    
    foreach ($parts as $part) {
        $part = trim($part);
        if (strpos($part, ':') !== false) {
            list($maturity, $asset_id) = explode(':', $part, 2);
            $maturity = (int)trim($maturity);
            $asset_id = (int)trim($asset_id);
            
            if ($maturity > 0 && $asset_id > 0) {
                $mappings[] = [
                    'maturity' => $maturity,
                    'asset_id' => $asset_id
                ];
            }
        }
    }
    
    return $mappings;
}

?>

<?php
require_once(realpath(__DIR__ . '/../includes/csrf.php'));
require_once(realpath(__DIR__ . '/../includes/cm/CmImportV2FeatureGate.php'));
$cmV2CsrfToken = generate_csrf_token();
$cmV2GateDb = db_open();
$cmImportV2Gate = \Cm\CmImportV2FeatureGate::evaluate($cmV2GateDb);
db_close($cmV2GateDb);
?>
<meta name="csrf-token" content="<?= $escaper->escapeHtml($cmV2CsrfToken); ?>">
<div class="row">
    <div class="col-12 mt-2">
        <?php if (empty($cmImportV2Gate['enabled'])) { ?>
        <div class="card mb-3 border-secondary" id="cmImportV2DisabledNotice">
            <div class="card-header d-flex justify-content-between align-items-center">
                <h4 class="mb-0"><?= $escaper->escapeHtml($lang['ImportControls'] ?? 'Control Management — Import V2'); ?></h4>
                <span class="badge bg-secondary">Import V2 · Disabled</span>
            </div>
            <div class="card-body">
                <div class="alert alert-secondary mb-0" role="alert">
                    <strong>Import V2 Unavailable:</strong>
                    <?= $escaper->escapeHtml((string) ($cmImportV2Gate['message'] ?? 'Control Management Import V2 is currently disabled.')); ?>
                    (<code><?= $escaper->escapeHtml((string) ($cmImportV2Gate['error_code'] ?? 'CM_IMPORT_V2_DISABLED')); ?></code>).
                    Required schema and governance gates must be approved before activation.
                </div>
            </div>
        </div>
        <?php } else { ?>
        <div class="card mb-3">
            <div class="card-header d-flex justify-content-between align-items-center">
                <h4 class="mb-0"><?= $escaper->escapeHtml($lang['ImportControls'] ?? 'Control Management — Import V2'); ?></h4>
                <span class="badge bg-primary">Import V2 · Control Code V2</span>
            </div>
            <div class="card-body">
                <ul class="nav nav-tabs mb-3" id="cmImportV2Tabs" role="tablist">
                    <li class="nav-item" role="presentation"><button class="nav-link active" data-bs-toggle="tab" data-bs-target="#tab-v2-external" type="button">1. External File Import (CF / SC / New CM)</button></li>
                    <li class="nav-item" role="presentation"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#tab-v2-sc-picker" type="button">2. Control Family &rarr; Security Control Picker</button></li>
                    <li class="nav-item" role="presentation"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#tab-v2-legacy-bind" type="button">3. Security Control &rarr; Legacy Measure Picker</button></li>
                    <li class="nav-item" role="presentation"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#tab-v2-history" type="button">4. Import History &amp; Batch Audit</button></li>
                </ul>
                <div class="tab-content">
                    <div class="tab-pane fade show active" id="tab-v2-external">
                        <div class="alert alert-info py-2">
                            <strong>Control Code V2:</strong> Control Family (<code>CF-001</code>) &rarr; Security Control (<code>{TEAM_PREFIX}-0001</code>, ví dụ <code>SECOPS-0001</code>, <code>draft</code>) &rarr; New Control Measure (<code>CM-0001</code>, <code>draft</code>). Preview performs zero DB writes; changed sources require manual AUTH-03 conflict resolution.<br>
                            <strong>Required Columns (Flat Excel/CSV):</strong> <code>Control Family</code>, <code>Security Control Name</code>, <code>Security Control ID</code> (Team Prefix, vd: <code>SECOPS</code>), <code>Control Measure</code>, <code>Control Measure (EN)</code>.
                        </div>
                        <div class="row g-3 mb-3">
                            <div class="col-md-6">
                                <label class="form-label fw-bold">Upload Excel / CSV File (<code>.xlsx</code>, <code>.xls</code>, <code>.csv</code> &le; 5 MB)</label>
                                <input type="file" id="cmV2FileInput" class="form-control form-control-sm" accept=".xlsx,.xls,.csv">
                            </div>
                            <div class="col-md-6">
                                <label class="form-label fw-bold">Or Paste JSON Import Payload</label>
                                <textarea id="cmV2JsonPayload" class="form-control font-monospace form-control-sm" rows="3" placeholder='{"import_mode":"FULL_HIERARCHY","source_system":"EXCEL_V2","control_families":[],"security_controls":[],"control_measures":[]}'></textarea>
                            </div>
                        </div>
                        <div class="d-flex gap-2 mb-3">
                            <button type="button" id="btnCmV2Preview" class="btn btn-outline-primary btn-sm">Read-Only Preview</button>
                            <button type="button" id="btnCmV2Commit" class="btn btn-primary btn-sm">Commit Import Batch</button>
                            <button type="button" id="btnCmV2FinalizeStaged" class="btn btn-success btn-sm d-none">Finalize Staged Batch #<span id="cmV2StagedBatchId"></span></button>
                        </div>
                        <div id="cmV2ConflictDrawer" class="card border-warning mb-3 d-none">
                            <div class="card-header bg-warning bg-opacity-25 fw-bold">AUTH-03 Conflict Diff &amp; Manual Resolution</div>
                            <div class="card-body p-2"><table class="table table-sm table-bordered mb-0" id="cmV2ConflictTable"><thead><tr><th>Entity / External ID</th><th>Existing Values</th><th>Incoming Values</th><th>Disposition &amp; Reason</th><th>Action</th></tr></thead><tbody></tbody></table></div>
                        </div>
                        <div id="cmV2StatusBanner" class="alert d-none py-2 mb-2" role="alert"></div>
                        <div id="cmV2ErrorBox" class="alert alert-danger d-none py-2 mb-2 small" style="max-height:220px;overflow:auto;"></div>
                        <pre id="cmV2PreviewOutput" class="bg-light p-2 border rounded small" style="max-height:260px;overflow:auto;">Ready for Preview.</pre>
                    </div>
                    <div class="tab-pane fade" id="tab-v2-sc-picker">
                        <div class="row g-2 mb-2">
                            <div class="col-md-3"><input type="number" id="cmV2PickerFamilyId" class="form-control form-control-sm" placeholder="Target Control Family ID"></div>
                            <div class="col-md-5"><input type="text" id="cmV2PickerScSearch" class="form-control form-control-sm" placeholder="Search eligible Security Controls (excludes Enterprise &amp; Legacy)"></div>
                            <div class="col-md-4"><button type="button" id="btnCmV2LoadSc" class="btn btn-outline-primary btn-sm">Load Eligible SCs</button> <button type="button" id="btnCmV2LinkSc" class="btn btn-primary btn-sm">Link Selected SCs</button></div>
                        </div>
                        <table class="table table-sm table-bordered" id="cmV2ScPickerTable"><thead><tr><th>Select</th><th>SC Code</th><th>Title</th><th>Status</th><th>Linked</th></tr></thead><tbody></tbody></table>
                    </div>
                    <div class="tab-pane fade" id="tab-v2-legacy-bind">
                        <div class="row g-2 mb-2">
                            <div class="col-md-3"><input type="number" id="cmV2LegacyTargetScId" class="form-control form-control-sm" placeholder="Target Security Control ID"></div>
                            <div class="col-md-5"><input type="text" id="cmV2LegacySearch" class="form-control form-control-sm" placeholder="Search 1,803+ Legacy Control source records"></div>
                            <div class="col-md-4"><button type="button" id="btnCmV2LoadLegacy" class="btn btn-outline-primary btn-sm">Load Legacy Source</button> <button type="button" id="btnCmV2BindLegacy" class="btn btn-primary btn-sm">Bind Eligible Selected</button></div>
                        </div>
                        <table class="table table-sm table-bordered" id="cmV2LegacyPickerTable"><thead><tr><th>Select</th><th>Legacy ID / Code</th><th>Short Name</th><th>Classification / Status</th><th>Eligibility</th></tr></thead><tbody></tbody></table>
                    </div>
                    <div class="tab-pane fade" id="tab-v2-history">
                        <button type="button" id="btnCmV2LoadBatches" class="btn btn-outline-secondary btn-sm mb-2">Refresh Batch History</button>
                        <pre id="cmV2BatchHistory" class="bg-light p-2 border rounded small" style="max-height:260px;overflow:auto;">Click Refresh to load cm_import_batches.</pre>
                    </div>
                </div>
            </div>
        </div>
        <script>
        (function(){
            const apiUrl = '../control-management/api/index.php';
            const csrf = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
            let stagedBatchId = null;
            let stagedPreviewToken = null;
            let lastPreviewToken = null;
            let lastPreviewProof = null;

            async function parseApiResponse(res) {
                const text = await res.text();
                try {
                    return JSON.parse(text);
                } catch (_) {
                    return { ok: false, http_status: res.status, error: 'HTTP ' + res.status + ' non-JSON response: ' + (text ? text.slice(0, 300) : '(empty body)') };
                }
            }
            async function postJson(action, body) {
                const payload = Object.assign({action: action}, body || {});
                const res = await fetch(apiUrl, {
                    method: 'POST',
                    headers: {'Content-Type': 'application/json', 'X-CSRF-Token': csrf},
                    body: JSON.stringify(payload)
                });
                return await parseApiResponse(res);
            }
            async function postFileOrJson(action, extraFields) {
                const fileInput = document.getElementById('cmV2FileInput');
                if (fileInput && fileInput.files && fileInput.files.length > 0) {
                    const fd = new FormData();
                    fd.append('action', action);
                    fd.append('csrf_token', csrf);
                    fd.append('import_file', fileInput.files[0]);
                    if (extraFields) { Object.entries(extraFields).forEach(([k,v]) => { if (v !== null && v !== undefined) fd.append(k, String(v)); }); }
                    const res = await fetch(apiUrl, {method: 'POST', headers: {'X-CSRF-Token': csrf}, body: fd});
                    return await parseApiResponse(res);
                }
                const body = JSON.parse(document.getElementById('cmV2JsonPayload').value || '{}');
                return await postJson(action, Object.assign(body, extraFields || {}));
            }
            function makeCell(text) {
                const td = document.createElement('td');
                td.textContent = text === null || text === undefined ? '' : String(text);
                return td;
            }
            function renderConflicts(data) {
                const drawer = document.getElementById('cmV2ConflictDrawer');
                const tbody = document.querySelector('#cmV2ConflictTable tbody');
                if (!drawer || !tbody) return;
                tbody.textContent = '';
                const conflicts = (data?.items || []).filter(i => i.operation_type === 'CONFLICT');
                if (!conflicts.length || !data?.batch_id) { drawer.classList.add('d-none'); return; }
                stagedBatchId = data.batch_id;
                stagedPreviewToken = data.preview_token || null;
                document.getElementById('cmV2StagedBatchId').textContent = String(stagedBatchId);
                document.getElementById('btnCmV2FinalizeStaged').classList.remove('d-none');
                drawer.classList.remove('d-none');
                conflicts.forEach((c) => {
                    const itemId = Number(c.item_id || 0);
                    const tr = document.createElement('tr');

                    const tdId = document.createElement('td');
                    tdId.appendChild(document.createTextNode(String(c.entity_type || '')));
                    tdId.appendChild(document.createElement('br'));
                    const codeEl = document.createElement('code');
                    codeEl.textContent = String(c.external_source_id || '');
                    tdId.appendChild(codeEl);
                    tr.appendChild(tdId);

                    const tdExist = document.createElement('td');
                    const preExist = document.createElement('pre');
                    preExist.className = 'small mb-0';
                    preExist.textContent = JSON.stringify(c.existing_data || {}, null, 1);
                    tdExist.appendChild(preExist);
                    tr.appendChild(tdExist);

                    const tdInc = document.createElement('td');
                    const preInc = document.createElement('pre');
                    preInc.className = 'small mb-0';
                    preInc.textContent = JSON.stringify(c.incoming_data || {}, null, 1);
                    tdInc.appendChild(preInc);
                    tr.appendChild(tdInc);

                    const tdCtrl = document.createElement('td');
                    const sel = document.createElement('select');
                    sel.className = 'form-select form-select-sm mb-1 cm-res-sel';
                    ['KEEP_EXISTING', 'SKIP_ITEM', 'ACCEPT_SOURCE_CHANGES', 'CANCEL_BATCH'].forEach((optVal) => {
                        const opt = document.createElement('option');
                        opt.value = optVal;
                        opt.textContent = optVal;
                        sel.appendChild(opt);
                    });
                    const inp = document.createElement('input');
                    inp.type = 'text';
                    inp.className = 'form-control form-control-sm cm-res-reason';
                    inp.placeholder = 'Reason (required for ACCEPT)';
                    tdCtrl.appendChild(sel);
                    tdCtrl.appendChild(inp);
                    tr.appendChild(tdCtrl);

                    const tdAct = document.createElement('td');
                    const btn = document.createElement('button');
                    btn.type = 'button';
                    btn.className = 'btn btn-sm btn-warning cm-res-btn';
                    btn.textContent = 'Resolve';
                    btn.addEventListener('click', async () => {
                        const r = await postJson('cm_import_resolve_conflict', {
                            batch_id: stagedBatchId, item_id: itemId,
                            resolution: sel.value,
                            expected_row_version: c.expected_catalog_row_version,
                            resolution_reason: inp.value,
                            source_data: c.incoming_data || {}
                        });
                        document.getElementById('cmV2PreviewOutput').textContent = JSON.stringify(r, null, 2);
                    });
                    tdAct.appendChild(btn);
                    tr.appendChild(tdAct);

                    tbody.appendChild(tr);
                });
            }
            const out = document.getElementById('cmV2PreviewOutput');
            const banner = document.getElementById('cmV2StatusBanner');
            const errBox = document.getElementById('cmV2ErrorBox');
            function showBanner(kind, text) {
                if (!banner) return;
                banner.className = 'alert alert-' + kind + ' py-2 mb-2';
                banner.textContent = text;
            }
            function renderErrorBox(items) {
                if (!errBox) return;
                const errs = (Array.isArray(items) ? items : []).filter(i => i.operation_type === 'ERROR');
                if (!errs.length) {
                    errBox.classList.add('d-none');
                    errBox.textContent = '';
                    return;
                }
                errBox.classList.remove('d-none');
                errBox.textContent = '';
                const title = document.createElement('div');
                title.className = 'fw-bold mb-1';
                title.textContent = 'Danh sách dòng lỗi (' + errs.length + ' dòng, hiển thị tối đa 50 dòng đầu):';
                errBox.appendChild(title);
                const ul = document.createElement('ul');
                ul.className = 'mb-0 ps-3';
                errs.slice(0, 50).forEach(e => {
                    const li = document.createElement('li');
                    li.textContent = '[' + (e.sheet_name || '?') + ' - Row ' + (e.row_number || '?') + ' | ' + (e.error_code || 'ERROR') + '] ' + (e.error_message || '');
                    ul.appendChild(li);
                });
                errBox.appendChild(ul);
            }
            function setActionButtonsDisabled(disabled) {
                ['btnCmV2Preview', 'btnCmV2Commit', 'btnCmV2FinalizeStaged'].forEach(id => {
                    const el = document.getElementById(id);
                    if (el) el.disabled = disabled;
                });
            }
            document.getElementById('btnCmV2Preview')?.addEventListener('click', async () => {
                setActionButtonsDisabled(true);
                showBanner('info', 'Đang phân tích file (Read-Only Preview)... vui lòng chờ.');
                out.textContent = 'Processing Read-Only Preview...';
                try {
                    const r = await postFileOrJson('cm_import_preview');
                    if (r.ok && r.data && r.data.preview_token) {
                        lastPreviewToken = r.data.preview_token;
                        lastPreviewProof = r.data.preview_proof || null;
                        const c = r.data.counts || {};
                        showBanner(c.error > 0 ? 'warning' : 'success',
                            'Preview OK — Total: ' + (c.total_items || 0)
                            + ' | Create New: ' + (c.create_new || 0)
                            + ' | Reuse: ' + (c.reuse_existing || 0)
                            + ' | Conflict: ' + (c.conflict || 0)
                            + ' | Errors: ' + (c.error || 0));
                        renderErrorBox(r.data.items || []);
                    } else {
                        renderErrorBox([]);
                        showBanner('danger', 'Preview lỗi: ' + (r.error || 'Unknown error'));
                    }
                    out.textContent = JSON.stringify(r, null, 2);
                }
                catch (e) { showBanner('danger', 'Preview lỗi: ' + e.message); out.textContent = 'Error: ' + e.message; }
                finally { setActionButtonsDisabled(false); }
            });
            document.getElementById('btnCmV2Commit')?.addEventListener('click', async () => {
                setActionButtonsDisabled(true);
                showBanner('info', 'Đang ghi dữ liệu (Commit Import Batch)... vui lòng không bấm lặp lại.');
                out.textContent = 'Committing Import Batch...';
                try {
                    const r = await postFileOrJson('cm_import_commit', {preview_token: lastPreviewToken, preview_proof: lastPreviewProof});
                    if (r.ok && r.data) {
                        const d = r.data;
                        const st = d.status || 'DONE';
                        const kind = st === 'COMPLETED' ? 'success' : (st === 'AWAITING_CONFLICT_RESOLUTION' ? 'warning' : 'info');
                        showBanner(kind,
                            'Commit ' + st + ' (Batch #' + (d.batch_id || '?') + ') — Created: ' + (d.created_count || 0)
                            + ' | Reused: ' + (d.reused_count || 0)
                            + ' | Associated: ' + (d.associated_count || 0)
                            + ' | Conflicts: ' + (d.conflict_count || 0)
                            + ' | Skipped: ' + (d.skipped_count || 0));
                        if (st === 'AWAITING_CONFLICT_RESOLUTION') { renderConflicts(d); }
                    } else {
                        showBanner('danger', 'Commit lỗi: ' + (r.error || 'Unknown error'));
                    }
                    out.textContent = JSON.stringify(r, null, 2);
                } catch (e) { showBanner('danger', 'Commit lỗi: ' + e.message); out.textContent = 'Error: ' + e.message; }
                finally { setActionButtonsDisabled(false); }
            });
            document.getElementById('btnCmV2FinalizeStaged')?.addEventListener('click', async () => {
                setActionButtonsDisabled(true);
                showBanner('info', 'Đang hoàn tất Staged Batch...');
                try {
                    const r = await postFileOrJson('cm_import_commit', {batch_id: stagedBatchId, preview_token: stagedPreviewToken});
                    showBanner(r.ok ? 'success' : 'danger', r.ok ? ('Finalize OK (Batch #' + (r.data?.batch_id || stagedBatchId) + ')') : ('Finalize lỗi: ' + (r.error || 'Unknown error')));
                    out.textContent = JSON.stringify(r, null, 2);
                }
                catch (e) { showBanner('danger', 'Finalize lỗi: ' + e.message); out.textContent = 'Error: ' + e.message; }
                finally { setActionButtonsDisabled(false); }
            });
            document.getElementById('btnCmV2LoadSc')?.addEventListener('click', async () => {
                const fid = document.getElementById('cmV2PickerFamilyId').value || '0';
                const q = document.getElementById('cmV2PickerScSearch').value || '';
                const r = await (await fetch(apiUrl + '?resource=cm_import_sc_candidates&family_id=' + encodeURIComponent(fid) + '&q=' + encodeURIComponent(q))).json();
                const tb = document.querySelector('#cmV2ScPickerTable tbody'); tb.textContent = '';
                (r.data || []).forEach(row => {
                    const tr = document.createElement('tr');
                    const tdChk = document.createElement('td');
                    const chk = document.createElement('input');
                    chk.type = 'checkbox';
                    chk.className = 'cm-sc-chk';
                    chk.value = String(Number(row.id) || 0);
                    if (Number(row.already_linked) > 0) chk.disabled = true;
                    tdChk.appendChild(chk);
                    tr.appendChild(tdChk);
                    tr.appendChild(makeCell(row.control_id));
                    tr.appendChild(makeCell(row.title));
                    tr.appendChild(makeCell(row.approval_status));
                    tr.appendChild(makeCell(Number(row.already_linked) > 0 ? 'Linked' : 'Available'));
                    tb.appendChild(tr);
                });
            });
            document.getElementById('btnCmV2LinkSc')?.addEventListener('click', async () => {
                const fid = Number(document.getElementById('cmV2PickerFamilyId').value || 0);
                const ids = Array.from(document.querySelectorAll('.cm-sc-chk:checked')).map(el => Number(el.value));
                const fd = new FormData();
                fd.append('action', 'import_controls_to_family'); fd.append('csrf_token', csrf); fd.append('family_id', String(fid)); fd.append('security_control_ids', ids.join(','));
                const r = await (await fetch(apiUrl, {method: 'POST', headers: {'X-CSRF-Token': csrf}, body: fd})).json();
                out.textContent = JSON.stringify(r, null, 2);
            });
            document.getElementById('btnCmV2LoadLegacy')?.addEventListener('click', async () => {
                const q = document.getElementById('cmV2LegacySearch').value || '';
                const r = await (await fetch(apiUrl + '?resource=cm_import_legacy_candidates&q=' + encodeURIComponent(q))).json();
                const tb = document.querySelector('#cmV2LegacyPickerTable tbody'); tb.textContent = '';
                (r.data || []).forEach(row => {
                    const eligible = Number(row.mapping_eligible) === 1 && String(row.lifecycle_status).toUpperCase() !== 'ARCHIVED';
                    const tr = document.createElement('tr');
                    const tdChk = document.createElement('td');
                    const chk = document.createElement('input');
                    chk.type = 'checkbox';
                    chk.className = 'cm-leg-chk';
                    chk.value = String(Number(row.framework_control_id) || 0);
                    if (!eligible) chk.disabled = true;
                    tdChk.appendChild(chk);
                    tr.appendChild(tdChk);
                    tr.appendChild(makeCell('#' + String(Number(row.framework_control_id) || 0) + ' (' + String(row.control_number || '') + ')'));
                    tr.appendChild(makeCell(row.short_name || ''));
                    tr.appendChild(makeCell(String(row.classification || '') + ' / ' + String(row.lifecycle_status || '')));
                    const tdElig = document.createElement('td');
                    const badge = document.createElement('span');
                    badge.className = eligible ? 'badge bg-success' : 'badge bg-secondary';
                    badge.textContent = eligible ? 'Eligible' : 'Ineligible';
                    tdElig.appendChild(badge);
                    tr.appendChild(tdElig);
                    tb.appendChild(tr);
                });
            });
            document.getElementById('btnCmV2BindLegacy')?.addEventListener('click', async () => {
                const scId = Number(document.getElementById('cmV2LegacyTargetScId').value || 0);
                const bindings = Array.from(document.querySelectorAll('.cm-leg-chk:checked')).map(el => ({legacy_framework_control_id: Number(el.value), security_control_id: scId}));
                const r = await postJson('cm_import_commit', {import_mode: 'LEGACY_BIND', source_system: 'INTERNAL_LEGACY', legacy_measure_bindings: bindings});
                out.textContent = JSON.stringify(r, null, 2);
            });
            document.getElementById('btnCmV2LoadBatches')?.addEventListener('click', async () => {
                const h = document.getElementById('cmV2BatchHistory');
                try { const r = await fetch(apiUrl + '?resource=cm_import_batches'); h.textContent = JSON.stringify(await r.json(), null, 2); }
                catch (e) { h.textContent = 'Error: ' + e.message; }
            });
        })();
        </script>
        <?php } ?>
        <div class="card">
            <div class="card-header">
                <h4><?= $escaper->escapeHtml($lang['ImportControls'] ?? 'Legacy Excel Import (Guarded)'); ?></h4>
            </div>
            <div class="card-body">
                <div class="row">
                    <div class="col-md-8">
                        <h5>Import Controls from Excel</h5>
<?php
    require_once(realpath(__DIR__ . '/../includes/cm/CmLegacyControlReadOnlyGuard.php'));
    $roCheckDb = db_open();
    $legacyImportLocked = \Cm\CmLegacyControlReadOnlyGuard::isReadOnlyEnabled($roCheckDb);
    db_close($roCheckDb);
    if ($legacyImportLocked) {
?>
                        <div class="alert alert-warning mt-3" role="alert">
                            <strong><i class="fa fa-lock"></i> Legacy Control Import Disabled (Read-Only Mode):</strong>
                            Direct Excel import into Legacy <code>framework_controls</code> is locked under <code>LEG-DEC-06</code>.
                            Please manage controls in <a href="../control-management/index.php">Enterprise Control Management</a>.
                        </div>
                        <a href="index.php" class="btn btn-secondary mt-2"><i class="fa fa-arrow-left"></i> Back to Governance</a>
<?php } else { ?>
                        <p class="text-muted">
                            Upload an Excel file (.xlsx, .xls) or CSV file (.csv) containing controls data to import into the system.
                        </p>
                        
                        <form method="post" action="" enctype="multipart/form-data" class="mt-4">
                            <div class="form-group">
                                <label for="excel_file">
                                    Select Excel File <span class="text-danger">*</span>
                                </label>
                                <input type="file" 
                                       class="form-control" 
                                       id="excel_file" 
                                       name="excel_file" 
                                       accept=".xlsx,.xls,.csv" 
                                       required>
                                <small class="form-text text-muted">
                                    Supported formats: .xlsx, .xls, .csv (Max size: <?= ini_get('upload_max_filesize') ?>)
                                </small>
                            </div>
                            
                            <div class="alert alert-info mt-3">
                                <strong><i class="fa fa-info-circle"></i> Important Notes:</strong>
                                <ul class="mb-0 mt-2">
                                    <li>Excel file must follow the template format</li>
                                    <li><strong>short_name</strong> is required and must be unique</li>
                                    <li>Other fields are optional</li>
                                    <li>Existing controls with same short_name will be skipped</li>
                                    <li>You can use ID or Name for dropdown fields</li>
                                </ul>
                            </div>
                            
                            <div class="form-group mt-4">
                                <button type="submit" name="import_controls" class="btn btn-primary">
                                    <i class="fa fa-upload"></i> Import Controls
                                </button>
                                <a href="index.php" class="btn btn-secondary">
                                    <i class="fa fa-times"></i> Cancel
                                </a>
                            </div>
                        </form>
<?php } ?>
                    </div>
                    
                    <div class="col-md-4">
                        <div class="card bg-light">
                            <div class="card-body">
                                <h5 class="card-title">
                                    <i class="fa fa-download"></i> Download Template
                                </h5>
                                <p class="card-text">
                                    Download the Excel template to see the correct format and example data.
                                </p>
                                <a href="Control_Import_Template.xlsx" 
                                   class="btn btn-success btn-block"
                                   download>
                                    <i class="fa fa-file-excel-o"></i> Download Template
                                </a>
                                
                                <hr>
                                
                                <h6 class="mt-3"><i class="fa fa-list"></i> Template Structure:</h6>
                                <ul class="small">
                                    <li>short_name <span class="text-danger">*</span></li>
                                    <li>long_name</li>
                                    <li>description</li>
                                    <li>supplemental_guidance</li>
                                    <li>control_owner</li>
                                    <li>control_class</li>
                                    <li>control_phase</li>
                                    <li>control_number</li>
                                    <li>control_current_maturity</li>
                                    <li>control_desired_maturity</li>
                                    <li>control_priority</li>
                                    <li>family</li>
                                    <li>control_type</li>
                                    <li>control_status</li>
                                    <li>mitigation_percent</li>
                                    <li>framework_mappings</li>
                                    <li>asset_mappings</li>
                                </ul>
                                
                                <hr>
                                
                                <h6><i class="fa fa-book"></i> Need Help?</h6>
                                <p class="small">
                                    Check the "Hướng dẫn Import" sheet in the template file for detailed instructions.
                                </p>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<?php
    // Render the footer of the page
    render_footer();
?>

