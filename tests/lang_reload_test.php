<?php

declare(strict_types=1);

ob_start();
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['HTTPS'] = 'on';

require dirname(__DIR__) . '/includes/functions.php';
require dirname(__DIR__) . '/includes/api.php';

$before = $lang['SimulationPanel'] ?? 'MISSING';

session_name('SimpleRisk');
session_start();
$_SESSION['lang'] = 'en';
$_SESSION['access'] = 'granted';

$status = session_status();
simplerisk_reload_language();
$after = $lang['SimulationPanel'] ?? 'MISSING';

ob_end_clean();

fwrite(STDOUT, "before={$before}\n");
fwrite(STDOUT, 'session_status=' . $status . "\n");
fwrite(STDOUT, "after={$after}\n");

if ($after !== 'Risk Simulation') {
    fwrite(STDERR, "FAIL: expected English SimulationPanel after reload\n");
    exit(1);
}

fwrite(STDOUT, "OK: language reload applies session lang\n");
