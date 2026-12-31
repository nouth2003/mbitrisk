<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * Project Management MVP — project detail.
 * Project overview + valid linked risks + control/measure counts per risk.
 */

require_once __DIR__ . '/includes/bootstrap.php';

$mvp_uid = Mvp\initSession();
Mvp\requireLoggedIn($mvp_uid);
Mvp\requirePermission($mvp_uid, 'project.view');

$projectId = (int) ($_GET['id'] ?? 0);
$project = Mvp\requireProject($mvp_uid, $projectId);
$risks = Mvp\ProjectRiskService::list($mvp_uid, $projectId);

$riskCounts = [];
if ($risks) {
    $db = db_open();
    $in = implode(',', array_map('intval', array_column($risks, 'risk_id')));
    $stmt = $db->prepare(
        "SELECT c.risk_id, COUNT(DISTINCT c.id) AS controls, COUNT(DISTINCT m.id) AS measures
         FROM mvp_project_risk_controls c
         LEFT JOIN mvp_project_control_measures m ON m.project_risk_control_id = c.id
         WHERE c.project_id = :pid AND c.risk_id IN ({$in})
         GROUP BY c.risk_id"
    );
    $stmt->bindValue(':pid', $projectId, PDO::PARAM_INT);
    $stmt->execute();
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
        $riskCounts[(int) $row['risk_id']] = [
            'controls' => (int) $row['controls'],
            'measures' => (int) $row['measures'],
        ];
    }
    db_close($db);
}

$auditEvents = Mvp\ProjectControlAuditService::listForProject($projectId, null, 15);

Mvp\renderPageStart(['selectize', 'datatables'], []);
use function Mvp\esc;
?>

<div class="container-fluid">
    <nav aria-label="breadcrumb">
        <ol class="breadcrumb">
            <li class="breadcrumb-item"><a href="index.php">MVP</a></li>
            <li class="breadcrumb-item active">Project <?= esc($projectId) ?></li>
        </ol>
    </nav>

    <h1 class="h3 mb-3"><?= esc($project['name'] ?? 'Project ' . $projectId) ?></h1>
    <div class="row mb-3 mvp-header-banner">
        <div class="col-md-3"><strong>Project ID:</strong> <?= esc($projectId) ?></div>
        <div class="col-md-3"><strong>Status:</strong> <?= esc((string) ($project['status'] ?? '')) ?></div>
        <div class="col-md-3"><strong>Lifecycle:</strong> <?= esc((string) ($project['lifecycle_stage'] ?? '')) ?></div>
        <div class="col-md-3"><strong>Valid Risks:</strong> <?= esc(count($risks)) ?></div>
    </div>

    <h2 class="h5 mt-4">Valid Linked Risks</h2>
    <?php if (empty($risks)): ?>
        <div class="alert alert-warning">
            No valid linked risks. (Any dangling Project&ndash;Risk rows are intentionally hidden and never auto-repaired.)
        </div>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table table-striped table-hover align-middle">
                <thead>
                    <tr>
                        <th>Risk Code</th>
                        <th>Title</th>
                        <th>Status</th>
                        <th>Owner</th>
                        <th class="text-end">Controls</th>
                        <th class="text-end">Measures</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($risks as $r):
                    $rid = (int) $r['risk_id'];
                    $rc = $riskCounts[$rid] ?? ['controls' => 0, 'measures' => 0];
                ?>
                    <tr>
                        <td><code><?= esc($r['risk_code'] ?? ('RISK-' . $rid)) ?></code></td>
                        <td><?= esc($r['subject'] ?? '') ?></td>
                        <td><?= esc((string) ($r['status'] ?? '')) ?></td>
                        <td><?= esc($r['owner_name'] ?? '') ?></td>
                        <td class="text-end"><?= esc($rc['controls']) ?></td>
                        <td class="text-end"><?= esc($rc['measures']) ?></td>
                        <td class="text-end"><a class="btn btn-sm btn-outline-primary" href="risks.php?project_id=<?= esc($projectId) ?>&risk_id=<?= esc($rid) ?>">Open Risk</a></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>

    <h2 class="h5 mt-4">Recent MVP Audit Activity</h2>
    <div class="table-responsive">
        <table class="table table-sm table-bordered">
            <thead><tr><th>Time</th><th>Object</th><th>Action</th><th>Actor</th></tr></thead>
            <tbody>
            <?php if (empty($auditEvents)): ?>
                <tr><td colspan="4" class="text-muted">No MVP audit events recorded for this project yet.</td></tr>
            <?php else: ?>
                <?php foreach ($auditEvents as $a): ?>
                    <tr>
                        <td><?= esc($a['created_at']) ?></td>
                        <td><?= esc($a['object_type']) ?> #<?= esc($a['object_id']) ?></td>
                        <td><code><?= esc($a['action']) ?></code></td>
                        <td><?= esc($a['actor_username'] ?? ('#' . $a['actor_user_id'])) ?></td>
                    </tr>
                <?php endforeach; ?>
            <?php endif; ?>
            </tbody>
        </table>
    </div>

    <a class="btn btn-secondary mt-2" href="index.php">Back to list</a>
</div>

<?php Mvp\renderPageEnd(); ?>
