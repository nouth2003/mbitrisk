<?php
require_once(realpath(__DIR__ . '/../includes/renderutils.php'));
render_header_and_sidebar(permissions: ['check_admin' => true]);

global $escaper;

$error = '';
$rows = [];

try {
    require_once(realpath(__DIR__ . '/../includes/functions.php'));
    $db = db_open();

    $stmt = $db->prepare("
        SELECT c.id AS value, c.name, a.user_id AS center_director_user_id,
               u.value AS user_value, u.name AS user_name, u.username AS user_username, u.enabled AS user_enabled
        FROM centers c
        LEFT JOIN rbac_assignments a ON c.id = a.center_id
            AND a.role = 'CENTER_DIRECTOR' AND a.scope_type = 'CENTER' AND a.team_id IS NULL
        LEFT JOIN user u ON a.user_id = u.value
        ORDER BY c.name ASC
    ");
    $stmt->execute();
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    db_close($db);
} catch (Exception $e) {
    $error = $e->getMessage();
}
?>

<div class="row">
  <div class="col-12 mt-2">
    <h4>Center Director Check</h4>

    <?php if ($error): ?>
      <div class="alert alert-danger" role="alert"><?= $escaper->escapeHtml($error) ?></div>
    <?php endif; ?>

    <div class="card">
      <div class="card-body p-0">
        <table class="table table-sm mb-0">
          <thead>
            <tr>
              <th>Center ID</th>
              <th>Center</th>
              <th>director (rbac user_id)</th>
              <th>Joined user.value</th>
              <th>Joined user.name</th>
              <th>Joined user.username</th>
              <th>Joined user.enabled</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($rows as $r): ?>
              <tr>
                <td><?= (int)$r['value'] ?></td>
                <td><?= $escaper->escapeHtml($r['name']) ?></td>
                <td><?= $r['center_director_user_id'] === null ? 'NULL' : (int)$r['center_director_user_id'] ?></td>
                <td><?= $r['user_value'] === null ? 'NULL' : (int)$r['user_value'] ?></td>
                <td><?= $escaper->escapeHtml($r['user_name'] ?? '') ?></td>
                <td><?= $escaper->escapeHtml($r['user_username'] ?? '') ?></td>
                <td><?= $r['user_enabled'] === null ? 'NULL' : (int)$r['user_enabled'] ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>
  </div>
</div>

<?php render_footer(); ?>
