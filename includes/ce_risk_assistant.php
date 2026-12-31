<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

require_once __DIR__ . '/ce_iso_control_library.php';
require_once __DIR__ . '/ce_control_library_db.php';

const CE_LEARNING_MIN_SAMPLES = 3;
const CE_LEARNING_SETTING_APPLY = 'ce_learning_apply_to_scoring';

/**
 * @param array<string, mixed>|null $data keyed by control_id
 */
function ce_assistant_learning_test_override(?array $data): void
{
    if ($data === null) {
        unset($GLOBALS['ce_assistant_learning_test_override']);
        return;
    }
    $GLOBALS['ce_assistant_learning_test_override'] = $data;
}

function ce_learning_apply_to_scoring(): bool
{
    if (!function_exists('get_setting')) {
        return false;
    }

    return get_setting(CE_LEARNING_SETTING_APPLY) === '1';
}

/**
 * Ensure learning table exists (lazy migration).
 */
function ce_assistant_ensure_learning_table(): bool
{
    if (!function_exists('db_open') || !function_exists('table_exists')) {
        return false;
    }
    if (table_exists('ce_control_effectiveness_learning')) {
        return true;
    }

    $db = db_open();
    $db->exec("
        CREATE TABLE IF NOT EXISTS ce_control_effectiveness_learning (
            control_id INT NOT NULL PRIMARY KEY,
            expected_ce_l DECIMAL(8,4) NOT NULL DEFAULT 0,
            expected_ce_i DECIMAL(8,4) NOT NULL DEFAULT 0,
            actual_reduction_l DECIMAL(8,4) NOT NULL DEFAULT 0,
            actual_reduction_i DECIMAL(8,4) NOT NULL DEFAULT 0,
            sample_count INT NOT NULL DEFAULT 0,
            last_updated DATETIME NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8
    ");
    db_close($db);

    return table_exists('ce_control_effectiveness_learning');
}

/**
 * Learned CE fractions for a catalog control (moving average when enough samples).
 *
 * @return array{CE_L: float, CE_I: float, sample_count: int, active: bool}|null
 */
function ce_learned_effectiveness(int $control_id): ?array
{
    if ($control_id <= 0) {
        return null;
    }

    if (array_key_exists('ce_assistant_learning_test_override', $GLOBALS)) {
        $row = $GLOBALS['ce_assistant_learning_test_override'][$control_id] ?? null;
        if ($row === null) {
            return null;
        }

        return [
            'CE_L' => (float) ($row['CE_L'] ?? $row['actual_reduction_l'] ?? 0),
            'CE_I' => (float) ($row['CE_I'] ?? $row['actual_reduction_i'] ?? 0),
            'sample_count' => (int) ($row['sample_count'] ?? CE_LEARNING_MIN_SAMPLES),
            'active' => (int) ($row['sample_count'] ?? 0) >= CE_LEARNING_MIN_SAMPLES,
        ];
    }

    if (!ce_assistant_ensure_learning_table()) {
        return null;
    }

    $db = db_open();
    $stmt = $db->prepare('
        SELECT expected_ce_l, expected_ce_i, actual_reduction_l, actual_reduction_i, sample_count
        FROM ce_control_effectiveness_learning WHERE control_id = :id LIMIT 1
    ');
    $stmt->bindValue(':id', $control_id, PDO::PARAM_INT);
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    db_close($db);

    if (!$row || (int) ($row['sample_count'] ?? 0) < CE_LEARNING_MIN_SAMPLES) {
        return null;
    }

    return [
        'CE_L' => (float) ($row['actual_reduction_l'] ?? 0),
        'CE_I' => (float) ($row['actual_reduction_i'] ?? 0),
        'sample_count' => (int) $row['sample_count'],
        'active' => true,
    ];
}

/**
 * Record observation after risk score persist (expected vs actual marginal reduction).
 */
function ce_assistant_record_learning_observation(
    int $control_id,
    float $expected_ce_l,
    float $expected_ce_i,
    float $actual_reduction_l,
    float $actual_reduction_i
): bool {
    if ($control_id <= 0 || !ce_assistant_ensure_learning_table()) {
        return false;
    }

    $db = db_open();
    $stmt = $db->prepare('SELECT sample_count, actual_reduction_l, actual_reduction_i FROM ce_control_effectiveness_learning WHERE control_id = :id');
    $stmt->bindValue(':id', $control_id, PDO::PARAM_INT);
    $stmt->execute();
    $existing = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($existing) {
        $n = (int) $existing['sample_count'] + 1;
        $alpha = 1.0 / min($n, 20);
        $new_l = (1.0 - $alpha) * (float) $existing['actual_reduction_l'] + $alpha * $actual_reduction_l;
        $new_i = (1.0 - $alpha) * (float) $existing['actual_reduction_i'] + $alpha * $actual_reduction_i;
        $upd = $db->prepare('
            UPDATE ce_control_effectiveness_learning
            SET expected_ce_l = :ecl, expected_ce_i = :eci,
                actual_reduction_l = :arl, actual_reduction_i = :ari,
                sample_count = :n, last_updated = NOW()
            WHERE control_id = :id
        ');
        $upd->execute([
            ':ecl' => $expected_ce_l,
            ':eci' => $expected_ce_i,
            ':arl' => $new_l,
            ':ari' => $new_i,
            ':n' => $n,
            ':id' => $control_id,
        ]);
    } else {
        $ins = $db->prepare('
            INSERT INTO ce_control_effectiveness_learning
            (control_id, expected_ce_l, expected_ce_i, actual_reduction_l, actual_reduction_i, sample_count, last_updated)
            VALUES (:id, :ecl, :eci, :arl, :ari, 1, NOW())
        ');
        $ins->execute([
            ':id' => $control_id,
            ':ecl' => $expected_ce_l,
            ':eci' => $expected_ce_i,
            ':arl' => $actual_reduction_l,
            ':ari' => $actual_reduction_i,
        ]);
    }
    db_close($db);

    return true;
}

/**
 * Technology labels for a risk (junction table; not a column on risks).
 */
function ce_assistant_load_risk_technology_names(int $internal_id): string
{
    if ($internal_id <= 0 || !function_exists('db_open')) {
        return '';
    }

    try {
        $db = db_open();
        $stmt = $db->prepare(
            'SELECT GROUP_CONCAT(DISTINCT t.name ORDER BY t.name SEPARATOR \', \') AS names
             FROM risk_to_technology rtt
             INNER JOIN technology t ON t.value = rtt.technology_id
             WHERE rtt.risk_id = :id'
        );
        $stmt->bindValue(':id', $internal_id, PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        db_close($db);

        return (string) ($row['names'] ?? '');
    } catch (Throwable $e) {
        if (isset($db)) {
            db_close($db);
        }

        return '';
    }
}

/**
 * Load risk metadata for recommendations.
 *
 * @return array<string, mixed>
 */
function ce_assistant_load_risk_context(int $internal_id): array
{
    $ctx = [
        'category' => '',
        'technology' => '',
        'asset_type' => '',
        'cia' => ['C' => 0, 'I' => 0, 'A' => 0],
    ];

    if ($internal_id <= 0 || !function_exists('db_open')) {
        return $ctx;
    }

    // Only columns that exist on risks; technology is via risk_to_technology (render-safe
    // field_exists can falsely return true and break SELECT during light render).
    $candidate_cols = ['category', 'confidentiality_impact', 'integrity_impact', 'availability_impact'];
    $cols = [];
    if (function_exists('field_exists_in_table')) {
        foreach ($candidate_cols as $c) {
            if (field_exists_in_table($c, 'risks')) {
                $cols[] = $c;
            }
        }
    } else {
        $cols = ['category'];
    }

    $row = null;
    if ($cols !== []) {
        try {
            $db = db_open();
            $stmt = $db->prepare('SELECT ' . implode(', ', $cols) . ' FROM risks WHERE id = :id LIMIT 1');
            $stmt->bindValue(':id', $internal_id, PDO::PARAM_INT);
            $stmt->execute();
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            db_close($db);
        } catch (Throwable $e) {
            if (isset($db)) {
                db_close($db);
            }
            $row = null;
        }
    }

    if (!$row) {
        $ctx['technology'] = ce_assistant_load_risk_technology_names($internal_id);

        return $ctx;
    }

    $ctx['category'] = (string) ($row['category'] ?? '');
    $ctx['technology'] = ce_assistant_load_risk_technology_names($internal_id);
    $ctx['asset_type'] = $ctx['technology'] !== '' ? $ctx['technology'] : $ctx['category'];
    $ctx['cia'] = [
        'C' => (int) ($row['confidentiality_impact'] ?? 0),
        'I' => (int) ($row['integrity_impact'] ?? 0),
        'A' => (int) ($row['availability_impact'] ?? 0),
    ];

    return $ctx;
}

/**
 * DB-driven control recommendations from ce_control_library.
 *
 * @param array<string, mixed> $scores get_risk_scores() result
 * @param array<string, mixed> $context enrichment context
 * @return array<int, array<string, mixed>>
 */
function ce_assistant_control_recommendations(array $scores, array $context = []): array
{
    $risk_id = (int) ($scores['risk_id'] ?? $scores['internal_id'] ?? 0);
    if ($risk_id <= 0) {
        return [];
    }

    if (!function_exists('ce_get_control_library')) {
        require_once __DIR__ . '/ce_control_library_db.php';
    }

    $top = ce_get_control_library($risk_id, [
        'limit' => 8,
        'min_score' => 0.0,
    ]);

    $out = [];
    foreach ($top as $ctrl) {
        $score = (float) ($ctrl['score'] ?? $ctrl['match_score'] ?? 0);
        $priority = $score >= 50 ? 'high' : ($score >= 20 ? 'medium' : 'low');
        $title = (string) ($ctrl['title'] ?? $ctrl['name'] ?? $ctrl['control_id'] ?? '');
        $explanation = (array) ($ctrl['explanation'] ?? []);
        $summary_lines = (array) ($explanation['summary'] ?? []);
        $reason = (string) ($ctrl['ai_summary'] ?? '');
        if ($reason === '' && $summary_lines !== []) {
            $reason = implode('; ', array_map('strval', $summary_lines));
        }
        if ($reason === '') {
            $reason = 'Matched from CE Control Library';
        }

        $out[] = [
            'control_id' => (string) ($ctrl['control_id'] ?? ''),
            'name' => $title,
            'title' => $title,
            'description' => (string) ($ctrl['description'] ?? ''),
            'framework' => (string) ($ctrl['framework'] ?? ''),
            'domain' => (string) ($ctrl['domain'] ?? ''),
            'control_class' => (string) ($ctrl['control_class'] ?? ''),
            'cia' => (array) ($ctrl['cia'] ?? []),
            'tags' => (array) ($ctrl['tags'] ?? []),
            'threats' => (array) ($ctrl['threats'] ?? []),
            'threat_ids' => (array) ($ctrl['threat_ids'] ?? []),
            'ai_summary' => (string) ($ctrl['ai_summary'] ?? ''),
            'type' => (string) ($ctrl['category'] ?? $ctrl['control_type'] ?? ''),
            'priority' => $priority,
            'reason' => $reason,
            'match_score' => $score,
            'rank_score' => $score,
            'explanation' => $explanation,
            'source' => 'ce_control_library',
        ];
    }

    return $out;
}

/**
 * Linear regression trend from score history.
 *
 * @param array<int, array{score: float, ts: int}> $points
 * @return array{direction: string, velocity: float, forecast_30d: int}
 */
function ce_assistant_compute_trend(array $points): array
{
    if (count($points) < 2) {
        $last = (float) ($points[0]['score'] ?? 0);

        return [
            'direction' => 'stable',
            'velocity' => 0.0,
            'forecast_30d' => (int) round($last),
            'points' => count($points),
        ];
    }

    $n = count($points);
    $sum_x = $sum_y = $sum_xy = $sum_xx = 0.0;
    $t0 = (int) $points[0]['ts'];
    foreach ($points as $p) {
        $x = ((int) $p['ts'] - $t0) / 86400.0;
        $y = (float) $p['score'];
        $sum_x += $x;
        $sum_y += $y;
        $sum_xy += $x * $y;
        $sum_xx += $x * $x;
    }
    $den = ($n * $sum_xx - $sum_x * $sum_x);
    $slope = abs($den) < 1e-9 ? 0.0 : ($n * $sum_xy - $sum_x * $sum_y) / $den;
    $last_score = (float) $points[$n - 1]['score'];
    $forecast = max(1.0, min(25.0, $last_score + $slope * 30.0));

    $direction = 'stable';
    if ($slope < -0.05) {
        $direction = 'decreasing';
    } elseif ($slope > 0.05) {
        $direction = 'increasing';
    }

    return [
        'direction' => $direction,
        'velocity' => round($slope, 2),
        'forecast_30d' => (int) round($forecast),
        'points' => $n,
    ];
}

/**
 * @return array<int, array{score: float, ts: int, date: string}>
 */
function ce_assistant_load_score_history(int $internal_id, string $leg = 'current', int $limit = 24): array
{
    if ($internal_id <= 0 || !function_exists('db_open') || !function_exists('table_exists')) {
        return [];
    }

    $table = $leg === 'target' ? 'target_risk_scoring_history' : 'current_risk_scoring_history';
    $col = $leg === 'target' ? 'target_risk' : 'current_risk';
    if (!table_exists($table)) {
        return [];
    }

    $db = db_open();
    $stmt = $db->prepare("
        SELECT {$col} AS score, last_update FROM {$table}
        WHERE risk_id = :id ORDER BY last_update ASC LIMIT " . (int) $limit
    );
    $stmt->bindValue(':id', $internal_id, PDO::PARAM_INT);
    $stmt->execute();
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    db_close($db);

    $out = [];
    foreach ($rows as $r) {
        $ts = strtotime((string) ($r['last_update'] ?? '')) ?: time();
        $out[] = [
            'score' => (float) ($r['score'] ?? 0),
            'ts' => $ts,
            'date' => date('Y-m-d', $ts),
        ];
    }

    return $out;
}

/**
 * @param array<string, mixed> $scores
 * @return array<string, mixed>
 */
function ce_assistant_build_trend(array $scores): array
{
    $internal = (int) ($scores['internal_id'] ?? 0);
    $history = ce_assistant_load_score_history($internal, 'current');
    $trend = ce_assistant_compute_trend(array_map(static fn ($p) => ['score' => $p['score'], 'ts' => $p['ts']], $history));

    return array_merge($trend, [
        'history' => $history,
        'current_score' => (int) round((float) (($scores['current']['score_display'] ?? $scores['current']['score'] ?? 0))),
    ]);
}

/**
 * Natural-language explain from structured P3/P4 data.
 *
 * @param array<string, mixed> $scores
 */
function generate_ai_explain(array $scores): string
{
    $inh = (int) round((float) (($scores['inherent']['score_display'] ?? $scores['inherent']['score'] ?? 0)));
    $cur = (int) round((float) (($scores['current']['score_display'] ?? $scores['current']['score'] ?? 0)));
    $tgt = (int) round((float) (($scores['target']['score_display'] ?? $scores['target']['score'] ?? 0)));

    $parts = [];

    if ($cur < $inh) {
        $parts[] = sprintf('The risk is currently reduced from %d to %d', $inh, $cur);
        $attr = (array) (($scores['explain']['attribution']['current'] ?? []) ?: []);
        $top = $attr[0] ?? null;
        if ($top && (int) ($top['risk_delta'] ?? 0) < 0) {
            $parts[0] .= ' due to strong ' . strtolower((string) ($top['name'] ?? 'control')) . ' controls';
        }
        $parts[0] .= '.';
    } else {
        $parts[] = sprintf('Current risk score is %d (inherent %d).', $cur, $inh);
    }

    $d_tc = $tgt - $cur;
    if ($d_tc < 0) {
        $parts[] = 'Planned controls are expected to further reduce risk to ' . $tgt . '.';
    } elseif ($d_tc === 0) {
        $ignored = (array) ($scores['explain']['ignored_controls'] ?? []);
        if ($ignored !== []) {
            $parts[] = 'Planned improvements have limited impact because they do not significantly exceed existing effectiveness.';
        } else {
            $parts[] = 'Target risk matches current risk; no additional mitigation increment is modeled.';
        }
    } else {
        $parts[] = 'Target risk is higher than current, indicating potential control degradation in the plan.';
    }

    $rec = (array) ($scores['recommendation'] ?? []);
    $axis = (string) ($rec['dominant_axis'] ?? 'likelihood');
    if ($axis === 'likelihood') {
        $parts[] = 'To further reduce risk, focus on likelihood controls such as monitoring and detection.';
    } else {
        $parts[] = 'To further reduce risk, focus on impact controls such as containment and recovery.';
    }

    $appetite = (array) ($scores['appetite'] ?? []);
    if (!empty($appetite['within_appetite'])) {
        $parts[] = 'The risk is within appetite but should be monitored.';
    } elseif (isset($appetite['gap'])) {
        $parts[] = 'The risk exceeds appetite by ' . abs((float) $appetite['gap']) . ' points.';
    }

    $trend = (array) ($scores['trend'] ?? []);
    if (($trend['direction'] ?? '') === 'increasing') {
        $parts[] = 'Historical trend shows risk increasing; prioritize remediation.';
    } elseif (($trend['direction'] ?? '') === 'decreasing') {
        $parts[] = 'Historical trend shows improving risk posture.';
    }

    return implode(' ', $parts);
}

/**
 * Combine P3 + ISO + trend + appetite.
 *
 * @param array<string, mixed> $scores
 * @return array<string, mixed>
 */
function ce_assistant_build_smart_advice(array $scores, array $control_recommendations): array
{
    $appetite = (array) ($scores['appetite'] ?? []);
    $trend = (array) ($scores['trend'] ?? []);
    $within = !empty($appetite['within_appetite']);
    $gap = (float) ($appetite['gap'] ?? 0);

    if ($within && $gap <= 2) {
        $summary = 'Risk is under control but close to appetite threshold';
    } elseif ($within) {
        $summary = 'Risk is within appetite';
    } else {
        $summary = 'Risk exceeds appetite; remediation recommended';
    }

    $actions = [];
    foreach (array_slice($control_recommendations, 0, 3) as $rec) {
        $actions[] = 'Add ' . strtolower((string) ($rec['name'] ?? 'control')) . ' (' . (string) ($rec['control_id'] ?? '') . ')';
    }

    $rec_p3 = (array) ($scores['recommendation'] ?? []);
    if (!empty($rec_p3['advice'])) {
        $actions[] = (string) $rec_p3['advice'];
    }

    if (($trend['direction'] ?? '') === 'increasing') {
        $actions[] = 'Review control effectiveness in 30 days (worsening trend)';
    } else {
        $actions[] = 'Review control effectiveness in 30 days';
    }

    return [
        'summary' => $summary,
        'actions' => array_values(array_unique($actions)),
    ];
}

/**
 * Portfolio prioritization across open risks.
 *
 * @return array<int, array<string, mixed>>
 */
function get_portfolio_risk_priority(?int $limit = 10): array
{
    if (!function_exists('db_open') || !function_exists('get_risk_scores')) {
        return [];
    }

    $db = db_open();
    $status_filter = '(r.status = 0 OR r.status = \'0\' OR r.status = \'Open\' OR r.status IS NULL OR r.status = \'\')';
    $stmt = $db->query("
        SELECT r.id FROM risks r
        INNER JOIN risk_scoring rs ON rs.id = r.id
        WHERE {$status_filter}
        ORDER BY rs.calculated_risk DESC
        LIMIT 200
    ");
    $ids = $stmt ? $stmt->fetchAll(PDO::FETCH_COLUMN) : [];
    db_close($db);

    $ranked = [];
    $threshold = function_exists('ce_risk_appetite_threshold') ? ce_risk_appetite_threshold() : 8.0;

    foreach ($ids as $internal_id) {
        $internal_id = (int) $internal_id;
        $display_id = get_display_risk_id($internal_id);
        $scores = get_risk_scores($display_id);
        if ($scores === false) {
            continue;
        }

        $inh = (float) (($scores['inherent']['score_display'] ?? $scores['inherent']['score'] ?? 0));
        $tgt = (float) (($scores['target']['score_display'] ?? $scores['target']['score'] ?? 0));
        $cur_count = (int) ($scores['controls']['current_count'] ?? 0);
        $appetite_gap = max(0.0, $tgt - $threshold);

        $trend = ce_assistant_build_trend($scores);
        $trend_penalty = ($trend['direction'] ?? '') === 'increasing' ? 0.15 : 0.0;
        $control_gap = $cur_count === 0 ? 0.25 : max(0.0, 0.15 - $cur_count * 0.03);

        $priority_score = min(1.0,
            ($inh / 25.0) * 0.35
            + min(1.0, $appetite_gap / 10.0) * 0.30
            + $control_gap
            + $trend_penalty
        );

        $reasons = [];
        if ($inh >= 15) {
            $reasons[] = 'High inherent risk';
        }
        if ($cur_count === 0) {
            $reasons[] = 'Low control coverage';
        }
        if ($appetite_gap > 0) {
            $reasons[] = 'Above appetite';
        }
        if ($trend_penalty > 0) {
            $reasons[] = 'Worsening trend';
        }
        if ($reasons === []) {
            $reasons[] = 'Elevated composite priority';
        }

        $ranked[] = [
            'risk_id' => $display_id,
            'internal_id' => $internal_id,
            'priority_score' => round($priority_score, 2),
            'reason' => implode(' + ', $reasons),
            'inherent_score' => (int) round($inh),
            'target_score' => (int) round($tgt),
        ];
    }

    usort($ranked, static fn ($a, $b) => ($b['priority_score'] ?? 0) <=> ($a['priority_score'] ?? 0));

    if ($limit !== null && $limit > 0) {
        return array_slice($ranked, 0, $limit);
    }

    return $ranked;
}

/**
 * Record learning samples from persisted scores and control attribution.
 *
 * @param array<string, mixed> $scores
 * @param array<int, array<string, mixed>> $current_controls
 */
function ce_assistant_record_learning_from_scores(array $scores, array $current_controls): void
{
    if (!function_exists('ce_intelligence_control_attribution')) {
        require_once __DIR__ . '/ce_risk_intelligence.php';
    }
    $classicL = (int) ($scores['inherent']['L'] ?? 1);
    $classicI = (int) ($scores['inherent']['I'] ?? 1);
    $attr = ce_intelligence_control_attribution($classicL, $classicI, $current_controls, 'current');

    foreach ($current_controls as $row) {
        $cid = (int) ($row['control_id'] ?? 0);
        if ($cid <= 0) {
            continue;
        }
        $expected_l = ce_row_axis_aggregate_fraction($row, 'likelihood');
        $expected_i = ce_row_axis_aggregate_fraction($row, 'impact');
        $marginal = 0.0;
        foreach ($attr as $a) {
            if ((int) ($a['id'] ?? 0) === $cid) {
                $marginal = abs((float) ($a['risk_delta'] ?? 0)) / max(1.0, (float) (($scores['inherent']['score'] ?? 1)));
                break;
            }
        }
        ce_assistant_record_learning_observation($cid, $expected_l, $expected_i, min(1.0, $expected_l * $marginal + $marginal * 0.1), min(1.0, $expected_i * $marginal + $marginal * 0.1));
    }
}

/**
 * P4 enrichment layer (called after P3; preserves all P3 keys).
 *
 * @param array<string, mixed> $scores
 * @param array<string, mixed> $context
 * @return array<string, mixed>
 */
function ce_assistant_enrich_scores(array $scores, array $context = []): array
{
    $scores['trend'] = ce_assistant_build_trend($scores);
    $scores['control_recommendations'] = ce_assistant_control_recommendations($scores, $context);
    $scores['ai_explain'] = generate_ai_explain($scores);
    $scores['smart_advice'] = ce_assistant_build_smart_advice($scores, $scores['control_recommendations']);

    if (!function_exists('ce_compliance_enrich_scores')) {
        require_once __DIR__ . '/ce_compliance_intelligence.php';
    }
    $scores = ce_compliance_enrich_scores($scores, $context);

    return $scores;
}
