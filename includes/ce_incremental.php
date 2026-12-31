<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

/**
 * O(1) CE aggregation via stored survival products: CE = 1 − Π(1 − OCEᵢ).
 *
 * Lifecycle mode uses OCE-only per-control fractions (no DE leakage).
 * Full recompute remains as fallback for edge cases and drift repair.
 */

require_once realpath(__DIR__ . '/risk_id_helper.php');

const CE_INCREMENTAL_EPS = 1e-9;
const CE_INCREMENTAL_DRIFT_EPS = 0.0001;

function ce_incremental_schema_ready(): bool
{
    return function_exists('field_exists_in_table')
        && field_exists_in_table('product_l', 'risk_scoring')
        && field_exists_in_table('product_i', 'risk_scoring')
        && field_exists_in_table('control_count', 'risk_scoring');
}

function ce_incremental_enabled(): bool
{
    if (!function_exists('control_lifecycle_enabled')) {
        $path = realpath(__DIR__ . '/control_lifecycle.php');
        if ($path !== false) {
            require_once $path;
        }
    }

    if (!function_exists('control_lifecycle_enabled') || !control_lifecycle_enabled()) {
        return false;
    }

    if (!ce_incremental_schema_ready()) {
        return false;
    }

    if (!empty($GLOBALS['ce_incremental_force'])) {
        return true;
    }

    if (function_exists('get_setting')) {
        $flag = get_setting('ce_incremental_product_enabled', '__missing__');
        if ($flag === '__missing__' || $flag === false || $flag === '' || $flag === '0') {
            return false;
        }
    }

    return true;
}

function ce_incremental_safe_divide(float $a, float $b): float
{
    if (abs($b) < CE_INCREMENTAL_EPS) {
        return 1.0;
    }

    return $a / $b;
}

function ce_incremental_clamp_product(float $product): float
{
    return max(0.0, min(1.0, $product));
}

function ce_incremental_clamp_oce(?float $value): float
{
    if ($value === null) {
        return 0.0;
    }

    return max(0.0, min(1.0, $value));
}

/**
 * @return array<string, mixed>|null
 */
function ce_get_scoring_row(int $internal_risk_id): ?array
{
    if ($internal_risk_id <= 0 || !function_exists('table_exists') || !table_exists('risk_scoring')) {
        return null;
    }

    $select = 'id, CLASSIC_likelihood, CLASSIC_impact, current_risk, current_likelihood, current_impact';
    if (ce_incremental_schema_ready()) {
        $select .= ', product_l, product_i, control_count';
    }
    if (function_exists('field_exists_in_table') && field_exists_in_table('manual_override_current', 'risk_scoring')) {
        $select .= ', manual_override_current';
    }

    $db = db_open();
    $stmt = $db->prepare("SELECT {$select} FROM risk_scoring WHERE id = :id LIMIT 1");
    $stmt->bindValue(':id', $internal_risk_id, PDO::PARAM_INT);
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    db_close($db);

    return $row ?: null;
}

/**
 * @param array<string, mixed> $fields
 */
function ce_update_scoring_row(int $internal_risk_id, array $fields): bool
{
    if ($internal_risk_id <= 0 || $fields === []) {
        return false;
    }

    $allowed = [
        'product_l', 'product_i', 'control_count', 'current_risk',
        'current_likelihood', 'current_impact',
    ];
    $sets = [];
    $params = [':id' => $internal_risk_id];

    foreach ($fields as $key => $value) {
        if (!in_array($key, $allowed, true)) {
            continue;
        }
        if (!ce_incremental_schema_ready() && in_array($key, ['product_l', 'product_i', 'control_count'], true)) {
            continue;
        }
        $param = ':' . $key;
        $sets[] = "{$key} = {$param}";
        $params[$param] = $value;
    }

    if ($sets === []) {
        return false;
    }

    $db = db_open();
    $stmt = $db->prepare('UPDATE risk_scoring SET ' . implode(', ', $sets) . ' WHERE id = :id');
    foreach ($params as $key => $value) {
        $stmt->bindValue($key, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
    }
    $ok = $stmt->execute();
    db_close($db);

    return (bool) $ok;
}

/**
 * Effective per-control axis fraction (lifecycle OCE-only path).
 *
 * @param array<string, mixed> $row
 */
function ce_incremental_row_axis_fraction(array $row, string $dimension): float
{
    if (!function_exists('ce_row_axis_aggregate_fraction')) {
        require_once realpath(__DIR__ . '/ce_risk_scoring.php');
    }

    return (float) ce_row_axis_aggregate_fraction($row, $dimension);
}

/**
 * Full product-model CE from current control rows.
 *
 * @return array{product_l: float, product_i: float, ce_l: float, ce_i: float, control_count: int}
 */
function ce_compute_full(int $internal_risk_id): array
{
    if (!function_exists('ce_load_control_effectiveness')) {
        require_once realpath(__DIR__ . '/ce_risk_scoring.php');
    }

    $controls = ce_load_control_effectiveness($internal_risk_id);
    $current = (array) ($controls['current'] ?? []);

    $product_l = 1.0;
    $product_i = 1.0;
    $count = 0;

    foreach ($current as $row) {
        if (empty($row['control_id']) || (int) $row['control_id'] <= 0) {
            continue;
        }
        $ce_l = ce_incremental_row_axis_fraction($row, 'likelihood');
        $ce_i = ce_incremental_row_axis_fraction($row, 'impact');
        $product_l *= (1.0 - $ce_l);
        $product_i *= (1.0 - $ce_i);
        $count++;
    }

    $product_l = ce_incremental_clamp_product($product_l);
    $product_i = ce_incremental_clamp_product($product_i);

    return [
        'product_l' => $product_l,
        'product_i' => $product_i,
        'ce_l' => 1.0 - $product_l,
        'ce_i' => 1.0 - $product_i,
        'control_count' => $count,
    ];
}

function ce_incremental_should_fallback(?float $old_l, ?float $old_i): bool
{
    foreach ([$old_l, $old_i] as $old) {
        if ($old !== null && $old >= 1.0 - CE_INCREMENTAL_EPS) {
            return true;
        }
    }

    return false;
}

function ce_incremental_detect_drift(int $risk_id, bool $internal_id = false, float $epsilon = CE_INCREMENTAL_DRIFT_EPS): bool
{
    $internal = $internal_id ? $risk_id : get_internal_risk_id($risk_id);
    if ($internal <= 0 || !ce_incremental_schema_ready()) {
        return false;
    }

    $full = ce_compute_full($internal);
    $row = ce_get_scoring_row($internal);
    if ($row === null) {
        return false;
    }

    $stored_ce_l = 1.0 - (float) ($row['product_l'] ?? 1.0);
    $stored_ce_i = 1.0 - (float) ($row['product_i'] ?? 1.0);

    return abs($full['ce_l'] - $stored_ce_l) > $epsilon
        || abs($full['ce_i'] - $stored_ce_i) > $epsilon
        || (int) ($row['control_count'] ?? 0) !== (int) $full['control_count'];
}

/**
 * Persist current leg scores from aggregate CE without iterating all controls.
 */
function ce_incremental_persist_scores(int $internal_risk_id, float $ce_l, float $ce_i): bool
{
    if ($internal_risk_id <= 0) {
        return false;
    }

    if (!function_exists('ce_build_leg')) {
        require_once realpath(__DIR__ . '/ce_risk_scoring.php');
    }

    $row = ce_get_scoring_row($internal_risk_id);
    if ($row === null) {
        return false;
    }

    if (!empty($row['manual_override_current'])) {
        return true;
    }

    $classic_l = max(1, (int) ($row['CLASSIC_likelihood'] ?? 1));
    $classic_i = max(1, (int) ($row['CLASSIC_impact'] ?? 1));
    $ce_l = max(0.0, min(1.0, $ce_l));
    $ce_i = max(0.0, min(1.0, $ce_i));

    $use_norm = function_exists('ce_normalized_linear_enabled') && ce_normalized_linear_enabled();
    if ($use_norm && function_exists('ce_norm_build_leg')) {
        $current = ce_norm_build_leg($classic_l, $classic_i, $ce_l, $ce_i, true);
    } else {
        $current = ce_build_leg($classic_l, $classic_i, $ce_l, $ce_i, true);
    }

    $fields = [
        'current_risk' => (float) $current['score'],
        'current_likelihood' => (int) $current['L'],
        'current_impact' => (int) $current['I'],
    ];

    if (!ce_update_scoring_row($internal_risk_id, $fields)) {
        return false;
    }

    if (function_exists('add_current_risk_scoring_history')) {
        add_current_risk_scoring_history($internal_risk_id, (float) $current['score']);
    }

    return true;
}

function ce_incremental_queue_version_sync(int $internal_risk_id, string $reason = 'CE incremental update'): void
{
    if ($internal_risk_id <= 0) {
        return;
    }

    if (function_exists('risk_version_submit_in_scoring_contract') && risk_version_submit_in_scoring_contract()) {
        return;
    }

    if (!function_exists('risk_versions_schema_ready') || !risk_versions_schema_ready()) {
        return;
    }

    if (!function_exists('risk_version_submit_after_ce_change')) {
        require_once realpath(__DIR__ . '/risk_version_submit.php');
    }

    if (!function_exists('risk_version_submit_register_shutdown_flush')) {
        require_once realpath(__DIR__ . '/risk_version_submit.php');
    }
    risk_version_submit_register_shutdown_flush();

    $uid = isset($_SESSION['uid']) ? (int) $_SESSION['uid'] : 0;
    risk_version_submit_after_ce_change($internal_risk_id, $uid, $reason);
}

function ce_incremental_note_clean(int $internal_risk_id): void
{
    if (!function_exists('ce_clear_dirty')) {
        require_once realpath(__DIR__ . '/ce_engine.php');
    }
    if (function_exists('ce_clear_dirty')) {
        ce_clear_dirty($internal_risk_id, true);
    } elseif (function_exists('risk_version_submit_note_ce_flushed')) {
        if (!function_exists('risk_version_submit_note_ce_flushed')) {
            require_once realpath(__DIR__ . '/risk_version_submit.php');
        }
        risk_version_submit_note_ce_flushed($internal_risk_id);
    }
}

/**
 * Rebuild product state and scores from all current controls (O(n) fallback).
 */
function ce_full_recompute(int $risk_id, bool $internal_id = false): bool
{
    $internal = $internal_id ? $risk_id : get_internal_risk_id($risk_id);
    if ($internal <= 0) {
        return false;
    }

    if (!ce_incremental_schema_ready()) {
        if (!function_exists('ce_recalculate_risk')) {
            require_once realpath(__DIR__ . '/ce_engine.php');
        }

        return ce_recalculate_risk($internal, true);
    }

    $full = ce_compute_full($internal);

    $ok = ce_update_scoring_row($internal, [
        'product_l' => $full['product_l'],
        'product_i' => $full['product_i'],
        'control_count' => $full['control_count'],
    ]);

    if (!$ok) {
        return false;
    }

    if (!ce_incremental_persist_scores($internal, $full['ce_l'], $full['ce_i'])) {
        return false;
    }

    ce_incremental_note_clean($internal);

    return true;
}

/**
 * O(1) product update for one control mutation on the current axis.
 *
 * Pass null old values when adding; pass new 0,0 when removing.
 *
 * @param int $risk_id Internal risk id
 */
function ce_incremental_update(
    int $risk_id,
    ?float $old_l,
    ?float $old_i,
    ?float $new_l,
    ?float $new_i,
    array $options = []
): bool {
    $internal = $risk_id;
    if ($internal <= 0) {
        return false;
    }

    $status = (string) ($options['status'] ?? 'current');
    if ($status !== 'current') {
        return ce_full_recompute($internal, true);
    }

    if (!ce_incremental_enabled()) {
        if (!function_exists('persist_risk_scores_from_ce')) {
            require_once realpath(__DIR__ . '/ce_risk_scoring.php');
        }
        $display = function_exists('get_display_risk_id') ? (int) get_display_risk_id($internal) : $internal;

        return persist_risk_scores_from_ce($display > 0 ? $display : $internal);
    }

    if (ce_incremental_should_fallback($old_l, $old_i)) {
        return ce_full_recompute($internal, true);
    }

    $row = ce_get_scoring_row($internal);
    if ($row === null) {
        return ce_full_recompute($internal, true);
    }

    $old_l = $old_l !== null ? ce_incremental_clamp_oce($old_l) : null;
    $old_i = $old_i !== null ? ce_incremental_clamp_oce($old_i) : null;
    $new_l = ce_incremental_clamp_oce($new_l);
    $new_i = ce_incremental_clamp_oce($new_i);

    $p_l = (float) ($row['product_l'] ?? 1.0);
    $p_i = (float) ($row['product_i'] ?? 1.0);
    $count = (int) ($row['control_count'] ?? 0);

    $divide_fallback = false;

    if ($old_l !== null) {
        $denom = 1.0 - $old_l;
        if (abs($denom) < CE_INCREMENTAL_EPS) {
            $divide_fallback = true;
        } else {
            $p_l = ce_incremental_safe_divide($p_l, $denom);
            if (abs($denom) < CE_INCREMENTAL_EPS && abs($p_l - 1.0) < CE_INCREMENTAL_EPS) {
                $divide_fallback = true;
            }
        }
    }
    if ($old_i !== null) {
        $denom = 1.0 - $old_i;
        if (abs($denom) < CE_INCREMENTAL_EPS) {
            $divide_fallback = true;
        } else {
            $p_i = ce_incremental_safe_divide($p_i, $denom);
        }
    }

    if ($divide_fallback) {
        return ce_full_recompute($internal, true);
    }

    $p_l *= (1.0 - $new_l);
    $p_i *= (1.0 - $new_i);
    $p_l = ce_incremental_clamp_product($p_l);
    $p_i = ce_incremental_clamp_product($p_i);

    if ($old_l === null && $old_i === null) {
        $count++;
    } elseif ($new_l <= CE_INCREMENTAL_EPS && $new_i <= CE_INCREMENTAL_EPS && ($old_l !== null || $old_i !== null)) {
        $count = max(0, $count - 1);
    }

    $ce_l = 1.0 - $p_l;
    $ce_i = 1.0 - $p_i;

    if (!ce_update_scoring_row($internal, [
        'product_l' => $p_l,
        'product_i' => $p_i,
        'control_count' => $count,
    ])) {
        return ce_full_recompute($internal, true);
    }

    if (!ce_incremental_persist_scores($internal, $ce_l, $ce_i)) {
        return ce_full_recompute($internal, true);
    }

    if (ce_incremental_detect_drift($internal, true)) {
        error_log("[CE incremental] drift detected for risk {$internal}, running full recompute");
        return ce_full_recompute($internal, true);
    }

    ce_incremental_note_clean($internal);
    ce_incremental_queue_version_sync($internal, 'CE incremental O(1) update');

    return true;
}

/**
 * Resolve any remaining dirty flag via full recompute (wrapper fallback).
 */
function ce_incremental_resolve_dirty(int $internal_risk_id): bool
{
    if ($internal_risk_id <= 0) {
        return false;
    }

    if (!function_exists('ce_is_dirty')) {
        require_once realpath(__DIR__ . '/ce_engine.php');
    }

    if (!ce_is_dirty($internal_risk_id, true)) {
        return false;
    }

    if (ce_incremental_enabled()) {
        return ce_full_recompute($internal_risk_id, true);
    }

    if (!function_exists('ce_recompute_if_dirty')) {
        require_once realpath(__DIR__ . '/ce_engine.php');
    }

    return ce_recompute_if_dirty($internal_risk_id, true);
}

/**
 * @return array<string, mixed>|null
 */
function ce_incremental_get_rce_oce(int $internal_risk_id, int $control_id, string $status = 'current'): ?array
{
    if ($internal_risk_id <= 0 || $control_id <= 0 || !function_exists('table_exists') || !table_exists('risk_control_effectiveness')) {
        return null;
    }

    $status = ($status === 'planned') ? 'planned' : 'current';
    $db = db_open();
    $stmt = $db->prepare(
        'SELECT effectiveness_likelihood, effectiveness_impact
         FROM risk_control_effectiveness
         WHERE risk_id = :rid AND control_id = :cid AND status = :status
         LIMIT 1'
    );
    $stmt->bindValue(':rid', $internal_risk_id, PDO::PARAM_INT);
    $stmt->bindValue(':cid', $control_id, PDO::PARAM_INT);
    $stmt->bindValue(':status', $status, PDO::PARAM_STR);
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    db_close($db);

    return $row ?: null;
}
