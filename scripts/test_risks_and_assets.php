<?php
require_once realpath(__DIR__ . '/../includes/config.php');
require_once realpath(__DIR__ . '/../includes/functions.php');
require_once realpath(__DIR__ . '/../includes/reporting.php');
require_once realpath(__DIR__ . '/../includes/display.php');

$_SESSION['uid'] = isset($argv[1]) ? (int)$argv[1] : 9;
$_SESSION['lang'] = 'en';

$steps = [
    'view_risks_and_assets_selections' => function () {
        ob_start();
        view_risks_and_assets_selections(0, 0, 'all', []);
        ob_end_clean();
    },
    'get_risks_and_assets_rows' => function () {
        get_risks_and_assets_rows(0, 0, 'all', []);
    },
    'risks_and_assets_table' => function () {
        ob_start();
        risks_and_assets_table(0, 0, 'all', []);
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
