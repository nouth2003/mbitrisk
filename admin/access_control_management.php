<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
* License, v. 2.0. If a copy of the MPL was not distributed with this
* file, You can obtain one at http://mozilla.org/MPL/2.0/. */


    require_once(realpath(__DIR__ . '/require_admin.php'));
// Render the header and sidebar
require_once(realpath(__DIR__ . '/../includes/renderutils.php'));
render_header_and_sidebar(
    ['tabs:logic'],
    permissions: ['check_admin' => true],
    active_sidebar_menu: 'SystemAdmin',
    active_sidebar_submenu: 'UserScopeManagement',
    breadcrumb_title_key: 'UserScopeManagement'
);

// Include required functions
require_once(realpath(__DIR__ . '/../includes/functions.php'));
require_once(realpath(__DIR__ . '/../includes/rbac_scope.php'));
require_once(realpath(__DIR__ . '/../includes/rbac_unified_store.php'));

if (!defined('IN_SIMPLERISK')) {
    define('IN_SIMPLERISK', true);
}
if (file_exists(realpath(__DIR__ . '/../includes/csrf.php'))) {
    require_once realpath(__DIR__ . '/../includes/csrf.php');
}

global $lang, $escaper;

$csrf_token = function_exists('generate_csrf_token') ? generate_csrf_token() : '';

// Get centers and teams for dropdowns
$centers = get_centers_for_dropdown();
$teams = get_teams_for_dropdown();

$roles = rbac_store_get_assignable_roles();
if ($roles === []) {
    $roles = [
        'GLOBAL_ADMIN' => 'Global Administrator',
        'CENTER_DIRECTOR' => 'Center Director',
        'TEAM_LEAD' => 'Team Lead',
        'COORDINATOR' => 'Coordinator',
        'RISK_SUPERVISOR' => 'Risk Supervisor',
        'RISK_MGMT_VIEWER' => 'Risk Management Viewer',
    ];
}
?>

<div class="row">
    <div class="col-12 mt-2">
        <div class="card">
            <div class="card-header">
                <h4><?= $escaper->escapeHtml($lang['UserScopeManagement'] ?? 'User Role & Scope Management') ?></h4>
            </div>
            <div class="card-body">
                <p class="text-muted">
                    Manage user roles and data access scopes. This system supports multiple role assignments per user.
                    <a href="sod_violations_report.php">SoD violations report</a>.
                </p>

                <!-- Tabs Navigation -->
                <nav class="nav nav-tabs" id="scopeTabs" role="tablist">
                    <a class="nav-link active" id="organization-tab" data-bs-toggle="tab" data-bs-target="#organization" href="#organization" role="tab">
                        <i class="fa fa-sitemap"></i> Organization View
                    </a>
                    <a class="nav-link" id="user-tab" data-bs-toggle="tab" data-bs-target="#user" href="#user" role="tab">
                        <i class="fa fa-users"></i> User View
                    </a>
                    <a class="nav-link" id="import-tab" data-bs-toggle="tab" data-bs-target="#import" href="#import" role="tab">
                        <i class="fa fa-upload"></i> Bulk Import
                    </a>
                </nav>

                <!-- Tab Content -->
                <div class="tab-content mt-3" id="scopeTabsContent">
                    
                    <!-- ORGANIZATION VIEW TAB -->
                    <div class="tab-pane fade show active" id="organization" role="tabpanel">
                        <div class="alert alert-info">
                            <strong><i class="fa fa-info-circle"></i> Organization View:</strong>
                            Manage roles by organizational structure. Expand centers to see teams and assign roles.
                        </div>
                        
                        <div id="organizationTree">
                            <div class="text-center py-5">
                                <div class="spinner-border text-primary" role="status">
                                    <span class="visually-hidden">Loading...</span>
                                </div>
                                <p class="mt-2">Loading organization structure...</p>
                            </div>
                        </div>
                    </div>

                    <!-- USER VIEW TAB -->
                    <div class="tab-pane fade" id="user" role="tabpanel">
                        <div class="alert alert-info">
                            <strong><i class="fa fa-info-circle"></i> User View:</strong>
                            Search for users and view/manage their role assignments.
                        </div>
                        
                        <!-- Search User -->
                        <div class="row mb-3">
                            <div class="col-md-8">
                                <div class="input-group">
                                    <input type="text" class="form-control" id="userSearch" placeholder="Search by name or email...">
                                    <button class="btn btn-primary" type="button" onclick="searchUsers()">
                                        <i class="fa fa-search"></i> Search
                                    </button>
                                </div>
                            </div>
                            <div class="col-md-4">
                                <button class="btn btn-success w-100" onclick="openAssignModal()">
                                    <i class="fa fa-plus"></i> Assign Role
                                </button>
                            </div>
                        </div>
                        
                        <!-- User Results -->
                        <div id="userResults">
                            <div class="text-center py-5 text-muted">
                                <i class="fa fa-search fa-3x mb-3"></i>
                                <p>Search for a user to view their role assignments</p>
                            </div>
                        </div>
                    </div>

                    <!-- BULK IMPORT TAB -->
                    <div class="tab-pane fade" id="import" role="tabpanel">
                        <div class="alert alert-info">
                            <strong><i class="fa fa-info-circle"></i> Bulk Import:</strong>
                            Upload a CSV file to assign roles to multiple users at once.
                        </div>
                        
                        <div class="row">
                            <div class="col-md-6">
                                <div class="card">
                                    <div class="card-header">
                                        <h5>Upload CSV</h5>
                                    </div>
                                    <div class="card-body">
                                        <form id="importForm" enctype="multipart/form-data">
                                            <div class="mb-3">
                                                <label for="csvFile" class="form-label">CSV File</label>
                                                <input type="file" class="form-control" id="csvFile" accept=".csv" required>
                                                <small class="text-muted">Format: user_email, role, center, team</small>
                                            </div>
                                            <button type="submit" class="btn btn-primary">
                                                <i class="fa fa-upload"></i> Upload & Import
                                            </button>
                                        </form>
                                    </div>
                                </div>
                            </div>
                            <div class="col-md-6">
                                <div class="card">
                                    <div class="card-header">
                                        <h5>CSV Format</h5>
                                    </div>
                                    <div class="card-body">
                                        <p class="mb-2">Required columns:</p>
                                        <ul class="mb-3">
                                            <li><strong>user_email</strong>: User's email address</li>
                                            <li><strong>role</strong>: GLOBAL_ADMIN, CENTER_DIRECTOR, TEAM_LEAD, RISK_COORDINATOR</li>
                                            <li><strong>center</strong>: Center name (optional for GLOBAL roles)</li>
                                            <li><strong>team</strong>: Team name (optional for GLOBAL/CENTER roles)</li>
                                        </ul>
                                        <a href="#" class="btn btn-sm btn-outline-primary">
                                            <i class="fa fa-download"></i> Download Template
                                        </a>
                                    </div>
                                </div>
                            </div>
                        </div>
                        
                        <!-- Import Results -->
                        <div id="importResults" class="mt-3"></div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Assign Role Modal -->
<div class="modal fade" id="assignModal" tabindex="-1" aria-labelledby="assignModalTitle" aria-hidden="true">
    <div class="modal-dialog modal-lg">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="assignModalTitle" style="color: red;">Assign Role</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <form id="assignForm">
                <div class="modal-body">
                    <input type="hidden" id="assignmentId" value="0">
                    <input type="hidden" id="contextCenterId" value="">
                    <input type="hidden" id="contextTeamId" value="">
                    <input type="hidden" id="isContextMode" value="false">
                    
                    <div class="mb-3">
                        <label for="userId" class="form-label">User <span class="text-danger">*</span></label>
                        <select class="form-select" id="userId" required>
                            <option value="">-- Select User --</option>
                        </select>
                    </div>
                    
                    <div class="mb-3">
                        <label for="role" class="form-label">Role <span class="text-danger">*</span></label>
                        <select class="form-select" id="role" required onchange="toggleScopeFields()">
                            <option value="">-- Select Role --</option>
                            <?php foreach ($roles as $roleKey => $roleName): ?>
                            <option value="<?= $escaper->escapeHtml($roleKey) ?>"><?= $escaper->escapeHtml($roleName) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    
                    <div class="mb-3" id="contextDisplay" style="display: none;">
                        <label class="form-label">Assignment Scope</label>
                        <div class="alert alert-info">
                            <i class="fas fa-lock me-2"></i>
                            <span id="contextText"></span>
                        </div>
                    </div>
                    
                    <div class="mb-3" id="scopeTypeField">
                        <label for="scopeType" class="form-label">Scope Type <span class="text-danger">*</span></label>
                        <select class="form-select" id="scopeType" required onchange="toggleScopeFields()">
                            <option value="">-- Select Scope --</option>
                            <option value="GLOBAL">GLOBAL</option>
                            <option value="CENTER">CENTER</option>
                            <option value="TEAM">TEAM</option>
                        </select>
                    </div>
                    
                    <div class="mb-3" id="centerField" style="display: none;">
                        <label for="centerId" class="form-label">Center <span class="text-danger">*</span></label>
                        <select class="form-select" id="centerId">
                            <option value="">-- Select Center --</option>
                            <?php foreach ($centers as $center): ?>
                            <option value="<?= $center['id'] ?>"><?= $escaper->escapeHtml($center['name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    
                    <div class="mb-3" id="teamField" style="display: none;">
                        <label for="teamId" class="form-label">Team <span class="text-danger">*</span></label>
                        <select class="form-select" id="teamId">
                            <option value="">-- Select Team --</option>
                            <?php foreach ($teams as $team): ?>
                            <option value="<?= $team['id'] ?>"><?= $escaper->escapeHtml($team['name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    
                    <div class="alert alert-warning d-none" id="validationMessage"></div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary">Save Assignment</button>
                </div>
            </form>
        </div>
    </div>
</div>

<style>
.organization-tree {
    border-left: 2px solid #dee2e6;
    margin-left: 20px;
    padding-left: 20px;
}

.center-node {
    margin-bottom: 20px;
}

.center-header {
    display: flex;
    align-items: center;
    padding: 10px 15px;
    background: #f8f9fa;
    border-radius: 5px;
    cursor: pointer;
    transition: background 0.2s;
}

.center-header:hover {
    background: #e9ecef;
}

.center-header .toggle-icon {
    margin-right: 10px;
    transition: transform 0.2s;
}

.center-header.expanded .toggle-icon {
    transform: rotate(90deg);
}

.team-node {
    margin-left: 30px;
    margin-top: 10px;
    padding: 8px 12px;
    background: #fff;
    border: 1px solid #dee2e6;
    border-radius: 4px;
    display: flex;
    justify-content: space-between;
    align-items: center;
}

.role-badge {
    font-size: 0.85em;
    padding: 2px 8px;
    border-radius: 12px;
}
</style>

<script>
const rbacCsrfToken = <?= json_encode($csrf_token) ?>;
let assignModalReturnFocus = null;

function showAssignModal() {
    const el = document.getElementById('assignModal');
    if (!el) {
        return;
    }
    if (typeof bootstrap !== 'undefined' && bootstrap.Modal) {
        bootstrap.Modal.getOrCreateInstance(el).show();
    } else {
        $('#assignModal').modal('show');
    }
}

function hideAssignModal(done) {
    const el = document.getElementById('assignModal');
    if (!el) {
        if (typeof done === 'function') {
            done();
        }
        return;
    }
    if (document.activeElement && el.contains(document.activeElement)) {
        document.activeElement.blur();
    }
    const runDone = function() {
        if (typeof done === 'function') {
            done();
        }
    };
    if (typeof bootstrap !== 'undefined' && bootstrap.Modal) {
        const inst = bootstrap.Modal.getInstance(el) || bootstrap.Modal.getOrCreateInstance(el);
        $(el).one('hidden.bs.modal', runDone);
        inst.hide();
    } else {
        $(el).one('hidden.bs.modal', runDone);
        $('#assignModal').modal('hide');
    }
}

$(document).ready(function() {
    const assignModalEl = document.getElementById('assignModal');
    if (assignModalEl) {
        assignModalEl.addEventListener('show.bs.modal', function() {
            assignModalReturnFocus = document.activeElement;
        });
        assignModalEl.addEventListener('hidden.bs.modal', function() {
            const target = assignModalReturnFocus;
            assignModalReturnFocus = null;
            if (target && typeof target.focus === 'function' && document.contains(target)) {
                target.focus();
            }
        });
    }

    // Load organization tree when tab is shown (including return visits)
    $('#organization-tab').on('shown.bs.tab', function() {
        loadOrganizationTree();
    });

    // Bootstrap does not fire shown.bs.tab for the initially active tab on page load
    if ($('#organization').hasClass('active') || $('#organization-tab').hasClass('active') || $('#organization-tab').hasClass('primary-tab')) {
        loadOrganizationTree();
    }
    
    // Handle import form submission
    $('#importForm').on('submit', function(e) {
        e.preventDefault();
        handleImport();
    });
    
    // Handle assign form submission
    $('#assignForm').on('submit', function(e) {
        e.preventDefault();
        saveAssignment();
    });
});

// Load organization tree
function loadOrganizationTree() {
    $.ajax({
        url: '../api/get_organization_tree.php',
        method: 'GET',
        dataType: 'json',
        success: function(response) {
            if (response && response.success) {
                renderOrganizationTree(response.centers || []);
            } else {
                const msg = (response && (response.message || response.error)) ? (response.message || response.error) : 'Unknown error';
                $('#organizationTree').html('<div class="alert alert-danger">Error loading organization: ' + msg + '</div>');
            }
        },
        error: function(xhr, textStatus) {
            let msg = 'Error loading organization tree';
            if (xhr.responseJSON && (xhr.responseJSON.message || xhr.responseJSON.error)) {
                msg += ': ' + (xhr.responseJSON.message || xhr.responseJSON.error);
            } else if (textStatus === 'parsererror') {
                msg += ': invalid JSON response (check server logs)';
            } else if (xhr.status) {
                msg += ' (HTTP ' + xhr.status + ')';
            }
            $('#organizationTree').html('<div class="alert alert-danger">' + msg + '</div>');
        }
    });
}

// Render organization tree
function renderOrganizationTree(centers) {
    let html = '';
    
    centers.forEach(function(center) {
        html += `
            <div class="center-node">
                <div class="center-header" onclick="toggleCenter(this, ${center.id})">
                    <i class="fa fa-chevron-right toggle-icon"></i>
                    <strong>${center.name}</strong>
                    <span class="badge bg-secondary ms-2">${center.prefix || ''}</span>
                    <button class="btn btn-sm btn-outline-primary ms-auto" onclick="event.stopPropagation(); openAssignModalForCenter(${center.id})">
                        <i class="fa fa-user-plus"></i> Assign Role
                    </button>
                </div>
                <div class="center-teams" style="display: none;">
                    ${renderTeams(center.teams, center.id)}
                </div>
            </div>
        `;
    });
    
    $('#organizationTree').html(html || '<div class="text-center text-muted py-5">No centers found</div>');
}

// Render teams
function renderTeams(teams, centerId) {
    if (!teams || teams.length === 0) {
        return '<div class="text-muted ms-4">No teams assigned</div>';
    }
    
    let html = '';
    teams.forEach(function(team) {
        html += `
            <div class="team-node">
                <span>${team.name}</span>
                <button class="btn btn-sm btn-outline-success" onclick="openAssignModalForTeam(${centerId}, ${team.id})">
                    <i class="fa fa-user-plus"></i> Assign Head
                </button>
            </div>
        `;
    });
    
    return html;
}

// Toggle center expansion
function toggleCenter(header, centerId) {
    $(header).toggleClass('expanded');
    $(header).siblings('.center-teams').slideToggle();
    
    // Lazy load teams if not loaded
    if ($(header).data('loaded') !== 'true') {
        loadTeamsForCenter(centerId, header);
        $(header).data('loaded', 'true');
    }
}

// Load teams for center
function loadTeamsForCenter(centerId, header) {
    $.ajax({
        url: '../api/get_teams_for_center.php',
        method: 'GET',
        data: { center_id: centerId },
        dataType: 'json',
        success: function(response) {
            if (response.success) {
                const teamsHtml = renderTeams(response.teams, centerId);
                $(header).siblings('.center-teams').html(teamsHtml);
            }
        }
    });
}

// Search users
let currentPage = 1;
let perPage = 20;
let currentQuery = '';

function searchUsers(page = 1) {
    const query = $('#userSearch').val();
    
    if (query.length < 2) {
        $('#userResults').html('<div class="text-center text-muted py-5">Enter at least 2 characters to search</div>');
        return;
    }
    
    currentPage = page;
    currentQuery = query;
    
    $.ajax({
        url: '../api/search_users.php',
        method: 'GET',
        data: { q: query, page: page, per_page: perPage },
        dataType: 'json',
        success: function(response) {
            if (response.success) {
                renderUserResults(response.users, response.pagination);
            } else {
                $('#userResults').html('<div class="alert alert-danger">Error: ' + response.message + '</div>');
            }
        },
        error: function() {
            $('#userResults').html('<div class="alert alert-danger">Error searching users</div>');
        }
    });
}

// Render user results
function renderUserResults(users, pagination) {
    if (!users || users.length === 0) {
        $('#userResults').html('<div class="text-center text-muted py-5">No users found</div>');
        return;
    }
    
    let html = '<table class="table table-bordered table-striped"><thead class="table-dark"><tr><th style="color: white;">User</th><th style="color: white;">Roles</th><th style="color: white;">Actions</th></tr></thead><tbody>';
    
    users.forEach(function(user) {
        html += `
            <tr>
                <td>
                    <strong>${user.name}</strong><br>
                    <small class="text-muted">${user.email}</small>
                </td>
                <td>${renderUserRoles(user.roles)}</td>
                <td>
                    <button class="btn btn-sm btn-primary" onclick="openAssignModalForUser(${user.id})">
                        <i class="fa fa-plus"></i> Add Role
                    </button>
                </td>
            </tr>
        `;
    });
    
    html += '</tbody></table>';
    
    // Add pagination controls
    if (pagination && pagination.total_pages > 1) {
        html += renderPaginationControls(pagination);
    }
    
    $('#userResults').html(html);
}

// Render pagination controls
function renderPaginationControls(pagination) {
    let html = '<nav aria-label="Page navigation" class="mt-3"><ul class="pagination justify-content-center">';
    
    // Previous button
    html += `<li class="page-item ${pagination.page === 1 ? 'disabled' : ''}">
        <a class="page-link" href="#" onclick="event.preventDefault(); searchUsers(${pagination.page - 1})">Previous</a>
    </li>`;
    
    // Page numbers
    for (let i = 1; i <= pagination.total_pages; i++) {
        html += `<li class="page-item ${i === pagination.page ? 'active' : ''}">
            <a class="page-link" href="#" onclick="event.preventDefault(); searchUsers(${i})">${i}</a>
        </li>`;
    }
    
    // Next button
    html += `<li class="page-item ${pagination.page === pagination.total_pages ? 'disabled' : ''}">
        <a class="page-link" href="#" onclick="event.preventDefault(); searchUsers(${pagination.page + 1})">Next</a>
    </li>`;
    
    html += '</ul></nav>';
    
    // Add info text
    html += `<div class="text-center text-muted mt-2">
        Showing ${((pagination.page - 1) * pagination.per_page) + 1} to ${Math.min(pagination.page * pagination.per_page, pagination.total)} of ${pagination.total} users
    </div>`;
    
    return html;
}

// Render user roles
function renderUserRoles(roles) {
    if (!roles || roles.length === 0) {
        return '<span class="badge bg-warning text-dark">No roles</span>';
    }
    
    let html = '';
    roles.forEach(function(role) {
        html += `<span class="badge bg-primary me-1">${role.role} (${role.scope_type})</span>`;
    });
    
    return html;
}

// Open assign modal
function openAssignModal() {
    $('#assignModalTitle').text('Assign Role');
    $('#assignForm')[0].reset();
    $('#assignmentId').val('0');
    
    // Reset context mode and enable all fields
    $('#isContextMode').val('false');
    $('#contextCenterId').val('');
    $('#contextTeamId').val('');
    
    // Reset context display and enable all fields for manual assignment
    $('#contextDisplay').hide();
    $('#scopeTypeField').show();
    $('#centerField').hide();
    $('#teamField').hide();
    $('#scopeType').prop('disabled', false);
    $('#centerId').prop('disabled', false);
    $('#teamId').prop('disabled', false);
    
    loadUsersDropdown();
    showAssignModal();
}

// Open assign modal for center
function openAssignModalForCenter(centerId) {
    openAssignModal();
    
    // Set context mode and lock fields
    $('#isContextMode').val('true');
    $('#contextCenterId').val(centerId);
    $('#contextTeamId').val('');
    
    // Set values
    $('#role').val('CENTER_DIRECTOR');
    $('#scopeType').val('CENTER');
    $('#centerId').val(centerId);
    
    // Get center name for display
    const centerName = $('#centerId option:selected').text();
    
    // Show context display and hide locked fields
    $('#contextDisplay').show();
    $('#contextText').text(`Center: ${centerName}`);
    $('#scopeTypeField').hide();
    $('#centerField').hide();
    $('#teamField').hide();
    
    // Update modal title
    $('#assignModalTitle').text('Assign Center Director');
    
    // Fetch existing CENTER_DIRECTOR assignment for this center
    $.ajax({
        url: '../api/get_assignment.php',
        method: 'GET',
        data: {
            scope_type: 'CENTER',
            center_id: centerId,
            role: 'CENTER_DIRECTOR'
        },
        dataType: 'json',
        success: function(response) {
            if (response.success && response.assignments && response.assignments.length > 0) {
                // Select the existing assignment's user and set assignment_id for update
                const assignment = response.assignments[0];
                console.log('Found assignment:', assignment);
                
                // Wait for dropdown to be populated, then set user
                setTimeout(function() {
                    $('#userId').val(assignment.user_id);
                    $('#userId').trigger('change');
                    $('#assignmentId').val(assignment.id);
                    
                    // Debug: Log the selected user ID
                    console.log('Set userId to:', assignment.user_id);
                    console.log('Current userId value:', $('#userId').val());
                }, 500); // Wait 500ms for dropdown to load
            } else {
                console.log('No existing assignment found');
            }
        }
    });
}

// Open assign modal for team
function openAssignModalForTeam(centerId, teamId) {
    openAssignModal();
    
    // Set context mode and lock fields
    $('#isContextMode').val('true');
    $('#contextCenterId').val(centerId);
    $('#contextTeamId').val(teamId);
    
    // Set values
    $('#role').val('TEAM_LEAD');
    $('#scopeType').val('TEAM');
    $('#centerId').val(centerId);
    $('#teamId').val(teamId);
    
    // Get center and team names for display
    const centerName = $('#centerId option:selected').text();
    const teamName = $('#teamId option:selected').text();
    
    // Show context display and hide locked fields
    $('#contextDisplay').show();
    $('#contextText').text(`Center: ${centerName} / Team: ${teamName}`);
    $('#scopeTypeField').hide();
    $('#centerField').hide();
    $('#teamField').hide();
    
    // Update modal title
    $('#assignModalTitle').text('Assign Team Lead');
    
    // Fetch existing TEAM_LEAD assignment for this team
    $.ajax({
        url: '../api/get_assignment.php',
        method: 'GET',
        data: {
            scope_type: 'TEAM',
            center_id: centerId,
            team_id: teamId,
            role: 'TEAM_LEAD'
        },
        dataType: 'json',
        success: function(response) {
            if (response.success && response.assignments && response.assignments.length > 0) {
                // Select the existing assignment's user and set assignment_id for update
                const assignment = response.assignments[0];
                console.log('Found team assignment:', assignment);
                
                // Wait for dropdown to be populated, then set user
                setTimeout(function() {
                    $('#userId').val(assignment.user_id);
                    $('#userId').trigger('change');
                    $('#assignmentId').val(assignment.id);
                    
                    // Debug: Log the selected user ID
                    console.log('Set userId to:', assignment.user_id);
                    console.log('Current userId value:', $('#userId').val());
                }, 500); // Wait 500ms for dropdown to load
            } else {
                console.log('No existing team assignment found');
            }
        }
    });
}

// Open assign modal for user
function openAssignModalForUser(userId) {
    openAssignModal();
    $('#userId').val(userId);
}

// Load users dropdown
function loadUsersDropdown() {
    $.ajax({
        url: '../api/get_users_dropdown.php',
        method: 'GET',
        dataType: 'json',
        success: function(response) {
            if (response.success) {
                let html = '<option value="">-- Select User --</option>';
                response.users.forEach(function(user) {
                    html += `<option value="${user.id}">${user.name} (${user.email})</option>`;
                });
                $('#userId').html(html);
            }
        }
    });
}

// Toggle scope fields based on role
function toggleScopeFields() {
    const role = $('#role').val();
    const scopeType = $('#scopeType').val();
    
    $('#scopeTypeField').show();
    $('#centerField').hide();
    $('#teamField').hide();
    
    if (scopeType === 'CENTER') {
        $('#centerField').show();
    } else if (scopeType === 'TEAM') {
        $('#centerField').show();
        $('#teamField').show();
    } else if (scopeType === 'GLOBAL') {
        $('#scopeTypeField').hide();
    }
    
    validateAssignment();
}

// Validate assignment
function validateAssignment() {
    const role = $('#role').val();
    const scopeType = $('#scopeType').val();
    const centerId = $('#centerId').val();
    const teamId = $('#teamId').val();
    
    const validationMsg = $('#validationMessage');
    let errors = [];
    
    if (role === 'CENTER_DIRECTOR' && scopeType !== 'CENTER') {
        errors.push('CENTER_DIRECTOR must have CENTER scope');
    }
    
    if (role === 'TEAM_LEAD' && scopeType !== 'TEAM') {
        errors.push('Team Lead must have TEAM scope');
    }
    
    if (scopeType === 'CENTER' && !centerId) {
        errors.push('CENTER scope requires a center');
    }
    
    if (scopeType === 'TEAM' && (!centerId || !teamId)) {
        errors.push('TEAM scope requires both center and team');
    }
    
    if (errors.length > 0) {
        validationMsg.removeClass('d-none').html('<strong>Validation Errors:</strong><ul>' + errors.map(e => '<li>' + e + '</li>').join('') + '</ul>');
        return false;
    } else {
        validationMsg.addClass('d-none');
        return true;
    }
}

// Save assignment
function saveAssignment() {
    if (!validateAssignment()) {
        return;
    }
    
    const data = {
        assignment_id: $('#assignmentId').val(),
        user_id: $('#userId').val(),
        role: $('#role').val(),
        scope_type: $('#scopeType').val(),
        center_id: $('#centerId').val() || null,
        team_id: $('#teamId').val() || null,
        context_center_id: $('#contextCenterId').val() || null,
        context_team_id: $('#contextTeamId').val() || null,
        is_context_mode: $('#isContextMode').val() === 'true',
        csrf_token: rbacCsrfToken
    };
    
    $.ajax({
        url: '../api/save_assignment.php',
        method: 'POST',
        data: data,
        dataType: 'json',
        success: function(response) {
            if (response.success) {
                let msg = response.message || 'Assignment saved successfully!';
                if (response.sod_warning && msg.indexOf(response.sod_warning) === -1) {
                    msg += '\n\nSoD WARNING: ' + response.sod_warning;
                }
                hideAssignModal(function() {
                    alert(msg);
                    loadOrganizationTree();
                });
            } else {
                let msg = response.message || 'Save failed';
                if (response.error_code === 'SOD_VIOLATION') {
                    msg = 'SoD blocked: ' + msg;
                }
                alert('Error: ' + msg);
            }
        },
        error: function(xhr) {
            let msg = 'Error saving assignment';
            try {
                const r = xhr.responseJSON || JSON.parse(xhr.responseText);
                if (r.message) {
                    msg = r.message;
                } else if (r.error) {
                    msg = r.error;
                }
            } catch (e) {}
            alert(msg);
        }
    });
}

// Handle import
function handleImport() {
    const formData = new FormData();
    formData.append('csv_file', $('#csvFile')[0].files[0]);
    if (rbacCsrfToken) {
        formData.append('csrf_token', rbacCsrfToken);
    }
    
    $.ajax({
        url: '../api/import_assignments.php',
        method: 'POST',
        data: formData,
        processData: false,
        contentType: false,
        dataType: 'json',
        success: function(response) {
            if (response.success) {
                $('#importResults').html('<div class="alert alert-success">Import completed successfully! ' + response.imported + ' assignments imported.</div>');
            } else {
                $('#importResults').html('<div class="alert alert-danger">Error: ' + response.message + '</div>');
            }
        },
        error: function() {
            $('#importResults').html('<div class="alert alert-danger">Error importing assignments</div>');
        }
    });
}
</script>

<?php
// Render the footer
render_footer();
?>
