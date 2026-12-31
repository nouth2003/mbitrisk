<?php

declare(strict_types=1);

/**
 * Phase 3 — Security Assessment templates → risks → Governance controls.
 *
 * Run: docker exec mbrisk-web php /var/www/simplerisk/tests/security_assessment_phase3_test.php
 *
 * Covers:
 *   - migration/schema presence (profiles, templates, items, template_id, links, to_risks)
 *   - profile validation + project profile assignment
 *   - template list/get
 *   - assessment create with template
 *   - risk generation (applicable items only, project_id, scoring, planned controls)
 *   - generation idempotency
 *   - control resolution via framework_control_mappings
 */

require_once dirname(__DIR__) . '/includes/config.php';
require_once dirname(__DIR__) . '/includes/functions.php';
require_once dirname(__DIR__) . '/includes/rbac_unified.php';
require_once dirname(__DIR__) . '/includes/project_security.php';
require_once dirname(__DIR__) . '/includes/project_intake.php';
require_once dirname(__DIR__) . '/includes/project_assessment.php';

function pa_assert($cond, string $label): void
{
    if (!$cond) {
        throw new RuntimeException("Assertion failed: {$label}");
    }
    fwrite(STDOUT, "OK: {$label}\n");
}

function pa_run_phase3_tests(PDO $db): int
{
    $suffix = substr(bin2hex(random_bytes(4)), 0, 8);
    $adminUid = 9;
    $createdProjects = [];
    $createdAssessments = [];
    $createdRisks = [];

    try {
        // ------------------------------------------------------------------
        // 1. Migration / schema presence
        // ------------------------------------------------------------------
        pa_assert(table_exists('project_security_profiles'), 'migration: profiles table');
        pa_assert(table_exists('project_security_profile_links'), 'migration: profile links table');
        pa_assert(table_exists('project_assessment_templates'), 'migration: templates table');
        pa_assert(table_exists('project_assessment_template_items'), 'migration: template items table');
        pa_assert(table_exists('project_assessment_to_risks'), 'migration: to_risks junction table');
        pa_assert(field_exists_in_table('template_id', 'project_security_assessments'), 'migration: assessment.template_id exists');
        pa_assert((int) $db->query('SELECT COUNT(*) FROM project_security_profiles')->fetchColumn() === 6, 'migration: 6 profiles seeded');
        pa_assert((int) $db->query('SELECT COUNT(*) FROM project_assessment_templates')->fetchColumn() === 1, 'migration: baseline template seeded');
        pa_assert((int) $db->query('SELECT COUNT(*) FROM project_assessment_template_items')->fetchColumn() === 10, 'migration: 10 template items seeded');

        // ------------------------------------------------------------------
        // 2. Profiles
        // ------------------------------------------------------------------
        $profiles = project_profiles_list();
        pa_assert(count($profiles) === 6, 'profiles: list returns enabled profiles');

        $validation = project_profiles_validate(['WEB-INTERNET', 'API', 'BOGUS']);
        pa_assert($validation['valid'] === ['WEB-INTERNET', 'API'] && $validation['invalid'] === ['BOGUS'], 'profiles: validation filters valid codes');

        // ------------------------------------------------------------------
        // 3. Project + profiles + classification
        // ------------------------------------------------------------------
        $created = project_create($adminUid, [
            'name' => 'Phase3 App ' . $suffix,
            'team_id' => 1,
            'internet_exposure' => 'public',
            'data_classification' => 3, // Confidential
            'criticality' => 'high',
        ]);
        pa_assert(($created['id'] ?? 0) > 0, 'project: create succeeds');
        $projId = (int) $created['id'];
        $createdProjects[] = $projId;

        $setProfiles = project_set_profiles($projId, ['WEB-INTERNET', 'API']);
        pa_assert(($setProfiles['success'] ?? false), 'profiles: set project profiles');
        pa_assert(project_get_profiles($projId) === ['API', 'WEB-INTERNET'], 'profiles: get returns sorted project profiles');

        $badProfiles = project_set_profiles($projId, ['NOPE']);
        pa_assert(!($badProfiles['success'] ?? false), 'profiles: invalid code rejected');

        // classification: public(5) + Confidential(3) + high(4) = 12 -> high
        $proj = project_get($projId);
        pa_assert($proj['security_classification'] === 'high', 'project: classification high (12)');

        // ------------------------------------------------------------------
        // 4. Templates
        // ------------------------------------------------------------------
        $templates = project_assessment_templates_list(true);
        pa_assert(count($templates) === 1, 'templates: list enabled');
        $template = project_assessment_template_get((int) $templates[0]['id']);
        pa_assert(count($template['items']) === 10, 'templates: get returns items');

        // ------------------------------------------------------------------
        // 5. Assessment with template + risk generation
        // ------------------------------------------------------------------
        $assessment = project_assessment_create($adminUid, $projId, ['template_id' => (int) $templates[0]['id']]);
        pa_assert(($assessment['id'] ?? 0) > 0, 'assessment: create with template succeeds');
        $assessmentId = (int) $assessment['id'];
        $createdAssessments[] = $assessmentId;

        pa_assert((int) project_assessment_get($assessmentId)['template_id'] === (int) $templates[0]['id'], 'assessment: template_id persisted');

        // A separate assessment WITHOUT a template must refuse generation.
        $noTplAssessment = project_assessment_create($adminUid, $projId, []);
        $createdAssessments[] = (int) $noTplAssessment['id'];
        $noTemplate = project_assessment_generate_risks($adminUid, (int) $noTplAssessment['id']);
        pa_assert(($noTemplate['error'] ?? '') === 'assessment has no template', 'generate: requires template');

        $result = project_assessment_generate_risks($adminUid, (int) $assessmentId);
        pa_assert(($result['error'] ?? null) === null, 'generate: succeeds');
        // Applicable items for {WEB-INTERNET, API}: items 1,2 (WEB-INTERNET), 3 (API), 5,6,10 (ALL) = 6
        pa_assert($result['created'] === 6, 'generate: creates 6 applicable risks');
        pa_assert(count($result['risk_ids']) === 6, 'generate: returns risk ids');

        $createdRisks = array_merge($createdRisks, $result['risk_ids']);

        // Idempotency: second run creates nothing new.
        $again = project_assessment_generate_risks($adminUid, $assessmentId);
        pa_assert($again['created'] === 0 && $again['existing'] === 6, 'generate: idempotent (0 created, 6 existing)');

        // Generated risks are linked to the project and scored.
        $risks = project_assessment_risks($assessmentId);
        pa_assert(count($risks) === 6, 'assessment risks: lists 6');
        $linkedOk = true;
        foreach ($risks as $risk) {
            if ((int) $risk['project_id'] !== $projId) {
                $linkedOk = false;
            }
        }
        pa_assert($linkedOk, 'assessment risks: all linked to the project');

        $dbRisk = $db->query('SELECT rs.CLASSIC_likelihood, rs.CLASSIC_impact FROM risk_scoring rs INNER JOIN project_assessment_to_risks p ON p.risk_id = rs.id WHERE p.assessment_id = ' . $assessmentId . ' LIMIT 1')->fetch(PDO::FETCH_ASSOC);
        pa_assert((int) $dbRisk['CLASSIC_likelihood'] >= 1 && (int) $dbRisk['CLASSIC_impact'] >= 1, 'assessment risks: scoring persisted (CLASSIC L/I)');

        // ------------------------------------------------------------------
        // 6. Control resolution + planned-control assignment
        // ------------------------------------------------------------------
        pa_assert(project_assessment_resolve_control(10, '4.2') === 8672, 'control resolve: ISO ref 4.2 -> control 8672');
        pa_assert(project_assessment_resolve_control(10, 'no-such-ref') === null, 'control resolve: unmatched -> null');

        // 4 of the 6 generated items map to control 8672 (items 1,2 WEB-INTERNET, 3 API, 6 ALL -> '4.2').
        $stmt = $db->prepare(
            'SELECT COUNT(DISTINCT rce.risk_id) FROM risk_control_effectiveness rce
             INNER JOIN project_assessment_to_risks p ON p.risk_id = rce.risk_id
             WHERE p.assessment_id = :aid AND rce.status = "planned"'
        );
        $stmt->bindParam(':aid', $assessmentId, PDO::PARAM_INT);
        $stmt->execute();
        pa_assert((int) $stmt->fetchColumn() === 4, 'control assign: 4 planned controls assigned via framework_control_mappings');

        // ------------------------------------------------------------------
        // 7. Generation honors profile applicability
        // ------------------------------------------------------------------
        // A project without DATA-SENSITIVE/THIRD-PARTY/AI/MOBILE profiles must not
        // get those items; WEB-INTERNET+API+ALL = 6 (verified above). Recheck that
        // no generated risk carries the DATA-SENSITIVE-only title.
        $titles = $db->query(
            'SELECT r.subject FROM project_assessment_to_risks p INNER JOIN risks r ON r.id = p.risk_id WHERE p.assessment_id = ' . $assessmentId
        )->fetchAll(PDO::FETCH_COLUMN);
        foreach ($titles as $t) {
            pa_assert(stripos(try_decrypt((string) $t), 'Sensitive data leakage') === false, 'profiles: DATA-SENSITIVE-only item excluded');
        }

        return 0;
    } finally {
        // Self-healing cleanup: also remove any risks that were linked to the
        // created assessments (covers early-failure paths).
        foreach ($createdAssessments as $aid) {
            $linked = $db->query('SELECT risk_id FROM project_assessment_to_risks WHERE assessment_id = ' . (int) $aid)->fetchAll(PDO::FETCH_COLUMN);
            foreach ($linked as $rid) {
                $rid = (int) $rid;
                $db->exec('DELETE FROM risk_control_effectiveness WHERE risk_id = ' . $rid);
                $db->exec('DELETE FROM risk_scoring WHERE id = ' . $rid);
                $db->exec('DELETE FROM risks WHERE id = ' . $rid);
            }
        }
        foreach ($createdRisks as $rid) {
            $db->exec('DELETE FROM risk_control_effectiveness WHERE risk_id = ' . (int) $rid);
            $db->exec('DELETE FROM risk_scoring WHERE id = ' . (int) $rid);
            $db->exec('DELETE FROM risks WHERE id = ' . (int) $rid);
        }
        foreach ($createdAssessments as $aid) {
            $db->exec('DELETE FROM project_assessment_to_risks WHERE assessment_id = ' . (int) $aid);
            $db->exec('DELETE FROM project_security_assessments WHERE id = ' . (int) $aid);
        }
        foreach ($createdProjects as $pid) {
            $db->exec('DELETE FROM project_security_profile_links WHERE project_id = ' . (int) $pid);
            $db->exec('DELETE FROM projects WHERE value = ' . (int) $pid);
        }
    }
}

$db = db_open();
try {
    $code = pa_run_phase3_tests($db);
    if ($code === 0) {
        fwrite(STDOUT, "\nPHASE 3 TEST SUITE: PASS\n");
    } else {
        fwrite(STDERR, "\nPHASE 3 TEST SUITE: FAIL\n");
    }
    exit($code);
} catch (Throwable $e) {
    fwrite(STDERR, 'FATAL: ' . $e->getMessage() . "\n");
    exit(1);
} finally {
    db_close($db);
}