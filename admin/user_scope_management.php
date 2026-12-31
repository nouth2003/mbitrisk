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
require_once(realpath(__DIR__ . '/../includes/rbac_sod.php'));

global $lang, $escaper;

$roleBadgeColor = static function (string $role): string {
    return match (strtoupper(trim($role))) {
        'GLOBAL_ADMIN', 'SYSTEM_ADMIN', 'ADMIN' => 'danger',
        'CENTER_DIRECTOR' => 'warning',
        'TEAM_LEAD' => 'info',
        'COORDINATOR', 'RISK_COORDINATOR' => 'success',
        default => 'secondary',
    };
};

$sod_violation_count = count(rbac_detect_sod_violations(null));
$sod_mode = rbac_sod_get_mode();
$sod_blocks = in_array($sod_mode, ['HARD', 'GRADUAL'], true);

// Get all centers with their teams
$db = db_open();
$stmt = $db->prepare("SELECT c.* FROM centers c ORDER BY c.name ASC");
$stmt->execute();
$centers = $stmt->fetchAll(PDO::FETCH_ASSOC);
db_close($db);

// Get teams for each center
foreach ($centers as &$center) {
    $db = db_open();
    $stmt = $db->prepare("SELECT value, name FROM team WHERE center_id = :center_id ORDER BY name ASC");
    $stmt->bindParam(':center_id', $center['id'], PDO::PARAM_INT);
    $stmt->execute();
    $center['teams'] = $stmt->fetchAll(PDO::FETCH_ASSOC);
    db_close($db);
}
unset($center);

// Get all users
$db = db_open();
$stmt = $db->prepare("SELECT value, name, email, enabled FROM user ORDER BY name ASC");
$stmt->execute();
$users = $stmt->fetchAll(PDO::FETCH_ASSOC);
db_close($db);

// Get existing RBAC assignments
$db = db_open();
$stmt = $db->prepare("
    SELECT ra.*, u.name as user_name, c.name as center_name, t.name as team_name
    FROM rbac_assignments ra
    LEFT JOIN user u ON ra.user_id = u.value
    LEFT JOIN centers c ON ra.center_id = c.id
    LEFT JOIN team t ON ra.team_id = t.value
    ORDER BY ra.role, c.name, t.name, u.name
");
$stmt->execute();
$assignments = $stmt->fetchAll(PDO::FETCH_ASSOC);
db_close($db);

?>

<div class="row">
    <div class="col-12 mt-2">
        <div class="card">
            <div class="card-header">
                <h4><?= $escaper->escapeHtml($lang['UserScopeManagement'] ?? 'User Scope Management (RBAC)') ?></h4>
            </div>
            <div class="card-body">
                <p class="text-muted">
                    Manage RBAC role assignments for users. Assign Global Admin, Center Director, Team Lead, or Risk Coordinator roles
                    with specific scope (Global, Center, or Team).
                    <a href="sod_violations_report.php">View SoD violations report</a>.
                    <a href="rbac_scope_audit.php">View RBAC audit trail</a>.
                </p>

                <?php if ($sod_violation_count > 0): ?>
                <div id="sodGlobalAlert" class="alert alert-<?= $sod_blocks ? 'danger' : 'warning' ?>" role="alert">
                    <strong>SoD:</strong> <?= (int) $sod_violation_count ?> existing assignment conflict(s) detected.
                    Mode: <strong><?= $escaper->escapeHtml($sod_mode) ?></strong>
                    <?= $sod_mode === 'GRADUAL' ? '(blocks new conflicts only)' : ($sod_mode === 'HARD' ? '(blocking)' : '') ?>.
                    <a href="sod_violations_report.php">View report</a>
                </div>
                <?php endif; ?>
                <div id="sodUserBanner" class="alert alert-danger d-none" role="alert">
                    <strong><i class="fa fa-exclamation-triangle"></i> SoD Conflict</strong>
                    <span id="sodUserBannerText"></span>
                </div>

                <!-- Add New Assignment Button -->
                <div class="d-flex justify-content-end mb-3">
                    <button type="button" class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#assignmentModal" onclick="openAssignmentModal()">
                        <i class="fa fa-plus"></i> Add New Assignment
                    </button>
                </div>

                <!-- Assignments Table -->
                <table class="table table-bordered table-striped" id="assignmentsTable">
                    <thead class="table-dark">
                        <tr>
                            <th>User</th>
                            <th>Role</th>
                            <th>Scope Type</th>
                            <th>Scope (Center/Team)</th>
                            <th style="width:120px;">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($assignments as $assignment): ?>
                        <tr>
                            <td>
                                <strong><?= $escaper->escapeHtml($assignment['user_name']) ?></strong>
                                <?php if (!$assignment['user_name']): ?>
                                    <span class="text-muted">(User ID: <?= (int)$assignment['user_id'] ?>)</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <span class="badge bg-<?= $roleBadgeColor((string) $assignment['role']) ?>">
                                    <?= $escaper->escapeHtml($assignment['role']) ?>
                                </span>
                            </td>
                            <td><?= $escaper->escapeHtml($assignment['scope_type']) ?></td>
                            <td>
                                <?php if ($assignment['scope_type'] === 'GLOBAL'): ?>
                                    <span class="text-muted">All</span>
                                <?php elseif ($assignment['scope_type'] === 'CENTER'): ?>
                                    <?= $escaper->escapeHtml($assignment['center_name'] ?? 'Unknown') ?>
                                <?php elseif ($assignment['scope_type'] === 'TEAM'): ?>
                                    <?= $escaper->escapeHtml($assignment['team_name'] ?? 'Unknown') ?>
                                <?php endif; ?>
                            </td>
                            <td>
                                <button type="button" class="btn btn-sm btn-outline-danger" onclick="deleteAssignment(<?= (int)$assignment['id'] ?>)">
                                    <i class="fa fa-trash"></i> Delete
                                </button>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                        <?php if (empty($assignments)): ?>
                        <tr>
                            <td colspan="5" class="text-center text-muted">No RBAC assignments found</td>
                        </tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<!-- Assignment Modal -->
<div class="modal fade" id="assignmentModal" tabindex="-1" role="dialog">
    <div class="modal-dialog modal-lg" role="document">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title">Add RBAC Assignment</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <form id="assignmentForm">
                    <div class="row">
                        <div class="col-md-6">
                            <div class="form-group mb-3">
                                <label for="user_id">User *</label>
                                <select id="user_id" name="user_id" class="form-select select2" required>
                                    <option value="">Select User</option>
                                    <?php foreach ($users as $user): ?>
                                        <option value="<?= (int)$user['value'] ?>">
                                            <?= $escaper->escapeHtml($user['name']) ?> (<?= $escaper->escapeHtml($user['email']) ?>)
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="form-group mb-3">
                                <label for="role">Role *</label>
                                <select id="role" name="role" class="form-select" required onchange="updateScopeOptions()">
                                    <option value="">Select Role</option>
                                    <option value="GLOBAL_ADMIN">Global Admin</option>
                                    <option value="CENTER_DIRECTOR">Center Director</option>
                                    <option value="TEAM_LEAD">Team Lead</option>
                                    <option value="COORDINATOR">Coordinator</option>
                                    <option value="RISK_SUPERVISOR">Risk Supervisor</option>
                                    <option value="AUDITOR">Auditor</option>
                                </select>
                            </div>
                        </div>
                    </div>
                    <div class="row">
                        <div class="col-md-6">
                            <div class="form-group mb-3">
                                <label for="scope_type">Scope Type *</label>
                                <select id="scope_type" name="scope_type" class="form-select" required onchange="updateScopeOptions()">
                                    <option value="">Select Scope Type</option>
                                    <option value="GLOBAL">Global</option>
                                    <option value="CENTER">Center</option>
                                    <option value="TEAM">Team</option>
                                </select>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="form-group mb-3">
                                <label for="scope_id">Scope (Center/Team) *</label>
                                <select id="scope_id" name="scope_id" class="form-select">
                                    <option value="">Select Scope Type First</option>
                                </select>
                            </div>
                        </div>
                    </div>
                </form>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-primary" onclick="saveAssignment()">Save Assignment</button>
            </div>
        </div>
    </div>
</div>

<script>
// Initialize Select2
$(document).ready(function() {
    try {
        if (typeof jQuery !== 'undefined' && jQuery.fn && typeof jQuery.fn.select2 === 'function') {
            $('.select2').select2({
                width: '100%',
                placeholder: 'Select User'
            });
        }
    } catch (e) {
        if (window.console && typeof console.warn === 'function') {
            console.warn('Select2 initialization failed; using native select.', e);
        }
    } finally {
        // Hide the theme preloader even if a non-critical widget fails.
        $('.preloader').fadeOut();
    }
});

// Open assignment modal
function openAssignmentModal() {
    document.getElementById('assignmentForm').reset();
    $('#user_id').val(null).trigger('change');
    updateScopeOptions();
    refreshSodForUser();
}

function refreshSodForUser() {
    const userId = $('#user_id').val();
    const banner = $('#sodUserBanner');
    const bannerText = $('#sodUserBannerText');
    banner.addClass('d-none');
    if (!userId) {
        return;
    }
    $.getJSON('../api/get_sod_violations.php', { user_id: userId }, function(res) {
        if (!res.success || !res.violations || !res.violations.length) {
            return;
        }
        const block = res.violations[0];
        const lines = (block.conflicts || []).map(function(c) {
            return c.role_1 + ' ↔ ' + c.role_2 + ': ' + (c.description || '');
        });
        bannerText.html('User has conflicting roles: ' + lines.join('; '));
        banner.removeClass('d-none');
    });
}

$('#user_id').on('change', refreshSodForUser);

// Update scope options based on scope type
function updateScopeOptions() {
    const scopeType = $('#scope_type').val();
    const scopeSelect = $('#scope_id');
    scopeSelect.empty();
    scopeSelect.append('<option value="">Select Scope</option>');

    if (scopeType === 'CENTER') {
        <?php foreach ($centers as $center): ?>
            scopeSelect.append('<option value="<?= (int)$center['id'] ?>"><?= $escaper->escapeJs($center['name']) ?></option>');
        <?php endforeach; ?>
    } else if (scopeType === 'TEAM') {
        <?php foreach ($centers as $center): ?>
            <?php foreach ($center['teams'] as $team): ?>
                scopeSelect.append('<option value="<?= (int)$team['value'] ?>"><?= $escaper->escapeJs($center['name'] . ' - ' . $team['name']) ?></option>');
            <?php endforeach; ?>
        <?php endforeach; ?>
    } else if (scopeType === 'GLOBAL') {
        scopeSelect.prop('disabled', true);
    } else {
        scopeSelect.prop('disabled', true);
    }

    scopeSelect.prop('disabled', scopeType === 'GLOBAL');
}

// Save assignment
function saveAssignment() {
    const formData = {
        user_id: $('#user_id').val(),
        role: $('#role').val(),
        scope_type: $('#scope_type').val(),
        scope_id: $('#scope_id').val()
    };

    if (!formData.user_id || !formData.role || !formData.scope_type) {
        alert('Please fill in all required fields');
        return;
    }

    if (formData.scope_type !== 'GLOBAL' && !formData.scope_id) {
        alert('Please select a scope');
        return;
    }

    $.ajax({
        url: '../api/rbac_assignment.php',
        method: 'POST',
        data: formData,
        dataType: 'json',
        success: function(response) {
            if (response.success) {
                let msg = response.message || 'Assignment saved successfully';
                if (response.sod_warning) {
                    msg += '\n\nSoD WARNING: ' + response.sod_warning;
                }
                alert(msg);
                location.reload();
            } else {
                alert('Error: ' + (response.message || 'Unknown error'));
            }
        },
        error: function(xhr) {
            let msg = 'Error saving assignment';
            try {
                const r = JSON.parse(xhr.responseText);
                if (r.message) {
                    msg = r.message;
                }
            } catch (e) {}
            alert(msg);
        }
    });
}

// Delete assignment
function deleteAssignment(id) {
    if (!confirm('Are you sure you want to delete this assignment?')) {
        return;
    }

    $.ajax({
        url: '../api/rbac_assignment.php',
        method: 'DELETE',
        data: { id: id },
        success: function(response) {
            if (response.success) {
                alert('Assignment deleted successfully');
                location.reload();
            } else {
                alert('Error: ' + response.message);
            }
        },
        error: function() {
            alert('Error deleting assignment');
        }
    });
}

// Get role badge color
function getRoleBadgeColor(role) {
    switch(role) {
        case 'GLOBAL_ADMIN': return 'danger';
        case 'CENTER_DIRECTOR': return 'warning';
        case 'TEAM_LEAD': return 'info';
        case 'COORDINATOR': return 'success';
        default: return 'secondary';
    }
}
</script>

<style>
.select2-container .select2-selection--single {
    height: 38px;
}
.select2-container--default .select2-selection--single .select2-selection__rendered {
    line-height: 38px;
}
</style>
