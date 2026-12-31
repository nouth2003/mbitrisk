<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

require_once __DIR__ . '/ce_risk_simulation.php';

/**
 * GET/POST /api/simulate-risk — P6 decision intelligence + optional CE override.
 */
function api_v2_simulate_risk()
{
    global $lang, $escaper;

    $display_id = (int) get_param('GET', 'risk_id', 0);
    $body = [];
    if ($display_id <= 0) {
        $body = json_decode(file_get_contents('php://input') ?: '{}', true) ?: [];
        $display_id = (int) ($body['risk_id'] ?? get_param('POST', 'risk_id', 0));
    }
    if ($display_id <= 0) {
        return json_response(400, $escaper->escapeHtml($lang['YouNeedToSpecifyAnIdParameter'] ?? 'risk_id required'), []);
    }

    api_guard_risk_mitigation_tab($display_id);

    if (!function_exists('get_risk_scores')) {
        require_once __DIR__ . '/ce_risk_scoring.php';
    }

    $scores = get_risk_scores($display_id);
    if ($scores === false) {
        return json_response(400, 'Invalid risk.', []);
    }

    if ($body === []) {
        $body = json_decode(file_get_contents('php://input') ?: '{}', true) ?: [];
    }

    $ce_l = isset($body['CE_L']) ? (float) $body['CE_L'] : (isset($body['ce_l']) ? (float) $body['ce_l'] : null);
    $ce_i = isset($body['CE_I']) ? (float) $body['CE_I'] : (isset($body['ce_i']) ? (float) $body['ce_i'] : null);
    if ($ce_l !== null && $ce_l > 1.0) {
        $ce_l /= 100.0;
    }
    if ($ce_i !== null && $ce_i > 1.0) {
        $ce_i /= 100.0;
    }

    $live = ($ce_l !== null || $ce_i !== null)
        ? ce_risk_simulate_request($scores, $ce_l, $ce_i)
        : null;

    return json_response(200, get_alert(true), [
        'risk_id' => $display_id,
        'decision_intelligence' => (array) ($scores['decision_intelligence'] ?? []),
        'ai_explain' => (array) ($scores['ai_explain'] ?? []),
        'live_simulation' => $live,
    ]);
}
