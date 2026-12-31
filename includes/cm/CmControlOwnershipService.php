<?php
declare(strict_types=1);

namespace Cm;

use PDO;
use PDOException;

/**
 * R1-H Stage 2 (DEC-02A Option D): Security Control Team Ownership Service.
 *
 * Invariants:
 * - Exactly one ACTIVE PRIMARY Team Owner per Security Control once assigned (DB-enforced uq_cto_active_primary).
 * - Zero or more ACTIVE SUPPORTING Team Owners; no duplicate active Team per Control (DB-enforced uq_cto_active_pair).
 * - Zero hard deletions: historical rows transition to status = 'ENDED' with effective_to & ended_by.
 * - Never modifies ce_control_library.control_id.
 * - Never auto-synchronizes cm_control_implementations.primary_team_id (DEC-02B Option D).
 * - Never infers Team ownership from owner_user_id, user_to_team, Center, or team_leader_user_id.
 */
final class CmControlOwnershipService
{
    public static function hasSchema(PDO $db): bool
    {
        $stmt = $db->query(
            "SELECT COUNT(*) FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cm_control_team_owners'"
        );
        return $stmt && (int) $stmt->fetchColumn() > 0;
    }

    /**
     * Assign initial PRIMARY + optional SUPPORTING Team Owners to a Security Control.
     *
     * @param int[] $supportingTeamIds
     */
    public static function assignInitialOwners(
        PDO $db,
        int $libraryControlId,
        int $primaryTeamId,
        array $supportingTeamIds,
        int $actorUserId,
        ?string $reason = null,
        ?string $operationId = null
    ): array {
        if ($libraryControlId <= 0 || $primaryTeamId <= 0) {
            throw new CmValidationException('library_control_id and primary_team_id are required.');
        }

        $supIds = array_values(array_unique(array_filter(
            array_map('intval', $supportingTeamIds),
            static fn(int $id): bool => $id > 0
        )));
        if (in_array($primaryTeamId, $supIds, true)) {
            throw new CmValidationException('Primary Team cannot also be assigned as a Supporting Team on the same Security Control.');
        }

        $opId = $operationId ?: CmAuditService::uuidV4();
        $ownTx = !$db->inTransaction();
        if ($ownTx) {
            $db->beginTransaction();
        }
        try {
            $ctrl = self::lockControl($db, $libraryControlId);
            self::assertTeamsExist($db, array_merge([$primaryTeamId], $supIds));

            // Fail-closed if control already has an active PRIMARY owner
            $chk = $db->prepare(
                "SELECT id FROM cm_control_team_owners
                 WHERE library_control_id = :cid AND status = 'ACTIVE' AND ownership_type = 'PRIMARY'
                 LIMIT 1"
            );
            $chk->execute([':cid' => $libraryControlId]);
            if ($chk->fetchColumn()) {
                throw new CmConflictException('Security Control already has an active PRIMARY Team Owner; use reassignPrimaryTeam().');
            }

            $ins = $db->prepare(
                "INSERT INTO cm_control_team_owners
                    (library_control_id, team_id, ownership_type, status, effective_from, created_by, assignment_reason, audit_operation_id)
                 VALUES
                    (:cid, :tid, :otype, 'ACTIVE', NOW(), :uid, :reason, :op)"
            );
            $ins->execute([
                ':cid' => $libraryControlId,
                ':tid' => $primaryTeamId,
                ':otype' => 'PRIMARY',
                ':uid' => $actorUserId,
                ':reason' => $reason !== null && trim($reason) !== '' ? trim($reason) : 'Initial ownership assignment',
                ':op' => $opId,
            ]);

            foreach ($supIds as $sid) {
                $ins->execute([
                    ':cid' => $libraryControlId,
                    ':tid' => $sid,
                    ':otype' => 'SUPPORTING',
                    ':uid' => $actorUserId,
                    ':reason' => $reason !== null && trim($reason) !== '' ? trim($reason) : 'Initial supporting assignment',
                    ':op' => $opId,
                ]);
            }

            CmAuditService::record($db, 'CONTROL_OWNERSHIP', $libraryControlId, 'ASSIGN_INITIAL', $actorUserId, null, [
                'control_id' => (string) $ctrl['control_id'],
                'primary_team_id' => $primaryTeamId,
                'supporting_team_ids' => $supIds,
                'reason' => $reason,
                'control_code_unchanged' => true,
            ], $opId);

            if ($ownTx) {
                $db->commit();
            }
            return [
                'operation_id' => $opId,
                'library_control_id' => $libraryControlId,
                'primary_team_id' => $primaryTeamId,
                'supporting_team_ids' => $supIds,
            ];
        } catch (PDOException $e) {
            if ($ownTx && $db->inTransaction()) {
                $db->rollBack();
            }
            if ((int) ($e->errorInfo[1] ?? 0) === 1062) {
                throw new CmConflictException('Concurrent or duplicate active Team Owner assignment rejected by database constraint.');
            }
            throw $e;
        } catch (\Throwable $e) {
            if ($ownTx && $db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Atomically reassign the PRIMARY Team Owner of a Security Control.
     * Preserves full history (status = 'ENDED'), never mutates control_id, and never auto-syncs Implementations.
     */
    public static function reassignPrimaryTeam(
        PDO $db,
        int $libraryControlId,
        int $newPrimaryTeamId,
        int $actorUserId,
        string $reason
    ): array {
        $reason = trim($reason);
        if ($libraryControlId <= 0 || $newPrimaryTeamId <= 0) {
            throw new CmValidationException('library_control_id and new_primary_team_id are required.');
        }
        if ($reason === '') {
            throw new CmValidationException('Reassignment reason is required.');
        }

        $opId = CmAuditService::uuidV4();
        $ownTx = !$db->inTransaction();
        if ($ownTx) {
            $db->beginTransaction();
        }
        try {
            $ctrl = self::lockControl($db, $libraryControlId);
            self::assertTeamsExist($db, [$newPrimaryTeamId]);

            $curStmt = $db->prepare(
                "SELECT id, team_id FROM cm_control_team_owners
                 WHERE library_control_id = :cid AND status = 'ACTIVE' AND ownership_type = 'PRIMARY'
                 FOR UPDATE"
            );
            $curStmt->execute([':cid' => $libraryControlId]);
            $currentPrimary = $curStmt->fetch(PDO::FETCH_ASSOC);
            $previousPrimaryTeamId = $currentPrimary ? (int) $currentPrimary['team_id'] : null;

            if ($previousPrimaryTeamId === $newPrimaryTeamId) {
                throw new CmValidationException('Selected Team is already the active PRIMARY Team Owner.');
            }

            // Soft-end previous ACTIVE PRIMARY (never DELETE)
            if ($currentPrimary) {
                $db->prepare(
                    "UPDATE cm_control_team_owners
                     SET status = 'ENDED', effective_to = NOW(), ended_by = :uid
                     WHERE id = :id"
                )->execute([':uid' => $actorUserId, ':id' => (int) $currentPrimary['id']]);
            }

            // If newPrimaryTeamId is currently ACTIVE SUPPORTING on this control, soft-end that row first
            $supStmt = $db->prepare(
                "SELECT id FROM cm_control_team_owners
                 WHERE library_control_id = :cid AND team_id = :tid AND status = 'ACTIVE' AND ownership_type = 'SUPPORTING'
                 FOR UPDATE"
            );
            $supStmt->execute([':cid' => $libraryControlId, ':tid' => $newPrimaryTeamId]);
            $existingSupId = (int) $supStmt->fetchColumn();
            if ($existingSupId > 0) {
                $db->prepare(
                    "UPDATE cm_control_team_owners
                     SET status = 'ENDED', effective_to = NOW(), ended_by = :uid
                     WHERE id = :id"
                )->execute([':uid' => $actorUserId, ':id' => $existingSupId]);
            }

            $db->prepare(
                "INSERT INTO cm_control_team_owners
                    (library_control_id, team_id, ownership_type, status, effective_from, created_by, assignment_reason, audit_operation_id)
                 VALUES
                    (:cid, :tid, 'PRIMARY', 'ACTIVE', NOW(), :uid, :reason, :op)"
            )->execute([
                ':cid' => $libraryControlId,
                ':tid' => $newPrimaryTeamId,
                ':uid' => $actorUserId,
                ':reason' => $reason,
                ':op' => $opId,
            ]);

            CmAuditService::record($db, 'CONTROL_OWNERSHIP', $libraryControlId, 'REASSIGN_PRIMARY', $actorUserId, [
                'control_id' => (string) $ctrl['control_id'],
                'primary_team_id' => $previousPrimaryTeamId,
            ], [
                'control_id' => (string) $ctrl['control_id'],
                'primary_team_id' => $newPrimaryTeamId,
                'promoted_from_supporting' => $existingSupId > 0,
                'reason' => $reason,
                'control_code_unchanged' => true,
                'implementations_auto_synced' => false,
            ], $opId);

            if ($ownTx) {
                $db->commit();
            }
            return [
                'operation_id' => $opId,
                'library_control_id' => $libraryControlId,
                'previous_primary_team_id' => $previousPrimaryTeamId,
                'new_primary_team_id' => $newPrimaryTeamId,
            ];
        } catch (PDOException $e) {
            if ($ownTx && $db->inTransaction()) {
                $db->rollBack();
            }
            if ((int) ($e->errorInfo[1] ?? 0) === 1062) {
                throw new CmConflictException('Concurrent PRIMARY Team Owner reassignment conflict.');
            }
            throw $e;
        } catch (\Throwable $e) {
            if ($ownTx && $db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
    }

    public static function addSupportingTeam(
        PDO $db,
        int $libraryControlId,
        int $teamId,
        int $actorUserId,
        ?string $reason = null
    ): array {
        if ($libraryControlId <= 0 || $teamId <= 0) {
            throw new CmValidationException('library_control_id and team_id are required.');
        }

        $opId = CmAuditService::uuidV4();
        $ownTx = !$db->inTransaction();
        if ($ownTx) {
            $db->beginTransaction();
        }
        try {
            $ctrl = self::lockControl($db, $libraryControlId);
            self::assertTeamsExist($db, [$teamId]);

            $db->prepare(
                "INSERT INTO cm_control_team_owners
                    (library_control_id, team_id, ownership_type, status, effective_from, created_by, assignment_reason, audit_operation_id)
                 VALUES
                    (:cid, :tid, 'SUPPORTING', 'ACTIVE', NOW(), :uid, :reason, :op)"
            )->execute([
                ':cid' => $libraryControlId,
                ':tid' => $teamId,
                ':uid' => $actorUserId,
                ':reason' => $reason !== null && trim($reason) !== '' ? trim($reason) : 'Added supporting team',
                ':op' => $opId,
            ]);

            CmAuditService::record($db, 'CONTROL_OWNERSHIP', $libraryControlId, 'ADD_SUPPORTING', $actorUserId, null, [
                'control_id' => (string) $ctrl['control_id'],
                'supporting_team_id' => $teamId,
                'reason' => $reason,
            ], $opId);

            if ($ownTx) {
                $db->commit();
            }
            return ['operation_id' => $opId, 'library_control_id' => $libraryControlId, 'team_id' => $teamId];
        } catch (PDOException $e) {
            if ($ownTx && $db->inTransaction()) {
                $db->rollBack();
            }
            if ((int) ($e->errorInfo[1] ?? 0) === 1062) {
                throw new CmConflictException('Team is already an active owner (PRIMARY or SUPPORTING) of this Security Control.');
            }
            throw $e;
        } catch (\Throwable $e) {
            if ($ownTx && $db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
    }

    public static function endSupportingTeam(
        PDO $db,
        int $libraryControlId,
        int $teamId,
        int $actorUserId,
        string $reason
    ): array {
        $reason = trim($reason);
        if ($libraryControlId <= 0 || $teamId <= 0) {
            throw new CmValidationException('library_control_id and team_id are required.');
        }
        if ($reason === '') {
            throw new CmValidationException('Reason is required when ending a Supporting Team assignment.');
        }

        $opId = CmAuditService::uuidV4();
        $ownTx = !$db->inTransaction();
        if ($ownTx) {
            $db->beginTransaction();
        }
        try {
            $ctrl = self::lockControl($db, $libraryControlId);

            $stmt = $db->prepare(
                "SELECT id FROM cm_control_team_owners
                 WHERE library_control_id = :cid AND team_id = :tid AND ownership_type = 'SUPPORTING' AND status = 'ACTIVE'
                 FOR UPDATE"
            );
            $stmt->execute([':cid' => $libraryControlId, ':tid' => $teamId]);
            $rowId = (int) $stmt->fetchColumn();
            if ($rowId <= 0) {
                throw new CmValidationException('Active SUPPORTING Team assignment not found for this Security Control.');
            }

            $db->prepare(
                "UPDATE cm_control_team_owners
                 SET status = 'ENDED', effective_to = NOW(), ended_by = :uid
                 WHERE id = :id"
            )->execute([':uid' => $actorUserId, ':id' => $rowId]);

            CmAuditService::record($db, 'CONTROL_OWNERSHIP', $libraryControlId, 'END_SUPPORTING', $actorUserId, [
                'control_id' => (string) $ctrl['control_id'],
                'supporting_team_id' => $teamId,
                'status' => 'ACTIVE',
            ], [
                'control_id' => (string) $ctrl['control_id'],
                'supporting_team_id' => $teamId,
                'status' => 'ENDED',
                'reason' => $reason,
            ], $opId);

            if ($ownTx) {
                $db->commit();
            }
            return ['operation_id' => $opId, 'library_control_id' => $libraryControlId, 'team_id' => $teamId];
        } catch (\Throwable $e) {
            if ($ownTx && $db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
    }

    public static function getOwnershipState(PDO $db, int $libraryControlId): array
    {
        $batch = self::getOwnershipStatesBatch($db, [$libraryControlId]);
        return $batch[$libraryControlId] ?? [
            'ownership_status' => 'OWNERSHIP_PENDING',
            'primary_team' => null,
            'supporting_teams' => [],
        ];
    }

    /**
     * Batched read of active ownership states (zero N+1 queries).
     *
     * @param int[] $libraryControlIds
     * @return array<int, array{ownership_status:string,primary_team:?array,supporting_teams:array}>
     */
    public static function getOwnershipStatesBatch(PDO $db, array $libraryControlIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $libraryControlIds), static fn(int $v): bool => $v > 0)));
        $result = [];
        foreach ($ids as $id) {
            $result[$id] = [
                'ownership_status' => 'OWNERSHIP_PENDING',
                'primary_team' => null,
                'supporting_teams' => [],
            ];
        }
        if ($ids === [] || !self::hasSchema($db)) {
            return $result;
        }

        $in = implode(',', $ids);
        $stmt = $db->query(
            "SELECT o.id, o.library_control_id, o.team_id, o.ownership_type, o.effective_from,
                    o.assignment_reason, t.name AS team_name
             FROM cm_control_team_owners o
             LEFT JOIN team t ON t.value = o.team_id
             WHERE o.library_control_id IN ({$in}) AND o.status = 'ACTIVE'
             ORDER BY CASE WHEN o.ownership_type = 'PRIMARY' THEN 0 ELSE 1 END ASC, o.id ASC"
        );
        if (!$stmt) {
            return $result;
        }
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $cid = (int) $row['library_control_id'];
            $entry = [
                'assignment_id' => (int) $row['id'],
                'team_id' => (int) $row['team_id'],
                'team_name' => (string) ($row['team_name'] ?? ('Team #' . $row['team_id'])),
                'effective_from' => (string) $row['effective_from'],
                'assignment_reason' => $row['assignment_reason'],
            ];
            if ($row['ownership_type'] === 'PRIMARY') {
                $result[$cid]['ownership_status'] = 'OWNERSHIP_ACTIVE';
                $result[$cid]['primary_team'] = $entry;
            } else {
                $result[$cid]['supporting_teams'][] = $entry;
            }
        }
        return $result;
    }

    public static function getOwnershipHistory(PDO $db, int $libraryControlId): array
    {
        if ($libraryControlId <= 0 || !self::hasSchema($db)) {
            return [];
        }
        $stmt = $db->prepare(
            "SELECT o.id, o.library_control_id, o.team_id, t.name AS team_name,
                    o.ownership_type, o.status, o.effective_from, o.effective_to,
                    o.created_by, uc.name AS created_by_name,
                    o.ended_by, ue.name AS ended_by_name,
                    o.assignment_reason, o.audit_operation_id, o.created_at
             FROM cm_control_team_owners o
             LEFT JOIN team t ON t.value = o.team_id
             LEFT JOIN user uc ON uc.value = o.created_by
             LEFT JOIN user ue ON ue.value = o.ended_by
             WHERE o.library_control_id = :cid
             ORDER BY o.id DESC"
        );
        $stmt->execute([':cid' => $libraryControlId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * DEC-02A Option D: Import verified, business-signed ownership mappings atomically.
     * Rejects unsigned, malformed, unknown-control, unknown-team, or duplicate entries with zero partial writes.
     */
    public static function importVerifiedMappings(PDO $db, array $manifest, int $actorUserId, bool $dryRun = true): array
    {
        if (!self::hasSchema($db)) {
            throw new CmValidationException('cm_control_team_owners schema is not installed.');
        }

        $approvedBy = trim((string) ($manifest['approved_by'] ?? ''));
        $approvalDate = trim((string) ($manifest['approval_date'] ?? ''));
        $signature = trim((string) ($manifest['approval_signature'] ?? ''));
        $mappings = $manifest['mappings'] ?? null;

        if ($approvedBy === '' || $approvalDate === '' || $signature === '') {
            throw new CmValidationException('Mapping manifest must include non-empty approved_by, approval_date, and approval_signature.');
        }
        if (!is_array($mappings) || $mappings === []) {
            throw new CmValidationException('Mapping manifest must include a non-empty mappings array.');
        }

        // Validate every row before writing anything (all-or-nothing)
        $validated = [];
        $seenControlIds = [];
        $allTeamIds = [];

        foreach ($mappings as $idx => $item) {
            if (!is_array($item)) {
                throw new CmValidationException("Malformed mapping entry at index {$idx}.");
            }
            $code = trim((string) ($item['control_id'] ?? ''));
            $libId = (int) ($item['library_control_id'] ?? 0);
            $primaryTeamId = (int) ($item['primary_team_id'] ?? 0);
            $supIds = array_values(array_unique(array_filter(
                array_map('intval', (array) ($item['supporting_team_ids'] ?? [])),
                static fn(int $v): bool => $v > 0
            )));

            if ($primaryTeamId <= 0) {
                throw new CmValidationException("Missing valid primary_team_id at mapping index {$idx}.");
            }
            if (in_array($primaryTeamId, $supIds, true)) {
                throw new CmValidationException("primary_team_id overlaps supporting_team_ids at mapping index {$idx}.");
            }

            if ($libId > 0) {
                $cStmt = $db->prepare('SELECT id, control_id FROM ce_control_library WHERE id = :id LIMIT 1');
                $cStmt->execute([':id' => $libId]);
            } elseif ($code !== '') {
                $cStmt = $db->prepare('SELECT id, control_id FROM ce_control_library WHERE control_id = :c LIMIT 1');
                $cStmt->execute([':c' => $code]);
            } else {
                throw new CmValidationException("Mapping entry at index {$idx} requires library_control_id or control_id.");
            }
            $ctrl = $cStmt->fetch(PDO::FETCH_ASSOC);
            if (!$ctrl) {
                throw new CmValidationException("Unknown Security Control at mapping index {$idx}.");
            }
            $resolvedId = (int) $ctrl['id'];
            if (isset($seenControlIds[$resolvedId])) {
                throw new CmValidationException("Duplicate Security Control mapping in file for control_id {$ctrl['control_id']}.");
            }
            $seenControlIds[$resolvedId] = true;
            $allTeamIds[] = $primaryTeamId;
            foreach ($supIds as $sid) {
                $allTeamIds[] = $sid;
            }

            $validated[] = [
                'library_control_id' => $resolvedId,
                'control_id' => (string) $ctrl['control_id'],
                'primary_team_id' => $primaryTeamId,
                'supporting_team_ids' => $supIds,
                'reason' => trim((string) ($item['reason'] ?? "Verified business-signed import ({$approvedBy} / {$approvalDate})")),
            ];
        }

        self::assertTeamsExist($db, array_values(array_unique($allTeamIds)));

        if ($dryRun) {
            return [
                'dry_run' => true,
                'validated_count' => count($validated),
                'imported_count' => 0,
                'approved_by' => $approvedBy,
                'approval_date' => $approvalDate,
            ];
        }

        $opId = CmAuditService::uuidV4();
        $ownTx = !$db->inTransaction();
        if ($ownTx) {
            $db->beginTransaction();
        }
        try {
            $imported = 0;
            foreach ($validated as $row) {
                self::assignInitialOwners(
                    $db,
                    $row['library_control_id'],
                    $row['primary_team_id'],
                    $row['supporting_team_ids'],
                    $actorUserId,
                    $row['reason'],
                    $opId
                );
                $imported++;
            }
            if ($ownTx) {
                $db->commit();
            }
            return [
                'dry_run' => false,
                'operation_id' => $opId,
                'validated_count' => count($validated),
                'imported_count' => $imported,
                'approved_by' => $approvedBy,
                'approval_date' => $approvalDate,
            ];
        } catch (\Throwable $e) {
            if ($ownTx && $db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
    }

    private static function lockControl(PDO $db, int $libraryControlId): array
    {
        $stmt = $db->prepare('SELECT id, control_id FROM ce_control_library WHERE id = :id FOR UPDATE');
        $stmt->execute([':id' => $libraryControlId]);
        $ctrl = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$ctrl) {
            throw new CmValidationException('Security Control not found: #' . $libraryControlId);
        }
        return $ctrl;
    }

    /**
     * @param int[] $teamIds
     */
    private static function assertTeamsExist(PDO $db, array $teamIds): void
    {
        $clean = array_values(array_unique(array_filter(array_map('intval', $teamIds), static fn(int $v): bool => $v > 0)));
        if ($clean === []) {
            throw new CmValidationException('At least one valid team_id is required.');
        }
        $in = implode(',', $clean);
        $cnt = (int) $db->query("SELECT COUNT(*) FROM team WHERE value IN ({$in})")->fetchColumn();
        if ($cnt !== count($clean)) {
            throw new CmValidationException('One or more specified team_id values do not exist in team table.');
        }
    }
}
