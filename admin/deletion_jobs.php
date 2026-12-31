<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
* License, v. 2.0. If a copy of the MPL was not distributed with this
* file, You can obtain one at http://mozilla.org/MPL/2.0/. */

require_once(realpath(__DIR__ . '/require_admin.php'));
require_once(realpath(__DIR__ . '/../includes/renderutils.php'));
require_once(realpath(__DIR__ . '/../includes/risk_delete_integrity.php'));

render_header_and_sidebar(['datatables'], ['check_admin' => true]);

global $lang, $escaper;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['retry_job_id'])) {
    $jobId = (int) $_POST['retry_job_id'];
    $result = risk_delete_job_retry($jobId);
    if ($result['status'] === 'COMPLETED') {
        set_alert(true, 'good', 'Deletion recovery job #' . $jobId . ' completed.');
    } else {
        set_alert(true, 'bad', 'Deletion recovery job #' . $jobId . ' remains incomplete: ' . implode(' ', $result['errors']));
    }
}

$jobs = risk_delete_job_list_pending();
?>
<div class="row bg-white">
    <div class="col-12">
        <div class="card-body my-2 border">
            <h4 class="mb-2">Risk Deletion Recovery Jobs</h4>
            <p class="text-muted mb-3">
                These committed Risk deletions still require Audit Trail and/or junction cleanup.
                Retrying is idempotent; it does not delete Risks again.
            </p>
            <?php if (empty($jobs)): ?>
                <div class="alert alert-success mb-0">No pending deletion recovery jobs.</div>
            <?php else: ?>
                <table class="table table-bordered table-striped" id="deletion_jobs_table">
                    <thead>
                        <tr>
                            <th>Job</th>
                            <th>Operation</th>
                            <th>Risk IDs</th>
                            <th>Status</th>
                            <th>Audit</th>
                            <th>Cleanup</th>
                            <th>Attempts</th>
                            <th>Claimed</th>
                            <th>Claimed By</th>
                            <th>Last Error</th>
                            <th>Created</th>
                            <th>Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($jobs as $job): ?>
                            <tr>
                                <td><?= (int)$job['id'] ?></td>
                                <td><code><?= $escaper->escapeHtml((string)$job['operation_id']) ?></code></td>
                                <td><code><?= $escaper->escapeHtml((string)$job['risk_ids']) ?></code></td>
                                <td><?= $escaper->escapeHtml((string)$job['status']) ?></td>
                                <td><?= $escaper->escapeHtml((string)$job['audit_status']) ?></td>
                                <td><?= $escaper->escapeHtml((string)$job['cleanup_status']) ?></td>
                                <td><?= (int)$job['attempts'] ?></td>
                                <td><?= $escaper->escapeHtml((string)($job['claimed_at'] ?? '')) ?></td>
                                <td><?= $escaper->escapeHtml((string)($job['claimed_by'] ?? '')) ?></td>
                                <td><?= $escaper->escapeHtml((string)($job['last_error'] ?? '')) ?></td>
                                <td><?= $escaper->escapeHtml((string)$job['created_at']) ?></td>
                                <td>
                                    <form method="post" action="">
                                        <input type="hidden" name="retry_job_id" value="<?= (int)$job['id'] ?>">
                                        <button type="submit" class="btn btn-sm btn-submit">Retry</button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>
    </div>
</div>
<script>
$(function () {
    if ($.fn.DataTable && document.getElementById('deletion_jobs_table')) {
        $('#deletion_jobs_table').DataTable({order: [[0, 'asc']]});
    }
});
</script>
<?php
render_footer();
?>
