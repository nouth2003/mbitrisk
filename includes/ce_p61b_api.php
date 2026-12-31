<?php

declare(strict_types=1);

require_once __DIR__ . '/ce_risk_target_planning.php';

/**
 * POST /api/management/risk/previewTargetRisk — P6.1b live target preview.
 */
function api_preview_target_risk()
{
    global $lang, $escaper;

    $display_id = (int) get_param('GET', 'id', 0);
    if ($display_id <= 0) {
        $display_id = (int) get_param('POST', 'id', 0);
    }
    if ($display_id <= 0) {
        return json_response(400, $escaper->escapeHtml($lang['YouNeedToSpecifyAnIdParameter'] ?? 'id required'), []);
    }

    api_guard_risk_mitigation_tab($display_id);

    $body = $_POST;
    if ($body === [] || (!isset($body['ce_planned']) && !isset($body['CE_L']) && !isset($body['ce_l']))) {
        $raw = json_decode(file_get_contents('php://input') ?: '{}', true);
        if (is_array($raw)) {
            $body = $raw;
        }
    }

    $ce_planned = isset($body['ce_planned']) && is_array($body['ce_planned']) ? $body['ce_planned'] : null;
    $ce_l = isset($body['CE_L']) ? (float) $body['CE_L'] : (isset($body['ce_l']) ? (float) $body['ce_l'] : null);
    $ce_i = isset($body['CE_I']) ? (float) $body['CE_I'] : (isset($body['ce_i']) ? (float) $body['ce_i'] : null);
    if ($ce_l !== null && $ce_l > 1.0) {
        $ce_l /= 100.0;
    }
    if ($ce_i !== null && $ce_i > 1.0) {
        $ce_i /= 100.0;
    }

    $preview = ce_target_planning_preview($display_id, $ce_planned, $ce_l, $ce_i);
    if ($preview === false) {
        return json_response(400, 'Invalid risk.', []);
    }

    return json_response(200, get_alert(true), $preview);
}

/**
 * POST /api/management/risk/validateTargetRisk — P6.1b commit gate (dry-run).
 */
function api_validate_target_risk()
{
    global $lang, $escaper;

    $display_id = (int) get_param('GET', 'id', 0);
    if ($display_id <= 0) {
        $display_id = (int) get_param('POST', 'id', 0);
    }
    if ($display_id <= 0) {
        return json_response(400, $escaper->escapeHtml($lang['YouNeedToSpecifyAnIdParameter'] ?? 'id required'), []);
    }

    api_guard_risk_mitigation_tab($display_id);

    $target_post = [];
    if (isset($_POST['ce_planned']) && is_array($_POST['ce_planned'])) {
        $target_post['ce_planned'] = $_POST['ce_planned'];
    }

    $result = ce_target_planning_validate_commit($display_id, $target_post);

    return json_response(200, get_alert(true), $result);
}
