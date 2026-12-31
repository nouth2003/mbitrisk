<?php

declare(strict_types=1);

/**
 * Portfolio CE Uncertainty Assessment Engine (CRO view).
 *
 * Reuses Target Gap Engine + Monte Carlo engine only — no duplicate CE math.
 */

require_once __DIR__ . '/ce_monte_carlo_engine.php';
require_once __DIR__ . '/ce_target_gap_engine.php';

const CE_PORTFOLIO_UNCERTAINTY_ENGINE_VERSION = 'ce_uncertainty_portfolio_v1';
const CE_PORTFOLIO_UNCERTAINTY_DEFAULT_LIMIT = 500;
const CE_PORTFOLIO_UNCERTAINTY_DEFAULT_ITERATIONS = 500;
const CE_PORTFOLIO_UNCERTAINTY_FALSE_CONFIDENCE_PROB = 0.70;
const CE_PORTFOLIO_UNCERTAINTY_CRITICAL_PROB = 0.50;
const CE_PORTFOLIO_UNCERTAINTY_TAIL_RATIO_HIGH = 3.0;
const CE_PORTFOLIO_UNCERTAINTY_HIGH_CONFIDENCE = 0.80;
const CE_PORTFOLIO_UNCERTAINTY_MEDIUM_CONFIDENCE = 0.50;
const CE_PORTFOLIO_UNCERTAINTY_MAX_RUNTIME_SEC = 120;

/**
 * Portfolio uncertainty assessment across active risks.
 *
 * @param array<string, mixed> $options limit, iterations, min_probability, only_active, seed, uncertainty_factor
 * @return array<string, mixed>
 */
function get_portfolio_ce_uncertainty(array $options = []): array
{
    static $cache = [];

    $normalized = ce_portfolio_uncertainty_normalize_options($options);
    $cache_key = md5(json_encode($normalized));
    if (isset($cache[$cache_key])) {
        return $cache[$cache_key];
    }

    $started = microtime(true);
    $deadline = $started + (float) ($normalized['max_runtime_sec'] ?? CE_PORTFOLIO_UNCERTAINTY_MAX_RUNTIME_SEC);

    $risk_ids = ce_portfolio_uncertainty_load_risk_ids($normalized);
    $sim_options = [
        'iterations' => (int) $normalized['iterations'],
        'uncertainty_factor' => (float) ($normalized['uncertainty_factor'] ?? CE_MONTE_CARLO_DEFAULT_UNCERTAINTY),
        'model' => (string) ($normalized['model'] ?? 'truncated_normal'),
    ];
    if (isset($normalized['seed'])) {
        $sim_options['seed'] = (int) $normalized['seed'];
    }

    $risks = [];
    $min_prob = (float) $normalized['min_probability'];

    foreach ($risk_ids as $internal_id) {
        if (microtime(true) >= $deadline) {
            break;
        }

        $row = ce_portfolio_uncertainty_assess_risk((int) $internal_id, $sim_options);
        if ($row === null) {
            continue;
        }
        if ($min_prob > 0.0 && (float) ($row['simulation']['probability_meeting_target'] ?? 0) < $min_prob) {
            continue;
        }
        $risks[] = $row;
    }

    $payload = [
        'engine_version' => CE_PORTFOLIO_UNCERTAINTY_ENGINE_VERSION,
        'generated_at' => date('c'),
        'options' => $normalized,
        'summary' => ce_portfolio_uncertainty_build_summary($risks),
        'risks' => $risks,
        'top_uncertain_risks' => ce_portfolio_uncertainty_build_rankings($risks, (int) ($normalized['top_n'] ?? 15)),
        'insights' => ce_portfolio_uncertainty_build_insights($risks),
        'simulation_meta' => [
            'iterations' => (int) $normalized['iterations'],
            'risks_requested' => count($risk_ids),
            'risks_assessed' => count($risks),
            'runtime_sec' => round(microtime(true) - $started, 3),
            'timed_out' => microtime(true) >= $deadline,
        ],
    ];

    $cache[$cache_key] = $payload;

    return $payload;
}

/**
 * @param array<string, mixed> $options
 * @return array<string, mixed>
 */
function ce_portfolio_uncertainty_normalize_options(array $options): array
{
    return [
        'limit' => max(0, (int) ($options['limit'] ?? CE_PORTFOLIO_UNCERTAINTY_DEFAULT_LIMIT)),
        'iterations' => max(10, (int) ($options['iterations'] ?? CE_PORTFOLIO_UNCERTAINTY_DEFAULT_ITERATIONS)),
        'min_probability' => max(0.0, min(1.0, (float) ($options['min_probability'] ?? 0.0))),
        'only_active' => !array_key_exists('only_active', $options) || (bool) $options['only_active'],
        'top_n' => max(1, min(50, (int) ($options['top_n'] ?? 15))),
        'uncertainty_factor' => (float) ($options['uncertainty_factor'] ?? CE_MONTE_CARLO_DEFAULT_UNCERTAINTY),
        'model' => (string) ($options['model'] ?? 'truncated_normal'),
        'seed' => $options['seed'] ?? null,
        'max_runtime_sec' => max(5, (int) ($options['max_runtime_sec'] ?? CE_PORTFOLIO_UNCERTAINTY_MAX_RUNTIME_SEC)),
    ];
}

/**
 * @param array<string, mixed> $normalized
 * @return array<int, int>
 */
function ce_portfolio_uncertainty_load_risk_ids(array $normalized): array
{
    $db = db_open();
    $sql = 'SELECT id FROM risks';
    if (!empty($normalized['only_active'])) {
        $sql .= " WHERE status != 'Closed'";
    }
    $sql .= ' ORDER BY id ASC';
    $limit = (int) ($normalized['limit'] ?? 0);
    if ($limit > 0) {
        $sql .= ' LIMIT ' . $limit;
    }
    $ids = array_map('intval', $db->query($sql)->fetchAll(PDO::FETCH_COLUMN) ?: []);
    db_close($db);

    return $ids;
}

/**
 * Assess one risk (single Monte Carlo invocation per request).
 *
 * @param array<string, mixed> $sim_options
 * @return array<string, mixed>|null
 */
function ce_portfolio_uncertainty_assess_risk(int $internal_id, array $sim_options): ?array
{
    if ($internal_id <= 0) {
        return null;
    }

    $simulation = simulate_risk_ce($internal_id, $sim_options);
    if ($simulation === false) {
        return null;
    }

    $gap = [
        'status' => (string) ($simulation['deterministic_gap']['status'] ?? ''),
        'gap' => [
            'total' => (float) ($simulation['deterministic_gap']['gap_total'] ?? 0),
            'total_pct' => (float) ($simulation['deterministic_gap']['gap_total_pct'] ?? 0),
        ],
        'residual' => [
            'current' => (float) ($simulation['current_deterministic']['residual'] ?? 0),
            'target' => (float) ($simulation['target']['residual'] ?? 0),
        ],
    ];

    return ce_portfolio_uncertainty_shape_risk_row($simulation, $gap);
}

/**
 * @param array<string, mixed> $simulation
 * @param array<string, mixed> $gap
 * @return array<string, mixed>
 */
function ce_portfolio_uncertainty_shape_risk_row(array $simulation, array $gap): array
{
    $display_id = (int) ($simulation['risk_id'] ?? 0);
    $residual_dist = (array) ($simulation['residual_distribution'] ?? []);
    $prob = (float) ($simulation['probability_meeting_target'] ?? 0);
    $p50 = (float) ($residual_dist['p50'] ?? 0);
    $p90 = (float) ($residual_dist['p90'] ?? 0);
    $p95 = (float) ($residual_dist['p95'] ?? ($simulation['downside_risk']['worst_case_p95'] ?? 0));
    $p99 = (float) ($residual_dist['p99'] ?? ($simulation['downside_risk']['worst_case_p99'] ?? 0));

    $det_status = (string) ($gap['status'] ?? ($simulation['deterministic_gap']['status'] ?? ''));
    $residual_current = (float) ($gap['residual']['current'] ?? ($simulation['current_deterministic']['residual'] ?? 0));
    $residual_target = (float) ($gap['residual']['target'] ?? ($simulation['target']['residual'] ?? 0));
    $gap_total = (float) ($gap['gap']['total'] ?? ($simulation['deterministic_gap']['gap_total'] ?? 0));

    $analysis = ce_portfolio_uncertainty_analyze_flags(
        $det_status,
        $prob,
        $p95,
        $residual_target
    );

    $validation = (array) ($simulation['validation'] ?? []);
    $det_residual = (float) ($validation['deterministic_residual'] ?? $residual_current);
    $sim_mean = (float) ($validation['simulated_residual_mean'] ?? ($residual_dist['mean'] ?? 0));

    return [
        'risk_id' => $display_id,
        'internal_id' => (int) ($simulation['internal_id'] ?? 0),
        'deterministic' => [
            'status' => $det_status,
            'gap_total' => round($gap_total, 6),
            'gap_total_pct' => (float) ($gap['gap']['total_pct'] ?? ($simulation['deterministic_gap']['gap_total_pct'] ?? 0)),
            'residual_current' => round($residual_current, 6),
            'residual_target' => round($residual_target, 6),
        ],
        'simulation' => [
            'probability_meeting_target' => $prob,
            'p50' => $p50,
            'p90' => $p90,
            'p95' => $p95,
            'p99' => $p99,
            'residual_mean' => (float) ($residual_dist['mean'] ?? 0),
        ],
        'analysis' => $analysis,
        'mismatch' => [
            'residual_drift' => round(abs($det_residual - $sim_mean), 6),
            'deterministic_vs_sim_mean' => round($det_residual - $sim_mean, 6),
        ],
        'ratio_p95_to_target' => ce_portfolio_uncertainty_tail_ratio($p95, $residual_target),
    ];
}

/**
 * @return array<string, mixed>
 */
function ce_portfolio_uncertainty_analyze_flags(
    string $deterministic_status,
    float $probability,
    float $p95_residual,
    float $target_residual
): array {
    $is_critical_det = $deterministic_status === 'critical_gap';
    $false_confidence = !$is_critical_det && $probability < CE_PORTFOLIO_UNCERTAINTY_FALSE_CONFIDENCE_PROB;
    $critical_uncertainty = $probability < CE_PORTFOLIO_UNCERTAINTY_CRITICAL_PROB;

    $ratio = ce_portfolio_uncertainty_tail_ratio($p95_residual, $target_residual);
    $tail_risk_level = 'medium';
    if ($ratio !== null && $ratio > CE_PORTFOLIO_UNCERTAINTY_TAIL_RATIO_HIGH) {
        $tail_risk_level = 'high';
    } elseif ($ratio !== null && $ratio <= 1.5) {
        $tail_risk_level = 'low';
    }

    if ($probability >= CE_PORTFOLIO_UNCERTAINTY_HIGH_CONFIDENCE) {
        $confidence_level = 'high';
    } elseif ($probability >= CE_PORTFOLIO_UNCERTAINTY_MEDIUM_CONFIDENCE) {
        $confidence_level = 'medium';
    } else {
        $confidence_level = 'low';
    }

    $messages = [];
    if ($false_confidence) {
        $messages[] = sprintf(
            'Deterministic model indicates acceptable risk (%s), but simulation shows only %s chance of meeting target.',
            $deterministic_status,
            number_format($probability * 100.0, 0) . '%'
        );
    }
    if ($critical_uncertainty) {
        $messages[] = 'Critical uncertainty — less than 50% probability of achieving target posture.';
    }
    if ($tail_risk_level === 'high' && $ratio !== null) {
        $messages[] = sprintf('High tail risk — P95 residual is %.1f× target.', $ratio);
    }

    return [
        'confidence_level' => $confidence_level,
        'tail_risk_level' => $tail_risk_level,
        'false_confidence' => $false_confidence,
        'false_confidence_flag' => $false_confidence,
        'critical_uncertainty' => $critical_uncertainty,
        'messages' => $messages,
    ];
}

function ce_portfolio_uncertainty_tail_ratio(float $p95, float $target_residual): ?float
{
    if ($target_residual <= 1e-9) {
        return $p95 > 1e-9 ? INF : 0.0;
    }

    return round($p95 / $target_residual, 2);
}

/**
 * @param array<int, array<string, mixed>> $risks
 * @return array<string, mixed>
 */
function ce_portfolio_uncertainty_build_summary(array $risks): array
{
    $total = count($risks);
    $dist = ['high_confidence' => 0, 'medium_confidence' => 0, 'low_confidence' => 0];
    $false_confidence = 0;
    $high_tail = 0;
    $critical = 0;
    $prob_sum = 0.0;

    foreach ($risks as $row) {
        $analysis = (array) ($row['analysis'] ?? []);
        $prob = (float) ($row['simulation']['probability_meeting_target'] ?? 0);
        $prob_sum += $prob;

        $level = (string) ($analysis['confidence_level'] ?? 'low');
        if ($level === 'high') {
            $dist['high_confidence']++;
        } elseif ($level === 'medium') {
            $dist['medium_confidence']++;
        } else {
            $dist['low_confidence']++;
        }

        if (!empty($analysis['false_confidence'])) {
            $false_confidence++;
        }
        if (($analysis['tail_risk_level'] ?? '') === 'high') {
            $high_tail++;
        }
        if (!empty($analysis['critical_uncertainty'])) {
            $critical++;
        }
    }

    return [
        'total_risks' => $total,
        'avg_probability_meeting_target' => $total > 0 ? round($prob_sum / $total, 4) : 0.0,
        'probability_distribution' => $dist,
        'false_confidence_count' => $false_confidence,
        'high_tail_risk_count' => $high_tail,
        'critical_uncertainty_count' => $critical,
        'pct_high_confidence' => $total > 0 ? round(($dist['high_confidence'] / $total) * 100.0, 1) : 0.0,
        'pct_medium_confidence' => $total > 0 ? round(($dist['medium_confidence'] / $total) * 100.0, 1) : 0.0,
        'pct_low_confidence' => $total > 0 ? round(($dist['low_confidence'] / $total) * 100.0, 1) : 0.0,
    ];
}

/**
 * @param array<int, array<string, mixed>> $risks
 * @return array<int, array<string, mixed>>
 */
function ce_portfolio_uncertainty_build_rankings(array $risks, int $top_n): array
{
    if ($risks === []) {
        return [];
    }

    $ranked = $risks;

    usort($ranked, static function (array $a, array $b): int {
        $pa = (float) ($a['simulation']['probability_meeting_target'] ?? 1);
        $pb = (float) ($b['simulation']['probability_meeting_target'] ?? 1);
        if (abs($pa - $pb) > 1e-9) {
            return $pa <=> $pb;
        }
        $ta = (float) ($a['simulation']['p95'] ?? 0);
        $tb = (float) ($b['simulation']['p95'] ?? 0);
        if (abs($ta - $tb) > 1e-9) {
            return $tb <=> $ta;
        }

        return ((float) ($b['deterministic']['gap_total'] ?? 0)) <=> ((float) ($a['deterministic']['gap_total'] ?? 0));
    });

    $out = [];
    foreach (array_slice($ranked, 0, $top_n) as $row) {
        $prob = (float) ($row['simulation']['probability_meeting_target'] ?? 0);
        $analysis = (array) ($row['analysis'] ?? []);
        $reason = 'Elevated uncertainty relative to target';
        if (!empty($analysis['critical_uncertainty'])) {
            $reason = 'High probability of target failure';
        } elseif (!empty($analysis['false_confidence'])) {
            $reason = 'Deterministic OK but simulation FAIL';
        } elseif (($analysis['tail_risk_level'] ?? '') === 'high') {
            $reason = 'Material tail risk under adverse scenarios';
        } elseif ($prob >= CE_PORTFOLIO_UNCERTAINTY_HIGH_CONFIDENCE) {
            $reason = 'Likely meeting target under uncertainty';
        }

        $out[] = [
            'risk_id' => (int) ($row['risk_id'] ?? 0),
            'probability' => $prob,
            'p95' => (float) ($row['simulation']['p95'] ?? 0),
            'target' => (float) ($row['deterministic']['residual_target'] ?? 0),
            'gap_total' => (float) ($row['deterministic']['gap_total'] ?? 0),
            'deterministic_status' => (string) ($row['deterministic']['status'] ?? ''),
            'false_confidence' => !empty($analysis['false_confidence']),
            'tail_risk_level' => (string) ($analysis['tail_risk_level'] ?? ''),
            'reason' => $reason,
        ];
    }

    return $out;
}

/**
 * @param array<int, array<string, mixed>> $risks
 * @return array<int, string>
 */
function ce_portfolio_uncertainty_build_insights(array $risks): array
{
    $summary = ce_portfolio_uncertainty_build_summary($risks);
    $insights = [];
    $total = (int) ($summary['total_risks'] ?? 0);

    if ($total === 0) {
        return ['No assessable risks with defined target CE constraints were found.'];
    }

    $false_n = (int) ($summary['false_confidence_count'] ?? 0);
    if ($false_n > 0) {
        $insights[] = sprintf(
            '%d risk(s) appear acceptable under deterministic scoring but fail under uncertainty simulation.',
            $false_n
        );
    }

    $high_tail = (int) ($summary['high_tail_risk_count'] ?? 0);
    if ($high_tail > 10) {
        $insights[] = 'Portfolio contains significant downside exposure — more than ten risks show high tail risk (P95 > 3× target).';
    } elseif ($high_tail > 0) {
        $insights[] = sprintf(
            '%d risk(s) exhibit high tail risk; stress-test controls on the worst cases first.',
            $high_tail
        );
    }

    $avg_prob = (float) ($summary['avg_probability_meeting_target'] ?? 0);
    if ($avg_prob < CE_PORTFOLIO_UNCERTAINTY_FALSE_CONFIDENCE_PROB) {
        $insights[] = sprintf(
            'Current control environment has low confidence in achieving target risk posture (portfolio average %.0f%% probability of meeting target).',
            $avg_prob * 100.0
        );
    } elseif ($avg_prob >= CE_PORTFOLIO_UNCERTAINTY_HIGH_CONFIDENCE) {
        $insights[] = 'Portfolio-wide probability of meeting targets is strong under uncertainty analysis.';
    }

    $critical = (int) ($summary['critical_uncertainty_count'] ?? 0);
    if ($critical > 0) {
        $insights[] = sprintf(
            '%d risk(s) have critical uncertainty (<50%% probability of meeting target) and need immediate remediation focus.',
            $critical
        );
    }

    $dist = (array) ($summary['probability_distribution'] ?? []);
    $low = (int) ($dist['low_confidence'] ?? 0);
    if ($low > 0 && $total > 0 && ($low / $total) >= 0.25) {
        $insights[] = sprintf(
            '%.0f%% of assessed risks are unlikely to meet target under simulation — prioritize control uplift.',
            ($low / $total) * 100.0
        );
    }

    if ($insights === []) {
        $insights[] = 'Portfolio uncertainty profile is broadly aligned with deterministic target gap analysis.';
    }

    return $insights;
}

/**
 * Adapt engine payload to legacy portfolio uncertainty dashboard shape.
 *
 * @param array<string, mixed> $engine
 * @return array<string, mixed>
 */
function ce_portfolio_uncertainty_to_legacy_portfolio(array $engine): array
{
    $summary = (array) ($engine['summary'] ?? []);
    $dist = (array) ($summary['probability_distribution'] ?? []);
    $total = (int) ($summary['total_risks'] ?? 0);

    $rows = [];
    foreach ((array) ($engine['risks'] ?? []) as $row) {
        if (!is_array($row)) {
            continue;
        }
        $rows[] = [
            'risk_id' => (int) ($row['risk_id'] ?? 0),
            'probability_meeting_target' => (float) ($row['simulation']['probability_meeting_target'] ?? 0),
            'residual_p95' => (float) ($row['simulation']['p95'] ?? 0),
            'residual_p99' => (float) ($row['simulation']['p99'] ?? 0),
            'target_residual' => (float) ($row['deterministic']['residual_target'] ?? 0),
            'ratio_to_target' => $row['ratio_p95_to_target'] ?? null,
            'deterministic_status' => (string) ($row['deterministic']['status'] ?? ''),
            'tail_risk_level' => (string) ($row['analysis']['tail_risk_level'] ?? ''),
            'false_security' => !empty($row['analysis']['false_confidence']),
        ];
    }

    return [
        'engine_version' => (string) ($engine['engine_version'] ?? CE_PORTFOLIO_UNCERTAINTY_ENGINE_VERSION),
        'generated_at' => (string) ($engine['generated_at'] ?? date('c')),
        'summary' => array_merge($summary, [
            'risks_simulated' => $total,
            'pct_safe' => (float) ($summary['pct_high_confidence'] ?? 0),
            'pct_moderate' => (float) ($summary['pct_medium_confidence'] ?? 0),
            'pct_at_risk' => (float) ($summary['pct_low_confidence'] ?? 0),
            'high_tail_count' => (int) ($summary['high_tail_risk_count'] ?? 0),
            'false_security_count' => (int) ($summary['false_confidence_count'] ?? 0),
            'avg_probability_meeting_target' => (float) ($summary['avg_probability_meeting_target'] ?? 0),
        ]),
        'risk_rows' => $rows,
        'probability_buckets' => [
            'safe' => (int) ($dist['high_confidence'] ?? 0),
            'moderate' => (int) ($dist['medium_confidence'] ?? 0),
            'at_risk' => (int) ($dist['low_confidence'] ?? 0),
        ],
        'insights' => (array) ($engine['insights'] ?? []),
        'top_uncertain_risks' => (array) ($engine['top_uncertain_risks'] ?? []),
        'simulation_meta' => (array) ($engine['simulation_meta'] ?? []),
    ];
}
