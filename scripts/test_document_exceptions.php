<?php
require_once realpath(__DIR__ . '/../includes/config.php');
require_once realpath(__DIR__ . '/../includes/functions.php');
require_once realpath(__DIR__ . '/../includes/governance.php');
require_once realpath(__DIR__ . '/../includes/permissions.php');

$_SESSION['uid'] = isset($argv[1]) ? (int)$argv[1] : 9;
$_SESSION['lang'] = 'en';

$steps = [
    'get_risks(0)' => function () {
        get_risks(0, 'id', 'asc');
    },
    'get_exception_tabs policy' => function () {
        ob_start();
        get_exception_tabs('policy');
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
