<?php

declare(strict_types=1);

/**
 * Project Management UI integration tests (detail + posture).
 *
 * Run: docker exec mbrisk-web php /var/www/simplerisk/tests/project_management_ui_integration_test.php
 *
 * Covers: detail data binding, security summary, posture page/API, project ID
 * propagation, RBAC/scope (GLOBAL/CENTER/TEAM + cross-scope denial), navigation
 * links, boundaries (no Risk/CE/Compliance/Finding/Gate/Monitoring mutation).
 */

require_once dirname(__DIR__) . '/includes/config.php';
require_once dirname(__DIR__) . '/includes/functions.php';
require_once dirname(__DIR__) . '/includes/rbac_unified.php';
require_once dirname(__DIR__) . '/includes/project_security.php';
require_once dirname(__DIR__) . '/includes/project_intake.php';
require_once dirname(__DIR__) . '/includes/security_gate.php';
require_once dirname(__DIR__) . '/includes/security_reporting.php';

function pdui_assert($cond, string $label): void
{
    if (!$cond) {
        throw new RuntimeException("Assertion failed: {$label}");
    }
    fwrite(STDOUT, "OK: {$label}\n");
}

function pdui_actor(int $uid): void
{
    $_SESSION = ['uid' => $uid, 'user' => 'pdui' . $uid, 'name' => 'Actor'];
}

function pdui_run(PDO $db): int
{
    $suffix = substr(bin2hex(random_bytes(4)), 0, 8);
    $adminUid = 9;
    $tempUsers = [];
    $createdProjects = [];

    $mkUser = function (int $roleId) use ($db, $suffix): int {
        $u = "pdui_" . bin2hex(random_bytes(3)) . "_" . $suffix;
        $stmt = $db->prepare("INSERT INTO `user` (username, name, email, password, role_id) VALUES (:u,:n,:e,:pw,:r)");
        $stmt->execute([':u' => $u, ':n' => $u, ':e' => $u . '@t.local', ':pw' => bin2hex(random_bytes(8)), ':r' => $roleId]);
        return (int) $db->lastInsertId();
    };

    try {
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

        // Fixtures: projA (team 1 -> center 1), projB (team 41 -> center 2).
        $a = project_create($globalUid, ['name' => 'PUI A ' . $suffix, 'team_id' => 1, 'project_type' => 'enhancement', 'planned_go_live' => '2027-06-30', 'criticality' => 'high', 'project_owner' => $globalUid]);
        $projA = (int) $a['id'];
        $createdProjects[] = $projA;
        $b = project_create($globalUid, ['name' => 'PUI B ' . $suffix, 'team_id' => 41, 'criticality' => 'critical']);
        $projB = (int) $b['id'];
        $createdProjects[] = $projB;

        // ------------------------------------------------------------------
        // Detail data binding (canonical project + posture projection)
        // ------------------------------------------------------------------
        pdui_actor($globalUid);
        $project = project_get($projA);
        pdui_assert($project !== null && (string) ($project['name'] ?? '') === 'PUI A ' . $suffix, 'detail: project loads with name');
        pdui_assert((string) ($project['security_classification'] ?? '') !== '', 'detail: canonical classification present');
        pdui_assert((string) ($project['project_type'] ?? '') === 'enhancement', 'detail: project_type displayed-backed');
        pdui_assert(project_in_user_scope($globalUid, $project) === true, 'detail: in-scope project authorized');

        $posture = security_report_project_posture($globalUid, $projA);
        pdui_assert(!isset($posture['error']), 'summary: posture loads for authorized project');
        pdui_assert(isset($posture['risk']) && isset($posture['ce']) && isset($posture['compliance']) && isset($posture['findings'])
            && isset($posture['reconciliation']) && array_key_exists('gate', $posture) && array_key_exists('monitoring', $posture), 'summary: security sections present');
        pdui_assert((int) $posture['project']['value'] === $projA, 'summary: posture retains project id');

        // ------------------------------------------------------------------
        // RBAC / scope
        // ------------------------------------------------------------------
        pdui_assert(rbac_can($globalUid, 'project.view') === true && rbac_can($noPermUid, 'project.view') === false, 'scope: project.view allowed/denied');
        pdui_assert(project_in_user_scope($centerUid, project_get($projB)) === true, 'scope: CENTER sees own-center project');
        pdui_assert(project_in_user_scope($centerUid, project_get($projA)) === false, 'scope: CENTER denied cross-center project');
        pdui_assert(project_in_user_scope($teamUid, project_get($projB)) === true, 'scope: TEAM sees own-team project');
        pdui_assert(project_in_user_scope($teamUid, project_get($projA)) === false, 'scope: TEAM denied cross-team project');
        $denied = security_report_project_posture($teamUid, $projA);
        pdui_assert(isset($denied['error']), 'scope: posture denied out of scope');
        $invalid = security_report_project_posture($globalUid, 999999999);
        pdui_assert(isset($invalid['error']), 'scope: posture returns error for unknown project');

        // ------------------------------------------------------------------
        // Navigation / project-id propagation (code-level)
        // ------------------------------------------------------------------
        $mgmt = (string) file_get_contents(__DIR__ . '/../projects/management.php');
        $detail = (string) file_get_contents(__DIR__ . '/../projects/detail.php');
        $posturePage = (string) file_get_contents(__DIR__ . '/../reports/security_posture.php');
        $portfolio = (string) file_get_contents(__DIR__ . '/../reports/security_portfolio.php');
        pdui_assert(strpos($mgmt, '../projects/detail.php?id=') !== false, 'nav: management view -> detail preserves id');
        pdui_assert(strpos($detail, '../reports/security_posture.php?project_id=') !== false, 'nav: detail -> posture preserves project_id');
        pdui_assert(strpos($detail, '../reports/security_portfolio.php') !== false, 'nav: detail -> portfolio button present');
        pdui_assert(strpos($posturePage, "'project_id'") !== false && strpos($posturePage, 'security_report_project_posture') !== false, 'nav: posture page scoped by project_id via canonical service');
        $detailCode = (string) preg_replace('/\/\*.*?\*\//s', '', $detail);
        $postureCode = (string) preg_replace('/\/\*.*?\*\//s', '', $posturePage);
        pdui_assert(strpos($detailCode, 'get_risk_scores(') === false && strpos($detailCode, 'compute_ce_pipeline(') === false, 'nav: detail page never computes Risk/CE');
        pdui_assert(strpos($postureCode, 'get_risk_scores(') === false && strpos($postureCode, 'compute_ce_pipeline(') === false, 'nav: posture page never computes Risk/CE');
        pdui_assert(is_file(__DIR__ . '/../reports/security_portfolio.php'), 'nav: portfolio page exists');

        // The repurposed View action is a link (no data-json view modal that failed to render).
        pdui_assert(strpos($mgmt, 'data-bs-target="#viewProjectModal"') === false, 'nav: obsolete blank view modal removed');

        // ------------------------------------------------------------------
        // Boundaries: posture/detail reads must not mutate canonical domains
        // ------------------------------------------------------------------
        $riskScoringCount = (int) $db->query('SELECT COUNT(*) FROM risk_scoring')->fetchColumn();
        $rceCount = (int) $db->query('SELECT COUNT(*) FROM risk_control_effectiveness')->fetchColumn();
        $resultsCount = (int) $db->query('SELECT COUNT(*) FROM framework_control_test_results')->fetchColumn();
        $findingsCount = (int) $db->query('SELECT COUNT(*) FROM project_findings')->fetchColumn();
        $reconCount = (int) $db->query('SELECT COUNT(*) FROM finding_risk_reconciliations')->fetchColumn();
        $gateCount = (int) $db->query('SELECT COUNT(*) FROM security_gates')->fetchColumn();
        $monCount = (int) $db->query('SELECT COUNT(*) FROM security_monitoring')->fetchColumn();
        $projectCount = (int) $db->query('SELECT COUNT(*) FROM projects')->fetchColumn();

        security_report_project_posture($globalUid, $projA);
        security_report_project_posture($globalUid, $projB);

        pdui_assert((int) $db->query('SELECT COUNT(*) FROM risk_scoring')->fetchColumn() === $riskScoringCount, 'boundary: risk_scoring untouched');
        pdui_assert((int) $db->query('SELECT COUNT(*) FROM risk_control_effectiveness')->fetchColumn() === $rceCount, 'boundary: CE untouched');
        pdui_assert((int) $db->query('SELECT COUNT(*) FROM framework_control_test_results')->fetchColumn() === $resultsCount, 'boundary: compliance results untouched');
        pdui_assert((int) $db->query('SELECT COUNT(*) FROM project_findings')->fetchColumn() === $findingsCount, 'boundary: findings untouched');
        pdui_assert((int) $db->query('SELECT COUNT(*) FROM finding_risk_reconciliations')->fetchColumn() === $reconCount, 'boundary: reconciliations untouched');
        pdui_assert((int) $db->query('SELECT COUNT(*) FROM security_gates')->fetchColumn() === $gateCount, 'boundary: gates untouched');
        pdui_assert((int) $db->query('SELECT COUNT(*) FROM security_monitoring')->fetchColumn() === $monCount, 'boundary: monitoring untouched');
        pdui_assert((int) $db->query('SELECT COUNT(*) FROM projects')->fetchColumn() === $projectCount, 'boundary: projects untouched');

        return 0;
    } finally {
        // Exact-ID cleanup only.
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
    $code = pdui_run($db);
    if ($code === 0) {
        fwrite(STDOUT, "\nPROJECT MANAGEMENT UI INTEGRATION TEST SUITE: PASS\n");
    } else {
        fwrite(STDERR, "\nPROJECT MANAGEMENT UI INTEGRATION TEST SUITE: FAIL\n");
    }
    exit($code);
} catch (Throwable $e) {
    fwrite(STDERR, 'FATAL: ' . $e->getMessage() . "\n");
    exit(1);
} finally {
    db_close($db);
}