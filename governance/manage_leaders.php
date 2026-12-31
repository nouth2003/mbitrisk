<?php
require_once(realpath(__DIR__ . '/../includes/renderutils.php'));
render_header_and_sidebar(permissions: ['check_admin' => true]);
require_once(realpath(__DIR__ . '/../includes/functions.php'));
require_once(realpath(__DIR__ . '/../includes/team_integrity.php'));

$success_msg = '';
$error_msg = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!empty($_POST['add_new_team'])) {
        $team_name = trim($_POST['new_team_name'] ?? '');
        $center_id = (int)($_POST['new_team_center_id'] ?? 0);
        if (empty($team_name)) $error_msg = 'Team name required.';
        elseif ($center_id <= 0) $error_msg = 'Center required.';
        else {
            // Reuse the Team integrity service so the create is transactional
            // and writes a Team CRUD audit event.
            $db = db_open();
            try {
                $stmt = $db->prepare("SELECT value FROM team WHERE name = :name LIMIT 1");
                $stmt->bindParam(':name', $team_name);
                $stmt->execute();
                $exists = (bool) $stmt->fetchColumn();
            } finally {
                db_close($db);
            }

            if ($exists) {
                $error_msg = 'Team name exists.';
            } else {
                $result = team_integrity_update_team(0, $team_name, $center_id);
                if ($result['success']) {
                    $success_msg = 'Team created. Use User Scope Management for leaders.';
                } else {
                    $error_msg = 'Error creating team: ' . $result['message'];
                }
            }
        }
    } elseif (!empty($_POST['edit_team'])) {
        $team_id = (int)$_POST['team_id'];
        $team_name = trim($_POST['team_name'] ?? '');
        $center_id = (int)$_POST['center_id'];
        $result = team_integrity_update_team($team_id, $team_name, $center_id);
        if ($result['success']) {
            $success_msg = $result['message'];
        } else {
            $error_msg = $result['message'];
        }
    } elseif (!empty($_POST['delete_team'])) {
        $team_id = (int)$_POST['team_id'];
        $result = team_integrity_delete_team($team_id);
        if ($result['success']) {
            $success_msg = $result['message'];
        } else {
            $error_msg = $result['message'];
        }
    }
}

$db = db_open();
$centers = $db->query("SELECT id, name, prefix FROM centers ORDER BY name ASC")->fetchAll(PDO::FETCH_ASSOC);
foreach ($centers as &$center) {
    $stmt = $db->prepare("SELECT value, name, center_id FROM team WHERE center_id = :center_id ORDER BY name ASC");
    $stmt->bindParam(':center_id', $center['id'], PDO::PARAM_INT);
    $stmt->execute();
    $center['teams'] = $stmt->fetchAll(PDO::FETCH_ASSOC);
}
unset($center);

// Teams without any center (grouped under "Unassigned")
$stmt = $db->prepare("SELECT value, name, center_id FROM team WHERE center_id IS NULL OR center_id = 0 ORDER BY name ASC");
$stmt->execute();
$unassigned_teams = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Flat list of centers (id/name) used by the Add/Edit Team modal
$center_options = $db->query("SELECT id, name FROM centers ORDER BY name")->fetchAll(PDO::FETCH_ASSOC);
db_close($db);
?>
<div class="card">
  <div class="card-header"><h4>Team Management</h4></div>
  <div class="card-body">
    <?php if ($success_msg): ?><div class="alert alert-success"><?= htmlspecialchars($success_msg) ?></div><?php endif; ?>
    <?php if ($error_msg): ?><div class="alert alert-danger"><?= htmlspecialchars($error_msg) ?></div><?php endif; ?>
    <div class="d-flex justify-content-end mb-3">
      <a href="team_audit.php" class="btn btn-outline-secondary me-2">Team Audit Trail</a>
      <button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#teamModal" onclick="openTeamModal()" style="color: white;">Add Team</button>
    </div>
    <table class="table table-bordered table-striped">
      <thead class="table-dark">
        <tr>
          <th style="color: white;">Center</th>
          <th style="color: white;">Prefix</th>
          <th style="color: white;">Teams</th>
          <th style="width:180px; color: white;">Actions</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($centers as $c): ?>
        <tr>
          <td><strong><?= htmlspecialchars($c['name']) ?></strong></td>
          <td>
            <?php if ($c['prefix']): ?>
              <span style="color: #3A3A3A; font-weight: bold;"><?= htmlspecialchars($c['prefix']) ?></span>
            <?php else: ?>
              <span class="text-muted">-</span>
            <?php endif; ?>
          </td>
          <td>
            <?php if (!empty($c['teams'])): ?>
              <ul class="list-unstyled mb-0" style="font-size: 0.85em;">
                <?php foreach ($c['teams'] as $t): ?>
                <li style="padding-left: 15px; position: relative;">
                  <span style="position: absolute; left: 0; color: #3A3A3A;">•</span>
                  <?= htmlspecialchars($t['name']) ?>
                  <span class="ms-2">
                    <button class="btn btn-sm btn-outline-primary btn-xs" onclick="editTeam(<?= $t['value'] ?>, '<?= htmlspecialchars($t['name']) ?>', <?= $t['center_id'] ?>)"><i class="fa fa-edit"></i></button>
                    <button class="btn btn-sm btn-outline-danger btn-xs" onclick="deleteTeam(<?= $t['value'] ?>)"><i class="fa fa-trash"></i></button>
                  </span>
                </li>
                <?php endforeach; ?>
              </ul>
            <?php else: ?>
              <span class="text-muted">-</span>
            <?php endif; ?>
          </td>
          <td>
            <button class="btn btn-sm btn-primary" onclick="addTeamForCenter(<?= $c['id'] ?>)">Add Team</button>
          </td>
        </tr>
        <?php endforeach; ?>
        <?php if (!empty($unassigned_teams)): ?>
        <tr>
          <td><strong>Unassigned</strong></td>
          <td><span class="text-muted">-</span></td>
          <td>
            <ul class="list-unstyled mb-0" style="font-size: 0.85em;">
              <?php foreach ($unassigned_teams as $t): ?>
              <li style="padding-left: 15px; position: relative;">
                <span style="position: absolute; left: 0; color: #3A3A3A;">•</span>
                <?= htmlspecialchars($t['name']) ?>
                <span class="ms-2">
                  <button class="btn btn-sm btn-outline-primary btn-xs" onclick="editTeam(<?= $t['value'] ?>, '<?= htmlspecialchars($t['name']) ?>', <?= $t['center_id'] ?? 0 ?>)"><i class="fa fa-edit"></i></button>
                  <button class="btn btn-sm btn-outline-danger btn-xs" onclick="deleteTeam(<?= $t['value'] ?>)"><i class="fa fa-trash"></i></button>
                </span>
              </li>
              <?php endforeach; ?>
            </ul>
          </td>
          <td></td>
        </tr>
        <?php endif; ?>
        <?php if (empty($centers) && empty($unassigned_teams)): ?>
        <tr>
          <td colspan="4" class="text-center text-muted">No centers found.</td>
        </tr>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>
<div class="modal fade" id="teamModal">
  <div class="modal-dialog">
    <div class="modal-content">
      <div class="modal-header"><h5 id="teamModalTitle" style="color: red;">Add Team</h5></div>
      <div class="modal-body">
        <input type="hidden" id="teamId">
        <input type="text" id="teamName" class="form-control mb-2" placeholder="Team Name">
        <select id="centerId" class="form-select mb-2">
          <?php foreach ($center_options as $c): ?><option value="<?= $c['id'] ?>"><?= htmlspecialchars($c['name']) ?></option><?php endforeach; ?>
        </select>
      </div>
      <div class="modal-footer">
        <button class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
        <button class="btn btn-primary" onclick="saveTeam()">Save</button>
      </div>
    </div>
  </div>
</div>
<form id="teamOpsForm" method="post" action="" style="display:none;">
  <input type="hidden" name="team_id" id="hf_team_id" value="0">
  <input type="hidden" name="team_name" id="hf_team_name">
  <input type="hidden" name="center_id" id="hf_center_id">
  <input type="hidden" name="new_team_name" id="hf_new_team_name">
  <input type="hidden" name="new_team_center_id" id="hf_new_team_center_id">
  <input type="hidden" name="add_new_team" id="hf_add" value="0">
  <input type="hidden" name="edit_team" id="hf_edit" value="0">
  <input type="hidden" name="delete_team" id="hf_delete" value="0">
</form>
<script>
function openTeamModal() { $('#teamModalTitle').text('Add Team'); $('#teamId').val('0'); $('#teamName').val(''); $('#centerId').val(''); $('#teamModal').modal('show'); }
function addTeamForCenter(centerId) { $('#teamModalTitle').text('Add Team'); $('#teamId').val('0'); $('#teamName').val(''); $('#centerId').val(centerId); $('#teamModal').modal('show'); }
function editTeam(id, name, centerId) { $('#teamModalTitle').text('Edit Team'); $('#teamId').val(id); $('#teamName').val(name); $('#centerId').val(centerId); $('#teamModal').modal('show'); }
function saveTeam() {
  const id = $('#teamId').val();
  const name = $('#teamName').val() || '';
  const centerId = $('#centerId').val() || '';
  $('#hf_team_id').val(id);
  $('#hf_team_name').val(name);
  $('#hf_center_id').val(centerId);
  $('#hf_new_team_name').val(name);
  $('#hf_new_team_center_id').val(centerId);
  if (id > 0) {
    $('#hf_add').val('0');
    $('#hf_edit').val('1');
  } else {
    $('#hf_add').val('1');
    $('#hf_edit').val('0');
  }
  $('#hf_delete').val('0');
  $('#teamOpsForm').submit();
}
function deleteTeam(id) { if(confirm('Delete team?')) { $('#hf_team_id').val(id); $('#hf_add').val('0'); $('#hf_edit').val('0'); $('#hf_delete').val('1'); $('#teamOpsForm').submit(); }}
</script>
<?php render_footer(); ?>
