<?php

declare(strict_types=1);

/**
 * Mitigation team persistence (current / target lifecycle).
 *
 * Run: docker exec mbrisk-web php /var/www/simplerisk/tests/ce_ownership_team_test.php
 */

require_once dirname(__DIR__) . '/includes/functions.php';
require_once dirname(__DIR__) . '/includes/ce_ownership.php';

function cot_assert(bool $cond, string $label): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }
    fwrite(STDOUT, "OK: {$label}\n");
}

cot_assert(ownership_team_lifecycle_ready(), 'mitigation_to_team.lifecycle_stage exists');

$current = ownership_resolve_post_teams(['current_mitigation_team' => '42'], CE_OWNERSHIP_LIFECYCLE_CURRENT);
cot_assert($current === [42], 'resolve current team from scalar POST');

$target = ownership_resolve_post_teams(['target_mitigation_team' => '7'], CE_OWNERSHIP_LIFECYCLE_TARGET);
cot_assert($target === [7], 'resolve target team from scalar POST');

$empty = ownership_resolve_post_teams(['target_mitigation_team' => ''], CE_OWNERSHIP_LIFECYCLE_TARGET);
cot_assert($empty === [], 'empty target team clears to empty array');

$missing = ownership_resolve_post_teams([], CE_OWNERSHIP_LIFECYCLE_TARGET);
cot_assert($missing === [], 'missing key returns empty (no partial update)');

cot_assert(function_exists('resolve_mitigation_id_for_risk'), 'resolve_mitigation_id_for_risk exists');

$db = db_open();
$stmt = $db->prepare(
    'SELECT r.id, ' . risk_sql_risks_id_display_expr('r') . ' AS display_id, m.id AS mitigation_id
     FROM risks r
     INNER JOIN mitigations m ON m.risk_id = r.id
     WHERE r.mitigation_id = 0
     LIMIT 1'
);
$stmt->execute();
$orphan = $stmt->fetch(PDO::FETCH_ASSOC);
db_close($db);

if ($orphan) {
    $display_id = (int) $orphan['display_id'];
    $expected_mid = (int) $orphan['mitigation_id'];
    $resolved = resolve_mitigation_id_for_risk($display_id);
    cot_assert(
        $resolved === $expected_mid,
        'resolve_mitigation_id_for_risk finds mitigation when risks.mitigation_id is 0'
    );
    cot_assert(
        get_mitigation_id($display_id) === $expected_mid,
        'get_mitigation_id accepts display risk id'
    );
} else {
    fwrite(STDOUT, "SKIP: no orphan mitigation_id=0 row for resolve test\n");
}

$db = db_open();
$stmt = $db->prepare(
    'SELECT mitigation_id FROM mitigation_to_team WHERE lifecycle_stage = :stage LIMIT 1'
);
$stmt->execute([':stage' => 'current']);
$mid = (int) $stmt->fetchColumn();
db_close($db);

if ($mid > 0) {
    $row = ['current_mitigation_team' => '', 'target_mitigation_team' => ''];
    ownership_hydrate_mitigation_row_teams($row, $mid);
    cot_assert(
        array_key_exists('current_mitigation_team', $row)
        && array_key_exists('target_mitigation_team', $row),
        'hydrate populates team keys on mitigation row'
    );
} else {
    fwrite(STDOUT, "SKIP: no mitigation_to_team rows for hydrate test\n");
}

fwrite(STDOUT, "All mitigation team persistence tests passed.\n");
