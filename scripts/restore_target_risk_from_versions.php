<?php

declare(strict_types=1);

/**
 * Restore target L/I + migrated Target CE from risk_versions (latest row per risk).
 *
 * Use after an accidental bulk mirror sync overwrote target_risk / ce_l_target / ce_i_target.
 *
 * Usage: php scripts/restore_target_risk_from_versions.php [--dry-run] [--risk-id=5292]
 */

$root = dirname(__DIR__);
require_once $root . '/includes/config.php';
require_once $root . '/includes/functions.php';
require_once $root . '/includes/ce_manual_target_to_ce.php';
require_once $root . '/includes/risk_scoring_router.php';
require_once $root . '/includes/ce_risk_scoring_v2.php';

$dry_run = in_array('--dry-run', $argv, true);
$only_risk = null;
foreach ($argv as $arg) {
    if (str_starts_with($arg, '--risk-id=')) {
        $only_risk = (int) substr($arg, strlen('--risk-id='));
    }
}

$db = db_open();
$sql = "
    SELECT
        rs.id AS internal_id,
        rs.CLASSIC_likelihood,
        rs.CLASSIC_impact,
        rs.target_likelihood AS stored_target_l,
        rs.target_impact AS stored_target_i,
        rs.target_risk,
        rs.current_risk,
        rs.ce_source,
        rv.target_likelihood AS version_target_l,
        rv.target_impact AS version_target_i
    FROM risk_scoring rs
    INNER JOIN risk_versions rv ON rv.risk_id = rs.id AND rv.is_latest = 1
    WHERE rs.ce_source = 'mirrors_current_no_planned'
      AND rv.target_likelihood IS NOT NULL
      AND rv.target_impact IS NOT NULL
";
$params = [];
if ($only_risk > 0) {
    $sql .= ' AND rs.id = :rid';
    $params[':rid'] = $only_risk;
}
$sql .= ' ORDER BY rs.id ASC';

$stmt = $db->prepare($sql);
$stmt->execute($params);
$rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
db_close($db);

$restored = 0;
$skipped = 0;
$failed = 0;

foreach ($rows as $row) {
    $internal = (int) ($row['internal_id'] ?? 0);
    if ($internal <= 0) {
        $skipped++;
        continue;
    }

    $lt = (int) ($row['version_target_l'] ?? 0);
    $it = (int) ($row['version_target_i'] ?? 0);
    $l0 = (int) ($row['CLASSIC_likelihood'] ?? 0);
    $i0 = (int) ($row['CLASSIC_impact'] ?? 0);

    if ($lt < 1 || $it < 1 || $l0 < 1 || $i0 < 1) {
        $skipped++;
        fwrite(STDERR, "SKIP risk_id={$internal} invalid L/I (L0={$l0}, I0={$i0}, Lt={$lt}, It={$it})\n");
        continue;
    }

    $computed = ce_manual_target_to_ce_compute($l0, $i0, $lt, $it);
    $target_score = (float) ($lt * $it);
    $ce_l = (float) ($computed['CE_L_target'] ?? 0);
    $ce_i = (float) ($computed['CE_I_target'] ?? 0);

    if ($dry_run) {
        echo "DRY risk_id={$internal} target {$lt}x{$it}={$target_score} CE_L={$ce_l} CE_I={$ce_i} (was {$row['stored_target_l']}x{$row['stored_target_i']} score={$row['target_risk']})\n";
        $restored++;
        continue;
    }

    $db = db_open();
    $upd = $db->prepare("
        UPDATE risk_scoring
           SET target_likelihood = :tl,
               target_impact = :ti,
               target_risk = :tr,
               residual_risk_new = :trr,
               ce_l_target = :cel,
               ce_i_target = :cei,
               ce_source = :cesrc
         WHERE id = :id
    ");
    $ok = $upd->execute([
        ':tl' => $lt,
        ':ti' => $it,
        ':tr' => $target_score,
        ':trr' => $target_score,
        ':cel' => $ce_l,
        ':cei' => $ce_i,
        ':cesrc' => CE_MANUAL_TARGET_SOURCE_MIGRATED,
        ':id' => $internal,
    ]);
    db_close($db);

    if (!$ok) {
        $failed++;
        fwrite(STDERR, "FAIL risk_id={$internal} SQL update\n");
        continue;
    }

    $display_id = get_display_risk_id($internal);
    if (risk_scoring_is_v2($internal) && !persist_risk_scores_v2($display_id)) {
        $failed++;
        fwrite(STDERR, "FAIL risk_id={$internal} persist_risk_scores_v2\n");
        continue;
    }

    $restored++;
}

$mode = $dry_run ? 'dry-run' : 'applied';
echo "{$mode}: restored={$restored} skipped={$skipped} failed={$failed}\n";
