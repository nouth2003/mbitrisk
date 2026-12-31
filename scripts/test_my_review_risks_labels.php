<?php
require_once realpath(__DIR__ . '/../includes/config.php');
require_once realpath(__DIR__ . '/../includes/api.php');

$_SESSION['uid'] = isset($argv[1]) ? (int)$argv[1] : 9;
$_SESSION['lang'] = 'en';

$risks = get_my_risks_for_review((int)$_SESSION['uid'], 'id', 'desc');
if (empty($risks)) {
    echo "No risks\n";
    exit(0);
}
$r = $risks[0];
echo "id={$r['id']} score={$r['calculated_risk']} label=" . get_risk_level_name_for_scoring($r, 'inherent') . "\n";
