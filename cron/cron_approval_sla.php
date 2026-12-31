<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

if (php_sapi_name() !== 'cli') {
    exit(0);
}

require_once realpath(__DIR__ . '/../includes/functions.php');
require_once realpath(__DIR__ . '/../includes/config.php');
require_once realpath(__DIR__ . '/../vendor/autoload.php');
require_once realpath(__DIR__ . '/../includes/approval_workflow_engine.php');

if (!approval_workflow_engine_ready()) {
    write_debug_log_cli('Approval workflow engine not ready; skipping SLA check.');
    exit(0);
}

$result = check_sla();
write_debug_log_cli(
    'Approval SLA check complete. Breached: ' . (int)($result['breached'] ?? 0)
    . ', Escalated: ' . (int)($result['escalated'] ?? 0)
);
