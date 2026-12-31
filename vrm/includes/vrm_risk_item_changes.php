<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

/**
 * Field-level change history for vendor_risk_items.
 *
 * Tracked logical fields (spec):
 *   title | description | likelihood | impact | risk_score | mitigation
 */

require_once(realpath(__DIR__ . '/vrm_audit.php'));
require_once(realpath(__DIR__ . '/vrm_risk_score.php'));

if (!defined('VRM_AUDIT_ACTION_RISK_ITEM_CHANGED')) {
    // Prefer constant from vrm_audit.php when loaded.
    define('VRM_AUDIT_ACTION_RISK_ITEM_CHANGED', 'VRM_RISK_ITEM_CHANGED');
}

/**
 * @return list<string>
 */
function vrm_risk_item_tracked_fields(): array
{
    return ['title', 'description', 'likelihood', 'impact', 'risk_score', 'mitigation'];
}

function vrm_risk_item_changes_table_ready(mysqli $db): bool
{
    if (function_exists('vrm_table_exists') && vrm_table_exists($db, 'vrm_risk_item_changes')) {
        return true;
    }

    $check = mysqli_query(
        $db,
        "SELECT 1 FROM information_schema.tables
         WHERE table_schema = DATABASE() AND table_name = 'vrm_risk_item_changes' LIMIT 1"
    );
    if ($check && mysqli_fetch_row($check)) {
        return true;
    }

    $sql_file = realpath(__DIR__ . '/../../database/migrations/045_vrm_risk_item_changes.sql');
    if ($sql_file && is_readable($sql_file)) {
        $sql = file_get_contents($sql_file);
        if ($sql !== false && trim($sql) !== '') {
            mysqli_query($db, $sql);
        }
    }

    if (!mysqli_query(
        $db,
        "CREATE TABLE IF NOT EXISTS vrm_risk_item_changes (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            assessment_id INT NOT NULL,
            risk_item_id INT NOT NULL,
            field_name VARCHAR(64) NOT NULL,
            old_value LONGTEXT NULL,
            new_value LONGTEXT NULL,
            changed_by INT NOT NULL,
            change_reason TEXT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_vrm_ric_assessment_id (assessment_id),
            KEY idx_vrm_ric_risk_item_id (risk_item_id),
            KEY idx_vrm_ric_field_name (field_name),
            KEY idx_vrm_ric_created_at (created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
    )) {
        error_log('[VRM] vrm_risk_item_changes create failed: ' . mysqli_error($db));

        return false;
    }

    return true;
}

/**
 * Normalize a value for comparison / storage.
 */
function vrm_risk_item_change_normalize_value(mixed $value): string
{
    if ($value === null) {
        return '';
    }
    if (is_bool($value)) {
        return $value ? '1' : '0';
    }
    if (is_float($value) || is_int($value)) {
        // Avoid float noise (e.g. 12.0 vs 12)
        if (is_float($value) && floor($value) == $value) {
            return (string) (int) $value;
        }

        return (string) $value;
    }

    return trim((string) $value);
}

/**
 * Extract tracked logical field values from a risk-item row / payload.
 *
 * @param array<string, mixed> $row
 * @return array<string, string>
 */
function vrm_risk_item_tracked_values(array $row): array
{
    $impact = $row['inherent_impact'] ?? $row['impact'] ?? '';
    $likelihood = $row['inherent_likelihood'] ?? $row['likelihood'] ?? '';
    // Prefer residual score when residual enums present; else inherent.
    $scoreImpact = $row['residual_impact'] ?? $impact;
    $scoreLikelihood = $row['residual_likelihood'] ?? $likelihood;
    if (array_key_exists('residual_risk_score', $row) && $row['residual_risk_score'] !== null && $row['residual_risk_score'] !== '') {
        $score = vrm_risk_item_change_normalize_value($row['residual_risk_score']);
    } elseif (array_key_exists('risk_score', $row) && $row['risk_score'] !== null && $row['risk_score'] !== '') {
        $score = vrm_risk_item_change_normalize_value($row['risk_score']);
    } else {
        $score = vrm_risk_item_change_normalize_value(
            vrm_normalized_risk_from_vendor_enums($scoreImpact, $scoreLikelihood)
        );
    }

    return [
        'title' => vrm_risk_item_change_normalize_value($row['title'] ?? ''),
        'description' => vrm_risk_item_change_normalize_value($row['description'] ?? ''),
        'likelihood' => vrm_risk_item_change_normalize_value($likelihood),
        'impact' => vrm_risk_item_change_normalize_value($impact),
        'risk_score' => $score,
        'mitigation' => vrm_risk_item_change_normalize_value($row['mitigation'] ?? ''),
    ];
}

/**
 * Record per-field changes + one audit event when anything changed.
 *
 * @param array<string, mixed> $old_row
 * @param array<string, mixed> $new_row
 * @return int Number of field change rows inserted
 */
function vrm_record_risk_item_changes(
    mysqli $db,
    int $assessment_id,
    int $risk_item_id,
    int $changed_by,
    array $old_row,
    array $new_row,
    ?string $change_reason = null
): int {
    if ($assessment_id <= 0 || $risk_item_id <= 0 || $changed_by <= 0) {
        return 0;
    }
    if (!vrm_risk_item_changes_table_ready($db)) {
        return 0;
    }

    $old_vals = vrm_risk_item_tracked_values($old_row);
    $new_vals = vrm_risk_item_tracked_values($new_row);
    $reason = $change_reason !== null ? trim($change_reason) : '';
    if ($reason === '') {
        $reason = null;
    }

    $inserted = 0;
    $changed_fields = [];

    $stmt = mysqli_prepare(
        $db,
        'INSERT INTO vrm_risk_item_changes
            (assessment_id, risk_item_id, field_name, old_value, new_value, changed_by, change_reason)
         VALUES (?, ?, ?, ?, ?, ?, ?)'
    );
    if ($stmt === false) {
        error_log('[VRM] insert risk item change failed prepare: ' . mysqli_error($db));

        return 0;
    }

    foreach (vrm_risk_item_tracked_fields() as $field) {
        $old = $old_vals[$field] ?? '';
        $new = $new_vals[$field] ?? '';
        if ($old === $new) {
            continue;
        }
        $reason_bind = $reason ?? '';
        mysqli_stmt_bind_param(
            $stmt,
            'iisssis',
            $assessment_id,
            $risk_item_id,
            $field,
            $old,
            $new,
            $changed_by,
            $reason_bind
        );
        if (mysqli_stmt_execute($stmt)) {
            $inserted++;
            $changed_fields[] = $field;
        }
    }
    mysqli_stmt_close($stmt);

    if ($inserted > 0 && function_exists('log_audit_event')) {
        log_audit_event(
            $changed_by,
            VRM_AUDIT_ACTION_RISK_ITEM_CHANGED,
            'vendor_risk_item',
            $risk_item_id,
            $old_vals,
            [
                'assessment_id' => $assessment_id,
                'risk_item_id' => $risk_item_id,
                'fields' => $changed_fields,
                'new' => $new_vals,
                'change_reason' => $reason,
            ]
        );
    }

    return $inserted;
}

/**
 * @return list<array<string, mixed>>
 */
function vrm_list_risk_item_changes(mysqli $db, int $assessment_id, int $limit = 100): array
{
    if ($assessment_id <= 0 || !vrm_risk_item_changes_table_ready($db)) {
        return [];
    }
    $limit = max(1, min(500, $limit));
    $sql = "SELECT c.*, ri.risk_code, u.name AS changed_by_name
            FROM vrm_risk_item_changes c
            LEFT JOIN vendor_risk_items ri
                   ON ri.id = c.risk_item_id
                  AND ri.assessment_id = c.assessment_id
            LEFT JOIN `user` u ON u.value = c.changed_by
            WHERE c.assessment_id = ?
            ORDER BY c.created_at DESC, c.id DESC
            LIMIT {$limit}";
    $stmt = mysqli_prepare($db, $sql);
    if ($stmt === false) {
        return [];
    }
    mysqli_stmt_bind_param($stmt, 'i', $assessment_id);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    $rows = [];
    if ($res) {
        while ($row = mysqli_fetch_assoc($res)) {
            $rows[] = $row;
        }
    }
    mysqli_stmt_close($stmt);

    return $rows;
}
