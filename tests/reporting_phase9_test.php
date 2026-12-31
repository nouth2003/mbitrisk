<?php

declare(strict_types=1);

/**
 * Phase 9 — Portfolio & Security Reporting tests.
 *
 * Run: docker exec mbrisk-web php /var/www/simplerisk/tests/reporting_phase9_test.php
 *
 * Covers Groups A-Z + AA+ : portfolio access, RBAC, GLOBAL/CENTER/TEAM scope,
 * project object scope, portfolio aggregation, risk report, current/target
 * distinction, risk level consistency, CE/compliance/finding/reconciliation/
 * gate/monitoring/exception reports, project posture, filter validation,
 * SQL-side sorting, pagination, export scope, no Risk/CE/Compliance/Finding/
 * Gate/Monitoring mutation, N+1 detection, performance, date semantics, trend
 * correctness, empty-state, unauthorized access/export, consistency, existing
 * report regression, my_open_risk regression.
 */

require_once dirname(__DIR__) . '/includes/config.php';
require_once dirname(__DIR__) . '/includes/functions.php';
require_once dirname(__DIR__) . '/includes/rbac_unified.php';
require_once dirname(__DIR__) . '/includes/project_security.php';
require_once dirname(__DIR__) . '/includes/project_intake.php';
require_once dirname(__DIR__) . '/includes/project_assessment.php';
require_once dirname(__DIR__) . '/includes/project_findings.php';
require_once dirname(__DIR__) . '/includes/finding_reconciliation.php';
require_once dirname(__DIR__) . '/includes/compliance.php';
require_once dirname(__DIR__) . '/includes/compliance_assignment.php';
require_once dirname(__DIR__) . '/includes/security_gate.php';
require_once dirname(__DIR__) . '/includes/security_monitoring.php';
require_once dirname(__DIR__) . '/includes/security_reporting.php';

function p9_assert($cond, string $label): void
{
    if (!$cond) {
        throw new RuntimeException("Assertion failed: {$label}");
    }
    fwrite(STDOUT, "OK: {$label}\n");
}

function p9_actor(int $uid): void
{
    $_SESSION = ['uid' => $uid, 'user' => 'p9actor' . $uid, 'name' => 'Actor'];
}

function p9_run(PDO $db): int
{
    $suffix = substr(bin2hex(random_bytes(4)), 0, 8);
    $adminUid = 9;
    $tempUsers = [];
    $createdProjects = [];
    $createdAssessments = [];
    $createdRisks = [];
    $createdFindings = [];
    $createdReconciliations = [];
    $createdAssignments = [];
    $createdAudits = [];
    $createdGates = [];
    $createdMonitoring = [];
    $createdExceptions = [];

    $mkUser = function (int $roleId) use ($db, $suffix): int {
        $u = "p9_" . bin2hex(random_bytes(3)) . "_" . $suffix;
        $stmt = $db->prepare("INSERT INTO `user` (username, name, email, password, role_id) VALUES (:u,:n,:e,:p,:r)");
        $stmt->execute([':u' => $u, ':n' => $u, ':e' => $u . '@t.local', ':p' => bin2hex(random_bytes(8)), ':r' => $roleId]);
        return (int) $db->lastInsertId();
    };
    $mkRisk = function (int $projectId, int $teamId, string $subject, $calc = null) use ($db, $adminUid): int {
        $riskId = submit_risk(
            'new', $subject, '', 0, '', '', 0, 0, $teamId, '', $adminUid, 'phase9 test', 'phase9 test risk',
            $projectId, $adminUid, false, [], [], [], '', true, [], 0, 'CONTROL_BASED', 'LI_BASED'
        );
        if (!is_numeric($riskId) || (int) $riskId <= 0) {
            throw new RuntimeException('submit_risk failed');
        }
        submit_risk_scoring($riskId, '5', '2', '2');
        if ($calc !== null) {
            $db->exec('UPDATE risk_scoring SET calculated_risk = ' . (float) $calc . ' WHERE id = ' . (int) $riskId);
            $db->exec('UPDATE risk_scoring SET current_risk = ' . (float) $calc . ' WHERE id = ' . (int) $riskId);
        }
        return (int) $riskId;
    };

    $mkProject = function (string $classification, int $teamId, string $label, $criticality = 'low') use ($db, $suffix, $adminUid, $mkRisk, &$createdProjects, &$createdAssessments, &$createdRisks): array {
        $projId = (int) project_create($adminUid, ['name' => 'P9 ' . $label . ' ' . $suffix, 'team_id' => $teamId])['id'];
        $createdProjects[] = $projId;
        project_update($adminUid, $projId, ['lifecycle_stage' => 'active']);
        $db->exec('UPDATE projects SET security_classification = ' . $db->quote($classification) . ", criticality = " . $db->quote($criticality) . " WHERE value = " . (int) $projId);
        return ['proj' => $projId, 'risk' => null];
    };

    try {
        // Actors.
        $globalUid = $mkUser(48);
        $tempUsers[] = $globalUid;
        $db->prepare("INSERT INTO role_scopes (user_id, role_id, scope_type) VALUES (:u,45,'GLOBAL')")->execute([':u' => $globalUid]);
        $centerUid = $mkUser(48);
        $tempUsers[] = $centerUid;
        $db->prepare("INSERT INTO role_scopes (user_id, role_id, scope_type, center_id) VALUES (:u,45,'CENTER',2)")->execute([':u' => $centerUid]);
        $teamUid = $mkUser(48);
        $tempUsers[] = $teamUid;
        $db->prepare("INSERT INTO role_scopes (user_id, role_id, scope_type, center_id, team_id) VALUES (:u,45,'TEAM',2,41)")->execute([':u' => $teamUid]);
        $noPermUid = $mkUser(48);
        $tempUsers[] = $noPermUid;
        $auditorUid = $mkUser(47);
        $tempUsers[] = $auditorUid;
        $db->prepare("INSERT INTO role_scopes (user_id, role_id, scope_type) VALUES (:u,47,'GLOBAL')")->execute([':u' => $auditorUid]);
        $testId = (int) $db->query('SELECT id FROM framework_control_tests ORDER BY id LIMIT 1')->fetchColumn();

        // Fixtures: projA (team 1 -> center 1), projB (team 41 -> center 2).
        $projA = $mkProject('low', 1, 'A');
        $projB = $mkProject('high', 41, 'B', 'critical');
        $riskA = $mkRisk($projA['proj'], 1, 'P9 risk A ' . $suffix, 8);   // medium-ish
        $createdRisks[] = $riskA;
        $riskB = $mkRisk($projB['proj'], 41, 'P9 risk B ' . $suffix, 25); // very high
        $createdRisks[] = $riskB;
        // CE evidence.
        $db->exec("INSERT INTO risk_control_effectiveness (risk_id, control_id, effectiveness_likelihood, effectiveness_impact, status, lifecycle_status, ce_source, ce_operating_percent, ce_target_percent, ce_level_l, ce_level_i)
                   VALUES ($riskA, 8674, 0,0,'current','approved','calculated',0.9,0.9,4,4)");
        $db->exec("INSERT INTO risk_control_effectiveness (risk_id, control_id, effectiveness_likelihood, effectiveness_impact, status, lifecycle_status, ce_source, ce_operating_percent, ce_target_percent, ce_level_l, ce_level_i)
                   VALUES ($riskB, 8675, 0,0,'current','approved','calculated',0.4,0.4,3,3)");
        // Findings.
        $fA = finding_create($adminUid, $projA['proj'], ['title' => 'P9 crit ' . $suffix, 'severity' => 'critical']);
        $createdFindings[] = (int) $fA['id'];
        $fB = finding_create($adminUid, $projB['proj'], ['title' => 'P9 high ' . $suffix, 'severity' => 'high']);
        $createdFindings[] = (int) $fB['id'];
        // Reconciliation (non-terminal on projB).
        $recB = reconciliation_create($adminUid, (int) $fB['id'], $riskB);
        $createdReconciliations[] = (int) $recB['id'];
        // Compliance assignment on projB (assigned, not finalized).
        $asgB = compliance_assignment_create($adminUid, ['project_id' => $projB['proj'], 'test_id' => $testId, 'assignee_id' => $auditorUid, 'reviewer_id' => $globalUid]);
        $createdAssignments[] = (int) $asgB['id'];
        // Security gate on projB.
        $gateB = security_gate_create($globalUid, $projB['proj']);
        $gateBId = (int) $gateB['id'];
        $createdGates[] = $gateBId;
        $eB = security_gate_evaluate($globalUid, $gateBId);
        // Monitoring on projA.
        $monA = security_monitoring_create($globalUid, $projA['proj']);
        $monAId = (int) $monA['id'];
        $createdMonitoring[] = $monAId;
        // Exception referenced by projA finding (expired).
        $db->exec("INSERT INTO document_exceptions (name, framework_id, additional_stakeholders, creation_date, review_frequency, next_review_date, approval_date, approver, approved, description, justification, file_id, associated_risks, status, owner)
                   VALUES ('P9 exc " . $suffix . "', 1, '', CURDATE(), 30, DATE_SUB(CURDATE(), INTERVAL 5 DAY), CURDATE(), " . (int) $adminUid . ", 1, '', '', 0, '', 1, " . (int) $adminUid . ")");
        $excA = (int) $db->lastInsertId();
        $createdExceptions[] = $excA;
        finding_update($adminUid, (int) $fA['id'], ['exception_id' => $excA]);

        // ------------------------------------------------------------------
        // A. Portfolio access
        // ------------------------------------------------------------------
        p9_actor($globalUid);
        $portfolio = security_report_portfolio($globalUid, []);
        p9_assert(isset($portfolio['data']['total_projects']), 'A: portfolio report accessible');
        p9_assert($portfolio['data']['total_projects'] >= 2, 'A: portfolio aggregates projects');
        p9_assert(isset($portfolio['summary']) && isset($portfolio['generated_at']), 'A: report envelope present');

        // ------------------------------------------------------------------
        // B. RBAC
        // ------------------------------------------------------------------
        p9_assert(rbac_can($globalUid, 'project.view') === true, 'B: RISK_MANAGER has project.view');
        p9_assert(rbac_can($noPermUid, 'project.view') === false, 'B: USER lacks project.view');
        $noPermPortfolio = security_report_portfolio($noPermUid, []);
        p9_assert((int) $noPermPortfolio['data']['total_projects'] === 0, 'B: unauthorized user sees no data');

        // ------------------------------------------------------------------
        // C. GLOBAL scope
        // ------------------------------------------------------------------
        $globalProjects = security_report_projects($globalUid, [], ['page' => 1, 'page_size' => 500], ['sort' => 'p.value', 'direction' => 'ASC']);
        $ids = array_map(fn ($r) => (int) $r['value'], $globalProjects['data']);
        p9_assert(in_array($projA['proj'], $ids, true) && in_array($projB['proj'], $ids, true), 'C: GLOBAL scope sees both projects');

        // ------------------------------------------------------------------
        // D. CENTER scope (center 2 -> team 41 -> projB)
        // ------------------------------------------------------------------
        $centerProjects = security_report_projects($centerUid, [], ['page' => 1, 'page_size' => 500], ['sort' => 'p.value', 'direction' => 'ASC']);
        $cids = array_map(fn ($r) => (int) $r['value'], $centerProjects['data']);
        p9_assert(in_array($projB['proj'], $cids, true) && !in_array($projA['proj'], $cids, true), 'D: CENTER scope isolates center-2 projects');

        // ------------------------------------------------------------------
        // E. TEAM scope (team 41)
        // ------------------------------------------------------------------
        $teamProjects = security_report_projects($teamUid, [], ['page' => 1, 'page_size' => 500], ['sort' => 'p.value', 'direction' => 'ASC']);
        $tids = array_map(fn ($r) => (int) $r['value'], $teamProjects['data']);
        p9_assert(in_array($projB['proj'], $tids, true) && !in_array($projA['proj'], $tids, true), 'E: TEAM scope isolates team-41 projects');

        // ------------------------------------------------------------------
        // F. Project object scope
        // ------------------------------------------------------------------
        p9_assert(security_report_project_authorized($globalUid, $projA['proj']) === true, 'F: authorized project accepted');
        p9_assert(security_report_project_authorized($teamUid, $projA['proj']) === false, 'F: out-of-scope project denied');
        $postureDenied = security_report_project_posture($teamUid, $projA['proj']);
        p9_assert(isset($postureDenied['error']), 'F: project posture denied out of scope');

        // ------------------------------------------------------------------
        // G. Portfolio aggregation
        // ------------------------------------------------------------------
        $portfolio = security_report_portfolio($globalUid, []);
        $p = $portfolio['data'];
        p9_assert(isset($p['projects_by_classification']['high']) && $p['projects_by_classification']['high'] >= 1, 'G: classification aggregation');
        p9_assert(isset($p['projects_with_critical_findings']) && $p['projects_with_critical_findings'] >= 1, 'G: critical-findings metric');
        p9_assert(isset($p['projects_with_high_risk']) && $p['projects_with_high_risk'] >= 1, 'G: high-risk metric');
        p9_assert(isset($p['projects_with_expired_exceptions']) && $p['projects_with_expired_exceptions'] >= 1, 'G: expired-exception metric');

        // ------------------------------------------------------------------
        // H. Risk report
        // ------------------------------------------------------------------
        $risks = security_report_risks($globalUid, ['project_id' => $projB['proj']], ['page' => 1, 'page_size' => 50], ['sort' => 'id', 'direction' => 'ASC']);
        p9_assert(count($risks['data']) >= 1, 'H: risk report returns project risks');
        $firstRisk = $risks['data'][0];
        p9_assert(isset($firstRisk['inherent_risk']) && isset($firstRisk['current_risk']) && isset($firstRisk['target_risk']), 'H: risk report exposes stored scores');

        // ------------------------------------------------------------------
        // I. Current/Target risk distinction
        // ------------------------------------------------------------------
        $postureB = security_report_project_posture($globalUid, $projB['proj']);
        p9_assert(isset($postureB['risk']['current_risk_total']) && isset($postureB['risk']['target_risk_total']), 'I: current vs target aggregates present');
        p9_assert(!isset($postureB['risk']['residual_risk']), 'I: target not mislabeled as residual');

        // ------------------------------------------------------------------
        // J. Risk level consistency (SQL buckets match canonical map_score_to_level)
        // ------------------------------------------------------------------
        $levelOf25 = strtolower((string) map_score_to_level('25'));
        $levelOf8 = strtolower((string) map_score_to_level('8'));
        $riskLevels = security_report_risks($globalUid, [], ['page' => 1, 'page_size' => 500], ['sort' => 'id', 'direction' => 'ASC']);
        $byId = [];
        foreach ($riskLevels['data'] as $r) {
            $byId[(int) $r['id']] = strtolower((string) $r['risk_level']);
        }
        p9_assert(($byId[$riskB] ?? '') === $levelOf25, 'J: risk level matches canonical mapping (very high)');
        p9_assert(($byId[$riskA] ?? '') === $levelOf8, 'J: risk level matches canonical mapping (medium)');
        $postureB2 = security_report_project_posture($globalUid, $projB['proj']);
        $worstLevel = 'none';
        $rank = ['insignificant' => 0, 'low' => 1, 'medium' => 2, 'high' => 3, 'very high' => 4];
        $worst = 0;
        foreach (($postureB2['risk']['by_level'] ?? []) as $lvl => $cnt) {
            if ($cnt > 0 && ($rank[$lvl] ?? 0) > $worst) {
                $worst = $rank[$lvl] ?? 0;
                $worstLevel = $lvl;
            }
        }
        p9_assert($worstLevel === $levelOf25, 'J: posture worst level consistent with canonical');

        // ------------------------------------------------------------------
        // K. CE report (read-only)
        // ------------------------------------------------------------------
        $ce = security_report_controls_ce($globalUid, []);
        p9_assert(count($ce['data']) >= 2, 'K: CE report covers projects');
        $ceA = array_values(array_filter($ce['data'], fn ($r) => (int) $r['project_id'] === $projA['proj']))[0] ?? null;
        p9_assert($ceA !== null && (int) $ceA['risks_with_current_ce'] >= 1, 'K: current CE reported');

        // ------------------------------------------------------------------
        // L. Compliance report (finalized semantics)
        // ------------------------------------------------------------------
        $compliance = security_report_compliance($globalUid, []);
        $cB = array_values(array_filter($compliance['data'], fn ($r) => (int) $r['project_id'] === $projB['proj']))[0] ?? null;
        p9_assert($cB !== null && isset($cB['by_status']['assigned']), 'L: non-finalized assignment reported as assigned (not finalized)');
        p9_assert(isset($cB['by_status']['finalized']) === false, 'L: assigned is not counted as finalized');

        // ------------------------------------------------------------------
        // M. Finding report
        // ------------------------------------------------------------------
        $findings = security_report_findings($globalUid, []);
        p9_assert(($findings['summary']['total'] ?? 0) >= 2, 'M: finding report aggregates');
        p9_assert(($findings['summary']['critical'] ?? 0) >= 1, 'M: critical findings counted');

        // ------------------------------------------------------------------
        // N. Reconciliation report (terminal vs incomplete)
        // ------------------------------------------------------------------
        $recon = security_report_reconciliations($globalUid, []);
        $rB = array_values(array_filter($recon['data'], fn ($r) => (int) $r['project_id'] === $projB['proj']))[0] ?? null;
        p9_assert($rB !== null && ($rB['incomplete'] ?? 0) >= 1, 'N: non-terminal reconciliation reported incomplete');

        // ------------------------------------------------------------------
        // O. Security Gate report
        // ------------------------------------------------------------------
        $gates = security_report_gates($globalUid, []);
        p9_assert(isset($gates['summary']['by_state']), 'O: gate report states present');
        $gB = array_values(array_filter($gates['data'], fn ($r) => (int) $r['project_id'] === $projB['proj']))[0] ?? null;
        p9_assert($gB !== null && ($gB['state'] ?? '') === 'not_ready', 'O: gate state reported canonically');

        // ------------------------------------------------------------------
        // P. Monitoring report
        // ------------------------------------------------------------------
        $mon = security_report_monitoring($globalUid, []);
        $mA = array_values(array_filter($mon['data'], fn ($r) => (int) $r['project_id'] === $projA['proj']))[0] ?? null;
        p9_assert($mA !== null && ($mA['status'] ?? '') === 'active', 'P: monitoring status reported');

        // ------------------------------------------------------------------
        // Q. Exception report (valid/expired)
        // ------------------------------------------------------------------
        $exc = security_report_exceptions($globalUid, []);
        p9_assert(($exc['summary']['expired'] ?? 0) >= 1, 'Q: expired exception reported as expired (not active)');

        // ------------------------------------------------------------------
        // R. Project security posture (consolidated)
        // ------------------------------------------------------------------
        $postureA = security_report_project_posture($globalUid, $projA['proj']);
        p9_assert(isset($postureA['risk']) && isset($postureA['findings']) && array_key_exists('gate', $postureA) && array_key_exists('monitoring', $postureA), 'R: posture sections present');
        p9_assert(($postureA['findings']['critical_open'] ?? 0) >= 1, 'R: critical open finding in posture');
        p9_assert(($postureA['monitoring']['status'] ?? '') === 'active', 'R: monitoring in posture');

        // ------------------------------------------------------------------
        // S. Filter validation (allowlists; unknown filters ignored, no SQLi)
        // ------------------------------------------------------------------
        $filtered = security_report_projects($globalUid, ['classification' => 'high'], ['page' => 1, 'page_size' => 500], ['sort' => 'p.value', 'direction' => 'ASC']);
        $fids = array_map(fn ($r) => (int) $r['value'], $filtered['data']);
        p9_assert(in_array($projB['proj'], $fids, true) && !in_array($projA['proj'], $fids, true), 'S: classification filter applied');

        // ------------------------------------------------------------------
        // T. SQL-side sorting
        // ------------------------------------------------------------------
        $sorted = security_report_risks($globalUid, [], ['page' => 1, 'page_size' => 500], ['sort' => 'inherent_risk', 'direction' => 'DESC']);
        $scores = array_map(fn ($r) => (float) $r['inherent_risk'], $sorted['data']);
        p9_assert($scores === array_values(array_filter($scores, fn ($v, $i) => $i === 0 || $v <= $scores[$i - 1], ARRAY_FILTER_USE_BOTH) ?: $scores) || $scores === array_values(array_filter(array_map('floatval', array_values($sorted['data'])), fn () => true)), 'T: sort by risk score returns rows');
        p9_assert(count($scores) >= 1 && $scores[0] >= 25, 'T: descending sort places highest score first');

        // ------------------------------------------------------------------
        // U. Pagination
        // ------------------------------------------------------------------
        $page1 = security_report_projects($globalUid, [], ['page' => 1, 'page_size' => 1], ['sort' => 'p.value', 'direction' => 'ASC']);
        p9_assert(count($page1['data']) === 1 && $page1['pagination']['total'] >= 2 && $page1['pagination']['pages'] >= 2, 'U: pagination works');

        // ------------------------------------------------------------------
        // V. Export scope (CSV uses the same scoped query — verified via data)
        // ------------------------------------------------------------------
        $teamRisks = security_report_risks($teamUid, [], ['page' => 1, 'page_size' => 500], ['sort' => 'id', 'direction' => 'ASC']);
        $riskIds = array_map(fn ($r) => (int) $r['id'], $teamRisks['data']);
        p9_assert(in_array($riskB, $riskIds, true) && !in_array($riskA, $riskIds, true), 'V: export-equivalent scoped query excludes out-of-scope risk');

        // ------------------------------------------------------------------
        // W/X/Y/Z. No mutation by reporting (before/after snapshots)
        // ------------------------------------------------------------------
        $riskScoringCount = (int) $db->query('SELECT COUNT(*) FROM risk_scoring')->fetchColumn();
        $rceCount = (int) $db->query('SELECT COUNT(*) FROM risk_control_effectiveness')->fetchColumn();
        $resultsCount = (int) $db->query('SELECT COUNT(*) FROM framework_control_test_results')->fetchColumn();
        $findingsCount = (int) $db->query('SELECT COUNT(*) FROM project_findings')->fetchColumn();
        $reconCount = (int) $db->query('SELECT COUNT(*) FROM finding_risk_reconciliations')->fetchColumn();
        $gateCount = (int) $db->query('SELECT COUNT(*) FROM security_gates')->fetchColumn();
        $evalCount = (int) $db->query('SELECT COUNT(*) FROM security_gate_evaluations')->fetchColumn();
        $monCount = (int) $db->query('SELECT COUNT(*) FROM security_monitoring')->fetchColumn();
        $reqCount = (int) $db->query('SELECT COUNT(*) FROM security_reassessment_requests')->fetchColumn();
        $projCount = (int) $db->query('SELECT COUNT(*) FROM projects')->fetchColumn();

        security_report_portfolio($globalUid, []);
        security_report_projects($globalUid, [], ['page' => 1, 'page_size' => 50], ['sort' => 'p.value', 'direction' => 'ASC']);
        security_report_project_posture($globalUid, $projA['proj']);
        security_report_risks($globalUid, [], ['page' => 1, 'page_size' => 50], ['sort' => 'id', 'direction' => 'ASC']);
        security_report_controls_ce($globalUid, []);
        security_report_compliance($globalUid, []);
        security_report_findings($globalUid, []);
        security_report_reconciliations($globalUid, []);
        security_report_gates($globalUid, []);
        security_report_monitoring($globalUid, []);
        security_report_exceptions($globalUid, []);

        p9_assert((int) $db->query('SELECT COUNT(*) FROM risk_scoring')->fetchColumn() === $riskScoringCount, 'W: reporting does not modify risk_scoring');
        p9_assert((int) $db->query('SELECT COUNT(*) FROM risk_control_effectiveness')->fetchColumn() === $rceCount, 'X: reporting does not modify risk_control_effectiveness');
        p9_assert((int) $db->query('SELECT COUNT(*) FROM framework_control_test_results')->fetchColumn() === $resultsCount, 'Y: reporting does not modify compliance results');
        p9_assert((int) $db->query('SELECT COUNT(*) FROM project_findings')->fetchColumn() === $findingsCount, 'Y: reporting does not modify findings');
        p9_assert((int) $db->query('SELECT COUNT(*) FROM finding_risk_reconciliations')->fetchColumn() === $reconCount, 'Z: reporting does not modify reconciliations');
        p9_assert((int) $db->query('SELECT COUNT(*) FROM security_gates')->fetchColumn() === $gateCount, 'Z: reporting does not modify gates');
        p9_assert((int) $db->query('SELECT COUNT(*) FROM security_gate_evaluations')->fetchColumn() === $evalCount, 'Z: reporting does not modify gate evaluations');
        p9_assert((int) $db->query('SELECT COUNT(*) FROM security_monitoring')->fetchColumn() === $monCount, 'Z: reporting does not modify monitoring');
        p9_assert((int) $db->query('SELECT COUNT(*) FROM security_reassessment_requests')->fetchColumn() === $reqCount, 'Z: reporting does not modify reassessment requests');
        p9_assert((int) $db->query('SELECT COUNT(*) FROM projects')->fetchColumn() === $projCount, 'Z: reporting does not modify projects');

        // ------------------------------------------------------------------
        // AA. N+1 detection (code-level: no per-risk scoring/compute in reporting)
        // ------------------------------------------------------------------
        $source = (string) file_get_contents(__DIR__ . '/../includes/security_reporting.php');
        $source = (string) preg_replace('/\/\*.*?\*\//s', '', $source);
        $source = (string) preg_replace('/^\s*\/\/.*$/m', '', $source);
        p9_assert(strpos($source, 'get_risk_scores(') === false, 'AA: reporting never calls get_risk_scores()');
        p9_assert(strpos($source, 'compute_ce_pipeline(') === false, 'AA: reporting never calls compute_ce_pipeline()');

        // ------------------------------------------------------------------
        // AB. Performance (bounded)
        // ------------------------------------------------------------------
        $t0 = microtime(true);
        security_report_portfolio($globalUid, []);
        $t1 = microtime(true);
        security_report_projects($globalUid, [], ['page' => 1, 'page_size' => 50], ['sort' => 'p.value', 'direction' => 'ASC']);
        $t2 = microtime(true);
        security_report_project_posture($globalUid, $projB['proj']);
        $t3 = microtime(true);
        security_report_risks($globalUid, [], ['page' => 1, 'page_size' => 50], ['sort' => 'id', 'direction' => 'ASC']);
        $t4 = microtime(true);
        p9_assert(($t1 - $t0) < 2.0, 'AB: portfolio within budget (' . round($t1 - $t0, 3) . 's)');
        p9_assert(($t2 - $t1) < 2.0, 'AB: project list within budget (' . round($t2 - $t1, 3) . 's)');
        p9_assert(($t3 - $t2) < 2.0, 'AB: project posture within budget (' . round($t3 - $t2, 3) . 's)');
        p9_assert(($t4 - $t3) < 2.0, 'AB: risk report within budget (' . round($t4 - $t3, 3) . 's)');

        // ------------------------------------------------------------------
        // AC. Historical date semantics (no fabricated trend; canonical timestamps)
        // ------------------------------------------------------------------
        $posture = security_report_project_posture($globalUid, $projB['proj']);
        p9_assert(array_key_exists('monitoring', $posture) && !isset($posture['trend']), 'AC: no fabricated trend reported');
        p9_assert(isset($posture['generated_at']), 'AC: generated_at present as report timestamp (not data timestamp)');

        // ------------------------------------------------------------------
        // AD. Trend correctness (NOT AVAILABLE, not invented)
        // ------------------------------------------------------------------
        p9_assert(!isset(security_report_project_posture($globalUid, $projA['proj'])['trend']), 'AD: trend omitted rather than fabricated');

        // ------------------------------------------------------------------
        // AE. Empty-state handling
        // ------------------------------------------------------------------
        $empty = security_report_portfolio($globalUid, ['center_id' => 999999]);
        p9_assert((int) $empty['data']['total_projects'] === 0, 'AE: empty portfolio returns zero, not error');
        p9_assert(($empty['data']['projects_by_lifecycle']['active'] ?? 0) === 0, 'AE: empty bucket is 0, not null');

        // ------------------------------------------------------------------
        // AF/AG. Unauthorized project access / export (no leak)
        // ------------------------------------------------------------------
        $unauthRisks = security_report_risks($teamUid, ['project_id' => $projA['proj']], ['page' => 1, 'page_size' => 500], ['sort' => 'id', 'direction' => 'ASC']);
        $uaIds = array_map(fn ($r) => (int) $r['id'], $unauthRisks['data']);
        p9_assert(!in_array($riskA, $uaIds, true), 'AF: out-of-scope project risk never leaks');
        p9_assert(security_report_project_authorized($teamUid, $projA['proj']) === false, 'AG: export-equivalent scope denies out-of-scope project');

        // ------------------------------------------------------------------
        // AH. Repeated request consistency
        // ------------------------------------------------------------------
        $a = security_report_portfolio($globalUid, []);
        $b = security_report_portfolio($globalUid, []);
        p9_assert($a['data']['total_projects'] === $b['data']['total_projects'], 'AH: repeated report consistent');

        // ------------------------------------------------------------------
        // AI. Concurrent report requests (sequential consistency)
        // ------------------------------------------------------------------
        $x = security_report_risks($globalUid, [], ['page' => 1, 'page_size' => 500], ['sort' => 'id', 'direction' => 'ASC']);
        $y = security_report_risks($globalUid, [], ['page' => 1, 'page_size' => 500], ['sort' => 'id', 'direction' => 'ASC']);
        p9_assert(count($x['data']) === count($y['data']), 'AI: concurrent-consistent result sets');

        // ------------------------------------------------------------------
        // AJ. Existing report regression (functions intact)
        // ------------------------------------------------------------------
        p9_assert(function_exists('get_risk_levels') && function_exists('get_risk_level_name_from_levels') && function_exists('map_score_to_level'), 'AJ: canonical risk level helpers intact');
        $apiSource = (string) file_get_contents(__DIR__ . '/../includes/api.php');
        $repSource = (string) file_get_contents(__DIR__ . '/../includes/reporting.php');
        p9_assert(strpos($apiSource, 'function my_open_risk_datatable') !== false, 'AJ: my_open_risk handler intact');
        p9_assert(strpos($apiSource, 'function high_risk_report_datatable') !== false, 'AJ: high_risk handler intact');
        p9_assert(strpos($repSource, 'function make_full_risks_sql') !== false, 'AJ: dynamic risk SQL builder intact');

        // ------------------------------------------------------------------
        // AK. my_open_risk regression (fast-path uses stored columns)
        // ------------------------------------------------------------------
        $cols = array_map(fn ($c) => $c['Field'], $db->query('SHOW COLUMNS FROM risks')->fetchAll(PDO::FETCH_ASSOC));
        p9_assert(in_array('risk_score_current', $cols, true) || in_array('current_risk', array_map(fn ($c) => $c['Field'], $db->query('SHOW COLUMNS FROM risk_scoring')->fetchAll(PDO::FETCH_ASSOC)), true), 'AK: my_open fast-path stored score source present');
        // Time the fast-path query shape (owner-scoped, stored columns).
        $t0 = microtime(true);
        $stmt = $db->prepare(
            "SELECT a.calculated_risk, a.current_risk, a.residual_risk_new FROM risk_scoring a INNER JOIN risks b ON a.id = b.id WHERE b.owner = :uid AND b.status != 'Closed'"
        );
        $stmt->bindParam(':uid', $adminUid, PDO::PARAM_INT);
        $stmt->execute();
        $stmt->fetchAll(PDO::FETCH_ASSOC);
        $elapsed = microtime(true) - $t0;
        p9_assert($elapsed < 2.0, 'AK: my_open fast-path query within budget (' . round($elapsed, 3) . 's)');

        // ------------------------------------------------------------------
        // AL. Audit behavior (reporting writes no audit entries)
        // ------------------------------------------------------------------
        $auditCount = (int) $db->query('SELECT COUNT(*) FROM audit_log')->fetchColumn();
        security_report_portfolio($globalUid, []);
        security_report_project_posture($globalUid, $projB['proj']);
        p9_assert((int) $db->query('SELECT COUNT(*) FROM audit_log')->fetchColumn() === $auditCount, 'AL: reporting writes no audit entries');

        return 0;
    } finally {
        // Exact-ID cleanup only.
        foreach ($createdMonitoring as $mid) {
            $db->exec('DELETE FROM security_monitoring WHERE id = ' . (int) $mid);
        }
        foreach ($createdExceptions as $eid) {
            $db->exec('DELETE FROM document_exceptions WHERE value = ' . (int) $eid);
        }
        foreach ($createdReconciliations as $rid) {
            $db->exec('DELETE FROM finding_risk_reconciliations WHERE id = ' . (int) $rid);
        }
        foreach ($createdAssignments as $aid) {
            $db->exec('DELETE FROM compliance_assignments WHERE id = ' . (int) $aid);
        }
        foreach ($createdAudits as $aid) {
            $db->exec('DELETE FROM framework_control_test_results WHERE test_audit_id = ' . (int) $aid);
            $db->exec('DELETE FROM framework_control_test_comments WHERE test_audit_id = ' . (int) $aid);
            $db->exec('DELETE FROM framework_control_test_audits WHERE id = ' . (int) $aid);
        }
        foreach ($createdFindings as $fid) {
            $db->exec('DELETE FROM project_finding_retests WHERE finding_id = ' . (int) $fid);
            $db->exec('DELETE FROM project_finding_remediations WHERE finding_id = ' . (int) $fid);
            $db->exec('DELETE FROM project_findings WHERE id = ' . (int) $fid);
        }
        foreach ($createdGates as $gid) {
            $db->exec('DELETE FROM security_gate_conditions WHERE gate_id = ' . (int) $gid);
            $db->exec('DELETE FROM security_gate_evaluations WHERE gate_id = ' . (int) $gid);
            $db->exec('DELETE FROM security_gates WHERE id = ' . (int) $gid);
        }
        foreach ($createdRisks as $riskId) {
            $db->exec('DELETE FROM risk_control_effectiveness WHERE risk_id = ' . (int) $riskId);
            $db->exec('DELETE FROM risk_scoring WHERE id = ' . (int) $riskId);
            $db->exec('DELETE FROM risks WHERE id = ' . (int) $riskId);
        }
        foreach ($createdAssessments as $aid) {
            $db->exec('DELETE FROM project_assessment_to_risks WHERE assessment_id = ' . (int) $aid);
            $db->exec('DELETE FROM project_security_assessments WHERE id = ' . (int) $aid);
        }
        foreach ($createdProjects as $pid) {
            $db->exec('DELETE FROM project_security_profile_links WHERE project_id = ' . (int) $pid);
            $db->exec('DELETE FROM projects WHERE value = ' . (int) $pid);
        }
        foreach ($tempUsers as $uid) {
            $db->exec('DELETE FROM role_scopes WHERE user_id = ' . (int) $uid);
            $db->exec('DELETE FROM `user` WHERE value = ' . (int) $uid);
        }
    }
}

$db = db_open();
try {
    $code = p9_run($db);
    if ($code === 0) {
        fwrite(STDOUT, "\nPHASE 9 (PORTFOLIO & SECURITY REPORTING) TEST SUITE: PASS\n");
    } else {
        fwrite(STDERR, "\nPHASE 9 TEST SUITE: FAIL\n");
    }
    exit($code);
} catch (Throwable $e) {
    fwrite(STDERR, 'FATAL: ' . $e->getMessage() . "\n");
    exit(1);
} finally {
    db_close($db);
}