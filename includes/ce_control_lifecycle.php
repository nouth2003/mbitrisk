<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

/**
 * Control Effectiveness lifecycle — canonical rules for current vs planned separation.
 *
 * CURRENT:  mitigation_to_controls + risk_control_effectiveness (status=current) — Mitigation tab
 * PLANNED:  risk_control_effectiveness (status=planned) only — Target Risk tab
 */

const CE_TAB_MITIGATION = 'mitigation';
const CE_TAB_TARGET_RISK = 'target_risk';
const CE_STATUS_CURRENT = 'current';
const CE_STATUS_PLANNED = 'planned';

const CE_SYNC_CURRENT_MITIGATION = 'current_mitigation';
const CE_SYNC_PLANNED_TARGET = 'planned_target';
const CE_SYNC_FORBIDDEN_TARGET_CURRENT = 'forbidden_target_current';
const CE_SYNC_FORBIDDEN_MITIGATION_PLANNED = 'forbidden_mitigation_planned';
const CE_LIFECYCLE_ERR_DUPLICATE_TARGET = 'duplicate_control';

/**
 * Normalize tab context and CE status from request/UI.
 *
 * @return array{tab_context: string, status: string}
 */
function ce_control_lifecycle_normalize_context(string $tab_context, string $status): array
{
    return [
        'tab_context' => ($tab_context === CE_TAB_TARGET_RISK) ? CE_TAB_TARGET_RISK : CE_TAB_MITIGATION,
        'status' => ($status === CE_STATUS_PLANNED) ? CE_STATUS_PLANNED : CE_STATUS_CURRENT,
    ];
}

/**
 * Resolve which backend sync path is allowed for tab + status.
 *
 * @return string One of CE_SYNC_* constants
 */
function ce_control_lifecycle_resolve_sync_path(string $tab_context, string $status): string
{
    $ctx = ce_control_lifecycle_normalize_context($tab_context, $status);

    if ($ctx['tab_context'] === CE_TAB_TARGET_RISK && $ctx['status'] === CE_STATUS_CURRENT) {
        return CE_SYNC_FORBIDDEN_TARGET_CURRENT;
    }
    if ($ctx['tab_context'] === CE_TAB_MITIGATION && $ctx['status'] === CE_STATUS_PLANNED) {
        return CE_SYNC_FORBIDDEN_MITIGATION_PLANNED;
    }
    if ($ctx['tab_context'] === CE_TAB_TARGET_RISK && $ctx['status'] === CE_STATUS_PLANNED) {
        return CE_SYNC_PLANNED_TARGET;
    }

    return CE_SYNC_CURRENT_MITIGATION;
}

/**
 * User-facing error for a forbidden sync path, or null when allowed.
 */
function ce_control_lifecycle_forbidden_message(string $sync_path): ?string
{
    global $lang;

    switch ($sync_path) {
        case CE_SYNC_FORBIDDEN_TARGET_CURRENT:
            return $lang['CannotDeleteCurrentControlFromTargetTab']
                ?? ($lang['CurrentControlsMitigationTabOnly'] ?? 'Cannot delete current control from Target Risk tab');
        case CE_SYNC_FORBIDDEN_MITIGATION_PLANNED:
            return $lang['TargetControlsTargetTabOnly']
                ?? 'Target controls can only be edited in the Target Risk tab';
        default:
            return null;
    }
}

/**
 * Debug logging for control sync (POST ce_debug_save=1 or localStorage ce_debug_save).
 */
function ce_debug_save_enabled(): bool
{
    if (!empty($_POST['ce_debug_save']) || !empty($_GET['ce_debug_save'])) {
        return true;
    }

    return false;
}

/**
 * Parse control IDs from sync POST (supports control_ids[], target_controls[], mitigation_controls[]).
 *
 * @return int[]
 */
function ce_control_lifecycle_parse_sync_control_ids(): array
{
    $json = get_param('POST', 'control_ids_json', '');
    if (is_string($json) && trim($json) !== '') {
        $decoded = json_decode($json, true);
        if (is_array($decoded)) {
            return ce_control_lifecycle_filter_control_ids($decoded);
        }
    }

    if (array_key_exists('control_ids', $_POST)) {
        $control_ids = $_POST['control_ids'];
        if (is_array($control_ids)) {
            return ce_control_lifecycle_filter_control_ids($control_ids);
        }
        if (is_string($control_ids) && trim($control_ids) !== '') {
            return ce_control_lifecycle_filter_control_ids(explode(',', $control_ids));
        }
        if (get_param('POST', 'control_ids_present', '') !== '') {
            return [];
        }
    }

    $parsed = [];
    foreach ($_POST as $key => $val) {
        if (preg_match('/^control_ids\[(\d+)\]$/', (string) $key, $m)) {
            $id = (int) $val;
            if ($id > 0) {
                $parsed[(int) $m[1]] = $id;
            }
        }
    }
    if ($parsed !== []) {
        ksort($parsed);

        return array_values($parsed);
    }

    if (get_param('POST', 'control_ids_present', '') !== '') {
        return [];
    }

    $ce_status = (string) get_param('POST', 'ce_status', CE_STATUS_CURRENT);
    $tab_context = (string) get_param('POST', 'tab_context', CE_TAB_MITIGATION);
    $path = ce_control_lifecycle_resolve_sync_path($tab_context, $ce_status);

    if ($path === CE_SYNC_PLANNED_TARGET && array_key_exists('target_controls', $_POST)) {
        $target = $_POST['target_controls'];
        if (is_array($target)) {
            return ce_control_lifecycle_filter_control_ids($target);
        }
    }

    if (array_key_exists('mitigation_controls', $_POST)) {
        $mitigation = $_POST['mitigation_controls'];
        if (is_array($mitigation)) {
            return ce_control_lifecycle_filter_control_ids($mitigation);
        }
    }

    $unified = get_param('POST', 'controls', []);
    if (is_array($unified) && $unified !== []) {
        return ce_control_lifecycle_parse_unified_controls_payload($unified);
    }

    return [];
}

/**
 * True when POST includes an explicit control-ID sync payload (avoids accidental empty wipes).
 */
function ce_control_lifecycle_sync_payload_has_source(): bool
{
    if (!empty($_POST['control_ids_json'])) {
        return true;
    }
    if (array_key_exists('control_ids', $_POST)) {
        return true;
    }
    if (get_param('POST', 'control_ids_present', '') !== '') {
        return true;
    }
    if (array_key_exists('mitigation_controls', $_POST)) {
        return true;
    }
    if (array_key_exists('target_controls', $_POST)) {
        return true;
    }
    foreach (array_keys($_POST) as $key) {
        if (preg_match('/^control_ids\[\d+\]$/', (string) $key)) {
            return true;
        }
    }

    return !empty($_POST['controls']);
}

/**
 * Parse unified controls[] payload: [{id, source}, ...] or controls[n][id].
 *
 * @param array<int|string, mixed> $payload
 * @return int[]
 */
function ce_control_lifecycle_parse_unified_controls_payload(array $payload): array
{
    $ids = [];
    foreach ($payload as $entry) {
        if (!is_array($entry)) {
            continue;
        }
        $source = (string) ($entry['source'] ?? '');
        if ($source === CE_STATUS_CURRENT || $source === 'current') {
            continue;
        }
        $id = (int) ($entry['id'] ?? $entry['control_id'] ?? 0);
        if ($id > 0) {
            $ids[$id] = $id;
        }
    }

    return array_values($ids);
}

/**
 * Current baseline control IDs (mitigation_to_controls).
 *
 * @return int[]
 */
function ce_control_lifecycle_current_control_ids(int $internal_risk_id, ?int $mitigation_id = null): array
{
    if ($internal_risk_id <= 0) {
        return [];
    }

    if ($mitigation_id === null || $mitigation_id <= 0) {
        if (!function_exists('ce_mitigation_ensure_record')) {
            if (file_exists(realpath(__DIR__ . '/ce_mitigation_controls_ui.php'))) {
                require_once realpath(__DIR__ . '/ce_mitigation_controls_ui.php');
            }
        }
        if (function_exists('ce_mitigation_ensure_record')) {
            $mitigation_id = ce_mitigation_ensure_record($internal_risk_id);
        }
    }

    if ($mitigation_id <= 0) {
        return [];
    }

    if (!function_exists('ce_ui_load_control_ids_from_mitigation')) {
        if (file_exists(realpath(__DIR__ . '/ce_risk_scoring_ui.php'))) {
            require_once realpath(__DIR__ . '/ce_risk_scoring_ui.php');
        }
    }

    return function_exists('ce_ui_load_control_ids_from_mitigation')
        ? ce_ui_load_control_ids_from_mitigation($mitigation_id)
        : [];
}

/**
 * Target control IDs that duplicate the current baseline.
 *
 * @param int[] $target_control_ids
 * @param int[] $current_control_ids
 * @return int[]
 */
function ce_control_lifecycle_find_duplicate_target_controls(array $target_control_ids, array $current_control_ids): array
{
    $target_control_ids = ce_control_lifecycle_filter_control_ids($target_control_ids);
    $current_set = array_flip(ce_control_lifecycle_filter_control_ids($current_control_ids));

    return array_values(array_filter(
        $target_control_ids,
        static fn (int $id): bool => isset($current_set[$id])
    ));
}

/**
 * @param int[] $target_control_ids
 * @param int[] $current_control_ids
 * @return int[]
 */
function ce_control_lifecycle_filter_target_only_control_ids(array $target_control_ids, array $current_control_ids): array
{
    $dupes = array_flip(ce_control_lifecycle_find_duplicate_target_controls($target_control_ids, $current_control_ids));

    return array_values(array_filter(
        ce_control_lifecycle_filter_control_ids($target_control_ids),
        static fn (int $id): bool => !isset($dupes[$id])
    ));
}

/**
 * P6.2b — reject target controls that overlap current baseline.
 *
 * @param int[] $target_control_ids
 * @return array{error: string, message: string, duplicate_ids: int[]}|null
 */
function ce_control_lifecycle_validate_target_control_ids(
    int $internal_risk_id,
    array $target_control_ids,
    ?int $mitigation_id = null
): ?array {
    global $lang;

    $target_control_ids = ce_control_lifecycle_filter_control_ids($target_control_ids);
    if ($target_control_ids === []) {
        return null;
    }

    if (function_exists('ce_lifecycle_sync_enabled') && ce_lifecycle_sync_enabled()) {
        return null;
    }

    $current_ids = ce_control_lifecycle_current_control_ids($internal_risk_id, $mitigation_id);
    $dupes = ce_control_lifecycle_find_duplicate_target_controls($target_control_ids, $current_ids);
    if ($dupes === []) {
        return null;
    }

    return [
        'error' => CE_LIFECYCLE_ERR_DUPLICATE_TARGET,
        'message' => $lang['TargetControlDuplicateBlocked']
            ?? 'Control already exists in Current. Use effectiveness improvement instead.',
        'duplicate_ids' => $dupes,
    ];
}

/**
 * Block invalid target-tab mutations (current-layer edits, baseline CE reduction, duplicate IDs).
 *
 * @param int[]|null $current_control_ids
 * @return string|null Error message when blocked; null when allowed.
 */
function ce_control_lifecycle_block_invalid_target_changes(
    string $control_source,
    string $tab_context,
    ?float $new_ce_l = null,
    ?float $new_ce_i = null,
    ?float $baseline_ce_l = null,
    ?float $baseline_ce_i = null,
    ?int $control_id = null,
    ?array $current_control_ids = null
): ?string {
    global $lang;

    $ctx = ce_control_lifecycle_normalize_context($tab_context, CE_STATUS_PLANNED);
    if ($ctx['tab_context'] !== CE_TAB_TARGET_RISK) {
        return null;
    }

    if ($control_source === CE_STATUS_CURRENT || $control_source === 'current') {
        return $lang['CannotModifyCurrentControlsFromTargetTab']
            ?? ($lang['CurrentControlsMitigationTabOnly'] ?? 'Current controls can only be edited in the Mitigation tab');
    }

    if ($control_id !== null && $control_id > 0 && is_array($current_control_ids)) {
        if (in_array($control_id, ce_control_lifecycle_filter_control_ids($current_control_ids), true)) {
            return $lang['TargetControlDuplicateBlocked']
                ?? 'Control already exists in Current. Use effectiveness improvement instead.';
        }
    }

    if (!function_exists('ce_target_degradation_allowed')) {
        if (file_exists(realpath(__DIR__ . '/ce_target_policy.php'))) {
            require_once realpath(__DIR__ . '/ce_target_policy.php');
        }
    }

    if (function_exists('ce_target_degradation_allowed') && ce_target_degradation_allowed()) {
        return null;
    }

    if ($new_ce_l !== null && $baseline_ce_l !== null && $new_ce_l + 1e-9 < $baseline_ce_l) {
        return $lang['TargetCeNonDegradationBlocked']
            ?? 'Target CE cannot be lower than current baseline (non-degradation rule)';
    }
    if ($new_ce_i !== null && $baseline_ce_i !== null && $new_ce_i + 1e-9 < $baseline_ce_i) {
        return $lang['TargetCeNonDegradationBlocked']
            ?? 'Target CE cannot be lower than current baseline (non-degradation rule)';
    }

    return null;
}

/**
 * @param array<int|string>|string $ids
 * @return int[]
 */
function ce_control_lifecycle_filter_control_ids($ids): array
{
    if (!is_array($ids)) {
        $ids = explode(',', (string) $ids);
    }

    return array_values(array_unique(array_filter(array_map('intval', $ids), static function (int $id): bool {
        return $id > 0;
    })));
}

/**
 * True when current-control mutations must be blocked (approved review cycle).
 */
function ce_control_lifecycle_current_controls_locked(int $internal_risk_id): bool
{
    if ($internal_risk_id <= 0) {
        return false;
    }

    if (!function_exists('ce_guard_snapshot_current_controls_locked')) {
        require_once realpath(__DIR__ . '/ce_guard_snapshot.php');
    }
    if (ce_guard_snapshot_should_use()) {
        return ce_guard_snapshot_current_controls_locked($internal_risk_id);
    }

    if (!function_exists('ce_risk_current_controls_mutation_blocked')) {
        if (file_exists(realpath(__DIR__ . '/ce_risk_control_snapshot.php'))) {
            require_once realpath(__DIR__ . '/ce_risk_control_snapshot.php');
        }
    }

    return function_exists('ce_risk_current_controls_mutation_blocked')
        && ce_risk_current_controls_mutation_blocked($internal_risk_id) !== null;
}

/**
 * @return int|null Block message when current controls cannot be edited; null when allowed.
 */
function ce_control_lifecycle_block_current_mutation(int $internal_risk_id): ?string
{
    if ($internal_risk_id <= 0) {
        return null;
    }

    if (!function_exists('ce_guard_snapshot_block_current_mutation')) {
        require_once realpath(__DIR__ . '/ce_guard_snapshot.php');
    }
    if (function_exists('ce_lifecycle_sync_enabled') && ce_lifecycle_sync_enabled()) {
        if (!function_exists('ce_lifecycle_enforce_edit_lock')) {
            require_once realpath(__DIR__ . '/ce_lifecycle_sync.php');
        }
        $lock = ce_lifecycle_enforce_edit_lock($internal_risk_id);
        if (!$lock['allow_current']) {
            return $lock['reason'] ?? 'Current controls cannot be edited in this lifecycle phase.';
        }
    }
    if (ce_guard_snapshot_should_use()) {
        $blocked = ce_guard_snapshot_block_current_mutation($internal_risk_id);
        if ($blocked !== null) {
            return $blocked;
        }

        return null;
    }

    if (!function_exists('ce_risk_current_controls_mutation_blocked')) {
        if (file_exists(realpath(__DIR__ . '/ce_risk_control_snapshot.php'))) {
            require_once realpath(__DIR__ . '/ce_risk_control_snapshot.php');
        }
    }

    if (!function_exists('ce_risk_current_controls_mutation_blocked')) {
        return null;
    }

    return ce_risk_current_controls_mutation_blocked($internal_risk_id);
}

/**
 * P6.1b lifecycle — canonical control_state for planning layers (distinct from RCE status).
 */
const CE_CONTROL_STATE_SUGGESTED = 'suggested';
const CE_CONTROL_STATE_PLANNED = 'planned';
const CE_CONTROL_STATE_PROPOSAL = 'proposal';
const CE_CONTROL_STATE_APPROVED = 'approved';
const CE_CONTROL_STATE_ACTIVE = 'active';

const CE_TARGET_CE_MAX_FRACTION = 0.90;

/**
 * Whether a control_state row contributes to target CE calculation.
 */
function ce_control_state_in_target_ce(string $state): bool
{
    if ($state === CE_CONTROL_STATE_PLANNED) {
        return true;
    }
    if ($state === CE_CONTROL_STATE_APPROVED && ce_target_include_pre_approved_controls()) {
        return true;
    }

    return false;
}

/**
 * Whether a control_state row contributes to current CE calculation.
 */
function ce_control_state_in_current_ce(string $state): bool
{
    return $state === CE_CONTROL_STATE_ACTIVE;
}

/**
 * Include approved (not yet active) proposals in target CE projection.
 */
function ce_target_include_pre_approved_controls(): bool
{
    if (!function_exists('get_setting')) {
        return false;
    }
    $raw = get_setting('ce_target_include_pre_approved');

    return $raw === '1' || $raw === 'true' || $raw === 'yes';
}

/**
 * @param array<string, mixed> $row
 */
function ce_control_state_tag_row(array $row, string $state): array
{
    $row['control_state'] = $state;

    return $row;
}

/**
 * Audit log for target planning lifecycle events (ISO traceability).
 *
 * @param array<string, mixed> $meta
 */
function ce_target_planning_audit_log(
    int $risk_display_id,
    int $user_id,
    string $action,
    array $meta = []
): void {
    if (!function_exists('write_log') || $risk_display_id <= 0) {
        return;
    }

    $detail = 'Target planning: ' . $action;
    if ($meta !== []) {
        $detail .= ' ' . json_encode($meta, JSON_UNESCAPED_UNICODE);
    }

    write_log($risk_display_id, $user_id, $detail, 'risk');
}
