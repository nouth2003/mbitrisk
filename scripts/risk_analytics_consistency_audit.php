<?php

declare(strict_types=1);

/**
 * Risk analytics consistency audit — inherent vs residual vs gap vs dominant type.
 *
 * Usage: php scripts/risk_analytics_consistency_audit.php [--limit=N] [--json]
 */

if (php_sapi_name() !== 'cli') {
    fwrite(STDERR, "CLI only.\n");
    exit(1);
}

ini_set('memory_limit', '768M');

$root = dirname(__DIR__);
require_once $root . '/includes/config.php';
require_once $root . '/includes/functions.php';
require_once $root . '/includes/ce_risk_scoring.php';
require_once $root . '/includes/ce_target_gap_engine.php';
require_once $root . '/includes/risk_level_method.php';

$limit = 0;
$as_json = false;
foreach ($argv as $arg) {
    if (preg_match('/^--limit=(\d+)$/', $arg, $m)) {
        $limit = (int) $m[1];
    }
    if ($arg === '--json') {
        $as_json = true;
    }
}

const GAP_PCT_THRESHOLD = 0.90;
const INHERENT_HIGH = 12;
const RESIDUAL_LOW_RULE1 = 4;
const RESIDUAL_LOW_RULE2 = 2;
const AXIS_IMPROVE_SIGNIFICANT = 2;
const AXIS_IMPROVE_ASYMMETRY = 2;

/**
 * @return list<array<string, mixed>>
 */
function risk_consistency_audit_run(int $limit = 0): array
{
    $db = db_open();
    $sql = "SELECT r.id AS internal_id, r.status
            FROM risks r
            WHERE r.status IS NULL OR r.status <> 'Closed'
            ORDER BY r.id ASC";
    if ($limit > 0) {
        $sql .= ' LIMIT ' . $limit;
    }
    $rows = $db->query($sql)->fetchAll(PDO::FETCH_ASSOC) ?: [];
    db_close($db);

    $findings = [];

    foreach ($rows as $row) {
        $internal = (int) ($row['internal_id'] ?? 0);
        if ($internal <= 0) {
            continue;
        }

        $display = function_exists('get_display_risk_id')
            ? (int) get_display_risk_id($internal)
            : $internal;

        $gap = get_risk_target_gap($internal);
        if ($gap === false) {
            continue;
        }

        $has_target = ((float) ($gap['ce_target']['L'] ?? 0) > 0)
            || ((float) ($gap['ce_target']['I'] ?? 0) > 0)
            || ((float) ($gap['ce_target']['total'] ?? 0) > 0);
        if (!$has_target) {
            continue;
        }

        $scores = get_risk_scores($display);
        if (!is_array($scores)) {
            continue;
        }

        $inherent = (int) round((float) ($scores['inherent']['score_display'] ?? $scores['inherent']['score'] ?? 0));
        $residual = (int) round((float) ($scores['current']['score_display'] ?? $scores['current']['score'] ?? 0));
        $gap_pct = (float) ($gap['gap']['total_pct'] ?? 0);
        $gap_l = (float) ($gap['gap']['L'] ?? 0);
        $gap_i = (float) ($gap['gap']['I'] ?? 0);

        $dominant = abs($gap_l - $gap_i) < 1e-6
            ? 'balanced'
            : ($gap_l > $gap_i ? 'likelihood' : 'impact');

        $level = get_risk_level_name_for_scoring($scores, 'current');
        $level_norm = strtoupper(trim($level));

        $inh_l = (int) ($scores['inherent']['L'] ?? 0);
        $inh_i = (int) ($scores['inherent']['I'] ?? 0);
        $cur_l = (int) ($scores['current']['L'] ?? 0);
        $cur_i = (int) ($scores['current']['I'] ?? 0);
        $l_improve = $inh_l - $cur_l;
        $i_improve = $inh_i - $cur_i;

        $ce_cur_l = (float) ($gap['ce_current']['L'] ?? 0);
        $ce_cur_i = (float) ($gap['ce_current']['I'] ?? 0);
        $ce_tgt_l = (float) ($gap['ce_target']['L'] ?? 0);
        $ce_tgt_i = (float) ($gap['ce_target']['I'] ?? 0);

        // Rule 1: large reduction but high gap
        if ($inherent >= INHERENT_HIGH && $residual <= RESIDUAL_LOW_RULE1 && $gap_pct >= GAP_PCT_THRESHOLD) {
            $findings[] = risk_consistency_finding(
                $display,
                'Gap inconsistency',
                sprintf(
                    'Inherent score %d reduced to residual %d (≥%.0f%% reduction) yet gap remains %.0f%% toward target.',
                    $inherent,
                    $residual,
                    $inherent > 0 ? ((($inherent - $residual) / $inherent) * 100) : 0,
                    $gap_pct * 100
                ),
                ['Gap formula incorrect', 'Residual risk calculation error', 'Control effectiveness not updated'],
                ['Recompute gap %', 'Recalculate residual risk', 'Re-evaluate control effectiveness (CE_L / CE_I)']
            );
        }

        // Rule 2: very low residual but CRITICAL level
        if ($residual <= RESIDUAL_LOW_RULE2 && ($level_norm === 'CRITICAL' || str_contains($level_norm, 'CRITICAL'))) {
            $findings[] = risk_consistency_finding(
                $display,
                'Risk level inconsistency',
                sprintf(
                    'Residual score is %d (very low) but risk level is classified as %s.',
                    $residual,
                    $level !== '' ? $level : 'CRITICAL'
                ),
                ['Residual risk calculation error', 'Dominant classification logic flawed'],
                ['Recalculate residual risk', 'Reclassify dominant type']
            );
        }

        // Rule 3: balanced dominant but asymmetric axis improvement
        $l_sig = $l_improve >= AXIS_IMPROVE_SIGNIFICANT;
        $i_sig = $i_improve >= AXIS_IMPROVE_SIGNIFICANT;
        $asymmetric = abs($l_improve - $i_improve) >= AXIS_IMPROVE_ASYMMETRY;
        if ($dominant === 'balanced' && $asymmetric && ($l_sig || $i_sig)) {
            $better = $l_improve > $i_improve ? 'Likelihood' : 'Impact';
            $findings[] = risk_consistency_finding(
                $display,
                'Dominant mismatch',
                sprintf(
                    'Dominant type is Balanced (gap L=%.3f, I=%.3f) but %s improved significantly (L: %d→%d, I: %d→%d).',
                    $gap_l,
                    $gap_i,
                    $better,
                    $inh_l,
                    $cur_l,
                    $inh_i,
                    $cur_i
                ),
                ['Dominant classification logic flawed', 'Control effectiveness not updated'],
                ['Reclassify dominant type', 'Re-evaluate control effectiveness (CE_L / CE_I)']
            );
        }

        // Strict extra: residual score low vs gap status critical
        $status = (string) ($gap['status'] ?? '');
        if ($residual <= RESIDUAL_LOW_RULE1 && $status === 'critical_gap' && $gap_pct < 0.5) {
            $findings[] = risk_consistency_finding(
                $display,
                'Gap inconsistency',
                sprintf(
                    'Gap status is critical_gap but residual score is only %d and gap %% is %.0f%% — score and CE residual gap disagree.',
                    $residual,
                    $gap_pct * 100
                ),
                ['Gap formula incorrect', 'Residual risk calculation error'],
                ['Recompute gap %', 'Recalculate residual risk']
            );
        }
    }

    return $findings;
}

/**
 * @param list<string> $root_causes
 * @param list<string> $actions
 * @return array<string, mixed>
 */
function risk_consistency_finding(
    int $risk_id,
    string $issue_type,
    string $explanation,
    array $root_causes,
    array $actions
): array {
    return [
        'risk_id' => $risk_id,
        'issue_type' => $issue_type,
        'explanation' => $explanation,
        'likely_root_cause' => array_values(array_unique($root_causes)),
        'recommended_action' => array_values(array_unique($actions)),
    ];
}

/**
 * @param list<array<string, mixed>> $findings
 * @return array<string, mixed>
 */
function risk_consistency_summary(int $total_analyzed, array $findings): array
{
    $by_type = [
        'Gap inconsistency' => 0,
        'Risk level inconsistency' => 0,
        'Dominant mismatch' => 0,
    ];
    $root_totals = [];
    foreach ($findings as $f) {
        $t = (string) ($f['issue_type'] ?? '');
        if (isset($by_type[$t])) {
            $by_type[$t]++;
        }
        foreach ((array) ($f['likely_root_cause'] ?? []) as $rc) {
            $root_totals[$rc] = ($root_totals[$rc] ?? 0) + 1;
        }
    }

    arsort($root_totals);
    $top_cause = array_key_first($root_totals) ?: 'None identified';
    $pct = $total_analyzed > 0 ? round((count($findings) / $total_analyzed) * 100, 1) : 0.0;

    $systemic = 'No material inconsistencies detected.';
    if ($by_type['Gap inconsistency'] > 0 && ($root_totals['Gap formula incorrect'] ?? 0) >= ($root_totals['Control effectiveness not updated'] ?? 0)) {
        $systemic = 'Residual risk scores and CE-based gap % frequently diverge — the gap formula or residual CE inputs may be out of sync with displayed scores.';
    } elseif ($by_type['Risk level inconsistency'] > 0) {
        $systemic = 'Risk level labels are not aligned with computed residual scores; level classification may be using stale or mismatched L/I inputs.';
    } elseif ($by_type['Dominant mismatch'] > 0) {
        $systemic = 'Balanced dominant typing masks asymmetric control improvement on one axis; dominant classification thresholds may be too loose.';
    } elseif (count($findings) > 0) {
        $systemic = 'Multiple scoring dimensions disagree; prioritize recalculating residual scores and refreshing CE_L/CE_I before portfolio decisions.';
    }

    return [
        'total_risks_analyzed' => $total_analyzed,
        'inconsistent_risks' => count($findings),
        'inconsistency_pct' => $pct,
        'by_issue_type' => $by_type,
        'root_cause_counts' => $root_totals,
        'key_systemic_issue' => $systemic,
    ];
}

// Count analyzable risks
$db = db_open();
$count_sql = "SELECT COUNT(*) FROM risks r
              INNER JOIN risk_scoring rs ON rs.id = r.id
              WHERE (r.status IS NULL OR r.status <> 'Closed')";
$total = (int) $db->query($count_sql)->fetchColumn();
db_close($db);

$findings = risk_consistency_audit_run($limit);
$unique_risks = [];
foreach ($findings as $f) {
    $unique_risks[(int) $f['risk_id']] = true;
}
$summary = risk_consistency_summary($limit > 0 ? min($limit, $total) : $total, $findings);

$report = [
    'generated_at' => date('c'),
    'summary' => $summary,
    'inconsistent_risks' => $findings,
];

if ($as_json) {
    echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
    exit(0);
}

echo "=== Risk Analytics Consistency Audit ===\n\n";
echo "Total risks analyzed: {$summary['total_risks_analyzed']}\n";
echo "Inconsistent findings: {$summary['inconsistent_risks']} ({$summary['inconsistency_pct']}%)\n\n";
echo "By issue type:\n";
foreach ($summary['by_issue_type'] as $type => $n) {
    echo "  - {$type}: {$n}\n";
}
echo "\nKey systemic issue:\n  {$summary['key_systemic_issue']}\n\n";

if ($findings === []) {
    echo "No inconsistencies flagged.\n";
    exit(0);
}

echo "--- Inconsistent Risks ---\n\n";
foreach ($findings as $f) {
    echo "Risk ID: {$f['risk_id']}\n";
    echo "Issue: {$f['issue_type']}\n";
    echo "Explanation: {$f['explanation']}\n";
    echo 'Root cause: ' . implode('; ', (array) $f['likely_root_cause']) . "\n";
    echo 'Action: ' . implode('; ', (array) $f['recommended_action']) . "\n\n";
}

exit(0);
