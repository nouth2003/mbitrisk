<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

require_once __DIR__ . '/ce_optimizer_core.php';

/**
 * Phase 3.1 — Control Interaction Model.
 *
 * Pairwise overlap / synergy via engine recompute. All authoritative ΔR values
 * come from ce_optimizer_score_controls(); interaction adjustments are used for
 * ranking, explanation, and QKP — final portfolios are always recompute-verified.
 */

const CE_OPT_INTERACTION_EPS = 0.05;
const CE_OPT_INTERACTION_PAIRWISE_MAX = 50;
const CE_OPT_INTERACTION_TOP_K_DEFAULT = 20;

/**
 * Canonical control row from a candidate payload.
 *
 * @param array<string, mixed> $candidate
 * @return array<string, mixed>
 */
function ce_opt_interaction_candidate_row(array $candidate): array
{
    if (!function_exists('ce_optimization_candidate_to_row')) {
        require_once dirname(__DIR__, 2) . '/includes/ce_optimization.php';
    }

    return ce_optimization_candidate_to_row($candidate);
}

/**
 * Merge base set with one control row.
 *
 * @param array<int, array<string, mixed>> $base
 * @return array<int, array<string, mixed>>
 */
function ce_opt_interaction_merge_one(array $base, array $row): array
{
    if (!function_exists('ce_optimization_merge_control_sets')) {
        require_once dirname(__DIR__, 2) . '/includes/ce_optimization.php';
    }

    return ce_optimization_merge_control_sets($base, [$row]);
}

/**
 * Marginal gain of adding candidate i to set S.
 * ΔR(i | S) = R(S) − R(S ∪ {i})  (positive = risk reduction).
 *
 * @param array<string, mixed> $ctx
 * @param array<int, array<string, mixed>> $base_rows
 * @param array<string, mixed> $candidate
 */
function ce_opt_interaction_marginal_add(array $ctx, array $base_rows, array $candidate): float
{
    $classic_l = (int) $ctx['classic_l'];
    $classic_i = (int) $ctx['classic_i'];
    $row = ce_opt_interaction_candidate_row($candidate);
    $r_base = ce_optimizer_score_controls($classic_l, $classic_i, $base_rows);
    $merged = ce_opt_interaction_merge_one($base_rows, $row);
    $r_with = ce_optimizer_score_controls($classic_l, $classic_i, $merged);

    return round($r_base - $r_with, 6);
}

/**
 * Pairwise interaction I(i,j) relative to base set S₀.
 *
 * I(i,j) = ΔR(i | S₀∪{j}) − ΔR(i | S₀)
 *        = R(S₀∪{j}) − R(S₀∪{i,j}) − (R(S₀) − R(S₀∪{i}))
 *
 * @param array<string, mixed> $ctx
 * @param array<string, mixed> $candidate_i
 * @param array<string, mixed> $candidate_j
 * @param array<int, array<string, mixed>> $base_rows S₀ (typically current portfolio)
 * @return array{interaction: float, interaction_norm: float, delta_i_alone: float, delta_j_alone: float, type: string}
 */
function ce_opt_interaction_pairwise(
    array $ctx,
    array $candidate_i,
    array $candidate_j,
    array $base_rows = []
): array {
    $delta_i_alone = ce_opt_interaction_marginal_add($ctx, $base_rows, $candidate_i);
    $row_j = ce_opt_interaction_candidate_row($candidate_j);
    $base_with_j = ce_opt_interaction_merge_one($base_rows, $row_j);
    $delta_i_given_j = ce_opt_interaction_marginal_add($ctx, $base_with_j, $candidate_i);

    $interaction = round($delta_i_given_j - $delta_i_alone, 6);
    $delta_j_alone = ce_opt_interaction_marginal_add($ctx, $base_rows, $candidate_j);
    $denom = max(abs($delta_i_alone), abs($delta_j_alone), CE_OPTIMIZER_EPS);
    $interaction_norm = round($interaction / $denom, 6);

    $type = 'independent';
    if ($interaction < -CE_OPT_INTERACTION_EPS) {
        $type = 'overlap';
    } elseif ($interaction > CE_OPT_INTERACTION_EPS) {
        $type = 'synergy';
    }

    return [
        'interaction' => $interaction,
        'interaction_norm' => $interaction_norm,
        'delta_i_alone' => $delta_i_alone,
        'delta_j_alone' => $delta_j_alone,
        'type' => $type,
    ];
}

/**
 * Ordered pair key (min,max) for symmetric storage.
 *
 * @return array{0: int, 1: int}
 */
function ce_opt_interaction_pair_ids(int $a, int $b): array
{
    return $a < $b ? [$a, $b] : [$b, $a];
}

/**
 * Load cached interactions for a risk from DB.
 *
 * @return array<string, array{interaction: float, interaction_norm: float, type: string}>
 */
function ce_opt_interaction_load_cache(int $risk_id): array
{
    if (!function_exists('field_exists_in_table')) {
        require_once dirname(__DIR__, 2) . '/includes/functions.php';
    }
    if (!field_exists_in_table('risk_id', 'control_interactions')) {
        return [];
    }

    $db = db_open();
    $stmt = $db->prepare(
        'SELECT control_id_a, control_id_b, interaction_score, interaction_norm, interaction_type
         FROM control_interactions WHERE risk_id = :rid'
    );
    $stmt->bindValue(':rid', $risk_id, PDO::PARAM_INT);
    $stmt->execute();
    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $key = (int) $row['control_id_a'] . ':' . (int) $row['control_id_b'];
        $out[$key] = [
            'interaction' => (float) $row['interaction_score'],
            'interaction_norm' => (float) ($row['interaction_norm'] ?? 0),
            'type' => (string) ($row['interaction_type'] ?? 'independent'),
        ];
    }
    db_close($db);

    return $out;
}

/**
 * Persist sparse interaction (|I| > ε).
 */
function ce_opt_interaction_store(
    int $risk_id,
    int $id_a,
    int $id_b,
    float $score,
    float $norm,
    string $type
): void {
    if (abs($score) <= CE_OPT_INTERACTION_EPS) {
        return;
    }
    if (!function_exists('field_exists_in_table')) {
        require_once dirname(__DIR__, 2) . '/includes/functions.php';
    }
    if (!field_exists_in_table('risk_id', 'control_interactions')) {
        return;
    }

    [$id_a, $id_b] = ce_opt_interaction_pair_ids($id_a, $id_b);
    $db = db_open();
    $stmt = $db->prepare(
        'INSERT INTO control_interactions
            (risk_id, control_id_a, control_id_b, interaction_score, interaction_norm, interaction_type, computed_at)
         VALUES (:rid, :a, :b, :score, :norm, :type, NOW())
         ON DUPLICATE KEY UPDATE
            interaction_score = VALUES(interaction_score),
            interaction_norm = VALUES(interaction_norm),
            interaction_type = VALUES(interaction_type),
            computed_at = NOW()'
    );
    $stmt->bindValue(':rid', $risk_id, PDO::PARAM_INT);
    $stmt->bindValue(':a', $id_a, PDO::PARAM_INT);
    $stmt->bindValue(':b', $id_b, PDO::PARAM_INT);
    $stmt->bindValue(':score', $score);
    $stmt->bindValue(':norm', $norm);
    $stmt->bindValue(':type', $type);
    $stmt->execute();
    db_close($db);
}

/**
 * Get I(i,j) from cache or compute lazily.
 *
 * @param array<string, array<string, mixed>> $lazy_cache in-memory by-ref cache
 */
function ce_opt_interaction_get(
    array $ctx,
    array $candidate_i,
    array $candidate_j,
    array $base_rows,
    array &$lazy_cache,
    bool $persist = false
): array {
    $idi = (int) ($candidate_i['control_id'] ?? 0);
    $idj = (int) ($candidate_j['control_id'] ?? 0);
    [$a, $b] = ce_opt_interaction_pair_ids($idi, $idj);
    $key = $a . ':' . $b;

    if (isset($lazy_cache[$key])) {
        return $lazy_cache[$key];
    }

    $risk_id = (int) ($ctx['risk_id'] ?? 0);
    $db_cache = $risk_id > 0 ? ce_opt_interaction_load_cache($risk_id) : [];
    if (isset($db_cache[$key])) {
        $lazy_cache[$key] = $db_cache[$key];

        return $lazy_cache[$key];
    }

    $computed = ce_opt_interaction_pairwise($ctx, $candidate_i, $candidate_j, $base_rows);
    $lazy_cache[$key] = [
        'interaction' => $computed['interaction'],
        'interaction_norm' => $computed['interaction_norm'],
        'type' => $computed['type'],
    ];

    if ($persist && $risk_id > 0) {
        ce_opt_interaction_store(
            $risk_id,
            $a,
            $b,
            $computed['interaction'],
            $computed['interaction_norm'],
            $computed['type']
        );
    }

    return $lazy_cache[$key];
}

/**
 * Adjusted marginal gain: ΔR_adj(i|S) = ΔR(i|S₀) + Σ_{j∈S} I(i,j).
 * Clamped ≥ 0. Used for ranking; engine recompute validates final picks.
 *
 * @param int[] $selected_ids
 * @param array<int, array<string, mixed>> $candidate_map
 * @param array<string, array<string, mixed>> $interaction_cache
 */
function ce_opt_interaction_adjusted_marginal(
    array $ctx,
    array $base_rows,
    array $candidate,
    array $selected_ids,
    array $candidate_map,
    array &$interaction_cache
): array {
    $delta_base = ce_opt_interaction_marginal_add($ctx, $base_rows, $candidate);
    $adjustment = 0.0;
    $overlap_with = [];
    $synergy_with = [];

    foreach ($selected_ids as $jid) {
        if (!isset($candidate_map[$jid])) {
            continue;
        }
        $pair = ce_opt_interaction_get(
            $ctx,
            $candidate,
            $candidate_map[$jid],
            $base_rows,
            $interaction_cache,
            false
        );
        $adjustment += (float) ($pair['interaction'] ?? 0);
        if (($pair['type'] ?? '') === 'overlap') {
            $overlap_with[] = $jid;
        } elseif (($pair['type'] ?? '') === 'synergy') {
            $synergy_with[] = $jid;
        }
    }

    $delta_adj = max(0.0, round($delta_base + $adjustment, 6));
    $cost = ce_optimizer_resolve_cost($candidate);

    return [
        'delta_r' => $delta_adj,
        'delta_r_base' => $delta_base,
        'interaction_adjustment' => round($adjustment, 6),
        'roi' => ce_opt_math_roi($delta_adj, $cost),
        'overlap_with' => $overlap_with,
        'synergy_with' => $synergy_with,
    ];
}

/**
 * Precompute pairwise matrix for top-K controls by standalone ΔR.
 *
 * @param array<int, array<string, mixed>> $candidates keyed by control_id
 * @return array<string, mixed>
 */
function ce_opt_interaction_precompute_matrix(
    array $ctx,
    array $candidates,
    int $top_k = CE_OPT_INTERACTION_TOP_K_DEFAULT,
    bool $persist = true
): array {
    $base_rows = (array) ($ctx['control_rows'] ?? []);
    $risk_id = (int) ($ctx['risk_id'] ?? 0);

    $ranked = [];
    foreach ($candidates as $cid => $candidate) {
        $ranked[] = [
            'control_id' => (int) $cid,
            'candidate' => $candidate,
            'delta' => ce_opt_interaction_marginal_add($ctx, $base_rows, $candidate),
        ];
    }
    usort($ranked, static fn ($a, $b) => ($b['delta'] ?? 0) <=> ($a['delta'] ?? 0));
    $ranked = array_slice($ranked, 0, min($top_k, CE_OPT_INTERACTION_PAIRWISE_MAX));

    $lazy_cache = [];
    $pairs = [];
    $n = count($ranked);
    for ($i = 0; $i < $n; $i++) {
        for ($j = $i + 1; $j < $n; $j++) {
            $ci = $ranked[$i]['candidate'];
            $cj = $ranked[$j]['candidate'];
            $pair = ce_opt_interaction_pairwise($ctx, $ci, $cj, $base_rows);
            $ida = (int) $ranked[$i]['control_id'];
            $idb = (int) $ranked[$j]['control_id'];
            if ($persist && $risk_id > 0) {
                ce_opt_interaction_store(
                    $risk_id,
                    $ida,
                    $idb,
                    $pair['interaction'],
                    $pair['interaction_norm'],
                    $pair['type']
                );
            }
            $pairs[] = [
                'control_id_a' => $ida,
                'control_id_b' => $idb,
                'interaction' => $pair['interaction'],
                'interaction_norm' => $pair['interaction_norm'],
                'type' => $pair['type'],
            ];
        }
    }

    return [
        'risk_id' => $risk_id,
        'controls_considered' => $n,
        'pairs_computed' => count($pairs),
        'pairs' => $pairs,
    ];
}

/**
 * Interaction flags for one control vs current portfolio.
 *
 * @param array<string, mixed> $ctx
 * @param array<string, mixed> $control enriched control from ctx
 * @return array<int, array<string, mixed>>
 */
function ce_opt_interaction_flags_for_control(array $ctx, array $control): array
{
    $flags = [];
    $cache = [];
    $base = (array) ($ctx['control_rows'] ?? []);
    $cid = (int) ($control['control_id'] ?? 0);
    $candidate = array_merge(['control_id' => $cid], (array) ($control['row'] ?? $control));

    foreach ((array) $ctx['controls'] as $other) {
        $oid = (int) ($other['control_id'] ?? 0);
        if ($oid <= 0 || $oid === $cid) {
            continue;
        }
        $other_cand = array_merge(['control_id' => $oid], (array) ($other['row'] ?? $other));
        $pair = ce_opt_interaction_pairwise($ctx, $candidate, $other_cand, ce_optimizer_controls_without($base, $cid));
        if (abs($pair['interaction']) <= CE_OPT_INTERACTION_EPS) {
            continue;
        }
        $flags[] = [
            'control_id' => $oid,
            'name' => (string) ($other['name'] ?? ''),
            'type' => $pair['type'],
            'interaction' => $pair['interaction'],
            'interaction_norm' => $pair['interaction_norm'],
        ];
    }

    return $flags;
}
