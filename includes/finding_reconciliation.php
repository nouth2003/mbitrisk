<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * Risk/CE Reconciliation — Phase 6.
 *
 * The sanctioned relationship between a canonical Finding (project_findings) and a
 * canonical Risk, with an explicit Security/Risk review workflow. It NEVER mutates
 * Risk or CE directly: accepted_no_change leaves everything unchanged; only the
 * reviewer-initiated apply path triggers the canonical risk recompute
 * (ce_recalculate_risk → compute_ce_pipeline()).
 *
 * SoD: the reconciliation reviewer must differ from the Finding's creator
 * (project_findings.created_by — the compliance finalizer for compliance-origin
 * findings).
 */

require_once(realpath(__DIR__ . '/functions.php'));
require_once(realpath(__DIR__ . '/rbac_unified.php'));
require_once(realpath(__DIR__ . '/project_security.php'));
require_once(realpath(__DIR__ . '/project_findings.php'));

// Reconciliation state machine (Phase 6).
$GLOBALS['RECONCILIATION_TRANSITIONS'] = [
    'reconciliation_required' => ['in_review'],
    'in_review'               => ['accepted_no_change', 'risk_change_required'],
    'risk_change_required'    => ['applied'],
    'accepted_no_change'      => [],
    'applied'                 => [],
];

/**
 * Canonical audit-log object id for reconciliations (offset +5000).
 *
 * @param int $reconciliation_id
 * @return int
 */
function reconciliation_audit_object_id($reconciliation_id)
{
    return (int) $reconciliation_id + 5000;
}

/**
 * Write a reconciliation audit entry.
 *
 * @param int    $id
 * @param int    $user_id
 * @param string $action
 * @param mixed  $old
 * @param mixed  $new
 */
function reconciliation_audit($id, $user_id, $action, $old = null, $new = null)
{
    $detail = [];
    if ($old !== null) {
        $detail[] = 'old=' . (is_scalar($old) ? (string) $old : json_encode($old));
    }
    if ($new !== null) {
        $detail[] = 'new=' . (is_scalar($new) ? (string) $new : json_encode($new));
    }
    $message = 'Reconciliation ' . (int) $id . ' ' . $action . ' by username "' . ($_SESSION['user'] ?? '') . '"'
        . ($detail ? ' [' . implode('; ', $detail) . ']' : '') . '.';
    write_log(reconciliation_audit_object_id((int) $id), (int) $user_id, $message, 'finding_reconciliation');
}

/**
 * Whether a state transition is allowed.
 *
 * @param string $from
 * @param string $to
 * @return bool
 */
function reconciliation_transition_allowed($from, $to)
{
    $t = $GLOBALS['RECONCILIATION_TRANSITIONS'] ?? [];
    return isset($t[$from]) && in_array($to, $t[$from], true);
}

/**
 * Load a reconciliation with context.
 *
 * @param int $id
 * @return array|null
 */
function reconciliation_get($id)
{
    $id = (int) $id;
    if ($id <= 0) {
        return null;
    }
    $db = db_open();
    $stmt = $db->prepare(
        "SELECT r.*, f.project_id, f.source_type, f.source_id, f.title AS finding_title,
                f.status AS finding_status, f.severity AS finding_severity, f.created_by AS finding_created_by,
                f.risk_id AS finding_risk_id,
                p.center_id, p.team_id, p.name AS project_name
         FROM finding_risk_reconciliations r
         INNER JOIN project_findings f ON f.id = r.finding_id
         LEFT JOIN projects p ON p.value = f.project_id
         WHERE r.id = :id"
    );
    $stmt->bindParam(':id', $id, PDO::PARAM_INT);
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    db_close($db);
    return $row ?: null;
}

/**
 * List reconciliations within the user's project scope (SQL-side filtering).
 *
 * @param int   $user_id
 * @param array $filters project_id, state, finding_id, risk_id, reviewer_id
 * @return array
 */
function reconciliation_list($user_id, array $filters = [])
{
    $user_id = (int) $user_id;
    $where = [];
    $params = [];

    $scope = function_exists('project_scope_sql_filter') ? project_scope_sql_filter($user_id, 'p') : ['sql' => '', 'params' => []];
    if ($scope['sql'] !== '') {
        $where[] = $scope['sql'];
    }

    if (!empty($filters['project_id'])) {
        $where[] = 'f.project_id = :project_id';
        $params[':project_id'] = (int) $filters['project_id'];
    }
    if (!empty($filters['state'])) {
        $where[] = 'r.state = :state';
        $params[':state'] = (string) $filters['state'];
    }
    if (!empty($filters['finding_id'])) {
        $where[] = 'r.finding_id = :finding_id';
        $params[':finding_id'] = (int) $filters['finding_id'];
    }
    if (!empty($filters['risk_id'])) {
        $where[] = 'r.risk_id = :risk_id';
        $params[':risk_id'] = (int) $filters['risk_id'];
    }
    if (!empty($filters['reviewer_id'])) {
        $where[] = 'r.reviewer_id = :reviewer_id';
        $params[':reviewer_id'] = (int) $filters['reviewer_id'];
    }

    $db = db_open();
    $sql = "SELECT r.*, f.project_id, f.title AS finding_title, f.severity AS finding_severity,
                   f.status AS finding_status, f.source_type
            FROM finding_risk_reconciliations r
            INNER JOIN project_findings f ON f.id = r.finding_id
            LEFT JOIN projects p ON p.value = f.project_id";
    if ($where) {
        $sql .= ' WHERE ' . implode(' AND ', $where);
    }
    $sql .= ' ORDER BY r.id DESC';

    $stmt = $db->prepare($sql);
    foreach ($params as $k => $v) {
        $stmt->bindValue($k, $v);
    }
    $stmt->execute();
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    db_close($db);
    return $rows;
}

/**
 * Validate that a risk exists and belongs to the finding's project.
 *
 * @param int $risk_id
 * @param int $finding_project_id
 * @return string|null error string or null when valid
 */
function reconciliation_validate_risk($risk_id, $finding_project_id)
{
    $risk_id = (int) $risk_id;
    if ($risk_id <= 0) {
        return 'invalid risk_id';
    }
    $db = db_open();
    $stmt = $db->prepare('SELECT project_id FROM risks WHERE id = :id');
    $stmt->bindParam(':id', $risk_id, PDO::PARAM_INT);
    $stmt->execute();
    $riskProject = $stmt->fetchColumn();
    db_close($db);
    if ($riskProject === false) {
        return 'invalid risk_id';
    }
    // Cross-project rejection: an unassigned risk (project_id 0) cannot be reconciled
    // against a project-bound finding.
    if ((int) $riskProject !== (int) $finding_project_id) {
        return 'risk does not belong to the finding project';
    }
    return null;
}

/**
 * Defense-in-depth project-scope check for a reconciliation (finding's project).
 *
 * @param int   $user_id
 * @param array $rec reconciliation_get() row
 * @return bool
 */
function reconciliation_user_in_project_scope($user_id, $rec)
{
    $user_id = (int) $user_id;
    $project = function_exists('project_get') ? project_get((int) ($rec['project_id'] ?? 0)) : null;
    if ($project === null) {
        return false;
    }
    return project_in_user_scope($user_id, $project);
}

/**
 * Create a reconciliation (explicit reviewer initiation). Idempotent per (finding, risk).
 *
 * @param int $user_id
 * @param int $finding_id
 * @param int $risk_id
 * @return array{id:int|null, error:string|null, duplicate:bool}
 */
function reconciliation_create($user_id, $finding_id, $risk_id)
{
    $user_id = (int) $user_id;
    $finding_id = (int) $finding_id;
    $risk_id = (int) $risk_id;

    $finding = finding_get($finding_id);
    if ($finding === null) {
        return ['id' => null, 'error' => 'finding not found', 'duplicate' => false];
    }
    $findingProjectId = (int) $finding['project_id'];

    // Project scope (defense-in-depth; the API also authorizes).
    $findingProject = project_get($findingProjectId);
    if ($findingProject === null || !project_in_user_scope($user_id, $findingProject)) {
        return ['id' => null, 'error' => 'finding out of user scope', 'duplicate' => false];
    }

    $riskError = reconciliation_validate_risk($risk_id, $findingProjectId);
    if ($riskError !== null) {
        return ['id' => null, 'error' => $riskError, 'duplicate' => false];
    }

    // Idempotency: an existing reconciliation for the same (finding, risk) is returned.
    $db = db_open();
    $stmt = $db->prepare('SELECT id FROM finding_risk_reconciliations WHERE finding_id = :fid AND risk_id = :rid LIMIT 1');
    $stmt->bindParam(':fid', $finding_id, PDO::PARAM_INT);
    $stmt->bindParam(':rid', $risk_id, PDO::PARAM_INT);
    $stmt->execute();
    $existing = (int) $stmt->fetchColumn();
    if ($existing > 0) {
        db_close($db);
        return ['id' => $existing, 'error' => null, 'duplicate' => true];
    }

    $stmt = $db->prepare(
        'INSERT INTO finding_risk_reconciliations (finding_id, risk_id, state, created_by)
         VALUES (:finding_id, :risk_id, "reconciliation_required", :created_by)'
    );
    $stmt->bindParam(':finding_id', $finding_id, PDO::PARAM_INT);
    $stmt->bindParam(':risk_id', $risk_id, PDO::PARAM_INT);
    $stmt->bindParam(':created_by', $user_id, PDO::PARAM_INT);
    $stmt->execute();
    $id = (int) $db->lastInsertId();
    db_close($db);

    if ($id > 0) {
        reconciliation_audit($id, $user_id, 'created', null, ['finding' => $finding_id, 'risk' => $risk_id]);
    }
    return ['id' => $id, 'error' => null, 'duplicate' => false];
}

/**
 * Apply a validated state transition with a reviewer.
 *
 * @param int    $user_id
 * @param int    $id
 * @param string $to
 * @return array{success:bool, error:string|null}
 */
function reconciliation_set_state($user_id, $id, $to)
{
    $rec = reconciliation_get($id);
    if ($rec === null) {
        return ['success' => false, 'error' => 'reconciliation not found'];
    }
    $from = (string) $rec['state'];
    if (!reconciliation_transition_allowed($from, $to)) {
        return ['success' => false, 'error' => "invalid state transition {$from} -> {$to}"];
    }

    $db = db_open();
    $tsColumn = ['in_review' => 'reviewed_at', 'applied' => 'applied_at'][$to] ?? null;
    $sql = 'UPDATE finding_risk_reconciliations SET state = :state';
    if ($tsColumn) {
        $sql .= ", {$tsColumn} = NOW()";
    }
    $sql .= ' WHERE id = :id';
    $stmt = $db->prepare($sql);
    $stmt->bindParam(':state', $to);
    $stmt->bindParam(':id', $id, PDO::PARAM_INT);
    $stmt->execute();
    db_close($db);

    reconciliation_audit($id, $user_id, 'state:' . $from . '->' . $to, $from, $to);
    return ['success' => true, 'error' => null];
}

/**
 * Start review: reviewer takes ownership (reconciliation_required -> in_review).
 * SoD: reviewer must differ from the Finding creator.
 *
 * @param int $user_id
 * @param int $id
 * @return array{success:bool, error:string|null}
 */
function reconciliation_start($user_id, $id)
{
    $user_id = (int) $user_id;
    $rec = reconciliation_get($id);
    if ($rec === null) {
        return ['success' => false, 'error' => 'reconciliation not found'];
    }
    if (!reconciliation_user_in_project_scope($user_id, $rec)) {
        return ['success' => false, 'error' => 'reconciliation out of user scope'];
    }
    if ($rec['state'] !== 'reconciliation_required') {
        return ['success' => false, 'error' => 'reconciliation is not in reconciliation_required'];
    }
    // SoD: the reconciliation reviewer must differ from the Finding's creator.
    if ((int) $rec['finding_created_by'] === $user_id) {
        return ['success' => false, 'error' => 'finding submitter cannot review own reconciliation (segregation of duties)'];
    }

    $db = db_open();
    $stmt = $db->prepare('UPDATE finding_risk_reconciliations SET reviewer_id = :reviewer_id WHERE id = :id');
    $stmt->bindParam(':reviewer_id', $user_id, PDO::PARAM_INT);
    $stmt->bindParam(':id', $id, PDO::PARAM_INT);
    $stmt->execute();
    db_close($db);

    $r = reconciliation_set_state($user_id, $id, 'in_review');
    if (($r['success'] ?? false)) {
        reconciliation_audit($id, $user_id, 'started', null, ['reviewer' => $user_id]);
    }
    return $r;
}

/**
 * Record a decision (in_review -> accepted_no_change | risk_change_required).
 * Reviewer-only, SoD, rationale mandatory.
 *
 * @param int    $user_id
 * @param int    $id
 * @param string $decision
 * @param string $rationale
 * @return array{success:bool, error:string|null}
 */
function reconciliation_decision($user_id, $id, $decision, $rationale = '')
{
    $user_id = (int) $user_id;
    $rec = reconciliation_get($id);
    if ($rec === null) {
        return ['success' => false, 'error' => 'reconciliation not found'];
    }
    if (!reconciliation_user_in_project_scope($user_id, $rec)) {
        return ['success' => false, 'error' => 'reconciliation out of user scope'];
    }
    if ((int) $rec['reviewer_id'] !== $user_id) {
        return ['success' => false, 'error' => 'only the assigned reviewer can record a decision'];
    }
    if ($rec['state'] !== 'in_review') {
        return ['success' => false, 'error' => 'reconciliation is not in_review'];
    }
    if (!in_array($decision, ['accepted_no_change', 'risk_change_required'], true)) {
        return ['success' => false, 'error' => 'invalid decision'];
    }
    if (trim((string) $rationale) === '') {
        return ['success' => false, 'error' => 'rationale is required'];
    }

    $db = db_open();
    $stmt = $db->prepare(
        'UPDATE finding_risk_reconciliations SET decision = :decision, rationale = :rationale WHERE id = :id'
    );
    $stmt->bindParam(':decision', $decision);
    $stmt->bindParam(':rationale', $rationale);
    $stmt->bindParam(':id', $id, PDO::PARAM_INT);
    $stmt->execute();
    db_close($db);

    $r = reconciliation_set_state($user_id, $id, $decision);
    if (($r['success'] ?? false)) {
        reconciliation_audit($id, $user_id, 'decision:' . $decision, null, ['rationale' => $rationale]);
    }
    return $r;
}

/**
 * Apply a risk-change reconciliation (risk_change_required -> applied).
 *
 * The actual Risk change (likelihood/impact/OCE) and the resulting CE recomputation are
 * performed by the REVIEWER through the canonical Risk module (which invokes
 * compute_ce_pipeline()). The reconciliation is the decision/approval record: it verifies
 * the affected Risk is still valid and accessible, then marks the reconciliation applied.
 * Reconciliation code NEVER computes CE or mutates risk_scoring / risk_control_effectiveness.
 *
 * @param int $user_id
 * @param int $id
 * @return array{success:bool, error:string|null}
 */
function reconciliation_apply($user_id, $id)
{
    $user_id = (int) $user_id;
    $rec = reconciliation_get($id);
    if ($rec === null) {
        return ['success' => false, 'error' => 'reconciliation not found'];
    }
    if (!reconciliation_user_in_project_scope($user_id, $rec)) {
        return ['success' => false, 'error' => 'reconciliation out of user scope'];
    }
    if ((int) $rec['reviewer_id'] !== $user_id) {
        return ['success' => false, 'error' => 'only the assigned reviewer can apply'];
    }
    if ($rec['state'] !== 'risk_change_required') {
        return ['success' => false, 'error' => 'reconciliation is not risk_change_required'];
    }
    if (($rec['decision'] ?? '') !== 'risk_change_required') {
        return ['success' => false, 'error' => 'no risk-change decision recorded'];
    }
    // The affected Risk must still be valid and in the finding's project.
    $riskError = reconciliation_validate_risk((int) $rec['risk_id'], (int) $rec['project_id']);
    if ($riskError !== null) {
        return ['success' => false, 'error' => 'risk no longer valid; reconciliation not applied'];
    }

    $r = reconciliation_set_state($user_id, $id, 'applied');
    if (($r['success'] ?? false)) {
        reconciliation_audit($id, $user_id, 'applied', null, ['risk' => (int) $rec['risk_id']]);
    }
    return $r;
}