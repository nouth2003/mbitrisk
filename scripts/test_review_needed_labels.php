<?php
require_once realpath(__DIR__ . '/../includes/config.php');
require_once realpath(__DIR__ . '/../includes/functions.php');
require_once realpath(__DIR__ . '/../includes/reporting.php');

$uid = isset($argv[1]) ? (int)$argv[1] : 9;
$_SESSION['uid'] = $uid;
$_SESSION['lang'] = 'en';

$risks = get_risks(3);
$risks = array_values(array_filter($risks, function ($r) use ($uid) {
    $owner = isset($r['owner_id']) ? (int)$r['owner_id'] : (isset($r['owner']) ? (int)$r['owner'] : 0);
    return $owner === $uid;
}));

if (empty($risks)) {
    echo "No risks for uid {$uid}\n";
    exit(0);
}

$risk = $risks[0];
foreach (['inherent', 'current', 'residual'] as $which) {
    [$i, $l, $s] = resolve_risk_level_scoring_inputs($risk, $which);
    $label = get_risk_level_by_method($i, $l, $s);
    echo "{$which}: I={$i} L={$l} score={$s} label={$label}\n";
}
