<?php


require_once(realpath(__DIR__ . '/risk_id_helper.php'));
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * Risk approval workflow UI helpers.
 */

require_once realpath(__DIR__ . '/risk_approval.php');

function risk_approval_ui_label(string $key, string $fallback): string
{
    global $lang;

    return $lang[$key] ?? $fallback;
}

function risk_approval_badge_class(string $approval_status): string
{
    switch (risk_approval_normalize_status($approval_status)) {
        case RISK_APPROVAL_STATUS_PENDING:
            return 'bg-warning text-dark';
        case RISK_APPROVAL_STATUS_APPROVED:
            return 'bg-success';
        case RISK_APPROVAL_STATUS_REJECTED:
            return 'bg-danger';
        case RISK_APPROVAL_STATUS_ESCALATED:
            return 'bg-info text-dark';
        default:
            return 'bg-secondary';
    }
}

function risk_approval_status_label(string $approval_status): string
{
    $map = [
        RISK_APPROVAL_STATUS_PENDING => risk_approval_ui_label('ApprovalPending', 'Pending'),
        RISK_APPROVAL_STATUS_APPROVED => risk_approval_ui_label('ApprovalApproved', 'Approved'),
        RISK_APPROVAL_STATUS_REJECTED => risk_approval_ui_label('ApprovalRejected', 'Rejected'),
        RISK_APPROVAL_STATUS_ESCALATED => risk_approval_ui_label('ApprovalEscalated', 'Escalated'),
    ];

    $normalized = risk_approval_normalize_status($approval_status);

    return $map[$normalized] ?? ucfirst(strtolower($normalized));
}

function render_approval_badge(array $risk): void
{
    global $escaper;

    if (!risk_approval_columns_ready()) {
        return;
    }

    $status = risk_approval_normalize_status($risk['approval_status'] ?? RISK_APPROVAL_STATUS_PENDING);
    $class = risk_approval_badge_class($status);
    $label = risk_approval_status_label($status);

    echo '<span class="badge ' . $escaper->escapeHtml($class) . ' risk-approval-badge">' . $escaper->escapeHtml($label) . '</span>';
}

/**
 * SLA indicator for pending approval dashboard (ON TIME / DUE SOON / OVERDUE).
 */
function render_approval_sla_badge(?string $sla_status, ?string $due_date = null): void
{
    global $escaper;

    require_once realpath(__DIR__ . '/approval_workflow_engine.php');

    $sla_status = $sla_status ?: approval_workflow_sla_status($due_date);
    $labels = [
        APPROVAL_SLA_ON_TIME => risk_approval_ui_label('ApprovalSlaOnTime', 'On time'),
        APPROVAL_SLA_DUE_SOON => risk_approval_ui_label('ApprovalSlaDueSoon', 'Due soon'),
        APPROVAL_SLA_OVERDUE => risk_approval_ui_label('ApprovalSlaOverdue', 'Overdue'),
    ];
    $classes = [
        APPROVAL_SLA_ON_TIME => 'bg-success',
        APPROVAL_SLA_DUE_SOON => 'bg-warning text-dark',
        APPROVAL_SLA_OVERDUE => 'bg-danger',
    ];

    $label = $labels[$sla_status] ?? $sla_status;
    $class = $classes[$sla_status] ?? 'bg-secondary';
    $title = $due_date ? ('Due: ' . $due_date) : '';

    echo '<span class="badge ' . $escaper->escapeHtml($class) . '"'
        . ($title !== '' ? ' title="' . $escaper->escapeHtml($title) . '"' : '')
        . '>' . $escaper->escapeHtml($label) . '</span>';
}

function render_approval_dashboard_risk_score_badge(array $risk_row, string $which): void
{
    global $escaper;

    if (!function_exists('render_risk_datatable_scoring_cell_html')) {
        require_once realpath(__DIR__ . '/risk_level_method.php');
    }

    $html = render_risk_datatable_scoring_cell_html($risk_row, $which);
    if ($html === '') {
        echo '<span class="text-muted">—</span>';
        return;
    }

    echo $html;
}

function render_approval_progress(array $risk): void
{
    global $escaper;

    if (!risk_approval_columns_ready()) {
        return;
    }

    $max_level = risk_approval_max_level();
    $approval_status = risk_approval_normalize_status($risk['approval_status'] ?? RISK_APPROVAL_STATUS_PENDING);
    $approval_level = (int)($risk['approval_level'] ?? 0);

    $steps = [];
    for ($i = 1; $i <= $max_level; $i++) {
        $steps[] = 'L' . $i;
    }
    $steps[] = risk_approval_ui_label('ApprovalApproved', 'Approved');

    $completed_through = 0;
    if (risk_approval_is_approved($approval_status)) {
        $completed_through = count($steps);
    } elseif (risk_approval_is_pending($approval_status)) {
        $completed_through = max(0, $approval_level - 1);
    }

    echo '<div class="risk-approval-progress d-flex flex-wrap align-items-center gap-2 mt-2">';
    foreach ($steps as $index => $step_label) {
        $step_num = $index + 1;
        $is_complete = $step_num <= $completed_through;
        $is_active = !$is_complete
            && risk_approval_is_pending($approval_status)
            && (
                ($index < $max_level && $approval_level === $index + 1)
                || ($index === $max_level && $approval_level > $max_level)
            );

        $class = 'badge rounded-pill ';
        if ($is_complete) {
            $class .= 'bg-success';
        } elseif ($is_active) {
            $class .= 'bg-warning text-dark';
        } else {
            $class .= 'bg-light text-muted border';
        }

        echo '<span class="' . $escaper->escapeHtml($class) . '">' . $escaper->escapeHtml($step_label) . '</span>';
        if ($index < count($steps) - 1) {
            echo '<span class="text-muted">→</span>';
        }
    }
    echo '</div>';
}

function render_approval_edit_lock_warning(): void
{
    global $escaper;

    if (function_exists('risk_versions_schema_ready') && risk_versions_schema_ready()) {
        render_risk_version_edit_notice();

        return;
    }

    echo '<div class="alert alert-warning risk-approval-lock-warning" role="alert">'
        . $escaper->escapeHtml(risk_approval_ui_label('RiskApprovedAndLocked', 'This risk is approved and locked. Risk description, impact, and likelihood cannot be edited.'))
        . '</div>';
}

/**
 * Inform users that editing an approved version creates a new draft version.
 */
function render_risk_version_edit_notice(): void
{
    global $escaper;

    echo '<div class="alert alert-info risk-version-edit-notice" role="alert">'
        . $escaper->escapeHtml(risk_approval_ui_label(
            'RiskVersionApprovedEditNotice',
            'This version is approved. Editing will create a new version.'
        ))
        . '</div>';
}

function risk_version_status_label(string $approval_status, bool $is_active = false): string
{
    $status = risk_version_normalize_approval($approval_status);
    $base = match ($status) {
        RISK_VERSION_APPROVAL_APPROVED => 'Approved',
        RISK_VERSION_APPROVAL_REQUIRES_REAPPROVAL => 'Requires re-approval',
        default => 'Draft',
    };

    if ($is_active && $status === RISK_VERSION_APPROVAL_DRAFT) {
        return 'Active - Draft';
    }

    if ($is_active) {
        return 'Active - ' . $base;
    }

    return $base;
}

function risk_version_source_label(string $source): string
{
    return match (strtoupper(trim($source))) {
        RISK_VERSION_SOURCE_IMPORT => 'Imported',
        RISK_VERSION_SOURCE_CONVERSION => 'Converted',
        default => 'User edit',
    };
}

/**
 * Render version history timeline for risk detail page.
 */
function render_risk_version_timeline(int $display_risk_id): void
{
    global $escaper;

    if (!function_exists('risk_versions_schema_ready') || !risk_versions_schema_ready()) {
        return;
    }

    if (!function_exists('risk_version_list_for_risk')) {
        require_once realpath(__DIR__ . '/risk_versions.php');
    }

    $internal_id = risk_parse_input_id($display_risk_id);
    if ($internal_id <= 0) {
        return;
    }

    $versions = risk_version_list_for_risk($internal_id);
    if ($versions === []) {
        return;
    }

    echo '<div class="risk-version-timeline mt-3 mb-3">';
    echo '<h6 class="text-muted mb-2">' . $escaper->escapeHtml(risk_approval_ui_label('RiskVersionHistory', 'Version history')) . '</h6>';
    echo '<ul class="list-unstyled mb-0 risk-version-list">';

    foreach ($versions as $version) {
        $version_no = (int) ($version['version_no'] ?? 0);
        $is_active = !empty($version['is_active']);
        $label = risk_version_status_label((string) ($version['approval_status'] ?? ''), $is_active);
        $source_label = risk_version_source_label((string) ($version['source'] ?? ''));
        $created_at = !empty($version['created_at']) ? $escaper->escapeHtml((string) $version['created_at']) : '';

        $item_class = $is_active ? 'fw-semibold text-primary' : 'text-muted';
        echo '<li class="risk-version-item ' . $item_class . '">';
        echo '<span class="risk-version-no">v' . $escaper->escapeHtml((string) $version_no) . '</span>';
        echo ' <span class="risk-version-status">(' . $escaper->escapeHtml($label) . ')</span>';
        echo ' <span class="risk-version-source text-muted small">— ' . $escaper->escapeHtml($source_label) . '</span>';
        if ($created_at !== '') {
            echo ' <span class="risk-version-date small text-muted">' . $created_at . '</span>';
        }
        echo '</li>';
    }

    echo '</ul></div>';
}

function render_approval_actions(array $risk, int $user_id, int $display_risk_id): void
{
    global $escaper;

    if (!risk_approval_columns_ready() || $user_id <= 0) {
        return;
    }

    if (strtolower((string)($risk['status'] ?? '')) === 'Closed') {
        return;
    }

    $approval_status = risk_approval_normalize_status($risk['approval_status'] ?? RISK_APPROVAL_STATUS_PENDING);
    $pending_level = risk_approval_pending_level($risk);
    $can_submit = risk_approval_is_rejected($approval_status)
        && (has_permission('modify_risks') || (int)($risk['owner'] ?? 0) === $user_id);

    $show_approve = risk_approval_is_pending($approval_status)
        && $pending_level > 0
        && is_user_approver($user_id, $display_risk_id);

    $show_reject = $show_approve;

    if (!$can_submit && !$show_approve && !$show_reject) {
        return;
    }

    $action_url = '/management/approval_action.php';
    $reject_required_msg = $escaper->escapeHtml(risk_approval_ui_label('ApprovalRejectCommentRequired', 'A comment is required when rejecting a risk.'));

    echo '<div class="risk-approval-actions mt-3 pt-3 border-top">';

    if ($can_submit) {
        echo '<form method="post" action="' . $escaper->escapeHtml($action_url) . '" class="d-inline-block me-2 mb-2 risk-approval-form-submit">';
        echo '<input type="hidden" name="id" value="' . $escaper->escapeHtml((string)$display_risk_id) . '">';
        echo '<input type="hidden" name="approval_action" value="submit">';
        echo '<button type="submit" class="btn btn-primary risk-approval-confirm" data-confirm="'
            . $escaper->escapeHtml(risk_approval_ui_label('ApprovalSubmitConfirm', 'Submit this risk for approval?'))
            . '">' . $escaper->escapeHtml(risk_approval_ui_label('SubmitForApproval', 'Submit for Approval')) . '</button>';
        echo '</form>';
    }

    if ($show_approve) {
        echo '<form method="post" action="' . $escaper->escapeHtml($action_url) . '" class="d-inline-block me-2 mb-2">';
        echo '<input type="hidden" name="id" value="' . $escaper->escapeHtml((string)$display_risk_id) . '">';
        echo '<input type="hidden" name="approval_action" value="approve">';
        echo '<div class="mb-2">';
        echo '<label class="form-label visually-hidden" for="approval_comment_approve">' . $escaper->escapeHtml(risk_approval_ui_label('Comments', 'Comments')) . '</label>';
        echo '<textarea class="form-control form-control-sm mb-2" id="approval_comment_approve" name="comments" rows="2" placeholder="'
            . $escaper->escapeHtml(risk_approval_ui_label('ApprovalOptionalComment', 'Optional comment')) . '"></textarea>';
        echo '<button type="submit" class="btn btn-success risk-approval-confirm" data-confirm="'
            . $escaper->escapeHtml(risk_approval_ui_label('ApprovalApproveConfirm', 'Approve this risk at the current level?'))
            . '">' . $escaper->escapeHtml(risk_approval_ui_label('ApproveLevel', 'Approve') . ' L' . $pending_level) . '</button>';
        echo '</div></form>';
    }

    if ($show_reject) {
        echo '<form method="post" action="' . $escaper->escapeHtml($action_url) . '" class="mb-2 risk-approval-form-reject" data-required-msg="' . $reject_required_msg . '">';
        echo '<input type="hidden" name="id" value="' . $escaper->escapeHtml((string)$display_risk_id) . '">';
        echo '<input type="hidden" name="approval_action" value="reject">';
        echo '<label class="form-label" for="approval_comment_reject">' . $escaper->escapeHtml(risk_approval_ui_label('RejectReason', 'Rejection reason')) . ' <span class="text-danger">*</span></label>';
        echo '<textarea class="form-control form-control-sm mb-2" id="approval_comment_reject" name="comments" rows="2" required></textarea>';
        echo '<button type="submit" class="btn btn-danger risk-approval-reject-btn">' . $escaper->escapeHtml(risk_approval_ui_label('RejectRisk', 'Reject')) . '</button>';
        echo '</form>';
    }

    echo '</div>';

    echo '<script>
    (function () {
        document.querySelectorAll(".risk-approval-confirm").forEach(function (btn) {
            btn.addEventListener("click", function (e) {
                var msg = btn.getAttribute("data-confirm") || "Are you sure?";
                if (!window.confirm(msg)) { e.preventDefault(); }
            });
        });
        document.querySelectorAll(".risk-approval-form-reject").forEach(function (form) {
            form.addEventListener("submit", function (e) {
                var ta = form.querySelector("textarea[name=comments]");
                if (!ta || !ta.value.trim()) {
                    e.preventDefault();
                    alert(form.getAttribute("data-required-msg") || "Comment required.");
                }
            });
        });
    })();
    </script>';
}

function render_approval_history(int $display_risk_id): void
{
    global $escaper;

    if (!risk_approval_history_table_ready()) {
        return;
    }

    $rows = get_risk_approval_history_rows($display_risk_id);

    echo '<div class="risk-approval-history mt-3">';
    echo '<h5 class="mb-2">' . $escaper->escapeHtml(risk_approval_ui_label('ApprovalHistory', 'Approval History')) . '</h5>';

    if (empty($rows)) {
        echo '<p class="text-muted mb-0">' . $escaper->escapeHtml(risk_approval_ui_label('NoApprovalHistory', 'No approval actions recorded yet.')) . '</p>';
        echo '</div>';
        return;
    }

    echo '<div class="table-responsive"><table class="table table-sm table-striped table-bordered mb-0">';
    echo '<thead><tr>';
    echo '<th>' . $escaper->escapeHtml(risk_approval_ui_label('User', 'User')) . '</th>';
    echo '<th>' . $escaper->escapeHtml(risk_approval_ui_label('Action', 'Action')) . '</th>';
    echo '<th>' . $escaper->escapeHtml(risk_approval_ui_label('Level', 'Level')) . '</th>';
    echo '<th>' . $escaper->escapeHtml(risk_approval_ui_label('DateAndTime', 'Date/Time')) . '</th>';
    echo '<th>' . $escaper->escapeHtml(risk_approval_ui_label('Comment', 'Comment')) . '</th>';
    echo '</tr></thead><tbody>';

    foreach ($rows as $row) {
        $actor = $row['actor_name'] ?: ('#' . (int)$row['actor_user_id']);
        $action = (string)$row['action'];
        $from_status = (string)($row['from_status'] ?? '');
        $to_status = (string)($row['to_status'] ?? '');
        $from_approval = (string)($row['from_approval_status'] ?? '');
        $to_approval = (string)($row['to_approval_status'] ?? '');
        $action_text = ucfirst($action);
        if ($from_approval !== '' || $to_approval !== '') {
            $action_text .= ': ' . $from_approval . ' → ' . $to_approval;
        } elseif ($from_status !== $to_status) {
            $action_text .= ': ' . $from_status . ' → ' . $to_status;
        }
        $level = 'L' . (int)($row['approval_level'] ?? 0);
        $when = $row['created_at'] ?? '';
        if ($when && function_exists('format_date')) {
            $when = format_date($when);
        }
        $comment = (string)($row['comments'] ?? '');

        echo '<tr>';
        echo '<td>' . $escaper->escapeHtml($actor) . '</td>';
        echo '<td>' . $escaper->escapeHtml($action_text) . '</td>';
        echo '<td>' . $escaper->escapeHtml($level) . '</td>';
        echo '<td>' . $escaper->escapeHtml((string)$when) . '</td>';
        echo '<td>' . $escaper->escapeHtml($comment) . '</td>';
        echo '</tr>';
    }

    echo '</tbody></table></div></div>';
}

function render_approval_panel(array $risk, int $user_id, int $display_risk_id): void
{
    if (!risk_approval_columns_ready()) {
        return;
    }

    global $escaper;

    $approval_status = risk_approval_normalize_status($risk['approval_status'] ?? RISK_APPROVAL_STATUS_PENDING);
    $panel_class = 'card-body my-2 border';
    if (risk_approval_is_rejected($approval_status)) {
        $panel_class .= ' border-danger';
    }

    echo '<div class="' . $escaper->escapeHtml($panel_class) . ' risk-approval-panel">';
    echo '<div class="d-flex flex-wrap align-items-center gap-2">';
    echo '<strong>' . $escaper->escapeHtml(risk_approval_ui_label('ApprovalStatus', 'Approval Status')) . ':</strong>';
    render_approval_badge($risk);
    echo '</div>';
    render_approval_progress($risk);
    render_approval_actions($risk, $user_id, $display_risk_id);
    render_approval_history($display_risk_id);
    echo '</div>';
}

/**
 * Compact inline approval actions for the Risk Approval Dashboard table.
 */
function render_approval_dashboard_table_actions(array $risk, int $user_id, int $display_risk_id, string $action_url = 'approval_action.php'): void
{
    global $escaper;

    if (!risk_approval_columns_ready() || $user_id <= 0) {
        return;
    }

    if (strtolower((string)($risk['status'] ?? '')) === 'closed') {
        return;
    }

    $approval_status = risk_approval_normalize_status($risk['approval_status'] ?? RISK_APPROVAL_STATUS_PENDING);
    $pending_level = risk_approval_pending_level($risk);
    $can_submit = risk_approval_is_rejected($approval_status)
        && (has_permission('modify_risks') || (int)($risk['owner'] ?? 0) === $user_id);

    $show_approve = risk_approval_is_pending($approval_status)
        && $pending_level > 0
        && is_user_approver($user_id, $display_risk_id);

    $show_reject = $show_approve;

    if (!$can_submit && !$show_approve && !$show_reject) {
        echo '<span class="text-muted">—</span>';
        return;
    }

    echo '<div class="approval-dashboard-actions d-flex flex-wrap gap-1">';

    if ($can_submit) {
        echo '<form method="post" action="' . $escaper->escapeHtml($action_url) . '" class="d-inline approval-dashboard-form-submit">';
        echo '<input type="hidden" name="id" value="' . $escaper->escapeHtml((string)$display_risk_id) . '">';
        echo '<input type="hidden" name="approval_action" value="submit">';
        risk_approval_dashboard_preserve_filter_hidden_fields();
        echo '<button type="submit" class="btn btn-sm btn-primary risk-approval-confirm" data-confirm="'
            . $escaper->escapeHtml(risk_approval_ui_label('ApprovalSubmitConfirm', 'Submit this risk for approval?'))
            . '">' . $escaper->escapeHtml(risk_approval_ui_label('SubmitForApproval', 'Submit')) . '</button>';
        echo '</form>';
    }

    if ($show_approve) {
        echo '<form method="post" action="' . $escaper->escapeHtml($action_url) . '" class="d-inline approval-dashboard-form-approve">';
        echo '<input type="hidden" name="id" value="' . $escaper->escapeHtml((string)$display_risk_id) . '">';
        echo '<input type="hidden" name="approval_action" value="approve">';
        risk_approval_dashboard_preserve_filter_hidden_fields();
        echo '<button type="submit" class="btn btn-sm btn-success risk-approval-confirm" data-confirm="'
            . $escaper->escapeHtml(risk_approval_ui_label('ApprovalApproveConfirm', 'Approve this risk at the current level?'))
            . '">' . $escaper->escapeHtml(risk_approval_ui_label('ApproveLevel', 'Approve') . ' L' . $pending_level) . '</button>';
        echo '</form>';
    }

    if ($show_reject) {
        echo '<button type="button" class="btn btn-sm btn-danger approval-dashboard-reject-btn"'
            . ' data-risk-id="' . $escaper->escapeHtml((string)$display_risk_id) . '"'
            . ' data-action-url="' . $escaper->escapeHtml($action_url) . '">'
            . $escaper->escapeHtml(risk_approval_ui_label('RejectRisk', 'Reject'))
            . '</button>';
    }

    echo '</div>';
}

/**
 * Hidden fields to preserve dashboard filters across POST actions.
 */
function risk_approval_dashboard_preserve_filter_hidden_fields(): void
{
    global $escaper;

    foreach (['approval_status', 'lifecycle_stage', 'team', 'owner', 'teams'] as $key) {
        if (!isset($_GET[$key]) || $_GET[$key] === '') {
            continue;
        }
        echo '<input type="hidden" name="' . $escaper->escapeHtml($key) . '" value="'
            . $escaper->escapeHtml((string)$_GET[$key]) . '">';
    }
}

/**
 * Reject modal + confirm handlers for the approval dashboard.
 */
function render_approval_dashboard_reject_modal(string $action_url = 'approval_action.php'): void
{
    global $escaper;

    $reject_required_msg = $escaper->escapeHtml(risk_approval_ui_label('ApprovalRejectCommentRequired', 'A comment is required when rejecting a risk.'));

    echo '<div class="modal fade" id="approval_dashboard_reject_modal" tabindex="-1" aria-labelledby="approval_dashboard_reject_modal_label" aria-hidden="true">';
    echo '<div class="modal-dialog"><div class="modal-content">';
    echo '<form method="post" action="' . $escaper->escapeHtml($action_url) . '" id="approval_dashboard_reject_form">';
    echo '<div class="modal-header">';
    echo '<h5 class="modal-title" id="approval_dashboard_reject_modal_label">'
        . $escaper->escapeHtml(risk_approval_ui_label('RejectRisk', 'Reject Risk')) . '</h5>';
    echo '<button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>';
    echo '</div>';
    echo '<div class="modal-body">';
    echo '<input type="hidden" name="id" id="approval_dashboard_reject_risk_id" value="">';
    echo '<input type="hidden" name="approval_action" value="reject">';
    risk_approval_dashboard_preserve_filter_hidden_fields();
    echo '<label class="form-label" for="approval_dashboard_reject_comments">'
        . $escaper->escapeHtml(risk_approval_ui_label('RejectReason', 'Rejection reason'))
        . ' <span class="text-danger">*</span></label>';
    echo '<textarea class="form-control" id="approval_dashboard_reject_comments" name="comments" rows="3" required></textarea>';
    echo '</div>';
    echo '<div class="modal-footer">';
    echo '<button type="button" class="btn btn-secondary" data-bs-dismiss="modal">'
        . $escaper->escapeHtml(risk_approval_ui_label('Cancel', 'Cancel')) . '</button>';
    echo '<button type="submit" class="btn btn-danger">'
        . $escaper->escapeHtml(risk_approval_ui_label('RejectRisk', 'Reject')) . '</button>';
    echo '</div>';
    echo '</form></div></div></div>';

    echo '<script>
    (function () {
        var rejectModalEl = document.getElementById("approval_dashboard_reject_modal");
        var rejectForm = document.getElementById("approval_dashboard_reject_form");
        var rejectRiskId = document.getElementById("approval_dashboard_reject_risk_id");
        var rejectComments = document.getElementById("approval_dashboard_reject_comments");
        var requiredMsg = ' . json_encode($reject_required_msg) . ';

        document.querySelectorAll(".approval-dashboard-reject-btn").forEach(function (btn) {
            btn.addEventListener("click", function () {
                rejectRiskId.value = btn.getAttribute("data-risk-id") || "";
                rejectComments.value = "";
                if (rejectModalEl && window.bootstrap) {
                    window.bootstrap.Modal.getOrCreateInstance(rejectModalEl).show();
                }
            });
        });

        document.querySelectorAll(".risk-approval-confirm").forEach(function (btn) {
            btn.addEventListener("click", function (e) {
                var msg = btn.getAttribute("data-confirm") || "Are you sure?";
                if (!window.confirm(msg)) {
                    e.preventDefault();
                }
            });
        });

        if (rejectForm) {
            rejectForm.addEventListener("submit", function (e) {
                if (!rejectComments.value.trim()) {
                    e.preventDefault();
                    alert(requiredMsg);
                }
            });
        }
    })();
    </script>';
}
