<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

/** Ungrouped controls share this bucket when grouping mode is active. */
const CE_AGGREGATION_UNGROUPED_KEY = '__ungrouped__';

/**
 * Catalog columns for CE grouping are present.
 */
function ce_aggregation_has_group_columns(): bool
{
    static $cached = null;
    if ($cached !== null) {
        return $cached;
    }
    $cached = function_exists('field_exists_in_table')
        && field_exists_in_table('control_group', 'framework_controls');

    return $cached;
}

/**
 * Grouping is enabled via setting (default on when columns exist).
 */
function ce_aggregation_grouping_enabled(): bool
{
    if (!ce_aggregation_has_group_columns()) {
        return false;
    }
    if (!function_exists('get_setting')) {
        return true;
    }
    $v = get_setting('ce_control_group_aggregation');
    if ($v === null || $v === '') {
        return true;
    }

    return $v === '1' || $v === 'true';
}

/**
 * @param array<string, mixed> $control
 */
function ce_aggregation_control_group_key(array $control): ?string
{
    $g = trim((string) ($control['control_group'] ?? ''));
    if ($g === '') {
        return null;
    }

    return mb_strtolower($g, 'UTF-8');
}

/**
 * @param array<string, mixed> $control
 */
function ce_aggregation_row_fraction(array $control, string $dimension): float
{
    if (!function_exists('ce_de_ce_row_effective_for_scoring')) {
        require_once __DIR__ . '/ce_de_ce_relationship.php';
    }
    $status = isset($control['status']) && (string) $control['status'] === 'planned' ? 'planned' : 'current';
    if (ce_de_ce_relationship_enabled()) {
        return ce_de_ce_row_effective_for_scoring($control, $dimension, $status);
    }

    $key = ($dimension === 'likelihood') ? 'effectiveness_likelihood' : 'effectiveness_impact';
    $ce = isset($control[$key]) ? (float) $control[$key] : 0.0;
    if (function_exists('ce_row_effective_fraction')) {
        return ce_row_effective_fraction($ce, $control);
    }
    $confidence = 1.0;
    if (isset($control['ce_confidence']) && $control['ce_confidence'] !== null && $control['ce_confidence'] !== '') {
        $confidence = max(0.0, min(1.0, (float) $control['ce_confidence']));
    }

    return max(0.0, min(1.0, $ce * $confidence));
}

/**
 * Phase 1 / within-group: CE = 1 - PRODUCT(1 - CE_i).
 *
 * @param array<int, array<string, mixed>> $controls
 */
function ce_aggregation_product_combine(array $controls, string $dimension): float
{
    return (float) ce_aggregation_product_combine_detailed($controls, $dimension)['CE_total'];
}

/**
 * Product combine with safeguard meta (correlation, dampening, cap).
 *
 * @param array<int, array<string, mixed>> $controls
 * @return array{
 *   CE_total: float,
 *   CE_total_raw: float,
 *   CE_total_capped: float,
 *   applied_controls_count: int,
 *   correlation_factor: float,
 *   dampening_applied: bool
 * }
 */
function ce_aggregation_product_combine_detailed(array $controls, string $dimension): array
{
    if (!function_exists('ce_sanitize_ce_i')) {
        require_once __DIR__ . '/ce_scale.php';
    }
    if (!function_exists('ce_aggregate_product_safeguarded')) {
        require_once __DIR__ . '/ce_aggregation_safeguards.php';
    }

    $entries = [];
    foreach ($controls as $control) {
        if (empty($control['control_id']) || (int) $control['control_id'] <= 0) {
            continue;
        }
        $mapped = ce_sanitize_ce_i(ce_aggregation_row_fraction($control, $dimension));
        $entries[] = [
            'control_id' => (int) $control['control_id'],
            'CE_i_input' => $mapped['CE_i_input'],
            'CE_i_normalized' => (float) $mapped['CE_i_normalized'],
        ];
    }

    if ($entries === []) {
        return [
            'CE_total' => 0.0,
            'CE_total_raw' => 0.0,
            'CE_total_capped' => 0.0,
            'applied_controls_count' => 0,
            'correlation_factor' => (float) ce_aggregation_safeguards_config()['CORRELATION_FACTOR'],
            'dampening_applied' => false,
        ];
    }

    $agg = ce_aggregate_product_safeguarded($entries, ['skip_bucket_jump_log' => true]);

    return [
        'CE_total' => (float) $agg['CE_total'],
        'CE_total_raw' => (float) $agg['CE_total_raw'],
        'CE_total_capped' => (float) $agg['CE_total_capped'],
        'applied_controls_count' => (int) $agg['applied_controls_count'],
        'correlation_factor' => (float) $agg['correlation_factor'],
        'dampening_applied' => (bool) $agg['dampening_applied'],
    ];
}

/**
 * At least one linked control has a non-empty control_group.
 *
 * @param array<int, array<string, mixed>> $controls
 */
function ce_aggregation_uses_grouping(array $controls): bool
{
    if (!ce_aggregation_grouping_enabled()) {
        return false;
    }
    foreach ($controls as $control) {
        if (ce_aggregation_control_group_key($control) !== null) {
            return true;
        }
    }

    return false;
}

/**
 * Attach control_group / control_group_weight from framework_controls.
 *
 * @param array<int, array<string, mixed>> $controls
 * @return array<int, array<string, mixed>>
 */
function ce_aggregation_enrich_control_groups(array $controls): array
{
    if ($controls === [] || !ce_aggregation_has_group_columns()) {
        return $controls;
    }

    $ids = [];
    foreach ($controls as $control) {
        $id = (int) ($control['control_id'] ?? 0);
        if ($id > 0) {
            $ids[$id] = true;
        }
    }
    if ($ids === []) {
        return $controls;
    }

    $meta = [];
    $db = db_open();
    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $stmt = $db->prepare(
        "SELECT id, short_name, control_number, control_group, control_group_weight
         FROM framework_controls
         WHERE deleted = 0 AND id IN ({$placeholders})"
    );
    $stmt->execute(array_keys($ids));
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $meta[(int) $row['id']] = $row;
    }
    db_close($db);

    foreach ($controls as &$control) {
        $id = (int) ($control['control_id'] ?? 0);
        if ($id <= 0 || !isset($meta[$id])) {
            continue;
        }
        $control['control_group'] = $meta[$id]['control_group'] ?? null;
        $control['control_group_weight'] = $meta[$id]['control_group_weight'] ?? null;
        if (!isset($control['control_name']) || $control['control_name'] === '') {
            $control['control_name'] = $meta[$id]['short_name'] ?? '';
        }
        if (!isset($control['control_number']) || $control['control_number'] === '') {
            $control['control_number'] = $meta[$id]['control_number'] ?? '';
        }
    }
    unset($control);

    return $controls;
}

/**
 * @param array<int, array<string, mixed>> $controls
 * @return array<string, array{controls: array, label: string, weight: float}>
 */
function ce_aggregation_partition_by_group(array $controls): array
{
    $groups = [];

    foreach ($controls as $control) {
        if (empty($control['control_id']) || (int) $control['control_id'] <= 0) {
            continue;
        }
        $key = ce_aggregation_control_group_key($control) ?? CE_AGGREGATION_UNGROUPED_KEY;
        if (!isset($groups[$key])) {
            $label = $key === CE_AGGREGATION_UNGROUPED_KEY
                ? ($GLOBALS['lang']['CEAggregationUngrouped'] ?? 'Ungrouped')
                : (string) ($control['control_group'] ?? $key);
            $groups[$key] = [
                'controls' => [],
                'label' => trim($label) !== '' ? trim($label) : $key,
                'weight' => 0.0,
            ];
        }
        $groups[$key]['controls'][] = $control;
        $w = isset($control['control_group_weight']) && $control['control_group_weight'] !== null && $control['control_group_weight'] !== ''
            ? (float) $control['control_group_weight']
            : 0.0;
        if ($w > $groups[$key]['weight']) {
            $groups[$key]['weight'] = max(0.0, min(1.0, $w));
        }
    }

    return $groups;
}

/**
 * Normalize group weights to sum to 1; default equal weights when unset.
 *
 * @param array<string, array{controls: array, label: string, weight: float}> $groups
 * @return array<string, float>
 */
function ce_aggregation_normalize_group_weights(array $groups): array
{
    if ($groups === []) {
        return [];
    }

    $raw = [];
    $sum_positive = 0.0;
    $unset_count = 0;

    foreach ($groups as $key => $group) {
        $w = (float) ($group['weight'] ?? 0.0);
        if ($w > 0.0) {
            $raw[$key] = $w;
            $sum_positive += $w;
        } else {
            $unset_count++;
        }
    }

    if ($sum_positive > 0.0) {
        $normalized = [];
        foreach ($groups as $key => $group) {
            $w = (float) ($group['weight'] ?? 0.0);
            if ($w > 0.0) {
                $normalized[$key] = $w / $sum_positive;
            } elseif ($unset_count > 0) {
                $normalized[$key] = 0.0;
            } else {
                $normalized[$key] = 1.0 / count($groups);
            }
        }
        if ($unset_count > 0) {
            $remainder = max(0.0, 1.0 - array_sum($normalized));
            $share = $remainder / $unset_count;
            foreach ($groups as $key => $group) {
                if (($group['weight'] ?? 0.0) <= 0.0) {
                    $normalized[$key] = $share;
                }
            }
        }

        return $normalized;
    }

    $equal = 1.0 / count($groups);
    $normalized = [];
    foreach ($groups as $key => $_group) {
        $normalized[$key] = $equal;
    }

    return $normalized;
}

/**
 * Phase 4: CE_total = SUM(CE_group × weight).
 *
 * @param array<int, array<string, mixed>> $controls
 */
function ce_aggregation_weighted_group_total(array $controls, string $dimension): float
{
    $groups = ce_aggregation_partition_by_group($controls);
    if ($groups === []) {
        return 0.0;
    }

    $weights = ce_aggregation_normalize_group_weights($groups);
    $total = 0.0;

    foreach ($groups as $key => $group) {
        $ce_group = ce_aggregation_product_combine($group['controls'], $dimension);
        $total += $ce_group * ($weights[$key] ?? 0.0);
    }

    return max(0.0, min(1.0, $total));
}

/**
 * Full breakdown for UI and debugging.
 *
 * @param array<int, array<string, mixed>> $controls
 * @return array{
 *   mode: string,
 *   dimension: string,
 *   individual: array<int, array{control_id: int, label: string, group: ?string, ce: float}>,
 *   groups: array<int, array{key: string, label: string, ce: float, weight: float, weighted: float, control_count: int}>,
 *   total: float
 * }
 */
function ce_build_aggregation_breakdown(array $controls, string $dimension): array
{
    $dimension = ($dimension === 'impact') ? 'impact' : 'likelihood';
    $controls = ce_aggregation_enrich_control_groups($controls);

    if (!function_exists('ce_sanitize_ce_i')) {
        require_once __DIR__ . '/ce_scale.php';
    }

    $individual = [];
    foreach ($controls as $control) {
        $cid = (int) ($control['control_id'] ?? 0);
        if ($cid <= 0) {
            continue;
        }
        $label = trim((string) ($control['control_number'] ?? '') . ' ' . (string) ($control['control_name'] ?? ''));
        if ($label === '') {
            $label = '#' . $cid;
        }
        $ce_op = 0.0;
        $de = 0.0;
        $effective = ce_aggregation_row_fraction($control, $dimension);
        $mapped = ce_sanitize_ce_i($effective);
        if (function_exists('ce_de_ce_row_operating_ce')) {
            require_once __DIR__ . '/ce_de_ce_relationship.php';
            $st = isset($control['status']) && (string) $control['status'] === 'planned' ? 'planned' : 'current';
            $ce_op = ce_de_ce_row_operating_ce($control, $dimension);
            $de = ce_de_ce_row_design_de($control, $st);
        }
        $individual[] = [
            'control_id' => $cid,
            'label' => $label,
            'group' => ce_aggregation_control_group_key($control),
            'ce' => (float) $mapped['CE_i_normalized'],
            'operating_ce' => $ce_op,
            'design_de' => $de,
            'effective_ce' => $effective,
            'CE_i_input' => $mapped['CE_i_input'],
            'CE_i_sanitized' => $mapped['CE_i_sanitized'],
            'CE_i_normalized' => $mapped['CE_i_normalized'],
            'CE_i_label' => $mapped['CE_i_label'],
        ];
    }

    if (!ce_aggregation_uses_grouping($controls)) {
        $detailed = ce_aggregation_product_combine_detailed($controls, $dimension);

        return [
            'mode' => 'simple',
            'dimension' => $dimension,
            'individual' => $individual,
            'groups' => [],
            'total' => (float) $detailed['CE_total'],
            'CE_total_raw' => (float) $detailed['CE_total_raw'],
            'CE_total_capped' => (float) $detailed['CE_total_capped'],
            'applied_controls_count' => (int) $detailed['applied_controls_count'],
            'correlation_factor' => (float) $detailed['correlation_factor'],
            'dampening_applied' => (bool) $detailed['dampening_applied'],
        ];
    }

    $groups_meta = ce_aggregation_partition_by_group($controls);
    $weights = ce_aggregation_normalize_group_weights($groups_meta);
    $groups_out = [];
    $total = 0.0;

    foreach ($groups_meta as $key => $group) {
        $ce_group = ce_aggregation_product_combine($group['controls'], $dimension);
        $weight = $weights[$key] ?? 0.0;
        $weighted = $ce_group * $weight;
        $total += $weighted;
        $groups_out[] = [
            'key' => $key,
            'label' => $group['label'],
            'ce' => $ce_group,
            'weight' => $weight,
            'weighted' => $weighted,
            'control_count' => count($group['controls']),
        ];
    }

    return [
        'mode' => 'grouped',
        'dimension' => $dimension,
        'individual' => $individual,
        'groups' => $groups_out,
        'total' => max(0.0, min(1.0, $total)),
    ];
}

/**
 * Single entry point for scoring: simple product or weighted groups.
 *
 * @param array<int, array<string, mixed>> $controls
 */
function ce_compute_aggregate_from_controls_grouped(array $controls, string $dimension): float
{
    $breakdown = ce_build_aggregation_breakdown($controls, $dimension);

    return $breakdown['total'];
}

/**
 * Parse control_group / weight from governance or API input.
 *
 * @return array{control_group: ?string, control_group_weight: ?float}
 */
function ce_control_group_parse_from_input(array $control): array
{
    $group = null;
    if (isset($control['control_group'])) {
        $g = trim((string) $control['control_group']);
        if ($g !== '') {
            $group = mb_substr($g, 0, 64, 'UTF-8');
        }
    }

    $weight = null;
    if (isset($control['control_group_weight']) && $control['control_group_weight'] !== '' && $control['control_group_weight'] !== null) {
        $raw = $control['control_group_weight'];
        if (is_numeric($raw)) {
            $v = (float) $raw;
            if ($v > 1.0) {
                $v = $v / 100.0;
            }
            $weight = max(0.0, min(1.0, $v));
        }
    }

    return ['control_group' => $group, 'control_group_weight' => $weight];
}

/**
 * Persist catalog grouping fields after control create/update.
 */
function ce_control_group_save_catalog(int $control_id, array $control): void
{
    if ($control_id <= 0 || !ce_aggregation_has_group_columns()) {
        return;
    }

    $parsed = ce_control_group_parse_from_input($control);
    $db = db_open();
    $stmt = $db->prepare(
        'UPDATE framework_controls
         SET control_group = :control_group, control_group_weight = :control_group_weight
         WHERE id = :id AND deleted = 0'
    );
    $stmt->bindValue(':control_group', $parsed['control_group']);
    $stmt->bindValue(':control_group_weight', $parsed['control_group_weight']);
    $stmt->bindValue(':id', $control_id, PDO::PARAM_INT);
    $stmt->execute();
    db_close($db);
}
