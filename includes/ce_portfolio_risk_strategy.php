<?php

declare(strict_types=1);

/**
 * CRO-level Portfolio Risk Strategy — aggregation on Target Gap Engine (read-only).
 *
 * Answers: "Are we on track to meet risk targets, and where should we act first?"
 */

require_once __DIR__ . '/ce_target_gap_engine.php';

const CE_PORTFOLIO_STRATEGY_VERSION = 'portfolio_strategy_v1';

/**
 * Collect enriched gap rows for all risks with a target constraint.
 *
 * @param array<string, mixed> $filters
 * @return array<int, array<string, mixed>>
 */
function ce_portfolio_strategy_collect_rows(array $filters = []): array
{
    $limit = max(0, (int) ($filters['limit'] ?? 0));

    $db = db_open();
    $target_filter = '';
    if (function_exists('field_exists_in_table') && field_exists_in_table('target_ce_baseline_l', 'risk_scoring')) {
        $target_filter = ' AND (rs.target_ce_baseline_l > 0 OR rs.target_ce_baseline_i > 0'
            . (field_exists_in_table('ce_l_target', 'risk_scoring')
                ? ' OR rs.ce_l_target > 0 OR rs.ce_i_target > 0' : '')
            . ')';
    }
    $sql = 'SELECT rs.id AS internal_id, rs.calculated_risk AS inherent_score
        FROM risk_scoring rs
        INNER JOIN risks r ON r.id = rs.id AND r.status != \'Closed\''
        . $target_filter
        . ' ORDER BY rs.id ASC';
    if ($limit > 0) {
        $sql .= ' LIMIT ' . $limit;
    }
    $scoring_rows = $db->query($sql)->fetchAll(PDO::FETCH_ASSOC) ?: [];
    db_close($db);

    $out = [];
    foreach ($scoring_rows as $scoring) {
        $internal = (int) ($scoring['internal_id'] ?? 0);
        if ($internal <= 0) {
            continue;
        }

        $gap = get_risk_target_gap($internal);
        if ($gap === false) {
            continue;
        }

        $has_target = ((float) ($gap['ce_target']['L'] ?? 0) > 0)
            || ((float) ($gap['ce_target']['I'] ?? 0) > 0)
            || ((float) ($gap['ce_target']['total'] ?? 0) > 0);
        if (!$has_target) {
            continue;
        }

        $gap_l = (float) ($gap['gap']['L'] ?? 0);
        $gap_i = (float) ($gap['gap']['I'] ?? 0);
        $dominant_axis = abs($gap_l - $gap_i) < 1e-6
            ? 'balanced'
            : ($gap_l > $gap_i ? 'likelihood' : 'impact');

        $ce_tgt_l = (float) ($gap['ce_target']['L'] ?? 0);
        $ce_tgt_i = (float) ($gap['ce_target']['I'] ?? 0);
        $ce_cur_l = (float) ($gap['ce_current']['L'] ?? 0);
        $ce_cur_i = (float) ($gap['ce_current']['I'] ?? 0);
        $controls = (int) ($gap['ce_current']['controls_used'] ?? 0);

        $unrealistic = (max($ce_tgt_l, $ce_tgt_i) > 0.9)
            && (max($ce_cur_l, $ce_cur_i) < 0.3);

        $out[] = [
            'risk_id' => (int) ($gap['risk_id'] ?? $internal),
            'internal_id' => $internal,
            'status' => (string) ($gap['status'] ?? ''),
            'gap_L' => $gap_l,
            'gap_I' => $gap_i,
            'gap_total' => (float) ($gap['gap']['total'] ?? 0),
            'gap_total_pct' => (float) ($gap['gap']['total_pct'] ?? 0),
            'risk_score_gap' => $gap['risk_score_gap'],
            'dominant_axis' => $dominant_axis,
            'controls_used' => $controls,
            'ce_current_L' => $ce_cur_l,
            'ce_current_I' => $ce_cur_i,
            'ce_target_L' => $ce_tgt_l,
            'ce_target_I' => $ce_tgt_i,
            'inherent_score' => max(0.0, (float) ($scoring['inherent_score'] ?? 0)),
            'unrealistic_target' => $unrealistic,
            'payload' => $gap,
        ];
    }

    return $out;
}

/**
 * @param array<int, array<string, mixed>> $rows
 * @return array<string, mixed>
 */
function ce_portfolio_strategy_systemic_insights(array $rows): array
{
    $insights = [];
    $n = count($rows);
    if ($n === 0) {
        return $insights;
    }

    $l_dom = 0;
    $i_dom = 0;
    foreach ($rows as $row) {
        $axis = (string) ($row['dominant_axis'] ?? '');
        if ($axis === 'likelihood') {
            $l_dom++;
        } elseif ($axis === 'impact') {
            $i_dom++;
        }
    }
    $l_pct = round(($l_dom / $n) * 100.0, 1);
    $i_pct = round(($i_dom / $n) * 100.0, 1);
    if ($l_dom >= $i_dom && $l_dom > 0) {
        $insights[] = [
            'type' => 'axis_dominance',
            'severity' => $l_pct >= 50 ? 'high' : 'medium',
            'message' => sprintf('Likelihood gaps dominate in %s%% of risks (%d of %d).', number_format($l_pct, 1), $l_dom, $n),
            'data' => ['likelihood_pct' => $l_pct, 'impact_pct' => $i_pct, 'likelihood_count' => $l_dom, 'impact_count' => $i_dom],
        ];
    } elseif ($i_dom > 0) {
        $insights[] = [
            'type' => 'axis_dominance',
            'severity' => $i_pct >= 50 ? 'high' : 'medium',
            'message' => sprintf('Impact gaps dominate in %s%% of risks (%d of %d).', number_format($i_pct, 1), $i_dom, $n),
            'data' => ['likelihood_pct' => $l_pct, 'impact_pct' => $i_pct, 'likelihood_count' => $l_dom, 'impact_count' => $i_dom],
        ];
    }

    $low_ctrl = [];
    $high_ctrl = [];
    foreach ($rows as $row) {
        if ((int) ($row['controls_used'] ?? 0) < 2) {
            $low_ctrl[] = (float) ($row['gap_total'] ?? 0);
        } else {
            $high_ctrl[] = (float) ($row['gap_total'] ?? 0);
        }
    }
    if ($low_ctrl !== [] && $high_ctrl !== []) {
        $avg_low = array_sum($low_ctrl) / count($low_ctrl);
        $avg_high = array_sum($high_ctrl) / count($high_ctrl);
        $multiplier = $avg_high > 1e-9 ? round($avg_low / $avg_high, 1) : 0.0;
        if ($multiplier >= 1.2) {
            $insights[] = [
                'type' => 'control_coverage',
                'severity' => $multiplier >= 2.0 ? 'high' : 'medium',
                'message' => sprintf(
                    'Risks with fewer than 2 controls have %.1fx higher average residual gap (%d risks).',
                    $multiplier,
                    count($low_ctrl)
                ),
                'data' => [
                    'low_control_count' => count($low_ctrl),
                    'avg_gap_low_controls' => round($avg_low, 4),
                    'avg_gap_high_controls' => round($avg_high, 4),
                    'gap_multiplier' => $multiplier,
                ],
            ];
        }
    }

    $unrealistic = array_values(array_filter($rows, static fn (array $r): bool => !empty($r['unrealistic_target'])));
    if ($unrealistic !== []) {
        $insights[] = [
            'type' => 'target_realism',
            'severity' => count($unrealistic) >= max(3, (int) ceil($n * 0.1)) ? 'high' : 'medium',
            'message' => sprintf(
                'Unrealistic targets detected in %d risk(s) (CE target >90%% with current CE <30%%).',
                count($unrealistic)
            ),
            'data' => [
                'count' => count($unrealistic),
                'risk_ids' => array_map(static fn (array $r) => (int) ($r['risk_id'] ?? 0), array_slice($unrealistic, 0, 20)),
            ],
        ];
    }

    $critical = array_values(array_filter($rows, static fn (array $r): bool => ($r['status'] ?? '') === 'critical_gap'));
    if ($critical !== []) {
        $crit_gap_sum = array_sum(array_map(static fn (array $r) => (float) ($r['gap_total'] ?? 0), $critical));
        $total_gap_sum = array_sum(array_map(static fn (array $r) => (float) ($r['gap_total'] ?? 0), $rows));
        $share = $total_gap_sum > 1e-9 ? round(($crit_gap_sum / $total_gap_sum) * 100.0, 1) : 0.0;
        $insights[] = [
            'type' => 'critical_concentration',
            'severity' => 'high',
            'message' => sprintf(
                '%d critical-gap risks account for %s%% of portfolio residual gap.',
                count($critical),
                number_format($share, 1)
            ),
            'data' => ['critical_count' => count($critical), 'gap_share_pct' => $share],
        ];
    }

    return $insights;
}

/**
 * @param array<int, array<string, mixed>> $rows
 * @param array<string, mixed> $summary
 * @param array<int, array<string, mixed>> $systemic_insights
 * @return array<int, array<string, mixed>>
 */
function ce_portfolio_strategy_recommendations(array $rows, array $summary, array $systemic_insights): array
{
    $recs = [];
    $total = (int) ($summary['total_risks'] ?? 0);
    if ($total === 0) {
        return $recs;
    }

    $critical = (int) ($summary['critical_count'] ?? 0);
    if ($critical > 0) {
        usort($rows, static fn (array $a, array $b) => ($b['gap_total'] ?? 0) <=> ($a['gap_total'] ?? 0));
        $top_n = min($critical, max(10, (int) ceil($critical * 0.5)));
        $top_slice = array_slice($rows, 0, $top_n);
        $top_gap = array_sum(array_map(static fn (array $r) => (float) ($r['gap_total'] ?? 0), $top_slice));
        $all_gap = array_sum(array_map(static fn (array $r) => (float) ($r['gap_total'] ?? 0), $rows));
        $share = $all_gap > 1e-9 ? round(($top_gap / $all_gap) * 100.0, 0) : 0;
        $recs[] = [
            'priority' => 1,
            'category' => 'prioritization',
            'message' => sprintf(
                'Focus on top %d critical risks (accounts for ~%d%% of total residual gap).',
                $top_n,
                (int) $share
            ),
        ];
    }

    foreach ($systemic_insights as $insight) {
        if (($insight['type'] ?? '') === 'axis_dominance') {
            $data = (array) ($insight['data'] ?? []);
            $l_pct = (float) ($data['likelihood_pct'] ?? 0);
            $i_pct = (float) ($data['impact_pct'] ?? 0);
            if ($l_pct >= $i_pct && $l_pct >= 40) {
                $recs[] = [
                    'priority' => 2,
                    'category' => 'axis_strategy',
                    'message' => sprintf(
                        'Likelihood improvement should be prioritized (dominant in %s%% of risks).',
                        number_format($l_pct, 0)
                    ),
                ];
            } elseif ($i_pct > $l_pct && $i_pct >= 40) {
                $recs[] = [
                    'priority' => 2,
                    'category' => 'axis_strategy',
                    'message' => sprintf(
                        'Impact improvement should be prioritized (dominant in %s%% of risks).',
                        number_format($i_pct, 0)
                    ),
                ];
            }
        }
        if (($insight['type'] ?? '') === 'control_coverage') {
            $recs[] = [
                'priority' => 3,
                'category' => 'control_strategy',
                'message' => 'Increase control coverage in low-control clusters (<2 controls per risk).',
            ];
        }
        if (($insight['type'] ?? '') === 'target_realism') {
            $recs[] = [
                'priority' => 4,
                'category' => 'target_governance',
                'message' => 'Recalibrate ambitious targets where current CE is below 30% but target exceeds 90%.',
            ];
        }
    }

    $pct_on = (float) ($summary['pct_on_track'] ?? 0);
    if ($pct_on >= 70) {
        $recs[] = [
            'priority' => 5,
            'category' => 'monitoring',
            'message' => sprintf('Portfolio largely on track (%s%%); maintain monitoring on at-risk tail.', number_format($pct_on, 0)),
        ];
    }

    usort($recs, static fn (array $a, array $b) => ($a['priority'] ?? 99) <=> ($b['priority'] ?? 99));

    return $recs;
}

/**
 * CRO portfolio strategy dashboard payload.
 *
 * @param array<string, mixed> $filters limit, top_n, min_gap
 * @return array<string, mixed>
 */
function get_portfolio_risk_strategy(array $filters = []): array
{
    $top_n = max(1, (int) ($filters['top_n'] ?? 15));
    $rows = ce_portfolio_strategy_collect_rows($filters);
    $total = count($rows);

    $counts = [
        'on_track' => 0,
        'under_control' => 0,
        'at_risk' => 0,
        'critical_gap' => 0,
    ];
    $sum_l = $sum_i = $sum_total = 0.0;
    $weighted_num = $weighted_den = 0.0;

    foreach ($rows as $row) {
        $status = (string) ($row['status'] ?? '');
        if (isset($counts[$status])) {
            $counts[$status]++;
        }
        $sum_l += (float) ($row['gap_L'] ?? 0);
        $sum_i += (float) ($row['gap_I'] ?? 0);
        $gt = (float) ($row['gap_total'] ?? 0);
        $sum_total += $gt;
        $w = max(0.01, (float) ($row['inherent_score'] ?? 1));
        $weighted_num += $gt * $w;
        $weighted_den += $w;
    }

    $summary = [
        'total_risks' => $total,
        'on_track_count' => $counts['on_track'],
        'under_control_count' => $counts['under_control'],
        'at_risk_count' => $counts['at_risk'],
        'critical_count' => $counts['critical_gap'],
    ];

    $performance = [
        'pct_on_track' => $total > 0 ? round(($counts['on_track'] / $total) * 100.0, 1) : 0.0,
        'pct_under_control' => $total > 0 ? round(($counts['under_control'] / $total) * 100.0, 1) : 0.0,
        'pct_at_risk' => $total > 0 ? round(($counts['at_risk'] / $total) * 100.0, 1) : 0.0,
        'pct_critical' => $total > 0 ? round(($counts['critical_gap'] / $total) * 100.0, 1) : 0.0,
        'pct_meeting_target' => $total > 0
            ? round((($counts['on_track'] + $counts['under_control']) / $total) * 100.0, 1)
            : 0.0,
    ];

    $gap_metrics = [
        'avg_gap_L' => $total > 0 ? round($sum_l / $total, 4) : 0.0,
        'avg_gap_I' => $total > 0 ? round($sum_i / $total, 4) : 0.0,
        'avg_gap_total' => $total > 0 ? round($sum_total / $total, 4) : 0.0,
        'weighted_gap_total' => $weighted_den > 0 ? round($weighted_num / $weighted_den, 4) : 0.0,
        'max_gap_total' => $total > 0 ? round(max(array_map(static fn ($r) => (float) ($r['gap_total'] ?? 0), $rows)), 4) : 0.0,
    ];

    $by_gap_pct = $rows;
    usort($by_gap_pct, static fn (array $a, array $b) => ($b['gap_total_pct'] ?? 0) <=> ($a['gap_total_pct'] ?? 0));
    $by_score_gap = $rows;
    usort($by_score_gap, static function (array $a, array $b): int {
        $sa = $a['risk_score_gap'] ?? null;
        $sb = $b['risk_score_gap'] ?? null;
        if ($sa === null && $sb === null) {
            return 0;
        }
        if ($sa === null) {
            return 1;
        }
        if ($sb === null) {
            return -1;
        }

        return ((float) $sb <=> (float) $sa);
    });

    $top_risks = [];
    foreach (array_slice($by_gap_pct, 0, $top_n) as $row) {
        $top_risks[] = [
            'risk_id' => (int) ($row['risk_id'] ?? 0),
            'gap_total' => round((float) ($row['gap_total'] ?? 0), 4),
            'gap_total_pct' => round((float) ($row['gap_total_pct'] ?? 0), 4),
            'gap_L' => round((float) ($row['gap_L'] ?? 0), 4),
            'gap_I' => round((float) ($row['gap_I'] ?? 0), 4),
            'risk_score_gap' => $row['risk_score_gap'],
            'status' => (string) ($row['status'] ?? ''),
            'dominant_axis' => (string) ($row['dominant_axis'] ?? ''),
            'controls_used' => (int) ($row['controls_used'] ?? 0),
            'inherent_score' => round((float) ($row['inherent_score'] ?? 0), 2),
        ];
    }

    $systemic_insights = ce_portfolio_strategy_systemic_insights($rows);
    $recommendations = ce_portfolio_strategy_recommendations($rows, $summary, $systemic_insights);

    $distribution = [
        'on_track' => $counts['on_track'],
        'under_control' => $counts['under_control'],
        'at_risk' => $counts['at_risk'],
        'critical_gap' => $counts['critical_gap'],
    ];

    return [
        'engine_version' => CE_PORTFOLIO_STRATEGY_VERSION,
        'gap_engine_version' => CE_TARGET_GAP_ENGINE_VERSION,
        'summary' => $summary,
        'performance' => $performance,
        'gap_metrics' => $gap_metrics,
        'distribution' => $distribution,
        'top_risks' => $top_risks,
        'top_risks_by_score_gap' => array_map(static function (array $row): array {
            return [
                'risk_id' => (int) ($row['risk_id'] ?? 0),
                'risk_score_gap' => $row['risk_score_gap'],
                'gap_total_pct' => round((float) ($row['gap_total_pct'] ?? 0), 4),
                'status' => (string) ($row['status'] ?? ''),
            ];
        }, array_slice($by_score_gap, 0, $top_n)),
        'systemic_insights' => $systemic_insights,
        'recommendations' => $recommendations,
        'extensibility' => [
            'optimizer_hook' => 'estimate_controls_needed',
            'cost_model_hook' => null,
            'simulation_hook' => 'ce_phase6_simulate_ce',
        ],
        'filters' => $filters,
        'generated_at' => date('c'),
    ];
}

/**
 * Backward-compatible wrapper extending get_portfolio_target_gap().
 *
 * @param array<string, mixed> $filters
 * @return array<string, mixed>
 */
function get_portfolio_target_gap_strategy(array $filters = []): array
{
    $legacy = get_portfolio_target_gap($filters);
    $strategy = get_portfolio_risk_strategy($filters);

    return array_merge($legacy, [
        'strategy' => $strategy,
    ]);
}
