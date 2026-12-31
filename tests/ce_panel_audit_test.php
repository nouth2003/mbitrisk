<?php

declare(strict_types=1);

/**
 * P6.4h — panel visibility audit tests.
 *
 * Run: docker exec mbrisk-web php /var/www/simplerisk/tests/ce_panel_audit_test.php
 */

require_once dirname(__DIR__) . '/includes/functions.php';
require_once dirname(__DIR__) . '/includes/ce_panel_audit.php';

function cpa_assert(bool $cond, string $label): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }
    fwrite(STDOUT, "OK: {$label}\n");
}

$GLOBALS['ce_panel_audit_force'] = true;
ce_panel_audit_stats_reset();

cpa_assert(ce_panel_audit_enabled(), 'panel audit enabled with force');
cpa_assert(function_exists('ce_get_expected_panels'), 'registry exists');
cpa_assert(function_exists('ce_panel_audit'), 'audit engine exists');

$expected = ce_get_expected_panels();
cpa_assert(isset($expected['mitigation_risk']['edit']), 'mitigation edit registry');
cpa_assert(in_array('add_control', $expected['mitigation_risk']['edit'], true), 'add_control in edit registry');

cpa_assert(function_exists('ce_panel_classify_root_cause'), 'root cause classifier exists');

cpa_assert(
    ce_panel_classify_root_cause(['reason' => 'NOT_RENDERED']) === 'RENDER_PIPELINE',
    'NOT_RENDERED → RENDER_PIPELINE'
);
cpa_assert(
    ce_panel_classify_root_cause([
        'reason' => 'DISABLED_BY_GUARD',
        'guard_hash_render' => 'abc',
        'guard_hash_full' => 'xyz',
    ]) === 'GUARD_MISMATCH',
    'guard hash mismatch → GUARD_MISMATCH'
);

$html = "<div data-ce-audit-panel='risk_summary'></div><div data-ce-audit-panel='current_controls' class='d-none'></div>";
$ids = ce_extract_panel_ids_from_html($html);
cpa_assert(in_array('risk_summary', $ids, true), 'extract panel ids from html');
cpa_assert(ce_panel_is_visible('risk_summary', $html), 'visible panel detected');
cpa_assert(!ce_panel_is_visible('current_controls', $html), 'hidden panel detected');

$merged = ce_panel_audit_merge_profiler_report(['warnings' => []]);
cpa_assert(isset($merged['panel_audit']), 'profiler merge adds panel_audit stats');

$test_risk_id = 2905;
if (get_internal_risk_id($test_risk_id) > 0) {
    $report = ce_panel_audit($test_risk_id, 'mitigation_risk', 'view');
    cpa_assert(!empty($report['ok']), 'mitigation view audit succeeds');
    cpa_assert(!empty($report['panels']['risk_summary']), 'risk_summary in report');
    cpa_assert(array_key_exists('rendered', $report['panels']['risk_summary']), 'panel has rendered flag');
    cpa_assert(array_key_exists('guard_hash_render', $report['panels']['risk_summary']), 'panel has guard_hash_render');
    cpa_assert(array_key_exists('root_cause', $report['panels']['risk_summary']), 'panel has root_cause');

    $edit = ce_panel_audit($test_risk_id, 'mitigation_risk', 'edit');
    cpa_assert(!empty($edit['ok']), 'mitigation edit audit succeeds');
    cpa_assert(isset($edit['panels']['control_effectiveness_editor']), 'editor panel expected in edit');
}

fwrite(STDOUT, "All ce_panel_audit tests passed.\n");
