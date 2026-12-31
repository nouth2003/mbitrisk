<?php
declare(strict_types=1);

namespace Cm;

use PDO;
use PDOException;

require_once __DIR__ . '/CmAuditService.php';
require_once __DIR__ . '/CmScopeService.php';

/**
 * R7-W9: Authoritative Control Family & Enterprise Control Membership Service.
 *
 * Guarantees:
 * - Source Enterprise Controls (ce_control_library), Implementations, and Measures
 *   are NEVER duplicated or deleted by Family Import or Remove operations.
 * - M:N membership with database-enforced active_pair_key uniqueness (concurrent-safe).
 * - Every write runs inside a transaction and records immutable cm_audit_log events.
 */
final class CmControlFamilyService
{
    private static ?bool $schemaReadyCache = null;
    private static ?bool $fwMapReadyCache = null;
    private static ?bool $entityTypeColCache = null;
    private static ?bool $historicalColCache = null;

    public static function hasHistoricalColumn(PDO $db, bool $refresh = false): bool
    {
        if (!$refresh && self::$historicalColCache !== null) {
            return self::$historicalColCache;
        }
        try {
            $stmt = $db->query(
                "SELECT COUNT(*) FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE()
                   AND TABLE_NAME = 'ce_control_library'
                   AND COLUMN_NAME = 'is_historical'"
            );
            self::$historicalColCache = ($stmt && (int) $stmt->fetchColumn() === 1);
            return self::$historicalColCache;
        } catch (\Throwable $e) {
            return false;
        }
    }

    public static function hasEntityTypeColumn(PDO $db, bool $refresh = false): bool
    {
        if (!$refresh && self::$entityTypeColCache !== null) {
            return self::$entityTypeColCache;
        }
        try {
            $stmt = $db->query(
                "SELECT COUNT(*) FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE()
                   AND TABLE_NAME = 'ce_control_library'
                   AND COLUMN_NAME = 'control_entity_type'"
            );
            self::$entityTypeColCache = ($stmt && (int) $stmt->fetchColumn() === 1);
            return self::$entityTypeColCache;
        } catch (\Throwable $e) {
            return false;
        }
    }

    public static function hasSchema(PDO $db, bool $refresh = false): bool
    {
        if (!$refresh && self::$schemaReadyCache !== null) {
            return self::$schemaReadyCache;
        }
        try {
            $stmt = $db->query(
                "SELECT COUNT(*) FROM information_schema.tables
                 WHERE table_schema = DATABASE()
                   AND table_name IN ('cm_control_families', 'cm_control_family_map')"
            );
            $cnt = $stmt ? (int) $stmt->fetchColumn() : 0;
            self::$schemaReadyCache = ($cnt === 2);
            return self::$schemaReadyCache;
        } catch (\Throwable $e) {
            return false;
        }
    }

    public static function hasFrameworkMapSchema(PDO $db, bool $refresh = false): bool
    {
        if (!$refresh && self::$fwMapReadyCache !== null) {
            return self::$fwMapReadyCache;
        }
        try {
            $stmt = $db->query(
                "SELECT COUNT(*) FROM information_schema.tables
                 WHERE table_schema = DATABASE()
                   AND table_name IN ('cm_control_families', 'cm_control_family_framework_map')"
            );
            $cnt = $stmt ? (int) $stmt->fetchColumn() : 0;
            self::$fwMapReadyCache = ($cnt === 2);
            return self::$fwMapReadyCache;
        } catch (\Throwable $e) {
            return false;
        }
    }

    public static function resetSchemaCache(): void
    {
        self::$schemaReadyCache = null;
        self::$fwMapReadyCache = null;
        self::$entityTypeColCache = null;
        self::$historicalColCache = null;
    }

    /**
     * List Control Families with search, lifecycle filter, sorting, and pagination.
     *
     * @return array{total:int,limit:int,offset:int,rows:array<int,array<string,mixed>>}
     */
    public static function listFamilies(PDO $db, int $uid, array $filters = []): array
    {
        if (!CmScopeService::hasValidScope($db, $uid)) {
            throw new CmAuthorizationException('Scope violation: no valid RBAC scope assigned.');
        }
        if (!self::hasSchema($db)) {
            return ['total' => 0, 'limit' => 25, 'offset' => 0, 'rows' => []];
        }

        $where = ['1=1'];
        $params = [];

        $q = trim((string) ($filters['q'] ?? ''));
        if ($q !== '') {
            $where[] = '(cf.family_code LIKE :q OR cf.family_name LIKE :q OR cf.description LIKE :q)';
            $params[':q'] = '%' . $q . '%';
        }

        $status = strtolower(trim((string) ($filters['lifecycle_status'] ?? '')));
        if (in_array($status, ['active', 'inactive', 'archived'], true)) {
            $where[] = 'cf.lifecycle_status = :lstat';
            $params[':lstat'] = $status;
        } else {
            $where[] = "cf.lifecycle_status <> 'archived'";
        }

        $whereSql = implode(' AND ', $where);
        $limit = max(1, min(100, (int) ($filters['limit'] ?? 25)));
        $offset = max(0, (int) ($filters['offset'] ?? 0));

        $sortMap = [
            'family_code' => 'cf.family_code',
            'family_name' => 'cf.family_name',
            'member_cnt' => 'member_cnt',
            'updated_at' => 'COALESCE(cf.updated_at, cf.created_at)',
            'display_order' => 'cf.display_order',
        ];
        $sortKey = (string) ($filters['sort'] ?? 'family_code');
        $sortExpr = $sortMap[$sortKey] ?? 'cf.family_code';
        $dir = strtoupper(trim((string) ($filters['dir'] ?? 'ASC'))) === 'DESC' ? 'DESC' : 'ASC';

        $cntStmt = $db->prepare("SELECT COUNT(*) FROM cm_control_families cf WHERE {$whereSql}");
        $cntStmt->execute($params);
        $total = (int) $cntStmt->fetchColumn();

        $useFwMap = self::hasFrameworkMapSchema($db);
        $entJoinSql = "LEFT JOIN (
            SELECT cfm.family_id,
                   COUNT(DISTINCT cfm.enterprise_control_id) AS standardized_cnt,
                   COUNT(DISTINCT cmm.measure_id) AS ent_measure_cnt
            FROM cm_control_family_map cfm
            LEFT JOIN cm_control_measure_map cmm
                ON cmm.library_control_id = cfm.enterprise_control_id
               AND (cmm.effective_to IS NULL OR cmm.effective_to >= CURDATE())
            WHERE cfm.membership_status = 'ACTIVE'
            GROUP BY cfm.family_id
        ) me ON me.family_id = cf.id";

        $useDirectLegacyMsr = class_exists(CmLegacyMeasureMapService::class) && CmLegacyMeasureMapService::hasSchema($db);
        $legDirectMsrJoin = $useDirectLegacyMsr
            ? "LEFT JOIN cm_legacy_control_measure_map lcm
                    ON lcm.framework_control_id = fc.id
                   AND lcm.membership_status = 'ACTIVE'"
            : '';
        $legDirectMsrCnt = $useDirectLegacyMsr
            ? 'COUNT(DISTINCT lcm.measure_id) AS leg_direct_measure_cnt,'
            : '0 AS leg_direct_measure_cnt,';

        $legJoinSql = $useFwMap
            ? "LEFT JOIN (
                SELECT cffm.family_id,
                       COUNT(DISTINCT cffm.framework_control_id) AS legacy_cnt,
                       {$legDirectMsrCnt}
                       COUNT(DISTINCT CASE WHEN lem.mapping_status = 'APPROVED' THEN cmm_l.measure_id END) AS leg_measure_cnt
                FROM cm_control_family_framework_map cffm
                INNER JOIN framework_controls fc
                    ON fc.id = cffm.framework_control_id
                   AND fc.deleted = 0
                   AND COALESCE(fc.control_origin, '') <> 'cm_bridge'
                {$legDirectMsrJoin}
                LEFT JOIN cm_legacy_control_registry lcr ON lcr.framework_control_id = fc.id
                LEFT JOIN cm_legacy_enterprise_map lem ON lem.legacy_registry_id = lcr.id
                LEFT JOIN cm_control_measure_map cmm_l
                    ON cmm_l.library_control_id = lem.enterprise_control_id
                   AND (cmm_l.effective_to IS NULL OR cmm_l.effective_to >= CURDATE())
                WHERE cffm.membership_status = 'ACTIVE'
                GROUP BY cffm.family_id
            ) ml ON ml.family_id = cf.id"
            : '';

        $legacyCntExpr = $useFwMap ? 'COALESCE(ml.legacy_cnt, 0)' : '0';
        $legacyDirectMsrExpr = $useFwMap ? 'COALESCE(ml.leg_direct_measure_cnt, 0)' : '0';
        $crosswalkMsrExpr = $useFwMap ? 'COALESCE(ml.leg_measure_cnt, 0)' : '0';
        $memberCntExpr = $useFwMap
            ? '(COALESCE(me.standardized_cnt, 0) + COALESCE(ml.legacy_cnt, 0))'
            : 'COALESCE(me.standardized_cnt, 0)';
        $depMeasureExpr = $useFwMap
            ? '(COALESCE(me.ent_measure_cnt, 0) + COALESCE(ml.leg_direct_measure_cnt, 0) + COALESCE(ml.leg_measure_cnt, 0))'
            : 'COALESCE(me.ent_measure_cnt, 0)';

        $sql = "
            SELECT cf.id, cf.family_code, cf.family_name, cf.description, cf.lifecycle_status,
                   cf.owner_team_id, t.name AS owner_team_name,
                   cf.owner_user_id, u.name AS owner_user_name,
                   cf.display_order, cf.created_by, cf.updated_by,
                   cf.created_at, cf.updated_at, cf.row_version,
                   COALESCE(me.standardized_cnt, 0) AS standardized_cnt,
                   {$legacyCntExpr} AS legacy_cnt,
                   COALESCE(me.ent_measure_cnt, 0) AS enterprise_measure_cnt,
                   {$legacyDirectMsrExpr} AS legacy_measure_cnt,
                   {$crosswalkMsrExpr} AS crosswalk_measure_cnt,
                   {$memberCntExpr} AS member_cnt,
                   {$depMeasureExpr} AS dependent_measure_cnt
            FROM cm_control_families cf
            LEFT JOIN team t ON t.value = cf.owner_team_id
            LEFT JOIN user u ON u.value = cf.owner_user_id
            {$entJoinSql}
            {$legJoinSql}
            WHERE {$whereSql}
            ORDER BY {$sortExpr} {$dir}, cf.id ASC
            LIMIT {$limit} OFFSET {$offset}
        ";
        $stmt = $db->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // DEC-R3-06: Compute exact distinct union of measure_id across Enterprise + Legacy + Crosswalk per Family
        if ($rows !== []) {
            $famIds = array_map(static fn(array $r): int => (int) $r['id'], $rows);
            $inF = implode(',', $famIds);
            $unions = [
                "SELECT cfm.family_id, cmm.measure_id
                 FROM cm_control_family_map cfm
                 INNER JOIN ce_control_library ccl ON ccl.id = cfm.enterprise_control_id AND ccl.status = 'active'
                 INNER JOIN cm_control_measure_map cmm ON cmm.library_control_id = cfm.enterprise_control_id
                    AND (cmm.effective_to IS NULL OR cmm.effective_to >= CURDATE())
                 WHERE cfm.membership_status = 'ACTIVE' AND cfm.family_id IN ({$inF})",
            ];
            if ($useFwMap) {
                $unions[] =
                    "SELECT cffm.family_id, cmm.measure_id
                     FROM cm_control_family_framework_map cffm
                     INNER JOIN framework_controls fc ON fc.id = cffm.framework_control_id AND fc.deleted = 0
                     INNER JOIN cm_legacy_control_registry lcr ON lcr.framework_control_id = fc.id
                     INNER JOIN cm_legacy_enterprise_map lem ON lem.legacy_registry_id = lcr.id AND lem.mapping_status = 'APPROVED'
                     INNER JOIN cm_control_measure_map cmm ON cmm.library_control_id = lem.enterprise_control_id
                        AND (cmm.effective_to IS NULL OR cmm.effective_to >= CURDATE())
                     WHERE cffm.membership_status = 'ACTIVE' AND cffm.family_id IN ({$inF})";
                if (!class_exists(CmLegacyMeasureMapService::class) && is_file(__DIR__ . '/CmLegacyMeasureMapService.php')) {
                    require_once __DIR__ . '/CmLegacyMeasureMapService.php';
                }
                if (class_exists(CmLegacyMeasureMapService::class) && CmLegacyMeasureMapService::hasSchema($db)) {
                    $unions[] =
                        "SELECT cffm.family_id, lcm.measure_id
                         FROM cm_control_family_framework_map cffm
                         INNER JOIN framework_controls fc ON fc.id = cffm.framework_control_id AND fc.deleted = 0
                         INNER JOIN cm_legacy_control_measure_map lcm ON lcm.framework_control_id = fc.id
                            AND lcm.membership_status = 'ACTIVE'
                         WHERE cffm.membership_status = 'ACTIVE' AND cffm.family_id IN ({$inF})";
                }
            }
            $uSql = "SELECT family_id, COUNT(DISTINCT measure_id) AS distinct_cnt FROM (" . implode(" UNION ", $unions) . ") u GROUP BY family_id";
            $distinctByFam = [];
            $uStmt = $db->query($uSql);
            if ($uStmt) {
                foreach ($uStmt->fetchAll(PDO::FETCH_ASSOC) as $ur) {
                    $distinctByFam[(int) $ur['family_id']] = (int) $ur['distinct_cnt'];
                }
            }
            $scCodesByFam = [];
            $scStmt = $db->query(
                "SELECT cfm.family_id, ccl.control_id, ccl.title
                 FROM cm_control_family_map cfm
                 INNER JOIN ce_control_library ccl ON ccl.id = cfm.enterprise_control_id
                 WHERE cfm.membership_status = 'ACTIVE'
                   AND cfm.family_id IN ({$inF})
                   AND COALESCE(ccl.approval_status, 'approved') <> 'deprecated'
                   AND COALESCE(ccl.status, 'active') <> 'inactive'
                 ORDER BY ccl.control_id ASC"
            );
            if ($scStmt) {
                foreach ($scStmt->fetchAll(PDO::FETCH_ASSOC) as $sr) {
                    $scCodesByFam[(int) $sr['family_id']][] = [
                        'control_id' => (string) $sr['control_id'],
                        'title' => (string) ($sr['title'] ?? ''),
                    ];
                }
            }
            if ($useFwMap) {
                $fwStmt = $db->query(
                    "SELECT cffm.family_id,
                            COALESCE(NULLIF(TRIM(fc.control_number), ''), CONCAT('FC-', fc.id)) AS control_id,
                            fc.short_name AS title
                     FROM cm_control_family_framework_map cffm
                     INNER JOIN framework_controls fc
                         ON fc.id = cffm.framework_control_id
                        AND fc.deleted = 0
                        AND COALESCE(fc.control_origin, '') <> 'cm_bridge'
                     WHERE cffm.membership_status = 'ACTIVE'
                       AND cffm.family_id IN ({$inF})
                     ORDER BY control_id ASC"
                );
                if ($fwStmt) {
                    foreach ($fwStmt->fetchAll(PDO::FETCH_ASSOC) as $fr) {
                        $scCodesByFam[(int) $fr['family_id']][] = [
                            'control_id' => (string) $fr['control_id'],
                            'title' => (string) ($fr['title'] ?? ''),
                        ];
                    }
                }
            }
            foreach ($rows as &$r) {
                $fid = (int) $r['id'];
                $r['distinct_measure_cnt'] = $distinctByFam[$fid] ?? 0;
                $r['security_controls'] = $scCodesByFam[$fid] ?? [];
            }
            unset($r);
        }

        return [
            'total' => $total,
            'limit' => $limit,
            'offset' => $offset,
            'rows' => $rows,
        ];
    }

    /**
     * Get Control Family metadata and its active member Enterprise Controls.
     *
     * @return array{family:array<string,mixed>,controls:array<int,array<string,mixed>>,total_controls:int}
     */
    public static function getFamilyDetail(PDO $db, int $uid, int $familyId, array $filters = []): array
    {
        if (!CmScopeService::hasValidScope($db, $uid)) {
            throw new CmAuthorizationException('Scope violation: no valid RBAC scope assigned.');
        }
        if ($familyId <= 0) {
            throw new CmValidationException('Valid family_id is required.');
        }
        if (!self::hasSchema($db)) {
            throw new CmValidationException('Control Family schema is not initialized.');
        }

        $fStmt = $db->prepare(
            "SELECT cf.*, t.name AS owner_team_name, u.name AS owner_user_name
             FROM cm_control_families cf
             LEFT JOIN team t ON t.value = cf.owner_team_id
             LEFT JOIN user u ON u.value = cf.owner_user_id
             WHERE cf.id = :id LIMIT 1"
        );
        $fStmt->execute([':id' => $familyId]);
        $family = $fStmt->fetch(PDO::FETCH_ASSOC);
        if (!$family) {
            throw new CmValidationException('Control Family not found.');
        }

        $controls = [];
        if (self::hasFrameworkMapSchema($db)) {
            $legacyScopeSql = CmScopeService::legacyControlWhereSql($db, $uid, 'lcr');
            $where = [
                'cffm.family_id = :fid',
                "cffm.membership_status = 'ACTIVE'",
                'fc.deleted = 0',
                "COALESCE(fc.control_origin, '') <> 'cm_bridge'",
                "(lcr.id IS NULL OR ({$legacyScopeSql}))",
            ];
            $params = [':fid' => $familyId];

            $q = trim((string) ($filters['q'] ?? ''));
            if ($q !== '') {
                $where[] = '(fc.short_name LIKE :q OR fc.control_number LIKE :q OR fc.description LIKE :q OR CAST(fc.id AS CHAR) = :q_exact)';
                $params[':q'] = '%' . $q . '%';
                $params[':q_exact'] = $q;
            }

            $cStmt = $db->prepare(
                "SELECT cffm.id AS membership_id, cffm.membership_status, cffm.added_by, cffm.added_at,
                        fc.id AS framework_control_id, fc.control_number, fc.short_name, fc.description,
                        fc.control_status, fc.ce_design_percent, fc.de_l, fc.de_i,
                        u_own.name AS owner_name,
                        cc.name AS control_class_name,
                        lcr.lifecycle_status AS registry_lifecycle_status,
                        lcr.classification AS registry_classification,
                        (SELECT COUNT(*) FROM cm_legacy_enterprise_map lem
                         WHERE lem.legacy_registry_id = lcr.id AND lem.mapping_status = 'APPROVED') AS approved_ent_map_cnt
                 FROM cm_control_family_framework_map cffm
                 INNER JOIN framework_controls fc ON fc.id = cffm.framework_control_id
                 LEFT JOIN cm_legacy_control_registry lcr ON lcr.framework_control_id = fc.id
                 LEFT JOIN user u_own ON u_own.value = fc.control_owner
                 LEFT JOIN control_class cc ON cc.value = fc.control_class
                 WHERE " . implode(' AND ', $where) . "
                 ORDER BY fc.short_name ASC, fc.id ASC"
            );
            $cStmt->execute($params);
            $controls = $cStmt->fetchAll(PDO::FETCH_ASSOC);
        }

        return [
            'family' => $family,
            'controls' => $controls,
            'total_controls' => count($controls),
        ];
    }

    /**
     * List existing Control Measures (framework_controls, deleted=0, non-bridge — 1,803 controls)
     * as candidates for importing into a Control Family.
     * Annotates each control with in_target_family and existing_families (M:N aware).
     *
     * @return array{total:int,limit:int,offset:int,classes:array<int,array{id:int,name:string}>,rows:array<int,array<string,mixed>>}
     */
    public static function listImportCandidates(PDO $db, int $uid, int $familyId, array $filters = []): array
    {
        if (!CmScopeService::hasValidScope($db, $uid)) {
            throw new CmAuthorizationException('Scope violation: no valid RBAC scope assigned.');
        }
        if ($familyId <= 0) {
            throw new CmValidationException('Valid family_id is required.');
        }
        if (!self::hasFrameworkMapSchema($db)) {
            throw new CmValidationException('Control Family schema is not initialized.');
        }

        $chk = $db->prepare('SELECT id FROM cm_control_families WHERE id = :id LIMIT 1');
        $chk->execute([':id' => $familyId]);
        if (!$chk->fetchColumn()) {
            throw new CmValidationException('Control Family not found.');
        }

        $legacyScopeSql = CmScopeService::legacyControlWhereSql($db, $uid, 'lcr');
        $where = [
            'fc.deleted = 0',
            "COALESCE(fc.control_origin, '') NOT IN ('cm_bridge', 'synthetic_target')",
            "(lcr.id IS NULL OR UPPER(COALESCE(lcr.lifecycle_status, '')) NOT IN ('ARCHIVED', 'RETIRED'))",
            "(lcr.id IS NULL OR ({$legacyScopeSql}))",
        ];
        $params = [];

        $q = trim((string) ($filters['q'] ?? ''));
        if ($q !== '') {
            $where[] = '(fc.short_name LIKE :q OR fc.control_number LIKE :q OR fc.description LIKE :q OR CAST(fc.id AS CHAR) = :q_exact)';
            $params[':q'] = '%' . $q . '%';
            $params[':q_exact'] = $q;
        }

        $clsId = (int) ($filters['control_class'] ?? 0);
        if ($clsId > 0) {
            $where[] = 'fc.control_class = :cid';
            $params[':cid'] = $clsId;
        }

        $fwId = (int) ($filters['framework_id'] ?? 0);
        if ($fwId > 0) {
            $where[] = "EXISTS (
                SELECT 1 FROM framework_control_mappings fcm
                WHERE fcm.control_id = fc.id AND fcm.framework = :fwid
            )";
            $params[':fwid'] = $fwId;
        }

        $mFilter = strtolower(trim((string) ($filters['membership_filter'] ?? 'not_in_family')));
        if ($mFilter === 'not_in_family') {
            $where[] = "NOT EXISTS (
                SELECT 1 FROM cm_control_family_framework_map cffm_t
                WHERE cffm_t.framework_control_id = fc.id
                  AND cffm_t.family_id = :target_fid
                  AND cffm_t.membership_status = 'ACTIVE'
            )";
            $params[':target_fid'] = $familyId;
        } elseif ($mFilter === 'unassigned') {
            $where[] = "NOT EXISTS (
                SELECT 1 FROM cm_control_family_framework_map cffm_any
                WHERE cffm_any.framework_control_id = fc.id
                  AND cffm_any.membership_status = 'ACTIVE'
            )";
        }

        $whereSql = implode(' AND ', $where);
        $limit = max(1, min(100, (int) ($filters['limit'] ?? 50)));
        $offset = max(0, (int) ($filters['offset'] ?? 0));

        $cntStmt = $db->prepare(
            "SELECT COUNT(*)
             FROM framework_controls fc
             LEFT JOIN cm_legacy_control_registry lcr ON lcr.framework_control_id = fc.id
             WHERE {$whereSql}"
        );
        $cntStmt->execute($params);
        $total = (int) $cntStmt->fetchColumn();

        $stmt = $db->prepare(
            "SELECT fc.id, fc.control_number, fc.short_name, fc.control_status,
                    fc.ce_design_percent, u_own.name AS owner_name,
                    cc.name AS control_class_name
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

        $fcIds = array_map(static fn(array $r): int => (int) $r['id'], $rows);
        $familiesByFc = self::getActiveFamiliesByFrameworkControlIds($db, $fcIds);
        $fwsByFc = class_exists(CmLegacyMeasureMapService::class)
            ? CmLegacyMeasureMapService::getSourceFrameworksBatch($db, $fcIds)
            : [];

        foreach ($rows as &$r) {
            $fcId = (int) $r['id'];
            $fams = $familiesByFc[$fcId] ?? [];
            $inTarget = false;
            foreach ($fams as $f) {
                if ((int) $f['id'] === $familyId) {
                    $inTarget = true;
                    break;
                }
            }
            $r['in_target_family'] = $inTarget;
            $r['existing_families'] = $fams;
            $r['source_frameworks'] = $fwsByFc[$fcId] ?? [];
        }
        unset($r);

        $clsStmt = $db->query('SELECT value AS id, name FROM control_class ORDER BY name ASC');
        $classes = $clsStmt ? $clsStmt->fetchAll(PDO::FETCH_ASSOC) : [];
        $fwStmt = $db->query('SELECT value AS id, name FROM frameworks WHERE status = 1 ORDER BY name ASC');
        $frameworks = $fwStmt ? $fwStmt->fetchAll(PDO::FETCH_ASSOC) : [];

        return [
            'total' => $total,
            'limit' => $limit,
            'offset' => $offset,
            'classes' => $classes,
            'frameworks' => $frameworks,
            'rows' => $rows,
        ];
    }

    /**
     * List Standardized Enterprise Security Controls (ce_control_library) as candidates
     * for importing into a Control Family (M:N membership ONLY, never duplicates controls).
     *
     * @return array{total:int,limit:int,offset:int,classes:array<int,mixed>,rows:array<int,array<string,mixed>>}
     */
    public static function listEnterpriseImportCandidates(PDO $db, int $uid, int $familyId, array $filters = []): array
    {
        if (!CmScopeService::hasValidScope($db, $uid)) {
            throw new CmAuthorizationException('Scope violation: no valid RBAC scope assigned.');
        }
        if ($familyId <= 0) {
            throw new CmValidationException('Valid family_id is required.');
        }
        if (!self::hasSchema($db)) {
            throw new CmValidationException('Control Family schema is not initialized.');
        }

        $chk = $db->prepare('SELECT id, lifecycle_status FROM cm_control_families WHERE id = :id LIMIT 1');
        $chk->execute([':id' => $familyId]);
        $famRow = $chk->fetch(PDO::FETCH_ASSOC);
        if (!$famRow) {
            throw new CmValidationException('Control Family not found.');
        }
        if ((string) ($famRow['lifecycle_status'] ?? '') !== 'active') {
            throw new CmValidationException('Cannot load import candidates for an inactive or archived Control Family.');
        }

        $where = [
            "cl.status = 'active'",
            "COALESCE(cl.approval_status, 'approved') <> 'deprecated'",
        ];
        if (self::hasEntityTypeColumn($db)) {
            $where[] = "cl.control_entity_type = 'SECURITY_CONTROL'";
        }
        if (self::hasHistoricalColumn($db)) {
            $where[] = 'COALESCE(cl.is_historical, 0) = 0';
        }
        $params = [];

        $q = trim((string) ($filters['q'] ?? ''));
        if ($q !== '') {
            $where[] = '(cl.control_id LIKE :q OR cl.title LIKE :q OR cl.framework LIKE :q OR cl.domain LIKE :q OR CAST(cl.id AS CHAR) = :q_exact)';
            $params[':q'] = '%' . $q . '%';
            $params[':q_exact'] = $q;
        }

        $mFilter = strtolower(trim((string) ($filters['membership_filter'] ?? 'not_in_family')));
        if ($mFilter === 'not_in_family') {
            $where[] = "NOT EXISTS (
                SELECT 1 FROM cm_control_family_map cfm_t
                WHERE cfm_t.enterprise_control_id = cl.id
                  AND cfm_t.family_id = :target_fid
                  AND cfm_t.membership_status = 'ACTIVE'
            )";
            $params[':target_fid'] = $familyId;
        } elseif ($mFilter === 'unassigned') {
            $where[] = "NOT EXISTS (
                SELECT 1 FROM cm_control_family_map cfm_any
                WHERE cfm_any.enterprise_control_id = cl.id
                  AND cfm_any.membership_status = 'ACTIVE'
            )";
        }

        $whereSql = implode(' AND ', $where);
        $limit = max(1, min(100, (int) ($filters['limit'] ?? 50)));
        $offset = max(0, (int) ($filters['offset'] ?? 0));

        $cntStmt = $db->prepare("SELECT COUNT(*) FROM ce_control_library cl WHERE {$whereSql}");
        $cntStmt->execute($params);
        $total = (int) $cntStmt->fetchColumn();

        $stmt = $db->prepare(
            "SELECT cl.id, cl.control_id, cl.title, cl.framework, cl.domain,
                    cl.status, cl.approval_status,
                    (SELECT COUNT(*) FROM cm_control_measure_map cmm
                     WHERE cmm.library_control_id = cl.id
                       AND cmm.membership_status = 'ACTIVE') AS measure_count
             FROM ce_control_library cl
             WHERE {$whereSql}
             ORDER BY cl.control_id ASC, cl.id ASC
             LIMIT {$limit} OFFSET {$offset}"
        );
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $ecIds = array_map(static fn(array $r): int => (int) $r['id'], $rows);
        $familiesByEc = self::getActiveFamiliesByEnterpriseControlIds($db, $ecIds);

        foreach ($rows as &$r) {
            $ecId = (int) $r['id'];
            $fams = $familiesByEc[$ecId] ?? [];
            $inTarget = false;
            foreach ($fams as $f) {
                if ((int) $f['id'] === $familyId) {
                    $inTarget = true;
                    break;
                }
            }
            $r['in_target_family'] = $inTarget;
            $r['existing_families'] = $fams;
        }
        unset($r);

        return [
            'total' => $total,
            'limit' => $limit,
            'offset' => $offset,
            'classes' => [],
            'rows' => $rows,
        ];
    }

    /**
     * Shared batch helper: load active Control Families for a set of Control Measure IDs (framework_controls.id).
     *
     * @param int[] $frameworkControlIds
     * @return array<int, array<int, array<string, mixed>>>
     */
    public static function getActiveFamiliesByFrameworkControlIds(PDO $db, array $frameworkControlIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $frameworkControlIds), static fn(int $v): bool => $v > 0)));
        if ($ids === [] || !self::hasFrameworkMapSchema($db)) {
            return [];
        }
        $in = implode(',', $ids);
        $stmt = $db->query(
            "SELECT cffm.framework_control_id, cf.id, cf.family_code, cf.family_name,
                    cf.description, cf.lifecycle_status, cf.display_order
             FROM cm_control_family_framework_map cffm
             INNER JOIN cm_control_families cf ON cf.id = cffm.family_id
             WHERE cffm.framework_control_id IN ({$in})
               AND cffm.membership_status = 'ACTIVE'
             ORDER BY cf.display_order ASC, cf.family_code ASC, cf.id ASC"
        );
        $out = [];
        if ($stmt) {
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $fcId = (int) $r['framework_control_id'];
                $fid = (int) $r['id'];
                $out[$fcId][$fid] = [
                    'id' => $fid,
                    'family_code' => (string) $r['family_code'],
                    'family_name' => (string) $r['family_name'],
                    'description' => $r['description'] !== null ? (string) $r['description'] : null,
                    'lifecycle_status' => (string) $r['lifecycle_status'],
                ];
            }
        }
        foreach ($out as $fcId => $fams) {
            $out[$fcId] = array_values($fams);
        }
        return $out;
    }

    /**
     * Associate existing Control Measures (framework_controls) with a Control Family (membership ONLY).
     * Idempotent on duplicate / concurrent active pairs; never creates or mutates framework_controls.
     *
     * @param int[] $frameworkControlIds
     * @return array{family_id:int,added:int[],already_present:int[]}
     */
    public static function importFrameworkControlsToFamily(
        PDO $db,
        int $familyId,
        array $frameworkControlIds,
        int $actorUserId
    ): array {
        if (!CmScopeService::hasValidScope($db, $actorUserId)) {
            throw new CmAuthorizationException('Scope violation: no valid RBAC scope assigned.');
        }
        // R2 / DEC-ARCH-04: Legacy Controls must NOT be importable into Control Families.
        throw new CmValidationException(
            'Legacy Control import into Control Families is disabled (DEC-ARCH-04). Existing historical mappings in cm_control_family_framework_map are preserved as a read-only archive.'
        );
    }

    /**
     * @internal Retired legacy import helper retained for reference only (never invoked).
     */
    private static function retiredImportFrameworkControlsToFamily(
        PDO $db,
        int $familyId,
        array $frameworkControlIds,
        int $actorUserId
    ): array {
        if (!CmScopeService::hasValidScope($db, $actorUserId)) {
            throw new CmAuthorizationException('Scope violation: no valid RBAC scope assigned.');
        }
        if ($familyId <= 0) {
            throw new CmValidationException('Valid family_id is required.');
        }
        if (!self::hasFrameworkMapSchema($db)) {
            throw new CmValidationException('Control Family schema is not initialized.');
        }

        $cleanIds = [];
        foreach ($frameworkControlIds as $raw) {
            $id = (int) $raw;
            if ($id <= 0) {
                throw new CmValidationException('All framework_control_ids must be positive integers.');
            }
            $cleanIds[$id] = $id;
        }
        $cleanIds = array_values($cleanIds);
        if ($cleanIds === []) {
            throw new CmValidationException('Select at least one Control Measure to import.');
        }
        if (count($cleanIds) > 100) {
            throw new CmValidationException('Maximum 100 Control Measures per import batch.');
        }

        $startedTx = !$db->inTransaction();
        if ($startedTx) {
            $db->beginTransaction();
        }
        try {
            $fStmt = $db->prepare('SELECT id, family_code, lifecycle_status FROM cm_control_families WHERE id = :id FOR UPDATE');
            $fStmt->execute([':id' => $familyId]);
            $family = $fStmt->fetch(PDO::FETCH_ASSOC);
            if (!$family) {
                throw new CmValidationException('Control Family not found.');
            }
            if ((string) $family['lifecycle_status'] === 'archived') {
                throw new CmValidationException('Cannot import controls into an archived Control Family.');
            }

            $in = implode(',', $cleanIds);
            $fcStmt = $db->query(
                "SELECT fc.id, fc.short_name
                 FROM framework_controls fc
                 LEFT JOIN cm_legacy_control_registry lcr ON lcr.framework_control_id = fc.id
                 WHERE fc.id IN ({$in})
                   AND fc.deleted = 0
                   AND COALESCE(fc.control_origin, '') NOT IN ('cm_bridge', 'synthetic_target')
                   AND (lcr.id IS NULL OR UPPER(COALESCE(lcr.lifecycle_status, '')) NOT IN ('ARCHIVED', 'RETIRED'))"
            );
            $foundControls = [];
            if ($fcStmt) {
                foreach ($fcStmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                    $foundControls[(int) $r['id']] = (string) $r['short_name'];
                }
            }
            $missing = array_values(array_diff($cleanIds, array_keys($foundControls)));
            if ($missing !== []) {
                throw new CmValidationException('Invalid, deleted, archived, retired, or ineligible Legacy Control ID(s): ' . implode(', ', $missing));
            }

            $opId = CmAuditService::uuidV4();
            $insStmt = $db->prepare(
                "INSERT INTO cm_control_family_framework_map (family_id, framework_control_id, membership_status, added_by)
                 VALUES (:fid, :fcid, 'ACTIVE', :uid)"
            );

            $added = [];
            $alreadyPresent = [];
            foreach ($cleanIds as $fcId) {
                try {
                    $insStmt->execute([
                        ':fid' => $familyId,
                        ':fcid' => $fcId,
                        ':uid' => $actorUserId,
                    ]);
                    $mapId = (int) $db->lastInsertId();
                    $added[] = $fcId;
                    CmAuditService::record($db, 'CONTROL_FAMILY_MEASURE_MAP', $mapId, 'IMPORT_CONTROL_MEASURE', $actorUserId, null, [
                        'family_id' => $familyId,
                        'family_code' => $family['family_code'],
                        'framework_control_id' => $fcId,
                        'short_name' => $foundControls[$fcId],
                        'membership_status' => 'ACTIVE',
                    ], $opId);
                } catch (PDOException $e) {
                    if ((string) $e->getCode() === '23000') {
                        $alreadyPresent[] = $fcId;
                        continue;
                    }
                    throw $e;
                }
            }

            if ($startedTx) {
                $db->commit();
            }

            return [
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
     * Remove a Control Measure (framework_controls) from a Control Family (membership ONLY).
     * Preserves source framework_controls, Legacy mappings, Implementations, and Risk links.
     */
    public static function removeFrameworkControlFromFamily(
        PDO $db,
        int $familyId,
        int $frameworkControlId,
        int $actorUserId,
        string $reason = ''
    ): void {
        if (!CmScopeService::hasValidScope($db, $actorUserId)) {
            throw new CmAuthorizationException('Scope violation: no valid RBAC scope assigned.');
        }
        if ($familyId <= 0 || $frameworkControlId <= 0) {
            throw new CmValidationException('Valid family_id and framework_control_id are required.');
        }

        $reasonTrim = trim($reason);
        $reasonVal = $reasonTrim !== '' ? mb_substr($reasonTrim, 0, 1000) : null;

        $startedTx = !$db->inTransaction();
        if ($startedTx) {
            $db->beginTransaction();
        }
        try {
            $stmt = $db->prepare(
                "SELECT cffm.*, cf.family_code, fc.short_name
                 FROM cm_control_family_framework_map cffm
                 INNER JOIN cm_control_families cf ON cf.id = cffm.family_id
                 INNER JOIN framework_controls fc ON fc.id = cffm.framework_control_id
                 WHERE cffm.family_id = :fid
                   AND cffm.framework_control_id = :fcid
                   AND cffm.membership_status = 'ACTIVE'
                 LIMIT 1 FOR UPDATE"
            );
            $stmt->execute([':fid' => $familyId, ':fcid' => $frameworkControlId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                throw new CmValidationException('Active Control Family membership not found.');
            }

            $uStmt = $db->prepare(
                "UPDATE cm_control_family_framework_map
                 SET membership_status = 'REMOVED',
                     removed_by = :uid,
                     removed_at = NOW(),
                     removal_reason = :reason
                 WHERE id = :id AND membership_status = 'ACTIVE'"
            );
            $uStmt->execute([
                ':uid' => $actorUserId,
                ':reason' => $reasonVal,
                ':id' => (int) $row['id'],
            ]);

            CmAuditService::record($db, 'CONTROL_FAMILY_MEASURE_MAP', (int) $row['id'], 'REMOVE_CONTROL_MEASURE', $actorUserId, [
                'family_id' => $familyId,
                'family_code' => $row['family_code'],
                'framework_control_id' => $frameworkControlId,
                'short_name' => $row['short_name'],
                'membership_status' => 'ACTIVE',
            ], [
                'family_id' => $familyId,
                'family_code' => $row['family_code'],
                'framework_control_id' => $frameworkControlId,
                'short_name' => $row['short_name'],
                'membership_status' => 'REMOVED',
                'removal_reason' => $reasonVal,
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
     * Shared batch helper: load active Control Families for a set of Enterprise Control IDs.
     *
     * @param int[] $enterpriseControlIds
     * @return array<int, array<int, array<string, mixed>>>
     */
    public static function getActiveFamiliesByEnterpriseControlIds(PDO $db, array $enterpriseControlIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $enterpriseControlIds), static fn(int $v): bool => $v > 0)));
        if ($ids === [] || !self::hasSchema($db)) {
            return [];
        }
        $in = implode(',', $ids);
        $stmt = $db->query(
            "SELECT cfm.enterprise_control_id, cf.id, cf.family_code, cf.family_name,
                    cf.description, cf.lifecycle_status, cf.display_order
             FROM cm_control_family_map cfm
             INNER JOIN cm_control_families cf ON cf.id = cfm.family_id
             WHERE cfm.enterprise_control_id IN ({$in})
               AND cfm.membership_status = 'ACTIVE'
             ORDER BY cf.display_order ASC, cf.family_code ASC, cf.id ASC"
        );
        $out = [];
        if ($stmt) {
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $eid = (int) $r['enterprise_control_id'];
                $fid = (int) $r['id'];
                $out[$eid][$fid] = [
                    'id' => $fid,
                    'family_code' => (string) $r['family_code'],
                    'family_name' => (string) $r['family_name'],
                    'description' => $r['description'] !== null ? (string) $r['description'] : null,
                    'lifecycle_status' => (string) $r['lifecycle_status'],
                ];
            }
        }
        foreach ($out as $eid => $fams) {
            $out[$eid] = array_values($fams);
        }
        return $out;
    }

    /**
     * @return array<int, array{id:int,name:string}>
     */
    public static function listOwnerTeams(PDO $db): array
    {
        try {
            $stmt = $db->query('SELECT value AS id, name FROM team ORDER BY name ASC LIMIT 500');
            return $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
        } catch (\Throwable $e) {
            return [];
        }
    }

    public static function createFamily(PDO $db, array $data, int $actorUserId): int
    {
        if (!CmScopeService::hasValidScope($db, $actorUserId)) {
            throw new CmAuthorizationException('Scope violation: no valid RBAC scope assigned.');
        }
        if (!self::hasSchema($db)) {
            throw new CmValidationException('Control Family schema is not initialized.');
        }

        $code = strtoupper(trim((string) ($data['family_code'] ?? '')));
        $name = trim((string) ($data['family_name'] ?? ''));
        $desc = isset($data['description']) ? trim((string) $data['description']) : null;
        if ($desc === '') {
            $desc = null;
        }
        $status = strtolower(trim((string) ($data['lifecycle_status'] ?? 'active')));
        $ownerTeamId = (isset($data['owner_team_id']) && $data['owner_team_id'] !== '' && (int) $data['owner_team_id'] > 0)
            ? (int) $data['owner_team_id']
            : null;
        $ownerUserId = (isset($data['owner_user_id']) && $data['owner_user_id'] !== '' && (int) $data['owner_user_id'] > 0)
            ? (int) $data['owner_user_id']
            : null;
        $displayOrder = isset($data['display_order']) && $data['display_order'] !== '' ? (int) $data['display_order'] : 0;

        if ($code !== '' && !preg_match('/^[A-Z0-9][A-Z0-9._-]{1,63}$/', $code)) {
            throw new CmValidationException('family_code must be 2–64 characters (A-Z, 0-9, dot, underscore, hyphen).');
        }
        if (mb_strlen($name) < 2 || mb_strlen($name) > 255) {
            throw new CmValidationException('family_name must be between 2 and 255 characters.');
        }
        if (!in_array($status, ['active', 'inactive', 'archived'], true)) {
            throw new CmValidationException('Invalid lifecycle_status (allowed: active, inactive, archived).');
        }

        $startedTx = !$db->inTransaction();
        if ($startedTx) {
            $db->beginTransaction();
        }
        try {
            if ($code === '') {
                $code = CmCodeGeneratorService::nextControlFamilyCode($db, $actorUserId);
            }
            $stmt = $db->prepare(
                'INSERT INTO cm_control_families
                    (family_code, family_name, description, lifecycle_status, owner_team_id, owner_user_id, display_order, created_by, updated_by)
                 VALUES
                    (:code, :name, :desc, :status, :tid, :uid, :ord, :actor, :actor2)'
            );
            $stmt->execute([
                ':code' => $code,
                ':name' => $name,
                ':desc' => $desc,
                ':status' => $status,
                ':tid' => $ownerTeamId,
                ':uid' => $ownerUserId,
                ':ord' => $displayOrder,
                ':actor' => $actorUserId,
                ':actor2' => $actorUserId,
            ]);
            $id = (int) $db->lastInsertId();

            CmCodeGeneratorService::bindIssuedCodeEntity($db, $code, 'CONTROL_FAMILY', $id, $ownerTeamId, $actorUserId);

            CmAuditService::record($db, 'CONTROL_FAMILY', $id, 'CREATE', $actorUserId, null, [
                'family_code' => $code,
                'family_name' => $name,
                'lifecycle_status' => $status,
                'owner_team_id' => $ownerTeamId,
                'owner_user_id' => $ownerUserId,
            ]);

            if ($startedTx) {
                $db->commit();
            }
            return $id;
        } catch (PDOException $e) {
            if ($startedTx && $db->inTransaction()) {
                $db->rollBack();
            }
            if ((string) $e->getCode() === '23000') {
                throw new CmConflictException("Control Family code '{$code}' already exists.");
            }
            throw $e;
        } catch (\Throwable $e) {
            if ($startedTx && $db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
    }

    public static function updateFamily(
        PDO $db,
        int $familyId,
        array $data,
        int $actorUserId,
        int $expectedRowVersion
    ): void {
        if (!CmScopeService::hasValidScope($db, $actorUserId)) {
            throw new CmAuthorizationException('Scope violation: no valid RBAC scope assigned.');
        }
        if ($familyId <= 0 || $expectedRowVersion <= 0) {
            throw new CmValidationException('Valid family_id and row_version are required.');
        }

        $startedTx = !$db->inTransaction();
        if ($startedTx) {
            $db->beginTransaction();
        }
        try {
            $curStmt = $db->prepare('SELECT * FROM cm_control_families WHERE id = :id FOR UPDATE');
            $curStmt->execute([':id' => $familyId]);
            $before = $curStmt->fetch(PDO::FETCH_ASSOC);
            if (!$before) {
                throw new CmValidationException('Control Family not found.');
            }
            if ((int) $before['row_version'] !== $expectedRowVersion) {
                throw new CmConflictException('Stale row_version: Control Family was modified by another user.');
            }

            $existingCode = (string) $before['family_code'];
            $incomingCode = isset($data['family_code']) ? strtoupper(trim((string) $data['family_code'])) : $existingCode;
            if ($incomingCode !== '' && $incomingCode !== $existingCode) {
                throw new CmValidationException('family_code is immutable once created (GDR-05); changing Owner Team does not rewrite Family Code.');
            }
            $code = $existingCode;
            $name = isset($data['family_name']) ? trim((string) $data['family_name']) : (string) $before['family_name'];
            $desc = array_key_exists('description', $data) ? trim((string) $data['description']) : $before['description'];
            if ($desc === '') {
                $desc = null;
            }
            $status = isset($data['lifecycle_status'])
                ? strtolower(trim((string) $data['lifecycle_status']))
                : (string) $before['lifecycle_status'];
            $ownerTeamId = array_key_exists('owner_team_id', $data)
                ? (($data['owner_team_id'] !== '' && (int) $data['owner_team_id'] > 0) ? (int) $data['owner_team_id'] : null)
                : ($before['owner_team_id'] !== null ? (int) $before['owner_team_id'] : null);
            $displayOrder = array_key_exists('display_order', $data)
                ? (int) $data['display_order']
                : (int) $before['display_order'];

            if (!preg_match('/^[A-Z0-9][A-Z0-9._-]{1,63}$/', $code)) {
                throw new CmValidationException('family_code must be 2–64 characters (A-Z, 0-9, dot, underscore, hyphen).');
            }
            if (mb_strlen($name) < 2 || mb_strlen($name) > 255) {
                throw new CmValidationException('family_name must be between 2 and 255 characters.');
            }
            if (!in_array($status, ['active', 'inactive', 'archived'], true)) {
                throw new CmValidationException('Invalid lifecycle_status.');
            }

            // P4 Fail-Closed Archive Guard: block archiving a Family with active Security Control members.
            if ($status === 'archived' && (string) $before['lifecycle_status'] !== 'archived') {
                $entCntStmt = $db->prepare(
                    "SELECT COUNT(*) FROM cm_control_family_map WHERE family_id = :fid AND membership_status = 'ACTIVE'"
                );
                $entCntStmt->execute([':fid' => $familyId]);
                $activeEntCnt = (int) $entCntStmt->fetchColumn();

                $activeLegCnt = 0;
                if (self::hasFrameworkMapSchema($db)) {
                    $legCntStmt = $db->prepare(
                        "SELECT COUNT(*) FROM cm_control_family_framework_map WHERE family_id = :fid AND membership_status = 'ACTIVE'"
                    );
                    $legCntStmt->execute([':fid' => $familyId]);
                    $activeLegCnt = (int) $legCntStmt->fetchColumn();
                }

                $activeTotal = $activeEntCnt + $activeLegCnt;
                if ($activeTotal > 0) {
                    throw new CmValidationException(
                        "Cannot archive Control Family while {$activeTotal} active Security Control(s) remain attached ({$activeEntCnt} standardized, {$activeLegCnt} legacy). Detach all members first."
                    );
                }
            }

            $uStmt = $db->prepare(
                'UPDATE cm_control_families
                 SET family_code = :code,
                     family_name = :name,
                     description = :desc,
                     lifecycle_status = :status,
                     owner_team_id = :tid,
                     display_order = :ord,
                     updated_by = :actor,
                     row_version = row_version + 1
                 WHERE id = :id AND row_version = :rv'
            );
            $uStmt->execute([
                ':code' => $code,
                ':name' => $name,
                ':desc' => $desc,
                ':status' => $status,
                ':tid' => $ownerTeamId,
                ':ord' => $displayOrder,
                ':actor' => $actorUserId,
                ':id' => $familyId,
                ':rv' => $expectedRowVersion,
            ]);
            if ($uStmt->rowCount() === 0) {
                throw new CmConflictException('Concurrent modification detected while updating Control Family.');
            }

            CmAuditService::record($db, 'CONTROL_FAMILY', $familyId, 'UPDATE', $actorUserId, [
                'family_code' => $before['family_code'],
                'family_name' => $before['family_name'],
                'lifecycle_status' => $before['lifecycle_status'],
                'owner_team_id' => $before['owner_team_id'],
            ], [
                'family_code' => $code,
                'family_name' => $name,
                'lifecycle_status' => $status,
                'owner_team_id' => $ownerTeamId,
            ]);

            if ($startedTx) {
                $db->commit();
            }
        } catch (PDOException $e) {
            if ($startedTx && $db->inTransaction()) {
                $db->rollBack();
            }
            if ((string) $e->getCode() === '23000') {
                throw new CmConflictException('Control Family code already exists.');
            }
            throw $e;
        } catch (\Throwable $e) {
            if ($startedTx && $db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Delete an empty Control Family subject to strict fail-closed dependency validation.
     * Blocks deletion with HTTP 409 (CmConflictException) if any ACTIVE Legacy or Enterprise
     * Security Controls remain attached. If 0 active dependencies exist and historical REMOVED
     * audit rows exist, soft-archives the Family to preserve referential integrity; if completely
     * unreferenced, physically deletes the Family row.
     */
    public static function deleteFamily(PDO $db, int $familyId, int $actorUserId, string $reason = ''): void
    {
        if (!CmScopeService::hasValidScope($db, $actorUserId)) {
            throw new CmAuthorizationException('Scope violation: no valid RBAC scope assigned.');
        }
        if ($familyId <= 0) {
            throw new CmValidationException('Valid family_id is required.');
        }
        if (!self::hasSchema($db)) {
            throw new CmValidationException('Control Family schema is not initialized.');
        }

        $startedTx = !$db->inTransaction();
        if ($startedTx) {
            $db->beginTransaction();
        }
        try {
            $fStmt = $db->prepare('SELECT * FROM cm_control_families WHERE id = :id FOR UPDATE');
            $fStmt->execute([':id' => $familyId]);
            $before = $fStmt->fetch(PDO::FETCH_ASSOC);
            if (!$before) {
                throw new CmValidationException('Control Family not found.');
            }

            $entActStmt = $db->prepare("SELECT COUNT(*) FROM cm_control_family_map WHERE family_id = :fid AND membership_status = 'ACTIVE'");
            $entActStmt->execute([':fid' => $familyId]);
            $activeEnt = (int) $entActStmt->fetchColumn();

            $entAllStmt = $db->prepare('SELECT COUNT(*) FROM cm_control_family_map WHERE family_id = :fid');
            $entAllStmt->execute([':fid' => $familyId]);
            $totalEnt = (int) $entAllStmt->fetchColumn();

            $activeLeg = 0;
            $totalLeg = 0;
            if (self::hasFrameworkMapSchema($db)) {
                $legActStmt = $db->prepare("SELECT COUNT(*) FROM cm_control_family_framework_map WHERE family_id = :fid AND membership_status = 'ACTIVE'");
                $legActStmt->execute([':fid' => $familyId]);
                $activeLeg = (int) $legActStmt->fetchColumn();

                $legAllStmt = $db->prepare('SELECT COUNT(*) FROM cm_control_family_framework_map WHERE family_id = :fid');
                $legAllStmt->execute([':fid' => $familyId]);
                $totalLeg = (int) $legAllStmt->fetchColumn();
            }

            $activeTotal = $activeEnt + $activeLeg;
            if ($activeTotal > 0) {
                throw new CmConflictException(
                    "Cannot delete Control Family '{$before['family_code']}' while {$activeTotal} active Security Control(s) remain attached ({$activeLeg} legacy, {$activeEnt} enterprise). Remove all associations first."
                );
            }

            $reasonClean = trim($reason) !== '' ? trim($reason) : null;
            if (($totalEnt + $totalLeg) > 0) {
                $db->prepare(
                    "UPDATE cm_control_families
                     SET lifecycle_status = 'archived', updated_by = :actor, row_version = row_version + 1
                     WHERE id = :id"
                )->execute([':actor' => $actorUserId, ':id' => $familyId]);

                CmAuditService::record($db, 'CONTROL_FAMILY', $familyId, 'DELETE_ARCHIVE', $actorUserId, [
                    'family_code' => $before['family_code'],
                    'family_name' => $before['family_name'],
                    'lifecycle_status' => $before['lifecycle_status'],
                ], [
                    'lifecycle_status' => 'archived',
                    'reason' => $reasonClean,
                    'preserved_history_rows' => $totalEnt + $totalLeg,
                ]);
            } else {
                $db->prepare('DELETE FROM cm_control_families WHERE id = :id')->execute([':id' => $familyId]);

                CmAuditService::record($db, 'CONTROL_FAMILY', $familyId, 'DELETE', $actorUserId, [
                    'family_code' => $before['family_code'],
                    'family_name' => $before['family_name'],
                    'lifecycle_status' => $before['lifecycle_status'],
                ], [
                    'deleted' => true,
                    'reason' => $reasonClean,
                ]);
            }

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
     * Associate existing Enterprise Controls with a Control Family (membership ONLY).
     * Idempotent on duplicate / concurrent active pairs; never creates or mutates source controls.
     *
     * @param int[] $enterpriseControlIds
     * @return array{family_id:int,added:int[],already_present:int[]}
     */
    public static function importControlsToFamily(
        PDO $db,
        int $familyId,
        array $enterpriseControlIds,
        int $actorUserId
    ): array {
        if (!CmScopeService::hasValidScope($db, $actorUserId)) {
            throw new CmAuthorizationException('Scope violation: no valid RBAC scope assigned.');
        }
        if ($familyId <= 0) {
            throw new CmValidationException('Valid family_id is required.');
        }

        $cleanIds = [];
        foreach ($enterpriseControlIds as $raw) {
            $id = (int) $raw;
            if ($id <= 0) {
                throw new CmValidationException('All enterprise_control_ids must be positive integers.');
            }
            $cleanIds[$id] = $id;
        }
        $cleanIds = array_values($cleanIds);
        if ($cleanIds === []) {
            throw new CmValidationException('Select at least one Enterprise Control to import.');
        }
        if (count($cleanIds) > 100) {
            throw new CmValidationException('Maximum 100 Enterprise Controls per import batch.');
        }

        $startedTx = !$db->inTransaction();
        if ($startedTx) {
            $db->beginTransaction();
        }
        try {
            $fStmt = $db->prepare('SELECT id, family_code, lifecycle_status FROM cm_control_families WHERE id = :id FOR UPDATE');
            $fStmt->execute([':id' => $familyId]);
            $family = $fStmt->fetch(PDO::FETCH_ASSOC);
            if (!$family) {
                throw new CmValidationException('Control Family not found.');
            }
            if ((string) $family['lifecycle_status'] !== 'active') {
                throw new CmValidationException('Cannot import Security Controls into an inactive or archived Control Family.');
            }

            // R1 / DEC-CM01-01 / DEC-CM01-03: Validate ALL submitted controls are active non-historical SECURITY_CONTROL
            $hasEntityCol = self::hasEntityTypeColumn($db);
            $hasHistCol = self::hasHistoricalColumn($db);
            $in = implode(',', $cleanIds);
            $extraCols = ($hasEntityCol ? ', control_entity_type' : '') . ($hasHistCol ? ', is_historical' : '');
            $ecSql = "SELECT id, control_id, status, approval_status{$extraCols} FROM ce_control_library WHERE id IN ({$in})";
            $ecStmt = $db->query($ecSql);
            $foundControls = [];
            $ineligible = [];
            $wrongEntity = [];
            $historicalControls = [];
            if ($ecStmt) {
                foreach ($ecStmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                    $cid = (int) $r['id'];
                    $foundControls[$cid] = (string) $r['control_id'];
                    if ($hasEntityCol && (string) ($r['control_entity_type'] ?? '') !== 'SECURITY_CONTROL') {
                        $wrongEntity[] = (string) $r['control_id'] . ' (' . (string) ($r['control_entity_type'] ?? 'UNKNOWN') . ')';
                    } elseif ($hasHistCol && (int) ($r['is_historical'] ?? 0) === 1) {
                        $historicalControls[] = (string) $r['control_id'] . ' (#' . $cid . ')';
                    } elseif ((string) ($r['status'] ?? 'active') !== 'active' || (string) ($r['approval_status'] ?? 'approved') === 'deprecated') {
                        $ineligible[] = (string) $r['control_id'] . ' (#' . $cid . ')';
                    }
                }
            }
            $missing = array_values(array_diff($cleanIds, array_keys($foundControls)));
            if ($missing !== []) {
                throw new CmValidationException('Invalid Security Control ID(s): ' . implode(', ', $missing));
            }
            if ($wrongEntity !== []) {
                throw new CmValidationException('Only Security Controls (SECURITY_CONTROL) may be imported into a Control Family; Enterprise Controls are rejected (R1/DEC-CM01-01): ' . implode(', ', $wrongEntity));
            }
            if ($historicalControls !== []) {
                throw new CmValidationException('Historical Security Control(s) cannot be imported into active Control Families (DEC-CM01-03 Option C): ' . implode(', ', $historicalControls));
            }
            if ($ineligible !== []) {
                throw new CmValidationException('Cannot import inactive or deprecated Security Control(s) into a Control Family: ' . implode(', ', $ineligible));
            }

            $opId = CmAuditService::uuidV4();
            $insStmt = $db->prepare(
                "INSERT INTO cm_control_family_map (family_id, enterprise_control_id, membership_status, added_by)
                 VALUES (:fid, :ecid, 'ACTIVE', :uid)"
            );

            $added = [];
            $alreadyPresent = [];
            foreach ($cleanIds as $ecid) {
                try {
                    $insStmt->execute([
                        ':fid' => $familyId,
                        ':ecid' => $ecid,
                        ':uid' => $actorUserId,
                    ]);
                    $mapId = (int) $db->lastInsertId();
                    $added[] = $ecid;
                    CmAuditService::record($db, 'CONTROL_FAMILY_MAP', $mapId, 'IMPORT_CONTROL', $actorUserId, null, [
                        'family_id' => $familyId,
                        'family_code' => $family['family_code'],
                        'enterprise_control_id' => $ecid,
                        'enterprise_code' => $foundControls[$ecid],
                        'membership_status' => 'ACTIVE',
                    ], $opId);
                } catch (PDOException $e) {
                    // Duplicate active_pair_key (concurrent or repeat import) -> idempotent skip
                    if ((string) $e->getCode() === '23000') {
                        $alreadyPresent[] = $ecid;
                        continue;
                    }
                    throw $e;
                }
            }

            if ($startedTx) {
                $db->commit();
            }

            return [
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
     * Remove an Enterprise Control from a Control Family (membership ONLY).
     * Preserves source ce_control_library, Implementations, Measures, Assessments, Evidence, and Mappings.
     */
    public static function removeControlFromFamily(
        PDO $db,
        int $familyId,
        int $enterpriseControlId,
        int $actorUserId,
        string $reason = ''
    ): void {
        if (!CmScopeService::hasValidScope($db, $actorUserId)) {
            throw new CmAuthorizationException('Scope violation: no valid RBAC scope assigned.');
        }
        if ($familyId <= 0 || $enterpriseControlId <= 0) {
            throw new CmValidationException('Valid family_id and enterprise_control_id are required.');
        }

        $reasonTrim = trim($reason);
        $reasonVal = $reasonTrim !== '' ? mb_substr($reasonTrim, 0, 1000) : null;

        $startedTx = !$db->inTransaction();
        if ($startedTx) {
            $db->beginTransaction();
        }
        try {
            $stmt = $db->prepare(
                "SELECT cfm.*, cf.family_code, cl.control_id AS enterprise_code
                 FROM cm_control_family_map cfm
                 INNER JOIN cm_control_families cf ON cf.id = cfm.family_id
                 INNER JOIN ce_control_library cl ON cl.id = cfm.enterprise_control_id
                 WHERE cfm.family_id = :fid
                   AND cfm.enterprise_control_id = :ecid
                   AND cfm.membership_status = 'ACTIVE'
                 LIMIT 1 FOR UPDATE"
            );
            $stmt->execute([':fid' => $familyId, ':ecid' => $enterpriseControlId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                throw new CmValidationException('Active Control Family membership not found.');
            }

            $uStmt = $db->prepare(
                "UPDATE cm_control_family_map
                 SET membership_status = 'REMOVED',
                     removed_by = :uid,
                     removed_at = NOW(),
                     removal_reason = :reason
                 WHERE id = :id AND membership_status = 'ACTIVE'"
            );
            $uStmt->execute([
                ':uid' => $actorUserId,
                ':reason' => $reasonVal,
                ':id' => (int) $row['id'],
            ]);

            CmAuditService::record($db, 'CONTROL_FAMILY_MAP', (int) $row['id'], 'REMOVE_CONTROL', $actorUserId, [
                'family_id' => $familyId,
                'family_code' => $row['family_code'],
                'enterprise_control_id' => $enterpriseControlId,
                'enterprise_code' => $row['enterprise_code'],
                'membership_status' => 'ACTIVE',
            ], [
                'family_id' => $familyId,
                'family_code' => $row['family_code'],
                'enterprise_control_id' => $enterpriseControlId,
                'enterprise_code' => $row['enterprise_code'],
                'membership_status' => 'REMOVED',
                'removal_reason' => $reasonVal,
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
}
