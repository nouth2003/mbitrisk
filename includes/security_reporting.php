<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * Portfolio & Security Reporting — Phase 9.
 *
 * READ-ONLY reporting projection of the canonical security model. It NEVER
 * mutates risks, risk_scoring, risk_control_effectiveness, framework_control_*
 * tables, project_findings, finding_risk_reconciliations, security_gates,
 * security_monitoring, security_reassessment_requests, document_exceptions, or
 * projects. It never calls compute_ce_pipeline() and never recomputes Risk/CE.
 *
 * Principles:
 *   - SQL-side aggregation and scope filtering (project_scope_sql_filter) —
 *     never load-everything-then-filter-in-PHP, never N+1 get_risk_scores().
 *   - Canonical score sources (risk_scoring stored columns; risk_levels
 *     thresholds via the same score-based mapping the Security Gate uses).
 *   - Bound prepared statements; validated filter/sort/pagination allowlists.
 */

require_once(realpath(__DIR__ . '/functions.php'));
require_once(realpath(__DIR__ . '/rbac_unified.php'));
require_once(realpath(__DIR__ . '/project_security.php'));
require_once(realpath(__DIR__ . '/security_gate.php'));
require_once(realpath(__DIR__ . '/security_monitoring.php'));

/**
 * Project-scope SQL filter for a report (alias 'p' for projects).
 *
 * @param int    $user_id
 * @param string $alias
 * @return array{sql:string, params:array}
 */
function security_report_scope_filter($user_id, $alias = 'p')
{
    $user_id = (int) $user_id;
    $alias = preg_replace('/[^A-Za-z0-9_]/', '', $alias);
    if (function_exists('project_scope_sql_filter')) {
        $f = project_scope_sql_filter($user_id, $alias);
        return ['sql' => $f['sql'], 'params' => $f['params']];
    }
    return ['sql' => '', 'params' => []];
}

/**
 * Whether a project is inside the user's report scope.
 *
 * @param int $user_id
 * @param int $project_id
 * @return bool
 */
function security_report_project_authorized($user_id, $project_id)
{
    $user_id = (int) $user_id;
    $project = project_get((int) $project_id);
    if ($project === null) {
        return false;
    }
    return project_in_user_scope($user_id, $project);
}

/**
 * Validate a pagination page/page_size pair.
 *
 * @param array $input
 * @return array{page:int, page_size:int, offset:int}
 */
function security_report_parse_page(array $input)
{
    $page = max(1, (int) ($input['page'] ?? 1));
    $pageSize = (int) ($input['page_size'] ?? 50);
    if ($pageSize < 1 || $pageSize > 500) {
        $pageSize = 50;
    }
    return ['page' => $page, 'page_size' => $pageSize, 'offset' => ($page - 1) * $pageSize];
}

/**
 * Resolve a page descriptor into (page, page_size, offset), tolerating
 * hand-built arrays that omit 'offset'.
 *
 * @param array $page
 * @return array
 */
function security_report_page_values(array $page)
{
    $p = max(1, (int) ($page['page'] ?? 1));
    $ps = max(1, (int) ($page['page_size'] ?? 50));
    if ($ps > 500) {
        $ps = 500;
    }
    return ['page' => $p, 'page_size' => $ps, 'offset' => (int) ($page['offset'] ?? (($p - 1) * $ps))];
}

/**
 * Validate a sort directive against an allowlist.
 * Accepts "field" or "field:asc"/"field:desc" (client field -> canonical column).
 *
 * @param array  $input
 * @param array  $allowlist map client-field => canonical SQL expression (safe literal)
 * @param string $default
 * @return array{sort:string, direction:string}
 */
function security_report_parse_sort(array $input, array $allowlist, $default = 'value')
{
    $raw = (string) ($input['sort'] ?? $default);
    $direction = 'ASC';
    if (preg_match('/^([A-Za-z0-9_]+):(asc|desc)$/i', $raw, $m)) {
        $field = $m[1];
        $direction = strtoupper($m[2]);
    } else {
        $field = preg_replace('/[^A-Za-z0-9_]/', '', $raw);
    }
    $canonical = $allowlist[$field] ?? ($allowlist[$default] ?? 'p.value');
    $canonical = preg_replace('/[^A-Za-z0-9_.`]/', '', $canonical);
    $direction = $direction === 'DESC' ? 'DESC' : 'ASC';
    return ['sort' => $canonical, 'direction' => $direction];
}

/**
 * Decrypt a project name for report output.
 *
 * @param mixed $name
 * @return string
 */
function security_report_project_name($name)
{
    return $name ? (string) try_decrypt((string) $name) : '';
}

/**
 * Canonical risk-level bucket SQL expression over a risk_scoring alias.
 * Uses the same score-based risk_levels thresholds the Security Gate uses.
 *
 * @param string $scoreExpr e.g. "rs.calculated_risk"
 * @return string SQL scalar subquery returning the canonical level name
 */
function security_report_level_expr($scoreExpr)
{
    $scoreExpr = preg_replace('/[^A-Za-z0-9_.`]/', '', $scoreExpr);
    return "(SELECT rl.name FROM risk_levels rl WHERE rl.value <= {$scoreExpr} ORDER BY rl.value DESC LIMIT 1)";
}

/**
 * SQL condition: a risk belongs to a project via the canonical owning column
 * (`risks.project_id`) OR the explicit `project_risks` relationship (P6).
 * Structured columns only — never subject/description string matching.
 *
 * @param string $projectExpr safe literal expression (e.g. "p.value" or ":pid")
 * @param string $riskAlias   alias of the risks table
 * @return string SQL boolean expression
 */
function security_report_risk_project_condition($projectExpr, $riskAlias = 'r')
{
    $riskAlias = preg_replace('/[^A-Za-z0-9_]/', '', (string) $riskAlias) ?: 'r';
    $expr = preg_replace('/[^A-Za-z0-9_.:]/', '', (string) $projectExpr);
    return "({$riskAlias}.project_id = {$expr} OR {$riskAlias}.id IN (SELECT pr.risk_id FROM project_risks pr WHERE pr.project_id = {$expr}))";
}

/**
 * Build the scoped WHERE clause for a projects-alias report query.
 *
 * @param int    $user_id
 * @param string $alias
 * @param array  $extra list of additional SQL fragments (already parameterized by caller)
 * @return string
 */
function security_report_scope_where($user_id, $alias = 'p', array $extra = [])
{
    $scope = security_report_scope_filter($user_id, $alias);
    $where = [];
    if ($scope['sql'] !== '') {
        $where[] = $scope['sql'];
    }
    foreach ($extra as $fragment) {
        if ($fragment !== '') {
            $where[] = $fragment;
        }
    }
    return $where ? 'WHERE ' . implode(' AND ', $where) : '';
}

/**
 * ---------------------------------------------------------------------------
 * 1. Portfolio Security Posture (executive aggregate, SQL-side).
 * ---------------------------------------------------------------------------
 *
 * @param int   $user_id
 * @param array $filters center_id, team_id, lifecycle_stage, classification, gate_state, monitoring_status
 * @return array
 */
function security_report_portfolio($user_id, array $filters = [])
{
    $user_id = (int) $user_id;
    $alias = 'p';
    $where = [];
    $params = [];

    $scope = security_report_scope_filter($user_id, $alias);
    if ($scope['sql'] !== '') {
        $where[] = $scope['sql'];
    }
    foreach (['center_id' => 'p.center_id', 'team_id' => 'p.team_id', 'lifecycle_stage' => 'p.lifecycle_stage'] as $key => $col) {
        if (isset($filters[$key]) && $filters[$key] !== '') {
            $where[] = "{$col} = :f_{$key}";
            $params[":f_{$key}"] = (int) $filters[$key];
        }
    }
    if (isset($filters['classification']) && $filters['classification'] !== '') {
        $where[] = "p.security_classification = :f_classification";
        $params[':f_classification'] = (string) $filters['classification'];
    }
    $whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';
    // AND-compatible fragment for queries that already contain a literal WHERE.
    $scopeAndSql = $where ? ' AND (' . implode(' AND ', $where) . ')' : '';

    $db = db_open();
    $result = [
        'total_projects'                  => 0,
        'projects_by_lifecycle'           => [],
        'projects_by_classification'      => [],
        'projects_by_criticality'         => [],
        'projects_by_profile'             => [],
        'gate_status'                     => [],
        'projects_requiring_reassessment' => 0,
        'reviews_overdue'                 => 0,
        'projects_with_critical_findings' => 0,
        'projects_with_high_risk'         => 0,
        'projects_with_compliance_failures' => 0,
        'projects_with_expired_exceptions' => 0,
    ];

    // Total + lifecycle + classification + criticality (single pass).
    $stmt = $db->prepare(
        "SELECT COUNT(*) AS total,
                SUM(p.lifecycle_stage = 'active') AS active,
                SUM(p.lifecycle_stage = 'completed') AS completed,
                SUM(p.lifecycle_stage = 'closed') AS closed,
                SUM(p.lifecycle_stage = 'draft') AS draft,
                SUM(p.security_classification = 'critical') AS cls_critical,
                SUM(p.security_classification = 'high') AS cls_high,
                SUM(p.security_classification = 'medium') AS cls_medium,
                SUM(p.security_classification = 'low') AS cls_low,
                SUM(p.criticality = 'critical') AS crit_critical,
                SUM(p.criticality = 'high') AS crit_high,
                SUM(p.criticality = 'medium') AS crit_medium,
                SUM(p.criticality = 'low') AS crit_low
         FROM projects p {$whereSql}"
    );
    foreach ($params as $k => $v) {
        $stmt->bindValue($k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
    }
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
    $result['total_projects'] = (int) ($row['total'] ?? 0);
    $result['projects_by_lifecycle'] = [
        'draft' => (int) ($row['draft'] ?? 0),
        'active' => (int) ($row['active'] ?? 0),
        'completed' => (int) ($row['completed'] ?? 0),
        'closed' => (int) ($row['closed'] ?? 0),
    ];
    $result['projects_by_classification'] = [
        'low' => (int) ($row['cls_low'] ?? 0),
        'medium' => (int) ($row['cls_medium'] ?? 0),
        'high' => (int) ($row['cls_high'] ?? 0),
        'critical' => (int) ($row['cls_critical'] ?? 0),
    ];
    $result['projects_by_criticality'] = [
        'low' => (int) ($row['crit_low'] ?? 0),
        'medium' => (int) ($row['crit_medium'] ?? 0),
        'high' => (int) ($row['crit_high'] ?? 0),
        'critical' => (int) ($row['crit_critical'] ?? 0),
    ];

    // Profiles.
    $stmt = $db->prepare(
        "SELECT l.profile_code, COUNT(*) AS c FROM projects p
         INNER JOIN project_security_profile_links l ON l.project_id = p.value {$whereSql}
         GROUP BY l.profile_code ORDER BY c DESC"
    );
    foreach ($params as $k => $v) {
        $stmt->bindValue($k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
    }
    $stmt->execute();
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $result['projects_by_profile'][$r['profile_code']] = (int) $r['c'];
    }

    // Gate status.
    $stmt = $db->prepare(
        "SELECT g.state, COUNT(*) AS c FROM projects p
         LEFT JOIN security_gates g ON g.project_id = p.value {$whereSql}
         GROUP BY g.state"
    );
    foreach ($params as $k => $v) {
        $stmt->bindValue($k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
    }
    $stmt->execute();
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $result['gate_status'][$r['state'] ?: 'no_gate'] = (int) $r['c'];
    }

    // Monitoring / reassessment / overdue.
    $stmt = $db->prepare(
        "SELECT m.status, COUNT(*) AS c, SUM(m.next_review_due IS NOT NULL AND m.next_review_due < CURDATE()) AS overdue
         FROM projects p LEFT JOIN security_monitoring m ON m.project_id = p.value {$whereSql}
         GROUP BY m.status"
    );
    foreach ($params as $k => $v) {
        $stmt->bindValue($k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
    }
    $stmt->execute();
    $reassessmentStatuses = ['reassessment_required', 'under_review', 'review_due'];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        if (in_array($r['status'], $reassessmentStatuses, true)) {
            $result['projects_requiring_reassessment'] += (int) $r['c'];
        }
        $result['reviews_overdue'] += (int) $r['overdue'];
    }

    // Critical findings.
    $stmt = $db->prepare(
        "SELECT COUNT(DISTINCT p.value) AS c FROM projects p
         INNER JOIN project_findings f ON f.project_id = p.value
         WHERE f.severity = 'critical' AND f.status IN ('open','reopened') {$scopeAndSql}"
    );
    foreach ($params as $k => $v) {
        $stmt->bindValue($k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
    }
    $stmt->execute();
    $result['projects_with_critical_findings'] = (int) $stmt->fetchColumn();

    // High risk projects (level high/very high via canonical thresholds).
    $stmt = $db->prepare(
        "SELECT COUNT(DISTINCT p.value) AS c FROM projects p
         INNER JOIN risks r ON (" . security_report_risk_project_condition('p.value', 'r') . ")
         INNER JOIN risk_scoring rs ON rs.id = r.id
         WHERE " . security_report_level_expr('rs.calculated_risk') . " IN ('High','Very High') {$scopeAndSql}"
    );
    foreach ($params as $k => $v) {
        $stmt->bindValue($k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
    }
    $stmt->execute();
    $result['projects_with_high_risk'] = (int) $stmt->fetchColumn();

    // Compliance failures (finalized FAIL).
    $stmt = $db->prepare(
        "SELECT COUNT(DISTINCT ca.project_id) AS c FROM compliance_assignments ca
         INNER JOIN projects p ON p.value = ca.project_id
         INNER JOIN framework_control_test_audits fcta ON fcta.assignment_id = ca.id
         INNER JOIN framework_control_test_results fctr ON fctr.test_audit_id = fcta.id AND fctr.test_result = 'Fail'
         WHERE ca.status = 'finalized' {$scopeAndSql}"
    );
    foreach ($params as $k => $v) {
        $stmt->bindValue($k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
    }
    $stmt->execute();
    $result['projects_with_compliance_failures'] = (int) $stmt->fetchColumn();

    // Expired exceptions referenced by project findings.
    $stmt = $db->prepare(
        "SELECT COUNT(DISTINCT f.project_id) AS c FROM document_exceptions e
         INNER JOIN project_findings f ON f.exception_id = e.value
         INNER JOIN projects p ON p.value = f.project_id
         WHERE NOT (e.approved = 1 AND e.status = 1 AND (e.next_review_date IS NULL OR e.next_review_date = '0000-00-00' OR e.next_review_date >= CURDATE())) {$scopeAndSql}"
    );
    foreach ($params as $k => $v) {
        $stmt->bindValue($k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
    }
    $stmt->execute();
    $result['projects_with_expired_exceptions'] = (int) $stmt->fetchColumn();

    db_close($db);

    return [
        'data'     => $result,
        'summary'  => ['scope' => $scope['sql'] === '' ? 'GLOBAL' : 'SCOPED'],
        'filters'  => $filters,
        'generated_at' => date('Y-m-d H:i:s'),
    ];
}

/**
 * ---------------------------------------------------------------------------
 * 2. Project list with posture summary (paginated, SQL-side).
 * ---------------------------------------------------------------------------
 *
 * @param int   $user_id
 * @param array $filters lifecycle_stage, classification, center_id, team_id, gate_state, monitoring_status, search
 * @param array $page
 * @param array $sort
 * @return array
 */
function security_report_projects($user_id, array $filters, array $page, array $sort)
{
    $user_id = (int) $user_id;
    $page = security_report_page_values($page);
    $where = [];
    $params = [];

    $scope = security_report_scope_filter($user_id, 'p');
    if ($scope['sql'] !== '') {
        $where[] = $scope['sql'];
    }
    foreach (['lifecycle_stage' => 'p.lifecycle_stage', 'classification' => 'p.security_classification'] as $key => $col) {
        if (isset($filters[$key]) && $filters[$key] !== '') {
            $where[] = "{$col} = :f_{$key}";
            $params[":f_{$key}"] = (string) $filters[$key];
        }
    }
    foreach (['center_id' => 'p.center_id', 'team_id' => 'p.team_id'] as $key => $col) {
        if (isset($filters[$key]) && $filters[$key] !== '') {
            $where[] = "{$col} = :f_{$key}";
            $params[":f_{$key}"] = (int) $filters[$key];
        }
    }
    if (isset($filters['search']) && $filters['search'] !== '') {
        // Encrypted names cannot be LIKE-filtered; search is applied to ids only.
        $where[] = 'p.value = :f_search';
        $params[':f_search'] = (int) $filters['search'];
    }
    if (isset($filters['gate_state']) && $filters['gate_state'] !== '') {
        $where[] = "g.state = :f_gate_state";
        $params[':f_gate_state'] = (string) $filters['gate_state'];
    }
    if (isset($filters['monitoring_status']) && $filters['monitoring_status'] !== '') {
        $where[] = "m.status = :f_mon_status";
        $params[':f_mon_status'] = (string) $filters['monitoring_status'];
    }
    $whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';

    $sortExpr = (string) ($sort['sort'] ?? 'p.value');
    $direction = $sort['direction'] === 'DESC' ? 'DESC' : 'ASC';

    $db = db_open();

    $stmt = $db->prepare("SELECT COUNT(*) FROM projects p LEFT JOIN security_gates g ON g.project_id = p.value LEFT JOIN security_monitoring m ON m.project_id = p.value {$whereSql}");
    foreach ($params as $k => $v) {
        $stmt->bindValue($k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
    }
    $stmt->execute();
    $total = (int) $stmt->fetchColumn();

    $sql = "SELECT p.value, p.name, p.lifecycle_stage, p.security_classification, p.criticality, p.center_id, p.team_id, p.project_owner,
                   g.state AS gate_state, g.decision AS gate_decision, g.stale AS gate_stale,
                   m.status AS monitoring_status, m.next_review_due,
                   (SELECT COUNT(*) FROM risks r WHERE " . security_report_risk_project_condition('p.value', 'r') . ") AS risk_count,
                   (SELECT COUNT(*) FROM risks r JOIN risk_scoring rs ON rs.id = r.id WHERE " . security_report_risk_project_condition('p.value', 'r') . " AND " . security_report_level_expr('rs.calculated_risk') . " IN ('High','Very High')) AS high_risk_count,
                   (SELECT COUNT(*) FROM project_findings f WHERE f.project_id = p.value AND f.severity = 'critical' AND f.status IN ('open','reopened')) AS critical_findings,
                   (SELECT COUNT(*) FROM compliance_assignments ca WHERE ca.project_id = p.value AND ca.status = 'finalized') AS compliance_finalized,
                   (SELECT COUNT(*) FROM compliance_assignments ca INNER JOIN framework_control_test_audits fcta ON fcta.assignment_id = ca.id INNER JOIN framework_control_test_results fctr ON fctr.test_audit_id = fcta.id AND fctr.test_result = 'Fail' WHERE ca.project_id = p.value AND ca.status = 'finalized') AS compliance_failed
            FROM projects p
            LEFT JOIN security_gates g ON g.project_id = p.value
            LEFT JOIN security_monitoring m ON m.project_id = p.value
            {$whereSql}
            ORDER BY {$sortExpr} {$direction}
            LIMIT {$page['page_size']} OFFSET {$page['offset']}";
    $stmt = $db->prepare($sql);
    foreach ($params as $k => $v) {
        $stmt->bindValue($k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
    }
    $stmt->execute();
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    db_close($db);

    foreach ($rows as &$row) {
        $row['name'] = security_report_project_name($row['name']);
    }

    return [
        'data'       => $rows,
        'summary'    => ['total' => $total],
        'filters'    => $filters,
        'pagination' => [
            'page' => $page['page'], 'page_size' => $page['page_size'],
            'total' => $total, 'pages' => $page['page_size'] > 0 ? (int) ceil($total / $page['page_size']) : 0,
        ],
        'generated_at' => date('Y-m-d H:i:s'),
    ];
}

/**
 * ---------------------------------------------------------------------------
 * 3. Project Security Posture (consolidated read-only view).
 * ---------------------------------------------------------------------------
 *
 * @param int $user_id
 * @param int $project_id
 * @return array
 */
function security_report_project_posture($user_id, $project_id)
{
    $user_id = (int) $user_id;
    $project_id = (int) $project_id;
    $project = project_get($project_id);
    if ($project === null) {
        return ['error' => 'project not found'];
    }
    if (!project_in_user_scope($user_id, $project)) {
        return ['error' => 'project out of user scope'];
    }
    $db = db_open();

    // Assessment.
    $stmt = $db->prepare("SELECT status, COUNT(*) c FROM project_security_assessments WHERE project_id = :pid GROUP BY status");
    $stmt->bindParam(':pid', $project_id, PDO::PARAM_INT);
    $stmt->execute();
    $assessments = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $assessments[$r['status']] = (int) $r['c'];
    }

    // Risk summary by level + current/target aggregates.
    $stmt = $db->prepare(
        "SELECT " . security_report_level_expr('rs.calculated_risk') . " AS level, COUNT(*) AS c, AVG(rs.current_risk) AS avg_current, AVG(rs.target_risk) AS avg_target, SUM(rs.current_risk) AS sum_current, SUM(rs.target_risk) AS sum_target
         FROM risks r JOIN risk_scoring rs ON rs.id = r.id WHERE " . security_report_risk_project_condition(':pid', 'r') . " GROUP BY level"
    );
    $stmt->bindParam(':pid', $project_id, PDO::PARAM_INT);
    $stmt->execute();
    $riskByLevel = [];
    $currentTotal = 0.0;
    $targetTotal = 0.0;
    $riskCount = 0;
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $level = strtolower((string) ($r['level'] ?? 'none'));
        $riskByLevel[$level] = (int) $r['c'];
        $riskCount += (int) $r['c'];
        $currentTotal += (float) $r['sum_current'];
        $targetTotal += (float) $r['sum_target'];
    }

    // CE (canonical stored operating CE per risk).
    $stmt = $db->prepare(
        "SELECT COUNT(DISTINCT rce.risk_id) AS risks_with_ce, COUNT(*) AS ce_rows, AVG(rce.ce_operating_percent) AS avg_ce
         FROM risk_control_effectiveness rce INNER JOIN risks r ON r.id = rce.risk_id
         WHERE " . security_report_risk_project_condition(':pid', 'r') . " AND rce.status = 'current' AND rce.ce_operating_percent IS NOT NULL"
    );
    $stmt->bindParam(':pid', $project_id, PDO::PARAM_INT);
    $stmt->execute();
    $ce = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
    $stmt = $db->prepare(
        "SELECT COUNT(*) AS planned_controls FROM risk_control_effectiveness rce INNER JOIN risks r ON r.id = rce.risk_id
         WHERE " . security_report_risk_project_condition(':pid', 'r') . " AND rce.status = 'planned'"
    );
    $stmt->bindParam(':pid', $project_id, PDO::PARAM_INT);
    $stmt->execute();
    $planned = (int) $stmt->fetchColumn();

    // Compliance.
    $stmt = $db->prepare("SELECT status, COUNT(*) c FROM compliance_assignments WHERE project_id = :pid GROUP BY status");
    $stmt->bindParam(':pid', $project_id, PDO::PARAM_INT);
    $stmt->execute();
    $complianceByStatus = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $complianceByStatus[$r['status']] = (int) $r['c'];
    }
    $stmt = $db->prepare(
        "SELECT COUNT(*) c FROM compliance_assignments ca
         INNER JOIN framework_control_test_audits fcta ON fcta.assignment_id = ca.id
         INNER JOIN framework_control_test_results fctr ON fctr.test_audit_id = fcta.id AND fctr.test_result = 'Fail'
         WHERE ca.project_id = :pid AND ca.status = 'finalized'"
    );
    $stmt->bindParam(':pid', $project_id, PDO::PARAM_INT);
    $stmt->execute();
    $complianceFailed = (int) $stmt->fetchColumn();

    // Findings.
    $stmt = $db->prepare("SELECT severity, status, COUNT(*) c FROM project_findings WHERE project_id = :pid GROUP BY severity, status");
    $stmt->bindParam(':pid', $project_id, PDO::PARAM_INT);
    $stmt->execute();
    $findings = [];
    $criticalOpen = 0;
    $highOpen = 0;
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $findings[$r['severity'] . ':' . $r['status']] = (int) $r['c'];
        if ($r['status'] === 'open' || $r['status'] === 'reopened') {
            if ($r['severity'] === 'critical') {
                $criticalOpen += (int) $r['c'];
            }
            if ($r['severity'] === 'high') {
                $highOpen += (int) $r['c'];
            }
        }
    }
    $stmt = $db->prepare("SELECT COUNT(*) c FROM project_findings WHERE project_id = :pid AND due_date IS NOT NULL AND due_date < CURDATE() AND status <> 'closed'");
    $stmt->bindParam(':pid', $project_id, PDO::PARAM_INT);
    $stmt->execute();
    $findingsOverdue = (int) $stmt->fetchColumn();

    // Reconciliation.
    $stmt = $db->prepare(
        "SELECT r.state, COUNT(*) c FROM finding_risk_reconciliations r INNER JOIN project_findings f ON f.id = r.finding_id
         WHERE f.project_id = :pid GROUP BY r.state"
    );
    $stmt->bindParam(':pid', $project_id, PDO::PARAM_INT);
    $stmt->execute();
    $reconciliationByState = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $reconciliationByState[$r['state']] = (int) $r['c'];
    }

    // Exceptions (referenced + validity).
    $stmt = $db->prepare(
        "SELECT DISTINCT e.value, e.approved, e.status, e.next_review_date FROM document_exceptions e
         INNER JOIN project_findings f ON f.exception_id = e.value WHERE f.project_id = :pid ORDER BY e.value"
    );
    $stmt->bindParam(':pid', $project_id, PDO::PARAM_INT);
    $stmt->execute();
    $exceptions = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $valid = (int) $r['approved'] === 1 && (int) $r['status'] === 1
            && ((string) $r['next_review_date'] === '' || (string) $r['next_review_date'] === '0000-00-00' || strtotime((string) $r['next_review_date']) >= strtotime(date('Y-m-d')));
        $exceptions[] = ['id' => (int) $r['value'], 'approved' => (int) $r['approved'], 'active' => (int) $r['status'] === 1, 'valid' => $valid, 'next_review_date' => $r['next_review_date']];
    }

    // Gate.
    $gate = security_gate_get_by_project($project_id);
    $gateSummary = null;
    if ($gate !== null) {
        $derived = security_gate_derived_status($gate);
        $latest = security_gate_latest_evaluation((int) $gate['id']);
        $gateSummary = [
            'gate_id' => (int) $gate['id'],
            'state'   => (string) $gate['state'],
            'derived_status' => (string) ($derived['status'] ?? ''),
            'decision' => (string) ($gate['decision'] ?? ''),
            'stale'   => (bool) ($derived['stale'] ?? false),
            'latest_overall' => (string) ($latest['overall'] ?? ''),
        ];
    }

    // Monitoring + reassessment.
    $monitoring = security_monitoring_get_by_project($project_id);
    $monitoringSummary = null;
    $reassessmentByStatus = [];
    if ($monitoring !== null) {
        $monitoringSummary = [
            'monitoring_id' => (int) $monitoring['id'],
            'status' => (string) $monitoring['status'],
            'last_reviewed_at' => $monitoring['last_reviewed_at'],
            'next_review_due' => $monitoring['next_review_due'],
            'review_overdue' => $monitoring['next_review_due'] !== null && strtotime((string) $monitoring['next_review_due']) < strtotime(date('Y-m-d')),
        ];
        $stmt = $db->prepare("SELECT status, COUNT(*) c FROM security_reassessment_requests WHERE monitoring_id = :mid GROUP BY status");
        $stmt->bindParam(':mid', $monitoring['id'], PDO::PARAM_INT);
        $stmt->execute();
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $reassessmentByStatus[$r['status']] = (int) $r['c'];
        }
    }

    db_close($db);

    return [
        'project' => [
            'value' => (int) $project['value'],
            'name' => security_report_project_name($project['name']),
            'lifecycle_stage' => (string) ($project['lifecycle_stage'] ?? ''),
            'security_classification' => (string) ($project['security_classification'] ?? ''),
            'criticality' => (string) ($project['criticality'] ?? ''),
            'center_id' => (int) ($project['center_id'] ?? 0),
            'team_id' => (int) ($project['team_id'] ?? 0),
            'project_owner' => (int) ($project['project_owner'] ?? 0),
            'planned_go_live' => (string) ($project['planned_go_live'] ?? ''),
        ],
        'profiles' => function_exists('project_get_profiles') ? project_get_profiles($project_id) : [],
        'assessment' => ['by_status' => $assessments],
        'risk' => [
            'count' => $riskCount,
            'by_level' => $riskByLevel,
            'current_risk_total' => round($currentTotal, 2),
            'target_risk_total' => round($targetTotal, 2),
        ],
        'ce' => [
            'risks_with_current_ce' => (int) ($ce['risks_with_ce'] ?? 0),
            'current_ce_rows' => (int) ($ce['ce_rows'] ?? 0),
            'avg_operating_ce' => $ce['avg_ce'] !== null ? round((float) $ce['avg_ce'], 4) : null,
            'planned_controls' => $planned,
        ],
        'compliance' => ['by_status' => $complianceByStatus, 'finalized_fail' => $complianceFailed],
        'findings' => ['by_severity_status' => $findings, 'critical_open' => $criticalOpen, 'high_open' => $highOpen, 'overdue' => $findingsOverdue],
        'reconciliation' => ['by_state' => $reconciliationByState],
        'exceptions' => $exceptions,
        'gate' => $gateSummary,
        'monitoring' => $monitoringSummary,
        'reassessment' => ['by_status' => $reassessmentByStatus],
        'generated_at' => date('Y-m-d H:i:s'),
    ];
}

/**
 * ---------------------------------------------------------------------------
 * 4. Risk report (paginated, SQL-side, canonical stored scores).
 * ---------------------------------------------------------------------------
 *
 * @param int   $user_id
 * @param array $filters project_id, center_id, team_id, risk_level, status, owner
 * @param array $page
 * @param array $sort
 * @return array
 */
function security_report_risks($user_id, array $filters, array $page, array $sort)
{
    $user_id = (int) $user_id;
    $page = security_report_page_values($page);
    $where = [];
    $params = [];

    $scope = security_report_scope_filter($user_id, 'p');
    if ($scope['sql'] !== '') {
        $where[] = $scope['sql'];
    }
    $where[] = 'r.project_id > 0 OR r.id IN (SELECT pr.risk_id FROM project_risks pr)';
    if (isset($filters['project_id']) && $filters['project_id'] !== '') {
        $where[] = security_report_risk_project_condition(':f_project_id', 'r');
        $params[':f_project_id'] = (int) $filters['project_id'];
    }
    foreach (['center_id' => 'p.center_id', 'team_id' => 'r.team_id'] as $key => $col) {
        if (isset($filters[$key]) && $filters[$key] !== '') {
            $where[] = "{$col} = :f_{$key}";
            $params[":f_{$key}"] = (int) $filters[$key];
        }
    }
    if (isset($filters['status']) && $filters['status'] !== '') {
        $where[] = 'r.status = :f_status';
        $params[':f_status'] = (string) $filters['status'];
    }
    if (isset($filters['owner']) && $filters['owner'] !== '') {
        $where[] = 'r.owner = :f_owner';
        $params[':f_owner'] = (int) $filters['owner'];
    }
    if (isset($filters['risk_level']) && $filters['risk_level'] !== '') {
        // Canonical threshold filter via risk_levels.
        $where[] = "rs.calculated_risk >= (SELECT rl.value FROM risk_levels rl WHERE rl.name = :f_level ORDER BY rl.value DESC LIMIT 1)";
        $params[':f_level'] = (string) $filters['risk_level'];
    }
    $whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';

    $sortExpr = (string) ($sort['sort'] ?? 'r.id');
    $direction = $sort['direction'] === 'DESC' ? 'DESC' : 'ASC';

    $db = db_open();
    $stmt = $db->prepare("SELECT COUNT(*) FROM risks r JOIN risk_scoring rs ON rs.id = r.id JOIN projects p ON (" . security_report_risk_project_condition('p.value', 'r') . ") {$whereSql}");
    foreach ($params as $k => $v) {
        $stmt->bindValue($k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
    }
    $stmt->execute();
    $total = (int) $stmt->fetchColumn();

    $sql = "SELECT r.id, r.subject, r.status, r.owner, r.team_id, r.project_id, r.submission_date,
                   rs.calculated_risk AS inherent_risk, rs.current_risk AS current_risk, rs.target_risk AS target_risk,
                   " . security_report_level_expr('rs.calculated_risk') . " AS risk_level,
                   p.name AS project_name
            FROM risks r
            JOIN risk_scoring rs ON rs.id = r.id
            JOIN projects p ON (" . security_report_risk_project_condition('p.value', 'r') . ")
            {$whereSql}
            ORDER BY {$sortExpr} {$direction}
            LIMIT {$page['page_size']} OFFSET {$page['offset']}";
    $stmt = $db->prepare($sql);
    foreach ($params as $k => $v) {
        $stmt->bindValue($k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
    }
    $stmt->execute();
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    db_close($db);

    foreach ($rows as &$row) {
        $row['subject'] = $row['subject'] ? (string) try_decrypt((string) $row['subject']) : '';
        $row['project_name'] = security_report_project_name($row['project_name']);
    }

    return [
        'data'       => $rows,
        'summary'    => ['total' => $total],
        'filters'    => $filters,
        'pagination' => [
            'page' => $page['page'], 'page_size' => $page['page_size'],
            'total' => $total, 'pages' => $page['page_size'] > 0 ? (int) ceil($total / $page['page_size']) : 0,
        ],
        'generated_at' => date('Y-m-d H:i:s'),
    ];
}

/**
 * ---------------------------------------------------------------------------
 * 5. Control / CE report (aggregates, read-only).
 * ---------------------------------------------------------------------------
 *
 * @param int   $user_id
 * @param array $filters center_id, team_id
 * @return array
 */
function security_report_controls_ce($user_id, array $filters = [])
{
    $user_id = (int) $user_id;
    $where = [];
    $params = [];
    $scope = security_report_scope_filter($user_id, 'p');
    if ($scope['sql'] !== '') {
        $where[] = $scope['sql'];
    }
    foreach (['center_id' => 'p.center_id', 'team_id' => 'p.team_id'] as $key => $col) {
        if (isset($filters[$key]) && $filters[$key] !== '') {
            $where[] = "{$col} = :f_{$key}";
            $params[":f_{$key}"] = (int) $filters[$key];
        }
    }
    $whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';

    $db = db_open();
    $stmt = $db->prepare(
        "SELECT p.value AS project_id, p.name,
                (SELECT COUNT(*) FROM risk_control_effectiveness rce INNER JOIN risks r ON r.id = rce.risk_id WHERE " . security_report_risk_project_condition('p.value', 'r') . " AND rce.status = 'current') AS current_controls,
                (SELECT COUNT(*) FROM risk_control_effectiveness rce INNER JOIN risks r ON r.id = rce.risk_id WHERE " . security_report_risk_project_condition('p.value', 'r') . " AND rce.status = 'planned') AS planned_controls,
                (SELECT COUNT(DISTINCT rce.risk_id) FROM risk_control_effectiveness rce INNER JOIN risks r ON r.id = rce.risk_id WHERE " . security_report_risk_project_condition('p.value', 'r') . " AND rce.status = 'current' AND rce.ce_operating_percent IS NOT NULL) AS risks_with_current_ce,
                (SELECT COALESCE(AVG(rce.ce_operating_percent),0) FROM risk_control_effectiveness rce INNER JOIN risks r ON r.id = rce.risk_id WHERE " . security_report_risk_project_condition('p.value', 'r') . " AND rce.status = 'current' AND rce.ce_operating_percent IS NOT NULL) AS avg_ce
         FROM projects p {$whereSql}
         ORDER BY p.value ASC"
    );
    foreach ($params as $k => $v) {
        $stmt->bindValue($k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
    }
    $stmt->execute();
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    db_close($db);

    $lowCe = 0;
    foreach ($rows as &$row) {
        $row['name'] = security_report_project_name($row['name']);
        $row['avg_ce'] = round((float) $row['avg_ce'], 4);
        if ($row['risks_with_current_ce'] > 0 && (float) $row['avg_ce'] < 0.6) {
            $lowCe++;
        }
    }
    return [
        'data'    => $rows,
        'summary' => ['projects' => count($rows), 'projects_with_low_ce' => $lowCe],
        'filters' => $filters,
        'generated_at' => date('Y-m-d H:i:s'),
    ];
}

/**
 * ---------------------------------------------------------------------------
 * 6. Compliance report (finalized semantics, read-only).
 * ---------------------------------------------------------------------------
 *
 * @param int   $user_id
 * @param array $filters center_id, team_id, status
 * @return array
 */
function security_report_compliance($user_id, array $filters = [])
{
    $user_id = (int) $user_id;
    $where = [];
    $params = [];
    $scope = security_report_scope_filter($user_id, 'p');
    if ($scope['sql'] !== '') {
        $where[] = $scope['sql'];
    }
    foreach (['center_id' => 'p.center_id', 'team_id' => 'p.team_id'] as $key => $col) {
        if (isset($filters[$key]) && $filters[$key] !== '') {
            $where[] = "{$col} = :f_{$key}";
            $params[":f_{$key}"] = (int) $filters[$key];
        }
    }
    $whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';

    $db = db_open();
    $stmt = $db->prepare(
        "SELECT p.value AS project_id, p.name, ca.status, COUNT(*) AS c
         FROM projects p LEFT JOIN compliance_assignments ca ON ca.project_id = p.value {$whereSql}
         GROUP BY p.value, ca.status ORDER BY p.value ASC"
    );
    foreach ($params as $k => $v) {
        $stmt->bindValue($k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
    }
    $stmt->execute();
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $stmt2 = $db->prepare(
        "SELECT ca.project_id, COUNT(*) AS failed
         FROM compliance_assignments ca
         INNER JOIN framework_control_test_audits fcta ON fcta.assignment_id = ca.id
         INNER JOIN framework_control_test_results fctr ON fctr.test_audit_id = fcta.id AND fctr.test_result = 'Fail'
         WHERE ca.status = 'finalized' AND ca.project_id IN (SELECT p.value FROM projects p {$whereSql})
         GROUP BY ca.project_id"
    );
    foreach ($params as $k => $v) {
        $stmt2->bindValue($k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
    }
    $stmt2->execute();
    $failedByProject = [];
    foreach ($stmt2->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $failedByProject[(int) $r['project_id']] = (int) $r['failed'];
    }
    db_close($db);

    $byProject = [];
    foreach ($rows as $r) {
        $pid = (int) $r['project_id'];
        if (!isset($byProject[$pid])) {
            $byProject[$pid] = ['project_id' => $pid, 'name' => security_report_project_name($r['name']), 'by_status' => [], 'failed' => 0];
        }
        if ($r['status'] !== null) {
            $byProject[$pid]['by_status'][$r['status']] = (int) $r['c'];
        }
    }
    foreach ($failedByProject as $pid => $failed) {
        if (isset($byProject[$pid])) {
            $byProject[$pid]['failed'] = $failed;
        }
    }
    return [
        'data'       => array_values($byProject),
        'summary'    => ['projects' => count($byProject), 'projects_with_failed_compliance' => count($failedByProject)],
        'filters'    => $filters,
        'generated_at' => date('Y-m-d H:i:s'),
    ];
}

/**
 * ---------------------------------------------------------------------------
 * 7. Finding report (canonical project_findings, read-only).
 * ---------------------------------------------------------------------------
 *
 * @param int   $user_id
 * @param array $filters center_id, team_id, severity, status
 * @return array
 */
function security_report_findings($user_id, array $filters = [])
{
    $user_id = (int) $user_id;
    $where = [];
    $params = [];
    $scope = security_report_scope_filter($user_id, 'p');
    if ($scope['sql'] !== '') {
        $where[] = $scope['sql'];
    }
    foreach (['center_id' => 'p.center_id', 'team_id' => 'p.team_id'] as $key => $col) {
        if (isset($filters[$key]) && $filters[$key] !== '') {
            $where[] = "{$col} = :f_{$key}";
            $params[":f_{$key}"] = (int) $filters[$key];
        }
    }
    if (isset($filters['severity']) && $filters['severity'] !== '') {
        $where[] = 'f.severity = :f_severity';
        $params[':f_severity'] = (string) $filters['severity'];
    }
    if (isset($filters['status']) && $filters['status'] !== '') {
        $where[] = 'f.status = :f_status';
        $params[':f_status'] = (string) $filters['status'];
    }
    $whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';

    $db = db_open();
    $stmt = $db->prepare(
        "SELECT f.project_id, p.name, f.severity, f.status, COUNT(*) AS c,
                SUM(f.due_date IS NOT NULL AND f.due_date < CURDATE() AND f.status <> 'closed') AS overdue
         FROM project_findings f INNER JOIN projects p ON p.value = f.project_id {$whereSql}
         GROUP BY f.project_id, f.severity, f.status ORDER BY f.project_id ASC"
    );
    foreach ($params as $k => $v) {
        $stmt->bindValue($k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
    }
    $stmt->execute();
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    db_close($db);

    $byProject = [];
    $totals = ['total' => 0, 'open' => 0, 'critical' => 0, 'high' => 0, 'overdue' => 0];
    foreach ($rows as $r) {
        $pid = (int) $r['project_id'];
        if (!isset($byProject[$pid])) {
            $byProject[$pid] = ['project_id' => $pid, 'name' => security_report_project_name($r['name']), 'by_severity' => [], 'by_status' => [], 'open' => 0, 'overdue' => 0];
        }
        $byProject[$pid]['by_severity'][$r['severity']] = ($byProject[$pid]['by_severity'][$r['severity']] ?? 0) + (int) $r['c'];
        $byProject[$pid]['by_status'][$r['status']] = ($byProject[$pid]['by_status'][$r['status']] ?? 0) + (int) $r['c'];
        $byProject[$pid]['overdue'] += (int) $r['overdue'];
        if ($r['status'] === 'open' || $r['status'] === 'reopened') {
            $byProject[$pid]['open'] += (int) $r['c'];
            $totals['open'] += (int) $r['c'];
        }
        $totals['total'] += (int) $r['c'];
        if ($r['severity'] === 'critical') {
            $totals['critical'] += (int) $r['c'];
        }
        if ($r['severity'] === 'high') {
            $totals['high'] += (int) $r['c'];
        }
        $totals['overdue'] += (int) $r['overdue'];
    }
    return [
        'data'    => array_values($byProject),
        'summary' => $totals,
        'filters' => $filters,
        'generated_at' => date('Y-m-d H:i:s'),
    ];
}

/**
 * ---------------------------------------------------------------------------
 * 8. Reconciliation report (Phase 6 semantics, read-only).
 * ---------------------------------------------------------------------------
 *
 * @param int   $user_id
 * @param array $filters center_id, team_id
 * @return array
 */
function security_report_reconciliations($user_id, array $filters = [])
{
    $user_id = (int) $user_id;
    $where = [];
    $params = [];
    $scope = security_report_scope_filter($user_id, 'p');
    if ($scope['sql'] !== '') {
        $where[] = $scope['sql'];
    }
    foreach (['center_id' => 'p.center_id', 'team_id' => 'p.team_id'] as $key => $col) {
        if (isset($filters[$key]) && $filters[$key] !== '') {
            $where[] = "{$col} = :f_{$key}";
            $params[":f_{$key}"] = (int) $filters[$key];
        }
    }
    $whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';

    $terminal = $GLOBALS['SECURITY_MONITORING_RECONCILIATION_TERMINAL'] ?? ['accepted_no_change', 'applied'];

    $db = db_open();
    $stmt = $db->prepare(
        "SELECT f.project_id, p.name, r.state, COUNT(*) AS c
         FROM finding_risk_reconciliations r
         INNER JOIN project_findings f ON f.id = r.finding_id
         INNER JOIN projects p ON p.value = f.project_id {$whereSql}
         GROUP BY f.project_id, r.state ORDER BY f.project_id ASC"
    );
    foreach ($params as $k => $v) {
        $stmt->bindValue($k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
    }
    $stmt->execute();
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    db_close($db);

    $byProject = [];
    $totals = ['by_state' => [], 'incomplete' => 0, 'total' => 0];
    foreach ($rows as $r) {
        $pid = (int) $r['project_id'];
        if (!isset($byProject[$pid])) {
            $byProject[$pid] = ['project_id' => $pid, 'name' => security_report_project_name($r['name']), 'by_state' => [], 'incomplete' => 0];
        }
        $byProject[$pid]['by_state'][$r['state']] = (int) $r['c'];
        $totals['by_state'][$r['state']] = ($totals['by_state'][$r['state']] ?? 0) + (int) $r['c'];
        $totals['total'] += (int) $r['c'];
        if (!in_array($r['state'], $terminal, true)) {
            $byProject[$pid]['incomplete'] += (int) $r['c'];
            $totals['incomplete'] += (int) $r['c'];
        }
    }
    return [
        'data'    => array_values($byProject),
        'summary' => $totals,
        'filters' => $filters,
        'generated_at' => date('Y-m-d H:i:s'),
    ];
}

/**
 * ---------------------------------------------------------------------------
 * 9. Security Gate report (Phase 7 states, read-only).
 * ---------------------------------------------------------------------------
 *
 * @param int   $user_id
 * @param array $filters center_id, team_id, state
 * @return array
 */
function security_report_gates($user_id, array $filters = [])
{
    $user_id = (int) $user_id;
    $where = [];
    $params = [];
    $scope = security_report_scope_filter($user_id, 'p');
    if ($scope['sql'] !== '') {
        $where[] = $scope['sql'];
    }
    foreach (['center_id' => 'p.center_id', 'team_id' => 'p.team_id'] as $key => $col) {
        if (isset($filters[$key]) && $filters[$key] !== '') {
            $where[] = "{$col} = :f_{$key}";
            $params[":f_{$key}"] = (int) $filters[$key];
        }
    }
    if (isset($filters['state']) && $filters['state'] !== '') {
        $where[] = 'g.state = :f_state';
        $params[':f_state'] = (string) $filters['state'];
    }
    $whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';

    $db = db_open();
    $stmt = $db->prepare(
        "SELECT p.value AS project_id, p.name, g.state, g.decision, g.stale, g.evaluation_fingerprint
         FROM projects p LEFT JOIN security_gates g ON g.project_id = p.value {$whereSql}
         ORDER BY p.value ASC"
    );
    foreach ($params as $k => $v) {
        $stmt->bindValue($k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
    }
    $stmt->execute();
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    db_close($db);

    $byState = [];
    $data = [];
    $failuresByCriterion = [];
    foreach ($rows as $r) {
        $pid = (int) $r['project_id'];
        $state = $r['state'] ?: 'no_gate';
        $byState[$state] = ($byState[$state] ?? 0) + 1;
        $row = ['project_id' => $pid, 'name' => security_report_project_name($r['name']), 'state' => $r['state'] ?: null, 'decision' => $r['decision'] ?: null, 'stale' => (bool) $r['stale']];
        $data[] = $row;
        // Failures by criterion from the latest evaluation JSON (bounded; one per gate).
        if ($r['state'] !== null && (string) $r['state'] !== '') {
            $latest = security_gate_latest_evaluation((int) security_gate_get_by_project($pid)['id'] ?? 0);
            if ($latest !== null) {
                foreach (($latest['criteria'] ?? []) as $criterion) {
                    if (($criterion['status'] ?? '') === 'fail') {
                        $key = (string) ($criterion['criterion'] ?? 'unknown');
                        $failuresByCriterion[$key] = ($failuresByCriterion[$key] ?? 0) + 1;
                    }
                }
            }
        }
    }
    return [
        'data'      => $data,
        'summary'   => ['by_state' => $byState, 'failures_by_criterion' => $failuresByCriterion],
        'filters'   => $filters,
        'generated_at' => date('Y-m-d H:i:s'),
    ];
}

/**
 * ---------------------------------------------------------------------------
 * 10. Post-Production Monitoring report (Phase 8, read-only).
 * ---------------------------------------------------------------------------
 *
 * @param int   $user_id
 * @param array $filters center_id, team_id, status
 * @return array
 */
function security_report_monitoring($user_id, array $filters = [])
{
    $user_id = (int) $user_id;
    $where = [];
    $params = [];
    $scope = security_report_scope_filter($user_id, 'p');
    if ($scope['sql'] !== '') {
        $where[] = $scope['sql'];
    }
    foreach (['center_id' => 'p.center_id', 'team_id' => 'p.team_id'] as $key => $col) {
        if (isset($filters[$key]) && $filters[$key] !== '') {
            $where[] = "{$col} = :f_{$key}";
            $params[":f_{$key}"] = (int) $filters[$key];
        }
    }
    if (isset($filters['status']) && $filters['status'] !== '') {
        $where[] = 'm.status = :f_status';
        $params[':f_status'] = (string) $filters['status'];
    }
    $whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';

    $db = db_open();
    $stmt = $db->prepare(
        "SELECT p.value AS project_id, p.name, m.id AS monitoring_id, m.status, m.next_review_due, m.last_reviewed_at,
                (SELECT COUNT(*) FROM security_reassessment_requests r WHERE r.monitoring_id = m.id AND r.status IN ('required','assigned','in_progress','submitted','under_review')) AS active_reassessments,
                (SELECT COUNT(*) FROM security_reassessment_requests r WHERE r.monitoring_id = m.id AND r.status = 'completed') AS completed_reassessments,
                (SELECT COUNT(*) FROM security_reassessment_triggers t WHERE t.monitoring_id = m.id) AS trigger_count
         FROM projects p LEFT JOIN security_monitoring m ON m.project_id = p.value {$whereSql}
         ORDER BY p.value ASC"
    );
    foreach ($params as $k => $v) {
        $stmt->bindValue($k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
    }
    $stmt->execute();
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    db_close($db);

    $byStatus = [];
    $overdue = 0;
    $requiresGate = 0;
    foreach ($rows as &$r) {
        $r['name'] = security_report_project_name($r['name']);
        if ($r['status'] === null) {
            $byStatus['not_monitored'] = ($byStatus['not_monitored'] ?? 0) + 1;
            continue;
        }
        $byStatus[$r['status']] = ($byStatus[$r['status']] ?? 0) + 1;
        if ($r['next_review_due'] !== null && strtotime((string) $r['next_review_due']) < strtotime(date('Y-m-d'))) {
            $overdue++;
            $r['review_overdue'] = true;
        } else {
            $r['review_overdue'] = false;
        }
        if ($r['status'] === 'reassessment_required') {
            $requiresGate++;
        }
    }
    return [
        'data'    => $rows,
        'summary' => ['by_status' => $byStatus, 'reviews_overdue' => $overdue, 'projects_requiring_gate_reentry' => $requiresGate],
        'filters' => $filters,
        'generated_at' => date('Y-m-d H:i:s'),
    ];
}

/**
 * ---------------------------------------------------------------------------
 * 11. Exception report (canonical document_exceptions, read-only).
 * ---------------------------------------------------------------------------
 *
 * @param int   $user_id
 * @param array $filters center_id, team_id
 * @return array
 */
function security_report_exceptions($user_id, array $filters = [])
{
    $user_id = (int) $user_id;
    $where = [];
    $params = [];
    $scope = security_report_scope_filter($user_id, 'p');
    if ($scope['sql'] !== '') {
        $where[] = $scope['sql'];
    }
    foreach (['center_id' => 'p.center_id', 'team_id' => 'p.team_id'] as $key => $col) {
        if (isset($filters[$key]) && $filters[$key] !== '') {
            $where[] = "{$col} = :f_{$key}";
            $params[":f_{$key}"] = (int) $filters[$key];
        }
    }
    $whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';

    $db = db_open();
    $stmt = $db->prepare(
        "SELECT e.value, e.name, e.approved, e.status, e.next_review_date, e.approver, e.approval_date, f.project_id, p.name AS project_name
         FROM document_exceptions e
         INNER JOIN project_findings f ON f.exception_id = e.value
         INNER JOIN projects p ON p.value = f.project_id {$whereSql}
         ORDER BY e.value ASC"
    );
    foreach ($params as $k => $v) {
        $stmt->bindValue($k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
    }
    $stmt->execute();
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    db_close($db);

    $active = 0;
    $expired = 0;
    $pending = 0;
    foreach ($rows as &$r) {
        $r['name'] = $r['name'] ? (string) try_decrypt((string) $r['name']) : '';
        $r['project_name'] = security_report_project_name($r['project_name']);
        $valid = (int) $r['approved'] === 1 && (int) $r['status'] === 1
            && ((string) $r['next_review_date'] === '' || (string) $r['next_review_date'] === '0000-00-00' || strtotime((string) $r['next_review_date']) >= strtotime(date('Y-m-d')));
        $r['valid'] = $valid;
        if ($valid) {
            $active++;
        } elseif ((int) $r['approved'] === 1) {
            $expired++;
        } else {
            $pending++;
        }
    }
    return [
        'data'    => $rows,
        'summary' => ['active' => $active, 'expired' => $expired, 'pending' => $pending, 'total' => count($rows)],
        'filters' => $filters,
        'generated_at' => date('Y-m-d H:i:s'),
    ];
}

/**
 * Stream a report dataset as CSV using the SAME scoped query the UI uses.
 * Read-only; never bypasses RBAC.
 *
 * @param array  $report report array from a security_report_* function
 * @param string $filename
 * @return void exits after streaming
 */
function security_report_stream_csv(array $report, $filename)
{
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . preg_replace('/[^A-Za-z0-9._-]/', '', (string) $filename) . '"');
    $out = fopen('php://output', 'w');
    fputs($out, "\xEF\xBB\xBF"); // UTF-8 BOM
    $data = $report['data'] ?? [];
    if ($data) {
        fputcsv($out, array_keys((array) reset($data)));
        foreach ($data as $row) {
            fputcsv($out, array_map(fn ($v) => is_array($v) ? json_encode($v) : $v, (array) $row));
        }
    }
    fclose($out);
    exit;
}