<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/bootstrap.php';

use Cm\CmAuthorizationException;
use Cm\CmCatalogService;
use Cm\CmCanonicalJsonService;
use Cm\CmCodeGeneratorService;
use Cm\CmConflictException;
use Cm\CmControlFamilyService;
use Cm\CmControlOwnershipService;
use Cm\CmFeatureDisabledException;
use Cm\CmHierarchyImportService;
use Cm\CmImplementationService;
use Cm\CmImportV2FeatureGate;
use Cm\CmLegacyControlService;
use Cm\CmLegacyCutoverGuard;
use Cm\CmLegacyMeasureMapService;
use Cm\CmScopeService;
use Cm\CmTraceabilityService;
use Cm\CmValidationException;
use CmUi as UI;

$uid = UI\initSession(true);
$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$resource = trim((string) ($_GET['resource'] ?? 'catalog'));

$db = db_open();
try {
    if ($method === 'GET') {
        UI\requireApiAccess($uid, $resource === 'audit' ? 'cm.reports.cross_center' : 'cm.catalog.view');
        if ($resource === 'catalog') {
            $rows = $db->query('SELECT id, control_id, title, framework, domain, version, approval_status, status, row_version, created_by FROM ce_control_library ORDER BY control_id LIMIT 200')->fetchAll(PDO::FETCH_ASSOC);
            UI\jsonOut(['ok' => true, 'data' => $rows]);
        } elseif ($resource === 'catalog_summary') {
            // GOV-CM-07: Scoped summary for /governance/index.php Enterprise Controls tab
            $implScopeSql = CmScopeService::implementationWhereSql($db, $uid, 'ci');
            $riskScopeSql = CmScopeService::riskWhereSql($db, $uid, 'r');
            $q = trim((string) ($_GET['q'] ?? ''));
            $fw = trim((string) ($_GET['framework'] ?? ''));
            $appStatus = trim((string) ($_GET['approval_status'] ?? ''));
            $familyFilterRaw = trim((string) ($_GET['family_id'] ?? ''));
            $entityTypeFilter = strtoupper(trim((string) ($_GET['entity_type'] ?? '')));
            $includeHistorical = ((string) ($_GET['include_historical'] ?? '0')) === '1';
            $hasEntityCol = CmControlFamilyService::hasEntityTypeColumn($db);
            $hasHistCol = CmControlFamilyService::hasHistoricalColumn($db);

            $where = ['1=1'];
            $params = [];
            if ($entityTypeFilter !== '' && !in_array($entityTypeFilter, ['SECURITY_CONTROL', 'ENTERPRISE_CONTROL'], true)) {
                UI\jsonOut(['ok' => false, 'error' => 'Invalid entity_type parameter. Must be SECURITY_CONTROL or ENTERPRISE_CONTROL (DEC-CM01-01).'], 422);
            }
            if ($hasEntityCol && in_array($entityTypeFilter, ['SECURITY_CONTROL', 'ENTERPRISE_CONTROL'], true)) {
                $where[] = 'c.control_entity_type = :etype';
                $params[':etype'] = $entityTypeFilter;
            }
            if ($hasHistCol && $entityTypeFilter === 'SECURITY_CONTROL' && !$includeHistorical) {
                $where[] = 'COALESCE(c.is_historical, 0) = 0';
            }
            if ($q !== '') {
                $where[] = '(c.control_id LIKE :q OR c.title LIKE :q OR c.domain LIKE :q)';
                $params[':q'] = '%' . $q . '%';
            }
            if ($fw !== '') {
                $where[] = 'c.framework = :fw';
                $params[':fw'] = $fw;
            }
            if ($appStatus !== '') {
                $where[] = 'c.approval_status = :as';
                $params[':as'] = $appStatus;
            } elseif ($entityTypeFilter === 'SECURITY_CONTROL') {
                $where[] = "COALESCE(c.approval_status, 'approved') <> 'deprecated' AND COALESCE(c.status, 'active') <> 'inactive'";
            }
            if ($familyFilterRaw !== '' && CmControlFamilyService::hasSchema($db)) {
                if (strtolower($familyFilterRaw) === 'unassigned') {
                    $where[] = "NOT EXISTS (SELECT 1 FROM cm_control_family_map cfm WHERE cfm.enterprise_control_id = c.id AND cfm.membership_status = 'ACTIVE')";
                } elseif (ctype_digit($familyFilterRaw) && (int) $familyFilterRaw > 0) {
                    $where[] = "EXISTS (SELECT 1 FROM cm_control_family_map cfm WHERE cfm.enterprise_control_id = c.id AND cfm.family_id = :fid AND cfm.membership_status = 'ACTIVE')";
                    $params[':fid'] = (int) $familyFilterRaw;
                }
            }
            $entityColSelect = $hasEntityCol ? 'c.control_entity_type,' : "'ENTERPRISE_CONTROL' AS control_entity_type,";
            $histColSelect = $hasHistCol ? 'c.is_historical,' : '0 AS is_historical,';
            $sql = "SELECT c.id, c.control_id, c.title, c.framework, c.domain, c.status, c.version,
                           {$entityColSelect}
                           {$histColSelect}
                           c.approval_status, c.created_by, c.row_version,
                           (SELECT COUNT(*) FROM cm_control_measure_map m WHERE m.library_control_id = c.id AND m.membership_status = 'ACTIVE') AS measure_cnt,
                           (SELECT COUNT(*) FROM cm_control_implementations ci WHERE ci.library_control_id = c.id AND ({$implScopeSql})) AS impl_cnt,
                           (SELECT COUNT(DISTINCT rcm.risk_id)
                            FROM cm_risk_control_mappings rcm
                            INNER JOIN risks r ON r.id = rcm.risk_id
                            INNER JOIN cm_control_implementations ci ON ci.id = rcm.implementation_id
                            WHERE rcm.library_control_id = c.id AND rcm.workflow_status <> 'retired'
                              AND ({$riskScopeSql}) AND ({$implScopeSql})) AS risk_cnt,
                           (SELECT ca.final_oce_l
                            FROM cm_control_assessments ca
                            INNER JOIN cm_control_implementations ci ON ci.id = ca.implementation_id
                            WHERE ci.library_control_id = c.id AND ca.workflow_status = 'approved' AND ({$implScopeSql})
                            ORDER BY ca.id DESC LIMIT 1) AS latest_oce_l,
                           (SELECT ca.final_oce_i
                            FROM cm_control_assessments ca
                            INNER JOIN cm_control_implementations ci ON ci.id = ca.implementation_id
                            WHERE ci.library_control_id = c.id AND ca.workflow_status = 'approved' AND ({$implScopeSql})
                            ORDER BY ca.id DESC LIMIT 1) AS latest_oce_i,
                           (SELECT CASE WHEN ca.gate_l IS NOT NULL OR ca.gate_i IS NOT NULL THEN 1 ELSE 0 END
                            FROM cm_control_assessments ca
                            INNER JOIN cm_control_implementations ci ON ci.id = ca.implementation_id
                            WHERE ci.library_control_id = c.id AND ca.workflow_status = 'approved' AND ({$implScopeSql})
                            ORDER BY ca.id DESC LIMIT 1) AS gate_triggered
                    FROM ce_control_library c
                    WHERE " . implode(' AND ', $where) . "
                    ORDER BY c.control_id ASC LIMIT 500";
            $stmt = $db->prepare($sql);
            $stmt->execute($params);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

            // P5: Attach active Control Families via batched IN query (zero M:N join on OCE/Measures/Impls/Risks)
            $entIds = array_map(static fn(array $r): int => (int) $r['id'], $rows);
            $famsByEnt = CmControlFamilyService::getActiveFamiliesByEnterpriseControlIds($db, $entIds);
            $ownersByEnt = CmControlOwnershipService::getOwnershipStatesBatch($db, $entIds);
            $ownerFilter = strtoupper(trim((string) ($_GET['ownership_status'] ?? '')));
            foreach ($rows as &$r) {
                $cid = (int) $r['id'];
                $r['families'] = $famsByEnt[$cid] ?? [];
                $ow = $ownersByEnt[$cid] ?? ['ownership_status' => 'OWNERSHIP_PENDING', 'primary_team' => null, 'supporting_teams' => []];
                $r['ownership_status'] = $ow['ownership_status'];
                $r['primary_team'] = $ow['primary_team'];
                $r['supporting_teams'] = $ow['supporting_teams'];
            }
            unset($r);
            if ($ownerFilter === 'OWNERSHIP_PENDING' || $ownerFilter === 'OWNERSHIP_ACTIVE') {
                $rows = array_values(array_filter($rows, static fn(array $r): bool => ($r['ownership_status'] ?? '') === $ownerFilter));
            }

            $availableFamilies = [];
            if (CmControlFamilyService::hasSchema($db)) {
                $afStmt = $db->query("SELECT id, family_code, family_name, lifecycle_status FROM cm_control_families WHERE lifecycle_status <> 'archived' ORDER BY display_order ASC, family_code ASC");
                if ($afStmt) {
                    $availableFamilies = $afStmt->fetchAll(PDO::FETCH_ASSOC);
                }
            }
            $availableTeams = $db->query('SELECT value AS id, name FROM team ORDER BY name ASC')->fetchAll(PDO::FETCH_ASSOC);

            UI\jsonOut([
                'ok' => true,
                'data' => $rows,
                'available_families' => $availableFamilies,
                'available_teams' => $availableTeams,
                'can_manage' => \rbac_can($uid, 'cm.catalog.manage'),
                'can_approve' => \rbac_can($uid, 'cm.catalog.approve'),
                'current_uid' => $uid,
            ]);
        } elseif ($resource === 'control_detail') {
            $id = (int) ($_GET['id'] ?? 0);
            if ($id <= 0) {
                UI\jsonOut(['ok' => false, 'error' => 'Control id required'], 400);
            }
            $cStmt = $db->prepare('SELECT id, control_id, title, description, control_objective, framework, domain, control_type, status, version, effective_from, approval_status, created_by, approved_by, approved_at, row_version FROM ce_control_library WHERE id = :id LIMIT 1');
            $cStmt->execute([':id' => $id]);
            $ctrl = $cStmt->fetch(PDO::FETCH_ASSOC);
            if (!$ctrl) {
                UI\jsonOut(['ok' => false, 'error' => 'Control not found'], 404);
            }
            $implScopeSql = CmScopeService::implementationWhereSql($db, $uid, 'ci');
            $riskScopeSql = CmScopeService::riskWhereSql($db, $uid, 'r');

            $hasProv = \Cm\CmMeasureSourceService::hasSchema($db);
            $mSql = $hasProv
                ? "SELECT cmm.id, cmm.measure_id, cmm.version, cmm.effective_from, cmm.display_order,
                          mc.measure_code, mc.measure_name, mc.measure_type, mc.source_origin,
                          msm.source_framework_control_id, msm.source_control_number,
                          cmm.criticality, cmm.weight_l, cmm.weight_i, cmm.is_mandatory
                   FROM cm_control_measure_map cmm
                   INNER JOIN cm_measure_catalog mc ON mc.id = cmm.measure_id
                   LEFT JOIN cm_measure_source_map msm ON msm.measure_id = cmm.measure_id
                   WHERE cmm.library_control_id = :id
                     AND cmm.membership_status = 'ACTIVE'
                   ORDER BY cmm.display_order ASC, cmm.id ASC"
                : "SELECT cmm.id, cmm.measure_id, cmm.version, cmm.effective_from, cmm.display_order,
                          mc.measure_code, mc.measure_name, mc.measure_type, 'CATALOG' AS source_origin,
                          NULL AS source_framework_control_id, NULL AS source_control_number,
                          cmm.criticality, cmm.weight_l, cmm.weight_i, cmm.is_mandatory
                   FROM cm_control_measure_map cmm
                   INNER JOIN cm_measure_catalog mc ON mc.id = cmm.measure_id
                   WHERE cmm.library_control_id = :id
                     AND cmm.membership_status = 'ACTIVE'
                   ORDER BY cmm.display_order ASC, cmm.id ASC";
            $mStmt = $db->prepare($mSql);
            $mStmt->execute([':id' => $id]);

            $mhStmt = $db->prepare(
                "SELECT cmm.id, cmm.measure_id, cmm.version, cmm.membership_status,
                        cmm.effective_from, cmm.effective_to, cmm.removed_by, cmm.removed_at, cmm.removal_reason,
                        mc.measure_code, mc.measure_name
                 FROM cm_control_measure_map cmm
                 INNER JOIN cm_measure_catalog mc ON mc.id = cmm.measure_id
                 WHERE cmm.library_control_id = :id
                   AND cmm.membership_status = 'REMOVED'
                 ORDER BY cmm.removed_at DESC, cmm.id DESC
                 LIMIT 100"
            );
            $mhStmt->execute([':id' => $id]);

            $iStmt = $db->prepare(
                "SELECT ci.id, ci.scope_type, ci.scope_id, ci.primary_team_id, ci.framework_control_id, ci.status, ci.assessment_cycle,
                        t.name AS primary_team_name,
                        (SELECT ca.final_oce_l FROM cm_control_assessments ca WHERE ca.implementation_id = ci.id AND ca.workflow_status = 'approved' ORDER BY ca.id DESC LIMIT 1) AS final_oce_l,
                        (SELECT ca.final_oce_i FROM cm_control_assessments ca WHERE ca.implementation_id = ci.id AND ca.workflow_status = 'approved' ORDER BY ca.id DESC LIMIT 1) AS final_oce_i,
                        (SELECT ca.gate_l FROM cm_control_assessments ca WHERE ca.implementation_id = ci.id AND ca.workflow_status = 'approved' ORDER BY ca.id DESC LIMIT 1) AS gate_l
                 FROM cm_control_implementations ci
                 LEFT JOIN team t ON t.value = ci.primary_team_id
                 WHERE ci.library_control_id = :id AND ({$implScopeSql})
                 ORDER BY ci.id DESC"
            );
            $iStmt->execute([':id' => $id]);

            $rStmt = $db->prepare(
                "SELECT rcm.id, rcm.risk_id, r.risk_code, r.subject, rcm.stage, rcm.applicability, rcm.coverage_l, rcm.coverage_i, rcm.workflow_status
                 FROM cm_risk_control_mappings rcm
                 INNER JOIN risks r ON r.id = rcm.risk_id
                 INNER JOIN cm_control_implementations ci ON ci.id = rcm.implementation_id
                 WHERE rcm.library_control_id = :id AND rcm.workflow_status <> 'retired'
                   AND ({$riskScopeSql}) AND ({$implScopeSql})
                 ORDER BY rcm.id DESC LIMIT 50"
            );
            $rStmt->execute([':id' => $id]);

            // P5: Active Control Families + Scoped Legacy Source Lineage (read-only)
            $ctrlFamilies = CmControlFamilyService::getActiveFamiliesByEnterpriseControlIds($db, [$id])[$id] ?? [];
            $legacyLineage = [];
            $legacyScopeSql = CmScopeService::legacyControlWhereSql($db, $uid, 'lcr');
            if ($legacyScopeSql !== '1=0' && \table_exists('cm_legacy_enterprise_map')) {
                $llStmt = $db->prepare(
                    "SELECT lem.id AS mapping_id, lem.mapping_type, lem.mapping_status, lem.mapping_confidence,
                            lem.mapping_reason, lem.approved_at, lcr.framework_control_id, fc.short_name,
                            fc.control_number, lcr.classification, lcr.lifecycle_status,
                            um.name AS maker_name, uc.name AS checker_name
                     FROM cm_legacy_enterprise_map lem
                     INNER JOIN cm_legacy_control_registry lcr ON lcr.id = lem.legacy_registry_id
                     INNER JOIN framework_controls fc ON fc.id = lcr.framework_control_id
                     LEFT JOIN user um ON um.value = lem.maker_user_id
                     LEFT JOIN user uc ON uc.value = lem.checker_user_id
                     WHERE lem.enterprise_control_id = :id AND ({$legacyScopeSql})
                     ORDER BY CASE WHEN lem.mapping_status = 'APPROVED' THEN 0 ELSE 1 END ASC, lem.id DESC"
                );
                $llStmt->execute([':id' => $id]);
                $legacyLineage = $llStmt->fetchAll(PDO::FETCH_ASSOC);
            }

            $ownershipState = CmControlOwnershipService::getOwnershipState($db, $id);
            $ownershipHistory = CmControlOwnershipService::getOwnershipHistory($db, $id);
            $availableTeams = $db->query('SELECT value AS id, name FROM team ORDER BY name ASC')->fetchAll(PDO::FETCH_ASSOC);

            UI\jsonOut([
                'ok' => true,
                'control' => $ctrl,
                'families' => $ctrlFamilies,
                'ownership' => $ownershipState,
                'ownership_history' => $ownershipHistory,
                'available_teams' => $availableTeams,
                'can_manage' => \rbac_can($uid, 'cm.catalog.manage'),
                'legacy_lineage' => $legacyLineage,
                'measures' => $mStmt->fetchAll(PDO::FETCH_ASSOC),
                'measure_history' => $mhStmt->fetchAll(PDO::FETCH_ASSOC),
                'implementations' => $iStmt->fetchAll(PDO::FETCH_ASSOC),
                'risks' => $rStmt->fetchAll(PDO::FETCH_ASSOC),
            ]);
        } elseif ($resource === 'control_ownership_history') {
            $cid = (int) ($_GET['control_id'] ?? $_GET['id'] ?? 0);
            if ($cid <= 0) {
                UI\jsonOut(['ok' => false, 'error' => 'control_id required'], 400);
            }
            UI\jsonOut([
                'ok' => true,
                'ownership' => CmControlOwnershipService::getOwnershipState($db, $cid),
                'history' => CmControlOwnershipService::getOwnershipHistory($db, $cid),
            ]);
        } elseif ($resource === 'implementation_default_team') {
            // DEC-02B Option D: Read-only proposed Primary Team default for Implementation creation
            $cid = (int) ($_GET['control_id'] ?? 0);
            if ($cid <= 0) {
                UI\jsonOut(['ok' => false, 'error' => 'control_id required'], 400);
            }
            $cStmt = $db->prepare('SELECT id, control_id, title FROM ce_control_library WHERE id = :id LIMIT 1');
            $cStmt->execute([':id' => $cid]);
            $ctrl = $cStmt->fetch(PDO::FETCH_ASSOC);
            if (!$ctrl) {
                UI\jsonOut(['ok' => false, 'error' => 'Control not found'], 404);
            }
            $ow = CmControlOwnershipService::getOwnershipState($db, $cid);
            $proposedTeamId = $ow['primary_team']['team_id'] ?? null;
            $proposedTeamName = $ow['primary_team']['team_name'] ?? null;
            $scope = CmScopeService::resolveUserScope($db, $uid);
            $allTeams = $db->query('SELECT value AS id, name FROM team ORDER BY name ASC')->fetchAll(PDO::FETCH_ASSOC);
            $allowedTeams = $scope['is_global']
                ? $allTeams
                : array_values(array_filter($allTeams, static fn(array $t): bool => in_array((int) $t['id'], $scope['team_ids'], true)));
            $canUseProposed = $proposedTeamId !== null && ($scope['is_global'] || in_array((int) $proposedTeamId, $scope['team_ids'], true));

            UI\jsonOut([
                'ok' => true,
                'control_id' => (int) $ctrl['id'],
                'control_code' => (string) $ctrl['control_id'],
                'ownership_status' => $ow['ownership_status'],
                'proposed_primary_team_id' => $proposedTeamId,
                'proposed_primary_team_name' => $proposedTeamName,
                'user_can_use_proposed_team' => $canUseProposed,
                'user_allowed_teams' => $allowedTeams,
            ]);
        } elseif ($resource === 'measures') {
            $rows = $db->query('SELECT * FROM cm_measure_catalog ORDER BY measure_code ASC, id ASC LIMIT 200')->fetchAll(PDO::FETCH_ASSOC);
            $parentRows = $db->query(
                "SELECT cmm.measure_id, cl.id AS enterprise_control_id, cl.control_id, cl.title, cmm.criticality, cmm.weight_l, cmm.weight_i
                 FROM cm_control_measure_map cmm
                 INNER JOIN ce_control_library cl ON cl.id = cmm.library_control_id
                 WHERE cmm.membership_status = 'ACTIVE'
                 ORDER BY cmm.measure_id ASC, cmm.id ASC"
            )->fetchAll(PDO::FETCH_ASSOC);
            $parentsByMeasure = [];
            foreach ($parentRows as $pr) {
                $parentsByMeasure[(int) $pr['measure_id']][] = [
                    'enterprise_control_id' => (int) $pr['enterprise_control_id'],
                    'control_id' => (string) $pr['control_id'],
                    'title' => (string) $pr['title'],
                    'criticality' => (string) $pr['criticality'],
                    'weight_l' => (float) $pr['weight_l'],
                    'weight_i' => (float) $pr['weight_i'],
                ];
            }
            foreach ($rows as &$mr) {
                $mid = (int) $mr['id'];
                $mr['parent_controls'] = $parentsByMeasure[$mid] ?? [];
                $mr['is_orphan'] = empty($mr['parent_controls']);
            }
            unset($mr);
            UI\jsonOut(['ok' => true, 'data' => $rows]);
        } elseif ($resource === 'implementations') {
            $implScopeSql = CmScopeService::implementationWhereSql($db, $uid, 'ci');
            $rows = $db->query(
                "SELECT ci.*, cl.control_id AS security_control_code, cl.title AS security_control_title
                 FROM cm_control_implementations ci
                 INNER JOIN ce_control_library cl ON cl.id = ci.library_control_id
                 WHERE {$implScopeSql}
                 ORDER BY ci.id DESC LIMIT 200"
            )->fetchAll(PDO::FETCH_ASSOC);
            $libIds = array_values(array_unique(array_map(static fn(array $r): int => (int) $r['library_control_id'], $rows)));
            $famsByLib = CmControlFamilyService::getActiveFamiliesByEnterpriseControlIds($db, $libIds);
            $implIds = array_values(array_unique(array_map(static fn(array $r): int => (int) $r['id'], $rows)));
            $teamsByImpl = [];
            if ($implIds !== []) {
                $inImpl = implode(',', $implIds);
                $tRows = $db->query(
                    "SELECT it.implementation_id, it.team_id, it.assignment_type, t.name AS team_name
                     FROM cm_implementation_teams it
                     LEFT JOIN team t ON t.value = it.team_id
                     WHERE it.implementation_id IN ({$inImpl})
                     ORDER BY CASE WHEN it.assignment_type = 'PRIMARY' THEN 0 ELSE 1 END ASC, it.id ASC"
                )->fetchAll(PDO::FETCH_ASSOC);
                foreach ($tRows as $tr) {
                    $teamsByImpl[(int) $tr['implementation_id']][] = [
                        'team_id' => (int) $tr['team_id'],
                        'team_name' => (string) ($tr['team_name'] ?? ('Team #' . $tr['team_id'])),
                        'assignment_type' => (string) $tr['assignment_type'],
                    ];
                }
            }
            foreach ($rows as &$r) {
                $r['families'] = $famsByLib[(int) $r['library_control_id']] ?? [];
                $r['teams'] = $teamsByImpl[(int) $r['id']] ?? [];
            }
            unset($r);
            UI\jsonOut(['ok' => true, 'data' => $rows]);
        } elseif ($resource === 'gate_rules') {
            $rows = $db->query('SELECT * FROM cm_gate_policy_rules ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
            UI\jsonOut(['ok' => true, 'data' => $rows]);
        } elseif ($resource === 'audit') {
            $rows = $db->query('SELECT * FROM cm_audit_log ORDER BY id DESC LIMIT 200')->fetchAll(PDO::FETCH_ASSOC);
            UI\jsonOut(['ok' => true, 'data' => $rows]);
        } elseif ($resource === 'legacy_registry') {
            // LEG-P2-05: Scoped, server-side paginated Legacy Control Registry (Read-Only)
            $res = CmLegacyControlService::listRegistry($db, $uid, $_GET);
            UI\jsonOut([
                'ok' => true,
                'total' => $res['total'],
                'limit' => $res['limit'],
                'offset' => $res['offset'],
                'data' => $res['rows'],
                'can_manage' => \rbac_can($uid, 'cm.catalog.manage'),
                'can_approve' => \rbac_can($uid, 'cm.catalog.approve'),
            ]);
        } elseif ($resource === 'legacy_detail') {
            $fcId = (int) ($_GET['framework_control_id'] ?? 0);
            if ($fcId <= 0) {
                UI\jsonOut(['ok' => false, 'error' => 'framework_control_id required'], 400);
            }
            $detail = CmLegacyControlService::getDetail($db, $uid, $fcId);
            UI\jsonOut(['ok' => true, 'data' => $detail]);
        } elseif ($resource === 'legacy_traceability') {
            $batchRaw = trim((string) ($_GET['framework_control_ids'] ?? ''));
            if ($batchRaw !== '') {
                $ids = array_values(array_filter(array_map('intval', explode(',', $batchRaw)), static fn(int $v): bool => $v > 0));
                if ($ids === []) {
                    UI\jsonOut(['ok' => false, 'error' => 'Valid framework_control_ids required'], 400);
                }
                $batch = CmTraceabilityService::getLegacyTraceabilityBatch($db, $uid, $ids);
                UI\jsonOut(['ok' => true, 'data' => $batch]);
            }
            $fcId = (int) ($_GET['framework_control_id'] ?? 0);
            if ($fcId <= 0) {
                UI\jsonOut(['ok' => false, 'error' => 'framework_control_id required'], 400);
            }
            $trace = CmTraceabilityService::getLegacyTraceability($db, $uid, $fcId);
            UI\jsonOut(['ok' => true, 'data' => $trace]);
        } elseif ($resource === 'control_families') {
            $res = CmControlFamilyService::listFamilies($db, $uid, $_GET);
            UI\jsonOut([
                'ok' => true,
                'total' => $res['total'],
                'limit' => $res['limit'],
                'offset' => $res['offset'],
                'data' => $res['rows'],
                'teams' => CmControlFamilyService::listOwnerTeams($db),
                'can_manage' => \rbac_can($uid, 'cm.catalog.manage'),
                'schema_ready' => CmControlFamilyService::hasSchema($db),
            ]);
        } elseif ($resource === 'control_family_detail') {
            $fid = (int) ($_GET['id'] ?? 0);
            if ($fid <= 0) {
                UI\jsonOut(['ok' => false, 'error' => 'Control Family id required'], 400);
            }
            $detail = CmControlFamilyService::getFamilyDetail($db, $uid, $fid, $_GET);
            UI\jsonOut([
                'ok' => true,
                'family' => $detail['family'],
                'controls' => $detail['controls'],
                'total_controls' => $detail['total_controls'],
                'can_manage' => \rbac_can($uid, 'cm.catalog.manage'),
            ]);
        } elseif ($resource === 'family_hierarchy') {
            $fid = (int) ($_GET['family_id'] ?? $_GET['id'] ?? 0);
            if ($fid <= 0) {
                UI\jsonOut(['ok' => false, 'error' => 'family_id required'], 400);
            }
            $q = (string) ($_GET['q'] ?? '');
            $hier = CmTraceabilityService::getFamilyHierarchy($db, $uid, $fid, $q);
            UI\jsonOut([
                'ok' => true,
                'family' => $hier['family'],
                'summary' => $hier['summary'],
                'standardized_controls' => $hier['standardized_controls'],
                'legacy_controls' => $hier['legacy_controls'],
                'can_manage' => \rbac_can($uid, 'cm.catalog.manage'),
            ]);
        } elseif ($resource === 'control_family_import_candidates') {
            UI\requireApiAccess($uid, 'cm.catalog.manage');
            $fid = (int) ($_GET['family_id'] ?? 0);
            if ($fid <= 0) {
                UI\jsonOut(['ok' => false, 'error' => 'family_id required'], 400);
            }
            $track = strtolower(trim((string) ($_GET['track'] ?? 'security')));
            if ($track === 'legacy') {
                UI\jsonOut([
                    'ok' => false,
                    'error' => 'Legacy Control import candidates are disabled for Control Families (R2 / DEC-ARCH-04). Only active Security Controls may be imported into Control Families.',
                ], 422);
            }
            $res = CmControlFamilyService::listEnterpriseImportCandidates($db, $uid, $fid, $_GET);
            UI\jsonOut([
                'ok' => true,
                'track' => 'security',
                'total' => $res['total'],
                'limit' => $res['limit'],
                'offset' => $res['offset'],
                'classes' => $res['classes'],
                'frameworks' => $res['frameworks'] ?? [],
                'data' => $res['rows'],
            ]);
        } elseif ($resource === 'legacy_security_controls') {
            $res = CmLegacyMeasureMapService::listLegacySecurityControls($db, $uid, $_GET);
            UI\jsonOut([
                'ok' => true,
                'total' => $res['total'],
                'limit' => $res['limit'],
                'offset' => $res['offset'],
                'frameworks' => $res['frameworks'],
                'families' => $res['families'],
                'data' => $res['rows'],
                'can_manage' => \rbac_can($uid, 'cm.catalog.manage'),
            ]);
        } elseif ($resource === 'legacy_control_measures') {
            $fcId = (int) ($_GET['framework_control_id'] ?? 0);
            if ($fcId <= 0) {
                UI\jsonOut(['ok' => false, 'error' => 'framework_control_id required'], 400);
            }
            $res = CmLegacyMeasureMapService::getLegacyControlMeasures($db, $uid, $fcId);
            UI\jsonOut([
                'ok' => true,
                'control' => $res['control'],
                'measures' => $res['measures'],
                'schema_ready' => $res['schema_ready'],
                'can_manage' => \rbac_can($uid, 'cm.catalog.manage'),
            ]);
        } elseif ($resource === 'legacy_measure_candidates') {
            UI\requireApiAccess($uid, 'cm.catalog.manage');
            $fcId = (int) ($_GET['framework_control_id'] ?? 0);
            if ($fcId <= 0) {
                UI\jsonOut(['ok' => false, 'error' => 'framework_control_id required'], 400);
            }
            $res = CmLegacyMeasureMapService::listMeasureCandidates($db, $uid, $fcId, $_GET);
            UI\jsonOut([
                'ok' => true,
                'control' => $res['control'],
                'total' => $res['total'],
                'limit' => $res['limit'],
                'offset' => $res['offset'],
                'data' => $res['rows'],
            ]);
        } elseif ($resource === 'security_control_measure_candidates') {
            UI\requireApiAccess($uid, 'cm.catalog.manage');
            $cid = (int) ($_GET['control_id'] ?? 0);
            if ($cid <= 0) {
                UI\jsonOut(['ok' => false, 'error' => 'control_id required'], 400);
            }
            $res = CmCatalogService::listMeasureImportCandidates($db, $uid, $cid, $_GET);
            UI\jsonOut([
                'ok' => true,
                'total' => $res['total'],
                'limit' => $res['limit'],
                'offset' => $res['offset'],
                'counts' => $res['counts'] ?? null,
                'control_families' => $res['control_families'] ?? [],
                'data' => $res['rows'],
            ]);
        } elseif ($resource === 'legacy_shadow_reconcile') {
            UI\requireApiAccess($uid, 'cm.risk_mapping.manage');
            $riskId = (int) ($_GET['risk_id'] ?? 0);
            $mapId = (int) ($_GET['risk_control_mapping_id'] ?? 0);
            $caId = (int) ($_GET['control_assessment_id'] ?? 0);
            if ($riskId <= 0 || $mapId <= 0 || $caId <= 0) {
                UI\jsonOut(['ok' => false, 'error' => 'risk_id, risk_control_mapping_id, and control_assessment_id are required'], 400);
            }
            if (!CmScopeService::canAccessRisk($db, $uid, $riskId) || !CmScopeService::canAccessRiskMapping($db, $uid, $mapId)) {
                throw new CmAuthorizationException('Scope violation: cannot run shadow reconciliation outside your assigned scope.');
            }
            $shadow = CmLegacyCutoverGuard::runShadowReconciliation($db, $riskId, $mapId, $caId);
            UI\jsonOut(['ok' => true, 'data' => $shadow]);
        } elseif ($resource === 'cm_import_batches') {
            UI\requireApiAccess($uid, 'cm.catalog.manage');
            CmImportV2FeatureGate::assertEnabled($db);
            $rows = $db->query('SELECT * FROM cm_import_batches ORDER BY id DESC LIMIT 100')->fetchAll(PDO::FETCH_ASSOC);
            UI\jsonOut(['ok' => true, 'data' => $rows]);
        } elseif ($resource === 'cm_import_batch_items') {
            UI\requireApiAccess($uid, 'cm.catalog.manage');
            CmImportV2FeatureGate::assertEnabled($db);
            $batchId = (int) ($_GET['batch_id'] ?? 0);
            if ($batchId <= 0) {
                UI\jsonOut(['ok' => false, 'error' => 'Valid batch_id is required.'], 422);
            }
            $st = $db->prepare('SELECT * FROM cm_import_batch_items WHERE batch_id = :bid ORDER BY `row_number` ASC, id ASC');
            $st->execute([':bid' => $batchId]);
            UI\jsonOut(['ok' => true, 'data' => $st->fetchAll(PDO::FETCH_ASSOC)]);
        } elseif ($resource === 'cm_import_template') {
            UI\requireApiAccess($uid, 'cm.catalog.manage');
            CmImportV2FeatureGate::assertEnabled($db);
            $mode = strtoupper(trim((string) ($_GET['mode'] ?? 'FULL_HIERARCHY')));
            UI\jsonOut(['ok' => true, 'data' => [
                'mode' => $mode,
                'sheets' => [
                    'ControlFamilies' => ['external_source_id', 'family_name', 'description'],
                    'SecurityControls' => ['external_source_id', 'parent_family_ext_id', 'team_ref', 'title', 'domain', 'control_type', 'framework', 'control_objective', 'description'],
                    'ControlMeasures' => ['external_source_id', 'parent_sc_ext_id', 'measure_name', 'measure_type', 'default_criticality', 'implementation_requirement', 'expected_outcome', 'evidence_requirement', 'description'],
                ],
            ]]);
        } elseif ($resource === 'cm_import_sc_candidates') {
            UI\requireApiAccess($uid, 'cm.catalog.manage');
            CmImportV2FeatureGate::assertEnabled($db);
            $familyId = (int) ($_GET['family_id'] ?? 0);
            $q = trim((string) ($_GET['q'] ?? ''));
            $where = ["c.control_entity_type = 'SECURITY_CONTROL'", "COALESCE(c.is_historical, 0) = 0", "COALESCE(c.status, 'active') = 'active'", "COALESCE(c.approval_status, 'approved') <> 'deprecated'"];
            $params = [];
            if ($q !== '') {
                $where[] = '(c.control_id LIKE :q OR c.title LIKE :q)';
                $params[':q'] = '%' . $q . '%';
            }
            $sql = 'SELECT c.id, c.control_id, c.title, c.approval_status,
                           (SELECT COUNT(*) FROM cm_control_family_map m WHERE m.enterprise_control_id = c.id AND m.family_id = :fid AND m.membership_status = "ACTIVE") AS already_linked
                    FROM ce_control_library c WHERE ' . implode(' AND ', $where) . ' ORDER BY c.control_id ASC LIMIT 200';
            $params[':fid'] = $familyId;
            $st = $db->prepare($sql);
            $st->execute($params);
            UI\jsonOut(['ok' => true, 'data' => $st->fetchAll(PDO::FETCH_ASSOC)]);
        } elseif ($resource === 'cm_import_legacy_candidates') {
            UI\requireApiAccess($uid, 'cm.catalog.manage');
            CmImportV2FeatureGate::assertEnabled($db);
            $q = trim((string) ($_GET['q'] ?? ''));
            $where = ['COALESCE(r.is_cm_bridge, 0) = 0'];
            $params = [];
            if ($q !== '') {
                $where[] = '(fc.short_name LIKE :q OR fc.control_number LIKE :q)';
                $params[':q'] = '%' . $q . '%';
            }
            $sql = 'SELECT fc.id AS framework_control_id, fc.control_number, fc.short_name,
                           r.lifecycle_status, r.classification, r.mapping_eligible
                    FROM cm_legacy_control_registry r
                    INNER JOIN framework_controls fc ON fc.id = r.framework_control_id
                    WHERE ' . implode(' AND ', $where) . '
                    ORDER BY r.mapping_eligible DESC, fc.id ASC LIMIT 250';
            $st = $db->prepare($sql);
            $st->execute($params);
            UI\jsonOut(['ok' => true, 'data' => $st->fetchAll(PDO::FETCH_ASSOC)]);
        }
        UI\jsonOut(['ok' => false, 'error' => 'Unknown resource'], 404);
    }

    if ($method === 'POST') {
        UI\requireApiCsrf();
        // AUD-01: Canonical, unambiguous POST action & JSON body parsing
        $contentType = strtolower(trim((string) ($_SERVER['CONTENT_TYPE'] ?? '')));
        $isJsonReq = str_starts_with($contentType, 'application/json');
        $jsonPayload = null;
        if ($isJsonReq) {
            $rawBody = (string) file_get_contents('php://input');
            if ($rawBody !== '') {
                $decoded = json_decode($rawBody, true);
                if (!is_array($decoded) || array_is_list($decoded)) {
                    UI\jsonOut(['ok' => false, 'error' => 'Malformed JSON body: expected JSON object.'], 400);
                }
                $jsonPayload = $decoded;
            } else {
                $jsonPayload = [];
            }
        }
        $queryAction = trim((string) ($_GET['action'] ?? ''));
        $bodyAction = $isJsonReq
            ? trim((string) ($jsonPayload['action'] ?? ''))
            : trim((string) ($_POST['action'] ?? ''));
        if ($queryAction !== '' && $bodyAction !== '' && $queryAction !== $bodyAction) {
            UI\jsonOut(['ok' => false, 'error' => 'Conflicting action values between query string and request body.'], 400);
        }
        $action = $bodyAction !== '' ? $bodyAction : $queryAction;
        if ($action === '') {
            UI\jsonOut(['ok' => false, 'error' => 'Missing action'], 400);
        }
        if ($action === 'create_control') {
            UI\requireApiAccess($uid, 'cm.catalog.manage');
            $id = CmCatalogService::createControl($db, $_POST, $uid);
            $famId = (int) ($_POST['family_id'] ?? 0);
            if ($famId > 0) {
                CmControlFamilyService::importControlsToFamily($db, $famId, [$id], $uid);
            }
            UI\jsonOut(['ok' => true, 'id' => $id], 201);
        } elseif ($action === 'bulk_import_security_controls') {
            UI\requireApiAccess($uid, 'cm.catalog.manage');
            $famId = (int) ($_POST['family_id'] ?? 0);
            $items = [];
            if (!empty($_POST['items_json'])) {
                $decoded = json_decode((string) $_POST['items_json'], true);
                if (is_array($decoded)) {
                    $items = $decoded;
                }
            } elseif (!empty($_POST['legacy_control_ids'])) {
                throw new CmValidationException(
                    'Converting Legacy Controls directly into Security Controls via legacy_control_ids is disabled (R1/R2/R3). Legacy Controls serve as provenance-preserving Control Measure sources.'
                );
            }
            $defaultPrimaryTeamId = (int) ($_POST['primary_team_id'] ?? 0);
            $res = CmCatalogService::bulkImportSecurityControls($db, $items, $uid, $famId, $defaultPrimaryTeamId);
            UI\jsonOut(['ok' => true, 'data' => $res], 201);
        } elseif ($action === 'parse_security_control_import_file') {
            UI\requireApiAccess($uid, 'cm.catalog.manage');
            if (empty($_FILES['file']) || !is_array($_FILES['file'])) {
                throw new CmValidationException('No file uploaded.');
            }
            $fileErr = (int) ($_FILES['file']['error'] ?? UPLOAD_ERR_NO_FILE);
            if ($fileErr !== UPLOAD_ERR_OK) {
                throw new CmValidationException('File upload failed (error code ' . $fileErr . ').');
            }
            $fileSize = (int) ($_FILES['file']['size'] ?? 0);
            if ($fileSize <= 0 || $fileSize > 5 * 1024 * 1024) {
                throw new CmValidationException('File must be between 1 byte and 5 MB.');
            }
            $origName = (string) ($_FILES['file']['name'] ?? '');
            $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
            if (!in_array($ext, ['xlsx', 'xls', 'csv', 'txt'], true)) {
                throw new CmValidationException('Unsupported file type. Please upload .xlsx, .xls, or .csv.');
            }
            $tmpPath = (string) ($_FILES['file']['tmp_name'] ?? '');
            if ($tmpPath === '' || !is_uploaded_file($tmpPath)) {
                throw new CmValidationException('Invalid uploaded file.');
            }
            $vendorAutoload = realpath(__DIR__ . '/../../vendor/autoload.php');
            if (!$vendorAutoload || !file_exists($vendorAutoload)) {
                throw new \RuntimeException('Spreadsheet library not available.');
            }
            require_once $vendorAutoload;

            $spreadsheet = \PhpOffice\PhpSpreadsheet\IOFactory::load($tmpPath);
            $sheet = $spreadsheet->getSheetByName('Security Controls') ?: $spreadsheet->getSheet(0);
            $rows = $sheet->toArray('', true, true, false);

            $headerAliases = [
                'control_id' => 'control_id',
                'code' => 'control_id',
                'control_code' => 'control_id',
                'title' => 'title',
                'security_control' => 'title',
                'security_control_name' => 'title',
                'control_name' => 'title',
                'name' => 'title',
                'framework' => 'framework',
                'primary_team_owner' => 'primary_team_owner',
                'primary_team' => 'primary_team_owner',
                'primary_team_id' => 'primary_team_owner',
                'team_owner' => 'primary_team_owner',
                'domain' => 'domain',
                'control_type' => 'control_type',
                'type' => 'control_type',
                'control_objective' => 'control_objective',
                'objective' => 'control_objective',
                'description' => 'description',
                'desc' => 'description',
            ];
            $defaultOrder = ['control_id', 'title', 'framework', 'primary_team_owner', 'domain', 'control_type', 'control_objective', 'description'];
            $csvHeaders = ['control_id', 'Security Control', 'framework', 'Primary Team Owner', 'domain', 'control_type', 'control_objective', 'description'];

            $colMap = [];
            $startRowIdx = 0;
            if (!empty($rows)) {
                $firstRow = $rows[0];
                $matched = [];
                foreach ($firstRow as $idx => $cellVal) {
                    $norm = strtolower(trim((string) $cellVal));
                    $norm = rtrim($norm, " \t\n\r\0\x0B*");
                    $norm = preg_replace('/[\s\-]+/', '_', $norm);
                    if (isset($headerAliases[$norm])) {
                        $matched[$headerAliases[$norm]] = $idx;
                    }
                }
                if (isset($matched['title']) || isset($matched['control_id'])) {
                    $colMap = $matched;
                    $startRowIdx = 1;
                } else {
                    foreach ($defaultOrder as $idx => $field) {
                        $colMap[$field] = $idx;
                    }
                }
            }

            $items = [];
            $warnings = [];
            $allowedTypes = ['preventive', 'detective', 'corrective'];
            for ($r = $startRowIdx; $r < count($rows); $r++) {
                $row = $rows[$r];
                $nonEmpty = false;
                foreach ($row as $v) {
                    if (trim((string) $v) !== '') {
                        $nonEmpty = true;
                        break;
                    }
                }
                if (!$nonEmpty) {
                    continue;
                }
                $getField = static function (string $key) use ($colMap, $row): string {
                    if (!isset($colMap[$key])) {
                        return '';
                    }
                    return trim((string) ($row[$colMap[$key]] ?? ''));
                };
                $title = $getField('title');
                if ($title === '') {
                    $warnings[] = 'Row ' . ($r + 1) . ' skipped: title is required.';
                    continue;
                }
                $rawType = strtolower($getField('control_type'));
                if ($rawType === '') {
                    $ctype = 'preventive';
                } elseif (in_array($rawType, $allowedTypes, true)) {
                    $ctype = $rawType;
                } else {
                    $ctype = 'preventive';
                    $warnings[] = 'Row ' . ($r + 1) . ': invalid control_type "' . $rawType . '", defaulted to preventive.';
                }
                $items[] = [
                    'control_id' => $getField('control_id'),
                    'title' => $title,
                    'framework' => $getField('framework') !== '' ? $getField('framework') : 'NIST/ISO Hybrid',
                    'primary_team_owner' => $getField('primary_team_owner'),
                    'domain' => $getField('domain') !== '' ? $getField('domain') : 'General',
                    'control_type' => $ctype,
                    'control_objective' => $getField('control_objective'),
                    'description' => $getField('description'),
                ];
            }

            if (count($items) > 500) {
                $warnings[] = 'File contains ' . count($items) . ' rows; maximum 500 Security Controls per import batch.';
            }

            $csvEscape = static function (string $val): string {
                $val = preg_replace('/\r?\n+/', ' ', $val) ?? $val;
                if (preg_match('/[,"\r\n]/', $val)) {
                    return '"' . str_replace('"', '""', $val) . '"';
                }
                return $val;
            };
            $csvLines = [implode(', ', $csvHeaders)];
            foreach ($items as $it) {
                $csvLines[] = implode(', ', [
                    $csvEscape((string) $it['control_id']),
                    $csvEscape((string) $it['title']),
                    $csvEscape((string) $it['framework']),
                    $csvEscape((string) $it['primary_team_owner']),
                    $csvEscape((string) $it['domain']),
                    $csvEscape((string) $it['control_type']),
                    $csvEscape((string) $it['control_objective']),
                    $csvEscape((string) $it['description']),
                ]);
            }

            UI\jsonOut([
                'ok' => true,
                'items' => $items,
                'csv_text' => implode("\n", $csvLines),
                'warnings' => $warnings,
            ]);
        } elseif ($action === 'delete_security_controls') {
            UI\requireApiAccess($uid, 'cm.catalog.manage');
            $rawIds = $_POST['control_ids'] ?? [];
            if (!is_array($rawIds)) {
                $rawIds = array_filter(explode(',', (string) $rawIds), static fn(string $v): bool => trim($v) !== '');
            }
            if (!empty($_POST['control_id'])) {
                $rawIds[] = (int) $_POST['control_id'];
            }
            $res = CmCatalogService::deleteSecurityControls($db, $rawIds, $uid, (string) ($_POST['reason'] ?? ''));
            UI\jsonOut(['ok' => true, 'data' => $res]);
        } elseif ($action === 'import_measures_to_control') {
            UI\requireApiAccess($uid, 'cm.catalog.manage');
            $rawIds = $_POST['measure_ids'] ?? [];
            if (!is_array($rawIds)) {
                $rawIds = array_filter(explode(',', (string) $rawIds), static fn(string $v): bool => trim($v) !== '');
            }
            $res = CmCatalogService::importMeasuresToControl($db, (int) ($_POST['control_id'] ?? 0), $rawIds, $uid, $_POST);
            UI\jsonOut(['ok' => true, 'data' => $res]);
        } elseif ($action === 'remove_measure_from_control') {
            UI\requireApiAccess($uid, 'cm.catalog.manage');
            $rawIds = $_POST['measure_ids'] ?? [];
            if (!is_array($rawIds)) {
                $rawIds = array_filter(explode(',', (string) $rawIds), static fn(string $v): bool => trim($v) !== '');
            }
            if (!empty($_POST['measure_id'])) {
                $rawIds[] = (int) $_POST['measure_id'];
            }
            $removed = CmCatalogService::removeMeasuresFromControl($db, (int) ($_POST['control_id'] ?? 0), $rawIds, $uid, (string) ($_POST['reason'] ?? ''));
            UI\jsonOut(['ok' => true, 'removed_count' => $removed]);
        } elseif ($action === 'update_control_draft') {
            UI\requireApiAccess($uid, 'cm.catalog.manage');
            CmCatalogService::updateControlDraft($db, (int) $_POST['id'], $_POST, $uid, (int) $_POST['row_version']);
            UI\jsonOut(['ok' => true]);
        } elseif ($action === 'approve_control') {
            UI\requireApiAccess($uid, 'cm.catalog.approve');
            CmCatalogService::approveControl($db, (int) $_POST['id'], $uid, (int) $_POST['row_version']);
            UI\jsonOut(['ok' => true]);
        } elseif ($action === 'new_control_version') {
            UI\requireApiAccess($uid, 'cm.catalog.manage');
            $ver = CmCatalogService::createNewControlVersion($db, (int) $_POST['id'], $_POST, $uid, (int) $_POST['row_version']);
            UI\jsonOut(['ok' => true, 'version' => $ver]);
        } elseif ($action === 'deprecate_control') {
            UI\requireApiAccess($uid, 'cm.catalog.manage');
            CmCatalogService::deprecateControl($db, (int) $_POST['id'], $uid, (int) $_POST['row_version']);
            UI\jsonOut(['ok' => true]);
        } elseif ($action === 'reactivate_control') {
            UI\requireApiAccess($uid, 'cm.catalog.approve');
            CmCatalogService::reactivateControl(
                $db,
                (int) ($_POST['id'] ?? 0),
                $uid,
                (int) ($_POST['row_version'] ?? 0),
                (string) ($_POST['reason'] ?? '')
            );
            UI\jsonOut(['ok' => true]);
        } elseif ($action === 'create_measure') {
            UI\requireApiAccess($uid, 'cm.catalog.manage');
            $id = CmCatalogService::createMeasure($db, $_POST, $uid);
            UI\jsonOut(['ok' => true, 'id' => $id], 201);
        } elseif ($action === 'approve_measure') {
            UI\requireApiAccess($uid, 'cm.catalog.approve');
            CmCatalogService::approveMeasure($db, (int) $_POST['measure_id'], $uid, (int) $_POST['row_version']);
            UI\jsonOut(['ok' => true]);
        } elseif ($action === 'assign_control_owners') {
            UI\requireApiAccess($uid, 'cm.catalog.manage');
            $rawSup = $_POST['supporting_team_ids'] ?? [];
            if (!is_array($rawSup)) {
                $rawSup = array_filter(explode(',', (string) $rawSup), static fn(string $v): bool => trim($v) !== '');
            }
            $res = CmControlOwnershipService::assignInitialOwners(
                $db,
                (int) ($_POST['control_id'] ?? 0),
                (int) ($_POST['primary_team_id'] ?? 0),
                $rawSup,
                $uid,
                isset($_POST['reason']) ? (string) $_POST['reason'] : null
            );
            UI\jsonOut(['ok' => true, 'data' => $res], 201);
        } elseif ($action === 'reassign_control_primary') {
            UI\requireApiAccess($uid, 'cm.catalog.manage');
            $res = CmControlOwnershipService::reassignPrimaryTeam(
                $db,
                (int) ($_POST['control_id'] ?? 0),
                (int) ($_POST['new_primary_team_id'] ?? 0),
                $uid,
                (string) ($_POST['reason'] ?? '')
            );
            UI\jsonOut(['ok' => true, 'data' => $res]);
        } elseif ($action === 'add_control_supporting_team') {
            UI\requireApiAccess($uid, 'cm.catalog.manage');
            $res = CmControlOwnershipService::addSupportingTeam(
                $db,
                (int) ($_POST['control_id'] ?? 0),
                (int) ($_POST['team_id'] ?? 0),
                $uid,
                isset($_POST['reason']) ? (string) $_POST['reason'] : null
            );
            UI\jsonOut(['ok' => true, 'data' => $res], 201);
        } elseif ($action === 'end_control_supporting_team') {
            UI\requireApiAccess($uid, 'cm.catalog.manage');
            $res = CmControlOwnershipService::endSupportingTeam(
                $db,
                (int) ($_POST['control_id'] ?? 0),
                (int) ($_POST['team_id'] ?? 0),
                $uid,
                (string) ($_POST['reason'] ?? '')
            );
            UI\jsonOut(['ok' => true, 'data' => $res]);
        } elseif ($action === 'import_verified_control_owners') {
            UI\requireApiAccess($uid, 'cm.catalog.manage');
            $manifestRaw = (string) ($_POST['manifest_json'] ?? '');
            $manifest = json_decode($manifestRaw, true);
            if (!is_array($manifest)) {
                throw new CmValidationException('Invalid manifest_json payload.');
            }
            $dryRun = !isset($_POST['dry_run']) || (string) $_POST['dry_run'] !== '0';
            $res = CmControlOwnershipService::importVerifiedMappings($db, $manifest, $uid, $dryRun);
            UI\jsonOut(['ok' => true, 'data' => $res]);
        } elseif ($action === 'set_primary_team') {
            UI\requireApiAccess($uid, 'cm.implementation.manage');
            $implId = (int) $_POST['implementation_id'];
            if (!CmScopeService::canAccessImplementation($db, $uid, $implId)) {
                throw new CmAuthorizationException('Scope violation: cannot modify implementation outside your assigned scope.');
            }
            $res = CmImplementationService::setPrimaryTeam($db, $implId, (int) $_POST['new_primary_team_id'], $uid, (int) $_POST['row_version']);
            UI\jsonOut(['ok' => true, 'data' => $res]);
        } elseif ($action === 'propose_legacy_mapping') {
            UI\requireApiAccess($uid, 'cm.catalog.manage');
            $conf = (isset($_POST['mapping_confidence']) && $_POST['mapping_confidence'] !== '')
                ? (float) $_POST['mapping_confidence']
                : null;
            $mapId = CmLegacyControlService::proposeMapping(
                $db,
                (int) ($_POST['legacy_registry_id'] ?? 0),
                (int) ($_POST['enterprise_control_id'] ?? 0),
                (string) ($_POST['mapping_type'] ?? 'EQUIVALENT'),
                (string) ($_POST['mapping_reason'] ?? ''),
                $uid,
                $conf
            );
            UI\jsonOut(['ok' => true, 'id' => $mapId], 201);
        } elseif ($action === 'approve_legacy_mapping') {
            UI\requireApiAccess($uid, 'cm.catalog.approve');
            CmLegacyControlService::approveMapping($db, (int) ($_POST['mapping_id'] ?? 0), $uid, (int) ($_POST['row_version'] ?? 0));
            UI\jsonOut(['ok' => true]);
        } elseif ($action === 'reject_legacy_mapping') {
            UI\requireApiAccess($uid, 'cm.catalog.approve');
            CmLegacyControlService::rejectMapping(
                $db,
                (int) ($_POST['mapping_id'] ?? 0),
                $uid,
                (int) ($_POST['row_version'] ?? 0),
                (string) ($_POST['reason'] ?? '')
            );
            UI\jsonOut(['ok' => true]);
        } elseif ($action === 'revoke_legacy_mapping') {
            UI\requireApiAccess($uid, 'cm.catalog.approve');
            CmLegacyControlService::revokeMapping(
                $db,
                (int) ($_POST['mapping_id'] ?? 0),
                $uid,
                (int) ($_POST['row_version'] ?? 0),
                (string) ($_POST['revocation_reason'] ?? '')
            );
            UI\jsonOut(['ok' => true]);
        } elseif ($action === 'create_control_family') {
            UI\requireApiAccess($uid, 'cm.catalog.manage');
            $id = CmControlFamilyService::createFamily($db, $_POST, $uid);
            UI\jsonOut(['ok' => true, 'id' => $id], 201);
        } elseif ($action === 'update_control_family') {
            UI\requireApiAccess($uid, 'cm.catalog.manage');
            CmControlFamilyService::updateFamily(
                $db,
                (int) ($_POST['id'] ?? 0),
                $_POST,
                $uid,
                (int) ($_POST['row_version'] ?? 0)
            );
            UI\jsonOut(['ok' => true]);
        } elseif ($action === 'delete_control_family') {
            UI\requireApiAccess($uid, 'cm.catalog.manage');
            CmControlFamilyService::deleteFamily(
                $db,
                (int) ($_POST['id'] ?? $_POST['family_id'] ?? 0),
                $uid,
                (string) ($_POST['reason'] ?? '')
            );
            UI\jsonOut(['ok' => true]);
        } elseif ($action === 'import_measures_to_legacy_control') {
            UI\requireApiAccess($uid, 'cm.catalog.manage');
            $rawIds = $_POST['measure_ids'] ?? [];
            if (!is_array($rawIds)) {
                $rawIds = array_filter(explode(',', (string) $rawIds), static fn(string $v): bool => trim($v) !== '');
            }
            $res = CmLegacyMeasureMapService::importMeasuresToLegacyControl(
                $db,
                (int) ($_POST['framework_control_id'] ?? 0),
                $rawIds,
                $uid,
                $_POST
            );
            UI\jsonOut(['ok' => true, 'data' => $res]);
        } elseif ($action === 'remove_measure_from_legacy_control') {
            UI\requireApiAccess($uid, 'cm.catalog.manage');
            $rawIds = $_POST['measure_ids'] ?? [];
            if (!is_array($rawIds)) {
                $rawIds = array_filter(explode(',', (string) $rawIds), static fn(string $v): bool => trim($v) !== '');
            }
            if (!empty($_POST['measure_id'])) {
                $rawIds[] = (int) $_POST['measure_id'];
            }
            $removed = CmLegacyMeasureMapService::removeMeasuresFromLegacyControl(
                $db,
                (int) ($_POST['framework_control_id'] ?? 0),
                $rawIds,
                $uid,
                (string) ($_POST['reason'] ?? '')
            );
            UI\jsonOut(['ok' => true, 'removed_count' => $removed]);
        } elseif ($action === 'import_controls_to_family') {
            UI\requireApiAccess($uid, 'cm.catalog.manage');
            $track = strtolower(trim((string) ($_POST['track'] ?? '')));
            $hasFw = isset($_POST['framework_control_ids']) && $_POST['framework_control_ids'] !== '' && $_POST['framework_control_ids'] !== [];
            if ($track === 'legacy' || $hasFw) {
                throw new CmValidationException(
                    'Legacy Control import into Control Families is disabled (R2 / DEC-ARCH-04). Only active Security Controls may be imported into Control Families.'
                );
            }
            $rawIds = $_POST['security_control_ids'] ?? $_POST['enterprise_control_ids'] ?? [];
            if (!is_array($rawIds)) {
                $rawIds = array_filter(explode(',', (string) $rawIds), static fn(string $v): bool => trim($v) !== '');
            }
            $res = CmControlFamilyService::importControlsToFamily($db, (int) ($_POST['family_id'] ?? 0), $rawIds, $uid);
            UI\jsonOut(['ok' => true, 'track' => 'security', 'data' => $res]);
        } elseif ($action === 'remove_control_from_family') {
            UI\requireApiAccess($uid, 'cm.catalog.manage');
            $fid = (int) ($_POST['family_id'] ?? 0);
            $reason = (string) ($_POST['removal_reason'] ?? '');
            $track = strtolower(trim((string) ($_POST['track'] ?? '')));

            // Support batch deletion (enterprise_control_ids[] / framework_control_ids[]) and single deletion
            $entIds = $_POST['enterprise_control_ids'] ?? [];
            $fwIds = $_POST['framework_control_ids'] ?? [];
            if (!is_array($entIds)) {
                $entIds = array_filter(explode(',', (string) $entIds), static fn(string $v): bool => trim($v) !== '');
            }
            if (!is_array($fwIds)) {
                $fwIds = array_filter(explode(',', (string) $fwIds), static fn(string $v): bool => trim($v) !== '');
            }

            $singleEnt = (int) ($_POST['enterprise_control_id'] ?? 0);
            $singleFw = (int) ($_POST['framework_control_id'] ?? 0);
            if ($singleEnt > 0) {
                $entIds[] = $singleEnt;
            }
            if ($singleFw > 0) {
                $fwIds[] = $singleFw;
            }
            if ($track === 'enterprise' && empty($entIds) && !empty($fwIds)) {
                $entIds = $fwIds;
                $fwIds = [];
            }

            $entIds = array_values(array_unique(array_filter(array_map('intval', $entIds), static fn(int $v): bool => $v > 0)));
            $fwIds = array_values(array_unique(array_filter(array_map('intval', $fwIds), static fn(int $v): bool => $v > 0)));
            if ($entIds === [] && $fwIds === []) {
                UI\jsonOut(['ok' => false, 'error' => 'Select at least one control to delete from the Control Family.'], 422);
            }

            $removedCount = 0;
            $db->beginTransaction();
            try {
                foreach ($entIds as $ecid) {
                    CmControlFamilyService::removeControlFromFamily($db, $fid, $ecid, $uid, $reason);
                    $removedCount++;
                }
                foreach ($fwIds as $fcid) {
                    CmControlFamilyService::removeFrameworkControlFromFamily($db, $fid, $fcid, $uid, $reason);
                    $removedCount++;
                }
                $db->commit();
            } catch (\Throwable $e) {
                if ($db->inTransaction()) {
                    $db->rollBack();
                }
                throw $e;
            }
            UI\jsonOut(['ok' => true, 'removed_count' => $removedCount]);
        } elseif ($action === 'cm_import_preview') {
            UI\requireApiAccess($uid, 'cm.catalog.manage');
            CmImportV2FeatureGate::assertEnabled($db);
            if (!empty($_FILES['import_file'])) {
                $payload = CmHierarchyImportService::parseSpreadsheetUpload($_FILES['import_file']);
            } else {
                $payload = $isJsonReq ? ($jsonPayload ?? []) : $_POST;
            }
            $res = CmHierarchyImportService::preview($db, $payload, $uid);
            UI\jsonOut(['ok' => true, 'data' => $res]);
        } elseif ($action === 'cm_import_commit') {
            UI\requireApiAccess($uid, 'cm.catalog.manage');
            CmImportV2FeatureGate::assertEnabled($db);
            if (!empty($_FILES['import_file'])) {
                $payload = CmHierarchyImportService::parseSpreadsheetUpload($_FILES['import_file']);
                if (isset($_POST['preview_token'])) {
                    $payload['preview_token'] = trim((string) $_POST['preview_token']);
                }
                if (isset($_POST['preview_proof'])) {
                    $payload['preview_proof'] = trim((string) $_POST['preview_proof']);
                }
                $existingBatchId = isset($_POST['batch_id']) ? (int) $_POST['batch_id'] : null;
            } else {
                $payload = $isJsonReq ? ($jsonPayload ?? []) : $_POST;
                $existingBatchId = isset($payload['batch_id']) ? (int) $payload['batch_id'] : null;
            }
            $res = CmHierarchyImportService::commit($db, $payload, $uid, $existingBatchId);
            UI\jsonOut(['ok' => true, 'data' => $res]);
        } elseif ($action === 'cm_import_resolve_conflict') {
            UI\requireApiAccess($uid, 'cm.catalog.manage');
            CmImportV2FeatureGate::assertEnabled($db);
            $payload = $isJsonReq ? ($jsonPayload ?? []) : $_POST;
            $res = CmHierarchyImportService::resolveConflict(
                $db,
                (int) ($payload['batch_id'] ?? 0),
                (int) ($payload['item_id'] ?? 0),
                (string) ($payload['resolution'] ?? ''),
                $uid,
                isset($payload['expected_row_version']) ? (int) $payload['expected_row_version'] : null,
                (string) ($payload['resolution_reason'] ?? ''),
                is_array($payload['source_data'] ?? null) ? $payload['source_data'] : []
            );
            UI\jsonOut(['ok' => true, 'data' => $res]);
        }
        UI\jsonOut(['ok' => false, 'error' => 'Unknown action'], 400);
    }

    UI\jsonOut(['ok' => false, 'error' => 'Method not allowed'], 405);
} catch (CmFeatureDisabledException $e) {
    UI\jsonOut(['ok' => false, 'error_code' => $e->getErrorCode(), 'error' => $e->getMessage()], 503);
} catch (CmConflictException $e) {
    UI\jsonOut(['ok' => false, 'error' => $e->getMessage()], 409);
} catch (CmAuthorizationException $e) {
    UI\jsonOut(['ok' => false, 'error' => $e->getMessage()], 403);
} catch (CmValidationException $e) {
    UI\jsonOut(['ok' => false, 'error' => $e->getMessage()], 422);
} catch (\Throwable $e) {
    UI\jsonOut(['ok' => false, 'error' => 'Internal error'], 500);
} finally {
    db_close($db);
}
