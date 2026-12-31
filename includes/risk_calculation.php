<?php


/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

require_once(realpath(__DIR__ . '/risk_id_helper.php'));

/** Maximum classic risk score (5×5 likelihood × impact grid). */
const RISK_SCORE_MAX = 25;

if (!defined('RISK_CALCULATION_VERSION')) {
    define('RISK_CALCULATION_VERSION', 'v1');
}

/** Legacy normalized scale maximum (pre-migration). */
const RISK_SCORE_LEGACY_MAX = 10;

/**
 * Risk level label from matrix score (1–25, Vietnamese bands).
 */
function riskLevel(float $score): string
{
    $score = (float) max(0, (int) round($score));
    if ($score >= 20) {
        return 'Rất cao';
    }
    if ($score >= 12) {
        return 'Cao';
    }
    if ($score >= 5) {
        return 'Trung bình';
    }

    return 'Thấp';
}

/**
 * Temporary debug trace for risk scoring (mitigation tab, CE pipeline).
 *
 * @param array<string, mixed> $payload
 */
function log_debug(array $payload): void
{
    $line = '[RISK_DEBUG] ' . json_encode($payload, JSON_UNESCAPED_UNICODE);
    error_log($line);
}

/**
 * Canonical risk formula: Likelihood × Impact (1–25 scale on a 5×5 grid).
 *
 * @param int|float|string|null $likelihood
 * @param int|float|string|null $impact
 */
function calculateRisk($likelihood, $impact): float
{
    $l = (int) $likelihood;
    $i = (int) $impact;

    if ($l < 1 || $i < 1) {
        return 0.0;
    }

    return (float) ($l * $i);
}

/**
 * Snake_case alias for SimpleRisk / CE modules.
 */
function calculate_risk_raw(int $likelihood, int $impact): float
{
    return calculateRisk($likelihood, $impact);
}

/**
 * Display scale is now identical to raw (1–25). Kept for backward-compatible call sites.
 */
function ce_score_to_display_scale(float $raw_score): float
{
    $display = round(max(0.0, min((float) RISK_SCORE_MAX, $raw_score)), 2);

    return $display;
}

/**
 * Heuristic: scores in (0, 10] may be legacy 1–10 normalized values.
 */
function risk_score_may_be_legacy_normalized(float $score): bool
{
    return $score > 0.0 && $score <= (float) RISK_SCORE_LEGACY_MAX;
}

/**
 * Flag risks that still store pre-migration normalized scores (do not auto-convert).
 *
 * @return array{legacy: bool, score: float, message: string}
 */
function risk_score_legacy_check(float $score): array
{
    $legacy = risk_score_may_be_legacy_normalized($score);

    return [
        'legacy' => $legacy,
        'score' => $score,
        'message' => $legacy
            ? 'Score appears to use legacy 1–10 normalization; run migration 009_risk_scale_1_25.sql'
            : '',
    ];
}

/**
 * Fill custom_risk_model_values with L × I (1–25) for the classic formula grid.
 */
function risk_model_sync_custom_grid_to_lxi(): void
{
    if (!function_exists('set_stored_risk_score')) {
        return;
    }

    for ($impact = 1; $impact <= 5; $impact++) {
        for ($likelihood = 1; $likelihood <= 5; $likelihood++) {
            set_stored_risk_score(
                $impact,
                $likelihood,
                calculateRisk($likelihood, $impact),
                false
            );
        }
    }
}

/**
 * True when custom grid still looks like legacy 0–10 normalization (max ≤ 10, not L×I).
 */
function risk_model_custom_grid_looks_legacy(): bool
{
    if (!function_exists('db_open')) {
        return false;
    }

    $db = db_open();
    $max = $db->query('SELECT MAX(CAST(`value` AS DECIMAL(10,2))) FROM `custom_risk_model_values`')->fetchColumn();
    db_close($db);

    if ($max === false || $max === null) {
        return false;
    }

    return (float) $max <= (float) RISK_SCORE_LEGACY_MAX + 0.001;
}

/**
 * Canonical target score column (Phase 1).
 * TODO Phase 2: remove residual_risk_new completely
 */
function risk_ssot_target_column(): string
{
    if (function_exists('field_exists_in_table') && field_exists_in_table('target_risk', 'risk_scoring')) {
        return 'target_risk';
    }

    return 'residual_risk_new';
}

/**
 * SQL expression for stored target score with legacy fallback.
 */
function risk_ssot_target_score_sql(string $alias = 'a'): string
{
    $target = risk_ssot_target_column();

    if ($target === 'target_risk' && function_exists('field_exists_in_table') && field_exists_in_table('residual_risk_new', 'risk_scoring')) {
        return "COALESCE(NULLIF({$alias}.target_risk, 0), NULLIF({$alias}.residual_risk_new, 0))";
    }

    return "NULLIF({$alias}.{$target}, 0)";
}

/**
 * Stored residual/current for list queries — no mitigation_percent math.
 * FIX C-02: removed legacy mitigation_percent residual calculation (pre-CE model)
 */
function risk_ssot_residual_risk_sql_expr(string $scoring_alias = 'a'): string
{
    $target_expr = risk_ssot_target_score_sql($scoring_alias);
    $current = "{$scoring_alias}.current_risk";
    $calc = "{$scoring_alias}.calculated_risk";

    return "(CASE
        WHEN {$current} IS NOT NULL AND {$current} > 0 THEN {$current}
        WHEN {$target_expr} IS NOT NULL AND {$target_expr} > 0 THEN {$target_expr}
        ELSE {$calc}
    END)";
}

/**
 * @param array<int, int|string> $display_risk_ids
 * @return array<int, array<string, mixed>>
 */
function risk_calculation_get_scores_bulk(array $display_risk_ids): array
{
    if (!function_exists('get_risk_scores')) {
        require_once realpath(__DIR__ . '/ce_risk_scoring.php');
    }

    $out = [];
    foreach ($display_risk_ids as $rid) {
        $rid = (int) $rid;
        if ($rid <= 0) {
            continue;
        }
        $scores = get_risk_scores($rid);
        if (is_array($scores)) {
            $out[$rid] = $scores;
        }
    }

    return $out;
}

/**
 * @return array{inherent: ?float, current: ?float, target: ?float, scores: array<string, mixed>|false}
 */
function risk_calculation_ssot_leg_scores(int $display_risk_id, ?array $bulk_cache = null): array
{
    $display_risk_id = risk_normalize_to_display_id($display_risk_id);

    if ($bulk_cache !== null && isset($bulk_cache[$display_risk_id])) {
        $scores = $bulk_cache[$display_risk_id];
    } else {
        if (!function_exists('ce_get_risk_scores_lazy')) {
            require_once realpath(__DIR__ . '/ce_compute_deferral.php');
        }
        if (function_exists('ce_get_risk_scores_lazy')) {
            $scores = ce_get_risk_scores_lazy($display_risk_id);
            if ($scores === null) {
                $scores = false;
            }
        } else {
            if (!function_exists('get_risk_scores')) {
                require_once realpath(__DIR__ . '/ce_risk_scoring.php');
            }
            $scores = get_risk_scores($display_risk_id);
        }
    }

    if (!is_array($scores)) {
        return ['inherent' => null, 'current' => null, 'target' => null, 'scores' => false];
    }

    $leg_score = static function (string $key) use ($scores): ?float {
        $leg = (array) ($scores[$key] ?? []);
        if ($leg === []) {
            return null;
        }
        if (($scores['engine'] ?? '') === 'v2' && function_exists('v2_leg_display_score')) {
            return v2_leg_display_score($leg);
        }
        if (isset($leg['score_display'])) {
            return (float) $leg['score_display'];
        }

        return isset($leg['score']) ? (float) $leg['score'] : null;
    };

    return [
        'inherent' => $leg_score('inherent'),
        'current' => $leg_score('current'),
        'target' => $leg_score('target'),
        'scores' => $scores,
    ];
}

/**
 * SSOT leg scores for API/report/datatable rows.
 *
 * @param array<string, mixed> $risk
 * @param array<int, array<string, mixed>>|null $bulk_cache
 * @return array{inherent: ?float, current: ?float, target: ?float}
 */
function risk_calculation_datatable_score_values(array $risk, ?array $bulk_cache = null): array
{
    $id = (int) ($risk['id'] ?? 0);
    $display_id = risk_normalize_to_display_id($id);

    // Fast path: use denormalized / stored score columns (no CE recompute) unless debug_recompute.
    static $has_precomputed_cols = null;
    if ($has_precomputed_cols === null) {
        $has_precomputed_cols = function_exists('field_exists_in_table')
            && field_exists_in_table('risk_score_current', 'risks');
    }
    $debug = !empty($GLOBALS['risk_score_debug_recompute']);
    if (!$debug && ($has_precomputed_cols
        || isset($risk['current_risk'])
        || isset($risk['residual_risk_new'])
        || isset($risk['calculated_risk']))
    ) {
        $current = null;
        $target = null;
        $valid_score = function ($v) {
            return isset($v) && $v !== '' && $v !== null && is_numeric($v) && (float) $v > 0;
        };
        if ($valid_score($risk['risk_score_current'] ?? null)) {
            $current = (float) $risk['risk_score_current'];
        } elseif ($valid_score($risk['current_risk_cached'] ?? null)) {
            $current = (float) $risk['current_risk_cached'];
        } elseif ($valid_score($risk['current_risk'] ?? null)) {
            $current = (float) $risk['current_risk'];
        }
        if ($valid_score($risk['risk_score_target'] ?? null)) {
            $target = (float) $risk['risk_score_target'];
        } elseif ($valid_score($risk['target_risk_cached'] ?? null)) {
            $target = (float) $risk['target_risk_cached'];
        } elseif ($valid_score($risk['target_risk'] ?? null)) {
            $target = (float) $risk['target_risk'];
        } elseif ($valid_score($risk['residual_risk_new'] ?? null)) {
            $target = (float) $risk['residual_risk_new'];
        }

        // Only skip SSOT when we have usable cached/stored values.
        if ($current !== null || $target !== null) {
            return [
                'inherent' => isset($risk['calculated_risk']) && $risk['calculated_risk'] !== ''
                    ? (float) $risk['calculated_risk']
                    : null,
                'current' => $current,
                'target' => $target,
            ];
        }
    }

    $legs = risk_calculation_ssot_leg_scores($display_id, $bulk_cache);

    return [
        'inherent' => $legs['inherent'] ?? (isset($risk['calculated_risk']) && $risk['calculated_risk'] !== '' ? (float) $risk['calculated_risk'] : null),
        'current' => $legs['current'],
        'target' => $legs['target'],
    ];
}

/**
 * SSOT control-effectiveness values for API/report/datatable rows.
 *
 * DE is the average catalog Design Effectiveness of the risk's current
 * controls. All returned values are fractions in the range 0..1. Total CE
 * combines the current likelihood and impact axes using multiplicative
 * survival.
 *
 * @param array<string, mixed> $risk
 * @param array<int, array<string, mixed>>|null $bulk_cache
 * @return array{de: ?float, ce_l: ?float, ce_i: ?float, total_ce: ?float, target_ce_l: ?float, target_ce_i: ?float}
 */
function risk_calculation_datatable_ce_values(array $risk, ?array $bulk_cache = null): array
{
    $empty = [
        'de' => null,
        'ce_l' => null,
        'ce_i' => null,
        'total_ce' => null,
        'target_ce_l' => null,
        'target_ce_i' => null,
    ];

    $debug = !empty($GLOBALS['risk_score_debug_recompute']);
    if (!$debug) {
        $ce_l = null;
        $ce_i = null;
        if (isset($risk['ce_total_l']) && $risk['ce_total_l'] !== '' && $risk['ce_total_l'] !== null) {
            $ce_l = max(0.0, min(1.0, (float) $risk['ce_total_l']));
        }
        if (isset($risk['ce_total_i']) && $risk['ce_total_i'] !== '' && $risk['ce_total_i'] !== null) {
            $ce_i = max(0.0, min(1.0, (float) $risk['ce_total_i']));
        }
        $target_ce_l = null;
        $target_ce_i = null;
        if (isset($risk['target_ce_baseline_l']) && $risk['target_ce_baseline_l'] !== '' && $risk['target_ce_baseline_l'] !== null) {
            $target_ce_l = max(0.0, min(1.0, (float) $risk['target_ce_baseline_l']));
        }
        if (isset($risk['target_ce_baseline_i']) && $risk['target_ce_baseline_i'] !== '' && $risk['target_ce_baseline_i'] !== null) {
            $target_ce_i = max(0.0, min(1.0, (float) $risk['target_ce_baseline_i']));
        }
        if ($ce_l !== null || $ce_i !== null || $target_ce_l !== null || $target_ce_i !== null) {
            $total_ce = null;
            if ($ce_l !== null && $ce_i !== null) {
                $total_ce = max(0.0, min(1.0, 1.0 - ((1.0 - $ce_l) * (1.0 - $ce_i))));
            }

            return [
                'de' => null,
                'ce_l' => $ce_l,
                'ce_i' => $ce_i,
                'total_ce' => $total_ce,
                'target_ce_l' => $target_ce_l,
                'target_ce_i' => $target_ce_i,
            ];
        }
    }

    $id = (int) ($risk['id'] ?? 0);
    $display_id = risk_normalize_to_display_id($id);
    $legs = risk_calculation_ssot_leg_scores($display_id, $bulk_cache);
    $scores = $legs['scores'] ?? false;

    if (!is_array($scores)) {
        return $empty;
    }

    $audit = (array) ($scores['audit'] ?? []);
    $ce = (array) ($scores['ce'] ?? []);
    $current = (array) ($ce['current'] ?? []);
    $target = (array) ($ce['target'] ?? []);
    $first_numeric = static function (array $values): ?float {
        foreach ($values as $value) {
            if ($value !== null && $value !== '' && is_numeric($value)) {
                return max(0.0, min(1.0, (float) $value));
            }
        }

        return null;
    };

    $ce_l = $first_numeric([
        $current['L'] ?? null,
        $scores['CE_L_current'] ?? null,
        $audit['CE_current_L'] ?? null,
    ]);
    $ce_i = $first_numeric([
        $current['I'] ?? null,
        $scores['CE_I_current'] ?? null,
        $audit['CE_current_I'] ?? null,
    ]);
    $target_ce_l = $first_numeric([
        $target['L'] ?? null,
        $scores['CE_L_target'] ?? null,
        $audit['CE_L_target'] ?? null,
        $audit['CE_target_L'] ?? null,
    ]);
    $target_ce_i = $first_numeric([
        $target['I'] ?? null,
        $scores['CE_I_target'] ?? null,
        $audit['CE_I_target'] ?? null,
        $audit['CE_target_I'] ?? null,
    ]);

    $total_ce = null;
    if ($ce_l !== null && $ce_i !== null) {
        $total_ce = max(0.0, min(1.0, 1.0 - ((1.0 - $ce_l) * (1.0 - $ce_i))));
    }

    $average_de = null;
    $internal_id = (int) ($scores['internal_id'] ?? 0);
    if ($internal_id > 0) {
        if (!function_exists('ce_load_control_effectiveness')) {
            require_once realpath(__DIR__ . '/ce_risk_scoring.php');
        }
        $loaded_controls = ce_load_control_effectiveness($internal_id);
        $current_controls = (array) ($loaded_controls['current'] ?? []);
        if ($current_controls !== []) {
            $de_sum = 0.0;
            foreach ($current_controls as $control) {
                $raw_de = $control['design_effectiveness'] ?? $control['ce_design_percent'] ?? 0;
                $de_value = is_numeric($raw_de) ? (float) $raw_de : 0.0;
                if ($de_value > 1.0) {
                    $de_value /= 100.0;
                }
                $de_sum += max(0.0, min(1.0, $de_value));
            }
            $average_de = $de_sum / count($current_controls);
        }
    }

    return [
        'de' => $average_de,
        'ce_l' => $ce_l,
        'ce_i' => $ce_i,
        'total_ce' => $total_ce,
        'target_ce_l' => $target_ce_l,
        'target_ce_i' => $target_ce_i,
    ];
}

/**
 * Prefetch SSOT scores for a result set (avoids unbounded N+1 in datatables).
 *
 * @param array<int, array<string, mixed>> $risks
 * @return array<int, array<string, mixed>>
 */
function risk_calculation_prefetch_ssot_bulk(array $risks): array
{
    $display_ids = [];
    foreach ($risks as $risk) {
        $id = (int) ($risk['id'] ?? 0);
        if ($id <= 0) {
            continue;
        }
        $display_ids[] = risk_normalize_to_display_id($id);
    }

    return risk_calculation_get_scores_bulk(array_values(array_unique($display_ids)));
}

/**
 * Whether list endpoints should sort by SSOT scores in PHP (not SQL cache columns).
 * When denormalized risk_score_* columns are populated, prefer SQL sort (fast path).
 */
function risk_calculation_should_defer_score_sort_to_php(): bool
{
    // Fast path: denormalized report columns allow SQL ORDER BY without recompute.
    if (function_exists('field_exists_in_table')
        && field_exists_in_table('risk_score_current', 'risks')
        && empty($GLOBALS['risk_score_debug_recompute'])
    ) {
        // Still defer only when an admin explicitly forces live SSOT sort.
        if (function_exists('get_setting')
            && trim((string) get_setting('reports_force_ssot_score_sort', '')) === '1'
        ) {
            // fall through
        } else {
            return false;
        }
    }

    if (!function_exists('risk_scoring_v2_globally_enabled')) {
        require_once realpath(__DIR__ . '/risk_scoring_router.php');
    }

    if (risk_scoring_v2_globally_enabled()) {
        return true;
    }

    if (function_exists('get_setting')) {
        return trim((string) get_setting('risk_scoring_v2_pilot_risk_ids', '')) !== '';
    }

    return false;
}

/**
 * DataTable column names that sort by risk score legs.
 */
function risk_calculation_is_score_sort_column(?string $column): bool
{
    return in_array($column, [
        'score',
        'current_risk',
        'residual_risk_new',
        'calculated_risk',
        'residual_risk',
        'target_risk',
    ], true);
}

/**
 * Map a sort column to SSOT leg: inherent | current | target.
 */
function risk_calculation_score_sort_leg_for_column(?string $column, ?string $score_used = null): ?string
{
    if ($column === 'current_risk') {
        return 'current';
    }
    if ($column === 'residual_risk_new' || $column === 'residual_risk' || $column === 'target_risk') {
        return 'target';
    }
    if ($column === 'calculated_risk' || $column === 'score') {
        if ($score_used === 'current') {
            return 'current';
        }
        if ($score_used === 'target' || $score_used === 'residual') {
            return 'target';
        }

        return 'inherent';
    }

    return null;
}

/**
 * Plan deferred SSOT score sort for paginated datatables (reversible when V2 off).
 *
 * @return array{defer: bool, leg?: string, neutral_sort?: string}
 */
function risk_calculation_defer_score_sort_plan(?string $order_column, ?string $score_used = null, string $id_alias = 'rsk'): array
{
    if (!risk_calculation_should_defer_score_sort_to_php()
        || !risk_calculation_is_score_sort_column($order_column)) {
        return ['defer' => false];
    }

    $leg = risk_calculation_score_sort_leg_for_column($order_column, $score_used);
    if ($leg === null) {
        return ['defer' => false];
    }

    $alias = preg_replace('/[^a-zA-Z0-9_]/', '', $id_alias) ?: 'rsk';

    return [
        'defer' => true,
        'leg' => $leg,
        'neutral_sort' => "ORDER BY `{$alias}`.`id` ASC",
    ];
}

/**
 * Row key used after SSOT overlay for a score leg.
 */
function risk_calculation_score_sort_row_key(string $leg): string
{
    $map = [
        'inherent' => 'calculated_risk',
        'current' => 'current_risk',
        'target' => 'residual_risk_new',
    ];

    return $map[$leg] ?? 'calculated_risk';
}

/**
 * Sort risk rows by SSOT leg scores (mutates rows).
 *
 * @param array<int, array<string, mixed>> $rows
 */
function risk_calculation_sort_rows_by_ssot(array &$rows, string $leg, string $order_dir = 'DESC'): void
{
    if ($rows === []) {
        return;
    }

    risk_calculation_apply_ssot_to_risk_rows($rows);

    $key = risk_calculation_score_sort_row_key($leg);
    $asc = strtoupper($order_dir) === 'ASC';

    usort($rows, static function (array $a, array $b) use ($key, $asc): int {
        $sa = (float) ($a[$key] ?? 0);
        $sb = (float) ($b[$key] ?? 0);
        if ($sa !== $sb) {
            return $asc ? ($sa <=> $sb) : ($sb <=> $sa);
        }

        $ia = (int) ($a['id'] ?? $a['risk_id'] ?? $a['internal_id'] ?? 0);
        $ib = (int) ($b['id'] ?? $b['risk_id'] ?? $b['internal_id'] ?? 0);

        return $ia <=> $ib;
    });
}

/**
 * SSOT sort + optional pagination slice for datatables.
 *
 * @param array<int, array<string, mixed>> $rows
 * @return array{rows: array<int, array<string, mixed>>, total: int}
 */
function risk_calculation_apply_deferred_score_sort_and_page(
    array $rows,
    string $leg,
    string $order_dir,
    int $start = 0,
    int $length = 0
): array {
    risk_calculation_sort_rows_by_ssot($rows, $leg, $order_dir);
    $total = count($rows);
    if ($length > 0) {
        $rows = array_slice($rows, $start, $length);
    }

    return ['rows' => $rows, 'total' => $total];
}

/**
 * Plan SSOT re-sort when SQL ordered on cached score columns (Tier 5 legacy paths).
 *
 * @return array{leg: string, dir: string}|null
 */
function risk_calculation_sql_score_sort_plan(string $column, $dir): ?array
{
    if (!risk_calculation_is_score_sort_column($column)) {
        return null;
    }

    $leg = risk_calculation_score_sort_leg_for_column($column);
    if ($leg === null) {
        return null;
    }

    return [
        'leg' => $leg,
        'dir' => (is_string($dir) && strtolower($dir) === 'asc') ? 'ASC' : 'DESC',
    ];
}

/**
 * Apply deferred SSOT score sort to a full row set (no SQL LIMIT).
 *
 * @param array{leg: string, dir: string}|null $plan
 * @param array<int, array<string, mixed>> $rows
 */
function risk_calculation_maybe_apply_sql_score_sort(array &$rows, ?array $plan): void
{
    if ($plan === null || !risk_calculation_should_defer_score_sort_to_php() || $rows === []) {
        return;
    }

    risk_calculation_sort_rows_by_ssot($rows, $plan['leg'], $plan['dir']);
}

/**
 * Heatmap grid L/I for a risk leg: V2 uses snapped engine ordinals; V1 uses stored fallback.
 *
 * @param array{likelihood: int, impact: int, score: float} $fallback
 * @param array<int, array<string, mixed>>|null $bulk_cache
 * @return array{likelihood: int, impact: int, score: float}
 */
function risk_calculation_heatmap_leg_position(
    int $display_risk_id,
    string $leg,
    array $fallback,
    ?array $bulk_cache = null
): array {
    $leg_map = [
        'inherent' => 'inherent',
        'current' => 'current',
        'residual' => 'target',
        'target' => 'target',
    ];
    $ssot_leg = $leg_map[$leg] ?? 'inherent';

    $ssot = risk_calculation_ssot_leg_scores($display_risk_id, $bulk_cache);
    $scores = $ssot['scores'];
    if (!is_array($scores) || ($scores['engine'] ?? '') !== 'v2') {
        return $fallback;
    }

    $bucket = (array) ($scores[$ssot_leg] ?? []);
    if (!function_exists('v2_leg_snapped_li')) {
        require_once realpath(__DIR__ . '/ce_risk_scoring_v2.php');
    }
    $snapped = v2_leg_snapped_li($bucket);
    $l = $snapped['likelihood'];
    $i = $snapped['impact'];
    if ($l < 1 || $i < 1) {
        return $fallback;
    }

    $score = function_exists('v2_leg_display_score')
        ? v2_leg_display_score($bucket)
        : (float) ($fallback['score'] ?? 0);

    return [
        'likelihood' => $l,
        'impact' => $i,
        'score' => $score,
    ];
}

/**
 * Compare get_risk_scores() with UI/API/report context values.
 *
 * @param array<string, mixed> $context keys: inherent, current, target (optional)
 * @return array{ok: bool, mismatches: array<string, array<string, mixed>>}
 */
function compare_scores_consistency(int $display_risk_id, array $context = []): array
{
    $display_risk_id = risk_normalize_to_display_id($display_risk_id);

    $legs = risk_calculation_ssot_leg_scores($display_risk_id);
    $mismatches = [];

    foreach (['inherent' => 'inherent', 'current' => 'current', 'target' => 'target'] as $ctx_key => $leg_key) {
        if (!array_key_exists($ctx_key, $context) || $context[$ctx_key] === null || $context[$ctx_key] === '') {
            continue;
        }
        $expected = $legs[$leg_key];
        $actual = (float) $context[$ctx_key];
        if ($expected === null) {
            $mismatches[$ctx_key] = ['ssot' => null, 'context' => $actual];
            continue;
        }
        if (abs($expected - $actual) > 0.009) {
            $mismatches[$ctx_key] = ['ssot' => $expected, 'context' => $actual];
        }
    }

    return ['ok' => $mismatches === [], 'mismatches' => $mismatches, 'ssot' => $legs];
}

/**
 * Score columns that must not be injected from import spreadsheets (Phase 1 SSOT).
 *
 * @return list<string>
 */
function risk_calculation_import_forbidden_score_keys(): array
{
    return [
        'calculated_risk',
        'residual_risk',
        'residual_risk_new',
        'current_risk',
        'target_risk',
        'mitigation_percent',
        'de',
        'de_fraction',
        'direct_exposure',
        'inherent_risk',
        'inherent risk',
    ];
}

/**
 * Strip forbidden score injection keys from an import row; returns rejected keys for warnings.
 *
 * @param array<string, mixed> $row
 * @return list<string>
 */
function risk_calculation_strip_import_score_injection(array &$row): array
{
    $rejected = [];
    foreach (risk_calculation_import_forbidden_score_keys() as $key) {
        if (!array_key_exists($key, $row)) {
            continue;
        }
        if ($row[$key] !== '' && $row[$key] !== null) {
            $rejected[] = $key;
        }
        unset($row[$key]);
    }

    return $rejected;
}

/**
 * True when API/UI SSOT consistency debug is requested (?debug=1 or ssot_debug=1).
 */
function risk_calculation_ssot_debug_enabled(): bool
{
    if (!empty($_GET['debug']) && (string) $_GET['debug'] === '1') {
        return true;
    }
    if (!empty($_POST['ssot_debug']) && (string) $_POST['ssot_debug'] === '1') {
        return true;
    }

    return defined('RISK_SSOT_DEBUG') && RISK_SSOT_DEBUG;
}

/**
 * Invalidate per-request score caches for a display risk id.
 */
function risk_calculation_invalidate_score_cache(int $display_risk_id): void
{
    $display_risk_id = risk_normalize_to_display_id($display_risk_id);

    if (isset($GLOBALS['ce_mitigation_by_display_cache'][$display_risk_id])) {
        unset($GLOBALS['ce_mitigation_by_display_cache'][$display_risk_id]);
    }

    if (function_exists('ce_event_cache_invalidate_risk')) {
        ce_event_cache_invalidate_risk($display_risk_id);
    }

    if (!function_exists('ce_guard_invalidate_memo')) {
        require_once realpath(__DIR__ . '/ce_guard.php');
    }
    $internal = risk_parse_input_id($display_risk_id);
    ce_guard_invalidate_memo('get_risk_scores', [$display_risk_id, false]);
    if ($internal > 0) {
        ce_guard_invalidate_memo('get_risk_scores', [$internal, true]);
    }

    if (!function_exists('risk_dashboard_v2_cache_invalidate')) {
        $dashboard = realpath(__DIR__ . '/risk_dashboard_v2.php');
        if ($dashboard !== false && is_readable($dashboard)) {
            require_once $dashboard;
        }
    }
    if (function_exists('risk_dashboard_v2_cache_invalidate')) {
        risk_dashboard_v2_cache_invalidate();
    }

    $cache = realpath(__DIR__ . '/cache/RiskReportCache.php');
    if ($cache !== false && is_readable($cache)) {
        require_once $cache;
    }
    if (function_exists('risk_report_cache_invalidate_all')) {
        risk_report_cache_invalidate_all();
    }

    $internal = risk_parse_input_id($display_risk_id);
    if ($internal > 0) {
        if (!function_exists('risk_score_cache_clear_meta')) {
            require_once realpath(__DIR__ . '/risk_score_cache.php');
        }
        risk_score_cache_clear_meta($internal);
    }
}

/**
 * Persist stored score columns from get_risk_scores() (optional pre-fetched payload).
 */
function risk_calculation_persist_from_ssot(int $display_risk_id, ?array $scores = null): bool
{
    $display_risk_id = risk_normalize_to_display_id($display_risk_id);

    if ($scores === null) {
        if (!function_exists('get_risk_scores')) {
            require_once realpath(__DIR__ . '/ce_risk_scoring.php');
        }
        $scores = get_risk_scores($display_risk_id);
    }

    if (!is_array($scores)) {
        return false;
    }

    $internal = (int) ($scores['internal_id'] ?? risk_parse_input_id($display_risk_id));
    if ($internal <= 0) {
        return false;
    }

    $leg_score = static function (string $key) use ($scores): ?float {
        $leg = (array) ($scores[$key] ?? []);
        if ($leg === []) {
            return null;
        }
        if (($scores['engine'] ?? '') === 'v2' && function_exists('v2_leg_display_score')) {
            return v2_leg_display_score($leg);
        }
        if (isset($leg['score_display'])) {
            return (float) $leg['score_display'];
        }

        return isset($leg['score']) ? (float) $leg['score'] : null;
    };

    $inherent = $leg_score('inherent');
    $current = $leg_score('current');
    $target = $leg_score('target');

    if ($inherent === null && $current === null && $target === null) {
        return false;
    }

    if (!function_exists('ce_target_risk_column')) {
        require_once realpath(__DIR__ . '/ce_risk_scoring.php');
    }
    $target_col = ce_target_risk_column();

    $sets = [];
    $params = [':id' => $internal];

    if ($inherent !== null) {
        $sets[] = 'calculated_risk = :calculated_risk';
        $params[':calculated_risk'] = $inherent;
    }
    if ($current !== null && field_exists_in_table('current_risk', 'risk_scoring')) {
        $sets[] = 'current_risk = :current_risk';
        $params[':current_risk'] = $current;
    }
    if ($target !== null) {
        if (field_exists_in_table('residual_risk_new', 'risk_scoring')) {
            $sets[] = 'residual_risk_new = :residual_risk_new';
            $params[':residual_risk_new'] = $target;
        }
        if (field_exists_in_table($target_col, 'risk_scoring')) {
            $sets[] = "{$target_col} = :target_risk";
            $params[':target_risk'] = $target;
        }
    }

    if ($sets === []) {
        return false;
    }

    $db = db_open();
    $stmt = $db->prepare('UPDATE risk_scoring SET ' . implode(', ', $sets) . ' WHERE id = :id');
    foreach ($params as $key => $value) {
        $type = $key === ':id' ? PDO::PARAM_INT : PDO::PARAM_STR;
        $stmt->bindValue($key, $value, $type);
    }
    $stmt->execute();

    risk_calculation_persist_risks_score_cache($internal, is_array($scores) ? $scores : null);

    db_close($db);

    return true;
}

/**
 * Non-authoritative score cache on risks.* (reporting/index hints only — never SSOT).
 *
 * @param int $internal_risk_id risks.id (internal id only — not display id)
 * @param array<string, mixed>|float|null $current_or_scores SSOT payload or current score
 * @param float|null $target Target score when second arg is float
 */
function risk_calculation_persist_risks_score_cache(int $internal_risk_id, $current_or_scores = null, ?float $target = null): bool
{
    if ($internal_risk_id <= 0) {
        return false;
    }

    // Prefer RiskScoreService denormalized writer when schema is ready (avoids recursion).
    if (is_array($current_or_scores)) {
        $service = realpath(__DIR__ . '/services/RiskScoreService.php');
        if ($service !== false && is_readable($service)) {
            require_once $service;
        }
        if (function_exists('risk_score_service_schema_ready')
            && risk_score_service_schema_ready()
            && function_exists('risk_score_service_store_denormalized')
        ) {
            return risk_score_service_store_denormalized($internal_risk_id, $current_or_scores);
        }
    }

    if (!field_exists_in_table('current_risk_cached', 'risks')
        && !field_exists_in_table('risk_score_current', 'risks')
    ) {
        return false;
    }

    $current = null;
    if (is_array($current_or_scores)) {
        $scores = $current_or_scores;
        $leg_score = static function (string $key) use ($scores): ?float {
            $leg = (array) ($scores[$key] ?? []);
            if ($leg === []) {
                return null;
            }
            if (($scores['engine'] ?? '') === 'v2' && function_exists('v2_leg_display_score')) {
                return v2_leg_display_score($leg);
            }
            if (isset($leg['score_display'])) {
                return (float) $leg['score_display'];
            }

            return isset($leg['score']) ? (float) $leg['score'] : null;
        };
        $current = $leg_score('current');
        $target = $leg_score('target');
    } else {
        $current = $current_or_scores !== null ? (float) $current_or_scores : null;
    }
    $sets = [];
    $params = [':id' => $internal_risk_id];

    if ($current !== null) {
        $sets[] = 'current_risk_cached = :current_risk_cached';
        $params[':current_risk_cached'] = $current;
        if (field_exists_in_table('risk_score_current', 'risks')) {
            $sets[] = 'risk_score_current = :risk_score_current';
            $params[':risk_score_current'] = $current;
        }
        if (field_exists_in_table('risk_score_residual', 'risks')) {
            $sets[] = 'risk_score_residual = :risk_score_residual';
            $params[':risk_score_residual'] = $current;
        }
    }
    if ($target !== null) {
        $sets[] = 'target_risk_cached = :target_risk_cached';
        $params[':target_risk_cached'] = $target;
        if (field_exists_in_table('risk_score_target', 'risks')) {
            $sets[] = 'risk_score_target = :risk_score_target';
            $params[':risk_score_target'] = $target;
        }
    }

    if (field_exists_in_table('score_last_calculated_at', 'risks')) {
        $sets[] = 'score_last_calculated_at = NOW()';
    }
    if (field_exists_in_table('last_calculated_at', 'risks')) {
        $sets[] = 'last_calculated_at = NOW()';
    }
    if (field_exists_in_table('risk_calculation_version', 'risks')) {
        $sets[] = 'risk_calculation_version = :risk_calculation_version';
        $version = RISK_CALCULATION_VERSION;
        if (is_array($current_or_scores) && !empty($current_or_scores['calculation_version'])) {
            $version = (string) $current_or_scores['calculation_version'];
        }
        $params[':risk_calculation_version'] = $version;
    }

    if ($sets === []) {
        return false;
    }

    $db = db_open();
    $stmt = $db->prepare('UPDATE risks SET ' . implode(', ', $sets) . ' WHERE id = :id');
    foreach ($params as $key => $value) {
        $type = $key === ':id' ? PDO::PARAM_INT : PDO::PARAM_STR;
        $stmt->bindValue($key, $value, $type);
    }
    $ok = $stmt->execute();
    db_close($db);

    if ($ok) {
        $cache = realpath(__DIR__ . '/cache/RiskReportCache.php');
        if ($cache !== false && is_readable($cache)) {
            require_once $cache;
        }
        if (function_exists('risk_report_cache_invalidate_all')) {
            risk_report_cache_invalidate_all();
        }
    }

    return (bool) $ok;
}

/**
 * Invalidate caches when stored calculation version differs from active engine.
 */
function risk_calculation_version_guard(int $display_risk_id): void
{
    $display_risk_id = risk_normalize_to_display_id($display_risk_id);

    $internal = risk_parse_input_id($display_risk_id);
    if ($internal <= 0 || !field_exists_in_table('risk_calculation_version', 'risks')) {
        return;
    }

    $db = db_open();
    $stmt = $db->prepare('SELECT risk_calculation_version FROM risks WHERE id = :id LIMIT 1');
    $stmt->bindValue(':id', $internal, PDO::PARAM_INT);
    $stmt->execute();
    $stored = $stmt->fetchColumn();
    db_close($db);

    if ($stored !== false && $stored !== null && (string) $stored !== '' && (string) $stored !== RISK_CALCULATION_VERSION) {
        risk_calculation_invalidate_score_cache($display_risk_id);
    }
}

/**
 * Attach calculation version metadata to get_risk_scores() payloads.
 *
 * @param array<string, mixed> $scores
 * @return array<string, mixed>
 */
function risk_calculation_enrich_scores_payload(array $scores, int $display_risk_id): array
{
    if (!isset($scores['calculation_version'])
        || !is_string($scores['calculation_version'])
        || $scores['calculation_version'] === '') {
        $scores['calculation_version'] = RISK_CALCULATION_VERSION;
    }
    $scores['display_risk_id'] = risk_normalize_to_display_id($display_risk_id);

    if (($scores['engine'] ?? '') === 'v2') {
        if (!function_exists('v2_maybe_attach_debug_trace')) {
            require_once realpath(__DIR__ . '/ce_risk_scoring_v2.php');
        }
        $scores = v2_maybe_attach_debug_trace($scores);
        if (!function_exists('v2_attach_score_explain_if_enabled')) {
            require_once realpath(__DIR__ . '/ce_risk_scoring_v2.php');
        }
        $scores = v2_attach_score_explain_if_enabled($scores);
    }

    return $scores;
}

/**
 * After DE mutation: invalidate caches, read SSOT, persist derived columns.
 */
function risk_calculation_refresh_after_de_update(int $display_risk_id): bool
{
    $display_risk_id = risk_normalize_to_display_id($display_risk_id);

    risk_calculation_version_guard($display_risk_id);
    risk_calculation_invalidate_score_cache($display_risk_id);

    if (!function_exists('get_risk_scores')) {
        require_once realpath(__DIR__ . '/ce_risk_scoring.php');
    }

    $scores = get_risk_scores($display_risk_id);

    return risk_calculation_persist_from_ssot($display_risk_id, is_array($scores) ? $scores : null);
}

/**
 * After L/I mutation: invalidate caches, read SSOT, optionally persist derived columns.
 */
function risk_calculation_refresh_after_li_update(int $display_risk_id): bool
{
    risk_calculation_version_guard($display_risk_id);
    risk_calculation_invalidate_score_cache($display_risk_id);

    if (!function_exists('get_risk_scores')) {
        require_once realpath(__DIR__ . '/ce_risk_scoring.php');
    }

    $scores = get_risk_scores($display_risk_id);

    return risk_calculation_persist_from_ssot($display_risk_id, is_array($scores) ? $scores : null);
}

/**
 * Overlay SSOT leg scores onto a risk row (detail view, heatmap, reports).
 *
 * @param array<string, mixed> $risk
 * @return array{inherent: ?float, current: ?float, target: ?float}
 */
function risk_calculation_apply_ssot_to_risk_row(array &$risk, ?array $bulk_cache = null, ?int $display_risk_id = null): array
{
    if ($display_risk_id !== null) {
        $legs = risk_calculation_ssot_leg_scores($display_risk_id, $bulk_cache);
        $scores = [
            'inherent' => $legs['inherent'],
            'current' => $legs['current'],
            'target' => $legs['target'],
        ];
    } else {
        $scores = risk_calculation_datatable_score_values($risk, $bulk_cache);
    }

    if ($scores['inherent'] !== null) {
        $risk['calculated_risk'] = $scores['inherent'];
        $risk['inherent_risk'] = $scores['inherent'];
    }
    if ($scores['current'] !== null) {
        $risk['current_risk'] = $scores['current'];
        $risk['residual_risk'] = $scores['current'];
    }
    if ($scores['target'] !== null) {
        $risk['residual_risk_new'] = $scores['target'];
        $risk['target_risk'] = $scores['target'];
        $risk['target_risk_score'] = $scores['target'];
    }

    return $scores;
}

/**
 * Log SSOT vs stored/context score mismatches (error_log only).
 *
 * @param array<string, mixed> $context keys: inherent, current, target
 * @return array{ok: bool, mismatches: array<string, array<string, mixed>>}
 */
function risk_calculation_log_consistency_mismatch(int $display_risk_id, array $context, string $source = 'unknown'): array
{
    $check = compare_scores_consistency($display_risk_id, $context);
    if (!$check['ok']) {
        error_log(
            '[SSOT_MISMATCH][' . $source . '] risk=' . $display_risk_id . ' '
            . json_encode($check['mismatches'], JSON_UNESCAPED_UNICODE)
        );
    }

    return $check;
}

/**
 * Compare stored row values with SSOT; API uses debug gate, reporting always logs mismatches.
 *
 * @param array<string, mixed> $risk
 * @param array{inherent: ?float, current: ?float, target: ?float} $ssot_scores
 */
function risk_calculation_maybe_log_consistency(array $risk, array $ssot_scores, string $source, bool $debug_only = false): void
{
    if ($debug_only && !risk_calculation_ssot_debug_enabled()) {
        return;
    }

    $id = (int) ($risk['id'] ?? 0);
    if ($id <= 0) {
        return;
    }

    $display_id = risk_normalize_to_display_id($id);
    risk_calculation_log_consistency_mismatch($display_id, [
        'inherent' => $risk['calculated_risk'] ?? null,
        'current' => $risk['current_risk'] ?? ($risk['residual_risk'] ?? null),
        'target' => $risk['residual_risk_new'] ?? ($risk['target_risk'] ?? ($risk['target_risk_score'] ?? null)),
    ], $source);
}

/**
 * Overlay SSOT leg scores onto many risk rows (list/API responses).
 *
 * @param array<int, array<string, mixed>> $risks
 */
function risk_calculation_apply_ssot_to_risk_rows(array &$risks): void
{
    if ($risks === []) {
        return;
    }

    $bulk = risk_calculation_prefetch_ssot_bulk($risks);
    foreach ($risks as &$risk) {
        if (!is_array($risk)) {
            continue;
        }
        risk_calculation_apply_ssot_to_risk_row($risk, $bulk);
    }
    unset($risk);
}
