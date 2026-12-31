<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

require_once realpath(__DIR__ . '/ce_risk_scoring_ui.php');
require_once realpath(__DIR__ . '/ce_portfolio_optimization_api.php');

/**
 * Portfolio optimization panel for Risk Analytics / multi-risk views.
 *
 * @param array<int, array<string, mixed>> $open_risks from risk_analytics_fetch_open_risks()
 */
function display_ce_portfolio_optimization_panel(array $open_risks = []): void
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

    $risk_options = [];
    foreach ($open_risks as $row) {
        if (!is_array($row)) {
            continue;
        }
        $display_id = (int) ($row['display_id'] ?? $row['risk_id'] ?? 0);
        if ($display_id <= 0) {
            continue;
        }
        if (!check_risk_access_permission($display_id)) {
            continue;
        }
        $internal_id = (int) ($row['internal_id'] ?? 0);
        if ($internal_id <= 0 && function_exists('get_internal_risk_id')) {
            $internal_id = get_internal_risk_id($display_id);
        }
        $public_id = format_risk_public_identifier((string) ($row['risk_code'] ?? ''), $internal_id);
        $risk_options[] = [
            'risk_id' => $display_id,
            'public_id' => $public_id,
            'label' => (string) ($row['subject'] ?? ('Risk #' . $public_id)),
            'inherent_score' => (float) ($row['inherent_score'] ?? $row['inherent']['score'] ?? 0),
        ];
    }
    usort($risk_options, static fn ($a, $b) => (int) $a['risk_id'] <=> (int) $b['risk_id']);

    $title = $lang['CEPortfolioOptTitle'] ?? 'Portfolio Control Optimization';
    $help = $lang['CEPortfolioOptHelp'] ?? 'Allocate a shared budget across multiple risks using marginal CE (P-Core product model). Results are read-only.';
    $budgetLabel = $lang['CEOptBudget'] ?? 'Budget';
    $modeLabel = $lang['CEPortfolioOptMode'] ?? 'Allocation mode';
    $runLabel = $lang['CEPortfolioOptRun'] ?? 'Optimize Portfolio';
    $explainLabel = $lang['CEPortfolioOptExplain'] ?? 'Include explain trace';
    $maxPerRiskLabel = $lang['CEPortfolioOptMaxPerRisk'] ?? 'Max controls per risk';
    $priorityLabel = $lang['CEPortfolioOptPriorityRisks'] ?? 'Priority risk IDs (comma-separated)';
    $selectRisksLabel = $lang['CEPortfolioOptSelectRisks'] ?? 'Risks to include';
    $baselineLabel = $lang['CEPortfolioOptBaselineCE'] ?? 'Baseline CE (portfolio)';
    $optimizedLabel = $lang['CEPortfolioOptPortfolioCE'] ?? 'Portfolio CE';
    $totalCostLabel = $lang['CEOptTotalCost'] ?? 'Total Cost';
    $gainLabel = $lang['CEPortfolioOptTotalGain'] ?? 'Total portfolio gain';
    $emptyLabel = $lang['CEPortfolioOptEmpty'] ?? 'Run optimization to see recommended controls across the portfolio.';
    $hookNote = $lang['CEPortfolioOptHookNote'] ?? 'Selections can be imported into Target Planning (P6.1b) in a future step — no risk state is changed here.';
    $debugLabel = $lang['CEPortfolioOptExplainTrace'] ?? 'Explain / iteration trace';

    $apiUrl = '../api/ce_optimize_portfolio.php';
    $risks_json = json_encode($risk_options, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP);

    echo "
    <div class='card border mb-4' id='ce-portfolio-opt-panel'
         data-api-url='" . $escaper->escapeHtml($apiUrl) . "'
         data-risks='" . $escaper->escapeHtml((string) $risks_json) . "'>
        <div class='card-header d-flex justify-content-between align-items-center'>
            <h5 class='mb-0'>" . $escaper->escapeHtml($title) . "</h5>
            <button type='button' class='btn btn-primary btn-sm' id='btn_portfolio_optimize'>" . $escaper->escapeHtml($runLabel) . "</button>
        </div>
        <div class='card-body'>
            <input type='hidden' id='ce_portfolio_csrf_token' value='" . $escaper->escapeHtml($csrf) . "'>
            <p class='form-text'>" . $escaper->escapeHtml($help) . "</p>

            <div class='row g-3 mb-3'>
                <div class='col-md-3'>
                    <label class='form-label' for='portfolio_opt_budget'>" . $escaper->escapeHtml($budgetLabel) . "</label>
                    <input type='number' min='1' step='1' class='form-control form-control-sm' id='portfolio_opt_budget' value='50000'>
                </div>
                <div class='col-md-3'>
                    <label class='form-label' for='portfolio_opt_mode'>" . $escaper->escapeHtml($modeLabel) . "</label>
                    <select class='form-select form-select-sm' id='portfolio_opt_mode'>
                        <option value='global_greedy'>" . $escaper->escapeHtml($lang['CEPortfolioModeGreedy'] ?? 'Global greedy') . "</option>
                        <option value='priority_first'>" . $escaper->escapeHtml($lang['CEPortfolioModePriority'] ?? 'Priority first') . "</option>
                        <option value='risk_balanced'>" . $escaper->escapeHtml($lang['CEPortfolioModeBalanced'] ?? 'Risk balanced') . "</option>
                        <option value='beam'>" . $escaper->escapeHtml($lang['CEPortfolioModeBeam'] ?? 'Beam search') . "</option>
                    </select>
                </div>
                <div class='col-md-2'>
                    <label class='form-label' for='portfolio_opt_max_per_risk'>" . $escaper->escapeHtml($maxPerRiskLabel) . "</label>
                    <input type='number' min='1' step='1' class='form-control form-control-sm' id='portfolio_opt_max_per_risk' value='5'>
                </div>
                <div class='col-md-4'>
                    <label class='form-label' for='portfolio_opt_priority'>" . $escaper->escapeHtml($priorityLabel) . "</label>
                    <input type='text' class='form-control form-control-sm' id='portfolio_opt_priority' placeholder='101, 205'>
                </div>
            </div>

            <div class='mb-3'>
                <label class='form-label'>" . $escaper->escapeHtml($selectRisksLabel) . "</label>
                <div id='portfolio_opt_risk_list' class='border rounded p-2' style='max-height:160px;overflow-y:auto;'>
    ";

    if ($risk_options === []) {
        echo "<span class='text-muted'>" . $escaper->escapeHtml($lang['CEPortfolioOptNoRisks'] ?? 'No open risks available.') . "</span>";
    } else {
        foreach ($risk_options as $opt) {
            $rid = (int) $opt['risk_id'];
            $ref = $escaper->escapeHtml((string) ($opt['public_id'] ?? $rid));
            $lbl = $escaper->escapeHtml($opt['label']);
            echo "
                    <div class='form-check'>
                        <input class='form-check-input portfolio-risk-cb' type='checkbox' value='{$rid}' id='portfolio_risk_{$rid}' checked>
                        <label class='form-check-label' for='portfolio_risk_{$rid}'>{$ref} — {$lbl}</label>
                    </div>
            ";
        }
    }

    echo "
                </div>
            </div>

            <div class='form-check mb-3'>
                <input class='form-check-input' type='checkbox' id='portfolio_opt_explain'>
                <label class='form-check-label' for='portfolio_opt_explain'>" . $escaper->escapeHtml($explainLabel) . "</label>
            </div>

            <div id='portfolio_opt_loading' class='d-none text-muted mb-2'><span class='spinner-border spinner-border-sm'></span> " . $escaper->escapeHtml($lang['CEPortfolioOptLoading'] ?? 'Optimizing…') . "</div>
            <div id='portfolio_opt_error' class='alert alert-danger d-none'></div>

            <div id='portfolio_opt_results' class='d-none'>
                <div class='row g-3 mb-3'>
                    <div class='col-md-3'><div class='small text-muted'>" . $escaper->escapeHtml($baselineLabel) . "</div><div class='fw-bold' id='portfolio_res_baseline'>—</div></div>
                    <div class='col-md-3'><div class='small text-muted'>" . $escaper->escapeHtml($optimizedLabel) . "</div><div class='fw-bold' id='portfolio_res_optimized'>—</div></div>
                    <div class='col-md-3'><div class='small text-muted'>" . $escaper->escapeHtml($totalCostLabel) . "</div><div class='fw-bold' id='portfolio_res_cost'>—</div></div>
                    <div class='col-md-3'><div class='small text-muted'>" . $escaper->escapeHtml($gainLabel) . "</div><div class='fw-bold' id='portfolio_res_gain'>—</div></div>
                </div>
                <p class='small text-muted'>" . $escaper->escapeHtml($hookNote) . "</p>
                <div id='portfolio_opt_selected'></div>
                <div class='mt-2'>
                    <button type='button' class='btn btn-sm btn-outline-success d-none' id='btn_portfolio_create_proposal_p6'>"
        . $escaper->escapeHtml($lang['CEPromotionCreateProposalP6'] ?? 'Create Proposal → P6') . "</button>
                </div>
                <div class='mt-3'>
                    <button class='btn btn-outline-secondary btn-sm' type='button' data-bs-toggle='collapse' data-bs-target='#portfolio_opt_explain_panel'>" . $escaper->escapeHtml($debugLabel) . "</button>
                    <div class='collapse mt-2' id='portfolio_opt_explain_panel'>
                        <pre class='small bg-light border p-2' id='portfolio_opt_explain_pre' style='max-height:320px;overflow:auto;'></pre>
                    </div>
                </div>
            </div>
            <div id='portfolio_opt_placeholder' class='text-muted'>" . $escaper->escapeHtml($emptyLabel) . "</div>
        </div>
    </div>
    ";
}
