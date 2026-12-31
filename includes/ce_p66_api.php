<?php

declare(strict_types=1);

require_once __DIR__ . '/ce_control_reuse_engine.php';
require_once __DIR__ . '/control_proposal_engine.php';

/**
 * POST /api/control/reuse/check — similarity check for reuse decision.
 */
function api_control_reuse_check()
{
    global $lang, $escaper;

    if (!ce_proposal_can_create()) {
        set_alert(true, 'bad', $lang['NoPermission'] ?? 'Permission denied.');
        return json_response(403, get_alert(true), []);
    }

    $title = trim((string) get_param('POST', 'title', ''));
    $ce_l = (float) get_param('POST', 'ce_l_percent', get_param('POST', 'ce_l', get_param('POST', 'ce_likelihood', 0)));
    $ce_i = (float) get_param('POST', 'ce_i_percent', get_param('POST', 'ce_i', get_param('POST', 'ce_impact', 0)));
    $risk_id = (int) get_param('POST', 'id', get_param('POST', 'risk_id', get_param('GET', 'id', 0)));

    if ($title === '') {
        return json_response(400, $escaper->escapeHtml($lang['InvalidParameters'] ?? 'Invalid parameters.'), []);
    }

    $tags = get_param('POST', 'tags', '');
    $tag_list = is_array($tags) ? $tags : ce_reuse_normalize_tags($tags);

    $input = [
        'title' => $title,
        'ce_l' => $ce_l,
        'ce_i' => $ce_i,
        'tags' => $tag_list,
        'limit' => (int) get_param('POST', 'limit', 10),
    ];

    $exclude = get_param('POST', 'exclude_control_ids', '');
    if ($exclude !== '') {
        $input['exclude_control_ids'] = array_map('intval', explode(',', (string) $exclude));
    }

    $result = ce_reuse_check($input);

    $uid = (int) ($_SESSION['uid'] ?? 0);
    ce_reuse_write_audit('REUSE_DECISION_MADE', $uid, $risk_id, [
        'title' => $title,
        'decision' => $result['decision'] ?? 'new',
        'score' => $result['score'] ?? 0,
    ]);

    return json_response(200, '', $result);
}

/**
 * POST log explicit reuse accept/reject from UI.
 */
function api_control_reuse_log_decision()
{
    global $lang, $escaper;

    if (!ce_proposal_can_create()) {
        set_alert(true, 'bad', $lang['NoPermission'] ?? 'Permission denied.');
        return json_response(403, get_alert(true), []);
    }

    $outcome = strtolower(trim((string) get_param('POST', 'outcome', '')));
    $risk_id = (int) get_param('POST', 'id', get_param('POST', 'risk_id', 0));
    $matched_id = (int) get_param('POST', 'matched_id', 0);
    $matched_type = trim((string) get_param('POST', 'matched_type', 'control'));

    $action = match ($outcome) {
        'accepted' => 'REUSE_ACCEPTED',
        'rejected' => 'REUSE_REJECTED',
        'forced_new' => 'FORCED_NEW_CONTROL',
        default => '',
    };

    if ($action === '') {
        return json_response(400, $escaper->escapeHtml($lang['InvalidParameters'] ?? 'Invalid parameters.'), []);
    }

    $uid = (int) ($_SESSION['uid'] ?? 0);
    ce_reuse_write_audit($action, $uid, $risk_id, [
        'matched_id' => $matched_id,
        'matched_type' => $matched_type,
        'outcome' => $outcome,
    ]);

    return json_response(200, '', ['ok' => true]);
}

/**
 * GET ranked available controls for target planning (P6.1b).
 */
function api_control_reuse_rank_available()
{
    global $escaper, $lang;

    $risk_id = (int) get_param('GET', 'id', get_param('GET', 'risk_id', 0));
    if ($risk_id <= 0) {
        return json_response(400, $escaper->escapeHtml($lang['InvalidParameters'] ?? 'Invalid parameters.'), []);
    }

    if (function_exists('api_guard_risk_mitigation_tab')) {
        api_guard_risk_mitigation_tab($risk_id);
    }

    $exclude = array_map('intval', explode(',', (string) get_param('GET', 'exclude', '')));
    $exclude = array_values(array_filter($exclude, static fn (int $id): bool => $id > 0));

    require_once __DIR__ . '/governance.php';
    $controls = get_framework_controls_dropdown_data();
    $exclude_set = array_flip($exclude);
    $available = [];
    foreach ($controls as $control) {
        $cid = (int) ($control['id'] ?? 0);
        if ($cid > 0 && !isset($exclude_set[$cid])) {
            $available[] = $cid;
        }
    }

    $ranked = ce_reuse_rank_controls_for_risk($risk_id, $available);

    return json_response(200, '', ['control_ids' => $ranked]);
}
