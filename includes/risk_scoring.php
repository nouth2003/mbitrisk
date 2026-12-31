<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

require_once(realpath(__DIR__ . '/ce_risk_scoring.php'));

/**
 * Whether row has complete current or target assessment (impact + likelihood).
 */
function risk_scoring_has_assessment_pair($impact, $likelihood): bool
{
    return $impact !== null && $impact !== '' && $likelihood !== null && $likelihood !== '';
}

/**
 * Derive stored current_risk and target_risk via CE engine (display scale 1–10).
 *
 * @param array<string,mixed> $row risk_scoring row (optional; may include risk_id as id or from caller)
 * @return array{current_risk:float,target_risk:float,residual_risk_new?:float}
 */
function compute_stored_risk_scores(array $row): array
{
    $internal_id = isset($row['id']) ? (int) $row['id'] : (isset($row['risk_id']) ? (int) $row['risk_id'] : 0);

    if ($internal_id > 0 && function_exists('get_risk_scores')) {
        $scores = get_risk_scores($internal_id, true);
        if ($scores !== false) {
            $current = (float) $scores['current']['score_display'];
            $target = (float) $scores['target']['score_display'];
            $out = [
                'current_risk' => $current,
                'target_risk' => $target,
            ];
            if (ce_target_risk_column() === 'residual_risk_new') {
                $out['residual_risk_new'] = $target;
            }

            return $out;
        }
    }

    $calculated_risk = empty($row['calculated_risk']) ? 0.0 : (float) $row['calculated_risk'];
    $current = $calculated_risk;
    $target = $current;

    $out = [
        'current_risk' => $current,
        'target_risk' => $target,
    ];
    if (ce_target_risk_column() === 'residual_risk_new') {
        $out['residual_risk_new'] = $target;
    }

    return $out;
}
