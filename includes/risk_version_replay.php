<?php


require_once(realpath(__DIR__ . '/risk_id_helper.php'));
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * Time-travel replay: recompute scoring for a historical version and detect drift.
 */

require_once realpath(__DIR__ . '/risk_versions.php');
require_once realpath(__DIR__ . '/risk_version_scoring_hash.php');
require_once realpath(__DIR__ . '/risk_version_scoring_engine.php');
require_once realpath(__DIR__ . '/risk_version_strict.php');
require_once realpath(__DIR__ . '/risk_treatment_audit.php');
require_once realpath(__DIR__ . '/risk_version_observability.php');

/**
 * Replay scoring contract inputs for a stored version (read-only compare).
 *
 * @param array<string, mixed> $options compatibility_mode: force warn-only when engine differs
 * @return array<string, mixed>
 */
function risk_version_replay_scoring(int $version_id, array $options = []): array
{
    if ($version_id <= 0 || !risk_versions_schema_ready()) {
        return ['success' => false, 'message' => 'Versioning not available'];
    }

    $version = risk_version_get_by_id($version_id);
    if ($version === null) {
        return ['success' => false, 'message' => 'Version not found'];
    }

    $internal_risk_id = (int) $version['risk_id'];
    $stored_hash = (string) ($version['scoring_hash'] ?? '');
    $stored_engine = (string) ($version['scoring_engine_version'] ?? '');
    $current_engine = risk_version_current_scoring_engine_version();
    $engine_compatible = risk_version_scoring_engine_versions_compatible($stored_engine, $current_engine);
    $compatibility_mode = !empty($options['compatibility_mode']) || !$engine_compatible;

    $recomputed_hash = risk_version_compute_scoring_hash($internal_risk_id, $version);

    $stored_scores = [
        'current_likelihood' => $version['current_likelihood'],
        'current_impact' => $version['current_impact'],
        'target_likelihood' => $version['target_likelihood'],
        'target_impact' => $version['target_impact'],
    ];

    $display_id = risk_get_display_id((int) $internal_risk_id);
    $recomputed_scores = null;
    $route = null;

    if (!function_exists('risk_version_get_scoring_context')) {
        require_once realpath(__DIR__ . '/risk_version_submit.php');
    }

    $ctx = risk_version_get_scoring_context($internal_risk_id);
    $ctx['risk_version_id'] = $version_id;
    $ctx['version_no'] = (int) ($version['version_no'] ?? 0);
    foreach (['current_likelihood', 'current_impact', 'target_likelihood', 'target_impact', 'scoring_mode', 'scoring_source'] as $k) {
        if (array_key_exists($k, $version) && $version[$k] !== null) {
            $ctx[$k] = $version[$k];
        }
    }

    if (function_exists('risk_version_resolve_scoring_route')) {
        require_once realpath(__DIR__ . '/risk_version_scoring.php');
        try {
            $route_info = risk_version_resolve_scoring_route($internal_risk_id, $ctx);
            $route = $route_info['route'] ?? null;
        } catch (RuntimeException $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    if (function_exists('get_risk_scores')) {
        require_once realpath(__DIR__ . '/ce_risk_scoring.php');
        $scores = get_risk_scores($display_id);
        if (is_array($scores)) {
            $recomputed_scores = [
                'current_likelihood' => $scores['current']['L'] ?? null,
                'current_impact' => $scores['current']['I'] ?? null,
                'target_likelihood' => $scores['target']['L'] ?? null,
                'target_impact' => $scores['target']['I'] ?? null,
                'current_score' => $scores['current']['score'] ?? null,
                'target_score' => $scores['target']['score'] ?? null,
            ];
        }
    }

    $hash_match = $stored_hash === '' || $stored_hash === $recomputed_hash;
    $score_match = true;
    $score_diff = [];
    if (is_array($recomputed_scores)) {
        foreach (['current_likelihood', 'current_impact', 'target_likelihood', 'target_impact'] as $col) {
            $s = $stored_scores[$col];
            $r = $recomputed_scores[$col] ?? null;
            if ($s !== null && $r !== null && (int) $s !== (int) $r) {
                $score_match = false;
                $score_diff[$col] = ['stored' => (int) $s, 'recomputed' => (int) $r];
            }
        }
    }

    $drift = !$compatibility_mode && (!$hash_match || !$score_match);
    $result = [
        'success' => true,
        'version_id' => $version_id,
        'risk_id' => $internal_risk_id,
        'version_no' => (int) ($version['version_no'] ?? 0),
        'route' => $route,
        'stored_hash' => $stored_hash,
        'recomputed_hash' => $recomputed_hash,
        'hash_match' => $hash_match,
        'score_match' => $score_match,
        'score_diff' => $score_diff,
        'stored_scores' => $stored_scores,
        'recomputed_scores' => $recomputed_scores,
        'stored_engine_version' => $stored_engine,
        'current_engine_version' => $current_engine,
        'engine_compatible' => $engine_compatible,
        'compatibility_mode' => $compatibility_mode,
        'drift_detected' => $drift,
        'engine_version_warning' => $compatibility_mode && !$engine_compatible,
    ];

    if ($compatibility_mode && !$engine_compatible) {
        $result['warning'] = 'Scoring engine version mismatch — comparison is informational only';
        risk_version_audit($internal_risk_id, TREATMENT_AUDIT_HISTORICAL_DRIFT_DETECTED, [
            'risk_version_id' => $version_id,
            'version_no' => (int) ($version['version_no'] ?? 0),
            'reason' => 'engine_version_mismatch',
            'stored_engine_version' => $stored_engine,
            'current_engine_version' => $current_engine,
            'compatibility_mode' => true,
        ]);
    } elseif ($drift) {
        risk_version_observability_increment('drift_detections');
        risk_version_audit($internal_risk_id, TREATMENT_AUDIT_HISTORICAL_DRIFT_DETECTED, [
            'risk_version_id' => $version_id,
            'version_no' => (int) ($version['version_no'] ?? 0),
            'stored_hash' => $stored_hash,
            'recomputed_hash' => $recomputed_hash,
            'score_diff' => $score_diff,
        ]);
        if (risk_strict_mode()) {
            throw new RuntimeException(
                'Historical drift detected for version ' . $version_id . ' (risk ' . $internal_risk_id . ')'
            );
        }
    }

    return $result;
}
