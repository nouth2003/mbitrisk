<?php

declare(strict_types=1);

/**
 * Phase 3.3 — Frontier, decision log, global optimization validation.
 *
 * Run: docker exec mbrisk-web php /var/www/simplerisk/tests/ce_optimizer_phase33_test.php
 */

require_once dirname(__DIR__) . '/includes/functions.php';
require_once dirname(__DIR__) . '/modules/ce_optimizer/ce_optimizer_frontier.php';
require_once dirname(__DIR__) . '/modules/ce_optimizer/ce_optimizer_decision_log.php';
require_once dirname(__DIR__) . '/modules/ce_optimizer/ce_optimizer_global.php';
require_once dirname(__DIR__) . '/modules/ce_optimizer/ce_optimizer_explain.php';

function p33_assert(bool $c, string $m): void
{
    if (!$c) {
        fwrite(STDERR, "FAIL: $m\n");
        exit(1);
    }
    fwrite(STDOUT, "OK: $m\n");
}

// ── Pareto filter unit test ──────────────────────────────────────────────────
$raw = [
    ['cost' => 10000, 'delta_r' => 2.0, 'controls' => [1]],
    ['cost' => 20000, 'delta_r' => 2.0, 'controls' => [1, 2]], // dominated by same ΔR higher cost
    ['cost' => 15000, 'delta_r' => 4.0, 'controls' => [1, 3]],
    ['cost' => 30000, 'delta_r' => 3.0, 'controls' => [1, 2, 3]], // dominated
];
$pareto = ce_optimizer_pareto_filter($raw);
p33_assert(count($pareto) >= 2, 'pareto filter removes dominated solutions');
foreach ($pareto as $i => $pt) {
    if ($i > 0) {
        p33_assert(
            (float) $pt['delta_r'] > (float) $pareto[$i - 1]['delta_r'],
            'frontier chain: ΔR strictly increases'
        );
        p33_assert(
            (float) $pt['cost'] >= (float) $pareto[$i - 1]['cost'],
            'frontier chain: cost non-decreasing'
        );
    }
}

// ── Frontier explain ─────────────────────────────────────────────────────────
$explained = ce_optimizer_explain_frontier_payload([
    'risk_id' => 1,
    'frontier' => [
        ['cost' => 10000, 'delta_r' => 2, 'controls' => [1], 'selected_controls' => [['control_id' => 1, 'name' => 'A', 'delta_r' => 2]]],
        ['cost' => 25000, 'delta_r' => 5, 'controls' => [1, 2], 'selected_controls' => [
            ['control_id' => 1, 'name' => 'A', 'delta_r' => 2],
            ['control_id' => 2, 'name' => 'B', 'delta_r' => 3],
        ]],
    ],
]);
p33_assert(!empty($explained['frontier'][0]['explain']['drivers']), 'frontier point has drivers');
p33_assert(
    ($explained['frontier'][1]['explain']['marginal_delta_r'] ?? null) === 3.0,
    'frontier marginal gain vs previous point'
);

// ── Decision log ─────────────────────────────────────────────────────────────
ce_optimizer_decision_log_ensure_schema();
$log_id = ce_optimizer_decision_log_write([
    'risk_id' => 99999,
    'event_type' => 'test',
    'selected_controls' => [1, 2],
    'rejected_controls' => [3],
    'total_cost' => 15000,
    'total_delta_r' => 4.5,
    'reasoning' => ['Control 1 selected due to highest ROI'],
]);
p33_assert($log_id !== null && $log_id > 0, 'decision log write succeeds');

$entries = ce_optimizer_decision_log_list(99999, 5);
p33_assert(count($entries) >= 1, 'decision log read returns entries');
p33_assert(is_array($entries[0]['reasoning'] ?? null), 'reasoning stored as JSON array');

// ── Global optimization smoke (synthetic pool) ───────────────────────────────
$pool = [
    ['pool_id' => 0, 'risk_id' => 101, 'control_id' => 1, 'cost' => 10, 'delta_r' => 3, 'roi' => 0.3],
    ['pool_id' => 1, 'risk_id' => 102, 'control_id' => 2, 'cost' => 20, 'delta_r' => 5, 'roi' => 0.25],
    ['pool_id' => 2, 'risk_id' => 101, 'control_id' => 3, 'cost' => 15, 'delta_r' => 2, 'roi' => 0.13],
];
$greedy = ce_optimizer_global_greedy($pool, 25.0, ['max_controls_per_risk' => 2]);
p33_assert((float) $greedy['total_cost'] <= 25.01, 'global greedy respects budget');
p33_assert((float) $greedy['total_delta_r'] > 0, 'global greedy picks positive ΔR');

$exact = ce_optimizer_global_exact($pool, 30.0, []);
p33_assert($exact !== null, 'global exact solver runs on small pool');
p33_assert((float) $exact['total_cost'] <= 30.01, 'global exact respects budget');

// ── Live risk frontier (if available) ────────────────────────────────────────
$db = db_open();
$stmt = $db->query('SELECT r.id FROM risks r INNER JOIN mitigations m ON m.risk_id = r.id LIMIT 1');
$row = $stmt ? $stmt->fetch(PDO::FETCH_ASSOC) : false;
db_close($db);

if ($row) {
    $risk_id = (int) $row['id'];
    $frontier = ce_optimizer_build_frontier($risk_id, ['budget' => 200000]);
    if (is_array($frontier) && empty($frontier['error'])) {
        p33_assert(isset($frontier['frontier']), 'live frontier builds');
        $n = count($frontier['frontier']);
        if ($n > 1) {
            for ($i = 1; $i < $n; $i++) {
                p33_assert(
                    (float) $frontier['frontier'][$i]['delta_r'] > (float) $frontier['frontier'][$i - 1]['delta_r'],
                    'live frontier: no dominated solutions in chain'
                );
            }
        }
    } else {
        fwrite(STDOUT, "SKIP: live frontier — " . ($frontier['error'] ?? 'no candidates') . "\n");
    }
}

fwrite(STDOUT, "\nPhase 3.3 advanced optimization tests passed.\n");
