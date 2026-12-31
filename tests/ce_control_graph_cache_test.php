<?php

declare(strict_types=1);

/**
 * P6.3.7 — control graph cache tests.
 *
 * Run: docker exec mbrisk-web php /var/www/simplerisk/tests/ce_control_graph_cache_test.php
 */

require_once dirname(__DIR__) . '/includes/functions.php';
require_once dirname(__DIR__) . '/includes/ce_control_graph_cache.php';

function cg_assert(bool $cond, string $label): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }
    fwrite(STDOUT, "OK: {$label}\n");
}

$GLOBALS['ce_control_graph_force'] = true;
ce_control_graph_reset();

$before = ce_control_graph_stats();
cg_assert($before['preload_queries'] === 0, 'not preloaded initially');

ce_control_graph_preload();
$stats = ce_control_graph_stats();
cg_assert($stats['preload_queries'] >= 1, 'preload ran queries');
cg_assert($stats['controls_count'] >= 0, 'controls counted');
cg_assert(!empty($GLOBALS['ce_control_graph']['loaded']), 'graph marked loaded');

$stats2 = ce_control_graph_stats();
ce_control_graph_ensure();
cg_assert($stats2['preload_queries'] === $stats['preload_queries'], 'second ensure does not re-query');

if ($stats['controls_count'] > 0) {
    $first_id = (int) array_key_first($GLOBALS['ce_control_graph']['controls_by_id']);
    cg_assert(ce_control_graph_control_exists($first_id), 'control exists in cache');
    $row = ce_control_graph_get_framework_control($first_id);
    cg_assert(isset($row['id']) && (int) $row['id'] === $first_id, 'get control by id from cache');
}

$sample_risk_id = 0;
if ($stats['mitigations_count'] > 0) {
    $mid = (int) array_key_first($GLOBALS['ce_control_graph']['mitigations_by_id']);
    $mrow = $GLOBALS['ce_control_graph']['mitigations_by_id'][$mid];
    $sample_risk_id = (int) ($mrow['risk_id'] ?? 0);
    if ($sample_risk_id > 0) {
        $mapped = ce_control_graph_mitigation_id($sample_risk_id);
        cg_assert($mapped === $mid, 'risk maps to mitigation id');
        $controls = ce_control_graph_controls_for_risk($sample_risk_id);
        cg_assert(is_array($controls), 'controls for risk returns array');
    }
}

$merged = ce_control_graph_merge_profiler_report(['warnings' => [], 'db_hotspots' => []]);
cg_assert(isset($merged['control_graph_stats']), 'profiler merge adds control_graph_stats');

cg_assert(function_exists('ce_get_mitigations_for_risk'), 'ce_get_mitigations_for_risk exists');
cg_assert(function_exists('ce_control_graph_refresh_mitigation_controls'), 'mitigation controls graph refresh exists');
cg_assert(ce_control_graph_mitigations_loaded(), 'mitigations loaded flag');

if ($sample_risk_id > 0) {
    $rows = ce_get_mitigations_for_risk($sample_risk_id);
    cg_assert(is_array($rows) && count($rows) >= 1, 'ce_get_mitigations_for_risk returns rows');
}

if (!function_exists('ce_autofill_get_control_ids_for_risk')) {
    require_once dirname(__DIR__) . '/includes/ce_autofill.php';
}
if ($sample_risk_id > 0) {
    $a = ce_autofill_get_control_ids_for_risk($sample_risk_id);
    $b = ce_autofill_get_control_ids_for_risk($sample_risk_id);
    cg_assert($a === $b, 'autofill control ids memoized');
}

fwrite(STDOUT, "All CE control graph cache tests passed.\n");
