<?php


/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

require_once(realpath(__DIR__ . '/risk_id_helper.php'));

require_once __DIR__ . '/ce_layered_3d_matrix.php';
require_once __DIR__ . '/risk_scoring_router.php';
require_once __DIR__ . '/risk_score_cache.php';
require_once __DIR__ . '/event_log.php';

const V2_CE_AGGREGATE_DECIMALS = 4;
const V2_ENGINE_VERSION_TAG = 'v2.1-score-fingerprint';

/**
 * Clamp fraction to [0, 1].
 */
function v2_clamp_fraction(float $value): float
{
    return max(0.0, min(1.0, $value));
}

/**
 * Scoring-only fingerprint: depends ONLY on score outputs (not input snapshots).
 *
 * Guarantees:
 * - same score payload → same fingerprint
 * - different score payload → different fingerprint
 *
 * @param array<string, mixed> $scores V2 SSOT scores payload
 */
function v2_build_score_fingerprint(array $scores): string
{
    $inherent = (array) ($scores['inherent'] ?? []);
    $current = (array) ($scores['current'] ?? []);
    $target = (array) ($scores['target'] ?? []);

    $payload = [
        'engine' => 'v2',
        'engine_version' => V2_ENGINE_VERSION_TAG,
        'legs' => [
            'inherent' => [
                'L' => (int) ($inherent['L'] ?? 0),
                'I' => (int) ($inherent['I'] ?? 0),
                'score' => (float) ($inherent['score_display'] ?? $inherent['score'] ?? 0),
            ],
            'current' => [
                'L' => (int) ($current['L'] ?? 0),
                'I' => (int) ($current['I'] ?? 0),
                'score' => (float) ($current['score_display'] ?? $current['score'] ?? 0),
            ],
            'target' => [
                'L' => (int) ($target['L'] ?? 0),
                'I' => (int) ($target['I'] ?? 0),
                'score' => (float) ($target['score_display'] ?? $target['score'] ?? 0),
            ],
        ],
    ];

    $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
    if (!is_string($json)) {
        $json = serialize($payload);
    }

    return hash('sha256', $json);
}

/**
 * Lightweight input fingerprint: depends on scoring-relevant inputs only.
 *
 * Includes: classic L/I, CE aggregates (L/I current+target), DE current+target, modes,
 * settings used by engine, and engine version tag.
 *
 * @param array<string, mixed> $scores V2 SSOT scores payload
 */
function v2_build_input_fingerprint(array $scores): string
{
    $inherent = (array) ($scores['inherent'] ?? []);
    $ce = (array) ($scores['ce'] ?? []);
    $ce_current = (array) ($ce['current'] ?? []);
    $ce_target = (array) ($ce['target'] ?? []);
    $de = (array) ($scores['de'] ?? []);

    $payload = [
        'engine' => 'v2',
        'engine_version' => V2_ENGINE_VERSION_TAG,
        'core' => [
            'L' => (int) ($inherent['L'] ?? 0),
            'I' => (int) ($inherent['I'] ?? 0),
        ],
        'ce' => [
            'mode' => 'product',
            'target_mode' => 'sequential',
            'current' => [
                'L' => round((float) ($ce_current['L'] ?? 0.0), 4),
                'I' => round((float) ($ce_current['I'] ?? 0.0), 4),
            ],
            'target' => [
                'L' => round((float) ($ce_target['L'] ?? 0.0), 4),
                'I' => round((float) ($ce_target['I'] ?? 0.0), 4),
            ],
        ],
        'de' => [
            'current' => round((float) ($de['current'] ?? 0.0), 4),
            'target' => round((float) ($de['target'] ?? 0.0), 4),
        ],
        'settings' => [
            'risk_scoring_v2_ce_max_fraction' => function_exists('get_setting')
                ? (string) (get_setting('risk_scoring_v2_ce_max_fraction', '') ?? '')
                : '',
        ],
        'rounding' => 'snap_thresholds',
    ];

    $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
    if (!is_string($json)) {
        $json = serialize($payload);
    }

    return hash('sha256', $json);
}

/**
 * Optional full snapshot fingerprint (debug-only; NOT used for cache validity).
 *
 * @param array<string, mixed> $risk_scoring_row
 * @param array<string, mixed> $computed_inputs
 */
function v2_build_debug_fingerprint(array $risk_scoring_row, array $computed_inputs): string
{
    $settings = [
        'risk_scoring_v2_ce_max_fraction' => function_exists('get_setting')
            ? (string) (get_setting('risk_scoring_v2_ce_max_fraction', '') ?? '')
            : '',
    ];

    $payload = [
        'engine' => 'v2',
        'engine_version' => V2_ENGINE_VERSION_TAG,
        'settings' => $settings,
        'row' => [
            'CLASSIC_likelihood' => (int) ($risk_scoring_row['CLASSIC_likelihood'] ?? 0),
            'CLASSIC_impact' => (int) ($risk_scoring_row['CLASSIC_impact'] ?? 0),
            'de_current' => (float) ($risk_scoring_row['de_current'] ?? 0.0),
            'de_target' => (float) ($risk_scoring_row['de_target'] ?? 0.0),
        ],
        'inputs' => $computed_inputs,
    ];

    $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
    if (!is_string($json)) {
        $json = serialize($payload);
    }

    return hash('sha256', $json);
}

/**
 * Normalize Direct Exposure (DE) fraction to [0,1].
 *
 * Logs a structured warning when the raw value is out of range.
 */
function v2_normalize_de(float $raw, int $risk_id = 0, string $context = ''): float
{
    if ($raw < 0.0 || $raw > 1.0) {
        if (function_exists('log_event')) {
            log_event('DE_OUT_OF_RANGE', [
                'risk_id' => $risk_id,
                'value' => $raw,
                'context' => $context,
            ]);
        }
    }

    return v2_clamp_fraction($raw);
}

/**
 * Clamp classic L/I ordinal to [1, 5].
 */
function v2_clamp_classic(int $value): int
{
    return max(1, min(5, $value));
}

/**
 * Optional org CE cap — single policy, not a mode switch.
 */
function v2_ce_max_fraction(): float
{
    $max_fraction = 1.0;
    if (function_exists('get_setting')) {
        $org = get_setting('risk_scoring_v2_ce_max_fraction', '');
        if ($org !== '' && $org !== false && is_numeric($org)) {
            $max_fraction = max(0.0, min(1.0, (float) $org));
        } elseif (defined('CE_COMPUTE_CE_MAX')) {
            $max_fraction = (float) CE_COMPUTE_CE_MAX;
        }
    }

    return $max_fraction;
}

/**
 * Per-control CE fraction for one axis (effectiveness_* only).
 *
 * @param array<string, mixed> $row
 */
function v2_row_ce_fraction(array $row, string $axis): float
{
    $key = ($axis === 'impact' || $axis === 'i') ? 'effectiveness_impact' : 'effectiveness_likelihood';
    $raw = isset($row[$key]) ? (float) $row[$key] : 0.0;
    $frac = v2_clamp_fraction($raw);

    if (function_exists('ce_row_effective_fraction')) {
        return ce_row_effective_fraction($frac, $row);
    }

    if (isset($row['ce_confidence']) && $row['ce_confidence'] !== null && $row['ce_confidence'] !== '') {
        $confidence = max(0.0, min(1.0, (float) $row['ce_confidence']));
        $frac *= $confidence;
    }

    return v2_clamp_fraction($frac);
}

/**
 * CE_total = 1 − Π(1 − CE_i) — Phase 4 pipeline (product only).
 *
 * @param array<int, array<string, mixed>> $controls
 */
function v2_aggregate_ce(array $controls, string $axis): float
{
    if (!function_exists('compute_ce_pipeline_axis')) {
        require_once __DIR__ . '/ce_pipeline.php';
    }

    return compute_ce_pipeline_axis($controls, $axis, false);
}

/**
 * Alias for Phase 3 spec name aggregate_ce().
 *
 * @param array<int, array<string, mixed>> $controls
 */
function aggregate_ce(array $controls, string $axis): float
{
    return v2_aggregate_ce($controls, $axis);
}

function v2_snap_to_level(float $value): int
{
    return ce_snap_to_level($value);
}

/**
 * Display score for a finalized leg (integer L×I grid; never round continuous).
 */
function v2_leg_display_score(array $leg): float
{
    if (isset($leg['score_display'])) {
        return (float) $leg['score_display'];
    }

    return (float) ($leg['score'] ?? 0);
}

/**
 * Snapped ordinals for heatmap/matrix — uses threshold snap, not PHP round().
 *
 * @return array{likelihood: int, impact: int}
 */
function v2_leg_snapped_li(array $leg): array
{
    return [
        'likelihood' => (int) ($leg['L'] ?? 0),
        'impact' => (int) ($leg['I'] ?? 0),
    ];
}

function snap_to_level(float $value): int
{
    return v2_snap_to_level($value);
}

/**
 * @param array<string, mixed> $meta
 * @return array<string, mixed>
 */
function v2_finalize_leg(float $continuous_L, float $continuous_I, array $meta = []): array
{
    if (!function_exists('ce_score_from_discrete')) {
        require_once __DIR__ . '/ce_risk_scoring.php';
    }

    $discL = v2_snap_to_level($continuous_L);
    $discI = v2_snap_to_level($continuous_I);
    $raw = ce_score_from_discrete($discL, $discI);

    return array_merge([
        'L' => $discL,
        'I' => $discI,
        'score' => $raw,
        'score_display' => (float) (int) $raw,
        'continuous_L' => $continuous_L,
        'continuous_I' => $continuous_I,
    ], $meta);
}

/**
 * @return array<string, mixed>
 */
function v2_compute_inherent_leg(int $L0, int $I0): array
{
    $l0 = (float) v2_clamp_classic($L0);
    $i0 = (float) v2_clamp_classic($I0);

    return v2_finalize_leg($l0, $i0, ['source' => 'inherent']);
}

/**
 * @return array<string, mixed>
 */
function compute_current_leg(int $L0, int $I0, float $ce_L, float $ce_I, float $de): array
{
    return v2_compute_current_leg($L0, $I0, $ce_L, $ce_I, $de);
}

/**
 * @return array<string, mixed>
 */
function v2_compute_current_leg(int $L0, int $I0, float $ce_L, float $ce_I, float $de): array
{
    $l0 = (float) v2_clamp_classic($L0);
    $i0 = (float) v2_clamp_classic($I0);
    $ce_L = v2_clamp_fraction($ce_L);
    $ce_I = v2_clamp_fraction($ce_I);
    $de = v2_normalize_de($de, 0, 'compute_current_leg');

    $l_cont = $l0 * (1.0 - $ce_L);
    $i_cont = $i0 * (1.0 - $ce_I) * (1.0 - $de);

    return v2_finalize_leg($l_cont, $i_cont, [
        'CE_L' => $ce_L,
        'CE_I' => $ce_I,
        'DE' => $de,
        'source' => 'v2_current',
    ]);
}

/**
 * Phase 3 SSOT: Target CE from planned OCE only (no DE).
 *
 * CE_target_total is derived for display — never an independent source of truth.
 *
 * @param array<int, array<string, mixed>> $planned_controls
 * @return array{
 *   CE_L_target: float,
 *   CE_I_target: float,
 *   CE_target_total: float,
 *   planned_count: int,
 *   source: string
 * }
 */
function ce_compute_target_ce_from_controls(array $planned_controls): array
{
    if (!function_exists('compute_ce_pipeline_target')) {
        require_once __DIR__ . '/ce_pipeline.php';
    }
    $pipe = compute_ce_pipeline_target($planned_controls);
    $usable = 0;
    foreach ($planned_controls as $row) {
        if (is_array($row) && (int) ($row['control_id'] ?? 0) > 0) {
            $usable++;
        }
    }

    return [
        'CE_L_target' => (float) $pipe['CE_L'],
        'CE_I_target' => (float) $pipe['CE_I'],
        'CE_target_total' => (float) $pipe['CE'],
        'planned_count' => $usable,
        'source' => 'planned_controls_only',
        'explanation' => (array) ($pipe['explanation'] ?? []),
        'ce_pipeline_version' => CE_PIPELINE_VERSION,
    ];
}

/**
 * Phase 3 SSOT entry: load planned controls and compute Target CE.
 *
 * @param int|string $risk_id Display or internal id
 * @return array<string, mixed>|false
 */
function compute_target_ce($risk_id, bool $internal_id = false)
{
    $internal = $internal_id ? (int) $risk_id : (function_exists('get_internal_risk_id') ? (int) get_internal_risk_id($risk_id) : (int) $risk_id);
    if ($internal <= 0) {
        return false;
    }

    $controls = v2_load_controls($internal);
    $result = ce_compute_target_ce_from_controls($controls['planned'] ?? []);
    $result['risk_id'] = $internal;
    $result['display_id'] = function_exists('get_display_risk_id')
        ? (int) get_display_risk_id($internal)
        : $internal;

    ce_target_ce_audit_log($result['display_id'], $result);

    return $result;
}

/**
 * Optional debug log for Phase 3 Target CE audits.
 *
 * @param array<string, mixed> $payload
 */
function ce_target_ce_audit_log(int $display_risk_id, array $payload): void
{
    $enabled = !empty($GLOBALS['ce_target_audit_log']);
    if (!$enabled && function_exists('get_setting')) {
        $flag = get_setting('ce_target_audit_log');
        $enabled = ($flag === '1' || $flag === 1 || $flag === true || $flag === 'true');
    }
    if (!$enabled) {
        return;
    }

    error_log(sprintf(
        '[CE_TARGET_AUDIT] risk_id=%d CE_L_target=%.4f CE_I_target=%.4f CE_target_total=%.4f source=%s',
        $display_risk_id,
        (float) ($payload['CE_L_target'] ?? 0),
        (float) ($payload['CE_I_target'] ?? 0),
        (float) ($payload['CE_target_total'] ?? 0),
        (string) ($payload['source'] ?? 'planned_controls_only')
    ));
}

/**
 * @return array<string, mixed>
 */
function compute_target_leg(
    int $L0,
    int $I0,
    float $ce_L,
    float $ce_I,
    float $de = 0.0
): array {
    return v2_compute_target_leg($L0, $I0, $ce_L, $ce_I, $de);
}

/**
 * Phase 3 target leg: continuous = L₀×(1−CE_L_target), I₀×(1−CE_I_target).
 *
 * Design Effectiveness is intentionally ignored ($de retained for call-site BC only).
 *
 * @return array<string, mixed>
 */
function v2_compute_target_leg(
    int $L0,
    int $I0,
    float $ce_L,
    float $ce_I,
    float $de = 0.0
): array {
    unset($de); // Phase 3: Target CE/risk must not depend on DE.
    $l0 = (float) v2_clamp_classic($L0);
    $i0 = (float) v2_clamp_classic($I0);
    $ce_L = v2_clamp_fraction($ce_L);
    $ce_I = v2_clamp_fraction($ce_I);

    $l_cont = $l0 * (1.0 - $ce_L);
    $i_cont = $i0 * (1.0 - $ce_I);

    return v2_finalize_leg($l_cont, $i_cont, [
        'CE_L' => $ce_L,
        'CE_I' => $ce_I,
        'CE_L_target' => $ce_L,
        'CE_I_target' => $ce_I,
        'DE' => 0.0,
        'L0' => $l0,
        'I0' => $i0,
        'source' => 'v2_target_phase3_planned',
    ]);
}

/**
 * Import/preview scores from L₀/I₀ and CE/DE fractions (no DB risk id).
 *
 * @return array{
 *   inherent_risk: float,
 *   current_risk: float|null,
 *   residual_risk: float|null,
 *   current_risk_estimated: bool,
 *   residual_risk_estimated: bool,
 *   preview_engine: string
 * }
 */
function v2_preview_scores_from_legs(
    int $L0,
    int $I0,
    ?float $ce_current_L,
    ?float $ce_current_I,
    ?float $ce_target_L,
    ?float $ce_target_I,
    float $de_current = 0.0,
    float $de_target = 0.0
): array {
    $classicL = v2_clamp_classic($L0);
    $classicI = v2_clamp_classic($I0);
    $inherent = v2_compute_inherent_leg($classicL, $classicI);

    $current_risk = null;
    $residual_risk = null;
    $current_estimated = false;
    $residual_estimated = false;

    if ($ce_current_L !== null || $ce_current_I !== null) {
        $current_estimated = true;
        $current = v2_compute_current_leg(
            $classicL,
            $classicI,
            (float) ($ce_current_L ?? 0.0),
            (float) ($ce_current_I ?? 0.0),
            $de_current
        );
        $current_risk = (float) $current['score_display'];

        if ($ce_target_L !== null || $ce_target_I !== null) {
            $residual_estimated = true;
            $target = v2_compute_target_leg(
                $classicL,
                $classicI,
                (float) ($ce_target_L ?? 0.0),
                (float) ($ce_target_I ?? 0.0),
                0.0
            );
            $residual_risk = (float) $target['score_display'];
        }
    } elseif ($ce_target_L !== null || $ce_target_I !== null) {
        $residual_estimated = true;
        $target = v2_compute_target_leg(
            $classicL,
            $classicI,
            (float) ($ce_target_L ?? 0.0),
            (float) ($ce_target_I ?? 0.0),
            0.0
        );
        $residual_risk = (float) $target['score_display'];
    }

    return [
        'inherent_risk' => (float) $inherent['score_display'],
        'current_risk' => $current_risk,
        'residual_risk' => $residual_risk,
        'current_risk_estimated' => $current_estimated,
        'residual_risk_estimated' => $residual_estimated,
        'preview_engine' => 'v2',
    ];
}

/**
 * Load V2 authoritative inputs from risk_scoring.
 *
 * @return array<string, mixed>|false
 */
function v2_load_scoring_inputs(int $internal_risk_id)
{
    if ($internal_risk_id <= 0 || !function_exists('db_open')) {
        return false;
    }

    if (!function_exists('ce_target_risk_column')) {
        require_once __DIR__ . '/ce_risk_scoring.php';
    }

    $extra = '';
    if (function_exists('field_exists_in_table')) {
        if (field_exists_in_table('de_current', 'risk_scoring')) {
            $extra .= ', rs.de_current, rs.de_target';
        }
        if (field_exists_in_table('manual_override_current', 'risk_scoring')) {
            $extra .= ', rs.manual_override_current';
        }
        if (field_exists_in_table('manual_override_target', 'risk_scoring')) {
            $extra .= ', rs.manual_override_target';
        }
        if (field_exists_in_table('ce_l_target', 'risk_scoring')) {
            $extra .= ', rs.ce_l_target, rs.ce_i_target, rs.ce_source, rs.ce_pipeline_version';
        }
        if (field_exists_in_table('target_ce_baseline_l', 'risk_scoring')) {
            $extra .= ', rs.target_ce_baseline_l, rs.target_ce_baseline_i';
        }
        if (field_exists_in_table('calculated_risk', 'risk_scoring')) {
            $extra .= ', rs.calculated_risk';
        }
        if (field_exists_in_table('current_risk', 'risk_scoring')) {
            $extra .= ', rs.current_risk';
        }
        if (function_exists('ce_target_risk_column')) {
            $target_col = ce_target_risk_column();
            if (field_exists_in_table($target_col, 'risk_scoring')) {
                $extra .= ', rs.' . $target_col;
            }
        }
        if (field_exists_in_table('risk_score_version_tag', 'risk_scoring')) {
            $extra .= ', rs.risk_score_version_tag, rs.risk_input_hash';
        }
        if (field_exists_in_table('risk_output_hash', 'risk_scoring')) {
            $extra .= ', rs.risk_output_hash';
        }
        if (field_exists_in_table('risk_score_payload', 'risk_scoring')) {
            $extra .= ', rs.risk_score_payload';
        }
    }

    $db = db_open();
    $stmt = $db->prepare("
        SELECT
            rs.CLASSIC_likelihood,
            rs.CLASSIC_impact,
            rs.current_likelihood,
            rs.current_impact,
            rs.target_likelihood,
            rs.target_impact
            {$extra}
        FROM risk_scoring rs
        WHERE rs.id = :id
        LIMIT 1
    ");
    $stmt->bindValue(':id', $internal_risk_id, PDO::PARAM_INT);
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    db_close($db);

    return $row ?: false;
}

/**
 * Load controls for V2 — effectiveness_* per axis only.
 *
 * @return array{current: array<int, array<string, mixed>>, planned: array<int, array<string, mixed>>}
 */
function v2_load_controls(int $internal_risk_id): array
{
    $empty = ['current' => [], 'planned' => []];

    if ($internal_risk_id <= 0
        || !function_exists('table_exists')
        || !table_exists('risk_control_effectiveness')) {
        return $empty;
    }

    $db = db_open();
    $select = 'control_id, effectiveness_likelihood, effectiveness_impact, status';
    if (function_exists('field_exists_in_table') && field_exists_in_table('ce_confidence', 'risk_control_effectiveness')) {
        $select .= ', ce_confidence';
    }
    $stmt = $db->prepare("
        SELECT {$select}
        FROM risk_control_effectiveness
        WHERE risk_id = :risk_id
          AND control_id IS NOT NULL
          AND control_id > 0
        ORDER BY id ASC
    ");
    $stmt->bindValue(':risk_id', $internal_risk_id, PDO::PARAM_INT);
    $stmt->execute();
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    db_close($db);

    foreach ($rows as $row) {
        $status = isset($row['status']) ? (string) $row['status'] : 'current';
        if ($status === 'planned') {
            $empty['planned'][] = $row;
        } else {
            $empty['current'][] = $row;
        }
    }

    return $empty;
}

/**
 * Apply read-only simulation overrides to authoritative inputs + controls.
 *
 * This function is intentionally side-effect free: it does not read/write DB and does not touch cache.
 *
 * Supported override shapes (all optional):
 * - direct_exposure: {current?: float, target?: float}  (fractions 0..1)
 * - de_current / de_target: float                      (fractions 0..1)
 * - controls: {current?: list<row>, planned?: list<row>} where each row supports:
 *     control_id (int>0), effectiveness_likelihood (0..1), effectiveness_impact (0..1), ce_confidence (0..1 optional)
 * - control_effectiveness: {current?: {L?: float, I?: float}, target?: {L?: float, I?: float}}
 *     (convenience aggregate override; represented as a single synthetic control per leg)
 *
 * @param array<string, mixed> $row
 * @param array{current: array<int, array<string, mixed>>, planned: array<int, array<string, mixed>>} $controls
 * @param array<string, mixed> $overrides
 * @return array{row: array<string, mixed>, controls: array{current: array<int, array<string, mixed>>, planned: array<int, array<string, mixed>>}, warnings: array<int, string>}
 */
function v2_simulation_apply_overrides(array $row, array $controls, array $overrides, int $display_risk_id = 0): array
{
    $warnings = [];

    $norm01 = static function ($value, string $label) use (&$warnings): float {
        if (!is_numeric($value)) {
            throw new InvalidArgumentException("Override {$label} must be numeric.");
        }
        $f = (float) $value;
        if ($f < 0.0 || $f > 1.0) {
            throw new InvalidArgumentException("Override {$label} must be within [0, 1].");
        }
        return $f;
    };

    $normalize_control_row = static function (array $c, string $leg, int $idx) use ($norm01): array {
        $out = [
            'control_id' => (int) ($c['control_id'] ?? 0),
            'effectiveness_likelihood' => $norm01($c['effectiveness_likelihood'] ?? 0.0, "controls.{$leg}[{$idx}].effectiveness_likelihood"),
            'effectiveness_impact' => $norm01($c['effectiveness_impact'] ?? 0.0, "controls.{$leg}[{$idx}].effectiveness_impact"),
            'status' => $leg === 'planned' ? 'planned' : 'current',
        ];
        if (array_key_exists('ce_confidence', $c)) {
            $out['ce_confidence'] = $norm01($c['ce_confidence'], "controls.{$leg}[{$idx}].ce_confidence");
        }
        if ($out['control_id'] <= 0) {
            throw new InvalidArgumentException("controls.{$leg}[{$idx}].control_id must be > 0.");
        }
        return $out;
    };

    // Direct exposure overrides.
    if (isset($overrides['direct_exposure']) && is_array($overrides['direct_exposure'])) {
        if (array_key_exists('current', $overrides['direct_exposure'])) {
            $row['de_current'] = $norm01($overrides['direct_exposure']['current'], 'direct_exposure.current');
        }
        if (array_key_exists('target', $overrides['direct_exposure'])) {
            $row['de_target'] = $norm01($overrides['direct_exposure']['target'], 'direct_exposure.target');
        }
    }
    if (array_key_exists('de_current', $overrides)) {
        $row['de_current'] = $norm01($overrides['de_current'], 'de_current');
    }
    if (array_key_exists('de_target', $overrides)) {
        $row['de_target'] = $norm01($overrides['de_target'], 'de_target');
    }

    // Controls override (full replacement).
    if (isset($overrides['controls']) && is_array($overrides['controls'])) {
        if (isset($overrides['controls']['current']) && is_array($overrides['controls']['current'])) {
            $next = [];
            foreach ($overrides['controls']['current'] as $idx => $c) {
                if (!is_array($c)) {
                    throw new InvalidArgumentException("controls.current[{$idx}] must be an object.");
                }
                $next[] = $normalize_control_row($c, 'current', (int) $idx);
            }
            $controls['current'] = $next;
        }
        if (isset($overrides['controls']['planned']) && is_array($overrides['controls']['planned'])) {
            $next = [];
            foreach ($overrides['controls']['planned'] as $idx => $c) {
                if (!is_array($c)) {
                    throw new InvalidArgumentException("controls.planned[{$idx}] must be an object.");
                }
                $next[] = $normalize_control_row($c, 'planned', (int) $idx);
            }
            $controls['planned'] = $next;
        }
    }

    // Aggregate CE convenience override as a single synthetic control (uses the same aggregation logic).
    if (isset($overrides['control_effectiveness']) && is_array($overrides['control_effectiveness'])) {
        foreach (['current' => 'current', 'target' => 'planned'] as $from => $to_leg) {
            if (!isset($overrides['control_effectiveness'][$from]) || !is_array($overrides['control_effectiveness'][$from])) {
                continue;
            }
            $ce = $overrides['control_effectiveness'][$from];
            $L = array_key_exists('L', $ce) ? $norm01($ce['L'], "control_effectiveness.{$from}.L") : null;
            $I = array_key_exists('I', $ce) ? $norm01($ce['I'], "control_effectiveness.{$from}.I") : null;
            if ($L === null && $I === null) {
                continue;
            }
            $controls[$to_leg] = [[
                'control_id' => 999999, // synthetic; must be >0 for v2_aggregate_ce()
                'effectiveness_likelihood' => (float) ($L ?? 0.0),
                'effectiveness_impact' => (float) ($I ?? 0.0),
                'ce_confidence' => 1.0,
                'status' => $to_leg === 'planned' ? 'planned' : 'current',
            ]];
            $warnings[] = "control_effectiveness.{$from} replaced controls.{$to_leg} with synthetic aggregate.";
        }
    }

    // Deterministic ordering (defensive; aggregation is order-independent, but payload/debug is nicer).
    $sort = static function (array &$arr): void {
        usort($arr, static function ($a, $b): int {
            $ai = (int) (($a['control_id'] ?? 0));
            $bi = (int) (($b['control_id'] ?? 0));
            if ($ai === $bi) {
                return strcmp((string)($a['status'] ?? ''), (string)($b['status'] ?? ''));
            }
            return $ai <=> $bi;
        });
    };
    if (isset($controls['current']) && is_array($controls['current'])) {
        $sort($controls['current']);
    }
    if (isset($controls['planned']) && is_array($controls['planned'])) {
        $sort($controls['planned']);
    }

    // Optional: stamp a trace hint for DE normalization logging context.
    if ($display_risk_id > 0) {
        $row['__simulation_display_id'] = $display_risk_id;
    }

    return ['row' => $row, 'controls' => $controls, 'warnings' => $warnings];
}

/**
 * @param array<string, mixed> $scores
 * @param array<string, mixed> $row
 * @return array<string, mixed>
 */
function v2_apply_manual_overrides(array $scores, array $row): array
{
    if (!function_exists('ce_scores_apply_manual_current_override')) {
        require_once __DIR__ . '/ce_risk_scoring.php';
    }

    $scores = ce_scores_apply_manual_current_override($scores, $row);
    $scores = ce_scores_apply_manual_target_override($scores, $row);

    if (!empty($row['manual_override_current'])) {
        $scores['policy']['manual_override_current'] = true;
    }
    if (!empty($row['manual_override_target'])) {
        $scores['policy']['manual_override_target'] = true;
    }

    return $scores;
}

/**
 * Build V2 SSOT scores package from authoritative inputs (always recomputes legs).
 *
 * @param array<string, mixed> $row
 * @param array{current: array<int, array<string, mixed>>, planned: array<int, array<string, mixed>>} $controls
 * @return array<string, mixed>
 */
function v2_build_scores_package(int $internal, int $display_id, array $row, array $controls): array
{
    if (array_key_exists('__test_compute_counter', $GLOBALS)) {
        $GLOBALS['__test_compute_counter'] = (int) ($GLOBALS['__test_compute_counter'] ?? 0) + 1;
    }

    $classicL = v2_clamp_classic((int) ($row['CLASSIC_likelihood'] ?? 1));
    $classicI = v2_clamp_classic((int) ($row['CLASSIC_impact'] ?? 1));
    $de_current = v2_normalize_de((float) ($row['de_current'] ?? 0.0), $display_id, 'load_inputs:de_current');
    $de_target = v2_normalize_de((float) ($row['de_target'] ?? 0.0), $display_id, 'load_inputs:de_target');

    $current_controls = $controls['current'];
    $planned_controls = $controls['planned'];
    if (!function_exists('ce_target_baseline_filter_controls')) {
        require_once __DIR__ . '/ce_target_baseline.php';
    }
    $planned_controls = ce_target_baseline_filter_controls($planned_controls);

    if (!function_exists('compute_ce_pipeline_stages')) {
        require_once __DIR__ . '/ce_pipeline.php';
    }
    $ce_stages = compute_ce_pipeline_stages($current_controls, $planned_controls);
    $ce_stages = ce_target_baseline_apply_to_stages(
        $ce_stages,
        array_merge($row, ['id' => $internal]),
        $current_controls,
        $planned_controls
    );
    $ce_L_current = (float) $ce_stages['CE_L_current'];
    $ce_I_current = (float) $ce_stages['CE_I_current'];
    $target_ce = ce_compute_target_ce_from_controls($planned_controls);
    $planned_count = (int) $target_ce['planned_count'];

    if (!function_exists('ce_resolve_target_ce_for_scoring')) {
        require_once __DIR__ . '/ce_manual_target_to_ce.php';
    }
    $resolved_tgt = ce_resolve_target_ce_for_scoring($row, $ce_stages, $planned_count);
    $ce_L_target = (float) $resolved_tgt['CE_L_target'];
    $ce_I_target = (float) $resolved_tgt['CE_I_target'];
    $target_ce['CE_L_target'] = $ce_L_target;
    $target_ce['CE_I_target'] = $ce_I_target;
    $target_ce['explanation'] = $ce_stages['target']['explanation'];
    $target_ce['source'] = (string) $resolved_tgt['source'];

    $inherent = v2_compute_inherent_leg($classicL, $classicI);
    $current = v2_compute_current_leg($classicL, $classicI, $ce_L_current, $ce_I_current, $de_current);

    if ($planned_count === 0 && $resolved_tgt['source'] === 'mirrors_current_no_planned') {
        // Phase 3/4: no planned controls and no migrated Target CE → Target mirrors Current.
        $target = $current;
        $target['source'] = 'v2_target_mirrors_current_no_planned';
        $target['CE_L'] = $ce_L_current;
        $target['CE_I'] = $ce_I_current;
        $target['CE_L_target'] = $ce_L_current;
        $target['CE_I_target'] = $ce_I_current;
    } elseif ($resolved_tgt['source'] === CE_TARGET_BASELINE_SOURCE) {
        $target = v2_compute_target_leg($classicL, $classicI, $ce_L_target, $ce_I_target, 0.0);
        $target['source'] = 'v2_target_baseline_ce';
    } else {
        $target = v2_compute_target_leg($classicL, $classicI, $ce_L_target, $ce_I_target, 0.0);
        if ($resolved_tgt['source'] === CE_MANUAL_TARGET_SOURCE_MIGRATED) {
            $target['source'] = 'v2_target_migrated_manual_ce';
        }
    }

    ce_target_ce_audit_log($display_id, array_merge($target_ce, [
        'CE_L_target' => $ce_L_target,
        'CE_I_target' => $ce_I_target,
    ]));

    $scores = [
        'engine' => 'v2',
        'risk_id' => $display_id,
        'internal_id' => $internal,
        'display_id' => $display_id,
        'calculation_version' => RISK_CALCULATION_VERSION_V2,
        'calculation_method' => function_exists('risk_get_calculation_method')
            ? risk_get_calculation_method($internal)
            : 'CE_BASED',
        'inherent' => $inherent,
        'current' => $current,
        'target' => $target,
        'ce' => [
            'current' => [
                'L' => $ce_L_current,
                'I' => $ce_I_current,
                'control_count' => count($current_controls),
            ],
            'target' => [
                'L' => $ce_L_target,
                'I' => $ce_I_target,
                'control_count' => $planned_count,
                'total' => (float) ($target_ce['CE_target_total'] ?? 0),
                'source' => (string) ($target_ce['source'] ?? 'planned_controls_only'),
            ],
        ],
        'CE_L_target' => $ce_L_target,
        'CE_I_target' => $ce_I_target,
        'target_likelihood' => (int) ($target['L'] ?? 0),
        'target_impact' => (int) ($target['I'] ?? 0),
        'target_risk' => (float) ($target['score_display'] ?? $target['score'] ?? 0),
        'de' => [
            'current' => $de_current,
            // Retained for input fingerprint / storage; must not affect Target CE computation.
            'target' => $de_target,
        ],
        'controls' => [
            'current_count' => count($current_controls),
            'planned_count' => $planned_count,
            'current_db_count' => count($current_controls),
            'planned_db_count' => count($planned_controls),
        ],
        'policy' => [
            'manual_override_current' => !empty($row['manual_override_current']),
            'manual_override_target' => !empty($row['manual_override_target']),
            'degradation_allowed' => true,
            'import_locked' => false,
            'using_stored_li' => false,
            'target_ce_model' => 'phase4_pipeline_future_state_current_union_planned',
            'target_ce_source' => (string) ($resolved_tgt['source'] ?? 'planned_controls'),
            'ce_pipeline_version' => CE_PIPELINE_VERSION,
            'ce_pipeline_mode' => CE_PIPELINE_MODE,
            'aggregation_method' => CE_PIPELINE_AGGREGATION,
            'uses_de' => false,
            // Deprecated aliases — prefer CE_L_target / CE_I_target.
            'deprecated_fields' => ['target_likelihood', 'target_impact'],
        ],
        'ce_pipeline' => $ce_stages,
        'CE_L_current' => $ce_L_current,
        'CE_I_current' => $ce_I_current,
        'CE_L_target' => $ce_L_target,
        'CE_I_target' => $ce_I_target,
        'inputs' => [
            'authoritative' => true,
            'from_cache' => false,
        ],
        'audit' => [
            'CE_current_L' => $ce_L_current,
            'CE_current_I' => $ce_I_current,
            'CE_target_L' => $ce_L_target,
            'CE_target_I' => $ce_I_target,
            'CE_L_target' => $ce_L_target,
            'CE_I_target' => $ce_I_target,
            'DE_current' => $de_current,
            'DE_target' => $de_target,
            'target_ce_source' => (string) ($target_ce['source'] ?? 'planned_controls_only'),
        ],
    ];

    $baseline_meta = (array) ($ce_stages['meta'] ?? []);
    if (($baseline_meta['target_ce_model'] ?? '') === 'phase5_baseline_multiplicative') {
        $scores['target_baseline'] = [
            'CE_L' => (float) ($baseline_meta['target_ce_baseline_L'] ?? 0),
            'CE_I' => (float) ($baseline_meta['target_ce_baseline_I'] ?? 0),
            'CE_planned_real_L' => (float) ($baseline_meta['target_ce_planned_real_L'] ?? 0),
            'CE_planned_real_I' => (float) ($baseline_meta['target_ce_planned_real_I'] ?? 0),
            'CE_L_total' => $ce_L_target,
            'CE_I_total' => $ce_I_target,
        ];
        $scores['policy']['target_ce_model'] = 'phase5_baseline_multiplicative';
        $scores['policy']['target_ce_source'] = CE_TARGET_BASELINE_SOURCE;
        $scores['audit']['CE_baseline_L'] = (float) ($baseline_meta['target_ce_baseline_L'] ?? 0);
        $scores['audit']['CE_baseline_I'] = (float) ($baseline_meta['target_ce_baseline_I'] ?? 0);
        $scores['audit']['CE_planned_real_L'] = (float) ($baseline_meta['target_ce_planned_real_L'] ?? 0);
        $scores['audit']['CE_planned_real_I'] = (float) ($baseline_meta['target_ce_planned_real_I'] ?? 0);
        $scores['audit']['target_ce_source'] = CE_TARGET_BASELINE_SOURCE;
    }

    $scores = v2_apply_manual_overrides($scores, $row);

    if (function_exists('ce_pipeline_guard_scores')) {
        $scores = ce_pipeline_guard_scores($scores);
    }

    return v2_attach_score_explain_if_enabled(v2_maybe_attach_debug_trace($scores));
}

/**
 * Attempt true cache hit: return persisted payload when input hash matches.
 *
 * @param array<string, mixed> $row risk_scoring inputs row (must include hashes/payload columns)
 * @param array{current: array<int, array<string, mixed>>, planned: array<int, array<string, mixed>>} $controls
 * @return array<string, mixed>|false
 */
function v2_try_load_cached_scores(int $internal, int $display_id, array $row, array $controls)
{
    if (empty($row['risk_score_payload']) || !is_string($row['risk_score_payload'])) {
        if (!empty($GLOBALS['__test_cache_trace'])) {
            $GLOBALS['__test_cache_trace'] = 'no_payload';
        }
        return false;
    }
    if (empty($row['risk_input_hash']) || empty($row['risk_score_version_tag']) || (string) $row['risk_score_version_tag'] !== 'v2') {
        if (!empty($GLOBALS['__test_cache_trace'])) {
            $GLOBALS['__test_cache_trace'] = 'missing_meta';
        }
        return false;
    }

    // Rebuild input fingerprint without running scoring legs.
    $classicL = v2_clamp_classic((int) ($row['CLASSIC_likelihood'] ?? 1));
    $classicI = v2_clamp_classic((int) ($row['CLASSIC_impact'] ?? 1));
    $de_current = v2_normalize_de((float) ($row['de_current'] ?? 0.0), $display_id, 'cache_hit:de_current');
    $de_target = v2_normalize_de((float) ($row['de_target'] ?? 0.0), $display_id, 'cache_hit:de_target');

    $ce_L_current = v2_aggregate_ce($controls['current'], 'likelihood');
    $ce_I_current = v2_aggregate_ce($controls['current'], 'impact');
    $ce_L_target = v2_aggregate_ce($controls['planned'], 'likelihood');
    $ce_I_target = v2_aggregate_ce($controls['planned'], 'impact');

    // Match v2_build_input_fingerprint() exactly using a minimal scores payload (no scoring compute).
    $minimal_scores = [
        'engine' => 'v2',
        'inherent' => ['L' => $classicL, 'I' => $classicI],
        'ce' => [
            'current' => ['L' => $ce_L_current, 'I' => $ce_I_current],
            'target' => ['L' => $ce_L_target, 'I' => $ce_I_target],
        ],
        'de' => ['current' => $de_current, 'target' => $de_target],
    ];
    $expected_input = function_exists('v2_build_input_fingerprint')
        ? v2_build_input_fingerprint($minimal_scores)
        : '';

    if ($expected_input === '' || !hash_equals(strtolower((string) $expected_input), strtolower((string) $row['risk_input_hash']))) {
        if (!empty($GLOBALS['__test_cache_trace'])) {
            $GLOBALS['__test_cache_trace'] = 'input_hash_mismatch';
            $GLOBALS['__test_cache_expected_input'] = $expected_input;
            $GLOBALS['__test_cache_stored_input'] = (string) ($row['risk_input_hash'] ?? '');
        }
        return false;
    }

    $decoded = json_decode((string) $row['risk_score_payload'], true);
    if (!is_array($decoded) || ($decoded['engine'] ?? '') !== 'v2') {
        if (!empty($GLOBALS['__test_cache_trace'])) {
            $GLOBALS['__test_cache_trace'] = 'payload_decode_failed';
        }
        return false;
    }

    // Basic sanity: ensure ids match the request.
    $decoded['internal_id'] = $internal;
    $decoded['display_id'] = $display_id;
    $decoded['risk_id'] = $display_id;

    $decoded['inputs'] = array_merge((array) ($decoded['inputs'] ?? []), [
        'authoritative' => true,
        'cache_hit' => true,
    ]);
    // Explicit booleans for callers/tests.
    $decoded['inputs']['from_cache'] = true;
    $decoded['inputs']['cache_hit'] = true;
    $decoded['policy'] = array_merge((array) ($decoded['policy'] ?? []), [
        'from_cache' => true,
        'cache_hit' => true,
    ]);

    // Drift detection using stored output hash (no recompute).
    if (!empty($row['risk_output_hash']) && function_exists('v2_build_score_fingerprint')) {
        $cached_out = v2_build_score_fingerprint($decoded);
        if (!hash_equals(strtolower((string) $row['risk_output_hash']), strtolower((string) $cached_out))) {
            if (function_exists('log_event')) {
                log_event('ENGINE_DRIFT_DETECTED', [
                    'risk_id' => $display_id,
                    'reason' => 'payload_output_hash_mismatch',
                ]);
            }
        }
    }

    return $decoded;
}

/**
 * V2 SSOT — inherent / current / target scores.
 *
 * @param int|string $risk_id
 * @return array<string, mixed>|false
 */
function get_risk_scores_v2($risk_id, bool $internal_id = false)
{
    if (!function_exists('get_internal_risk_id')) {
        require_once __DIR__ . '/ce_risk_scoring.php';
    }

    $internal = $internal_id ? (int) $risk_id : get_internal_risk_id($risk_id);
    $display_id = $internal_id ? get_display_risk_id($internal) : (int) $risk_id;
    $display_id = risk_normalize_to_display_id($display_id);

    if ($internal <= 0) {
        return false;
    }

    $row = v2_load_scoring_inputs($internal);
    if ($row === false) {
        return false;
    }

    $controls = v2_load_controls($internal);

    // True cache hit path: return payload when input hash matches (no scoring compute).
    $cached = v2_try_load_cached_scores($internal, $display_id, $row, $controls);
    if (is_array($cached)) {
        return $cached;
    }

    $scores = v2_build_scores_package($internal, $display_id, $row, $controls);

    return risk_score_cache_after_compute($internal, $display_id, $row, $scores);
}

/**
 * Excel-aligned step trace from a V2 scores package (read-only; no business logic).
 *
 * @param array<string, mixed> $scores get_risk_scores_v2() payload
 * @return array<string, mixed>
 */
function v2_build_score_trace(array $scores): array
{
    $inherent = (array) ($scores['inherent'] ?? []);
    $current = (array) ($scores['current'] ?? []);
    $target = (array) ($scores['target'] ?? []);
    $ce = (array) ($scores['ce'] ?? []);
    $de = (array) ($scores['de'] ?? []);
    $ce_current = (array) ($ce['current'] ?? []);
    $ce_target = (array) ($ce['target'] ?? []);

    $i0 = (float) ($inherent['continuous_I'] ?? ($inherent['I'] ?? 0));

    $l_cur_cont = (float) ($current['continuous_L'] ?? 0);
    $i_cur_cont = (float) ($current['continuous_I'] ?? 0);
    $ce_i_cur = (float) ($ce_current['I'] ?? $current['CE_I'] ?? 0);
    $de_cur = (float) ($de['current'] ?? $current['DE'] ?? 0);
    $i_cur_after_ce = $i0 * (1.0 - v2_clamp_fraction($ce_i_cur));
    $i_cur_after_de = $i_cur_after_ce * (1.0 - v2_normalize_de($de_cur, 0, 'trace:current'));
    $score_cur_pre_de = v2_leg_display_score(v2_finalize_leg($l_cur_cont, $i_cur_after_ce));

    $l_tgt_cont = (float) ($target['continuous_L'] ?? 0);
    $i0_for_tgt = (float) ($inherent['continuous_I'] ?? ($inherent['I'] ?? $i0));
    $l0_for_tgt = (float) ($inherent['continuous_L'] ?? ($inherent['L'] ?? 0));
    $ce_l_tgt = (float) ($ce_target['L'] ?? $target['CE_L'] ?? $scores['CE_L_target'] ?? 0);
    $ce_i_tgt = (float) ($ce_target['I'] ?? $target['CE_I'] ?? $scores['CE_I_target'] ?? 0);
    // Phase 3: Target Impact from I₀ × (1 − CE_I_target). DE must not participate.
    $i_tgt_after_ce = $i0_for_tgt * (1.0 - v2_clamp_fraction($ce_i_tgt));
    $i_tgt_after_de = $i_tgt_after_ce; // DE intentionally unused for target
    $score_tgt_pre_de = v2_leg_display_score(v2_finalize_leg(
        $l0_for_tgt * (1.0 - v2_clamp_fraction($ce_l_tgt)),
        $i_tgt_after_ce
    ));

    return [
        'engine' => 'v2',
        'ce_aggregate_mode' => 'multiplicative',
        'inherent' => [
            'L0' => (int) ($inherent['L'] ?? 0),
            'I0' => (int) ($inherent['I'] ?? 0),
            'continuous_L' => (float) ($inherent['continuous_L'] ?? $inherent['L'] ?? 0),
            'continuous_I' => (float) ($inherent['continuous_I'] ?? $inherent['I'] ?? 0),
            'score' => (float) ($inherent['score_display'] ?? $inherent['score'] ?? 0),
        ],
        'current' => [
            'CE_L' => (float) ($ce_current['L'] ?? $current['CE_L'] ?? 0),
            'CE_I' => (float) ($ce_current['I'] ?? $current['CE_I'] ?? 0),
            'DE' => (float) ($de['current'] ?? $current['DE'] ?? 0),
            'impact' => [
                'inherent' => $i0,
                'after_ce' => $i_cur_after_ce,
                'after_de' => $i_cur_after_de,
            ],
            'score_trace' => [
                'pre_de' => $score_cur_pre_de,
                'final' => (float) ($current['score_display'] ?? $current['score'] ?? 0),
            ],
            'continuous_L' => (float) ($current['continuous_L'] ?? 0),
            'continuous_I' => (float) ($current['continuous_I'] ?? 0),
            'L_snapped' => (int) ($current['L'] ?? 0),
            'I_snapped' => (int) ($current['I'] ?? 0),
            'score' => (float) ($current['score_display'] ?? $current['score'] ?? 0),
            'source' => (string) ($current['source'] ?? ''),
        ],
        'target' => [
            'sequential_from' => 'inherent',
            'model' => 'phase3_planned_oce_only',
            'CE_L' => $ce_l_tgt,
            'CE_I' => $ce_i_tgt,
            'CE_L_target' => $ce_l_tgt,
            'CE_I_target' => $ce_i_tgt,
            'DE' => 0.0,
            'impact' => [
                'inherent' => $i0_for_tgt,
                'after_ce' => $i_tgt_after_ce,
                'after_de' => $i_tgt_after_de,
            ],
            'score_trace' => [
                'pre_de' => $score_tgt_pre_de,
                'final' => (float) ($target['score_display'] ?? $target['score'] ?? 0),
            ],
            'continuous_L' => (float) ($target['continuous_L'] ?? 0),
            'continuous_I' => (float) ($target['continuous_I'] ?? 0),
            'L_snapped' => (int) ($target['L'] ?? 0),
            'I_snapped' => (int) ($target['I'] ?? 0),
            'score' => (float) ($target['score_display'] ?? $target['score'] ?? 0),
            'source' => (string) ($target['source'] ?? ''),
        ],
    ];
}

/**
 * Attach debug_trace when SSOT debug mode is on (API ?debug=1, POST ssot_debug=1, or RISK_SSOT_DEBUG).
 *
 * @param array<string, mixed> $scores
 * @return array<string, mixed>
 */
function v2_maybe_attach_debug_trace(array $scores): array
{
    if (($scores['engine'] ?? '') !== 'v2') {
        return $scores;
    }

    if (!function_exists('risk_calculation_ssot_debug_enabled')) {
        require_once __DIR__ . '/risk_calculation.php';
    }

    if (!risk_calculation_ssot_debug_enabled()) {
        return $scores;
    }

    $scores['debug_trace'] = v2_build_score_trace($scores);

    return $scores;
}

/**
 * Attach user-facing score_explain trace for UI explain panels when enabled.
 *
 * @param array<string, mixed> $scores
 * @return array<string, mixed>
 */
function v2_attach_score_explain_if_enabled(array $scores): array
{
    if (($scores['engine'] ?? '') !== 'v2') {
        return $scores;
    }

    if (!function_exists('risk_scoring_explain_enabled')) {
        require_once __DIR__ . '/risk_scoring_router.php';
    }

    if (!risk_scoring_explain_enabled()) {
        return $scores;
    }

    $scores['score_explain'] = v2_build_score_trace($scores);

    return $scores;
}

/**
 * Persist V2 SSOT scores to risk_scoring mirrors and risks cache.
 *
 * @param array<string, mixed>|null $scores Pre-computed SSOT payload (avoids re-entry)
 * @param string|null $input_hash Pre-computed input fingerprint
 */
function persist_risk_scores_v2(int $risk_id, ?array $scores = null, ?string $input_hash = null): bool
{
    if (!function_exists('get_internal_risk_id')) {
        require_once __DIR__ . '/ce_risk_scoring.php';
    }

    $display_id = (int) $risk_id;
    $display_id = risk_normalize_to_display_id($display_id);
    $internal_pre = get_internal_risk_id($display_id);

    if ($scores === null) {
        $GLOBALS['risk_score_cache_skip_lazy_persist'] = true;
        $row = $internal_pre > 0 ? v2_load_scoring_inputs($internal_pre) : false;
        if ($row === false) {
            unset($GLOBALS['risk_score_cache_skip_lazy_persist']);

            return false;
        }
        $controls = v2_load_controls($internal_pre);
        $scores = v2_build_scores_package($internal_pre, $display_id, $row, $controls);
        unset($GLOBALS['risk_score_cache_skip_lazy_persist']);
    }

    if ($scores === false || ($scores['engine'] ?? '') !== 'v2') {
        return false;
    }

    if (!function_exists('risk_calculation_persist_from_ssot')) {
        require_once __DIR__ . '/risk_calculation.php';
    }

    if (!function_exists('ce_manual_target_override_is_effective')) {
        require_once __DIR__ . '/ce_manual_target_to_ce.php';
    }
    $manual_override_target = ce_manual_target_override_is_effective([
        'manual_override_target' => !empty($scores['policy']['manual_override_target']),
    ]);
    $manual_override_current = !empty($scores['policy']['manual_override_current']);

    $allows_ce_target_persist = true;
    if ($internal_pre > 0 && function_exists('risk_treatment_allows_ce_target_persist')) {
        require_once __DIR__ . '/risk_treatment_strategy.php';
        $allows_ce_target_persist = risk_treatment_allows_ce_target_persist($internal_pre);
    }

    $internal = (int) $scores['internal_id'];
    $target_col = ce_target_risk_column();

    $current_raw = v2_leg_display_score((array) $scores['current']);
    $target_raw = v2_leg_display_score((array) $scores['target']);
    $inherent_raw = v2_leg_display_score((array) $scores['inherent']);

    $db = db_open();

    $sets = [
        'calculated_risk = :calculated_risk',
        'current_risk = :current_risk',
    ];
    $params = [
        ':calculated_risk' => $inherent_raw,
        ':current_risk' => $current_raw,
        ':id' => $internal,
    ];

    // Atomic cache metadata write: scores + fingerprint + version tag in the same UPDATE.
    if ($input_hash === null) {
        $input_hash = v2_build_input_fingerprint($scores);
    }
    $output_hash = v2_build_score_fingerprint($scores);
    if (function_exists('field_exists_in_table') && field_exists_in_table('risk_input_hash', 'risk_scoring')) {
        $sets[] = 'risk_input_hash = :risk_input_hash';
        $params[':risk_input_hash'] = strtolower((string) $input_hash);
    }
    if (function_exists('field_exists_in_table') && field_exists_in_table('risk_score_version_tag', 'risk_scoring')) {
        $sets[] = 'risk_score_version_tag = :risk_score_version_tag';
        $params[':risk_score_version_tag'] = 'v2';
    }
    if (function_exists('field_exists_in_table') && field_exists_in_table('risk_output_hash', 'risk_scoring')) {
        $sets[] = 'risk_output_hash = :risk_output_hash';
        $params[':risk_output_hash'] = strtolower((string) $output_hash);
    }
    if (function_exists('field_exists_in_table') && field_exists_in_table('risk_score_payload', 'risk_scoring')) {
        $payload_json = json_encode($scores, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
        if (!is_string($payload_json)) {
            $payload_json = null;
        }
        $sets[] = 'risk_score_payload = :risk_score_payload';
        $params[':risk_score_payload'] = $payload_json;
    }

    if ($allows_ce_target_persist) {
        $sets[] = "{$target_col} = :target_risk";
        $params[':target_risk'] = $target_raw;
        if ($target_col !== 'residual_risk_new' && field_exists_in_table('residual_risk_new', 'risk_scoring')) {
            $sets[] = 'residual_risk_new = :residual_risk_new';
            $params[':residual_risk_new'] = $target_raw;
        }
    }

    if (!$manual_override_current && field_exists_in_table('current_likelihood', 'risk_scoring')) {
        $sets[] = 'current_likelihood = :current_likelihood';
        $sets[] = 'current_impact = :current_impact';
        $params[':current_likelihood'] = (int) $scores['current']['L'];
        $params[':current_impact'] = (int) $scores['current']['I'];
    }

    if (!$manual_override_target && $allows_ce_target_persist && field_exists_in_table('target_likelihood', 'risk_scoring')) {
        $sets[] = 'target_likelihood = :target_likelihood';
        $sets[] = 'target_impact = :target_impact';
        $params[':target_likelihood'] = (int) $scores['target']['L'];
        $params[':target_impact'] = (int) $scores['target']['I'];
    }

    $sql = 'UPDATE risk_scoring SET ' . implode(', ', $sets) . ' WHERE id = :id';
    $stmt = $db->prepare($sql);
    foreach ($params as $key => $value) {
        $stmt->bindValue($key, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
    }
    $ok = $stmt->execute();
    db_close($db);

    if ($ok && function_exists('add_current_risk_scoring_history')) {
        add_current_risk_scoring_history($internal, $current_raw);
    }
    if ($ok && !$manual_override_target && $allows_ce_target_persist && function_exists('add_target_risk_scoring_history')) {
        add_target_risk_scoring_history($internal, $target_raw);
    }

    if ($ok && function_exists('risk_calculation_persist_risks_score_cache')) {
        risk_calculation_persist_risks_score_cache($internal, $scores);
    }

    // Metadata is written atomically above; keep legacy helper as a no-op fallback.

    return (bool) $ok;
}

/**
 * Save risk-level direct exposure (impact axis). Fractions 0–1 or percent 0–100.
 */
function v2_save_direct_exposure(int $internal_risk_id, ?float $de_current = null, ?float $de_target = null): bool
{
    if ($internal_risk_id <= 0
        || !function_exists('field_exists_in_table')
        || !field_exists_in_table('de_current', 'risk_scoring')) {
        return false;
    }

    $normalize = static function (?float $value, int $display_id, string $context): ?float {
        if ($value === null) {
            return null;
        }
        $v = $value > 1.0 ? $value / 100.0 : $value;

        $v = v2_normalize_de((float) $v, $display_id, $context);

        return round($v, 4);
    };

    $display_id = risk_get_display_id((int) $internal_risk_id);
    $de_current = $normalize($de_current, $display_id, 'save_direct_exposure:de_current');
    $de_target = $normalize($de_target, $display_id, 'save_direct_exposure:de_target');

    $sets = [];
    $params = [':id' => $internal_risk_id];
    if ($de_current !== null) {
        $sets[] = 'de_current = :de_current';
        $params[':de_current'] = $de_current;
    }
    if ($de_target !== null) {
        $sets[] = 'de_target = :de_target';
        $params[':de_target'] = $de_target;
    }
    if ($sets === []) {
        return false;
    }

    $db = db_open();
    $stmt = $db->prepare('UPDATE risk_scoring SET ' . implode(', ', $sets) . ' WHERE id = :id');
    foreach ($params as $key => $value) {
        $stmt->bindValue($key, $value);
    }
    $ok = $stmt->execute();
    db_close($db);

    if ($ok && function_exists('risk_calculation_refresh_after_de_update')) {
        require_once __DIR__ . '/risk_calculation.php';
        if (risk_scoring_is_v2($internal_risk_id)) {
            if (!function_exists('persist_risk_scores_v2')) {
                // already in this file
            }
            persist_risk_scores_v2(risk_get_display_id((int) $internal_risk_id));
        } else {
            risk_calculation_refresh_after_de_update(risk_get_display_id((int) $internal_risk_id));
        }
    }

    return (bool) $ok;
}

/**
 * Mark a risk as V2 and optionally persist scores.
 */
function v2_set_risk_calculation_version(int $internal_risk_id, bool $use_v2 = true, bool $persist = true): bool
{
    if ($internal_risk_id <= 0
        || !field_exists_in_table('risk_calculation_version', 'risks')) {
        return false;
    }

    $version = $use_v2 ? RISK_CALCULATION_VERSION_V2 : RISK_CALCULATION_VERSION_V1;
    $db = db_open();
    $stmt = $db->prepare('UPDATE risks SET risk_calculation_version = :v WHERE id = :id');
    $stmt->bindValue(':v', $version);
    $stmt->bindValue(':id', $internal_risk_id, PDO::PARAM_INT);
    $ok = $stmt->execute();
    db_close($db);

    if ($ok) {
        if (!function_exists('risk_score_cache_clear_meta')) {
            require_once __DIR__ . '/risk_score_cache.php';
        }
        risk_score_cache_clear_meta($internal_risk_id);
        if ($persist && function_exists('persist_risk_scores_from_ce')) {
            persist_risk_scores_from_ce(risk_get_display_id((int) $internal_risk_id));
        }
    }

    return (bool) $ok;
}
