<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

// Include required functions file
require_once(realpath(__DIR__ . '/api.php'));
require_once(realpath(__DIR__ . '/../../../includes/functions.php'));
require_once(realpath(__DIR__ . '/../../../includes/rbac_unified.php'));
require_once(realpath(__DIR__ . '/../../../includes/project_security.php'));
require_once(realpath(__DIR__ . '/../../../includes/security_gate.php'));

require_once(language_file());

/**
 * Load a gate + enforce project-scope authorization.
 *
 * @param string $permission
 * @return array|null
 */
function api_v2_security_gate_context($permission)
{
    $projectId = api_v2_project_resolve_id();
    $gate = security_gate_get_by_project($projectId);
    if ($gate === null) {
        api_v2_json_result(404, 'Security gate not found for project', null);
        return null;
    }
    $project = project_get((int) $gate['project_id']);
    if ($project === null) {
        api_v2_json_result(404, 'Project not found', null);
        return null;
    }
    rbac_authorize(api_rbac_user_id(), $permission, api_v2_project_resource($project), true);
    return $gate;
}

/**
 * Build the full gate view: gate + derived status + latest evaluation + conditions.
 *
 * @param array $gate
 * @return array
 */
function api_v2_security_gate_view(array $gate)
{
    $derived = security_gate_derived_status($gate);
    $evaluation = security_gate_latest_evaluation((int) $gate['id']);
    $conditions = [];
    $db = db_open();
    $stmt = $db->prepare('SELECT * FROM security_gate_conditions WHERE gate_id = :gate_id ORDER BY id ASC');
    $stmt->bindParam(':gate_id', $gate['id'], PDO::PARAM_INT);
    $stmt->execute();
    $conditions = $stmt->fetchAll(PDO::FETCH_ASSOC);
    db_close($db);
    return [
        'gate'            => $gate,
        'derived_status'  => $derived,
        'latest_evaluation' => $evaluation,
        'conditions'      => $conditions,
    ];
}

/***************************************************
 * GET /api/v2/projects/{id}/security-gate          *
 ***************************************************/
function api_v2_project_security_gate_get()
{
    api_v2_check_permission('project.security_gate.view');
    $gate = api_v2_security_gate_context('project.security_gate.view');
    if ($gate === null) {
        return;
    }
    api_v2_json_result(200, 'SUCCESS', api_v2_security_gate_view($gate));
}

/***************************************************
 * POST /api/v2/projects/{id}/security-gate         *
 * (create the gate; idempotent per project)        *
 ***************************************************/
function api_v2_project_security_gate_create()
{
    api_v2_check_permission('project.security_gate.review');
    $projectId = api_v2_project_resolve_id();
    $project = project_get($projectId);
    if ($project === null) {
        api_v2_json_result(404, 'Project not found', null);
        return;
    }
    rbac_authorize(api_rbac_user_id(), 'project.security_gate.review', api_v2_project_resource($project), true);
    $result = security_gate_create(api_rbac_user_id(), $projectId, (int) get_param('POST', 'policy_id', 0) ?: null);
    if (($result['error'] ?? null) !== null) {
        api_v2_json_result(400, $result['error'], null);
        return;
    }
    api_v2_json_result(200, 'SUCCESS', ['gate_id' => $result['id'], 'duplicate' => $result['duplicate'] ?? false]);
}

/***************************************************
 * POST /api/v2/projects/{id}/security-gate/evaluate *
 ***************************************************/
function api_v2_project_security_gate_evaluate()
{
    api_v2_check_permission('project.security_gate.evaluate');
    $gate = api_v2_security_gate_context('project.security_gate.evaluate');
    if ($gate === null) {
        return;
    }
    $result = security_gate_evaluate(api_rbac_user_id(), (int) $gate['id']);
    if (($result['error'] ?? null) !== null) {
        api_v2_json_result(400, $result['error'], null);
        return;
    }
    api_v2_json_result(200, 'SUCCESS', ['evaluation' => $result['evaluation']]);
}

/***************************************************
 * POST /api/v2/projects/{id}/security-gate/submit  *
 ***************************************************/
function api_v2_project_security_gate_submit()
{
    api_v2_check_permission('project.security_gate.review');
    $gate = api_v2_security_gate_context('project.security_gate.review');
    if ($gate === null) {
        return;
    }
    $result = security_gate_request_review(api_rbac_user_id(), (int) $gate['id']);
    if (!($result['success'] ?? false)) {
        api_v2_json_result(400, $result['error'] ?? 'Failed to submit gate for review', null);
        return;
    }
    api_v2_json_result(200, 'SUCCESS', ['gate_id' => (int) $gate['id']]);
}

/***************************************************
 * POST /api/v2/projects/{id}/security-gate/start-review *
 ***************************************************/
function api_v2_project_security_gate_start_review()
{
    api_v2_check_permission('project.security_gate.review');
    $gate = api_v2_security_gate_context('project.security_gate.review');
    if ($gate === null) {
        return;
    }
    $result = security_gate_start_review(api_rbac_user_id(), (int) $gate['id']);
    if (!($result['success'] ?? false)) {
        api_v2_json_result(400, $result['error'] ?? 'Failed to start review', null);
        return;
    }
    api_v2_json_result(200, 'SUCCESS', ['gate_id' => (int) $gate['id']]);
}

/***************************************************
 * POST /api/v2/projects/{id}/security-gate/approve *
 ***************************************************/
function api_v2_project_security_gate_approve()
{
    api_v2_check_permission('project.security_gate.approve');
    $gate = api_v2_security_gate_context('project.security_gate.approve');
    if ($gate === null) {
        return;
    }
    $result = security_gate_approve(
        api_rbac_user_id(),
        (int) $gate['id'],
        (string) get_param('POST', 'rationale', '')
    );
    if (!($result['success'] ?? false)) {
        api_v2_json_result(400, $result['error'] ?? 'Failed to approve gate', null);
        return;
    }
    api_v2_json_result(200, 'SUCCESS', ['gate_id' => (int) $gate['id']]);
}

/***************************************************
 * POST /api/v2/projects/{id}/security-gate/conditional *
 ***************************************************/
function api_v2_project_security_gate_conditional()
{
    api_v2_check_permission('project.security_gate.approve');
    $gate = api_v2_security_gate_context('project.security_gate.approve');
    if ($gate === null) {
        return;
    }
    $conditionsRaw = (string) get_param('POST', 'conditions', '[]');
    $conditions = json_decode($conditionsRaw, true);
    if (!is_array($conditions)) {
        api_v2_json_result(400, 'conditions must be a JSON array', null);
        return;
    }
    $result = security_gate_conditional(
        api_rbac_user_id(),
        (int) $gate['id'],
        (string) get_param('POST', 'rationale', ''),
        $conditions
    );
    if (!($result['success'] ?? false)) {
        api_v2_json_result(400, $result['error'] ?? 'Failed conditional pass', null);
        return;
    }
    api_v2_json_result(200, 'SUCCESS', ['gate_id' => (int) $gate['id']]);
}

/***************************************************
 * POST /api/v2/projects/{id}/security-gate/block   *
 ***************************************************/
function api_v2_project_security_gate_block()
{
    api_v2_check_permission('project.security_gate.approve');
    $gate = api_v2_security_gate_context('project.security_gate.approve');
    if ($gate === null) {
        return;
    }
    $result = security_gate_block(
        api_rbac_user_id(),
        (int) $gate['id'],
        (string) get_param('POST', 'rationale', '')
    );
    if (!($result['success'] ?? false)) {
        api_v2_json_result(400, $result['error'] ?? 'Failed to block gate', null);
        return;
    }
    api_v2_json_result(200, 'SUCCESS', ['gate_id' => (int) $gate['id']]);
}

/***************************************************
 * POST /api/v2/projects/{id}/security-gate/override *
 ***************************************************/
function api_v2_project_security_gate_override()
{
    api_v2_check_permission('project.security_gate.override');
    $gate = api_v2_security_gate_context('project.security_gate.override');
    if ($gate === null) {
        return;
    }
    $result = security_gate_override(
        api_rbac_user_id(),
        (int) $gate['id'],
        (string) get_param('POST', 'rationale', '')
    );
    if (!($result['success'] ?? false)) {
        api_v2_json_result(400, $result['error'] ?? 'Failed override', null);
        return;
    }
    api_v2_json_result(200, 'SUCCESS', ['gate_id' => (int) $gate['id']]);
}

/***************************************************
 * POST /api/v2/projects/{id}/security-gate/reopen  *
 ***************************************************/
function api_v2_project_security_gate_reopen()
{
    api_v2_check_permission('project.security_gate.review');
    $gate = api_v2_security_gate_context('project.security_gate.review');
    if ($gate === null) {
        return;
    }
    $result = security_gate_reopen(
        api_rbac_user_id(),
        (int) $gate['id'],
        (string) get_param('POST', 'rationale', '')
    );
    if (!($result['success'] ?? false)) {
        api_v2_json_result(400, $result['error'] ?? 'Failed to reopen gate', null);
        return;
    }
    api_v2_json_result(200, 'SUCCESS', ['gate_id' => (int) $gate['id']]);
}