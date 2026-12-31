<?php

declare(strict_types=1);

require_once __DIR__ . '/control_proposal_engine.php';

/**
 * GET proposals for a risk.
 */
function api_list_control_proposals()
{
    $risk_id = (int) get_param('GET', 'id', get_param('GET', 'risk_id', 0));
    if ($risk_id <= 0) {
        global $escaper, $lang;
        return json_response(400, $escaper->escapeHtml($lang['InvalidParameters'] ?? 'Invalid parameters.'), []);
    }

    if (function_exists('api_guard_risk_mitigation_tab')) {
        api_guard_risk_mitigation_tab($risk_id);
    }

    $proposals = ce_proposal_list_for_risk($risk_id);

    return json_response(200, '', ['proposals' => $proposals]);
}

/**
 * POST create control proposal.
 */
function api_create_control_proposal()
{
    global $lang, $escaper;

    $risk_id = (int) get_param('POST', 'id', get_param('POST', 'risk_id', get_param('GET', 'id', 0)));
    if ($risk_id <= 0) {
        return json_response(400, $escaper->escapeHtml($lang['InvalidParameters'] ?? 'Invalid parameters.'), []);
    }

    if (!function_exists('api_guard_risk_mitigation_tab')) {
        require_once __DIR__ . '/api_rbac_guards.php';
    }
    api_guard_risk_mitigation_tab($risk_id);

    if (!ce_proposal_can_create()) {
        set_alert(true, 'bad', $lang['NoPermission'] ?? 'Permission denied.');
        return json_response(403, get_alert(true), []);
    }

    $uid = (int) ($_SESSION['uid'] ?? 0);
    $data = [
        'title' => get_param('POST', 'title', ''),
        'description' => get_param('POST', 'description', ''),
        'ce_likelihood' => get_param('POST', 'ce_l_percent', get_param('POST', 'ce_likelihood', 0)),
        'ce_impact' => get_param('POST', 'ce_i_percent', get_param('POST', 'ce_impact', 0)),
        'source' => get_param('POST', 'source', CE_PROPOSAL_SOURCE_MANUAL),
        'submit' => in_array(
            strtolower(trim((string) get_param('POST', 'submit', '0'))),
            ['1', 'true', 'on', 'yes'],
            true
        ),
        'reuse_outcome' => get_param('POST', 'reuse_outcome', ''),
    ];

    $result = ce_proposal_create($data, $uid, $risk_id);

    if (empty($result['ok'])) {
        $msg = implode(' ', (array) ($result['errors'] ?? [$result['error'] ?? ($lang['SaveFailed'] ?? 'Save failed.')]));
        set_alert(true, 'bad', $msg);
        return json_response(400, get_alert(true), $result);
    }

    set_alert(true, 'good', (string) ($result['message'] ?? ''));
    return json_response(200, get_alert(true), $result);
}

/**
 * POST submit proposal for review.
 */
function api_submit_control_proposal()
{
    global $lang, $escaper;

    $proposal_id = (int) get_param('POST', 'proposal_id', 0);
    $risk_id = (int) get_param('POST', 'id', get_param('POST', 'risk_id', 0));

    if ($proposal_id <= 0) {
        return json_response(400, $escaper->escapeHtml($lang['InvalidParameters'] ?? 'Invalid parameters.'), []);
    }

    if ($risk_id > 0 && function_exists('api_guard_risk_mitigation_tab')) {
        api_guard_risk_mitigation_tab($risk_id);
    }

    if (!ce_proposal_can_create()) {
        set_alert(true, 'bad', $lang['NoPermission'] ?? 'Permission denied.');
        return json_response(403, get_alert(true), []);
    }

    $uid = (int) ($_SESSION['uid'] ?? 0);
    $result = ce_proposal_submit($proposal_id, $uid);

    if (empty($result['ok'])) {
        set_alert(true, 'bad', $lang['SaveFailed'] ?? 'Save failed.');
        return json_response(400, get_alert(true), $result);
    }

    set_alert(true, 'good', (string) ($result['message'] ?? ''));
    return json_response(200, get_alert(true), $result);
}

/**
 * POST approve proposal.
 */
function api_approve_control_proposal()
{
    global $lang, $escaper;

    $proposal_id = (int) get_param('POST', 'proposal_id', 0);
    if ($proposal_id <= 0) {
        return json_response(400, $escaper->escapeHtml($lang['InvalidParameters'] ?? 'Invalid parameters.'), []);
    }

    $uid = (int) ($_SESSION['uid'] ?? 0);
    $result = ce_proposal_approve($proposal_id, $uid);

    if (empty($result['ok'])) {
        $msg = $lang['NoPermission'] ?? 'Permission denied.';
        if (($result['error'] ?? '') === 'invalid_status') {
            $msg = $lang['ControlProposalInvalidStatus'] ?? 'Proposal cannot be approved in its current status.';
        }
        set_alert(true, 'bad', $msg);
        return json_response(403, get_alert(true), $result);
    }

    set_alert(true, 'good', (string) ($result['message'] ?? ''));
    return json_response(200, get_alert(true), $result);
}

/**
 * POST reject proposal.
 */
function api_reject_control_proposal()
{
    global $lang, $escaper;

    $proposal_id = (int) get_param('POST', 'proposal_id', 0);
    $reason = trim((string) get_param('POST', 'reason', ''));

    if ($proposal_id <= 0) {
        return json_response(400, $escaper->escapeHtml($lang['InvalidParameters'] ?? 'Invalid parameters.'), []);
    }

    $uid = (int) ($_SESSION['uid'] ?? 0);
    $result = ce_proposal_reject($proposal_id, $uid, $reason);

    if (empty($result['ok'])) {
        set_alert(true, 'bad', $lang['NoPermission'] ?? 'Permission denied.');
        return json_response(403, get_alert(true), $result);
    }

    set_alert(true, 'good', (string) ($result['message'] ?? ''));
    return json_response(200, get_alert(true), $result);
}

/**
 * POST promote approved proposal to control library.
 */
function api_promote_control_proposal()
{
    global $lang, $escaper;

    $proposal_id = (int) get_param('POST', 'proposal_id', 0);
    if ($proposal_id <= 0) {
        return json_response(400, $escaper->escapeHtml($lang['InvalidParameters'] ?? 'Invalid parameters.'), []);
    }

    $uid = (int) ($_SESSION['uid'] ?? 0);
    $result = ce_proposal_promote($proposal_id, $uid);

    if (empty($result['ok'])) {
        $msg = $lang['NoPermission'] ?? 'Permission denied.';
        if (($result['error'] ?? '') === 'not_approved') {
            $msg = $lang['ControlProposalNotApproved'] ?? 'Only approved proposals can be promoted.';
        } elseif (($result['error'] ?? '') === 'permission') {
            $msg = $lang['ControlProposalPromoteAdminOnly']
                ?? 'Only administrators can promote proposals to the control library.';
        } elseif (($result['error'] ?? '') === 'create_failed') {
            $msg = trim((string) ($result['detail'] ?? ''));
            if ($msg === '') {
                $msg = $lang['ControlProposalPromoteFailed'] ?? 'Promotion failed — control may already exist.';
            }
        } elseif (($result['error'] ?? '') === 'already_promoted') {
            $msg = $lang['ControlProposalAlreadyPromoted'] ?? 'This proposal was already promoted.';
        }
        set_alert(true, 'bad', $msg);
        return json_response(403, get_alert(true), $result);
    }

    set_alert(true, 'good', (string) ($result['message'] ?? ''));
    return json_response(200, get_alert(true), $result);
}

/**
 * POST detect duplicate before create.
 */
function api_detect_control_proposal_duplicate()
{
    global $escaper, $lang;

    $title = trim((string) get_param('POST', 'title', ''));
    $ce_l = (float) get_param('POST', 'ce_l_percent', get_param('POST', 'ce_likelihood', 0));
    $ce_i = (float) get_param('POST', 'ce_i_percent', get_param('POST', 'ce_impact', 0));

    if ($title === '') {
        return json_response(400, $escaper->escapeHtml($lang['InvalidParameters'] ?? 'Invalid parameters.'), []);
    }

    require_once __DIR__ . '/ce_control_reuse_engine.php';
    $result = ce_reuse_check([
        'title' => $title,
        'ce_l' => $ce_l,
        'ce_i' => $ce_i,
    ]);

    return json_response(200, '', $result);
}

/**
 * POST activate approved proposal as current control on risk (P6.1b lifecycle).
 */
function api_activate_control_proposal_on_risk()
{
    global $lang, $escaper;

    $risk_id = (int) get_param('POST', 'id', get_param('POST', 'risk_id', get_param('GET', 'id', 0)));
    $proposal_id = (int) get_param('POST', 'proposal_id', 0);

    if ($risk_id <= 0 || $proposal_id <= 0) {
        return json_response(400, $escaper->escapeHtml($lang['InvalidParameters'] ?? 'Invalid parameters.'), []);
    }

    if (function_exists('api_guard_risk_mitigation_tab')) {
        api_guard_risk_mitigation_tab($risk_id);
    }

    $uid = (int) ($_SESSION['uid'] ?? 0);
    $result = ce_proposal_activate_on_risk($proposal_id, $risk_id, $uid);

    if (empty($result['ok'])) {
        $msg = (string) ($result['message'] ?? $result['error'] ?? ($lang['SaveFailed'] ?? 'Activation failed.'));
        if (($result['error'] ?? '') === 'not_approved') {
            $msg = $lang['ControlProposalNotApproved'] ?? 'Only approved proposals can be activated.';
        } elseif (($result['error'] ?? '') === 'already_active') {
            $msg = $lang['ControlProposalAlreadyActive'] ?? 'This proposal is already active on the risk.';
        } elseif (($result['error'] ?? '') === 'promotion_increased_risk') {
            $msg = $lang['ControlProposalActivationIncreasedRisk']
                ?? 'Activation would increase current risk — review CE values.';
        }
        set_alert(true, 'bad', $msg);
        return json_response(400, get_alert(true), $result);
    }

    set_alert(true, 'good', (string) ($result['message'] ?? ''));
    return json_response(200, get_alert(true), $result);
}
