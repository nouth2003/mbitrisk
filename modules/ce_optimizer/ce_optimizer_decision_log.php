<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

require_once __DIR__ . '/ce_optimizer_explain.php';

/**
 * Phase 3.3 — Decision log (audit + learning layer).
 */

function ce_optimizer_decision_log_ensure_schema(): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    if (!function_exists('field_exists_in_table')) {
        require_once dirname(__DIR__, 2) . '/includes/functions.php';
    }

    $db = db_open();
    if (!field_exists_in_table('id', 'ce_optimizer_decision_log')) {
        try {
            $db->exec(
                'CREATE TABLE IF NOT EXISTS ce_optimizer_decision_log (
                    id INT AUTO_INCREMENT PRIMARY KEY,
                    risk_id INT NOT NULL,
                    user_id INT DEFAULT NULL,
                    event_type VARCHAR(32) NOT NULL DEFAULT \'optimize\',
                    selected_controls JSON DEFAULT NULL,
                    rejected_controls JSON DEFAULT NULL,
                    total_cost DECIMAL(12,2) DEFAULT 0,
                    total_delta_r DECIMAL(10,4) DEFAULT 0,
                    reasoning JSON DEFAULT NULL,
                    confidence_score DECIMAL(5,4) DEFAULT NULL,
                    context_json JSON DEFAULT NULL,
                    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                    KEY idx_ce_opt_decision_risk (risk_id),
                    KEY idx_ce_opt_decision_user (user_id),
                    KEY idx_ce_opt_decision_created (created_at)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
            );
        } catch (Throwable $e) {
            // Table may exist with different shape.
        }
    }
    db_close($db);
}

/**
 * Build reasoning lines from an optimize/frontier result.
 *
 * @param array<string, mixed> $result
 * @return array<int, string>
 */
function ce_optimizer_decision_build_reasoning(array $result, string $event_type = 'optimize'): array
{
    $lines = [];
    $explanation = (array) ($result['explanation'] ?? []);

    foreach ((array) ($explanation['controls'] ?? []) as $ctrl) {
        if (!is_array($ctrl)) {
            continue;
        }
        $name = (string) ($ctrl['name'] ?? ('Control ' . ($ctrl['control_id'] ?? '')));
        $base = (float) ($ctrl['base_delta_r'] ?? 0);
        $summary = (string) ($ctrl['summary'] ?? '');
        if ($summary !== '') {
            $lines[] = $name . ' — ' . $summary;
        } elseif ($base > 0) {
            $lines[] = $name . ' selected — reduces risk by ' . number_format($base, 1);
        }
    }

    if ($lines === [] && !empty($result['selected_controls'])) {
        foreach ((array) $result['selected_controls'] as $row) {
            if (!is_array($row)) {
                continue;
            }
            $exp = ce_optimizer_explain_selection($row);
            $lines[] = (string) ($exp['summary'] ?? '');
        }
    }

    if ($lines === [] && $event_type === 'frontier') {
        $lines[] = 'User reviewed Pareto frontier trade-offs';
    }

    if ($lines === []) {
        $lines[] = 'Optimization completed within budget and constraints';
    }

    return array_values(array_filter($lines));
}

/**
 * Persist a decision log entry.
 *
 * @param array<string, mixed> $payload
 */
function ce_optimizer_decision_log_write(array $payload): ?int
{
    ce_optimizer_decision_log_ensure_schema();

    $risk_id = (int) ($payload['risk_id'] ?? 0);
    if ($risk_id <= 0) {
        return null;
    }

    $user_id = isset($payload['user_id']) ? (int) $payload['user_id'] : (int) ($_SESSION['uid'] ?? 0);
    if ($user_id <= 0) {
        $user_id = null;
    }

    $event_type = (string) ($payload['event_type'] ?? 'optimize');
    $selected = $payload['selected_controls'] ?? [];
    $rejected = $payload['rejected_controls'] ?? [];
    $reasoning = $payload['reasoning'] ?? [];
    if (is_string($reasoning)) {
        $reasoning = [$reasoning];
    }

    $total_cost = (float) ($payload['total_cost'] ?? 0);
    $total_delta_r = (float) ($payload['total_delta_r'] ?? 0);
    $confidence = isset($payload['confidence_score']) ? (float) $payload['confidence_score'] : null;
    $context = $payload['context_json'] ?? $payload['context'] ?? null;

    $db = db_open();
    $stmt = $db->prepare(
        'INSERT INTO ce_optimizer_decision_log
            (risk_id, user_id, event_type, selected_controls, rejected_controls,
             total_cost, total_delta_r, reasoning, confidence_score, context_json)
         VALUES
            (:risk_id, :user_id, :event_type, :selected, :rejected,
             :cost, :delta_r, :reasoning, :confidence, :context)'
    );
    $stmt->execute([
        ':risk_id' => $risk_id,
        ':user_id' => $user_id,
        ':event_type' => $event_type,
        ':selected' => json_encode($selected, JSON_UNESCAPED_UNICODE),
        ':rejected' => json_encode($rejected, JSON_UNESCAPED_UNICODE),
        ':cost' => $total_cost,
        ':delta_r' => $total_delta_r,
        ':reasoning' => json_encode(array_values((array) $reasoning), JSON_UNESCAPED_UNICODE),
        ':confidence' => $confidence,
        ':context' => $context !== null ? json_encode($context, JSON_UNESCAPED_UNICODE) : null,
    ]);
    $id = (int) $db->lastInsertId();
    db_close($db);

    return $id > 0 ? $id : null;
}

/**
 * Auto-log from optimize API result.
 *
 * @param array<string, mixed> $result
 */
function ce_optimizer_decision_log_from_optimize(int $risk_id, array $result, string $event_type = 'optimize'): ?int
{
    if (!empty($result['error'])) {
        return null;
    }

    $selected_ids = [];
    foreach ((array) ($result['selected_controls'] ?? []) as $row) {
        if (is_array($row) && !empty($row['control_id'])) {
            $selected_ids[] = (int) $row['control_id'];
        }
    }

    $reasoning = ce_optimizer_decision_build_reasoning($result, $event_type);

    return ce_optimizer_decision_log_write([
        'risk_id' => $risk_id,
        'event_type' => $event_type,
        'selected_controls' => $selected_ids,
        'rejected_controls' => (array) ($result['rejected_controls'] ?? []),
        'total_cost' => (float) ($result['total_cost'] ?? 0),
        'total_delta_r' => (float) ($result['total_risk_reduction'] ?? $result['delta_r'] ?? 0),
        'reasoning' => $reasoning,
        'context_json' => [
            'algorithm' => (string) ($result['algorithm'] ?? ''),
            'baseline_score' => (float) ($result['baseline_score'] ?? 0),
            'optimized_score' => (float) ($result['optimized_score'] ?? 0),
        ],
    ]);
}

/**
 * Fetch decision log entries for a risk.
 *
 * @return array<int, array<string, mixed>>
 */
function ce_optimizer_decision_log_list(int $risk_id, int $limit = 10): array
{
    ce_optimizer_decision_log_ensure_schema();

    $limit = max(1, min(50, $limit));
    $db = db_open();
    $stmt = $db->prepare(
        'SELECT id, risk_id, user_id, event_type, selected_controls, rejected_controls,
                total_cost, total_delta_r, reasoning, confidence_score, context_json, created_at
         FROM ce_optimizer_decision_log
         WHERE risk_id = :risk_id
         ORDER BY created_at DESC, id DESC
         LIMIT ' . (int) $limit
    );
    $stmt->execute([':risk_id' => $risk_id]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    db_close($db);

    foreach ($rows as &$row) {
        foreach (['selected_controls', 'rejected_controls', 'reasoning', 'context_json'] as $col) {
            if (!empty($row[$col]) && is_string($row[$col])) {
                $decoded = json_decode($row[$col], true);
                $row[$col] = is_array($decoded) ? $decoded : $row[$col];
            }
        }
        $row['id'] = (int) ($row['id'] ?? 0);
        $row['risk_id'] = (int) ($row['risk_id'] ?? 0);
        $row['user_id'] = isset($row['user_id']) ? (int) $row['user_id'] : null;
        $row['total_cost'] = (float) ($row['total_cost'] ?? 0);
        $row['total_delta_r'] = (float) ($row['total_delta_r'] ?? 0);
    }
    unset($row);

    return $rows;
}
