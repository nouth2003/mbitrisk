<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

// Include required functions file
require_once(realpath(__DIR__ . '/api.php'));
require_once(realpath(__DIR__ . '/../../../includes/functions.php'));
require_once(realpath(__DIR__ . '/../../../includes/rbac_unified.php'));
require_once(realpath(__DIR__ . '/../../../includes/project_security.php'));
require_once(realpath(__DIR__ . '/../../../includes/project_findings.php'));
require_once(realpath(__DIR__ . '/../../../includes/finding_reconciliation.php'));

require_once(language_file());

/**
 * Leaf path param helper for /reconciliations/{id}.
 *
 * @param string $name 'id'
 * @return string|null
 */
function api_v2_reconciliation_path_param($name)
{
    if (!class_exists(\Leaf\Router::class)) {
        return null;
    }
    try {
        $route = \Leaf\Router::getRoute();
        $params = $route['params'] ?? [];
        if (is_array($params)) {
            if (array_key_exists($name, $params) && $params[$name] !== null) {
                return (string) $params[$name];
            }
            $position = ['id' => 0][$name] ?? -1;
            if ($position >= 0 && isset($params[$position]) && $params[$position] !== null) {
                return (string) $params[$position];
            }
        }
    } catch (Throwable $e) {
        // fall through
    }
    return null;
}

/**
 * Load reconciliation + enforce project-scope authorization.
 *
 * @param string $permission
 * @return array|null
 */
function api_v2_reconciliation_context($permission)
{
    $id = (int) (api_v2_reconciliation_path_param('id') ?? get_param('GET', 'id', 0));
    $rec = reconciliation_get($id);
    if ($rec === null) {
        api_v2_json_result(404, 'Reconciliation not found', null);
        return null;
    }
    rbac_authorize(api_rbac_user_id(), $permission, [
        'id'        => (int) $rec['project_id'],
        'center_id' => (int) ($rec['center_id'] ?? 0),
        'team_id'   => (int) ($rec['team_id'] ?? 0),
    ], true);
    return $rec;
}

/***************************************************
 * GET /api/v2/reconciliations                     *
 ***************************************************/
function api_v2_reconciliations_list()
{
    api_v2_check_permission('project.reconciliation.view');
    $filters = [
        'project_id'  => get_param('GET', 'project_id', ''),
        'state'       => get_param('GET', 'state', ''),
        'finding_id'  => get_param('GET', 'finding_id', ''),
        'risk_id'     => get_param('GET', 'risk_id', ''),
        'reviewer_id' => get_param('GET', 'reviewer_id', ''),
    ];
    api_v2_json_result(200, 'SUCCESS', ['reconciliations' => reconciliation_list(api_rbac_user_id(), $filters)]);
}

/***************************************************
 * POST /api/v2/reconciliations                    *
 ***************************************************/
function api_v2_reconciliations_create()
{
    api_v2_check_permission('project.reconciliation.review');

    $findingId = (int) get_param('POST', 'finding_id', 0);
    $riskId = (int) get_param('POST', 'risk_id', 0);

    $finding = finding_get($findingId);
    if ($finding === null) {
        api_v2_json_result(404, 'Finding not found', null);
        return;
    }
    $project = project_get((int) $finding['project_id']);
    if ($project === null) {
        api_v2_json_result(404, 'Finding project not found', null);
        return;
    }
    rbac_authorize(api_rbac_user_id(), 'project.reconciliation.review', [
        'id'        => (int) $project['value'],
        'center_id' => (int) ($project['center_id'] ?? 0),
        'team_id'   => (int) ($project['team_id'] ?? 0),
    ], true);

    $result = reconciliation_create(api_rbac_user_id(), $findingId, $riskId);
    if (($result['error'] ?? null) !== null) {
        api_v2_json_result(400, $result['error'], null);
        return;
    }
    api_v2_json_result(200, 'SUCCESS', ['reconciliation_id' => $result['id'], 'duplicate' => $result['duplicate'] ?? false]);
}

/***************************************************
 * GET /api/v2/reconciliations/{id}                *
 ***************************************************/
function api_v2_reconciliations_get()
{
    api_v2_check_permission('project.reconciliation.view');
    $rec = api_v2_reconciliation_context('project.reconciliation.view');
    if ($rec === null) {
        return;
    }
    api_v2_json_result(200, 'SUCCESS', ['reconciliation' => $rec]);
}

/***************************************************
 * POST /api/v2/reconciliations/{id}/start         *
 ***************************************************/
function api_v2_reconciliations_start()
{
    api_v2_check_permission('project.reconciliation.review');
    $rec = api_v2_reconciliation_context('project.reconciliation.review');
    if ($rec === null) {
        return;
    }
    $result = reconciliation_start(api_rbac_user_id(), (int) $rec['id']);
    if (!($result['success'] ?? false)) {
        api_v2_json_result(400, $result['error'] ?? 'Failed to start review', null);
        return;
    }
    api_v2_json_result(200, 'SUCCESS', ['reconciliation_id' => (int) $rec['id']]);
}

/***************************************************
 * POST /api/v2/reconciliations/{id}/decision      *
 ***************************************************/
function api_v2_reconciliations_decision()
{
    api_v2_check_permission('project.reconciliation.review');
    $rec = api_v2_reconciliation_context('project.reconciliation.review');
    if ($rec === null) {
        return;
    }
    $result = reconciliation_decision(
        api_rbac_user_id(),
        (int) $rec['id'],
        (string) get_param('POST', 'decision', ''),
        (string) get_param('POST', 'rationale', '')
    );
    if (!($result['success'] ?? false)) {
        api_v2_json_result(400, $result['error'] ?? 'Failed to record decision', null);
        return;
    }
    api_v2_json_result(200, 'SUCCESS', ['reconciliation_id' => (int) $rec['id']]);
}

/***************************************************
 * POST /api/v2/reconciliations/{id}/apply         *
 ***************************************************/
function api_v2_reconciliations_apply()
{
    api_v2_check_permission('project.reconciliation.apply');
    $rec = api_v2_reconciliation_context('project.reconciliation.apply');
    if ($rec === null) {
        return;
    }
    $result = reconciliation_apply(api_rbac_user_id(), (int) $rec['id']);
    if (!($result['success'] ?? false)) {
        api_v2_json_result(400, $result['error'] ?? 'Failed to apply', null);
        return;
    }
    api_v2_json_result(200, 'SUCCESS', ['reconciliation_id' => (int) $rec['id']]);
}