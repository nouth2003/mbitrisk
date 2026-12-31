<?php
require_once realpath(__DIR__ . '/../includes/config.php');
require_once realpath(__DIR__ . '/../includes/reporting.php');
require_once realpath(__DIR__ . '/../includes/analysis.php');

$_SESSION['uid'] = isset($argv[1]) ? (int)$argv[1] : 9;
$_SESSION['lang'] = 'en';

$steps = [
    'open_risk_level_pie inherent' => function () {
        ob_start();
        open_risk_level_pie('Inherent', 'open_inherent_risk_level_pie', false, 'inherent');
        ob_end_clean();
    },
    'open_risk_level_pie current' => function () {
        ob_start();
        open_risk_level_pie('Current', 'open_current_risk_level_pie', false, 'current');
        ob_end_clean();
    },
    'open_risk_level_pie residual' => function () {
        ob_start();
        open_risk_level_pie('Residual', 'open_residual_risk_level_pie', false, 'residual');
        ob_end_clean();
    },
    'get_risk_advice' => function () {
        ob_start();
        get_risk_advice();
        ob_end_clean();
    },
];

foreach ($steps as $name => $fn) {
    try {
        $fn();
        echo "OK: {$name}\n";
    } catch (Throwable $e) {
        echo "ERROR {$name}: " . $e->getMessage() . "\n" . $e->getFile() . ':' . $e->getLine() . "\n";
        exit(1);
    }
}
