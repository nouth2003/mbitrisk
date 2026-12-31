<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * Project Management MVP — Measures JSON API.
 *
 * GET:
 *   ?action=list&project_id=...&risk_id=...&control_id=...
 *   ?action=get&project_id=...&risk_id=...&control_id=...&measure_id=...
 *   ?action=audit&project_id=...&risk_id=...&control_id=...&measure_id=...
 *
 * POST (requires project.update + CSRF):
 *   action=create | update | delete | override_primary | restore_inheritance |
 *          add_supporting_team | remove_supporting_team
 */

require_once __DIR__ . '/../includes/bootstrap.php';

$uid = Mvp\initSession(true);
Mvp\requireApiAccess($uid, 'project.view');

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

if ($method === 'GET') {
    $action = (string) ($_GET['action'] ?? 'list');
    $projectId = (int) ($_GET['project_id'] ?? 0);
    $riskId = (int) ($_GET['risk_id'] ?? 0);
    $controlId = (int) ($_GET['control_id'] ?? 0);

    $controlRes = Mvp\ProjectControlService::resolve($uid, $projectId, $riskId, $controlId);
    if (!$controlRes['ok']) {
        Mvp\jsonOut(['ok' => false, 'error' => $controlRes['error']], 404);
    }

    if ($action === 'list') {
        Mvp\jsonOut([
            'ok' => true,
            'measures' => Mvp\ProjectMeasureService::list($uid, $projectId, $riskId, $controlId),
        ]);
    }

    $measureId = (int) ($_GET['measure_id'] ?? 0);
    $measureRes = Mvp\ProjectMeasureService::resolve($uid, $projectId, $riskId, $controlId, $measureId);
    if (!$measureRes['ok']) {
        Mvp\jsonOut(['ok' => false, 'error' => $measureRes['error']], 404);
    }

    if ($action === 'get') {
        Mvp\jsonOut([
            'ok' => true,
            'measure' => $measureRes['measure'],
            'teams' => Mvp\ProjectMeasureService::teams($measureId),
            'audit' => Mvp\ProjectControlAuditService::listForObject('measure', $measureId, 50),
        ]);
    }

    if ($action === 'audit') {
        Mvp\jsonOut([
            'ok' => true,
            'audit' => Mvp\ProjectControlAuditService::listForObject('measure', $measureId, 50),
        ]);
    }

    Mvp\jsonOut(['ok' => false, 'error' => 'Unknown action'], 400);
}

if ($method === 'POST') {
    Mvp\requireApiAccess($uid, 'project.update');
    $input = Mvp\requestInput();
    Mvp\requireApiCsrf(isset($input['csrf_token']) ? (string) $input['csrf_token'] : null);

    $action = (string) ($input['action'] ?? '');
    $projectId = (int) ($input['project_id'] ?? 0);
    $riskId = (int) ($input['risk_id'] ?? 0);
    $controlId = (int) ($input['control_id'] ?? 0);
    $measureId = (int) ($input['measure_id'] ?? 0);
    $teamId = (int) ($input['team_id'] ?? 0);

    switch ($action) {
        case 'create':
            $res = Mvp\ProjectMeasureService::create($uid, $projectId, $riskId, $controlId, [
                'measure_name' => (string) ($input['measure_name'] ?? ''),
                'measure_description' => (string) ($input['measure_description'] ?? ''),
                'status' => (string) ($input['status'] ?? 'draft'),
                'sort_order' => (int) ($input['sort_order'] ?? 0),
            ]);
            break;
        case 'update':
            $res = Mvp\ProjectMeasureService::update($uid, $projectId, $riskId, $controlId, $measureId, [
                'measure_name' => (string) ($input['measure_name'] ?? ''),
                'measure_description' => (string) ($input['measure_description'] ?? ''),
                'status' => (string) ($input['status'] ?? 'draft'),
                'sort_order' => (int) ($input['sort_order'] ?? 0),
            ]);
            break;
        case 'delete':
            $res = Mvp\ProjectMeasureService::delete($uid, $projectId, $riskId, $controlId, $measureId);
            break;
        case 'override_primary':
            $res = Mvp\ProjectMeasureService::overridePrimary($uid, $projectId, $riskId, $controlId, $measureId, $teamId);
            break;
        case 'restore_inheritance':
            $res = Mvp\ProjectMeasureService::restoreInheritance($uid, $projectId, $riskId, $controlId, $measureId);
            break;
        case 'add_supporting_team':
            $res = Mvp\ProjectMeasureService::addSupportingTeam($uid, $projectId, $riskId, $controlId, $measureId, $teamId);
            break;
        case 'remove_supporting_team':
            $res = Mvp\ProjectMeasureService::removeSupportingTeam($uid, $projectId, $riskId, $controlId, $measureId, $teamId);
            break;
        default:
            Mvp\jsonOut(['ok' => false, 'error' => 'Unknown action'], 400);
    }

    Mvp\jsonOut($res, !empty($res['ok']) ? 200 : 422);
}

Mvp\jsonOut(['ok' => false, 'error' => 'Method not allowed'], 405);
