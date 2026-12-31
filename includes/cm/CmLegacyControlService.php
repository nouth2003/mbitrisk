<?php
declare(strict_types=1);

namespace Cm;

use PDO;

require_once __DIR__ . '/CmAuditService.php';
require_once __DIR__ . '/CmScopeService.php';

/**
 * LEG-P2-05 & LEG-P2-06: Governed Legacy Control Registry & Maker-Checker M:N Mapping Service.
 * Strictly read-only on framework_controls; all governance state lives in cm_legacy_* + cm_audit_log.
 */
final class CmLegacyControlService
{
    public static function listRegistry(PDO $db, int $uid, array $filters = []): array
    {
        $scopeSql = CmScopeService::legacyControlWhereSql($db, $uid, 'lcr');
        $riskScopeSql = CmScopeService::riskWhereSql($db, $uid, 'r');

        $where = [$scopeSql];
        $params = [];

        $includeRetired = !empty($filters['include_retired']);
        if (!$includeRetired) {
            $where[] = "lcr.lifecycle_status <> 'RETIRED'";
        }

        $q = trim((string) ($filters['q'] ?? ''));
        if ($q !== '') {
            $where[] = '(fc.short_name LIKE :q OR lcr.source_reference LIKE :q OR CAST(lcr.framework_control_id AS CHAR) = :q_exact)';
            $params[':q'] = '%' . $q . '%';
            $params[':q_exact'] = $q;
        }

        $classification = strtoupper(trim((string) ($filters['classification'] ?? '')));
        if (in_array($classification, ['BUSINESS', 'PLACEHOLDER', 'TECHNICAL', 'UNKNOWN'], true)) {
            $where[] = 'lcr.classification = :cls';
            $params[':cls'] = $classification;
        }

        $lifecycle = strtoupper(trim((string) ($filters['lifecycle_status'] ?? '')));
        if (in_array($lifecycle, ['ACTIVE', 'ARCHIVED', 'REVIEW_REQUIRED', 'RETIRED'], true)) {
            $where[] = 'lcr.lifecycle_status = :lstat';
            $params[':lstat'] = $lifecycle;
        }

        $sourceType = strtoupper(trim((string) ($filters['source_type'] ?? '')));
        if (in_array($sourceType, ['IMPORTED', 'SYNTHETIC', 'MANUAL', 'OTHER'], true)) {
            $where[] = 'lcr.source_type = :stype';
            $params[':stype'] = $sourceType;
        }

        if (isset($filters['mapping_eligible']) && $filters['mapping_eligible'] !== '') {
            $where[] = 'lcr.mapping_eligible = :melig';
            $params[':melig'] = (int) $filters['mapping_eligible'] ? 1 : 0;
        }

        if (!empty($filters['only_duplicates'])) {
            $where[] = 'lcr.duplicate_group_key IN (
                SELECT duplicate_group_key FROM cm_legacy_control_registry
                WHERE duplicate_group_key IS NOT NULL AND lifecycle_status <> "RETIRED"
                GROUP BY duplicate_group_key HAVING COUNT(*) > 1
            )';
        }

        $whereSql = implode(' AND ', $where);
        $limit = max(1, min(200, (int) ($filters['limit'] ?? 25)));
        $offset = max(0, (int) ($filters['offset'] ?? 0));

        $cntStmt = $db->prepare(
            "SELECT COUNT(*)
             FROM cm_legacy_control_registry lcr
             INNER JOIN framework_controls fc ON fc.id = lcr.framework_control_id
             WHERE {$whereSql}"
        );
        $cntStmt->execute($params);
        $total = (int) $cntStmt->fetchColumn();

        $sql = "
            SELECT lcr.id AS registry_id, lcr.framework_control_id, fc.short_name,
                   lcr.source_type, lcr.source_reference, lcr.classification, lcr.lifecycle_status,
                   lcr.governance_status, lcr.mapping_eligible, lcr.scope_type, lcr.scope_id,
                   lcr.duplicate_group_key, lcr.source_created_at, lcr.row_version,
                   fc.control_status, fc.deleted, fc.ce_design_percent,
                   COALESCE(m_agg.approved_map_cnt, 0) AS approved_map_cnt,
                   COALESCE(m_agg.proposed_map_cnt, 0) AS proposed_map_cnt,
                   (SELECT COUNT(DISTINCT rce.risk_id)
                    FROM risk_control_effectiveness rce
                    INNER JOIN risks r ON r.id = rce.risk_id
                    WHERE rce.control_id = lcr.framework_control_id AND ({$riskScopeSql})) AS live_risk_cnt
            FROM cm_legacy_control_registry lcr
            INNER JOIN framework_controls fc ON fc.id = lcr.framework_control_id
            LEFT JOIN (
                SELECT legacy_registry_id,
                       SUM(mapping_status = 'APPROVED') AS approved_map_cnt,
                       SUM(mapping_status = 'PROPOSED') AS proposed_map_cnt
                FROM cm_legacy_enterprise_map
                GROUP BY legacy_registry_id
            ) m_agg ON m_agg.legacy_registry_id = lcr.id
            WHERE {$whereSql}
            ORDER BY lcr.mapping_eligible DESC, lcr.lifecycle_status ASC, lcr.framework_control_id DESC
            LIMIT {$limit} OFFSET {$offset}
        ";
        $stmt = $db->prepare($sql);
        $stmt->execute($params);

        return [
            'total' => $total,
            'limit' => $limit,
            'offset' => $offset,
            'rows' => $stmt->fetchAll(PDO::FETCH_ASSOC),
        ];
    }

    public static function getDetail(PDO $db, int $uid, int $frameworkControlId): array
    {
        if (!CmScopeService::canAccessLegacyControl($db, $uid, $frameworkControlId)) {
            throw new CmAuthorizationException('Scope violation: legacy control is outside your assigned scope or is protected.');
        }

        $stmt = $db->prepare(
            "SELECT lcr.*, fc.short_name, fc.long_name, fc.description, fc.control_owner,
                    fc.control_status, fc.deleted, fc.ce_design_percent, fc.de_l, fc.de_i,
                    fc.is_implicit, fc.definition_source, fc.control_origin, fc.migration_source
             FROM cm_legacy_control_registry lcr
             INNER JOIN framework_controls fc ON fc.id = lcr.framework_control_id
             WHERE lcr.framework_control_id = :fcid LIMIT 1"
        );
        $stmt->execute([':fcid' => $frameworkControlId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new CmValidationException('Legacy control not found in registry.');
        }

        $riskScopeSql = CmScopeService::riskWhereSql($db, $uid, 'r');
        $rStmt = $db->prepare(
            "SELECT rce.id AS rce_id, rce.risk_id, r.risk_code, r.subject, rce.status,
                    rce.ce_source, rce.effectiveness_likelihood, rce.effectiveness_impact,
                    rce.cm_risk_control_assessment_id
             FROM risk_control_effectiveness rce
             INNER JOIN risks r ON r.id = rce.risk_id
             WHERE rce.control_id = :fcid AND ({$riskScopeSql})
             ORDER BY rce.risk_id ASC, rce.status ASC"
        );
        $rStmt->execute([':fcid' => $frameworkControlId]);

        $mStmt = $db->prepare(
            "SELECT lem.*, cl.control_id AS enterprise_code, cl.title AS enterprise_title,
                    cl.framework AS enterprise_framework, cl.approval_status AS enterprise_approval_status
             FROM cm_legacy_enterprise_map lem
             INNER JOIN ce_control_library cl ON cl.id = lem.enterprise_control_id
             WHERE lem.legacy_registry_id = :regid
             ORDER BY lem.id DESC"
        );
        $mStmt->execute([':regid' => (int) $row['id']]);
        $mappings = $mStmt->fetchAll(PDO::FETCH_ASSOC);

        // Phase 4 (Evidence & OCE Assurance): Read-only Enterprise OCE & Critical Measure Gate summary
        // strictly filtered by CmScopeService::implementationWhereSql(). Never exposes attachment paths/URLs.
        if ($mappings !== []) {
            $implScopeSql = CmScopeService::implementationWhereSql($db, $uid, 'ci');
            $entIds = array_values(array_unique(array_map(
                static fn(array $m): int => (int) $m['enterprise_control_id'],
                $mappings
            )));
            $oceByEnt = self::loadScopedEnterpriseOceSummary($db, $entIds, $implScopeSql);
            foreach ($mappings as &$m) {
                $eid = (int) $m['enterprise_control_id'];
                $m['enterprise_oce_summary'] = $oceByEnt[$eid] ?? [
                    'implementation_count' => 0,
                    'latest_assessment_id' => null,
                    'latest_assessment_period' => null,
                    'latest_assessment_status' => 'none',
                    'latest_oce_l' => null,
                    'latest_oce_i' => null,
                    'gate_l' => null,
                    'gate_i' => null,
                    'gate_triggered' => false,
                    'valid_until' => null,
                    'is_expired' => false,
                    'evidence_count' => 0,
                ];
            }
            unset($m);
        }

        return [
            'registry' => $row,
            'live_risks' => $rStmt->fetchAll(PDO::FETCH_ASSOC),
            'enterprise_mappings' => $mappings,
        ];
    }

    /**
     * Phase 4: Read-only, scope-filtered Enterprise OCE & Gate summary per library_control_id.
     * Deliberately omits any attachment file names, paths, or download links (IDOR protection).
     *
     * @param int[] $enterpriseControlIds
     * @return array<int, array<string, mixed>>
     */
    private static function loadScopedEnterpriseOceSummary(
        PDO $db,
        array $enterpriseControlIds,
        string $implScopeSql
    ): array {
        if ($enterpriseControlIds === [] || $implScopeSql === '1=0') {
            return [];
        }
        $in = implode(',', array_map('intval', $enterpriseControlIds));
        $out = [];

        // 1. Scoped active implementation counts
        $cntStmt = $db->query(
            "SELECT ci.library_control_id, COUNT(*) AS impl_cnt
             FROM cm_control_implementations ci
             WHERE ci.library_control_id IN ({$in})
               AND ci.status = 'active'
               AND ({$implScopeSql})
             GROUP BY ci.library_control_id"
        );
        if ($cntStmt) {
            foreach ($cntStmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $eid = (int) $r['library_control_id'];
                $out[$eid] = [
                    'implementation_count' => (int) $r['impl_cnt'],
                    'latest_assessment_id' => null,
                    'latest_assessment_period' => null,
                    'latest_assessment_status' => 'none',
                    'latest_oce_l' => null,
                    'latest_oce_i' => null,
                    'gate_l' => null,
                    'gate_i' => null,
                    'gate_triggered' => false,
                    'valid_until' => null,
                    'is_expired' => false,
                    'evidence_count' => 0,
                ];
            }
        }

        if ($out === []) {
            return [];
        }

        // 2. Latest approved OCE & Gate status within scope
        $caStmt = $db->query(
            "SELECT ci.library_control_id, ca.id AS assessment_id, ca.assessment_period,
                    ca.workflow_status, ca.final_oce_l, ca.final_oce_i,
                    ca.gate_l, ca.gate_i, ca.valid_until, ca.approved_at
             FROM cm_control_assessments ca
             INNER JOIN cm_control_implementations ci ON ci.id = ca.implementation_id
             WHERE ci.library_control_id IN ({$in})
               AND ci.status = 'active'
               AND ca.workflow_status = 'approved'
               AND ({$implScopeSql})
             ORDER BY ca.approved_at DESC, ca.id DESC"
        );
        if ($caStmt) {
            $today = date('Y-m-d');
            foreach ($caStmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $eid = (int) $r['library_control_id'];
                if (!isset($out[$eid]) || $out[$eid]['latest_assessment_id'] !== null) {
                    continue;
                }
                $gateL = $r['gate_l'] !== null ? (float) $r['gate_l'] : null;
                $gateI = $r['gate_i'] !== null ? (float) $r['gate_i'] : null;
                $validUntil = $r['valid_until'] !== null ? (string) $r['valid_until'] : null;
                $out[$eid]['latest_assessment_id'] = (int) $r['assessment_id'];
                $out[$eid]['latest_assessment_period'] = (string) $r['assessment_period'];
                $out[$eid]['latest_assessment_status'] = (string) $r['workflow_status'];
                $out[$eid]['latest_oce_l'] = (float) $r['final_oce_l'];
                $out[$eid]['latest_oce_i'] = (float) $r['final_oce_i'];
                $out[$eid]['gate_l'] = $gateL;
                $out[$eid]['gate_i'] = $gateI;
                $out[$eid]['gate_triggered'] = ($gateL !== null || $gateI !== null);
                $out[$eid]['valid_until'] = $validUntil;
                $out[$eid]['is_expired'] = ($validUntil !== null && $validUntil < $today);
            }
        }

        // 3. Aggregate non-archived evidence count only (zero paths/URLs/names)
        $evStmt = $db->query(
            "SELECT ci.library_control_id, COUNT(DISTINCT ev.id) AS ev_cnt
             FROM cm_evidence_attachments ev
             INNER JOIN cm_measure_assessments ma
                 ON ev.entity_type = 'MEASURE_ASSESSMENT' AND ev.entity_id = ma.id
             INNER JOIN cm_implementation_measures im ON im.id = ma.implementation_measure_id
             INNER JOIN cm_control_implementations ci ON ci.id = im.implementation_id
             WHERE ci.library_control_id IN ({$in})
               AND ci.status = 'active'
               AND ev.is_archived = 0
               AND ({$implScopeSql})
             GROUP BY ci.library_control_id"
        );
        if ($evStmt) {
            foreach ($evStmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $eid = (int) $r['library_control_id'];
                if (isset($out[$eid])) {
                    $out[$eid]['evidence_count'] = (int) $r['ev_cnt'];
                }
            }
        }

        return $out;
    }

    public static function proposeMapping(
        PDO $db,
        int $legacyRegistryId,
        int $enterpriseControlId,
        string $mappingType,
        string $reason,
        int $makerUid,
        ?float $confidence = null
    ): int {
        $mappingType = strtoupper(trim($mappingType));
        if (!in_array($mappingType, ['EQUIVALENT', 'PARTIAL', 'RELATED', 'REPLACED_BY'], true)) {
            throw new CmValidationException('Invalid mapping_type.');
        }
        $reason = trim($reason);
        if ($reason === '') {
            throw new CmValidationException('mapping_reason is mandatory.');
        }
        if ($confidence !== null && ($confidence < 0.0 || $confidence > 1.0)) {
            throw new CmValidationException('mapping_confidence must be in [0, 1].');
        }

        $regStmt = $db->prepare('SELECT * FROM cm_legacy_control_registry WHERE id = :id LIMIT 1');
        $regStmt->execute([':id' => $legacyRegistryId]);
        $reg = $regStmt->fetch(PDO::FETCH_ASSOC);
        if (!$reg) {
            throw new CmValidationException('Legacy registry record not found.');
        }
        if (!CmScopeService::canAccessLegacyControl($db, $makerUid, (int) $reg['framework_control_id'])) {
            throw new CmAuthorizationException('Scope violation: cannot propose mapping outside your assigned scope.');
        }
        if ((int) $reg['mapping_eligible'] !== 1) {
            throw new CmValidationException('Synthetic/placeholder or retired legacy controls are not eligible for Enterprise Control mapping.');
        }

        $entStmt = $db->prepare('SELECT id, control_id, version, approval_status FROM ce_control_library WHERE id = :id LIMIT 1');
        $entStmt->execute([':id' => $enterpriseControlId]);
        $ent = $entStmt->fetch(PDO::FETCH_ASSOC);
        if (!$ent || (string) $ent['approval_status'] !== 'approved') {
            throw new CmValidationException('Target Enterprise Control must exist and have approval_status = approved.');
        }

        $ownTx = !$db->inTransaction();
        if ($ownTx) {
            $db->beginTransaction();
        }
        try {
            $verStmt = $db->prepare(
                'SELECT COALESCE(MAX(version), 0) + 1 FROM cm_legacy_enterprise_map
                 WHERE legacy_registry_id = :rid AND enterprise_control_id = :eid FOR UPDATE'
            );
            $verStmt->execute([':rid' => $legacyRegistryId, ':eid' => $enterpriseControlId]);
            $nextVer = (int) $verStmt->fetchColumn();

            $ins = $db->prepare(
                "INSERT INTO cm_legacy_enterprise_map
                    (legacy_registry_id, enterprise_control_id, enterprise_control_version,
                     mapping_type, mapping_status, mapping_confidence, mapping_reason,
                     maker_user_id, version, row_version)
                 VALUES
                    (:rid, :eid, :ever, :mtype, 'PROPOSED', :conf, :reason, :maker, :ver, 1)"
            );
            $ins->execute([
                ':rid' => $legacyRegistryId,
                ':eid' => $enterpriseControlId,
                ':ever' => (int) ($ent['version'] ?? 1),
                ':mtype' => $mappingType,
                ':conf' => $confidence !== null ? number_format($confidence, 4, '.', '') : null,
                ':reason' => $reason,
                ':maker' => $makerUid,
                ':ver' => $nextVer,
            ]);
            $mapId = (int) $db->lastInsertId();

            CmAuditService::record($db, 'LEGACY_ENTERPRISE_MAP', $mapId, 'PROPOSE', $makerUid, null, [
                'legacy_registry_id' => $legacyRegistryId,
                'framework_control_id' => (int) $reg['framework_control_id'],
                'enterprise_control_id' => $enterpriseControlId,
                'enterprise_code' => $ent['control_id'],
                'mapping_type' => $mappingType,
                'version' => $nextVer,
                'mapping_reason' => $reason,
            ]);

            if ($ownTx) {
                $db->commit();
            }
            return $mapId;
        } catch (\PDOException $e) {
            if ($ownTx && $db->inTransaction()) {
                $db->rollBack();
            }
            if ((int) ($e->errorInfo[1] ?? 0) === 1062) {
                throw new CmConflictException('An active or proposed mapping already exists for this Legacy–Enterprise control pair.');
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
     * REM-06 (AUD-F-006): Enforce server-derived GLOBAL scope + target legacy control access
     * on all mapping approval/rejection/revocation state transitions.
     */
    private static function assertCheckerMappingScope(PDO $db, int $checkerUid, int $legacyRegistryId): void
    {
        if ($checkerUid <= 0) {
            throw new CmAuthorizationException('Authentication required for mapping state transition.');
        }
        $scope = CmScopeService::resolveUserScope($db, $checkerUid);
        if (!$scope['has_scope'] || !$scope['is_global']) {
            throw new CmAuthorizationException('Scope violation: only authorized GLOBAL checkers may approve, reject, or revoke Enterprise Control mappings.');
        }
        $fcStmt = $db->prepare('SELECT framework_control_id FROM cm_legacy_control_registry WHERE id = :rid LIMIT 1');
        $fcStmt->execute([':rid' => $legacyRegistryId]);
        $fcId = (int) $fcStmt->fetchColumn();
        if ($fcId <= 0 || !CmScopeService::canAccessLegacyControl($db, $checkerUid, $fcId)) {
            throw new CmAuthorizationException('Scope violation: target legacy control is outside your authorized scope.');
        }
    }

    public static function approveMapping(PDO $db, int $mappingId, int $checkerUid, int $expectedRowVersion): void
    {
        $ownTx = !$db->inTransaction();
        if ($ownTx) {
            $db->beginTransaction();
        }
        try {
            $stmt = $db->prepare('SELECT * FROM cm_legacy_enterprise_map WHERE id = :id FOR UPDATE');
            $stmt->execute([':id' => $mappingId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                throw new CmValidationException('Legacy–Enterprise mapping not found.');
            }
            self::assertCheckerMappingScope($db, $checkerUid, (int) $row['legacy_registry_id']);
            if ((int) $row['row_version'] !== $expectedRowVersion) {
                throw new CmConflictException('Optimistic lock conflict (409) on cm_legacy_enterprise_map.');
            }
            if ((string) $row['mapping_status'] !== 'PROPOSED') {
                throw new CmValidationException('Only PROPOSED mappings can be approved.');
            }
            if ((int) $row['maker_user_id'] === $checkerUid) {
                throw new CmAuthorizationException('Maker–Checker SoD violation: maker cannot approve their own mapping proposal.');
            }

            $upd = $db->prepare(
                "UPDATE cm_legacy_enterprise_map
                 SET mapping_status = 'APPROVED', checker_user_id = :chk, approved_at = NOW(),
                     effective_from = COALESCE(effective_from, CURDATE()), row_version = row_version + 1
                 WHERE id = :id"
            );
            $upd->execute([':chk' => $checkerUid, ':id' => $mappingId]);

            $regUpd = $db->prepare(
                "UPDATE cm_legacy_control_registry
                 SET governance_status = 'APPROVED', updated_by = :chk, row_version = row_version + 1
                 WHERE id = :rid"
            );
            $regUpd->execute([':chk' => $checkerUid, ':rid' => (int) $row['legacy_registry_id']]);

            CmAuditService::record($db, 'LEGACY_ENTERPRISE_MAP', $mappingId, 'APPROVE', $checkerUid, [
                'mapping_status' => $row['mapping_status'],
                'row_version' => (int) $row['row_version'],
            ], [
                'mapping_status' => 'APPROVED',
                'checker_user_id' => $checkerUid,
                'row_version' => (int) $row['row_version'] + 1,
            ]);

            if ($ownTx) {
                $db->commit();
            }
        } catch (\Throwable $e) {
            if ($ownTx && $db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
    }

    public static function rejectMapping(PDO $db, int $mappingId, int $checkerUid, int $expectedRowVersion, string $reason = ''): void
    {
        $ownTx = !$db->inTransaction();
        if ($ownTx) {
            $db->beginTransaction();
        }
        try {
            $stmt = $db->prepare('SELECT * FROM cm_legacy_enterprise_map WHERE id = :id FOR UPDATE');
            $stmt->execute([':id' => $mappingId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                throw new CmValidationException('Legacy–Enterprise mapping not found.');
            }
            self::assertCheckerMappingScope($db, $checkerUid, (int) $row['legacy_registry_id']);
            if ((int) $row['row_version'] !== $expectedRowVersion) {
                throw new CmConflictException('Optimistic lock conflict (409) on cm_legacy_enterprise_map.');
            }
            if ((string) $row['mapping_status'] !== 'PROPOSED') {
                throw new CmValidationException('Only PROPOSED mappings can be rejected.');
            }
            if ((int) $row['maker_user_id'] === $checkerUid) {
                throw new CmAuthorizationException('Maker–Checker SoD violation: maker cannot reject as checker.');
            }

            $upd = $db->prepare(
                "UPDATE cm_legacy_enterprise_map
                 SET mapping_status = 'REJECTED', checker_user_id = :chk,
                     revocation_reason = :reason, row_version = row_version + 1
                 WHERE id = :id"
            );
            $upd->execute([':chk' => $checkerUid, ':reason' => trim($reason) !== '' ? trim($reason) : null, ':id' => $mappingId]);

            CmAuditService::record($db, 'LEGACY_ENTERPRISE_MAP', $mappingId, 'REJECT', $checkerUid, [
                'mapping_status' => $row['mapping_status'],
            ], [
                'mapping_status' => 'REJECTED',
                'reason' => trim($reason),
            ]);

            if ($ownTx) {
                $db->commit();
            }
        } catch (\Throwable $e) {
            if ($ownTx && $db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
    }

    public static function revokeMapping(PDO $db, int $mappingId, int $checkerUid, int $expectedRowVersion, string $reason): void
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw new CmValidationException('revocation_reason is mandatory when revoking a mapping.');
        }

        $ownTx = !$db->inTransaction();
        if ($ownTx) {
            $db->beginTransaction();
        }
        try {
            $stmt = $db->prepare('SELECT * FROM cm_legacy_enterprise_map WHERE id = :id FOR UPDATE');
            $stmt->execute([':id' => $mappingId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                throw new CmValidationException('Legacy–Enterprise mapping not found.');
            }
            self::assertCheckerMappingScope($db, $checkerUid, (int) $row['legacy_registry_id']);
            if ((int) $row['row_version'] !== $expectedRowVersion) {
                throw new CmConflictException('Optimistic lock conflict (409) on cm_legacy_enterprise_map.');
            }
            if ((string) $row['mapping_status'] !== 'APPROVED') {
                throw new CmValidationException('Only APPROVED mappings can be revoked.');
            }

            $upd = $db->prepare(
                "UPDATE cm_legacy_enterprise_map
                 SET mapping_status = 'REVOKED', revoked_by = :chk, revoked_at = NOW(),
                     revocation_reason = :reason, effective_to = CURDATE(), row_version = row_version + 1
                 WHERE id = :id"
            );
            $upd->execute([':chk' => $checkerUid, ':reason' => $reason, ':id' => $mappingId]);

            CmAuditService::record($db, 'LEGACY_ENTERPRISE_MAP', $mappingId, 'REVOKE', $checkerUid, [
                'mapping_status' => 'APPROVED',
            ], [
                'mapping_status' => 'REVOKED',
                'revocation_reason' => $reason,
            ]);

            if ($ownTx) {
                $db->commit();
            }
        } catch (\Throwable $e) {
            if ($ownTx && $db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
    }
}
