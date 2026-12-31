<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
* License, v. 2.0. If a copy of the MPL was not distributed with this
* file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * Structured RBAC scope change audit (P2: RBAC audit evidence).
 *
 * Records GRANT / UPDATE / REVOKE events for role_scopes assignments with
 * actor, timestamp, operation ID, and before/after snapshots. The table has no
 * FK to role_scopes so REVOKE evidence survives assignment deletion.
 *
 * Write helpers expect to run inside the caller's transaction so the RBAC
 * change and its audit event commit or roll back together.
 */

if (!function_exists('rbac_scope_audit_table_exists')) {
    function rbac_scope_audit_table_exists(PDO $db): bool
    {
        $stmt = $db->prepare("SHOW TABLES LIKE 'rbac_scope_audit'");
        $stmt->execute();
        return (bool) $stmt->fetchColumn();
    }
}

if (!function_exists('rbac_scope_audit_operation_id')) {
    function rbac_scope_audit_operation_id(): string
    {
        return bin2hex(random_bytes(16));
    }
}

if (!function_exists('rbac_scope_audit_client_ip')) {
    function rbac_scope_audit_client_ip(): ?string
    {
        $ip = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? $_SERVER['REMOTE_ADDR'] ?? null;
        if (!is_string($ip) || $ip === '') {
            return null;
        }
        if (strpos($ip, ',') !== false) {
            $ip = trim((string) explode(',', $ip)[0]);
        }
        return $ip !== '' ? substr($ip, 0, 45) : null;
    }
}

if (!function_exists('rbac_scope_audit_user_agent')) {
    function rbac_scope_audit_user_agent(): ?string
    {
        $ua = $_SERVER['HTTP_USER_AGENT'] ?? null;
        return is_string($ua) && $ua !== '' ? $ua : null;
    }
}

if (!function_exists('rbac_scope_audit_snapshot')) {
    /**
     * @return array<string, mixed>|null
     */
    function rbac_scope_audit_snapshot(PDO $db, int $assignmentId): ?array
    {
        if ($assignmentId <= 0) {
            return null;
        }
        $stmt = $db->prepare("
            SELECT rs.id, rs.user_id, rs.role_id, r.slug AS role, rs.scope_type,
                   rs.center_id, rs.team_id, rs.created_at, rs.updated_at, rs.created_by
            FROM role_scopes rs
            INNER JOIN roles r ON r.id = rs.role_id
            WHERE rs.id = :id
            LIMIT 1
        ");
        $stmt->execute([':id' => $assignmentId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }
        return [
            'id' => (int) $row['id'],
            'user_id' => (int) $row['user_id'],
            'role_id' => (int) $row['role_id'],
            'role' => (string) $row['role'],
            'scope_type' => (string) $row['scope_type'],
            'center_id' => $row['center_id'] !== null ? (int) $row['center_id'] : null,
            'team_id' => $row['team_id'] !== null ? (int) $row['team_id'] : null,
            'created_at' => $row['created_at'],
            'updated_at' => $row['updated_at'],
            'created_by' => $row['created_by'] !== null ? (int) $row['created_by'] : null,
        ];
    }
}

if (!function_exists('rbac_scope_audit_snapshot_by_values')) {
    /**
     * @return array<string, mixed>|null
     */
    function rbac_scope_audit_snapshot_by_values(
        PDO $db,
        int $userId,
        int $roleId,
        string $scopeType,
        ?int $centerId,
        ?int $teamId
    ): ?array {
        if ($userId <= 0 || $roleId <= 0 || $scopeType === '') {
            return null;
        }
        $stmt = $db->prepare("
            SELECT id
            FROM role_scopes
            WHERE user_id = :uid AND role_id = :rid AND scope_type = :st
              AND center_id <=> :cid AND team_id <=> :tid
            LIMIT 1
        ");
        $stmt->execute([
            ':uid' => $userId,
            ':rid' => $roleId,
            ':st' => $scopeType,
            ':cid' => $centerId,
            ':tid' => $teamId,
        ]);
        $id = (int) ($stmt->fetchColumn() ?: 0);
        return $id > 0 ? rbac_scope_audit_snapshot($db, $id) : null;
    }
}

if (!function_exists('rbac_scope_audit_write')) {
    /**
     * @param array<string, mixed>|null $before
     * @param array<string, mixed>|null $after
     */
    function rbac_scope_audit_write(
        PDO $db,
        string $action,
        ?array $before,
        ?array $after,
        int $actorUserId,
        ?string $operationId = null
    ): void {
        $allowed = ['GRANT', 'UPDATE', 'REVOKE'];
        $action = strtoupper(trim($action));
        if (!in_array($action, $allowed, true)) {
            throw new InvalidArgumentException('Invalid RBAC audit action: ' . $action);
        }
        if (!rbac_scope_audit_table_exists($db)) {
            throw new RuntimeException('rbac_scope_audit is not available. Run migration 140.');
        }

        $source = $after ?? $before;
        if (!is_array($source)) {
            throw new InvalidArgumentException('RBAC audit requires before or after state.');
        }

        $targetUserId = (int) ($source['user_id'] ?? 0);
        if ($targetUserId <= 0) {
            throw new InvalidArgumentException('RBAC audit requires a target user.');
        }

        $jsonFlags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
        $beforeJson = $before !== null ? json_encode($before, $jsonFlags) : null;
        $afterJson = $after !== null ? json_encode($after, $jsonFlags) : null;
        if (($before !== null && $beforeJson === false) || ($after !== null && $afterJson === false)) {
            throw new RuntimeException('Failed to encode RBAC audit state.');
        }

        $stmt = $db->prepare("
            INSERT INTO rbac_scope_audit
                (assignment_id, target_user_id, actor_user_id, action, role_id, role_slug,
                 scope_type, center_id, team_id, before_json, after_json, ip_address,
                 user_agent, operation_id)
            VALUES
                (:assignment_id, :target_user_id, :actor_user_id, :action, :role_id, :role_slug,
                 :scope_type, :center_id, :team_id, :before_json, :after_json, :ip_address,
                 :user_agent, :operation_id)
        ");
        $stmt->execute([
            ':assignment_id' => isset($source['id']) ? (int) $source['id'] : null,
            ':target_user_id' => $targetUserId,
            ':actor_user_id' => $actorUserId,
            ':action' => $action,
            ':role_id' => isset($source['role_id']) ? (int) $source['role_id'] : null,
            ':role_slug' => isset($source['role']) ? (string) $source['role'] : null,
            ':scope_type' => isset($source['scope_type']) ? (string) $source['scope_type'] : null,
            ':center_id' => isset($source['center_id']) ? (int) $source['center_id'] : null,
            ':team_id' => isset($source['team_id']) ? (int) $source['team_id'] : null,
            ':before_json' => $beforeJson,
            ':after_json' => $afterJson,
            ':ip_address' => rbac_scope_audit_client_ip(),
            ':user_agent' => rbac_scope_audit_user_agent(),
            ':operation_id' => $operationId ?? rbac_scope_audit_operation_id(),
        ]);
    }
}

if (!function_exists('rbac_scope_audit_list')) {
    /**
     * @return array<int, array<string, mixed>>
     */
    function rbac_scope_audit_list(int $limit = 200, ?int $targetUserId = null): array
    {
        $limit = max(1, min(1000, $limit));
        $db = db_open();
        try {
            if ($targetUserId !== null && $targetUserId > 0) {
                $stmt = $db->prepare("
                    SELECT a.*, tu.name AS target_user_name, au.name AS actor_name
                    FROM rbac_scope_audit a
                    LEFT JOIN `user` tu ON tu.value = a.target_user_id
                    LEFT JOIN `user` au ON au.value = a.actor_user_id
                    WHERE a.target_user_id = :uid
                    ORDER BY a.id DESC
                    LIMIT {$limit}
                ");
                $stmt->execute([':uid' => $targetUserId]);
            } else {
                $stmt = $db->query("
                    SELECT a.*, tu.name AS target_user_name, au.name AS actor_name
                    FROM rbac_scope_audit a
                    LEFT JOIN `user` tu ON tu.value = a.target_user_id
                    LEFT JOIN `user` au ON au.value = a.actor_user_id
                    ORDER BY a.id DESC
                    LIMIT {$limit}
                ");
            }
            return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } finally {
            db_close($db);
        }
    }
}
