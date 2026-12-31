<?php
require_once(realpath(__DIR__ . '/../includes/renderutils.php'));
render_header_and_sidebar(permissions: ['check_admin' => true]);

require_once(realpath(__DIR__ . '/../includes/review_cycles.php'));
require_once(realpath(__DIR__ . '/../includes/review_cycle_retention.php'));

function p1_delete_csrf_field(): string {
    if (!function_exists('generate_csrf_token')) {
        return '';
    }
    return '<input type="hidden" name="csrf_token" value="' . htmlspecialchars(generate_csrf_token(), ENT_QUOTES, 'UTF-8') . '">';
}

function p1_delete_csrf_valid(): bool {
    return function_exists('validate_csrf_token') && validate_csrf_token();
}

global $escaper;

$confirmation_required = 'DELETE ALL REVIEW CYCLES';
$confirmation_selected_required = 'DELETE SELECTED REVIEW CYCLES';
$success_msg = '';
$error_msg = '';
$stats_before = [];
$stats_after = [];
$cycles = [];

function get_review_cycle_delete_stats() {
    $db = db_open();
    $tables = [
        'risk_review_cycles',
        'review_cycle_risks',
        'review_cycle_risk_approvals',
        'review_cycle_to_framework',
        'risk_review_cycle_logs',
        'risk_review_snapshots',
    ];

    $stats = [];
    foreach ($tables as $t) {
        try {
            $stmt = $db->prepare("SELECT COUNT(*) FROM {$t}");
            $stmt->execute();
            $stats[$t] = (int)$stmt->fetchColumn();
        } catch (Exception $e) {
            $stats[$t] = null;
        }
    }

    db_close($db);
    return $stats;
}

function get_all_review_cycles_for_delete_page() {
    $db = db_open();
    try {
        $stmt = $db->prepare("SELECT id, cycle_name, year, center_name, status, created_by_username, submitted_at, approved_at FROM risk_review_cycles ORDER BY id DESC");
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        db_close($db);
        return $rows ?: [];
    } catch (Exception $e) {
        db_close($db);
        throw $e;
    }
}

function delete_review_cycles_by_ids(array $cycle_ids) {
    $cycle_ids = array_map('intval', $cycle_ids);
    $cycle_ids = array_filter($cycle_ids, function ($v) {
        return $v > 0;
    });
    $cycle_ids = array_values(array_unique($cycle_ids));
    if (empty($cycle_ids)) {
        return ['success' => false, 'message' => 'No cycles selected.'];
    }

    $placeholders = implode(',', array_fill(0, count($cycle_ids), '?'));

    $db = db_open();
    try {
        $db->beginTransaction();

        $actorId = (int) ($_SESSION['uid'] ?? 0);
        if ($actorId <= 0) {
            $uinfo = get_cycle_user_info();
            $actorId = (int) ($uinfo['user_id'] ?? 0);
        }
        foreach ($cycle_ids as $cycleId) {
            rc_retention_delete_cycle($db, (int) $cycleId, $actorId, 'bulk_delete', null, null, false);
        }

        $db->commit();
        db_close($db);
        return ['success' => true, 'deleted' => count($cycle_ids)];
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        db_close($db);
        throw $e;
    }
}

$stats_before = get_review_cycle_delete_stats();
$cycles = [];
try {
    $cycles = get_all_review_cycles_for_delete_page();
} catch (Exception $e) {
    if ($error_msg === '') {
        $error_msg = 'Unable to load review cycles list. (Check if table "risk_review_cycles" exists)';
    }
    error_log('delete_all_review_cycles.php load cycles failed: ' . $e->getMessage());
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');

    if (!p1_delete_csrf_valid()) {
        $error_msg = 'Invalid request - CSRF token validation failed.';
    } elseif ($action === 'delete_all') {
        $confirm_text = trim((string)($_POST['confirm_text'] ?? ''));

        if ($confirm_text !== $confirmation_required) {
            $error_msg = 'Confirmation text does not match.';
        } else {
            try {
                $db = db_open();
                $allIds = $db->query('SELECT id FROM risk_review_cycles ORDER BY id')->fetchAll(PDO::FETCH_COLUMN) ?: [];
                db_close($db);
                if (!$allIds) {
                    $success_msg = 'No review cycles to delete.';
                } else {
                    $res = delete_review_cycles_by_ids($allIds);
                    $success_msg = $res['success'] ? 'All review cycle live data deleted; historical evidence archived.' : 'Delete failed.';
                }
            } catch (Throwable $e) {
                $error_msg = 'Delete failed.';
                error_log('delete_all_review_cycles.php delete-all failed: ' . $e->getMessage());
            }
        }
    } elseif ($action === 'delete_selected') {
        $confirm_text = trim((string)($_POST['confirm_selected_text'] ?? ''));
        $selected_ids = $_POST['cycle_ids'] ?? [];
        if (!is_array($selected_ids)) {
            $selected_ids = [];
        }

        if ($confirm_text !== $confirmation_selected_required) {
            $error_msg = 'Confirmation text does not match.';
        } else {
            try {
                $res = delete_review_cycles_by_ids($selected_ids);
                if ($res['success']) {
                    $success_msg = 'Deleted selected review cycles; historical evidence archived.';
                } else {
                    $error_msg = $res['message'] ?? 'Delete failed.';
                }
            } catch (Throwable $e) {
                $error_msg = 'Delete failed.';
                error_log('delete_all_review_cycles.php delete-selected failed: ' . $e->getMessage());
            }
        }
    } else {
        $error_msg = 'Invalid action.';
    }

    $stats_after = get_review_cycle_delete_stats();
    try {
        $cycles = get_all_review_cycles_for_delete_page();
    } catch (Exception $e) {
        error_log('delete_all_review_cycles.php reload cycles failed: ' . $e->getMessage());
    }
}
?>

<div class="row">
  <div class="col-12 mt-2">
    <h4>Delete ALL Review Cycles</h4>

    <?php if ($success_msg): ?>
      <div class="alert alert-success alert-dismissible fade show" role="alert">
        <?= $escaper->escapeHtml($success_msg) ?>
        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
      </div>
    <?php endif; ?>

    <?php if ($error_msg): ?>
      <div class="alert alert-danger alert-dismissible fade show" role="alert">
        <?= $escaper->escapeHtml($error_msg) ?>
        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
      </div>
    <?php endif; ?>

    <div class="alert alert-warning" role="alert">
      This will delete all Review Cycle live data from the database. Historical snapshots, logs, and approvals are archived before deletion.
    </div>

    <div class="card mb-3">
      <div class="card-header">Delete selected review cycles</div>
      <div class="card-body">
        <?php if (empty($cycles)): ?>
          <div class="text-muted">No review cycles found.</div>
        <?php else: ?>
          <form method="post">
            <?= p1_delete_csrf_field() ?>
            <input type="hidden" name="action" value="delete_selected">
            <div class="table-responsive">
              <table class="table table-sm table-hover align-middle">
                <thead>
                  <tr>
                    <th style="width:30px"></th>
                    <th>ID</th>
                    <th>Name</th>
                    <th>Year</th>
                    <th>Center</th>
                    <th>Status</th>
                    <th>Created By</th>
                  </tr>
                </thead>
                <tbody>
                  <?php foreach ($cycles as $c): ?>
                    <tr>
                      <td>
                        <input class="form-check-input" type="checkbox" name="cycle_ids[]" value="<?= (int)$c['id'] ?>">
                      </td>
                      <td><?= (int)$c['id'] ?></td>
                      <td><?= $escaper->escapeHtml($c['cycle_name'] ?: ('Cycle #' . (int)$c['id'])) ?></td>
                      <td><?= $escaper->escapeHtml($c['year'] ?? '') ?></td>
                      <td><?= $escaper->escapeHtml($c['center_name'] ?? '') ?></td>
                      <td><?= $escaper->escapeHtml($c['status'] ?? '') ?></td>
                      <td><?= $escaper->escapeHtml($c['created_by_username'] ?? '') ?></td>
                    </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            </div>

            <div class="mb-3">
              <label class="form-label fw-bold">Type exactly:</label>
              <div class="mb-2"><code><?= $escaper->escapeHtml($confirmation_selected_required) ?></code></div>
              <input type="text" class="form-control" name="confirm_selected_text" autocomplete="off" required>
            </div>

            <button type="submit" class="btn btn-outline-danger">Delete selected</button>
          </form>
        <?php endif; ?>
      </div>
    </div>


  </div>
</div>

<?php render_footer(); ?>
