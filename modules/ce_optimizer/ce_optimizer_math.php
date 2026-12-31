<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

/**
 * Phase 3 — Control Optimization Engine: mathematical primitives.
 *
 * Canonical model (Phase 2C):
 *   Residual factor per axis: P = Π(1 − CE_i)
 *   Aggregate CE: CE_total = 1 − P
 *   Residual L/I = snap(L₀ × P_L), snap(I₀ × P_I)
 *
 * Marginal risk contribution (efficient approximation):
 *   ΔR_i ≈ R × (CE_i / (1 − CE_i))   [single-axis, pre-snap]
 * Engine recompute is authoritative for scored ΔR.
 */

const CE_OPTIMIZER_EPS = 1e-9;

function ce_opt_math_clamp(float $v, float $lo = 0.0, float $hi = 1.0): float
{
    return max($lo, min($hi, $v));
}

/**
 * Per-control CE fraction on one axis (canonical Phase 2C reader).
 *
 * @param array<string, mixed> $row
 */
function ce_opt_math_control_ce(array $row, string $axis): float
{
    if (!function_exists('ce_row_control_effectiveness_likelihood')) {
        require_once dirname(__DIR__, 2) . '/includes/ce_likelihood_impact.php';
    }
    if ($axis === 'impact' || $axis === 'i') {
        return ce_opt_math_clamp(ce_row_control_effectiveness_impact($row));
    }

    return ce_opt_math_clamp(ce_row_control_effectiveness_likelihood($row));
}

/**
 * Product survival factor Π(1 − CE_i) for one axis.
 *
 * @param array<int, array<string, mixed>> $controls
 */
function ce_opt_math_product_factor(array $controls, string $axis): float
{
    $product = 1.0;
    foreach ($controls as $row) {
        if (!is_array($row)) {
            continue;
        }
        $cid = (int) ($row['control_id'] ?? 0);
        if ($cid <= 0) {
            continue;
        }
        $ce = ce_opt_math_control_ce($row, $axis);
        if ($ce <= CE_OPTIMIZER_EPS) {
            continue;
        }
        $product *= (1.0 - $ce);
    }

    return ce_opt_math_clamp($product, 0.0, 1.0);
}

/**
 * Aggregate CE for one axis: CE_total = 1 − Π(1 − CE_i).
 *
 * @param array<int, array<string, mixed>> $controls
 */
function ce_opt_math_aggregate_ce(array $controls, string $axis): float
{
    return ce_opt_math_clamp(1.0 - ce_opt_math_product_factor($controls, $axis));
}

/**
 * Combined L/I metric: 1 − (1−CE_L)(1−CE_I).
 *
 * @param array<int, array<string, mixed>> $controls
 */
function ce_opt_math_combined_ce(array $controls): float
{
    $el = ce_opt_math_aggregate_ce($controls, 'likelihood');
    $ei = ce_opt_math_aggregate_ce($controls, 'impact');

    return ce_opt_math_clamp(1.0 - (1.0 - $el) * (1.0 - $ei));
}

/**
 * Efficient marginal factor CE / (1 − CE). Returns 0 when CE ≈ 0.
 */
function ce_opt_math_marginal_factor(float $ce): float
{
    $ce = ce_opt_math_clamp($ce);
    if ($ce <= CE_OPTIMIZER_EPS) {
        return 0.0;
    }
    if ($ce >= 1.0 - CE_OPTIMIZER_EPS) {
        return INF;
    }

    return $ce / (1.0 - $ce);
}

/**
 * Efficient ΔR estimate: R × CE/(1−CE) for scalar CE on one axis.
 * Authoritative ΔR must come from engine recompute (ce_optimizer_core).
 */
function ce_opt_math_estimate_delta_r(float $risk_score, float $ce): float
{
    if ($risk_score <= CE_OPTIMIZER_EPS || $ce <= CE_OPTIMIZER_EPS) {
        return 0.0;
    }

    return $risk_score * ce_opt_math_marginal_factor($ce);
}

/**
 * ROI = ΔR / cost. Returns INF when cost ≈ 0 and ΔR > 0.
 * Delegates to includes/ce_delta_roi.php (SSOT).
 */
function ce_opt_math_roi(float $delta_r, float $cost): float
{
    if (!function_exists('ce_delta_roi')) {
        require_once dirname(__DIR__, 2) . '/includes/ce_delta_roi.php';
    }

    return ce_delta_roi($delta_r, $cost);
}

/**
 * Scalar CE for ranking (max of L/I axis CE).
 *
 * @param array<string, mixed> $row
 */
function ce_opt_math_scalar_ce(array $row): float
{
    return max(
        ce_opt_math_control_ce($row, 'likelihood'),
        ce_opt_math_control_ce($row, 'impact')
    );
}
