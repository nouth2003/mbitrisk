<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * Treatment audit events + observability metrics.
 */

const TREATMENT_AUDIT_STRATEGY_CHANGE = 'strategy_change';
const TREATMENT_AUDIT_FORCED_AVOID_LI = 'forced_avoid_li';
const TREATMENT_AUDIT_CONTROLS_REMOVED = 'controls_removed';
const TREATMENT_AUDIT_BLOCKED_TARGET_LI = 'blocked_target_li';
const TREATMENT_AUDIT_BLOCKED_CONTROLS = 'blocked_controls';
const TREATMENT_AUDIT_DEPRECATED_API = 'deprecated_api';
const TREATMENT_AUDIT_PERMISSION_DENIED = 'permission_denied';

const TREATMENT_AUDIT_RISK_VERSION_CREATED = 'risk_version_created';
const TREATMENT_AUDIT_RISK_VERSION_APPROVED = 'risk_version_approved';
const TREATMENT_AUDIT_RISK_VERSION_SUPERSEDED = 'risk_version_superseded';
const TREATMENT_AUDIT_RISK_VERSION_CONVERTED = 'risk_version_converted';
const TREATMENT_AUDIT_SCORING_MODE_CHANGED = 'scoring_mode_changed';
const TREATMENT_AUDIT_IMPORT_LI_APPLIED = 'import_li_applied';
const TREATMENT_AUDIT_SCORING_AMBIGUOUS = 'scoring_ambiguous';
const TREATMENT_AUDIT_SCORING_EXECUTED = 'scoring_executed';
const TREATMENT_AUDIT_RISK_VERSION_UPDATED = 'risk_version_updated';
const TREATMENT_AUDIT_CE_UPDATED = 'ce_updated';
const TREATMENT_AUDIT_MITIGATION_UPDATED = 'mitigation_updated';
const TREATMENT_AUDIT_SCORING_DRIFT_DETECTED = 'scoring_drift_detected';
const TREATMENT_AUDIT_HISTORICAL_DRIFT_DETECTED = 'historical_drift_detected';
const TREATMENT_AUDIT_REQUEST_SUMMARY = 'request_summary';

/**
 * Structured treatment audit entry (stored in target_risk_audit_log).
 *
 * @param array<string, mixed> $payload
 */
function audit_log_treatment_event(int $internal_risk_id, string $event_type, array $payload = []): void
{
    if ($internal_risk_id <= 0) {
        return;
    }

    $old = isset($payload['old']) ? json_encode($payload['old'], JSON_UNESCAPED_UNICODE) : null;
    $new = isset($payload['new']) ? json_encode($payload['new'], JSON_UNESCAPED_UNICODE) : null;
    $reason = trim((string) ($payload['reason'] ?? $event_type));
    $evidence = trim((string) ($payload['evidence'] ?? ''));

    if (!function_exists('risk_target_audit_log')) {
        require_once realpath(__DIR__ . '/risk_target_treatment.php');
    }

    risk_target_audit_log(
        $internal_risk_id,
        'treatment_event:' . $event_type,
        $old,
        $new,
        $reason,
        $evidence
    );

    if (function_exists('strategy_guard_metrics_increment')) {
        require_once realpath(__DIR__ . '/risk_strategy_guard.php');
        strategy_guard_metrics_increment('audit_' . $event_type);
    }
}

/**
 * Log deprecated API usage (removed endpoints).
 */
function log_deprecated_api_usage(string $endpoint): void
{
    $uid = isset($_SESSION['uid']) ? (int) $_SESSION['uid'] : 0;
    error_log('[DEPRECATED_API] endpoint=' . $endpoint . ' uid=' . $uid);

    if (function_exists('strategy_guard_metrics_increment')) {
        require_once realpath(__DIR__ . '/risk_strategy_guard.php');
        strategy_guard_metrics_increment('deprecated_api_' . preg_replace('/[^a-z0-9_]/i', '_', $endpoint));
    }
}

/**
 * Collect treatment observability metrics from DB + audit log.
 *
 * @return array<string, mixed>
 */
function risk_treatment_metrics_collect(): array
{
    $by_strategy = [
        RISK_TREATMENT_MITIGATE => 0,
        RISK_TREATMENT_AVOID => 0,
        RISK_TREATMENT_TRANSFER => 0,
        RISK_TREATMENT_ACCEPT => 0,
    ];
    $total_mitigations = 0;

    if (function_exists('table_exists') && table_exists('mitigations') && field_exists_in_table('treatment_strategy', 'mitigations')) {
        $db = db_open();
        $rows = $db->query("
            SELECT treatment_strategy, COUNT(*) AS cnt
            FROM mitigations
            GROUP BY treatment_strategy
        ")->fetchAll(PDO::FETCH_ASSOC);
        db_close($db);
        foreach ($rows as $row) {
            $slug = risk_target_treatment_normalize((string) ($row['treatment_strategy'] ?? RISK_TREATMENT_MITIGATE));
            $by_strategy[$slug] = (int) ($row['cnt'] ?? 0);
            $total_mitigations += (int) ($row['cnt'] ?? 0);
        }
    }

    $audit_counts = [
        'blocked_target_li' => 0,
        'blocked_controls' => 0,
        'forced_avoid_li' => 0,
        'controls_removed' => 0,
        'strategy_change' => 0,
    ];

    if (function_exists('risk_target_audit_schema_ready') && risk_target_audit_schema_ready()) {
        $db = db_open();
        $stmt = $db->query("
            SELECT field_changed, COUNT(*) AS cnt
            FROM target_risk_audit_log
            WHERE field_changed LIKE 'treatment_event:%'
            GROUP BY field_changed
        ");
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $type = str_replace('treatment_event:', '', (string) ($row['field_changed'] ?? ''));
            if (array_key_exists($type, $audit_counts)) {
                $audit_counts[$type] = (int) ($row['cnt'] ?? 0);
            }
        }
        db_close($db);
    }

    $runtime = function_exists('strategy_guard_metrics_snapshot') ? strategy_guard_metrics_snapshot() : [];

    $pct = [];
    foreach ($by_strategy as $strategy => $count) {
        $pct[$strategy] = $total_mitigations > 0 ? round(100.0 * $count / $total_mitigations, 2) : 0.0;
    }

    return [
        'risks_by_strategy' => $by_strategy,
        'risks_by_strategy_pct' => $pct,
        'total_mitigations' => $total_mitigations,
        'audit_events' => $audit_counts,
        'runtime_counters' => $runtime,
        'invalid_states_remaining' => function_exists('risk_treatment_count_invalid_states')
            ? risk_treatment_count_invalid_states()
            : 0,
    ];
}

/**
 * Count inconsistent treatment rows (for cleanup verification).
 */
function risk_treatment_count_invalid_states(): int
{
    if (!function_exists('table_exists') || !table_exists('mitigations') || !table_exists('risk_scoring')) {
        return 0;
    }

    $db = db_open();
    $invalid = 0;

    $stmt = $db->query("
        SELECT COUNT(*) FROM mitigations m
        INNER JOIN risk_scoring rs ON rs.id = m.risk_id
        WHERE m.treatment_strategy = 'avoid'
          AND (rs.target_likelihood <> 1 OR rs.target_impact <> 1)
    ");
    $invalid += (int) $stmt->fetchColumn();

    if (table_exists('risk_control_effectiveness')) {
        $stmt = $db->query("
            SELECT COUNT(DISTINCT m.risk_id) FROM mitigations m
            INNER JOIN risk_control_effectiveness rce ON rce.risk_id = m.risk_id AND rce.status = 'planned'
            WHERE m.treatment_strategy IN ('accept', 'transfer', 'avoid')
        ");
        $invalid += (int) $stmt->fetchColumn();
    }

    db_close($db);

    return $invalid;
}
