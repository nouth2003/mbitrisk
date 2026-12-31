<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * Project Management MVP — Controls JSON API.
 *
 * GET:
 *   ?action=library_search&q=...&limit=25
 *   ?action=list&project_id=...&risk_id=...
 *   ?action=get&project_id=...&risk_id=...&control_id=...
 *   ?action=audit&project_id=...&risk_id=...&control_id=...
 *
 * POST (requires project.update + CSRF):
 *   action=assign_library | create_local | update_local | delete_control |
 *          set_primary_team | add_supporting_team | remove_supporting_team
 */

require_once __DIR__ . '/../includes/bootstrap.php';

$uid = Mvp\initSession(true);
Mvp\requireApiAccess($uid, 'project.view');

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

if ($method === 'GET') {
    $action = (string) ($_GET['action'] ?? 'list');

    if ($action === 'library_search') {
        $term = (string) ($_GET['q'] ?? '');
        $limit = (int) ($_GET['limit'] ?? 25);
        $rows = Mvp\ProjectControlService::librarySearch($term, $limit);
        Mvp\jsonOut(['ok' => true, 'controls' => $rows]);
    }

    $projectId = (int) ($_GET['project_id'] ?? 0);
    $riskId = (int) ($_GET['risk_id'] ?? 0);
    $access = Mvp\ProjectAccessService::resolve($uid, $projectId);
    if (!$access['ok']) {
        Mvp\jsonOut(['ok' => false, 'error' => $access['error']], 403);
    }
    if (Mvp\ProjectRiskService::get($uid, $projectId, $riskId) === null) {
        Mvp\jsonOut(['ok' => false, 'error' => 'Risk is not validly linked to this project'], 404);
    }

    if ($action === 'list') {
        $rows = Mvp\ProjectControlService::listForRisk($uid, $projectId, $riskId);
        Mvp\jsonOut(['ok' => true, 'controls' => $rows]);
    }

    $controlId = (int) ($_GET['control_id'] ?? 0);
    $resolved = Mvp\ProjectControlService::resolve($uid, $projectId, $riskId, $controlId);
    if (!$resolved['ok']) {
        Mvp\jsonOut(['ok' => false, 'error' => $resolved['error']], 404);
    }

    if ($action === 'get') {
        Mvp\jsonOut([
            'ok' => true,
            'control' => $resolved['control'],
            'teams' => Mvp\ProjectControlService::teams($controlId),
            'measures' => Mvp\ProjectMeasureService::list($uid, $projectId, $riskId, $controlId),
            'audit' => Mvp\ProjectControlAuditService::listForObject('control', $controlId, 50),
        ]);
    }

    if ($action === 'audit') {
        Mvp\jsonOut([
            'ok' => true,
            'audit' => Mvp\ProjectControlAuditService::listForObject('control', $controlId, 50),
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
    $teamId = (int) ($input['team_id'] ?? 0);

    switch ($action) {
        case 'assign_library':
            $res = Mvp\ProjectControlService::assignLibrary($uid, $projectId, $riskId, (string) ($input['library_control_id'] ?? ''));
            break;
        case 'create_local':
            $res = Mvp\ProjectControlService::createLocal($uid, $projectId, $riskId, [
                'control_code' => (string) ($input['control_code'] ?? ''),
                'control_name' => (string) ($input['control_name'] ?? ''),
                'framework' => (string) ($input['framework'] ?? ''),
                'control_description' => (string) ($input['control_description'] ?? ''),
            ]);
            break;
        case 'update_local':
            $res = Mvp\ProjectControlService::updateLocal($uid, $projectId, $riskId, $controlId, [
                'control_name' => (string) ($input['control_name'] ?? ''),
                'framework' => (string) ($input['framework'] ?? ''),
                'control_description' => (string) ($input['control_description'] ?? ''),
            ]);
            break;
        case 'delete_control':
            $res = Mvp\ProjectControlService::delete($uid, $projectId, $riskId, $controlId);
            break;
        case 'set_primary_team':
            $res = Mvp\ProjectControlService::setPrimaryTeam($uid, $projectId, $riskId, $controlId, $teamId);
            break;
        case 'add_supporting_team':
            $res = Mvp\ProjectControlService::addSupportingTeam($uid, $projectId, $riskId, $controlId, $teamId);
            break;
        case 'remove_supporting_team':
            $res = Mvp\ProjectControlService::removeSupportingTeam($uid, $projectId, $riskId, $controlId, $teamId);
            break;
        default:
            Mvp\jsonOut(['ok' => false, 'error' => 'Unknown action'], 400);
    }

    Mvp\jsonOut($res, !empty($res['ok']) ? 200 : 422);
}

Mvp\jsonOut(['ok' => false, 'error' => 'Method not allowed'], 405);
