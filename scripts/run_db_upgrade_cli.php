<?php

declare(strict_types=1);

/**
 * CLI database upgrade (no web session). Run inside mbrisk-web container:
 *   php scripts/run_db_upgrade_cli.php
 */

if (php_sapi_name() !== 'cli') {
    fwrite(STDERR, "CLI only.\n");
    exit(1);
}

chdir(dirname(__DIR__));

require_once realpath(__DIR__ . '/../includes/functions.php');
require_once realpath(__DIR__ . '/../includes/upgrade.php');

$db_before = current_version('db');
$app = current_version('app');

echo "App version: {$app}\n";
echo "DB version before: {$db_before}\n";

if ($db_before === $app) {
    echo "Database already at app version.\n";
    exit(0);
}

upgrade_database();

$db_after = current_version('db');
echo "DB version after: {$db_after}\n";

exit($db_after === $app ? 0 : 1);
