<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

require_once(realpath(__DIR__ . '/require_admin.php'));
require_once(realpath(__DIR__ . '/../includes/renderutils.php'));
require_once(realpath(__DIR__ . '/../includes/approval_rule_engine.php'));

render_header_and_sidebar(['datatables'], permissions: ['check_admin' => true], active_sidebar_menu: 'Configure', active_sidebar_submenu: 'ApprovalRules');

global $lang, $escaper;

if (!approval_rules_table_ready()) {
    echo '<div class="card-body border my-2"><div class="alert alert-warning mb-0">'
        . $escaper->escapeHtml('Approval rule engine tables are not installed. Run the database upgrade.')
        . '</div></div>';
    render_footer();
    exit(0);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['delete_rule_id']) && is_numeric($_POST['delete_rule_id'])) {
        approval_rule_delete((int)$_POST['delete_rule_id']);
        set_alert(true, 'good', $escaper->escapeHtml($lang['Deleted'] ?? 'Rule deleted.'));
        header('Location: approval_rules.php');
        exit(0);
    }

    if (isset($_POST['save_approval_rule'])) {
        $result = approval_rule_save($_POST);
        if (!empty($result['success'])) {
            set_alert(true, 'good', $escaper->escapeHtml($lang['Saved'] ?? 'Approval rule saved.'));
            header('Location: approval_rules.php');
            exit(0);
        }
        set_alert(true, 'bad', $escaper->escapeHtml($result['message'] ?? 'Could not save rule.'));
    }
}

$edit_rule = null;
if (isset($_GET['edit']) && is_numeric($_GET['edit'])) {
    $edit_rule = approval_rule_get_by_id((int)$_GET['edit']);
}

$rules = approval_rule_get_all();
$business_roles = approval_get_all_business_roles();

$db = db_open();
$teams = $db->query('SELECT value AS id, name FROM team ORDER BY name ASC')->fetchAll(PDO::FETCH_ASSOC);
$categories = $db->query('SELECT value AS id, name FROM category ORDER BY name ASC')->fetchAll(PDO::FETCH_ASSOC);
db_close($db);

$edit_levels = $edit_rule['levels'] ?? [['level' => 1, 'business_role_id' => 0]];
$page_title = $lang['ApprovalRules'] ?? 'Approval Rules';
?>
<div class="card-body border my-2">
    <div class="d-flex justify-content-between align-items-center mb-3">
        <div>
            <h4 class="mb-0"><?= $escaper->escapeHtml($page_title) ?></h4>
            <p class="text-muted mb-0"><?= $escaper->escapeHtml($lang['ApprovalRulesHelp'] ?? 'Map approval levels to Business Roles from Business Role Management.') ?></p>
            <p class="text-muted mb-0"><small><a href="business_role_management.php"><?= $escaper->escapeHtml($lang['BusinessRoleManagement'] ?? 'Manage Business Roles') ?></a></small></p>
        </div>
        <button type="button" class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#ruleModal" onclick="resetRuleForm()">
            <i class="fas fa-plus"></i> <?= $escaper->escapeHtml($lang['Add'] ?? 'Add Rule') ?>
        </button>
    </div>

    <div class="table-responsive">
        <table class="table table-striped table-bordered" id="approval_rules_table">
            <thead>
                <tr>
                    <th><?= $escaper->escapeHtml($lang['Name'] ?? 'Name') ?></th>
                    <th><?= $escaper->escapeHtml($lang['ScoreRange'] ?? 'Score Range') ?></th>
                    <th><?= $escaper->escapeHtml($lang['Levels'] ?? 'Levels') ?></th>
                    <th><?= $escaper->escapeHtml($lang['BusinessRoles'] ?? 'Business Roles') ?></th>
                    <th><?= $escaper->escapeHtml($lang['Priority'] ?? 'Priority') ?></th>
                    <th><?= $escaper->escapeHtml($lang['Active'] ?? 'Active') ?></th>
                    <th><?= $escaper->escapeHtml($lang['Actions'] ?? 'Actions') ?></th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($rules as $rule): ?>
                <tr>
                    <td><?= $escaper->escapeHtml((string)$rule['name']) ?></td>
                    <td>
                        <?= $escaper->escapeHtml(($rule['min_risk_score'] ?? '—') . ' – ' . ($rule['max_risk_score'] ?? '—')) ?>
                        <?php if (!empty($rule['team_id'])): ?><br><small class="text-muted">Team #<?= (int)$rule['team_id'] ?></small><?php endif; ?>
                        <?php if (!empty($rule['risk_category'])): ?><br><small class="text-muted">Category #<?= (int)$rule['risk_category'] ?></small><?php endif; ?>
                    </td>
                    <td><?= (int)$rule['required_levels'] ?></td>
                    <td><?= $escaper->escapeHtml((string)($rule['level_labels'] ?? '')) ?></td>
                    <td><?= (int)$rule['priority'] ?></td>
                    <td><?= !empty($rule['is_active']) ? 'Yes' : 'No' ?></td>
                    <td>
                        <a class="btn btn-sm btn-outline-primary" href="approval_rules.php?edit=<?= (int)$rule['id'] ?>">Edit</a>
                        <form method="post" class="d-inline" onsubmit="return confirm('Delete this rule?');">
                            <input type="hidden" name="delete_rule_id" value="<?= (int)$rule['id'] ?>">
                            <button type="submit" class="btn btn-sm btn-outline-danger">Delete</button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<div class="modal fade" id="ruleModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg">
        <div class="modal-content">
            <form method="post" id="approval_rule_form">
                <div class="modal-header">
                    <h5 class="modal-title"><?= $escaper->escapeHtml($lang['ApprovalRule'] ?? 'Approval Rule') ?></h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <input type="hidden" name="save_approval_rule" value="1">
                    <input type="hidden" name="id" id="rule_id" value="<?= $escaper->escapeHtml((string)($edit_rule['id'] ?? '')) ?>">

                    <div class="mb-3">
                        <label class="form-label" for="rule_name">Name *</label>
                        <input class="form-control" id="rule_name" name="name" required value="<?= $escaper->escapeHtml((string)($edit_rule['name'] ?? '')) ?>">
                    </div>

                    <div class="row g-3 mb-3">
                        <div class="col-md-4">
                            <label class="form-label" for="min_risk_score">Min Score</label>
                            <input class="form-control" type="number" step="0.01" id="min_risk_score" name="min_risk_score" value="<?= $escaper->escapeHtml((string)($edit_rule['min_risk_score'] ?? '')) ?>">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label" for="max_risk_score">Max Score</label>
                            <input class="form-control" type="number" step="0.01" id="max_risk_score" name="max_risk_score" value="<?= $escaper->escapeHtml((string)($edit_rule['max_risk_score'] ?? '')) ?>">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label" for="priority">Priority</label>
                            <input class="form-control" type="number" id="priority" name="priority" value="<?= $escaper->escapeHtml((string)($edit_rule['priority'] ?? '0')) ?>">
                        </div>
                    </div>

                    <div class="row g-3 mb-3">
                        <div class="col-md-4">
                            <label class="form-label" for="team_id">Team</label>
                            <select class="form-select" id="team_id" name="team_id">
                                <option value="">Any</option>
                                <?php foreach ($teams as $team): ?>
                                <option value="<?= (int)$team['id'] ?>" <?= (int)($edit_rule['team_id'] ?? 0) === (int)$team['id'] ? 'selected' : '' ?>><?= $escaper->escapeHtml((string)$team['name']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label" for="risk_category">Category</label>
                            <select class="form-select" id="risk_category" name="risk_category">
                                <option value="">Any</option>
                                <?php foreach ($categories as $cat): ?>
                                <option value="<?= (int)$cat['id'] ?>" <?= (int)($edit_rule['risk_category'] ?? 0) === (int)$cat['id'] ? 'selected' : '' ?>><?= $escaper->escapeHtml((string)$cat['name']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label" for="asset_id">Asset ID</label>
                            <input class="form-control" type="number" id="asset_id" name="asset_id" value="<?= $escaper->escapeHtml((string)($edit_rule['asset_id'] ?? '')) ?>">
                        </div>
                    </div>

                    <div class="mb-3">
                        <div class="d-flex justify-content-between align-items-center mb-2">
                            <label class="form-label mb-0">Approval Levels *</label>
                            <button type="button" class="btn btn-sm btn-outline-secondary" onclick="addApprovalLevelRow()">Add Level</button>
                        </div>
                        <div id="approval_levels_container"></div>
                        <template id="approval_level_row_template">
                            <div class="row g-2 mb-2 approval-level-row align-items-end">
                                <div class="col-md-3">
                                    <label class="form-label">Level</label>
                                    <input type="number" class="form-control level-num-input" name="level_num[]" min="1" max="10" required>
                                </div>
                                <div class="col-md-8">
                                    <label class="form-label">Business Role</label>
                                    <select class="form-select business-role-select" name="business_role_id[]" required>
                                        <option value="">— Select role —</option>
                                        <?php foreach ($business_roles as $br): ?>
                                        <option value="<?= (int)$br['id'] ?>"><?= $escaper->escapeHtml((string)$br['role_name']) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="col-md-1">
                                    <button type="button" class="btn btn-outline-danger btn-sm w-100" onclick="removeApprovalLevelRow(this)">&times;</button>
                                </div>
                            </div>
                        </template>
                    </div>

                    <div class="mb-3">
                        <label class="form-label" for="condition_json">Condition JSON (optional)</label>
                        <textarea class="form-control" id="condition_json" name="condition_json" rows="3" placeholder='{"and":[{"field":"score","op":"gte","value":15}]}'><?= $escaper->escapeHtml((string)($edit_rule['condition_json'] ?? '')) ?></textarea>
                    </div>

                    <div class="form-check">
                        <input class="form-check-input" type="checkbox" id="is_active" name="is_active" value="1" <?= !isset($edit_rule['is_active']) || !empty($edit_rule['is_active']) ? 'checked' : '' ?>>
                        <label class="form-check-label" for="is_active">Active</label>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary">Save</button>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
var editLevels = <?= json_encode(array_values($edit_levels), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;

function addApprovalLevelRow(level, roleId) {
    var tpl = document.getElementById('approval_level_row_template');
    var container = document.getElementById('approval_levels_container');
    if (!tpl || !container) return;
    var node = tpl.content.cloneNode(true);
    var levelInput = node.querySelector('.level-num-input');
    var roleSelect = node.querySelector('.business-role-select');
    if (levelInput) levelInput.value = level || (container.querySelectorAll('.approval-level-row').length + 1);
    if (roleSelect && roleId) roleSelect.value = String(roleId);
    container.appendChild(node);
}

function removeApprovalLevelRow(btn) {
    var row = btn.closest('.approval-level-row');
    var container = document.getElementById('approval_levels_container');
    if (row && container && container.querySelectorAll('.approval-level-row').length > 1) {
        row.remove();
    }
}

function resetRuleForm() {
    document.getElementById('rule_id').value = '';
    document.getElementById('rule_name').value = '';
    var container = document.getElementById('approval_levels_container');
    if (container) {
        container.innerHTML = '';
        addApprovalLevelRow(1, '');
    }
}

function initApprovalLevelRows() {
    var container = document.getElementById('approval_levels_container');
    if (!container) return;
    container.innerHTML = '';
    var rows = (editLevels && editLevels.length) ? editLevels : [{level: 1, business_role_id: ''}];
    rows.forEach(function (row) {
        addApprovalLevelRow(row.level, row.business_role_id || '');
    });
}

$(function () {
    initApprovalLevelRows();
    if ($.fn.DataTable) {
        $('#approval_rules_table').DataTable({ serverSide: false, processing: false, pageLength: 25 });
    }
    <?php if ($edit_rule): ?>
    var modal = document.getElementById('ruleModal');
    if (modal && window.bootstrap) {
        window.bootstrap.Modal.getOrCreateInstance(modal).show();
    }
    <?php endif; ?>
});
</script>
<?php
render_footer();
