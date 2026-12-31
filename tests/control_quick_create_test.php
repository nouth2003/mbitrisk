<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/control_quick_create.php';

function qc_assert(bool $cond, string $msg): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$msg}\n");
        exit(1);
    }
    echo "OK: {$msg}\n";
}

qc_assert(control_quick_create_normalize_name('  Firewall-Policy! ') === 'firewall policy', 'normalize strips special chars');
qc_assert(control_quick_create_normalize_name('') === '', 'empty normalize');

echo "control_quick_create_test passed\n";
