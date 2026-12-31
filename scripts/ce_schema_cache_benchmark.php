<?php

declare(strict_types=1);

chdir(dirname(__DIR__));
require_once realpath(__DIR__ . '/../includes/functions.php');
require_once realpath(__DIR__ . '/../includes/ce_schema_cache.php');
require_once realpath(__DIR__ . '/../includes/ce_profiler.php');

update_or_insert_setting('ce_schema_cache_enabled', '1');
$GLOBALS['ce_profiler_force_cli'] = true;
$GLOBALS['ce_schema_cache_force'] = true;

ce_schema_cache_reset();
unset($GLOBALS['db_global']);
ce_profiler_start_request(['force' => true, 'context' => 'bench']);

$pairs = [
    ['id', 'risks'],
    ['manual_override_current', 'risk_scoring'],
    ['target_risk', 'risk_scoring'],
    ['ce_likelihood', 'control_proposals'],
];
for ($i = 0; $i < 100; $i++) {
    foreach ($pairs as $p) {
        field_exists_in_table($p[0], $p[1]);
        table_exists($p[1]);
    }
}

$report = ce_profiler_flush();
echo json_encode([
    'enabled' => ce_schema_cache_enabled(),
    'schema_stats' => $report['schema_stats'] ?? [],
    'db_query_count' => $report['db_query_count'] ?? 0,
    'db_hotspots' => array_values(array_filter(
        $report['db_hotspots'] ?? [],
        static fn ($h) => strpos((string) ($h['query'] ?? ''), 'information_schema') !== false
    )),
    'field_exists_spans' => (int) (($report['function_call_counts']['field_exists_in_table'] ?? 0)),
], JSON_PRETTY_PRINT) . "\n";
