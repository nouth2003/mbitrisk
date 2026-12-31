<?php

declare(strict_types=1);

/**
 * P-Core — ce_compute_ce() adapter tests (Phase 4 Hardening).
 *
 * Run: docker exec mbrisk-web php /var/www/simplerisk/tests/ce_compute_ce_test.php
 */

require_once dirname(__DIR__) . '/includes/functions.php';
require_once dirname(__DIR__) . '/includes/ce_compute_ce.php';
require_once dirname(__DIR__) . '/includes/ce_pipeline.php';

function pcore_assert(bool $cond, string $label): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }
    fwrite(STDOUT, "OK: {$label}\n");
}

$controls = [
    ['control_id' => 1, 'effectiveness_likelihood' => 0.3, 'effectiveness_impact' => 0.0],
    ['control_id' => 2, 'effectiveness_likelihood' => 0.3, 'effectiveness_impact' => 0.0],
];

$ce_l = ce_compute_ce($controls, 'likelihood', ['mode' => 'product']);
// Safeguards: ρ=0.7 + soft dampening on discrete 0.3×2
pcore_assert(abs($ce_l - 0.3249) < 1e-4, 'product mode L uses safeguarded product');
pcore_assert($ce_l <= CE_COMPUTE_CE_MAX, 'product clamped to max');

$trace = ce_compute_ce($controls, 'likelihood', ['mode' => 'product', 'trace' => true]);
pcore_assert(is_array($trace) && ($trace['mode'] ?? '') === 'product', 'trace returns mode');
pcore_assert(($trace['controls_count'] ?? 0) === 2, 'trace controls_count');
pcore_assert(isset($trace['contributions']) && count($trace['contributions']) === 2, 'trace contributions');
pcore_assert(array_key_exists('clamp_applied', $trace), 'trace clamp_applied flag');

$policy = ce_policy_finalize_meta(0.95, []);
pcore_assert(($policy['value'] ?? 0) === CE_COMPUTE_CE_MAX, 'policy clamp 0.95 to max');
pcore_assert(!empty($policy['clamp_applied']), 'policy marks clamp applied');

$p7_rows = [
    ['ce_l_suggested' => 0.6, 'ce_i_suggested' => 0.0],
    ['ce_l_suggested' => 0.3, 'ce_i_suggested' => 0.0],
];
// Discrete + safeguards (ρ/dampen/cap): 0.6→0.7, 0.3→0.3 → ~0.5642
$expected_p7 = 0.5642;

$sim = ce_compute_ce($p7_rows, 'likelihood', [
    'mode' => 'overlap',
    'context' => CE_COMPUTE_CONTEXT_SIMULATION,
]);
pcore_assert(abs($sim - $expected_p7) < 1e-4, 'simulation context forces product aggregate');

$p7_l = ce_compute_ce($p7_rows, 'likelihood', ['mode' => 'p7_projection']);
pcore_assert(abs($p7_l - $expected_p7) < 1e-4, 'p7_projection likelihood');

$again = ce_compute_ce($controls, 'likelihood', ['mode' => 'product']);
pcore_assert($ce_l === $again, 'deterministic same input');

$via_pipe = compute_ce_pipeline_axis($controls, 'likelihood', false);
pcore_assert(abs((float) $ce_l - $via_pipe) < 1e-9, 'product matches compute_ce_pipeline_axis');

$detail = ce_compute_ce_incremental_detail(
    [],
    [['control_id' => 11, 'effectiveness_likelihood' => 0.25, 'effectiveness_impact' => 0.0]],
    'likelihood',
    false
);
// 0.25 → bucket 0.3 → ρ 0.7 → 0.21
pcore_assert(abs((float) ($detail['incremental'] ?? 0) - 0.21) < 1e-6, 'incremental detail finalize (telemetry helper)');

$threw_union = false;
try {
    ce_compute_ce($controls, 'likelihood', ['mode' => 'union']);
} catch (LogicException $e) {
    $threw_union = true;
}
pcore_assert($threw_union, 'union mode permanently rejected');

$threw_incr = false;
try {
    ce_compute_ce($controls, 'likelihood', ['mode' => 'incremental', 'current_controls' => []]);
} catch (LogicException $e) {
    $threw_incr = true;
}
pcore_assert($threw_incr, 'incremental mode permanently rejected');

$threw_layered = false;
try {
    ce_compute_ce_layered_total([], $controls, 'likelihood', 0.5, false);
} catch (LogicException $e) {
    $threw_layered = true;
}
pcore_assert($threw_layered, 'layered_total permanently rejected');

try {
    ce_compute_ce($controls, 'invalid');
    pcore_assert(false, 'bad dimension should throw');
} catch (InvalidArgumentException $e) {
    pcore_assert(true, 'bad dimension throws');
}

try {
    ce_compute_ce(['not-an-array'], 'likelihood');
    pcore_assert(false, 'malformed control should throw');
} catch (InvalidArgumentException $e) {
    pcore_assert(true, 'malformed control throws');
}

fwrite(STDOUT, "\nAll P-Core ce_compute_ce tests passed.\n");
exit(0);
