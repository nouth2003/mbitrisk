<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * VRM vendor risks: numeric score = impact × likelihood on 1–5 × 1–5 raw scale (1–25).
 */

if (!function_exists('calculateRisk')) {
    require_once dirname(__DIR__, 2) . '/includes/risk_calculation.php';
}

if (!function_exists('normalize_risk_score')) {

    /** @param int|float|string|null $risk_value Raw product impact×likelihood (typically 1–25). */
    function normalize_risk_score($risk_value): float
    {
        if ($risk_value === null || $risk_value === '') {
            return 0.0;
        }
        if (!is_numeric($risk_value)) {
            return 0.0;
        }

        $raw = round((float) $risk_value, 2);

        return $raw;
    }
}

if (!function_exists('vrm_vendor_risk_enum_to_level')) {

    /** Maps vendor_risk_items / vendor_risk_templates enum labels to 1–5. */
    function vrm_vendor_risk_enum_to_level($label): int
    {
        static $map = [
            'Very Low' => 1,
            'Low' => 2,
            'Medium' => 3,
            'High' => 4,
            'Very High' => 5,
        ];
        if ($label === null || $label === '') {
            return 0;
        }

        return (int) ($map[(string) $label] ?? 0);
    }
}

if (!function_exists('vrm_normalized_risk_from_vendor_enums')) {

    function vrm_normalized_risk_from_vendor_enums($impactLabel, $likelihoodLabel): float
    {
        $i = vrm_vendor_risk_enum_to_level($impactLabel);
        $l = vrm_vendor_risk_enum_to_level($likelihoodLabel);
        if ($i <= 0 || $l <= 0) {
            return 0.0;
        }

        return normalize_risk_score(calculateRisk($l, $i));
    }
}

if (!function_exists('vrm_augment_vendor_risk_item_row_scores')) {

    /** Adds inherent/current/residual *_risk_score keys for API consumers (1–25 scale). */
    function vrm_augment_vendor_risk_item_row_scores(array &$row): void
    {
        $row['inherent_risk_score'] = vrm_normalized_risk_from_vendor_enums($row['inherent_impact'] ?? null, $row['inherent_likelihood'] ?? null);
        $row['current_risk_score'] = vrm_normalized_risk_from_vendor_enums($row['current_impact'] ?? null, $row['current_likelihood'] ?? null);
        $row['residual_risk_score'] = vrm_normalized_risk_from_vendor_enums($row['residual_impact'] ?? null, $row['residual_likelihood'] ?? null);
    }
}

if (!function_exists('vrm_score25_to_five_level_label')) {

    /**
     * Map raw 1–25 score to localized 5-level label (Rất thấp … Rất cao).
     */
    function vrm_score25_to_five_level_label($score): string
    {
        $n = normalize_risk_score($score);
        if ($n <= 0) {
            return '';
        }

        if ($n <= 1) {
            $levelNum = 1;
        } elseif ($n <= 4) {
            $levelNum = 2;
        } elseif ($n <= 9) {
            $levelNum = 3;
        } elseif ($n <= 16) {
            $levelNum = 4;
        } else {
            $levelNum = 5;
        }

        static $enumLabels = [
            1 => 'Very Low',
            2 => 'Low',
            3 => 'Medium',
            4 => 'High',
            5 => 'Very High',
        ];

        if (!function_exists('vrm_normative_level_display')) {
            require_once realpath(__DIR__ . '/vrm_lang.php');
        }
        $display = vrm_normative_level_display($enumLabels[$levelNum] ?? '');
        if ($display !== null && $display !== '') {
            return $display;
        }

        static $normKeys = [
            1 => 'NormLevelRatThap',
            2 => 'NormLevelThap',
            3 => 'NormLevelTrungBinh',
            4 => 'NormLevelCao',
            5 => 'NormLevelRatCao',
        ];
        if (function_exists('vrm_lang')) {
            return vrm_lang($normKeys[$levelNum] ?? '', $enumLabels[$levelNum] ?? '');
        }

        return $enumLabels[$levelNum] ?? '';
    }
}
