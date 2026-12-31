<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

require_once realpath(__DIR__ . '/functions_control_maturity.php');
require_once realpath(__DIR__ . '/ce_risk_scoring.php');
require_once realpath(__DIR__ . '/ce_design_operating.php');

/**
 * CE autofill is active when the CE table exists and the CE scoring engine is enabled.
 */
function ce_autofill_is_active(): bool
{
    if (!function_exists('table_exists') || !table_exists('risk_control_effectiveness')) {
        return false;
    }

    if (!function_exists('get_setting')) {
        return true;
    }

    $engine = get_setting('risk_scoring_engine');

    return $engine === '' || $engine === 'control_effectiveness';
}

function ce_autofill_has_confidence_column(): bool
{
    static $cached = null;
    if ($cached !== null) {
        return $cached;
    }

    $cached = function_exists('field_exists_in_table')
        && field_exists_in_table('ce_confidence', 'risk_control_effectiveness');

    return $cached;
}

/**
 * @return array{el: float, ei: float, confidence: float}
 */
function ce_autofill_default_values(int $control_id, string $status): array
{
    $mode = ($status === 'planned') ? 'target' : 'current';
    $pair = get_default_ce_li_from_control($control_id, $mode);

    return [
        'el' => $pair['el'],
        'ei' => $pair['ei'],
        'confidence' => 1.0,
    ];
}

function ce_autofill_has_source_columns(): bool
{
    static $cached = null;
    if ($cached !== null) {
        return $cached;
    }

    $cached = function_exists('field_exists_in_table')
        && field_exists_in_table('ce_source', 'risk_control_effectiveness')
        && field_exists_in_table('inferred_from_maturity', 'risk_control_effectiveness');

    return $cached;
}

/**
 * @return int[]
 */
function ce_autofill_get_control_ids_for_risk(int $internal_risk_id): array
{
    if ($internal_risk_id <= 0) {
        return [];
    }

    if (!function_exists('ce_control_graph_controls_for_risk')) {
        require_once __DIR__ . '/ce_control_graph_cache.php';
    }
    if (ce_control_graph_enabled()) {
        return ce_control_graph_controls_for_risk($internal_risk_id);
    }

    $ids = [];
    $db = db_open();
    $stmt = $db->prepare("
        SELECT DISTINCT mtc.control_id
        FROM mitigations m
        INNER JOIN mitigation_to_controls mtc ON mtc.mitigation_id = m.id
        INNER JOIN framework_controls fc ON fc.id = mtc.control_id AND fc.deleted = 0
        WHERE m.risk_id = :risk_id AND mtc.control_id > 0
        ORDER BY mtc.control_id ASC
    ");
    $stmt->bindValue(':risk_id', $internal_risk_id, PDO::PARAM_INT);
    $stmt->execute();
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $control_id) {
        $id = (int) $control_id;
        if ($id > 0) {
            $ids[] = $id;
        }
    }
    db_close($db);

    return $ids;
}

/**
 * @return array<string, mixed>|null
 */
function ce_autofill_get_existing_row(int $internal_risk_id, int $control_id, string $status): ?array
{
    if ($internal_risk_id <= 0 || $control_id <= 0 || !ce_autofill_is_active()) {
        return null;
    }

    $status = ($status === 'planned') ? 'planned' : 'current';
    $select = 'effectiveness_likelihood, effectiveness_impact';
    if (ce_autofill_has_source_columns()) {
        $select .= ', ce_source, inferred_from_maturity';
    }

    $db = db_open();
    $stmt = $db->prepare("
        SELECT {$select}
        FROM risk_control_effectiveness
        WHERE risk_id = :risk_id AND control_id = :control_id AND status = :status
        LIMIT 1
    ");
    $stmt->bindValue(':risk_id', $internal_risk_id, PDO::PARAM_INT);
    $stmt->bindValue(':control_id', $control_id, PDO::PARAM_INT);
    $stmt->bindValue(':status', $status, PDO::PARAM_STR);
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    db_close($db);

    return $row ?: null;
}

/**
 * Create CE row from catalog maturity when none exists (manual rows are never touched).
 *
 * @param string $status current|planned
 */
function ensure_ce_exists(int $internal_risk_id, int $control_id, string $status = 'current'): bool
{
    if (!ce_autofill_is_active() || $internal_risk_id <= 0 || $control_id <= 0) {
        return false;
    }

    $status = ($status === 'planned') ? 'planned' : 'current';

    if (ce_autofill_get_existing_row($internal_risk_id, $control_id, $status) !== null) {
        return false;
    }

    if (ce_design_model_enabled()) {
        return ce_design_seed_row($internal_risk_id, $control_id, $status);
    }

    $mode = ($status === 'planned') ? 'target' : 'current';
    $defaults = ce_autofill_default_values($control_id, $status);
    $el = $defaults['el'];
    $ei = $defaults['ei'];
    $confidence = $defaults['confidence'];

    $db = db_open();

    if (ce_autofill_has_source_columns() && ce_autofill_has_confidence_column()) {
        $stmt = $db->prepare("
            INSERT INTO risk_control_effectiveness
                (risk_id, control_id, effectiveness_likelihood, effectiveness_impact, status, ce_source, inferred_from_maturity, ce_confidence)
            VALUES
                (:risk_id, :control_id, :el, :ei, :status, 'maturity', 1, :confidence)
        ");
        $stmt->bindValue(':confidence', $confidence);
    } elseif (ce_autofill_has_source_columns()) {
        $stmt = $db->prepare("
            INSERT INTO risk_control_effectiveness
                (risk_id, control_id, effectiveness_likelihood, effectiveness_impact, status, ce_source, inferred_from_maturity)
            VALUES
                (:risk_id, :control_id, :el, :ei, :status, 'maturity', 1)
        ");
    } else {
        $stmt = $db->prepare("
            INSERT INTO risk_control_effectiveness
                (risk_id, control_id, effectiveness_likelihood, effectiveness_impact, status)
            VALUES
                (:risk_id, :control_id, :el, :ei, :status)
        ");
    }

    $stmt->bindValue(':risk_id', $internal_risk_id, PDO::PARAM_INT);
    $stmt->bindValue(':control_id', $control_id, PDO::PARAM_INT);
    $stmt->bindValue(':el', $el);
    $stmt->bindValue(':ei', $ei);
    $stmt->bindValue(':status', $status, PDO::PARAM_STR);
    $ok = $stmt->execute();
    db_close($db);

    if ($ok) {
        if (!function_exists('ce_process_change')) {
            require_once __DIR__ . '/ce_change_control.php';
        }
        $ctx = function_exists('ce_change_control_active_context') ? ce_change_control_active_context() : [];
        ce_process_change(null, ['likelihood' => (float) $el, 'impact' => (float) $ei], array_merge([
            'risk_id' => $internal_risk_id,
            'control_id' => $control_id,
            'context' => function_exists('ce_change_control_status_context')
                ? ce_change_control_status_context($status)
                : ($status === 'planned' ? 'target' : 'current'),
            'source' => defined('CE_CHANGE_SOURCE_SYSTEM') ? CE_CHANGE_SOURCE_SYSTEM : 'system',
            'user_id' => (int) ($_SESSION['uid'] ?? 0),
        ], $ctx));
    }

    return (bool) $ok;
}

/**
 * Update an existing non-manual CE row from catalog maturity.
 */
function ce_autofill_update_from_maturity(int $internal_risk_id, int $control_id, string $status): bool
{
    if (!ce_autofill_is_active() || $internal_risk_id <= 0 || $control_id <= 0) {
        return false;
    }

    $status = ($status === 'planned') ? 'planned' : 'current';
    $existing = ce_autofill_get_existing_row($internal_risk_id, $control_id, $status);

    if ($existing === null) {
        return ensure_ce_exists($internal_risk_id, $control_id, $status);
    }

    if (ce_autofill_has_source_columns()) {
        $source = (string) ($existing['ce_source'] ?? '');
        if ($source === 'manual') {
            return false;
        }
    }

    $defaults = ce_autofill_default_values($control_id, $status);
    $el = $defaults['el'];
    $ei = $defaults['ei'];

    $db = db_open();
    $cm_guard = (function_exists('field_exists_in_table') && field_exists_in_table('cm_risk_control_assessment_id', 'risk_control_effectiveness'))
        ? ' AND cm_risk_control_assessment_id IS NULL'
        : '';

    if (ce_autofill_has_source_columns() && ce_autofill_has_confidence_column()) {
        $stmt = $db->prepare("
            UPDATE risk_control_effectiveness
            SET effectiveness_likelihood = :el,
                effectiveness_impact = :ei,
                ce_source = 'maturity',
                inferred_from_maturity = 1,
                ce_confidence = 1.0,
                updated_at = CURRENT_TIMESTAMP
            WHERE risk_id = :risk_id AND control_id = :control_id AND status = :status{$cm_guard}
        ");
    } elseif (ce_autofill_has_source_columns()) {
        $stmt = $db->prepare("
            UPDATE risk_control_effectiveness
            SET effectiveness_likelihood = :el,
                effectiveness_impact = :ei,
                ce_source = 'maturity',
                inferred_from_maturity = 1,
                updated_at = CURRENT_TIMESTAMP
            WHERE risk_id = :risk_id AND control_id = :control_id AND status = :status{$cm_guard}
        ");
    } else {
        $stmt = $db->prepare("
            UPDATE risk_control_effectiveness
            SET effectiveness_likelihood = :el,
                effectiveness_impact = :ei,
                updated_at = CURRENT_TIMESTAMP
            WHERE risk_id = :risk_id AND control_id = :control_id AND status = :status{$cm_guard}
        ");
    }

    $stmt->bindValue(':el', $el);
    $stmt->bindValue(':ei', $ei);
    $stmt->bindValue(':risk_id', $internal_risk_id, PDO::PARAM_INT);
    $stmt->bindValue(':control_id', $control_id, PDO::PARAM_INT);
    $stmt->bindValue(':status', $status, PDO::PARAM_STR);
    $ok = $stmt->execute();
    db_close($db);

    return (bool) $ok;
}

/**
 * Mark saved CE rows as manually entered (overrides maturity defaults).
 *
 * @param int[] $control_ids
 */
function ce_autofill_mark_manual(int $internal_risk_id, array $control_ids, string $status): void
{
    if (!ce_autofill_has_source_columns() || $internal_risk_id <= 0 || $control_ids === []) {
        return;
    }

    $status = ($status === 'planned') ? 'planned' : 'current';
    $control_ids = array_values(array_unique(array_filter(array_map('intval', $control_ids), static function (int $id): bool {
        return $id > 0;
    })));

    if ($control_ids === []) {
        return;
    }

    $placeholders = implode(',', array_fill(0, count($control_ids), '?'));
    $sql = "
        UPDATE risk_control_effectiveness
        SET ce_source = 'manual', inferred_from_maturity = 0, updated_at = CURRENT_TIMESTAMP
        WHERE risk_id = ? AND status = ? AND control_id IN ({$placeholders})
    ";

    $db = db_open();
    $stmt = $db->prepare($sql);
    $bind = array_merge([$internal_risk_id, $status], $control_ids);
    $stmt->execute($bind);
    db_close($db);
}

/**
 * Seed current + planned CE for all mitigation controls on a risk.
 *
 * @return array{created:int, updated:int, skipped:int, status:string}
 */
function sync_ce_from_maturity(int $internal_risk_id, bool $overwrite = false): array
{
    $result = [
        'created' => 0,
        'updated' => 0,
        'skipped' => 0,
        'status' => 'ok',
    ];

    if (!ce_autofill_is_active() || $internal_risk_id <= 0) {
        $result['status'] = 'inactive';

        return $result;
    }

    $control_ids = ce_autofill_get_control_ids_for_risk($internal_risk_id);
    if ($control_ids === []) {
        $result['status'] = 'no_controls';

        return $result;
    }

    foreach ($control_ids as $control_id) {
        foreach (['current', 'planned'] as $status) {
            $existing = ce_autofill_get_existing_row($internal_risk_id, $control_id, $status);

            if ($existing === null) {
                if (ensure_ce_exists($internal_risk_id, $control_id, $status)) {
                    $result['created']++;
                }
                continue;
            }

            if ($overwrite) {
                if (ce_autofill_update_from_maturity($internal_risk_id, $control_id, $status)) {
                    $result['updated']++;
                } else {
                    $result['skipped']++;
                }
            } else {
                $result['skipped']++;
            }
        }
    }

    if (($result['created'] + $result['updated']) > 0 && function_exists('persist_risk_scores_from_ce')) {
        persist_risk_scores_from_ce(get_display_risk_id($internal_risk_id));
    }

    return $result;
}

/**
 * After mitigation controls are saved, seed missing CE rows from catalog maturity.
 *
 * @param int[] $control_ids
 */
function ce_autofill_after_mitigation_controls_saved(int $mitigation_id, array $control_ids): void
{
    if (!ce_autofill_is_active() || $mitigation_id <= 0) {
        return;
    }

    if (!function_exists('get_risk_id_by_mitigation_id')) {
        return;
    }

    $internal_risk_id = (int) get_risk_id_by_mitigation_id($mitigation_id);
    if ($internal_risk_id <= 0) {
        return;
    }

    $display_risk_id = get_display_risk_id($internal_risk_id);

    $control_ids = array_values(array_unique(array_filter(array_map('intval', $control_ids), static function (int $id): bool {
        return $id > 0;
    })));

    if ($control_ids === []) {
        return;
    }

    $created = 0;
    foreach ($control_ids as $control_id) {
        if (ensure_ce_exists($internal_risk_id, $control_id, 'current')) {
            $created++;
        }
    }

    ce_design_after_controls_linked($internal_risk_id, $control_ids);

    if ($created > 0 && function_exists('persist_risk_scores_from_ce')) {
        persist_risk_scores_from_ce($display_risk_id);
    }
}
