<?php

declare(strict_types=1);

/**
 * P6.3.3 — CE profiler unit tests.
 *
 * Run: docker exec mbrisk-web php /var/www/simplerisk/tests/ce_profiler_test.php
 */

require_once dirname(__DIR__) . '/includes/ce_profiler.php';
require_once dirname(__DIR__) . '/includes/ce_incremental_state_update.php';

function cp_assert(bool $cond, string $label): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }
    fwrite(STDOUT, "OK: {$label}\n");
}

$GLOBALS['ce_profiler_force_cli'] = true;
ce_profiler_reset_state();

ce_profiler_start_request([
    'context' => 'edit_target',
    'request_id' => 'test_req_1',
    'risk_id' => 1001,
    'control_count' => 3,
    'force' => true,
]);

cp_assert(ce_profiler_is_active(), 'profiler active after start_request');

ce_profiler_start('get_risk_scores', CE_PROFILER_TAG_CE_CORE);
usleep(1200);
ce_profiler_end('get_risk_scores');

ce_profiler_start('ce_proposal_target_ce_rows_for_risk', CE_PROFILER_TAG_PROPOSAL);
usleep(800);
ce_profiler_end('ce_proposal_target_ce_rows_for_risk');

ce_profiler_checkpoint('db_query', [
    'sql' => 'select:risk_scoring',
    'rows' => 1,
    'duration_ms' => 12.5,
]);
for ($i = 0; $i < 6; $i++) {
    ce_profiler_checkpoint('db_query', [
        'sql' => 'select:control_proposal_map',
        'rows' => 1,
        'duration_ms' => 3.0,
    ]);
}

$report = ce_profiler_flush();
cp_assert(is_array($report), 'flush returns report');
cp_assert(($report['total_time_ms'] ?? 0) > 0, 'total_time_ms recorded');
cp_assert(count($report['top_slowest'] ?? []) >= 1, 'top_slowest populated');
$grs_ms = 0.0;
$prop_ms = 0.0;
foreach ($report['top_slowest'] ?? [] as $row) {
    if (($row['label'] ?? '') === 'get_risk_scores') {
        $grs_ms = (float) ($row['duration_ms'] ?? 0);
    }
    if (($row['label'] ?? '') === 'ce_proposal_target_ce_rows_for_risk') {
        $prop_ms = (float) ($row['duration_ms'] ?? 0);
    }
}
cp_assert($grs_ms > $prop_ms, 'get_risk_scores slower than proposal in aggregates');
cp_assert(($report['db_query_count'] ?? 0) === 7, 'db query count tracked');

$warnings = $report['warnings'] ?? [];
cp_assert(in_array('n_plus_one:select:control_proposal_map:6', $warnings, true), 'N+1 warning detected');

$hash = (string) ($report['context_hash'] ?? '');
cp_assert($hash !== '', 'context hash generated');

$GLOBALS['ce_profiler_force_cli'] = true;
ce_profiler_reset_state();
ce_profiler_start_request([
    'context' => 'edit_target',
    'request_id' => 'test_req_2',
    'risk_id' => 1001,
    'control_count' => 3,
    'force' => true,
]);
ce_profiler_start('get_risk_scores', CE_PROFILER_TAG_CE_CORE);
usleep(500);
ce_profiler_end('get_risk_scores');
$fast = ce_profiler_flush();
$compare = ce_profiler_compare_baseline($hash);
cp_assert(is_array($compare), 'baseline compare available after second request');
cp_assert(isset($compare['delta_ms']), 'baseline compare has delta_ms');

$flame = ce_profiler_export_flamegraph();
cp_assert(($flame['format'] ?? '') === 'speedscope', 'flamegraph export format');

$state = ce_apply_control_delta_event([
    'type' => 'ce.control.created',
    'axis' => 'likelihood',
    'status' => 'current',
    'ce_l' => 0.1,
], ['ce_current_l' => 0.0, 'ce_current_i' => 0.0, 'ce_target_l' => 0.0, 'ce_target_i' => 0.0]);
cp_assert(abs(($state['ce_current_l'] ?? 0) - 0.1) < 1e-5, 'instrumented delta event still correct');

cp_assert(function_exists('ce_profiler_sql_fingerprint'), 'sql fingerprint helper exists');
$fingerprint = ce_profiler_sql_fingerprint("SELECT * FROM risk_scoring WHERE id = 42");
cp_assert(strpos($fingerprint, 'select:risk_scoring') !== false, 'sql fingerprint normalizes literals');

fwrite(STDOUT, "All CE profiler tests passed.\n");
