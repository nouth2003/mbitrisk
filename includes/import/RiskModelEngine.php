<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * RiskModelEngine - DE (Direct Exposure) / CE (Control Effectiveness) import model
 *
 * Quantitative import model:
 *   - DE: inherent / direct exposure score (>= 0)
 *   - CE current / target: control effectiveness fractions (0–1)
 *   - Preview estimates (scalar DE × (1 − CE)) via computeRiskScores() only
 *   - Import persistence uses production CE engine (persist_risk_scores_from_ce)
 *
 * Legacy compatibility: likelihood × impact → DE when DE column is absent.
 *
 * @package SimpleRisk
 * @subpackage Import
 */

if (!defined('IN_SIMPLERISK')) {
    exit;
}

class RiskModelEngine {

    /** Legacy fields used only for backward-compatible DE derivation */
    const LEGACY_INHERENT_FIELDS = ['likelihood', 'impact'];

    /** Unified scalar CE level columns (Option 3 fallback for current side) */
    const LEGACY_CE_SCALAR_FIELDS = ['ce_level', 'ce_level_l', 'ce_level_i'];

    /**
     * Normalize a CE input (% , decimal 0–1, or qualitative text) to fraction 0–1.
     *
     * @param mixed $value Raw cell value
     * @return array{fraction: float|null, level: int|null, error: string|null}
     */
    public static function normalizeCe($value) {
        if ($value === null || $value === '') {
            return ['fraction' => null, 'level' => null, 'error' => null];
        }

        if (!function_exists('ce_scale_parse_input')) {
            require_once realpath(__DIR__ . '/../ce_scale.php');
        }

        $parsed = ce_scale_parse_input($value);

        return [
            'fraction' => isset($parsed['percent']) ? (float) $parsed['percent'] : null,
            'level' => $parsed['level'] ?? null,
            'error' => $parsed['error'] ?? null,
        ];
    }

    /**
     * Normalize DE (direct exposure / inherent score). Must be >= 0.
     *
     * @param mixed $value Raw cell value
     * @return float|null Normalized DE or null if empty/invalid
     */
    public static function normalizeDe($value) {
        if ($value === null || $value === '') {
            return null;
        }

        if (!is_numeric($value)) {
            return null;
        }

        $de = (float) $value;
        return $de >= 0 ? round($de, 4) : null;
    }

    /**
     * Derive DE from legacy likelihood × impact when both are numeric.
     *
     * @param array $row Mapped or transformed row
     * @return float|null
     */
    public static function deriveDeFromLegacy(array $row) {
        $likelihood = self::resolveLegacyLevel($row, 'likelihood');
        $impact = self::resolveLegacyLevel($row, 'impact');

        if ($likelihood === null || $impact === null || $likelihood <= 0 || $impact <= 0) {
            return null;
        }

        return round($likelihood * $impact, 4);
    }

    /**
     * Resolve DE from explicit column or legacy L×I.
     *
     * @param array $row Row data
     * @return float|null
     */
    public static function resolveDe(array $row) {
        if (isset($row['de']) && $row['de'] !== '' && $row['de'] !== null) {
            $explicit = self::normalizeDe($row['de']);
            if ($explicit !== null) {
                return $explicit;
            }
        }

        if (isset($row['de_fraction']) && is_numeric($row['de_fraction'])) {
            return round(max(0.0, (float) $row['de_fraction']), 4);
        }

        // Common template column names
        foreach (['direct_exposure', 'inherent_risk', 'inherent risk'] as $alias) {
            if (isset($row[$alias]) && $row[$alias] !== '') {
                $explicit = self::normalizeDe($row[$alias]);
                if ($explicit !== null) {
                    return $explicit;
                }
            }
        }

        return self::deriveDeFromLegacy($row);
    }

    /**
     * Resolve CE current fraction from new or legacy columns.
     *
     * @param array $row Row data
     * @return array{fraction: float|null, level: int|null, error: string|null}
     */
    public static function resolveCeCurrent(array $row) {
        if (!function_exists('normalizeCeInput')) {
            require_once realpath(__DIR__ . '/../ce_likelihood_impact.php');
        }

        $normalized = normalizeCeInput($row)['current'];
        if ($normalized === null) {
            return ['fraction' => null, 'level' => null, 'error' => null];
        }

        $scalar = max((float) $normalized['ce_likelihood'], (float) $normalized['ce_impact']);

        return [
            'fraction' => $scalar,
            'level' => null,
            'error' => null,
            'ce_likelihood' => (float) $normalized['ce_likelihood'],
            'ce_impact' => (float) $normalized['ce_impact'],
            'source' => $normalized['source'],
        ];
    }

    /**
     * Resolve CE target fraction from new or legacy columns.
     *
     * @param array $row Row data
     * @return array{fraction: float|null, level: int|null, error: string|null}
     */
    public static function resolveCeTarget(array $row) {
        if (!function_exists('normalizeCeInput')) {
            require_once realpath(__DIR__ . '/../ce_likelihood_impact.php');
        }

        $normalized = normalizeCeInput($row)['target'];
        if ($normalized === null) {
            return ['fraction' => null, 'level' => null, 'error' => null];
        }

        $scalar = max((float) $normalized['ce_likelihood'], (float) $normalized['ce_impact']);

        return [
            'fraction' => $scalar,
            'level' => null,
            'error' => null,
            'ce_likelihood' => (float) $normalized['ce_likelihood'],
            'ce_impact' => (float) $normalized['ce_impact'],
            'source' => $normalized['source'],
        ];
    }

    /**
     * Preview-only scalar estimates (NOT used for import persistence).
     *
     * Production import uses persist_risk_scores_from_ce() after writing control rows.
     *
     * @param float $de Direct exposure (>= 0)
     * @param float|null $ce_current CE current fraction 0–1
     * @param float|null $ce_target CE target fraction 0–1
     * @return array{de: float, ce_current: float|null, ce_target: float|null, current_risk: float|null, residual_risk: float|null}
     */
    public static function computeRiskScores($de, $ce_current = null, $ce_target = null, array $options = []) {
        if (function_exists('risk_scoring_v2_globally_enabled') && risk_scoring_v2_globally_enabled()) {
            return self::computeRiskScoresV2Preview($de, $ce_current, $ce_target, $options);
        }

        $de = max(0.0, (float) $de);
        $current_risk = null;
        $residual_risk = null;
        $current_estimated = false;
        $residual_estimated = false;

        [$l0, $i0] = self::decomposeDeToClassicLegs($de);

        $current_ce_l = isset($options['ce_current_l']) ? (float) $options['ce_current_l'] : null;
        $current_ce_i = isset($options['ce_current_i']) ? (float) $options['ce_current_i'] : null;
        $target_ce_l = isset($options['ce_target_l']) ? (float) $options['ce_target_l'] : null;
        $target_ce_i = isset($options['ce_target_i']) ? (float) $options['ce_target_i'] : null;
        $current_source = $options['current_source'] ?? 'scalar';
        $target_source = $options['target_source'] ?? 'scalar';

        if ($ce_current !== null) {
            $current_estimated = true;
            if ($current_source === 'decomposed' || ($current_ce_l !== null && $current_ce_i !== null)) {
                $cl = max(0.0, min(1.0, (float) ($current_ce_l ?? $ce_current)));
                $ci = max(0.0, min(1.0, (float) ($current_ce_i ?? $ce_current)));
                $leg = self::previewLegFromCe($l0, $i0, $cl, $ci);
                $current_risk = $leg['score'];
            } else {
                $current_risk = round($de * (1.0 - max(0.0, min(1.0, (float) $ce_current))), 4);
            }
        }

        if ($ce_target !== null) {
            $residual_estimated = true;
            if ($target_source === 'decomposed' || ($target_ce_l !== null && $target_ce_i !== null)) {
                $tl = max(0.0, min(1.0, (float) ($target_ce_l ?? $ce_target)));
                $ti = max(0.0, min(1.0, (float) ($target_ce_i ?? $ce_target)));
                $leg = self::previewLegFromCe($l0, $i0, $tl, $ti);
                $residual_risk = $leg['score'];
            } else {
                $residual_risk = round($de * (1.0 - max(0.0, min(1.0, (float) $ce_target))), 4);
            }
        }

        return [
            'de' => $de,
            'ce_current' => $ce_current,
            'ce_target' => $ce_target,
            'current_risk' => $current_risk,
            'residual_risk' => $residual_risk,
            'current_risk_estimated' => $current_estimated,
            'residual_risk_estimated' => $residual_estimated,
        ];
    }

    /**
     * V2 import preview — mirrors get_risk_scores_v2() leg math (preview only, not persisted).
     *
     * @return array{de: float, ce_current: float|null, ce_target: float|null, current_risk: float|null, residual_risk: float|null, current_risk_estimated: bool, residual_risk_estimated: bool, preview_engine: string}
     */
    public static function computeRiskScoresV2Preview($de, $ce_current = null, $ce_target = null, array $options = []) {
        if (!function_exists('v2_preview_scores_from_legs')) {
            require_once realpath(__DIR__ . '/../ce_risk_scoring_v2.php');
        }

        $row = [
            'de' => $de,
            'likelihood' => $options['likelihood'] ?? null,
            'impact' => $options['impact'] ?? null,
            'de_current' => $options['de_current'] ?? null,
            'de_target' => $options['de_target'] ?? null,
        ];
        [$l0, $i0] = self::resolveClassicLegsFromRow($row);

        $ce_current_l = isset($options['ce_current_l']) ? (float) $options['ce_current_l'] : null;
        $ce_current_i = isset($options['ce_current_i']) ? (float) $options['ce_current_i'] : null;
        $ce_target_l = isset($options['ce_target_l']) ? (float) $options['ce_target_l'] : null;
        $ce_target_i = isset($options['ce_target_i']) ? (float) $options['ce_target_i'] : null;

        if ($ce_current !== null) {
            $fraction = max(0.0, min(1.0, (float) $ce_current));
            if ($ce_current_l === null) {
                $ce_current_l = $fraction;
            }
            if ($ce_current_i === null) {
                $ce_current_i = $fraction;
            }
        }
        if ($ce_target !== null) {
            $fraction = max(0.0, min(1.0, (float) $ce_target));
            if ($ce_target_l === null) {
                $ce_target_l = $fraction;
            }
            if ($ce_target_i === null) {
                $ce_target_i = $fraction;
            }
        }

        $de_current = isset($options['de_current']) && is_numeric($options['de_current'])
            ? max(0.0, min(1.0, (float) $options['de_current']))
            : 0.0;
        $de_target = isset($options['de_target']) && is_numeric($options['de_target'])
            ? max(0.0, min(1.0, (float) $options['de_target']))
            : 0.0;

        $preview = v2_preview_scores_from_legs(
            $l0,
            $i0,
            $ce_current_l,
            $ce_current_i,
            $ce_target_l,
            $ce_target_i,
            $de_current,
            $de_target
        );

        return [
            'de' => max(0.0, (float) $de),
            'ce_current' => $ce_current,
            'ce_target' => $ce_target,
            'inherent_risk' => $preview['inherent_risk'],
            'current_risk' => $preview['current_risk'],
            'residual_risk' => $preview['residual_risk'],
            'current_risk_estimated' => $preview['current_risk_estimated'],
            'residual_risk_estimated' => $preview['residual_risk_estimated'],
            'preview_engine' => 'v2',
        ];
    }

    /**
     * Preview-only L/I decomposition (mirrors production ce_build_leg when available).
     *
     * @return array{score: float}
     */
    private static function previewLegFromCe(int $l0, int $i0, float $ce_l, float $ce_i): array
    {
        if (function_exists('ce_build_leg')) {
            $leg = ce_build_leg($l0, $i0, $ce_l, $ce_i, true);

            return ['score' => round((float) $leg['score'], 4)];
        }

        $l = max(1.0, $l0 * (1.0 - $ce_l));
        $i = max(1.0, $i0 * (1.0 - $ce_i));

        return ['score' => round($l * $i, 4)];
    }

    /**
     * Transform and enrich a row with normalized Direct Exposure / OCE and preview risk scores.
     *
     * Preview scores use Option 2 CE (DE + OCE → CE) so they match runtime SSOT math.
     * Persist path still stores OCE only; CE is never written here.
     *
     * @param array $row Row data (by reference)
     * @param array $result Transform result with errors/warnings (by reference)
     */
    public static function enrichRow(array &$row, array &$result) {
        if (!function_exists('ce_import_apply_option2_input_layer')) {
            require_once realpath(__DIR__ . '/../ce_import_option2.php');
        }
        // Ensure OCE aliases + control DE are normalized even if caller skipped transformRow.
        $option2 = ce_import_apply_option2_input_layer($row);
        $row = $option2['row'];
        $row['import_ce_mode'] = $option2['mode'];
        foreach ($option2['warnings'] as $warning) {
            if (!in_array($warning, $result['warnings'], true)) {
                $result['warnings'][] = $warning;
            }
        }

        $de = self::resolveDe($row);
        if ($de !== null) {
            $row['de'] = $de;
        }

        if (!function_exists('normalizeCeInput')) {
            require_once realpath(__DIR__ . '/../ce_likelihood_impact.php');
        }
        $ce_norm = normalizeCeInput($row);

        // Stored / displayed fractions remain OCE (never overwrite with computed CE).
        $oce_current = self::resolveCeCurrent($row);
        if ($oce_current['error'] ?? null) {
            $result['warnings'][] = 'OCE current: ' . $oce_current['error'];
        }
        if ($oce_current['fraction'] !== null) {
            $row['ce_current'] = $oce_current['fraction'];
            $row['ce_el_fraction'] = $oce_current['ce_likelihood'] ?? $oce_current['fraction'];
            $row['ce_ei_fraction'] = $oce_current['ce_impact'] ?? $oce_current['fraction'];
        }
        if ($ce_norm['current'] !== null) {
            $row['ce_likelihood'] = $ce_norm['current']['ce_likelihood'];
            $row['ce_impact'] = $ce_norm['current']['ce_impact'];
        }

        $oce_target = self::resolveCeTarget($row);
        if ($oce_target['error'] ?? null) {
            $result['warnings'][] = 'OCE target: ' . $oce_target['error'];
        }
        if ($oce_target['fraction'] !== null) {
            $row['ce_target'] = $oce_target['fraction'];
        }
        if ($ce_norm['target'] !== null) {
            $row['ce_target_likelihood'] = $ce_norm['target']['ce_likelihood'];
            $row['ce_target_impact'] = $ce_norm['target']['ce_impact'];
        }

        // Preview CE = Option 2 engine (SSOT formula); used only for score estimate.
        $preview_current = ce_import_preview_computed_ce_current($row);
        $preview_target = ce_import_preview_computed_ce_target($row);
        if ($preview_current['ce_l'] !== null) {
            $row['preview_ce_likelihood'] = $preview_current['ce_l'];
            $row['preview_ce_impact'] = $preview_current['ce_i'];
            $row['preview_ce_current'] = max((float) $preview_current['ce_l'], (float) $preview_current['ce_i']);
        }
        if ($preview_target['ce_l'] !== null) {
            $row['preview_ce_target_likelihood'] = $preview_target['ce_l'];
            $row['preview_ce_target_impact'] = $preview_target['ce_i'];
            $row['preview_ce_target'] = max((float) $preview_target['ce_l'], (float) $preview_target['ce_i']);
        }

        if ($de !== null) {
            [$preview_l, $preview_i] = self::resolveClassicLegsFromRow($row);
            $scores = self::computeRiskScores(
                $de,
                $row['preview_ce_current'] ?? $oce_current['fraction'],
                $row['preview_ce_target'] ?? $oce_target['fraction'],
                [
                    'likelihood' => $preview_l,
                    'impact' => $preview_i,
                    'ce_current_l' => $preview_current['ce_l'] ?? ($ce_norm['current']['ce_likelihood'] ?? null),
                    'ce_current_i' => $preview_current['ce_i'] ?? ($ce_norm['current']['ce_impact'] ?? null),
                    'ce_target_l' => $preview_target['ce_l'] ?? ($ce_norm['target']['ce_likelihood'] ?? null),
                    'ce_target_i' => $preview_target['ce_i'] ?? ($ce_norm['target']['ce_impact'] ?? null),
                    'current_source' => ($preview_current['ce_l'] !== null) ? 'decomposed' : ($ce_norm['current']['source'] ?? 'scalar'),
                    'target_source' => ($preview_target['ce_l'] !== null) ? 'decomposed' : ($ce_norm['target']['source'] ?? 'scalar'),
                    'de_current' => $row['de_current'] ?? null,
                    'de_target' => $row['de_target'] ?? null,
                ]
            );
            $row['current_risk'] = $scores['current_risk'];
            $row['residual_risk'] = $scores['residual_risk'];
            $row['inherent_risk'] = $scores['inherent_risk'] ?? $de;
            $row['current_risk_estimated'] = !empty($scores['current_risk_estimated']);
            $row['residual_risk_estimated'] = !empty($scores['residual_risk_estimated']);
            $row['risk_score_preview_engine'] = $scores['preview_engine'] ?? 'v1';
        }

        if ($oce_current['fraction'] !== null
            && $oce_target['fraction'] !== null
            && $oce_target['fraction'] < $oce_current['fraction']) {
            $result['warnings'][] = sprintf(
                'OCE target (%.0f%%) is lower than OCE current (%.0f%%); residual risk may exceed current risk',
                $oce_target['fraction'] * 100,
                $oce_current['fraction'] * 100
            );
        }
    }

    /**
     * Validate DE/CE fields on a mapped row (before or after transform).
     *
     * @param array $row Row data
     * @return array{valid: bool, errors: array, warnings: array}
     */
    public static function validateRow(array $row) {
        $result = [
            'valid' => true,
            'errors' => [],
            'warnings' => [],
        ];

        if (isset($row['de']) && $row['de'] !== '' && $row['de'] !== null) {
            if (!is_numeric($row['de'])) {
                $result['valid'] = false;
                $result['errors'][] = "Field 'de' must be numeric";
            } else {
                $de = (float) $row['de'];
                if ($de < 0) {
                    $result['valid'] = false;
                    $result['errors'][] = "Field 'de' must be >= 0";
                }
            }
        }

        foreach ([
            'ce_current', 'ce_target', 'ce_likelihood', 'ce_impact',
            'ce_target_likelihood', 'ce_target_impact',
            'design_effectiveness', 'design_effectiveness_l', 'design_effectiveness_i',
            'ce_design_percent',
        ] as $field) {
            if (!isset($row[$field]) || $row[$field] === '' || $row[$field] === null) {
                continue;
            }

            if (is_numeric($row[$field])) {
                $fraction = (float) $row[$field];
                if ($fraction > 1.0 && $fraction <= 100.0) {
                    $fraction /= 100.0;
                }
                if ($fraction < 0 || $fraction > 1) {
                    $result['valid'] = false;
                    $result['errors'][] = "Field '{$field}' must be in range [0, 1] (or 0–100%)";
                }
                continue;
            }

            $normalized = self::normalizeCe($row[$field]);
            if ($normalized['error']) {
                $result['valid'] = false;
                $result['errors'][] = "Field '{$field}' has unrecognized value";
            } elseif ($normalized['fraction'] !== null
                && ($normalized['fraction'] < 0 || $normalized['fraction'] > 1)) {
                $result['valid'] = false;
                $result['errors'][] = "Field '{$field}' must be in range [0, 1]";
            }
        }

        $ce_current = self::resolveCeCurrent($row)['fraction'];
        $ce_target = self::resolveCeTarget($row)['fraction'];
        if ($ce_current !== null && $ce_target !== null && $ce_target < $ce_current) {
            $result['warnings'][] = 'OCE target is lower than OCE current';
        }

        if (!function_exists('ce_import_apply_option2_input_layer')) {
            require_once realpath(__DIR__ . '/../ce_import_option2.php');
        }
        $option2 = ce_import_apply_option2_input_layer($row);
        foreach ($option2['warnings'] as $warning) {
            $result['warnings'][] = $warning;
        }

        return $result;
    }

    /**
     * Decompose DE into classic 1–5 likelihood/impact legs for submit_risk_scoring().
     *
     * @param float $de Direct exposure score
     * @return array{0: int, 1: int} [likelihood, impact]
     */
    public static function decomposeDeToClassicLegs($de) {
        $de = max(0.0, (float) $de);
        if ($de <= 0) {
            return [1, 1];
        }

        $likelihood = max(1, min(5, (int) round(sqrt($de))));
        $impact = max(1, min(5, (int) round($de / max(1, $likelihood))));

        return [$likelihood, $impact];
    }

    /**
     * Resolve classic likelihood/impact for DB persistence.
     *
     * Prefer explicit import columns (likelihood/impact). DE decomposition is only a fallback
     * when legs are missing — it is lossy (e.g. L=4 I=3 and L=3 I=4 both yield DE=12).
     *
     * @param array $row Mapped or transformed import row
     * @return array{0: int, 1: int} [likelihood, impact]
     */
    public static function resolveClassicLegsFromRow(array $row) {
        $likelihood = self::resolveLegacyLevel($row, 'likelihood');
        $impact = self::resolveLegacyLevel($row, 'impact');

        if ($likelihood !== null && $impact !== null && $likelihood > 0 && $impact > 0) {
            return [(int) $likelihood, (int) $impact];
        }

        $de = self::resolveDe($row);
        if ($de !== null && $de > 0) {
            return self::decomposeDeToClassicLegs($de);
        }

        if ($likelihood !== null && $likelihood > 0) {
            return [(int) $likelihood, $impact !== null && $impact > 0 ? (int) $impact : 1];
        }
        if ($impact !== null && $impact > 0) {
            return [1, (int) $impact];
        }

        return [1, 1];
    }

    /**
     * Resolve inherent, current, and target classic legs for import persistence.
     *
     * @return array{
     *   inherent: array{0: int, 1: int},
     *   current: array{0: int, 1: int},
     *   target: array{0: int, 1: int}
     * }
     */
    public static function resolveImportedLegsBundle(array $row): array {
        [$inhL, $inhI] = self::resolveClassicLegsFromRow($row);

        $current = self::resolveLegPairFromRow($row, 'current_likelihood', 'current_impact', $inhL, $inhI, 'current');
        $target = self::resolveLegPairFromRow($row, 'target_likelihood', 'target_impact', $current[0], $current[1], 'target');

        return [
            'inherent' => [$inhL, $inhI],
            'current' => $current,
            'target' => $target,
        ];
    }

    /**
     * @return array{0: int, 1: int}
     */
    private static function resolveLegPairFromRow(
        array $row,
        string $likelihood_field,
        string $impact_field,
        int $fallback_l,
        int $fallback_i,
        string $context
    ): array {
        $l = self::resolveLegacyLevel($row, $likelihood_field);
        $i = self::resolveLegacyLevel($row, $impact_field);
        if ($l !== null && $i !== null && $l > 0 && $i > 0) {
            return [(int) $l, (int) $i];
        }

        if (!function_exists('normalizeCeInput')) {
            require_once realpath(__DIR__ . '/../ce_likelihood_impact.php');
        }
        if (!function_exists('ce_build_leg')) {
            require_once realpath(__DIR__ . '/../ce_risk_scoring.php');
        }

        $ce_norm = normalizeCeInput($row);
        $ce_slice = $context === 'target' ? ($ce_norm['target'] ?? null) : ($ce_norm['current'] ?? null);
        if ($ce_slice !== null) {
            $ce_l = (float) ($ce_slice['ce_likelihood'] ?? 0);
            $ce_i = (float) ($ce_slice['ce_impact'] ?? 0);
            $leg = ce_build_leg($fallback_l, $fallback_i, $ce_l, $ce_i, true);

            return [max(1, (int) ($leg['L'] ?? $fallback_l)), max(1, (int) ($leg['I'] ?? $fallback_i))];
        }

        $score_key = $context === 'target' ? 'residual_risk' : 'current_risk';
        if (!isset($row[$score_key]) && $context === 'target' && isset($row['target_risk'])) {
            $score_key = 'target_risk';
        }
        if (isset($row[$score_key]) && is_numeric($row[$score_key]) && (float) $row[$score_key] > 0) {
            return self::decomposeDeToClassicLegs((float) $row[$score_key]);
        }

        return [$fallback_l, $fallback_i];
    }

    /**
     * Format a preview cell value for DE/CE/risk columns.
     *
     * @param string $field Field name
     * @param mixed $value Value
     * @return string
     */
    public static function formatPreviewValue($field, $value, array $row = []) {
        if ($value === null || $value === '') {
            return '';
        }

        if (in_array($field, ['ce_current', 'ce_target', 'ce_likelihood', 'ce_impact', 'ce_target_likelihood', 'ce_target_impact'], true) && is_numeric($value)) {
            $fraction = (float) $value;
            if ($fraction <= 1.0) {
                $fraction *= 100.0;
            }

            return round($fraction, 1) . '%';
        }

        if (in_array($field, ['de', 'current_risk', 'residual_risk', 'inherent_risk'], true) && is_numeric($value)) {
            $display = (string) round((float) $value, 2);
            if ($field === 'residual_risk' && !empty($row['residual_risk_estimated'])) {
                $display .= ' (est.)';
            }
            if ($field === 'current_risk' && !empty($row['current_risk_estimated'])) {
                $display .= ' (est.)';
            }

            return $display;
        }

        return (string) $value;
    }

    /**
     * @param array $row Row data
     * @param string $field Field name
     * @return int|null
     */
    private static function resolveLegacyLevel(array $row, $field) {
        if (!isset($row[$field]) || $row[$field] === '' || $row[$field] === null) {
            return null;
        }

        if (is_numeric($row[$field])) {
            return (int) $row[$field];
        }

        if (class_exists('TransformationEngine') && method_exists('TransformationEngine', 'riskLevelToNumeric')) {
            return TransformationEngine::riskLevelToNumeric($row[$field]);
        }

        return null;
    }
}
