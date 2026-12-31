<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

require_once realpath(__DIR__ . '/ce_risk_scoring_ui.php');
require_once realpath(__DIR__ . '/ce_optimization.php');

/**
 * Heuristic cost (USD) from framework control priority when no explicit cost exists.
 */
function ce_optimization_heuristic_cost(array $control): float
{
    $prio = (int) ($control['control_priority'] ?? 5);
    if ($prio <= 2) {
        return 15000.0;
    }
    if ($prio <= 4) {
        return 10000.0;
    }

    return 5000.0;
}

/**
 * Heuristic implementation time (days) from control priority.
 */
function ce_optimization_heuristic_time(array $control): int
{
    $prio = (int) ($control['control_priority'] ?? 5);
    if ($prio <= 2) {
        return 60;
    }
    if ($prio <= 4) {
        return 45;
    }

    return 30;
}

/**
 * Infer L / I / both from effectiveness fractions.
 */
function ce_optimization_infer_applies_to(float $el, float $ei): string
{
    if ($el > 0.0 && $ei > 0.0) {
        return 'both';
    }
    if ($el > 0.0) {
        return 'L';
    }
    if ($ei > 0.0) {
        return 'I';
    }

    return 'both';
}

/**
 * Build optimization candidate rows from mitigation-linked controls.
 *
 * @return array<int, array<string, mixed>>
 */
function ce_optimization_build_candidates(int $risk_display_id, $mitigation_controls, int $mitigation_id): array
{
    if (!ce_ui_is_active()) {
        return [];
    }

    $internal_id = get_internal_risk_id($risk_display_id);
    if ($internal_id <= 0) {
        return [];
    }

    $rows = ce_ui_merged_control_rows($internal_id, $mitigation_controls, 'current', $mitigation_id);
    if ($rows === []) {
        return [];
    }

    if (!function_exists('get_framework_control')) {
        require_once realpath(__DIR__ . '/governance.php');
    }

    $candidates = [];
    foreach ($rows as $row) {
        $cid = (int) ($row['control_id'] ?? 0);
        if ($cid <= 0) {
            continue;
        }

        $control = get_framework_control($cid);
        $el = (float) ($row['effectiveness_likelihood'] ?? 0);
        $ei = (float) ($row['effectiveness_impact'] ?? 0);
        if ($el <= 0.0 && $ei <= 0.0) {
            $el = 0.15;
            $ei = 0.15;
        }

        $type_ids = isset($control['control_type_ids']) ? (string) $control['control_type_ids'] : '';
        $type = $type_ids !== '' ? 'control' : 'control';

        $candidates[] = [
            'control_id' => $cid,
            'control_name' => (string) ($row['control_name'] ?? ('#' . $cid)),
            'control_number' => (string) ($row['control_number'] ?? ''),
            'description' => (string) ($control['description'] ?? ''),
            'effectiveness_likelihood' => $el,
            'effectiveness_impact' => $ei,
            'cost' => ce_optimization_heuristic_cost($control),
            'implementation_time' => ce_optimization_heuristic_time($control),
            'type' => $type,
            'applies_to' => ce_optimization_infer_applies_to($el, $ei),
        ];
    }

    return $candidates;
}

/**
 * @param array<int, array<string, mixed>> $solutions
 * @param array<int, array<string, mixed>> $candidates
 * @return array<int, array<string, mixed>>
 */
function ce_optimization_format_solutions_for_api(array $solutions, array $candidates, float $baseline_score): array
{
    $index = ce_optimization_index_candidates($candidates);
    $formatted = [];
    $rank = 0;

    foreach ($solutions as $solution) {
        $rank++;
        $risk_score = (float) ($solution['risk_score'] ?? $baseline_score);
        $reduction = (float) ($solution['risk_reduction'] ?? 0.0);
        $reduction_pct = $baseline_score > 1e-9
            ? round(($reduction / $baseline_score) * 100.0, 1)
            : 0.0;

        $control_rows = [];
        foreach ($solution['controls'] ?? [] as $cid) {
            $cid = (int) $cid;
            $c = $index[$cid] ?? null;
            if ($c === null) {
                continue;
            }
            $control_rows[] = [
                'control_id' => $cid,
                'type' => (string) ($c['type'] ?? 'control'),
                'effect_l' => round((float) ($c['effectiveness_likelihood'] ?? 0) * 100.0, 1),
                'effect_i' => round((float) ($c['effectiveness_impact'] ?? 0) * 100.0, 1),
                'cost' => (float) ($c['cost'] ?? 0),
                'name' => (string) ($c['control_name'] ?? ''),
                'description' => (string) ($c['description'] ?? ''),
                'applies_to' => (string) ($c['applies_to'] ?? 'both'),
            ];
        }

        $explain = [];
        foreach ($solution['why_selected'] ?? [] as $item) {
            if (!is_array($item)) {
                continue;
            }
            $explain[] = [
                'control_id' => (int) ($item['control_id'] ?? 0),
                'reason' => (string) ($item['reason'] ?? ''),
                'impact' => ce_optimization_impact_badge_from_reason((string) ($item['reason'] ?? '')),
            ];
        }

        $formatted[] = [
            'rank' => $rank,
            'is_best' => $rank === 1,
            'controls' => $solution['controls'] ?? [],
            'control_rows' => $control_rows,
            'risk_score' => $risk_score,
            'risk_reduction' => $reduction,
            'risk_reduction_percent' => $reduction_pct,
            'total_cost' => (float) ($solution['total_cost'] ?? 0),
            'total_time' => (int) ($solution['total_time'] ?? 0),
            'efficiency' => $solution['efficiency'] ?? 0,
            'meets_target' => $solution['meets_target'] ?? null,
            'why_selected' => $explain,
        ];
    }

    return $formatted;
}

function ce_optimization_impact_badge_from_reason(string $reason): string
{
    if (preg_match('/raises raw score by ([0-9.]+)/', $reason, $m)) {
        $delta = (float) $m[1];
        if ($delta >= 3.0) {
            return 'high';
        }
        if ($delta >= 1.0) {
            return 'medium';
        }

        return 'low';
    }

    return 'medium';
}

/**
 * Recommend Controls (Optimization) panel on risk mitigation view.
 */
function display_ce_optimization_panel(int $risk_display_id, $mitigation_controls, int $mitigation_id): void
{
    if (!ce_ui_is_active()) {
        return;
    }

    global $lang, $escaper;

    if (!defined('IN_SIMPLERISK')) {
        define('IN_SIMPLERISK', true);
    }
    if (!function_exists('get_csrf_token')) {
        require_once realpath(__DIR__ . '/csrf.php');
    }
    $csrf = get_csrf_token();

    $scores = get_risk_scores($risk_display_id);
    $baseline = $scores !== false ? (float) $scores['current']['score'] : 0.0;
    $candidates = ce_optimization_build_candidates($risk_display_id, $mitigation_controls, $mitigation_id);
    $candidate_count = count($candidates);

    $title = $lang['CERecommendControlsTitle'] ?? 'Recommend Controls (Optimization)';
    $emptyMsg = $lang['CERecommendControlsEmpty'] ?? 'Run optimization to see recommended controls';
    $noCandidates = $lang['CERecommendControlsNoCandidates'] ?? 'Link mitigation controls to enable optimization.';
    $budgetLabel = $lang['CEOptBudget'] ?? 'Budget';
    $maxControlsLabel = $lang['CEOptMaxControls'] ?? 'Max Controls';
    $timeLabel = $lang['CEOptMaxTime'] ?? 'Max Implementation Time (days)';
    $targetLabel = $lang['CEOptTargetScore'] ?? 'Target Risk Score (optional)';
    $strategyLabel = $lang['CEOptStrategy'] ?? 'Strategy Mode';
    $runLabel = $lang['CEOptRun'] ?? 'Run Optimization';
    $showContribution = $lang['CEOptShowContribution'] ?? 'Show Control Contribution';
    $baselineLabel = $lang['CEOptBaselineRisk'] ?? 'Baseline Risk';
    $optimizedLabel = $lang['CEOptOptimizedRisk'] ?? 'Optimized Risk';
    $reductionLabel = $lang['CEOptReduction'] ?? 'Reduction';
    $whyLabel = $lang['CEOptWhySelected'] ?? 'Why selected';
    $applyPreview = $lang['CEOptApplyPreview'] ?? 'Apply Scenario Preview';
    $bestBadge = $lang['CEOptBest'] ?? 'Best';
    $solutionLabel = $lang['CEOptSolution'] ?? 'Solution';
    $riskScoreLabel = $lang['CEOptRiskScore'] ?? 'Risk Score';
    $riskReductionLabel = $lang['CEOptRiskReduction'] ?? 'Risk Reduction';
    $totalCostLabel = $lang['CEOptTotalCost'] ?? 'Total Cost';
    $totalTimeLabel = $lang['CEOptTotalTime'] ?? 'Total Time';
    $controlIdLabel = $lang['CEOptControlId'] ?? 'Control ID';
    $typeLabel = $lang['CEOptType'] ?? 'Type';
    $effectLabel = $lang['CEOptEffect'] ?? 'Effect (L/I)';
    $costLabel = $lang['CEOptCost'] ?? 'Cost';

    $apiUrl = '../api/optimize_controls.php';

    if (!function_exists('ce_render_intel_collapsible_panel')) {
        require_once realpath(__DIR__ . '/ce_mitigation_controls_ui.php');
    }

    $header_suffix = $candidate_count > 0
        ? "<span class='text-muted ms-2'>(" . (int) $candidate_count . ")</span>"
        : '';
    $body_attrs = "id='ce-optimization-panel'"
        . " data-risk-id='" . (int) $risk_display_id . "'"
        . " data-baseline-score='" . $escaper->escapeHtml((string) $baseline) . "'"
        . " data-api-url='" . $escaper->escapeHtml($apiUrl) . "'"
        . " data-candidate-count='" . (int) $candidate_count . "'";

    ce_render_intel_collapsible_panel(
        'optimization',
        $risk_display_id,
        $title,
        static function () use (
            $escaper,
            $lang,
            $csrf,
            $candidate_count,
            $noCandidates,
            $budgetLabel,
            $maxControlsLabel,
            $timeLabel,
            $targetLabel,
            $strategyLabel,
            $runLabel,
            $showContribution,
            $baselineLabel,
            $optimizedLabel,
            $reductionLabel,
            $emptyMsg,
            $solutionLabel,
            $bestBadge,
            $riskScoreLabel,
            $riskReductionLabel,
            $totalCostLabel,
            $totalTimeLabel,
            $whyLabel,
            $applyPreview,
            $controlIdLabel,
            $typeLabel,
            $effectLabel,
            $costLabel
        ): void {
            if ($candidate_count === 0) {
                echo "
                    <div class='alert alert-warning mb-3'>" . $escaper->escapeHtml($noCandidates) . "</div>
                ";
            }

            echo "
                <input type='hidden' id='ce_opt_csrf_token' value='" . $escaper->escapeHtml($csrf) . "'>
                <div class='ce-opt-input-section mb-3'>
                    <div class='row g-3'>
                        <div class='col-md-4'>
                            <label class='form-label' for='opt_budget'>" . $escaper->escapeHtml($budgetLabel) . "</label>
                            <input type='number' min='1' step='1' class='form-control form-control-sm' id='opt_budget' placeholder='e.g. 50000' value='50000'>
                        </div>
                        <div class='col-md-4'>
                            <label class='form-label' for='opt_max_controls'>" . $escaper->escapeHtml($maxControlsLabel) . "</label>
                            <input type='number' min='1' step='1' class='form-control form-control-sm' id='opt_max_controls' value='5'>
                        </div>
                        <div class='col-md-4'>
                            <label class='form-label' for='opt_time'>" . $escaper->escapeHtml($timeLabel) . "</label>
                            <input type='number' min='1' step='1' class='form-control form-control-sm' id='opt_time' value='90'>
                        </div>
                        <div class='col-md-4'>
                            <label class='form-label' for='opt_target_score'>" . $escaper->escapeHtml($targetLabel) . "</label>
                            <input type='number' min='0' step='0.01' class='form-control form-control-sm' id='opt_target_score' placeholder=''>
                        </div>
                        <div class='col-md-4'>
                            <label class='form-label' for='opt_strategy'>" . $escaper->escapeHtml($strategyLabel) . "</label>
                            <select class='form-select form-select-sm' id='opt_strategy'>
                                <option value='auto' selected>auto</option>
                                <option value='greedy'>greedy (fast)</option>
                                <option value='optimal'>optimal (slow, small sets)</option>
                            </select>
                        </div>
                        <div class='col-md-4 d-flex align-items-end gap-2'>
                            <button type='button' class='btn btn-primary btn-sm' id='btn_run_optimization' "
                . ($candidate_count === 0 ? 'disabled' : '') . ">
                                " . $escaper->escapeHtml($runLabel) . "
                            </button>
                            <button type='button' class='btn btn-outline-secondary btn-sm' id='btn_show_contribution' "
                . ($candidate_count === 0 ? 'disabled' : '') . ">
                                " . $escaper->escapeHtml($showContribution) . "
                            </button>
                        </div>
                    </div>
                </div>

                <div id='ce-opt-loading' class='text-center py-3 d-none'>
                    <div class='spinner-border text-primary spinner-border-sm' role='status'><span class='visually-hidden'>Loading</span></div>
                </div>
                <div id='ce-opt-error' class='alert alert-danger d-none py-2' role='alert'></div>

                <div id='ce-opt-comparison' class='mb-3 d-none'>
                    <div class='row text-center mb-2'>
                        <div class='col-4'><strong>" . $escaper->escapeHtml($baselineLabel) . ":</strong> <span id='ce-opt-baseline-display'></span></div>
                        <div class='col-4'><strong>" . $escaper->escapeHtml($optimizedLabel) . ":</strong> <span id='ce-opt-optimized-display'></span></div>
                        <div class='col-4'><strong>" . $escaper->escapeHtml($reductionLabel) . ":</strong> <span id='ce-opt-reduction-display'></span></div>
                    </div>
                    <div class='progress' style='height: 24px;'>
                        <div id='ce-opt-bar-baseline' class='progress-bar bg-danger' role='progressbar' style='width: 50%'></div>
                        <div id='ce-opt-bar-optimized' class='progress-bar bg-success' role='progressbar' style='width: 50%'></div>
                    </div>
                </div>

                <div id='ce-opt-contribution' class='mb-3 d-none'></div>

                <div id='ce-opt-results-empty' class='text-muted text-center py-3'>
                    " . $escaper->escapeHtml($emptyMsg) . "
                </div>
                <div id='ce-opt-results' class='d-none'></div>

                <template id='ce-opt-solution-labels'
                    data-solution='" . $escaper->escapeHtml($solutionLabel) . "'
                    data-best='" . $escaper->escapeHtml($bestBadge) . "'
                    data-risk-score='" . $escaper->escapeHtml($riskScoreLabel) . "'
                    data-risk-reduction='" . $escaper->escapeHtml($riskReductionLabel) . "'
                    data-total-cost='" . $escaper->escapeHtml($totalCostLabel) . "'
                    data-total-time='" . $escaper->escapeHtml($totalTimeLabel) . "'
                    data-why='" . $escaper->escapeHtml($whyLabel) . "'
                    data-apply='" . $escaper->escapeHtml($applyPreview) . "'
                    data-control-id='" . $escaper->escapeHtml($controlIdLabel) . "'
                    data-type='" . $escaper->escapeHtml($typeLabel) . "'
                    data-effect='" . $escaper->escapeHtml($effectLabel) . "'
                    data-cost='" . $escaper->escapeHtml($costLabel) . "'
                ></template>
            ";
        },
        $header_suffix,
        $body_attrs
    );
}
