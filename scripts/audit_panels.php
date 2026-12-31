#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * CLI panel audit — php scripts/audit_panels.php --risk=2905 --tab=mitigation_risk --mode=edit
 */

require_once dirname(__DIR__) . '/includes/functions.php';
require_once dirname(__DIR__) . '/includes/ce_panel_audit.php';

$opts = getopt('', ['risk:', 'tab::', 'mode::', 'json']);
$risk_id = (int) ($opts['risk'] ?? 0);
$tab = (string) ($opts['tab'] ?? 'mitigation_risk');
$mode = (string) ($opts['mode'] ?? 'view');

if ($risk_id <= 0) {
    fwrite(STDERR, "Usage: php scripts/audit_panels.php --risk=ID [--tab=mitigation_risk|target_risk] [--mode=view|edit]\n");
    exit(1);
}

$GLOBALS['ce_panel_audit_force'] = true;
$result = ce_panel_audit($risk_id, $tab, $mode);

if (!empty($opts['json'])) {
    echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n";
    exit(empty($result['ok']) ? 1 : 0);
}

echo "Panel audit risk={$risk_id} tab={$tab} mode={$mode}\n";
if (!empty($result['guard_mismatch'])) {
    echo "GUARD MISMATCH\n";
}
foreach ($result['panels'] ?? [] as $panel => $row) {
    $flag = 'OK';
    if (!empty($row['reason'])) {
        $flag = (string) $row['reason'];
    }
    echo sprintf("  %-32s rendered=%s visible=%s enabled=%s %s\n",
        $panel,
        !empty($row['rendered']) ? 'Y' : 'N',
        !empty($row['visible']) ? 'Y' : 'N',
        !empty($row['enabled']) ? 'Y' : 'N',
        $flag
    );
}
exit(0);
