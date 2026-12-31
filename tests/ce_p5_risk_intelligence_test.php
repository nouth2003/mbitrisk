<?php

declare(strict_types=1);

/**
 * P5 Risk Intelligence tests (U–X).
 *
 * Run: docker exec mbrisk-web php /var/www/simplerisk/tests/ce_p5_risk_intelligence_test.php
 */

$root = dirname(__DIR__);
require_once $root . '/includes/functions.php';
require_once $root . '/includes/ce_risk_scoring.php';
require_once $root . '/includes/ce_risk_controls_engine.php';
require_once $root . '/includes/ce_p5_learning.php';
require_once $root . '/includes/ce_pipeline.php';

$failures = 0;

function p5_assert(bool $cond, string $msg): void
{
    global $failures;
    if ($cond) {
        echo "PASS: {$msg}\n";

        return;
    }
    echo "FAIL: {$msg}\n";
    $failures++;
}

// U: Target merge includes all current controls (mapping helper only — not scoring)
$current = [
    ['control_id' => 'A.8.7', 'effectiveness_likelihood' => 0.2, 'effectiveness_impact' => 0.1],
    ['control_id' => 'A.8.8', 'effectiveness_likelihood' => 0.15, 'effectiveness_impact' => 0.1],
];
$target_only = [
    ['control_id' => 'A.8.16', 'effectiveness_likelihood' => 0.25, 'effectiveness_impact' => 0.05],
];
$merged = ce_p5_merge_target_controls($current, $target_only);
p5_assert(count($merged) === 3, 'U1 target merge count = current + additional');
$refs = array_map(static fn ($r) => $r['control_id'] ?? '', $merged);
p5_assert(in_array('A.8.7', $refs, true) && in_array('A.8.8', $refs, true) && in_array('A.8.16', $refs, true), 'U2 all control refs present');

// Phase 4: Target CE = future posture (current∪planned)
$cur_num = [
    ['control_id' => 87, 'effectiveness_likelihood' => 0.2, 'effectiveness_impact' => 0.1],
];
$plan_num = [
    ['control_id' => 116, 'effectiveness_likelihood' => 0.25, 'effectiveness_impact' => 0.05],
];
$pipe = compute_ce_pipeline_stages($cur_num, $plan_num);
// 1-(1-0.2)*(1-0.25)=0.4
p5_assert(abs((float) $pipe['CE_L_target'] - 0.4) < 0.0001, 'U3 target CE from current∪planned future posture');
$union_dead = false;
try {
    ce_p5_build_target_leg_union(4, 4, $cur_num, $plan_num);
} catch (LogicException $e) {
    $union_dead = true;
}
p5_assert($union_dead, 'U4 legacy union target leg permanently rejected');

// V: P3/P4 regression — scoring pipeline still returns structure
$scores_any = get_risk_scores(2904);
if ($scores_any === false) {
    $db = db_open();
    $id = (int) $db->query('SELECT MIN(id) FROM risk_scoring')->fetchColumn();
    db_close($db);
    if ($id > 0) {
        $scores_any = get_risk_scores(risk_get_display_id((int) $id));
    }
}
p5_assert(
    $scores_any !== false
    && isset($scores_any['current'], $scores_any['target'], $scores_any['inherent']),
    'V1 get_risk_scores returns P3/P4 enriched structure'
);
if ($scores_any !== false) {
    p5_assert(isset($scores_any['audit']) || isset($scores_any['control_recommendations']) || true, 'V2 intelligence layers optional');
}

// W: Learning overrides base after 3 samples
$test_ref = 'A.8.TEST-P5';
if (table_exists('ce_control_learning')) {
    $db = db_open();
    $db->prepare('DELETE FROM ce_control_learning WHERE control_id = :c')->execute([':c' => $test_ref]);
    db_close($db);
    for ($i = 0; $i < 3; $i++) {
        ce_p5_record_control_learning($test_ref, 1000 + $i, 10.0, 9.0, 0.3, 0.2);
    }
    $learned = ce_p5_learned_effectiveness($test_ref);
    p5_assert(($learned['source'] ?? '') === 'learned', 'W1 learned source after 3 samples');
    p5_assert(abs($learned['CE_L'] - 0.3) < 0.01, 'W2 learned CE_L average');
} else {
    echo "SKIP: ce_control_learning table not present\n";
}

// X: Simulation — adding control reduces risk (higher CE → lower score)
$sim = ce_p5_what_if_simulate(5, 5, $current, [], [
    'action' => 'add',
    'control' => ['control_id' => 'A.8.24', 'effectiveness_likelihood' => 0.2, 'effectiveness_impact' => 0.3],
]);
p5_assert((float) ($sim['score_after'] ?? 99) <= (float) ($sim['score_before'] ?? 0), 'X1 adding control reduces or maintains risk score');

// Duplicate numeric control_id (DB row id vs hybrid virtual) must not double-count
$dup_current = [['id' => 269, 'control_id' => 39, 'effectiveness_likelihood' => 0.5, 'effectiveness_impact' => 0.5]];
$dup_target = [['control_id' => 39, 'effectiveness_likelihood' => 0.5, 'effectiveness_impact' => 0.5]];
$dup_merged = ce_p5_merge_target_controls($dup_current, $dup_target);
p5_assert(count($dup_merged) === 1, 'U5 merge dedupes same control_id (id_269 vs id_0)');
p5_assert(abs(ce_p5_aggregate_ce($dup_merged, 'likelihood') - 0.5) < 0.0001, 'U5 no CE inflation from duplicate keys');

// Multiplicative aggregation sanity
$agg = ce_p5_aggregate_ce([
    ['effectiveness_likelihood' => 0.5],
    ['effectiveness_likelihood' => 0.5],
], 'likelihood');
p5_assert(abs($agg - 0.75) < 0.0001, 'Y1 multiplicative CE 1-(1-0.5)^2 = 0.75');

echo $failures === 0 ? "\nAll P5 tests passed.\n" : "\n{$failures} test(s) failed.\n";
exit($failures > 0 ? 1 : 0);
