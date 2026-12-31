<?php

declare(strict_types=1);

/**
 * Shadow compare V1 (ce_get_risk_scores_compute) vs V2 (get_risk_scores_v2) per risk.
 *
 * Does not mutate risks unless --apply-pilot is passed (marks cohort as v2 + optional persist).
 *
 * Usage:
 *   php scripts/risk_scoring_v2_compare.php [--limit=50]
 *   php scripts/risk_scoring_v2_compare.php --ids=1042,1087
 *   php scripts/risk_scoring_v2_compare.php --threshold=0.25 --json
 *   php scripts/risk_scoring_v2_compare.php --apply-pilot --ids=1042
 */

if (php_sapi_name() !== 'cli') {
    fwrite(STDERR, "CLI only.\n");
    exit(1);
}

ini_set('memory_limit', '512M');

require_once dirname(__DIR__) . '/includes/config.php';
require_once dirname(__DIR__) . '/includes/functions.php';
require_once dirname(__DIR__) . '/includes/risk_calculation.php';
require_once dirname(__DIR__) . '/includes/ce_risk_scoring.php';
require_once dirname(__DIR__) . '/includes/ce_risk_scoring_v2.php';
require_once dirname(__DIR__) . '/includes/risk_scoring_router.php';
require_once dirname(__DIR__) . '/includes/risk_score_cache.php';

if (file_exists(dirname(__DIR__) . '/includes/ce_compute_deferral.php')) {
    require_once dirname(__DIR__) . '/includes/ce_compute_deferral.php';
}

$limit = 50;
$threshold = 0.25;
$display_ids = [];
$json_out = false;
$apply_pilot = false;
$persist_cache = false;
$status_filter = 'open';

foreach ($argv as $arg) {
    if (preg_match('/^--limit=(\d+)$/', $arg, $m)) {
        $limit = (int) $m[1];
    } elseif (preg_match('/^--threshold=([0-9.]+)$/', $arg, $m)) {
        $threshold = max(0.0, (float) $m[1]);
    } elseif (preg_match('/^--ids=(.+)$/', $arg, $m)) {
        foreach (preg_split('/\s*,\s*/', $m[1], -1, PREG_SPLIT_NO_EMPTY) as $part) {
            $id = (int) $part;
            if ($id > 0) {
                $display_ids[] = risk_normalize_to_display_id($id);
            }
        }
    } elseif ($arg === '--json') {
        $json_out = true;
    } elseif ($arg === '--apply-pilot') {
        $apply_pilot = true;
    } elseif ($arg === '--persist') {
        $persist_cache = true;
    } elseif ($arg === '--all-status') {
        $status_filter = 'all';
    } elseif ($arg === '--help' || $arg === '-h') {
        fwrite(STDOUT, "See script header for usage.\n");
        exit(0);
    }
}

/**
 * @return array{score: float, L: int, I: int}
 */
function v2_compare_leg(array $scores, string $leg): array
{
    $bucket = (array) ($scores[$leg] ?? []);

    return [
        'score' => (float) ($bucket['score_display'] ?? $bucket['score'] ?? 0),
        'L' => (int) ($bucket['L'] ?? 0),
        'I' => (int) ($bucket['I'] ?? 0),
    ];
}

function v2_compare_pct_delta(float $v1, float $v2): ?float
{
    if ($v1 <= 0.0 && $v2 <= 0.0) {
        return 0.0;
    }
    $base = max($v1, $v2, 1.0);

    return abs($v2 - $v1) / $base;
}

/**
 * @return list<array<string, mixed>>
 */
function v2_compare_load_rows(int $limit, array $display_ids, string $status_filter): array
{
    $db = db_open();

    if ($display_ids !== []) {
        $internals = array_map(static fn (int $d): int => risk_parse_input_id($d), $display_ids);
        $placeholders = implode(',', array_fill(0, count($internals), '?'));
        $sql = "
            SELECT r.id, r.status, r.risk_calculation_version,
                   rs.calculated_risk, rs.current_risk, rs.target_risk, rs.residual_risk_new
            FROM risks r
            INNER JOIN risk_scoring rs ON rs.id = r.id
            WHERE r.id IN ({$placeholders})
            ORDER BY r.id ASC
        ";
        $stmt = $db->prepare($sql);
        foreach ($internals as $i => $internal) {
            $stmt->bindValue($i + 1, $internal, PDO::PARAM_INT);
        }
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        db_close($db);

        return $rows ?: [];
    }

    $where = $status_filter === 'all' ? '1=1' : "r.status != 'Closed'";
    $sql = "
        SELECT r.id, r.status, r.risk_calculation_version,
               rs.calculated_risk, rs.current_risk, rs.target_risk, rs.residual_risk_new
        FROM risks r
        INNER JOIN risk_scoring rs ON rs.id = r.id
        WHERE {$where}
        ORDER BY r.id ASC
    ";
    if ($limit > 0) {
        $sql .= ' LIMIT ' . (int) $limit;
    }
    $rows = $db->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    db_close($db);

    return $rows ?: [];
}

$rows = v2_compare_load_rows($limit, $display_ids, $status_filter);
$report = [
    'checked' => 0,
    'errors' => 0,
    'anomalies' => 0,
    'threshold' => $threshold,
    'rows' => [],
];

foreach ($rows as $row) {
    $internal = (int) ($row['id'] ?? 0);
    if ($internal <= 0) {
        continue;
    }

    $display_id = risk_get_display_id((int) $internal);
    $report['checked']++;

    try {
        $v1 = ce_get_risk_scores_compute($display_id);
        $v2 = get_risk_scores_v2($display_id);
    } catch (Throwable $e) {
        $report['errors']++;
        $report['rows'][] = [
            'display_id' => $display_id,
            'internal_id' => $internal,
            'status' => $row['status'] ?? '',
            'error' => 'engine_exception',
            'message' => $e->getMessage(),
        ];
        continue;
    }

    if (!is_array($v1) || !is_array($v2)) {
        $report['errors']++;
        $report['rows'][] = [
            'display_id' => $display_id,
            'internal_id' => $internal,
            'status' => $row['status'] ?? '',
            'error' => 'engine_unavailable',
        ];
        continue;
    }

    $legs = ['inherent', 'current', 'target'];
    $diff = [];
    $anomaly_reasons = [];

    foreach ($legs as $leg) {
        $l1 = v2_compare_leg($v1, $leg);
        $l2 = v2_compare_leg($v2, $leg);
        $pct = v2_compare_pct_delta($l1['score'], $l2['score']);
        $diff[$leg] = [
            'v1' => $l1,
            'v2' => $l2,
            'delta' => round($l2['score'] - $l1['score'], 4),
            'pct' => $pct !== null ? round($pct, 4) : null,
        ];

        if ($leg !== 'inherent' && $pct !== null && $pct > $threshold) {
            $anomaly_reasons[] = $leg . '_pct>' . $threshold;
        }
    }

    $v2_current = $diff['current']['v2']['score'];
    $v2_target = $diff['target']['v2']['score'];
    if ($v2_target > $v2_current + 0.009) {
        $anomaly_reasons[] = 'v2_target_gt_current';
    }

    $stored_current = isset($row['current_risk']) ? (float) $row['current_risk'] : null;
    $target_col = function_exists('ce_target_risk_column') ? ce_target_risk_column() : 'target_risk';
    $stored_target = isset($row[$target_col]) ? (float) $row[$target_col] : null;
    if ($stored_target === null && isset($row['residual_risk_new'])) {
        $stored_target = (float) $row['residual_risk_new'];
    }
    if (function_exists('v2_load_scoring_inputs')) {
        $fresh_row = v2_load_scoring_inputs($internal);
        if (is_array($fresh_row)) {
            if (array_key_exists('current_risk', $fresh_row)) {
                $stored_current = (float) $fresh_row['current_risk'];
            }
            if (array_key_exists($target_col, $fresh_row)) {
                $stored_target = (float) $fresh_row[$target_col];
            } elseif (array_key_exists('residual_risk_new', $fresh_row)) {
                $stored_target = (float) $fresh_row['residual_risk_new'];
            }
        }
    }
    if ($stored_current !== null && abs($stored_current - $v2_current) > 0.009) {
        $anomaly_reasons[] = 'stored_current_ne_v2';
    }
    if ($stored_target !== null && abs($stored_target - $v2_target) > 0.009) {
        $anomaly_reasons[] = 'stored_target_ne_v2';
    }

    $is_anomaly = $anomaly_reasons !== [];
    if ($is_anomaly) {
        $report['anomalies']++;
    }

    $entry = [
        'display_id' => $display_id,
        'internal_id' => $internal,
        'status' => $row['status'] ?? '',
        'version' => $row['risk_calculation_version'] ?? 'v1',
        'stored' => [
            'inherent' => isset($row['calculated_risk']) ? (float) $row['calculated_risk'] : null,
            'current' => $stored_current,
            'target' => $stored_target,
        ],
        'diff' => $diff,
        'anomaly' => $is_anomaly,
        'anomaly_reasons' => $anomaly_reasons,
    ];

    $report['rows'][] = $entry;

    if ($apply_pilot) {
        if (function_exists('update_or_insert_setting')) {
            $existing = (string) get_setting('risk_scoring_v2_pilot_risk_ids', '');
            $ids = array_filter(array_map('trim', explode(',', $existing)));
            $ids[] = (string) $display_id;
            $ids = array_values(array_unique($ids));
            update_or_insert_setting('risk_scoring_v2_pilot_risk_ids', implode(',', $ids));
        }
        v2_set_risk_calculation_version($internal, true, false);
        if ($persist_cache && function_exists('persist_risk_scores_v2')) {
            persist_risk_scores_v2($display_id);
        }
    }
}

if ($json_out) {
    echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n";
} else {
    echo "V2 shadow compare: checked={$report['checked']} anomalies={$report['anomalies']} errors={$report['errors']} threshold={$threshold}\n";
    foreach ($report['rows'] as $entry) {
        if (!empty($entry['error'])) {
            echo "  risk {$entry['display_id']}: ERROR {$entry['error']}\n";
            continue;
        }
        $d = $entry['diff'];
        $flag = !empty($entry['anomaly']) ? ' ANOMALY[' . implode(',', $entry['anomaly_reasons']) . ']' : '';
        echo sprintf(
            "  risk %d: inherent %.0f→%.0f  current %.0f→%.0f (Δ%+.0f)  target %.0f→%.0f (Δ%+.0f)%s\n",
            $entry['display_id'],
            $d['inherent']['v1']['score'],
            $d['inherent']['v2']['score'],
            $d['current']['v1']['score'],
            $d['current']['v2']['score'],
            $d['current']['delta'],
            $d['target']['v1']['score'],
            $d['target']['v2']['score'],
            $d['target']['delta'],
            $flag
        );
    }
}

exit($report['errors'] > 0 ? 2 : ($report['anomalies'] > 0 ? 1 : 0));
