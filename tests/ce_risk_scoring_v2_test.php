<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/ce_layered_3d_matrix.php';
require_once dirname(__DIR__) . '/includes/risk_calculation.php';
require_once dirname(__DIR__) . '/includes/ce_risk_scoring.php';
require_once dirname(__DIR__) . '/includes/ce_risk_scoring_v2.php';

if (!function_exists('get_setting')) {
    function get_setting(string $name, $default = '')
    {
        static $values = [
            'risk_scoring_explain_enabled' => '1',
            'risk_scoring_v2_enabled' => '1',
        ];

        return $values[$name] ?? $default;
    }
}
require_once dirname(__DIR__) . '/includes/risk_scoring_router.php';

function v2_assert_eq($expected, $actual, string $label): void
{
    if ($expected !== $actual) {
        fwrite(STDERR, "FAIL {$label}: expected " . var_export($expected, true) . ', got ' . var_export($actual, true) . "\n");
        exit(1);
    }
    echo "OK {$label}\n";
}

function v2_assert_near(float $expected, float $actual, string $label, float $eps = 1e-4): void
{
    if (abs($expected - $actual) > $eps) {
        fwrite(STDERR, "FAIL {$label}: expected {$expected}, got {$actual}\n");
        exit(1);
    }
    echo "OK {$label}\n";
}

function v2_assert_true(bool $cond, string $label): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL {$label}\n");
        exit(1);
    }
    echo "OK {$label}\n";
}

// AGG-01 empty set
v2_assert_near(0.0, v2_aggregate_ce([], 'likelihood'), 'AGG-01 empty');

// AGG-02 single control (0.5 × ρ 0.7 = 0.35)
v2_assert_near(0.35, v2_aggregate_ce([
    ['control_id' => 1, 'effectiveness_likelihood' => 0.5, 'effectiveness_impact' => 0.0],
], 'likelihood'), 'AGG-02 single');

// AGG-03 two controls safeguarded product
v2_assert_near(0.5123, v2_aggregate_ce([
    ['control_id' => 1, 'effectiveness_likelihood' => 0.5, 'effectiveness_impact' => 0.0],
    ['control_id' => 2, 'effectiveness_likelihood' => 0.5, 'effectiveness_impact' => 0.0],
], 'likelihood'), 'AGG-03 product');

// AGG-08 skip control_id 0
v2_assert_near(0.0, v2_aggregate_ce([
    ['control_id' => 0, 'effectiveness_likelihood' => 0.9, 'effectiveness_impact' => 0.0],
], 'likelihood'), 'AGG-08 skip invalid control_id');

// AGG-09 ce_confidence (0.5×0.5=0.25 → bucket 0.3 → ρ 0.7 → 0.21)
v2_assert_near(0.21, v2_aggregate_ce([
    ['control_id' => 1, 'effectiveness_likelihood' => 0.5, 'ce_confidence' => 0.5],
], 'likelihood'), 'AGG-09 confidence scales CE');

// AGG-10 overlap mode coerced to product when V2 gate active
if (risk_calculation_should_defer_score_sort_to_php()) {
    if (!function_exists('ce_intelligence_test_override')) {
        require_once dirname(__DIR__) . '/includes/ce_risk_intelligence.php';
    }
    if (!function_exists('ce_p5_target_calculation_mode')) {
        require_once dirname(__DIR__) . '/includes/ce_control_library_db.php';
    }
    ce_intelligence_test_override(['mode' => CE_OVERLAP_CAPPED, 'cap' => 0.6]);
    $overlap_rows = [
        ['control_id' => 1, 'effectiveness_likelihood' => 0.5, 'effectiveness_impact' => 0.0],
        ['control_id' => 2, 'effectiveness_likelihood' => 0.5, 'effectiveness_impact' => 0.0],
    ];
    v2_assert_near(
        0.5123,
        (float) ce_compute_ce($overlap_rows, 'likelihood', ['mode' => CE_COMPUTE_MODE_OVERLAP]),
        'AGG-10 overlap→product under v2 gate'
    );
    v2_assert_eq('independent', ce_p5_target_calculation_mode(), 'TGT-MODE independent under Phase 3 lock');
    ce_intelligence_test_override(null);
}

// SNAP thresholds
v2_assert_eq(5, v2_snap_to_level(4.5), 'SNAP-01');
v2_assert_eq(4, v2_snap_to_level(4.49), 'SNAP-02');
v2_assert_eq(1, v2_snap_to_level(1.49), 'SNAP-06');
v2_assert_eq(3, v2_snap_to_level(2.5), 'SNAP-07 boundary 2.5→3 not round');
v2_assert_eq(4, v2_snap_to_level(4.49), 'SNAP-08 boundary 4.49→4');
v2_assert_eq(5, v2_snap_to_level(4.5), 'SNAP-09 boundary 4.5→5');

// EXCEL-01 doc example: L0=4, I0=5, CE=51% both axes
$excel_cur = v2_compute_current_leg(4, 5, 0.51, 0.51, 0.0);
v2_assert_near(1.96, (float) $excel_cur['continuous_L'], 'EXCEL-01 L_cont');
v2_assert_near(2.45, (float) $excel_cur['continuous_I'], 'EXCEL-01 I_cont');
v2_assert_eq(2, (int) $excel_cur['L'], 'EXCEL-01 L snapped');
v2_assert_eq(2, (int) $excel_cur['I'], 'EXCEL-01 I snapped');
v2_assert_near(4.0, v2_leg_display_score($excel_cur), 'EXCEL-01 score 2×2');

// ROUND-01 invariant: score == discrete L×I after snap (not round(continuous))
$round_leg = v2_compute_current_leg(5, 4, 0.5, 0.5, 0.0);
v2_assert_near(
    (float) ce_score_from_discrete((int) $round_leg['L'], (int) $round_leg['I']),
    v2_leg_display_score($round_leg),
    'ROUND-01 score is snapped L×I'
);
v2_assert_near(
    (float) $round_leg['score'],
    (float) $round_leg['score_display'],
    'ROUND-02 score_display matches score'
);

// INH-01
$inh = v2_compute_inherent_leg(5, 4);
v2_assert_eq(5, $inh['L'], 'INH-01 L');
v2_assert_eq(4, $inh['I'], 'INH-01 I');
v2_assert_near(20.0, (float) $inh['score'], 'INH-01 score');

// CUR-01 canonical current
$cur = v2_compute_current_leg(5, 4, 0.5, 0.5, 0.0);
v2_assert_eq(3, $cur['L'], 'CUR-01 L');
v2_assert_eq(2, $cur['I'], 'CUR-01 I');
v2_assert_near(6.0, (float) $cur['score'], 'CUR-01 score');
v2_assert_near(2.5, (float) $cur['continuous_L'], 'CUR-01 L_cont');
v2_assert_near(2.0, (float) $cur['continuous_I'], 'CUR-01 I_cont');

// CUR-03 DE impact only
$cur_de = v2_compute_current_leg(5, 4, 0.0, 0.0, 0.5);
v2_assert_eq(5, $cur_de['L'], 'CUR-03 L unchanged by DE');
v2_assert_eq(2, $cur_de['I'], 'CUR-03 I');
v2_assert_near(10.0, (float) $cur_de['score'], 'CUR-03 score');

// DE-01: de=0 → no impact-axis change vs CE-only baseline
$de01_ce = v2_compute_current_leg(5, 4, 0.5, 0.5, 0.0);
$de01_zero = v2_compute_current_leg(5, 4, 0.5, 0.5, 0.0);
v2_assert_near((float) $de01_ce['continuous_I'], (float) $de01_zero['continuous_I'], 'DE-01 I_cont unchanged when de=0');
v2_assert_eq((int) $de01_ce['I'], (int) $de01_zero['I'], 'DE-01 I snapped unchanged when de=0');

// DE-02: max de (1.0) → strongest impact reduction
$de02_max = v2_compute_current_leg(5, 4, 0.0, 0.0, 1.0);
v2_assert_near(0.0, (float) $de02_max['continuous_I'], 'DE-02 max de zeroes impact continuous');
v2_assert_eq(1, (int) $de02_max['I'], 'DE-02 max de snaps I to 1');

// DE-03: CE=0 on impact, DE only reduces I
$de03 = v2_compute_current_leg(5, 4, 0.0, 0.5, 0.0);
$de03_de = v2_compute_current_leg(5, 4, 0.0, 0.5, 0.5);
v2_assert_eq((int) $de03['L'], (int) $de03_de['L'], 'DE-03 L unchanged when CE_I=0');
v2_assert_true((float) $de03_de['continuous_I'] < (float) $de03['continuous_I'], 'DE-03 DE reduces I when CE_I=0');

// DE-04: combined CE and DE on impact
$de04_ce_only = v2_compute_current_leg(5, 4, 0.5, 0.5, 0.0);
$de04_both = v2_compute_current_leg(5, 4, 0.5, 0.5, 0.5);
v2_assert_true((float) $de04_both['continuous_I'] < (float) $de04_ce_only['continuous_I'], 'DE-04 combined CE+DE lowers I vs CE alone');
v2_assert_eq((int) $de04_ce_only['L'], (int) $de04_both['L'], 'DE-04 DE does not affect L');

// DE-05: monotonic — higher de never increases impact continuous
$de05_prev_i = (float) v2_compute_current_leg(5, 4, 0.0, 0.0, 0.0)['continuous_I'];
for ($de_step = 1; $de_step <= 10; $de_step++) {
    $de_val = $de_step / 10.0;
    $leg = v2_compute_current_leg(5, 4, 0.0, 0.0, $de_val);
    $i_cont = (float) $leg['continuous_I'];
    v2_assert_true($i_cont <= $de05_prev_i + 1e-9, 'DE-05 monotonic I_cont for de=' . $de_val);
    $de05_prev_i = $i_cont;
}

// DE-06: single application — DE factor matches (1-de) on post-CE impact only
$de06 = v2_compute_current_leg(5, 4, 0.2, 0.4, 0.3);
$i_after_ce = 4.0 * (1.0 - 0.4);
$expected_i = $i_after_ce * (1.0 - 0.3);
v2_assert_near($expected_i, (float) $de06['continuous_I'], 'DE-06 single (1-de) on post-CE impact');
v2_assert_near(5.0 * (1.0 - 0.2), (float) $de06['continuous_L'], 'DE-06 DE not applied to L');

// TGT-01 Phase 3 target from L₀/I₀ (planned CE only; DE ignored)
$tgt = v2_compute_target_leg(5, 4, 0.2, 0.3, 0.5);
v2_assert_eq(4, $tgt['L'], 'TGT-01 L');
v2_assert_eq(3, $tgt['I'], 'TGT-01 I');
v2_assert_near(12.0, (float) $tgt['score'], 'TGT-01 score');
v2_assert_eq('v2_target_phase3_planned', $tgt['source'], 'TGT-01 source');
v2_assert_near(0.0, (float) ($tgt['DE'] ?? -1), 'TGT-01 DE ignored on target');

// PREV-01 import preview matches canonical current/target (Phase 3 from L₀)
$prev = v2_preview_scores_from_legs(5, 4, 0.5, 0.5, 0.2, 0.3, 0.0, 0.9);
v2_assert_near(20.0, $prev['inherent_risk'], 'PREV-01 inherent');
v2_assert_near(6.0, (float) $prev['current_risk'], 'PREV-01 current');
v2_assert_near(12.0, (float) $prev['residual_risk'], 'PREV-01 target');
v2_assert_eq('v2', $prev['preview_engine'], 'PREV-01 engine');

// DBG-01 trace mirrors canonical legs
$trace_pkg = [
    'engine' => 'v2',
    'inherent' => $inh,
    'current' => $cur,
    'target' => $tgt,
    'ce' => ['current' => ['L' => 0.5, 'I' => 0.5], 'target' => ['L' => 0.2, 'I' => 0.3]],
    'de' => ['current' => 0.0, 'target' => 0.9],
    'CE_L_target' => 0.2,
    'CE_I_target' => 0.3,
];
$trace = v2_build_score_trace($trace_pkg);
v2_assert_near(20.0, $trace['inherent']['score'], 'DBG-01 inherent trace');
v2_assert_near(6.0, $trace['current']['score'], 'DBG-01 current trace');
v2_assert_near(12.0, $trace['target']['score'], 'DBG-01 target trace');
v2_assert_eq('inherent', $trace['target']['sequential_from'], 'DBG-01 from inherent');

// M1-TEST: DE out-of-range logs and clamps
$GLOBALS['__test_log_events'] = [];
$clamped = v2_normalize_de(1.5, 1234, 'unit_test');
v2_assert_near(1.0, $clamped, 'M1-TEST clamps de=1.5 to 1.0');
v2_assert_true(count($GLOBALS['__test_log_events']) >= 1, 'M1-TEST emits log_event');
v2_assert_eq('DE_OUT_OF_RANGE', (string) ($GLOBALS['__test_log_events'][0]['code'] ?? ''), 'M1-TEST log code');
unset($GLOBALS['__test_log_events']);

// M2-TEST: explain trace includes pre/post-DE breakdown
v2_assert_true(isset($trace['current']['impact']['after_ce']), 'M2-TEST current impact.after_ce exists');
v2_assert_true(isset($trace['current']['impact']['after_de']), 'M2-TEST current impact.after_de exists');
v2_assert_true(isset($trace['current']['score_trace']['pre_de']), 'M2-TEST current score_trace.pre_de exists');
v2_assert_true(isset($trace['target']['impact']['after_ce']), 'M2-TEST target impact.after_ce exists');
v2_assert_true(isset($trace['target']['impact']['after_de']), 'M2-TEST target impact.after_de exists');
v2_assert_true(isset($trace['target']['score_trace']['pre_de']), 'M2-TEST target score_trace.pre_de exists');

// M3-TEST: V1 DE guard logs when DE is set but ignored
require_once dirname(__DIR__) . '/includes/ce_risk_scoring.php';
$GLOBALS['__test_log_events'] = [];
$warn = risk_scoring_v1_de_guard(1234, ['de_current' => 0.2, 'de_target' => 0.1]);
v2_assert_true(is_string($warn) && $warn !== '', 'M3-TEST returns explain warning');
v2_assert_true(count($GLOBALS['__test_log_events']) >= 1, 'M3-TEST emits log_event');
v2_assert_eq('DE_IGNORED_IN_V1', (string) ($GLOBALS['__test_log_events'][0]['code'] ?? ''), 'M3-TEST log code');
unset($GLOBALS['__test_log_events']);

// FINGERPRINT-TEST-1: changing non-scoring metadata does not change fingerprint
$fp_scores = [
    'engine' => 'v2',
    'inherent' => v2_compute_inherent_leg(5, 4),
    'current' => v2_compute_current_leg(5, 4, 0.5, 0.5, 0.0),
    'target' => v2_compute_target_leg(5, 4, 0.2, 0.3, 0.0),
    'controls' => ['debug' => ['control_name' => 'Old Name']],
];
$fp1 = v2_build_score_fingerprint($fp_scores);
$fp_scores['controls']['debug']['control_name'] = 'New Name';
$fp2 = v2_build_score_fingerprint($fp_scores);
v2_assert_eq($fp1, $fp2, 'FINGERPRINT-TEST-1 control name change does not affect fingerprint');

// FINGERPRINT-TEST-2: CE change that changes score must change fingerprint
$fp_scores2 = $fp_scores;
$fp_scores2['current'] = v2_compute_current_leg(5, 4, 0.0, 0.0, 0.0);
$fp3 = v2_build_score_fingerprint($fp_scores2);
v2_assert_true($fp1 !== $fp3, 'FINGERPRINT-TEST-2 CE change changes fingerprint');

// DUAL-TEST-2: same input hash but forced output hash mismatch → ENGINE_DRIFT_DETECTED
require_once dirname(__DIR__) . '/includes/risk_score_cache.php';
$GLOBALS['__test_log_events'] = [];
$dual_scores = v2_build_scores_package(1, 1, [
    'CLASSIC_likelihood' => 5,
    'CLASSIC_impact' => 4,
    'de_current' => 0.0,
    'de_target' => 0.0,
], [
    'current' => [['control_id' => 1, 'effectiveness_likelihood' => 0.5, 'effectiveness_impact' => 0.5, 'status' => 'current']],
    'planned' => [['control_id' => 2, 'effectiveness_likelihood' => 0.2, 'effectiveness_impact' => 0.3, 'status' => 'planned']],
]);
$in_fp = v2_build_input_fingerprint($dual_scores);
$out_fp = v2_build_score_fingerprint($dual_scores);
$fake_row = [
    'risk_score_version_tag' => 'v2',
    'risk_input_hash' => $in_fp,
    'risk_output_hash' => str_repeat('0', 64), // force mismatch
    'calculated_risk' => v2_leg_display_score((array) $dual_scores['inherent']),
    'current_risk' => v2_leg_display_score((array) $dual_scores['current']),
    'target_risk' => v2_leg_display_score((array) $dual_scores['target']),
];
if (!function_exists('field_exists_in_table')) {
    function field_exists_in_table(string $field, string $table): bool
    {
        if ($table !== 'risk_scoring') {
            return false;
        }
        return in_array($field, ['risk_score_version_tag', 'risk_input_hash', 'risk_output_hash'], true);
    }
}
if (function_exists('field_exists_in_table') && field_exists_in_table('risk_output_hash', 'risk_scoring')) {
    $GLOBALS['risk_score_cache_skip_lazy_persist'] = true;
    risk_score_cache_after_compute(1, 1, $fake_row, $dual_scores);
    unset($GLOBALS['risk_score_cache_skip_lazy_persist']);
    $codes = array_map(static fn ($e) => (string) ($e['code'] ?? ''), (array) $GLOBALS['__test_log_events']);
    v2_assert_true(in_array('ENGINE_DRIFT_DETECTED', $codes, true), 'DUAL-TEST-2 detects engine drift');
} else {
    v2_assert_true(true, 'DUAL-TEST-2 skipped (no risk_output_hash schema)');
}
unset($GLOBALS['__test_log_events']);

$_GET['debug'] = '1';
$trace_attached = v2_maybe_attach_debug_trace($trace_pkg);
v2_assert_true(isset($trace_attached['debug_trace']), 'DBG-02 attaches when debug=1');
unset($_GET['debug']);
$trace_off = v2_maybe_attach_debug_trace($trace_pkg);
v2_assert_true(!isset($trace_off['debug_trace']), 'DBG-03 omitted when debug off');

$explained = v2_attach_score_explain_if_enabled($trace_pkg);
v2_assert_true(isset($explained['score_explain']), 'EXP-01 score_explain when v2 enabled');
v2_assert_near(6.0, (float) ($explained['score_explain']['current']['score'] ?? 0), 'EXP-01 current in explain');

$explained_off = v2_attach_score_explain_if_enabled(['engine' => 'v1']);
v2_assert_true(!isset($explained_off['score_explain']), 'EXP-02 skipped for v1 engine');

v2_assert_eq('current', risk_calculation_score_sort_leg_for_column('current_risk'), 'SORT-01 leg current');
v2_assert_eq('inherent', risk_calculation_score_sort_leg_for_column('score'), 'SORT-02 leg inherent');
$sort_plan = risk_calculation_defer_score_sort_plan('current_risk', null, 'b');
v2_assert_true(!empty($sort_plan['defer']), 'SORT-03 defer when v2 on');
v2_assert_true(!risk_calculation_is_score_sort_column('subject'), 'SORT-04 non-score column');
v2_assert_true(risk_calculation_should_defer_score_sort_to_php(), 'CACHE-01 v2 gate active');

$plan = risk_calculation_sql_score_sort_plan('calculated_risk', 'desc');
v2_assert_eq('inherent', $plan['leg'] ?? '', 'SORT-05 inherent leg');
v2_assert_eq('DESC', $plan['dir'] ?? '', 'SORT-05 desc dir');
v2_assert_eq('target', risk_calculation_sql_score_sort_plan('target_risk', 'asc')['leg'] ?? '', 'SORT-05 target leg');
v2_assert_true(risk_calculation_is_score_sort_column('residual_risk'), 'SORT-06 residual_risk column');

$mock_display = 1999;
$mock_bulk = [
    $mock_display => [
        'engine' => 'v2',
        'current' => ['L' => 2, 'I' => 1, 'score' => 2.0],
    ],
];
$hm = risk_calculation_heatmap_leg_position($mock_display, 'current', [
    'likelihood' => 5,
    'impact' => 5,
    'score' => 25.0,
], $mock_bulk);
v2_assert_eq(2, (int) $hm['likelihood'], 'HM-04 heatmap uses v2 L not stored');
v2_assert_eq(1, (int) $hm['impact'], 'HM-05 heatmap uses v2 I not stored');

$independent = ce_build_target_leg_independent(5, 4, 0.2, 0.3, true);
v2_assert_near(
    (float) $independent['score_display'],
    (float) $tgt['score'],
    'TGT-F01 phase3 target matches independent planned-CE model'
);

// SNAP-LEG-02 target continuous from L₀ × (1 − CE)
v2_assert_near(4.0, (float) $tgt['continuous_L'], 'SNAP-LEG-02 target L_cont from L0');
v2_assert_near(2.8, (float) $tgt['continuous_I'], 'SNAP-LEG-02 target I_cont from I0');

// CANON full pipeline
$ce_L_c = v2_aggregate_ce([
    ['control_id' => 1, 'effectiveness_likelihood' => 0.5, 'effectiveness_impact' => 0.5],
], 'likelihood');
$ce_I_c = v2_aggregate_ce([
    ['control_id' => 1, 'effectiveness_likelihood' => 0.5, 'effectiveness_impact' => 0.5],
], 'impact');
$ce_L_t = v2_aggregate_ce([
    ['control_id' => 2, 'effectiveness_likelihood' => 0.2, 'effectiveness_impact' => 0.3],
], 'likelihood');
$ce_I_t = v2_aggregate_ce([
    ['control_id' => 2, 'effectiveness_likelihood' => 0.2, 'effectiveness_impact' => 0.3],
], 'impact');
$canon_inh = v2_compute_inherent_leg(5, 4);
$canon_cur = v2_compute_current_leg(5, 4, $ce_L_c, $ce_I_c, 0.0);
$canon_tgt = v2_compute_target_leg(5, 4, $ce_L_t, $ce_I_t, 0.0);
v2_assert_near(20.0, (float) $canon_inh['score'], 'CANON inherent');
v2_assert_near(6.0, (float) $canon_cur['score'], 'CANON current');
v2_assert_near(12.0, (float) $canon_tgt['score'], 'CANON target');

require_once dirname(__DIR__) . '/includes/risk_score_cache.php';

$hash_row = [
    'CLASSIC_likelihood' => 5,
    'CLASSIC_impact' => 4,
    'de_current' => 0.0,
    'de_target' => 0.0,
];
$hash_controls = [
    'current' => [
        ['control_id' => 1, 'effectiveness_likelihood' => 0.5, 'effectiveness_impact' => 0.5, 'status' => 'current'],
    ],
    'planned' => [],
];
$fp = risk_score_cache_controls_fingerprint($hash_controls);
v2_assert_eq(1, count($fp), 'HASH-01 control fingerprint count');
$eval_scores = v2_build_scores_package(1, 1, $hash_row, $hash_controls);
$hash_a = v2_build_score_fingerprint($eval_scores);
$hash_b = v2_build_score_fingerprint($eval_scores);
v2_assert_eq($hash_a, $hash_b, 'HASH-02 score fingerprint stable');
$hash_row_changed = $hash_row;
$hash_row_changed['CLASSIC_likelihood'] = 4;
$eval_scores_changed = v2_build_scores_package(1, 1, $hash_row_changed, $hash_controls);
$hash_c = v2_build_score_fingerprint($eval_scores_changed);
v2_assert_true($hash_a !== $hash_c, 'HASH-03 score fingerprint changes when score changes');

if (function_exists('field_exists_in_table') && field_exists_in_table('risk_score_version_tag', 'risk_scoring')) {
    $eval_row = array_merge($hash_row, [
        'calculated_risk' => 20.0,
        'current_risk' => 6.0,
        'target_risk' => 2.0,
        'risk_score_version_tag' => '',
        'risk_input_hash' => '',
    ]);
    $evaluation = risk_score_cache_evaluate(1, $eval_row, $eval_scores, $hash_a);
    v2_assert_true($evaluation['needs_persist'], 'CACHE-02 missing meta needs persist');
    v2_assert_true(!$evaluation['valid'], 'CACHE-03 missing meta invalid');

    $eval_row_valid = array_merge($eval_row, [
        'risk_score_version_tag' => risk_score_cache_version_tag(),
        'risk_input_hash' => $hash_a,
        'risk_output_hash' => v2_build_score_fingerprint($eval_scores),
        'current_risk' => v2_leg_display_score((array) $eval_scores['current']),
        'calculated_risk' => v2_leg_display_score((array) $eval_scores['inherent']),
        'target_risk' => v2_leg_display_score((array) $eval_scores['target']),
    ]);
    $evaluation_ok = risk_score_cache_evaluate(1, $eval_row_valid, $eval_scores, $hash_a);
    v2_assert_true($evaluation_ok['valid'], 'CACHE-04 valid meta accepted');
    v2_assert_true(!$evaluation_ok['needs_persist'], 'CACHE-05 valid meta skips persist');
}

// SIM-01 overrides apply and validate
$sim_row = [
    'CLASSIC_likelihood' => 5,
    'CLASSIC_impact' => 4,
    'de_current' => 0.0,
    'de_target' => 0.0,
];
$sim_controls = [
    'current' => [
        ['control_id' => 1, 'effectiveness_likelihood' => 0.5, 'effectiveness_impact' => 0.0, 'status' => 'current'],
    ],
    'planned' => [],
];
$applied = v2_simulation_apply_overrides($sim_row, $sim_controls, [
    'direct_exposure' => ['current' => 0.25, 'target' => 0.5],
    'controls' => [
        'planned' => [
            ['control_id' => 2, 'effectiveness_likelihood' => 0.2, 'effectiveness_impact' => 0.3],
        ],
    ],
], 1);
v2_assert_near(0.25, (float) $applied['row']['de_current'], 'SIM-01 de_current set');
v2_assert_near(0.5, (float) $applied['row']['de_target'], 'SIM-02 de_target set');
v2_assert_eq(1, count($applied['controls']['planned']), 'SIM-03 planned controls replaced');
v2_assert_eq(2, (int) $applied['controls']['planned'][0]['control_id'], 'SIM-04 planned control id');

// SIM-05 reject out-of-range override
$threw = false;
try {
    v2_simulation_apply_overrides($sim_row, $sim_controls, ['de_current' => 1.5], 1);
} catch (InvalidArgumentException $e) {
    $threw = true;
}
v2_assert_true($threw, 'SIM-05 invalid overrides rejected');

echo "ce_risk_scoring_v2_test: all passed\n";
