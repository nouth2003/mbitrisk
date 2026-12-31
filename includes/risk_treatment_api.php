<?php

require_once(realpath(__DIR__ . '/risk_id_helper.php'));
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * Modular treatment API — saveStrategy, saveTarget, saveControls, capabilities, metrics.
 */

require_once realpath(__DIR__ . '/risk_target_treatment.php');
require_once realpath(__DIR__ . '/risk_treatment_strategy.php');
require_once realpath(__DIR__ . '/risk_strategy_guard.php');
require_once realpath(__DIR__ . '/risk_treatment_audit.php');

/**
 * @return array{strategy: string[], target: string[], controls: string[]}
 */
function risk_treatment_api_post_buckets(): array
{
    return [
        'strategy' => [
            'treatment_strategy',
            'treatment_justification',
            'treatment_transfer_party',
            'treatment_owner',
            'treatment_due_date',
            'treatment_status',
            'target_mitigation_owner',
            'target_mitigation_team',
            'mitigation_team',
            'mitigation_team[]',
            'planning_strategy',
        ],
        'target' => [
            'target_likelihood',
            'target_impact',
            'target_risk_adjustment_reason',
            'target_risk_adjustment_evidence',
            'target_li_auto_calculate',
            'mitigation_date',
            'mitigation_cost',
            'mitigation_percent',
            'security_requirements',
            'security_recommendations',
            'delete',
            'unique_names',
            'file',
        ],
        'controls' => [
            'ce_planned',
            'ce_synthetic_target',
            'mitigation_controls',
            'mitigation_controls[]',
        ],
    ];
}

/**
 * @return array<string, mixed>
 */
function risk_treatment_api_pick_post(array $post, array $keys): array
{
    $out = [];
    foreach ($keys as $key) {
        if ($key === 'file' && !empty($_FILES['file'])) {
            $out['file'] = $_FILES['file'];
        } elseif (array_key_exists($key, $post)) {
            $out[$key] = $post[$key];
        }
    }

    return $out;
}

/**
 * @return array<string, mixed>|null
 */
function risk_treatment_api_resolve_request(): ?array
{
    global $lang, $escaper;

    if (!isset($_GET['id'])) {
        set_alert(true, 'bad', $escaper->escapeHtml($lang['YouNeedToSpecifyAnIdParameter'] ?? 'Risk id required.'));
        json_response(400, get_alert(true), null);

        return null;
    }

    $display_id = (int) $_GET['id'];
    api_guard_risk_mitigation_tab($display_id);

    $risk = get_risk_by_id($display_id);
    if (!function_exists('resolve_mitigation_id_for_risk')) {
        require_once realpath(__DIR__ . '/functions.php');
    }
    $resolved_mid = resolve_mitigation_id_for_risk($display_id);
    $mitigation_id = $resolved_mid !== false ? (int) $resolved_mid : 0;

    return [
        'display_id' => $display_id,
        'internal_id' => risk_parse_input_id($display_id),
        'mitigation_id' => $mitigation_id,
        'risk' => $risk,
    ];
}

/**
 * Shared save pipeline (strategy + target + controls scopes).
 *
 * @return array{ok: bool, error: mixed, target_post: array<string, mixed>, display_id: int}
 */
function risk_treatment_api_execute_save(array $ctx, array $post, string $scope = 'full'): array
{
    global $lang;

    $display_id = (int) $ctx['display_id'];
    $internal_id = (int) $ctx['internal_id'];
    $mitigation_id = (int) $ctx['mitigation_id'];

    if (!function_exists('strategy_guard_validate_api_request_headers')) {
        require_once realpath(__DIR__ . '/risk_strategy_guard.php');
    }
    $header_error = strategy_guard_validate_api_request_headers();
    if ($header_error !== null) {
        set_alert(true, 'bad', $header_error);

        return ['ok' => false, 'error' => 'header', 'target_post' => [], 'display_id' => $display_id];
    }

    $guard_scope = $scope === 'full' ? STRATEGY_GUARD_CONTEXT_FULL : $scope;
    $guard = strategy_guard_before_write($internal_id, $post, $guard_scope);
    if (!$guard['valid']) {
        $is_permission = in_array('Unauthorized strategy change', $guard['errors'], true);
        set_alert(true, 'bad', implode(' ', $guard['errors']));

        return [
            'ok' => false,
            'error' => $is_permission ? 'permission' : 'strategy_guard',
            'errors' => $guard['errors'],
            'target_post' => [],
            'display_id' => $display_id,
        ];
    }
    $post = $guard['payload'];

    if (!function_exists('ce_ownership_validate_target_mitigation_save')) {
        require_once realpath(__DIR__ . '/ce_ownership_validation.php');
    }
    $ownership_check = ce_ownership_validate_target_mitigation_save($display_id, $post);
    if (!$ownership_check['valid']) {
        set_alert(true, 'bad', implode(' ', $ownership_check['errors']));

        return ['ok' => false, 'error' => 'ownership', 'target_post' => [], 'display_id' => $display_id];
    }

    // Hydrate empty POST owner from DB/risk so save does not wipe target_mitigation_owner.
    if (function_exists('ce_ownership_resolve_effective_target_owner')) {
        $ce_planned = isset($post['ce_planned']) && is_array($post['ce_planned']) ? $post['ce_planned'] : null;
        $has_planned = function_exists('ce_ownership_has_planned_controls')
            && ce_ownership_has_planned_controls($display_id, $ce_planned);
        $effective_target_owner = ce_ownership_resolve_effective_target_owner($display_id, $post);
        if ($has_planned && $effective_target_owner > 0) {
            if (!array_key_exists('target_mitigation_owner', $post) || (int) $post['target_mitigation_owner'] <= 0) {
                $post['target_mitigation_owner'] = $effective_target_owner;
            }
            if (!array_key_exists('treatment_owner', $post) || (int) ($post['treatment_owner'] ?? 0) <= 0) {
                $post['treatment_owner'] = $effective_target_owner;
            }
        }
    }

    $validation_context = $scope === 'full' ? 'full' : $scope;
    if ($scope === 'strategy') {
        $validation_context = 'strategy';
    } elseif ($scope === 'controls') {
        $validation_context = 'controls';
    } elseif ($scope === 'target') {
        $validation_context = 'full';
    }

    $strategy = risk_target_treatment_normalize($post['treatment_strategy'] ?? risk_treatment_get_strategy($internal_id));
    $validate_post = $post;
    if ($scope !== 'full') {
        $validate_post['treatment_strategy'] = $strategy;
    }

    $treatment_check = risk_treatment_validate_by_strategy(
        $strategy,
        $validate_post,
        $display_id,
        $internal_id,
        $mitigation_id,
        $validation_context
    );
    if (!$treatment_check['valid']) {
        set_alert(true, 'bad', implode(' ', $treatment_check['errors']));

        return ['ok' => false, 'error' => 'validation', 'target_post' => [], 'display_id' => $display_id];
    }

    if ($scope === 'controls' || $scope === 'full') {
        $target_planning_post = $post;
        if (!function_exists('ce_target_ce_proposal_block_direct_writes')) {
            require_once realpath(__DIR__ . '/ce_target_ce_proposal.php');
        }
        $target_ce_proposal_workflow = ce_target_ce_proposal_block_direct_writes();
        $unsaved_dirty_target_ce = $target_ce_proposal_workflow
            && ce_target_ce_proposal_post_has_dirty_planned_ce($display_id, $post);
        if ($target_ce_proposal_workflow && !$unsaved_dirty_target_ce) {
            unset($target_planning_post['ce_planned']);
        }
        if (!$target_ce_proposal_workflow && ($scope === 'controls' || !empty($post['ce_planned']))) {
            if (!function_exists('ce_target_planning_validate_commit')) {
                require_once realpath(__DIR__ . '/ce_risk_target_planning.php');
            }
            $commit_gate = ce_target_planning_validate_commit($display_id, $target_planning_post);
            if (empty($commit_gate['allowed'])) {
                $block_msgs = array_filter((array) ($commit_gate['messages'] ?? []), static function ($m) use ($commit_gate) {
                    return in_array($m, (array) ($commit_gate['preview']['validation']['blocked_messages'] ?? []), true);
                });
                if ($block_msgs !== []) {
                    set_alert(true, 'bad', implode(' ', $block_msgs));

                    return ['ok' => false, 'error' => 'commit_gate', 'target_post' => [], 'display_id' => $display_id];
                }
            }
        }
        if (!empty($unsaved_dirty_target_ce)) {
            set_alert(
                true,
                'warning',
                $lang['CeTargetProposalMetaSavedCePending'] ?? 'Target risk details saved. Planned CE changes were not applied — use CE Change Proposals.'
            );
        }
    }

    $buckets = risk_treatment_api_post_buckets();
    $allowed_keys = array_merge($buckets['target'], $buckets['strategy']);
    if ($scope === 'strategy') {
        $allowed_keys = $buckets['strategy'];
    } elseif ($scope === 'target') {
        $allowed_keys = array_merge($buckets['target'], ['treatment_strategy']);
    } elseif ($scope === 'controls') {
        $allowed_keys = $buckets['controls'];
    }

    $target_post = [];
    foreach ($allowed_keys as $k) {
        if (array_key_exists($k, $post)) {
            $target_post[$k] = $post[$k];
        }
    }

    if ($scope === 'full' || $scope === 'strategy' || $scope === 'target') {
        risk_target_treatment_merge_legacy_post($internal_id, $target_post, $post);
        if (function_exists('ownership_apply_team_post_to_payload')) {
            require_once realpath(__DIR__ . '/ce_ownership.php');
            ownership_apply_team_post_to_payload($post, $target_post, CE_OWNERSHIP_LIFECYCLE_TARGET);
        }
    }

    $ce_planned_save = !empty($post['ce_planned']) && is_array($post['ce_planned']);
    if ($scope === 'controls' || $scope === 'full') {
        if (!$mitigation_id) {
            $error = submit_mitigation($display_id, 'Mitigation Planned', $target_post, false, false);
        } else {
            $error = update_mitigation($display_id, $target_post, false);
        }
    } else {
        if (!$mitigation_id) {
            $error = submit_mitigation($display_id, 'Mitigation Planned', $target_post, false, false);
        } else {
            $error = update_mitigation($display_id, $target_post, false);
        }
    }

    if (!function_exists('ce_mitigation_skip_legacy_assessment_writes')) {
        require_once realpath(__DIR__ . '/ce_mitigation_controls_ui.php');
    }
    if (($scope === 'full' || $scope === 'target' || $scope === 'controls') && !ce_mitigation_skip_legacy_assessment_writes()) {
        $assessment_post = $target_post;
        if ($ce_planned_save) {
            unset($assessment_post['target_likelihood'], $assessment_post['target_impact']);
        }
        update_current_target_assessments_for_risk($display_id, $assessment_post);
        recalculate_current_risk_and_residual_risk_new($display_id);
    }

    if ($error == 1 && $internal_id > 0) {
        if ($scope === 'full' || $scope === 'strategy') {
            risk_target_treatment_persist_from_post($internal_id, $post);
        }

        if ($scope === 'full' || $scope === 'target') {
            if (!function_exists('risk_apply_target_li_adjustment_from_post')) {
                require_once realpath(__DIR__ . '/risk_reassessment.php');
            }
            $adjust_result = risk_apply_target_li_adjustment_from_post($internal_id, $post);
            if ($adjust_result !== true) {
                set_alert(true, 'bad', $adjust_result);

                return ['ok' => false, 'error' => $adjust_result, 'target_post' => $target_post, 'display_id' => $display_id];
            }
            risk_target_apply_auto_calculate_flag($internal_id, $post);
        }

        if ($scope === 'full' || $scope === 'strategy') {
            risk_target_treatment_apply_strategy_effects($internal_id, $strategy);
        }
    }

    if ($error == 1 && $internal_id > 0 && function_exists('risk_version_submit_flush_queued_syncs')) {
        require_once realpath(__DIR__ . '/risk_version_submit.php');
        risk_version_submit_flush_queued_syncs();
    }

    return [
        'ok' => ($error == 1),
        'error' => $error,
        'target_post' => $target_post,
        'display_id' => $display_id,
    ];
}

/**
 * Build JSON response payload after successful save.
 *
 * @return array<string, mixed>
 */
function risk_treatment_api_build_response_data(int $display_id, array $target_post): array
{
    $risk = get_risk_by_id($display_id);
    $html = getTabHtml($display_id, 'details');
    $mitigation_percent = isset($target_post['mitigation_percent']) ? (int) $target_post['mitigation_percent'] : 0;

    ob_start();
    view_score_html(
        $display_id,
        $risk[0]['calculated_risk'],
        $mitigation_percent,
        false,
        false,
        $risk[0]['current_risk'] ?? null,
        $risk[0]['residual_risk_new'] ?? null
    );
    $score_wrapper_html = ob_get_contents();
    ob_end_clean();

    return [
        'score_wrapper_html' => $score_wrapper_html,
        'score_explain_html' => view_score_explain_html($display_id),
        'html' => $html,
    ];
}

/**
 * Send strategy-driven API response headers.
 */
function risk_treatment_api_send_headers(): void
{
    if (!headers_sent()) {
        header('X-Strategy-Driven: true');
    }
}

/**
 * Map API save failure to HTTP response.
 */
function risk_treatment_api_respond_save_failure(array $result): void
{
    if (($result['error'] ?? '') === 'permission') {
        risk_treatment_api_send_headers();
        json_response(403, get_alert(true), ['error' => 'Unauthorized strategy change']);

        return;
    }

    json_response(400, get_alert(true), null);
}

function risk_treatment_api_save_strategy(): void
{
    $ctx = risk_treatment_api_resolve_request();
    if ($ctx === null) {
        return;
    }

    $buckets = risk_treatment_api_post_buckets();
    $post = array_merge($_POST, risk_treatment_api_pick_post($_POST, $buckets['strategy']));
    $result = risk_treatment_api_execute_save($ctx, $post, 'strategy');

    if (!$result['ok']) {
        risk_treatment_api_respond_save_failure($result);

        return;
    }

    set_alert(true, 'good', 'Success');
    risk_treatment_api_send_headers();
    json_response(200, get_alert(true), risk_treatment_api_build_response_data($result['display_id'], $result['target_post']));
}

function risk_treatment_api_save_target(): void
{
    $ctx = risk_treatment_api_resolve_request();
    if ($ctx === null) {
        return;
    }

    $buckets = risk_treatment_api_post_buckets();
    $post = array_merge($_POST, risk_treatment_api_pick_post($_POST, array_merge($buckets['target'], ['treatment_strategy'])));
    $result = risk_treatment_api_execute_save($ctx, $post, 'target');

    if (!$result['ok']) {
        risk_treatment_api_respond_save_failure($result);

        return;
    }

    set_alert(true, 'good', 'Success');
    risk_treatment_api_send_headers();
    json_response(200, get_alert(true), risk_treatment_api_build_response_data($result['display_id'], $result['target_post']));
}

function risk_treatment_api_save_controls(): void
{
    $ctx = risk_treatment_api_resolve_request();
    if ($ctx === null) {
        return;
    }

    $internal_id = (int) $ctx['internal_id'];
    $strategy = risk_treatment_get_strategy($internal_id);
    $behavior = risk_treatment_get_behavior($strategy);
    if (!$behavior['allow_controls']) {
        global $lang;
        set_alert(true, 'bad', $lang['TreatmentStrategyBlocksControls'] ?? 'Controls can only be edited when treatment strategy is Mitigate.');
        json_response(400, get_alert(true), null);

        return;
    }

    $buckets = risk_treatment_api_post_buckets();
    $post = array_merge($_POST, risk_treatment_api_pick_post($_POST, $buckets['controls']));
    $post['treatment_strategy'] = $strategy;
    $result = risk_treatment_api_execute_save($ctx, $post, 'controls');

    if (!$result['ok']) {
        risk_treatment_api_respond_save_failure($result);

        return;
    }

    set_alert(true, 'good', 'Success');
    risk_treatment_api_send_headers();
    json_response(200, get_alert(true), risk_treatment_api_build_response_data($result['display_id'], $result['target_post']));
}

function risk_treatment_api_capabilities(): void
{
    global $escaper;

    if (!isset($_GET['risk_id'])) {
        json_response(400, ['status' => 'error', 'message' => 'risk_id required'], null);

        return;
    }

    $display_id = (int) $_GET['risk_id'];
    api_guard_risk_view($display_id);
    $internal_id = risk_parse_input_id($display_id);
    $strategy = risk_treatment_get_strategy($internal_id);
    $caps = risk_treatment_ui_capabilities($strategy);
    $caps['risk_id'] = $display_id;

    json_response(200, get_alert(true), $caps);
}

function risk_treatment_api_metrics(): void
{
    if (!function_exists('api_rbac_is_system_admin') || !api_rbac_is_system_admin()) {
        set_alert(true, 'bad', 'Forbidden');
        json_response(403, get_alert(true), ['error' => 'Forbidden']);

        return;
    }

    risk_treatment_api_send_headers();
    json_response(200, get_alert(true), risk_treatment_metrics_collect());
}
