<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

// Include required functions file
require_once(realpath(__DIR__ . '/api.php'));
require_once(realpath(__DIR__ . '/../../../includes/functions.php'));
require_once(realpath(__DIR__ . '/../../../includes/rbac_unified.php'));
require_once(realpath(__DIR__ . '/../../../includes/project_security.php'));
require_once(realpath(__DIR__ . '/../../../includes/project_risk.php'));

require_once(language_file());

/**
 * Load project + enforce project-scope authorization.
 *
 * @param string $permission project.* permission key
 * @return array|null project row or null (handler already responded)
 */
function api_v2_project_risk_context($permission)
{
    $projectId = api_v2_project_resolve_id();
    $project = project_get($projectId);
    if ($project === null) {
        api_v2_json_result(404, 'Project not found', null);
        return null;
    }
    rbac_authorize(api_rbac_user_id(), $permission, api_v2_project_resource($project), true);
    return $project;
}

/**
 * Extract risk_id path param for /projects/{id}/risks/{risk_id}.
 *
 * @return int
 */
function api_v2_project_risk_path_risk_id()
{
    if (class_exists(\Leaf\Router::class)) {
        try {
            $route = \Leaf\Router::getRoute();
            $params = $route['params'] ?? [];
            if (is_array($params)) {
                if (array_key_exists('risk_id', $params) && $params['risk_id'] !== null) {
                    return (int) $params['risk_id'];
                }
                if (isset($params[1]) && $params[1] !== null) {
                    return (int) $params[1];
                }
            }
        } catch (Throwable $e) {
            // fall through
        }
    }
    return (int) get_param('GET', 'risk_id', 0);
}

/***************************************************
 * GET /api/v2/projects/{id}/risks                  *
 ***************************************************/
function api_v2_project_risks_list()
{
    api_v2_check_permission('project.view');
    $project = api_v2_project_risk_context('project.view');
    if ($project === null) {
        return;
    }
    $filters = [
        'risk_level'        => get_param('GET', 'risk_level', ''),
        'status'            => get_param('GET', 'status', ''),
        'treatment_status'  => get_param('GET', 'treatment_status', ''),
    ];
    $result = project_risk_list(api_rbac_user_id(), (int) $project['value'], $filters);
    api_v2_json_result(200, 'SUCCESS', [
        'project_id' => (int) $project['value'],
        'risks'      => $result['risks'],
        'total'      => $result['total'],
        'filters'    => $filters,
    ]);
}

/***************************************************
 * GET /api/v2/projects/{id}/risks/search          *
 ***************************************************/
function api_v2_project_risks_search()
{
    api_v2_check_permission('project.view');
    $project = api_v2_project_risk_context('project.view');
    if ($project === null) {
        return;
    }
    $results = project_risk_search(api_rbac_user_id(), (int) $project['value'], (string) get_param('GET', 'term', ''));
    api_v2_json_result(200, 'SUCCESS', ['risks' => $results]);
}

/***************************************************
 * GET /api/v2/projects/{id}/risks/{risk_id}        *
 ***************************************************/
function api_v2_project_risk_get()
{
    api_v2_check_permission('project.view');
    $project = api_v2_project_risk_context('project.view');
    if ($project === null) {
        return;
    }
    $risk = project_risk_get(api_rbac_user_id(), (int) $project['value'], api_v2_project_risk_path_risk_id());
    if ($risk === null) {
        api_v2_json_result(404, 'Risk not linked to this project', null);
        return;
    }
    api_v2_json_result(200, 'SUCCESS', ['risk' => $risk]);
}

/***************************************************
 * POST /api/v2/projects/{id}/risks  (create new)  *
 ***************************************************/
function api_v2_project_risks_create()
{
    api_v2_check_permission('project.update');
    $project = api_v2_project_risk_context('project.update');
    if ($project === null) {
        return;
    }
    $result = project_risk_create(api_rbac_user_id(), (int) $project['value'], $_POST);
    if (($result['error'] ?? null) !== null) {
        api_v2_json_result(400, $result['error'], null);
        return;
    }
    api_v2_json_result(200, 'SUCCESS', ['project_id' => (int) $project['value'], 'risk_id' => $result['risk_id'], 'project_risk_id' => $result['project_risk_id']]);
}

/***************************************************
 * POST /api/v2/projects/{id}/risks/link           *
 ***************************************************/
function api_v2_project_risks_link()
{
    api_v2_check_permission('project.update');
    $project = api_v2_project_risk_context('project.update');
    if ($project === null) {
        return;
    }
    $result = project_risk_link(
        api_rbac_user_id(),
        (int) $project['value'],
        (int) get_param('POST', 'risk_id', 0),
        (string) get_param('POST', 'relationship_type', 'linked')
    );
    if (($result['error'] ?? null) !== null) {
        $code = ($result['duplicate'] ?? false) ? 409 : 400;
        api_v2_json_result($code, $result['error'], null);
        return;
    }
    api_v2_json_result(200, 'SUCCESS', ['project_id' => (int) $project['value'], 'project_risk_id' => $result['id']]);
}

/***************************************************
 * DELETE /api/v2/projects/{id}/risks/{risk_id}     *
 ***************************************************/
function api_v2_project_risks_unlink()
{
    api_v2_check_permission('project.update');
    $project = api_v2_project_risk_context('project.update');
    if ($project === null) {
        return;
    }
    $result = project_risk_unlink(api_rbac_user_id(), (int) $project['value'], api_v2_project_risk_path_risk_id());
    if (!($result['success'] ?? false)) {
        api_v2_json_result(400, $result['error'] ?? 'Failed to unlink risk', null);
        return;
    }
    api_v2_json_result(200, 'SUCCESS', ['unlinked' => true]);
}