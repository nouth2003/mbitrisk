<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

namespace Mvp;

/**
 * MVP audit trail. Uses the dedicated mvp_project_control_audit table with
 * explicit object_type/object_id — never overloads the shared audit_log risk_id
 * column with synthetic offsets.
 */
class ProjectControlAuditService
{
    public static function record(
        int $uid,
        ?int $projectId,
        ?int $riskId,
        string $objectType,
        ?int $objectId,
        string $action,
        $before = null,
        $after = null
    ): void {
        try {
            $db = \db_open();
            $stmt = $db->prepare(
                'INSERT INTO mvp_project_control_audit
                    (project_id, risk_id, object_type, object_id, action, actor_user_id, before_state, after_state)
                 VALUES (:pid, :rid, :otype, :oid, :action, :actor, :before, :after)'
            );
            $stmt->bindValue(':pid', $projectId, $projectId === null ? \PDO::PARAM_NULL : \PDO::PARAM_INT);
            $stmt->bindValue(':rid', $riskId, $riskId === null ? \PDO::PARAM_NULL : \PDO::PARAM_INT);
            $stmt->bindValue(':otype', $objectType, \PDO::PARAM_STR);
            $stmt->bindValue(':oid', $objectId, $objectId === null ? \PDO::PARAM_NULL : \PDO::PARAM_INT);
            $stmt->bindValue(':action', $action, \PDO::PARAM_STR);
            $stmt->bindValue(':actor', $uid, \PDO::PARAM_INT);
            $stmt->bindValue(':before', $before === null ? null : json_encode($before, JSON_UNESCAPED_UNICODE), $before === null ? \PDO::PARAM_NULL : \PDO::PARAM_STR);
            $stmt->bindValue(':after', $after === null ? null : json_encode($after, JSON_UNESCAPED_UNICODE), $after === null ? \PDO::PARAM_NULL : \PDO::PARAM_STR);
            $stmt->execute();
            \db_close($db);
        } catch (\Throwable $e) {
            // Audit must never break the primary operation.
            error_log('[MVP audit] ' . $e->getMessage());
        }
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public static function listForObject(string $objectType, ?int $objectId, int $limit = 50): array
    {
        $limit = max(1, min(500, (int) $limit));
        $db = \db_open();
        if ($objectId === null) {
            $stmt = $db->prepare(
                "SELECT a.*, u.username AS actor_username, u.name AS actor_name
                 FROM mvp_project_control_audit a
                 LEFT JOIN `user` u ON u.value = a.actor_user_id
                 WHERE a.object_type = :otype
                 ORDER BY a.id DESC LIMIT {$limit}"
            );
            $stmt->bindValue(':otype', $objectType, \PDO::PARAM_STR);
        } else {
            $stmt = $db->prepare(
                "SELECT a.*, u.username AS actor_username, u.name AS actor_name
                 FROM mvp_project_control_audit a
                 LEFT JOIN `user` u ON u.value = a.actor_user_id
                 WHERE a.object_type = :otype AND a.object_id = :oid
                 ORDER BY a.id DESC LIMIT {$limit}"
            );
            $stmt->bindValue(':otype', $objectType, \PDO::PARAM_STR);
            $stmt->bindValue(':oid', $objectId, \PDO::PARAM_INT);
        }
        $stmt->execute();
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC) ?: [];
        \db_close($db);
        return $rows;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public static function listForProject(int $projectId, ?int $riskId = null, int $limit = 50): array
    {
        $limit = max(1, min(500, (int) $limit));
        $db = \db_open();
        if ($riskId === null) {
            $stmt = $db->prepare(
                "SELECT a.*, u.username AS actor_username, u.name AS actor_name
                 FROM mvp_project_control_audit a
                 LEFT JOIN `user` u ON u.value = a.actor_user_id
                 WHERE a.project_id = :pid
                 ORDER BY a.id DESC LIMIT {$limit}"
            );
            $stmt->bindValue(':pid', $projectId, \PDO::PARAM_INT);
        } else {
            $stmt = $db->prepare(
                "SELECT a.*, u.username AS actor_username, u.name AS actor_name
                 FROM mvp_project_control_audit a
                 LEFT JOIN `user` u ON u.value = a.actor_user_id
                 WHERE a.project_id = :pid AND a.risk_id = :rid
                 ORDER BY a.id DESC LIMIT {$limit}"
            );
            $stmt->bindValue(':pid', $projectId, \PDO::PARAM_INT);
            $stmt->bindValue(':rid', $riskId, \PDO::PARAM_INT);
        }
        $stmt->execute();
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC) ?: [];
        \db_close($db);
        return $rows;
    }
}
