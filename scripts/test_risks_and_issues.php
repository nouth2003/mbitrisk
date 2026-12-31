<?php
require_once realpath(__DIR__ . '/../includes/config.php');
require_once realpath(__DIR__ . '/../includes/functions.php');
require_once realpath(__DIR__ . '/../includes/reporting.php');
require_once realpath(__DIR__ . '/../includes/display.php');

$_SESSION['uid'] = isset($argv[1]) ? (int)$argv[1] : 9;
$_SESSION['lang'] = 'en';

$start = date('Y-m-d', strtotime('-30 days'));
$end = date('Y-m-d');

foreach ([
    'view_risks_and_issues_selections' => function () use ($start, $end) {
        ob_start();
        view_risks_and_issues_selections([], $start, $end);
        ob_end_clean();
    },
    'get_risks_and_issues_rows' => function () use ($start, $end) {
        get_risks_and_issues_rows([], $start, $end);
    },
    'risks_and_issues_table' => function () use ($start, $end) {
        ob_start();
        risks_and_issues_table([], $start, $end);
        ob_end_clean();
    },
] as $name => $fn) {
    try {
        $fn();
        echo "OK: {$name}\n";
    } catch (Throwable $e) {
        echo "ERROR {$name}: " . $e->getMessage() . "\n" . $e->getFile() . ':' . $e->getLine() . "\n";
        exit(1);
    }
}
