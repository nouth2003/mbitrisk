#!/usr/bin/env php
<?php
/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

/**
 * Convert imported LI-based risks to CE_BASED scoring (batch or single).
 *
 * Usage:
 *   php scripts/convert_imported_risks_to_ce.php --dry-run
 *   php scripts/convert_imported_risks_to_ce.php --risk-id=2930
 *   php scripts/convert_imported_risks_to_ce.php --limit=50
 */

if (php_sapi_name() !== 'cli') {
    fwrite(STDERR, "CLI only.\n");
    exit(1);
}

$root = dirname(__DIR__);
chdir($root);

require_once $root . '/includes/config.php';
require_once $root . '/includes/functions.php';
require_once $root . '/includes/authenticate.php';
require_once $root . '/includes/risk_import_mode.php';
require_once $root . '/includes/risk_import_li_hybrid.php';

$dry_run = in_array('--dry-run', $argv, true);
$risk_id = 0;
$limit = 0;

foreach ($argv as $arg) {
    if (strpos($arg, '--risk-id=') === 0) {
        $risk_id = (int) substr($arg, strlen('--risk-id='));
    }
    if (strpos($arg, '--limit=') === 0) {
        $limit = max(0, (int) substr($arg, strlen('--limit=')));
    }
}

if (!risk_import_mode_schema_ready()) {
    fwrite(STDERR, "Import mode schema not ready.\n");
    exit(1);
}

$db = db_open();

if ($risk_id > 0) {
    $internal = risk_parse_input_id($risk_id);
    $ids = [$internal];
} else {
    $sql = "SELECT id FROM risks WHERE risk_mode = 'RISK_BASED' ORDER BY id ASC";
    if ($limit > 0) {
        $sql .= ' LIMIT ' . (int) $limit;
    }
    $ids = array_map('intval', $db->query($sql)->fetchAll(PDO::FETCH_COLUMN));
}

db_close($db);

$eligible = 0;
$converted = 0;
$failed = 0;

foreach ($ids as $internal) {
    if ($internal <= 0) {
        continue;
    }
    if (!risk_import_hybrid_can_convert_to_ce($internal)) {
        continue;
    }
    $eligible++;

    if ($dry_run) {
        echo "[dry-run] Would convert risk internal_id={$internal} (display " . (risk_get_display_id((int) $internal)) . ")\n";
        continue;
    }

    $result = convert_risk_to_ce_based($internal, 0);
    if (!empty($result['success'])) {
        $converted++;
        echo "OK internal_id={$internal}: " . ($result['message'] ?? 'converted') . "\n";
    } else {
        $failed++;
        echo "FAIL internal_id={$internal}: " . ($result['message'] ?? 'unknown error') . "\n";
    }
}

echo "\nSummary: eligible={$eligible}, converted={$converted}, failed={$failed}, dry_run=" . ($dry_run ? 'yes' : 'no') . "\n";
exit($failed > 0 ? 1 : 0);
