<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

require_once __DIR__ . '/ce_optimizer_explain.php';

/**
 * Phase 3.2 — McKinsey-style Control Optimization UI (mitigation tab).
 */

function ce_optimizer_ui_enabled(): bool
{
    return ce_optimizer_explain_enabled();
}

function ce_optimizer_table_columns_active(): bool
{
    return !empty($GLOBALS['ce_optimizer_table_cols']);
}

function ce_optimizer_set_table_columns(bool $active): void
{
    $GLOBALS['ce_optimizer_table_cols'] = $active;
}

/**
 * Extra columns: snapped ΔR, continuous ΔR, share, ROI, cost, status, sandbox.
 */
function ce_optimizer_table_extra_cols(): int
{
    return ce_optimizer_ui_enabled() ? 7 : 0;
}

function ce_mitigation_table_colspan_total(): int
{
    if (!function_exists('ce_mitigation_table_colspan')) {
        require_once dirname(__DIR__, 2) . '/includes/ce_risk_mode.php';
    }

    return ce_mitigation_table_colspan() + ce_optimizer_table_extra_cols();
}

/**
 * @return array<string, mixed>
 */
function ce_optimizer_panel_seed(int $risk_display_id): array
{
    $empty = [
        'inherent_score' => 0.0,
        'current_score' => 0.0,
        'delta_r_portfolio' => 0.0,
        'inherent_L' => 0,
        'inherent_I' => 0,
        'current_L' => 0,
        'current_I' => 0,
        'continuous_L' => 0.0,
        'continuous_I' => 0.0,
        'inherent_level' => '',
        'current_level' => '',
        'control_count' => 0,
    ];

    if (!function_exists('get_risk_scores')) {
        require_once dirname(__DIR__, 2) . '/includes/ce_risk_scoring.php';
    }
    $scores = get_risk_scores($risk_display_id);
    if ($scores === false) {
        return $empty;
    }

    if (!function_exists('ce_delta_r')) {
        require_once dirname(__DIR__, 2) . '/includes/ce_delta_roi.php';
    }
    if (!function_exists('riskLevel')) {
        require_once dirname(__DIR__, 2) . '/includes/risk_calculation.php';
    }

    $inh = (array) ($scores['inherent'] ?? []);
    $cur = (array) ($scores['current'] ?? []);
    $inherent = (float) ($inh['score_display'] ?? $inh['score'] ?? 0);
    $current = (float) ($cur['score_display'] ?? $cur['score'] ?? 0);

    return [
        'inherent_score' => $inherent,
        'current_score' => $current,
        'delta_r_portfolio' => ce_delta_r($inherent, $current),
        'inherent_L' => (int) ($inh['L'] ?? 0),
        'inherent_I' => (int) ($inh['I'] ?? 0),
        'current_L' => (int) ($cur['L'] ?? 0),
        'current_I' => (int) ($cur['I'] ?? 0),
        'continuous_L' => (float) ($cur['continuous_L'] ?? $cur['L'] ?? 0),
        'continuous_I' => (float) ($cur['continuous_I'] ?? $cur['I'] ?? 0),
        'inherent_level' => (string) ($inh['risk_level_label'] ?? riskLevel($inherent)),
        'current_level' => (string) ($cur['risk_level_label'] ?? riskLevel($current)),
        'control_count' => (int) ($scores['controls']['current_count'] ?? 0),
    ];
}

function ce_optimizer_render_table_headers(): void
{
    if (!ce_optimizer_ui_enabled() || !ce_optimizer_table_columns_active()) {
        return;
    }
    global $lang, $escaper;

    echo "<th class='text-center ce-opt-col ce-opt-col-delta' data-sort='opt_delta' title='"
        . $escaper->escapeHtml('Leave-one-out: R(S\\{i}) − R(S) on snapped 1–25 grid') . "'>"
        . $escaper->escapeHtml($lang['CEOptDeltaR'] ?? 'Marginal ΔR (snapped)') . "</th>";
    echo "<th class='text-center ce-opt-col ce-opt-col-delta-cont' data-sort='opt_delta_cont' title='"
        . $escaper->escapeHtml('Pre-snap risk reduction') . "'>"
        . $escaper->escapeHtml($lang['CEOptDeltaRContinuous'] ?? 'ΔR (continuous)') . "</th>";
    echo "<th class='text-center ce-opt-col ce-opt-col-share' data-sort='opt_share' title='"
        . $escaper->escapeHtml('Attributed share of portfolio ΔR (sums to portfolio ΔR)') . "'>"
        . $escaper->escapeHtml($lang['CEOptDeltaRShare'] ?? 'Share ΔR') . "</th>";
    echo "<th class='text-center ce-opt-col ce-opt-col-roi' data-sort='opt_roi' title='"
        . $escaper->escapeHtml('ROI = ΔR / cost (snapped; continuous shown when snap-masked)') . "'>"
        . $escaper->escapeHtml($lang['CEOptROI'] ?? 'ROI') . "</th>";
    echo "<th class='text-center ce-opt-col ce-opt-col-cost' data-sort='opt_cost'>"
        . $escaper->escapeHtml($lang['CEOptCost'] ?? 'Cost') . "</th>";
    echo "<th class='text-center ce-opt-col ce-opt-col-status'>"
        . $escaper->escapeHtml($lang['CEOptStatus'] ?? 'Status') . "</th>";
    echo "<th class='text-center ce-opt-col ce-opt-col-action'>"
        . $escaper->escapeHtml($lang['CEOptAction'] ?? 'Sandbox') . "</th>";
}

function ce_optimizer_render_table_cells(int $control_id): void
{
    if (!ce_optimizer_ui_enabled() || !ce_optimizer_table_columns_active()) {
        return;
    }

    $cid = (int) $control_id;
    echo "<td class='text-center ce-opt-cell ce-opt-cell-delta' data-control-id='{$cid}'><span class='text-muted'>…</span></td>";
    echo "<td class='text-center ce-opt-cell ce-opt-cell-delta-cont' data-control-id='{$cid}'><span class='text-muted'>…</span></td>";
    echo "<td class='text-center ce-opt-cell ce-opt-cell-share' data-control-id='{$cid}'><span class='text-muted'>…</span></td>";
    echo "<td class='text-center ce-opt-cell ce-opt-cell-roi' data-control-id='{$cid}'><span class='text-muted'>…</span></td>";
    echo "<td class='text-center ce-opt-cell ce-opt-cell-cost' data-control-id='{$cid}'><span class='text-muted'>…</span></td>";
    echo "<td class='text-center ce-opt-cell ce-opt-cell-status' data-control-id='{$cid}'><span class='text-muted'>…</span></td>";
    echo "<td class='text-center ce-opt-cell ce-opt-cell-action' data-control-id='{$cid}'>"
        . "<div class='form-check form-switch d-inline-block mb-0'>"
        . "<input type='checkbox' class='form-check-input ce-opt-sandbox-toggle' "
        . "data-control-id='{$cid}' checked aria-label='Include in sandbox' />"
        . "</div></td>";
}

/**
 * Explainable optimization panel + decision-oriented summary.
 */
function display_ce_optimizer_panel(int $risk_display_id, $mitigation_controls, int $mitigation_id): void
{
    if (!ce_optimizer_ui_enabled()) {
        return;
    }

    global $lang, $escaper;

    if (!function_exists('ce_render_intel_collapsible_panel')) {
        require_once dirname(__DIR__, 2) . '/includes/ce_mitigation_controls_ui.php';
    }

    $api_base = defined('BASE_URL') ? BASE_URL . '/api' : '/api';
    $seed = ce_optimizer_panel_seed($risk_display_id);
    $baseline = (float) $seed['current_score'];
    $inherent = (float) $seed['inherent_score'];
    $delta_r_portfolio = (float) $seed['delta_r_portfolio'];

    $title = $lang['CEOptimizerPanelTitle'] ?? 'Control Optimization';
    $body_attrs = "id='ce-optimizer-panel-v32'"
        . " data-risk-id='" . (int) $risk_display_id . "'"
        . " data-baseline-score='" . $escaper->escapeHtml((string) $baseline) . "'"
        . " data-inherent-score='" . $escaper->escapeHtml((string) $inherent) . "'"
        . " data-delta-r-portfolio='" . $escaper->escapeHtml((string) $delta_r_portfolio) . "'"
        . " data-view-mode='snapped'"
        . " data-api-base='" . $escaper->escapeHtml($api_base) . "'";

    ce_render_intel_collapsible_panel(
        'optimizer-v32',
        $risk_display_id,
        $title,
        static function () use ($escaper, $lang, $seed, $baseline, $inherent, $delta_r_portfolio): void {
            $budgetLabel = $lang['CEOptBudget'] ?? 'Budget';
            $maxLabel = $lang['CEOptMaxControls'] ?? 'Max controls';
            $runLabel = $lang['CEOptimizerRun'] ?? 'Optimize Portfolio';
            $sandboxLabel = $lang['CEOptimizerSandbox'] ?? 'What-if Sandbox';
            $explainLabel = $lang['CEOptimizerExplanation'] ?? 'Why these controls?';

            $inhL = (int) $seed['inherent_L'];
            $inhI = (int) $seed['inherent_I'];
            $curL = (int) $seed['current_L'];
            $curI = (int) $seed['current_I'];
            $contL = round((float) $seed['continuous_L'], 2);
            $contI = round((float) $seed['continuous_I'], 2);
            $inhLevel = (string) $seed['inherent_level'];
            $curLevel = (string) $seed['current_level'];
            $ctrlCount = (int) $seed['control_count'];

            $portfolioTip = 'ΔR_portfolio is based on snapped 1–25 grid';
            $snapExplain = 'Some controls show 0 marginal ΔR because risk is rounded to a 1–25 grid. '
                . 'Actual reduction exists (see ΔR continuous).';

            echo '<div class="ce-opt-decision">';

            // ── 1. Executive summary ──
            echo '
            <div class="ce-opt-exec sticky-top" id="ce_opt_exec_summary">
                <div class="ce-opt-exec__grid">
                    <div class="ce-opt-exec__metric" title="' . $escaper->escapeHtml($portfolioTip) . '">
                        <div class="ce-opt-exec__label">Portfolio ΔR</div>
                        <div class="ce-opt-exec__value ce-opt-exec__value--green" id="ce_opt_exec_delta">'
                . $escaper->escapeHtml((string) round($delta_r_portfolio, 1)) . '</div>
                        <div class="ce-opt-exec__sub" id="ce_opt_exec_delta_sub">'
                . $escaper->escapeHtml((string) round($inherent, 1) . ' → ' . round($baseline, 1)) . '</div>
                    </div>
                    <div class="ce-opt-exec__metric">
                        <div class="ce-opt-exec__label">Risk Level</div>
                        <div class="ce-opt-exec__value" id="ce_opt_exec_level">'
                . $escaper->escapeHtml($inhLevel) . ' <span class="ce-opt-arrow">→</span> '
                . $escaper->escapeHtml($curLevel) . '</div>
                    </div>
                    <div class="ce-opt-exec__metric">
                        <div class="ce-opt-exec__label">Controls Active</div>
                        <div class="ce-opt-exec__value ce-opt-exec__value--blue" id="ce_opt_exec_controls">'
                . $escaper->escapeHtml((string) $ctrlCount) . '</div>
                    </div>
                    <div class="ce-opt-exec__metric">
                        <div class="ce-opt-exec__label">Total Cost</div>
                        <div class="ce-opt-exec__value" id="ce_opt_exec_cost">—</div>
                    </div>
                    <div class="ce-opt-exec__metric" title="Portfolio ΔR / Total Cost">
                        <div class="ce-opt-exec__label">Efficiency</div>
                        <div class="ce-opt-exec__value" id="ce_opt_exec_eff">—</div>
                    </div>
                </div>
            </div>';

            // ── 6. Portfolio banner + 7. snap explain + 8. mode toggle ──
            echo '
            <div class="ce-opt-toolbar">
                <div class="ce-opt-banner" id="ce_opt_portfolio_delta_banner">
                    <strong>Portfolio ΔR = <span id="ce_opt_portfolio_delta_r">'
                . $escaper->escapeHtml((string) round($delta_r_portfolio, 1)) . '</span></strong>
                    <span class="text-muted">('
                . $escaper->escapeHtml((string) round($inherent, 1)) . ' → '
                . $escaper->escapeHtml((string) round($baseline, 1)) . ')</span>
                </div>
                <div class="ce-opt-mode btn-group btn-group-sm" role="group" aria-label="View mode">
                    <button type="button" class="btn btn-outline-secondary ce-opt-mode-btn active" data-mode="snapped">Snapped (official)</button>
                    <button type="button" class="btn btn-outline-secondary ce-opt-mode-btn" data-mode="continuous">Continuous (analysis)</button>
                </div>
            </div>
            <p class="ce-opt-snap-note" id="ce_opt_snap_explain">'
                . $escaper->escapeHtml($snapExplain) . '</p>';

            // ── 2. Risk transition ──
            echo '
            <div class="ce-opt-transition" id="ce_opt_risk_transition">
                <div class="ce-opt-transition__card ce-opt-transition__card--risk">
                    <div class="ce-opt-transition__title">Inherent</div>
                    <div class="ce-opt-transition__li">L=' . $inhL . ', I=' . $inhI . '</div>
                    <div class="ce-opt-transition__score" id="ce_opt_tr_inh_score">'
                . $escaper->escapeHtml((string) round($inherent, 1)) . '</div>
                </div>
                <div class="ce-opt-transition__arrow" aria-hidden="true">→</div>
                <div class="ce-opt-transition__card ce-opt-transition__card--control">
                    <div class="ce-opt-transition__title">Current</div>
                    <div class="ce-opt-transition__li">
                        Continuous: <span id="ce_opt_tr_cont">' . $escaper->escapeHtml((string) $contL) . ' × ' . $escaper->escapeHtml((string) $contI) . '</span>
                    </div>
                    <div class="ce-opt-transition__li">
                        Snapped: L=<span id="ce_opt_tr_snap_l">' . $curL . '</span>, I=<span id="ce_opt_tr_snap_i">' . $curI . '</span>
                    </div>
                    <div class="ce-opt-transition__score ce-opt-transition__score--green" id="ce_opt_tr_cur_score">'
                . $escaper->escapeHtml((string) round($baseline, 1)) . '</div>
                </div>
            </div>';

            echo '
            <div class="row g-3 mt-1">
                <div class="col-lg-5">
                    <div class="ce-opt-panel-block">
                        <h6 class="ce-opt-panel-block__title">' . $escaper->escapeHtml($runLabel) . '</h6>
                        <label class="form-label small" for="ce_opt_v32_budget">' . $escaper->escapeHtml($budgetLabel) . '</label>
                        <input type="range" class="form-range" id="ce_opt_v32_budget" min="5000" max="200000" step="5000" value="50000" />
                        <div class="d-flex justify-content-between small text-muted mb-2">
                            <span>$5k</span>
                            <span id="ce_opt_v32_budget_display" class="fw-semibold text-dark">$50,000</span>
                            <span>$200k</span>
                        </div>
                        <label class="form-label small" for="ce_opt_v32_max">' . $escaper->escapeHtml($maxLabel) . '</label>
                        <input type="number" class="form-control form-control-sm mb-2" id="ce_opt_v32_max" min="1" max="20" value="5" />
                        <div class="form-check small mb-1">
                            <input class="form-check-input" type="checkbox" id="ce_opt_v32_deps" checked />
                            <label class="form-check-label" for="ce_opt_v32_deps">' . $escaper->escapeHtml($lang['CEOptEnforceDeps'] ?? 'Enforce dependencies') . '</label>
                        </div>
                        <div class="form-check small mb-1">
                            <input class="form-check-input" type="checkbox" id="ce_opt_v32_excl" checked />
                            <label class="form-check-label" for="ce_opt_v32_excl">' . $escaper->escapeHtml($lang['CEOptEnforceExcl'] ?? 'Enforce exclusions') . '</label>
                        </div>
                        <div class="form-check small mb-3">
                            <input class="form-check-input" type="checkbox" id="ce_opt_v32_groups" />
                            <label class="form-check-label" for="ce_opt_v32_groups">' . $escaper->escapeHtml($lang['CEOptGroupCaps'] ?? 'Apply group caps') . '</label>
                        </div>
                        <button type="button" class="btn btn-primary btn-sm w-100 mb-2" id="ce_opt_v32_run">' . $escaper->escapeHtml($runLabel) . '</button>
                        <button type="button" class="btn btn-outline-secondary btn-sm w-100" id="ce_opt_v32_frontier">' . $escaper->escapeHtml($lang['CEOptimizerFrontier'] ?? 'Explore Trade-offs') . '</button>
                    </div>
                </div>
                <div class="col-lg-7">
                    <div id="ce_opt_v32_last_decision" class="alert alert-light border small py-2 mb-3 d-none">
                        <strong>' . $escaper->escapeHtml($lang['CEOptimizerLastDecision'] ?? 'Last decision') . ':</strong>
                        <span id="ce_opt_v32_last_decision_text" class="text-muted">—</span>
                    </div>
                    <div id="ce_opt_v32_frontier_panel" class="mb-3 d-none">
                        <h6 class="mb-2">' . $escaper->escapeHtml($lang['CEOptimizerFrontierTitle'] ?? 'Pareto Trade-offs') . '</h6>
                        <p class="text-muted small mb-2" id="ce_opt_v32_frontier_headline"></p>
                        <div id="ce_opt_v32_frontier_list" class="list-group list-group-flush border rounded mb-2"></div>
                    </div>
                    <div id="ce_opt_v32_sandbox" class="ce-opt-panel-block mb-3">
                        <h6 class="ce-opt-panel-block__title">' . $escaper->escapeHtml($sandboxLabel) . '</h6>
                        <div class="d-flex flex-wrap gap-3 align-items-center small">
                            <span><strong>Baseline:</strong> <span id="ce_opt_sandbox_baseline">' . $escaper->escapeHtml((string) round($baseline, 1)) . '</span></span>
                            <span><strong>New:</strong> <span id="ce_opt_sandbox_new">—</span></span>
                            <span><strong>ΔR portfolio:</strong> <span id="ce_opt_sandbox_delta" class="fw-semibold">—</span></span>
                        </div>
                        <p class="text-muted small mt-2 mb-0">' . $escaper->escapeHtml($lang['CEOptimizerSandboxHint'] ?? 'Toggle controls in the table to simulate portfolio changes.') . '</p>
                    </div>
                    <div id="ce_opt_v32_results" class="d-none">
                        <div class="alert alert-success py-2 small mb-2" id="ce_opt_v32_headline"></div>
                        <div class="row text-center small mb-2">
                            <div class="col"><strong>Baseline</strong><br><span id="ce_opt_v32_res_baseline"></span></div>
                            <div class="col"><strong>Optimized</strong><br><span id="ce_opt_v32_res_optimized"></span></div>
                            <div class="col"><strong>ΔR</strong><br><span id="ce_opt_v32_res_reduction"></span></div>
                            <div class="col"><strong>Cost</strong><br><span id="ce_opt_v32_res_cost"></span></div>
                        </div>
                        <h6 class="mt-3">' . $escaper->escapeHtml($explainLabel) . '</h6>
                        <div id="ce_opt_v32_explain_list" class="small"></div>
                    </div>
                    <div id="ce_opt_v32_loading" class="text-center py-3 d-none">
                        <div class="spinner-border spinner-border-sm text-primary"></div>
                    </div>
                    <div id="ce_opt_v32_error" class="alert alert-danger py-2 d-none small"></div>
                    <details class="mt-3 small" id="ce_opt_v32_global_section">
                        <summary class="fw-semibold">' . $escaper->escapeHtml($lang['CEOptimizerGlobalTitle'] ?? 'Cross-Risk Portfolio') . '</summary>
                        <p class="text-muted mt-2 mb-2">' . $escaper->escapeHtml($lang['CEOptimizerGlobalHint'] ?? 'Allocate budget across multiple risks (ΔR-based).') . '</p>
                        <label class="form-label" for="ce_opt_v32_global_risks">' . $escaper->escapeHtml($lang['CEOptimizerGlobalRisks'] ?? 'Risk IDs (comma-separated)') . '</label>
                        <input type="text" class="form-control form-control-sm mb-2" id="ce_opt_v32_global_risks" placeholder="101, 102, 103" />
                        <label class="form-label" for="ce_opt_v32_global_budget">' . $escaper->escapeHtml($lang['CEOptimizerGlobalBudget'] ?? 'Global budget') . '</label>
                        <input type="number" class="form-control form-control-sm mb-2" id="ce_opt_v32_global_budget" min="1000" step="1000" value="100000" />
                        <button type="button" class="btn btn-outline-primary btn-sm" id="ce_opt_v32_global_run">' . $escaper->escapeHtml($lang['CEOptimizerGlobalRun'] ?? 'Optimize Global Portfolio') . '</button>
                        <div id="ce_opt_v32_global_results" class="mt-2 d-none"></div>
                    </details>
                </div>
            </div>
            </div>';
        },
        '',
        $body_attrs
    );
}

function ce_optimizer_emit_script_once(): void
{
    static $done = false;
    if ($done || !ce_optimizer_ui_enabled()) {
        return;
    }
    $done = true;
    echo '<style>
#ce-optimizer-panel-v32,
.ce-opt-decision {
  --ce-opt-red: #B42318;
  --ce-opt-green: #027A48;
  --ce-opt-blue: #175CD3;
  --ce-opt-grid: #E5E7EB;
  --ce-opt-ink: #111827;
  --ce-opt-muted: #6B7280;
  --ce-opt-bg: #FFFFFF;
  font-family: Inter, Helvetica, Arial, sans-serif;
  color: var(--ce-opt-ink);
}
.ce-opt-exec {
  background: var(--ce-opt-bg);
  border: 1px solid var(--ce-opt-grid);
  border-radius: 4px;
  padding: 12px 14px;
  margin-bottom: 12px;
  z-index: 20;
}
.ce-opt-exec__grid {
  display: grid;
  grid-template-columns: repeat(5, minmax(0, 1fr));
  gap: 10px;
}
@media (max-width: 992px) {
  .ce-opt-exec__grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }
}
.ce-opt-exec__label {
  font-size: 0.7rem;
  letter-spacing: 0.04em;
  text-transform: uppercase;
  color: var(--ce-opt-muted);
  margin-bottom: 2px;
}
.ce-opt-exec__value {
  font-size: 1.25rem;
  font-weight: 600;
  line-height: 1.2;
}
.ce-opt-exec__value--green { color: var(--ce-opt-green); }
.ce-opt-exec__value--blue { color: var(--ce-opt-blue); }
.ce-opt-exec__sub { font-size: 0.75rem; color: var(--ce-opt-muted); }
.ce-opt-arrow { color: var(--ce-opt-muted); font-weight: 400; }
.ce-opt-toolbar {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  margin-bottom: 8px;
}
.ce-opt-banner {
  border: 1px solid var(--ce-opt-grid);
  border-left: 3px solid var(--ce-opt-green);
  background: #F9FAFB;
  padding: 8px 12px;
  font-size: 0.875rem;
  flex: 1 1 auto;
}
.ce-opt-snap-note {
  font-size: 0.8rem;
  color: var(--ce-opt-muted);
  margin: 0 0 12px;
  border: 1px dashed var(--ce-opt-grid);
  padding: 8px 10px;
  background: #FCFCFD;
}
.ce-opt-transition {
  display: flex;
  align-items: stretch;
  gap: 10px;
  margin-bottom: 14px;
}
.ce-opt-transition__card {
  flex: 1;
  border: 1px solid var(--ce-opt-grid);
  border-radius: 4px;
  padding: 12px;
  background: #fff;
}
.ce-opt-transition__card--risk { border-top: 3px solid var(--ce-opt-red); }
.ce-opt-transition__card--control { border-top: 3px solid var(--ce-opt-blue); }
.ce-opt-transition__title {
  font-size: 0.7rem;
  text-transform: uppercase;
  letter-spacing: 0.04em;
  color: var(--ce-opt-muted);
}
.ce-opt-transition__li { font-size: 0.85rem; margin-top: 4px; }
.ce-opt-transition__score {
  font-size: 1.5rem;
  font-weight: 650;
  margin-top: 6px;
  color: var(--ce-opt-red);
}
.ce-opt-transition__score--green { color: var(--ce-opt-green); }
.ce-opt-transition__arrow {
  align-self: center;
  font-size: 1.4rem;
  color: var(--ce-opt-muted);
  padding: 0 4px;
}
.ce-opt-panel-block {
  border: 1px solid var(--ce-opt-grid);
  border-radius: 4px;
  padding: 14px;
  background: #fff;
}
.ce-opt-panel-block__title {
  font-size: 0.9rem;
  font-weight: 600;
  margin-bottom: 10px;
}
.ce-opt-col { font-size: 0.78rem; white-space: nowrap; vertical-align: middle; }
.ce-opt-cell .badge { font-size: 0.65rem; font-weight: 500; border-radius: 2px; }
.ce-opt-badge-snap {
  background: #FEF3F2; color: var(--ce-opt-red); border: 1px solid #FECDCA;
}
.ce-opt-badge-active {
  background: #ECFDF3; color: var(--ce-opt-green); border: 1px solid #A6F4C5;
}
.ce-opt-badge-est {
  background: #EFF8FF; color: var(--ce-opt-blue); border: 1px solid #B2DDFF;
}
.ce-opt-roi-primary { font-weight: 600; }
.ce-opt-roi-secondary { font-size: 0.72rem; color: var(--ce-opt-muted); }
.ce-opt-delta-green { color: var(--ce-opt-green); font-weight: 600; }
.ce-opt-sandbox-removed { opacity: 0.55; background-color: #FEF3F2 !important; }
.ce-opt-sandbox-removed td { text-decoration: line-through; }
.ce-opt-sandbox-active { background-color: #F6FEF9; }
.ce-opt-frontier-item { cursor: pointer; }
.ce-opt-frontier-item:hover { background-color: #F9FAFB; }
.ce-opt-frontier-item.active { background-color: #EFF8FF; border-left: 3px solid var(--ce-opt-blue); }
.ce-opt-mode .btn.active {
  background: #111827; border-color: #111827; color: #fff;
}
#ce-optimizer-panel-v32 .form-range { max-width: 100%; }
.mitigation-ce-data-row.ce-opt-rank-1 td:first-child { box-shadow: inset 3px 0 0 var(--ce-opt-blue); }
</style>';
    $ver = defined('APP_VERSION') ? APP_VERSION : '1';
    $base = defined('BASE_URL') ? BASE_URL : '';
    $src = $base . '/js/simplerisk/pages/ce_optimizer.js?v=' . rawurlencode($ver);
    echo "<script src='" . htmlspecialchars($src, ENT_QUOTES, 'UTF-8') . "'></script>\n";
}
