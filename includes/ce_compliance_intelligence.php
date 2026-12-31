<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

require_once __DIR__ . '/ce_iso_control_library.php';
require_once __DIR__ . '/ce_control_evidence.php';

/**
 * Map framework control IDs → ISO Annex A refs (control_number).
 *
 * @param array<int, int> $framework_control_ids
 * @return array<int, string> fw_id => iso_ref
 */
function ce_compliance_map_framework_to_iso(array $framework_control_ids): array
{
    $framework_control_ids = array_values(array_unique(array_filter(array_map('intval', $framework_control_ids))));
    if ($framework_control_ids === [] || !function_exists('db_open') || !function_exists('table_exists')) {
        return [];
    }
    if (!table_exists('framework_controls')) {
        return [];
    }

    $db = db_open();
    $ph = implode(',', array_fill(0, count($framework_control_ids), '?'));
    $stmt = $db->prepare("SELECT id, control_number, short_name FROM framework_controls WHERE id IN ({$ph})");
    $stmt->execute($framework_control_ids);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    db_close($db);

    $map = [];
    foreach ($rows as $row) {
        $id = (int) ($row['id'] ?? 0);
        $num = (string) ($row['control_number'] ?? '');
        if ($num === '') {
            $num = (string) ($row['short_name'] ?? '');
        }
        $ref = ce_iso_normalize_control_ref($num);
        if ($ref !== '') {
            $map[$id] = $ref;
        }
    }

    return $map;
}

/**
 * Implemented ISO refs from current control rows.
 *
 * @param array<int, array<string, mixed>> $current_controls
 * @return array<string, array{framework_id: int, CE_L: float, CE_I: float}>
 */
function ce_compliance_implemented_iso_map(array $current_controls): array
{
    $fw_ids = array_map(static fn ($r) => (int) ($r['control_id'] ?? 0), $current_controls);
    $iso_by_fw = ce_compliance_map_framework_to_iso($fw_ids);
    $out = [];

    foreach ($current_controls as $row) {
        $fw = (int) ($row['control_id'] ?? 0);
        if ($fw <= 0 || !isset($iso_by_fw[$fw])) {
            continue;
        }
        $ref = $iso_by_fw[$fw];
        if (!function_exists('ce_row_axis_aggregate_fraction')) {
            continue;
        }
        $row = ce_row_apply_legacy_operating_ce($row);
        $ce_l = ce_row_axis_aggregate_fraction($row, 'likelihood');
        $ce_i = ce_row_axis_aggregate_fraction($row, 'impact');
        if (!isset($out[$ref]) || ($ce_l + $ce_i) > ($out[$ref]['CE_L'] + $out[$ref]['CE_I'])) {
            $learned = function_exists('ce_learned_effectiveness') ? ce_learned_effectiveness($fw) : null;
            if ($learned !== null && !empty($learned['active'])) {
                $ce_l = (float) $learned['CE_L'];
                $ce_i = (float) $learned['CE_I'];
            }
            $out[$ref] = [
                'framework_id' => $fw,
                'CE_L' => $ce_l,
                'CE_I' => $ce_i,
            ];
        }
    }

    return $out;
}

/**
 * @param array<string, mixed> $scores
 * @param array<string, mixed> $risk_ctx from ce_assistant_load_risk_context
 * @return array<int, array<string, mixed>>
 */
function ce_compliance_build_soa(array $scores, array $risk_ctx = []): array
{
    $risk_id = (int) ($scores['risk_id'] ?? 0);
    $internal_id = (int) ($scores['internal_id'] ?? 0);
    $recommendations = (array) ($scores['control_recommendations'] ?? []);
    $rec_refs = [];
    foreach ($recommendations as $rec) {
        $ref = (string) ($rec['control_id'] ?? '');
        if ($ref !== '') {
            $rec_refs[$ref] = (string) ($rec['reason'] ?? '');
        }
    }

    $current_controls = [];
    if (function_exists('ce_load_control_effectiveness') && $internal_id > 0) {
        $loaded = ce_load_control_effectiveness($internal_id);
        $current_controls = $loaded['current'] ?? [];
    }
    if ($current_controls === [] && !empty($scores['controls']['current']) && is_array($scores['controls']['current'])) {
        foreach ($scores['controls']['current'] as $c) {
            $fw = (int) ($c['id'] ?? $c['control_id'] ?? 0);
            if ($fw <= 0) {
                continue;
            }
            $current_controls[] = [
                'control_id' => $fw,
                'effectiveness_likelihood' => (float) ($c['CE_L'] ?? 0),
                'effectiveness_impact' => (float) ($c['CE_I'] ?? 0),
            ];
        }
    }

    $implemented = ce_compliance_implemented_iso_map($current_controls);
    $category = strtolower((string) ($risk_ctx['category'] ?? ''));

    $soa = [];
    foreach (ce_iso_control_library() as $ref => $meta) {
        $applicable = isset($rec_refs[$ref]);
        $justification = $rec_refs[$ref] ?? '';

        if (!$applicable) {
            $maps = (array) ($meta['maps_to_risk_categories'] ?? $meta['categories'] ?? []);
            foreach ($maps as $cat) {
                if ($category !== '' && str_contains($category, strtolower((string) $cat))) {
                    $applicable = true;
                    $justification = 'Mapped from risk category: ' . $category;
                    break;
                }
            }
        }

        if (!$applicable && isset($implemented[$ref])) {
            $applicable = true;
            $justification = 'Control implemented on risk';
        }

        if (!$applicable) {
            continue;
        }

        $is_impl = isset($implemented[$ref]);
        $eff = 0.0;
        if ($is_impl) {
            $eff = min(1.0, ((float) $implemented[$ref]['CE_L'] + (float) $implemented[$ref]['CE_I']) / 2.0);
        } elseif (isset($rec_refs[$ref])) {
            foreach ($recommendations as $rec) {
                if (($rec['control_id'] ?? '') === $ref) {
                    $e = (array) ($rec['expected_effect'] ?? []);
                    $eff = min(1.0, ((float) ($e['CE_L'] ?? 0) + (float) ($e['CE_I'] ?? 0)) / 2.0);
                    break;
                }
            }
        }

        $audit = (array) ($scores['audit'] ?? []);
        if (!$is_impl && isset($audit['CE_current_L'])) {
            $eff = max($eff, min(1.0, ((float) ($audit['CE_current_L'] ?? 0) + (float) ($audit['CE_current_I'] ?? 0)) / 2.0));
        }

        $soa[] = [
            'control_id' => $ref,
            'name' => (string) ($meta['name'] ?? $ref),
            'applicable' => true,
            'implemented' => $is_impl,
            'justification' => $justification !== '' ? $justification : 'Applicable to risk profile',
            'linked_risks' => [$risk_id],
            'effectiveness' => round($eff, 4),
        ];
    }

    usort($soa, static fn ($a, $b) => strcmp((string) $a['control_id'], (string) $b['control_id']));

    return $soa;
}

/**
 * @param array<string, mixed> $scores
 * @return array<int, array<string, mixed>>
 */
function ce_compliance_build_control_gaps(array $scores): array
{
    $soa = (array) ($scores['SoA'] ?? ce_compliance_build_soa($scores));
    $gaps = [];

    foreach ($soa as $row) {
        if (!empty($row['implemented'])) {
            continue;
        }
        $ref = (string) ($row['control_id'] ?? '');
        $meta = ce_iso_control_get($ref);
        $priority = 'medium';
        foreach ((array) ($scores['control_recommendations'] ?? []) as $rec) {
            if (($rec['control_id'] ?? '') === $ref && ($rec['priority'] ?? '') === 'high') {
                $priority = 'high';
            }
        }

        $gaps[] = [
            'control_id' => $ref,
            'name' => (string) ($meta['name'] ?? $row['name'] ?? $ref),
            'gap_type' => 'missing',
            'risk_impact' => $priority,
            'recommendation' => 'Implement ' . strtolower((string) ($meta['name'] ?? $ref)),
        ];
    }

    return $gaps;
}

/**
 * Evidence list with required types from ISO library.
 *
 * @return array<int, array<string, mixed>>
 */
function ce_compliance_build_evidence_payload(int $internal_id, array $soa): array
{
    $stored = ce_evidence_load_for_risk($internal_id);
    $by_ref = [];
    foreach ($stored as $e) {
        $ref = (string) ($e['control_id'] ?? $e['iso_control_ref'] ?? '');
        if ($ref !== '') {
            $by_ref[$ref][] = $e;
        }
    }

    $out = [];
    foreach ($soa as $row) {
        if (empty($row['applicable'])) {
            continue;
        }
        $ref = (string) ($row['control_id'] ?? '');
        $meta = ce_iso_control_get($ref);
        $required = (array) ($meta['evidence_required'] ?? ['document']);

        if (isset($by_ref[$ref])) {
            foreach ($by_ref[$ref] as $e) {
                $out[] = $e;
            }
            continue;
        }

        foreach ($required as $type) {
            $out[] = [
                'control_id' => $ref,
                'evidence_type' => (string) $type,
                'last_updated' => null,
                'status' => 'missing',
            ];
        }
    }

    return $out;
}

/**
 * Audit readiness: coverage 40% + effectiveness 30% + evidence 30%.
 *
 * @param array<int, array<string, mixed>> $soa
 * @param array<int, array<string, mixed>> $evidence
 * @return array{score: int, level: string, gaps: int, breakdown: array<string, float>}
 */
function ce_compliance_calculate_audit_readiness(array $soa, array $evidence): array
{
    $applicable = count($soa);
    if ($applicable === 0) {
        return [
            'score' => 0,
            'level' => 'not_ready',
            'gaps' => 0,
            'breakdown' => ['coverage' => 0.0, 'effectiveness' => 0.0, 'evidence' => 0.0],
        ];
    }

    $implemented = 0;
    $eff_sum = 0.0;
    foreach ($soa as $row) {
        if (!empty($row['implemented'])) {
            $implemented++;
            $eff_sum += (float) ($row['effectiveness'] ?? 0);
        }
    }

    $coverage = $implemented / $applicable;
    $effectiveness = $implemented > 0 ? ($eff_sum / $implemented) : 0.0;

    $ev_applicable = count($evidence) > 0 ? count($evidence) : $applicable;
    $ev_valid = 0;
    foreach ($evidence as $e) {
        if (($e['status'] ?? '') === 'valid') {
            $ev_valid++;
        }
    }
    if (count($evidence) === 0) {
        $evidence_score = 0.0;
    } else {
        $evidence_score = $ev_valid / max(1, $ev_applicable);
    }

    $raw = 0.40 * $coverage + 0.30 * $effectiveness + 0.30 * $evidence_score;
    $score = (int) round($raw * 100);
    $gaps = count(array_filter($soa, static fn ($r) => empty($r['implemented'])));

    $level = 'not_ready';
    if ($score >= 80) {
        $level = 'ready';
    } elseif ($score >= 60) {
        $level = 'partial';
    } elseif ($score >= 40) {
        $level = 'developing';
    }

    return [
        'score' => $score,
        'level' => $level,
        'gaps' => $gaps,
        'breakdown' => [
            'coverage' => round($coverage, 4),
            'effectiveness' => round($effectiveness, 4),
            'evidence' => round($evidence_score, 4),
        ],
    ];
}

/**
 * Continuous compliance monitoring alerts.
 *
 * @param array<string, mixed> $scores
 * @return array<int, array<string, mixed>>
 */
function ce_compliance_build_alerts(array $scores, array $evidence, array $gaps): array
{
    $alerts = [];

    foreach ($evidence as $e) {
        $status = (string) ($e['status'] ?? '');
        $ref = (string) ($e['control_id'] ?? '');
        if ($status === 'expired') {
            $alerts[] = [
                'type' => 'expired_evidence',
                'control_id' => $ref,
                'severity' => 'medium',
                'message' => 'Evidence expired for ' . $ref,
            ];
        } elseif ($status === 'missing') {
            $alerts[] = [
                'type' => 'missing_evidence',
                'control_id' => $ref,
                'severity' => 'high',
                'message' => 'Required evidence missing for ' . $ref,
            ];
        }
    }

    foreach ($gaps as $g) {
        if (($g['risk_impact'] ?? '') === 'high') {
            $alerts[] = [
                'type' => 'missing_control',
                'control_id' => (string) ($g['control_id'] ?? ''),
                'severity' => 'high',
                'message' => (string) ($g['recommendation'] ?? 'Missing control'),
            ];
        }
    }

    $trend = (array) ($scores['trend'] ?? []);
    if (($trend['direction'] ?? '') === 'increasing') {
        $alerts[] = [
            'type' => 'risk_trend_increasing',
            'control_id' => null,
            'severity' => 'medium',
            'message' => 'Risk score trend is increasing',
        ];
    }

    $implemented_refs = array_filter((array) ($scores['SoA'] ?? []), static fn ($r) => !empty($r['implemented']));
    foreach ($implemented_refs as $row) {
        $ref = (string) ($row['control_id'] ?? '');
        $has_ev = false;
        foreach ($evidence as $e) {
            if (($e['control_id'] ?? '') === $ref && ($e['status'] ?? '') === 'valid') {
                $has_ev = true;
                break;
            }
        }
        if (!$has_ev) {
            $alerts[] = [
                'type' => 'control_without_evidence',
                'control_id' => $ref,
                'severity' => 'medium',
                'message' => 'Control implemented but no valid evidence on file',
            ];
        }
    }

    return $alerts;
}

/**
 * @param array<string, mixed> $scores
 * @return array<string, mixed>
 */
function ce_compliance_build_audit_advice(array $scores, array $audit_readiness, array $gaps, array $alerts): array
{
    $score = (int) ($audit_readiness['score'] ?? 0);
    $gap_count = count($gaps);
    $missing_ev = count(array_filter($alerts, static fn ($a) => str_contains((string) ($a['type'] ?? ''), 'evidence')));

    if ($score >= 80 && $gap_count === 0) {
        $summary = 'System is audit-ready with strong control coverage and evidence';
    } elseif ($missing_ev > 0) {
        $summary = 'System is mostly compliant but lacks evidence for ' . $missing_ev . ' control(s)';
    } elseif ($gap_count > 0) {
        $summary = 'Compliance gaps remain: ' . $gap_count . ' control(s) not fully implemented';
    } else {
        $summary = 'Compliance posture is developing; continue control and evidence improvements';
    }

    $actions = [];
    foreach (array_slice($gaps, 0, 3) as $g) {
        $actions[] = (string) ($g['recommendation'] ?? 'Address missing control');
    }
    if ($missing_ev > 0) {
        $actions[] = 'Upload monitoring logs and required evidence artifacts';
    }
    $actions[] = 'Review control effectiveness and CE trends';
    if (($scores['trend']['direction'] ?? '') === 'increasing') {
        $actions[] = 'Investigate increasing risk trend and strengthen controls';
    }

    return [
        'summary' => $summary,
        'actions' => array_values(array_unique($actions)),
    ];
}

/**
 * P5 enrichment (after P4; preserves all prior keys).
 *
 * @param array<string, mixed> $scores
 * @param array<string, mixed> $context
 * @return array<string, mixed>
 */
function ce_compliance_enrich_scores(array $scores, array $context = []): array
{
    if (!function_exists('ce_assistant_load_risk_context')) {
        require_once __DIR__ . '/ce_risk_assistant.php';
    }

    $internal_id = (int) ($scores['internal_id'] ?? 0);
    $risk_ctx = ce_assistant_load_risk_context($internal_id);

    $scores['SoA'] = ce_compliance_build_soa($scores, $risk_ctx);
    $scores['control_gaps'] = ce_compliance_build_control_gaps($scores);
    $scores['evidence'] = ce_compliance_build_evidence_payload($internal_id, $scores['SoA']);

    $audit_readiness = ce_compliance_calculate_audit_readiness($scores['SoA'], $scores['evidence']);
    $scores['audit_readiness'] = $audit_readiness;
    $scores['compliance_alerts'] = ce_compliance_build_alerts($scores, $scores['evidence'], $scores['control_gaps']);
    $scores['audit_advice'] = ce_compliance_build_audit_advice(
        $scores,
        $audit_readiness,
        $scores['control_gaps'],
        $scores['compliance_alerts']
    );

    $scores['compliance'] = [
        'SoA' => $scores['SoA'],
        'control_gaps' => $scores['control_gaps'],
        'evidence' => $scores['evidence'],
        'audit' => $audit_readiness,
        'compliance_alerts' => $scores['compliance_alerts'],
        'audit_advice' => $scores['audit_advice'],
    ];

    if (!function_exists('ce_risk_scores_to_api')) {
        require_once __DIR__ . '/ce_target_policy.php';
    }
    $scores['api'] = ce_risk_scores_to_api($scores);

    return $scores;
}

/**
 * Portfolio compliance summary (optional endpoint).
 *
 * @return array<string, mixed>
 */
function ce_compliance_portfolio_summary(?int $risk_limit = 20): array
{
    if (!function_exists('db_open') || !function_exists('get_risk_scores')) {
        return ['risks' => [], 'average_audit_score' => 0];
    }

    $db = db_open();
    $stmt = $db->query('SELECT id FROM risks ORDER BY id DESC LIMIT ' . (int) max(1, min(100, $risk_limit)));
    $ids = $stmt ? $stmt->fetchAll(PDO::FETCH_COLUMN) : [];
    db_close($db);

    $items = [];
    $sum = 0;
    foreach ($ids as $internal) {
        $display = get_display_risk_id((int) $internal);
        $scores = get_risk_scores($display);
        if ($scores === false) {
            continue;
        }
        $ar = (array) ($scores['audit_readiness'] ?? []);
        $sum += (int) ($ar['score'] ?? 0);
        $items[] = [
            'risk_id' => $display,
            'audit_score' => (int) ($ar['score'] ?? 0),
            'gaps' => (int) ($ar['gaps'] ?? 0),
        ];
    }

    return [
        'risks' => $items,
        'average_audit_score' => count($items) > 0 ? (int) round($sum / count($items)) : 0,
    ];
}
