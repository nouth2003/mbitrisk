<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

/**
 * P6.4f — state reconciliation between render snapshot and hydrated full state.
 */

function ce_state_reconcile_enabled(): bool
{
    if (!empty($GLOBALS['ce_state_reconcile_force'])) {
        return true;
    }
    if (!empty($GLOBALS['ce_settings_snapshot_loaded']) && is_array($GLOBALS['ce_settings_snapshot'] ?? null)) {
        return ($GLOBALS['ce_settings_snapshot']['ce_state_reconcile_enabled'] ?? '1') !== '0';
    }
    if (isset($GLOBALS['setting_ce_state_reconcile_enabled'])) {
        return $GLOBALS['setting_ce_state_reconcile_enabled'] !== '0';
    }

    return true;
}

function ce_state_reconcile_stats_reset(): void
{
    $GLOBALS['ce_state_reconcile_stats'] = [
        'hash_computes' => 0,
        'reconcile_payloads' => 0,
        'mismatches_detected' => 0,
    ];
}

/**
 * @return array<string, mixed>
 */
function ce_state_reconcile_stats(): array
{
    if (!isset($GLOBALS['ce_state_reconcile_stats']) || !is_array($GLOBALS['ce_state_reconcile_stats'])) {
        ce_state_reconcile_stats_reset();
    }

    return $GLOBALS['ce_state_reconcile_stats'];
}

/**
 * @return array<string, mixed>
 */
function ce_state_reconcile_merge_profiler_report(array $report): array
{
    if (!ce_state_reconcile_enabled()) {
        return $report;
    }

    $stats = ce_state_reconcile_stats();
    $report['state_reconcile'] = [
        'hash_computes' => (int) ($stats['hash_computes'] ?? 0),
        'reconcile_payloads' => (int) ($stats['reconcile_payloads'] ?? 0),
        'mismatches_detected' => (int) ($stats['mismatches_detected'] ?? 0),
    ];

    return $report;
}

/**
 * Normalize UI guard state for stable hashing.
 *
 * @param array<string, mixed> $flags
 * @return array<string, mixed>
 */
function ce_state_reconcile_canonical(array $flags): array
{
    if (function_exists('ce_guard_normalize')) {
        require_once realpath(__DIR__ . '/ce_guard.php');
        $flags = ce_guard_normalize($flags);
    }

    return [
        'can_edit' => !empty($flags['can_edit']),
        'user_can_edit' => !empty($flags['user_can_edit']),
        'controls_readonly' => !empty($flags['controls_readonly']),
        'controls_locked' => !empty($flags['controls_locked']),
        'lifecycle_phase' => (string) ($flags['lifecycle_phase'] ?? 'current'),
        'sync_path' => (string) ($flags['sync_path'] ?? ''),
    ];
}

/**
 * @param array<string, mixed> $canonical
 */
function ce_state_reconcile_hash(array $canonical): string
{
    ce_state_reconcile_stats();
    $GLOBALS['ce_state_reconcile_stats']['hash_computes'] = (int) ($GLOBALS['ce_state_reconcile_stats']['hash_computes'] ?? 0) + 1;

    ksort($canonical);
    $json = json_encode($canonical, JSON_THROW_ON_ERROR);

    return substr(hash('xxh128', $json), 0, 16);
}

/**
 * Snapshot-based UI state (render / light path).
 *
 * @return array<string, mixed>
 */
function ce_state_reconcile_snapshot_ui_state(int $display_risk_id, string $tab_context, string $status, string $mode): array
{
    if (!function_exists('ce_guard_ui_resolve_state')) {
        require_once realpath(__DIR__ . '/ce_guard_snapshot.php');
    }

    return ce_guard_ui_resolve_state($display_risk_id, $tab_context, $status, $mode);
}

/**
 * Full DB UI state (hydration / post-compute truth).
 *
 * @return array<string, mixed>
 */
function ce_state_reconcile_full_ui_state(int $display_risk_id, string $tab_context, string $status, string $mode): array
{
    if (!function_exists('ce_guard_ui_resolve_state')) {
        require_once realpath(__DIR__ . '/ce_guard_snapshot.php');
    }

    return ce_guard_ui_resolve_state($display_risk_id, $tab_context, $status, $mode);
}

/**
 * Hash for render-phase snapshot state.
 */
function ce_state_reconcile_render_hash(int $display_risk_id, string $tab_context, string $status, string $mode): string
{
    if (!ce_state_reconcile_enabled()) {
        return '';
    }

    return ce_state_reconcile_hash(
        ce_state_reconcile_canonical(
            ce_state_reconcile_snapshot_ui_state($display_risk_id, $tab_context, $status, $mode)
        )
    );
}

/**
 * Hash for hydration full-state truth.
 */
function ce_state_reconcile_full_hash(int $display_risk_id, string $tab_context, string $status, string $mode): string
{
    if (!ce_state_reconcile_enabled()) {
        return '';
    }

    return ce_state_reconcile_hash(
        ce_state_reconcile_canonical(
            ce_state_reconcile_full_ui_state($display_risk_id, $tab_context, $status, $mode)
        )
    );
}

/**
 * JSON payload fields for hydrate-panel API.
 *
 * @return array{guard_hash: string, state: array<string, mixed>}
 */
function ce_state_reconcile_hydrate_payload(int $display_risk_id, string $tab_context, string $status, string $mode): array
{
    ce_state_reconcile_stats();
    $GLOBALS['ce_state_reconcile_stats']['reconcile_payloads'] = (int) ($GLOBALS['ce_state_reconcile_stats']['reconcile_payloads'] ?? 0) + 1;

    $state = ce_state_reconcile_full_ui_state($display_risk_id, $tab_context, $status, $mode);

    return [
        'guard_hash' => ce_state_reconcile_hash(ce_state_reconcile_canonical($state)),
        'state' => $state,
    ];
}

/**
 * Compare render hash with full hash (tests / diagnostics).
 */
function ce_state_reconcile_hashes_match(int $display_risk_id, string $tab_context, string $status, string $mode): bool
{
    $render = ce_state_reconcile_render_hash($display_risk_id, $tab_context, $status, $mode);
    $full = ce_state_reconcile_full_hash($display_risk_id, $tab_context, $status, $mode);

    return $render !== '' && $render === $full;
}

/**
 * Extra data-* attrs for placeholders (includes guard hash).
 *
 * @return array<string, string>
 */
function ce_state_reconcile_placeholder_attrs(int $display_risk_id, string $tab_context, string $status, string $mode): array
{
    if (!ce_state_reconcile_enabled()) {
        return [];
    }

    $hash = ce_state_reconcile_render_hash($display_risk_id, $tab_context, $status, $mode);
    if ($hash === '') {
        return [];
    }

    return [
        'data-guard-hash' => $hash,
    ];
}

/**
 * Hidden ce-root marker for client reconciliation (emit once per page).
 */
function ce_state_reconcile_emit_root_once(int $display_risk_id, string $tab_context, string $status, string $mode): void
{
    static $emitted = false;
    if ($emitted || !ce_state_reconcile_enabled() || $display_risk_id <= 0) {
        return;
    }

    global $escaper;
    $emitted = true;

    // Inactive-tab placeholders may emit before the edited tab; anchor ce-root to the edit request.
    $edit_action = (string) ($GLOBALS['ce_edit_action'] ?? '');
    if ($edit_action !== '' && strncmp($edit_action, 'edit', 4) === 0) {
        $mode = 'edit';
        if (function_exists('ce_active_tab_get')) {
            $active_tab = ce_active_tab_get();
            if ($active_tab !== '') {
                $tab_context = $active_tab;
            }
            if ($active_tab === 'target_risk') {
                $status = 'planned';
            } elseif ($active_tab === 'mitigation') {
                $status = 'current';
            }
        }
    }

    $hash = ce_state_reconcile_render_hash($display_risk_id, $tab_context, $status, $mode);
    if ($hash === '') {
        return;
    }

    echo "<div id='ce-root' class='ce-state-root visually-hidden' aria-hidden='true'"
        . " data-guard-hash='" . $escaper->escapeHtml($hash) . "'"
        . " data-risk-id='" . (int) $display_risk_id . "'"
        . " data-ce-tab='" . $escaper->escapeHtml($tab_context) . "'"
        . " data-ce-status='" . $escaper->escapeHtml($status) . "'"
        . " data-ce-mode='" . $escaper->escapeHtml($mode) . "'></div>";
}

/**
 * data-guard-hash attribute for unified panel (full render path).
 */
function ce_state_reconcile_panel_guard_hash_attr(array $ctx): string
{
    if (!ce_state_reconcile_enabled()) {
        return '';
    }

    global $escaper;
    $display_id = (int) ($ctx['risk_display_id'] ?? 0);
    if ($display_id <= 0) {
        return '';
    }

    $hash = ce_state_reconcile_render_hash(
        $display_id,
        (string) ($ctx['tab_context'] ?? 'mitigation'),
        (string) ($ctx['status'] ?? 'current'),
        (string) ($ctx['mode'] ?? 'view')
    );
    if ($hash === '') {
        return '';
    }

    return " data-guard-hash='" . $escaper->escapeHtml($hash) . "'";
}
