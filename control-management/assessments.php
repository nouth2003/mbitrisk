<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

use Cm\CmAuditService;
use Cm\CmAuthorizationException;
use Cm\CmOceEngine;
use Cm\CmScopeService;
use Cm\CmValidationException;
use CmUi as UI;

$uid = UI\initSession(false);
UI\requirePagePermission($uid, 'cm.catalog.view');

$db = db_open();
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    UI\requirePostCsrf();
    $action = (string) ($_POST['action'] ?? '');
    try {
        if ($action === 'submit_measure_assessment') {
            UI\requirePagePermission($uid, 'cm.assessment.submit');
            $imId = (int) ($_POST['implementation_measure_id'] ?? 0);
            $period = trim((string) ($_POST['assessment_period'] ?? ''));
            $state = (string) ($_POST['assessment_state'] ?? 'NOT_ASSESSED');
            $oceL = in_array($state, ['NOT_IMPLEMENTED', 'FAILED', 'NOT_ASSESSED'], true) ? 0.0 : (float) ($_POST['oce_l'] ?? 0.0);
            $oceI = in_array($state, ['NOT_IMPLEMENTED', 'FAILED', 'NOT_ASSESSED'], true) ? 0.0 : (float) ($_POST['oce_i'] ?? 0.0);
            $dePct = $_POST['de_percent'] !== '' ? (float) $_POST['de_percent'] : null;
            $findings = trim((string) ($_POST['findings'] ?? '')) ?: null;
            $evSummary = trim((string) ($_POST['evidence_summary'] ?? '')) ?: null;

            if ($imId <= 0 || $period === '') {
                throw new CmValidationException('Implementation Measure and Assessment Period are required.');
            }
            if (!CmScopeService::canAccessImplMeasure($db, $uid, $imId)) {
                throw new CmAuthorizationException('Scope violation: cannot submit assessment outside your assigned scope.');
            }
            if (($oceL > 0.70 || $oceI > 0.70) && $evSummary === null) {
                throw new CmValidationException('Evidence summary/attachment is mandatory when OCE > 0.70.');
            }

            $ins = $db->prepare(
                'INSERT INTO cm_measure_assessments
                    (implementation_measure_id, assessment_period, de_percent, oce_l, oce_i,
                     assessment_state, validation_status, findings, evidence_summary, workflow_status, assessor_id)
                 VALUES (:im, :p, :de, :ol, :oi, :st, "PENDING", :f, :ev, "submitted", :uid)'
            );
            $ins->execute([
                ':im' => $imId,
                ':p' => $period,
                ':de' => $dePct !== null ? number_format($dePct, 4, '.', '') : null,
                ':ol' => number_format($oceL, 4, '.', ''),
                ':oi' => number_format($oceI, 4, '.', ''),
                ':st' => $state,
                ':f' => $findings,
                ':ev' => $evSummary,
                ':uid' => $uid,
            ]);
            $maId = (int) $db->lastInsertId();
            CmAuditService::record($db, 'MEASURE_ASSESSMENT', $maId, 'SUBMIT', $uid, null, [
                'implementation_measure_id' => $imId,
                'assessment_period' => $period,
                'assessment_state' => $state,
                'oce_l' => $oceL,
                'oce_i' => $oceI,
            ]);
            set_alert(true, 'good', 'Measure Assessment #' . $maId . ' submitted (pending Checker approval).');
        } elseif ($action === 'approve_measure_assessment') {
            UI\requirePagePermission($uid, 'cm.assessment.approve');
            $maId = (int) $_POST['measure_assessment_id'];
            $rv = (int) $_POST['row_version'];
            if (!CmScopeService::canAccessMeasureAssessment($db, $uid, $maId)) {
                throw new CmAuthorizationException('Scope violation: cannot approve measure assessment outside your assigned scope.');
            }
            $stmt = $db->prepare('SELECT * FROM cm_measure_assessments WHERE id = :id');
            $stmt->execute([':id' => $maId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                throw new CmValidationException('Measure Assessment not found.');
            }
            if ((int) $row['assessor_id'] === $uid) {
                throw new CmValidationException('Maker-Checker SoD violation: assessor cannot approve own assessment.');
            }
            $upd = $db->prepare(
                'UPDATE cm_measure_assessments
                 SET workflow_status = "approved", validation_status = "VALIDATED", approver_id = :uid, approved_at = NOW(), row_version = row_version + 1
                 WHERE id = :id AND row_version = :rv AND workflow_status = "submitted"'
            );
            $upd->execute([':uid' => $uid, ':id' => $maId, ':rv' => $rv]);
            if ($upd->rowCount() === 0) {
                throw new CmValidationException('Optimistic lock conflict (409) — please reload and retry.');
            }
            CmAuditService::record($db, 'MEASURE_ASSESSMENT', $maId, 'APPROVE', $uid, ['workflow_status' => 'submitted'], ['workflow_status' => 'approved']);
            set_alert(true, 'good', 'Measure Assessment #' . $maId . ' approved.');
        } elseif ($action === 'approve_control_oce') {
            UI\requirePagePermission($uid, 'cm.assessment.approve');
            $implId = (int) $_POST['implementation_id'];
            if (!CmScopeService::canAccessImplementation($db, $uid, $implId)) {
                throw new CmAuthorizationException('Scope violation: cannot approve control OCE outside your assigned scope.');
            }
            $period = trim((string) $_POST['assessment_period']);
            $submitterId = (int) ($_POST['submitted_by'] ?? 0);
            $validUntil = trim((string) ($_POST['valid_until'] ?? '')) ?: null;
            $caId = CmOceEngine::createAndApproveControlAssessment($db, $implId, $period, $submitterId, $uid, $validUntil);
            set_alert(true, 'good', 'Control-Level OCE Assessment #' . $caId . ' approved and frozen (immutable snapshot).');
        } elseif ($action === 'approve_exception') {
            UI\requirePagePermission($uid, 'cm.assessment.approve');
            $imId = (int) ($_POST['implementation_measure_id'] ?? 0);
            if (!CmScopeService::canAccessImplMeasure($db, $uid, $imId)) {
                throw new CmAuthorizationException('Scope violation: cannot approve exception outside your assigned scope.');
            }
            $resEx = CmOceEngine::grantApprovedException(
                $db,
                $imId,
                (int) ($_POST['requester_id'] ?? 0),
                $uid,
                trim((string) ($_POST['exception_expires_at'] ?? '')),
                trim((string) ($_POST['justification'] ?? ''))
            );
            set_alert(true, 'good', 'Approved Exception granted for Measure #' . $imId . ' until ' . $resEx['exception_expires_at'] . ' (Gate Cap 0.30, Auto-Revert enabled).');
        }
    } catch (\Throwable $e) {
        set_alert(true, 'bad', $e->getMessage());
    }
    db_close($db);
    UI\redirect('assessments.php');
}

$filterLibCtrlId = (int) ($_GET['library_control_id'] ?? 0);
$filterImplId = (int) ($_GET['implementation_id'] ?? 0);
$implScopeSql = CmScopeService::implementationWhereSql($db, $uid, 'ci');
$implWhere = "({$implScopeSql})"
    . ($filterLibCtrlId > 0 ? ' AND ci.library_control_id = ' . $filterLibCtrlId : '')
    . ($filterImplId > 0 ? ' AND ci.id = ' . $filterImplId : '');
$rules = $db->query('SELECT * FROM cm_gate_policy_rules ORDER BY policy_version, criticality, assessment_state')->fetchAll(PDO::FETCH_ASSOC);
$implMeasures = $db->query(
    "SELECT im.id, ci.id AS impl_id, cl.control_id AS control_code, mc.measure_code, mc.measure_name
     FROM cm_implementation_measures im
     INNER JOIN cm_control_implementations ci ON ci.id = im.implementation_id
     INNER JOIN ce_control_library cl ON cl.id = ci.library_control_id
     INNER JOIN cm_measure_catalog mc ON mc.id = im.measure_id
     WHERE {$implWhere}
     ORDER BY im.id DESC LIMIT 200"
)->fetchAll(PDO::FETCH_ASSOC);
$impls = $db->query(
    "SELECT ci.id, cl.control_id AS control_code, ci.scope_type, ci.scope_id
     FROM cm_control_implementations ci
     INNER JOIN ce_control_library cl ON cl.id = ci.library_control_id
     WHERE {$implWhere}
     ORDER BY ci.id DESC LIMIT 100"
)->fetchAll(PDO::FETCH_ASSOC);
$pendingMa = $db->query(
    "SELECT ma.*, mc.measure_code, mc.measure_name
     FROM cm_measure_assessments ma
     INNER JOIN cm_implementation_measures im ON im.id = ma.implementation_measure_id
     INNER JOIN cm_control_implementations ci ON ci.id = im.implementation_id
     INNER JOIN cm_measure_catalog mc ON mc.id = im.measure_id
     WHERE {$implWhere}
     ORDER BY ma.id DESC LIMIT 100"
)->fetchAll(PDO::FETCH_ASSOC);
$evidenceByMa = [];
if (!empty($pendingMa)) {
    $maIds = implode(',', array_map(static fn ($r) => (int) $r['id'], $pendingMa));
    foreach ($db->query("SELECT id, entity_id, file_name, file_size_bytes FROM cm_evidence_attachments WHERE entity_type = 'MEASURE_ASSESSMENT' AND is_archived = 0 AND entity_id IN ({$maIds}) ORDER BY id DESC")->fetchAll(PDO::FETCH_ASSOC) as $ev) {
        $evidenceByMa[(int) $ev['entity_id']][] = $ev;
    }
}
$submitterUsers = $db->query('SELECT value, name, username FROM `user` WHERE enabled = 1 ORDER BY name ASC LIMIT 200')->fetchAll(PDO::FETCH_ASSOC);
$assessments = $db->query(
    "SELECT ca.*, cl.control_id AS control_code, ci.scope_type, ci.scope_id
     FROM cm_control_assessments ca
     INNER JOIN cm_control_implementations ci ON ci.id = ca.implementation_id
     INNER JOIN ce_control_library cl ON cl.id = ci.library_control_id
     WHERE {$implWhere}
     ORDER BY ca.id DESC LIMIT 100"
)->fetchAll(PDO::FETCH_ASSOC);
$cm_csrf_token = UI\csrfToken();
db_close($db);

render_header_and_sidebar([], []);
UI\renderTopNav('assessments', $uid);
?>
<h3>OCE Assessment &amp; Critical Measure Gate (Config-Driven)</h3>

<?php if (rbac_can($uid, 'cm.assessment.submit') && !empty($implMeasures)): ?>
<div class="cm-card">
    <h4>Submit Measure Assessment (Maker)</h4>
    <form method="post" style="display:flex; gap:8px; flex-wrap:wrap;">
        <input type="hidden" name="csrf_token" value="<?= UI\h($cm_csrf_token) ?>">
        <input type="hidden" name="action" value="submit_measure_assessment">
        <select name="implementation_measure_id" class="form-control" style="max-width:280px;" required>
            <?php foreach ($implMeasures as $im): ?>
                <option value="<?= (int) $im['id'] ?>">#<?= (int) $im['id'] ?> — <?= UI\h($im['control_code'] . ' / ' . $im['measure_code']) ?></option>
            <?php endforeach; ?>
        </select>
        <input type="text" name="assessment_period" value="<?= UI\h(date('Y') . '-Q' . (int) ceil((int) date('n') / 3)) ?>" placeholder="Period (e.g. 2026-Q4)" required class="form-control" style="max-width:130px;">
        <select name="assessment_state" class="form-control" style="max-width:190px;">
            <option value="VALIDATED">VALIDATED</option>
            <option value="NOT_IMPLEMENTED">NOT_IMPLEMENTED (0.0)</option>
            <option value="FAILED">FAILED (0.0)</option>
            <option value="NOT_ASSESSED">NOT_ASSESSED (0.0)</option>
            <option value="NOT_APPLICABLE">NOT_APPLICABLE</option>
            <option value="APPROVED_EXCEPTION">APPROVED_EXCEPTION</option>
        </select>
        <select name="oce_l" class="form-control" style="max-width:110px;">
            <option value="0.1">OCE_L 0.1</option><option value="0.3">OCE_L 0.3</option><option value="0.5">OCE_L 0.5</option><option value="0.7" selected>OCE_L 0.7</option><option value="0.9">OCE_L 0.9</option>
        </select>
        <select name="oce_i" class="form-control" style="max-width:110px;">
            <option value="0.1">OCE_I 0.1</option><option value="0.3">OCE_I 0.3</option><option value="0.5">OCE_I 0.5</option><option value="0.7" selected>OCE_I 0.7</option><option value="0.9">OCE_I 0.9</option>
        </select>
        <input type="number" step="0.05" min="0" max="1" name="de_percent" placeholder="DE % (info only)" class="form-control" style="max-width:130px;">
        <input type="text" name="evidence_summary" placeholder="Evidence Summary (mandatory if OCE > 0.70)" class="form-control" style="max-width:260px;">
        <input type="text" name="findings" placeholder="Findings (optional)" class="form-control" style="max-width:200px;">
        <button type="submit" class="btn btn-primary">Submit Assessment</button>
    </form>
</div>
<?php endif; ?>

<div class="cm-card">
    <h4>Measure Assessments Queue (Maker–Checker SoD)</h4>
    <table class="table table-bordered table-sm">
        <thead><tr><th>ID</th><th>Measure</th><th>Period</th><th>State</th><th>OCE (L/I)</th><th>Evidence</th><th>Status</th><th>Assessor</th><th>Action</th></tr></thead>
        <tbody>
        <?php foreach ($pendingMa as $ma): ?>
            <tr>
                <td>#<?= (int) $ma['id'] ?></td>
                <td><?= UI\h($ma['measure_code'] . ' — ' . $ma['measure_name']) ?></td>
                <td><?= UI\h($ma['assessment_period']) ?></td>
                <td><?= UI\h($ma['assessment_state']) ?></td>
                <td><?= UI\h($ma['oce_l']) ?> / <?= UI\h($ma['oce_i']) ?></td>
                <td>
                    <?php foreach ($evidenceByMa[(int) $ma['id']] ?? [] as $ev): ?>
                        <div><a href="api/evidence.php?id=<?= (int) $ev['id'] ?>"><i class="fa fa-paperclip"></i> <?= UI\h($ev['file_name']) ?></a></div>
                    <?php endforeach; ?>
                    <?php if (rbac_can($uid, 'cm.assessment.submit')): ?>
                        <form class="cm-ev-upload-form" data-entity-id="<?= (int) $ma['id'] ?>" style="display:flex; gap:4px; margin-top:4px;">
                            <input type="file" name="file" class="form-control form-control-sm" style="max-width:170px;" required>
                            <button type="submit" class="btn btn-xs btn-secondary">Upload</button>
                        </form>
                    <?php endif; ?>
                </td>
                <td><span class="cm-badge <?= $ma['workflow_status'] === 'approved' ? 'cm-badge-ok' : 'cm-badge-warn' ?>"><?= UI\h($ma['workflow_status']) ?></span></td>
                <td>User #<?= (int) $ma['assessor_id'] ?></td>
                <td>
                    <?php if ($ma['workflow_status'] === 'submitted' && rbac_can($uid, 'cm.assessment.approve') && (int) $ma['assessor_id'] !== $uid): ?>
                    <form method="post" style="display:inline;">
                        <input type="hidden" name="csrf_token" value="<?= UI\h($cm_csrf_token) ?>">
                        <input type="hidden" name="action" value="approve_measure_assessment">
                        <input type="hidden" name="measure_assessment_id" value="<?= (int) $ma['id'] ?>">
                        <input type="hidden" name="row_version" value="<?= (int) $ma['row_version'] ?>">
                        <button type="submit" class="btn btn-xs btn-success">Approve (Checker)</button>
                    </form>
                    <?php elseif ($ma['workflow_status'] === 'submitted' && (int) $ma['assessor_id'] === $uid): ?>
                        <span class="text-muted">SoD: Cannot self-approve</span>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>

<?php if (rbac_can($uid, 'cm.assessment.approve') && !empty($impls)): ?>
<div class="cm-card">
    <h4>Compute &amp; Approve Control-Level OCE Snapshot (Weighted Average + Critical Gate)</h4>
    <form method="post" style="display:flex; gap:8px; flex-wrap:wrap;">
        <input type="hidden" name="csrf_token" value="<?= UI\h($cm_csrf_token) ?>">
        <input type="hidden" name="action" value="approve_control_oce">
        <select name="implementation_id" class="form-control" style="max-width:260px;" required>
            <?php foreach ($impls as $imp): ?>
                <option value="<?= (int) $imp['id'] ?>">#<?= (int) $imp['id'] ?> — <?= UI\h($imp['control_code'] . ' (' . $imp['scope_type'] . ' #' . $imp['scope_id'] . ')') ?></option>
            <?php endforeach; ?>
        </select>
        <input type="text" name="assessment_period" value="<?= UI\h(date('Y') . '-Q' . (int) ceil((int) date('n') / 3)) ?>" required class="form-control" style="max-width:130px;">
        <select name="submitted_by" required class="form-control" style="max-width:240px;" title="Submitter (Maker-Checker SoD: must differ from you)">
            <option value="">-- Select Submitter (SoD != you) --</option>
            <?php foreach ($submitterUsers as $su): ?>
                <?php if ((int) $su['value'] !== $uid): ?>
                    <option value="<?= (int) $su['value'] ?>">#<?= (int) $su['value'] ?> — <?= UI\h((string) ($su['name'] ?: $su['username'])) ?></option>
                <?php endif; ?>
            <?php endforeach; ?>
        </select>
        <input type="date" name="valid_until" class="form-control" style="max-width:160px;">
        <button type="submit" class="btn btn-success">Compute &amp; Freeze Control OCE</button>
    </form>
</div>
<?php endif; ?>

<?php if (rbac_can($uid, 'cm.assessment.approve') && !empty($implMeasures)): ?>
<div class="cm-card">
    <h4>Approve Time-Bound Exception (BLK-03B — Gate Cap 0.30, TTL &le; 90d High/Critical / &le; 180d Normal)</h4>
    <form method="post" style="display:flex; gap:8px; flex-wrap:wrap;">
        <input type="hidden" name="csrf_token" value="<?= UI\h($cm_csrf_token) ?>">
        <input type="hidden" name="action" value="approve_exception">
        <select name="implementation_measure_id" class="form-control" style="max-width:260px;" required>
            <?php foreach ($implMeasures as $im): ?>
                <option value="<?= (int) $im['id'] ?>">#<?= (int) $im['id'] ?> — <?= UI\h($im['control_code'] . ' / ' . $im['measure_code']) ?></option>
            <?php endforeach; ?>
        </select>
        <select name="requester_id" required class="form-control" style="max-width:220px;">
            <option value="">-- Requester (SoD != you) --</option>
            <?php foreach ($submitterUsers as $su): ?>
                <?php if ((int) $su['value'] !== $uid): ?>
                    <option value="<?= (int) $su['value'] ?>">#<?= (int) $su['value'] ?> — <?= UI\h((string) ($su['name'] ?: $su['username'])) ?></option>
                <?php endif; ?>
            <?php endforeach; ?>
        </select>
        <input type="date" name="exception_expires_at" required class="form-control" style="max-width:160px;" title="Expiry date (<=90d High/Critical, <=180d Normal)">
        <input type="text" name="justification" placeholder="Exception justification &amp; compensating control (required)" required class="form-control" style="max-width:300px;">
        <button type="submit" class="btn btn-warning">Approve Exception</button>
    </form>
</div>
<?php endif; ?>

<div class="cm-card">
    <h4>Active Gate Policy Rules (Approved Gate A — BLK-03A / BLK-03B)</h4>
    <table class="table table-bordered table-sm">
        <thead><tr><th>Policy Version</th><th>Criticality</th><th>Assessment State</th><th>Cap L</th><th>Cap I</th><th>Effective From</th></tr></thead>
        <tbody>
        <?php foreach ($rules as $r): ?>
            <tr>
                <td><?= UI\h($r['policy_version']) ?></td>
                <td><span class="cm-badge cm-badge-err"><?= UI\h($r['criticality']) ?></span></td>
                <td><?= UI\h($r['assessment_state']) ?></td>
                <td><strong><?= UI\h($r['cap_l']) ?></strong></td>
                <td><strong><?= UI\h($r['cap_i']) ?></strong></td>
                <td><?= UI\h($r['effective_from']) ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>

<div class="cm-card">
    <h4>Immutable Control-Level OCE Assessment History</h4>
    <table class="table table-bordered table-striped">
        <thead>
            <tr>
                <th>ID</th><th>Control / Scope</th><th>Period</th>
                <th>Weighted OCE (L / I)</th><th>Gate Cap (L / I)</th><th>Final OCE (L / I)</th>
                <th>Status</th><th>Valid Until</th><th>Formula</th>
            </tr>
        </thead>
        <tbody>
        <?php foreach ($assessments as $a): ?>
            <tr>
                <td>#<?= (int) $a['id'] ?></td>
                <td><?= UI\h($a['control_code'] . ' (' . $a['scope_type'] . ' #' . $a['scope_id'] . ')') ?></td>
                <td><?= UI\h($a['assessment_period']) ?></td>
                <td><?= UI\h($a['weighted_oce_l']) ?> / <?= UI\h($a['weighted_oce_i']) ?></td>
                <td><?= $a['gate_l'] !== null ? UI\h($a['gate_l']) : '—' ?> / <?= $a['gate_i'] !== null ? UI\h($a['gate_i']) : '—' ?></td>
                <td><strong><?= UI\h($a['final_oce_l']) ?> / <?= UI\h($a['final_oce_i']) ?></strong></td>
                <td><span class="cm-badge cm-badge-ok"><?= UI\h($a['workflow_status']) ?></span></td>
                <td><?= UI\h($a['valid_until'] ?? 'No expiry') ?></td>
                <td><code><?= UI\h($a['formula_version']) ?></code></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>
</div>
<script>
document.querySelectorAll('.cm-ev-upload-form').forEach(function(form) {
    form.addEventListener('submit', function(e) {
        e.preventDefault();
        var fd = new FormData(form);
        fd.append('csrf_token', <?= json_encode($cm_csrf_token) ?>);
        fd.append('entity_type', 'MEASURE_ASSESSMENT');
        fd.append('entity_id', form.getAttribute('data-entity-id'));
        fetch('api/evidence.php', { method: 'POST', body: fd, credentials: 'same-origin' })
            .then(function(r) { return r.json(); })
            .then(function(res) {
                if (res && res.ok) { location.reload(); }
                else { alert((res && res.error) ? res.error : 'Evidence upload failed'); }
            })
            .catch(function() { alert('Evidence upload error'); });
    });
});
</script>
<?php render_footer(); ?>
