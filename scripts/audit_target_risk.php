<?php

declare(strict_types=1);

/**
 * Phase 1 audit — Target Risk L/I vs CE pipeline drift report.
 *
 * Usage:
 *   php scripts/audit_target_risk.php [--limit=N] [--output=/tmp/target_risk_audit.md]
 */

if (php_sapi_name() !== 'cli') {
    fwrite(STDERR, "CLI only.\n");
    exit(1);
}

chdir(dirname(__DIR__));
require_once realpath(__DIR__ . '/../includes/functions.php');
require_once realpath(__DIR__ . '/../includes/ce_target_li_migration.php');

$output = '/tmp/target_risk_audit.md';
$limit = 0;
foreach ($argv as $arg) {
    if (preg_match('/^--limit=(\d+)$/', $arg, $m)) {
        $limit = (int) $m[1];
    }
    if (preg_match('/^--output=(.+)$/', $arg, $m)) {
        $output = $m[1];
    }
}

$audit = ce_target_li_audit_all(['limit' => $limit]);

$lines = [];
$lines[] = '# Target Risk Audit — L/I vs CE Pipeline';
$lines[] = '';
$lines[] = 'Generated: ' . date('c');
$lines[] = '';
$lines[] = '## Summary';
$lines[] = '';
$lines[] = '- Total risks scanned: **' . (int) $audit['total'] . '**';
$lines[] = '- Score mismatches (|delta| > 0.01): **' . count($audit['mismatches']) . '**';
$lines[] = '';

$needs = 0;
$planned = 0;
$migrated = 0;
foreach ($audit['rows'] as $r) {
    if (!empty($r['needs_migration'])) {
        $needs++;
    }
    if (($r['planned_controls'] ?? 0) > 0) {
        $planned++;
    }
    if (($r['ce_source'] ?? '') === 'migrated_manual') {
        $migrated++;
    }
}
$lines[] = '- `ce_source=migrated_manual`: **' . $migrated . '**';
$lines[] = '- Risks with planned controls: **' . $planned . '**';
$lines[] = '- Candidates for L/I→CE migration: **' . $needs . '**';
$lines[] = '';

$lines[] = '## Schema notes';
$lines[] = '';
$lines[] = '| Table | Target-related columns |';
$lines[] = '|-------|------------------------|';
$lines[] = '| `risk_scoring` | `target_likelihood`, `target_impact`, `target_risk`, `ce_l_target`, `ce_i_target`, `ce_source` |';
$lines[] = '| `risk_control_effectiveness` | `effectiveness_likelihood`, `effectiveness_impact`, `status` (current/planned) |';
$lines[] = '| `framework_controls` | `short_name`, `long_name`, `control_number` |';
$lines[] = '';

$lines[] = '## Code paths using target_likelihood';
$lines[] = '';
$lines[] = '- `includes/ce_risk_scoring.php` — `get_risk_scores()`, `ce_get_risk_scores_compute()`, manual override';
$lines[] = '- `includes/ce_risk_scoring_v2.php` — `v2_build_scores_package()`, `persist_risk_scores_v2()`';
$lines[] = '- `includes/ce_manual_target_to_ce.php` — `ce_resolve_target_ce_for_scoring()` (migrated_manual fallback)';
$lines[] = '- `includes/display.php` — `view_score_html()` via `get_risk_scores()`';
$lines[] = '- `management/view.php` — overview tab target display';
$lines[] = '';

if ($audit['mismatches'] !== []) {
    $lines[] = '## Mismatched risks';
    $lines[] = '';
    $lines[] = '| risk_id | code | L×I score | CE score | delta | ce_source | planned |';
    $lines[] = '|--------:|------|----------:|---------:|------:|-----------|--------:|';
    foreach ($audit['mismatches'] as $m) {
        $lines[] = sprintf(
            '| %d | %s | %s | %s | %s | %s | %d |',
            (int) ($m['risk_id'] ?? 0),
            (string) ($m['risk_code'] ?? ''),
            $m['score_li'] !== null ? (string) $m['score_li'] : '—',
            $m['score_ce'] !== null ? (string) $m['score_ce'] : '—',
            $m['delta'] !== null ? (string) $m['delta'] : '—',
            (string) ($m['ce_source'] ?? ''),
            (int) ($m['planned_controls'] ?? 0)
        );
    }
    $lines[] = '';
}

$lines[] = '## Migration candidates (no planned controls, migrated_manual L/I)';
$lines[] = '';
$lines[] = '| risk_id | code | target L/I | stored target | ce_L | ce_I |';
$lines[] = '|--------:|------|------------|-------------:|-----:|-----:|';
foreach ($audit['rows'] as $r) {
    if (empty($r['needs_migration'])) {
        continue;
    }
    $lines[] = sprintf(
        '| %d | %s | %d×%d | %s | %s | %s |',
        (int) ($r['risk_id'] ?? 0),
        (string) ($r['risk_code'] ?? ''),
        (int) ($r['target_L'] ?? 0),
        (int) ($r['target_I'] ?? 0),
        (string) ($r['stored_target'] ?? ''),
        (string) ($r['migrated_ce_L'] ?? '—'),
        (string) ($r['migrated_ce_I'] ?? '—')
    );
}

$report = implode("\n", $lines) . "\n";
file_put_contents($output, $report);

echo "Audit written to {$output}\n";
echo "Total: {$audit['total']}, mismatches: " . count($audit['mismatches']) . ", migration candidates: {$needs}\n";

exit(0);
