<?php

declare(strict_types=1);

/**
 * P6.4d — settings snapshot cache tests.
 *
 * Run: docker exec mbrisk-web php /var/www/simplerisk/tests/ce_settings_cache_test.php
 */

require_once dirname(__DIR__) . '/includes/functions.php';
require_once dirname(__DIR__) . '/includes/ce_settings_cache.php';
require_once dirname(__DIR__) . '/includes/ce_render_safe.php';

function sc_assert(bool $cond, string $label): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }
    fwrite(STDOUT, "OK: {$label}\n");
}

$GLOBALS['ce_settings_cache_force'] = true;
$GLOBALS['ce_render_safe_mode'] = true;
$GLOBALS['ce_light_render'] = true;
ce_settings_cache_stats_reset();
ce_settings_cache_invalidate();

$before = get_setting('db_version', false, true);
ce_settings_snapshot_preload_for_render();
$stats = ce_settings_cache_stats();
sc_assert(!empty($stats['snapshot_loaded']), 'snapshot loaded');
sc_assert((int) ($stats['preload_queries'] ?? 0) === 1, 'single preload query');

$after = get_setting('db_version', false, true);
sc_assert($after === $before, 'get_setting matches snapshot value');

$stats2 = ce_settings_cache_stats();
sc_assert((int) ($stats2['preload_queries'] ?? 0) === 1, 'second get_setting does not re-query');

$merged = ce_settings_cache_merge_profiler_report(['warnings' => [], 'db_hotspots' => []]);
sc_assert(isset($merged['settings_cache']['snapshot_loaded']), 'profiler merge adds settings_cache');

$GLOBALS['ce_render_safe_mode'] = false;
$GLOBALS['ce_light_render'] = false;
ce_settings_cache_invalidate();

fwrite(STDOUT, "All CE settings cache tests passed.\n");
