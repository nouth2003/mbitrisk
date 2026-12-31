<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

require_once realpath(__DIR__ . '/functions_control_maturity.php');
require_once realpath(__DIR__ . '/ce_risk_scoring.php');

/**
 * Minimum risk score treated as "High" for coverage analytics.
 */
function ce_coverage_high_risk_threshold(): float
{
    static $threshold = null;
    if ($threshold !== null) {
        return $threshold;
    }

    $threshold = 7.0;

    if (!function_exists('table_exists') || !table_exists('risk_levels')) {
        return $threshold;
    }

    $db = db_open();
    $stmt = $db->query("
        SELECT MIN(value) AS min_value
        FROM risk_levels
        WHERE LOWER(COALESCE(NULLIF(display_name, ''), name)) LIKE '%high%'
    ");
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    db_close($db);

    if ($row && isset($row['min_value']) && is_numeric($row['min_value'])) {
        $threshold = (float) $row['min_value'];
    }

    return $threshold;
}

/**
 * Apply ce_confidence multiplier at aggregation time (stored EL/EI unchanged).
 */
function ce_apply_confidence(float $fraction, array $control): float
{
    return ce_row_effective_fraction($fraction, $control);
}

/**
 * Combined CE scalar for coverage (average of L and I after confidence).
 */
function ce_row_scalar_for_coverage(array $row): float
{
    $el = ce_row_effective_fraction((float) ($row['effectiveness_likelihood'] ?? 0), $row);
    $ei = ce_row_effective_fraction((float) ($row['effectiveness_impact'] ?? 0), $row);

    return ($el + $ei) / 2.0;
}

/**
 * Coverage analytics for one catalog control.
 *
 * @return array{
 *   control_id: int,
 *   risk_count: int,
 *   avg_ce: float,
 *   high_risk_coverage: int,
 *   coverage_level: string
 * }
 */
function ce_get_control_coverage(int $control_id): array
{
    $empty = [
        'control_id' => $control_id,
        'risk_count' => 0,
        'avg_ce' => 0.0,
        'high_risk_coverage' => 0,
        'coverage_level' => 'none',
    ];

    if ($control_id <= 0 || !function_exists('table_exists') || !table_exists('framework_controls')) {
        return $empty;
    }

    $db = db_open();

    $stmt = $db->prepare('SELECT id FROM framework_controls WHERE id = :id AND deleted = 0 LIMIT 1');
    $stmt->bindValue(':id', $control_id, PDO::PARAM_INT);
    $stmt->execute();
    if (!$stmt->fetchColumn()) {
        db_close($db);

        return $empty;
    }

    $stmt = $db->prepare("
        SELECT COUNT(DISTINCT m.risk_id) AS risk_count
        FROM mitigation_to_controls mtc
        INNER JOIN mitigations m ON m.id = mtc.mitigation_id
        INNER JOIN framework_controls fc ON fc.id = mtc.control_id AND fc.deleted = 0
        WHERE mtc.control_id = :control_id
    ");
    $stmt->bindValue(':control_id', $control_id, PDO::PARAM_INT);
    $stmt->execute();
    $risk_count = (int) ($stmt->fetchColumn() ?: 0);

    $high_threshold = ce_coverage_high_risk_threshold();
    $stmt = $db->prepare("
        SELECT COUNT(DISTINCT m.risk_id) AS high_count
        FROM mitigation_to_controls mtc
        INNER JOIN mitigations m ON m.id = mtc.mitigation_id
        INNER JOIN risk_scoring rs ON rs.id = m.risk_id
        WHERE mtc.control_id = :control_id
          AND rs.calculated_risk >= :high_threshold
    ");
    $stmt->bindValue(':control_id', $control_id, PDO::PARAM_INT);
    $stmt->bindValue(':high_threshold', $high_threshold);
    $stmt->execute();
    $high_risk_coverage = (int) ($stmt->fetchColumn() ?: 0);

    $avg_ce = 0.0;
    if (table_exists('risk_control_effectiveness')) {
        $confidence_col = function_exists('field_exists_in_table') && field_exists_in_table('ce_confidence', 'risk_control_effectiveness')
            ? ', rce.ce_confidence'
            : '';
        $stmt = $db->prepare("
            SELECT rce.effectiveness_likelihood, rce.effectiveness_impact{$confidence_col}
            FROM risk_control_effectiveness rce
            INNER JOIN mitigations m ON m.risk_id = rce.risk_id
            INNER JOIN mitigation_to_controls mtc ON mtc.mitigation_id = m.id AND mtc.control_id = rce.control_id
            WHERE rce.control_id = :control_id
              AND rce.status = 'current'
        ");
        $stmt->bindValue(':control_id', $control_id, PDO::PARAM_INT);
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if ($rows !== []) {
            $sum = 0.0;
            foreach ($rows as $row) {
                $sum += ce_row_scalar_for_coverage($row);
            }
            $avg_ce = round($sum / count($rows), 4);
        }
    }

    db_close($db);

    $coverage_level = 'none';
    if ($risk_count > 0) {
        if ($high_risk_coverage >= 1 && $avg_ce >= 0.5) {
            $coverage_level = 'strong';
        } elseif ($risk_count >= 1) {
            $coverage_level = 'partial';
        }
    }

    return [
        'control_id' => $control_id,
        'risk_count' => $risk_count,
        'avg_ce' => $avg_ce,
        'high_risk_coverage' => $high_risk_coverage,
        'coverage_level' => $coverage_level,
    ];
}

/**
 * OPT-04: Batch coverage analytics for a page of catalog controls (3 grouped queries on 1 connection
 * instead of 4 * N per-row queries).
 *
 * @param array<int, int> $control_ids
 * @return array<int, array{control_id:int,risk_count:int,avg_ce:float,high_risk_coverage:int,coverage_level:string}>
 */
function ce_get_controls_coverage_batch(array $control_ids): array
{
    $ids = [];
    foreach ($control_ids as $cid) {
        $iv = (int) $cid;
        if ($iv > 0) {
            $ids[$iv] = $iv;
        }
    }
    if (empty($ids)) {
        return [];
    }

    $results = [];
    foreach ($ids as $cid) {
        $results[$cid] = [
            'control_id' => $cid,
            'risk_count' => 0,
            'avg_ce' => 0.0,
            'high_risk_coverage' => 0,
            'coverage_level' => 'none',
        ];
    }

    if (!function_exists('table_exists') || !table_exists('framework_controls')) {
        return $results;
    }

    $idListSql = implode(',', array_values($ids));
    $high_threshold = ce_coverage_high_risk_threshold();
    $db = db_open();

    // 1. Risk counts per control
    $stmt = $db->query("
        SELECT mtc.control_id, COUNT(DISTINCT m.risk_id) AS risk_count
        FROM mitigation_to_controls mtc
        INNER JOIN mitigations m ON m.id = mtc.mitigation_id
        INNER JOIN framework_controls fc ON fc.id = mtc.control_id AND fc.deleted = 0
        WHERE mtc.control_id IN ({$idListSql})
        GROUP BY mtc.control_id
    ");
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $cid = (int) $row['control_id'];
        if (isset($results[$cid])) {
            $results[$cid]['risk_count'] = (int) ($row['risk_count'] ?: 0);
        }
    }

    // 2. High-risk coverage counts per control
    $stmt = $db->prepare("
        SELECT mtc.control_id, COUNT(DISTINCT m.risk_id) AS high_count
        FROM mitigation_to_controls mtc
        INNER JOIN mitigations m ON m.id = mtc.mitigation_id
        INNER JOIN risk_scoring rs ON rs.id = m.risk_id
        WHERE mtc.control_id IN ({$idListSql})
          AND rs.calculated_risk >= :high_threshold
        GROUP BY mtc.control_id
    ");
    $stmt->bindValue(':high_threshold', $high_threshold);
    $stmt->execute();
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $cid = (int) $row['control_id'];
        if (isset($results[$cid])) {
            $results[$cid]['high_risk_coverage'] = (int) ($row['high_count'] ?: 0);
        }
    }

    // 3. Current RCE rows per control
    if (table_exists('risk_control_effectiveness')) {
        $confidence_col = function_exists('field_exists_in_table') && field_exists_in_table('ce_confidence', 'risk_control_effectiveness')
            ? ', rce.ce_confidence'
            : '';
        $stmt = $db->query("
            SELECT rce.control_id, rce.effectiveness_likelihood, rce.effectiveness_impact{$confidence_col}
            FROM risk_control_effectiveness rce
            INNER JOIN mitigations m ON m.risk_id = rce.risk_id
            INNER JOIN mitigation_to_controls mtc ON mtc.mitigation_id = m.id AND mtc.control_id = rce.control_id
            WHERE rce.control_id IN ({$idListSql})
              AND rce.status = 'current'
        ");
        $byControl = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $byControl[(int) $row['control_id']][] = $row;
        }
        foreach ($byControl as $cid => $rows) {
            if (!isset($results[$cid]) || empty($rows)) {
                continue;
            }
            $sum = 0.0;
            foreach ($rows as $row) {
                $sum += ce_row_scalar_for_coverage($row);
            }
            $results[$cid]['avg_ce'] = round($sum / count($rows), 4);
        }
    }

    db_close($db);

    foreach ($results as &$stat) {
        if ($stat['risk_count'] > 0) {
            if ($stat['high_risk_coverage'] >= 1 && $stat['avg_ce'] >= 0.5) {
                $stat['coverage_level'] = 'strong';
            } elseif ($stat['risk_count'] >= 1) {
                $stat['coverage_level'] = 'partial';
            }
        }
    }
    unset($stat);

    return $results;
}

/**
 * Render coverage stats on Governance control detail block.
 *
 * @param array{control_id:int,risk_count:int,avg_ce:float,high_risk_coverage:int,coverage_level:string}|null $preloadedStats
 */
function display_control_coverage_panel(int $control_id, ?array $preloadedStats = null): string
{
    global $escaper, $lang;

    if ($control_id <= 0) {
        return '';
    }

    $stats = $preloadedStats !== null ? $preloadedStats : ce_get_control_coverage($control_id);
    $risk_label = $lang['ControlCoverageRiskCount'] ?? 'Linked risks';
    $avg_label = $lang['ControlCoverageAvgCE'] ?? 'Avg CE';
    $high_label = $lang['ControlCoverageHighRisk'] ?? 'High-risk coverage';

    $badge_class = 'bg-secondary';
    $badge_text = $lang['ControlCoverageNone'] ?? 'No coverage';
    if ($stats['coverage_level'] === 'strong') {
        $badge_class = 'bg-success';
        $badge_text = $lang['ControlCoverageStrong'] ?? 'Strong coverage';
    } elseif ($stats['coverage_level'] === 'partial') {
        $badge_class = 'bg-warning text-dark';
        $badge_text = $lang['ControlCoveragePartial'] ?? 'Partial coverage';
    }

    $avg_pct = number_format((float) $stats['avg_ce'] * 100.0, 1) . '%';

    return "
        <div class='control-coverage-panel mt-2 mb-2 p-2 border rounded bg-light'>
            <div class='d-flex flex-wrap align-items-center gap-2 mb-1'>
                <strong class='me-1'>" . $escaper->escapeHtml($lang['ControlCoverageTitle'] ?? 'Risk coverage') . "</strong>
                <span class='badge {$badge_class}'>" . $escaper->escapeHtml($badge_text) . "</span>
            </div>
            <div class='row g-1 small'>
                <div class='col-sm-4'><span class='text-muted'>" . $escaper->escapeHtml($risk_label) . ":</span> " . $escaper->escapeHtml((string) $stats['risk_count']) . "</div>
                <div class='col-sm-4'><span class='text-muted'>" . $escaper->escapeHtml($avg_label) . ":</span> " . $escaper->escapeHtml($avg_pct) . "</div>
                <div class='col-sm-4'><span class='text-muted'>" . $escaper->escapeHtml($high_label) . ":</span> " . $escaper->escapeHtml((string) $stats['high_risk_coverage']) . "</div>
            </div>
        </div>
    ";
}
