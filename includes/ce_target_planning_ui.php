<?php

declare(strict_types=1);

require_once __DIR__ . '/ce_risk_target_planning.php';

/**
 * P6.1b — Target tab guided planning panel (preview, compare, validate, explain).
 *
 * @param array<string, mixed> $scores
 */
function ce_render_target_planning_panel(array $scores, string $mode = 'view'): void
{
    global $lang, $escaper;

    $risk_id = (int) ($scores['risk_id'] ?? 0);
    if ($risk_id <= 0) {
        return;
    }

    $preview = ce_target_planning_preview($risk_id);
    if ($preview === false) {
        return;
    }

    ce_render_target_planning_styles_once();
    ce_render_target_planning_script_once();

    $classic_l = (int) ($scores['inherent']['L'] ?? 0);
    $classic_i = (int) ($scores['inherent']['I'] ?? 0);
    $cur_leg = (array) ($scores['current'] ?? []);
    $cur_l = (int) ($cur_leg['L'] ?? 0);
    $cur_i = (int) ($cur_leg['I'] ?? 0);
    $audit = (array) ($scores['audit'] ?? []);
    $ce_cur_l = (float) ($audit['CE_current_L'] ?? 0);
    $ce_cur_i = (float) ($audit['CE_current_I'] ?? 0);
    $ce_cur_l_pct = (int) round($ce_cur_l * 100);
    $ce_cur_i_pct = (int) round($ce_cur_i * 100);
    $p = (array) ($preview['preview'] ?? []);
    $cmp = (array) ($preview['comparison'] ?? []);
    $conf = (array) ($preview['confidence'] ?? []);
    $explain = (array) ($preview['explain'] ?? []);
    $appetite = (float) ($p['appetite_threshold'] ?? 8);
    $status_cls = ce_target_planning_status_class((string) ($p['appetite_status'] ?? 'near'));
    $cmp_cls = ce_target_planning_comparison_class((string) ($cmp['status'] ?? ''));
    $can_edit = $mode === 'edit';
    $p_l = (int) ($p['L'] ?? 0);
    $p_i = (int) ($p['I'] ?? 0);
    $p_score = (int) ($p['score'] ?? 0);
    $p_level = (string) ($p['risk_level'] ?? '');
    $cur_score = (int) ($cmp['current_score'] ?? 0);
    $tgt_score = (int) ($cmp['target_score'] ?? $p_score);
    if (!function_exists('ce_render_lia_pair_indicators')) {
        require_once __DIR__ . '/ce_mitigation_controls_ui.php';
    }

    echo "
        <div class='ce-target-planning-panel card border mb-3'
            data-risk-id='" . (int) $risk_id . "'
            data-classic-l='" . (int) $classic_l . "'
            data-classic-i='" . (int) $classic_i . "'
            data-current-l='" . (int) $cur_l . "'
            data-current-i='" . (int) $cur_i . "'
            data-current-ce-l='" . $escaper->escapeHtml((string) $ce_cur_l) . "'
            data-current-ce-i='" . $escaper->escapeHtml((string) $ce_cur_i) . "'
            data-current-score='" . (int) ($cmp['current_score'] ?? 0) . "'
            data-appetite='" . $escaper->escapeHtml((string) $appetite) . "'
            data-mode='" . $escaper->escapeHtml($mode) . "'>
            <div class='card-header py-2 d-flex flex-wrap justify-content-between align-items-center gap-2'>
                <strong class='small mb-0'>" . $escaper->escapeHtml($lang['TargetPreview'] ?? 'Target Preview') . "</strong>
                <span class='badge bg-secondary ce-tp-preview-badge'>" . $escaper->escapeHtml($lang['PreviewOnly'] ?? 'Preview only') . "</span>
            </div>
            <div class='card-body small'>
                <div class='ce-tp-grid mb-3'>
                    <div class='ce-tp-col ce-tp-col--compare'>
                        <div class='ce-tp-col-inner h-100'>
                            <div class='ce-tp-col-title'>" . $escaper->escapeHtml($lang['CurrentVsTarget'] ?? 'Current vs Target') . "</div>
                            <div class='ce-tp-compare-row'>
                                <div class='ce-tp-compare-side ce-tp-compare-side--current'>
                                    <div class='ce-tp-compare-label'>" . $escaper->escapeHtml($lang['CurrentRisk'] ?? 'Current Risk') . "</div>
                                    <div class='ce-tp-compare-score'>
                                        <span class='ce-tp-cur-score'>" . ce_render_score_indicator($cur_score, $cur_l, $cur_i) . "</span>
                                        <span class='text-muted ce-tp-cur-li'>" . ce_render_lia_pair_indicators($cur_l, $cur_i, '×') . "</span>
                                    </div>
                                    <div class='ce-tp-compare-ce text-muted'>
                                        CE <span class='ce-tp-cur-ce-l-pct'>" . $ce_cur_l_pct . "</span>/<span class='ce-tp-cur-ce-i-pct'>" . $ce_cur_i_pct . "</span>%
                                    </div>
                                </div>
                                <div class='ce-tp-compare-arrow-h text-muted' aria-hidden='true'>→</div>
                                <div class='ce-tp-compare-side ce-tp-compare-side--target'>
                                    <div class='ce-tp-compare-label'>" . $escaper->escapeHtml($lang['TargetRisk'] ?? 'Target Risk') . "</div>
                                    <div class='ce-tp-compare-score'>
                                        <span class='ce-tp-tgt-score'>" . ce_render_score_indicator($tgt_score, $p_l, $p_i) . "</span>
                                        <span class='text-muted ce-tp-tgt-li'>" . ce_render_lia_pair_indicators($p_l, $p_i, '×') . "</span>
                                    </div>
                                    <div class='ce-tp-compare-ce text-muted'>
                                        CE <span class='ce-tp-ce-l-pct-inline'>" . (int) ($p['ce_L_pct'] ?? 0) . "</span>/<span class='ce-tp-ce-i-pct-inline'>" . (int) ($p['ce_I_pct'] ?? 0) . "</span>%
                                    </div>
                                </div>
                            </div>
                            <div class='ce-tp-compare-footer'>
                                <span class='text-muted'>" . $escaper->escapeHtml($lang['Reduction'] ?? 'Reduction') . "</span>
                                <strong class='ce-tp-reduction'>" . (int) ($cmp['reduction'] ?? 0) . "</strong>
                                <span class='ce-tp-status " . $escaper->escapeHtml($cmp_cls) . "'>"
                                    . $escaper->escapeHtml((string) ($cmp['status_label'] ?? '')) . "</span>
                            </div>
                        </div>
                    </div>
                    <div class='ce-tp-col ce-tp-col--metrics'>
                        <div class='ce-tp-col-inner h-100'>
                            <div class='ce-tp-col-title'>" . $escaper->escapeHtml($lang['TargetPreviewMetrics'] ?? 'Live Target metrics') . "</div>
                            <dl class='ce-tp-metric-list mb-0'>
                                <div class='ce-tp-metric-row'>
                                    <dt>CE " . $escaper->escapeHtml($lang['Likelihood'] ?? 'L') . "</dt>
                                    <dd><strong class='ce-tp-ce-l-pct'>" . (int) ($p['ce_L_pct'] ?? 0) . "%</strong></dd>
                                </div>
                                <div class='ce-tp-metric-row'>
                                    <dt>CE " . $escaper->escapeHtml($lang['Impact'] ?? 'I') . "</dt>
                                    <dd><strong class='ce-tp-ce-i-pct'>" . (int) ($p['ce_I_pct'] ?? 0) . "%</strong></dd>
                                </div>
                                <div class='ce-tp-metric-row'>
                                    <dt>" . $escaper->escapeHtml($lang['Likelihood'] ?? 'Likelihood') . "</dt>
                                    <dd class='ce-tp-l'>" . ce_render_lia_level_indicator($p_l, 'likelihood') . "</dd>
                                </div>
                                <div class='ce-tp-metric-row'>
                                    <dt>" . $escaper->escapeHtml($lang['Impact'] ?? 'Impact') . "</dt>
                                    <dd class='ce-tp-i'>" . ce_render_lia_level_indicator($p_i, 'impact') . "</dd>
                                </div>
                                <div class='ce-tp-metric-row'>
                                    <dt>" . $escaper->escapeHtml($lang['RiskScore'] ?? 'Risk Score') . "</dt>
                                    <dd class='d-flex align-items-center flex-wrap gap-1'>
                                        <span class='ce-tp-score'>" . ce_render_score_indicator($p_score, $p_l, $p_i) . "</span>
                                        <span class='text-muted'>(<span class='ce-tp-li'>" . ce_render_lia_pair_indicators($p_l, $p_i, '×') . "</span>)</span>
                                    </dd>
                                </div>
                                <div class='ce-tp-metric-row'>
                                    <dt>" . $escaper->escapeHtml($lang['RiskLevel'] ?? 'Risk Level') . "</dt>
                                    <dd class='ce-tp-level'>" . ($p_level !== ''
                                        ? ce_render_risk_level_indicator($p_level, $p_l, $p_i, (float) $p_score)
                                        : '—') . "</dd>
                                </div>
                            </dl>
                        </div>
                    </div>
                    <div class='ce-tp-col ce-tp-col--insight'>
                        <div class='ce-tp-col-inner h-100'>
                            <div class='ce-tp-col-title'>" . $escaper->escapeHtml($lang['TargetPlanningInsight'] ?? 'Plan insight') . "</div>
                            <p class='ce-tp-explain ce-tp-explain-text mb-2'>"
                                . $escaper->escapeHtml((string) ($explain['narrative'] ?? '')) . "</p>
                            <p class='ce-tp-confidence-line mb-0'>
                                <span class='text-muted'>" . $escaper->escapeHtml($lang['ConfidenceScore'] ?? 'Confidence Score') . ":</span>
                                <strong class='ce-tp-confidence'>" . (int) ($conf['score'] ?? 0) . "%</strong>
                                <span class='text-muted ce-tp-confidence-label'>("
                                    . $escaper->escapeHtml((string) ($conf['label'] ?? '')) . ")</span>
                            </p>
                        </div>
                    </div>
                </div>
    ";

    if ($can_edit) {
        echo "
                <div class='d-flex flex-wrap gap-1 mb-2 ce-tp-whatif-btns'>
                    <button type='button' class='btn btn-outline-secondary btn-sm ce-tp-whatif' data-axis='l' data-delta='0.1'>"
                        . $escaper->escapeHtml($lang['WhatIfLikelihoodPlus10'] ?? '+10% Likelihood') . "</button>
                    <button type='button' class='btn btn-outline-secondary btn-sm ce-tp-whatif' data-axis='i' data-delta='0.1'>"
                        . $escaper->escapeHtml($lang['WhatIfImpactPlus10'] ?? '+10% Impact') . "</button>
                    <button type='button' class='btn btn-outline-primary btn-sm ce-tp-apply-simulation'>"
                        . $escaper->escapeHtml($lang['ApplySimulationResult'] ?? 'Apply Simulation Result') . "</button>
                </div>
                <div class='alert alert-danger py-2 px-3 d-none ce-tp-validation-block mb-2' role='alert'></div>
                <div class='alert alert-warning py-2 px-3 d-none ce-tp-validation-warn mb-0' role='alert'></div>
        ";
    }

    echo "
            </div>
        </div>
    ";
}

function ce_target_planning_status_class(string $status): string
{
    return match ($status) {
        'within' => 'text-success',
        'near' => 'text-warning',
        default => 'text-danger',
    };
}

function ce_target_planning_comparison_class(string $status): string
{
    return match ($status) {
        'improvement_valid' => 'text-success fw-semibold',
        'no_improvement' => 'text-warning',
        'invalid_degradation_blocked' => 'text-danger fw-semibold',
        default => 'text-muted',
    };
}

function ce_render_target_planning_styles_once(): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    echo "
        <style>
            .ce-target-planning-panel .ce-tp-grid {
                display: grid;
                grid-template-columns: minmax(0, 1fr) minmax(0, 1fr) minmax(0, 1.05fr);
                gap: 0.75rem;
                align-items: stretch;
            }
            .ce-target-planning-panel .ce-tp-col-inner {
                border: 1px solid var(--bs-border-color, #dee2e6);
                border-radius: 0.375rem;
                padding: 0.65rem 0.75rem;
                background: #fafbfc;
                height: 100%;
            }
            .ce-target-planning-panel .ce-tp-col--compare .ce-tp-col-inner,
            .ce-target-planning-panel .ce-tp-col--insight .ce-tp-col-inner {
                background: #fff;
            }
            .ce-target-planning-panel .ce-tp-explain-text {
                line-height: 1.45;
                font-size: 0.8125rem;
            }
            .ce-target-planning-panel .ce-tp-confidence-line {
                font-size: 0.8125rem;
                line-height: 1.45;
            }
            .ce-target-planning-panel .ce-tp-confidence-line .ce-tp-confidence {
                margin: 0 0.2rem;
            }
            .ce-target-planning-panel .ce-tp-col-title {
                font-weight: 600;
                font-size: 0.8125rem;
                margin-bottom: 0.5rem;
                padding-bottom: 0.35rem;
                border-bottom: 1px solid var(--bs-border-color-translucent, rgba(0,0,0,.08));
            }
            .ce-target-planning-panel .ce-tp-metric-list {
                display: flex;
                flex-direction: column;
                gap: 0.35rem;
            }
            .ce-target-planning-panel .ce-tp-metric-row {
                display: flex;
                justify-content: space-between;
                align-items: baseline;
                gap: 0.5rem;
            }
            .ce-target-planning-panel .ce-tp-metric-row dt {
                margin: 0;
                font-weight: 500;
                color: #6c757d;
            }
            .ce-target-planning-panel .ce-tp-metric-row dd {
                margin: 0;
                text-align: right;
            }
            .ce-target-planning-panel .ce-tp-compare-row {
                display: grid;
                grid-template-columns: minmax(0, 1fr) auto minmax(0, 1fr);
                gap: 0.35rem 0.5rem;
                align-items: center;
            }
            .ce-target-planning-panel .ce-tp-compare-side {
                min-width: 0;
            }
            .ce-target-planning-panel .ce-tp-compare-side--target {
                text-align: right;
            }
            .ce-target-planning-panel .ce-tp-compare-label {
                font-size: 0.7rem;
                font-weight: 600;
                text-transform: uppercase;
                letter-spacing: 0.02em;
                color: #6c757d;
                line-height: 1.2;
                margin-bottom: 0.1rem;
            }
            .ce-target-planning-panel .ce-tp-compare-score {
                font-size: 0.95rem;
                line-height: 1.25;
                white-space: nowrap;
            }
            .ce-target-planning-panel .ce-tp-compare-score .text-muted {
                font-size: 0.7rem;
                margin-left: 0.2rem;
            }
            .ce-target-planning-panel .ce-tp-compare-side--target .ce-tp-compare-score .text-muted {
                margin-left: 0;
                margin-right: 0.2rem;
            }
            .ce-target-planning-panel .ce-tp-compare-ce {
                font-size: 0.7rem;
                line-height: 1.2;
            }
            .ce-target-planning-panel .ce-tp-compare-arrow-h {
                font-size: 1rem;
                line-height: 1;
                padding: 0 0.1rem;
                align-self: center;
            }
            .ce-target-planning-panel .ce-tp-compare-footer {
                display: flex;
                flex-wrap: wrap;
                align-items: baseline;
                gap: 0.35rem 0.5rem;
                margin-top: 0.45rem;
                padding-top: 0.4rem;
                border-top: 1px solid var(--bs-border-color-translucent, rgba(0,0,0,.08));
                font-size: 0.8125rem;
                line-height: 1.25;
            }
            .ce-target-planning-panel .ce-tp-compare-footer .ce-tp-status {
                margin-left: auto;
                font-size: 0.75rem;
            }
            @media (max-width: 991.98px) {
                .ce-target-planning-panel .ce-tp-grid {
                    grid-template-columns: 1fr;
                }
            }
        </style>
    ";
}

function ce_render_target_planning_script_once(): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    echo "
        <script>
        (function() {
            if (window.ceTargetPlanningBound) return;
            window.ceTargetPlanningBound = true;

            function ceTpPanel(el) {
                return el && el.closest ? el.closest('.ce-target-planning-panel') : null;
            }

            function ceTpCollectCePlanned(form) {
                var out = {};
                if (!form) return out;
                form.querySelectorAll('input.ce-control-input[name^=\"ce_planned[\"]').forEach(function(inp) {
                    var m = inp.name.match(/^ce_planned\\[(\\d+)\\]\\[(.+)\\]$/);
                    if (!m) return;
                    var cid = m[1];
                    var key = m[2];
                    if (!out[cid]) out[cid] = {};
                    out[cid][key] = inp.value;
                });
                return out;
            }

            function ceLiaIndicatorHtml(value, axis, display) {
                var colors = window.CE_LIA_INDICATOR_COLORS || {};
                var map = colors[axis] || {};
                var val = parseInt(value, 10);
                var label = display != null && display !== '' ? String(display) : (val >= 1 ? String(val) : '');
                if (val < 1 || label === '') {
                    return \"<span class='lia-level-indicator lia-level-indicator--plain'>—</span>\";
                }
                var bg = map[String(val)] || '#dee2e6';
                return \"<span class='lia-level-indicator' style='background-color:\" + bg + \";' data-lia-value='\" + val + \"' data-lia-axis='\" + axis + \"'>\" + label + '</span>';
            }

            function ceLiaPairHtml(l, i, sep) {
                sep = sep || '×';
                return ceLiaIndicatorHtml(l, 'likelihood')
                    + \"<span class='ce-lia-pair-sep'>\" + sep + '</span>'
                    + ceLiaIndicatorHtml(i, 'impact');
            }

            function ceScoreIndicatorHtml(score, l, i) {
                var val = parseInt(score, 10);
                var lVal = parseInt(l, 10);
                var iVal = parseInt(i, 10);
                if (val < 1 || lVal < 1 || iVal < 1) {
                    return \"<span class='lia-level-indicator lia-level-indicator--plain ce-score-indicator'>—</span>\";
                }
                var map = window.CE_SCORE_CELL_COLORS || {};
                var bg = map[String(lVal) + 'x' + String(iVal)] || '#dee2e6';
                return \"<span class='lia-level-indicator ce-score-indicator' style='background-color:\" + bg + \";' data-score-value='\" + val + \"'>\" + val + '</span>';
            }

            function ceRiskLevelIndicatorHtml(level, l, i, score) {
                var label = level != null ? String(level) : '';
                var lVal = parseInt(l, 10);
                var iVal = parseInt(i, 10);
                var val = parseFloat(score);
                if (label === '' || lVal < 1 || iVal < 1 || val < 1) {
                    return \"<span class='lia-level-indicator lia-level-indicator--plain ce-level-indicator'>—</span>\";
                }
                var map = window.CE_SCORE_CELL_COLORS || {};
                var bg = map[String(lVal) + 'x' + String(iVal)] || '#dee2e6';
                return \"<span class='lia-level-indicator ce-level-indicator' style='background-color:\" + bg + \";' title='\" + label.replace(/'/g, '&#39;') + \"'>\" + label + '</span>';
            }

            function ceTpUpdatePlanningTableContributions(riskId, contribs) {
                var wrap = document.getElementById('target-ce-planning-r' + riskId);
                if (!wrap) return;
                var map = {};
                (contribs || []).forEach(function(c) {
                    var src = c.source === 'target' ? 'target' : 'current';
                    map[String(c.control_id) + ':' + src] = c;
                });
                var labels = {
                    likelihood: wrap.dataset.lblLikelihood || 'Likelihood',
                    impact: wrap.dataset.lblImpact || 'Impact',
                    noEffect: wrap.dataset.lblNoEffect || 'No effect'
                };
                wrap.querySelectorAll('tr.mitigation-ce-data-row').forEach(function(tr) {
                    var key = (tr.dataset.controlId || '') + ':' + (tr.dataset.controlSource || 'current');
                    var c = map[key];
                    var typeEl = tr.querySelector('.ce-target-contrib-type');
                    var deltaEl = tr.querySelector('.ce-target-delta-risk');
                    var impactEl = tr.querySelector('.ce-target-contrib-impact');
                    if (!typeEl || !deltaEl || !impactEl) return;
                    if (!c) {
                        typeEl.textContent = '—';
                        deltaEl.innerHTML = '<span class=\"text-muted\">—</span>';
                        impactEl.textContent = '—';
                        return;
                    }
                    var t = String(c.type || '').toLowerCase();
                    typeEl.textContent = t ? t.charAt(0).toUpperCase() + t.slice(1) : '—';
                    var delta = parseInt(c.delta_risk, 10) || 0;
                    var effective = c.effective || delta > 0;
                    deltaEl.innerHTML = delta > 0
                        ? '<span class=\"text-success\">−' + delta + '</span>'
                        : '<span class=\"text-muted\">0</span>';
                    var axis = c.impact_axis === 'impact' ? 'impact' : 'likelihood';
                    impactEl.textContent = !effective
                        ? labels.noEffect
                        : (axis === 'impact' ? labels.impact : labels.likelihood);
                });
            }

            function ceTpApplyPayload(panel, data) {
                if (!panel || !data) return;
                var p = data.preview || {};
                var cmp = data.comparison || {};
                var conf = data.confidence || {};
                var explain = data.explain || {};
                var set = function(sel, val) {
                    var el = panel.querySelector(sel);
                    if (el) el.textContent = val;
                };
                var setHtml = function(sel, html) {
                    var el = panel.querySelector(sel);
                    if (el) el.innerHTML = html;
                };
                var ceLPct = String(p.ce_L_pct != null ? p.ce_L_pct : 0);
                var ceIPct = String(p.ce_I_pct != null ? p.ce_I_pct : 0);
                set('.ce-tp-ce-l-pct', ceLPct);
                set('.ce-tp-ce-i-pct', ceIPct);
                set('.ce-tp-ce-l-pct-inline', ceLPct);
                set('.ce-tp-ce-i-pct-inline', ceIPct);
                var pL = p.L != null ? parseInt(p.L, 10) : 0;
                var pI = p.I != null ? parseInt(p.I, 10) : 0;
                var pScore = p.score != null ? parseInt(p.score, 10) : 0;
                var curL = parseInt(panel.dataset.currentL || '0', 10);
                var curI = parseInt(panel.dataset.currentI || '0', 10);
                var curScore = cmp.current_score != null ? parseInt(cmp.current_score, 10) : 0;
                var tgtScore = cmp.target_score != null ? parseInt(cmp.target_score, 10) : pScore;
                setHtml('.ce-tp-l', ceLiaIndicatorHtml(pL, 'likelihood'));
                setHtml('.ce-tp-i', ceLiaIndicatorHtml(pI, 'impact'));
                setHtml('.ce-tp-score', ceScoreIndicatorHtml(pScore, pL, pI));
                var pairHtml = ceLiaPairHtml(pL, pI, '×');
                setHtml('.ce-tp-li', pairHtml);
                setHtml('.ce-tp-tgt-li', pairHtml);
                setHtml('.ce-tp-level', ceRiskLevelIndicatorHtml(p.risk_level || '', pL, pI, pScore));
                setHtml('.ce-tp-cur-score', ceScoreIndicatorHtml(curScore, curL, curI));
                setHtml('.ce-tp-tgt-score', ceScoreIndicatorHtml(tgtScore, pL, pI));
                set('.ce-tp-reduction', String(cmp.reduction != null ? cmp.reduction : 0));
                var st = panel.querySelector('.ce-tp-status');
                if (st) {
                    st.textContent = cmp.status_label || '';
                    st.className = 'ce-tp-status ' + (cmp.status === 'improvement_valid' ? 'text-success fw-semibold' : (cmp.status === 'invalid_degradation_blocked' ? 'text-danger fw-semibold' : 'text-warning'));
                }
                var ex = panel.querySelector('.ce-tp-explain');
                if (ex) ex.textContent = explain.narrative || '';
                set('.ce-tp-confidence', String(conf.score != null ? conf.score : 0) + '%');
                var cl = panel.querySelector('.ce-tp-confidence-label');
                if (cl) cl.textContent = '(' + (conf.label || '') + ')';
                ceTpUpdatePlanningTableContributions(parseInt(panel.dataset.riskId, 10), data.control_contributions);
                panel.dataset.draftCeL = String(p.ce_L != null ? p.ce_L : panel.dataset.currentCeL);
                panel.dataset.draftCeI = String(p.ce_I != null ? p.ce_I : panel.dataset.currentCeI);
                var val = data.validation || {};
                var block = panel.querySelector('.ce-tp-validation-block');
                var warn = panel.querySelector('.ce-tp-validation-warn');
                if (block) {
                    if (val.blocked_messages && val.blocked_messages.length) {
                        block.textContent = val.blocked_messages.join(' ');
                        block.classList.remove('d-none');
                    } else {
                        block.classList.add('d-none');
                    }
                }
                if (warn) {
                    if (val.warnings && val.warnings.length) {
                        warn.textContent = val.warnings.join(' ');
                        warn.classList.remove('d-none');
                    } else {
                        warn.classList.add('d-none');
                    }
                }
                panel.dataset.commitAllowed = val.allowed ? '1' : '0';
            }

            function ceTpRefresh(panel) {
                if (!panel) return;
                var riskId = parseInt(panel.dataset.riskId, 10);
                if (!riskId) return;
                var form = panel.closest('form[name=target_risk]');
                var fd = new FormData();
                fd.append('id', String(riskId));
                var planned = ceTpCollectCePlanned(form);
                Object.keys(planned).forEach(function(cid) {
                    Object.keys(planned[cid]).forEach(function(k) {
                        fd.append('ce_planned[' + cid + '][' + k + ']', planned[cid][k]);
                    });
                });
                if (panel.dataset.draftCeL) fd.append('ce_l', panel.dataset.draftCeL);
                if (panel.dataset.draftCeI) fd.append('ce_i', panel.dataset.draftCeI);
                var base = (typeof BASE_URL !== 'undefined') ? BASE_URL : '';
                fetch(base + '/api/management/risk/previewTargetRisk?id=' + riskId, {
                    method: 'POST',
                    body: fd,
                    credentials: 'same-origin'
                }).then(function(r) { return r.json(); }).then(function(res) {
                    if (res && res.data) ceTpApplyPayload(panel, res.data);
                }).catch(function() {});
            }

            var ceTpTimer = null;
            function ceTpSchedule(panel) {
                clearTimeout(ceTpTimer);
                ceTpTimer = setTimeout(function() { ceTpRefresh(panel); }, 350);
            }

            window.ceTargetPlanningRefresh = ceTpRefresh;

            document.addEventListener('input', function(e) {
                if (!e.target.matches('form[name=target_risk] .ce-control-input, form[name=target_risk] .mitigation-ce-input')) return;
                var panel = document.querySelector('.ce-target-planning-panel');
                if (panel) {
                    delete panel.dataset.draftCeL;
                    delete panel.dataset.draftCeI;
                    ceTpSchedule(panel);
                }
            });

            document.addEventListener('click', function(e) {
                var w = e.target.closest('.ce-tp-whatif');
                if (w) {
                    var panel = ceTpPanel(w);
                    if (!panel) return;
                    var axis = w.dataset.axis;
                    var delta = parseFloat(w.dataset.delta || '0.1');
                    var curL = parseFloat(panel.dataset.draftCeL || panel.dataset.currentCeL || '0');
                    var curI = parseFloat(panel.dataset.draftCeI || panel.dataset.currentCeI || '0');
                    if (axis === 'l') curL = Math.min(1, curL + delta);
                    if (axis === 'i') curI = Math.min(1, curI + delta);
                    panel.dataset.draftCeL = String(curL);
                    panel.dataset.draftCeI = String(curI);
                    ceTpRefresh(panel);
                    return;
                }
                var apply = e.target.closest('.ce-tp-apply-simulation');
                if (apply) {
                    var panel2 = ceTpPanel(apply);
                    if (!panel2) return;
                    var riskId = parseInt(panel2.dataset.riskId, 10);
                    var raw = null;
                    try {
                        raw = sessionStorage.getItem('ceMitigationSimulation_' + riskId);
                    } catch (err) {}
                    if (!raw) {
                        alert('No mitigation simulation result found. Run Risk Simulation on the Mitigation tab first.');
                        return;
                    }
                    var sim = JSON.parse(raw);
                    panel2.dataset.draftCeL = String(sim.ce_l != null ? sim.ce_l : sim.CE_L);
                    panel2.dataset.draftCeI = String(sim.ce_i != null ? sim.ce_i : sim.CE_I);
                    ceTpRefresh(panel2);
                }
            });

            window.ceTargetPlanningValidateBeforeSave = function(form, options) {
                options = options || {};
                if (options.metaOnly) {
                    return true;
                }
                var workflowActive = window.CE_TARGET_CE_PROPOSAL_ENABLED
                    || (form && form.querySelector('.mitigation-ce-unified-panel[data-target-ce-proposal-workflow=\"1\"]'));
                if (workflowActive) {
                    return true;
                }
                var panel = form ? form.querySelector('.ce-target-planning-panel') : document.querySelector('.ce-target-planning-panel');
                if (!panel || panel.dataset.mode !== 'edit') return true;
                if (panel.dataset.commitAllowed === '0') {
                    var block = panel.querySelector('.ce-tp-validation-block');
                    if (block && !block.classList.contains('d-none')) {
                        block.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
                    }
                    return false;
                }
                return true;
            };
        })();
        </script>
    ";
}
