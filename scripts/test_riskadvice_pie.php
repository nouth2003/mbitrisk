<?php
require_once realpath(__DIR__ . '/../includes/config.php');
require_once realpath(__DIR__ . '/../includes/reporting.php');

function dump_pie(string $score_used): void
{
    $db = db_open();
    $likelihood_sql = sql_likelihood_expression_for_scoring($score_used, 'scoring');
    $impact_sql = sql_impact_expression_for_scoring($score_used, 'scoring');
    $score_expr = sql_score_expression_for_scoring($score_used, 'scoring');
    $sql = "SELECT scoring.id, {$likelihood_sql} as L, {$impact_sql} as I, {$score_expr} as score
        FROM risk_scoring scoring JOIN risks rsk ON scoring.id=rsk.id WHERE rsk.status!='Closed' LIMIT 6";
    echo "=== {$score_used} (score expr uses " . ($score_used === 'residual' ? 'target_risk via residual alias' : $score_used) . ") ===\n";
    foreach ($db->query($sql)->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $color = get_risk_color_by_method($r['I'], $r['L'], $r['score']);
        $level = get_risk_level_by_method($r['I'], $r['L'], $r['score']);
        echo "id={$r['id']} L={$r['L']} I={$r['I']} score={$r['score']} level={$level} color={$color}\n";
    }
    db_close($db);
}

echo 'method=' . get_risk_level_method_setting() . "\n";
echo 'target_col=' . ce_target_risk_column() . "\n\n";
dump_pie('residual');
echo "\n";
dump_pie('current');
echo "\n";
dump_pie('target');
