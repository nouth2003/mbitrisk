<?php

declare(strict_types=1);

/**
 * Phase 5 — Target CE baseline (replaces synthetic migration controls).
 *
 * Formula (per axis, multiplicative survival):
 *   CE_total = 1 − (1 − CE_baseline) × Π(1 − CE_planned_real)
 */

require_once __DIR__ . '/ce_manual_target_to_ce.php';
require_once __DIR__ . '/ce_target_li_migration.php';

const CE_TARGET_BASELINE_SOURCE = 'target_baseline';
const CE_TARGET_PHASE5_SETTING_COMPLETE = 'target_ce_phase5_complete';
const CE_TARGET_BASELINE_COL_L = 'target_ce_baseline_l';
const CE_TARGET_BASELINE_COL_I = 'target_ce_baseline_i';

/**
 * Phase 5 complete flag — baseline model active, synthetic controls removed.
 */
function ce_target_phase5_guard_enabled(): bool
{
    if (!function_exists('get_setting')) {
        return false;
    }

    return get_setting(CE_TARGET_PHASE5_SETTING_COMPLETE, '0') === '1';
}

function ce_target_li_assert_read_target_li_deprecated(string $context = ''): void
{
    if (!ce_target_phase5_guard_enabled()) {
        return;
    }

    throw new LogicException(
        'Target L/I is deprecated after Phase 5 CE baseline migration'
        . ($context !== '' ? " ({$context})" : '')
    );
}

/**
 * @return array<int, int>
 */
function ce_target_baseline_get_synthetic_control_ids(): array
{
    $ids = [];
    if (function_exists('get_setting')) {
        $stored = (int) get_setting(CE_TARGET_LI_MIGRATION_SETTING_CONTROL_ID, '0');
        if ($stored > 0) {
            $ids[$stored] = $stored;
        }
    }
    if (function_exists('table_exists') && table_exists('framework_controls')) {
        $db = db_open();
        $stmt = $db->query(
            "SELECT id FROM framework_controls
             WHERE deleted = 0
               AND (control_number = 'TGT-MIGRATED-001'
                    OR short_name LIKE '[TGT] Migrated%'
                    OR short_name LIKE '%Migrated Target Control%')"
        );
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) ?: [] as $id) {
            $ids[(int) $id] = (int) $id;
        }
        db_close($db);
    }

    return array_values($ids);
}

function ce_target_baseline_is_synthetic_control(int $control_id): bool
{
    if ($control_id <= 0) {
        return false;
    }

    return in_array($control_id, ce_target_baseline_get_synthetic_control_ids(), true);
}

function ce_target_baseline_is_synthetic_row(array $row): bool
{
    $cid = (int) ($row['control_id'] ?? 0);
    if (ce_target_baseline_is_synthetic_control($cid)) {
        return true;
    }
    $name = (string) ($row['short_name'] ?? $row['control_name'] ?? '');

    return str_contains($name, 'Migrated Target Control')
        || str_starts_with($name, '[TGT] Migrated');
}

/**
 * @param array<int, array<string, mixed>> $controls
 * @return array<int, array<string, mixed>>
 */
function ce_target_baseline_filter_controls(array $controls): array
{
    $out = [];
    foreach ($controls as $row) {
        if (!is_array($row) || ce_target_baseline_is_synthetic_row($row)) {
            continue;
        }
        $out[] = $row;
    }

    return $out;
}

/**
 * @param resource|PDO|null $db
 */
function ce_target_baseline_ensure_schema($db = null): bool
{
    $owned = false;
    if ($db === null) {
        $db = db_open();
        $owned = true;
    }
    try {
        if (!function_exists('table_exists') || !table_exists('risk_scoring')) {
            return false;
        }
        if (!field_exists_in_table(CE_TARGET_BASELINE_COL_L, 'risk_scoring')) {
            try {
                $db->exec(
                    'ALTER TABLE `risk_scoring` ADD COLUMN `target_ce_baseline_l` DECIMAL(8,6) NULL DEFAULT NULL'
                );
            } catch (Throwable $e) {
                if (!str_contains($e->getMessage(), 'Duplicate column')) {
                    throw $e;
                }
            }
        }
        if (!field_exists_in_table(CE_TARGET_BASELINE_COL_I, 'risk_scoring')) {
            try {
                $db->exec(
                    'ALTER TABLE `risk_scoring` ADD COLUMN `target_ce_baseline_i` DECIMAL(8,6) NULL DEFAULT NULL'
                );
            } catch (Throwable $e) {
                if (!str_contains($e->getMessage(), 'Duplicate column')) {
                    throw $e;
                }
            }
        }
        if (table_exists('risks') && !field_exists_in_table('target_li_deprecated', 'risks')) {
            try {
                $db->exec(
                    'ALTER TABLE `risks` ADD COLUMN `target_li_deprecated` TINYINT(1) NOT NULL DEFAULT 1'
                );
            } catch (Throwable $e) {
                if (!str_contains($e->getMessage(), 'Duplicate column')) {
                    throw $e;
                }
            }
        }

        return true;
    } finally {
        if ($owned) {
            db_close($db);
        }
    }
}

/**
 * @param array<string, mixed> $row
 * @return array{CE_L: float, CE_I: float}|null
 */
function ce_target_baseline_from_row(array $row): ?array
{
    if (!array_key_exists(CE_TARGET_BASELINE_COL_L, $row) && !array_key_exists(CE_TARGET_BASELINE_COL_I, $row)) {
        return null;
    }
    $l = $row[CE_TARGET_BASELINE_COL_L] ?? null;
    $i = $row[CE_TARGET_BASELINE_COL_I] ?? null;
    if ($l === null && $i === null) {
        return null;
    }

    return [
        'CE_L' => max(0.0, min(1.0, (float) ($l ?? 0))),
        'CE_I' => max(0.0, min(1.0, (float) ($i ?? 0))),
    ];
}

/**
 * Survival product Π(1 − eff) for one axis.
 *
 * @param array<int, array<string, mixed>> $controls
 */
function ce_target_baseline_axis_survival_product(array $controls, string $axis): float
{
    $product = 1.0;
    foreach ($controls as $row) {
        if (!is_array($row)) {
            continue;
        }
        $eff = $axis === 'impact'
            ? (float) ($row['effectiveness_impact'] ?? $row['ce_impact'] ?? 0)
            : (float) ($row['effectiveness_likelihood'] ?? $row['ce_likelihood'] ?? 0);
        $eff = max(0.0, min(1.0, $eff));
        $product *= (1.0 - $eff);
    }

    return max(0.0, min(1.0, $product));
}

/**
 * CE_total = 1 − (1 − CE_baseline) × Π(1 − CE_planned_real)
 *
 * @param array<int, array<string, mixed>> $real_planned
 */
function ce_target_baseline_axis_total(float $baseline_ce, array $real_planned, string $axis): float
{
    $baseline_ce = max(0.0, min(1.0, $baseline_ce));
    $surv_baseline = 1.0 - $baseline_ce;
    $surv_planned = ce_target_baseline_axis_survival_product($real_planned, $axis);
    $surv_total = $surv_baseline * $surv_planned;

    return max(0.0, min(1.0, round(1.0 - $surv_total, 6)));
}

/**
 * @param array<int, array<string, mixed>> $real_planned
 * @return array{CE_L: float, CE_I: float, CE_planned_real_L: float, CE_planned_real_I: float, source: string}
 */
function ce_get_target_total_ce(int $internal_id, array $row, array $real_planned): array
{
    $baseline = ce_target_baseline_from_row($row);
    if ($baseline === null) {
        if (!function_exists('compute_ce_pipeline_stages')) {
            require_once __DIR__ . '/ce_pipeline.php';
        }
        $controls = ce_load_control_effectiveness($internal_id);
        $current = $controls['current'] ?? [];
        $planned = ce_target_baseline_filter_controls($controls['planned'] ?? []);
        $stages = compute_ce_pipeline_stages($current, $planned);

        return [
            'CE_L' => (float) ($stages['CE_L_target'] ?? 0),
            'CE_I' => (float) ($stages['CE_I_target'] ?? 0),
            'CE_planned_real_L' => ce_target_baseline_axis_total(0.0, $planned, 'likelihood'),
            'CE_planned_real_I' => ce_target_baseline_axis_total(0.0, $planned, 'impact'),
            'CE_baseline_L' => 0.0,
            'CE_baseline_I' => 0.0,
            'source' => CE_MANUAL_TARGET_SOURCE_PLANNED,
        ];
    }

    $planned_l_ce = ce_target_baseline_axis_total(0.0, $real_planned, 'likelihood');
    $planned_i_ce = ce_target_baseline_axis_total(0.0, $real_planned, 'impact');

    return [
        'CE_L' => ce_target_baseline_axis_total((float) $baseline['CE_L'], $real_planned, 'likelihood'),
        'CE_I' => ce_target_baseline_axis_total((float) $baseline['CE_I'], $real_planned, 'impact'),
        'CE_planned_real_L' => $planned_l_ce,
        'CE_planned_real_I' => $planned_i_ce,
        'CE_baseline_L' => (float) $baseline['CE_L'],
        'CE_baseline_I' => (float) $baseline['CE_I'],
        'source' => CE_TARGET_BASELINE_SOURCE,
    ];
}

/**
 * Apply baseline model to pipeline stages (target leg only).
 *
 * @param array<string, mixed> $ce_stages
 * @param array<string, mixed> $row
 * @param array<int, array<string, mixed>> $current_controls
 * @param array<int, array<string, mixed>> $real_planned
 * @return array<string, mixed>
 */
function ce_target_baseline_apply_to_stages(
    array $ce_stages,
    array $row,
    array $current_controls,
    array $real_planned
): array {
    $baseline = ce_target_baseline_from_row($row);
    if ($baseline === null) {
        return $ce_stages;
    }

    $totals = ce_get_target_total_ce((int) ($row['id'] ?? 0), $row, $real_planned);
    $ce_stages['CE_L_target'] = (float) $totals['CE_L'];
    $ce_stages['CE_I_target'] = (float) $totals['CE_I'];
    $ce_stages['target'] = array_merge((array) ($ce_stages['target'] ?? []), [
        'CE_L' => (float) $totals['CE_L'],
        'CE_I' => (float) $totals['CE_I'],
    ]);
    $ce_stages['meta'] = array_merge((array) ($ce_stages['meta'] ?? []), [
        'target_ce_baseline_L' => (float) $totals['CE_baseline_L'],
        'target_ce_baseline_I' => (float) $totals['CE_baseline_I'],
        'target_ce_planned_real_L' => (float) $totals['CE_planned_real_L'],
        'target_ce_planned_real_I' => (float) $totals['CE_planned_real_I'],
        'target_ce_model' => 'phase5_baseline_multiplicative',
        'planned_real_count' => count($real_planned),
    ]);

    return $ce_stages;
}

/**
 * @param array<int, array<string, mixed>> $controls
 * @return array{current: array<int, array<string, mixed>>, planned: array<int, array<string, mixed>>}
 */
function ce_target_baseline_filter_control_sets(array $controls): array
{
    return [
        'current' => $controls['current'] ?? [],
        'planned' => ce_target_baseline_filter_controls($controls['planned'] ?? []),
    ];
}
