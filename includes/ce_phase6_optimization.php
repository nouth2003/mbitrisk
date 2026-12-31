<?php

declare(strict_types=1);

/**
 * Phase 6 — Control Optimization & deterministic AI Explain (CE baseline model).
 *
 * Target CE: CE_total_axis = 1 − (1 − CE_baseline) × Π(1 − CE_planned_real)
 * All scores recomputed via ce_build_target_leg_independent / pipeline — no cache, no L/I.
 */

require_once __DIR__ . '/ce_target_baseline.php';
require_once __DIR__ . '/ce_virtual_baseline_control.php';
require_once __DIR__ . '/ce_pipeline.php';

const CE_PHASE6_MARGINAL_TABLE = 'control_marginal_impact';
const CE_PHASE6_PIPELINE_VERSION = 'phase6_optimization';

/**
 * @param resource|PDO|null $db
 */
function ce_phase6_ensure_schema($db = null): bool
{
    $owned = false;
    if ($db === null) {
        $db = db_open();
        $owned = true;
    }
    try {
        if (!function_exists('table_exists') || !table_exists('risk_scoring')) {
            return false;
        }
        ce_target_baseline_ensure_schema($db);
        if (!table_exists(CE_PHASE6_MARGINAL_TABLE)) {
            $db->exec("
                CREATE TABLE IF NOT EXISTS `" . CE_PHASE6_MARGINAL_TABLE . "` (
                    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                    `risk_id` INT NOT NULL,
                    `control_id` INT NOT NULL,
                    `delta_score` DECIMAL(10,4) NOT NULL DEFAULT 0,
                    `delta_l` INT NOT NULL DEFAULT 0,
                    `delta_i` INT NOT NULL DEFAULT 0,
                    `computed_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    PRIMARY KEY (`id`),
                    UNIQUE KEY `uq_risk_control` (`risk_id`, `control_id`),
                    KEY `idx_risk_delta` (`risk_id`, `delta_score`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
            ");
        }

        return true;
    } finally {
        if ($owned) {
            db_close($db);
        }
    }
}

/**
 * @return array<string, mixed>|null
 */
function ce_phase6_load_scoring_row(int $internal_id): ?array
{
    if ($internal_id <= 0 || !table_exists('risk_scoring')) {
        return null;
    }
    $extra = '';
    if (field_exists_in_table('target_ce_baseline_l', 'risk_scoring')) {
        $extra .= ', rs.target_ce_baseline_l, rs.target_ce_baseline_i';
    }
    if (field_exists_in_table('ce_source', 'risk_scoring')) {
        $extra .= ', rs.ce_source, rs.ce_pipeline_version';
    }

    $db = db_open();
    $stmt = $db->prepare("
        SELECT rs.id, rs.CLASSIC_likelihood, rs.CLASSIC_impact,
               rs.current_likelihood, rs.current_impact,
               rs.current_risk, rs.target_risk
               {$extra}
        FROM risk_scoring rs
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
 * Combined CE scalar (multiplicative survival across axes).
 */
function ce_phase6_ce_total_scalar(float $ce_l, float $ce_i): float
{
    $surv = (1.0 - max(0.0, min(1.0, $ce_l))) * (1.0 - max(0.0, min(1.0, $ce_i)));

    return max(0.0, min(1.0, round(1.0 - $surv, 6)));
}

/**
 * Compute target leg from planned control rows (Phase 5 baseline-aware).
 *
 * @param array<string, mixed> $row
 * @param array<int, array<string, mixed>> $current_controls
 * @param array<int, array<string, mixed>> $planned_controls
 * @return array<string, mixed>
 */
function ce_phase6_compute_target_from_planned(
    int $internal_id,
    array $row,
    array $current_controls,
    array $planned_controls
): array {
    if (!function_exists('ce_build_target_leg_independent')) {
        require_once __DIR__ . '/ce_risk_scoring.php';
    }

    $classic_l = max(1, min(5, (int) ($row['CLASSIC_likelihood'] ?? 1)));
    $classic_i = max(1, min(5, (int) ($row['CLASSIC_impact'] ?? 1)));
    $planned = ce_target_baseline_filter_controls($planned_controls);
    $baseline = ce_target_baseline_from_row($row);

    $ce_current_l = 0.0;
    $ce_current_i = 0.0;
    if (!empty($current_controls)) {
        $cur_stages = compute_ce_pipeline_stages($current_controls, []);
        $ce_current_l = (float) ($cur_stages['CE_L_current'] ?? 0);
        $ce_current_i = (float) ($cur_stages['CE_I_current'] ?? 0);
    }

    if ($baseline !== null) {
        $totals = ce_get_target_total_ce($internal_id, $row, $planned);
        $ce_l = (float) $totals['CE_L'];
        $ce_i = (float) $totals['CE_I'];
        $has_target = true;
        $breakdown = [
            'CE_baseline_L' => (float) $totals['CE_baseline_L'],
            'CE_baseline_I' => (float) $totals['CE_baseline_I'],
            'CE_planned_real_L' => (float) $totals['CE_planned_real_L'],
            'CE_planned_real_I' => (float) $totals['CE_planned_real_I'],
            'CE_current_L' => $ce_current_l,
            'CE_current_I' => $ce_current_i,
            'model' => 'phase5_baseline_multiplicative',
        ];
    } else {
        $stages = compute_ce_pipeline_stages($current_controls, $planned);
        $ce_l = (float) ($stages['CE_L_target'] ?? 0);
        $ce_i = (float) ($stages['CE_I_target'] ?? 0);
        $has_target = !empty($planned);
        $breakdown = [
            'CE_baseline_L' => 0.0,
            'CE_baseline_I' => 0.0,
            'CE_planned_real_L' => $ce_l,
            'CE_planned_real_I' => $ce_i,
            'CE_current_L' => $ce_current_l,
            'CE_current_I' => $ce_current_i,
            'model' => 'phase4_pipeline_future_state',
        ];
    }

    $current_leg = null;
    if ($ce_current_l > 0 || $ce_current_i > 0) {
        $current_leg = ce_build_leg($classic_l, $classic_i, $ce_current_l, $ce_current_i, true);
    }

    $target = ce_build_target_leg_independent(
        $classic_l,
        $classic_i,
        $ce_l,
        $ce_i,
        $has_target || $baseline !== null,
        $current_leg
    );

    return [
        'L_target' => (int) ($target['L'] ?? 0),
        'I_target' => (int) ($target['I'] ?? 0),
        'score' => (float) ($target['score_display'] ?? $target['score'] ?? 0),
        'CE_L' => $ce_l,
        'CE_I' => $ce_i,
        'CE_total' => ce_phase6_ce_total_scalar($ce_l, $ce_i),
        'breakdown' => $breakdown,
        'planned_count' => count($planned),
        'ce_pipeline_version' => CE_PIPELINE_VERSION,
        'ce_pipeline_mode' => CE_PIPELINE_MODE,
    ];
}

/**
 * Resolve planned control rows by control_id (loads effectiveness from risk).
 *
 * @param array<int, int> $control_ids
 * @return array<int, array<string, mixed>>
 */
function ce_phase6_resolve_planned_rows(int $internal_id, array $control_ids): array
{
    $control_ids = array_values(array_unique(array_filter(array_map('intval', $control_ids))));
    if ($control_ids === []) {
        return [];
    }

    $controls = ce_load_control_effectiveness($internal_id);
    $all = array_merge($controls['planned'] ?? [], $controls['current'] ?? []);
    $by_cid = [];
    foreach ($all as $row) {
        if (!is_array($row)) {
            continue;
        }
        $cid = (int) ($row['control_id'] ?? 0);
        if ($cid > 0 && !isset($by_cid[$cid])) {
            $by_cid[$cid] = $row;
        }
    }

    $out = [];
    foreach ($control_ids as $cid) {
        if (!isset($by_cid[$cid])) {
            continue;
        }
        $row = $by_cid[$cid];
        $row['status'] = 'planned';
        $out[] = $row;
    }

    return ce_target_baseline_filter_controls($out);
}

/**
 * @return array<string, mixed>
 */
function ce_phase6_simulate_ce(int $risk_id, array $planned_control_ids): array
{
    $internal = function_exists('get_internal_risk_id') ? get_internal_risk_id($risk_id) : (int) $risk_id;
    if ($internal <= 0) {
        return ['ok' => false, 'error' => 'invalid_risk_id'];
    }

    $row = ce_phase6_load_scoring_row($internal);
    if ($row === null) {
        return ['ok' => false, 'error' => 'risk_not_found'];
    }

    $controls = ce_load_control_effectiveness($internal);
    $current = $controls['current'] ?? [];
    $planned = ce_phase6_resolve_planned_rows($internal, $planned_control_ids);
    if ($planned_control_ids !== [] && $planned === []) {
        return ['ok' => false, 'error' => 'no_matching_controls'];
    }

    $result = ce_phase6_compute_target_from_planned($internal, $row, $current, $planned);

    return [
        'ok' => true,
        'risk_id' => function_exists('get_display_risk_id') ? get_display_risk_id($internal) : $internal,
        'internal_id' => $internal,
        'L_target' => $result['L_target'],
        'I_target' => $result['I_target'],
        'score' => $result['score'],
        'CE_L' => $result['CE_L'],
        'CE_I' => $result['CE_I'],
        'CE_total' => $result['CE_total'],
        'breakdown' => $result['breakdown'],
        'planned_control_ids' => array_map(static fn ($r) => (int) ($r['control_id'] ?? 0), $planned),
        'ce_pipeline_version' => CE_PIPELINE_VERSION,
    ];
}

/**
 * Leave-one-out marginal impact for each real planned control.
 *
 * @return array<int, array<string, mixed>>
 */
function ce_phase6_compute_marginal_impacts(int $risk_id, bool $persist = false): array
{
    ce_phase6_ensure_schema();

    $internal = function_exists('get_internal_risk_id') ? get_internal_risk_id($risk_id) : (int) $risk_id;
    if ($internal <= 0) {
        return [];
    }

    $row = ce_phase6_load_scoring_row($internal);
    if ($row === null) {
        return [];
    }

    $controls = ce_load_control_effectiveness($internal);
    $current = $controls['current'] ?? [];
    $planned = ce_target_baseline_filter_controls($controls['planned'] ?? []);
    if ($planned === []) {
        return [];
    }

    $with = ce_phase6_compute_target_from_planned($internal, $row, $current, $planned);
    $impacts = [];

    foreach ($planned as $ctrl) {
        $cid = (int) ($ctrl['control_id'] ?? 0);
        if ($cid <= 0) {
            continue;
        }
        $without_planned = array_values(array_filter(
            $planned,
            static fn ($r) => (int) ($r['control_id'] ?? 0) !== $cid
        ));
        $without = ce_phase6_compute_target_from_planned($internal, $row, $current, $without_planned);

        $delta_score = round((float) $with['score'] - (float) $without['score'], 4);
        $delta_l = (int) $with['L_target'] - (int) $without['L_target'];
        $delta_i = (int) $with['I_target'] - (int) $without['I_target'];

        $name = (string) ($ctrl['short_name'] ?? $ctrl['control_name'] ?? ('Control #' . $cid));
        $impacts[] = [
            'risk_id' => $internal,
            'control_id' => $cid,
            'control_name' => $name,
            'delta_score' => $delta_score,
            'delta_l' => $delta_l,
            'delta_i' => $delta_i,
            'score_with' => (float) $with['score'],
            'score_without' => (float) $without['score'],
            'CE_L' => (float) ($ctrl['effectiveness_likelihood'] ?? $ctrl['ce_likelihood'] ?? 0),
            'CE_I' => (float) ($ctrl['effectiveness_impact'] ?? $ctrl['ce_impact'] ?? 0),
        ];
    }

    usort($impacts, static fn ($a, $b) => ($b['delta_score'] <=> $a['delta_score']) ?: ($a['control_id'] <=> $b['control_id']));

    if ($persist && $impacts !== []) {
        $db = db_open();
        $del = $db->prepare('DELETE FROM `' . CE_PHASE6_MARGINAL_TABLE . '` WHERE risk_id = :rid');
        $del->execute([':rid' => $internal]);
        $ins = $db->prepare("
            INSERT INTO `" . CE_PHASE6_MARGINAL_TABLE . "`
                (risk_id, control_id, delta_score, delta_l, delta_i)
            VALUES (:rid, :cid, :ds, :dl, :di)
        ");
        foreach ($impacts as $imp) {
            $ins->execute([
                ':rid' => $internal,
                ':cid' => (int) $imp['control_id'],
                ':ds' => (float) $imp['delta_score'],
                ':dl' => (int) $imp['delta_l'],
                ':di' => (int) $imp['delta_i'],
            ]);
        }
        db_close($db);
    }

    return $impacts;
}

/**
 * @return array<int, array<string, mixed>>
 */
function ce_phase6_rank_top_controls(int $risk_id, int $limit = 3): array
{
    $impacts = ce_phase6_compute_marginal_impacts($risk_id, false);

    return array_slice($impacts, 0, max(1, $limit));
}

/**
 * Greedy knapsack: maximize Σ delta_score subject to Σ cost ≤ budget.
 *
 * @param array<int, array<string, mixed>> $candidates each: control_id, delta_score, cost
 * @return array<string, mixed>
 */
function ce_phase6_knapsack_optimize(array $candidates, float $budget): array
{
    $budget = max(0.0, $budget);
    $items = [];
    foreach ($candidates as $c) {
        $cid = (int) ($c['control_id'] ?? 0);
        $delta = (float) ($c['delta_score'] ?? 0);
        $cost = (float) ($c['cost'] ?? 0);
        if ($cid <= 0 || $delta <= 0 || $cost <= 0) {
            continue;
        }
        $items[] = [
            'control_id' => $cid,
            'control_name' => (string) ($c['control_name'] ?? ''),
            'delta_score' => $delta,
            'cost' => $cost,
            'roi' => round($delta / $cost, 6),
        ];
    }

    usort($items, static fn ($a, $b) => ($b['roi'] <=> $a['roi']) ?: ($b['delta_score'] <=> $a['delta_score']));

    $selected = [];
    $total_cost = 0.0;
    $total_delta = 0.0;
    foreach ($items as $item) {
        if ($total_cost + $item['cost'] > $budget + 1e-9) {
            continue;
        }
        $total_cost += $item['cost'];
        $total_delta += $item['delta_score'];
        $selected[] = $item;
    }

    return [
        'budget' => $budget,
        'selected' => $selected,
        'total_cost' => round($total_cost, 2),
        'total_delta_score' => round($total_delta, 4),
        'candidate_count' => count($items),
        'algorithm' => 'greedy_roi_knapsack',
    ];
}

/**
 * Build optimization candidates from marginal impacts + framework cost.
 *
 * @return array<string, mixed>
 */
function ce_phase6_optimize_risk(int $risk_id, float $budget): array
{
    $impacts = ce_phase6_compute_marginal_impacts($risk_id, true);
    $candidates = [];
    foreach ($impacts as $imp) {
        $cid = (int) $imp['control_id'];
        $cost = ce_phase6_control_cost($cid);
        $candidates[] = array_merge($imp, ['cost' => $cost]);
    }

    $knapsack = ce_phase6_knapsack_optimize($candidates, $budget);

    return [
        'risk_id' => $risk_id,
        'marginal_impacts' => $impacts,
        'optimization' => $knapsack,
        'top_controls' => array_slice($impacts, 0, 3),
    ];
}

function ce_phase6_control_cost(int $control_id): float
{
    if ($control_id <= 0 || !table_exists('framework_controls')) {
        return 1.0;
    }
    $db = db_open();
    $stmt = $db->prepare('SELECT cost_estimate, mitigation_percent FROM framework_controls WHERE id = :id LIMIT 1');
    $stmt->bindValue(':id', $control_id, PDO::PARAM_INT);
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
    db_close($db);

    $cost = (float) ($row['cost_estimate'] ?? 0);
    if ($cost > 0) {
        return $cost;
    }
    $pct = (int) ($row['mitigation_percent'] ?? 0);

    return $pct > 0 ? (float) $pct : 1.0;
}

/**
 * Deterministic explain layer — no LLM, exact CE math.
 *
 * @return array<string, mixed>
 */
function ce_phase6_build_explanation(int $risk_id): array
{
    if (!function_exists('ce_risk_audit_explain_build')) {
        require_once __DIR__ . '/ce_risk_audit_explain.php';
    }

    $audit = ce_risk_audit_explain_build($risk_id);
    if (empty($audit['ok'])) {
        return $audit;
    }

    $internal = (int) ($audit['internal_id'] ?? 0);
    $impacts = $internal > 0 ? ce_phase6_compute_marginal_impacts($internal, false) : [];

    return array_merge($audit, [
        'contributions' => $audit['control_contribution_table'] ?? [],
        'audit_controls' => $audit['control_contribution_table'] ?? [],
        'audit_controls_ranked' => $audit['control_contribution_table'] ?? [],
        'top_controls' => array_slice($impacts, 0, 3),
        'breakdown' => [
            'inherent' => ['score' => $audit['summary']['inherent_score'] ?? 0],
            'current' => [
                'score' => $audit['summary']['current_score'] ?? 0,
                'CE_L' => $audit['ce_values']['CE_current_L'] ?? 0,
                'CE_I' => $audit['ce_values']['CE_current_I'] ?? 0,
            ],
            'baseline' => [
                'CE_L' => $audit['ce_values']['CE_baseline_L'] ?? 0,
                'CE_I' => $audit['ce_values']['CE_baseline_I'] ?? 0,
            ],
            'planned_real' => [
                'CE_L' => $audit['ce_values']['CE_planned_real_L'] ?? 0,
                'CE_I' => $audit['ce_values']['CE_planned_real_I'] ?? 0,
            ],
            'target' => ['score' => $audit['summary']['target_score'] ?? 0],
        ],
        'lines' => $audit['narrative_lines'] ?? [],
    ]);
}

function ce_phase6_format_contribution_pct(float $delta, float $total_reduction): string
{
    if ($total_reduction <= 0) {
        return '0%';
    }
    $pct = max(0.0, min(100.0, ($delta / $total_reduction) * 100.0));

    return number_format($pct, 0) . '%';
}

function ce_phase6_format_ce_pct(float $ce): string
{
    return number_format(max(0.0, min(1.0, $ce)) * 100.0, 0) . '%';
}

/**
 * Portfolio optimization wrapper (existing Pareto/knapsack stack).
 *
 * @param array<int, int> $risk_ids
 * @return array<string, mixed>
 */
function ce_phase6_portfolio_optimize(array $risk_ids, float $budget): array
{
    if (!class_exists('PortfolioOptimizationService')) {
        require_once __DIR__ . '/ce_ai/bootstrap.php';
    }
    if (!class_exists('PortfolioOptimizationService')) {
        return ['ok' => false, 'error' => 'portfolio_optimizer_unavailable'];
    }

    $result = PortfolioOptimizationService::optimize($risk_ids, $budget);
    $candidates = PortfolioOptimizationService::getPortfolioCandidates($risk_ids);

    return [
        'ok' => true,
        'budget' => $budget,
        'risk_ids' => $risk_ids,
        'portfolio' => PortfolioOptimizationService::formatApiResponse($result, $candidates['coverage_map'] ?? []),
        'ce_pipeline_version' => CE_PIPELINE_VERSION,
    ];
}

/**
 * Full Phase 6 package for UI / API.
 *
 * @return array<string, mixed>
 */
function ce_phase6_risk_intelligence_package(int $risk_id): array
{
    $internal = function_exists('get_internal_risk_id') ? get_internal_risk_id($risk_id) : (int) $risk_id;
    $display = $internal > 0 && function_exists('get_display_risk_id')
        ? get_display_risk_id($internal)
        : $risk_id;

    $impacts = ce_phase6_compute_marginal_impacts($display, false);
    $explain = ce_phase6_build_explanation($display);

    if (!function_exists('get_risk_scores')) {
        require_once __DIR__ . '/ce_risk_scoring.php';
    }
    $scores = get_risk_scores($display);

    return [
        'ok' => true,
        'risk_id' => $display,
        'scores' => is_array($scores) ? [
            'current_score' => (float) ($scores['current']['score_display'] ?? $scores['current']['score'] ?? 0),
            'target_score' => (float) ($scores['target']['score_display'] ?? $scores['target']['score'] ?? 0),
            'target_baseline' => $scores['target_baseline'] ?? null,
        ] : null,
        'marginal_impacts' => $impacts,
        'top_controls' => array_slice($impacts, 0, 3),
        'audit_controls' => $explain['audit_controls'] ?? [],
        'virtual_baseline_control' => $explain['virtual_baseline_control'] ?? null,
        'explanation' => $explain,
        'ce_pipeline_version' => CE_PIPELINE_VERSION,
    ];
}
