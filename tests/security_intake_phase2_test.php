<?php

declare(strict_types=1);

/**
 * Phase 2 — Security Intake + deterministic Security Risk Classification tests.
 *
 * Run: docker exec mbrisk-web php /var/www/simplerisk/tests/security_intake_phase2_test.php
 *
 * Covers:
 *   - migration/schema presence (intake columns + classification config)
 *   - deterministic classification engine (points + tier mapping)
 *   - project create/update with intake fields -> auto classification persisted
 *   - classification override (set/clear) + validation
 */

require_once dirname(__DIR__) . '/includes/config.php';
require_once dirname(__DIR__) . '/includes/functions.php';
require_once dirname(__DIR__) . '/includes/rbac_unified.php';
require_once dirname(__DIR__) . '/includes/project_security.php';
require_once dirname(__DIR__) . '/includes/project_intake.php';

function si_assert($cond, string $label): void
{
    if (!$cond) {
        throw new RuntimeException("Assertion failed: {$label}");
    }
    fwrite(STDOUT, "OK: {$label}\n");
}

function si_run_phase2_tests(PDO $db): int
{
    $suffix = substr(bin2hex(random_bytes(4)), 0, 8);
    $adminUid = 9;
    $createdProjects = [];

    try {
        // ------------------------------------------------------------------
        // 1. Migration / schema presence
        // ------------------------------------------------------------------
        foreach (['project_owner', 'technical_owner', 'project_type', 'planned_go_live', 'internet_exposure',
                  'criticality', 'third_party', 'cloud', 'ai_used', 'privileged_access',
                  'security_classification', 'classification_points', 'classification_rules',
                  'classification_override', 'classification_override_by', 'classification_override_at'] as $col) {
            si_assert(field_exists_in_table($col, 'projects'), "migration: projects.{$col} exists");
        }
        si_assert(table_exists('security_classification_factors'), 'migration: classification factors table');
        si_assert(table_exists('security_classification_tiers'), 'migration: classification tiers table');
        si_assert((int) $db->query('SELECT COUNT(*) FROM security_classification_factors')->fetchColumn() === 24, 'migration: 24 default factors seeded');
        si_assert((int) $db->query('SELECT COUNT(*) FROM security_classification_tiers')->fetchColumn() === 4, 'migration: 4 default tiers seeded');

        // ------------------------------------------------------------------
        // 2. Deterministic classification engine
        // ------------------------------------------------------------------
        $none = classify_project_security_risk([
            'internet_exposure' => 'none', 'data_classification' => 'Public',
            'criticality' => 'low', 'third_party' => 'none', 'cloud' => 'none',
            'ai_used' => 'none', 'privileged_access' => 'none',
        ]);
        si_assert($none['tier'] === 'low' && $none['points'] === 0, 'classify: empty/low profile -> low, 0 points');

        $medium = classify_project_security_risk([
            'internet_exposure' => 'internal', 'data_classification' => 'Confidential',
            'criticality' => 'medium', 'third_party' => 'none', 'cloud' => 'none',
            'ai_used' => 'none', 'privileged_access' => 'none',
        ]);
        si_assert($medium['tier'] === 'medium' && $medium['points'] === 7, 'classify: internal+confidential+medium -> medium (7)');

        $high = classify_project_security_risk([
            'internet_exposure' => 'public', 'data_classification' => 'Restricted',
            'criticality' => 'high', 'third_party' => 'none', 'cloud' => 'none',
            'ai_used' => 'none', 'privileged_access' => 'none',
        ]);
        si_assert($high['tier'] === 'high' && $high['points'] === 14, 'classify: public+restricted+high -> high (14)');

        $critical = classify_project_security_risk([
            'internet_exposure' => 'public', 'data_classification' => 'Restricted',
            'criticality' => 'critical', 'third_party' => 'outsourced', 'cloud' => 'iaas',
            'ai_used' => 'core', 'privileged_access' => 'broad',
        ]);
        si_assert($critical['tier'] === 'critical' && $critical['points'] === 32, 'classify: max profile -> critical (32)');

        // Determinism: same inputs -> identical result every time.
        $criticalAgain = classify_project_security_risk([
            'internet_exposure' => 'public', 'data_classification' => 'Restricted',
            'criticality' => 'critical', 'third_party' => 'outsourced', 'cloud' => 'iaas',
            'ai_used' => 'core', 'privileged_access' => 'broad',
        ]);
        si_assert($critical['tier'] === $criticalAgain['tier'] && $critical['points'] === $criticalAgain['points'], 'classify: deterministic');

        si_assert(count(project_intake_config()['factors']) === 24 && count(project_intake_config()['tiers']) === 4, 'config: factors + tiers exposed');

        // ------------------------------------------------------------------
        // 3. Project create with intake -> auto classification persisted
        // ------------------------------------------------------------------
        $created = project_create($adminUid, [
            'name' => 'Phase2 High App ' . $suffix,
            'team_id' => 1,
            'internet_exposure' => 'public',
            'data_classification' => 4, // Restricted
            'criticality' => 'high',
            'project_owner' => 9,
            'technical_owner' => 9,
            'project_type' => 'new_development',
            'planned_go_live' => '2027-01-15',
            'third_party' => 'none',
            'cloud' => 'none',
            'ai_used' => 'none',
            'privileged_access' => 'none',
        ]);
        si_assert(($created['id'] ?? 0) > 0 && ($created['error'] ?? null) === null, 'create: intake project succeeds');
        $projId = (int) $created['id'];
        $createdProjects[] = $projId;

        $proj = project_get($projId);
        si_assert($proj['security_classification'] === 'high', 'create: security_classification auto-computed (high)');
        si_assert((int) $proj['classification_points'] === 14, 'create: classification_points persisted (14)');
        si_assert(!empty($proj['classification_rules']), 'create: classification_rules rationale persisted');
        si_assert($proj['internet_exposure'] === 'public' && $proj['project_type'] === 'new_development', 'create: intake fields persisted');
        si_assert($proj['planned_go_live'] === '2027-01-15', 'create: planned go-live persisted');
        si_assert((int) $proj['project_owner'] === 9, 'create: project owner persisted');

        // Invalid enum -> rejected at create.
        $bad = project_create($adminUid, ['name' => 'Bad Intake ' . $suffix, 'internet_exposure' => 'galactic']);
        si_assert(($bad['id'] ?? 0) === 0 && ($bad['error'] ?? null) !== null, 'create: invalid enum rejected');
        $badDate = project_create($adminUid, ['name' => 'Bad Date ' . $suffix, 'planned_go_live' => '15/01/2027']);
        si_assert(($badDate['id'] ?? 0) === 0, 'create: invalid go-live date rejected');

        // ------------------------------------------------------------------
        // 4. Project update with intake -> reclassify
        // ------------------------------------------------------------------
        $upd = project_update($adminUid, $projId, ['internet_exposure' => 'internal']);
        si_assert(($upd['success'] ?? false), 'update: intake field update succeeds');
        $proj = project_get($projId);
        si_assert($proj['security_classification'] === 'high', 'update: classification recomputed on intake change');

        $upd = project_update($adminUid, $projId, ['criticality' => 'low', 'data_classification' => 1]);
        si_assert(($upd['success'] ?? false), 'update: multiple intake fields update succeeds');
        $proj = project_get($projId);
        // internal(2) + Public(0) + low(0) = 2 -> low
        si_assert($proj['security_classification'] === 'low', 'update: reclassified to low (2)');

        $upd = project_update($adminUid, $projId, ['internet_exposure' => 'bad']);
        si_assert(!($upd['success'] ?? false), 'update: invalid enum rejected');

        // ------------------------------------------------------------------
        // 5. Classification override
        // ------------------------------------------------------------------
        $ovr = project_set_classification_override($adminUid, $projId, 'low', 'Hardening test override reason');
        si_assert(($ovr['success'] ?? false), 'override: set to low succeeds');
        $proj = project_get($projId);
        si_assert($proj['classification_override'] === 'low', 'override: stored');
        si_assert($proj['security_classification'] === 'low', 'override: effective classification reflects override');

        $ovr = project_set_classification_override($adminUid, $projId, '');
        si_assert(($ovr['success'] ?? false), 'override: clear succeeds');
        $proj = project_get($projId);
        si_assert($proj['classification_override'] === null, 'override: cleared');
        si_assert($proj['security_classification'] === 'low', 'override: cleared -> back to auto tier (low)');

        $ovr = project_set_classification_override($adminUid, $projId, 'extreme', 'irrelevant');
        si_assert(!($ovr['success'] ?? false), 'override: invalid tier rejected');
        $ovr = project_set_classification_override($adminUid, $projId, 'high', '');
        si_assert(!($ovr['success'] ?? false), 'override: missing reason rejected');

        return 0;
    } finally {
        foreach ($createdProjects as $pid) {
            $db->exec('DELETE FROM projects WHERE value = ' . (int) $pid);
        }
    }
}

$db = db_open();
try {
    $code = si_run_phase2_tests($db);
    if ($code === 0) {
        fwrite(STDOUT, "\nPHASE 2 TEST SUITE: PASS\n");
    } else {
        fwrite(STDERR, "\nPHASE 2 TEST SUITE: FAIL\n");
    }
    exit($code);
} catch (Throwable $e) {
    fwrite(STDERR, 'FATAL: ' . $e->getMessage() . "\n");
    exit(1);
} finally {
    db_close($db);
}