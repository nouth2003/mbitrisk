#!/usr/bin/env php
<?php
/* CLI: detect and print SoD violations (audit). */

if (php_sapi_name() !== 'cli') {
    fwrite(STDERR, "CLI only\n");
    exit(1);
}

$root = dirname(__DIR__);
require_once $root . '/includes/config.php';
require_once $root . '/includes/functions.php';
require_once $root . '/includes/rbac_sod.php';

$user_id = null;
foreach ($argv as $arg) {
    if (str_starts_with($arg, '--user-id=')) {
        $user_id = (int) substr($arg, 10);
    }
}

$violations = rbac_detect_sod_violations($user_id);
$mode = rbac_sod_get_mode();

echo "RBAC SoD audit — mode: {$mode}\n";
echo str_repeat('-', 60) . "\n";

if ($violations === []) {
    echo "No violations found.\n";
    exit(0);
}

foreach ($violations as $v) {
    $class = $v['classification'] ?? ($v['is_baseline'] ? 'baseline' : 'new');
    $sev = $v['severity'] ?? 'HIGH';
    printf(
        "user_id=%d  %s + %s  [%s/%s] — %s\n",
        $v['user_id'],
        $v['role_1'],
        $v['role_2'],
        $class,
        $sev,
        $v['description']
    );
}

echo str_repeat('-', 60) . "\n";
echo 'Total conflicts: ' . count($violations) . "\n";
exit(1);
