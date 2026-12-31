<?php
declare(strict_types=1);

namespace Cm;

use PDO;

require_once __DIR__ . '/CmAuditService.php';
require_once __DIR__ . '/CmScopeService.php';
require_once __DIR__ . '/CmControlFamilyService.php';

/**
 * R7-W9: Authoritative Read-Only End-to-End Traceability Projection Service.
 *
 * Projects the verified 5-level hierarchy without N+1 queries:
 *   Level 1: Legacy Control (framework_controls + cm_legacy_control_registry)
 *   Level 2: Legacy–Enterprise Mappings (cm_legacy_enterprise_map)
 *   Level 3: Control Families (cm_control_family_map + cm_control_families)
 *   Level 4: Scoped Implementations & Teams (cm_control_implementations + cm_implementation_teams)
 *   Level 5: Dependent Control Measures + Assessments + Evidence counts
 *            (cm_implementation_measures + cm_measure_catalog + cm_control_measure_map
 *             + cm_measure_assessments + cm_evidence_attachments)
 *
 * Security:
 * - Enforces CmScopeService::canAccessLegacyControl() and implementationWhereSql().
 * - Never exposes raw evidence storage_path or file_name.
 * - Strictly read-only (zero writes, zero CE/OCE mutations).
 */
final class CmTraceabilityService
{
    /**
     * Batch-load Legacy–Enterprise mapping counts for a page of Legacy Control IDs (OPT-04).
     *
     * @param int[] $frameworkControlIds
     * @return array<int, array{total:int,approved:int,non_approved:int}>
     */
    public static function getLegacyMappingCountsBatch(PDO $db, int $uid, array $frameworkControlIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $frameworkControlIds), static fn(int $v): bool => $v > 0)));
        if ($ids === [] || !CmScopeService::hasValidScope($db, $uid)) {
            return [];
        }

        $legacyScopeSql = CmScopeService::legacyControlWhereSql($db, $uid, 'lcr');
        if ($legacyScopeSql === '1=0') {
            return [];
        }

        $in = implode(',', $ids);
        $stmt = $db->query(
            "SELECT lcr.framework_control_id,
                    COUNT(lem.id) AS total_cnt,
                    SUM(CASE WHEN lem.mapping_status = 'APPROVED' THEN 1 ELSE 0 END) AS approved_cnt,
                    SUM(CASE WHEN lem.mapping_status <> 'APPROVED' THEN 1 ELSE 0 END) AS non_approved_cnt
             FROM cm_legacy_control_registry lcr
             LEFT JOIN cm_legacy_enterprise_map lem ON lem.legacy_registry_id = lcr.id
             WHERE lcr.framework_control_id IN ({$in})
               AND ({$legacyScopeSql})
             GROUP BY lcr.framework_control_id"
        );
        $directFamiliesByFc = CmControlFamilyService::getActiveFamiliesByFrameworkControlIds($db, $ids);
        $out = [];
        if ($stmt) {
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $fcId = (int) $r['framework_control_id'];
                $out[$fcId] = [
                    'total' => (int) ($r['total_cnt'] ?? 0),
                    'approved' => (int) ($r['approved_cnt'] ?? 0),
                    'non_approved' => (int) ($r['non_approved_cnt'] ?? 0),
                    'direct_families' => $directFamiliesByFc[$fcId] ?? [],
                ];
            }
        }
        foreach ($directFamiliesByFc as $fcId => $fams) {
            if (!isset($out[$fcId])) {
                $out[$fcId] = [
                    'total' => 0,
                    'approved' => 0,
                    'non_approved' => 0,
                    'direct_families' => $fams,
                ];
            }
        }
        return $out;
    }

    /**
     * Full 5-level read-only traceability hierarchy for a single Legacy Control.
     * Fixed O(1) query count (2 queries if unmapped; <= 7 queries if fully populated).
     *
     * @return array<string, mixed>
     */
    public static function getLegacyTraceability(PDO $db, int $uid, int $frameworkControlId): array
    {
        if ($frameworkControlId <= 0) {
            throw new CmValidationException('Valid framework_control_id is required.');
        }
        if (!CmScopeService::canAccessLegacyControl($db, $uid, $frameworkControlId)) {
            throw new CmAuthorizationException('Scope violation: legacy control is outside your assigned scope or is protected.');
        }

        // Q1: Level 1 — Legacy Control + Registry
        $lStmt = $db->prepare(
            "SELECT lcr.id AS registry_id, lcr.framework_control_id, lcr.source_type,
                    lcr.source_reference, lcr.classification, lcr.lifecycle_status,
                    lcr.governance_status, lcr.mapping_eligible, lcr.scope_type, lcr.scope_id,
                    fc.short_name, fc.long_name, fc.control_number, fc.control_status, fc.deleted
             FROM cm_legacy_control_registry lcr
             INNER JOIN framework_controls fc ON fc.id = lcr.framework_control_id
             WHERE lcr.framework_control_id = :fcid
             LIMIT 1"
        );
        $lStmt->execute([':fcid' => $frameworkControlId]);
        $legacy = $lStmt->fetch(PDO::FETCH_ASSOC);
        if (!$legacy) {
            throw new CmValidationException('Legacy control not found in registry.');
        }

        $directFamilies = CmControlFamilyService::getActiveFamiliesByFrameworkControlIds($db, [$frameworkControlId])[$frameworkControlId] ?? [];
        $directMeasures = class_exists(CmLegacyMeasureMapService::class)
            ? (CmLegacyMeasureMapService::getActiveMeasuresByFrameworkControlIds($db, [$frameworkControlId])[$frameworkControlId] ?? [])
            : [];
        $sourceFrameworks = class_exists(CmLegacyMeasureMapService::class)
            ? (CmLegacyMeasureMapService::getSourceFrameworksBatch($db, [$frameworkControlId])[$frameworkControlId] ?? [])
            : [];

        $legacyNode = [
            'framework_control_id' => (int) $legacy['framework_control_id'],
            'registry_id' => (int) $legacy['registry_id'],
            'short_name' => (string) ($legacy['short_name'] ?? ''),
            'long_name' => $legacy['long_name'] !== null ? (string) $legacy['long_name'] : null,
            'control_number' => (string) ($legacy['control_number'] ?? ''),
            'source_type' => (string) $legacy['source_type'],
            'source_reference' => $legacy['source_reference'] !== null ? (string) $legacy['source_reference'] : null,
            'source_frameworks' => $sourceFrameworks,
            'classification' => (string) $legacy['classification'],
            'lifecycle_status' => (string) $legacy['lifecycle_status'],
            'governance_status' => (string) $legacy['governance_status'],
            'mapping_eligible' => (bool) $legacy['mapping_eligible'],
            'deleted' => (int) $legacy['deleted'],
            'control_status' => (int) $legacy['control_status'],
            'direct_families' => $directFamilies,
            'direct_measures' => $directMeasures,
        ];

        // Q2: Level 2 — Legacy–Enterprise Mappings + Enterprise Control + Owner/Maker/Checker names
        $mStmt = $db->prepare(
            "SELECT lem.id AS mapping_id, lem.enterprise_control_id, lem.enterprise_control_version,
                    lem.mapping_type, lem.mapping_status, lem.mapping_confidence, lem.mapping_reason,
                    lem.maker_user_id, um.name AS maker_name,
                    lem.checker_user_id, uc.name AS checker_name,
                    lem.approved_at, lem.effective_from, lem.effective_to, lem.version AS mapping_version,
                    cl.control_id AS enterprise_code, cl.title AS enterprise_title,
                    cl.framework, cl.domain, cl.status AS enterprise_status,
                    cl.approval_status AS enterprise_approval_status,
                    cl.owner_user_id, uo.name AS owner_name
             FROM cm_legacy_enterprise_map lem
             INNER JOIN ce_control_library cl ON cl.id = lem.enterprise_control_id
             LEFT JOIN user uo ON uo.value = cl.owner_user_id
             LEFT JOIN user um ON um.value = lem.maker_user_id
             LEFT JOIN user uc ON uc.value = lem.checker_user_id
             WHERE lem.legacy_registry_id = :regid
             ORDER BY CASE WHEN lem.mapping_status = 'APPROVED' THEN 0
                           WHEN lem.mapping_status = 'PROPOSED' THEN 1
                           ELSE 2 END ASC,
                      cl.control_id ASC, lem.id DESC"
        );
        $mStmt->execute([':regid' => (int) $legacy['registry_id']]);
        $mappingRows = $mStmt->fetchAll(PDO::FETCH_ASSOC);

        if ($mappingRows === []) {
            return [
                'legacy_control' => $legacyNode,
                'summary' => [
                    'total_mappings' => 0,
                    'approved_mappings' => 0,
                    'non_approved_mappings' => 0,
                    'distinct_families' => count($directFamilies),
                    'scoped_implementations' => 0,
                    'distinct_measures' => count($directMeasures),
                    'direct_measures_count' => count($directMeasures),
                ],
                'direct_measures' => $directMeasures,
                'enterprise_mappings' => [],
            ];
        }

        $entIds = array_values(array_unique(array_map(
            static fn(array $r): int => (int) $r['enterprise_control_id'],
            $mappingRows
        )));
        $entIn = implode(',', $entIds);

        // Q3: Level 3 — Active Control Families per Enterprise Control (deduplicated)
        $familiesByEnt = CmControlFamilyService::getActiveFamiliesByEnterpriseControlIds($db, $entIds);

        // Q4: Level 4 — Scoped Implementations per Enterprise Control
        $implScopeSql = CmScopeService::implementationWhereSql($db, $uid, 'ci');
        $implRows = [];
        if ($implScopeSql !== '1=0') {
            $iStmt = $db->query(
                "SELECT ci.id AS implementation_id, ci.library_control_id, ci.scope_type, ci.scope_id,
                        ci.primary_team_id, pt.name AS primary_team_name,
                        ci.framework_control_id AS bridge_framework_control_id,
                        ci.status, ci.assessment_cycle, ci.next_review_date
                 FROM cm_control_implementations ci
                 LEFT JOIN team pt ON pt.value = ci.primary_team_id
                 WHERE ci.library_control_id IN ({$entIn})
                   AND ({$implScopeSql})
                 ORDER BY ci.id ASC"
            );
            $implRows = $iStmt ? $iStmt->fetchAll(PDO::FETCH_ASSOC) : [];
        }

        $implIds = array_values(array_unique(array_map(
            static fn(array $r): int => (int) $r['implementation_id'],
            $implRows
        )));

        $teamsByImpl = [];
        $measuresByImpl = [];

        if ($implIds !== []) {
            $implIn = implode(',', $implIds);

            // Q5: Primary & Supporting Teams per Implementation
            $tStmt = $db->query(
                "SELECT it.implementation_id, it.team_id, it.assignment_type, t.name AS team_name
                 FROM cm_implementation_teams it
                 LEFT JOIN team t ON t.value = it.team_id
                 WHERE it.implementation_id IN ({$implIn})
                 ORDER BY it.assignment_type ASC, t.name ASC, it.team_id ASC"
            );
            if ($tStmt) {
                foreach ($tStmt->fetchAll(PDO::FETCH_ASSOC) as $tr) {
                    $iid = (int) $tr['implementation_id'];
                    $teamsByImpl[$iid][] = [
                        'team_id' => (int) $tr['team_id'],
                        'team_name' => $tr['team_name'] !== null ? (string) $tr['team_name'] : ('Team #' . (int) $tr['team_id']),
                        'assignment_type' => (string) $tr['assignment_type'],
                    ];
                }
            }

            // Q6: Level 5 — Dependent Measures per Implementation (deduplicated by implementation_id + measure_id)
            $imStmt = $db->query(
                "SELECT im.id AS implementation_measure_id, im.implementation_id, ci.library_control_id,
                        im.measure_id, im.applicability, im.is_mandatory AS im_is_mandatory,
                        im.owner_team_id, ot.name AS owner_team_name,
                        im.primary_team_mode, im.implementation_status,
                        mc.measure_code, mc.measure_name, mc.description AS measure_description,
                        mc.measure_type, mc.default_criticality, mc.lifecycle_status AS definition_status,
                        cmm.is_mandatory AS map_is_mandatory, cmm.criticality AS map_criticality,
                        cmm.weight_l, cmm.weight_i, cmm.version AS map_version
                 FROM cm_implementation_measures im
                 INNER JOIN cm_control_implementations ci ON ci.id = im.implementation_id
                 INNER JOIN cm_measure_catalog mc ON mc.id = im.measure_id
                 LEFT JOIN team ot ON ot.value = im.owner_team_id
                 LEFT JOIN cm_control_measure_map cmm
                     ON cmm.library_control_id = ci.library_control_id
                    AND cmm.measure_id = im.measure_id
                    AND (cmm.effective_to IS NULL OR cmm.effective_to >= CURDATE())
                 WHERE im.implementation_id IN ({$implIn})
                 ORDER BY im.implementation_id ASC, mc.measure_code ASC, cmm.version DESC, im.id ASC"
            );
            $imRows = $imStmt ? $imStmt->fetchAll(PDO::FETCH_ASSOC) : [];

            $dedupedIm = [];
            $imIds = [];
            foreach ($imRows as $imr) {
                $iid = (int) $imr['implementation_id'];
                $mid = (int) $imr['measure_id'];
                $dedupeKey = $iid . ':' . $mid;
                if (isset($dedupedIm[$dedupeKey])) {
                    continue;
                }
                $dedupedIm[$dedupeKey] = $imr;
                $imIds[] = (int) $imr['implementation_measure_id'];
            }

            // Q7: Latest Measure Assessments & Non-Archived Evidence Counts (no paths/names)
            $latestAssessByIm = [];
            $evidenceByIm = [];
            if ($imIds !== []) {
                $imIn = implode(',', array_values(array_unique($imIds)));

                $maStmt = $db->query(
                    "SELECT ma.id AS assessment_id, ma.implementation_measure_id,
                            ma.assessment_period, ma.assessment_state, ma.validation_status,
                            ma.workflow_status, ma.oce_l, ma.oce_i, ma.approved_at, ma.created_at
                     FROM cm_measure_assessments ma
                     WHERE ma.implementation_measure_id IN ({$imIn})
                     ORDER BY CASE WHEN ma.workflow_status = 'approved' THEN 0
                                   WHEN ma.workflow_status = 'submitted' THEN 1
                                   ELSE 2 END ASC,
                              ma.id DESC"
                );
                if ($maStmt) {
                    foreach ($maStmt->fetchAll(PDO::FETCH_ASSOC) as $mar) {
                        $imid = (int) $mar['implementation_measure_id'];
                        if (!isset($latestAssessByIm[$imid])) {
                            $latestAssessByIm[$imid] = $mar;
                        }
                    }
                }

                $evStmt = $db->query(
                    "SELECT ma.implementation_measure_id,
                            COUNT(DISTINCT ev.id) AS total_cnt,
                            COUNT(DISTINCT CASE WHEN ev.validation_state = 'VERIFIED' THEN ev.id END) AS verified_cnt,
                            COUNT(DISTINCT CASE WHEN ev.validation_state = 'UNVERIFIED' THEN ev.id END) AS unverified_cnt,
                            COUNT(DISTINCT CASE WHEN ev.validation_state = 'REJECTED' THEN ev.id END) AS rejected_cnt
                     FROM cm_evidence_attachments ev
                     INNER JOIN cm_measure_assessments ma
                         ON ev.entity_type = 'MEASURE_ASSESSMENT' AND ev.entity_id = ma.id
                     WHERE ma.implementation_measure_id IN ({$imIn})
                       AND ev.is_archived = 0
                     GROUP BY ma.implementation_measure_id"
                );
                if ($evStmt) {
                    foreach ($evStmt->fetchAll(PDO::FETCH_ASSOC) as $evr) {
                        $imid = (int) $evr['implementation_measure_id'];
                        $evidenceByIm[$imid] = [
                            'has_evidence' => ((int) $evr['total_cnt']) > 0,
                            'total_count' => (int) $evr['total_cnt'],
                            'verified_count' => (int) $evr['verified_cnt'],
                            'unverified_count' => (int) $evr['unverified_cnt'],
                            'rejected_count' => (int) $evr['rejected_cnt'],
                        ];
                    }
                }
            }

            foreach ($dedupedIm as $imr) {
                $iid = (int) $imr['implementation_id'];
                $imid = (int) $imr['implementation_measure_id'];
                $ma = $latestAssessByIm[$imid] ?? null;
                $ev = $evidenceByIm[$imid] ?? [
                    'has_evidence' => false,
                    'total_count' => 0,
                    'verified_count' => 0,
                    'unverified_count' => 0,
                    'rejected_count' => 0,
                ];

                $isMandatory = $imr['map_is_mandatory'] !== null
                    ? ((int) $imr['map_is_mandatory'] === 1 || (int) $imr['im_is_mandatory'] === 1)
                    : ((int) $imr['im_is_mandatory'] === 1);

                $measuresByImpl[$iid][] = [
                    'implementation_measure_id' => $imid,
                    'measure_id' => (int) $imr['measure_id'],
                    'measure_code' => (string) $imr['measure_code'],
                    'measure_name' => (string) $imr['measure_name'],
                    'description' => $imr['measure_description'] !== null ? (string) $imr['measure_description'] : null,
                    'measure_type' => (string) $imr['measure_type'],
                    'is_mandatory' => $isMandatory,
                    'criticality' => (string) ($imr['map_criticality'] ?? $imr['default_criticality'] ?? 'normal'),
                    'weight_l' => $imr['weight_l'] !== null ? (float) $imr['weight_l'] : null,
                    'weight_i' => $imr['weight_i'] !== null ? (float) $imr['weight_i'] : null,
                    'owner_team_id' => (int) $imr['owner_team_id'],
                    'owner_team_name' => $imr['owner_team_name'] !== null ? (string) $imr['owner_team_name'] : ('Team #' . (int) $imr['owner_team_id']),
                    'primary_team_mode' => (string) $imr['primary_team_mode'],
                    'applicability' => (string) $imr['applicability'],
                    'definition_status' => (string) $imr['definition_status'],
                    'implementation_status' => (string) $imr['implementation_status'],
                    'assessment' => $ma ? [
                        'has_assessment' => true,
                        'assessment_id' => (int) $ma['assessment_id'],
                        'assessment_period' => (string) $ma['assessment_period'],
                        'assessment_state' => (string) $ma['assessment_state'],
                        'workflow_status' => (string) $ma['workflow_status'],
                        'validation_status' => (string) $ma['validation_status'],
                        'oce_l' => $ma['oce_l'] !== null ? (float) $ma['oce_l'] : null,
                        'oce_i' => $ma['oce_i'] !== null ? (float) $ma['oce_i'] : null,
                        'approved_at' => $ma['approved_at'] !== null ? (string) $ma['approved_at'] : null,
                    ] : [
                        'has_assessment' => false,
                        'assessment_id' => null,
                        'assessment_period' => null,
                        'assessment_state' => 'NOT_ASSESSED',
                        'workflow_status' => null,
                        'validation_status' => null,
                        'oce_l' => null,
                        'oce_i' => null,
                        'approved_at' => null,
                    ],
                    'evidence' => $ev,
                ];
            }
        }

        // Index implementations by library_control_id
        $implsByEnt = [];
        foreach ($implRows as $ir) {
            $eid = (int) $ir['library_control_id'];
            $iid = (int) $ir['implementation_id'];
            $supportingTeams = [];
            foreach ($teamsByImpl[$iid] ?? [] as $tm) {
                if ($tm['assignment_type'] === 'SUPPORTING') {
                    $supportingTeams[] = [
                        'team_id' => $tm['team_id'],
                        'team_name' => $tm['team_name'],
                    ];
                }
            }
            $implsByEnt[$eid][] = [
                'implementation_id' => $iid,
                'scope_type' => (string) $ir['scope_type'],
                'scope_id' => (int) $ir['scope_id'],
                'status' => (string) $ir['status'],
                'assessment_cycle' => (string) $ir['assessment_cycle'],
                'next_review_date' => $ir['next_review_date'] !== null ? (string) $ir['next_review_date'] : null,
                'primary_team_id' => (int) $ir['primary_team_id'],
                'primary_team_name' => $ir['primary_team_name'] !== null ? (string) $ir['primary_team_name'] : ('Team #' . (int) $ir['primary_team_id']),
                'supporting_teams' => $supportingTeams,
                'measures' => $measuresByImpl[$iid] ?? [],
            ];
        }

        // Assemble final hierarchy & deduplicated summary metrics
        $approvedCount = 0;
        $nonApprovedCount = 0;
        $distinctFamilyIds = [];
        foreach ($directFamilies as $df) {
            $distinctFamilyIds[(int) $df['id']] = true;
        }
        $distinctImplIds = [];
        $distinctMeasureKeys = [];
        foreach ($directMeasures as $dm) {
            $distinctMeasureKeys['direct:' . $dm['measure_id']] = true;
        }
        $mappingsOut = [];

        foreach ($mappingRows as $mr) {
            $eid = (int) $mr['enterprise_control_id'];
            $isApproved = ((string) $mr['mapping_status'] === 'APPROVED');
            if ($isApproved) {
                $approvedCount++;
            } else {
                $nonApprovedCount++;
            }

            $fams = $familiesByEnt[$eid] ?? [];
            foreach ($fams as $f) {
                $distinctFamilyIds[(int) $f['id']] = true;
            }

            $implList = [];
            foreach ($implsByEnt[$eid] ?? [] as $imp) {
                $imp['owner_user_id'] = $mr['owner_user_id'] !== null ? (int) $mr['owner_user_id'] : null;
                $imp['owner_name'] = $mr['owner_name'] !== null ? (string) $mr['owner_name'] : null;
                $distinctImplIds[(int) $imp['implementation_id']] = true;
                foreach ($imp['measures'] as $ms) {
                    $distinctMeasureKeys[$imp['implementation_id'] . ':' . $ms['measure_id']] = true;
                }
                $implList[] = $imp;
            }

            $mappingsOut[] = [
                'mapping_id' => (int) $mr['mapping_id'],
                'enterprise_control_id' => $eid,
                'enterprise_code' => (string) $mr['enterprise_code'],
                'enterprise_title' => (string) $mr['enterprise_title'],
                'framework' => (string) ($mr['framework'] ?? ''),
                'domain' => (string) ($mr['domain'] ?? ''),
                'enterprise_status' => (string) ($mr['enterprise_status'] ?? ''),
                'enterprise_approval_status' => (string) ($mr['enterprise_approval_status'] ?? ''),
                'owner_user_id' => $mr['owner_user_id'] !== null ? (int) $mr['owner_user_id'] : null,
                'owner_name' => $mr['owner_name'] !== null ? (string) $mr['owner_name'] : null,
                'mapping_type' => (string) $mr['mapping_type'],
                'mapping_status' => (string) $mr['mapping_status'],
                'is_approved' => $isApproved,
                'mapping_confidence' => $mr['mapping_confidence'] !== null ? (float) $mr['mapping_confidence'] : null,
                'mapping_reason' => (string) ($mr['mapping_reason'] ?? ''),
                'maker_user_id' => (int) $mr['maker_user_id'],
                'maker_name' => $mr['maker_name'] !== null ? (string) $mr['maker_name'] : null,
                'checker_user_id' => $mr['checker_user_id'] !== null ? (int) $mr['checker_user_id'] : null,
                'checker_name' => $mr['checker_name'] !== null ? (string) $mr['checker_name'] : null,
                'approved_at' => $mr['approved_at'] !== null ? (string) $mr['approved_at'] : null,
                'effective_from' => $mr['effective_from'] !== null ? (string) $mr['effective_from'] : null,
                'effective_to' => $mr['effective_to'] !== null ? (string) $mr['effective_to'] : null,
                'families' => $fams,
                'implementations' => $implList,
            ];
        }

        return [
            'legacy_control' => $legacyNode,
            'summary' => [
                'total_mappings' => count($mappingsOut),
                'approved_mappings' => $approvedCount,
                'non_approved_mappings' => $nonApprovedCount,
                'distinct_families' => count($distinctFamilyIds),
                'scoped_implementations' => count($distinctImplIds),
                'distinct_measures' => count($distinctMeasureKeys),
                'direct_measures_count' => count($directMeasures),
            ],
            'direct_measures' => $directMeasures,
            'enterprise_mappings' => $mappingsOut,
        ];
    }

    /**
     * P4: Authoritative Read-Only Top-Down Hierarchy Projection (L1 -> L2 -> L3).
     * Fixed O(1) query count (<= 5 queries total; zero N+1; enforces CmScopeService).
     *
     * Distinguishes Standardized Enterprise Security Controls (cm_control_family_map)
     * from Grandfathered Legacy Security Controls (cm_control_family_framework_map)
     * and attaches dependent L3 Control Measures (cm_measure_catalog) without duplicating records.
     *
     * @return array<string, mixed>
     */
    public static function getFamilyHierarchy(PDO $db, int $uid, int $familyId, string $q = ''): array
    {
        if (!CmScopeService::hasValidScope($db, $uid)) {
            throw new CmAuthorizationException('Scope violation: no valid RBAC scope assigned.');
        }
        if ($familyId <= 0) {
            throw new CmValidationException('Valid family_id is required.');
        }
        if (!CmControlFamilyService::hasSchema($db)) {
            throw new CmValidationException('Control Family schema is not initialized.');
        }

        $q = trim($q);

        // Q1: L1 Control Family metadata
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

        // Q2: L2 Standardized Enterprise Security Controls under this Family
        $stdWhere = ["cfm.family_id = :fid", "cfm.membership_status = 'ACTIVE'"];
        $stdParams = [':fid' => $familyId];
        if ($q !== '') {
            $stdWhere[] = '(cl.control_id LIKE :q OR cl.title LIKE :q OR cl.domain LIKE :q)';
            $stdParams[':q'] = '%' . $q . '%';
        }
        $stdStmt = $db->prepare(
            "SELECT cl.id AS enterprise_control_id, cl.control_id, cl.title, cl.framework, cl.domain,
                    cl.status, cl.approval_status, cfm.membership_status, cfm.added_at
             FROM cm_control_family_map cfm
             INNER JOIN ce_control_library cl ON cl.id = cfm.enterprise_control_id
             WHERE " . implode(' AND ', $stdWhere) . "
             ORDER BY cl.control_id ASC, cl.id ASC"
        );
        $stdStmt->execute($stdParams);
        $stdRows = $stdStmt->fetchAll(PDO::FETCH_ASSOC);

        // Q3: L2 Grandfathered Legacy Controls under this Family (scoped by CmScopeService)
        $legRows = [];
        $legRegistryIds = [];
        if (CmControlFamilyService::hasFrameworkMapSchema($db)) {
            $legacyScopeSql = CmScopeService::legacyControlWhereSql($db, $uid, 'lcr');
            if ($legacyScopeSql !== '1=0') {
                $legWhere = [
                    'cffm.family_id = :fid',
                    "cffm.membership_status = 'ACTIVE'",
                    'fc.deleted = 0',
                    "COALESCE(fc.control_origin, '') <> 'cm_bridge'",
                    "({$legacyScopeSql})",
                ];
                $legParams = [':fid' => $familyId];
                if ($q !== '') {
                    $legWhere[] = '(fc.short_name LIKE :q OR fc.control_number LIKE :q OR CAST(fc.id AS CHAR) LIKE :q)';
                    $legParams[':q'] = '%' . $q . '%';
                }
                $legStmt = $db->prepare(
                    "SELECT fc.id AS framework_control_id, fc.short_name, fc.control_number, fc.control_status,
                            lcr.id AS registry_id, lcr.classification, lcr.lifecycle_status, lcr.source_type,
                            cffm.membership_status, cffm.added_at
                     FROM cm_control_family_framework_map cffm
                     INNER JOIN framework_controls fc ON fc.id = cffm.framework_control_id
                     INNER JOIN cm_legacy_control_registry lcr ON lcr.framework_control_id = fc.id
                     WHERE " . implode(' AND ', $legWhere) . "
                     ORDER BY fc.id ASC"
                );
                $legStmt->execute($legParams);
                $legRows = $legStmt->fetchAll(PDO::FETCH_ASSOC);
                foreach ($legRows as $lr) {
                    $rid = (int) ($lr['registry_id'] ?? 0);
                    if ($rid > 0) {
                        $legRegistryIds[$rid] = $rid;
                    }
                }
            }
        }

        // Q4: Approved Legacy -> Enterprise mappings for Legacy Controls on this Family
        $legacyMapByRegId = [];
        $allEnterpriseIds = [];
        foreach ($stdRows as $sr) {
            $eid = (int) $sr['enterprise_control_id'];
            if ($eid > 0) {
                $allEnterpriseIds[$eid] = $eid;
            }
        }
        if ($legRegistryIds !== []) {
            $inReg = implode(',', array_values($legRegistryIds));
            $lemStmt = $db->query(
                "SELECT lem.legacy_registry_id, lem.enterprise_control_id, lem.mapping_type, lem.mapping_status,
                        cl.control_id AS enterprise_code, cl.title AS enterprise_title
                 FROM cm_legacy_enterprise_map lem
                 INNER JOIN ce_control_library cl ON cl.id = lem.enterprise_control_id
                 WHERE lem.legacy_registry_id IN ({$inReg})
                   AND lem.mapping_status = 'APPROVED'
                 ORDER BY cl.control_id ASC"
            );
            if ($lemStmt) {
                foreach ($lemStmt->fetchAll(PDO::FETCH_ASSOC) as $mr) {
                    $rid = (int) $mr['legacy_registry_id'];
                    $eid = (int) $mr['enterprise_control_id'];
                    $legacyMapByRegId[$rid][] = [
                        'enterprise_control_id' => $eid,
                        'enterprise_code' => (string) $mr['enterprise_code'],
                        'enterprise_title' => (string) $mr['enterprise_title'],
                        'mapping_type' => (string) $mr['mapping_type'],
                    ];
                    if ($eid > 0) {
                        $allEnterpriseIds[$eid] = $eid;
                    }
                }
            }
        }

        // Q5: L3 Control Measures for all involved Enterprise Controls (single batched query)
        $measuresByEnterpriseId = [];
        $distinctMeasureIds = [];
        if ($allEnterpriseIds !== []) {
            $inEnt = implode(',', array_values($allEnterpriseIds));
            $mStmt = $db->query(
                "SELECT cmm.library_control_id, mc.id AS measure_id, mc.measure_code, mc.measure_name,
                        mc.measure_type, cmm.criticality, cmm.is_mandatory, cmm.weight_l, cmm.weight_i
                 FROM cm_control_measure_map cmm
                 INNER JOIN cm_measure_catalog mc ON mc.id = cmm.measure_id
                 WHERE cmm.library_control_id IN ({$inEnt})
                   AND (cmm.effective_to IS NULL OR cmm.effective_to >= CURDATE())
                 ORDER BY cmm.library_control_id ASC, cmm.id ASC"
            );
            if ($mStmt) {
                foreach ($mStmt->fetchAll(PDO::FETCH_ASSOC) as $ms) {
                    $eid = (int) $ms['library_control_id'];
                    $mid = (int) $ms['measure_id'];
                    $measuresByEnterpriseId[$eid][] = [
                        'measure_id' => $mid,
                        'measure_code' => (string) $ms['measure_code'],
                        'measure_name' => (string) $ms['measure_name'],
                        'measure_type' => (string) ($ms['measure_type'] ?? ''),
                        'criticality' => (string) ($ms['criticality'] ?? 'normal'),
                        'is_mandatory' => (bool) ($ms['is_mandatory'] ?? false),
                    ];
                    $distinctMeasureIds[$mid] = true;
                }
            }
        }

        $ownersByEnterpriseId = CmControlOwnershipService::getOwnershipStatesBatch($db, array_keys($allEnterpriseIds));

        $standardizedOut = [];
        foreach ($stdRows as $sr) {
            $eid = (int) $sr['enterprise_control_id'];
            $ms = $measuresByEnterpriseId[$eid] ?? [];
            $ow = $ownersByEnterpriseId[$eid] ?? [
                'ownership_status' => 'OWNERSHIP_PENDING',
                'primary_team' => null,
                'supporting_teams' => [],
            ];
            $standardizedOut[] = [
                'control_track' => 'STANDARDIZED',
                'enterprise_control_id' => $eid,
                'control_id' => (string) $sr['control_id'],
                'title' => (string) $sr['title'],
                'framework' => (string) ($sr['framework'] ?? ''),
                'domain' => (string) ($sr['domain'] ?? ''),
                'status' => (string) ($sr['status'] ?? ''),
                'approval_status' => (string) ($sr['approval_status'] ?? ''),
                'ownership_status' => $ow['ownership_status'],
                'primary_team' => $ow['primary_team'],
                'supporting_teams' => $ow['supporting_teams'],
                'membership_status' => (string) $sr['membership_status'],
                'measure_count' => count($ms),
                'measures' => $ms,
            ];
        }

        $legFcIds = array_map(static fn(array $lr): int => (int) $lr['framework_control_id'], $legRows);
        $directLegacyMeasuresByFc = class_exists(CmLegacyMeasureMapService::class)
            ? CmLegacyMeasureMapService::getActiveMeasuresByFrameworkControlIds($db, $legFcIds)
            : [];
        $sourceFwsByFc = class_exists(CmLegacyMeasureMapService::class)
            ? CmLegacyMeasureMapService::getSourceFrameworksBatch($db, $legFcIds)
            : [];

        $legacyOut = [];
        foreach ($legRows as $lr) {
            $fcId = (int) $lr['framework_control_id'];
            $rid = (int) ($lr['registry_id'] ?? 0);
            $mappedEnt = $legacyMapByRegId[$rid] ?? [];
            $legMeasures = [];
            $seenMid = [];
            foreach ($directLegacyMeasuresByFc[$fcId] ?? [] as $dms) {
                $mid = (int) $dms['measure_id'];
                if (!isset($seenMid[$mid])) {
                    $seenMid[$mid] = true;
                    $distinctMeasureIds[$mid] = true;
                    $legMeasures[] = $dms;
                }
            }
            foreach ($mappedEnt as $me) {
                foreach ($measuresByEnterpriseId[$me['enterprise_control_id']] ?? [] as $ms) {
                    if (!isset($seenMid[$ms['measure_id']])) {
                        $seenMid[$ms['measure_id']] = true;
                        $ms['via_enterprise_code'] = $me['enterprise_code'];
                        $ms['mapping_source'] = 'ENTERPRISE_LINEAGE';
                        $legMeasures[] = $ms;
                    }
                }
            }
            $legacyOut[] = [
                'control_track' => 'LEGACY',
                'framework_control_id' => $fcId,
                'registry_id' => $rid,
                'short_name' => (string) $lr['short_name'],
                'control_number' => (string) ($lr['control_number'] ?? ''),
                'source_frameworks' => $sourceFwsByFc[$fcId] ?? [],
                'classification' => (string) ($lr['classification'] ?? ''),
                'lifecycle_status' => (string) ($lr['lifecycle_status'] ?? ''),
                'source_type' => (string) ($lr['source_type'] ?? ''),
                'membership_status' => (string) $lr['membership_status'],
                'mapping_status' => $mappedEnt !== [] ? 'MAPPED_APPROVED' : 'GRANDFATHERED_UNMAPPED',
                'mapped_enterprise_controls' => $mappedEnt,
                'direct_measure_count' => count($directLegacyMeasuresByFc[$fcId] ?? []),
                'measure_count' => count($legMeasures),
                'measures' => $legMeasures,
            ];
        }

        return [
            'family' => $family,
            'summary' => [
                'standardized_count' => count($standardizedOut),
                'legacy_count' => count($legacyOut),
                'total_controls' => count($standardizedOut) + count($legacyOut),
                'distinct_measures' => count($distinctMeasureIds),
            ],
            'standardized_controls' => $standardizedOut,
            'legacy_controls' => $legacyOut,
        ];
    }

    /**
     * P6: Page-batched Read-Only Inline Traceability Projection for Legacy Details.
     * Enforces <= 7 SQL queries per page (zero N+1) and CmScopeService isolation.
     *
     * @param int[] $frameworkControlIds
     * @return array<int, array<string, mixed>> Keyed by framework_control_id
     */
    public static function getLegacyTraceabilityBatch(PDO $db, int $uid, array $frameworkControlIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $frameworkControlIds), static fn(int $v): bool => $v > 0)));
        if ($ids === [] || !CmScopeService::hasValidScope($db, $uid)) {
            return [];
        }
        if (count($ids) > 100) {
            $ids = array_slice($ids, 0, 100);
        }

        $legacyScopeSql = CmScopeService::legacyControlWhereSql($db, $uid, 'lcr');
        if ($legacyScopeSql === '1=0') {
            return [];
        }

        $inFc = implode(',', $ids);

        // Q1: Level 1 — Legacy Controls + Registry (scoped)
        $lRows = $db->query(
            "SELECT lcr.id AS registry_id, lcr.framework_control_id, lcr.source_type,
                    lcr.source_reference, lcr.classification, lcr.lifecycle_status,
                    lcr.governance_status, lcr.mapping_eligible, lcr.scope_type, lcr.scope_id,
                    fc.short_name, fc.long_name, fc.control_number, fc.control_status, fc.deleted
             FROM cm_legacy_control_registry lcr
             INNER JOIN framework_controls fc ON fc.id = lcr.framework_control_id
             WHERE lcr.framework_control_id IN ({$inFc})
               AND ({$legacyScopeSql})"
        )->fetchAll(PDO::FETCH_ASSOC);

        if ($lRows === []) {
            return [];
        }

        $regIdToFcId = [];
        $fcIdsFound = [];
        foreach ($lRows as $lr) {
            $fcId = (int) $lr['framework_control_id'];
            $regId = (int) $lr['registry_id'];
            $regIdToFcId[$regId] = $fcId;
            $fcIdsFound[] = $fcId;
        }

        // Q2: Direct Legacy -> Control Families, Direct Measures (Migration 146), and Source Frameworks
        $directFamiliesByFc = CmControlFamilyService::getActiveFamiliesByFrameworkControlIds($db, $fcIdsFound);
        $directMeasuresByFc = class_exists(CmLegacyMeasureMapService::class)
            ? CmLegacyMeasureMapService::getActiveMeasuresByFrameworkControlIds($db, $fcIdsFound)
            : [];
        $sourceFwsByFc = class_exists(CmLegacyMeasureMapService::class)
            ? CmLegacyMeasureMapService::getSourceFrameworksBatch($db, $fcIdsFound)
            : [];

        // Q3: Level 2 — Legacy -> Enterprise Mappings
        $inReg = implode(',', array_keys($regIdToFcId));
        $mapRows = $db->query(
            "SELECT lem.id AS mapping_id, lem.legacy_registry_id, lem.enterprise_control_id,
                    lem.mapping_type, lem.mapping_status, lem.mapping_confidence, lem.mapping_reason,
                    lem.approved_at,
                    cl.control_id AS enterprise_code, cl.title AS enterprise_title,
                    cl.framework, cl.domain, cl.status AS enterprise_status,
                    cl.approval_status AS enterprise_approval_status
             FROM cm_legacy_enterprise_map lem
             INNER JOIN ce_control_library cl ON cl.id = lem.enterprise_control_id
             WHERE lem.legacy_registry_id IN ({$inReg})
             ORDER BY CASE WHEN lem.mapping_status = 'APPROVED' THEN 0 ELSE 1 END ASC, cl.control_id ASC"
        )->fetchAll(PDO::FETCH_ASSOC);

        $enterpriseIds = [];
        $mapsByFcId = [];
        foreach ($mapRows as $mr) {
            $fcId = $regIdToFcId[(int) $mr['legacy_registry_id']] ?? 0;
            if ($fcId <= 0) {
                continue;
            }
            $eid = (int) $mr['enterprise_control_id'];
            $enterpriseIds[$eid] = $eid;
            $mapsByFcId[$fcId][] = $mr;
        }

        // Q4: Level 3 — Enterprise Control Families (batched)
        $entFamiliesByEid = $enterpriseIds !== []
            ? CmControlFamilyService::getActiveFamiliesByEnterpriseControlIds($db, array_values($enterpriseIds))
            : [];

        // Q5: Level 3/5 — Catalog Control Measures (cm_control_measure_map + cm_measure_catalog)
        $catalogMeasuresByEid = [];
        if ($enterpriseIds !== []) {
            $inEnt = implode(',', array_values($enterpriseIds));
            $cmRows = $db->query(
                "SELECT cmm.library_control_id, mc.id AS measure_id, mc.measure_code, mc.measure_name,
                        mc.measure_type, cmm.criticality, cmm.is_mandatory
                 FROM cm_control_measure_map cmm
                 INNER JOIN cm_measure_catalog mc ON mc.id = cmm.measure_id
                 WHERE cmm.library_control_id IN ({$inEnt})
                   AND (cmm.effective_to IS NULL OR cmm.effective_to >= CURDATE())
                 ORDER BY cmm.library_control_id ASC, cmm.id ASC"
            )->fetchAll(PDO::FETCH_ASSOC);
            foreach ($cmRows as $cmr) {
                $catalogMeasuresByEid[(int) $cmr['library_control_id']][] = [
                    'measure_id' => (int) $cmr['measure_id'],
                    'measure_code' => (string) $cmr['measure_code'],
                    'measure_name' => (string) $cmr['measure_name'],
                    'measure_type' => (string) ($cmr['measure_type'] ?? ''),
                    'criticality' => (string) ($cmr['criticality'] ?? 'normal'),
                    'is_mandatory' => (bool) ($cmr['is_mandatory'] ?? false),
                ];
            }
        }

        // Q6: Level 4 — Scoped Implementations (batched)
        $implsByEid = [];
        if ($enterpriseIds !== []) {
            $implScopeSql = CmScopeService::implementationWhereSql($db, $uid, 'ci');
            if ($implScopeSql !== '1=0') {
                $inEnt = implode(',', array_values($enterpriseIds));
                $impRows = $db->query(
                    "SELECT ci.id AS implementation_id, ci.library_control_id, ci.scope_type, ci.scope_id,
                            ci.primary_team_id, t.name AS primary_team_name, ci.status
                     FROM cm_control_implementations ci
                     LEFT JOIN team t ON t.value = ci.primary_team_id
                     WHERE ci.library_control_id IN ({$inEnt}) AND ({$implScopeSql})
                     ORDER BY ci.id ASC"
                )->fetchAll(PDO::FETCH_ASSOC);
                foreach ($impRows as $ir) {
                    $implsByEid[(int) $ir['library_control_id']][] = [
                        'implementation_id' => (int) $ir['implementation_id'],
                        'scope_type' => (string) $ir['scope_type'],
                        'scope_id' => (int) $ir['scope_id'],
                        'primary_team_name' => (string) ($ir['primary_team_name'] ?? ''),
                        'status' => (string) $ir['status'],
                    ];
                }
            }
        }

        // Assemble per framework_control_id (total <= 8 batched SQL queries for entire page!)
        $out = [];
        foreach ($lRows as $lr) {
            $fcId = (int) $lr['framework_control_id'];
            $directFams = $directFamiliesByFc[$fcId] ?? [];
            $directMsrs = $directMeasuresByFc[$fcId] ?? [];
            $srcFws = $sourceFwsByFc[$fcId] ?? [];
            $mapsOut = [];
            $approvedCnt = 0;
            $distinctFamIds = [];
            $distinctMsrIds = [];
            $distinctImplIds = [];

            foreach ($directFams as $df) {
                $distinctFamIds[(int) $df['id']] = true;
            }
            foreach ($directMsrs as $dm) {
                $distinctMsrIds[(int) $dm['measure_id']] = true;
            }

            foreach ($mapsByFcId[$fcId] ?? [] as $mr) {
                $eid = (int) $mr['enterprise_control_id'];
                $isApproved = ((string) $mr['mapping_status'] === 'APPROVED');
                if ($isApproved) {
                    $approvedCnt++;
                }
                $efams = $entFamiliesByEid[$eid] ?? [];
                foreach ($efams as $ef) {
                    $distinctFamIds[(int) $ef['id']] = true;
                }
                $msrs = $catalogMeasuresByEid[$eid] ?? [];
                foreach ($msrs as $m) {
                    $distinctMsrIds[$m['measure_id']] = true;
                }
                $imps = $implsByEid[$eid] ?? [];
                foreach ($imps as $imp) {
                    $distinctImplIds[$imp['implementation_id']] = true;
                }

                $mapsOut[] = [
                    'mapping_id' => (int) $mr['mapping_id'],
                    'enterprise_control_id' => $eid,
                    'enterprise_code' => (string) $mr['enterprise_code'],
                    'enterprise_title' => (string) $mr['enterprise_title'],
                    'framework' => (string) ($mr['framework'] ?? ''),
                    'domain' => (string) ($mr['domain'] ?? ''),
                    'mapping_type' => (string) $mr['mapping_type'],
                    'mapping_status' => (string) $mr['mapping_status'],
                    'is_approved' => $isApproved,
                    'approved_at' => $mr['approved_at'] !== null ? (string) $mr['approved_at'] : null,
                    'families' => $efams,
                    'catalog_measures' => $msrs,
                    'implementations' => $imps,
                ];
            }

            $out[$fcId] = [
                'legacy_control' => [
                    'framework_control_id' => $fcId,
                    'registry_id' => (int) $lr['registry_id'],
                    'short_name' => (string) ($lr['short_name'] ?? ''),
                    'control_number' => (string) ($lr['control_number'] ?? ''),
                    'source_type' => (string) $lr['source_type'],
                    'source_frameworks' => $srcFws,
                    'classification' => (string) $lr['classification'],
                    'lifecycle_status' => (string) $lr['lifecycle_status'],
                    'direct_families' => $directFams,
                    'direct_measures' => $directMsrs,
                ],
                'summary' => [
                    'total_mappings' => count($mapsOut),
                    'approved_mappings' => $approvedCnt,
                    'distinct_families' => count($distinctFamIds),
                    'scoped_implementations' => count($distinctImplIds),
                    'direct_measures_count' => count($directMsrs),
                    'distinct_measures' => count($distinctMsrIds),
                ],
                'direct_measures' => $directMsrs,
                'enterprise_mappings' => $mapsOut,
            ];
        }

        return $out;
    }
}
