<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * Project Management MVP — control detail.
 * Control info (library read-only / local editable), Primary & Supporting
 * teams, Measures (with inheritance), and control audit events.
 */

require_once __DIR__ . '/includes/bootstrap.php';

$mvp_uid = Mvp\initSession();
Mvp\requireLoggedIn($mvp_uid);
Mvp\requirePermission($mvp_uid, 'project.view');

$projectId = (int) ($_GET['project_id'] ?? 0);
$riskId = (int) ($_GET['risk_id'] ?? 0);
$controlId = (int) ($_GET['control_id'] ?? 0);
Mvp\requireProject($mvp_uid, $projectId);
Mvp\requireRisk($mvp_uid, $projectId, $riskId);

$back = 'controls.php?project_id=' . $projectId . '&risk_id=' . $riskId . '&control_id=' . $controlId;
$riskBack = 'risks.php?project_id=' . $projectId . '&risk_id=' . $riskId;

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
        case 'set_primary_team':
            $r = Mvp\ProjectControlService::setPrimaryTeam($mvp_uid, $projectId, $riskId, $controlId, $teamId);
            $ok = $r['ok']; $err = $r['error'] ?? $err;
            break;
        case 'add_supporting_team':
            $r = Mvp\ProjectControlService::addSupportingTeam($mvp_uid, $projectId, $riskId, $controlId, $teamId);
            $ok = $r['ok']; $err = $r['error'] ?? $err;
            break;
        case 'remove_supporting_team':
            $r = Mvp\ProjectControlService::removeSupportingTeam($mvp_uid, $projectId, $riskId, $controlId, $teamId);
            $ok = $r['ok']; $err = $r['error'] ?? $err;
            break;
        case 'add_measure':
            $r = Mvp\ProjectMeasureService::create($mvp_uid, $projectId, $riskId, $controlId, [
                'measure_name' => (string) ($_POST['measure_name'] ?? ''),
                'measure_description' => (string) ($_POST['measure_description'] ?? ''),
            ]);
            $ok = $r['ok']; $err = $r['error'] ?? $err;
            break;
        case 'update_local_control':
            $r = Mvp\ProjectControlService::updateLocal($mvp_uid, $projectId, $riskId, $controlId, [
                'control_name' => (string) ($_POST['control_name'] ?? ''),
                'framework' => (string) ($_POST['framework'] ?? ''),
                'control_description' => (string) ($_POST['control_description'] ?? ''),
            ]);
            $ok = $r['ok']; $err = $r['error'] ?? $err;
            break;
        case 'delete_control':
            $r = Mvp\ProjectControlService::delete($mvp_uid, $projectId, $riskId, $controlId);
            $ok = $r['ok']; $err = $r['error'] ?? $err;
            if ($ok) {
                $redirectTo = $riskBack;
            }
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

$controlRes = Mvp\ProjectControlService::resolve($mvp_uid, $projectId, $riskId, $controlId);
if (!$controlRes['ok']) {
    set_alert(true, 'bad', $controlRes['error'] ?? 'Control not found.');
    Mvp\redirect($riskBack);
}
$control = $controlRes['control'];
$teams = Mvp\ProjectControlService::teams($controlId);
$measures = Mvp\ProjectMeasureService::list($mvp_uid, $projectId, $riskId, $controlId);
$allTeams = Mvp\teams();
$auditRows = Mvp\ProjectControlAuditService::listForObject('control', $controlId, 20);
$canUpdate = Mvp\ProjectAccessService::canUpdate($mvp_uid);

Mvp\renderPageStart(['selectize', 'datatables'], []);
use function Mvp\esc;
?>

<div class="container-fluid">
    <nav aria-label="breadcrumb">
        <ol class="breadcrumb">
            <li class="breadcrumb-item"><a href="index.php">MVP</a></li>
            <li class="breadcrumb-item"><a href="detail.php?id=<?= esc($projectId) ?>">Project <?= esc($projectId) ?></a></li>
            <li class="breadcrumb-item"><a href="<?= esc($riskBack) ?>">Risk <?= esc($riskId) ?></a></li>
            <li class="breadcrumb-item active">Control <?= esc($control['control_code']) ?></li>
        </ol>
    </nav>

    <div class="d-flex justify-content-between align-items-center mb-3">
        <h1 class="h3 mb-0"><?= esc($control['control_name']) ?></h1>
        <?php if ($canUpdate): ?>
            <form method="post" onsubmit="return confirm('Remove this control assignment and its measures from this project risk?');">
                <input type="hidden" name="csrf_token" value="<?= esc(get_csrf_token()) ?>">
                <input type="hidden" name="mvp_action" value="delete_control">
                <button class="btn btn-sm btn-outline-danger" type="submit">Remove Control</button>
            </form>
        <?php endif; ?>
    </div>

    <div class="row mb-3 mvp-header-banner">
        <div class="col-md-3"><strong>Code:</strong> <code><?= esc($control['control_code']) ?></code></div>
        <div class="col-md-3">
            <strong>Source:</strong>
            <?php if ($control['control_source'] === 'LIBRARY'): ?>
                <span class="badge mvp-badge-source-library">LIBRARY (read-only)</span>
            <?php else: ?>
                <span class="badge mvp-badge-source-local">PROJECT LOCAL</span>
            <?php endif; ?>
        </div>
        <div class="col-md-3"><strong>Framework:</strong> <?= esc($control['framework'] ?? '—') ?></div>
        <div class="col-md-3"><strong>Description:</strong> <?= esc($control['control_description'] ?? '—') ?></div>
    </div>

    <?php if ($canUpdate && $control['control_source'] === 'PROJECT_LOCAL'): ?>
    <div class="card mb-3">
        <div class="card-header">Edit Project-local Control</div>
        <div class="card-body">
            <form method="post">
                <input type="hidden" name="csrf_token" value="<?= esc(get_csrf_token()) ?>">
                <input type="hidden" name="mvp_action" value="update_local_control">
                <div class="row">
                    <div class="col-md-4 mb-2">
                        <label class="form-label">Name</label>
                        <input type="text" name="control_name" class="form-control" value="<?= esc($control['control_name']) ?>" required>
                    </div>
                    <div class="col-md-4 mb-2">
                        <label class="form-label">Framework</label>
                        <input type="text" name="framework" class="form-control" value="<?= esc($control['framework'] ?? '') ?>">
                    </div>
                    <div class="col-md-4 mb-2">
                        <label class="form-label">Description</label>
                        <input type="text" name="control_description" class="form-control" value="<?= esc($control['control_description'] ?? '') ?>">
                    </div>
                </div>
                <button class="btn btn-sm btn-primary" type="submit">Update</button>
            </form>
        </div>
    </div>
    <?php endif; ?>

    <div class="row">
        <div class="col-lg-6">
            <div class="card mb-3">
                <div class="card-header">Control Teams</div>
                <div class="card-body">
                    <p>
                        <strong>Primary Team:</strong>
                        <?= esc($teams['primary']['team_name'] ?? '—') ?>
                        <?php if (!empty($teams['primary']['center_name'])): ?>
                            <span class="text-muted small">(<?= esc($teams['primary']['center_name']) ?>)</span>
                        <?php endif; ?>
                    </p>
                    <?php if ($canUpdate): ?>
                    <form method="post" class="row g-2 mb-3">
                        <input type="hidden" name="csrf_token" value="<?= esc(get_csrf_token()) ?>">
                        <input type="hidden" name="mvp_action" value="set_primary_team">
                        <div class="col">
                            <select name="team_id" class="form-select" required>
                                <option value="">Select primary team…</option>
                                <?php foreach ($allTeams as $t): ?>
                                    <option value="<?= esc($t['id']) ?>" <?= ($teams['primary'] && (int)$teams['primary']['team_id'] === $t['id']) ? 'selected' : '' ?>>
                                        <?= esc($t['name']) ?><?= $t['center_name'] !== '' ? ' (' . esc($t['center_name']) . ')' : '' ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-auto"><button class="btn btn-sm btn-primary" type="submit">Set primary</button></div>
                    </form>
                    <?php endif; ?>

                    <p class="mb-1"><strong>Supporting Teams:</strong> <span class="text-muted small">(Cross-center permitted; independent from measures)</span></p>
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

        <div class="col-lg-6">
            <?php if ($canUpdate): ?>
            <div class="card mb-3">
                <div class="card-header">Add Measure</div>
                <div class="card-body">
                    <form method="post">
                        <input type="hidden" name="csrf_token" value="<?= esc(get_csrf_token()) ?>">
                        <input type="hidden" name="mvp_action" value="add_measure">
                        <div class="mb-2">
                            <label class="form-label">Measure name <span class="text-danger">*</span></label>
                            <input type="text" name="measure_name" class="form-control" required maxlength="255">
                        </div>
                        <div class="mb-2">
                            <label class="form-label">Description</label>
                            <textarea name="measure_description" class="form-control" rows="2"></textarea>
                        </div>
                        <button class="btn btn-success" type="submit">Add measure</button>
                        <div class="form-text">New measures inherit the control's primary team by default (INHERITED).</div>
                    </form>
                </div>
            </div>
            <?php endif; ?>
        </div>
    </div>

    <h2 class="h5 mt-3">Measures</h2>
    <?php if (empty($measures)): ?>
        <div class="alert alert-light border">No measures yet.</div>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table table-striped table-hover align-middle">
                <thead>
                    <tr>
                        <th>Name</th>
                        <th>Primary Team</th>
                        <th>Mode</th>
                        <th class="text-end">Supporting</th>
                        <th>Status</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($measures as $m): ?>
                    <tr>
                        <td><?= esc($m['measure_name']) ?></td>
                        <td><?= esc($m['teams']['primary']['team_name'] ?? '—') ?></td>
                        <td>
                            <?php if ($m['primary_team_mode'] === 'INHERITED'): ?>
                                <span class="badge mvp-badge-inherited">INHERITED</span>
                            <?php else: ?>
                                <span class="badge mvp-badge-overridden">OVERRIDDEN</span>
                            <?php endif; ?>
                        </td>
                        <td class="text-end"><?= esc(count($m['teams']['supporting'])) ?></td>
                        <td><?= esc($m['status']) ?></td>
                        <td class="text-end">
                            <a class="btn btn-sm btn-outline-primary" href="measures.php?project_id=<?= esc($projectId) ?>&risk_id=<?= esc($riskId) ?>&control_id=<?= esc($controlId) ?>&measure_id=<?= esc($m['id']) ?>">Open</a>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>

    <h2 class="h5 mt-4">Control Audit Trail</h2>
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

    <a class="btn btn-secondary mt-3" href="<?= esc($riskBack) ?>">Back to risk</a>
</div>

<?php Mvp\renderPageEnd(); ?>
