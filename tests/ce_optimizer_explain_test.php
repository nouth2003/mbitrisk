<?php

declare(strict_types=1);

/**
 * Phase 3.2 — Explain layer smoke tests.
 *
 * Run: docker exec mbrisk-web php /var/www/simplerisk/tests/ce_optimizer_explain_test.php
 */

require_once dirname(__DIR__) . '/modules/ce_optimizer/ce_optimizer_explain.php';

function exp_assert(bool $c, string $m): void
{
    if (!$c) {
        fwrite(STDERR, "FAIL: $m\n");
        exit(1);
    }
    fwrite(STDOUT, "OK: $m\n");
}

$impact = [
    'control_id' => 1,
    'name' => 'Firewall',
    'delta_r' => 3.0,
    'cost' => 10000,
    'roi' => 0.0003,
    'interactions' => [
        ['control_id' => 2, 'name' => 'IDS', 'type' => 'overlap', 'interaction' => -0.5],
    ],
    'interaction_summary' => ['overlap_with' => ['IDS'], 'synergy_with' => []],
];

$exp = ce_optimizer_explain_control($impact);
exp_assert($exp['base_delta_r'] === 3.0, 'base delta preserved');
exp_assert($exp['interaction_adjustment'] === -0.5, 'interaction adjustment summed');
exp_assert($exp['final_delta_r'] === 3.0, 'final equals leave-one-out base (no additive interaction)');
exp_assert(($exp['interaction_additive'] ?? true) === false, 'interaction not additive onto leave-one-out');
exp_assert(count($exp['drivers']) === 1, 'top driver included');
exp_assert(str_contains($exp['tooltip'], 'Authoritative ΔR'), 'tooltip human readable');

$opt = ce_optimizer_explain_optimize_payload([
    'baseline_score' => 10,
    'optimized_score' => 6,
    'total_cost' => 25000,
    'algorithm' => 'greedy_interaction',
    'selected_controls' => [
        ['control_id' => 1, 'name' => 'A', 'delta_r' => 2, 'roi' => 0.001],
    ],
]);
exp_assert(isset($opt['explanation']['headline']), 'portfolio headline present');
exp_assert($opt['explanation']['net_reduction'] === 4.0, 'net reduction computed');

fwrite(STDOUT, "\nPhase 3.2 explain tests passed.\n");
