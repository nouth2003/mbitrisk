#!/usr/bin/env php
<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

/**
 * Phase 2B — pseudo control decomposition CLI runner.
 *
 * Usage:
 *   php run_pseudo_decompose.php [options]
 *
 * Options:
 *   --dry-run              Compute plans, print JSON, do not write to DB
 *   --risk-id=N            Process only this single risk_scoring.id
 *   --batch-size=N         Risks per progress log line (default: 50)
 *   --limit=N              Process at most N risks
 *   --offset=N             Skip first N eligible risks
 *   --min-oce=0.01         Skip risks where both OCE_L and OCE_I are below this (default: 0.01)
 *   --audit                Audit decomposed risks for CE drift (no write)
 *   --verbose              Print per-risk control plan in dry-run mode
 *   --help                 Show this help
 */

if (php_sapi_name() !== 'cli') {
    exit('CLI only');
}

require_once realpath(__DIR__ . '/../includes/functions.php');
require_once realpath(__DIR__ . '/../includes/ce_pseudo_decompose.php');

// ---------------------------------------------------------------------------
// Parse arguments
// ---------------------------------------------------------------------------
$args = array_slice($argv, 1);

$opts = [
    'dry_run'    => false,
    'audit'      => false,
    'verbose'    => false,
    'risk_id'    => 0,
    'batch_size' => 50,
    'limit'      => 0,
    'offset'     => 0,
    'min_oce'    => 0.01,
    'user_id'    => 0,
];

foreach ($args as $arg) {
    if ($arg === '--dry-run')       { $opts['dry_run']    = true;  continue; }
    if ($arg === '--audit')         { $opts['audit']      = true;  continue; }
    if ($arg === '--verbose')       { $opts['verbose']    = true;  continue; }
    if ($arg === '--help')          { fwrite(STDOUT, _help()); exit(0); }
    if (preg_match('/^--risk-id=(\d+)$/', $arg, $m))    { $opts['risk_id']    = (int) $m[1]; continue; }
    if (preg_match('/^--batch-size=(\d+)$/', $arg, $m)) { $opts['batch_size'] = (int) $m[1]; continue; }
    if (preg_match('/^--limit=(\d+)$/', $arg, $m))      { $opts['limit']      = (int) $m[1]; continue; }
    if (preg_match('/^--offset=(\d+)$/', $arg, $m))     { $opts['offset']     = (int) $m[1]; continue; }
    if (preg_match('/^--min-oce=([0-9.]+)$/', $arg, $m)){ $opts['min_oce']    = (float) $m[1]; continue; }
    fwrite(STDERR, "Unknown argument: {$arg}\n");
    exit(1);
}

// ---------------------------------------------------------------------------
// Logger
// ---------------------------------------------------------------------------
$opts['log'] = static function (string $line): void {
    fwrite(STDOUT, $line . PHP_EOL);
};

// ---------------------------------------------------------------------------
// Audit mode
// ---------------------------------------------------------------------------
if ($opts['audit']) {
    fwrite(STDOUT, "=== Phase 2B — Post-decomposition audit ===" . PHP_EOL);
    $failed = ce_decompose_audit($opts['limit'] > 0 ? $opts['limit'] : 0);
    if (empty($failed)) {
        fwrite(STDOUT, "Audit OK: 0 drift risks after decomposition." . PHP_EOL);
        exit(0);
    }

    fwrite(STDOUT, "DRIFT DETECTED on " . count($failed) . " risks:" . PHP_EOL);
    foreach ($failed as $f) {
        fwrite(STDOUT, "  risk=" . $f['risk_id'] . "  " . $f['error'] . PHP_EOL);
    }
    exit(1);
}

// ---------------------------------------------------------------------------
// Dry-run or live run
// ---------------------------------------------------------------------------
$mode_label = $opts['dry_run'] ? 'DRY RUN' : 'LIVE';
fwrite(STDOUT, "=== Phase 2B — Pseudo control decomposition ===" . PHP_EOL);
fwrite(STDOUT, "Mode: {$mode_label}" . PHP_EOL);

if ($opts['risk_id'] > 0) {
    fwrite(STDOUT, "Single risk: {$opts['risk_id']}" . PHP_EOL);
}

$result = ce_decompose_run($opts);

// Verbose: print plan for dry-run
if ($opts['dry_run'] && $opts['verbose']) {
    $pseudo_id = $result['pseudo_control_id'] ?? 0;
    $risks = ce_decompose_fetch_risks($pseudo_id, $opts);
    foreach ($risks as $risk) {
        $one = ce_decompose_process_one($risk, $pseudo_id, $opts);
        fwrite(STDOUT, json_encode($one, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . PHP_EOL);
    }
}

fwrite(STDOUT, json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . PHP_EOL);
exit($result['ok'] ? 0 : 1);

// ---------------------------------------------------------------------------
function _help(): string
{
    return <<<'TXT'
Phase 2B — AI-assisted pseudo control decomposition

Usage:
  php run_pseudo_decompose.php [options]

Options:
  --dry-run              Compute plans, print JSON, do not write to DB
  --risk-id=N            Process only risk_scoring.id = N
  --batch-size=N         Risks per progress log line (default: 50)
  --limit=N              Process at most N risks
  --offset=N             Skip first N eligible risks
  --min-oce=0.xx         Skip risks where both OCE_L and OCE_I < threshold (default: 0.01)
  --audit                Check all decomposed risks for drift
  --verbose              Print per-risk control plan in dry-run mode
  --help                 Show this help

Examples:
  # Preview first 5 risks (verbose plan)
  php run_pseudo_decompose.php --dry-run --limit=5 --verbose

  # Process a single risk
  php run_pseudo_decompose.php --risk-id=5155

  # Full batch
  php run_pseudo_decompose.php --batch-size=50

  # Post-run audit
  php run_pseudo_decompose.php --audit

TXT;
}
