<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
* License, v. 2.0. If a copy of the MPL was not distributed with this
* file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * Team CRUD audit trail (V-09).
 *
 * Records who changed a Team, when, and the before/after Team state. The table
 * has no foreign key to team so DELETE events survive the Team row.
 *
 * All write helpers expect to run inside the caller's transaction. This keeps
 * the Team change and its audit event atomic.
 */

if (!function_exists('team_audit_table_exists')) {
    function team_audit_table_exists(PDO $db): bool
    {
        $stmt = $db->prepare("SHOW TABLES LIKE 'team_audit_log'");
        $stmt->execute();
        return (bool) $stmt->fetchColumn();
    }
}

if (!function_exists('team_audit_operation_id')) {
    function team_audit_operation_id(): string
    {
        return bin2hex(random_bytes(16));
    }
}

if (!function_exists('team_audit_actor_id')) {
    function team_audit_actor_id(): int
    {
        return (int) ($_SESSION['uid'] ?? 0);
    }
}

if (!function_exists('team_audit_client_ip')) {
    function team_audit_client_ip(): ?string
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

if (!function_exists('team_audit_user_agent')) {
    function team_audit_user_agent(): ?string
    {
        $ua = $_SERVER['HTTP_USER_AGENT'] ?? null;
        return is_string($ua) && $ua !== '' ? $ua : null;
    }
}

if (!function_exists('team_audit_has_prefix_column')) {
    function team_audit_has_prefix_column(PDO $db): bool
    {
        $stmt = $db->prepare("SHOW COLUMNS FROM `team` LIKE 'prefix'");
        $stmt->execute();
        return (bool) $stmt->fetchColumn();
    }
}

if (!function_exists('team_audit_snapshot')) {
    /**
     * Capture the Team row plus its membership and role-scope rows.
     *
     * @return array<string, mixed>|null
     */
    function team_audit_snapshot(PDO $db, int $teamId): ?array
    {
        if ($teamId <= 0) {
            return null;
        }

        $hasPrefix = team_audit_has_prefix_column($db);
        $sql = $hasPrefix
            ? 'SELECT value, name, prefix, center_id, team_leader_user_id FROM team WHERE value = :id LIMIT 1'
            : 'SELECT value, name, center_id, team_leader_user_id FROM team WHERE value = :id LIMIT 1';
        $stmt = $db->prepare($sql);
        $stmt->execute([':id' => $teamId]);
        $team = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$team) {
            return null;
        }

        $stmt = $db->prepare('SELECT user_id FROM user_to_team WHERE team_id = :id ORDER BY user_id ASC');
        $stmt->execute([':id' => $teamId]);
        $memberships = array_values(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []));

        $stmt = $db->prepare("
            SELECT id, user_id, role_id, scope_type, center_id, team_id,
                   created_at, updated_at, created_by
            FROM role_scopes
            WHERE team_id = :id
            ORDER BY id ASC
        ");
        $stmt->execute([':id' => $teamId]);
        $roleScopes = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $roleScopes[] = [
                'id' => (int) $row['id'],
                'user_id' => (int) $row['user_id'],
                'role_id' => (int) $row['role_id'],
                'scope_type' => (string) $row['scope_type'],
                'center_id' => $row['center_id'] !== null ? (int) $row['center_id'] : null,
                'team_id' => $row['team_id'] !== null ? (int) $row['team_id'] : null,
                'created_at' => $row['created_at'],
                'updated_at' => $row['updated_at'],
                'created_by' => $row['created_by'] !== null ? (int) $row['created_by'] : null,
            ];
        }

        return [
            'team' => [
                'value' => (int) $team['value'],
                'name' => (string) $team['name'],
                'prefix' => isset($team['prefix']) && $team['prefix'] !== '' ? (string) $team['prefix'] : null,
                'center_id' => $team['center_id'] !== null ? (int) $team['center_id'] : null,
                'team_leader_user_id' => $team['team_leader_user_id'] !== null ? (int) $team['team_leader_user_id'] : null,
            ],
            'memberships' => $memberships,
            'role_scopes' => $roleScopes,
            'counts' => [
                'memberships' => count($memberships),
                'role_scopes' => count($roleScopes),
            ],
        ];
    }
}

if (!function_exists('team_audit_snapshots')) {
    /**
     * @param int[] $teamIds
     * @return array<int, array<string, mixed>>
     */
    function team_audit_snapshots(PDO $db, array $teamIds): array
    {
        $snapshots = [];
        foreach (array_values(array_unique(array_filter(array_map('intval', $teamIds)))) as $teamId) {
            $snapshot = team_audit_snapshot($db, $teamId);
            if ($snapshot !== null) {
                $snapshots[$teamId] = $snapshot;
            }
        }
        return $snapshots;
    }
}

if (!function_exists('team_audit_write')) {
    /**
     * Write one Team CRUD audit event inside the caller's transaction.
     *
     * @param array<string, mixed>|null $before
     * @param array<string, mixed>|null $after
     */
    function team_audit_write(
        PDO $db,
        int $teamId,
        string $action,
        ?array $before,
        ?array $after,
        ?string $details = null,
        ?string $operationId = null,
        ?int $actorUserId = null
    ): void {
        $allowed = ['CREATE', 'UPDATE', 'MOVE', 'DELETE', 'CENTER_CHANGE', 'LEADER_CHANGE', 'RESTORE'];
        $action = strtoupper(trim($action));
        if (!in_array($action, $allowed, true)) {
            throw new InvalidArgumentException('Invalid Team audit action: ' . $action);
        }
        if ($teamId <= 0) {
            throw new InvalidArgumentException('Invalid Team ID for audit.');
        }
        if (!team_audit_table_exists($db)) {
            throw new RuntimeException('team_audit_log is not available. Run migration 138.');
        }

        $jsonFlags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
        $beforeJson = $before !== null ? json_encode($before, $jsonFlags) : null;
        $afterJson = $after !== null ? json_encode($after, $jsonFlags) : null;
        if (($before !== null && $beforeJson === false) || ($after !== null && $afterJson === false)) {
            throw new RuntimeException('Failed to encode Team audit state.');
        }

        $stmt = $db->prepare("
            INSERT INTO team_audit_log
                (team_id, actor_user_id, action, before_json, after_json, details,
                 ip_address, user_agent, operation_id)
            VALUES
                (:team_id, :actor_user_id, :action, :before_json, :after_json, :details,
                 :ip_address, :user_agent, :operation_id)
        ");
        $stmt->execute([
            ':team_id' => $teamId,
            ':actor_user_id' => $actorUserId ?? team_audit_actor_id(),
            ':action' => $action,
            ':before_json' => $beforeJson,
            ':after_json' => $afterJson,
            ':details' => $details,
            ':ip_address' => team_audit_client_ip(),
            ':user_agent' => team_audit_user_agent(),
            ':operation_id' => $operationId ?? team_audit_operation_id(),
        ]);
    }
}

if (!function_exists('team_audit_center_changes')) {
    /**
     * Compare pre-change snapshots with the current Team state and record
     * CENTER_CHANGE events. Call after the Team center updates, before commit.
     *
     * @param array<int, array<string, mixed>> $beforeSnapshots
     */
    function team_audit_center_changes(
        PDO $db,
        array $beforeSnapshots,
        ?string $operationId = null,
        ?string $details = null
    ): void {
        foreach ($beforeSnapshots as $teamId => $before) {
            $teamId = (int) $teamId;
            if ($teamId <= 0 || !is_array($before)) {
                continue;
            }
            $after = team_audit_snapshot($db, $teamId);
            if ($after === null) {
                continue;
            }

            $beforeCenter = $before['team']['center_id'] ?? null;
            $afterCenter = $after['team']['center_id'] ?? null;
            if ((int) ($beforeCenter ?? 0) === (int) ($afterCenter ?? 0)) {
                continue;
            }

            team_audit_write(
                $db,
                $teamId,
                'CENTER_CHANGE',
                $before,
                $after,
                $details ?? 'Team Center assignment changed',
                $operationId
            );
        }
    }
}

if (!function_exists('team_audit_list')) {
    /**
     * @return array<int, array<string, mixed>>
     */
    function team_audit_list(int $limit = 200, ?int $teamId = null): array
    {
        $limit = max(1, min(1000, $limit));
        $db = db_open();
        try {
            if ($teamId !== null && $teamId > 0) {
                $stmt = $db->prepare("
                    SELECT a.*, u.name AS actor_name
                    FROM team_audit_log a
                    LEFT JOIN `user` u ON u.value = a.actor_user_id
                    WHERE a.team_id = :team_id
                    ORDER BY a.id DESC
                    LIMIT {$limit}
                ");
                $stmt->execute([':team_id' => $teamId]);
            } else {
                $stmt = $db->query("
                    SELECT a.*, u.name AS actor_name
                    FROM team_audit_log a
                    LEFT JOIN `user` u ON u.value = a.actor_user_id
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
