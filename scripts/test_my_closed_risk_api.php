#!/usr/bin/env php
<?php

declare(strict_types=1);

$root = realpath(__DIR__ . '/..');
chdir($root);
$_SERVER['DOCUMENT_ROOT'] = $root;

require_once $root . '/includes/config.php';
require_once $root . '/includes/functions.php';
require_once $root . '/includes/authenticate.php';
require_once $root . '/includes/api.php';

$_SESSION['uid'] = isset($argv[1]) ? (int) $argv[1] : 9;
$_POST = [
    'draw' => '1',
    'start' => '0',
    'length' => '10',
    'order' => [['column' => '0', 'dir' => 'desc']],
    'columns' => array_map(static function (string $name) {
        return [
            'name' => $name,
            'searchable' => 'true',
            'search' => ['value' => ''],
        ];
    }, ['id', 'risk_status', 'subject', 'score', 'current_risk', 'residual_risk_new', 'closure_date', 'closed_by', 'close_reason']),
];

try {
    ob_start();
    my_closed_risk_datatable();
    $out = ob_get_clean();
    $json = json_decode($out, true);
    if (!is_array($json)) {
        fwrite(STDERR, "Non-JSON output:\n" . substr($out, 0, 500) . "\n");
        exit(1);
    }
    echo "OK draw={$json['draw']} total={$json['recordsTotal']} rows=" . count($json['data'] ?? []) . "\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'EXCEPTION: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() . "\n");
    exit(1);
}
