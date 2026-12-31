<?php
require_once realpath(__DIR__ . '/../includes/config.php');
require_once realpath(__DIR__ . '/../includes/api.php');

$_SESSION['uid'] = isset($argv[1]) ? (int)$argv[1] : 9;
$_SESSION['lang'] = 'en';

$risks = get_my_risks_for_mitigation((int)$_SESSION['uid'], 'id', 'desc');
if (empty($risks)) {
    echo "No risks\n";
    exit(0);
}
$r = $risks[0];
[$i, $l, $s] = resolve_risk_level_scoring_inputs($r, 'inherent');
$label = get_risk_level_name_for_scoring($r, 'inherent');
echo "id={$r['id']} score={$r['calculated_risk']} I={$i} L={$l} CLASSIC_I=" . ($r['CLASSIC_impact'] ?? 'null') . " CLASSIC_L=" . ($r['CLASSIC_likelihood'] ?? 'null') . " label={$label}\n";
