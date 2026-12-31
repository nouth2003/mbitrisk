<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * Portfolio & Security Posture (Phase 9) — read-only reporting page.
 *
 * Renders the portfolio security posture and (optionally) a single project
 * posture. Server-authoritative; the report service applies RBAC + project
 * scope to every query. No data on this page is mutable.
 */

require_once(realpath(__DIR__ . '/../includes/authenticate.php'));
require_once(realpath(__DIR__ . '/../includes/reporting.php'));
require_once(realpath(__DIR__ . '/../includes/security_reporting.php'));

add_security_headers();
add_session_check();

$uid = (int) ($_SESSION['uid'] ?? 0);
if ($uid <= 0 || !rbac_can($uid, 'project.view')) {
    header('Location: ' . (get_setting('homepage') ?: '../index.php'));
    exit;
}

$projectId = isset($_GET['project_id']) ? (int) $_GET['project_id'] : 0;

$portfolio = security_report_portfolio($uid, [
    'center_id'       => isset($_GET['center_id']) ? (int) $_GET['center_id'] : '',
    'team_id'         => isset($_GET['team_id']) ? (int) $_GET['team_id'] : '',
    'lifecycle_stage' => isset($_GET['lifecycle_stage']) ? (string) $_GET['lifecycle_stage'] : '',
    'classification'  => isset($_GET['classification']) ? (string) $_GET['classification'] : '',
]);

$posture = null;
if ($projectId > 0 && security_report_project_authorized($uid, $projectId)) {
    $posture = security_report_project_posture($uid, $projectId);
}

render_header_and_sidebar([], active_sidebar_menu: 'Reporting', active_sidebar_submenu: 'Reporting_RiskManagement', breadcrumb_title_key: 'MyOverview');
?>
<div class="row">
    <div class="col-lg-12">
        <div class="card">
            <div class="card-header">
                <h4 class="card-title m-b-0">Portfolio Security Posture</h4>
            </div>
            <div class="card-body">
                <div class="row">
                    <div class="col-md-3">
                        <div class="card bg-light">
                            <div class="card-body">
                                <h3 class="m-b-0"><?= (int) ($portfolio['data']['total_projects'] ?? 0); ?></h3>
                                <span>Projects</span>
                            </div>
                        </div>
                    </div>
                    <div class="col-md-3">
                        <div class="card bg-light">
                            <div class="card-body">
                                <h3 class="m-b-0"><?= (int) ($portfolio['data']['projects_with_critical_findings'] ?? 0); ?></h3>
                                <span>Projects with Critical Findings</span>
                            </div>
                        </div>
                    </div>
                    <div class="col-md-3">
                        <div class="card bg-light">
                            <div class="card-body">
                                <h3 class="m-b-0"><?= (int) ($portfolio['data']['projects_with_high_risk'] ?? 0); ?></h3>
                                <span>Projects with High Risk</span>
                            </div>
                        </div>
                    </div>
                    <div class="col-md-3">
                        <div class="card bg-light">
                            <div class="card-body">
                                <h3 class="m-b-0"><?= (int) ($portfolio['data']['projects_requiring_reassessment'] ?? 0); ?></h3>
                                <span>Requiring Reassessment</span>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="row mt-3">
                    <div class="col-md-3"><strong>Reviews Overdue:</strong> <?= (int) ($portfolio['data']['reviews_overdue'] ?? 0); ?></div>
                    <div class="col-md-3"><strong>Compliance Failures:</strong> <?= (int) ($portfolio['data']['projects_with_compliance_failures'] ?? 0); ?></div>
                    <div class="col-md-3"><strong>Expired Exceptions:</strong> <?= (int) ($portfolio['data']['projects_with_expired_exceptions'] ?? 0); ?></div>
                </div>
            </div>
        </div>
    </div>
</div>

<div class="row mt-3">
    <div class="col-lg-12">
        <div class="card">
            <div class="card-header"><h4 class="card-title m-b-0">Projects</h4></div>
            <div class="card-body">
                <table class="table table-bordered table-striped">
                    <thead>
                    <tr>
                        <th>ID</th><th>Name</th><th>Lifecycle</th><th>Classification</th>
                        <th>Risks</th><th>High Risk</th><th>Critical Findings</th><th>Compliance Finalized</th><th>Gate</th><th>Monitoring</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php
                    $projects = security_report_projects($uid, [], ['page' => 1, 'page_size' => 100], ['sort' => 'p.value', 'direction' => 'ASC']);
                    foreach (($projects['data'] ?? []) as $row):
                        $name = $row['name'] ?? '';
                        ?>
                        <tr>
                            <td><a href="security_portfolio.php?project_id=<?= (int) $row['value']; ?>"><?= (int) $row['value']; ?></a></td>
                            <td><?= $escaper->escapeHtml($name); ?></td>
                            <td><?= $escaper->escapeHtml((string) ($row['lifecycle_stage'] ?? '')); ?></td>
                            <td><?= $escaper->escapeHtml((string) ($row['security_classification'] ?? '')); ?></td>
                            <td><?= (int) ($row['risk_count'] ?? 0); ?></td>
                            <td><?= (int) ($row['high_risk_count'] ?? 0); ?></td>
                            <td><?= (int) ($row['critical_findings'] ?? 0); ?></td>
                            <td><?= (int) ($row['compliance_finalized'] ?? 0); ?></td>
                            <td><?= $escaper->escapeHtml((string) ($row['gate_state'] ?? '')); ?></td>
                            <td><?= $escaper->escapeHtml((string) ($row['monitoring_status'] ?? '')); ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<?php if ($posture !== null): ?>
<div class="row mt-3">
    <div class="col-lg-12">
        <div class="card">
            <div class="card-header">
                <h4 class="card-title m-b-0">Project Security Posture — <?= $escaper->escapeHtml((string) ($posture['project']['name'] ?? '')); ?></h4>
            </div>
            <div class="card-body">
                <table class="table table-bordered">
                    <tr><td><strong>Lifecycle</strong></td><td><?= $escaper->escapeHtml((string) ($posture['project']['lifecycle_stage'] ?? '')); ?></td></tr>
                    <tr><td><strong>Classification</strong></td><td><?= $escaper->escapeHtml((string) ($posture['project']['security_classification'] ?? '')); ?></td></tr>
                    <tr><td><strong>Profiles</strong></td><td><?= $escaper->escapeHtml(implode(', ', (array) ($posture['profiles'] ?? []))); ?></td></tr>
                    <tr><td><strong>Risk count</strong></td><td><?= (int) ($posture['risk']['count'] ?? 0); ?> (by level: <?= $escaper->escapeHtml(json_encode($posture['risk']['by_level'] ?? [])); ?>)</td></tr>
                    <tr><td><strong>Current / Target risk</strong></td><td><?= (float) ($posture['risk']['current_risk_total'] ?? 0); ?> / <?= (float) ($posture['risk']['target_risk_total'] ?? 0); ?></td></tr>
                    <tr><td><strong>CE</strong></td><td>risks with current CE: <?= (int) ($posture['ce']['risks_with_current_ce'] ?? 0); ?>, avg operating CE: <?= ($posture['ce']['avg_operating_ce'] ?? 'n/a'); ?></td></tr>
                    <tr><td><strong>Compliance</strong></td><td><?= $escaper->escapeHtml(json_encode($posture['compliance']['by_status'] ?? [])); ?> (failed: <?= (int) ($posture['compliance']['finalized_fail'] ?? 0); ?>)</td></tr>
                    <tr><td><strong>Findings</strong></td><td>critical open: <?= (int) ($posture['findings']['critical_open'] ?? 0); ?>, high open: <?= (int) ($posture['findings']['high_open'] ?? 0); ?>, overdue: <?= (int) ($posture['findings']['overdue'] ?? 0); ?></td></tr>
                    <tr><td><strong>Reconciliation</strong></td><td><?= $escaper->escapeHtml(json_encode($posture['reconciliation']['by_state'] ?? [])); ?></td></tr>
                    <tr><td><strong>Security Gate</strong></td><td><?= $escaper->escapeHtml((string) ($posture['gate']['state'] ?? 'no gate')); ?><?= !empty($posture['gate']['stale']) ? ' (stale)' : ''; ?></td></tr>
                    <tr><td><strong>Monitoring</strong></td><td><?= $escaper->escapeHtml((string) ($posture['monitoring']['status'] ?? 'not monitored')); ?><?= !empty($posture['monitoring']['next_review_due']) ? ' — next review ' . $escaper->escapeHtml((string) $posture['monitoring']['next_review_due']) : ''; ?></td></tr>
                </table>
            </div>
        </div>
    </div>
</div>
<?php endif; ?>

<?php
render_footer();