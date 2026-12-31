<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * Project Management MVP — measure detail.
 * Edit measure, override/restore primary team inheritance, manage supporting teams.
 */

require_once __DIR__ . '/includes/bootstrap.php';

$mvp_uid = Mvp\initSession();
Mvp\requireLoggedIn($mvp_uid);
Mvp\requirePermission($mvp_uid, 'project.view');

$projectId = (int) ($_GET['project_id'] ?? 0);
$riskId = (int) ($_GET['risk_id'] ?? 0);
$controlId = (int) ($_GET['control_id'] ?? 0);
$measureId = (int) ($_GET['measure_id'] ?? 0);
Mvp\requireProject($mvp_uid, $projectId);
Mvp\requireRisk($mvp_uid, $projectId, $riskId);

$back = 'measures.php?project_id=' . $projectId . '&risk_id=' . $riskId . '&control_id=' . $controlId . '&measure_id=' . $measureId;
$controlBack = 'controls.php?project_id=' . $projectId . '&risk_id=' . $riskId . '&control_id=' . $controlId;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string) ($_POST['mvp_action'] ?? '');
    Mvp\requirePermission($mvp_uid, 'project.update');
    if (!validate_csrf_token($_POST['csrf_token'] ?? '')) {
        set_alert(true, 'bad', 'Invalid CSRF token.');
        Mvp\redirect($back);
    }

    $teamId = (int) ($_POST['team_id'] ?? 0);
    $ok = false;
    $err = 'Operation failed.';
    $redirectTo = $back;

    switch ($action) {
        case 'update_measure':
            $r = Mvp\ProjectMeasureService::update($mvp_uid, $projectId, $riskId, $controlId, $measureId, [
                'measure_name' => (string) ($_POST['measure_name'] ?? ''),
                'measure_description' => (string) ($_POST['measure_description'] ?? ''),
                'status' => (string) ($_POST['status'] ?? 'draft'),
            ]);
            $ok = $r['ok']; $err = $r['error'] ?? $err;
            break;
        case 'delete_measure':
            $r = Mvp\ProjectMeasureService::delete($mvp_uid, $projectId, $riskId, $controlId, $measureId);
            $ok = $r['ok']; $err = $r['error'] ?? $err;
            if ($ok) {
                $redirectTo = $controlBack;
            }
            break;
        case 'override_primary':
            $r = Mvp\ProjectMeasureService::overridePrimary($mvp_uid, $projectId, $riskId, $controlId, $measureId, $teamId);
            $ok = $r['ok']; $err = $r['error'] ?? $err;
            break;
        case 'restore_inheritance':
            $r = Mvp\ProjectMeasureService::restoreInheritance($mvp_uid, $projectId, $riskId, $controlId, $measureId);
            $ok = $r['ok']; $err = $r['error'] ?? $err;
            break;
        case 'add_supporting_team':
            $r = Mvp\ProjectMeasureService::addSupportingTeam($mvp_uid, $projectId, $riskId, $controlId, $measureId, $teamId);
            $ok = $r['ok']; $err = $r['error'] ?? $err;
            break;
        case 'remove_supporting_team':
            $r = Mvp\ProjectMeasureService::removeSupportingTeam($mvp_uid, $projectId, $riskId, $controlId, $measureId, $teamId);
            $ok = $r['ok']; $err = $r['error'] ?? $err;
            break;
        default:
            set_alert(true, 'bad', 'Unknown action.');
            Mvp\redirect($back);
    }

    if ($ok) {
        set_alert(false, 'good', 'Saved.');
    } else {
        set_alert(true, 'bad', $err);
    }
    Mvp\redirect($redirectTo);
}

$measureRes = Mvp\ProjectMeasureService::resolve($mvp_uid, $projectId, $riskId, $controlId, $measureId);
if (!$measureRes['ok']) {
    set_alert(true, 'bad', $measureRes['error'] ?? 'Measure not found.');
    Mvp\redirect($controlBack);
}
$measure = $measureRes['measure'];
$teams = Mvp\ProjectMeasureService::teams($measureId);
$controlTeams = Mvp\ProjectControlService::teams($controlId);
$allTeams = Mvp\teams();
$auditRows = Mvp\ProjectControlAuditService::listForObject('measure', $measureId, 20);
$canUpdate = Mvp\ProjectAccessService::canUpdate($mvp_uid);

$isOverridden = $measure['primary_team_mode'] === 'OVERRIDDEN';
$parentPrimaryName = $controlTeams['primary']['team_name'] ?? '—';

Mvp\renderPageStart(['selectize', 'datatables'], []);
use function Mvp\esc;
?>

<div class="container-fluid">
    <nav aria-label="breadcrumb">
        <ol class="breadcrumb">
            <li class="breadcrumb-item"><a href="index.php">MVP</a></li>
            <li class="breadcrumb-item"><a href="detail.php?id=<?= esc($projectId) ?>">Project <?= esc($projectId) ?></a></li>
            <li class="breadcrumb-item"><a href="risks.php?project_id=<?= esc($projectId) ?>&risk_id=<?= esc($riskId) ?>">Risk <?= esc($riskId) ?></a></li>
            <li class="breadcrumb-item"><a href="<?= esc($controlBack) ?>">Control</a></li>
            <li class="breadcrumb-item active">Measure</li>
        </ol>
    </nav>

    <h1 class="h3 mb-3"><?= esc($measure['measure_name']) ?></h1>
    <div class="row mb-3 mvp-header-banner">
        <div class="col-md-3"><strong>Status:</strong> <?= esc($measure['status']) ?></div>
        <div class="col-md-4">
            <strong>Primary Team:</strong> <?= esc($teams['primary']['team_name'] ?? '—') ?>
        </div>
        <div class="col-md-2">
            <strong>Mode:</strong>
            <?php if ($isOverridden): ?>
                <span class="badge mvp-badge-overridden">OVERRIDDEN</span>
            <?php else: ?>
                <span class="badge mvp-badge-inherited">INHERITED</span>
            <?php endif; ?>
        </div>
        <div class="col-md-3"><strong>Description:</strong> <?= esc($measure['measure_description'] ?? '—') ?></div>
    </div>

    <?php if ($canUpdate): ?>
    <div class="card mb-3">
        <div class="card-header">Edit Measure</div>
        <div class="card-body">
            <form method="post">
                <input type="hidden" name="csrf_token" value="<?= esc(get_csrf_token()) ?>">
                <input type="hidden" name="mvp_action" value="update_measure">
                <div class="row">
                    <div class="col-md-5 mb-2">
                        <label class="form-label">Name</label>
                        <input type="text" name="measure_name" class="form-control" value="<?= esc($measure['measure_name']) ?>" required>
                    </div>
                    <div class="col-md-3 mb-2">
                        <label class="form-label">Status</label>
                        <select name="status" class="form-select">
                            <?php foreach (['draft','in_progress','implemented','validated','blocked','closed'] as $s): ?>
                                <option value="<?= esc($s) ?>" <?= $measure['status'] === $s ? 'selected' : '' ?>><?= esc($s) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-4 mb-2">
                        <label class="form-label">Description</label>
                        <input type="text" name="measure_description" class="form-control" value="<?= esc($measure['measure_description'] ?? '') ?>">
                    </div>
                </div>
                <button class="btn btn-sm btn-primary" type="submit">Update</button>
                <button class="btn btn-sm btn-outline-danger" type="submit" form="mvp-delete-form">Delete</button>
            </form>
            <form id="mvp-delete-form" method="post" class="d-none" onsubmit="return confirm('Delete this measure?');">
                <input type="hidden" name="csrf_token" value="<?= esc(get_csrf_token()) ?>">
                <input type="hidden" name="mvp_action" value="delete_measure">
            </form>
        </div>
    </div>
    <?php endif; ?>

    <div class="row">
        <div class="col-lg-6">
            <div class="card mb-3">
                <div class="card-header">Primary Team Inheritance</div>
                <div class="card-body">
                    <?php if ($isOverridden): ?>
                        <p class="mb-2">
                            This measure <strong>overrides</strong> the parent control's primary team (<?= esc($parentPrimaryName) ?>).
                        </p>
                        <?php if ($canUpdate): ?>
                        <form method="post" class="d-inline-block mb-3">
                            <input type="hidden" name="csrf_token" value="<?= esc(get_csrf_token()) ?>">
                            <input type="hidden" name="mvp_action" value="restore_inheritance">
                            <button class="btn btn-sm btn-secondary" type="submit">Restore inheritance</button>
                        </form>
                        <?php endif; ?>
                    <?php else: ?>
                        <p class="mb-2">Inheriting parent control primary team: <strong><?= esc($parentPrimaryName) ?></strong>.</p>
                    <?php endif; ?>

                    <?php if ($canUpdate): ?>
                    <form method="post" class="row g-2">
                        <input type="hidden" name="csrf_token" value="<?= esc(get_csrf_token()) ?>">
                        <input type="hidden" name="mvp_action" value="override_primary">
                        <div class="col">
                            <select name="team_id" class="form-select" required>
                                <option value="">Override with team…</option>
                                <?php foreach ($allTeams as $t): ?>
                                    <option value="<?= esc($t['id']) ?>" <?= ($teams['primary'] && (int)$teams['primary']['team_id'] === $t['id']) ? 'selected' : '' ?>>
                                        <?= esc($t['name']) ?><?= $t['center_name'] !== '' ? ' (' . esc($t['center_name']) . ')' : '' ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-auto"><button class="btn btn-sm btn-warning" type="submit">Override</button></div>
                    </form>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <div class="col-lg-6">
            <div class="card mb-3">
                <div class="card-header">Supporting Teams (independent from control)</div>
                <div class="card-body">
                    <?php if (empty($teams['supporting'])): ?>
                        <div class="text-muted mb-2">None.</div>
                    <?php else: ?>
                        <ul class="list-group mb-2">
                        <?php foreach ($teams['supporting'] as $sp): ?>
                            <li class="list-group-item d-flex justify-content-between align-items-center">
                                <span>
                                    <?= esc($sp['team_name']) ?>
                                    <?php if (!empty($sp['center_name'])): ?>
                                        <span class="text-muted small">(<?= esc($sp['center_name']) ?>)</span>
                                    <?php endif; ?>
                                </span>
                                <?php if ($canUpdate): ?>
                                <form method="post" class="mb-0">
                                    <input type="hidden" name="csrf_token" value="<?= esc(get_csrf_token()) ?>">
                                    <input type="hidden" name="mvp_action" value="remove_supporting_team">
                                    <input type="hidden" name="team_id" value="<?= esc($sp['team_id']) ?>">
                                    <button class="btn btn-sm btn-outline-danger" type="submit">Remove</button>
                                </form>
                                <?php endif; ?>
                            </li>
                        <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>

                    <?php if ($canUpdate): ?>
                    <form method="post" class="row g-2">
                        <input type="hidden" name="csrf_token" value="<?= esc(get_csrf_token()) ?>">
                        <input type="hidden" name="mvp_action" value="add_supporting_team">
                        <div class="col">
                            <select name="team_id" class="form-select" required>
                                <option value="">Select supporting team…</option>
                                <?php foreach ($allTeams as $t): ?>
                                    <option value="<?= esc($t['id']) ?>">
                                        <?= esc($t['name']) ?><?= $t['center_name'] !== '' ? ' (' . esc($t['center_name']) . ')' : '' ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-auto"><button class="btn btn-sm btn-outline-primary" type="submit">Add</button></div>
                    </form>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>

    <h2 class="h5 mt-3">Audit Trail</h2>
    <div class="table-responsive">
        <table class="table table-sm table-bordered">
            <thead><tr><th>Time</th><th>Action</th><th>Actor</th><th>Before</th><th>After</th></tr></thead>
            <tbody>
            <?php if (empty($auditRows)): ?>
                <tr><td colspan="5" class="text-muted">No audit events.</td></tr>
            <?php else: ?>
                <?php foreach ($auditRows as $a): ?>
                    <tr>
                        <td><?= esc($a['created_at']) ?></td>
                        <td><code><?= esc($a['action']) ?></code></td>
                        <td><?= esc($a['actor_username'] ?? ('#' . $a['actor_user_id'])) ?></td>
                        <td class="mvp-audit-json"><?= esc($a['before_state'] ?? '—') ?></td>
                        <td class="mvp-audit-json"><?= esc($a['after_state'] ?? '—') ?></td>
                    </tr>
                <?php endforeach; ?>
            <?php endif; ?>
            </tbody>
        </table>
    </div>

    <a class="btn btn-secondary mt-3" href="<?= esc($controlBack) ?>">Back to control</a>
</div>

<?php Mvp\renderPageEnd(); ?>
