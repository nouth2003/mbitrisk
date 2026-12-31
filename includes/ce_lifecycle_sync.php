<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

/**
 * P6.6 — Control lifecycle sync (current / mitigation / target-derived).
 *
 * Storage mapping (no separate target type in DB):
 *   current     → mitigation_to_controls + risk_control_effectiveness status=current
 *   mitigation  → risk_control_effectiveness status=planned (target-only additions)
 *   target      → derived merge(current ∪ mitigation) — never persisted
 */

require_once __DIR__ . '/ce_control_lifecycle.php';

const CE_LIFECYCLE_LAYER_CURRENT = 'current';
const CE_LIFECYCLE_LAYER_MITIGATION = 'mitigation';
const CE_LIFECYCLE_LAYER_TARGET = 'target';

const CE_LIFECYCLE_SETTING = 'ce_lifecycle_sync_enabled';

/**
 * P6.6 lifecycle union target CE enabled.
 */
function ce_lifecycle_sync_enabled(): bool
{
    if (!function_exists('get_setting')) {
        return true;
    }
    $v = get_setting(CE_LIFECYCLE_SETTING);
    if ($v === null || $v === '') {
        return true;
    }

    return $v === '1' || $v === 'true' || $v === 'yes';
}

/**
 * Load scoring rows for a lifecycle layer.
 *
 * @return array<int, array<string, mixed>>
 */
function ce_lifecycle_load_layer_controls(int $internal_risk_id, string $layer): array
{
    if ($internal_risk_id <= 0) {
        return [];
    }

    if (!function_exists('ce_risk_load_controls_for_scoring')) {
        require_once __DIR__ . '/ce_risk_calculator.php';
    }

    $loaded = ce_risk_load_controls_for_scoring($internal_risk_id);
    $layer = strtolower(trim($layer));

    if ($layer === CE_LIFECYCLE_LAYER_MITIGATION) {
        return ce_lifecycle_mitigation_only_controls(
            (array) ($loaded['current'] ?? []),
            (array) ($loaded['planned'] ?? [])
        );
    }

    if ($layer === CE_LIFECYCLE_LAYER_TARGET) {
        return ce_lifecycle_build_target_control_rows($internal_risk_id);
    }

    return (array) ($loaded['current'] ?? []);
}

/**
 * Planned rows that are not already represented as current-only duplicates for mitigation layer.
 *
 * @param array<int, array<string, mixed>> $current
 * @param array<int, array<string, mixed>> $planned
 * @return array<int, array<string, mixed>>
 */
function ce_lifecycle_mitigation_only_controls(array $current, array $planned): array
{
    $current_ids = [];
    foreach ($current as $row) {
        $cid = (int) ($row['control_id'] ?? 0);
        if ($cid > 0) {
            $current_ids[$cid] = true;
        }
    }

    $mitigation = [];
    foreach ($planned as $row) {
        $cid = (int) ($row['control_id'] ?? 0);
        if ($cid <= 0) {
            continue;
        }
        $row['lifecycle_layer'] = CE_LIFECYCLE_LAYER_MITIGATION;
        $mitigation[] = $row;
    }

    return $mitigation;
}

/**
 * Derive target controls = merge(current, mitigation) for CE/risk (read-only layer).
 *
 * @return array<int, array<string, mixed>>
 */
function ce_lifecycle_build_target_control_rows(int $internal_risk_id): array
{
    if ($internal_risk_id <= 0) {
        return [];
    }

    if (!function_exists('ce_risk_load_controls_for_scoring')) {
        require_once __DIR__ . '/ce_risk_calculator.php';
    }

    $loaded = ce_risk_load_controls_for_scoring($internal_risk_id);
    $current = (array) ($loaded['current'] ?? []);
    $mitigation = (array) ($loaded['planned'] ?? []);

    if ($current === [] && $mitigation === []) {
        return [];
    }

    if (!function_exists('ce_p5_merge_target_controls')) {
        require_once __DIR__ . '/ce_risk_controls_engine.php';
    }

    if (function_exists('ce_target_degradation_allowed')) {
        require_once __DIR__ . '/ce_target_policy.php';
    }

    $merged = ce_p5_merge_target_controls(
        $current,
        $mitigation,
        false,
        ce_target_degradation_allowed()
    );

    foreach ($merged as &$row) {
        $row['lifecycle_layer'] = CE_LIFECYCLE_LAYER_TARGET;
        $row['target_derived'] = true;
        $row['row_editable'] = false;
    }
    unset($row);

    return $merged;
}

/**
 * Aggregate CE for a control row set (production overlap engine).
 *
 * @param array<int, array<string, mixed>> $controls
 * @return array{l: float, i: float, count: int}
 */
function ce_lifecycle_compute_layer_ce(array $controls): array
{
    if (!function_exists('ce_risk_aggregate_controls')) {
        require_once __DIR__ . '/ce_risk_calculator.php';
    }

    return ce_risk_aggregate_controls($controls);
}

/**
 * Resolve lifecycle control IDs per layer.
 *
 * @return array{current: int[], mitigation: int[], target: int[]}
 */
function ce_lifecycle_resolve_control_ids(int $internal_risk_id): array
{
    $current_rows = ce_lifecycle_load_layer_controls($internal_risk_id, CE_LIFECYCLE_LAYER_CURRENT);
    $mitigation_rows = ce_lifecycle_load_layer_controls($internal_risk_id, CE_LIFECYCLE_LAYER_MITIGATION);
    $target_rows = ce_lifecycle_build_target_control_rows($internal_risk_id);

    $map_ids = static function (array $rows): array {
        $ids = [];
        foreach ($rows as $row) {
            $cid = (int) ($row['control_id'] ?? 0);
            if ($cid > 0) {
                $ids[$cid] = $cid;
            }
        }

        return array_values($ids);
    };

    return [
        'current' => $map_ids($current_rows),
        'mitigation' => $map_ids($mitigation_rows),
        'target' => $map_ids($target_rows),
    ];
}

/**
 * P6.6 — full lifecycle recalc: current CE/risk + derived target CE/risk, persist, return UI payload.
 *
 * @return array<string, mixed>
 */
function ce_recalculate_full(int $internal_risk_id, bool $persist = true): array
{
    if ($internal_risk_id <= 0) {
        return ['ok' => false, 'error' => 'invalid_risk'];
    }

    if (!function_exists('ce_recalculate_risk_from_controls')) {
        require_once __DIR__ . '/ce_risk_calculator.php';
    }

    $current_rows = ce_lifecycle_load_layer_controls($internal_risk_id, CE_LIFECYCLE_LAYER_CURRENT);
    $mitigation_rows = ce_lifecycle_load_layer_controls($internal_risk_id, CE_LIFECYCLE_LAYER_MITIGATION);
    $target_rows = ce_lifecycle_build_target_control_rows($internal_risk_id);

    $ce_current = ce_lifecycle_compute_layer_ce($current_rows);
    $ce_mitigation = ce_lifecycle_compute_layer_ce($mitigation_rows);
    $ce_target = ce_lifecycle_compute_layer_ce($target_rows);

    $base = ce_recalculate_risk_from_controls($internal_risk_id, $persist);
    if (empty($base['ok'])) {
        $base['lifecycle'] = [
            'ce_current' => $ce_current,
            'ce_mitigation' => $ce_mitigation,
            'ce_target' => $ce_target,
        ];

        return $base;
    }

    $control_ids = ce_lifecycle_resolve_control_ids($internal_risk_id);

    return array_merge($base, [
        'lifecycle' => [
            'current' => [
                'ce' => $ce_current,
                'risk' => (float) ($base['current_risk'] ?? 0),
                'control_ids' => $control_ids['current'],
            ],
            'mitigation' => [
                'ce' => $ce_mitigation,
                'control_ids' => $control_ids['mitigation'],
            ],
            'target' => [
                'ce' => $ce_target,
                'risk' => (float) ($base['target_risk'] ?? 0),
                'control_ids' => $control_ids['target'],
                'derived' => true,
            ],
        ],
        'ce_mitigation_l' => $ce_mitigation['l'],
        'ce_mitigation_i' => $ce_mitigation['i'],
        'ce_target_l' => $ce_target['l'],
        'ce_target_i' => $ce_target['i'],
    ]);
}

/**
 * Approval / review lifecycle edit rules.
 *
 * @return array{
 *   can_edit: bool,
 *   allow_current: bool,
 *   allow_mitigation: bool,
 *   allow_target: bool,
 *   approval_state: string,
 *   reason: string|null
 * }
 */
function ce_lifecycle_enforce_edit_lock(int $internal_risk_id): array
{
    $default = [
        'can_edit' => true,
        'allow_current' => true,
        'allow_mitigation' => true,
        'allow_target' => false,
        'approval_state' => 'open',
        'reason' => null,
    ];

    if ($internal_risk_id <= 0) {
        return $default;
    }

    if (!function_exists('get_display_risk_id')) {
        require_once __DIR__ . '/ce_risk_scoring.php';
    }

    $display_id = get_display_risk_id($internal_risk_id);
    $approval_state = 'open';
    $controls_locked = false;

    if (function_exists('ce_guard_snapshot_get')) {
        require_once __DIR__ . '/ce_guard_snapshot.php';
        if (ce_guard_snapshot_should_use()) {
            $guard = ce_guard_snapshot_get($display_id);
            $approval_state = (string) ($guard['approval_state'] ?? 'open');
            $controls_locked = !empty($guard['is_locked']);
        }
    }

    if ($controls_locked || $approval_state === 'locked' || $approval_state === 'approved') {
        return [
            'can_edit' => false,
            'allow_current' => false,
            'allow_mitigation' => false,
            'allow_target' => false,
            'approval_state' => $controls_locked ? 'locked' : $approval_state,
            'reason' => 'Controls are locked after approval.',
        ];
    }

    if ($approval_state === 'under_review' || $approval_state === 'review') {
        return [
            'can_edit' => true,
            'allow_current' => false,
            'allow_mitigation' => true,
            'allow_target' => false,
            'approval_state' => 'under_review',
            'reason' => null,
        ];
    }

    return $default;
}

/**
 * Target CE aggregate for scoring when lifecycle sync is active.
 *
 * @return array{l: float, i: float, rows: array<int, array<string, mixed>>}
 */
function ce_lifecycle_target_ce_for_scoring(int $internal_risk_id): array
{
    $rows = ce_lifecycle_build_target_control_rows($internal_risk_id);
    $ce = ce_lifecycle_compute_layer_ce($rows);

    return [
        'l' => (float) $ce['l'],
        'i' => (float) $ce['i'],
        'rows' => $rows,
    ];
}

/**
 * Build API/UI lifecycle snapshot after control mutation.
 *
 * @return array<string, mixed>
 */
function ce_lifecycle_build_ui_snapshot(int $internal_risk_id, ?array $risk_recalc = null): array
{
    if ($risk_recalc === null) {
        $risk_recalc = ce_recalculate_full($internal_risk_id, false);
    }

    $ids = ce_lifecycle_resolve_control_ids($internal_risk_id);

    return [
        'enabled' => ce_lifecycle_sync_enabled(),
        'control_ids' => $ids,
        'current_risk' => (float) ($risk_recalc['current_risk'] ?? 0),
        'target_risk' => (float) ($risk_recalc['target_risk'] ?? 0),
        'ce_current_l' => (float) ($risk_recalc['ce_current_l'] ?? 0),
        'ce_current_i' => (float) ($risk_recalc['ce_current_i'] ?? 0),
        'ce_target_l' => (float) ($risk_recalc['ce_target_l'] ?? $risk_recalc['ce_mitigation_l'] ?? 0),
        'ce_target_i' => (float) ($risk_recalc['ce_target_i'] ?? $risk_recalc['ce_mitigation_i'] ?? 0),
        'lifecycle' => $risk_recalc['lifecycle'] ?? null,
        'edit_lock' => ce_lifecycle_enforce_edit_lock($internal_risk_id),
    ];
}
