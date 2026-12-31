<?php
/**
 * AJAX chart data for /reports/index.php lazy-loaded pie charts.
 *
 * GET/POST params:
 *   chart = risk_distribution | risk_by_category | risk_by_status
 *   refresh = 1  (bypass cache)
 *
 * Uses denormalized risks.risk_score_* columns when available (no CE recompute).
 * Falls back to risk_scoring.current_risk / calculated_risk.
 */

declare(strict_types=1);

header('Content-Type: application/json; charset=UTF-8');

require_once realpath(__DIR__ . '/../../includes/api_secure_full.php');
require_once realpath(__DIR__ . '/../../includes/functions.php');
require_once realpath(__DIR__ . '/../../includes/cache/RiskReportCache.php');

$uid = api_secure_init(false);
api_guard_my_risk_views();

$chart = isset($_REQUEST['chart']) ? (string) $_REQUEST['chart'] : 'risk_distribution';
$allowed = ['risk_distribution', 'risk_by_category', 'risk_by_status'];
if (!in_array($chart, $allowed, true)) {
    http_response_code(400);
    echo json_encode(['status' => 'error', 'message' => 'Invalid chart key']);
    exit;
}

$refresh = isset($_REQUEST['refresh']) && (string) $_REQUEST['refresh'] === '1';
$scope = ['uid' => (int) $uid, 'chart' => $chart];
$cache_key = risk_report_cache_scoped_key($chart, $scope);

if (!$refresh) {
    $cached = getCache($cache_key);
    if (is_array($cached)) {
        echo json_encode([
            'status' => 'ok',
            'chart' => $chart,
            'from_cache' => true,
            'data' => $cached,
        ]);
        exit;
    }
}

$data = reports_chart_data_build($chart, (int) $uid);
setCache($cache_key, $data);

echo json_encode([
    'status' => 'ok',
    'chart' => $chart,
    'from_cache' => false,
    'data' => $data,
]);
exit;

/**
 * @return list<array{label: string, data: int, color?: string}>
 */
function reports_chart_data_build(string $chart, int $uid): array
{
    if (!function_exists('get_risk_scope_filter')) {
        require_once realpath(__DIR__ . '/../../includes/permissions.php');
    }

    $scope_sql = ' AND (' . get_risk_scope_filter($uid) . ') ';
    $use_precomputed = function_exists('field_exists_in_table')
        && field_exists_in_table('risk_score_current', 'risks');

    $db = db_open();

    if ($chart === 'risk_by_status') {
        $stmt = $db->prepare("
            SELECT r.status AS label, COUNT(*) AS cnt
            FROM risks r
            WHERE r.status IS NOT NULL {$scope_sql}
            GROUP BY r.status
            ORDER BY cnt DESC
        ");
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        db_close($db);

        return reports_chart_data_rows_to_slices($rows);
    }

    if ($chart === 'risk_by_category') {
        $stmt = $db->prepare("
            SELECT COALESCE(NULLIF(c.name, ''), 'Unassigned') AS label, COUNT(*) AS cnt
            FROM risks r
            LEFT JOIN category c ON r.category = c.value
            WHERE r.status != 'Closed' {$scope_sql}
            GROUP BY COALESCE(NULLIF(c.name, ''), 'Unassigned')
            ORDER BY cnt DESC
        ");
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        db_close($db);

        return reports_chart_data_rows_to_slices($rows);
    }

    // risk_distribution — bucket by current score level using precomputed or risk_scoring
    $score_expr = $use_precomputed
        ? 'COALESCE(r.risk_score_current, rs.current_risk, rs.calculated_risk, 0)'
        : 'COALESCE(rs.current_risk, rs.calculated_risk, 0)';

    $stmt = $db->prepare("
        SELECT r.id, {$score_expr} AS score
        FROM risks r
        LEFT JOIN risk_scoring rs ON rs.id = r.id
        WHERE r.status != 'Closed' {$scope_sql}
    ");
    $stmt->execute();
    $risks = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    db_close($db);

    $levels = function_exists('get_risk_levels') ? get_risk_levels() : [];
    if (is_array($levels)) {
        usort($levels, static function ($a, $b) {
            return ((float) ($b['value'] ?? 0)) <=> ((float) ($a['value'] ?? 0));
        });
    }

    $counts = [];
    foreach ($risks as $row) {
        $score = (float) ($row['score'] ?? 0);
        $label = 'Insignificant';
        if (is_array($levels) && $levels !== []) {
            foreach ($levels as $level) {
                if ($score >= (float) ($level['value'] ?? 0)) {
                    $label = (string) ($level['display_name'] ?? $level['name'] ?? 'Level');
                    break;
                }
            }
        }
        if (!isset($counts[$label])) {
            $counts[$label] = 0;
        }
        $counts[$label]++;
    }

    $slices = [];
    $i = 0;
    $palette = ['#36A2EB', '#FF6384', '#4BC0C0', '#FFCE56', '#9966FF', '#FF9F40', '#66BB6A'];
    foreach ($counts as $label => $cnt) {
        $color = $palette[$i % count($palette)];
        if (function_exists('getRiskColor')) {
            $maybe = getRiskColor($label);
            if (is_string($maybe) && $maybe !== '') {
                $color = $maybe;
            }
        }
        $slices[] = [
            'label' => (string) $label,
            'data' => (int) $cnt,
            'color' => $color,
        ];
        $i++;
    }

    return $slices;
}

/**
 * @param list<array<string, mixed>> $rows
 * @return list<array{label: string, data: int, color: string}>
 */
function reports_chart_data_rows_to_slices(array $rows): array
{
    $palette = ['#36A2EB', '#FF6384', '#4BC0C0', '#FFCE56', '#9966FF', '#FF9F40', '#66BB6A'];
    $slices = [];
    foreach ($rows as $i => $row) {
        $slices[] = [
            'label' => (string) ($row['label'] ?? 'Unknown'),
            'data' => (int) ($row['cnt'] ?? $row['data'] ?? 0),
            'color' => $palette[$i % count($palette)],
        ];
    }

    return $slices;
}
