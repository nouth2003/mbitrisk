<?php

declare(strict_types=1);

require_once __DIR__ . '/ce_p7_control_suggestion_engine.php';
require_once __DIR__ . '/ce_profiler.php';

/**
 * GET/POST P7 control suggestions for a risk.
 */
function api_p7_control_suggestions()
{
    global $lang, $escaper;

    ce_profiler_start_request([
        'context' => 'p7',
        'request_id' => uniqid('ceprof_', true),
    ]);

    $risk_id = (int) get_param('GET', 'id', get_param('GET', 'risk_id', get_param('POST', 'id', 0)));
    if ($risk_id <= 0) {
        return json_response(400, $escaper->escapeHtml($lang['InvalidParameters'] ?? 'Invalid parameters.'), []);
    }
    if (ce_profiler_is_active()) {
        $GLOBALS['ce_profiler']['risk_id'] = $risk_id;
        $GLOBALS['ce_profiler']['context_hash'] = ce_profiler_build_context_hash();
    }

    if (function_exists('api_guard_risk_mitigation_tab')) {
        api_guard_risk_mitigation_tab($risk_id);
    }

    $enabled = ce_p7_parse_enabled_patterns();
    $data = ce_p7_suggest_for_risk($risk_id, $enabled);
    if ($data === false) {
        return json_response(400, $escaper->escapeHtml($lang['InvalidRiskID'] ?? 'Invalid risk ID.'), []);
    }

    return json_response(200, '', $data);
}

/**
 * POST simulate with toggled ghost suggestions.
 */
function api_p7_control_suggestions_simulate()
{
    global $lang, $escaper;

    ce_profiler_start_request([
        'context' => 'p7',
        'request_id' => uniqid('ceprof_', true),
    ]);

    $risk_id = (int) get_param('POST', 'id', get_param('POST', 'risk_id', get_param('GET', 'id', 0)));
    if ($risk_id <= 0) {
        return json_response(400, $escaper->escapeHtml($lang['InvalidParameters'] ?? 'Invalid parameters.'), []);
    }
    if (ce_profiler_is_active()) {
        $GLOBALS['ce_profiler']['risk_id'] = $risk_id;
        $GLOBALS['ce_profiler']['context_hash'] = ce_profiler_build_context_hash();
    }

    if (function_exists('api_guard_risk_mitigation_tab')) {
        api_guard_risk_mitigation_tab($risk_id);
    }

    $enabled = ce_p7_parse_enabled_patterns();
    $data = ce_p7_suggest_for_risk($risk_id, $enabled);
    if ($data === false) {
        return json_response(400, $escaper->escapeHtml($lang['InvalidRiskID'] ?? 'Invalid risk ID.'), []);
    }

    $ghost_rows = ce_p7_ghost_planned_rows((array) ($data['active_suggestions'] ?? []));
    $data['ghost_controls'] = $ghost_rows;

    $simulation = ce_p7_simulate_ghost_impact($risk_id, $ghost_rows);
    if ($simulation !== false) {
        $data['simulation'] = $simulation;
    }

    return json_response(200, '', $data);
}

/**
 * @return array<int, string>|null null = all enabled
 */
function ce_p7_parse_enabled_patterns(): ?array
{
    $explicit = false;
    $raw = null;
    if (array_key_exists('enabled_patterns', $_POST ?? [])) {
        $explicit = true;
        $raw = $_POST['enabled_patterns'];
    } elseif (array_key_exists('enabled_patterns', $_GET ?? [])) {
        $explicit = true;
        $raw = $_GET['enabled_patterns'];
    }

    if (!$explicit) {
        return null;
    }

    if (is_array($raw)) {
        return array_values(array_map('strval', $raw));
    }
    if ($raw === '' || $raw === null) {
        return [];
    }

    return array_values(array_filter(array_map('trim', explode(',', (string) $raw))));
}
