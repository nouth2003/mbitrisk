<?php
require '/var/www/simplerisk/includes/functions.php';
require_once '/var/www/simplerisk/includes/ce_pseudo_decompose.php';
require_once '/var/www/simplerisk/includes/ce_incremental.php';

$db = db_open();

echo 'ce_li_has_split_columns: ' . (ce_li_has_split_columns() ? 'yes' : 'no') . PHP_EOL;

// What does CE engine read for risk 5155?
$controls = ce_load_control_effectiveness(5155);
$current = $controls['current'] ?? [];
echo 'Current controls: ' . count($current) . PHP_EOL;
foreach ($current as $row) {
    echo '  ctrl=' . $row['control_id']
         . ' el=' . ($row['effectiveness_likelihood'] ?? '?')
         . ' ei=' . ($row['effectiveness_impact'] ?? '?')
         . ' ce_l=' . ($row['ce_likelihood'] ?? 'NULL')
         . ' de=' . ($row['design_effectiveness'] ?? 'NULL')
         . ' ce_op=' . ($row['ce_operating_percent'] ?? 'NULL')
         . PHP_EOL;
}

// Insert test ctrl with CE=0.25 via DE+OCE
$db->exec("INSERT INTO framework_controls (short_name, long_name, description, control_number,
    control_class, control_phase, control_status, ce_design_percent, de_l, de_i, deleted)
    VALUES ('Test', 'Test', 'Test', 'DECOMP-T5155A', 2, 2, 1, 0.25, 0.25, 0.25, 0)");
$ctrl_a = (int) $db->lastInsertId();
echo PHP_EOL . 'Created ctrl_a=' . $ctrl_a . ' (ce_design_percent=0.25)' . PHP_EOL;
ce_control_graph_reset();

// Upsert with OCE=0
$seen = [];
$ok = ce_upsert_control_effectiveness(
    5155, $ctrl_a, 0.0, 0.0, 'current', $seen,
    null, null, CE_SOURCE_MANUAL, CE_SOURCE_MANUAL, CE_SOURCE_MANUAL,
    null, null, null, null, null, null, 0.0, null, true
);
echo 'Upsert result: ' . ($ok ? 'OK' : 'FAIL') . PHP_EOL;

// Read back RCE
$rce = $db->query('SELECT * FROM risk_control_effectiveness WHERE risk_id=5155 AND control_id=' . $ctrl_a)->fetch(PDO::FETCH_ASSOC);
echo 'RCE row: ';
foreach (['effectiveness_likelihood','effectiveness_impact','ce_likelihood','ce_impact','ce_operating_percent','ce_source'] as $k)
    echo $k . '=' . ($rce[$k] ?? 'NULL') . ' ';
echo PHP_EOL;

// Delete pseudo and recompute
$db->exec("DELETE FROM risk_control_effectiveness WHERE risk_id=5155 AND control_id=473");
ce_full_recompute(5155, true);
$scores = get_risk_scores(5155);
echo 'After ctrl_a only (should be ~CE_L=0.25): L=' . ($scores['current']['L'] ?? '?')
     . ' I=' . ($scores['current']['I'] ?? '?') . PHP_EOL;

// Check what ce_compute_full computed
$controls2 = ce_load_control_effectiveness(5155);
foreach ($controls2['current'] as $row) {
    $de  = function_exists('ce_row_design_effectiveness_fraction') ? ce_row_design_effectiveness_fraction($row) : '?';
    $oce_l = $row['effectiveness_likelihood'] ?? 0;
    $oce_i = $row['effectiveness_impact'] ?? 0;
    echo 'ctrl=' . $row['control_id'] . ' de=' . $de . ' oce_l=' . $oce_l . ' oce_i=' . $oce_i . PHP_EOL;
}

$full = ce_compute_full(5155);
echo 'ce_l=' . $full['ce_l'] . ' ce_i=' . $full['ce_i'] . PHP_EOL;

// Cleanup
$db->exec('DELETE FROM risk_control_effectiveness WHERE risk_id=5155 AND control_id=' . $ctrl_a);
$db->exec('DELETE FROM framework_controls WHERE id=' . $ctrl_a);
// Restore pseudo
$db->exec("INSERT INTO risk_control_effectiveness
    (risk_id, control_id, effectiveness_likelihood, effectiveness_impact, ce_operating_percent, status, ce_source, inferred_from_maturity)
    VALUES (5155, 473, 0.25, 0.25, 0.25, 'current', 'manual', 0)");
ce_full_recompute(5155, true);
echo 'Restored: L=' . (get_risk_scores(5155)['current']['L'] ?? '?') . PHP_EOL;
