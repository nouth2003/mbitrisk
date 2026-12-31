<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

require_once __DIR__ . '/ce_panel_registry.php';

function ce_panel_audit_stats_reset(): void
{
    $GLOBALS['ce_panel_audit_stats'] = [
        'audits' => 0,
        'panel_audit_ms' => 0.0,
        'not_rendered' => 0,
        'hidden' => 0,
        'disabled' => 0,
    ];
}

/**
 * @return array<string, mixed>
 */
function ce_panel_audit_stats(): array
{
    if (!isset($GLOBALS['ce_panel_audit_stats']) || !is_array($GLOBALS['ce_panel_audit_stats'])) {
        ce_panel_audit_stats_reset();
    }

    return $GLOBALS['ce_panel_audit_stats'];
}

/**
 * @return array<string, mixed>
 */
function ce_panel_audit_merge_profiler_report(array $report): array
{
    if (!ce_panel_audit_enabled()) {
        return $report;
    }

    $stats = ce_panel_audit_stats();
    $report['panel_audit'] = [
        'audits' => (int) ($stats['audits'] ?? 0),
        'panel_audit_ms' => round((float) ($stats['panel_audit_ms'] ?? 0.0), 2),
        'not_rendered' => (int) ($stats['not_rendered'] ?? 0),
        'hidden' => (int) ($stats['hidden'] ?? 0),
        'disabled' => (int) ($stats['disabled'] ?? 0),
    ];

    return $report;
}

/**
 * Capture full CE panel HTML for audit (summary + controls footer).
 */
function ce_panel_audit_capture_html(int $risk_id, string $tab, string $mode): string
{
    if (!function_exists('ce_hydration_risk_row')) {
        require_once __DIR__ . '/ce_hydration.php';
    }
    if (!function_exists('display_mitigation_tab_ce_footer')) {
        require_once __DIR__ . '/display.php';
    }

    $row = ce_hydration_risk_row($risk_id);
    if ($row === null) {
        return '';
    }

    $ctx = ce_panel_audit_render_context($tab, $mode);
    $tab_context = $ctx['tab_context'];
    $status = $ctx['status'];
    $mode = ce_panel_audit_normalize_mode($mode);
    $audit_tab = ce_panel_audit_normalize_tab($tab);

    $GLOBALS['ce_deferral_skip_compute'] = true;
    $GLOBALS['ce_light_render'] = false;
    if (function_exists('ce_render_safe_disable')) {
        ce_render_safe_disable();
    }
    if (function_exists('ce_compute_deferral_bootstrap')) {
        require_once __DIR__ . '/ce_compute_deferral.php';
        ce_active_tab_set($tab_context, '');
        ce_render_context_push($tab_context);
    }

    if (function_exists('ce_hydration_preload_for_risk')) {
        ce_hydration_preload_for_risk($risk_id);
    }

    $mitigation_meta = ce_hydration_mitigation_meta_from_row($risk_id, $row);
    $mitigation_controls = $mitigation_meta['mitigation_controls'];
    $mitigation_id = $mitigation_meta['mitigation_id'];

    ob_start();
    if ($audit_tab === 'target_risk') {
        $after_card = ce_hydration_target_after_risk_flow_card_callback(
            $risk_id,
            $mode,
            $row,
            $mitigation_controls,
            $mitigation_id
        );
        ce_hydration_render_summary_section(
            $risk_id,
            $mitigation_controls,
            $mitigation_id,
            'target_risk',
            $mode,
            'planned',
            $after_card
        );
        display_target_tab_ce_footer($risk_id, $mitigation_controls, $mitigation_id, $mode);
    } else {
        $after_card = ce_hydration_mitigation_after_risk_flow_card_callback($risk_id, $mode, $row);
        ce_hydration_render_summary_section(
            $risk_id,
            $mitigation_controls,
            $mitigation_id,
            'mitigation',
            $mode,
            'current',
            $after_card
        );
        display_mitigation_tab_ce_footer($risk_id, $mitigation_controls, $mitigation_id, 'current', $mode);
    }

    $html = (string) ob_get_clean();

    if (function_exists('ce_render_context_pop')) {
        ce_render_context_pop();
    }

    return $html;
}

/**
 * @return list<string>
 */
function ce_extract_panel_ids_from_html(string $html): array
{
    if ($html === '') {
        return [];
    }

    if (!preg_match_all('/\sdata-ce-audit-panel=(["\'])([^"\']+)\1/i', $html, $matches)) {
        return [];
    }

    $ids = [];
    foreach ($matches[2] as $id) {
        $id = trim((string) $id);
        if ($id !== '') {
            $ids[$id] = $id;
        }
    }

    return array_values($ids);
}

function ce_panel_audit_class_prefix(): string
{
    static $prefix = null;
    if ($prefix !== null) {
        return $prefix;
    }

    $ui = __DIR__ . '/ce_mitigation_controls_ui.php';
    if (is_readable($ui)) {
        $chunk = (string) file_get_contents($ui, false, null, 0, 250000);
        if (preg_match("/class='(risk[^']+-card)/", $chunk, $m)) {
            $prefix = (string) $m[1];

            return $prefix;
        }
    }

    $prefix = 'risk-score-card';

    return $prefix;
}

function ce_panel_audit_selector_map(string $tab): array
{
    $tab = ce_panel_audit_normalize_tab($tab);
    $p = ce_panel_audit_class_prefix();

    return [
        'mitigation_risk' => [
            'risk_summary' => 'mitigation-ce-summary-panel',
            'current_controls' => 'mitigation-ce-unified-panel',
            'control_effectiveness' => 'risk-flow-card__controls',
            'control_effectiveness_editor' => 'mitigation-ce-editor-wrap',
            'add_control' => 'mitigation-ce-link-controls',
            'risk_score' => 'ce-explain-panel',
        ],
        'target_risk' => [
            'target_summary' => 'mitigation-ce-summary-panel',
            'target_controls' => 'mitigation-ce-unified-panel',
            'target_effectiveness' => 'risk-flow-card__controls',
            'target_effectiveness_editor' => 'risk-flow-editor-wrap',
            'add_target_control' => 'mitigation-ce-link-controls',
            'target_score' => 'ce-explain-panel',
        ],
    ][$tab] ?? [];
}

function ce_audit_rendered_panels(int $risk_id, string $tab, string $mode): array
{
    $html = ce_panel_audit_capture_html($risk_id, $tab, $mode);

    return ce_panel_audit_detect_rendered_panels($html, $tab);
}

function ce_detect_rendered_panels(int $risk_id, string $tab, string $mode): array
{
    return ce_audit_rendered_panels($risk_id, $tab, $mode);
}

/**
 *
 * @return list<string>
 */
function ce_panel_audit_detect_rendered_panels(string $html, string $tab): array
{
    $found = [];
    foreach (ce_extract_panel_ids_from_html($html) as $id) {
        $found[$id] = $id;
    }

    foreach (ce_panel_audit_selector_map($tab) as $panel => $needle) {
        if (isset($found[$panel])) {
            continue;
        }
        if ($needle !== '' && preg_match('/class=(["\'])[^"\']*\\b' . preg_quote($needle, '/') . '\\b/i', $html)) {
            $found[$panel] = $panel;
        }
    }

    return array_values($found);
}

function ce_dom_has_class(string $panel, string $class, string $html = ''): bool
{
    if ($html === '') {
        return false;
    }

    return (bool) preg_match(
        '/data-ce-audit-panel=(["\'])' . preg_quote($panel, '/') . '\\1[^>]*class=(["\'])[^"\']*\\b' . preg_quote($class, '/') . '\\b/i',
        $html
    );
}

function ce_panel_is_visible(string $panel, string $html = ''): bool
{
    if ($html === '') {
        return true;
    }

    if (ce_dom_has_class($panel, 'd-none', $html) || ce_dom_has_class($panel, 'hidden', $html)
        || ce_dom_has_class($panel, 'visually-hidden', $html)) {
        return false;
    }

    $index = ce_panel_audit_dom_index($html);
    if (isset($index[$panel])) {
        return empty($index[$panel]['hidden']);
    }

    foreach (ce_panel_audit_selector_map('mitigation_risk') + ce_panel_audit_selector_map('target_risk') as $id => $needle) {
        if ($id !== $panel || $needle === '') {
            continue;
        }
        if (!preg_match('/class=(["\'])[^"\']*\\b' . preg_quote($needle, '/') . '\\b[^"\']*\\1/i', $html, $m)) {
            return false;
        }
        $classes = $m[0];
        if (preg_match('/\\b(d-none|hidden|visually-hidden)\\b/i', $classes)) {
            return false;
        }
        if (preg_match('/\\bcollapse\\b/i', $classes) && !preg_match('/\\bshow\\b/i', $classes)) {
            return false;
        }

        return true;
    }

    return true;
}

/**
 * @return array<string, array<string, mixed>>
 */
function ce_panel_audit_dom_index(string $html): array
{
    $index = [];
    if ($html === '' || !class_exists('DOMDocument')) {
        return $index;
    }

    $prev = libxml_use_internal_errors(true);
    $dom = new DOMDocument();
    if (@$dom->loadHTML('<?xml encoding="utf-8"?><div id="ce-audit-root">' . $html . '</div>') === false) {
        libxml_clear_errors();
        libxml_use_internal_errors($prev);

        return $index;
    }
    libxml_clear_errors();
    libxml_use_internal_errors($prev);

    $xpath = new DOMXPath($dom);
    $nodes = $xpath->query('//*[@data-ce-audit-panel]');
    if ($nodes === false) {
        return $index;
    }

    foreach ($nodes as $node) {
        if (!$node instanceof DOMElement) {
            continue;
        }
        $panel = trim($node->getAttribute('data-ce-audit-panel'));
        if ($panel === '') {
            continue;
        }
        $index[$panel] = [
            'node' => $node,
            'hidden' => ce_panel_audit_node_hidden($node),
        ];
    }

    return $index;
}

function ce_panel_audit_node_hidden(DOMElement $node): bool
{
    $hidden_classes = ['d-none', 'hidden', 'visually-hidden', 'invisible'];
    $cur = $node;
    while ($cur instanceof DOMElement) {
        $class = ' ' . strtolower($cur->getAttribute('class')) . ' ';
        foreach ($hidden_classes as $hc) {
            if (str_contains($class, ' ' . $hc . ' ')) {
                return true;
            }
        }
        if ($cur->getAttribute('aria-hidden') === 'true' && !str_contains($class, ' collapse ')) {
            return true;
        }
        if (str_contains($class, ' collapse ') && !str_contains($class, ' show ')) {
            return true;
        }
        $parent = $cur->parentNode;
        $cur = ($parent instanceof DOMElement) ? $parent : null;
    }

    return false;
}

/**
 * @param array<string, mixed> $state
 */
function ce_panel_is_enabled(string $panel, array $state): bool
{
    if ($state === [] || !isset($state['can_edit'])) {
        return false;
    }

    if (ce_panel_audit_is_editor_panel($panel) || ce_panel_audit_is_add_panel($panel)) {
        if (empty($state['can_edit'])) {
            return false;
        }
        if (!empty($state['controls_locked'])) {
            return false;
        }
        if (!empty($state['controls_readonly'])) {
            return false;
        }
    }

    return true;
}

/**
 * @param array<string, mixed> $panel_report
 */
function ce_panel_classify_root_cause(array $panel_report): string
{
    $reason = (string) ($panel_report['reason'] ?? '');

    if ($reason === 'NOT_RENDERED') {
        return 'RENDER_PIPELINE';
    }

    if ($reason === 'STATE_MISSING') {
        return 'HYDRATION_STATE';
    }

    if ($reason === 'DISABLED_BY_GUARD') {
        $render = (string) ($panel_report['guard_hash_render'] ?? '');
        $full = (string) ($panel_report['guard_hash_full'] ?? '');
        if ($render !== '' && $full !== '' && $render !== $full) {
            return 'GUARD_MISMATCH';
        }

        return 'GUARD_LOGIC';
    }

    if ($reason === 'HIDDEN_BY_UI') {
        return 'FRONTEND_STATE';
    }

    return 'UNKNOWN';
}

/**
 * @param array<string, mixed> $state
 */
function ce_panel_audit_state_complete(array $state): bool
{
    $required = ['can_edit', 'controls_locked', 'controls_readonly', 'user_can_edit'];

    foreach ($required as $key) {
        if (!array_key_exists($key, $state)) {
            return false;
        }
    }

    return true;
}

/**
 * @return array<string, mixed>
 */
function ce_panel_audit(int $risk_id, string $tab, string $mode): array
{
    $t0 = microtime(true);
    ce_panel_audit_stats();
    $GLOBALS['ce_panel_audit_stats']['audits'] = (int) ($GLOBALS['ce_panel_audit_stats']['audits'] ?? 0) + 1;

    if (!function_exists('ce_profiler_start')) {
        require_once __DIR__ . '/ce_profiler.php';
    }
    ce_profiler_start('panel_audit', CE_PROFILER_TAG_CE_CORE, ['risk_id' => $risk_id]);

    try {
        $tab = ce_panel_audit_normalize_tab($tab);
        $mode = ce_panel_audit_normalize_mode($mode);
        $expected = ce_panel_audit_expected_for($tab, $mode);
        $render_ctx = ce_panel_audit_render_context($tab, $mode);

        if (!function_exists('ce_state_reconcile_full_ui_state')) {
            require_once __DIR__ . '/ce_state_reconcile.php';
        }

        $state = ce_state_reconcile_full_ui_state(
            $risk_id,
            $render_ctx['tab_context'],
            $render_ctx['status'],
            $mode
        );

        $guard_hash_render = '';
        $guard_hash_full = '';
        if (function_exists('ce_state_reconcile_render_hash')) {
            $guard_hash_render = ce_state_reconcile_render_hash(
                $risk_id,
                $render_ctx['tab_context'],
                $render_ctx['status'],
                $mode
            );
        }
        if (function_exists('ce_state_reconcile_full_hash')) {
            $guard_hash_full = ce_state_reconcile_full_hash(
                $risk_id,
                $render_ctx['tab_context'],
                $render_ctx['status'],
                $mode
            );
        }

        $html = ce_panel_audit_capture_html($risk_id, $tab, $mode);
        $rendered = ce_panel_audit_detect_rendered_panels($html, $tab);
        $dom_index = ce_panel_audit_dom_index($html);

        $guard_mismatch = false;
        if (function_exists('ce_state_reconcile_hashes_match')) {
            $guard_mismatch = !ce_state_reconcile_hashes_match(
                $risk_id,
                $render_ctx['tab_context'],
                $render_ctx['status'],
                $mode
            );
        }

        $state_missing = !ce_panel_audit_state_complete($state);
        $panels = [];

        foreach ($expected as $panel) {
            $exists = in_array($panel, $rendered, true);
            if ($exists) {
                if (isset($dom_index[$panel])) {
                    $visible = empty($dom_index[$panel]['hidden']);
                } else {
                    $visible = ce_panel_is_visible($panel, $html);
                }
            } else {
                $visible = false;
            }
            $enabled = ce_panel_is_enabled($panel, $state);
            $reason = null;

            if ($state_missing) {
                $reason = 'STATE_MISSING';
            } elseif (!$exists) {
                $reason = 'NOT_RENDERED';
                $GLOBALS['ce_panel_audit_stats']['not_rendered'] = (int) ($GLOBALS['ce_panel_audit_stats']['not_rendered'] ?? 0) + 1;
            } elseif (!$visible) {
                $reason = 'HIDDEN_BY_UI';
                $GLOBALS['ce_panel_audit_stats']['hidden'] = (int) ($GLOBALS['ce_panel_audit_stats']['hidden'] ?? 0) + 1;
            } elseif (!$enabled && (ce_panel_audit_is_editor_panel($panel) || ce_panel_audit_is_add_panel($panel))) {
                $reason = 'DISABLED_BY_GUARD';
                $GLOBALS['ce_panel_audit_stats']['disabled'] = (int) ($GLOBALS['ce_panel_audit_stats']['disabled'] ?? 0) + 1;
            }

            $panel_row = [
                'expected' => true,
                'rendered' => $exists,
                'visible' => $exists ? $visible : false,
                'enabled' => $exists ? $enabled : false,
                'reason' => $reason,
                'guard_hash_render' => $guard_hash_render,
                'guard_hash_full' => $guard_hash_full,
                'state' => $state,
            ];
            $panel_row['root_cause'] = ce_panel_classify_root_cause($panel_row);
            $panels[$panel] = $panel_row;
        }

        $elapsed = (microtime(true) - $t0) * 1000.0;
        $GLOBALS['ce_panel_audit_stats']['panel_audit_ms'] = (float) ($GLOBALS['ce_panel_audit_stats']['panel_audit_ms'] ?? 0) + $elapsed;

        return [
            'ok' => true,
            'risk_id' => $risk_id,
            'tab' => $tab,
            'mode' => $mode,
            'tab_context' => $render_ctx['tab_context'],
            'status' => $render_ctx['status'],
            'guard_mismatch' => $guard_mismatch,
            'guard_hash_render' => $guard_hash_render,
            'guard_hash_full' => $guard_hash_full,
            'state_missing' => $state_missing,
            'state' => $state,
            'rendered_panels' => $rendered,
            'panels' => $panels,
            'elapsed_ms' => round($elapsed, 2),
        ];
    } finally {
        ce_profiler_end('panel_audit');
    }
}

/**
 * GET /api/management/risk/ce/audit-panels
 */
function api_ce_audit_panels()
{
    global $lang, $escaper;

    if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
        return json_response(405, $escaper->escapeHtml($lang['InvalidRequest'] ?? 'Invalid request.'), null);
    }

    $risk_id = (int) ($_GET['risk_id'] ?? $_GET['id'] ?? 0);
    $tab = (string) ($_GET['tab'] ?? $_GET['tab_context'] ?? 'mitigation_risk');
    $mode = (string) ($_GET['mode'] ?? 'view');

    if ($risk_id <= 0) {
        return json_response(400, $escaper->escapeHtml($lang['YouNeedToSpecifyAnIdParameter'] ?? 'Invalid id.'), null);
    }

    if (function_exists('api_guard_risk_view')) {
        api_guard_risk_view($risk_id);
    } elseif (!check_risk_access_permission($risk_id)) {
        return json_response(403, $escaper->escapeHtml($lang['NoPermission'] ?? 'Permission denied.'), null);
    }

    if (!ce_panel_audit_enabled()) {
        return json_response(503, $escaper->escapeHtml($lang['FeatureDisabled'] ?? 'Feature disabled.'), ['enabled' => false]);
    }

    if (function_exists('ce_settings_snapshot_preload_for_render')) {
        require_once realpath(__DIR__ . '/ce_settings_cache.php');
        ce_settings_snapshot_preload_for_render();
    }

    $result = ce_panel_audit($risk_id, $tab, $mode);

    return json_response(200, '', $result);
}

function ce_panel_audit_emit_script_once(): void
{
    static $once = false;
    if ($once || !ce_panel_audit_enabled()) {
        return;
    }
    $once = true;

    $ver = defined('APP_VERSION') ? APP_VERSION : '1';
    $src = defined('BASE_URL') ? (BASE_URL . '/js/simplerisk/pages/ce_panel_audit.js') : '/js/simplerisk/pages/ce_panel_audit.js';
    $src .= '?v=' . rawurlencode($ver);
    echo "<script src='" . htmlspecialchars($src, ENT_QUOTES, 'UTF-8') . "'></script>";
}
