<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
* License, v. 2.0. If a copy of the MPL was not distributed with this
* file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * Team / Center write-integrity service.
 *
 * Policy:
 *  - A Team that owns Risks cannot be moved to another Center/BLOCK.
 *  - A Team that owns Risks cannot be deleted.
 *  - Moving/deleting a Risk-free Team also cleans its membership/junction rows.
 *
 * This prevents risks.center_id, risk codes, RBAC CENTER scope and the
 * organizational resolver from silently diverging.
 */

require_once __DIR__ . '/team_audit.php';

if (!function_exists('team_integrity_risk_count')) {
    function team_integrity_risk_count(int $teamId): int
    {
        if ($teamId <= 0) {
            return 0;
        }

        $db = db_open();
        try {
            $stmt = $db->prepare('SELECT COUNT(*) FROM risks WHERE team_id = :team_id');
            $stmt->execute([':team_id' => $teamId]);
            return (int) $stmt->fetchColumn();
        } finally {
            db_close($db);
        }
    }
}

if (!function_exists('team_integrity_prefix_column_exists')) {
    function team_integrity_prefix_column_exists(PDO $db): bool
    {
        $stmt = $db->prepare("SHOW COLUMNS FROM `team` LIKE 'prefix'");
        $stmt->execute();
        return (bool) $stmt->fetchColumn();
    }
}

if (!function_exists('team_integrity_prefix_registry_exists')) {
    function team_integrity_prefix_registry_exists(PDO $db): bool
    {
        $stmt = $db->prepare("SHOW TABLES LIKE 'team_prefix_registry'");
        $stmt->execute();
        return (bool) $stmt->fetchColumn();
    }
}

if (!function_exists('team_integrity_prefix_is_locked')) {
    /**
     * Lock-on-Use policy (Option 1): A Team Prefix becomes permanently immutable
     * once at least one V2 Security Control has been issued under this Team/Prefix.
     */
    function team_integrity_prefix_is_locked(PDO $db, int $teamId, ?string $prefix = null): bool
    {
        if ($teamId <= 0) {
            return false;
        }
        $normPrefix = team_integrity_normalize_prefix($prefix);

        // 1. Check permanent issued-code registry (covers active and archived SCs)
        $chkReg = $db->prepare("SHOW TABLES LIKE 'cm_issued_code_registry'");
        $chkReg->execute();
        if ($chkReg->fetchColumn()) {
            if ($normPrefix !== '') {
                $stmt = $db->prepare(
                    "SELECT 1 FROM cm_issued_code_registry
                     WHERE entity_type = 'SECURITY_CONTROL'
                       AND (team_id = :tid OR code LIKE :pattern)
                     LIMIT 1"
                );
                $stmt->execute([':tid' => $teamId, ':pattern' => $normPrefix . '-SC-%']);
            } else {
                $stmt = $db->prepare(
                    "SELECT 1 FROM cm_issued_code_registry
                     WHERE entity_type = 'SECURITY_CONTROL'
                       AND team_id = :tid
                     LIMIT 1"
                );
                $stmt->execute([':tid' => $teamId]);
            }
            if ($stmt->fetchColumn()) {
                return true;
            }
        }

        // 2. Fallback check against ce_control_library for any {PREFIX}-SC-* row
        if ($normPrefix !== '') {
            $chkLib = $db->prepare("SHOW TABLES LIKE 'ce_control_library'");
            $chkLib->execute();
            if ($chkLib->fetchColumn()) {
                $stmt = $db->prepare(
                    "SELECT 1 FROM ce_control_library
                     WHERE control_id LIKE :pattern
                     LIMIT 1"
                );
                $stmt->execute([':pattern' => $normPrefix . '-SC-%']);
                if ($stmt->fetchColumn()) {
                    return true;
                }
            }
        }

        return false;
    }
}

if (!function_exists('team_integrity_normalize_prefix')) {
    function team_integrity_normalize_prefix(?string $raw): string
    {
        if ($raw === null) {
            return '';
        }
        return strtoupper(trim($raw));
    }
}

if (!function_exists('team_integrity_validate_prefix_format')) {
    /**
     * Validate Team Prefix format: uppercase A-Z and 0-9, 1 to 10 characters.
     * Consistent with Center Prefix format rules in admin/centers.php and api/validate_prefix.php.
     *
     * @return array{valid:bool,error:string}
     */
    function team_integrity_validate_prefix_format(string $prefix): array
    {
        if ($prefix === '') {
            return ['valid' => false, 'error' => 'Team Prefix is required.'];
        }
        if (!preg_match('/^[A-Z0-9]+$/', $prefix)) {
            return ['valid' => false, 'error' => 'Team Prefix must contain only uppercase letters (A-Z) and numbers (0-9).'];
        }
        if (strlen($prefix) > 10) {
            return ['valid' => false, 'error' => 'Team Prefix must be 10 characters or less.'];
        }
        return ['valid' => true, 'error' => ''];
    }
}

if (!function_exists('team_integrity_check_prefix_available')) {
    /**
     * Verify Team Prefix is globally unique across active Teams and permanent registry (no reuse).
     *
     * @return array{valid:bool,error:string}
     */
    function team_integrity_check_prefix_available(PDO $db, string $prefix, int $excludeTeamId = 0): array
    {
        $fmt = team_integrity_validate_prefix_format($prefix);
        if (!$fmt['valid']) {
            return $fmt;
        }

        if (team_integrity_prefix_column_exists($db)) {
            $stmt = $db->prepare('SELECT value FROM team WHERE prefix = :prefix AND value != :exclude_id LIMIT 1');
            $stmt->execute([':prefix' => $prefix, ':exclude_id' => $excludeTeamId]);
            if ($stmt->fetchColumn()) {
                return ['valid' => false, 'error' => 'Team Prefix already exists.'];
            }
        }

        if (team_integrity_prefix_registry_exists($db)) {
            $stmt = $db->prepare('SELECT team_id FROM team_prefix_registry WHERE prefix = :prefix AND team_id != :exclude_id LIMIT 1');
            $stmt->execute([':prefix' => $prefix, ':exclude_id' => $excludeTeamId]);
            if ($stmt->fetchColumn()) {
                return ['valid' => false, 'error' => 'Team Prefix has already been issued and cannot be reused.'];
            }
        }

        return ['valid' => true, 'error' => ''];
    }
}

if (!function_exists('team_integrity_team_context')) {
    /**
     * @return array{value:int,name:string,prefix:?string,center_id:int}|null
     */
    function team_integrity_team_context(int $teamId): ?array
    {
        if ($teamId <= 0) {
            return null;
        }

        $db = db_open();
        try {
            $hasPrefix = team_integrity_prefix_column_exists($db);
            $sql = $hasPrefix
                ? 'SELECT value, name, prefix, center_id FROM team WHERE value = :id LIMIT 1'
                : 'SELECT value, name, center_id FROM team WHERE value = :id LIMIT 1';
            $stmt = $db->prepare($sql);
            $stmt->execute([':id' => $teamId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
        } finally {
            db_close($db);
        }

        if (!$row) {
            return null;
        }

        return [
            'value' => (int) $row['value'],
            'name' => (string) $row['name'],
            'prefix' => isset($row['prefix']) && $row['prefix'] !== '' ? (string) $row['prefix'] : null,
            'center_id' => (int) ($row['center_id'] ?? 0),
        ];
    }
}

if (!function_exists('team_integrity_lock_team')) {
    /**
     * Lock one Team row in the caller's transaction.
     *
     * @return array{value:int,name:string,prefix:?string,center_id:int}|null
     */
    function team_integrity_lock_team(PDO $db, int $teamId): ?array
    {
        if ($teamId <= 0) {
            return null;
        }

        $hasPrefix = team_integrity_prefix_column_exists($db);
        $sql = $hasPrefix
            ? 'SELECT value, name, prefix, center_id FROM team WHERE value = :id LIMIT 1 FOR UPDATE'
            : 'SELECT value, name, center_id FROM team WHERE value = :id LIMIT 1 FOR UPDATE';
        $stmt = $db->prepare($sql);
        $stmt->execute([':id' => $teamId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }

        return [
            'value' => (int) $row['value'],
            'name' => (string) $row['name'],
            'prefix' => isset($row['prefix']) && $row['prefix'] !== '' ? (string) $row['prefix'] : null,
            'center_id' => (int) ($row['center_id'] ?? 0),
        ];
    }
}

if (!function_exists('team_integrity_risk_count_db')) {
    /**
     * Risk count using an existing connection/transaction.
     */
    function team_integrity_risk_count_db(PDO $db, int $teamId): int
    {
        if ($teamId <= 0) {
            return 0;
        }
        $stmt = $db->prepare('SELECT COUNT(*) FROM risks WHERE team_id = :team_id');
        $stmt->execute([':team_id' => $teamId]);
        return (int) $stmt->fetchColumn();
    }
}

if (!function_exists('team_integrity_center_exists_db')) {
    function team_integrity_center_exists_db(PDO $db, int $centerId): bool
    {
        if ($centerId <= 0) {
            return true;
        }
        $stmt = $db->prepare("SELECT unit_type FROM centers WHERE id = :id LIMIT 1");
        $stmt->execute([':id' => $centerId]);
        $unitType = (string) $stmt->fetchColumn();
        return in_array($unitType, ['BLOCK', 'CENTER'], true);
    }
}

if (!function_exists('team_integrity_center_is_valid')) {
    function team_integrity_center_is_valid(int $centerId): bool
    {
        if ($centerId <= 0) {
            return true; // Unassigned/unresolved is allowed.
        }

        $db = db_open();
        try {
            $stmt = $db->prepare("SELECT unit_type FROM centers WHERE id = :id LIMIT 1");
            $stmt->execute([':id' => $centerId]);
            $unitType = (string) $stmt->fetchColumn();
        } finally {
            db_close($db);
        }

        return in_array($unitType, ['BLOCK', 'CENTER'], true);
    }
}

if (!function_exists('team_integrity_validate_move')) {
    /**
     * @return array{valid:bool,error:string,risk_count:int}
     */
    function team_integrity_validate_move(int $teamId, int $newCenterId): array
    {
        $team = team_integrity_team_context($teamId);
        if ($team === null) {
            return ['valid' => false, 'error' => 'Team not found.', 'risk_count' => 0];
        }

        if (!team_integrity_center_is_valid($newCenterId)) {
            return ['valid' => false, 'error' => 'Target Center does not exist.', 'risk_count' => 0];
        }

        if ($team['center_id'] === $newCenterId) {
            return ['valid' => true, 'error' => '', 'risk_count' => team_integrity_risk_count($teamId)];
        }

        $riskCount = team_integrity_risk_count($teamId);
        if ($riskCount > 0) {
            return [
                'valid' => false,
                'error' => "Team owns {$riskCount} Risk(s). Move it after reassigning its Risks or use an explicit Risk reassignment workflow.",
                'risk_count' => $riskCount,
            ];
        }

        return ['valid' => true, 'error' => '', 'risk_count' => 0];
    }
}

if (!function_exists('team_integrity_validate_center_team_changes')) {
    /**
     * Validate the Team assignment set for a Center create/update.
     *
     * Selected Teams may be moved to $centerId. Teams currently under $centerId
     * but not selected would be unassigned. Any Risk-owning Team affected by
     * either operation blocks the whole save.
     *
     * @param int[] $selectedTeamIds
     * @return array{valid:bool,error:string,blocked_team_ids:int[]}
     */
    function team_integrity_validate_center_team_changes(int $centerId, array $selectedTeamIds): array
    {
        $selectedTeamIds = array_values(array_unique(array_filter(array_map('intval', $selectedTeamIds))));
        $selectedLookup = array_fill_keys($selectedTeamIds, true);
        $blocked = [];

        $db = db_open();
        try {
            $currentTeamIds = [];
            if ($centerId > 0) {
                $stmt = $db->prepare('SELECT value FROM team WHERE center_id = :center_id');
                $stmt->execute([':center_id' => $centerId]);
                $currentTeamIds = array_values(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []));
            }

            $affected = array_values(array_unique(array_merge($selectedTeamIds, $currentTeamIds)));
            if (!empty($affected)) {
                $placeholders = implode(',', array_fill(0, count($affected), '?'));
                $stmt = $db->prepare("
                    SELECT t.value, COUNT(r.id) AS risk_count
                    FROM team t
                    LEFT JOIN risks r ON r.team_id = t.value
                    WHERE t.value IN ({$placeholders})
                    GROUP BY t.value
                ");
                $stmt->execute($affected);
                $counts = [];
                foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
                    $counts[(int) $row['value']] = (int) $row['risk_count'];
                }

                foreach ($affected as $teamId) {
                    $isSelected = isset($selectedLookup[$teamId]);
                    $currentlyUnderCenter = in_array($teamId, $currentTeamIds, true);

                    // Selected Teams not currently under the target Center will move.
                    $willMove = $isSelected && !$currentlyUnderCenter;
                    // Current Teams not selected will be unassigned.
                    $willUnassign = !$isSelected && $currentlyUnderCenter;

                    if (($willMove || $willUnassign) && !empty($counts[$teamId])) {
                        $blocked[] = $teamId;
                    }
                }
            }
        } finally {
            db_close($db);
        }

        if (!empty($blocked)) {
            return [
                'valid' => false,
                'error' => 'Cannot move or unassign Team(s) that own Risks: ' . implode(', ', $blocked)
                    . '. Reassign their Risks explicitly first.',
                'blocked_team_ids' => $blocked,
            ];
        }

        return ['valid' => true, 'error' => '', 'blocked_team_ids' => []];
    }
}

if (!function_exists('team_integrity_apply_center_team_changes')) {
    /**
     * Lock affected Team rows and revalidate Center/Team changes inside the
     * caller's transaction.
     *
     * @param int[] $selectedTeamIds
     * @return array{valid:bool,error:string,blocked_team_ids:int[],locked_team_ids:int[]}
     */
    function team_integrity_apply_center_team_changes(PDO $db, int $centerId, array $selectedTeamIds): array
    {
        $selectedTeamIds = array_values(array_unique(array_filter(array_map('intval', $selectedTeamIds))));
        $selectedLookup = array_fill_keys($selectedTeamIds, true);

        // A Center update must target an existing Center (new Centers pass 0).
        if ($centerId > 0 && !team_integrity_center_exists_db($db, $centerId)) {
            return [
                'valid' => false,
                'error' => 'Target Center does not exist.',
                'blocked_team_ids' => [],
                'locked_team_ids' => [],
            ];
        }

        $currentTeamIds = [];
        if ($centerId > 0) {
            $stmt = $db->prepare('SELECT value FROM team WHERE center_id = :center_id ORDER BY value ASC');
            $stmt->execute([':center_id' => $centerId]);
            $currentTeamIds = array_values(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []));
        }

        $affected = array_values(array_unique(array_merge($selectedTeamIds, $currentTeamIds)));
        sort($affected, SORT_NUMERIC);

        if (empty($affected)) {
            return ['valid' => true, 'error' => '', 'blocked_team_ids' => [], 'locked_team_ids' => []];
        }

        $placeholders = implode(',', array_fill(0, count($affected), '?'));
        $stmt = $db->prepare("
            SELECT value, center_id
            FROM team
            WHERE value IN ({$placeholders})
            ORDER BY value ASC
            FOR UPDATE
        ");
        $stmt->execute($affected);
        $lockedRows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $lockedIds = array_values(array_map(static fn($row) => (int)$row['value'], $lockedRows));
        $lockedById = [];
        foreach ($lockedRows as $row) {
            $lockedById[(int)$row['value']] = (int)($row['center_id'] ?? 0);
        }

        // Every explicitly selected Team must exist.
        $missingSelected = array_values(array_diff($selectedTeamIds, $lockedIds));
        if (!empty($missingSelected)) {
            return [
                'valid' => false,
                'error' => 'Team(s) not found: ' . implode(', ', $missingSelected),
                'blocked_team_ids' => $missingSelected,
                'locked_team_ids' => $lockedIds,
            ];
        }

        $counts = [];
        if (!empty($lockedIds)) {
            $countPlaceholders = implode(',', array_fill(0, count($lockedIds), '?'));
            $stmt = $db->prepare("
                SELECT team_id, COUNT(*) AS risk_count
                FROM risks
                WHERE team_id IN ({$countPlaceholders})
                GROUP BY team_id
            ");
            $stmt->execute($lockedIds);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
                $counts[(int)$row['team_id']] = (int)$row['risk_count'];
            }
        }

        $blocked = [];
        foreach ($lockedIds as $teamId) {
            $isSelected = isset($selectedLookup[$teamId]);
            $currentlyUnderCenter = $centerId > 0 && ($lockedById[$teamId] ?? 0) === $centerId;
            $willMove = $isSelected && !$currentlyUnderCenter;
            $willUnassign = !$isSelected && $currentlyUnderCenter;

            if (($willMove || $willUnassign) && !empty($counts[$teamId])) {
                $blocked[] = $teamId;
            }
        }

        if (!empty($blocked)) {
            return [
                'valid' => false,
                'error' => 'Cannot move or unassign Team(s) that own Risks: ' . implode(', ', $blocked)
                    . '. Reassign their Risks explicitly first.',
                'blocked_team_ids' => $blocked,
                'locked_team_ids' => $lockedIds,
            ];
        }

        return ['valid' => true, 'error' => '', 'blocked_team_ids' => [], 'locked_team_ids' => $lockedIds];
    }
}

if (!function_exists('team_integrity_update_team')) {
    /**
     * @return array{success:bool,message:string,team_id:int}
     */
    function team_integrity_update_team(
        int $teamId,
        string $teamName,
        int $centerId,
        ?string $prefix = null,
        bool $prefixProvided = false
    ): array {
        $teamName = trim($teamName);
        if ($teamName === '') {
            return ['success' => false, 'message' => 'Team name is required', 'team_id' => $teamId];
        }
        if (mb_strlen($teamName, 'UTF-8') > 50) {
            return ['success' => false, 'message' => 'Team name must be 50 characters or less', 'team_id' => $teamId];
        }

        $rawPrefix = $prefix !== null ? trim($prefix) : '';
        $normalizedPrefix = team_integrity_normalize_prefix($rawPrefix);

        $operationId = team_audit_operation_id();
        $db = db_open();
        try {
            $hasPrefixCol = team_integrity_prefix_column_exists($db);
            $hasRegistry = team_integrity_prefix_registry_exists($db);

            $db->beginTransaction();

            if (!team_integrity_center_exists_db($db, $centerId)) {
                $db->rollBack();
                return ['success' => false, 'message' => 'Target Center does not exist.', 'team_id' => $teamId];
            }

            if ($teamId > 0) {
                $team = team_integrity_lock_team($db, $teamId);
                if ($team === null) {
                    $db->rollBack();
                    return ['success' => false, 'message' => 'Team not found.', 'team_id' => $teamId];
                }

                // Authoritative revalidation inside the transaction.
                if ($team['center_id'] !== $centerId) {
                    $riskCount = team_integrity_risk_count_db($db, $teamId);
                    if ($riskCount > 0) {
                        $db->rollBack();
                        return [
                            'success' => false,
                            'message' => "Team owns {$riskCount} Risk(s). Move it after reassigning its Risks or use an explicit Risk reassignment workflow.",
                            'team_id' => $teamId,
                        ];
                    }
                }

                $currentPrefix = $team['prefix'] !== null ? team_integrity_normalize_prefix($team['prefix']) : '';
                $finalPrefix = $currentPrefix !== '' ? $currentPrefix : null;
                $prefixAssignedNow = false;
                $prefixChangedFrom = null;

                if ($hasPrefixCol) {
                    if ($currentPrefix !== '') {
                        if (($prefixProvided || $prefix !== null) && $normalizedPrefix !== $currentPrefix) {
                            // Lock-on-Use: immutable once at least 1 SC has been issued under this Team/Prefix.
                            if (team_integrity_prefix_is_locked($db, $teamId, $currentPrefix)) {
                                $db->rollBack();
                                return [
                                    'success' => false,
                                    'message' => 'Team Prefix is locked because Security Controls have already been issued under this Prefix.',
                                    'team_id' => $teamId,
                                ];
                            }
                            // Cannot clear an assigned prefix to empty.
                            if ($normalizedPrefix === '') {
                                $db->rollBack();
                                return [
                                    'success' => false,
                                    'message' => 'Team Prefix cannot be cleared once assigned.',
                                    'team_id' => $teamId,
                                ];
                            }
                            $prefixCheck = team_integrity_check_prefix_available($db, $normalizedPrefix, $teamId);
                            if (!$prefixCheck['valid']) {
                                $db->rollBack();
                                return [
                                    'success' => false,
                                    'message' => $prefixCheck['error'],
                                    'team_id' => $teamId,
                                ];
                            }
                            $finalPrefix = $normalizedPrefix;
                            $prefixChangedFrom = $currentPrefix;
                        }
                    } elseif ($normalizedPrefix !== '') {
                        // Controlled first-time assignment for a legacy Team without a Prefix.
                        $prefixCheck = team_integrity_check_prefix_available($db, $normalizedPrefix, $teamId);
                        if (!$prefixCheck['valid']) {
                            $db->rollBack();
                            return [
                                'success' => false,
                                'message' => $prefixCheck['error'],
                                'team_id' => $teamId,
                            ];
                        }
                        $finalPrefix = $normalizedPrefix;
                        $prefixAssignedNow = true;
                    }
                }

                $before = team_audit_snapshot($db, $teamId);

                if ($hasPrefixCol) {
                    $stmt = $db->prepare('UPDATE team SET name = ?, prefix = ?, center_id = ? WHERE value = ?');
                    $stmt->execute([$teamName, $finalPrefix, $centerId > 0 ? $centerId : null, $teamId]);
                } else {
                    $stmt = $db->prepare('UPDATE team SET name = ?, center_id = ? WHERE value = ?');
                    $stmt->execute([$teamName, $centerId > 0 ? $centerId : null, $teamId]);
                }

                if ($hasRegistry && ($prefixAssignedNow || $prefixChangedFrom !== null)) {
                    if ($prefixChangedFrom !== null) {
                        $delReg = $db->prepare('DELETE FROM team_prefix_registry WHERE prefix = :old AND team_id = :team_id');
                        $delReg->execute([':old' => $prefixChangedFrom, ':team_id' => $teamId]);
                    }
                    $reg = $db->prepare(
                        'INSERT INTO team_prefix_registry (prefix, team_id, assigned_by) VALUES (:prefix, :team_id, :actor)'
                    );
                    $reg->execute([
                        ':prefix' => $finalPrefix,
                        ':team_id' => $teamId,
                        ':actor' => team_audit_actor_id(),
                    ]);
                }

                $after = team_audit_snapshot($db, $teamId);
                $beforeTeam = is_array($before) ? ($before['team'] ?? []) : [];
                $afterTeam = is_array($after) ? ($after['team'] ?? []) : [];
                $changed = $before === null
                    || $after === null
                    || (string) ($beforeTeam['name'] ?? '') !== (string) ($afterTeam['name'] ?? '')
                    || (string) ($beforeTeam['prefix'] ?? '') !== (string) ($afterTeam['prefix'] ?? '')
                    || (int) ($beforeTeam['center_id'] ?? 0) !== (int) ($afterTeam['center_id'] ?? 0)
                    || (int) ($beforeTeam['team_leader_user_id'] ?? 0) !== (int) ($afterTeam['team_leader_user_id'] ?? 0);

                if ($changed) {
                    $action = (int) ($beforeTeam['center_id'] ?? 0) !== (int) ($afterTeam['center_id'] ?? 0)
                        ? 'MOVE'
                        : 'UPDATE';
                    if ($prefixChangedFrom !== null) {
                        $details = "Team Prefix updated from '{$prefixChangedFrom}' to '{$finalPrefix}' (pre-SC lock) via team_integrity_update_team";
                    } elseif ($prefixAssignedNow) {
                        $details = "Team updated and Prefix '{$finalPrefix}' assigned via team_integrity_update_team";
                    } else {
                        $details = 'Team updated via team_integrity_update_team';
                    }
                    team_audit_write(
                        $db,
                        $teamId,
                        $action,
                        $before,
                        $after,
                        $details,
                        $operationId
                    );
                }

                $message = 'Team updated successfully';
            } else {
                if ($hasPrefixCol) {
                    // Creating a new Team strictly requires a valid, unique, never-before-issued Team Prefix.
                    $prefixCheck = team_integrity_check_prefix_available($db, $normalizedPrefix, 0);
                    if (!$prefixCheck['valid']) {
                        $db->rollBack();
                        return [
                            'success' => false,
                            'message' => $prefixCheck['error'],
                            'team_id' => 0,
                        ];
                    }

                    $stmt = $db->prepare('INSERT INTO team (name, prefix, center_id) VALUES (?, ?, ?)');
                    $stmt->execute([$teamName, $normalizedPrefix, $centerId > 0 ? $centerId : null]);
                    $teamId = (int) $db->lastInsertId();

                    if ($hasRegistry) {
                        $reg = $db->prepare(
                            'INSERT INTO team_prefix_registry (prefix, team_id, assigned_by) VALUES (:prefix, :team_id, :actor)'
                        );
                        $reg->execute([
                            ':prefix' => $normalizedPrefix,
                            ':team_id' => $teamId,
                            ':actor' => team_audit_actor_id(),
                        ]);
                    }
                } else {
                    $stmt = $db->prepare('INSERT INTO team (name, center_id) VALUES (?, ?)');
                    $stmt->execute([$teamName, $centerId > 0 ? $centerId : null]);
                    $teamId = (int) $db->lastInsertId();
                }

                $after = team_audit_snapshot($db, $teamId);
                if ($after === null) {
                    throw new RuntimeException('Team audit snapshot could not be loaded after creation.');
                }
                team_audit_write(
                    $db,
                    $teamId,
                    'CREATE',
                    null,
                    $after,
                    $hasPrefixCol
                        ? "Team created with Prefix '{$normalizedPrefix}' via team_integrity_update_team"
                        : 'Team created via team_integrity_update_team',
                    $operationId
                );
                $message = 'Team created successfully';
            }

            $db->commit();
            return ['success' => true, 'message' => $message, 'team_id' => $teamId];
        } catch (PDOException $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            if ((int) ($e->errorInfo[1] ?? 0) === 1062) {
                return ['success' => false, 'message' => 'Team Prefix already exists or has already been issued.', 'team_id' => $teamId];
            }
            return ['success' => false, 'message' => 'Error saving team: ' . $e->getMessage(), 'team_id' => $teamId];
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            return ['success' => false, 'message' => 'Error saving team: ' . $e->getMessage(), 'team_id' => $teamId];
        } finally {
            db_close($db);
        }
    }
}

if (!function_exists('team_integrity_delete_team')) {
    /**
     * @return array{success:bool,message:string}
     */
    function team_integrity_delete_team(int $teamId): array
    {
        if ($teamId <= 0) {
            return ['success' => false, 'message' => 'Invalid team ID'];
        }

        $db = db_open();
        $operationId = team_audit_operation_id();
        try {
            $db->beginTransaction();

            $team = team_integrity_lock_team($db, $teamId);
            if ($team === null) {
                $db->rollBack();
                return ['success' => false, 'message' => 'Team not found.'];
            }

            // Authoritative revalidation inside the transaction.
            $riskCount = team_integrity_risk_count_db($db, $teamId);
            if ($riskCount > 0) {
                $db->rollBack();
                return [
                    'success' => false,
                    'message' => "Cannot delete Team: it owns {$riskCount} Risk(s). Reassign the Risks first.",
                ];
            }

            // Capture the Team, its memberships, and its role scopes before the
            // dependent rows are removed. The audit row has no FK to team, so it
            // survives the delete.
            $before = team_audit_snapshot($db, $teamId);

            $junctionTables = [
                'user_to_team' => 'team_id',
                'mitigation_to_team' => 'team_id',
                'risk_to_team' => 'team_id',
                'items_to_teams' => 'team_id',
                'business_unit_to_team' => 'team_id',
                'remote_team_mapping' => 'local_team_id',
            ];
            foreach ($junctionTables as $table => $column) {
                if (!function_exists('table_exists') || !table_exists($table)) {
                    continue;
                }
                $stmt = $db->prepare("DELETE FROM `{$table}` WHERE `{$column}` = ?");
                $stmt->execute([$teamId]);
            }

            $stmt = $db->prepare('DELETE FROM role_scopes WHERE team_id = ?');
            $stmt->execute([$teamId]);

            $stmt = $db->prepare('DELETE FROM team WHERE value = ?');
            $stmt->execute([$teamId]);

            team_audit_write(
                $db,
                $teamId,
                'DELETE',
                $before,
                null,
                'Team deleted via team_integrity_delete_team',
                $operationId
            );

            $db->commit();
            return ['success' => true, 'message' => 'Team deleted successfully'];
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            return ['success' => false, 'message' => 'Error deleting team: ' . $e->getMessage()];
        } finally {
            db_close($db);
        }
    }
}
