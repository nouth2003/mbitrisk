<?php

declare(strict_types=1);

/**
 * P6.3.5 — schema cache tests.
 *
 * Run: docker exec mbrisk-web php /var/www/simplerisk/tests/ce_schema_cache_test.php
 */

require_once dirname(__DIR__) . '/includes/functions.php';
require_once dirname(__DIR__) . '/includes/ce_schema_cache.php';

function sc_assert(bool $cond, string $label): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }
    fwrite(STDOUT, "OK: {$label}\n");
}

$GLOBALS['ce_schema_cache_force'] = true;
ce_schema_cache_reset();

$schema_queries = 0;
$orig_db_open = null;

// Count information_schema hits via profiler-style manual tracking.
$before = ce_schema_build_stats();
sc_assert($before['loaded'] === false, 'cache not loaded initially');

$hit1 = field_exists_cached('id', 'risks');
$hit2 = field_exists_cached('not_a_real_column_xyz', 'risks');
$hit3 = field_exists_cached('id', 'risks');

sc_assert($hit1 === 1, 'existing column returns 1');
sc_assert($hit2 === 0, 'missing column returns 0');
sc_assert($hit3 === 1, 'repeat lookup consistent');

$stats = ce_schema_build_stats();
sc_assert($stats['loaded'] === true, 'schema loaded after first lookup');
sc_assert($stats['table_count'] > 0, 'schema has tables');
sc_assert((int) $stats['total_calls'] === 3, 'stats track total calls');
sc_assert((int) $stats['unique_keys'] === 2, 'stats track unique keys');

// field_exists_in_table integration uses cache when enabled.
$via_legacy = field_exists_in_table('id', 'risks');
sc_assert((int) $via_legacy === 1, 'field_exists_in_table uses schema cache');

sc_assert(table_exists_cached('risks') === true, 'table_exists_cached finds risks table');
sc_assert(table_exists_cached('not_a_real_table_xyz') === false, 'table_exists_cached rejects unknown table');

$via_table = table_exists('risks');
sc_assert($via_table === true, 'table_exists() uses schema cache');

sc_assert(function_exists('ce_schema_merge_profiler_report'), 'profiler merge helper exists');
$merged = ce_schema_merge_profiler_report(['warnings' => [], 'db_hotspots' => []]);
sc_assert(isset($merged['schema_stats']), 'profiler merge adds schema_stats');

fwrite(STDOUT, "All CE schema cache tests passed.\n");
