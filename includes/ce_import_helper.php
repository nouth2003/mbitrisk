<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * CE-based Excel import pipeline helper.
 *
 * Import → Risk → Synthetic CURRENT/TARGET controls → CE pipeline persist.
 *
 * Detection: oce_l / oce_i (or mapped ce_likelihood / ce_impact) present → CE-based.
 * L/I-only rows skip this helper entirely.
 *
 * Synthetic controls use framework_controls.is_implicit=1 and stable control_number
 * keys (SYN-IMPORT-CUR-{risk_id} / SYN-IMPORT-TGT-{risk_id}) for idempotent re-import.
 * Target OCE is stored as RCE status=planned so the CE pipeline does not double-count.
 */

declare(strict_types=1);

const CE_IMPORT_SOURCE = 'excel_import';
const CE_IMPORT_SYN_CURRENT_NAME = '[SYN] Imported Current Control';
const CE_IMPORT_SYN_TARGET_NAME = '[SYN] Imported Target Control';
const CE_IMPORT_SYN_CURRENT_PREFIX = 'SYN-IMPORT-CUR-';
const CE_IMPORT_SYN_TARGET_PREFIX = 'SYN-IMPORT-TGT-';
const CE_IMPORT_CE_MIN = 0.01;
const CE_IMPORT_CE_MAX = 0.99;

/**
 * Feature flag — default ON unless explicitly disabled.
 * Does not hard-require CE UI so Excel CE imports still create synthetic controls.
 */
function ce_import_pipeline_enabled(): bool
{
    $env = getenv('CE_IMPORT_ENABLED');
    if ($env !== false && $env !== '') {
        $normalized = strtolower(trim((string) $env));

        return in_array($normalized, ['1', 'true', 'yes', 'on'], true);
    }

    if (function_exists('get_setting')) {
        $setting = get_setting('ce_import_pipeline_enabled');
        if ($setting !== '' && $setting !== false && $setting !== null) {
            $normalized = strtolower(trim((string) $setting));

            return in_array($normalized, ['1', 'true', 'yes', 'on'], true);
        }
    }

    // Default enabled — CE Excel import must create synthetic controls even when
    // CE UI toggle is off. Set CE_IMPORT_ENABLED=false to disable.
    return true;
}

/**
 * Clamp operational CE fraction to [0.01, 0.99]. Null stays null.
 */
function ce_import_clamp_ce($value): ?float
{
    if ($value === null || $value === '') {
        return null;
    }

    if (!is_numeric($value)) {
        if (!function_exists('ce_normalize_fraction_value')) {
            require_once __DIR__ . '/ce_likelihood_impact.php';
        }
        $parsed = ce_normalize_fraction_value($value);
        if ($parsed === null) {
            return null;
        }
        $value = $parsed;
    } else {
        $value = (float) $value;
        if ($value > 1.0 && $value <= 100.0) {
            $value /= 100.0;
        }
    }

    if (!is_finite((float) $value)) {
        return null;
    }

    return max(CE_IMPORT_CE_MIN, min(CE_IMPORT_CE_MAX, (float) $value));
}

/**
 * Resolve CE import fields from a mapped/enriched row (supports both naming conventions).
 *
 * Strict rules (no silent axis mirroring for validity):
 *  - Current CE is valid only when BOTH oce_l and oce_i resolve to [0.01, 0.99]
 *  - Target CE is optional; if either target axis is present, BOTH must be complete
 *  - Empty / zero values do not count as CE presence
 *  - Scalar ce_current / ce_target still counts as a complete pair (same value on L and I)
 *
 * @param array<string, mixed> $row
 * @return array{
 *   oce_l: ?float,
 *   oce_i: ?float,
 *   target_ce_l: ?float,
 *   target_ce_i: ?float,
 *   ce_detected: bool,
 *   ce_valid: bool,
 *   is_ce_based: bool,
 *   invalid_reason: string|null
 * }
 */
function ce_import_resolve_row_ce(array $row): array
{
    $raw_oce_l = ce_import_first_present($row, [
        'oce_l', 'ce_likelihood', 'ce_el_fraction', 'ce_l', 'ce_current_likelihood',
    ]);
    $raw_oce_i = ce_import_first_present($row, [
        'oce_i', 'ce_impact', 'ce_ei_fraction', 'ce_i', 'ce_current_impact',
    ]);
    $raw_target_l = ce_import_first_present($row, [
        'target_ce_l', 'ce_target_likelihood', 'ce_target_l', 'oce_target_l',
    ]);
    $raw_target_i = ce_import_first_present($row, [
        'target_ce_i', 'ce_target_impact', 'ce_target_i', 'oce_target_i',
    ]);

    $scalar_current = null;
    if ($raw_oce_l === null && $raw_oce_i === null) {
        $scalar_current = ce_import_first_present($row, ['ce_current', 'oce_current']);
        if ($scalar_current !== null) {
            $raw_oce_l = $scalar_current;
            $raw_oce_i = $scalar_current;
        }
    }

    $scalar_target = null;
    if ($raw_target_l === null && $raw_target_i === null) {
        $scalar_target = ce_import_first_present($row, ['ce_target', 'target_ce', 'oce_target']);
        if ($scalar_target !== null) {
            $raw_target_l = $scalar_target;
            $raw_target_i = $scalar_target;
        }
    }

    $oce_l = ce_import_clamp_ce($raw_oce_l);
    $oce_i = ce_import_clamp_ce($raw_oce_i);
    $target_l = ce_import_clamp_ce($raw_target_l);
    $target_i = ce_import_clamp_ce($raw_target_i);

    $current_raw_present = ($raw_oce_l !== null || $raw_oce_i !== null || $scalar_current !== null);
    $target_raw_present = ($raw_target_l !== null || $raw_target_i !== null || $scalar_target !== null);
    $ce_detected = $current_raw_present || $target_raw_present;

    $invalid_reason = null;
    $current_complete = ($oce_l !== null && $oce_i !== null);
    $target_complete = ($target_l !== null && $target_i !== null);
    $target_partial = $target_raw_present && !$target_complete;
    $current_partial = $current_raw_present && !$current_complete;

    if ($current_partial) {
        $invalid_reason = 'partial_current_ce: both oce_l and oce_i are required';
    } elseif ($target_partial) {
        $invalid_reason = 'partial_target_ce: both target_ce_l and target_ce_i are required when either is present';
    } elseif ($target_raw_present && !$current_complete) {
        $invalid_reason = 'target_ce_without_current: oce_l and oce_i are required';
    } elseif ($ce_detected && !$current_complete) {
        $invalid_reason = 'invalid_current_ce_after_clamp';
    }

    $ce_valid = $current_complete && !$target_partial && $invalid_reason === null;

    return [
        'oce_l' => $oce_l,
        'oce_i' => $oce_i,
        'target_ce_l' => $target_complete ? $target_l : null,
        'target_ce_i' => $target_complete ? $target_i : null,
        'ce_detected' => $ce_detected,
        'ce_valid' => $ce_valid,
        // Backward-compatible alias: "CE-based" means valid CE ready for pipeline.
        'is_ce_based' => $ce_valid,
        'invalid_reason' => $invalid_reason,
    ];
}

/**
 * @param array<string, mixed> $row
 * @param array<int, string> $keys
 * @return mixed
 */
function ce_import_first_present(array $row, array $keys)
{
    foreach ($keys as $key) {
        if (!array_key_exists($key, $row)) {
            continue;
        }
        $value = $row[$key];
        if ($value === null || $value === '') {
            continue;
        }
        // Empty / zero must not mis-detect CE presence.
        if (is_numeric($value) && (float) $value == 0.0) {
            continue;
        }
        if (is_string($value) && trim($value) === '') {
            continue;
        }

        return $value;
    }

    return null;
}

/**
 * True when row has fully valid current CE (oce_l AND oce_i after clamp).
 */
function ce_import_is_ce_based_row(array $row): bool
{
    return ce_import_resolve_row_ce($row)['ce_valid'];
}

/**
 * Strict post-normalize CE check: finite numbers in (0, 1].
 * Rejects null, NaN, Inf, and <= 0 (including zero-after-clamp edge cases).
 *
 * @param array<string, mixed> $norm Output of ce_import_normalize_ce_input()
 * @return array{ok: bool, reason: string|null, current: array{l: float, i: float}|null, target: array{l: float, i: float}|null}
 */
function ce_import_assert_normalized_ce(array $norm): array
{
    if (empty($norm['ce_valid']) || empty($norm['ok']) || !is_array($norm['current'] ?? null)) {
        return [
            'ok' => false,
            'reason' => (string) ($norm['invalid_reason'] ?? $norm['warning'] ?? 'invalid_ce_after_normalization'),
            'current' => null,
            'target' => null,
        ];
    }

    $l = $norm['current']['l'] ?? null;
    $i = $norm['current']['i'] ?? null;
    if (!is_numeric($l) || !is_numeric($i)) {
        return ['ok' => false, 'reason' => 'invalid_ce_after_normalization:non_numeric', 'current' => null, 'target' => null];
    }
    $l = (float) $l;
    $i = (float) $i;
    if (!is_finite($l) || !is_finite($i) || $l <= 0.0 || $i <= 0.0 || $l > 1.0 || $i > 1.0) {
        return ['ok' => false, 'reason' => 'invalid_ce_after_normalization:out_of_range', 'current' => null, 'target' => null];
    }

    $target = null;
    if (is_array($norm['target'] ?? null)) {
        $tl = $norm['target']['l'] ?? null;
        $ti = $norm['target']['i'] ?? null;
        if (!is_numeric($tl) || !is_numeric($ti)) {
            return ['ok' => false, 'reason' => 'invalid_ce_after_normalization:target_non_numeric', 'current' => null, 'target' => null];
        }
        $tl = (float) $tl;
        $ti = (float) $ti;
        if (!is_finite($tl) || !is_finite($ti) || $tl <= 0.0 || $ti <= 0.0 || $tl > 1.0 || $ti > 1.0) {
            return ['ok' => false, 'reason' => 'invalid_ce_after_normalization:target_out_of_range', 'current' => null, 'target' => null];
        }
        $target = ['l' => $tl, 'i' => $ti];
    }

    return [
        'ok' => true,
        'reason' => null,
        'current' => ['l' => $l, 'i' => $i],
        'target' => $target,
    ];
}

function ce_import_synthetic_control_number(int $risk_id, string $type): string
{
    $prefix = $type === 'target' ? CE_IMPORT_SYN_TARGET_PREFIX : CE_IMPORT_SYN_CURRENT_PREFIX;

    return $prefix . max(0, $risk_id);
}

/**
 * Excel-import synthetic only (SYN-IMPORT-* / [SYN] Imported*).
 * Does NOT treat legacy is_implicit "Legacy mitigation" as excel-synthetic —
 * those count as existing linked controls and block SYN-IMPORT creation
 * (OCE is upserted onto them instead) to avoid CE double-counting.
 */
function ce_import_is_synthetic_control_row(array $control): bool
{
    if (!empty($control['is_synthetic'])) {
        return true;
    }

    $number = (string) ($control['control_number'] ?? '');
    if ($number !== '' && (
        str_starts_with($number, CE_IMPORT_SYN_CURRENT_PREFIX)
        || str_starts_with($number, CE_IMPORT_SYN_TARGET_PREFIX)
    )) {
        return true;
    }

    $name = (string) ($control['short_name'] ?? $control['control_name'] ?? '');
    if (str_starts_with($name, '[SYN] Imported')) {
        return true;
    }

    return false;
}

function ce_import_is_synthetic_control_id(int $control_id): bool
{
    if ($control_id <= 0 || !function_exists('table_exists') || !table_exists('framework_controls')) {
        return false;
    }

    $db = db_open();
    $stmt = $db->prepare(
        'SELECT id, short_name, control_number
         FROM framework_controls
         WHERE id = :id AND deleted = 0
         LIMIT 1'
    );
    $stmt->bindValue(':id', $control_id, PDO::PARAM_INT);
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
    db_close($db);

    return $row !== [] && ce_import_is_synthetic_control_row($row);
}

/**
 * True when the risk already has at least one linked control that is NOT an
 * excel-import synthetic. Includes real framework controls and legacy implicits.
 * In that case we must NOT create SYN-IMPORT-* controls (prevents CE double-count).
 */
function ce_has_real_controls(int $risk_id): bool
{
    if ($risk_id <= 0) {
        return false;
    }

    if (!function_exists('ce_import_linked_control_ids')) {
        require_once __DIR__ . '/ce_implicit_controls.php';
    }

    foreach (ce_import_linked_control_ids($risk_id) as $control_id) {
        if (!ce_import_is_synthetic_control_id((int) $control_id)) {
            return true;
        }
    }

    return false;
}

/**
 * True when synthetic excel-import CURRENT and/or TARGET controls exist for the risk.
 */
function ce_has_synthetic_controls(int $risk_id): bool
{
    return ce_import_find_synthetic_control($risk_id, 'current') > 0
        || ce_import_find_synthetic_control($risk_id, 'target') > 0;
}

/**
 * Locate an existing synthetic import control by type (idempotent key).
 */
function ce_import_find_synthetic_control(int $risk_id, string $type): int
{
    if ($risk_id <= 0 || !function_exists('table_exists') || !table_exists('framework_controls')) {
        return 0;
    }

    $control_number = ce_import_synthetic_control_number($risk_id, $type);
    $name = $type === 'target' ? CE_IMPORT_SYN_TARGET_NAME : CE_IMPORT_SYN_CURRENT_NAME;
    $short_name = $name . ' #' . $risk_id;

    $db = db_open();
    $stmt = $db->prepare(
        'SELECT id FROM framework_controls
         WHERE deleted = 0
           AND (control_number = :control_number OR short_name = :short_name)
         ORDER BY id ASC
         LIMIT 1'
    );
    $stmt->bindValue(':control_number', $control_number, PDO::PARAM_STR);
    $stmt->bindValue(':short_name', $short_name, PDO::PARAM_STR);
    $stmt->execute();
    $id = (int) ($stmt->fetchColumn() ?: 0);
    db_close($db);

    if ($id > 0) {
        return $id;
    }

    // Also match synthetic controls already linked to this risk (legacy / partial).
    if (!function_exists('ce_import_linked_control_ids')) {
        require_once __DIR__ . '/ce_implicit_controls.php';
    }
    $linked = ce_import_linked_control_ids($risk_id);
    if ($linked === []) {
        return 0;
    }

    $prefix = $type === 'target' ? CE_IMPORT_SYN_TARGET_PREFIX : CE_IMPORT_SYN_CURRENT_PREFIX;
    $db = db_open();
    $placeholders = implode(',', array_fill(0, count($linked), '?'));
    $sql = "SELECT id, short_name, control_number
            FROM framework_controls
            WHERE deleted = 0 AND id IN ({$placeholders})";
    $stmt = $db->prepare($sql);
    foreach (array_values($linked) as $i => $cid) {
        $stmt->bindValue($i + 1, (int) $cid, PDO::PARAM_INT);
    }
    $stmt->execute();
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $number = (string) ($row['control_number'] ?? '');
        $short = (string) ($row['short_name'] ?? '');
        if (str_starts_with($number, $prefix) || str_starts_with($short, $name)) {
            $id = (int) $row['id'];
            break;
        }
    }
    db_close($db);

    return $id;
}

/**
 * @return array{current: int, target: int}
 */
function ce_create_synthetic_controls(
    int $risk_id,
    ?float $oce_l,
    ?float $oce_i,
    ?float $target_l,
    ?float $target_i,
    int $user_id = 0
): array {
    $created = ['current' => 0, 'target' => 0];

    if ($risk_id <= 0) {
        return $created;
    }

    if (!function_exists('ce_import_ensure_mitigation')) {
        require_once __DIR__ . '/ce_implicit_controls.php';
    }

    $mitigation_id = ce_import_ensure_mitigation($risk_id, $user_id);
    if ($mitigation_id <= 0) {
        ce_import_log('ce_create_synthetic_controls: no mitigation for risk_id=' . $risk_id);

        return $created;
    }

    if ($oce_l !== null || $oce_i !== null) {
        $current_id = ce_import_upsert_synthetic_control(
            $risk_id,
            $mitigation_id,
            'current',
            $oce_l ?? CE_IMPORT_CE_MIN,
            $oce_i ?? CE_IMPORT_CE_MIN,
            $user_id
        );
        $created['current'] = $current_id;

        // Persist target CE on current map so backfill can recover planned RCE later.
        if ($current_id > 0 && ($target_l !== null || $target_i !== null)
            && function_exists('ce_import_record_implicit_map')
        ) {
            ce_import_record_implicit_map(
                $risk_id,
                $current_id,
                $oce_l ?? CE_IMPORT_CE_MIN,
                $oce_i ?? CE_IMPORT_CE_MIN,
                'excel_import_synthetic',
                [
                    'source' => CE_IMPORT_SOURCE,
                    'type' => 'current',
                    'is_synthetic' => 1,
                    'rce_status' => 'current',
                    'oce_l' => $oce_l ?? CE_IMPORT_CE_MIN,
                    'oce_i' => $oce_i ?? CE_IMPORT_CE_MIN,
                    'target_ce_l' => $target_l ?? CE_IMPORT_CE_MIN,
                    'target_ce_i' => $target_i ?? CE_IMPORT_CE_MIN,
                ]
            );
        }
    }

    if ($target_l !== null || $target_i !== null) {
        $target_id = ce_import_upsert_synthetic_control(
            $risk_id,
            $mitigation_id,
            'target',
            $target_l ?? CE_IMPORT_CE_MIN,
            $target_i ?? CE_IMPORT_CE_MIN,
            $user_id
        );
        $created['target'] = $target_id;
    }

    return $created;
}

/**
 * Update CE values on existing synthetic controls (keep control IDs).
 *
 * @return array{current: int, target: int}
 */
function ce_update_synthetic_controls(
    int $risk_id,
    ?float $oce_l,
    ?float $oce_i,
    ?float $target_l,
    ?float $target_i,
    int $user_id = 0
): array {
    // Upsert path is idempotent — create missing sides, update existing.
    return ce_create_synthetic_controls($risk_id, $oce_l, $oce_i, $target_l, $target_i, $user_id);
}

/**
 * Create or update one synthetic control + RCE row.
 *
 * Invariant: returns control_id > 0 only when OCE was successfully written to
 * risk_control_effectiveness. Upsert failure → CRITICAL log + return 0.
 */
function ce_import_upsert_synthetic_control(
    int $risk_id,
    int $mitigation_id,
    string $type,
    float $ce_l,
    float $ce_i,
    int $user_id = 0
): int {
    $ce_l = ce_import_clamp_ce($ce_l) ?? CE_IMPORT_CE_MIN;
    $ce_i = ce_import_clamp_ce($ce_i) ?? CE_IMPORT_CE_MIN;

    $control_id = ce_import_find_synthetic_control($risk_id, $type);
    if ($control_id <= 0) {
        $control_id = ce_import_insert_synthetic_control($risk_id, $type);
    }

    if ($control_id <= 0) {
        return 0;
    }

    if (!function_exists('ce_implicit_link_to_mitigation')) {
        require_once __DIR__ . '/ce_implicit_controls.php';
    }
    ce_implicit_link_to_mitigation($mitigation_id, $control_id);

    if (!function_exists('ce_upsert_control_effectiveness')) {
        require_once __DIR__ . '/ce_risk_scoring.php';
    }
    if (!function_exists('ce_scale_level_from_percent')) {
        require_once __DIR__ . '/ce_scale.php';
    }
    if (!function_exists('CE_SOURCE_MANUAL_PERCENT')) {
        require_once __DIR__ . '/ce_design_operating.php';
    }
    if (!function_exists('ce_change_control_with_context')) {
        require_once __DIR__ . '/ce_change_control.php';
    }

    $rce_status = $type === 'target' ? 'planned' : 'current';

    // GOV-CM-01: Never overwrite CM-managed RCE rows during import (even with bypass_lifecycle=true)
    if (function_exists('ce_rce_is_cm_managed')) {
        $chkDb = db_open();
        $cmOwned = ce_rce_is_cm_managed($chkDb, $risk_id, $control_id, $rce_status, false);
        db_close($chkDb);
        if ($cmOwned) {
            error_log("[GOV-CM-01] Skipped import upsert on CM-managed RCE (risk_id={$risk_id}, control_id={$control_id}, status={$rce_status})");
            return 0;
        }
    }
    $source = defined('CE_SOURCE_MANUAL_PERCENT') ? CE_SOURCE_MANUAL_PERCENT : 'manual_percent';
    $level_l = ce_scale_level_from_percent($ce_l);
    $level_i = ce_scale_level_from_percent($ce_i);
    $seen = [];
    $upsert_ok = false;
    $gate_err = null;

    ce_change_control_with_context([
        'risk_id' => $risk_id,
        'control_id' => $control_id,
        'source' => defined('CE_CHANGE_SOURCE_IMPORT') ? CE_CHANGE_SOURCE_IMPORT : 'import',
        'user_id' => $user_id,
        'bypass_enforcement' => true,
        'bypass_lifecycle' => true,
        'context' => $type === 'target' ? 'target' : 'current',
    ], static function () use (
        $risk_id,
        $control_id,
        $ce_l,
        $ce_i,
        $rce_status,
        $level_l,
        $level_i,
        $source,
        &$seen,
        &$upsert_ok
    ): void {
        // preserve_exact_percent=true: keep import fractions (0.49/0.35) not snapped levels.
        $upsert_ok = ce_upsert_control_effectiveness(
            $risk_id,
            $control_id,
            $ce_l,
            $ce_i,
            $rce_status,
            $seen,
            (int) $level_l,
            (int) $level_i,
            $source,
            $source,
            $source,
            null,
            null,
            null,
            null,
            null,
            null,
            null,
            null,
            true
        );
    });

    if (function_exists('ce_change_control_get_last_error')) {
        $gate_err = ce_change_control_get_last_error();
    }

    if (!$upsert_ok) {
        error_log(sprintf(
            '[CE IMPORT CRITICAL] RCE upsert failed risk_id=%d control_id=%d type=%s'
            . ' oce_l=%.4f oce_i=%.4f status=%s gate_err=%s — returning 0 (not applied)',
            $risk_id,
            $control_id,
            $type,
            $ce_l,
            $ce_i,
            $rce_status,
            $gate_err !== null ? json_encode($gate_err, JSON_UNESCAPED_UNICODE) : 'null'
        ));
        ce_import_log(sprintf(
            'CRITICAL upsert failed risk_id=%d control_id=%d type=%s oce_l=%.4f oce_i=%.4f',
            $risk_id,
            $control_id,
            $type,
            $ce_l,
            $ce_i
        ));

        return 0;
    }

    // Verify row actually exists (defense against silent no-op).
    if (!ce_import_rce_row_exists($risk_id, $control_id, $rce_status)) {
        error_log(sprintf(
            '[CE IMPORT CRITICAL] RCE missing after upsert=true risk_id=%d control_id=%d status=%s'
            . ' oce_l=%.4f oce_i=%.4f — returning 0',
            $risk_id,
            $control_id,
            $rce_status,
            $ce_l,
            $ce_i
        ));

        return 0;
    }

    if (function_exists('ce_import_record_implicit_map')) {
        ce_import_record_implicit_map(
            $risk_id,
            $control_id,
            $ce_l,
            $ce_i,
            'excel_import_synthetic',
            [
                'source' => CE_IMPORT_SOURCE,
                'type' => $type,
                'is_synthetic' => 1,
                'rce_status' => $rce_status,
            ]
        );
    }

    ce_import_log(sprintf(
        'ce_import_upsert_synthetic_control OK risk_id=%d type=%s control_id=%d ce_l=%.4f ce_i=%.4f rce=1',
        $risk_id,
        $type,
        $control_id,
        $ce_l,
        $ce_i
    ));

    return $control_id;
}

/**
 * True when an RCE row exists for risk/control/status with positive effectiveness.
 */
function ce_import_rce_row_exists(int $risk_id, int $control_id, string $status = 'current'): bool
{
    if ($risk_id <= 0 || $control_id <= 0 || !function_exists('table_exists')
        || !table_exists('risk_control_effectiveness')
    ) {
        return false;
    }

    $status = ($status === 'planned' || $status === 'target') ? 'planned' : 'current';
    $db = db_open();
    $stmt = $db->prepare(
        'SELECT effectiveness_likelihood, effectiveness_impact
         FROM risk_control_effectiveness
         WHERE risk_id = :risk_id AND control_id = :control_id AND status = :status
         LIMIT 1'
    );
    $stmt->bindValue(':risk_id', $risk_id, PDO::PARAM_INT);
    $stmt->bindValue(':control_id', $control_id, PDO::PARAM_INT);
    $stmt->bindValue(':status', $status, PDO::PARAM_STR);
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    db_close($db);

    if (!$row) {
        return false;
    }

    return (float) ($row['effectiveness_likelihood'] ?? 0) > 0.0
        && (float) ($row['effectiveness_impact'] ?? 0) > 0.0;
}

/**
 * Count current-status RCE rows with positive L and I for a risk.
 */
function ce_import_count_current_rce(int $risk_id): int
{
    if ($risk_id <= 0 || !function_exists('table_exists') || !table_exists('risk_control_effectiveness')) {
        return 0;
    }

    $db = db_open();
    $stmt = $db->prepare(
        'SELECT COUNT(*) FROM risk_control_effectiveness
         WHERE risk_id = :risk_id AND status = \'current\'
           AND control_id > 0
           AND effectiveness_likelihood > 0 AND effectiveness_impact > 0'
    );
    $stmt->bindValue(':risk_id', $risk_id, PDO::PARAM_INT);
    $stmt->execute();
    $count = (int) $stmt->fetchColumn();
    db_close($db);

    return $count;
}

/**
 * Post-CE-import invariant: ce_valid ⇒ current RCE exists with positive OCE.
 *
 * @return array{ok: bool, rce_count: int, reason: string|null}
 */
function ce_import_assert_rce_invariant(int $risk_id): array
{
    $count = ce_import_count_current_rce($risk_id);
    if ($count < 1) {
        return [
            'ok' => false,
            'rce_count' => $count,
            'reason' => 'missing_current_rce',
        ];
    }

    return ['ok' => true, 'rce_count' => $count, 'reason' => null];
}

function ce_import_insert_synthetic_control(int $risk_id, string $type): int
{
    if ($risk_id <= 0 || !function_exists('table_exists') || !table_exists('framework_controls')) {
        return 0;
    }

    $is_target = ($type === 'target');
    $base_name = $is_target ? CE_IMPORT_SYN_TARGET_NAME : CE_IMPORT_SYN_CURRENT_NAME;
    $short_name = $base_name . ' #' . $risk_id;
    $control_number = ce_import_synthetic_control_number($risk_id, $type);
    $description = sprintf(
        "Synthetic %s control created by Excel CE import (source=%s). Replace with real controls when available.",
        $is_target ? 'TARGET' : 'CURRENT',
        CE_IMPORT_SOURCE
    );

    $has_implicit = function_exists('field_exists_in_table')
        && field_exists_in_table('is_implicit', 'framework_controls');
    $has_de = function_exists('field_exists_in_table')
        && field_exists_in_table('ce_design_percent', 'framework_controls');
    $has_split_de = function_exists('ce_design_has_split_de_columns') && ce_design_has_split_de_columns();

    $db = db_open();

    if ($has_split_de && $has_implicit) {
        $stmt = $db->prepare("
            INSERT INTO framework_controls
                (short_name, long_name, description, control_number, control_status,
                 ce_design_percent, de_l, de_i, is_implicit)
            VALUES
                (:short_name, :long_name, :description, :control_number, 1,
                 1, 100, 100, 1)
        ");
    } elseif ($has_de && $has_implicit) {
        $stmt = $db->prepare("
            INSERT INTO framework_controls
                (short_name, long_name, description, control_number, control_status,
                 ce_design_percent, is_implicit)
            VALUES
                (:short_name, :long_name, :description, :control_number, 1, 1, 1)
        ");
    } elseif ($has_implicit) {
        $stmt = $db->prepare("
            INSERT INTO framework_controls
                (short_name, long_name, description, control_number, control_status, is_implicit)
            VALUES
                (:short_name, :long_name, :description, :control_number, 1, 1)
        ");
    } else {
        $stmt = $db->prepare("
            INSERT INTO framework_controls
                (short_name, long_name, description, control_number, control_status)
            VALUES
                (:short_name, :long_name, :description, :control_number, 1)
        ");
    }

    $stmt->bindValue(':short_name', $short_name, PDO::PARAM_STR);
    $stmt->bindValue(':long_name', $short_name, PDO::PARAM_STR);
    $stmt->bindValue(':description', $description, PDO::PARAM_STR);
    $stmt->bindValue(':control_number', $control_number, PDO::PARAM_STR);

    try {
        $stmt->execute();
        $control_id = (int) $db->lastInsertId();
    } catch (Throwable $e) {
        // Race / unique: re-find by stable key.
        ce_import_log('ce_import_insert_synthetic_control insert failed: ' . $e->getMessage());
        db_close($db);

        return ce_import_find_synthetic_control($risk_id, $type);
    }

    if ($control_id > 0 && function_exists('ce_implicit_control_type_id') && table_exists('framework_control_type_mappings')) {
        require_once __DIR__ . '/ce_implicit_controls.php';
        $type_id = ce_implicit_control_type_id();
        $map = $db->prepare(
            'INSERT IGNORE INTO framework_control_type_mappings (control_id, control_type_id)
             VALUES (:control_id, :type_id)'
        );
        $map->bindValue(':control_id', $control_id, PDO::PARAM_INT);
        $map->bindValue(':type_id', $type_id, PDO::PARAM_INT);
        $map->execute();
    }

    db_close($db);

    return $control_id;
}

/**
 * Load linked OCE rows and run the unified CE pipeline + score persist.
 *
 * @return array<string, mixed>
 */
function ce_import_compute_ce_pipeline(int $risk_id): array
{
    if ($risk_id <= 0) {
        return ['ok' => false, 'error' => 'invalid_risk_id'];
    }

    $display_id = function_exists('risk_get_display_id')
        ? risk_get_display_id($risk_id)
        : (function_exists('get_display_risk_id') ? get_display_risk_id($risk_id) : $risk_id);

    require_once __DIR__ . '/ce_risk_scoring.php';

    if (function_exists('risk_scoring_is_v2') && risk_scoring_is_v2($risk_id)
        && function_exists('persist_risk_scores_v2')
    ) {
        require_once __DIR__ . '/ce_risk_scoring_v2.php';
        $ok = (bool) persist_risk_scores_v2($display_id);
        ce_import_log('ce_import_compute_ce_pipeline: persist_risk_scores_v2 risk_id=' . $risk_id . ' ok=' . ($ok ? '1' : '0'));

        return ['ok' => $ok, 'engine' => 'v2', 'risk_id' => $risk_id];
    }

    // Synchronous persist — never use deferred persist_risk_scores_from_ce queue during import.
    if (function_exists('persist_risk_scores_from_ce_impl')) {
        $ok = (bool) persist_risk_scores_from_ce_impl($display_id);
        ce_import_log('ce_import_compute_ce_pipeline: persist_risk_scores_from_ce_impl risk_id=' . $risk_id . ' ok=' . ($ok ? '1' : '0'));

        return ['ok' => $ok, 'engine' => 'ce_impl', 'risk_id' => $risk_id];
    }

    if (function_exists('persist_risk_scores_from_ce')) {
        $ok = (bool) persist_risk_scores_from_ce($display_id);
        ce_import_log('ce_import_compute_ce_pipeline: FALLBACK persist_risk_scores_from_ce risk_id=' . $risk_id . ' ok=' . ($ok ? '1' : '0'));

        return ['ok' => $ok, 'engine' => 'ce', 'risk_id' => $risk_id];
    }

    // Fallback: pure pipeline math for diagnostics when persist helpers missing.
    if (!function_exists('compute_ce_pipeline')) {
        require_once __DIR__ . '/ce_pipeline.php';
    }

    $controls = ce_import_load_pipeline_controls($risk_id, 'current');
    $result = compute_ce_pipeline([
        'controls' => $controls,
        'stage' => defined('CE_PIPELINE_STAGE_CURRENT') ? CE_PIPELINE_STAGE_CURRENT : 'current',
        'dimension' => 'both',
    ]);
    $result['ok'] = true;
    $result['engine'] = 'pipeline_only';
    $result['risk_id'] = $risk_id;

    return $result;
}

/**
 * Alias matching the prompt's compute_ce_pipeline($risk_id) call site.
 *
 * @return array<string, mixed>
 */
function compute_ce_pipeline_for_risk(int $risk_id): array
{
    return ce_import_compute_ce_pipeline($risk_id);
}

/**
 * @return array<int, array<string, mixed>>
 */
function ce_import_load_pipeline_controls(int $risk_id, string $stage = 'current'): array
{
    if ($risk_id <= 0 || !function_exists('table_exists') || !table_exists('risk_control_effectiveness')) {
        return [];
    }

    $status = $stage === 'target' || $stage === 'planned' ? 'planned' : 'current';
    $db = db_open();
    $stmt = $db->prepare(
        "SELECT control_id,
                effectiveness_likelihood AS CE_L,
                effectiveness_impact AS CE_I,
                status
         FROM risk_control_effectiveness
         WHERE risk_id = :risk_id AND status = :status AND control_id > 0"
    );
    $stmt->bindValue(':risk_id', $risk_id, PDO::PARAM_INT);
    $stmt->bindValue(':status', $status, PDO::PARAM_STR);
    $stmt->execute();
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    db_close($db);

    $out = [];
    foreach ($rows as $row) {
        $out[] = [
            'control_id' => (int) ($row['control_id'] ?? 0),
            'CE_L' => (float) ($row['CE_L'] ?? 0),
            'CE_I' => (float) ($row['CE_I'] ?? 0),
            'status' => (string) ($row['status'] ?? $status),
        ];
    }

    return $out;
}

/**
 * Normalize CE import fields to canonical structure.
 *
 * @param array<string, mixed> $row
 * @return array{
 *   current: array{l: float, i: float}|null,
 *   target: array{l: float, i: float}|null,
 *   is_ce_based: bool,
 *   ce_detected: bool,
 *   ce_valid: bool,
 *   ok: bool,
 *   warning: string|null,
 *   invalid_reason: string|null,
 *   oce_l: ?float,
 *   oce_i: ?float,
 *   target_ce_l: ?float,
 *   target_ce_i: ?float
 * }
 */
function ce_import_normalize_ce_input(array $row): array
{
    $resolved = ce_import_resolve_row_ce($row);
    $warning = $resolved['invalid_reason'];
    $current = null;
    $target = null;

    if ($resolved['ce_valid'] && $resolved['oce_l'] !== null && $resolved['oce_i'] !== null) {
        $current = [
            'l' => (float) $resolved['oce_l'],
            'i' => (float) $resolved['oce_i'],
        ];
    }
    if ($resolved['ce_valid']
        && $resolved['target_ce_l'] !== null
        && $resolved['target_ce_i'] !== null
    ) {
        $target = [
            'l' => (float) $resolved['target_ce_l'],
            'i' => (float) $resolved['target_ce_i'],
        ];
    }

    if ($resolved['ce_detected'] && !$resolved['ce_valid'] && $warning === null) {
        $warning = 'CE fields detected but failed strict validation (oce_l AND oce_i required)';
    }

    ce_import_log('normalizeCeInput ' . json_encode([
        'ce_detected' => $resolved['ce_detected'],
        'ce_valid' => $resolved['ce_valid'],
        'is_ce_based' => $resolved['is_ce_based'],
        'current' => $current,
        'target' => $target,
        'warning' => $warning,
    ]));

    return [
        'current' => $current,
        'target' => $target,
        'is_ce_based' => $resolved['ce_valid'],
        'ce_detected' => $resolved['ce_detected'],
        'ce_valid' => $resolved['ce_valid'],
        'ok' => $resolved['ce_valid'],
        'warning' => $warning,
        'invalid_reason' => $resolved['invalid_reason'],
        'oce_l' => $resolved['oce_l'],
        'oce_i' => $resolved['oce_i'],
        'target_ce_l' => $resolved['target_ce_l'],
        'target_ce_i' => $resolved['target_ce_i'],
    ];
}

/**
 * Post-process hook after risk create/update during CE-based import.
 *
 * @param array<string, mixed> $row
 * @return array{
 *   handled: bool,
 *   skipped?: string,
 *   created?: array{current: int, target: int},
 *   pipeline?: array<string, mixed>
 * }
 */
function ce_import_post_process(int $risk_id, array $row, int $user_id = 0): array
{
    if ($risk_id <= 0) {
        return ['handled' => false, 'skipped' => 'invalid_risk_id'];
    }

    if (!ce_import_pipeline_enabled()) {
        ce_import_log('ce_import_post_process skipped: pipeline disabled risk_id=' . $risk_id);

        return ['handled' => false, 'skipped' => 'disabled'];
    }

    $norm = ce_import_normalize_ce_input($row);
    if (!$norm['is_ce_based']) {
        ce_import_log('ce_import_post_process skipped: L/I-based row risk_id=' . $risk_id);

        return ['handled' => false, 'skipped' => 'not_ce_based'];
    }
    if (empty($norm['ok']) || $norm['current'] === null) {
        ce_import_log('ce_import_post_process skipped: normalize failed risk_id=' . $risk_id . ' warn=' . ($norm['warning'] ?? ''));

        return ['handled' => false, 'skipped' => 'normalize_failed'];
    }

    $oce_l = (float) $norm['current']['l'];
    $oce_i = (float) $norm['current']['i'];
    $target_l = $norm['target']['l'] ?? null;
    $target_i = $norm['target']['i'] ?? null;

    // Skip synthetic creation when real controls exist — leave ImportService to upsert OCE.
    if (ce_has_real_controls($risk_id)) {
        ce_import_log('ce_import_post_process skipped: real controls present risk_id=' . $risk_id);

        return ['handled' => false, 'skipped' => 'real_controls'];
    }

    if (ce_has_synthetic_controls($risk_id)) {
        $ids = ce_update_synthetic_controls($risk_id, $oce_l, $oce_i, $target_l, $target_i, $user_id);
        ce_import_log('ce_import_post_process updated synthetic controls risk_id=' . $risk_id . ' ids=' . json_encode($ids));
    } else {
        $ids = ce_create_synthetic_controls($risk_id, $oce_l, $oce_i, $target_l, $target_i, $user_id);
        ce_import_log('ce_import_post_process created synthetic controls risk_id=' . $risk_id . ' ids=' . json_encode($ids));
    }

    if (($ids['current'] ?? 0) <= 0 && ($ids['target'] ?? 0) <= 0) {
        return ['handled' => false, 'skipped' => 'create_failed', 'created' => $ids];
    }

    // Current OCE is mandatory for CE-based scoring. Target-only SYN without current RCE is invalid.
    if (($ids['current'] ?? 0) <= 0) {
        ce_import_log('ce_import_post_process failed: current RCE/control upsert returned 0 risk_id=' . $risk_id);

        return ['handled' => false, 'skipped' => 'current_rce_upsert_failed', 'created' => $ids];
    }

    $rce_assert = ce_import_assert_rce_invariant($risk_id);
    if (empty($rce_assert['ok'])) {
        ce_import_log(sprintf(
            'ce_import_post_process INVARIANT FAIL risk_id=%d reason=%s rce_count=%d',
            $risk_id,
            (string) ($rce_assert['reason'] ?? 'missing_rce'),
            (int) ($rce_assert['rce_count'] ?? 0)
        ));

        return [
            'handled' => false,
            'skipped' => 'rce_invariant_failed',
            'created' => $ids,
            'rce_count' => (int) ($rce_assert['rce_count'] ?? 0),
        ];
    }

    $pipeline = ce_import_compute_ce_pipeline($risk_id);

    return [
        'handled' => true,
        'created' => $ids,
        'pipeline' => $pipeline,
        'ce' => $norm,
        'rce_count' => (int) ($rce_assert['rce_count'] ?? 0),
        'rce_inserted' => true,
    ];
}

function ce_import_log(string $message): void
{
    if (function_exists('write_debug_log')) {
        write_debug_log('[ce_import] ' . $message);
    }
    error_log('[ce_import] ' . $message);
}
