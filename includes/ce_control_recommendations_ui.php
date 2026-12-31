<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

require_once realpath(__DIR__ . '/ce_risk_scoring_ui.php');
require_once realpath(__DIR__ . '/ce_control_recommendations.php');

/**
 * Recommended controls panel on Target Risk tab (read-only simulation + apply actions).
 */
function display_ce_control_recommendations_panel(
    int $risk_display_id,
    $mitigation_controls,
    int $mitigation_id
): void {
    global $escaper, $lang;

    // FEATURE FLAG (P1): recommendations merged into unified panel
    if (function_exists('ce_use_unified_control_recommendations')
        && ce_use_unified_control_recommendations()) {
        return;
    }

    if (!ce_ui_is_active()) {
        return;
    }

    $data = ce_get_control_recommendations($risk_display_id, null);
    if ($data === false) {
        return;
    }

    $ranked = $data['ranked_controls'] ?? [];
    $recommendation = $data['recommendation'] ?? [];
    $recommended = $recommendation['recommended_controls'] ?? [];
    $recommended_ids = $recommendation['recommended_control_ids'] ?? [];

    $title = $lang['RecommendedControlsTitle'] ?? 'Recommended Controls';
    $intro = $lang['RecommendedControlsIntro'] ?? 'Controls ranked by risk reduction if maturity is promoted to target level.';
    $empty_msg = $lang['RecommendedControlsEmpty'] ?? 'No controls with headroom to target maturity were found for this risk.';
    $current_label = $lang['CurrentRisk'] ?? 'Current Risk';
    $expected_label = $lang['ExpectedRiskAfterApply'] ?? 'Expected risk after apply';
    $target_label = $lang['TargetRisk'] ?? 'Target Risk';
    $delta_col = $lang['RiskReductionDelta'] ?? 'Risk reduction';
    $maturity_col = $lang['MaturityTransition'] ?? 'Maturity';
    $apply_col = $lang['CreateImplementationPlanShort'] ?? 'Plan';
    $proposal_col = $lang['CreateControlProposalShort'] ?? 'Proposal';
    $apply_set_label = $lang['CreateImplementationPlanSet'] ?? 'Create Implementation Plan';
    $manual_note = $lang['RecommendedControlsManualSkipped'] ?? 'Manual CE — simulation skipped';

    if (!function_exists('ce_render_risk_flow_editor_panel')) {
        require_once realpath(__DIR__ . '/ce_mitigation_controls_ui.php');
    }

    $applicable = array_values(array_filter($ranked, static function (array $row): bool {
        return !empty($row['applicable']) && ce_recommendations_has_positive_impact($row);
    }));

    $count_suffix = " (<span class='risk-flow-editor-count'>" . count($applicable) . '</span>)';

    $current_risk = number_format((float) ($data['current_risk'] ?? 0), 2);
    $target_risk = number_format((float) ($data['target_risk'] ?? 0), 2);
    $expected_risk = number_format((float) ($recommendation['expected_risk_display'] ?? $data['current_risk'] ?? 0), 2);
    $total_delta = number_format((float) ($recommendation['total_delta_display'] ?? 0), 2);

    $risk_summary_html = "
                    " . $escaper->escapeHtml($current_label) . ": <strong>" . $escaper->escapeHtml($current_risk) . "</strong>
                    &nbsp;|&nbsp;
                    " . $escaper->escapeHtml($target_label) . ": <strong>" . $escaper->escapeHtml($target_risk) . "</strong>
    ";
    if ($recommended !== []) {
        $risk_summary_html .= "
                    &nbsp;|&nbsp;
                    " . $escaper->escapeHtml($expected_label) . ": <strong>" . $escaper->escapeHtml($expected_risk) . "</strong>
                    (Δ " . $escaper->escapeHtml($total_delta) . ")
        ";
    }

    ce_render_risk_flow_editor_panel(
        'recommendations',
        $risk_display_id,
        $title,
        static function () use (
            $escaper,
            $lang,
            $applicable,
            $ranked,
            $recommended,
            $recommended_ids,
            $empty_msg,
            $intro,
            $risk_summary_html,
            $apply_set_label,
            $maturity_col,
            $delta_col,
            $apply_col,
            $proposal_col,
            $manual_note,
            $risk_display_id
        ): void {
            if ($applicable === []) {
                echo "
                    <div class='alert alert-info mb-0 small flex-grow-1'>" . $escaper->escapeHtml($empty_msg) . "</div>
                ";

                return;
            }

            if ($recommended_ids !== []) {
                $ids_attr = $escaper->escapeHtml(implode(',', array_map('strval', $recommended_ids)));
                echo "
                    <div class='mb-2'>
                        <button type='button' class='btn btn-sm btn-primary create-implementation-plan-btn create-recommended-plan-btn'
                            data-risk-id='" . $escaper->escapeHtml((string) $risk_display_id) . "'
                            data-control-ids='" . $ids_attr . "'>
                            " . $escaper->escapeHtml($apply_set_label) . "
                        </button>
                    </div>
                ";
            }

            echo "
                    <div class='table-responsive flex-grow-1'>
                        <table class='table table-bordered table-sm mb-0'>
                            <thead>
                                <tr>
                                    <th>" . $escaper->escapeHtml($lang['Control'] ?? 'Control') . "</th>
                                    <th class='text-center'>" . $escaper->escapeHtml($maturity_col) . "</th>
                                    <th class='text-center'>" . $escaper->escapeHtml($delta_col) . "</th>
                                    <th class='text-center'>" . $escaper->escapeHtml($apply_col) . "</th>
                                    <th class='text-center'>" . $escaper->escapeHtml($proposal_col) . "</th>
                                </tr>
                            </thead>
                            <tbody>
            ";

            foreach ($applicable as $row) {
                $control_id = (int) ($row['control_id'] ?? 0);
                $label = trim((string) ($row['control_label'] ?? ''));
                if ($label === '') {
                    $label = '#' . $control_id;
                }
                $from_m = (int) ($row['current_maturity'] ?? 0);
                $to_m = (int) ($row['target_maturity'] ?? 0);
                $sim_mode = (string) ($row['simulation_mode'] ?? '');
                if ($sim_mode === 'planned_ce') {
                    $planned_el = (float) ($row['simulate_el'] ?? 0);
                    $planned_ei = (float) ($row['simulate_ei'] ?? 0);
                    $maturity_text = ($lang['RecommendedPlannedCE'] ?? 'Planned CE')
                        . ' → '
                        . ce_ui_format_percent($planned_el) . ' / ' . ce_ui_format_percent($planned_ei);
                } else {
                    $maturity_text = $from_m . ' → ' . $to_m;
                }
                $delta_display = number_format(max(
                    (float) ($row['delta_risk_display'] ?? 0),
                    (float) ($row['delta_risk'] ?? 0)
                ), 2);
                $prop_ce_l = (int) round((float) ($row['simulate_el'] ?? $row['planned_ce_l'] ?? 0) * 100);
                $prop_ce_i = (int) round((float) ($row['simulate_ei'] ?? $row['planned_ce_i'] ?? 0) * 100);
                $in_recommended = in_array($control_id, $recommended_ids, true);
                $badge = $in_recommended
                    ? ' <span class="badge bg-primary ms-1">' . $escaper->escapeHtml($lang['RecommendedBadge'] ?? 'Recommended') . '</span>'
                    : '';
                $manual_badge = !empty($row['manual_ce'])
                    ? ' <span class="badge bg-secondary ms-1">' . $escaper->escapeHtml($lang['RecommendedManualCE'] ?? 'Manual CE') . '</span>'
                    : '';

                echo "
                                <tr>
                                    <td>" . $escaper->escapeHtml($label) . $badge . $manual_badge . "</td>
                                    <td class='text-center'>" . $escaper->escapeHtml($maturity_text) . "</td>
                                    <td class='text-center text-success'>−" . $escaper->escapeHtml($delta_display) . "</td>
                                    <td class='text-center'>
                                        <button type='button' class='btn btn-xs btn-outline-primary create-implementation-plan-btn'
                                            data-risk-id='" . $escaper->escapeHtml((string) $risk_display_id) . "'
                                            data-control-id='" . $escaper->escapeHtml((string) $control_id) . "'>
                                            " . $escaper->escapeHtml($apply_col) . "
                                        </button>
                                    </td>
                                    <td class='text-center'>
                                        <button type='button' class='btn btn-xs btn-outline-secondary ce-rec-create-proposal-btn'
                                            data-title='" . $escaper->escapeHtml($label) . "'
                                            data-ce-l='" . (int) $prop_ce_l . "'
                                            data-ce-i='" . (int) $prop_ce_i . "'>
                                            " . $escaper->escapeHtml($proposal_col) . "
                                        </button>
                                    </td>
                                </tr>
                ";
            }

            foreach ($ranked as $row) {
                if (!empty($row['applicable']) || ($row['skip_reason'] ?? '') !== 'manual_ce') {
                    continue;
                }
                $label = trim((string) ($row['control_label'] ?? ''));
                if ($label === '') {
                    $label = '#' . (int) ($row['control_id'] ?? 0);
                }
                echo "
                                <tr class='text-muted'>
                                    <td colspan='5'><small>" . $escaper->escapeHtml($label) . " — " . $escaper->escapeHtml($manual_note) . "</small></td>
                                </tr>
                ";
            }

            echo "
                            </tbody>
                        </table>
                    </div>
                    <div class='ce-recommendations-footer mt-3 pt-2 border-top'>
                        <p class='text-muted small mb-1'>" . $escaper->escapeHtml($intro) . "</p>
                        <p class='small mb-0'>" . $risk_summary_html . "</p>
                    </div>
            ";
        },
        $count_suffix,
        false,
        'ce-recommendations-panel'
    );

    echo "
        <script>
        document.addEventListener('click', function (e) {
            var btn = e.target.closest('.ce-rec-create-proposal-btn');
            if (!btn || typeof window.ceOpenProposalFromRecommendation !== 'function') return;
            e.preventDefault();
            e.stopPropagation();
            window.ceOpenProposalFromRecommendation(
                btn.getAttribute('data-title') || '',
                btn.getAttribute('data-ce-l') || 0,
                btn.getAttribute('data-ce-i') || 0,
                '" . (int) $risk_display_id . "'
            );
        });
        </script>
    ";
}
