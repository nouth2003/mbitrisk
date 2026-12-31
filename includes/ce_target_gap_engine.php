<?php

declare(strict_types=1);

/**
 * Target Gap Engine — read-only analysis layer.
 *
 * Separates CURRENT (real controls) vs TARGET (stored constraint) vs GAP (delta).
 * Does not create controls, mutate CE values, or write to the database.
 */

require_once __DIR__ . '/ce_pipeline.php';
require_once __DIR__ . '/ce_risk_scoring.php';

const CE_TARGET_GAP_THRESHOLD_ON_TRACK = 0.01;
const CE_TARGET_GAP_THRESHOLD_SMALL = 0.05;
const CE_TARGET_GAP_THRESHOLD_MEDIUM = 0.15;
const CE_TARGET_GAP_ENGINE_VERSION = 'target_gap_v2';
const CE_TARGET_GAP_RESIDUAL_EPS = 0.000001;

/**
 * Combined CE scalar from axis values (multiplicative survival).
 */
function ce_target_gap_ce_total_scalar(float $ce_l, float $ce_i): float
{
    $surv = (1.0 - max(0.0, min(1.0, $ce_l))) * (1.0 - max(0.0, min(1.0, $ce_i)));

    return max(0.0, min(1.0, round(1.0 - $surv, 6)));
}

/**
 * @return array<string, mixed>|null
 */
function ce_target_gap_load_scoring_row(int $internal_id): ?array
{
    if ($internal_id <= 0 || !table_exists('risk_scoring')) {
        return null;
    }

    $extra = '';
    if (field_exists_in_table('ce_l_target', 'risk_scoring')) {
        $extra .= ', rs.ce_l_target, rs.ce_i_target';
    }
    if (field_exists_in_table('target_ce_baseline_l', 'risk_scoring')) {
        $extra .= ', rs.target_ce_baseline_l, rs.target_ce_baseline_i';
    }
    if (field_exists_in_table('residual_risk_new', 'risk_scoring')) {
        $extra .= ', rs.residual_risk_new';
    }

    $risk_join = '';
    $risk_cols = '';
    if (function_exists('field_exists_in_table') && field_exists_in_table('risk_score_current', 'risks')) {
        $risk_join = ' INNER JOIN risks r ON r.id = rs.id';
        $risk_cols = ', r.risk_score_current, r.risk_score_target';
    }

    $db = db_open();
    $stmt = $db->prepare("
        SELECT rs.id, rs.current_risk, rs.target_risk
               {$extra}
               {$risk_cols}
        FROM risk_scoring rs
        {$risk_join}
        WHERE rs.id = :id
        LIMIT 1
    ");
    $stmt->bindValue(':id', $internal_id, PDO::PARAM_INT);
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    db_close($db);

    return $row;
}

/**
 * Resolve stored target CE constraint (never from planned controls).
 *
 * @return array{CE_L: float, CE_I: float, source: string}
 */
function ce_target_gap_resolve_target_ce(int $internal_id, ?array $row = null): array
{
    $row = $row ?? ce_target_gap_load_scoring_row($internal_id);

    if ($row !== null) {
        $ce_l = isset($row['ce_l_target']) ? (float) $row['ce_l_target'] : null;
        $ce_i = isset($row['ce_i_target']) ? (float) $row['ce_i_target'] : null;
        if ($ce_l !== null && ($ce_l > 0 || ($ce_i ?? 0) > 0)) {
            return [
                'CE_L' => max(0.0, min(1.0, $ce_l)),
                'CE_I' => max(0.0, min(1.0, (float) ($ce_i ?? 0))),
                'source' => 'ce_l_target',
            ];
        }

        if (function_exists('ce_target_baseline_from_row')) {
            require_once __DIR__ . '/ce_target_baseline.php';
            $baseline = ce_target_baseline_from_row($row);
            if ($baseline !== null
                && ((float) ($baseline['CE_L'] ?? 0) > 0 || (float) ($baseline['CE_I'] ?? 0) > 0)
            ) {
                return [
                    'CE_L' => (float) $baseline['CE_L'],
                    'CE_I' => (float) $baseline['CE_I'],
                    'source' => 'target_ce_baseline',
                ];
            }
        }
    }

    $display = function_exists('get_display_risk_id')
        ? get_display_risk_id($internal_id)
        : $internal_id;
    $scores = get_risk_scores($display);
    if (is_array($scores)) {
        $audit = (array) ($scores['audit'] ?? []);
        $tgt = (array) ($scores['target'] ?? []);
        $baseline = (array) ($scores['target_baseline'] ?? []);
        $ce_l = (float) ($audit['CE_target_L'] ?? $baseline['CE_L'] ?? $tgt['CE_total_L'] ?? $tgt['CE_L'] ?? 0);
        $ce_i = (float) ($audit['CE_target_I'] ?? $baseline['CE_I'] ?? $tgt['CE_total_I'] ?? $tgt['CE_I'] ?? 0);

        return [
            'CE_L' => max(0.0, min(1.0, $ce_l)),
            'CE_I' => max(0.0, min(1.0, $ce_i)),
            'source' => 'scores_audit',
        ];
    }

    return ['CE_L' => 0.0, 'CE_I' => 0.0, 'source' => 'none'];
}

/**
 * Current CE from real controls only (status = current).
 *
 * @return array{CE_L: float, CE_I: float, CE_total: float, controls_used: int}
 */
function ce_target_gap_compute_current_ce(int $internal_id): array
{
    $controls = ce_load_control_effectiveness($internal_id);
    $current = $controls['current'] ?? [];
    $stages = compute_ce_pipeline_stages($current, []);

    return [
        'CE_L' => (float) ($stages['CE_L_current'] ?? 0),
        'CE_I' => (float) ($stages['CE_I_current'] ?? 0),
        'CE_total' => ce_target_gap_ce_total_scalar(
            (float) ($stages['CE_L_current'] ?? 0),
            (float) ($stages['CE_I_current'] ?? 0)
        ),
        'controls_used' => count($current),
    ];
}

/**
 * Combined gap in residual risk space (multiplicatively correct).
 *
 * Residual = (1 − CE_L)(1 − CE_I); GAP_total = max(0, Residual_current − Residual_target).
 *
 * @return array{total: float, total_pct: float, current: float, target: float}
 */
function ce_target_gap_compute_residual_gap(
    float $ce_current_l,
    float $ce_current_i,
    float $ce_target_l,
    float $ce_target_i
): array {
    $ce_current_l = max(0.0, min(1.0, $ce_current_l));
    $ce_current_i = max(0.0, min(1.0, $ce_current_i));
    $ce_target_l = max(0.0, min(1.0, $ce_target_l));
    $ce_target_i = max(0.0, min(1.0, $ce_target_i));

    $residual_current = (1.0 - $ce_current_l) * (1.0 - $ce_current_i);
    $residual_target = (1.0 - $ce_target_l) * (1.0 - $ce_target_i);
    $gap_total = max(0.0, $residual_current - $residual_target);
    $gap_total_pct = $residual_current > CE_TARGET_GAP_RESIDUAL_EPS
        ? $gap_total / $residual_current
        : 0.0;

    return [
        'total' => round($gap_total, 6),
        'total_pct' => round(max(0.0, min(1.0, $gap_total_pct)), 6),
        'current' => round($residual_current, 6),
        'target' => round($residual_target, 6),
    ];
}

/**
 * Classify gap magnitude.
 */
function ce_target_gap_classify_status(float $gap_l, float $gap_i, float $gap_total): string
{
    $max_gap = max($gap_l, $gap_i, $gap_total);

    if ($max_gap <= CE_TARGET_GAP_THRESHOLD_ON_TRACK) {
        return 'on_track';
    }
    if ($max_gap <= CE_TARGET_GAP_THRESHOLD_SMALL) {
        return 'under_control';
    }
    if ($max_gap <= CE_TARGET_GAP_THRESHOLD_MEDIUM) {
        return 'at_risk';
    }

    return 'critical_gap';
}

/**
 * Score gap from stored columns (no get_risk_scores).
 *
 * @param array<string, mixed>|null $row
 */
function ce_target_gap_score_gap_from_row(?array $row): ?float
{
    if ($row === null) {
        return null;
    }

    $cur = null;
    if (isset($row['risk_score_current']) && $row['risk_score_current'] !== '' && $row['risk_score_current'] !== null) {
        $cur = (float) $row['risk_score_current'];
    } elseif (isset($row['current_risk']) && $row['current_risk'] !== '' && $row['current_risk'] !== null) {
        $cur = (float) $row['current_risk'];
    }

    $tgt = null;
    if (isset($row['risk_score_target']) && $row['risk_score_target'] !== '' && $row['risk_score_target'] !== null) {
        $tgt = (float) $row['risk_score_target'];
    } elseif (isset($row['target_risk']) && (float) $row['target_risk'] > 0) {
        $tgt = (float) $row['target_risk'];
    } elseif (isset($row['residual_risk_new']) && (float) $row['residual_risk_new'] > 0) {
        $tgt = (float) $row['residual_risk_new'];
    }

    if ($cur === null && $tgt === null) {
        return null;
    }

    return round(max(0.0, (float) ($cur ?? 0) - (float) ($tgt ?? 0)), 4);
}

/**
 * @return array<string, mixed>
 */
function ce_target_gap_build_payload(int $internal_id, int $display_id): array
{
    $row = ce_target_gap_load_scoring_row($internal_id);
    $current = ce_target_gap_compute_current_ce($internal_id);
    $target = ce_target_gap_resolve_target_ce($internal_id, $row);

    $ce_cur_l = (float) $current['CE_L'];
    $ce_cur_i = (float) $current['CE_I'];
    $ce_cur_total = (float) $current['CE_total'];

    $ce_tgt_l = (float) $target['CE_L'];
    $ce_tgt_i = (float) $target['CE_I'];
    $ce_tgt_total = ce_target_gap_ce_total_scalar($ce_tgt_l, $ce_tgt_i);

    $gap_l = max(0.0, round($ce_tgt_l - $ce_cur_l, 6));
    $gap_i = max(0.0, round($ce_tgt_i - $ce_cur_i, 6));
    $residual_gap = ce_target_gap_compute_residual_gap($ce_cur_l, $ce_cur_i, $ce_tgt_l, $ce_tgt_i);
    $gap_total = (float) $residual_gap['total'];
    $gap_total_pct = (float) $residual_gap['total_pct'];

    $score_gap = ce_target_gap_score_gap_from_row($row);
    if ($score_gap === null) {
        $display = $display_id > 0 ? $display_id : (function_exists('get_display_risk_id') ? get_display_risk_id($internal_id) : $internal_id);
        $scores = get_risk_scores($display);
        if (is_array($scores)) {
            $cur_score = (float) ($scores['current']['score_display'] ?? $scores['current']['score'] ?? 0);
            $tgt_score = (float) ($scores['target']['score_display'] ?? $scores['target']['score'] ?? 0);
            $score_gap = round(max(0.0, $cur_score - $tgt_score), 4);
        }
    }

    $status = ce_target_gap_classify_status($gap_l, $gap_i, $gap_total);

    return [
        'risk_id' => $display_id > 0 ? $display_id : $display,
        'internal_id' => $internal_id,
        'engine_version' => CE_TARGET_GAP_ENGINE_VERSION,
        'ce_current' => [
            'L' => round($ce_cur_l, 4),
            'I' => round($ce_cur_i, 4),
            'total' => round($ce_cur_total, 4),
            'controls_used' => (int) ($current['controls_used'] ?? 0),
        ],
        'ce_target' => [
            'L' => round($ce_tgt_l, 4),
            'I' => round($ce_tgt_i, 4),
            'total' => round($ce_tgt_total, 4),
            'source' => (string) ($target['source'] ?? 'none'),
        ],
        'gap' => [
            'L' => round($gap_l, 4),
            'I' => round($gap_i, 4),
            'total' => round($gap_total, 4),
            'total_pct' => round($gap_total_pct, 4),
        ],
        'residual' => [
            'current' => round((float) $residual_gap['current'], 4),
            'target' => round((float) $residual_gap['target'], 4),
        ],
        'risk_score_gap' => $score_gap,
        'status' => $status,
        'thresholds' => [
            'on_track' => CE_TARGET_GAP_THRESHOLD_ON_TRACK,
            'small' => CE_TARGET_GAP_THRESHOLD_SMALL,
            'medium' => CE_TARGET_GAP_THRESHOLD_MEDIUM,
        ],
        'meta' => [
            'target_is_constraint' => true,
            'read_only' => true,
            'aggregation' => CE_PIPELINE_AGGREGATION,
            'gap_total_model' => 'residual_risk_space',
        ],
    ];
}

/**
 * Target gap analysis for one risk (display or internal id).
 *
 * @param int|string $risk_id
 * @return array<string, mixed>|false
 */
function get_risk_target_gap($risk_id)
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

    return ce_target_gap_build_payload($internal, $display);
}

/**
 * Portfolio-level target gap aggregation.
 *
 * @param array<string, mixed> $filters
 *   - limit: int (default 0 = all)
 *   - min_gap: float (default 0)
 *   - status: string|string[] (optional filter)
 *   - top_n: int (default 10)
 * @return array<string, mixed>
 */
function get_portfolio_target_gap(array $filters = []): array
{
    $limit = max(0, (int) ($filters['limit'] ?? 0));
    $min_gap = max(0.0, (float) ($filters['min_gap'] ?? 0));
    $top_n = max(1, (int) ($filters['top_n'] ?? 10));
    $status_filter = $filters['status'] ?? null;
    if ($status_filter !== null && !is_array($status_filter)) {
        $status_filter = [(string) $status_filter];
    }

    $db = db_open();
    $sql = 'SELECT id FROM risks ORDER BY id ASC';
    if ($limit > 0) {
        $sql .= ' LIMIT ' . $limit;
    }
    $ids = array_map('intval', $db->query($sql)->fetchAll(PDO::FETCH_COLUMN) ?: []);
    db_close($db);

    $rows = [];
    $gap_totals = [];
    $meeting_target = 0;
    $with_target = 0;

    foreach ($ids as $internal) {
        $payload = ce_target_gap_build_payload($internal, 0);
        $gap_total = (float) ($payload['gap']['total'] ?? 0);
        $has_target = ((float) ($payload['ce_target']['total'] ?? 0) > 0)
            || ((float) ($payload['ce_target']['L'] ?? 0) > 0)
            || ((float) ($payload['ce_target']['I'] ?? 0) > 0);

        if (!$has_target) {
            continue;
        }
        $with_target++;

        if ($status_filter !== null && !in_array((string) ($payload['status'] ?? ''), $status_filter, true)) {
            continue;
        }
        if ($gap_total < $min_gap) {
            continue;
        }

        if (($payload['status'] ?? '') === 'on_track') {
            $meeting_target++;
        }

        $gap_totals[] = $gap_total;
        $rows[] = [
            'risk_id' => (int) ($payload['risk_id'] ?? $internal),
            'gap_total' => $gap_total,
            'gap_L' => (float) ($payload['gap']['L'] ?? 0),
            'gap_I' => (float) ($payload['gap']['I'] ?? 0),
            'status' => (string) ($payload['status'] ?? ''),
            'ce_current_total' => (float) ($payload['ce_current']['total'] ?? 0),
            'ce_target_total' => (float) ($payload['ce_target']['total'] ?? 0),
        ];
    }

    usort($rows, static function (array $a, array $b): int {
        return ($b['gap_total'] <=> $a['gap_total']) ?: ($b['risk_id'] <=> $a['risk_id']);
    });

    $avg_gap = $gap_totals !== [] ? round(array_sum($gap_totals) / count($gap_totals), 4) : 0.0;
    $max_gap = $gap_totals !== [] ? round(max($gap_totals), 4) : 0.0;
    $pct_meeting = $with_target > 0 ? round(($meeting_target / $with_target) * 100.0, 1) : 0.0;

    return [
        'engine_version' => CE_TARGET_GAP_ENGINE_VERSION,
        'summary' => [
            'risks_scanned' => count($ids),
            'risks_with_target' => $with_target,
            'risks_in_result' => count($rows),
            'avg_gap' => $avg_gap,
            'max_gap' => $max_gap,
            'pct_meeting_target' => $pct_meeting,
        ],
        'top_gaps' => array_slice($rows, 0, $top_n),
        'filters' => $filters,
    ];
}

/**
 * Placeholder: estimate additional control effectiveness needed to close the gap.
 *
 * @param int|string $risk_id
 * @return array<string, mixed>|false
 */
function estimate_controls_needed($risk_id)
{
    $gap = get_risk_target_gap($risk_id);
    if ($gap === false) {
        return false;
    }

    $gap_l = (float) ($gap['gap']['L'] ?? 0);
    $gap_i = (float) ($gap['gap']['I'] ?? 0);
    $gap_total = (float) ($gap['gap']['total'] ?? 0);
    $gap_total_pct = (float) ($gap['gap']['total_pct'] ?? 0);
    $dominant = $gap_l >= $gap_i ? 'likelihood' : 'impact';
    $dominant_gap = max($gap_l, $gap_i);

    $pct = round($dominant_gap * 100.0, 1);
    $residual_pct = round($gap_total_pct * 100.0, 1);
    $message = $gap_total <= CE_TARGET_GAP_THRESHOLD_ON_TRACK
        ? 'No additional controls required — target CE constraint is met.'
        : sprintf(
            'Additional controls required to close gap: ~%s%% of current residual risk (~%s%% CE on %s axis).',
            number_format($residual_pct, 1),
            number_format($pct, 1),
            $dominant
        );

    return [
        'risk_id' => (int) ($gap['risk_id'] ?? 0),
        'status' => (string) ($gap['status'] ?? ''),
        'gap' => $gap['gap'] ?? [],
        'estimate' => [
            'dominant_axis' => $dominant,
            'effectiveness_pct' => $pct,
            'combined_gap_total' => round($gap_total * 100.0, 1),
            'residual_gap_pct' => $residual_pct,
            'message' => $message,
            'optimizer_ready' => false,
        ],
    ];
}
