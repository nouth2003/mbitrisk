<?php

declare(strict_types=1);

require_once __DIR__ . '/ce_p7_control_suggestion_engine.php';

if (!function_exists('ce_ui_should_skip_ai_assistant_panel')) {
    $flags = realpath(__DIR__ . '/ce_ui/ce_ui_feature_flags.php');
    if ($flags !== false) {
        require_once $flags;
    }
}

/**
 * P7 — Suggested Controls (AI-assisted) panel on Target tab.
 */
function display_ce_p7_suggested_controls_panel(int $risk_display_id, bool $can_edit = true): void
{
    global $escaper, $lang;

    // FEATURE FLAG (P0.3): suggestions merged into Decision Intelligence
    if (function_exists('ce_ui_unification_enabled')
        && ce_ui_unification_enabled()
        && function_exists('ce_use_unified_ai_panel')
        && ce_use_unified_ai_panel()) {
        return;
    }

    if (!ce_ui_is_active()) {
        return;
    }

    $data = ce_p7_suggest_for_risk($risk_display_id);
    if ($data === false) {
        return;
    }

    $suggestions = (array) ($data['suggested_controls'] ?? []);
    $agg = (array) ($data['aggregated_projection'] ?? []);
    $explain = (array) ($data['explain'] ?? []);

    $title = $lang['P7SuggestedControlsTitle'] ?? 'Suggested Controls (AI-assisted)';
    $intro = $lang['P7SuggestedControlsIntro']
        ?? 'Decision support only — review, select, and approve before adoption.';
    $empty = $lang['P7SuggestedControlsEmpty'] ?? 'No matching controls for this risk context.';
    $add_plan = $lang['P7AddToPlan'] ?? 'Add to Plan';
    $compare = $lang['P7CompareImpact'] ?? 'Compare Impact';
    $proposal = $lang['CreateControlProposalShort'] ?? 'Proposal';
    $promote_plan = $lang['CEPromotionPromoteToPlan'] ?? 'Promote to Plan';

    if (!function_exists('ce_render_risk_flow_editor_panel')) {
        require_once realpath(__DIR__ . '/ce_mitigation_controls_ui.php');
    }

    $count_suffix = " (<span class='risk-flow-editor-count'>" . count($suggestions) . '</span>)';
    $wrap_attrs = " data-risk-id='" . (int) $risk_display_id . "'";

    ce_render_risk_flow_editor_panel(
        'p7-suggestions',
        $risk_display_id,
        $title,
        static function () use (
            $escaper,
            $lang,
            $suggestions,
            $agg,
            $explain,
            $intro,
            $empty,
            $add_plan,
            $compare,
            $proposal,
            $promote_plan,
            $can_edit,
            $risk_display_id
        ): void {
            echo "<p class='small text-muted mb-2'>" . $escaper->escapeHtml($intro) . '</p>';

            if ($suggestions === []) {
                echo "<div class='alert alert-light border small mb-0'>" . $escaper->escapeHtml($empty) . '</div>';

                return;
            }

            if ($agg !== []) {
                echo "
                    <div class='small mb-2 text-muted'>
                        " . $escaper->escapeHtml($lang['P7AggregatedCe'] ?? 'Aggregated CE (selected)')
                    . ": L <strong>" . (int) ($agg['ce_l_total_pct'] ?? 0) . "%</strong>
                        / I <strong>" . (int) ($agg['ce_i_total_pct'] ?? 0) . "%</strong>
                        &nbsp;|&nbsp;
                        " . $escaper->escapeHtml($lang['EstimatedTargetRisk'] ?? 'Est. target risk')
                    . ": <strong>" . (int) ($agg['estimated_target_risk'] ?? 0) . "</strong>
                        (Δ " . (int) ($agg['delta_risk'] ?? 0) . ")
                    </div>
                ";
            }

            if (!empty($explain['mapping_summary'])) {
                echo "<p class='small mb-2'>" . $escaper->escapeHtml((string) $explain['mapping_summary']) . '</p>';
            }

            echo "
                    <div class='table-responsive'>
                        <table class='table table-sm table-bordered mb-0 small'>
                            <thead>
                                <tr>
                                    <th class='text-center' style='width:2rem'></th>
                                    <th>" . $escaper->escapeHtml($lang['Control'] ?? 'Control') . "</th>
                                    <th class='text-center'>" . $escaper->escapeHtml($lang['Type'] ?? 'Type') . "</th>
                                    <th class='text-center'>CE L/I</th>
                                    <th class='text-center'>" . $escaper->escapeHtml($lang['Confidence'] ?? 'Conf.') . "</th>
                                    <th class='text-end'>" . $escaper->escapeHtml($lang['Actions'] ?? 'Actions') . "</th>
                                </tr>
                            </thead>
                            <tbody>
            ";

            foreach ($suggestions as $row) {
                $pid = $escaper->escapeHtml((string) ($row['pattern_id'] ?? ''));
                $name = $escaper->escapeHtml((string) ($row['name'] ?? ''));
                $fw = $escaper->escapeHtml((string) ($row['framework'] ?? ''));
                $ctype = $escaper->escapeHtml((string) ($row['control_type'] ?? ''));
                $ce_l = (int) ($row['ce_l_pct'] ?? 0);
                $ce_i = (int) ($row['ce_i_pct'] ?? 0);
                $conf = (int) ($row['confidence_score'] ?? 0);
                $reason = $escaper->escapeHtml((string) ($row['reasoning'] ?? ''));
                $lib_id = (int) ($row['library_control_id'] ?? 0);
                $fw_ref = $escaper->escapeHtml((string) ($row['framework_ref'] ?? ''));
                $ce_l_frac = (float) ($row['ce_l_suggested'] ?? ((int) ($row['ce_l_pct'] ?? 0)) / 100.0);
                $ce_i_frac = (float) ($row['ce_i_suggested'] ?? ((int) ($row['ce_i_pct'] ?? 0)) / 100.0);
                $checked = !empty($row['enabled']) ? 'checked' : '';

                echo "
                                <tr data-pattern-id='" . $pid . "' title='" . $reason . "'>
                                    <td class='text-center'>
                                        <input type='checkbox' class='form-check-input ce-p7-suggestion-toggle'
                                            data-pattern-id='" . $pid . "' " . $checked . " />
                                    </td>
                                    <td>
                                        <span class='badge bg-light text-dark border me-1'>" . $fw . "</span>
                                        " . $name . "
                                    </td>
                                    <td class='text-center text-capitalize'>" . $ctype . "</td>
                                    <td class='text-center text-muted'>" . $ce_l . "% / " . $ce_i . "%</td>
                                    <td class='text-center'>" . $conf . "%</td>
                                    <td class='text-end text-nowrap'>
                ";

                if ($can_edit && $lib_id > 0) {
                    echo "
                                        <button type='button' class='btn btn-xs btn-outline-primary ce-p7-add-to-plan-btn'
                                            data-control-id='" . $lib_id . "' data-risk-id='" . (int) $risk_display_id . "'>"
                        . $escaper->escapeHtml($add_plan) . "</button>
                    ";
                }

                if ($can_edit) {
                    $promote_cid = $lib_id > 0 ? (string) $lib_id : (string) ($row['framework_ref'] ?? '');
                    echo "
                                        <button type='button' class='btn btn-xs btn-outline-success ce-p7-promote-plan-btn'
                                            data-control-id='" . $escaper->escapeHtml($promote_cid) . "'
                                            data-framework-ref='" . $fw_ref . "'
                                            data-title='" . $name . "'
                                            data-ce-l='" . $escaper->escapeHtml((string) $ce_l_frac) . "'
                                            data-ce-i='" . $escaper->escapeHtml((string) $ce_i_frac) . "'
                                            data-risk-id='" . (int) $risk_display_id . "'>"
                        . $escaper->escapeHtml($promote_plan) . "</button>
                                        <button type='button' class='btn btn-xs btn-outline-secondary ce-p7-create-proposal-btn'
                                            data-title='" . $name . "' data-ce-l='" . $ce_l . "' data-ce-i='" . $ce_i
                        . "' data-risk-id='" . (int) $risk_display_id . "' data-source='recommended'>"
                        . $escaper->escapeHtml($proposal) . "</button>
                    ";
                }

                echo "
                                    </td>
                                </tr>
                ";
            }

            echo "
                            </tbody>
                        </table>
                    </div>
                    <div class='mt-2'>
                        <button type='button' class='btn btn-sm btn-outline-info ce-p7-compare-impact-btn'
                            data-risk-id='" . (int) $risk_display_id . "'>"
                . $escaper->escapeHtml($compare) . "</button>
                        <span class='small text-muted ms-2 ce-p7-sim-result'></span>
                    </div>
            ";
        },
        $count_suffix,
        false,
        'ce-p7-suggestions-panel',
        $wrap_attrs
    );
}
