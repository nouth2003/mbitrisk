<?php

declare(strict_types=1);

require_once __DIR__ . '/ce_control_enhancement.php';

/**
 * POST preview global control upgrade impact.
 */
function api_preview_control_enhancement()
{
    global $lang, $escaper;

    $control_id = (int) get_param('POST', 'control_id', 0);
    $risk_id = (int) get_param('POST', 'id', 0);
    $ce_l = (float) get_param('POST', 'ce_l_percent', get_param('POST', 'new_ce_l', 0));
    $ce_i = (float) get_param('POST', 'ce_i_percent', get_param('POST', 'new_ce_i', 0));

    if ($control_id <= 0) {
        return json_response(400, $escaper->escapeHtml($lang['InvalidParameters'] ?? 'Invalid parameters.'), []);
    }

    if ($risk_id > 0 && function_exists('api_guard_risk_mitigation_tab')) {
        api_guard_risk_mitigation_tab($risk_id);
    }

    $internal = $risk_id > 0 && function_exists('get_internal_risk_id')
        ? get_internal_risk_id($risk_id)
        : 0;

    $preview = ce_enhancement_preview_global($control_id, $ce_l, $ce_i, $internal > 0 ? $internal : null);

    return json_response(200, '', ['preview' => $preview]);
}

/**
 * POST submit global upgrade request (pending approval).
 */
function api_submit_control_upgrade_request()
{
    global $lang, $escaper;

    $control_id = (int) get_param('POST', 'control_id', 0);
    $risk_id = (int) get_param('POST', 'id', 0);
    $ce_l = (float) get_param('POST', 'ce_l_percent', 0);
    $ce_i = (float) get_param('POST', 'ce_i_percent', 0);

    if ($control_id <= 0 || $risk_id <= 0) {
        return json_response(400, $escaper->escapeHtml($lang['InvalidParameters'] ?? 'Invalid parameters.'), []);
    }

    if (!function_exists('api_guard_risk_mitigation_tab')) {
        require_once __DIR__ . '/api_rbac_guards.php';
    }
    api_guard_risk_mitigation_tab($risk_id);

    $uid = (int) ($_SESSION['uid'] ?? 0);
    $internal = get_internal_risk_id($risk_id);
    $result = ce_enhancement_submit_global_request($control_id, $ce_l, $ce_i, $uid, $internal);

    if (empty($result['ok'])) {
        $msg = (string) ($result['message'] ?? ($lang['SaveFailed'] ?? 'Save failed.'));
        set_alert(true, 'bad', $msg);

        return json_response(400, get_alert(true), $result);
    }

    set_alert(true, 'good', (string) ($result['message'] ?? ''));
    return json_response(200, get_alert(true), $result);
}

/**
 * POST approve global upgrade request.
 */
function api_approve_control_upgrade_request()
{
    global $lang, $escaper;

    $request_id = (int) get_param('POST', 'request_id', 0);
    if ($request_id <= 0) {
        return json_response(400, $escaper->escapeHtml($lang['InvalidParameters'] ?? 'Invalid parameters.'), []);
    }

    $uid = (int) ($_SESSION['uid'] ?? 0);
    $result = ce_enhancement_approve_request($request_id, $uid);

    if (empty($result['ok'])) {
        $msg = $lang['NoPermission'] ?? 'Permission denied.';
        if (($result['error'] ?? '') === 'not_pending') {
            $msg = $lang['ControlUpgradeNotPending'] ?? 'Request is not pending.';
        }
        set_alert(true, 'bad', $msg);

        return json_response(403, get_alert(true), $result);
    }

    set_alert(true, 'good', (string) ($result['message'] ?? ''));
    return json_response(200, get_alert(true), $result);
}

/**
 * POST reject global upgrade request.
 */
function api_reject_control_upgrade_request()
{
    global $lang, $escaper;

    $request_id = (int) get_param('POST', 'request_id', 0);
    $reason = trim((string) get_param('POST', 'reason', ''));

    if ($request_id <= 0) {
        return json_response(400, $escaper->escapeHtml($lang['InvalidParameters'] ?? 'Invalid parameters.'), []);
    }

    $uid = (int) ($_SESSION['uid'] ?? 0);
    $result = ce_enhancement_reject_request($request_id, $uid, $reason);

    if (empty($result['ok'])) {
        set_alert(true, 'bad', $lang['NoPermission'] ?? 'Permission denied.');

        return json_response(403, get_alert(true), $result);
    }

    set_alert(true, 'good', (string) ($result['message'] ?? ''));
    return json_response(200, get_alert(true), $result);
}
