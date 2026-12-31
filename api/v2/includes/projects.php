<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

// Include required functions file
require_once(realpath(__DIR__ . '/api.php'));
require_once(realpath(__DIR__ . '/../../../includes/functions.php'));
require_once(realpath(__DIR__ . '/../../../includes/rbac_unified.php'));
require_once(realpath(__DIR__ . '/../../../includes/project_security.php'));
require_once(realpath(__DIR__ . '/../../../includes/project_intake.php'));
require_once(realpath(__DIR__ . '/../../../includes/project_assessment.php'));
require_once(realpath(__DIR__ . '/../../../includes/project_findings.php'));

require_once(language_file());

/**
 * Extract a path parameter from the Leaf router.
 *
 * Leaf exposes path params positionally (e.g. /projects/{id}/findings/{fid}
 * -> params[0] = project id, params[1] = finding id), so named lookup is
 * attempted first with a positional fallback.
 *
 * @param string $name 'id' | 'assessment_id' | 'finding_id' | 'remediation_id'
 * @return string|null
 */
function api_v2_project_path_param($name)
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
            $position = ['id' => 0, 'assessment_id' => 1, 'finding_id' => 1, 'remediation_id' => 2][$name] ?? -1;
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
 * Resolve the project id for the current request (path param > query param).
 *
 * @return int
 */
function api_v2_project_resolve_id()
{
    $pathId = api_v2_project_path_param('id');
    if ($pathId !== null && $pathId !== '') {
        return (int) $pathId;
    }
    return (int) get_param('GET', 'id', 0);
}

/**
 * Scope resource array for rbac_authorize scope enforcement.
 *
 * @param array|null $project project row or null
 * @return array
 */
function api_v2_project_resource($project)
{
    if (empty($project)) {
        return ['id' => 0, 'center_id' => 0, 'team_id' => 0];
    }
    return [
        'id'        => (int) ($project['value'] ?? 0),
        'center_id' => (int) ($project['center_id'] ?? 0),
        'team_id'   => (int) ($project['team_id'] ?? 0),
    ];
}

/***********************************
 * GET /api/v2/projects            *
 ***********************************/
function api_v2_projects_list()
{
    $uid = (int) (api_rbac_user_id());
    api_v2_check_permission('project.view');

    $filters = [
        'lifecycle_stage' => get_param('GET', 'lifecycle_stage', ''),
        'center_id'       => get_param('GET', 'center_id', ''),
        'team_id'         => get_param('GET', 'team_id', ''),
        'search'          => get_param('GET', 'search', ''),
    ];

    // Project Management listing: paginated + server-side filtered/sorted.
    $page = (int) get_param('GET', 'page', 0);
    if ($page > 0) {
        $filters['classification'] = get_param('GET', 'classification', '');
        $filters['project_type']   = get_param('GET', 'project_type', '');
        $filters['project_owner']  = get_param('GET', 'project_owner', '');
        $result = project_list_management(
            $uid,
            $filters,
            $page,
            (int) get_param('GET', 'page_size', 50),
            (string) get_param('GET', 'sort', 'value'),
            (string) get_param('GET', 'direction', 'asc')
        );
        api_v2_json_result(200, 'SUCCESS', [
            'projects'   => $result['projects'],
            'pagination' => [
                'page'      => $result['page'],
                'page_size' => $result['page_size'],
                'total'     => $result['total'],
                'pages'     => $result['pages'],
            ],
            'filters' => $filters,
        ]);
        return;
    }

    $projects = project_list($uid, $filters);
    api_v2_json_result(200, 'SUCCESS', ['projects' => $projects]);
}

/***********************************
 * GET /api/v2/projects/{id}       *
 ***********************************/
function api_v2_projects_get()
{
    api_v2_check_permission('project.view');

    $project_id = api_v2_project_resolve_id();
    if ($project_id <= 0) {
        api_v2_json_result(400, 'Invalid project id', null);
        return;
    }
    $project = project_get($project_id);
    if ($project === null) {
        api_v2_json_result(404, 'Project not found', null);
        return;
    }
    // Object-level authorization (permission + scope).
    rbac_authorize(api_rbac_user_id(), 'project.view', api_v2_project_resource($project), true);

    api_v2_json_result(200, 'SUCCESS', ['project' => $project]);
}

/***********************************
 * POST /api/v2/projects           *
 ***********************************/
function api_v2_projects_create()
{
    api_v2_check_permission('project.create');

    $data = $_POST;
    $result = project_create(api_rbac_user_id(), $data);
    if (($result['error'] ?? null) !== null || ($result['id'] ?? 0) <= 0) {
        api_v2_json_result(400, $result['error'] ?? 'Failed to create project', null);
        return;
    }
    api_v2_json_result(200, 'SUCCESS', ['project_id' => $result['id']]);
}

/***********************************
 * PUT /api/v2/projects/{id}       *
 ***********************************/
function api_v2_projects_update()
{
    api_v2_check_permission('project.update');

    $project_id = api_v2_project_resolve_id();
    if ($project_id <= 0) {
        api_v2_json_result(400, 'Invalid project id', null);
        return;
    }
    $project = project_get($project_id);
    if ($project === null) {
        api_v2_json_result(404, 'Project not found', null);
        return;
    }
    rbac_authorize(api_rbac_user_id(), 'project.update', api_v2_project_resource($project), true);

    // Leaf router maps PUT body to a merged input; read via input() if present.
    $data = $_POST;
    if (empty($data) && function_exists('input')) {
        $parsed = input();
        if (is_array($parsed)) {
            $data = $parsed;
        }
    }

    $result = project_update(api_rbac_user_id(), $project_id, $data);
    if (!($result['success'] ?? false)) {
        api_v2_json_result(400, $result['error'] ?? 'Failed to update project', null);
        return;
    }
    api_v2_json_result(200, 'SUCCESS', ['project_id' => $project_id]);
}

/***********************************
 * DELETE /api/v2/projects/{id}    *
 ***********************************/
function api_v2_projects_delete()
{
    api_v2_check_permission('project.delete');

    $project_id = api_v2_project_resolve_id();
    if ($project_id <= 0) {
        api_v2_json_result(400, 'Invalid project id', null);
        return;
    }
    $project = project_get($project_id);
    if ($project === null) {
        api_v2_json_result(404, 'Project not found', null);
        return;
    }
    rbac_authorize(api_rbac_user_id(), 'project.delete', api_v2_project_resource($project), true);

    $result = project_delete(api_rbac_user_id(), $project_id);
    if (!($result['success'] ?? false)) {
        api_v2_json_result(400, $result['error'] ?? 'Failed to delete project', null);
        return;
    }
    api_v2_json_result(200, 'SUCCESS', ['deleted' => true]);
}

/********************************************
 * GET /api/v2/projects/{id}/assessments    *
 ********************************************/
function api_v2_project_assessments_list()
{
    api_v2_check_permission('project.assessment.view');

    $project_id = api_v2_project_resolve_id();
    $project = project_get($project_id);
    if ($project === null) {
        api_v2_json_result(404, 'Project not found', null);
        return;
    }
    rbac_authorize(api_rbac_user_id(), 'project.assessment.view', api_v2_project_resource($project), true);

    $assessments = project_assessment_list($project_id);
    api_v2_json_result(200, 'SUCCESS', ['assessments' => $assessments]);
}

/***************************************************
 * GET /api/v2/projects/{id}/assessments/{aid}     *
 ***************************************************/
function api_v2_project_assessment_get()
{
    api_v2_check_permission('project.assessment.view');

    $project_id = api_v2_project_resolve_id();
    $assessment_id = (int) (api_v2_project_path_param('assessment_id') ?? get_param('GET', 'assessment_id', 0));
    $project = project_get($project_id);
    if ($project === null) {
        api_v2_json_result(404, 'Project not found', null);
        return;
    }
    rbac_authorize(api_rbac_user_id(), 'project.assessment.view', api_v2_project_resource($project), true);

    $assessment = project_assessment_get($assessment_id);
    if ($assessment === null || (int) $assessment['project_id'] !== (int) $project_id) {
        api_v2_json_result(404, 'Assessment not found for this project', null);
        return;
    }
    api_v2_json_result(200, 'SUCCESS', ['assessment' => $assessment]);
}

/********************************************
 * POST /api/v2/projects/{id}/assessments   *
 ********************************************/
function api_v2_project_assessment_create()
{
    api_v2_check_permission('project.assessment.create');

    $project_id = api_v2_project_resolve_id();
    $project = project_get($project_id);
    if ($project === null) {
        api_v2_json_result(404, 'Project not found', null);
        return;
    }
    rbac_authorize(api_rbac_user_id(), 'project.assessment.create', api_v2_project_resource($project), true);

    $result = project_assessment_create(api_rbac_user_id(), $project_id, $_POST);
    if (($result['error'] ?? null) !== null || ($result['id'] ?? 0) <= 0) {
        api_v2_json_result(400, $result['error'] ?? 'Failed to create assessment', null);
        return;
    }
    api_v2_json_result(200, 'SUCCESS', ['assessment_id' => $result['id']]);
}

/*****************************************************
 * PUT /api/v2/projects/{id}/assessments/{aid}       *
 *****************************************************/
function api_v2_project_assessment_update()
{
    api_v2_check_permission('project.assessment.update');

    $project_id = api_v2_project_resolve_id();
    $assessment_id = (int) (api_v2_project_path_param('assessment_id') ?? get_param('POST', 'assessment_id', 0));
    $project = project_get($project_id);
    if ($project === null) {
        api_v2_json_result(404, 'Project not found', null);
        return;
    }
    rbac_authorize(api_rbac_user_id(), 'project.assessment.update', api_v2_project_resource($project), true);

    $assessment = project_assessment_get($assessment_id);
    if ($assessment === null || (int) $assessment['project_id'] !== (int) $project_id) {
        api_v2_json_result(404, 'Assessment not found for this project', null);
        return;
    }

    $data = $_POST;
    if (empty($data) && function_exists('input')) {
        $parsed = input();
        if (is_array($parsed)) {
            $data = $parsed;
        }
    }

    $result = project_assessment_update(api_rbac_user_id(), $assessment_id, $data);
    if (!($result['success'] ?? false)) {
        api_v2_json_result(400, $result['error'] ?? 'Failed to update assessment', null);
        return;
    }
    api_v2_json_result(200, 'SUCCESS', ['assessment_id' => $assessment_id]);
}

/***********************************************************
 * POST /api/v2/projects/{id}/assessments/{aid}/submit     *
 ***********************************************************/
function api_v2_project_assessment_submit()
{
    api_v2_check_permission('project.assessment.submit');

    $project_id = api_v2_project_resolve_id();
    $assessment_id = (int) (api_v2_project_path_param('assessment_id') ?? get_param('POST', 'assessment_id', 0));
    $project = project_get($project_id);
    if ($project === null) {
        api_v2_json_result(404, 'Project not found', null);
        return;
    }
    rbac_authorize(api_rbac_user_id(), 'project.assessment.submit', api_v2_project_resource($project), true);

    $assessment = project_assessment_get($assessment_id);
    if ($assessment === null || (int) $assessment['project_id'] !== (int) $project_id) {
        api_v2_json_result(404, 'Assessment not found for this project', null);
        return;
    }

    $result = project_assessment_submit(api_rbac_user_id(), $assessment_id);
    if (!($result['success'] ?? false)) {
        api_v2_json_result(400, $result['error'] ?? 'Failed to submit assessment', null);
        return;
    }
    api_v2_json_result(200, 'SUCCESS', ['assessment_id' => $assessment_id]);
}

/***************************************************
 * GET /api/v2/projects/classification-config      *
 ***************************************************/
function api_v2_project_classification_config()
{
    api_v2_check_permission('project.view');
    $config = project_intake_config();
    $validation = project_classification_config_validate();
    $config['validation'] = $validation;
    api_v2_json_result(200, 'SUCCESS', $config);
}

/***************************************************
 * GET /api/v2/projects/{id}/classification        *
 ***************************************************/
function api_v2_project_classification()
{
    api_v2_check_permission('project.view');

    $project_id = api_v2_project_resolve_id();
    $project = project_get($project_id);
    if ($project === null) {
        api_v2_json_result(404, 'Project not found', null);
        return;
    }
    rbac_authorize(api_rbac_user_id(), 'project.view', api_v2_project_resource($project), true);

    $explanation = json_decode((string) ($project['classification_rules'] ?? '[]'), true);
    api_v2_json_result(200, 'SUCCESS', [
        'project_id'              => $project_id,
        'calculated_classification' => $project['classification_calculated'] ?? null,
        'effective_classification'  => $project['security_classification'] ?? null,
        'override'                => $project['classification_override'] ?? null,
        'override_reason'         => $project['classification_override_reason'] ?? null,
        'override_by'             => (int) ($project['classification_override_by'] ?? 0),
        'override_at'             => $project['classification_override_at'] ?? null,
        'points'                  => (int) ($project['classification_points'] ?? 0),
        'config_fingerprint'      => $project['classification_config_fingerprint'] ?? null,
        'explanation'             => $explanation,
    ]);
}

/***************************************************
 * POST /api/v2/projects/{id}/classify             *
 ***************************************************/
function api_v2_project_classify()
{
    api_v2_check_permission('project.update');

    $project_id = api_v2_project_resolve_id();
    $project = project_get($project_id);
    if ($project === null) {
        api_v2_json_result(404, 'Project not found', null);
        return;
    }
    rbac_authorize(api_rbac_user_id(), 'project.update', api_v2_project_resource($project), true);

    $result = project_reclassify($project_id);
    $project = project_get($project_id);
    api_v2_json_result(200, 'SUCCESS', [
        'classification'          => $project['security_classification'] ?? null,
        'points'                  => (int) ($project['classification_points'] ?? 0),
        'override'                => $project['classification_override'] ?? null,
        'recomputed'              => $result,
    ]);
}

/***************************************************
 * POST /api/v2/projects/{id}/classification-override
 ***************************************************/
function api_v2_project_classification_override()
{
    api_v2_check_permission('project.update');

    $project_id = api_v2_project_resolve_id();
    $project = project_get($project_id);
    if ($project === null) {
        api_v2_json_result(404, 'Project not found', null);
        return;
    }
    rbac_authorize(api_rbac_user_id(), 'project.update', api_v2_project_resource($project), true);

    $tier = (string) (get_param('POST', 'tier', ''));
    $reason = (string) (get_param('POST', 'reason', ''));
    $result = project_set_classification_override(api_rbac_user_id(), $project_id, $tier, $reason);
    if (!($result['success'] ?? false)) {
        api_v2_json_result(400, $result['error'] ?? 'Failed to set classification override', null);
        return;
    }
    $project = project_get($project_id);
    api_v2_json_result(200, 'SUCCESS', [
        'classification' => $project['security_classification'] ?? null,
        'override'       => $project['classification_override'] ?? null,
    ]);
}

/***************************************************
 * GET /api/v2/profiles                             *
 ***************************************************/
function api_v2_profiles_list()
{
    api_v2_check_permission('project.assessment.view');
    api_v2_json_result(200, 'SUCCESS', ['profiles' => project_profiles_list()]);
}

/***************************************************
 * GET /api/v2/projects/{id}/profiles              *
 ***************************************************/
function api_v2_project_profiles_get()
{
    api_v2_check_permission('project.assessment.view');
    $project_id = api_v2_project_resolve_id();
    $project = project_get($project_id);
    if ($project === null) {
        api_v2_json_result(404, 'Project not found', null);
        return;
    }
    rbac_authorize(api_rbac_user_id(), 'project.assessment.view', api_v2_project_resource($project), true);
    api_v2_json_result(200, 'SUCCESS', ['profiles' => project_get_profiles($project_id)]);
}

/***************************************************
 * PUT /api/v2/projects/{id}/profiles              *
 ***************************************************/
function api_v2_project_profiles_set()
{
    api_v2_check_permission('project.update');
    $project_id = api_v2_project_resolve_id();
    $project = project_get($project_id);
    if ($project === null) {
        api_v2_json_result(404, 'Project not found', null);
        return;
    }
    rbac_authorize(api_rbac_user_id(), 'project.update', api_v2_project_resource($project), true);

    $codes = get_param('POST', 'profiles', '');
    $codes = is_array($codes) ? $codes : ($codes === '' ? [] : explode(',', (string) $codes));
    $result = project_set_profiles($project_id, $codes);
    if (!($result['success'] ?? false)) {
        api_v2_json_result(400, $result['error'] ?? 'Failed to set profiles', null);
        return;
    }
    api_v2_json_result(200, 'SUCCESS', ['profiles' => project_get_profiles($project_id)]);
}

/***************************************************
 * GET /api/v2/project-assessment-templates         *
 ***************************************************/
function api_v2_project_assessment_templates_list()
{
    api_v2_check_permission('project.assessment.view');
    api_v2_json_result(200, 'SUCCESS', ['templates' => project_assessment_templates_list(true)]);
}

/***************************************************
 * GET /api/v2/project-assessment-templates/{id}    *
 ***************************************************/
function api_v2_project_assessment_templates_get()
{
    api_v2_check_permission('project.assessment.view');
    $templateId = (int) (api_v2_project_path_param('id') ?? get_param('GET', 'id', 0));
    $template = project_assessment_template_get($templateId);
    if ($template === null) {
        api_v2_json_result(404, 'Template not found', null);
        return;
    }
    api_v2_json_result(200, 'SUCCESS', ['template' => $template]);
}

/***************************************************
 * GET /api/v2/projects/{id}/assessments/{aid}/risks
 ***************************************************/
function api_v2_project_assessment_risks_list()
{
    api_v2_check_permission('project.assessment.view');
    $project_id = api_v2_project_resolve_id();
    $assessment_id = (int) (api_v2_project_path_param('assessment_id') ?? get_param('GET', 'assessment_id', 0));
    $project = project_get($project_id);
    if ($project === null) {
        api_v2_json_result(404, 'Project not found', null);
        return;
    }
    rbac_authorize(api_rbac_user_id(), 'project.assessment.view', api_v2_project_resource($project), true);

    $assessment = project_assessment_get($assessment_id);
    if ($assessment === null || (int) $assessment['project_id'] !== (int) $project_id) {
        api_v2_json_result(404, 'Assessment not found for this project', null);
        return;
    }
    api_v2_json_result(200, 'SUCCESS', ['risks' => project_assessment_risks($assessment_id)]);
}

/***************************************************
 * POST /api/v2/projects/{id}/assessments/{aid}/generate
 ***************************************************/
function api_v2_project_assessment_generate()
{
    api_v2_check_permission('project.assessment.update');
    // Risk creation uses the canonical submit_risk(); require risk submission.
    api_rbac_require('submit_risks', 'Risk submission permission required');

    $project_id = api_v2_project_resolve_id();
    $assessment_id = (int) (api_v2_project_path_param('assessment_id') ?? get_param('POST', 'assessment_id', 0));
    $project = project_get($project_id);
    if ($project === null) {
        api_v2_json_result(404, 'Project not found', null);
        return;
    }
    rbac_authorize(api_rbac_user_id(), 'project.assessment.update', api_v2_project_resource($project), true);

    $assessment = project_assessment_get($assessment_id);
    if ($assessment === null || (int) $assessment['project_id'] !== (int) $project_id) {
        api_v2_json_result(404, 'Assessment not found for this project', null);
        return;
    }

    $result = project_assessment_generate_risks(api_rbac_user_id(), $assessment_id);
    if (($result['error'] ?? null) !== null) {
        api_v2_json_result(400, $result['error'], null);
        return;
    }
    api_v2_json_result(200, 'SUCCESS', $result);
}
/***************************************************
 * Project Findings & Remediation (Phase 4)        *
 ***************************************************/

/**
 * Load the parent project + finding and enforce permission + scope. Returns
 * null (after emitting the JSON error) on any failure; otherwise returns
 * ['project'=>..., 'finding'=>...].
 */
function api_v2_project_finding_context($viewPermission)
{
    $project_id = api_v2_project_resolve_id();
    $finding_id = (int) (api_v2_project_path_param('finding_id') ?? get_param('GET', 'finding_id', 0));
    $project = project_get($project_id);
    if ($project === null) {
        api_v2_json_result(404, 'Project not found', null);
        return null;
    }
    rbac_authorize(api_rbac_user_id(), $viewPermission, api_v2_project_resource($project), true);

    if ($finding_id > 0) {
        $finding = function_exists('finding_get') ? finding_get($finding_id) : null;
        if ($finding === null || (int) $finding['project_id'] !== (int) $project_id) {
            api_v2_json_result(404, 'Finding not found for this project', null);
            return null;
        }
        return ['project' => $project, 'finding' => $finding];
    }
    return ['project' => $project, 'finding' => null];
}

/***************************************************
 * GET /api/v2/projects/{id}/findings              *
 ***************************************************/
function api_v2_project_findings_list()
{
    api_v2_check_permission('project.finding.view');
    $project_id = api_v2_project_resolve_id();
    $project = project_get($project_id);
    if ($project === null) {
        api_v2_json_result(404, 'Project not found', null);
        return;
    }
    rbac_authorize(api_rbac_user_id(), 'project.finding.view', api_v2_project_resource($project), true);

    $filters = [
        'status'   => get_param('GET', 'status', ''),
        'severity' => get_param('GET', 'severity', ''),
        'owner_id' => get_param('GET', 'owner_id', ''),
    ];
    api_v2_json_result(200, 'SUCCESS', ['findings' => finding_list($project_id, $filters)]);
}

/***************************************************
 * POST /api/v2/projects/{id}/findings             *
 ***************************************************/
function api_v2_project_findings_create()
{
    api_v2_check_permission('project.finding.create');
    $project_id = api_v2_project_resolve_id();
    $project = project_get($project_id);
    if ($project === null) {
        api_v2_json_result(404, 'Project not found', null);
        return;
    }
    rbac_authorize(api_rbac_user_id(), 'project.finding.create', api_v2_project_resource($project), true);

    $result = finding_create(api_rbac_user_id(), $project_id, $_POST);
    if (($result['error'] ?? null) !== null || ($result['id'] ?? 0) <= 0) {
        api_v2_json_result(400, $result['error'] ?? 'Failed to create finding', null);
        return;
    }
    api_v2_json_result(200, 'SUCCESS', ['finding_id' => $result['id']]);
}

/***************************************************
 * GET /api/v2/projects/{id}/findings/{finding_id} *
 ***************************************************/
function api_v2_project_finding_get()
{
    api_v2_check_permission('project.finding.view');
    $ctx = api_v2_project_finding_context('project.finding.view');
    if ($ctx === null) {
        return;
    }
    $finding = $ctx['finding'];
    api_v2_json_result(200, 'SUCCESS', [
        'finding'      => $finding,
        'remediations' => finding_remediation_list((int) $finding['id']),
        'retests'      => finding_retests_list((int) $finding['id']),
    ]);
}

/***************************************************
 * PUT /api/v2/projects/{id}/findings/{finding_id} *
 ***************************************************/
function api_v2_project_finding_update()
{
    api_v2_check_permission('project.finding.update');
    $ctx = api_v2_project_finding_context('project.finding.update');
    if ($ctx === null) {
        return;
    }
    $finding = $ctx['finding'];

    $data = $_POST;
    if (empty($data) && function_exists('input')) {
        $parsed = input();
        if (is_array($parsed)) {
            $data = $parsed;
        }
    }
    $result = finding_update(api_rbac_user_id(), (int) $finding['id'], $data);
    if (!($result['success'] ?? false)) {
        api_v2_json_result(400, $result['error'] ?? 'Failed to update finding', null);
        return;
    }
    api_v2_json_result(200, 'SUCCESS', ['finding_id' => (int) $finding['id']]);
}

/***************************************************
 * POST /api/v2/projects/{id}/findings/{fid}/assign
 ***************************************************/
function api_v2_project_finding_assign()
{
    api_v2_check_permission('project.finding.assign');
    $ctx = api_v2_project_finding_context('project.finding.assign');
    if ($ctx === null) {
        return;
    }
    $ownerId = (int) get_param('POST', 'owner_id', 0);
    $result = finding_assign(api_rbac_user_id(), (int) $ctx['finding']['id'], $ownerId);
    if (!($result['success'] ?? false)) {
        api_v2_json_result(400, $result['error'] ?? 'Failed to assign finding', null);
        return;
    }
    api_v2_json_result(200, 'SUCCESS', ['finding_id' => (int) $ctx['finding']['id']]);
}

/***************************************************
 * POST /api/v2/projects/{id}/findings/{fid}/remediation
 ***************************************************/
function api_v2_project_finding_remediation_create()
{
    api_v2_check_permission('project.finding.update');
    $ctx = api_v2_project_finding_context('project.finding.update');
    if ($ctx === null) {
        return;
    }
    $result = finding_remediation_create(api_rbac_user_id(), (int) $ctx['finding']['id'], $_POST);
    if (($result['error'] ?? null) !== null || ($result['id'] ?? 0) <= 0) {
        api_v2_json_result(400, $result['error'] ?? 'Failed to create remediation', null);
        return;
    }
    api_v2_json_result(200, 'SUCCESS', ['remediation_id' => $result['id']]);
}

/***************************************************
 * PUT /api/v2/projects/{id}/findings/{fid}/remediation/{rid}
 ***************************************************/
function api_v2_project_finding_remediation_update()
{
    api_v2_check_permission('project.finding.update');
    $ctx = api_v2_project_finding_context('project.finding.update');
    if ($ctx === null) {
        return;
    }
    $remediationId = (int) (api_v2_project_path_param('remediation_id') ?? get_param('POST', 'remediation_id', 0));
    $data = $_POST;
    if (empty($data) && function_exists('input')) {
        $parsed = input();
        if (is_array($parsed)) {
            $data = $parsed;
        }
    }
    $result = finding_remediation_update(api_rbac_user_id(), $remediationId, $data);
    if (!($result['success'] ?? false)) {
        api_v2_json_result(400, $result['error'] ?? 'Failed to update remediation', null);
        return;
    }
    api_v2_json_result(200, 'SUCCESS', ['remediation_id' => $remediationId]);
}

/***************************************************
 * POST /api/v2/projects/{id}/findings/{fid}/retest
 ***************************************************/
function api_v2_project_finding_retest()
{
    api_v2_check_permission('project.finding.retest');
    $ctx = api_v2_project_finding_context('project.finding.retest');
    if ($ctx === null) {
        return;
    }
    $result = finding_retest(api_rbac_user_id(), (int) $ctx['finding']['id'], (string) get_param('POST', 'result', ''), (string) get_param('POST', 'comment', ''));
    if (!($result['success'] ?? false)) {
        api_v2_json_result(400, $result['error'] ?? 'Failed to record retest', null);
        return;
    }
    api_v2_json_result(200, 'SUCCESS', ['finding_id' => (int) $ctx['finding']['id']]);
}

/***************************************************
 * POST /api/v2/projects/{id}/findings/{fid}/review
 ***************************************************/
function api_v2_project_finding_review()
{
    api_v2_check_permission('project.finding.close');
    $ctx = api_v2_project_finding_context('project.finding.close');
    if ($ctx === null) {
        return;
    }
    $result = finding_review(api_rbac_user_id(), (int) $ctx['finding']['id'], (string) get_param('POST', 'decision', ''), (string) get_param('POST', 'comment', ''));
    if (!($result['success'] ?? false)) {
        api_v2_json_result(400, $result['error'] ?? 'Failed to review finding', null);
        return;
    }
    api_v2_json_result(200, 'SUCCESS', ['finding_id' => (int) $ctx['finding']['id']]);
}

/***************************************************
 * POST /api/v2/projects/{id}/findings/{fid}/close
 ***************************************************/
function api_v2_project_finding_close()
{
    api_v2_check_permission('project.finding.close');
    $ctx = api_v2_project_finding_context('project.finding.close');
    if ($ctx === null) {
        return;
    }
    $result = finding_close(api_rbac_user_id(), (int) $ctx['finding']['id'], (string) get_param('POST', 'comment', ''));
    if (!($result['success'] ?? false)) {
        api_v2_json_result(400, $result['error'] ?? 'Failed to close finding', null);
        return;
    }
    api_v2_json_result(200, 'SUCCESS', ['finding_id' => (int) $ctx['finding']['id']]);
}

/***************************************************
 * POST /api/v2/projects/{id}/findings/{fid}/reopen
 ***************************************************/
function api_v2_project_finding_reopen()
{
    api_v2_check_permission('project.finding.close');
    $ctx = api_v2_project_finding_context('project.finding.close');
    if ($ctx === null) {
        return;
    }
    $result = finding_reopen(api_rbac_user_id(), (int) $ctx['finding']['id'], (string) get_param('POST', 'comment', ''));
    if (!($result['success'] ?? false)) {
        api_v2_json_result(400, $result['error'] ?? 'Failed to reopen finding', null);
        return;
    }
    api_v2_json_result(200, 'SUCCESS', ['finding_id' => (int) $ctx['finding']['id']]);
}

/***************************************************
 * POST /api/v2/projects/{id}/findings/{fid}/evidence (multipart)
 ***************************************************/
function api_v2_project_finding_evidence()
{
    api_v2_check_permission('project.finding.update');
    $ctx = api_v2_project_finding_context('project.finding.update');
    if ($ctx === null) {
        return;
    }
    $findingId = (int) $ctx['finding']['id'];

    if (empty($_FILES['file'])) {
        api_v2_json_result(400, 'No file uploaded (field "file")', null);
        return;
    }
    list($status, $fileIds, $errors) = upload_compliance_files($findingId, 'finding', $_FILES['file']);
    if (!empty($errors)) {
        api_v2_json_result(400, implode('; ', array_unique($errors)), null);
        return;
    }
    finding_audit($findingId, api_rbac_user_id(), 'evidence_uploaded', null, ['file_ids' => $fileIds]);
    api_v2_json_result(200, 'SUCCESS', ['file_ids' => $fileIds]);
}
