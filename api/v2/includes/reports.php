<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

// Include required functions file
require_once(realpath(__DIR__ . '/api.php'));
require_once(realpath(__DIR__ . '/../../../includes/functions.php'));
require_once(realpath(__DIR__ . '/../../../includes/rbac_unified.php'));
require_once(realpath(__DIR__ . '/../../../includes/project_security.php'));
require_once(realpath(__DIR__ . '/../../../includes/security_reporting.php'));

require_once(language_file());

/**
 * Report module gate: requires project.view (project-scoped reporting).
 */
function api_v2_report_guard()
{
    api_v2_check_permission('project.view');
    return api_rbac_user_id();
}

/**
 * Build a report response envelope.
 *
 * @param array $report
 * @return void
 */
function api_v2_report_json(array $report)
{
    $report['filters'] = $report['filters'] ?? [];
    $report['generated_at'] = $report['generated_at'] ?? date('Y-m-d H:i:s');
    api_v2_json_result(200, 'SUCCESS', $report);
}

/**
 * Whether the request asks for CSV export.
 *
 * @return bool
 */
function api_v2_report_wants_csv()
{
    return strtolower((string) get_param('GET', 'export', '')) === 'csv';
}

/**
 * Generic project-scope report filters from request query.
 *
 * @return array
 */
function api_v2_report_filters_scope()
{
    return [
        'center_id' => get_param('GET', 'center_id', ''),
        'team_id'   => get_param('GET', 'team_id', ''),
    ];
}

/***************************************************
 * GET /api/v2/reports/portfolio-security           *
 ***************************************************/
function api_v2_report_portfolio_security()
{
    $uid = api_v2_report_guard();
    $filters = array_merge(api_v2_report_filters_scope(), [
        'lifecycle_stage' => get_param('GET', 'lifecycle_stage', ''),
        'classification'  => get_param('GET', 'classification', ''),
    ]);
    api_v2_report_json(security_report_portfolio($uid, $filters));
}

/***************************************************
 * GET /api/v2/reports/projects                     *
 ***************************************************/
function api_v2_report_projects()
{
    $uid = api_v2_report_guard();
    $filters = array_merge(api_v2_report_filters_scope(), [
        'lifecycle_stage'   => get_param('GET', 'lifecycle_stage', ''),
        'classification'    => get_param('GET', 'classification', ''),
        'gate_state'        => get_param('GET', 'gate_state', ''),
        'monitoring_status' => get_param('GET', 'monitoring_status', ''),
        'search'            => get_param('GET', 'search', ''),
    ]);
    $page = security_report_parse_page($_GET);
    $sort = security_report_parse_sort($_GET, [
        'value'           => 'p.value',
        'name'            => 'p.name',
        'lifecycle_stage' => 'p.lifecycle_stage',
        'classification'  => 'p.security_classification',
    ], 'value');
    $report = security_report_projects($uid, $filters, $page, $sort);
    if (api_v2_report_wants_csv()) {
        security_report_stream_csv($report, 'projects.csv');
    }
    api_v2_report_json($report);
}

/***************************************************
 * GET /api/v2/reports/project-security/{id}        *
 ***************************************************/
function api_v2_report_project_security()
{
    $uid = api_v2_report_guard();
    $projectId = (int) (api_v2_project_path_param('id') ?? get_param('GET', 'id', 0));
    $project = project_get($projectId);
    if ($project === null) {
        api_v2_json_result(404, 'Project not found', null);
        return;
    }
    // Object-level scope: never leak an out-of-scope project.
    rbac_authorize($uid, 'project.view', api_v2_project_resource($project), true);
    $report = security_report_project_posture($uid, $projectId);
    if (isset($report['error'])) {
        api_v2_json_result(403, $report['error'], null);
        return;
    }
    api_v2_json_result(200, 'SUCCESS', $report);
}

/***************************************************
 * GET /api/v2/reports/risks                        *
 ***************************************************/
function api_v2_report_risks()
{
    $uid = api_v2_report_guard();
    $filters = array_merge(api_v2_report_filters_scope(), [
        'project_id' => get_param('GET', 'project_id', ''),
        'risk_level' => get_param('GET', 'risk_level', ''),
        'status'     => get_param('GET', 'status', ''),
        'owner'      => get_param('GET', 'owner', ''),
    ]);
    $page = security_report_parse_page($_GET);
    $sort = security_report_parse_sort($_GET, [
        'id'             => 'r.id',
        'subject'        => 'r.subject',
        'status'         => 'r.status',
        'inherent_risk'  => 'rs.calculated_risk',
        'current_risk'   => 'rs.current_risk',
        'target_risk'    => 'rs.target_risk',
        'submission_date' => 'r.submission_date',
        'project'        => 'p.value',
    ], 'id');
    $report = security_report_risks($uid, $filters, $page, $sort);
    if (api_v2_report_wants_csv()) {
        security_report_stream_csv($report, 'risks.csv');
    }
    api_v2_report_json($report);
}

/***************************************************
 * GET /api/v2/reports/controls-ce                  *
 ***************************************************/
function api_v2_report_controls_ce()
{
    $uid = api_v2_report_guard();
    api_v2_report_json(security_report_controls_ce($uid, api_v2_report_filters_scope()));
}

/***************************************************
 * GET /api/v2/reports/compliance                   *
 ***************************************************/
function api_v2_report_compliance()
{
    $uid = api_v2_report_guard();
    $filters = array_merge(api_v2_report_filters_scope(), ['status' => get_param('GET', 'status', '')]);
    $report = security_report_compliance($uid, $filters);
    if (api_v2_report_wants_csv()) {
        security_report_stream_csv($report, 'compliance.csv');
    }
    api_v2_report_json($report);
}

/***************************************************
 * GET /api/v2/reports/findings                     *
 ***************************************************/
function api_v2_report_findings()
{
    $uid = api_v2_report_guard();
    $filters = array_merge(api_v2_report_filters_scope(), [
        'severity' => get_param('GET', 'severity', ''),
        'status'   => get_param('GET', 'status', ''),
    ]);
    $report = security_report_findings($uid, $filters);
    if (api_v2_report_wants_csv()) {
        security_report_stream_csv($report, 'findings.csv');
    }
    api_v2_report_json($report);
}

/***************************************************
 * GET /api/v2/reports/reconciliations              *
 ***************************************************/
function api_v2_report_reconciliations()
{
    $uid = api_v2_report_guard();
    api_v2_report_json(security_report_reconciliations($uid, api_v2_report_filters_scope()));
}

/***************************************************
 * GET /api/v2/reports/security-gates               *
 ***************************************************/
function api_v2_report_security_gates()
{
    $uid = api_v2_report_guard();
    $filters = array_merge(api_v2_report_filters_scope(), ['state' => get_param('GET', 'state', '')]);
    api_v2_report_json(security_report_gates($uid, $filters));
}

/***************************************************
 * GET /api/v2/reports/monitoring                   *
 ***************************************************/
function api_v2_report_monitoring()
{
    $uid = api_v2_report_guard();
    $filters = array_merge(api_v2_report_filters_scope(), ['status' => get_param('GET', 'status', '')]);
    api_v2_report_json(security_report_monitoring($uid, $filters));
}

/***************************************************
 * GET /api/v2/reports/exceptions                   *
 ***************************************************/
function api_v2_report_exceptions()
{
    $uid = api_v2_report_guard();
    api_v2_report_json(security_report_exceptions($uid, api_v2_report_filters_scope()));
}