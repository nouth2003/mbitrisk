<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
* License, v. 2.0. If a copy of the MPL was not distributed with this
* file, You can obtain one at http://mozilla.org/MPL/2.0/. */


    require_once(realpath(__DIR__ . '/require_admin.php'));
// Render the header and sidebar
require_once(realpath(__DIR__ . '/../includes/renderutils.php'));

// Check if user is GLOBAL_ADMIN
require_once(realpath(__DIR__ . '/../includes/middleware.php'));
if (!enforce_rbac_role('GLOBAL_ADMIN')) {
    header("Location: /admin/index.php");
    exit;
}

render_header_and_sidebar(permissions: ['check_admin' => true]);

require_once(realpath(__DIR__ . '/../includes/functions.php'));

global $lang, $escaper;

// Pagination settings
$page = isset($_GET['page']) ? max(1, (int)$_GET['page']) : 1;
$per_page = 50;
$offset = ($page - 1) * $per_page;

// Filter parameters
$filter_user_id = isset($_GET['user_id']) ? (int)$_GET['user_id'] : 0;
$filter_action = isset($_GET['action']) ? $_GET['action'] : '';
filter_result = isset($_GET['result']) ? $_GET['result'] : '';
$filter_date_from = isset($_GET['date_from']) ? $_GET['date_from'] : '';
$filter_date_to = isset($_GET['date_to']) ? $_GET['date_to'] : '';

// Build query
$where_conditions = [];
$params = [];

if ($filter_user_id > 0) {
    $where_conditions[] = "ral.user_id = :user_id";
    $params[':user_id'] = $filter_user_id;
}

if (!empty($filter_action)) {
    $where_conditions[] = "ral.action = :action";
    $params[':action'] = $filter_action;
}

if (!empty($filter_result)) {
    $where_conditions[] = "ral.result = :result";
    $params[':result'] = $filter_result;
}

if (!empty($filter_date_from)) {
    $where_conditions[] = "ral.created_at >= :date_from";
    $params[':date_from'] = $filter_date_from . ' 00:00:00';
}

if (!empty($filter_date_to)) {
    $where_conditions[] = "ral.created_at <= :date_to";
    $params[':date_to'] = $filter_date_to . ' 23:59:59';
}

$where_clause = !empty($where_conditions) ? 'WHERE ' . implode(' AND ', $where_conditions) : '';

// Get total count
$db = db_open();
$count_query = "SELECT COUNT(*) FROM rbac_audit_log ral $where_clause";
$stmt = $db->prepare($count_query);
foreach ($params as $key => $value) {
    $stmt->bindValue($key, $value);
}
$stmt->execute();
$total_count = $stmt->fetchColumn();
$total_pages = ceil($total_count / $per_page);

// Get logs with pagination
$query = "
    SELECT ral.*, u.name as user_name, u.email as user_email
    FROM rbac_audit_log ral
    LEFT JOIN user u ON ral.user_id = u.value
    $where_clause
    ORDER BY ral.created_at DESC
    LIMIT :per_page OFFSET :offset
";
$stmt = $db->prepare($query);
foreach ($params as $key => $value) {
    $stmt->bindValue($key, $value);
}
$stmt->bindValue(':per_page', $per_page, PDO::PARAM_INT);
$stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
$stmt->execute();
$logs = $stmt->fetchAll(PDO::FETCH_ASSOC);
db_close($db);

// Get users for filter dropdown
$db = db_open();
$stmt = $db->prepare("SELECT value, name, email FROM user ORDER BY name ASC");
$stmt->execute();
$users = $stmt->fetchAll(PDO::FETCH_ASSOC);
db_close($db);

// Get actions for filter
$actions = ['role_check', 'scope_check', 'role_add', 'role_remove', 'scope_change'];

// Get results for filter
$results = ['granted', 'denied', 'success', 'failure'];
?>

<div class="row">
    <div class="col-12 mt-2">
        <div class="card">
            <div class="card-header">
                <h4><?= $escaper->escapeHtml($lang['RBACAuditLog'] ?? 'RBAC Audit Log') ?></h4>
            </div>
            <div class="card-body">
                <!-- Filters -->
                <div class="row mb-3">
                    <div class="col-md-2">
                        <label for="user_id">User:</label>
                        <select id="user_id" name="user_id" class="form-select">
                            <option value="">All Users</option>
                            <?php foreach ($users as $user): ?>
                                <option value="<?= (int)$user['value'] ?>" <?= $filter_user_id == $user['value'] ? 'selected' : '' ?>>
                                    <?= $escaper->escapeHtml($user['name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-2">
                        <label for="action">Action:</label>
                        <select id="action" name="action" class="form-select">
                            <option value="">All Actions</option>
                            <?php foreach ($actions as $action): ?>
                                <option value="<?= $escaper->escapeHtml($action) ?>" <?= $filter_action == $action ? 'selected' : '' ?>>
                                    <?= $escaper->escapeHtml(str_replace('_', ' ', ucfirst($action))) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-2">
                        <label for="result">Result:</label>
                        <select id="result" name="result" class="form-select">
                            <option value="">All Results</option>
                            <?php foreach ($results as $result): ?>
                                <option value="<?= $escaper->escapeHtml($result) ?>" <?= $filter_result == $result ? 'selected' : '' ?>>
                                    <?= $escaper->escapeHtml(ucfirst($result)) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-2">
                        <label for="date_from">Date From:</label>
                        <input type="date" id="date_from" name="date_from" class="form-control" value="<?= $escaper->escapeHtml($filter_date_from) ?>">
                    </div>
                    <div class="col-md-2">
                        <label for="date_to">Date To:</label>
                        <input type="date" id="date_to" name="date_to" class="form-control" value="<?= $escaper->escapeHtml($filter_date_to) ?>">
                    </div>
                    <div class="col-md-2">
                        <label>&nbsp;</label>
                        <button type="button" class="btn btn-primary w-100" onclick="applyFilters()">Apply Filters</button>
                    </div>
                </div>

                <!-- Results Info -->
                <div class="row mb-3">
                    <div class="col-md-12">
                        <p class="text-muted">
                            Showing <?= count($logs) ?> of <?= (int)$total_count ?> entries (Page <?= (int)$page ?> of <?= (int)$total_pages ?>)
                        </p>
                    </div>
                </div>

                <!-- Logs Table -->
                <div class="table-responsive">
                    <table class="table table-bordered table-striped">
                        <thead>
                            <tr>
                                <th>ID</th>
                                <th>User</th>
                                <th>Action</th>
                                <th>Result</th>
                                <th>Metadata</th>
                                <th>IP Address</th>
                                <th>Created At</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($logs)): ?>
                                <tr>
                                    <td colspan="7" class="text-center">No logs found</td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($logs as $log): ?>
                                    <tr>
                                        <td><?= (int)$log['id'] ?></td>
                                        <td>
                                            <?= $escaper->escapeHtml($log['user_name'] ?? 'Unknown') ?>
                                            <?php if ($log['user_email']): ?>
                                                <br><small><?= $escaper->escapeHtml($log['user_email']) ?></small>
                                            <?php endif; ?>
                                        </td>
                                        <td><?= $escaper->escapeHtml($log['action']) ?></td>
                                        <td>
                                            <?php if (in_array($log['result'], ['granted', 'success'])): ?>
                                                <span class="badge bg-success"><?= $escaper->escapeHtml(ucfirst($log['result'])) ?></span>
                                            <?php else: ?>
                                                <span class="badge bg-danger"><?= $escaper->escapeHtml(ucfirst($log['result'])) ?></span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <?php if ($log['metadata']): ?>
                                                <pre style="max-height: 100px; overflow-y: auto; font-size: 11px;"><?= $escaper->escapeHtml(json_encode(json_decode($log['metadata']), JSON_PRETTY_PRINT)) ?></pre>
                                            <?php else: ?>
                                                -
                                            <?php endif; ?>
                                        </td>
                                        <td><?= $escaper->escapeHtml($log['ip_address'] ?? '-') ?></td>
                                        <td><?= $escaper->escapeHtml($log['created_at']) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>

                <!-- Pagination -->
                <?php if ($total_pages > 1): ?>
                    <nav>
                        <ul class="pagination">
                            <?php if ($page > 1): ?>
                                <li class="page-item">
                                    <a class="page-link" href="?page=<?= $page - 1 ?>&user_id=<?= $filter_user_id ?>&action=<?= $escaper->escapeHtml($filter_action) ?>&result=<?= $escaper->escapeHtml($filter_result) ?>&date_from=<?= $escaper->escapeHtml($filter_date_from) ?>&date_to=<?= $escaper->escapeHtml($filter_date_to) ?>">Previous</a>
                                </li>
                            <?php endif; ?>
                            <?php for ($i = max(1, $page - 2); $i <= min($total_pages, $page + 2); $i++): ?>
                                <li class="page-item <?= $i == $page ? 'active' : '' ?>">
                                    <a class="page-link" href="?page=<?= $i ?>&user_id=<?= $filter_user_id ?>&action=<?= $escaper->escapeHtml($filter_action) ?>&result=<?= $escaper->escapeHtml($filter_result) ?>&date_from=<?= $escaper->escapeHtml($filter_date_from) ?>&date_to=<?= $escaper->escapeHtml($filter_date_to) ?>"><?= $i ?></a>
                                </li>
                            <?php endfor; ?>
                            <?php if ($page < $total_pages): ?>
                                <li class="page-item">
                                    <a class="page-link" href="?page=<?= $page + 1 ?>&user_id=<?= $filter_user_id ?>&action=<?= $escaper->escapeHtml($filter_action) ?>&result=<?= $escaper->escapeHtml($filter_result) ?>&date_from=<?= $escaper->escapeHtml($filter_date_from) ?>&date_to=<?= $escaper->escapeHtml($filter_date_to) ?>">Next</a>
                                </li>
                            <?php endif; ?>
                        </ul>
                    </nav>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<script>
function applyFilters() {
    const userId = document.getElementById('user_id').value;
    const action = document.getElementById('action').value;
    const result = document.getElementById('result').value;
    const dateFrom = document.getElementById('date_from').value;
    const dateTo = document.getElementById('date_to').value;

    let url = '?';
    const params = [];
    if (userId) params.push('user_id=' + userId);
    if (action) params.push('action=' + action);
    if (result) params.push('result=' + result);
    if (dateFrom) params.push('date_from=' + dateFrom);
    if (dateTo) params.push('date_to=' + dateTo);
    url += params.join('&');

    window.location.href = url;
}
</script>

<?php
require_once(realpath(__DIR__ . '/../includes/footer.php'));
?>
