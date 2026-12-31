<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * Unified Risk Configuration admin UI (strategy + dynamic panels + live preview).
 */

require_once realpath(__DIR__ . '/risk_level_method.php');
require_once realpath(__DIR__ . '/risk_matrix.php');
require_once realpath(__DIR__ . '/ce_risk_mode.php');
require_once realpath(__DIR__ . '/ce_target_policy.php');
require_once realpath(__DIR__ . '/ce_risk_intelligence.php');
require_once realpath(__DIR__ . '/ce_layered_3d_matrix.php');

/**
 * Strategy options for admin dropdown (excludes legacy likelihood-only from UI).
 *
 * @return array<string, string> value => label lang key or text
 */
function risk_configuration_strategy_options()
{
    global $lang;

    return [
        RISK_LEVEL_METHOD_SCORE => $lang['RiskLevelMethodScore'] ?? 'Score-based',
        RISK_LEVEL_METHOD_HYBRID => $lang['RiskLevelMethodHybrid'] ?? 'Hybrid',
        RISK_LEVEL_METHOD_MATRIX_LIKELIHOOD => $lang['RiskLevelMethodMatrixLikelihood'] ?? 'Matrix (Likelihood × Score)',
        RISK_LEVEL_METHOD_MATRIX_IMPACT => $lang['RiskLevelMethodMatrixImpact'] ?? 'Matrix (Impact × Score)',
        RISK_LEVEL_METHOD_MATRIX_COMBINED => $lang['RiskLevelMethodMatrixCombined'] ?? 'Layered 3D',
    ];
}

/**
 * Preview payload for live panel (uses active setting).
 *
 * @return array<string, mixed>
 */
function risk_configuration_live_preview($impact, $likelihood, $score)
{
    $impact = (int) $impact;
    $likelihood = (int) $likelihood;

    if ($score === '' || $score === null) {
        $score = $impact >= 1 && $likelihood >= 1
            ? calculate_risk_score($impact, $likelihood)
            : 0;
    }
    $score = is_numeric($score) ? (float) $score : 0.0;

    $method = get_risk_level_method_setting();
    $canonical = get_risk_level($impact, $likelihood, $score);
    $display = resolve_risk_level_display_label($canonical);
    $color = get_risk_color_by_method($impact, $likelihood, $score);

    $out = [
        'success' => true,
        'method' => $method,
        'score' => $score,
        'canonical' => $canonical,
        'display' => $display,
        'color' => $color,
    ];

    if ($method === RISK_LEVEL_METHOD_MATRIX_COMBINED) {
        $out['layers'] = get_risk_level_layered_breakdown($impact, $likelihood, $score);
    }

    return $out;
}

/**
 * JSON grid for the configuration-tab heatmap (optional method preview before save).
 *
 * @param string|null $method
 * @return array<string, mixed>
 */
function risk_configuration_heatmap_payload($method = null)
{
    if (!function_exists('get_table')) {
        require_once realpath(__DIR__ . '/functions.php');
    }

    return with_risk_level_method_override($method, static function () {
        global $lang;

        $method = get_risk_level_method_setting();
        $impacts = array_reverse(get_table('impact'));
        $likelihoods = get_table('likelihood');
        $risk_levels = get_risk_levels();
        $legend = [];
        foreach (['Very High', 'High', 'Medium', 'Low'] as $name) {
            foreach ($risk_levels as $row) {
                if (($row['name'] ?? '') === $name) {
                    $legend[] = [
                        'name' => $name,
                        'display' => ($row['display_name'] ?? $name) . ' ' . ($lang['Risk'] ?? 'Risk'),
                        'color' => getRiskColor($name),
                    ];
                    break;
                }
            }
        }
        $legend[] = [
            'name' => 'Insignificant',
            'display' => $lang['Insignificant'] ?? 'Insignificant',
            'color' => '#ffffff',
        ];

        $rows = [];
        foreach ($impacts as $impact) {
            $cells = [];
            foreach ($likelihoods as $likelihood) {
                $cell = get_classic_risk_formula_cell($impact['value'], $likelihood['value']);
                $cells[] = [
                    'likelihood' => (int) $likelihood['value'],
                    'score' => $cell['score'],
                    'color' => $cell['color'],
                    'display' => $cell['display'],
                    'canonical' => $cell['canonical'],
                    'title' => $cell['title'],
                ];
            }
            $rows[] = [
                'impact' => (int) $impact['value'],
                'impact_name' => $impact['name'] ?? '',
                'cells' => $cells,
            ];
        }

        $likelihood_axis = [];
        foreach ($likelihoods as $likelihood) {
            $likelihood_axis[] = [
                'value' => (int) $likelihood['value'],
                'name' => $likelihood['name'] ?? '',
            ];
        }

        return [
            'success' => true,
            'method' => $method,
            'legend' => $legend,
            'rows' => $rows,
            'likelihood_axis' => $likelihood_axis,
        ];
    });
}

/**
 * Read-only I×L heatmap (Classic Risk Formula colors) for Risk Configuration tab.
 *
 * @param string|null $method Preview method from dropdown; null = saved setting.
 */
function display_risk_configuration_heatmap($method = null)
{
    global $lang, $escaper;

    if (!function_exists('get_classic_risk_formula_cell')) {
        require_once realpath(__DIR__ . '/risk_level_method.php');
    }
    if (!function_exists('get_table')) {
        require_once realpath(__DIR__ . '/functions.php');
    }

    $payload = risk_configuration_heatmap_payload($method);
    $method = $payload['method'];
    $options = risk_configuration_strategy_options();
    $method_label = $options[$method] ?? $method;
    $show_level_hint = $method !== RISK_LEVEL_METHOD_SCORE;
    $heatmap_rows = $payload['rows'];
    $likelihood_axis = $payload['likelihood_axis'];

    echo "
            <p class='form-text small mb-2' id='risk-config-heatmap-method-note'>
                {$escaper->escapeHtml($lang['RiskConfigHeatmapMethodNote'] ?? 'Cell colors match the Classic Risk Formula heatmap for:')}
                <strong>{$escaper->escapeHtml($method_label)}</strong>
            </p>
            <table class='risk-config-heatmap-legend mb-2'>
                <tr>
        ";
        foreach ($payload['legend'] as $item) {
            $color = $escaper->escapeHtml($item['color']);
            $label = $escaper->escapeHtml($item['display']);
            echo "
                    <td><span class='risk-config-heatmap-legend-swatch' style='background-color:{$color}'></span></td>
                    <td class='small pe-2'>{$label}</td>
            ";
        }
        echo "
                </tr>
            </table>
            <div class='risk-config-heatmap-scroll'>
                <table class='risk-config-heatmap-table table-bordered mb-0'>
        ";

    foreach ($heatmap_rows as $i => $row) {
        echo '<tr>';
        if ($i === 0) {
            $rowspan = count($heatmap_rows);
            echo "
                    <th class='rc-heatmap-axis' rowspan='{$rowspan}'>
                        {$escaper->escapeHtml($lang['Impact'] ?? 'Impact')}
                    </th>
                ";
        }
        $impact_name = $row['impact_name'] !== '' ? $escaper->escapeHtml($row['impact_name']) : '—';
        echo "
                    <td class='rc-heatmap-axis'>{$impact_name}</td>
                    <td class='rc-heatmap-axis'>{$escaper->escapeHtml((string) $row['impact'])}</td>
            ";
        foreach ($row['cells'] as $cell) {
            $color = $escaper->escapeHtml($cell['color']);
            $score = $escaper->escapeHtml((string) $cell['score']);
            $title = $escaper->escapeHtml($cell['title']);
            echo "
                    <td class='rc-heatmap-cell' style='background-color:{$color}' title='{$title}'>
                        {$score}
                ";
            if ($show_level_hint && $cell['display'] !== '' && $cell['canonical'] !== 'Insignificant') {
                echo "<span class='rc-heatmap-level-hint'>{$escaper->escapeHtml($cell['display'])}</span>";
            }
            echo '</td>';
        }
        echo '</tr>';
    }

    echo "
                    <tr>
                        <td class='rc-heatmap-axis'>&nbsp;</td>
                        <td class='rc-heatmap-axis'>&nbsp;</td>
                        <td class='rc-heatmap-axis'>&nbsp;</td>
        ";
    foreach ($likelihood_axis as $likelihood) {
        echo '<td class="rc-heatmap-axis">' . $escaper->escapeHtml((string) $likelihood['value']) . '</td>';
    }
    echo "
                    </tr>
                    <tr>
                        <td class='rc-heatmap-axis'>&nbsp;</td>
                        <td class='rc-heatmap-axis'>&nbsp;</td>
                        <td class='rc-heatmap-axis'>&nbsp;</td>
        ";
    foreach ($likelihood_axis as $likelihood) {
        $name = $likelihood['name'] !== '' ? $escaper->escapeHtml($likelihood['name']) : '—';
        echo '<td class="rc-heatmap-axis">' . $name . '</td>';
    }
    echo "
                    </tr>
                    <tr>
                        <td class='rc-heatmap-axis' colspan='3'>&nbsp;</td>
                        <td colspan='" . count($likelihood_axis) . "' class='rc-heatmap-axis'>
                            <b>{$escaper->escapeHtml($lang['Likelihood'] ?? 'Likelihood')}</b>
                        </td>
                    </tr>
                </table>
            </div>
        ";
}

/**
 * Layered 3D matrix CE scoring (continuous 1–5 → snap → L×I 1–25).
 */
function display_ce_layered_3d_matrix_settings(): void
{
    global $lang, $escaper;

    $debug = ce_layered_debug_enabled();

    echo "
        <section class='card border mb-4' id='risk-config-section-ce-layered'>
            <div class='card-body'>
                <h5 class='card-title'>{$escaper->escapeHtml($lang['CELayeredModelTitle'] ?? 'Layered 3D risk (5×5 matrix)')}</h5>
                <p class='form-text'>{$escaper->escapeHtml($lang['CELayeredModelHelp'] ?? 'L₁ = L₀×(1−CE) on scale 1–5, snap to L_final, Risk = L_final×I_final (1–25). Aligns with the risk matrix.')}</p>
                <form name='ce_layered_3d' method='post' action=''>
                    <div class='form-check mb-2'>
                        <input class='form-check-input' type='checkbox' name='ce_layered_debug_log' id='ce_layered_debug' value='1'" . ($debug ? ' checked' : '') . " />
                        <label class='form-check-label' for='ce_layered_debug'>{$escaper->escapeHtml($lang['CELayeredDebugLog'] ?? 'Log CE_LAYERED_3D calculation trace')}</label>
                    </div>
                    <input type='submit' name='update_ce_layered_3d' value='{$escaper->escapeHtml($lang['Update'])}' class='btn btn-submit btn-sm mt-2' />
                </form>
            </div>
        </section>
    ";
}

function ce_layered_debug_log_update(bool $enabled): bool
{
    if (!function_exists('set_setting')) {
        return false;
    }

    return set_setting('ce_layered_debug_log', $enabled ? '1' : '0');
}

/**
 * Risk level name / value / color editor (score thresholds).
 */
function display_risk_level_thresholds_editor()
{
    global $lang, $escaper;

    if (!function_exists('display_editable_line_for')) {
        return;
    }

    $risk_levels = get_risk_levels();

    echo "
        <div class='card border mb-3'>
            <div class='card-body'>
                <h5 class='card-title mb-2'>{$escaper->escapeHtml($lang['RiskConfigThresholdsTitle'] ?? 'Score level thresholds')}</h5>
                <p class='form-text small mb-3'>{$escaper->escapeHtml($lang['RiskConfigThresholdsHelp'] ?? 'Used for score-based and hybrid modes. Scores use Likelihood × Impact (max 25); thresholds are minimum scores for each level (e.g. High ≥ 10, Very High ≥ 20).')}</p>
    ";

    display_editable_line_for('RiskLevelTextTop', $risk_levels, 3);
    display_editable_line_for('RiskLevelTextRest', $risk_levels, 2);
    display_editable_line_for('RiskLevelTextRest', $risk_levels, 1);
    display_editable_line_for('RiskLevelTextRest', $risk_levels, 0);

    echo "
            </div>
        </div>
    ";
}

/**
 * Hybrid floor reference table (read-only).
 */
function display_risk_configuration_hybrid_floor_panel()
{
    global $lang, $escaper;

    echo "
        <div class='card border mb-3' id='risk-config-hybrid-floor'>
            <div class='card-body'>
                <h5 class='card-title mb-2'>{$escaper->escapeHtml($lang['RiskLevelMethodHybridFloorMapping'])}</h5>
                <p class='form-text small mb-2'>{$escaper->escapeHtml($lang['RiskLevelMethodHybridFloorMappingHelp'])}</p>
                <table class='table table-sm table-bordered w-auto mb-0'>
                    <thead>
                        <tr>
                            <th>{$escaper->escapeHtml($lang['RiskLevelMethodLikelihoodExact'])}</th>
                            <th>{$escaper->escapeHtml($lang['RiskLevelMethodMinimumFloor'])}</th>
                        </tr>
                    </thead>
                    <tbody>
    ";

    foreach (get_likelihood_risk_level_floor_mapping() as $row) {
        $display = get_risk_level_display_name($row['name']);
        if ($display === null || $display === '') {
            $display = $row['name'];
        }
        echo "
                        <tr>
                            <td>{$escaper->escapeHtml((string) $row['likelihood'])}</td>
                            <td>{$escaper->escapeHtml($display)}</td>
                        </tr>
        ";
    }

    echo "
                    </tbody>
                </table>
            </div>
        </div>
    ";
}

/**
 * Unified Risk Configuration tab content.
 */
function display_risk_configuration_settings()
{
    global $lang, $escaper;

    $current = get_risk_level_method_setting();
    $is_legacy_likelihood = ($current === RISK_LEVEL_METHOD_LIKELIHOOD);
    $options = risk_configuration_strategy_options();

    echo "
        <div id='risk-configuration-unified' class='risk-configuration-unified'>
            <style>
            @media (min-width: 992px) {
                .risk-config-layout-row > .risk-config-main-col {
                    flex: 0 0 76.666667%;
                    max-width: 76.666667%;
                }
                .risk-config-layout-row > .risk-config-main-col.risk-config-main-full {
                    flex: 0 0 100%;
                    max-width: 100%;
                }
                .risk-config-layout-row > .risk-config-preview-col {
                    flex: 0 0 23.333333%;
                    max-width: 23.333333%;
                }
            }
            .risk-config-strategy-controls {
                display: flex;
                flex-wrap: wrap;
                align-items: center;
                gap: 0.5rem 0.75rem;
            }
            .risk-config-strategy-select-wrap {
                flex: 0 0 50%;
                max-width: 50%;
                min-width: 10rem;
            }
            .risk-config-strategy-select-wrap .form-select {
                width: 100%;
            }
            .risk-config-heatmap-scroll { overflow-x: auto; }
            .risk-config-heatmap-table { border-collapse: separate; border-spacing: 0; font-size: 0.8rem; }
            .risk-config-heatmap-table td, .risk-config-heatmap-table th { padding: 0.35rem 0.5rem; text-align: center; vertical-align: middle; }
            .risk-config-heatmap-table .rc-heatmap-axis { background: #c0c0c0; font-weight: 600; }
            .risk-config-heatmap-table .rc-heatmap-cell { min-width: 3.25rem; }
            .risk-config-heatmap-table .rc-heatmap-level-hint { font-size: 0.65rem; line-height: 1.1; display: block; }
            .risk-config-heatmap-legend td { padding: 0.15rem 0.35rem; vertical-align: middle; }
            .risk-config-heatmap-legend-swatch { width: 1rem; height: 1rem; border: 1px solid #ccc; display: inline-block; }
            </style>
            <h4 class='page-title mb-3'>{$escaper->escapeHtml($lang['RiskConfigurationTab'] ?? 'Risk Configuration')}</h4>
            <p class='form-text mb-4'>{$escaper->escapeHtml($lang['RiskConfigurationTabHelp'] ?? 'Choose how risk levels are calculated, then configure the rules for that strategy.')}</p>
    ";

    if ($is_legacy_likelihood) {
        echo "
            <div class='alert alert-info mb-3'>
                {$escaper->escapeHtml($lang['RiskConfigLegacyLikelihoodNotice'] ?? 'Current mode is legacy Likelihood-only (hidden from this list). Select a new strategy below and save to migrate.')}
            </div>
        ";
    }

    echo "
            <div class='row risk-config-layout-row'>
                <div class='col-12 col-lg risk-config-main-col'>
                    <section class='card border mb-4' id='risk-config-section-strategy'>
                        <div class='card-body'>
                            <h5 class='card-title'>{$escaper->escapeHtml($lang['RiskConfigSectionStrategy'] ?? '1. Calculation strategy')}</h5>
                            <form name='risk_level_method' method='post' action='' class='mb-0'>
                                <div class='mb-0'>
                                    <label class='form-label' for='risk_level_method_select'>{$escaper->escapeHtml($lang['RiskLevelDeterminationMethod'])}</label>
                                    <div class='risk-config-strategy-controls'>
                                        <div class='risk-config-strategy-select-wrap'>
                                            <select name='risk_level_method' id='risk_level_method_select' class='form-select'>
    ";

    foreach ($options as $value => $label) {
        $selected = (!$is_legacy_likelihood && $current === $value) ? ' selected' : '';
        $recommended = ($value === RISK_LEVEL_METHOD_MATRIX_COMBINED) ? ' ★' : '';
        echo "<option value='{$escaper->escapeHtml($value)}'{$selected}>{$escaper->escapeHtml($label)}{$recommended}</option>";
    }

    echo "
                                            </select>
                                        </div>
                                        <input type='submit' name='update_risk_level_method' value='{$escaper->escapeHtml($lang['Update'])}' class='btn btn-submit btn-sm flex-shrink-0'/>
                                    </div>
                                    <div class='form-text mt-2' id='risk-config-strategy-help'></div>
                                </div>
                            </form>
                        </div>
                    </section>

    ";
    display_ce_risk_calculation_mode_settings();
    display_default_calculation_method_settings();
    display_ce_target_degradation_settings();
    display_ce_risk_intelligence_settings();
    display_ce_normalized_linear_settings();

    echo "
                    <section id='risk-config-section-dynamic'>
                        <h5 class='mb-3' id='risk-config-section-dynamic-title'>{$escaper->escapeHtml($lang['RiskConfigSectionDynamic'] ?? '2. Configuration')}</h5>

                        <div class='risk-config-panel' data-strategies='score hybrid matrix_likelihood matrix_impact' id='risk-config-panel-thresholds'>
    ";
    display_risk_level_thresholds_editor();

    echo "
                        </div>

                        <div class='risk-config-panel' data-strategies='hybrid' style='display:none'>
    ";
    display_risk_configuration_hybrid_floor_panel();

    echo "
                        </div>

                        <div class='risk-config-panel' data-strategies='matrix_combined' id='risk-config-panel-matrix' style='display:none'>
    ";
    display_risk_matrix_admin_settings([
        'embed' => true,
        'show_title' => false,
        'show_layered' => true,
        'hide_toolbar_preview' => true,
    ]);

    echo "
                        </div>
                    </section>
                </div>

                <div class='col-12 col-lg risk-config-preview-col'>
                    <section class='card border sticky-top' id='risk-config-section-preview' style='top:1rem'>
                        <div class='card-body'>
                            <h5 class='card-title'>{$escaper->escapeHtml($lang['RiskConfigSectionPreview'] ?? '3. Live preview')}</h5>
                            <p class='form-text small'>{$escaper->escapeHtml($lang['RiskConfigPreviewHelp'] ?? 'Uses the saved strategy and current rules.')}</p>
                            <div class='row g-2 mb-3'>
                                <div class='col-6'>
                                    <label class='form-label small'>{$escaper->escapeHtml($lang['Likelihood'])}</label>
                                    <select id='risk-config-preview-l' class='form-select form-select-sm'>
    ";
    for ($v = 5; $v >= 1; $v--) {
        echo "<option value='{$v}'>{$v}</option>";
    }
    echo "
                                    </select>
                                </div>
                                <div class='col-6'>
                                    <label class='form-label small'>{$escaper->escapeHtml($lang['Impact'])}</label>
                                    <select id='risk-config-preview-i' class='form-select form-select-sm'>
    ";
    for ($v = 5; $v >= 1; $v--) {
        echo "<option value='{$v}'>{$v}</option>";
    }
    echo "
                                    </select>
                                </div>
                                <div class='col-12'>
                                    <label class='form-label small'>{$escaper->escapeHtml($lang['RiskMatrixPreviewScore'])}</label>
                                    <input type='number' step='any' min='0' id='risk-config-preview-score' class='form-control form-control-sm' placeholder='L × I'/>
                                </div>
                                <div class='col-12'>
                                    <button type='button' class='btn btn-secondary btn-sm w-100' id='risk-config-preview-btn'>{$escaper->escapeHtml($lang['RiskMatrixPreview'])}</button>
                                </div>
                            </div>
                            <div class='p-3 rounded text-center mb-2' id='risk-config-preview-badge' style='background:#f8f9fa'>
                                <div class='small text-muted mb-1'>{$escaper->escapeHtml($lang['RiskLevel'])}</div>
                                <div class='fs-4 fw-bold' id='risk-config-preview-level'>—</div>
                                <div class='small mt-1'>{$escaper->escapeHtml($lang['Risk'])}: <span id='risk-config-preview-score-out'>—</span></div>
                            </div>
                            <div id='risk-config-preview-layers' style='display:none'>
                                <table class='table table-sm table-bordered small mb-0'>
                                    <tbody>
                                        <tr><th>{$escaper->escapeHtml($lang['RiskMatrixLayerLikelihood'] ?? 'L matrix')}</th><td id='rc-layer-l'></td></tr>
                                        <tr><th>{$escaper->escapeHtml($lang['RiskMatrixLayerImpact'] ?? 'I matrix')}</th><td id='rc-layer-i'></td></tr>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </section>
                </div>
            </div>

            <section class='card border mt-4 mb-0' id='risk-config-section-heatmap'>
                <div class='card-body'>
                    <h5 class='card-title mb-2'>{$escaper->escapeHtml($lang['RiskConfigHeatmapTitle'] ?? 'Risk level color matrix')}</h5>
                    <p class='form-text small mb-3'>{$escaper->escapeHtml($lang['RiskConfigHeatmapHelp'] ?? 'Impact × Likelihood grid with colors from the active determination method (same as the Classic Risk Formula tab). Unsaved strategy changes are previewed when you change the dropdown.')}</p>
                    <div id='risk-config-heatmap-container'>
    ";
    display_risk_configuration_heatmap($current);
    echo "
                    </div>
                </div>
            </section>
        </div>
    ";

    $strategy_help = [
        RISK_LEVEL_METHOD_SCORE => $lang['RiskLevelMethodScoreHelp'] ?? '',
        RISK_LEVEL_METHOD_HYBRID => $lang['RiskLevelMethodHybridHelp'] ?? '',
        RISK_LEVEL_METHOD_MATRIX_LIKELIHOOD => $lang['RiskLevelMethodMatrixLikelihoodHelp'] ?? '',
        RISK_LEVEL_METHOD_MATRIX_IMPACT => $lang['RiskLevelMethodMatrixImpactHelp'] ?? '',
        RISK_LEVEL_METHOD_MATRIX_COMBINED => $lang['RiskLevelMethodMatrixCombinedHelp'] ?? '',
    ];

    echo "
        <script>
        (function() {
            var currentMethod = " . json_encode($current) . ";
            var strategyHelp = " . json_encode($strategy_help) . ";
            var previewApi = '../api/risk_configuration.php';

            function effectiveMethod() {
                var sel = document.getElementById('risk_level_method_select');
                return sel ? sel.value : currentMethod;
            }

            function updatePanels() {
                var m = effectiveMethod();
                var isLayered3d = (m === 'matrix_combined');

                document.querySelectorAll('.risk-config-panel').forEach(function(panel) {
                    var strategies = (panel.getAttribute('data-strategies') || '').split(/\\s+/).filter(Boolean);
                    panel.style.display = strategies.indexOf(m) >= 0 ? '' : 'none';
                });

                var sectionTitle = document.getElementById('risk-config-section-dynamic-title');
                if (sectionTitle) {
                    sectionTitle.style.display = isLayered3d ? 'none' : '';
                }

                var layered = document.getElementById('risk-matrix-layered-section');
                if (layered) {
                    layered.style.display = isLayered3d ? '' : 'none';
                }

                var previewCol = document.querySelector('.risk-config-preview-col');
                if (previewCol) {
                    previewCol.style.display = isLayered3d ? 'none' : '';
                }

                var mainCol = document.querySelector('.risk-config-main-col');
                if (mainCol) {
                    mainCol.classList.toggle('risk-config-main-full', isLayered3d);
                }

                var helpEl = document.getElementById('risk-config-strategy-help');
                if (helpEl) helpEl.textContent = strategyHelp[m] || '';

            }

            function refreshHeatmap() {
                var m = effectiveMethod();
                $.getJSON(previewApi, { heatmap: 1, method: m }, function(data) {
                    if (!data.success || !data.html) {
                        return;
                    }
                    $('#risk-config-heatmap-container').html(data.html);
                });
            }

            $('#risk_level_method_select').on('change', function() {
                updatePanels();
                refreshHeatmap();
                if (effectiveMethod() !== 'matrix_combined') {
                    runPreview();
                }
            });

            function runPreview() {
                var L = $('#risk-config-preview-l').val();
                var I = $('#risk-config-preview-i').val();
                var score = $('#risk-config-preview-score').val();
                $.getJSON(previewApi, { preview: 1, likelihood: L, impact: I, score: score }, function(data) {
                    if (!data.success) return;
                    $('#risk-config-preview-level').text(data.display || data.canonical).css('color', data.color || '');
                    $('#risk-config-preview-badge').css('background-color', data.color || '#f8f9fa');
                    $('#risk-config-preview-score-out').text(data.score);
                    if (data.layers) {
                        $('#rc-layer-l').text(data.layers.likelihood_display || data.layers.likelihood_level);
                        $('#rc-layer-i').text(data.layers.impact_display || data.layers.impact_level);
                    }
                });
            }

            $('#risk-config-preview-btn').on('click', runPreview);
            $('#risk-config-preview-l, #risk-config-preview-i').on('change', function() {
                var L = parseInt($('#risk-config-preview-l').val(), 10);
                var I = parseInt($('#risk-config-preview-i').val(), 10);
                if (L >= 1 && I >= 1) {
                    $('#risk-config-preview-score').attr('placeholder', L * I);
                }
            });

            updatePanels();
            if (currentMethod !== 'matrix_combined') {
                runPreview();
            }
        })();
        </script>
    ";
}

/**
 * Control effectiveness calculation mode (CE only vs DE × CE).
 */
function display_ce_risk_calculation_mode_settings(): void
{
    global $lang, $escaper;

    $current = ce_risk_calculation_mode();
    $options = ce_risk_mode_options();

    echo "
        <section class='card border mb-4' id='risk-config-section-ce-mode'>
            <div class='card-body'>
                <h5 class='card-title'>{$escaper->escapeHtml($lang['RiskCalculationModeTitle'] ?? 'Control effectiveness in risk scoring')}</h5>
                <p class='form-text'>{$escaper->escapeHtml($lang['RiskCalculationModeHelp'] ?? 'CE-only uses operating control effectiveness only. DE × CE also applies catalog design effectiveness (ISO-aligned).')}</p>
                <form name='risk_calculation_mode' method='post' action=''>
                    <fieldset class='mb-0'>
                        <legend class='form-label fs-6 fw-semibold'>{$escaper->escapeHtml($lang['RiskCalculationModeLegend'] ?? 'Risk calculation mode')}</legend>
    ";

    foreach ($options as $value => $label) {
        $checked = $current === $value ? ' checked' : '';
        $id = 'risk_mode_' . strtolower(str_replace('_', '', $value));
        echo "
                        <div class='form-check mb-2'>
                            <input class='form-check-input' type='radio' name='risk_calculation_mode' id='{$id}' value='{$escaper->escapeHtml($value)}'{$checked} />
                            <label class='form-check-label' for='{$id}'>{$escaper->escapeHtml($label)}</label>
                        </div>
        ";
    }

    echo "
                    </fieldset>
                    <input type='submit' name='update_risk_calculation_mode' value='{$escaper->escapeHtml($lang['Update'])}' class='btn btn-submit btn-sm mt-2' />
                </form>
            </div>
        </section>
    ";
}

/**
 * Default per-risk calculation_method for newly created CONTROL_BASED risks.
 */
function display_default_calculation_method_settings(): void
{
    global $lang, $escaper;

    if (isset($_POST['update_default_calculation_method'])) {
        if (!function_exists('update_setting')) {
            require_once realpath(__DIR__ . '/functions.php');
        }
        if (!function_exists('risk_normalize_calculation_method_value')) {
            require_once realpath(__DIR__ . '/risk_import_mode.php');
        }
        $raw = isset($_POST['default_calculation_method']) ? (string) $_POST['default_calculation_method'] : '';
        $normalized = risk_normalize_calculation_method_value($raw);
        update_setting('default_calculation_method', $normalized);
        if (function_exists('set_alert')) {
            set_alert(true, 'good', $lang['DefaultCalculationMethodUpdated'] ?? 'Default calculation method updated.');
        }
    }

    if (!function_exists('risk_calculation_method_schema_ready')) {
        require_once realpath(__DIR__ . '/risk_import_mode.php');
    }
    if (!risk_calculation_method_schema_ready()) {
        return;
    }

    if (!function_exists('risk_normalize_calculation_method_value')) {
        require_once realpath(__DIR__ . '/risk_import_mode.php');
    }
    $current = get_setting('default_calculation_method', RISK_CALC_METHOD_CE_BASED);
    $current = risk_normalize_calculation_method_value(is_string($current) ? $current : RISK_CALC_METHOD_CE_BASED);

    echo "
        <section class='card border mb-4' id='risk-config-section-default-calc-method'>
            <div class='card-body'>
                <h5 class='card-title'>{$escaper->escapeHtml($lang['DefaultCalculationMethodTitle'] ?? 'Default calculation method')}</h5>
                <p class='form-text'>{$escaper->escapeHtml($lang['DefaultCalculationMethodHelp'] ?? 'Used when creating new control-based risks. Imported risks always use L/I-based scoring.')}</p>
                <form name='default_calculation_method' method='post' action=''>
                    <div class='mb-2'>
                        <label class='form-label fw-semibold' for='default_calculation_method'>{$escaper->escapeHtml($lang['DefaultCalculationMethodLabel'] ?? 'Default for new risks')}</label>
                        <select class='form-select form-select-sm' name='default_calculation_method' id='default_calculation_method'>
                            <option value='CE_BASED'" . ($current === RISK_CALC_METHOD_CE_BASED ? ' selected' : '') . ">{$escaper->escapeHtml($lang['DefaultCalculationMethodCEBased'] ?? 'CE-based')}</option>
                            <option value='LI_BASED'" . ($current === RISK_CALC_METHOD_LI_BASED ? ' selected' : '') . ">{$escaper->escapeHtml($lang['DefaultCalculationMethodLIBased'] ?? 'L/I-based')}</option>
                        </select>
                    </div>
                    <input type='submit' name='update_default_calculation_method' value='{$escaper->escapeHtml($lang['Update'])}' class='btn btn-submit btn-sm mt-2' />
                </form>
            </div>
        </section>
    ";
}

/**
 * Target risk: optional degradation when planned CE is weaker than current.
 */
function display_ce_target_degradation_settings(): void
{
    global $lang, $escaper;

    $allowed = ce_target_degradation_allowed();

    echo "
        <section class='card border mb-4' id='risk-config-section-ce-target-degradation'>
            <div class='card-body'>
                <h5 class='card-title'>{$escaper->escapeHtml($lang['CETargetDegradationTitle'] ?? 'Target risk degradation policy')}</h5>
                <p class='form-text'>{$escaper->escapeHtml($lang['CETargetDegradationHelp'] ?? 'By default, target risk reflects accumulated effectiveness of current plus additional controls. Weaker planned controls are ignored. Enable degradation only when you need to model control rollback or reduced operating effectiveness.')}</p>
                <p class='form-text text-muted'><em>{$escaper->escapeHtml($lang['CETargetDegradationPolicyNote'] ?? 'This model prioritizes forward-looking risk reduction and does not automatically simulate control degradation unless explicitly configured.')}</em></p>
                <form name='ce_target_degradation' method='post' action=''>
                    <div class='form-check mb-2'>
                        <input class='form-check-input' type='checkbox' name='ce_target_allow_degradation' id='ce_target_degradation' value='1'" . ($allowed ? ' checked' : '') . " />
                        <label class='form-check-label' for='ce_target_degradation'>{$escaper->escapeHtml($lang['CETargetDegradationEnable'] ?? 'Allow target risk to increase when planned CE is weaker than current (ALLOW_DEGRADATION)')}</label>
                    </div>
                    <input type='submit' name='update_ce_target_degradation' value='{$escaper->escapeHtml($lang['Update'])}' class='btn btn-submit btn-sm mt-2' />
                </form>
            </div>
        </section>
    ";
}

/**
 * P3 overlap mode, factor, cap, and risk appetite threshold.
 */
function display_ce_risk_intelligence_settings(): void
{
    global $lang, $escaper;

    $mode = ce_overlap_mode();
    $factor = ce_overlap_factor();
    $cap = ce_overlap_cap();
    $appetite = ce_risk_appetite_threshold();

    echo "
        <section class='card border mb-4' id='risk-config-section-ce-intelligence'>
            <div class='card-body'>
                <h5 class='card-title'>{$escaper->escapeHtml($lang['CERiskIntelligenceTitle'] ?? 'Advanced risk intelligence (P3)')}</h5>
                <p class='form-text'>{$escaper->escapeHtml($lang['CERiskIntelligenceHelp'] ?? 'Overlap handling adjusts how multiple controls combine. Default independent preserves existing CE accumulation. Risk appetite drives decision support recommendations.')}</p>
                <form name='ce_risk_intelligence' method='post' action=''>
                    <div class='mb-3'>
                        <label class='form-label fw-semibold' for='ce_overlap_mode'>{$escaper->escapeHtml($lang['CEOverlapMode'] ?? 'Control overlap mode')}</label>
                        <select class='form-select form-select-sm' name='ce_overlap_mode' id='ce_overlap_mode'>
                            <option value='independent'" . ($mode === 'independent' ? ' selected' : '') . ">{$escaper->escapeHtml($lang['CEOverlapIndependent'] ?? 'Independent (default, P2)')}</option>
                            <option value='capped'" . ($mode === 'capped' ? ' selected' : '') . ">{$escaper->escapeHtml($lang['CEOverlapCapped'] ?? 'Capped sum')}</option>
                            <option value='diminishing'" . ($mode === 'diminishing' ? ' selected' : '') . ">{$escaper->escapeHtml($lang['CEOverlapDiminishing'] ?? 'Diminishing returns')}</option>
                        </select>
                    </div>
                    <div class='mb-3'>
                        <label class='form-label' for='ce_overlap_factor'>{$escaper->escapeHtml($lang['CEOverlapFactor'] ?? 'Overlap factor (0–1)')}</label>
                        <input type='number' class='form-control form-control-sm' name='ce_overlap_factor' id='ce_overlap_factor' min='0' max='1' step='0.05' value='{$escaper->escapeHtml((string) $factor)}' />
                    </div>
                    <div class='mb-3'>
                        <label class='form-label' for='ce_overlap_cap'>{$escaper->escapeHtml($lang['CEOverlapCap'] ?? 'CE cap (capped mode)')}</label>
                        <input type='number' class='form-control form-control-sm' name='ce_overlap_cap' id='ce_overlap_cap' min='0' max='1' step='0.05' value='{$escaper->escapeHtml((string) $cap)}' />
                    </div>
                    <div class='mb-3'>
                        <label class='form-label' for='ce_risk_appetite'>{$escaper->escapeHtml($lang['CERiskAppetiteThreshold'] ?? 'Risk appetite threshold (1–25)')}</label>
                        <input type='number' class='form-control form-control-sm' name='ce_risk_appetite' id='ce_risk_appetite' min='1' max='25' step='1' value='{$escaper->escapeHtml((string) $appetite)}' />
                    </div>
                    <input type='submit' name='update_ce_risk_intelligence' value='{$escaper->escapeHtml($lang['Update'])}' class='btn btn-submit btn-sm' />
                </form>
            </div>
        </section>
    ";
}

/**
 * Normalized 0–1 linear CE model (L₀×(1−CE), score = L×I).
 */
function display_ce_normalized_linear_settings(): void
{
    global $lang, $escaper;

    $enabled = ce_normalized_linear_enabled();
    $debug = ce_normalized_debug_enabled();

    echo "
        <section class='card border mb-4' id='risk-config-section-ce-norm'>
            <div class='card-body'>
                <h5 class='card-title'>{$escaper->escapeHtml($lang['CENormalizedModelTitle'] ?? 'Normalized linear CE model')}</h5>
                <p class='form-text'>{$escaper->escapeHtml($lang['CENormalizedModelHelp'] ?? 'Maps L/I and CE to 0–1, applies L = L₀×(1−CE_L) and score = L×I. Threshold labels avoid step −1 reduction.')}</p>
                <form name='ce_normalized_linear' method='post' action=''>
                    <div class='form-check mb-2'>
                        <input class='form-check-input' type='checkbox' name='ce_normalized_linear_model' id='ce_norm_model' value='1'" . ($enabled ? ' checked' : '') . " />
                        <label class='form-check-label' for='ce_norm_model'>{$escaper->escapeHtml($lang['CENormalizedModelEnable'] ?? 'Use normalized linear model')}</label>
                    </div>
                    <div class='form-check mb-2'>
                        <input class='form-check-input' type='checkbox' name='ce_normalized_debug_log' id='ce_norm_debug' value='1'" . ($debug ? ' checked' : '') . " />
                        <label class='form-check-label' for='ce_norm_debug'>{$escaper->escapeHtml($lang['CENormalizedDebugLog'] ?? 'Write CE_NORM debug lines to error log / risk activity')}</label>
                    </div>
                    <input type='submit' name='update_ce_normalized_linear' value='{$escaper->escapeHtml($lang['Update'])}' class='btn btn-submit btn-sm mt-2' />
                </form>
            </div>
        </section>
    ";
}
