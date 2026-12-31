<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

require_once(realpath(__DIR__ . '/review_cycles.php'));

function review_cycle_csrf_field(): string {
    if (!function_exists('generate_csrf_token')) {
        return '';
    }
    return '<input type="hidden" name="csrf_token" value="' . htmlspecialchars(generate_csrf_token(), ENT_QUOTES, 'UTF-8') . '">';
}

function review_cycle_csrf_valid(): bool {
    return function_exists('validate_csrf_token') && validate_csrf_token();
}

/***********************************************
 * FUNCTION: CYCLE STATUS BADGE               *
 * Returns HTML badge for a cycle status       *
 ***********************************************/
function render_cycle_status_badge($status, $size = '') {
    $map = [
        'Draft'             => 'bg-secondary',
        'Submitted'         => 'bg-warning text-dark',
        'Level1 Reviewing'  => 'bg-info text-dark',
        'In Review'         => 'bg-info',
        'Approved'          => 'bg-success',
        'Rejected'          => 'bg-danger',
    ];
    $fs = $size === 'lg' ? ' fs-6' : '';

    // Waiting Level2 — brand color per governance UI spec
    if ($status === 'Waiting Level2') {
        $style = 'background-color:#27a9e3;color:#fff;';
        $bell = '<i class="fas fa-bell bell-animation text-danger"></i> ';
        return "<span class=\"badge{$fs}\" style=\"{$style}\">{$bell}{$status}</span>";
    }

    $class = $map[$status] ?? 'bg-secondary';

    // Add bell icon for statuses that need attention
    if (in_array($status, ['Submitted', 'Level1 Reviewing'], true)) {
        return "<span class=\"badge {$class}{$fs}\"><i class=\"fas fa-bell bell-animation text-danger\"></i> {$status}</span>";
    }

    return "<span class=\"badge {$class}{$fs}\">{$status}</span>";
}

/***********************************************
 * FUNCTION: RISK SCORE COLOR CLASS            *
 * Returns CSS class based on risk score       *
 ***********************************************/
function render_risk_score_class($score) {
    if ($score === null || $score === '') return '';
    $s = (float)$score;
    if ($s >= 7) return 'text-danger fw-bold';
    if ($s >= 4) return 'text-warning fw-bold';
    return 'text-success';
}

/***********************************************
 * FUNCTION: FORMAT SCORE VALUE                *
 * Returns formatted score or dash             *
 ***********************************************/
function render_score_value($value, $decimals = 1) {
    if ($value === null || $value === '') return '—';
    return number_format((float)$value, $decimals);
}

/***********************************************
 * FUNCTION: FORMAT NUMERIC VALUE              *
 * Returns float value or dash                 *
 ***********************************************/
function render_numeric_value($value) {
    if ($value === null || $value === '') return '—';
    return (float)$value;
}

/***********************************************
 * FUNCTION: RISK STATUS BADGE                 *
 * Returns HTML badge for a risk status        *
 ***********************************************/
function render_risk_status_badge($status, $size = '') {
    $class = ($status === 'Closed') ? 'bg-secondary' : 'bg-primary';
    $sm = $size === 'sm' ? ' badge-sm' : '';
    global $escaper;
    return "<span class=\"badge {$class}{$sm}\">" . $escaper->escapeHtml($status) . "</span>";
}

/***********************************************
 * FUNCTION: AUDIT ACTION BADGE CLASS          *
 * Returns badge class for audit log action    *
 ***********************************************/
function get_audit_action_badge_class($action) {
    $map = [
        'cycle_created'       => 'bg-info',
        'cycle_updated'       => 'bg-secondary',
        'cycle_submitted'     => 'bg-primary',
        'cycle_approved'      => 'bg-success',
        'cycle_rejected'      => 'bg-danger',
        'cycle_draft'         => 'bg-secondary',
        'risk_added'          => 'bg-info',
        'risk_removed'        => 'bg-warning',
        'snapshot_created'    => 'bg-success',
        'edit_blocked'        => 'bg-danger',
        'admin_override'      => 'bg-danger',
        'add_risk_blocked'    => 'bg-warning',
        'remove_risk_blocked' => 'bg-warning',
        'transition_blocked'  => 'bg-warning',
    ];
    return $map[$action] ?? 'bg-secondary';
}

/*=============================================================
 * POST ACTION HANDLERS
 *=============================================================*/

/***********************************************
 * FUNCTION: HANDLE CREATE CYCLE POST          *
 ***********************************************/
function handle_create_cycle_post() {
    $cycle_name    = trim(get_param("POST", "cycle_name", ""));
    $center_id     = (int)get_param("POST", "center_id", 0);
    $year          = (int)get_param("POST", "year", date('Y'));
    $framework_ids = isset($_POST['framework_ids']) ? array_map('intval', $_POST['framework_ids']) : [];

    if ($cycle_name === '' || $center_id <= 0) {
        set_alert(true, "bad", "Cycle name and center are required.");
    } else {
        $center_name = get_center_name_by_id($center_id);
        $result = create_review_cycle($cycle_name, $center_id, $center_name, $year, $framework_ids);
        if ($result['success']) {
            set_alert(true, "good", "Review Cycle created successfully.");
        } else {
            set_alert(true, "bad", $result['message']);
        }
    }
    refresh();
}

/***********************************************
 * FUNCTION: HANDLE DELETE CYCLE POST          *
 ***********************************************/
function handle_delete_cycle_post() {
    if (!review_cycle_csrf_valid()) {
        set_alert(true, 'bad', 'Invalid request - CSRF token validation failed.');
        refresh();
        return;
    }
    $cycle_id = (int)get_param("POST", "cycle_id", 0);
    $result = delete_review_cycle($cycle_id);
    if ($result['success']) {
        set_alert(true, "good", "Review Cycle deleted.");
    } else {
        set_alert(true, "bad", $result['message']);
    }
    refresh();
}

/***********************************************
 * FUNCTION: HANDLE UPDATE CYCLE POST          *
 ***********************************************/
function handle_update_cycle_post($cycle_id) {
    $cycle_name    = trim(get_param("POST", "cycle_name", ""));
    $center_id     = (int)get_param("POST", "center_id", 0);
    $framework_ids = isset($_POST['framework_ids']) ? array_map('intval', $_POST['framework_ids']) : [];
    $result = update_review_cycle($cycle_id, $cycle_name, $center_id, $framework_ids);
    if ($result['success']) {
        set_alert(true, "good", "Cycle updated.");
    } else {
        set_alert(true, "bad", $result['message']);
    }
    refresh();
}

/***********************************************
 * FUNCTION: HANDLE CENTER CRUD POST           *
 ***********************************************/
function handle_center_crud_post() {
    $action = get_param("POST", "center_action", "");
    $name   = trim(get_param("POST", "center_name_val", ""));
    $id     = (int)get_param("POST", "center_id_val", 0);

    switch ($action) {
        case 'add':
            $result = add_review_cycle_center($name);
            break;
        case 'update':
            $result = update_review_cycle_center($id, $name);
            break;
        case 'delete':
            $result = delete_review_cycle_center($id);
            break;
        default:
            $result = ['success' => false, 'message' => 'Invalid action.'];
    }
    if ($result['success']) {
        set_alert(true, "good", "Center " . $action . "d successfully.");
    } else {
        set_alert(true, "bad", $result['message']);
    }
    refresh();
}

/***********************************************
 * FUNCTION: HANDLE FRAMEWORK CRUD POST        *
 ***********************************************/
function handle_framework_crud_post() {
    $action = get_param("POST", "framework_action", "");
    $name   = trim(get_param("POST", "framework_name_val", ""));
    $id     = (int)get_param("POST", "framework_id_val", 0);

    switch ($action) {
        case 'add':
            $result = add_review_cycle_framework($name);
            break;
        case 'update':
            $result = update_review_cycle_framework($id, $name);
            break;
        case 'delete':
            $result = delete_review_cycle_framework($id);
            break;
        default:
            $result = ['success' => false, 'message' => 'Invalid action.'];
    }
    if ($result['success']) {
        set_alert(true, "good", "Framework " . $action . "d successfully.");
    } else {
        set_alert(true, "bad", $result['message']);
    }
    refresh();
}

/***********************************************
 * FUNCTION: HANDLE ADD SELECTED RISKS POST    *
 ***********************************************/
function handle_add_selected_risks_post($cycle_id) {
    $selected = isset($_POST['selected_risk_ids']) ? $_POST['selected_risk_ids'] : [];
    if (!empty($selected)) {
        $internal_ids = array_map('intval', $selected);
        $result = add_risks_to_cycle($cycle_id, $internal_ids);
        if ($result['added'] > 0) {
            set_alert(true, "good", "Added {$result['added']} risk(s) to cycle.");
        }
        if (!empty($result['errors'])) {
            set_alert(true, "bad", implode("; ", $result['errors']));
        }
    } else {
        set_alert(true, "bad", "No risks selected.");
    }
    refresh();
}

/***********************************************
 * FUNCTION: HANDLE REMOVE RISK POST           *
 ***********************************************/
function handle_remove_risk_post($cycle_id) {
    $risk_id = (int)get_param("POST", "risk_id", 0);
    $result = remove_risk_from_cycle($cycle_id, $risk_id);
    if ($result['success']) {
        set_alert(true, "good", "Risk removed from cycle.");
    } else {
        set_alert(true, "bad", $result['message']);
    }
    refresh();
}

/***********************************************
 * FUNCTION: HANDLE TRANSITION STATUS POST     *
 ***********************************************/
function handle_transition_status_post($cycle_id, $is_admin) {
    if (!review_cycle_csrf_valid()) {
        set_alert(true, 'bad', 'Invalid request - CSRF token validation failed.');
        refresh();
        return;
    }
    $new_status    = get_param("POST", "new_status", "");
    $comment       = trim(get_param("POST", "approval_comment", ""));
    $admin_override = isset($_POST['admin_override']) && $is_admin;
    $result = transition_review_cycle($cycle_id, $new_status, $comment, $admin_override);
    if ($result['success']) {
        set_alert(true, "good", $result['message']);
    } else {
        set_alert(true, "bad", $result['message']);
    }
    refresh();
}

/***********************************************
 * FUNCTION: REVIEW CYCLE APPROVAL PAGE ACTIVE *
 ***********************************************/
function review_cycle_approval_workflow_visible($status) {
    return in_array($status, ['Level1 Reviewing', 'Waiting Level2', 'Approved', 'Rejected'], true);
}

/***********************************************
 * FUNCTION: ENFORCE REVIEW CYCLE VIEW ACCESS  *
 * Admin, creator, assigned reviewer, or RBAC  *
 * scope (center / team risks in cycle).       *
 * Returns cycle row or redirects and exits    *
 ***********************************************/
function review_cycle_enforce_view_access($cycle_id) {
    $cycle_id = (int)$cycle_id;
    if ($cycle_id <= 0) {
        header('Location: review_cycles.php');
        exit;
    }

    $cycle = get_review_cycle($cycle_id);
    if (!$cycle) {
        set_alert(true, 'bad', 'Review Cycle not found.');
        header('Location: review_cycles.php');
        exit;
    }

    $current_user_id = isset($_SESSION['uid']) ? (int)$_SESSION['uid'] : 0;

    if (!review_cycle_user_can_view($current_user_id, $cycle)) {
        set_alert(true, 'bad', 'You do not have permission to view this review cycle.');
        header('Location: review_cycles.php');
        exit;
    }

    return $cycle;
}

/***********************************************
 * FUNCTION: RENDER REVIEW CYCLE SUBNAV        *
 ***********************************************/
function render_review_cycle_subnav($cycle_id, $cycle, $active_tab) {
    global $escaper;
    $cycle_id = (int)$cycle_id;
    $title = $escaper->escapeHtml($cycle['cycle_name'] ?: 'Cycle #' . $cycle_id);
    $show_approval = review_cycle_approval_workflow_visible($cycle['status']);

    ob_start();
    ?>
    <ul class="nav nav-tabs mb-3">
        <li class="nav-item">
            <a class="nav-link<?= $active_tab === 'detail' ? ' active' : '' ?>"
               href="review_cycle_detail.php?id=<?= $cycle_id ?>">
                <i class="fas fa-list"></i> Cycle Details
            </a>
        </li>
        <?php if ($show_approval): ?>
        <li class="nav-item">
            <a class="nav-link<?= $active_tab === 'approval' ? ' active' : '' ?>"
               href="review_cycle_approval.php?id=<?= $cycle_id ?>">
                <i class="fas fa-clipboard-check"></i> Approval Workflow
            </a>
        </li>
        <?php endif; ?>
    </ul>
    <?php
    return ob_get_clean();
}

/*=============================================================
 * RENDER FUNCTIONS — DETAIL PAGE
 *=============================================================*/

/***********************************************
 * FUNCTION: RENDER CYCLE ACTION BUTTONS       *
 * Status transition buttons in header         *
 ***********************************************/
function render_cycle_action_buttons($cycle, $is_admin) {
    $is_draft     = ($cycle['status'] === 'Draft');
    $is_submitted = ($cycle['status'] === 'Submitted');
    $is_rejected        = ($cycle['status'] === 'Rejected');
    $is_approved        = ($cycle['status'] === 'Approved');
    $is_level1          = ($cycle['status'] === 'Level1 Reviewing');
    $is_waiting_level2  = ($cycle['status'] === 'Waiting Level2');
    ob_start();
    ?>
    <div>
        <?php if ($is_draft): ?>
            <form method="post" class="d-inline">
                <?= review_cycle_csrf_field() ?>
                <input type="hidden" name="new_status" value="Submitted">
                <button type="submit" name="transition_status" class="btn btn-primary btn-sm"
                        onclick="return confirm('Submit this cycle for Level 1 (Department) review? No structural changes will be allowed after submission.');">
                    <i class="fas fa-paper-plane"></i> Submit for Review
                </button>
            </form>
        <?php endif; ?>
        <?php if ($is_level1): ?>
            <a href="review_cycle_approval.php?id=<?= (int)$cycle['id'] ?>" class="btn btn-info btn-sm text-dark me-2">
                <i class="fas fa-clipboard-check"></i> Approval Workflow
            </a>
        <?php endif; ?>
        <?php if ($is_waiting_level2): ?>
            <a href="review_cycle_approval.php?id=<?= (int)$cycle['id'] ?>" class="btn btn-primary btn-sm me-2">
                <i class="fas fa-clipboard-check"></i> Approval Workflow
            </a>
        <?php endif; ?>
        <?php if (in_array($cycle['status'], ['Approved', 'Rejected'], true)): ?>
            <a href="review_cycle_approval.php?id=<?= (int)$cycle['id'] ?>" class="btn btn-outline-secondary btn-sm me-2">
                <i class="fas fa-clipboard-check"></i> View Approvals
            </a>
        <?php endif; ?>
        <?php if ($is_rejected): ?>
            <form method="post" class="d-inline">
                <?= review_cycle_csrf_field() ?>
                <input type="hidden" name="new_status" value="Draft">
                <button type="submit" name="transition_status" class="btn btn-secondary btn-sm">
                    <i class="fas fa-undo"></i> Return to Draft
                </button>
            </form>
        <?php endif; ?>
        <?php if ($is_approved && $is_admin): ?>
            <form method="post" class="d-inline">
                <?= review_cycle_csrf_field() ?>
                <input type="hidden" name="new_status" value="Draft">
                <input type="hidden" name="admin_override" value="1">
                <button type="submit" name="transition_status" class="btn btn-outline-danger btn-sm"
                        onclick="return confirm('ADMIN OVERRIDE: This will unlock the cycle and return to Draft while preserving historical snapshots. Are you sure?');">
                    <i class="fas fa-unlock"></i> Admin Override: Unlock
                </button>
            </form>
        <?php endif; ?>
    </div>
    <?php
    return ob_get_clean();
}

/***********************************************
 * FUNCTION: RENDER CYCLE INFO FORM            *
 * Editable form (Draft) or read-only display  *
 ***********************************************/
function render_cycle_info($cycle, $is_draft) {
    global $escaper;
    $centers = get_review_cycle_centers();
    $all_frameworks = get_review_cycle_frameworks();
    $cycle_frameworks = get_cycle_frameworks((int)$cycle['id']);
    $cycle_fw_ids = array_column($cycle_frameworks, 'value');
    $cycle_fw_names = array_column($cycle_frameworks, 'name');

    ob_start();
    if ($is_draft): ?>
        <form method="post">
            <div class="row">
                <div class="col-md-3 mb-2">
                    <label class="form-label fw-bold">Cycle Name</label>
                    <input type="text" class="form-control" name="cycle_name" value="<?= $escaper->escapeHtml($cycle['cycle_name']) ?>">
                </div>
                <div class="col-md-3 mb-2">
                    <label class="form-label fw-bold">Center</label>
                    <select name="center_id" class="form-select">
                        <option value="">-- Select Center --</option>
                        <?php foreach ($centers as $c): ?>
                            <option value="<?= (int)$c['value'] ?>" <?= (int)$c['value'] === (int)$cycle['center_id'] ? 'selected' : '' ?>>
                                <?= $escaper->escapeHtml($c['name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-1 mb-2">
                    <label class="form-label fw-bold">Year</label>
                    <input type="text" class="form-control" value="<?= (int)$cycle['year'] ?>" readonly disabled>
                </div>
                <div class="col-md-4 mb-2">
                    <label class="form-label fw-bold">Framework</label>
                    <select name="framework_ids[]" class="form-select">
                        <option value="">-- Select Framework --</option>
                        <?php foreach ($all_frameworks as $fw): ?>
                            <option value="<?= (int)$fw['value'] ?>" <?= in_array($fw['value'], $cycle_fw_ids) ? 'selected' : '' ?>>
                                <?= $escaper->escapeHtml($fw['name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-1 mb-2 d-flex align-items-end">
                    <button type="submit" name="update_cycle" class="btn btn-outline-primary btn-sm w-100">
                        <i class="fas fa-save"></i> Save
                    </button>
                </div>
            </div>
        </form>
    <?php else: ?>
        <div class="row">
            <div class="col-md-3"><strong>Center:</strong> <?= $escaper->escapeHtml($cycle['center_name']) ?></div>
            <div class="col-md-2"><strong>Year:</strong> <?= (int)$cycle['year'] ?></div>
            <div class="col-md-3"><strong>Frameworks:</strong> <?= !empty($cycle_fw_names) ? $escaper->escapeHtml(implode(', ', $cycle_fw_names)) : '<span class="text-muted">None</span>' ?></div>
            <div class="col-md-2"><strong>Created:</strong> <?= $escaper->escapeHtml($cycle['created_at']) ?></div>
            <div class="col-md-2"><strong>By:</strong> <?= $escaper->escapeHtml($cycle['created_by_username']) ?></div>
        </div>
        <?php if ($cycle['submitted_at']): ?>
            <div class="row mt-1">
                <div class="col-md-3"><strong>Submitted:</strong> <?= $escaper->escapeHtml($cycle['submitted_at']) ?></div>
            </div>
        <?php endif; ?>
        <?php if ($cycle['approved_at']): ?>
            <div class="row mt-1">
                <div class="col-md-3"><strong>Approved:</strong> <?= $escaper->escapeHtml($cycle['approved_at']) ?></div>
                <div class="col-md-3"><strong>By:</strong> <?= $escaper->escapeHtml($cycle['approved_by_username']) ?> (<?= $escaper->escapeHtml($cycle['approved_by_role']) ?>)</div>
                <div class="col-md-6"><strong>Comment:</strong> <?= $escaper->escapeHtml($cycle['approval_comment']) ?></div>
            </div>
        <?php endif;
    endif;
    return ob_get_clean();
}

/***********************************************
 * FUNCTION: RENDER CYCLE RISKS TABLE          *
 * Table of risks currently in the cycle       *
 ***********************************************/
function render_cycle_risks_table($risks, $is_draft) {
    global $escaper, $lang;
    $col_count = $is_draft ? 17 : 16;
    // ~200% of default auto column width (~200px → 400px min)
    $wide_col_style = 'min-width:400px;width:22%;white-space:normal;word-wrap:break-word;vertical-align:top;';
    ob_start();
    ?>
    <div class="table-responsive">
        <table class="table table-bordered table-striped table-hover mb-0" id="cycleRisksTable">
            <thead style="background-color:#e9ecef; text-align:center; vertical-align:middle;">
                <tr>
                    <th style="width:100px" class="sortable"><?= $escaper->escapeHtml($lang['RiskID'] ?? 'Risk Code') ?></th>
                    <th style="<?= $wide_col_style ?>"><?= $escaper->escapeHtml($lang['Subject'] ?? 'Risk Name') ?></th>
                    <th><?= $escaper->escapeHtml($lang['Category'] ?? 'Category') ?></th>
                    <th style="width:50px"><?= $escaper->escapeHtml($lang['Likelihood'] ?? 'Inherent L') ?></th>
                    <th style="width:50px"><?= $escaper->escapeHtml($lang['Impact'] ?? 'Inherent I') ?></th>
                    <th style="width:50px"><?= $escaper->escapeHtml($lang['InherentRisk'] ?? 'Inherent Score') ?></th>
                    <th style="<?= $wide_col_style ?>"><?= $escaper->escapeHtml($lang['RiskAssessment'] ?? 'Risk Assessment') ?></th>
                    <th style="width:50px"><?= $escaper->escapeHtml($lang['Likelihood'] ?? 'Current L') ?></th>
                    <th style="width:50px"><?= $escaper->escapeHtml($lang['Impact'] ?? 'Current I') ?></th>
                    <th style="width:50px"><?= $escaper->escapeHtml($lang['CurrentRisk'] ?? 'Current Score') ?></th>
                    <th><?= $escaper->escapeHtml($lang['CurrentSolution'] ?? 'Current Solution') ?></th>
                    <th style="width:50px"><?= $escaper->escapeHtml($lang['Likelihood'] ?? 'Target L') ?></th>
                    <th style="width:50px"><?= $escaper->escapeHtml($lang['Impact'] ?? 'Target I') ?></th>
                    <th style="width:50px"><?= $escaper->escapeHtml($lang['TargetRisk'] ?? 'Target Score') ?></th>
                    <th><?= $escaper->escapeHtml($lang['SecurityRequirements'] ?? 'Security Requirements') ?></th>
                    <th><?= $escaper->escapeHtml($lang['Status'] ?? 'Status') ?></th>
                    <?php if ($is_draft): ?>
                        <th style="width:60px"><?= $escaper->escapeHtml($lang['Remove'] ?? 'Remove') ?></th>
                    <?php endif; ?>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($risks)): ?>
                    <tr><td colspan="<?= $col_count ?>" class="text-center text-muted p-3">No risks added to this cycle yet.</td></tr>
                <?php else: ?>
                    <?php foreach ($risks as $risk): ?>
                        <tr>
                            <td><a href="../management/view.php?id=<?= (int)$risk['display_risk_id'] ?>" target="_blank" style="color:rgb(39,169,227);text-transform:uppercase;"><?= $escaper->escapeHtml($risk['risk_code'] ?? '') ?></a></td>
                            <td style="<?= $wide_col_style ?>">
                                <a href="../management/view.php?id=<?= (int)$risk['display_risk_id'] ?>" target="_blank">
                                    <?= $escaper->escapeHtml($risk['subject'] ?? '') ?>
                                </a>
                            </td>
                            <td><?= $escaper->escapeHtml($risk['category_name'] ?? '') ?></td>
                            <td><?= render_numeric_value($risk['inherent_likelihood']) ?></td>
                            <td><?= render_numeric_value($risk['inherent_impact']) ?></td>
                            <td class="<?= render_risk_score_class($risk['inherent_risk_score']) ?>">
                                <?= render_score_value($risk['inherent_risk_score']) ?>
                            </td>
                            <td style="<?= $wide_col_style ?>"><small><?= $escaper->escapeHtml(mb_strimwidth(strip_tags(html_entity_decode($risk['assessment'] ?? '', ENT_QUOTES, 'UTF-8')), 0, 240, '...')) ?></small></td>
                            <td><?= render_numeric_value($risk['current_likelihood']) ?></td>
                            <td><?= render_numeric_value($risk['current_impact']) ?></td>
                            <td class="<?= render_risk_score_class($risk['current_risk_score']) ?>">
                                <?= render_score_value($risk['current_risk_score']) ?>
                            </td>
                            <td><small><?= $escaper->escapeHtml(mb_strimwidth(strip_tags(html_entity_decode($risk['current_solution'] ?? '', ENT_QUOTES, 'UTF-8')), 0, 120, '...')) ?></small></td>
                            <td><?= render_numeric_value($risk['target_likelihood']) ?></td>
                            <td><?= render_numeric_value($risk['target_impact']) ?></td>
                            <td class="<?= render_risk_score_class($risk['target_risk_score'] ?? null) ?>">
                                <?= render_score_value($risk['target_risk_score'] ?? null) ?>
                            </td>
                            <td><small><?= $escaper->escapeHtml(mb_strimwidth(strip_tags(html_entity_decode($risk['security_requirements'] ?? '', ENT_QUOTES, 'UTF-8')), 0, 120, '...')) ?></small></td>
                            <td><?= render_risk_status_badge($risk['risk_status']) ?></td>
                            <?php if ($is_draft): ?>
                                <td>
                                    <form method="post" class="d-inline">
                                        <input type="hidden" name="risk_id" value="<?= (int)$risk['id'] ?>">
                                        <button type="submit" name="remove_risk" class="btn btn-sm btn-outline-danger"
                                                onclick="return confirm('Remove this risk from the cycle?');" title="Remove">
                                            <i class="fas fa-times"></i>
                                        </button>
                                    </form>
                                </td>
                            <?php endif; ?>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
    <?php
    return ob_get_clean();
}

/***********************************************
 * FUNCTION: RENDER SNAPSHOT TABLE             *
 * Immutable snapshot display (Approved only)  *
 ***********************************************/
function render_snapshot_table($snapshots) {
    global $escaper;
    ob_start();
    ?>
    <div class="card mb-3">
        <div class="card-header">
            <h5><i class="fas fa-camera"></i> Immutable Snapshot (<?= count($snapshots) ?> records)</h5>
        </div>
        <div class="card-body p-0">
            <div class="alert alert-warning m-3 mb-0">
                <i class="fas fa-shield-alt"></i> This snapshot was created at approval time and <strong>cannot be modified</strong>.
                Even if live risk data changes, this snapshot remains unchanged.
            </div>
            <div class="table-responsive">
                <table class="table table-bordered table-sm table-hover mb-0">
                    <thead class="table-secondary">
                        <tr>
                            <th>Risk Code</th>
                            <th>Prefix</th>
                            <th>Risk Name</th>
                            <th>Category</th>
                            <th>Inherent L</th>
                            <th>Inherent I</th>
                            <th>Inherent Score</th>
                            <th>Current L</th>
                            <th>Current I</th>
                            <th>Current Score</th>
                            <th>Target L</th>
                            <th>Target I</th>
                            <th>Target Score</th>
                            <th>Snapshot Time</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($snapshots as $snap): ?>
                            <tr>
                                <td><strong><?= $escaper->escapeHtml($snap['risk_code'] ?? '') ?></strong></td>
                                <td><?= $escaper->escapeHtml($snap['prefix_code'] ?? '') ?></td>
                                <td><?= $escaper->escapeHtml($snap['risk_name']) ?></td>
                                <td><?= $escaper->escapeHtml($snap['risk_category'] ?? '') ?></td>
                                <td><?= render_numeric_value($snap['inherent_likelihood']) ?></td>
                                <td><?= render_numeric_value($snap['inherent_impact']) ?></td>
                                <td class="<?= render_risk_score_class($snap['inherent_risk_score']) ?>">
                                    <?= render_score_value($snap['inherent_risk_score']) ?>
                                </td>
                                <td><?= render_numeric_value($snap['current_likelihood']) ?></td>
                                <td><?= render_numeric_value($snap['current_impact']) ?></td>
                                <td class="<?= render_risk_score_class($snap['current_risk_score']) ?>">
                                    <?= render_score_value($snap['current_risk_score']) ?>
                                </td>
                                <td><?= render_numeric_value($snap['target_likelihood']) ?></td>
                                <td><?= render_numeric_value($snap['target_impact']) ?></td>
                                <td class="<?= render_risk_score_class($snap['target_risk_score']) ?>">
                                    <?= render_score_value($snap['target_risk_score']) ?>
                                </td>
                                <td><small><?= $escaper->escapeHtml($snap['snapshot_timestamp'] ?? $snap['created_at']) ?></small></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
    <?php
    return ob_get_clean();
}

/***********************************************
 * FUNCTION: RENDER AUDIT LOG TABLE            *
 ***********************************************/
function render_audit_log_table($logs) {
    global $escaper;
    ob_start();
    ?>
    <div class="card mb-3">
        <div class="card-header">
            <h5><i class="fas fa-history"></i> Audit Log (<?= count($logs) ?>)</h5>
        </div>
        <div class="card-body p-0">
            <div class="table-responsive" style="max-height: 400px; overflow-y: auto;">
                <table class="table table-sm table-hover mb-0">
                    <thead class="table-light sticky-top">
                        <tr>
                            <th style="width:160px">Timestamp</th>
                            <th style="width:140px">Action</th>
                            <th>Description</th>
                            <th style="width:120px">User</th>
                            <th style="width:100px">IP</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($logs)): ?>
                            <tr><td colspan="5" class="text-center text-muted">No audit events yet.</td></tr>
                        <?php else: ?>
                            <?php foreach ($logs as $log): ?>
                                <tr>
                                    <td><small><?= $escaper->escapeHtml($log['created_at']) ?></small></td>
                                    <td>
                                        <span class="badge <?= get_audit_action_badge_class($log['action']) ?>">
                                            <?= $escaper->escapeHtml($log['action']) ?>
                                        </span>
                                    </td>
                                    <td><small><?= $escaper->escapeHtml($log['description']) ?></small></td>
                                    <td><small><?= $escaper->escapeHtml($log['username']) ?></small></td>
                                    <td><small><?= $escaper->escapeHtml($log['ip_address'] ?? '') ?></small></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
    <?php
    return ob_get_clean();
}

/*=============================================================
 * RENDER FUNCTIONS — MODALS
 *=============================================================*/

/***********************************************
 * FUNCTION: RENDER ADD RISKS MODAL            *
 ***********************************************/
function render_add_risks_modal($available_risks) {
    global $escaper, $lang;

    // Build the Team filter grouped by Center (same hierarchy as the Team(s)
    // multiselect used on the reporting pages).
    $teams_by_center = [];
    foreach ($available_risks as $ar) {
        $team_id = (int)($ar['team_id'] ?? 0);
        if ($team_id <= 0 || empty($ar['team_name'])) {
            continue;
        }
        $center_id = (int)($ar['center_id'] ?? 0);
        $center_name = trim((string)($ar['center_name'] ?? ''));
        if ($center_id <= 0) {
            $center_name = 'No Center';
        } elseif ($center_name === '') {
            $center_name = 'Center #' . $center_id;
        }
        $center_prefix = $center_id > 0 ? trim((string)($ar['center_prefix'] ?? '')) : '';
        if (!isset($teams_by_center[$center_id])) {
            $teams_by_center[$center_id] = [
                'name' => $center_name,
                'prefix' => $center_prefix,
                'teams' => [],
            ];
        }
        $teams_by_center[$center_id]['teams'][$team_id] = (string)$ar['team_name'];
    }
    uasort($teams_by_center, static function (array $a, array $b): int {
        return strnatcasecmp($a['name'], $b['name']);
    });
    foreach ($teams_by_center as &$center_group) {
        asort($center_group['teams'], SORT_NATURAL | SORT_FLAG_CASE);
    }
    unset($center_group);

    $regulations_for_filter = [];
    foreach ($available_risks as $ar) {
        $regulation_id = (int)($ar['regulation_id'] ?? 0);
        if ($regulation_id > 0 && !empty($ar['regulation_name'])) {
            $regulations_for_filter[$regulation_id] = $ar['regulation_name'];
        }
    }
    asort($regulations_for_filter, SORT_NATURAL | SORT_FLAG_CASE);

    $assessment_col_style = 'min-width:200px;max-width:300px;white-space:normal;word-wrap:break-word;vertical-align:top;';

    ob_start();
    ?>
    <style>
        /* Keep teams visually nested under their Center in the Team(s) filter. */
        #addRisksModal div.multiselect-container.dropdown-menu .multiselect-option.multiselect-group-option-indented {
            padding-left: 2rem;
        }
        /* Light gray background on each Center row so groups are easy to spot. */
        #addRisksModal div.multiselect-container.dropdown-menu .multiselect-group {
            background-color: var(--bs-tertiary-bg);
            color: var(--bs-body-color);
        }
        /* Slightly darker gray when hovering a Center row. */
        #addRisksModal div.multiselect-container.dropdown-menu .multiselect-group:hover {
            background-color: var(--bs-secondary-bg);
        }
        /* Give the Team(s) filter more room (30%) and shrink the Clear button column. */
        @media (min-width: 768px) {
            #addRisksModal .team-filter-col {
                flex: 0 0 30%;
                width: 30%;
                max-width: 30%;
            }
            #addRisksModal .clear-filter-col {
                flex: 0 0 20%;
                width: 20%;
                max-width: 20%;
            }
        }
        /* Keep the Team(s) dropdown above the sticky risk table header/rows. */
        #addRisksModal .multiselect-native-select .multiselect-container.dropdown-menu {
            z-index: 2000;
        }
    </style>
    <div class="modal fade" id="addRisksModal" tabindex="-1">
        <div class="modal-dialog modal-xl modal-dialog-scrollable" style="--bs-modal-width: 1296px;">
            <div class="modal-content">
                <form method="post">
                    <div class="modal-header bg-success text-white">
                        <h5 class="modal-title"><i class="fas fa-plus-circle"></i> Add Risks to Cycle</h5>
                        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body">
                        <?php if (empty($available_risks)): ?>
                            <div class="alert alert-info">All risks have already been added to this cycle.</div>
                        <?php else: ?>
                            <div class="row g-2 mb-3">
                                <div class="col-md-3">
                                    <label for="filterRiskCode" class="form-label small mb-1"><?= $escaper->escapeHtml($lang['RiskID'] ?? 'Risk Code') ?></label>
                                    <input type="text" id="filterRiskCode" class="form-control form-control-sm"
                                           placeholder="<?= $escaper->escapeHtml($lang['RiskID'] ?? 'Risk Code') ?>...">
                                </div>
                                <div class="col-md-3 team-filter-col">
                                    <label for="filterTeam" class="form-label small mb-1"><?= $escaper->escapeHtml($lang['Teams'] ?? 'Teams') ?></label>
                                    <select id="filterTeam" class="form-select form-select-sm multiselect" multiple="multiple">
                                        <?php foreach ($teams_by_center as $center_group): ?>
                                            <?php
                                                $center_label = $center_group['prefix'] !== ''
                                                    ? '[' . $center_group['prefix'] . '] ' . $center_group['name']
                                                    : $center_group['name'];
                                            ?>
                                            <optgroup label="<?= $escaper->escapeHtml($center_label) ?>">
                                                <?php foreach ($center_group['teams'] as $team_id => $team_name): ?>
                                                    <option value="<?= (int)$team_id ?>"><?= $escaper->escapeHtml($team_name) ?></option>
                                                <?php endforeach; ?>
                                            </optgroup>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="col-md-3">
                                    <label for="filterRegulation" class="form-label small mb-1"><?= $escaper->escapeHtml($lang['ControlRegulation'] ?? 'Control Regulation') ?></label>
                                    <select id="filterRegulation" class="form-select form-select-sm">
                                        <option value=""><?= $escaper->escapeHtml($lang['AllRegulations'] ?? 'All Control Regulations') ?></option>
                                        <?php foreach ($regulations_for_filter as $regulation_id => $regulation_name): ?>
                                            <option value="<?= (int)$regulation_id ?>"><?= $escaper->escapeHtml($regulation_name) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="col-md-3 clear-filter-col d-flex align-items-end">
                                    <button type="button" id="clearRiskFilters" class="btn btn-sm btn-outline-secondary w-100">
                                        <?= $escaper->escapeHtml($lang['Clear'] ?? 'Clear') ?>
                                    </button>
                                </div>
                            </div>
                            <div class="mb-2 d-flex justify-content-between align-items-center">
                                <div>
                                    <button type="button" class="btn btn-sm btn-outline-primary" id="selectAllRisks">Select All</button>
                                    <button type="button" class="btn btn-sm btn-outline-secondary" id="deselectAllRisks">Deselect All</button>
                                </div>
                                <span class="text-muted" id="selectedCount">0 selected</span>
                            </div>
                            <div class="table-responsive" style="max-height: 400px; overflow-y: auto;">
                                <table class="table table-sm table-bordered table-hover mb-0" id="availableRisksTable">
                                    <thead class="table-light sticky-top">
                                        <tr>
                                            <th style="width:40px"><input type="checkbox" id="checkAllBox"></th>
                                            <th style="width:100px"><?= $escaper->escapeHtml($lang['RiskID'] ?? 'Risk Code') ?></th>
                                            <th style="width:160px"><?= $escaper->escapeHtml($lang['Subject'] ?? 'Risk Name') ?></th>
                                            <th style="<?= $assessment_col_style ?>"><?= $escaper->escapeHtml($lang['RiskAssessment'] ?? 'Risk Assessment') ?></th>
                                            <th style="width:120px"><?= $escaper->escapeHtml($lang['Team'] ?? 'Team') ?></th>
                                            <th style="width:140px"><?= $escaper->escapeHtml($lang['ControlRegulation'] ?? 'Control Regulation') ?></th>
                                            <th style="width:80px"><?= $escaper->escapeHtml($lang['InherentRisk'] ?? 'Inherent Risk') ?></th>
                                            <th style="width:80px"><?= $escaper->escapeHtml($lang['CurrentRisk'] ?? 'Current Risk') ?></th>
                                            <th style="width:80px"><?= $escaper->escapeHtml($lang['TargetRisk'] ?? 'Target Risk') ?></th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($available_risks as $ar): ?>
                                            <?php
                                                $risk_code_attr = strtolower((string)($ar['risk_code'] ?? ''));
                                                $team_id_attr = (int)($ar['team_id'] ?? 0);
                                                $regulation_id_attr = (int)($ar['regulation_id'] ?? 0);
                                                $inherent_score = $ar['inherent_risk_score'] ?? null;
                                            ?>
                                            <tr class="risk-row"
                                                data-risk-code="<?= $escaper->escapeHtml($risk_code_attr) ?>"
                                                data-team-id="<?= $team_id_attr ?>"
                                                data-regulation-id="<?= $regulation_id_attr ?>">
                                                <td>
                                                    <input type="checkbox" name="selected_risk_ids[]" value="<?= (int)$ar['id'] ?>" class="risk-checkbox">
                                                </td>
                                                <td><strong><?= $escaper->escapeHtml($ar['risk_code'] ?? '') ?></strong></td>
                                                <td><?= $escaper->escapeHtml($ar['subject']) ?></td>
                                                <td style="<?= $assessment_col_style ?>">
                                                    <small><?= $escaper->escapeHtml(mb_strimwidth(strip_tags(html_entity_decode($ar['assessment'] ?? '', ENT_QUOTES, 'UTF-8')), 0, 200, '...')) ?></small>
                                                </td>
                                                <td><?= $escaper->escapeHtml($ar['team_name'] ?? '') ?></td>
                                                <td><?= $escaper->escapeHtml($ar['regulation_name'] ?? '') ?></td>
                                                <td class="<?= render_risk_score_class($inherent_score) ?>">
                                                    <?= render_score_value($inherent_score) ?>
                                                </td>
                                                <td class="<?= render_risk_score_class($ar['current_risk_score'] ?? null) ?>">
                                                    <?= render_score_value($ar['current_risk_score'] ?? null) ?>
                                                </td>
                                                <td class="<?= render_risk_score_class($ar['target_risk_score'] ?? null) ?>">
                                                    <?= render_score_value($ar['target_risk_score'] ?? null) ?>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        <?php endif; ?>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <?php if (!empty($available_risks)): ?>
                            <button type="submit" name="add_selected_risks" class="btn btn-success" id="btnAddSelected" disabled>
                                <i class="fas fa-plus"></i> Add Selected Risks
                            </button>
                        <?php endif; ?>
                    </div>
                </form>
            </div>
        </div>
    </div>
    <?php
    return ob_get_clean();
}

/***********************************************
 * FUNCTION: RENDER APPROVE MODAL              *
 ***********************************************/
function render_approve_modal($risk_count) {
    ob_start();
    ?>
    <div class="modal fade" id="approveModal" tabindex="-1">
        <div class="modal-dialog">
            <div class="modal-content">
                <form method="post">
                    <?= review_cycle_csrf_field() ?>
                    <input type="hidden" name="new_status" value="Approved">
                    <div class="modal-header bg-success text-white">
                        <h5 class="modal-title"><i class="fas fa-check-circle"></i> Approve Review Cycle</h5>
                        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body">
                        <div class="alert alert-warning">
                            <i class="fas fa-exclamation-triangle"></i>
                            <strong>Upon approval, all risk scoring data will be frozen and an immutable snapshot will be created.</strong>
                            <ul class="mt-2 mb-0">
                                <li>All <?= $risk_count ?> risk(s) in this cycle will be locked.</li>
                                <li>Likelihood, impact, and scoring fields cannot be changed.</li>
                                <li>Risk codes will be preserved in the snapshot.</li>
                                <li>Any future scoring changes will require a new Review Cycle.</li>
                                <li>This action cannot be undone without admin override.</li>
                            </ul>
                        </div>
                        <div class="mb-3">
                            <label for="approval_comment" class="form-label">Approval Comment</label>
                            <textarea class="form-control" name="approval_comment" id="approval_comment" rows="3"
                                      placeholder="Optional comment for audit trail..."></textarea>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" name="transition_status" class="btn btn-success">
                            <i class="fas fa-check"></i> Confirm Approval
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>
    <?php
    return ob_get_clean();
}

/***********************************************
 * FUNCTION: RENDER REJECT MODAL               *
 ***********************************************/
function render_reject_modal() {
    ob_start();
    ?>
    <div class="modal fade" id="rejectModal" tabindex="-1">
        <div class="modal-dialog">
            <div class="modal-content">
                <form method="post">
                    <?= review_cycle_csrf_field() ?>
                    <input type="hidden" name="new_status" value="Rejected">
                    <div class="modal-header bg-danger text-white">
                        <h5 class="modal-title"><i class="fas fa-times-circle"></i> Reject Review Cycle</h5>
                        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body">
                        <p>This will reject the cycle and return it to Draft status. No snapshot will be created.</p>
                        <div class="mb-3">
                            <label for="reject_comment" class="form-label">Rejection Reason</label>
                            <textarea class="form-control" name="approval_comment" id="reject_comment" rows="3"
                                      placeholder="Reason for rejection..." required></textarea>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" name="transition_status" class="btn btn-danger">
                            <i class="fas fa-times"></i> Reject
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>
    <?php
    return ob_get_clean();
}

/***********************************************
 * FUNCTION: RENDER CREATE CYCLE MODAL         *
 ***********************************************/
function render_create_cycle_modal() {
    global $escaper;
    $centers = get_review_cycle_centers();
    $all_frameworks = get_review_cycle_frameworks();
    ob_start();
    ?>
    <div class="modal fade" id="createCycleModal" tabindex="-1">
        <div class="modal-dialog">
            <div class="modal-content">
                <form method="post">
                    <div class="modal-header">
                        <h5 class="modal-title"><i class="fas fa-plus-circle"></i> Create New Review Cycle</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body">
                        <div class="mb-3">
                            <label for="cycle_name" class="form-label">Cycle Name <span class="text-danger">*</span></label>
                            <input type="text" class="form-control" id="cycle_name" name="cycle_name" required
                                   placeholder="e.g., IT Risk Review 2026">
                        </div>
                        <div class="mb-3">
                            <label for="center_id" class="form-label">Center <span class="text-danger">*</span></label>
                            <select class="form-select" id="center_id" name="center_id" required>
                                <option value="">-- Select Center --</option>
                                <?php foreach ($centers as $c): ?>
                                    <option value="<?= (int)$c['value'] ?>"><?= $escaper->escapeHtml($c['name']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="mb-3">
                            <label for="year" class="form-label">Year <span class="text-danger">*</span></label>
                            <input type="number" class="form-control" id="year" name="year" value="<?= date('Y') ?>" min="2024" max="2099" required>
                        </div>
                        <div class="mb-3">
                            <label for="framework_ids" class="form-label">Framework</label>
                            <select class="form-select" name="framework_ids[]" id="framework_ids">
                                <option value="">-- Select Framework --</option>
                                <?php foreach ($all_frameworks as $fw): ?>
                                    <option value="<?= (int)$fw['value'] ?>"><?= $escaper->escapeHtml($fw['name']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" name="create_cycle" class="btn btn-primary"><i class="fas fa-save"></i> Create</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
    <?php
    return ob_get_clean();
}

/*=============================================================
 * RENDER FUNCTIONS — CENTER & FRAMEWORK MANAGEMENT
 *=============================================================*/

/***********************************************
 * FUNCTION: RENDER LOOKUP MANAGEMENT SECTION  *
 * Add/Update/Delete for Centers & Frameworks  *
 ***********************************************/
function render_lookup_management() {
    global $escaper;
    $centers = get_review_cycle_centers();
    $frameworks = get_review_cycle_frameworks();
    ob_start();
    ?>
    <div class="card mb-3">
        <div class="card-header">
            <h5><i class="fas fa-cogs"></i> Manage Centers &amp; Frameworks</h5>
        </div>
        <div class="card-body">
            <div class="row">
                <!-- Centers Management -->
                <div class="col-md-6">
                    <h6 class="fw-bold mb-3"><i class="fas fa-building"></i> Centers</h6>
                    <!-- Add -->
                    <form method="post" class="row g-2 mb-2 align-items-end">
                        <input type="hidden" name="center_action" value="add">
                        <div class="col">
                            <label class="form-label small">Add New Center:</label>
                            <input type="text" class="form-control form-control-sm" name="center_name_val" placeholder="Center name" required maxlength="255">
                        </div>
                        <div class="col-auto">
                            <button type="submit" name="manage_center" class="btn btn-sm btn-success"><i class="fas fa-plus"></i> Add</button>
                        </div>
                    </form>
                    <!-- Update -->
                    <form method="post" class="row g-2 mb-2 align-items-end">
                        <input type="hidden" name="center_action" value="update">
                        <div class="col">
                            <label class="form-label small">Change:</label>
                            <select name="center_id_val" class="form-select form-select-sm" required>
                                <option value="">--</option>
                                <?php foreach ($centers as $c): ?>
                                    <option value="<?= (int)$c['value'] ?>"><?= $escaper->escapeHtml($c['name']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col">
                            <label class="form-label small">To:</label>
                            <input type="text" class="form-control form-control-sm" name="center_name_val" placeholder="New name" required maxlength="255">
                        </div>
                        <div class="col-auto">
                            <button type="submit" name="manage_center" class="btn btn-sm btn-primary"><i class="fas fa-edit"></i> Update</button>
                        </div>
                    </form>
                    <!-- Delete -->
                    <form method="post" class="row g-2 mb-2 align-items-end" onsubmit="return confirm('Delete this center?');">
                        <input type="hidden" name="center_action" value="delete">
                        <div class="col">
                            <label class="form-label small">Delete:</label>
                            <select name="center_id_val" class="form-select form-select-sm" required>
                                <option value="">--</option>
                                <?php foreach ($centers as $c): ?>
                                    <option value="<?= (int)$c['value'] ?>"><?= $escaper->escapeHtml($c['name']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-auto">
                            <button type="submit" name="manage_center" class="btn btn-sm btn-danger"><i class="fas fa-trash"></i> Delete</button>
                        </div>
                    </form>
                </div>

                <!-- Frameworks Management -->
                <div class="col-md-6">
                    <h6 class="fw-bold mb-3"><i class="fas fa-layer-group"></i> Frameworks</h6>
                    <!-- Add -->
                    <form method="post" class="row g-2 mb-2 align-items-end">
                        <input type="hidden" name="framework_action" value="add">
                        <div class="col">
                            <label class="form-label small">Add New Framework:</label>
                            <input type="text" class="form-control form-control-sm" name="framework_name_val" placeholder="Framework name" required maxlength="255">
                        </div>
                        <div class="col-auto">
                            <button type="submit" name="manage_framework" class="btn btn-sm btn-success"><i class="fas fa-plus"></i> Add</button>
                        </div>
                    </form>
                    <!-- Update -->
                    <form method="post" class="row g-2 mb-2 align-items-end">
                        <input type="hidden" name="framework_action" value="update">
                        <div class="col">
                            <label class="form-label small">Change:</label>
                            <select name="framework_id_val" class="form-select form-select-sm" required>
                                <option value="">--</option>
                                <?php foreach ($frameworks as $fw): ?>
                                    <option value="<?= (int)$fw['value'] ?>"><?= $escaper->escapeHtml($fw['name']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col">
                            <label class="form-label small">To:</label>
                            <input type="text" class="form-control form-control-sm" name="framework_name_val" placeholder="New name" required maxlength="255">
                        </div>
                        <div class="col-auto">
                            <button type="submit" name="manage_framework" class="btn btn-sm btn-primary"><i class="fas fa-edit"></i> Update</button>
                        </div>
                    </form>
                    <!-- Delete -->
                    <form method="post" class="row g-2 mb-2 align-items-end" onsubmit="return confirm('Delete this framework?');">
                        <input type="hidden" name="framework_action" value="delete">
                        <div class="col">
                            <label class="form-label small">Delete:</label>
                            <select name="framework_id_val" class="form-select form-select-sm" required>
                                <option value="">--</option>
                                <?php foreach ($frameworks as $fw): ?>
                                    <option value="<?= (int)$fw['value'] ?>"><?= $escaper->escapeHtml($fw['name']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-auto">
                            <button type="submit" name="manage_framework" class="btn btn-sm btn-danger"><i class="fas fa-trash"></i> Delete</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </div>
    <?php
    return ob_get_clean();
}

/*=============================================================
 * RENDER FUNCTIONS — LIST PAGE
 *=============================================================*/

/***********************************************
 * FUNCTION: RENDER CYCLES FILTER FORM         *
 ***********************************************/
function render_cycles_filter_form($filter_year, $filter_status) {
    ob_start();
    ?>
    <form method="get" class="row g-2 mb-3">
        <div class="col-auto">
            <select name="year" class="form-select form-select-sm">
                <option value="">All Years</option>
                <?php for ($y = (int)date('Y') + 1; $y >= 2024; $y--): ?>
                    <option value="<?= $y ?>" <?= $filter_year == $y ? 'selected' : '' ?>><?= $y ?></option>
                <?php endfor; ?>
            </select>
        </div>
        <div class="col-auto">
            <select name="status" class="form-select form-select-sm">
                <option value="">All Statuses</option>
                <?php foreach (['Draft','Submitted','In Review','Approved','Rejected'] as $s): ?>
                    <option value="<?= $s ?>" <?= $filter_status === $s ? 'selected' : '' ?>><?= $s ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-auto">
            <button type="submit" class="btn btn-sm btn-outline-secondary"><i class="fas fa-filter"></i> Filter</button>
            <a href="review_cycles.php" class="btn btn-sm btn-outline-secondary"><i class="fas fa-times"></i> Clear</a>
        </div>
    </form>
    <?php
    return ob_get_clean();
}

/***********************************************
 * FUNCTION: RENDER CYCLES LIST TABLE          *
 ***********************************************/
function render_cycles_list_table($cycles) {
    global $escaper, $lang;
    ob_start();
    ?>
    <table class="table table-bordered table-striped table-condensed table-margin-top mb-0" style='width: 100%'>
        <thead>
            <tr class='main'>
                <th style="width:50px">ID</th>
                <th style="width:250px">Cycle Name</th>
                <th style="width:150px">Center</th>
                <th style="width:80px">Year</th>
                <th style="width:80px">Risks</th>
                <th style="width:120px">Status</th>
                <th style="width:180px">Created</th>
                <th style="width:180px">Approved</th>
                <th style="width:160px">Actions</th>
            </tr>
        </thead>
        <tbody>
            <?php if (empty($cycles)): ?>
                <tr><td colspan="9" class="text-center text-muted">No review cycles found.</td></tr>
            <?php else: ?>
                <?php foreach ($cycles as $cycle): ?>
                    <?php $cycle_risk_count = count_cycle_risks((int)$cycle['id']); ?>
                    <tr>
                        <td class='risk-cell'><?= (int)$cycle['id'] ?></td>
                        <td class='risk-cell'>
                            <a href="review_cycle_detail.php?id=<?= (int)$cycle['id'] ?>" class="fw-bold text-decoration-none">
                                <?= $escaper->escapeHtml($cycle['cycle_name'] ?: 'Cycle #' . $cycle['id']) ?>
                            </a>
                        </td>
                        <td class='risk-cell'><?= $escaper->escapeHtml($cycle['center_name']) ?></td>
                        <td class='risk-cell'><?= (int)$cycle['year'] ?></td>
                        <td class='risk-cell'>
                            <span class="badge bg-light text-dark"><?= $cycle_risk_count ?></span>
                        </td>
                        <td class='risk-cell'><?= render_cycle_status_badge($cycle['status']) ?></td>
                        <td class='risk-cell'>
                            <small>
                                <?= $escaper->escapeHtml($cycle['created_by_username']) ?><br>
                                <?= $escaper->escapeHtml($cycle['created_at']) ?>
                            </small>
                        </td>
                        <td class='risk-cell'>
                            <?php if ($cycle['approved_at']): ?>
                                <small>
                                    <?= $escaper->escapeHtml($cycle['approved_by_username']) ?><br>
                                    <?= $escaper->escapeHtml($cycle['approved_at']) ?>
                                </small>
                            <?php else: ?>
                                <span class="text-muted">—</span>
                            <?php endif; ?>
                        </td>
                        <td class='risk-cell'>
                            <a href="review_cycle_detail.php?id=<?= (int)$cycle['id'] ?>" class="btn btn-sm btn-outline-primary" title="View Details">
                                <i class="fas fa-eye"></i>
                            </a>
                            <?php if ($cycle_risk_count > 0): ?>
                            <a href="download_review_cycle.php?cycle_id=<?= (int)$cycle['id'] ?>"
                               class="btn btn-sm btn-outline-success"
                               title="<?= $escaper->escapeHtml($lang['Download'] ?? 'Download') ?>">
                                <i class="fas fa-download"></i>
                            </a>
                            <?php endif; ?>
                            <?php if (review_cycle_approval_workflow_visible($cycle['status'])): ?>
                            <a href="review_cycle_approval.php?id=<?= (int)$cycle['id'] ?>" class="btn btn-sm btn-outline-info" title="Approval Workflow">
                                <i class="fas fa-clipboard-check"></i>
                            </a>
                            <?php endif; ?>
                            <?php if ($cycle['status'] === 'Draft'): ?>
                                <form method="post" class="d-inline" onsubmit="return confirm('Delete this draft cycle?');">
                                    <?= review_cycle_csrf_field() ?>
                                    <input type="hidden" name="cycle_id" value="<?= (int)$cycle['id'] ?>">
                                    <button type="submit" name="delete_cycle" class="btn btn-sm btn-outline-danger" title="Delete">
                                        <i class="fas fa-trash"></i>
                                    </button>
                                </form>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            <?php endif; ?>
        </tbody>
    </table>
    <?php
    return ob_get_clean();
}

/*=============================================================
 * RENDER FUNCTION — APPROVAL PANEL
 *=============================================================*/

/***********************************************
 * FUNCTION: RENDER APPROVAL PANEL             *
 * Shows approval progress and action buttons  *
 * for Team Leads and Center Directors         *
 ***********************************************/
function render_approval_panel($cycle, $approval_summary) {
    global $escaper;
    $current_user_id = isset($_SESSION['uid']) ? (int)$_SESSION['uid'] : 0;
    $is_admin = rbac_can((int) ($_SESSION['uid'] ?? 0), 'system_admin');
    $status = $cycle['status'];

    // Only show panel for cycles in approval workflow
    if (!in_array($status, ['Level1 Reviewing', 'Waiting Level2', 'Approved', 'Rejected'])) {
        return '';
    }

    // Determine which Level 1 records this user may see
    // Team Leads: risks in their team(s); admins/creators: all rows
    $cycle_creator_id = (int)($cycle['created_by_user_id'] ?? 0);
    $is_cycle_creator = ($cycle_creator_id > 0 && $current_user_id === $cycle_creator_id);
    $show_all_level1 = ($is_admin || $is_cycle_creator);
    $my_level1_team_ids = get_user_team_lead_team_ids($current_user_id);

    $visible_level1 = [];
    $my_pending_level1_ids = [];
    foreach ($approval_summary['level1'] as $a) {
        $risk_team_id = (int)($a['risk_team_id'] ?? 0);
        $is_my_team_risk = $risk_team_id > 0 && in_array($risk_team_id, $my_level1_team_ids, true);

        if ($show_all_level1 || $is_my_team_risk) {
            $visible_level1[] = $a;
        }
        if ($status === 'Level1 Reviewing'
            && $a['status'] === 'Pending'
            && rbac_can_approve_cycle($current_user_id, $a, 1)) {
            $my_pending_level1_ids[] = (int)$a['id'];
        }
    }
    $can_bulk_level1 = ($status === 'Level1 Reviewing' && count($my_pending_level1_ids) > 0);

    // Level 2: visible to admin, cycle creator, and users with L2 approve RBAC
    $can_view_level2 = false;
    foreach ($approval_summary['level2'] as $a) {
        if (rbac_can_approve_cycle($current_user_id, $a, 2)) {
            $can_view_level2 = true;
            break;
        }
    }
    $show_level2 = ($is_admin || $is_cycle_creator || $can_view_level2);

    ob_start();
    ?>
    <div class="card mt-3">
        <div class="card-header bg-light">
            <h5 class="mb-0"><i class="fas fa-clipboard-check"></i> Approval Workflow</h5>
        </div>
        <div class="card-body">
            <!-- Progress Bar -->
            <?php
            $level1_pct = $approval_summary['level1_total'] > 0
                ? round(($approval_summary['level1_approved'] / $approval_summary['level1_total']) * 100)
                : 0;
            $level2_done = false;
            foreach ($approval_summary['level2'] as $l2) {
                if ($l2['status'] === 'Approved') $level2_done = true;
            }
            ?>
            <div class="row mb-3">
                <div class="col-md-6">
                    <div class="d-flex align-items-center mb-1">
                        <strong class="me-2">Level 1 — Team Leader Review</strong>
                        <span class="badge <?= $approval_summary['level1_complete'] ? 'bg-success' : ($approval_summary['level1_rejected'] > 0 ? 'bg-danger' : 'bg-warning text-dark') ?>">
                            <?= $approval_summary['level1_approved'] ?>/<?= $approval_summary['level1_total'] ?> Approved
                        </span>
                    </div>
                    <div class="progress" style="height:20px;">
                        <div class="progress-bar bg-success" style="width:<?= $level1_pct ?>%"><?= $level1_pct ?>%</div>
                    </div>
                </div>
                <div class="col-md-6">
                    <div class="d-flex align-items-center mb-1">
                        <strong class="me-2">Level 2 — Center Director Approval</strong>
                        <?php if ($level2_done): ?>
                            <span class="badge bg-success">Approved</span>
                        <?php elseif (!empty($approval_summary['level2'])): ?>
                            <span class="badge bg-warning text-dark">Pending</span>
                        <?php else: ?>
                            <span class="badge bg-secondary">Waiting for Level 1</span>
                        <?php endif; ?>
                    </div>
                    <div class="progress" style="height:20px;">
                        <div class="progress-bar <?= $level2_done ? 'bg-success' : 'bg-secondary' ?>" style="width:<?= $level2_done ? '100' : (!empty($approval_summary['level2']) ? '50' : '0') ?>%">
                            <?= $level2_done ? '100%' : (!empty($approval_summary['level2']) ? 'Pending' : '') ?>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Level 1 Approval Details -->
            <?php
            $level1_colspan = 6 + ($status === 'Level1 Reviewing' ? 1 : 0) + ($can_bulk_level1 ? 1 : 0);
            ?>
            <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mt-3 mb-2">
                <h6 class="mb-0"><i class="fas fa-users"></i> Level 1 — Team Leader Approvals
                    <?php if (!$show_all_level1): ?>
                        <small class="text-muted fw-normal">(your team&apos;s risks only)</small>
                    <?php elseif (!empty($my_level1_team_ids)): ?>
                        <small class="text-muted fw-normal">(you can approve risks for your team only)</small>
                    <?php endif; ?>
                </h6>
                <?php if ($can_bulk_level1): ?>
                <div id="level1BulkToolbar" class="d-flex flex-wrap align-items-center gap-2">
                    <span class="text-muted small" id="level1SelectedCount">0 selected</span>
                    <button type="button" class="btn btn-outline-secondary btn-sm" id="level1SelectAllBtn">
                        Select all mine
                    </button>
                    <button type="button" class="btn btn-success btn-sm level1-bulk-action-btn" data-action="Approved" disabled>
                        <i class="fas fa-check-double"></i> Approve selected
                    </button>
                    <button type="button" class="btn btn-danger btn-sm level1-bulk-action-btn" data-action="Rejected" disabled>
                        <i class="fas fa-times"></i> Reject selected
                    </button>
                </div>
                <?php endif; ?>
            </div>
            <div class="table-responsive">
                <table class="table table-sm table-bordered mb-3" id="level1ApprovalsTable">
                    <thead class="table-light">
                        <tr>
                            <?php if ($can_bulk_level1): ?>
                                <th style="width:36px">
                                    <input type="checkbox" class="form-check-input" id="level1SelectAllCheckbox" title="Select all pending risks assigned to you">
                                </th>
                            <?php endif; ?>
                            <th>Risk</th>
                            <th>Team</th>
                            <th>Team Leader</th>
                            <th style="width:100px">Status</th>
                            <th>Comment</th>
                            <th>Reviewed At</th>
                            <?php if ($status === 'Level1 Reviewing'): ?>
                                <th style="width:150px">Action</th>
                            <?php endif; ?>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($visible_level1)): ?>
                            <tr><td colspan="<?= $level1_colspan ?>" class="text-center text-muted">No Level 1 approvals to display.</td></tr>
                        <?php else: ?>
                            <?php foreach ($visible_level1 as $a): ?>
                                <?php
                                    $can_act = $status === 'Level1 Reviewing'
                                        && $a['status'] === 'Pending'
                                        && rbac_can_approve_cycle($current_user_id, $a, 1);
                                    $risk_label = !empty($a['risk_code'])
                                        ? $a['risk_code']
                                        : (!empty($a['risk_subject']) ? try_decrypt($a['risk_subject']) : 'Risk #' . risk_get_display_id((int) $a['risk_id']));
                                    $team_label = !empty($a['risk_team_name'])
                                        ? $a['risk_team_name']
                                        : ((int)($a['risk_team_id'] ?? 0) > 0 ? 'Team #' . (int)$a['risk_team_id'] : '—');
                                    if ($a['status'] === 'Approved')      $status_badge = '<span class="badge bg-success">Approved</span>';
                                    elseif ($a['status'] === 'Rejected')  $status_badge = '<span class="badge bg-danger">Rejected</span>';
                                    else                                   $status_badge = '<span class="badge bg-warning text-dark">Pending</span>';
                                ?>
                                <tr>
                                    <?php if ($can_bulk_level1): ?>
                                        <td>
                                            <?php if ($can_act): ?>
                                                <input type="checkbox" class="form-check-input level1-approval-checkbox"
                                                       value="<?= (int)$a['id'] ?>">
                                            <?php endif; ?>
                                        </td>
                                    <?php endif; ?>
                                    <td><?= $escaper->escapeHtml($risk_label) ?></td>
                                    <td><?= $escaper->escapeHtml($team_label) ?></td>
                                    <td><?= $escaper->escapeHtml($a['reviewer_name'] ?? 'Unknown') ?></td>
                                    <td><?= $status_badge ?></td>
                                    <td><?= $escaper->escapeHtml($a['comment'] ?? '') ?></td>
                                    <td><?= $a['reviewed_at'] ? $escaper->escapeHtml($a['reviewed_at']) : '—' ?></td>
                                    <?php if ($status === 'Level1 Reviewing'): ?>
                                        <td>
                                            <?php if ($can_act): ?>
                                                <button class="btn btn-success btn-sm approval-action-btn"
                                                        data-approval-id="<?= (int)$a['id'] ?>" data-action="Approved">
                                                    <i class="fas fa-check"></i>
                                                </button>
                                                <button class="btn btn-danger btn-sm approval-action-btn"
                                                        data-approval-id="<?= (int)$a['id'] ?>" data-action="Rejected">
                                                    <i class="fas fa-times"></i>
                                                </button>
                                            <?php else: ?>
                                                <span class="text-muted">—</span>
                                            <?php endif; ?>
                                        </td>
                                    <?php endif; ?>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>

            <!-- Level 2 Approval Details -->
            <?php if ($show_level2 && !empty($approval_summary['level2'])): ?>
            <h6 class="mt-3"><i class="fas fa-user-tie"></i> Level 2 — Center Director Approval</h6>
            <div class="table-responsive">
                <table class="table table-sm table-bordered mb-0">
                    <thead class="table-light">
                        <tr>
                            <th>Center Director</th>
                            <th style="width:100px">Status</th>
                            <th>Comment</th>
                            <th>Reviewed At</th>
                            <?php if ($status === 'Waiting Level2'): ?>
                                <th style="width:200px">Action</th>
                            <?php endif; ?>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($approval_summary['level2'] as $a): ?>
                            <?php
                                $can_act = $a['status'] === 'Pending'
                                    && $status === 'Waiting Level2'
                                    && rbac_can_approve_cycle($current_user_id, $a, 2);
                                if ($a['status'] === 'Approved')      $status_badge = '<span class="badge bg-success">Approved</span>';
                                elseif ($a['status'] === 'Rejected')  $status_badge = '<span class="badge bg-danger">Rejected</span>';
                                else                                   $status_badge = '<span class="badge bg-warning text-dark">Pending</span>';
                            ?>
                            <tr>
                                <td><?= $escaper->escapeHtml($a['reviewer_name'] ?? 'Unknown') ?></td>
                                <td><?= $status_badge ?></td>
                                <td><?= $escaper->escapeHtml($a['comment'] ?? '') ?></td>
                                <td><?= $a['reviewed_at'] ? $escaper->escapeHtml($a['reviewed_at']) : '—' ?></td>
                                <?php if ($status === 'Waiting Level2'): ?>
                                    <td>
                                        <?php if ($can_act): ?>
                                            <button class="btn btn-success btn-sm approval-action-btn"
                                                    data-approval-id="<?= (int)$a['id'] ?>" data-action="Approved">
                                                <i class="fas fa-check"></i> Approve
                                            </button>
                                            <button class="btn btn-danger btn-sm approval-action-btn"
                                                    data-approval-id="<?= (int)$a['id'] ?>" data-action="Rejected">
                                                <i class="fas fa-times"></i> Reject
                                            </button>
                                        <?php else: ?>
                                            <span class="text-muted">—</span>
                                        <?php endif; ?>
                                    </td>
                                <?php endif; ?>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
        </div>
    </div>

    <!-- Bulk Level 1 Approval Modal -->
    <?php if ($can_bulk_level1): ?>
    <div class="modal fade" id="level1BulkActionModal" tabindex="-1">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="level1BulkActionTitle">Bulk Approval</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <form method="post" id="level1BulkActionForm">
                    <div class="modal-body">
                        <input type="hidden" name="approval_action" id="level1BulkActionType">
                        <p class="mb-2" id="level1BulkActionSummary"></p>
                        <div id="level1BulkApprovalIds"></div>
                        <div class="mb-3">
                            <label class="form-label fw-bold">Comment <span id="level1BulkCommentRequired" class="text-danger d-none">(required for rejection)</span></label>
                            <textarea name="approval_comment" id="level1BulkComment" class="form-control" rows="3" placeholder="Enter your comment..."></textarea>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" name="process_bulk_level1_approval" class="btn btn-sm" id="level1BulkSubmitBtn">Confirm</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <!-- Approval Action Modal -->
    <div class="modal fade" id="approvalActionModal" tabindex="-1">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="approvalActionTitle">Approval Action</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <form method="post">
                    <div class="modal-body">
                        <input type="hidden" name="approval_id" id="approvalActionId">
                        <input type="hidden" name="approval_action" id="approvalActionType">
                        <div class="mb-3">
                            <label class="form-label fw-bold">Comment <span id="commentRequired" class="text-danger d-none">(required for rejection)</span></label>
                            <textarea name="approval_comment" id="approvalComment" class="form-control" rows="3" placeholder="Enter your comment..."></textarea>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" name="process_approval" class="btn btn-sm" id="approvalSubmitBtn">Confirm</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <script>
    document.addEventListener('DOMContentLoaded', function() {
        document.querySelectorAll('.approval-action-btn').forEach(function(btn) {
            btn.addEventListener('click', function() {
                var approvalId = this.getAttribute('data-approval-id');
                var action = this.getAttribute('data-action');
                document.getElementById('approvalActionId').value = approvalId;
                document.getElementById('approvalActionType').value = action;
                
                var title = document.getElementById('approvalActionTitle');
                var submitBtn = document.getElementById('approvalSubmitBtn');
                var commentReq = document.getElementById('commentRequired');
                var commentField = document.getElementById('approvalComment');
                
                if (action === 'Approved') {
                    title.textContent = 'Confirm Approval';
                    submitBtn.className = 'btn btn-success btn-sm';
                    submitBtn.textContent = 'Approve';
                    commentReq.classList.add('d-none');
                    commentField.required = false;
                } else {
                    title.textContent = 'Confirm Rejection';
                    submitBtn.className = 'btn btn-danger btn-sm';
                    submitBtn.textContent = 'Reject';
                    commentReq.classList.remove('d-none');
                    commentField.required = true;
                }
                
                commentField.value = '';
                var modal = new bootstrap.Modal(document.getElementById('approvalActionModal'));
                modal.show();
            });
        });

        var bulkToolbar = document.getElementById('level1BulkToolbar');
        if (bulkToolbar) {
            var bulkModalEl = document.getElementById('level1BulkActionModal');
            var bulkIdsContainer = document.getElementById('level1BulkApprovalIds');
            var bulkCountEl = document.getElementById('level1SelectedCount');
            var bulkSelectAllCb = document.getElementById('level1SelectAllCheckbox');
            var bulkSelectAllBtn = document.getElementById('level1SelectAllBtn');
            var bulkActionBtns = document.querySelectorAll('.level1-bulk-action-btn');
            var rowCheckboxes = function() {
                return document.querySelectorAll('.level1-approval-checkbox');
            };

            function getSelectedLevel1Ids() {
                var ids = [];
                rowCheckboxes().forEach(function(cb) {
                    if (cb.checked) {
                        ids.push(cb.value);
                    }
                });
                return ids;
            }

            function updateLevel1BulkUi() {
                var ids = getSelectedLevel1Ids();
                var count = ids.length;
                var total = rowCheckboxes().length;
                if (bulkCountEl) {
                    bulkCountEl.textContent = count + ' selected';
                }
                bulkActionBtns.forEach(function(btn) {
                    btn.disabled = count === 0;
                });
                if (bulkSelectAllCb) {
                    bulkSelectAllCb.indeterminate = count > 0 && count < total;
                    bulkSelectAllCb.checked = total > 0 && count === total;
                }
            }

            rowCheckboxes().forEach(function(cb) {
                cb.addEventListener('change', updateLevel1BulkUi);
            });

            if (bulkSelectAllCb) {
                bulkSelectAllCb.addEventListener('change', function() {
                    var checked = bulkSelectAllCb.checked;
                    rowCheckboxes().forEach(function(cb) {
                        cb.checked = checked;
                    });
                    updateLevel1BulkUi();
                });
            }

            if (bulkSelectAllBtn) {
                bulkSelectAllBtn.addEventListener('click', function() {
                    rowCheckboxes().forEach(function(cb) {
                        cb.checked = true;
                    });
                    updateLevel1BulkUi();
                });
            }

            bulkActionBtns.forEach(function(btn) {
                btn.addEventListener('click', function() {
                    var ids = getSelectedLevel1Ids();
                    if (!ids.length) {
                        return;
                    }
                    var action = btn.getAttribute('data-action');
                    document.getElementById('level1BulkActionType').value = action;
                    bulkIdsContainer.innerHTML = '';
                    ids.forEach(function(id) {
                        var input = document.createElement('input');
                        input.type = 'hidden';
                        input.name = 'approval_ids[]';
                        input.value = id;
                        bulkIdsContainer.appendChild(input);
                    });

                    var title = document.getElementById('level1BulkActionTitle');
                    var summary = document.getElementById('level1BulkActionSummary');
                    var submitBtn = document.getElementById('level1BulkSubmitBtn');
                    var commentReq = document.getElementById('level1BulkCommentRequired');
                    var commentField = document.getElementById('level1BulkComment');

                    summary.textContent = 'You are about to ' + (action === 'Approved' ? 'approve' : 'reject')
                        + ' ' + ids.length + ' risk(s).';
                    commentField.value = '';

                    if (action === 'Approved') {
                        title.textContent = 'Confirm bulk approval';
                        submitBtn.className = 'btn btn-success btn-sm';
                        submitBtn.textContent = 'Approve ' + ids.length + ' risk(s)';
                        commentReq.classList.add('d-none');
                        commentField.required = false;
                    } else {
                        title.textContent = 'Confirm bulk rejection';
                        submitBtn.className = 'btn btn-danger btn-sm';
                        submitBtn.textContent = 'Reject ' + ids.length + ' risk(s)';
                        commentReq.classList.remove('d-none');
                        commentField.required = true;
                    }

                    var bulkModal = new bootstrap.Modal(bulkModalEl);
                    bulkModal.show();
                });
            });

            updateLevel1BulkUi();
        }
    });
    </script>
    <?php
    return ob_get_clean();
}

/*=============================================================
 * RENDER FUNCTION — JAVASCRIPT
 *=============================================================*/

/***********************************************
 * FUNCTION: RENDER DETAIL PAGE SCRIPTS        *
 ***********************************************/
function render_detail_page_scripts() {
    global $escaper, $lang;
    ob_start();
    ?>
    <script>
    document.addEventListener('DOMContentLoaded', function() {

        // === Cycle Risks Table Sorting ===
        const table = document.getElementById('cycleRisksTable');
        if (table) {
            const headers = table.querySelectorAll('th.sortable');
            headers.forEach(function(header) {
                header.style.cursor = 'pointer';
                header.addEventListener('click', function() {
                    const tbody = table.querySelector('tbody');
                    const rows = Array.from(tbody.querySelectorAll('tr'));
                    const colIndex = Array.from(header.parentNode.children).indexOf(header);
                    const ascending = !header.classList.contains('sort-asc');
                    headers.forEach(h => h.classList.remove('sort-asc', 'sort-desc'));
                    header.classList.add(ascending ? 'sort-asc' : 'sort-desc');
                    rows.sort(function(a, b) {
                        const aText = a.children[colIndex] ? a.children[colIndex].textContent.trim() : '';
                        const bText = b.children[colIndex] ? b.children[colIndex].textContent.trim() : '';
                        return ascending ? aText.localeCompare(bText) : bText.localeCompare(aText);
                    });
                    rows.forEach(row => tbody.appendChild(row));
                });
            });
        }

        // === Add Risks Modal: Filter, Select All, Counter ===
        const filterRiskCode = document.getElementById('filterRiskCode');
        const filterTeam = document.getElementById('filterTeam');
        const filterRegulation = document.getElementById('filterRegulation');
        const clearRiskFilters = document.getElementById('clearRiskFilters');
        const availTable = document.getElementById('availableRisksTable');
        const checkAllBox = document.getElementById('checkAllBox');
        const selectAllBtn = document.getElementById('selectAllRisks');
        const deselectAllBtn = document.getElementById('deselectAllRisks');
        const selectedCountEl = document.getElementById('selectedCount');
        const btnAddSelected = document.getElementById('btnAddSelected');

        if (!availTable) return;

        // Team(s) filter grouped by Center, matching the reporting pages.
        const allTeamsText = <?= json_encode($lang['AllTeams'] ?? 'All Teams') ?>;
        if (filterTeam && window.jQuery && window.jQuery.fn && window.jQuery.fn.multiselect) {
            window.jQuery(filterTeam).multiselect({
                allSelectedText: allTeamsText,
                nonSelectedText: allTeamsText,
                selectAllText: allTeamsText,
                includeSelectAllOption: true,
                enableClickableOptGroups: true,
                indentGroupOptions: true,
                enableCaseInsensitiveFiltering: true,
                maxHeight: 300,
                buttonWidth: '100%',
            });
        }

        function getSelectedTeamIds() {
            if (!filterTeam) return [];
            if (window.jQuery) {
                const values = window.jQuery(filterTeam).val() || [];
                return (Array.isArray(values) ? values : [values]).map(String).filter(v => v !== '');
            }
            return filterTeam.value ? [String(filterTeam.value)] : [];
        }

        const allRows = Array.from(availTable.querySelectorAll('tbody tr.risk-row'));
        const allCheckboxes = availTable.querySelectorAll('.risk-checkbox');

        function updateCount() {
            const checked = availTable.querySelectorAll('.risk-checkbox:checked').length;
            if (selectedCountEl) selectedCountEl.textContent = checked + ' selected';
            if (btnAddSelected) btnAddSelected.disabled = (checked === 0);
            if (checkAllBox) {
                const visibleBoxes = getVisibleCheckboxes();
                const visibleChecked = visibleBoxes.filter(cb => cb.checked).length;
                checkAllBox.checked = visibleBoxes.length > 0 && visibleChecked === visibleBoxes.length;
                checkAllBox.indeterminate = visibleChecked > 0 && visibleChecked < visibleBoxes.length;
            }
        }

        function getVisibleCheckboxes() {
            return allRows
                .filter(row => row.style.display !== 'none')
                .map(row => row.querySelector('.risk-checkbox'))
                .filter(Boolean);
        }

        function applyRiskFilters() {
            const codeQuery = filterRiskCode ? filterRiskCode.value.toLowerCase().trim() : '';
            const teamIds = getSelectedTeamIds();
            const regulationId = filterRegulation ? filterRegulation.value : '';
            allRows.forEach(function(row) {
                const code = (row.getAttribute('data-risk-code') || '').toLowerCase();
                const rowTeamId = row.getAttribute('data-team-id') || '';
                const rowRegulationId = row.getAttribute('data-regulation-id') || '';
                const codeMatch = !codeQuery || code.indexOf(codeQuery) !== -1;
                const teamMatch = teamIds.length === 0 || teamIds.indexOf(rowTeamId) !== -1;
                const regulationMatch = !regulationId || rowRegulationId === regulationId;
                row.style.display = (codeMatch && teamMatch && regulationMatch) ? '' : 'none';
            });
            updateCount();
        }

        if (filterRiskCode) {
            filterRiskCode.addEventListener('input', applyRiskFilters);
        }
        if (filterTeam) {
            if (window.jQuery && window.jQuery.fn && window.jQuery.fn.multiselect) {
                // bootstrap-multiselect fires change through jQuery, not as a native event.
                window.jQuery(filterTeam).on('change', applyRiskFilters);
            } else {
                filterTeam.addEventListener('change', applyRiskFilters);
            }
        }
        if (filterRegulation) {
            filterRegulation.addEventListener('change', applyRiskFilters);
        }
        if (clearRiskFilters) {
            clearRiskFilters.addEventListener('click', function() {
                if (filterRiskCode) filterRiskCode.value = '';
                if (filterTeam) {
                    if (window.jQuery && window.jQuery.fn && window.jQuery.fn.multiselect && window.jQuery(filterTeam).data('multiselect')) {
                        window.jQuery(filterTeam).multiselect('deselectAll', false);
                    } else {
                        filterTeam.value = '';
                    }
                }
                if (filterRegulation) filterRegulation.value = '';
                applyRiskFilters();
            });
        }

        allCheckboxes.forEach(function(cb) {
            cb.addEventListener('change', updateCount);
        });

        if (checkAllBox) {
            checkAllBox.addEventListener('change', function() {
                const checked = this.checked;
                getVisibleCheckboxes().forEach(function(cb) { cb.checked = checked; });
                updateCount();
            });
        }

        if (selectAllBtn) {
            selectAllBtn.addEventListener('click', function() {
                getVisibleCheckboxes().forEach(function(cb) { cb.checked = true; });
                updateCount();
            });
        }
        if (deselectAllBtn) {
            deselectAllBtn.addEventListener('click', function() {
                allCheckboxes.forEach(function(cb) { cb.checked = false; });
                updateCount();
            });
        }

        allRows.forEach(function(row) {
            row.style.cursor = 'pointer';
            row.addEventListener('click', function(e) {
                if (e.target.tagName === 'INPUT') return;
                const cb = row.querySelector('.risk-checkbox');
                if (cb) { cb.checked = !cb.checked; updateCount(); }
            });
        });

        updateCount();
    });
    </script>
    <?php
    return ob_get_clean();
}
