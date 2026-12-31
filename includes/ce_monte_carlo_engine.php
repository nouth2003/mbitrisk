<?php

declare(strict_types=1);

/**
 * Monte Carlo CE Simulation — probabilistic control effectiveness (read-only).
 *
 * Integrates with Target Gap Engine (target_gap_v2) for deterministic baselines
 * and target constraints. Does not write to DB or mutate CE values.
 */

require_once __DIR__ . '/ce_target_gap_engine.php';
require_once __DIR__ . '/ce_pipeline.php';

const CE_MONTE_CARLO_ENGINE_VERSION = 'monte_carlo_v1';
const CE_MONTE_CARLO_DEFAULT_ITERATIONS = 1000;
const CE_MONTE_CARLO_DEFAULT_UNCERTAINTY = 0.2;
const CE_MONTE_CARLO_PROB_GREEN = 0.80;
const CE_MONTE_CARLO_PROB_YELLOW = 0.50;

/** @var int|null */
$GLOBALS['ce_monte_carlo_rng_seed'] = null;

/**
 * @param array<string, mixed> $options
 */
function ce_monte_carlo_init_rng(array $options = []): void
{
    if (array_key_exists('seed', $options) && $options['seed'] !== null) {
        $GLOBALS['ce_monte_carlo_rng_seed'] = (int) $options['seed'];
        mt_srand((int) $options['seed']);
    }
}

/**
 * Standard normal sample (Box–Muller).
 */
function ce_monte_carlo_randn(): float
{
    static $spare = null;
    static $has_spare = false;

    if ($has_spare) {
        $has_spare = false;

        return $spare;
    }

    $u1 = max(1e-12, (float) mt_rand() / (float) mt_getrandmax());
    $u2 = (float) mt_rand() / (float) mt_getrandmax();
    $mag = sqrt(-2.0 * log($u1));
    $spare = $mag * sin(2.0 * M_PI * $u2);
    $has_spare = true;

    return $mag * cos(2.0 * M_PI * $u2);
}

/**
 * Sample one effectiveness value (truncated normal, clamped to [0, 1]).
 */
function sample_effectiveness(float $mean, float $std_dev, string $model = 'truncated_normal'): float
{
    $mean = max(0.0, min(1.0, $mean));
    $std_dev = max(0.0, $std_dev);

    if ($model === 'beta' && $mean > 1e-9 && $mean < 1.0 - 1e-9) {
        $var = min($std_dev * $std_dev, $mean * (1.0 - $mean) * 0.99);
        if ($var > 1e-12) {
            $common = ($mean * (1.0 - $mean) / $var) - 1.0;
            if ($common > 0) {
                $alpha = $mean * $common;
                $beta = (1.0 - $mean) * $common;
                if ($alpha > 0 && $beta > 0) {
                    return ce_monte_carlo_sample_beta($alpha, $beta);
                }
            }
        }
    }

    $sample = $mean + $std_dev * ce_monte_carlo_randn();

    return max(0.0, min(1.0, $sample));
}

/**
 * Beta(a,b) via Gamma ratio (simple, no external libs).
 */
function ce_monte_carlo_sample_beta(float $alpha, float $beta): float
{
    $x = ce_monte_carlo_sample_gamma($alpha);
    $y = ce_monte_carlo_sample_gamma($beta);
    if ($x + $y <= 1e-12) {
        return max(0.0, min(1.0, $alpha / ($alpha + $beta)));
    }

    return max(0.0, min(1.0, $x / ($x + $y)));
}

function ce_monte_carlo_sample_gamma(float $shape): float
{
    if ($shape < 1.0) {
        return ce_monte_carlo_sample_gamma(1.0 + $shape) * pow((float) mt_rand() / (float) mt_getrandmax(), 1.0 / $shape);
    }

    $d = $shape - 1.0 / 3.0;
    $c = 1.0 / sqrt(9.0 * $d);
    while (true) {
        $x = ce_monte_carlo_randn();
        $v = 1.0 + $c * $x;
        if ($v <= 0) {
            continue;
        }
        $v = $v * $v * $v;
        $u = (float) mt_rand() / (float) mt_getrandmax();
        if ($u < 1.0 - 0.0331 * ($x * $x) * ($x * $x)) {
            return $d * $v;
        }
        if (log($u) < 0.5 * $x * $x + $d * (1.0 - $v + log($v))) {
            return $d * $v;
        }
    }
}

/**
 * Std dev for one control axis from mean + optional confidence.
 */
function ce_monte_carlo_control_std(float $mean, ?float $confidence, float $uncertainty_factor): float
{
    $base = max(0.0, abs($mean) * $uncertainty_factor);
    if ($confidence !== null) {
        $conf = max(0.1, min(1.0, $confidence));
        $base *= (2.0 - $conf);
    }

    return min(0.5, max(0.001, $base));
}

/**
 * Aggregate CE on one axis from sampled control effectiveness values.
 *
 * @param array<int, float> $samples
 */
function ce_monte_carlo_axis_ce(array $samples): float
{
    $survival = 1.0;
    foreach ($samples as $eff) {
        $eff = max(0.0, min(1.0, (float) $eff));
        $survival *= (1.0 - $eff);
    }

    return max(0.0, min(1.0, 1.0 - $survival));
}

/**
 * @param array{likelihood: array<int, float>, impact: array<int, float>} $samples
 * @return array{CE_L: float, CE_I: float, residual: float}
 */
function compute_ce_from_samples(array $samples): array
{
    $ce_l = ce_monte_carlo_axis_ce($samples['likelihood'] ?? []);
    $ce_i = ce_monte_carlo_axis_ce($samples['impact'] ?? []);
    $residual = (1.0 - $ce_l) * (1.0 - $ce_i);

    return [
        'CE_L' => round($ce_l, 6),
        'CE_I' => round($ce_i, 6),
        'residual' => round(max(0.0, min(1.0, $residual)), 6),
    ];
}

/**
 * @param array<int, float> $values
 * @return array{mean: float, min: float, max: float, p50: float, p90: float, p95: float, p99: float, n: int}
 */
function summarize_distribution(array $values): array
{
    $values = array_values(array_map(static fn ($v) => (float) $v, $values));
    $n = count($values);
    if ($n === 0) {
        return [
            'mean' => 0.0,
            'min' => 0.0,
            'max' => 0.0,
            'p50' => 0.0,
            'p90' => 0.0,
            'p95' => 0.0,
            'p99' => 0.0,
            'n' => 0,
        ];
    }

    sort($values, SORT_NUMERIC);
    $sum = array_sum($values);

    return [
        'mean' => round($sum / $n, 6),
        'min' => round($values[0], 6),
        'max' => round($values[$n - 1], 6),
        'p50' => round(ce_monte_carlo_percentile($values, 0.50), 6),
        'p90' => round(ce_monte_carlo_percentile($values, 0.90), 6),
        'p95' => round(ce_monte_carlo_percentile($values, 0.95), 6),
        'p99' => round(ce_monte_carlo_percentile($values, 0.99), 6),
        'n' => $n,
    ];
}

/**
 * @param array<int, float> $sorted
 */
function ce_monte_carlo_percentile(array $sorted, float $p): float
{
    $n = count($sorted);
    if ($n === 0) {
        return 0.0;
    }
    if ($n === 1) {
        return (float) $sorted[0];
    }

    $p = max(0.0, min(1.0, $p));
    $idx = $p * ($n - 1);
    $lo = (int) floor($idx);
    $hi = (int) ceil($idx);
    if ($lo === $hi) {
        return (float) $sorted[$lo];
    }
    $frac = $idx - $lo;

    return (float) $sorted[$lo] * (1.0 - $frac) + (float) $sorted[$hi] * $frac;
}

/**
 * @return array<int, array{mean_l: float, mean_i: float, std_l: float, std_i: float, control_id: int}>
 */
function ce_monte_carlo_prepare_controls(int $internal_id): array
{
    $controls = ce_load_control_effectiveness($internal_id);
    $current = $controls['current'] ?? [];
    $specs = [];

    foreach ($current as $row) {
        if (!is_array($row)) {
            continue;
        }
        $cid = (int) ($row['control_id'] ?? 0);
        $mean_l = (float) ($row['effectiveness_likelihood'] ?? $row['ce_likelihood'] ?? 0);
        $mean_i = (float) ($row['effectiveness_impact'] ?? $row['ce_impact'] ?? 0);
        $conf = isset($row['ce_confidence']) && $row['ce_confidence'] !== null && $row['ce_confidence'] !== ''
            ? (float) $row['ce_confidence']
            : null;

        $specs[] = [
            'control_id' => $cid,
            'mean_l' => max(0.0, min(1.0, $mean_l)),
            'mean_i' => max(0.0, min(1.0, $mean_i)),
            'confidence' => $conf,
        ];
    }

    return $specs;
}

/**
 * Core simulation loop (testable without DB when $control_specs provided).
 *
 * @param array<int, array<string, mixed>> $control_specs
 * @param array<string, mixed> $options iterations, uncertainty_factor, model, seed
 * @return array<string, mixed>
 */
function ce_monte_carlo_run_simulation(
    array $control_specs,
    float $residual_target,
    float $deterministic_ce_l,
    float $deterministic_ce_i,
    array $options = []
): array {
    $iterations = max(10, (int) ($options['iterations'] ?? CE_MONTE_CARLO_DEFAULT_ITERATIONS));
    $uncertainty = max(0.01, min(0.9, (float) ($options['uncertainty_factor'] ?? CE_MONTE_CARLO_DEFAULT_UNCERTAINTY)));
    $model = (string) ($options['model'] ?? 'truncated_normal');
    $residual_target = max(0.0, min(1.0, $residual_target));

    ce_monte_carlo_init_rng($options);

    $residuals = [];
    $ce_l_samples = [];
    $ce_i_samples = [];
    $successes = 0;

    for ($i = 0; $i < $iterations; $i++) {
        $sampled_l = [];
        $sampled_i = [];
        foreach ($control_specs as $spec) {
            $mean_l = (float) ($spec['mean_l'] ?? 0);
            $mean_i = (float) ($spec['mean_i'] ?? 0);
            $conf = isset($spec['confidence']) ? (float) $spec['confidence'] : null;
            $std_l = ce_monte_carlo_control_std($mean_l, $conf, $uncertainty);
            $std_i = ce_monte_carlo_control_std($mean_i, $conf, $uncertainty);
            $sampled_l[] = sample_effectiveness($mean_l, $std_l, $model);
            $sampled_i[] = sample_effectiveness($mean_i, $std_i, $model);
        }

        $computed = compute_ce_from_samples(['likelihood' => $sampled_l, 'impact' => $sampled_i]);
        $residual = (float) $computed['residual'];
        $residuals[] = $residual;
        $ce_l_samples[] = (float) $computed['CE_L'];
        $ce_i_samples[] = (float) $computed['CE_I'];

        if ($residual <= $residual_target + CE_TARGET_GAP_RESIDUAL_EPS) {
            $successes++;
        }
    }

    $residual_dist = summarize_distribution($residuals);
    $prob = $iterations > 0 ? round($successes / $iterations, 4) : 0.0;
    $det_residual = (1.0 - $deterministic_ce_l) * (1.0 - $deterministic_ce_i);
    $sanity_ce_l = summarize_distribution($ce_l_samples);
    $sanity_ce_i = summarize_distribution($ce_i_samples);

    $tail_level = ce_monte_carlo_tail_risk_level($prob, $residual_dist, $residual_target);

    return [
        'probability_meeting_target' => $prob,
        'residual_distribution' => $residual_dist,
        'ce_distribution' => [
            'L' => $sanity_ce_l,
            'I' => $sanity_ce_i,
        ],
        'downside_risk' => [
            'worst_case_p95' => (float) ($residual_dist['p95'] ?? 0),
            'worst_case_p99' => (float) ($residual_dist['p99'] ?? 0),
            'tail_risk_level' => $tail_level,
        ],
        'validation' => [
            'deterministic_residual' => round($det_residual, 6),
            'simulated_residual_mean' => (float) ($residual_dist['mean'] ?? 0),
            'deterministic_ce_L' => round($deterministic_ce_l, 6),
            'simulated_ce_L_mean' => (float) ($sanity_ce_l['mean'] ?? 0),
            'deterministic_ce_I' => round($deterministic_ce_i, 6),
            'simulated_ce_I_mean' => (float) ($sanity_ce_i['mean'] ?? 0),
            'residual_drift' => round(abs($det_residual - (float) ($residual_dist['mean'] ?? 0)), 6),
        ],
        'simulation_meta' => [
            'iterations' => $iterations,
            'model' => $model,
            'uncertainty_factor' => $uncertainty,
            'controls_used' => count($control_specs),
            'residual_target' => round($residual_target, 6),
            'gap_engine_version' => CE_TARGET_GAP_ENGINE_VERSION,
            'engine_version' => CE_MONTE_CARLO_ENGINE_VERSION,
            'extensibility' => [
                'correlated_controls' => false,
                'scenario_shocks' => false,
                'stress_testing' => false,
            ],
        ],
    ];
}

/**
 * @param array<string, mixed> $residual_dist
 */
function ce_monte_carlo_tail_risk_level(float $prob, array $residual_dist, float $residual_target): string
{
    $p95 = (float) ($residual_dist['p95'] ?? 0);
    if ($prob >= CE_MONTE_CARLO_PROB_GREEN && $p95 <= $residual_target + 0.05) {
        return 'low';
    }
    if ($prob < CE_MONTE_CARLO_PROB_YELLOW || $p95 > max($residual_target * 2.0, $residual_target + 0.15)) {
        return 'high';
    }

    return 'medium';
}

/**
 * Monte Carlo simulation for one risk (integrates Target Gap Engine).
 *
 * @param int|string $risk_id
 * @param array<string, mixed> $options
 * @return array<string, mixed>|false
 */
function simulate_risk_ce($risk_id, array $options = [])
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
    if (!$has_target && empty($options['allow_no_target'])) {
        return false;
    }

    $uncertainty = (float) ($options['uncertainty_factor'] ?? CE_MONTE_CARLO_DEFAULT_UNCERTAINTY);
    $specs = ce_monte_carlo_prepare_controls($internal);
    foreach ($specs as &$spec) {
        $spec['std_l'] = ce_monte_carlo_control_std((float) $spec['mean_l'], $spec['confidence'] ?? null, $uncertainty);
        $spec['std_i'] = ce_monte_carlo_control_std((float) $spec['mean_i'], $spec['confidence'] ?? null, $uncertainty);
    }
    unset($spec);

    $ce_cur_l = (float) ($gap['ce_current']['L'] ?? 0);
    $ce_cur_i = (float) ($gap['ce_current']['I'] ?? 0);
    $residual_target = (float) ($gap['residual']['target'] ?? 0);

    $sim = ce_monte_carlo_run_simulation($specs, $residual_target, $ce_cur_l, $ce_cur_i, $options);

    return array_merge($sim, [
        'risk_id' => $display,
        'internal_id' => $internal,
        'deterministic_gap' => [
            'status' => (string) ($gap['status'] ?? ''),
            'gap_total' => (float) ($gap['gap']['total'] ?? 0),
            'gap_total_pct' => (float) ($gap['gap']['total_pct'] ?? 0),
        ],
        'target' => [
            'CE_L' => (float) ($gap['ce_target']['L'] ?? 0),
            'CE_I' => (float) ($gap['ce_target']['I'] ?? 0),
            'residual' => $residual_target,
        ],
        'current_deterministic' => [
            'CE_L' => $ce_cur_l,
            'CE_I' => $ce_cur_i,
            'residual' => (float) ($gap['residual']['current'] ?? 0),
        ],
    ]);
}

/**
 * Portfolio-level Monte Carlo summary.
 *
 * @param array<string, mixed> $filters limit, iterations, top_n, uncertainty_factor
 * @return array<string, mixed>
 */
function simulate_portfolio_ce(array $filters = []): array
{
    $limit = max(0, (int) ($filters['limit'] ?? 0));
    $top_n = max(1, (int) ($filters['top_n'] ?? 10));
    $sim_options = [
        'iterations' => (int) ($filters['iterations'] ?? CE_MONTE_CARLO_DEFAULT_ITERATIONS),
        'uncertainty_factor' => (float) ($filters['uncertainty_factor'] ?? CE_MONTE_CARLO_DEFAULT_UNCERTAINTY),
        'model' => (string) ($filters['model'] ?? 'truncated_normal'),
    ];
    if (isset($filters['seed'])) {
        $sim_options['seed'] = (int) $filters['seed'];
    }

    $db = db_open();
    $sql = 'SELECT id FROM risks ORDER BY id ASC';
    if ($limit > 0) {
        $sql .= ' LIMIT ' . $limit;
    }
    $ids = array_map('intval', $db->query($sql)->fetchAll(PDO::FETCH_COLUMN) ?: []);
    db_close($db);

    $simulated = [];
    $prob_sum = 0.0;
    $residual_mean_sum = 0.0;
    $p95_sum = 0.0;
    $meeting_count = 0;

    foreach ($ids as $internal) {
        $result = simulate_risk_ce($internal, $sim_options);
        if ($result === false) {
            continue;
        }
        $prob = (float) ($result['probability_meeting_target'] ?? 0);
        $prob_sum += $prob;
        $res_mean = (float) ($result['residual_distribution']['mean'] ?? 0);
        $residual_mean_sum += $res_mean;
        $p95 = (float) ($result['residual_distribution']['p95'] ?? 0);
        $p95_sum += $p95;
        if ($prob >= CE_MONTE_CARLO_PROB_GREEN) {
            $meeting_count++;
        }

        $target_residual = (float) ($result['target']['residual'] ?? 0);
        $p99 = (float) ($result['downside_risk']['worst_case_p99'] ?? ($result['residual_distribution']['p99'] ?? 0));
        $ratio = $target_residual > 1e-9 ? round($p95 / $target_residual, 2) : null;
        $det_status = (string) ($result['deterministic_gap']['status'] ?? '');

        $simulated[] = [
            'risk_id' => (int) ($result['risk_id'] ?? $internal),
            'probability_meeting_target' => $prob,
            'residual_mean' => $res_mean,
            'residual_p95' => $p95,
            'residual_p99' => $p99,
            'target_residual' => round($target_residual, 6),
            'ratio_to_target' => $ratio,
            'tail_risk_level' => (string) ($result['downside_risk']['tail_risk_level'] ?? ''),
            'deterministic_status' => $det_status,
            'deterministic_ok' => in_array($det_status, ['on_track', 'under_control'], true),
            'false_security' => in_array($det_status, ['on_track', 'under_control'], true)
                && $prob < 0.70,
        ];
    }

    $n = count($simulated);
    $by_prob = $simulated;
    usort($by_prob, static fn (array $a, array $b) => ($a['probability_meeting_target'] ?? 1) <=> ($b['probability_meeting_target'] ?? 1));

    $by_tail = $simulated;
    usort($by_tail, static fn (array $a, array $b) => ($b['residual_p95'] ?? 0) <=> ($a['residual_p95'] ?? 0));

    $portfolio_p95 = $n > 0 ? max(array_column($simulated, 'residual_p95')) : 0.0;
    $bucket_safe = 0;
    $bucket_moderate = 0;
    $bucket_at_risk = 0;
    $high_tail_count = 0;
    $false_security_count = 0;

    foreach ($simulated as $row) {
        $p = (float) ($row['probability_meeting_target'] ?? 0);
        if ($p >= CE_MONTE_CARLO_PROB_GREEN) {
            $bucket_safe++;
        } elseif ($p >= CE_MONTE_CARLO_PROB_YELLOW) {
            $bucket_moderate++;
        } else {
            $bucket_at_risk++;
        }
        if (($row['tail_risk_level'] ?? '') === 'high'
            || (is_numeric($row['ratio_to_target'] ?? null) && (float) $row['ratio_to_target'] > 3.0)) {
            $high_tail_count++;
        }
        if (!empty($row['false_security'])) {
            $false_security_count++;
        }
    }

    return [
        'engine_version' => CE_MONTE_CARLO_ENGINE_VERSION,
        'summary' => [
            'risks_simulated' => $n,
            'pct_probabilistic_on_track' => $n > 0 ? round(($meeting_count / $n) * 100.0, 1) : 0.0,
            'avg_probability_meeting_target' => $n > 0 ? round($prob_sum / $n, 4) : 0.0,
            'expected_residual_risk' => $n > 0 ? round($residual_mean_sum / $n, 4) : 0.0,
            'avg_residual_p95' => $n > 0 ? round($p95_sum / $n, 4) : 0.0,
            'worst_case_portfolio_p95' => round($portfolio_p95, 4),
            'pct_safe' => $n > 0 ? round(($bucket_safe / $n) * 100.0, 1) : 0.0,
            'pct_moderate' => $n > 0 ? round(($bucket_moderate / $n) * 100.0, 1) : 0.0,
            'pct_at_risk' => $n > 0 ? round(($bucket_at_risk / $n) * 100.0, 1) : 0.0,
            'high_tail_count' => $high_tail_count,
            'false_security_count' => $false_security_count,
        ],
        'risk_rows' => $by_prob,
        'worst_risks' => array_slice($by_prob, 0, $top_n),
        'tail_risks' => array_slice($by_tail, 0, $top_n),
        'probability_buckets' => [
            'safe' => $bucket_safe,
            'moderate' => $bucket_moderate,
            'at_risk' => $bucket_at_risk,
        ],
        'simulation_meta' => $sim_options,
        'generated_at' => date('c'),
    ];
}
