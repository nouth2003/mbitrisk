<?php
require_once realpath(__DIR__ . '/../includes/config.php');
require_once realpath(__DIR__ . '/../includes/api.php');

$_SESSION['uid'] = isset($argv[1]) ? (int)$argv[1] : 9;
$_SESSION['lang'] = 'en';
$_POST['draw'] = 1;
$_POST['start'] = 0;
$_POST['length'] = 10;
$_POST['order'] = [['column' => 0, 'dir' => 'desc']];
$_POST['columns'] = [
    ['data' => 'id', 'name' => 'id', 'searchable' => 'true', 'orderable' => 'true', 'search' => ['value' => '', 'regex' => 'false']],
    ['data' => 'subject', 'name' => 'subject', 'searchable' => 'true', 'orderable' => 'true', 'search' => ['value' => '', 'regex' => 'false']],
];

try {
    ob_start();
    recent_commented_risk_datatable();
    $out = ob_get_clean();
    $json = json_decode($out, true);
    if ($json === null) {
        echo "RAW: $out\n";
        exit(1);
    }
    echo 'OK draw=' . ($json['draw'] ?? '?') . ' total=' . ($json['recordsTotal'] ?? '?') . ' rows=' . count($json['data'] ?? []) . "\n";
} catch (Throwable $e) {
    ob_end_clean();
    echo 'ERROR: ' . $e->getMessage() . "\n" . $e->getFile() . ':' . $e->getLine() . "\n";
    exit(1);
}
