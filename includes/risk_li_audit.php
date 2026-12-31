<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

/**
 * Phase 1+ L/I change audit trail (ISO 27001 / governance).
 */

function risk_li_audit_schema_ready(): bool
{
    return function_exists('table_exists')
        && table_exists('risk_li_audit_log');
}

/**
 * @return array{
 *   classic_likelihood: int|null,
 *   classic_impact: int|null,
 *   current_likelihood: int|null,
 *   current_impact: int|null,
 *   target_likelihood: int|null,
 *   target_impact: int|null
 * }
 */
function risk_li_audit_fetch_legs(int $internal_risk_id): array
{
    $empty = [
        'classic_likelihood' => null,
        'classic_impact' => null,
        'current_likelihood' => null,
        'current_impact' => null,
        'target_likelihood' => null,
        'target_impact' => null,
    ];

    if ($internal_risk_id <= 0) {
        return $empty;
    }

    $db = db_open();
    $stmt = $db->prepare(
        'SELECT CLASSIC_likelihood, CLASSIC_impact, current_likelihood, current_impact, target_likelihood, target_impact
         FROM risk_scoring WHERE id = :id LIMIT 1'
    );
    $stmt->bindValue(':id', $internal_risk_id, PDO::PARAM_INT);
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    db_close($db);

    if (!$row) {
        return $empty;
    }

    $column_map = [
        'CLASSIC_likelihood' => 'classic_likelihood',
        'CLASSIC_impact' => 'classic_impact',
        'current_likelihood' => 'current_likelihood',
        'current_impact' => 'current_impact',
        'target_likelihood' => 'target_likelihood',
        'target_impact' => 'target_impact',
    ];

    foreach ($column_map as $db_col => $key) {
        if (isset($row[$db_col]) && $row[$db_col] !== '' && $row[$db_col] !== null) {
            $empty[$key] = (int) $row[$db_col];
        }
    }

    return $empty;
}

/**
 * @param int|float|null $old_l
 * @param int|float|null $old_i
 * @param int|float|null $new_l
 * @param int|float|null $new_i
 */
function risk_li_audit_log_write(
    int $internal_risk_id,
    $old_l,
    $old_i,
    $new_l,
    $new_i,
    ?int $changed_by = null
): bool {
    if ($internal_risk_id <= 0 || !risk_li_audit_schema_ready()) {
        return false;
    }

    if (($new_l === null || $new_l === '') && ($new_i === null || $new_i === '')) {
        return false;
    }

    if ($old_l !== null && $new_l !== null && (int) $old_l === (int) $new_l
        && $old_i !== null && $new_i !== null && (int) $old_i === (int) $new_i) {
        return false;
    }

    $db = db_open();
    $stmt = $db->prepare(
        'INSERT INTO risk_li_audit_log
            (risk_id, old_likelihood, new_likelihood, old_impact, new_impact, changed_by)
         VALUES
            (:risk_id, :old_likelihood, :new_likelihood, :old_impact, :new_impact, :changed_by)'
    );
    $stmt->bindValue(':risk_id', $internal_risk_id, PDO::PARAM_INT);
    $stmt->bindValue(':old_likelihood', $old_l === null ? null : (float) $old_l, $old_l === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
    $stmt->bindValue(':new_likelihood', $new_l === null ? null : (float) $new_l, $new_l === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
    $stmt->bindValue(':old_impact', $old_i === null ? null : (float) $old_i, $old_i === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
    $stmt->bindValue(':new_impact', $new_i === null ? null : (float) $new_i, $new_i === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
    $stmt->bindValue(':changed_by', $changed_by, $changed_by === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
    $ok = $stmt->execute();
    db_close($db);

    return (bool) $ok;
}

/**
 * Log inherent (CLASSIC) and optional current/target leg changes after an update.
 *
 * @param array<string, int|null> $before from risk_li_audit_fetch_legs()
 * @param array<string, int|null> $after
 */
function risk_li_audit_log_legs_delta(
    int $internal_risk_id,
    array $before,
    array $after,
    ?int $changed_by = null
): void {
    $pairs = [
        ['classic_likelihood', 'classic_impact'],
        ['current_likelihood', 'current_impact'],
        ['target_likelihood', 'target_impact'],
    ];

    foreach ($pairs as [$l_key, $i_key]) {
        $old_l = $before[$l_key] ?? null;
        $old_i = $before[$i_key] ?? null;
        $new_l = $after[$l_key] ?? null;
        $new_i = $after[$i_key] ?? null;

        if ($new_l === null && $new_i === null) {
            continue;
        }

        risk_li_audit_log_write($internal_risk_id, $old_l, $old_i, $new_l, $new_i, $changed_by);
    }
}
