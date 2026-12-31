<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

use Cm\CmCatalogService;
use CmUi as UI;

$uid = UI\initSession(false);
UI\requirePagePermission($uid, 'cm.catalog.view');

$db = db_open();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    UI\requirePostCsrf();
    $action = (string) ($_POST['action'] ?? '');
    try {
        if ($action === 'create_measure') {
            UI\requirePagePermission($uid, 'cm.catalog.manage');
            CmCatalogService::createMeasure($db, $_POST, $uid);
            set_alert(true, 'good', 'Measure created in draft status (pending Maker-Checker approval).');
        } elseif ($action === 'approve_measure') {
            UI\requirePagePermission($uid, 'cm.catalog.approve');
            CmCatalogService::approveMeasure($db, (int) $_POST['measure_id'], $uid, (int) $_POST['row_version']);
            set_alert(true, 'good', 'Measure approved.');
        } elseif ($action === 'map_measure') {
            UI\requirePagePermission($uid, 'cm.catalog.manage');
            CmCatalogService::mapMeasureToControl($db, $_POST, $uid);
            set_alert(true, 'good', 'Measure mapped to Control with Weight_L / Weight_I.');
        }
    } catch (\Throwable $e) {
        set_alert(true, 'bad', $e->getMessage());
    }
    db_close($db);
    UI\redirect('index.php');
}

$q = trim((string) ($_GET['q'] ?? ''));
$sql = "SELECT c.id, c.control_id, c.title, c.framework, c.domain, c.status, c.version, c.approval_status,
               (SELECT COUNT(*) FROM cm_control_measure_map m WHERE m.library_control_id = c.id AND m.membership_status = 'ACTIVE') AS measure_cnt,
               (SELECT COUNT(*) FROM cm_control_implementations ci WHERE ci.library_control_id = c.id) AS impl_cnt
        FROM ce_control_library c";
$params = [];
if ($q !== '') {
    $sql .= ' WHERE c.control_id LIKE :q OR c.title LIKE :q OR c.domain LIKE :q';
    $params[':q'] = '%' . $q . '%';
}
$sql .= ' ORDER BY c.control_id ASC LIMIT 200';
$stmt = $db->prepare($sql);
$stmt->execute($params);
$controls = $stmt->fetchAll(PDO::FETCH_ASSOC);

$measures = $db->query('SELECT * FROM cm_measure_catalog ORDER BY measure_code ASC, id ASC LIMIT 200')->fetchAll(PDO::FETCH_ASSOC);
$measureParentsById = [];
$mpStmt = $db->query(
    "SELECT cmm.measure_id, cl.control_id, cl.title, cmm.criticality
     FROM cm_control_measure_map cmm
     INNER JOIN ce_control_library cl ON cl.id = cmm.library_control_id
     WHERE cmm.membership_status = 'ACTIVE'
     ORDER BY cmm.measure_id ASC, cmm.id ASC"
);
if ($mpStmt) {
    foreach ($mpStmt->fetchAll(PDO::FETCH_ASSOC) as $mp) {
        $measureParentsById[(int) $mp['measure_id']][] = $mp;
    }
}
$cm_csrf_token = UI\csrfToken();
db_close($db);

render_header_and_sidebar(['datatables'], []);
UI\renderTopNav('catalog', $uid);
?>
<h3>Control Management — Enterprise Control &amp; Measure Catalog</h3>

<div class="cm-card">
    <form method="get" style="display:flex; gap:8px; margin-bottom:12px;">
        <input type="text" name="q" value="<?= UI\h($q) ?>" placeholder="Search Control ID, Title, Domain..." class="form-control" style="max-width:340px;">
        <button type="submit" class="btn btn-primary">Filter</button>
    </form>
    <table class="table table-bordered table-striped">
        <thead>
            <tr>
                <th>Control ID</th><th>Title</th><th>Framework</th><th>Domain</th>
                <th>Version</th><th>Approval</th><th>Measures</th><th>Implementations</th>
            </tr>
        </thead>
        <tbody>
        <?php foreach ($controls as $c): ?>
            <tr>
                <td><strong><?= UI\h($c['control_id']) ?></strong></td>
                <td><?= UI\h($c['title']) ?></td>
                <td><?= UI\h($c['framework']) ?></td>
                <td><?= UI\h($c['domain']) ?></td>
                <td>v<?= (int) ($c['version'] ?? 1) ?></td>
                <td><span class="cm-badge cm-badge-ok"><?= UI\h($c['approval_status'] ?? 'approved') ?></span></td>
                <td><?= (int) $c['measure_cnt'] ?></td>
                <td><?= (int) $c['impl_cnt'] ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>

<div class="cm-card">
    <h4>Measure Catalog (Maker-Checker &amp; Versioning)</h4>
    <?php if (rbac_can($uid, 'cm.catalog.manage')): ?>
    <form method="post" style="display:flex; gap:8px; flex-wrap:wrap; margin-bottom:14px;">
        <input type="hidden" name="csrf_token" value="<?= UI\h($cm_csrf_token) ?>">
        <input type="hidden" name="action" value="create_measure">
        <input type="text" name="measure_code" placeholder="Measure Code (e.g. IAM-MFA-01)" required class="form-control" style="max-width:220px;">
        <input type="text" name="measure_name" placeholder="Measure Title" required class="form-control" style="max-width:280px;">
        <select name="default_criticality" class="form-control" style="max-width:150px;">
            <option value="normal">Normal</option><option value="high">High</option><option value="critical">Critical</option>
        </select>
        <button type="submit" class="btn btn-success">Create Measure (Draft)</button>
    </form>
    <?php endif; ?>

    <table class="table table-bordered table-sm">
        <thead>
            <tr><th>ID</th><th>Code</th><th>Title</th><th>Parent Security Control(s)</th><th>Criticality</th><th>Version</th><th>Status</th><th>Action</th></tr>
        </thead>
        <tbody>
        <?php foreach ($measures as $m): $mParents = $measureParentsById[(int) $m['id']] ?? []; ?>
            <tr>
                <td><?= (int) $m['id'] ?></td>
                <td><?= UI\h($m['measure_code']) ?></td>
                <td><?= UI\h($m['measure_name']) ?></td>
                <td>
                    <?php if (!empty($mParents)): ?>
                        <?php foreach ($mParents as $p): ?>
                            <span class="badge bg-primary me-1" title="<?= UI\h($p['title']) ?>"><?= UI\h($p['control_id']) ?></span>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <span class="badge bg-warning text-dark">Orphan (Unmapped)</span>
                    <?php endif; ?>
                </td>
                <td><?= UI\h($m['default_criticality']) ?></td>
                <td>v<?= (int) $m['version'] ?> (rv=<?= (int) $m['row_version'] ?>)</td>
                <td><span class="cm-badge <?= $m['lifecycle_status'] === 'approved' ? 'cm-badge-ok' : 'cm-badge-warn' ?>"><?= UI\h($m['lifecycle_status']) ?></span></td>
                <td>
                    <?php if ($m['lifecycle_status'] !== 'approved' && rbac_can($uid, 'cm.catalog.approve') && (int) $m['created_by'] !== $uid): ?>
                    <form method="post" style="display:inline;">
                        <input type="hidden" name="csrf_token" value="<?= UI\h($cm_csrf_token) ?>">
                        <input type="hidden" name="action" value="approve_measure">
                        <input type="hidden" name="measure_id" value="<?= (int) $m['id'] ?>">
                        <input type="hidden" name="row_version" value="<?= (int) $m['row_version'] ?>">
                        <button type="submit" class="btn btn-xs btn-primary">Approve (Checker)</button>
                    </form>
                    <?php elseif ($m['lifecycle_status'] !== 'approved' && (int) $m['created_by'] === $uid): ?>
                        <span class="text-muted">SoD: Creator cannot self-approve</span>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>

<?php if (rbac_can($uid, 'cm.catalog.manage') && !empty($controls) && !empty($measures)): ?>
<div class="cm-card">
    <h4>Map Measure to Control (Weight_L / Weight_I)</h4>
    <form method="post" style="display:flex; gap:8px; flex-wrap:wrap;">
        <input type="hidden" name="csrf_token" value="<?= UI\h($cm_csrf_token) ?>">
        <input type="hidden" name="action" value="map_measure">
        <select name="library_control_id" class="form-control" style="max-width:260px;">
            <?php foreach ($controls as $c): ?>
                <option value="<?= (int) $c['id'] ?>"><?= UI\h($c['control_id'] . ' — ' . $c['title']) ?></option>
            <?php endforeach; ?>
        </select>
        <select name="measure_id" class="form-control" style="max-width:240px;">
            <?php foreach ($measures as $m): ?>
                <option value="<?= (int) $m['id'] ?>"><?= UI\h($m['measure_code'] . ' — ' . $m['measure_name']) ?></option>
            <?php endforeach; ?>
        </select>
        <select name="criticality" class="form-control" style="max-width:130px;">
            <option value="normal">Normal</option><option value="high">High</option><option value="critical">Critical</option>
        </select>
        <input type="number" step="0.05" min="0" name="weight_l" value="1.00" placeholder="Weight_L" class="form-control" style="max-width:110px;">
        <input type="number" step="0.05" min="0" name="weight_i" value="1.00" placeholder="Weight_I" class="form-control" style="max-width:110px;">
        <button type="submit" class="btn btn-primary">Map Measure</button>
    </form>
</div>
<?php endif; ?>
</div>
<?php render_footer(); ?>
