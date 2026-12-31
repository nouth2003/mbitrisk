<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

require_once(realpath(__DIR__ . '/../includes/renderutils.php'));
render_header_and_sidebar(
    permissions: ['check_governance' => true],
    active_sidebar_menu: 'ReviewCycleManagement',
    active_sidebar_submenu: 'ReviewCycles'
);

require_once(realpath(__DIR__ . '/../includes/review_cycles_display.php'));

global $lang, $escaper;

$cycle_id = (int)get_param('GET', 'id', 0);
$cycle = review_cycle_enforce_view_access($cycle_id);

if (!review_cycle_approval_workflow_visible($cycle['status'])) {
    set_alert(true, 'bad', 'This cycle is not in an approval workflow stage yet.');
    header('Location: review_cycle_detail.php?id=' . $cycle_id);
    exit;
}

$is_admin = rbac_can((int) ($_SESSION['uid'] ?? 0), 'system_admin');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['process_approval'])) {
        $approval_id = (int)get_param('POST', 'approval_id', 0);
        $approval_action = get_param('POST', 'approval_action', '');
        $approval_comment = get_param('POST', 'approval_comment', '');
        if ($approval_id && $approval_action) {
            $result = process_approval_action($approval_id, $approval_action, $approval_comment);
            if ($result['success']) {
                set_alert(true, 'good', $result['message']);
            } else {
                set_alert(true, 'bad', $result['message']);
            }
        }
        header('Location: review_cycle_approval.php?id=' . $cycle_id);
        exit;
    }
    if (isset($_POST['process_bulk_level1_approval'])) {
        $approval_ids = isset($_POST['approval_ids']) && is_array($_POST['approval_ids'])
            ? $_POST['approval_ids']
            : [];
        $approval_action = get_param('POST', 'approval_action', '');
        $approval_comment = get_param('POST', 'approval_comment', '');
        if (!empty($approval_ids) && $approval_action) {
            $result = process_bulk_level1_approvals($cycle_id, $approval_ids, $approval_action, $approval_comment);
            if ($result['success']) {
                set_alert(true, 'good', $result['message']);
            } else {
                set_alert(true, 'bad', $result['message']);
            }
        } else {
            set_alert(true, 'bad', 'Select at least one risk to approve or reject.');
        }
        header('Location: review_cycle_approval.php?id=' . $cycle_id);
        exit;
    }
}

$cycle = get_review_cycle($cycle_id);
$cycle_title = $escaper->escapeHtml($cycle['cycle_name'] ?: 'Cycle #' . $cycle['id']);

if ($cycle['status'] === 'Level1 Reviewing') {
    sync_level1_approval_reviewers_for_cycle($cycle_id);
}
$approval_summary = get_cycle_approval_summary($cycle_id);
?>

<div class="row">
    <div class="col-12 mt-2">

        <nav aria-label="breadcrumb">
            <ol class="breadcrumb">
                <li class="breadcrumb-item"><a href="review_cycles.php">Review Cycles</a></li>
                <li class="breadcrumb-item"><a href="review_cycle_detail.php?id=<?= $cycle_id ?>"><?= $cycle_title ?></a></li>
                <li class="breadcrumb-item active">Approval Workflow</li>
            </ol>
        </nav>

        <div class="card mb-3">
            <div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
                <h4 class="mb-0">
                    <i class="fas fa-clipboard-check"></i>
                    <?= $cycle_title ?>
                    <?= render_cycle_status_badge($cycle['status'], 'lg') ?>
                </h4>
                <?= render_cycle_action_buttons($cycle, $is_admin) ?>
            </div>
        </div>

        <?= render_review_cycle_subnav($cycle_id, $cycle, 'approval') ?>

        <?= render_approval_panel($cycle, $approval_summary) ?>

    </div>
</div>

<?= render_detail_page_scripts() ?>

<?php
    render_footer();
?>
