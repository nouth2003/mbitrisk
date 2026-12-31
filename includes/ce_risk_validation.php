<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

/**
 * P4 — Target risk integrity validation and non-degradation enforcement.
 */

/**
 * True when aggregate target CE strictly improves on at least one axis.
 */
function ce_risk_ce_axes_improved(
    float $ce_current_l,
    float $ce_current_i,
    float $ce_target_l,
    float $ce_target_i,
    float $epsilon = 1e-9
): bool {
    return $ce_target_l > $ce_current_l + $epsilon || $ce_target_i > $ce_current_i + $epsilon;
}

/**
 * @return array{valid: bool, warnings: array<int, string>, improved: bool, ce_target_L: float, ce_target_I: float}
 */
function ce_risk_validate_target_integrity(
    array $current_leg,
    array $target_leg,
    float $ce_current_l,
    float $ce_current_i,
    bool $allow_degradation,
    bool $manual_target = false
): array {
    $warnings = [];
    $ce_target_l = (float) ($target_leg['CE_total_L'] ?? $target_leg['CE_L'] ?? $target_leg['ce_likelihood'] ?? 0);
    $ce_target_i = (float) ($target_leg['CE_total_I'] ?? $target_leg['CE_I'] ?? $target_leg['ce_impact'] ?? 0);
    $current_score = (float) ($current_leg['score_display'] ?? $current_leg['score'] ?? 0);
    $target_score = (float) ($target_leg['score_display'] ?? $target_leg['score'] ?? 0);

    if ($manual_target) {
        return [
            'valid' => true,
            'warnings' => [],
            'improved' => true,
            'ce_target_L' => $ce_target_l,
            'ce_target_I' => $ce_target_i,
        ];
    }

    $improved = ce_risk_ce_axes_improved($ce_current_l, $ce_current_i, $ce_target_l, $ce_target_i);

    if (!$allow_degradation) {
        if ($ce_target_l + 1e-9 < $ce_current_l) {
            $warnings[] = 'CE_target_L below CE_current_L (non-degradation policy)';
        }
        if ($ce_target_i + 1e-9 < $ce_current_i) {
            $warnings[] = 'CE_target_I below CE_current_I (non-degradation policy)';
        }
    }

    if (!$improved && $target_score + 1e-9 < $current_score) {
        $warnings[] = 'Target risk lower than current without valid CE improvement';
    }

    if (!$improved && abs($target_score - $current_score) > 1e-9
        && $target_score > $current_score + 1e-9 && !$allow_degradation) {
        $warnings[] = 'Target risk higher than current without degradation policy';
    }

    return [
        'valid' => $warnings === [],
        'warnings' => $warnings,
        'improved' => $improved,
        'ce_target_L' => $ce_target_l,
        'ce_target_I' => $ce_target_i,
    ];
}

/**
 * Clamp target leg to satisfy P4 invariants (mutates nothing if already valid).
 *
 * @return array{target: array<string, mixed>, validation: array<string, mixed>, enforced: bool, enforcement?: string}
 */
function ce_risk_enforce_target_integrity(
    int $classic_l,
    int $classic_i,
    array $current_leg,
    array $target_leg,
    float $ce_current_l,
    float $ce_current_i,
    bool $allow_degradation,
    bool $manual_target = false
): array {
    if (!function_exists('ce_build_leg')) {
        require_once __DIR__ . '/ce_risk_scoring.php';
    }
    if (!function_exists('ce_attach_target_ce_metadata')) {
        require_once __DIR__ . '/ce_risk_scoring.php';
    }

    $validation = ce_risk_validate_target_integrity(
        $current_leg,
        $target_leg,
        $ce_current_l,
        $ce_current_i,
        $allow_degradation,
        $manual_target
    );

    if ($validation['valid'] || $manual_target) {
        return [
            'target' => $target_leg,
            'validation' => $validation,
            'enforced' => false,
        ];
    }

    $improved = (bool) $validation['improved'];
    $ce_target_l = (float) $validation['ce_target_L'];
    $ce_target_i = (float) $validation['ce_target_I'];

    if (!$allow_degradation) {
        $ce_target_l = max($ce_current_l, $ce_target_l);
        $ce_target_i = max($ce_current_i, $ce_target_i);
    }

    if (!$improved) {
        $floored = ce_build_leg($classic_l, $classic_i, $ce_current_l, $ce_current_i, true);
        $floored = ce_attach_target_ce_metadata(
            $floored,
            $ce_current_l,
            $ce_current_i,
            0.0,
            0.0,
            false
        );
        $floored['source'] = trim((string) ($target_leg['source'] ?? 'target') . '_integrity_floored');
        $floored['integrity_enforced'] = true;
        $floored['integrity_enforcement'] = 'floored_to_current_no_improvement';

        $validation['enforced'] = true;
        $validation['enforcement'] = 'floored_to_current_no_improvement';
        ce_risk_validation_log('target_integrity_floored', [
            'warnings' => $validation['warnings'],
            'current_score' => (float) ($current_leg['score'] ?? 0),
            'target_score_before' => (float) ($target_leg['score'] ?? 0),
        ]);

        return [
            'target' => $floored,
            'validation' => $validation,
            'enforced' => true,
            'enforcement' => 'floored_to_current_no_improvement',
        ];
    }

    $rebuilt = ce_build_leg($classic_l, $classic_i, $ce_target_l, $ce_target_i, true);
    $incr_l = max(-1.0, min(1.0, $ce_target_l - $ce_current_l));
    $incr_i = max(-1.0, min(1.0, $ce_target_i - $ce_current_i));
    $rebuilt = ce_attach_target_ce_metadata(
        $rebuilt,
        $ce_current_l,
        $ce_current_i,
        $incr_l,
        $incr_i,
        true
    );
    $rebuilt['source'] = trim((string) ($target_leg['source'] ?? 'target') . '_integrity_ce_clamped');
    $rebuilt['integrity_enforced'] = true;
    $rebuilt['integrity_enforcement'] = 'ce_clamped_non_degradation';

    $validation['enforced'] = true;
    $validation['enforcement'] = 'ce_clamped_non_degradation';
    ce_risk_validation_log('target_integrity_ce_clamped', ['warnings' => $validation['warnings']]);

    return [
        'target' => $rebuilt,
        'validation' => $validation,
        'enforced' => true,
        'enforcement' => 'ce_clamped_non_degradation',
    ];
}

/**
 * Whether current controls are locked (review-cycle approval).
 */
function ce_risk_current_controls_locked(int $internal_risk_id): bool
{
    if ($internal_risk_id <= 0) {
        return false;
    }
    if (!file_exists(realpath(__DIR__ . '/ce_risk_control_snapshot.php'))) {
        return false;
    }
    require_once realpath(__DIR__ . '/ce_risk_control_snapshot.php');

    return ce_risk_current_controls_mutation_blocked($internal_risk_id) !== null;
}

/**
 * Suppress validation error_log output during unit tests (P4-A exercises flooring intentionally).
 */
function ce_risk_validation_log_test_silent(?bool $silent): void
{
    if ($silent === null) {
        unset($GLOBALS['ce_risk_validation_log_silent']);

        return;
    }
    $GLOBALS['ce_risk_validation_log_silent'] = (bool) $silent;
}

function ce_risk_validation_log_enabled(): bool
{
    return empty($GLOBALS['ce_risk_validation_log_silent']);
}

/**
 * @param array<string, mixed> $context
 */
function ce_risk_validation_log(string $event, array $context = []): void
{
    if (!ce_risk_validation_log_enabled()) {
        return;
    }
    error_log('[CE_RISK_VALIDATION] ' . $event . ' ' . json_encode($context, JSON_UNESCAPED_UNICODE));
}
