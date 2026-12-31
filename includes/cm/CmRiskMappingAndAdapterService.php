<?php
declare(strict_types=1);

namespace Cm;

use PDO;

final class CmRiskMappingAndAdapterService
{
    public static function isLiveSyncEnabled(PDO $db): bool
    {
        $env = getenv('CM_CE_LIVE_SYNC_ENABLED');
        if ($env !== false && $env !== '') {
            return in_array(strtolower(trim((string) $env)), ['1', 'true', 'yes', 'on'], true);
        }
        try {
            $stmt = $db->prepare('SELECT value FROM settings WHERE name = "cm_ce_live_sync_enabled" LIMIT 1');
            $stmt->execute();
            $val = $stmt->fetchColumn();
            return in_array(strtolower(trim((string) $val)), ['1', 'true', 'yes', 'on'], true);
        } catch (\Throwable $e) {
            return false;
        }
    }

    public static function createRiskMapping(PDO $db, array $data, int $actorUserId): int
    {
        $riskId = (int) ($data['risk_id'] ?? 0);
        $implId = (int) ($data['implementation_id'] ?? 0);
        $stage = (string) ($data['stage'] ?? 'current');
        $applicability = (string) ($data['applicability'] ?? 'applicable');
        $covL = (float) ($data['coverage_l'] ?? 1.0);
        $covI = (float) ($data['coverage_i'] ?? 1.0);
        $justification = trim((string) ($data['justification'] ?? ''));

        if (!in_array($stage, ['current', 'target'], true)) {
            throw new CmValidationException('stage must be current or target');
        }

        // Validate live risk exists (never map orphans)
        $chk = $db->prepare('SELECT id FROM risks WHERE id = :rid');
        $chk->execute([':rid' => $riskId]);
        if (!$chk->fetchColumn()) {
            throw new CmValidationException('Cannot map to non-existent/orphan risk_id');
        }

        if ($applicability === 'applicable') {
            if ($covL <= 0.0 || $covL > 1.0 || $covI <= 0.0 || $covI > 1.0) {
                throw new CmValidationException('Coverage must be in (0, 1] when applicable (RCM-01)');
            }
            if (($covL < 1.0 || $covI < 1.0) && $justification === '') {
                throw new CmValidationException('Justification is mandatory when coverage < 1.0 (RCM-03)');
            }
        } elseif ($justification === '') {
            throw new CmValidationException('Justification is mandatory when applicability = not_applicable');
        }

        $implStmt = $db->prepare('SELECT library_control_id FROM cm_control_implementations WHERE id = :iid');
        $implStmt->execute([':iid' => $implId]);
        $libId = (int) $implStmt->fetchColumn();
        if ($libId <= 0) {
            throw new CmValidationException('Implementation not found');
        }

        $ins = $db->prepare(
            'INSERT INTO cm_risk_control_mappings
                (risk_id, library_control_id, implementation_id, stage, applicability, coverage_l, coverage_i, justification, workflow_status, created_by)
             VALUES (:rid, :cid, :iid, :st, :app, :cl, :ci, :just, "approved", :uid)'
        );
        $ins->execute([
            ':rid' => $riskId,
            ':cid' => $libId,
            ':iid' => $implId,
            ':st' => $stage,
            ':app' => $applicability,
            ':cl' => number_format($covL, 4, '.', ''),
            ':ci' => number_format($covI, 4, '.', ''),
            ':just' => $justification !== '' ? $justification : null,
            ':uid' => $actorUserId,
        ]);
        $mapId = (int) $db->lastInsertId();
        CmAuditService::record($db, 'RISK_MAPPING', $mapId, 'CREATE', $actorUserId, null, [
            'risk_id' => $riskId,
            'implementation_id' => $implId,
            'stage' => $stage,
            'applicability' => $applicability,
            'coverage_l' => $covL,
            'coverage_i' => $covI,
        ]);
        return $mapId;
    }

    /**
     * GOV-CM-08: Retire a Risk-Control mapping without deleting historical assessments.
     */
    public static function retireRiskMapping(PDO $db, int $mappingId, int $actorUserId, string $reason = ''): void
    {
        $stmt = $db->prepare('SELECT * FROM cm_risk_control_mappings WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $mappingId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new CmValidationException('Risk-Control mapping not found');
        }
        if ($row['workflow_status'] === 'retired') {
            return;
        }

        $upd = $db->prepare('UPDATE cm_risk_control_mappings SET workflow_status = "retired", row_version = row_version + 1, updated_at = NOW() WHERE id = :id');
        $upd->execute([':id' => $mappingId]);

        CmAuditService::record($db, 'RISK_MAPPING', $mappingId, 'RETIRE', $actorUserId, [
            'workflow_status' => $row['workflow_status'],
            'risk_id' => (int) $row['risk_id'],
            'implementation_id' => (int) $row['implementation_id'],
        ], [
            'workflow_status' => 'retired',
            'reason' => $reason !== '' ? $reason : null,
        ]);
    }

    /**
     * Approved CE Adapter: BLK-03C Option A (Applied_OCE = Final_OCE x Coverage),
     * transactional, idempotent via sync_hash, Row-Level Ownership tagged via cm_risk_control_assessment_id.
     */
    public static function syncApprovedAssessmentToRce(
        PDO $db,
        int $riskControlMappingId,
        int $controlAssessmentId,
        int $submitterId,
        int $approverId,
        bool $shadowOnly = true
    ): array {
        if ($submitterId === $approverId) {
            throw new CmAuthorizationException('Maker-Checker SoD violation: submitter cannot approve Risk-Control Assessment');
        }
        if (!$shadowOnly && !self::isLiveSyncEnabled($db)) {
            throw new CmAuthorizationException('Active Mode Live Sync is disabled (cm_ce_live_sync_enabled = 0)');
        }

        $ownTx = !$db->inTransaction();
        if ($ownTx) {
            $db->beginTransaction();
        }
        try {
            $stmt = $db->prepare(
                'SELECT rcm.*, ci.framework_control_id,
                        ca.final_oce_l, ca.final_oce_i, ca.workflow_status AS ca_status, ca.valid_until
                 FROM cm_risk_control_mappings rcm
                 INNER JOIN cm_control_implementations ci ON ci.id = rcm.implementation_id
                 INNER JOIN cm_control_assessments ca ON ca.id = :caid AND ca.implementation_id = rcm.implementation_id
                 WHERE rcm.id = :mid
                 FOR UPDATE'
            );
            $stmt->execute([':mid' => $riskControlMappingId, ':caid' => $controlAssessmentId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                throw new CmValidationException('Risk-Control mapping or Control Assessment not found');
            }
            if ($row['applicability'] !== 'applicable') {
                throw new CmValidationException('RCM-01: not_applicable mapping is excluded from CE sync');
            }
            if ($row['ca_status'] !== 'approved') {
                throw new CmValidationException('RCM-02: Only approved cm_control_assessments may sync');
            }
            if (!empty($row['valid_until']) && (string) $row['valid_until'] < date('Y-m-d')) {
                throw new CmValidationException('CM_ASSESSMENT_EXPIRED: Expired Control Assessment blocked from CE sync');
            }

            $fwControlId = (int) ($row['framework_control_id'] ?? 0);
            if ($fwControlId <= 0) {
                throw new CmValidationException('CC-01: Missing framework_control_id bridge on cm_control_implementations');
            }

            // REM-02 (AUD-F-002): Enforce Double-Count Cutover Guard atomically INSIDE transaction under FOR UPDATE lock
            if (!$shadowOnly) {
                require_once __DIR__ . '/CmLegacyCutoverGuard.php';
                CmLegacyCutoverGuard::assertNoDoubleCount(
                    $db,
                    (int) $row['risk_id'],
                    (int) $row['library_control_id'],
                    (string) $row['stage'],
                    true
                );
            }

            $implL = (float) $row['final_oce_l'];
            $implI = (float) $row['final_oce_i'];
            $covL = (float) $row['coverage_l'];
            $covI = (float) $row['coverage_i'];

            // BLK-03C Option A: Applied_OCE = Final_OCE * Coverage
            $appL = round($implL * $covL, 4);
            $appI = round($implI * $covI, 4);
            $rceStatus = ($row['stage'] === 'target') ? 'planned' : 'current';

            $syncHash = hash('sha256', implode('|', [
                (int) $row['risk_id'],
                $fwControlId,
                $rceStatus,
                number_format($appL, 4, '.', ''),
                number_format($appI, 4, '.', ''),
                $controlAssessmentId,
            ]));

            // Check idempotency if already synced with exact same sync_hash
            $dup = $db->prepare(
                'SELECT id, synced_rce_id FROM cm_risk_control_assessments
                 WHERE risk_control_mapping_id = :mid AND sync_hash = :sh AND workflow_status = "approved"
                 LIMIT 1'
            );
            $dup->execute([':mid' => $riskControlMappingId, ':sh' => $syncHash]);
            $existing = $dup->fetch(PDO::FETCH_ASSOC);
            if ($existing) {
                if ($ownTx) {
                    $db->commit();
                }
                return [
                    'status' => 'NO_OP_IDEMPOTENT',
                    'rca_id' => (int) $existing['id'],
                    'synced_rce_id' => $existing['synced_rce_id'] !== null ? (int) $existing['synced_rce_id'] : null,
                    'applied_oce_l' => $appL,
                    'applied_oce_i' => $appI,
                    'sync_hash' => $syncHash,
                ];
            }

            $ins = $db->prepare(
                'INSERT INTO cm_risk_control_assessments
                    (risk_control_mapping_id, control_assessment_id, impl_oce_l, impl_oce_i,
                     coverage_l, coverage_i, applied_oce_l, applied_oce_i, workflow_status,
                     sync_hash, submitted_by, approved_by, approved_at)
                 VALUES (:mid, :caid, :il, :ii, :cl, :ci, :al, :ai, "approved", :sh, :sub, :app, NOW())'
            );
            $ins->execute([
                ':mid' => $riskControlMappingId,
                ':caid' => $controlAssessmentId,
                ':il' => number_format($implL, 4, '.', ''),
                ':ii' => number_format($implI, 4, '.', ''),
                ':cl' => number_format($covL, 4, '.', ''),
                ':ci' => number_format($covI, 4, '.', ''),
                ':al' => number_format($appL, 4, '.', ''),
                ':ai' => number_format($appI, 4, '.', ''),
                ':sh' => $syncHash,
                ':sub' => $submitterId,
                ':app' => $approverId,
            ]);
            $rcaId = (int) $db->lastInsertId();

            $syncedRceId = null;
            $riskScoringRecalculated = false;
            if (!$shadowOnly) {
                // Capture prior RCE values for ce_effectiveness_audit_log (GOV-CM-09)
                $prevStmt = $db->prepare('SELECT effectiveness_likelihood, effectiveness_impact, ce_level_l, ce_level_i FROM risk_control_effectiveness WHERE risk_id = :rid AND control_id = :cid AND status = :st LIMIT 1');
                $prevStmt->execute([':rid' => (int) $row['risk_id'], ':cid' => $fwControlId, ':st' => $rceStatus]);
                $prevRce = $prevStmt->fetch(PDO::FETCH_ASSOC) ?: null;

                // Upsert into risk_control_effectiveness with Row-Level Ownership tag
                $up = $db->prepare(
                    'INSERT INTO risk_control_effectiveness
                        (risk_id, control_id, effectiveness_likelihood, effectiveness_impact, status,
                         lifecycle_status, ce_source, cm_risk_control_assessment_id, sync_hash)
                     VALUES
                        (:rid, :cid, :al, :ai, :st, "approved", "calculated", :rcaid, :sh)
                     ON DUPLICATE KEY UPDATE
                        effectiveness_likelihood = VALUES(effectiveness_likelihood),
                        effectiveness_impact = VALUES(effectiveness_impact),
                        lifecycle_status = "approved",
                        ce_source = "calculated",
                        cm_risk_control_assessment_id = VALUES(cm_risk_control_assessment_id),
                        sync_hash = VALUES(sync_hash),
                        updated_at = CURRENT_TIMESTAMP'
                );
                $up->execute([
                    ':rid' => (int) $row['risk_id'],
                    ':cid' => $fwControlId,
                    ':al' => number_format($appL, 4, '.', ''),
                    ':ai' => number_format($appI, 4, '.', ''),
                    ':st' => $rceStatus,
                    ':rcaid' => $rcaId,
                    ':sh' => $syncHash,
                ]);

                $qRce = $db->prepare('SELECT id FROM risk_control_effectiveness WHERE risk_id = :rid AND control_id = :cid AND status = :st LIMIT 1');
                $qRce->execute([':rid' => (int) $row['risk_id'], ':cid' => $fwControlId, ':st' => $rceStatus]);
                $syncedRceId = (int) $qRce->fetchColumn();

                $db->prepare('UPDATE cm_risk_control_assessments SET synced_rce_id = :rceid, synced_at = NOW() WHERE id = :id')
                    ->execute([':rceid' => $syncedRceId, ':id' => $rcaId]);

                // GOV-CM-09: Record CE change audit in ce_effectiveness_audit_log within same transaction
                if (\function_exists('table_exists') && \table_exists('ce_effectiveness_audit_log')) {
                    $ceAud = $db->prepare(
                        'INSERT INTO ce_effectiveness_audit_log
                            (risk_id, control_id, status, dimension, old_percent, new_percent, old_level, new_level,
                             deviation, severity, user_id, justification, created_at)
                         VALUES
                            (:rid, :cid, :st, :dim, :old_p, :new_p, :old_l, :new_l, 0, "ok", :uid, :just, NOW())'
                    );
                    $just = 'CM Approved CE Adapter Live Sync (RCA #' . $rcaId . ')';
                    $ceAud->execute([
                        ':rid' => (int) $row['risk_id'],
                        ':cid' => $fwControlId,
                        ':st' => $rceStatus,
                        ':dim' => 'likelihood',
                        ':old_p' => $prevRce ? (float) ($prevRce['effectiveness_likelihood'] ?? 0) : 0.0,
                        ':new_p' => $appL,
                        ':old_l' => $prevRce && isset($prevRce['ce_level_l']) ? (int) $prevRce['ce_level_l'] : null,
                        ':new_l' => null,
                        ':uid' => $approverId,
                        ':just' => $just,
                    ]);
                    $ceAud->execute([
                        ':rid' => (int) $row['risk_id'],
                        ':cid' => $fwControlId,
                        ':st' => $rceStatus,
                        ':dim' => 'impact',
                        ':old_p' => $prevRce ? (float) ($prevRce['effectiveness_impact'] ?? 0) : 0.0,
                        ':new_p' => $appI,
                        ':old_l' => $prevRce && isset($prevRce['ce_level_i']) ? (int) $prevRce['ce_level_i'] : null,
                        ':new_l' => null,
                        ':uid' => $approverId,
                        ':just' => $just,
                    ]);
                }

                CmAuditService::record($db, 'CE_SYNC', $rcaId, 'CE_SYNC', $approverId, null, [
                    'risk_id' => (int) $row['risk_id'],
                    'framework_control_id' => $fwControlId,
                    'rce_id' => $syncedRceId,
                    'status' => $rceStatus,
                    'applied_oce_l' => $appL,
                    'applied_oce_i' => $appI,
                    'sync_hash' => $syncHash,
                ]);
            }

            if ($ownTx) {
                $db->commit();
            }
            if (!$shadowOnly) {
                if (!function_exists('ce_risk_batch_invalidate_control_effectiveness')) {
                    $batchPath = realpath(__DIR__ . '/../ce_risk_data_batch.php');
                    if ($batchPath && is_file($batchPath)) {
                        require_once $batchPath;
                    }
                }
                if (function_exists('ce_risk_batch_invalidate_control_effectiveness')) {
                    ce_risk_batch_invalidate_control_effectiveness((int) $row['risk_id']);
                }

                // GOV-CM-09: Immediately recalculate risk_scoring via existing phase4_unified pipeline (zero engine edits)
                if (!function_exists('persist_risk_scores_from_ce')) {
                    $ceScoringPath = realpath(__DIR__ . '/../ce_risk_scoring.php');
                    if ($ceScoringPath && is_file($ceScoringPath)) {
                        require_once $ceScoringPath;
                    }
                }
                if (function_exists('persist_risk_scores_from_ce')) {
                    $displayRiskId = function_exists('risk_get_display_id')
                        ? (int) risk_get_display_id((int) $row['risk_id'])
                        : ((int) $row['risk_id'] + 1000);
                    try {
                        $riskScoringRecalculated = (bool) persist_risk_scores_from_ce($displayRiskId);
                        if (function_exists('risk_version_submit_flush_or_fail')) {
                            risk_version_submit_flush_or_fail();
                        }
                    } catch (\Throwable $scoreErr) {
                        error_log('[GOV-CM-09] Non-fatal risk_scoring recalc notice for risk #' . (int) $row['risk_id'] . ': ' . $scoreErr->getMessage());
                    }
                }
            }
            return [
                'status' => $shadowOnly ? 'SHADOW_RECORDED' : 'SYNCED',
                'rca_id' => $rcaId,
                'synced_rce_id' => $syncedRceId,
                'applied_oce_l' => $appL,
                'applied_oce_i' => $appI,
                'sync_hash' => $syncHash,
                'risk_scoring_recalculated' => $riskScoringRecalculated,
            ];
        } catch (\Throwable $e) {
            if ($ownTx && $db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
    }
}
