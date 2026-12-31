<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * Compliance Assignment — Phase 5 Compliance Integration.
 *
 * Binds a reusable Compliance Test Definition (framework_control_tests) to a
 * Project + optional Security Assessment with an Assignee (executor) and a
 * Reviewer. Enforces server-side Segregation of Duties, a validated state
 * machine, reviewer finalization, and idempotent canonical Finding creation on
 * finalized FAIL results.
 *
 * Invariants:
 *   - framework_control_tests remain reusable definitions (no project_id).
 *   - Project/Assessment context resolves Execution -> Assignment -> Project.
 *   - Legacy executions (assignment_id IS NULL) remain valid.
 *   - No Risk / OCE / CE mutation; compute_ce_pipeline() is never called here.
 */

require_once(realpath(__DIR__ . '/functions.php'));
require_once(realpath(__DIR__ . '/rbac_unified.php'));
require_once(realpath(__DIR__ . '/project_security.php'));
require_once(realpath(__DIR__ . '/compliance.php'));
require_once(realpath(__DIR__ . '/project_findings.php'));

// Assignment lifecycle (Phase 5).
$GLOBALS['COMPLIANCE_ASSIGNMENT_TRANSITIONS'] = [
    'assigned'    => ['in_progress'],
    'in_progress' => ['submitted', 'assigned'],
    'submitted'   => ['under_review', 'in_progress'],
    'under_review'=> ['finalized', 'in_progress'],
    'finalized'   => ['in_progress'],
];

/**
 * Canonical audit-log object id for compliance assignments (offset +4000).
 *
 * @param int $assignment_id
 * @return int
 */
function compliance_assignment_audit_object_id($assignment_id)
{
    return (int) $assignment_id + 4000;
}

/**
 * Write a compliance-assignment audit entry.
 *
 * @param int    $assignment_id
 * @param int    $user_id
 * @param string $action
 * @param mixed  $old
 * @param mixed  $new
 */
function compliance_assignment_audit($assignment_id, $user_id, $action, $old = null, $new = null)
{
    $detail = [];
    if ($old !== null) {
        $detail[] = 'old=' . (is_scalar($old) ? (string) $old : json_encode($old));
    }
    if ($new !== null) {
        $detail[] = 'new=' . (is_scalar($new) ? (string) $new : json_encode($new));
    }
    $message = 'Compliance assignment ' . (int) $assignment_id . ' ' . $action . ' by username "' . ($_SESSION['user'] ?? '') . '"'
        . ($detail ? ' [' . implode('; ', $detail) . ']' : '') . '.';
    write_log(compliance_assignment_audit_object_id((int) $assignment_id), (int) $user_id, $message, 'compliance_assignment');
}

/**
 * Whether a status transition is allowed.
 *
 * @param string $from
 * @param string $to
 * @return bool
 */
function compliance_assignment_transition_allowed($from, $to)
{
    $t = $GLOBALS['COMPLIANCE_ASSIGNMENT_TRANSITIONS'] ?? [];
    return isset($t[$from]) && in_array($to, $t[$from], true);
}

/**
 * Load an assignment joined with display context.
 *
 * @param int $assignment_id
 * @return array|null
 */
function compliance_assignment_get($assignment_id)
{
    $assignment_id = (int) $assignment_id;
    if ($assignment_id <= 0) {
        return null;
    }
    $db = db_open();
    $stmt = $db->prepare(
        "SELECT ca.*, p.name AS project_name, p.center_id, p.team_id,
                psa.assessment_type AS assessment_type,
                fct.name AS test_name, fct.framework_control_id,
                fc.short_name AS control_name,
                ua.name AS assignee_name, ur.name AS reviewer_name
         FROM compliance_assignments ca
         LEFT JOIN projects p ON p.value = ca.project_id
         LEFT JOIN project_security_assessments psa ON psa.id = ca.assessment_id
         LEFT JOIN framework_control_tests fct ON fct.id = ca.test_id
         LEFT JOIN framework_controls fc ON fc.id = fct.framework_control_id
         LEFT JOIN `user` ua ON ua.value = ca.assignee_id
         LEFT JOIN `user` ur ON ur.value = ca.reviewer_id
         WHERE ca.id = :id"
    );
    $stmt->bindParam(':id', $assignment_id, PDO::PARAM_INT);
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    db_close($db);

    if (empty($row)) {
        return null;
    }
    if (!empty($row['project_name'])) {
        $row['project_name'] = try_decrypt($row['project_name']);
    }
    return $row;
}

/**
 * List assignments within the user's project scope (SQL-side filtering).
 *
 * @param int   $user_id
 * @param array $filters project_id, assessment_id, status, assignee_id, reviewer_id
 * @return array
 */
function compliance_assignment_list($user_id, array $filters = [])
{
    $user_id = (int) $user_id;
    $where = [];
    $params = [];

    $scope = function_exists('project_scope_sql_filter') ? project_scope_sql_filter($user_id, 'p') : ['sql' => '', 'params' => []];
    if ($scope['sql'] !== '') {
        $where[] = $scope['sql'];
    }

    if (!empty($filters['project_id'])) {
        $where[] = 'ca.project_id = :project_id';
        $params[':project_id'] = (int) $filters['project_id'];
    }
    if (!empty($filters['assessment_id'])) {
        $where[] = 'ca.assessment_id = :assessment_id';
        $params[':assessment_id'] = (int) $filters['assessment_id'];
    }
    if (!empty($filters['status'])) {
        $where[] = 'ca.status = :status';
        $params[':status'] = (string) $filters['status'];
    }
    if (!empty($filters['assignee_id'])) {
        $where[] = 'ca.assignee_id = :assignee_id';
        $params[':assignee_id'] = (int) $filters['assignee_id'];
    }
    if (!empty($filters['reviewer_id'])) {
        $where[] = 'ca.reviewer_id = :reviewer_id';
        $params[':reviewer_id'] = (int) $filters['reviewer_id'];
    }

    $db = db_open();
    $sql = "SELECT ca.*, p.name AS project_name, fct.name AS test_name
            FROM compliance_assignments ca
            LEFT JOIN projects p ON p.value = ca.project_id
            LEFT JOIN framework_control_tests fct ON fct.id = ca.test_id";
    if ($where) {
        $sql .= ' WHERE ' . implode(' AND ', $where);
    }
    $sql .= ' ORDER BY ca.id DESC';

    $stmt = $db->prepare($sql);
    foreach ($params as $k => $v) {
        $stmt->bindValue($k, $v);
    }
    $stmt->execute();
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    db_close($db);

    foreach ($rows as &$row) {
        if (!empty($row['project_name'])) {
            $row['project_name'] = try_decrypt($row['project_name']);
        }
    }
    return $rows;
}

/**
 * Whether a compliance test definition exists.
 *
 * @param int $test_id
 * @return bool
 */
function compliance_test_definition_exists($test_id)
{
    $test_id = (int) $test_id;
    if ($test_id <= 0) {
        return false;
    }
    $db = db_open();
    $stmt = $db->prepare('SELECT id FROM framework_control_tests WHERE id = :id');
    $stmt->bindParam(':id', $test_id, PDO::PARAM_INT);
    $stmt->execute();
    $found = (int) $stmt->fetchColumn() > 0;
    db_close($db);
    return $found;
}

/**
 * Validate assignment inputs.
 *
 * @param array $data project_id, assessment_id, test_id, assignee_id, reviewer_id
 * @return array{ok:bool, error:string|null, project_id:int, assessment_id:?int, test_id:int, assignee_id:int, reviewer_id:int}
 */
function compliance_assignment_validate(array $data)
{
    $projectId = isset($data['project_id']) ? (int) $data['project_id'] : 0;
    $assessmentId = isset($data['assessment_id']) ? (int) $data['assessment_id'] : 0;
    $testId = isset($data['test_id']) ? (int) $data['test_id'] : 0;
    $assigneeId = isset($data['assignee_id']) ? (int) $data['assignee_id'] : 0;
    $reviewerId = isset($data['reviewer_id']) ? (int) $data['reviewer_id'] : 0;

    if ($projectId <= 0 || project_get($projectId) === null) {
        return ['ok' => false, 'error' => 'invalid project_id', 'project_id' => $projectId, 'assessment_id' => null, 'test_id' => $testId, 'assignee_id' => $assigneeId, 'reviewer_id' => $reviewerId];
    }
    if ($testId <= 0 || compliance_test_definition_exists($testId) === false) {
        return ['ok' => false, 'error' => 'invalid test_id', 'project_id' => $projectId, 'assessment_id' => $assessmentId, 'test_id' => $testId, 'assignee_id' => $assigneeId, 'reviewer_id' => $reviewerId];
    }
    if ($assigneeId <= 0 || finding_validate_reference('user', $assigneeId) !== null) {
        return ['ok' => false, 'error' => 'invalid assignee_id', 'project_id' => $projectId, 'assessment_id' => $assessmentId, 'test_id' => $testId, 'assignee_id' => $assigneeId, 'reviewer_id' => $reviewerId];
    }
    if ($reviewerId <= 0 || finding_validate_reference('user', $reviewerId) !== null) {
        return ['ok' => false, 'error' => 'invalid reviewer_id', 'project_id' => $projectId, 'assessment_id' => $assessmentId, 'test_id' => $testId, 'assignee_id' => $assigneeId, 'reviewer_id' => $reviewerId];
    }
    // SoD: reviewer must differ from assignee.
    if ($assigneeId === $reviewerId) {
        return ['ok' => false, 'error' => 'reviewer must differ from assignee (segregation of duties)', 'project_id' => $projectId, 'assessment_id' => $assessmentId, 'test_id' => $testId, 'assignee_id' => $assigneeId, 'reviewer_id' => $reviewerId];
    }
    // Assessment must belong to the project.
    if ($assessmentId > 0) {
        $db = db_open();
        $q = $db->prepare('SELECT project_id FROM project_security_assessments WHERE id = :id');
        $q->bindParam(':id', $assessmentId, PDO::PARAM_INT);
        $q->execute();
        $ownerProject = (int) $q->fetchColumn();
        db_close($db);
        if ($ownerProject !== $projectId) {
            return ['ok' => false, 'error' => 'assessment does not belong to project', 'project_id' => $projectId, 'assessment_id' => $assessmentId, 'test_id' => $testId, 'assignee_id' => $assigneeId, 'reviewer_id' => $reviewerId];
        }
    }

    return ['ok' => true, 'error' => null, 'project_id' => $projectId, 'assessment_id' => $assessmentId > 0 ? $assessmentId : null, 'test_id' => $testId, 'assignee_id' => $assigneeId, 'reviewer_id' => $reviewerId];
}

/**
 * Create an assignment (compliance.assign + project scope enforced by caller/API).
 *
 * @param int   $user_id
 * @param array $data
 * @return array{id:int|null, error:string|null}
 */
function compliance_assignment_create($user_id, array $data)
{
    $user_id = (int) $user_id;
    $v = compliance_assignment_validate($data);
    if (!$v['ok']) {
        return ['id' => null, 'error' => $v['error']];
    }

    $db = db_open();
    $stmt = $db->prepare(
        'INSERT INTO compliance_assignments
            (project_id, assessment_id, test_id, assignee_id, reviewer_id, status, assigned_at, created_by)
         VALUES
            (:project_id, :assessment_id, :test_id, :assignee_id, :reviewer_id, "assigned", NOW(), :created_by)'
    );
    $stmt->bindParam(':project_id', $v['project_id'], PDO::PARAM_INT);
    $stmt->bindValue(':assessment_id', $v['assessment_id'], $v['assessment_id'] === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
    $stmt->bindParam(':test_id', $v['test_id'], PDO::PARAM_INT);
    $stmt->bindParam(':assignee_id', $v['assignee_id'], PDO::PARAM_INT);
    $stmt->bindParam(':reviewer_id', $v['reviewer_id'], PDO::PARAM_INT);
    $stmt->bindParam(':created_by', $user_id, PDO::PARAM_INT);
    $stmt->execute();
    $id = (int) $db->lastInsertId();
    db_close($db);

    if ($id > 0) {
        compliance_assignment_audit($id, $user_id, 'created', null, ['test' => $v['test_id'], 'assignee' => $v['assignee_id'], 'reviewer' => $v['reviewer_id']]);
    }
    return ['id' => $id, 'error' => null];
}

/**
 * Update assignment (assignee/reviewer/assessment) with SoD validation.
 *
 * @param int   $user_id
 * @param int   $assignment_id
 * @param array $data
 * @return array{success:bool, error:string|null}
 */
function compliance_assignment_update($user_id, $assignment_id, array $data)
{
    $user_id = (int) $user_id;
    $assignment_id = (int) $assignment_id;
    $assignment = compliance_assignment_get($assignment_id);
    if ($assignment === null) {
        return ['success' => false, 'error' => 'assignment not found'];
    }

    $assigneeId = isset($data['assignee_id']) ? (int) $data['assignee_id'] : (int) $assignment['assignee_id'];
    $reviewerId = isset($data['reviewer_id']) ? (int) $data['reviewer_id'] : (int) $assignment['reviewer_id'];
    $assessmentId = array_key_exists('assessment_id', $data) ? (int) $data['assessment_id'] : (int) $assignment['assessment_id'];
    $projectId = (int) $assignment['project_id'];

    if ($assigneeId === $reviewerId) {
        return ['success' => false, 'error' => 'reviewer must differ from assignee (segregation of duties)'];
    }
    if ($assigneeId > 0 && finding_validate_reference('user', $assigneeId) !== null) {
        return ['success' => false, 'error' => 'invalid assignee_id'];
    }
    if ($reviewerId > 0 && finding_validate_reference('user', $reviewerId) !== null) {
        return ['success' => false, 'error' => 'invalid reviewer_id'];
    }
    if ($assessmentId > 0) {
        $db = db_open();
        $q = $db->prepare('SELECT project_id FROM project_security_assessments WHERE id = :id');
        $q->bindParam(':id', $assessmentId, PDO::PARAM_INT);
        $q->execute();
        $ownerProject = (int) $q->fetchColumn();
        db_close($db);
        if ($ownerProject !== $projectId) {
            return ['success' => false, 'error' => 'assessment does not belong to project'];
        }
    }

    $db = db_open();
    $stmt = $db->prepare(
        'UPDATE compliance_assignments SET assignee_id = :assignee_id, reviewer_id = :reviewer_id, assessment_id = :assessment_id WHERE id = :id'
    );
    $stmt->bindParam(':assignee_id', $assigneeId, PDO::PARAM_INT);
    $stmt->bindParam(':reviewer_id', $reviewerId, PDO::PARAM_INT);
    $stmt->bindValue(':assessment_id', $assessmentId > 0 ? $assessmentId : null, $assessmentId > 0 ? PDO::PARAM_INT : PDO::PARAM_NULL);
    $stmt->bindParam(':id', $assignment_id, PDO::PARAM_INT);
    $stmt->execute();
    db_close($db);

    compliance_assignment_audit($assignment_id, $user_id, 'updated', null, array_keys($data));
    return ['success' => true, 'error' => null];
}

/**
 * Apply a validated assignment status transition + timestamp.
 *
 * @param int    $user_id
 * @param int    $assignment_id
 * @param string $to
 * @return array{success:bool, error:string|null}
 */
function compliance_assignment_set_status($user_id, $assignment_id, $to)
{
    $assignment = compliance_assignment_get($assignment_id);
    if ($assignment === null) {
        return ['success' => false, 'error' => 'assignment not found'];
    }
    $from = (string) $assignment['status'];
    if (!compliance_assignment_transition_allowed($from, $to)) {
        return ['success' => false, 'error' => "invalid status transition {$from} -> {$to}"];
    }

    $tsColumn = [
        'in_progress' => 'started_at',
        'submitted' => 'submitted_at',
        'under_review' => 'reviewed_at',
        'finalized' => 'finalized_at',
    ][$to] ?? null;

    $db = db_open();
    $sql = 'UPDATE compliance_assignments SET status = :status';
    if ($tsColumn) {
        $sql .= ", {$tsColumn} = NOW()";
    }
    $sql .= ' WHERE id = :id';
    $stmt = $db->prepare($sql);
    $stmt->bindParam(':status', $to);
    $stmt->bindParam(':id', $assignment_id, PDO::PARAM_INT);
    $stmt->execute();
    db_close($db);

    compliance_assignment_audit($assignment_id, $user_id, 'status:' . $from . '->' . $to, $from, $to);
    return ['success' => true, 'error' => null];
}

/**
 * Resolve the current execution (audit) for an assignment.
 *
 * @param int $assignment_id
 * @return int|null
 */
function compliance_assignment_current_audit_id($assignment_id)
{
    $assignment_id = (int) $assignment_id;
    $db = db_open();
    $stmt = $db->prepare('SELECT id FROM framework_control_test_audits WHERE assignment_id = :assignment_id ORDER BY id DESC LIMIT 1');
    $stmt->bindParam(':assignment_id', $assignment_id, PDO::PARAM_INT);
    $stmt->execute();
    $id = (int) $stmt->fetchColumn();
    db_close($db);
    return $id > 0 ? $id : null;
}

/**
 * Start execution: create the audit snapshot from the test definition, bind it to
 * the assignment, and set the executor as tester. Executor-only.
 *
 * @param int $user_id
 * @param int $assignment_id
 * @return array{success:bool, error:string|null, audit_id:?int}
 */
function compliance_assignment_start($user_id, $assignment_id)
{
    $user_id = (int) $user_id;
    $assignment = compliance_assignment_get($assignment_id);
    if ($assignment === null) {
        return ['success' => false, 'error' => 'assignment not found', 'audit_id' => null];
    }
    if ((int) $assignment['assignee_id'] !== $user_id) {
        return ['success' => false, 'error' => 'only the assignee can start execution', 'audit_id' => null];
    }
    if (!compliance_user_has_permission('compliance.execute')) {
        return ['success' => false, 'error' => 'compliance.execute permission required', 'audit_id' => null];
    }
    // Idempotency: if an active execution already exists for this assignment, reuse it.
    $existingAuditId = compliance_assignment_current_audit_id($assignment_id);
    if ($existingAuditId !== null) {
        return ['success' => true, 'error' => null, 'audit_id' => $existingAuditId];
    }

    $initiatedStatus = (int) (get_setting('initiated_audit_status') ?: 0);
    // initiate_test_audit returns the test name; resolve the created audit by assignment.
    initiate_test_audit((int) $assignment['test_id'], $initiatedStatus, [], $assignment_id);
    $auditId = compliance_assignment_current_audit_id($assignment_id);
    if ($auditId === null) {
        return ['success' => false, 'error' => 'failed to create execution', 'audit_id' => null];
    }

    // The executor is the assignment assignee (not the definition's default tester).
    $db = db_open();
    $stmt = $db->prepare('UPDATE framework_control_test_audits SET tester = :tester WHERE id = :id');
    $stmt->bindParam(':tester', $user_id, PDO::PARAM_INT);
    $stmt->bindParam(':id', $auditId, PDO::PARAM_INT);
    $stmt->execute();
    db_close($db);

    compliance_assignment_set_status($user_id, $assignment_id, 'in_progress');
    compliance_assignment_audit($assignment_id, $user_id, 'execution_started', null, ['audit_id' => $auditId]);
    return ['success' => true, 'error' => null, 'audit_id' => $auditId];
}

/**
 * Submit result + evidence. Executor-only; IN_PROGRESS -> SUBMITTED.
 *
 * @param int   $user_id
 * @param int   $assignment_id
 * @param array $data     test_result (Pass/Fail/Inconclusive), summary, test_date
 * @param array $files    optional $_FILES['file'] structure
 * @return array{success:bool, error:string|null}
 */
function compliance_assignment_submit($user_id, $assignment_id, array $data, array $files = [])
{
    $user_id = (int) $user_id;
    $assignment = compliance_assignment_get($assignment_id);
    if ($assignment === null) {
        return ['success' => false, 'error' => 'assignment not found'];
    }
    if ((int) $assignment['assignee_id'] !== $user_id) {
        return ['success' => false, 'error' => 'only the assignee can submit'];
    }
    if (!compliance_user_has_permission('compliance.execute')) {
        return ['success' => false, 'error' => 'compliance.execute permission required'];
    }
    if ($assignment['status'] !== 'in_progress') {
        return ['success' => false, 'error' => 'assignment is not in_progress'];
    }

    $testResult = (string) ($data['test_result'] ?? '');
    if (!in_array($testResult, ['Pass', 'Fail', 'Inconclusive', ''], true)) {
        return ['success' => false, 'error' => 'invalid test_result'];
    }
    $auditId = compliance_assignment_current_audit_id($assignment_id);
    if ($auditId === null) {
        return ['success' => false, 'error' => 'no execution exists; start the assignment first'];
    }

    $testDate = (string) ($data['test_date'] ?? date('Y-m-d'));
    $dt = DateTime::createFromFormat('Y-m-d', $testDate);
    if ($dt === false || $dt->format('Y-m-d') !== $testDate) {
        return ['success' => false, 'error' => 'invalid test_date'];
    }
    $summary = (string) ($data['summary'] ?? '');
    $statusPendingReview = 2; // test_status: Evidence Submitted / Pending Review

    // Save the result + evidence (reuses canonical compliance helpers).
    save_test_result($auditId, $statusPendingReview, $testResult, $user_id, $testDate, [], $summary, []);
    if (!empty($files) && !empty($files['name']) && is_array($files['name'])) {
        list($upStatus, $fileIds, $errors) = upload_compliance_files($auditId, 'test_audit', $files);
        if (!empty($errors)) {
            return ['success' => false, 'error' => implode('; ', array_unique($errors))];
        }
    }

    compliance_assignment_set_status($user_id, $assignment_id, 'submitted');
    compliance_assignment_audit($assignment_id, $user_id, 'result_submitted', null, ['audit_id' => $auditId, 'result' => $testResult]);
    return ['success' => true, 'error' => null];
}

/**
 * Review decision: 'start' moves SUBMITTED -> UNDER_REVIEW; 'reject' returns
 * SUBMITTED/UNDER_REVIEW -> IN_PROGRESS. Reviewer-only.
 *
 * @param int    $user_id
 * @param int    $assignment_id
 * @param string $decision 'start' | 'reject'
 * @param string $comment
 * @return array{success:bool, error:string|null}
 */
function compliance_assignment_review($user_id, $assignment_id, $decision, $comment = '')
{
    $user_id = (int) $user_id;
    $assignment = compliance_assignment_get($assignment_id);
    if ($assignment === null) {
        return ['success' => false, 'error' => 'assignment not found'];
    }
    if ((int) $assignment['reviewer_id'] !== $user_id) {
        return ['success' => false, 'error' => 'only the reviewer can review'];
    }
    if (!compliance_user_has_permission('compliance.review')) {
        return ['success' => false, 'error' => 'compliance.review permission required'];
    }

    if ($decision === 'start') {
        if ($assignment['status'] !== 'submitted') {
            return ['success' => false, 'error' => 'assignment is not submitted'];
        }
        $r = compliance_assignment_set_status($user_id, $assignment_id, 'under_review');
    } elseif ($decision === 'reject') {
        if (!in_array($assignment['status'], ['submitted', 'under_review'], true)) {
            return ['success' => false, 'error' => 'assignment is not reviewable'];
        }
        $r = compliance_assignment_set_status($user_id, $assignment_id, 'in_progress');
    } else {
        return ['success' => false, 'error' => 'invalid review decision'];
    }

    if (($r['success'] ?? false)) {
        compliance_assignment_audit($assignment_id, $user_id, 'review:' . $decision, null, ['comment' => $comment]);
    }
    return $r;
}

/**
 * Finalize a reviewed result. Reviewer-only, SoD enforced; FAIL + FINALIZED
 * creates exactly one canonical Finding (idempotent). No Risk/CE mutation.
 *
 * @param int    $user_id
 * @param int    $assignment_id
 * @param string $comment
 * @return array{success:bool, error:string|null, finding_id:?int, created_finding:bool}
 */
function compliance_assignment_finalize($user_id, $assignment_id, $comment = '')
{
    $user_id = (int) $user_id;
    $assignment = compliance_assignment_get($assignment_id);
    if ($assignment === null) {
        return ['success' => false, 'error' => 'assignment not found', 'finding_id' => null, 'created_finding' => false];
    }
    if ((int) $assignment['reviewer_id'] !== $user_id) {
        return ['success' => false, 'error' => 'only the reviewer can finalize', 'finding_id' => null, 'created_finding' => false];
    }
    if (!compliance_user_has_permission('compliance.finalize')) {
        return ['success' => false, 'error' => 'compliance.finalize permission required', 'finding_id' => null, 'created_finding' => false];
    }
    // SoD: reviewer must differ from assignee (invariant; re-verified).
    if ((int) $assignment['reviewer_id'] === (int) $assignment['assignee_id']) {
        return ['success' => false, 'error' => 'reviewer cannot equal assignee (segregation of duties)', 'finding_id' => null, 'created_finding' => false];
    }
    if ($assignment['status'] !== 'under_review') {
        return ['success' => false, 'error' => 'assignment is not under_review', 'finding_id' => null, 'created_finding' => false];
    }

    $auditId = compliance_assignment_current_audit_id($assignment_id);
    if ($auditId === null) {
        return ['success' => false, 'error' => 'no execution exists', 'finding_id' => null, 'created_finding' => false];
    }
    $audit = get_framework_control_test_audit_by_id($auditId);
    $resultId = (int) ($audit['result_id'] ?? 0);
    if ($resultId <= 0) {
        return ['success' => false, 'error' => 'no result exists', 'finding_id' => null, 'created_finding' => false];
    }
    $testResult = (string) ($audit['test_result'] ?? '');

    // Mark the execution closed (legacy audit lifecycle) and finalize the assignment.
    $closedStatus = (int) (get_setting('closed_audit_status') ?: 5);
    update_test_audit_status($auditId, $closedStatus);

    $r = compliance_assignment_set_status($user_id, $assignment_id, 'finalized');
    if (!($r['success'] ?? false)) {
        return $r + ['finding_id' => null, 'created_finding' => false];
    }

    $findingId = null;
    $created = false;
    if ($testResult === 'Fail') {
        $finding = compliance_finding_from_result($assignment, $audit, $resultId, $user_id);
        $findingId = $finding['id'] ?? null;
        $created = (bool) ($finding['created'] ?? false);
    }

    compliance_assignment_audit($assignment_id, $user_id, 'finalized', null, ['audit_id' => $auditId, 'result' => $testResult, 'finding_id' => $findingId]);
    return ['success' => true, 'error' => null, 'finding_id' => $findingId, 'created_finding' => $created];
}

/**
 * Create (or return existing) the canonical Finding for a finalized FAIL result.
 * Idempotent: one Finding per (source_type='compliance', source_id=result_id).
 *
 * @param array $assignment joined assignment row
 * @param array $audit      audit row
 * @param int   $result_id
 * @param int   $user_id    finalizer
 * @return array{id:?int, created:bool}
 */
function compliance_finding_from_result($assignment, $audit, $result_id, $user_id)
{
    $result_id = (int) $result_id;
    $db = db_open();
    $stmt = $db->prepare('SELECT id FROM project_findings WHERE source_type = "compliance" AND source_id = :source_id LIMIT 1');
    $stmt->bindParam(':source_id', $result_id, PDO::PARAM_INT);
    $stmt->execute();
    $existingId = (int) $stmt->fetchColumn();
    db_close($db);
    if ($existingId > 0) {
        return ['id' => $existingId, 'created' => false];
    }

    // Optional existing risk link for provenance.
    $db = db_open();
    $stmt = $db->prepare('SELECT risk_id FROM framework_control_test_results_to_risks WHERE test_results_id = :result_id LIMIT 1');
    $stmt->bindParam(':result_id', $result_id, PDO::PARAM_INT);
    $stmt->execute();
    $riskId = (int) $stmt->fetchColumn();
    db_close($db);

    $provenance = json_encode([
        'assignment_id' => (int) $assignment['id'],
        'audit_id'      => (int) $audit['id'],
        'result_id'     => $result_id,
        'test_id'       => (int) $assignment['test_id'],
        'control_id'    => (int) ($audit['framework_control_id'] ?? 0),
        'finalized_by'  => (int) $user_id,
    ]);

    $created = finding_create($user_id, (int) $assignment['project_id'], [
        'assessment_id' => $assignment['assessment_id'] !== null ? (int) $assignment['assessment_id'] : 0,
        'risk_id'       => $riskId > 0 ? $riskId : 0,
        'control_id'    => (int) ($audit['framework_control_id'] ?? 0),
        'source_type'   => 'compliance',
        'source_id'     => $result_id,
        'title'         => (string) $assignment['test_name'],
        'description'   => 'Compliance test failed (finalized). ' . $provenance,
        'severity'      => 'medium',
        'owner_id'      => (int) $user_id,
    ]);

    return ['id' => $created['id'] ?? null, 'created' => !empty($created['id']) && !($created['duplicate'] ?? false)];
}

/**
 * Reopen a finalized assignment for correction. Reviewer-only, audited.
 *
 * @param int    $user_id
 * @param int    $assignment_id
 * @param string $comment
 * @return array{success:bool, error:string|null}
 */
function compliance_assignment_reopen($user_id, $assignment_id, $comment = '')
{
    $user_id = (int) $user_id;
    $assignment = compliance_assignment_get($assignment_id);
    if ($assignment === null) {
        return ['success' => false, 'error' => 'assignment not found'];
    }
    if ((int) $assignment['reviewer_id'] !== $user_id) {
        return ['success' => false, 'error' => 'only the reviewer can reopen'];
    }
    if (!compliance_user_has_permission('compliance.finalize')) {
        return ['success' => false, 'error' => 'compliance.finalize permission required'];
    }
    if ($assignment['status'] !== 'finalized') {
        return ['success' => false, 'error' => 'assignment is not finalized'];
    }

    $r = compliance_assignment_set_status($user_id, $assignment_id, 'in_progress');
    if (($r['success'] ?? false)) {
        compliance_assignment_audit($assignment_id, $user_id, 'reopened', null, ['comment' => $comment]);
    }
    return $r;
}