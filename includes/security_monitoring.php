<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * Post-Production Security Monitoring & Reassessment — Phase 8.
 *
 * Operational orchestration and reassessment layer. It answers:
 *   "After a project goes live, how does MBITRisk know when its security
 *    posture needs to be reviewed again?"
 *
 * Architectural rules honored (Phase 8 §1/§2):
 *   - Phase 8 NEVER writes risk_scoring, risk_control_effectiveness,
 *     framework_control_test_results, project_findings,
 *     finding_risk_reconciliations, or security_gate decisions.
 *   - Phase 8 NEVER calls compute_ce_pipeline() and never computes Risk/CE.
 *   - Phase 8 records monitoring events, triggers, reassessment requests, and
 *     immutable posture snapshots (references/aggregates/fingerprints only).
 *   - Phase 8 invokes canonical services for changes (e.g. security_gate_reopen
 *     for gate re-entry); it never approves a gate directly.
 *   - Unified RBAC + project scope + state + SoD on every operation.
 */

require_once(realpath(__DIR__ . '/functions.php'));
require_once(realpath(__DIR__ . '/rbac_unified.php'));
require_once(realpath(__DIR__ . '/project_security.php'));
require_once(realpath(__DIR__ . '/project_intake.php'));
require_once(realpath(__DIR__ . '/project_assessment.php'));
require_once(realpath(__DIR__ . '/project_findings.php'));
require_once(realpath(__DIR__ . '/finding_reconciliation.php'));
require_once(realpath(__DIR__ . '/compliance_assignment.php'));
require_once(realpath(__DIR__ . '/security_gate.php'));

// Monitoring status state machine.
$GLOBALS['SECURITY_MONITORING_STATUS_TRANSITIONS'] = [
    'active'              => ['review_due', 'reassessment_required', 'under_review', 'suspended'],
    'review_due'          => ['active', 'reassessment_required', 'under_review', 'suspended'],
    'reassessment_required' => ['active', 'under_review', 'suspended'],
    'under_review'        => ['active', 'reassessment_required', 'suspended'],
    'suspended'           => ['active'],
];

// Reassessment request state machine.
$GLOBALS['SECURITY_REASSESSMENT_STATUS_TRANSITIONS'] = [
    'required'     => ['assigned', 'cancelled'],
    'assigned'     => ['in_progress', 'cancelled'],
    'in_progress'  => ['submitted', 'cancelled'],
    'submitted'    => ['under_review'],
    'under_review' => ['completed', 'in_progress'],
    'completed'    => [],
    'cancelled'    => [],
];

$GLOBALS['SECURITY_REASSESSMENT_TYPES'] = ['periodic_review', 'triggered_reassessment'];

// Reconciliation terminal states (Phase 6) — a non-terminal state is material.
$GLOBALS['SECURITY_MONITORING_RECONCILIATION_TERMINAL'] = ['accepted_no_change', 'applied'];

// Finding severities that are material for monitoring (aligns with gate policy).
$GLOBALS['SECURITY_MONITORING_CRITICAL_SEVERITIES'] = ['critical'];

// Finding statuses considered open/material.
$GLOBALS['SECURITY_MONITORING_FINDING_OPEN'] = ['open', 'reopened'];

/**
 * Canonical audit-log object id for security monitoring (offset +7000).
 *
 * @param int $monitoring_id
 * @return int
 */
function security_monitoring_audit_object_id($monitoring_id)
{
    return (int) $monitoring_id + 7000;
}

/**
 * Write a security-monitoring audit entry (canonical audit_log, log_type 'security_monitoring').
 *
 * @param int    $monitoring_id
 * @param int    $user_id
 * @param string $action
 * @param mixed  $old
 * @param mixed  $new
 */
function security_monitoring_audit($monitoring_id, $user_id, $action, $old = null, $new = null)
{
    $detail = [];
    if ($old !== null) {
        $detail[] = 'old=' . (is_scalar($old) ? (string) $old : json_encode($old));
    }
    if ($new !== null) {
        $detail[] = 'new=' . (is_scalar($new) ? (string) $new : json_encode($new));
    }
    $message = 'Security monitoring ' . (int) $monitoring_id . ' ' . $action . ' by username "' . ($_SESSION['user'] ?? '') . '"'
        . ($detail ? ' [' . implode('; ', $detail) . ']' : '') . '.';
    write_log(security_monitoring_audit_object_id((int) $monitoring_id), (int) $user_id, $message, 'security_monitoring');
}

/**
 * Load the default active monitoring policy.
 *
 * @return array|null
 */
function security_monitoring_policy_default()
{
    $db = db_open();
    $stmt = $db->prepare('SELECT * FROM security_monitoring_policies WHERE active = 1 ORDER BY id ASC LIMIT 1');
    $stmt->execute();
    $policy = $stmt->fetch(PDO::FETCH_ASSOC);
    db_close($db);
    if ($policy) {
        $policy['config'] = json_decode((string) $policy['config'], true) ?: [];
    }
    return $policy ?: null;
}

/**
 * Load the enabled trigger configuration for a policy (ordered).
 *
 * @param int $policy_id
 * @return array
 */
function security_monitoring_triggers_for_policy($policy_id)
{
    $policy_id = (int) $policy_id;
    $db = db_open();
    $stmt = $db->prepare('SELECT * FROM security_monitoring_triggers WHERE policy_id = :policy_id AND enabled = 1 ORDER BY sort_order ASC, id ASC');
    $stmt->bindParam(':policy_id', $policy_id, PDO::PARAM_INT);
    $stmt->execute();
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    db_close($db);
    foreach ($rows as &$row) {
        $row['configuration'] = json_decode((string) $row['configuration'], true) ?: [];
    }
    return $rows;
}

/**
 * Load a monitoring instance with project context.
 *
 * @param int $id
 * @return array|null
 */
function security_monitoring_get($id)
{
    $id = (int) $id;
    if ($id <= 0) {
        return null;
    }
    $db = db_open();
    $stmt = $db->prepare(
        "SELECT m.*, p.name AS project_name, p.center_id, p.team_id, p.lifecycle_stage,
                p.security_classification, p.project_owner, p.business_owner
         FROM security_monitoring m
         INNER JOIN projects p ON p.value = m.project_id
         WHERE m.id = :id"
    );
    $stmt->bindParam(':id', $id, PDO::PARAM_INT);
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    db_close($db);
    if ($row && !empty($row['project_name'])) {
        $row['project_name'] = try_decrypt($row['project_name']);
    }
    return $row ?: null;
}

/**
 * Load the monitoring instance for a project (if any).
 *
 * @param int $project_id
 * @return array|null
 */
function security_monitoring_get_by_project($project_id)
{
    $project_id = (int) $project_id;
    if ($project_id <= 0) {
        return null;
    }
    $db = db_open();
    $stmt = $db->prepare('SELECT id FROM security_monitoring WHERE project_id = :project_id LIMIT 1');
    $stmt->bindParam(':project_id', $project_id, PDO::PARAM_INT);
    $stmt->execute();
    $id = (int) $stmt->fetchColumn();
    db_close($db);
    return $id > 0 ? security_monitoring_get($id) : null;
}

/**
 * Defense-in-depth project-scope check for a monitoring instance.
 *
 * @param int   $user_id
 * @param array $monitoring security_monitoring_get() row
 * @return bool
 */
function security_monitoring_user_in_project_scope($user_id, $monitoring)
{
    $user_id = (int) $user_id;
    $project = function_exists('project_get') ? project_get((int) ($monitoring['project_id'] ?? 0)) : null;
    if ($project === null) {
        return false;
    }
    return project_in_user_scope($user_id, $project);
}

/**
 * List monitoring instances within the user's project scope (SQL-side filtering).
 *
 * @param int   $user_id
 * @param array $filters project_id, status
 * @return array
 */
function security_monitoring_list($user_id, array $filters = [])
{
    $user_id = (int) $user_id;
    $where = [];
    $params = [];

    $scope = function_exists('project_scope_sql_filter') ? project_scope_sql_filter($user_id, 'p') : ['sql' => '', 'params' => []];
    if ($scope['sql'] !== '') {
        $where[] = $scope['sql'];
    }
    if (!empty($filters['project_id'])) {
        $where[] = 'm.project_id = :project_id';
        $params[':project_id'] = (int) $filters['project_id'];
    }
    if (!empty($filters['status'])) {
        $where[] = 'm.status = :status';
        $params[':status'] = (string) $filters['status'];
    }

    $db = db_open();
    $sql = "SELECT m.*, p.name AS project_name, p.lifecycle_stage, p.security_classification
            FROM security_monitoring m
            INNER JOIN projects p ON p.value = m.project_id";
    if ($where) {
        $sql .= ' WHERE ' . implode(' AND ', $where);
    }
    $sql .= ' ORDER BY m.id DESC';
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
 * Effective security classification for a project.
 *
 * @param array $project project_get() row
 * @return string
 */
function security_monitoring_effective_classification(array $project)
{
    return strtolower((string) ($project['classification_override'] ?? ($project['classification_calculated'] ?? ($project['security_classification'] ?? 'low'))));
}

/**
 * Review interval days for a classification under a policy.
 *
 * @param string $classification
 * @param array  $policyConfig
 * @return int
 */
function security_monitoring_interval_days($classification, array $policyConfig = [])
{
    $intervals = (array) ($policyConfig['review_interval_days'] ?? []);
    return max(1, (int) ($intervals[$classification] ?? $intervals['medium'] ?? 90));
}

/**
 * Deterministic posture fingerprint (delegates to the canonical Phase 7
 * material-change fingerprint over classification/assessment/profiles/risk/CE/
 * findings/reconciliation/compliance/exceptions; lifecycle is excluded as the
 * gate's own output).
 *
 * @param int $project_id
 * @return string
 */
function security_monitoring_posture_fingerprint($project_id)
{
    return security_gate_evaluation_fingerprint((int) $project_id, 0);
}

/**
 * Build the deterministic posture representation for a project (aggregates +
 * references only — never duplicate mutable domain records).
 *
 * @param int $project_id
 * @return array
 */
function security_monitoring_build_posture($project_id)
{
    $project_id = (int) $project_id;
    $project = project_get($project_id);
    if ($project === null) {
        return null;
    }
    $db = db_open();

    $classification = security_monitoring_effective_classification($project);
    $profiles = function_exists('project_get_profiles') ? project_get_profiles($project_id) : [];

    // Exposure signature (security-relevant intake factors).
    $exposure = [
        'internet_exposure'  => (string) ($project['internet_exposure'] ?? ''),
        'criticality'        => (string) ($project['criticality'] ?? ''),
        'third_party'        => (string) ($project['third_party'] ?? ''),
        'cloud'              => (string) ($project['cloud'] ?? ''),
        'ai_used'            => (string) ($project['ai_used'] ?? ''),
        'privileged_access'  => (string) ($project['privileged_access'] ?? ''),
        'data_classification' => (string) ($project['data_classification'] ?? ''),
        'project_type'       => (string) ($project['project_type'] ?? ''),
    ];
    $exposureSignature = hash('sha256', implode('|', array_map(fn ($v) => (string) $v, $exposure)));

    // Risk signature map: id => "status:calculated_risk:target_risk".
    $riskSummary = ['risks' => [], 'worst_level' => 'none', 'count' => 0];
    $stmt = $db->prepare(
        'SELECT r.id, r.status, rs.calculated_risk, rs.target_risk
         FROM risks r LEFT JOIN risk_scoring rs ON rs.id = r.id
         WHERE r.project_id = :pid ORDER BY r.id ASC'
    );
    $stmt->bindParam(':pid', $project_id, PDO::PARAM_INT);
    $stmt->execute();
    $rank = $GLOBALS['SECURITY_GATE_RISK_LEVEL_RANK'] ?? [];
    $worstRank = 0;
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $calc = (string) ($r['calculated_risk'] ?? '');
        $riskSummary['risks'][(int) $r['id']] = $r['status'] . ':' . $calc . ':' . (string) ($r['target_risk'] ?? '');
        $riskSummary['count']++;
        $level = strtolower((string) map_score_to_level($calc));
        $rk = (int) ($rank[$level] ?? 0);
        if ($rk > $worstRank) {
            $worstRank = $rk;
            $riskSummary['worst_level'] = $level;
        }
    }

    // Finding summary: by severity/status + critical open ids + per-id signature.
    $findingsSummary = ['by_status' => [], 'by_severity' => [], 'critical_open' => [], 'by_id' => []];
    $stmt = $db->prepare('SELECT id, severity, status FROM project_findings WHERE project_id = :pid ORDER BY id ASC');
    $stmt->bindParam(':pid', $project_id, PDO::PARAM_INT);
    $stmt->execute();
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $f) {
        $findingsSummary['by_status'][$f['status']] = ($findingsSummary['by_status'][$f['status']] ?? 0) + 1;
        $findingsSummary['by_severity'][$f['severity']] = ($findingsSummary['by_severity'][$f['severity']] ?? 0) + 1;
        $findingsSummary['by_id'][(int) $f['id']] = $f['severity'] . ':' . $f['status'];
        if (in_array($f['severity'], $GLOBALS['SECURITY_MONITORING_CRITICAL_SEVERITIES'], true)
            && in_array($f['status'], $GLOBALS['SECURITY_MONITORING_FINDING_OPEN'], true)) {
            $findingsSummary['critical_open'][] = (int) $f['id'];
        }
    }

    // Compliance summary: by status + finalized FAIL result ids.
    $complianceSummary = ['by_status' => [], 'finalized_fail' => []];
    $stmt = $db->prepare('SELECT id, status FROM compliance_assignments WHERE project_id = :pid ORDER BY id ASC');
    $stmt->bindParam(':pid', $project_id, PDO::PARAM_INT);
    $stmt->execute();
    $finalizedAssignments = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $ca) {
        $complianceSummary['by_status'][$ca['status']] = ($complianceSummary['by_status'][$ca['status']] ?? 0) + 1;
        if ($ca['status'] === 'finalized') {
            $finalizedAssignments[] = (int) $ca['id'];
        }
    }
    if ($finalizedAssignments) {
        $in = implode(',', array_map('intval', $finalizedAssignments));
        $stmt = $db->query(
            "SELECT fctr.id FROM framework_control_test_results fctr
             INNER JOIN framework_control_test_audits fcta ON fcta.id = fctr.test_audit_id
             WHERE fcta.assignment_id IN ({$in}) AND fctr.test_result = 'Fail' ORDER BY fctr.id ASC"
        );
        $complianceSummary['finalized_fail'] = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN, 0));
    }

    // Reconciliation summary: per-id signature + non-terminal list.
    $reconciliationSummary = ['by_id' => [], 'non_terminal' => []];
    $stmt = $db->prepare(
        'SELECT r.id, r.state FROM finding_risk_reconciliations r
         INNER JOIN project_findings f ON f.id = r.finding_id
         WHERE f.project_id = :pid ORDER BY r.id ASC'
    );
    $stmt->bindParam(':pid', $project_id, PDO::PARAM_INT);
    $stmt->execute();
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $rec) {
        $reconciliationSummary['by_id'][(int) $rec['id']] = $rec['state'];
        if (!in_array($rec['state'], $GLOBALS['SECURITY_MONITORING_RECONCILIATION_TERMINAL'], true)) {
            $reconciliationSummary['non_terminal'][] = (int) $rec['id'];
        }
    }

    // Exception summary: referenced ids + invalid (expired) ids.
    $exceptionsSummary = ['referenced' => [], 'invalid' => []];
    $stmt = $db->prepare(
        'SELECT DISTINCT e.value FROM document_exceptions e INNER JOIN project_findings f ON f.exception_id = e.value WHERE f.project_id = :pid'
    );
    $stmt->bindParam(':pid', $project_id, PDO::PARAM_INT);
    $stmt->execute();
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN, 0) as $eid) {
        $eid = (int) $eid;
        $exceptionsSummary['referenced'][] = $eid;
        if (!security_gate_exception_valid($eid)) {
            $exceptionsSummary['invalid'][] = $eid;
        }
    }

    // Gate summary (read-only canonical state).
    $gateSummary = ['gate_id' => null, 'state' => null, 'decision' => null, 'stale' => false];
    $gate = function_exists('security_gate_get_by_project') ? security_gate_get_by_project($project_id) : null;
    if ($gate !== null) {
        $derived = security_gate_derived_status($gate);
        $gateSummary = [
            'gate_id'  => (int) $gate['id'],
            'state'    => (string) $gate['state'],
            'decision' => (string) ($gate['decision'] ?? ''),
            'stale'    => (bool) ($derived['stale'] ?? false),
        ];
    }

    db_close($db);

    return [
        'fingerprint'           => security_monitoring_posture_fingerprint($project_id),
        'classification'        => $classification,
        'profiles'              => implode(',', array_map('strval', $profiles)),
        'exposure_signature'    => $exposureSignature,
        'exposure_fields'       => $exposure,
        'risk_summary'          => $riskSummary,
        'findings_summary'      => $findingsSummary,
        'compliance_summary'    => $complianceSummary,
        'reconciliation_summary' => $reconciliationSummary,
        'exceptions_summary'    => $exceptionsSummary,
        'gate_summary'          => $gateSummary,
    ];
}

/**
 * Capture an immutable posture snapshot.
 *
 * @param int  $user_id
 * @param int  $monitoring_id
 * @param bool $forceNew when true, always insert a new row (reassessment evidence)
 * @return array{snapshot:array|null, error:string|null}
 */
function security_monitoring_capture_snapshot($user_id, $monitoring_id, $forceNew = false)
{
    $user_id = (int) $user_id;
    $monitoring_id = (int) $monitoring_id;
    $monitoring = security_monitoring_get($monitoring_id);
    if ($monitoring === null) {
        return ['snapshot' => null, 'error' => 'monitoring not found'];
    }
    $posture = security_monitoring_build_posture((int) $monitoring['project_id']);
    if ($posture === null) {
        return ['snapshot' => null, 'error' => 'project not found'];
    }

    $db = db_open();
    // Idempotency: same fingerprint reuses the existing snapshot (unless forced).
    $existing = 0;
    if (!$forceNew) {
        $stmt = $db->prepare('SELECT id FROM security_posture_snapshots WHERE monitoring_id = :mid AND fingerprint = :fp ORDER BY id ASC LIMIT 1');
        $stmt->bindParam(':mid', $monitoring_id, PDO::PARAM_INT);
        $stmt->bindParam(':fp', $posture['fingerprint']);
        $stmt->execute();
        $existing = (int) $stmt->fetchColumn();
    }
    if ($existing > 0 && !$forceNew) {
        db_close($db);
        $snapshot = security_monitoring_latest_snapshot($monitoring_id);
        // Keep monitoring fingerprint in sync even on idempotent capture.
        $db2 = db_open();
        $upd = $db2->prepare('UPDATE security_monitoring SET posture_fingerprint = :fp WHERE id = :mid');
        $upd->bindParam(':fp', $posture['fingerprint']);
        $upd->bindParam(':mid', $monitoring_id, PDO::PARAM_INT);
        $upd->execute();
        db_close($db2);
        return ['snapshot' => $snapshot, 'error' => null];
    }

    $stmt = $db->prepare(
        'INSERT INTO security_posture_snapshots
            (monitoring_id, fingerprint, classification, profiles, exposure_summary, risk_summary, findings_summary,
             compliance_summary, reconciliation_summary, exceptions_summary, gate_summary, captured_by, captured_at)
         VALUES (:mid, :fp, :cls, :profiles, :exposure, :risk, :findings, :compliance, :reconciliation, :exceptions, :gate, :by, NOW())'
    );
    $stmt->bindParam(':mid', $monitoring_id, PDO::PARAM_INT);
    $stmt->bindParam(':fp', $posture['fingerprint']);
    $stmt->bindParam(':cls', $posture['classification']);
    $stmt->bindParam(':profiles', $posture['profiles']);
    $stmt->bindParam(':exposure', $posture['exposure_signature']);
    $stmt->bindValue(':risk', json_encode($posture['risk_summary']));
    $stmt->bindValue(':findings', json_encode($posture['findings_summary']));
    $stmt->bindValue(':compliance', json_encode($posture['compliance_summary']));
    $stmt->bindValue(':reconciliation', json_encode($posture['reconciliation_summary']));
    $stmt->bindValue(':exceptions', json_encode($posture['exceptions_summary']));
    $stmt->bindValue(':gate', json_encode($posture['gate_summary']));
    $stmt->bindParam(':by', $user_id, PDO::PARAM_INT);
    $stmt->execute();

    $upd = $db->prepare('UPDATE security_monitoring SET posture_fingerprint = :fp WHERE id = :mid');
    $upd->bindParam(':fp', $posture['fingerprint']);
    $upd->bindParam(':mid', $monitoring_id, PDO::PARAM_INT);
    $upd->execute();
    db_close($db);

    return ['snapshot' => security_monitoring_latest_snapshot($monitoring_id), 'error' => null];
}

/**
 * Latest posture snapshot for a monitoring (authoritative posture).
 *
 * @param int $monitoring_id
 * @return array|null
 */
function security_monitoring_latest_snapshot($monitoring_id)
{
    $monitoring_id = (int) $monitoring_id;
    $db = db_open();
    $stmt = $db->prepare('SELECT * FROM security_posture_snapshots WHERE monitoring_id = :mid ORDER BY id DESC LIMIT 1');
    $stmt->bindParam(':mid', $monitoring_id, PDO::PARAM_INT);
    $stmt->execute();
    $snapshot = $stmt->fetch(PDO::FETCH_ASSOC);
    db_close($db);
    if ($snapshot) {
        foreach (['risk_summary', 'findings_summary', 'compliance_summary', 'reconciliation_summary', 'exceptions_summary', 'gate_summary'] as $field) {
            $snapshot[$field] = json_decode((string) $snapshot[$field], true) ?: [];
        }
    }
    return $snapshot ?: null;
}

/**
 * Create/activate monitoring for a project (idempotent; one per project).
 * Captures the initial posture snapshot and computes the next review due date.
 *
 * @param int $user_id
 * @param int $project_id
 * @return array{id:int|null, error:string|null, duplicate:bool}
 */
function security_monitoring_create($user_id, $project_id)
{
    $user_id = (int) $user_id;
    $project_id = (int) $project_id;

    $project = project_get($project_id);
    if ($project === null) {
        return ['id' => null, 'error' => 'project not found', 'duplicate' => false];
    }
    if (!project_in_user_scope($user_id, $project)) {
        return ['id' => null, 'error' => 'project out of user scope', 'duplicate' => false];
    }
    $policy = security_monitoring_policy_default();
    if ($policy === null) {
        return ['id' => null, 'error' => 'no active monitoring policy', 'duplicate' => false];
    }

    $db = db_open();
    $stmt = $db->prepare('SELECT id FROM security_monitoring WHERE project_id = :project_id LIMIT 1');
    $stmt->bindParam(':project_id', $project_id, PDO::PARAM_INT);
    $stmt->execute();
    $existing = (int) $stmt->fetchColumn();
    if ($existing > 0) {
        db_close($db);
        return ['id' => $existing, 'error' => null, 'duplicate' => true];
    }

    $classification = security_monitoring_effective_classification($project);
    $interval = security_monitoring_interval_days($classification, $policy['config']);
    $due = date('Y-m-d', strtotime('+' . $interval . ' days'));

    $stmt = $db->prepare(
        'INSERT INTO security_monitoring (project_id, policy_id, status, next_review_due, created_by)
         VALUES (:project_id, :policy_id, "active", :due, :created_by)'
    );
    $stmt->bindParam(':project_id', $project_id, PDO::PARAM_INT);
    $stmt->bindParam(':policy_id', $policy['id'], PDO::PARAM_INT);
    $stmt->bindParam(':due', $due);
    $stmt->bindParam(':created_by', $user_id, PDO::PARAM_INT);
    $stmt->execute();
    $id = (int) $db->lastInsertId();
    db_close($db);

    if ($id > 0) {
        security_monitoring_audit($id, $user_id, 'monitoring_started', null, ['project' => $project_id, 'next_review_due' => $due]);
        security_monitoring_capture_snapshot($user_id, $id);
    }
    return ['id' => $id, 'error' => null, 'duplicate' => false];
}

/**
 * Guarded monitoring status transition.
 *
 * @param int    $monitoring_id
 * @param string $from
 * @param string $to
 * @return int rowCount (1 = applied, 0 = invalid/concurrent)
 */
function security_monitoring_guarded_status($monitoring_id, $from, $to)
{
    $monitoring_id = (int) $monitoring_id;
    $db = db_open();
    $stmt = $db->prepare('UPDATE security_monitoring SET status = :to, updated_at = NOW() WHERE id = :id AND status = :from');
    $stmt->bindParam(':to', $to);
    $stmt->bindParam(':id', $monitoring_id, PDO::PARAM_INT);
    $stmt->bindParam(':from', $from);
    $stmt->execute();
    $rowCount = (int) $stmt->rowCount();
    db_close($db);
    return $rowCount;
}

/**
 * Whether a monitoring status transition is allowed.
 *
 * @param string $from
 * @param string $to
 * @return bool
 */
function security_monitoring_status_transition_allowed($from, $to)
{
    $t = $GLOBALS['SECURITY_MONITORING_STATUS_TRANSITIONS'] ?? [];
    return isset($t[$from]) && in_array($to, $t[$from], true);
}

/**
 * Suspend monitoring (manager action, reason required).
 *
 * @param int    $user_id
 * @param int    $monitoring_id
 * @param string $reason
 * @return array{success:bool, error:string|null}
 */
function security_monitoring_suspend($user_id, $monitoring_id, $reason = '')
{
    $user_id = (int) $user_id;
    $monitoring_id = (int) $monitoring_id;
    $monitoring = security_monitoring_get($monitoring_id);
    if ($monitoring === null) {
        return ['success' => false, 'error' => 'monitoring not found'];
    }
    if (!security_monitoring_user_in_project_scope($user_id, $monitoring)) {
        return ['success' => false, 'error' => 'monitoring out of user scope'];
    }
    if (trim((string) $reason) === '') {
        return ['success' => false, 'error' => 'a reason is required to suspend monitoring'];
    }
    $from = (string) $monitoring['status'];
    if (!security_monitoring_status_transition_allowed($from, 'suspended')) {
        return ['success' => false, 'error' => "cannot suspend monitoring from state {$from}"];
    }
    if (security_monitoring_guarded_status($monitoring_id, $from, 'suspended') !== 1) {
        return ['success' => false, 'error' => 'monitoring was modified concurrently'];
    }
    security_monitoring_audit($monitoring_id, $user_id, 'monitoring_suspended', $from, 'suspended');
    return ['success' => true, 'error' => null];
}

/**
 * Resume monitoring (manager action).
 *
 * @param int $user_id
 * @param int $monitoring_id
 * @return array{success:bool, error:string|null}
 */
function security_monitoring_resume($user_id, $monitoring_id)
{
    $user_id = (int) $user_id;
    $monitoring_id = (int) $monitoring_id;
    $monitoring = security_monitoring_get($monitoring_id);
    if ($monitoring === null) {
        return ['success' => false, 'error' => 'monitoring not found'];
    }
    if (!security_monitoring_user_in_project_scope($user_id, $monitoring)) {
        return ['success' => false, 'error' => 'monitoring out of user scope'];
    }
    if ($monitoring['status'] !== 'suspended') {
        return ['success' => false, 'error' => 'monitoring is not suspended'];
    }
    if (security_monitoring_guarded_status($monitoring_id, 'suspended', 'active') !== 1) {
        return ['success' => false, 'error' => 'monitoring was modified concurrently'];
    }
    security_monitoring_audit($monitoring_id, $user_id, 'monitoring_resumed', 'suspended', 'active');
    return ['success' => true, 'error' => null];
}

/**
 * ---------------------------------------------------------------------------
 * Trigger detection engine
 * ---------------------------------------------------------------------------
 */

/**
 * Evaluate one trigger condition against the current project posture vs the
 * last captured snapshot. Returns a trigger record array or null.
 *
 * @param string $triggerType
 * @param array  $project project_get() row
 * @param array  $posture current posture (security_monitoring_build_posture)
 * @param array  $snapshot last snapshot (security_monitoring_latest_snapshot)
 * @return array|null
 */
function security_monitoring_evaluate_trigger($triggerType, array $project, array $posture, $snapshot)
{
    $project_id = (int) ($project['value'] ?? 0);
    $snapshot = $snapshot ?: [];
    $field = function (string $name) use ($snapshot): array {
        $v = $snapshot[$name] ?? [];
        return is_array($v) ? $v : (json_decode((string) $v, true) ?: []);
    };
    $snapRisk = $field('risk_summary');
    $snapFindings = $field('findings_summary');
    $snapCompliance = $field('compliance_summary');
    $snapReconciliation = $field('reconciliation_summary');
    $snapExceptions = $field('exceptions_summary');
    $snapGate = $field('gate_summary');

    switch ($triggerType) {
        case 'classification_change':
            $prev = strtolower((string) ($snapshot['classification'] ?? ''));
            $now = (string) ($posture['classification'] ?? '');
            if ($prev !== '' && $prev !== $now) {
                return ['trigger_source' => 'classification', 'trigger_source_id' => $project_id, 'trigger_fingerprint' => 'cls:' . $now, 'reason' => "security classification changed {$prev} -> {$now}"];
            }
            return null;

        case 'profile_change':
            $prev = (string) ($snapshot['profiles'] ?? '');
            $now = (string) ($posture['profiles'] ?? '');
            if ($prev !== $now) {
                return ['trigger_source' => 'profiles', 'trigger_source_id' => $project_id, 'trigger_fingerprint' => 'profiles:' . $now, 'reason' => "security profiles changed ({$prev}) -> ({$now})"];
            }
            return null;

        case 'exposure_change':
            $prev = (string) ($snapshot['exposure_summary'] ?? '');
            $now = (string) ($posture['exposure_signature'] ?? '');
            if ($prev !== '' && $prev !== $now) {
                return ['trigger_source' => 'exposure', 'trigger_source_id' => $project_id, 'trigger_fingerprint' => 'exposure:' . $now, 'reason' => 'security-relevant exposure factors changed'];
            }
            return null;

        case 'new_critical_finding':
            $prevCritical = array_map('intval', (array) ($snapFindings['critical_open'] ?? []));
            $prevById = (array) ($snapFindings['by_id'] ?? []);
            foreach ((array) ($posture['findings_summary']['critical_open'] ?? []) as $fid) {
                $fid = (int) $fid;
                if (!in_array($fid, $prevCritical, true)) {
                    // Distinguish a NEW critical finding from a REOPENED one by the
                    // previous status (material transition semantics).
                    $prevSig = (string) ($prevById[$fid] ?? 'none');
                    $prevStatus = explode(':', $prevSig)[1] ?? 'none';
                    return ['trigger_source' => 'finding', 'trigger_source_id' => $fid, 'trigger_fingerprint' => 'finding:' . $fid . ':critical_open:from_' . $prevStatus, 'reason' => "critical finding {$fid} is open/reopened (was {$prevStatus})"];
                }
            }
            return null;

        case 'risk_change':
            $prevRisks = (array) ($snapRisk['risks'] ?? []);
            foreach ((array) ($posture['risk_summary']['risks'] ?? []) as $rid => $signature) {
                $rid = (int) $rid;
                if (!array_key_exists($rid, $prevRisks) || (string) $prevRisks[$rid] !== (string) $signature) {
                    return ['trigger_source' => 'risk', 'trigger_source_id' => $rid, 'trigger_fingerprint' => 'risk:' . $rid . ':' . $signature, 'reason' => "material risk change for risk {$rid} ({$signature})"];
                }
            }
            return null;

        case 'compliance_failure':
            $prevFail = array_map('intval', (array) ($snapCompliance['finalized_fail'] ?? []));
            foreach ((array) ($posture['compliance_summary']['finalized_fail'] ?? []) as $resultId) {
                $resultId = (int) $resultId;
                if (!in_array($resultId, $prevFail, true)) {
                    return ['trigger_source' => 'compliance_result', 'trigger_source_id' => $resultId, 'trigger_fingerprint' => 'result:' . $resultId . ':fail', 'reason' => "finalized compliance FAIL result {$resultId}"];
                }
            }
            return null;

        case 'reconciliation_change':
            $prevById = (array) ($snapReconciliation['by_id'] ?? []);
            foreach ((array) ($posture['reconciliation_summary']['by_id'] ?? []) as $rid => $state) {
                $rid = (int) $rid;
                if (!array_key_exists($rid, $prevById) || (string) $prevById[$rid] !== (string) $state) {
                    if (!in_array($state, $GLOBALS['SECURITY_MONITORING_RECONCILIATION_TERMINAL'], true)) {
                        return ['trigger_source' => 'reconciliation', 'trigger_source_id' => $rid, 'trigger_fingerprint' => 'rec:' . $rid . ':' . $state, 'reason' => "reconciliation {$rid} is non-terminal ({$state})"];
                    }
                }
            }
            return null;

        case 'exception_expiry':
            $prevInvalid = array_map('intval', (array) ($snapExceptions['invalid'] ?? []));
            foreach ((array) ($posture['exceptions_summary']['invalid'] ?? []) as $eid) {
                $eid = (int) $eid;
                if (!in_array($eid, $prevInvalid, true)) {
                    return ['trigger_source' => 'exception', 'trigger_source_id' => $eid, 'trigger_fingerprint' => 'exc:' . $eid . ':expired', 'reason' => "exception {$eid} expired/invalid"];
                }
            }
            return null;

        case 'gate_stale':
            $prevStale = (bool) ($snapGate['stale'] ?? false);
            $nowStale = (bool) ($posture['gate_summary']['stale'] ?? false);
            $gateId = (int) ($posture['gate_summary']['gate_id'] ?? 0);
            if (!$prevStale && $nowStale && $gateId > 0) {
                return ['trigger_source' => 'security_gate', 'trigger_source_id' => $gateId, 'trigger_fingerprint' => 'gate:' . $gateId . ':stale', 'reason' => "security gate {$gateId} became stale after material change"];
            }
            return null;

        default:
            return null;
    }
}

/**
 * Run change detection for a monitoring instance.
 *
 * For each enabled trigger whose condition is met (compared to the last captured
 * posture), a trigger record is logged (idempotent per fingerprint). Triggers that
 * require reassessment cause a reassessment request (one active per monitoring).
 *
 * @param int $user_id
 * @param int $monitoring_id
 * @return array{detected:array, error:string|null}
 */
function security_monitoring_detect_changes($user_id, $monitoring_id)
{
    $user_id = (int) $user_id;
    $monitoring_id = (int) $monitoring_id;
    $monitoring = security_monitoring_get($monitoring_id);
    if ($monitoring === null) {
        return ['detected' => [], 'error' => 'monitoring not found'];
    }
    if (!security_monitoring_user_in_project_scope($user_id, $monitoring)) {
        return ['detected' => [], 'error' => 'monitoring out of user scope'];
    }

    $project = project_get((int) $monitoring['project_id']);
    if ($project === null) {
        return ['detected' => [], 'error' => 'project not found'];
    }
    $posture = security_monitoring_build_posture((int) $project['value']);
    $snapshot = security_monitoring_latest_snapshot($monitoring_id);
    $triggers = security_monitoring_triggers_for_policy((int) $monitoring['policy_id']);

    $detected = [];
    $needsReassessment = false;
    $needsGate = false;

    foreach ($triggers as $triggerConfig) {
        $record = security_monitoring_evaluate_trigger((string) $triggerConfig['trigger_type'], $project, $posture, $snapshot);
        if ($record === null) {
            continue;
        }
        $record['trigger_type'] = (string) $triggerConfig['trigger_type'];
        $record['severity'] = (string) $triggerConfig['severity'];
        $record['requires_reassessment'] = (bool) $triggerConfig['requires_reassessment'];
        $record['requires_gate'] = (bool) $triggerConfig['requires_gate'];

        $existing = security_reassessment_trigger_find(
            $monitoring_id,
            $record['trigger_type'],
            $record['trigger_source'],
            (int) $record['trigger_source_id'],
            $record['trigger_fingerprint']
        );
        if ($existing !== null) {
            continue; // idempotent: already logged for this material fingerprint.
        }

        $triggerId = security_reassessment_trigger_log(
            $user_id,
            $monitoring_id,
            $record['trigger_type'],
            $record['trigger_source'],
            (int) $record['trigger_source_id'],
            $record['trigger_fingerprint'],
            $record['severity'],
            $record['reason'],
            (bool) $record['requires_reassessment'],
            (bool) $record['requires_gate']
        );
        $detected[] = ['id' => $triggerId, 'trigger_type' => $record['trigger_type'], 'reason' => $record['reason']];

        if ($record['requires_reassessment']) {
            $needsReassessment = true;
        }
        if ($record['requires_gate']) {
            $needsGate = true;
        }
    }

    // Capture the new posture as the new baseline whenever the material-change
    // fingerprint moved (even when no trigger fired, so re-detection is stable
    // and a later reversion/reopen is detected against the last-known state).
    $currentFingerprint = (string) ($posture['fingerprint'] ?? '');
    $storedFingerprint = (string) ($monitoring['posture_fingerprint'] ?? '');
    if ($currentFingerprint !== '' && $currentFingerprint !== $storedFingerprint) {
        security_monitoring_capture_snapshot($user_id, $monitoring_id);
    }

    if ($needsGate) {
        $from = (string) $monitoring['status'];
        if (security_monitoring_status_transition_allowed($from, 'reassessment_required')) {
            security_monitoring_guarded_status($monitoring_id, $from, 'reassessment_required');
            security_monitoring_audit($monitoring_id, $user_id, 'gate_reassessment_requested', $from, 'reassessment_required');
        }
    } elseif ($needsReassessment) {
        $from = (string) $monitoring['status'];
        if (security_monitoring_status_transition_allowed($from, 'reassessment_required')) {
            security_monitoring_guarded_status($monitoring_id, $from, 'reassessment_required');
            security_monitoring_audit($monitoring_id, $user_id, 'reassessment_triggered', $from, 'reassessment_required');
        }
    }

    // Create reassessment requests for triggers that require one.
    if ($needsReassessment) {
        $highest = security_monitoring_highest_priority_trigger($monitoring_id);
        if ($highest !== null) {
            security_reassessment_create(
                $user_id,
                $monitoring_id,
                'triggered_reassessment',
                $highest['trigger_type'],
                $highest['trigger_source'],
                (int) $highest['trigger_source_id'],
                $highest['trigger_fingerprint'],
                $highest['reason']
            );
        }
    }

    return ['detected' => $detected, 'error' => null];
}

/**
 * Find an already-logged trigger by its material fingerprint.
 *
 * @param int    $monitoring_id
 * @param string $triggerType
 * @param string $source
 * @param int    $sourceId
 * @param string $fingerprint
 * @return array|null
 */
function security_reassessment_trigger_find($monitoring_id, $triggerType, $source, $sourceId, $fingerprint)
{
    $monitoring_id = (int) $monitoring_id;
    $db = db_open();
    $stmt = $db->prepare(
        'SELECT * FROM security_reassessment_triggers
         WHERE monitoring_id = :mid AND trigger_type = :type AND trigger_source = :source AND trigger_source_id = :sid AND trigger_fingerprint = :fp
         LIMIT 1'
    );
    $stmt->bindParam(':mid', $monitoring_id, PDO::PARAM_INT);
    $stmt->bindParam(':type', $triggerType);
    $stmt->bindParam(':source', $source);
    $stmt->bindParam(':sid', $sourceId, PDO::PARAM_INT);
    $stmt->bindParam(':fp', $fingerprint);
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    db_close($db);
    return $row ?: null;
}

/**
 * Log a detected trigger (idempotent; UNIQUE constraint is the last defense).
 *
 * @param int    $user_id
 * @param int    $monitoring_id
 * @param string $triggerType
 * @param string $source
 * @param int    $sourceId
 * @param string $fingerprint
 * @param string $severity
 * @param string $reason
 * @param bool   $requiresReassessment
 * @param bool   $requiresGate
 * @return int trigger id (0 if duplicate)
 */
function security_reassessment_trigger_log($user_id, $monitoring_id, $triggerType, $source, $sourceId, $fingerprint, $severity, $reason, $requiresReassessment, $requiresGate)
{
    $monitoring_id = (int) $monitoring_id;
    $db = db_open();
    try {
        $stmt = $db->prepare(
            'INSERT INTO security_reassessment_triggers
                (monitoring_id, trigger_type, trigger_source, trigger_source_id, trigger_fingerprint, severity, reason, requires_reassessment, requires_gate, detected_by, detected_at)
             VALUES (:mid, :type, :source, :sid, :fp, :sev, :reason, :req, :gate, :by, NOW())'
        );
        $stmt->bindParam(':mid', $monitoring_id, PDO::PARAM_INT);
        $stmt->bindParam(':type', $triggerType);
        $stmt->bindParam(':source', $source);
        $stmt->bindParam(':sid', $sourceId, PDO::PARAM_INT);
        $stmt->bindParam(':fp', $fingerprint);
        $stmt->bindParam(':sev', $severity);
        $stmt->bindParam(':reason', $reason);
        $stmt->bindParam(':req', $requiresReassessment, PDO::PARAM_BOOL);
        $stmt->bindParam(':gate', $requiresGate, PDO::PARAM_BOOL);
        $stmt->bindParam(':by', $user_id, PDO::PARAM_INT);
        $stmt->execute();
        $id = (int) $db->lastInsertId();
    } catch (Throwable $e) {
        $id = 0;
    }
    db_close($db);
    if ($id > 0) {
        security_monitoring_audit($monitoring_id, $user_id, 'reassessment_triggered', null, ['type' => $triggerType, 'source' => $source, 'source_id' => $sourceId, 'reason' => $reason]);
    }
    return $id;
}

/**
 * Highest-priority (most severe) unprocessed trigger for a monitoring.
 *
 * @param int $monitoring_id
 * @return array|null
 */
function security_monitoring_highest_priority_trigger($monitoring_id)
{
    $monitoring_id = (int) $monitoring_id;
    $db = db_open();
    $stmt = $db->prepare(
        'SELECT * FROM security_reassessment_triggers
         WHERE monitoring_id = :mid AND reassessment_request_id IS NULL
         ORDER BY FIELD(severity, "critical", "high", "medium", "low") ASC, id ASC LIMIT 1'
    );
    $stmt->bindParam(':mid', $monitoring_id, PDO::PARAM_INT);
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    db_close($db);
    return $row ?: null;
}

/**
 * Detect periodic review due dates across monitorings (SQL-side; no full load).
 * For every monitoring in 'active' whose next_review_due <= today, mark it
 * 'review_due' and create a periodic_review reassessment (idempotent).
 *
 * @param int      $user_id actor (usually system/CLI)
 * @param int|null $project_id optional single project
 * @return array{due:array, error:string|null}
 */
function security_monitoring_detect_due_reviews($user_id, $project_id = null)
{
    $user_id = (int) $user_id;
    $db = db_open();
    $params = [];
    $where = "m.status = 'active' AND m.next_review_due IS NOT NULL AND m.next_review_due <= CURDATE()";
    if ($project_id !== null) {
        $where .= ' AND m.project_id = :pid';
        $params[':pid'] = (int) $project_id;
    }
    $stmt = $db->prepare("SELECT m.id FROM security_monitoring m WHERE {$where} ORDER BY m.id ASC");
    foreach ($params as $k => $v) {
        $stmt->bindValue($k, $v);
    }
    $stmt->execute();
    $dueIds = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN, 0));
    db_close($db);

    $due = [];
    foreach ($dueIds as $mid) {
        $monitoring = security_monitoring_get($mid);
        if ($monitoring === null || $monitoring['status'] !== 'active') {
            continue;
        }
        if (security_monitoring_guarded_status($mid, 'active', 'review_due') !== 1) {
            continue;
        }
        security_monitoring_audit($mid, $user_id, 'review_due', 'active', 'review_due');
        $request = security_reassessment_create($user_id, $mid, 'periodic_review', 'periodic_review', 'periodic', (int) $monitoring['project_id'], 'periodic:' . $monitoring['next_review_due'], 'Periodic security review due');
        $due[] = ['monitoring_id' => $mid, 'request_id' => $request['id'] ?? null];
    }
    return ['due' => $due, 'error' => null];
}

/**
 * Manual security-incident detection (safe extension point; no incident module
 * exists in this repository — documented gap). Creates a triggered trigger.
 *
 * @param int    $user_id
 * @param int    $monitoring_id
 * @param string $reason
 * @param string $reference optional incident reference
 * @return array{trigger_id:int|null, error:string|null}
 */
function security_monitoring_detect_incident($user_id, $monitoring_id, $reason, $reference = '')
{
    $user_id = (int) $user_id;
    $monitoring_id = (int) $monitoring_id;
    $monitoring = security_monitoring_get($monitoring_id);
    if ($monitoring === null) {
        return ['trigger_id' => null, 'error' => 'monitoring not found'];
    }
    if (!security_monitoring_user_in_project_scope($user_id, $monitoring)) {
        return ['trigger_id' => null, 'error' => 'monitoring out of user scope'];
    }
    if (trim((string) $reason) === '') {
        return ['trigger_id' => null, 'error' => 'an incident reason is required'];
    }
    $config = security_monitoring_triggers_for_policy((int) $monitoring['policy_id']);
    $config = array_values(array_filter($config, fn ($t) => $t['trigger_type'] === 'security_incident'))[0] ?? null;
    if ($config === null) {
        return ['trigger_id' => null, 'error' => 'security_incident trigger not configured'];
    }
    $ref = $reference !== '' ? (string) $reference : 'incident:' . bin2hex(random_bytes(4));
    $fingerprint = 'incident:' . $ref;

    $id = security_reassessment_trigger_log(
        $user_id,
        $monitoring_id,
        'security_incident',
        'incident',
        0,
        $fingerprint,
        (string) $config['severity'],
        $reason,
        true,
        true
    );
    if ($id > 0) {
        security_monitoring_capture_snapshot($user_id, $monitoring_id);
        $from = (string) $monitoring['status'];
        if (security_monitoring_status_transition_allowed($from, 'reassessment_required')) {
            security_monitoring_guarded_status($monitoring_id, $from, 'reassessment_required');
        }
        $highest = security_monitoring_highest_priority_trigger($monitoring_id);
        if ($highest !== null) {
            security_reassessment_create($user_id, $monitoring_id, 'triggered_reassessment', $highest['trigger_type'], $highest['trigger_source'], (int) $highest['trigger_source_id'], $highest['trigger_fingerprint'], $highest['reason']);
        }
    }
    return ['trigger_id' => $id > 0 ? $id : null, 'error' => null];
}

/**
 * ---------------------------------------------------------------------------
 * Reassessment lifecycle
 * ---------------------------------------------------------------------------
 */

/**
 * Load a reassessment request.
 *
 * @param int $id
 * @return array|null
 */
function security_reassessment_get($id)
{
    $id = (int) $id;
    if ($id <= 0) {
        return null;
    }
    $db = db_open();
    $stmt = $db->prepare(
        "SELECT r.*, m.project_id AS m_project_id, p.name AS project_name, p.center_id, p.team_id,
                p.project_owner, p.business_owner
         FROM security_reassessment_requests r
         INNER JOIN security_monitoring m ON m.id = r.monitoring_id
         INNER JOIN projects p ON p.value = r.project_id
         WHERE r.id = :id"
    );
    $stmt->bindParam(':id', $id, PDO::PARAM_INT);
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    db_close($db);
    if ($row && !empty($row['project_name'])) {
        $row['project_name'] = try_decrypt($row['project_name']);
    }
    return $row ?: null;
}

/**
 * List reassessment requests within project scope.
 *
 * @param int   $user_id
 * @param array $filters project_id, status, monitoring_id, type
 * @return array
 */
function security_reassessment_list($user_id, array $filters = [])
{
    $user_id = (int) $user_id;
    $where = [];
    $params = [];

    $scope = function_exists('project_scope_sql_filter') ? project_scope_sql_filter($user_id, 'p') : ['sql' => '', 'params' => []];
    if ($scope['sql'] !== '') {
        $where[] = $scope['sql'];
    }
    if (!empty($filters['project_id'])) {
        $where[] = 'r.project_id = :project_id';
        $params[':project_id'] = (int) $filters['project_id'];
    }
    if (!empty($filters['status'])) {
        $where[] = 'r.status = :status';
        $params[':status'] = (string) $filters['status'];
    }
    if (!empty($filters['monitoring_id'])) {
        $where[] = 'r.monitoring_id = :monitoring_id';
        $params[':monitoring_id'] = (int) $filters['monitoring_id'];
    }

    $db = db_open();
    $sql = "SELECT r.*, p.name AS project_name, p.lifecycle_stage
            FROM security_reassessment_requests r
            INNER JOIN projects p ON p.value = r.project_id";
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
    foreach ($rows as &$row) {
        if (!empty($row['project_name'])) {
            $row['project_name'] = try_decrypt($row['project_name']);
        }
    }
    return $rows;
}

/**
 * Defense-in-depth scope check for a reassessment request.
 *
 * @param int   $user_id
 * @param array $request security_reassessment_get() row
 * @return bool
 */
function security_reassessment_user_in_project_scope($user_id, $request)
{
    $user_id = (int) $user_id;
    $project = function_exists('project_get') ? project_get((int) ($request['project_id'] ?? 0)) : null;
    if ($project === null) {
        return false;
    }
    return project_in_user_scope($user_id, $project);
}

/**
 * Whether a reassessment status transition is allowed.
 *
 * @param string $from
 * @param string $to
 * @return bool
 */
function security_reassessment_transition_allowed($from, $to)
{
    $t = $GLOBALS['SECURITY_REASSESSMENT_STATUS_TRANSITIONS'] ?? [];
    return isset($t[$from]) && in_array($to, $t[$from], true);
}

/**
 * Guarded reassessment status transition (concurrency-safe).
 *
 * @param int    $request_id
 * @param string $from
 * @param array  $set extra fields
 * @param PDO|null $db optional connection (transactional caller)
 * @return int rowCount
 */
function security_reassessment_guarded_update($request_id, $from, array $set, $db = null)
{
    $request_id = (int) $request_id;
    $own = false;
    if (!($db instanceof PDO)) {
        $db = db_open();
        $own = true;
    }
    $assignments = [];
    $params = [];
    foreach ($set as $field => $value) {
        $field = preg_replace('/[^A-Za-z0-9_]/', '', $field);
        $assignments[] = "`{$field}` = :f_{$field}";
        $params[":f_{$field}"] = $value;
    }
    $assignments[] = 'updated_at = NOW()';
    $params[':id'] = $request_id;
    $params[':from'] = $from;
    $stmt = $db->prepare('UPDATE security_reassessment_requests SET ' . implode(', ', $assignments) . ' WHERE id = :id AND status = :from');
    foreach ($params as $k => $v) {
        $stmt->bindValue($k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
    }
    $stmt->execute();
    $rowCount = (int) $stmt->rowCount();
    if ($own) {
        db_close($db);
    }
    return $rowCount;
}

/**
 * Create a reassessment request (one active request per monitoring enforced).
 *
 * @param int    $user_id
 * @param int    $monitoring_id
 * @param string $type periodic_review|triggered_reassessment
 * @param string $triggerType
 * @param string $triggerSource
 * @param int    $triggerSourceId
 * @param string $triggerFingerprint
 * @param string $reason
 * @return array{id:int|null, error:string|null, duplicate:bool}
 */
function security_reassessment_create($user_id, $monitoring_id, $type, $triggerType, $triggerSource, $triggerSourceId, $triggerFingerprint, $reason)
{
    $user_id = (int) $user_id;
    $monitoring_id = (int) $monitoring_id;
    $monitoring = security_monitoring_get($monitoring_id);
    if ($monitoring === null) {
        return ['id' => null, 'error' => 'monitoring not found', 'duplicate' => false];
    }
    if (!in_array($type, $GLOBALS['SECURITY_REASSESSMENT_TYPES'], true)) {
        return ['id' => null, 'error' => 'invalid reassessment type', 'duplicate' => false];
    }

    $db = db_open();
    // Prevent duplicate active reassessments for the same monitoring.
    $stmt = $db->prepare(
        "SELECT id FROM security_reassessment_requests
         WHERE monitoring_id = :mid AND status IN ('required','assigned','in_progress','submitted','under_review')
         ORDER BY id ASC LIMIT 1"
    );
    $stmt->bindParam(':mid', $monitoring_id, PDO::PARAM_INT);
    $stmt->execute();
    $active = (int) $stmt->fetchColumn();
    if ($active > 0) {
        db_close($db);
        return ['id' => $active, 'error' => null, 'duplicate' => true];
    }

    $policy = security_monitoring_policy_default();
    $interval = security_monitoring_interval_days(security_monitoring_effective_classification(project_get((int) $monitoring['project_id'])), $policy['config'] ?? []);
    $due = date('Y-m-d', strtotime('+' . $interval . ' days'));

    $stmt = $db->prepare(
        'INSERT INTO security_reassessment_requests
            (monitoring_id, project_id, type, status, trigger_type, trigger_source, trigger_source_id, trigger_fingerprint, reason, detected_by, detected_at, due_at)
         VALUES (:mid, :project_id, :type, "required", :tt, :ts, :tsid, :tfp, :reason, :by, NOW(), :due)'
    );
    $stmt->bindParam(':mid', $monitoring_id, PDO::PARAM_INT);
    $stmt->bindParam(':project_id', $monitoring['project_id'], PDO::PARAM_INT);
    $stmt->bindParam(':type', $type);
    $stmt->bindParam(':tt', $triggerType);
    $stmt->bindParam(':ts', $triggerSource);
    $stmt->bindParam(':tsid', $triggerSourceId, PDO::PARAM_INT);
    $stmt->bindParam(':tfp', $triggerFingerprint);
    $stmt->bindParam(':reason', $reason);
    $stmt->bindParam(':by', $user_id, PDO::PARAM_INT);
    $stmt->bindParam(':due', $due);
    $stmt->execute();
    $id = (int) $db->lastInsertId();

    // Link unprocessed triggers to this request.
    $stmt = $db->prepare(
        'UPDATE security_reassessment_triggers SET reassessment_request_id = :rid
         WHERE monitoring_id = :mid AND reassessment_request_id IS NULL'
    );
    $stmt->bindParam(':rid', $id, PDO::PARAM_INT);
    $stmt->bindParam(':mid', $monitoring_id, PDO::PARAM_INT);
    $stmt->execute();
    db_close($db);

    if ($id > 0) {
        security_monitoring_audit($monitoring_id, $user_id, 'reassessment_created', null, ['request' => $id, 'type' => $type, 'trigger' => $triggerType, 'reason' => $reason]);
    }
    return ['id' => $id, 'error' => null, 'duplicate' => false];
}

/**
 * Assign a reassessment (required -> assigned). Assignee must differ from the
 * project owner (SoD).
 *
 * @param int $user_id
 * @param int $request_id
 * @param int $assignee_id
 * @return array{success:bool, error:string|null}
 */
function security_reassessment_assign($user_id, $request_id, $assignee_id)
{
    $user_id = (int) $user_id;
    $request_id = (int) $request_id;
    $assignee_id = (int) $assignee_id;
    $request = security_reassessment_get($request_id);
    if ($request === null) {
        return ['success' => false, 'error' => 'reassessment not found'];
    }
    if (!security_reassessment_user_in_project_scope($user_id, $request)) {
        return ['success' => false, 'error' => 'reassessment out of user scope'];
    }
    if ($request['status'] !== 'required') {
        return ['success' => false, 'error' => 'reassessment is not in required'];
    }
    if ($assignee_id <= 0) {
        return ['success' => false, 'error' => 'invalid assignee'];
    }
    $owner = (int) ($request['project_owner'] ?? 0);
    $businessOwner = (int) ($request['business_owner'] ?? 0);
    if ($assignee_id === $owner || $assignee_id === $businessOwner) {
        return ['success' => false, 'error' => 'project owner cannot be the reassessment assignee (segregation of duties)'];
    }

    $rowCount = security_reassessment_guarded_update($request_id, 'required', [
        'status'      => 'assigned',
        'assigned_to' => $assignee_id,
    ]);
    if ($rowCount !== 1) {
        return ['success' => false, 'error' => 'reassessment was modified concurrently'];
    }
    security_monitoring_audit((int) $request['monitoring_id'], $user_id, 'reassessment_assigned', null, ['request' => $request_id, 'assignee' => $assignee_id]);
    return ['success' => true, 'error' => null];
}

/**
 * Start a reassessment (assigned -> in_progress; assignee only).
 *
 * @param int $user_id
 * @param int $request_id
 * @return array{success:bool, error:string|null}
 */
function security_reassessment_start($user_id, $request_id)
{
    $user_id = (int) $user_id;
    $request_id = (int) $request_id;
    $request = security_reassessment_get($request_id);
    if ($request === null) {
        return ['success' => false, 'error' => 'reassessment not found'];
    }
    if (!security_reassessment_user_in_project_scope($user_id, $request)) {
        return ['success' => false, 'error' => 'reassessment out of user scope'];
    }
    if ((int) ($request['assigned_to'] ?? 0) !== $user_id) {
        return ['success' => false, 'error' => 'only the assigned reviewer can start the reassessment'];
    }
    if ($request['status'] !== 'assigned') {
        return ['success' => false, 'error' => 'reassessment is not in assigned'];
    }
    $rowCount = security_reassessment_guarded_update($request_id, 'assigned', ['status' => 'in_progress']);
    if ($rowCount !== 1) {
        return ['success' => false, 'error' => 'reassessment was modified concurrently'];
    }
    // Monitoring enters under_review while a reassessment is in progress.
    $monitoring = security_monitoring_get((int) $request['monitoring_id']);
    if ($monitoring && security_monitoring_status_transition_allowed((string) $monitoring['status'], 'under_review')) {
        security_monitoring_guarded_status((int) $request['monitoring_id'], (string) $monitoring['status'], 'under_review');
    }
    security_monitoring_audit((int) $request['monitoring_id'], $user_id, 'reassessment_started', null, ['request' => $request_id]);
    return ['success' => true, 'error' => null];
}

/**
 * Whether reassessment evidence is satisfied: the assignee recorded a posture
 * evidence snapshot during the review (explicit, unambiguous).
 *
 * @param int $request_id
 * @return bool
 */
function security_reassessment_evidence_satisfied($request_id)
{
    $request_id = (int) $request_id;
    $request = security_reassessment_get($request_id);
    return $request !== null && (int) ($request['evidence_snapshot_id'] ?? 0) > 0;
}

/**
 * Capture reassessment evidence: force a fresh posture snapshot and record its
 * id on the request (assignee only, during an active reassessment). Prevents
 * silent completion without evidence.
 *
 * @param int $user_id
 * @param int $request_id
 * @return array{snapshot:array|null, error:string|null}
 */
function security_reassessment_capture_evidence($user_id, $request_id)
{
    $user_id = (int) $user_id;
    $request_id = (int) $request_id;
    $request = security_reassessment_get($request_id);
    if ($request === null) {
        return ['snapshot' => null, 'error' => 'reassessment not found'];
    }
    if (!security_reassessment_user_in_project_scope($user_id, $request)) {
        return ['snapshot' => null, 'error' => 'reassessment out of user scope'];
    }
    if ((int) ($request['assigned_to'] ?? 0) !== $user_id) {
        return ['snapshot' => null, 'error' => 'only the assigned reviewer can capture reassessment evidence'];
    }
    if (!in_array($request['status'], ['in_progress', 'submitted'], true)) {
        return ['snapshot' => null, 'error' => "reassessment evidence can only be captured in in_progress/submitted (state {$request['status']})"];
    }
    $result = security_monitoring_capture_snapshot($user_id, (int) $request['monitoring_id'], true);
    if (($result['error'] ?? null) !== null) {
        return $result;
    }
    $snapshotId = (int) ($result['snapshot']['id'] ?? 0);
    if ($snapshotId > 0) {
        $db = db_open();
        $stmt = $db->prepare('UPDATE security_reassessment_requests SET evidence_snapshot_id = :sid WHERE id = :rid');
        $stmt->bindParam(':sid', $snapshotId, PDO::PARAM_INT);
        $stmt->bindParam(':rid', $request_id, PDO::PARAM_INT);
        $stmt->execute();
        db_close($db);
    }
    security_monitoring_audit((int) $request['monitoring_id'], $user_id, 'reassessment_evidence_captured', null, ['request' => $request_id, 'snapshot' => $snapshotId]);
    return $result;
}

/**
 * Submit a reassessment (in_progress -> submitted; assignee only). Requires the
 * reassessment evidence (a fresh posture snapshot) — no silent completion.
 *
 * @param int $user_id
 * @param int $request_id
 * @return array{success:bool, error:string|null}
 */
function security_reassessment_submit($user_id, $request_id)
{
    $user_id = (int) $user_id;
    $request_id = (int) $request_id;
    $request = security_reassessment_get($request_id);
    if ($request === null) {
        return ['success' => false, 'error' => 'reassessment not found'];
    }
    if (!security_reassessment_user_in_project_scope($user_id, $request)) {
        return ['success' => false, 'error' => 'reassessment out of user scope'];
    }
    if ((int) ($request['assigned_to'] ?? 0) !== $user_id) {
        return ['success' => false, 'error' => 'only the assigned reviewer can submit the reassessment'];
    }
    if ($request['status'] !== 'in_progress') {
        return ['success' => false, 'error' => 'reassessment is not in in_progress'];
    }
    if (!security_reassessment_evidence_satisfied($request_id)) {
        return ['success' => false, 'error' => 'reassessment evidence required (a posture snapshot must be captured during the review)'];
    }
    $rowCount = security_reassessment_guarded_update($request_id, 'in_progress', ['status' => 'submitted']);
    if ($rowCount !== 1) {
        return ['success' => false, 'error' => 'reassessment was modified concurrently'];
    }
    security_monitoring_audit((int) $request['monitoring_id'], $user_id, 'reassessment_submitted', null, ['request' => $request_id]);
    return ['success' => true, 'error' => null];
}

/**
 * Review a submitted reassessment (submitted -> under_review; reviewer only,
 * SoD: reviewer must differ from assignee and project owner).
 *
 * @param int    $user_id
 * @param int    $request_id
 * @param string $decision 'start'|'reject'
 * @return array{success:bool, error:string|null}
 */
function security_reassessment_review($user_id, $request_id, $decision = 'start')
{
    $user_id = (int) $user_id;
    $request_id = (int) $request_id;
    $decision = (string) $decision;
    $request = security_reassessment_get($request_id);
    if ($request === null) {
        return ['success' => false, 'error' => 'reassessment not found'];
    }
    if (!security_reassessment_user_in_project_scope($user_id, $request)) {
        return ['success' => false, 'error' => 'reassessment out of user scope'];
    }
    $assignee = (int) ($request['assigned_to'] ?? 0);
    if ($assignee === $user_id) {
        return ['success' => false, 'error' => 'the assignee cannot review their own reassessment (segregation of duties)'];
    }
    $owner = (int) ($request['project_owner'] ?? 0);
    $businessOwner = (int) ($request['business_owner'] ?? 0);
    if ($user_id === $owner || $user_id === $businessOwner) {
        return ['success' => false, 'error' => 'project owner cannot review the reassessment (segregation of duties)'];
    }

    if ($decision === 'start') {
        if ($request['status'] !== 'submitted') {
            return ['success' => false, 'error' => 'reassessment is not in submitted'];
        }
        $rowCount = security_reassessment_guarded_update($request_id, 'submitted', [
            'status'      => 'under_review',
            'reviewer_id' => $user_id,
        ]);
    } elseif ($decision === 'reject') {
        if (!in_array($request['status'], ['submitted', 'under_review'], true)) {
            return ['success' => false, 'error' => 'reassessment is not reviewable'];
        }
        $rowCount = security_reassessment_guarded_update($request_id, (string) $request['status'], ['status' => 'in_progress']);
    } else {
        return ['success' => false, 'error' => 'invalid review decision'];
    }
    if ($rowCount !== 1) {
        return ['success' => false, 'error' => 'reassessment was modified concurrently'];
    }
    security_monitoring_audit((int) $request['monitoring_id'], $user_id, 'reassessment_reviewed', null, ['request' => $request_id, 'decision' => $decision, 'reviewer' => $user_id]);
    return ['success' => true, 'error' => null];
}

/**
 * Complete a reassessment (under_review -> completed; reviewer only). When the
 * triggering change requires gate re-entry, monitoring status becomes
 * reassessment_required and gate re-evaluation is requested via the canonical
 * Security Gate; otherwise monitoring resumes with a refreshed review schedule.
 *
 * @param int    $user_id
 * @param int    $request_id
 * @param string $comment
 * @return array{success:bool, error:string|null}
 */
function security_reassessment_complete($user_id, $request_id, $comment = '')
{
    $user_id = (int) $user_id;
    $request_id = (int) $request_id;
    $request = security_reassessment_get($request_id);
    if ($request === null) {
        return ['success' => false, 'error' => 'reassessment not found'];
    }
    if (!security_reassessment_user_in_project_scope($user_id, $request)) {
        return ['success' => false, 'error' => 'reassessment out of user scope'];
    }
    if ((int) ($request['reviewer_id'] ?? 0) !== $user_id) {
        return ['success' => false, 'error' => 'only the reviewing user can complete the reassessment'];
    }
    if ($request['status'] !== 'under_review') {
        return ['success' => false, 'error' => 'reassessment is not in under_review'];
    }
    if (!security_reassessment_evidence_satisfied($request_id)) {
        return ['success' => false, 'error' => 'reassessment evidence required before completion'];
    }

    $monitoring = security_monitoring_get((int) $request['monitoring_id']);
    if ($monitoring === null) {
        return ['success' => false, 'error' => 'monitoring not found'];
    }

    $db = db_open();
    $db->beginTransaction();
    try {
        $rowCount = security_reassessment_guarded_update($request_id, 'under_review', [
            'status'       => 'completed',
            'completed_at' => date('Y-m-d H:i:s'),
            'completed_by' => $user_id,
        ], $db);
        if ($rowCount !== 1) {
            throw new RuntimeException('reassessment was modified concurrently');
        }

        // Does the triggering change require Security Gate re-entry?
        $requiresGate = false;
        $stmt = $db->prepare('SELECT requires_gate FROM security_reassessment_triggers WHERE reassessment_request_id = :rid AND requires_gate = 1 LIMIT 1');
        $stmt->bindParam(':rid', $request_id, PDO::PARAM_INT);
        $stmt->execute();
        $requiresGate = (int) $stmt->fetchColumn() === 1;

        if ($requiresGate) {
            // Monitoring waits on canonical gate re-evaluation (never auto-approved).
            $monitoringFrom = (string) $monitoring['status'];
            if (security_monitoring_status_transition_allowed($monitoringFrom, 'reassessment_required')) {
                security_monitoring_guarded_status((int) $request['monitoring_id'], $monitoringFrom, 'reassessment_required');
            }
            // Invoke the canonical Security Gate reopen so Phase 7 resumes.
            $gate = function_exists('security_gate_get_by_project') ? security_gate_get_by_project((int) $request['project_id']) : null;
            if ($gate !== null && in_array($gate['state'], ['passed', 'passed_with_conditions', 'blocked'], true)) {
                security_gate_reopen($user_id, (int) $gate['id'], 'Post-production reassessment requires Security Gate re-evaluation: ' . $comment);
            }
        } else {
            // Resume monitoring: recompute next review due from the refreshed posture.
            $classification = security_monitoring_effective_classification(project_get((int) $request['project_id']));
            $policy = security_monitoring_policy_default();
            $interval = security_monitoring_interval_days($classification, $policy['config'] ?? []);
            $due = date('Y-m-d', strtotime('+' . $interval . ' days'));
            $upd = $db->prepare('UPDATE security_monitoring SET last_reviewed_at = NOW(), next_review_due = :due WHERE id = :mid');
            $upd->bindParam(':due', $due);
            $upd->bindParam(':mid', $request['monitoring_id'], PDO::PARAM_INT);
            $upd->execute();
            $monitoringFrom = (string) $monitoring['status'];
            if (security_monitoring_status_transition_allowed($monitoringFrom, 'active')) {
                security_monitoring_guarded_status((int) $request['monitoring_id'], $monitoringFrom, 'active');
            }
        }

        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        db_close($db);
        return ['success' => false, 'error' => 'reassessment completion failed: ' . $e->getMessage()];
    }
    db_close($db);

    security_monitoring_audit((int) $request['monitoring_id'], $user_id, 'reassessment_completed', null, ['request' => $request_id, 'comment' => $comment]);
    if ($requiresGate) {
        security_monitoring_audit((int) $request['monitoring_id'], $user_id, 'gate_reassessment_requested', null, ['request' => $request_id]);
    }
    return ['success' => true, 'error' => null, 'requires_gate' => $requiresGate];
}

/**
 * Cancel a reassessment (active states -> cancelled; reason required).
 *
 * @param int    $user_id
 * @param int    $request_id
 * @param string $reason
 * @return array{success:bool, error:string|null}
 */
function security_reassessment_cancel($user_id, $request_id, $reason = '')
{
    $user_id = (int) $user_id;
    $request_id = (int) $request_id;
    $request = security_reassessment_get($request_id);
    if ($request === null) {
        return ['success' => false, 'error' => 'reassessment not found'];
    }
    if (!security_reassessment_user_in_project_scope($user_id, $request)) {
        return ['success' => false, 'error' => 'reassessment out of user scope'];
    }
    if (trim((string) $reason) === '') {
        return ['success' => false, 'error' => 'a reason is required to cancel a reassessment'];
    }
    if (!in_array($request['status'], ['required', 'assigned', 'in_progress'], true)) {
        return ['success' => false, 'error' => "reassessment cannot be cancelled from state {$request['status']}"];
    }
    $rowCount = security_reassessment_guarded_update($request_id, (string) $request['status'], ['status' => 'cancelled']);
    if ($rowCount !== 1) {
        return ['success' => false, 'error' => 'reassessment was modified concurrently'];
    }
    security_monitoring_audit((int) $request['monitoring_id'], $user_id, 'reassessment_cancelled', null, ['request' => $request_id, 'reason' => $reason]);
    return ['success' => true, 'error' => null];
}

/**
 * Request Security Gate re-evaluation (Phase 8 does NOT approve; it invokes the
 * canonical Phase 7 gate reopen so the standard gate workflow resumes).
 *
 * @param int    $user_id
 * @param int    $monitoring_id
 * @param string $reason
 * @return array{success:bool, error:string|null, gate_reopened:bool}
 */
function security_monitoring_request_gate_reevaluation($user_id, $monitoring_id, $reason = '')
{
    $user_id = (int) $user_id;
    $monitoring_id = (int) $monitoring_id;
    $monitoring = security_monitoring_get($monitoring_id);
    if ($monitoring === null) {
        return ['success' => false, 'error' => 'monitoring not found', 'gate_reopened' => false];
    }
    if (!security_monitoring_user_in_project_scope($user_id, $monitoring)) {
        return ['success' => false, 'error' => 'monitoring out of user scope', 'gate_reopened' => false];
    }
    if (trim((string) $reason) === '') {
        return ['success' => false, 'error' => 'a reason is required to request gate re-evaluation', 'gate_reopened' => false];
    }

    $gate = security_gate_get_by_project((int) $monitoring['project_id']);
    $gateReopened = false;
    if ($gate !== null && in_array($gate['state'], ['passed', 'passed_with_conditions', 'blocked'], true)) {
        $r = security_gate_reopen($user_id, (int) $gate['id'], 'Post-production monitoring requests gate re-evaluation: ' . $reason);
        $gateReopened = (bool) ($r['success'] ?? false);
    }

    $from = (string) $monitoring['status'];
    if (security_monitoring_status_transition_allowed($from, 'reassessment_required')) {
        security_monitoring_guarded_status($monitoring_id, $from, 'reassessment_required');
    }
    security_monitoring_audit($monitoring_id, $user_id, 'gate_reassessment_requested', null, ['reason' => $reason, 'gate_reopened' => $gateReopened]);
    return ['success' => true, 'error' => null, 'gate_reopened' => $gateReopened];
}

/**
 * Full monitoring view: monitoring + posture + latest snapshot + reassessments.
 *
 * @param array $monitoring
 * @return array
 */
function security_monitoring_view(array $monitoring)
{
    $posture = security_monitoring_build_posture((int) $monitoring['project_id']);
    $snapshot = security_monitoring_latest_snapshot((int) $monitoring['id']);
    $db = db_open();
    $stmt = $db->prepare('SELECT * FROM security_reassessment_requests WHERE monitoring_id = :mid ORDER BY id DESC');
    $stmt->bindParam(':mid', $monitoring['id'], PDO::PARAM_INT);
    $stmt->execute();
    $reassessments = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $stmt = $db->prepare('SELECT * FROM security_reassessment_triggers WHERE monitoring_id = :mid ORDER BY id DESC');
    $stmt->bindParam(':mid', $monitoring['id'], PDO::PARAM_INT);
    $stmt->execute();
    $triggers = $stmt->fetchAll(PDO::FETCH_ASSOC);
    db_close($db);
    return [
        'monitoring'    => $monitoring,
        'posture'       => $posture,
        'snapshot'      => $snapshot,
        'reassessments' => $reassessments,
        'triggers'      => $triggers,
    ];
}