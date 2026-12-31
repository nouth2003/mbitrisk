<?php

declare(strict_types=1);

/**
 * CE incremental product engine — correctness and stress tests.
 *
 * Run:
 *   php tests/ce_incremental_engine_test.php
 *   docker exec mbrisk-web php /var/www/simplerisk/tests/ce_incremental_engine_test.php
 */

require_once dirname(__DIR__) . '/includes/functions.php';
require_once dirname(__DIR__) . '/includes/ce_incremental.php';
require_once dirname(__DIR__) . '/includes/ce_risk_scoring.php';

function cie_assert(bool $cond, string $label): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }
    fwrite(STDOUT, "OK: {$label}\n");
}

function cie_assert_float(float $expected, float $actual, string $label, float $eps = 1e-4): void
{
    cie_assert(abs($expected - $actual) <= $eps, "{$label} (expected {$expected}, got {$actual})");
}

/**
 * Reference full product CE from OCE pairs.
 *
 * @param list<array{l: float, i: float}> $controls
 * @return array{product_l: float, product_i: float, ce_l: float, ce_i: float, count: int}
 */
function cie_full_from_controls(array $controls): array
{
    $p_l = 1.0;
    $p_i = 1.0;
    foreach ($controls as $c) {
        $l = max(0.0, min(1.0, (float) $c['l']));
        $i = max(0.0, min(1.0, (float) $c['i']));
        $p_l *= (1.0 - $l);
        $p_i *= (1.0 - $i);
    }

    return [
        'product_l' => $p_l,
        'product_i' => $p_i,
        'ce_l' => 1.0 - $p_l,
        'ce_i' => 1.0 - $p_i,
        'count' => count($controls),
    ];
}

/**
 * In-memory O(1) product step matching ce_incremental_update math.
 *
 * @param list<array{l: float, i: float}> $controls mutated in place
 */
function cie_apply_mutation(
    array &$controls,
    ?float $old_l,
    ?float $old_i,
    float $new_l,
    float $new_i
): array {
    $state = cie_full_from_controls($controls);
    $p_l = $state['product_l'];
    $p_i = $state['product_i'];

    if ($old_l !== null) {
        $p_l = ce_incremental_safe_divide($p_l, 1.0 - max(0.0, min(1.0, $old_l)));
    }
    if ($old_i !== null) {
        $p_i = ce_incremental_safe_divide($p_i, 1.0 - max(0.0, min(1.0, $old_i)));
    }

    $p_l *= (1.0 - max(0.0, min(1.0, $new_l)));
    $p_i *= (1.0 - max(0.0, min(1.0, $new_i)));
    $p_l = ce_incremental_clamp_product($p_l);
    $p_i = ce_incremental_clamp_product($p_i);

    if ($old_l === null && $old_i === null) {
        $controls[] = ['l' => $new_l, 'i' => $new_i];
    } elseif ($new_l <= 1e-9 && $new_i <= 1e-9 && ($old_l !== null || $old_i !== null)) {
        foreach ($controls as $idx => $c) {
            if (abs($c['l'] - (float) $old_l) < 1e-9 && abs($c['i'] - (float) $old_i) < 1e-9) {
                array_splice($controls, $idx, 1);
                break;
            }
        }
    } else {
        foreach ($controls as &$c) {
            if (abs($c['l'] - (float) $old_l) < 1e-9 && abs($c['i'] - (float) $old_i) < 1e-9) {
                $c['l'] = $new_l;
                $c['i'] = $new_i;
                break;
            }
        }
        unset($c);
    }

    return ['ce_l' => 1.0 - $p_l, 'ce_i' => 1.0 - $p_i];
}

// ---------------------------------------------------------------------------
// Pure math
// ---------------------------------------------------------------------------

cie_assert_float(1.0, ce_incremental_safe_divide(0.5, 0.0), 'safe_divide near-zero denominator fallback');
cie_assert_float(2.0, ce_incremental_safe_divide(1.0, 0.5), 'safe_divide normal');
cie_assert_float(0.0, ce_incremental_clamp_product(-0.1), 'clamp product lower');
cie_assert_float(1.0, ce_incremental_clamp_product(1.5), 'clamp product upper');

$controls = [];
$step = cie_apply_mutation($controls, null, null, 0.3, 0.4);
$full = cie_full_from_controls($controls);
cie_assert_float($full['ce_l'], $step['ce_l'], 'single add matches full recompute L');
cie_assert_float($full['ce_i'], $step['ce_i'], 'single add matches full recompute I');

$step2 = cie_apply_mutation($controls, 0.3, 0.4, 0.5, 0.6);
$full2 = cie_full_from_controls($controls);
cie_assert_float($full2['ce_l'], $step2['ce_l'], 'replace matches full recompute L');
cie_assert_float($full2['ce_i'], $step2['ce_i'], 'replace matches full recompute I');

$controls3 = [['l' => 0.2, 'i' => 0.3], ['l' => 0.4, 'i' => 0.5]];
$del = cie_apply_mutation($controls3, 0.2, 0.3, 0.0, 0.0);
$full3 = cie_full_from_controls($controls3);
cie_assert_float($full3['ce_l'], $del['ce_l'], 'delete matches full recompute L');
cie_assert_float($full3['ce_i'], $del['ce_i'], 'delete matches full recompute I');
cie_assert(count($controls3) === 1, 'delete reduces control count');

// 100+ controls stress
$many = [];
for ($n = 0; $n < 120; $n++) {
    $l = fmod($n * 0.017, 0.85);
    $i = fmod($n * 0.023, 0.85);
    cie_apply_mutation($many, null, null, $l, $i);
}
$full_many = cie_full_from_controls($many);
cie_assert(count($many) === 120, '120 controls accumulated');
cie_assert($full_many['ce_l'] >= 0.0 && $full_many['ce_l'] <= 1.0, '120-control CE L in range');
cie_assert($full_many['ce_i'] >= 0.0 && $full_many['ce_i'] <= 1.0, '120-control CE I in range');

// Random mutation sequence
mt_srand(42);
$rand_controls = [];
for ($t = 0; $t < 200; $t++) {
    if ($rand_controls === [] || mt_rand(0, 2) === 0) {
        cie_apply_mutation($rand_controls, null, null, mt_rand(0, 80) / 100.0, mt_rand(0, 80) / 100.0);
    } elseif (mt_rand(0, 1) === 0) {
        $idx = mt_rand(0, count($rand_controls) - 1);
        $old = $rand_controls[$idx];
        cie_apply_mutation($rand_controls, $old['l'], $old['i'], mt_rand(0, 90) / 100.0, mt_rand(0, 90) / 100.0);
    } else {
        $idx = mt_rand(0, count($rand_controls) - 1);
        $old = $rand_controls[$idx];
        cie_apply_mutation($rand_controls, $old['l'], $old['i'], 0.0, 0.0);
    }
}
$full_rand = cie_full_from_controls($rand_controls);
cie_assert(count($rand_controls) === $full_rand['count'], 'random sequence count consistent');
cie_assert($full_rand['ce_l'] >= 0.0 && $full_rand['ce_l'] <= 1.0, 'random sequence CE L bounded');

cie_assert(function_exists('ce_incremental_update'), 'ce_incremental_update exists');
cie_assert(function_exists('ce_full_recompute'), 'ce_full_recompute exists');
cie_assert(function_exists('ce_incremental_detect_drift'), 'ce_incremental_detect_drift exists');

// ---------------------------------------------------------------------------
// DB integration (optional)
// ---------------------------------------------------------------------------

if (ce_incremental_schema_ready()) {
    $GLOBALS['ce_incremental_force'] = true;
    cie_assert(ce_incremental_enabled() || !function_exists('control_lifecycle_enabled'), 'incremental enabled when schema ready (or lifecycle off)');

    // Pick any real internal risk id from risk_scoring
    $db = db_open();
    $test_internal = (int) $db->query('SELECT id FROM risk_scoring ORDER BY id ASC LIMIT 1')->fetchColumn();
    db_close($db);

    if ($test_internal > 0) {
        cie_assert(ce_full_recompute($test_internal, true), 'full recompute succeeds for test risk');
        cie_assert(!ce_incremental_detect_drift($test_internal, true), 'no drift immediately after full recompute');

        $before = ce_get_scoring_row($test_internal);
        if ($before !== null) {
            $full = ce_compute_full($test_internal);
            cie_assert_float($full['ce_l'], 1.0 - (float) ($before['product_l'] ?? 1.0), 'stored product_l matches full CE L', 1e-3);
        }
    } else {
        fwrite(STDOUT, "SKIP: no risks in DB\n");
    }
} else {
    fwrite(STDOUT, "SKIP: product_l/product_i/control_count not migrated (run upgrade 20260744-001)\n");
}

fwrite(STDOUT, "All CE incremental engine tests passed.\n");
