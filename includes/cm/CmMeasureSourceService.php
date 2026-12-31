<?php
declare(strict_types=1);

namespace Cm;

use PDO;
use PDOException;

require_once __DIR__ . '/CmAuditService.php';
require_once __DIR__ . '/CmScopeService.php';
require_once __DIR__ . '/CmControlFamilyService.php';

/**
 * MBIT-CM-IMPLEMENTATION-R1: Provenance-Preserving Measure Source Service.
 *
 * Implements:
 * - DEC-ARCH-02 (ACCEPT — OPTION B): Displays all 1,803 active Legacy Control source records
 *   alongside the 40 approved curated Catalog Measures with explicit classification/lifecycle/
 *   governance/eligibility badges and 4 non-interchangeable counts.
 * - DEC-ARCH-02B: 9 PLACEHOLDER/ACTIVE records fail-closed (visible, non-importable).
 * - DEC-ARCH-02C: #10475 BUSINESS/REVIEW_REQUIRED fail-closed (visible, non-importable).
 * - DEC-ARCH-03: Non-destructive duplicate canonicalization (lowest framework_controls.id per
 *   duplicate_group_key), preserving all original rows and alias provenance.
 * - Option A on-demand canonical binding via `cm_measure_source_map` (`LEG-MSR-{fc_id}`).
 */
final class CmMeasureSourceService
{
    private static ?bool $schemaAvailable = null;

    public static function hasSchema(PDO $db, bool $refresh = false): bool
    {
        if (!$refresh && self::$schemaAvailable !== null) {
            return self::$schemaAvailable;
        }
        try {
            $t = (int) $db->query(
                "SELECT COUNT(*) FROM information_schema.TABLES
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cm_measure_source_map'"
            )->fetchColumn();
            $c = (int) $db->query(
                "SELECT COUNT(*) FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cm_measure_catalog' AND COLUMN_NAME = 'source_origin'"
            )->fetchColumn();
            self::$schemaAvailable = ($t === 1 && $c === 1);
        } catch (\Throwable $e) {
            self::$schemaAvailable = false;
        }
        return self::$schemaAvailable;
    }

    public static function resetSchemaCache(): void
    {
        self::$schemaAvailable = null;
    }

    /**
     * Auto-register any active non-bridge framework_controls rows created/imported
     * after the initial cm_legacy_control_registry backfill, so they appear immediately
     * in Import Control Measure search and can be materialized cleanly.
     */
    public static function syncMissingLegacyRegistry(PDO $db, int $actorUserId = 0): int
    {
        $stmt = $db->query(
            "SELECT fc.id, fc.short_name, fc.submission_date, fc.definition_source
             FROM framework_controls fc
             LEFT JOIN cm_legacy_control_registry lcr ON lcr.framework_control_id = fc.id
             WHERE fc.deleted = 0
               AND COALESCE(fc.control_origin, '') NOT IN ('cm_bridge', 'synthetic_target')
               AND lcr.id IS NULL"
        );
        if (!$stmt) {
            return 0;
        }
        $missing = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if ($missing === []) {
            return 0;
        }
        $ins = $db->prepare(
            "INSERT IGNORE INTO cm_legacy_control_registry
                (framework_control_id, source_type, source_created_at,
                 classification, lifecycle_status, governance_status, mapping_eligible,
                 scope_type, scope_id, scope_resolution_method, duplicate_group_key,
                 is_cm_bridge, created_by, updated_by)
             VALUES
                (:fcid, :stype, :sca,
                 'BUSINESS', 'ACTIVE', 'APPROVED', 1,
                 'UNASSIGNED', NULL, 'UNRESOLVED', :dup_key,
                 0, :actor1, :actor2)"
        );
        $inserted = 0;
        $actorVal = $actorUserId > 0 ? $actorUserId : null;
        foreach ($missing as $m) {
            $normName = mb_strtolower((string) preg_replace('/\s+/u', ' ', trim((string) ($m['short_name'] ?? ''))));
            $dupKey = $normName !== '' ? hash('sha256', $normName) : null;
            $defSrc = strtolower(trim((string) ($m['definition_source'] ?? '')));
            $stype = (strpos($defSrc, 'import') !== false) ? 'IMPORTED' : 'MANUAL';
            $rawDate = trim((string) ($m['submission_date'] ?? ''));
            $sca = ($rawDate !== '' && strpos($rawDate, '0000') !== 0) ? $rawDate : null;
            $ins->execute([
                ':fcid' => (int) $m['id'],
                ':stype' => $stype,
                ':sca' => $sca,
                ':dup_key' => $dupKey,
                ':actor1' => $actorVal,
                ':actor2' => $actorVal,
            ]);
            $inserted += $ins->rowCount();
        }
        return $inserted;
    }

    /**
     * Load canonical (lowest framework_controls.id) per duplicate_group_key across active Legacy Controls.
     *
     * @return array<string, int>
     */
    public static function loadCanonicalMapByDuplicateKey(PDO $db): array
    {
        $stmt = $db->query(
            "SELECT lcr.duplicate_group_key, MIN(fc.id) AS canonical_id, COUNT(*) AS cnt
             FROM framework_controls fc
             INNER JOIN cm_legacy_control_registry lcr ON lcr.framework_control_id = fc.id
             WHERE fc.deleted = 0
               AND lcr.duplicate_group_key IS NOT NULL
               AND lcr.duplicate_group_key <> ''
             GROUP BY lcr.duplicate_group_key
             HAVING cnt > 1"
        );
        $map = [];
        if ($stmt) {
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $map[(string) $r['duplicate_group_key']] = (int) $r['canonical_id'];
            }
        }
        return $map;
    }

    /**
     * Deterministic server-side eligibility evaluation for a Legacy Control source record.
     * Fail-closed: never invents approval status or business semantics.
     *
     * @param array<string, mixed> $row
     * @param array<string, int> $canonicalByDupKey
     * @return array{eligible:bool,reason_code:string,reason_label:string,canonical_framework_control_id:int,is_duplicate_secondary:bool}
     */
    public static function evaluateLegacyEligibility(array $row, array $canonicalByDupKey = []): array
    {
        $fcId = (int) ($row['framework_control_id'] ?? $row['id'] ?? 0);
        $deleted = (int) ($row['deleted'] ?? 0);
        $origin = strtolower(trim((string) ($row['control_origin'] ?? '')));
        $cls = strtoupper(trim((string) ($row['classification'] ?? 'UNKNOWN')));
        $lcrLife = strtoupper(trim((string) ($row['lcr_lifecycle'] ?? $row['lifecycle_status'] ?? '')));
        $gov = strtoupper(trim((string) ($row['governance_status'] ?? 'NOT_READY')));
        $mapElig = (int) ($row['mapping_eligible'] ?? 0);
        $dupKey = trim((string) ($row['duplicate_group_key'] ?? ''));

        $canonicalId = $fcId;
        $isDupSecondary = false;
        if ($dupKey !== '' && isset($canonicalByDupKey[$dupKey])) {
            $canonicalId = (int) $canonicalByDupKey[$dupKey];
            if ($canonicalId !== $fcId) {
                $isDupSecondary = true;
            }
        }

        if ($deleted !== 0 || $lcrLife === 'RETIRED') {
            return [
                'eligible' => false,
                'reason_code' => 'RETIRED_OR_DELETED',
                'reason_label' => 'Retired or deleted Legacy source record',
                'canonical_framework_control_id' => $canonicalId,
                'is_duplicate_secondary' => $isDupSecondary,
            ];
        }
        if (in_array($origin, ['cm_bridge', 'synthetic_target'], true)) {
            return [
                'eligible' => false,
                'reason_code' => 'SYSTEM_BRIDGE',
                'reason_label' => 'System CM bridge row (excluded from Legacy Measure sourcing)',
                'canonical_framework_control_id' => $canonicalId,
                'is_duplicate_secondary' => $isDupSecondary,
            ];
        }
        if ($cls === 'PLACEHOLDER' && $lcrLife === 'ARCHIVED') {
            return [
                'eligible' => false,
                'reason_code' => 'ARCHIVED_PLACEHOLDER',
                'reason_label' => 'Archived placeholder — visible for reference only, not importable by default (DEC-ARCH-02 Option B)',
                'canonical_framework_control_id' => $canonicalId,
                'is_duplicate_secondary' => $isDupSecondary,
            ];
        }
        if ($cls === 'PLACEHOLDER' && $lcrLife === 'ACTIVE') {
            return [
                'eligible' => false,
                'reason_code' => 'ACTIVE_PLACEHOLDER_NOT_READY',
                'reason_label' => 'Active placeholder (NOT_READY, mapping_eligible=0) — fail-closed (DEC-ARCH-02B)',
                'canonical_framework_control_id' => $canonicalId,
                'is_duplicate_secondary' => $isDupSecondary,
            ];
        }
        if ($lcrLife === 'REVIEW_REQUIRED') {
            return [
                'eligible' => false,
                'reason_code' => 'REVIEW_REQUIRED',
                'reason_label' => 'Lifecycle REVIEW_REQUIRED — not importable until promoted to ACTIVE (DEC-ARCH-02C)',
                'canonical_framework_control_id' => $canonicalId,
                'is_duplicate_secondary' => $isDupSecondary,
            ];
        }
        if ($cls !== 'BUSINESS' || $lcrLife !== 'ACTIVE' || $gov !== 'APPROVED' || $mapElig !== 1) {
            return [
                'eligible' => false,
                'reason_code' => 'NOT_GOVERNANCE_READY',
                'reason_label' => 'Source record requires BUSINESS + ACTIVE + APPROVED + mapping_eligible=1',
                'canonical_framework_control_id' => $canonicalId,
                'is_duplicate_secondary' => $isDupSecondary,
            ];
        }

        return [
            'eligible' => true,
            'reason_code' => 'ELIGIBLE',
            'reason_label' => $isDupSecondary
                ? ('Eligible alias (resolves to canonical #' . $canonicalId . ')')
                : 'Eligible Legacy Control source',
            'canonical_framework_control_id' => $canonicalId,
            'is_duplicate_secondary' => $isDupSecondary,
        ];
    }

    /**
     * Unified paginated candidate read-model (DEC-ARCH-02 Option B).
     * Combines the 40 approved Catalog Measures and all 1,803 active Legacy Control source records.
     *
     * @return array{
     *   total:int,
     *   limit:int,
     *   offset:int,
     *   counts:array{visible_sources:int,visible_catalog:int,visible_legacy:int,eligible_sources:int,eligible_catalog:int,eligible_legacy:int,materialized_measures:int,materialized_catalog:int,materialized_legacy:int,active_associations:int},
     *   control_families:array<int,array<string,mixed>>,
     *   rows:array<int,array<string,mixed>>
     * }
     */
    public static function listUnifiedMeasureCandidates(
        PDO $db,
        int $uid,
        int $controlId,
        array $filters = []
    ): array {
        if (!CmScopeService::hasValidScope($db, $uid)) {
            throw new CmAuthorizationException('Scope violation: no valid RBAC scope assigned.');
        }
        if ($controlId <= 0) {
            throw new CmValidationException('Valid control_id is required.');
        }

        $hasEntityCol = CmControlFamilyService::hasEntityTypeColumn($db);
        $cSel = $hasEntityCol
            ? 'SELECT id, control_id, title, status, approval_status, control_entity_type FROM ce_control_library WHERE id = :id LIMIT 1'
            : 'SELECT id, control_id, title, status, approval_status FROM ce_control_library WHERE id = :id LIMIT 1';
        $chk = $db->prepare($cSel);
        $chk->execute([':id' => $controlId]);
        $ctrlRow = $chk->fetch(PDO::FETCH_ASSOC);
        if (!$ctrlRow) {
            throw new CmValidationException('Security Control not found.');
        }
        if ($hasEntityCol && (string) ($ctrlRow['control_entity_type'] ?? '') !== 'SECURITY_CONTROL') {
            throw new CmValidationException('Target control must be a SECURITY_CONTROL (Enterprise Controls cannot receive Security Control Measure imports).');
        }

        $controlFamilies = [];
        if (CmControlFamilyService::hasSchema($db)) {
            $cfByEnt = CmControlFamilyService::getActiveFamiliesByEnterpriseControlIds($db, [$controlId]);
            $controlFamilies = $cfByEnt[$controlId] ?? [];
        }

        self::syncMissingLegacyRegistry($db, $uid);

        $canonicalByDup = self::loadCanonicalMapByDuplicateKey($db);

        // Compute the 4 distinct Option B counts accurately
        $visCatalog = (int) $db->query(
            "SELECT COUNT(*) FROM cm_measure_catalog WHERE source_origin = 'CATALOG' AND lifecycle_status = 'approved'"
        )->fetchColumn();
        $visLegacy = (int) $db->query(
            "SELECT COUNT(*)
             FROM framework_controls fc
             INNER JOIN cm_legacy_control_registry lcr ON lcr.framework_control_id = fc.id
             WHERE fc.deleted = 0"
        )->fetchColumn();
        $eligLegacy = (int) $db->query(
            "SELECT COUNT(*)
             FROM framework_controls fc
             INNER JOIN cm_legacy_control_registry lcr ON lcr.framework_control_id = fc.id
             WHERE fc.deleted = 0
               AND COALESCE(fc.control_origin, '') NOT IN ('cm_bridge', 'synthetic_target')
               AND lcr.classification = 'BUSINESS'
               AND lcr.lifecycle_status = 'ACTIVE'
               AND lcr.governance_status = 'APPROVED'
               AND lcr.mapping_eligible = 1"
        )->fetchColumn();
        $matCatalog = (int) $db->query(
            "SELECT COUNT(*) FROM cm_measure_catalog WHERE source_origin = 'CATALOG' AND lifecycle_status = 'approved'"
        )->fetchColumn();
        $matLegacy = (int) $db->query(
            "SELECT COUNT(*) FROM cm_measure_catalog WHERE source_origin = 'LEGACY_CONTROL'"
        )->fetchColumn();
        $activeAssoc = (int) $db->query(
            "SELECT COUNT(*) FROM cm_control_measure_map WHERE membership_status = 'ACTIVE'"
        )->fetchColumn();

        $counts = [
            'visible_sources' => $visCatalog + $visLegacy,
            'visible_catalog' => $visCatalog,
            'visible_legacy' => $visLegacy,
            'eligible_sources' => $visCatalog + $eligLegacy,
            'eligible_catalog' => $visCatalog,
            'eligible_legacy' => $eligLegacy,
            'materialized_measures' => $matCatalog + $matLegacy,
            'materialized_catalog' => $matCatalog,
            'materialized_legacy' => $matLegacy,
            'active_associations' => $activeAssoc,
        ];

        $q = trim((string) ($filters['q'] ?? ''));
        $sourceFilter = strtoupper(trim((string) ($filters['source_origin'] ?? 'ALL')));
        if (!in_array($sourceFilter, ['ALL', 'CATALOG', 'LEGACY_CONTROL'], true)) {
            $sourceFilter = 'ALL';
        }
        $eligFilter = strtolower(trim((string) ($filters['eligibility_filter'] ?? 'all')));
        if (!in_array($eligFilter, ['all', 'eligible_only', 'not_eligible'], true)) {
            $eligFilter = 'all';
        }
        $mFilter = strtolower(trim((string) ($filters['membership_filter'] ?? 'not_in_control')));
        if (!in_array($mFilter, ['all', 'not_in_control', 'unassigned'], true)) {
            $mFilter = 'not_in_control';
        }
        $limit = max(1, min(100, (int) ($filters['limit'] ?? 50)));
        $offset = max(0, (int) ($filters['offset'] ?? 0));

        // Unified SQL projection with explicit utf8mb4_unicode_ci collation across both tables
        $baseUnion = "
            SELECT
                'CATALOG' COLLATE utf8mb4_unicode_ci AS source_origin,
                mc.id AS measure_id,
                CAST(NULL AS SIGNED) AS source_framework_control_id,
                CAST(NULL AS UNSIGNED) AS source_legacy_registry_id,
                mc.measure_code COLLATE utf8mb4_unicode_ci AS display_code,
                mc.measure_name COLLATE utf8mb4_unicode_ci AS display_name,
                mc.measure_type COLLATE utf8mb4_unicode_ci AS measure_type,
                mc.default_criticality COLLATE utf8mb4_unicode_ci AS default_criticality,
                'CATALOG' COLLATE utf8mb4_unicode_ci AS classification,
                mc.lifecycle_status COLLATE utf8mb4_unicode_ci AS lifecycle_status,
                'APPROVED' COLLATE utf8mb4_unicode_ci AS governance_status,
                1 AS mapping_eligible,
                0 AS deleted,
                '' COLLATE utf8mb4_unicode_ci AS control_origin,
                '' COLLATE utf8mb4_unicode_ci AS duplicate_group_key,
                1 AS is_eligible_sql,
                0 AS sort_bucket,
                CASE WHEN EXISTS (
                    SELECT 1 FROM cm_control_measure_map cmm_t
                    WHERE cmm_t.measure_id = mc.id
                      AND cmm_t.library_control_id = :target_cid_1
                      AND cmm_t.membership_status = 'ACTIVE'
                ) THEN 1 ELSE 0 END AS in_target_control,
                CASE WHEN EXISTS (
                    SELECT 1 FROM cm_control_measure_map cmm_a
                    WHERE cmm_a.measure_id = mc.id
                      AND cmm_a.membership_status = 'ACTIVE'
                ) THEN 1 ELSE 0 END AS has_any_active_map
            FROM cm_measure_catalog mc
            WHERE mc.source_origin = 'CATALOG'
              AND mc.lifecycle_status = 'approved'

            UNION ALL

            SELECT
                'LEGACY_CONTROL' COLLATE utf8mb4_unicode_ci AS source_origin,
                msm.measure_id AS measure_id,
                fc.id AS source_framework_control_id,
                lcr.id AS source_legacy_registry_id,
                COALESCE(NULLIF(TRIM(fc.control_number), ''), CONCAT('LEG-MSR-', fc.id)) COLLATE utf8mb4_unicode_ci AS display_code,
                COALESCE(fc.short_name, CONCAT('Legacy Control #', fc.id)) COLLATE utf8mb4_unicode_ci AS display_name,
                'preventive' COLLATE utf8mb4_unicode_ci AS measure_type,
                'normal' COLLATE utf8mb4_unicode_ci AS default_criticality,
                lcr.classification COLLATE utf8mb4_unicode_ci AS classification,
                lcr.lifecycle_status COLLATE utf8mb4_unicode_ci AS lifecycle_status,
                lcr.governance_status COLLATE utf8mb4_unicode_ci AS governance_status,
                lcr.mapping_eligible AS mapping_eligible,
                fc.deleted AS deleted,
                COALESCE(fc.control_origin, '') COLLATE utf8mb4_unicode_ci AS control_origin,
                COALESCE(lcr.duplicate_group_key, '') COLLATE utf8mb4_unicode_ci AS duplicate_group_key,
                CASE WHEN fc.deleted = 0
                      AND COALESCE(fc.control_origin, '') NOT IN ('cm_bridge', 'synthetic_target')
                      AND lcr.classification = 'BUSINESS'
                      AND lcr.lifecycle_status = 'ACTIVE'
                      AND lcr.governance_status = 'APPROVED'
                      AND lcr.mapping_eligible = 1
                     THEN 1 ELSE 0 END AS is_eligible_sql,
                CASE WHEN lcr.classification = 'BUSINESS' THEN 1
                     WHEN lcr.lifecycle_status = 'ACTIVE' THEN 2
                     ELSE 3 END AS sort_bucket,
                CASE WHEN msm.measure_id IS NOT NULL AND EXISTS (
                    SELECT 1 FROM cm_control_measure_map cmm_t2
                    WHERE cmm_t2.measure_id = msm.measure_id
                      AND cmm_t2.library_control_id = :target_cid_2
                      AND cmm_t2.membership_status = 'ACTIVE'
                ) THEN 1 ELSE 0 END AS in_target_control,
                CASE WHEN msm.measure_id IS NOT NULL AND EXISTS (
                    SELECT 1 FROM cm_control_measure_map cmm_a2
                    WHERE cmm_a2.measure_id = msm.measure_id
                      AND cmm_a2.membership_status = 'ACTIVE'
                ) THEN 1 ELSE 0 END AS has_any_active_map
            FROM framework_controls fc
            INNER JOIN cm_legacy_control_registry lcr ON lcr.framework_control_id = fc.id
            LEFT JOIN cm_measure_source_map msm ON msm.source_framework_control_id = fc.id
            WHERE fc.deleted = 0
        ";

        $where = ['1=1'];
        $params = [
            ':target_cid_1' => $controlId,
            ':target_cid_2' => $controlId,
        ];

        if ($sourceFilter !== 'ALL') {
            $where[] = 'u.source_origin = :src_filter';
            $params[':src_filter'] = $sourceFilter;
        }
        if ($eligFilter === 'eligible_only') {
            $where[] = 'u.is_eligible_sql = 1';
        } elseif ($eligFilter === 'not_eligible') {
            $where[] = 'u.is_eligible_sql = 0';
        }
        if ($mFilter === 'not_in_control') {
            $where[] = 'u.in_target_control = 0';
        } elseif ($mFilter === 'unassigned') {
            $where[] = 'u.has_any_active_map = 0';
        }
        if ($q !== '') {
            $qNum = ltrim($q, '#');
            $where[] = "(u.display_code LIKE :q1 COLLATE utf8mb4_unicode_ci
                      OR u.display_name LIKE :q2 COLLATE utf8mb4_unicode_ci
                      OR CAST(u.source_framework_control_id AS CHAR) = :q_exact_1
                      OR CAST(u.measure_id AS CHAR) = :q_exact_2)";
            $params[':q1'] = '%' . $q . '%';
            $params[':q2'] = '%' . $q . '%';
            $params[':q_exact_1'] = $qNum;
            $params[':q_exact_2'] = $qNum;
        }

        $whereSql = implode(' AND ', $where);

        $cntStmt = $db->prepare("SELECT COUNT(*) FROM ({$baseUnion}) u WHERE {$whereSql}");
        $cntStmt->execute($params);
        $total = (int) $cntStmt->fetchColumn();

        $dataStmt = $db->prepare(
            "SELECT u.*
             FROM ({$baseUnion}) u
             WHERE {$whereSql}
             ORDER BY u.sort_bucket ASC, u.display_code ASC, COALESCE(u.measure_id, u.source_framework_control_id) ASC
             LIMIT {$limit} OFFSET {$offset}"
        );
        $dataStmt->execute($params);
        $rawRows = $dataStmt->fetchAll(PDO::FETCH_ASSOC);

        $mIds = [];
        foreach ($rawRows as $r) {
            if (!empty($r['measure_id'])) {
                $mIds[] = (int) $r['measure_id'];
            }
        }
        $mIds = array_values(array_unique($mIds));

        $parentsByM = [];
        if ($mIds !== []) {
            $in = implode(',', $mIds);
            $pStmt = $db->query(
                "SELECT cmm.measure_id, cl.id AS control_pk, cl.control_id, cl.title
                 FROM cm_control_measure_map cmm
                 INNER JOIN ce_control_library cl ON cl.id = cmm.library_control_id
                 WHERE cmm.measure_id IN ({$in})
                   AND cmm.membership_status = 'ACTIVE'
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

        $rows = [];
        foreach ($rawRows as $r) {
            $isLegacy = ((string) $r['source_origin'] === 'LEGACY_CONTROL');
            $mid = !empty($r['measure_id']) ? (int) $r['measure_id'] : null;
            $fcId = !empty($r['source_framework_control_id']) ? (int) $r['source_framework_control_id'] : null;

            if ($isLegacy) {
                $eval = self::evaluateLegacyEligibility([
                    'framework_control_id' => $fcId,
                    'deleted' => (int) $r['deleted'],
                    'control_origin' => (string) $r['control_origin'],
                    'classification' => (string) $r['classification'],
                    'lcr_lifecycle' => (string) $r['lifecycle_status'],
                    'governance_status' => (string) $r['governance_status'],
                    'mapping_eligible' => (int) $r['mapping_eligible'],
                    'duplicate_group_key' => (string) $r['duplicate_group_key'],
                ], $canonicalByDup);
            } else {
                $eval = [
                    'eligible' => true,
                    'reason_code' => 'ELIGIBLE',
                    'reason_label' => 'Approved Catalog Measure',
                    'canonical_framework_control_id' => 0,
                    'is_duplicate_secondary' => false,
                ];
            }

            $rows[] = [
                'id' => $mid,
                'measure_id' => $mid,
                'source_origin' => (string) $r['source_origin'],
                'source_framework_control_id' => $fcId,
                'source_legacy_registry_id' => !empty($r['source_legacy_registry_id']) ? (int) $r['source_legacy_registry_id'] : null,
                'measure_code' => (string) $r['display_code'],
                'measure_name' => (string) $r['display_name'],
                'measure_type' => (string) $r['measure_type'],
                'default_criticality' => (string) $r['default_criticality'],
                'classification' => (string) $r['classification'],
                'lifecycle_status' => (string) $r['lifecycle_status'],
                'governance_status' => (string) $r['governance_status'],
                'mapping_eligible' => (int) $r['mapping_eligible'],
                'import_eligible' => $eval['eligible'],
                'eligibility_code' => $eval['reason_code'],
                'ineligibility_reason' => $eval['eligible'] ? null : $eval['reason_label'],
                'is_duplicate_secondary' => $eval['is_duplicate_secondary'],
                'canonical_framework_control_id' => $isLegacy ? $eval['canonical_framework_control_id'] : null,
                'is_materialized' => $mid !== null,
                'in_target_control' => ((int) $r['in_target_control']) === 1,
                'parent_controls' => $mid !== null ? ($parentsByM[$mid] ?? []) : [],
                'legacy_parent_count' => 0,
            ];
        }

        return [
            'total' => $total,
            'limit' => $limit,
            'offset' => $offset,
            'counts' => $counts,
            'control_families' => $controlFamilies,
            'rows' => $rows,
        ];
    }

    /**
     * Atomically validate eligibility and resolve/materialize a canonical Measure (`LEG-MSR-{canonical_id}`)
     * for an active Legacy Control source record inside an active DB transaction.
     *
     * @return array{measure_id:int,measure_code:string,canonical_framework_control_id:int,requested_framework_control_id:int,newly_materialized:bool}
     */
    public static function resolveOrBindLegacyMeasure(
        PDO $db,
        int $frameworkControlId,
        int $actorUserId,
        string $operationId
    ): array {
        if ($frameworkControlId <= 0) {
            throw new CmValidationException('Valid framework_control_id is required.');
        }
        if (!self::hasSchema($db)) {
            throw new CmValidationException('Measure provenance schema (Migration 147) is not initialized.');
        }

        $stmt = $db->prepare(
            "SELECT fc.id AS framework_control_id, fc.control_number, fc.short_name,
                    CONVERT(fc.description USING utf8mb4) AS description_text,
                    fc.deleted, fc.control_origin, fc.is_implicit,
                    lcr.id AS legacy_registry_id, lcr.source_type, lcr.classification,
                    lcr.lifecycle_status AS lcr_lifecycle, lcr.governance_status,
                    lcr.mapping_eligible, lcr.duplicate_group_key
             FROM framework_controls fc
             INNER JOIN cm_legacy_control_registry lcr ON lcr.framework_control_id = fc.id
             WHERE fc.id = :fcid
             LIMIT 1 FOR UPDATE"
        );
        $stmt->execute([':fcid' => $frameworkControlId]);
        $src = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$src) {
            throw new CmValidationException('Legacy Control source record not found in registry: #' . $frameworkControlId);
        }

        $canonicalByDup = self::loadCanonicalMapByDuplicateKey($db);
        $eval = self::evaluateLegacyEligibility($src, $canonicalByDup);
        if (!$eval['eligible']) {
            throw new CmValidationException(
                'Legacy Control #' . $frameworkControlId . ' is not eligible for Measure import: ' . $eval['reason_label']
            );
        }

        // DEC-ARCH-03: Always resolve duplicate aliases to the single canonical lowest framework_controls.id
        $canonicalFcId = (int) $eval['canonical_framework_control_id'];
        if ($canonicalFcId !== $frameworkControlId) {
            $cStmt = $db->prepare(
                "SELECT fc.id AS framework_control_id, fc.control_number, fc.short_name,
                        CONVERT(fc.description USING utf8mb4) AS description_text,
                        fc.deleted, fc.control_origin, fc.is_implicit,
                        lcr.id AS legacy_registry_id, lcr.source_type, lcr.classification,
                        lcr.lifecycle_status AS lcr_lifecycle, lcr.governance_status,
                        lcr.mapping_eligible, lcr.duplicate_group_key
                 FROM framework_controls fc
                 INNER JOIN cm_legacy_control_registry lcr ON lcr.framework_control_id = fc.id
                 WHERE fc.id = :cfcid
                 LIMIT 1 FOR UPDATE"
            );
            $cStmt->execute([':cfcid' => $canonicalFcId]);
            $canonSrc = $cStmt->fetch(PDO::FETCH_ASSOC);
            if (!$canonSrc) {
                throw new CmValidationException('Canonical Legacy Control #' . $canonicalFcId . ' not found.');
            }
            $src = $canonSrc;
        }

        // Check existing 1:1 provenance binding
        $bindStmt = $db->prepare(
            "SELECT msm.measure_id, mc.measure_code
             FROM cm_measure_source_map msm
             INNER JOIN cm_measure_catalog mc ON mc.id = msm.measure_id
             WHERE msm.source_framework_control_id = :cfcid
             LIMIT 1 FOR UPDATE"
        );
        $bindStmt->execute([':cfcid' => $canonicalFcId]);
        $existing = $bindStmt->fetch(PDO::FETCH_ASSOC);
        if ($existing) {
            return [
                'measure_id' => (int) $existing['measure_id'],
                'measure_code' => (string) $existing['measure_code'],
                'canonical_framework_control_id' => $canonicalFcId,
                'requested_framework_control_id' => $frameworkControlId,
                'newly_materialized' => false,
            ];
        }

        $measureCode = 'LEG-MSR-' . $canonicalFcId;
        $measureName = mb_substr(trim((string) ($src['short_name'] ?? ('Legacy Measure #' . $canonicalFcId))), 0, 255);
        $description = $src['description_text'] !== null ? (string) $src['description_text'] : null;
        $snapshot = json_encode([
            'framework_control_id' => $canonicalFcId,
            'legacy_registry_id' => (int) $src['legacy_registry_id'],
            'control_number' => $src['control_number'],
            'short_name' => $src['short_name'],
            'source_type' => $src['source_type'],
            'classification' => $src['classification'],
            'lifecycle_status' => $src['lcr_lifecycle'],
            'governance_status' => $src['governance_status'],
            'duplicate_group_key' => $src['duplicate_group_key'],
        ], JSON_UNESCAPED_UNICODE);

        try {
            $insMc = $db->prepare(
                "INSERT INTO cm_measure_catalog
                    (measure_code, measure_name, source_origin, description, measure_type,
                     default_criticality, version, effective_from, lifecycle_status,
                     created_by, approved_by, approved_at, row_version)
                 VALUES
                    (:code, :name, 'LEGACY_CONTROL', :desc, 'preventive',
                     'normal', 1, CURDATE(), 'approved',
                     :uid, :uid2, NOW(), 1)"
            );
            $insMc->execute([
                ':code' => $measureCode,
                ':name' => $measureName,
                ':desc' => $description,
                ':uid' => $actorUserId,
                ':uid2' => $actorUserId,
            ]);
            $newMeasureId = (int) $db->lastInsertId();

            $insMap = $db->prepare(
                "INSERT INTO cm_measure_source_map
                    (measure_id, source_framework_control_id, source_legacy_registry_id,
                     source_control_number, duplicate_group_key, source_snapshot_json,
                     sync_mode, bound_by)
                 VALUES
                    (:mid, :fcid, :lcrid, :cnum, :dkey, :snap, 'LIVE_OVERLAY', :uid)"
            );
            $insMap->execute([
                ':mid' => $newMeasureId,
                ':fcid' => $canonicalFcId,
                ':lcrid' => (int) $src['legacy_registry_id'],
                ':cnum' => $src['control_number'] !== null ? mb_substr((string) $src['control_number'], 0, 100) : null,
                ':dkey' => $src['duplicate_group_key'] ?: null,
                ':snap' => $snapshot,
                ':uid' => $actorUserId,
            ]);
            $bindId = (int) $db->lastInsertId();

            CmAuditService::record($db, 'MEASURE_SOURCE_BIND', $bindId, 'BIND_LEGACY_SOURCE', $actorUserId, null, [
                'measure_id' => $newMeasureId,
                'measure_code' => $measureCode,
                'canonical_framework_control_id' => $canonicalFcId,
                'requested_framework_control_id' => $frameworkControlId,
                'source_legacy_registry_id' => (int) $src['legacy_registry_id'],
                'source_control_number' => $src['control_number'],
            ], $operationId);

            return [
                'measure_id' => $newMeasureId,
                'measure_code' => $measureCode,
                'canonical_framework_control_id' => $canonicalFcId,
                'requested_framework_control_id' => $frameworkControlId,
                'newly_materialized' => true,
            ];
        } catch (PDOException $e) {
            if ((string) $e->getCode() === '23000') {
                // Concurrent first-bind won the race -> re-read canonical bound measure_id
                $bindStmt->execute([':cfcid' => $canonicalFcId]);
                $reread = $bindStmt->fetch(PDO::FETCH_ASSOC);
                if ($reread) {
                    return [
                        'measure_id' => (int) $reread['measure_id'],
                        'measure_code' => (string) $reread['measure_code'],
                        'canonical_framework_control_id' => $canonicalFcId,
                        'requested_framework_control_id' => $frameworkControlId,
                        'newly_materialized' => false,
                    ];
                }
            }
            throw $e;
        }
    }

    /**
     * Verify provenance integrity for an already-materialized LEGACY_CONTROL measure before re-import.
     * Fail-closed if provenance row is missing or underlying source is retired/deleted/ineligible.
     *
     * @return array{source_framework_control_id:int,source_control_number:?string}
     */
    public static function assertBoundLegacyMeasureEligible(PDO $db, int $measureId): array
    {
        $stmt = $db->prepare(
            "SELECT msm.source_framework_control_id, msm.source_control_number,
                    fc.deleted, fc.control_origin,
                    lcr.classification, lcr.lifecycle_status AS lcr_lifecycle,
                    lcr.governance_status, lcr.mapping_eligible, lcr.duplicate_group_key
             FROM cm_measure_source_map msm
             INNER JOIN framework_controls fc ON fc.id = msm.source_framework_control_id
             INNER JOIN cm_legacy_control_registry lcr ON lcr.id = msm.source_legacy_registry_id
             WHERE msm.measure_id = :mid
             LIMIT 1"
        );
        $stmt->execute([':mid' => $measureId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new CmValidationException(
                'Broken provenance integrity: Legacy-sourced Measure #' . $measureId . ' has no valid source record in cm_measure_source_map.'
            );
        }
        $eval = self::evaluateLegacyEligibility([
            'framework_control_id' => (int) $row['source_framework_control_id'],
            'deleted' => (int) $row['deleted'],
            'control_origin' => (string) ($row['control_origin'] ?? ''),
            'classification' => (string) $row['classification'],
            'lcr_lifecycle' => (string) $row['lcr_lifecycle'],
            'governance_status' => (string) $row['governance_status'],
            'mapping_eligible' => (int) $row['mapping_eligible'],
            'duplicate_group_key' => (string) ($row['duplicate_group_key'] ?? ''),
        ]);
        if (!$eval['eligible']) {
            throw new CmValidationException(
                'Legacy-sourced Measure #' . $measureId . ' (source #' . (int) $row['source_framework_control_id'] . ') is no longer eligible: ' . $eval['reason_label']
            );
        }
        return [
            'source_framework_control_id' => (int) $row['source_framework_control_id'],
            'source_control_number' => $row['source_control_number'] !== null ? (string) $row['source_control_number'] : null,
        ];
    }
}
