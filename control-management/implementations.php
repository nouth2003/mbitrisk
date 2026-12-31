<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

use Cm\CmAuthorizationException;
use Cm\CmControlFamilyService;
use Cm\CmControlOwnershipService;
use Cm\CmImplementationService;
use Cm\CmScopeService;
use CmUi as UI;

$uid = UI\initSession(false);
UI\requirePagePermission($uid, 'cm.catalog.view');

$db = db_open();
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    UI\requirePostCsrf();
    UI\requirePagePermission($uid, 'cm.implementation.manage');
    $action = (string) ($_POST['action'] ?? '');
    try {
        if ($action === 'create_impl') {
            $scopeType = (string) $_POST['scope_type'];
            $scopeId = (int) $_POST['scope_id'];
            $primaryTeamId = (int) $_POST['primary_team_id'];
            if (!CmScopeService::canCreateImplementationInScope($db, $uid, $scopeType, $scopeId, $primaryTeamId)) {
                throw new CmAuthorizationException('Scope violation: cannot create implementation outside your assigned scope.');
            }
            CmImplementationService::createImplementation($db, [
                'library_control_id' => (int) $_POST['library_control_id'],
                'scope_type' => $scopeType,
                'scope_id' => $scopeId,
                'primary_team_id' => $primaryTeamId,
                'primary_team_confirmed' => !empty($_POST['primary_team_confirmed']),
                'override_reason' => trim((string) ($_POST['override_reason'] ?? '')),
                'supporting_team_ids' => $_POST['supporting_team_ids'] ?? [],
                'framework_control_id' => !empty($_POST['framework_control_id']) ? (int) $_POST['framework_control_id'] : null,
            ], $uid);
            set_alert(true, 'good', 'Control Implementation created with INHERITED Measures.');
        } elseif ($action === 'set_primary_team') {
            $implId = (int) $_POST['implementation_id'];
            if (!CmScopeService::canAccessImplementation($db, $uid, $implId)) {
                throw new CmAuthorizationException('Scope violation: cannot modify implementation outside your assigned scope.');
            }
            $res = CmImplementationService::setPrimaryTeam($db, $implId, (int) $_POST['new_primary_team_id'], $uid, (int) $_POST['row_version']);
            set_alert(true, 'good', 'Primary Team updated. Cascaded to ' . count($res['cascaded_measure_ids']) . ' INHERITED measures; OVERRIDDEN measures preserved.');
        } elseif ($action === 'override_measure_team') {
            $imId = (int) $_POST['impl_measure_id'];
            if (!CmScopeService::canAccessImplMeasure($db, $uid, $imId)) {
                throw new CmAuthorizationException('Scope violation: cannot modify measure outside your assigned scope.');
            }
            CmImplementationService::overrideMeasureTeam($db, $imId, (int) $_POST['override_team_id'], $uid);
            set_alert(true, 'good', 'Measure Team overridden (mode = OVERRIDDEN).');
        } elseif ($action === 'restore_inheritance') {
            $imId = (int) $_POST['impl_measure_id'];
            if (!CmScopeService::canAccessImplMeasure($db, $uid, $imId)) {
                throw new CmAuthorizationException('Scope violation: cannot restore measure outside your assigned scope.');
            }
            CmImplementationService::restoreMeasureInheritance($db, $imId, $uid);
            set_alert(true, 'good', 'Measure restored to INHERITED.');
        }
    } catch (\Throwable $e) {
        set_alert(true, 'bad', $e->getMessage());
    }
    db_close($db);
    UI\redirect('implementations.php');
}

$filterLibCtrlId = (int) ($_GET['library_control_id'] ?? 0);
$implScopeSql = CmScopeService::implementationWhereSql($db, $uid, 'ci');
$implWhere = "({$implScopeSql})" . ($filterLibCtrlId > 0 ? ' AND ci.library_control_id = ' . $filterLibCtrlId : '');
$impls = $db->query(
    "SELECT ci.*, cl.control_id AS control_code, cl.title AS control_title
     FROM cm_control_implementations ci
     INNER JOIN ce_control_library cl ON cl.id = ci.library_control_id
     WHERE {$implWhere}
     ORDER BY ci.id DESC LIMIT 100"
)->fetchAll(PDO::FETCH_ASSOC);

$measuresByImpl = [];
$imRows = $db->query(
    "SELECT im.*, mc.measure_code, mc.measure_name
     FROM cm_implementation_measures im
     INNER JOIN cm_control_implementations ci ON ci.id = im.implementation_id
     INNER JOIN cm_measure_catalog mc ON mc.id = im.measure_id
     WHERE {$implWhere}
     ORDER BY im.implementation_id, im.id"
)->fetchAll(PDO::FETCH_ASSOC);
foreach ($imRows as $r) {
    $measuresByImpl[(int) $r['implementation_id']][] = $r;
}

$implLibIds = array_values(array_unique(array_map(static fn(array $r): int => (int) $r['library_control_id'], $impls)));
$familiesByLibId = CmControlFamilyService::getActiveFamiliesByEnterpriseControlIds($db, $implLibIds);

$teamsByImpl = [];
$implIds = array_values(array_unique(array_map(static fn(array $r): int => (int) $r['id'], $impls)));
if ($implIds !== []) {
    $inImpl = implode(',', $implIds);
    $itRows = $db->query(
        "SELECT it.implementation_id, it.team_id, it.assignment_type, t.name AS team_name
         FROM cm_implementation_teams it
         LEFT JOIN team t ON t.value = it.team_id
         WHERE it.implementation_id IN ({$inImpl})
         ORDER BY CASE WHEN it.assignment_type = 'PRIMARY' THEN 0 ELSE 1 END ASC, it.id ASC"
    )->fetchAll(PDO::FETCH_ASSOC);
    foreach ($itRows as $itr) {
        $teamsByImpl[(int) $itr['implementation_id']][] = $itr;
    }
}

$controls = $db->query('SELECT id, control_id, title FROM ce_control_library WHERE status = "active" ORDER BY control_id')->fetchAll(PDO::FETCH_ASSOC);
$ctrlOwnershipMap = CmControlOwnershipService::getOwnershipStatesBatch(
    $db,
    array_map(static fn(array $c): int => (int) $c['id'], $controls)
);
$teams = $db->query('SELECT value, name FROM team ORDER BY name')->fetchAll(PDO::FETCH_ASSOC);
$cm_csrf_token = UI\csrfToken();
db_close($db);

render_header_and_sidebar([], []);
UI\renderTopNav('implementations', $uid);
?>
<h3>Control Implementations — Scope &amp; Option C Team Inheritance</h3>

<?php if (rbac_can($uid, 'cm.implementation.manage')): ?>
<div class="cm-card">
    <h4>Create Scoped Control Implementation</h4>
    <form method="post" id="cm-create-impl-form" style="display:flex; gap:8px; flex-wrap:wrap; align-items:center;">
        <input type="hidden" name="csrf_token" value="<?= UI\h($cm_csrf_token) ?>">
        <input type="hidden" name="action" value="create_impl">
        <select name="library_control_id" id="cm-impl-control-select" class="form-control" style="max-width:250px;" required>
            <?php foreach ($controls as $c): ?>
                <option value="<?= (int) $c['id'] ?>"><?= UI\h($c['control_id'] . ' — ' . $c['title']) ?></option>
            <?php endforeach; ?>
        </select>
        <select name="scope_type" class="form-control" style="max-width:160px;">
            <option value="ORGANIZATION">ORGANIZATION</option>
            <option value="CENTER">CENTER</option>
            <option value="TEAM">TEAM</option>
            <option value="SYSTEM">SYSTEM</option>
            <option value="APPLICATION">APPLICATION</option>
        </select>
        <input type="number" name="scope_id" value="0" min="0" placeholder="Scope ID" class="form-control" style="max-width:110px;">
        <select name="primary_team_id" id="cm-impl-primary-team-select" class="form-control" style="max-width:220px;" required title="Primary Team">
            <?php foreach ($teams as $t): ?>
                <option value="<?= (int) $t['value'] ?>"><?= UI\h($t['name']) ?></option>
            <?php endforeach; ?>
        </select>
        <select name="supporting_team_ids[]" multiple class="form-control" style="max-width:220px; min-height:38px;" title="Supporting Teams (Ctrl/Cmd+Click)">
            <?php foreach ($teams as $t): ?>
                <option value="<?= (int) $t['value'] ?>">+ <?= UI\h($t['name']) ?></option>
            <?php endforeach; ?>
        </select>
        <input type="number" name="framework_control_id" placeholder="FW Bridge ID (auto CC-01)" class="form-control" style="max-width:190px;">
        <input type="text" name="override_reason" id="cm-impl-override-reason" placeholder="Override reason (required if different from Control Primary)" class="form-control" style="max-width:340px; display:none;">
        <div id="cm-impl-default-notice" class="small text-muted" style="flex-basis:100%;"></div>
        <label class="form-check-label" style="display:flex; align-items:center; gap:6px; flex-basis:100%;">
            <input type="checkbox" name="primary_team_confirmed" id="cm-impl-confirm-cb" value="1" required>
            <span>I explicitly confirm the selected Primary Implementation Team (DEC-02B; persisted independently, no auto-sync on future Control ownership changes).</span>
        </label>
        <button type="submit" class="btn btn-primary">Create Implementation</button>
    </form>
    <script>
    (function () {
        var ownershipMap = <?= json_encode($ctrlOwnershipMap, JSON_UNESCAPED_UNICODE) ?>;
        var ctrlSel = document.getElementById('cm-impl-control-select');
        var teamSel = document.getElementById('cm-impl-primary-team-select');
        var noticeEl = document.getElementById('cm-impl-default-notice');
        var reasonEl = document.getElementById('cm-impl-override-reason');
        var confirmCb = document.getElementById('cm-impl-confirm-cb');
        function syncOverrideUi() {
            var ow = ownershipMap[ctrlSel.value] || null;
            var proposed = ow && ow.primary_team ? String(ow.primary_team.team_id) : null;
            var isOverride = proposed !== null && String(teamSel.value) !== proposed;
            reasonEl.style.display = isOverride ? 'inline-block' : 'none';
            reasonEl.required = isOverride;
        }
        function applyDefaultForControl() {
            var ow = ownershipMap[ctrlSel.value] || null;
            confirmCb.checked = false;
            if (ow && ow.ownership_status === 'OWNERSHIP_ACTIVE' && ow.primary_team) {
                teamSel.value = String(ow.primary_team.team_id);
                noticeEl.innerHTML = '<span class="badge bg-info text-dark">Proposed from Security Control Primary Owner: ' + ow.primary_team.team_name + '</span>';
            } else {
                noticeEl.innerHTML = '<span class="badge bg-warning text-dark">Control Ownership Pending</span> Select and explicitly confirm an authorized Implementation Team.';
            }
            syncOverrideUi();
        }
        if (ctrlSel && teamSel) {
            ctrlSel.addEventListener('change', applyDefaultForControl);
            teamSel.addEventListener('change', syncOverrideUi);
            applyDefaultForControl();
        }
    })();
    </script>
</div>
<?php endif; ?>

<?php foreach ($impls as $impl): ?>
<div class="cm-card">
    <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px;">
        <div>
            <?php $implFams = $familiesByLibId[(int) $impl['library_control_id']] ?? []; ?>
            <div style="margin-bottom:4px;">
                <small class="text-muted">L1 Control Family:</small>
                <?php if (!empty($implFams)): ?>
                    <?php foreach ($implFams as $ifam): ?>
                        <span class="badge bg-primary me-1"><?= UI\h($ifam['family_code'] . ' — ' . $ifam['family_name']) ?></span>
                    <?php endforeach; ?>
                <?php else: ?>
                    <span class="badge bg-light text-muted border">Unassigned</span>
                <?php endif; ?>
            </div>
            <strong>#<?= (int) $impl['id'] ?> — <?= UI\h($impl['control_code'] . ': ' . $impl['control_title']) ?></strong>
            <span class="cm-badge cm-badge-inh"><?= UI\h($impl['scope_type']) ?> #<?= (int) $impl['scope_id'] ?></span>
            <span>Primary Team ID: <strong><?= (int) $impl['primary_team_id'] ?></strong></span>
            <?php
                $supTeams = array_filter($teamsByImpl[(int) $impl['id']] ?? [], static fn(array $t): bool => ($t['assignment_type'] ?? '') !== 'PRIMARY');
                if (!empty($supTeams)):
            ?>
                <span> | Supporting: <strong><?= UI\h(implode(', ', array_map(static fn(array $t): string => (string) ($t['team_name'] ?? ('#' . $t['team_id'])), $supTeams))) ?></strong></span>
            <?php endif; ?>
            <span> | FW Bridge: <?= $impl['framework_control_id'] ? '#' . (int) $impl['framework_control_id'] : 'None' ?></span>
        </div>
        <?php if (rbac_can($uid, 'cm.implementation.manage')): ?>
        <form method="post" style="display:flex; gap:6px; align-items:center;">
            <input type="hidden" name="csrf_token" value="<?= UI\h($cm_csrf_token) ?>">
            <input type="hidden" name="action" value="set_primary_team">
            <input type="hidden" name="implementation_id" value="<?= (int) $impl['id'] ?>">
            <input type="hidden" name="row_version" value="<?= (int) $impl['row_version'] ?>">
            <select name="new_primary_team_id" class="form-control" style="max-width:190px;">
                <?php foreach ($teams as $t): ?>
                    <option value="<?= (int) $t['value'] ?>" <?= (int) $t['value'] === (int) $impl['primary_team_id'] ? 'selected' : '' ?>><?= UI\h($t['name']) ?></option>
                <?php endforeach; ?>
            </select>
            <button type="submit" class="btn btn-sm btn-warning">Change Primary (Option C Cascade)</button>
        </form>
        <?php endif; ?>
    </div>
    <table class="table table-bordered table-sm" style="margin-top:10px;">
        <thead><tr><th>Measure</th><th>Owner Team</th><th>Inheritance Mode</th><th>Implementation Status</th><th>Actions</th></tr></thead>
        <tbody>
        <?php foreach ($measuresByImpl[(int) $impl['id']] ?? [] as $m): ?>
            <tr>
                <td><?= UI\h($m['measure_code'] . ' — ' . $m['measure_name']) ?></td>
                <td>Team #<?= (int) $m['owner_team_id'] ?></td>
                <td><span class="cm-badge <?= $m['primary_team_mode'] === 'INHERITED' ? 'cm-badge-inh' : 'cm-badge-ovr' ?>"><?= UI\h($m['primary_team_mode']) ?></span></td>
                <td><span class="cm-badge cm-badge-warn"><?= UI\h($m['implementation_status']) ?></span> <small class="text-muted">(Separated from Validation &amp; OCE)</small></td>
                <td>
                    <?php if (rbac_can($uid, 'cm.implementation.manage')): ?>
                        <form method="post" style="display:inline-flex; gap:4px; align-items:center;">
                            <input type="hidden" name="csrf_token" value="<?= UI\h($cm_csrf_token) ?>">
                            <input type="hidden" name="action" value="override_measure_team">
                            <input type="hidden" name="impl_measure_id" value="<?= (int) $m['id'] ?>">
                            <select name="override_team_id" class="form-control form-control-sm" style="max-width:150px;">
                                <?php foreach ($teams as $t): ?>
                                    <option value="<?= (int) $t['value'] ?>" <?= (int) $t['value'] === (int) $m['owner_team_id'] ? 'selected' : '' ?>><?= UI\h($t['name']) ?></option>
                                <?php endforeach; ?>
                            </select>
                            <button type="submit" class="btn btn-xs btn-warning">Override Team</button>
                        </form>
                        <?php if ($m['primary_team_mode'] === 'OVERRIDDEN'): ?>
                        <form method="post" style="display:inline; margin-left:4px;">
                            <input type="hidden" name="csrf_token" value="<?= UI\h($cm_csrf_token) ?>">
                            <input type="hidden" name="action" value="restore_inheritance">
                            <input type="hidden" name="impl_measure_id" value="<?= (int) $m['id'] ?>">
                            <button type="submit" class="btn btn-xs btn-default">Restore Inheritance</button>
                        </form>
                        <?php endif; ?>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>
<?php endforeach; ?>
</div>
<?php render_footer(); ?>
