<?php

declare(strict_types=1);

/**
 * DB integration: stateful consistency on live mbriskdata (uses Docker .env / config.php).
 *
 * Run:
 *   docker exec mbrisk-web php /var/www/simplerisk/tests/ce_risk_stateful_db_integration_test.php
 */

$root = dirname(__DIR__);
require_once $root . '/includes/functions.php';
require_once $root . '/includes/ce_risk_scoring.php';
require_once $root . '/includes/ce_hybrid_scoring.php';
require_once $root . '/includes/ce_target_policy.php';

$failures = 0;

function db_assert(bool $cond, string $label): void
{
    global $failures;
    if ($cond) {
        echo "PASS: {$label}\n";

        return;
    }
    echo "FAIL: {$label}\n";
    $failures++;
}

function check_scores_invariants(array $scores, string $ctx): void
{
    $inh = (float) ($scores['inherent']['score_display'] ?? $scores['inherent']['score'] ?? 0);
    $cur = (float) ($scores['current']['score_display'] ?? $scores['current']['score'] ?? 0);
    $tgt = (float) ($scores['target']['score_display'] ?? $scores['target']['score'] ?? 0);
    $audit = (array) ($scores['audit'] ?? []);
    $ce_cur_l = (float) ($audit['CE_current_L'] ?? $scores['current']['CE_L'] ?? 0);
    $ce_tgt_l = (float) ($audit['CE_target_L'] ?? $scores['target']['CE_total_L'] ?? $scores['target']['CE_L'] ?? 0);
    $ce_inc_l = (float) ($audit['CE_incremental_L'] ?? $scores['target']['CE_incremental_L'] ?? 0);

    db_assert($cur <= $inh + 0.0001, "{$ctx}: current ≤ inherent");
    db_assert($tgt <= $cur + 0.0001, "{$ctx}: target ≤ current");
    if (abs($ce_inc_l) < 1e-9) {
        db_assert(abs($tgt - $cur) < 0.0001, "{$ctx}: ΔCE_L=0 → target score = current");
        db_assert(abs($ce_tgt_l - $ce_cur_l) < 0.0001, "{$ctx}: ΔCE_L=0 → CE_target_L = CE_current_L");
    }
}

echo "=== DB Integration (mbriskdata via app config) ===\n";

$db = db_open();
$rows = $db->query('
    SELECT rs.id AS internal_id, ' . risk_sql_display_id_expr('rs.id') . ' AS display_id,
           (SELECT COUNT(*) FROM risk_control_effectiveness r WHERE r.risk_id = rs.id AND r.status = \'current\') AS cur_n,
           (SELECT COUNT(*) FROM risk_control_effectiveness r WHERE r.risk_id = rs.id AND r.status = \'planned\') AS plan_n
    FROM risk_scoring rs
    ORDER BY plan_n DESC, cur_n DESC
    LIMIT 20
')->fetchAll(PDO::FETCH_ASSOC);
db_close($db);

db_assert($rows !== [], 'DB has risk_scoring rows');

foreach ($rows as $row) {
    $displayId = (int) $row['display_id'];
    $internalId = (int) $row['internal_id'];
    $ctx = "risk #{$displayId}";

    $scores = get_risk_scores($displayId);
    if ($scores === false) {
        db_assert(false, "{$ctx}: get_risk_scores returned data");
        continue;
    }

    $loaded = ce_load_control_effectiveness($internalId);
    $resolved = ce_hybrid_resolve_controls_for_scoring($internalId);

    $db_planned_ids = array_map(static fn ($r) => (int) ($r['control_id'] ?? 0), $loaded['planned']);
    $resolved_planned_ids = array_map(static fn ($r) => (int) ($r['control_id'] ?? 0), $resolved['planned']);
    $missing_in_hybrid = array_values(array_diff($db_planned_ids, $resolved_planned_ids));

    $payload = [
        'risk_id' => $displayId,
        'inherent' => [
            'L' => (int) ($scores['inherent']['L'] ?? 0),
            'I' => (int) ($scores['inherent']['I'] ?? 0),
            'score' => (float) ($scores['inherent']['score_display'] ?? $scores['inherent']['score'] ?? 0),
        ],
        'current' => [
            'L' => (int) ($scores['current']['L'] ?? 0),
            'I' => (int) ($scores['current']['I'] ?? 0),
            'score' => (float) ($scores['current']['score_display'] ?? $scores['current']['score'] ?? 0),
            'CE_L' => (float) ($scores['audit']['CE_current_L'] ?? 0),
            'CE_I' => (float) ($scores['audit']['CE_current_I'] ?? 0),
        ],
        'target' => [
            'L' => (int) ($scores['target']['L'] ?? 0),
            'I' => (int) ($scores['target']['I'] ?? 0),
            'score' => (float) ($scores['target']['score_display'] ?? $scores['target']['score'] ?? 0),
            'CE_incremental_L' => (float) ($scores['audit']['CE_incremental_L'] ?? 0),
            'CE_incremental_I' => (float) ($scores['audit']['CE_incremental_I'] ?? 0),
            'CE_target_L' => (float) ($scores['audit']['CE_target_L'] ?? 0),
            'CE_target_I' => (float) ($scores['audit']['CE_target_I'] ?? 0),
            'source' => (string) ($scores['target']['source'] ?? ''),
        ],
        'controls' => [
            'current_db' => count($loaded['current']),
            'planned_db' => count($loaded['planned']),
            'hybrid_active' => !empty($resolved['current']) || !empty($resolved['planned']),
            'planned_db_ids' => $db_planned_ids,
            'hybrid_planned_ids' => $resolved_planned_ids,
            'planned_missing_from_hybrid' => $missing_in_hybrid,
        ],
    ];

    echo "\n--- {$ctx} ---\n";
    echo json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n";

    check_scores_invariants($scores, $ctx);

    if ($missing_in_hybrid !== []) {
        db_assert(false, "{$ctx}: TEST06 all planned DB controls present in hybrid resolver");
    } else {
        db_assert(true, "{$ctx}: TEST06 planned controls inherited in hybrid (or none)");
    }

    $ce_inc = (float) ($scores['audit']['CE_incremental_L'] ?? 0);
    $ce_inc_i = (float) ($scores['audit']['CE_incremental_I'] ?? 0);
    if (abs($ce_inc) < 1e-9 && abs($ce_inc_i) < 1e-9 && (int) $row['plan_n'] > 0) {
        $cur_s = (float) ($scores['current']['score'] ?? 0);
        $tgt_s = (float) ($scores['target']['score'] ?? 0);
        db_assert(abs($tgt_s - $cur_s) < 0.0001, "{$ctx}: TEST04 ΔCE=0 with planned rows → target=current");
    }
}

echo "\n";
if ($failures === 0) {
    echo "All DB integration checks passed.\n";
    exit(0);
}

echo "{$failures} DB integration check(s) FAILED.\n";
exit(1);
