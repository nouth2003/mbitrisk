<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

// Render the header and sidebar
require_once(realpath(__DIR__ . '/../includes/renderutils.php'));
render_header_and_sidebar(
    required_scripts_or_css: ['multiselect'],
    permissions: ['check_governance' => true],
    active_sidebar_menu: 'ReviewCycleManagement',
    active_sidebar_submenu: 'ReviewCycles'
);

require_once(realpath(__DIR__ . '/../includes/review_cycles_display.php'));

global $lang, $escaper;

$cycle_id = (int)get_param("GET", "id", 0);
$cycle = review_cycle_enforce_view_access($cycle_id);

$is_admin = rbac_can((int) ($_SESSION['uid'] ?? 0), 'system_admin');
$is_draft = ($cycle['status'] === 'Draft');

// Handle POST actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['update_cycle']) && $is_draft) {
        handle_update_cycle_post($cycle_id);
    } elseif (isset($_POST['add_selected_risks']) && $is_draft) {
        handle_add_selected_risks_post($cycle_id);
    } elseif (isset($_POST['remove_risk']) && $is_draft) {
        handle_remove_risk_post($cycle_id);
    } elseif (isset($_POST['transition_status'])) {
        handle_transition_status_post($cycle_id, $is_admin);
    }
}

// Reload cycle after any changes
$cycle = get_review_cycle($cycle_id);
$is_draft    = ($cycle['status'] === 'Draft');
$is_approved = ($cycle['status'] === 'Approved');

$risks           = get_cycle_risks($cycle_id);
$risk_count      = count($risks);
$available_risks = $is_draft ? get_available_risks_for_cycle($cycle_id) : [];
$snapshots       = $is_approved ? get_cycle_snapshots($cycle_id) : [];
$logs            = get_review_cycle_logs($cycle_id);
$cycle_title     = $escaper->escapeHtml($cycle['cycle_name'] ?: 'Cycle #' . $cycle['id']);
$risks_missing_team = $is_draft ? get_cycle_risks_missing_team($cycle_id) : [];

$display_risks = $is_approved && !empty($snapshots) ? $snapshots : $risks;
$display_count = count($display_risks);
?>

<div class="row">
    <div class="col-12 mt-2">

        <nav aria-label="breadcrumb">
            <ol class="breadcrumb">
                <li class="breadcrumb-item"><a href="review_cycles.php">Review Cycles</a></li>
                <li class="breadcrumb-item active"><?= $cycle_title ?></li>
            </ol>
        </nav>

        <div class="card mb-3">
            <div class="card-header d-flex justify-content-between align-items-center">
                <h4>
                    <i class="fas fa-clipboard-check"></i>
                    <?= $cycle_title ?>
                    <?= render_cycle_status_badge($cycle['status'], 'lg') ?>
                </h4>
                <?= render_cycle_action_buttons($cycle, $is_admin) ?>
            </div>
            <div class="card-body">
                <?= render_cycle_info($cycle, $is_draft) ?>
            </div>
        </div>

        <?= render_review_cycle_subnav($cycle_id, $cycle, 'detail') ?>

        <div class="card mb-3">
            <div class="card-header d-flex justify-content-between align-items-center">
                <h5><i class="fas fa-exclamation-triangle"></i> Risks in Cycle (<?= $risk_count ?>)</h5>
                <?php if ($is_draft): ?>
                    <button class="btn btn-sm btn-success" data-bs-toggle="modal" data-bs-target="#addRisksModal">
                        <i class="fas fa-plus"></i> Add Risks (<?= count($available_risks) ?> available)
                    </button>
                <?php endif; ?>
            </div>
            <div class="card-body p-0">
                <?php if ($is_draft && !empty($risks_missing_team)): ?>
                    <div class="alert alert-warning m-3 mb-0">
                        <i class="fas fa-exclamation-triangle"></i>
                        <strong>Cannot submit until these risks have a Team assigned:</strong>
                        <ul class="mb-0 mt-2">
                            <?php foreach ($risks_missing_team as $mr): ?>
                                <?php
                                    $label = !empty($mr['risk_code']) ? $mr['risk_code'] : ('Risk #' . (int)$mr['display_risk_id']);
                                    $view_id = (int)$mr['display_risk_id'];
                                ?>
                                <li>
                                    <a href="../management/view.php?id=<?= $view_id ?>" target="_blank"><?= $escaper->escapeHtml($label) ?></a>
                                    — open the risk, set <strong>Team</strong>, save, then try Submit again.
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                <?php endif; ?>
                <?php if ($is_approved): ?>
                    <div class="alert alert-info m-3 mb-0">
                        <i class="fas fa-camera"></i> <strong>This cycle is approved.</strong>
                        Scoring data shown below is the immutable snapshot captured at approval time
                        (<?= $escaper->escapeHtml($cycle['approved_at'] ?? '') ?>).
                        Live risk data may have changed since then.
                    </div>
                <?php endif; ?>
                <?= render_cycle_risks_table($display_risks, $is_draft) ?>
            </div>
        </div>

        <?= render_audit_log_table($logs) ?>

    </div>
</div>

<?php if ($is_draft): ?>
    <?= render_add_risks_modal($available_risks) ?>
<?php endif; ?>
<?= render_approve_modal($risk_count) ?>
<?= render_reject_modal() ?>

<?= render_detail_page_scripts() ?>

<?php
    render_footer();
?>
