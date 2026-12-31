<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

namespace Mvp;

/**
 * Project access for the MVP. Reuses the canonical project domain services
 * (project_get, project_in_user_scope) and the unified RBAC permission check.
 * No new RBAC model is introduced.
 */
class ProjectAccessService
{
    public static function canView(int $uid): bool
    {
        return $uid > 0 && \rbac_can($uid, 'project.view');
    }

    public static function canUpdate(int $uid): bool
    {
        return $uid > 0 && \rbac_can($uid, 'project.update');
    }

    /**
     * Load a project and confirm the actor is in scope.
     *
     * @return array{ok:bool, project:?array, error:?string}
     */
    public static function resolve(int $uid, int $projectId): array
    {
        $project = \project_get($projectId);
        if ($project === null) {
            return ['ok' => false, 'project' => null, 'error' => 'Project not found'];
        }
        if (!\project_in_user_scope($uid, $project)) {
            return ['ok' => false, 'project' => null, 'error' => 'Project out of scope'];
        }
        return ['ok' => true, 'project' => $project, 'error' => null];
    }
}
