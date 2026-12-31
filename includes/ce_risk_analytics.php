<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

/**
 * @deprecated Use includes/ce_analysis.php
 */
require_once __DIR__ . '/ce_analysis.php';

/** @deprecated Use ce_simulate_scenarios() */
function simulate_ce_scenarios(int $risk_id, array $scenarios): array
{
    return ce_simulate_scenarios($risk_id, $scenarios);
}

/** @deprecated Use ce_rank_control_contribution() */
function rank_control_contribution(int $risk_id): array
{
    return ce_rank_control_contribution($risk_id);
}

/** @deprecated Use ce_analyze_sensitivity() */
function analyze_risk_sensitivity(int $risk_id, float $perturbation_fraction = 0.1)
{
    return ce_analyze_sensitivity($risk_id, $perturbation_fraction);
}

/** @deprecated Use ce_recompute_from_controls() */
function ce_compute_pipeline_scores(
    int $classic_likelihood,
    int $classic_impact,
    array $currentRows,
    array $plannedRows,
    ?float $override_ce_l_current = null,
    ?float $override_ce_i_current = null,
    ?float $override_ce_l_planned = null,
    ?float $override_ce_i_planned = null
): array {
    return ce_recompute_from_controls($classic_likelihood, $classic_impact, $currentRows, $plannedRows);
}
