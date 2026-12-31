<?php


/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

require_once(realpath(__DIR__ . '/risk_id_helper.php'));

require_once __DIR__ . '/event_log.php';

if (!defined('RISK_SCORE_CACHE_DRIFT_EPS')) {
    define('RISK_SCORE_CACHE_DRIFT_EPS', 0.001);
}

if (!defined('RISK_SCORE_CACHE_VERSION_TAG_V2')) {
    define('RISK_SCORE_CACHE_VERSION_TAG_V2', 'v2-no-offset');
}

/**
 * True when risk_scoring has version/hash cache columns.
 */
function risk_score_cache_schema_ready(): bool
{
    return function_exists('field_exists_in_table')
        && field_exists_in_table('risk_score_version_tag', 'risk_scoring')
        && field_exists_in_table('risk_input_hash', 'risk_scoring')
        && field_exists_in_table('risk_output_hash', 'risk_scoring');
}

/**
 * Engine tag written with persisted V2 scores.
 */
function risk_score_cache_version_tag(): string
{
    return RISK_SCORE_CACHE_VERSION_TAG_V2;
}

/**
 * Whether drift warnings should trigger automatic lazy persist (default on).
 */
function risk_score_cache_auto_recompute_enabled(): bool
{
    if (function_exists('get_setting')) {
        $raw = get_setting('risk_score_cache_auto_recompute', '1');

        return $raw === '1' || $raw === 1 || $raw === true;
    }

    return true;
}

/**
 * Canonical SHA-256 fingerprint of all inputs that affect V2 scoring.
 *
 * @param array<string, mixed>|null $scoring_row Optional preloaded risk_scoring row
 * @param array{current: array, planned: array}|null $controls Optional preloaded controls
 */
function risk_input_hash(int $internal_risk_id, ?array $scoring_row = null, ?array $controls = null): string
{
    if ($internal_risk_id <= 0) {
        return hash('sha256', 'invalid-risk');
    }

    if ($scoring_row === null) {
        if (!function_exists('v2_load_scoring_inputs')) {
            require_once realpath(__DIR__ . '/ce_risk_scoring_v2.php');
        }
        $scoring_row = v2_load_scoring_inputs($internal_risk_id);
        if ($scoring_row === false) {
            return hash('sha256', 'missing-scoring-row:' . $internal_risk_id);
        }
    }

    if ($controls === null) {
        if (!function_exists('v2_load_controls')) {
            require_once realpath(__DIR__ . '/ce_risk_scoring_v2.php');
        }
        $controls = v2_load_controls($internal_risk_id);
    }

    $calculation_method = function_exists('risk_get_calculation_method')
        ? (string) risk_get_calculation_method($internal_risk_id)
        : 'CE_BASED';

    $calculation_version = RISK_CALCULATION_VERSION_V1;
    if (!function_exists('risk_scoring_resolve_engine')) {
        require_once realpath(__DIR__ . '/risk_scoring_router.php');
    }
    if (function_exists('risk_scoring_resolve_engine')) {
        $calculation_version = risk_scoring_resolve_engine($internal_risk_id) === 'v2'
            ? RISK_CALCULATION_VERSION_V2
            : RISK_CALCULATION_VERSION_V1;
    }

    // Dual fingerprint:
    // - risk_input_hash: lightweight input fingerprint (does not include score outputs)
    // - risk_output_hash: score fingerprint (leg outputs)
    if (!function_exists('v2_build_input_fingerprint')) {
        require_once realpath(__DIR__ . '/ce_risk_scoring_v2.php');
    }
    if (function_exists('get_risk_scores_v2') && function_exists('v2_build_input_fingerprint')) {
        $display_id = risk_get_display_id((int) $internal_risk_id);
        $scores = get_risk_scores_v2($display_id);
        if (is_array($scores) && ($scores['engine'] ?? '') === 'v2') {
            return v2_build_input_fingerprint($scores);
        }
    }

    $payload = [
        'engine' => 'unknown',
        'internal_id' => $internal_risk_id,
    ];

    $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
    if (!is_string($json)) {
        $json = serialize($payload);
    }

    return hash('sha256', $json);
}

/**
 * @param array{current: array<int, array<string, mixed>>, planned: array<int, array<string, mixed>>} $controls
 * @return list<array<string, mixed>>
 */
function risk_score_cache_controls_fingerprint(array $controls): array
{
    $rows = [];
    foreach (['current', 'planned'] as $bucket) {
        foreach ((array) ($controls[$bucket] ?? []) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $control_id = (int) ($row['control_id'] ?? 0);
            if ($control_id <= 0) {
                continue;
            }
            $rows[] = [
                'control_id' => $control_id,
                'status' => (string) ($row['status'] ?? $bucket),
                'el' => round((float) ($row['effectiveness_likelihood'] ?? 0.0), 4),
                'ei' => round((float) ($row['effectiveness_impact'] ?? 0.0), 4),
                'confidence' => round((float) ($row['ce_confidence'] ?? 1.0), 4),
            ];
        }
    }

    usort($rows, static function (array $a, array $b): int {
        return [$a['control_id'], $a['status']] <=> [$b['control_id'], $b['status']];
    });

    return $rows;
}

/**
 * @return array<string, int|null>
 */
function risk_score_cache_mitigation_snapshot(int $internal_risk_id): array
{
    $snapshot = [
        'mitigation_percent' => null,
        'planned_mitigation_percent' => null,
    ];

    if ($internal_risk_id <= 0 || !function_exists('table_exists') || !table_exists('mitigations')) {
        return $snapshot;
    }

    $select = [];
    if (field_exists_in_table('mitigation_percent', 'mitigations')) {
        $select[] = 'mitigation_percent';
    }
    if (field_exists_in_table('planned_mitigation_percent', 'mitigations')) {
        $select[] = 'planned_mitigation_percent';
    }
    if ($select === []) {
        return $snapshot;
    }

    $db = db_open();
    $stmt = $db->prepare(
        'SELECT ' . implode(', ', $select) . ' FROM mitigations WHERE risk_id = :id LIMIT 1'
    );
    $stmt->bindValue(':id', $internal_risk_id, PDO::PARAM_INT);
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    db_close($db);

    if (!is_array($row)) {
        return $snapshot;
    }

    if (array_key_exists('mitigation_percent', $row)) {
        $snapshot['mitigation_percent'] = (int) $row['mitigation_percent'];
    }
    if (array_key_exists('planned_mitigation_percent', $row)) {
        $snapshot['planned_mitigation_percent'] = (int) $row['planned_mitigation_percent'];
    }

    return $snapshot;
}

/**
 * @return array<string, string>
 */
function risk_score_cache_treatment_snapshot(int $internal_risk_id): array
{
    if ($internal_risk_id <= 0 || !function_exists('risk_treatment_get_strategy')) {
        return ['strategy' => 'inherit'];
    }

    if (!function_exists('risk_treatment_get_strategy')) {
        require_once realpath(__DIR__ . '/risk_treatment_strategy.php');
    }

    return [
        'strategy' => (string) risk_treatment_get_strategy($internal_risk_id),
    ];
}

/**
 * Extract stored scalar scores from a risk_scoring row.
 *
 * @param array<string, mixed> $row
 * @return array{inherent: ?float, current: ?float, target: ?float}
 */
function risk_score_cache_stored_leg_scores(array $row): array
{
    $target_col = 'target_risk';
    if (!function_exists('ce_target_risk_column')) {
        require_once realpath(__DIR__ . '/ce_risk_scoring.php');
    }
    if (function_exists('ce_target_risk_column')) {
        try {
            $target_col = ce_target_risk_column();
        } catch (RuntimeException $e) {
            // Unit-test / partial schema environments may not have target_risk migration applied.
            $target_col = array_key_exists('target_risk', $row) ? 'target_risk' : 'residual_risk_new';
        }
    }

    return [
        'inherent' => isset($row['calculated_risk']) ? (float) $row['calculated_risk'] : null,
        'current' => isset($row['current_risk']) ? (float) $row['current_risk'] : null,
        'target' => isset($row[$target_col]) ? (float) $row[$target_col] : null,
    ];
}

/**
 * Evaluate cache validity vs fresh SSOT scores.
 *
 * @param array<string, mixed> $row
 * @param array<string, mixed> $fresh_scores
 * @return array{
 *   valid: bool,
 *   needs_persist: bool,
 *   drift: array<string, array{stored: float, computed: float, delta: float}>,
 *   input_hash: string,
 *   version_match: bool,
 *   hash_match: bool
 * }
 */
function risk_score_cache_evaluate(int $internal_risk_id, array $row, array $fresh_scores, ?string $input_hash = null): array
{
    if ($input_hash === null) {
        if (!function_exists('v2_build_input_fingerprint')) {
            require_once realpath(__DIR__ . '/ce_risk_scoring_v2.php');
        }
        $input_hash = function_exists('v2_build_input_fingerprint')
            ? v2_build_input_fingerprint($fresh_scores)
            : risk_input_hash($internal_risk_id, $row, null);
    }

    $empty = [
        'valid' => false,
        'needs_persist' => true,
        'drift' => [],
        'input_hash' => $input_hash,
        'version_match' => false,
        'hash_match' => false,
        'output_match' => false,
    ];

    if (!risk_score_cache_schema_ready()) {
        $empty['needs_persist'] = false;

        return $empty;
    }

    $stored_tag = trim((string) ($row['risk_score_version_tag'] ?? ''));
    $stored_hash = strtolower(trim((string) ($row['risk_input_hash'] ?? '')));
    $stored_output = strtolower(trim((string) ($row['risk_output_hash'] ?? '')));
    $expected_tag = risk_score_cache_version_tag();

    $version_match = $stored_tag !== '' && hash_equals($expected_tag, $stored_tag);
    $hash_match = $stored_hash !== '' && hash_equals($stored_hash, strtolower($input_hash));
    $expected_output = function_exists('v2_build_score_fingerprint')
        ? v2_build_score_fingerprint($fresh_scores)
        : '';
    $output_match = $stored_output !== '' && $expected_output !== '' && hash_equals($stored_output, strtolower($expected_output));

    $drift = [];
    foreach (risk_score_cache_stored_leg_scores($row) as $leg => $stored) {
        if ($stored === null) {
            continue;
        }
        $leg_bucket = (array) ($fresh_scores[$leg] ?? []);
        if ($leg_bucket === []) {
            continue;
        }
        $computed = function_exists('v2_leg_display_score')
            ? v2_leg_display_score($leg_bucket)
            : (float) ($leg_bucket['score_display'] ?? $leg_bucket['score'] ?? 0.0);
        $delta = abs($stored - $computed);
        if ($delta > RISK_SCORE_CACHE_DRIFT_EPS) {
            $drift[$leg] = [
                'stored' => $stored,
                'computed' => $computed,
                'delta' => $delta,
            ];
        }
    }

    // Cache is considered valid when input hash matches and stored scalar scores match SSOT.
    $valid = $version_match && $hash_match && $drift === [];
    // Needs persist if any mismatch, or if output hash indicates drift even when inputs match.
    $needs_persist = !$version_match || !$hash_match || $drift !== [] || ($hash_match && !$output_match);

    return [
        'valid' => $valid,
        'needs_persist' => $needs_persist,
        'drift' => $drift,
        'input_hash' => $input_hash,
        'version_match' => $version_match,
        'hash_match' => $hash_match,
        'output_match' => $output_match,
    ];
}

/**
 * Log score cache drift (debug safety).
 *
 * @param array<string, array{stored: float, computed: float, delta: float}> $drift
 */
function risk_score_cache_log_drift(int $display_risk_id, array $drift, string $reason = 'score_drift'): void
{
    if ($drift === []) {
        return;
    }

    $message = sprintf(
        'risk_score_cache drift [%s] risk=%d: %s',
        $reason,
        risk_normalize_to_display_id($display_risk_id),
        json_encode($drift, JSON_UNESCAPED_UNICODE)
    );

    if (defined('RISK_SSOT_DEBUG') && RISK_SSOT_DEBUG) {
        error_log($message);
    } elseif (function_exists('error_log')) {
        error_log($message);
    }
}

/**
 * Clear version/hash metadata (forces lazy recompute on next read).
 */
function risk_score_cache_clear_meta(int $internal_risk_id): bool
{
    if ($internal_risk_id <= 0 || !risk_score_cache_schema_ready()) {
        return false;
    }

    $db = db_open();
    $stmt = $db->prepare(
        'UPDATE risk_scoring
         SET risk_score_version_tag = NULL, risk_input_hash = NULL, risk_output_hash = NULL
         WHERE id = :id'
    );
    $stmt->bindValue(':id', $internal_risk_id, PDO::PARAM_INT);
    $ok = $stmt->execute();
    db_close($db);

    return (bool) $ok;
}

/**
 * Write cache metadata after a successful score persist.
 */
function risk_score_cache_write_meta(int $internal_risk_id, string $input_hash, ?string $version_tag = null): bool
{
    if ($internal_risk_id <= 0 || !risk_score_cache_schema_ready()) {
        return false;
    }

    $version_tag = $version_tag ?? risk_score_cache_version_tag();
    $db = db_open();
    $stmt = $db->prepare(
        'UPDATE risk_scoring
         SET risk_score_version_tag = :tag, risk_input_hash = :hash
         WHERE id = :id'
    );
    $stmt->bindValue(':tag', $version_tag);
    $stmt->bindValue(':hash', strtolower($input_hash));
    $stmt->bindValue(':id', $internal_risk_id, PDO::PARAM_INT);
    $ok = $stmt->execute();
    db_close($db);

    return (bool) $ok;
}

/**
 * After computing SSOT scores: detect drift, optionally lazy-persist.
 *
 * @param array<string, mixed> $scores
 * @return array<string, mixed>
 */
function risk_score_cache_after_compute(
    int $internal_risk_id,
    int $display_risk_id,
    array $row,
    array $scores
): array {
    if (($scores['engine'] ?? '') !== 'v2') {
        return $scores;
    }

    if (!function_exists('risk_score_cache_schema_ready')) {
        return $scores;
    }

    if (!risk_score_cache_schema_ready()) {
        return $scores;
    }

    $evaluation = risk_score_cache_evaluate($internal_risk_id, $row, $scores);
    $scores['inputs'] = array_merge((array) ($scores['inputs'] ?? []), [
        'from_cache' => false,
        'cache_valid' => $evaluation['valid'],
        'cache_version_match' => $evaluation['version_match'],
        'cache_hash_match' => $evaluation['hash_match'],
        'input_hash' => $evaluation['input_hash'],
        'cache_output_match' => $evaluation['output_match'] ?? false,
    ]);

    // Drift detection: input matches but output differs.
    if (!empty($evaluation['hash_match']) && empty($evaluation['output_match']) && function_exists('log_event')) {
        log_event('ENGINE_DRIFT_DETECTED', [
            'risk_id' => $display_risk_id,
            'reason' => 'input_hash_match_output_hash_mismatch',
        ]);
    }

    if ($evaluation['drift'] !== []) {
        risk_score_cache_log_drift($display_risk_id, $evaluation['drift'], 'stored_ne_computed');
    }

    $skip_lazy = !empty($GLOBALS['risk_score_cache_skip_lazy_persist']);
    if ($evaluation['needs_persist']
        && !$skip_lazy
        && risk_score_cache_auto_recompute_enabled()) {
        if (function_exists('log_event')) {
            log_event('CACHE_INVALIDATED', [
                'risk_id' => $display_risk_id,
                'reason' => !$evaluation['version_match']
                    ? 'version_mismatch'
                    : (!$evaluation['hash_match'] ? 'fingerprint_mismatch' : 'score_drift'),
            ]);
        }
        if (!function_exists('persist_risk_scores_v2')) {
            require_once realpath(__DIR__ . '/ce_risk_scoring_v2.php');
        }
        persist_risk_scores_v2($display_risk_id, $scores, $evaluation['input_hash']);
    }

    return $scores;
}
