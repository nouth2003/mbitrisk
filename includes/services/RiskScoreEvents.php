<?php
/**
 * Event hooks for denormalized risk score recalculation.
 *
 * Call sites already go through persist_risk_scores_from_ce() for:
 * - control updates (ce_autofill, ce_control_actions, ce_implicit_controls, …)
 * - risk updates / treatment strategy changes
 * - import (ImportService)
 * - optimizer / proposal engines
 *
 * This module exposes explicit helpers for call sites that need a single-risk
 * or batch refresh of the reporting denormalized columns without inventing
 * a second CE formula path.
 */

declare(strict_types=1);

if (!function_exists('risk_score_on_risk_updated')) {
    /**
     * Trigger after a risk or its controls/CE change.
     *
     * @param int|string $risk_id Display or internal id
     */
    function risk_score_on_risk_updated($risk_id): bool
    {
        $svc = realpath(__DIR__ . '/services/RiskScoreService.php');
        if ($svc !== false && is_readable($svc)) {
            require_once $svc;
        }
        if (!function_exists('computeAndStoreRiskScore')) {
            return false;
        }

        return is_array(computeAndStoreRiskScore($risk_id, true));
    }

    /**
     * Trigger after a control linked to one or more risks is updated.
     *
     * @param list<int|string> $risk_ids
     * @return int Number of successful recalcs
     */
    function risk_score_on_control_updated(array $risk_ids): int
    {
        $ok = 0;
        $seen = [];
        foreach ($risk_ids as $rid) {
            $rid = (int) $rid;
            if ($rid <= 0 || isset($seen[$rid])) {
                continue;
            }
            $seen[$rid] = true;
            if (risk_score_on_risk_updated($rid)) {
                $ok++;
            }
        }

        return $ok;
    }

    /**
     * Trigger after import or optimizer batch completes.
     *
     * @param list<int|string>|null $risk_ids Null = recalc all open risks
     * @return array{ok: int, fail: int, total: int}
     */
    function risk_score_on_batch_completed(?array $risk_ids = null): array
    {
        $svc = realpath(__DIR__ . '/services/RiskScoreService.php');
        if ($svc !== false && is_readable($svc)) {
            require_once $svc;
        }

        if ($risk_ids === null) {
            if (function_exists('risk_score_service_recalc_all')) {
                return risk_score_service_recalc_all(false);
            }

            return ['ok' => 0, 'fail' => 0, 'total' => 0];
        }

        $ok = 0;
        $fail = 0;
        foreach ($risk_ids as $rid) {
            if (risk_score_on_risk_updated($rid)) {
                $ok++;
            } else {
                $fail++;
            }
        }

        return ['ok' => $ok, 'fail' => $fail, 'total' => $ok + $fail];
    }
}
