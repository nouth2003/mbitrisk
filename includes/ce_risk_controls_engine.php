<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

require_once __DIR__ . '/ce_control_library_db.php';

/**
 * Risk controls for scoring: DB mapping with hybrid fallback.
 *
 * @return array<int, array<string, mixed>>
 */
function get_risk_controls(int $risk_id, string $phase = 'current', bool $internal_id = true): array
{
    $phase = in_array($phase, ['current', 'target'], true) ? $phase : 'current';

    if (!ce_p5_risk_intelligence_enabled() || !table_exists('ce_risk_controls')) {
        return ce_p5_hybrid_fallback_controls($risk_id, $phase, $internal_id);
    }

    $db = db_open();
    $stmt = $db->prepare('
        SELECT rc.*, cl.title AS control_name, cl.domain, cl.category AS control_type
        FROM ce_risk_controls rc
        LEFT JOIN ce_control_library cl ON cl.control_id = rc.control_id
        WHERE rc.risk_id = :rid AND rc.is_active = 1 AND rc.phase = :phase
        ORDER BY rc.control_id
    ');
    $stmt->execute([':rid' => $risk_id, ':phase' => $phase]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    db_close($db);

    if ($rows === []) {
        return ce_p5_hybrid_fallback_controls($risk_id, $phase, $internal_id);
    }

    return array_map('ce_p5_normalize_risk_control_row', $rows);
}

/**
 * @return array<int, array<string, mixed>>
 */
function ce_p5_hybrid_fallback_controls(int $risk_id, string $phase, bool $internal_id): array
{
    if (!function_exists('ce_hybrid_resolve_controls_for_scoring')) {
        require_once __DIR__ . '/ce_hybrid_scoring.php';
    }
    $resolved = ce_hybrid_resolve_controls_for_scoring($risk_id, $internal_id);
    $key = $phase === 'target' ? 'planned' : 'current';

    return (array) ($resolved[$key] ?? []);
}

/**
 * @param array<string, mixed> $row
 * @return array<string, mixed>
 */
function ce_p5_normalize_risk_control_row(array $row): array
{
    $el = (float) ($row['effectiveness_L'] ?? 0);
    $ei = (float) ($row['effectiveness_I'] ?? 0);

    return [
        'id' => (int) ($row['id'] ?? 0),
        'risk_id' => (int) ($row['risk_id'] ?? 0),
        'control_id' => (string) ($row['control_id'] ?? ''),
        'control_ref' => (string) ($row['control_id'] ?? ''),
        'control_name' => (string) ($row['control_name'] ?? $row['control_id'] ?? ''),
        'phase' => (string) ($row['phase'] ?? 'current'),
        'effectiveness_likelihood' => $el,
        'effectiveness_impact' => $ei,
        'ce_likelihood' => $el,
        'ce_impact' => $ei,
        'is_active' => !empty($row['is_active']),
    ];
}

/**
 * Target set = ALL current controls + target-phase rows (never drop current).
 *
 * @param array<int, array<string, mixed>> $current
 * @param array<int, array<string, mixed>> $target_only
 * @return array<int, array<string, mixed>>
 */
/**
 * P6.2b — strip target rows whose control_id is already in the current baseline.
 *
 * @param array<int, array<string, mixed>> $current
 * @param array<int, array<string, mixed>> $target_only
 * @return array<int, array<string, mixed>>
 */
function ce_p5_filter_target_only_rows(array $current, array $target_only): array
{
    $current_keys = [];
    foreach ($current as $row) {
        if (!is_array($row)) {
            continue;
        }
        $current_keys[ce_p5_control_row_key($row)] = true;
    }

    return array_values(array_filter(
        $target_only,
        static function (array $row) use ($current_keys): bool {
            return !isset($current_keys[ce_p5_control_row_key($row)]);
        }
    ));
}

/**
 * @param int[] $target_ids
 * @param int[] $current_ids
 * @return int[]
 */
function ce_p5_filter_target_only_ids(array $target_ids, array $current_ids): array
{
    if (!function_exists('ce_control_lifecycle_filter_target_only_control_ids')) {
        require_once __DIR__ . '/ce_control_lifecycle.php';
    }

    return ce_control_lifecycle_filter_target_only_control_ids($target_ids, $current_ids);
}

function ce_p5_merge_target_controls(
    array $current,
    array $target_only,
    bool $lock_current_ce = false,
    ?bool $allow_degradation = null
): array {
    $target_only = ce_p5_filter_target_only_rows($current, $target_only);

    if ($allow_degradation === null && function_exists('ce_target_degradation_allowed')) {
        $allow_degradation = ce_target_degradation_allowed();
    }
    $allow_degradation = (bool) ($allow_degradation ?? false);

    $current_by_cid = [];
    foreach ($current as $row) {
        $cid = (int) ($row['control_id'] ?? 0);
        if ($cid > 0) {
            $current_by_cid[$cid] = $row;
        }
    }

    $by_key = [];
    foreach ($current as $row) {
        $key = ce_p5_control_row_key($row);
        $by_key[$key] = $row;
        $by_key[$key]['phase'] = 'current';
    }
    foreach ($target_only as $row) {
        $key = ce_p5_control_row_key($row);
        if (isset($by_key[$key])) {
            $merged = $by_key[$key];
            $cid = (int) ($merged['control_id'] ?? 0);
            $cur_row = $cid > 0 ? ($current_by_cid[$cid] ?? $merged) : $merged;
            $axis_pairs = [
                'likelihood' => [
                    'primary' => 'effectiveness_likelihood',
                    'ce' => 'ce_likelihood',
                    'alt' => 'effectiveness_L',
                ],
                'impact' => [
                    'primary' => 'effectiveness_impact',
                    'ce' => 'ce_impact',
                    'alt' => 'effectiveness_I',
                ],
            ];
            foreach ($axis_pairs as $axis => $fields) {
                $plan_v = null;
                foreach ([$fields['primary'], $fields['ce'], $fields['alt']] as $fk) {
                    if (isset($row[$fk])) {
                        $plan_v = (float) $row[$fk];
                        break;
                    }
                }
                if ($plan_v === null) {
                    continue;
                }
                $cur_v = (float) ($cur_row[$fields['primary']] ?? $merged[$fields['primary']] ?? 0);
                $enforce_floor = $lock_current_ce || !$allow_degradation;
                if ($enforce_floor && $plan_v + 1e-9 < $cur_v) {
                    $merged[$fields['primary']] = $cur_v;
                    $merged[$fields['ce']] = $cur_v;
                    $merged['ce_non_degradation_ignored'] = true;
                    $merged['ce_ignored_weaker_' . $axis] = true;
                    if ($lock_current_ce) {
                        $merged['ce_locked_enforced'] = true;
                    }
                } else {
                    $merged[$fields['primary']] = $plan_v;
                    $merged[$fields['ce']] = $plan_v;
                }
            }
            $merged['phase'] = 'target';
            $by_key[$key] = $merged;
        } else {
            $row['phase'] = 'target';
            $by_key[$key] = $row;
        }
    }

    return array_values($by_key);
}

/**
 * @param array<string, mixed> $row
 */
function ce_p5_control_row_key(array $row): string
{
    if (!empty($row['control_ref'])) {
        return (string) $row['control_ref'];
    }
    if (!empty($row['control_id']) && !is_numeric($row['control_id'])) {
        return (string) $row['control_id'];
    }
    if (!empty($row['control_id']) && is_numeric($row['control_id']) && (int) $row['control_id'] > 0) {
        return 'cid_' . (int) $row['control_id'];
    }
    if (!empty($row['framework_control_id'])) {
        return 'fc_' . (int) $row['framework_control_id'];
    }

    return 'id_' . (int) ($row['id'] ?? 0);
}

/**
 * Per-row CE fraction (framework numeric id or ISO ref string).
 *
 * @param array<string, mixed> $row
 */
function ce_p5_row_axis_fraction(array $row, string $axis): float
{
    $cid = $row['control_id'] ?? null;
    if ($cid !== null && $cid !== '' && is_numeric($cid) && (int) $cid > 0) {
        if (function_exists('ce_row_axis_aggregate_fraction')) {
            return ce_row_axis_aggregate_fraction($row, $axis);
        }
    }

    $field = $axis === 'impact' ? 'effectiveness_impact' : 'effectiveness_likelihood';
    $alt = $axis === 'impact' ? 'effectiveness_I' : 'effectiveness_L';
    $v = (float) ($row[$field] ?? $row['ce_' . ($axis === 'impact' ? 'impact' : 'likelihood')] ?? $row[$alt] ?? 0);

    return max(0.0, min(1.0, $v));
}

/**
 * Multiplicative CE: 1 - Π(1 - CE_i). Supports ISO refs and framework control rows.
 *
 * @param array<int, array<string, mixed>> $controls
 * @deprecated Prefer ce_compute_ce($controls, $axis, ['mode' => 'union']) — used by P-Core router.
 */
function ce_p5_aggregate_ce(array $controls, string $axis): float
{
    $product = 1.0;
    $used = 0;
    foreach ($controls as $control) {
        if (!is_array($control)) {
            continue;
        }
        $v = ce_p5_row_axis_fraction($control, $axis);
        if ($v <= 0) {
            continue;
        }
        $product *= (1.0 - $v);
        $used++;
    }

    return $used === 0 ? 0.0 : 1.0 - $product;
}

/**
 * @deprecated Phase 3 — Target union mode removed. Use planned-only `ce_build_target_leg_independent()`.
 *
 * Build target leg from inherent base + merged control set (historical union path).
 *
 * @param array<int, array<string, mixed>> $current_controls
 * @param array<int, array<string, mixed>> $target_controls
 * @return array<string, mixed>
 */
function ce_p5_build_target_leg_union(
    int $classic_likelihood,
    int $classic_impact,
    array $current_controls,
    array $target_controls,
    bool $lock_current_ce = false,
    ?bool $allow_degradation = null
): array {
    unset($classic_likelihood, $classic_impact, $current_controls, $target_controls, $lock_current_ce, $allow_degradation);
    if (!function_exists('ce_pipeline_reject_legacy_path')) {
        require_once __DIR__ . '/ce_pipeline.php';
    }
    ce_pipeline_reject_legacy_path('ce_p5_build_target_leg_union');

    return [];
}

/**
 * Monotonicity: higher CE must not increase residual risk score.
 */
function ce_p5_validate_target_monotonicity(
    float $ce_current_l,
    float $ce_current_i,
    float $ce_target_l,
    float $ce_target_i,
    float $current_score,
    float $target_score
): array {
    $ce_delta_l = $ce_target_l - $ce_current_l;
    $ce_delta_i = $ce_target_i - $ce_current_i;
    $score_delta = $target_score - $current_score;
    $warnings = [];

    if ($ce_delta_l > 0.0001 || $ce_delta_i > 0.0001) {
        if ($score_delta > 0.0001) {
            $warnings[] = 'Target CE increased but residual score increased (expected decrease).';
        }
    } elseif ($ce_delta_l < -0.0001 || $ce_delta_i < -0.0001) {
        if ($score_delta < -0.0001) {
            $warnings[] = 'Target CE decreased but residual score decreased (expected increase).';
        }
    }

    return [
        'valid' => $warnings === [],
        'warnings' => $warnings,
        'ce_delta_likelihood' => $ce_delta_l,
        'ce_delta_impact' => $ce_delta_i,
        'score_delta' => $score_delta,
    ];
}

/**
 * @param array<string, mixed> $data
 */
function ce_p5_upsert_risk_control(int $risk_id, array $data): int
{
    if (!table_exists('ce_risk_controls')) {
        return 0;
    }

    $db = db_open();
    $stmt = $db->prepare('
        INSERT INTO ce_risk_controls
        (risk_id, control_id, phase, effectiveness_L, effectiveness_I, is_active)
        VALUES (:rid, :cid, :phase, :el, :ei, :active)
        ON DUPLICATE KEY UPDATE
            effectiveness_L = VALUES(effectiveness_L),
            effectiveness_I = VALUES(effectiveness_I),
            is_active = VALUES(is_active)
    ');
    $stmt->execute([
        ':rid' => $risk_id,
        ':cid' => (string) ($data['control_id'] ?? ''),
        ':phase' => (string) ($data['phase'] ?? 'current'),
        ':el' => (float) ($data['effectiveness_L'] ?? $data['effectiveness_likelihood'] ?? 0),
        ':ei' => (float) ($data['effectiveness_I'] ?? $data['effectiveness_impact'] ?? 0),
        ':active' => !isset($data['is_active']) || !empty($data['is_active']) ? 1 : 0,
    ]);
    $id = (int) $db->lastInsertId();
    if ($id === 0) {
        $q = $db->prepare('SELECT id FROM ce_risk_controls WHERE risk_id = :rid AND control_id = :cid AND phase = :phase');
        $q->execute([
            ':rid' => $risk_id,
            ':cid' => (string) ($data['control_id'] ?? ''),
            ':phase' => (string) ($data['phase'] ?? 'current'),
        ]);
        $id = (int) ($q->fetchColumn() ?: 0);
    }
    db_close($db);

    return $id;
}

function ce_p5_delete_risk_control(int $risk_id, string $control_ref, string $phase): bool
{
    if (!table_exists('ce_risk_controls')) {
        return false;
    }

    $db = db_open();
    $stmt = $db->prepare('DELETE FROM ce_risk_controls WHERE risk_id = :rid AND control_id = :cid AND phase = :phase');
    $ok = $stmt->execute([':rid' => $risk_id, ':cid' => $control_ref, ':phase' => $phase]);
    db_close($db);

    return (bool) $ok;
}

/**
 * What-if: simulate adding/removing a control on the planned/target set (Phase 4 pipeline).
 *
 * @param array<int, array<string, mixed>> $current
 * @param array<int, array<string, mixed>> $target
 * @param array<string, mixed> $mutation {action: add|remove, control: row}
 */
function ce_p5_what_if_simulate(
    int $classic_l,
    int $classic_i,
    array $current,
    array $target,
    array $mutation
): array {
    unset($current);
    if (!function_exists('compute_ce_pipeline')) {
        require_once __DIR__ . '/ce_pipeline.php';
    }
    if (!function_exists('ce_build_leg')) {
        require_once __DIR__ . '/ce_risk_scoring.php';
    }

    $planned = array_values($target);
    $action = (string) ($mutation['action'] ?? 'add');
    $ctrl = (array) ($mutation['control'] ?? []);

    if ($action === 'remove') {
        $key = ce_p5_control_row_key($ctrl);
        $planned = array_values(array_filter($planned, static function ($r) use ($key) {
            return ce_p5_control_row_key($r) !== $key;
        }));
    } else {
        $planned[] = $ctrl;
    }

    $before_pipe = compute_ce_pipeline(['controls' => $target, 'stage' => 'target']);
    $after_pipe = compute_ce_pipeline(['controls' => $planned, 'stage' => 'simulation', 'allow_zero_control_id' => true]);
    $before = ce_build_leg($classic_l, $classic_i, (float) $before_pipe['CE_L'], (float) $before_pipe['CE_I'], true);
    $after = ce_build_leg($classic_l, $classic_i, (float) $after_pipe['CE_L'], (float) $after_pipe['CE_I'], true);
    $before['ce_likelihood'] = (float) $before_pipe['CE_L'];
    $before['ce_impact'] = (float) $before_pipe['CE_I'];
    $after['ce_likelihood'] = (float) $after_pipe['CE_L'];
    $after['ce_impact'] = (float) $after_pipe['CE_I'];

    return [
        'before' => $before,
        'after' => $after,
        'ce_likelihood_before' => (float) $before_pipe['CE_L'],
        'ce_likelihood_after' => (float) $after_pipe['CE_L'],
        'ce_impact_before' => (float) $before_pipe['CE_I'],
        'ce_impact_after' => (float) $after_pipe['CE_I'],
        'score_before' => (float) ($before['score'] ?? 0),
        'score_after' => (float) ($after['score'] ?? 0),
        'score_delta' => (float) ($after['score'] ?? 0) - (float) ($before['score'] ?? 0),
        'ce_pipeline_version' => CE_PIPELINE_VERSION,
    ];
}

/**
 * ISO 27001 audit log entry for P5 decisions.
 */
function ce_p5_audit_log(string $action, array $context = []): void
{
    if (!function_exists('write_log')) {
        return;
    }
    $payload = json_encode($context, JSON_UNESCAPED_UNICODE);
    write_log((int) ($_SESSION['uid'] ?? 0), 0, $action, $payload, 'ce_p5_intelligence');
}
