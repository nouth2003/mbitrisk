<?php

declare(strict_types=1);

/**
 * CE-native Risk Audit & Explain Engine (read-only).
 *
 * Uses ONLY: CE_current, CE_baseline, CE_planned_real from scored payload.
 * Never persists controls, never mutates scoring pipeline, never uses L/I as inputs.
 */

require_once __DIR__ . '/ce_virtual_baseline_control.php';
require_once __DIR__ . '/ce_target_baseline.php';

const CE_AUDIT_EXPLAIN_VERSION = 'phase6_audit_v1';
const CE_AUDIT_BASELINE_DOMINANCE_THRESHOLD = 0.70;

/**
 * Full structured audit explain package.
 *
 * @return array<string, mixed>
 */
function ce_risk_audit_explain_build(int $risk_id): array
{
    $internal = function_exists('get_internal_risk_id') ? get_internal_risk_id($risk_id) : (int) $risk_id;
    if ($internal <= 0) {
        return ['ok' => false, 'error' => 'invalid_risk_id'];
    }

    if (!function_exists('get_risk_scores')) {
        require_once __DIR__ . '/ce_risk_scoring.php';
    }
    $display = function_exists('get_display_risk_id') ? get_display_risk_id($internal) : $internal;
    $scores = get_risk_scores($display);
    if (!is_array($scores)) {
        return ['ok' => false, 'error' => 'scores_unavailable'];
    }

    $inh_score = (int) round((float) ($scores['inherent']['score_display'] ?? $scores['inherent']['score'] ?? 0));
    $cur_score = (int) round((float) ($scores['current']['score_display'] ?? $scores['current']['score'] ?? 0));
    $tgt_score = (int) round((float) ($scores['target']['score_display'] ?? $scores['target']['score'] ?? 0));

    $audit = (array) ($scores['audit'] ?? []);
    $baseline_pkg = (array) ($scores['target_baseline'] ?? []);

    $ce_current_l = (float) ($audit['CE_current_L'] ?? $scores['current']['CE_L'] ?? 0);
    $ce_current_i = (float) ($audit['CE_current_I'] ?? $scores['current']['CE_I'] ?? 0);
    $ce_baseline_l = (float) ($baseline_pkg['CE_L'] ?? $audit['CE_baseline_L'] ?? 0);
    $ce_baseline_i = (float) ($baseline_pkg['CE_I'] ?? $audit['CE_baseline_I'] ?? 0);
    $ce_planned_l = (float) ($baseline_pkg['CE_planned_real_L'] ?? $audit['CE_planned_real_L'] ?? 0);
    $ce_planned_i = (float) ($baseline_pkg['CE_planned_real_I'] ?? $audit['CE_planned_real_I'] ?? 0);
    $ce_target_l = (float) ($scores['CE_L_target'] ?? $audit['CE_L_target'] ?? 0);
    $ce_target_i = (float) ($scores['CE_I_target'] ?? $audit['CE_I_target'] ?? 0);

    if (!function_exists('ce_phase6_ce_total_scalar')) {
        require_once __DIR__ . '/ce_phase6_optimization.php';
    }
    $ce_total = ce_phase6_ce_total_scalar($ce_target_l, $ce_target_i);

    if (!function_exists('ce_phase6_compute_marginal_impacts')) {
        require_once __DIR__ . '/ce_phase6_optimization.php';
    }
    $planned_impacts = ce_phase6_compute_marginal_impacts($internal, false);

    $table = ce_risk_audit_explain_contribution_table($internal, $scores, $planned_impacts);
    $virtual = ce_risk_audit_explain_virtual_row($scores, $internal);

    $layer_deltas = ce_risk_audit_explain_layer_deltas($inh_score, $cur_score, $tgt_score, $virtual, $planned_impacts);
    $breakdown_pct = ce_risk_audit_explain_breakdown_percentages($layer_deltas, $inh_score, $tgt_score);

    $narrative = ce_risk_audit_explain_narrative(
        $inh_score,
        $cur_score,
        $tgt_score,
        $breakdown_pct,
        $virtual,
        $planned_impacts,
        $table
    );
    $audit_note = ce_risk_audit_explain_audit_note($virtual);
    $narrative .= "\n\n" . $audit_note;
    $dominance_note = null;
    if ($breakdown_pct['baseline_pct'] > CE_AUDIT_BASELINE_DOMINANCE_THRESHOLD * 100.0) {
        $dominance_note = sprintf(
            'Most reduction (%.0f%%) comes from baseline posture rather than planned controls.',
            $breakdown_pct['baseline_pct']
        );
    }

    $flow = ['inherent', 'current'];
    if ($virtual !== null) {
        $flow[] = 'baseline';
    }
    if ($planned_impacts !== []) {
        $flow[] = 'planned';
    }
    $flow[] = 'target';

    return [
        'ok' => true,
        'risk_id' => $display,
        'internal_id' => $internal,
        'audit_explain_version' => CE_AUDIT_EXPLAIN_VERSION,
        'summary' => [
            'inherent_score' => $inh_score,
            'current_score' => $cur_score,
            'target_score' => $tgt_score,
            'total_reduction' => max(0, $inh_score - $tgt_score),
            'flow' => implode(' → ', array_map('ucfirst', $flow)),
        ],
        'ce_values' => [
            'CE_current_L' => $ce_current_l,
            'CE_current_I' => $ce_current_i,
            'CE_baseline_L' => $ce_baseline_l,
            'CE_baseline_I' => $ce_baseline_i,
            'CE_planned_real_L' => $ce_planned_l,
            'CE_planned_real_I' => $ce_planned_i,
            'CE_total' => $ce_total,
        ],
        'breakdown_percentages' => $breakdown_pct,
        'layer_deltas' => $layer_deltas,
        'control_contribution_table' => $table,
        'virtual_baseline_control' => $virtual,
        'narrative' => $narrative,
        'narrative_lines' => explode("\n", $narrative),
        'audit_note' => $audit_note,
        'baseline_dominance_note' => $dominance_note,
        'deterministic' => true,
        'ce_pipeline_version' => CE_PIPELINE_VERSION,
        'inputs_used' => ['CE_current', 'CE_baseline', 'CE_planned_real'],
        'scoring_mutated' => false,
        'controls_persisted' => false,
    ];
}

/**
 * @param array<string, mixed> $scores
 * @return array<string, mixed>|null
 */
function ce_risk_audit_explain_virtual_row(array $scores, int $internal_id): ?array
{
    if (!ce_virtual_baseline_has_baseline($scores)) {
        return null;
    }

    $virtual = ce_virtual_baseline_control_build($scores);
    if ($virtual === null) {
        return null;
    }

    $virtual['type'] = 'virtual';
    $virtual['source'] = 'phase5_migration';
    $virtual['layer'] = 'Baseline';
    $virtual['table_type'] = 'Baseline';

    $delta = ce_virtual_baseline_audit_delta($internal_id, $scores);
    $virtual['delta_score'] = (float) $delta['delta_score'];

    return $virtual;
}

/**
 * Build contribution table: Current → Baseline (virtual) → Planned.
 *
 * @param array<string, mixed> $scores
 * @param array<int, array<string, mixed>> $planned_impacts
 * @return array<int, array<string, mixed>>
 */
function ce_risk_audit_explain_contribution_table(int $internal_id, array $scores, array $planned_impacts): array
{
    $rows = [];

    $controls = ce_load_control_effectiveness($internal_id);
    foreach ($controls['current'] ?? [] as $c) {
        if (!is_array($c) || ce_target_baseline_is_synthetic_row($c)) {
            continue;
        }
        $name = (string) ($c['short_name'] ?? $c['control_name'] ?? ('Control #' . (int) ($c['control_id'] ?? 0)));
        if (!str_starts_with($name, '[CUR]')) {
            $name = '[CUR] ' . ltrim($name);
        }
        $rows[] = [
            'type' => 'Current',
            'control_name' => $name,
            'CE_L' => round((float) ($c['effectiveness_likelihood'] ?? $c['ce_likelihood'] ?? 0), 6),
            'CE_I' => round((float) ($c['effectiveness_impact'] ?? $c['ce_impact'] ?? 0), 6),
            'source' => 'real',
            'control_id' => (int) ($c['control_id'] ?? 0),
            'virtual' => false,
            'layer_order' => 1,
        ];
    }

    $virtual = ce_risk_audit_explain_virtual_row($scores, $internal_id);
    if ($virtual !== null) {
        $rows[] = [
            'type' => 'Baseline',
            'control_name' => CE_VIRTUAL_BASELINE_CONTROL_NAME,
            'CE_L' => (float) ($virtual['CE_L'] ?? 0),
            'CE_I' => (float) ($virtual['CE_I'] ?? 0),
            'source' => 'phase5_migration',
            'control_id' => CE_VIRTUAL_BASELINE_CONTROL_ID,
            'virtual' => true,
            'layer_order' => 2,
        ];
    }

    foreach (ce_target_baseline_filter_controls($controls['planned'] ?? []) as $c) {
        if (!is_array($c)) {
            continue;
        }
        $cid = (int) ($c['control_id'] ?? 0);
        $name = (string) ($c['short_name'] ?? $c['control_name'] ?? ('Control #' . $cid));
        if (!str_starts_with($name, '[TGT]') || str_starts_with($name, '[TGT][BASELINE]')) {
            $name = '[TGT] ' . ltrim(preg_replace('/^\[(TGT|CUR)\]\s*/', '', $name) ?? $name);
        }
        $delta = 0.0;
        foreach ($planned_impacts as $imp) {
            if ((int) ($imp['control_id'] ?? 0) === $cid) {
                $delta = (float) ($imp['delta_score'] ?? 0);
                break;
            }
        }
        $rows[] = [
            'type' => 'Planned',
            'control_name' => $name,
            'CE_L' => round((float) ($c['effectiveness_likelihood'] ?? $c['ce_likelihood'] ?? 0), 6),
            'CE_I' => round((float) ($c['effectiveness_impact'] ?? $c['ce_impact'] ?? 0), 6),
            'source' => 'real',
            'control_id' => $cid,
            'virtual' => false,
            'delta_score' => $delta,
            'layer_order' => 3,
        ];
    }

    usort($rows, static fn ($a, $b) => ($a['layer_order'] <=> $b['layer_order']) ?: strcmp((string) $a['control_name'], (string) $b['control_name']));

    return $rows;
}

/**
 * @param array<string, mixed>|null $virtual
 * @param array<int, array<string, mixed>> $planned_impacts
 * @return array{current: float, baseline: float, planned: float}
 */
function ce_risk_audit_explain_layer_deltas(
    int $inh_score,
    int $cur_score,
    int $tgt_score,
    ?array $virtual,
    array $planned_impacts
): array {
    $current_delta = max(0.0, (float) ($inh_score - $cur_score));
    $baseline_delta = $virtual !== null ? (float) ($virtual['delta_score'] ?? max(0.0, $cur_score - $tgt_score)) : 0.0;

    $planned_delta = 0.0;
    foreach ($planned_impacts as $imp) {
        $planned_delta += max(0.0, (float) ($imp['delta_score'] ?? 0));
    }

    if ($planned_delta <= 0 && $baseline_delta <= 0 && $cur_score > $tgt_score) {
        $baseline_delta = max(0.0, (float) ($cur_score - $tgt_score));
    }

    return [
        'current' => round($current_delta, 4),
        'baseline' => round($baseline_delta, 4),
        'planned' => round($planned_delta, 4),
    ];
}

/**
 * @param array{current: float, baseline: float, planned: float} $layer_deltas
 * @return array{current_pct: float, baseline_pct: float, planned_pct: float}
 */
function ce_risk_audit_explain_breakdown_percentages(array $layer_deltas, int $inh_score, int $tgt_score): array
{
    $total = max(0.01, (float) ($inh_score - $tgt_score));
    $cur = max(0.0, (float) $layer_deltas['current']);
    $bl = max(0.0, (float) $layer_deltas['baseline']);
    $pl = max(0.0, (float) $layer_deltas['planned']);

    return [
        'current_pct' => round(($cur / $total) * 100.0, 1),
        'baseline_pct' => round(($bl / $total) * 100.0, 1),
        'planned_pct' => round(($pl / $total) * 100.0, 1),
    ];
}

/**
 * @param array<string, mixed>|null $virtual
 * @param array<int, array<string, mixed>> $planned_impacts
 * @param array<int, array<string, mixed>> $table
 */
function ce_risk_audit_explain_narrative(
    int $inh_score,
    int $cur_score,
    int $tgt_score,
    array $breakdown_pct,
    ?array $virtual,
    array $planned_impacts,
    array $table
): string {
    $lines = [];
    $lines[] = sprintf('Summary: Inherent Risk %d → Target Risk %d (total reduction: %d points).', $inh_score, $tgt_score, max(0, $inh_score - $tgt_score));
    $lines[] = sprintf(
        'Breakdown: Current controls %.1f%% | Baseline posture %.1f%% | Planned controls %.1f%%.',
        $breakdown_pct['current_pct'],
        $breakdown_pct['baseline_pct'],
        $breakdown_pct['planned_pct']
    );
    $lines[] = '';
    $lines[] = 'Risk reduction layers (audit view):';
    $lines[] = sprintf('1) Current controls [CUR] — reduced inherent %d → current %d.', $inh_score, $cur_score);

    if ($virtual !== null) {
        $lines[] = sprintf(
            '2) Virtual baseline [TGT][BASELINE] Migrated Risk Posture — CE L %.0f%% / I %.0f%% (source: phase5_migration).',
            (float) ($virtual['CE_L'] ?? 0) * 100.0,
            (float) ($virtual['CE_I'] ?? 0) * 100.0
        );
        $lines[] = '   Baseline reduction is derived from historical control effectiveness captured during Phase 5 migration.';
        $lines[] = '   This is an aggregated migration posture for auditability — not a single implemented control.';
    } elseif ($planned_impacts === []) {
        $lines[] = '2) No CE_baseline — flow: Current → Target (no virtual baseline control).';
    }

    if ($planned_impacts !== []) {
        $lines[] = '3) Planned controls [TGT]:';
        foreach ($planned_impacts as $imp) {
            if ((float) ($imp['delta_score'] ?? 0) <= 0) {
                continue;
            }
            $lines[] = sprintf('   - %s (Δscore %.2f)', $imp['control_name'] ?? '', (float) $imp['delta_score']);
        }
    } elseif ($virtual !== null) {
        $lines[] = '3) No planned controls — flow: Current → Baseline → Target.';
    }

    $lines[] = '';
    $lines[] = 'Control contribution table:';
    $lines[] = sprintf('%-10s | %-45s | %6s | %6s | %s', 'Type', 'Control Name', 'CE_L', 'CE_I', 'Source');
    $lines[] = str_repeat('-', 90);
    foreach ($table as $row) {
        $lines[] = sprintf(
            '%-10s | %-45s | %5.0f%% | %5.0f%% | %s',
            (string) $row['type'],
            mb_substr((string) $row['control_name'], 0, 45),
            (float) $row['CE_L'] * 100.0,
            (float) $row['CE_I'] * 100.0,
            (string) $row['source']
        );
    }

    if ($breakdown_pct['baseline_pct'] > CE_AUDIT_BASELINE_DOMINANCE_THRESHOLD * 100.0) {
        $lines[] = '';
        $lines[] = sprintf(
            'Note: %.0f%% of total reduction comes from baseline posture — not from individual planned controls.',
            $breakdown_pct['baseline_pct']
        );
    }

    return implode("\n", $lines);
}

function ce_risk_audit_explain_audit_note(?array $virtual): string
{
    if ($virtual === null) {
        return 'No virtual baseline control — CE_baseline is zero or absent. Explain uses real controls only.';
    }

    return sprintf(
        'Audit note: "%s" is a virtual explain-only control (control_id=%d, type=virtual, source=phase5_migration). '
        . 'It is NOT stored in the database, does NOT affect scoring (CE_baseline already applied in pipeline), '
        . 'and exists solely to make Phase 5 migration posture auditable.',
        CE_VIRTUAL_BASELINE_CONTROL_NAME,
        CE_VIRTUAL_BASELINE_CONTROL_ID
    );
}

/**
 * Render HTML contribution table for UI.
 *
 * @param array<string, mixed> $audit_package ce_risk_audit_explain_build()
 */
function ce_risk_audit_explain_render_table(array $audit_package): void
{
    global $lang, $escaper;

    $table = (array) ($audit_package['control_contribution_table'] ?? []);
    if ($table === []) {
        return;
    }

    echo "<div class='table-responsive ce-audit-contrib-table mt-2'><table class='table table-sm table-bordered mb-0'>";
    echo '<thead><tr><th>' . $escaper->escapeHtml($lang['AuditTableType'] ?? 'Type')
        . '</th><th>' . $escaper->escapeHtml($lang['ControlName'] ?? 'Control Name')
        . '</th><th>CE_L</th><th>CE_I</th><th>' . $escaper->escapeHtml($lang['Source'] ?? 'Source') . '</th></tr></thead><tbody>';
    foreach ($table as $row) {
        $badge = !empty($row['virtual'])
            ? " <span class='badge bg-secondary'>" . $escaper->escapeHtml($lang['VirtualControlBadge'] ?? 'Virtual') . '</span>'
            : '';
        echo '<tr><td>' . $escaper->escapeHtml((string) ($row['type'] ?? '')) . '</td><td>'
            . $escaper->escapeHtml((string) ($row['control_name'] ?? '')) . $badge . '</td><td>'
            . $escaper->escapeHtml(number_format((float) ($row['CE_L'] ?? 0) * 100, 0)) . '%</td><td>'
            . $escaper->escapeHtml(number_format((float) ($row['CE_I'] ?? 0) * 100, 0)) . '%</td><td>'
            . $escaper->escapeHtml((string) ($row['source'] ?? '')) . '</td></tr>';
    }
    echo '</tbody></table></div>';
}
