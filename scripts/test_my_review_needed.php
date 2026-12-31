<?php
require_once realpath(__DIR__ . '/../includes/config.php');
require_once realpath(__DIR__ . '/../includes/functions.php');
require_once realpath(__DIR__ . '/../includes/reporting.php');

$uid = isset($argv[1]) ? (int)$argv[1] : 9;
$_SESSION['uid'] = $uid;
$_SESSION['lang'] = 'en';

try {
    ob_start();
    get_my_review_needed_table();
    ob_end_clean();
    echo "OK\n";
} catch (Throwable $e) {
    echo "ERROR: " . $e->getMessage() . "\n" . $e->getFile() . ':' . $e->getLine() . "\n";
    exit(1);
}
