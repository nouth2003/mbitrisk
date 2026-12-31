<?php

/**
 * CE Drift Verification Harness (Phase 2C).
 *
 * Snapshots every risk's residual L/I + score so a before/after comparison can
 * prove the semantic-unification refactor introduces ZERO scoring drift.
 *
 * Usage (inside container):
 *   php ce_drift_harness.php snapshot <file>     # recompute all, then dump to <file>
 *   php ce_drift_harness.php snapshot-raw <file>  # dump stored values WITHOUT recompute
 *   php ce_drift_harness.php compare <before> <after>
 *
 * The snapshot recomputes each risk via ce_full_recompute() first so the
 * baseline reflects the engine, not stale cache. compare exits non-zero on any
 * drift so it can gate CI / abort the refactor.
 */

declare(strict_types=1);

require_once '/var/www/simplerisk/includes/functions.php';

function harness_all_risk_ids(): array
{
    $db = db_open();
    $ids = $db->query('SELECT id FROM risk_scoring ORDER BY id ASC')->fetchAll(PDO::FETCH_COLUMN);
    db_close($db);

    return array_map('intval', $ids);
}

function harness_dump(array $ids): array
{
    $db = db_open();
    $out = [];
    $stmt = $db->prepare(
        'SELECT id, CLASSIC_likelihood AS l0, CLASSIC_impact AS i0,
                current_likelihood AS lc, current_impact AS ic,
                current_risk AS score, product_l, product_i, control_count,
                manual_override_current AS mo
         FROM risk_scoring WHERE id = :id'
    );
    foreach ($ids as $id) {
        $stmt->bindValue(':id', $id, PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row) {
            $out[(string) $id] = [
                'l0' => (int) $row['l0'],
                'i0' => (int) $row['i0'],
                'lc' => round((float) $row['lc'], 4),
                'ic' => round((float) $row['ic'], 4),
                'score' => round((float) $row['score'], 4),
                'product_l' => round((float) $row['product_l'], 6),
                'product_i' => round((float) $row['product_i'], 6),
                'control_count' => (int) $row['control_count'],
                'mo' => (int) $row['mo'],
            ];
        }
    }
    db_close($db);

    return $out;
}

function harness_recompute_all(array $ids): void
{
    require_once '/var/www/simplerisk/includes/ce_incremental.php';
    foreach ($ids as $id) {
        ce_full_recompute($id, true);
    }
}

$cmd = $argv[1] ?? '';

if ($cmd === 'snapshot' || $cmd === 'snapshot-raw') {
    $file = $argv[2] ?? '';
    if ($file === '') {
        fwrite(STDERR, "Usage: snapshot <file>\n");
        exit(2);
    }
    $ids = harness_all_risk_ids();
    if ($cmd === 'snapshot') {
        harness_recompute_all($ids);
    }
    $data = harness_dump($ids);
    file_put_contents($file, json_encode($data, JSON_PRETTY_PRINT));
    echo 'Wrote ' . count($data) . ' risks to ' . $file . PHP_EOL;
    exit(0);
}

if ($cmd === 'compare') {
    $before = $argv[2] ?? '';
    $after = $argv[3] ?? '';
    $a = json_decode((string) file_get_contents($before), true);
    $b = json_decode((string) file_get_contents($after), true);
    if (!is_array($a) || !is_array($b)) {
        fwrite(STDERR, "Could not read snapshots\n");
        exit(2);
    }
    $drift = [];
    foreach ($a as $id => $va) {
        $vb = $b[$id] ?? null;
        if ($vb === null) {
            $drift[$id] = 'MISSING in after';
            continue;
        }
        foreach (['lc', 'ic', 'score'] as $k) {
            if (abs((float) $va[$k] - (float) $vb[$k]) > 0.0001) {
                $drift[$id] = sprintf('%s: %s -> %s', $k, $va[$k], $vb[$k]);
            }
        }
    }
    if (empty($drift)) {
        echo 'DRIFT CHECK PASSED — 0 risks changed (' . count($a) . ' compared)' . PHP_EOL;
        exit(0);
    }
    echo 'DRIFT DETECTED in ' . count($drift) . ' risks:' . PHP_EOL;
    foreach ($drift as $id => $msg) {
        echo '  risk ' . $id . ': ' . $msg . PHP_EOL;
    }
    exit(1);
}

fwrite(STDERR, "Unknown command. Use: snapshot | snapshot-raw | compare\n");
exit(2);
