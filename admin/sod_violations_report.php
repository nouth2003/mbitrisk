<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

require_once realpath(__DIR__ . '/require_admin.php');
require_once realpath(__DIR__ . '/../includes/renderutils.php');
require_once realpath(__DIR__ . '/../includes/rbac_sod.php');

if (!defined('IN_SIMPLERISK')) {
    define('IN_SIMPLERISK', true);
}
if (file_exists(realpath(__DIR__ . '/../includes/csrf.php'))) {
    require_once realpath(__DIR__ . '/../includes/csrf.php');
}

render_header_and_sidebar(
    permissions: ['check_admin' => true],
    active_sidebar_menu: 'SystemAdmin',
    active_sidebar_submenu: 'SoDViolationsReport',
    breadcrumb_title_key: 'SoDViolationsReport'
);

global $escaper;

$violations = rbac_detect_sod_violations(null);
rbac_sod_remediation_sync_detected($violations);
$rem_map = rbac_sod_remediation_fetch_map();
$stats = rbac_sod_remediation_dashboard_stats($violations);
$mode = rbac_sod_get_mode();
$baseline_exists = rbac_sod_table_exists('rbac_sod_baseline');
$remediation_enabled = rbac_sod_table_exists('rbac_sod_remediation');
$sod_conflict_pairs = rbac_sod_load_conflict_pairs();
$recent_sod_logs = rbac_sod_fetch_recent_violation_logs(25);
$all_remediations = array_values($rem_map);

$scanned_user_count = 0;
try {
    $db = db_open();
    $scanned_user_count = (int) $db->query(
        'SELECT COUNT(DISTINCT user_id) FROM role_scopes WHERE user_id > 0'
    )->fetchColumn();
    db_close($db);
} catch (Throwable $e) {
    $scanned_user_count = 0;
}

$violation_user_ids = array_unique(array_map(static fn ($v) => (int) $v['user_id'], $violations));
$users_near_conflict = [];
foreach (array_slice($violation_user_ids, 0, 5) as $uid) {
    $users_near_conflict[$uid] = rbac_sod_get_user_role_slugs($uid);
}
if ($violations === [] && $scanned_user_count > 0) {
    try {
        $db = db_open();
        $stmt = $db->query(
            'SELECT DISTINCT rs.user_id FROM role_scopes rs
             INNER JOIN roles r ON r.id = rs.role_id
             WHERE rs.user_id > 0
               AND r.slug IN (
                   \'RISK_MANAGER\', \'TEAM_LEAD\', \'RISK_COORDINATOR\',
                   \'CENTER_DIRECTOR\', \'RISK_SUPERVISOR\'
               )
             LIMIT 10'
        );
        foreach ($stmt ? $stmt->fetchAll(PDO::FETCH_COLUMN) : [] as $uid) {
            $uid = (int) $uid;
            $users_near_conflict[$uid] = rbac_sod_get_user_role_slugs($uid);
        }
        db_close($db);
    } catch (Throwable $e) {
        // ignore
    }
}

$admin_users = [];
$db = db_open();
$stmt = $db->query('SELECT value, name FROM user WHERE enabled = 1 ORDER BY name ASC');
$admin_users = $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
db_close($db);

$csrf_token = function_exists('generate_csrf_token') ? generate_csrf_token() : '';

$mode_badges = [
    'OFF' => 'bg-secondary',
    'SOFT' => 'bg-warning text-dark',
    'GRADUAL' => 'bg-info text-dark',
    'HARD' => 'bg-danger',
];
$mode_badge_class = $mode_badges[$mode] ?? 'bg-secondary';

$status_badges = [
    'OPEN' => 'bg-danger',
    'ACCEPTED_RISK' => 'bg-warning text-dark',
    'IN_PROGRESS' => 'bg-primary',
    'RESOLVED' => 'bg-success',
];
?>

<div class="row">
    <div class="col-12 mt-2">
        <div class="row mb-3" id="sodRemediationDashboard">
            <div class="col-md-2 col-6">
                <div class="card border-primary">
                    <div class="card-body text-center py-2">
                        <h6 class="text-muted mb-1 small">Active violations</h6>
                        <h3 class="mb-0" id="statTotal"><?= (int) $stats['total_violations'] ?></h3>
                    </div>
                </div>
            </div>
            <div class="col-md-2 col-6">
                <div class="card border-danger">
                    <div class="card-body text-center py-2">
                        <h6 class="text-muted mb-1 small">HIGH open</h6>
                        <h3 class="mb-0 text-danger" id="statHighOpen"><?= (int) $stats['high_open'] ?></h3>
                    </div>
                </div>
            </div>
            <div class="col-md-2 col-6">
                <div class="card border-warning">
                    <div class="card-body text-center py-2">
                        <h6 class="text-muted mb-1 small">Overdue (active)</h6>
                        <h3 class="mb-0 text-warning" id="statOverdue"><?= (int) $stats['overdue'] ?></h3>
                    </div>
                </div>
            </div>
            <div class="col-md-2 col-6">
                <div class="card border-danger">
                    <div class="card-body text-center py-2">
                        <h6 class="text-muted mb-1 small">Overdue HIGH</h6>
                        <h3 class="mb-0 text-danger" id="statOverdueHigh"><?= (int) ($stats['overdue_high'] ?? 0) ?></h3>
                    </div>
                </div>
            </div>
            <div class="col-md-2 col-6">
                <div class="card border-dark">
                    <div class="card-body text-center py-2">
                        <h6 class="text-muted mb-1 small">Overdue total</h6>
                        <h3 class="mb-0" id="statOverdueTotal"><?= (int) ($stats['overdue_total'] ?? 0) ?></h3>
                    </div>
                </div>
            </div>
            <div class="col-md-2 col-6">
                <div class="card border-info">
                    <div class="card-body text-center py-2">
                        <h6 class="text-muted mb-1 small">Escalated</h6>
                        <h3 class="mb-0 text-info" id="statEscalated"><?= (int) ($stats['escalated_total'] ?? 0) ?></h3>
                    </div>
                </div>
            </div>
        </div>
        <p class="text-muted small mb-3">
            SLA: HIGH <?= (int) (defined('RBAC_SOD_SLA_DAYS_HIGH') ? RBAC_SOD_SLA_DAYS_HIGH : 7) ?> days,
            LOW <?= (int) (defined('RBAC_SOD_SLA_DAYS_LOW') ? RBAC_SOD_SLA_DAYS_LOW : 30) ?> days.
            Escalation: +3d → TEAM_LEAD, +7d → CENTER_DIRECTOR, +14d → GLOBAL_ADMIN (auto owner).
            Reassigned: <span id="statReassigned"><?= (int) ($stats['reassigned_count'] ?? 0) ?></span>
            · L1=<span id="statEscL1"><?= (int) (($stats['escalated_items_by_level'] ?? [])['1'] ?? 0) ?></span>
            · L2=<span id="statEscL2"><?= (int) (($stats['escalated_items_by_level'] ?? [])['2'] ?? 0) ?></span>
            · L3=<span id="statEscL3"><?= (int) (($stats['escalated_items_by_level'] ?? [])['3'] ?? 0) ?></span>
        </p>

        <div class="card">
            <div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
                <h4 class="mb-0">Segregation of Duties (SoD) Audit &amp; Remediation</h4>
                <div class="d-flex gap-2 align-items-center">
                    <span class="badge <?= $escaper->escapeHtmlAttr($mode_badge_class) ?>">
                        Mode: <?= $escaper->escapeHtml($mode) ?>
                    </span>
                    <?php if ($baseline_exists): ?>
                    <span class="badge bg-light text-dark border">Baseline table present</span>
                    <?php endif; ?>
                    <?php if (!$remediation_enabled): ?>
                    <span class="badge bg-warning text-dark">Run migration 012 for remediation</span>
                    <?php endif; ?>
                </div>
            </div>
            <div class="card-body">
                <p class="text-muted">
                    Track and remediate SoD conflicts. HIGH violations auto-create remediation records.
                    RESOLVED items are not counted as active. Violation logs are never deleted.
                </p>

                <?php if ($violations === []): ?>
                    <div class="alert alert-success">
                        <strong>Không có vi phạm SoD</strong> trên các phân quyền hiện tại
                        (<?= (int) $scanned_user_count ?> user có assignment đã quét).
                        Đây là trạng thái bình thường nếu chưa gán các cặp vai trò xung đột bên dưới.
                    </div>

                    <h5 class="mt-3">Ma trận SoD đang áp dụng</h5>
                    <div class="table-responsive mb-3">
                        <table class="table table-sm table-bordered">
                            <thead><tr><th>Vai trò A</th><th>Vai trò B</th><th>Mô tả</th></tr></thead>
                            <tbody>
                                <?php foreach ($sod_conflict_pairs as $key => $desc):
                                    [$pa, $pb] = explode('|', $key, 2);
                                    ?>
                                <tr>
                                    <td><code><?= $escaper->escapeHtml($pa) ?></code></td>
                                    <td><code><?= $escaper->escapeHtml($pb) ?></code></td>
                                    <td><?= $escaper->escapeHtml($desc) ?></td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <p class="text-muted small">
                        Ví dụ: user có <code>CENTER_DIRECTOR</code> + <code>TEAM_LEAD</code> <strong>không</strong> bị coi là vi phạm.
                        Vi phạm khi cùng user có ví dụ <code>RISK_MANAGER</code> + <code>TEAM_LEAD</code>.
                        <a href="access_control_management.php">Gán vai trò (RBAC)</a>
                        · <a href="user_scope_management.php">User scope management</a>
                    </p>

                    <?php if ($users_near_conflict !== []): ?>
                    <h5>User có vai trò “nhạy cảm” SoD (chưa vi phạm)</h5>
                    <ul class="list-group mb-3">
                        <?php foreach ($users_near_conflict as $uid => $role_slugs): ?>
                        <li class="list-group-item d-flex justify-content-between">
                            <span>User <a href="user_scope_management.php"><?= (int) $uid ?></a></span>
                            <code class="small"><?= $escaper->escapeHtml(implode(', ', $role_slugs)) ?></code>
                        </li>
                        <?php endforeach; ?>
                    </ul>
                    <?php endif; ?>

                    <?php if ($recent_sod_logs !== []): ?>
                    <h5>Nhật ký SoD gần đây</h5>
                    <div class="table-responsive mb-3">
                        <table class="table table-sm table-striped table-bordered">
                            <thead>
                                <tr>
                                    <th>Thời gian</th><th>User</th><th>Cặp</th><th>Action</th><th>Blocked</th><th>Message</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($recent_sod_logs as $log): ?>
                                <tr>
                                    <td class="small"><?= $escaper->escapeHtml((string) ($log['created_at'] ?? '')) ?></td>
                                    <td><?= (int) ($log['user_id'] ?? 0) ?></td>
                                    <td><code><?= $escaper->escapeHtml($log['role_1'] . ' + ' . $log['role_2']) ?></code></td>
                                    <td><?= $escaper->escapeHtml((string) ($log['action'] ?? '')) ?></td>
                                    <td><?= !empty($log['enforced']) ? 'Yes' : 'No' ?></td>
                                    <td class="small"><?= $escaper->escapeHtml((string) ($log['message'] ?? '')) ?></td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <?php endif; ?>

                    <?php if ($all_remediations !== []): ?>
                    <h5>Bản ghi remediation (không còn xung đột hiện tại)</h5>
                    <div class="table-responsive mb-0">
                        <table class="table table-sm table-bordered">
                            <thead>
                                <tr><th>ID</th><th>User</th><th>Cặp</th><th>Status</th><th>Due</th><th>Escalation</th></tr>
                            </thead>
                            <tbody>
                                <?php foreach ($all_remediations as $rem): ?>
                                <tr>
                                    <td><?= (int) ($rem['id'] ?? 0) ?></td>
                                    <td><?= (int) ($rem['user_id'] ?? 0) ?></td>
                                    <td><code><?= $escaper->escapeHtml(($rem['role_1'] ?? '') . ' + ' . ($rem['role_2'] ?? '')) ?></code></td>
                                    <td><?= $escaper->escapeHtml((string) ($rem['status'] ?? '')) ?></td>
                                    <td><?= $escaper->escapeHtml((string) ($rem['due_date'] ?? '')) ?></td>
                                    <td>L<?= (int) ($rem['escalation_level'] ?? 0) ?></td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <?php endif; ?>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-striped table-bordered" id="sodViolationsTable">
                            <thead>
                                <tr>
                                    <th>User ID</th>
                                    <th>Conflict</th>
                                    <th>Classification</th>
                                    <th>Severity</th>
                                    <th>Remediation status</th>
                                    <th>Owner</th>
                                    <th>Due date</th>
                                    <th>SLA</th>
                                    <th>Escalation</th>
                                    <th>Note</th>
                                    <th>Actions</th>
                                    <th>Description</th>
                                    <th>Current roles</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php
                                $by_user = [];
                                foreach ($violations as $v) {
                                    $by_user[(int) $v['user_id']][] = $v;
                                }
                                foreach ($by_user as $uid => $rows):
                                    $roles = rbac_sod_get_user_role_slugs($uid);
                                    ?>
                                    <?php foreach ($rows as $idx => $v):
                                        $is_baseline = (bool) ($v['is_baseline'] ?? false);
                                        $severity = $v['severity'] ?? ($is_baseline ? 'LOW' : 'HIGH');
                                        $rem_key = rbac_sod_remediation_pair_key(
                                            $uid,
                                            (string) $v['role_1'],
                                            (string) $v['role_2']
                                        );
                                        $rem = $rem_map[$rem_key] ?? null;
                                        $rem_status = $rem['status'] ?? ($severity === 'HIGH' ? 'OPEN' : '—');
                                        $is_resolved = $rem_status === 'RESOLVED';
                                        $row_class = $is_resolved ? 'table-secondary' : ($is_baseline ? '' : 'table-warning');
                                        $rem_id = (int) ($rem['id'] ?? 0);
                                        $is_overdue = $rem !== null && ($rem['is_overdue'] ?? false);
                                        $esc_level = (int) ($rem['escalation_level'] ?? 0);
                                        $esc_label = $rem['escalation_label'] ?? rbac_sod_remediation_escalation_label($esc_level);
                                        $days_past = (int) ($rem['days_past_due'] ?? 0);
                                        $owner_escalated = (bool) ($rem['owner_escalated'] ?? false);
                                        $esc_owner_name = (string) ($rem['escalation_owner_name'] ?? '');
                                        $esc_owner_id = (int) ($rem['escalation_owner_user_id'] ?? 0);
                                        ?>
                                    <tr class="<?= $escaper->escapeHtmlAttr($row_class) ?>"
                                        data-remediation-id="<?= $rem_id ?>"
                                        data-active="<?= $is_resolved ? '0' : '1' ?>">
                                        <?php if ($idx === 0): ?>
                                        <td rowspan="<?= count($rows) ?>">
                                            <a href="user_scope_management.php"><?= (int) $uid ?></a>
                                        </td>
                                        <?php endif; ?>
                                        <td>
                                            <span class="badge bg-danger"><?= $escaper->escapeHtml($v['role_1']) ?></span>
                                            ↔
                                            <span class="badge bg-danger"><?= $escaper->escapeHtml($v['role_2']) ?></span>
                                        </td>
                                        <td>
                                            <?php if ($is_baseline): ?>
                                            <span class="badge bg-success">✅ Baseline Conflict (LOW)</span>
                                            <?php else: ?>
                                            <span class="badge bg-danger">❌ New Violation (HIGH)</span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <span class="badge <?= $severity === 'LOW' ? 'bg-secondary' : 'bg-danger' ?>">
                                                <?= $escaper->escapeHtml($severity) ?>
                                            </span>
                                        </td>
                                        <td class="rem-status-cell">
                                            <?php if ($severity === 'HIGH' && $remediation_enabled): ?>
                                            <select class="form-select form-select-sm rem-status" <?= $rem_id <= 0 ? 'disabled' : '' ?>>
                                                <?php foreach (RBAC_SOD_REMEDIATION_STATUSES as $st): ?>
                                                <option value="<?= $escaper->escapeHtmlAttr($st) ?>" <?= $rem_status === $st ? 'selected' : '' ?>>
                                                    <?= $escaper->escapeHtml($st) ?>
                                                </option>
                                                <?php endforeach; ?>
                                            </select>
                                            <?php if ($is_resolved): ?>
                                            <small class="text-muted d-block">Not active</small>
                                            <?php endif; ?>
                                            <?php else: ?>
                                            <span class="text-muted">—</span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <?php if ($severity === 'HIGH' && $remediation_enabled && $rem_id > 0): ?>
                                            <select class="form-select form-select-sm rem-owner">
                                                <option value="">Unassigned</option>
                                                <?php foreach ($admin_users as $au): ?>
                                                <option value="<?= (int) $au['value'] ?>"
                                                    <?= (int) ($rem['owner_user_id'] ?? 0) === (int) $au['value'] ? 'selected' : '' ?>>
                                                    <?= $escaper->escapeHtml($au['name']) ?>
                                                </option>
                                                <?php endforeach; ?>
                                            </select>
                                            <?php if ($owner_escalated): ?>
                                            <span class="badge bg-info mt-1">Escalated</span>
                                            <?php endif; ?>
                                            <?php if ($esc_owner_id > 0 && !$owner_escalated): ?>
                                            <small class="text-muted d-block">Target: <?= $escaper->escapeHtml($esc_owner_name) ?> (L<?= $esc_level ?>)</small>
                                            <?php elseif ($esc_owner_id > 0 && $owner_escalated): ?>
                                            <small class="text-muted d-block">Escalated owner: <?= $escaper->escapeHtml($esc_owner_name) ?></small>
                                            <?php endif; ?>
                                            <?php else: ?>
                                            —
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <?php if ($severity === 'HIGH' && $remediation_enabled && $rem_id > 0): ?>
                                            <input type="date" class="form-control form-control-sm rem-due"
                                                   value="<?= $escaper->escapeHtmlAttr((string) ($rem['due_date'] ?? '')) ?>">
                                            <?php if ($is_overdue): ?>
                                            <span class="badge bg-danger mt-1">Overdue</span>
                                            <?php endif; ?>
                                            <?php else: ?>
                                            —
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <?php if ($rem_id > 0 && !$is_resolved): ?>
                                            <?php if ($is_overdue): ?>
                                            <span class="badge bg-danger"><?= (int) $days_past ?>d past due</span>
                                            <?php else: ?>
                                            <span class="badge bg-success">On track</span>
                                            <?php endif; ?>
                                            <?php else: ?>
                                            —
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <?php if ($rem_id > 0 && $esc_level > 0): ?>
                                            <span class="badge bg-<?= $esc_level >= 3 ? 'danger' : ($esc_level >= 2 ? 'warning text-dark' : 'info') ?>">
                                                L<?= $esc_level ?> — <?= $escaper->escapeHtml($esc_label) ?>
                                            </span>
                                            <?php elseif ($rem_id > 0 && $is_overdue): ?>
                                            <span class="text-muted small">L0 — pending</span>
                                            <?php else: ?>
                                            <span class="text-muted">—</span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <?php if ($severity === 'HIGH' && $remediation_enabled && $rem_id > 0): ?>
                                            <input type="text" class="form-control form-control-sm rem-note"
                                                   placeholder="Resolution note"
                                                   value="<?= $escaper->escapeHtmlAttr((string) ($rem['resolution_note'] ?? '')) ?>">
                                            <?php else: ?>
                                            —
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <?php if ($rem_id > 0): ?>
                                            <button type="button" class="btn btn-sm btn-primary btn-save-remediation">Save</button>
                                            <?php endif; ?>
                                        </td>
                                        <td><?= $escaper->escapeHtml($v['description']) ?></td>
                                        <?php if ($idx === 0): ?>
                                        <td rowspan="<?= count($rows) ?>">
                                            <?= $escaper->escapeHtml(implode(', ', $roles)) ?>
                                        </td>
                                        <?php endif; ?>
                                    </tr>
                                    <?php endforeach; ?>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<script>
const sodCsrfToken = <?= json_encode($csrf_token) ?>;

function refreshSodStats() {
    $.getJSON('../api/get_sod_remediation_stats.php', function(res) {
        if (!res.success || !res.stats) return;
        const s = res.stats;
        $('#statTotal').text(s.total_violations);
        $('#statHighOpen').text(s.high_open);
        $('#statOverdue').text(s.overdue);
        $('#statOverdueHigh').text(s.overdue_high ?? 0);
        $('#statOverdueTotal').text(s.overdue_total ?? 0);
        $('#statEscalated').text(s.escalated_total ?? 0);
        $('#statReassigned').text(s.reassigned_count ?? 0);
        const byLvl = s.escalated_items_by_level || {};
        $('#statEscL1').text(byLvl['1'] ?? 0);
        $('#statEscL2').text(byLvl['2'] ?? 0);
        $('#statEscL3').text(byLvl['3'] ?? 0);
    });
}

$('#sodViolationsTable').on('click', '.btn-save-remediation', function() {
    const $row = $(this).closest('tr');
    const id = parseInt($row.data('remediation-id'), 10);
    if (!id) return;

    const payload = {
        remediation_id: id,
        status: $row.find('.rem-status').val(),
        owner_user_id: $row.find('.rem-owner').val() || '',
        due_date: $row.find('.rem-due').val() || '',
        resolution_note: $row.find('.rem-note').val() || '',
        csrf_token: sodCsrfToken
    };

    $.ajax({
        url: '../api/update_sod_remediation.php',
        method: 'POST',
        data: payload,
        dataType: 'json',
        success: function(res) {
            if (!res.success) {
                alert(res.message || 'Update failed');
                return;
            }
            const st = res.remediation && res.remediation.status;
            if (st === 'RESOLVED') {
                $row.addClass('table-secondary').removeClass('table-warning').attr('data-active', '0');
                $row.find('.rem-status-cell small').remove();
                $row.find('.rem-status-cell').append('<small class="text-muted d-block">Not active</small>');
            } else {
                $row.removeClass('table-secondary').attr('data-active', '1');
                $row.find('.rem-status-cell small').remove();
            }
            refreshSodStats();
        },
        error: function(xhr) {
            const msg = xhr.responseJSON && xhr.responseJSON.message ? xhr.responseJSON.message : 'Update failed';
            alert(msg);
        }
    });
});
</script>

<?php render_footer(); ?>
