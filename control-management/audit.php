<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

use CmUi as UI;

$uid = UI\initSession(false);
UI\requirePagePermission($uid, 'cm.reports.cross_center');

$db = db_open();
$otype = trim((string) ($_GET['object_type'] ?? ''));
$oid = (int) ($_GET['object_id'] ?? 0);
$sql = 'SELECT * FROM cm_audit_log WHERE 1=1';
$params = [];
if ($otype !== '') {
    $sql .= ' AND object_type = :ot';
    $params[':ot'] = $otype;
}
if ($oid > 0) {
    $sql .= ' AND object_id = :oid';
    $params[':oid'] = $oid;
}
$sql .= ' ORDER BY id DESC LIMIT 200';
$stmt = $db->prepare($sql);
$stmt->execute($params);
$logs = $stmt->fetchAll(PDO::FETCH_ASSOC);
db_close($db);

render_header_and_sidebar([], []);
UI\renderTopNav('audit', $uid);
?>
<h3>Immutable Control Management Audit Log (<code>cm_audit_log</code>)</h3>
<div class="cm-card">
    <p class="text-muted">Protected by MariaDB <code>BEFORE UPDATE</code> and <code>BEFORE DELETE</code> deny triggers (<code>CC-05</code>: Online 2 years + Cold Archive &ge; 5 years). Read-only for <code>AUDITOR</code>.</p>
    <table class="table table-bordered table-sm">
        <thead>
            <tr><th>ID</th><th>Timestamp</th><th>Operation ID</th><th>Object</th><th>Action</th><th>Actor</th><th>Before / After</th></tr>
        </thead>
        <tbody>
        <?php foreach ($logs as $l): ?>
            <tr>
                <td><?= (int) $l['id'] ?></td>
                <td><?= UI\h($l['created_at']) ?></td>
                <td><code><?= UI\h(substr((string) $l['operation_id'], 0, 8)) ?></code></td>
                <td><?= UI\h($l['object_type'] . ' #' . $l['object_id']) ?></td>
                <td><strong><?= UI\h($l['action']) ?></strong></td>
                <td>User #<?= (int) $l['actor_user_id'] ?></td>
                <td style="max-width:360px; word-break:break-word; overflow-wrap:anywhere;"><small><code><?= UI\h(substr((string) ($l['after_json'] ?? ''), 0, 140)) ?></code></small></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>
</div>
<?php render_footer(); ?>
