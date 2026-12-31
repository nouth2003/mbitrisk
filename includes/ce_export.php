<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

require_once __DIR__ . '/ce_scale.php';
require_once __DIR__ . '/ce_risk_scoring.php';

/**
 * Export helpers for Control Effectiveness columns.
 */
function ce_export_format_setting(): string
{
    return ce_scale_export_format();
}

/**
 * Build CE export columns for one control row.
 *
 * @param array<string, mixed> $row DB row with effectiveness_* and optional ce_level_*
 * @param string|null $format percent|level|label (null = setting)
 * @return array{ce_l: string, ce_i: string}
 */
function ce_export_format_control_row(array $row, ?string $format = null): array
{
    $format = $format ?? ce_export_format_setting();
    $el = (float) ($row['effectiveness_likelihood'] ?? 0);
    $ei = (float) ($row['effectiveness_impact'] ?? 0);
    $ll = isset($row['ce_level_l']) ? (int) $row['ce_level_l'] : null;
    $li = isset($row['ce_level_i']) ? (int) $row['ce_level_i'] : null;

    return [
        'ce_l' => ce_scale_format_for_export($el, $ll, $format),
        'ce_i' => ce_scale_format_for_export($ei, $li, $format),
    ];
}

/**
 * Aggregate CE export strings for a risk (all current controls, comma-separated).
 *
 * @return array{ce_likelihood: string, ce_impact: string, control_count: int}
 */
function ce_export_risk_summary(int $display_risk_id, ?string $format = null): array
{
    $internal = get_internal_risk_id($display_risk_id);
    if ($internal <= 0) {
        return ['ce_likelihood' => '', 'ce_impact' => '', 'control_count' => 0];
    }

    $loaded = ce_load_control_effectiveness($internal);
    $rows = $loaded['current'] ?? [];
    if ($rows === []) {
        return ['ce_likelihood' => '', 'ce_impact' => '', 'control_count' => 0];
    }

    $parts_l = [];
    $parts_i = [];
    foreach ($rows as $row) {
        $formatted = ce_export_format_control_row($row, $format);
        $cid = (int) ($row['control_id'] ?? 0);
        $prefix = $cid > 0 ? ($cid . ':') : '';
        $parts_l[] = $prefix . $formatted['ce_l'];
        $parts_i[] = $prefix . $formatted['ce_i'];
    }

    return [
        'ce_likelihood' => implode('; ', $parts_l),
        'ce_impact' => implode('; ', $parts_i),
        'control_count' => count($rows),
    ];
}
