<?php
declare(strict_types=1);

namespace Cm;

use PDO;

final class CmCatalogService
{
    /**
     * GOV-CM-06 (CC-03): Create a new Enterprise Control in draft status (pending Maker-Checker approval).
     */
    public static function createControl(PDO $db, array $data, int $actorUserId): int
    {
        $code = trim((string) ($data['control_id'] ?? ''));
        $title = trim((string) ($data['title'] ?? ''));
        if ($title === '') {
            throw new CmValidationException('title is required');
        }

        $ownershipSchemaReady = CmControlOwnershipService::hasSchema($db);
        $primaryTeamId = (int) ($data['primary_team_id'] ?? 0);
        $rawSup = $data['supporting_team_ids'] ?? [];
        if (!is_array($rawSup)) {
            $rawSup = array_filter(explode(',', (string) $rawSup), static fn(string $v): bool => trim($v) !== '');
        }
        $supportingTeamIds = array_values(array_unique(array_filter(
            array_map('intval', $rawSup),
            static fn(int $v): bool => $v > 0
        )));

        if ($ownershipSchemaReady && $primaryTeamId <= 0) {
            $allowPendingOwnership = !empty($data['allow_pending_ownership']) && $code !== '';
            if (!$allowPendingOwnership) {
                throw new CmValidationException('primary_team_id is required when creating a new Security Control (DEC-02A).');
            }
        }
        if ($primaryTeamId > 0 && in_array($primaryTeamId, $supportingTeamIds, true)) {
            throw new CmValidationException('Primary Team cannot also be selected as a Supporting Team.');
        }

        $rawType = strtolower(trim((string) ($data['control_type'] ?? 'preventive')));
        $ctype = in_array($rawType, ['preventive', 'detective', 'corrective'], true) ? $rawType : 'preventive';

        $opId = CmAuditService::uuidV4();
        $ownTx = !$db->inTransaction();
        if ($ownTx) {
            $db->beginTransaction();
        }
        try {
            if ($code === '') {
                if (!CmCodeGeneratorService::hasSchema($db)) {
                    throw new CmValidationException('control_id is required when cm_code_sequences is not installed.');
                }
                if (($data['code_format'] ?? '') === 'TEAM_PREFIX_4') {
                    $code = CmCodeGeneratorService::nextTeamPrefixedSecurityControlCode($db, $primaryTeamId, $actorUserId);
                } else {
                    $code = CmCodeGeneratorService::nextSecurityControlCode($db, $primaryTeamId, $actorUserId);
                }
            } else {
                $dup = $db->prepare('SELECT id FROM ce_control_library WHERE control_id = :code LIMIT 1');
                $dup->execute([':code' => $code]);
                if ($dup->fetchColumn()) {
                    throw new CmValidationException('Control ID already exists: ' . $code);
                }
            }

            $hasEntityCol = CmControlFamilyService::hasEntityTypeColumn($db);
            $entityType = strtoupper(trim((string) ($data['control_entity_type'] ?? 'SECURITY_CONTROL')));
            if (!in_array($entityType, ['SECURITY_CONTROL', 'ENTERPRISE_CONTROL'], true)) {
                throw new CmValidationException('Invalid control_entity_type: must be SECURITY_CONTROL or ENTERPRISE_CONTROL.');
            }

            if ($hasEntityCol) {
                $stmt = $db->prepare(
                    'INSERT INTO ce_control_library
                        (control_id, title, domain, control_class, status, description, control_objective,
                         framework, category, control_type, control_entity_type, is_custom, owner_user_id, version, effective_from,
                         approval_status, created_by, row_version, created_at)
                     VALUES
                        (:code, :title, :domain, :cclass, "active", :desc, :obj,
                         :fw, :cat, :ctype, :etype, 1, :owner, 1, :eff,
                         "draft", :uid, 1, NOW())'
                );
                $stmt->execute([
                    ':code' => substr($code, 0, 64),
                    ':title' => substr($title, 0, 255),
                    ':domain' => substr(trim((string) ($data['domain'] ?? 'General')), 0, 128),
                    ':cclass' => substr(trim((string) ($data['control_class'] ?? 'General')), 0, 255),
                    ':desc' => $data['description'] ?? null,
                    ':obj' => $data['control_objective'] ?? null,
                    ':fw' => substr(trim((string) ($data['framework'] ?? 'Enterprise')), 0, 128),
                    ':cat' => substr(trim((string) ($data['category'] ?? 'Operational')), 0, 128),
                    ':ctype' => $ctype,
                    ':etype' => $entityType,
                    ':owner' => !empty($data['owner_user_id']) ? (int) $data['owner_user_id'] : null,
                    ':eff' => $data['effective_from'] ?? date('Y-m-d'),
                    ':uid' => $actorUserId,
                ]);
            } else {
                $stmt = $db->prepare(
                    'INSERT INTO ce_control_library
                        (control_id, title, domain, control_class, status, description, control_objective,
                         framework, category, control_type, is_custom, owner_user_id, version, effective_from,
                         approval_status, created_by, row_version, created_at)
                     VALUES
                        (:code, :title, :domain, :cclass, "active", :desc, :obj,
                         :fw, :cat, :ctype, 1, :owner, 1, :eff,
                         "draft", :uid, 1, NOW())'
                );
                $stmt->execute([
                    ':code' => substr($code, 0, 64),
                    ':title' => substr($title, 0, 255),
                    ':domain' => substr(trim((string) ($data['domain'] ?? 'General')), 0, 128),
                    ':cclass' => substr(trim((string) ($data['control_class'] ?? 'General')), 0, 255),
                    ':desc' => $data['description'] ?? null,
                    ':obj' => $data['control_objective'] ?? null,
                    ':fw' => substr(trim((string) ($data['framework'] ?? 'Enterprise')), 0, 128),
                    ':cat' => substr(trim((string) ($data['category'] ?? 'Operational')), 0, 128),
                    ':ctype' => $ctype,
                    ':owner' => !empty($data['owner_user_id']) ? (int) $data['owner_user_id'] : null,
                    ':eff' => $data['effective_from'] ?? date('Y-m-d'),
                    ':uid' => $actorUserId,
                ]);
            }
            $id = (int) $db->lastInsertId();

            if ($entityType === 'SECURITY_CONTROL') {
                CmCodeGeneratorService::bindIssuedCodeEntity($db, $code, 'SECURITY_CONTROL', $id, $primaryTeamId > 0 ? $primaryTeamId : null, $actorUserId);
            }

            if ($ownershipSchemaReady && $primaryTeamId > 0) {
                CmControlOwnershipService::assignInitialOwners(
                    $db,
                    $id,
                    $primaryTeamId,
                    $supportingTeamIds,
                    $actorUserId,
                    isset($data['assignment_reason']) ? (string) $data['assignment_reason'] : 'Initial assignment at Control creation',
                    $opId
                );
            }

            CmAuditService::record($db, 'CONTROL_CATALOG', $id, 'CREATE', $actorUserId, null, [
                'control_id' => $code,
                'title' => $title,
                'version' => 1,
                'approval_status' => 'draft',
                'primary_team_id' => $primaryTeamId > 0 ? $primaryTeamId : null,
                'supporting_team_ids' => $supportingTeamIds,
            ], $opId);

            if ($ownTx) {
                $db->commit();
            }
            return $id;
        } catch (\Throwable $e) {
            if ($ownTx && $db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
    }

    /**
     * GOV-CM-06 (CC-03): Update control draft with optimistic locking (row_version -> 409 on conflict).
     */
    public static function updateControlDraft(PDO $db, int $controlId, array $data, int $actorUserId, int $expectedRowVersion): void
    {
        $stmt = $db->prepare('SELECT * FROM ce_control_library WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $controlId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new CmValidationException('Control not found');
        }
        if ((int) ($row['is_historical'] ?? 0) === 1) {
            throw new CmValidationException('Historical Security Controls are immutable and cannot be modified or reactivated (DEC-CM01-03 Option C).');
        }

        $title = isset($data['title']) && trim((string) $data['title']) !== '' ? trim((string) $data['title']) : (string) $row['title'];
        $desc = array_key_exists('description', $data) ? $data['description'] : $row['description'];
        $obj = array_key_exists('control_objective', $data) ? $data['control_objective'] : $row['control_objective'];
        $domain = isset($data['domain']) && trim((string) $data['domain']) !== '' ? trim((string) $data['domain']) : (string) $row['domain'];
        $fw = isset($data['framework']) && trim((string) $data['framework']) !== '' ? trim((string) $data['framework']) : (string) $row['framework'];
        $owner = array_key_exists('owner_user_id', $data)
            ? (!empty($data['owner_user_id']) ? (int) $data['owner_user_id'] : null)
            : ($row['owner_user_id'] !== null ? (int) $row['owner_user_id'] : null);

        $upd = $db->prepare(
            'UPDATE ce_control_library
             SET title = :title, description = :desc, control_objective = :obj,
                 domain = :domain, framework = :fw, owner_user_id = :owner,
                 approval_status = "draft", created_by = :uid, approved_by = NULL, approved_at = NULL,
                 row_version = row_version + 1, updated_at = NOW()
             WHERE id = :id AND row_version = :rv'
        );
        $upd->execute([
            ':title' => substr($title, 0, 255),
            ':desc' => $desc,
            ':obj' => $obj,
            ':domain' => substr($domain, 0, 128),
            ':fw' => substr($fw, 0, 128),
            ':owner' => $owner,
            ':uid' => $actorUserId,
            ':id' => $controlId,
            ':rv' => $expectedRowVersion,
        ]);
        if ($upd->rowCount() === 0) {
            throw new CmConflictException('Optimistic lock conflict (409) on ce_control_library');
        }

        CmAuditService::record($db, 'CONTROL_CATALOG', $controlId, 'UPDATE_DRAFT', $actorUserId, [
            'title' => $row['title'],
            'approval_status' => $row['approval_status'],
            'version' => (int) $row['version'],
            'row_version' => (int) $row['row_version'],
        ], [
            'title' => $title,
            'approval_status' => 'draft',
            'version' => (int) $row['version'],
            'row_version' => $expectedRowVersion + 1,
        ]);
    }

    /**
     * GOV-CM-06 (CC-03): Approve control with strict Maker-Checker SoD (approver != created_by).
     */
    public static function approveControl(PDO $db, int $controlId, int $approverUserId, int $expectedRowVersion): void
    {
        $stmt = $db->prepare('SELECT * FROM ce_control_library WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $controlId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new CmValidationException('Control not found');
        }
        if ((int) ($row['is_historical'] ?? 0) === 1) {
            throw new CmValidationException('Historical Security Controls are immutable and cannot be modified or reactivated (DEC-CM01-03 Option C).');
        }
        if ((int) ($row['created_by'] ?? 0) === $approverUserId) {
            throw new CmAuthorizationException('Maker-Checker SoD violation: creator/editor cannot approve own control');
        }

        $upd = $db->prepare(
            'UPDATE ce_control_library
             SET approval_status = "approved", approved_by = :uid, approved_at = NOW(),
                 row_version = row_version + 1, updated_at = NOW()
             WHERE id = :id AND row_version = :rv'
        );
        $upd->execute([':uid' => $approverUserId, ':id' => $controlId, ':rv' => $expectedRowVersion]);
        if ($upd->rowCount() === 0) {
            throw new CmConflictException('Optimistic lock conflict (409) on ce_control_library');
        }

        CmAuditService::record($db, 'CONTROL_CATALOG', $controlId, 'APPROVE', $approverUserId, [
            'approval_status' => $row['approval_status'],
            'version' => (int) $row['version'],
            'row_version' => (int) $row['row_version'],
        ], [
            'approval_status' => 'approved',
            'approved_by' => $approverUserId,
            'version' => (int) $row['version'],
            'row_version' => $expectedRowVersion + 1,
        ]);
    }

    /**
     * GOV-CM-06 (CC-03): Increment Enterprise Control version (vN -> vN+1) into draft for Maker-Checker review.
     */
    public static function createNewControlVersion(PDO $db, int $controlId, array $data, int $actorUserId, int $expectedRowVersion): int
    {
        $stmt = $db->prepare('SELECT * FROM ce_control_library WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $controlId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new CmValidationException('Control not found');
        }
        if ((int) ($row['is_historical'] ?? 0) === 1) {
            throw new CmValidationException('Historical Security Controls are immutable and cannot be modified or reactivated (DEC-CM01-03 Option C).');
        }

        $oldVersion = (int) ($row['version'] ?? 1);
        $newVersion = $oldVersion + 1;
        $title = isset($data['title']) && trim((string) $data['title']) !== '' ? trim((string) $data['title']) : (string) $row['title'];
        $desc = array_key_exists('description', $data) ? $data['description'] : $row['description'];
        $obj = array_key_exists('control_objective', $data) ? $data['control_objective'] : $row['control_objective'];
        $eff = $data['effective_from'] ?? date('Y-m-d');

        $upd = $db->prepare(
            'UPDATE ce_control_library
             SET title = :title, description = :desc, control_objective = :obj,
                 version = :nver, effective_from = :eff, approval_status = "draft",
                 created_by = :uid, approved_by = NULL, approved_at = NULL,
                 row_version = row_version + 1, updated_at = NOW()
             WHERE id = :id AND row_version = :rv'
        );
        $upd->execute([
            ':title' => substr($title, 0, 255),
            ':desc' => $desc,
            ':obj' => $obj,
            ':nver' => $newVersion,
            ':eff' => $eff,
            ':uid' => $actorUserId,
            ':id' => $controlId,
            ':rv' => $expectedRowVersion,
        ]);
        if ($upd->rowCount() === 0) {
            throw new CmConflictException('Optimistic lock conflict (409) on ce_control_library');
        }

        CmAuditService::record($db, 'CONTROL_CATALOG', $controlId, 'NEW_VERSION', $actorUserId, [
            'version' => $oldVersion,
            'title' => $row['title'],
            'description' => $row['description'],
            'control_objective' => $row['control_objective'],
            'approval_status' => $row['approval_status'],
        ], [
            'version' => $newVersion,
            'title' => $title,
            'effective_from' => $eff,
            'approval_status' => 'draft',
            'row_version' => $expectedRowVersion + 1,
        ]);

        return $newVersion;
    }

    /**
     * GOV-CM-06 (CC-03): Soft-deprecate a control without losing historical references.
     */
    public static function deprecateControl(PDO $db, int $controlId, int $actorUserId, int $expectedRowVersion): void
    {
        $stmt = $db->prepare('SELECT * FROM ce_control_library WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $controlId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new CmValidationException('Control not found');
        }
        if ((int) ($row['is_historical'] ?? 0) === 1) {
            throw new CmValidationException('Historical Security Controls are immutable and cannot be modified or reactivated (DEC-CM01-03 Option C).');
        }

        $startedTx = !$db->inTransaction();
        if ($startedTx) {
            $db->beginTransaction();
        }
        try {
            $upd = $db->prepare(
                'UPDATE ce_control_library
                 SET approval_status = "deprecated", status = "inactive",
                     row_version = row_version + 1, updated_at = NOW()
                 WHERE id = :id AND row_version = :rv'
            );
            $upd->execute([':id' => $controlId, ':rv' => $expectedRowVersion]);
            if ($upd->rowCount() === 0) {
                throw new CmConflictException('Optimistic lock conflict (409) on ce_control_library');
            }

            // DEC-R3-03: Expire active Family memberships & active Measure mappings on deprecation (preserving history)
            $expiredFamilies = 0;
            try {
                $expFam = $db->prepare(
                    "UPDATE cm_control_family_map
                     SET membership_status = 'REMOVED', removed_by = :actor, removed_at = NOW(),
                         removal_reason = 'Enterprise Control deprecated (DEC-R3-03)'
                     WHERE enterprise_control_id = :cid AND membership_status = 'ACTIVE'"
                );
                $expFam->execute([':actor' => $actorUserId, ':cid' => $controlId]);
                $expiredFamilies = $expFam->rowCount();
            } catch (\Throwable $e) {
                // Family schema optional in minimal environments
            }

            $expiredMeasures = 0;
            try {
                $expMsr = $db->prepare(
                    "UPDATE cm_control_measure_map
                     SET effective_to = CURDATE()
                     WHERE library_control_id = :cid AND (effective_to IS NULL OR effective_to > CURDATE())"
                );
                $expMsr->execute([':cid' => $controlId]);
                $expiredMeasures = $expMsr->rowCount();
            } catch (\Throwable $e) {
                // Measure map optional in minimal environments
            }

            CmAuditService::record($db, 'CONTROL_CATALOG', $controlId, 'DEPRECATE', $actorUserId, [
                'approval_status' => $row['approval_status'],
                'status' => $row['status'],
                'row_version' => (int) $row['row_version'],
            ], [
                'approval_status' => 'deprecated',
                'status' => 'inactive',
                'row_version' => $expectedRowVersion + 1,
                'expired_family_memberships' => $expiredFamilies,
                'expired_measure_mappings' => $expiredMeasures,
            ]);

            if ($startedTx) {
                $db->commit();
            }
        } catch (\Throwable $e) {
            if ($startedTx && $db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Controlled reactivation of a deprecated Enterprise Control with optimistic lock & audit trail.
     */
    public static function reactivateControl(
        PDO $db,
        int $controlId,
        int $actorUserId,
        int $expectedRowVersion,
        string $reason = ''
    ): void {
        $stmt = $db->prepare('SELECT * FROM ce_control_library WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $controlId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new CmValidationException('Control not found');
        }
        if ((int) ($row['is_historical'] ?? 0) === 1) {
            throw new CmValidationException('Historical Security Controls are immutable and cannot be modified or reactivated (DEC-CM01-03 Option C).');
        }
        if ((string) ($row['approval_status'] ?? '') !== 'deprecated' && (string) ($row['status'] ?? '') !== 'inactive') {
            throw new CmValidationException('Only deprecated or inactive controls can be reactivated');
        }

        $upd = $db->prepare(
            'UPDATE ce_control_library
             SET approval_status = "approved", status = "active",
                 approved_by = :approver, approved_at = NOW(),
                 row_version = row_version + 1, updated_at = NOW()
             WHERE id = :id AND row_version = :rv'
        );
        $upd->execute([
            ':approver' => $actorUserId,
            ':id' => $controlId,
            ':rv' => $expectedRowVersion,
        ]);
        if ($upd->rowCount() === 0) {
            throw new CmConflictException('Optimistic lock conflict (409) on ce_control_library');
        }

        CmAuditService::record($db, 'CONTROL_CATALOG', $controlId, 'REACTIVATE', $actorUserId, [
            'approval_status' => $row['approval_status'],
            'status' => $row['status'],
            'row_version' => (int) $row['row_version'],
        ], [
            'approval_status' => 'approved',
            'status' => 'active',
            'row_version' => $expectedRowVersion + 1,
            'reason' => trim($reason) !== '' ? mb_substr(trim($reason), 0, 500) : null,
        ]);
    }

    public static function createMeasure(PDO $db, array $data, int $actorUserId): int
    {
        $code = trim((string) ($data['measure_code'] ?? ''));
        $name = trim((string) ($data['measure_name'] ?? ''));
        if ($name === '') {
            throw new CmValidationException('measure_name is required');
        }

        $dupNameStmt = $db->prepare('SELECT id, measure_code FROM cm_measure_catalog WHERE LOWER(TRIM(measure_name)) = LOWER(TRIM(:name)) LIMIT 1');
        $dupNameStmt->execute([':name' => $name]);
        $dupNameRow = $dupNameStmt->fetch(PDO::FETCH_ASSOC);
        if ($dupNameRow) {
            throw new CmValidationException(
                "Control Measure '{$name}' already exists in system ({$dupNameRow['measure_code']}, id=#{$dupNameRow['id']})."
            );
        }

        $ownTx = !$db->inTransaction();
        if ($ownTx) {
            $db->beginTransaction();
        }
        try {
            if ($code === '') {
                if (!CmCodeGeneratorService::hasSchema($db)) {
                    throw new CmValidationException('measure_code is required');
                }
                $code = CmCodeGeneratorService::nextMeasureCode($db, $actorUserId);
            }

            $stmt = $db->prepare(
                'INSERT INTO cm_measure_catalog
                    (measure_code, measure_name, description, measure_type, implementation_requirement,
                     expected_outcome, evidence_requirement, assessment_criteria, default_criticality,
                     version, effective_from, lifecycle_status, created_by)
                 VALUES
                    (:code, :name, :desc, :type, :impl_req, :exp_out, :ev_req, :criteria, :crit,
                     :ver, :eff, "draft", :uid)'
            );
            $stmt->execute([
                ':code' => $code,
                ':name' => $name,
                ':desc' => $data['description'] ?? null,
                ':type' => $data['measure_type'] ?? 'preventive',
                ':impl_req' => $data['implementation_requirement'] ?? null,
                ':exp_out' => $data['expected_outcome'] ?? null,
                ':ev_req' => $data['evidence_requirement'] ?? null,
                ':criteria' => $data['assessment_criteria'] ?? null,
                ':crit' => $data['default_criticality'] ?? 'normal',
                ':ver' => (int) ($data['version'] ?? 1),
                ':eff' => $data['effective_from'] ?? date('Y-m-d'),
                ':uid' => $actorUserId,
            ]);
            $id = (int) $db->lastInsertId();
            CmCodeGeneratorService::bindIssuedCodeEntity($db, $code, 'MEASURE', $id, null, $actorUserId);
            CmAuditService::record($db, 'MEASURE_CATALOG', $id, 'CREATE', $actorUserId, null, [
                'measure_code' => $code,
                'measure_name' => $name,
                'lifecycle_status' => 'draft',
            ]);
            if ($ownTx) {
                $db->commit();
            }
            return $id;
        } catch (\Throwable $e) {
            if ($ownTx && $db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
    }

    public static function approveMeasure(PDO $db, int $measureId, int $approverUserId, int $expectedRowVersion): void
    {
        $stmt = $db->prepare('SELECT * FROM cm_measure_catalog WHERE id = :id');
        $stmt->execute([':id' => $measureId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new CmValidationException('Measure not found');
        }
        if ((int) ($row['created_by'] ?? 0) === $approverUserId) {
            throw new CmAuthorizationException('Maker-Checker SoD violation: creator cannot approve own measure');
        }

        $upd = $db->prepare(
            'UPDATE cm_measure_catalog
             SET lifecycle_status = "approved", approved_by = :uid, approved_at = NOW(), row_version = row_version + 1
             WHERE id = :id AND row_version = :rv'
        );
        $upd->execute([':uid' => $approverUserId, ':id' => $measureId, ':rv' => $expectedRowVersion]);
        if ($upd->rowCount() === 0) {
            throw new CmConflictException('Optimistic lock conflict (409) on cm_measure_catalog');
        }

        CmAuditService::record($db, 'MEASURE_CATALOG', $measureId, 'APPROVE', $approverUserId, [
            'lifecycle_status' => $row['lifecycle_status'],
            'row_version' => (int) $row['row_version'],
        ], [
            'lifecycle_status' => 'approved',
            'approved_by' => $approverUserId,
            'row_version' => $expectedRowVersion + 1,
        ]);
    }

    public static function mapMeasureToControl(PDO $db, array $data, int $actorUserId): int
    {
        $weightL = (float) ($data['weight_l'] ?? 1.0);
        $weightI = (float) ($data['weight_i'] ?? 1.0);
        if ($weightL < 0.0 || $weightI < 0.0) {
            throw new CmValidationException('weight_l and weight_i must be >= 0');
        }

        $stmt = $db->prepare(
            'INSERT INTO cm_control_measure_map
                (library_control_id, measure_id, is_mandatory, criticality, weight_l, weight_i,
                 gate_cap_override_l, gate_cap_override_i, version, effective_from, effective_to, created_by)
             VALUES
                (:cid, :mid, :mand, :crit, :wl, :wi, :gl, :gi, :ver, :ef, :et, :uid)'
        );
        $stmt->execute([
            ':cid' => (int) $data['library_control_id'],
            ':mid' => (int) $data['measure_id'],
            ':mand' => !empty($data['is_mandatory']) ? 1 : 0,
            ':crit' => $data['criticality'] ?? 'normal',
            ':wl' => number_format($weightL, 4, '.', ''),
            ':wi' => number_format($weightI, 4, '.', ''),
            ':gl' => isset($data['gate_cap_override_l']) ? number_format((float) $data['gate_cap_override_l'], 4, '.', '') : null,
            ':gi' => isset($data['gate_cap_override_i']) ? number_format((float) $data['gate_cap_override_i'], 4, '.', '') : null,
            ':ver' => (int) ($data['version'] ?? 1),
            ':ef' => $data['effective_from'] ?? date('Y-m-d'),
            ':et' => $data['effective_to'] ?? null,
            ':uid' => $actorUserId,
        ]);
        $id = (int) $db->lastInsertId();
        CmAuditService::record($db, 'CONTROL_MEASURE_MAP', $id, 'CREATE', $actorUserId, null, [
            'library_control_id' => (int) $data['library_control_id'],
            'measure_id' => (int) $data['measure_id'],
            'weight_l' => $weightL,
            'weight_i' => $weightI,
            'criticality' => $data['criticality'] ?? 'normal',
        ]);
        return $id;
    }

    /**
     * List Control Measures (cm_measure_catalog) as candidates for importing into a Security Control.
     *
     * @return array{total:int,limit:int,offset:int,rows:array<int,array<string,mixed>>}
     */
    public static function listMeasureImportCandidates(PDO $db, int $uid, int $controlId, array $filters = []): array
    {
        if (class_exists(CmMeasureSourceService::class) && CmMeasureSourceService::hasSchema($db)) {
            return CmMeasureSourceService::listUnifiedMeasureCandidates($db, $uid, $controlId, $filters);
        }
        if (!CmScopeService::hasValidScope($db, $uid)) {
            throw new CmAuthorizationException('Scope violation: no valid RBAC scope assigned.');
        }
        if ($controlId <= 0) {
            throw new CmValidationException('Valid control_id is required.');
        }
        $chk = $db->prepare('SELECT id, status, approval_status FROM ce_control_library WHERE id = :id LIMIT 1');
        $chk->execute([':id' => $controlId]);
        $ctrlRow = $chk->fetch(PDO::FETCH_ASSOC);
        if (!$ctrlRow) {
            throw new CmValidationException('Security Control not found.');
        }

        $controlFamilies = [];
        if (CmControlFamilyService::hasSchema($db)) {
            $cfByEnt = CmControlFamilyService::getActiveFamiliesByEnterpriseControlIds($db, [$controlId]);
            $controlFamilies = $cfByEnt[$controlId] ?? [];
        }

        $where = ["mc.lifecycle_status = 'approved'"];
        $params = [];

        $q = trim((string) ($filters['q'] ?? ''));
        if ($q !== '') {
            $where[] = '(mc.measure_code LIKE :q OR mc.measure_name LIKE :q OR mc.description LIKE :q OR CAST(mc.id AS CHAR) = :q_exact)';
            $params[':q'] = '%' . $q . '%';
            $params[':q_exact'] = $q;
        }

        $mFilter = strtolower(trim((string) ($filters['membership_filter'] ?? 'not_in_control')));
        if ($mFilter === 'not_in_control') {
            $where[] = "NOT EXISTS (
                SELECT 1 FROM cm_control_measure_map cmm_t
                WHERE cmm_t.measure_id = mc.id
                  AND cmm_t.library_control_id = :target_cid
                  AND (cmm_t.effective_to IS NULL OR cmm_t.effective_to >= CURDATE())
            )";
            $params[':target_cid'] = $controlId;
        } elseif ($mFilter === 'unassigned') {
            $where[] = "NOT EXISTS (
                SELECT 1 FROM cm_control_measure_map cmm_any
                WHERE cmm_any.measure_id = mc.id
                  AND (cmm_any.effective_to IS NULL OR cmm_any.effective_to >= CURDATE())
            )";
        }

        $whereSql = implode(' AND ', $where);
        $limit = max(1, min(100, (int) ($filters['limit'] ?? 50)));
        $offset = max(0, (int) ($filters['offset'] ?? 0));

        $cntStmt = $db->prepare("SELECT COUNT(*) FROM cm_measure_catalog mc WHERE {$whereSql}");
        $cntStmt->execute($params);
        $total = (int) $cntStmt->fetchColumn();

        $stmt = $db->prepare(
            "SELECT mc.id, mc.measure_code, mc.measure_name, mc.measure_type,
                    mc.default_criticality, mc.lifecycle_status
             FROM cm_measure_catalog mc
             WHERE {$whereSql}
             ORDER BY mc.measure_code ASC, mc.id ASC
             LIMIT {$limit} OFFSET {$offset}"
        );
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $mIds = array_map(static fn(array $r): int => (int) $r['id'], $rows);
        $parentsByM = [];
        if ($mIds !== []) {
            $in = implode(',', $mIds);
            $pStmt = $db->query(
                "SELECT cmm.measure_id, cl.id AS control_pk, cl.control_id, cl.title
                 FROM cm_control_measure_map cmm
                 INNER JOIN ce_control_library cl ON cl.id = cmm.library_control_id
                 WHERE cmm.measure_id IN ({$in})
                   AND (cmm.effective_to IS NULL OR cmm.effective_to >= CURDATE())
                 ORDER BY cl.control_id ASC"
            );
            if ($pStmt) {
                foreach ($pStmt->fetchAll(PDO::FETCH_ASSOC) as $pr) {
                    $parentsByM[(int) $pr['measure_id']][] = [
                        'id' => (int) $pr['control_pk'],
                        'control_id' => (string) $pr['control_id'],
                        'title' => (string) $pr['title'],
                    ];
                }
            }
        }

        $legacyCntByM = [];
        if ($mIds !== [] && class_exists(CmLegacyMeasureMapService::class) && CmLegacyMeasureMapService::hasSchema($db)) {
            $in = implode(',', $mIds);
            $lStmt = $db->query(
                "SELECT measure_id, COUNT(*) AS cnt
                 FROM cm_legacy_control_measure_map
                 WHERE measure_id IN ({$in})
                   AND membership_status = 'ACTIVE'
                 GROUP BY measure_id"
            );
            if ($lStmt) {
                foreach ($lStmt->fetchAll(PDO::FETCH_ASSOC) as $lr) {
                    $legacyCntByM[(int) $lr['measure_id']] = (int) $lr['cnt'];
                }
            }
        }

        foreach ($rows as &$r) {
            $mid = (int) $r['id'];
            $parents = $parentsByM[$mid] ?? [];
            $inTarget = false;
            foreach ($parents as $p) {
                if ((int) $p['id'] === $controlId) {
                    $inTarget = true;
                    break;
                }
            }
            $r['in_target_control'] = $inTarget;
            $r['parent_controls'] = $parents;
            $r['legacy_parent_count'] = $legacyCntByM[$mid] ?? 0;
        }
        unset($r);

        return [
            'total' => $total,
            'limit' => $limit,
            'offset' => $offset,
            'control_families' => $controlFamilies,
            'rows' => $rows,
        ];
    }

    /**
     * Associate Control Measures (Catalog or eligible Legacy-sourced via cm_measure_source_map)
     * with a Security Control using versioned historical lifecycle (R4) and concurrency protection.
     *
     * @param int[] $measureIds
     * @return array{control_id:int,added:int[],reimported:int[],already_present:int[],materialized:int[]}
     */
    public static function importMeasuresToControl(
        PDO $db,
        int $controlId,
        array $measureIds,
        int $actorUserId,
        array $opts = []
    ): array {
        if (!CmScopeService::hasValidScope($db, $actorUserId)) {
            throw new CmAuthorizationException('Scope violation: no valid RBAC scope assigned.');
        }
        if ($controlId <= 0) {
            throw new CmValidationException('Valid control_id is required.');
        }

        $cleanIds = array_values(array_unique(array_filter(array_map('intval', $measureIds), static fn(int $v): bool => $v > 0)));
        $rawLegacyIds = $opts['legacy_framework_control_ids'] ?? [];
        if (!is_array($rawLegacyIds)) {
            $rawLegacyIds = array_filter(explode(',', (string) $rawLegacyIds), static fn(string $v): bool => trim($v) !== '');
        }
        $cleanLegacyIds = array_values(array_unique(array_filter(array_map('intval', $rawLegacyIds), static fn(int $v): bool => $v > 0)));

        if ($cleanIds === [] && $cleanLegacyIds === []) {
            throw new CmValidationException('Select at least one eligible Control Measure to import.');
        }
        if ((count($cleanIds) + count($cleanLegacyIds)) > 100) {
            throw new CmValidationException('Maximum 100 Control Measures per import batch.');
        }

        $weightL = isset($opts['weight_l']) && $opts['weight_l'] !== '' ? (float) $opts['weight_l'] : 0.1000;
        $weightI = isset($opts['weight_i']) && $opts['weight_i'] !== '' ? (float) $opts['weight_i'] : 0.1000;
        if ($weightL < 0.0 || $weightI < 0.0) {
            throw new CmValidationException('weight_l and weight_i must be >= 0.');
        }
        $isMandatory = !isset($opts['is_mandatory']) || !empty($opts['is_mandatory']) ? 1 : 0;

        $hasEntityCol = CmControlFamilyService::hasEntityTypeColumn($db);
        $hasHistCol = CmControlFamilyService::hasHistoricalColumn($db);
        $hasProvenance = class_exists(CmMeasureSourceService::class) && CmMeasureSourceService::hasSchema($db);

        $startedTx = !$db->inTransaction();
        if ($startedTx) {
            $db->beginTransaction();
        }
        try {
            $extraCols = ($hasEntityCol ? ', control_entity_type' : '') . ($hasHistCol ? ', is_historical' : '');
            $cSql = "SELECT id, control_id, status, approval_status{$extraCols} FROM ce_control_library WHERE id = :id FOR UPDATE";
            $cStmt = $db->prepare($cSql);
            $cStmt->execute([':id' => $controlId]);
            $ctrl = $cStmt->fetch(PDO::FETCH_ASSOC);
            if (!$ctrl) {
                throw new CmValidationException('Security Control not found.');
            }
            if ($hasEntityCol && (string) ($ctrl['control_entity_type'] ?? '') !== 'SECURITY_CONTROL') {
                throw new CmValidationException('Control Measures may only be imported into a SECURITY_CONTROL (Enterprise Controls are rejected).');
            }
            if ($hasHistCol && (int) ($ctrl['is_historical'] ?? 0) === 1) {
                throw new CmValidationException('Historical Security Controls cannot receive new Control Measure imports (DEC-CM01-03 Option C).');
            }
            if ((string) $ctrl['status'] === 'inactive' || (string) ($ctrl['approval_status'] ?? 'approved') === 'deprecated') {
                throw new CmValidationException('Cannot import measures into a deprecated/inactive Security Control.');
            }

            $familyId = isset($opts['family_id']) && is_numeric($opts['family_id']) ? (int) $opts['family_id'] : 0;
            if ($familyId > 0 && CmControlFamilyService::hasSchema($db)) {
                $fmStmt = $db->prepare(
                    "SELECT 1
                     FROM cm_control_family_map cfm
                     INNER JOIN cm_control_families cf ON cf.id = cfm.family_id
                     WHERE cfm.family_id = :fid
                       AND cfm.enterprise_control_id = :cid
                       AND cfm.membership_status = 'ACTIVE'
                       AND cf.lifecycle_status = 'active'
                     LIMIT 1"
                );
                $fmStmt->execute([':fid' => $familyId, ':cid' => $controlId]);
                if (!$fmStmt->fetchColumn()) {
                    throw new CmValidationException('Security Control does not have active membership in the specified Control Family.');
                }
            }

            $opId = CmAuditService::uuidV4();
            $materialized = [];
            $sourceMetaByMeasure = [];

            // 1. Resolve & bind eligible Legacy Control sources on-demand (Option A + Option B + DEC-ARCH-03)
            if ($cleanLegacyIds !== []) {
                if (!$hasProvenance) {
                    throw new CmValidationException('Measure provenance schema (Migration 147) is not initialized.');
                }
                sort($cleanLegacyIds, SORT_NUMERIC);
                foreach ($cleanLegacyIds as $fcId) {
                    $bound = CmMeasureSourceService::resolveOrBindLegacyMeasure($db, $fcId, $actorUserId, $opId);
                    $mid = (int) $bound['measure_id'];
                    $cleanIds[] = $mid;
                    if ($bound['newly_materialized']) {
                        $materialized[] = $mid;
                    }
                    $sourceMetaByMeasure[$mid] = [
                        'source_origin' => 'LEGACY_CONTROL',
                        'source_framework_control_id' => (int) $bound['canonical_framework_control_id'],
                    ];
                }
            }

            $cleanIds = array_values(array_unique($cleanIds));
            sort($cleanIds, SORT_NUMERIC);

            // 2. Validate every resolved measure_id in cm_measure_catalog
            $in = implode(',', $cleanIds);
            $mSql = $hasProvenance
                ? "SELECT id, measure_code, default_criticality, lifecycle_status, source_origin FROM cm_measure_catalog WHERE id IN ({$in})"
                : "SELECT id, measure_code, default_criticality, lifecycle_status FROM cm_measure_catalog WHERE id IN ({$in})";
            $mStmt = $db->query($mSql);
            $foundMeasures = [];
            $ineligibleMeasures = [];
            if ($mStmt) {
                foreach ($mStmt->fetchAll(PDO::FETCH_ASSOC) as $mr) {
                    $mid = (int) $mr['id'];
                    $foundMeasures[$mid] = $mr;
                    $origin = $hasProvenance ? (string) ($mr['source_origin'] ?? 'CATALOG') : 'CATALOG';
                    if ((string) ($mr['lifecycle_status'] ?? '') !== 'approved') {
                        $ineligibleMeasures[] = (string) $mr['measure_code'] . ' (' . (string) ($mr['lifecycle_status'] ?? 'unknown') . ')';
                    } elseif ($origin === 'LEGACY_CONTROL' && !isset($sourceMetaByMeasure[$mid])) {
                        $prov = CmMeasureSourceService::assertBoundLegacyMeasureEligible($db, $mid);
                        $sourceMetaByMeasure[$mid] = [
                            'source_origin' => 'LEGACY_CONTROL',
                            'source_framework_control_id' => (int) $prov['source_framework_control_id'],
                        ];
                    } elseif (!isset($sourceMetaByMeasure[$mid])) {
                        $sourceMetaByMeasure[$mid] = [
                            'source_origin' => 'CATALOG',
                            'source_framework_control_id' => null,
                        ];
                    }
                }
            }
            $missing = array_values(array_diff($cleanIds, array_keys($foundMeasures)));
            if ($missing !== []) {
                throw new CmValidationException('Invalid Control Measure ID(s): ' . implode(', ', $missing));
            }
            if ($ineligibleMeasures !== []) {
                throw new CmValidationException('Only approved Control Measures may be imported into a Security Control. Ineligible: ' . implode(', ', $ineligibleMeasures));
            }

            $exStmt = $db->prepare(
                "SELECT measure_id FROM cm_control_measure_map
                 WHERE library_control_id = :cid AND membership_status = 'ACTIVE'
                 FOR UPDATE"
            );
            $exStmt->execute([':cid' => $controlId]);
            $existingMap = array_flip(array_map('intval', $exStmt->fetchAll(PDO::FETCH_COLUMN)));

            $verStmt = $db->prepare(
                'SELECT COALESCE(MAX(version), 0) AS max_ver, MAX(id) AS prev_id
                 FROM cm_control_measure_map
                 WHERE library_control_id = :cid AND measure_id = :mid
                 FOR UPDATE'
            );

            $ordStmt = $db->prepare('SELECT COALESCE(MAX(display_order), 0) FROM cm_control_measure_map WHERE library_control_id = :cid');
            $ordStmt->execute([':cid' => $controlId]);
            $nextOrder = (int) $ordStmt->fetchColumn();

            $insStmt = $db->prepare(
                "INSERT INTO cm_control_measure_map
                    (library_control_id, measure_id, is_mandatory, display_order, criticality, weight_l, weight_i,
                     version, membership_status, effective_from, effective_to, created_by, row_version)
                 VALUES
                    (:cid, :mid, :mand, :ord, :crit, :wl, :wi,
                     :ver, 'ACTIVE', CURDATE(), NULL, :uid, 1)"
            );

            $added = [];
            $reimported = [];
            $alreadyPresent = [];
            foreach ($cleanIds as $mid) {
                if (isset($existingMap[$mid])) {
                    $alreadyPresent[] = $mid;
                    continue;
                }
                $verStmt->execute([':cid' => $controlId, ':mid' => $mid]);
                $verRow = $verStmt->fetch(PDO::FETCH_ASSOC);
                $prevVer = (int) ($verRow['max_ver'] ?? 0);
                $prevId = !empty($verRow['prev_id']) ? (int) $verRow['prev_id'] : null;
                $nextVer = $prevVer + 1;

                $nextOrder++;
                $crit = !empty($opts['criticality'])
                    ? (string) $opts['criticality']
                    : (string) ($foundMeasures[$mid]['default_criticality'] ?? 'normal');
                if (!in_array($crit, ['normal', 'high', 'critical'], true)) {
                    $crit = 'normal';
                }

                try {
                    $insStmt->execute([
                        ':cid' => $controlId,
                        ':mid' => $mid,
                        ':mand' => $isMandatory,
                        ':ord' => $nextOrder,
                        ':crit' => $crit,
                        ':wl' => number_format($weightL, 4, '.', ''),
                        ':wi' => number_format($weightI, 4, '.', ''),
                        ':ver' => $nextVer,
                        ':uid' => $actorUserId,
                    ]);
                } catch (\PDOException $e) {
                    if ((string) $e->getCode() === '23000') {
                        // Concurrent duplicate active_pair_key -> idempotent skip
                        $alreadyPresent[] = $mid;
                        continue;
                    }
                    throw $e;
                }

                $mapId = (int) $db->lastInsertId();
                $added[] = $mid;
                if ($nextVer > 1) {
                    $reimported[] = $mid;
                }
                $sMeta = $sourceMetaByMeasure[$mid] ?? ['source_origin' => 'CATALOG', 'source_framework_control_id' => null];
                $beforePayload = $nextVer > 1
                    ? ['previous_version' => $prevVer, 'previous_map_id' => $prevId, 'membership_status' => 'REMOVED']
                    : null;
                CmAuditService::record(
                    $db,
                    'CONTROL_MEASURE_MAP',
                    $mapId,
                    $nextVer > 1 ? 'REIMPORT_MEASURE' : 'IMPORT_MEASURE',
                    $actorUserId,
                    $beforePayload,
                    [
                        'library_control_id' => $controlId,
                        'control_code' => $ctrl['control_id'],
                        'measure_id' => $mid,
                        'measure_code' => $foundMeasures[$mid]['measure_code'],
                        'source_origin' => $sMeta['source_origin'],
                        'source_framework_control_id' => $sMeta['source_framework_control_id'],
                        'version' => $nextVer,
                        'membership_status' => 'ACTIVE',
                        'display_order' => $nextOrder,
                        'criticality' => $crit,
                    ],
                    $opId
                );
            }

            if ($startedTx) {
                $db->commit();
            }
            return [
                'control_id' => $controlId,
                'added' => $added,
                'reimported' => $reimported,
                'already_present' => $alreadyPresent,
                'materialized' => $materialized,
            ];
        } catch (\Throwable $e) {
            if ($startedTx && $db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Soft-detach Control Measures from a Security Control by transitioning membership_status = 'REMOVED'
     * and recording effective_to = CURDATE(), removed_by, removed_at, removal_reason.
     * Never physically deletes rows; preserves cm_measure_catalog and historical cm_implementation_measures.
     *
     * @param int[] $measureIds
     */
    public static function removeMeasuresFromControl(
        PDO $db,
        int $controlId,
        array $measureIds,
        int $actorUserId,
        string $reason = ''
    ): int {
        if (!CmScopeService::hasValidScope($db, $actorUserId)) {
            throw new CmAuthorizationException('Scope violation: no valid RBAC scope assigned.');
        }
        $cleanIds = array_values(array_unique(array_filter(array_map('intval', $measureIds), static fn(int $v): bool => $v > 0)));
        if ($controlId <= 0 || $cleanIds === []) {
            throw new CmValidationException('Valid control_id and measure_ids are required.');
        }
        sort($cleanIds, SORT_NUMERIC);
        $reasonVal = trim($reason) !== '' ? mb_substr(trim($reason), 0, 500) : null;
        $hasProvenance = class_exists(CmMeasureSourceService::class) && CmMeasureSourceService::hasSchema($db);

        $startedTx = !$db->inTransaction();
        if ($startedTx) {
            $db->beginTransaction();
        }
        try {
            $opId = CmAuditService::uuidV4();
            $removed = 0;
            $findSql = $hasProvenance
                ? "SELECT cmm.id, cmm.measure_id, cmm.version, cmm.effective_from,
                          mc.measure_code, mc.source_origin, msm.source_framework_control_id
                   FROM cm_control_measure_map cmm
                   INNER JOIN cm_measure_catalog mc ON mc.id = cmm.measure_id
                   LEFT JOIN cm_measure_source_map msm ON msm.measure_id = cmm.measure_id
                   WHERE cmm.library_control_id = :cid AND cmm.measure_id = :mid
                     AND cmm.membership_status = 'ACTIVE'
                   FOR UPDATE"
                : "SELECT cmm.id, cmm.measure_id, cmm.version, cmm.effective_from,
                          mc.measure_code, 'CATALOG' AS source_origin, NULL AS source_framework_control_id
                   FROM cm_control_measure_map cmm
                   INNER JOIN cm_measure_catalog mc ON mc.id = cmm.measure_id
                   WHERE cmm.library_control_id = :cid AND cmm.measure_id = :mid
                     AND cmm.membership_status = 'ACTIVE'
                   FOR UPDATE";
            $findStmt = $db->prepare($findSql);
            $updStmt = $db->prepare(
                "UPDATE cm_control_measure_map
                 SET membership_status = 'REMOVED',
                     effective_to = CURDATE(),
                     removed_by = :uid,
                     removed_at = NOW(),
                     removal_reason = :reason,
                     row_version = row_version + 1
                 WHERE id = :id AND membership_status = 'ACTIVE'"
            );
            foreach ($cleanIds as $mid) {
                $findStmt->execute([':cid' => $controlId, ':mid' => $mid]);
                $rows = $findStmt->fetchAll(PDO::FETCH_ASSOC);
                foreach ($rows as $row) {
                    $updStmt->execute([
                        ':uid' => $actorUserId,
                        ':reason' => $reasonVal,
                        ':id' => (int) $row['id'],
                    ]);
                    $removed++;
                    CmAuditService::record($db, 'CONTROL_MEASURE_MAP', (int) $row['id'], 'REMOVE_MEASURE', $actorUserId, [
                        'library_control_id' => $controlId,
                        'measure_id' => $mid,
                        'measure_code' => $row['measure_code'],
                        'version' => (int) $row['version'],
                        'membership_status' => 'ACTIVE',
                        'effective_from' => $row['effective_from'],
                        'source_origin' => $row['source_origin'],
                        'source_framework_control_id' => $row['source_framework_control_id'] !== null ? (int) $row['source_framework_control_id'] : null,
                    ], [
                        'library_control_id' => $controlId,
                        'measure_id' => $mid,
                        'measure_code' => $row['measure_code'],
                        'version' => (int) $row['version'],
                        'membership_status' => 'REMOVED',
                        'effective_to' => date('Y-m-d'),
                        'removed_by' => $actorUserId,
                        'removal_reason' => $reasonVal,
                        'source_origin' => $row['source_origin'],
                        'source_framework_control_id' => $row['source_framework_control_id'] !== null ? (int) $row['source_framework_control_id'] : null,
                    ], $opId);
                }
            }
            if ($startedTx) {
                $db->commit();
            }
            return $removed;
        } catch (\Throwable $e) {
            if ($startedTx && $db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Fail-closed soft-delete (deprecate) of Security Controls.
     * Blocks if active Implementations or active Risk-Control Mappings depend on the control.
     *
     * @param int[] $controlIds
     * @return array{deleted:int[],blocked:array<int,string>}
     */
    public static function deleteSecurityControls(
        PDO $db,
        array $controlIds,
        int $actorUserId,
        string $reason = ''
    ): array {
        if (!CmScopeService::hasValidScope($db, $actorUserId)) {
            throw new CmAuthorizationException('Scope violation: no valid RBAC scope assigned.');
        }
        $cleanIds = array_values(array_unique(array_filter(array_map('intval', $controlIds), static fn(int $v): bool => $v > 0)));
        if ($cleanIds === []) {
            throw new CmValidationException('Select at least one Security Control to delete.');
        }

        $startedTx = !$db->inTransaction();
        if ($startedTx) {
            $db->beginTransaction();
        }
        try {
            $hasEntityCol = CmControlFamilyService::hasEntityTypeColumn($db);
            $hasHistCol = CmControlFamilyService::hasHistoricalColumn($db);
            $extraCols = ($hasEntityCol ? ', control_entity_type' : '') . ($hasHistCol ? ', is_historical' : '');
            $in = implode(',', $cleanIds);
            $cStmt = $db->query("SELECT id, control_id, title, status, approval_status, row_version{$extraCols} FROM ce_control_library WHERE id IN ({$in}) FOR UPDATE");
            $found = [];
            if ($cStmt) {
                foreach ($cStmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                    $found[(int) $r['id']] = $r;
                }
            }

            $blocked = [];
            $implChk = $db->prepare("SELECT COUNT(*) FROM cm_control_implementations WHERE library_control_id = :cid AND COALESCE(status, 'active') <> 'retired'");
            $riskChk = $db->prepare("SELECT COUNT(*) FROM cm_risk_control_mappings WHERE library_control_id = :cid AND COALESCE(workflow_status, 'active') <> 'retired'");
            foreach ($cleanIds as $cid) {
                if (!isset($found[$cid])) {
                    $blocked[$cid] = "Control #{$cid} not found";
                    continue;
                }
                if ($hasEntityCol && (string) ($found[$cid]['control_entity_type'] ?? '') !== 'SECURITY_CONTROL') {
                    $blocked[$cid] = "{$found[$cid]['control_id']} is not a SECURITY_CONTROL (DEC-CM01-04)";
                    continue;
                }
                if ($hasHistCol && (int) ($found[$cid]['is_historical'] ?? 0) === 1) {
                    $blocked[$cid] = "{$found[$cid]['control_id']} is a protected historical Security Control (DEC-CM01-03 Option C)";
                    continue;
                }
                $implChk->execute([':cid' => $cid]);
                $ic = (int) $implChk->fetchColumn();
                $riskChk->execute([':cid' => $cid]);
                $rc = (int) $riskChk->fetchColumn();
                if ($ic > 0 || $rc > 0) {
                    $blocked[$cid] = "{$found[$cid]['control_id']} has active dependencies ({$ic} implementation(s), {$rc} risk mapping(s))";
                }
            }
            if ($blocked !== []) {
                throw new CmValidationException('Cannot delete Security Control(s) with active dependencies: ' . implode('; ', array_values($blocked)));
            }

            $opId = CmAuditService::uuidV4();
            $updCtrl = $db->prepare(
                'UPDATE ce_control_library
                 SET approval_status = "deprecated", status = "inactive",
                     row_version = row_version + 1, updated_at = NOW()
                 WHERE id = :id'
            );
            $updFam = $db->prepare(
                "UPDATE cm_control_family_map
                 SET membership_status = 'REMOVED', removed_by = :uid, removed_at = NOW(), removal_reason = :reason
                 WHERE enterprise_control_id = :cid AND membership_status = 'ACTIVE'"
            );
            $reasonVal = trim($reason) !== '' ? mb_substr(trim($reason), 0, 500) : 'Deprecated via Security Control Management';

            $deleted = [];
            foreach ($cleanIds as $cid) {
                $row = $found[$cid];
                $updCtrl->execute([':id' => $cid]);
                $updFam->execute([':uid' => $actorUserId, ':reason' => $reasonVal, ':cid' => $cid]);
                $deleted[] = $cid;
                CmAuditService::record($db, 'CONTROL_CATALOG', $cid, 'DEPRECATE', $actorUserId, [
                    'control_id' => $row['control_id'],
                    'status' => $row['status'],
                    'approval_status' => $row['approval_status'],
                ], [
                    'control_id' => $row['control_id'],
                    'status' => 'inactive',
                    'approval_status' => 'deprecated',
                    'reason' => $reasonVal,
                ], $opId);
            }

            if ($startedTx) {
                $db->commit();
            }
            return ['deleted' => $deleted, 'blocked' => []];
        } catch (\Throwable $e) {
            if ($startedTx && $db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
    }

    /**
     * CASE-02: Bulk-import operational Security Controls (ce_control_library drafts with explicit
     * control_entity_type = 'SECURITY_CONTROL', mandatory DEC-02A Primary Team Owner, and optional
     * global auto-generated SC-XXXXXX codes) and optionally link eligible controls to an active Family.
     *
     * @param array<int, array<string, mixed>> $items
     * @return array{created:array<int,array{id:int,control_id:string}>,skipped_existing:string[]}
     */
    public static function bulkImportSecurityControls(
        PDO $db,
        array $items,
        int $actorUserId,
        int $familyId = 0,
        int $defaultPrimaryTeamId = 0
    ): array {
        if (!CmScopeService::hasValidScope($db, $actorUserId)) {
            throw new CmAuthorizationException('Scope violation: no valid RBAC scope assigned.');
        }
        if ($items === []) {
            throw new CmValidationException('Provide at least one Security Control to import.');
        }
        if (count($items) > 500) {
            throw new CmValidationException('Maximum 500 Security Controls per import batch.');
        }

        $hasEntityCol = CmControlFamilyService::hasEntityTypeColumn($db);
        $hasHistCol = CmControlFamilyService::hasHistoricalColumn($db);
        $extraCols = ($hasEntityCol ? ', control_entity_type' : '') . ($hasHistCol ? ', is_historical' : '');

        $startedTx = !$db->inTransaction();
        if ($startedTx) {
            $db->beginTransaction();
        }
        try {
            $created = [];
            $skipped = [];
            $toLinkIds = [];
            $dupStmt = $db->prepare("SELECT id, status, approval_status{$extraCols} FROM ce_control_library WHERE control_id = :code LIMIT 1");
            $codeFetch = $db->prepare('SELECT control_id FROM ce_control_library WHERE id = :id LIMIT 1');

            $normalizeTeamKey = static function (string $name): string {
                $s = preg_replace('/\s+/u', ' ', trim($name)) ?? trim($name);
                if (class_exists('\Normalizer')) {
                    $norm = \Normalizer::normalize($s, \Normalizer::FORM_C);
                    if (is_string($norm)) {
                        $s = $norm;
                    }
                }
                $s = mb_strtolower($s, 'UTF-8');
                // Normalize Vietnamese old/new tone placement variants (e.g. hoá vs hóa, uỷ vs ủy)
                return strtr($s, [
                    'oà' => 'òa', 'oá' => 'óa', 'oả' => 'ỏa', 'oã' => 'õa', 'oạ' => 'ọa',
                    'oè' => 'òe', 'oé' => 'óe', 'oẻ' => 'ỏe', 'oẽ' => 'õe', 'oẹ' => 'ọe',
                    'uỳ' => 'ùy', 'uý' => 'úy', 'uỷ' => 'ủy', 'uỹ' => 'ũy', 'uỵ' => 'ụy',
                ]);
            };

            $teamById = [];
            $teamByPrefix = [];
            $teamByName = [];
            $teamRows = $db->query('SELECT value AS id, name, prefix FROM team')->fetchAll(PDO::FETCH_ASSOC);
            foreach ($teamRows as $tr) {
                $tid = (int) ($tr['id'] ?? 0);
                $tname = trim((string) ($tr['name'] ?? ''));
                $tprefix = $tr['prefix'] !== null ? strtoupper(trim((string) $tr['prefix'])) : '';
                if ($tid > 0) {
                    $teamById[$tid] = $tid;
                    if ($tprefix !== '') {
                        $teamByPrefix[$tprefix] = $tid;
                    }
                    if ($tname !== '') {
                        $teamByName[$normalizeTeamKey($tname)] = $tid;
                    }
                }
            }

            foreach ($items as $item) {
                $code = trim((string) ($item['control_id'] ?? ''));
                $title = trim((string) ($item['title'] ?? ''));
                if ($title === '') {
                    continue;
                }
                if ($code !== '') {
                    $dupStmt->execute([':code' => $code]);
                    $exRow = $dupStmt->fetch(PDO::FETCH_ASSOC);
                    if ($exRow) {
                        $skipped[] = $code;
                        $exId = (int) $exRow['id'];
                        $isValidSec = (!$hasEntityCol || (string) ($exRow['control_entity_type'] ?? '') === 'SECURITY_CONTROL')
                            && (!$hasHistCol || (int) ($exRow['is_historical'] ?? 0) === 0)
                            && (string) ($exRow['status'] ?? 'active') === 'active'
                            && (string) ($exRow['approval_status'] ?? 'approved') !== 'deprecated';
                        if ($familyId > 0 && $isValidSec) {
                            $toLinkIds[] = $exId;
                        }
                        continue;
                    }
                }
                $item['control_entity_type'] = 'SECURITY_CONTROL';
                if (empty($item['primary_team_id'])) {
                    $rawOwner = trim((string) ($item['team_prefix'] ?? $item['primary_team_owner'] ?? ''));
                    if ($rawOwner !== '') {
                        $upperOwner = strtoupper($rawOwner);
                        if (isset($teamByPrefix[$upperOwner])) {
                            $item['primary_team_id'] = $teamByPrefix[$upperOwner];
                        } elseif (ctype_digit($rawOwner) && isset($teamById[(int) $rawOwner])) {
                            $item['primary_team_id'] = (int) $rawOwner;
                        } else {
                            $normOwner = $normalizeTeamKey($rawOwner);
                            if (isset($teamByName[$normOwner])) {
                                $item['primary_team_id'] = $teamByName[$normOwner];
                            } else {
                                throw new CmValidationException('Primary Team Owner not found: ' . $rawOwner);
                            }
                        }
                    } elseif ($defaultPrimaryTeamId > 0) {
                        $item['primary_team_id'] = $defaultPrimaryTeamId;
                    }
                }
                $newId = self::createControl($db, $item, $actorUserId);
                $actualCode = $code;
                if ($actualCode === '') {
                    $codeFetch->execute([':id' => $newId]);
                    $actualCode = (string) ($codeFetch->fetchColumn() ?: ('SC-' . $newId));
                }
                $created[] = ['id' => $newId, 'control_id' => $actualCode];
                if ($familyId > 0) {
                    $toLinkIds[] = $newId;
                }
            }

            if ($familyId > 0 && $toLinkIds !== []) {
                CmControlFamilyService::importControlsToFamily($db, $familyId, $toLinkIds, $actorUserId);
            }

            if ($startedTx) {
                $db->commit();
            }
            return [
                'created' => $created,
                'skipped_existing' => $skipped,
            ];
        } catch (\Throwable $e) {
            if ($startedTx && $db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
    }
}
