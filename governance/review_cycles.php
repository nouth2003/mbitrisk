<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

// Render the header and sidebar
require_once(realpath(__DIR__ . '/../includes/renderutils.php'));
render_header_and_sidebar(
    permissions: ['check_governance' => true],
    active_sidebar_menu: 'ReviewCycleManagement',
    active_sidebar_submenu: 'ReviewCycles'
);

require_once(realpath(__DIR__ . '/../includes/review_cycles_display.php'));

global $lang, $escaper;

// Handle form submissions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['create_cycle'])) {
        handle_create_cycle_post();
    } elseif (isset($_POST['delete_cycle'])) {
        handle_delete_cycle_post();
    }
}

// Get filter params
$filter_year = get_param("GET", "year", "");
$filter_status = get_param("GET", "status", "");
$filters = [];
if ($filter_year) $filters['year'] = (int)$filter_year;
if ($filter_status) $filters['status'] = $filter_status;

$cycles = get_review_cycles($filters);
?>

<div class="row">
    <div class="col-12 mt-2">
        <div class="card">
            <div class="card-header d-flex justify-content-between align-items-center">
                <h4><i class="fas fa-clipboard-check"></i> <?= $escaper->escapeHtml($lang['ReviewCycles'] ?? 'Review Cycles') ?></h4>
                <?php if (rbac_can((int) ($_SESSION['uid'] ?? 0), 'review_cycle_create') || has_permission('review_cycle_create')): ?>
                <button class="btn btn-primary btn-sm" data-bs-toggle="modal" data-bs-target="#createCycleModal">
                    <i class="fas fa-plus"></i> New Review Cycle
                </button>
                <?php endif; ?>
            </div>
            <div class="card-body">
                <?= render_cycles_filter_form($filter_year, $filter_status) ?>
                <?= render_cycles_list_table($cycles) ?>
            </div>
        </div>
    </div>
</div>

<?php if (rbac_can((int) ($_SESSION['uid'] ?? 0), 'review_cycle_create') || has_permission('review_cycle_create')): ?>
<?= render_create_cycle_modal() ?>
<?php endif; ?>

<?php
    render_footer();
?>
