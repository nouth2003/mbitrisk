<?php

declare(strict_types=1);

/**
 * P6 — Project ↔ Risk integration tests (Complete CE/Risk integration).
 *
 * Run: docker exec mbrisk-web php /var/www/simplerisk/tests/project_risk_integration_test.php
 *
 * Covers P6-01..P6-11: create/link/unlink, duplicate prevention, control
 * integration, CE consistency, risk-score consistency, treatment, RBAC/scope,
 * audit, data integrity, no-N+1, and boundaries (no Risk/CE mutation).
 */

require_once dirname(__DIR__) . '/includes/config.php';
require_once dirname(__DIR__) . '/includes/functions.php';
require_once dirname(__DIR__) . '/includes/rbac_unified.php';
require_once dirname(__DIR__) . '/includes/project_security.php';
require_once dirname(__DIR__) . '/includes/project_risk.php';

function pr_assert($cond, string $label): void
{
    if (!$cond) {
        throw new RuntimeException("Assertion failed: {$label}");
    }
    fwrite(STDOUT, "OK: {$label}\n");
}

function pr_actor(int $uid): void
{
    $_SESSION = ['uid' => $uid, 'user' => 'pr' . $uid, 'name' => 'Actor'];
}

function pr_run(PDO $db): int
{
    $suffix = substr(bin2hex(random_bytes(4)), 0, 8);
    $adminUid = 9;
    $tempUsers = [];
    $createdProjects = [];
    $createdRisks = [];

    $mkUser = function (int $roleId) use ($db, $suffix): int {
        $u = "pr_" . bin2hex(random_bytes(3)) . "_" . $suffix;
        $stmt = $db->prepare("INSERT INTO `user` (username, name, email, password, role_id) VALUES (:u,:n,:e,:pw,:r)");
        $stmt->execute([':u' => $u, ':n' => $u, ':e' => $u . '@t.local', ':pw' => bin2hex(random_bytes(8)), ':r' => $roleId]);
        return (int) $db->lastInsertId();
    };
    $mkRisk = function (int $ownerId, int $teamId, string $subject, int $projectId = 0) use ($db): int {
        $rid = submit_risk('new', $subject, '', 0, '', '', 0, 0, $teamId, '', $ownerId, 'p6', 'p6 risk', $projectId, $ownerId, false, [], [], [], '', true, [], 0, 'CONTROL_BASED', 'LI_BASED');
        if (!is_numeric($rid) || (int) $rid <= 0) {
            throw new RuntimeException('submit_risk failed');
        }
        submit_risk_scoring((int) $rid, '5', '2', '2');
        return (int) $rid;
    };

    try {
        $globalUid = $mkUser(48);
        $tempUsers[] = $globalUid;
        $db->prepare("INSERT INTO role_scopes (user_id, role_id, scope_type) VALUES (:u,45,'GLOBAL')")->execute([':u' => $globalUid]);
        $teamUid = $mkUser(48);
        $tempUsers[] = $teamUid;
        $db->prepare("INSERT INTO role_scopes (user_id, role_id, scope_type, center_id, team_id) VALUES (:u,45,'TEAM',2,41)")->execute([':u' => $teamUid]);
        $noPermUid = $mkUser(48);
        $tempUsers[] = $noPermUid;

        // Fixtures: projA (team 1), projB (team 41).
        $projA = (int) project_create($globalUid, ['name' => 'P6 A ' . $suffix, 'team_id' => 1])['id'];
        $createdProjects[] = $projA;
        $projB = (int) project_create($globalUid, ['name' => 'P6 B ' . $suffix, 'team_id' => 41])['id'];
        $createdProjects[] = $projB;

        // Existing (unassigned) risk with simulated canonical CE/control/treatment.
        $existingRisk = $mkRisk($globalUid, 1, 'P6 existing ' . $suffix, 0);
        $createdRisks[] = $existingRisk;
        $db->exec("UPDATE risk_scoring SET current_risk = 10, target_risk = 6, calculated_risk = 8, product_l = 0.4, product_i = 0.6, ce_l_target = 0.7, ce_i_target = 0.8 WHERE id = " . $existingRisk);
        $db->exec("UPDATE risks SET ce_total_l = 60, ce_total_i = 40 WHERE id = " . $existingRisk);
        $db->exec("INSERT INTO risk_control_effectiveness (risk_id, control_id, effectiveness_likelihood, effectiveness_impact, status, lifecycle_status, ce_source, ce_operating_percent, ce_target_percent) VALUES (" . $existingRisk . ", 8674, 0,0,'current','approved','calculated',0.5,0.5)");
        $db->exec("INSERT INTO risk_control_effectiveness (risk_id, control_id, effectiveness_likelihood, effectiveness_impact, status, lifecycle_status, ce_source, ce_operating_percent, ce_target_percent) VALUES (" . $existingRisk . ", 8675, 0,0,'planned','approved','calculated',0.0,0.7)");
        $db->exec("INSERT INTO mitigations (risk_id, submission_date, planning_strategy, treatment_strategy, treatment_status, treatment_owner, treatment_due_date, mitigation_owner, mitigation_effort, current_solution, security_requirements, security_recommendations, planning_date) VALUES (" . $existingRisk . ", NOW(), 1, 'mitigate', 'in_progress', " . (int) $globalUid . ", '2027-01-01', " . (int) $globalUid . ", 3, '', '', '', CURDATE())");

        // ------------------------------------------------------------------
        // P6-01 Create Project Risk
        // ------------------------------------------------------------------
        pr_actor($globalUid);
        $c = project_risk_create($globalUid, $projA, ['subject' => 'P6 created ' . $suffix, 'owner' => $globalUid]);
        pr_assert(($c['error'] ?? null) === null && ($c['risk_id'] ?? 0) > 0, 'P6-01: project risk created');
        $createdRisk = (int) $c['risk_id'];
        $createdRisks[] = $createdRisk;
        pr_assert((int) $db->query('SELECT COUNT(*) FROM project_risks WHERE project_id = ' . (int) $projA . ' AND risk_id = ' . $createdRisk)->fetchColumn() === 1, 'P6-01: project_risks relationship created');
        pr_assert((int) $db->query('SELECT COUNT(*) FROM risks WHERE id = ' . $createdRisk)->fetchColumn() === 1, 'P6-01: risk exists in Risk Management');
        $list = project_risk_list($globalUid, $projA, []);
        pr_assert(in_array($createdRisk, array_column($list['risks'], 'risk_id'), true), 'P6-01: created risk visible in Project Detail');

        // ------------------------------------------------------------------
        // P6-02 Link Existing Risk (does not modify the risk)
        // ------------------------------------------------------------------
        $before = $db->query('SELECT current_risk, target_risk, calculated_risk FROM risk_scoring WHERE id = ' . $existingRisk)->fetch(PDO::FETCH_ASSOC);
        $l = project_risk_link($globalUid, $projA, $existingRisk, 'linked');
        pr_assert(($l['error'] ?? null) === null && ($l['id'] ?? 0) > 0, 'P6-02: existing risk linked');
        $after = $db->query('SELECT current_risk, target_risk, calculated_risk FROM risk_scoring WHERE id = ' . $existingRisk)->fetch(PDO::FETCH_ASSOC);
        pr_assert($before === $after, 'P6-02: linking does not alter risk scoring');
        $list = project_risk_list($globalUid, $projA, []);
        pr_assert(in_array($existingRisk, array_column($list['risks'], 'risk_id'), true), 'P6-02: linked risk visible');

        // ------------------------------------------------------------------
        // P6-03 Duplicate
        // ------------------------------------------------------------------
        $dup = project_risk_link($globalUid, $projA, $existingRisk, 'linked');
        pr_assert(($dup['duplicate'] ?? false) === true && ($dup['error'] ?? null) !== null, 'P6-03: duplicate link rejected');
        pr_assert((int) $db->query('SELECT COUNT(*) FROM project_risks WHERE project_id = ' . (int) $projA . ' AND risk_id = ' . $existingRisk)->fetchColumn() === 1, 'P6-03: no duplicate relationship');

        // ------------------------------------------------------------------
        // P6-05 Control Integration
        // ------------------------------------------------------------------
        $list = project_risk_list($globalUid, $projA, []);
        $row = null;
        foreach ($list['risks'] as $rr) {
            if ((int) $rr['risk_id'] === $existingRisk) {
                $row = $rr;
            }
        }
        pr_assert($row !== null && count($row['controls']) === 2, 'P6-05: project shows the same controls as the risk');
        pr_assert((int) $row['current_controls'] === 1 && (int) $row['planned_controls'] === 1, 'P6-05: current/planned control counts');

        // ------------------------------------------------------------------
        // P6-06 CE Integration (project == canonical stored)
        // ------------------------------------------------------------------
        $stored = $db->query('SELECT product_l, product_i, ce_l_target, ce_i_target FROM risk_scoring WHERE id = ' . $existingRisk)->fetch(PDO::FETCH_ASSOC);
        pr_assert((float) $row['current_ce_l'] === round((1 - (float) $stored['product_l']) * 100, 1), 'P6-06: current CE consistent with canonical stored product');
        pr_assert((float) $row['target_ce_l'] === round((float) $stored['ce_l_target'] * 100, 1), 'P6-06: target CE consistent with canonical stored target');

        // ------------------------------------------------------------------
        // P6-07 Risk Score consistency
        // ------------------------------------------------------------------
        $sc = $db->query('SELECT current_risk, target_risk FROM risk_scoring WHERE id = ' . $existingRisk)->fetch(PDO::FETCH_ASSOC);
        pr_assert((float) $row['current_risk'] === (float) $sc['current_risk'], 'P6-07: project current risk == canonical current risk');
        pr_assert((float) $row['target_risk'] === (float) $sc['target_risk'], 'P6-07: project target risk == canonical target risk');

        // ------------------------------------------------------------------
        // P6-08 Treatment
        // ------------------------------------------------------------------
        pr_assert($row['treatment_strategy'] === 'mitigate' && $row['treatment_status'] === 'in_progress', 'P6-08: treatment reflected from canonical mitigations');
        $db->exec('UPDATE mitigations SET treatment_status = "completed" WHERE risk_id = ' . $existingRisk);
        $list = project_risk_list($globalUid, $projA, []);
        $row2 = null;
        foreach ($list['risks'] as $rr) {
            if ((int) $rr['risk_id'] === $existingRisk) {
                $row2 = $rr;
            }
        }
        pr_assert($row2['treatment_status'] === 'completed', 'P6-08: updated treatment reflected');

        // ------------------------------------------------------------------
        // P6-04 Unlink (risk persists)
        // ------------------------------------------------------------------
        $u = project_risk_unlink($globalUid, $projA, $existingRisk);
        pr_assert(($u['success'] ?? false) === true, 'P6-04: unlink ok');
        pr_assert((int) $db->query('SELECT COUNT(*) FROM project_risks WHERE project_id = ' . (int) $projA . ' AND risk_id = ' . $existingRisk)->fetchColumn() === 0, 'P6-04: relationship removed');
        pr_assert((int) $db->query('SELECT COUNT(*) FROM risks WHERE id = ' . $existingRisk)->fetchColumn() === 1, 'P6-04: risk still exists after unlink');

        // ------------------------------------------------------------------
        // P6-09 RBAC / scope
        // ------------------------------------------------------------------
        pr_assert(rbac_can($globalUid, 'project.update') === true && rbac_can($noPermUid, 'project.update') === false, 'P6-09: project.update allowed/denied');
        $deniedLink = project_risk_link($noPermUid, $projA, $existingRisk, 'linked');
        pr_assert(($deniedLink['error'] ?? null) !== null, 'P6-09: unauthorized user cannot link');
        $crossScope = project_risk_link($teamUid, $projA, $existingRisk, 'linked');
        pr_assert(($crossScope['error'] ?? null) !== null, 'P6-09: cross-scope link rejected');
        $bogus = project_risk_link($globalUid, $projA, 999999999, 'linked');
        pr_assert(($bogus['error'] ?? null) !== null, 'P6-09: invalid/out-of-scope risk rejected');
        $badType = project_risk_link($globalUid, $projA, $existingRisk, 'bogus_type');
        pr_assert(($badType['error'] ?? null) !== null, 'P6-09: invalid relationship_type rejected');

        // ------------------------------------------------------------------
        // P6-10 Audit
        // ------------------------------------------------------------------
        $auditObjectId = project_audit_log_object_id($projA);
        $audit = get_audit_trail($auditObjectId, 36500, 'project');
        $msgs = array_reduce($audit, fn ($c, $l) => $c . (string) $l['message'] . "\n", '');
        pr_assert(strpos($msgs, 'Project risk') !== false, 'P6-10: project-risk audit entries present');

        // ------------------------------------------------------------------
        // Data integrity: no orphan relationships
        // ------------------------------------------------------------------
        $orphans = (int) $db->query('SELECT COUNT(*) FROM project_risks pr LEFT JOIN projects p ON p.value = pr.project_id LEFT JOIN risks r ON r.id = pr.risk_id WHERE p.value IS NULL OR r.id IS NULL')->fetchColumn();
        pr_assert($orphans === 0, 'integrity: no orphan project_risks (project/risk exist)');

        // ------------------------------------------------------------------
        // No N+1 (code-level) + performance
        // ------------------------------------------------------------------
        $source = (string) file_get_contents(__DIR__ . '/../includes/project_risk.php');
        $source = (string) preg_replace('/\/\*.*?\*\//s', '', $source);
        pr_assert(strpos($source, 'get_risk_scores(') === false, 'no-N+1: project_risk never calls get_risk_scores()');
        pr_assert(strpos($source, 'compute_ce_pipeline(') === false, 'no-N+1: project_risk never calls compute_ce_pipeline()');
        $t0 = microtime(true);
        project_risk_list($globalUid, $projA, []);
        $elapsed = microtime(true) - $t0;
        pr_assert($elapsed < 2.0, 'performance: project_risk_list within budget (' . round($elapsed, 3) . 's)');

        // ------------------------------------------------------------------
        // P6-11 Regression (canonical services intact)
        // ------------------------------------------------------------------
        pr_assert(function_exists('submit_risk') && function_exists('submit_risk_scoring') && function_exists('map_score_to_level'), 'P6-11: canonical Risk engine intact');
        $ceSource = (string) file_get_contents(__DIR__ . '/../includes/ce_pipeline.php');
        pr_assert(strpos($ceSource, 'function compute_ce_pipeline') !== false, 'P6-11: canonical CE engine present');
        pr_assert(function_exists('project_risk_create') && function_exists('project_risk_list') && function_exists('project_risk_link') && function_exists('project_risk_unlink'), 'P6-11: project-risk services intact');

        return 0;
    } finally {
        // Exact-ID cleanup only.
        foreach ($createdProjects as $pid) {
            $db->exec('DELETE FROM project_risks WHERE project_id = ' . (int) $pid);
            $db->exec('DELETE FROM project_security_profile_links WHERE project_id = ' . (int) $pid);
            $db->exec('DELETE FROM projects WHERE value = ' . (int) $pid);
        }
        foreach ($createdRisks as $rid) {
            $db->exec('DELETE FROM mitigations WHERE risk_id = ' . (int) $rid);
            $db->exec('DELETE FROM risk_control_effectiveness WHERE risk_id = ' . (int) $rid);
            $db->exec('DELETE FROM risk_scoring WHERE id = ' . (int) $rid);
            $db->exec('DELETE FROM risks WHERE id = ' . (int) $rid);
        }
        foreach ($tempUsers as $uid) {
            $db->exec('DELETE FROM role_scopes WHERE user_id = ' . (int) $uid);
            $db->exec('DELETE FROM `user` WHERE value = ' . (int) $uid);
        }
    }
}

$db = db_open();
try {
    $code = pr_run($db);
    if ($code === 0) {
        fwrite(STDOUT, "\nP6 PROJECT↔RISK INTEGRATION TEST SUITE: PASS\n");
    } else {
        fwrite(STDERR, "\nP6 PROJECT↔RISK INTEGRATION TEST SUITE: FAIL\n");
    }
    exit($code);
} catch (Throwable $e) {
    fwrite(STDERR, 'FATAL: ' . $e->getMessage() . "\n");
    exit(1);
} finally {
    db_close($db);
}