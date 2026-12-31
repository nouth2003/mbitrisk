<?php

declare(strict_types=1);

/**
 * P6.3.3-T — CE Profiler bottleneck isolation protocol (CLI).
 *
 * Run: docker exec mbrisk-web php /var/www/simplerisk/scripts/ce_profiler_bottleneck_protocol.php
 */

if (php_sapi_name() !== 'cli') {
    fwrite(STDERR, "CLI only.\n");
    exit(1);
}

chdir(dirname(__DIR__));

require_once realpath(__DIR__ . '/../includes/functions.php');

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}
// Admin user (value=9) for RBAC / risk access during CLI harness.
$_SESSION['access'] = '1';
$_SESSION['uid'] = 9;
$_SESSION['name'] = 'CLI Profiler Harness';
require_once realpath(__DIR__ . '/../includes/api.php');
require_once realpath(__DIR__ . '/../includes/ce_profiler.php');
require_once realpath(__DIR__ . '/../includes/ce_p7_api.php');
require_once realpath(__DIR__ . '/../includes/ce_portfolio_optimization_api.php');
require_once realpath(__DIR__ . '/../includes/ce_event_state_cache.php');

// --- Strict test setup ---
update_or_insert_setting('ce_profiler_enabled', '1');
update_or_insert_setting('ce_event_pipeline_mode', 'hybrid');
update_or_insert_setting('ce_guard_enabled', '1');
update_or_insert_setting('ce_guard_mode', 'memoize');
update_or_insert_setting('ce_schema_cache_enabled', '1');
update_or_insert_setting('ce_risk_batch_enabled', '1');
update_or_insert_setting('ce_control_graph_cache_enabled', '1');
update_or_insert_setting('ce_compute_deferral_enabled', '1');
update_or_insert_setting('ce_hydration_enabled', '1');
update_or_insert_setting('ce_render_safe_enabled', '1');
update_or_insert_setting('ce_settings_cache_enabled', '1');
$GLOBALS['ce_profiler_force_cli'] = true;

/**
 * @return array<string, mixed>|null
 */
function bp_run_profiler(callable $fn, array $ctx): ?array
{
    unset($GLOBALS['db_global']);
    ce_profiler_reset_state();
    ce_profiler_start_request(array_merge([
        'request_id' => uniqid('ceprof_', true),
        'force' => true,
    ], $ctx));
    $fn();
    return ce_profiler_flush();
}

/**
 * @param array<string, mixed>|null $report
 * @return array<string, mixed>
 */
function bp_extract_row(string $scenario, ?array $report): array
{
    if (!is_array($report)) {
        return [
            'scenario' => $scenario,
            'total_ms' => 0,
            'db_count' => 0,
            'get_risk_scores' => 0,
            'simulate' => 0,
            'proposal' => 0,
            'enrich' => 0,
            'analysis' => 0,
            'p7_context' => 0,
            'portfolio_row' => 0,
            'warnings' => [],
            'notes' => 'profiler flush failed',
        ];
    }

    $by = [];
    foreach ($report['top_slowest'] ?? [] as $row) {
        $by[$row['label'] ?? ''] = (float) ($row['duration_ms'] ?? 0);
    }

    return [
        'scenario' => $scenario,
        'request_id' => $report['request_id'] ?? '',
        'total_ms' => (float) ($report['total_time_ms'] ?? 0),
        'db_count' => (int) ($report['db_query_count'] ?? 0),
        'get_risk_scores' => (float) ($by['get_risk_scores'] ?? 0),
        'simulate' => (float) ($by['ce_simulate_with_contributions'] ?? 0),
        'proposal' => (float) ($by['ce_proposal_target_ce_rows_for_risk'] ?? 0),
        'enrich' => (float) ($by['ce_intelligence_enrich_scores'] ?? 0),
        'analysis' => (float) ($by['ce_analysis_load_base'] ?? 0),
        'p7_context' => (float) ($by['ce_p7_load_risk_context'] ?? 0),
        'portfolio_row' => (float) ($by['ce_portfolio_api_build_risk_row'] ?? 0),
        'incremental' => (float) ($by['ce_compute_ce_incremental_detail'] ?? 0),
        'get_risk_scores_calls' => (int) (($report['function_call_counts']['get_risk_scores'] ?? 0)),
        'top_slowest' => $report['top_slowest'] ?? [],
        'db_hotspots' => $report['db_hotspots'] ?? [],
        'warnings' => $report['warnings'] ?? [],
        'call_chain' => $report['call_chain'] ?? [],
        'notes' => '',
    ];
}

/**
 * @param array<string, mixed> $row
 * @return array<int, string>
 */
function bp_classify(array $row): array
{
    $rules = [];
    $ctx = (string) ($row['scenario'] ?? '');

    if (($row['get_risk_scores'] ?? 0) > 800 || ($row['analysis'] ?? 0) > 0) {
        $rules[] = 'Rule1: FULL CE PIPELINE TRIGGERED';
    }
    if (($row['get_risk_scores_calls'] ?? 0) > 5) {
        $rules[] = 'Rule1b: get_risk_scores CASCADE (' . (int) $row['get_risk_scores_calls'] . ' calls/request)';
    }
    if (($row['simulate'] ?? 0) > 0 && in_array($ctx, ['edit_target', 'edit_mitigation'], true)) {
        $rules[] = 'Rule2: P7 ENGINE LEAK INTO EDIT UI';
    }
    foreach ($row['db_hotspots'] ?? [] as $h) {
        if (($h['count'] ?? 0) > 5) {
            $rules[] = 'Rule3: N+1 PROPOSAL LOOKUP (' . ($h['query'] ?? '') . ' x' . ($h['count'] ?? 0) . ')';
            break;
        }
    }
    if (($row['proposal'] ?? 0) > 300) {
        $rules[] = 'Rule3: N+1 PROPOSAL LOOKUP (ce_proposal_target_ce_rows_for_risk >300ms)';
    }
    if (($row['enrich'] ?? 0) > 300) {
        $rules[] = 'Rule4: EXPLAIN / ENRICH LAYER IN EDIT FLOW';
    }

    $db_ms = 0.0;
    foreach ($row['db_hotspots'] ?? [] as $h) {
        $db_ms += (float) ($h['total_ms'] ?? 0);
    }
    if (($row['db_count'] ?? 0) > 50 || ($row['total_ms'] > 0 && $db_ms > 0.5 * $row['total_ms'])) {
        $rules[] = 'Rule5: QUERY EXPLOSION / MISSING INDEX';
    }

    $ce_dom = max(
        (float) ($row['get_risk_scores'] ?? 0),
        (float) ($row['simulate'] ?? 0),
        (float) ($row['proposal'] ?? 0),
        (float) ($row['enrich'] ?? 0)
    );
    if ($ce_dom < 300 && ($row['total_ms'] ?? 0) > 1000) {
        $rules[] = 'Rule6: TEMPLATE / INCLUDE CHAIN / IO BLOCK';
    }

    return $rules;
}

function bp_find_test_risk(): int
{
    $db = db_open();
    $sql = "
        SELECT
            (" . risk_sql_risks_id_display_expr('r') . ") AS display_id,
            (SELECT COUNT(*) FROM risk_control_effectiveness rce WHERE rce.risk_id = r.id) AS ce_rows,
            (SELECT COUNT(*) FROM control_proposal_risk_map m WHERE m.risk_id = r.id) AS proposal_cnt
        FROM risks r
        WHERE r.mitigation_id IS NOT NULL AND r.mitigation_id > 0
        HAVING ce_rows >= 1
        ORDER BY ce_rows DESC, proposal_cnt DESC
        LIMIT 1
    ";
    $stmt = $db->query($sql);
    $row = $stmt ? $stmt->fetch(PDO::FETCH_ASSOC) : false;
    db_close($db);
    if (!$row) {
        return 0;
    }

    return (int) ($row['display_id'] ?? 0);
}

function bp_scenario_edit(string $context, int $risk_id): ?array
{
    $action = $context === 'edit_target' ? 'edittargetrisk' : 'editmitigation';
    return bp_run_profiler(static function () use ($risk_id, $action): void {
        $_GET['id'] = (string) $risk_id;
        $_GET['action'] = $action;
        ob_start();
        getTabHtml($risk_id, 'details');
        ob_end_clean();
    }, [
        'context' => $context,
        'risk_id' => $risk_id,
    ]);
}

function bp_scenario_p7(int $risk_id): ?array
{
    return bp_run_profiler(static function () use ($risk_id): void {
        if (!function_exists('ce_p7_suggest_for_risk')) {
            require_once __DIR__ . '/../includes/ce_p7_control_suggestion_engine.php';
        }
        $enabled = null;
        $data = ce_p7_suggest_for_risk($risk_id, $enabled);
        if ($data === false) {
            return;
        }
        $ghost = ce_p7_ghost_planned_rows((array) ($data['active_suggestions'] ?? []));
        ce_p7_simulate_ghost_impact($risk_id, $ghost);
    }, [
        'context' => 'p7',
        'risk_id' => $risk_id,
    ]);
}

function bp_scenario_portfolio(int $risk_id): ?array
{
    return bp_run_profiler(static function () use ($risk_id): void {
        $validated = ce_portfolio_api_validate_payload([
            'budget' => 100.0,
            'risk_ids' => [$risk_id],
        ]);
        if (empty($validated['ok'])) {
            return;
        }
        ce_portfolio_api_execute((array) $validated['params']);
    }, [
        'context' => 'portfolio',
        'risk_id' => $risk_id,
    ]);
}

// --- Main ---
$risk_id = (int) ($argv[1] ?? 0);
if ($risk_id <= 0) {
    $risk_id = bp_find_test_risk();
}
if ($risk_id <= 0) {
    fwrite(STDERR, "No suitable test risk found.\n");
    exit(1);
}

$internal = get_internal_risk_id($risk_id);
$ce_count = 0;
$db = db_open();
$stmt = $db->prepare('SELECT COUNT(*) FROM risk_control_effectiveness WHERE risk_id = :id');
$stmt->execute([':id' => $internal]);
$ce_count = (int) $stmt->fetchColumn();
db_close($db);

echo "=== P6.3.3-T CE Profiler Bottleneck Protocol ===\n";
echo "risk_id (display): {$risk_id}\n";
echo "internal_id: {$internal}\n";
echo "ce_control_rows: {$ce_count}\n";
echo "ce_profiler_enabled: " . (get_setting('ce_profiler_enabled') ?? 'unset') . "\n";
echo "ce_event_pipeline_mode: " . (ce_event_pipeline_mode()) . "\n";
echo "ce_schema_cache_enabled: " . (get_setting('ce_schema_cache_enabled') ?? 'unset') . "\n\n";

$scenarios = [
    'A_edit_target' => bp_scenario_edit('edit_target', $risk_id),
    'B_edit_mitigation' => bp_scenario_edit('edit_mitigation', $risk_id),
    'C_p7_simulate' => bp_scenario_p7($risk_id),
    'D_portfolio' => bp_scenario_portfolio($risk_id),
];

// Isolation drill: cache-warm second run of edit target
$scenarios['A2_edit_target_cache_warm'] = bp_scenario_edit('edit_target', $risk_id);

$rows = [];
foreach ($scenarios as $key => $report) {
    $ctx = str_replace(['A_edit_target', 'A2_edit_target_cache_warm', 'B_edit_mitigation', 'C_p7_simulate', 'D_portfolio'], [
        'edit_target', 'edit_target', 'edit_mitigation', 'p7', 'portfolio',
    ], $key);
    $row = bp_extract_row($ctx, $report);
    $row['scenario_key'] = $key;
    $row['classifications'] = bp_classify($row);
    if ($report && !empty($report['log_file'])) {
        $row['trace_file'] = $report['log_file'];
    }
    $rows[] = $row;
}

echo "| Scenario | total_ms | #DB | get_risk_scores (calls) | simulate | proposal | enrich | notes |\n";
echo "|----------|----------|-----|-------------------------|----------|----------|--------|-------|\n";
foreach ($rows as $r) {
    $notes = implode('; ', array_slice($r['classifications'], 0, 2));
    if ($notes === '') {
        $notes = count($r['warnings']) ? implode(',', array_slice($r['warnings'], 0, 2)) : '-';
    }
    printf(
        "| %s | %.1f | %d | %.1f (%d×) | %.1f | %.1f | %.1f | %s |\n",
        $r['scenario_key'],
        $r['total_ms'],
        $r['db_count'],
        $r['get_risk_scores'],
        $r['get_risk_scores_calls'] ?? 0,
        $r['simulate'],
        $r['proposal'],
        $r['enrich'],
        $notes
    );
}

echo "\n=== Per-scenario detail ===\n";
foreach ($rows as $r) {
    echo "\n--- {$r['scenario_key']} (request {$r['request_id']}) ---\n";
    echo "total_time_ms: {$r['total_ms']}\n";
    echo "db_query_count: {$r['db_count']}\n";
    if (!empty($r['trace_file'])) {
        echo "trace_file: {$r['trace_file']}\n";
    }
    echo "top_slowest:\n";
    foreach (array_slice($r['top_slowest'], 0, 10) as $t) {
        printf("  - %s: %.2fms (max %.2f, count %d) [%s]\n", $t['label'], $t['duration_ms'], $t['max_ms'] ?? 0, $t['count'] ?? 1, $t['tag'] ?? '');
    }
    echo "db_hotspots:\n";
    foreach (array_slice($r['db_hotspots'], 0, 8) as $h) {
        printf("  - %s: count=%d total_ms=%.2f\n", $h['query'], $h['count'], $h['total_ms']);
    }
    if (!empty($r['warnings'])) {
        echo "warnings: " . implode(', ', $r['warnings']) . "\n";
    }
    if (!empty($r['classifications'])) {
        echo "classification:\n";
        foreach ($r['classifications'] as $c) {
            echo "  * {$c}\n";
        }
    }
}

// Differential A vs B
$a = $rows[0];
$b = $rows[1];
echo "\n=== Differential: Edit Target vs Edit Mitigation ===\n";
$shared = [];
foreach (['get_risk_scores', 'simulate', 'proposal', 'enrich', 'analysis'] as $k) {
    if (($a[$k] ?? 0) > 50 && ($b[$k] ?? 0) > 50) {
        $shared[] = $k;
    }
}
if ($shared !== []) {
    echo "Shared dominant modules (>50ms both): " . implode(', ', $shared) . " → shared root cause likely\n";
} else {
    echo "No shared dominant module >50ms — flows diverge\n";
}
if (($a['simulate'] ?? 0) > 0 xor ($b['simulate'] ?? 0) > 0) {
    echo "simulate only in one edit flow → P7 leak isolated to " . (($a['simulate'] > 0) ? 'target' : 'mitigation') . "\n";
} else {
    echo "simulate: target=" . $a['simulate'] . "ms mitigation=" . $b['simulate'] . "ms\n";
}
if (($b['proposal'] ?? 0) > ($a['proposal'] ?? 0) + 100) {
    echo "proposal spike only in mitigation → proposal mapping tied to mitigation UI\n";
}

// Cache warm delta
$a2 = $rows[4] ?? null;
if ($a2) {
    $delta = round($a2['total_ms'] - $a['total_ms'], 1);
    $grs_delta = round($a2['get_risk_scores'] - $a['get_risk_scores'], 1);
    echo "\n=== Isolation drill: cache-warm (A vs A2) ===\n";
    echo "Δ total_time_ms: {$delta}ms\n";
    echo "Δ get_risk_scores: {$grs_delta}ms\n";
}

// Final report synthesis
echo "\n=== FINAL BOTTLENECK REPORT ===\n";
$primary = $a;
$all = array_merge($a['top_slowest'] ?? [], $b['top_slowest'] ?? []);
usort($all, static fn ($x, $y) => ($y['duration_ms'] <=> $x['duration_ms']));
$top = $all[0] ?? null;
if ($top) {
    $pct = $primary['total_ms'] > 0 ? round(100 * ($top['duration_ms'] / $primary['total_ms']), 0) : 0;
    echo "1. Top bottleneck (Edit Target): {$top['label']} ≈ {$pct}% ({$top['duration_ms']}ms aggregated in profile)\n";
} else {
    echo "1. Top bottleneck: insufficient CE span data (UI/render bound?)\n";
}

$secondary = [];
foreach ($a['db_hotspots'] ?? [] as $h) {
    if (($h['count'] ?? 0) > 5) {
        $secondary[] = ($h['query'] ?? '') . ' N+1 x' . $h['count'] . ' → ' . round($h['total_ms'], 0) . 'ms';
    }
}
if ($secondary !== []) {
    echo "2. Secondary: " . implode('; ', $secondary) . "\n";
} elseif (($a['proposal'] ?? 0) > 100) {
    echo "2. Secondary: proposal mapping {$a['proposal']}ms\n";
} else {
    echo "2. Secondary: none above threshold\n";
}

$ruled_out = [];
if (($a['simulate'] ?? 0) < 1 && ($b['simulate'] ?? 0) < 1) {
    $ruled_out[] = 'P7 ce_simulate_with_contributions not in edit flows';
}
if (($a['p7_context'] ?? 0) < 1 && ($b['p7_context'] ?? 0) < 1) {
    $ruled_out[] = 'P7 context loader not in edit flows';
}
if (($a['db_count'] ?? 0) <= 50) {
    $ruled_out[] = 'DB query explosion (<50 queries)';
}
echo "3. Ruled out: " . (count($ruled_out) ? implode('; ', $ruled_out) : 'none') . "\n";

$rec = [];
if (($a['get_risk_scores'] ?? 0) > 500) {
    $rec[] = 'Use hybrid cache read on edit tab (avoid full get_risk_scores recompute)';
}
if (($a['proposal'] ?? 0) > 100 || ($b['proposal'] ?? 0) > 100) {
    $rec[] = 'Batch proposal preload / eliminate ce_proposal_map_is_active_on_risk N+1';
}
if (($a['enrich'] ?? 0) > 200) {
    $rec[] = 'Defer ce_intelligence_enrich_scores on edit render (lazy load via API)';
}
if ($rec === []) {
    $rec[] = 'Profile shows fast path; scale test with risk having ≥10 controls for production-like signal';
}
echo "4. Recommendation: " . implode('; ', $rec) . "\n";

$out_json = dirname(__DIR__) . '/tests/output/ce_profiler_bottleneck_report.json';
@mkdir(dirname($out_json), 0775, true);
file_put_contents($out_json, json_encode([
    'risk_id' => $risk_id,
    'ce_control_rows' => $ce_count,
    'settings' => [
        'ce_profiler_enabled' => get_setting('ce_profiler_enabled'),
        'ce_event_pipeline_mode' => ce_event_pipeline_mode(),
    ],
    'rows' => $rows,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
echo "\nJSON report: {$out_json}\n";
