<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

require_once __DIR__ . '/ce_risk_controls_engine.php';
require_once __DIR__ . '/ce_p5_learning.php';

/**
 * Risk detail: P5 current / target ISO control mappings.
 *
 * @param array<string, mixed> $scores
 */
function ce_render_p5_risk_controls_panel(array $scores, string $tab_context = 'mitigation'): void
{
    global $lang, $escaper;

    if (!ce_p5_risk_intelligence_enabled()) {
        return;
    }

    $tab_context = ($tab_context === 'target_risk') ? 'target_risk' : 'mitigation';
    $target_tab = ($tab_context === 'target_risk');

    $display_id = (int) ($scores['risk_id'] ?? 0);
    $internal = (int) ($scores['internal_id'] ?? 0);
    if ($internal <= 0) {
        return;
    }

    $current = get_risk_controls($internal, 'current', true);
    $target = get_risk_controls($internal, 'target', true);

    // Phase 4: same CE pipeline — Current vs Target differ only by dataset (no union merge).
    if (!function_exists('compute_ce_pipeline_stages')) {
        require_once __DIR__ . '/ce_pipeline.php';
    }
    $stages = compute_ce_pipeline_stages($current, $target);
    $ce_cur_l = (float) $stages['CE_L_current'];
    $ce_cur_i = (float) $stages['CE_I_current'];
    $ce_tgt_l = (float) $stages['CE_L_target'];
    $ce_tgt_i = (float) $stages['CE_I_target'];

    $title = $lang['RiskIntelligenceControls'] ?? 'Risk Intelligence — Control Mapping';
    $collapse_id = 'ce-intel-p5-controls-' . $display_id;

    if (!function_exists('ce_render_intel_collapsible_panel')) {
        return;
    }

    ce_render_intel_collapsible_panel(
        'p5-controls',
        $display_id,
        $title,
        static function () use ($lang, $escaper, $ce_cur_l, $ce_cur_i, $ce_tgt_l, $ce_tgt_i, $current, $target, $target_tab): void {
            echo "
                    <div class='row mb-2'>
                        <div class='col-md-6'>
                            <span class='text-muted'>" . $escaper->escapeHtml($lang['Current'] ?? 'Current') . " CE:</span>
                            L " . round($ce_cur_l * 100) . "%, I " . round($ce_cur_i * 100) . "%
                        </div>
                        <div class='col-md-6'>
                            <span class='text-muted'>" . $escaper->escapeHtml($lang['Target'] ?? 'Target') . " CE:</span>
                            L " . round($ce_tgt_l * 100) . "%, I " . round($ce_tgt_i * 100) . "%
                            <span class='badge bg-secondary ms-1'>union</span>
                        </div>
                    </div>
            ";

            ce_p5_render_control_table($lang['CurrentControls'] ?? 'Current controls', $current, $target_tab);
            ce_p5_render_control_table($lang['TargetControls'] ?? 'Target controls (additional)', $target, false);

            $lib = get_control_library(null, null, 'active');
            $skip_target_add_ui = $target_tab
                && function_exists('ce_mitigation_unified_ui_enabled')
                && ce_mitigation_unified_ui_enabled();
            if ($lib !== [] && !$skip_target_add_ui) {
                $add_label = $target_tab
                    ? ($lang['AddTargetControl'] ?? 'Add Target Control')
                    : ($lang['AddControl'] ?? 'Add control');
                echo "<div class='mt-2'>
                    <label class='form-label mb-0'>" . $escaper->escapeHtml($add_label) . "</label>
                    <div class='input-group input-group-sm'>
                        <select class='form-select ce-p5-add-control-select'>";
                foreach (array_slice($lib, 0, 50) as $c) {
                    echo '<option value="' . $escaper->escapeHtml((string) $c['control_id']) . '">'
                        . $escaper->escapeHtml((string) $c['control_id'] . ' — ' . ($c['title'] ?? $c['name'] ?? '')) . '</option>';
                }
                echo "</select>";
                if (!$target_tab) {
                    echo "
                        <select class='form-select ce-p5-add-phase-select' style='max-width:120px'>
                            <option value='current'>" . $escaper->escapeHtml($lang['Current'] ?? 'Current') . "</option>
                            <option value='target'>" . $escaper->escapeHtml($lang['Target'] ?? 'Target') . "</option>
                        </select>";
                } else {
                    echo "<input type='hidden' class='ce-p5-add-phase-select' value='target' />";
                }
                echo "
                        <button type='button' class='btn btn-primary ce-p5-add-control-btn'>" . $escaper->escapeHtml($lang['Add'] ?? 'Add') . "</button>
                    </div>
                </div>";
            }
        },
        '',
        "data-risk-id='" . (int) $display_id . "'"
    );

    echo "
        <script>
        (function(){
            var panel = document.querySelector('#" . $escaper->escapeHtml($collapse_id) . " .ce-intel-panel-body');
            if (!panel) return;
            var btn = panel.querySelector('.ce-p5-add-control-btn');
            if (!btn) return;
            btn.addEventListener('click', function(){
                var rid = panel.getAttribute('data-risk-id');
                var cid = panel.querySelector('.ce-p5-add-control-select')?.value;
                var phase = panel.querySelector('.ce-p5-add-phase-select')?.value || 'target';
                if (!rid || !cid) return;
                fetch(BASE_URL + '/api/v2/risk-controls', {
                    method: 'POST',
                    headers: {'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest'},
                    credentials: 'same-origin',
                    body: JSON.stringify({risk_id: parseInt(rid,10), control_id: cid, phase: phase, effectiveness_L: 0.1, effectiveness_I: 0.1})
                }).then(function(r){ return r.json(); }).then(function(){ location.reload(); });
            });
        })();
        </script>
    ";
}

/**
 * @param array<int, array<string, mixed>> $rows
 */
function ce_p5_render_control_table(string $heading, array $rows, bool $read_only = false): void
{
    global $escaper, $lang;

    $heading_suffix = $read_only
        ? " <span class='text-muted small'><i class='fa fa-lock' aria-hidden='true'></i> "
            . $escaper->escapeHtml($lang['CurrentControlsMitigationTabOnly'] ?? 'Current controls can only be edited in the Mitigation tab')
            . '</span>'
        : '';
    echo "<div class='fw-semibold mt-2 mb-1'>" . $escaper->escapeHtml($heading) . $heading_suffix . "</div>";
    if ($rows === []) {
        echo "<p class='text-muted mb-0'>" . $escaper->escapeHtml($lang['None'] ?? 'None') . "</p>";

        return;
    }

    echo "<div class='table-responsive'><table class='table table-sm mb-0'><thead><tr>
        <th>" . $escaper->escapeHtml($lang['Control'] ?? 'Control') . "</th>
        <th>CE L</th><th>CE I</th></tr></thead><tbody>";
    foreach ($rows as $row) {
        $el = (float) ($row['effectiveness_likelihood'] ?? $row['effectiveness_L'] ?? 0);
        $ei = (float) ($row['effectiveness_impact'] ?? $row['effectiveness_I'] ?? 0);
        echo '<tr><td>' . $escaper->escapeHtml((string) ($row['control_id'] ?? $row['control_ref'] ?? ''))
            . ' <span class="text-muted">' . $escaper->escapeHtml((string) ($row['control_name'] ?? '')) . '</span></td>'
            . '<td>' . round($el * 100) . '%</td><td>' . round($ei * 100) . '%</td></tr>';
    }
    echo '</tbody></table></div>';
}

/**
 * Governance dashboard: top learned controls + gap hints.
 */
function ce_render_p5_intelligence_dashboard(): void
{
    global $escaper, $lang;

    if (!ce_p5_risk_intelligence_enabled()) {
        return;
    }

    $top = ce_p5_learning_dashboard_top(10);
    echo "<div class='card border mt-3'><div class='card-header fw-semibold'>"
        . $escaper->escapeHtml($lang['ControlEffectivenessDashboard'] ?? 'Control Effectiveness Dashboard')
        . "</div><div class='card-body'>";
    if ($top === []) {
        echo "<p class='text-muted mb-0'>" . $escaper->escapeHtml($lang['NoData'] ?? 'No learning data yet.') . "</p>";
    } else {
        echo "<table class='table table-sm'><thead><tr><th>Control</th><th>Usage</th><th>Avg CE</th></tr></thead><tbody>";
        foreach ($top as $row) {
            echo '<tr><td>' . $escaper->escapeHtml((string) ($row['control_id'] ?? ''))
                . ' ' . $escaper->escapeHtml((string) ($row['name'] ?? '')) . '</td><td>'
                . (int) ($row['usage_count'] ?? 0) . '</td><td>'
                . round(((float) ($row['avg_ce'] ?? 0)) * 100) . '%</td></tr>';
        }
        echo '</tbody></table>';
    }
    echo '</div></div>';
}
