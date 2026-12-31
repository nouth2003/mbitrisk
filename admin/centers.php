<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
* License, v. 2.0. If a copy of the MPL was not distributed with this
* file, You can obtain one at http://mozilla.org/MPL/2.0/. */


    require_once(realpath(__DIR__ . '/require_admin.php'));
// Render the header and sidebar
require_once(realpath(__DIR__ . '/../includes/renderutils.php'));
render_header_and_sidebar(['select2'], permissions: ['check_admin' => true]);

// Include required functions
require_once(realpath(__DIR__ . '/../includes/functions.php'));
require_once(realpath(__DIR__ . '/../includes/team_integrity.php'));
// CSRF library requires this guard constant.
if (!defined('IN_SIMPLERISK')) {
    define('IN_SIMPLERISK', true);
}
require_once(realpath(__DIR__ . '/../includes/csrf.php'));

global $lang, $escaper;

$csrf_token = generate_csrf_token();

// Get all centers with their teams
$db = db_open();
$stmt = $db->prepare("SELECT c.* FROM centers c ORDER BY c.name ASC");
$stmt->execute();
$centers = $stmt->fetchAll(PDO::FETCH_ASSOC);
db_close($db);

$centers_by_id = [];
foreach ($centers as $center_row) {
    $centers_by_id[(int)$center_row['id']] = $center_row;
}

// Get teams for each center
foreach ($centers as &$center) {
    $db = db_open();
    $stmt = $db->prepare("SELECT value, name, prefix FROM team WHERE center_id = :center_id ORDER BY name ASC");
    $stmt->bindParam(':center_id', $center['id'], PDO::PARAM_INT);
    $stmt->execute();
    $center['teams'] = $stmt->fetchAll(PDO::FETCH_ASSOC);
    db_close($db);
}
unset($center);

// Get teams without any center (Unassigned)
$db = db_open();
$stmt = $db->prepare("SELECT value, name, prefix FROM team WHERE center_id IS NULL OR center_id = 0 ORDER BY name ASC");
$stmt->execute();
$unassigned_teams = $stmt->fetchAll(PDO::FETCH_ASSOC);
db_close($db);

// Get all teams
$db = db_open();
$stmt = $db->prepare("SELECT t.value as id, t.name, t.prefix, t.center_id, c.name as center_name 
                      FROM team t 
                      LEFT JOIN centers c ON t.center_id = c.id 
                      ORDER BY t.name ASC");
$stmt->execute();
$teams = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Compute Lock-on-Use state for each Team (locked only if V2 Security Controls exist under this Team/Prefix)
$locked_team_prefix_ids = [];
foreach ($teams as $t_row) {
    $tid = (int) $t_row['id'];
    $tpref = (string) ($t_row['prefix'] ?? '');
    if ($tpref !== '' && team_integrity_prefix_is_locked($db, $tid, $tpref)) {
        $locked_team_prefix_ids[$tid] = true;
    }
}
db_close($db);

?>

<div class="row">
    <div class="col-12 mt-2">
        <div class="card">
            <div class="card-header">
                <h4><?= $escaper->escapeHtml($lang['Centers'] ?? 'Centers/Team Management') ?></h4>
            </div>
            <div class="card-body">
                <p class="text-muted">
                    Manage organizational centers with unique prefixes for risk code generation.
                    Each center can have assigned teams. Review cycle approvals use this structure:
                    <strong>Teams</strong> → Level 1 (assign <code>TEAM_LEAD</code> per team) and
                    <strong>Centers</strong> → Level 2 (assign <code>CENTER_DIRECTOR</code> per center) in
                    <a href="access_control_management.php">User Role &amp; Scope Management</a>.
                </p>

                <!-- Add New Center Button -->
                <div class="d-flex justify-content-end mb-3">
                    <button type="button" class="btn btn-primary me-2" data-bs-toggle="modal" data-bs-target="#centerModal" onclick="openCenterModal()">
                        <i class="fa fa-plus"></i> Add New Center
                    </button>
                    <button type="button" class="btn btn-success" data-bs-toggle="modal" data-bs-target="#teamModal" onclick="addNewTeam()">
                        <i class="fa fa-plus"></i> Add New Team
                    </button>
                </div>

                <!-- Centers Table -->
                <table class="table table-bordered table-striped" id="centersTable">
                    <thead class="table-dark">
                        <tr>
                            <th style="width:300px; color: white; cursor: pointer;" onclick="sortTable(0)">Center Name <span id="sortIcon0" style="font-size: 0.8em;">▲</span></th>
                            <th style="width:180px; color: white;">Actions</th>
                            <th style="width:150px; color: white; cursor: pointer;" onclick="sortTable(2)">Prefix <span id="sortIcon2" style="font-size: 0.8em;">▲▼</span></th>
                            <th style="color: white;">Teams</th>
                            <th style="width:100px; color: white;">Action Team</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($centers as $center): ?>
                        <tr>
                            <td>
                                <strong><?= $escaper->escapeHtml($center['name']) ?></strong>
                                <?php if (($center['unit_type'] ?? 'CENTER') === 'BLOCK'): ?>
                                    <span class="badge bg-primary ms-1"><?= $escaper->escapeHtml($lang['DivisionBlock'] ?? 'Division (BLOCK)') ?></span>
                                <?php else: ?>
                                    <span class="badge bg-secondary ms-1"><?= $escaper->escapeHtml($lang['Center'] ?? 'Center') ?></span>
                                <?php endif; ?>
                                <?php if (!empty($center['parent_center_id']) && isset($centers_by_id[(int)$center['parent_center_id']])): ?>
                                    <br><small class="text-muted"><?= $escaper->escapeHtml($lang['ParentDivision'] ?? 'Parent Division') ?>: <?= $escaper->escapeHtml($centers_by_id[(int)$center['parent_center_id']]['name']) ?></small>
                                <?php elseif (($center['unit_type'] ?? 'CENTER') !== 'BLOCK'): ?>
                                    <br><small class="text-warning"><?= $escaper->escapeHtml($lang['UnresolvedHierarchy'] ?? 'Unresolved hierarchy') ?></small>
                                <?php endif; ?>
                            </td>
                            <td>
                                <button type="button" class="btn btn-sm btn-outline-primary" onclick="editCenter(<?= (int)$center['id'] ?>)">
                                    <i class="fa fa-edit"></i> Edit
                                </button>
                                <button type="button" class="btn btn-sm btn-outline-danger" onclick="deleteCenter(<?= (int)$center['id'] ?>, '<?= $escaper->escapeJs($center['name']) ?>')">
                                    <i class="fa fa-trash"></i> Delete
                                </button>
                            </td>
                            <td>
                                <?php if ($center['prefix']): ?>
                                    <span style="color: #3A3A3A; font-weight: bold;"><?= $escaper->escapeHtml($center['prefix']) ?></span>
                                <?php else: ?>
                                    <span class="text-muted">-</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if (!empty($center['teams'])): ?>
                                    <ul class="list-unstyled mb-0" style="font-size: 0.85em;">
                                        <?php foreach ($center['teams'] as $team): ?>
                                            <li style="padding-left: 15px; position: relative; line-height: 31px; min-height: 31px;">
                                                <span style="position: absolute; left: 0; color: #3A3A3A;">•</span>
                                                <?php if (!empty($team['prefix'])): ?>
                                                    <span class="badge bg-info text-dark me-1"><?= $escaper->escapeHtml($team['prefix']) ?></span>
                                                <?php endif; ?>
                                                <?= $escaper->escapeHtml($team['name']) ?>
                                            </li>
                                        <?php endforeach; ?>
                                    </ul>
                                <?php else: ?>
                                    <span class="text-muted">-</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if (!empty($center['teams'])): ?>
                                    <ul class="list-unstyled mb-0" style="font-size: 0.85em;">
                                        <?php foreach ($center['teams'] as $team): ?>
                                            <li style="line-height: 31px; min-height: 31px;">
                                                <button type="button" class="btn btn-sm btn-outline-primary btn-xs" title="Edit Team" onclick="editTeam(<?= (int)$team['value'] ?>, '<?= $escaper->escapeJs($team['name']) ?>', <?= (int)$center['id'] ?>, '<?= $escaper->escapeJs((string)($team['prefix'] ?? '')) ?>', <?= !empty($locked_team_prefix_ids[(int)$team['value']]) ? 'true' : 'false' ?>)">
                                                    <i class="fa fa-edit"></i>
                                                </button>
                                                <button type="button" class="btn btn-sm btn-outline-danger btn-xs" title="Delete Team" onclick="deleteTeam(<?= (int)$team['value'] ?>, '<?= $escaper->escapeJs($team['name']) ?>')">
                                                    <i class="fa fa-trash"></i>
                                                </button>
                                            </li>
                                        <?php endforeach; ?>
                                    </ul>
                                <?php else: ?>
                                    <span class="text-muted">-</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                        <?php if (!empty($unassigned_teams)): ?>
                        <tr>
                            <td><strong>Unassigned</strong></td>
                            <td></td>
                            <td><span class="text-muted">-</span></td>
                            <td>
                                <ul class="list-unstyled mb-0" style="font-size: 0.85em;">
                                    <?php foreach ($unassigned_teams as $team): ?>
                                        <li style="padding-left: 15px; position: relative; line-height: 31px; min-height: 31px;">
                                            <span style="position: absolute; left: 0; color: #3A3A3A;">•</span>
                                            <?php if (!empty($team['prefix'])): ?>
                                                <span class="badge bg-info text-dark me-1"><?= $escaper->escapeHtml($team['prefix']) ?></span>
                                            <?php endif; ?>
                                            <?= $escaper->escapeHtml($team['name']) ?>
                                        </li>
                                    <?php endforeach; ?>
                                </ul>
                            </td>
                            <td>
                                <ul class="list-unstyled mb-0" style="font-size: 0.85em;">
                                    <?php foreach ($unassigned_teams as $team): ?>
                                        <li style="line-height: 31px; min-height: 31px;">
                                            <button type="button" class="btn btn-sm btn-outline-primary btn-xs" title="Edit Team" onclick="editTeam(<?= (int)$team['value'] ?>, '<?= $escaper->escapeJs($team['name']) ?>', 0, '<?= $escaper->escapeJs((string)($team['prefix'] ?? '')) ?>', <?= !empty($locked_team_prefix_ids[(int)$team['value']]) ? 'true' : 'false' ?>)">
                                                <i class="fa fa-edit"></i>
                                            </button>
                                            <button type="button" class="btn btn-sm btn-outline-danger btn-xs" title="Delete Team" onclick="deleteTeam(<?= (int)$team['value'] ?>, '<?= $escaper->escapeJs($team['name']) ?>')">
                                                <i class="fa fa-trash"></i>
                                            </button>
                                        </li>
                                    <?php endforeach; ?>
                                </ul>
                            </td>
                        </tr>
                        <?php endif; ?>
                        <?php if (empty($centers) && empty($unassigned_teams)): ?>
                        <tr>
                            <td colspan="5" class="text-center text-muted">No centers found. Click "Add New Center" to create one.</td>
                        </tr>
                        <?php endif; ?>
                    </tbody>
                </table>

                <div class="alert alert-info mt-3">
                    <strong><i class="fa fa-info-circle"></i> Important:</strong>
                    <ul class="mb-0 mt-1">
                        <li>Prefix must be unique, uppercase, alphanumeric, and max 10 characters.</li>
                        <li>A Division (BLOCK) can contain Centers; a Center can contain Teams.</li>
                        <li>A Team can belong to only one Center or Division-level direct unit.</li>
                        <li>Teams that own Risks cannot be moved to another Center or deleted until their Risks are reassigned.</li>
                        <li>Centers with child Centers, Teams, Risks, or Review Cycles cannot be deleted.</li>
                        <li>Units without a valid parent Division remain under Unresolved / Other until an administrator assigns them.</li>
                        <li>Prefix is used to generate risk codes in format: <code>PREFIX-123</code>.</li>
                    </ul>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Center Modal -->
<div class="modal fade" id="centerModal" tabindex="-1">
    <div class="modal-dialog modal-lg">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="centerModalTitle">Add New Center</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <form id="centerForm">
                    <input type="hidden" id="centerId" name="center_id" value="0">
                    
                    <div class="row mb-3">
                        <div class="col-md-6">
                            <label for="centerName" class="form-label">Center Name <span class="text-danger">*</span></label>
                            <input type="text" class="form-control" id="centerName" name="center_name" required maxlength="255">
                            <div class="invalid-feedback" id="centerNameError"></div>
                        </div>
                        <div class="col-md-6">
                            <label for="centerPrefix" class="form-label">Prefix <span class="text-danger">*</span></label>
                            <div class="input-group">
                                <input type="text" class="form-control" id="centerPrefix" name="prefix" required maxlength="10" 
                                       style="text-transform: uppercase;" placeholder="e.g. SEC">
                                <span class="input-group-text" id="prefixValidationIcon"></span>
                            </div>
                            <small class="text-muted">Uppercase, alphanumeric, max 10 chars</small>
                            <div class="invalid-feedback" id="prefixError"></div>
                            <div class="form-text" id="prefixPreview"></div>
                        </div>
                    </div>

                    <div class="row mb-3">
                        <div class="col-md-6">
                            <label for="centerUnitType" class="form-label"><?= $escaper->escapeHtml($lang['UnitType'] ?? 'Unit Type') ?> <span class="text-danger">*</span></label>
                            <select class="form-select" id="centerUnitType" name="unit_type" onchange="updateCenterHierarchyFields()">
                                <option value="CENTER"><?= $escaper->escapeHtml($lang['Center'] ?? 'Center') ?></option>
                                <option value="BLOCK"><?= $escaper->escapeHtml($lang['DivisionBlock'] ?? 'Division (BLOCK)') ?></option>
                            </select>
                            <small class="text-muted"><?= $escaper->escapeHtml($lang['UnitTypeHelp'] ?? 'BLOCK is a Division; CENTER belongs to a Division.') ?></small>
                        </div>
                        <div class="col-md-6">
                            <label for="centerParentId" class="form-label"><?= $escaper->escapeHtml($lang['ParentDivision'] ?? 'Parent Division') ?></label>
                            <select class="form-select" id="centerParentId" name="parent_center_id">
                                <option value="0"><?= $escaper->escapeHtml($lang['UnresolvedHierarchy'] ?? '-- Unresolved / No parent --') ?></option>
                                <?php foreach ($centers as $parent_center): ?>
                                    <?php if (($parent_center['unit_type'] ?? 'CENTER') === 'BLOCK'): ?>
                                        <option value="<?= (int)$parent_center['id'] ?>"><?= $escaper->escapeHtml($parent_center['name']) ?></option>
                                    <?php endif; ?>
                                <?php endforeach; ?>
                            </select>
                            <small class="text-muted"><?= $escaper->escapeHtml($lang['ParentDivisionHelp'] ?? 'Only Division/BLOCK units can be parents.') ?></small>
                        </div>
                    </div>

                    <div class="row mb-3">
                        <div class="col-md-12">
                            <label for="teamIds" class="form-label">Teams</label>
                            <select class="form-select" id="teamIds" name="team_ids" multiple="multiple">
                                <?php foreach ($teams as $team): ?>
                                    <option value="<?= (int)$team['id'] ?>" data-center-id="<?= (int)$team['center_id'] ?>" 
                                            <?= isset($team['center_id']) && $team['center_id'] ? 'selected' : '' ?>>
                                        <?= $escaper->escapeHtml($team['name']) ?> (<?= $escaper->escapeHtml($team['center_name']) ?>)
                                    </option>
                                <?php endforeach; ?>
                            </select>
                            <small class="text-muted">Select teams to assign to this center</small>
                            <div class="invalid-feedback" id="teamError"></div>
                        </div>
                    </div>

                    <div class="alert alert-warning d-none" id="teamWarning">
                        <strong><i class="fa fa-exclamation-triangle"></i> Warning:</strong>
                        <span id="teamWarningMessage"></span>
                    </div>
                </form>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-primary" id="saveCenterBtn" onclick="saveCenter()">
                    <i class="fa fa-save"></i> Save Center
                </button>
            </div>
        </div>
    </div>
</div>

<!-- Team Modal -->
<div class="modal fade" id="teamModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="teamModalTitle">Edit Team</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <input type="hidden" id="teamId" value="0">
                <div class="mb-3">
                    <label for="teamName" class="form-label">Team Name <span class="text-danger">*</span></label>
                    <input type="text" class="form-control" id="teamName" maxlength="50" required>
                </div>
                <div class="mb-3">
                    <label for="teamPrefix" class="form-label">
                        Team Prefix <span class="text-danger" id="teamPrefixRequiredStar">*</span>
                    </label>
                    <div class="input-group">
                        <input type="text" class="form-control" id="teamPrefix" name="prefix" maxlength="10"
                               style="text-transform: uppercase;" placeholder="e.g. CLOUD">
                        <span class="input-group-text" id="teamPrefixValidationIcon"></span>
                    </div>
                    <small class="text-muted" id="teamPrefixHelp">Uppercase, alphanumeric (A-Z, 0-9), max 10 chars. Used only for Control Management; immutable once assigned.</small>
                    <div class="invalid-feedback" id="teamPrefixError"></div>
                </div>
                <div class="mb-3">
                    <label for="teamCenterId" class="form-label">Center</label>
                    <select class="form-select" id="teamCenterId">
                        <option value="0">-- Unassigned --</option>
                        <?php foreach ($centers as $center): ?>
                            <option value="<?= (int)$center['id'] ?>"><?= $escaper->escapeHtml($center['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <small class="text-muted">Teams that own Risks cannot be moved or deleted.</small>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-primary" id="saveTeamBtn" onclick="saveTeam()">
                    <i class="fa fa-save"></i> Save Team
                </button>
            </div>
        </div>
    </div>
</div>

<!-- Delete Confirmation Modal -->
<div class="modal fade" id="deleteModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title">Confirm Delete</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <p>Are you sure you want to delete the center "<strong id="deleteCenterName"></strong>"?</p>
                <p class="text-danger" id="deleteErrorMessage"></p>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-danger" id="confirmDeleteBtn" onclick="confirmDelete()">
                    <i class="fa fa-trash"></i> Delete
                </button>
            </div>
        </div>
    </div>
</div>

<style>
/* Select2 Container - Full Width */
.select2-container {
    width: 100% !important;
}

/* Select2 Dropdown - Overflow Control */
.select2-dropdown {
    max-height: 200px !important;
    overflow: hidden !important;
    z-index: 1055 !important;
}

/* Select2 Results - Scrollable Options */
.select2-results__options {
    max-height: 180px !important;
    overflow-y: auto !important;
}

/* Select2 Multiple Selection - Auto-Expand Height */
.select2-container--default .select2-selection--multiple {
    min-height: 38px !important;
    max-height: none !important;
    overflow-y: auto !important;
    padding-right: 5px;
    width: 100% !important;
    height: auto !important;
    min-width: 100% !important;
    max-width: 100% !important;
}

/* Select2 Selection - Force Auto Height */
.select2-selection {
    height: auto !important;
    min-height: 38px !important;
    max-height: none !important;
    max-width: 100% !important;
}

/* Select2 Selection Multiple - Remove Fixed Height */
.select2-selection--multiple {
    height: auto !important;
    min-height: 38px !important;
    max-height: none !important;
    max-width: 100% !important;
}

/* Select2 Rendered - Allow Auto Height */
.select2-selection__rendered {
    height: auto !important;
    min-height: 38px !important;
    max-height: none !important;
    max-width: 100% !important;
}

/* Select2 Container Default - Remove All Constraints */
.select2-container--default {
    width: 100% !important;
    max-width: 100% !important;
}

/* Select2 Container - Remove All Constraints */
.select2-container {
    width: 100% !important;
    max-width: 100% !important;
    min-width: 100% !important;
}

/* Select2 Container - Full Width */
.select2-container {
    width: 100% !important;
    max-width: 100% !important;
}

/* Modal Input Container - Remove Constraints */
#teamIds {
    width: 100% !important;
    max-width: 100% !important;
}

/* Select2 Choice Items - Tag Spacing */
.select2-selection__choice {
    margin-top: 3px !important;
}

/* Select2 Choice Text - Dark Color */
.select2-selection__choice__display {
    color: #3a3a3a !important;
}

/* Select2 Choice Remove - Dark Color */
.select2-selection__choice__remove {
    color: #3a3a3a !important;
}

/* Select2 Dropdown Options - Dark Color */
.select2-results__option {
    color: #3a3a3a !important;
}

/* Select2 Dropdown Selected - Dark Color */
.select2-results__option[aria-selected="true"] {
    color: #3a3a3a !important;
}

/* Select2 Rendered Text - Flex Layout */
.select2-selection__rendered {
    display: flex !important;
    flex-wrap: wrap !important;
    gap: 2px;
}

/* Modal Body - Prevent Dropdown Clipping */
#centerModal .modal-body {
    overflow: visible !important;
}

/* Modal Form Row - Remove Height Constraints */
#centerModal .row {
    overflow: visible !important;
}

/* Modal Column - Remove Height Constraints */
#centerModal .col-md-6 {
    overflow: visible !important;
    height: auto !important;
}

/* Form Group - Remove Height Constraints */
#centerModal .mb-3 {
    overflow: visible !important;
    height: auto !important;
}

/* Validation States */
.is-valid {
    border-color: #198754 !important;
}
.is-invalid {
    border-color: #dc3545 !important;
}
</style>

<script>
$(document).ready(function() {
    // Initialize Select2 for teams
    $('#teamIds').select2({
        placeholder: 'Select teams...',
        allowClear: true,
        width: '100%'
        // dropdownParent: $('#centerModal .modal-body') // Temporarily disabled for debugging
    });

    // Dynamically adjust height based on selected teams
    $('#teamIds').on('change', function() {
        var selectedCount = $(this).select2('data').length;
        var selection = $('#teamIds').next('.select2-container').find('.select2-selection--multiple');
        
        if (selectedCount > 0) {
            // Calculate height based on number of items (approximately 30px per item)
            var newHeight = Math.min(38 + (selectedCount * 30), 300); // Max 300px
            selection.css('height', 'auto');
            selection.css('max-height', 'none');
        } else {
            selection.css('height', '38px');
        }
    });

    // Modal event debugging
    $('#centerModal').on('show.bs.modal', function() {
        console.log('DEBUG: Modal show event triggered');
    });
    
    $('#centerModal').on('shown.bs.modal', function() {
        console.log('DEBUG: Modal shown event triggered');
        var selectedCount = $('#teamIds').select2('data').length;
        var selection = $('#teamIds').next('.select2-container').find('.select2-selection--multiple');
        
        if (selectedCount > 0) {
            selection.css('height', 'auto');
            selection.css('max-height', 'none');
        } else {
            selection.css('height', '38px');
        }
    });

    // Prefix validation on input
    $('#centerPrefix').on('input', function() {
        var prefix = $(this).val();
        
        // Auto uppercase and remove invalid characters
        prefix = prefix.toUpperCase().replace(/[^A-Z0-9]/g, '');
        $(this).val(prefix);
        
        // Update preview
        if (prefix) {
            $('#prefixPreview').html('Risk code preview: <code>' + prefix + '-123</code>');
        } else {
            $('#prefixPreview').html('');
        }
        
        // Validate prefix via AJAX
        if (prefix.length > 0) {
            validatePrefix(prefix);
        } else {
            resetPrefixValidation();
        }
    });

    // Center name validation
    $('#centerName').on('input', function() {
        var name = $(this).val();
        if (name.length > 0) {
            validateCenterName(name);
        } else {
            $('#centerName').removeClass('is-valid is-invalid');
            $('#centerNameError').text('');
        }
    });

    // Team selection change
    $('#teamIds').on('change', function() {
        validateTeamSelection();
    });

    // Team Prefix validation on input
    $('#teamPrefix').on('input', function() {
        if ($(this).prop('readonly')) {
            return;
        }
        var prefix = $(this).val().toUpperCase().replace(/[^A-Z0-9]/g, '');
        $(this).val(prefix);

        var teamId = parseInt($('#teamId').val(), 10) || 0;
        if (prefix.length > 0) {
            validateTeamPrefix(prefix, teamId);
        } else if (teamId > 0 && !currentTeamHasPrefix) {
            // Legacy team without prefix may remain unassigned during controlled transition
            $('#teamPrefix').removeClass('is-valid is-invalid');
            $('#teamPrefixValidationIcon').html('');
            $('#teamPrefixError').text('');
            teamPrefixValid = true;
            updateTeamSaveButton();
        } else {
            resetTeamPrefixValidation();
        }
    });

    $('#teamName').on('input', function() {
        updateTeamSaveButton();
    });
});

let currentCenterId = 0;
let prefixValid = false;
let centerNameValid = false;
let teamSelectionValid = true;
let sortDirections = {0: 1, 1: 1, 2: 1}; // Track direction for each column
const centersCsrfToken = <?= json_encode($csrf_token) ?>;

function sortTable(columnIndex) {
    var table = document.getElementById("centersTable");
    var tbody = table.getElementsByTagName("tbody")[0];
    var rows = Array.from(tbody.getElementsByTagName("tr")).filter(function(r) {
        return r.getElementsByTagName("td").length >= (columnIndex + 1);
    });

    // Toggle direction for this column
    sortDirections[columnIndex] *= -1;

    rows.sort(function(a, b) {
        var aText = a.getElementsByTagName("td")[columnIndex].textContent.trim().toLowerCase();
        var bText = b.getElementsByTagName("td")[columnIndex].textContent.trim().toLowerCase();

        if (aText < bText) return -1 * sortDirections[columnIndex];
        if (aText > bText) return 1 * sortDirections[columnIndex];
        return 0;
    });

    // Reorder rows
    rows.forEach(function(row) {
        tbody.appendChild(row);
    });

    // Reset all sort icons (guarding against missing elements)
    [0, 2].forEach(function(i) {
        var icon = document.getElementById('sortIcon' + i);
        if (icon) icon.textContent = '⇅';
    });

    // Update sort icon for current column
    var icon = document.getElementById('sortIcon' + columnIndex);
    if (icon) icon.textContent = sortDirections[columnIndex] === 1 ? '▲' : '▼';
}

function updateCenterHierarchyFields() {
    var isBlock = $('#centerUnitType').val() === 'BLOCK';
    $('#centerParentId').prop('disabled', isBlock);
    if (isBlock) {
        $('#centerParentId').val(0);
    }
}

function openCenterModal() {
    currentCenterId = 0;
    $('#centerModalTitle').text('Add New Center');
    $('#centerForm')[0].reset();
    $('#centerId').val(0);
    $('#centerUnitType').val('CENTER');
    $('#centerParentId').val(0);
    updateCenterHierarchyFields();
    $('#teamIds').val(null).trigger('change');
    resetPrefixValidation();
    $('#centerName').removeClass('is-valid is-invalid');
    $('#centerNameError').text('');
    $('#teamWarning').addClass('d-none');
    prefixValid = false;
    centerNameValid = false;
    teamSelectionValid = true;
    updateSaveButton();
}

function editCenter(centerId) {
    console.log('DEBUG editCenter: centerId=' + centerId);
    currentCenterId = centerId;

    // Load center data via AJAX
    $.ajax({
        url: '../api/get_center.php',
        method: 'GET',
        data: { center_id: centerId },
        dataType: 'json',
        success: function(response) {
            console.log('DEBUG editCenter success:', response);
            if (response.success) {
                $('#centerModalTitle').text('Edit Center');
                $('#centerId').val(response.center.id);
                $('#centerName').val(response.center.name);
                $('#centerPrefix').val(response.center.prefix);
                $('#centerUnitType').val(response.center.unit_type || 'CENTER');
                $('#centerParentId').val(response.center.parent_center_id || 0);
                updateCenterHierarchyFields();
                
                // Set selected teams
                var teamIds = response.center.team_ids || [];
                console.log('DEBUG editCenter: teamIds=', teamIds);
                $('#teamIds').val(teamIds).trigger('change');
                
                // Show modal
                console.log('DEBUG editCenter: Showing modal');
                $('#centerModal').modal('show');
                
                // Validate current values
                if (response.center.prefix) {
                    validatePrefix(response.center.prefix);
                }
                if (response.center.name) {
                    validateCenterName(response.center.name, centerId);
                }
            } else {
                alert('Error loading center: ' + response.message);
            }
        },
        error: function(xhr, status, error) {
            console.error('Error loading center:', xhr.responseText);
            alert('Error loading center data: ' + (xhr.responseText || error));
        }
    });
}

function validatePrefix(prefix) {
    var centerId = $('#centerId').val();
    
    $.ajax({
        url: '../api/validate_prefix.php',
        method: 'GET',
        data: { 
            prefix: prefix,
            center_id: centerId
        },
        dataType: 'json',
        success: function(response) {
            var input = $('#centerPrefix');
            var icon = $('#prefixValidationIcon');
            var error = $('#prefixError');
            
            if (response.valid) {
                input.removeClass('is-invalid').addClass('is-valid');
                icon.html('<i class="fa fa-check text-success"></i>');
                error.text('');
                prefixValid = true;
            } else {
                input.removeClass('is-valid').addClass('is-invalid');
                icon.html('<i class="fa fa-times text-danger"></i>');
                error.text(response.message);
                prefixValid = false;
            }
            updateSaveButton();
        },
        error: function() {
            var input = $('#centerPrefix');
            input.removeClass('is-valid').addClass('is-invalid');
            $('#prefixValidationIcon').html('<i class="fa fa-times text-danger"></i>');
            $('#prefixError').text('Error validating prefix');
            prefixValid = false;
            updateSaveButton();
        }
    });
}

function resetPrefixValidation() {
    $('#centerPrefix').removeClass('is-valid is-invalid');
    $('#prefixValidationIcon').html('');
    $('#prefixError').text('');
    prefixValid = false;
    updateSaveButton();
}

function validateCenterName(name, excludeCenterId) {
    var centerId = excludeCenterId || $('#centerId').val();
    
    $.ajax({
        url: '../api/validate_prefix.php',
        method: 'GET',
        data: { 
            check_name: name,
            center_id: centerId
        },
        dataType: 'json',
        success: function(response) {
            var input = $('#centerName');
            var error = $('#centerNameError');
            
            if (response.valid) {
                input.removeClass('is-invalid').addClass('is-valid');
                error.text('');
                centerNameValid = true;
            } else {
                input.removeClass('is-valid').addClass('is-invalid');
                error.text(response.message);
                centerNameValid = false;
            }
            updateSaveButton();
        },
        error: function() {
            var input = $('#centerName');
            input.removeClass('is-valid').addClass('is-invalid');
            $('#centerNameError').text('Error validating center name');
            centerNameValid = false;
            updateSaveButton();
        }
    });
}

function validateTeamSelection() {
    var selectedTeams = $('#teamIds').select2('data');
    var currentCenterId = $('#centerId').val();
    var warning = $('#teamWarning');
    var warningMsg = $('#teamWarningMessage');
    
    var conflictingTeams = [];
    
    selectedTeams.forEach(function(team) {
        var teamCenterId = $(team.element).data('center-id');
        var teamCenterName = $(team.element).data('center-name');
        
        if (teamCenterId && teamCenterId != currentCenterId) {
            conflictingTeams.push({
                name: team.text,
                center: teamCenterName
            });
        }
    });
    
    if (conflictingTeams.length > 0) {
        var msg = 'The following teams are already assigned to other centers: ';
        var teamList = conflictingTeams.map(function(t) {
            return t.name + ' (' + t.center + ')';
        }).join(', ');
        warningMsg.text(msg + teamList + '. Teams that own Risks cannot be moved; reassign their Risks first.');
        warning.removeClass('d-none');
        teamSelectionValid = true; // Allow but warn
    } else {
        warning.addClass('d-none');
        teamSelectionValid = true;
    }
    
    updateSaveButton();
}

function updateSaveButton() {
    var btn = $('#saveCenterBtn');
    var isValid = prefixValid && centerNameValid && teamSelectionValid;
    
    if (isValid) {
        btn.prop('disabled', false);
    } else {
        btn.prop('disabled', true);
    }
}

function saveCenter() {
    var formData = {
        center_id: $('#centerId').val(),
        center_name: $('#centerName').val(),
        prefix: $('#centerPrefix').val(),
        unit_type: $('#centerUnitType').val(),
        parent_center_id: $('#centerParentId').val() || 0,
        team_ids: $('#teamIds').val(),
        csrf_token: centersCsrfToken
    };
    
    $.ajax({
        url: '../api/save_center_simple.php',
        method: 'POST',
        data: formData,
        dataType: 'json',
        success: function(response) {
            if (response.success) {
                alert('Center saved successfully!');
                location.reload();
            } else {
                alert('Error saving center: ' + (response.message || 'Unknown error'));
            }
        },
        error: function(xhr) {
            var message = 'Error saving center';
            try {
                var response = JSON.parse(xhr.responseText);
                if (response.message) {
                    message = response.message;
                }
            } catch (e) {}
            alert(message);
        }
    });
}

let deleteCenterId = 0;
let teamPrefixValid = false;
let currentTeamHasPrefix = false;

function updateTeamSaveButton() {
    var nameOk = ($('#teamName').val() || '').trim().length > 0;
    $('#saveTeamBtn').prop('disabled', !(nameOk && teamPrefixValid));
}

function resetTeamPrefixValidation() {
    $('#teamPrefix').removeClass('is-valid is-invalid');
    $('#teamPrefixValidationIcon').html('');
    $('#teamPrefixError').text('');
    teamPrefixValid = false;
    updateTeamSaveButton();
}

function validateTeamPrefix(prefix, teamId) {
    $.ajax({
        url: '../api/validate_team_prefix.php',
        method: 'GET',
        data: {
            prefix: prefix,
            team_id: teamId || 0
        },
        dataType: 'json',
        success: function(response) {
            var input = $('#teamPrefix');
            var icon = $('#teamPrefixValidationIcon');
            var error = $('#teamPrefixError');

            if (response.valid) {
                input.removeClass('is-invalid').addClass('is-valid');
                icon.html('<i class="fa fa-check text-success"></i>');
                error.text('');
                teamPrefixValid = true;
            } else {
                input.removeClass('is-valid').addClass('is-invalid');
                icon.html('<i class="fa fa-times text-danger"></i>');
                error.text(response.message || 'Invalid Team Prefix');
                teamPrefixValid = false;
            }
            updateTeamSaveButton();
        },
        error: function() {
            $('#teamPrefix').removeClass('is-valid').addClass('is-invalid');
            $('#teamPrefixValidationIcon').html('<i class="fa fa-times text-danger"></i>');
            $('#teamPrefixError').text('Error validating Team Prefix');
            teamPrefixValid = false;
            updateTeamSaveButton();
        }
    });
}

function editTeam(teamId, teamName, centerId, teamPrefix, isLocked) {
    var prefix = (teamPrefix || '').trim().toUpperCase();
    currentTeamHasPrefix = prefix.length > 0;
    var locked = Boolean(isLocked) && currentTeamHasPrefix;

    $('#teamModalTitle').text('Edit Team');
    $('#teamId').val(teamId);
    $('#teamName').val(teamName);
    $('#teamCenterId').val(centerId || 0);
    $('#teamPrefix').val(prefix).removeClass('is-valid is-invalid');
    $('#teamPrefixError').text('');

    if (locked) {
        $('#teamPrefix').prop('readonly', true).addClass('bg-light');
        $('#teamPrefixRequiredStar').removeClass('d-none');
        $('#teamPrefixValidationIcon').html('<i class="fa fa-lock text-secondary" title="Locked: Security Controls already issued"></i>');
        $('#teamPrefixHelp').text('Team Prefix is locked because Security Controls have already been issued under this Prefix.');
        teamPrefixValid = true;
    } else if (currentTeamHasPrefix) {
        $('#teamPrefix').prop('readonly', false).removeClass('bg-light');
        $('#teamPrefixRequiredStar').removeClass('d-none');
        $('#teamPrefixValidationIcon').html('<i class="fa fa-check text-success"></i>');
        $('#teamPrefixHelp').text('Editable until this Team creates its first Security Control; locks automatically afterward (A-Z, 0-9, max 10 chars).');
        teamPrefixValid = true;
    } else {
        $('#teamPrefix').prop('readonly', false).removeClass('bg-light');
        $('#teamPrefixRequiredStar').addClass('d-none');
        $('#teamPrefixValidationIcon').html('');
        $('#teamPrefixHelp').text('Optional during transition for legacy Teams; editable until first Security Control is created (A-Z, 0-9, max 10 chars).');
        teamPrefixValid = true;
    }

    updateTeamSaveButton();
    $('#teamModal').modal('show');
}

function addNewTeam() {
    currentTeamHasPrefix = false;
    $('#teamModalTitle').text('Add New Team');
    $('#teamId').val(0);
    $('#teamName').val('');
    $('#teamCenterId').val(0);
    $('#teamPrefix').val('').prop('readonly', false).removeClass('bg-light is-valid is-invalid');
    $('#teamPrefixRequiredStar').removeClass('d-none');
    $('#teamPrefixValidationIcon').html('');
    $('#teamPrefixError').text('');
    $('#teamPrefixHelp').text('Required for new Teams. Uppercase, alphanumeric (A-Z, 0-9), max 10 chars. Immutable once assigned.');
    teamPrefixValid = false;
    updateTeamSaveButton();
    $('#teamModal').modal('show');
}

function saveTeam() {
    var data = {
        team_id: $('#teamId').val(),
        team_name: $('#teamName').val(),
        prefix: $('#teamPrefix').val(),
        center_id: $('#teamCenterId').val(),
        csrf_token: centersCsrfToken
    };

    $.ajax({
        url: '../api/save_team.php',
        method: 'POST',
        data: data,
        dataType: 'json',
        success: function(response) {
            if (response.success) {
                $('#teamModal').modal('hide');
                location.reload();
            } else {
                alert('Error saving team: ' + (response.message || 'Unknown error'));
            }
        },
        error: function(xhr) {
            var message = 'Error saving team';
            try {
                var response = JSON.parse(xhr.responseText);
                if (response.message) message = response.message;
            } catch (e) {}
            alert(message);
        }
    });
}

function deleteTeam(teamId, teamName) {
    if (!confirm('Are you sure you want to delete the team "' + teamName + '"?')) {
        return;
    }

    $.ajax({
        url: '../api/delete_team.php',
        method: 'POST',
        data: { team_id: teamId, csrf_token: centersCsrfToken },
        dataType: 'json',
        success: function(response) {
            if (response.success) {
                location.reload();
            } else {
                alert('Error deleting team: ' + (response.message || 'Unknown error'));
            }
        },
        error: function(xhr) {
            var message = 'Error deleting team';
            try {
                var response = JSON.parse(xhr.responseText);
                if (response.message) message = response.message;
            } catch (e) {}
            alert(message);
        }
    });
}

function deleteCenter(centerId, centerName) {
    deleteCenterId = centerId;
    $('#deleteCenterName').text(centerName);
    $('#deleteErrorMessage').text('');
    $('#confirmDeleteBtn').prop('disabled', false);
    $('#deleteModal').modal('show');
}

function confirmDelete() {
    $.ajax({
        url: '../api/delete_center.php',
        method: 'POST',
        data: { center_id: deleteCenterId, csrf_token: centersCsrfToken },
        dataType: 'json',
        success: function(response) {
            if (response.success) {
                alert('Center deleted successfully!');
                location.reload();
            } else {
                $('#deleteErrorMessage').text(response.message);
                $('#confirmDeleteBtn').prop('disabled', true);
            }
        },
        error: function(xhr) {
            var message = 'Error deleting center';
            try {
                var response = JSON.parse(xhr.responseText);
                if (response.message) {
                    message = response.message;
                }
            } catch (e) {}
            $('#deleteErrorMessage').text(message);
            $('#confirmDeleteBtn').prop('disabled', true);
        }
    });
}
</script>

<?php
    // Render the footer of the page. Please don't put any code after this part.
    render_footer();
?>
