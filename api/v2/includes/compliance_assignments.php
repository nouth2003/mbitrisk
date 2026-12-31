<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

// Include required functions file
require_once(realpath(__DIR__ . '/api.php'));
require_once(realpath(__DIR__ . '/../../../includes/functions.php'));
require_once(realpath(__DIR__ . '/../../../includes/rbac_unified.php'));
require_once(realpath(__DIR__ . '/../../../includes/project_security.php'));
require_once(realpath(__DIR__ . '/../../../includes/compliance_assignment.php'));

require_once(language_file());

/**
 * Leaf path param helper for /compliance/assignments/{id}.
 *
 * @param string $name 'id'
 * @return string|null
 */
function api_v2_compliance_assignment_path_param($name)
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
 * Load assignment + authorize view/create by project scope.
 *
 * @param string $permission
 * @param bool   $requireAssignment
 * @return array|null
 */
function api_v2_compliance_assignment_context($permission, $requireAssignment = true)
{
    api_v2_check_permission($permission);

    $assignmentId = (int) (api_v2_compliance_assignment_path_param('id') ?? get_param('GET', 'id', 0));
    $assignment = $assignmentId > 0 ? compliance_assignment_get($assignmentId) : null;

    if ($requireAssignment) {
        if ($assignment === null) {
            api_v2_json_result(404, 'Assignment not found', null);
            return null;
        }
        // Project-scope authorization (object-level).
        rbac_authorize(api_rbac_user_id(), $permission, [
            'id'        => (int) $assignment['project_id'],
            'center_id' => (int) ($assignment['center_id'] ?? 0),
            'team_id'   => (int) ($assignment['team_id'] ?? 0),
        ], true);
    }

    return ['assignment_id' => $assignmentId, 'assignment' => $assignment];
}

/***************************************************
 * GET /api/v2/compliance/assignments              *
 ***************************************************/
function api_v2_compliance_assignments_list()
{
    api_v2_check_permission('compliance.view');

    $filters = [
        'project_id'    => get_param('GET', 'project_id', ''),
        'assessment_id' => get_param('GET', 'assessment_id', ''),
        'status'        => get_param('GET', 'status', ''),
        'assignee_id'   => get_param('GET', 'assignee_id', ''),
        'reviewer_id'   => get_param('GET', 'reviewer_id', ''),
    ];
    api_v2_json_result(200, 'SUCCESS', ['assignments' => compliance_assignment_list(api_rbac_user_id(), $filters)]);
}

/***************************************************
 * POST /api/v2/compliance/assignments             *
 ***************************************************/
function api_v2_compliance_assignments_create()
{
    api_v2_check_permission('compliance.assign');

    $projectId = (int) get_param('POST', 'project_id', 0);
    $project = project_get($projectId);
    if ($project === null) {
        api_v2_json_result(404, 'Project not found', null);
        return;
    }
    rbac_authorize(api_rbac_user_id(), 'compliance.assign', [
        'id'        => $projectId,
        'center_id' => (int) ($project['center_id'] ?? 0),
        'team_id'   => (int) ($project['team_id'] ?? 0),
    ], true);

    $result = compliance_assignment_create(api_rbac_user_id(), $_POST);
    if (($result['error'] ?? null) !== null || ($result['id'] ?? 0) <= 0) {
        api_v2_json_result(400, $result['error'] ?? 'Failed to create assignment', null);
        return;
    }
    api_v2_json_result(200, 'SUCCESS', ['assignment_id' => $result['id']]);
}

/***************************************************
 * GET /api/v2/compliance/assignments/{id}         *
 ***************************************************/
function api_v2_compliance_assignments_get()
{
    $ctx = api_v2_compliance_assignment_context('compliance.view');
    if ($ctx === null) {
        return;
    }
    api_v2_json_result(200, 'SUCCESS', ['assignment' => $ctx['assignment']]);
}

/***************************************************
 * PUT /api/v2/compliance/assignments/{id}         *
 ***************************************************/
function api_v2_compliance_assignments_update()
{
    $ctx = api_v2_compliance_assignment_context('compliance.assign');
    if ($ctx === null) {
        return;
    }
    $data = $_POST;
    if (empty($data) && function_exists('input')) {
        $parsed = input();
        if (is_array($parsed)) {
            $data = $parsed;
        }
    }
    $result = compliance_assignment_update(api_rbac_user_id(), (int) $ctx['assignment_id'], $data);
    if (!($result['success'] ?? false)) {
        api_v2_json_result(400, $result['error'] ?? 'Failed to update assignment', null);
        return;
    }
    api_v2_json_result(200, 'SUCCESS', ['assignment_id' => (int) $ctx['assignment_id']]);
}

/***************************************************
 * POST /api/v2/compliance/assignments/{id}/start  *
 ***************************************************/
function api_v2_compliance_assignments_start()
{
    api_v2_check_permission('compliance.execute');
    $assignmentId = (int) (api_v2_compliance_assignment_path_param('id') ?? get_param('POST', 'id', 0));
    $result = compliance_assignment_start(api_rbac_user_id(), $assignmentId);
    if (!($result['success'] ?? false)) {
        api_v2_json_result(400, $result['error'] ?? 'Failed to start execution', null);
        return;
    }
    api_v2_json_result(200, 'SUCCESS', ['audit_id' => $result['audit_id']]);
}

/***************************************************
 * POST /api/v2/compliance/assignments/{id}/submit (multipart)
 ***************************************************/
function api_v2_compliance_assignments_submit()
{
    api_v2_check_permission('compliance.execute');
    $assignmentId = (int) (api_v2_compliance_assignment_path_param('id') ?? get_param('POST', 'id', 0));

    $files = isset($_FILES['file']) ? $_FILES['file'] : [];
    $result = compliance_assignment_submit(api_rbac_user_id(), $assignmentId, $_POST, $files);
    if (!($result['success'] ?? false)) {
        api_v2_json_result(400, $result['error'] ?? 'Failed to submit result', null);
        return;
    }
    api_v2_json_result(200, 'SUCCESS', ['assignment_id' => $assignmentId]);
}

/***************************************************
 * POST /api/v2/compliance/assignments/{id}/review *
 ***************************************************/
function api_v2_compliance_assignments_review()
{
    api_v2_check_permission('compliance.review');
    $assignmentId = (int) (api_v2_compliance_assignment_path_param('id') ?? get_param('POST', 'id', 0));
    $result = compliance_assignment_review(api_rbac_user_id(), $assignmentId, (string) get_param('POST', 'decision', ''), (string) get_param('POST', 'comment', ''));
    if (!($result['success'] ?? false)) {
        api_v2_json_result(400, $result['error'] ?? 'Failed to review', null);
        return;
    }
    api_v2_json_result(200, 'SUCCESS', ['assignment_id' => $assignmentId]);
}

/***************************************************
 * POST /api/v2/compliance/assignments/{id}/finalize
 ***************************************************/
function api_v2_compliance_assignments_finalize()
{
    api_v2_check_permission('compliance.finalize');
    $assignmentId = (int) (api_v2_compliance_assignment_path_param('id') ?? get_param('POST', 'id', 0));
    $result = compliance_assignment_finalize(api_rbac_user_id(), $assignmentId, (string) get_param('POST', 'comment', ''));
    if (!($result['success'] ?? false)) {
        api_v2_json_result(400, $result['error'] ?? 'Failed to finalize', null);
        return;
    }
    api_v2_json_result(200, 'SUCCESS', [
        'assignment_id'   => $assignmentId,
        'finding_id'      => $result['finding_id'],
        'finding_created' => $result['created_finding'],
    ]);
}

/***************************************************
 * POST /api/v2/compliance/assignments/{id}/reopen
 ***************************************************/
function api_v2_compliance_assignments_reopen()
{
    api_v2_check_permission('compliance.finalize');
    $assignmentId = (int) (api_v2_compliance_assignment_path_param('id') ?? get_param('POST', 'id', 0));
    $result = compliance_assignment_reopen(api_rbac_user_id(), $assignmentId, (string) get_param('POST', 'comment', ''));
    if (!($result['success'] ?? false)) {
        api_v2_json_result(400, $result['error'] ?? 'Failed to reopen', null);
        return;
    }
    api_v2_json_result(200, 'SUCCESS', ['assignment_id' => $assignmentId]);
}