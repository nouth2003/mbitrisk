<?php
/* RBAC Governance Dashboard — continuous monitoring, SoD, access review, exceptions */

require_once realpath(__DIR__ . '/require_admin.php');
require_once realpath(__DIR__ . '/../includes/renderutils.php');
require_once realpath(__DIR__ . '/../includes/middleware.php');
require_once realpath(__DIR__ . '/../includes/rbac_continuous_governance.php');
require_once realpath(__DIR__ . '/../includes/rbac_exceptions.php');
require_once realpath(__DIR__ . '/../modules/rbac_review/RbacReviewModule.php');

if (!enforce_rbac_role('GLOBAL_ADMIN')) {
    header('Location: /admin/index.php');
    exit;
}

render_header_and_sidebar(permissions: ['check_admin' => true]);

global $escaper;

$db = db_open();
$snapshot = rbac_governance_dashboard_snapshot($db);
$reviewModule = new RbacReviewModule($db);
$reviewStats = $reviewModule->cycleStats();
$activeExceptions = rbac_exception_list_active($db);
$recentRuns = [];
if (rbac_governance_table_exists($db, 'rbac_audit_runs')) {
    $recentRuns = $db->query(
        'SELECT * FROM rbac_audit_runs ORDER BY run_time DESC LIMIT 10'
    )->fetchAll(PDO::FETCH_ASSOC) ?: [];
}
db_close($db);

$health = $snapshot['health'];
$roleCompliance = $snapshot['role_compliance'] ?? [];
?>
<div class="container-fluid">
    <h1>RBAC Governance</h1>
    <p class="text-muted">Continuous monitoring — Phase 12 (read-only governance layer)</p>

    <div class="row mt-4">
        <div class="col-md-3">
            <div class="card">
                <div class="card-header">RBAC Health</div>
                <div class="card-body">
                    <p>Critical: <strong><?= (int) $health['critical'] ?></strong></p>
                    <p>Warnings: <strong><?= (int) $health['warnings'] ?></strong></p>
                    <p>Status: <strong><?= $escaper->escapeHtml($health['status'] ?? 'UNKNOWN') ?></strong></p>
                </div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="card">
                <div class="card-header">SoD Violations</div>
                <div class="card-body">
                    <p>Open: <strong><?= (int) ($snapshot['sod_violations_open'] ?? 0) ?></strong></p>
                    <p><a href="sod_violations_report.php">View SoD report</a></p>
                </div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="card">
                <div class="card-header">Access Review</div>
                <div class="card-body">
                    <p>Pending: <strong><?= (int) $reviewStats['pending'] ?></strong></p>
                    <p>Completed: <strong><?= (int) $reviewStats['completed_percent'] ?>%</strong></p>
                </div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="card">
                <div class="card-header">Exceptions</div>
                <div class="card-body">
                    <p>Active approved: <strong><?= count($activeExceptions) ?></strong></p>
                </div>
            </div>
        </div>
    </div>

    <div class="row mt-4">
        <div class="col-md-6">
            <div class="card">
                <div class="card-header">Role Compliance</div>
                <div class="card-body">
                    <table class="table table-sm">
                        <thead><tr><th>Role</th><th>Template</th></tr></thead>
                        <tbody>
                        <?php foreach ($roleCompliance as $role => $st): ?>
                            <tr>
                                <td><?= $escaper->escapeHtml($role) ?></td>
                                <td><?= $escaper->escapeHtml($st) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
        <div class="col-md-6">
            <div class="card">
                <div class="card-header">Recent Audit Runs</div>
                <div class="card-body">
                    <?php if ($recentRuns === []): ?>
                        <p class="text-muted">No runs yet. Execute <code>php scripts/rbac_monitor_scheduler.php</code></p>
                    <?php else: ?>
                        <table class="table table-sm">
                            <thead><tr><th>Time</th><th>Status</th><th>Crit</th><th>Warn</th></tr></thead>
                            <tbody>
                            <?php foreach ($recentRuns as $run): ?>
                                <tr>
                                    <td><?= $escaper->escapeHtml((string) $run['run_time']) ?></td>
                                    <td><?= $escaper->escapeHtml((string) $run['status']) ?></td>
                                    <td><?= (int) $run['critical_count'] ?></td>
                                    <td><?= (int) $run['warning_count'] ?></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>

    <div class="row mt-4">
        <div class="col-12">
            <p>
                <a class="btn btn-primary" href="rbac_evidence_export.php">Export JSON Evidence</a>
                <a class="btn btn-secondary" href="access_control_management.php">Role Management</a>
            </p>
        </div>
    </div>
</div>
<?php
render_footer();
