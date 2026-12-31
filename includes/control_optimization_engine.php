<?php

declare(strict_types=1);

/**
 * Control Optimization Engine — Monte Carlo-aware target gap closure (read-only).
 *
 * Recommends hypothetical CE control combinations to close the target gap
 * with a desired probability of meeting target. Does not write to DB or
 * mutate existing controls.
 */

require_once __DIR__ . '/ce_target_gap_engine.php';
require_once __DIR__ . '/ce_monte_carlo_engine.php';
require_once __DIR__ . '/control_library.php';

const CONTROL_OPT_ENGINE_VERSION = 'control_opt_v1';
const CONTROL_OPT_DEFAULT_PROB_THRESHOLD = 0.80;
const CONTROL_OPT_DEFAULT_MAX_CONTROLS = 5;
const CONTROL_OPT_DEFAULT_ITERATIONS = 500;
const CONTROL_OPT_EARLY_STOP_PROB = 0.90;
const CONTROL_OPT_MAX_CANDIDATE_POOL = 15;
const CONTROL_OPT_SYNTHETIC_ID_BASE = 900000;
const CONTROL_OPT_SCORE_CONTROL_PENALTY = 10.0;
const CONTROL_OPT_SCORE_COST_PENALTY = 5.0;
const CONTROL_OPT_SCORE_HIGH_PROB_BONUS = 10.0;
const CONTROL_OPT_SCORE_TAIL_PENALTY = 20.0;
const CONTROL_OPT_TAIL_RATIO_LIMIT = 3.0;

/**
 * Optimize additional CE controls for one risk (read-only suggestions).
 *
 * @param int|string $risk_id Display or internal id
 * @param array<string, mixed> $config
 * @return array<string, mixed>|false
 */
function optimize_controls_for_risk($risk_id, array $config = [])
{
    return control_opt_optimize_cached($risk_id, $config);
}

/**
 * Request-scoped cache wrapper.
 *
 * @param int|string $risk_id
 * @param array<string, mixed> $config
 * @return array<string, mixed>|false
 */
function control_opt_optimize_cached($risk_id, array $config = [])
{
    static $cache = [];

    $normalized = control_opt_normalize_config($config);
    $key = (string) $risk_id . '|' . md5(json_encode($normalized));
    if (!array_key_exists($key, $cache)) {
        $cache[$key] = control_opt_run_search($risk_id, $normalized);
    }

    return $cache[$key];
}

/**
 * @param array<string, mixed> $config
 * @return array<string, mixed>
 */
function control_opt_normalize_config(array $config): array
{
    return [
        'probability_threshold' => max(0.0, min(1.0, (float) ($config['probability_threshold'] ?? CONTROL_OPT_DEFAULT_PROB_THRESHOLD))),
        'max_controls' => max(1, min(8, (int) ($config['max_controls'] ?? CONTROL_OPT_DEFAULT_MAX_CONTROLS))),
        'control_candidates' => array_values((array) ($config['control_candidates'] ?? [])),
        'uncertainty_factor' => max(0.01, min(0.9, (float) ($config['uncertainty_factor'] ?? CE_MONTE_CARLO_DEFAULT_UNCERTAINTY))),
        'iterations' => max(50, min(5000, (int) ($config['iterations'] ?? CONTROL_OPT_DEFAULT_ITERATIONS))),
        'seed' => isset($config['seed']) ? (int) $config['seed'] : null,
        'early_stop_probability' => max(0.5, min(1.0, (float) ($config['early_stop_probability'] ?? CONTROL_OPT_EARLY_STOP_PROB))),
        'max_alternatives' => max(0, min(5, (int) ($config['max_alternatives'] ?? 2))),
        'use_library' => !array_key_exists('use_library', $config) || (bool) $config['use_library'],
        'library_limit' => max(5, min(30, (int) ($config['library_limit'] ?? CONTROL_LIBRARY_DEFAULT_POOL_LIMIT))),
    ];
}

/**
 * @param int|string $risk_id
 * @param array<string, mixed> $config
 * @return array<string, mixed>|false
 */
function control_opt_run_search($risk_id, array $config)
{
    $internal = function_exists('get_internal_risk_id')
        ? get_internal_risk_id($risk_id)
        : (int) $risk_id;
    if ($internal <= 0) {
        return false;
    }

    $display = function_exists('get_display_risk_id')
        ? get_display_risk_id($internal)
        : (int) $risk_id;

    $gap = get_risk_target_gap($internal);
    if ($gap === false) {
        return false;
    }

    $has_target = ((float) ($gap['ce_target']['L'] ?? 0) > 0)
        || ((float) ($gap['ce_target']['I'] ?? 0) > 0);
    if (!$has_target) {
        return control_opt_build_result($display, 'no_target', $gap, null, [], $config);
    }

    $baseline_sim = simulate_risk_ce($internal, [
        'iterations' => $config['iterations'],
        'uncertainty_factor' => $config['uncertainty_factor'],
        'seed' => $config['seed'],
    ]);
    if ($baseline_sim === false) {
        return false;
    }

    $current_prob = (float) ($baseline_sim['probability_meeting_target'] ?? 0);
    $current_gap = (float) ($gap['gap']['total'] ?? 0);
    $prob_threshold = (float) $config['probability_threshold'];

    if ($current_gap <= CE_TARGET_GAP_THRESHOLD_ON_TRACK && $current_prob >= $prob_threshold) {
        return control_opt_build_result($display, 'already_optimal', $gap, $baseline_sim, [], $config, [
            'insight' => control_opt_insight_already_optimal($current_prob, $prob_threshold),
        ]);
    }

    $current_rows = control_opt_load_current_control_rows($internal);
    $base_specs = ce_monte_carlo_prepare_controls($internal);
    $pool = control_opt_resolve_candidate_pool($config['control_candidates'], $display, $config);
    $target_ce = [
        'L' => (float) ($gap['ce_target']['L'] ?? 0),
        'I' => (float) ($gap['ce_target']['I'] ?? 0),
    ];
    $residual_target = (float) ($gap['residual']['target'] ?? 0);

    $sim_options = [
        'iterations' => (int) $config['iterations'],
        'uncertainty_factor' => (float) $config['uncertainty_factor'],
        'model' => 'truncated_normal',
    ];
    if ($config['seed'] !== null) {
        $sim_options['seed'] = (int) $config['seed'];
    }

    $evaluated = [];
    $early_stop = false;

    for ($k = 1; $k <= (int) $config['max_controls'] && !$early_stop; $k++) {
        foreach (control_opt_generate_combinations($pool, $k) as $combination) {
            $det = control_opt_evaluate_deterministic($current_rows, $combination, $target_ce);
            if (!$det['deterministic_pass']) {
                continue;
            }

            $sim = control_opt_evaluate_monte_carlo(
                $base_specs,
                $combination,
                $residual_target,
                (float) $det['ce_l'],
                (float) $det['ce_i'],
                $sim_options
            );

            $prob = (float) ($sim['probability_meeting_target'] ?? 0);
            if ($prob < $prob_threshold) {
                continue;
            }

            $score = control_opt_score_combination($combination, $sim, $residual_target);
            $evaluated[] = [
                'combination' => $combination,
                'score' => $score,
                'probability_meeting_target' => $prob,
                'deterministic' => $det,
                'simulation' => $sim,
                'cost_score' => control_opt_combination_cost($combination),
                'num_controls' => count($combination),
            ];

            if ($prob >= (float) $config['early_stop_probability']) {
                $early_stop = true;
                break;
            }
        }
    }

    usort($evaluated, static function (array $a, array $b): int {
        $score_cmp = ($b['score'] ?? 0) <=> ($a['score'] ?? 0);
        if ($score_cmp !== 0) {
            return $score_cmp;
        }

        return ($a['num_controls'] ?? 0) <=> ($b['num_controls'] ?? 0);
    });

    if ($evaluated === []) {
        return control_opt_build_result($display, 'no_solution', $gap, $baseline_sim, [], $config, [
            'insight' => control_opt_insight_no_solution((int) $config['max_controls']),
        ]);
    }

    $best = $evaluated[0];
    $alternatives = array_slice($evaluated, 1, (int) $config['max_alternatives']);

    return control_opt_build_result($display, 'solution_found', $gap, $baseline_sim, $evaluated, $config, [
        'recommended_solution' => control_opt_format_solution($best),
        'alternatives' => array_map('control_opt_format_solution', $alternatives),
        'insight' => control_opt_insight_solution_found($baseline_sim, $best),
        'search_stats' => [
            'candidates_in_pool' => count($pool),
            'combinations_evaluated' => count($evaluated),
            'early_stop' => $early_stop,
            'source' => !empty($config['use_library']) ? 'control_library' : 'synthetic',
        ],
    ]);
}

/**
 * @return array<int, array<string, mixed>>
 */
function control_opt_load_current_control_rows(int $internal_id): array
{
    $controls = ce_load_control_effectiveness($internal_id);

    return array_values(array_filter(
        (array) ($controls['current'] ?? []),
        static fn ($row) => is_array($row)
    ));
}

/**
 * Resolve optimizer candidate pool (library-first, then synthetic fallback).
 *
 * @param array<int, array<string, mixed>> $custom
 * @param int|string|null $risk_id
 * @param array<string, mixed> $config
 * @return array<int, array<string, mixed>>
 */
function control_opt_resolve_candidate_pool(array $custom, $risk_id = null, array $config = []): array
{
    if ($custom !== []) {
        $pool = [];
        foreach ($custom as $idx => $row) {
            if (!is_array($row)) {
                continue;
            }
            $pool[] = control_opt_normalize_candidate($row, 'custom_' . $idx);
        }

        return array_slice($pool, 0, CONTROL_OPT_MAX_CANDIDATE_POOL);
    }

    if (!empty($config['use_library']) && $risk_id !== null) {
        $library = get_controls_for_risk($risk_id, [
            'limit' => (int) ($config['library_limit'] ?? CONTROL_LIBRARY_DEFAULT_POOL_LIMIT),
        ]);
        if ($library !== []) {
            $pool = array_map('control_library_to_optimizer_candidate', $library);

            return array_slice($pool, 0, CONTROL_OPT_MAX_CANDIDATE_POOL);
        }
    }

    return control_opt_default_candidate_pool();
}

/**
 * @return array<int, array<string, mixed>>
 */
function control_opt_default_candidate_pool(): array
{
    $raw = [
        ['id' => 'high_l', 'label' => 'High-L', 'ce_l' => 0.30, 'ce_i' => 0.10, 'confidence' => 0.85],
        ['id' => 'high_i', 'label' => 'High-I', 'ce_l' => 0.10, 'ce_i' => 0.30, 'confidence' => 0.85],
        ['id' => 'balanced_20', 'label' => 'Balanced', 'ce_l' => 0.20, 'ce_i' => 0.20, 'confidence' => 0.80],
        ['id' => 'strong_40', 'label' => 'Strong', 'ce_l' => 0.40, 'ce_i' => 0.40, 'confidence' => 0.75],
        ['id' => 'mod_l', 'label' => 'Mod-L', 'ce_l' => 0.25, 'ce_i' => 0.15, 'confidence' => 0.80],
        ['id' => 'mod_i', 'label' => 'Mod-I', 'ce_l' => 0.15, 'ce_i' => 0.25, 'confidence' => 0.80],
        ['id' => 'light_l', 'label' => 'Light-L', 'ce_l' => 0.15, 'ce_i' => 0.05, 'confidence' => 0.90],
        ['id' => 'light_i', 'label' => 'Light-I', 'ce_l' => 0.05, 'ce_i' => 0.15, 'confidence' => 0.90],
        ['id' => 'balanced_15', 'label' => 'Balanced-15', 'ce_l' => 0.15, 'ce_i' => 0.15, 'confidence' => 0.85],
        ['id' => 'balanced_25', 'label' => 'Balanced-25', 'ce_l' => 0.25, 'ce_i' => 0.25, 'confidence' => 0.78],
        ['id' => 'strong_l', 'label' => 'Strong-L', 'ce_l' => 0.35, 'ce_i' => 0.20, 'confidence' => 0.72],
        ['id' => 'strong_i', 'label' => 'Strong-I', 'ce_l' => 0.20, 'ce_i' => 0.35, 'confidence' => 0.72],
    ];

    $pool = [];
    foreach ($raw as $idx => $row) {
        $pool[] = control_opt_normalize_candidate($row, (string) ($row['id'] ?? ('c' . $idx)));
    }

    return $pool;
}

/**
 * @param array<string, mixed> $row
 * @return array<string, mixed>
 */
function control_opt_normalize_candidate(array $row, string $fallback_id): array
{
    $ce_l = max(0.01, min(0.99, (float) ($row['ce_l'] ?? $row['mean_l'] ?? 0)));
    $ce_i = max(0.01, min(0.99, (float) ($row['ce_i'] ?? $row['mean_i'] ?? 0)));
    $confidence = isset($row['confidence']) ? max(0.5, min(1.0, (float) $row['confidence'])) : 0.80;
    $cost = isset($row['cost_score'])
        ? (float) $row['cost_score']
        : round($ce_l + $ce_i, 4);

    $is_library = !empty($row['library']) || !empty($row['name']) || str_starts_with((string) ($row['id'] ?? ''), 'ISO_') || str_starts_with((string) ($row['id'] ?? ''), 'NIST_');

    return [
        'id' => (string) ($row['id'] ?? $row['control_id'] ?? $fallback_id),
        'control_id' => (string) ($row['control_id'] ?? $row['id'] ?? $fallback_id),
        'label' => (string) ($row['label'] ?? $row['name'] ?? $fallback_id),
        'name' => (string) ($row['name'] ?? $row['label'] ?? $fallback_id),
        'framework' => (string) ($row['framework'] ?? ''),
        'domain' => (string) ($row['domain'] ?? ''),
        'ce_l' => round($ce_l, 4),
        'ce_i' => round($ce_i, 4),
        'confidence' => round($confidence, 2),
        'cost_score' => round($cost, 4),
        'impact_level' => control_opt_impact_level($ce_l, $ce_i),
        'control_type' => (string) ($row['control_type'] ?? 'preventive'),
        'nist_mapping' => (array) ($row['nist_mapping'] ?? []),
        'tags' => (array) ($row['tags'] ?? []),
        'implementation_cost' => (string) ($row['implementation_cost'] ?? 'medium'),
        'automation_level' => (string) ($row['automation_level'] ?? 'partial'),
        'explanation' => (string) ($row['explanation'] ?? ''),
        'synthetic' => !$is_library,
        'library' => $is_library,
    ];
}

function control_opt_impact_level(float $ce_l, float $ce_i): string
{
    $total = $ce_l + $ce_i;
    if ($total >= 0.50) {
        return 'high';
    }
    if ($total >= 0.25) {
        return 'medium';
    }

    return 'low';
}

/**
 * @param array<int, array<string, mixed>> $pool
 * @return array<int, array<int, array<string, mixed>>>
 */
function control_opt_generate_combinations(array $pool, int $size): array
{
    $n = count($pool);
    if ($size <= 0 || $size > $n) {
        return [];
    }

    $results = [];
    $current = [];

    $walk = static function (int $start, int $remaining) use (&$walk, $pool, &$results, &$current): void {
        if ($remaining === 0) {
            $results[] = $current;

            return;
        }
        for ($i = $start; $i <= count($pool) - $remaining; $i++) {
            $current[] = $pool[$i];
            $walk($i + 1, $remaining - 1);
            array_pop($current);
        }
    };

    $walk(0, $size);

    return $results;
}

/**
 * @param array<int, array<string, mixed>> $current_rows
 * @param array<int, array<string, mixed>> $combination
 * @param array{L: float, I: float} $target_ce
 * @return array<string, mixed>
 */
function control_opt_evaluate_deterministic(array $current_rows, array $combination, array $target_ce): array
{
    $merged = control_opt_merge_control_rows($current_rows, $combination);
    $stages = compute_ce_pipeline_stages($merged, []);
    $ce_l = (float) ($stages['CE_L_current'] ?? 0);
    $ce_i = (float) ($stages['CE_I_current'] ?? 0);
    $residual_gap = ce_target_gap_compute_residual_gap(
        $ce_l,
        $ce_i,
        (float) $target_ce['L'],
        (float) $target_ce['I']
    );
    $gap_l = max(0.0, round((float) $target_ce['L'] - $ce_l, 6));
    $gap_i = max(0.0, round((float) $target_ce['I'] - $ce_i, 6));
    $gap_total = (float) ($residual_gap['total'] ?? 0);
    $status = ce_target_gap_classify_status($gap_l, $gap_i, $gap_total);

    return [
        'ce_l' => round($ce_l, 6),
        'ce_i' => round($ce_i, 6),
        'residual' => (float) ($residual_gap['current'] ?? 0),
        'gap_total' => $gap_total,
        'gap_total_pct' => (float) ($residual_gap['total_pct'] ?? 0),
        'status' => $status,
        'deterministic_pass' => $gap_total <= CE_TARGET_GAP_THRESHOLD_ON_TRACK,
    ];
}

/**
 * @param array<int, array<string, mixed>> $current_rows
 * @param array<int, array<string, mixed>> $combination
 * @return array<int, array<string, mixed>>
 */
function control_opt_merge_control_rows(array $current_rows, array $combination): array
{
    $merged = $current_rows;
    $offset = 0;
    foreach ($combination as $candidate) {
        $merged[] = control_opt_candidate_to_control_row($candidate, CONTROL_OPT_SYNTHETIC_ID_BASE + $offset);
        $offset++;
    }

    return $merged;
}

/**
 * @param array<string, mixed> $candidate
 * @return array<string, mixed>
 */
function control_opt_candidate_to_control_row(array $candidate, int $synthetic_id): array
{
    $origin = !empty($candidate['library']) ? 'library_recommendation' : 'synthetic_recommendation';

    return [
        'control_id' => $synthetic_id,
        'effectiveness_likelihood' => (float) ($candidate['ce_l'] ?? 0),
        'effectiveness_impact' => (float) ($candidate['ce_i'] ?? 0),
        'ce_confidence' => $candidate['confidence'] ?? null,
        'control_origin' => $origin,
        'migration_source' => !empty($candidate['library'])
            ? (string) ($candidate['control_id'] ?? CONTROL_OPT_ENGINE_VERSION)
            : CONTROL_OPT_ENGINE_VERSION,
        'library_control_id' => !empty($candidate['library']) ? (string) ($candidate['control_id'] ?? '') : null,
        'library_name' => !empty($candidate['library']) ? (string) ($candidate['name'] ?? '') : null,
    ];
}

/**
 * @param array<int, array<string, mixed>> $base_specs
 * @param array<int, array<string, mixed>> $combination
 * @param array<string, mixed> $options
 * @return array<string, mixed>
 */
function control_opt_evaluate_monte_carlo(
    array $base_specs,
    array $combination,
    float $residual_target,
    float $det_ce_l,
    float $det_ce_i,
    array $options
): array {
    $specs = control_opt_merge_monte_carlo_specs($base_specs, $combination);
    $uncertainty = (float) ($options['uncertainty_factor'] ?? CE_MONTE_CARLO_DEFAULT_UNCERTAINTY);
    foreach ($specs as &$spec) {
        $spec['std_l'] = ce_monte_carlo_control_std((float) ($spec['mean_l'] ?? 0), $spec['confidence'] ?? null, $uncertainty);
        $spec['std_i'] = ce_monte_carlo_control_std((float) ($spec['mean_i'] ?? 0), $spec['confidence'] ?? null, $uncertainty);
    }
    unset($spec);

    return ce_monte_carlo_run_simulation($specs, $residual_target, $det_ce_l, $det_ce_i, $options);
}

/**
 * @param array<int, array<string, mixed>> $base_specs
 * @param array<int, array<string, mixed>> $combination
 * @return array<int, array<string, mixed>>
 */
function control_opt_merge_monte_carlo_specs(array $base_specs, array $combination): array
{
    $specs = $base_specs;
    $offset = 0;
    foreach ($combination as $candidate) {
        $lib_id = !empty($candidate['library']) ? (string) ($candidate['control_id'] ?? $candidate['id'] ?? '') : '';
        $numeric_id = $lib_id !== ''
            ? CONTROL_OPT_SYNTHETIC_ID_BASE + (abs(crc32($lib_id)) % 50000)
            : CONTROL_OPT_SYNTHETIC_ID_BASE + $offset;
        $specs[] = [
            'control_id' => $numeric_id,
            'mean_l' => (float) ($candidate['ce_l'] ?? 0),
            'mean_i' => (float) ($candidate['ce_i'] ?? 0),
            'confidence' => $candidate['confidence'] ?? null,
            'synthetic' => empty($candidate['library']),
            'library' => !empty($candidate['library']),
            'library_control_id' => $lib_id !== '' ? $lib_id : null,
        ];
        $offset++;
    }

    return $specs;
}

/**
 * @param array<int, array<string, mixed>> $combination
 */
function control_opt_combination_cost(array $combination): float
{
    $sum = 0.0;
    foreach ($combination as $candidate) {
        $sum += (float) ($candidate['cost_score'] ?? ((float) ($candidate['ce_l'] ?? 0) + (float) ($candidate['ce_i'] ?? 0)));
    }

    return round($sum, 4);
}

/**
 * @param array<int, array<string, mixed>> $combination
 * @param array<string, mixed> $sim
 */
function control_opt_score_combination(array $combination, array $sim, float $residual_target): float
{
    $prob = (float) ($sim['probability_meeting_target'] ?? 0);
    $num = count($combination);
    $cost = control_opt_combination_cost($combination);
    $score = ($prob * 100.0) - ($num * CONTROL_OPT_SCORE_CONTROL_PENALTY) - ($cost * CONTROL_OPT_SCORE_COST_PENALTY);

    if ($prob > 0.90) {
        $score += CONTROL_OPT_SCORE_HIGH_PROB_BONUS;
    }

    $p95 = (float) ($sim['residual_distribution']['p95'] ?? 0);
    if ($residual_target > 1e-9 && $p95 > $residual_target * CONTROL_OPT_TAIL_RATIO_LIMIT) {
        $score -= CONTROL_OPT_SCORE_TAIL_PENALTY;
    }

    $tail = (string) ($sim['downside_risk']['tail_risk_level'] ?? '');
    if ($tail === 'high') {
        $score -= CONTROL_OPT_SCORE_TAIL_PENALTY;
    }

    return round($score, 4);
}

/**
 * @param array<string, mixed> $evaluated
 * @return array<string, mixed>
 */
function control_opt_format_solution(array $evaluated): array
{
    $combination = (array) ($evaluated['combination'] ?? []);
    $sim = (array) ($evaluated['simulation'] ?? []);
    $det = (array) ($evaluated['deterministic'] ?? []);
    $res = (array) ($sim['residual_distribution'] ?? []);

    return [
        'controls' => array_map(static function (array $c): array {
            return [
                'control_id' => (string) ($c['control_id'] ?? $c['id'] ?? ''),
                'name' => (string) ($c['name'] ?? $c['label'] ?? ''),
                'ce_l' => (float) ($c['ce_l'] ?? 0),
                'ce_i' => (float) ($c['ce_i'] ?? 0),
                'confidence' => (float) ($c['confidence'] ?? 0),
                'framework' => (string) ($c['framework'] ?? ''),
                'domain' => (string) ($c['domain'] ?? ''),
                'nist_mapping' => (array) ($c['nist_mapping'] ?? []),
                'control_type' => (string) ($c['control_type'] ?? 'preventive'),
                'implementation_cost' => (string) ($c['implementation_cost'] ?? 'medium'),
                'tags' => (array) ($c['tags'] ?? []),
                'explanation' => (string) ($c['explanation'] ?? control_library_explain($c)),
                'library' => !empty($c['library']),
                'cost_score' => (float) ($c['cost_score'] ?? 0),
                'impact_level' => (string) ($c['impact_level'] ?? 'medium'),
            ];
        }, $combination),
        'expected_probability' => (float) ($evaluated['probability_meeting_target'] ?? 0),
        'residual_mean' => (float) ($res['mean'] ?? 0),
        'p95' => (float) ($res['p95'] ?? 0),
        'cost_score' => (float) ($evaluated['cost_score'] ?? 0),
        'num_controls' => (int) ($evaluated['num_controls'] ?? count($combination)),
        'score' => (float) ($evaluated['score'] ?? 0),
        'deterministic_gap_after' => [
            'gap_total' => (float) ($det['gap_total'] ?? 0),
            'status' => (string) ($det['status'] ?? ''),
            'residual' => (float) ($det['residual'] ?? 0),
        ],
        'residual_distribution' => $res,
        'downside_risk' => (array) ($sim['downside_risk'] ?? []),
    ];
}

/**
 * @param array<int, array<string, mixed>> $evaluated
 * @param array<string, mixed> $extra
 * @return array<string, mixed>
 */
function control_opt_build_result(
    int $display_id,
    string $status,
    array $gap,
    ?array $baseline_sim,
    array $evaluated,
    array $config,
    array $extra = []
): array {
    $current_prob = $baseline_sim !== null
        ? (float) ($baseline_sim['probability_meeting_target'] ?? 0)
        : 0.0;

    $result = [
        'engine_version' => CONTROL_OPT_ENGINE_VERSION,
        'risk_id' => $display_id,
        'status' => $status,
        'read_only' => true,
        'current_state' => [
            'probability' => round($current_prob, 4),
            'gap_total' => (float) ($gap['gap']['total'] ?? 0),
            'gap_status' => (string) ($gap['status'] ?? ''),
            'residual_current' => (float) ($gap['residual']['current'] ?? 0),
            'residual_target' => (float) ($gap['residual']['target'] ?? 0),
        ],
        'config_used' => [
            'probability_threshold' => (float) $config['probability_threshold'],
            'max_controls' => (int) $config['max_controls'],
            'iterations' => (int) $config['iterations'],
            'uncertainty_factor' => (float) $config['uncertainty_factor'],
        ],
        'recommended_solution' => null,
        'alternatives' => [],
        'improvement_delta' => null,
        'extensibility' => [
            'real_control_library' => true,
            'cost_model' => false,
            'control_dependencies' => false,
            'custom_controls' => true,
            'industry_profiles' => false,
        ],
    ];

    if ($status === 'solution_found' && isset($extra['recommended_solution'])) {
        $rec = (array) $extra['recommended_solution'];
        $result['recommended_solution'] = $rec;
        $result['alternatives'] = (array) ($extra['alternatives'] ?? []);
        $result['improvement_delta'] = [
            'probability_delta' => round((float) ($rec['expected_probability'] ?? 0) - $current_prob, 4),
            'gap_total_after' => (float) ($rec['deterministic_gap_after']['gap_total'] ?? 0),
            'controls_added' => (int) ($rec['num_controls'] ?? 0),
        ];
    }

    if (isset($extra['insight'])) {
        $result['insight'] = (string) $extra['insight'];
    }
    if (isset($extra['search_stats'])) {
        $result['search_stats'] = (array) $extra['search_stats'];
    }

    return $result;
}

function control_opt_insight_already_optimal(float $current_prob, float $threshold): string
{
    return sprintf(
        'Target already met deterministically with %.0f%% probability of success (threshold %.0f%%). No additional controls recommended.',
        $current_prob * 100.0,
        $threshold * 100.0
    );
}

function control_opt_insight_no_solution(int $max_controls): string
{
    return sprintf(
        'Even with up to %d additional synthetic controls, target is unlikely achievable at the desired confidence under current uncertainty.',
        $max_controls
    );
}

/**
 * @param array<string, mixed> $baseline_sim
 * @param array<string, mixed> $best
 */
function control_opt_insight_solution_found(array $baseline_sim, array $best): string
{
    $before = (float) ($baseline_sim['probability_meeting_target'] ?? 0);
    $after = (float) ($best['probability_meeting_target'] ?? 0);
    $n = (int) ($best['num_controls'] ?? 0);
    $first = (array) (($best['combination'][0] ?? []));
    $control_name = (string) ($first['name'] ?? $first['label'] ?? 'controls');

    if ($n === 1 && !empty($first['library'])) {
        $mapping = implode(' / ', array_filter([
            (string) ($first['control_id'] ?? ''),
            ...((array) ($first['nist_mapping'] ?? [])),
        ]));

        return sprintf(
            'Implement %s (%s) → increases success probability from %.0f%% to %.0f%%.',
            $control_name,
            $mapping,
            $before * 100.0,
            $after * 100.0
        );
    }

    if ($n === 1) {
        return sprintf(
            'Target achievable with 1 high-impact control — probability improved from %.0f%% to %.0f%%.',
            $before * 100.0,
            $after * 100.0
        );
    }

    if ($after - $before >= 0.25) {
        return sprintf(
            'Adding %d balanced controls significantly increases success probability from %.0f%% to %.0f%% while keeping tail risk moderate.',
            $n,
            $before * 100.0,
            $after * 100.0
        );
    }

    return sprintf(
        'Recommended %d control(s) raise meeting-target probability from %.0f%% to %.0f%%.',
        $n,
        $before * 100.0,
        $after * 100.0
    );
}

/**
 * Pure-function search for tests (no DB).
 *
 * @param array<int, array<string, mixed>> $base_specs
 * @param array{L: float, I: float} $target_ce
 * @param array<string, mixed> $config
 * @return array<string, mixed>
 */
function control_opt_search_in_memory(
    array $base_specs,
    array $target_ce,
    float $residual_target,
    float $baseline_ce_l,
    float $baseline_ce_i,
    float $current_gap_total,
    array $config = []
): array {
    $config = control_opt_normalize_config($config);
    $pool = control_opt_resolve_candidate_pool($config['control_candidates'], null, $config);
    $prob_threshold = (float) $config['probability_threshold'];

    $sim_options = [
        'iterations' => (int) $config['iterations'],
        'uncertainty_factor' => (float) $config['uncertainty_factor'],
    ];
    if ($config['seed'] !== null) {
        $sim_options['seed'] = (int) $config['seed'];
    }

    $baseline_sim = ce_monte_carlo_run_simulation(
        $base_specs,
        $residual_target,
        $baseline_ce_l,
        $baseline_ce_i,
        $sim_options
    );

    if ($current_gap_total <= CE_TARGET_GAP_THRESHOLD_ON_TRACK
        && (float) ($baseline_sim['probability_meeting_target'] ?? 0) >= $prob_threshold) {
        return [
            'status' => 'already_optimal',
            'baseline' => $baseline_sim,
            'solutions' => [],
        ];
    }

    $current_rows = [];
    foreach ($base_specs as $idx => $spec) {
        $current_rows[] = [
            'control_id' => (int) ($spec['control_id'] ?? ($idx + 1)),
            'effectiveness_likelihood' => (float) ($spec['mean_l'] ?? 0),
            'effectiveness_impact' => (float) ($spec['mean_i'] ?? 0),
            'ce_confidence' => $spec['confidence'] ?? null,
        ];
    }

    $evaluated = [];
    for ($k = 1; $k <= (int) $config['max_controls']; $k++) {
        foreach (control_opt_generate_combinations($pool, $k) as $combination) {
            $det = control_opt_evaluate_deterministic($current_rows, $combination, $target_ce);
            if (!$det['deterministic_pass']) {
                continue;
            }
            $sim = control_opt_evaluate_monte_carlo(
                $base_specs,
                $combination,
                $residual_target,
                (float) $det['ce_l'],
                (float) $det['ce_i'],
                $sim_options
            );
            $prob = (float) ($sim['probability_meeting_target'] ?? 0);
            if ($prob < $prob_threshold) {
                continue;
            }
            $evaluated[] = [
                'combination' => $combination,
                'score' => control_opt_score_combination($combination, $sim, $residual_target),
                'probability_meeting_target' => $prob,
                'deterministic' => $det,
                'simulation' => $sim,
                'cost_score' => control_opt_combination_cost($combination),
                'num_controls' => count($combination),
            ];
        }
    }

    usort($evaluated, static fn (array $a, array $b) => ($b['score'] ?? 0) <=> ($a['score'] ?? 0));

    return [
        'status' => $evaluated === [] ? 'no_solution' : 'solution_found',
        'baseline' => $baseline_sim,
        'solutions' => array_map('control_opt_format_solution', $evaluated),
    ];
}
