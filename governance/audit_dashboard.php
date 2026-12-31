<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * Audit Dashboard
 * 
 * Provides visibility into audit logs and security events
 * ISO 27001 compliant audit trail viewer
 */

// Render the header and sidebar
require_once(realpath(__DIR__ . '/../includes/renderutils.php'));
render_header_and_sidebar([], ['check_governance' => true]);

// Check RBAC - GLOBAL_ADMIN or CENTER_DIRECTOR required
// Also allow original admin users
$db = db_open();
$stmt = $db->prepare("
    SELECT role FROM rbac_assignments 
    WHERE user_id = :user_id 
    AND role IN ('GLOBAL_ADMIN', 'CENTER_DIRECTOR') 
    LIMIT 1
");
$stmt->bindParam(':user_id', $_SESSION['uid'], PDO::PARAM_INT);
$stmt->execute();
$has_rbac_access = $stmt->fetch() !== false;

// Check if user is original admin
$stmt = $db->prepare("SELECT admin FROM user WHERE value = :user_id");
$stmt->bindParam(':user_id', $_SESSION['uid'], PDO::PARAM_INT);
$stmt->execute();
$user_data = $stmt->fetch(PDO::FETCH_ASSOC);
$is_admin = $user_data && $user_data['admin'] == 1;

if (!$has_rbac_access && !$is_admin) {
    echo "<div class='alert alert-danger'>Access Denied. Required: GLOBAL_ADMIN, CENTER_DIRECTOR, or Admin role.</div>";
    render_footer();
    exit;
}

// Get summary statistics
// Total logs
$stmt = $db->prepare("SELECT COUNT(*) as count FROM audit_log");
$stmt->execute();
$total_logs = $stmt->fetch(PDO::FETCH_ASSOC)['count'];

// Logs today
$stmt = $db->prepare("SELECT COUNT(*) as count FROM audit_log WHERE DATE(timestamp) = CURDATE()");
$stmt->execute();
$logs_today = $stmt->fetch(PDO::FETCH_ASSOC)['count'];

// Top users (most actions in last 30 days)
$stmt = $db->prepare("
    SELECT u.name, u.value as user_id, COUNT(*) as action_count
    FROM audit_log al
    JOIN user u ON al.user_id = u.value
    WHERE al.timestamp >= DATE_SUB(NOW(), INTERVAL 30 DAY)
    GROUP BY al.user_id, u.name, u.value
    ORDER BY action_count DESC
    LIMIT 10
");
$stmt->execute();
$top_users = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Recent activities (last 50)
$stmt = $db->prepare("
    SELECT al.*, u.name as user_name
    FROM audit_log al
    LEFT JOIN user u ON al.user_id = u.value
    ORDER BY al.timestamp DESC
    LIMIT 50
");
$stmt->execute();
$recent_activities = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Anomaly logs
$stmt = $db->prepare("
    SELECT al.*, u.name as user_name
    FROM audit_log al
    LEFT JOIN user u ON al.user_id = u.value
    WHERE al.log_type LIKE 'ANOMALY_%'
    ORDER BY al.timestamp DESC
    LIMIT 20
");
$stmt->execute();
$anomaly_logs = $stmt->fetchAll(PDO::FETCH_ASSOC);

db_close($db);
?>

<div class="container-fluid">
    <div class="row">
        <div class="col-12">
            <h2><i class="fas fa-shield-alt"></i> Audit Dashboard</h2>
            <p class="text-muted">ISO 27001 compliant audit trail viewer</p>
        </div>
    </div>

    <!-- Summary Statistics -->
    <div class="row mb-4">
        <div class="col-md-3">
            <div class="card">
                <div class="card-body">
                    <h5 class="card-title text-muted">Total Audit Logs</h5>
                    <h3 class="card-text text-primary"><?php echo number_format($total_logs); ?></h3>
                </div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="card">
                <div class="card-body">
                    <h5 class="card-title text-muted">Logs Today</h5>
                    <h3 class="card-text text-success"><?php echo number_format($logs_today); ?></h3>
                </div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="card">
                <div class="card-body">
                    <h5 class="card-title text-muted">Anomalies Detected</h5>
                    <h3 class="card-text text-danger"><?php echo count($anomaly_logs); ?></h3>
                </div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="card">
                <div class="card-body">
                    <h5 class="card-title text-muted">Active Users (30d)</h5>
                    <h3 class="card-text text-info"><?php echo count($top_users); ?></h3>
                </div>
            </div>
        </div>
    </div>

    <!-- Anomaly Section -->
    <?php if (count($anomaly_logs) > 0): ?>
    <div class="row mb-4">
        <div class="col-12">
            <div class="card border-warning">
                <div class="card-header bg-warning text-dark">
                    <h5 class="mb-0"><i class="fas fa-exclamation-triangle"></i> Recent Anomalies</h5>
                </div>
                <div class="card-body">
                    <div class="table-responsive">
                        <table class="table table-striped">
                            <thead>
                                <tr>
                                    <th>Timestamp</th>
                                    <th>User</th>
                                    <th>Type</th>
                                    <th>Details</th>
                                    <th>IP Address</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($anomaly_logs as $log): ?>
                                <tr class="table-warning">
                                    <td><?php echo htmlspecialchars($log['timestamp']); ?></td>
                                    <td><?php echo htmlspecialchars($log['user_name'] ?? 'Unknown'); ?></td>
                                    <td><span class="badge badge-danger"><?php echo htmlspecialchars($log['log_type']); ?></span></td>
                                    <td><?php echo htmlspecialchars($log['message']); ?></td>
                                    <td><?php echo htmlspecialchars($log['ip_address'] ?? 'N/A'); ?></td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <!-- Top Users -->
    <div class="row mb-4">
        <div class="col-12">
            <div class="card">
                <div class="card-header">
                    <h5 class="mb-0"><i class="fas fa-users"></i> Top Active Users (Last 30 Days)</h5>
                </div>
                <div class="card-body">
                    <div class="table-responsive">
                        <table class="table table-striped">
                            <thead>
                                <tr>
                                    <th>User</th>
                                    <th>Actions Count</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($top_users as $user): ?>
                                <tr>
                                    <td><?php echo htmlspecialchars($user['name']); ?></td>
                                    <td><?php echo number_format($user['action_count']); ?></td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Recent Activities -->
    <div class="row">
        <div class="col-12">
            <div class="card">
                <div class="card-header">
                    <h5 class="mb-0"><i class="fas fa-list"></i> Recent Activities (Last 50)</h5>
                </div>
                <div class="card-body">
                    <div class="table-responsive">
                        <table class="table table-striped">
                            <thead>
                                <tr>
                                    <th>Timestamp</th>
                                    <th>User</th>
                                    <th>Action Type</th>
                                    <th>Details</th>
                                    <th>IP Address</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($recent_activities as $log): ?>
                                <tr class="<?php echo strpos($log['log_type'], 'ANOMALY_') === 0 ? 'table-warning' : ''; ?>">
                                    <td><?php echo htmlspecialchars($log['timestamp']); ?></td>
                                    <td><?php echo htmlspecialchars($log['user_name'] ?? 'Unknown'); ?></td>
                                    <td>
                                        <span class="badge <?php echo strpos($log['log_type'], 'ANOMALY_') === 0 ? 'badge-danger' : 'badge-success'; ?>">
                                            <?php echo htmlspecialchars($log['log_type']); ?>
                                        </span>
                                    </td>
                                    <td><?php echo htmlspecialchars($log['message']); ?></td>
                                    <td><?php echo htmlspecialchars($log['ip_address'] ?? 'N/A'); ?></td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<?php
render_footer();
?>
