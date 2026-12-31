#!/usr/bin/env php
<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

/**
 * Backfill missing risk_control_effectiveness (RCE) for CE-imported risks that
 * have SYN-IMPORT-* synthetic controls but no current RCE rows.
 *
 * Symptom fixed: engine falls back to source=inherent_no_controls despite CE pipeline.
 *
 * Usage:
 *   php scripts/backfill_ce_import_rce.php --dry-run
 *   php scripts/backfill_ce_import_rce.php --risk-id=8170
 *   php scripts/backfill_ce_import_rce.php --limit=50
 *   php scripts/backfill_ce_import_rce.php --verbose
 */

if (php_sapi_name() !== 'cli') {
    fwrite(STDERR, "CLI only.\n");
    exit(1);
}

$root = dirname(__DIR__);
chdir($root);

require_once $root . '/includes/config.php';
require_once $root . '/includes/functions.php';
require_once $root . '/includes/authenticate.php';
require_once $root . '/includes/ce_import_helper.php';
require_once $root . '/includes/ce_risk_scoring.php';
require_once $root . '/includes/ce_implicit_controls.php';
require_once $root . '/includes/risk_import_mode.php';

$dry_run = in_array('--dry-run', $argv, true);
$verbose = in_array('--verbose', $argv, true);
$risk_id_arg = 0;
$limit = 0;

foreach ($argv as $arg) {
    if (strpos($arg, '--risk-id=') === 0) {
        $risk_id_arg = (int) substr($arg, strlen('--risk-id='));
    }
    if (strpos($arg, '--limit=') === 0) {
        $limit = max(0, (int) substr($arg, strlen('--limit=')));
    }
}

$user_id = 1;
if (isset($_SESSION['uid'])) {
    $user_id = (int) $_SESSION['uid'];
}

/**
 * @return list<array{risk_id:int, control_id:int, control_number:string, type:string}>
 */
function backfill_find_syn_without_rce(int $risk_id_filter, int $limit): array
{
    if (!table_exists('framework_controls') || !table_exists('mitigation_to_controls')
        || !table_exists('mitigations') || !table_exists('risks')
    ) {
        return [];
    }

    $has_mode = function_exists('field_exists_in_table')
        && field_exists_in_table('risk_mode', 'risks');
    $has_method = function_exists('field_exists_in_table')
        && field_exists_in_table('calculation_method', 'risks');

    $db = db_open();

    $sql = "
        SELECT DISTINCT
            r.id AS risk_id,
            fc.id AS control_id,
            fc.control_number,
            CASE
                WHEN fc.control_number LIKE 'SYN-IMPORT-TGT-%' THEN 'target'
                ELSE 'current'
            END AS syn_type
        FROM risks r
        INNER JOIN mitigations m ON m.risk_id = r.id
        INNER JOIN mitigation_to_controls mtc ON mtc.mitigation_id = m.id
        INNER JOIN framework_controls fc ON fc.id = mtc.control_id
        WHERE (
            fc.control_number LIKE 'SYN-IMPORT-CUR-%'
            OR fc.control_number LIKE 'SYN-IMPORT-TGT-%'
            OR fc.short_name LIKE '[SYN] Imported%'
        )
    ";

    if ($has_mode) {
        $sql .= " AND r.risk_mode = 'CONTROL_BASED'";
    }
    if ($has_method) {
        $sql .= " AND r.calculation_method = 'CE_BASED'";
    }
    if ($risk_id_filter > 0) {
        $sql .= ' AND r.id = ' . (int) $risk_id_filter;
    }

    $sql .= ' ORDER BY r.id ASC, fc.id ASC';
    if ($limit > 0) {
        $sql .= ' LIMIT ' . (int) ($limit * 4);
    }

    $rows = $db->query($sql)->fetchAll(PDO::FETCH_ASSOC) ?: [];
    db_close($db);

    $out = [];
    $seen_risks = [];
    foreach ($rows as $row) {
        $rid = (int) ($row['risk_id'] ?? 0);
        $cid = (int) ($row['control_id'] ?? 0);
        if ($rid <= 0 || $cid <= 0) {
            continue;
        }

        $type = ((string) ($row['syn_type'] ?? 'current') === 'target') ? 'target' : 'current';
        $status = $type === 'target' ? 'planned' : 'current';

        // Only backfill when this control is missing positive RCE for its status.
        if (function_exists('ce_import_rce_row_exists') && ce_import_rce_row_exists($rid, $cid, $status)) {
            continue;
        }

        // Cap by unique risk_id when --limit set.
        if ($limit > 0 && !isset($seen_risks[$rid]) && count($seen_risks) >= $limit) {
            continue;
        }
        $seen_risks[$rid] = true;

        $out[] = [
            'risk_id' => $rid,
            'control_id' => $cid,
            'control_number' => (string) ($row['control_number'] ?? ''),
            'type' => $type,
        ];
    }

    return $out;
}

/**
 * Resolve CE L/I for a SYN control from implicit map / import metadata.
 * Returns null when no stored CE exists (never invents defaults).
 *
 * @return array{l: float, i: float, source: string}|null
 */
function backfill_resolve_ce(int $risk_id, int $control_id, string $type): ?array
{
    if (table_exists('risk_implicit_control_map')) {
        $db = db_open();
        $stmt = $db->prepare(
            'SELECT ce_l_derived, ce_i_derived, import_metadata
             FROM risk_implicit_control_map
             WHERE risk_id = :rid AND control_id = :cid
             ORDER BY id DESC LIMIT 1'
        );
        $stmt->bindValue(':rid', $risk_id, PDO::PARAM_INT);
        $stmt->bindValue(':cid', $control_id, PDO::PARAM_INT);
        $stmt->execute();
        $map = $stmt->fetch(PDO::FETCH_ASSOC);
        db_close($db);

        if ($map) {
            $l = isset($map['ce_l_derived']) ? (float) $map['ce_l_derived'] : 0.0;
            $i = isset($map['ce_i_derived']) ? (float) $map['ce_i_derived'] : 0.0;
            if ($l > 0 && $i > 0) {
                return ['l' => $l, 'i' => $i, 'source' => 'implicit_map'];
            }

            $meta_raw = (string) ($map['import_metadata'] ?? '');
            if ($meta_raw !== '') {
                $meta = json_decode($meta_raw, true);
                if (is_array($meta)) {
                    if ($type === 'target') {
                        $tl = isset($meta['target_ce_l']) ? (float) $meta['target_ce_l'] : 0.0;
                        $ti = isset($meta['target_ce_i']) ? (float) $meta['target_ce_i'] : 0.0;
                        if ($tl > 0 && $ti > 0) {
                            return ['l' => $tl, 'i' => $ti, 'source' => 'implicit_map_meta_target'];
                        }
                    }
                    $cl = isset($meta['oce_l']) ? (float) $meta['oce_l'] : (isset($meta['ce_l']) ? (float) $meta['ce_l'] : 0.0);
                    $ci = isset($meta['oce_i']) ? (float) $meta['oce_i'] : (isset($meta['ce_i']) ? (float) $meta['ce_i'] : 0.0);
                    if ($cl > 0 && $ci > 0) {
                        return ['l' => $cl, 'i' => $ci, 'source' => 'implicit_map_meta'];
                    }
                }
            }
        }
    }

    // Sibling current SYN may have map values we can reuse for target.
    if ($type === 'target' && table_exists('risk_implicit_control_map')) {
        $db = db_open();
        $stmt = $db->prepare(
            "SELECT ce_l_derived, ce_i_derived, import_metadata
             FROM risk_implicit_control_map
             WHERE risk_id = :rid
             ORDER BY id DESC LIMIT 5"
        );
        $stmt->bindValue(':rid', $risk_id, PDO::PARAM_INT);
        $stmt->execute();
        $maps = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        db_close($db);
        foreach ($maps as $map) {
            $meta = json_decode((string) ($map['import_metadata'] ?? ''), true);
            if (!is_array($meta)) {
                continue;
            }
            $tl = isset($meta['target_ce_l']) ? (float) $meta['target_ce_l'] : 0.0;
            $ti = isset($meta['target_ce_i']) ? (float) $meta['target_ce_i'] : 0.0;
            if ($tl > 0 && $ti > 0) {
                return ['l' => $tl, 'i' => $ti, 'source' => 'sibling_map_target'];
            }
        }
    }

    return null;
}

$candidates = backfill_find_syn_without_rce(
    $risk_id_arg > 0 ? risk_parse_input_id($risk_id_arg) : 0,
    $limit
);

echo sprintf(
    "Found %d SYN control(s) missing RCE%s\n",
    count($candidates),
    $dry_run ? ' (dry-run)' : ''
);

$fixed = 0;
$failed = 0;
$skipped = 0;
$risks_touched = [];

foreach ($candidates as $item) {
    $rid = (int) $item['risk_id'];
    $cid = (int) $item['control_id'];
    $type = (string) $item['type'];
    $ce = backfill_resolve_ce($rid, $cid, $type);
    if ($ce === null) {
        echo sprintf(
            "SKIP risk_id=%d control_id=%d type=%s — no stored CE (implicit map empty)\n",
            $rid,
            $cid,
            $type
        );
        $skipped++;
        continue;
    }

    if ($verbose || $dry_run) {
        echo sprintf(
            "  risk_id=%d control_id=%d type=%s ce_l=%.4f ce_i=%.4f source=%s\n",
            $rid,
            $cid,
            $type,
            $ce['l'],
            $ce['i'],
            $ce['source']
        );
    }

    if ($dry_run) {
        $skipped++;
        continue;
    }

    $mitigation_id = 0;
    if (function_exists('ce_import_ensure_mitigation')) {
        $mitigation_id = (int) ce_import_ensure_mitigation($rid, $user_id);
    }

    if ($mitigation_id <= 0) {
        echo "FAIL risk_id={$rid}: no mitigation\n";
        $failed++;
        continue;
    }

    // Prefer full synthetic upsert path (links + RCE + verify).
    $new_id = ce_import_upsert_synthetic_control(
        $rid,
        $mitigation_id,
        $type,
        (float) $ce['l'],
        (float) $ce['i'],
        $user_id
    );

    if ($new_id <= 0) {
        echo "FAIL risk_id={$rid} control_id={$cid} type={$type}: upsert returned 0\n";
        $failed++;
        continue;
    }

    $risks_touched[$rid] = true;
    $fixed++;
}

// Recompute scores once per risk.
foreach (array_keys($risks_touched) as $rid) {
    if (function_exists('risk_set_mode_and_method')) {
        risk_set_mode_and_method(
            (int) $rid,
            defined('RISK_MODE_CONTROL_BASED') ? RISK_MODE_CONTROL_BASED : 'CONTROL_BASED',
            defined('RISK_CALC_METHOD_CE_BASED') ? RISK_CALC_METHOD_CE_BASED : 'CE_BASED',
            $user_id
        );
    }

    $display_id = function_exists('risk_get_display_id')
        ? risk_get_display_id((int) $rid)
        : (int) $rid;

    $ok = false;
    if (function_exists('persist_risk_scores_from_ce_impl')) {
        $ok = (bool) persist_risk_scores_from_ce_impl($display_id);
    } elseif (function_exists('persist_risk_scores_from_ce')) {
        $ok = (bool) persist_risk_scores_from_ce($display_id);
    }

    $scores = function_exists('get_risk_scores') ? get_risk_scores($display_id) : false;
    $source = is_array($scores) ? (string) ($scores['current']['source'] ?? '') : 'n/a';
    $current = is_array($scores) ? (float) ($scores['current']['score'] ?? 0) : 0.0;
    $inherent = is_array($scores) ? (float) ($scores['inherent']['score'] ?? 0) : 0.0;
    $rce_n = function_exists('ce_import_count_current_rce')
        ? ce_import_count_current_rce((int) $rid)
        : -1;

    echo sprintf(
        "RECOMPUTE risk_id=%d persist=%s rce_count=%d score_source=%s current=%.4f inherent=%.4f\n",
        (int) $rid,
        $ok ? 'ok' : 'fail',
        $rce_n,
        $source,
        $current,
        $inherent
    );

    if ($source === 'inherent_no_controls' && $rce_n < 1) {
        $failed++;
        echo "ERROR risk_id={$rid}: still inherent_no_controls after backfill\n";
    }
}

echo sprintf(
    "Done. fixed_controls=%d failed=%d dry_skipped=%d risks=%d\n",
    $fixed,
    $failed,
    $skipped,
    count($risks_touched)
);

exit($failed > 0 ? 1 : 0);
