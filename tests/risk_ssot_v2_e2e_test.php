<?php

declare(strict_types=1);

/**
 * V2 SSOT end-to-end tests (DB fixture).
 *
 * Run:
 *   docker exec mbrisk-web php /var/www/simplerisk/tests/risk_ssot_v2_e2e_test.php
 */

if (!defined('IN_SIMPLERISK')) {
    define('IN_SIMPLERISK', true);
}

$root = dirname(__DIR__);
require_once $root . '/includes/config.php';
require_once $root . '/includes/functions.php';
require_once $root . '/includes/risk_calculation.php';
require_once $root . '/includes/ce_risk_scoring.php';
require_once $root . '/includes/ce_risk_scoring_v2.php';
require_once $root . '/includes/risk_scoring_router.php';
require_once $root . '/includes/risk_score_cache.php';

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}
$_SESSION['uid'] = 1;
$_SESSION['user'] = 'ssot_v2_e2e_test';

$failures = 0;
$fixture_internal = 0;
$fixture_display = 0;
$prev_v2_flag = '';

function v2_e2e_assert(bool $cond, string $label): void
{
    global $failures;
    if ($cond) {
        echo "OK: {$label}\n";

        return;
    }
    echo "FAIL: {$label}\n";
    $failures++;
}

function v2_e2e_create_fixture(): array
{
    $db = db_open();
    $subject = 'V2 E2E ' . bin2hex(random_bytes(6));

    $risk_cols = [
        'status', 'subject', 'reference_id', 'regulation', 'control_number', 'source', 'category', 'owner',
        'assessment', 'notes', 'risk_catalog_mapping', 'threat_catalog_mapping', 'team_id', 'center_id',
        'project_id', 'submitted_by', 'submission_date', 'last_update', 'template_group_id',
    ];
    $risk_vals = [
        ':status' => 'New',
        ':subject' => $subject,
        ':reference_id' => '',
        ':regulation' => 0,
        ':control_number' => '',
        ':source' => 0,
        ':category' => 0,
        ':owner' => 0,
        ':assessment' => '',
        ':notes' => '',
        ':risk_catalog_mapping' => '',
        ':threat_catalog_mapping' => '',
        ':team_id' => 0,
        ':center_id' => 0,
        ':project_id' => 0,
        ':submitted_by' => 1,
        ':submission_date' => date('Y-m-d H:i:s'),
        ':last_update' => date('Y-m-d H:i:s'),
        ':template_group_id' => 0,
    ];

    if (field_exists_in_table('calculation_method', 'risks')) {
        $risk_cols[] = 'calculation_method';
        $risk_vals[':calculation_method'] = 'CE_BASED';
    }
    if (field_exists_in_table('risk_calculation_version', 'risks')) {
        $risk_cols[] = 'risk_calculation_version';
        $risk_vals[':risk_calculation_version'] = RISK_CALCULATION_VERSION_V2;
    }

    $placeholders = array_map(static fn ($c) => ':' . $c, $risk_cols);
    $sql = 'INSERT INTO risks (`' . implode('`, `', $risk_cols) . '`) VALUES (' . implode(', ', $placeholders) . ')';
    $stmt = $db->prepare($sql);
    foreach ($risk_vals as $k => $v) {
        $stmt->bindValue($k, $v);
    }
    $stmt->execute();
    $internal = (int) $db->lastInsertId();

    $scoring_sql = 'INSERT INTO risk_scoring (
        id, scoring_method, calculated_risk,
        CLASSIC_likelihood, CLASSIC_impact';
    $scoring_params = [
        ':id' => $internal,
        ':scoring_method' => 1,
        ':calculated_risk' => 0,
        ':classic_l' => 5,
        ':classic_i' => 4,
    ];
    if (field_exists_in_table('de_current', 'risk_scoring')) {
        $scoring_sql .= ', de_current, de_target';
        $scoring_params[':de_current'] = 0.0;
        $scoring_params[':de_target'] = 0.0;
    }
    $scoring_sql .= ') VALUES (
        :id, :scoring_method, :calculated_risk,
        :classic_l, :classic_i';
    if (field_exists_in_table('de_current', 'risk_scoring')) {
        $scoring_sql .= ', :de_current, :de_target';
    }
    $scoring_sql .= ')';

    $stmt = $db->prepare($scoring_sql);
    foreach ($scoring_params as $key => $value) {
        $stmt->bindValue($key, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
    }
    $stmt->execute();

    $control_id = 900001 + ($internal % 10000);
    $stmt = $db->prepare("
        INSERT INTO risk_control_effectiveness
            (risk_id, control_id, effectiveness_likelihood, effectiveness_impact, status)
        VALUES
            (:risk_id, :cid, 0.5, 0.5, 'current'),
            (:risk_id2, :cid2, 0.2, 0.3, 'planned')
    ");
    $stmt->bindValue(':risk_id', $internal, PDO::PARAM_INT);
    $stmt->bindValue(':cid', $control_id, PDO::PARAM_INT);
    $stmt->bindValue(':risk_id2', $internal, PDO::PARAM_INT);
    $stmt->bindValue(':cid2', $control_id + 1, PDO::PARAM_INT);
    $stmt->execute();

    db_close($db);

    $display = risk_get_display_id((int) $internal);
    v2_e2e_purge_version_lock($internal);

    return [
        'internal' => $internal,
        'display' => $display,
        'subject' => $subject,
    ];
}

function v2_e2e_purge_version_lock(int $internal): void
{
    if ($internal <= 0 || !function_exists('risk_versions_schema_ready') || !risk_versions_schema_ready()) {
        return;
    }
    if (!function_exists('risk_versions_schema_ready')) {
        require_once dirname(__DIR__) . '/includes/risk_versions.php';
    }
    $db = db_open();
    $stmt = $db->prepare('DELETE FROM risk_versions WHERE risk_id = :id');
    $stmt->bindValue(':id', $internal, PDO::PARAM_INT);
    $stmt->execute();
    if (field_exists_in_table('current_version_id', 'risks')) {
        $stmt = $db->prepare('UPDATE risks SET current_version_id = NULL WHERE id = :id');
        $stmt->bindValue(':id', $internal, PDO::PARAM_INT);
        $stmt->execute();
    }
    db_close($db);
}

function v2_e2e_cleanup(int $internal): void
{
    if ($internal <= 0) {
        return;
    }
    $db = db_open();
    $stmt = $db->prepare('DELETE FROM risk_control_effectiveness WHERE risk_id = :id');
    $stmt->bindValue(':id', $internal, PDO::PARAM_INT);
    $stmt->execute();
    $stmt = $db->prepare('DELETE FROM risk_scoring WHERE id = :id');
    $stmt->bindValue(':id', $internal, PDO::PARAM_INT);
    $stmt->execute();
    $stmt = $db->prepare('DELETE FROM risks WHERE id = :id');
    $stmt->bindValue(':id', $internal, PDO::PARAM_INT);
    $stmt->execute();
    db_close($db);
}

v2_e2e_assert((bool) field_exists_in_table('de_current', 'risk_scoring'), 'schema: de_current exists');

if (function_exists('get_setting') && function_exists('update_or_insert_setting')) {
    $prev_v2_flag = (string) get_setting('risk_scoring_v2_enabled', '0');
    update_or_insert_setting('risk_scoring_v2_enabled', '1');
}

$fixture = v2_e2e_create_fixture();
$fixture_internal = $fixture['internal'];
$fixture_display = $fixture['display'];

v2_e2e_assert(risk_scoring_is_v2($fixture_internal), 'A1: fixture is V2');

require_once $root . '/includes/risk_dashboard_v2.php';
v2_e2e_assert(!risk_dashboard_v2_cache_enabled(), 'CACHE-01 dashboard cache bypass when v2 on');

$scores = get_risk_scores($fixture_display);
v2_e2e_assert(is_array($scores), 'A2: get_risk_scores returns payload');
v2_e2e_assert(($scores['engine'] ?? '') === 'v2', 'A3: engine is v2');
v2_e2e_assert(empty($scores['policy']['using_stored_li']), 'A4: not using stored LI bypass');
v2_e2e_assert(($scores['inputs']['from_cache'] ?? true) === false, 'A5: not from cache');

v2_e2e_assert(abs((float) ($scores['inherent']['score'] ?? 0) - 20.0) < 0.01, 'B1: inherent score 20');
v2_e2e_assert(abs((float) ($scores['current']['score'] ?? 0) - 6.0) < 0.01, 'B2: current score 6');
v2_e2e_assert(abs((float) ($scores['target']['score'] ?? 0) - 12.0) < 0.01, 'B3: target score 12 (phase3 from L0)');
v2_e2e_assert(($scores['target']['source'] ?? '') === 'v2_target_phase3_planned', 'B4: phase3 target source');

$heatmap_current = risk_calculation_heatmap_leg_position($fixture_display, 'current', [
    'likelihood' => 5,
    'impact' => 5,
    'score' => 25.0,
]);
v2_e2e_assert(
    (int) $heatmap_current['likelihood'] === (int) ($scores['current']['L'] ?? 0),
    'HM-01 heatmap L from v2 engine'
);
v2_e2e_assert(
    (int) $heatmap_current['impact'] === (int) ($scores['current']['I'] ?? 0),
    'HM-02 heatmap I from v2 engine'
);
v2_e2e_assert(
    abs((float) $heatmap_current['score'] - (float) ($scores['current']['score'] ?? 0)) < 0.01,
    'HM-03 heatmap score from v2 engine'
);

require_once $root . '/includes/import/RiskModelEngine.php';
$import_preview = RiskModelEngine::computeRiskScoresV2Preview(20.0, null, null, [
    'likelihood' => 5,
    'impact' => 4,
    'ce_current_l' => 0.5,
    'ce_current_i' => 0.5,
    'ce_target_l' => 0.2,
    'ce_target_i' => 0.3,
]);
v2_e2e_assert(abs((float) ($import_preview['current_risk'] ?? 0) - 6.0) < 0.01, 'E1: import V2 preview current');
v2_e2e_assert(abs((float) ($import_preview['residual_risk'] ?? 0) - 12.0) < 0.01, 'E2: import V2 preview target');
v2_e2e_assert(
    abs((float) ($import_preview['current_risk'] ?? 0) - (float) ($scores['current']['score'] ?? 0)) < 0.01,
    'E3: import preview matches engine current'
);

$db = db_open();
$stmt = $db->prepare('UPDATE risk_scoring SET current_risk = 999 WHERE id = :id');
$stmt->bindValue(':id', $fixture_internal, PDO::PARAM_INT);
$stmt->execute();
db_close($db);

$scores_poison = get_risk_scores($fixture_display);
v2_e2e_assert(abs((float) ($scores_poison['current']['score'] ?? 0) - 6.0) < 0.01, 'C1: ignores poisoned current_risk column');

if (!function_exists('risk_version_submit_begin_scoring_contract')) {
    require_once $root . '/includes/risk_version_submit.php';
}
risk_version_submit_begin_scoring_contract();
$persist_ok = persist_risk_scores_v2($fixture_display);
risk_version_submit_end_scoring_contract();
v2_e2e_assert($persist_ok, 'C2: persist_risk_scores_v2 succeeds');
$row = v2_e2e_fetch_scoring_row($fixture_internal);
$target_stored = (float) ($row['target_risk'] ?? $row['residual_risk_new'] ?? 0);
v2_e2e_assert(abs((float) ($row['current_risk'] ?? 0) - 6.0) < 0.01, 'C2: persist writes current_risk=6');
v2_e2e_assert(abs($target_stored - 12.0) < 0.01, 'C3: persist writes target_risk=12');

v2_save_direct_exposure($fixture_internal, 0.0, 50.0);
$row_de = v2_e2e_fetch_scoring_row($fixture_internal);
v2_e2e_assert(abs((float) ($row_de['de_target'] ?? 0) - 0.5) < 0.01, 'D1: de_target persisted in DB');
$scores_de = get_risk_scores($fixture_display);
v2_e2e_assert(abs((float) ($scores_de['target']['I'] ?? 0) - 3.0) < 0.01, 'D1b: de_target does not change target I (Phase 3)');
v2_e2e_assert((float) ($scores_de['current']['I'] ?? 0) === 2.0, 'D2: de_current=0 leaves current I=2');
v2_e2e_assert(abs((float) ($scores_de['target']['score'] ?? 0) - 12.0) < 0.01, 'D3: target score unchanged by de_target');

if (risk_score_cache_schema_ready()) {
    $row_cache = v2_e2e_fetch_scoring_row($fixture_internal);
    v2_e2e_assert(
        ($row_cache['risk_score_version_tag'] ?? '') === risk_score_cache_version_tag(),
        'F1: persist writes version tag'
    );
    v2_e2e_assert(
        strlen((string) ($row_cache['risk_input_hash'] ?? '')) === 64,
        'F2: persist writes input hash'
    );
    v2_e2e_assert(
        strlen((string) ($row_cache['risk_output_hash'] ?? '')) === 64,
        'F2b: persist writes output hash'
    );
    v2_e2e_assert(
        !empty($row_cache['risk_score_payload']),
        'F2c: persist writes payload json'
    );

    // CACHE-TEST-3: same inputs → fingerprint stable
    $hash_stable_1 = (string) ($row_cache['risk_input_hash'] ?? '');
    $scores_stable = get_risk_scores($fixture_display);
    $row_stable = v2_e2e_fetch_scoring_row($fixture_internal);
    v2_e2e_assert(
        ($row_stable['risk_input_hash'] ?? '') === $hash_stable_1,
        'CACHE-TEST-3 same inputs keeps fingerprint'
    );

    // CACHE-HIT-TEST: second read hits payload cache (zero compute)
    // Clear per-request memoization so we exercise the DB payload cache.
    if (!function_exists('ce_guard_invalidate_memo')) {
        require_once $root . '/includes/ce_guard.php';
    }
    ce_guard_invalidate_memo('get_risk_scores', [$fixture_display, false]);
    ce_guard_invalidate_memo('get_risk_scores', [$fixture_internal, true]);
    $GLOBALS['__test_cache_trace'] = true;
    $GLOBALS['__test_compute_counter'] = 0;
    $s1 = get_risk_scores($fixture_display);
    $s2 = get_risk_scores($fixture_display);
    v2_e2e_assert(!empty($s2['policy']['from_cache']), 'CACHE-HIT-TEST policy.from_cache truthy');
    v2_e2e_assert($GLOBALS['__test_compute_counter'] === 0, 'CACHE-HIT-TEST zero compute on hit');
    if (empty($s2['policy']['from_cache'])) {
        $why = is_string($GLOBALS['__test_cache_trace'] ?? null) ? (string) $GLOBALS['__test_cache_trace'] : 'unknown';
        v2_e2e_assert(false, 'CACHE-HIT-TEST miss_reason=' . $why);
    }
    unset($GLOBALS['__test_cache_trace'], $GLOBALS['__test_cache_expected_input'], $GLOBALS['__test_cache_stored_input']);
    unset($GLOBALS['__test_compute_counter']);

    $hash_before = (string) ($row_cache['risk_input_hash'] ?? '');
    $db = db_open();
    $stmt = $db->prepare(
        'UPDATE risk_control_effectiveness
         SET effectiveness_likelihood = 0.8
         WHERE risk_id = :id AND status = \'current\' LIMIT 1'
    );
    $stmt->bindValue(':id', $fixture_internal, PDO::PARAM_INT);
    $stmt->execute();
    db_close($db);

    risk_calculation_invalidate_score_cache($fixture_display);

    if (!function_exists('risk_version_submit_begin_scoring_contract')) {
        require_once $root . '/includes/risk_version_submit.php';
    }
    risk_version_submit_begin_scoring_contract();
    $persist_mit = persist_risk_scores_v2($fixture_display);
    risk_version_submit_end_scoring_contract();
    v2_e2e_assert($persist_mit, 'F4a: persist after mitigation succeeds');

    $row_mit = v2_e2e_fetch_scoring_row($fixture_internal);
    $scores_mit = get_risk_scores($fixture_display);
    v2_e2e_assert(
        ($row_mit['risk_input_hash'] ?? '') !== $hash_before,
        'F3: mitigation change invalidates hash'
    );
    // NOTE: risk_input_hash() recomputes fingerprint from DB, so equality depends on
    // DB reflecting the same state used to persist. Compare against post-persist recompute.
    $expected_hash = risk_input_hash($fixture_internal);
    v2_e2e_assert(
        hash_equals($expected_hash, strtolower((string) ($row_mit['risk_input_hash'] ?? ''))),
        'F4: persisted hash matches live input fingerprint'
    );

    // CACHE-TEST-1: change DE in a way that changes snapped target score → expect fingerprint invalidation
    // Force target impact close to snap boundary by adjusting planned control impact effectiveness.
    $db = db_open();
    $stmt = $db->prepare(
        "UPDATE risk_control_effectiveness
         SET effectiveness_impact = 0.2
         WHERE risk_id = :id AND status = 'planned' LIMIT 1"
    );
    $stmt->bindValue(':id', $fixture_internal, PDO::PARAM_INT);
    $stmt->execute();
    db_close($db);

    // Phase 3: de_target is still in the input fingerprint (cache invalidates) but must not affect Target CE/score.
    v2_save_direct_exposure($fixture_internal, 0.0, 0.0);
    risk_calculation_invalidate_score_cache($fixture_display);
    risk_version_submit_begin_scoring_contract();
    $persist_de0 = persist_risk_scores_v2($fixture_display);
    risk_version_submit_end_scoring_contract();
    v2_e2e_assert($persist_de0, 'CACHE-TEST-1a persist baseline de_target=0');
    $row_de0 = v2_e2e_fetch_scoring_row($fixture_internal);
    $hash_before_de = (string) ($row_de0['risk_input_hash'] ?? '');

    v2_save_direct_exposure($fixture_internal, 0.0, 10.0);
    risk_calculation_invalidate_score_cache($fixture_display);
    $GLOBALS['__test_compute_counter'] = 0;
    risk_version_submit_begin_scoring_contract();
    $persist_de = persist_risk_scores_v2($fixture_display);
    risk_version_submit_end_scoring_contract();
    v2_e2e_assert($persist_de, 'CACHE-TEST-1 persist after DE change succeeds');
    $row_de2 = v2_e2e_fetch_scoring_row($fixture_internal);
    v2_e2e_assert(
        ($row_de2['risk_input_hash'] ?? '') !== $hash_before_de,
        'CACHE-TEST-1 DE change invalidates fingerprint'
    );
    v2_e2e_assert($GLOBALS['__test_compute_counter'] > 0, 'CACHE-MISS-TEST recompute executed');
    unset($GLOBALS['__test_compute_counter']);

    v2_set_risk_calculation_version($fixture_internal, false, false);
    $row_v1 = v2_e2e_fetch_scoring_row($fixture_internal);
    v2_e2e_assert(
        ($row_v1['risk_score_version_tag'] ?? null) === null
        && ($row_v1['risk_input_hash'] ?? null) === null,
        'F5: v1 switch clears cache meta'
    );
    v2_set_risk_calculation_version($fixture_internal, true, true);
}

v2_e2e_cleanup($fixture_internal);

if (function_exists('update_or_insert_setting') && $prev_v2_flag !== '') {
    update_or_insert_setting('risk_scoring_v2_enabled', $prev_v2_flag);
}

if (function_exists('risk_version_submit_flush_or_fail')) {
    require_once $root . '/includes/risk_version_submit.php';
    if (risk_version_submit_has_pending_queue()) {
        risk_version_submit_flush_or_fail();
    }
}

if ($failures > 0) {
    fwrite(STDERR, "risk_ssot_v2_e2e_test: {$failures} failure(s)\n");
    exit(1);
}

echo "risk_ssot_v2_e2e_test: all passed\n";

function v2_e2e_fetch_scoring_row(int $internal): array
{
    $db = db_open();
    $stmt = $db->prepare('SELECT * FROM risk_scoring WHERE id = :id LIMIT 1');
    $stmt->bindValue(':id', $internal, PDO::PARAM_INT);
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
    db_close($db);

    return $row;
}
