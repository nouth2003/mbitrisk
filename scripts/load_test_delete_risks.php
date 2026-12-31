<?php

/**
 * Phase 7 representative-scale Delete Risks query load test.
 *
 * Runs ONLY against mbrisk_test123. Seeds 100k synthetic Risks, measures the
 * count/page/deep-page/keyset queries, and resets the test DB.
 *
 * Usage:
 *   docker exec -e DB_DATABASE=mbrisk_test123 mbrisk-web \
 *     php /var/www/simplerisk/scripts/load_test_delete_risks.php
 */

declare(strict_types=1);

require_once realpath(__DIR__ . '/../tests/test_db_bootstrap.php');
require_once realpath(__DIR__ . '/../includes/org_scope.php');

test_db_guard();
if (DB_DATABASE !== 'mbrisk_test123') {
    fwrite(STDERR, "Refusing scale test outside mbrisk_test123.\n");
    exit(1);
}

$scale = 100000;
$block = 800001;
$firstCenter = 800002;
$firstTeam = 800101;
$teamCount = 100;
$centerCount = 10;

echo "Phase 7 scale test: seeding {$scale} synthetic Risks in " . DB_DATABASE . "\n";
test_db_reset();

$db = db_open();
try {
    $db->exec("INSERT INTO centers (id, name, unit_type, parent_center_id, prefix) VALUES ({$block}, 'PHASE7 BLOCK', 'BLOCK', NULL, 'P7BLK')");
    $db->exec("
        INSERT INTO centers (id, name, unit_type, parent_center_id, prefix)
        SELECT {$firstCenter} + seq - 1,
               CONCAT('PHASE7 CENTER ', seq),
               'CENTER',
               {$block},
               CONCAT('P7C', LPAD(seq, 2, '0'))
        FROM seq_1_to_{$centerCount}
    ");
    $db->exec("
        INSERT INTO team (value, name, center_id)
        SELECT {$firstTeam} + seq - 1,
               CONCAT('PHASE7 TEAM ', seq),
               {$firstCenter} + ((seq - 1) % {$centerCount})
        FROM seq_1_to_{$teamCount}
    ");

    $db->beginTransaction();
    $db->exec("
        INSERT INTO risks
            (status, subject, source, category, owner, assessment, notes,
             team_id, center_id, calculation_method, submitted_by,
             submission_date, last_update, risk_catalog_mapping, threat_catalog_mapping)
        SELECT 'New',
               CONCAT('PHASE7 SCALE RISK ', seq),
               1, 1, 9, '', '',
               {$firstTeam} + ((seq - 1) % {$teamCount}),
               {$firstCenter} + ((seq - 1) % {$centerCount}),
               'LI_BASED', 9,
               NOW(), NOW(), '', ''
        FROM seq_1_to_{$scale}
    ");
    $db->exec("
        INSERT INTO risk_to_team (risk_id, team_id)
        SELECT id, team_id FROM risks WHERE subject LIKE 'PHASE7 SCALE RISK %'
    ");
    $db->commit();

    $total = (int) $db->query("SELECT COUNT(*) FROM risks WHERE subject LIKE 'PHASE7 SCALE RISK %'")->fetchColumn();
    $teamIds = array_map('intval', $db->query("SELECT value FROM team WHERE value BETWEEN {$firstTeam} AND " . ($firstTeam + $teamCount - 1) . " ORDER BY value")->fetchAll(PDO::FETCH_COLUMN));
    $centerIds = array_map('intval', $db->query("SELECT id FROM centers WHERE parent_center_id = {$block} ORDER BY id")->fetchAll(PDO::FETCH_COLUMN));

    echo "Seeded Risks: {$total}; Teams: " . count($teamIds) . "; Centers: " . count($centerIds) . "\n";
} catch (Throwable $e) {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    fwrite(STDERR, 'Seed failed: ' . $e->getMessage() . "\n");
    db_close($db);
    exit(1);
}

$filters = [
    'team_id' => [],
    'org_filter_active' => true,
    'resolved_team_id' => $teamIds,
    'org_validation' => ['valid' => true, 'errors' => [], 'team_ids' => $teamIds],
    'org_block_id' => $block,
    'org_all_division' => true,
    'org_unresolved' => false,
    'org_units' => array_map(static fn($id) => 'center:' . $id, $centerIds),
    'org_center_ids' => $centerIds,
    'org_direct_team_ids' => [],
    'org_department_ids' => [],
    'regulation' => 0,
    'risk_id' => '',
    'page' => 1,
];

$bind = [];
$where = build_delete_risk_filter_where($filters, $bind, false);

function p7_time_query(PDO $db, string $label, string $sql, array $bind, string $fetch = 'column'): array
{
    $explain = $db->prepare('EXPLAIN ' . $sql);
    foreach ($bind as $key => $value) {
        $explain->bindValue($key, (int) $value, PDO::PARAM_INT);
    }
    $explain->execute();
    $plan = $explain->fetchAll(PDO::FETCH_ASSOC) ?: [];

    $stmt = $db->prepare($sql);
    foreach ($bind as $key => $value) {
        $stmt->bindValue($key, (int) $value, PDO::PARAM_INT);
    }
    $t0 = microtime(true);
    $stmt->execute();
    if ($fetch === 'count') {
        $stmt->fetchColumn();
    } else {
        $stmt->fetchAll(PDO::FETCH_COLUMN);
    }
    $ms = (microtime(true) - $t0) * 1000;

    echo "\n=== {$label} ===\n";
    foreach ($plan as $row) {
        echo '  table=' . ($row['table'] ?? '')
            . ' type=' . ($row['type'] ?? '')
            . ' key=' . ($row['key'] ?? '')
            . ' rows=' . ($row['rows'] ?? '')
            . ' extra=' . ($row['Extra'] ?? '') . "\n";
    }
    printf("  time=%.2f ms\n", $ms);
    return ['ms' => $ms, 'plan' => $plan];
}

try {
    $count = p7_time_query($db, 'COUNT all Division Risks', "SELECT COUNT(*) FROM risks r {$where}", $bind, 'count');

    $page1Sql = "SELECT r.id FROM risks r {$where} ORDER BY r.id DESC LIMIT 100 OFFSET 0";
    $page1 = p7_time_query($db, 'Page 1 (offset 0)', $page1Sql, $bind);

    $page50Sql = "SELECT r.id FROM risks r {$where} ORDER BY r.id DESC LIMIT 100 OFFSET 4900";
    $page50 = p7_time_query($db, 'Page 50 (offset 4,900, bounded cap)', $page50Sql, $bind);

    $unboundedSql = "SELECT r.id FROM risks r {$where} ORDER BY r.id DESC LIMIT 100 OFFSET 95000";
    $unbounded = p7_time_query($db, 'Unbounded offset 95,000 (not reachable via UI cap)', $unboundedSql, $bind);

    $lastId = (int) $db->query("SELECT id FROM risks WHERE subject LIKE 'PHASE7 SCALE RISK %' ORDER BY id DESC LIMIT 1 OFFSET 95000")->fetchColumn();
    $keysetSql = "SELECT r.id FROM risks r {$where} AND r.id < :keyset_last_id ORDER BY r.id DESC LIMIT 100";
    $keysetBind = $bind;
    $keysetBind[':keyset_last_id'] = $lastId;
    $keyset = p7_time_query($db, 'Keyset near 95,000 (id < ' . $lastId . ')', $keysetSql, $keysetBind);

    echo "\n=== Summary ===\n";
    printf("count=%.2f ms, page1=%.2f ms, page50=%.2f ms, unbounded=%.2f ms, keyset=%.2f ms\n",
        $count['ms'], $page1['ms'], $page50['ms'], $unbounded['ms'], $keyset['ms']);
} finally {
    test_db_reset();
    db_close($db);
}

echo "\nScale test complete; test database reset.\n";
exit(0);
