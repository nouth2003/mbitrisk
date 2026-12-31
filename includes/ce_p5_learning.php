<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

require_once __DIR__ . '/ce_control_library_db.php';

const CE_P5_LEARNING_MIN_SAMPLES = 3;

/**
 * Learned CE for a library control ref; >= 3 samples uses average else base from library.
 *
 * @return array{CE_L: float, CE_I: float, source: string, samples: int}
 */
function ce_p5_learned_effectiveness(string $control_ref, ?string $context = null): array
{
    $base_l = 0.0;
    $base_i = 0.0;

    if ($context !== null && $context !== '' && function_exists('table_exists') && table_exists('ce_control_overrides')) {
        $db = db_open();
        $stmt = $db->prepare('SELECT CE_L, CE_I FROM ce_control_overrides WHERE control_id = :cid AND context = :ctx LIMIT 1');
        $stmt->execute([':cid' => $control_ref, ':ctx' => $context]);
        $ov = $stmt->fetch(PDO::FETCH_ASSOC);
        db_close($db);
        if ($ov) {
            return [
                'CE_L' => (float) $ov['CE_L'],
                'CE_I' => (float) $ov['CE_I'],
                'source' => 'override',
                'samples' => 0,
            ];
        }
    }

    if (!function_exists('table_exists') || !table_exists('ce_control_learning')) {
        return ['CE_L' => $base_l, 'CE_I' => $base_i, 'source' => 'base', 'samples' => 0];
    }

    if (!function_exists('db_open')) {
        return ['CE_L' => $base_l, 'CE_I' => $base_i, 'source' => 'base', 'samples' => 0];
    }

    $db = db_open();
    $stmt = $db->prepare('
        SELECT COUNT(*) AS n, AVG(CE_L) AS avg_l, AVG(CE_I) AS avg_i
        FROM ce_control_learning WHERE control_id = :cid
    ');
    $stmt->execute([':cid' => $control_ref]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    db_close($db);

    $n = (int) ($row['n'] ?? 0);
    if ($n >= CE_P5_LEARNING_MIN_SAMPLES) {
        return [
            'CE_L' => (float) ($row['avg_l'] ?? $base_l),
            'CE_I' => (float) ($row['avg_i'] ?? $base_i),
            'source' => 'learned',
            'samples' => $n,
        ];
    }

    return ['CE_L' => $base_l, 'CE_I' => $base_i, 'source' => 'base', 'samples' => $n];
}

/**
 * Record learning sample after score persistence.
 */
function ce_p5_record_control_learning(
    string $control_ref,
    int $risk_id,
    float $before_score,
    float $after_score,
    float $ce_l,
    float $ce_i
): void {
    if (!function_exists('table_exists') || !table_exists('ce_control_learning')) {
        return;
    }

    $delta = $after_score - $before_score;
    $db = db_open();
    $stmt = $db->prepare('
        INSERT INTO ce_control_learning
        (control_id, risk_id, before_score, after_score, delta_score, CE_L, CE_I)
        VALUES (:cid, :rid, :before, :after, :delta, :cel, :cei)
    ');
    $stmt->execute([
        ':cid' => $control_ref,
        ':rid' => $risk_id,
        ':before' => $before_score,
        ':after' => $after_score,
        ':delta' => $delta,
        ':cel' => $ce_l,
        ':cei' => $ce_i,
    ]);
    db_close($db);

    if (function_exists('ce_p5_audit_log')) {
        ce_p5_audit_log('control_learning_recorded', [
            'control_id' => $control_ref,
            'risk_id' => $risk_id,
            'delta_score' => $delta,
        ]);
    }
}

/**
 * Hook from persist_risk_scores_from_ce — capture per-control learning.
 *
 * @param array<string, mixed> $before_scores
 * @param array<string, mixed> $after_scores
 * @param array<int, array<string, mixed>> $controls
 */
function ce_p5_learning_on_persist(
    int $risk_id,
    array $before_scores,
    array $after_scores,
    array $controls
): void {
    $before = (float) ($before_scores['current']['score'] ?? $before_scores['score'] ?? 0);
    $after = (float) ($after_scores['current']['score'] ?? $after_scores['score'] ?? 0);

    foreach ($controls as $ctrl) {
        $ref = (string) ($ctrl['control_ref'] ?? $ctrl['control_id'] ?? '');
        if ($ref === '' || preg_match('/^fc_\d+$/', $ref)) {
            continue;
        }
        $ce_l = (float) ($ctrl['ce_likelihood'] ?? $ctrl['effectiveness_likelihood'] ?? 0);
        $ce_i = (float) ($ctrl['ce_impact'] ?? $ctrl['effectiveness_impact'] ?? 0);
        ce_p5_record_control_learning($ref, $risk_id, $before, $after, $ce_l, $ce_i);
    }
}

/**
 * Dashboard: top controls by average learned CE.
 *
 * @return array<int, array<string, mixed>>
 */
function ce_p5_learning_dashboard_top(int $limit = 10): array
{
    if (!function_exists('table_exists') || !table_exists('ce_control_learning') || !table_exists('ce_control_library')) {
        return [];
    }

    $db = db_open();
    $stmt = $db->prepare('
        SELECT l.control_id, cl.title AS control_name,
               COUNT(l.id) AS usage_count,
               AVG((l.CE_L + l.CE_I) / 2) AS avg_ce,
               MAX(l.recorded_at) AS last_recorded
        FROM ce_control_learning l
        JOIN ce_control_library cl ON cl.control_id = l.control_id
        GROUP BY l.control_id, cl.title
        ORDER BY avg_ce DESC
        LIMIT :lim
    ');
    $stmt->bindValue(':lim', $limit, PDO::PARAM_INT);
    $stmt->execute();
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    db_close($db);

    return $rows;
}
