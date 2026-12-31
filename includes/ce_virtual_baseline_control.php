<?php

declare(strict_types=1);

/**
 * Virtual Baseline Control — audit/explain ONLY (never persisted, never scored).
 *
 * Represents stored CE_baseline (migration posture) as a named virtual control so
 * risk reduction is auditable without synthetic DB rows or pipeline changes.
 */

const CE_VIRTUAL_BASELINE_CONTROL_ID = 0;
const CE_VIRTUAL_BASELINE_CONTROL_NAME = '[TGT][BASELINE] Migrated Risk Posture';
const CE_VIRTUAL_BASELINE_CONTROL_TYPE = 'virtual_ce_baseline';

/**
 * @param array<string, mixed> $scores get_risk_scores() payload
 */
function ce_virtual_baseline_has_baseline(array $scores): bool
{
    $baseline = (array) ($scores['target_baseline'] ?? []);
    $audit = (array) ($scores['audit'] ?? []);
    $bl_l = (float) ($baseline['CE_L'] ?? $audit['CE_baseline_L'] ?? 0);
    $bl_i = (float) ($baseline['CE_I'] ?? $audit['CE_baseline_I'] ?? 0);

    return $bl_l > 1e-9 || $bl_i > 1e-9;
}

/**
 * Build virtual control row for audit/explain output only.
 *
 * @param array<string, mixed> $scores
 * @return array<string, mixed>|null
 */
function ce_virtual_baseline_control_build(array $scores): ?array
{
    if (!ce_virtual_baseline_has_baseline($scores)) {
        return null;
    }

    $baseline = (array) ($scores['target_baseline'] ?? []);
    $audit = (array) ($scores['audit'] ?? []);
    $ce_l = (float) ($baseline['CE_L'] ?? $audit['CE_baseline_L'] ?? 0);
    $ce_i = (float) ($baseline['CE_I'] ?? $audit['CE_baseline_I'] ?? 0);

    return [
        'control_id' => CE_VIRTUAL_BASELINE_CONTROL_ID,
        'virtual' => true,
        'virtual_type' => CE_VIRTUAL_BASELINE_CONTROL_TYPE,
        'persisted' => false,
        'affects_scoring' => false,
        'status' => 'planned',
        'short_name' => CE_VIRTUAL_BASELINE_CONTROL_NAME,
        'long_name' => CE_VIRTUAL_BASELINE_CONTROL_NAME,
        'control_name' => CE_VIRTUAL_BASELINE_CONTROL_NAME,
        'effectiveness_likelihood' => round($ce_l, 6),
        'effectiveness_impact' => round($ce_i, 6),
        'ce_likelihood' => round($ce_l, 6),
        'ce_impact' => round($ce_i, 6),
        'CE_L' => round($ce_l, 6),
        'CE_I' => round($ce_i, 6),
        'source' => 'phase5_migration',
        'type' => 'virtual',
        'note' => 'Audit-only virtual control; CE already applied via target_ce_baseline_l/i — not in DB.',
    ];
}

/**
 * Score reduction attributable to CE_baseline (audit recompute, does not mutate scoring).
 *
 * @return array{delta_score: float, score_with: float, score_without: float}
 */
function ce_virtual_baseline_audit_delta(int $internal_id, array $scores): array
{
    if (!function_exists('ce_phase6_load_scoring_row')) {
        require_once __DIR__ . '/ce_phase6_optimization.php';
    }

    $row = ce_phase6_load_scoring_row($internal_id);
    if ($row === null) {
        return ['delta_score' => 0.0, 'score_with' => 0.0, 'score_without' => 0.0];
    }

    $controls = ce_load_control_effectiveness($internal_id);
    $current = $controls['current'] ?? [];
    $planned = ce_target_baseline_filter_controls($controls['planned'] ?? []);

    $with = ce_phase6_compute_target_from_planned($internal_id, $row, $current, $planned);

    $row_no_bl = $row;
    $row_no_bl['target_ce_baseline_l'] = null;
    $row_no_bl['target_ce_baseline_i'] = null;
    $without = ce_phase6_compute_target_from_planned($internal_id, $row_no_bl, $current, $planned);

    $score_with = (float) $with['score'];
    $score_without = (float) $without['score'];

    return [
        'delta_score' => round($score_without - $score_with, 4),
        'score_with' => $score_with,
        'score_without' => $score_without,
    ];
}

/**
 * Audit control list: virtual baseline (if any) + real planned controls only.
 *
 * @param array<string, mixed> $scores
 * @param array<int, array<string, mixed>> $real_planned_impacts from marginal engine
 * @return array<int, array<string, mixed>>
 */
function ce_virtual_baseline_audit_controls(int $internal_id, array $scores, array $real_planned_impacts = []): array
{
    $out = [];
    $virtual = ce_virtual_baseline_control_build($scores);
    if ($virtual !== null) {
        $delta = ce_virtual_baseline_audit_delta($internal_id, $scores);
        $out[] = array_merge($virtual, [
            'delta_score' => (float) $delta['delta_score'],
            'score_with_baseline' => (float) $delta['score_with'],
            'score_without_baseline' => (float) $delta['score_without'],
            'rank_priority' => 0,
        ]);
    }

    $rank = 1;
    foreach ($real_planned_impacts as $imp) {
        if (!is_array($imp)) {
            continue;
        }
        $out[] = array_merge($imp, [
            'virtual' => false,
            'persisted' => true,
            'affects_scoring' => true,
            'rank_priority' => $rank++,
        ]);
    }

    return $out;
}

/**
 * Format contribution line for virtual baseline in explain narrative.
 */
function ce_virtual_baseline_explain_line(array $virtual_control, float $cur_score, float $tgt_score): string
{
    $name = (string) ($virtual_control['control_name'] ?? CE_VIRTUAL_BASELINE_CONTROL_NAME);
    $delta = (float) ($virtual_control['delta_score'] ?? ($cur_score - $tgt_score));
    $total = max(0.01, $cur_score - $tgt_score);
    $pct = number_format(max(0.0, min(100.0, ($delta / $total) * 100.0)), 0);
    $ce_l = number_format((float) ($virtual_control['CE_L'] ?? 0) * 100.0, 0);
    $ce_i = number_format((float) ($virtual_control['CE_I'] ?? 0) * 100.0, 0);

    return sprintf('- %s (CE L %s%% / I %s%% — −%s of reduction)', $name, $ce_l, $ce_i, $pct . '%');
}

function ce_virtual_baseline_is_virtual_row(array $row): bool
{
    return !empty($row['virtual'])
        || (int) ($row['control_id'] ?? -1) === CE_VIRTUAL_BASELINE_CONTROL_ID
        || (string) ($row['virtual_type'] ?? '') === CE_VIRTUAL_BASELINE_CONTROL_TYPE;
}
