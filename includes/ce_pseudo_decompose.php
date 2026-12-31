<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

/**
 * Phase 2B — AI-assisted pseudo control decomposition.
 *
 * Replaces each migrated risk's single pseudo control (DE=0, derived OCE)
 * with N real, business-meaningful controls whose combined CE exactly
 * preserves the original snap-validated L/I reduction.
 *
 * Mathematical core:
 *   CE_total = 1 − Π(1 − CE_i)           (product formula, per axis)
 *
 * Distribution (log-proportional, weight-based):
 *   CE_i = 1 − (1 − CE_pseudo)^(w_i / Σw)
 *   → Π(1 − CE_i) = (1 − CE_pseudo)^(Σw/Σw) = 1 − CE_pseudo   ✓ exact
 *
 * DE/OCE split per control:
 *   CE_i = 1 − (1 − DE_i)(1 − OCE_i)
 *   → OCE_i = 1 − (1 − CE_i)/(1 − DE_i),   with DE_i ≤ CE_i
 */

require_once realpath(__DIR__ . '/ce_control_taxonomy.php');
require_once realpath(__DIR__ . '/ce_layered_3d_matrix.php');
require_once realpath(__DIR__ . '/ce_risk_scoring.php');

const CE_DECOMPOSE_PSEUDO_NUMBER  = 'MIGRATED-AUTO-001';
const CE_DECOMPOSE_EPS            = 1e-9;
const CE_DECOMPOSE_MAX_CONTROLS   = 8;

// ---------------------------------------------------------------------------
// Public API
// ---------------------------------------------------------------------------

/**
 * Default options for a decomposition run.
 *
 * @return array<string, mixed>
 */
function ce_decompose_default_options(): array
{
    return [
        'dry_run'       => false,
        'batch_size'    => 100,
        'limit'         => 0,
        'offset'        => 0,
        'risk_id'       => 0,       // if > 0, process only this single risk
        'min_oce'       => 0.01,    // skip risks with both OCE_L and OCE_I below this
        'log'           => static function (string $line): void {
            if (php_sapi_name() === 'cli') {
                fwrite(STDOUT, $line . PHP_EOL);
            }
        },
    ];
}

/**
 * Run a full decomposition batch.
 *
 * @param array<string, mixed> $options
 * @return array<string, mixed>  stats + failed_ids
 */
function ce_decompose_run(array $options = []): array
{
    $opts = array_merge(ce_decompose_default_options(), $options);
    $log  = $opts['log'];

    $pseudo_id = ce_decompose_get_pseudo_control_id();
    if ($pseudo_id <= 0) {
        return ['ok' => false, 'error' => 'pseudo_control_not_found'];
    }
    $log('[DECOMPOSE] pseudo_control_id=' . $pseudo_id);

    $risks = ce_decompose_fetch_risks($pseudo_id, $opts);
    $log('[DECOMPOSE] eligible risks=' . count($risks));

    $stats = [
        'total'        => count($risks),
        'decomposed'   => 0,
        'skipped'      => 0,
        'failed'       => 0,
        'dry_run'      => 0,
        'failed_ids'   => [],
    ];

    $batch = [];
    foreach ($risks as $risk) {
        $result = ce_decompose_process_one($risk, $pseudo_id, $opts);
        $batch[] = $result;

        switch ($result['status']) {
            case 'decomposed': $stats['decomposed']++; break;
            case 'dry_run':    $stats['dry_run']++;    break;
            case 'skipped':    $stats['skipped']++;    break;
            default:
                $stats['failed']++;
                $stats['failed_ids'][] = $risk['risk_id'];
                $log('[FAIL] risk=' . $risk['risk_id'] . ' ' . ($result['error'] ?? $result['status']));
        }

        if (count($batch) >= (int) $opts['batch_size']) {
            $log('[batch] processed ' . count($batch) . ' risks');
            $batch = [];
        }
    }

    return ['ok' => $stats['failed'] === 0, 'pseudo_control_id' => $pseudo_id, 'stats' => $stats];
}

/**
 * Audit all decomposed risks for CE drift.
 *
 * @return list<array{risk_id:int, error:string}>
 */
function ce_decompose_audit(int $limit = 0): array
{
    $pseudo_id = ce_decompose_get_pseudo_control_id();
    $db  = db_open();

    // Risks that NO LONGER have the pseudo control (fully decomposed)
    $sql = 'SELECT rs.id AS risk_id,
                   rs.current_likelihood AS lc,
                   rs.current_impact AS ic,
                   rs.current_risk AS expected_score
            FROM risk_scoring rs
            WHERE rs.ce_migrated = 1
            AND NOT EXISTS (
                SELECT 1 FROM risk_control_effectiveness rce2
                WHERE rce2.risk_id = rs.id AND rce2.control_id = :pid AND rce2.status = \'current\'
            )
            ORDER BY rs.id ASC';
    if ($limit > 0) {
        $sql .= ' LIMIT ' . $limit;
    }
    $stmt = $db->prepare($sql);
    $stmt->bindValue(':pid', $pseudo_id, PDO::PARAM_INT);
    $stmt->execute();
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    db_close($db);

    $failed = [];
    foreach ($rows as $row) {
        $rid   = (int) $row['risk_id'];
        $check = ce_decompose_validate_scores($rid, (int) $row['lc'], (int) $row['ic'], (float) $row['expected_score']);
        if (!$check['ok']) {
            $failed[] = ['risk_id' => $rid, 'error' => $check['message']];
        }
    }

    return $failed;
}

// ---------------------------------------------------------------------------
// Core decomposition
// ---------------------------------------------------------------------------

/**
 * Process a single risk: generate control plan, optionally write to DB.
 *
 * @param array<string, mixed>  $risk   Row from ce_decompose_fetch_risks()
 * @param array<string, mixed>  $opts
 * @return array<string, mixed>
 */
function ce_decompose_process_one(array $risk, int $pseudo_id, array $opts): array
{
    $rid     = (int) $risk['risk_id'];
    $oce_l   = (float) $risk['oce_l'];
    $oce_i   = (float) $risk['oce_i'];
    $min_oce = (float) $opts['min_oce'];

    // Skip risks with negligible reduction on both axes
    if ($oce_l < $min_oce && $oce_i < $min_oce) {
        return ['status' => 'skipped', 'risk_id' => $rid, 'reason' => 'oce_below_threshold'];
    }

    $n_controls = ce_taxonomy_control_count($oce_l, $oce_i);
    if ($n_controls === 0) {
        return ['status' => 'skipped', 'risk_id' => $rid, 'reason' => 'no_reduction'];
    }

    $l0 = (int) $risk['l0'];
    $i0 = (int) $risk['i0'];
    $lc = (int) $risk['lc'];
    $ic = (int) $risk['ic'];

    // Select control templates
    $cat_value = (int) ($risk['category'] ?? 0);
    $subject   = (string) ($risk['subject'] ?? '');
    $templates = ce_taxonomy_select($cat_value, $subject, $n_controls);

    if (empty($templates)) {
        return ['status' => 'error', 'risk_id' => $rid, 'error' => 'no_templates_found'];
    }

    // Distribute CE across controls (pass L0/I0 for snap-boundary nudge)
    $plan = ce_decompose_build_plan($oce_l, $oce_i, $templates, $l0, $i0);

    // Snap validation (must reproduce original Lc/Ic)

    $validation = ce_decompose_validate_plan($plan, $l0, $i0, $lc, $ic);
    if (!$validation['ok']) {
        return [
            'status'  => 'error',
            'risk_id' => $rid,
            'error'   => 'plan_snap_mismatch: ' . $validation['message'],
            'plan'    => $plan,
        ];
    }

    if ($opts['dry_run']) {
        return [
            'status'  => 'dry_run',
            'risk_id' => $rid,
            'l0' => $l0, 'lc' => $lc, 'i0' => $i0, 'ic' => $ic,
            'oce_l' => $oce_l, 'oce_i' => $oce_i,
            'n_controls' => count($plan['controls']),
            'controls'  => $plan['controls'],
            'validation' => $validation,
        ];
    }

    // Apply to DB
    return ce_decompose_apply($rid, $pseudo_id, $plan, $opts, $lc, $ic, (float) $risk['expected_score']);
}

/**
 * Nudge an OCE value slightly away from a snap-grid boundary.
 *
 * The snap function ce_snap_to_level() uses half-integer thresholds:
 *   [0, 1.5) → 1,  [1.5, 2.5) → 2,  [2.5, 3.5) → 3,  [3.5, 4.5) → 4,  [4.5, 5] → 5
 *
 * When L_cont = L0 × (1 − OCE) lands within ±0.05 of a threshold, DE/OCE rounding
 * can nudge it across the boundary and change the snap result.  We move L_cont to
 * be 0.02 above the threshold (nudge oce down slightly), preserving the snap value.
 */
function ce_decompose_nudge_from_boundary(int $l0, float $oce): float
{
    if ($l0 <= 0 || $oce <= 0.0 || $oce >= 1.0) {
        return $oce;
    }

    $l_cont     = (float) $l0 * (1.0 - $oce);
    $thresholds = [1.5, 2.5, 3.5, 4.5];
    $margin     = 0.05; // detection window around each threshold
    $safe_gap   = 0.02; // how far above the threshold to push l_cont

    foreach ($thresholds as $thresh) {
        $dist = $l_cont - $thresh;
        // l_cont is within [thresh - margin, thresh + margin]: nudge to thresh + safe_gap
        if ($dist >= -$margin && $dist < $margin) {
            $safe_l_cont = $thresh + $safe_gap;
            $new_oce     = 1.0 - $safe_l_cont / (float) $l0;
            if ($new_oce >= 0.0 && $new_oce <= 1.0) {
                return round($new_oce, 6);
            }
        }
    }

    return $oce;
}

/**
 * Build a decomposition plan: distribute CE proportionally and split into DE/OCE.
 *
 * @param list<array<string, mixed>> $templates
 * @return array{controls: list<array<string, mixed>>, ce_total_l: float, ce_total_i: float}
 */
function ce_decompose_build_plan(float $oce_l, float $oce_i, array $templates, int $l0 = 0, int $i0 = 0): array
{
    // Nudge OCE away from snap boundaries to absorb DE/OCE rounding drift.
    if ($l0 > 0) {
        $oce_l = ce_decompose_nudge_from_boundary($l0, $oce_l);
    }
    if ($i0 > 0) {
        $oce_i = ce_decompose_nudge_from_boundary($i0, $oce_i);
    }

    $n = count($templates);
    if ($n === 0) {
        return ['controls' => [], 'ce_total_l' => 0.0, 'ce_total_i' => 0.0];
    }

    $weights    = array_column($templates, 'weight');
    $weight_sum = (float) array_sum($weights);
    if ($weight_sum < CE_DECOMPOSE_EPS) {
        $weights    = array_fill(0, $n, 1.0);
        $weight_sum = (float) $n;
    }

    // Log-proportional distribution preserves product exactly:
    //   CE_i = 1 - (1 - CE_pseudo)^(w_i / sum_w)
    $product_l = 1.0 - $oce_l;
    $product_i = 1.0 - $oce_i;

    $controls   = [];
    $running_pl = 1.0;
    $running_pi = 1.0;

    foreach ($templates as $idx => $tmpl) {
        $w      = (float) $weights[$idx];
        $is_last = ($idx === $n - 1);

        if ($is_last) {
            // Assign the exact remainder so Π(1-CE_i) = product_target exactly.
            // running_pl holds Π(1-CE_actual_i) for controls 0..n-2 (accumulated product so far).
            // ce_last = 1 - (product_target / running_accumulated)
            $ce_l = 1.0 - ($running_pl > CE_DECOMPOSE_EPS ? ($product_l / $running_pl) : 0.0);
            $ce_i = 1.0 - ($running_pi > CE_DECOMPOSE_EPS ? ($product_i / $running_pi) : 0.0);
        } else {
            $exponent = $w / $weight_sum;
            $ce_l     = 1.0 - pow(max(0.0, $product_l), $exponent);
            $ce_i     = 1.0 - pow(max(0.0, $product_i), $exponent);
        }

        $ce_l = max(0.0, min(1.0, $ce_l));
        $ce_i = max(0.0, min(1.0, $ce_i));

        $de_profile = $tmpl['de_profile'];
        $de_l_raw   = ce_decompose_pick_de($de_profile, $ce_l, $idx, $n);
        $de_i_raw   = ce_decompose_pick_de($de_profile, $ce_i, $idx, $n);

        $oce_l_ctrl = ce_decompose_compute_oce($ce_l, $de_l_raw);
        $oce_i_ctrl = ce_decompose_compute_oce($ce_i, $de_i_raw);

        // Recompute actual CE from rounded DE/OCE to detect precision loss
        $ce_l_actual = ce_decompose_ce_from_de_oce($de_l_raw, $oce_l_ctrl);
        $ce_i_actual = ce_decompose_ce_from_de_oce($de_i_raw, $oce_i_ctrl);

        $running_pl *= (1.0 - $ce_l_actual);
        $running_pi *= (1.0 - $ce_i_actual);

        $controls[] = [
            'name'         => $tmpl['name'],
            'description'  => $tmpl['description'],
            'class_id'     => (int) $tmpl['class_id'],
            'phase_id'     => (int) $tmpl['phase_id'],
            'control_type' => $tmpl['control_type'],
            'de_l'         => round($de_l_raw, 4),
            'de_i'         => round($de_i_raw, 4),
            'oce_l'        => round($oce_l_ctrl, 4),
            'oce_i'        => round($oce_i_ctrl, 4),
            'ce_l'         => round($ce_l_actual, 4),
            'ce_i'         => round($ce_i_actual, 4),
            'weight'       => $w,
        ];
    }

    $ce_total_l = 1.0 - array_product(array_map(static fn ($c) => 1.0 - $c['ce_l'], $controls));
    $ce_total_i = 1.0 - array_product(array_map(static fn ($c) => 1.0 - $c['ce_i'], $controls));

    return [
        'controls'   => $controls,
        'ce_total_l' => round($ce_total_l, 6),
        'ce_total_i' => round($ce_total_i, 6),
    ];
}

/**
 * Select a DE value from the profile, varying slightly per control position
 * to create realistic (non-identical) DE assignments.
 */
function ce_decompose_pick_de(array $profile, float $ce_target, int $idx, int $total): float
{
    $center = (float) $profile['center'];
    $lo     = (float) $profile['lo'];
    $hi     = (float) $profile['hi'];

    // Vary DE within [lo, hi] based on position (first control → higher DE)
    $t  = $total > 1 ? $idx / ($total - 1) : 0.5;
    $de = $hi - $t * ($hi - $lo);   // first control gets hi, last gets lo

    // DE must be ≤ CE_target (otherwise OCE would go negative)
    $de = min($de, $ce_target - CE_DECOMPOSE_EPS);
    $de = max(0.0, $de);

    return round($de, 4);
}

/**
 * Compute OCE given a fixed DE and a target CE.
 * CE = 1 - (1-DE)(1-OCE)  →  OCE = 1 - (1-CE)/(1-DE)
 */
function ce_decompose_compute_oce(float $ce, float $de): float
{
    if ($de >= 1.0 - CE_DECOMPOSE_EPS) {
        return 0.0;
    }
    $oce = 1.0 - (1.0 - $ce) / (1.0 - $de);

    return max(0.0, min(1.0, round($oce, 4)));
}

/**
 * Compute CE from DE and OCE.
 */
function ce_decompose_ce_from_de_oce(float $de, float $oce): float
{
    return max(0.0, min(1.0, 1.0 - (1.0 - $de) * (1.0 - $oce)));
}

/**
 * Validate that a plan reproduces the original snapped Lc/Ic.
 *
 * @return array{ok:bool, message:string, snap_l:int, snap_i:int}
 */
function ce_decompose_validate_plan(array $plan, int $l0, int $i0, int $lc, int $ic): array
{
    if (empty($plan['controls'])) {
        return ['ok' => false, 'message' => 'empty_plan', 'snap_l' => 0, 'snap_i' => 0];
    }

    $ce_total_l = (float) $plan['ce_total_l'];
    $ce_total_i = (float) $plan['ce_total_i'];

    $cont_l  = max(1.0, $l0) * (1.0 - $ce_total_l);
    $cont_i  = max(1.0, $i0) * (1.0 - $ce_total_i);
    $snap_l  = ce_snap_to_level($cont_l);
    $snap_i  = ce_snap_to_level($cont_i);

    $ok = ($snap_l === $lc && $snap_i === $ic);

    return [
        'ok'      => $ok,
        'message' => $ok ? '' : "snap L {$lc}/{$snap_l}  I {$ic}/{$snap_i}  CE_L={$ce_total_l}  CE_I={$ce_total_i}",
        'snap_l'  => $snap_l,
        'snap_i'  => $snap_i,
        'ce_total_l' => $ce_total_l,
        'ce_total_i' => $ce_total_i,
    ];
}

// ---------------------------------------------------------------------------
// DB write / rollback
// ---------------------------------------------------------------------------

/**
 * Apply the decomposition plan to the database.
 *
 * Steps:
 *   1. Save pseudo OCE values (needed for rollback)
 *   2. Insert each new control into framework_controls
 *   3. Link each control to the risk via mitigation_to_controls
 *   4. Upsert OCE rows in risk_control_effectiveness
 *   5. Remove the pseudo control link (RCE + MTC)
 *   6. Recompute CE scores
 *   7. Validate no drift via get_risk_scores()
 *   8. On failure: rollback (restore pseudo RCE + remove new controls)
 *
 * @return array<string, mixed>
 */
function ce_decompose_apply(
    int $risk_id,
    int $pseudo_id,
    array $plan,
    array $opts,
    int $expected_lc,
    int $expected_ic,
    float $expected_score
): array {
    $inserted_control_ids = [];
    $log = $opts['log'];

    // 1 — save pseudo OCE values before any writes (needed for rollback)
    $pseudo_oce = ce_decompose_load_pseudo_oce($risk_id, $pseudo_id);

    // 2+3+4 — insert each real control
    foreach ($plan['controls'] as $ctrl) {
        $ctrl_id = ce_decompose_insert_framework_control($ctrl);
        if ($ctrl_id <= 0) {
            ce_decompose_rollback($risk_id, $pseudo_id, $inserted_control_ids, false, null);

            return ['status' => 'error', 'risk_id' => $risk_id, 'error' => 'insert_control_failed: ' . $ctrl['name']];
        }
        $inserted_control_ids[] = $ctrl_id;

        // Link control to the risk's mitigation record
        if (!ce_decompose_link_to_risk($risk_id, $ctrl_id, (int) $opts['user_id'])) {
            ce_decompose_rollback($risk_id, $pseudo_id, $inserted_control_ids, false, null);

            return ['status' => 'error', 'risk_id' => $risk_id, 'error' => 'link_control_failed: ' . $ctrl['name']];
        }

        // In control_lifecycle mode, effectiveness_likelihood IS the full CE (DE is ignored by
        // ce_row_axis_aggregate_fraction). Store the combined CE_L/CE_I so the scoring engine
        // reads the correct total contribution for each control.
        $store_l = (float) $ctrl['ce_l'];
        $store_i = (float) $ctrl['ce_i'];
        if (!ce_decompose_upsert_oce($risk_id, $ctrl_id, $store_l, $store_i)) {
            ce_decompose_rollback($risk_id, $pseudo_id, $inserted_control_ids, false, null);

            return ['status' => 'error', 'risk_id' => $risk_id, 'error' => 'upsert_oce_failed: ' . $ctrl['name']];
        }
    }

    // 5 — remove pseudo control from this risk (RCE + MTC)
    ce_decompose_remove_pseudo_link($risk_id, $pseudo_id);

    // 5 — recompute CE scores
    if (!function_exists('ce_full_recompute')) {
        require_once realpath(__DIR__ . '/ce_incremental.php');
    }
    if (function_exists('ce_incremental_enabled') && ce_incremental_enabled()) {
        ce_full_recompute($risk_id, true);
    } elseif (function_exists('persist_risk_scores_from_ce_impl')) {
        $display = function_exists('get_display_risk_id') ? (int) get_display_risk_id($risk_id) : $risk_id;
        persist_risk_scores_from_ce_impl($display > 0 ? $display : $risk_id);
    }

    // 7 — validate no drift
    $check = ce_decompose_validate_scores($risk_id, $expected_lc, $expected_ic, $expected_score);
    if (!$check['ok']) {
        $log('[ROLLBACK] risk=' . $risk_id . ' drift: ' . $check['message']);
        // restore_pseudo=true; pass saved pseudo OCE to reinstate the RCE row
        ce_decompose_rollback($risk_id, $pseudo_id, $inserted_control_ids, true, $pseudo_oce);

        return [
            'status'  => 'failed_validation',
            'risk_id' => $risk_id,
            'error'   => $check['message'],
        ];
    }

    $log('[OK] risk=' . $risk_id . ' decomposed into ' . count($inserted_control_ids) . ' controls');

    return [
        'status'       => 'decomposed',
        'risk_id'      => $risk_id,
        'control_ids'  => $inserted_control_ids,
        'n_controls'   => count($inserted_control_ids),
        'ce_total_l'   => $plan['ce_total_l'],
        'ce_total_i'   => $plan['ce_total_i'],
    ];
}

// ---------------------------------------------------------------------------
// DB helpers
// ---------------------------------------------------------------------------

function ce_decompose_get_pseudo_control_id(): int
{
    $db   = db_open();
    $stmt = $db->prepare(
        'SELECT id FROM framework_controls WHERE control_number = :num AND deleted = 0 LIMIT 1'
    );
    $stmt->bindValue(':num', CE_DECOMPOSE_PSEUDO_NUMBER, PDO::PARAM_STR);
    $stmt->execute();
    $id = (int) $stmt->fetchColumn();
    db_close($db);

    return $id;
}

/**
 * @param array<string, mixed> $opts
 * @return list<array<string, mixed>>
 */
function ce_decompose_fetch_risks(int $pseudo_id, array $opts): array
{
    $db = db_open();

    $sql = "SELECT
                rs.id           AS risk_id,
                rs.CLASSIC_likelihood AS l0,
                rs.CLASSIC_impact     AS i0,
                rs.current_likelihood AS lc,
                rs.current_impact     AS ic,
                rs.current_risk       AS expected_score,
                rce.effectiveness_likelihood AS oce_l,
                rce.effectiveness_impact     AS oce_i,
                rce.ce_operating_percent     AS ce_op,
                r.subject,
                r.category
            FROM risk_scoring rs
            INNER JOIN risks r ON r.id = rs.id
            INNER JOIN risk_control_effectiveness rce
                ON rce.risk_id = rs.id AND rce.control_id = :pid AND rce.status = 'current'
            WHERE rs.ce_migrated = 1
            AND r.calculation_method = 'CE_BASED'";

    if ((int) $opts['risk_id'] > 0) {
        $sql .= ' AND rs.id = ' . (int) $opts['risk_id'];
    }

    $sql .= ' ORDER BY rs.id ASC';

    if ((int) $opts['limit'] > 0) {
        $sql .= ' LIMIT ' . (int) $opts['limit'];
        if ((int) $opts['offset'] > 0) {
            $sql .= ' OFFSET ' . (int) $opts['offset'];
        }
    }

    $stmt = $db->prepare($sql);
    $stmt->bindValue(':pid', $pseudo_id, PDO::PARAM_INT);
    $stmt->execute();
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    db_close($db);

    // Phase 2C (CE-13 fix): the duplicated legacy axis-spread has been REMOVED.
    // CE is the stored effectiveness value directly, matching the single canonical
    // definition used by ce_row_axis_aggregate_fraction(). Clamp to [0,1] only —
    // no hidden normalization, no ce_operating_percent dependence.
    foreach ($rows as &$row) {
        $row['oce_l'] = max(0.0, min(1.0, (float) $row['oce_l']));
        $row['oce_i'] = max(0.0, min(1.0, (float) $row['oce_i']));
    }
    unset($row);

    return $rows;
}

function ce_decompose_insert_framework_control(array $ctrl): int
{
    $db = db_open();

    $has_de_l     = field_exists_in_table('de_l', 'framework_controls');
    $has_de_i     = field_exists_in_table('de_i', 'framework_controls');
    $has_implicit = field_exists_in_table('is_implicit', 'framework_controls');
    $has_def_src  = field_exists_in_table('definition_source', 'framework_controls');
    $has_ce_pct   = field_exists_in_table('ce_design_percent', 'framework_controls');

    // Generate a unique control number
    $control_number = 'DECOMP-' . strtoupper(substr(md5($ctrl['name'] . microtime(true)), 0, 8));

    $cols = ['short_name', 'long_name', 'description', 'control_number',
             'control_class', 'control_phase', 'control_status', 'deleted'];
    $vals = [':short_name', ':long_name', ':description', ':control_number',
             ':class_id', ':phase_id', '1', '0'];

    if ($has_ce_pct) {
        $max_de = max((float) $ctrl['de_l'], (float) $ctrl['de_i']);
        $cols[] = 'ce_design_percent';
        $vals[] = ':ce_design_percent';
    }
    if ($has_de_l) {
        $cols[] = 'de_l';
        $vals[] = ':de_l';
    }
    if ($has_de_i) {
        $cols[] = 'de_i';
        $vals[] = ':de_i';
    }
    if ($has_implicit) {
        $cols[] = 'is_implicit';
        $vals[] = '0';
    }
    if ($has_def_src) {
        $cols[] = 'definition_source';
        $vals[] = "'imported'";
    }

    $sql  = 'INSERT INTO framework_controls (' . implode(', ', $cols) . ') VALUES (' . implode(', ', $vals) . ')';
    $stmt = $db->prepare($sql);
    $stmt->bindValue(':short_name',     $ctrl['name'],        PDO::PARAM_STR);
    $stmt->bindValue(':long_name',      $ctrl['name'],        PDO::PARAM_STR);
    $stmt->bindValue(':description',    $ctrl['description'], PDO::PARAM_STR);
    $stmt->bindValue(':control_number', $control_number,      PDO::PARAM_STR);
    $stmt->bindValue(':class_id',       $ctrl['class_id'],    PDO::PARAM_INT);
    $stmt->bindValue(':phase_id',       $ctrl['phase_id'],    PDO::PARAM_INT);

    if ($has_ce_pct) {
        $stmt->bindValue(':ce_design_percent', max((float) $ctrl['de_l'], (float) $ctrl['de_i']));
    }
    if ($has_de_l) {
        $stmt->bindValue(':de_l', $ctrl['de_l']);
    }
    if ($has_de_i) {
        $stmt->bindValue(':de_i', $ctrl['de_i']);
    }

    $stmt->execute();
    $id = (int) $db->lastInsertId();
    db_close($db);

    // The CE control graph is cached in-process.  Newly inserted controls are not
    // in the cache yet, causing ce_validate_control_id() to return false for the
    // 2nd+ control inserted in the same PHP process.  Resetting forces a reload
    // on the next validation call so all newly inserted controls are visible.
    if (function_exists('ce_control_graph_reset')) {
        ce_control_graph_reset();
    }

    return $id;
}

function ce_decompose_link_to_risk(int $risk_id, int $control_id, int $user_id = 0): bool
{
    if (!function_exists('ce_mitigation_ensure_record')) {
        require_once realpath(__DIR__ . '/ce_mitigation_controls_ui.php');
    }
    $mitigation_id = ce_mitigation_ensure_record($risk_id, $user_id);
    if ($mitigation_id <= 0) {
        return false;
    }

    if (!function_exists('ce_implicit_link_to_mitigation')) {
        require_once realpath(__DIR__ . '/ce_implicit_controls.php');
    }
    ce_implicit_link_to_mitigation($mitigation_id, $control_id);

    return true;
}

function ce_decompose_upsert_oce(int $risk_id, int $control_id, float $oce_l, float $oce_i): bool
{
    if (!function_exists('ce_upsert_control_effectiveness')) {
        require_once realpath(__DIR__ . '/ce_risk_scoring.php');
    }

    $seen = [];

    return ce_upsert_control_effectiveness(
        $risk_id,
        $control_id,
        $oce_l,
        $oce_i,
        'current',
        $seen,
        null, null,
        CE_SOURCE_MANUAL, CE_SOURCE_MANUAL, CE_SOURCE_MANUAL,
        null, null, null, null, null, null,
        max($oce_l, $oce_i),
        null,
        true
    );
}

function ce_decompose_remove_pseudo_link(int $risk_id, int $pseudo_id): void
{
    $db = db_open();

    // Remove from RCE table
    $stmt = $db->prepare(
        "DELETE FROM risk_control_effectiveness
         WHERE risk_id = :rid AND control_id = :cid AND status = 'current'"
    );
    $stmt->bindValue(':rid', $risk_id,   PDO::PARAM_INT);
    $stmt->bindValue(':cid', $pseudo_id, PDO::PARAM_INT);
    $stmt->execute();

    // Remove from mitigation_to_controls
    if (table_exists('mitigation_to_controls') && table_exists('mitigations')) {
        $stmt = $db->prepare(
            'DELETE mtc FROM mitigation_to_controls mtc
             INNER JOIN mitigations m ON m.id = mtc.mitigation_id
             WHERE m.risk_id = :rid AND mtc.control_id = :cid'
        );
        $stmt->bindValue(':rid', $risk_id,   PDO::PARAM_INT);
        $stmt->bindValue(':cid', $pseudo_id, PDO::PARAM_INT);
        $stmt->execute();
    }

    db_close($db);
}

/**
 * Load the current pseudo-control OCE values before they are removed.
 *
 * @return array{oce_l:float, oce_i:float}|null
 */
function ce_decompose_load_pseudo_oce(int $risk_id, int $pseudo_id): ?array
{
    $db   = db_open();
    $stmt = $db->prepare(
        "SELECT effectiveness_likelihood AS oce_l, effectiveness_impact AS oce_i
         FROM risk_control_effectiveness
         WHERE risk_id = :rid AND control_id = :cid AND status = 'current'
         LIMIT 1"
    );
    $stmt->bindValue(':rid', $risk_id,   PDO::PARAM_INT);
    $stmt->bindValue(':cid', $pseudo_id, PDO::PARAM_INT);
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    db_close($db);

    if (!$row) {
        return null;
    }

    return [
        'oce_l' => (float) $row['oce_l'],
        'oce_i' => (float) $row['oce_i'],
    ];
}

/**
 * Rollback a failed decomposition:
 *  - delete inserted framework_controls (and their RCE rows)
 *  - restore the pseudo control link (MTC + RCE) if requested
 *
 * @param array{oce_l:float, oce_i:float}|null $pseudo_oce  original OCE saved before removal
 */
function ce_decompose_rollback(
    int $risk_id,
    int $pseudo_id,
    array $inserted_control_ids,
    bool $restore_pseudo,
    ?array $pseudo_oce
): void {
    $db = db_open();

    if (!empty($inserted_control_ids)) {
        $placeholders = implode(',', array_fill(0, count($inserted_control_ids), '?'));

        // Delete RCE rows for inserted controls
        $stmt = $db->prepare(
            "DELETE FROM risk_control_effectiveness WHERE risk_id = ? AND control_id IN ({$placeholders})"
        );
        $stmt->execute(array_merge([$risk_id], $inserted_control_ids));

        // Delete mitigation_to_controls links
        if (table_exists('mitigation_to_controls')) {
            $stmt = $db->prepare(
                "DELETE FROM mitigation_to_controls WHERE control_id IN ({$placeholders})"
            );
            $stmt->execute($inserted_control_ids);
        }

        // Soft-delete framework_controls entries (set deleted=1)
        $stmt = $db->prepare(
            "UPDATE framework_controls SET deleted = 1 WHERE id IN ({$placeholders})"
        );
        $stmt->execute($inserted_control_ids);
    }

    if ($restore_pseudo) {
        // Restore the pseudo control MTC link
        if (table_exists('mitigations') && table_exists('mitigation_to_controls')) {
            $stmt = $db->prepare(
                'SELECT id FROM mitigations WHERE risk_id = :rid ORDER BY id LIMIT 1'
            );
            $stmt->bindValue(':rid', $risk_id, PDO::PARAM_INT);
            $stmt->execute();
            $mid = (int) $stmt->fetchColumn();
            if ($mid > 0) {
                $db->prepare(
                    'INSERT IGNORE INTO mitigation_to_controls (mitigation_id, control_id) VALUES (?, ?)'
                )->execute([$mid, $pseudo_id]);
            }
        }

        // Restore the pseudo control RCE row (critical: without this the CE engine
        // sees no controls and scores revert to inherent)
        if ($pseudo_oce !== null) {
            $oce_l = $pseudo_oce['oce_l'];
            $oce_i = $pseudo_oce['oce_i'];
            $agg   = max($oce_l, $oce_i);

            // Check if the RCE row was already deleted (it may have been via remove_pseudo_link)
            $stmt = $db->prepare(
                "SELECT 1 FROM risk_control_effectiveness
                 WHERE risk_id = :rid AND control_id = :cid AND status = 'current' LIMIT 1"
            );
            $stmt->bindValue(':rid', $risk_id,   PDO::PARAM_INT);
            $stmt->bindValue(':cid', $pseudo_id, PDO::PARAM_INT);
            $stmt->execute();
            if (!$stmt->fetchColumn()) {
                // Re-insert the pseudo OCE row
                $stmt = $db->prepare(
                    "INSERT INTO risk_control_effectiveness
                        (risk_id, control_id, effectiveness_likelihood, effectiveness_impact,
                         ce_operating_percent, status, ce_source, inferred_from_maturity)
                     VALUES (:rid, :cid, :oce_l, :oce_i, :agg, 'current', 'manual', 0)"
                );
                $stmt->bindValue(':rid',   $risk_id,   PDO::PARAM_INT);
                $stmt->bindValue(':cid',   $pseudo_id, PDO::PARAM_INT);
                $stmt->bindValue(':oce_l', $oce_l);
                $stmt->bindValue(':oce_i', $oce_i);
                $stmt->bindValue(':agg',   $agg);
                $stmt->execute();
            }
        }
    }

    db_close($db);
}

/**
 * Validate that get_risk_scores() reproduces the expected Lc/Ic after decomposition.
 *
 * @return array{ok:bool, message:string}
 */
function ce_decompose_validate_scores(int $risk_id, int $expected_lc, int $expected_ic, float $expected_score): array
{
    $display = function_exists('get_display_risk_id')
        ? (int) get_display_risk_id($risk_id)
        : $risk_id;

    if ($display <= 0) {
        return ['ok' => false, 'message' => 'invalid_display_id'];
    }

    $scores = get_risk_scores($display);
    if ($scores === false || !isset($scores['current'])) {
        return ['ok' => false, 'message' => 'get_risk_scores_failed'];
    }

    $new_l     = (int)   ($scores['current']['L']     ?? 0);
    $new_i     = (int)   ($scores['current']['I']     ?? 0);
    $new_score = (float) ($scores['current']['score'] ?? 0.0);

    $ok = ($new_l === $expected_lc)
       && ($new_i === $expected_ic)
       && (abs($new_score - $expected_score) <= 0.02);

    return [
        'ok'      => $ok,
        'message' => $ok
            ? ''
            : "L {$expected_lc}/{$new_l}  I {$expected_ic}/{$new_i}  score {$expected_score}/{$new_score}",
    ];
}
