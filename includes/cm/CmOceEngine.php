<?php
declare(strict_types=1);

namespace Cm;

use PDO;

final class CmOceEngine
{
    /**
     * Pure OCE + Critical Measure Gate calculator (4-decimal deterministic).
     * DE is informational only (uses_de = false) and never enters this calculation.
     *
     * @param array<int,array<string,mixed>> $measures Each: measure_id, assessment_state, criticality, weight_l, weight_i, oce_l, oce_i, gate_cap_override_l, gate_cap_override_i
     * @param array<string,array{cap_l:?float,cap_i:?float}> $policyRules Keyed by "{criticality}:{assessment_state}"
     */
    public static function computeControlOce(array $measures, array $policyRules): array
    {
        $numL = 0.0;
        $denL = 0.0;
        $numI = 0.0;
        $denI = 0.0;
        $gateL = null;
        $gateI = null;
        $gateTriggeredIds = [];
        $weightsSnapshot = [];

        foreach ($measures as $m) {
            $state = (string) ($m['assessment_state'] ?? 'NOT_ASSESSED');
            $crit = (string) ($m['criticality'] ?? 'normal');
            $wL = max(0.0, (float) ($m['weight_l'] ?? 1.0));
            $wI = max(0.0, (float) ($m['weight_i'] ?? 1.0));
            $mid = (int) ($m['measure_id'] ?? 0);

            if ($state === 'NOT_APPLICABLE') {
                continue;
            }

            $effL = ($state === 'VALIDATED') ? (float) ($m['oce_l'] ?? 0.0) : 0.0;
            $effI = ($state === 'VALIDATED') ? (float) ($m['oce_i'] ?? 0.0) : 0.0;

            if ($state === 'APPROVED_EXCEPTION') {
                $effL = (float) ($m['oce_l'] ?? 0.0);
                $effI = (float) ($m['oce_i'] ?? 0.0);
            }

            if ($wL > 0.0) {
                $numL += $wL * $effL;
                $denL += $wL;
            }
            if ($wI > 0.0) {
                $numI += $wI * $effI;
                $denI += $wI;
            }

            $weightsSnapshot[] = [
                'measure_id' => $mid,
                'state' => $state,
                'criticality' => $crit,
                'weight_l' => $wL,
                'weight_i' => $wI,
                'eff_oce_l' => $effL,
                'eff_oce_i' => $effI,
            ];

            // Dynamic Critical Measure Gate lookup
            $ruleKey = $crit . ':' . $state;
            $capL = $m['gate_cap_override_l'] ?? ($policyRules[$ruleKey]['cap_l'] ?? null);
            $capI = $m['gate_cap_override_i'] ?? ($policyRules[$ruleKey]['cap_i'] ?? null);

            if ($capL !== null && in_array($state, ['NOT_IMPLEMENTED', 'FAILED', 'NOT_ASSESSED', 'APPROVED_EXCEPTION'], true)) {
                $capLf = (float) $capL;
                $gateL = ($gateL === null) ? $capLf : min($gateL, $capLf);
                $gateTriggeredIds[$mid] = true;
            }
            if ($capI !== null && in_array($state, ['NOT_IMPLEMENTED', 'FAILED', 'NOT_ASSESSED', 'APPROVED_EXCEPTION'], true)) {
                $capIf = (float) $capI;
                $gateI = ($gateI === null) ? $capIf : min($gateI, $capIf);
                $gateTriggeredIds[$mid] = true;
            }
        }

        $incomplete = ($denL <= 0.0 && $denI <= 0.0);
        $weightedL = $denL > 0.0 ? round($numL / $denL, 4) : 0.0;
        $weightedI = $denI > 0.0 ? round($numI / $denI, 4) : 0.0;

        $finalL = ($gateL !== null) ? min($weightedL, round($gateL, 4)) : $weightedL;
        $finalI = ($gateI !== null) ? min($weightedI, round($gateI, 4)) : $weightedI;

        return [
            'weighted_oce_l' => $weightedL,
            'weighted_oce_i' => $weightedI,
            'gate_l' => $gateL !== null ? round($gateL, 4) : null,
            'gate_i' => $gateI !== null ? round($gateI, 4) : null,
            'final_oce_l' => $finalL,
            'final_oce_i' => $finalI,
            'incomplete_flag' => $incomplete ? 1 : 0,
            'gate_triggered_measure_ids' => array_keys($gateTriggeredIds),
            'weights_snapshot' => $weightsSnapshot,
        ];
    }

    public static function loadActiveGateRules(PDO $db, string $policyVersion = 'gate_policy_v1'): array
    {
        $stmt = $db->prepare(
            'SELECT criticality, assessment_state, cap_l, cap_i
             FROM cm_gate_policy_rules
             WHERE policy_version = :pv AND (effective_to IS NULL OR effective_to >= CURDATE())'
        );
        $stmt->execute([':pv' => $policyVersion]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[$r['criticality'] . ':' . $r['assessment_state']] = [
                'cap_l' => $r['cap_l'] !== null ? (float) $r['cap_l'] : null,
                'cap_i' => $r['cap_i'] !== null ? (float) $r['cap_i'] : null,
            ];
        }
        return $out;
    }

    public static function createAndApproveControlAssessment(
        PDO $db,
        int $implementationId,
        string $period,
        int $submitterId,
        int $approverId,
        ?string $validUntil = null
    ): int {
        if ($submitterId === $approverId) {
            throw new CmAuthorizationException('Maker-Checker SoD violation: submitter cannot approve own Control Assessment');
        }

        $stmt = $db->prepare(
            'SELECT im.measure_id, cmm.criticality, cmm.weight_l, cmm.weight_i,
                    cmm.gate_cap_override_l, cmm.gate_cap_override_i,
                    COALESCE(ma.assessment_state, "NOT_ASSESSED") AS assessment_state,
                    ma.oce_l, ma.oce_i
             FROM cm_implementation_measures im
             INNER JOIN cm_control_implementations ci ON ci.id = im.implementation_id
             INNER JOIN cm_control_measure_map cmm
                 ON cmm.library_control_id = ci.library_control_id AND cmm.measure_id = im.measure_id
             LEFT JOIN cm_measure_assessments ma
                 ON ma.implementation_measure_id = im.id
                 AND ma.assessment_period = :period
                 AND ma.workflow_status = "approved"
             WHERE im.implementation_id = :iid'
        );
        $stmt->execute([':iid' => $implementationId, ':period' => $period]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $rules = self::loadActiveGateRules($db);
        $calc = self::computeControlOce($rows, $rules);
        if ($calc['incomplete_flag'] === 1) {
            throw new CmValidationException('INCOMPLETE_ASSESSMENT: SUM(weight) = 0, approval blocked');
        }

        $ins = $db->prepare(
            'INSERT INTO cm_control_assessments
                (implementation_id, assessment_period, weighted_oce_l, weighted_oce_i,
                 gate_l, gate_i, gate_triggered_measure_ids_json, weights_snapshot_json,
                 final_oce_l, final_oce_i, incomplete_flag, workflow_status, formula_version,
                 valid_until, submitted_by, approved_by, approved_at)
             VALUES
                (:iid, :period, :wl, :wi, :gl, :gi, :gids, :wsnap, :fl, :fi, 0, "approved",
                 "oce_weighted_gate_v1", :vu, :sub, :app, NOW())'
        );
        $ins->execute([
            ':iid' => $implementationId,
            ':period' => $period,
            ':wl' => number_format($calc['weighted_oce_l'], 4, '.', ''),
            ':wi' => number_format($calc['weighted_oce_i'], 4, '.', ''),
            ':gl' => $calc['gate_l'] !== null ? number_format($calc['gate_l'], 4, '.', '') : null,
            ':gi' => $calc['gate_i'] !== null ? number_format($calc['gate_i'], 4, '.', '') : null,
            ':gids' => json_encode($calc['gate_triggered_measure_ids']),
            ':wsnap' => json_encode($calc['weights_snapshot']),
            ':fl' => number_format($calc['final_oce_l'], 4, '.', ''),
            ':fi' => number_format($calc['final_oce_i'], 4, '.', ''),
            ':vu' => $validUntil,
            ':sub' => $submitterId,
            ':app' => $approverId,
        ]);
        $caId = (int) $db->lastInsertId();
        CmAuditService::record($db, 'CONTROL_ASSESSMENT', $caId, 'APPROVE', $approverId, null, [
            'implementation_id' => $implementationId,
            'assessment_period' => $period,
            'final_oce_l' => $calc['final_oce_l'],
            'final_oce_i' => $calc['final_oce_i'],
            'gate_l' => $calc['gate_l'],
            'gate_i' => $calc['gate_i'],
        ]);
        return $caId;
    }

    /**
     * GOV-CM-10 (BLK-03B Option A): Grant a time-bound Approved Exception with Maker-Checker SoD
     * and criticality-based TTL enforcement (<= 90d for High/Critical, <= 180d for Normal).
     */
    public static function grantApprovedException(
        PDO $db,
        int $implMeasureId,
        int $requesterId,
        int $approverId,
        string $expiresAtYmd,
        string $justification,
        ?int $exceptionId = null
    ): array {
        if ($requesterId <= 0 || $approverId <= 0) {
            throw new CmValidationException('Requester and approver user IDs are required.');
        }
        if ($requesterId === $approverId) {
            throw new CmAuthorizationException('Maker-Checker SoD violation: requester cannot self-approve Exception.');
        }
        $justification = trim($justification);
        if ($justification === '') {
            throw new CmValidationException('Justification/evidence reference is mandatory for Approved Exception.');
        }

        $expDt = \DateTimeImmutable::createFromFormat('Y-m-d', trim($expiresAtYmd));
        $today = new \DateTimeImmutable('today');
        if (!$expDt || $expDt->format('Y-m-d') !== trim($expiresAtYmd) || $expDt <= $today) {
            throw new CmValidationException('exception_expires_at must be a valid future date (YYYY-MM-DD).');
        }

        $stmt = $db->prepare(
            'SELECT im.*, COALESCE(cmm.criticality, mc.default_criticality, "normal") AS eff_criticality
             FROM cm_implementation_measures im
             INNER JOIN cm_control_implementations ci ON ci.id = im.implementation_id
             INNER JOIN cm_measure_catalog mc ON mc.id = im.measure_id
             LEFT JOIN cm_control_measure_map cmm
                 ON cmm.library_control_id = ci.library_control_id AND cmm.measure_id = im.measure_id
             WHERE im.id = :id LIMIT 1'
        );
        $stmt->execute([':id' => $implMeasureId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new CmValidationException('Implementation Measure not found.');
        }

        $crit = strtolower((string) ($row['eff_criticality'] ?? 'normal'));
        $maxDays = in_array($crit, ['critical', 'high'], true) ? 90 : 180;
        $days = (int) $today->diff($expDt)->format('%a');
        if ($days > $maxDays) {
            throw new CmValidationException("BLK-03B TTL violation: {$crit} measure exception cannot exceed {$maxDays} days (requested {$days} days).");
        }

        $exId = ($exceptionId !== null && $exceptionId > 0) ? $exceptionId : $implMeasureId;
        $db->prepare(
            'UPDATE cm_implementation_measures
             SET exception_id = :exid, exception_expires_at = :exp, row_version = row_version + 1
             WHERE id = :id'
        )->execute([
            ':exid' => $exId,
            ':exp' => $expDt->format('Y-m-d'),
            ':id' => $implMeasureId,
        ]);

        CmAuditService::record($db, 'EXCEPTION', $implMeasureId, 'EXCEPTION_APPROVE', $approverId, [
            'exception_id' => $row['exception_id'],
            'exception_expires_at' => $row['exception_expires_at'],
        ], [
            'exception_id' => $exId,
            'exception_expires_at' => $expDt->format('Y-m-d'),
            'requester_id' => $requesterId,
            'criticality' => $crit,
            'ttl_days' => $days,
            'max_ttl_days' => $maxDays,
            'justification' => $justification,
        ]);

        return [
            'impl_measure_id' => $implMeasureId,
            'exception_id' => $exId,
            'exception_expires_at' => $expDt->format('Y-m-d'),
            'criticality' => $crit,
            'max_ttl_days' => $maxDays,
        ];
    }

    /**
     * Auto-reverts expired Approved Exceptions (BLK-03B Option A).
     */
    public static function expireElapsedExceptions(PDO $db, string $todayYmd): int
    {
        $stmt = $db->prepare(
            'SELECT id, implementation_id, exception_id, exception_expires_at
             FROM cm_implementation_measures
             WHERE exception_id IS NOT NULL AND exception_expires_at IS NOT NULL AND exception_expires_at < :today'
        );
        $stmt->execute([':today' => $todayYmd]);
        $expired = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $upd = $db->prepare(
            'UPDATE cm_implementation_measures
             SET exception_id = NULL, exception_expires_at = NULL, implementation_status = "NOT_IMPLEMENTED", row_version = row_version + 1
             WHERE id = :id'
        );
        foreach ($expired as $row) {
            $id = (int) $row['id'];
            $upd->execute([':id' => $id]);
            CmAuditService::record($db, 'EXCEPTION', $id, 'EXCEPTION_EXPIRE', 0, $row, [
                'implementation_status' => 'NOT_IMPLEMENTED',
                'exception_id' => null,
            ]);
        }
        return count($expired);
    }
}
