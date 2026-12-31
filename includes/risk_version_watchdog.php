<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * Background invariant verification for versioned scoring.
 */

require_once realpath(__DIR__ . '/risk_versions.php');
require_once realpath(__DIR__ . '/risk_version_scoring_hash.php');
require_once realpath(__DIR__ . '/risk_version_strict.php');
require_once realpath(__DIR__ . '/risk_version_replay.php');
require_once realpath(__DIR__ . '/risk_version_auto_heal.php');
require_once realpath(__DIR__ . '/risk_version_observability.php');

/**
 * Verify all active risk versions for scoring integrity.
 *
 * @param bool|null $auto_repair null = derive from auto-heal policy
 * @return array<string, mixed>
 */
function risk_version_verify_all(?bool $auto_repair = null): array
{
    if (!risk_versions_schema_ready()) {
        return ['success' => false, 'message' => 'Versioning schema not ready', 'checked' => 0];
    }

    if (risk_strict_mode()) {
        $auto_repair = false;
    } elseif ($auto_repair === null) {
        $auto_repair = risk_auto_heal_action('mismatch') === RISK_AUTO_HEAL_REPAIR
            || risk_auto_heal_action('drift') === RISK_AUTO_HEAL_REPAIR;
    }

    $db = db_open();
    $stmt = $db->query(
        'SELECT v.id AS version_id, v.risk_id
         FROM risk_versions v
         INNER JOIN risks r ON r.current_version_id = v.id
         WHERE v.is_active = 1
         ORDER BY v.risk_id'
    );
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    db_close($db);

    $report = [
        'success' => true,
        'checked' => count($rows),
        'hash_mismatches' => 0,
        'score_mismatches' => 0,
        'mode_mismatches' => 0,
        'orphan_ce_dirty' => 0,
        'repaired' => 0,
        'policy' => risk_auto_heal_policy(),
        'errors' => [],
    ];

    foreach ($rows as $row) {
        $version_id = (int) $row['version_id'];
        $risk_id = (int) $row['risk_id'];

        try {
            $version = risk_version_get_by_id($version_id);
            if ($version === null) {
                continue;
            }

            $computed_hash = risk_version_compute_scoring_hash($risk_id, $version);
            $stored_hash = (string) ($version['scoring_hash'] ?? '');
            if ($stored_hash !== '' && $stored_hash !== $computed_hash) {
                $report['hash_mismatches']++;
                $report['errors'][] = "hash mismatch risk {$risk_id} version {$version_id}";

                $repaired = false;
                $drift_action = risk_auto_heal_action('drift');
                if ($auto_repair && $drift_action === RISK_AUTO_HEAL_REPAIR && field_exists_in_table('scoring_hash', 'risk_versions')) {
                    $repaired = risk_auto_heal_apply('drift', $risk_id, $version_id, static function () use ($computed_hash, $version_id): void {
                        $db = db_open();
                        $u = $db->prepare('UPDATE risk_versions SET scoring_hash = :h WHERE id = :id');
                        $u->bindValue(':h', $computed_hash, PDO::PARAM_STR);
                        $u->bindValue(':id', $version_id, PDO::PARAM_INT);
                        $u->execute();
                        db_close($db);
                    });
                } else {
                    risk_auto_heal_apply('drift', $risk_id, $version_id);
                }
                if ($repaired) {
                    $report['repaired']++;
                }
            }

            if (function_exists('risk_version_build_extended_fields')) {
                require_once realpath(__DIR__ . '/risk_version_submit.php');
                $expected_mode = risk_version_build_extended_fields($risk_id)['scoring_mode'] ?? '';
                $actual_mode = (string) ($version['scoring_mode'] ?? '');
                if ($expected_mode !== '' && $actual_mode !== '' && $expected_mode !== $actual_mode) {
                    $report['mode_mismatches']++;
                    $report['errors'][] = "scoring_mode mismatch risk {$risk_id}: {$actual_mode} vs {$expected_mode}";
                    risk_auto_heal_apply('mismatch', $risk_id, $version_id);
                }
            }

            if (table_exists('risk_scoring')) {
                $db = db_open();
                $s = $db->prepare(
                    'SELECT current_likelihood, current_impact, target_likelihood, target_impact
                     FROM risk_scoring WHERE id = :id LIMIT 1'
                );
                $s->bindValue(':id', $risk_id, PDO::PARAM_INT);
                $s->execute();
                $scoring = $s->fetch(PDO::FETCH_ASSOC) ?: [];
                db_close($db);

                foreach (['current_likelihood', 'current_impact', 'target_likelihood', 'target_impact'] as $col) {
                    $v = $version[$col] ?? null;
                    $rs = $scoring[$col] ?? null;
                    if ($v !== null && $rs !== null && (int) $v !== (int) $rs) {
                        $report['score_mismatches']++;
                        $report['errors'][] = "score mismatch risk {$risk_id} {$col}";

                        $repaired = false;
                        $mismatch_action = risk_auto_heal_action('mismatch');
                        if ($auto_repair && $mismatch_action === RISK_AUTO_HEAL_REPAIR) {
                            $repaired = risk_auto_heal_apply('mismatch', $risk_id, $version_id, static function () use ($col, $rs, $version_id): void {
                                $db = db_open();
                                $u = $db->prepare("UPDATE risk_versions SET {$col} = :val WHERE id = :id");
                                $u->bindValue(':val', (int) $rs, PDO::PARAM_INT);
                                $u->bindValue(':id', $version_id, PDO::PARAM_INT);
                                $u->execute();
                                db_close($db);
                            });
                        } else {
                            risk_auto_heal_apply('mismatch', $risk_id, $version_id);
                        }
                        if ($repaired) {
                            $report['repaired']++;
                        }
                        break;
                    }
                }
            }
        } catch (Throwable $e) {
            $report['errors'][] = 'risk ' . $risk_id . ': ' . $e->getMessage();
        }
    }

    if (!empty($GLOBALS['_risk_version_submit_ce_dirty'])) {
        $dirty_risk_ids = array_keys($GLOBALS['_risk_version_submit_ce_dirty']);
        $report['orphan_ce_dirty'] = count($dirty_risk_ids);
        $report['errors'][] = 'orphan CE-dirty flags in runtime state: ' . $report['orphan_ce_dirty'];

        foreach ($dirty_risk_ids as $dirty_risk_id) {
            if (risk_auto_heal_apply('ce_dirty', (int) $dirty_risk_id) && $report['repaired'] >= 0) {
                $report['repaired']++;
            }
        }
    }

    if ($report['hash_mismatches'] > 0 || $report['score_mismatches'] > 0 || $report['mode_mismatches'] > 0) {
        risk_version_observability_increment(
            'invariant_violations',
            $report['hash_mismatches'] + $report['score_mismatches'] + $report['mode_mismatches']
        );
        if (risk_strict_mode()) {
            throw new RuntimeException(
                'risk_version_verify_all found ' . count($report['errors']) . ' invariant violation(s)'
            );
        }
    }

    $report['alerts'] = risk_version_observability_check_alerts();

    return $report;
}
