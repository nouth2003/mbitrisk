<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * Backfill vendor_risk_items.seq_no and risk_code for existing rows.
 *
 * Usage (from repo root, adjust path to simplerisk root):
 *   php code-mbrisk/vrm/scripts/backfill_vendor_risk_item_risk_code.php
 *   php code-mbrisk/vrm/scripts/backfill_vendor_risk_item_risk_code.php --dry-run
 */

if (php_sapi_name() !== 'cli') {
    fwrite(STDERR, "CLI only.\n");
    exit(1);
}

$dryRun = in_array('--dry-run', $argv ?? [], true);

$root = realpath(__DIR__ . '/../..');
$config = $root . '/includes/config.php';
if (!is_readable($config)) {
    fwrite(STDERR, "config.php not found at {$config}\n");
    exit(1);
}

require_once $config;
require_once realpath(__DIR__ . '/../includes/vrm_risk_code.php');

$db = @mysqli_connect(DB_HOSTNAME, DB_USERNAME, DB_PASSWORD, DB_DATABASE, (int) DB_PORT);
if ($db === false) {
    fwrite(STDERR, 'DB connect failed: ' . mysqli_connect_error() . "\n");
    exit(1);
}

if (!vrm_vendor_risk_items_supports_risk_code($db)) {
    fwrite(STDERR, "Run migration add_vendor_risk_items_risk_code.sql first.\n");
    exit(1);
}

$assessments = [];
$res = mysqli_query($db, 'SELECT id FROM vendor_risk_assessments ORDER BY id ASC');
while ($res && ($row = mysqli_fetch_assoc($res))) {
    $assessments[] = (int) $row['id'];
}

$totalUpdated = 0;
$errors = 0;

foreach ($assessments as $assessmentId) {
    if ($dryRun) {
        $cntRes = mysqli_prepare(
            $db,
            'SELECT COUNT(*) AS c FROM vendor_risk_items WHERE assessment_id = ? AND (risk_code IS NULL OR risk_code = \'\' OR seq_no IS NULL)'
        );
        mysqli_stmt_bind_param($cntRes, 'i', $assessmentId);
        mysqli_stmt_execute($cntRes);
        $cntRow = mysqli_fetch_assoc(mysqli_stmt_get_result($cntRes));
        mysqli_stmt_close($cntRes);
        $need = (int) ($cntRow['c'] ?? 0);
        if ($need > 0) {
            fwrite(STDOUT, "[dry-run] assessment {$assessmentId}: would backfill {$need} item(s)\n");
            $totalUpdated += $need;
        }
        continue;
    }

    $result = vrm_backfill_risk_codes_for_assessment($db, $assessmentId);
    $updated = (int) ($result['updated'] ?? 0);
    if (!empty($result['message'])) {
        fwrite(STDERR, "assessment {$assessmentId}: {$result['message']}\n");
        ++$errors;
        continue;
    }
    if ($updated > 0) {
        fwrite(STDOUT, "assessment {$assessmentId}: backfilled {$updated} item(s)\n");
        $totalUpdated += $updated;
    }
}

fwrite(STDOUT, $dryRun
    ? "Dry run complete. Rows needing backfill: {$totalUpdated}\n"
    : "Backfill complete. Updated rows: {$totalUpdated}. Errors: {$errors}\n");

mysqli_close($db);
exit($errors > 0 ? 1 : 0);
