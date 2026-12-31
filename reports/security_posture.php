<?php
    /* This Source Code Form is subject to the terms of the Mozilla Public
    * License, v. 2.0. If a copy of the MPL was not distributed with this
    * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

    /**
     * Project Security Posture (Phase 9 projection) — read-only.
     *
     * Uses the canonical security_report_project_posture() reporting service.
     * Never recomputes Risk/CE and never calls compute_ce_pipeline()/get_risk_scores().
     */

    require_once(realpath(__DIR__ . '/../includes/renderutils.php'));
    render_header_and_sidebar([], []);

    require_once(realpath(__DIR__ . '/../includes/functions.php'));
    require_once(realpath(__DIR__ . '/../includes/rbac_unified.php'));
    require_once(realpath(__DIR__ . '/../includes/project_security.php'));
    require_once(realpath(__DIR__ . '/../includes/security_reporting.php'));
    require_once(realpath(__DIR__ . '/../includes/security_gate.php'));

    $uid = (int) ($_SESSION['uid'] ?? 0);
    $projectId = isset($_GET['project_id']) ? (int) $_GET['project_id'] : 0;

    if ($uid <= 0 || !rbac_can($uid, 'project.view')) {
        set_alert(true, "bad", "You do not have permission to view project security posture.");
        refresh('../projects/management.php');
    }

    $project = project_get($projectId);
    if ($project === null) {
        set_alert(true, "bad", "Project not found (id {$projectId}).");
        refresh('../projects/management.php');
    }
    // Object-scope authorization: an out-of-scope project must never be shown.
    if (!project_in_user_scope($uid, $project)) {
        set_alert(true, "bad", "Project is outside your scope.");
        refresh('../projects/management.php');
    }

    $posture = security_report_project_posture($uid, $projectId);
    if (isset($posture['error'])) {
        set_alert(true, "bad", $posture['error']);
        refresh('../projects/management.php');
    }

    // Canonical gate failed criteria (bounded: one latest evaluation per gate).
    $failedCriteria = [];
    $gate = security_gate_get_by_project($projectId);
    if ($gate !== null) {
        $latest = security_gate_latest_evaluation((int) $gate['id']);
        foreach (($latest['criteria'] ?? []) as $criterion) {
            if (($criterion['status'] ?? '') === 'fail') {
                $failedCriteria[] = (string) ($criterion['label'] ?? $criterion['criterion'] ?? 'unknown');
            }
        }
    }

    $classificationLabels = ['low' => 'LOW', 'medium' => 'MEDIUM', 'high' => 'HIGH', 'critical' => 'CRITICAL'];
    $lifecycleLabels = ['draft' => 'Draft', 'active' => 'Active', 'completed' => 'Completed', 'closed' => 'Closed'];
?>

<div class="row">
    <div class="col-lg-12">
        <div class="card">
            <div class="card-header">
                <div class="d-flex justify-content-between align-items-center">
                    <h4 class="card-title m-b-0">Security Posture — <?= $escaper->escapeHtml((string) ($posture['project']['name'] ?? '')); ?> (<?= (int) $projectId; ?>)</h4>
                    <div>
                        <a href="../projects/detail.php?id=<?= (int) $projectId; ?>" class="btn btn-outline-secondary"><i class="fas fa-arrow-left"></i> Project Detail</a>
                        <a href="../projects/management.php" class="btn btn-secondary"><i class="fas fa-list"></i> Project Management</a>
                        <a href="../reports/security_portfolio.php" class="btn btn-outline-secondary"><i class="fas fa-chart-bar"></i> Portfolio</a>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<div class="row">
    <div class="col-lg-12">
        <div class="card">
            <div class="card-body">
                <span class="mr-3"><strong>Lifecycle:</strong> <?= $escaper->escapeHtml((string) ($lifecycleLabels[$posture['project']['lifecycle_stage'] ?? ''] ?? ($posture['project']['lifecycle_stage'] ?? ''))); ?></span>
                <span class="mr-3"><strong>Classification:</strong> <span class="badge badge-primary"><?= $escaper->escapeHtml((string) ($classificationLabels[$posture['project']['security_classification'] ?? ''] ?? ($posture['project']['security_classification'] ?? ''))); ?></span></span>
                <span class="mr-3"><strong>Security Gate:</strong> <?= $escaper->escapeHtml((string) (($posture['gate']['derived_status'] ?? '') ?: ($posture['gate']['state'] ?? 'no gate'))); ?><?= !empty($posture['gate']['stale']) ? ' <span class="badge badge-warning">stale</span>' : ''; ?></span>
                <span><strong>Monitoring:</strong> <?= $escaper->escapeHtml((string) (($posture['monitoring']['status'] ?? '') ?: 'not monitored')); ?></span>
            </div>
        </div>
    </div>
</div>

<div class="row">
    <div class="col-lg-6">
        <div class="card">
            <div class="card-header"><h6 class="card-title m-b-0">Risk</h6></div>
            <div class="card-body">
                <div>Total Risks: <strong><?= (int) ($posture['risk']['count'] ?? 0); ?></strong></div>
                <div>By Level: <?= $escaper->escapeHtml(json_encode($posture['risk']['by_level'] ?? [])); ?></div>
                <div>Current Risk Total: <strong><?= (float) ($posture['risk']['current_risk_total'] ?? 0); ?></strong></div>
                <div>Target Risk Total: <strong><?= (float) ($posture['risk']['target_risk_total'] ?? 0); ?></strong></div>
                <div class="text-muted small">Current and Target are kept distinct (canonical stored values).</div>
            </div>
        </div>
    </div>
    <div class="col-lg-6">
        <div class="card">
            <div class="card-header"><h6 class="card-title m-b-0">Controls / CE</h6></div>
            <div class="card-body">
                <div>Risks with Current CE: <strong><?= (int) ($posture['ce']['risks_with_current_ce'] ?? 0); ?></strong></div>
                <div>Current CE Rows: <strong><?= (int) ($posture['ce']['current_ce_rows'] ?? 0); ?></strong></div>
                <div>Avg Operating CE: <strong><?= ($posture['ce']['avg_operating_ce'] ?? null) !== null ? (string) round((float) $posture['ce']['avg_operating_ce'], 4) : 'n/a'; ?></strong></div>
                <div>Planned Controls: <strong><?= (int) ($posture['ce']['planned_controls'] ?? 0); ?></strong></div>
                <div class="text-muted small">Stored CE shown; never recomputed here.</div>
            </div>
        </div>
    </div>
</div>

<div class="row">
    <div class="col-lg-6">
        <div class="card">
            <div class="card-header"><h6 class="card-title m-b-0">Compliance</h6></div>
            <div class="card-body">
                <?php $compByStatus = (array) ($posture['compliance']['by_status'] ?? []); ?>
                <?php if ($compByStatus): ?>
                    <?php foreach ($compByStatus as $st => $cnt): ?>
                        <div><?= $escaper->escapeHtml($st); ?>: <strong><?= (int) $cnt; ?></strong><?= $st === 'finalized' ? ' <span class="text-success">(finalized)</span>' : ''; ?></div>
                    <?php endforeach; ?>
                <?php else: ?>
                    <div class="text-muted">No compliance assignments.</div>
                <?php endif; ?>
                <div class="mt-1">Finalized Failures: <strong><?= (int) ($posture['compliance']['finalized_fail'] ?? 0); ?></strong></div>
            </div>
        </div>
    </div>
    <div class="col-lg-6">
        <div class="card">
            <div class="card-header"><h6 class="card-title m-b-0">Findings</h6></div>
            <div class="card-body">
                <div>Critical Open: <strong><?= (int) ($posture['findings']['critical_open'] ?? 0); ?></strong></div>
                <div>High Open: <strong><?= (int) ($posture['findings']['high_open'] ?? 0); ?></strong></div>
                <div>Overdue Remediation: <strong><?= (int) ($posture['findings']['overdue'] ?? 0); ?></strong></div>
            </div>
        </div>
    </div>
</div>

<div class="row">
    <div class="col-lg-6">
        <div class="card">
            <div class="card-header"><h6 class="card-title m-b-0">Reconciliation</h6></div>
            <div class="card-body">
                <?php $recByState = (array) ($posture['reconciliation']['by_state'] ?? []); ?>
                <?php foreach ($recByState as $st => $cnt): ?>
                    <div><?= $escaper->escapeHtml($st); ?>: <strong><?= (int) $cnt; ?></strong></div>
                <?php endforeach; ?>
                <?php if (!$recByState): ?><div class="text-muted">No reconciliations.</div><?php endif; ?>
            </div>
        </div>
    </div>
    <div class="col-lg-6">
        <div class="card">
            <div class="card-header"><h6 class="card-title m-b-0">Security Gate</h6></div>
            <div class="card-body">
                <div>State: <strong><?= $escaper->escapeHtml((string) (($posture['gate']['derived_status'] ?? '') ?: ($posture['gate']['state'] ?? 'no gate'))); ?></strong></div>
                <div>Last Decision: <strong><?= $escaper->escapeHtml((string) ($posture['gate']['decision'] ?? '')); ?></strong></div>
                <div>Latest Evaluation: <strong><?= $escaper->escapeHtml((string) ($posture['gate']['latest_overall'] ?? '')); ?></strong></div>
                <div class="mt-1">Failed Criteria:
                    <?php if ($failedCriteria): ?>
                        <?php foreach ($failedCriteria as $fc): ?><span class="badge badge-danger"><?= $escaper->escapeHtml($fc); ?></span> <?php endforeach; ?>
                    <?php else: ?>
                        <span class="text-muted">none</span>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
</div>

<div class="row">
    <div class="col-lg-12">
        <div class="card">
            <div class="card-header"><h6 class="card-title m-b-0">Security Monitoring & Reassessment</h6></div>
            <div class="card-body">
                <?php if (($posture['monitoring'] ?? null) !== null): ?>
                    <div>Status: <strong><?= $escaper->escapeHtml((string) ($posture['monitoring']['status'] ?? '')); ?></strong></div>
                    <div>Last Reviewed: <?= $escaper->escapeHtml((string) ($posture['monitoring']['last_reviewed_at'] ?? '')); ?></div>
                    <div>Next Review Due: <?= $escaper->escapeHtml((string) ($posture['monitoring']['next_review_due'] ?? '')); ?><?= !empty($posture['monitoring']['review_overdue']) ? ' <span class="badge badge-danger">overdue</span>' : ''; ?></div>
                <?php else: ?>
                    <div class="text-muted">Project is not under post-production monitoring.</div>
                <?php endif; ?>
                <?php $reassByStatus = (array) ($posture['reassessment']['by_status'] ?? []); ?>
                <?php if ($reassByStatus): ?>
                    <div class="mt-2">Reassessments:
                        <?php foreach ($reassByStatus as $st => $cnt): ?>
                            <span class="badge badge-light"><?= $escaper->escapeHtml($st); ?>: <?= (int) $cnt; ?></span>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<?php render_footer(); ?>