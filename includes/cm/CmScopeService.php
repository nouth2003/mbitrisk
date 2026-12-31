<?php
declare(strict_types=1);

namespace Cm;

use PDO;

/**
 * GOV-CM-02: Unified RBAC & role_scopes Enforcement for Control Management.
 * Fail-closed: users without a valid role_scopes assignment are denied (never default to GLOBAL).
 */
final class CmScopeService
{
    /**
     * Resolve effective scope from role_scopes (GLOBAL / CENTER / TEAM).
     * Expands CENTER scopes into their constituent team IDs for team-level matching.
     *
     * @return array{has_scope:bool,is_global:bool,center_ids:int[],team_ids:int[]}
     */
    public static function resolveUserScope(PDO $db, int $uid): array
    {
        if ($uid <= 0) {
            return ['has_scope' => false, 'is_global' => false, 'center_ids' => [], 'team_ids' => []];
        }

        if (!\function_exists('get_user_assignments')) {
            require_once \realpath(__DIR__ . '/../rbac_scope.php');
        }

        $assignments = \get_user_assignments($uid);
        if (!\is_array($assignments) || $assignments === []) {
            return ['has_scope' => false, 'is_global' => false, 'center_ids' => [], 'team_ids' => []];
        }

        $isGlobal = false;
        $centerIds = [];
        $teamIds = [];

        foreach ($assignments as $a) {
            $stype = strtoupper(trim((string) ($a['scope_type'] ?? '')));
            if ($stype === 'GLOBAL') {
                $isGlobal = true;
            } elseif ($stype === 'CENTER') {
                $cid = (int) ($a['center_id'] ?? 0);
                if ($cid > 0) {
                    $centerIds[$cid] = $cid;
                }
            } elseif ($stype === 'TEAM') {
                $tid = (int) ($a['team_id'] ?? 0);
                if ($tid > 0) {
                    $teamIds[$tid] = $tid;
                }
            }
        }

        if (!$isGlobal && $centerIds === [] && $teamIds === []) {
            return ['has_scope' => false, 'is_global' => false, 'center_ids' => [], 'team_ids' => []];
        }

        if (!$isGlobal && $centerIds !== []) {
            $in = implode(',', array_map('intval', array_values($centerIds)));
            $stmt = $db->query("SELECT value FROM team WHERE center_id IN ({$in})");
            if ($stmt) {
                foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $tid) {
                    $tidInt = (int) $tid;
                    if ($tidInt > 0) {
                        $teamIds[$tidInt] = $tidInt;
                    }
                }
            }
        }

        return [
            'has_scope' => true,
            'is_global' => $isGlobal,
            'center_ids' => array_values($centerIds),
            'team_ids' => array_values($teamIds),
        ];
    }

    public static function hasValidScope(PDO $db, int $uid): bool
    {
        return self::resolveUserScope($db, $uid)['has_scope'];
    }

    /**
     * Build SQL WHERE fragment for cm_control_implementations (alias default 'ci').
     */
    public static function implementationWhereSql(PDO $db, int $uid, string $alias = 'ci'): string
    {
        $scope = self::resolveUserScope($db, $uid);
        if (!$scope['has_scope']) {
            return '1=0';
        }
        if ($scope['is_global']) {
            return '1=1';
        }

        $a = $alias !== '' ? $alias . '.' : '';
        $parts = [];

        if ($scope['center_ids'] !== []) {
            $cIn = implode(',', array_map('intval', $scope['center_ids']));
            $parts[] = "({$a}scope_type = 'CENTER' AND {$a}scope_id IN ({$cIn}))";
        }
        if ($scope['team_ids'] !== []) {
            $tIn = implode(',', array_map('intval', $scope['team_ids']));
            $parts[] = "({$a}scope_type = 'TEAM' AND {$a}scope_id IN ({$tIn}))";
            $parts[] = "({$a}primary_team_id IN ({$tIn}))";
            $parts[] = "EXISTS (SELECT 1 FROM cm_implementation_teams it_sc WHERE it_sc.implementation_id = {$a}id AND it_sc.team_id IN ({$tIn}))";
        }

        if ($parts === []) {
            return '1=0';
        }
        return '(' . implode(' OR ', $parts) . ')';
    }

    /**
     * Risk scope SQL fragment using existing get_risk_scope_query_fragment / get_risk_scope_filter.
     */
    public static function riskWhereSql(PDO $db, int $uid, string $alias = 'r'): string
    {
        if (!self::hasValidScope($db, $uid)) {
            return '1=0';
        }
        if (!\function_exists('get_risk_scope_query_fragment')) {
            require_once \realpath(__DIR__ . '/../permissions.php');
        }
        $frag = \get_risk_scope_query_fragment($uid, $alias, false);
        $cond = trim((string) ($frag['condition'] ?? ''));
        return $cond !== '' ? $cond : '1=0';
    }

    public static function canAccessImplementation(PDO $db, int $uid, int $implId): bool
    {
        if ($uid <= 0 || $implId <= 0) {
            return false;
        }
        $where = self::implementationWhereSql($db, $uid, 'ci');
        if ($where === '1=0') {
            return false;
        }
        $stmt = $db->prepare("SELECT 1 FROM cm_control_implementations ci WHERE ci.id = :id AND ({$where}) LIMIT 1");
        $stmt->execute([':id' => $implId]);
        return (bool) $stmt->fetchColumn();
    }

    public static function canCreateImplementationInScope(
        PDO $db,
        int $uid,
        string $scopeType,
        int $scopeId,
        int $primaryTeamId
    ): bool {
        $scope = self::resolveUserScope($db, $uid);
        if (!$scope['has_scope'] || $primaryTeamId <= 0) {
            return false;
        }
        if ($scope['is_global']) {
            return true;
        }

        $stype = strtoupper(trim($scopeType));
        if ($stype === 'ORGANIZATION') {
            return false;
        }
        if ($stype === 'CENTER') {
            return \in_array($scopeId, $scope['center_ids'], true)
                && \in_array($primaryTeamId, $scope['team_ids'], true);
        }
        if ($stype === 'TEAM') {
            return \in_array($scopeId, $scope['team_ids'], true)
                && \in_array($primaryTeamId, $scope['team_ids'], true);
        }
        // SYSTEM / APPLICATION
        return \in_array($primaryTeamId, $scope['team_ids'], true);
    }

    public static function canAccessImplMeasure(PDO $db, int $uid, int $implMeasureId): bool
    {
        if ($uid <= 0 || $implMeasureId <= 0) {
            return false;
        }
        $stmt = $db->prepare('SELECT implementation_id FROM cm_implementation_measures WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $implMeasureId]);
        $implId = (int) $stmt->fetchColumn();
        if ($implId <= 0) {
            return false;
        }
        return self::canAccessImplementation($db, $uid, $implId);
    }

    public static function canAccessMeasureAssessment(PDO $db, int $uid, int $measureAssessmentId): bool
    {
        if ($uid <= 0 || $measureAssessmentId <= 0) {
            return false;
        }
        $stmt = $db->prepare(
            'SELECT im.implementation_id
             FROM cm_measure_assessments ma
             INNER JOIN cm_implementation_measures im ON im.id = ma.implementation_measure_id
             WHERE ma.id = :id LIMIT 1'
        );
        $stmt->execute([':id' => $measureAssessmentId]);
        $implId = (int) $stmt->fetchColumn();
        if ($implId <= 0) {
            return false;
        }
        return self::canAccessImplementation($db, $uid, $implId);
    }

    public static function canAccessRisk(PDO $db, int $uid, int $riskId): bool
    {
        if ($uid <= 0 || $riskId <= 0) {
            return false;
        }
        $riskWhere = self::riskWhereSql($db, $uid, 'r');
        if ($riskWhere === '1=0' || $riskWhere === '0=1') {
            return false;
        }
        $stmt = $db->prepare("SELECT 1 FROM risks r WHERE r.id = :rid AND ({$riskWhere}) LIMIT 1");
        $stmt->execute([':rid' => $riskId]);
        return (bool) $stmt->fetchColumn();
    }

    public static function canAccessRiskMapping(PDO $db, int $uid, int $mappingId): bool
    {
        if ($uid <= 0 || $mappingId <= 0) {
            return false;
        }
        $stmt = $db->prepare('SELECT risk_id, implementation_id FROM cm_risk_control_mappings WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $mappingId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return false;
        }
        return self::canAccessRisk($db, $uid, (int) $row['risk_id'])
            && self::canAccessImplementation($db, $uid, (int) $row['implementation_id']);
    }

    public static function canAccessEvidenceTarget(PDO $db, int $uid, string $entityType, int $entityId): bool
    {
        if ($uid <= 0 || $entityId <= 0) {
            return false;
        }
        if ($entityType === 'MEASURE_ASSESSMENT') {
            return self::canAccessMeasureAssessment($db, $uid, $entityId);
        }
        if ($entityType === 'EXCEPTION') {
            return self::canAccessImplMeasure($db, $uid, $entityId);
        }
        if ($entityType === 'RISK_CONTROL_ASSESSMENT') {
            $stmt = $db->prepare(
                'SELECT rcm.risk_id, rcm.implementation_id
                 FROM cm_risk_control_assessments rca
                 INNER JOIN cm_risk_control_mappings rcm ON rcm.id = rca.risk_control_mapping_id
                 WHERE rca.id = :id LIMIT 1'
            );
            $stmt->execute([':id' => $entityId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                return false;
            }
            return self::canAccessRisk($db, $uid, (int) $row['risk_id'])
                && self::canAccessImplementation($db, $uid, (int) $row['implementation_id']);
        }
        // Fail-closed for unknown entity_type
        return false;
    }

    public static function canAccessEvidence(PDO $db, int $uid, int $evidenceId): bool
    {
        if ($uid <= 0 || $evidenceId <= 0) {
            return false;
        }
        $stmt = $db->prepare('SELECT entity_type, entity_id FROM cm_evidence_attachments WHERE id = :id AND is_archived = 0 LIMIT 1');
        $stmt->execute([':id' => $evidenceId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return false;
        }
        return self::canAccessEvidenceTarget($db, $uid, (string) $row['entity_type'], (int) $row['entity_id']);
    }

    /**
     * LEG-P2-03 (LEG-DEC-08): Fail-closed SQL WHERE fragment for cm_legacy_control_registry (alias default 'lcr').
     *  - No valid role_scopes => 1=0 (fail-closed)
     *  - GLOBAL => sees all non-bridge Legacy Controls (including UNASSIGNED)
     *  - CENTER / TEAM => sees ONLY verified in-scope CENTER/TEAM controls or controls linked to in-scope live Risks.
     *    NEVER exposes UNASSIGNED rows to CENTER/TEAM users.
     */
    public static function legacyControlWhereSql(PDO $db, int $uid, string $alias = 'lcr'): string
    {
        $scope = self::resolveUserScope($db, $uid);
        if (!$scope['has_scope']) {
            return '1=0';
        }
        $a = $alias !== '' ? $alias . '.' : '';
        if ($scope['is_global']) {
            return "({$a}is_cm_bridge = 0)";
        }

        $parts = [];
        if ($scope['center_ids'] !== []) {
            $cIn = implode(',', array_map('intval', $scope['center_ids']));
            $parts[] = "({$a}scope_type = 'CENTER' AND {$a}scope_id IN ({$cIn}))";
        }
        if ($scope['team_ids'] !== []) {
            $tIn = implode(',', array_map('intval', $scope['team_ids']));
            $parts[] = "({$a}scope_type = 'TEAM' AND {$a}scope_id IN ({$tIn}))";
        }
        $riskWhere = self::riskWhereSql($db, $uid, 'r_sc');
        if ($riskWhere !== '1=0' && $riskWhere !== '0=1') {
            $parts[] = "EXISTS (
                SELECT 1 FROM risk_control_effectiveness rce_sc
                INNER JOIN risks r_sc ON r_sc.id = rce_sc.risk_id
                WHERE rce_sc.control_id = {$a}framework_control_id AND ({$riskWhere})
            )";
        }
        if ($parts === []) {
            return '1=0';
        }
        return "({$a}is_cm_bridge = 0 AND (" . implode(' OR ', $parts) . '))';
    }

    public static function canAccessLegacyControl(PDO $db, int $uid, int $frameworkControlId): bool
    {
        if ($uid <= 0 || $frameworkControlId <= 0) {
            return false;
        }
        $where = self::legacyControlWhereSql($db, $uid, 'lcr');
        if ($where === '1=0') {
            return false;
        }
        $stmt = $db->prepare(
            "SELECT 1 FROM cm_legacy_control_registry lcr
             WHERE lcr.framework_control_id = :fcid AND ({$where}) LIMIT 1"
        );
        $stmt->execute([':fcid' => $frameworkControlId]);
        return (bool) $stmt->fetchColumn();
    }
}
