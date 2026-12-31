<?php

declare(strict_types=1);

/**
 * CE event queue worker (P6.3.2C).
 *
 * Run: docker exec mbrisk-web php /var/www/simplerisk/scripts/ce_event_worker.php
 */

if (php_sapi_name() !== 'cli') {
    fwrite(STDERR, "CLI only.\n");
    exit(1);
}

chdir(dirname(__DIR__));

require_once realpath(__DIR__ . '/../includes/functions.php');
require_once realpath(__DIR__ . '/../includes/ce_event_dispatcher.php');

$limit = (int) ($argv[1] ?? 100);
$processed = ce_event_queue_process_batch($limit);

echo "Processed {$processed} CE event(s).\n";
exit(0);
