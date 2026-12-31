<?php

declare(strict_types=1);

/**
 * Unit tests for CE_i sanitize + ceiling scale mapping (multiplicative aggregation).
 */

require_once dirname(__DIR__) . '/includes/ce_scale.php';
require_once dirname(__DIR__) . '/includes/ce_aggregation.php';
require_once dirname(__DIR__) . '/includes/ce_pipeline.php';

function assert_true(bool $cond, string $label): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL {$label}\n");
        exit(1);
    }
    echo "OK {$label}\n";
}

function assert_near(float $a, float $b, string $label, float $eps = 1e-9): void
{
    if (abs($a - $b) > $eps) {
        fwrite(STDERR, "FAIL {$label} (got {$a}, expected {$b})\n");
        exit(1);
    }
    echo "OK {$label}\n";
}

function assert_map($input, float $sanitized, float $normalized, string $label_key, string $case): void
{
    $r = ce_sanitize_ce_i($input);
    assert_near((float) $r['CE_i_sanitized'], $sanitized, "{$case}: sanitized");
    assert_near((float) $r['CE_i_normalized'], $normalized, "{$case}: normalized");
    assert_true($r['CE_i_label'] === $label_key, "{$case}: label {$label_key}");
    assert_true((float) $r['CE_i_normalized'] < 1.0, "{$case}: never maps to 1.0");
}

// ── Example from spec ───────────────────────────────────────────────────────
assert_map(0.62, 0.62, 0.7, 'CEScaleLevel4Label', 'example 0.62');

// ── Edge cases (Step 5) ─────────────────────────────────────────────────────
assert_map(0.0, 0.01, 0.1, 'CEScaleLevel1Label', 'CE_i = 0');
assert_map(1.0, 0.99, 0.9, 'CEScaleLevel5Label', 'CE_i = 1');
assert_map(null, 0.1, 0.1, 'CEScaleLevel1Label', 'CE_i = null');
assert_map('', 0.1, 0.1, 'CEScaleLevel1Label', 'CE_i = empty');
assert_map('not-a-number', 0.1, 0.1, 'CEScaleLevel1Label', 'CE_i = invalid');

// ── Boundary / ceiling buckets ──────────────────────────────────────────────
assert_map(0.01, 0.01, 0.1, 'CEScaleLevel1Label', 'ε lower bound');
assert_map(0.10, 0.10, 0.1, 'CEScaleLevel1Label', 'exact 0.1 → level 1');
assert_map(0.1000001, 0.1000001, 0.3, 'CEScaleLevel2Label', 'just above 0.1 → ceiling 0.3');
assert_map(0.30, 0.30, 0.3, 'CEScaleLevel2Label', 'exact 0.3 → level 2');
assert_map(0.3000001, 0.3000001, 0.5, 'CEScaleLevel3Label', 'just above 0.3 → ceiling 0.5');
assert_map(0.50, 0.50, 0.5, 'CEScaleLevel3Label', 'exact 0.5 → level 3');
assert_map(0.5000001, 0.5000001, 0.7, 'CEScaleLevel4Label', 'just above 0.5 → ceiling 0.7');
assert_map(0.70, 0.70, 0.7, 'CEScaleLevel4Label', 'exact 0.7 → level 4');
assert_map(0.7000001, 0.7000001, 0.9, 'CEScaleLevel5Label', 'just above 0.7 → ceiling 0.9');
assert_map(0.99, 0.99, 0.9, 'CEScaleLevel5Label', 'ε upper bound');
assert_map(0.95, 0.95, 0.9, 'CEScaleLevel5Label', '≥0.95 extreme high');
assert_map(0.05, 0.05, 0.1, 'CEScaleLevel1Label', '≤0.05 extreme low');

// Ceiling (not nearest): 0.11 must NOT round down to 0.1
assert_map(0.11, 0.11, 0.3, 'CEScaleLevel2Label', 'ceiling not nearest for 0.11');
assert_map(0.51, 0.51, 0.7, 'CEScaleLevel4Label', 'ceiling not nearest for 0.51');

// ── Convenience helper ──────────────────────────────────────────────────────
assert_near(ce_sanitize_ce_i_normalized(0.62), 0.7, 'normalized helper');

// ── Product aggregation with safeguards (ρ=0.7, dampening, cap) ─────────────
require_once dirname(__DIR__) . '/includes/ce_aggregation_safeguards.php';

$perfect = [
    ['control_id' => 1, 'effectiveness_likelihood' => 1.0, 'effectiveness_impact' => 1.0],
];
$total_perfect = ce_aggregation_product_combine($perfect, 'likelihood');
assert_true($total_perfect > 0.0 && $total_perfect < 1.0, 'CE_i=1: CE_total neither 0 nor 1');
// normalized 0.9 × ρ 0.7 = 0.63
assert_near($total_perfect, 0.63, 'CE_i=1 maps to 0.9 then ρ→0.63');

$zero = [
    ['control_id' => 1, 'effectiveness_likelihood' => 0.0, 'effectiveness_impact' => 0.0],
];
$total_zero = ce_aggregation_product_combine($zero, 'likelihood');
// normalized 0.1 × ρ 0.7 = 0.07
assert_near($total_zero, 0.07, 'CE_i=0 maps to 0.1 then ρ→0.07');

$c1 = ['control_id' => 1, 'effectiveness_likelihood' => 0.5, 'effectiveness_impact' => 0.5];
$c2 = ['control_id' => 2, 'effectiveness_likelihood' => 0.5, 'effectiveness_impact' => 0.5];
$two = ce_aggregation_product_combine([$c1, $c2], 'likelihood');
assert_true($two > 0.0 && $two < 0.75, 'two 0.5: safeguards lower vs naive 0.75');
assert_true($two <= 0.95, 'two 0.5: under CE_TOTAL_CAP');

$pipeline = ce_pipeline_aggregate_axis($perfect, 'likelihood', false, CE_PIPELINE_STAGE_CURRENT);
assert_true((float) $pipeline['CE'] < 1.0, 'pipeline: CE_total does not collapse to 1 via CE_i=1');
assert_true((float) $pipeline['CE'] > 0.0, 'pipeline: CE_total does not collapse to 0');
assert_near((float) $pipeline['CE'], 0.63, 'pipeline: CE_i=1 → 0.63 after ρ');
assert_true(isset($pipeline['CE_total_raw'], $pipeline['correlation_factor']), 'pipeline: optional meta fields');

$mixed = [
    ['control_id' => 1, 'effectiveness_likelihood' => 1.0],
    ['control_id' => 2, 'effectiveness_likelihood' => 0.5],
];
$mixed_total = ce_aggregation_product_combine($mixed, 'likelihood');
assert_true($mixed_total < 1.0, 'mixed: CE_total does not collapse to 1.0');
assert_true($mixed_total <= 0.95, 'mixed: CE_total ≤ CAP');

echo "All CE_i sanitize / aggregation tests passed.\n";
