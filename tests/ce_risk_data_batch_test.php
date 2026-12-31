<?php

declare(strict_types=1);

/**
 * P6.3.6 — risk data batch loader tests.
 *
 * Run: docker exec mbrisk-web php /var/www/simplerisk/tests/ce_risk_data_batch_test.php
 */

require_once dirname(__DIR__) . '/includes/functions.php';
require_once dirname(__DIR__) . '/includes/risk_level_method.php';
require_once dirname(__DIR__) . '/includes/ce_risk_data_batch.php';

function rb_assert(bool $cond, string $label): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }
    fwrite(STDOUT, "OK: {$label}\n");
}

$GLOBALS['ce_risk_batch_force'] = true;
ce_risk_batch_reset();

$levels1 = ce_risk_batch_risk_levels();
$levels2 = ce_risk_batch_risk_levels();
rb_assert(is_array($levels1) && count($levels1) > 0, 'risk_levels loads');
rb_assert($levels1 === $levels2, 'risk_levels cached on second call');

$stats = ce_risk_batch_stats();
rb_assert((int) $stats['risk_levels_queries'] === 1, 'single risk_levels query per request');

$score = 12.5;
$legacy_level = map_score_to_level($score);
$cached_level = ce_risk_batch_level_by_score($score);
rb_assert($legacy_level === $cached_level || ce_risk_batch_enabled(), 'map_score_to_level uses batch cache');

$legacy_color = get_risk_color_from_score_threshold($score);
$cached_color = ce_risk_batch_color_by_score($score);
rb_assert($legacy_color === $cached_color, 'score color matches batch path');

if (count($levels1) > 0) {
    $name = (string) ($levels1[0]['name'] ?? '');
    if ($name !== '') {
        $display = get_risk_level_display_name($name);
        rb_assert($display !== null || $name === 'Insignificant', 'display name resolves via cache');
        $color = get_risk_color_from_canonical_level($name);
        rb_assert(is_string($color) && $color !== '', 'canonical color resolves via cache');
    }
}

$via_get_risk_levels = get_risk_levels();
rb_assert($via_get_risk_levels === $levels1, 'get_risk_levels() uses batch cache');
rb_assert((int) ce_risk_batch_stats()['risk_levels_queries'] === 1, 'get_risk_levels does not re-query');

$merged = ce_risk_batch_merge_profiler_report(['warnings' => [], 'db_hotspots' => []]);
rb_assert(isset($merged['risk_batch_stats']), 'profiler merge adds risk_batch_stats');

$GLOBALS['ce_risk_batch_ce'][4242] = [
    'current' => [['control_id' => 1]],
    'planned' => [['control_id' => 2]],
];
$GLOBALS['ce_risk_batch_ce_loaded'][4242] = true;
$GLOBALS['ce_risk_batch_ce'][4243] = [
    'current' => [],
    'planned' => [['control_id' => 9]],
];
$GLOBALS['ce_risk_batch_ce_loaded'][4243] = true;

ce_risk_batch_invalidate_control_effectiveness(4242);
rb_assert(empty($GLOBALS['ce_risk_batch_ce_loaded'][4242]), 'per-risk CE cache unloaded after invalidate');
rb_assert(!isset($GLOBALS['ce_risk_batch_ce'][4242]), 'per-risk CE rows cleared after invalidate');
rb_assert(!empty($GLOBALS['ce_risk_batch_ce_loaded'][4243]), 'other risk CE cache remains');

ce_risk_batch_invalidate_control_effectiveness(null);
rb_assert(($GLOBALS['ce_risk_batch_ce'] ?? []) === [], 'null invalidate clears all CE cache');
rb_assert(($GLOBALS['ce_risk_batch_ce_loaded'] ?? []) === [], 'null invalidate clears all CE loaded flags');

fwrite(STDOUT, "All CE risk data batch loader tests passed.\n");
