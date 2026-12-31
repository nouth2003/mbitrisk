<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

use Cm\CmAuthorizationException;
use Cm\CmLegacyCutoverGuard;
use Cm\CmRiskMappingAndAdapterService;
use Cm\CmScopeService;
use CmUi as UI;

$uid = UI\initSession(false);
UI\requirePagePermission($uid, 'cm.catalog.view');

$db = db_open();
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    UI\requirePostCsrf();
    $action = (string) ($_POST['action'] ?? '');
    try {
        if ($action === 'create_mapping') {
            UI\requirePagePermission($uid, 'cm.risk_mapping.manage');
            $riskId = (int) ($_POST['risk_id'] ?? 0);
            $implId = (int) ($_POST['implementation_id'] ?? 0);
            if (!CmScopeService::canAccessRisk($db, $uid, $riskId) || !CmScopeService::canAccessImplementation($db, $uid, $implId)) {
                throw new CmAuthorizationException('Scope violation: cannot map risk or implementation outside your assigned scope.');
            }
            CmRiskMappingAndAdapterService::createRiskMapping($db, $_POST, $uid);
            set_alert(true, 'good', 'Risk-Control Mapping created.');
        } elseif ($action === 'retire_mapping') {
            UI\requirePagePermission($uid, 'cm.risk_mapping.manage');
            $mappingId = (int) ($_POST['mapping_id'] ?? 0);
            if (!CmScopeService::canAccessRiskMapping($db, $uid, $mappingId)) {
                throw new CmAuthorizationException('Scope violation: cannot retire mapping outside your assigned scope.');
            }
            CmRiskMappingAndAdapterService::retireRiskMapping($db, $mappingId, $uid, trim((string) ($_POST['reason'] ?? '')));
            set_alert(true, 'good', 'Risk-Control Mapping #' . $mappingId . ' retired (history preserved).');
        } elseif ($action === 'sync_shadow' || $action === 'sync_live') {
            UI\requirePagePermission($uid, 'cm.risk_mapping.approve');
            $mappingId = (int) $_POST['mapping_id'];
            if (!CmScopeService::canAccessRiskMapping($db, $uid, $mappingId)) {
                throw new CmAuthorizationException('Scope violation: cannot sync mapping outside your assigned scope.');
            }
            $wantLive = ($action === 'sync_live');
            if ($wantLive && !CmRiskMappingAndAdapterService::isLiveSyncEnabled($db)) {
                throw new \RuntimeException('Active Mode Live Sync is disabled (cm_ce_live_sync_enabled = 0).');
            }
            if ($wantLive) {
                // LEG-P2-07 (LEG-DEC-05): Block live sync if active legacy RCE would double-count
                $mInfo = $db->prepare('SELECT risk_id, library_control_id, stage FROM cm_risk_control_mappings WHERE id = :id LIMIT 1');
                $mInfo->execute([':id' => $mappingId]);
                $mi = $mInfo->fetch(PDO::FETCH_ASSOC);
                if ($mi) {
                    CmLegacyCutoverGuard::assertNoDoubleCount($db, (int) $mi['risk_id'], (int) $mi['library_control_id'], (string) $mi['stage']);
                }
            }
            $res = CmRiskMappingAndAdapterService::syncApprovedAssessmentToRce(
                $db,
                $mappingId,
                (int) $_POST['control_assessment_id'],
                (int) $_POST['submitted_by'],
                $uid,
                !$wantLive
            );
            set_alert(true, 'good', ($wantLive ? 'Live CE Sync' : 'Shadow Assessment') . ' completed: Applied OCE = ' . $res['applied_oce_l'] . ' / ' . $res['applied_oce_i'] . ' (' . $res['status'] . ').');
        }
    } catch (\Throwable $e) {
        set_alert(true, 'bad', $e->getMessage());
    }
    db_close($db);
    UI\redirect('risk_mappings.php');
}

// Strictly INNER JOIN risks + enforce get_risk_scope_filter($uid) & implementation scope
$filterLibCtrlId = (int) ($_GET['library_control_id'] ?? 0);
$filterImplId = (int) ($_GET['implementation_id'] ?? 0);
$riskScopeSql = CmScopeService::riskWhereSql($db, $uid, 'r');
$implScopeSql = CmScopeService::implementationWhereSql($db, $uid, 'ci');
$implExtraWhere = ($filterLibCtrlId > 0 ? ' AND ci.library_control_id = ' . $filterLibCtrlId : '')
    . ($filterImplId > 0 ? ' AND ci.id = ' . $filterImplId : '');
$mappings = $db->query(
    "SELECT rcm.*, r.subject AS risk_subject, cl.control_id AS control_code,
            ci.scope_type, ci.scope_id,
            (SELECT applied_oce_l FROM cm_risk_control_assessments rca WHERE rca.risk_control_mapping_id = rcm.id ORDER BY rca.id DESC LIMIT 1) AS last_app_l,
            (SELECT applied_oce_i FROM cm_risk_control_assessments rca WHERE rca.risk_control_mapping_id = rcm.id ORDER BY rca.id DESC LIMIT 1) AS last_app_i,
            (SELECT synced_rce_id FROM cm_risk_control_assessments rca WHERE rca.risk_control_mapping_id = rcm.id ORDER BY rca.id DESC LIMIT 1) AS synced_rce_id
     FROM cm_risk_control_mappings rcm
     INNER JOIN risks r ON r.id = rcm.risk_id
     INNER JOIN cm_control_implementations ci ON ci.id = rcm.implementation_id
     INNER JOIN ce_control_library cl ON cl.id = ci.library_control_id
     WHERE ({$riskScopeSql}) AND ({$implScopeSql}){$implExtraWhere}
     ORDER BY rcm.id DESC LIMIT 100"
)->fetchAll(PDO::FETCH_ASSOC);

$liveRisks = $db->query("SELECT r.id, r.risk_code, r.subject FROM risks r WHERE ({$riskScopeSql}) ORDER BY r.id DESC LIMIT 150")->fetchAll(PDO::FETCH_ASSOC);
$impls = $db->query(
    "SELECT ci.id, cl.control_id AS control_code, ci.scope_type, ci.scope_id
     FROM cm_control_implementations ci
     INNER JOIN ce_control_library cl ON cl.id = ci.library_control_id
     WHERE ({$implScopeSql})
     ORDER BY ci.id DESC LIMIT 100"
)->fetchAll(PDO::FETCH_ASSOC);
$approvedCas = $db->query(
    "SELECT ca.id, ca.implementation_id, ca.assessment_period, ca.final_oce_l, ca.final_oce_i
     FROM cm_control_assessments ca
     INNER JOIN cm_control_implementations ci ON ci.id = ca.implementation_id
     WHERE ca.workflow_status = 'approved' AND ({$implScopeSql})
     ORDER BY ca.id DESC LIMIT 100"
)->fetchAll(PDO::FETCH_ASSOC);

$liveSyncEnabled = CmRiskMappingAndAdapterService::isLiveSyncEnabled($db);
$cm_csrf_token = UI\csrfToken();
db_close($db);

render_header_and_sidebar([], []);
UI\renderTopNav('risk_mappings', $uid);
?>
<h3>Risk–Control Mapping &amp; Applied OCE (BLK-03C Option A: Final OCE &times; Coverage)
    <span class="cm-badge <?= $liveSyncEnabled ? 'cm-badge-ok' : 'cm-badge-warn' ?>" style="vertical-align:middle; margin-left:8px;">
        <?= $liveSyncEnabled ? 'ACTIVE MODE — Live CE Sync Enabled' : 'SHADOW MODE — Live Sync Disabled' ?>
    </span>
</h3>

<?php if (rbac_can($uid, 'cm.risk_mapping.manage') && !empty($liveRisks) && !empty($impls)): ?>
<div class="cm-card">
    <h4>Create Risk–Control Mapping (Live Risks Only)</h4>
    <form method="post" style="display:flex; gap:8px; flex-wrap:wrap;">
        <input type="hidden" name="csrf_token" value="<?= UI\h($cm_csrf_token) ?>">
        <input type="hidden" name="action" value="create_mapping">
        <select name="risk_id" class="form-control" style="max-width:260px;" required>
            <?php foreach ($liveRisks as $lr): ?>
                <option value="<?= (int) $lr['id'] ?>">#<?= (int) $lr['id'] ?> <?= UI\h(($lr['risk_code'] ? $lr['risk_code'] . ' — ' : '') . (function_exists('mb_substr') ? mb_substr((string) $lr['subject'], 0, 50, 'UTF-8') : substr((string) $lr['subject'], 0, 50))) ?></option>
            <?php endforeach; ?>
        </select>
        <select name="implementation_id" class="form-control" style="max-width:240px;" required>
            <?php foreach ($impls as $imp): ?>
                <option value="<?= (int) $imp['id'] ?>">#<?= (int) $imp['id'] ?> — <?= UI\h($imp['control_code'] . ' (' . $imp['scope_type'] . ' #' . $imp['scope_id'] . ')') ?></option>
            <?php endforeach; ?>
        </select>
        <select name="stage" class="form-control" style="max-width:120px;">
            <option value="current">Current</option><option value="target">Target</option>
        </select>
        <select name="applicability" class="form-control" style="max-width:140px;">
            <option value="applicable">Applicable</option><option value="not_applicable">Not Applicable</option>
        </select>
        <input type="number" step="0.05" min="0.05" max="1" name="coverage_l" value="1.00" placeholder="Cov_L" class="form-control" style="max-width:100px;">
        <input type="number" step="0.05" min="0.05" max="1" name="coverage_i" value="1.00" placeholder="Cov_I" class="form-control" style="max-width:100px;">
        <input type="text" name="justification" placeholder="Justification (mandatory if Coverage < 1.0)" class="form-control" style="max-width:260px;">
        <button type="submit" class="btn btn-primary">Create Mapping</button>
    </form>
</div>
<?php endif; ?>

<div class="cm-card">
    <p class="text-muted">Live Risks only (<code>INNER JOIN risks</code>). Current/Target strictly isolated. Shadow Calculation required before enabling Live CE Sync.</p>
    <table class="table table-bordered table-striped">
        <thead>
            <tr>
                <th>ID</th><th>Risk</th><th>Control / Scope</th><th>Stage</th>
                <th>Applicability</th><th>Coverage (L / I)</th><th>Applied OCE (L / I)</th>
                <th>Justification</th><th>CE Sync Status</th>
            </tr>
        </thead>
        <tbody>
        <?php foreach ($mappings as $m): ?>
            <tr>
                <td>#<?= (int) $m['id'] ?></td>
                <td>#<?= (int) $m['risk_id'] ?> — <?= UI\h($m['risk_subject']) ?></td>
                <td><?= UI\h($m['control_code'] . ' (' . $m['scope_type'] . ' #' . $m['scope_id'] . ')') ?></td>
                <td><span class="cm-badge <?= $m['stage'] === 'current' ? 'cm-badge-ok' : 'cm-badge-inh' ?>"><?= UI\h($m['stage']) ?></span></td>
                <td><?= UI\h($m['applicability']) ?></td>
                <td><?= UI\h($m['coverage_l']) ?> / <?= UI\h($m['coverage_i']) ?></td>
                <td><?= $m['last_app_l'] !== null ? UI\h($m['last_app_l'] . ' / ' . $m['last_app_i']) : '—' ?></td>
                <td><?= UI\h($m['justification'] ?? '') ?></td>
                <td>
                    <?= $m['synced_rce_id'] ? '<span class="cm-badge cm-badge-ok">Synced RCE #' . (int) $m['synced_rce_id'] . '</span>' : '<span class="cm-badge cm-badge-warn">Shadow / Pending</span>' ?>
                    <?php if (rbac_can($uid, 'cm.risk_mapping.approve') && !empty($approvedCas)): ?>
                    <form method="post" style="display:inline; margin-left:6px;">
                        <input type="hidden" name="csrf_token" value="<?= UI\h($cm_csrf_token) ?>">
                        <input type="hidden" name="action" value="sync_shadow">
                        <input type="hidden" name="mapping_id" value="<?= (int) $m['id'] ?>">
                        <input type="hidden" name="submitted_by" value="<?= (int) ($m['created_by'] ?? 0) ?>">
                        <select name="control_assessment_id" style="max-width:130px;">
                            <?php foreach ($approvedCas as $ca): ?>
                                <?php if ((int) $ca['implementation_id'] === (int) $m['implementation_id']): ?>
                                    <option value="<?= (int) $ca['id'] ?>">CA #<?= (int) $ca['id'] ?> (<?= UI\h($ca['assessment_period']) ?>)</option>
                                <?php endif; ?>
                            <?php endforeach; ?>
                        </select>
                        <button type="submit" name="action" value="sync_shadow" class="btn btn-xs btn-info">Run Shadow</button>
                        <?php if ($liveSyncEnabled): ?>
                            <button type="submit" name="action" value="sync_live" class="btn btn-xs btn-success">Sync to CE (Active)</button>
                        <?php endif; ?>
                    </form>
                    <?php endif; ?>
                    <?php if (rbac_can($uid, 'cm.risk_mapping.manage') && ($m['workflow_status'] ?? '') !== 'retired'): ?>
                    <form method="post" style="display:inline; margin-left:6px;" onsubmit="return confirm('Retire mapping #<?= (int) $m['id'] ?>? History will be preserved.');">
                        <input type="hidden" name="csrf_token" value="<?= UI\h($cm_csrf_token) ?>">
                        <input type="hidden" name="action" value="retire_mapping">
                        <input type="hidden" name="mapping_id" value="<?= (int) $m['id'] ?>">
                        <button type="submit" class="btn btn-xs btn-outline-danger">Retire</button>
                    </form>
                    <?php elseif (($m['workflow_status'] ?? '') === 'retired'): ?>
                        <span class="cm-badge cm-badge-err">Retired</span>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>
</div>
<?php render_footer(); ?>
