<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * Project Findings & Remediation (Phase 4).
 *
 * Architectural rules honored:
 *   - Findings reference, never duplicate: risks (risks.id), Governance
 *     controls (framework_controls.id), the canonical Exception model
 *     (document_exceptions.id) and the canonical evidence store
 *     (compliance_files ref_type='finding').
 *   - Finding create/update NEVER mutates risk score / OCE / CE.
 *   - All status transitions are validated server-side.
 *   - Unified RBAC + project scope enforced by the API layer.
 *   - Audit via the canonical audit_log (finding_id + 3000, log_type 'finding').
 */

require_once(realpath(__DIR__ . '/functions.php'));
require_once(realpath(__DIR__ . '/rbac_unified.php'));
require_once(realpath(__DIR__ . '/project_security.php'));

// Finding severities (controlled configuration).
$GLOBALS['PROJECT_FINDING_SEVERITIES'] = ['informational', 'low', 'medium', 'high', 'critical'];

// Finding source types (controlled).
$GLOBALS['PROJECT_FINDING_SOURCES'] = ['assessment', 'security_test', 'compliance', 'security_review', 'manual_review'];

// Allowed status transitions (server-side enforced).
$GLOBALS['PROJECT_FINDING_TRANSITIONS'] = [
    'open'            => ['assigned', 'in_remediation'],
    'assigned'        => ['in_remediation', 'open'],
    'in_remediation'  => ['ready_for_retest', 'assigned', 'open'],
    'ready_for_retest' => ['retest_failed', 'retest_passed'],
    'retest_failed'   => ['in_remediation'],
    'retest_passed'   => ['pending_review'],
    'pending_review'  => ['closed', 'in_remediation'],
    'closed'          => ['reopened'],
    'reopened'        => ['in_remediation', 'assigned'],
];

/**
 * Canonical audit-log object id for findings (offset +3000, log_type 'finding').
 *
 * @param int $finding_id
 * @return int
 */
function finding_audit_log_object_id($finding_id)
{
    return (int) $finding_id + 3000;
}

/**
 * @param string $from
 * @param string $to
 * @return bool
 */
function finding_transition_allowed($from, $to)
{
    $transitions = $GLOBALS['PROJECT_FINDING_TRANSITIONS'] ?? [];
    return isset($transitions[$from]) && in_array($to, $transitions[$from], true);
}

/**
 * Write a finding audit entry.
 *
 * @param int    $finding_id
 * @param int    $user_id
 * @param string $action
 * @param mixed  $old
 * @param mixed  $new
 * @return void
 */
function finding_audit($finding_id, $user_id, $action, $old = null, $new = null)
{
    $detail = [];
    if ($old !== null) {
        $detail[] = 'old=' . (is_scalar($old) ? (string) $old : json_encode($old));
    }
    if ($new !== null) {
        $detail[] = 'new=' . (is_scalar($new) ? (string) $new : json_encode($new));
    }
    $message = 'Finding ' . (int) $finding_id . ' ' . $action . ' by username "' . ($_SESSION['user'] ?? '') . '"'
        . ($detail ? ' [' . implode('; ', $detail) . ']' : '') . '.';
    write_log(finding_audit_log_object_id((int) $finding_id), (int) $user_id, $message, 'finding');
}

/**
 * Load a finding.
 *
 * @param int $finding_id
 * @return array|null
 */
function finding_get($finding_id)
{
    $finding_id = (int) $finding_id;
    if ($finding_id <= 0) {
        return null;
    }
    $db = db_open();
    $stmt = $db->prepare('SELECT * FROM project_findings WHERE id = :id');
    $stmt->bindParam(':id', $finding_id, PDO::PARAM_INT);
    $stmt->execute();
    $finding = $stmt->fetch(PDO::FETCH_ASSOC);
    db_close($db);
    return $finding ?: null;
}

/**
 * List findings for a project (SQL-side filtering; no N+1).
 *
 * @param int   $project_id
 * @param array $filters status, severity, owner_id
 * @return array
 */
function finding_list($project_id, array $filters = [])
{
    $project_id = (int) $project_id;
    $where = ['project_id = :project_id'];
    $params = [':project_id' => $project_id];

    if (!empty($filters['status'])) {
        $where[] = 'status = :status';
        $params[':status'] = (string) $filters['status'];
    }
    if (!empty($filters['severity'])) {
        $where[] = 'severity = :severity';
        $params[':severity'] = (string) $filters['severity'];
    }
    if (!empty($filters['owner_id'])) {
        $where[] = 'owner_id = :owner_id';
        $params[':owner_id'] = (int) $filters['owner_id'];
    }

    $db = db_open();
    $stmt = $db->prepare('SELECT * FROM project_findings WHERE ' . implode(' AND ', $where) . ' ORDER BY id DESC');
    foreach ($params as $k => $v) {
        $stmt->bindValue($k, $v);
    }
    $stmt->execute();
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    db_close($db);
    return $rows;
}

/**
 * Validate that a referenced object exists.
 *
 * @param string      $type  'risk'|'control'|'assessment'|'exception'|'user'
 * @param int|null    $id
 * @param int|null    $project_id for 'assessment' (must belong to project)
 * @return string|null error string or null when valid
 */
function finding_validate_reference($type, $id, $project_id = null)
{
    $id = (int) $id;
    if ($id <= 0) {
        return null;
    }
    $db = db_open();
    switch ($type) {
        case 'risk':
            $stmt = $db->prepare('SELECT id FROM risks WHERE id = :id');
            break;
        case 'control':
            $stmt = $db->prepare('SELECT id FROM framework_controls WHERE id = :id AND deleted = 0');
            break;
        case 'assessment':
            $stmt = $db->prepare('SELECT id FROM project_security_assessments WHERE id = :id AND project_id = :project_id');
            $stmt->bindParam(':project_id', $project_id, PDO::PARAM_INT);
            break;
        case 'exception':
            $stmt = $db->prepare('SELECT value FROM document_exceptions WHERE value = :id');
            break;
        case 'user':
            $stmt = $db->prepare('SELECT value FROM `user` WHERE value = :id');
            break;
        default:
            db_close($db);
            return 'invalid reference type';
    }
    $stmt->bindParam(':id', $id, PDO::PARAM_INT);
    $stmt->execute();
    $found = (int) $stmt->fetchColumn() > 0;
    db_close($db);
    return $found ? null : "invalid {$type} reference";
}

/**
 * Create a finding.
 *
 * @param int   $user_id
 * @param int   $project_id
 * @param array $data
 * @return array{id:int|null, error:string|null}
 */
function finding_create($user_id, $project_id, array $data)
{
    $user_id = (int) $user_id;
    $project_id = (int) $project_id;
    if (project_get($project_id) === null) {
        return ['id' => null, 'error' => 'project not found'];
    }

    $title = trim((string) ($data['title'] ?? ''));
    if ($title === '') {
        return ['id' => null, 'error' => 'title is required'];
    }

    $sourceType = (string) ($data['source_type'] ?? 'manual_review');
    if (!in_array($sourceType, $GLOBALS['PROJECT_FINDING_SOURCES'] ?? [], true)) {
        return ['id' => null, 'error' => 'invalid source_type'];
    }
    $severity = (string) ($data['severity'] ?? 'medium');
    if (!in_array($severity, $GLOBALS['PROJECT_FINDING_SEVERITIES'] ?? [], true)) {
        return ['id' => null, 'error' => 'invalid severity'];
    }
    $sourceId = isset($data['source_id']) ? (int) $data['source_id'] : 0;

    // Idempotency: a non-closed finding with the same project + source + title
    // is returned as-is on retry (no duplicate findings).
    $db = db_open();
    $stmt = $db->prepare(
        'SELECT id FROM project_findings
         WHERE project_id = :project_id AND title = :title AND source_type = :source_type
           AND status != "closed"
           AND ((source_id = :source_id) OR (source_id IS NULL AND :source_id IS NULL))
         ORDER BY id ASC LIMIT 1'
    );
    $stmt->bindParam(':project_id', $project_id, PDO::PARAM_INT);
    $stmt->bindParam(':title', $title);
    $stmt->bindParam(':source_type', $sourceType);
    $stmt->bindValue(':source_id', $sourceId > 0 ? $sourceId : null, $sourceId > 0 ? PDO::PARAM_INT : PDO::PARAM_NULL);
    $stmt->execute();
    $existingId = (int) $stmt->fetchColumn();
    db_close($db);
    if ($existingId > 0) {
        return ['id' => $existingId, 'error' => null, 'duplicate' => true];
    }

    $riskId = isset($data['risk_id']) ? (int) $data['risk_id'] : 0;
    $controlId = isset($data['control_id']) ? (int) $data['control_id'] : 0;
    $assessmentId = isset($data['assessment_id']) ? (int) $data['assessment_id'] : 0;
    $exceptionId = isset($data['exception_id']) ? (int) $data['exception_id'] : 0;
    $ownerId = isset($data['owner_id']) ? (int) $data['owner_id'] : 0;
    $dueDate = isset($data['due_date']) && $data['due_date'] !== '' ? (string) $data['due_date'] : null;

    foreach ([
        'risk' => $riskId,
        'control' => $controlId,
        'assessment' => $assessmentId,
        'exception' => $exceptionId,
    ] as $type => $id) {
        if ($id > 0) {
            $err = finding_validate_reference($type, $id, $project_id);
            if ($err !== null) {
                return ['id' => null, 'error' => $err];
            }
        }
    }
    if ($ownerId > 0 && finding_validate_reference('user', $ownerId) !== null) {
        return ['id' => null, 'error' => 'invalid owner_id'];
    }
    if ($dueDate !== null) {
        $dt = DateTime::createFromFormat('Y-m-d', $dueDate);
        if ($dt === false || $dt->format('Y-m-d') !== $dueDate) {
            return ['id' => null, 'error' => 'invalid due_date'];
        }
    }

    $db = db_open();
    $stmt = $db->prepare(
        'INSERT INTO project_findings
            (project_id, assessment_id, assessment_item_id, risk_id, control_id, exception_id,
             source_type, source_id, title, description, severity, status, owner_id, due_date, created_by)
         VALUES
            (:project_id, :assessment_id, :assessment_item_id, :risk_id, :control_id, :exception_id,
             :source_type, :source_id, :title, :description, :severity, "open", :owner_id, :due_date, :created_by)'
    );
    $stmt->bindParam(':project_id', $project_id, PDO::PARAM_INT);
    $stmt->bindValue(':assessment_id', $assessmentId > 0 ? $assessmentId : null, $assessmentId > 0 ? PDO::PARAM_INT : PDO::PARAM_NULL);
    $stmt->bindValue(':assessment_item_id', isset($data['assessment_item_id']) ? (int) $data['assessment_item_id'] : null, isset($data['assessment_item_id']) && (int) $data['assessment_item_id'] > 0 ? PDO::PARAM_INT : PDO::PARAM_NULL);
    $stmt->bindValue(':risk_id', $riskId > 0 ? $riskId : null, $riskId > 0 ? PDO::PARAM_INT : PDO::PARAM_NULL);
    $stmt->bindValue(':control_id', $controlId > 0 ? $controlId : null, $controlId > 0 ? PDO::PARAM_INT : PDO::PARAM_NULL);
    $stmt->bindValue(':exception_id', $exceptionId > 0 ? $exceptionId : null, $exceptionId > 0 ? PDO::PARAM_INT : PDO::PARAM_NULL);
    $stmt->bindParam(':source_type', $sourceType);
    $stmt->bindValue(':source_id', isset($data['source_id']) && (int) $data['source_id'] > 0 ? (int) $data['source_id'] : null, isset($data['source_id']) && (int) $data['source_id'] > 0 ? PDO::PARAM_INT : PDO::PARAM_NULL);
    $stmt->bindParam(':title', $title);
    $description = $data['description'] ?? null;
    $stmt->bindParam(':description', $description);
    $stmt->bindParam(':severity', $severity);
    $stmt->bindValue(':owner_id', $ownerId > 0 ? $ownerId : null, $ownerId > 0 ? PDO::PARAM_INT : PDO::PARAM_NULL);
    $stmt->bindValue(':due_date', $dueDate, $dueDate === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
    $stmt->bindParam(':created_by', $user_id, PDO::PARAM_INT);
    $stmt->execute();
    $findingId = (int) $db->lastInsertId();
    db_close($db);

    if ($findingId > 0) {
        finding_audit($findingId, $user_id, 'created', null, ['severity' => $severity, 'source_type' => $sourceType]);
    }
    return ['id' => $findingId, 'error' => null];
}

/**
 * Update finding metadata (title/description/severity/due_date/references).
 * Status is changed only through the transition functions.
 *
 * @param int   $user_id
 * @param int   $finding_id
 * @param array $data
 * @return array{success:bool, error:string|null}
 */
function finding_update($user_id, $finding_id, array $data)
{
    $user_id = (int) $user_id;
    $finding_id = (int) $finding_id;
    $finding = finding_get($finding_id);
    if ($finding === null) {
        return ['success' => false, 'error' => 'finding not found'];
    }

    $set = [];
    $params = [':id' => $finding_id];

    if (array_key_exists('title', $data)) {
        $title = trim((string) $data['title']);
        if ($title === '') {
            return ['success' => false, 'error' => 'title cannot be empty'];
        }
        $set[] = 'title = :title';
        $params[':title'] = $title;
    }
    if (array_key_exists('description', $data)) {
        $set[] = 'description = :description';
        $params[':description'] = $data['description'];
    }
    if (array_key_exists('severity', $data)) {
        $severity = (string) $data['severity'];
        if (!in_array($severity, $GLOBALS['PROJECT_FINDING_SEVERITIES'] ?? [], true)) {
            return ['success' => false, 'error' => 'invalid severity'];
        }
        $set[] = 'severity = :severity';
        $params[':severity'] = $severity;
    }
    if (array_key_exists('due_date', $data)) {
        $dueDate = $data['due_date'] === '' ? null : (string) $data['due_date'];
        if ($dueDate !== null) {
            $dt = DateTime::createFromFormat('Y-m-d', $dueDate);
            if ($dt === false || $dt->format('Y-m-d') !== $dueDate) {
                return ['success' => false, 'error' => 'invalid due_date'];
            }
        }
        $set[] = 'due_date = :due_date';
        $params[':due_date'] = $dueDate;
    }
    if (array_key_exists('risk_id', $data)) {
        $riskId = (int) $data['risk_id'];
        if ($riskId > 0 && finding_validate_reference('risk', $riskId) !== null) {
            return ['success' => false, 'error' => 'invalid risk_id'];
        }
        $set[] = 'risk_id = :risk_id';
        $params[':risk_id'] = $riskId > 0 ? $riskId : null;
    }
    if (array_key_exists('control_id', $data)) {
        $controlId = (int) $data['control_id'];
        if ($controlId > 0 && finding_validate_reference('control', $controlId) !== null) {
            return ['success' => false, 'error' => 'invalid control_id'];
        }
        $set[] = 'control_id = :control_id';
        $params[':control_id'] = $controlId > 0 ? $controlId : null;
    }
    if (array_key_exists('exception_id', $data)) {
        $exceptionId = (int) $data['exception_id'];
        if ($exceptionId > 0 && finding_validate_reference('exception', $exceptionId) !== null) {
            return ['success' => false, 'error' => 'invalid exception_id'];
        }
        $set[] = 'exception_id = :exception_id';
        $params[':exception_id'] = $exceptionId > 0 ? $exceptionId : null;
    }

    if (!$set) {
        return ['success' => false, 'error' => 'no fields to update'];
    }

    $db = db_open();
    $stmt = $db->prepare('UPDATE project_findings SET ' . implode(', ', $set) . ' WHERE id = :id');
    foreach ($params as $k => $v) {
        $stmt->bindValue($k, $v, $v === null ? PDO::PARAM_NULL : (is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR));
    }
    $stmt->execute();
    db_close($db);

    finding_audit($finding_id, $user_id, 'updated', null, array_keys($data));
    return ['success' => true, 'error' => null];
}

/**
 * Apply a validated status transition.
 *
 * @param int    $user_id
 * @param int    $finding_id
 * @param string $to
 * @param string $note
 * @return array{success:bool, error:string|null}
 */
function finding_set_status($user_id, $finding_id, $to, $note = '')
{
    $user_id = (int) $user_id;
    $finding_id = (int) $finding_id;
    $finding = finding_get($finding_id);
    if ($finding === null) {
        return ['success' => false, 'error' => 'finding not found'];
    }
    $from = (string) $finding['status'];
    if (!finding_transition_allowed($from, $to)) {
        return ['success' => false, 'error' => "invalid status transition {$from} -> {$to}"];
    }

    $db = db_open();
    $stmt = $db->prepare('UPDATE project_findings SET status = :status, updated_at = NOW() WHERE id = :id');
    $stmt->bindParam(':status', $to);
    $stmt->bindParam(':id', $finding_id, PDO::PARAM_INT);
    $stmt->execute();
    if ($to === 'closed') {
        $stmt = $db->prepare('UPDATE project_findings SET closed_at = NOW(), closed_by = :by WHERE id = :id');
        $stmt->bindParam(':by', $user_id, PDO::PARAM_INT);
        $stmt->bindParam(':id', $finding_id, PDO::PARAM_INT);
        $stmt->execute();
    }
    db_close($db);

    finding_audit($finding_id, $user_id, 'status:' . $from . '->' . $to, $from, $to . ($note !== '' ? ' (' . $note . ')' : ''));
    return ['success' => true, 'error' => null];
}

/**
 * Assign the finding owner (and optionally transition open -> assigned).
 *
 * @param int $user_id
 * @param int $finding_id
 * @param int $owner_id
 * @return array{success:bool, error:string|null}
 */
function finding_assign($user_id, $finding_id, $owner_id)
{
    $user_id = (int) $user_id;
    $finding_id = (int) $finding_id;
    $owner_id = (int) $owner_id;
    if ($owner_id <= 0 || finding_validate_reference('user', $owner_id) !== null) {
        return ['success' => false, 'error' => 'invalid owner_id'];
    }
    $finding = finding_get($finding_id);
    if ($finding === null) {
        return ['success' => false, 'error' => 'finding not found'];
    }
    $oldOwner = (int) $finding['owner_id'];

    $db = db_open();
    $stmt = $db->prepare('UPDATE project_findings SET owner_id = :owner_id WHERE id = :id');
    $stmt->bindParam(':owner_id', $owner_id, PDO::PARAM_INT);
    $stmt->bindParam(':id', $finding_id, PDO::PARAM_INT);
    $stmt->execute();
    db_close($db);

    // Auto-promote open -> assigned (allowed transition).
    if ($finding['status'] === 'open') {
        finding_set_status($user_id, $finding_id, 'assigned', 'owner assigned');
    }

    finding_audit($finding_id, $user_id, 'assigned', $oldOwner, $owner_id);
    return ['success' => true, 'error' => null];
}

/**
 * Whether all remediations for a finding are completed (vacuously true if none).
 *
 * @param int $finding_id
 * @return bool
 */
function finding_remediations_all_completed($finding_id)
{
    $finding_id = (int) $finding_id;
    $db = db_open();
    $stmt = $db->prepare('SELECT COUNT(*) FROM project_finding_remediations WHERE finding_id = :finding_id AND status != "completed"');
    $stmt->bindParam(':finding_id', $finding_id, PDO::PARAM_INT);
    $stmt->execute();
    $incomplete = (int) $stmt->fetchColumn();
    db_close($db);
    return $incomplete === 0;
}

/**
 * Create a remediation action for a finding.
 *
 * @param int   $user_id
 * @param int   $finding_id
 * @param array $data description, owner_id, due_date
 * @return array{id:int|null, error:string|null}
 */
function finding_remediation_create($user_id, $finding_id, array $data)
{
    $user_id = (int) $user_id;
    $finding_id = (int) $finding_id;
    if (finding_get($finding_id) === null) {
        return ['id' => null, 'error' => 'finding not found'];
    }
    $description = trim((string) ($data['description'] ?? ''));
    if ($description === '') {
        return ['id' => null, 'error' => 'description is required'];
    }
    $ownerId = isset($data['owner_id']) ? (int) $data['owner_id'] : 0;
    if ($ownerId > 0 && finding_validate_reference('user', $ownerId) !== null) {
        return ['id' => null, 'error' => 'invalid owner_id'];
    }
    $dueDate = isset($data['due_date']) && $data['due_date'] !== '' ? (string) $data['due_date'] : null;
    if ($dueDate !== null) {
        $dt = DateTime::createFromFormat('Y-m-d', $dueDate);
        if ($dt === false || $dt->format('Y-m-d') !== $dueDate) {
            return ['id' => null, 'error' => 'invalid due_date'];
        }
    }

    $db = db_open();
    try {
        $stmt = $db->prepare(
            'INSERT INTO project_finding_remediations (finding_id, description, owner_id, due_date)
             VALUES (:finding_id, :description, :owner_id, :due_date)'
        );
        $stmt->bindParam(':finding_id', $finding_id, PDO::PARAM_INT);
        $stmt->bindParam(':description', $description);
        $stmt->bindValue(':owner_id', $ownerId > 0 ? $ownerId : null, $ownerId > 0 ? PDO::PARAM_INT : PDO::PARAM_NULL);
        $stmt->bindValue(':due_date', $dueDate, $dueDate === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->execute();
    } catch (PDOException $e) {
        db_close($db);
        if ($e->getCode() === '23000') {
            return ['id' => null, 'error' => 'duplicate remediation (identical action already exists)'];
        }
        return ['id' => null, 'error' => 'failed to create remediation'];
    }
    $id = (int) $db->lastInsertId();
    db_close($db);

    if ($id > 0) {
        finding_audit($finding_id, $user_id, 'remediation_created', null, ['remediation_id' => $id]);
    }
    return ['id' => $id, 'error' => null];
}

/**
 * List remediations for a finding.
 *
 * @param int $finding_id
 * @return array
 */
function finding_remediation_list($finding_id)
{
    $finding_id = (int) $finding_id;
    $db = db_open();
    $stmt = $db->prepare('SELECT * FROM project_finding_remediations WHERE finding_id = :finding_id ORDER BY sort_order ASC, id ASC');
    $stmt->bindParam(':finding_id', $finding_id, PDO::PARAM_INT);
    $stmt->execute();
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    db_close($db);
    return $rows;
}

/**
 * Update a remediation (description/owner/due_date) or mark completed.
 *
 * @param int   $user_id
 * @param int   $remediation_id
 * @param array $data description, owner_id, due_date, status('completed'|'in_progress'|'open')
 * @return array{success:bool, error:string|null}
 */
function finding_remediation_update($user_id, $remediation_id, array $data)
{
    $user_id = (int) $user_id;
    $remediation_id = (int) $remediation_id;
    $db = db_open();
    $stmt = $db->prepare('SELECT * FROM project_finding_remediations WHERE id = :id');
    $stmt->bindParam(':id', $remediation_id, PDO::PARAM_INT);
    $stmt->execute();
    $remediation = $stmt->fetch(PDO::FETCH_ASSOC);
    if (empty($remediation)) {
        db_close($db);
        return ['success' => false, 'error' => 'remediation not found'];
    }
    $findingId = (int) $remediation['finding_id'];

    $set = [];
    $params = [':id' => $remediation_id];

    if (array_key_exists('description', $data)) {
        $set[] = 'description = :description';
        $params[':description'] = (string) $data['description'];
    }
    if (array_key_exists('owner_id', $data)) {
        $ownerId = (int) $data['owner_id'];
        if ($ownerId > 0 && finding_validate_reference('user', $ownerId) !== null) {
            db_close($db);
            return ['success' => false, 'error' => 'invalid owner_id'];
        }
        $set[] = 'owner_id = :owner_id';
        $params[':owner_id'] = $ownerId > 0 ? $ownerId : null;
    }
    if (array_key_exists('due_date', $data)) {
        $dueDate = $data['due_date'] === '' ? null : (string) $data['due_date'];
        if ($dueDate !== null) {
            $dt = DateTime::createFromFormat('Y-m-d', $dueDate);
            if ($dt === false || $dt->format('Y-m-d') !== $dueDate) {
                db_close($db);
                return ['success' => false, 'error' => 'invalid due_date'];
            }
        }
        $set[] = 'due_date = :due_date';
        $params[':due_date'] = $dueDate;
    }
    if (array_key_exists('status', $data)) {
        $status = (string) $data['status'];
        if (!in_array($status, ['open', 'in_progress', 'completed'], true)) {
            db_close($db);
            return ['success' => false, 'error' => 'invalid remediation status'];
        }
        $set[] = 'status = :status';
        $params[':status'] = $status;
        if ($status === 'completed') {
            $set[] = 'completed_at = NOW()';
            $set[] = 'completed_by = :completed_by';
            $params[':completed_by'] = $user_id;
        } else {
            $set[] = 'completed_at = NULL';
            $set[] = 'completed_by = NULL';
        }
    }

    if (!$set) {
        db_close($db);
        return ['success' => false, 'error' => 'no fields to update'];
    }

    $stmt = $db->prepare('UPDATE project_finding_remediations SET ' . implode(', ', $set) . ' WHERE id = :id');
    foreach ($params as $k => $v) {
        $stmt->bindValue($k, $v, $v === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
    }
    $stmt->execute();
    db_close($db);

    finding_audit($findingId, $user_id, 'remediation_updated', null, ['remediation_id' => $remediation_id, 'fields' => array_keys($data)]);
    return ['success' => true, 'error' => null];
}

/**
 * List retest records for a finding.
 *
 * @param int $finding_id
 * @return array
 */
function finding_retests_list($finding_id)
{
    $finding_id = (int) $finding_id;
    $db = db_open();
    $stmt = $db->prepare('SELECT id, result, comment, reviewer_id, retested_at FROM project_finding_retests WHERE finding_id = :finding_id ORDER BY id DESC');
    $stmt->bindParam(':finding_id', $finding_id, PDO::PARAM_INT);
    $stmt->execute();
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    db_close($db);
    return $rows;
}

/**
 * Record a retest result. Requires the finding to be READY_FOR_RETEST and all
 * remediations completed; transitions to retest_passed/retest_failed.
 *
 * @param int    $user_id
 * @param int    $finding_id
 * @param string $result 'pass'|'fail'
 * @param string $comment
 * @return array{success:bool, error:string|null}
 */
function finding_retest($user_id, $finding_id, $result, $comment = '')
{
    $user_id = (int) $user_id;
    $finding_id = (int) $finding_id;
    $result = (string) $result;
    if (!in_array($result, ['pass', 'fail'], true)) {
        return ['success' => false, 'error' => 'invalid retest result'];
    }
    $finding = finding_get($finding_id);
    if ($finding === null) {
        return ['success' => false, 'error' => 'finding not found'];
    }
    if ($finding['status'] !== 'ready_for_retest') {
        return ['success' => false, 'error' => 'finding is not ready_for_retest'];
    }
    if (!finding_remediations_all_completed($finding_id)) {
        return ['success' => false, 'error' => 'incomplete remediations must be completed before retest'];
    }

    $db = db_open();
    $stmt = $db->prepare('INSERT INTO project_finding_retests (finding_id, result, comment, reviewer_id) VALUES (:finding_id, :result, :comment, :reviewer_id)');
    $stmt->bindParam(':finding_id', $finding_id, PDO::PARAM_INT);
    $stmt->bindParam(':result', $result);
    $stmt->bindParam(':comment', $comment);
    $stmt->bindParam(':reviewer_id', $user_id, PDO::PARAM_INT);
    $stmt->execute();
    db_close($db);

    $to = $result === 'pass' ? 'retest_passed' : 'retest_failed';
    return finding_set_status($user_id, $finding_id, $to, $comment);
}

/**
 * Review a finding in pending_review: approve -> closed, reject -> in_remediation.
 *
 * @param int    $user_id
 * @param int    $finding_id
 * @param string $decision 'approve'|'reject'
 * @param string $comment
 * @return array{success:bool, error:string|null}
 */
function finding_review($user_id, $finding_id, $decision, $comment = '')
{
    $user_id = (int) $user_id;
    $finding_id = (int) $finding_id;
    $decision = (string) $decision;
    $finding = finding_get($finding_id);
    if ($finding === null) {
        return ['success' => false, 'error' => 'finding not found'];
    }
    if ($finding['status'] !== 'pending_review') {
        return ['success' => false, 'error' => 'finding is not pending_review'];
    }
    if ($decision === 'approve') {
        if (!finding_remediations_all_completed($finding_id)) {
            return ['success' => false, 'error' => 'incomplete remediations must be completed before closing'];
        }
        return finding_set_status($user_id, $finding_id, 'closed', $comment);
    }
    if ($decision === 'reject') {
        return finding_set_status($user_id, $finding_id, 'in_remediation', $comment);
    }
    return ['success' => false, 'error' => 'invalid review decision'];
}

/**
 * Close a finding (alias for review approve; requires workflow satisfied).
 *
 * @param int    $user_id
 * @param int    $finding_id
 * @param string $note
 * @return array{success:bool, error:string|null}
 */
function finding_close($user_id, $finding_id, $note = '')
{
    return finding_review($user_id, $finding_id, 'approve', $note);
}

/**
 * Reopen a closed finding.
 *
 * @param int    $user_id
 * @param int    $finding_id
 * @param string $note
 * @return array{success:bool, error:string|null}
 */
function finding_reopen($user_id, $finding_id, $note = '')
{
    $user_id = (int) $user_id;
    $finding_id = (int) $finding_id;
    $finding = finding_get($finding_id);
    if ($finding === null) {
        return ['success' => false, 'error' => 'finding not found'];
    }
    $result = finding_set_status($user_id, $finding_id, 'reopened', $note);
    if (($result['success'] ?? false)) {
        // Clear closure markers; reopened findings start back in remediation/assignment.
        $db = db_open();
        $db->exec('UPDATE project_findings SET closed_at = NULL, closed_by = NULL WHERE id = ' . (int) $finding_id);
        db_close($db);
    }
    return $result;
}