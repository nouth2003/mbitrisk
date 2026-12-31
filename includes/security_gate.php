<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * Security Gate — Phase 7.
 *
 * The Security Gate is the consumer/orchestrator of security evidence, NOT the
 * owner of that evidence. It evaluates whether a Project satisfies configured
 * security conditions before the controlled lifecycle milestone (active ->
 * completed, the release / go-live milestone) and records an auditable,
 * explainable decision (passed / passed_with_conditions / blocked / override).
 *
 * Architectural boundaries honored (Phase 7 §2):
 *   - The Gate NEVER writes risk_scoring / risk_control_effectiveness, NEVER
 *     calls compute_ce_pipeline(), NEVER mutates project_findings,
 *     finding_risk_reconciliations, compliance_assignments, or
 *     framework_control_test_results. It reads canonical state only.
 *   - The Gate consumes canonical Finding/Reconciliation state and never
 *     re-derives "finding severity -> risk acceptable".
 *   - Unified RBAC + project scope + gate state + SoD on every operation.
 */

require_once(realpath(__DIR__ . '/functions.php'));
require_once(realpath(__DIR__ . '/rbac_unified.php'));
require_once(realpath(__DIR__ . '/project_security.php'));
require_once(realpath(__DIR__ . '/project_intake.php'));
require_once(realpath(__DIR__ . '/project_assessment.php'));
require_once(realpath(__DIR__ . '/project_findings.php'));
require_once(realpath(__DIR__ . '/finding_reconciliation.php'));
require_once(realpath(__DIR__ . '/compliance_assignment.php'));

// Gate decision state machine (stored). Derived 'ready_for_review' / 'stale'
// statuses are computed from evaluation + fingerprint (never stored as truth).
$GLOBALS['SECURITY_GATE_TRANSITIONS'] = [
    'not_ready'             => ['ready_for_review'],
    'ready_for_review'      => ['in_review'],
    'in_review'             => ['passed', 'passed_with_conditions', 'blocked'],
    'passed'                => ['not_ready'],
    'passed_with_conditions'=> ['not_ready'],
    'blocked'               => ['not_ready'],
];

// Canonical risk-level rank (from the canonical risk_levels table names).
$GLOBALS['SECURITY_GATE_RISK_LEVEL_RANK'] = [
    'insignificant' => 0,
    'low'           => 1,
    'medium'        => 2,
    'high'          => 3,
    'very high'     => 4,
];

// Finding severities that block the gate by default policy (configurable).
$GLOBALS['SECURITY_GATE_BLOCK_SEVERITIES'] = ['critical', 'high'];

// Finding statuses considered resolved/terminal for the gate.
$GLOBALS['SECURITY_GATE_FINDING_RESOLVED'] = ['closed'];

// Reconciliation states that satisfy the gate (terminal states only).
$GLOBALS['SECURITY_GATE_RECONCILIATION_SATISFIED'] = ['accepted_no_change', 'applied'];

// Controlled lifecycle milestone: the release transition the gate authorizes.
$GLOBALS['SECURITY_GATE_MILESTONE'] = ['from' => 'active', 'to' => 'completed'];

/**
 * Canonical audit-log object id for security gates (offset +6000).
 *
 * @param int $gate_id
 * @return int
 */
function security_gate_audit_object_id($gate_id)
{
    return (int) $gate_id + 6000;
}

/**
 * Write a security-gate audit entry (canonical audit_log, log_type 'security_gate').
 *
 * @param int    $gate_id
 * @param int    $user_id
 * @param string $action
 * @param mixed  $old
 * @param mixed  $new
 */
function security_gate_audit($gate_id, $user_id, $action, $old = null, $new = null)
{
    $detail = [];
    if ($old !== null) {
        $detail[] = 'old=' . (is_scalar($old) ? (string) $old : json_encode($old));
    }
    if ($new !== null) {
        $detail[] = 'new=' . (is_scalar($new) ? (string) $new : json_encode($new));
    }
    $message = 'Security gate ' . (int) $gate_id . ' ' . $action . ' by username "' . ($_SESSION['user'] ?? '') . '"'
        . ($detail ? ' [' . implode('; ', $detail) . ']' : '') . '.';
    write_log(security_gate_audit_object_id((int) $gate_id), (int) $user_id, $message, 'security_gate');
}

/**
 * Whether a stored gate state transition is allowed.
 *
 * @param string $from
 * @param string $to
 * @return bool
 */
function security_gate_transition_allowed($from, $to)
{
    $t = $GLOBALS['SECURITY_GATE_TRANSITIONS'] ?? [];
    return isset($t[$from]) && in_array($to, $t[$from], true);
}

/**
 * Load the default active policy.
 *
 * @return array|null
 */
function security_gate_policy_default()
{
    $db = db_open();
    $stmt = $db->prepare('SELECT * FROM security_gate_policies WHERE active = 1 ORDER BY id ASC LIMIT 1');
    $stmt->execute();
    $policy = $stmt->fetch(PDO::FETCH_ASSOC);
    db_close($db);
    return $policy ?: null;
}

/**
 * Load a policy.
 *
 * @param int $policy_id
 * @return array|null
 */
function security_gate_policy_get($policy_id)
{
    $policy_id = (int) $policy_id;
    $db = db_open();
    $stmt = $db->prepare('SELECT * FROM security_gate_policies WHERE id = :id');
    $stmt->bindParam(':id', $policy_id, PDO::PARAM_INT);
    $stmt->execute();
    $policy = $stmt->fetch(PDO::FETCH_ASSOC);
    db_close($db);
    return $policy ?: null;
}

/**
 * Load the criteria configuration for a policy (ordered).
 *
 * @param int $policy_id
 * @return array
 */
function security_gate_criteria_for_policy($policy_id)
{
    $policy_id = (int) $policy_id;
    $db = db_open();
    $stmt = $db->prepare('SELECT * FROM security_gate_criteria WHERE policy_id = :policy_id ORDER BY sort_order ASC, id ASC');
    $stmt->bindParam(':policy_id', $policy_id, PDO::PARAM_INT);
    $stmt->execute();
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    db_close($db);
    foreach ($rows as &$row) {
        $row['config'] = json_decode((string) $row['config'], true) ?: [];
    }
    return $rows;
}

/**
 * Load a gate with project context.
 *
 * @param int $gate_id
 * @return array|null
 */
function security_gate_get($gate_id)
{
    $gate_id = (int) $gate_id;
    if ($gate_id <= 0) {
        return null;
    }
    $db = db_open();
    $stmt = $db->prepare(
        "SELECT g.*, p.name AS project_name, p.center_id, p.team_id, p.lifecycle_stage,
                p.security_classification, p.project_owner, p.business_owner
         FROM security_gates g
         INNER JOIN projects p ON p.value = g.project_id
         WHERE g.id = :id"
    );
    $stmt->bindParam(':id', $gate_id, PDO::PARAM_INT);
    $stmt->execute();
    $gate = $stmt->fetch(PDO::FETCH_ASSOC);
    db_close($db);
    if ($gate && !empty($gate['project_name'])) {
        $gate['project_name'] = try_decrypt($gate['project_name']);
    }
    return $gate ?: null;
}

/**
 * Load the gate for a project (if any).
 *
 * @param int $project_id
 * @return array|null
 */
function security_gate_get_by_project($project_id)
{
    $project_id = (int) $project_id;
    if ($project_id <= 0) {
        return null;
    }
    $db = db_open();
    $stmt = $db->prepare('SELECT id FROM security_gates WHERE project_id = :project_id LIMIT 1');
    $stmt->bindParam(':project_id', $project_id, PDO::PARAM_INT);
    $stmt->execute();
    $gateId = (int) $stmt->fetchColumn();
    db_close($db);
    return $gateId > 0 ? security_gate_get($gateId) : null;
}

/**
 * Defense-in-depth project-scope check for a gate.
 *
 * @param int   $user_id
 * @param array $gate security_gate_get() row
 * @return bool
 */
function security_gate_user_in_project_scope($user_id, $gate)
{
    $user_id = (int) $user_id;
    $project = function_exists('project_get') ? project_get((int) ($gate['project_id'] ?? 0)) : null;
    if ($project === null) {
        return false;
    }
    return project_in_user_scope($user_id, $project);
}

/**
 * List gates within the user's project scope (SQL-side filtering).
 *
 * @param int   $user_id
 * @param array $filters project_id, state, classification
 * @return array
 */
function security_gate_list($user_id, array $filters = [])
{
    $user_id = (int) $user_id;
    $where = [];
    $params = [];

    $scope = function_exists('project_scope_sql_filter') ? project_scope_sql_filter($user_id, 'p') : ['sql' => '', 'params' => []];
    if ($scope['sql'] !== '') {
        $where[] = $scope['sql'];
    }
    if (!empty($filters['project_id'])) {
        $where[] = 'g.project_id = :project_id';
        $params[':project_id'] = (int) $filters['project_id'];
    }
    if (!empty($filters['state'])) {
        $where[] = 'g.state = :state';
        $params[':state'] = (string) $filters['state'];
    }

    $db = db_open();
    $sql = "SELECT g.*, p.name AS project_name, p.lifecycle_stage, p.security_classification
            FROM security_gates g
            INNER JOIN projects p ON p.value = g.project_id";
    if ($where) {
        $sql .= ' WHERE ' . implode(' AND ', $where);
    }
    $sql .= ' ORDER BY g.id DESC';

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
 * Latest evaluation for a gate (authoritative current evaluation).
 *
 * @param int $gate_id
 * @return array|null
 */
function security_gate_latest_evaluation($gate_id)
{
    $gate_id = (int) $gate_id;
    $db = db_open();
    $stmt = $db->prepare('SELECT * FROM security_gate_evaluations WHERE gate_id = :gate_id ORDER BY id DESC LIMIT 1');
    $stmt->bindParam(':gate_id', $gate_id, PDO::PARAM_INT);
    $stmt->execute();
    $evaluation = $stmt->fetch(PDO::FETCH_ASSOC);
    db_close($db);
    if ($evaluation) {
        $evaluation['criteria'] = json_decode((string) $evaluation['criteria_json'], true) ?: [];
    }
    return $evaluation ?: null;
}

/**
 * Deterministic evaluation fingerprint from authoritative canonical inputs.
 * Any material change to classification, assessment, risk, CE, finding,
 * reconciliation, compliance, exception, or policy state changes the fingerprint.
 *
 * @param int $project_id
 * @param int $policy_id
 * @return string sha256 hex
 */
function security_gate_evaluation_fingerprint($project_id, $policy_id = 0)
{
    $project_id = (int) $project_id;
    $policy_id = (int) $policy_id;
    $db = db_open();

    $project = project_get($project_id);
    if ($project === null) {
        db_close($db);
        return sha1('missing-project:' . $project_id);
    }
    $parts = [];

    // Project classification (effective). lifecycle_stage is the gate's own output
    // (the controlled milestone transition) and is therefore NOT part of the
    // evidence fingerprint (the gate must not self-invalidate on its own action).
    $parts[] = 'cls=' . (string) ($project['security_classification'] ?? '')
        . ':calc=' . (string) ($project['classification_calculated'] ?? '')
        . ':ovr=' . (string) ($project['classification_override'] ?? '');

    // Assessments.
    $stmt = $db->prepare('SELECT id, status FROM project_security_assessments WHERE project_id = :pid ORDER BY id ASC');
    $stmt->bindParam(':pid', $project_id, PDO::PARAM_INT);
    $stmt->execute();
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $a) {
        $parts[] = 'assess=' . (int) $a['id'] . ':' . $a['status'];
    }

    // Profiles.
    if (function_exists('project_get_profiles')) {
        $parts[] = 'profiles=' . implode(',', project_get_profiles($project_id));
    }

    // Risks + risk scores.
    $stmt = $db->prepare(
        'SELECT r.id, r.status, rs.calculated_risk, rs.target_risk
         FROM risks r LEFT JOIN risk_scoring rs ON rs.id = r.id
         WHERE r.project_id = :pid ORDER BY r.id ASC'
    );
    $stmt->bindParam(':pid', $project_id, PDO::PARAM_INT);
    $stmt->execute();
    $riskIds = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $riskIds[] = (int) $r['id'];
        $parts[] = 'risk=' . (int) $r['id'] . ':' . $r['status'] . ':' . (string) $r['calculated_risk'] . ':' . (string) $r['target_risk'];
    }

    // CE (canonical risk_control_effectiveness) per risk.
    if ($riskIds) {
        $in = implode(',', array_map('intval', $riskIds));
        $stmt = $db->query(
            "SELECT risk_id, GROUP_CONCAT(CONCAT(control_id, ':', status, ':', COALESCE(ce_operating_percent,0), ':', COALESCE(ce_target_percent,0)) ORDER BY control_id SEPARATOR '|') AS sig
             FROM risk_control_effectiveness WHERE risk_id IN ({$in}) GROUP BY risk_id"
        );
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $parts[] = 'rce=' . (int) $r['risk_id'] . '[' . (string) $r['sig'] . ']';
        }
    }

    // Findings.
    $stmt = $db->prepare(
        'SELECT id, severity, status, exception_id, risk_id FROM project_findings WHERE project_id = :pid ORDER BY id ASC'
    );
    $stmt->bindParam(':pid', $project_id, PDO::PARAM_INT);
    $stmt->execute();
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $f) {
        $parts[] = 'finding=' . (int) $f['id'] . ':' . $f['severity'] . ':' . $f['status'] . ':' . (int) ($f['exception_id'] ?? 0) . ':' . (int) ($f['risk_id'] ?? 0);
    }

    // Reconciliations.
    $stmt = $db->prepare(
        'SELECT r.id, r.state, COALESCE(r.decision, "") FROM finding_risk_reconciliations r
         INNER JOIN project_findings f ON f.id = r.finding_id
         WHERE f.project_id = :pid ORDER BY r.id ASC'
    );
    $stmt->bindParam(':pid', $project_id, PDO::PARAM_INT);
    $stmt->execute();
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $rec) {
        $parts[] = 'rec=' . (int) $rec['id'] . ':' . $rec['state'] . ':' . $rec['decision'];
    }

    // Compliance assignments.
    $stmt = $db->prepare('SELECT id, status, test_id FROM compliance_assignments WHERE project_id = :pid ORDER BY id ASC');
    $stmt->bindParam(':pid', $project_id, PDO::PARAM_INT);
    $stmt->execute();
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $ca) {
        $parts[] = 'ca=' . (int) $ca['id'] . ':' . $ca['status'] . ':' . (int) $ca['test_id'];
    }

    // Referenced exceptions.
    $stmt = $db->prepare(
        'SELECT e.value, e.approved, e.status, e.next_review_date
         FROM document_exceptions e
         INNER JOIN project_findings f ON f.exception_id = e.value
         WHERE f.project_id = :pid GROUP BY e.value ORDER BY e.value ASC'
    );
    $stmt->bindParam(':pid', $project_id, PDO::PARAM_INT);
    $stmt->execute();
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $e) {
        $parts[] = 'exc=' . (int) $e['value'] . ':' . (int) $e['approved'] . ':' . (int) $e['status'] . ':' . (string) $e['next_review_date'];
    }

    db_close($db);

    $parts[] = 'policy=' . $policy_id;
    return hash('sha256', implode('|', $parts));
}

/**
 * Build a criterion result record.
 *
 * @param array  $criterion criterion config row
 * @param string $status    pass|fail|warning|not_applicable
 * @param mixed  $actual
 * @param mixed  $expected
 * @param string $source
 * @param int    $source_id
 * @param string $reason
 * @return array
 */
function security_gate_criterion_result(array $criterion, $status, $actual, $expected, $source = '', $source_id = 0, $reason = '')
{
    return [
        'criterion'      => (string) ($criterion['criterion_key'] ?? ''),
        'label'          => (string) ($criterion['label'] ?? ''),
        'status'         => (string) $status,
        'required'       => (bool) ($criterion['required'] ?? false),
        'applies_to'     => (string) ($criterion['applies_to'] ?? 'all'),
        'actual_value'   => $actual,
        'expected_value' => $expected,
        'source'         => $source,
        'source_id'      => (int) $source_id,
        'reason'         => $reason,
        'evaluated_at'   => date('Y-m-d H:i:s'),
    ];
}

/**
 * Whether a classification is covered by a criterion's applies_to config.
 *
 * @param array  $criterion
 * @param string $classification low|medium|high|critical
 * @return bool
 */
function security_gate_criterion_applies(array $criterion, $classification)
{
    $applies = (string) ($criterion['applies_to'] ?? 'all');
    if ($applies === 'all' || $applies === '') {
        return true;
    }
    return in_array($classification, array_map('trim', explode(',', $applies)), true);
}

/**
 * Determine the worst canonical risk level rank among a project's risks.
 *
 * @param int   $project_id
 * @param array $riskIds reference to receive the project risk ids
 * @return int  highest rank (0 = no risks)
 */
function security_gate_project_risk_rank($project_id, &$riskIds = null)
{
    $project_id = (int) $project_id;
    $riskIds = [];
    $rank = $GLOBALS['SECURITY_GATE_RISK_LEVEL_RANK'] ?? [];
    $maxRank = 0;

    $db = db_open();
    $stmt = $db->prepare(
        'SELECT r.id, rs.calculated_risk FROM risks r
         LEFT JOIN risk_scoring rs ON rs.id = r.id
         WHERE r.project_id = :pid ORDER BY r.id ASC'
    );
    $stmt->bindParam(':pid', $project_id, PDO::PARAM_INT);
    $stmt->execute();
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    db_close($db);

    foreach ($rows as $row) {
        $riskIds[] = (int) $row['id'];
        $levelName = strtolower((string) map_score_to_level((string) ($row['calculated_risk'] ?? '')));
        $r = (int) ($rank[$levelName] ?? 0);
        if ($r > $maxRank) {
            $maxRank = $r;
        }
    }
    return $maxRank;
}

/**
 * Evaluate a single criterion against a project.
 *
 * @param array  $criterion
 * @param array  $project project_get() row
 * @return array criterion result
 */
function security_gate_eval_criterion(array $criterion, array $project)
{
    $key = (string) ($criterion['criterion_key'] ?? '');
    $project_id = (int) ($project['value'] ?? 0);
    $classification = strtolower((string) ($project['security_classification'] ?? 'low'));
    $config = $criterion['config'] ?? [];
    $db = db_open();

    // Not applicable for this classification.
    if (!security_gate_criterion_applies($criterion, $classification)) {
        db_close($db);
        return security_gate_criterion_result($criterion, 'not_applicable', null, null, 'classification', 0, "not applicable for classification {$classification}");
    }

    switch ($key) {
        case 'assessment_approved':
            $min = (int) ($config['min_approved'] ?? 1);
            $stmt = $db->prepare("SELECT COUNT(*) FROM project_security_assessments WHERE project_id = :pid AND status = 'approved'");
            $stmt->bindParam(':pid', $project_id, PDO::PARAM_INT);
            $stmt->execute();
            $count = (int) $stmt->fetchColumn();
            db_close($db);
            return security_gate_criterion_result(
                $criterion,
                $count >= $min ? 'pass' : 'fail',
                $count,
                "at least {$min} approved security assessment(s)",
                'project_security_assessments',
                0,
                $count >= $min ? 'approved assessment present' : 'no approved security assessment'
            );

        case 'risks_generated':
            $min = (int) ($config['min_risks'] ?? 1);
            $stmt = $db->prepare('SELECT COUNT(*) FROM risks WHERE project_id = :pid');
            $stmt->bindParam(':pid', $project_id, PDO::PARAM_INT);
            $stmt->execute();
            $count = (int) $stmt->fetchColumn();
            db_close($db);
            return security_gate_criterion_result(
                $criterion,
                $count >= $min ? 'pass' : 'fail',
                $count,
                "at least {$min} project risk(s)",
                'risks',
                0,
                $count >= $min ? 'required risks generated' : 'no project risks generated'
            );

        case 'risk_level_within_threshold':
            $threshold = (array) ($config['threshold'] ?? []);
            $allowed = (string) ($threshold[$classification] ?? 'very_high');
            $rankMap = $GLOBALS['SECURITY_GATE_RISK_LEVEL_RANK'] ?? [];
            $allowedRank = (int) ($rankMap[strtolower($allowed)] ?? 4);
            $riskIds = [];
            $worstRank = security_gate_project_risk_rank($project_id, $riskIds);
            if (empty($riskIds)) {
                db_close($db);
                return security_gate_criterion_result($criterion, 'not_applicable', null, null, 'risks', 0, 'no project risks to assess');
            }
            db_close($db);
            return security_gate_criterion_result(
                $criterion,
                $worstRank <= $allowedRank ? 'pass' : 'fail',
                "worst risk level rank {$worstRank}",
                "at or below {$allowed} (rank {$allowedRank}) for classification {$classification}",
                'risks',
                0,
                $worstRank <= $allowedRank ? 'all project risks within threshold' : 'project risk exceeds the configured risk level threshold'
            );

        case 'controls_assigned':
            $stmt = $db->prepare(
                "SELECT COUNT(*) FROM risks r
                 LEFT JOIN (SELECT risk_id, COUNT(*) c FROM risk_control_effectiveness WHERE status IN ('current','planned') GROUP BY risk_id) rce ON rce.risk_id = r.id
                 WHERE r.project_id = :pid AND (rce.c IS NULL OR rce.c = 0)"
            );
            $stmt->bindParam(':pid', $project_id, PDO::PARAM_INT);
            $stmt->execute();
            $unassigned = (int) $stmt->fetchColumn();
            $stmt2 = $db->prepare('SELECT COUNT(*) FROM risks WHERE project_id = :pid');
            $stmt2->bindParam(':pid', $project_id, PDO::PARAM_INT);
            $stmt2->execute();
            $total = (int) $stmt2->fetchColumn();
            db_close($db);
            if ($total === 0) {
                return security_gate_criterion_result($criterion, 'not_applicable', null, null, 'risks', 0, 'no project risks to assess');
            }
            return security_gate_criterion_result(
                $criterion,
                $unassigned === 0 ? 'pass' : 'fail',
                "{$unassigned} of {$total} risks without a control",
                'every project risk has at least one assigned control',
                'risks',
                0,
                $unassigned === 0 ? 'all project risks have assigned controls' : 'project risk(s) without assigned controls'
            );

        case 'ce_current':
            $stmt = $db->prepare(
                "SELECT COUNT(*) FROM risks r
                 LEFT JOIN (SELECT risk_id, COUNT(*) c FROM risk_control_effectiveness WHERE status = 'current' AND ce_operating_percent IS NOT NULL GROUP BY risk_id) ce ON ce.risk_id = r.id
                 WHERE r.project_id = :pid AND (ce.c IS NULL OR ce.c = 0)"
            );
            $stmt->bindParam(':pid', $project_id, PDO::PARAM_INT);
            $stmt->execute();
            $missingCe = (int) $stmt->fetchColumn();
            $stmt2 = $db->prepare('SELECT COUNT(*) FROM risks WHERE project_id = :pid');
            $stmt2->bindParam(':pid', $project_id, PDO::PARAM_INT);
            $stmt2->execute();
            $total = (int) $stmt2->fetchColumn();
            db_close($db);
            if ($total === 0) {
                return security_gate_criterion_result($criterion, 'not_applicable', null, null, 'risks', 0, 'no project risks to assess');
            }
            return security_gate_criterion_result(
                $criterion,
                $missingCe === 0 ? 'pass' : 'fail',
                "{$missingCe} of {$total} risks without current CE",
                'every project risk has a current operating CE (canonical compute_ce_pipeline result)',
                'risk_control_effectiveness',
                0,
                $missingCe === 0 ? 'current CE present for all project risks' : 'missing/stale current CE — route to the owning Risk workflow'
            );

        case 'compliance_finalized':
            $stmt = $db->prepare('SELECT status, COUNT(*) c FROM compliance_assignments WHERE project_id = :pid GROUP BY status');
            $stmt->bindParam(':pid', $project_id, PDO::PARAM_INT);
            $stmt->execute();
            $byStatus = [];
            $total = 0;
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $byStatus[$row['status']] = (int) $row['c'];
                $total += (int) $row['c'];
            }
            db_close($db);
            $required = (bool) ($criterion['required'] ?? true);
            if ($total === 0) {
                // Required tier (high/critical): missing required evidence -> FAIL (never silent PASS).
                if ($required) {
                    return security_gate_criterion_result($criterion, 'fail', 0, 'all required compliance assignments finalized', 'compliance_assignments', 0, 'no compliance assignments exist for a classification that requires them');
                }
                return security_gate_criterion_result($criterion, 'not_applicable', 0, null, 'compliance_assignments', 0, 'no compliance assignments for this project');
            }
            $finalized = (int) ($byStatus['finalized'] ?? 0);
            $pass = $finalized === $total;
            $detail = [];
            foreach ($byStatus as $s => $c) {
                $detail[] = "{$s}={$c}";
            }
            return security_gate_criterion_result(
                $criterion,
                $pass ? 'pass' : 'fail',
                implode(', ', $detail),
                'all compliance assignments finalized',
                'compliance_assignments',
                0,
                $pass ? 'all compliance assignments finalized' : 'compliance assignment(s) not finalized'
            );

        case 'findings_resolved':
            $block = $GLOBALS['SECURITY_GATE_BLOCK_SEVERITIES'] ?? ['critical', 'high'];
            if (isset($config['block_severities']) && is_array($config['block_severities']) && $config['block_severities']) {
                $block = array_map('strval', $config['block_severities']);
            }
            $resolved = $GLOBALS['SECURITY_GATE_FINDING_RESOLVED'] ?? ['closed'];
            $stmt = $db->prepare(
                'SELECT id, severity, status, exception_id FROM project_findings WHERE project_id = :pid ORDER BY id ASC'
            );
            $stmt->bindParam(':pid', $project_id, PDO::PARAM_INT);
            $stmt->execute();
            $findings = $stmt->fetchAll(PDO::FETCH_ASSOC);
            db_close($db);

            $blocking = [];
            $covered = [];
            foreach ($findings as $f) {
                if (!in_array($f['severity'], $block, true)) {
                    continue;
                }
                if (in_array($f['status'], $resolved, true)) {
                    continue;
                }
                $exceptionId = (int) ($f['exception_id'] ?? 0);
                if ($exceptionId > 0 && security_gate_exception_valid($exceptionId)) {
                    $covered[] = (int) $f['id'];
                    continue;
                }
                $blocking[] = (int) $f['id'];
            }
            if ($blocking) {
                return security_gate_criterion_result(
                    $criterion,
                    'fail',
                    count($blocking),
                    'no open ' . implode('/', $block) . ' findings without a valid exception',
                    'project_findings',
                    (int) $blocking[0],
                    'open blocking finding(s): ' . implode(', ', array_map('intval', $blocking))
                );
            }
            return security_gate_criterion_result(
                $criterion,
                'pass',
                count($covered),
                'no open blocking findings',
                'project_findings',
                0,
                $covered ? 'all open blocking findings are covered by valid exceptions' : 'no open blocking findings'
            );

        case 'reconciliations_complete':
            $satisfied = $GLOBALS['SECURITY_GATE_RECONCILIATION_SATISFIED'] ?? ['accepted_no_change', 'applied'];
            $stmt = $db->prepare(
                "SELECT r.id, r.state FROM finding_risk_reconciliations r
                 INNER JOIN project_findings f ON f.id = r.finding_id
                 WHERE f.project_id = :pid AND r.state NOT IN ('accepted_no_change','applied')
                 ORDER BY r.id ASC"
            );
            $stmt->bindParam(':pid', $project_id, PDO::PARAM_INT);
            $stmt->execute();
            $pending = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $totalStmt = $db->prepare(
                'SELECT COUNT(*) FROM finding_risk_reconciliations r INNER JOIN project_findings f ON f.id = r.finding_id WHERE f.project_id = :pid'
            );
            $totalStmt->bindParam(':pid', $project_id, PDO::PARAM_INT);
            $totalStmt->execute();
            $total = (int) $totalStmt->fetchColumn();
            db_close($db);
            if ($total === 0) {
                return security_gate_criterion_result($criterion, 'not_applicable', 0, null, 'finding_risk_reconciliations', 0, 'no reconciliations for this project');
            }
            if ($pending) {
                return security_gate_criterion_result(
                    $criterion,
                    'fail',
                    count($pending),
                    'all reconciliations in a terminal state (' . implode(', ', $satisfied) . ')',
                    'finding_risk_reconciliations',
                    (int) $pending[0]['id'],
                    'non-terminal reconciliation(s): ' . implode(', ', array_map(fn ($r) => $r['id'] . ':' . $r['state'], $pending))
                );
            }
            return security_gate_criterion_result(
                $criterion,
                'pass',
                $total,
                'all reconciliations in a terminal state',
                'finding_risk_reconciliations',
                0,
                'all reconciliations complete'
            );

        case 'exceptions_valid':
            $stmt = $db->prepare(
                'SELECT DISTINCT e.value FROM document_exceptions e INNER JOIN project_findings f ON f.exception_id = e.value WHERE f.project_id = :pid'
            );
            $stmt->bindParam(':pid', $project_id, PDO::PARAM_INT);
            $stmt->execute();
            $exceptionIds = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN, 0));
            db_close($db);
            if (!$exceptionIds) {
                return security_gate_criterion_result($criterion, 'not_applicable', null, null, 'document_exceptions', 0, 'no exceptions referenced by project findings');
            }
            $invalid = [];
            foreach ($exceptionIds as $eid) {
                if (!security_gate_exception_valid($eid)) {
                    $invalid[] = $eid;
                }
            }
            return security_gate_criterion_result(
                $criterion,
                $invalid ? 'fail' : 'pass',
                count($invalid),
                'all referenced exceptions approved, active, and unexpired',
                'document_exceptions',
                $invalid ? (int) $invalid[0] : 0,
                $invalid ? 'invalid/expired exception(s): ' . implode(', ', array_map('intval', $invalid)) : 'all referenced exceptions valid'
            );

        default:
            db_close($db);
            return security_gate_criterion_result($criterion, 'not_applicable', null, null, '', 0, 'unknown criterion');
    }
}

/**
 * Whether an exception is valid (approved, active/Open, not expired).
 *
 * @param int $exception_id
 * @return bool
 */
function security_gate_exception_valid($exception_id)
{
    $exception_id = (int) $exception_id;
    if ($exception_id <= 0) {
        return false;
    }
    $db = db_open();
    $stmt = $db->prepare('SELECT approved, status, next_review_date FROM document_exceptions WHERE value = :id');
    $stmt->bindParam(':id', $exception_id, PDO::PARAM_INT);
    $stmt->execute();
    $exception = $stmt->fetch(PDO::FETCH_ASSOC);
    db_close($db);
    if ($exception === false) {
        return false;
    }
    if ((int) $exception['approved'] !== 1) {
        return false;
    }
    // status: 1 = Open, 2 = Closed (document_exceptions_status).
    if ((int) $exception['status'] !== 1) {
        return false;
    }
    $next = (string) $exception['next_review_date'];
    if ($next !== '' && $next !== '0000-00-00' && strtotime($next) < strtotime(date('Y-m-d'))) {
        return false;
    }
    return true;
}

/**
 * Compute a full gate evaluation (server-side, explainable).
 *
 * @param int $user_id
 * @param int $gate_id
 * @return array{evaluation:array|null, error:string|null}
 */
function security_gate_evaluate($user_id, $gate_id)
{
    $user_id = (int) $user_id;
    $gate_id = (int) $gate_id;
    $gate = security_gate_get($gate_id);
    if ($gate === null) {
        return ['evaluation' => null, 'error' => 'gate not found'];
    }
    if (!security_gate_user_in_project_scope($user_id, $gate)) {
        return ['evaluation' => null, 'error' => 'gate out of user scope'];
    }

    $project = project_get((int) $gate['project_id']);
    if ($project === null) {
        return ['evaluation' => null, 'error' => 'project not found'];
    }

    $criteria = security_gate_criteria_for_policy((int) $gate['policy_id']);
    $fingerprint = security_gate_evaluation_fingerprint((int) $project['value'], (int) $gate['policy_id']);

    $results = [];
    $overall = 'pass';
    foreach ($criteria as $criterion) {
        $result = security_gate_eval_criterion($criterion, $project);
        $results[] = $result;
        if (($result['status'] ?? '') === 'fail') {
            $overall = 'fail';
        }
    }

    $db = db_open();

    // Idempotency: same fingerprint -> reuse the existing evaluation row.
    $stmt = $db->prepare('SELECT id FROM security_gate_evaluations WHERE gate_id = :gate_id AND fingerprint = :fp ORDER BY id ASC LIMIT 1');
    $stmt->bindParam(':gate_id', $gate_id, PDO::PARAM_INT);
    $stmt->bindParam(':fp', $fingerprint);
    $stmt->execute();
    $existingId = (int) $stmt->fetchColumn();
    if ($existingId > 0) {
        db_close($db);
        $evaluation = security_gate_latest_evaluation($gate_id);
        return ['evaluation' => $evaluation, 'error' => null];
    }

    $stmt = $db->prepare(
        'INSERT INTO security_gate_evaluations (gate_id, fingerprint, overall, criteria_json, evaluated_by, evaluated_at)
         VALUES (:gate_id, :fp, :overall, :criteria_json, :evaluated_by, NOW())'
    );
    $stmt->bindParam(':gate_id', $gate_id, PDO::PARAM_INT);
    $stmt->bindParam(':fp', $fingerprint);
    $stmt->bindParam(':overall', $overall);
    $criteriaJson = json_encode($results);
    $stmt->bindParam(':criteria_json', $criteriaJson);
    $stmt->bindParam(':evaluated_by', $user_id, PDO::PARAM_INT);
    $stmt->execute();

    // Stale detection: a terminal decision based on a different fingerprint is marked stale.
    $terminal = ['passed', 'passed_with_conditions', 'blocked'];
    if (in_array($gate['state'], $terminal, true) && (string) $gate['evaluation_fingerprint'] !== $fingerprint) {
        $stmt = $db->prepare('UPDATE security_gates SET stale = 1 WHERE id = :id');
        $stmt->bindParam(':id', $gate_id, PDO::PARAM_INT);
        $stmt->execute();
        security_gate_audit($gate_id, $user_id, 'stale_marked', $gate['evaluation_fingerprint'], $fingerprint);
    }

    db_close($db);

    security_gate_audit($gate_id, $user_id, 'evaluation', null, ['overall' => $overall, 'fingerprint' => $fingerprint]);
    return ['evaluation' => security_gate_latest_evaluation($gate_id), 'error' => null];
}

/**
 * Create a gate for a project (idempotent; one gate per project).
 *
 * @param int      $user_id
 * @param int      $project_id
 * @param int|null $policy_id
 * @return array{id:int|null, error:string|null, duplicate:bool}
 */
function security_gate_create($user_id, $project_id, $policy_id = null)
{
    $user_id = (int) $user_id;
    $project_id = (int) $project_id;
    $policy_id = $policy_id === null ? 0 : (int) $policy_id;

    $project = project_get($project_id);
    if ($project === null) {
        return ['id' => null, 'error' => 'project not found', 'duplicate' => false];
    }
    if (!project_in_user_scope($user_id, $project)) {
        return ['id' => null, 'error' => 'project out of user scope', 'duplicate' => false];
    }

    if ($policy_id <= 0) {
        $policy = security_gate_policy_default();
        if ($policy === null) {
            return ['id' => null, 'error' => 'no active gate policy', 'duplicate' => false];
        }
        $policy_id = (int) $policy['id'];
    } elseif (security_gate_policy_get($policy_id) === null) {
        return ['id' => null, 'error' => 'policy not found', 'duplicate' => false];
    }

    $db = db_open();
    $stmt = $db->prepare('SELECT id FROM security_gates WHERE project_id = :project_id LIMIT 1');
    $stmt->bindParam(':project_id', $project_id, PDO::PARAM_INT);
    $stmt->execute();
    $existing = (int) $stmt->fetchColumn();
    if ($existing > 0) {
        db_close($db);
        return ['id' => $existing, 'error' => null, 'duplicate' => true];
    }

    $stmt = $db->prepare(
        'INSERT INTO security_gates (project_id, policy_id, state, created_by) VALUES (:project_id, :policy_id, "not_ready", :created_by)'
    );
    $stmt->bindParam(':project_id', $project_id, PDO::PARAM_INT);
    $stmt->bindParam(':policy_id', $policy_id, PDO::PARAM_INT);
    $stmt->bindParam(':created_by', $user_id, PDO::PARAM_INT);
    $stmt->execute();
    $id = (int) $db->lastInsertId();
    db_close($db);

    if ($id > 0) {
        security_gate_audit($id, $user_id, 'created', null, ['project' => $project_id, 'policy' => $policy_id]);
    }
    return ['id' => $id, 'error' => null, 'duplicate' => false];
}

/**
 * Guarded state transition: only succeeds when the gate is in $from.
 * Optimistic concurrency guard (single valid terminal decision wins).
 * Optionally runs on a caller-provided connection (transactional integrity).
 *
 * @param int          $gate_id
 * @param string       $from
 * @param array        $set field => value
 * @param PDO|null     $db   optional connection to run on (must be transactional caller)
 * @return int rowCount (1 = applied, 0 = concurrency/invalid state)
 */
function security_gate_guarded_update($gate_id, $from, array $set, $db = null)
{
    $gate_id = (int) $gate_id;
    $ownConnection = false;
    if (!($db instanceof PDO)) {
        $db = db_open();
        $ownConnection = true;
    }
    $assignments = [];
    $params = [];
    foreach ($set as $field => $value) {
        $field = preg_replace('/[^A-Za-z0-9_]/', '', $field);
        $assignments[] = "`{$field}` = :f_{$field}";
        $params[":f_{$field}"] = $value;
    }
    $assignments[] = 'updated_at = NOW()';
    $params[':id'] = $gate_id;
    $params[':from'] = $from;
    $stmt = $db->prepare(
        'UPDATE security_gates SET ' . implode(', ', $assignments) . ' WHERE id = :id AND state = :from'
    );
    foreach ($params as $k => $v) {
        $stmt->bindValue($k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
    }
    $stmt->execute();
    $rowCount = (int) $stmt->rowCount();
    if ($ownConnection) {
        db_close($db);
    }
    return $rowCount;
}

/**
 * Perform the controlled lifecycle milestone transition (active -> completed).
 * Additive; no-op when the project is not in the "from" state. Optionally runs
 * on a caller-provided connection (transactional integrity).
 *
 * @param int       $project_id
 * @param PDO|null  $db optional connection to run on (must be transactional caller)
 * @return bool true when a transition was applied
 */
function security_gate_apply_lifecycle_transition($project_id, $db = null)
{
    $project_id = (int) $project_id;
    $milestone = $GLOBALS['SECURITY_GATE_MILESTONE'] ?? ['from' => 'active', 'to' => 'completed'];
    $ownConnection = false;
    if (!($db instanceof PDO)) {
        $db = db_open();
        $ownConnection = true;
    }
    $stmt = $db->prepare('UPDATE projects SET lifecycle_stage = :to WHERE value = :id AND lifecycle_stage = :from');
    $stmt->bindParam(':to', $milestone['to']);
    $stmt->bindParam(':id', $project_id, PDO::PARAM_INT);
    $stmt->bindParam(':from', $milestone['from']);
    $stmt->execute();
    $rowCount = (int) $stmt->rowCount();
    if ($ownConnection) {
        db_close($db);
    }
    return $rowCount === 1;
}

/**
 * Request review: recompute evaluation; only a PASS evaluation advances the gate
 * to ready_for_review (never a silent PASS; missing evidence => fail).
 *
 * @param int $user_id
 * @param int $gate_id
 * @return array{success:bool, error:string|null}
 */
function security_gate_request_review($user_id, $gate_id)
{
    $user_id = (int) $user_id;
    $gate_id = (int) $gate_id;
    $gate = security_gate_get($gate_id);
    if ($gate === null) {
        return ['success' => false, 'error' => 'gate not found'];
    }
    if (!security_gate_user_in_project_scope($user_id, $gate)) {
        return ['success' => false, 'error' => 'gate out of user scope'];
    }
    if ($gate['state'] !== 'not_ready') {
        return ['success' => false, 'error' => "gate is not in not_ready (state {$gate['state']})"];
    }

    $evaluation = security_gate_evaluate($user_id, $gate_id);
    if (($evaluation['error'] ?? null) !== null) {
        return ['success' => false, 'error' => $evaluation['error']];
    }
    $eval = $evaluation['evaluation'] ?? null;
    if ($eval === null || ($eval['overall'] ?? '') !== 'pass') {
        return ['success' => false, 'error' => 'gate evaluation does not pass; missing required evidence remains'];
    }

    $rowCount = security_gate_guarded_update($gate_id, 'not_ready', [
        'state'                 => 'ready_for_review',
        'requested_by'          => $user_id,
        'requested_at'          => date('Y-m-d H:i:s'),
        'evaluation_fingerprint' => (string) $eval['fingerprint'],
        'stale'                 => 0,
    ]);
    if ($rowCount !== 1) {
        return ['success' => false, 'error' => 'gate was modified concurrently'];
    }
    security_gate_audit($gate_id, $user_id, 'submitted', null, ['fingerprint' => $eval['fingerprint']]);
    return ['success' => true, 'error' => null];
}

/**
 * Start review: assign a reviewer (ready_for_review -> in_review).
 * SoD: the reviewer must differ from the gate requester/creator.
 *
 * @param int $user_id
 * @param int $gate_id
 * @return array{success:bool, error:string|null}
 */
function security_gate_start_review($user_id, $gate_id)
{
    $user_id = (int) $user_id;
    $gate_id = (int) $gate_id;
    $gate = security_gate_get($gate_id);
    if ($gate === null) {
        return ['success' => false, 'error' => 'gate not found'];
    }
    if (!security_gate_user_in_project_scope($user_id, $gate)) {
        return ['success' => false, 'error' => 'gate out of user scope'];
    }
    if ($gate['state'] !== 'ready_for_review') {
        return ['success' => false, 'error' => "gate is not in ready_for_review (state {$gate['state']})"];
    }
    $requester = (int) ($gate['requested_by'] ?? $gate['created_by'] ?? 0);
    if ($requester > 0 && $requester === $user_id) {
        return ['success' => false, 'error' => 'gate requester cannot review own security gate (segregation of duties)'];
    }

    $rowCount = security_gate_guarded_update($gate_id, 'ready_for_review', [
        'state'       => 'in_review',
        'reviewer_id' => $user_id,
        'reviewed_at' => date('Y-m-d H:i:s'),
    ]);
    if ($rowCount !== 1) {
        return ['success' => false, 'error' => 'gate was modified concurrently'];
    }
    security_gate_audit($gate_id, $user_id, 'review_started', null, ['reviewer' => $user_id]);
    return ['success' => true, 'error' => null];
}

/**
 * Approve a gate (in_review -> passed) + controlled lifecycle transition,
 * transactional: the decision, the lifecycle transition, and the audit stay
 * consistent (Gate = passed never coexists with Project = pre-milestone).
 *
 * @param int    $user_id
 * @param int    $gate_id
 * @param string $rationale
 * @return array{success:bool, error:string|null}
 */
function security_gate_approve($user_id, $gate_id, $rationale = '')
{
    return security_gate_decide($user_id, $gate_id, 'passed', $rationale, []);
}

/**
 * Conditional pass (in_review -> passed_with_conditions) with tracked conditions.
 * Conditions are validated first; the lifecycle is NOT auto-transitioned (open
 * conditions remain the gate). No decision/audit written on invalid conditions.
 *
 * @param int    $user_id
 * @param int    $gate_id
 * @param string $rationale
 * @param array  $conditions each: {title, reference_type?, reference_id?, owner_id?, due_date?}
 * @return array{success:bool, error:string|null}
 */
function security_gate_conditional($user_id, $gate_id, $rationale = '', array $conditions = [])
{
    return security_gate_decide($user_id, $gate_id, 'passed_with_conditions', $rationale, $conditions);
}

/**
 * Block a gate (in_review -> blocked).
 *
 * @param int    $user_id
 * @param int    $gate_id
 * @param string $rationale
 * @return array{success:bool, error:string|null}
 */
function security_gate_block($user_id, $gate_id, $rationale = '')
{
    return security_gate_decide($user_id, $gate_id, 'blocked', $rationale, []);
}

/**
 * Shared decision implementation (approve/conditional/block).
 *
 * @param int    $user_id
 * @param int    $gate_id
 * @param string $decision passed|passed_with_conditions|blocked
 * @param string $rationale
 * @param array  $conditions
 * @return array{success:bool, error:string|null}
 */
function security_gate_decide($user_id, $gate_id, $decision, $rationale, array $conditions)
{
    $user_id = (int) $user_id;
    $gate_id = (int) $gate_id;
    $gate = security_gate_get($gate_id);
    if ($gate === null) {
        return ['success' => false, 'error' => 'gate not found'];
    }
    if (!security_gate_user_in_project_scope($user_id, $gate)) {
        return ['success' => false, 'error' => 'gate out of user scope'];
    }
    if ($gate['state'] !== 'in_review') {
        return ['success' => false, 'error' => "gate is not in in_review (state {$gate['state']})"];
    }
    if ((int) ($gate['reviewer_id'] ?? 0) !== $user_id) {
        return ['success' => false, 'error' => 'only the assigned reviewer can make a gate decision'];
    }
    if (trim((string) $rationale) === '') {
        return ['success' => false, 'error' => 'rationale is required for a gate decision'];
    }
    // SoD: the project owner / business owner cannot self-approve their project gate.
    $projectOwner = (int) ($gate['project_owner'] ?? 0);
    $businessOwner = (int) ($gate['business_owner'] ?? 0);
    if ($user_id === $projectOwner || $user_id === $businessOwner) {
        return ['success' => false, 'error' => 'project owner cannot approve their own security gate (segregation of duties)'];
    }

    // Validate conditions BEFORE any mutation (conditional pass).
    if ($decision === 'passed_with_conditions') {
        if (!$conditions) {
            return ['success' => false, 'error' => 'at least one condition is required for a conditional pass'];
        }
        foreach ($conditions as $condition) {
            if (trim((string) ($condition['title'] ?? '')) === '') {
                return ['success' => false, 'error' => 'each condition requires a title'];
            }
        }
    }

    $db = db_open();
    $db->beginTransaction();
    try {
        $rowCount = security_gate_guarded_update($gate_id, 'in_review', [
            'state'     => $decision,
            'decision'  => $decision,
            'rationale' => $rationale,
            'reviewed_at' => date('Y-m-d H:i:s'),
        ], $db);
        if ($rowCount !== 1) {
            throw new RuntimeException('gate was modified concurrently');
        }

        if ($decision === 'passed_with_conditions') {
            $stmt = $db->prepare(
                'INSERT INTO security_gate_conditions (gate_id, title, reference_type, reference_id, owner_id, due_date, created_by)
                 VALUES (:gate_id, :title, :reference_type, :reference_id, :owner_id, :due_date, :created_by)'
            );
            foreach ($conditions as $condition) {
                $referenceType = (string) ($condition['reference_type'] ?? '');
                $referenceId = (int) ($condition['reference_id'] ?? 0);
                $ownerId = (int) ($condition['owner_id'] ?? 0);
                $dueDate = (string) ($condition['due_date'] ?? '');
                $stmt->bindParam(':gate_id', $gate_id, PDO::PARAM_INT);
                $stmt->bindParam(':title', $condition['title']);
                $stmt->bindValue(':reference_type', $referenceType === '' ? null : $referenceType, $referenceType === '' ? PDO::PARAM_NULL : PDO::PARAM_STR);
                $stmt->bindValue(':reference_id', $referenceId > 0 ? $referenceId : null, $referenceId > 0 ? PDO::PARAM_INT : PDO::PARAM_NULL);
                $stmt->bindValue(':owner_id', $ownerId > 0 ? $ownerId : null, $ownerId > 0 ? PDO::PARAM_INT : PDO::PARAM_NULL);
                $stmt->bindValue(':due_date', $dueDate === '' ? null : $dueDate, $dueDate === '' ? PDO::PARAM_NULL : PDO::PARAM_STR);
                $stmt->bindParam(':created_by', $user_id, PDO::PARAM_INT);
                $stmt->execute();
            }
        }

        // Controlled lifecycle milestone transition is part of the same business
        // operation as the PASS/override decision (never Gate=passed + Project=old).
        if ($decision === 'passed' || $decision === 'override') {
            security_gate_apply_lifecycle_transition((int) $gate['project_id'], $db);
        }

        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        db_close($db);
        return ['success' => false, 'error' => 'gate decision failed: ' . $e->getMessage()];
    }
    db_close($db);

    security_gate_audit($gate_id, $user_id, 'decision:' . $decision, null, ['rationale' => $rationale, 'conditions' => count($conditions)]);
    return ['success' => true, 'error' => null];
}

/**
 * Authorized override (explicit, reason-required, audited, scope-aware).
 * Sets the gate to passed with decision=override and applies the controlled
 * lifecycle transition (a controlled force-pass, not an unrestricted flag).
 *
 * @param int    $user_id
 * @param int    $gate_id
 * @param string $rationale
 * @return array{success:bool, error:string|null}
 */
function security_gate_override($user_id, $gate_id, $rationale = '')
{
    $user_id = (int) $user_id;
    $gate_id = (int) $gate_id;
    $gate = security_gate_get($gate_id);
    if ($gate === null) {
        return ['success' => false, 'error' => 'gate not found'];
    }
    if (!security_gate_user_in_project_scope($user_id, $gate)) {
        return ['success' => false, 'error' => 'gate out of user scope'];
    }
    if (trim((string) $rationale) === '') {
        return ['success' => false, 'error' => 'an explicit rationale is required for an override'];
    }
    if (!in_array($gate['state'], ['not_ready', 'ready_for_review', 'in_review'], true)) {
        return ['success' => false, 'error' => "override only allowed from a non-terminal state (state {$gate['state']})"];
    }
    $projectOwner = (int) ($gate['project_owner'] ?? 0);
    $businessOwner = (int) ($gate['business_owner'] ?? 0);
    if ($user_id === $projectOwner || $user_id === $businessOwner) {
        return ['success' => false, 'error' => 'project owner cannot override their own security gate (segregation of duties)'];
    }

    $db = db_open();
    $db->beginTransaction();
    try {
        $from = (string) $gate['state'];
        $rowCount = security_gate_guarded_update($gate_id, $from, [
            'state'     => 'passed',
            'decision'  => 'override',
            'rationale' => $rationale,
            'reviewer_id' => $user_id,
            'reviewed_at' => date('Y-m-d H:i:s'),
            'stale'     => 0,
        ], $db);
        if ($rowCount !== 1) {
            throw new RuntimeException('gate was modified concurrently');
        }
        security_gate_apply_lifecycle_transition((int) $gate['project_id'], $db);
        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        db_close($db);
        return ['success' => false, 'error' => 'gate override failed: ' . $e->getMessage()];
    }
    db_close($db);

    security_gate_audit($gate_id, $user_id, 'override', null, ['rationale' => $rationale]);
    return ['success' => true, 'error' => null];
}

/**
 * Reopen a terminal gate (passed/passed_with_conditions/blocked -> not_ready).
 * Reason required; clears stale and decision.
 *
 * @param int    $user_id
 * @param int    $gate_id
 * @param string $rationale
 * @return array{success:bool, error:string|null}
 */
function security_gate_reopen($user_id, $gate_id, $rationale = '')
{
    $user_id = (int) $user_id;
    $gate_id = (int) $gate_id;
    $gate = security_gate_get($gate_id);
    if ($gate === null) {
        return ['success' => false, 'error' => 'gate not found'];
    }
    if (!security_gate_user_in_project_scope($user_id, $gate)) {
        return ['success' => false, 'error' => 'gate out of user scope'];
    }
    if (trim((string) $rationale) === '') {
        return ['success' => false, 'error' => 'a rationale is required to reopen a gate'];
    }
    if (!in_array($gate['state'], ['passed', 'passed_with_conditions', 'blocked'], true)) {
        return ['success' => false, 'error' => "gate is not in a terminal state (state {$gate['state']})"];
    }

    $rowCount = security_gate_guarded_update($gate_id, (string) $gate['state'], [
        'state'     => 'not_ready',
        'decision'  => null,
        'reviewer_id' => null,
        'rationale' => $rationale,
        'stale'     => 0,
    ]);
    if ($rowCount !== 1) {
        return ['success' => false, 'error' => 'gate was modified concurrently'];
    }
    security_gate_audit($gate_id, $user_id, 'reopened', $gate['state'], null);
    return ['success' => true, 'error' => null];
}

/**
 * Derived gate status: applies stale detection without mutating state.
 *
 * @param array $gate security_gate_get() row
 * @return array{status:string, stale:bool, fingerprint_changed:bool, current_fingerprint:string}
 */
function security_gate_derived_status(array $gate)
{
    $currentFingerprint = security_gate_evaluation_fingerprint((int) ($gate['project_id'] ?? 0), (int) ($gate['policy_id'] ?? 0));
    $storedFingerprint = (string) ($gate['evaluation_fingerprint'] ?? '');
    $terminal = in_array((string) ($gate['state'] ?? ''), ['passed', 'passed_with_conditions', 'blocked'], true);
    $fingerprintChanged = $terminal && $storedFingerprint !== '' && $storedFingerprint !== $currentFingerprint;

    $stale = (int) ($gate['stale'] ?? 0) === 1 || $fingerprintChanged;
    $status = $stale ? 'stale' : (string) ($gate['state'] ?? 'not_ready');
    return [
        'status'              => $status,
        'stale'               => $stale,
        'fingerprint_changed' => $fingerprintChanged,
        'current_fingerprint' => $currentFingerprint,
    ];
}