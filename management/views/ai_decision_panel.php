<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

/**
 * Embedded AI decision panel for risk detail (Mitigation tab).
 *
 * @param int $risk_display_id
 * @param array<string, mixed>|false $scores
 */

if (!isset($risk_display_id) || (int) $risk_display_id <= 0) {
    return;
}

$panelUi = realpath(__DIR__ . '/../../includes/ce_ai/ce_risk_decision_panel_ui.php');
if ($panelUi === false) {
    return;
}

require_once $panelUi;

$panelScores = isset($scores) ? $scores : false;
ce_maybe_render_embedded_ai_decision_panel((int) $risk_display_id, $panelScores);
