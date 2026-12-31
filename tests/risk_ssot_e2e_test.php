<?php

declare(strict_types=1);

/**
 * Phase 1 SSOT end-to-end lifecycle tests.
 *
 * Maps fractional L/I from the spec to the discrete 1–5 grid (Phase 1):
 *   0.7 → 4, 0.5 → 3, 0.3 → 2, 0.9 → 5
 *
 * Run:
 *   docker exec mbrisk-web php /var/www/simplerisk/tests/risk_ssot_e2e_test.php
 */

if (!defined('IN_SIMPLERISK')) {
    define('IN_SIMPLERISK', true);
}

$root = dirname(__DIR__);
require_once $root . '/includes/config.php';
require_once $root . '/includes/functions.php';
require_once $root . '/includes/risk_calculation.php';
require_once $root . '/includes/ce_risk_scoring.php';
require_once $root . '/includes/risk_li_audit.php';
require_once $root . '/includes/risk_import_mode.php';
require_once $root . '/includes/import/TransformationEngine.php';

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}
$_SESSION['uid'] = 1;
$_SESSION['user'] = 'ssot_e2e_test';

$failures = 0;
$fixture_internal = 0;
$fixture_display = 0;
$fixture_subject = '';

function ssot_e2e_assert(bool $cond, string $label): void
{
    global $failures;
    if ($cond) {
        echo "OK: {$label}\n";

        return;
    }
    echo "FAIL: {$label}\n";
    $failures++;
}

function ssot_e2e_frac_to_discrete(float $fraction): int
{
    return max(1, min(5, (int) round($fraction * 5)));
}

function ssot_e2e_expected_score(int $l, int $i): float
{
    return (float) calculateRisk($l, $i);
}

/**
 * @param array{
 *   classic_l: int,
 *   classic_i: int,
 *   current_l: int,
 *   current_i: int,
 *   target_l: int,
 *   target_i: int
 * } $legs
 * @return array{internal: int, display: int, subject: string}
 */
function ssot_e2e_create_fixture(array $legs): array
{
    $db = db_open();
    $subject = 'SSOT E2E ' . bin2hex(random_bytes(6));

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

    if (field_exists_in_table('risk_mode', 'risks')) {
        $risk_cols[] = 'risk_mode';
        $risk_vals[':risk_mode'] = RISK_MODE_RISK_BASED;
    }
    if (field_exists_in_table('calculation_method', 'risks')) {
        $risk_cols[] = 'calculation_method';
        $risk_vals[':calculation_method'] = RISK_CALC_METHOD_LI_BASED;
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
        CLASSIC_likelihood, CLASSIC_impact,
        current_likelihood, current_impact,
        target_likelihood, target_impact
    ) VALUES (
        :id, 1, 0,
        :classic_l, :classic_i,
        :current_l, :current_i,
        :target_l, :target_i
    )';
    $stmt = $db->prepare($scoring_sql);
    $stmt->bindValue(':id', $internal, PDO::PARAM_INT);
    foreach (['classic_l', 'classic_i', 'current_l', 'current_i', 'target_l', 'target_i'] as $key) {
        $stmt->bindValue(':' . $key, $legs[$key], PDO::PARAM_INT);
    }
    $stmt->execute();
    db_close($db);

    $display = risk_get_display_id((int) $internal);
    ssot_e2e_purge_version_lock($internal);
    risk_calculation_refresh_after_li_update($display);

    return ['internal' => $internal, 'display' => $display, 'subject' => $subject];
}

function ssot_e2e_fetch_scoring_row(int $internal): array
{
    $db = db_open();
    $stmt = $db->prepare('SELECT * FROM risk_scoring WHERE id = :id LIMIT 1');
    $stmt->bindValue(':id', $internal, PDO::PARAM_INT);
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
    db_close($db);

    return $row;
}

function ssot_e2e_fetch_risks_cache(int $internal): array
{
    if (!field_exists_in_table('current_risk_cached', 'risks')) {
        return [];
    }
    $db = db_open();
    $stmt = $db->prepare(
        'SELECT current_risk_cached, target_risk_cached, score_last_calculated_at, risk_calculation_version
         FROM risks WHERE id = :id LIMIT 1'
    );
    $stmt->bindValue(':id', $internal, PDO::PARAM_INT);
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
    db_close($db);

    return $row;
}

function ssot_e2e_purge_version_lock(int $internal): void
{
    if ($internal <= 0 || !function_exists('risk_versions_schema_ready') || !risk_versions_schema_ready()) {
        return;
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

function ssot_e2e_sync_scores(int $internal): void
{
    $display = risk_get_display_id((int) $internal);
    ssot_e2e_purge_version_lock($internal);
    risk_calculation_refresh_after_li_update($display);
}

function ssot_e2e_update_scoring_legs(int $internal, array $patch): void
{
    $allowed = [
        'CLASSIC_likelihood', 'CLASSIC_impact',
        'current_likelihood', 'current_impact',
        'target_likelihood', 'target_impact',
    ];
    $sets = [];
    $params = [':id' => $internal];
    foreach ($patch as $col => $val) {
        if (!in_array($col, $allowed, true)) {
            continue;
        }
        $sets[] = "{$col} = :{$col}";
        $params[":{$col}"] = (int) $val;
    }
    if ($sets === []) {
        return;
    }
    $db = db_open();
    $stmt = $db->prepare('UPDATE risk_scoring SET ' . implode(', ', $sets) . ' WHERE id = :id');
    foreach ($params as $k => $v) {
        $stmt->bindValue($k, $v, $k === ':id' ? PDO::PARAM_INT : PDO::PARAM_INT);
    }
    $stmt->execute();
    db_close($db);
    ssot_e2e_sync_scores($internal);
}

function ssot_e2e_count_audit_rows(int $internal): int
{
    if (!risk_li_audit_schema_ready()) {
        return 0;
    }
    $db = db_open();
    $stmt = $db->prepare('SELECT COUNT(*) FROM risk_li_audit_log WHERE risk_id = :id');
    $stmt->bindValue(':id', $internal, PDO::PARAM_INT);
    $stmt->execute();
    $count = (int) $stmt->fetchColumn();
    db_close($db);

    return $count;
}

function ssot_e2e_cleanup(int $internal): void
{
    if ($internal <= 0) {
        return;
    }
    $db = db_open();
    if (function_exists('risk_versions_schema_ready') && risk_versions_schema_ready()) {
        $stmt = $db->prepare('DELETE FROM risk_versions WHERE risk_id = :id');
        $stmt->bindValue(':id', $internal, PDO::PARAM_INT);
        $stmt->execute();
        if (field_exists_in_table('current_version_id', 'risks')) {
            $stmt = $db->prepare('UPDATE risks SET current_version_id = NULL WHERE id = :id');
            $stmt->bindValue(':id', $internal, PDO::PARAM_INT);
            $stmt->execute();
        }
    }
    if (risk_li_audit_schema_ready()) {
        $stmt = $db->prepare('DELETE FROM risk_li_audit_log WHERE risk_id = :id');
        $stmt->bindValue(':id', $internal, PDO::PARAM_INT);
        $stmt->execute();
    }
    $stmt = $db->prepare('DELETE FROM risk_scoring WHERE id = :id');
    $stmt->bindValue(':id', $internal, PDO::PARAM_INT);
    $stmt->execute();
    $stmt = $db->prepare('DELETE FROM risks WHERE id = :id');
    $stmt->bindValue(':id', $internal, PDO::PARAM_INT);
    $stmt->execute();
    db_close($db);
}

function ssot_e2e_assert_scores_match_li(array $scores, array $legs, string $ctx): void
{
    $inh = ssot_e2e_expected_score($legs['classic_l'], $legs['classic_i']);
    $cur = ssot_e2e_expected_score($legs['current_l'], $legs['current_i']);
    $tgt = ssot_e2e_expected_score($legs['target_l'], $legs['target_i']);

    ssot_e2e_assert(
        abs((float) ($scores['inherent']['score'] ?? -1) - $inh) < 0.01,
        "{$ctx}: inherent = L×I ({$legs['classic_l']}×{$legs['classic_i']}={$inh})"
    );
    ssot_e2e_assert(
        abs((float) ($scores['current']['score'] ?? -1) - $cur) < 0.01,
        "{$ctx}: current = L×I ({$legs['current_l']}×{$legs['current_i']}={$cur})"
    );
    ssot_e2e_assert(
        abs((float) ($scores['target']['score'] ?? -1) - $tgt) < 0.01,
        "{$ctx}: target = L×I ({$legs['target_l']}×{$legs['target_i']}={$tgt})"
    );
    ssot_e2e_assert(
        ($scores['calculation_version'] ?? '') === RISK_CALCULATION_VERSION,
        "{$ctx}: calculation_version === " . RISK_CALCULATION_VERSION
    );
}

echo "=== Phase 1 SSOT E2E Tests ===\n\n";

// --- PART A: Risk creation ---
echo "--- PART A: Risk creation ---\n";

$legs_a = [
    'classic_l' => ssot_e2e_frac_to_discrete(0.7),
    'classic_i' => ssot_e2e_frac_to_discrete(0.5),
    'current_l' => ssot_e2e_frac_to_discrete(0.5),
    'current_i' => ssot_e2e_frac_to_discrete(0.5),
    'target_l' => ssot_e2e_frac_to_discrete(0.3),
    'target_i' => ssot_e2e_frac_to_discrete(0.3),
];

$fixture = ssot_e2e_create_fixture($legs_a);
$fixture_internal = $fixture['internal'];
$fixture_display = $fixture['display'];
$fixture_subject = $fixture['subject'];

register_shutdown_function(static function () use (&$fixture_internal): void {
    ssot_e2e_cleanup($fixture_internal);
});

$scoring_after_create = ssot_e2e_fetch_scoring_row($fixture_internal);
ssot_e2e_assert(
    (int) ($scoring_after_create['CLASSIC_likelihood'] ?? 0) === $legs_a['classic_l'],
    'A1: inherent likelihood persisted'
);
ssot_e2e_assert(
    risk_calculation_method_is_li_based($fixture_internal),
    'A1: risk marked LI_BASED'
);

$scores_a = get_risk_scores($fixture_display);
ssot_e2e_assert(is_array($scores_a), 'A2: get_risk_scores returns payload');
if (is_array($scores_a)) {
    ssot_e2e_assert_scores_match_li($scores_a, $legs_a, 'A2');
}

// --- PART B: Display / static SSOT wiring ---
echo "\n--- PART B: Display validation (static) ---\n";

$display_src = (string) file_get_contents($root . '/includes/display.php');
ssot_e2e_assert(strpos($display_src, 'calculate_risk_score(') === false, 'B1: display.php has no calculate_risk_score()');
ssot_e2e_assert(strpos($display_src, 'get_risk_scores(') !== false, 'B1: display.php uses get_risk_scores()');

$reporting_src = (string) file_get_contents($root . '/includes/reporting.php');
ssot_e2e_assert(
    strpos($reporting_src, 'risk_calculation_datatable_score_values') !== false,
    'B1: reporting.php uses SSOT datatable helpers'
);
ssot_e2e_assert(
    strpos($reporting_src, 'calculate_risk_score(') === false,
    'B1: reporting.php has no calculate_risk_score()'
);

$dynamic_report = (string) file_get_contents($root . '/reports/dynamic_risk_report.php');
ssot_e2e_assert(strpos($dynamic_report, 'reporting.php') !== false, 'B1: dynamic_risk_report.php delegates to reporting.php');

$risk_detail = get_risk_by_id($fixture_display);
ssot_e2e_assert($risk_detail !== [] && isset($risk_detail[0]), 'B1: get_risk_by_id returns row');
if ($risk_detail !== [] && isset($risk_detail[0])) {
    $expected_inh = ssot_e2e_expected_score($legs_a['classic_l'], $legs_a['classic_i']);
    ssot_e2e_assert(
        abs((float) ($risk_detail[0]['calculated_risk'] ?? 0) - $expected_inh) < 0.01,
        'B1: get_risk_by_id overlays SSOT inherent score'
    );
}

// --- PART C: L/I update + cache ---
echo "\n--- PART C: L/I update flow ---\n";

$legs_c = $legs_a;
$legs_c['current_l'] = ssot_e2e_frac_to_discrete(0.7);

ssot_e2e_update_scoring_legs($fixture_internal, ['current_likelihood' => $legs_c['current_l']]);

$db_row = ssot_e2e_fetch_scoring_row($fixture_internal);
ssot_e2e_assert(
    (int) ($db_row['current_likelihood'] ?? 0) === $legs_c['current_l'],
    'C2: current_likelihood persisted in risk_scoring'
);

$scores_c = get_risk_scores($fixture_display);
if (is_array($scores_c)) {
    $expected_cur = ssot_e2e_expected_score($legs_c['current_l'], $legs_c['current_i']);
    ssot_e2e_assert(
        abs((float) ($scores_c['current']['score'] ?? 0) - $expected_cur) < 0.01,
        "C2: current score after L update = {$legs_c['current_l']}×{$legs_c['current_i']}={$expected_cur}"
    );
}

$cache = ssot_e2e_fetch_risks_cache($fixture_internal);
if ($cache !== []) {
    ssot_e2e_assert(
        abs((float) ($cache['current_risk_cached'] ?? 0) - ssot_e2e_expected_score($legs_c['current_l'], $legs_c['current_i'])) < 0.01,
        'C3: current_risk_cached updated'
    );
    ssot_e2e_assert($cache['score_last_calculated_at'] !== null, 'C3: score_last_calculated_at set');
    ssot_e2e_assert(
        ($cache['risk_calculation_version'] ?? '') === RISK_CALCULATION_VERSION,
        'C3: risk_calculation_version updated'
    );

    $db = db_open();
    $stmt = $db->prepare('UPDATE risks SET current_risk_cached = 999 WHERE id = :id');
    $stmt->bindValue(':id', $fixture_internal, PDO::PARAM_INT);
    $stmt->execute();
    db_close($db);

    $scores_after_poison = get_risk_scores($fixture_display);
    ssot_e2e_assert(
        is_array($scores_after_poison)
        && abs((float) ($scores_after_poison['current']['score'] ?? 0) - ssot_e2e_expected_score($legs_c['current_l'], $legs_c['current_i'])) < 0.01,
        'C4: get_risk_scores ignores poisoned current_risk_cached'
    );
    ssot_e2e_assert(
        abs((float) ($scores_after_poison['current']['score'] ?? 0) - 999.0) > 0.01,
        'C4: SSOT score is not read from cache column'
    );
}

// update_risk_scoring classic path
$audit_before = ssot_e2e_count_audit_rows($fixture_internal);
update_risk_scoring(
    $fixture_display,
    1,
    $legs_c['classic_l'],
    $legs_c['classic_i'],
    'N', 'L', 'N', 'C', 'C', 'C', 'ND', 'ND', 'ND', 'ND', 'ND', 'ND', 'ND', 'ND',
    '10', '10', '10', '10', '10',
    '10', '10', '10', '10', '10', '10', '10', '10', '10', '10', '10', '10', '10', '10', '10', '10',
    '10'
);
$scores_after_update = get_risk_scores($fixture_display);
ssot_e2e_assert(is_array($scores_after_update), 'C: update_risk_scoring still yields SSOT scores');

// --- PART D: Version guard ---
echo "\n--- PART D: Versioning ---\n";

if (field_exists_in_table('risk_calculation_version', 'risks')) {
    $db = db_open();
    $stmt = $db->prepare("UPDATE risks SET risk_calculation_version = 'v0_legacy' WHERE id = :id");
    $stmt->bindValue(':id', $fixture_internal, PDO::PARAM_INT);
    $stmt->execute();
    db_close($db);

    ssot_e2e_purge_version_lock($fixture_internal);
    risk_calculation_version_guard($fixture_display);
    risk_calculation_refresh_after_li_update($fixture_display);

    $cache_d = ssot_e2e_fetch_risks_cache($fixture_internal);
    ssot_e2e_assert(
        ($cache_d['risk_calculation_version'] ?? '') === RISK_CALCULATION_VERSION,
        'D2: version mismatch refresh persists active version'
    );
}

// --- PART E: Audit trail ---
echo "\n--- PART E: Audit trail ---\n";

ssot_e2e_assert(risk_li_audit_schema_ready(), 'E: audit table exists');

$audit_before_e = ssot_e2e_count_audit_rows($fixture_internal);
$before_legs = risk_li_audit_fetch_legs($fixture_internal);
$new_classic_i = 5;
update_classic_score($fixture_display, (int) $before_legs['classic_likelihood'], $new_classic_i);
ssot_e2e_sync_scores($fixture_internal);

$audit_after_e = ssot_e2e_count_audit_rows($fixture_internal);
ssot_e2e_assert($audit_after_e > $audit_before_e, 'E1: audit row created on inherent L/I change');

$db = db_open();
$stmt = $db->prepare(
    'SELECT old_impact, new_impact FROM risk_li_audit_log WHERE risk_id = :id ORDER BY id DESC LIMIT 1'
);
$stmt->bindValue(':id', $fixture_internal, PDO::PARAM_INT);
$stmt->execute();
$last_audit = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
db_close($db);
ssot_e2e_assert(
    isset($last_audit['new_impact']) && (int) $last_audit['new_impact'] === $new_classic_i,
    'E2: audit log captures new inherent impact'
);
ssot_e2e_assert(
    (int) ($before_legs['classic_impact'] ?? 0) !== $new_classic_i,
    'E1: inherent impact actually changed in test setup'
);

$count_before_noop = ssot_e2e_count_audit_rows($fixture_internal);
risk_li_audit_log_write($fixture_internal, $legs_c['classic_l'], $new_classic_i, $legs_c['classic_l'], $new_classic_i, 1);
ssot_e2e_assert(
    ssot_e2e_count_audit_rows($fixture_internal) === $count_before_noop,
    'E3: no audit row when L/I unchanged'
);

// --- PART F: Import strip ---
echo "\n--- PART F: Import flow ---\n";

$import_row = [
    'likelihood' => 4,
    'impact' => 4,
    'calculated_risk' => 99,
    'residual_risk' => 88,
    'mitigation_percent' => 50,
    'current_likelihood' => 3,
    'current_impact' => 3,
    'target_likelihood' => 2,
    'target_impact' => 2,
];
$transform = TransformationEngine::transformRow($import_row, ['strict' => false]);
ssot_e2e_assert($transform['success'], 'F1: import transform succeeds');
$t = $transform['transformed'];
ssot_e2e_assert(!array_key_exists('calculated_risk', $t), 'F1: calculated_risk stripped');
ssot_e2e_assert(
    !array_key_exists('residual_risk', $t) && !array_key_exists('current_risk', $t),
    'F1: residual_risk/current_risk stripped'
);
ssot_e2e_assert(!array_key_exists('mitigation_percent', $t), 'F1: mitigation_percent stripped');
$warn_text = implode(' ', $transform['warnings'] ?? []);
ssot_e2e_assert(stripos($warn_text, 'calculated_risk') !== false, 'F1: strip warning logged');

$rejected = risk_calculation_strip_import_score_injection($import_row);
ssot_e2e_assert(in_array('calculated_risk', $rejected, true), 'F2: strip helper rejects score keys');

// --- PART G: Consistency ---
echo "\n--- PART G: Consistency check ---\n";

$stored_after = ssot_e2e_fetch_scoring_row($fixture_internal);
$ssot_g = risk_calculation_datatable_score_values(['id' => $fixture_display]);
$check_ok = compare_scores_consistency($fixture_display, [
    'inherent' => $stored_row['calculated_risk'] ?? null,
    'current' => $stored_row['current_risk'] ?? null,
    'target' => $stored_row['residual_risk_new'] ?? null,
]);
ssot_e2e_assert($check_ok['ok'], 'G1: DB stored scores consistent with SSOT after refresh');

$db = db_open();
$stmt = $db->prepare('UPDATE risk_scoring SET current_risk = 1 WHERE id = :id');
$stmt->bindValue(':id', $fixture_internal, PDO::PARAM_INT);
$stmt->execute();
db_close($db);

$check_bad = compare_scores_consistency($fixture_display, [
    'inherent' => $stored_after['calculated_risk'] ?? null,
    'current' => 1,
    'target' => $stored_after['residual_risk_new'] ?? null,
]);
ssot_e2e_assert(!$check_bad['ok'], 'G2: forced DB drift detected by compare_scores_consistency');

risk_calculation_refresh_after_li_update($fixture_display);

$_GET['debug'] = '1';
ob_start();
risk_calculation_maybe_log_consistency(
    array_merge(['id' => $fixture_display], $stored_after),
    $ssot_g,
    'e2e.test',
    true
);
ob_end_clean();
unset($_GET['debug']);
ssot_e2e_assert(function_exists('risk_calculation_maybe_log_consistency'), 'G: maybe_log_consistency callable');

// --- Edge cases ---
echo "\n--- Edge cases ---\n";

ssot_e2e_assert(
    risk_li_audit_log_write($fixture_internal, null, null, null, null, 1) === false,
    'Edge null L/I: audit write skipped safely'
);

$legs_extreme = [
    'classic_l' => 5,
    'classic_i' => 5,
    'current_l' => 5,
    'current_i' => 5,
    'target_l' => 5,
    'target_i' => 5,
];
$extreme = ssot_e2e_create_fixture($legs_extreme);
$scores_ext = get_risk_scores($extreme['display']);
if (is_array($scores_ext)) {
    ssot_e2e_assert((float) ($scores_ext['inherent']['score'] ?? 0) === 25.0, 'Edge extreme L=5,I=5 → score 25');
}
ssot_e2e_cleanup($extreme['internal']);

$legs_partial = $legs_c;
$legs_partial['current_l'] = 2;
ssot_e2e_update_scoring_legs($fixture_internal, ['current_likelihood' => 2]);
$scores_partial = get_risk_scores($fixture_display);
if (is_array($scores_partial)) {
    ssot_e2e_assert(
        (int) ($scores_partial['current']['I'] ?? 0) === $legs_c['current_i'],
        'Edge partial update: impact unchanged'
    );
    ssot_e2e_assert(
        abs((float) ($scores_partial['current']['score'] ?? 0) - ssot_e2e_expected_score(2, $legs_c['current_i'])) < 0.01,
        'Edge partial update: only likelihood changed'
    );
}

// --- PART H: CLI audit hint ---
echo "\n--- PART H: CLI audit (fixture scope) ---\n";

$stored_after = ssot_e2e_fetch_scoring_row($fixture_internal);
$final_check = compare_scores_consistency($fixture_display, [
    'inherent' => $stored_after['calculated_risk'] ?? null,
    'current' => $stored_after['current_risk'] ?? null,
    'target' => $stored_after['residual_risk_new'] ?? null,
]);
ssot_e2e_assert($final_check['ok'], 'H: fixture risk passes SSOT audit');

echo "\n";
if ($failures === 0) {
    echo "All Phase 1 SSOT E2E tests passed.\n";
    echo "Run full fleet audit: docker exec mbrisk-web php /var/www/simplerisk/scripts/risk_ssot_audit.php\n";
    exit(0);
}

echo "{$failures} Phase 1 SSOT E2E test(s) FAILED.\n";
exit(1);
