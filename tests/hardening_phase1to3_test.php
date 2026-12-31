<?php

declare(strict_types=1);

/**
 * Phase 1-3 Hardening regression tests (Objective A).
 *
 * Run: docker exec mbrisk-web php /var/www/simplerisk/tests/hardening_phase1to3_test.php
 *
 * Covers:
 *   - SEC-3 scope isolation: scoped visibility, cross-team/cross-center denial,
 *     unscoped behavior, GLOBAL behavior
 *   - Phase 2: classification fingerprint, calculated vs override preservation,
 *     override reason, config validation
 *   - Phase 3: control-resolution explicitness, generation idempotency after
 *     unrelated project update
 */

require_once dirname(__DIR__) . '/includes/config.php';
require_once dirname(__DIR__) . '/includes/functions.php';
require_once dirname(__DIR__) . '/includes/rbac_unified.php';
require_once dirname(__DIR__) . '/includes/project_security.php';
require_once dirname(__DIR__) . '/includes/project_intake.php';
require_once dirname(__DIR__) . '/includes/project_assessment.php';
require_once dirname(__DIR__) . '/includes/compliance.php';

function h_assert($cond, string $label): void
{
    if (!$cond) {
        throw new RuntimeException("Assertion failed: {$label}");
    }
    fwrite(STDOUT, "OK: {$label}\n");
}

function h_run(PDO $db): int
{
    $suffix = substr(bin2hex(random_bytes(4)), 0, 8);
    $adminUid = 9;
    $tempUsers = [];
    $tempItemIds = [];
    $createdProjects = [];
    $createdAssessments = [];

    try {
        // ------------------------------------------------------------------
        // SEC-3: compliance object scope isolation
        // ------------------------------------------------------------------
        // Temp TEAM user (team 1 / center 1) and CENTER user (center 2).
        $stmt = $db->prepare("INSERT INTO `user` (username, name, email, password, role_id) VALUES (:u,:n,:e,:p,48)");
        $stmt->execute([':u' => "h_team_{$suffix}", ':n' => 'H Team', ':e' => "h_team_{$suffix}@t.local", ':p' => bin2hex(random_bytes(8))]);
        $teamUid = (int) $db->lastInsertId();
        $tempUsers[] = $teamUid;
        $db->prepare("INSERT INTO role_scopes (user_id, role_id, scope_type, center_id, team_id) VALUES (:u,45,'TEAM',1,1)")->execute([':u' => $teamUid]);

        $stmt = $db->prepare("INSERT INTO `user` (username, name, email, password, role_id) VALUES (:u,:n,:e,:p,48)");
        $stmt->execute([':u' => "h_center_{$suffix}", ':n' => 'H Center', ':e' => "h_center_{$suffix}@t.local", ':p' => bin2hex(random_bytes(8))]);
        $centerUid = (int) $db->lastInsertId();
        $tempUsers[] = $centerUid;
        $db->prepare("INSERT INTO role_scopes (user_id, role_id, scope_type, center_id, team_id) VALUES (:u,45,'CENTER',2,NULL)")->execute([':u' => $centerUid]);

        $stmt = $db->prepare("INSERT INTO `user` (username, name, email, password, role_id) VALUES (:u,:n,:e,:p,48)");
        $stmt->execute([':u' => "h_noscope_{$suffix}", ':n' => 'H NoScope', ':e' => "h_noscope_{$suffix}@t.local", ':p' => bin2hex(random_bytes(8))]);
        $noScopeUid = (int) $db->lastInsertId();
        $tempUsers[] = $noScopeUid;

        // Scoped object: team link to team 1 (center 1).
        $objScoped = 900001;
        $tempItemIds[] = $objScoped;
        $db->exec("INSERT INTO items_to_teams (item_id, team_id, type) VALUES ({$objScoped}, 1, 'test')");

        // Cross-team object: team 41 (center 2).
        $objCrossTeam = 900002;
        $tempItemIds[] = $objCrossTeam;
        $db->exec("INSERT INTO items_to_teams (item_id, team_id, type) VALUES ({$objCrossTeam}, 41, 'test')");

        // Unscoped object: no team links.
        $objUnscoped = 900003;
        $tempItemIds[] = $objUnscoped;

        // GLOBAL behavior.
        h_assert(compliance_object_in_user_scope($adminUid, 'test', $objScoped), 'SEC-3: GLOBAL user sees scoped object');
        h_assert(compliance_object_in_user_scope($adminUid, 'test', $objUnscoped), 'SEC-3: GLOBAL user sees unscoped object');

        // TEAM scope: own team visible, other team denied.
        h_assert(compliance_object_in_user_scope($teamUid, 'test', $objScoped), 'SEC-3: TEAM user sees own-team object');
        h_assert(!compliance_object_in_user_scope($teamUid, 'test', $objCrossTeam), 'SEC-3: TEAM user denied cross-team object');

        // CENTER scope: center 2 user sees the team-41 object (center 2), denied team-1 object.
        h_assert(compliance_object_in_user_scope($centerUid, 'test', $objCrossTeam), 'SEC-3: CENTER user sees object in own center');
        h_assert(!compliance_object_in_user_scope($centerUid, 'test', $objScoped), 'SEC-3: CENTER user denied cross-center object');

        // Unscoped object: denied for any non-GLOBAL actor.
        h_assert(!compliance_object_in_user_scope($teamUid, 'test', $objUnscoped), 'SEC-3: unscoped object denied for TEAM user (never silently GLOBAL)');
        h_assert(!compliance_object_in_user_scope($centerUid, 'test', $objUnscoped), 'SEC-3: unscoped object denied for CENTER user');
        h_assert(!compliance_object_in_user_scope($noScopeUid, 'test', $objUnscoped), 'SEC-3: unscoped object denied for scope-less user');

        // ------------------------------------------------------------------
        // Phase 2: classification auditability (calculated vs override)
        // ------------------------------------------------------------------
        $created = project_create($adminUid, [
            'name' => 'Harden App ' . $suffix,
            'team_id' => 1,
            'internet_exposure' => 'public',
            'data_classification' => 4,
            'criticality' => 'high',
        ]);
        $projId = (int) $created['id'];
        $createdProjects[] = $projId;

        $proj = project_get($projId);
        h_assert($proj['security_classification'] === 'high' && $proj['classification_calculated'] === 'high', 'P2: calculated + effective classification persisted (high)');
        h_assert(!empty($proj['classification_config_fingerprint']), 'P2: config fingerprint persisted');
        $expl = json_decode((string) $proj['classification_rules'], true);
        h_assert(is_array($expl) && isset($expl['config_fingerprint']) && isset($expl['points']) && $expl['points'] === 14, 'P2: explanation JSON includes fingerprint + points');

        // Override with reason preserves calculated.
        $ovr = project_set_classification_override($adminUid, $projId, 'low', 'Harden override reason');
        h_assert(($ovr['success'] ?? false), 'P2: override with reason succeeds');
        $proj = project_get($projId);
        h_assert($proj['security_classification'] === 'low' && $proj['classification_calculated'] === 'high', 'P2: effective=override, calculated preserved (high)');
        h_assert($proj['classification_override_reason'] === 'Harden override reason', 'P2: override reason persisted');

        // Recalculate keeps override effective but updates calculated on intake change.
        project_update($adminUid, $projId, ['internet_exposure' => 'internal']);
        $proj = project_get($projId);
        // internal(2)+Restricted(5)+high(4) = 11 -> high calculated; effective still low (override).
        h_assert($proj['classification_calculated'] === 'high', 'P2: recalculate updates calculated to high (11)');
        h_assert($proj['security_classification'] === 'low', 'P2: override still effective after recalculation');

        // Clearing override restores calculated.
        $ovr = project_set_classification_override($adminUid, $projId, '');
        h_assert(($ovr['success'] ?? false), 'P2: clear override succeeds');
        $proj = project_get($projId);
        h_assert($proj['classification_override'] === null && $proj['security_classification'] === 'high', 'P2: clearing override restores calculated (high)');

        // Config integrity validation (seeded config must be valid).
        $validation = project_classification_config_validate();
        h_assert($validation['valid'] === true, 'P2: seeded classification config validates clean');

        // ------------------------------------------------------------------
        // Phase 3: control-resolution explicitness + idempotency
        // ------------------------------------------------------------------
        project_set_profiles($projId, ['WEB-INTERNET', 'API']);
        $tpl = (int) $db->query('SELECT id FROM project_assessment_templates LIMIT 1')->fetchColumn();
        $a = project_assessment_create($adminUid, $projId, ['template_id' => $tpl]);
        $assessId = (int) $a['id'];
        $createdAssessments[] = $assessId;

        $gen = project_assessment_generate_risks($adminUid, $assessId);
        h_assert($gen['created'] === 6, 'P3: generation creates 6 applicable risks');

        $rows = $db->query('SELECT template_item_id, control_resolution, control_id FROM project_assessment_to_risks WHERE assessment_id = ' . $assessId)->fetchAll(PDO::FETCH_ASSOC);
        $resolutions = array_column($rows, 'control_resolution');
        h_assert(in_array('resolved', $resolutions, true), 'P3: control_resolution includes resolved');
        h_assert(in_array('not_required', $resolutions, true), 'P3: control_resolution includes not_required');
        foreach ($rows as $r) {
            if ($r['control_resolution'] === 'resolved') {
                h_assert((int) $r['control_id'] === 8672, 'P3: resolved row carries control_id 8672');
            } else {
                h_assert($r['control_id'] === null, 'P3: non-resolved row carries no control_id');
            }
        }

        // Idempotency after an unrelated project update.
        project_update($adminUid, $projId, ['project_type' => 'integration']);
        $gen2 = project_assessment_generate_risks($adminUid, $assessId);
        h_assert($gen2['created'] === 0 && $gen2['existing'] === 6, 'P3: generation idempotent after unrelated project update');

        return 0;
    } finally {
        foreach ($tempItemIds as $itemId) {
            $db->exec('DELETE FROM items_to_teams WHERE item_id = ' . (int) $itemId);
        }
        foreach ($createdAssessments as $aid) {
            $linked = $db->query('SELECT risk_id FROM project_assessment_to_risks WHERE assessment_id = ' . (int) $aid)->fetchAll(PDO::FETCH_COLUMN);
            foreach ($linked as $rid) {
                $rid = (int) $rid;
                $db->exec('DELETE FROM risk_control_effectiveness WHERE risk_id = ' . $rid);
                $db->exec('DELETE FROM risk_scoring WHERE id = ' . $rid);
                $db->exec('DELETE FROM risks WHERE id = ' . $rid);
            }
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
        // No wildcard cleanup: exact tracked ids only (SAFE_TEST_DATA_CLEANUP standard).
    }
}

$db = db_open();
try {
    $code = h_run($db);
    if ($code === 0) {
        fwrite(STDOUT, "\nHARDENING (PHASE 1-3) TEST SUITE: PASS\n");
    } else {
        fwrite(STDERR, "\nHARDENING TEST SUITE: FAIL\n");
    }
    exit($code);
} catch (Throwable $e) {
    fwrite(STDERR, 'FATAL: ' . $e->getMessage() . "\n");
    exit(1);
} finally {
    db_close($db);
}