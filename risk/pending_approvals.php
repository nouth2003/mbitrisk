<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

require_once(realpath(__DIR__ . '/require_pending_approvals.php'));

require_once(realpath(__DIR__ . '/../includes/renderutils.php'));
require_once(realpath(__DIR__ . '/../includes/reporting.php'));
require_once(realpath(__DIR__ . '/../includes/risk_approval_ui.php'));

render_header_and_sidebar(
    ['datatables'],
    [],
    'PendingApprovals',
    'RiskManagement',
    'PendingApprovals'
);

$user_id = (int)($_SESSION['uid'] ?? 0);

if (!risk_approval_columns_ready()) {
    echo '<div class="card-body border my-2"><div class="alert alert-warning mb-0">'
        . $escaper->escapeHtml('Approval workflow is not available. Run the database upgrade first.')
        . '</div></div>';
    render_footer();
    exit(0);
}

$teamOptions = get_teams_by_login_user();
array_unshift($teamOptions, [
    'value' => '0',
    'name' => $lang['Unassigned'] ?? 'Unassigned',
]);

$teams = [];
if (isset($_GET['teams'])) {
    $teams = array_filter(explode(',', (string)$_GET['teams']), 'ctype_digit');
} elseif (is_array($teamOptions)) {
    foreach ($teamOptions as $teamOption) {
        $teams[] = (int)$teamOption['value'];
    }
}

$filter_team = isset($_GET['team']) && is_numeric($_GET['team']) ? (int)$_GET['team'] : 0;
$filter_owner = isset($_GET['owner']) && is_numeric($_GET['owner']) ? (int)$_GET['owner'] : 0;

$owner_options = get_approval_dashboard_owner_options($user_id);

// Inbox must not gate on membership team list — assignees / owners / admins
// still see the pending queue; optional team/owner filters remain.
$table_risks = get_pending_approval_risks_for_user($user_id, [
    'team' => $filter_team > 0 ? $filter_team : null,
    'owner' => $filter_owner > 0 ? $filter_owner : null,
]);

$pending_count = count($table_risks);
$page_title = $lang['PendingApprovals'] ?? 'Pending Approvals';
if ($pending_count > 0) {
    $page_title .= ' (' . $pending_count . ')';
}
?>
<div class="card-body border my-2">
    <div class="row align-items-center mb-3">
        <div class="col-md-8">
            <h4 class="mb-0"><?= $escaper->escapeHtml($page_title) ?></h4>
            <p class="text-muted mb-0"><?= $escaper->escapeHtml($lang['PendingApprovalsHelp'] ?? 'Risks awaiting your approval action.') ?></p>
        </div>
        <div class="col-md-4 text-md-end">
            <span class="badge bg-warning text-dark"><?= $escaper->escapeHtml($lang['ApprovalPending'] ?? 'Pending') ?>: <?= $escaper->escapeHtml((string)$pending_count) ?></span>
        </div>
    </div>

    <style>
    .approval-dashboard-table-scroll {
        overflow-x: auto;
        -webkit-overflow-scrolling: touch;
        width: 100%;
    }
    #pending_approvals_table {
        width: max-content;
        min-width: 100%;
        margin-bottom: 0;
    }
    #pending_approvals_table th,
    #pending_approvals_table td {
        white-space: nowrap;
        vertical-align: middle;
    }
    #pending_approvals_table th.approval-dashboard-subject-col,
    #pending_approvals_table td.approval-dashboard-subject-col {
        min-width: 28rem;
        max-width: 28rem;
        white-space: normal;
        word-break: break-word;
    }
    .pending-approvals-filter-actions {
        display: flex;
        align-items: center;
        gap: 0.5rem;
        width: 100%;
    }
    .pending-approvals-filter-btn {
        width: 40%;
        flex: 0 0 auto;
    }
    .pending-approvals-reset-btn {
        flex: 0 0 auto;
        padding-left: 0.5rem;
        padding-right: 0.5rem;
        white-space: nowrap;
    }
    </style>

    <form method="get" class="row g-3 align-items-end mb-4" id="pending_approvals_filters">
        <div class="col-md-4">
            <label class="form-label" for="filter_team"><?= $escaper->escapeHtml($lang['Team'] ?? 'Team') ?></label>
            <select class="form-select" name="team" id="filter_team">
                <option value=""><?= $escaper->escapeHtml($lang['All'] ?? 'All') ?></option>
                <?php foreach ($teamOptions as $teamOption): ?>
                <option value="<?= $escaper->escapeHtml((string)$teamOption['value']) ?>" <?= $filter_team === (int)$teamOption['value'] ? 'selected' : '' ?>>
                    <?= $escaper->escapeHtml((string)$teamOption['name']) ?>
                </option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-md-4">
            <label class="form-label" for="filter_owner"><?= $escaper->escapeHtml($lang['Owner'] ?? 'Owner') ?></label>
            <select class="form-select" name="owner" id="filter_owner">
                <option value=""><?= $escaper->escapeHtml($lang['All'] ?? 'All') ?></option>
                <?php foreach ($owner_options as $ownerOption): ?>
                <option value="<?= $escaper->escapeHtml((string)$ownerOption['value']) ?>" <?= $filter_owner === (int)$ownerOption['value'] ? 'selected' : '' ?>>
                    <?= $escaper->escapeHtml((string)$ownerOption['name']) ?>
                </option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-md-4">
            <label class="form-label invisible d-none d-md-block" aria-hidden="true">&nbsp;</label>
            <input type="hidden" name="teams" value="<?= $escaper->escapeHtml(implode(',', $teams)) ?>">
            <div class="pending-approvals-filter-actions">
                <button type="submit" class="btn btn-primary btn-sm pending-approvals-filter-btn"><?= $escaper->escapeHtml($lang['Filter'] ?? 'Filter') ?></button>
                <a href="pending_approvals.php" class="btn btn-link btn-sm pending-approvals-reset-btn p-0"><?= $escaper->escapeHtml($lang['Reset'] ?? 'Reset') ?></a>
            </div>
        </div>
    </form>

    <?php if (empty($table_risks)): ?>
    <div class="alert alert-info mb-0"><?= $escaper->escapeHtml($lang['NoPendingApprovals'] ?? 'You have no risks pending your approval.') ?></div>
    <?php else: ?>
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
        <div class="text-muted small"><?= $escaper->escapeHtml($lang['BulkActions'] ?? 'Bulk actions') ?></div>
        <form method="post" action="approval_action.php" id="pending_approvals_bulk_form" class="d-flex flex-wrap gap-2 align-items-center">
            <input type="hidden" name="approval_action" id="approval_bulk_action" value="bulk_approve">
            <?php
            foreach (['team', 'owner', 'teams'] as $filter_key) {
                if (!isset($_GET[$filter_key]) || $_GET[$filter_key] === '') {
                    continue;
                }
                echo '<input type="hidden" name="' . $escaper->escapeHtml($filter_key) . '" value="'
                    . $escaper->escapeHtml((string)$_GET[$filter_key]) . '">';
            }
            ?>
            <button type="submit" class="btn btn-success btn-sm" id="approval_bulk_approve_btn" disabled>
                <?= $escaper->escapeHtml($lang['ApproveSelected'] ?? 'Approve Selected') ?>
            </button>
            <span class="text-muted small" id="approval_bulk_selected_count">0 <?= $escaper->escapeHtml($lang['Selected'] ?? 'selected') ?></span>
        </form>
    </div>

    <div class="approval-dashboard-table-scroll table-responsive">
        <table class="table table-striped table-bordered" id="pending_approvals_table">
            <thead>
                <tr>
                    <th class="text-center" style="width:2.5rem">
                        <input type="checkbox" class="form-check-input" id="approval_select_all" title="<?= $escaper->escapeHtml($lang['CheckAll'] ?? 'Check all') ?>">
                    </th>
                    <th><?= $escaper->escapeHtml($lang['RiskId'] ?? 'Risk ID') ?></th>
                    <th class="approval-dashboard-subject-col"><?= $escaper->escapeHtml($lang['Subject'] ?? 'Title') ?></th>
                    <th><?= $escaper->escapeHtml($lang['Owner'] ?? 'Owner') ?></th>
                    <th><?= $escaper->escapeHtml($lang['ApprovalStatus'] ?? 'Approval') ?></th>
                    <th><?= $escaper->escapeHtml($lang['LifecycleStage'] ?? 'Lifecycle') ?></th>
                    <th><?= $escaper->escapeHtml($lang['ApprovalDueDate'] ?? 'Due date') ?></th>
                    <th><?= $escaper->escapeHtml($lang['ApprovalSla'] ?? 'SLA') ?></th>
                    <th><?= $escaper->escapeHtml($lang['EscalationLevel'] ?? 'Escalation') ?></th>
                    <th><?= $escaper->escapeHtml($lang['Approver'] ?? 'Approver') ?></th>
                    <th><?= $escaper->escapeHtml($lang['InherentRisk'] ?? 'Inherent Risk') ?></th>
                    <th><?= $escaper->escapeHtml($lang['CurrentRisk'] ?? 'Current Risk') ?></th>
                    <th><?= $escaper->escapeHtml($lang['TargetRisk'] ?? 'Target Risk') ?></th>
                    <th><?= $escaper->escapeHtml($lang['Level'] ?? 'Level') ?></th>
                    <th><?= $escaper->escapeHtml($lang['Actions'] ?? 'Actions') ?></th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($table_risks as $risk_row):
                $display_risk_id = (int)($risk_row['display_risk_id'] ?? risk_approval_dashboard_display_risk_id($risk_row));
                $risk_identifier = (string)($risk_row['risk_identifier'] ?? risk_approval_dashboard_risk_identifier($risk_row));
                $owner_name = (string)($risk_row['owner_name'] ?? '');
                if ($owner_name !== '' && function_exists('try_decrypt')) {
                    $owner_name = try_decrypt($owner_name);
                }
                $lifecycle = (string)($risk_row['lifecycle_stage'] ?? '');
                $approver_label = (string)($risk_row['pending_approver_label'] ?? '—');
                $approval_status = risk_approval_normalize_status($risk_row['approval_status'] ?? RISK_APPROVAL_STATUS_PENDING);
                $due_date = (string)($risk_row['due_date'] ?? '');
                $escalation_level = (int)($risk_row['escalation_level'] ?? 0);
                $can_approve_row = !empty($risk_row['user_can_approve']);
            ?>
                <tr class="table-warning">
                    <td class="text-center">
                        <?php if ($can_approve_row): ?>
                        <input type="checkbox" class="form-check-input approval-risk-select"
                            name="ids[]"
                            value="<?= $escaper->escapeHtml((string)$display_risk_id) ?>"
                            form="pending_approvals_bulk_form">
                        <?php else: ?>
                        <span class="text-muted">—</span>
                        <?php endif; ?>
                    </td>
                    <td>
                        <a href="<?= $escaper->escapeHtml(get_risk_url_relative($display_risk_id)) ?>"><?= $escaper->escapeHtml($risk_identifier) ?></a>
                    </td>
                    <td class="approval-dashboard-subject-col"><?= $escaper->escapeHtml((string)($risk_row['subject'] ?? '')) ?></td>
                    <td><?= $escaper->escapeHtml($owner_name !== '' ? $owner_name : '—') ?></td>
                    <td><?php render_approval_badge($risk_row); ?></td>
                    <td><?= $escaper->escapeHtml($lifecycle !== '' ? lifecycle_stage_label($lifecycle) : '—') ?></td>
                    <td><?= $due_date !== '' ? $escaper->escapeHtml($due_date) : '—' ?></td>
                    <td><?php render_approval_sla_badge($risk_row['sla_status'] ?? null, $due_date !== '' ? $due_date : null); ?></td>
                    <td><?= $escaper->escapeHtml($escalation_level > 0 ? (string)$escalation_level : '—') ?></td>
                    <td><?= $escaper->escapeHtml($approver_label !== '' ? $approver_label : '—') ?></td>
                    <td><?php render_approval_dashboard_risk_score_badge($risk_row, 'inherent'); ?></td>
                    <td><?php render_approval_dashboard_risk_score_badge($risk_row, 'current'); ?></td>
                    <td><?php render_approval_dashboard_risk_score_badge($risk_row, 'residual'); ?></td>
                    <td><?= $escaper->escapeHtml('L' . (int)($risk_row['approval_level'] ?? 0)) ?></td>
                    <td><?php render_approval_dashboard_table_actions($risk_row, $user_id, $display_risk_id, 'approval_action.php'); ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
</div>

<?php
render_approval_dashboard_reject_modal('approval_action.php');
?>
<script>
function updateApprovalBulkControls() {
    var $eligible = $('.approval-risk-select');
    var $checked = $eligible.filter(':checked');
    var count = $checked.length;

    $('#approval_bulk_selected_count').text(
        count + ' <?= $escaper->escapeJs($lang['Selected'] ?? 'selected') ?>'
    );
    $('#approval_bulk_approve_btn').prop('disabled', count === 0);

    var total = $eligible.length;
    var $selectAll = $('#approval_select_all');
    if (total === 0) {
        $selectAll.prop({ checked: false, indeterminate: false, disabled: true });
        return;
    }
    $selectAll.prop('disabled', false);
    $selectAll.prop('checked', count > 0 && count === total);
    $selectAll.prop('indeterminate', count > 0 && count < total);
}

function initPendingApprovalsTable() {
    var $table = $('#pending_approvals_table');
    if (!$table.length || !$.fn.DataTable || $.fn.DataTable.isDataTable($table)) {
        updateApprovalBulkControls();
        return;
    }
    $table.DataTable({
        serverSide: false,
        processing: false,
        scrollX: true,
        autoWidth: false,
        order: [],
        pageLength: 25,
        columnDefs: [
            { orderable: false, targets: [0, 14] },
            { className: 'approval-dashboard-subject-col', targets: 2 }
        ],
        drawCallback: function () {
            updateApprovalBulkControls();
        }
    });
    updateApprovalBulkControls();
}

$(function () {
    $(document).on('change', '.approval-risk-select', updateApprovalBulkControls);
    $('#approval_select_all').on('change', function () {
        var checked = $(this).is(':checked');
        $('.approval-risk-select:visible').prop('checked', checked);
        updateApprovalBulkControls();
    });
    $('#pending_approvals_bulk_form').on('submit', function (e) {
        var $matching = $('.approval-risk-select:checked');
        if ($matching.length === 0) {
            e.preventDefault();
            return false;
        }
        var msg = '<?= $escaper->escapeJs($lang['ApprovalBulkApproveConfirm'] ?? 'Approve %d selected risk(s) at their current levels?') ?>'
            .replace('%d', String($matching.length));
        if (!window.confirm(msg)) {
            e.preventDefault();
            return false;
        }
    });

    if ($.fn.DataTable) {
        initPendingApprovalsTable();
    } else {
        $('#script_datatables').on('load', initPendingApprovalsTable);
    }
});
</script>
<?php
render_footer();
