<?php

declare(strict_types=1);

/**
 * P6.2d — multi-risk portfolio optimization tests.
 *
 * Run: docker exec mbrisk-web php /var/www/simplerisk/tests/ce_portfolio_optimization_engine_test.php
 */

require_once dirname(__DIR__) . '/includes/ce_portfolio_optimization_engine.php';

function pf_assert(bool $cond, string $label): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }
    fwrite(STDOUT, "OK: {$label}\n");
}

function pf_selected_keys(array $result): array
{
    $keys = [];
    foreach ($result['selected_controls'] ?? [] as $row) {
        $keys[] = (string) ($row['control_id'] ?? '');
    }
    sort($keys);

    return $keys;
}

// Case 1 — cross-risk competition: allocate control where weighted gain is highest
$r1 = ce_optimize_portfolio_controls([
    'budget' => 10.0,
    'allocation_mode' => 'global_greedy',
    'risks' => [
        [
            'risk_id' => 101,
            'current_controls' => [],
            'risk_weight' => 1.0,
            'candidate_controls' => [
                ['control_id' => 1, 'ce' => 0.3, 'cost' => 10.0, 'applies_to' => 'likelihood'],
            ],
        ],
        [
            'risk_id' => 102,
            'current_controls' => [],
            'risk_weight' => 2.0,
            'candidate_controls' => [
                ['control_id' => 1, 'ce' => 0.3, 'cost' => 10.0, 'applies_to' => 'likelihood'],
            ],
        ],
    ],
]);
pf_assert(count($r1['selected_controls'] ?? []) === 1, 'case1 single global selection');
pf_assert((float) ($r1['total_cost'] ?? 0) === 10.0, 'case1 cost once');
$sum101 = 0.0;
$sum102 = 0.0;
foreach ($r1['per_risk_summary'] ?? [] as $row) {
    if ((int) ($row['risk_id'] ?? 0) === 101) {
        $sum101 = (float) ($row['optimized_ce_raw'] ?? 0);
    }
    if ((int) ($row['risk_id'] ?? 0) === 102) {
        $sum102 = (float) ($row['optimized_ce_raw'] ?? 0);
    }
}
pf_assert($sum101 > 0.25 && $sum102 > 0.25, 'case1 both risks benefit from shared control');

// Case 2 — budget saturation / diminishing returns
$r2 = ce_optimize_portfolio_controls([
    'budget' => 12.0,
    'allocation_mode' => 'global_greedy',
    'risks' => [
        [
            'risk_id' => 201,
            'current_controls' => [],
            'candidate_controls' => [
                ['control_id' => 10, 'ce' => 0.5, 'cost' => 6.0, 'applies_to' => 'likelihood'],
                ['control_id' => 11, 'ce' => 0.5, 'cost' => 6.0, 'applies_to' => 'likelihood'],
            ],
        ],
    ],
]);
pf_assert(count($r2['selected_controls'] ?? []) === 2, 'case2 two controls within budget');
$opt201 = 0.0;
foreach ($r2['per_risk_summary'] ?? [] as $row) {
    if ((int) ($row['risk_id'] ?? 0) === 201) {
        $opt201 = (float) ($row['optimized_ce_raw'] ?? 0);
    }
}
pf_assert(abs($opt201 - 0.75) < 0.01, 'case2 combined CE ~0.75 not 1.0');

// Case 3 — risk fairness (balanced mode)
$r3 = ce_optimize_portfolio_controls([
    'budget' => 20.0,
    'allocation_mode' => 'risk_balanced',
    'constraints' => ['min_risk_coverage' => 1.0],
    'risks' => [
        [
            'risk_id' => 301,
            'current_controls' => [],
            'candidate_controls' => [
                ['control_id' => 20, 'ce' => 0.2, 'cost' => 5.0, 'applies_to' => 'likelihood'],
            ],
        ],
        [
            'risk_id' => 302,
            'current_controls' => [],
            'candidate_controls' => [
                ['control_id' => 21, 'ce' => 0.2, 'cost' => 5.0, 'applies_to' => 'likelihood'],
            ],
        ],
    ],
]);
$c301 = 0;
$c302 = 0;
foreach ($r3['per_risk_summary'] ?? [] as $row) {
    if ((int) ($row['risk_id'] ?? 0) === 301 && (float) ($row['optimized_ce_raw'] ?? 0) > 0) {
        $c301 = 1;
    }
    if ((int) ($row['risk_id'] ?? 0) === 302 && (float) ($row['optimized_ce_raw'] ?? 0) > 0) {
        $c302 = 1;
    }
}
pf_assert($c301 === 1 && $c302 === 1, 'case3 both risks receive allocation');

// Case 4 — overlapping control, cost counted once
$r4 = ce_optimize_portfolio_controls([
    'budget' => 15.0,
    'allocation_mode' => 'global_greedy',
    'risks' => [
        [
            'risk_id' => 401,
            'current_controls' => [],
            'candidate_controls' => [
                ['control_id' => 'A.8.16', 'ce' => 0.4, 'cost' => 15.0, 'applies_to' => 'likelihood'],
            ],
        ],
        [
            'risk_id' => 402,
            'current_controls' => [],
            'candidate_controls' => [
                ['control_id' => 'A.8.16', 'ce' => 0.4, 'cost' => 15.0, 'applies_to' => 'likelihood'],
            ],
        ],
    ],
]);
pf_assert((float) ($r4['total_cost'] ?? 0) === 15.0, 'case4 overlap cost once');
pf_assert(count($r4['selected_controls'] ?? []) === 1, 'case4 one selection record');

// Case 5 — priority-first: priority risk gets allocation before others exhaust budget
$r5 = ce_optimize_portfolio_controls([
    'budget' => 10.0,
    'allocation_mode' => 'priority_first',
    'constraints' => ['priority_risks' => [501]],
    'risks' => [
        [
            'risk_id' => 501,
            'current_controls' => [],
            'candidate_controls' => [
                ['control_id' => 50, 'ce' => 0.25, 'cost' => 10.0, 'applies_to' => 'likelihood'],
            ],
        ],
        [
            'risk_id' => 502,
            'current_controls' => [],
            'candidate_controls' => [
                ['control_id' => 51, 'ce' => 0.5, 'cost' => 10.0, 'applies_to' => 'likelihood'],
            ],
        ],
    ],
]);
$prio_opt = 0.0;
foreach ($r5['per_risk_summary'] ?? [] as $row) {
    if ((int) ($row['risk_id'] ?? 0) === 501) {
        $prio_opt = (float) ($row['optimized_ce_raw'] ?? 0);
    }
}
pf_assert($prio_opt > 0.2, 'case5 priority risk allocated');

// Case 6 — determinism under shuffle
$risks_ordered = [
    [
        'risk_id' => 601,
        'current_controls' => [],
        'candidate_controls' => [
            ['control_id' => 60, 'ce' => 0.3, 'cost' => 8.0, 'applies_to' => 'likelihood'],
        ],
    ],
    [
        'risk_id' => 602,
        'current_controls' => [],
        'candidate_controls' => [
            ['control_id' => 61, 'ce' => 0.2, 'cost' => 5.0, 'applies_to' => 'likelihood'],
        ],
    ],
];
$r6a = ce_optimize_portfolio_controls([
    'budget' => 10.0,
    'risks' => $risks_ordered,
]);
$shuffled = [$risks_ordered[1], $risks_ordered[0]];
$r6b = ce_optimize_portfolio_controls([
    'budget' => 10.0,
    'risks' => $shuffled,
]);
pf_assert(pf_selected_keys($r6a) === pf_selected_keys($r6b), 'case6 deterministic selection');
pf_assert(
    (float) $r6a['total_portfolio_gain'] === (float) $r6b['total_portfolio_gain'],
    'case6 same portfolio gain'
);

// Explain mode with iteration trace
$r_ex = ce_optimize_portfolio_controls([
    'budget' => 10.0,
    'explain' => true,
    'risks' => [$risks_ordered[0]],
]);
pf_assert(isset($r_ex['explain']['iteration_trace']), 'explain iteration trace');
pf_assert(isset($r_ex['meta']['deterministic']), 'meta deterministic flag');

// Forbidden control
$r_fb = ce_optimize_portfolio_controls([
    'budget' => 20.0,
    'risks' => [
        [
            'risk_id' => 701,
            'current_controls' => [],
            'candidate_controls' => [
                ['control_id' => 70, 'ce' => 0.5, 'cost' => 5.0, 'applies_to' => 'likelihood'],
                ['control_id' => 71, 'ce' => 0.3, 'cost' => 5.0, 'applies_to' => 'likelihood'],
            ],
        ],
    ],
    'constraints' => ['forbidden_controls' => [70]],
]);
$sel_fb = pf_selected_keys($r_fb);
pf_assert($sel_fb === ['71'], 'forbidden control excluded');
$reasons = array_column($r_fb['excluded_controls'] ?? [], 'reason');
pf_assert(in_array('forbidden', $reasons, true), 'forbidden reason recorded');

// Output schema: global_delta_ce + per_risk_impacts
$r1_sel = $r1['selected_controls'][0] ?? [];
pf_assert(isset($r1_sel['global_delta_ce']), 'selected has global_delta_ce');
pf_assert(isset($r1_sel['per_risk_impacts']) && count($r1_sel['per_risk_impacts']) >= 2, 'per_risk_impacts on shared control');
pf_assert(isset($r1['baseline_ce']) && isset($r1['portfolio_ce']), 'portfolio baseline_ce and portfolio_ce');

// API validation layer (stub permission check in CLI)
if (!function_exists('check_risk_access_permission')) {
    function check_risk_access_permission(int $risk_id): bool
    {
        return $risk_id > 0;
    }
}
require_once dirname(__DIR__) . '/includes/ce_portfolio_optimization_api.php';

$bad = ce_portfolio_api_validate_payload(['budget' => 0]);
pf_assert(empty($bad['ok']) && ($bad['error'] ?? '') === 'invalid_budget', 'api rejects invalid budget');

$missing = ce_portfolio_api_validate_payload(['budget' => 50.0, 'risks' => [['risk_id' => 1]]]);
pf_assert(empty($missing['ok']) && ($missing['error'] ?? '') === 'missing_current_controls', 'api rejects missing control arrays');

$ok = ce_portfolio_api_validate_payload([
    'budget' => 50.0,
    'risks' => [[
        'risk_id' => 901,
        'current_controls' => [],
        'candidate_controls' => [['control_id' => 'A.8.16', 'ce' => 0.3, 'cost' => 5]],
    ]],
]);
pf_assert(!empty($ok['ok']), 'api accepts inline risks with ISO control_id');
pf_assert(
    ($ok['params']['risks'][0]['candidate_controls'][0]['control_id'] ?? '') === 'A.8.16',
    'api preserves ISO control_id without transformation'
);

fwrite(STDOUT, "\nAll P6.2d portfolio optimization tests passed.\n");
