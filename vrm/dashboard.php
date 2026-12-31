<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

require_once(realpath(__DIR__ . '/../includes/renderutils.php'));
require_once(realpath(__DIR__ . '/includes/vrm_ui_access.php'));
require_once(realpath(__DIR__ . '/includes/vrm_dashboard.php'));
require_once(realpath(__DIR__ . '/includes/vrm_lang.php'));

vrm_page_require_module_access('../index.php');

$user_id = (int) ($_SESSION['uid'] ?? 0);
$db = @mysqli_connect(DB_HOSTNAME, DB_USERNAME, DB_PASSWORD, DB_DATABASE, (int) DB_PORT);
if ($db === false) {
    set_alert(true, 'bad', 'Database connection failed.');
    header('Location: vendors.php');
    exit;
}

$dash = vrm_dashboard_build($db, $user_id);
mysqli_close($db);

$status = $dash['status'];
$workload = $dash['reviewer_workload'];
$sla = $dash['sla'];
$cycle = $dash['cycle_time'];
$scoped = !empty($dash['scoped']);

if (!function_exists('vrm_dash_fmt_duration')) {
    /**
     * @param float|int|null $seconds
     */
    function vrm_dash_fmt_duration($seconds): string
    {
        if ($seconds === null || !is_numeric($seconds)) {
            return '—';
        }

        return vrm_sla_format_duration((int) round((float) $seconds));
    }
}

render_header_and_sidebar(
    ['CUSTOM:common.js'],
    [],
    '',
    'VendorRiskManagement',
    'VRMDashboard'
);
?>
<div class="row">
    <div class="col-12">
        <div class="mt-2 mb-3 d-flex justify-content-between align-items-start flex-wrap gap-2">
            <div>
                <h3 class="mb-1"><?= vrm_lang_esc('VrmDashboardTitle', 'VRM Dashboard') ?></h3>
                <p class="text-muted mb-0">
                    <?= vrm_lang_esc('VrmDashboardSubtitle', 'Assessment status, reviewer workload, SLA, and cycle time') ?>
                    <?php if ($scoped): ?>
                        <span class="badge bg-info ms-1"><?= vrm_lang_esc('VrmDashboardScoped', 'Scoped to your access') ?></span>
                    <?php else: ?>
                        <span class="badge bg-secondary ms-1"><?= vrm_lang_esc('VrmDashboardGlobal', 'Organization-wide') ?></span>
                    <?php endif; ?>
                </p>
            </div>
            <a href="vendors.php" class="btn btn-outline-secondary btn-sm"><?= vrm_lang_esc('VrmBackToVendors', 'Vendors & Assessments') ?></a>
        </div>

        <div class="card mb-3">
            <div class="card-header bg-light">
                <h5 class="mb-0"><?= vrm_lang_esc('VrmDashboardStatus', 'Assessment Status') ?></h5>
            </div>
            <div class="card-body">
                <div class="row g-3 text-center">
                    <?php
                    $statusCards = [
                        ['key' => 'draft', 'label' => 'Draft', 'class' => 'secondary'],
                        ['key' => 'assigned', 'label' => 'Assigned', 'class' => 'primary'],
                        ['key' => 'review', 'label' => 'Review', 'class' => 'info'],
                        ['key' => 'approval', 'label' => 'Approval', 'class' => 'warning'],
                        ['key' => 'approved', 'label' => 'Approved', 'class' => 'success'],
                        ['key' => 'signed', 'label' => 'Signed', 'class' => 'dark'],
                    ];
                    foreach ($statusCards as $card):
                        $n = (int) ($status[$card['key']] ?? 0);
                        ?>
                        <div class="col-6 col-md-2">
                            <div class="border rounded p-3 h-100">
                                <div class="display-6 fw-semibold text-<?= htmlspecialchars($card['class'], ENT_QUOTES, 'UTF-8') ?>"><?= $n ?></div>
                                <div class="text-muted small"><?= htmlspecialchars($card['label'], ENT_QUOTES, 'UTF-8') ?></div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
                <div class="text-muted small mt-3">
                    <?= vrm_lang_esc('VrmDashboardTotal', 'Total in scope') ?>: <?= (int) ($status['total'] ?? 0) ?>
                </div>
            </div>
        </div>

        <div class="row g-3 mb-3">
            <div class="col-lg-6">
                <div class="card h-100">
                    <div class="card-header bg-light">
                        <h5 class="mb-0"><?= vrm_lang_esc('VrmDashboardReviewerWorkload', 'Reviewer Workload') ?></h5>
                    </div>
                    <div class="card-body p-0">
                        <?php if ($workload === []): ?>
                            <div class="p-3 text-muted mb-0"><?= vrm_lang_esc('VrmDashboardNoPendingReviews', 'No pending reviewer assignments in your scope.') ?></div>
                        <?php else: ?>
                            <div class="table-responsive">
                                <table class="table table-sm table-striped mb-0">
                                    <thead>
                                        <tr>
                                            <th><?= vrm_lang_esc('VrmReviewer', 'Reviewer') ?></th>
                                            <th class="text-end"><?= vrm_lang_esc('VrmPending', 'Pending') ?></th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($workload as $row): ?>
                                            <tr>
                                                <td><?= htmlspecialchars((string) ($row['name'] ?? ''), ENT_QUOTES, 'UTF-8') ?></td>
                                                <td class="text-end fw-semibold"><?= (int) ($row['pending'] ?? 0) ?></td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
            <div class="col-lg-6">
                <div class="card h-100">
                    <div class="card-header bg-light d-flex justify-content-between align-items-center">
                        <h5 class="mb-0"><?= vrm_lang_esc('VrmDashboardSla', 'SLA — Overdue Reviews') ?></h5>
                        <span class="badge <?= ((int) ($sla['overdue_count'] ?? 0) > 0) ? 'bg-danger' : 'bg-success' ?>">
                            <?= (int) ($sla['overdue_count'] ?? 0) ?>
                        </span>
                    </div>
                    <div class="card-body">
                        <div class="row g-2 mb-3 small">
                            <div class="col-6">
                                <div class="text-muted"><?= vrm_lang_esc('VrmSlaReviewDuration', 'Avg review time') ?></div>
                                <div class="fw-semibold"><?= htmlspecialchars(vrm_dash_fmt_duration($sla['average_review_time_seconds'] ?? null), ENT_QUOTES, 'UTF-8') ?></div>
                            </div>
                            <div class="col-6">
                                <div class="text-muted"><?= vrm_lang_esc('VrmSlaApprovalDuration', 'Avg approval time') ?></div>
                                <div class="fw-semibold"><?= htmlspecialchars(vrm_dash_fmt_duration($sla['average_approval_time_seconds'] ?? null), ENT_QUOTES, 'UTF-8') ?></div>
                            </div>
                        </div>
                        <?php if (empty($sla['overdue_items'])): ?>
                            <div class="text-muted mb-0"><?= vrm_lang_esc('VrmDashboardNoOverdue', 'No overdue assessments in your scope.') ?></div>
                        <?php else: ?>
                            <div class="table-responsive">
                                <table class="table table-sm mb-0">
                                    <thead>
                                        <tr>
                                            <th>ID</th>
                                            <th><?= vrm_lang_esc('VrmFilterVendor', 'Vendor') ?></th>
                                            <th><?= vrm_lang_esc('VrmFilterStatus', 'Status') ?></th>
                                            <th><?= vrm_lang_esc('VrmSlaReviewDue', 'Review due') ?></th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($sla['overdue_items'] as $item): ?>
                                            <tr>
                                                <td>
                                                    <a href="risk_assessment.php?id=<?= (int) ($item['id'] ?? 0) ?>">
                                                        #<?= (int) ($item['id'] ?? 0) ?>
                                                    </a>
                                                </td>
                                                <td><?= htmlspecialchars((string) ($item['vendor_name'] ?? '—'), ENT_QUOTES, 'UTF-8') ?></td>
                                                <td><?= htmlspecialchars((string) ($item['status'] ?? ''), ENT_QUOTES, 'UTF-8') ?></td>
                                                <td class="text-nowrap"><?= htmlspecialchars((string) ($item['review_due_date'] ?? $item['approval_due_date'] ?? $item['assignment_due_date'] ?? '—'), ENT_QUOTES, 'UTF-8') ?></td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>

        <div class="card mb-4">
            <div class="card-header bg-light">
                <h5 class="mb-0"><?= vrm_lang_esc('VrmDashboardCycleTime', 'Cycle Time') ?></h5>
            </div>
            <div class="card-body">
                <div class="d-flex flex-wrap align-items-center gap-2 mb-3 small text-muted">
                    <span class="badge bg-light text-dark border">Created</span>
                    <span>→</span>
                    <span class="badge bg-light text-dark border">Assigned</span>
                    <span>→</span>
                    <span class="badge bg-light text-dark border">Reviewed</span>
                    <span>→</span>
                    <span class="badge bg-light text-dark border">Approved</span>
                    <span>→</span>
                    <span class="badge bg-light text-dark border">Signed</span>
                </div>
                <div class="row g-3 text-center">
                    <?php
                    $cycleCards = [
                        ['key' => 'created_to_assigned', 'label' => 'Created → Assigned'],
                        ['key' => 'assigned_to_reviewed', 'label' => 'Assigned → Reviewed'],
                        ['key' => 'reviewed_to_approved', 'label' => 'Reviewed → Approved'],
                        ['key' => 'approved_to_signed', 'label' => 'Approved → Signed'],
                        ['key' => 'created_to_signed', 'label' => 'Created → Signed'],
                    ];
                    foreach ($cycleCards as $card):
                        ?>
                        <div class="col-6 col-md">
                            <div class="border rounded p-3 h-100">
                                <div class="fw-semibold fs-5"><?= htmlspecialchars(vrm_dash_fmt_duration($cycle[$card['key']] ?? null), ENT_QUOTES, 'UTF-8') ?></div>
                                <div class="text-muted small"><?= htmlspecialchars($card['label'], ENT_QUOTES, 'UTF-8') ?></div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>
    </div>
</div>
<?php
render_footer();
