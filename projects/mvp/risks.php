<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * Project Management MVP — risk detail.
 * Displays a validly-linked risk and its assigned controls; allows assigning
 * a verified Library control or creating a Project-local control.
 */

require_once __DIR__ . '/includes/bootstrap.php';

$mvp_uid = Mvp\initSession();
Mvp\requireLoggedIn($mvp_uid);
Mvp\requirePermission($mvp_uid, 'project.view');

$projectId = (int) ($_GET['project_id'] ?? 0);
$riskId = (int) ($_GET['risk_id'] ?? 0);
$project = Mvp\requireProject($mvp_uid, $projectId);
$risk = Mvp\requireRisk($mvp_uid, $projectId, $riskId);

$back = 'risks.php?project_id=' . $projectId . '&risk_id=' . $riskId;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string) ($_POST['mvp_action'] ?? '');
    Mvp\requirePermission($mvp_uid, 'project.update');
    if (!validate_csrf_token($_POST['csrf_token'] ?? '')) {
        set_alert(true, 'bad', 'Invalid CSRF token.');
        Mvp\redirect($back);
    }

    if ($action === 'add_library_control') {
        $res = Mvp\ProjectControlService::assignLibrary($mvp_uid, $projectId, $riskId, (string) ($_POST['library_control_id'] ?? ''));
    } elseif ($action === 'create_local_control') {
        $res = Mvp\ProjectControlService::createLocal($mvp_uid, $projectId, $riskId, [
            'control_code' => (string) ($_POST['control_code'] ?? ''),
            'control_name' => (string) ($_POST['control_name'] ?? ''),
            'framework' => (string) ($_POST['framework'] ?? ''),
            'control_description' => (string) ($_POST['control_description'] ?? ''),
        ]);
    } else {
        set_alert(true, 'bad', 'Unknown action.');
        Mvp\redirect($back);
    }

    if ($res['ok']) {
        set_alert(false, 'good', 'Control assigned.');
    } else {
        set_alert(true, 'bad', $res['error'] ?? 'Operation failed.');
    }
    Mvp\redirect($back);
}

$canUpdate = Mvp\ProjectAccessService::canUpdate($mvp_uid);
$controls = Mvp\ProjectControlService::listForRisk($mvp_uid, $projectId, $riskId);
$libraryTerm = trim((string) ($_GET['library_search'] ?? ''));
$libraryResults = Mvp\ProjectControlService::librarySearch($libraryTerm, $libraryTerm === '' ? 50 : 100);

Mvp\renderPageStart(['selectize', 'datatables'], []);
use function Mvp\esc;
?>

<div class="container-fluid">
    <nav aria-label="breadcrumb">
        <ol class="breadcrumb">
            <li class="breadcrumb-item"><a href="index.php">MVP</a></li>
            <li class="breadcrumb-item"><a href="detail.php?id=<?= esc($projectId) ?>">Project <?= esc($projectId) ?></a></li>
            <li class="breadcrumb-item active"><?= esc($risk['risk_code'] ?? ('Risk ' . $riskId)) ?></li>
        </ol>
    </nav>

    <h1 class="h3 mb-3"><?= esc($risk['risk_code'] ?? ('RISK-' . $riskId)) ?> &mdash; <?= esc($risk['subject'] ?? '') ?></h1>
    <div class="row mb-3 mvp-header-banner">
        <div class="col-md-3"><strong>Risk Code:</strong> <code><?= esc($risk['risk_code'] ?? ('RISK-' . $riskId)) ?></code></div>
        <div class="col-md-3"><strong>Owner:</strong> <?= esc($risk['owner_name'] ?? '—') ?></div>
        <div class="col-md-3"><strong>Status:</strong> <?= esc((string) ($risk['status'] ?? '')) ?></div>
        <div class="col-md-3"><strong>Assigned Controls:</strong> <?= esc(count($controls)) ?></div>
    </div>

    <h2 class="h5 mt-4">Assigned Controls</h2>
    <?php if (empty($controls)): ?>
        <div class="alert alert-light border">No controls assigned yet.</div>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table table-striped table-hover align-middle">
                <thead>
                    <tr>
                        <th>Code</th>
                        <th>Name</th>
                        <th>Framework</th>
                        <th>Source</th>
                        <th>Primary Team</th>
                        <th class="text-end">Supporting</th>
                        <th class="text-end">Measures</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($controls as $c): ?>
                    <tr>
                        <td><code><?= esc($c['control_code']) ?></code></td>
                        <td><?= esc($c['control_name']) ?></td>
                        <td><?= esc($c['framework'] ?? '—') ?></td>
                        <td>
                            <?php if ($c['control_source'] === 'LIBRARY'): ?>
                                <span class="badge mvp-badge-source-library">LIBRARY</span>
                            <?php else: ?>
                                <span class="badge mvp-badge-source-local">PROJECT LOCAL</span>
                            <?php endif; ?>
                        </td>
                        <td><?= esc($c['teams']['primary']['team_name'] ?? '—') ?></td>
                        <td class="text-end"><?= esc(count($c['teams']['supporting'])) ?></td>
                        <td class="text-end"><?= esc($c['measure_count'] ?? 0) ?></td>
                        <td class="text-end">
                            <a class="btn btn-sm btn-outline-primary" href="controls.php?project_id=<?= esc($projectId) ?>&risk_id=<?= esc($riskId) ?>&control_id=<?= esc($c['id']) ?>">Open</a>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>

    <?php if ($canUpdate): ?>
    <div class="row mt-4">
        <div class="col-lg-6 mb-3">
            <div class="card">
                <div class="card-header">Assign a Verified Library Control (Read-Only Snapshot)</div>
                <div class="card-body">
                    <form method="get" class="mb-2">
                        <input type="hidden" name="project_id" value="<?= esc($projectId) ?>">
                        <input type="hidden" name="risk_id" value="<?= esc($riskId) ?>">
                        <div class="input-group">
                            <input type="text" name="library_search" data-mvp-library-filter class="form-control" placeholder="Search control code or name" value="<?= esc($libraryTerm) ?>">
                            <button class="btn btn-outline-secondary" type="submit">Search</button>
                        </div>
                    </form>
                    <div class="mvp-library-list">
                    <?php if (empty($libraryResults)): ?>
                        <div class="text-muted">No matching verified library controls.</div>
                    <?php endif; ?>
                    <?php foreach ($libraryResults as $lib): ?>
                        <form method="post" class="d-flex justify-content-between align-items-center border-bottom py-2" data-mvp-library-item data-mvp-library-text="<?= esc($lib['control_id'] . ' ' . $lib['title'] . ' ' . ($lib['framework'] ?? '')) ?>">
                            <input type="hidden" name="csrf_token" value="<?= esc(get_csrf_token()) ?>">
                            <input type="hidden" name="mvp_action" value="add_library_control">
                            <input type="hidden" name="library_control_id" value="<?= esc($lib['control_id']) ?>">
                            <div class="pe-2">
                                <strong><?= esc($lib['control_id']) ?></strong> &mdash; <?= esc($lib['title']) ?>
                                <div class="text-muted small"><?= esc($lib['framework'] ?? '') ?></div>
                                <?php if (!empty($lib['description'])): ?>
                                    <div class="text-muted small"><?= esc(mb_strimwidth((string) $lib['description'], 0, 120, '…', 'UTF-8')) ?></div>
                                <?php endif; ?>
                            </div>
                            <button class="btn btn-sm btn-primary text-nowrap" type="submit">Assign</button>
                        </form>
                    <?php endforeach; ?>
                    </div>
                </div>
            </div>
        </div>

        <div class="col-lg-6 mb-3">
            <div class="card">
                <div class="card-header">Create a Project-Local Control</div>
                <div class="card-body">
                    <form method="post">
                        <input type="hidden" name="csrf_token" value="<?= esc(get_csrf_token()) ?>">
                        <input type="hidden" name="mvp_action" value="create_local_control">
                        <div class="mb-2">
                            <label class="form-label">Control code <span class="text-danger">*</span></label>
                            <input type="text" name="control_code" class="form-control" required maxlength="64" placeholder="e.g. PRJ-CTL-01">
                        </div>
                        <div class="mb-2">
                            <label class="form-label">Control name <span class="text-danger">*</span></label>
                            <input type="text" name="control_name" class="form-control" required maxlength="255">
                        </div>
                        <div class="mb-2">
                            <label class="form-label">Framework</label>
                            <input type="text" name="framework" class="form-control" maxlength="128" placeholder="e.g. ISO/IEC 27001:2022">
                        </div>
                        <div class="mb-2">
                            <label class="form-label">Description</label>
                            <textarea name="control_description" class="form-control" rows="2"></textarea>
                        </div>
                        <button class="btn btn-success" type="submit">Create local control</button>
                    </form>
                </div>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <a class="btn btn-secondary mt-3" href="detail.php?id=<?= esc($projectId) ?>">Back to project</a>
</div>

<?php Mvp\renderPageEnd(); ?>
