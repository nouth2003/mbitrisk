<?php
declare(strict_types=1);

namespace Cm;

use PDO;

require_once __DIR__ . '/CmAuditService.php';

/**
 * LEG-P2-07 (LEG-DEC-05): Shadow Reconciliation & Double-Count Prevention Guard.
 *
 * Protected architecture:
 *  - ZERO modifications to includes/ce_pipeline.php or CE/OCE formulas.
 *  - runShadowReconciliation() is STRICTLY READ-ONLY (0 DB writes).
 *  - assertNoDoubleCount() blocks live CE sync when an active unretired legacy RCE row
 *    would cause double-counting on the same (risk_id, status).
 */
final class CmLegacyCutoverGuard
{
    /**
     * REM-02 (AUD-F-002): 3-Layer Evidence-Based Matching Strategy with Fail-Closed Guard
     * and optional FOR UPDATE locking for atomic transaction-boundary enforcement.
     */
    public static function checkDoubleCountRisk(PDO $db, int $riskId, int $libraryControlId, string $stage, bool $lockForUpdate = false): array
    {
        if ($riskId <= 0 || $libraryControlId <= 0) {
            throw new CmValidationException('CE Double-Count Guard fail-closed: invalid risk_id or library_control_id.');
        }

        $rceStatus = ($stage === 'target' || $stage === 'planned') ? 'planned' : 'current';
        $lockSql = $lockForUpdate ? ' FOR UPDATE' : '';

        try {
            $stmt = $db->prepare(
                "SELECT rce.id AS rce_id, rce.control_id, rce.effectiveness_likelihood, rce.effectiveness_impact,
                        rce.ce_source, fc.short_name, COALESCE(fc.is_implicit, 0) AS is_implicit,
                        COALESCE(fc.control_origin, '') AS control_origin
                 FROM risk_control_effectiveness rce
                 LEFT JOIN framework_controls fc ON fc.id = rce.control_id
                 WHERE rce.risk_id = :rid
                   AND rce.status = :st
                   AND rce.cm_risk_control_assessment_id IS NULL
                   AND COALESCE(fc.control_origin, '') <> 'cm_bridge'{$lockSql}"
            );
            $stmt->execute([':rid' => $riskId, ':st' => $rceStatus]);
            $legacyRows = $stmt->fetchAll(PDO::FETCH_ASSOC);

            if ($legacyRows === []) {
                return [
                    'blocked' => false,
                    'reason_code' => 'CLEAR',
                    'rce_status' => $rceStatus,
                    'matched_legacy_rce_ids' => [],
                    'legacy_rows' => [],
                ];
            }

            // Layer 1: Check approved M:N lineage mapping if tables exist
            $lineageMatchedIds = [];
            if (\function_exists('table_exists') && \table_exists('cm_legacy_enterprise_map') && \table_exists('cm_legacy_control_registry')) {
                $cids = array_values(array_unique(array_map(static fn($r) => (int) $r['control_id'], $legacyRows)));
                if ($cids !== []) {
                    $in = implode(',', $cids);
                    $mStmt = $db->prepare(
                        "SELECT lcr.framework_control_id
                         FROM cm_legacy_enterprise_map lem
                         INNER JOIN cm_legacy_control_registry lcr ON lcr.id = lem.legacy_registry_id
                         WHERE lem.enterprise_control_id = :eid
                           AND lem.mapping_status = 'APPROVED'
                           AND lcr.framework_control_id IN ({$in})"
                    );
                    $mStmt->execute([':eid' => $libraryControlId]);
                    $mappedFcIds = array_map('intval', $mStmt->fetchAll(PDO::FETCH_COLUMN));
                    foreach ($legacyRows as $lr) {
                        if (in_array((int) $lr['control_id'], $mappedFcIds, true)) {
                            $lineageMatchedIds[] = (int) $lr['rce_id'];
                        }
                    }
                }
            }

            if ($lineageMatchedIds !== []) {
                return [
                    'blocked' => true,
                    'reason_code' => 'DOUBLE_COUNT_LINEAGE_MATCH',
                    'rce_status' => $rceStatus,
                    'matched_legacy_rce_ids' => $lineageMatchedIds,
                    'legacy_rows' => $legacyRows,
                ];
            }

            // Layer 2: Catch-all synthetic placeholder (is_implicit = 1)
            $syntheticIds = [];
            foreach ($legacyRows as $lr) {
                if ((int) $lr['is_implicit'] === 1) {
                    $syntheticIds[] = (int) $lr['rce_id'];
                }
            }
            if ($syntheticIds !== []) {
                return [
                    'blocked' => true,
                    'reason_code' => 'DOUBLE_COUNT_SYNTHETIC_CATCHALL',
                    'rce_status' => $rceStatus,
                    'matched_legacy_rce_ids' => $syntheticIds,
                    'legacy_rows' => $legacyRows,
                ];
            }

            // Layer 3: Ambiguous non-implicit legacy RCE row (fail-closed -> manual reconciliation required)
            return [
                'blocked' => true,
                'reason_code' => 'MANUAL_RECONCILIATION_REQUIRED',
                'rce_status' => $rceStatus,
                'matched_legacy_rce_ids' => array_map(static fn($r) => (int) $r['rce_id'], $legacyRows),
                'legacy_rows' => $legacyRows,
            ];
        } catch (CmValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            // Fail-closed: if double-count state cannot be proven absent, block synchronization
            throw new CmValidationException('CE Double-Count Guard fail-closed (DOUBLE_COUNT_GUARD_ERROR): unable to evaluate legacy RCE overlap.', 0, $e);
        }
    }

    public static function assertNoDoubleCount(PDO $db, int $riskId, int $libraryControlId, string $stage, bool $lockForUpdate = false): void
    {
        $check = self::checkDoubleCountRisk($db, $riskId, $libraryControlId, $stage, $lockForUpdate);
        if (!empty($check['blocked'])) {
            $ids = implode(', ', $check['matched_legacy_rce_ids']);
            throw new CmValidationException(
                "CE Double-Count Guard ({$check['reason_code']}): Risk #{$riskId} ({$check['rce_status']}) has active legacy RCE row(s) [{$ids}]. Run Shadow Reconciliation and Atomic Cutover before Live CE Sync."
            );
        }
    }

    /**
     * REM-02 (AUD-F-002): Strictly READ-ONLY Shadow Reconciliation delegating stage calculation
     * directly to authoritative compute_ce_pipeline_stages() in includes/ce_pipeline.php (UNMODIFIED).
     * Writes ZERO rows to risk_scoring, risk_control_effectiveness, cm_risk_control_mappings, or cm_control_implementations.
     */
    public static function runShadowReconciliation(
        PDO $db,
        int $riskId,
        int $riskControlMappingId,
        int $controlAssessmentId
    ): array {
        $stmt = $db->prepare(
            "SELECT rcm.*, ci.framework_control_id, ca.final_oce_l, ca.final_oce_i,
                    ca.workflow_status AS ca_status, ca.gate_l, ca.gate_i, ca.valid_until
             FROM cm_risk_control_mappings rcm
             INNER JOIN cm_control_implementations ci ON ci.id = rcm.implementation_id
             INNER JOIN cm_control_assessments ca ON ca.id = :caid AND ca.implementation_id = rcm.implementation_id
             WHERE rcm.id = :mid AND rcm.risk_id = :rid
             LIMIT 1"
        );
        $stmt->execute([':mid' => $riskControlMappingId, ':caid' => $controlAssessmentId, ':rid' => $riskId]);
        $map = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$map) {
            throw new CmValidationException('Risk-Control mapping or Control Assessment not found for shadow reconciliation.');
        }
        if ((string) $map['ca_status'] !== 'approved') {
            throw new CmValidationException('Shadow reconciliation requires an approved cm_control_assessments record.');
        }

        $stage = (string) $map['stage'];
        $rceStatus = ($stage === 'target') ? 'planned' : 'current';
        $fwControlId = (int) ($map['framework_control_id'] ?? 0);
        if ($fwControlId <= 0) {
            throw new CmValidationException('CC-01 bridge framework_control_id is required for shadow reconciliation.');
        }

        $appL = round((float) $map['final_oce_l'] * (float) $map['coverage_l'], 4);
        $appI = round((float) $map['final_oce_i'] * (float) $map['coverage_i'], 4);

        $dcCheck = self::checkDoubleCountRisk($db, $riskId, (int) $map['library_control_id'], $stage, false);

        // Fetch both current and planned RCE rows for authoritative compute_ce_pipeline_stages()
        $rceStmt = $db->prepare(
            'SELECT id, control_id, effectiveness_likelihood, effectiveness_impact,
                    ce_likelihood, ce_impact, ce_confidence, status, cm_risk_control_assessment_id
             FROM risk_control_effectiveness
             WHERE risk_id = :rid AND status IN ("current", "planned")
             ORDER BY id ASC'
        );
        $rceStmt->execute([':rid' => $riskId]);
        $allRows = $rceStmt->fetchAll(PDO::FETCH_ASSOC);

        $curRows = [];
        $planRows = [];
        foreach ($allRows as $er) {
            if ((string) $er['status'] === 'planned') {
                $planRows[] = $er;
            } else {
                $curRows[] = $er;
            }
        }

        if (!\function_exists('compute_ce_pipeline_stages')) {
            require_once \realpath(__DIR__ . '/../ce_pipeline.php');
        }
        $legacyStages = \compute_ce_pipeline_stages($curRows, $planRows);

        // Proposed CM path: replace matched legacy RCE rows on target stage with the proposed CM row
        $matchedSet = array_flip($dcCheck['matched_legacy_rce_ids']);
        $propCur = $curRows;
        $propPlan = $planRows;
        $cmRow = [
            'control_id' => $fwControlId,
            'effectiveness_likelihood' => $appL,
            'effectiveness_impact' => $appI,
            'ce_likelihood' => $appL,
            'ce_impact' => $appI,
            'ce_confidence' => 1.0,
            'status' => $rceStatus,
        ];
        if ($rceStatus === 'planned') {
            $propPlan = array_values(array_filter($propPlan, static fn($r) => !isset($matchedSet[(int) ($r['id'] ?? 0)])));
            $propPlan[] = $cmRow;
        } else {
            $propCur = array_values(array_filter($propCur, static fn($r) => !isset($matchedSet[(int) ($r['id'] ?? 0)])));
            $propCur[] = $cmRow;
        }
        $proposedStages = \compute_ce_pipeline_stages($propCur, $propPlan);

        $legL = ($rceStatus === 'planned') ? (float) $legacyStages['CE_L_target'] : (float) $legacyStages['CE_L_current'];
        $legI = ($rceStatus === 'planned') ? (float) $legacyStages['CE_I_target'] : (float) $legacyStages['CE_I_current'];
        $propL = ($rceStatus === 'planned') ? (float) $proposedStages['CE_L_target'] : (float) $proposedStages['CE_L_current'];
        $propI = ($rceStatus === 'planned') ? (float) $proposedStages['CE_I_target'] : (float) $proposedStages['CE_I_current'];

        $payload = [
            'risk_id' => $riskId,
            'stage' => $stage,
            'rce_status' => $rceStatus,
            'risk_control_mapping_id' => $riskControlMappingId,
            'control_assessment_id' => $controlAssessmentId,
            'cm_implementation_id' => (int) $map['implementation_id'],
            'cm_applied_oce_l' => $appL,
            'cm_applied_oce_i' => $appI,
            'gate_triggered' => ($map['gate_l'] !== null || $map['gate_i'] !== null),
            'legacy_ce_l' => round($legL, 4),
            'legacy_ce_i' => round($legI, 4),
            'proposed_cm_ce_l' => round($propL, 4),
            'proposed_cm_ce_i' => round($propI, 4),
            'delta_ce_l' => round($propL - $legL, 4),
            'delta_ce_i' => round($propI - $legI, 4),
            'ce_pipeline_version' => (string) ($proposedStages['meta']['ce_pipeline_version'] ?? ''),
            'double_count_detected' => (bool) $dcCheck['blocked'],
            'double_count_reason' => $dcCheck['reason_code'],
            'matched_legacy_rce_ids' => $dcCheck['matched_legacy_rce_ids'],
        ];
        $payload['reconciliation_hash'] = hash('sha256', (string) json_encode($payload));

        return $payload;
    }

    /**
     * Phase 5 (LEG-DEC-05 Option A — STRICT ZERO VARIANCE 0.0000):
     * Atomic, Checker-approved cutover replacing matched legacy RCE row(s) with an
     * Approved Enterprise CE Adapter row inside a single FOR UPDATE transaction.
     *
     * Protected invariants:
     *  - ZERO changes to includes/ce_pipeline.php or CE/OCE formulas.
     *  - Fail-closed if cm_ce_live_sync_enabled = 0 (kill-switch), SoD violated,
     *    scope denied, reconciliation_hash drifted, or |delta_ce| > 0.0000.
     *  - Archives verbatim pre-cutover legacy RCE snapshot in cm_audit_log for instant rollback.
     */
    public static function executeAtomicCutover(
        PDO $db,
        int $riskId,
        int $riskControlMappingId,
        int $controlAssessmentId,
        int $makerUid,
        int $checkerUid,
        string $expectedReconciliationHash
    ): array {
        if ($makerUid <= 0 || $checkerUid <= 0) {
            throw new CmAuthorizationException('Maker and Checker user IDs are required for Atomic Cutover.');
        }
        if ($makerUid === $checkerUid) {
            throw new CmAuthorizationException('Maker-Checker SoD violation: maker cannot approve their own Atomic Cutover.');
        }

        require_once __DIR__ . '/CmScopeService.php';
        require_once __DIR__ . '/CmRiskMappingAndAdapterService.php';

        if (!CmRiskMappingAndAdapterService::isLiveSyncEnabled($db)) {
            throw new CmAuthorizationException('Atomic Cutover blocked: kill-switch cm_ce_live_sync_enabled = 0.');
        }

        // Enforce Checker scope on target Risk (fail-closed)
        $riskScopeSql = CmScopeService::riskWhereSql($db, $checkerUid, 'r');
        if ($riskScopeSql === '1=0') {
            throw new CmAuthorizationException('Scope violation: Checker has no authorized scope for Atomic Cutover.');
        }
        $rChk = $db->prepare("SELECT 1 FROM risks r WHERE r.id = :rid AND ({$riskScopeSql}) LIMIT 1");
        $rChk->execute([':rid' => $riskId]);
        if (!$rChk->fetchColumn()) {
            throw new CmAuthorizationException("Scope violation: Risk #{$riskId} is outside Checker authorized scope.");
        }

        $ownTx = !$db->inTransaction();
        if ($ownTx) {
            $db->beginTransaction();
        }
        try {
            // 1. Run authoritative Shadow Reconciliation inside transaction
            $shadow = self::runShadowReconciliation($db, $riskId, $riskControlMappingId, $controlAssessmentId);
            if ($expectedReconciliationHash === '' || !hash_equals($shadow['reconciliation_hash'], $expectedReconciliationHash)) {
                throw new CmConflictException('Shadow reconciliation hash mismatch (state drifted since review). Re-run Shadow Reconciliation.');
            }

            // 2. Enforce LEG-DEC-05 Option A: STRICT ZERO VARIANCE 0.0000
            if (abs((float) $shadow['delta_ce_l']) > 0.0000001 || abs((float) $shadow['delta_ce_i']) > 0.0000001) {
                throw new CmValidationException(sprintf(
                    'LEG-DEC-05 ZERO VARIANCE BLOCK: Atomic Cutover rejected due to non-zero CE delta (delta_ce_l=%.4f, delta_ce_i=%.4f; required 0.0000).',
                    (float) $shadow['delta_ce_l'],
                    (float) $shadow['delta_ce_i']
                ));
            }

            $matchedIds = array_values(array_unique(array_map('intval', (array) ($shadow['matched_legacy_rce_ids'] ?? []))));
            $retiredSnapshots = [];

            // 3. Lock & archive verbatim legacy RCE rows before retiring them atomically
            if ($matchedIds !== []) {
                $in = implode(',', $matchedIds);
                $snapStmt = $db->query("SELECT * FROM risk_control_effectiveness WHERE id IN ({$in}) ORDER BY id ASC FOR UPDATE");
                $retiredSnapshots = $snapStmt ? $snapStmt->fetchAll(PDO::FETCH_ASSOC) : [];
                if (count($retiredSnapshots) !== count($matchedIds)) {
                    throw new CmConflictException('Matched legacy RCE row count changed during lock acquisition.');
                }
                $db->exec("DELETE FROM risk_control_effectiveness WHERE id IN ({$in})");
            }

            // 4. Execute Approved CE Adapter Live Sync inside the SAME atomic transaction
            $syncRes = CmRiskMappingAndAdapterService::syncApprovedAssessmentToRce(
                $db,
                $riskControlMappingId,
                $controlAssessmentId,
                $makerUid,
                $checkerUid,
                false
            );

            // 5. Record immutable ATOMIC_CUTOVER audit entry with full legacy RCE snapshot for rollback
            $auditBefore = [
                'risk_id' => $riskId,
                'rce_status' => $shadow['rce_status'],
                'retired_legacy_rce_rows' => $retiredSnapshots,
            ];
            $auditAfter = [
                'risk_id' => $riskId,
                'risk_control_mapping_id' => $riskControlMappingId,
                'control_assessment_id' => $controlAssessmentId,
                'rca_id' => $syncRes['rca_id'] ?? null,
                'synced_rce_id' => $syncRes['synced_rce_id'] ?? null,
                'reconciliation_hash' => $shadow['reconciliation_hash'],
                'delta_ce_l' => $shadow['delta_ce_l'],
                'delta_ce_i' => $shadow['delta_ce_i'],
                'maker_user_id' => $makerUid,
                'checker_user_id' => $checkerUid,
            ];
            CmAuditService::record($db, 'ATOMIC_CUTOVER', $riskId, 'ATOMIC_CUTOVER', $checkerUid, $auditBefore, $auditAfter);
            $auditLogId = (int) $db->lastInsertId();

            if ($ownTx) {
                $db->commit();
                self::refreshVersionedRiskScoring($riskId);
            }

            return [
                'status' => 'CUTOVER_COMPLETED',
                'audit_log_id' => $auditLogId,
                'risk_id' => $riskId,
                'retired_legacy_rce_ids' => $matchedIds,
                'synced_rce_id' => $syncRes['synced_rce_id'] ?? null,
                'rca_id' => $syncRes['rca_id'] ?? null,
                'delta_ce_l' => (float) $shadow['delta_ce_l'],
                'delta_ce_i' => (float) $shadow['delta_ce_i'],
                'reconciliation_hash' => $shadow['reconciliation_hash'],
            ];
        } catch (\Throwable $e) {
            if ($ownTx && $db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Phase 5: Atomic Rollback-to-Legacy-RCE from an immutable ATOMIC_CUTOVER cm_audit_log snapshot.
     */
    public static function rollbackAtomicCutover(
        PDO $db,
        int $cutoverAuditLogId,
        int $checkerUid,
        string $reason
    ): array {
        $reason = trim($reason);
        if ($checkerUid <= 0 || $reason === '') {
            throw new CmValidationException('Checker user ID and rollback reason are mandatory.');
        }

        require_once __DIR__ . '/CmScopeService.php';
        $scope = CmScopeService::resolveUserScope($db, $checkerUid);
        if (!$scope['has_scope'] || !$scope['is_global']) {
            throw new CmAuthorizationException('Scope violation: only authorized GLOBAL checkers may execute Atomic Cutover rollback.');
        }

        $ownTx = !$db->inTransaction();
        if ($ownTx) {
            $db->beginTransaction();
        }
        try {
            $stmt = $db->prepare("SELECT * FROM cm_audit_log WHERE id = :id AND object_type = 'ATOMIC_CUTOVER' AND action = 'ATOMIC_CUTOVER' LIMIT 1 FOR UPDATE");
            $stmt->execute([':id' => $cutoverAuditLogId]);
            $aud = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$aud) {
                throw new CmValidationException("ATOMIC_CUTOVER audit record #{$cutoverAuditLogId} not found.");
            }

            $before = json_decode((string) $aud['before_json'], true);
            $after = json_decode((string) $aud['after_json'], true);
            if (!is_array($before) || !is_array($after)) {
                throw new CmValidationException('Corrupted cutover audit snapshot; cannot safely roll back.');
            }

            $riskId = (int) ($after['risk_id'] ?? 0);
            $syncedRceId = (int) ($after['synced_rce_id'] ?? 0);
            $rcaId = (int) ($after['rca_id'] ?? 0);

            // 1. Remove Enterprise-tagged RCE row(s) created by single-stage or paired-stage cutover
            $removedIds = [];
            if (!empty($after['synced_entries']) && is_array($after['synced_entries'])) {
                $del = $db->prepare('DELETE FROM risk_control_effectiveness WHERE id = :id AND cm_risk_control_assessment_id = :rcaid');
                foreach ($after['synced_entries'] as $se) {
                    $sid = (int) ($se['synced_rce_id'] ?? 0);
                    $rid = (int) ($se['rca_id'] ?? 0);
                    if ($sid > 0 && $rid > 0) {
                        $del->execute([':id' => $sid, ':rcaid' => $rid]);
                        $removedIds[] = $sid;
                    }
                }
            } elseif ($syncedRceId > 0 && $rcaId > 0) {
                $del = $db->prepare('DELETE FROM risk_control_effectiveness WHERE id = :id AND cm_risk_control_assessment_id = :rcaid');
                $del->execute([':id' => $syncedRceId, ':rcaid' => $rcaId]);
                $removedIds[] = $syncedRceId;
            }

            // 2. Restore original legacy RCE row(s) verbatim
            $restoredIds = [];
            foreach ((array) ($before['retired_legacy_rce_rows'] ?? []) as $lr) {
                if (!is_array($lr) || empty($lr['id'])) {
                    continue;
                }
                $cols = array_keys($lr);
                $colList = implode(', ', array_map(static fn($c) => '`' . $c . '`', $cols));
                $phList = implode(', ', array_map(static fn($c) => ':' . $c, $cols));
                $ins = $db->prepare("INSERT INTO risk_control_effectiveness ({$colList}) VALUES ({$phList})");
                $bind = [];
                foreach ($lr as $k => $v) {
                    $bind[':' . $k] = $v;
                }
                $ins->execute($bind);
                $restoredIds[] = (int) $lr['id'];
            }

            CmAuditService::record($db, 'ATOMIC_CUTOVER', $riskId, 'CUTOVER_ROLLBACK', $checkerUid, [
                'source_cutover_audit_id' => $cutoverAuditLogId,
                'removed_synced_rce_ids' => $removedIds,
            ], [
                'restored_legacy_rce_ids' => $restoredIds,
                'reason' => $reason,
            ]);

            if ($ownTx) {
                $db->commit();
                self::refreshVersionedRiskScoring($riskId);
            }

            return [
                'status' => 'CUTOVER_ROLLED_BACK',
                'risk_id' => $riskId,
                'removed_synced_rce_id' => $syncedRceId,
                'removed_synced_rce_ids' => $removedIds,
                'restored_legacy_rce_ids' => $restoredIds,
            ];
        } catch (\Throwable $e) {
            if ($ownTx && $db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
    }

    /**
     * R7-F-001 Closure: Paired-stage (current + planned) Shadow Reconciliation for Risks where
     * both stages share the same legacy control_id (e.g. #1059, #1061, #1062). Strictly READ-ONLY.
     */
    public static function runPairedStageShadowReconciliation(
        PDO $db,
        int $riskId,
        int $currentRcmId,
        int $currentCaId,
        int $plannedRcmId,
        int $plannedCaId
    ): array {
        $fetchPair = static function (int $rcmId, int $caId, string $expectedStage) use ($db, $riskId): array {
            $stmt = $db->prepare(
                "SELECT rcm.*, ci.framework_control_id, ca.final_oce_l, ca.final_oce_i,
                        ca.workflow_status AS ca_status, ca.gate_l, ca.gate_i, ca.valid_until
                 FROM cm_risk_control_mappings rcm
                 INNER JOIN cm_control_implementations ci ON ci.id = rcm.implementation_id
                 INNER JOIN cm_control_assessments ca ON ca.id = :caid AND ca.implementation_id = rcm.implementation_id
                 WHERE rcm.id = :mid AND rcm.risk_id = :rid
                 LIMIT 1"
            );
            $stmt->execute([':mid' => $rcmId, ':caid' => $caId, ':rid' => $riskId]);
            $m = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$m || (string) $m['ca_status'] !== 'approved' || (string) $m['stage'] !== $expectedStage) {
                throw new CmValidationException("Invalid or unapproved {$expectedStage} mapping/assessment for paired reconciliation.");
            }
            if ((int) ($m['framework_control_id'] ?? 0) <= 0) {
                throw new CmValidationException("Missing CC-01 cm_bridge framework_control_id on {$expectedStage} implementation.");
            }
            return $m;
        };

        $curMap = $fetchPair($currentRcmId, $currentCaId, 'current');
        $planMap = $fetchPair($plannedRcmId, $plannedCaId, 'target');

        $dcCur = self::checkDoubleCountRisk($db, $riskId, (int) $curMap['library_control_id'], 'current', false);
        $dcPlan = self::checkDoubleCountRisk($db, $riskId, (int) $planMap['library_control_id'], 'target', false);

        $rceStmt = $db->prepare(
            'SELECT id, control_id, effectiveness_likelihood, effectiveness_impact,
                    ce_likelihood, ce_impact, ce_confidence, status, cm_risk_control_assessment_id
             FROM risk_control_effectiveness
             WHERE risk_id = :rid AND status IN ("current", "planned")
             ORDER BY id ASC'
        );
        $rceStmt->execute([':rid' => $riskId]);
        $curRows = [];
        $planRows = [];
        foreach ($rceStmt->fetchAll(PDO::FETCH_ASSOC) as $er) {
            if ((string) $er['status'] === 'planned') {
                $planRows[] = $er;
            } else {
                $curRows[] = $er;
            }
        }

        if (!\function_exists('compute_ce_pipeline_stages')) {
            require_once \realpath(__DIR__ . '/../ce_pipeline.php');
        }
        $legacyStages = \compute_ce_pipeline_stages($curRows, $planRows);

        $curMatched = array_flip($dcCur['matched_legacy_rce_ids']);
        $planMatched = array_flip($dcPlan['matched_legacy_rce_ids']);

        $appCurL = round((float) $curMap['final_oce_l'] * (float) $curMap['coverage_l'], 4);
        $appCurI = round((float) $curMap['final_oce_i'] * (float) $curMap['coverage_i'], 4);
        $appPlanL = round((float) $planMap['final_oce_l'] * (float) $planMap['coverage_l'], 4);
        $appPlanI = round((float) $planMap['final_oce_i'] * (float) $planMap['coverage_i'], 4);

        $propCur = array_values(array_filter($curRows, static fn($r) => !isset($curMatched[(int) ($r['id'] ?? 0)])));
        $propCur[] = [
            'control_id' => (int) $curMap['framework_control_id'],
            'effectiveness_likelihood' => $appCurL,
            'effectiveness_impact' => $appCurI,
            'ce_likelihood' => $appCurL,
            'ce_impact' => $appCurI,
            'ce_confidence' => 1.0,
            'status' => 'current',
        ];
        $propPlan = array_values(array_filter($planRows, static fn($r) => !isset($planMatched[(int) ($r['id'] ?? 0)])));
        $propPlan[] = [
            'control_id' => (int) $planMap['framework_control_id'],
            'effectiveness_likelihood' => $appPlanL,
            'effectiveness_impact' => $appPlanI,
            'ce_likelihood' => $appPlanL,
            'ce_impact' => $appPlanI,
            'ce_confidence' => 1.0,
            'status' => 'planned',
        ];
        $proposedStages = \compute_ce_pipeline_stages($propCur, $propPlan);

        $allMatchedIds = array_values(array_unique(array_merge(
            array_map('intval', $dcCur['matched_legacy_rce_ids']),
            array_map('intval', $dcPlan['matched_legacy_rce_ids'])
        )));
        sort($allMatchedIds);

        $payload = [
            'mode' => 'PAIRED_STAGE',
            'risk_id' => $riskId,
            'current_rcm_id' => $currentRcmId,
            'current_ca_id' => $currentCaId,
            'planned_rcm_id' => $plannedRcmId,
            'planned_ca_id' => $plannedCaId,
            'legacy_ce_l_current' => round((float) $legacyStages['CE_L_current'], 4),
            'legacy_ce_i_current' => round((float) $legacyStages['CE_I_current'], 4),
            'legacy_ce_l_target' => round((float) $legacyStages['CE_L_target'], 4),
            'legacy_ce_i_target' => round((float) $legacyStages['CE_I_target'], 4),
            'proposed_ce_l_current' => round((float) $proposedStages['CE_L_current'], 4),
            'proposed_ce_i_current' => round((float) $proposedStages['CE_I_current'], 4),
            'proposed_ce_l_target' => round((float) $proposedStages['CE_L_target'], 4),
            'proposed_ce_i_target' => round((float) $proposedStages['CE_I_target'], 4),
            'delta_ce_l_current' => round((float) $proposedStages['CE_L_current'] - (float) $legacyStages['CE_L_current'], 4),
            'delta_ce_i_current' => round((float) $proposedStages['CE_I_current'] - (float) $legacyStages['CE_I_current'], 4),
            'delta_ce_l_target' => round((float) $proposedStages['CE_L_target'] - (float) $legacyStages['CE_L_target'], 4),
            'delta_ce_i_target' => round((float) $proposedStages['CE_I_target'] - (float) $legacyStages['CE_I_target'], 4),
            'matched_legacy_rce_ids' => $allMatchedIds,
        ];
        $payload['reconciliation_hash'] = hash('sha256', (string) json_encode($payload));

        return $payload;
    }

    /**
     * R7-F-001 Closure: Paired-stage (current + planned) Atomic Cutover in ONE FOR UPDATE transaction.
     * Enforces LEG-DEC-05 Option A STRICT ZERO VARIANCE (0.0000) across BOTH current and target stages.
     */
    public static function executePairedStageAtomicCutover(
        PDO $db,
        int $riskId,
        int $currentRcmId,
        int $currentCaId,
        int $plannedRcmId,
        int $plannedCaId,
        int $makerUid,
        int $checkerUid,
        string $expectedReconciliationHash
    ): array {
        if ($makerUid <= 0 || $checkerUid <= 0) {
            throw new CmAuthorizationException('Maker and Checker user IDs are required for Paired-Stage Atomic Cutover.');
        }
        if ($makerUid === $checkerUid) {
            throw new CmAuthorizationException('Maker-Checker SoD violation: maker cannot approve their own Paired-Stage Atomic Cutover.');
        }

        require_once __DIR__ . '/CmScopeService.php';
        require_once __DIR__ . '/CmRiskMappingAndAdapterService.php';

        if (!CmRiskMappingAndAdapterService::isLiveSyncEnabled($db)) {
            throw new CmAuthorizationException('Paired-Stage Atomic Cutover blocked: kill-switch cm_ce_live_sync_enabled = 0.');
        }

        $riskScopeSql = CmScopeService::riskWhereSql($db, $checkerUid, 'r');
        if ($riskScopeSql === '1=0') {
            throw new CmAuthorizationException('Scope violation: Checker has no authorized scope.');
        }
        $rChk = $db->prepare("SELECT 1 FROM risks r WHERE r.id = :rid AND ({$riskScopeSql}) LIMIT 1");
        $rChk->execute([':rid' => $riskId]);
        if (!$rChk->fetchColumn()) {
            throw new CmAuthorizationException("Scope violation: Risk #{$riskId} is outside Checker authorized scope.");
        }

        $ownTx = !$db->inTransaction();
        if ($ownTx) {
            $db->beginTransaction();
        }
        try {
            $shadow = self::runPairedStageShadowReconciliation($db, $riskId, $currentRcmId, $currentCaId, $plannedRcmId, $plannedCaId);
            if ($expectedReconciliationHash === '' || !hash_equals($shadow['reconciliation_hash'], $expectedReconciliationHash)) {
                throw new CmConflictException('Paired-stage reconciliation hash mismatch (state drifted since review).');
            }

            if (
                abs((float) $shadow['delta_ce_l_current']) > 0.0000001
                || abs((float) $shadow['delta_ce_i_current']) > 0.0000001
                || abs((float) $shadow['delta_ce_l_target']) > 0.0000001
                || abs((float) $shadow['delta_ce_i_target']) > 0.0000001
            ) {
                throw new CmValidationException('LEG-DEC-05 ZERO VARIANCE BLOCK: Paired-Stage Atomic Cutover rejected due to non-zero CE delta.');
            }

            $matchedIds = $shadow['matched_legacy_rce_ids'];
            $retiredSnapshots = [];
            if ($matchedIds !== []) {
                $in = implode(',', array_map('intval', $matchedIds));
                $snapStmt = $db->query("SELECT * FROM risk_control_effectiveness WHERE id IN ({$in}) ORDER BY id ASC FOR UPDATE");
                $retiredSnapshots = $snapStmt ? $snapStmt->fetchAll(PDO::FETCH_ASSOC) : [];
                if (count($retiredSnapshots) !== count($matchedIds)) {
                    throw new CmConflictException('Matched legacy RCE row count changed during paired lock acquisition.');
                }
                $db->exec("DELETE FROM risk_control_effectiveness WHERE id IN ({$in})");
            }

            $syncCur = CmRiskMappingAndAdapterService::syncApprovedAssessmentToRce($db, $currentRcmId, $currentCaId, $makerUid, $checkerUid, false);
            $syncPlan = CmRiskMappingAndAdapterService::syncApprovedAssessmentToRce($db, $plannedRcmId, $plannedCaId, $makerUid, $checkerUid, false);

            $syncedEntries = [
                ['stage' => 'current', 'rca_id' => $syncCur['rca_id'] ?? null, 'synced_rce_id' => $syncCur['synced_rce_id'] ?? null],
                ['stage' => 'planned', 'rca_id' => $syncPlan['rca_id'] ?? null, 'synced_rce_id' => $syncPlan['synced_rce_id'] ?? null],
            ];

            CmAuditService::record($db, 'ATOMIC_CUTOVER', $riskId, 'ATOMIC_CUTOVER', $checkerUid, [
                'mode' => 'PAIRED_STAGE',
                'risk_id' => $riskId,
                'retired_legacy_rce_rows' => $retiredSnapshots,
            ], [
                'mode' => 'PAIRED_STAGE',
                'risk_id' => $riskId,
                'synced_entries' => $syncedEntries,
                'reconciliation_hash' => $shadow['reconciliation_hash'],
                'maker_user_id' => $makerUid,
                'checker_user_id' => $checkerUid,
            ]);
            $auditLogId = (int) $db->lastInsertId();

            if ($ownTx) {
                $db->commit();
                self::refreshVersionedRiskScoring($riskId);
            }

            return [
                'status' => 'PAIRED_CUTOVER_COMPLETED',
                'audit_log_id' => $auditLogId,
                'risk_id' => $riskId,
                'retired_legacy_rce_ids' => $matchedIds,
                'synced_entries' => $syncedEntries,
                'reconciliation_hash' => $shadow['reconciliation_hash'],
            ];
        } catch (\Throwable $e) {
            if ($ownTx && $db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Flush versioned risk scoring cache after an atomic cutover/rollback commits cleanly.
     */
    private static function refreshVersionedRiskScoring(int $riskId): void
    {
        if ($riskId <= 0) {
            return;
        }
        if (!\function_exists('persist_risk_scores_from_ce')) {
            $ceScoringPath = \realpath(__DIR__ . '/../ce_risk_scoring.php');
            if ($ceScoringPath && \is_file($ceScoringPath)) {
                require_once $ceScoringPath;
            }
        }
        if (\function_exists('persist_risk_scores_from_ce')) {
            $displayRiskId = \function_exists('risk_get_display_id')
                ? (int) \risk_get_display_id($riskId)
                : ($riskId + 1000);
            try {
                \persist_risk_scores_from_ce($displayRiskId);
                if (\function_exists('risk_version_submit_flush_or_fail')) {
                    \risk_version_submit_flush_or_fail();
                }
            } catch (\Throwable $e) {
                error_log('[Phase5] Non-fatal post-cutover scoring sync notice for risk #' . $riskId . ': ' . $e->getMessage());
            }
        }
    }
}
