<?php
declare(strict_types=1);

namespace Cm;

use PDO;
use PDOException;

/**
 * MBIT-GOV-CM-UI-REALIGNMENT-R1: Direct Legacy Security Control <-> Control Measure M:N Mapping Service.
 *
 * Strictly manages associations in `cm_legacy_control_measure_map` linking:
 *   - Legacy Security Control (`framework_controls.id`, deleted=0, control_origin <> 'cm_bridge')
 *   - Approved Control Measure (`cm_measure_catalog.id`, lifecycle_status='approved')
 *
 * Mandatory Invariants:
 * - NEVER writes to `ce_control_library` or `cm_control_measure_map`.
 * - NEVER modifies or deletes `framework_controls` or `cm_measure_catalog` source records.
 * - Enforces Unified RBAC scope (`CmScopeService`), duplicate prevention (`uq_lcm_active_pair`),
 *   M:N reuse across multiple Legacy Controls, and immutable audit logging (`CmAuditService`).
 */
final class CmLegacyMeasureMapService
{
    private static ?bool $schemaReady = null;

    public static function hasSchema(PDO $db, bool $refresh = false): bool
    {
        if (self::$schemaReady !== null && !$refresh) {
            return self::$schemaReady;
        }
        try {
            $stmt = $db->query("SHOW TABLES LIKE 'cm_legacy_control_measure_map'");
            self::$schemaReady = ($stmt !== false && $stmt->fetchColumn() !== false);
        } catch (\Throwable $e) {
            self::$schemaReady = false;
        }
        return self::$schemaReady;
    }

    public static function resetSchemaCache(): void
    {
        self::$schemaReady = null;
    }

    /**
     * Batch-fetch active source frameworks from `framework_control_mappings` + `frameworks`.
     *
     * @param int[] $frameworkControlIds
     * @return array<int, array<int, array{framework_id:int,framework_name:string,reference_name:string}>>
     */
    public static function getSourceFrameworksBatch(PDO $db, array $frameworkControlIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $frameworkControlIds), static fn(int $v): bool => $v > 0)));
        if ($ids === []) {
            return [];
        }
        $in = implode(',', $ids);
        $out = [];
        try {
            $stmt = $db->query(
                "SELECT fcm.control_id, fcm.framework AS framework_id,
                        COALESCE(f.name, CONCAT('Framework #', fcm.framework)) AS framework_name,
                        COALESCE(fcm.reference_name, '') AS reference_name
                 FROM framework_control_mappings fcm
                 LEFT JOIN frameworks f ON f.value = fcm.framework
                 WHERE fcm.control_id IN ({$in})
                 ORDER BY f.name ASC, fcm.reference_name ASC"
            );
            if ($stmt) {
                foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                    $cid = (int) $r['control_id'];
                    $out[$cid][] = [
                        'framework_id' => (int) $r['framework_id'],
                        'framework_name' => (string) $r['framework_name'],
                        'reference_name' => (string) $r['reference_name'],
                    ];
                }
            }
        } catch (\Throwable $e) {
            return [];
        }
        return $out;
    }

    /**
     * Batch-fetch active direct Control Measures for a set of Legacy Security Controls.
     *
     * @param int[] $frameworkControlIds
     * @return array<int, array<int, array<string, mixed>>>
     */
    public static function getActiveMeasuresByFrameworkControlIds(PDO $db, array $frameworkControlIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $frameworkControlIds), static fn(int $v): bool => $v > 0)));
        if ($ids === [] || !self::hasSchema($db)) {
            return [];
        }
        $in = implode(',', $ids);
        $stmt = $db->query(
            "SELECT lcm.id AS mapping_id, lcm.framework_control_id, lcm.measure_id,
                    lcm.display_order, lcm.criticality, lcm.is_mandatory, lcm.added_at,
                    mc.measure_code, mc.measure_name, mc.description AS measure_description,
                    mc.measure_type, mc.default_criticality, mc.lifecycle_status
             FROM cm_legacy_control_measure_map lcm
             INNER JOIN cm_measure_catalog mc ON mc.id = lcm.measure_id
             WHERE lcm.framework_control_id IN ({$in})
               AND lcm.membership_status = 'ACTIVE'
             ORDER BY lcm.framework_control_id ASC, lcm.display_order ASC, lcm.id ASC"
        );
        $out = [];
        if ($stmt) {
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $fcId = (int) $r['framework_control_id'];
                $out[$fcId][] = [
                    'mapping_id' => (int) $r['mapping_id'],
                    'measure_id' => (int) $r['measure_id'],
                    'measure_code' => (string) $r['measure_code'],
                    'measure_name' => (string) $r['measure_name'],
                    'description' => $r['measure_description'] !== null ? (string) $r['measure_description'] : null,
                    'measure_type' => (string) ($r['measure_type'] ?? 'preventive'),
                    'criticality' => (string) ($r['criticality'] ?? $r['default_criticality'] ?? 'normal'),
                    'is_mandatory' => (bool) ($r['is_mandatory'] ?? true),
                    'display_order' => (int) ($r['display_order'] ?? 0),
                    'lifecycle_status' => (string) ($r['lifecycle_status'] ?? 'approved'),
                    'added_at' => (string) ($r['added_at'] ?? ''),
                    'mapping_source' => 'DIRECT_LEGACY',
                ];
            }
        }
        return $out;
    }

    /**
     * List eligible Legacy Security Controls (`framework_controls`, deleted=0, non-bridge)
     * with server-side pagination, Control Family filter, Source Framework filter, and keyword search.
     *
     * @return array<string, mixed>
     */
    public static function listLegacySecurityControls(PDO $db, int $uid, array $filters = []): array
    {
        if (!CmScopeService::hasValidScope($db, $uid)) {
            throw new CmAuthorizationException('Scope violation: no valid RBAC scope assigned.');
        }

        $legacyScopeSql = CmScopeService::legacyControlWhereSql($db, $uid, 'lcr');
        $where = [
            'fc.deleted = 0',
            "COALESCE(fc.control_origin, '') NOT IN ('cm_bridge', 'synthetic_target')",
            "(lcr.id IS NULL OR UPPER(COALESCE(lcr.lifecycle_status, '')) NOT IN ('ARCHIVED', 'RETIRED'))",
            "(lcr.id IS NULL OR ({$legacyScopeSql}))",
        ];
        $params = [];

        $familyId = (int) ($filters['family_id'] ?? 0);
        if ($familyId > 0) {
            if (!CmControlFamilyService::hasFrameworkMapSchema($db)) {
                return ['total' => 0, 'limit' => 25, 'offset' => 0, 'rows' => [], 'frameworks' => [], 'families' => []];
            }
            $where[] = "EXISTS (
                SELECT 1 FROM cm_control_family_framework_map cffm
                WHERE cffm.framework_control_id = fc.id
                  AND cffm.family_id = :fid
                  AND cffm.membership_status = 'ACTIVE'
            )";
            $params[':fid'] = $familyId;
        } elseif (strtolower(trim((string) ($filters['family_id'] ?? ''))) === 'unassigned' && CmControlFamilyService::hasFrameworkMapSchema($db)) {
            $where[] = "NOT EXISTS (
                SELECT 1 FROM cm_control_family_framework_map cffm
                WHERE cffm.framework_control_id = fc.id
                  AND cffm.membership_status = 'ACTIVE'
            )";
        }

        $frameworkId = (int) ($filters['framework_id'] ?? 0);
        if ($frameworkId > 0) {
            $where[] = "EXISTS (
                SELECT 1 FROM framework_control_mappings fcm
                WHERE fcm.control_id = fc.id AND fcm.framework = :fwid
            )";
            $params[':fwid'] = $frameworkId;
        }

        $q = trim((string) ($filters['q'] ?? ''));
        if ($q !== '') {
            $where[] = '(fc.short_name LIKE :q OR fc.control_number LIKE :q OR fc.description LIKE :q OR CAST(fc.id AS CHAR) = :q_exact)';
            $params[':q'] = '%' . $q . '%';
            $params[':q_exact'] = $q;
        }

        $whereSql = implode(' AND ', $where);
        $limit = max(1, min(100, (int) ($filters['limit'] ?? 25)));
        $offset = max(0, (int) ($filters['offset'] ?? 0));

        $cntStmt = $db->prepare(
            "SELECT COUNT(*)
             FROM framework_controls fc
             LEFT JOIN cm_legacy_control_registry lcr ON lcr.framework_control_id = fc.id
             WHERE {$whereSql}"
        );
        $cntStmt->execute($params);
        $total = (int) $cntStmt->fetchColumn();

        $measureCountSub = self::hasSchema($db)
            ? "(SELECT COUNT(*) FROM cm_legacy_control_measure_map lcm WHERE lcm.framework_control_id = fc.id AND lcm.membership_status = 'ACTIVE')"
            : '0';

        $stmt = $db->prepare(
            "SELECT fc.id AS framework_control_id, fc.control_number, fc.short_name, fc.control_status,
                    fc.definition_source, u_own.name AS owner_name, cc.name AS control_class_name,
                    lcr.source_type, lcr.source_reference, lcr.classification, lcr.lifecycle_status AS registry_lifecycle_status,
                    {$measureCountSub} AS direct_measure_count
             FROM framework_controls fc
             LEFT JOIN cm_legacy_control_registry lcr ON lcr.framework_control_id = fc.id
             LEFT JOIN user u_own ON u_own.value = fc.control_owner
             LEFT JOIN control_class cc ON cc.value = fc.control_class
             WHERE {$whereSql}
             ORDER BY fc.short_name ASC, fc.id ASC
             LIMIT {$limit} OFFSET {$offset}"
        );
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $fcIds = array_map(static fn(array $r): int => (int) $r['framework_control_id'], $rows);
        $familiesByFc = CmControlFamilyService::getActiveFamiliesByFrameworkControlIds($db, $fcIds);
        $fwsByFc = self::getSourceFrameworksBatch($db, $fcIds);

        foreach ($rows as &$r) {
            $fcId = (int) $r['framework_control_id'];
            $r['families'] = $familiesByFc[$fcId] ?? [];
            $r['source_frameworks'] = $fwsByFc[$fcId] ?? [];
            $r['direct_measure_count'] = (int) ($r['direct_measure_count'] ?? 0);
        }
        unset($r);

        $fwStmt = $db->query('SELECT value AS id, name FROM frameworks WHERE status = 1 ORDER BY name ASC');
        $frameworks = $fwStmt ? $fwStmt->fetchAll(PDO::FETCH_ASSOC) : [];

        $families = [];
        if (CmControlFamilyService::hasSchema($db)) {
            $famStmt = $db->query("SELECT id, family_code, family_name, lifecycle_status FROM cm_control_families WHERE lifecycle_status <> 'archived' ORDER BY display_order ASC, family_code ASC");
            $families = $famStmt ? $famStmt->fetchAll(PDO::FETCH_ASSOC) : [];
        }

        return [
            'total' => $total,
            'limit' => $limit,
            'offset' => $offset,
            'rows' => $rows,
            'frameworks' => $frameworks,
            'families' => $families,
        ];
    }

    /**
     * Get read-only details of a Legacy Security Control plus its directly mapped Control Measures.
     *
     * @return array<string, mixed>
     */
    public static function getLegacyControlMeasures(PDO $db, int $uid, int $frameworkControlId): array
    {
        if (!CmScopeService::hasValidScope($db, $uid)) {
            throw new CmAuthorizationException('Scope violation: no valid RBAC scope assigned.');
        }
        if ($frameworkControlId <= 0) {
            throw new CmValidationException('Valid framework_control_id is required.');
        }

        $ctrl = self::fetchEligibleLegacyControl($db, $uid, $frameworkControlId);
        $ctrl['families'] = CmControlFamilyService::getActiveFamiliesByFrameworkControlIds($db, [$frameworkControlId])[$frameworkControlId] ?? [];
        $ctrl['source_frameworks'] = self::getSourceFrameworksBatch($db, [$frameworkControlId])[$frameworkControlId] ?? [];

        $measures = self::getActiveMeasuresByFrameworkControlIds($db, [$frameworkControlId])[$frameworkControlId] ?? [];
        if ($measures !== [] && self::hasSchema($db)) {
            $mIds = array_values(array_unique(array_map(static fn(array $m): int => (int) $m['measure_id'], $measures)));
            $inM = implode(',', $mIds);
            $rStmt = $db->query(
                "SELECT measure_id, COUNT(DISTINCT framework_control_id) AS reused_cnt
                 FROM cm_legacy_control_measure_map
                 WHERE measure_id IN ({$inM}) AND membership_status = 'ACTIVE'
                 GROUP BY measure_id"
            );
            $reuseByM = [];
            if ($rStmt) {
                foreach ($rStmt->fetchAll(PDO::FETCH_ASSOC) as $rr) {
                    $reuseByM[(int) $rr['measure_id']] = (int) $rr['reused_cnt'];
                }
            }
            foreach ($measures as &$m) {
                $m['reused_legacy_control_count'] = $reuseByM[(int) $m['measure_id']] ?? 1;
            }
            unset($m);
        }

        return [
            'control' => $ctrl,
            'measures' => $measures,
            'schema_ready' => self::hasSchema($db),
        ];
    }

    /**
     * List approved Control Measures from `cm_measure_catalog` as import candidates
     * for a target Legacy Security Control (`framework_controls.id`).
     *
     * @return array<string, mixed>
     */
    public static function listMeasureCandidates(PDO $db, int $uid, int $frameworkControlId, array $filters = []): array
    {
        if (!CmScopeService::hasValidScope($db, $uid)) {
            throw new CmAuthorizationException('Scope violation: no valid RBAC scope assigned.');
        }
        if ($frameworkControlId <= 0) {
            throw new CmValidationException('Valid framework_control_id is required.');
        }
        if (!self::hasSchema($db)) {
            throw new CmValidationException('Legacy Control Measure mapping schema (Migration 146) is not initialized.');
        }

        $ctrl = self::fetchEligibleLegacyControl($db, $uid, $frameworkControlId);

        $familyId = (int) ($filters['family_id'] ?? 0);
        if ($familyId > 0) {
            self::assertControlInFamily($db, $familyId, $frameworkControlId);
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
                SELECT 1 FROM cm_legacy_control_measure_map lcm_t
                WHERE lcm_t.measure_id = mc.id
                  AND lcm_t.framework_control_id = :target_fcid
                  AND lcm_t.membership_status = 'ACTIVE'
            )";
            $params[':target_fcid'] = $frameworkControlId;
        } elseif ($mFilter === 'unassigned') {
            $where[] = "NOT EXISTS (
                SELECT 1 FROM cm_legacy_control_measure_map lcm_any
                WHERE lcm_any.measure_id = mc.id
                  AND lcm_any.membership_status = 'ACTIVE'
            )";
        }

        $whereSql = implode(' AND ', $where);
        $limit = max(1, min(100, (int) ($filters['limit'] ?? 50)));
        $offset = max(0, (int) ($filters['offset'] ?? 0));

        $cntStmt = $db->prepare("SELECT COUNT(*) FROM cm_measure_catalog mc WHERE {$whereSql}");
        $cntStmt->execute($params);
        $total = (int) $cntStmt->fetchColumn();

        $stmt = $db->prepare(
            "SELECT mc.id, mc.measure_code, mc.measure_name, mc.description,
                    mc.measure_type, mc.default_criticality, mc.lifecycle_status
             FROM cm_measure_catalog mc
             WHERE {$whereSql}
             ORDER BY mc.measure_code ASC, mc.id ASC
             LIMIT {$limit} OFFSET {$offset}"
        );
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $mIds = array_map(static fn(array $r): int => (int) $r['id'], $rows);
        $linkedByMeasure = [];
        if ($mIds !== []) {
            $inM = implode(',', $mIds);
            $pStmt = $db->query(
                "SELECT lcm.measure_id, fc.id AS framework_control_id, fc.control_number, fc.short_name
                 FROM cm_legacy_control_measure_map lcm
                 INNER JOIN framework_controls fc ON fc.id = lcm.framework_control_id
                 WHERE lcm.measure_id IN ({$inM})
                   AND lcm.membership_status = 'ACTIVE'
                 ORDER BY fc.id ASC"
            );
            if ($pStmt) {
                foreach ($pStmt->fetchAll(PDO::FETCH_ASSOC) as $pr) {
                    $linkedByMeasure[(int) $pr['measure_id']][] = [
                        'framework_control_id' => (int) $pr['framework_control_id'],
                        'control_number' => (string) ($pr['control_number'] ?? ''),
                        'short_name' => (string) ($pr['short_name'] ?? ''),
                    ];
                }
            }
        }

        foreach ($rows as &$r) {
            $mid = (int) $r['id'];
            $linked = $linkedByMeasure[$mid] ?? [];
            $inTarget = false;
            foreach ($linked as $lk) {
                if ((int) $lk['framework_control_id'] === $frameworkControlId) {
                    $inTarget = true;
                    break;
                }
            }
            $r['in_target_control'] = $inTarget;
            $r['linked_legacy_controls'] = $linked;
        }
        unset($r);

        return [
            'control' => $ctrl,
            'total' => $total,
            'limit' => $limit,
            'offset' => $offset,
            'rows' => $rows,
        ];
    }

    /**
     * Associate approved Control Measures (`cm_measure_catalog`) with a Legacy Security Control
     * (`framework_controls.id`) in `cm_legacy_control_measure_map` ONLY.
     *
     * @param int[] $measureIds
     * @return array{framework_control_id:int,family_id:int,added:int[],already_present:int[]}
     */
    public static function importMeasuresToLegacyControl(
        PDO $db,
        int $frameworkControlId,
        array $measureIds,
        int $actorUserId,
        array $opts = []
    ): array {
        if (!CmScopeService::hasValidScope($db, $actorUserId)) {
            throw new CmAuthorizationException('Scope violation: no valid RBAC scope assigned.');
        }
        // DEC-ARCH-05: Retire direct writes to cm_legacy_control_measure_map while preserving table, rows, and readers.
        throw new CmValidationException(
            'Direct writes to cm_legacy_control_measure_map are retired (DEC-ARCH-05). Import Measures into Security Controls via the provenance-aware Security Control -> Control Measures workflow instead.'
        );
    }

    /**
     * @internal Retired legacy implementation retained for reference only (never invoked).
     */
    private static function retiredImportMeasuresToLegacyControl(
        PDO $db,
        int $frameworkControlId,
        array $measureIds,
        int $actorUserId,
        array $opts = []
    ): array {
        if (!CmScopeService::hasValidScope($db, $actorUserId)) {
            throw new CmAuthorizationException('Scope violation: no valid RBAC scope assigned.');
        }
        if (!self::hasSchema($db)) {
            throw new CmValidationException('Legacy Control Measure mapping schema (Migration 146) is not initialized.');
        }
        if ($frameworkControlId <= 0) {
            throw new CmValidationException('Valid framework_control_id is required.');
        }

        $cleanIds = array_values(array_unique(array_filter(array_map('intval', $measureIds), static fn(int $v): bool => $v > 0)));
        if ($cleanIds === []) {
            throw new CmValidationException('Select at least one Control Measure to import.');
        }
        if (count($cleanIds) > 100) {
            throw new CmValidationException('Maximum 100 Control Measures per import batch.');
        }

        $familyId = (int) ($opts['family_id'] ?? 0);
        if ($familyId <= 0) {
            throw new CmValidationException('Mandatory family_id is required when mapping Control Measures to a Legacy Security Control (DEC-R3-07).');
        }
        $isMandatory = !isset($opts['is_mandatory']) || !empty($opts['is_mandatory']) ? 1 : 0;
        $notes = isset($opts['notes']) && trim((string) $opts['notes']) !== '' ? mb_substr(trim((string) $opts['notes']), 0, 1000) : null;

        $startedTx = !$db->inTransaction();
        if ($startedTx) {
            $db->beginTransaction();
        }
        try {
            $ctrl = self::fetchEligibleLegacyControl($db, $actorUserId, $frameworkControlId);
            self::assertControlInFamily($db, $familyId, $frameworkControlId);

            // Validate every measure_id exists and is approved in cm_measure_catalog
            $inM = implode(',', $cleanIds);
            $mStmt = $db->query(
                "SELECT id, measure_code, measure_name, default_criticality, lifecycle_status
                 FROM cm_measure_catalog
                 WHERE id IN ({$inM})"
            );
            $foundMeasures = [];
            if ($mStmt) {
                foreach ($mStmt->fetchAll(PDO::FETCH_ASSOC) as $mr) {
                    $foundMeasures[(int) $mr['id']] = $mr;
                }
            }
            $missing = array_values(array_diff($cleanIds, array_keys($foundMeasures)));
            if ($missing !== []) {
                throw new CmValidationException('Invalid Control Measure ID(s): ' . implode(', ', $missing));
            }
            foreach ($foundMeasures as $mid => $mr) {
                if ((string) $mr['lifecycle_status'] !== 'approved') {
                    throw new CmValidationException(
                        "Control Measure #{$mid} ({$mr['measure_code']}) is not approved (status: {$mr['lifecycle_status']})."
                    );
                }
            }

            // Existing active links for duplicate skip
            $exStmt = $db->prepare(
                "SELECT measure_id FROM cm_legacy_control_measure_map
                 WHERE framework_control_id = :fcid AND membership_status = 'ACTIVE'"
            );
            $exStmt->execute([':fcid' => $frameworkControlId]);
            $existingMap = array_flip(array_map('intval', $exStmt->fetchAll(PDO::FETCH_COLUMN)));

            $ordStmt = $db->prepare(
                'SELECT COALESCE(MAX(display_order), 0) FROM cm_legacy_control_measure_map WHERE framework_control_id = :fcid'
            );
            $ordStmt->execute([':fcid' => $frameworkControlId]);
            $nextOrder = (int) $ordStmt->fetchColumn();

            $insStmt = $db->prepare(
                "INSERT INTO cm_legacy_control_measure_map
                    (framework_control_id, measure_id, source_type, membership_status, display_order, criticality, is_mandatory, notes, added_by)
                 VALUES
                    (:fcid, :mid, 'LEGACY_CONTROL', 'ACTIVE', :ord, :crit, :mand, :notes, :uid)"
            );

            $opId = CmAuditService::uuidV4();
            $added = [];
            $alreadyPresent = [];
            foreach ($cleanIds as $mid) {
                if (isset($existingMap[$mid])) {
                    $alreadyPresent[] = $mid;
                    continue;
                }
                $nextOrder++;
                $crit = !empty($opts['criticality'])
                    ? strtolower(trim((string) $opts['criticality']))
                    : (string) ($foundMeasures[$mid]['default_criticality'] ?? 'normal');
                if (!in_array($crit, ['normal', 'high', 'critical'], true)) {
                    $crit = 'normal';
                }
                try {
                    $insStmt->execute([
                        ':fcid' => $frameworkControlId,
                        ':mid' => $mid,
                        ':ord' => $nextOrder,
                        ':crit' => $crit,
                        ':mand' => $isMandatory,
                        ':notes' => $notes,
                        ':uid' => $actorUserId,
                    ]);
                    $mapId = (int) $db->lastInsertId();
                    $added[] = $mid;
                    CmAuditService::record($db, 'LEGACY_CONTROL_MEASURE_MAP', $mapId, 'IMPORT_LEGACY_MEASURE', $actorUserId, null, [
                        'framework_control_id' => $frameworkControlId,
                        'control_number' => $ctrl['control_number'],
                        'short_name' => $ctrl['short_name'],
                        'family_id' => $familyId > 0 ? $familyId : null,
                        'measure_id' => $mid,
                        'measure_code' => $foundMeasures[$mid]['measure_code'],
                        'source_type' => 'LEGACY_CONTROL',
                        'criticality' => $crit,
                    ], $opId);
                } catch (PDOException $e) {
                    if ((string) $e->getCode() === '23000') {
                        $alreadyPresent[] = $mid;
                        continue;
                    }
                    throw $e;
                }
            }

            if ($startedTx) {
                $db->commit();
            }
            return [
                'framework_control_id' => $frameworkControlId,
                'family_id' => $familyId,
                'added' => $added,
                'already_present' => $alreadyPresent,
            ];
        } catch (\Throwable $e) {
            if ($startedTx && $db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Remove Control Measure association(s) from a Legacy Security Control (soft-removal preserving history).
     * Never deletes `cm_measure_catalog` or `framework_controls`.
     *
     * @param int[] $measureIds
     */
    public static function removeMeasuresFromLegacyControl(
        PDO $db,
        int $frameworkControlId,
        array $measureIds,
        int $actorUserId,
        string $reason = ''
    ): int {
        if (!CmScopeService::hasValidScope($db, $actorUserId)) {
            throw new CmAuthorizationException('Scope violation: no valid RBAC scope assigned.');
        }
        if (!self::hasSchema($db)) {
            throw new CmValidationException('Legacy Control Measure mapping schema (Migration 146) is not initialized.');
        }
        if ($frameworkControlId <= 0) {
            throw new CmValidationException('Valid framework_control_id is required.');
        }

        $cleanIds = array_values(array_unique(array_filter(array_map('intval', $measureIds), static fn(int $v): bool => $v > 0)));
        if ($cleanIds === []) {
            throw new CmValidationException('Select at least one Control Measure to remove.');
        }

        $reasonClean = trim($reason);
        if ($reasonClean === '') {
            $reasonClean = null;
        }

        $startedTx = !$db->inTransaction();
        if ($startedTx) {
            $db->beginTransaction();
        }
        try {
            $ctrl = self::fetchEligibleLegacyControl($db, $actorUserId, $frameworkControlId);

            $selStmt = $db->prepare(
                "SELECT id, measure_id FROM cm_legacy_control_measure_map
                 WHERE framework_control_id = :fcid AND measure_id = :mid AND membership_status = 'ACTIVE'
                 LIMIT 1 FOR UPDATE"
            );
            $updStmt = $db->prepare(
                "UPDATE cm_legacy_control_measure_map
                 SET membership_status = 'REMOVED',
                     removed_by = :uid,
                     removed_at = NOW(),
                     removal_reason = :reason
                 WHERE id = :id"
            );

            $opId = CmAuditService::uuidV4();
            $removed = 0;
            foreach ($cleanIds as $mid) {
                $selStmt->execute([':fcid' => $frameworkControlId, ':mid' => $mid]);
                $row = $selStmt->fetch(PDO::FETCH_ASSOC);
                if (!$row) {
                    continue;
                }
                $updStmt->execute([
                    ':uid' => $actorUserId,
                    ':reason' => $reasonClean,
                    ':id' => (int) $row['id'],
                ]);
                $removed++;
                CmAuditService::record($db, 'LEGACY_CONTROL_MEASURE_MAP', (int) $row['id'], 'REMOVE_LEGACY_MEASURE', $actorUserId, [
                    'framework_control_id' => $frameworkControlId,
                    'measure_id' => $mid,
                    'membership_status' => 'ACTIVE',
                ], [
                    'framework_control_id' => $frameworkControlId,
                    'control_number' => $ctrl['control_number'],
                    'measure_id' => $mid,
                    'membership_status' => 'REMOVED',
                    'removal_reason' => $reasonClean,
                ], $opId);
            }

            if ($removed === 0) {
                throw new CmValidationException('No active Control Measure association found to remove.');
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
     * Validate that a Legacy Security Control exists, is not deleted, is not cm_bridge, and is within user scope.
     *
     * @return array<string, mixed>
     */
    private static function fetchEligibleLegacyControl(PDO $db, int $uid, int $frameworkControlId): array
    {
        $legacyScopeSql = CmScopeService::legacyControlWhereSql($db, $uid, 'lcr');
        $stmt = $db->prepare(
            "SELECT fc.id AS framework_control_id, fc.control_number, fc.short_name,
                    CAST(fc.description AS CHAR) AS description,
                    fc.control_status, fc.deleted, fc.control_origin, fc.definition_source,
                    u_own.name AS owner_name, cc.name AS control_class_name,
                    lcr.id AS registry_id, lcr.source_type, lcr.source_reference,
                    lcr.classification, lcr.lifecycle_status AS registry_lifecycle_status
             FROM framework_controls fc
             LEFT JOIN cm_legacy_control_registry lcr ON lcr.framework_control_id = fc.id
             LEFT JOIN user u_own ON u_own.value = fc.control_owner
             LEFT JOIN control_class cc ON cc.value = fc.control_class
             WHERE fc.id = :fcid
             LIMIT 1"
        );
        $stmt->execute([':fcid' => $frameworkControlId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new CmValidationException('Legacy Security Control not found.');
        }
        if ((int) $row['deleted'] !== 0) {
            throw new CmValidationException('Deleted Legacy Security Controls cannot be modified or mapped.');
        }
        $origin = (string) ($row['control_origin'] ?? '');
        if ($origin === 'cm_bridge' || $origin === 'synthetic_target') {
            throw new CmValidationException('Internal cm_bridge or synthetic_target control records are excluded from Legacy Security Control mapping.');
        }
        $regStatus = strtoupper((string) ($row['registry_lifecycle_status'] ?? ''));
        if ($regStatus === 'ARCHIVED' || $regStatus === 'RETIRED') {
            throw new CmValidationException("Legacy Security Control #{$frameworkControlId} is {$regStatus} and ineligible for new mappings.");
        }
        // Scope check if registered
        if ($row['registry_id'] !== null) {
            $scopeChk = $db->prepare(
                "SELECT 1 FROM cm_legacy_control_registry lcr WHERE lcr.id = :rid AND ({$legacyScopeSql}) LIMIT 1"
            );
            $scopeChk->execute([':rid' => (int) $row['registry_id']]);
            if (!$scopeChk->fetchColumn()) {
                throw new CmAuthorizationException('Scope violation: Legacy Security Control is outside your assigned organizational scope.');
            }
        }
        return $row;
    }

    /**
     * Verify that the target Legacy Security Control is an active member of the given Control Family.
     */
    private static function assertControlInFamily(PDO $db, int $familyId, int $frameworkControlId): void
    {
        if (!CmControlFamilyService::hasFrameworkMapSchema($db)) {
            throw new CmValidationException('Control Family membership schema is not initialized.');
        }
        $stmt = $db->prepare(
            "SELECT 1 FROM cm_control_family_framework_map
             WHERE family_id = :fid AND framework_control_id = :fcid AND membership_status = 'ACTIVE'
             LIMIT 1"
        );
        $stmt->execute([':fid' => $familyId, ':fcid' => $frameworkControlId]);
        if (!$stmt->fetchColumn()) {
            throw new CmValidationException('Selected Legacy Security Control does not belong to the selected Control Family.');
        }
    }
}
