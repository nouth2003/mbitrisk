<?php
declare(strict_types=1);

namespace Cm;

use PDO;

require_once __DIR__ . '/CmAuditService.php';
require_once __DIR__ . '/CmControlOwnershipService.php';

final class CmImplementationService
{
    /**
     * GOV-CM-05 (CC-01): Idempotently resolve or create a 1:1 framework_controls bridge row
     * for a ce_control_library control so Approved CE Adapter can sync to risk_control_effectiveness.
     */
    public static function ensureFrameworkControlBridge(
        PDO $db,
        int $libraryControlId,
        int $actorUserId,
        ?string $operationId = null
    ): int {
        $libStmt = $db->prepare('SELECT id, control_id, title, description, owner_user_id FROM ce_control_library WHERE id = :id LIMIT 1');
        $libStmt->execute([':id' => $libraryControlId]);
        $lib = $libStmt->fetch(PDO::FETCH_ASSOC);
        if (!$lib) {
            throw new CmValidationException('Library control not found for CC-01 bridge: #' . $libraryControlId);
        }

        $code = trim((string) ($lib['control_id'] ?? ''));
        $title = trim((string) ($lib['title'] ?? ''));
        if ($code === '') {
            $code = 'CM-LIB-' . $libraryControlId;
        }
        if ($title === '') {
            $title = $code;
        }
        $desc = (string) ($lib['description'] ?? $title);
        $ownerId = !empty($lib['owner_user_id']) ? (int) $lib['owner_user_id'] : null;

        // Reuse existing active cm_bridge row for this control_number (idempotent 1:1)
        $find = $db->prepare(
            "SELECT id FROM framework_controls
             WHERE control_origin = 'cm_bridge' AND control_number = :code AND deleted = 0
             ORDER BY id ASC LIMIT 1"
        );
        $find->execute([':code' => $code]);
        $existingId = (int) $find->fetchColumn();
        if ($existingId > 0) {
            return $existingId;
        }

        $ins = $db->prepare(
            "INSERT INTO framework_controls
                (short_name, description, control_owner, control_number, control_status,
                 lifecycle_status, deleted, definition_source, control_origin)
             VALUES
                (:short_name, :description, :owner, :code, 1, 'active', 0, 'manual', 'cm_bridge')"
        );
        $ins->bindValue(':short_name', substr($title, 0, 1000), PDO::PARAM_STR);
        $ins->bindValue(':description', $desc, PDO::PARAM_STR);
        if ($ownerId !== null && $ownerId > 0) {
            $ins->bindValue(':owner', $ownerId, PDO::PARAM_INT);
        } else {
            $ins->bindValue(':owner', null, PDO::PARAM_NULL);
        }
        $ins->bindValue(':code', substr($code, 0, 100), PDO::PARAM_STR);
        $ins->execute();
        $fwId = (int) $db->lastInsertId();

        CmAuditService::record($db, 'FRAMEWORK_BRIDGE', $fwId, 'CREATE_CC01_BRIDGE', $actorUserId, null, [
            'library_control_id' => $libraryControlId,
            'control_number' => $code,
            'framework_control_id' => $fwId,
            'control_origin' => 'cm_bridge',
        ], $operationId);

        return $fwId;
    }

    public static function createImplementation(PDO $db, array $data, int $actorUserId): int
    {
        $scopeType = (string) ($data['scope_type'] ?? '');
        $validScopes = ['ORGANIZATION', 'CENTER', 'TEAM', 'SYSTEM', 'APPLICATION'];
        if (!in_array($scopeType, $validScopes, true)) {
            throw new CmValidationException('Invalid scope_type');
        }

        $libraryControlId = (int) ($data['library_control_id'] ?? 0);
        $scopeId = (int) ($data['scope_id'] ?? 0);
        $primaryTeamId = (int) ($data['primary_team_id'] ?? 0);
        $frameworkControlId = isset($data['framework_control_id']) ? (int) $data['framework_control_id'] : null;
        $supportingTeamIds = array_values(array_unique(array_map('intval', $data['supporting_team_ids'] ?? [])));

        if ($libraryControlId <= 0 || $primaryTeamId <= 0) {
            throw new CmValidationException('library_control_id and primary_team_id are required');
        }
        if (in_array($primaryTeamId, $supportingTeamIds, true)) {
            throw new CmValidationException('Primary team cannot also be a supporting team');
        }

        // DEC-02B Option D: Require explicit user confirmation & capture Control Primary Owner snapshot (zero auto-sync)
        $ownershipSchemaReady = CmControlOwnershipService::hasSchema($db);
        $controlOwnershipStatus = 'OWNERSHIP_PENDING';
        $proposedPrimaryTeamId = null;
        $isOverride = false;
        $overrideReason = trim((string) ($data['override_reason'] ?? ''));

        if ($ownershipSchemaReady) {
            $confirmedRaw = $data['primary_team_confirmed'] ?? false;
            $confirmed = ($confirmedRaw === true || $confirmedRaw === 1 || $confirmedRaw === '1' || $confirmedRaw === 'true');
            if (!$confirmed) {
                throw new CmValidationException('Explicit Primary Implementation Team confirmation is required (DEC-02B).');
            }
            $owState = CmControlOwnershipService::getOwnershipState($db, $libraryControlId);
            $controlOwnershipStatus = (string) ($owState['ownership_status'] ?? 'OWNERSHIP_PENDING');
            $proposedPrimaryTeamId = isset($owState['primary_team']['team_id']) ? (int) $owState['primary_team']['team_id'] : null;
            if ($proposedPrimaryTeamId !== null && $primaryTeamId !== $proposedPrimaryTeamId) {
                $isOverride = true;
                if ($overrideReason === '') {
                    throw new CmValidationException('override_reason is required when overriding the Security Control Primary Team Owner (DEC-02B).');
                }
            }
        }

        $opId = CmAuditService::uuidV4();
        $ownTx = !$db->inTransaction();
        if ($ownTx) {
            $db->beginTransaction();
        }
        try {
            // GOV-CM-05: Auto-create/reuse 1:1 CC-01 framework_control_id bridge when not supplied
            if ($frameworkControlId === null || $frameworkControlId <= 0) {
                $frameworkControlId = self::ensureFrameworkControlBridge($db, $libraryControlId, $actorUserId, $opId);
            }

            $stmt = $db->prepare(
                'INSERT INTO cm_control_implementations
                    (library_control_id, library_version, scope_type, scope_id, primary_team_id,
                     framework_control_id, status, assessment_cycle, created_by)
                 VALUES (:cid, :lver, :stype, :sid, :pteam, :fwid, :st, :cyc, :uid)'
            );
            $stmt->execute([
                ':cid' => $libraryControlId,
                ':lver' => (int) ($data['library_version'] ?? 1),
                ':stype' => $scopeType,
                ':sid' => $scopeId,
                ':pteam' => $primaryTeamId,
                ':fwid' => $frameworkControlId,
                ':st' => $data['status'] ?? 'active',
                ':cyc' => $data['assessment_cycle'] ?? 'quarterly',
                ':uid' => $actorUserId,
            ]);
            $implId = (int) $db->lastInsertId();

            $teamStmt = $db->prepare(
                'INSERT INTO cm_implementation_teams (implementation_id, team_id, assignment_type, created_by)
                 VALUES (:iid, :tid, :atype, :uid)'
            );
            $teamStmt->execute([':iid' => $implId, ':tid' => $primaryTeamId, ':atype' => 'PRIMARY', ':uid' => $actorUserId]);
            foreach ($supportingTeamIds as $sidTeam) {
                if ($sidTeam > 0) {
                    $teamStmt->execute([':iid' => $implId, ':tid' => $sidTeam, ':atype' => 'SUPPORTING', ':uid' => $actorUserId]);
                }
            }

            // Instantiate active measures from cm_control_measure_map with INHERITED primary team
            $mapStmt = $db->prepare(
                'SELECT measure_id, is_mandatory FROM cm_control_measure_map
                 WHERE library_control_id = :cid AND (effective_to IS NULL OR effective_to >= CURDATE())'
            );
            $mapStmt->execute([':cid' => $libraryControlId]);
            $imStmt = $db->prepare(
                'INSERT INTO cm_implementation_measures
                    (implementation_id, measure_id, applicability, is_mandatory, owner_team_id, primary_team_mode, implementation_status)
                 VALUES (:iid, :mid, "applicable", :mand, :tid, "INHERITED", "NOT_IMPLEMENTED")'
            );
            foreach ($mapStmt->fetchAll(PDO::FETCH_ASSOC) as $m) {
                $imStmt->execute([
                    ':iid' => $implId,
                    ':mid' => (int) $m['measure_id'],
                    ':mand' => (int) $m['is_mandatory'],
                    ':tid' => $primaryTeamId,
                ]);
            }

            CmAuditService::record($db, 'IMPLEMENTATION', $implId, 'CREATE', $actorUserId, null, [
                'library_control_id' => $libraryControlId,
                'scope_type' => $scopeType,
                'scope_id' => $scopeId,
                'primary_team_id' => $primaryTeamId,
                'supporting_team_ids' => $supportingTeamIds,
                'framework_control_id' => $frameworkControlId,
                'control_ownership_status_at_creation' => $controlOwnershipStatus,
                'proposed_primary_team_id' => $proposedPrimaryTeamId,
                'primary_team_confirmed' => $ownershipSchemaReady ? true : null,
                'is_override' => $isOverride,
                'override_reason' => $isOverride ? $overrideReason : null,
            ], $opId, $scopeType, $scopeId);

            if ($ownTx) {
                $db->commit();
            }
            return $implId;
        } catch (\Throwable $e) {
            if ($ownTx && $db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Option C Team Inheritance: atomically updates primary team and cascades ONLY to INHERITED measures.
     */
    public static function setPrimaryTeam(PDO $db, int $implementationId, int $newPrimaryTeamId, int $actorUserId, int $expectedRowVersion): array
    {
        $opId = CmAuditService::uuidV4();
        $ownTx = !$db->inTransaction();
        if ($ownTx) {
            $db->beginTransaction();
        }
        try {
            $stmt = $db->prepare('SELECT * FROM cm_control_implementations WHERE id = :id FOR UPDATE');
            $stmt->execute([':id' => $implementationId]);
            $impl = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$impl) {
                throw new CmValidationException('Implementation not found');
            }
            if ((int) $impl['row_version'] !== $expectedRowVersion) {
                throw new CmConflictException('Optimistic lock conflict (409) on cm_control_implementations');
            }

            $oldPrimary = (int) $impl['primary_team_id'];

            $db->prepare('UPDATE cm_control_implementations SET primary_team_id = :tid, updated_by = :uid, row_version = row_version + 1 WHERE id = :id')
                ->execute([':tid' => $newPrimaryTeamId, ':uid' => $actorUserId, ':id' => $implementationId]);

            // Remove old PRIMARY and avoid overlap if newPrimary was SUPPORTING
            $db->prepare('DELETE FROM cm_implementation_teams WHERE implementation_id = :id AND (assignment_type = "PRIMARY" OR team_id = :ntid)')
                ->execute([':id' => $implementationId, ':ntid' => $newPrimaryTeamId]);
            $db->prepare('INSERT INTO cm_implementation_teams (implementation_id, team_id, assignment_type, created_by) VALUES (:id, :tid, "PRIMARY", :uid)')
                ->execute([':id' => $implementationId, ':tid' => $newPrimaryTeamId, ':uid' => $actorUserId]);

            // Cascade ONLY to INHERITED measures
            $inhStmt = $db->prepare('SELECT id, owner_team_id FROM cm_implementation_measures WHERE implementation_id = :id AND primary_team_mode = "INHERITED" FOR UPDATE');
            $inhStmt->execute([':id' => $implementationId]);
            $inherited = $inhStmt->fetchAll(PDO::FETCH_ASSOC);

            $updIm = $db->prepare('UPDATE cm_implementation_measures SET owner_team_id = :tid, row_version = row_version + 1 WHERE id = :mid');
            $cascadedIds = [];
            foreach ($inherited as $row) {
                $mid = (int) $row['id'];
                $updIm->execute([':tid' => $newPrimaryTeamId, ':mid' => $mid]);
                $cascadedIds[] = $mid;
                CmAuditService::record($db, 'IMPL_MEASURE', $mid, 'TEAM_INHERIT_CASCADE', $actorUserId, [
                    'owner_team_id' => (int) $row['owner_team_id'],
                    'primary_team_mode' => 'INHERITED',
                ], [
                    'owner_team_id' => $newPrimaryTeamId,
                    'primary_team_mode' => 'INHERITED',
                ], $opId, (string) $impl['scope_type'], (int) $impl['scope_id']);
            }

            CmAuditService::record($db, 'IMPLEMENTATION', $implementationId, 'TEAM_CHANGE', $actorUserId, [
                'primary_team_id' => $oldPrimary,
            ], [
                'primary_team_id' => $newPrimaryTeamId,
                'cascaded_measure_ids' => $cascadedIds,
                'control_ownership_modified' => false,
            ], $opId, (string) $impl['scope_type'], (int) $impl['scope_id']);

            if ($ownTx) {
                $db->commit();
            }
            return ['operation_id' => $opId, 'cascaded_measure_ids' => $cascadedIds];
        } catch (\Throwable $e) {
            if ($ownTx && $db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
    }

    public static function overrideMeasureTeam(PDO $db, int $implMeasureId, int $overrideTeamId, int $actorUserId): void
    {
        $stmt = $db->prepare('SELECT * FROM cm_implementation_measures WHERE id = :id');
        $stmt->execute([':id' => $implMeasureId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new CmValidationException('Implementation measure not found');
        }

        $db->prepare('UPDATE cm_implementation_measures SET owner_team_id = :tid, primary_team_mode = "OVERRIDDEN", row_version = row_version + 1 WHERE id = :id')
            ->execute([':tid' => $overrideTeamId, ':id' => $implMeasureId]);

        CmAuditService::record($db, 'IMPL_MEASURE', $implMeasureId, 'TEAM_OVERRIDE', $actorUserId, [
            'owner_team_id' => (int) $row['owner_team_id'],
            'primary_team_mode' => $row['primary_team_mode'],
        ], [
            'owner_team_id' => $overrideTeamId,
            'primary_team_mode' => 'OVERRIDDEN',
        ]);
    }

    public static function restoreMeasureInheritance(PDO $db, int $implMeasureId, int $actorUserId): void
    {
        $stmt = $db->prepare(
            'SELECT im.*, ci.primary_team_id
             FROM cm_implementation_measures im
             INNER JOIN cm_control_implementations ci ON ci.id = im.implementation_id
             WHERE im.id = :id'
        );
        $stmt->execute([':id' => $implMeasureId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new CmValidationException('Implementation measure not found');
        }

        $parentTeam = (int) $row['primary_team_id'];
        $db->prepare('UPDATE cm_implementation_measures SET owner_team_id = :tid, primary_team_mode = "INHERITED", row_version = row_version + 1 WHERE id = :id')
            ->execute([':tid' => $parentTeam, ':id' => $implMeasureId]);

        CmAuditService::record($db, 'IMPL_MEASURE', $implMeasureId, 'TEAM_RESTORE_INHERITANCE', $actorUserId, [
            'owner_team_id' => (int) $row['owner_team_id'],
            'primary_team_mode' => $row['primary_team_mode'],
        ], [
            'owner_team_id' => $parentTeam,
            'primary_team_mode' => 'INHERITED',
        ]);
    }
}
