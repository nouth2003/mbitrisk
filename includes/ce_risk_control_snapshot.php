<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

/**
 * Immutable current-control CE snapshots on review-cycle approval.
 *
 * Current controls: mitigation_to_controls + risk_control_effectiveness (status=current).
 * Planned controls are intentionally excluded (editable on Target tab).
 */

function ce_risk_control_snapshot_table_exists(): bool
{
    return function_exists('table_exists') && table_exists('risk_control_snapshot');
}

/**
 * @return int|null Block message when mutation is forbidden; null when allowed.
 */
function ce_risk_current_controls_mutation_blocked(int $internal_risk_id): ?string
{
    global $lang;

    if ($internal_risk_id <= 0) {
        return null;
    }

    if (!function_exists('is_risk_locked_by_cycle')) {
        if (file_exists(realpath(__DIR__ . '/review_cycles.php'))) {
            require_once realpath(__DIR__ . '/review_cycles.php');
        }
    }

    if (!function_exists('is_risk_locked_by_cycle')) {
        return null;
    }

    $lock = is_risk_locked_by_cycle($internal_risk_id);
    if (!$lock) {
        return null;
    }

    $cycle_name = (string) ($lock['cycle_name'] ?? ('#' . ($lock['id'] ?? '')));
    $default = 'Current controls and effectiveness are locked after approval in Review Cycle "' . $cycle_name
        . '". Reopen the cycle or create a new review version to modify current controls.';

    return $lang['CurrentControlsLockedAfterApproval'] ?? $default;
}

/**
 * Normalize stored CE to 0–1 fraction for snapshot storage.
 */
function ce_snapshot_normalize_ce_fraction($value): float
{
    $v = (float) $value;
    if ($v > 1.0 && $v <= 100.0) {
        $v = $v / 100.0;
    }

    return max(0.0, min(1.0, $v));
}

/**
 * Gather current controls linked via mitigation_to_controls with CE values.
 *
 * @return array<int, array{control_id: int, effectiveness_l: float, effectiveness_i: float}>
 */
function ce_snapshot_gather_current_controls(int $internal_risk_id): array
{
    if ($internal_risk_id <= 0) {
        return [];
    }

    if (!file_exists(realpath(__DIR__ . '/ce_risk_scoring_ui.php'))) {
        return [];
    }
    require_once realpath(__DIR__ . '/ce_risk_scoring_ui.php');

    $mitigation_id = (int) get_mitigation_id($internal_risk_id);
    $control_ids = $mitigation_id > 0
        ? ce_ui_load_control_ids_from_mitigation($mitigation_id)
        : [];

    if ($control_ids === []) {
        return [];
    }

    $ce_by_id = ce_ui_index_by_control_id(ce_ui_db_control_rows($internal_risk_id, 'current'));
    $rows = [];
    foreach ($control_ids as $control_id) {
        $control_id = (int) $control_id;
        if ($control_id <= 0) {
            continue;
        }
        $ce = $ce_by_id[$control_id] ?? null;
        $el = $ce !== null ? ($ce['effectiveness_likelihood'] ?? 0) : 0;
        $ei = $ce !== null ? ($ce['effectiveness_impact'] ?? 0) : 0;
        $rows[] = [
            'control_id' => $control_id,
            'effectiveness_l' => ce_snapshot_normalize_ce_fraction($el),
            'effectiveness_i' => ce_snapshot_normalize_ce_fraction($ei),
        ];
    }

    return $rows;
}

/**
 * Increment risks.approval_version and return the new version number.
 */
function ce_risk_bump_approval_version(int $internal_risk_id): int
{
    if ($internal_risk_id <= 0 || !field_exists_in_table('approval_version', 'risks')) {
        return 1;
    }

    $db = db_open();
    $stmt = $db->prepare('UPDATE risks SET approval_version = COALESCE(approval_version, 0) + 1 WHERE id = :id');
    $stmt->bindValue(':id', $internal_risk_id, PDO::PARAM_INT);
    $stmt->execute();

    $stmt = $db->prepare('SELECT COALESCE(approval_version, 1) FROM risks WHERE id = :id LIMIT 1');
    $stmt->bindValue(':id', $internal_risk_id, PDO::PARAM_INT);
    $stmt->execute();
    $version = (int) $stmt->fetchColumn();
    db_close($db);

    return $version > 0 ? $version : 1;
}

/**
 * Persist immutable control CE rows for one risk at approval time.
 *
 * @return int Number of control rows snapshotted.
 */
function ce_risk_create_control_snapshots_for_risk(
    int $internal_risk_id,
    int $snapshot_version,
    ?int $review_cycle_id = null
): int {
    if ($internal_risk_id <= 0 || !ce_risk_control_snapshot_table_exists()) {
        return 0;
    }

    $controls = ce_snapshot_gather_current_controls($internal_risk_id);
    if ($controls === []) {
        return 0;
    }

    $now = date('Y-m-d H:i:s');
    $db = db_open();
    $has_cycle = field_exists_in_table('review_cycle_id', 'risk_control_snapshot');

    if ($has_cycle) {
        $stmt = $db->prepare(
            'INSERT INTO risk_control_snapshot
                (risk_id, review_cycle_id, snapshot_version, control_id, effectiveness_l, effectiveness_i, created_at)
             VALUES
                (:risk_id, :review_cycle_id, :snapshot_version, :control_id, :effectiveness_l, :effectiveness_i, :created_at)'
        );
    } else {
        $stmt = $db->prepare(
            'INSERT INTO risk_control_snapshot
                (risk_id, snapshot_version, control_id, effectiveness_l, effectiveness_i, created_at)
             VALUES
                (:risk_id, :snapshot_version, :control_id, :effectiveness_l, :effectiveness_i, :created_at)'
        );
    }

    $count = 0;
    foreach ($controls as $row) {
        $stmt->bindValue(':risk_id', $internal_risk_id, PDO::PARAM_INT);
        if ($has_cycle) {
            $stmt->bindValue(':review_cycle_id', $review_cycle_id, $review_cycle_id !== null ? PDO::PARAM_INT : PDO::PARAM_NULL);
        }
        $stmt->bindValue(':snapshot_version', $snapshot_version, PDO::PARAM_INT);
        $stmt->bindValue(':control_id', (int) $row['control_id'], PDO::PARAM_INT);
        $stmt->bindValue(':effectiveness_l', (float) $row['effectiveness_l']);
        $stmt->bindValue(':effectiveness_i', (float) $row['effectiveness_i']);
        $stmt->bindValue(':created_at', $now, PDO::PARAM_STR);
        try {
            $stmt->execute();
            $count++;
        } catch (Throwable $e) {
            error_log('ce_risk_create_control_snapshots_for_risk: ' . $e->getMessage());
        }
    }

    db_close($db);

    if (function_exists('ce_lifecycle_set_risk_state')) {
        require_once __DIR__ . '/ce_lifecycle_control.php';
        ce_lifecycle_set_risk_state($internal_risk_id, CE_LIFECYCLE_APPROVED);
    } elseif (function_exists('ce_snapshot_create')) {
        require_once __DIR__ . '/ce_lifecycle_control.php';
        ce_snapshot_create($internal_risk_id);
    }

    return $count;
}

/**
 * Create control snapshots for every risk in an approved review cycle.
 *
 * @return array{success: bool, count: int, message?: string}
 */
function ce_risk_create_control_snapshots_for_cycle(int $cycle_id): array
{
    if ($cycle_id <= 0 || !ce_risk_control_snapshot_table_exists()) {
        return ['success' => true, 'count' => 0];
    }

    if (!function_exists('get_cycle_risks')) {
        if (file_exists(realpath(__DIR__ . '/review_cycles.php'))) {
            require_once realpath(__DIR__ . '/review_cycles.php');
        }
    }

    if (!function_exists('get_cycle_risks')) {
        return ['success' => false, 'count' => 0, 'message' => 'Review cycle module unavailable.'];
    }

    $risks = get_cycle_risks($cycle_id);
    if ($risks === []) {
        return ['success' => true, 'count' => 0];
    }

    $total = 0;
    foreach ($risks as $risk) {
        $internal_id = (int) ($risk['id'] ?? 0);
        if ($internal_id <= 0) {
            continue;
        }
        $version = ce_risk_bump_approval_version($internal_id);
        $total += ce_risk_create_control_snapshots_for_risk($internal_id, $version, $cycle_id);
    }

    if ($total > 0 && function_exists('log_review_cycle_event')) {
        log_review_cycle_event(
            $cycle_id,
            'control_snapshot_created',
            "Immutable control CE snapshot created ({$total} control row(s))."
        );
    }

    return ['success' => true, 'count' => $total];
}

/**
 * @return array<int, array<string, mixed>>
 */
function ce_risk_get_control_snapshots(int $internal_risk_id, ?int $snapshot_version = null): array
{
    if ($internal_risk_id <= 0 || !ce_risk_control_snapshot_table_exists()) {
        return [];
    }

    $db = db_open();
    if ($snapshot_version !== null && $snapshot_version > 0) {
        $stmt = $db->prepare(
            'SELECT * FROM risk_control_snapshot
             WHERE risk_id = :risk_id AND snapshot_version = :version
             ORDER BY control_id ASC'
        );
        $stmt->bindValue(':risk_id', $internal_risk_id, PDO::PARAM_INT);
        $stmt->bindValue(':version', $snapshot_version, PDO::PARAM_INT);
    } else {
        $stmt = $db->prepare(
            'SELECT * FROM risk_control_snapshot
             WHERE risk_id = :risk_id
             ORDER BY snapshot_version DESC, control_id ASC'
        );
        $stmt->bindValue(':risk_id', $internal_risk_id, PDO::PARAM_INT);
    }
    $stmt->execute();
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    db_close($db);

    return is_array($rows) ? $rows : [];
}
