<?php
    /* This Source Code Form is subject to the terms of the Mozilla Public
    * License, v. 2.0. If a copy of the MPL was not distributed with this
    * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

    // Render the header and sidebar
    require_once(realpath(__DIR__ . '/../includes/renderutils.php'));
    render_header_and_sidebar(['blockUI', 'selectize', 'datatables', 'WYSIWYG', 'multiselect'], ['check_compliance' => true]);

    // Include required functions file
    require_once(realpath(__DIR__ . '/../includes/governance.php'));
    require_once(realpath(__DIR__ . '/../includes/compliance.php'));
    require_once(realpath(__DIR__ . '/../includes/compliance_assignment.php'));
    require_once(realpath(__DIR__ . '/../includes/project_security.php'));

    $uid = (int) ($_SESSION['uid'] ?? 0);

    // View gate: compliance.view (unified RBAC).
    if (!compliance_user_has_permission('compliance.view')) {
        set_alert(true, "bad", $lang['NoPermissionForThisAction']);
        refresh('../index.php');
    }

    // ---- Actions (server-side forms; the library functions are authoritative) ----
    if (isset($_POST['ca_create'])) {
        $r = compliance_assignment_create($uid, $_POST);
        set_alert(true, $r['error'] !== null ? "bad" : "good", $r['error'] !== null ? $r['error'] : "Assignment created.");
        refresh();
    }
    if (isset($_POST['ca_start'])) {
        $r = compliance_assignment_start($uid, (int) $_POST['assignment_id']);
        set_alert(true, $r['error'] !== null ? "bad" : "good", $r['error'] !== null ? $r['error'] : "Execution started.");
        refresh();
    }
    if (isset($_POST['ca_submit'])) {
        $r = compliance_assignment_submit($uid, (int) $_POST['assignment_id'], $_POST, isset($_FILES['file']) ? $_FILES['file'] : []);
        set_alert(true, $r['error'] !== null ? "bad" : "good", $r['error'] !== null ? $r['error'] : "Result submitted.");
        refresh();
    }
    if (isset($_POST['ca_review'])) {
        $r = compliance_assignment_review($uid, (int) $_POST['assignment_id'], (string) $_POST['decision'], (string) ($_POST['comment'] ?? ''));
        set_alert(true, $r['error'] !== null ? "bad" : "good", $r['error'] !== null ? $r['error'] : "Review updated.");
        refresh();
    }
    if (isset($_POST['ca_finalize'])) {
        $r = compliance_assignment_finalize($uid, (int) $_POST['assignment_id'], (string) ($_POST['comment'] ?? ''));
        set_alert(true, $r['error'] !== null ? "bad" : "good", $r['error'] !== null ? $r['error'] : "Finalized.");
        refresh();
    }
    if (isset($_POST['ca_reopen'])) {
        $r = compliance_assignment_reopen($uid, (int) $_POST['assignment_id'], (string) ($_POST['comment'] ?? ''));
        set_alert(true, $r['error'] !== null ? "bad" : "good", $r['error'] !== null ? $r['error'] : "Reopened.");
        refresh();
    }

    $assignments = compliance_assignment_list($uid, []);
    $projects = project_list($uid, []);
    $tests = $db = null;
    $dbh = db_open();
    $tests = $dbh->query('SELECT id, name FROM framework_control_tests ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    db_close($dbh);
?>
<div class="row bg-white">
    <div class="col-12">
        <div class="card-body border my-2">
            <h4><?= $escaper->escapeHtml($lang['ComplianceAssignments'] ?? 'Compliance Assignments'); ?></h4>

            <?php if (compliance_user_has_permission('compliance.assign')): ?>
            <form method="post" class="row g-3 mb-4 border p-3">
                <div class="col-md-3">
                    <label>Project *</label>
                    <select name="project_id" class="form-select" required>
                        <option value="">--</option>
                        <?php foreach ($projects as $p): ?>
                            <option value="<?= (int) $p['value']; ?>"><?= $escaper->escapeHtml($p['name']); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-2">
                    <label>Test Definition *</label>
                    <select name="test_id" class="form-select" required>
                        <option value="">--</option>
                        <?php foreach ($tests as $t): ?>
                            <option value="<?= (int) $t['id']; ?>"><?= $escaper->escapeHtml($t['name']); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-2">
                    <label>Assignee (executor) *</label>
                    <?php create_dropdown("enabled_users", NULL, "assignee_id", false, false, false); ?>
                </div>
                <div class="col-md-2">
                    <label>Reviewer *</label>
                    <?php create_dropdown("enabled_users", NULL, "reviewer_id", false, false, false); ?>
                </div>
                <div class="col-md-2 d-flex align-items-end">
                    <button type="submit" name="ca_create" class="btn btn-danger w-100">Create Assignment</button>
                </div>
            </form>
            <?php endif; ?>

            <table class="table table-bordered table-striped" id="ca_table">
                <thead>
                    <tr>
                        <th>ID</th>
                        <th>Project</th>
                        <th>Test</th>
                        <th>Assignee</th>
                        <th>Reviewer</th>
                        <th>Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($assignments as $a): ?>
                    <?php
                        $isAssignee = (int) $a['assignee_id'] === $uid;
                        $isReviewer = (int) $a['reviewer_id'] === $uid;
                        $actions = [];
                    ?>
                    <tr>
                        <td><?= (int) $a['id']; ?></td>
                        <td><?= $escaper->escapeHtml($a['project_name'] ?? '--'); ?></td>
                        <td><?= $escaper->escapeHtml($a['test_name'] ?? '--'); ?></td>
                        <td><?= $escaper->escapeHtml($a['assignee_name'] ?? '--'); ?></td>
                        <td><?= $escaper->escapeHtml($a['reviewer_name'] ?? '--'); ?></td>
                        <td><?= $escaper->escapeHtml($a['status']); ?></td>
                        <td>
                            <?php if ($a['status'] === 'assigned' && $isAssignee): ?>
                                <form method="post" class="d-inline"><input type="hidden" name="assignment_id" value="<?= (int) $a['id']; ?>"><button name="ca_start" class="btn btn-sm btn-dark">Start</button></form>
                            <?php elseif ($a['status'] === 'in_progress' && $isAssignee): ?>
                                <form method="post" class="d-inline" enctype="multipart/form-data">
                                    <input type="hidden" name="assignment_id" value="<?= (int) $a['id']; ?>">
                                    <select name="test_result" class="form-select form-select-sm d-inline w-auto">
                                        <option value="Pass">Pass</option>
                                        <option value="Fail">Fail</option>
                                        <option value="Inconclusive">Inconclusive</option>
                                    </select>
                                    <input type="text" name="summary" class="form-control form-control-sm d-inline w-auto" placeholder="Summary">
                                    <input type="file" name="file[]" multiple>
                                    <button name="ca_submit" class="btn btn-sm btn-submit">Submit</button>
                                </form>
                            <?php elseif ($a['status'] === 'submitted' && $isReviewer): ?>
                                <form method="post" class="d-inline"><input type="hidden" name="assignment_id" value="<?= (int) $a['id']; ?>"><input type="hidden" name="decision" value="start"><button name="ca_review" class="btn btn-sm btn-primary">Review</button></form>
                                <form method="post" class="d-inline"><input type="hidden" name="assignment_id" value="<?= (int) $a['id']; ?>"><input type="hidden" name="decision" value="reject"><button name="ca_review" class="btn btn-sm btn-warning">Return</button></form>
                            <?php elseif ($a['status'] === 'under_review' && $isReviewer): ?>
                                <form method="post" class="d-inline"><input type="hidden" name="assignment_id" value="<?= (int) $a['id']; ?>"><button name="ca_finalize" class="btn btn-sm btn-success">Finalize</button></form>
                                <form method="post" class="d-inline"><input type="hidden" name="assignment_id" value="<?= (int) $a['id']; ?>"><input type="hidden" name="decision" value="reject"><button name="ca_review" class="btn btn-sm btn-warning">Return</button></form>
                            <?php elseif ($a['status'] === 'finalized' && $isReviewer): ?>
                                <form method="post" class="d-inline"><input type="hidden" name="assignment_id" value="<?= (int) $a['id']; ?>"><button name="ca_reopen" class="btn btn-sm btn-dark">Reopen</button></form>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>
<?php
    render_footer();
?>