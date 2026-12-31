<?php
/**
 * RiskScoreService — centralized compute + store for reporting denormalized scores.
 *
 * IMPORTANT:
 * - Does NOT reimplement CE / SSOT formula logic.
 * - Delegates to existing get_risk_scores() / persist_risk_scores_from_ce().
 * - Writes denormalized columns on risks.* for fast reports/list queries.
 * - risk_scoring remains the authoritative store; risks.* is a read cache.
 */

declare(strict_types=1);

if (!defined('RISK_SCORE_SERVICE_LOADED')) {
    define('RISK_SCORE_SERVICE_LOADED', true);
}

/**
 * True when denormalized report score columns exist on risks.
 */
function risk_score_service_schema_ready(): bool
{
    return function_exists('field_exists_in_table')
        && field_exists_in_table('risk_score_current', 'risks')
        && field_exists_in_table('risk_score_target', 'risks')
        && field_exists_in_table('last_calculated_at', 'risks');
}

/**
 * Extract display scores + CE totals from an SSOT payload.
 *
 * @param array<string, mixed> $scores
 * @return array{
 *   inherent: ?float,
 *   current: ?float,
 *   residual: ?float,
 *   target: ?float,
 *   ce_total_l: ?float,
 *   ce_total_i: ?float
 * }
 */
function risk_score_service_extract_from_ssot(array $scores): array
{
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
    // CE residual-with-current-controls == current leg in this SSOT model.
    $residual = $current;

    $ce = (array) ($scores['ce'] ?? []);
    $ce_current = (array) ($ce['current'] ?? []);
    $audit = (array) ($scores['audit'] ?? []);

    $first_numeric = static function (array $values): ?float {
        foreach ($values as $value) {
            if ($value !== null && $value !== '' && is_numeric($value)) {
                return max(0.0, min(1.0, (float) $value));
            }
        }

        return null;
    };

    $ce_l = $first_numeric([
        $ce_current['L'] ?? null,
        $scores['CE_L_current'] ?? null,
        $scores['CE_total_L'] ?? null,
        $audit['CE_current_L'] ?? null,
    ]);
    $ce_i = $first_numeric([
        $ce_current['I'] ?? null,
        $scores['CE_I_current'] ?? null,
        $scores['CE_total_I'] ?? null,
        $audit['CE_current_I'] ?? null,
    ]);

    return [
        'inherent' => $leg_score('inherent'),
        'current' => $current,
        'residual' => $residual,
        'target' => $target,
        'ce_total_l' => $ce_l,
        'ce_total_i' => $ce_i,
    ];
}

/**
 * Persist denormalized report columns on risks (non-authoritative cache).
 *
 * @param int $internal_risk_id risks.id
 * @param array<string, mixed> $scores SSOT payload from get_risk_scores()
 */
function risk_score_service_store_denormalized(int $internal_risk_id, array $scores): bool
{
    if ($internal_risk_id <= 0 || !risk_score_service_schema_ready()) {
        return false;
    }

    $extracted = risk_score_service_extract_from_ssot($scores);
    $sets = [];
    $params = [':id' => $internal_risk_id];

    if ($extracted['current'] !== null) {
        $sets[] = 'risk_score_current = :risk_score_current';
        $params[':risk_score_current'] = $extracted['current'];
    }
    if ($extracted['residual'] !== null && field_exists_in_table('risk_score_residual', 'risks')) {
        $sets[] = 'risk_score_residual = :risk_score_residual';
        $params[':risk_score_residual'] = $extracted['residual'];
    }
    if ($extracted['target'] !== null) {
        $sets[] = 'risk_score_target = :risk_score_target';
        $params[':risk_score_target'] = $extracted['target'];
    }
    if ($extracted['ce_total_l'] !== null && field_exists_in_table('ce_total_l', 'risks')) {
        $sets[] = 'ce_total_l = :ce_total_l';
        $params[':ce_total_l'] = $extracted['ce_total_l'];
    }
    if ($extracted['ce_total_i'] !== null && field_exists_in_table('ce_total_i', 'risks')) {
        $sets[] = 'ce_total_i = :ce_total_i';
        $params[':ce_total_i'] = $extracted['ce_total_i'];
    }
    $sets[] = 'last_calculated_at = NOW()';

    // Keep Phase-1 columns in sync (backward compatibility).
    if (field_exists_in_table('current_risk_cached', 'risks') && $extracted['current'] !== null) {
        $sets[] = 'current_risk_cached = :current_risk_cached';
        $params[':current_risk_cached'] = $extracted['current'];
    }
    if (field_exists_in_table('target_risk_cached', 'risks') && $extracted['target'] !== null) {
        $sets[] = 'target_risk_cached = :target_risk_cached';
        $params[':target_risk_cached'] = $extracted['target'];
    }
    if (field_exists_in_table('score_last_calculated_at', 'risks')) {
        $sets[] = 'score_last_calculated_at = NOW()';
    }
    if (field_exists_in_table('risk_calculation_version', 'risks')) {
        $sets[] = 'risk_calculation_version = :risk_calculation_version';
        $version = defined('RISK_CALCULATION_VERSION') ? RISK_CALCULATION_VERSION : 'v1';
        if (!empty($scores['calculation_version'])) {
            $version = (string) $scores['calculation_version'];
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

    if ($ok && function_exists('risk_report_cache_invalidate_all')) {
        risk_report_cache_invalidate_all();
    }

    return (bool) $ok;
}

/**
 * Compute SSOT scores and store denormalized report columns.
 *
 * Uses existing CE pipeline via get_risk_scores() / persist_risk_scores_from_ce().
 * Does not change formula logic.
 *
 * @param int|string $risk_id Display or internal id (resolved via get_internal_risk_id)
 * @param bool $persist_ssot When true, also persist risk_scoring via persist_risk_scores_from_ce
 * @return array<string, mixed>|false SSOT payload on success
 */
function computeAndStoreRiskScore($risk_id, bool $persist_ssot = true)
{
    if (!function_exists('get_risk_scores')) {
        require_once realpath(__DIR__ . '/../ce_risk_scoring.php');
    }
    if (!function_exists('get_internal_risk_id')) {
        require_once realpath(__DIR__ . '/../functions.php');
    }

    $display_id = (int) $risk_id;
    $internal = get_internal_risk_id($display_id);
    if ($internal <= 0 && function_exists('risk_parse_input_id')) {
        $internal = risk_parse_input_id((int) $risk_id);
        if ($internal > 0 && function_exists('get_display_risk_id')) {
            $display_id = (int) get_display_risk_id($internal);
        }
    }
    if ($internal <= 0) {
        return false;
    }

    if ($persist_ssot && function_exists('persist_risk_scores_from_ce')) {
        // Full persist path (risk_scoring + history + version hooks).
        persist_risk_scores_from_ce($display_id > 0 ? $display_id : $internal);
    }

    $scores = get_risk_scores($display_id > 0 ? $display_id : $internal);
    if (!is_array($scores)) {
        return false;
    }

    risk_score_service_store_denormalized($internal, $scores);

    return $scores;
}

/**
 * Alias for event hooks / scripts.
 *
 * @param int|string $risk_id
 * @return array<string, mixed>|false
 */
function risk_score_service_recalc_one($risk_id, bool $persist_ssot = true)
{
    return computeAndStoreRiskScore($risk_id, $persist_ssot);
}

/**
 * Recalculate all non-closed risks (or all when $include_closed=true).
 *
 * @return array{ok: int, fail: int, total: int}
 */
function risk_score_service_recalc_all(bool $include_closed = false): array
{
    $db = db_open();
    $sql = 'SELECT id FROM risks';
    if (!$include_closed) {
        $sql .= " WHERE status != 'Closed'";
    }
    $sql .= ' ORDER BY id ASC';
    $stmt = $db->query($sql);
    $ids = $stmt ? $stmt->fetchAll(PDO::FETCH_COLUMN) : [];
    db_close($db);

    $ok = 0;
    $fail = 0;
    foreach ($ids as $internal_id) {
        $display = function_exists('get_display_risk_id')
            ? (int) get_display_risk_id((int) $internal_id)
            : (int) $internal_id;
        $result = computeAndStoreRiskScore($display > 0 ? $display : (int) $internal_id, true);
        if (is_array($result)) {
            $ok++;
        } else {
            $fail++;
        }
    }

    return ['ok' => $ok, 'fail' => $fail, 'total' => count($ids)];
}

/**
 * Read denormalized scores for a page of risks (no CE recompute).
 *
 * @return list<array<string, mixed>>
 */
function risk_score_service_list_precomputed(int $limit = 10, int $offset = 0, bool $open_only = true): array
{
    if (!risk_score_service_schema_ready()) {
        return [];
    }

    $limit = max(1, min(500, $limit));
    $offset = max(0, $offset);

    $db = db_open();
    $where = $open_only ? "WHERE status != 'Closed'" : '';
    $stmt = $db->prepare("
        SELECT
            id AS risk_id,
            subject AS title,
            status,
            category,
            risk_score_current,
            risk_score_residual,
            risk_score_target,
            ce_total_l,
            ce_total_i,
            last_calculated_at
        FROM risks
        {$where}
        ORDER BY risk_score_current DESC, id ASC
        LIMIT :limit OFFSET :offset
    ");
    $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
    $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    $stmt->execute();
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    db_close($db);

    return $rows;
}

/**
 * Compare stored denormalized scores vs live SSOT (for ?debug_recompute=1).
 *
 * @return array<string, mixed>
 */
function risk_score_service_debug_compare($risk_id): array
{
    if (!function_exists('get_risk_scores')) {
        require_once realpath(__DIR__ . '/../ce_risk_scoring.php');
    }

    $display_id = (int) $risk_id;
    $internal = get_internal_risk_id($display_id);
    if ($internal <= 0) {
        return ['ok' => false, 'error' => 'invalid_risk_id'];
    }

    $stored = [];
    if (risk_score_service_schema_ready()) {
        $db = db_open();
        $stmt = $db->prepare('
            SELECT risk_score_current, risk_score_residual, risk_score_target,
                   ce_total_l, ce_total_i, last_calculated_at
            FROM risks WHERE id = :id LIMIT 1
        ');
        $stmt->bindValue(':id', $internal, PDO::PARAM_INT);
        $stmt->execute();
        $stored = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
        db_close($db);
    }

    $live = get_risk_scores($display_id);
    if (!is_array($live)) {
        return ['ok' => false, 'error' => 'ssot_failed', 'stored' => $stored];
    }

    $extracted = risk_score_service_extract_from_ssot($live);
    $eps = 0.001;
    $mismatch = [];
    foreach (['current' => 'risk_score_current', 'residual' => 'risk_score_residual', 'target' => 'risk_score_target'] as $leg => $col) {
        $a = isset($stored[$col]) ? (float) $stored[$col] : null;
        $b = $extracted[$leg];
        if ($a === null || $b === null) {
            if ($a !== $b) {
                $mismatch[$col] = ['stored' => $a, 'live' => $b];
            }
            continue;
        }
        if (abs($a - $b) > $eps) {
            $mismatch[$col] = ['stored' => $a, 'live' => $b];
        }
    }

    return [
        'ok' => $mismatch === [],
        'display_id' => $display_id,
        'internal_id' => $internal,
        'stored' => $stored,
        'live' => $extracted,
        'mismatch' => $mismatch,
    ];
}
