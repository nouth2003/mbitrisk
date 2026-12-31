<?php


/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

require_once(realpath(__DIR__ . '/risk_id_helper.php'));

require_once realpath(__DIR__ . '/ce_control_lifecycle.php');

/**
 * P6.4e — lightweight guard snapshot for render-safe / light render.
 *
 * Restores correct edit/lock/lifecycle UI flags without full CE preload.
 */

function ce_guard_snapshot_enabled(): bool
{
    if (!empty($GLOBALS['ce_guard_snapshot_force'])) {
        return true;
    }
    if (!empty($GLOBALS['ce_settings_snapshot_loaded']) && is_array($GLOBALS['ce_settings_snapshot'] ?? null)) {
        return ($GLOBALS['ce_settings_snapshot']['ce_guard_snapshot_enabled'] ?? '1') !== '0';
    }
    if (isset($GLOBALS['setting_ce_guard_snapshot_enabled'])) {
        return $GLOBALS['setting_ce_guard_snapshot_enabled'] !== '0';
    }

    return true;
}

function ce_guard_snapshot_should_use(): bool
{
    if (!empty($GLOBALS['ce_state_reconcile_full_path'])) {
        return false;
    }
    if (!ce_guard_snapshot_enabled()) {
        return false;
    }
    if (!function_exists('ce_render_safe_mode_is_active')) {
        require_once realpath(__DIR__ . '/ce_render_safe.php');
    }

    return ce_render_safe_mode_is_active() || (!empty($GLOBALS['ce_light_render']) && function_exists('ce_hydration_enabled') && ce_hydration_enabled());
}

function ce_guard_snapshot_stats_reset(): void
{
    $GLOBALS['ce_guard_snapshot_stats'] = [
        'loads' => 0,
        'preload_queries' => 0,
    ];
}

/**
 * @return array<string, mixed>
 */
function ce_guard_snapshot_stats(): array
{
    if (!isset($GLOBALS['ce_guard_snapshot_stats']) || !is_array($GLOBALS['ce_guard_snapshot_stats'])) {
        ce_guard_snapshot_stats_reset();
    }

    return $GLOBALS['ce_guard_snapshot_stats'];
}

/**
 * @return array<string, mixed>
 */
function ce_guard_snapshot_merge_profiler_report(array $report): array
{
    if (!ce_guard_snapshot_enabled()) {
        return $report;
    }

    $stats = ce_guard_snapshot_stats();
    $report['guard_snapshot'] = [
        'loads' => (int) ($stats['loads'] ?? 0),
        'preload_queries' => (int) ($stats['preload_queries'] ?? 0),
        'active' => ce_guard_snapshot_should_use(),
    ];

    return $report;
}

/**
 * Minimal guard preload (2 lightweight queries).
 *
 * @return array<string, mixed>
 */
function ce_guard_snapshot_load(int $display_risk_id): array
{
    ce_guard_snapshot_stats();
    $GLOBALS['ce_guard_snapshot_stats']['loads'] = (int) ($GLOBALS['ce_guard_snapshot_stats']['loads'] ?? 0) + 1;

    $empty = [
        'display_id' => $display_risk_id,
        'internal_id' => 0,
        'is_locked' => false,
        'approval_state' => 'open',
        'lock_cycle_name' => '',
        'lock_cycle_id' => 0,
        'has_mitigation' => false,
        'mitigation_id' => 0,
        'has_target' => false,
        'current_control_count' => 0,
        'planned_control_count' => 0,
        'user_can_edit' => false,
        'sync_path_mitigation' => CE_SYNC_CURRENT_MITIGATION,
        'sync_path_target' => CE_SYNC_PLANNED_TARGET,
    ];

    if ($display_risk_id <= 0 || !function_exists('get_internal_risk_id')) {
        return $empty;
    }

    $internal_id = (int) get_internal_risk_id($display_risk_id);
    $empty['internal_id'] = $internal_id;
    if ($internal_id <= 0) {
        return $empty;
    }

    $user_can_edit = function_exists('has_permission')
        && has_permission('plan_mitigations')
        && !(function_exists('is_risk_mgmt_viewer_role') && is_risk_mgmt_viewer_role());
    $empty['user_can_edit'] = $user_can_edit;

    if (!defined('CE_SYNC_CURRENT_MITIGATION')) {
        require_once realpath(__DIR__ . '/ce_control_lifecycle.php');
    }
    $empty['sync_path_mitigation'] = ce_control_lifecycle_resolve_sync_path(CE_TAB_MITIGATION, CE_STATUS_CURRENT);
    $empty['sync_path_target'] = ce_control_lifecycle_resolve_sync_path(CE_TAB_TARGET_RISK, CE_STATUS_PLANNED);

    if (!function_exists('db_open')) {
        return $empty;
    }

    $db = db_open();
    $GLOBALS['ce_guard_snapshot_stats']['preload_queries'] = (int) ($GLOBALS['ce_guard_snapshot_stats']['preload_queries'] ?? 0) + 1;

    $stmt = $db->prepare("
        SELECT
            m.id AS mitigation_id,
            (
                SELECT COUNT(DISTINCT mtc.control_id)
                FROM mitigation_to_controls mtc
                WHERE mtc.mitigation_id = m.id AND mtc.control_id > 0
            ) AS current_control_count,
            (
                SELECT COUNT(*)
                FROM risk_control_effectiveness rce
                WHERE rce.risk_id = :internal_id
                  AND rce.status = 'planned'
                  AND rce.control_id IS NOT NULL
                  AND rce.control_id > 0
            ) AS planned_control_count
        FROM mitigations m
        WHERE m.risk_id = :internal_id
        LIMIT 1
    ");
    $stmt->bindValue(':internal_id', $internal_id, PDO::PARAM_INT);
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

    $mitigation_id = (int) ($row['mitigation_id'] ?? 0);
    $current_count = (int) ($row['current_control_count'] ?? 0);
    $planned_count = (int) ($row['planned_control_count'] ?? 0);

    $GLOBALS['ce_guard_snapshot_stats']['preload_queries'] = (int) ($GLOBALS['ce_guard_snapshot_stats']['preload_queries'] ?? 0) + 1;
    $lock_stmt = $db->prepare("
        SELECT rc.id, rc.cycle_name, rc.status
        FROM review_cycle_risks rcr
        INNER JOIN risk_review_cycles rc ON rcr.review_cycle_id = rc.id
        WHERE rcr.risk_id = :risk_id AND rc.status = 'Approved'
        LIMIT 1
    ");
    $lock_stmt->bindValue(':risk_id', $internal_id, PDO::PARAM_INT);
    $lock_stmt->execute();
    $lock = $lock_stmt->fetch(PDO::FETCH_ASSOC) ?: false;

    $GLOBALS['ce_guard_snapshot_stats']['preload_queries'] = (int) ($GLOBALS['ce_guard_snapshot_stats']['preload_queries'] ?? 0) + 1;
    $review_stmt = $db->prepare("
        SELECT rc.id, rc.cycle_name, rc.status
        FROM review_cycle_risks rcr
        INNER JOIN risk_review_cycles rc ON rcr.review_cycle_id = rc.id
        WHERE rcr.risk_id = :risk_id
          AND rc.status IN ('Submitted', 'In Review', 'Waiting Level2', 'Waiting Level1')
        LIMIT 1
    ");
    $review_stmt->bindValue(':risk_id', $internal_id, PDO::PARAM_INT);
    $review_stmt->execute();
    $in_review = $review_stmt->fetch(PDO::FETCH_ASSOC) ?: false;
    db_close($db);

    $is_locked = $lock !== false;
    $empty['mitigation_id'] = $mitigation_id;
    $empty['has_mitigation'] = $mitigation_id > 0;
    $empty['current_control_count'] = $current_count;
    $empty['planned_control_count'] = $planned_count;
    $empty['has_target'] = $planned_count > 0;
    $empty['is_locked'] = $is_locked;
    if ($is_locked) {
        $empty['approval_state'] = 'locked';
    } elseif ($in_review !== false) {
        $empty['approval_state'] = 'under_review';
        $empty['review_cycle_name'] = (string) ($in_review['cycle_name'] ?? '');
        $empty['review_cycle_id'] = (int) ($in_review['id'] ?? 0);
    } else {
        $empty['approval_state'] = 'open';
    }
    $empty['lock_cycle_name'] = $is_locked ? (string) ($lock['cycle_name'] ?? '') : '';
    $empty['lock_cycle_id'] = $is_locked ? (int) ($lock['id'] ?? 0) : 0;

    return $empty;
}

/**
 * Request-scoped guard snapshot cache.
 *
 * @return array<string, mixed>
 */
function ce_guard_snapshot_get(int $display_risk_id): array
{
    if (!isset($GLOBALS['ce_guard_snapshot_cache']) || !is_array($GLOBALS['ce_guard_snapshot_cache'])) {
        $GLOBALS['ce_guard_snapshot_cache'] = [];
    }

    if (!isset($GLOBALS['ce_guard_snapshot_cache'][$display_risk_id])) {
        $GLOBALS['ce_guard_snapshot_cache'][$display_risk_id] = ce_guard_snapshot_load($display_risk_id);
    }

    return $GLOBALS['ce_guard_snapshot_cache'][$display_risk_id];
}

/**
 * Preload guard snapshot during light render bootstrap.
 */
function ce_guard_snapshot_preload_for_render(int $display_risk_id): void
{
    if (!ce_guard_snapshot_enabled() || $display_risk_id <= 0) {
        return;
    }

    ce_guard_snapshot_get($display_risk_id);
}

/**
 * Resolve UI permission flags from a guard snapshot.
 *
 * @return array<string, mixed>
 */
function ce_guard_from_snapshot(array $guard, string $tab_context = 'mitigation', string $status = 'current', string $mode = 'view'): array
{
    if (!defined('CE_TAB_TARGET_RISK')) {
        require_once realpath(__DIR__ . '/ce_control_lifecycle.php');
    }

    $tab_context = ($tab_context === CE_TAB_TARGET_RISK) ? CE_TAB_TARGET_RISK : CE_TAB_MITIGATION;
    $status = ($status === CE_STATUS_PLANNED) ? CE_STATUS_PLANNED : CE_STATUS_CURRENT;
    $mode = ($mode === 'edit') ? 'edit' : 'view';

    $controls_readonly = ($tab_context === CE_TAB_TARGET_RISK && $status === CE_STATUS_CURRENT);
    $controls_locked = ($status === CE_STATUS_CURRENT && $tab_context !== CE_TAB_TARGET_RISK && !empty($guard['is_locked']));
    $user_can_edit = !empty($guard['user_can_edit']);
    $can_edit = ($mode === 'edit') && $user_can_edit && !$controls_readonly && !$controls_locked;

    $sync_path = ce_control_lifecycle_resolve_sync_path($tab_context, $status);
    $sync_forbidden = ce_control_lifecycle_forbidden_message($sync_path);

    $lifecycle_phase = ($status === CE_STATUS_PLANNED) ? 'planned' : 'current';

    $state = [
        'can_edit' => $can_edit,
        'user_can_edit' => $user_can_edit,
        'can_edit_mitigation' => ($mode === 'edit') && $user_can_edit && !$controls_locked,
        'can_edit_target' => ($mode === 'edit') && $user_can_edit,
        'controls_readonly' => $controls_readonly,
        'controls_locked' => $controls_locked,
        'controls_approval_locked' => $controls_locked,
        'sync_path' => $sync_path,
        'sync_forbidden' => $sync_forbidden,
        'has_mitigation' => !empty($guard['has_mitigation']),
        'has_target' => !empty($guard['has_target']),
        'approval_state' => (string) ($guard['approval_state'] ?? 'open'),
        'is_locked' => !empty($guard['is_locked']),
        'lifecycle_phase' => $lifecycle_phase,
    ];

    if (function_exists('ce_guard_normalize')) {
        require_once realpath(__DIR__ . '/ce_guard.php');

        return ce_guard_normalize($state);
    }

    return $state;
}

/**
 * Single source of truth for UI guard state (render + hydration).
 *
 * @return array<string, mixed>
 */
function ce_guard_ui_resolve_state(int $display_risk_id, string $tab_context, string $status, string $mode): array
{
    $guard = ce_guard_snapshot_load($display_risk_id);
    $state = ce_guard_from_snapshot($guard, $tab_context, $status, $mode);
    $state['user_can_edit'] = !empty($guard['user_can_edit']);
    $state['has_mitigation'] = !empty($guard['has_mitigation']);
    $state['has_target'] = !empty($guard['has_target']);
    $state['approval_state'] = (string) ($guard['approval_state'] ?? 'open');
    $state['is_locked'] = !empty($guard['is_locked']);

    if (function_exists('ce_guard_normalize')) {
        require_once realpath(__DIR__ . '/ce_guard.php');

        return ce_guard_normalize($state);
    }

    return $state;
}

/**
 * UI flags for a tab/status/mode (uses snapshot when render-safe active).
 *
 * @return array<string, mixed>
 */
function ce_guard_snapshot_ui_flags(int $display_risk_id, string $tab_context, string $status, string $mode): array
{
    if (!ce_guard_snapshot_should_use()) {
        return [];
    }

    return ce_guard_from_snapshot(ce_guard_snapshot_get($display_risk_id), $tab_context, $status, $mode);
}

/**
 * Apply guard snapshot flags to unified panel context during light render.
 *
 * @param array<string, mixed> $ctx
 * @return array<string, mixed>
 */
function ce_guard_snapshot_apply_panel_context(array $ctx): array
{
    if (!ce_guard_snapshot_should_use()) {
        return $ctx;
    }

    $display_id = (int) ($ctx['risk_display_id'] ?? 0);
    if ($display_id <= 0) {
        return $ctx;
    }

    $flags = ce_guard_from_snapshot(
        ce_guard_snapshot_get($display_id),
        (string) ($ctx['tab_context'] ?? 'mitigation'),
        (string) ($ctx['status'] ?? 'current'),
        (string) ($ctx['mode'] ?? 'view')
    );

    $ctx['can_edit'] = !empty($flags['can_edit']);
    $ctx['controls_readonly'] = !empty($flags['controls_readonly']);
    $ctx['controls_approval_locked'] = !empty($flags['controls_approval_locked']);
    $ctx['guard_snapshot'] = $flags;
    if (function_exists('ce_mitigation_panel_can_edit_ce')) {
        $ctx['can_edit_ce'] = ce_mitigation_panel_can_edit_ce($ctx);
    }

    return $ctx;
}

/**
 * Render-safe UI guard resolution (used from lifecycle and panel context).
 *
 * @return array<string, mixed>|null null when not in render-safe mode
 */
function ce_guard_snapshot_ui_resolve(int $display_risk_id, string $tab_context = 'mitigation', string $status = 'current', string $mode = 'view'): ?array
{
    if (!ce_guard_snapshot_should_use()) {
        return null;
    }

    return ce_guard_ui_resolve_state($display_risk_id, $tab_context, $status, $mode);
}

/**
 * Whether current controls are locked (review-cycle approval).
 */
function ce_guard_snapshot_current_controls_locked(int $internal_risk_id): bool
{
    if ($internal_risk_id <= 0) {
        return false;
    }

    if (ce_guard_snapshot_should_use()) {
        $display_id = function_exists('get_display_risk_id') ? (int) get_display_risk_id($internal_risk_id) : (risk_get_display_id((int) $internal_risk_id));
        $guard = ce_guard_snapshot_get($display_id);

        return !empty($guard['is_locked']);
    }

    return false;
}

/**
 * Lock message for current-control mutation, or null when allowed.
 */
function ce_guard_snapshot_block_current_mutation(int $internal_risk_id): ?string
{
    if ($internal_risk_id <= 0) {
        return null;
    }

    if (!ce_guard_snapshot_should_use()) {
        return null;
    }

    $display_id = function_exists('get_display_risk_id') ? (int) get_display_risk_id($internal_risk_id) : (risk_get_display_id((int) $internal_risk_id));
    $guard = ce_guard_snapshot_get($display_id);
    if (empty($guard['is_locked'])) {
        return null;
    }

    global $lang;
    $cycle_name = (string) ($guard['lock_cycle_name'] ?? ('#' . ($guard['lock_cycle_id'] ?? '')));
    $default = 'Current controls and effectiveness are locked after approval in Review Cycle "' . $cycle_name
        . '". Reopen the cycle or create a new review version to modify current controls.';

    return $lang['CurrentControlsLockedAfterApproval'] ?? $default;
}

/**
 * Data attributes for hydration placeholders (correct flags before full hydrate).
 *
 * @return array<string, string>
 */
function ce_guard_snapshot_placeholder_attrs(int $display_risk_id, string $tab_context, string $status, string $mode): array
{
    if (!ce_guard_snapshot_should_use()) {
        return [];
    }

    $flags = ce_guard_from_snapshot(ce_guard_snapshot_get($display_risk_id), $tab_context, $status, $mode);

    return [
        'data-can-edit' => !empty($flags['can_edit']) ? '1' : '0',
        'data-controls-readonly' => !empty($flags['controls_readonly']) ? '1' : '0',
        'data-controls-approval-locked' => !empty($flags['controls_approval_locked']) ? '1' : '0',
        'data-ce-sync-path' => (string) ($flags['sync_path'] ?? ''),
    ];
}
