<?php

declare(strict_types=1);

/**
 * Unit tests for CE aggregation safeguards (cap, dampening, correlation, jumps).
 */

require_once dirname(__DIR__) . '/includes/ce_scale.php';
require_once dirname(__DIR__) . '/includes/ce_aggregation_safeguards.php';
require_once dirname(__DIR__) . '/includes/ce_aggregation.php';
require_once dirname(__DIR__) . '/includes/event_log.php';

function assert_true(bool $cond, string $label): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL {$label}\n");
        exit(1);
    }
    echo "OK {$label}\n";
}

function assert_near(float $a, float $b, string $label, float $eps = 1e-6): void
{
    if (abs($a - $b) > $eps) {
        fwrite(STDERR, "FAIL {$label} (got {$a}, expected {$b})\n");
        exit(1);
    }
    echo "OK {$label}\n";
}

/**
 * @param array<int, float> $normalized
 * @return array<int, array<string, mixed>>
 */
function entries_from_normalized(array $normalized): array
{
    $out = [];
    foreach ($normalized as $i => $ce) {
        $out[] = [
            'control_id' => $i + 1,
            'CE_i_input' => $ce,
            'CE_i_normalized' => $ce,
        ];
    }

    return $out;
}

// ── 1. Overestimation control ───────────────────────────────────────────────
$four = entries_from_normalized([0.7, 0.7, 0.7, 0.7]);
$r4 = ce_aggregate_product_safeguarded($four, ['skip_bucket_jump_log' => true]);
assert_true((float) $r4['CE_total'] <= 0.95, 'overestimation: CE_total ≤ 0.95');
assert_true((float) $r4['CE_total_capped'] <= (float) $r4['CE_TOTAL_CAP'], 'overestimation: capped ≤ CAP');
assert_true((float) $r4['CE_total_raw'] + 1e-12 >= (float) $r4['CE_total_capped'], 'overestimation: raw ≥ capped');

// Force a high raw total and verify hard cap binds.
$high = ce_aggregate_product_safeguarded(
    entries_from_normalized([0.9, 0.9, 0.9, 0.9, 0.9]),
    [
        'CORRELATION_FACTOR' => 1.0,
        'DAMPENING_ALPHA' => 0.0,
        'CE_TOTAL_CAP' => 0.95,
        'skip_bucket_jump_log' => true,
    ]
);
assert_true((float) $high['CE_total_raw'] > 0.95, 'cap scenario: raw exceeds 0.95 without dampening');
assert_near((float) $high['CE_total'], 0.95, 'cap scenario: CE_total clipped to 0.95');

// ── 2. Control explosion / dampening stabilizes ─────────────────────────────
$ten = entries_from_normalized(array_fill(0, 10, 0.7));
$r10 = ce_aggregate_product_safeguarded($ten, ['skip_bucket_jump_log' => true]);
$r10_undamped = ce_aggregate_product_safeguarded($ten, [
    'CORRELATION_FACTOR' => 1.0,
    'DAMPENING_ALPHA' => 0.0,
    'CE_TOTAL_CAP' => 1.0,
    'skip_bucket_jump_log' => true,
]);
assert_true((float) $r10['CE_total'] < 1.0, 'explosion: CE_total does not reach 1');
assert_true((bool) $r10['dampening_applied'] === true, 'explosion: dampening_applied');
assert_true(
    (float) $r10['CE_total'] < (float) $r10_undamped['CE_total_raw'],
    'explosion: dampened+ρ total < undamped raw'
);
assert_true((int) $r10['applied_controls_count'] === 10, 'explosion: all 10 controls applied (soft)');

// Soft dampening keeps growth bounded vs undamped product at ρ=1.
$r3 = ce_aggregate_product_safeguarded(entries_from_normalized([0.7, 0.7, 0.7]), ['skip_bucket_jump_log' => true]);
assert_true((float) $r10['CE_total'] < 0.95, 'explosion: 10×0.7 stays under production cap band');
assert_true(
    (float) $r10['CE_total'] - (float) $r3['CE_total'] < 0.25,
    'explosion: marginal gain from 3→10 controls is bounded'
);

// ── 3. Correlation impact ρ=1 vs ρ=0.7 ──────────────────────────────────────
$base = entries_from_normalized([0.7, 0.5, 0.3]);
$rho1 = ce_aggregate_product_safeguarded($base, [
    'CORRELATION_FACTOR' => 1.0,
    'DAMPENING_ALPHA' => 0.0,
    'CE_TOTAL_CAP' => 1.0,
    'skip_bucket_jump_log' => true,
]);
$rho07 = ce_aggregate_product_safeguarded($base, [
    'CORRELATION_FACTOR' => 0.7,
    'DAMPENING_ALPHA' => 0.0,
    'CE_TOTAL_CAP' => 1.0,
    'skip_bucket_jump_log' => true,
]);
assert_true((float) $rho07['CE_total'] < (float) $rho1['CE_total'], 'correlation: ρ=0.7 < ρ=1');
assert_near((float) $rho07['correlation_factor'], 0.7, 'correlation: factor reported');
// Manual check: adjusted = 0.7×CE → 0.49, 0.35, 0.21
$manual = 1.0 - (1.0 - 0.49) * (1.0 - 0.35) * (1.0 - 0.21);
assert_near((float) $rho07['CE_total_raw'], $manual, 'correlation: product on ρ-scaled CE');

// ── 4. Bucket jump logging ──────────────────────────────────────────────────
$GLOBALS['__test_log_events'] = [];
// Ceiling: 0.51 → 0.7 (delta 0.19 ≥ 0.15) should log
ce_sanitize_ce_i(0.51);
$jump_codes = array_column($GLOBALS['__test_log_events'], 'code');
assert_true(in_array('CE_BUCKET_JUMP', $jump_codes, true), 'bucket jump: 0.51→0.7 logs CE_BUCKET_JUMP');

$GLOBALS['__test_log_events'] = [];
// Ceiling: 0.69 → 0.7 (delta 0.01 < 0.15) should NOT log
ce_sanitize_ce_i(0.69);
$jump_codes = array_column($GLOBALS['__test_log_events'], 'code');
assert_true(!in_array('CE_BUCKET_JUMP', $jump_codes, true), 'bucket jump: 0.69→0.7 does not log');

$GLOBALS['__test_log_events'] = [];
// Boundary pair near 0.5/0.7 ceiling edge (document discontinuity)
ce_sanitize_ce_i(0.59); // → 0.7, delta 0.11 < 0.15 — no log under ceiling
ce_sanitize_ce_i(0.61); // → 0.7, delta 0.09 < 0.15 — no log
// Explicit large jump at 0.31 → 0.5
ce_sanitize_ce_i(0.31);
assert_true(
    in_array('CE_BUCKET_JUMP', array_column($GLOBALS['__test_log_events'], 'code'), true),
    'bucket jump: 0.31→0.5 logs CE_BUCKET_JUMP'
);
unset($GLOBALS['__test_log_events']);

// ── 5. Determinism ──────────────────────────────────────────────────────────
$a = ce_aggregate_product_safeguarded($four, ['skip_bucket_jump_log' => true]);
$b = ce_aggregate_product_safeguarded($four, ['skip_bucket_jump_log' => true]);
assert_near((float) $a['CE_total'], (float) $b['CE_total'], 'determinism: same inputs → same CE_total');
assert_true(
    json_encode($a['details']) === json_encode($b['details']),
    'determinism: details identical'
);

// Pipeline order: correlation then dampening (ρ applied before weight)
$ordered = ce_aggregate_product_safeguarded(entries_from_normalized([0.9, 0.5]), [
    'CORRELATION_FACTOR' => 0.7,
    'DAMPENING_ALPHA' => 0.5,
    'skip_bucket_jump_log' => true,
]);
assert_near((float) $ordered['details'][0]['CE_i_adjusted'], 0.9 * 0.7, 'order: top adjusted = ρ×0.9');
assert_near((float) $ordered['details'][0]['weight'], 1.0, 'order: rank-1 weight = 1');
assert_true((float) $ordered['details'][1]['weight'] < 1.0, 'order: rank-2 weight < 1');

// Optional API fields present
foreach (['CE_total_raw', 'CE_total_capped', 'applied_controls_count', 'correlation_factor', 'dampening_applied'] as $field) {
    assert_true(array_key_exists($field, $ordered), "api field present: {$field}");
}

// Integration: product_combine_detailed exposes meta
$ctrl = [
    ['control_id' => 1, 'effectiveness_likelihood' => 0.7],
    ['control_id' => 2, 'effectiveness_likelihood' => 0.7],
    ['control_id' => 3, 'effectiveness_likelihood' => 0.7],
    ['control_id' => 4, 'effectiveness_likelihood' => 0.7],
];
$det = ce_aggregation_product_combine_detailed($ctrl, 'likelihood');
assert_true((float) $det['CE_total'] <= 0.95, 'integration: combine_detailed ≤ 0.95');
assert_true((int) $det['applied_controls_count'] === 4, 'integration: applied_controls_count=4');

echo "All CE aggregation safeguards tests passed.\n";
