<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

require_once(realpath(__DIR__ . '/api_rbac.php'));
require_once(realpath(__DIR__ . '/rbac_authorization.php'));
require_once(realpath(__DIR__ . '/risk_id_helper.php'));
require_once(realpath(__DIR__ . '/rbac_middleware.php'));
require_once(realpath(__DIR__ . '/permissions.php'));

/**
 * Convert management/API display risk ID to internal risks.id (canonical parse).
 * Returns 0 on invalid input — prefer api_require_risk_id_param() at API boundaries.
 */
function api_real_risk_id_from_param($param): int
{
    return risk_parse_api_risk_id($param);
}

/**
 * API boundary: parse risk_id or HTTP 400 (no fallback).
 *
 * @param mixed $raw
 */
function api_require_risk_id_param($raw, string $param_name = 'risk_id'): int
{
    return risk_api_require_risk_id($raw, $param_name);
}

/**
 * Require authenticated session/API user; return user id.
 */
function api_guard_authenticated(): int
{
    $uid = api_rbac_user_id();
    if ($uid <= 0) {
        api_rbac_unauthorized('Authentication required.');
    }

    return $uid;
}

/**
 * Require module permission (RBAC-first).
 */
function api_guard_permission(string $permission): int
{
    $uid = api_guard_authenticated();
    rbac_api_require_permission($permission);

    return $uid;
}

/**
 * Require system admin (GLOBAL_ADMIN / legacy admin).
 */
function api_guard_system_admin(): int
{
    $uid = api_guard_authenticated();
    if (!api_rbac_is_system_admin()) {
        api_rbac_forbidden('Administrator access required');
    }

    return $uid;
}

/**
 * View risk: module permission + scope.
 *
 * @param mixed $risk_id
 */
function api_guard_risk_view($risk_id): int
{
    $uid = api_guard_authenticated();
    if (!rbac_core_can_risk_view($uid)) {
        api_rbac_forbidden('Permission denied.', 'risk.view');
    }
    $db_id = api_require_risk_id_param($risk_id, 'api_guard_risk_view');

    $db = db_open();
    $stmt = $db->prepare('SELECT id, owner, team_id, center_id, submitted_by FROM risks WHERE id = :id LIMIT 1');
    $stmt->bindValue(':id', $db_id, PDO::PARAM_INT);
    $stmt->execute();
    $riskRow = $stmt->fetch(PDO::FETCH_ASSOC);
    db_close($db);

    if (!$riskRow) {
        api_rbac_forbidden('Risk not found', 'viewrisks');
    }

    RBACMiddleware::authorize($uid, 'risk.view', [
        'type' => 'risk',
        'id' => (int) $riskRow['id'],
        'owner' => (int) ($riskRow['owner'] ?? 0),
        'team_id' => (int) ($riskRow['team_id'] ?? 0),
        'center_id' => (int) ($riskRow['center_id'] ?? 0),
        'submitted_by' => (int) ($riskRow['submitted_by'] ?? 0),
    ]);

    return $uid;
}

/**
 * Modify risk: updaterisks + scope.
 *
 * @param mixed $risk_id
 */
function api_guard_risk_modify($risk_id): int
{
    $uid = api_guard_permission('updaterisks');
    $db_id = api_require_risk_id_param($risk_id, 'api_guard_risk_modify');

    $db = db_open();
    $stmt = $db->prepare('SELECT id, owner, team_id, center_id, submitted_by FROM risks WHERE id = :id LIMIT 1');
    $stmt->bindValue(':id', $db_id, PDO::PARAM_INT);
    $stmt->execute();
    $riskRow = $stmt->fetch(PDO::FETCH_ASSOC);
    db_close($db);

    if (!$riskRow) {
        api_rbac_forbidden('Risk not found', 'updaterisks');
    }

    RBACMiddleware::authorize($uid, 'risk.edit', [
        'type' => 'risk',
        'id' => (int) $riskRow['id'],
        'owner' => (int) ($riskRow['owner'] ?? 0),
        'team_id' => (int) ($riskRow['team_id'] ?? 0),
        'center_id' => (int) ($riskRow['center_id'] ?? 0),
        'submitted_by' => (int) ($riskRow['submitted_by'] ?? 0),
    ]);

    return $uid;
}

/**
 * Submit / create risk.
 */
function api_guard_risk_submit(): int
{
    $uid = api_guard_authenticated();
    if (!rbac_user_can_submit_risks($uid)) {
        api_rbac_forbidden('Permission denied: submit_risks');
    }

    return $uid;
}

/**
 * Governance module (review cycles, frameworks).
 */
function api_guard_governance(): int
{
    return api_guard_permission('governance');
}

/**
 * My reporting datatables (coordinator / viewer / riskmanagement).
 */
function api_guard_my_risk_views(): int
{
    $uid = api_guard_authenticated();
    if (!api_rbac_can_access_my_risk_views()) {
        api_rbac_forbidden('Permission denied', 'riskmanagement');
    }

    return $uid;
}

/**
 * Mitigation tab: plan_mitigations + risk scope (encoded tab id).
 *
 * @param mixed $tab_id
 */
function api_guard_risk_mitigation_tab($tab_id): int
{
    $uid = api_guard_permission('plan_mitigations');
    $db_id = api_require_risk_id_param($tab_id, 'api_guard_risk_mitigation_tab');
    if (function_exists('user_can_access_risk_in_scope')) {
        if (!user_can_access_risk_in_scope($uid, $db_id)) {
            log_rbac_access_denied('cross_scope:risk', 'plan_mitigations', 'api_guard_risk_mitigation_tab');
            api_rbac_forbidden('Risk not in your scope', 'plan_mitigations');
        }
    }

    return $uid;
}

/**
 * Management review submit: riskmanagement + scope.
 *
 * @param mixed $tab_id
 */
function api_guard_risk_review_tab($tab_id): int
{
    $uid = api_guard_permission('riskmanagement');
    $db_id = api_require_risk_id_param($tab_id, 'api_guard_risk_review_tab');
    if (function_exists('user_can_access_risk_in_scope')) {
        if (!user_can_access_risk_in_scope($uid, $db_id)) {
            log_rbac_access_denied('cross_scope:risk', 'riskmanagement', 'api_guard_risk_review_tab');
            api_rbac_forbidden('Risk not in your scope', 'riskmanagement');
        }
    }

    return $uid;
}

/**
 * Accept mitigation: accept_mitigation + risk scope (encoded tab id).
 *
 * @param mixed $tab_id
 */
function api_guard_risk_accept_mitigation($tab_id): int
{
    $uid = api_guard_permission('accept_mitigation');
    $db_id = api_require_risk_id_param($tab_id, 'api_guard_risk_accept_mitigation');
    if (function_exists('user_can_access_risk_in_scope')) {
        if (!user_can_access_risk_in_scope($uid, $db_id)) {
            log_rbac_access_denied('cross_scope:risk', 'accept_mitigation', 'api_guard_risk_accept_mitigation');
            api_rbac_forbidden('Risk not in your scope', 'accept_mitigation');
        }
    }

    return $uid;
}

/**
 * Risk comments: comment_risk_management + scope (encoded tab id).
 *
 * @param mixed $tab_id
 */
function api_guard_risk_comment_tab($tab_id): int
{
    $uid = api_guard_permission('comment_risk_management');
    $db_id = api_require_risk_id_param($tab_id, 'api_guard_risk_comment_tab');
    if (function_exists('user_can_access_risk_in_scope')) {
        if (!user_can_access_risk_in_scope($uid, $db_id)) {
            log_rbac_access_denied('cross_scope:risk', 'comment_risk_management', 'api_guard_risk_comment_tab');
            api_rbac_forbidden('Risk not in your scope', 'comment_risk_management');
        }
    }

    return $uid;
}

/**
 * Close risk: close_risks + risk scope (encoded tab id).
 *
 * @param mixed $tab_id
 */
function api_guard_risk_close_tab($tab_id): int
{
    $uid = api_guard_permission('close_risks');
    $db_id = api_require_risk_id_param($tab_id, 'api_guard_risk_close_tab');
    if (function_exists('user_can_access_risk_in_scope')) {
        if (!user_can_access_risk_in_scope($uid, $db_id)) {
            log_rbac_access_denied('cross_scope:risk', 'close_risks', 'api_guard_risk_close_tab');
            api_rbac_forbidden('Risk not in your scope', 'close_risks');
        }
    }

    return $uid;
}
