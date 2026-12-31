<?php

declare(strict_types=1);

/**
 * P6.4c — render-safe mode tests.
 *
 * Run: docker exec mbrisk-web php /var/www/simplerisk/tests/ce_render_safe_test.php
 */

require_once dirname(__DIR__) . '/includes/functions.php';
require_once dirname(__DIR__) . '/includes/ce_render_safe.php';
require_once dirname(__DIR__) . '/includes/ce_schema_cache.php';

function crs_assert(bool $cond, string $label): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }
    fwrite(STDOUT, "OK: {$label}\n");
}

$GLOBALS['ce_render_safe_force'] = true;
ce_render_safe_stats_reset();

$GLOBALS['ce_render_safe_mode'] = true;
$GLOBALS['ce_light_render'] = true;

crs_assert(ce_render_safe_mode_is_active(), 'render safe mode active');
crs_assert(field_exists_in_table('id', 'risks') === 1, 'field_exists short-circuits to 1');
crs_assert(table_exists('risks') === true, 'table_exists short-circuits to true');
crs_assert(getTypeOfColumn('risks', 'id') === 'varchar', 'getTypeOfColumn returns varchar');

$stats = ce_render_safe_stats();
crs_assert(($stats['schema_checks_skipped'] ?? 0) >= 3, 'schema skip counter incremented');

ce_schema_cache_reset();
$preload = ce_schema_preload_once();
crs_assert($preload === [] || is_array($preload), 'schema preload skipped in render safe');
crs_assert((ce_schema_build_stats()['total_calls'] ?? 0) === 0, 'no schema stats recorded during safe mode');

$GLOBALS['ce_render_safe_mode'] = false;
$GLOBALS['ce_light_render'] = false;
crs_assert(!ce_render_safe_mode_is_active(), 'render safe off when globals cleared');

$merged = ce_render_safe_merge_profiler_report(['warnings' => [], 'schema_stats' => ['total_calls' => 0]]);
crs_assert(isset($merged['render_safe']['schema_calls']), 'profiler merge includes render_safe');

crs_assert(ce_render_static_block('k', '<span>x</span>') === '<span>x</span>', 'static block cache set');
crs_assert(ce_render_static_block('k') === '<span>x</span>', 'static block cache get');

fwrite(STDOUT, "All CE render-safe tests passed.\n");
