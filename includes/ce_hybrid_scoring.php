<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

require_once realpath(__DIR__ . '/functions_control_maturity.php');

/**
 * Resolve per-control CE rows for scoring (Hybrid D read model).
 * Does NOT write to DB.
 *
 * CE_current: DB manual row; virtual maturity only for mitigation-linked gaps.
 * CE_planned: DB planned rows only (Phase 4). Empty planned → caller/pipeline
 * mirrors Current — never pad planned from current CE here.
 *
 * @return array{current: array<int, array<string, mixed>>, planned: array<int, array<string, mixed>>}
 */
function ce_hybrid_resolve_controls_for_scoring(int $internal_risk_id): array
{
    $empty = ['current' => [], 'planned' => []];

    if ($internal_risk_id <= 0) {
        return $empty;
    }

    if (!function_exists('ce_should_defer_hybrid_scoring')) {
        require_once realpath(__DIR__ . '/ce_compute_deferral.php');
    }
    if (ce_should_defer_hybrid_scoring()) {
        ce_deferral_record_skip('hybrid_scoring');

        return $empty;
    }

    if (!function_exists('ce_load_control_effectiveness')) {
        require_once realpath(__DIR__ . '/ce_risk_scoring.php');
    }
    if (!function_exists('ce_autofill_get_control_ids_for_risk')) {
        require_once realpath(__DIR__ . '/ce_autofill.php');
    }

    $loaded = ce_load_control_effectiveness($internal_risk_id);
    $current_by_id = [];
    foreach ($loaded['current'] as $row) {
        $cid = (int) ($row['control_id'] ?? 0);
        if ($cid > 0) {
            $current_by_id[$cid] = $row;
        }
    }
    $planned_by_id = [];
    foreach ($loaded['planned'] as $row) {
        $cid = (int) ($row['control_id'] ?? 0);
        if ($cid > 0) {
            $planned_by_id[$cid] = $row;
        }
    }

    $mitigation_ids = array_values(array_unique(array_filter(
        array_map('intval', ce_autofill_get_control_ids_for_risk($internal_risk_id))
    )));
    if ($mitigation_ids === [] && $current_by_id === [] && $planned_by_id === []) {
        return $empty;
    }

    $current_rows = [];
    $planned_rows = [];
    $mitigation_linked = [];

    foreach ($mitigation_ids as $control_id) {
        $control_id = (int) $control_id;
        if ($control_id <= 0) {
            continue;
        }

        if (isset($current_by_id[$control_id])) {
            $current_row = $current_by_id[$control_id];
        } else {
            $pair = get_default_ce_li_from_control($control_id, 'current');
            $current_row = [
                'control_id' => $control_id,
                'effectiveness_likelihood' => $pair['el'],
                'effectiveness_impact' => $pair['ei'],
                'ce_source' => 'maturity',
                'virtual' => 1,
            ];
        }
        $current_rows[] = $current_row;

        // Phase 4 SSOT: Target planned OCE is planned-DB only.
        // Do not invent planned rows from current/maturity here — empty planned must
        // stay empty so compute_ce_pipeline_stages / Target mirror Current.
        if (isset($planned_by_id[$control_id])) {
            $planned_rows[] = $planned_by_id[$control_id];
        }
        $mitigation_linked[$control_id] = true;
    }

    // DB current rows not linked via mitigation_to_controls.
    foreach ($current_by_id as $cid => $row) {
        if (isset($mitigation_linked[$cid])) {
            continue;
        }
        $current_rows[] = $row;
        if (isset($planned_by_id[$cid])) {
            $planned_rows[] = $planned_by_id[$cid];
        }
    }

    // Target-only planned controls (e.g. added on Target tab, not in mitigation_to_controls).
    foreach ($planned_by_id as $cid => $row) {
        if (isset($mitigation_linked[$cid]) || isset($current_by_id[$cid])) {
            continue;
        }
        $row['target_only'] = true;
        $planned_rows[] = $row;
    }

    return [
        'current' => $current_rows,
        'planned' => $planned_rows,
    ];
}

/**
 * Persist missing current/planned CE rows from catalog maturity (non-destructive).
 *
 * @return array{created_current:int, created_planned:int, skipped:int}
 */
function ce_hybrid_backfill_missing_ce(int $internal_risk_id = 0): array
{
    $result = [
        'created_current' => 0,
        'created_planned' => 0,
        'skipped' => 0,
    ];

    if (!function_exists('ce_autofill_is_active')) {
        require_once realpath(__DIR__ . '/ce_autofill.php');
    }
    if (!function_exists('ce_autofill_is_active') || !ce_autofill_is_active()) {
        return $result;
    }

    if (!function_exists('ensure_ce_exists')) {
        require_once realpath(__DIR__ . '/ce_autofill.php');
    }

    $risk_ids = [];
    if ($internal_risk_id > 0) {
        $risk_ids = [$internal_risk_id];
    } else {
        $db = db_open();
        $stmt = $db->query("
            SELECT DISTINCT m.risk_id
            FROM mitigations m
            INNER JOIN mitigation_to_controls mtc ON mtc.mitigation_id = m.id
            WHERE mtc.control_id > 0
        ");
        $risk_ids = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
        db_close($db);
    }

    foreach ($risk_ids as $rid) {
        $rid = (int) $rid;
        if ($rid <= 0) {
            continue;
        }
        $control_ids = ce_autofill_get_control_ids_for_risk($rid);
        foreach ($control_ids as $control_id) {
            if (ensure_ce_exists($rid, (int) $control_id, 'current')) {
                $result['created_current']++;
            } else {
                $result['skipped']++;
            }
            if (ensure_ce_exists($rid, (int) $control_id, 'planned')) {
                $result['created_planned']++;
            } else {
                $result['skipped']++;
            }
        }
        if (($result['created_current'] + $result['created_planned']) > 0 && function_exists('persist_risk_scores_from_ce')) {
            persist_risk_scores_from_ce(get_display_risk_id($rid));
        }
    }

    return $result;
}
