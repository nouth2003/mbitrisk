<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * Project Management MVP — landing page.
 * Lists accessible projects with valid-risk / control / measure / primary-team summaries.
 */

require_once __DIR__ . '/includes/bootstrap.php';

$mvp_uid = Mvp\initSession();
Mvp\requireLoggedIn($mvp_uid);
Mvp\requirePermission($mvp_uid, 'project.view');

$projects = project_list($mvp_uid, []);
$projectIds = array_map(static function ($p) {
    return (int) ($p['value'] ?? 0);
}, $projects);
$summary = Mvp\ProjectControlService::projectSummaries($projectIds);

Mvp\renderPageStart(['selectize', 'datatables'], []);
use function Mvp\esc;
?>

<div class="container-fluid">
    <div class="mvp-header-banner d-flex justify-content-between align-items-center mb-3">
        <div>
            <h1 class="h3 mb-1">Project Management MVP</h1>
            <div class="text-muted small">
                Standalone, removable module: Project &rarr; Risk &rarr; Primary Control &rarr; Control Measures &rarr; Primary / Supporting Teams.
            </div>
        </div>
        <span class="badge bg-info text-dark">Isolated MVP Module</span>
    </div>

    <?php if (empty($projects)): ?>
        <div class="alert alert-info">No projects available in your scope.</div>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table table-striped table-hover align-middle">
                <thead>
                    <tr>
                        <th>ID</th>
                        <th>Name</th>
                        <th>Status</th>
                        <th>Lifecycle</th>
                        <th class="text-end">Valid Risks</th>
                        <th class="text-end">Controls</th>
                        <th class="text-end">Measures</th>
                        <th>Primary Team Summary</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($projects as $p):
                    $pid = (int) $p['value'];
                    $riskCount = count(Mvp\ProjectRiskService::list($mvp_uid, $pid));
                    $s = $summary[$pid] ?? ['controls' => 0, 'measures' => 0, 'primary_teams' => []];
                ?>
                    <tr>
                        <td><?= esc($pid) ?></td>
                        <td><?= esc($p['name'] ?? '') ?></td>
                        <td><?= esc((string) ($p['status'] ?? '')) ?></td>
                        <td><span class="badge bg-secondary"><?= esc((string) ($p['lifecycle_stage'] ?? '')) ?></span></td>
                        <td class="text-end"><?= esc($riskCount) ?></td>
                        <td class="text-end"><?= esc($s['controls']) ?></td>
                        <td class="text-end"><?= esc($s['measures']) ?></td>
                        <td>
                            <?php if (empty($s['primary_teams'])): ?>
                                <span class="text-muted">&mdash;</span>
                            <?php else: ?>
                                <?php foreach ($s['primary_teams'] as $pt): ?>
                                    <span class="mvp-team-chip"><?= esc($pt) ?></span>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </td>
                        <td class="text-end"><a class="btn btn-sm btn-primary" href="detail.php?id=<?= esc($pid) ?>">Open</a></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>

<?php Mvp\renderPageEnd(); ?>
