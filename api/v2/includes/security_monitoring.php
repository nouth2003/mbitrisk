<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

// Include required functions file
require_once(realpath(__DIR__ . '/api.php'));
require_once(realpath(__DIR__ . '/../../../includes/functions.php'));
require_once(realpath(__DIR__ . '/../../../includes/rbac_unified.php'));
require_once(realpath(__DIR__ . '/../../../includes/project_security.php'));
require_once(realpath(__DIR__ . '/../../../includes/security_monitoring.php'));

require_once(language_file());

/**
 * Reassessment path param helper: /projects/{id}/reassessments/{rid}/...
 *
 * @param string $name 'rid'
 * @return string|null
 */
function api_v2_monitoring_reassessment_path_param($name)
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
            $position = ['rid' => 1][$name] ?? -1;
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
 * Load monitoring for the current project route + enforce project-scope authz.
 *
 * @param string $permission
 * @return array|null
 */
function api_v2_monitoring_context($permission)
{
    $projectId = api_v2_project_resolve_id();
    $monitoring = security_monitoring_get_by_project($projectId);
    if ($monitoring === null) {
        api_v2_json_result(404, 'Security monitoring not found for project', null);
        return null;
    }
    $project = project_get((int) $monitoring['project_id']);
    if ($project === null) {
        api_v2_json_result(404, 'Project not found', null);
        return null;
    }
    rbac_authorize(api_rbac_user_id(), $permission, api_v2_project_resource($project), true);
    return $monitoring;
}

/**
 * Load a reassessment request + enforce project-scope authz.
 *
 * @param string $permission
 * @return array|null
 */
function api_v2_monitoring_request_context($permission)
{
    $rid = (int) (api_v2_monitoring_reassessment_path_param('rid') ?? get_param('GET', 'rid', 0));
    $request = security_reassessment_get($rid);
    if ($request === null) {
        api_v2_json_result(404, 'Reassessment not found', null);
        return null;
    }
    $project = project_get((int) $request['project_id']);
    if ($project === null) {
        api_v2_json_result(404, 'Project not found', null);
        return null;
    }
    rbac_authorize(api_rbac_user_id(), $permission, api_v2_project_resource($project), true);
    return $request;
}

/***************************************************
 * GET /api/v2/projects/{id}/security-monitoring    *
 ***************************************************/
function api_v2_project_security_monitoring_get()
{
    api_v2_check_permission('project.monitoring.view');
    $monitoring = api_v2_monitoring_context('project.monitoring.view');
    if ($monitoring === null) {
        return;
    }
    api_v2_json_result(200, 'SUCCESS', security_monitoring_view($monitoring));
}

/***************************************************
 * POST /api/v2/projects/{id}/security-monitoring   *
 * (activate monitoring; idempotent per project)    *
 ***************************************************/
function api_v2_project_security_monitoring_create()
{
    api_v2_check_permission('project.monitoring.manage');
    $projectId = api_v2_project_resolve_id();
    $project = project_get($projectId);
    if ($project === null) {
        api_v2_json_result(404, 'Project not found', null);
        return;
    }
    rbac_authorize(api_rbac_user_id(), 'project.monitoring.manage', api_v2_project_resource($project), true);
    $result = security_monitoring_create(api_rbac_user_id(), $projectId);
    if (($result['error'] ?? null) !== null) {
        api_v2_json_result(400, $result['error'], null);
        return;
    }
    api_v2_json_result(200, 'SUCCESS', ['monitoring_id' => $result['id'], 'duplicate' => $result['duplicate'] ?? false]);
}

/***************************************************
 * POST /api/v2/projects/{id}/security-monitoring/detect *
 ***************************************************/
function api_v2_project_security_monitoring_detect()
{
    api_v2_check_permission('project.monitoring.manage');
    $monitoring = api_v2_monitoring_context('project.monitoring.manage');
    if ($monitoring === null) {
        return;
    }
    $result = security_monitoring_detect_changes(api_rbac_user_id(), (int) $monitoring['id']);
    if (($result['error'] ?? null) !== null) {
        api_v2_json_result(400, $result['error'], null);
        return;
    }
    api_v2_json_result(200, 'SUCCESS', ['detected' => $result['detected']]);
}

/***************************************************
 * POST /api/v2/projects/{id}/security-monitoring/suspend *
 ***************************************************/
function api_v2_project_security_monitoring_suspend()
{
    api_v2_check_permission('project.monitoring.manage');
    $monitoring = api_v2_monitoring_context('project.monitoring.manage');
    if ($monitoring === null) {
        return;
    }
    $result = security_monitoring_suspend(api_rbac_user_id(), (int) $monitoring['id'], (string) get_param('POST', 'reason', ''));
    if (!($result['success'] ?? false)) {
        api_v2_json_result(400, $result['error'] ?? 'Failed to suspend monitoring', null);
        return;
    }
    api_v2_json_result(200, 'SUCCESS', ['monitoring_id' => (int) $monitoring['id']]);
}

/***************************************************
 * POST /api/v2/projects/{id}/security-monitoring/resume *
 ***************************************************/
function api_v2_project_security_monitoring_resume()
{
    api_v2_check_permission('project.monitoring.manage');
    $monitoring = api_v2_monitoring_context('project.monitoring.manage');
    if ($monitoring === null) {
        return;
    }
    $result = security_monitoring_resume(api_rbac_user_id(), (int) $monitoring['id']);
    if (!($result['success'] ?? false)) {
        api_v2_json_result(400, $result['error'] ?? 'Failed to resume monitoring', null);
        return;
    }
    api_v2_json_result(200, 'SUCCESS', ['monitoring_id' => (int) $monitoring['id']]);
}

/***************************************************
 * POST /api/v2/projects/{id}/security-monitoring/gate-reentry *
 ***************************************************/
function api_v2_project_security_monitoring_gate_reentry()
{
    api_v2_check_permission('project.monitoring.review');
    $monitoring = api_v2_monitoring_context('project.monitoring.review');
    if ($monitoring === null) {
        return;
    }
    $result = security_monitoring_request_gate_reevaluation(api_rbac_user_id(), (int) $monitoring['id'], (string) get_param('POST', 'reason', ''));
    if (!($result['success'] ?? false)) {
        api_v2_json_result(400, $result['error'] ?? 'Failed to request gate re-evaluation', null);
        return;
    }
    api_v2_json_result(200, 'SUCCESS', ['gate_reopened' => $result['gate_reopened'] ?? false]);
}

/***************************************************
 * GET /api/v2/projects/{id}/reassessments          *
 ***************************************************/
function api_v2_project_reassessments_list()
{
    api_v2_check_permission('project.monitoring.view');
    $projectId = api_v2_project_resolve_id();
    $project = project_get($projectId);
    if ($project === null) {
        api_v2_json_result(404, 'Project not found', null);
        return;
    }
    rbac_authorize(api_rbac_user_id(), 'project.monitoring.view', api_v2_project_resource($project), true);
    api_v2_json_result(200, 'SUCCESS', [
        'reassessments' => security_reassessment_list(api_rbac_user_id(), [
            'project_id' => $projectId,
            'status'     => get_param('GET', 'status', ''),
        ]),
    ]);
}

/***************************************************
 * POST /api/v2/projects/{id}/reassessments         *
 * (explicit reassessment request creation)         *
 ***************************************************/
function api_v2_project_reassessments_create()
{
    api_v2_check_permission('project.monitoring.reassess');
    $projectId = api_v2_project_resolve_id();
    $monitoring = security_monitoring_get_by_project($projectId);
    if ($monitoring === null) {
        api_v2_json_result(404, 'Security monitoring not found for project', null);
        return;
    }
    $project = project_get($projectId);
    if ($project === null) {
        api_v2_json_result(404, 'Project not found', null);
        return;
    }
    rbac_authorize(api_rbac_user_id(), 'project.monitoring.reassess', api_v2_project_resource($project), true);

    $type = (string) get_param('POST', 'type', 'triggered_reassessment');
    $reason = (string) get_param('POST', 'reason', '');
    if ($reason === '') {
        api_v2_json_result(400, 'reason is required', null);
        return;
    }
    $result = security_reassessment_create(
        api_rbac_user_id(),
        (int) $monitoring['id'],
        $type,
        'manual',
        'manual',
        (int) $projectId,
        'manual:' . hash('sha256', $reason),
        $reason
    );
    if (($result['error'] ?? null) !== null) {
        api_v2_json_result(400, $result['error'], null);
        return;
    }
    api_v2_json_result(200, 'SUCCESS', ['reassessment_id' => $result['id'], 'duplicate' => $result['duplicate'] ?? false]);
}

/***************************************************
 * POST /api/v2/projects/{id}/reassessments/{rid}/assign *
 ***************************************************/
function api_v2_project_reassessment_assign()
{
    api_v2_check_permission('project.monitoring.reassess');
    $request = api_v2_monitoring_request_context('project.monitoring.reassess');
    if ($request === null) {
        return;
    }
    $result = security_reassessment_assign(api_rbac_user_id(), (int) $request['id'], (int) get_param('POST', 'assignee_id', 0));
    if (!($result['success'] ?? false)) {
        api_v2_json_result(400, $result['error'] ?? 'Failed to assign reassessment', null);
        return;
    }
    api_v2_json_result(200, 'SUCCESS', ['reassessment_id' => (int) $request['id']]);
}

/***************************************************
 * POST /api/v2/projects/{id}/reassessments/{rid}/start *
 ***************************************************/
function api_v2_project_reassessment_start()
{
    api_v2_check_permission('project.monitoring.reassess');
    $request = api_v2_monitoring_request_context('project.monitoring.reassess');
    if ($request === null) {
        return;
    }
    $result = security_reassessment_start(api_rbac_user_id(), (int) $request['id']);
    if (!($result['success'] ?? false)) {
        api_v2_json_result(400, $result['error'] ?? 'Failed to start reassessment', null);
        return;
    }
    api_v2_json_result(200, 'SUCCESS', ['reassessment_id' => (int) $request['id']]);
}

/***************************************************
 * POST /api/v2/projects/{id}/reassessments/{rid}/submit *
 ***************************************************/
function api_v2_project_reassessment_submit()
{
    api_v2_check_permission('project.monitoring.reassess');
    $request = api_v2_monitoring_request_context('project.monitoring.reassess');
    if ($request === null) {
        return;
    }
    $result = security_reassessment_submit(api_rbac_user_id(), (int) $request['id']);
    if (!($result['success'] ?? false)) {
        api_v2_json_result(400, $result['error'] ?? 'Failed to submit reassessment', null);
        return;
    }
    api_v2_json_result(200, 'SUCCESS', ['reassessment_id' => (int) $request['id']]);
}

/***************************************************
 * POST /api/v2/projects/{id}/reassessments/{rid}/evidence *
 ***************************************************/
function api_v2_project_reassessment_evidence()
{
    api_v2_check_permission('project.monitoring.reassess');
    $request = api_v2_monitoring_request_context('project.monitoring.reassess');
    if ($request === null) {
        return;
    }
    $result = security_reassessment_capture_evidence(api_rbac_user_id(), (int) $request['id']);
    if (($result['error'] ?? null) !== null) {
        api_v2_json_result(400, $result['error'], null);
        return;
    }
    api_v2_json_result(200, 'SUCCESS', ['snapshot_id' => $result['snapshot']['id'] ?? null]);
}

/***************************************************
 * POST /api/v2/projects/{id}/reassessments/{rid}/review *
 ***************************************************/
function api_v2_project_reassessment_review()
{
    api_v2_check_permission('project.monitoring.review');
    $request = api_v2_monitoring_request_context('project.monitoring.review');
    if ($request === null) {
        return;
    }
    $result = security_reassessment_review(api_rbac_user_id(), (int) $request['id'], (string) get_param('POST', 'decision', 'start'));
    if (!($result['success'] ?? false)) {
        api_v2_json_result(400, $result['error'] ?? 'Failed to review reassessment', null);
        return;
    }
    api_v2_json_result(200, 'SUCCESS', ['reassessment_id' => (int) $request['id']]);
}

/***************************************************
 * POST /api/v2/projects/{id}/reassessments/{rid}/complete *
 ***************************************************/
function api_v2_project_reassessment_complete()
{
    api_v2_check_permission('project.monitoring.review');
    $request = api_v2_monitoring_request_context('project.monitoring.review');
    if ($request === null) {
        return;
    }
    $result = security_reassessment_complete(api_rbac_user_id(), (int) $request['id'], (string) get_param('POST', 'comment', ''));
    if (!($result['success'] ?? false)) {
        api_v2_json_result(400, $result['error'] ?? 'Failed to complete reassessment', null);
        return;
    }
    api_v2_json_result(200, 'SUCCESS', ['reassessment_id' => (int) $request['id'], 'requires_gate' => $result['requires_gate'] ?? false]);
}

/***************************************************
 * POST /api/v2/projects/{id}/reassessments/{rid}/cancel *
 ***************************************************/
function api_v2_project_reassessment_cancel()
{
    api_v2_check_permission('project.monitoring.manage');
    $request = api_v2_monitoring_request_context('project.monitoring.manage');
    if ($request === null) {
        return;
    }
    $result = security_reassessment_cancel(api_rbac_user_id(), (int) $request['id'], (string) get_param('POST', 'reason', ''));
    if (!($result['success'] ?? false)) {
        api_v2_json_result(400, $result['error'] ?? 'Failed to cancel reassessment', null);
        return;
    }
    api_v2_json_result(200, 'SUCCESS', ['reassessment_id' => (int) $request['id']]);
}