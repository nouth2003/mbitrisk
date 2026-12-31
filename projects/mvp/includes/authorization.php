<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

namespace Mvp;

/**
 * MVP authorization helpers. Reuse the existing unified RBAC and project scope
 * model; no new RBAC system is introduced. All guards are fail-closed.
 */

/**
 * Require an authenticated session (HTML pages).
 */
function requireLoggedIn(int $uid): void
{
    if ($uid <= 0) {
        \set_alert(true, 'bad', 'You must be logged in to use the Project Management MVP.');
        redirect('../../index.php');
    }
}

/**
 * Require a permission (view/update) on HTML pages. Redirects on denial.
 */
function requirePermission(int $uid, string $permission): void
{
    if (!\rbac_can($uid, $permission)) {
        \set_alert(true, 'bad', 'You do not have permission to access the Project Management MVP.');
        redirect('../../index.php');
    }
}

/**
 * Require project access (exists + in scope). Returns the project row.
 */
function requireProject(int $uid, int $projectId): array
{
    $res = ProjectAccessService::resolve($uid, $projectId);
    if (!$res['ok']) {
        \set_alert(true, 'bad', 'Project not found or out of scope.');
        redirect('index.php');
    }
    return $res['project'];
}

/**
 * Require a validly-linked risk. Returns the risk row.
 */
function requireRisk(int $uid, int $projectId, int $riskId): array
{
    $risk = ProjectRiskService::get($uid, $projectId, $riskId);
    if ($risk === null) {
        \set_alert(true, 'bad', 'Risk is not validly linked to this project.');
        redirect('detail.php?id=' . (int) $projectId);
    }
    return $risk;
}

/**
 * Fail-closed JSON API authentication + permission guard.
 */
function requireApiAccess(int $uid, string $permission = 'project.view'): void
{
    if ($uid <= 0) {
        jsonOut(['ok' => false, 'error' => 'Authentication required'], 401);
    }
    if (!\rbac_can($uid, $permission)) {
        jsonOut(['ok' => false, 'error' => 'Permission denied (' . $permission . ')'], 403);
    }
}

/**
 * Fail-closed JSON API CSRF guard for mutating requests.
 */
function requireApiCsrf(?string $token = null): void
{
    $candidate = $token ?? ($_POST['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if (!\validate_csrf_token((string) $candidate)) {
        jsonOut(['ok' => false, 'error' => 'Invalid CSRF token'], 403);
    }
}

/**
 * Send a client redirect and stop (safely clearing any active buffer).
 */
function redirect(string $url): void
{
    while (\ob_get_level() > 0) {
        \ob_end_clean();
    }
    header('Location: ' . $url);
    exit;
}
