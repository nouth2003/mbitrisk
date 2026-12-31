<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

require_once __DIR__ . '/ce_portfolio_optimization_engine.php';
require_once __DIR__ . '/ce_optimization_ui.php';

const CE_PORTFOLIO_API_MAX_RISKS = 100;
const CE_PORTFOLIO_API_MAX_CANDIDATES_PER_RISK = 200;

/**
 * Build one risk payload for portfolio optimization (DB-backed).
 *
 * @return array<string, mixed>|null
 */
function ce_portfolio_api_build_risk_row(int $risk_display_id, float $risk_weight = 1.0, float $asset_weight = 1.0): ?array
{
    if (!function_exists('ce_profiler_start')) {
        require_once realpath(__DIR__ . '/ce_profiler.php');
    }
    ce_profiler_start('ce_portfolio_api_build_risk_row', CE_PROFILER_TAG_PORTFOLIO, ['risk_id' => $risk_display_id]);
    try {
    if ($risk_display_id <= 0 || !check_risk_access_permission($risk_display_id)) {
        return null;
    }

    if (!function_exists('ce_event_portfolio_load_base')) {
        require_once __DIR__ . '/ce_event_state_cache.php';
    }
    $base = ce_event_portfolio_load_base($risk_display_id);
    if ($base === false) {
        if (!function_exists('ce_analysis_load_base')) {
            require_once __DIR__ . '/ce_analysis.php';
        }
        $base = ce_analysis_load_base($risk_display_id);
    }
    if ($base === false) {
        return null;
    }

    $mitigation = get_mitigation_by_id($risk_display_id);
    $mitigation_controls = is_array($mitigation) ? ($mitigation[0]['mitigation_controls'] ?? '') : '';
    $mitigation_id = 0;
    if (is_array($mitigation) && isset($mitigation[0])) {
        $mitigation_id = (int) ($mitigation[0]['mitigation_id'] ?? $mitigation[0]['id'] ?? 0);
    }

    $candidates = ce_optimization_build_candidates($risk_display_id, $mitigation_controls, $mitigation_id);
    $inherent_score = 0.0;
    if (!empty($base['baseline']['inherent']['score'])) {
        $inherent_score = (float) $base['baseline']['inherent']['score'];
    } elseif (!ce_event_pipeline_skip_portfolio_scoring()) {
        $scores = get_risk_scores($risk_display_id);
        $inherent_score = $scores !== false ? (float) ($scores['inherent']['score'] ?? 0) : 0.0;
    }

    return [
        'risk_id' => $risk_display_id,
        'current_controls' => $base['current_controls'],
        'candidate_controls' => $candidates,
        'risk_weight' => max(0.0, $risk_weight),
        'asset_weight' => max(0.0, $asset_weight),
        'inherent_risk_score' => $inherent_score,
    ];
    } finally {
        ce_profiler_end('ce_portfolio_api_build_risk_row');
    }
}

/**
 * Normalize control_id for API output (preserve ISO strings).
 *
 * @param mixed $control_id
 * @return int|string
 */
function ce_portfolio_api_preserve_control_id($control_id)
{
    if (is_string($control_id) && trim($control_id) !== '') {
        return trim($control_id);
    }

    return (int) $control_id;
}

/**
 * Ensure portfolio result preserves ISO control_id values in output.
 *
 * @param array<string, mixed> $result
 * @return array<string, mixed>
 */
function ce_portfolio_api_format_response(array $result): array
{
    if (isset($result['selected_controls']) && is_array($result['selected_controls'])) {
        foreach ($result['selected_controls'] as $i => $row) {
            if (!is_array($row)) {
                continue;
            }
            $result['selected_controls'][$i]['control_id'] = ce_portfolio_api_preserve_control_id($row['control_id'] ?? 0);
        }
    }
    if (isset($result['excluded_controls']) && is_array($result['excluded_controls'])) {
        foreach ($result['excluded_controls'] as $i => $row) {
            if (!is_array($row)) {
                continue;
            }
            $result['excluded_controls'][$i]['control_id'] = ce_portfolio_api_preserve_control_id($row['control_id'] ?? 0);
        }
    }

    $result['meta']['mode'] = (string) ($result['mode'] ?? 'global_greedy');

    return $result;
}

/**
 * Validate request payload (budget, mode, risks) without CE UI guard — for unit tests and reuse.
 *
 * @return array{ok: true, params: array<string, mixed>}|array{ok: false, error: string, http: int}
 */
function ce_portfolio_api_validate_payload(array $body): array
{
    $budget = isset($body['budget']) ? (float) $body['budget'] : 0.0;
    if ($budget <= 0 || !is_finite($budget)) {
        return ['ok' => false, 'error' => 'invalid_budget', 'http' => 400];
    }

    $mode = strtolower((string) ($body['allocation_mode'] ?? 'global_greedy'));
    if (!in_array($mode, ['global_greedy', 'priority_first', 'risk_balanced', 'beam'], true)) {
        return ['ok' => false, 'error' => 'invalid_allocation_mode', 'http' => 400];
    }

    $constraints = is_array($body['constraints'] ?? null) ? $body['constraints'] : [];
    if (isset($constraints['max_controls_per_risk']) && (int) $constraints['max_controls_per_risk'] < 1) {
        return ['ok' => false, 'error' => 'invalid_max_controls_per_risk', 'http' => 400];
    }

    $params = [
        'budget' => $budget,
        'constraints' => $constraints,
        'allocation_mode' => $mode,
        'explain' => !empty($body['explain']),
        'metric' => (string) ($body['metric'] ?? 'combined'),
        'allow_degrading' => !empty($body['allow_degrading']),
    ];

    $risks_inline = is_array($body['risks'] ?? null) ? $body['risks'] : [];
    $risk_ids = is_array($body['risk_ids'] ?? null) ? $body['risk_ids'] : [];

    if ($risks_inline !== []) {
        if (count($risks_inline) > CE_PORTFOLIO_API_MAX_RISKS) {
            return ['ok' => false, 'error' => 'too_many_risks', 'http' => 400];
        }

        $normalized = [];
        foreach ($risks_inline as $idx => $risk_row) {
            if (!is_array($risk_row)) {
                return ['ok' => false, 'error' => 'malformed_risk_row', 'http' => 400, 'index' => $idx];
            }
            $rid = (int) ($risk_row['risk_id'] ?? 0);
            if ($rid <= 0) {
                return ['ok' => false, 'error' => 'invalid_risk_id', 'http' => 400, 'index' => $idx];
            }
            if (!check_risk_access_permission($rid)) {
                return ['ok' => false, 'error' => 'access_denied', 'http' => 403, 'risk_id' => $rid];
            }
            if (!isset($risk_row['current_controls']) || !is_array($risk_row['current_controls'])) {
                return ['ok' => false, 'error' => 'missing_current_controls', 'http' => 400, 'risk_id' => $rid];
            }
            if (!isset($risk_row['candidate_controls']) || !is_array($risk_row['candidate_controls'])) {
                return ['ok' => false, 'error' => 'missing_candidate_controls', 'http' => 400, 'risk_id' => $rid];
            }
            if (count($risk_row['candidate_controls']) > CE_PORTFOLIO_API_MAX_CANDIDATES_PER_RISK) {
                return ['ok' => false, 'error' => 'too_many_candidates', 'http' => 400, 'risk_id' => $rid];
            }

            foreach ($risk_row['candidate_controls'] as $cand) {
                if (!is_array($cand)) {
                    return ['ok' => false, 'error' => 'malformed_candidate', 'http' => 400, 'risk_id' => $rid];
                }
                $cid = $cand['control_id'] ?? null;
                if ($cid === null || $cid === '' || $cid === 0) {
                    return ['ok' => false, 'error' => 'invalid_control_id', 'http' => 400, 'risk_id' => $rid];
                }
            }

            $normalized[] = $risk_row;
        }

        if ($normalized === []) {
            return ['ok' => false, 'error' => 'no_risks', 'http' => 400];
        }

        $params['risks'] = $normalized;

        return ['ok' => true, 'params' => $params];
    }

    if ($risk_ids !== []) {
        if (count($risk_ids) > CE_PORTFOLIO_API_MAX_RISKS) {
            return ['ok' => false, 'error' => 'too_many_risks', 'http' => 400];
        }
        $built = [];
        foreach ($risk_ids as $rid) {
            $rid = (int) $rid;
            if ($rid <= 0) {
                continue;
            }
            $row = ce_portfolio_api_build_risk_row($rid);
            if ($row === null) {
                return ['ok' => false, 'error' => 'access_denied', 'http' => 403, 'risk_id' => $rid];
            }
            if ($row['candidate_controls'] === []) {
                continue;
            }
            $built[] = $row;
        }
        if ($built === []) {
            return ['ok' => false, 'error' => 'no_candidates', 'http' => 400];
        }
        $params['risks'] = $built;

        return ['ok' => true, 'params' => $params];
    }

    $risk_specs = is_array($body['risk_specs'] ?? null) ? $body['risk_specs'] : [];
    if ($risk_specs === []) {
        return ['ok' => false, 'error' => 'missing_risks', 'http' => 400];
    }

    $params['risk_specs'] = $risk_specs;

    return ['ok' => true, 'params' => $params, 'use_for_risks_loader' => true];
}

/**
 * Validate request body before engine execution.
 *
 * @return array{ok: true, params: array<string, mixed>}|array{ok: false, error: string, http: int}
 */
function ce_portfolio_api_validate_request(array $body): array
{
    if (!ce_ui_is_active()) {
        return ['ok' => false, 'error' => 'ce_not_active', 'http' => 400];
    }

    return ce_portfolio_api_validate_payload($body);
}

/**
 * Execute validated portfolio optimization request.
 *
 * @param array<string, mixed> $params
 * @return array<string, mixed>
 */
function ce_portfolio_api_execute(array $params): array
{
    if (!empty($params['risk_specs'])) {
        $specs = (array) $params['risk_specs'];
        unset($params['risk_specs']);
        $result = ce_optimize_portfolio_for_risks($specs, $params);
    } else {
        $result = ce_optimize_portfolio_controls($params);
    }

    if (isset($result['error'])) {
        return $result;
    }

    return ce_portfolio_api_format_response($result);
}

/**
 * P6.1b hook payload (read-only) for future target planning import.
 *
 * @param array<string, mixed> $portfolio
 * @return array<int, array<string, mixed>>
 */
function ce_portfolio_api_target_planning_hook(array $portfolio): array
{
    $hook = [];
    foreach ((array) ($portfolio['selected_controls'] ?? []) as $row) {
        if (!is_array($row)) {
            continue;
        }
        $hook[] = [
            'risk_id' => (int) ($row['risk_id'] ?? 0),
            'control_id' => ce_portfolio_api_preserve_control_id($row['control_id'] ?? 0),
            'cost' => (float) ($row['cost'] ?? 0),
            'global_delta_ce' => (float) ($row['global_delta_ce'] ?? 0),
            'per_risk_impacts' => (array) ($row['per_risk_impacts'] ?? []),
            'action' => 'suggest_target_planning',
        ];
    }

    return $hook;
}
