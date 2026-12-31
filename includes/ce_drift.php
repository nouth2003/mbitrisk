<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

require_once realpath(__DIR__ . '/functions_control_maturity.php');

/**
 * Drift threshold as fraction (0–1). Default 15 percentage points.
 */
function ce_drift_threshold(): float
{
    if (function_exists('get_setting')) {
        $raw = get_setting('ce_drift_threshold');
        if ($raw !== '' && is_numeric($raw)) {
            $value = (float) $raw;

            return max(0.0, min(1.0, $value));
        }
    }

    return 0.15;
}

/**
 * Detect per-control drift: stored CE_current vs catalog control_maturity (split L/I).
 *
 * Only persisted current rows are evaluated (virtual maturity rows have no drift).
 *
 * @return array{
 *   threshold: float,
 *   has_drift: bool,
 *   items: array<int, array<string, mixed>>
 * }
 */
function ce_detect_maturity_drift(int $internal_risk_id): array
{
    $empty = [
        'threshold' => ce_drift_threshold(),
        'has_drift' => false,
        'items' => [],
    ];

    if ($internal_risk_id <= 0) {
        return $empty;
    }

    if (!function_exists('ce_autofill_is_active')) {
        require_once realpath(__DIR__ . '/ce_autofill.php');
    }
    if (!function_exists('ce_autofill_is_active') || !ce_autofill_is_active()) {
        return $empty;
    }

    $threshold = ce_drift_threshold();
    $control_ids = ce_autofill_get_control_ids_for_risk($internal_risk_id);
    if ($control_ids === []) {
        return $empty;
    }

    $items = [];

    foreach ($control_ids as $control_id) {
        $control_id = (int) $control_id;
        if ($control_id <= 0) {
            continue;
        }

        $existing = ce_autofill_get_existing_row($internal_risk_id, $control_id, 'current');
        if ($existing === null) {
            continue;
        }

        $expected = get_default_ce_li_from_control($control_id, 'current');
        $actual_el = (float) ($existing['effectiveness_likelihood'] ?? 0);
        $actual_ei = (float) ($existing['effectiveness_impact'] ?? 0);
        $expected_el = (float) ($expected['el'] ?? 0);
        $expected_ei = (float) ($expected['ei'] ?? 0);

        $drift_l = abs($actual_el - $expected_el);
        $drift_i = abs($actual_ei - $expected_ei);
        $max_drift = max($drift_l, $drift_i);

        if ($max_drift <= $threshold) {
            continue;
        }

        $source = (string) ($existing['ce_source'] ?? '');
        $reason = ($source === 'manual') ? 'manual_vs_maturity' : 'maturity_stale';

        $control = get_framework_control_by_id($control_id);

        $items[$control_id] = [
            'control_id' => $control_id,
            'control_number' => (string) ($control['control_number'] ?? ''),
            'control_name' => (string) ($control['short_name'] ?? ($control['control_number'] ?? '')),
            'actual_el' => $actual_el,
            'actual_ei' => $actual_ei,
            'expected_el' => $expected_el,
            'expected_ei' => $expected_ei,
            'drift_l' => $drift_l,
            'drift_i' => $drift_i,
            'max_drift' => $max_drift,
            'ce_source' => $source,
            'reason' => $reason,
        ];
    }

    return [
        'threshold' => $threshold,
        'has_drift' => $items !== [],
        'items' => $items,
    ];
}

/**
 * @return array<int, array<string, mixed>>
 */
function ce_drift_map_by_control_id(int $internal_risk_id): array
{
    $report = ce_detect_maturity_drift($internal_risk_id);

    return $report['items'];
}

/**
 * @return int[]
 */
function ce_get_internal_risk_ids_for_control(int $control_id): array
{
    if ($control_id <= 0) {
        return [];
    }

    $db = db_open();
    $stmt = $db->prepare("
        SELECT DISTINCT m.risk_id
        FROM mitigations m
        INNER JOIN mitigation_to_controls mtc ON mtc.mitigation_id = m.id
        WHERE mtc.control_id = :control_id
        ORDER BY m.risk_id ASC
    ");
    $stmt->bindValue(':control_id', $control_id, PDO::PARAM_INT);
    $stmt->execute();
    $ids = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    db_close($db);

    return array_values(array_filter($ids, static function (int $id): bool {
        return $id > 0;
    }));
}

/**
 * Promote catalog control_maturity to desired_maturity (control lifecycle).
 *
 * @return array{ok:bool, reason?:string, previous?:int, desired?:int, control_number?:string, short_name?:string}
 */
function ce_promote_control_maturity_to_target(int $control_id): array
{
    $control = get_framework_control_by_id($control_id);
    if ($control === []) {
        return ['ok' => false, 'reason' => 'not_found'];
    }

    $desired = (int) ($control['desired_maturity'] ?? 0);
    $previous = (int) ($control['control_maturity'] ?? 0);

    if ($desired <= 0) {
        return ['ok' => false, 'reason' => 'no_target', 'previous' => $previous, 'desired' => $desired];
    }

    if ($previous === $desired) {
        return ['ok' => false, 'reason' => 'already_at_target', 'previous' => $previous, 'desired' => $desired];
    }

    $db = db_open();
    $stmt = $db->prepare("
        UPDATE framework_controls
        SET control_maturity = :desired
        WHERE id = :id AND deleted = 0
    ");
    $stmt->bindValue(':desired', $desired, PDO::PARAM_INT);
    $stmt->bindValue(':id', $control_id, PDO::PARAM_INT);
    $stmt->execute();
    $updated = $stmt->rowCount() > 0;
    db_close($db);

    if (!$updated) {
        return ['ok' => false, 'reason' => 'update_failed', 'previous' => $previous, 'desired' => $desired];
    }

    return [
        'ok' => true,
        'previous' => $previous,
        'desired' => $desired,
        'control_number' => (string) ($control['control_number'] ?? ''),
        'short_name' => (string) ($control['short_name'] ?? ''),
    ];
}

/**
 * Recompute CE_current from catalog maturity for all risks linked to a control.
 * Skips rows where ce_source = manual.
 *
 * @return array{ce_updated:int, ce_skipped_manual:int, risk_ids:int[]}
 */
function ce_recompute_current_ce_for_control(int $control_id): array
{
    $result = [
        'ce_updated' => 0,
        'ce_skipped_manual' => 0,
        'risk_ids' => [],
    ];

    if ($control_id <= 0) {
        return $result;
    }

    if (!function_exists('ce_autofill_update_from_maturity')) {
        require_once realpath(__DIR__ . '/ce_autofill.php');
    }

    foreach (ce_get_internal_risk_ids_for_control($control_id) as $internal_risk_id) {
        $existing = ce_autofill_get_existing_row($internal_risk_id, $control_id, 'current');
        if ($existing !== null && ce_autofill_has_source_columns()) {
            $source = (string) ($existing['ce_source'] ?? '');
            if ($source === 'manual') {
                $result['ce_skipped_manual']++;
                if (function_exists('persist_risk_scores_from_ce')) {
                    persist_risk_scores_from_ce(get_display_risk_id($internal_risk_id));
                }
                $result['risk_ids'][] = $internal_risk_id;
                continue;
            }
        }

        if (ce_autofill_update_from_maturity($internal_risk_id, $control_id, 'current')) {
            $result['ce_updated']++;
        }

        if (function_exists('persist_risk_scores_from_ce')) {
            persist_risk_scores_from_ce(get_display_risk_id($internal_risk_id));
        }
        $result['risk_ids'][] = $internal_risk_id;
    }

    return $result;
}

function ce_apply_target_controls_audit_log(
    int $control_id,
    int $display_risk_id,
    int $previous,
    int $desired,
    string $control_label
): void {
    if (!function_exists('write_log')) {
        return;
    }

    $uid = isset($_SESSION['uid']) ? (int) $_SESSION['uid'] : 0;
    $user = isset($_SESSION['user']) ? (string) $_SESSION['user'] : '';
    $label = trim($control_label) !== '' ? trim($control_label) : ('#' . $control_id);

    $message = sprintf(
        'Control "%s" (ID %d) maturity promoted %d → %d via Apply Target Controls on risk %d by user "%s".',
        $label,
        $control_id,
        $previous,
        $desired,
        $display_risk_id,
        $user
    );

    write_log($display_risk_id, $uid, $message, 'risk');
    write_log($control_id + 1000, $uid, $message, 'control');
}

/**
 * @deprecated Maturity is applied on action completion via ce_complete_control_action().
 */
function ce_apply_target_controls(
    int $internal_risk_id,
    ?int $control_id = null,
    ?array $control_ids = null,
    ?int $owner_user_id = null,
    ?string $due_date = null
): array {
    if (!function_exists('ce_create_implementation_plan')) {
        require_once realpath(__DIR__ . '/ce_control_actions.php');
    }

    return ce_create_implementation_plan(
        $internal_risk_id,
        $control_id,
        $control_ids,
        $owner_user_id,
        $due_date
    );
}

/**
 * @deprecated Use ce_apply_target_controls()
 */
function ce_promote_planned_to_current(
    int $internal_risk_id,
    ?int $control_id = null,
    ?array $control_ids = null,
    ?int $owner_user_id = null,
    ?string $due_date = null
): array {
    return ce_apply_target_controls($internal_risk_id, $control_id, $control_ids, $owner_user_id, $due_date);
}
